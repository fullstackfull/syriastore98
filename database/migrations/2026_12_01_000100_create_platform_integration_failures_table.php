<?php

use App\Support\Database\ThemeSchemaGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PHASE 06 OPS-001 / `GAP-368` — THE PLATFORM'S FIRST INTEGRATION-FAILURE RECORD.
 * =================================================================================================
 *
 * APPROVED FOR DEVELOPMENT AND ISOLATED DATABASE TESTING. **Not applied to production, and applying
 * it needs the owner's separate authorisation** — the same posture as the two `platform_incidents`
 * tables, the three D8 consent tables, the `GAP-219` nudge ledger and `analytics_report_schedules`,
 * because `CLAUDE.md` section 2 reserves a persistent migration to the owner.
 *
 * PURELY ADDITIVE. One new table. No column altered, no column dropped, no data rewritten anywhere,
 * no foreign key created, and nothing else in the schema is touched — so there is nothing for this
 * to destroy.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * WHAT WAS MEASURED, AND WHY A TABLE IS THE ONLY ANSWER
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * OPS-001 is «مراقبة الخوادم وقواعد البيانات والطوابير والتكاملات» — monitor servers, databases,
 * queues and integrations. `GAP-368` measured the integrations clause and found it had no mechanism
 * at all: no payment gateway, mail transport or SMS provider in this codebase records a failure
 * anywhere. `PaymentVerificationService::recordVerification()` puts its record in the SESSION,
 * which is gone at the end of the request; every other integration path logs and continues. So
 * "which integrations recently failed" was answerable only for work inside a QUEUED job, and
 * `/platform/operations` said exactly that rather than implying its list was complete.
 *
 * A log file is not an answer to that question. There is no log reader in the product, the shipped
 * channel is a daily file on the web host, and an operator screen cannot aggregate it. A session
 * record answers for one person for one request. The question is "has this gateway been failing
 * since 07:15", which needs rows with times.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * THE REASON IS A CLASS NAME. THERE IS DELIBERATELY NO MESSAGE COLUMN
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `GAP-368` asks for «a redacted reason, never the provider payload». A provider's exception message
 * IS provider payload: `PaymentFailure`'s own docblock records that the P1-SEC-17 reviewer printed
 * fifteen characters of a gateway key out of one, and `GatewaySecretRedactor` can only null a value
 * whose NAME marks it a secret — it has nothing to key on in free text. These rows are rendered on a
 * cross-tenant operator screen, so a message column would be a new disclosure surface on a page
 * that already discloses which merchants' checkouts are broken. The exception CLASS is code
 * identity, carries no payload, and is the figure an operator actually groups by; the message
 * continues to reach the log, which no screen renders.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * NO `store_id`, AND `user_id` IS THE PLAN RAIL ONLY
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * The subject is a third-party integration, which has no tenant, and the table is read only behind
 * `PlatformOperatorOnly` — so it is deliberately NOT in `config/tenancy.php`'s `scoped_models`, the
 * same decision the incident tables record for the same reason.
 *
 * `user_id` is written ONLY for the plan rail, where the principal paying the PLATFORM is the
 * authenticated principal of a panel route (**the actor, not necessarily the tenant root** — a
 * merchant's STAFF user can hold a panel session and buy a plan, which finding G of the review is
 * right that *"the merchant"* overstated), and is decided by `PlatformUploadPolicy::panelSession()`
 * rather than by a guard: `CLAUDE.md` records that registration is open and the `web` and
 * `customers` guards are separate sessions, so `auth('web')->check()` is true for an ordinary
 * visitor on a storefront route (P1-SEC-73), and reading it would file a merchant's id against a
 * stranger's failed checkout. On the storefront rail the column is null, which is correct rather
 * than missing — a shopper's identity is not what an operator needs to know a gateway is down.
 *
 * NO FOREIGN KEY TO `users`, this codebase's existing convention rather than an omission:
 * `audit_logs.user_id`, `platform_incidents.opened_by` and `settings.created_by` all carry a bare
 * id. A cascade would also be wrong — deleting a merchant must not delete the record of the
 * outage.
 *
 * `occurred_at` IS NOT `created_at`, for the reason `platform_incidents.detected_at` gives: the two
 * are the same instant for a row written in the request that failed, and they stop being the same
 * the moment anything replays or backfills one. A record whose only time is the write time cannot
 * say so.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * THE TABLE GROWS WITHOUT A BOUND, AND NO RETENTION RULE IS INVENTED HERE
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * One row per failed payment START. Nothing prunes this table and nothing rate-limits the write.
 *
 * AN EARLIER VERSION OF THIS PARAGRAPH COMPARED THAT TO *"the same property `failed_jobs`,
 * `platform_incidents` and `sessions` already have"*, AND THAT COMPARISON WAS WRONG IN THE
 * DIRECTION THAT UNDERSTATES IT — finding A of the independent review of `d988cab8f`. **No
 * anonymous HTTP request can write any of those three in a loop, and it can write this one.** The
 * chain was re-traced by symbol rather than taken on trust: `Route::any('{storeSlug?}/process-order')`
 * in `routes/customer.php` sits in the `ActiveTheme`/`themelanguage` group, **not** the
 * `auth:customers` group further down, and carries `LapsedSubscriptionSellingGuard` and **no
 * `throttle:`** — the sibling relay route beside it has `throttle:storefront-relay`, this one has
 * nothing. It reaches `PaymentController::processOrder()` → `::processPayment()` →
 * `PaymentService::process()`, which switches on `$request->payment_type`, a value the CALLER
 * chooses, into the three arms that funnel through `PaymentFailure::redirectBack()`
 * (`processAamarPay`, `processPayTr`, `processMidtrans`). So a stranger who picks any store whose
 * gateway is one of those three and is failing can write a row per request.
 *
 * NO THROTTLE IS ADDED HERE, DELIBERATELY: that would change payment behaviour on a guest-checkout
 * route, which is the owner's call and not an observability change. And HOW LONG an operational
 * record is kept is an operations policy, the owner's too, exactly as `OPS-003` records for alert
 * severities — a sweep invented in this file would be a migration deciding how much of the
 * platform's failure history exists. Both are stated so the owner decides retention on an accurate
 * description of who can write.
 *
 * It remains a storage question and not a disclosure one: a row holds no payload, so a thousand
 * rows disclose nothing a single row does not, and every figure the screen shows is inside a
 * stated window.
 *
 * `kind` EXISTS BECAUSE MAIL AND SMS STILL RECORD NOTHING. Today's only writer is the payment-start
 * funnel, so every row is `payment_gateway`. A mail or SMS observer later must not need an ALTER to
 * say which it is — and a MySQL `enum` cannot gain a value without one, which is an owner
 * escalation here. A string, as `orders.status` and `platform_incidents.severity` are.
 */
return new class extends Migration
{
    public function up(): void
    {
        ThemeSchemaGuard::assertCompatible(
            'platform_integration_failures',
            ['integration', 'kind', 'failure_class', 'rail', 'user_id', 'occurred_at', 'created_at', 'updated_at'],
            ['pifail_recent', 'pifail_integration'],
            []
        );

        if (Schema::hasTable('platform_integration_failures')) {
            return;
        }

        Schema::create('platform_integration_failures', function (Blueprint $table) {
            $table->bigIncrements('id');

            /* THE PROVIDER, AS THE FAILING CODE NAMES IT. The funnel is handed a label by each call
               site (`aamarpay`, `benefit`, `processAamarPay`), and the label is stored as given
               rather than mapped to a canonical gateway key: a mapping that falls out of step with
               the registry would silently file one gateway's failures under another's name, and the
               screen's job is to show what the code said. 60 characters is twice the longest label
               in the registry. */
            $table->string('integration', 60);

            /* `PlatformIntegrationFailureLog`'s own `KIND_*` keys. See the class docblock. */
            $table->string('kind', 20);

            /* The exception's class name — the whole of the reason. No message column exists; see
               the class docblock. 191 characters is this schema's string default and holds every
               fully-qualified class name in `app/` and `vendor/`. */
            $table->string('failure_class', 191);

            /* `plan` (a merchant paying the platform) or `storefront` (a shopper paying a merchant).
               The same provider serves both rails and an operator reading "aamarpay failed twelve
               times" needs to know whose checkout that was. */
            $table->string('rail', 20);

            /* The `users.id` of the merchant, on the plan rail only. Nullable, and null is the
               normal case. No foreign key: see the class docblock. */
            $table->unsignedBigInteger('user_id')->nullable();

            /* WHEN IT FAILED, as the failing request states it. Not `created_at`; see the class
               docblock. */
            $table->timestamp('occurred_at')->nullable();

            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            /* The screen's only two queries: everything inside a window, newest first, and the
               same window grouped by provider. */
            $table->index('occurred_at', 'pifail_recent');
            $table->index(['integration', 'occurred_at'], 'pifail_integration');
        });
    }

    /**
     * A DOCUMENTED NO-OP, the same posture as the incident tables and every GATE F migration.
     *
     * Dropping this would destroy the platform's only durable record of which integrations have
     * failed, which is the one thing an operational record must not be able to lose on a rollback.
     * Two GATE F drafts dropped a column *because* it existed and a rollback destroyed 45
     * `cost_price` values; removing this table is a deliberate operator action, not a rollback.
     */
    public function down(): void
    {
        // Intentionally empty. See the method docblock.
    }
};
