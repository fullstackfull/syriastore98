<?php

namespace Tests\Feature\Tenancy;

use Tests\TestCase;

/**
 * THE SERVICE LAYER'S RAW QUERIES, WHICH NO EXISTING RATCHET COULD SEE.
 *
 * HOW THIS WAS FOUND, because the route matters more than the result. F216 added four raw
 * statements to `app/Services/GatewayReference.php` and `RawQueryTenancyInventoryTest`'s
 * per-directory count moved, as designed. But `OwnedPathRawQueryInventoryTest` — the one that
 * actually asks "does this statement name `store_id`, and if not, why not" — stayed green, because
 * its scan does not reach `app/Services`. So a money-bearing service could be added with an
 * unscoped raw write and only a COUNT would move; nothing would ask the question.
 *
 * Measuring the directory for the first time found **25 raw statements across 10 service files,
 * 8 of which name `store_id` nowhere**, five of them in `OrderFinancialService` writing
 * `store_order_financials` and moving `store_wallets.total_income`.
 *
 * **NONE OF THE EIGHT IS A LIVE DEFECT, and that conclusion is traced rather than assumed.** The
 * five money writes key on a PRIMARY KEY that their only caller has already ownership-verified:
 * `StoreFinanceController::updateFinancialPaymentStatus` gates on
 * `canFinance('Edit Finance Payment Status')`, then loads the row with
 * `->where('id', $id)->where('store_id', $storeId)` where `$storeId` is `getCurrentStore()` — the
 * authenticated principal's store, NOT request input — refuses when it does not match, and passes
 * `$financial->id`. That is derived ownership and it holds today.
 *
 * **WHAT DOES NOT HOLD IS THAT IT WILL STAY TRUE.** `markFinancialAsPaid(int $financialId)` is a
 * public method taking a bare integer. A second caller written next month that passes
 * `$request->financial_id` would move another store's wallet balance, and this codebase's own
 * record says that is not hypothetical: "a tenant predicate built from caller-supplied input is
 * not a tenant check — this has produced four separate defects". So the containment here is a
 * ratchet on the CALLER SET, not a change to the service: the service is correct, its safety is
 * just conditional on something no test was asserting.
 *
 * Production code is deliberately untouched by this file.
 */
class ServiceLayerRawQueryInventoryTest extends TestCase
{
    /** `DB::table(` or `\DB::table(`, not preceded by a word character. */
    private const RAW_PATTERN = '/(?<!\w)(?:\\\\)?DB::table\(/';

    /**
     * The store-less statements, keyed by a FRAGMENT that identifies the statement rather than by
     * line number, so an edit above does not invalidate the declaration.
     *
     * Ratcheted in BOTH directions below: a declaration cannot outlive its statement, and a new
     * store-less statement cannot hide behind one.
     */
    private const STORE_LESS_BY_DESIGN = [
        // R08-3 (2026-12-22): two currency changes of one store wait for each other on the store's own
        // row. The id IS the store, and the caller resolved it for its principal.
        "DB::table('stores')->where('id', \$storeId)->lockForUpdate()->value('id')" => 'the row is the store',

        /* ---- J330 (2026-12-05): the EXCHANGE-DIFFERENCE COLLECTION RAIL. Five statements, and
           they fall into THREE arguments rather than one, so each is declared on its own terms.
           Every other statement in `ExchangeDifferenceCollection` -- the request insert, the
           settlement UPDATE, the order and shopper listings, the release gate -- writes or reads
           `store_id` explicitly and is in `$scoped`; these five are the exceptions and this is why.

           (a) THE TWO CAPTURE-REFERENCE CHECKS ARE DELIBERATELY TABLE-WIDE, for the same reason
           `UserDeletionSafety` is: a `store_id` predicate would make each guard MISS exactly the
           thing it exists to refuse. The question is *"has this provider capture already been
           applied to somebody's exchange difference"*, and the attack is store B presenting store
           A's capture as payment for B's own exchange -- which is the sentence the owner's ruling
           names, *"prevent duplicate collection and cross-tenant payment attribution"*. Scoped to
           B's own store, both checks would answer "no, that capture is free" and settle a
           difference with another merchant's money. The table's UNIQUE key on `provider_reference`
           is platform-wide for the same reason, and is the authority when these reads race
           (`verify-exchange-payment-requests-migration-on-mysql` drives both halves on MariaDB).
           Neither discloses anything: both are `->exists()` keyed on a reference the caller already
           holds, and the only thing either can produce is a refusal.

           (b) THE TWO READS KEYED ON THE REQUEST'S PRIMARY KEY resolve the SUBJECT before anything
           compares a tenant, which is the shape `OrderExchange` and `GatewayReference` already use.
           A `store_id` predicate taken from the caller would not be a tenant check at all -- it
           would compare the caller's own two values, which `CLAUDE.md` records as having produced
           four separate defects. The store is read FROM THE ROW and compared against the
           principal's own immediately afterwards, and the authority is the conditional UPDATE that
           follows, never the read: `confirm()` refuses a reference the table attributes to another
           store, and `customerTransition()` already carries `customer_id` from the authenticated
           `Customer` (globally unique, so it bounds the row on its own) and then compares
           `store_id` before it writes. Driven, not argued: `J330ExchangeDifferenceCollectionTest`
           refuses a foreign shopper, a foreign merchant, a MERCHANT principal in the `web` guard
           and a capture recorded against another store, each with a positive control.

           (c) THE BLOCKING READ IS KEYED ON THE EXCHANGE, and the exchange has exactly one store.
           `liveRequestFor()` answers *"is there already a live or paid request against this
           exchange"*, and its caller has already resolved that exchange through
           `collectableExchangeFor()`, which validates it against BOTH the store taken from the
           order row AND the order id -- so by the time this runs, the exchange id can only name a
           row of that store. A `store_id` predicate here would be narrower than the UNIQUE key on
           `blocking_exchange_id` that actually enforces the rule, and the mismatch is the hazard:
           the read would say "free" where the engine says "taken", and the service would report an
           HTTP 500 instead of a refusal. */
        "DB::table(self::TABLE)->where('provider_reference', \$reference)->exists()" =>
            'Both capture-reference checks on the exchange payment-request table. TABLE-WIDE ON '
            . 'PURPOSE: the question is whether this provider capture has already paid somebody '
            . "else's exchange difference, so a tenant predicate would make the guard miss the "
            . 'cross-tenant payment attribution the ruling names. ->exists() keyed on a '
            . 'reference the caller already holds; the only thing it can produce is a refusal, and '
            . 'the platform-wide UNIQUE key is the authority when two confirmations race.',

        /* THE KEY CARRIES THE ASSIGNMENT TOKEN, which is unusual here and is not decoration.
           `StockHolds::rowById()` writes a statement whose builder half is IDENTICAL to this one
           to the character -- `DB::table(self::TABLE)->where('id', $id)->first()` -- because both
           classes name their own table `self::TABLE`, so on 2026-12-06 this single declaration
           credited a store-less statement in a SECOND service, approved by a reason written about
           exchange payment requests. `test_no_declared_fragment_credits_statements_in_two_different_services()`
           is what said so, and the `$undeclared` assertion was satisfied either way -- which is
           the whole reason that test exists. There is no distinguishing token AFTER either
           statement, so both keys are narrowed by the token BEFORE it: `$row =` here, `return`
           in the `StockHolds` entry at the bottom of this list. */
        "\$row = DB::table(self::TABLE)->where('id', \$id)->first()" =>
            'The subject read of confirm(): it resolves the payment request BEFORE anything '
            . 'compares a tenant, because the store is then taken FROM THE ROW and never from the '
            . "caller -- a predicate built from caller input compares the caller's own two values "
            . 'and is not a tenant check. The conditional UPDATE that follows carries store_id, '
            . "and the row's own store is what the foreign-capture refusal is measured against.",

        /* The two below are fragments rather than whole statements BECAUSE THE STATEMENT IS
           MULTI-LINE: normalise() collapses runs of whitespace to one space but does not delete it,
           so a chained builder written over four lines reads as `DB::table(self::TABLE) ->where(`
           -- with a space before each arrow -- and a fragment written the way the code looks
           matches nothing. Both fragments name the predicate that makes the statement what it is,
           which is the part a future edit would have to remove to change its disposition. */
        "->where('customer_id', (int) \$principal->id)" =>
            "The shopper's own read in customerTransition(). The predicate is the AUTHENTICATED "
            . "Customer's id, which is globally unique and so bounds the row on its own; "
            . "store_id is compared against the principal's immediately afterwards as defence in "
            . 'depth, and the conditional UPDATE that writes the answer carries both. A merchant '
            . 'or driver principal is refused before this statement is reached, which is the '
            . 'custom.auth trap CLAUDE.md records thirty-one handlers for.',

        "->where('blocking_exchange_id', \$exchangeId)" =>
            'The duplicate-request check. Keyed on the EXCHANGE, which has exactly one store, and '
            . "the caller has already validated that exchange against both the order row's "
            . 'store_id and the order id. It must match the platform-wide UNIQUE key on '
            . 'blocking_exchange_id exactly: a narrower read would answer "free" where the engine '
            . 'answers "taken", turning a refusal into an HTTP 500.',

        /* ---- P0 (2026-11-10): the USER-DELETION SAFETY GUARD. These two statements are
           store-less for the opposite of the usual reason, and that is why they are declared
           together with the argument rather than waved through.

           `UserDeletionSafety::blockers()` answers one question before a `users` row is deleted:
           does anything still depend on it? A `store_id` predicate here would not NARROW an
           exposure -- it would make the guard MISS dependants that are really there, and a missed
           dependant is a store, a wallet or an order ledger destroyed. The failure direction of a
           scoped count is a destructive delete, so the count has to be table-wide.

           It discloses nothing. Both statements are `->count()`, both are keyed on the id of the
           user being deleted, and the only thing either can produce is a REFUSAL naming a number.
           There is no path by which a caller reads another tenant's row through them, and
           authorization has already happened: `UserPolicy::delete()` runs first at both doors,
           operator-first, and refuses a cross-tenant target before this service is reached
           (`UserDeletionAuthorizationTest`, 15 cases).

           The `users` table is not in `config/tenancy.php`'s `scoped_models` either, so there is
           no scope to be consistent with -- and `stores` is keyed on `created_by`, a user id, not
           on a `store_id` of its own. */
        /* ---- `P04-P2-02` (2026-12-06): THE COUPON REDEMPTION CAPS. Seven statements across
           `CouponRedemptionGuard` and `CouponRedemptionRecorder`, and ONE argument covers all
           seven, so it is written once here and each entry below says only which statement it is.

           **THE REASON IS NOT "THE CALLER CHECKS", WHICH IS WHY NO CALLER RATCHET IS ADDED.** This
           assertion's own message asks for one when a store-less statement rests on an upstream
           check, and it is right to -- an unratcheted caller is the whole shape of the risk. It
           does not apply here, because the tenant predicate is written in these two classes
           THEMSELVES, one statement above the ones declared below:

               Coupon::findByExactCode($code, fn ($query) => $query->where('store_id', $store->id))

           appears in `CouponRedemptionGuard::claim()` and again in
           `CouponRedemptionRecorder::record()`, and every statement below is keyed on the
           `$coupon->id` (or the `$order->id`) that resolution produced. So a caller cannot widen
           these reads by failing to check anything: it can only hand in a `Store`, and the store it
           hands in is the only store any of these statements can reach. A ratchet over the callers
           would be asserting something the callers do not decide. What IS worth knowing about the
           callers was established by an independent review at the 2026-12-06 integration and is
           recorded on `GAP-1416`: all twelve take `$store` from `getStore($slug)` or, at the seven
           gateway returns, from the SERVER-STORED checkout state, never from request input.

           **AND TWO OF THE THREE TABLES HAVE NO `store_id` COLUMN AT ALL** -- `user_coupons` and
           `order_coupon_details`, read in their migrations and confirmed from the live migrated
           schema by `RawQueryTenancyInventoryTest`'s `$notDiscriminated` limb. There is no
           predicate to write on either, so "scope it" is not one of this message's two options for
           five of the seven; parent confinement is the only form available.

           **WHY `DB::table()` AND NOT ELOQUENT, SINCE IT IS WHAT PUTS THEM IN THIS CENSUS.**
           `Coupon`, `UserCoupon` and `OrderCouponDetail` are all `Cachable`. An Eloquent
           `SELECT ... FOR UPDATE` that is answered from the model cache **takes no lock at all**,
           silently, with no error and no sign in any test -- and under `CACHE_STORE=database` that
           cache is shared between the very processes this guard exists to serialise. A raw builder
           never reaches the model layer, so the statement is always issued. CLAUDE.md records the
           opposite direction of the same fact (a raw WRITE leaves Eloquent reads stale); a raw
           READ introduces no staleness, being the freshest answer there is.

           **THE COUNTS ARE LOCKING READS AND THAT IS LOAD-BEARING, NOT DEFENSIVE.** Under InnoDB's
           REPEATABLE READ a plain count answers the snapshot pinned at the transaction's FIRST
           consistent read -- `findByExactCode()` above -- so a lock followed by plain counts wrote
           EIGHT redemptions of a coupon capped at 1 on a real MariaDB, MORE than the unguarded code
           wrote in the same run. The lock has to be on the counts the decision rests on. Both
           broken shapes are kept as permanent controls in
           `verify-coupon-redemption-cap-on-mysql.php`. */
        "DB::table('coupons') ->where('id', \$coupon->id) ->lockForUpdate() ->first(['id', 'coupon_limit', 'coupon_limit_user'])" =>
            'CouponRedemptionGuard::claim()\'s serialisation point: it locks the coupon row and '
            . 'takes BOTH limits off the locked row rather than off the Cachable model, so a '
            . 'merchant who has just lowered a cap is not decided against the old number. The row '
            . 'was resolved one statement earlier WITH a store_id predicate; keyed on its primary '
            . 'key, which is globally unique, so it bounds the row on its own.',

        "DB::table('coupons')->where('id', \$coupon->id)->lockForUpdate()->value('id')" =>
            'CouponRedemptionRecorder::record()\'s lock on the same coupon row, so the recorder '
            . 'and the guard serialise on one row rather than on two. Same resolution, same '
            . 'primary key. It reads nothing but the id it already holds -- its only purpose is '
            . 'the lock -- so there is nothing it could disclose.',

        "\$query = DB::table('user_coupons')->where('coupon_id', \$couponId)->lockForUpdate();" =>
            'totalUses(): the TOTAL cap count. `user_coupons` has no store_id column, and the '
            . 'coupon id it is keyed on was resolved with a store_id predicate. A locking read '
            . 'because a plain one would answer a pre-queue snapshot; it also takes the gap lock '
            . 'that refuses the phantom INSERT, which is a second independent reason.',

        "DB::table('user_coupons') ->where('coupon_id', \$couponId) ->where('user_id', \$customerId) ->lockForUpdate()" =>
            'userUses(): the per-user cap count by the server-derived user_coupons.user_id. Same '
            . 'table with no store_id column, same confined coupon id, and the principal id comes '
            . 'from the authenticated Customer, never from request input.',

        "DB::table('user_coupons')->where('coupon_id', \$couponId)->lockForUpdate()->count();" =>
            'userUses(): the lock for the e-mail limb, taken on user_coupons over coupon_id and '
            . 'NOT on the join. Narrowed deliberately -- a locking read over the unindexed '
            . 'order_billing_details locks every row it EXAMINES, i.e. every tenant\'s, measured '
            . 'at 20,000 rows a table; the phantom this limb must refuse is a rival user_coupons '
            . 'row, and a rival billing row cannot exist without one.',

        "DB::table('user_coupons') ->join('order_billing_details', 'order_billing_details.order_id', '=', 'user_coupons.order_id')" =>
            'userUses(): the legacy billing-e-mail attribution, read PLAIN beside the lock above. '
            . 'Anchored on the confined coupon id, so in well-formed data every row is a '
            . 'redemption of this store\'s coupon. The one case where the join key could '
            . 'degenerate across tenants -- a user_coupons row carrying the default order_id = 0, '
            . 'which matches every tenant\'s orphaned billing rows -- was found by the '
            . 'independent review (F-1 on `GAP-1416`) and is now excluded by order_id > 0, with '
            . 'the count made DISTINCT over user_coupons.id so a duplicate billing row cannot '
            . 'multiply one redemption into a refusal.',

        "\$already = DB::table('order_coupon_details') ->where('order_id', \$order->id) ->where('coupon_id', \$coupon->id)" =>
            'CouponRedemptionRecorder: has this order already been recorded against this coupon. '
            . '`order_coupon_details` has no store_id column either; the pair it is keyed on is '
            . 'the order the caller is writing and the coupon resolved with a store_id predicate. '
            . 'It can only produce an existing row for THAT pair or null.',

        "DB::table('stores')->where('created_by', \$user->id)" =>
            'The store-ownership half of the user-deletion guard. It must see EVERY store this '
            . 'user owns, because a store it fails to see is a store the delete destroys. The '
            . 'statement is a count keyed on the target user id and can only produce a refusal; '
            . 'UserPolicy::delete() has already refused a cross-tenant target before it runs.',

        "DB::table(\$table)->where(\$column, \$userId)" =>
            'The dependency half of the same guard, over the 15 pinned cascade tables and the 5 '
            . 'orphan tables. Same argument and the same failure direction: a tenant predicate '
            . 'would UNDERCOUNT dependants and let a destructive delete through. Count only, '
            . 'keyed on the target user id, behind the same policy check.',

        /* ---- F229 / D-31: the PLAN purchase intent. A SaaS plan sale is not a tenant event.
           `plan_purchase_intents` carries no `store_id` COLUMN at all, and that is the design
           rather than an omission: a plan is bought by a USER from the platform, not by one of a
           merchant's stores from another. `plans` has no `store_id` either, and `plan_orders` --
           the row these intents produce -- keys on `user_id`. The isolation this table needs is
           PER-PURCHASER, which is requirement 5's "cross-user reference reuse", and it is
           enforced: `verifyAndConsume()` refuses an intent whose `user_id` is not the
           authenticated principal, BEFORE it compares the amount, so a stranger probing a
           reference cannot even learn what that purchase was worth.
           `PlanPurchaseIntentTest::test_another_account_cannot_consume_someone_elses_intent`
           ratchets that, and `verify-plan-purchase-intent-on-mysql.php` drives it on a real engine
           together with the two-connection race. Scoping these statements by `store_id` would
           require inventing a column whose value no plan purchase has. */
        /* NARROWED ON 2026-12-05, AND THE NARROWING IS A FINDING, NOT A TIDY-UP.

           This fragment read `DB::table(self::TABLE)->insert` -- and `self::TABLE` IS A PER-CLASS
           CONSTANT, while this map is keyed on statement TEXT with no file beside it. So the
           fragment matched the `self::TABLE` insert of EVERY service, and it silently credited
           `SupportTicketAssignments`' assignment insert (`SUPPORT-001`, lane B) with the reason
           *"a plan sale belongs to a USER and the platform, not to a store"* -- prose about a
           different table, approving a store-less write nobody had read.

           MEASURED, not reasoned: the total moved +6 for that lane while only FIVE sites were
           reported undeclared, and the missing one is how this was found. A declaration is only
           worth the statement it describes; one that credits a second file is worse than none,
           because the undeclared-sites assertion is the thing that makes somebody read the code.
           `test_no_declared_fragment_credits_statements_in_two_different_services()` now fails on
           the whole class rather than on this instance. */
        "DB::table(self::TABLE)->insert([ 'reference' => \$reference," =>
            'Creating a plan purchase intent. A plan sale belongs to a USER and the platform, not '
            . 'to a store, so there is no store_id to predicate on. The purchaser is the isolation '
            . 'boundary and is written here from the authenticated principal.',

        "DB::table(self::TABLE) ->where('provider', \$provider)" =>
            'Reading or consuming an intent by provider + reference. The reference is 128 bits of '
            . 'random minted by the server, so it is not guessable, and every consuming path '
            . 'checks `user_id` against the authenticated principal before it discloses or '
            . 'changes anything. Per-purchaser isolation, not per-tenant -- a plan has no tenant.',

        "DB::table(self::TABLE) ->where('id', \$intent->id)" =>
            'The one conditional UPDATE that consumes an intent, keyed on the row the reads above '
            . 'already resolved and already checked the purchaser of. `where status = pending` is '
            . 'what makes two concurrent callbacks produce exactly one activation; a store_id '
            . 'predicate would add nothing a plan purchase has.',

        "DB::table(self::TABLE) ->where(function (\$query)" =>
            'The unreconciled-intents review query: captured payments that activated nothing. It '
            . 'is deliberately platform-wide, because that is the population an operator needs to '
            . 'see -- narrowing it to one tenant would hide exactly the rows it exists to surface. '
            . 'Read-only, called by no request path, and it decides nothing (requirement 9 forbids '
            . 'acting on it).',

        "DB::table(self::TABLE) ->where('status', self::PENDING)" =>
            'The two reconciliation reads (#204): the `pending` intents an operator-run '
            . 'reconciliation may ask a provider about, and a count of the ones older than the '
            . 'window it examined. Platform-wide for the same reason as the unreconciled query '
            . 'above -- a plan purchase has no tenant, and the operator reconciling the platform\'s '
            . 'own receipts must see all of them. Read-only, reached only from the '
            . '`payments:reconcile` console command and never from a request, and what the '
            . 'reconciliation then does with a row is bound to that row\'s own purchaser.',

        /* ---- #204: the MODULE payment initiation record. An initiation belongs to a payer's
           SESSION, not to a store. `module_payment_initiations` does carry `store_id`, and both of
           its INSERTs write it -- but as a fact about the route a person will read later, never as
           the thing a row is found by. The reason is in what the record is for: a payer returning
           from a gateway to a switched-off application must show that THIS BROWSER started the
           payment, and the only thing a browser holds is the 128-bit reference the server minted
           into its session. A store id is in the URL and anybody can type one. And a Campaigns
           initiation has no store at all: a merchant pays the platform.
           `DisabledModulePaymentBoundaryTest` drives the isolation that matters -- another session
           cannot spend a payer's initiation, and one module's reference cannot open another's
           writer. */
        "DB::table(self::TABLE) ->where('reference', \$" =>
            'Finding or spending one module payment initiation by the reference held in the '
            . 'payer\'s own session (supersede, abandon, the open-initiation check and the one '
            . 'conditional UPDATE that completes it). The reference is 128 bits of server-minted '
            . 'random and is the isolation boundary; every statement also names the module, so a '
            . 'reference for one module cannot be spent on another. A store_id predicate would add '
            . 'a value the caller supplies in the URL to a check that must not depend on one.',

        "DB::table(self::TABLE) ->where('module', \$module)" =>
            'Refusal bookkeeping for a switched-off module: has this exact refused request been '
            . 'seen before, and how many distinct refusals has the module gained this hour. A '
            . 'module is switched off for the WHOLE platform (`add_on_managers.is_enable` is one '
            . 'row per module), so both the dedupe and the bound are per module by design -- a '
            . 'per-store bound would let one caller multiply it by the number of stores. Neither '
            . 'returns a row to any request.',

        "DB::table(self::TABLE)->where('id', \$repeat->id)" =>
            'Counting a repeated refusal on the row the dedupe read above just resolved. Keyed on '
            . 'that row\'s primary key and nothing a caller supplied.',

        "DB::table(self::TABLE) ->where('status', self::REFUSED)" =>
            'The unacknowledged-refusals list. Platform-wide for the operator, like the '
            . 'unreconciled plan intents: it is about applications switched off for the whole '
            . 'platform. Read-only and reached only from the `payments:reconcile` console command.',

        "DB::table(self::TABLE) ->whereIn('module', \$modules)" =>
            'A COUNT of initiations still open for the modules that are currently switched off. '
            . 'Console-only, discloses no row, and is keyed on module names this application '
            . 'chooses.',

        /*
         * `->where('status', self::REFUSED)` IS PART OF THIS FRAGMENT ON PURPOSE, and leaving it out
         * let two statements about a DIFFERENT table satisfy this ratchet by accident.
         *
         * Matching is `str_contains(normalise($statement), normalise($fragment))`, so the shorter
         * `DB::table(self::TABLE) ->where('id', $id)` also matched `PlanPurchaseIntent`'s new
         * acknowledgement statements -- which meant the declaration ratchet, whose whole purpose is
         * to make an author write down why a store-less statement is store-less, passed without
         * anybody writing anything. Worse, the reason it lent them was FALSE: it says "both
         * statements require the row to be a refusal", and the plan acknowledgement does not.
         *
         * Both module statements really do carry that clause (`ModulePaymentLedger:458`, `:481`), so
         * narrowing the fragment to the thing the reason actually claims costs nothing and stops it
         * being lent out. Found by the independent review of the acknowledgement change; it also
         * strengthens `test_no_declaration_outlives_the_statement_it_describes`, which would have
         * kept this row "live" on the strength of statements it does not describe.
         */
        "DB::table(self::TABLE) ->where('id', \$id) ->where('status', self::REFUSED)" =>
            'Reading or acknowledging ONE refusal by its id, from the console. The id is typed by '
            . 'the operator who has a shell on the server, both statements require the row to be '
            . 'a refusal, and the acknowledgement is a conditional UPDATE that can happen once.',

        "DB::table(self::TABLE) ->where('id', \$id) ->whereNull('acknowledged_at')" =>
            'The one predicate for "this plan intent is answerable by a person" -- read by '
            . 'needingAPerson() and carried INSIDE acknowledge()\'s conditional UPDATE, which is why '
            . 'it is one builder and not two. plan_purchase_intents has no store_id and could not: a '
            . 'plan is bought by a User from the platform, so the isolation that applies is the '
            . 'purchaser\'s and it travels on the row as user_id. The row is addressed by primary '
            . 'key from the console plus server-written state, never by anything a caller supplied.',

        "DB::table(self::TABLE) ->where('id', \$id) ->first()" =>
            'ONE plan intent by its id, whatever state it is in, so the console\'s audit row can '
            . 'describe the row as it is at the moment the acknowledgement won rather than as the '
            . 'caller last saw it -- the financial review found the record naming a status a '
            . 'concurrent settlement had already changed. Read inside the same transaction as the '
            . 'write. Same table with no store_id, addressed by primary key from the console.',

        "DB::table(self::TABLE) ->where('id', \$id) ->whereNotNull('acknowledged_at')" =>
            'Reading or REOPENING one acknowledged plan intent, from the console. Same table with no '
            . 'store_id, same primary-key-plus-server-state addressing. The reopen only clears the '
            . 'three acknowledgement columns, so the worst it can do is put the row back in front of '
            . 'a person -- the reconciliation command must still obtain an authoritative capture '
            . 'from the provider before anything is settled.',

        "DB::table(self::TABLE)->distinct()->pluck('provider')" =>
            'The providers any plan intent has ever been recorded for, so the reconciliation command '
            . 'can refuse a mistyped `--provider` instead of examining nothing and reporting success. '
            . 'A `DISTINCT` over one column of a table with no `store_id`; it discloses no row, and '
            . 'the only caller is the console command.',

        // ---- the tenant RESOLVER. It cannot be tenant-scoped; it is what produces the tenant.
        "DB::table('users')->whereNotNull('deliverysyria_secret')" =>
            'This IS the tenant resolution step for the DeliverySyria integration: given a bearer '
            . 'secret and nothing else, find which users hold it. A `store_id` predicate would '
            . 'require knowing the answer first. The comparison is `hash_equals` against each '
            . 'candidate rather than a WHERE on the secret, so the query cannot be used as an '
            . 'oracle, and the result is narrowed to that owner\'s stores by the next statement.',

        "DB::table('stores')->whereIn('created_by', \$owners)" =>
            'The second half of the same resolution: owner ids -> their store ids. `$owners` comes '
            . 'from the hash_equals match above, never from request input. Scoping this by '
            . '`store_id` would be circular.',

        // ---- a row already reached through a store-scoped parent.
        "DB::table('store_devices') ->where('id', \$device->id)" =>
            'Deactivates ONE device by its own primary key, after a push to it returned an '
            . 'invalid-token error. `$device` comes from the loop over `$notification`\'s own '
            . 'store devices, and `$notification->store_id` is logged on the line above, so the '
            . 'row is already that store\'s. A `store_id` predicate here would be redundant and '
            . 'would hide that the parent loop is where the scoping lives.',

        // ---- the money writes. Derived ownership, ratcheted by the caller test below.
        "->update([ 'payment_status' => \$orderStatus," =>
            'syncFromOrder(): `$financial` was loaded earlier in the same method FROM THE ORDER '
            . 'passed in, so the row is that order\'s own. The Order is the ownership-bearing '
            . 'object here, and the callers are the order observer and the gateway handlers, none '
            . 'of which take a financial id from request input.',

        "->where('id', \$financialId) ->lockForUpdate() ->first();" =>
            'ONE DECLARATION FOR TWO STATEMENTS, because they are byte-identical: the guarded read '
            . 'at the top of markFinancialAsPaid() (:289) and of markFinancialAsUnpaid() (:402). '
            . 'Both key on the primary key their ONE caller has already ownership-verified — see '
            . 'the class docblock and the caller ratchet below. `lockForUpdate()` is the real '
            . 'point of the statement: it serialises two concurrent paid/unpaid flips on the same '
            . 'row, which is why it is raw and inside a transaction rather than an Eloquent read. '
            . 'Each method then refuses a row already in the target state, so neither a '
            . 'double-paid nor a double-unpaid can move wallet income twice.',

        "->update([ 'payment_status' => 'paid'," =>
            'The paid write inside markFinancialAsPaid\'s transaction, on the row the '
            . 'lockForUpdate above returned and the status check accepted.',

        "->update([ 'payment_status' => 'unpaid'," =>
            'The unpaid write inside markFinancialAsUnpaid\'s transaction, on the row the '
            . 'lockForUpdate above returned and the status check accepted.',

        /* -------------------------------------------------------------------------------------
           OPS-001 (2026-11-26): `App\Services\SaasOperationsProbe`, THIRTEEN STATEMENTS, AND THEY
           ARE STORE-LESS FOR A REASON THIS LIST HAS NOT SEEN BEFORE — the subject is the SHARED
           INFRASTRUCTURE, so one tenant's figure would be the wrong answer rather than a narrower
           one.

           The recovered requirement is "مراقبة الخوادم وقواعد البيانات والطوابير والتكاملات" —
           monitor servers, databases, queues and integrations. A queue depth of one store's jobs
           is not a queue depth; the queue is one queue, shared, and an operator asking how deep
           it is is asking about the machine every tenant is waiting on. A `store_id` predicate
           here would not narrow an exposure, it would produce a figure that is wrong by however
           many jobs belong to everybody else.

           THE DISCLOSURE SURFACE IS A COUNT AND THE DOOR IS IDENTITY. Every one of these thirteen
           is a `count()`, a `min()`, a `max()` or a `distinct()->pluck()` of queue NAMES; none
           returns a row of anybody's data. Their one caller is `SaasPlatformOperations`, whose one
           caller is `SuperAdminOperationsController`, gated by `PlatformOperatorOnly` on the route
           AND by the same test again inside the handler — `PlatformOperationsScreenTest` drives a
           merchant, a staff member, a staff member holding `Manage Reports`, and the handler
           directly with the route gate removed. Nothing takes an id from request input; the handler
           reads nothing from the request at all, which `test_a_query_string_changes_nothing`
           asserts rather than leaves to be read off the code.

           FOUR OF THESE TABLES HAVE NO `store_id` COLUMN AT ALL. `jobs`, `failed_jobs`, `cache`
           and `sessions` are the framework's own, created by `0001_01_01_000002` and
           `2019_08_19_000000`; there is no predicate available to omit. `otp_integrations` and
           `settings` DO carry one, which is why their rows in the by-table map are the ones to
           read carefully — see the note there.

           WHY RAW AND NOT ELOQUENT, per table. `jobs`, `failed_jobs`, `cache` and `sessions` have
           no model in `app/Models/`. `OtpIntegration` has one and casts `api_secret` to
           `encrypted`, so an Eloquent read would decrypt every merchant's provider secret into the
           request's memory to answer "how many are active". `Setting` is `Cachable`, and a cached
           figure on an operations screen is read as the current one — which is the exact failure
           these figures exist to catch.
           ------------------------------------------------------------------------------------- */

        "DB::table('jobs')->whereNull('reserved_at')->count()" =>
            'The queue depth: jobs handed over and not yet taken by a worker. The queue is one '
            . 'shared queue and `jobs` has no store_id column, so there is no predicate to omit. '
            . 'A count, behind the operator-only gate.',

        "DB::table('jobs')->whereNotNull('reserved_at')->count()" =>
            'Jobs a worker has taken and not finished — counted apart from the waiting ones '
            . 'because held-and-not-shrinking is a dead worker rather than a backlog. Same table, '
            . 'same absence of a store_id column, same gate.',

        "DB::table('jobs')->whereNull('reserved_at')->min('created_at')" =>
            'When the oldest job still waiting was dispatched. `created_at` and not '
            . '`available_at`, because a delayed job has a due time in the future and has not been '
            . 'waiting at all. One timestamp, no row data, same gate.',

        "DB::table('failed_jobs')->count()" =>
            'Every failure still in the table. `failed_jobs` has no store_id column; it is the '
            . 'framework\'s own table and the only durable failure record this product keeps '
            . 'anywhere, which is why the screen says in words that the figure covers queued work '
            . 'only.',

        "DB::table('failed_jobs') ->where('failed_at', '>=', now()->subHours(\$sinceHours))" =>
            'The same count inside a stated window. The window is a constant on the controller and '
            . 'is never read from the request: a failure count with no window is the commonest way '
            . 'an operations page misleads, and a caller-chosen one would be the one input on a '
            . 'screen that has none.',

        "DB::table('failed_jobs')->max('failed_at')" =>
            'When the newest recorded failure happened. One timestamp.',

        "DB::table('failed_jobs')->distinct()->pluck('queue')" =>
            'The distinct QUEUE NAMES that hold failures — configuration-level strings such as '
            . '`default` or `mail`, not data. Asked for so the per-queue counts below can be taken '
            . 'without a `GROUP BY`: an aggregate would have to be `selectRaw`, which '
            . 'BuilderRawQueryVisibilityTest records as invisible to this very census.',

        "DB::table('failed_jobs') ->where('queue', \$queue)" =>
            'The failure count for one queue, keyed on a name that came from the distinct list '
            . 'immediately above and never from a caller. A handful of queries on any deployment, '
            . 'and each one a count.',

        "DB::table('cache')->count()" =>
            'Rows in the database-backed cache table. It has no store_id column, and the figure is '
            . 'on this screen because those rows share the disk and the connections with the '
            . 'orders. The table NAME is compared against a literal rather than taken from '
            . 'configuration, so a renamed table is a stated refusal instead of a count from '
            . 'somewhere else.',

        "DB::table('sessions')->count()" =>
            'Rows in the database-backed session table — not a count of people signed in. It is '
            . 'worth a row because a sessions table that stops growing is a session store that '
            . 'stopped accepting writes, which signs every principal on the platform out. Same '
            . 'literal-name comparison as the cache table.',

        "DB::table('settings') ->whereIn('name', array_keys(\$enableNames)) ->whereNotNull('value') ->whereNotIn('value', ['on', 'off'])" =>
            'THE ONLY ONE OF THE THIRTEEN ON A TABLE THAT REALLY HAS A `store_id`, and it is '
            . 'platform-wide on purpose: it counts gateway on/off rows holding a value that is '
            . 'neither `on` nor `off`, which is a disagreement between the settings WRITER (which '
            . 'stores only those two literals) and most of the product\'s READERS (which test the '
            . 'row for emptiness and therefore read anything else as switched ON). The figure is '
            . 'that disagreement existing in the data across the platform; per-store it would say '
            . 'nothing. It selects NO value column — `on`, `off` and the emptiness test are '
            . 'literals in the predicate — so no credential is read, which '
            . 'PlatformOperationsMeasurementTest asserts against the SQL actually issued rather '
            . 'than against the source.',

        "DB::table('otp_integrations')->count()" =>
            'How many stores have configured an SMS or WhatsApp provider, platform-wide. The table '
            . 'has a store_id and this count deliberately spans every one of them: the screen\'s '
            . 'subject is what the platform\'s integrations are, not one merchant\'s. Raw rather '
            . 'than Eloquent because `OtpIntegration::$casts` makes `api_secret` `encrypted`, so a '
            . 'model read would decrypt every merchant\'s provider secret to answer a count.',

        "DB::table('otp_integrations')->where('is_active', true)->count()" =>
            'The same population, narrowed to the ones switched on. The difference between the two '
            . 'figures is a provider a merchant set up and then turned off. Same reason for raw, '
            . 'same gate, and still no secret read.',

        /* ---- OPS-001 / `GAP-368` (2026-12-01): THE INTEGRATION-FAILURE RECORD. Six statements,
           one writer and five readers, and all six are store-less for the same reason the two
           `platform_incidents` tables are: the subject is a third-party integration, which has no
           tenant. `platform_integration_failures` declares no `store_id` column at all — see
           `database/migrations/2026_12_01_000100_create_platform_integration_failures_table.php`,
           whose docblock argues the absence rather than omitting it — so there is no predicate to
           leave off, and it is deliberately not in `config/tenancy.php`'s `scoped_models`.

           WHAT A ROW CAN DISCLOSE, stated because that is the real question for a store-less
           statement: a provider label, an exception CLASS, a rail and a time. No message, no
           payload, no amount, no order, no customer — the message is deliberately not stored
           because a provider's message can carry a merchant's key (P1-SEC-17 printed fifteen
           characters of one out of an exception) and these rows are rendered on a screen that spans
           every tenant. `user_id` is written for the PLAN rail only, where the merchant paying the
           platform is the authenticated principal of a panel route, decided through
           `PlatformUploadPolicy::panelSession()` and never from a guard check or request input.

           WHY RAW AND NOT ELOQUENT: no model, deliberately. A new file in `app/Models/` fails
           `ClaudeMdCachableModelClaimTest`, and a `Cachable` model would serve a cached failure
           count to the one screen whose purpose is to show the current one. The write is
           append-only and wants no model events; the reads are cross-tenant by design and want no
           scope.

           THE WRITER RUNS ON A PAYMENT PATH, inside the `catch` that is already handling a failed
           checkout, so `PlatformIntegrationFailureLog::record()` catches `\Throwable` around
           everything including its own table check: an observability write that threw there would
           turn a recoverable gateway failure into a 500.
           ------------------------------------------------------------------------------------- */

        "DB::table(self::TABLE)->insert([ 'integration' => mb_substr(\$integration, 0, 60)," =>
            'The only writer of an integration failure, reached from `PaymentFailure::'
            . 'redirectBack()` — the single answer to a payment that could not be started, EIGHT '
            . 'call sites in five classes (this reason said NINE until finding D of the independent '
            . 'review caught it: the figure is asserted in IntegrationFailureRecordTest, but that '
            . 'case keys on the five places it enumerates and not on this free-text reason, so the '
            . 'change that quotes "a duplicated figure is only safe if something checks it" '
            . 're-introduced the stale figure in the one place no ratchet reads). No store_id column exists on the table; the row carries '
            . 'the provider label, the exception class, the rail and the time, and nothing else.',

        "DB::table('platform_integration_failures') ->where('kind', \$kind) ->count()" =>
            'Every failure ever recorded, platform-wide. The screen shows it beside the windowed '
            . 'count for the reason the queue rows give: a figure with no window is the commonest '
            . 'way an operations page misleads, and the all-time total is the context that stops '
            . 'the windowed one being read as the whole history.',

        "DB::table('platform_integration_failures') ->where('kind', \$kind) ->where('occurred_at', '>=', \$cutoff) ->count()" =>
            'The same count inside a stated window. The window is a parameter the controller '
            . 'supplies and is never read from the request — the same rule the failed-job window '
            . 'already follows on this screen.',

        "DB::table('platform_integration_failures') ->where('kind', \$kind) ->max('occurred_at')" =>
            'When the newest recorded failure happened. One timestamp, no row data.',

        "DB::table('platform_integration_failures') ->where('kind', \$kind) ->where('occurred_at', '>=', \$cutoff) ->distinct() ->pluck('integration')" =>
            'The distinct PROVIDER LABELS inside the window — strings the failing code chose, such '
            . 'as `aamarpay` or `processAamarPay`, not data. Asked for so the per-provider counts '
            . 'below need no `GROUP BY`: an aggregate would have to be `selectRaw`, which '
            . 'BuilderRawQueryVisibilityTest records as invisible to this very census.',

        "DB::table('platform_integration_failures') ->where('kind', \$kind) ->where('integration', \$integration) ->where('occurred_at', '>=', \$cutoff)" =>
            'The failure count for one provider, keyed on a label that came from the distinct list '
            . 'immediately above and never from a caller. A handful of queries on any deployment, '
            . 'and each one a count.',

        /* ---- OPS-001 (2026-12-05): THE SIXTH STATEMENT, and the five above gained `kind`.
           Every reader is now scoped to ONE rail, because `GAP-368`'s single kind became four
           (payment start, mail, SMS, payment verification) and an unscoped count would have
           reported mail failures as failed payment starts on a shipped figure. Store-less for the
           same reason as the other five: the table has no `store_id` column at all.
           ------------------------------------------------------------------------------------- */

        "DB::table('platform_integration_failures') ->where('kind', \$kind) ->where('failure_class', \$reason) ->where('occurred_at', '>=', \$cutoff)" =>
            'The count for ONE declared reason inside the window, asked once per member of '
            . '`PlatformIntegrationFailureLog::DECLARED_REASONS` — six counts, not a `GROUP BY`, '
            . 'because an aggregate would be `selectRaw` and BuilderRawQueryVisibilityTest records '
            . 'that shape as invisible to this census. `$reason` is never a caller\'s string: it '
            . 'comes from the writer\'s own declared set, which is what keeps an exception class '
            . '(possibly `class@anonymous/absolute/path/...`) and a provider\'s words off the '
            . 'operator screen while still being stored.',

        /* `INV-008` (2026-12-05): the shipment-line BULK INSERT.

           THE STATEMENT IS SCOPED AND THE CENSUS CANNOT SEE IT, which is the one shape this list
           exists for that is not really an exception. `OrderShipments::record()` builds `$rows`
           in the loop directly above, and EVERY row carries `'store_id' => $key['store_id']`
           explicitly — the service holds no Eloquent model and no global scope, so each row names
           its tenant or nothing does. What the census reads is the statement line, where the
           predicate sits in the PAYLOAD rather than in a `where`, so it reports `store_id`
           nowhere.

           THE STORE ID NEVER COMES FROM REQUEST INPUT. `$key['store_id']` is the ORDER row's own
           store, read after `OrderPolicy::updateStatus` has authorised the caller against that
           order — the merchant door and the API door both take it that way, and
           `Inv008ShipmentApiDoorTest::test_a_store_id_in_the_request_body_does_not_move_the_parcel`
           sends a hostile `store_id` and asserts the parcel is still filed under the order's.

           IT DISCLOSES NOTHING AND READS NOTHING. It is an INSERT: it cannot return another
           tenant's row, and the `shipment_id` it writes against was created two statements earlier
           inside the same transaction. The reads that could disclose — `forOrder()`,
           `shipmentFor()`, `committedUnits()` — all carry a `where('store_id', …)` and are counted
           on the scoped side of this census, which is the figure to read beside this entry. */
        "DB::table(self::LINES)->insert(\$rows)" =>
            'The shipment lines of one parcel, inserted together. Each row in `$rows` carries its '
            . '`store_id` explicitly, taken from the ORDER row after the policy authorised the '
            . 'caller; the predicate is in the payload rather than in a `where`, which is what '
            . 'makes it invisible here. An INSERT discloses nothing, and every READ in this '
            . 'service is scoped.',

        /* `SUPPORT-001` (2026-12-05, declared at the integration of lane B): THE FIVE
           ASSIGNMENT STATEMENTS, which are store-less BY CALLER OWNERSHIP -- the one reason this
           test's own failure message says to pair with a ratchet, because an unratcheted caller
           is the whole shape of the risk. The ratchet is
           `test_every_support_assignment_caller_confines_the_ticket_first()` below.

           EVERY ONE IS KEYED ON THE TICKET, and the ticket is resolved by the caller through
           `confineToTenant(SupportTicket::query(), $storeIds)->find($id)` with a refusal when it
           answers null. So the id reaching this service has already been confined to the
           principal's own stores, and a `store_id` predicate here would add no authority -- it
           would compare the service's two derived values with each other, which is the shape
           CLAUDE.md records producing four separate defects.

           WHY NOT ADD ONE ANYWAY, as defence in depth. `support_ticket_assignments.store_id`
           MIRRORS the ticket's, and the ticket's is NULLABLE (`SupportTicketController::assign()`
           passes `$ticket->store_id === null ? null : (int) $ticket->store_id`). A predicate on a
           nullable column is two predicates -- `where('store_id', $x)` never matches a NULL row --
           so adding one would make an operator-owned assignment unreadable and unforgettable by
           its own door. The caller-side confinement is the check, and it is now ratcheted.

           AND THE READ ON `support_conversions` IS STORE-LESS FOR A SECOND, DATA reason the
           service states itself and this entry does not restate: that column held the ACTOR's
           store before `conversion_store()` was fixed, so predicating on it would silently drop
           legacy replies and report an SLA breach against a merchant who did answer.
           {@see \App\Services\SupportTicketAssignments::firstMerchantResponseAt()} carries the
           measurement. */
        "DB::table(self::TABLE)->where('support_ticket_id', \$ticketId)->first()" =>
            'This ticket\'s assignment row, read twice (the upsert\'s existence probe and '
            . '`forTicket()`). Keyed on a ticket the CALLER has already confined to its own '
            . 'stores; ratcheted by '
            . '`test_every_support_assignment_caller_confines_the_ticket_first()`.',

        /* `SUPPORT-001` (2026-12-06, lane I): THE HAND-OVER'S UPDATE ARM, and it is store-less for
           the SAME schema reason as the rest of this service rather than a new one --
           `support_ticket_assignments.store_id` MIRRORS the nullable ticket's, so a predicate on it
           would make an operator-owned assignment unreadable by its own door.

           WHY IT IS A SEPARATE STATEMENT AT ALL, since `assign()` already writes this row: `assign()`
           restamps `response_due_at`, which would CLEAR A BREACH as a side effect of reassigning the
           late tickets of a colleague who has left -- the one case the hand-over exists for. So
           `handOver()` writes `assigned_to`, `assigned_by` and `updated_at` and nothing else.
           {@see \App\Services\SupportTicketAssignments::handOver()} carries the argument.

           IT KEYS ON `$existing->id`, A ROW THIS SERVICE JUST READ by the confined ticket id, and
           the read above it is the declared fragment immediately preceding. The caller discipline is
           the check and it is ratcheted, now across THREE callers:
           `test_every_support_assignment_caller_confines_the_ticket_first()`. */
        "DB::table(self::TABLE)->where('id', \$existing->id)->update([" =>
            'The hand-over\'s only write: the assignment row of a ticket the CALLER has already '
            . 'confined, re-owned without touching `response_due_at`. Store-less for this '
            . 'service\'s standing nullable-mirror reason; ratcheted by '
            . '`test_every_support_assignment_caller_confines_the_ticket_first()`.',

        /* The upsert's INSERT arm, and it is the SIXTH of lane B's six. It is SCOPED IN FACT and
           store-less to this census: `$values` is built eight lines above with
           `'store_id' => $storeId`, taken from the TICKET and never from the actor, so the
           predicate sits in the PAYLOAD where the statement text cannot show it -- the same shape
           as `OrderShipments`' line insert at the foot of this list. Until 2026-12-05 it was
           credited by the plan-intent fragment above; see the narrowing note there. */
        "DB::table(self::TABLE)->insert(\$values + [" =>
            'The assignment upsert\'s insert arm. `$values` carries `store_id` explicitly, taken '
            . 'from the TICKET\'s own row after the caller confined it; the predicate is in the '
            . 'payload rather than in a `where`, which is what makes it invisible here. An INSERT '
            . 'discloses nothing.',

        "DB::table(self::TABLE)->where('id', \$existing->id)->update(\$values)" =>
            'The upsert\'s update arm. `$existing->id` is the row the probe on the line above '
            . 'returned for an already-confined ticket, so it is never caller input, and '
            . '`$values` carries the TICKET\'s `store_id` rather than the actor\'s.',

        "DB::table(self::TABLE)->where('support_ticket_id', \$ticketId)->delete()" =>
            'The assignment goes with the ticket when the ticket is deleted. Reached only from '
            . '`SupportTicketController::destroy()`, after the same confinement and refusal, and '
            . 'beside the `SupportConversion::where(\'ticket_id\', ...)->delete()` that takes the '
            . 'ticket\'s id the same way.',

        "DB::table('support_conversions') ->where('ticket_id', \$ticketId)" =>
            'When the merchant first answered, for the SLA state. Store-less for two reasons: the '
            . 'caller has confined the ticket, and `support_conversions.store_id` held the ACTOR\'s '
            . 'store on rows written before `conversion_store()` was fixed, so a predicate on it '
            . 'would understate the response and report a breach against a merchant who answered.',

        /* ---- `P01-LEDGER-SEC-32` (c)/(d), 2026-12-06. FOUR statements across two services, every
           one of them addressing a `settings` row BY ITS PRIMARY KEY that the SAME METHOD has just
           read under a `store_id` predicate. That is the shape this list already accepts for
           `OrderExchange` and `GatewayReference` -- the subject is resolved first, the write is
           keyed on the resolved row -- and here it is stronger than usual, because the id does not
           come from a caller at all: it is the return value of a scoped read three lines above, so
           no request value reaches these predicates. A `store_id` term added beside the primary
           key would narrow nothing and would read as though the id were untrusted.

           THE OTHER TEN STATEMENTS of these two services are in `$scoped` and that is the pair to
           read: every read, every insert and the only table-wide listing name `store_id`, so a
           feature that reached another tenant's settings would have moved THAT figure. Both
           services' docblocks record why they use the query builder rather than `App\Models\Setting`
           at all: the model is `Cachable`, so an Eloquent read of a row just written serves the
           pre-write miss for the rest of the process, and its `saving` event is
           `HostClaims::assertFree()` -- the very rule the challenge is a precondition of. */

        /* ---- `SUPPORT-001` (2026-12-06, lane I): the SUPPORT TEAM DESK. Seventeen statements
           across three tables, declared BY TABLE rather than one by one, because the reason is a
           property of the SCHEMA and not of any individual statement: `support_teams`,
           `support_team_members` and `support_team_routes` carry NO `store_id` COLUMN AT ALL.

           THE DESK'S TENANT IS THE OWNER, NOT THE STORE, and that is inherited from the feature it
           extends rather than invented here. `SupportTicketController` resolves the acting tenant
           as a type-`admin` USER (`ResolvesActingTenantRoot::actingTenantRoot()`), the assignable
           staff set is that user's, and `SupportTicketAssignments` -- declared a few entries above
           -- keys on the same thing. A merchant may hold several stores; their support desk is one
           desk. A `store_id` column here would have no value to write for a merchant whose ticket
           queues span two stores, and the migration's own header records that choice.

           SO `owner_id` IS THE PREDICATE, and every statement carries it in one of three shapes.
           The shapes are what a reader should check, and they are exhaustive:

             (a) `owner_id` WRITTEN IN THE STATEMENT -- every read, update and delete against
                 `support_teams` and `support_team_routes`. Both tables have the column and both
                 use it; a team or route id alone never finds a row.
             (b) AN OWNER SUB-SELECT -- the three statements against `support_team_members`, which
                 has no owner column because the TEAM owns the row. `SupportTeams::ownedTeamIds()`
                 puts the owner in the SQL (`support_team_id in (select id from support_teams
                 where owner_id = ?)`), so a caller that forgot to resolve the team first still
                 reads and deletes nothing. They were confined only by caller discipline until this
                 census asked, which is the shape its own message refuses to take on trust.
             (c) IN AN INSERT PAYLOAD -- the three INSERTs. An INSERT has no predicate to carry: the
                 teams and routes inserts write `owner_id` as a value, and the one membership
                 insert writes a `support_team_id` the same method has already resolved through
                 `find($ownerId, $teamId)`. That last one is the only statement in the group that
                 rests on its caller, and `SupportTeamRoutingTest` drives the cross-tenant case
                 (another owner's team id is refused before any write) rather than reading it.

           NOTHING HERE IS PLATFORM-WIDE. Every one of the seventeen resolves rows belonging to one
           owner, so the population an operator could reach through this service is one merchant's
           desk, which is also what the screen behind it shows.

           THE SEVENTEEN ENTRIES FOLLOW, grouped by table and keyed on `self::TABLE_*` (constants
           unique to SupportTeams, so no fragment can credit another service) plus the predicate that
           makes each store-less-safe -- so a future support-team statement WITHOUT owner_id, the
           owner sub-select or an owner-bearing payload still fails this census. */
        // support_teams -- owner_id in the statement, or in the insert payload (shapes a, c)
        "DB::table(self::TABLE_TEAMS) ->where('owner_id', \$ownerId) ->orderBy('id') ->get()" =>
            'forOwner(): this owner\'s teams. owner_id is the predicate and support_teams has no '
            . 'store_id column -- the desk\'s tenant is the OWNER, not the store (shape a).',
        "DB::table(self::TABLE_TEAMS)->insertGetId([ 'owner_id' => \$ownerId," =>
            'create(): a team is born owned by this owner, written into the payload (shape c); an '
            . 'INSERT discloses nothing and there is no store_id column to carry.',
        "DB::table(self::TABLE_TEAMS) ->where('owner_id', \$ownerId) ->where('id', \$teamId) ->update(" =>
            'rename(): keyed on owner_id AND the team id the caller resolved through '
            . 'find($ownerId, $teamId), so a foreign team matches no row (shape a).',
        "DB::table(self::TABLE_TEAMS)->where('owner_id', \$ownerId)->where('id', \$teamId)->delete()" =>
            'delete(): the team row, owner_id in the predicate beside the resolved team id (shape a).',
        "\$clash = DB::table(self::TABLE_TEAMS) ->where('owner_id', \$ownerId)" =>
            'assertName(): the duplicate-name check, read within this owner\'s own teams only so one '
            . 'merchant\'s name clash cannot be influenced by another\'s (shape a).',
        // support_team_members -- no owner column, so an owner SUB-SELECT (shape b) or a resolved
        // team id in the payload (shape c)
        "DB::table(self::TABLE_MEMBERS)->whereIn('support_team_id', self::ownedTeamIds(\$ownerId))->orderBy('id')->get()" =>
            'forOwner(): members, confined by an OWNER SUB-SELECT because support_team_members has '
            . 'no owner column (shape b); support_team_id in (select id ... where owner_id = ?).',
        "DB::table(self::TABLE_MEMBERS)->where('support_team_id', \$teamId)->whereIn('support_team_id', self::ownedTeamIds(\$ownerId))->delete()" =>
            'delete()/setMembers(): clearing a team\'s members, confined by the same owner '
            . 'sub-select so a team id that is not this owner\'s matches nothing (shape b).',
        "DB::table(self::TABLE_MEMBERS)->insert([ 'support_team_id' => \$teamId," =>
            'setMembers(): one membership row for a team the same method already resolved through '
            . 'find($ownerId, $teamId) (shape c); an INSERT discloses nothing.',
        // support_team_routes -- owner_id in the statement, or in the insert payload (shapes a, c)
        "DB::table(self::TABLE_ROUTES)->where('owner_id', \$ownerId)->whereIn('support_team_id', \$ids)->get()" =>
            'forOwner(): routes, owner_id plus this owner\'s own team ids (shape a).',
        "DB::table(self::TABLE_ROUTES)->where('owner_id', \$ownerId)->where('support_team_id', \$teamId)->delete()" =>
            'delete()/setRoutes(): this team\'s own routes, owner_id in the predicate (shape a).',
        "DB::table(self::TABLE_ROUTES)->where('owner_id', \$ownerId)->whereIn('subject_kind', \$wanted)->delete()" =>
            'setRoutes(): taking claimed kinds from whichever of THIS owner\'s teams hold them, '
            . 'owner_id in the predicate so no other tenant\'s routing is touched (shape a).',
        "DB::table(self::TABLE_ROUTES)->insert([ 'owner_id' => \$ownerId," =>
            'setRoutes(): a route written owned by this owner (shape c).',
        "DB::table(self::TABLE_ROUTES) ->where('owner_id', \$ownerId) ->where('subject_kind', \$kind) ->first()" =>
            'teamIdForKind(): one owner\'s route for a kind, unique by the owner+kind index (shape a).',
        "DB::table(self::TABLE_ROUTES)->where('owner_id', \$ownerId)->get()" =>
            'setRoutes()/routeFor(): all of this owner\'s routes, owner_id in the predicate (shape a).',
        "DB::table('settings')->where('id', \$existing)->update([ 'value' => \$encoded," =>
            'The challenge row for ONE store, overwritten with that store\'s own challenges. '
            . '`$existing` is the id `HostControlProof::put()` has just read with '
            . '`->where(\'store_id\', $storeId)` immediately above, so the row is already known to '
            . 'be that store\'s; the value written is the array the method was handed for that '
            . 'same store. Nothing here comes from a request.',

        "DB::table('settings')->where('id', \$row->id)->delete()" =>
            'The host-claim row being released, addressed by the primary key of a row that '
            . '`HostClaimRelease::release()` selected with `whereNotNull(\'store_id\')` and a host '
            . 'predicate, and whose `store_id` it has just written into the audit record as the '
            . 'previous holder. The statement is store-less BECAUSE the operator is acting across '
            . 'tenants on purpose -- `D4` makes forced release operator-only -- and the gate is '
            . 'identity (`users.type`), checked in the service AND in both actions AND on the '
            . 'route, not a `store_id` predicate, which would make the one action this service '
            . 'exists to perform impossible.',

        "DB::table('settings')->where('id', \$existing)->update(['value' => \$host," =>
            'The new holder\'s own host row on a transfer. `$existing` is the id read with '
            . '`->where(\'store_id\', $storeId)` in the line above, where `$storeId` is the store '
            . 'the operator named and the service has already resolved through `Store::find()` -- '
            . 'a missing row refuses before anything is written.',

        "DB::table('settings')->where('id', \$flagRow)->update(['value' => 'on'," =>
            'The new holder\'s own `enable_domain`/`enable_subdomain` flag on a transfer, so the '
            . 'host serves immediately rather than after a merchant visit. Same shape as the row '
            . 'above: `$flagRow` is the id read one line earlier under that store\'s `store_id`. '
            . 'Switching the flag on here deliberately bypasses the proof-of-control rule, which '
            . 'is what a transfer IS -- the operator\'s verification of ownership is `D4`\'s '
            . 'substitute for the DNS challenge -- and `HostControlProof::proven()` keeps '
            . 'answering FALSE for that store until it publishes the record, which the operator\'s '
            . 'own screen lists.',

        /* ---- INV-002 (2026-12-06): the STOCK-HOLD LEDGER, the single source for the reserved
           quantity. Seven raw statements, five of which name `store_id`; these are the two that
           do not, and they rest on two DIFFERENT arguments rather than one. */

        "return DB::table(self::TABLE)->where('id', \$id)->first()" =>
            'StockHolds::rowById(). It resolves the hold BEFORE anything compares a tenant, '
            . 'because the store is then read FROM THE ROW: `StockHoldController::release()` '
            . 'compares the row\'s own `store_id` against the merchant\'s store and refuses, so a '
            . '`store_id` predicate taken from the caller would not be a tenant check at all -- it '
            . 'would compare the caller\'s own two values, which CLAUDE.md records as having '
            . 'produced four separate defects. Asked WITHOUT the predicate, "another store\'s '
            . 'hold" and "no such hold" stay distinguishable to the caller and indistinguishable '
            . 'to the merchant, who gets one refusal for both. The method exists because '
            . '`InventoryQuantitySourceAndWarehouseTest::test_the_reserved_quantity_has_exactly_one_source` '
            . 'refused the controller\'s own read of the table, so the single-source ratchet and '
            . 'this declaration are the same change. '
            . '`StockHoldScreenTest::test_another_stores_hold_is_neither_listed_nor_releasable` '
            . 'drives the refusal rather than reading it.',

        "\$variant = DB::table('product_variants') ->where('id', \$variantId)" =>
            'StockHolds::lockedTarget()\'s variant lock. Store-less for the reason the product '
            . 'form already is: `product_variants` carries no dependable `store_id` -- the column '
            . 'is nullable and rows written by other paths leave it NULL -- so a predicate on it '
            . 'would silently drop a merchant\'s own variants and report 0 available for stock '
            . 'that exists. The confinement is the statement above it: the parent `products` row '
            . 'has already been compared against the caller\'s store and answered '
            . '`FOREIGN_PRODUCT`, and this statement then requires `product_id` to BE that parent, '
            . 'so a variant id belonging to another store resolves to nothing. '
            . '`StockHoldLedgerTest::test_a_variant_of_another_product_cannot_be_held` is the '
            . 'ratchet for exactly that pairing.',
    ];

    /**
     * The ONE caller of each wallet-moving method, and the ownership check it must carry.
     *
     * This is the containment. The methods are safe because of what their caller does; this
     * asserts the caller still does it and that no second caller has appeared.
     */
    private const WALLET_MOVING_METHODS = ['markFinancialAsPaid', 'markFinancialAsUnpaid'];

    public function test_the_service_layer_raw_query_census_is_exactly_this(): void
    {
        [$total, $scoped, $storeLess] = $this->census();

        /*
         * 25 -> 31 on 2026-10-31: `app/Services/StockMovement.php` (E13's stock-evidence record)
         * adds SIX raw statements, and every one of them names `store_id` -- so the store-less
         * count below is unchanged at eight. The table has no model and therefore no global scope,
         * which is exactly why each read and write carries the predicate at the call site rather
         * than relying on one: `record()` refuses a movement with no store at all,
         * `movedOutFor()` and its observed-fallback both predicate on it, and `attributeToOrder()`,
         * `unattributed()` and `forOrder()` do too.
         *
         * 31 -> 33 on 2026-10-31 [F237]: `StockMovement::attributionStateFor()` adds TWO more,
         * and both name `store_id`, so the store-less count below is still eight. They exist
         * because `attributeToOrder()` answers with a row count, and a count of zero conflates
         * "already attributed" (success) with "rows exist but did not move" (a failure that must
         * not be read as success) — so the state is asked as its own question. Same reasoning for
         * raw-over-Eloquent as the six above: this table is written on the checkout path and read
         * immediately afterwards, and a `Cachable` model would serve a pre-write row.
         */
        /*
         * 33 -> 39 on 2026-10-31 [F229 / D-31 req 1]: `PlanPurchaseIntent` adds SIX, and -- unlike
         * every previous delta in this file -- **none of them names `store_id`, so the store-less
         * count moves too (8 -> 14)**. That is the design and not an oversight: the table has no
         * `store_id` column, because a SaaS plan is bought by a USER from the platform. The
         * isolation is per-purchaser and is enforced before any disclosure. All six are declared
         * with their reason in STORE_LESS_BY_DESIGN above, which is what
         * `test_every_store_less_service_statement_is_declared_with_its_reason` requires.
         *
         * 39 -> 40 on 2026-10-31 [F229 round 3]: `recordRecoverableRefusal()` adds ONE, and it is
         * store-less for the same reason as the other six (14 -> 15). It exists because round 2's
         * `REFUSED_RECOVERABLE` left the row `pending` having written nothing, which
         * `unreconciled()` could not match -- a captured payment became indistinguishable from an
         * abandoned checkout. It writes only `failure_reason`, deliberately NOT `provider_txn_id`:
         * the column the query treats as evidence of capture must not be filled on the one path
         * where nothing about the payment was established. Already covered by the
         * `->where('provider', $provider)` declaration above, which is why the
         * every-statement-declared test did not move.
         *
         * 40 -> 41 on 2026-10-31 [F229, Cashfree + Mollie]: `consumeForPlanBinding()` adds ONE,
         * store-less for the same reason as the rest (15 -> 16). It is the plan binding WITHOUT
         * the amount comparison -- the two controls are independent, and binding the plan to the
         * intent needs nothing about how a provider reports money, which is what let Cashfree and
         * Mollie be protected while their amount contracts stay BLOCKED under requirement 8.
         * Covered by the `->where('provider', $provider)` declaration above.
         *
         * 41 -> 42 on 2026-11-01 [E13 / D-15 condition 8]: `OrderReplacement::cancelAndReplace()`
         * adds ONE — the `lockForUpdate()` re-read of the original order that serialises two
         * concurrent replacements. **AND THIS CENSUS WAS ALREADY RED AT THAT POINT, which is the
         * part worth recording:** the statement landed with the E13 commit and the count was not
         * moved with it, so `app/Services` really held 42 while this file asserted 41. Measured by
         * running the same scan over `git archive HEAD app/Services` — HEAD total 42 — rather than
         * inferred from the failure, because the whole value of a census is that its number is a
         * measurement.
         *
         * **THE STORE-LESS COUNT DOES NOT MOVE (stays 16), and that is the other half of the fix.**
         * The statement now carries `->where('store_id', $original->store_id)` at the call site, so
         * it needs no STORE_LESS_BY_DESIGN entry at all. It was added that way deliberately rather
         * than declared: the caller does authorise the order, but this file's rule — scope at the
         * call site, or declare with a reason, and *"the caller checks"* is the weaker of the two —
         * is the right one for a raw statement that no global scope can see. A row whose `store_id`
         * is NULL now fails to lock and the replacement is refused, which is fail-closed and
         * deliberate: `where('store_id', null)` compiles to `IS NULL` and would match any other
         * orphan.
         *
         * 42 -> 44 on 2026-11-10 [P0, the user-deletion safety guard]: `UserDeletionSafety` adds
         * TWO, and both are store-less (16 -> 18). They are the two halves of the guard that
         * decides whether a `users` row can be hard-deleted at all: a count of the stores the user
         * owns, and a count of their rows in the 15 pinned cascade tables and 5 orphan tables.
         *
         * **THEY ARE DECLARED RATHER THAN SCOPED, AND THE DIRECTION OF FAILURE IS THE ARGUMENT.**
         * Everywhere else in this file a missing `store_id` predicate means a statement can SEE
         * too much. Here a predicate would mean it sees too LITTLE: a dependant it fails to count
         * is a dependant the delete destroys, so a scoped count turns a refusal into a silent
         * cascade. Both statements are counts keyed on the target user id, both can produce only a
         * refusal naming a number, and `UserPolicy::delete()` has already refused a cross-tenant
         * target before either runs. See their entries in STORE_LESS_BY_DESIGN.
         */
        /*
         * 44 -> 46 on 2026-11-16 [P4-F124]: `App\Services\OrderEntitlementReversal` adds the
         * locked read of an order's `store_order_financials` row and the update that records the
         * reversal of entitlement.
         *
         * BOTH NAME `store_id`, so the store-less list this assertion prints on failure is
         * UNCHANGED -- that list, not this count, is the part that matters.
         *
         * They are raw rather than Eloquent for the reason every statement against this table is:
         * the row is read, decided on and written inside one `DB::transaction` under
         * `lockForUpdate()`, and a `Cachable` model would serve a pre-write row to the next read
         * in the same request.
         */
        /*
         * 46 -> 48 on 2026-11-25 [#204, the payment reconciliation surface]: `PlanPurchaseIntent`
         * adds TWO -- `awaitingReconciliation()` and `outsideReconciliationWindow()`.
         *
         * BOTH ARE STORE-LESS (18 -> 20), like every other statement against that table and for
         * the same reason: it has no `store_id` column. They are declared in STORE_LESS_BY_DESIGN
         * under their own fragment rather than riding on an existing one, because they are the
         * first statements in that file that select MANY purchasers' rows for something that then
         * ACTS -- the unreconciled query is also platform-wide but nothing acts on it. What makes
         * that safe is not the query: it is that the only caller is a console command, and that
         * `PlanPaymentReconciler` settles each row for that row's own purchaser and plan and
         * takes nothing from any caller.
         */
        /*
         * 48 -> 61 on 2026-11-25 [#204, the disabled-application payment boundary]:
         * `App\Services\ModulePaymentLedger` adds THIRTEEN.
         *
         * TWO NAME `store_id` (28 -> 30) AND ELEVEN DO NOT (20 -> 31), and this is the one delta in
         * this file where the split is NOT the evidence of anything, so it is said rather than
         * left to be read the usual way. The two that name it are INSERTs that record the store a
         * route belonged to; the eleven that do not are every statement that FINDS a row -- by the
         * session-held reference, by module, or by primary key from the console. The isolation is
         * per payer session, and STORE_LESS_BY_DESIGN has the argument for each fragment.
         *
         * AND THE CLASS WAS MOVED HERE SO THAT THIS CENSUS WOULD SEE IT. It was first written at
         * `app/Services/Payments/ModulePaymentLedger.php`, and this file's scan is
         * `glob('app/Services/*.php')` -- not recursive -- so thirteen new raw statements against a
         * payment record sat outside the ratchet and it stayed green. They belong beside
         * `GatewayReference`, `PlanPurchaseIntent` and `StockMovement`, which is where they now
         * are. The blind spot itself is real and pre-existing (`Marketing/NudgeLedger`,
         * `Theme/ThemeConfigurationService` and `Theme/ThemePublishingService` hold raw statements
         * this census has never counted) and is recorded as a gap rather than widened here, because
         * widening it means reading and declaring statements this change did not write.
         */
        /*
         * 61 -> 65 on 2026-11-25 [the independent financial review of #204]: FOUR more, all in
         * `PlanPurchaseIntent` and all added in response to a measured finding.
         *
         *   `findForUpdate()`    a LOCKING re-read. Under REPEATABLE READ a plain `find()` inside the
         *                        settlement's transaction answered from that transaction's own
         *                        snapshot, so the loser of a real race read the intent as still
         *                        `pending` and a lost race was reported AND AUDITED as a mismatching
         *                        AMOUNT. Measured on MariaDB; invisible to SQLite, where
         *                        `lockForUpdate()` compiles to nothing.
         *   `reopenInitiation()` / `initiationStore()`   the module ledger's two halves of
         *                        put-the-claim-back and complete-in-the-store-it-started-in.
         *   `recordedProviders()`  a DISTINCT so a mistyped `--provider` is refused rather than
         *                        reported as a clean run.
         *
         * Three name no `store_id` (31 -> 34) for the reason every statement against these two
         * tables does: neither has the column. `recordedProviders()` is declared in
         * STORE_LESS_BY_DESIGN; the other three are covered by the reference-keyed and
         * `(reference, module)` declarations already there.
         */
        /*
         * 65 -> 67 on 2026-11-25 [the acknowledgement for plan intents, the same review's finding 9]:
         * TWO more, both in `PlanPurchaseIntent`, both about the row a person has answered.
         *
         *   `needingAPerson()`  the one intent an acknowledgement may name. Deliberately NARROWER
         *                       than `unreconciled()`: a `pending` intent qualifies only once
         *                       something has been RECORDED against it, because acknowledging a
         *                       clean pending payment would make a capture permanently unsettleable
         *                       with one console command.
         *   `acknowledge()`     the conditional `UPDATE ... WHERE acknowledged_at IS NULL`, so two
         *                       people racing produce one record and the first reason survives.
         *
         * Both name no `store_id` (34 -> 36), for the reason every statement against this table
         * does: `plan_purchase_intents` has no such column, and it could not -- a plan purchase is
         * between the platform and a merchant's ACCOUNT, not inside one of their stores. The
         * isolation that matters here is the purchaser's, and it is `user_id`, which both carry
         * through the row they read rather than from any caller's input.
         *
         * 67 -> 68 THE SAME DAY [the two independent reviews of that change]: ONE more, net, and the
         * arithmetic is worth writing out because it is three changes rather than one addition.
         *
         *   -2 +1  `needingAPerson()`'s builder and `acknowledge()`'s UPDATE became ONE shared
         *          statement, `answerableById()`. The financial review measured why they must not be
         *          two: the state was tested by a separate NON-locking read, so a settlement that
         *          committed while the acknowledgement waited for the row lock left the payment
         *          granted AND recorded as "will never be settled" -- and once `plan_order_id` is
         *          set the row matches no `unreconciled()` clause, so the contradiction never
         *          surfaces again. The predicate now lives inside the conditional UPDATE, which is
         *          the shape `ModulePaymentLedger::acknowledge()` already had.
         *   +2     `reopen()` and `acknowledged()`, so a mistyped id is correctable ON THE RECORD.
         *          Both reviews raised the irreversibility: the ids are small sequential integers
         *          printed beside other purchasers' findings, and before this the only way back was
         *          a hand-written UPDATE -- same shell access, no audit row.
         *
         * Store-less goes 36 -> 37 and `$scoped` stays at 31, which is the evidence that none of it
         * widened a tenant's reach.
         *
         * AND ALL THREE NOW CARRY THEIR OWN DECLARED REASONS, which they did not before. The same
         * review found them satisfying the declaration ratchet by INHERITING a fragment written for
         * `ModulePaymentLedger`, whose stated reason ("both statements require the row to be a
         * refusal") is false for them. That fragment is narrowed above so it can no longer be lent
         * out -- which is this file's own failure mode, not theirs.
         */
        /* 68 -> 69, same day: `byId()`. The console had a `DB::table('plan_purchase_intents')` of
           its own for the audit re-read, which broke the invariant the entry-point census records
           for this table -- every statement against it belongs to the service that owns it, so the
           table has exactly ONE class that queries it -- and put the table into the per-table
           exposure map as a literal for the first time. Moved here instead of declared there. */
        /* 69 -> 70, AND THE WHOLE OF THE +1 IS SCOPED -- `app/Services/RefundPolicy.php:164`,
           added by GAP-140 (`cb2282588`/`68153d34b`) and NOT noticed then, because that package's
           blast radius was chosen by subject and this census is keyed on a DIRECTORY. The same root
           cause as GAP-334 one commit earlier in this branch, which is why it is worth saying twice:
           a census over `app/Services` is reached by any change to any file in it, whatever the
           change was about.

           The statement is
               DB::table('order_refund_settings')->where('store_id', $storeId)->where('name', $name)
           so it lands in `$scoped` (31 -> 32) and `$storeLess` is UNCHANGED at 38. That split is the
           evidence this added no cross-tenant exposure: the totals would have moved either way, and
           the store-less count is the one that would have risen if the predicate were missing. */
        /* 70 -> 85 on 2026-11-26 [OPS-001]: `app/Services/SaasOperationsProbe.php` adds FIFTEEN,
           and -- unlike most deltas in this file -- THIRTEEN of them land in `$storeLess`
           (38 -> 51). That is the design and not an oversight, and the full argument is beside the
           thirteen declarations in STORE_LESS_BY_DESIGN above: the subject of that class is the
           SHARED INFRASTRUCTURE, so a `store_id` predicate would not narrow an exposure, it would
           produce a figure that is wrong by however much belongs to everybody else. A queue depth
           of one store's jobs is not a queue depth.

           THE OTHER TWO LAND IN `$scoped` (32 -> 34) AND THAT NEEDS SAYING PLAINLY, because the
           census's rule and the statements' behaviour differ here. Both are
           `DB::table('settings')->select('name', 'store_id')...`, and they are counted as scoped
           because the string `store_id` appears in them -- but they SELECT the column, they do not
           PREDICATE on it. They are as platform-wide as the other thirteen. Nothing is being
           smuggled through: the column is selected precisely so the figures can be computed PER
           STORE in PHP ("how many stores have this gateway switched on, and how many of those have
           every required credential"), which is what the screen shows. Recorded here so that
           nobody later reads a `$scoped` count as a tenant guarantee it is not. */
        /* 85 -> 88 on 2026-11-26 [RET-002, THE INTEGRATION RECONCILIATION]: the three statements of
           `app/Services/ReturnInspection.php`, and THE WHOLE OF THE +3 LANDS IN `$scoped`
           (34 -> 37) while `$storeLess` IS UNCHANGED AT 51. That split is the evidence the change
           added no cross-tenant exposure: the total would have moved either way, and the store-less
           count is the one that would have risen had a predicate been omitted.

           AND HERE THE SPLIT IS A REAL PREDICATE, not the `settings` shape recorded immediately
           above -- which is why it is said rather than counted. `ReturnInspection::record()`'s
           `upsert()` writes `store_id` as one of the four KEY columns and names it again in the
           conflict target, so a re-inspection can only ever match a row of the same store;
           `ReturnInspection::blocksRestock()` and `ReturnInspection::forOrder()` each open with
           `->where('store_id', ...)`. Every caller derives that value from the authenticated
           principal or from a row a policy has already authorised:
           `OrderController::order_return_inspection()` passes `$order->store_id` after
           `OrderPolicy::updateStatus`; `OrderRefundController::show()` passes `getCurrentStore()`;
           and of the three `returnedGoodsAreNotSellable()` helpers,
           `Order::returnedGoodsAreNotSellable()` and
           `OrderController::returnedGoodsAreNotSellable()` are passed the ORDER's own `store_id`
           while `OrderRefundController::returnedGoodsAreNotSellable()` is passed the
           `getCurrentStore()` the same handler already scoped the refund row lookup with. Not one
           of them reads it from request input, which is the distinction four separate defects in
           this codebase were made of -- and each origin was traced to its assignment rather than
           assumed from the parameter name.

           WHY THIS FIGURE WAS SHORT BY THREE FIRST. Two branches declared it from the same base of
           70 -- `ws/p4-ret` asserted 73/35/38 and `ws/p6-ops` asserted 85/34/51 -- and the
           integration merge took one side of this file, which discarded the other's declarations
           rather than composing them. Note that neither branch's figures are the union, which is
           why this one is MEASURED by running the test rather than added up from the two diffs:
           arithmetic over two deltas was wrong twice in the session that produced this
           reconciliation.

           A BLIND SPOT THIS DELTA MADE VISIBLE, recorded rather than silently widened: `census()`
           globs `app/Services/*.php`, which is NOT recursive, so `app/Services/Commerce/` is
           outside this file entirely. `app/Services/Commerce/PriceExplanation.php` holds one raw
           statement that this census therefore never sees. It is not unclassified --
           `RawQueryTenancyInventoryTest` is recursive and carries it, per-table and in its
           entry-point total -- but whether this census should reach subdirectories is a change to
           its own definition and belongs to whoever owns it, not to a merge reconciliation. */
        /*
         * 88 -> 107 on 2026-11-27 [`P04-P4-02` / `INV-001` / `INV-007`]: all NINETEEN of
         * `app/Services/WarehouseInventory.php`'s statements, and **EVERY ONE OF THEM NAMES
         * `store_id`, so `$scoped` moves 37 -> 56 and `$storeLess` is UNCHANGED at 51.** That
         * split is the evidence the warehouse dimension added no cross-tenant exposure; the total
         * above would have moved either way.
         *
         * Neither `warehouses` nor `product_warehouse_stock` is in `config/tenancy.php`'s
         * `scoped_models` — there is no model for either, deliberately (a new file in `app/Models/`
         * fails `ClaudeMdCachableModelClaimTest`, and a `Cachable` model would serve a pre-write
         * stock row on the checkout path) — so nothing supplies a predicate for free and every read
         * and write carries one at the call site.
         *
         * ONE of the nineteen has its tenancy as an ARGUMENT rather than a predicate on the match,
         * and it is called out here rather than left for a reader to find: `allocate()`'s
         * `updateOrInsert()` matches the unique key `(warehouse_id, product_id, variant_id)` and
         * writes `store_id` from a verified value. `ownsWarehouse()` and `totalFor()` have both
         * already refused a foreign warehouse and a foreign product by then, and a warehouse row
         * has exactly one store, so the key can only name a row of that store. The argument is
         * written out at the statement itself, and
         * `WarehouseDimensionTest::test_one_stores_dimension_is_invisible_to_another` drives both
         * refusals rather than reading them.
         */
        /*
         * 110 -> 111 on 2026-11-30 [`P04-P4-02` hardening]: ONE new statement, the
         * `store_id`-predicated `lockForUpdate()` in `WarehouseInventory::updateWarehouse()`.
         * It lands in `$scoped` and `$storeLess` stays 51. The exact figures are asserted below
         * and were MEASURED on the integrated tree, not added up from the branches -- three
         * branches moved this census and no two of them could see each other.
         *
         * 107 -> 110 on 2026-11-29 [`ORD-008`]: all THREE of `app/Services/OrderFulfilment.php`'s
         * statements, and **EVERY ONE OF THEM NAMES `store_id`, so `$scoped` moves 56 -> 59 and
         * `$storeLess` is UNCHANGED at 51.** That split is the evidence that the picked/packed
         * fulfilment stage added no cross-tenant exposure; the total above would have moved either
         * way.
         *
         * `order_fulfilment_stages` is not in `config/tenancy.php`'s `scoped_models` and there is
         * no model for it, deliberately — a new file in `app/Models/` fails
         * `ClaudeMdCachableModelClaimTest`, and a `Cachable` model would serve the pre-write row to
         * the very screen the writing door redirects to. So nothing supplies a predicate for free.
         * Every store id arrives as an argument taken from the ORDER row, never from request input:
         * `OrderController::order_fulfilment_stage()` reads `$order->store_id` after the policy has
         * authorised that order, and `Ord008FulfilmentStageRecordTest::
         * test_the_stage_is_filed_under_the_store_it_is_given_and_is_invisible_to_another` drives
         * the refusal rather than reading it.
         */
        /* 202 -> 209 ON 2026-12-06 AT THE LANE-E INTEGRATION [`P04-P2-02`], AND THE BRANCH THAT
         * CAUSED IT DECLARED NOTHING HERE -- the third census in one merge to be left red by the
         * same slice, after `RawQueryTenancyInventoryTest` and `BuilderRawQueryVisibilityTest`.
         * `tests/Feature/Tenancy` is in no lane's per-slice test set, which is the whole reason.
         *
         * SEVEN statements, FIVE in `CouponRedemptionGuard` and TWO in `CouponRedemptionRecorder`,
         * **and ALL SEVEN ARE STORE-LESS**, so `$scoped` is UNCHANGED at 130 and `$storeLess`
         * moves 72 -> 79. That split is the honest reading: a cap guard that reached the coupon
         * tables WITH a predicate would have moved the other figure, and this total would have
         * risen either way. Every one is declared by name in `STORE_LESS_BY_DESIGN` above, under a
         * single argument written once -- two of the three tables have NO `store_id` column, and
         * the tenant predicate is written in these two classes themselves one statement above the
         * seven, not by a caller, which is why that block says explicitly that no caller ratchet
         * is added and why. 130 + 79 = 209, so the split accounts for the whole total and no
         * statement fell between the buckets.
         */
        $this->assertSame(
                        /* 113 -> 120 on 2026-12-01 [OPS-001 / `GAP-368`, `wk/saas6`]: SEVEN more raw
             * statements, and **ONLY SIX OF THEM ARE MINE** -- which is the half worth reading,
             * because this census was ALREADY RED on the dev tip `ecc2e8498` before this slice
             * touched it.
             *
             * MEASURED, NOT ADDED UP: `c1f89f459` (the commit that declared 113) reads **114** in
             * `app/Services` at `ecc2e8498`, so one statement arrived without its declaration.
             * Located by diffing the per-file counts between those two trees rather than by
             * reading diffs: `GatewayReference.php` 4 -> 5, the fifth statement arriving with the
             * money lane's merge `0fbb04754`. It NAMES `store_id` as a predicate, like the other
             * four in that class, so it lands in `$scoped` (62 -> 63) and needs no
             * STORE_LESS_BY_DESIGN entry -- but the TOTAL moved either way and nothing said so.
             * That is CLAUDE.md's "a merge can undo a sweep" in its exact form, and the lesson it
             * adds is that an undeclared-but-SCOPED statement is the quietest version: no reviewer
             * of the merging branch had a reason to look at this file.
             *
             * The six that are mine are the OPS-001 integration-failure record, declared as a
             * block in STORE_LESS_BY_DESIGN above, and **every one of them is store-less**, so
             * `$storeLess` moves 51 -> 57. `platform_integration_failures` has no `store_id`
             * column at all: the subject is a third-party integration, which has no tenant.
             *
             * 112 -> 113 on 2026-12-01 [`J39`-b / `F2` / `F4`, `wk/money`]: ONE more raw
             * statement, `amountActuallyPaid()`'s read of `store_order_financials` in
             * `app/Services/RefundIntegrityService.php`. It names `store_id` AS A PREDICATE, and
             * that store id is `$order->store_id` -- the ORDER the refund belongs to, which
             * `findOrderInCurrentStore()` has already resolved under
             * `where('store_id', getCurrentStore())` -- never `$request->store_id`, which is not a
             * tenant check at all. So it lands in `$scoped` (61 -> 62) and `$storeLess` is
             * UNCHANGED at 51: 62 + 51 = 113, and the split is the evidence that the refund
             * entitlement bound added no cross-tenant reach. The statement also returns early when
             * either id is null, so a caller that supplies neither reads nothing rather than
             * reading everything.
             *
             * RAW AND NOT ELOQUENT, DELIBERATELY: `store_order_financials` has no model, and adding
             * one would need an edit to CLAUDE.md's model-caching census (asserted against
             * `glob('app/Models/*.php')`) and would serve a cached pre-write row to a refund
             * ceiling -- the one figure on this path that must be read fresh.
             */
                        /* 111 -> 112 on 2026-11-30 [`J39`/`J20`]: one more raw statement, which names
             * `store_id` TAKEN FROM THE FINANCIAL ROW and never from a caller, so it joins
             * `$scoped` (60 -> 61) and `$storeLess` is UNCHANGED at 51 -- 61 + 51 = 112. The
             * store-less set staying put is the evidence that the refund-cap and settled-credit
             * rulings added no cross-tenant reach; the total would have moved either way.
             */
            /* 114 -> 120 on 2026-12-01 [OPS-001 / `GAP-368`, `wk/saas6`], MEASURED ON THE MERGED
             * TREE AND NOT ADDED UP: the SIX statements of the integration-failure record -- one
             * writer in `PlatformIntegrationFailureLog::record()` and five readers in
             * `SaasOperationsProbe::integrationFailures()` -- and **every one of them is
             * store-less**, so `$storeLess` moves 51 -> 57 while `$scoped` stays at 63.
             * `platform_integration_failures` has no `store_id` column at all: the subject is a
             * third-party integration, which has no tenant. Each of the six is declared with its
             * reason in STORE_LESS_BY_DESIGN above.
             *
             * AND THE NOTE BELOW ARRIVED INDEPENDENTLY FROM THE OTHER DIRECTION, WHICH IS WORTH
             * KEEPING BOTH OF. This lane found the 113 -> 114 drift by diffing per-file counts
             * between `c1f89f459` and the dev tip and reported it as "GatewayReference.php 4 -> 5,
             * undeclared"; the money lane found the same statement and could say WHAT it was and
             * where its store id comes from. Two censuses of the same delta, agreeing -- which is
             * the only reason a merge of two figure-moving branches can be trusted at all.
             */
            /* 113 -> 114 on 2026-12-01 [`wk/money`, MEASURED ON THE MERGED TREE]: ONE more raw
             * statement, `GatewayReference::recorded()`'s read of `order_gateway_references`. It
             * names `store_id` AS A PREDICATE (`->where('store_id', (int) $storeId)`, with
             * `gateway` and `reference`), and that store id reaches it from
             * `GuardsGatewayReturn::claimGatewayReturnDurably()`'s `$state['store_id']`, where
             * `$state` is `Session::get(...)` -- the server-side checkout state, never
             * `$request->store_id`, which is not a tenant check at all. So it lands in `$scoped`
             * (62 -> 63) and `$storeLess` is UNCHANGED at 51: 63 + 51 = 114, and the split is the
             * evidence that the durable-reference read added no cross-tenant reach.
             *
             * RAW AND NOT ELOQUENT, DELIBERATELY: `order_gateway_references` has no model, and the
             * table's whole purpose is the `UNIQUE (store_id, gateway, reference)` key that decides
             * a replay -- a value that must be read fresh, where a cached pre-write row would let a
             * replayed gateway return write a second order. `recorded()` also returns false when
             * the reference is empty, so a caller with nothing to look up reads nothing rather than
             * reading everything.
             */
            /* 120 -> 122 on 2026-12-02 [OWNER RULING `J53`]: TWO more raw statements, both in
             * `app/Services/WorkspacePreferences.php`, and **BOTH NAME `store_id` AS A PREDICATE**
             * -- so `$scoped` moves 63 -> 65 and `$storeLess` is UNCHANGED at 57. Neither needs a
             * STORE_LESS_BY_DESIGN entry, and saying so is the point: this is the quiet direction
             * the OPS-001 note above warns about, where a total moves and nothing is store-less,
             * so no reviewer has a reason to open this file.
             *
             * `J53` authorises *"account-scoped workspace preferences that follow the employee
             * across devices"*, so `merchant_workspace_preferences` is the durable store the
             * session-only version of that class escalated rather than guessed at. Its two
             * statements are the read (`stored()`) and the upsert (`remember()`), and each carries
             * BOTH `where('user_id', ...)` and `where('store_id', ...)` -- the upsert through its
             * conflict triple `(user_id, store_id, name)`, which is `mwp_identity_unique`.
             *
             * NEITHER VALUE COMES FROM A REQUEST, which is the half a `store_id` predicate alone
             * does not establish: the employee is `Auth::id()` and the store is
             * `getCurrentStore()`. CLAUDE.md records a predicate built from caller input as the
             * cause of four separate defects, and both store-switch paths that write
             * `users.current_store` are themselves ownership-validated (`R4-03` on the API,
             * `P1-SEC-66` on the web), so the discriminator this reads is trustworthy rather than
             * assumed to be.
             *
             * `user_id` AND NOT `creatorId()` is `J53`'s *"preserve independent staff identities"*:
             * `creatorId()` resolves a staff member to the owning admin, which is exactly how
             * `settings` comes to collapse two employees of one merchant onto one row.
             * `WorkspacePreferenceFollowsTheEmployeeTest` drives that negative case and the
             * two-stores one, and a mutation keying the row on `creatorId()` turns the first red.
             */
            /* 122 -> 133 on 2026-12-02 at integration: eleven more from the returns and refund
               lanes merging the same day. Measured here rather than carried over from either
               branch, since both moved this figure against a base that predated the other. */
            /* 133 -> 134 on 2026-12-03: `HistoricalTaxOverchargeReport::forStore()`'s single
               `DB::table('orders')` read, scoped on `store_id` at the call site. See the
               reasoning in `RawQueryTenancyInventoryTest`'s per-directory note. */
            /* 134 -> 142 on 2026-12-05, and the +8 is TWO changes, not one -- which is the half
               worth reading, because SEVEN of them had already landed and nothing had said so.

               +1 is `ORD-003`: `OrderFulfilment::stagesFor()`'s single
               `DB::table('order_fulfilment_stages')` read, the batch reader that keeps the
               follow-up centre from doing one query per row.
               `Ord008FulfilmentStageRecordTest::test_the_batch_reader_refuses_another_stores_rows()`
               drives its predicate rather than merely counting the string.

               +7 is `INV-003`, merged in `3d86c11b5` (warehouse-to-warehouse stock transfer), and
               this census was ALREADY RED BY SEVEN before today's slice touched it -- measured, by
               stashing the new statement and re-running: 141 against an expected 134. CLAUDE.md
               records exactly this: `tests/Feature/Tenancy` is in no lane's per-slice set, so a
               lane that adds a raw statement never sees the census move and the red lands on the
               integrator two merges later. It is recorded here rather than quietly absorbed,
               because a figure moved by +8 with one slice named is a figure nobody can audit.

               `$storeLess` is UNCHANGED at 57 through all eight, which is the evidence that none
               of them added cross-tenant exposure: every one names `store_id` at the call site. */
            /* 142 -> 143 [2026-12-05, the `n-catalog` merge]: ONE more raw statement,
               `ProductCollectionResolver::rulesNamingOwnRows()`'s existence check on the row a
               smart-collection rule names. The lane read 134 -> 135 against its own tree and
               said so; 143 is the merged tree's, measured. It carries
               `->where('store_id', (int) $storeId)` and returns `[]` for an unresolvable store
               before it is reached, so it lands in `$scoped` and `$storeLess` is UNCHANGED --
               which is the half worth reading, because it is the evidence that the collections
               feature added no store-less reach. The store id is `getCurrentStore()`, taken from
               the authenticated principal, never `$request->store_id`. */
            /* 143 -> 153 on 2026-12-05 [`PRD-005`, complementary products]: all ten of
               `ProductComplements`' statements, and the figure to read beside it is `$storeLess`,
               which did NOT move -- it stays at 57, so the feature added no store-less reach.

               ONE OF THE TEN SATISFIED THIS CENSUS BY A STRING MATCH RATHER THAN A PREDICATE, AND
               IT WAS FIXED AT INTEGRATION (2026-12-05) RATHER THAN DECLARED. The lane's own note
               here recorded the hazard honestly and then accepted it: this census asks whether the
               statement CONTAINS `store_id`, and `ProductComplements::isProductOfStore()` was
               `DB::table('products')->where('id', $productId)->first(['store_id'])`, which SELECTS
               the column and filters on nothing -- so it landed in `$scoped` while being
               deliberately unfiltered, which is exactly the hazard the `settings` note above
               records and exactly what CLAUDE.md §3 means by a census satisfied by prose about the
               thing it measures.

               An independent authorization review refuted the rationale for leaving it. The claim
               was that an unfiltered read keeps *"no such product"* distinguishable from *"another
               tenant's product"*, which `add()` would refuse with its own reason. **`add()`
               collapses them anyway** -- it answers `NOT_THIS_STORE` whenever the method is false,
               which is equally true of an absent row; no outcome in the vocabulary distinguishes
               the two and no test asserted the distinction. The collation argument did not apply
               either: `products.store_id` is `unsignedBigInteger` and the comparison was integer.
               So the statement is now `->where('store_id', $storeId)->where('id', $productId)
               ->exists()`, which gives the IDENTICAL answer in all four states -- own product,
               foreign product, absent id, orphan null `store_id` -- and the figure below is now
               true rather than true-by-coincidence. `ProductComplementsTest::
               test_another_stores_product_cannot_be_made_a_complement` and
               `::test_a_product_with_no_store_cannot_be_suggested_or_offered` still drive both
               directions. The lesson to carry: when a census credits a statement, read the
               statement -- the figure cannot tell a predicate from a projection. */
            /* 188 -> 189 ON 2026-12-05 [OPS-001, lane G]: ONE new statement, the per-reason
               count in `SaasOperationsProbe::integrationFailureReasons()`. The other five
               `platform_integration_failures` readers did not grow in NUMBER but every one of
               their declared fragments changed, because each gained `->where('kind', $kind)` --
               a reminder that this census reddens on a statement's TEXT and not only on a count,
               which is what caught it rather than a reviewer.

               153 -> 188 ON 2026-12-05 AT INTEGRATION: the whole eleven-lane batch, re-measured
               in ONE pass on the integrated tree rather than summed from the lanes' own reports --
               which is the rule those reports were written under, and the reason it exists is in
               this file's own history: a lane measures on a base that does not carry the other
               lanes' files, so ten correct deltas add up to a wrong total.

               ATTRIBUTED, AND THE ATTRIBUTION CROSS-CHECKS AGAINST A SECOND CENSUS. +35 here:
               `ExchangeDifferenceCollection` +17 (`J330` option C, owner Decision 1),
               `OrderShipments` +13 (`INV-008`, Decision 8), `ReturnWindowPolicy` +3 (`P04-RET-02`,
               Decision 10), `OrderExchange` +1 and `RefundPolicy` +1. `RawQueryTenancyInventoryTest`
               measured +36 over the whole of `app/` in the same pass, and the one extra site is
               `app/Support/Metrics/CouponRedemptionsByCoupon.php` -- outside `app/Services`, so the
               two figures agree exactly where they should and differ exactly where they should.
               Two independent instruments reaching the same split is the check; either one alone
               would have been a number with nothing behind it.

               THE BASELINE WAS VERIFIED RATHER THAN ASSUMED, and the first attempt at that was
               WRONG IN THE DIRECTION THAT EXCUSES WORK: a throwaway worktree at the pre-lane commit
               measured 175 -- i.e. "this census was already red before the lanes, 22 of these are
               inherited" -- because its `vendor` was a symlink to the main checkout and composer's
               classmap carries ABSOLUTE paths, so it loaded and scanned the integrated tree twice.
               Re-measured by applying the scanner's own rule to each tree's own files: the pre-lane
               commit `81bbc7037` holds exactly 153. This census was GREEN before the batch and all
               35 statements are new work.

               189 -> 195 ON 2026-12-05, AT THE LANE B/G INTEGRATION, AND THE SIX AROSE IN A
               COMMIT THAT MERGED TWO DAYS EARLIER THAN THE RUN THAT FOUND THEM. All six are
               `SupportTicketAssignments`' (`SUPPORT-001`, lane B): five store-less and declared
               in `STORE_LESS_BY_DESIGN` with the caller-ownership reason, and ONE scoped -- the
               upsert's insert arm, which names the TICKET's `store_id` in its payload.

               THE REASON THIS WAS LATE IS WORTH MORE THAN THE FIGURE. `tests/Feature/Tenancy` is
               in no lane's per-slice set, so lane B ran a green slice, the integrator ran a green
               post-merge set, and the red only surfaced when a LATER lane's merge happened to be
               verified with this directory included. CLAUDE.md records the same shape costing a
               day when `ReportController`'s raw projections left: "NEITHER guard moved with the
               change -- the red landed on the integrator two merges later." The declaration this
               figure moved with is paired with a CALLER RATCHET
               (`test_every_support_assignment_caller_confines_the_ticket_first`), because this
               test's own failure message says an unratcheted caller is the whole shape of the
               risk and five of the six statements rest on exactly that reason.

               195 -> 202 ON 2026-12-06 [`INV-002`, lane B]: all seven are `StockHolds`', the one
               file that names the stock-hold ledger, and the split is 5 scoped / 2 store-less --
               130 + 72 = 202, so no statement fell between the buckets. THE FIVE ARE NOT ALL THE
               SAME STRENGTH AND THIS CENSUS CANNOT TELL THEM APART, so it is said here rather
               than left to the figure: FOUR really do predicate on `store_id` (the existence
               probe, the `updateOrInsert()` whose match array names it, the holder query, and
               `activeFor()`, which is the one released-or-lapsed predicate every read shares),
               while the FIFTH only SELECTS `store_id` in its column list -- `lockedTarget()`'s
               `products` lock. That one is deliberate and is CLAUDE.md's ask-about-the-row shape:
               the lookup runs WITHOUT a tenant predicate so that "another store's product" and
               "no such product" stay distinguishable to the service, and the three lines beneath
               it compare the row's own `store_id` against the caller's store and answer
               `FOREIGN_PRODUCT`. A predicate there would collapse the two answers into one and
               hand a probing merchant the cheaper reading; it is exactly the "contains the string
               rather than predicating on it" case the `settings` note above records, and it is
               counted in the scoped half for that reason alone.
               `StockHoldLedgerTest::test_another_stores_product_cannot_be_held` drives the
               refusal rather than reading it.

               /*
               202 -> 203 ON 2026-12-06 [`INV-002`, the binding ruling, SAME LANE SAME DAY]: ONE
               more `StockHolds` statement, `storeForProduct()`'s
               `DB::table('products')->where('id', $product)->value('store_id')`, and it is the
               SECOND of the two that only SELECT the column -- so the honest reading of the scoped
               half is now 129 predicates + 2 projections, not 131 predicates. It is counted here
               for the same reason `lockedTarget()`'s lock is, and it is the stronger case: this
               statement's whole PURPOSE is to answer the tenancy question for its caller, so a
               `store_id` predicate on it would be circular -- it would filter by the value it
               exists to return and could then answer only *yes* or *nothing*, which is the
               collapse CLAUDE.md's ask-about-the-row rule forbids.

               WHO COMPARES IT, named rather than left as 'the caller checks':
               `InventoryQuantities::recordedFor()` refuses a variant whose parent's store is not
               the caller's, and `ProductStockService`'s variant limb takes the hold store from it
               instead of from `product_variants.store_id`. Both are the coordinator's own
               instruction of 2026-12-06 -- *"confine through the parent product, which is both the
               safer predicate and the one your own holds path already uses"* -- and
               `StockHoldLedgerTest::test_a_variant_with_no_store_of_its_own_still_reports_the_stock_it_has`
               drives the NULL-store row, which is the one where a column predicate reads 0 for a
               product that has stock. */
            /* 209 -> 210 [2026-12-06, lane B's second merge]: the one `storeForProduct()`
               statement, whose argument the branch's paragraph above makes in full. `$storeLess`
               did NOT move and `$scoped` moved by one: 131 + 79 = 210. The branch measured
               202 -> 203 on its own tree and the two readings agree on the delta, which is the
               bracket rather than the sum. */
            /* 210 -> MEASURED AT LANE M's MERGE [2026-12-06]: fourteen statements arrive with the
               two services that close `P1-SEC-32`'s remaining halves -- `HostControlProof` (the
               DNS-control challenge) and `HostClaimRelease` (the operator's release path). TEN name
               `store_id` and FOUR are primary-key writes keyed on a row the same method just read
               under a `store_id` predicate; all four are declared by name in `STORE_LESS_BY_DESIGN`
               above, with lane M's own reasons kept verbatim. The arriving branch declared
               195 -> 209 against ITS base, which is honest for its tree and is NOT this tree's
               figure: 210 was already the total here after `INV-002`. The number below is what the
               census REPORTS on the merged tree, not 210 + 14, because adding one branch's delta to
               another branch's total is the mistake this file's own history records. */
               /*
               202 -> 207 ON 2026-12-06 [`INV-003`, lane B]: five statements across two files,
               and EVERY ONE OF THE FIVE NAMES `store_id` AS A PREDICATE, so the whole of the +5
               lands in `$scoped` (130 -> 135) and `$storeLess` is UNCHANGED at 72 --
               135 + 72 = 207, so no statement fell between the buckets. THE STORE-LESS FIGURE IS
               THE ONE TO READ: an audit trail that reached two new tables with no tenant
               predicate would have moved THAT one, and the total alone would have risen either
               way. The five are `StockCorrections::record()`'s insert,
               `StockCorrections::forLine()`, `StockCorrections::forProduct()`,
               `StockMovement::forLine()` and `StockMovement::forProductLines()`. Unlike
               `lockedTarget()` above, not one of them is an ask-about-the-row lookup: the store
               arrives as a PARAMETER that `InventoryController::resolveStore()` derived from the
               authenticated principal, never from request input, and the two readers serve the
               merchant-facing stock-history screen.
               WHY THESE TWO TABLES ARE RAW RATHER THAN ELOQUENT, since that is the whole reason
               they are in this census at all: `app/Models/` is asserted against `glob()` by
               `ClaudeMdCachableModelClaimTest`, so no workstream can add a model there without an
               edit to CLAUDE.md's census paragraph, and making a new model `Cachable` to dodge
               that paragraph's exception list reintroduces the stale-read hazard `AuditLog`
               exists to avoid. A record whose entire purpose is to answer "why is this 7 and not
               9" must never be served out of a cache warmed before the write it is explaining. */
               /*
               195 -> 212 ON 2026-12-06 [`SUPPORT-001`, lane I -- the support TEAM desk, a
               different slice from lane B's assignment service above]: all seventeen are
               `App\Services\SupportTeams`', every one store-less and every one declared BY TABLE
               in `STORE_LESS_BY_DESIGN`, because the reason is the schema's rather than any
               statement's -- the three support-team tables carry no `store_id` column and the
               desk's tenant is the OWNER, exactly as lane B's assignment rows are.

               AND THE SAME LATENESS, IN THE SAME DIRECTORY, TWO DAYS LATER. This figure moved
               with the commit that added the service and that commit did not touch this file, so
               this census and `RawQueryTenancyInventoryTest`'s were both red for two commits on
               the lane branch. The paragraph above says why -- `tests/Feature/Tenancy` is in no
               lane's per-slice set -- and it happened again to the lane that had just read it.
               The practical remedy is in the entry rather than in a figure: three statements that
               would have needed a caller ratchet now carry an owner sub-select in their own SQL,
               so the risk this census names is closed at the statement and not at the call. */
            /* 212 -> 214 on 2026-12-06 [`SUPPORT-001`, lane I]: TWO statements, both in
             * {@see \App\Services\SupportTicketAssignments::handOver()} -- the confined ticket's
             * existing assignment row read, then the single update that re-owns it. `$scoped` is
             * UNCHANGED and `$storeLess` moves 87 -> 89, which is the pair that says the hand-over
             * reached no tenant-discriminated table: 125 + 89 = 214. The write deliberately omits
             * `response_due_at`, because `assign()` restamps it and would clear a breach as a side
             * effect of reassigning the late tickets of a colleague who has left. Both statements
             * are declared in `STORE_LESS_BY_DESIGN` and the caller ratchet now covers three
             * callers rather than one. */
            /* 195 -> 199 ON 2026-12-06 [the money lane: `P04-COD-01`'s reconciliation read,
               `P04-P6-05`'s refund rail and `GAP-407`'s capture reconciliation]. ALL FOUR NAME
               `store_id`, so `$scoped` moves by four and `$storeLess` does not move at all --
               which is the pair to read, and the only thing this census is for. One in
               `CodReconciliationReport::forStore()` (`->where('store_id', $storeId)`, the single
               tenant predicate of that whole read, taken from the caller's RESOLVED store and
               never from request input) and three in `GatewayReference`:
               `recordBoundCapture()` writes `store_id` in its insert payload, `referenceFor()`
               and `settledAgainstBalance()` each predicate on it. None needs a
               `STORE_LESS_BY_DESIGN` entry, and the `$undeclared` assertion is still empty.
               FOUND BY A SIBLING LANE'S RUN AND NOT BY THE CHANGE, twice over: this file and the
               two below were red from a commit two slices earlier, because
               `tests/Feature/Tenancy` is in no lane's per-slice set -- the hazard CLAUDE.md
               records, met exactly as described. */
            /* 199 -> 200 ON 2026-12-06 (LATER) [`P04-P6-04`, the double-payout fix]: ONE more
               raw statement, `RefundIntegrityService::refundsInFlightAtTheProvider()`'s read of
               `order_gateway_references`. **IT NAMES `store_id` AS A PREDICATE AND THE STORE COMES
               FROM THE ORDER**, `$order->store_id` -- the order the refund belongs to, which the
               door resolved under `where('store_id', getCurrentStore())` before anything reached
               this method -- never from request input, which CLAUDE.md records as the cause of four
               separate defects. So `$scoped` moves 129 -> 130 and `$storeLess` does NOT move, which
               is the pair this census exists to show.

               A SECOND PREDICATE IS ON `order_id`, AND THE TWO ARE NOT REDUNDANT IN THE SAME WAY.
               `order_id` is a global key, so it alone identifies the row; the `store_id` clause is
               therefore defence in depth rather than the thing that makes the read correct, and a
               mutation removing it is behaviourally EQUIVALENT in `AsyncRefundDoublePayoutTest`
               (measured, and recorded there rather than chased). It is this census that holds it,
               which is the division of labour this file is for -- a behaviour test cannot see a
               redundant tenant predicate, and the `$scoped`/`$storeLess` split is exactly the
               instrument that can. Removing the `order_id` clause, by contrast, IS caught by
               behaviour: `::test_another_orders_refund_in_flight_does_not_reduce_this_ceiling`.

               RAW AND NOT ELOQUENT, DELIBERATELY, for the same two reasons as its sibling eight
               paragraphs above: `order_gateway_references` has no model, and giving it one would
               need an edit to CLAUDE.md's model-caching census (asserted against
               `glob('app/Models/*.php')`) and would serve a CACHED pre-write row to a refund
               ceiling -- the one figure on this path that must be read fresh, since the row it
               reads was written moments earlier by the same request on a double press. */
            /* INTEGRATION 2026-12-06 (lane p-d-money into the integration branch).
               RE-MEASURED on the merged tree by census() (glob app/Services/*.php),
               NOT summed: total=258, scoped=156, storeLess=102 (156+102=258).
               HEAD-alone measured 253/151/102 here -- its 229/146/83 below were STALE,
               the tests/Feature/Tenancy drift CLAUDE.md records (this dir is in no lane's
               per-slice set, so prior lane merges left the figure behind). p-d-money-alone
               measured 200/130/70 (green on its base) and adds exactly +5 scoped / +0
               store-less over HEAD-alone: the four money-lane statements (one in
               CodReconciliationReport::forStore, three in GatewayReference) plus
               P04-P6-04's RefundIntegrityService in-flight read, every one predicating on
               store_id taken from the resolved store or the order, never request input.
               The two branches' own paragraphs are kept whole above with their own-tree
               figures; this tree's figure is the measured one below. */
            /* 258 -> 260 [2026-12-22, R08-3]: `StoreCurrencyChange`'s lock on the store row and its
               read of the store's currency setting. 157 + 103 = 260. */
            260,
            $total,
            "The number of raw query-builder statements in app/Services moved. Every one is "
            . "invisible to every Eloquent global scope, so a new one needs a `store_id` "
            . "predicate written at the call site or a declaration in STORE_LESS_BY_DESIGN.\n  "
            . implode("\n  ", array_keys($storeLess))
        );

        /* 26 -> 28 [P4-F124]: both of OrderEntitlementReversal's statements, and BOTH name
           `store_id` -- so the whole of the +2 lands here and the store-less count below is
           unchanged at 18. That split is the evidence that the change added no cross-tenant
           exposure; the totals above would move either way. */
        /* 34 -> 36 -> 37 on 2026-11-25: `needingAPerson()` and `acknowledge()`, then the reviews'
           net +1 (`answerableById()` replacing those two, plus `reopen()` and `acknowledged()`).
           `$scoped` is UNCHANGED at 31 through all of it, which is the evidence that none of this
           added cross-tenant exposure -- every one of these statements reads or writes
           `plan_purchase_intents`, which has no `store_id` and could not have one, and every one
           addresses its row by primary key or the server-minted reference rather than by anything a
           caller supplied. */
        /* 34 -> 37 on 2026-11-26 [RET-002]: all three of `ReturnInspection`'s statements, and
           `$storeLess` is UNCHANGED at 51 -- the argument for why these three really do predicate
           on `store_id`, rather than merely containing the string the way the two `settings`
           statements above do, is written beside the total. */
        /* 37 -> 56 on 2026-11-27 [`P04-P4-02`]: the whole of `WarehouseInventory`'s +19 lands
           here, and `$storeLess` is UNCHANGED at 51. The argument for why these nineteen really do
           predicate on `store_id`, rather than merely containing the string the way the two
           `settings` statements above do, is written beside the total. */
/* 56 -> 59 on 2026-11-29 [`ORD-008`]: the whole of `OrderFulfilment`'s +3 lands here, and
           `$storeLess` is UNCHANGED at 51. The argument for why these three really do predicate on
           `store_id`, rather than merely containing the string the way the two `settings`
           statements above do, is written beside the total. */
/* 59 -> 60 on 2026-11-30 [`P04-P4-02` hardening, the integrator's own change]: ONE new
           statement, `DB::table(WAREHOUSES)->where('store_id', $storeId)->lockForUpdate()->get()`
           in `WarehouseInventory::updateWarehouse()`, and it lands HERE because it genuinely
           predicates on `store_id` -- the lock exists precisely to serialise two promotions WITHIN
           ONE STORE, so a wider lock would be both wrong and a cross-tenant stall. `$storeLess` is
           UNCHANGED at 51. `createWarehouse()`'s own existence read MOVED inside its transaction
           in the same change and is net zero here.

           WORTH KNOWING FOR THE NEXT INTEGRATOR, because it cost a diagnosis: this census moved on
           a MERGE, and neither branch's own arithmetic could have predicted it. `ORD-008` measured
           281 in the per-directory count on a tree without `J48`, `J48` measured 278 on a tree
           without `ORD-008`, and the integrated tree reads 282 -- CLAUDE.md's "arithmetic over two
           diffs cannot see a third branch" in its exact form. Run the census and read its number. */
/* 56 -> 57 on 2026-11-29 [`J20`]: the whole of that +1 lands here, which is the argument
           written beside the total above. */
                        /* 63 -> 65 on 2026-12-02 [`J53`]: both `WorkspacePreferences` statements,
                           predicated on `(user_id, store_id)` with neither value from a request.
                           `$storeLess` is UNCHANGED at 57, which is the whole argument -- see the
                           total's own note above. */
                        /* 65 -> 76 on 2026-12-02 at integration: ELEVEN more, and the delta is the
                           whole argument. The total moved 122 -> 133 and the scoped half moved by
                           exactly the same eleven, so `$storeLess` is UNCHANGED at 57 -- every
                           statement the returns and refund lanes added names a `store_id`. Measured
                           on the merged tree, since each lane moved these figures against a base
                           that predated the other's. */
                        /* 76 -> 77 on 2026-12-03 [`GAP-143` (a)]:
                           `HistoricalTaxOverchargeReport::forStore()`'s single `DB::table('orders')`
                           read, which names `store_id`, so `$storeLess` is UNCHANGED at 57. */
                        /* 77 -> 85 on 2026-12-05: the whole of the +8 above lands here -- one
                           statement from `ORD-003` and seven from `INV-003`, which had been
                           unreflected since `3d86c11b5`. See the total's own note. */
                        /* 77 -> 78 on 2026-12-05 [`PRD-006`]: the reference-row existence check in
                           `ProductCollectionResolver::rulesNamingOwnRows()`. `$storeLess` is
                           UNCHANGED at 57, which is the evidence that matters — a collections
                           feature that reached a reference table WITHOUT a tenant predicate would
                           move the other figure, and the total alone would have moved either way. */
                        /* 85 -> 86 [2026-12-05, the `n-catalog` merge]: the one
                           `ProductCollectionResolver` site above, which NAMES `store_id`. The
                           figure to read beside it is `$storeLess`, which did NOT move -- a
                           collections feature that reached a reference table without a tenant
                           predicate would have moved that one, and the total alone would have
                           risen either way. */
                        /* 86 -> 96 [2026-12-05, `PRD-005`]: the whole of the +10 above lands
                           here and `$storeLess` is UNCHANGED at 57. Nine of the ten really do
                           predicate on `store_id`; the tenth only SELECTS it, and the total's own
                           note says which and why that one is deliberate. */
                        /* 96 -> 125 and 57 -> 63 in the same pass. THE SECOND FIGURE IS THE ONE
                           TO READ: the six new store-less statements are five of
                           `ExchangeDifferenceCollection`'s and ONE of `OrderShipments`', every one
                           of them declared BY NAME in `STORE_LESS_BY_DESIGN` with its reason -- the
                           `$undeclared` assertion below is empty on this tree, which is what makes
                           64 a roster rather than a tally. 125 + 64 = 189, so the split accounts
                           for the whole total and no statement fell between the two buckets. */
                        /* 125 -> 130 on 2026-12-06 [`INV-002`]: five of `StockHolds`' seven,
                           and the total's own note says which four predicate on `store_id` and
                           which one merely selects it, because this figure cannot distinguish
                           them and the honest reading of the +5 is 4 + 1. */
                        /* UNCHANGED at 130 on 2026-12-06 across the lane-E integration's +7, and
                           the fact that it did not move is the figure to read. See the total's own
                           note above. */
                        /* 130 -> 131 [2026-12-06, lane B's second merge]: `storeForProduct()`.
                           And the branch's own paragraph above is the honest reading of this
                           figure, which is why it was kept whole: 129 predicates + 2 projections,
                           not 131 predicates. This census cannot distinguish the two, and saying
                           so is better than letting the number imply a predicate that is not
                           there. */
                        /* MEASURED AT LANE M's MERGE [2026-12-06]: ten of lane M's fourteen land here, and that
           split is the evidence rather than the total. Every read, every insert and the one
           table-wide listing in `HostControlProof` and `HostClaimRelease` names `store_id`; the
           four that do not are primary-key writes keyed on a row the same method has just read
           under a `store_id` predicate. A feature that reached another tenant's settings rows
           without a predicate would have moved `$storeLess` by fourteen instead of four -- which
           is why the two halves are asserted separately and their sum is checked against the
           total. */
                        /* 130 -> 131 on 2026-12-06 [`INV-002`, the binding ruling]: the whole
                           of the +1 above lands here and `$storeLess` is UNCHANGED at 72 -- which
                           is the figure to read, because a binding predicate that reached the holds
                           table without a tenant discriminator would have moved THAT one. The
                           total's own note says why the new statement is a projection rather than a
                           predicate, and that 131 therefore reads 129 + 2. */
                        /* 130 -> 135 on 2026-12-06 [`INV-003`]: all five of the stock-record
                           statements -- three in `StockCorrections`, two in `StockMovement` --
                           and unlike the `INV-002` +5 directly above, this one needs no 4 + 1
                           reading: every one of the five PREDICATES on `store_id` and not one of
                           them merely selects it. `$storeLess` is UNCHANGED at 72. */
                        /* 125 -> 129 ON 2026-12-06: the money lane's four, every one of them
                           predicating on or writing `store_id` -- see the total's own note. The
                           figure to read beside it is `$storeLess`, which did NOT move. */
                        /* 129 -> 130 ON 2026-12-06 (LATER) [`P04-P6-04`]: the in-flight refund
                           read, which predicates on `store_id` taken from the order. `$storeLess`
                           did NOT move -- see the total's own note. 130 + 70 = 200. */
                        /* INTEGRATION 2026-12-06 (lane p-d-money): RE-MEASURED 156 on
                           the merged tree. HEAD-alone was 151 here (its 146 below was
                           stale); p-d-money's five money-lane statements all PREDICATE on
                           store_id, so the whole +5 lands here and $storeLess is
                           UNCHANGED at 102. 156 + 102 = 258. */
        $this->assertSame(157, $scoped, 'statements naming store_id');
        /* 64 -> 70 ON 2026-12-05 [`SUPPORT-001`, lane B, measured at the lane B/G integration]:
           ALL SIX of that lane's new statements land here and `$scoped` did NOT move, which is
           the pair to read. Five are store-less in fact, by CALLER OWNERSHIP, and the sixth only
           looks store-less because its predicate is in an insert payload. Every one is declared
           by name with its reason, and the five that rest on "the caller checks" are ratcheted by
           `test_every_support_assignment_caller_confines_the_ticket_first()`. 125 + 70 = 195, so (212 and 87 after the team desk below)
           the split still accounts for the whole total and no statement fell between the buckets. */
        /* 70 -> 72 ON 2026-12-06 [`INV-002`]: both of `StockHolds`' store-less statements,
           each declared by name above on its own argument -- the hold's subject read and the
           variant lock, which are not the same reason. The figure to read beside it is `$scoped`,
           which moved by five in the same pass: a reservation ledger that reached the holds table
           with no tenant predicate would have moved THIS figure by seven, and the total alone
           would have risen either way. 130 + 72 = 202. */
        /* 72 -> 79 ON 2026-12-06 [`P04-P2-02`]: all seven of the lane-E integration's new
           statements land here and `$scoped` did NOT move. Five of the seven are on tables with no
           `store_id` COLUMN, so for those "scope it" is not one of this census's two options at
           all; the confinement is the coupon row the statements are keyed on, resolved with an
           explicit `store_id` predicate one statement above them in the same two classes. Declared
           as a block above with that argument written once. 130 + 79 = 209. */
        /* AND THIS BRANCH'S OWN PARAGRAPH FOLLOWS, KEPT WHOLE AND WITH ITS FIGURES NOT TAKEN. It
           measured STILL 72 after the binding ruling against a base carrying none of the merges
           above, and the argument in it is the part that matters and is true of the merged tree
           too: the gate's own predicate is a `whereRaw()` on a query the CALLER already owns
           rather than a new `DB::table()` statement, and the tenant it binds is the store the
           caller resolved -- so the binding ruling added no store-less statement at all. Its
           "131 + 72 = 203" is its own tree's arithmetic; this tree's is above. */
        /* MEASURED AT LANE M's MERGE [2026-12-06]: the four primary-key writes declared above.
           The two halves must still sum to the total; if they do not, a statement fell between the
           buckets and neither figure means anything. */
        /* UNCHANGED AT 72 ON 2026-12-06 [`INV-003`]: the stock-correction record and the two
           stock-history readers added five raw statements and this roster did not move, because
           every one of the five predicates on `store_id`; `$scoped` went 130 -> 135 and
           135 + 72 = 207. That an audit trail added nothing HERE is the fact worth reading -- the
           total would have risen either way. */
        /* 70 -> 87 ON 2026-12-06 [`SUPPORT-001`, lane I -- the support TEAM desk, which is a
           different slice from lane B's assignment service a few entries above]: ALL SEVENTEEN of
           its statements land here and `$scoped` did NOT move, which is the pair to read -- a
           support-desk feature that had reached a tenant-discriminated table without a predicate
           would have moved the other figure instead. Every one is declared by table in
           `STORE_LESS_BY_DESIGN` with the schema reason and the three predicate shapes, and the
           three that rested on caller discipline now carry an owner sub-select in their own SQL
           rather than a caller ratchet. 125 + 87 = 212, so the split still accounts for the whole
           total and no statement fell between the buckets.

           212 -> 214 AND 87 -> 89 on 2026-12-06 [`SUPPORT-001`, lane I]: the hand-over writer,
           {@see \App\Services\SupportTicketAssignments::handOver()}, is TWO statements -- the
           confined ticket's existing row read, then the one update. Both are store-less and both
           are declared in `STORE_LESS_BY_DESIGN` (the second one newly, the first by the fragment
           that already covered `forTicket()`'s read). `$scoped` did NOT move, which is the pair to
           read: a hand-over that had reached a tenant-discriminated table without a predicate would
           have moved the other figure instead. 125 + 89 = 214.

           AND IT WAS RED BEFORE THIS EDIT, which is worth recording rather than smoothing over:
           the figure moved with the commit that added the service on 2026-12-06 and that commit
           did not move it here, so this census and its sibling in
           `RawQueryTenancyInventoryTest` were both failing for two commits. CLAUDE.md names
           exactly this -- a census red that lands on the integrator two merges later -- and it was
           found by running the tenancy suites for an unrelated slice. */
        /* UNCHANGED AT 70 ON 2026-12-06 while the total moved 195 -> 199, and that is the whole
           evidence: four raw statements were added to `app/Services` and not one of them can
           reach another tenant's row. 129 + 70 = 199, so the split still accounts for the whole
           total and nothing fell between the buckets.
           STILL UNCHANGED AT 70 ON 2026-12-06 (LATER) while the total moved 199 -> 200: the one
           statement `P04-P6-04` added predicates on `store_id`, so it lands in `$scoped` and needs
           no `STORE_LESS_BY_DESIGN` entry. 130 + 70 = 200. */
        /* INTEGRATION 2026-12-06 (lane p-d-money): RE-MEASURED 102 on the merged tree.
           HEAD-alone was already 102 here (its 83 below was stale); p-d-money adds ZERO
           store-less statements -- its five money-lane additions all name store_id --
           so this roster is UNCHANGED while $scoped moved 151 -> 156. 156 + 102 = 258.
           Every one of the 102 is still covered by STORE_LESS_BY_DESIGN (the declaration
           test asserts it); the money lane needed no new entry. */
        $this->assertCount(103, $storeLess, 'statements naming store_id nowhere');
    }

    public function test_every_store_less_service_statement_is_declared_with_its_reason(): void
    {
        [, , $storeLess] = $this->census();

        $undeclared = [];

        foreach ($storeLess as $site => $statement) {
            $matched = false;

            foreach (array_keys(self::STORE_LESS_BY_DESIGN) as $fragment) {
                if (str_contains($this->normalise($statement), $this->normalise($fragment))) {
                    $matched = true;
                    break;
                }
            }

            if (! $matched) {
                $undeclared[] = $site;
            }
        }

        $this->assertSame(
            [],
            $undeclared,
            "A raw statement in app/Services names `store_id` nowhere and is not declared in "
            . "STORE_LESS_BY_DESIGN. Either scope it, or declare it there WITH THE REASON it must "
            . "be wider than one tenant — and if the reason is 'the caller checks', add a caller "
            . "ratchet like the one for the wallet-moving methods, because an unratcheted caller "
            . "is the whole shape of this risk.\n  " . implode("\n  ", $undeclared)
        );
    }

    /**
     * NO DECLARED FRAGMENT MAY CREDIT STATEMENTS IN TWO DIFFERENT SERVICES.
     *
     * `STORE_LESS_BY_DESIGN` is keyed on statement TEXT with no file beside it, and service classes
     * share their vocabulary: `self::TABLE`, `self::LINES`, `$values`, `$rows`. So a fragment
     * written about one service can match another's statement and approve it with prose about a
     * different table — and the approval is SILENT, because the undeclared-sites assertion is the
     * only thing that makes somebody read the code.
     *
     * THIS IS NOT HYPOTHETICAL. Measured 2026-12-05: `"DB::table(self::TABLE)->insert"`, written
     * for `PlanPurchaseIntent` ("a plan sale belongs to a USER and the platform, not to a store"),
     * was crediting `SupportTicketAssignments`' assignment insert. It was found only because the
     * total moved +6 while five sites were reported undeclared, i.e. by arithmetic rather than by
     * the instrument. This test is the instrument.
     *
     * A FRAGMENT MATCHING TWO STATEMENTS IN THE SAME FILE IS FINE and is used deliberately — one
     * entry covers the assignment row read by both the upsert probe and `forTicket()`. The defect
     * is crossing a FILE, because that is where the reason stops being about the statement.
     */
    public function test_no_declared_fragment_credits_statements_in_two_different_services(): void
    {
        [, , $storeLess] = $this->census();

        $spread = [];

        foreach (array_keys(self::STORE_LESS_BY_DESIGN) as $fragment) {
            $files = [];

            foreach ($storeLess as $site => $statement) {
                if (str_contains($this->normalise($statement), $this->normalise($fragment))) {
                    $files[strtok($site, ':')] = true;
                }
            }

            if (count($files) > 1) {
                $spread[$fragment] = array_keys($files);
            }
        }

        $this->assertSame(
            [],
            $spread,
            "A declaration in STORE_LESS_BY_DESIGN credits store-less statements in MORE THAN ONE "
            . "service, so at least one statement is approved by a reason written about a "
            . "different table — and nothing else in this file can see that, because the "
            . "undeclared-sites assertion is satisfied either way. Narrow the fragment until it "
            . "identifies one service's statement (include the next distinguishing token), and "
            . "give the other statement its own entry with its own reason.\n  "
            . implode("\n  ", array_map(
                fn ($f, $files) => $f . '  ->  ' . implode(', ', $files),
                array_keys($spread),
                $spread
            ))
        );
    }

    public function test_no_declaration_outlives_the_statement_it_describes(): void
    {
        [, , $storeLess] = $this->census();

        $found = array_map(fn ($s) => $this->normalise($s), array_values($storeLess));
        $stale = [];

        foreach (array_keys(self::STORE_LESS_BY_DESIGN) as $fragment) {
            $normalised = $this->normalise($fragment);
            $hit = false;

            foreach ($found as $statement) {
                if (str_contains($statement, $normalised)) {
                    $hit = true;
                    break;
                }
            }

            if (! $hit) {
                $stale[] = $fragment;
            }
        }

        $this->assertSame(
            [],
            $stale,
            'A STORE_LESS_BY_DESIGN declaration no longer matches any statement. If the statement '
            . 'was scoped or deleted, delete its declaration too — a stale exemption is how the '
            . "next unscoped statement hides.\n  " . implode("\n  ", $stale)
        );
    }

    /**
     * A file's PHP source with every comment, docblock AND STRING LITERAL removed.
     *
     * Same shape as `DeliveryBoyScopeTest`'s and `OrderWriteCensus`'s for the comment half, so the
     * three agree about what "the code says" means.
     *
     * THE STRING HALF WAS ADDED 2026-12-01 for the same reason the comment half exists, and after
     * the same false positive: a method name in a `Log::warning` payload's `reason` is prose, and
     * a string cannot call a method any more than a comment can. Pinned in both directions by
     * {@see test_the_caller_detector_reads_code_and_not_prose()} -- including that a real call
     * still survives the strip, because a name immediately followed by `(` cannot be inside a
     * string literal.
     */
    private function sourceWithoutComments(string $file): string
    {
        $out = '';

        foreach (token_get_all((string) file_get_contents($file)) as $token) {
            if (is_array($token)) {
                if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
                    continue;
                }
                $out .= $token[1];
                continue;
            }
            $out .= $token;
        }

        return $out;
    }

    /**
     * THE CONTAINMENT. `markFinancialAsPaid`/`markFinancialAsUnpaid` move
     * `store_wallets.total_income`, and they take a bare `int`. They are safe only because their
     * single caller verifies the row's ownership first.
     */
    /**
     * THE CALLER DETECTOR IGNORES A METHOD NAME THAT IS ONLY PROSE — AND A STRING IS PROSE TOO.
     *
     * This test's own docblock below records being bitten once already: the detector read
     * `file_get_contents()` and reported `OrderEntitlementReversal` as a new caller of
     * `markFinancialAsUnpaid()` because its DOCBLOCK explained why it deliberately does not call
     * it. Comments were stripped for that, with the argument that *a comment cannot call a method*.
     *
     * **THE SAME ARGUMENT COVERS A STRING LITERAL, AND THE SAME FALSE POSITIVE ARRIVED THROUGH ONE
     * ON 2026-12-01.** `RefundIntegrityService::amountActuallyPaid()` names
     * `markFinancialAsPaid()` in the `reason` field of a `Log::warning` payload — prose about the
     * recording gap that is the whole reason the bound reads `orders.payment_status` as well
     * (`F4`). Comment-stripping leaves a string untouched, so the ratchet fired on a file that
     * calls neither method, and its failure message asks the reader to prove the ownership of a
     * call site that does not exist.
     *
     * NOTHING IS LOST BY STRIPPING STRINGS, and that is the test below rather than an assurance.
     * The detector looks for the name IMMEDIATELY FOLLOWED BY `(`. In every spelling where a
     * method name legitimately lives in a string -- `call_user_func([$x, 'markFinancialAsPaid'])`,
     * `$this->{'markFinancialAsPaid'}()` -- the quote sits between the name and the parenthesis, so
     * the pattern never matched it in the first place. A real call is bare code and survives.
     *
     * A FALSE POSITIVE HERE IS NOT HARMLESS, in this test's own words: it trains a reader to
     * resync the expected list without looking, which is how a REAL new caller would later slip
     * through. So both directions are driven on a fixture.
     */
    public function test_the_caller_detector_reads_code_and_not_prose(): void
    {
        $fixture = tempnam(sys_get_temp_dir(), 'sl') . '.php';

        file_put_contents($fixture, <<<'PHP'
<?php
class ProseOnly
{
    /** This docblock names markFinancialAsPaid() and calls nothing. */
    public function explain(): array
    {
        // A line comment naming markFinancialAsUnpaid() as well.
        return ['reason' => 'markFinancialAsPaid() returns before writing when settled'];
    }
}
PHP);

        $prose = $this->sourceWithoutComments($fixture);

        foreach (['markFinancialAsPaid', 'markFinancialAsUnpaid'] as $method) {
            $this->assertStringNotContainsString($method . '(', $prose,
                'the detector must not see ' . $method . '() in a docblock, a line comment or a '
                . 'STRING LITERAL. A file that only writes about the method is not a caller, and '
                . 'reporting it as one asks the reader to verify a call site that does not exist.');
        }

        file_put_contents($fixture, <<<'PHP'
<?php
class RealCaller
{
    public function go(App\Services\OrderFinancialService $s, int $id): void
    {
        $s->markFinancialAsPaid($id);
    }
}
PHP);

        $this->assertStringContainsString('markFinancialAsPaid(', $this->sourceWithoutComments($fixture),
            'THE OTHER DIRECTION, and without it the strip above could be satisfied by removing '
            . 'everything: a real call is bare code and must still be seen.');

        @unlink($fixture);
    }

    /**
     * `SUPPORT-001` — THE CALLER RATCHET THE ASSIGNMENT DECLARATIONS DEPEND ON.
     *
     * `SupportTicketAssignments`' five raw statements name `store_id` nowhere and are declared in
     * `STORE_LESS_BY_DESIGN` with the reason *"the caller has already confined the ticket"*. This
     * test's sibling says in terms what that reason costs: **"if the reason is 'the caller
     * checks', add a caller ratchet, because an unratcheted caller is the whole shape of this
     * risk."** This is that ratchet, and it asserts two separate things, because either alone
     * passes while the risk is live:
     *
     *   1. **WHO the callers are.** A new one appearing is the event to catch — the service takes
     *      a bare `int $ticketId` and will read, overwrite or DELETE whatever row it names.
     *   2. **THAT each caller still confines.** Pinning the caller list alone would stay green if
     *      somebody inside `SupportTicketController` replaced the confinement with
     *      `SupportTicket::find($id)` — which looks equivalent and is not: `SupportTicket` is in
     *      `scoped_models`, but `null_tenant => 'open'` means the global scope adds NO predicate
     *      for a principal that resolves no tenant, so `find()` would reach every desk's tickets.
     *
     * Keyed on the METHOD and on a confinement SHAPE, never on a line number — CLAUDE.md records a
     * `\Log::warning` that moved 82 lines and was reported as undocumented because the key rotted
     * rather than the entry.
     */
    public function test_every_support_assignment_caller_confines_the_ticket_first(): void
    {
        $callers = [];

        foreach ($this->firstPartyPhpFiles() as $file) {
            if (str_ends_with($file, 'app/Services/SupportTicketAssignments.php')) {
                continue; // its own declarations and internal calls
            }

            $source = $this->sourceWithoutComments($file);

            foreach (['::forTicket(', '::forget(', '::assign(', '::slaStateFor('] as $entry) {
                if (str_contains($source, 'SupportTicketAssignments' . $entry)) {
                    $callers[] = str_replace(base_path() . '/', '', $file);
                    break;
                }
            }
        }

        sort($callers);

        $this->assertSame(
            /* ONE -> THREE on 2026-12-06 [`SUPPORT-001`, lane I]: the support QUEUE, which is the
               desk's own view of its work and the hand-over used when a staff member leaves. Each
               new caller's confinement is proved BELOW in its own shape rather than assumed from
               its presence in this list, because the two shapes genuinely differ: the controller
               resolves ticket ids from a confined query, and the service never resolves one at all
               -- it is HANDED the confined builder and reads ids out of its own rows. Listing a
               caller without proving its shape is the half of this ratchet that would stay green
               while the risk was live, which this test's own docblock says in terms. */
            [
                'app/Http/Controllers/SupportQueueController.php',
                'app/Http/Controllers/SupportTicketController.php',
                'app/Services/SupportQueue.php',
            ],
            $callers,
            'SupportTicketAssignments reads, overwrites and DELETES the assignment row of whatever '
            . 'ticket id it is handed, with no store predicate of its own — which is declared in '
            . 'STORE_LESS_BY_DESIGN on the ground that the CALLER has already confined the ticket. '
            . 'A NEW CALLER HAS APPEARED. Before this test goes green again, prove that caller '
            . 'resolves the ticket through `confineToTenant(SupportTicket::query(), $storeIds)` '
            . '(or an equivalent explicit predicate) and REFUSES when it answers null. A bare '
            . '`SupportTicket::find($id)` is NOT equivalent: `null_tenant => \'open\'` makes the '
            . 'global scope add no predicate for a principal that resolves no tenant.'
        );

        $caller = $this->sourceWithoutComments(
            base_path('app/Http/Controllers/SupportTicketController.php')
        );

        /*
         * THE CONFINEMENT ITSELF, and the count matters: the four reaching call sites (`edit`,
         * `destroy`, `assign` and the conversation store) each resolve their own ticket, so a
         * single surviving confinement elsewhere in the file must not satisfy this.
         */
        $confinements = preg_match_all(
            '/confineToTenant\(\s*SupportTicket::query\(\)\s*,\s*\$storeIds\s*\)\s*->find\(/',
            $caller
        );

        $this->assertGreaterThanOrEqual(
            4,
            $confinements,
            'SupportTicketController no longer resolves its tickets through '
            . 'confineToTenant(SupportTicket::query(), $storeIds)->find(...) at every site that '
            . 'reaches SupportTicketAssignments. THIS IS THE CHECK THE WHOLE SERVICE DEPENDS ON: '
            . 'without it the ticket id handed to forget() is unverified, and a merchant can '
            . 'delete another desk\'s assignment. Measured 4 on 2026-12-05.'
        );

        $this->assertSame(
            $confinements,
            preg_match_all('/if \(! ?\$ticket\) \{|if\(\$ticket\)|if \(! ?\$ticket\)/', $caller),
            'every confined ticket lookup in SupportTicketController used to be followed by a '
            . 'guard on the null it can return, and the counts no longer agree. A lookup whose '
            . 'null is not guarded reaches the service with a 0 id at best and dereferences null '
            . 'at worst; either way the confinement stopped being a refusal.'
        );

        /* -------------------------------------------------------------------------------------- */
        /*  CALLER 2 — `SupportQueueController`, WHICH RESOLVES ITS IDS FROM A CONFINED QUERY      */
        /* -------------------------------------------------------------------------------------- */

        $queueController = $this->sourceWithoutComments(
            base_path('app/Http/Controllers/SupportQueueController.php')
        );

        $this->assertSame(
            2,
            preg_match_all(
                '/confineToTenant\(\s*SupportTicket::query\(\)\s*,\s*\$storeIds\s*\)/',
                $queueController
            ),
            'SupportQueueController has two doors and each must build its ticket set through '
            . 'confineToTenant(SupportTicket::query(), $storeIds): the queue screen hands that '
            . 'builder to SupportQueue, and the hand-over plucks ids from it and skips any ticket '
            . 'the intersection does not contain. A `from` naming another tenant\'s user therefore '
            . 'intersects to nothing. If this count fell, one of the two doors is resolving ticket '
            . 'ids from somewhere other than the acting principal\'s own stores.'
        );

        $this->assertSame(
            2,
            preg_match_all('/if \(\$storeIds === \[\]\) \{/', $queueController),
            'each door must REFUSE when the acting principal resolves no store, rather than '
            . 'proceeding with an empty predicate. `null_tenant => \'open\'` means an empty set is '
            . 'not a narrow query, so a missing refusal here is the whole table.'
        );

        /* -------------------------------------------------------------------------------------- */
        /*  CALLER 3 — `SupportQueue`, WHICH NEVER RESOLVES A TICKET AND MUST NOT START            */
        /* -------------------------------------------------------------------------------------- */

        $queueService = $this->sourceWithoutComments(base_path('app/Services/SupportQueue.php'));

        $this->assertStringContainsString(
            'Builder $tickets',
            $queueService,
            'SupportQueue must be HANDED the confined builder and must not take a bare store id, '
            . 'an owner id alone, or a list of ticket ids. Its `$ownerId` parameter keys the TEAM '
            . 'routing rule, not the tickets.'
        );

        $this->assertSame(
            0,
            substr_count($queueService, 'SupportTicket::'),
            'SupportQueue builds NO query of its own against SupportTicket — every ticket it reads '
            . 'comes from `(clone $tickets)`, the builder its caller confined. The moment this '
            . 'service writes `SupportTicket::query()` or `SupportTicket::find()` it stops '
            . 'inheriting the caller\'s predicate and becomes a second, unratcheted door onto the '
            . 'assignment writer: `SupportTicket` is in `scoped_models`, but `null_tenant => '
            . '\'open\'` adds no predicate for a principal that resolves no tenant. Measured 0 on '
            . '2026-12-06; the only mentions of the class in this file are in prose.'
        );
    }

    public function test_each_wallet_moving_method_has_exactly_one_ownership_verified_caller(): void
    {
        foreach (self::WALLET_MOVING_METHODS as $method) {
            $callers = [];

            foreach ($this->firstPartyPhpFiles() as $file) {
                if (str_ends_with($file, 'app/Services/OrderFinancialService.php')) {
                    continue; // its own declaration and internal call
                }

                /*
                 * COMMENTS STRIPPED BEFORE MATCHING, because a comment cannot call a method.
                 *
                 * This read `str_contains(file_get_contents($file), $method . '(')` and therefore
                 * counted any file that so much as NAMED one of these methods in prose. That is
                 * not a hypothetical: `App\Services\OrderEntitlementReversal` was reported as a new
                 * caller of `markFinancialAsUnpaid()` purely because its docblock explains why it
                 * deliberately does NOT use that method — i.e. the ratchet fired on documentation
                 * of the very containment it exists to protect.
                 *
                 * A false positive here is not harmless. It trains a reader to resync the expected
                 * list without looking, which is exactly how a REAL new caller would later slip
                 * through. Narrowing the detector to code makes the assertion mean what its own
                 * message says.
                 *
                 * THE SAME TECHNIQUE IS ALREADY USED IN THIS REPOSITORY for the same reason --
                 * `DeliveryBoyScopeTest.php:508` and `tests/Support/Commerce/OrderWriteCensus.php:504`
                 * both drop `T_COMMENT` / `T_DOC_COMMENT` before matching, and the CI scripts strip
                 * XML comments before grepping `phpunit.xml` because "a commented-out override
                 * satisfies a naive grep while doing nothing".
                 *
                 * THIS DOES NOT WEAKEN THE RATCHET. A real call site is code and survives the
                 * strip; only prose is removed. A caller that tried to hide inside a comment would
                 * not execute.
                 */
                $source = $this->sourceWithoutComments($file);

                if (str_contains($source, $method . '(')) {
                    $callers[] = str_replace(base_path() . '/', '', $file);
                }
            }

            $this->assertSame(
                ['app/Http/Controllers/StoreFinanceController.php'],
                $callers,
                $method . '() moves store_wallets.total_income and takes a bare int financial id. '
                . 'A NEW CALLER HAS APPEARED. Before this test goes green again, prove that caller '
                . 'resolves the financial row from the AUTHENTICATED principal\'s store — '
                . '`->where(\'store_id\', getCurrentStore())` or equivalent — and not from request '
                . 'input. A predicate built from `$request->store_id` is not a tenant check; it '
                . 'only compares the caller\'s own two values, and that pattern has produced four '
                . 'separate defects in this codebase.'
            );
        }

        // And the caller still does what makes the five raw statements safe.
        $caller = (string) file_get_contents(base_path('app/Http/Controllers/StoreFinanceController.php'));

        $this->assertStringContainsString(
            "canFinance('Edit Finance Payment Status')",
            $caller,
            'the permission gate in front of the wallet-moving path is gone'
        );

        $this->assertMatchesRegularExpression(
            "/DB::table\('store_order_financials'\)\s*->where\('id', \\\$id\)\s*->where\('store_id', \\\$storeId\)/",
            $caller,
            'StoreFinanceController::updateFinancialPaymentStatus no longer loads the financial '
            . 'row scoped to the caller\'s own store. THIS IS THE CHECK THE WHOLE SERVICE DEPENDS '
            . 'ON: without it, the id reaching markFinancialAsPaid() is unverified and a merchant '
            . 'can move another store\'s wallet balance.'
        );

        $this->assertMatchesRegularExpression(
            '/\$storeId\s*=\s*getCurrentStore\(\)/',
            $caller,
            'the store used in that predicate must come from the authenticated principal '
            . '(getCurrentStore()), never from request input'
        );
    }

    public function test_the_owned_path_inventory_still_does_not_reach_this_directory(): void
    {
        /*
         * The premise of this whole file, asserted rather than assumed — and asserted so that the
         * day somebody DOES extend `OwnedPathRawQueryInventoryTest` to `app/Services`, this test
         * fails and tells them these declarations are now duplicated there.
         */
        $owned = (string) file_get_contents(
            base_path('tests/Feature/Tenancy/OwnedPathRawQueryInventoryTest.php')
        );

        $this->assertStringNotContainsString(
            "'app/Services/GatewayReference.php'",
            $owned,
            'OwnedPathRawQueryInventoryTest now classifies a service file. If its scan has been '
            . 'extended to app/Services, this file\'s declarations belong there instead of being '
            . 'maintained twice — move them and delete this test.'
        );
    }

    // ------------------------------------------------------------------ the scanner

    /** @return array{0:int,1:int,2:array<string,string>} total, scoped, store-less by site */
    private function census(): array
    {
        $total = 0;
        $scoped = 0;
        $storeLess = [];

        foreach (glob(base_path('app/Services/*.php')) ?: [] as $file) {
            $lines = file($file) ?: [];

            foreach ($lines as $index => $line) {
                $trimmed = ltrim($line);

                if (str_starts_with($trimmed, '//') || str_starts_with($trimmed, '*')
                    || str_starts_with($trimmed, '/*')) {
                    continue;
                }

                if (! preg_match(self::RAW_PATTERN, $line)) {
                    continue;
                }

                $total++;
                $statement = $this->statementFrom($lines, $index);
                $site = str_replace(base_path() . '/', '', $file) . ':' . ($index + 1);

                if (str_contains($statement, 'store_id')) {
                    $scoped++;
                } else {
                    $storeLess[$site] = $statement;
                }
            }
        }

        return [$total, $scoped, $storeLess];
    }

    /** The whole statement a site begins, so a predicate on a later line is not missed. */
    private function statementFrom(array $lines, int $index): string
    {
        $statement = '';

        for ($i = $index; $i < min($index + 25, count($lines)); $i++) {
            $statement .= $lines[$i];

            if (preg_match('/;\s*$/', rtrim($lines[$i]))) {
                break;
            }
        }

        return $statement;
    }

    /** Whitespace-insensitive, so a reformat does not invalidate a declaration. */
    private function normalise(string $text): string
    {
        return (string) preg_replace('/\s+/', ' ', trim($text));
    }

    /** @return string[] */
    private function firstPartyPhpFiles(): array
    {
        $files = [];

        foreach (['app', 'routes', 'database', 'config'] as $dir) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(base_path($dir), \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterator as $entry) {
                if ($entry->isFile() && $entry->getExtension() === 'php') {
                    $files[] = $entry->getPathname();
                }
            }
        }

        sort($files);

        return $files;
    }
}
