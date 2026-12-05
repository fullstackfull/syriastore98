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
 * it, and `IntegrationFailureRecordTest::test_only_declared_files_write_an_integration_failure_through_the_exception_door`
 * holds the `record()` door to a declared set of files **by its spelling** — finding H of the
 * independent review, which is right that this is weaker than "enumerated as a safe set over
 * `app/`", the claim that sentence used to make: the case searches for the literal
 * `PlatformIntegrationFailureLog::record(`, so a second writer going straight to
 * `DB::table('platform_integration_failures')->insert(...)` would walk through it. What really
 * backstops that is the per-table raw-query ratchet in `RawQueryTenancyInventoryTest`, which
 * declares this table's sites exactly and reddens on one more whatever its spelling.
 *
 * **AND THAT CITATION WAS STALE WITHIN MINUTES OF THE RENAME THAT MADE IT SO — caught by
 * `CitedTestMethodsExistTest` deep in a suite run, not by the lane that renamed the test in the
 * very same change.** It is `CLAUDE.md`'s rule arriving on its own subject: cite the SYMBOL, and
 * then expect a METHOD NAME to rot exactly as a line number does. Since 2026-12-05 the complete
 * writer set across BOTH doors is
 * `IntegrationFailureRailsTest::test_every_file_that_writes_an_integration_failure_is_declared`,
 * whose pattern is `record(Reason)?`; the case named above sees only the exception door, which is
 * the spelling trap one level further out.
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

    /** A payment that could not be STARTED at the provider. `PaymentFailure::redirectBack()`. */
    public const KIND_PAYMENT_GATEWAY = 'payment_gateway';

    /**
     * THE OTHER THREE RAILS, ADDED 2026-12-05 FOR THE REST OF `OPS-001`'s INTEGRATIONS CLAUSE.
     * =============================================================================================
     *
     * `kind` was created for exactly this -- the migration's own docblock says so: *"`kind` EXISTS
     * BECAUSE MAIL AND SMS STILL RECORD NOTHING. A mail or SMS observer later must not need an
     * ALTER to say which it is"*. So these three cost no migration and no column.
     *
     * **AND THE HANDOVER'S PREMISE WAS WRONG THE SAME WAY `GAP-368`'s WAS.** `OPS-001`'s next
     * action said this work *"has no shared funnel to sit in and so is genuinely the
     * five-return-point shape `GAP-368` wrongly attributed to the payment rail"*. Measured over
     * `app/` with comments stripped: each rail already has ONE funnel, and the four together serve
     * **62** call sites -- `Utility::sendEmailTemplate()` 49, `Utility::send_twilio_msg()` 4,
     * `OtpTransport::post()` 4, `PaymentVerificationService::recordVerification()` 5. The counts
     * are asserted by `IntegrationFailureRailsTest::test_each_rail_is_one_funnel_serving_its_
     * declared_call_sites`, so the claim cannot decay into prose.
     */
    public const KIND_MAIL = 'mail';

    /** A merchant's SMS or WhatsApp provider: Twilio, or the merchant-configured OTP endpoint. */
    public const KIND_SMS = 'sms';

    /**
     * A payment that STARTED and then could not be verified -- `OPS-001`'s gap (ii) and (iii).
     *
     * This is the leg `PaymentVerificationService::recordVerification()` used to answer by writing
     * nothing at all: it returns early when the result is not verified, and the session record it
     * writes on success is gone at the end of the request either way. So "a provider that fails
     * AFTER the payment started leaves nothing" was true of the single most consequential leg in
     * the product -- the one that decides whether an order may be recorded Paid.
     */
    public const KIND_PAYMENT_VERIFICATION = 'payment_verification';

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

    /*
     * =============================================================================================
     * THE REASON, WHEN THERE IS NO EXCEPTION TO NAME
     * =============================================================================================
     *
     * `record()` stores `get_class($e)`: code identity BY CONSTRUCTION, which is why no provider
     * payload can reach the column however careless a call site is. Two of the four rails have no
     * exception at all -- `OtpTransport::post()` answers an outcome, and a failed verification
     * answers a `PaymentVerificationResult` whose `reason` is FREE TEXT that routinely carries the
     * provider's own words (`rejected('gateway says charge 42 was declined: card_declined')` is the
     * real shape). Handing that text to a column rendered on a cross-tenant operator screen is the
     * one thing `GAP-368`'s design forbids, and `GatewaySecretRedactor` cannot help: it nulls a
     * value whose NAME marks it a secret and has nothing to key on in free text.
     *
     * SO THE SAFE SET IS ENUMERATED AND THE CALLER'S STRING IS NOT TRUSTED. `recordReason()` stores
     * the value only if it is declared below; anything else becomes `REASON_UNDECLARED`. That is
     * `CLAUDE.md`'s inversion -- *"when a census hunts for something dangerous, enumerate the SAFE
     * set instead"* -- applied to a writer rather than to a census: a reason nobody thought of is
     * caught rather than stored, and no future call site can leak through a spelling.
     *
     * THIS IS THE OPPOSITE RULE FROM `integration` AND `kind`, DELIBERATELY, and the difference is
     * worth stating because the comment in `record()` says those two are NOT validated. They are
     * labels chosen by the failing code; the reason here is the one field a provider's words could
     * reach. A label this class does not recognise is still the truth about what failed. A REASON
     * it does not recognise is a string of unknown origin.
     */

    /** `SafeRemoteFetch::check` refused the merchant's provider address. Nothing was sent. */
    public const REASON_OTP_ADDRESS_REFUSED = 'otp_address_refused';

    /** The request was attempted and cURL failed. `OtpTransport` deliberately keeps no detail. */
    public const REASON_OTP_TRANSPORT_FAILED = 'otp_transport_failed';

    /** The provider answered and `OtpTransport::succeeded()` judged it not a successful send. */
    public const REASON_OTP_PROVIDER_REJECTED = 'otp_provider_rejected';

    /** The gateway was reachable and said the payment was not made, or was for another amount. */
    public const REASON_VERIFICATION_REJECTED = 'verification_rejected';

    /**
     * Verification could not be performed at all.
     *
     * Kept apart from REJECTED because `PaymentVerificationResult`'s own docblock says the
     * difference *"is the whole point of the exercise"*: "the gateway said this was not paid" and
     * "we could not establish whether this was paid" are different operational facts, and a screen
     * that collapsed them would hide a platform that has stopped being able to verify anything.
     */
    public const REASON_VERIFICATION_UNVERIFIABLE = 'verification_unverifiable';

    /** A reason this class does not declare. The caller's own string is NEVER stored. */
    public const REASON_UNDECLARED = 'undeclared_reason';

    /** The complete safe set. A value outside it is replaced, not stored. */
    public const DECLARED_REASONS = [
        self::REASON_OTP_ADDRESS_REFUSED,
        self::REASON_OTP_TRANSPORT_FAILED,
        self::REASON_OTP_PROVIDER_REJECTED,
        self::REASON_VERIFICATION_REJECTED,
        self::REASON_VERIFICATION_UNVERIFIABLE,
        self::REASON_UNDECLARED,
    ];

    /** The label the mail rail files its failures under: the mailer this deployment is using. */
    public const MAIL_FALLBACK_LABEL = 'mail';

    /** The label a merchant-configured OTP provider files under. NEVER the merchant's own URL. */
    public const OTP_PROVIDER_LABEL = 'otp_provider';

    /** The label a Twilio send files under. */
    public const TWILIO_LABEL = 'twilio';

    /**
     * WHICH MAILER FAILED, as this deployment names it.
     *
     * `config('mail.default')` is PLATFORM configuration and is already printed on the same screen
     * by the `mail_transport` row, so this discloses nothing new there. It is deliberately not the
     * HOST: `Utility::sendEmailTemplate()` overrides host, username and password from the sending
     * merchant's own settings, so a host read here would be one tenant's configuration filed on a
     * cross-tenant screen.
     */
    public static function mailerLabel(): string
    {
        try {
            $mailer = config('mail.default');

            return is_string($mailer) && trim($mailer) !== '' ? $mailer : self::MAIL_FALLBACK_LABEL;
        } catch (\Throwable $ignored) {
            return self::MAIL_FALLBACK_LABEL;
        }
    }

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
     * RECORD ONE INTEGRATION FAILURE whose reason is an EXCEPTION. Never throws, never changes the
     * caller's answer.
     */
    public static function record(string $integration, \Throwable $e, string $kind = self::KIND_PAYMENT_GATEWAY): void
    {
        /*
         * `get_class($e)` IS RESOLVED HERE AND NOT INSIDE `write()`, so the guarantee this entry
         * point makes -- the reason is CODE IDENTITY and never text -- is visible at the door
         * rather than buried. `write()` stores whatever string it is handed; which of the two
         * public doors you came through is what decides whether that string could have come from a
         * provider.
         *
         * G (independent review): `get_class()` on an ANONYMOUS class returns
         * `class@anonymous/absolute/path/to/File.php:12$0` -- a server filesystem path in this
         * column. Since 2026-12-05 the operator screen DOES render a reason breakdown, which is
         * the case that finding anticipated, so the READER filters to `DECLARED_REASONS` and
         * buckets everything else as `other`: an exception class, anonymous or not, can be stored
         * and still cannot be printed. `IntegrationFailureRailsTest::test_the_reason_breakdown_
         * never_surfaces_an_exception_class_or_a_host_path` drives exactly that spelling.
         */
        self::write($integration, get_class($e), $kind);
    }

    /**
     * RECORD ONE INTEGRATION FAILURE whose reason is an APPLICATION-OWNED IDENTITY.
     *
     * For the rails that have no exception to name -- a refused or failed OTP send, a payment that
     * started and then failed verification. `$reason` is stored ONLY if it is in
     * `DECLARED_REASONS`; anything else is stored as `REASON_UNDECLARED`, so a caller cannot put a
     * provider's words, a merchant's URL or a host path into a column this screen now renders. See
     * the safe-set block above for why this rule is the opposite of the one `integration` follows.
     */
    public static function recordReason(string $integration, string $reason, string $kind): void
    {
        self::write(
            $integration,
            in_array($reason, self::DECLARED_REASONS, true) ? $reason : self::REASON_UNDECLARED,
            $kind
        );
    }

    /**
     * THE ONE WRITE. Never throws, never changes the caller's answer.
     *
     * Private, and the two public doors above are the only way in, because the difference between
     * them is the whole of the disclosure control: `record()` derives the reason from code,
     * `recordReason()` checks it against a declared set. A third door taking a bare string would
     * defeat both, which is why there is not one.
     */
    private static function write(string $integration, string $reason, string $kind): void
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
                /* An exception class from `record()`, or a DECLARED reason from
                   `recordReason()`. Never a caller's own string: see both entry points. */
                'failure_class' => mb_substr($reason, 0, 191),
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
             
             *
             * THE SAME ARGUMENT HOLDS ON THE THREE RAILS ADDED 2026-12-05, and it is worth saying
             * because two of them are QUIETER than the payment rail rather than louder:
             * `Utility::sendEmailTemplate()` and `Utility::send_twilio_msg()` swallow their
             * exception without logging anything at all, which is why those rails left no durable
             * trace in the first place. Logging HERE would not fix that -- it would describe the
             * recorder's own failure, not the send's -- and it would do it on an order path. What
             * fixes it is the row, which is what this class writes.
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
