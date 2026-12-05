<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * OPS-001 / `GAP-368` — THE ONLY WRITER OF THE INTEGRATION-FAILURE RECORD.
 * =================================================================================================
 *
 * `GAP-368`: *"no payment gateway, mail transport or SMS provider records a failure anywhere, so
 * which integrations recently failed is unanswerable"*. This class is the mechanism that answers
 * it, and `IntegrationFailureRecordTest::test_exactly_one_file_in_the_application_writes_an_
 * integration_failure` holds it to being the only writer **by its spelling** — finding H of the
 * independent review, which is right that this is weaker than "enumerated as a safe set over
 * `app/`", the claim that sentence used to make: the case searches for the literal
 * `PlatformIntegrationFailureLog::record(`, so a second writer going straight to
 * `DB::table('platform_integration_failures')->insert(...)` would walk through it. What really
 * backstops that is the per-table raw-query ratchet in `RawQueryTenancyInventoryTest`, which
 * declares this table as exactly `[5, 5]` sites and reddens on a sixth whatever its spelling.
 *
 * THE DEFERRAL'S PREMISE WAS FALSE AND THAT IS WHY THIS IS SMALL. `GAP-368` handed the design over
 * with the reason that it *"means editing the five `app/Http/Controllers/*PaymentController` return
 * points — the highest-risk area in this codebase"*. It does not: `PaymentFailure::redirectBack()`
 * was already extracted under P1-SEC-22 (b) and is the single answer to a payment that could not be
 * started, called from TEN sites in five classes (EIGHT until `J63`). One call inside that funnel reaches all ten,
 * touches no payment controller, changes no response, and cannot alter a price, a status or a
 * redirect target.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * A WRITE HERE MUST NEVER BE ABLE TO BREAK A PAYMENT
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * This runs on a payment path, in the `catch` that is already handling somebody's failed checkout.
 * An observability record that throws there turns a recoverable gateway failure into a 500 — this
 * change causing the outage it exists to describe. So `record()` catches `\Throwable` around
 * everything, including its own table check, and returns. The migration is approved for development
 * only, so EVERY production deployment today is the table-absent case and that case has to be
 * ordinary rather than exceptional. `test_a_missing_table_cannot_break_the_payment_answer` drops the
 * table and drives the funnel.
 *
 * NO MODEL, AND THE REASONS ARE ON THE MERITS. (1) These rows are append-only and are never read
 * through Eloquent, so a model buys nothing. (2) `CLAUDE.md` records that most models in
 * `app/Models/` are `Cachable` and that a cached operational figure is read as the current one —
 * the exact failure the record exists to catch — so the class would have to join the exception list
 * to be correct, and making it `Cachable` to avoid that list is the evasion that paragraph names.
 * (3) The census over `glob('app/Models/*.php')` is a standing cost on every lane, and a raw
 * `DB::table()` service is the alternative that paragraph itself calls acceptable *on the merits*.
 * (4) No model events, observers or scopes are wanted here: a `store_id` scope on a cross-tenant
 * operational record would be wrong, and `config/tenancy.php` does not list it for that reason.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * NO MESSAGE IS STORED
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `GAP-368` asks for a redacted reason and never the provider payload. A provider's exception
 * message is provider payload — `PaymentFailure`'s docblock records a gateway key printed out of one
 * — and `GatewaySecretRedactor` can only null a value whose NAME marks it a secret, so it has
 * nothing to key on in free text. The reason stored is the exception CLASS: code identity, no
 * payload, and the thing an operator groups by. The message still reaches the log, which no screen
 * renders. `test_the_exception_message_never_reaches_the_record` drives a message carrying a
 * live-looking key and reads every column of the row.
 *
 * THE RAIL IS DECIDED BY THE ROUTE, NEVER BY THE GUARD. `CLAUDE.md`: a `web` login is not a role —
 * registration is open and the `web` and `customers` guards are separate sessions, so a visitor
 * holds both and `auth('web')->check()` is true for them on a storefront route (P1-SEC-73, measured
 * at the refund-evidence door). `PlatformUploadPolicy::panelSession()` is this repository's own
 * predicate for that question and is reused rather than copied.
 */
final class PlatformIntegrationFailureLog
{
    public const TABLE = 'platform_integration_failures';

    /** The only kind written today. Mail and SMS still record nothing; `kind` exists so they can. */
    public const KIND_PAYMENT_GATEWAY = 'payment_gateway';

    /**
     * A principal paying the PLATFORM for a plan: a panel route, so the principal is authoritative.
     *
     * "A MERCHANT" WAS AN OVERSTATEMENT and finding G of the independent review is right about it:
     * a merchant's STAFF user can hold a panel session and buy a plan, so `user_id` is the id of
     * whoever made the attempt, not necessarily the tenant root. `User::creatorId()` is what maps
     * one to the other, and nothing here does that mapping — the column is the actor, not the
     * tenant.
     */
    public const RAIL_PLAN = 'plan';

    /** A shopper paying a MERCHANT: a storefront route, and nobody is attributed. */
    public const RAIL_STOREFRONT = 'storefront';

    /**
     * Neither — the funnel was reached from a console command, a queue job or somebody's own code,
     * with no router at all. Recorded as its own value rather than guessed at: a console-run
     * gateway call is not a merchant's plan purchase and must not be filed as one.
     */
    public const RAIL_UNKNOWN = 'unknown';

    /**
     * DOES THIS CALL SIT INSIDE A TRANSACTION SOMEBODY ELSE OPENED, so that writing here could harm
     * them? Finding B of the independent review of `d988cab8f`.
     *
     * WHY IT MATTERS, IN THE REVIEW'S OWN TERMS: *"a swallowed `insert` failure is not inert inside
     * a transaction: a deadlock aborts the ENCLOSING transaction and your catch would hide the cause
     * while the caller's money write silently failed."* LATENT, not live — none of the funnel's call
     * sites of `PaymentFailure::redirectBack()` is inside a transaction, measured (`PaymentService`'s
     * only two transaction statements are ~700 lines below its lowest funnel site, in another
     * method) — but `record()` is a public static a future lane will reach for.
     *
     * THE REVIEW ASKED FOR `if (DB::transactionLevel() > 0) { return; }` AND THAT EXACT LINE CANNOT
     * BE USED HERE. Measured with throwaway probes, in both directions:
     *
     *   * `RefreshDatabase` wraps every test in a transaction, so `DB::transactionLevel()` reads
     *     **1** inside such a test — the bare guard would refuse every write this feature exists to
     *     make, in all of the writer's cases at once.
     *   * `DatabaseMigrations`, the trait that migrates instead of wrapping, reads **0** — and is
     *     unusable in this repository for an unrelated reason: its teardown runs `migrate:rollback`
     *     and `2026_10_28_000004_add_variant_id_to_product_images_table.php`'s `down()` fails on
     *     SQLite (*"error in index product_images_variant_id_index after drop column"*).
     *
     * SO THE CARVE-OUT IS EXPLICIT, NARROW AND ASSERTED RATHER THAN HIDDEN. The production rule is
     * the review's: any open transaction refuses the write. The harness's own wrapper is excepted —
     * and because that would otherwise leave the production branch unreachable from a test, which is
     * exactly the sin finding E caught, both arguments are injectable and
     * `IntegrationFailureRecordTest::test_the_writer_refuses_to_write_inside_a_callers_transaction`
     * drives the PRODUCTION branch directly. This is the only `runningUnitTests()` call in all of
     * `app/` — a census of one, and deliberately so: a carve-out nobody can see is the defect.
     *
     * @param  int|null   $level         the open transaction depth; null asks the connection
     * @param  bool|null  $runningTests  whether this is the suite; null asks the container
     */
    public static function refusesInsideATransaction(?int $level = null, ?bool $runningTests = null): bool
    {
        try {
            $level ??= DB::transactionLevel();
            $runningTests ??= app()->runningUnitTests();
        } catch (\Throwable $ignored) {
            return false;       // unable to tell: behave as before rather than silently stop recording
        }

        return $level > 0 && ! $runningTests;
    }

    /**
     * RECORD ONE INTEGRATION FAILURE. Never throws, never changes the caller's answer.
     */
    public static function record(string $integration, \Throwable $e, string $kind = self::KIND_PAYMENT_GATEWAY): void
    {
        try {
            if (self::refusesInsideATransaction()) {
                return;         // see that method: writing inside somebody's transaction can harm them
            }

            if (! Schema::hasTable(self::TABLE)) {
                return;
            }

            $now = CarbonImmutable::now();

            /*
             * EVERY STRING IS TRUNCATED TO ITS COLUMN, and none is validated against a registry. A
             * label longer than the column would make the INSERT throw on MySQL in strict mode,
             * inside a payment catch; a label this class does not recognise is still the truth
             * about what failed.
             *
             * THE COMMENT IS HERE AND NOT INSIDE THE ARRAY because `ServiceLayerRawQueryInventory
             * Test::statementFrom()` reads a raw statement as the LINES from `DB::table(` to the
             * first line ending in `;`, comments included — so a comment inside the array becomes
             * part of the statement text its declaration has to match, and the declaration then
             * goes stale on any rewording of the comment.
             */
            DB::table(self::TABLE)->insert([
                'integration' => mb_substr($integration, 0, 60),
                'kind' => mb_substr($kind, 0, 20),
                /*
                 * G (independent review): `get_class()` on an ANONYMOUS class returns
                 * `class@anonymous/absolute/path/to/File.php:12$0` — a server filesystem path in
                 * this column. Nothing renders the value today (the screen shows the count and the
                 * per-provider breakdown only), so it discloses nothing now; it is written down
                 * because a future screen that printed the class would print a host path with it.
                 */
                'failure_class' => mb_substr(get_class($e), 0, 191),
                'rail' => self::rail(),
                'user_id' => self::planRailUserId(),
                'occurred_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (\Throwable $ignored) {
            /*
             * DELIBERATELY SILENT, AND NOT EVEN LOGGED. The caller is `PaymentFailure::
             * redirectBack()`, which is about to write its own `Log::warning` naming the gateway and
             * the exception — so the failure is already on the record, and a second entry about the
             * recorder would be the only trace of an outage this class caused rather than observed.
             */
        }
    }

    /**
     * WHICH RAIL THIS REQUEST IS ON.
     *
     * `panelSession()` answers `true` with no router at all (its own docblock: "a call with no
     * router is somebody's own code"), which is the right answer for an upload policy and the wrong
     * one here — it would file a console-run gateway call as a merchant's plan purchase. So the
     * router is required first, and the no-router case gets its own value.
     */
    private static function rail(): string
    {
        try {
            if (! request()->route() instanceof Route) {
                return self::RAIL_UNKNOWN;
            }

            return PlatformUploadPolicy::panelSession() ? self::RAIL_PLAN : self::RAIL_STOREFRONT;
        } catch (\Throwable $ignored) {
            return self::RAIL_UNKNOWN;
        }
    }

    /**
     * THE MERCHANT WHOSE PLAN PAYMENT FAILED, on the plan rail and nowhere else.
     *
     * Derived from the authenticated principal of a panel route — never from request input, which
     * `CLAUDE.md` records as having produced four separate defects and is not a tenant check.
     */
    private static function planRailUserId(): ?int
    {
        try {
            if (self::rail() !== self::RAIL_PLAN) {
                return null;
            }

            /*
             * READING THE GUARD CAN LOG SOMEBODY IN, AND THAT IS SAFE HERE BY MEASUREMENT RATHER
             * THAN BY CONSTRUCTION. Finding C of the independent review of `d988cab8f`.
             *
             * `SessionGuard::user()` will, when the session holds no id but a `remember_web_*`
             * recaller cookie is present, authenticate that user — which calls
             * `session->migrate(true)` and fires `Auth\Events\Login`. So this line can have a side
             * effect on a request that would otherwise never have resolved the `web` guard.
             *
             * Why it is harmless TODAY: `migrate(true)` preserves the session's attributes, and the
             * review checked the listener set — there is **no** `Auth\Events\Login` or
             * `Authenticated` listener anywhere in `app/` or `packages/`. If one is ever added it
             * will from then on also run on a failed payment start that reaches this line, and
             * whoever adds it should know. This sentence is here so they do.
             */
            $id = auth('web')->id();

            return is_numeric($id) ? (int) $id : null;
        } catch (\Throwable $ignored) {
            return null;
        }
    }
}
