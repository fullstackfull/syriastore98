<?php

namespace Tests\Feature\Tenancy;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;

/**
 * R4-05, THE RAW-QUERY HALF -- the inventory the brief asks to be continued.
 *
 * NO ELOQUENT GLOBAL SCOPE CAN EVER REACH THESE SITES. `DB::table()` and friends build their own
 * query from nothing, so `App\Scopes\StoreScope` is not consulted -- proven by execution rather
 * than assumed in EnforcedModelIsolationTest::test_raw_db_table_queries_bypass_the_scope_entirely.
 * The only possible remedy at such a site is an explicit `store_id` predicate written there, and
 * the files those sites live in belong to other workstreams, so THE INVENTORY IS THE DELIVERABLE.
 *
 * ResidualTenancyExposureTest already inventories the raw sites in THIS workstream's own files,
 * at file:line precision. This suite covers the rest of the codebase -- app/ and packages/ -- at
 * PER-TABLE precision, which is the right granularity for a set this size: a file:line ratchet
 * over 136 sites in other agents' files would go red on every unrelated edit above them and
 * would be deleted within a phase.
 *
 * ============================================================================================
 *  WHAT IS MEASURED, AND THE TWO LIMITS OF THE MEASUREMENT, STATED UP FRONT.
 * ============================================================================================
 *
 * For each `DB::table('literal')` site, the whole STATEMENT is read -- the matched line plus
 * following lines up to the first `;`, capped at 25 lines -- and classified by whether the word
 * `store_id` appears anywhere in it. Comment and docblock lines are skipped so documentation
 * cannot satisfy its own ratchet.
 *
 * LIMIT 1. `store_id` appearing in the statement does NOT prove the predicate is CORRECT. It
 * proves only that the author was aware of the discriminator. A site that filters on a store id
 * taken from the request without an ownership check still has an IDOR, and this inventory counts
 * it as "aware". So the `no-store_id` column is a LOWER BOUND on the exposure, never an upper one.
 *
 * LIMIT 2. Only `DB::table('literal')` is attributable to a table. A site built from a variable
 * (`DB::table($table)`) cannot be, and those are counted in the overall raw-entry-point total
 * below but not in the per-table breakdown. The slug-uniqueness helper is exactly that shape and
 * is already inventoried at file:line in ResidualTenancyExposureTest.
 *
 * Neither limit is a reason not to measure. An exact, reproducible lower bound that moves when
 * the code moves is worth more than an estimate, and both limits are recorded so no reader can
 * mistake this for a clean bill of health.
 */
class RawQueryTenancyInventoryTest extends SecurityTestCase
{
    use RefreshDatabase;

    /**
     * Every raw query ENTRY POINT in app/ and packages/, regardless of whether its table is a
     * literal. `DB::raw()` is excluded on purpose: it is a select EXPRESSION inside an Eloquent
     * builder, and the surrounding query still carries its scopes, so conflating the two would
     * overstate this inventory.
     */
    /*
     * THE NAME'S NUMBER IS STALE AND IS LEFT ALONE DELIBERATELY. It said 168 when written; the
     * measured total has since moved to 223 through eleven recorded changes, each with its reason
     * in the notes below. The name is an IDENTITY -- `.github/known-test-outcomes.json` and the
     * gate script match tests by `Class::method` -- so renaming it to chase the number would change
     * that identity for no behavioural gain. The assertions carry the real figures.
     */
    public function test_the_raw_entry_point_totals_are_the_measured_one_hundred_and_sixty_eight(): void
    {
        $perDir = [];

        foreach (['app', 'packages'] as $dir) {
            $perDir[$dir] = count($this->rawEntryPoints($dir));
        }

        // 112, DOWN FROM 114, AND THE DELTA IS TWO DELETED SITES -- P01-SEC-14 WORK PACKAGE C.
        //
        // Both were in app/Http/Controllers/Api/ApiController.php::notify_user, and both are
        // GONE rather than rewritten:
        //
        //     $NotifyUser = DB::table('notify_users')
        //         ->where('user_id', $request->user_id)
        //         ->where('product_id', $request->product_id)
        //         ->where('store_id', $store->id)
        //         ->first();                                          // the `aware` one
        //     $NotifyUser = DB::table('notify_users')->insert($values);  // the unscoped one
        //
        // THIS IS A REDUCTION IN RAW EXPOSURE, NOT A RELAXED RATCHET. The handler stored a
        // caller-supplied `user_id` as the subscriber of a back-in-stock notification, and the
        // consumer of that row sends an FCM push to the matching `users` row -- so a shopper
        // could enlist an arbitrary platform user as the recipient. `notify_users.user_id`
        // carries a foreign key to `users`, so a storefront customer's own id is not storable
        // there at all: there is no correct value this handler could have written. It now fails
        // closed (store-scoped product lookup, log, refusal envelope) and the write block was
        // deleted outright rather than left after a `return`, because dead code reads as a live
        // fallback. The schema decision that would let the feature work is an owner item --
        // see S22 in docs/security/P01-SECURITY-WORK-QUEUE.md -- and when it is taken, the
        // replacement write belongs in this inventory again, with a store predicate.
        //
        // The refusal and the absence of the write are asserted by
        // tests/Feature/Security/ResidualSafetyCorrectionsTest.
        //
        // THE PRECEDING DELTA, PRESERVED VERBATIM: 114, UP FROM 113, AND THE DELTA IS ONE ADDED
        // SITE -- P01-SEC-2.
        //
        // app/Http/Middleware/OrderDocumentAccessGuard.php, in handle()
        //
        //     $row = DB::table($target['table'])
        //         ->where('id', $orderId)
        //         ->first(['store_id', 'customer_id']);
        //
        // IT IS DELIBERATELY UNSCOPED, AND THAT IS THE POINT RATHER THAN AN OVERSIGHT. The
        // statement's job is to FETCH the discriminator so the guard can compare it against the
        // caller's tenant and refuse; a `where('store_id', getCurrentStore())` predicate here
        // would turn "another merchant's order" into "no such order" and lose the ability to
        // distinguish a cross-tenant request from a malformed one at all. The tenant control is
        // the comparison in OrderDocumentAccessGuard::authorises(), two lines later, and it
        // fails closed when either side's store is empty.
        //
        // It is raw rather than Eloquent for the same reason the BulkDeleteTenantGuard sites
        // below are: one target table (`auction_product_orders`) belongs to a module class that
        // does not exist when that module is not loaded, and `Order` carries neither the
        // tenancy trait nor an entry in config/tenancy.php's scoped_models allowlist, so an
        // Eloquent read would add no predicate while implying one.
        //
        // The PER-TABLE breakdown below is unchanged by it, correctly: it is
        // `DB::table($target['table'])` with the table resolved at runtime, so LIMIT 2 in this
        // class's docblock applies -- counted in this total only. It is pinned at file:line,
        // with its classification and the comparison it depends on asserted, by
        // tests/Feature/Tenancy/OwnedPathRawQueryInventoryTest, and exercised end to end
        // against the resolved route and middleware stack by
        // tests/Feature/Security/OrderDocumentAccessTest.
        //
        // THE PRECEDING DELTA, PRESERVED VERBATIM: 113, DOWN FROM 114, ONE DELETED SITE.
        //
        // Commit 1bd56358 ("retire the legacy Chatwoot integration") removed
        // app/Services/ChatwootOrderNotificationService.php, and with it the ONLY raw entry
        // point this branch changes:
        //
        //     $rawPhone = \DB::table('order_billing_details')
        //         ->where('order_id', $order->id)
        //         ->value('telephone');
        //
        // It filtered on order_id alone. `order_billing_details` carries no store_id column at
        // all, so nothing downstream could have scoped it either: it was a raw, unscoped read
        // of a customer's telephone number, which is exactly the shape this census exists to
        // count. Its removal is a reduction in exposure, and the surviving site on that table
        // (`ReportController::showCountryOrderReport()`, cited by method because the line drifted:
            // this read `ReportController.php:2952`, which was `Category::find($categoryId)` even
            // before the import that shifted it) joins `orders` and filters orders.store_id against
        // getCurrentStore(), so the table's no-store_id count is now zero -- see the per-table
        // breakdown and the discriminated-and-unscoped list below, which move for this one
        // reason and no other.
        //
        // The three BulkDeleteTenantGuard sites that took this number from 111 to 114 are
        // untouched and the reasoning for them is preserved verbatim:
        //
        // THE EARLIER DELTA, ACCOUNTED FOR SITE BY SITE. All three are in
        // app/Http/Middleware/BulkDeleteTenantGuard.php (:431, :454, :469) and they are not new
        // exposure -- they ARE the tenant predicate for NEW-BULKDELETE-01. The guard rewrites
        // the bulk-delete `ids` list to the subset the caller's tenant provably owns, and it
        // has to read that back with a raw query precisely BECAUSE an Eloquent global scope
        // cannot be relied on here: 56 of the 61 models in BulkDeleteController's map are not
        // allowlisted, so the scope adds no predicate for them at all.
        //
        // The PER-TABLE breakdown below is unchanged by them, and that is correct rather than
        // an oversight: all three are `DB::table($table)` with the table resolved from the
        // request type at runtime, so they fall under LIMIT 2 in this class's docblock -- not
        // attributable to a table name, counted in this total only.
        //
        // Two of the three write the predicate COLUMN inline as 'store_id'; the third
        // (BulkDeleteTenantGuard.php:454) binds the column from
        // BulkDeleteTenantGuard::DERIVED_OWNERSHIP, whose only entry resolves user_coupons'
        // tenant through `coupons.store_id`. All three are pinned, per-site and with the
        // variable binding justified, by
        // tests/Feature/Tenancy/OwnedPathRawQueryInventoryTest, and exercised end to end by
        // tests/Feature/Tenancy/BulkDeleteAuthorizationTest.
        // app 112 -> 113 with P1-INV-14: App\Http\Middleware\ModuleOrderMutationGuard's
        // `DB::table($target['table'])->where('id', $rowId)` read. It is deliberately WITHOUT a
        // store predicate -- the read exists to fetch `store_id` so the guard can compare it and
        // refuse -- and it is classified and its controls asserted in
        // tests/Feature/Tenancy/OwnedPathRawQueryInventoryTest, which is where the 'comparison'
        // category lives.
        // app 113 -> 115 with P1-INV-18: the shared trait's SET predicate adds two
        // `DB::table($table)` reads -- both variable-table, so the per-table breakdown below is
        // correctly unchanged. See OwnedPathRawQueryInventoryTest for why it is two and not one.
        // app 115 -> 119 with P1-INV-20, FOUR sites, and unlike the two above most of them name
        // their table literally, so the per-table breakdown below DOES move:
        //   LotteryRefundOwnershipGuard's `$ownedByCaller` read   -> DB::table(self::TABLE), so
        //                                                           VARIABLE: not attributed
        //   LotteryRefundOwnershipGuard's slug lookup             -> stores  (18 -> 19)
        //   LotteryMailTemplatePrerequisite's existence READ      -> email_templates (NEW)
        //   LotteryMailTemplatePrerequisite's INSERT              -> email_templates
        // `email_templates` enters this inventory for the first time, with two sites.
        //
        // THE READ IS RAW ON PURPOSE and that is why it is here at all: App\Models\EmailTemplate
        // is Cachable, the Eloquent builder's pluck() caches even an EMPTY result, and
        // DB::table()->insert() flushes nothing -- so an Eloquent read behind that raw write served
        // the pre-write empty set and every draw after the first inserted three more rows,
        // measured at 3 -> 6 across two draws. One more visible, classified raw site is a better
        // trade than an invisible stale cache.
        // app 119 -> 121 with P1-INV-19: the bid guard's product lookup and its current-maximum
        // read. Both name their table literally, so the per-table breakdown below gains TWO rows.
        // app 121 -> 122 with P1-INV-21: EnforceLotteryTicketPrice's `lottery_settings` read --
        // the FIRST raw query this project has put in app/Listeners/, which is also why the
        // owned-path inventory's glob had to be widened to reach it.
        // app 122 -> 123 with P1-ORD-07's review fix: AccountProfileController::order_refund_request
        // re-reads the order's `product_json` FOR UPDATE inside its transaction. It carries
        // `store_id` AND `customer_id` predicates (the census's remedy for a new site), and it is raw on
        // purpose, for the reason above: `Order` is Cachable, and a cached copy must never be able to
        // make a stale row look current at the one place that compares for staleness.
        // app 123 -> 124 with P1-SEC-27: App\Services\StoreSettingsAccess::storedRows() reads the store's `settings` rows to
        // compare a posted restricted value with the stored one. It carries a `store_id` predicate (the census's remedy for a new
        // site), and it is raw on purpose, for the reason above: `Setting` is Cachable and the admin API's writers use a raw
        // `insert ... on duplicate key update` that flushes nothing, so an Eloquent read here could treat a stale value as the
        // baseline and call a real change "unchanged" (pinned by SettingsRestrictedWriteTest::test_the_baseline_is_the_table_*).
        // The per-table row for `settings` moves 15 -> 16 and its no-store_id column does not.
        // app 124 -> 123 with P1-SEC-29: the host lookups moved into App\Services\HostClaims. FOUR raw `settings` reads without a store
        // predicate (the `subdomain` and `domains` lookups in StoreRedirectServiceProvider and in ViewServiceProvider) are gone; three
        // came back in HostClaims -- row() and heldByAnotherStore(), whose statements name the store through the matching flag's
        // subquery, and assertFree()'s read of the store's own saved host. The per-table row for `settings` moves 16 -> 15 and its
        // no-store_id column 9 -> 5: a REDUCTION in raw exposure, and the lookup now resolves only a row whose store has the flag on.
        // 123 -> 130 across P1-SEC-10/11/35/04/12 (each raw read is deliberate and named in its own docblock): DeliverySyriaCredential (users, stores:
        // the secret -> owner -> stores resolution, no store to predicate on until it is resolved) and the Zid status controller (two statements fewer);
        // ModuleAdministrativeRouteGuard (campaigns, helpdesk_tickets, email_templates x1, user_email_templates, stores: ownership of the NAMED row,
        // compared to the caller's tenant); OrderController::shippinglabel (settings, WITH a store_id predicate); OrderDocumentAccessGuard
        // (order_refunds: refund id -> order id, and the ORDER's store is then what is compared to the caller).
        // 130 -> 135 with P1-SEC-04's ModuleStorefrontInputGuard, which cdc213bd added to the middleware stack but did NOT record here
        // (the commit updated this file for ModuleAdministrativeRouteGuard only, so CI went red on the three inventories). Its five reads:
        // `stores` by slug twice (the comment route and the review route each resolve {storeSlug} -- there is no store to predicate on until
        // the slug IS resolved, that read being the resolution), `stores` by id once (the thread read, whose id comes from the body and is
        // then compared, never trusted), `products` once WITH a store_id predicate (the product must belong to the slug's store) and
        // `customers` once, reading `store_id` as the VALUE so the customer's store can be compared with the caller's.
        // 135 -> 136 with the P1-SEC-34 FOLLOW-UP: ModuleStorefrontInputGuard::sameShopperInStore(), which resolves the slug store's OWN
        // customer row for the signed-in shopper (same e-mail, `store_id` = that store) instead of refusing a shopper the storefront has
        // already told is signed in. It carries its own store_id predicate; widening it to ignore the store re-opens the cross-tenant
        // write and is caught by two tests (mutant F of the task's removal check).
        // 136 -> 139 with OWNER DECISION D13 / P1-INV-12: THREE raw `products` counts, one on each path that can
        // delete a `categories` row and so fire the `products.category_id` ON DELETE CASCADE --
        // CategoryController::destroy, BulkDeleteTenantGuard::categoriesStillHoldingProducts() and
        // Api\DashboardController::DeleteCategory. All three are store-less BY DESIGN and that is the opposite of
        // this census's usual remedy: the foreign key does not read `store_id`
        // (2023_12_26_092822_create_products_table.php:55 cascades on `category_id` alone), so a predicate would make
        // the count read zero against a populated category and PERMIT the cascade. Measured -- adding the predicate is
        // mutant B of the task's removal check and fails exactly the cross-store test. They are also raw rather than
        // Eloquent on purpose: `Product` is Cachable, and a stale model count would read zero the same way. Each
        // returns a COUNT used only to refuse, never rows; the refusal bodies carry no ids.
        // 139 -> 140 with the FOLLOW-UP to the D13 review: the child-category guard the API path was missing. The web
        // twin has refused a category with child categories since P1-INV-08 (CategoryController:460); this handler had
        // no such predicate, so the shipped app could delete a parent and ORPHAN its children -- `categories.parent_id`
        // carries no foreign key, so they survive pointing at nothing and drop out of `buildCategoryTree()`. Unlike the
        // three product counts, this statement DOES carry a `store_id` predicate (the category's OWN store, as the web
        // twin does), so the no-store_id column below does not move for `categories`.
        // 140 -> 141 with OWNER DECISION D3 / P1-ORD-11: the storefront refund request now enforces eligibility
        // server-side, and the duplicate-refund half of that rule reads `order_refunds` by `order_id` with NO
        // store predicate -- deliberately. The rule exists because `Order::refund()` is a hasOne
        // (app/Models/Order.php:881) and a second row makes `$order->refund` resolve by default ordering, so the
        // check must see exactly what that relation sees: `order_id` alone. The ORDER is already proven to be this
        // store's and this shopper's by `ownedOrder()` immediately above the check. Raw rather than Eloquent because
        // `OrderRefund` is Cachable (app/Models/OrderRefund.php:12) and a cached read could miss a row written
        // moments earlier and admit the duplicate this refuses.
        // 142 -> 143 with P1-ORD-02 criterion 2: ResolvesPendingPartialPayment reads the one
        // `order_partial_payments` row that states what a shopper still owes, WITH a store_id
        // predicate. Raw and not Eloquent for two measured reasons -- the module's own
        // `OrderPartialPayments` is Cachable, and the same read runs again on the gateway return
        // AFTER ManagePartialPayment() has written the row, so a cached answer would be the
        // pre-write one; and the host app should not depend on a vendored class being loaded on a
        // path where the module may not be. The customer half of the predicate is deliberately NOT
        // in the statement: `customer_id` is a VARCHAR holding an integer, and MEASURED on MySQL
        // 8.0.46 a SQL-side `where('customer_id', 7)` also matches '7abc', ' 7' and '07' while
        // SQLite matches only '7' -- see tests/Support/Security/bin/verify-pending-partial-payment-lookup-on-mysql.php.
        // 143 -> 145 with the two CodCollectionService sites. The owner's 2026-10-24 decision
        // withdrew the Delivered-based COD settlement trigger and requires "a separate verified
        // cash collection event, recording the collector ..., collection amount, time and
        // supporting evidence". Both sites -- the insert and the read -- carry a store_id
        // predicate at the call site; the read's FIRST version did not, and this ratchet is what
        // caught it. Raw and not Eloquent because `cod_collection_events` has no model and no
        // table yet: it is a GATE F draft, so an Eloquent class would be a model for a table that
        // does not exist, and the service's isAvailable() gate is what keeps both sites inert.
        // 145 -> 146 WITH THE STAGE 1 TOKEN INVENTORY REPORT, and the new site is correct by
        // construction rather than tolerated. `App\Console\Commands\TokenInventoryReport` is the
        // read-only operator report the token-expiry proposal's Stage 1 requires before any expiry
        // policy can be chosen, and it reads `personal_access_tokens` -- a table this very file's
        // DO-NOT-SCOPE list classifies as "platform; tokens belong to a user, not a store". There
        // is no `store_id` column to predicate on, so the per-table row below moving [2,2] -> [3,3]
        // is the expected shape and not an exposure: its no-store_id column rises because no such
        // column exists, which is the one case this ratchet's warning does not describe.
        //
        // RAW AND NOT ELOQUENT FOR A SECURITY REASON, which is worth stating because this file's
        // default assumption is the opposite. The statement is
        // `->select(['id','tokenable_type','created_at','last_used_at','expires_at'])`, an explicit
        // allow-list that NEVER names `token` -- the SHA-256 secret half. An Eloquent read would
        // hydrate the model and make "the secret is not loaded" a convention; the explicit select
        // makes it structural. The report prints aggregates only, never a row.
        // 146 -> 147 [2026-10-30, F215]: `HomeController::ensureLandingPageInstalled()` asks
        // `DB::table('landing_page_settings')->exists()` to decide whether the LandingPage module
        // has already been seeded, so an anonymous `GET /` stops re-running `package:seed` — whose
        // `PermissionTableSeeder:22` is `Artisan::call('cache:clear')`, a flush of the whole default
        // store, which erases every gateway-return replay claim on the platform. See F215.
        //
        // THIS RATCHET'S WARNING DOES NOT APPLY TO IT, and that is a statement about the schema
        // rather than a judgement: `landing_page_settings` is `id`, `name` (unique), `value` and
        // timestamps — `2023_06_05_043450_create_landing_page_settings_table.php:17-22`. **There is
        // no `store_id` column to predicate on.** It is a platform-level settings table, the same
        // category as `personal_access_tokens` in the note above, so the "a NEW site needs an
        // explicit `store_id` predicate" remedy has nothing to attach to.
        //
        // AND RAW RATHER THAN ELOQUENT DELIBERATELY, for a different reason than the token read
        // above: the Eloquent model is `Workdo\LandingPage\...\LandingPageSetting`, inside a
        // VENDORED package. Naming it here would give a first-party controller a hard compile-time
        // dependency on a package that may not be vendored in every deployment, and the guard's
        // whole job is to be safe when the module is absent — which is why the line above it is
        // `Schema::hasTable()`. A raw read against a table name costs nothing if the table is gone.
        // 147 -> 148 [2026-10-30, F207 / D-29.2]: ModuleResourceOwnershipGuard's product_type
        // read, which confines each module's delete door to its own kind of product. It carries
        // `->where('store_id', $rowStore)` -- redundant, because storeMatches() has already
        // refused a foreign row, and kept so the read cannot reach another tenant even if that
        // limb were ever reordered. Classified 'tenant' in OwnedPathRawQueryInventoryTest, earning
        // the category rather than taking an exemption.
        // 154 -> 160 on 2026-10-31: `app/Services/StockMovement.php` (E13's stock-evidence record)
        // adds SIX entry points, each with an explicit `store_id` predicate at the call site --
        // which is the only remedy this test accepts, and the reason the per-table assertion below
        // did not move. The table deliberately has no model: it is written on the checkout path
        // where most models are `Cachable`, and an idempotency record read out of a cache is
        // no record at all. See ServiceLayerRawQueryInventoryTest for the per-statement account.
        // 160 -> 162 on 2026-10-31 [F237]: `StockMovement::attributionStateFor()` adds TWO entry
        // points, each with an explicit `store_id` predicate at the call site, so the per-table
        // assertion below does not move. They answer the question `attributeToOrder()`'s row count
        // cannot: zero rows moved means "already attributed" OR "rows exist and did not move", and
        // the second must never be reported as success.
        // 169 -> 170 on 2026-10-31 [F229, Cashfree + Mollie]: `consumeForPlanBinding()`, the plan
        // binding without the amount comparison. Same table, same per-purchaser isolation, same
        // unattributable remainder because it names `self::TABLE`.
        // 168 -> 169 on 2026-10-31 [F229 round 3]: `PlanPurchaseIntent::recordRecoverableRefusal()`,
        // added because round 2's REFUSED_RECOVERABLE left the row `pending` having written
        // nothing -- which `unreconciled()` could not match, so a captured payment was
        // indistinguishable from an abandoned checkout. Same table, same per-purchaser isolation,
        // and it joins the same unattributable remainder because it names `self::TABLE`.
        // 162 -> 168 on 2026-10-31 [F229 / D-31 req 1]: `app/Services/PlanPurchaseIntent.php`,
        // the server-owned plan purchase intent, adds SIX entry points. **None names `store_id`,
        // and the table has no such column** -- a SaaS plan is bought by a USER from the platform,
        // not by one merchant's store from another (`plans` has no store_id either, and
        // `plan_orders` keys on user_id). The isolation this needs is PER-PURCHASER, which is
        // requirement 5's cross-user reuse, and `verifyAndConsume()` refuses an intent whose
        // user_id is not the authenticated principal BEFORE comparing the amount -- so a probe
        // cannot even learn what the purchase was worth. All six are declared with their reason in
        // ServiceLayerRawQueryInventoryTest::STORE_LESS_BY_DESIGN, ratcheted by
        // PlanPurchaseIntentTest and driven on a real engine (two connections racing) by
        // verify-plan-purchase-intent-on-mysql.php.
        /*
         * 170 -> 174 on 2026-11-01, FOUR NEW SITES, ALL STORE-SCOPED — and this census had already
         * been RED for several commits, which is the finding worth recording beside the number.
         *
         * Measured by running this file's own scan over `git archive <sha> app` for each commit
         * since the last full gate, rather than inferred:
         *
         *     4852b380  170   <- the last sha the Feature gate was actually run on
         *     401a185c  170
         *     bc9ff2a5  171   <- P0 / E13 added the replacement lock read
         *     59c79155  174   <- P1 / F242 added three in TopSellersByRevenue
         *     bbc712a6  174
         *     9f9fff7d  174
         *
         * So two committed slices moved the count and neither moved this assertion. The gate was
         * failing from `bc9ff2a5` onward and nobody looked, because it was not run again until this
         * pass. **That is a process failure, not a code one** — the ratchet did exactly its job the
         * moment it was executed — and it is the reason the final verification runs the whole gate
         * on a frozen tree rather than trusting per-slice runs.
         *
         * THE FOUR SITES:
         *   - `app/Services/OrderReplacement.php` +1 — the `lockForUpdate()` re-read of the
         *     original order (D-15 condition 8), now carrying `->where('store_id',
         *     $original->store_id)`.
         *   - `app/Support/TopSellersByRevenue.php` +3 — `DB::table('products')`,
         *     `DB::table($table)` and `DB::table('orders')`, each with `->where('store_id',
         *     $storeId)`. `$table` comes from a hardcoded `match` on the dimension, never from
         *     request input, so the variable table name is not a caller-controlled identifier.
         *
         * Only three of the four reach the per-table census below, because `DB::table($table)` has
         * no literal name for `LITERAL_TABLE_PATTERN` to capture. That is why `app` moves by 4 while
         * the per-table rows move by 3.
         *
         * 174 -> 176 on 2026-11-10 [P0, the user-deletion safety guard]. `app/Services/
         * UserDeletionSafety.php` adds TWO raw entry points, and the same split as above applies:
         * only ONE of them reaches the per-table census, because the other is `DB::table($table)`
         * over the pinned cascade and orphan lists and has no literal name to capture.
         *
         *   - `DB::table('stores')->where('created_by', $user->id)->count()` — the store-ownership
         *     half. Literal, so `stores` moves by 1 below.
         *   - `DB::table($table)->where($column, $userId)->count()` — the dependency half, over
         *     the 15 cascade tables and 5 orphan tables. `$table` comes from two `const` arrays on
         *     the service and never from request input, so the variable table name is not a
         *     caller-controlled identifier — the same reasoning `TopSellersByRevenue` records.
         *
         * **NEITHER CARRIES A `store_id` PREDICATE, DELIBERATELY**, and the direction of failure is
         * why: this guard exists to find dependants before a `users` row is hard-deleted, so a
         * predicate that hid one would turn a refusal into a destroyed store or wallet. Both are
         * counts keyed on the target user id, both can only produce a refusal, and
         * `UserPolicy::delete()` has already refused a cross-tenant target before either runs.
         * They are declared with that reason in `ServiceLayerRawQueryInventoryTest`'s
         * STORE_LESS_BY_DESIGN.
         */
        /*
         * 176 -> 177 [2026-11-11, P1-SEC-61]: AuctionBidIdentityGuard::logSlugCollision()'s twin
         * lookup. It is SCOPED -- `->where('store_id', $routeStore)` -- and it feeds no
         * authorization decision at all: the admit/refuse call is already made before it runs, and
         * its result only selects which of two operator log messages is written. Counted here
         * because every raw site is counted here, not because it is an exposure.
         */
        // 176, DOWN FROM 177. P3-M3-C removed the raw `DB::table('theme_customizes')
        // ->updateOrInsert()` from Api/DashboardController (the Flutter admin app's social-links
        // save) and routed it through App\Services\Theme\ThemeConfigurationService, which writes
        // through Eloquent. The raw write did not invalidate the Cachable model, so the save never
        // reached the storefront -- measured on MariaDB with CACHE_STORE=database. One fewer raw
        // entry point is the point, not a side effect.
        /*
         * 176 -> 178 [P3-M3-E]: the two `information_schema` reads in
         * `App\Support\Database\ThemeSchemaGuard`, which the three M3-B theme migrations now call
         * instead of opening with a blind `if (Schema::hasTable(...)) return;`.
         *
         * CLASSIFIED, not merely counted, because that is what this census is for:
         *
         *   - They query `information_schema.statistics` and
         *     `information_schema.referential_constraints`. **Those tables have no `store_id` and no
         *     tenant**; they describe the SCHEMA, not any tenant's rows. A `store_id` predicate is
         *     not merely unnecessary here, it is unexpressible.
         *   - Both are parameterised on a TABLE NAME supplied by the migration as a literal. Nothing
         *     caller-controlled reaches either query, and neither runs in a request: migrations run
         *     from the console.
         *   - Each can produce exactly one outcome -- a `RuntimeException` that STOPS the migration.
         *     They feed no authorization decision and cannot admit anything.
         *
         * WHY THEY ARE RAW AT ALL, since the alternative was considered: `Schema::hasIndex()` does
         * not exist in this Laravel version for the shapes needed (a named index and a named
         * referential constraint), and the Doctrine-based introspection the schema builder would use
         * reports a foreign key's auto-created index inconsistently -- which is the very thing being
         * asserted. `information_schema` is the authority the engine itself answers from.
         *
         * WHAT THEY EXIST TO STOP, measured on MariaDB 10.11.14: MySQL DDL is not transactional, so
         * an interrupted migration leaves its CREATE TABLE committed and its constraints missing.
         * The blind early return then reported `DONE` in 0.54ms, exit 0, and RECORDED the migration
         * -- leaving `tpv_version_identity_foreign` permanently absent while `migrate:status` showed
         * green. That is the constraint the sibling migration calls "the key that makes cross-tenant
         * publication impossible". With the guard the same database answers `FAIL`, names the missing
         * foreign key, exits 1, and is NOT recorded, so it can be repaired.
         */
        /* 178 -> 180 on 2026-11-16, both in `app`, both accounted for in the per-table table
           below: P4-F132's `DB::table('customers')` ownership predicate in OrderController::store()
           (which NAMES store_id, so the unscoped half does not move) and P4-F131's
           `DB::table('orders')` primary-key existence probe in AppliesCartStockChanges (which does
           move the unscoped half, and whose reason is written out where that number lives). */
        /* 180 -> 182 on 2026-11-16 [P4-F124]: BOTH in `app`, both in
           `App\Services\OrderEntitlementReversal`, and BOTH NAME `store_id` -- so the unscoped
           half of the per-table row below does NOT move.

           They are the locked read of the order's `store_order_financials` row and the status
           update that records the reversal. RAW rather than Eloquent for the reason every other
           statement against this table is raw: the row is read, decided on and written inside one
           `DB::transaction` with `lockForUpdate()`, and a `Cachable` model would serve a pre-write
           row to the very next read in the same request -- the failure this repository has
           measured three times.

           The UPDATE carries `->where('store_id', $storeId)` even though the row was selected with
           it three statements earlier. That is deliberate: this census flagged the statement as
           store-less when it was keyed on `id` alone, and it was right to -- a reader of that line
           in isolation could not tell the id came from a scoped lookup. */
        /* 184 -> 188 on 2026-11-17 [P5-2, the Phase 05 metric layer]: FOUR new sites, all in
           `app/Support/Metrics/Metric.php`, and ALL FOUR NAME `store_id` -- so no unscoped half
           moves below.

           They are the whole raw surface of the metric layer **that a metric can reach**, and
           they are deliberately in ONE file: `orders()`, `financials()`, `transactions()` and
           `wallets()`, each returning a builder with `whereIn('<table>.store_id',
           $scope->storeIds())` applied IN THE SAME EXPRESSION that names the table. Ten metric
           classes are built on them and none of the ten can obtain an unscoped builder, by
           construction rather than by review. (`LedgerCoverage`, added by P5-16 below, is the one
           raw query in that namespace OUTSIDE `Metric`, and is protected by review and by tests,
           not by construction -- corrected after an independent review found this note untrue.
           THAT PARENTHETICAL IS TRUE OF THIS DATED ENTRY AND STALE AS A STANDING CLAIM: the
           193 -> 194 and 192 -> 193 entries below add `CouponRedemptionCoverage::forStore()` and
           `WalletEntitlementFigure::siblings()`, so the namespace holds THREE raw queries outside
           `Metric`, each hand-scoped. This census's own ledger is right -- it has an entry for each
           -- but a reader who stops at this entry would believe the count. The standing enumeration,
           with each predicate and each pin, is the `Metric` class docblock; read that, not this
           parenthesis [P05-19, 2026-12-04].)

           WHY RAW AND NOT ELOQUENT. `store_order_financials` has no model at all. The other three
           are GROUP BY aggregates over money columns; hydrating rows to sum them would be slower
           and no safer. And `Order` is not in `config/tenancy.php`'s `scoped_models`, so an
           Eloquent read of it would carry no predicate either -- the thing this census exists to
           notice.

           WHY THE TENANT PREDICATE CANNOT BE OPTIONAL HERE. `MetricScope` has no constructor
           meaning "every tenant" and refuses an empty store list, so there is no value a caller
           can pass that produces an unfiltered money query. `tests/Unit/Metrics/
           MetricValueObjectTest` pins that, and `tests/Feature/Metrics/MetricLayerTest`'s
           cross-tenant case drives every one of the ten metrics against a two-store fixture.

           `order_coupon_details` is reached by JOINING from `orders` rather than queried directly,
           because -- measured -- that table has NO `store_id` column. It therefore adds no row to
           the per-table census and its tenant predicate comes from the order it belongs to. */
        /* 190 -> 191 on 2026-11-18 [P5-16, D1 Option A]: ONE new site, `LedgerCoverage::forStore()` in
           `app/Support/Metrics/LedgerCoverage.php`, and it NAMES `store_id` -- `->where('orders.store_id',
           $storeId)`, placed BEFORE the join so that this census, which reads a statement only up to its
           first `;` (inside the join closure), sees the `where` as well as the join's own `store_id`
           conditions (an independent review found the first ordering hid the `where` from it, so the
           ratchet could not have seen that predicate deleted) -- so no unscoped half moves below.

           It asks one question of the books: from what day can the financial ledger vouch for every
           order of THIS store. The LEFT JOIN to `store_order_financials` repeats the store on the join
           condition (`store_order_financials.store_id = orders.store_id`), and
           `LedgerCoverageTest::test_a_ledger_row_that_belongs_to_another_store_does_not_cover_this_stores_order`
           proves a row filed under another store is not cover. It lives beside the metric layer rather
           than inside `Metric` because it is not a metric: it decides which WINDOW a metric may be read
           over. `store_order_financials` still has no model, so the join adds no per-table row. */
        /* 191 -> 192 [P1-SEC-67b]: `StoreScope::rootIsAMerchant()`, ONE raw read of `users.type` for the principal's own tenant root. It is the
           only way the owned-store set can refuse a root that is not a merchant (a demoted merchant, or staff the operator created: `creatorId()` is
           then the OPERATOR'S id, and the set held the operator's stores). `users` is the principals' registry -- on the do-not-scope list, not
           tenant-owned data -- and the read is raw so that no `Cachable` query (and no cached `type`) sits inside query compilation; it does not need
           to be raw to avoid re-entering the scope, which `User` cannot do. Classified on the `users` row below; asserted by what it reads in
           ResidualTenancyExposureTest. */
        /* 192 -> 193 [P5-5]: `CouponRedemptionCoverage::forStore()`, one aggregate over an anti-join from
           `orders` to `order_coupon_details`, answering from when a store's coupon-redemption record is
           complete. It is LedgerCoverage's rule applied to a different pair of tables, and exists because
           P4-F134's fix is forward-only: pre-fix `order-save` orders have no redemption row and are not
           backfilled, so a redemption figure needs a derived start rather than a hard-coded cut-over date.
           Scoped by `where('orders.store_id', $storeId)`; classified on the `orders` row below.
           `order_coupon_details` has no model and no `store_id` column, so the join adds no per-table row. */
        /* 193 -> 194 [GAP-222]: `WalletEntitlementFigure::siblings()` is one new literal-table SELECT in
           app/, on `store_wallets`, carrying `where('store_wallets.store_id', $storeId)`. It is raw only
           because the four SUM() aliases must be spelled; nothing about it is unscoped, and no wallet
           figure writes. `packages` does not move -- GAP-222 touches no vendored file. */
        /* 194 -> 195 [MKT-007]: `RecoveryCandidates::payments()` is ONE literal-table SELECT in app/, on the
           `store_order_financials`/`orders` join -- the incomplete-payment detector. It is raw because
           `store_order_financials` has no model, so there is no Eloquent route to it. It carries the predicate
           on BOTH tables (`store_order_financials.store_id` AND `orders.store_id`), because the join does not
           carry it across and `orders` is not in `scoped_models`. It writes nothing.

           IT WAS BRIEFLY TWO, AND THE SECOND WAS WRONG. `baskets()` read `DB::table('carts')`, which
           `NullCookieCartTest` forbids OUTRIGHT in app/: a raw read bypasses `Cart::forGuestCookie()`, the
           single choke point whose job is to refuse a MISSING guest cookie. That query never touched
           `cookie_session_id` and required `customer_id > 0`, so the hazard could not occur -- but the right
           answer was the model, not an exemption, and it now reads
           `Cart::withoutGlobalScopes()->disableCache()`. The census caught it on the Feature gate, which is
           what it is for. `packages` does not move -- MKT-007 touches no vendored file. */
        /* 195 -> 194 [P05-19, GAP-167]: ONE site REMOVED, and it is the removal this assertion's own
           message hopes for -- a raw query became a scoped one. `HomeController::handleSuperAdmin()` read
           `DB::table('shetabit_visits')->whereNotNull('store_id')->pluck('store_id')`: the store id of
           EVERY row of the visit log, for every tenant, pulled into PHP and counted there to rank five
           stores on the operator's dashboard. It is now `PlatformAnalyticsFigures::topStoresByPageViews()`
           -- Eloquent, grouped and limited in the database, with the set of stores passed in as a
           required `MetricScope`.

           AND THIS CENSUS HAD IT FILED AS SCOPED, which is LIMIT 1 in the class docblock meeting a real
           case. The statement contained the word `store_id` twice -- in `whereNotNull` and in `pluck` --
           so it sat in the `shetabit_visits` row's "aware" column while filtering nothing. `store_id` in
           a statement shows the author knew the discriminator existed; this one read every store's rows
           ON PURPOSE and said so only by what it left out. The per-table row moves 16 -> 15 and its
           no-store_id column stays 0, so the number that changed is the honest one. `packages` does not
           move. */
        /* 194 -> 198 [2026-11-22, P1-SEC-69 b and c]: FOUR new sites in two middleware files, both
           ownership guards over a vendored Campaigns handler that takes its row from caller-supplied
           input. `ModuleAdministrativeRouteGuard` gains the `stores` read behind the new
           `tenant-store:` rule; `CampaignIntentOwnershipGuard` is a new file with three -- one
           `stores` read whose `created_by` is compared with the caller's merchant tenant root, and
           the two `products` limbs (is any matched row foreign, is every requested id owned). The
           per-table rows below move with them: `products` 8 -> 10 with its UNSCOPED HALF STILL AT 3,
           and `stores` 24 -> 26 with the unscoped half 23 -> 25, which is the honest reading -- a
           `stores` row IS the store, so there is no `store_id` for those two statements to carry.
           `packages` does not move: no vendored file is edited. */
        /* 198 -> 197 [2026-11-22, P1-SEC-69 c after review]: ONE site REMOVED, and it is the
           removal this assertion's own message hopes for. `CampaignIntentOwnershipGuard` asked the
           product question in the TWO limbs `ComparesRowOwnership` documents, because it was
           written for a comma-separated LIST of ids. Independent review showed the list parse was
           itself the bypass -- `campaigns.product` is an `integer` column and the mysql connection
           is not strict, so a value the parser rejected was dropped from the check and TRUNCATED
           into another tenant's id by the database. The rule is now one canonical id, and with one
           id the two limbs are one question: a single `exists()`. `products` moves 10 -> 9 with its
           unscoped half still at 3. */
        /* 197 -> 198 [2026-11-22, P1-SEC-86]: ONE new site in one new middleware file,
           `CampaignsCostOwnershipGuard`, the same shape as the guard above and the same oversight:
           33404a32 added the guard, ran its own nine cases, and did not run the censuses its new
           raw read moves. It counts the `cost_setting` rows a POST body names that the caller's
           merchant tenant root owns and refuses unless every named id is accounted for -- the
           vendored handler deleted and re-saved them by bare id with no ownership test, and its
           update limb reassigned `created_by` to the caller. The new per-table row `cost_setting`
           [1, 1] is below: its UNSCOPED half is 1 and that is the honest reading, because the
           table HAS NO `store_id` to carry a predicate on -- `created_by` is its discriminator.
           `packages` does not move: no vendored file is edited. */
        /* 198 -> 200 [2026-11-23, GAP-156]: TWO new sites in one new first-party file,
           `App\Support\Customers\CustomerMoneyFigures`, and BOTH carry a `store_id` predicate --
           the per-table `orders` row below moves 8 -> 10 with its UNSCOPED half unchanged at 1,
           which is the reading that matters. `hasDirectOrders()` is an `exists()` on
           `orders.store_id` + `orders.customer_id`; `guestOrderIds()` plucks ids with
           `orders.store_id` + `orders.customer_id = 0` and an `order_billing_details` e-mail match
           as a narrowing `whereIn`.
           They are raw rather than Eloquent on purpose. `Order` is absent from `scoped_models`, so
           an Eloquent read would add NO predicate and would merely look safer; and these two choose
           WHICH attribution limb applies, so they run per customer on a list -- a model hydration
           per row to answer a boolean is cost for nothing. The predicate is written at the call
           site, which the docblock above states is the only remedy at such a site.
           `packages` does not move: no vendored file is edited. */
        /* 200 -> 201 [2026-11-23, ANA-TOP]: ONE new site, `TopSellersByRevenue::primaryCurrency()`,
           reading this store's configured currency so the category/brand ranking can be denominated
           in it instead of adding two currencies together. It carries a `store_id` predicate and
           the `settings` row below moves 17 -> 18 with its unscoped half unchanged at 5. */
        /* 201 -> 200 [2026-11-23, ANA-TOP part 3]: THE SAME SITE, REMOVED, AND THE REASON MATTERS
           MORE THAN THE NUMBER. `primaryCurrency()` no longer queries `settings` at all: it calls
           `OrderCurrencyStamp::configuredCodeFor($storeId)`, the reader that already owned the
           "which currency does this store trade in" decision for every order writer. A raw site
           disappearing is normally the edit this assertion exists to catch, so what makes it
           honest here is that THE PREDICATE DID NOT: `Utility::GetValueByName()` applies
           `where('store_id', $store_id)` itself, and the store id is passed explicitly.

           THE NOTE ADDED WITH PART 1 WAS WRONG ABOUT THIS and is corrected rather than deleted.
           It said the alternative was "the store's configured currency via a helper that resolves
           `getCurrentStore()` -- the bug GAP-156 fixed on the customer timeline". That is true of
           a helper CALLED WITHOUT a store id; `GetValueByName($name, $storeId)` falls back to
           `getCurrentStore()` only when the argument is empty. Passing the reported store's id is
           what separates the two, which is why `TopSellersRevenueAccuracyTest` now asserts that
           the call site carries `$storeId` and not merely that it delegates.

           200 -> 201 [the same day, after the review of part 3]: AND THE SITE CAME BACK, in a
           different file. The review measured that `GetValueByName` is the wrong reader for a
           NAMED store -- it falls through to `Utility::Setting()`, which ignores its store-id
           argument whenever `Auth::check()` is true -- which is the very defect the
           `DocumentDirection::ownRow()` note below records. So `configuredCodeFor()` now does
           what `ownRow()` does: a raw `settings` read with an explicit `store_id` predicate, in
           `app/Support/Money/OrderCurrencyStamp.php` rather than in `TopSellersByRevenue`. These
           counts are per DIRECTORY and per TABLE, not per file, so the net effect across part 1,
           part 3 and this correction is ONE raw scoped site -- the same one, moved to the class
           that owns the decision. */
        /*
           201 -> 202 [2026-11-23, ANA-TOP part 4]: ONE new site,
           `DimensionPeriodRevenue::forOrders()`, resolving every product the orders name in one
           SCOPED query so the category and brand reports stop calling `Product::find()` once per
           ORDER LINE in eight branches. That `find()` is why a line naming another tenant's
           product was attributed by the FOREIGN catalogue's `category_id`/`brand_id`: `Product`
           registers no StoreScope and is absent from `config/tenancy.php`'s `scoped_models`, so
           it reaches every tenant's rows. The replacement carries `->where('store_id', $storeId)`,
           so the `products` row below moves 9 -> 10 with its UNSCOPED half unchanged at 3. */
        /*
           202 -> 204 [2026-11-25, #204 the payment reconciliation surface]: TWO new sites, both in
           `app/Services/PlanPurchaseIntent.php` -- `awaitingReconciliation()`, the list of
           `pending` intents a reconciliation run may ask a provider about, and
           `outsideReconciliationWindow()`, the count of the ones it did not look at.

           NEITHER NAMES `store_id`, FOR THE REASON THE OTHER EIGHT IN THAT FILE DO NOT: the table
           has no such column, because a SaaS plan is bought by a USER from the platform. Both are
           read-only, both are reached only from the operator's `payments:reconcile` command and
           never from a request, and neither discloses a row to anybody but the person with a
           shell on the server. They are raw for the reason the file's header gives -- a
           `Cachable` read of this table is how a just-written intent reads as absent -- and they
           live in the service that owns the table rather than in the command, so the table still
           has exactly one class that queries it.

           204 -> 217 [the same change, the second half of #204]: THIRTEEN sites in the new
           `app/Services/ModulePaymentLedger.php`, the host's record that a payment was initiated
           through a vendored module -- the record the disabled-application boundary needs and the
           three payment modules do not keep (`module_payment_initiations`' migration has the
           measurement).

           THIS IS THE LARGEST SINGLE DELTA IN THIS ASSERTION'S HISTORY AND ELEVEN OF THE THIRTEEN
           NAME NO `store_id`, SO IT IS WORTH BEING EXACT ABOUT WHY THAT IS NOT THE THING THIS FILE
           EXISTS TO CATCH. Every one of the eleven finds a row by one of three keys: the 128-bit
           reference the server minted into the payer's own SESSION (four), the module name with a
           request hash or a time window (three, all refusal bookkeeping), or a primary key or
           status from the operator's console (four). None reads a store's rows for a caller who
           names the store. The table does carry `store_id` and both INSERTs write it, as a fact
           for whoever reads the row later. `ServiceLayerRawQueryInventoryTest` declares each
           fragment with its reason, and `DisabledModulePaymentBoundaryTest` drives the isolation
           that actually applies: another session cannot spend a payer's initiation, and one
           module's reference cannot open another module's writer. */
        /*
           217 -> 221 [the same day, the independent financial review of #204]: FOUR more --
           `PlanPurchaseIntent::findForUpdate()` (a LOCKING re-read, because a plain one answered
           from the settlement transaction's own snapshot and made a lost race read as a mismatching
           amount on MariaDB), `recordedProviders()` (a DISTINCT so a mistyped `--provider` is
           refused rather than reported clean), and the ledger's `reopenInitiation()` and
           `initiationStore()`. Three name no `store_id`, because neither table has the column;
           `ServiceLayerRawQueryInventoryTest` declares each with its reason. */
        /*
           221 -> 223 [the same day, the same review's finding 9]: TWO more, both in
           `PlanPurchaseIntent` and both about an intent a PERSON has answered --
           `needingAPerson()`, the narrow predicate for which intents an acknowledgement may name,
           and `acknowledge()`, the conditional `UPDATE ... WHERE acknowledged_at IS NULL`.

           Neither names a `store_id` and neither could: `plan_purchase_intents` has no such column,
           because a plan purchase is between the platform and a merchant's ACCOUNT rather than
           inside one of their stores. The isolation that applies is the purchaser's, carried as
           `user_id` on the row, and both statements identify the row by its primary key from the
           operator's console -- never by anything a caller supplied.

           What the acknowledgement is FOR is the point this census cannot see: it closes the only
           remaining door through which the payment could be settled, which is why
           `PlanPaymentReconciliationTest` drives the settlement refusing one as its own case rather
           than trusting the reconciler's earlier refusal. */
        /*
           223 -> 225 the same day [the two independent reviews of that change]: `answerableById()`
           (which REPLACED two statements with one, so the predicate a read uses is the predicate the
           write carries -- the financial review measured an acknowledgement landing on a payment a
           concurrent settlement had just granted), plus `reopen()`, `acknowledged()` and `byId()`,
           which make a mistyped id correctable on the record and let the audit row describe the row
           as it is rather than as a caller last saw it. Net +2 statements for +4 methods.

           `byId()` is in the SERVICE and not in the console command that needs it, deliberately: the
           first version wrote `DB::table('plan_purchase_intents')` in the command, which broke the
           invariant recorded above -- every statement against this table belongs to the service that
           owns it, so the table has exactly one class that queries it -- and put the table into the
           per-table exposure map as a literal for the first time. */
        /* 225 -> 227 [2026-11-25, GAP-221 / ANA-002]: the two statements in
           `App\Support\Reports\TopSellersByOrderCount`, which replaced `ReportController::
           top_product()`'s `SUBSTRING_INDEX` join against a generated 1..102 series -- the reason
           that screen answered HTTP 500 under the whole Feature suite and had no executable
           evidence at all. BOTH CARRY AN EXPLICIT `store_id` PREDICATE, read at :137 and :163 when
           re-pointing this count rather than assumed: `DB::table('products')->where('store_id',
           $storeId)` resolves every product the orders name in one query, and
           `DB::table($table)->where('store_id', $storeId)` resolves the dimension LABELS, where
           `$table` is `categories` or `product_brands` chosen by the caller, never by request input.
           So the unscoped halves of every table below are unchanged, which is the assertion that
           matters. `DB::table()` and not Eloquent is deliberate and the class says why: `Product`
           registers `StoreScope` but is ABSENT from `scoped_models`, so the scope would add no
           predicate anyway, and most models are `Cachable`. */
        /* 227 -> 228 [GAP-140]: `OrderRefundController::markRefundedLinesRestored()` re-reads
           `orders.product_json` RAW inside its stock transaction. Raw deliberately and for two
           stated reasons -- `Order` is `Cachable`, so an Eloquent read can serve the pre-write row,
           and the write then goes back THROUGH the model so the cache is flushed. It carries an
           explicit `where('store_id', $order->store_id)` read at the call site when re-pointing
           this count, and that `$order` was itself selected on `getCurrentStore()`, so the
           predicate is session-derived rather than caller-supplied. */
        /* 228 -> 229 [GAP-140 / P4-F086]: `App\Services\RefundPolicy::allows()`, the ONE place the
           store's refund-policy toggles are read server-side. Raw deliberately and for two stated
           reasons -- `OrderRefundSetting` is `Cachable`, so an Eloquent read can serve a row from
           before the merchant's own save, and `order_refund_settings` is ABSENT from
           `config/tenancy.php`'s `scoped_models`, so there is no global scope to bypass in the
           first place (the model carries no `BelongsToStore` either; both read when re-pointing
           this count, not assumed). It carries an explicit `where('store_id', $storeId)`, and that
           `$storeId` is `getCurrentStore()` at the restock door and `getStore($slug)->id` -- the
           ROUTE's store -- at the storefront door, so the predicate is session- or route-derived
           and never caller-supplied. */
        /* 229 -> 230 [GAP-278 / P01-B2]: `OrderCurrencyStamp::configuredSymbolFor()` reads a NAMED
           store's `defult_currancy_symbol` then `currency_symbol` with an explicit
           `where('store_id', $storeId)` and `orderByDesc('id')`. It is the exact twin of
           `configuredCodeFor()` four entries down the `settings` note below, added for the same
           measured reason: `Utility::GetValueByName()` falls through on a miss to
           `Utility::Setting()`, which IGNORES its store-id argument whenever `Auth::check()` is
           true and reads the VIEWER's store -- so a store with no symbol row served the NEIGHBOUR
           merchant's currency symbol to a viewer holding that neighbour's panel session. The
           predicate was read at the method itself when re-pointing this count, not assumed, and
           the store id is a `declare(int)` parameter the two callers fill from
           `getStore($slug)->id` -- route-derived, never request input. `DB::table()` rather than
           Eloquent deliberately: `Setting` is `Cachable`, and the whole point is to NOT route
           through the helper whose fall-through is the defect. The unscoped half of `settings`
           below is unchanged at 5, which is the assertion that matters. */
        /* 228 -> 230 [2026-11-26, ORD-008 / GAP-185]: `App\Support\Orders\PackingSlip` reads
           `products.product_code` and `product_variants.sku` for the order's own line items, to put
           a barcode on the picking and packing list the master plan's 04-C clause asks for. Raw and
           not Eloquent for the reason the class above gives and one more of its own: `product_code`
           is added by `packages/workdo/ProductBarCode`'s migration, so it does not exist on an
           installation that has never enabled the module and the read sits behind
           `Schema::hasColumn()`. BOTH CARRY AN EXPLICIT `store_id` PREDICATE against the ORDER's
           store -- not the viewer's, because the operator legitimately opens another store's order --
           and the variant one is `store_id = that store OR store_id IS NULL`, because
           `product_variants.store_id` is nullable (measured) and blanking a legacy row's SKU would
           be a regression. The unscoped halves of every table below are therefore unchanged, which
           is the assertion that matters; `product_variants` arrives with an unscoped half of 0, and
           it arrives scoped BECAUSE THIS CENSUS REFUSED the first version of that read. */
        /* 232 -> 247 in app/ [2026-11-26, OPS-001]: the fifteen raw statements of
           `app/Services/SaasOperationsProbe.php`. `packages` is untouched. Every one names its
           table as a quoted LITERAL, so all fifteen are attributable in the per-table map below
           rather than joining the unattributable remainder -- which is half of why the probe is
           written that way, the other half being that a table identifier is interpolated into the
           SQL rather than bound and so must not come from configuration. The argument for why
           thirteen of them carry no `store_id` is beside the unscoped total further down. */
        /* 247 -> 253 on 2026-11-26 [THE INTEGRATION RECONCILIATION]. SIX statements from THREE
           branches, and they are listed per file because a single number here would hide that two
           of the three were never declared on their own branch at all. MEASURED at each branch
           tip, with this test's own scanner: `ws/p4-price` measures 233 and asserts 232;
           `ws/p6-market` measures 234 and asserts 232. Both were already red on this census before
           any merge touched them -- so "the merge discarded a declaration" is only the story for
           `ws/p4-ret` (which measures and asserts 235) and `ws/p6-ops` (247). For the other two the
           declaration was never written, and a reconciliation that had only composed the two sides
           of the conflict would still have been short by three.

             +3  `app/Services/ReturnInspection.php` [RET-002, `ws/p4-ret`]. All three name
                 `store_id` as a PREDICATE (or, for the `upsert()`, as a key column and a conflict
                 target), every caller derives it from the authenticated principal or from an order
                 a policy has already authorised, and the whole of the +3 therefore lands in
                 `$scoped` in `ServiceLayerRawQueryInventoryTest` with the store-less count
                 unchanged. The table is `order_return_inspections`, named through a class constant,
                 so this per-table map cannot key on it; the service census classifies it instead.

             +2  `app/Support/Modules/ModuleTrust.php` [MARKET-004, `ws/p6-market`].
                 `ModuleTrust::mayExecute()` reads and `ModuleTrust::recordUpload()` writes
                 `module_review_records` on the pair `(subject_type, subject)`. THE TABLE HAS NO
                 `store_id` COLUMN and could not: the subject is a package extracted into
                 `packages/workdo/<name>`, one directory shared by every tenant, so "may this
                 package's code run" has no per-store answer. Named through `self::TABLE`, so it
                 joins the unattributable remainder rather than the per-table map below.

             +1  `app/Services/Commerce/PriceExplanation.php` [PRICE-006, `ws/p4-price`]. The
                 `wholesale_products` tier read, UNSCOPED ON PURPOSE -- the new row in the per-table
                 map below carries the argument, and it is the only one of the six that reaches that
                 map's unscoped total at all. */
/* 278 -> 281 on 2026-11-29 [`ORD-008`]. THREE statements, all in
           `app/Services/OrderFulfilment.php`: the stage read, the `upsert()` and the `delete()`.
           Every one names `store_id` as a PREDICATE (or, for the `upsert()`, as a
           key column and a conflict target), and every store id arrives from an order a policy has
           already authorised -- never from request input -- so the whole of the +3 lands in
           `$scoped` in `ServiceLayerRawQueryInventoryTest` with the store-less count unchanged at
           51. The table is `order_fulfilment_stages`, named through a class constant exactly as
           `order_return_inspections` is, so this per-table map cannot key on it and the service
           census classifies it instead. */
/* 281 -> 282 on 2026-11-30 [`P04-P4-02` hardening]: ONE new raw entry point, the
           `store_id`-predicated `lockForUpdate()` added to `WarehouseInventory::updateWarehouse()`
           to serialise two concurrent default-warehouse promotions within one store.
           `createWarehouse()`'s existence read moved inside its own transaction in the same change
           and is net zero. NOTE FOR THE NEXT INTEGRATOR: this number moved on a MERGE and neither
           branch could have predicted it -- `ORD-008` declared 281 without `J48` in the tree and
           `J48` declared 278 without `ORD-008`; the integrated tree reads 282. Run it, do not add
           the two diffs. */
/*  +1  `app/Services/OrderFinancialService.php` [`J20` / `GAP-257`, `ws/p7-money`]. The
                locked transaction's read of the ORDER a financial row belongs to, which the owner's
                "terminal for credit, pay what it is now worth" ruling needs before it may credit a
                wallet. **It names `store_id`, taken from the financial row the method was already
                given, so the `orders` row in the per-table map below moves 11 -> 12 while that
                row's UNSCOPED count is UNCHANGED at 1.** That split is the evidence; this total
                would have moved either way. */
                                /* 282 -> 283 on 2026-11-30 [`J39`/`J20`]: one more raw entry point, whose `store_id`
           comes from the ORDER'S FINANCIAL ROW and never from a caller. THREE successive merges
           moved this number and no two of them could see each other -- 278 at the candidate, 281
           after ORD-008, 282 after J48 (that one the integrator's own lockForUpdate), 283 now.
           Measured on the integrated tree every time; never added up from the branches. */
        /* 283 -> 285 on 2026-11-30 [`J30` / `P06-SUPPORT`]: the two `DB::table('audit_logs')`
           reads in the `support:access-gap` console command. THIS RATCHET WAS ALREADY RED BEFORE
           THE FIVE MERGES THAT FOLLOWED IT, and that is worth recording because it says what the
           gate did and did not cover: the two sites arrived with the `ws/p9-kyc` merge
           (998fa4a71), the gate run after that merge covered Unit and Contract only, and the
           Feature suite was not re-run until the next integration milestone. Verified by running
           these two censuses at 355e932a6 -- the commit BEFORE the five later merges -- where the
           same 6 cases fail. So the merges did not introduce it and the gap was in the gating,
           not in the code. */
        /* 285 -> 286 on 2026-12-01 [`J39`-b, `wk/money`]: ONE new raw entry point, the
           `store_id`-predicated `DB::table('store_order_financials')` read in
           `RefundIntegrityService::amountActuallyPaid()`. `packages` is untouched. The per-table
           map below moves 17 -> 18 with its UNSCOPED half UNCHANGED at 5, and
           `ServiceLayerRawQueryInventoryTest` moves 112 -> 113 with `$scoped` 61 -> 62 and
           `$storeLess` unchanged at 51 -- three censuses agreeing that the delta is scoped, which
           is more than any one of them says alone. MEASURED ON THE MERGED TREE and not added up
           from the branches, as every earlier note on this number warns: this one moved on a merge
           too, and the dev branch's own figure could not have predicted it. */
        /* 286 -> 280 on 2026-12-01: SIX raw entry points REMOVED from `app/Models/Utility.php`,
           and NOT by this workstream. `e0133187d` ("A clean database could not be seeded on the
           documented dev path") replaced all six
           `DB::statement('SET FOREIGN_KEY_CHECKS=0/1;')` calls in `Utility::country_insert()`,
           `state_insert()` and `city_insert()` with `\Schema::disableForeignKeyConstraints()` /
           `::enableForeignKeyConstraints()`, because SQLite -- which CLAUDE.md names as the dev and
           test database -- rejects that statement as a syntax error and `migrate:fresh --seed`
           aborted on it. Laravel 11's `MySqlGrammar` emits the same string verbatim, so MySQL
           receives byte-identical SQL.
           MEASURED, not inferred: `Utility.php` read 7 entry points at `e0133187d^` and reads
           1 now (`:953`, `Utility::cookies()`), and that is the whole delta -- `packages` is
           untouched. This is "A REMOVED one probably means a raw query became Eloquent, which is
           an improvement worth recording here", with the amendment that it became SCHEMA rather
           than Eloquent: a DDL call touches no model and no row, so it is not a scope bypass in
           this inventory's sense at all.
           THE RATCHET WAS LEFT RED BY THAT COMMIT and found by a workstream running it because it
           had edited `routes/web.php`. `ResidualTenancyExposureTest` carried the same six sites as
           exact `path:line` rows and was red for the same reason; both are discharged together.
           CLAUDE.md §6b warns that an edit ABOVE a line-keyed inventory breaks it -- the sharper
           half is that a REMOVAL breaks it too, and a removal reads as a tidy-up rather than as a
           census edit.
           280 -> 287 on 2026-12-01 [OPS-001 / `GAP-368`, `wk/saas6`]: SEVEN more entry points in
           `app`, and **ONLY SIX OF THEM BELONG TO THAT SLICE** -- this ratchet was ALREADY RED on
           the dev tip `ecc2e8498`. Measured rather than inferred: `app/Services` reads 114
           non-recursively at `ecc2e8498` against the 113 its own census declares, and a per-file
           diff against `c1f89f459` (the commit that set 113) locates the one statement --
           `GatewayReference.php` 4 -> 5, arriving with the money lane's merge `0fbb04754`. It
           carries `where('store_id', ...)` like the other four in that class, so the per-table
           entry for `payment_gateway_references` moves in its SCOPED half only and this total is
           the only place the arrival shows. That is the quietest version of CLAUDE.md's "a merge
           can undo a sweep": an undeclared statement that is CORRECTLY SCOPED gives a reviewer of
           the merging branch no reason to open this file.
           The six that are the slice's are `platform_integration_failures` -- one writer in
           `PlatformIntegrationFailureLog::record()` and five readers in
           `SaasOperationsProbe::integrationFailures()`. The table declares no `store_id` column at
           all (the subject is a third-party integration, which has no tenant), so all six are in
           the rawly-unscoped set BY DESIGN and each is declared with its reason in
           `ServiceLayerRawQueryInventoryTest::STORE_LESS_BY_DESIGN`. */
        /* 280 -> 281 on 2026-12-01 [`wk/money`, MEASURED ON THE MERGED TREE]: ONE new raw entry
           point, `GatewayReference::recorded()`'s read of `order_gateway_references`. It carries
           `->where('store_id', (int) $storeId)` at the call site, plus `gateway` and `reference`,
           so it is SCOPED and lands nowhere near the store-less half.
           WHERE THAT STORE ID COMES FROM IS THE WHOLE QUESTION, and it is not request input: the
           only caller is `GuardsGatewayReturn::claimGatewayReturnDurably()`, which takes it from
           `$state['store_id']` where `$state` is `Session::get(...)` -- the server-side checkout
           state the store itself wrote at initiation. CLAUDE.md's rule is that a predicate built
           from caller-supplied input (`$request->store_id`) is not a tenant check at all, having
           produced four separate defects; a session value the server wrote is.
           `ServiceLayerRawQueryInventoryTest` moves 113 -> 114 with `$storeLess` UNCHANGED at 51,
           so two censuses agree the delta is scoped -- which is more than either says alone.
           MEASURED ON THE MERGED TREE and not added up from the branches: it moved on the merge of
           `0fbb04754`, and neither branch's own figure predicted it. */
        /* 287 -> 288 on 2026-12-02 [`P04-P4-02` gap (c), `9ffd20226`]: ONE new entry point,
           `WarehouseController::variantBreakdowns()`'s `DB::table('product_variants')` read of a
           variant product's rows for the warehouse breakdown screen. It is SCOPED --
           `->where('store_id', $storeId)->where('product_id', $productId)` -- and the id is the
           controller's own `resolveStore()`, not request input, so the store-less half is unchanged
           and `WarehouseScreenTest::test_another_stores_product_is_not_on_the_breakdown_screen`
           drives that screen's tenancy.
           THE ASSERTION WAS MOVED TO 288 IN `2c9cf7423` AND THIS NOTE WAS NOT WRITTEN THEN, which
           is the half worth recording: a figure repaired WITHOUT its delta line is indistinguishable
           from a figure adjusted to match, so the next reader cannot tell a measurement from an
           evasion. The same commit also missed `BuilderRawQueryVisibilityTest`'s premise, which
           states this figure a SECOND time, and that premise reddened on the next lane's merge. */
        /* 288 -> 293 on 2026-12-02 [`J37` / `MKT-005`, `MKT-006`]: FIVE new entry points, all in
           `App\Support\Referrals\ReferralRewards`, four of them carrying `store_id` and the fifth
           being the `orders` read that derives it (see that table's note). The marketing lane
           reported writing the money column through Eloquent, which is true and is a different
           question -- `increment()` flushes the `Cachable` cache where `DB::table()` would not --
           so "the money write is Eloquent" and "five new raw entry points" are both correct and
           only the second one moves this census. It was not updated by the lane because
           `tests/Feature/Tenancy` is in no lane's per-slice set, which is the recurring class
           CLAUDE.md §3 records: the red landed on the integrator. */
        /* 288 -> 307 on 2026-12-02 [OWNER RULINGS `J45`/`J46`/`J47`/`J53` AND `I10`/`I19`]:
           NINETEEN new entry points, MEASURED by running this test rather than counted off the
           diff -- the arithmetic over four services and a controller came to a different number,
           and CLAUDE.md records the integrator's own arithmetic over this family being wrong twice.

           ALL NINETEEN ARE IN FOUR FIRST-PARTY SERVICES AND ONE OPERATOR CONTROLLER, and the
           argument for each is the same shape: the table either has no tenant at all, or every
           statement over it carries the tenant in its own `where`.

             App\Support\Control\ReleaseNotes            `platform_release_notes`
             App\Support\Docs\DocumentationEditorialAccess `documentation_reviewers`, `users`
             App\Support\Docs\DocumentationReviewHistory  `documentation_review_records`
             App\Services\WorkspacePreferences            `merchant_workspace_preferences`
             App\Http\Controllers\PlatformMaintenanceController `stores`, `plans`

           THREE OF THE FOUR NEW TABLES HAVE NO `store_id` AND NO TENANT MEANING. A release note is
           the platform's own editorial copy, published to every merchant with no audience at all
           (owner ruling `J47`'s reasoning, recorded in `ReleaseNotes`' docblock); a delegation and
           a review decision are about the PLATFORM's documentation corpus, which is files in this
           repository and belongs to nobody's tenant. There is no `store_id` to omit.

           THE FOURTH, `merchant_workspace_preferences`, IS TENANT-DISCRIMINATED AND IS HANDLED BY
           THE CALL SITES. `J53` authorises it, every statement in `WorkspacePreferences` carries
           BOTH `where('user_id', ...)` AND `where('store_id', ...)`, and neither value comes from a
           request: the employee is `Auth::id()` and the store is `getCurrentStore()`. Its
           classification row below says so, and `WorkspacePreferenceFollowsTheEmployeeTest` drives
           the negative cases -- two employees of one merchant, and one employee in two stores.

           THE TWO ON EXISTING TABLES ARE EXISTENCE QUESTIONS, NOT READS. `PlatformMaintenanceController`
           asks whether any store, and whether any plan, carries an id the OPERATOR typed into the
           announcement-audience form, so that a mistyped digit is refused at the form instead of
           publishing a notice that reaches nobody. Both are `exists()`, both answer a boolean,
           neither returns a row, and both sit behind `PlatformOperatorOnly` on the route AND the
           same test again in the handler. **Neither is a tenant check and neither is used as one:**
           the tenant boundary for a targeted announcement is enforced on the READ side, by
           `AnnouncementAudience::reaches()` against axes derived from the reader's own store --
           which is the distinction CLAUDE.md names as the cause of four separate defects when it
           is got wrong.

           WHETHER THESE NINETEEN SHOULD BE ELOQUENT INSTEAD IS A REAL QUESTION AND IT IS THE
           INTEGRATOR'S. Four Eloquent models would remove all nineteen from this census at the
           cost of four files in `app/Models/` and one edit to CLAUDE.md's model-caching paragraph.
           The services were written with the query builder on the merits -- no relationship, no
           route-model binding, no model event, and ONE door per table, which removes the
           raw-write/Eloquent-read divergence CLAUDE.md records as three measured false readings --
           and with that census noted as the second reason, which is one of the two responses
           CLAUDE.md names as acceptable. This note records the trade rather than leaving the next
           reader to infer it.

           326 -> 328 IN app/ ON 2026-12-02, BY TWO LANES ON THE SAME BASE [`PRD-005` / `GAP-184`,
           and `P1-SEC-95`]: the note below describes the FIRST of the two and was written
           when it was the only one. The second is `ModuleAdministrativeRouteGuard`'s new
           `stores` existence read, which also moves `stores` to [29, 28]. Each lane correctly
           declared 326 -> 327 against the base it branched from, and the integrator resolved
           the conflict by RE-MEASURING rather than taking a side or adding the deltas --
           adding them is right here only because the two sites are genuinely distinct, which
           the measurement is what establishes. First statement, in
           `App\View\Composers\BundleProductStorefrontScope::ownRowMembers()`, and it carries
           `store_id`. It re-resolves the `bundle_products` row for the product a storefront page
           is about WITH the `store_id` predicate the vendored
           `BundleProduct::where('product_id', $product->id)->first()` lacks -- so a historical row
           of another tenant can no longer be chosen on this store's public product page.

           RAW RATHER THAN ELOQUENT ON THE MERITS, and the alternative is worse here rather than
           merely different: the only model over that table is the VENDORED
           `Workdo\BundleProduct\app\Models\BundleProduct`, which is `Cachable`, so an Eloquent
           read can serve a pre-write row for exactly the historical rows this containment exists
           for -- and referencing a vendored class from `app/` makes host code fail when the module
           is absent. A first-party model over a vendored module's table would also be a second
           authority for the same rows, which is the reason the `J37` note above gives for the two
           `affiliate_*` tables. A new model is not on the table either, for the reason that note
           records: it would cost an edit to CLAUDE.md's model-caching census.

           AND IT WAS TWO UNTIL THE SAME DAY. The first draft also read the parent product with
           `DB::table('products')->where('slug', ...)`; it is now
           `Product::query()->where('slug', ...)`, which is character for character the module's
           own parent lookup, so the containment cannot disagree with the page about which product
           it is. `Product` carries no `SoftDeletes`, so the two spellings select the same rows.
           Recorded because "a raw query became Eloquent" is the improvement this assertion's own
           message asks to see written down. */
        /* GAP-143 (a) / `GAP-1399`+: 328 -> 329 in `app/` on 2026-12-03. ONE
               `DB::table('orders')` statement in
               `App\Services\HistoricalTaxOverchargeReport::forStore()`, the READ-ONLY
               historical impact assessment the owner's ruling required (*"Prepare a
               read-only impact assessment"*). It carries `->where('store_id', $storeId)`
               at the call site, which is why the `orders` unscoped half below does NOT
               move, and `HistoricalTaxOverchargeReportTest` asserts the read-only
               property twice -- by comment-stripped source census over a closed list of
               forbidden names, and behaviourally with `DB::listen()` requiring every
               statement's verb be `select` or `pragma`. Raw rather than Eloquent
               DELIBERATELY: `Order` is `Cachable`, and an assessment of what is stored
               must not read a cache that a later Eloquent write would have flushed. */
        /* 329 -> 331 in `app/` on 2026-12-03, AT INTEGRATION AND NOT BY THE CHANGE THAT CAUSED IT.
           Both new sites are in `App\Http\Middleware\ModuleAdministrativeRouteGuard` and both read
           `stores` BY SLUG for the P1-SEC-97/99 rules: the stored slug of every matched row, for the
           single-path-segment SHAPE check, and every matched row's `created_by`, for the
           `tenant-store-slug:` ownership rule. They are SECURITY CONTROLS, so this is raw exposure
           being ADDED by a tightening, which is the one direction this ratchet is easiest to misread.
           Neither can carry a `store_id` predicate -- the row IS the store -- so both land in the
           unscoped half of the `stores` row below, by design and not by omission. Classified per site
           in `OwnedPathRawQueryInventoryTest` (47 -> 49), which is where the reasoning lives.
           MEASURED AT INTEGRATION rather than noticed by the lane: `tests/Feature/Tenancy` is in no
           lane's per-slice set, so the red landed on the integrator two merges later -- exactly the
           hazard CLAUDE.md records for this directory. */
        /* 331 -> 335 in `app/` on 2026-12-04 [`P04-CH-01` / `CHAN-001`..`CHAN-004`], BY THE LANE
           AND NOT AT INTEGRATION — which is the difference from the note immediately above, and
           the reason it was run here: this diff adds raw statements to `app/`, and CLAUDE.md
           records that `tests/Feature/Tenancy` is in no lane's per-slice set, so the red otherwise
           lands on the integrator two merges later.
           FOUR sites, and THREE of them are the tenant resolver itself —
           `App\Support\Channels\MerchantChannelAccess`, the one answer to "which store is this
           principal allowed to act on" for the merchant sales-channel screen:
             - `stores` by `created_by` — the principal's OWNED SET, from `creatorId()`.
             - `users` by id — is that tenant root a type-`admin` row? P1-SEC-67b requires it,
               because a merchant who demotes their own `type` drops `creatorId()` to 1, the
               OPERATOR, and the owned set would become the operator's stores.
             - `stores` by id — does the operator's `current_store` pointer name a row that
               exists? There is deliberately no fallback to the literal 1, because picking a
               tenant's store for a principal who named none would be somebody's live catalogue.
           The fourth is `App\Http\Controllers\MerchantChannelController`'s `products` read, the
           catalogue the per-channel rules screen walks, WITH a `store_id` predicate built from the
           resolver's answer and never from request input.
           RAW RATHER THAN ELOQUENT, DELIBERATELY, AND FOR TWO DIFFERENT REASONS. The two `stores`
           reads and the `users` read ARE the tenancy decision, so they are asked of the table: a
           `Cachable` model between this answer and the row could serve a value a raw write had
           left stale, and `StoreScope::ownedStoreIds()` gives the same reason for the same read.
           The `products` read is raw because `Product` is `Cachable` AND absent from
           `config/tenancy.php`'s `scoped_models` — so Eloquent would add no predicate of its own
           AND could answer from a cache, which is the worst of both halves for a screen whose
           whole job is to show one tenant's catalogue.
           Two `stores` and one `users` statement cannot carry a `store_id` predicate — `stores`
           has no such column because the row IS the store, and `users` has none at all; both
           tables are already in this file's not-discriminated set, which therefore does not move.
           Per-site classification below: `products` 13 -> 14 with its unscoped half unmoved at 3,
           `stores` 31 -> 33 with its unscoped half 30 -> 32, `users` 8 -> 9 unscoped.

           335 -> 336 [2026-12-05, the `f-mkt` integration merge, `MKT-002` / `GAP-962`]: ONE new
           `DB::table()` statement, in `App\Support\Referrals\ReferralPrecisionSchema`, which asks
           the engine for the largest magnitude a referral column actually holds before a decimal
           migration narrows it -- a schema question about the table itself, so it is asked of the
           table and no `store_id` predicate belongs on it; the table is already in this file's
           not-discriminated set, which therefore does not move.
           MEASURED ON THE MERGED TREE, NOT SUMMED FROM THE TWO LANES, and that is the whole
           discipline here: both branches touch these censuses, and adding one lane's delta to the
           other's reading is how a figure arrives that no run ever produced. The attribution was
           then measured the same way, against the MERGE BASE rather than against ours -- a
           `git diff HEAD MERGE_HEAD` reports every file the other lane simply does not have as a
           deletion, which would have credited this merge with removing four views it keeps. */
        /* 331 -> 343 on 2026-12-05 [lane C-INV, `INV-002`/`INV-003`/`ORD-003`]: TWELVE, and
           ELEVEN OF THEM HAD ALREADY LANDED WITH NOTHING SAYING SO. Measured by stashing the
           twelfth and re-running: 342 against an expected 331. The eleven arrived across four
           files in earlier slices of this lane -- `WarehouseInventory` (the warehouse-to-warehouse
           transfer), `InventoryQuantities` (the single source of actual/reserved/available),
           `InventoryController` and the allocation writes that name their table through a class
           constant. The twelfth is `OrderFulfilment::stagesFor()`, the batch stage reader behind
           the follow-up centre. CLAUDE.md records why a lane does not notice: `tests/Feature/
           Tenancy` is in no lane's per-slice set, so the red waits for the integrator -- which is
           exactly what the note directly above this one says happened the last time. EVERY ONE OF
           THE TWELVE NAMES `store_id` AT ITS CALL SITE; no `no-store_id` count in the per-table
           map below moved, which is the half that would have mattered. */
        /* 343 AND 336 WERE EACH TRUE OF ONE LANE AND 348 IS TRUE OF THE MERGED TREE
           [2026-12-05, the `c-inv` merge]. The f-mkt lane's `ReferralPrecisionSchema` site and
           lane C-INV's twelve inventory sites are disjoint, and each lane read a tree that did
           not hold the other's work. MEASURED HERE IN ONE RUN rather than added: 336 + 12 gives
           348 by luck, and an arithmetic that agrees by luck teaches the wrong habit -- the
           per-table `products` row below needed 13 + 1 + 2, and the sibling census's builder-raw
           figure could not be reached by any sum of the two lanes' readings at all. */
        /* 335 -> 336 ON 2026-12-05 [`CUST-005`]: ONE `DB::table('order_refunds')` statement in
           `App\Support\Commerce\VerifiedPurchase::settledRefundOrderIds()`. It is clause 3b of the
           verified-purchase predicate: a refunded order must stop verifying a purchase, so creation
           and the new withdrawal (`VerifiedPurchaseReversal`) ask one question rather than two.

           WHY RAW AND NOT `OrderRefund::query()`, which is the question to ask of any new site
           here, and the answer is a cache one rather than a scope one. `OrderRefund` is `Cachable`;
           the obvious single-query form -- a `whereNotExists` subquery on the `Order::query()` read
           above it -- was written first and MEASURED STALE in both directions, because a write to
           `order_refunds` cannot invalidate an `orders` cache entry. A read that never reaches the
           model layer cannot be stale, and this predicate is the one thing between a refunded
           purchase and a badge still advertising it. `mutate-cust005-verified-purchase-withdrawal.py`
           restores both rejected shapes and the suite catches both.

           ITS unscoped HALF MOVES BELOW (`order_refunds` 2 -> 3) AND THAT THIRD SITE IS AN
           ARTEFACT OF THIS FILE'S OWN EXTRACTOR, NOT A CROSS-TENANT QUERY. The statement reads
           `->where(fn ($q) => $q->whereNull('store_id')->orWhere('store_id', $storeId))`, i.e.
           `and (store_id is null or store_id = ?)`, and
           `RawQueryTenancyInventoryTest`-independent evidence proves it behaves that way:
           `VerifiedPurchaseWithdrawalTest::test_a_refund_row_belonging_to_another_store_does_not_disqualify_the_order`
           files a store-B refund naming store A's order and store A's verification survives.
           What `statementAt()` sees is only the FIRST line, because its bound is
           `min($index + 25, count($lines))` and `$lines` is the SPARSE array `codeLines()`
           returns -- keyed by original line number with comment lines dropped. For any site whose
           line number exceeds the file's code-line COUNT the loop never executes, and
           `VerifiedPurchase.php` is 353 lines of which 96 are code with the statement at line 272.
           MEASURED REPO-WIDE, because the figure decides how much of this map to trust: **190 of
           the 408** raw sites present when it was taken are truncated to one line this way,
           -- AND THE DENOMINATOR HAS SINCE MOVED (409 on 2026-12-06, the fifth refund rail), WHILE
           THE NUMERATOR HAS NOT BEEN RE-MEASURED. So read this as a ratio of its own date and not
           as a live one; the per-directory map above is the live statement. The three other places
           in this file that referred to it used to repeat the denominator, which is the
           duplicated-figure hazard CLAUDE.md §3 records -- they now cite this note instead of
           restating it, because resyncing four copies of a figure nothing asserts is how the
           copies go stale one at a time. concentrated in the comment-heavy
           service files (`WarehouseInventory` 13, `PlanPurchaseIntent` 12, `SaasOperationsProbe`
           10, ...), so the unscoped column is systematically OVER-reported wherever a predicate
           sits on a continuation line. NOT FIXED HERE, deliberately and for the reason the sibling
           file gives for not widening its pattern: a one-line change to the bound would re-classify
           sites across this whole map at once, which is an integration decision affecting every
           lane's branch rather than a side effect of a `CUST-005` slice. It is reported with its
           measurement so that decision is cheap. */
        /*
        348 -> 349 [2026-12-05, the `m-reviews` merge]: the one `order_refunds` site above,
           measured. The lane read 335 -> 336 against its own tree and said so; 349 is what the
           merged tree holds. THE LANE'S OTHER CLAIM WAS CHECKED RATHER THAN TAKEN: it stated
           that the statement is NOT builder-raw, and the sibling census's four figures are
           unchanged on this run, so the claim holds. */
        /* 335 -> 337 in `app/` on 2026-12-05 [`PRD-003`/`PRD-006`], BY THE LANE AND NOT AT
           INTEGRATION, for the reason the note above gives: this directory is in no lane's
           per-slice set, so an unmoved figure here lands on the integrator two merges later.
           TWO SITES, BOTH READS OF A REFERENCE TABLE, BOTH CARRYING `store_id`:
             - `App\Services\ProductCollectionResolver::rulesNamingOwnRows()` — does the row a
               smart-collection rule names belong to THIS store? `->where('id', $key)
               ->where('store_id', (int) $storeId)->exists()`.
             - `App\Http\Controllers\ProductCollectionController::formData()` — the id/label
               reference list the rule editor prints, `->where('store_id', ...)->pluck('name','id')`.
           RAW RATHER THAN ELOQUENT, DELIBERATELY: the table is chosen from a CLOSED MAP
           (`CollectionRule::tables()`, four entries, asserted in both directions by
           `CollectionRuleTest::test_every_field_naming_another_row_has_a_table_and_no_other_field_does`),
           and the Eloquent alternative is a map of MODEL CLASS NAMES resolved at run time — a
           worse object to hold dynamically than a table name, and two of the four models carry no
           working scope anyway (`Category` is registered with `StoreScope` and absent from
           `config/tenancy.php`'s `scoped_models`, so Eloquent would add no predicate here either).
           The predicate is therefore written out at both call sites, which is what this census
           asks for.
           Per-table classification: `categories`, `product_brands`, `product_labels` and `tags`
           each gain a SCOPED site, so no unscoped half moves and the per-table assertion below
           does not change. */
        /*
           337 AND 349 WERE EACH ONE TREE'S READING; 351 IS THE MERGED TREE'S [2026-12-05, the
           `n-catalog` merge]. The two collections reference-table reads above are disjoint from
           everything the other four lanes added, measured in one run. */
        /*
           351 -> 361 on 2026-12-05 [`PRD-005`, complementary products]: all ten of
           `app/Services/ProductComplements.php`'s statements. `packages` is untouched.

           NINE OF THE TEN NAME `product_complements` THROUGH A CLASS CONSTANT (`self::TABLE`), so
           they are invisible to the per-table map below, which can only key on a literal -- this
           per-directory total is the ONLY place they show, which is exactly the blindness the
           `TopSellersByOrderCount` note above records for a `$table` variable. Every one of the
           nine carries `->where('store_id', $store)`, with the store coming from
           `getCurrentStore()` on the merchant side or the ROUTE'S OWN STORE on the storefront
           side, never from `$request->store_id`.

           THE TENTH IS THE LITERAL `DB::table('products')` IN `isProductOfStore()`, and it is the
           same heuristic artifact as the `AuctionBidIdentityGuard` entry under `products` below:
           it carries NO `store_id` predicate and must not, because the question is whether the
           ROW belongs to this store and the row has to be fetched before anything can be compared.
           It counts as scoped only because the statement SELECTS that column. The real control is
           the comparison that follows, and
           `ProductComplementsTest::test_another_stores_product_cannot_be_made_a_complement`
           turns red when it is deleted. */
        /* AND LANE P-MKT2'S PARAGRAPH FOLLOWS VERBATIM WITH ITS FIGURE NOT TAKEN -- it measured
           351 -> 352 on a base carrying none of the merges above, and 361 is not raised to 362
           by arithmetic here. EXPECTED RED ON THIS BRANCH by instruction; MEASURED for the
           hand-off: app 362, packages 45. */
        /* 351 -> 352 [2026-12-05, lane P-MKT2 / `MKT-001` (d)]: ONE new statement, the
           per-coupon redemption count in `App\Support\Metrics\CouponRedemptionsByCoupon::forStore()`.
           IT CARRIES AN EXPLICIT `orders.store_id` PREDICATE, which is the only predicate available:
           `order_coupon_details` HAS NO `store_id` COLUMN of its own -- measured, and
           `CouponRedemption`'s docblock records it -- so the tenant predicate can come only from the
           order the detail row belongs to, and the statement joins `orders` to get it. The store id
           is a method parameter every caller derives from `getCurrentStore()`, and a non-positive
           one returns an empty tally rather than running the query, so there is no fail-open arm.
           Per-table classification: `order_coupon_details` enters the map below at [1, 0]. */
        /* 361 -> 397 ON 2026-12-05 AT INTEGRATION, the eleven-lane batch re-measured in ONE pass
           on the integrated tree. +36, fully attributed: `ExchangeDifferenceCollection` +17,
           `OrderShipments` +13, `ReturnWindowPolicy` +3, `OrderExchange` +1, `RefundPolicy` +1 and
           `app/Support/Metrics/CouponRedemptionsByCoupon.php` +1. `packages` is UNCHANGED at 45,
           which is the half that says no lane reached into vendored code.

           `ServiceLayerRawQueryInventoryTest` measured +35 over `app/Services` in the same pass,
           and the difference is exactly the one site outside that directory -- two independent
           instruments agreeing where they overlap and differing only where their scopes do. A
           figure neither of them could cross-check would be a number with nothing behind it.

           AND THE PER-TABLE MAP BELOW IS WHERE THE SAFETY ACTUALLY LIVES: both rows that moved
           (`order_refund_settings` 1 -> 2, `orders` 16 -> 17) moved their TOTAL and left their
           no-`store_id` count exactly where it was, at 0 and 2. So 36 new raw statements added
           /*
           ZERO new cross-tenant reach, which is the only thing this census is for.
           404 -> 405 in app/ on 2026-12-06 [`CHAN-004` / `P04-CH-01` obligation 4]: ONE
           `DB::table('products')` statement in
           `App\Http\Controllers\MerchantChannelController::imports()`, which lists the store's own
           products for the dropdown a merchant answers an unmatched channel line with. It names
           `store_id` -- so `products` moves 17 -> 18 in the per-table map below and ITS UNSCOPED
           HALF STAYS AT 3, which is the assertion that matters. Written as a raw builder read
           rather than through `Product` deliberately: `Product` is NOT in `config/tenancy.php`'s
           `scoped_models`, so Eloquent would supply no predicate either and the raw form makes the
           hand-written one visible to this census. The importer's own reads are `$this->db->...`
           and are not `DB::` entry points, so they do not land here; they are covered by
           `ChannelOutboundSyncTest::test_every_statement_in_the_channels_namespace_names_the_tenant`,
           which requires the tenant column to be named in the statement's own SOURCE. */

        /* 404 -> 412 ON 2026-12-06 [`INV-002`, the reservation ledger]: EIGHT new statements, all
           in `app/Services/StockHolds.php` (seven) and `app/Http/Controllers/StockHoldController.php`
           (one). `packages` is UNCHANGED at 45.

           SEVEN OF THE EIGHT ARE INVISIBLE TO THE PER-TABLE MAP BELOW, because they name
           `product_stock_holds` through a class constant (`self::TABLE`) -- the same blindness the
           `ProductComplements` note above records, and this per-directory total is the only place
           they show. **EVERY ONE OF THOSE CARRIES `->where('store_id', $store)`**, and the store is
           an argument every caller derives from `getCurrentStore()` or from the authenticated
           principal, never from `$request->store_id`; a non-positive one returns zero or null
           without running a query, so there is no fail-open arm. Six of them share ONE private
           predicate (`StockHolds::activeFor()`), which is also where the `released_at` and
           `expires_at` filters live, so the tenant predicate cannot be forgotten by a new reader
           without leaving the method that has it.

           THE ONE EXCEPTION IS `rowById()`, WHICH CARRIES NO `store_id` AND MUST NOT: it is the
           ASK-ABOUT-THE-ROW lookup that lets `StockHoldController::release()` tell *"that is not
           your reservation"* from *"that reservation is gone"*. It names its table through the
           constant too, so it does not reach the map below; the comparison that follows it is the
           control, and `StockHoldScreenTest::test_another_stores_hold_is_neither_listed_nor_releasable`
           turns red when it is deleted.

           The EIGHTH is the literal `DB::table('products')` in `StockHoldController::index()`, which
           reads the names of the held products WITH a `store_id` predicate. The two literals in
           `StockHolds::lockedTarget()` are classified per-table below and are the ones worth
           reading. */
        /* 412 -> 413 IN app/ ON 2026-12-06 AT INTEGRATION, AND THE CAUSE IS KNOWN AND SAFE.
           Two lanes merged the same day each adding a raw `orders` read -- `PickList::forOrders()`
           (the wave pick list) and `InventoryQuantities::reservedAcross()` -- and the
           (the wave pick list) and `InventoryQuantities::reservedAcross()` --
           [CITATION CORRECTED 2026-12-06, `INV-003`: this read `reservedFromOrders()`, a method
           that has never existed on that class. It arrived with the integration commit that wrote
           this note and left `CitedMethodsExistTest` RED on the integration head, which is the
           argument for citing a method rather than a line in its sharpest form -- a METHOD
           citation that names nothing is CAUGHT, where the line number it replaced would have
           pointed at plausible code and been believed. The raw `orders` read with the `store_id`
           predicate this sentence is about is `reservedAcross()`, verified by reading it.] and the
           per-table figures below moved by ONE, not two, so one of the two was already counted at
           the previous head. CHECKED RATHER THAN INFERRED FROM THE UNSCOPED COUNT HOLDING AT 2:
           both read `->where('store_id', ...)` explicitly, and in both the store comes from
           `getCurrentStore()` by way of the caller, never from request input -- which is the
           distinction that has produced four defects here. `Order` is in no `scoped_models` list,
           so in each case that `where` IS the whole of the isolation. */
        /* 404 -> 417 on 2026-12-06 [`P05-09`, the campaign composer]: THIRTEEN statements, twelve in
           `App\Support\Marketing\Campaigns` and one in `App\Services\Marketing\CampaignSender`.
           THE CENSUS THAT MOVED IS THE LIVE ONE AND THE REASON IS KNOWN -- the thirteen were located
           and read before this figure moved, which is what this assertion's own message asks for.

           WHY RAW AT ALL, which is the question this census exists to make somebody answer: CLAUDE.md
           forbids adding a file to `app/Models/` without editing a paragraph in CLAUDE.md itself, and
           a global scope would be inert on the path that matters anyway -- `null_tenant => 'open'`,
           and the scheduler command that sends due campaigns resolves no tenant. `ReferralRewards`
           made the same choice on the same grounds and recorded it. So the predicate is explicit, and
           it is written once per statement rather than once per call site.

           TWELVE OF THE THIRTEEN CARRY `->where('store_id', $storeId)`, with the store coming from
           `OperatorStoreSelection::reportStoreId()` on the merchant side and from the CAMPAIGN ROW'S
           OWN `store_id` on the scheduler side, never from `$request->store_id`.

           THE THIRTEENTH IS `Campaigns::due()`, AND IT HAS NO STORE PREDICATE ON PURPOSE. It is the
           scheduler's entry point: it answers across every tenant because a console command resolves
           none, and every row it returns carries its own `store_id`, which is the value the sender is
           then given. `DueCampaignSweepTest::test_each_tenants_campaign_is_sent_with_its_own_store`
           drives two tenants in one sweep and asserts each message carries its own store, and
           `test_the_other_tenant_cannot_send_this_campaign` asserts the sender refuses a foreign id.

           PER-TABLE CLASSIFICATION: NONE, and that is a blindness rather than a clean bill. Both
           tables are named through class constants (`self::TABLE`, `self::RECIPIENTS_TABLE`), so they
           are invisible to the literal-keyed map below -- exactly the artifact the `ProductComplements`
           note above records for nine of its ten statements, and the `TopSellersByOrderCount` note for
           a `$table` variable. This per-directory total is the only place they show. */
        /* 417 -> 422 on 2026-12-06 [`MKT-005`, lane G, the referral journey]: FIVE statements in
           `App\Support\Referrals\ReferralProgramme`, the first-party service that gives a shopper
           their referral link and a merchant a report on the programme. Four read
           `affiliate_transactions` and one reads `audit_logs`; the per-table map below moves with
           them (4 -> 8 and 2 -> 3), and in BOTH tables the second figure -- the sites with no store
           discriminator -- is unchanged, because every one of the five carries
           `->where('store_id', $storeId)` with the store taken from the authenticated principal's
           own resolution and never from request input.

           WHY RAW: `ReferralRewards`'s own docblock argues it at length and this service follows
           it rather than restating it -- the three tables are VENDORED-OWNED, a first-party
           Eloquent model over them would be a second authority for the same rows, and the vendored
           models are not reliably autoloadable here (`ProductAffiliate` is not in
           `PackageServiceProvider`'s `$staticAddons`). The `customers` reads in the same class go
           through the Eloquent model instead, because `Customer` is `Cachable` and a raw write to
           it would leave later Eloquent reads serving the pre-write row.

           AND NONE OF THE FIVE IS BUILDER-RAW. An earlier draft summed the commission with a
           `selectRaw` product of two columns -- there is no stored amount column -- which would
           have added a dynamic raw site to the blind spot `BuilderRawQueryVisibilityTest` measures.
           It is now a bounded read summed in PHP through `ReferralRewards::commissionOn()`, the one
           place that arithmetic lives. */
        /* 422 -> 428 on 2026-12-06 [`MKT-005`, lane G, the loyalty programme]: SIX statements in
           `App\Support\Loyalty\LoyaltyProgramme`, the first-party programme that earns, redeems and
           reverses loyalty points. (That file now holds SEVEN, and the shape of the figure is why
           this clause is worth re-reading rather than trusting: the `coupons` read below LEFT for
           `Coupon::findByExactCode()` and two arrived afterwards, `reverseForOrderId()`'s `orders`
           read and `GAP-964`'s idempotency check, so the composition changed three times while the
           sentence stood still. The per-table map is the measured statement; this is its history.)
           Five read `loyalty_point_transactions` and one reads `coupons`;
           the per-table map below moves with them (1 -> 6 and 2 -> 3) and in BOTH tables the second
           figure -- the sites with no store discriminator -- is unchanged, because every one of the
           six carries `->where('store_id', $storeId)` with the store taken from the order or from
           the authenticated principal's own resolution, never from request input.

           WHY RAW AT ALL, when `LoyaltyPointTransaction` is a first-party model this class also
           uses. Each of the six is an AGGREGATE or an EXISTENCE check -- four `sum()`s, a `count()`,
           a `distinct()->count()` and an `exists()` -- over a table whose model is deliberately NOT
           `Cachable` (it is one of the 46 exceptions CLAUDE.md lists, and `AuditLog` is in that list
           for the same reason: a log that serves a stale read cannot be reconciled against
           anything). Going through the model would buy nothing and would put a money-adjacent
           aggregate behind a layer whose caching behaviour is the thing being avoided. The
           `historyFor()` READ, which the shopper's panel renders, does go through the model.

           AND NONE OF THE SIX IS BUILDER-RAW. `summaryFor()`'s first draft was a single
           `groupBy('kind')` with `selectRaw('count(*)')` and `selectRaw('sum(points_delta)')`, which
           would have added two dynamic raw projections to the blind spot
           `BuilderRawQueryVisibilityTest` measures, to save two round trips on a screen a merchant
           opens by hand. It is four builder aggregates instead. */
        /* 428 -> 437 ON 2026-12-06 AT INTEGRATION, AND THE FIGURE IS MEASURED ON THE MERGED
           TREE. Five deltas from two lanes land in one number: +8 `INV-002` stock holds, +1
           `PickList::forOrders()`, +13 `P05-09` campaign composer, +5 `MKT-005` referrals, +6
           `MKT-005` loyalty. 404 + 8 + 1 + 13 + 5 + 6 = 437 AGREES with what the census reports
           here, which is a cross-check and NOT the source -- each branch's own note above is
           honest about its own tree and short against the merge, which is why both lanes' prose
           is kept whole rather than reconciled into one paragraph. RELEVANT TO THIS FILE'S
           SUBJECT: only the `INV-002` delta moves a bucket below (one projection); all 24 of the
           marketing and pick-list statements are bound-parameter builder calls, as both notes
           state and as the unchanged invisible-site figures confirm. */
        /* 437 -> 458 ON 2026-12-06 AT THE LANE-E INTEGRATION, AND NEITHER HALF OF IT WAS DECLARED
           BY THE BRANCH THAT CAUSED IT -- which is this file's own standing hazard arriving again:
           `tests/Feature/Tenancy` is in no lane's per-slice test set, so a lane can add twenty-one
           raw entry points and leave this census red for the integrator to find. +21, measured on
           the merged tree and attributed per FILE by re-running the census's own pattern over each
           file at its pre-merge revision and again after (the attribution is a measurement, not an
           arithmetic):

             +13  app/Console/Commands/CouponDuplicateRedemptionReport.php
             + 5  app/Services/CouponRedemptionGuard.php
             + 2  app/Services/CouponRedemptionRecorder.php
             + 1  app/Http/Controllers/MerchantChannelController.php  (`CHAN-004`, attributed in the
                  branch's own note above, which measured it against a base this figure is not)

           AND THE UNSCOPED HALF ROSE FOR THE FIRST TIME IN THIS FILE'S HISTORY -- `coupons` 0 -> 3,
           `order_coupon_details` 0 -> 3, `orders` 2 -> 3, `customers` 3 -> 4, and a brand-new
           `user_coupons` row at 8 of 9. That is the alarm this census exists to raise, so it was
           investigated before it was re-pointed, and an INDEPENDENT review (`tenant-authz-reviewer`,
           not the authoring lane) traced all twelve call sites of the new guard. Three facts settle
           it, and all three are structural rather than a judgement:

             1. `user_coupons` AND `order_coupon_details` HAVE NO `store_id` COLUMN AT ALL -- read
                in their migrations, not inferred. No predicate on those tables is available to
                write, so their unscoped count can only ever equal their total, and the sibling
                assertion below (`only these tables are both tenant discriminated and rawly
                unscoped`) correctly refuses to list either of them.
             2. The guard's five statements are keyed on a `coupon_id` whose row was resolved one
                statement earlier through `Coupon::findByExactCode(..., fn ($q) => $q->where(
                'store_id', $store->id))` -- PARENT CONFINEMENT, the pattern this file treats as
                legitimate where a child table carries no discriminator of its own. The review
                confirmed no call site derives `$store` from request input: ten take it from
                `getStore($slug)` and the seven gateway returns take the slug from the SERVER-STORED
                checkout state, not from the returning request.
             3. The report command's thirteen are an operator instrument -- an artisan command with
                no HTTP route, read-only by construction (`CouponDuplicateRedemptionReportTest`
                scans its source for a write), carrying an optional `--store` filter. Unscoped by
                design: an operator looking for duplicate redemptions across the platform must see
                every store's.

           ONE CENSUS CAVEAT THE REVIEW RAISED AND IT IS RECORDED HERE RATHER THAN SMOOTHED OVER:
           two of the report's joined statements name `orders.store_id` only INSIDE
           `->when($storeId !== null, ...)`, so this source-reading census credits them as scoped
           while the predicate applies only when `--store` is passed. The default really is
           all-stores. That is correct for the instrument and wrong for the census's reading, and it
           is the census-reads-source limit stated plainly instead of being counted as a control.

           WHAT THE REVIEW DID FIND is in the two commits that follow it: the per-user e-mail limb
           counted JOIN ROWS rather than redemptions (so a duplicate billing row, or a redemption
           carrying the default `order_id = 0`, could raise a REFUSAL the preview had not made --
           fixed, with two cases that are red without the fix), and the report's section cap was
           shadowed by the coupon's own cap. Neither changes a figure in this file. */
        /* 458 -> 459 [2026-12-06, `INV-002`'s binding ruling, lane B's second merge]: ONE
           statement, `StockHolds::storeForProduct()`'s
           `DB::table('products')->where('id', $product)->value('store_id')`. THE BRANCH DECLARED
           THIS DELTA AND ITS OWN READING AGREES WITH MINE -- it measured 412 -> 413 on a base
           carrying none of the merges above, and the merged tree measures 458 -> 459. **Two
           readings that BRACKET rather than add is the only cross-check worth having here**, and
           this is the first merge today where a lane's declared delta and the integrator's
           measurement matched on every one of the six figures it moves. Its prose is kept whole
           above and below with its own tree's arithmetic untouched. */
        /* 459 -> 462 [2026-12-06, `MKT-003`, lane G's merge]: FOUR NEW AND ONE REMOVED, so the net is
           three and the pair says more than the total. `BogoRule::standsDownFor()` walks the ownership
           chain of one store id -- `stores` by `id`, `users` by `id` for the owner's `plan_id`,
           `plans` by `id` for the module list, and `product_pricing_rules` by `store_id` -- to answer
           whether the vendored pricing engine is the authority for that store, so that two engines
           never discount one basket. The one that LEFT is `LoyaltyProgramme::issueCode()`'s raw
           `coupons` read, now routed through `Coupon::findByExactCode()`; the per-table `coupons` row
           carries that story. MEASURED on the merged tree: the branch declared 428 -> 431 against its
           own base and 462 is what this census reports here, which BRACKETS rather than sums. */
        /* LANE M's ARRIVING NOTES, 2026-12-06, kept because each states WHY a statement is the
           shape it is -- the figure itself is re-derived below by running this census on the merged
           tree, never by adding lane M's delta to this tree's total.
             `P01-LEDGER-SEC-32` (c)/(d): SIXTEEN statements on `settings` across
           `App\Services\HostControlProof` (the DNS-control challenge),
           `App\Services\HostClaimRelease` (the operator's release path), `HostClaims::claimWouldBeLive()`
           and `DomainVerificationController`. TWELVE name `store_id` -- every read, every insert
           and the one table-wide listing -- and FOUR are writes keyed on the PRIMARY KEY of a row
           the same method has just read under a `store_id` predicate, so the id is a scoped read's
           return value and not a request value. All four are declared by name with their reason in
           `ServiceLayerRawQueryInventoryTest::STORE_LESS_BY_DESIGN`. Raw rather than Eloquent for
           the reason both services' docblocks give: `Setting` is `Cachable`, so an Eloquent read of
           a row just written serves the pre-write miss for the rest of the process -- here, a
           challenge token that no longer matches the record the merchant was told to publish -- and
           `Setting`'s `saving` event IS `HostClaims::assertFree()`, the very rule the challenge is
           a precondition of.
             `P01-LEDGER-ORD-09` residual: TWO statements in
           `StampOrderDocumentCredentialOnMail::storeOwnsOrder()`, the host-side rewrite of the
           vendored modules' emailed order links -- a `stores` lookup by SLUG (the tenant resolution
           itself, so store-less by definition) and an `exists()` on the orders table the URL's path
           names, carrying `where('store_id', <the slug store>)`. The second is deliberately a
           scoped `exists()` rather than "read the store_id and compare in PHP", because the read
           form would be counted as SCOPED by this very census while carrying no predicate.
             `P01-B1`/`P01-B2`: the two reads of `ModuleStorefrontInputGuard::orderReview()`, both
           attributed in the per-table rows above. */
        /* 412 -> 413 ON 2026-12-06 [`INV-002`, the BINDING ruling, same lane same day]: ONE more
           statement in `app/`, `StockHolds::storeForProduct()`'s
           `DB::table('products')->where('id', $product)->value('store_id')`. It is the one place
           *"a variant's store is its product's store"* is implemented, extracted so that the holds
           path, the quantity projection and the sale gate cannot drift into three answers. Keyed
           per table below (`products` scoped half 19 -> 20, unscoped UNCHANGED at 3) and split by
           `ServiceLayerRawQueryInventoryTest` (202 -> 203, scoped 130 -> 131, store-less UNCHANGED
           at 72). It NAMES `store_id` as a projection rather than a predicate, deliberately: see
           the per-table note. */
        /* 428 -> 431 in `app/` on 2026-12-06 [`MKT-003`, lane G]: FOUR NEW AND ONE REMOVED,
           which is why the net is three and why the pair matters more than the total.
           `BogoRule::standsDownFor()` walks the ownership chain of one store id -- `stores` by
           `id`, `users` by `id` for the owner's `plan_id`, `plans` by `id` for the module list,
           and `product_pricing_rules` by `store_id` -- to answer whether the vendored pricing
           engine is the authority for that store, so that two engines never discount one
           basket. The removed one is `LoyaltyProgramme::issueCode()`'s raw `coupons` read,
           which now goes through `Coupon::findByExactCode()`; it was refused by
           `CouponDiscountAuthorizationTest` and the chokepoint is the right answer. */
        /* 431 -> 432 in app/ on 2026-12-06 [`MKT-006`, lane G]: ONE `DB::table('orders')` read in
           `App\Support\Loyalty\LoyaltyProgramme::reverseForOrderId()`, the new entry point the
           refund observer calls. It is keyed on the order's PRIMARY KEY and its whole purpose is to
           derive the store and the customer from the stored row rather than take either from the
           caller -- the same shape as the `orders` reads already in the unscoped set below, and for
           the same reason: a `store_id` predicate here would be circular, since there is nothing to
           compare against until this read answers. */
        /* 413 -> 419 IN app/ ON 2026-12-06 [`INV-003`, the stock-history record]: SIX new raw
           statements, all of them deliberate and each one named here so a reader does not have to
           find them.

           THREE in `App\Services\StockCorrections` -- the `insert` in `record()` and the reads in
           `forLine()` and `forProduct()`. TWO in `App\Services\StockMovement` -- `forLine()` and
           `forProductLines()`, the merchant-facing readers that table had no reader for. ONE in
           `InventoryController::history()`, which lists the product's variants so the history can
           label each line.

           WHY RAW AND NOT ELOQUENT, which is the question this census exists to make somebody
           answer: `stock_corrections` has NO model at all, deliberately -- most models in
           `app/Models` are `Cachable`, this table is written on the product-save path and read on
           the screen right afterwards, and `ClaudeMdCachableModelClaimTest` asserts that directory's
           file count against `glob`. `stock_movements` is raw for the same two reasons, recorded in
           its own service's docblock since E13.

           FIVE OF THE SIX NAME `store_id`. The sixth does not and MUST not; it is the
           `product_variants` read, and the argument is in the per-table note below, where the
           unscoped count moves. */
        /* 419 -> 423 in app/ on 2026-12-06 [`INV-002`, the admin API read door for held stock]:
           FOUR `DB::table()` statements in `Api\StockHoldApiController` -- `stores` (the ownership
           query the caller's `store_id` is checked against), `products` (the product the caller
           named, read UNFILTERED by design), `product_variants` (with `store_id` AND `product_id`)
           and `products` again (the one-query name lookup, with `store_id`). THREE OF THE FOUR
           NAME `store_id`; the fourth must not, and the per-table note below carries the argument
           and the fact that this census cannot SEE that it does not. */
           /*
           ZERO new cross-tenant reach, which is the only thing this census is for. */
        /* 404 -> 405 in app/ on 2026-12-06 [`ANA-003`(b)]: ONE `DB::table('orders')` statement,
           `App\Support\Reports\CustomReportRun::compute()`'s query behind a merchant-defined
           report. It is raw because the report's population and grouping are composed from a
           closed vocabulary and chunked, and because doing the date bucketing in PHP (Carbon) is
           what keeps the feature off MySQL-only date functions -- the hazard CLAUDE.md records as
           having hidden an 18-site date-boundary bug behind HTTP 500s on SQLite. THE PREDICATE IS
           ON THE SAME STATEMENT: `->where('orders.store_id', $storeId)` is the first call after
           `DB::table('orders')`, and `$storeId` comes from `resolveStore()` on the screen path and
           from the schedule row's own `store_id` on the runner path, never from request input
           (asserted in both directions). So the per-table map below moves `orders` 17 -> 18 in
           TOTAL and leaves its no-`store_id` count at 2. */
        /* 404 -> 427 ON 2026-12-06 [`SUPPORT-001` and `IAM-001`, lane I], AND IT WAS RED FOR TWO
           COMMITS BEFORE ANYBODY LOOKED. Fully attributed, measured with comments stripped by
           `token_get_all()` because both files' docblocks quote `DB::table()` in prose and a naive
           grep reads 24: `app/Services/SupportTeams.php` +17 (the support TEAM desk -- three
           tables with no `store_id` column, whose tenant is the OWNER, each statement declared by
           table with its predicate shape in `ServiceLayerRawQueryInventoryTest`'s
           `STORE_LESS_BY_DESIGN`) and `app/Support/Iam/OperatorDelegations.php` +6 (the
           operator-capability delegation store, which is PLATFORM data by definition -- a
           delegation is made by the operator to their own staff and no store is party to it).
           `packages` is UNCHANGED at 45, the half that says no lane reached into vendored code.

           THE PER-TABLE MAP BELOW IS CORRECTLY UNCHANGED, which is the figure to read beside this
           one: all 23 are `DB::table(self::CONSTANT)`, so they fall under this class's LIMIT 2 --
           not attributable to a literal table name, counted in this total only -- and
           `test_only_these_tables_are_both_tenant_discriminated_and_rawly_unscoped` does not move
           either, because none of the five tables involved carries a `store_id` to be unscoped
           against.

           THE LATENESS IS THE LESSON AND IT IS NOT A NEW ONE. `tests/Feature/Tenancy` is in no
           lane's per-slice set, so a lane can ship a green slice twice over while three censuses
           in this directory are red; CLAUDE.md records the same shape costing a day when
           `ReportController`'s raw projections left. This was found by running the directory for
           an unrelated slice, two commits after the first of the two that moved it. */
        /* 427 -> 429 in app/ on 2026-12-06 [`SUPPORT-001`, lane I]: the support QUEUE and the
           HAND-OVER used when a staff member leaves. Both statements are in
           {@see \App\Services\SupportTicketAssignments::handOver()} -- the confined ticket's
           existing assignment row read, then the single update that re-owns it. Neither names
           `store_id`, for this service's standing reason: `support_ticket_assignments.store_id`
           MIRRORS the ticket's and the ticket's is NULLABLE, so a predicate on it would make an
           operator-owned assignment unreadable by its own door. The check is the CALLER's
           confinement and it is ratcheted across three callers by
           `ServiceLayerRawQueryInventoryTest::test_every_support_assignment_caller_confines_the_ticket_first()`,
           which asserts each caller's shape and not merely its presence. The slice's other two new
           files, `app/Services/SupportQueue.php` and
           `app/Support/SupportAccess/SupportAccessTrail.php`, add NO raw entry point: the queue
           reads the builder its caller confined and the trail reads `AuditLog` through Eloquent. */

           /* 429 -> 435 in app/ on 2026-12-06 [`J31`'s approver limb, lane I]: SIX `DB::table()`
              statements in the new {@see \App\Services\Kyc\KycReviewers} -- the reviewer's live
              authorities read, the existing-grant read, the refresh update, the insert, the
              revocation update, and the operator's history read.

              **NONE OF THE SIX NAMES `store_id`, AND IT IS NOT AN OMISSION: `kyc_reviewers` HAS NO
              SUCH COLUMN AND MUST NOT.** A delegation is a PLATFORM authorisation -- the operator
              appointing somebody to review other tenants' identity papers -- so a `store_id` on it
              would be meaningless at best and, if any reader took it for a tenant predicate, would
              suggest a merchant could hold one. Every read is keyed on `reviewer_id` (the
              authenticated principal's own id, never request input) or on the row's own primary
              key; what confines a REVIEW is the authority list these rows produce, applied by
              `KycVerificationController::queue()` and `KycAccess::permitsReviewOf()`, and the
              conflict-of-interest refusal there is the only place a store id is compared at all.

              A SEVENTH `DB::table(` IS IN THE FILE AND IS DELIBERATELY NOT ONE OF THE SIX: it is in
              the class docblock, explaining why this service is a raw-table repository rather than a
              model. `grep -c` reads 7; this census strips comments and reads 6. That is the
              census-reads-comments trap landing in the paragraph that declares the figure, so the
              number is stated as the census measures it and the discrepancy is written down rather
              than left for the next reader to rediscover as a defect. */
        /* 404 -> 409 ON 2026-12-06 [the money lane, three slices]: ONE in
           `CodReconciliationReport` (`DB::table('orders')`, `P04-COD-01`), ONE in
           `StripeRefundDriver` (`P04-P6-05`'s refund rail, reading the capture's own row to
           derive the credential) and THREE in `GatewayReference` (`recordBoundCapture()`,
           `referenceFor()`, `settledAgainstBalance()`). **EVERY ONE PREDICATES ON `store_id` AND
           THE PER-TABLE no-`store_id` COUNTS BELOW ARE UNCHANGED**, which is the only thing this
           census asks: five new raw statements, zero new cross-tenant reach. The four in
           `app/Services` are itemised with their predicates in
           `ServiceLayerRawQueryInventoryTest`'s total. */
        /* 409 -> 410 ON 2026-12-06 [the money lane, the SECOND refund rail]: ONE more statement,
           `BraintreeRefundDriver::storeOfCapture()` -- the same shape as `StripeRefundDriver`'s,
           reading the capture's own `order_gateway_references` row to derive which store's
           Braintree credentials the refund is made with.

           IT DOES **NOT** PREDICATE ON `store_id`, AND THAT IS THE POINT OF THE STATEMENT RATHER
           THAN A GAP IN IT. The store id is what this read PRODUCES: the driver takes a capture
           reference and no store, and resolves the tenant from the platform's own durable record,
           so there is no caller parameter a wrong store could be passed through. A `store_id`
           predicate here would have to come from the caller, and CLAUDE.md records a predicate
           built from caller input as the cause of four separate defects. The `(gateway, reference)`
           pair it does predicate on is unique per store by the table's own
           `UNIQUE (store_id, gateway, reference)`.

           NEITHER OF THE TWO MAPS BELOW MOVES, for a mechanical reason worth stating so the next
           reader does not go looking: the argument is `GatewayReference::TABLE`, a constant, and
           `LITERAL_TABLE_PATTERN` captures only a QUOTED table name. The same is true of the
           Stripe statement counted in the note above. And `ServiceLayerRawQueryInventoryTest` does
           not move either, because its census globs `app/Services/*.php` -- top level only -- and
           both drivers live in `app/Services/Payments/Refunds/`. */
        /* 410 -> 407 ON 2026-12-06 [the money lane, `P04-P5-02` / the gateway-settings slice]:
           THREE REMOVED, which is the direction this assertion's own message calls *"an
           improvement worth recording here"*. `Api\DashboardController`'s `CodPayment()`,
           `BankPayment()` and `StripePayment()` each ended in a raw
           `\DB::insert('insert into settings ... ON DUPLICATE KEY UPDATE ...')`, and all three now
           go through `Setting::putForStore()`.

           FOUR THINGS WERE WRONG WITH THE STATEMENT AND ONLY THE LAST IS THIS CENSUS'S SUBJECT:
           it is MySQL-only, so it THREW on the suite's SQLite and no Feature test could reach the
           write at all (`AdminApiSettingsSecretsTest` drives that route and asserts
           `assertNotContains($status, [401, 403])`, which a 500 satisfies); `settings` has no
           unique index, so `ON DUPLICATE KEY UPDATE` had no key to conflict on and every save
           APPENDED a row; `Setting` is `Cachable`, so a raw write left Eloquent reads serving the
           pre-write row; and it bypassed the four `saving` guards the model applies to *"every
           Eloquent writer of `settings`"* -- `HostClaims`, `StoredPathPolicy`,
           `SettingOwnership` (P1-PLT-07) and `PlatformContentWriteGuard` (GAP-104).

           SO THE REMOVAL REDUCES CROSS-TENANT REACH RATHER THAN MERELY MOVING A FIGURE: the three
           statements wrote `settings` with a `store_id` taken from `$request->store_id`, and
           CLAUDE.md records a predicate built from caller input as the cause of four separate
           defects. `putForStore()` is passed `$store->id`, the row the handler authorised.

           THE PER-TABLE MAP BELOW DOES NOT MOVE, and a first draft of this note claimed it lost
           three `settings` rows -- MEASURED AND WITHDRAWN, because `LITERAL_TABLE_PATTERN` matches
           `DB::table('x')` and these three were `DB::insert()` with the table named inside a SQL
           STRING. So the map never saw them: the three most dangerous `settings` writes in the
           application were counted in the total and invisible to the map that is *"where the
           safety actually lives"*. That is worth carrying as a property of the instrument and not
           only of this change.

           407 -> 408 LATER THE SAME DAY [`P04-P6-05`]: ONE `DB::table()` statement in
           `App\Services\Payments\Refunds\MollieRefundDriver::storeOfCapture()`, the third gateway
           refund rail. It reads `order_gateway_references` by `(gateway, reference)` to learn WHICH
           STORE took the capture a refund is being made against, and the two rails before it hold
           the identical statement for the identical reason.

           IT IS RAW DELIBERATELY, AND THE REASON IS THIS CENSUS'S OWN SUBJECT. The alternative is
           an Eloquent read, which is what every `store_id` predicate in this inventory is there to
           protect; here the store is the ANSWER rather than the question, so a tenant-scoped read
           would be circular -- it would need the store to find the store. The predicate is the
           provider's own capture reference under a unique `(store_id, gateway, reference)`, and the
           tenant it yields is then the only one the refund's credentials can come from. So this
           site is a raw query that ESTABLISHES a tenant rather than one that forgets to filter by
           one, which is the same disposition the Stripe and Braintree rails carry.

           DRIVEN:
           `MollieGatewayRefundTest::test_the_credential_comes_from_the_captures_own_store` asserts
           the credentials come from the capture's store and not a caller parameter, and
           `::test_an_unrecorded_capture_is_unavailable_and_asks_nobody` asserts the refusal when
           this statement finds nothing. */
        /* 408 -> 409 ON 2026-12-06 (LATER) [`P04-P6-04`]: ONE `DB::table()` statement in
           `App\Services\RefundIntegrityService::refundsInFlightAtTheProvider()`, which reads
           `order_gateway_references` for refunds this order has already sent its gateway and the
           gateway has not confirmed, so the entitlement cap can subtract money already on its way.
           It predicates on `store_id` (from the ORDER, never from request input) and on `order_id`.

           WHAT IT BOUGHT, MEASURED: before it, an asynchronous rail left a payout in flight with
           the refund row still `Accept`, so a second press at a different figure derived a
           different idempotency key and the provider made a SECOND real refund -- 160.00 asked for
           against an entitlement of 100.00 (`AsyncRefundDoublePayoutTest`, written failing first).
           So this is a raw statement that REDUCES financial reach rather than one that forgets to
           filter, like the refund rails' three siblings above. */
        /* 409 -> 407 in app/ on 2026-12-06 [`P04-P5-02` residual, the money lane]: the LAST TWO
           raw `insert into settings ... ON DUPLICATE KEY UPDATE` statements, in
           `Api\DashboardController::EmailSetting()` and `::LoyalitySetting()`, now
           `Setting::putForStore()`. Three siblings left the same way earlier the same day; this is
           the remainder, and `DB::insert` no longer appears in that file at all. A REMOVAL here is
           the improvement this message asks for, and it carried two value defects with it -- the
           statement was MySQL-only, so no Feature test could reach either write.

           407 -> 408 [2026-12-06, the FOURTH refund rail]: ONE `DB::table()` statement in
           `App\Services\Payments\Refunds\XenditRefundDriver::storeOfCapture()`. Identical to the
           three rails before it, for the identical reason, and the disposition recorded against
           the Mollie entry above applies unchanged: the store is the ANSWER rather than the
           question, so a tenant-scoped read would need the store to find the store. The predicate
           is the provider's own invoice id under a unique `(store_id, gateway, reference)`, and the
           tenant it yields is the only one whose Xendit credential the refund can be drawn from.
           DRIVEN:
           `XenditGatewayRefundTest::test_the_credential_comes_from_the_captures_own_store`, which
           seeds a SECOND store with its own Xendit key and asserts it is not the one used.

           408 -> 409 [2026-12-06, the FIFTH refund rail]: ONE `DB::table()` statement in
           `App\Services\Payments\Refunds\AuthorizeNetRefundDriver::storeOfCapture()`. The FIFTH
           instance of one shape, and the disposition is unchanged for the fifth time: the store is
           the ANSWER rather than the question, so a tenant-scoped read would need the store to find
           the store. The predicate is Authorize.Net's own transaction id under a unique
           `(store_id, gateway, reference)`, and the tenant it yields is the only one whose
           Authorize.Net login id, transaction key AND MODE the refund can be drawn from -- the mode
           being the half that is specific to this rail, because a refund drawn from the wrong
           tenant there could also be sent to the wrong SERVER. DRIVEN:
           `AuthorizeNetGatewayRefundTest::test_the_credential_comes_from_the_captures_own_store`,
           which seeds a SECOND store with its own Authorize.Net account and asserts it is not the
           one used. */
        /* INTEGRATION 2026-12-06 (lane p-d-money). RE-MEASURED on the merged tree:
           app=541, packages=45. HEAD-alone measured 536 app here -- its 496 below was
           STALE (the tests/Feature/Tenancy drift CLAUDE.md records; this dir is in no
           lane's per-slice set). p-d-money-alone measured 409 (green on its base) and the
           merge adds +5 raw entry points over HEAD-alone -- its money-lane statements
           (CodReconciliationReport, the refund drivers' storeOfCapture, GatewayReference,
           RefundIntegrityService), every one predicating on store_id or establishing the
           store, none in packages. Both branches' own-tree figures are kept above; this
           tree's is the measured one. Full re-greening of the non-conflicted stale rows
           is deferred to the Feature-characterization milestone. */
        /* 432 -> 433 in app/ on 2026-12-06 [`GAP-964`, lane G]: ONE
           `DB::table('loyalty_point_transactions')` read in
           `App\Support\Loyalty\LoyaltyProgramme::alreadyReversedForExchange()`, the idempotency
           check behind an exchange's settled refund difference. It states `store_id`, `order_id`,
           `source` AND `kind`, so it adds nothing to the unscoped set below. It reads the adjusting
           rows' `reason` and tests the marker in PHP rather than with a `LIKE`, which keeps a
           caller-shaped string out of a SQL pattern on a money path and keeps the statement STATIC
           for this census -- the safe-set rule `CLAUDE.md` records for the concatenation blind
           spot. The same change MOVED two existing statements into
           `LoyaltyProgramme::headroomOn()` and one into `LoyaltyProgramme::ownerOf()` without
           changing their shape or their count. */
            /* INTEGRATION 2026-12-06 (lane p-g-marketing): RE-MEASURED to app=542 on the
               merged tree; lane G adds the one GAP-964 loyalty_point_transactions read.
               Both branches' per-table reasoning is kept; value measured, not summed. */
        // INTEGRATION 2026-12-06 (lane p-b-inv003): RE-MEASURED app 542 -> 543 on the merged tree.
        // INV-003's `StocktakeController::variantLines()` is the single new app raw-SQL site; the
        // lane's parallel INV-002 binding was dropped in favour of HEAD's, so nothing else moved.
        /* 543 -> 545 in app/ on 2026-12-06 [`P03-MP-01` §8 bullet 8, the platform store directory,
           lane I, integration]: TWO `DB::table('settings')` reads in the new
           `App\Support\Storefront\StorefrontDirectoryListing` -- `isListed()` (the merchant SEO
           panel's question, PREDICATED on `store_id` taken from the panel's own store and never
           from request input) and `excludedStoreIds()` (the platform sitemap's question,
           platform-wide by construction, which SELECTS `store_id`). Both name `settings` by a
           LITERAL and both are counted aware, so the unscoped half does not move. RE-MEASURED on
           the merged tree (545), not summed from the lane's own 437. Both are raw because `Setting`
           is `Cachable` on a non-taggable production cache; the WRITE path is Eloquent
           (`Setting::putForStore()`) and its tenancy is the ownership predicate in
           `StorefrontDirectoryListingController`, driven per principal by
           `PlatformDirectoryListingTest`. */
        /* 545 -> 550 in app/ on 2026-12-06 [lane p-f-storefront, integration]: FIVE
           `DB::table()` reads from CUST-003's storefront product grid -- `products` 23 -> 26 and
           `product_variants` 10 -> 12 in the per-table map below. Every one PREDICATES on
           `store_id` (the storefront resolves its store from the route slug, never from request
           input), so BOTH UNSCOPED HALVES STAY PUT (products 3, product_variants 4). This figure
           agrees with `BuilderRawQueryVisibilityTest`'s premise (the two instruments count the
           same `DB::` enumeration). RE-MEASURED on the merged tree (550), not summed.
           550 -> 563 [2026-12-07, lane p-h-saas integration]: THIRTEEN `DB::table()` reads from the
           SaaS/operator surfaces (`SubscriptionInvoices` on `plan_invoices`/`plan_orders`,
           subscription/operator-queue reads). None is builder-raw (Builder's blind-spot buckets
           hold), and the per-table unscoped halves are itemised below. RE-MEASURED on the merged
           tree (563), not summed.
           563 -> 562 [2026-12-07, integrator consolidated Feature run; CORRECTION, not a code
           change]: the full Feature suite had never run against this branch when 563 was written
           (one test-process-per-worktree during the 37-failure fix), so the figure was set by
           static re-measurement and was one high. Both instruments now MEASURE 562 on the
           unchanged `app/` tree -- this live census and `BuilderRawQueryVisibilityTest`'s premise,
           which strip comments by different methods and agree. The single phantom was a SCOPED
           `settings` read (the per-table `settings` note below carries the attribution); the
           UNSCOPED half is unchanged, so no store-less access was ever added or removed.
           562 -> 563 [2026-12-12, `P04-P6-05`, the SIXTH refund rail]: ONE `DB::table()` statement
           in `App\Services\Payments\Refunds\MidtransRefundDriver::storeOfCapture()`. The sixth
           instance of the one shape the five rails above hold, for the identical reason -- the
           store is the ANSWER (resolved from the capture's own `order_gateway_references` row, to
           find whose Midtrans server key the refund is drawn from), not the question, so it adds a
           raw statement and ZERO cross-tenant reach. The per-table map does not move:
           `GatewayReference::TABLE` is a constant, not a quoted literal, so `LITERAL_TABLE_PATTERN`
           does not capture it. DRIVEN:
           `MidtransGatewayRefundTest::test_the_credential_comes_from_the_captures_own_store`.
           563 -> 569 [2026-12-12, `PRICE-002` / `GAP-186`, CONSOLIDATION]: SIX new `DB::table()`
           entry points for the first-party price list -- `App\Support\Commerce\PriceListReader`
           (2: `price_lists`, `customer_segment_members`) and
           `App\Support\Commerce\PriceListDirectory` (4: the merchant CRUD over `price_lists`).
           Every statement names `store_id` as a predicate, so both tables enter the per-table map
           below with an unscoped half of 0. RE-MEASURED on the consolidated L12 tree, not summed:
           562 base + 1 midtrans + 6 price-list = 569.
           569 -> 570 [2026-12-13, `P04-P6-05`, the SEVENTH refund rail]: ONE `DB::table()` statement
           in `App\Services\Payments\Refunds\IyzipayRefundDriver::storeOfCapture()`. The seventh
           instance of the one shape the six rails above hold, for the identical reason -- the store
           is the ANSWER (resolved from the capture's own `order_gateway_references` row, to find
           whose iyzico api key, secret key and MODE the refund is drawn from; on this rail the mode
           matters as much as the keys, a refund sent to the host that did not take the money being
           accepted by an account holding no such payment), not the question, so it adds a raw
           statement and ZERO cross-tenant reach. The per-table map does not move:
           `GatewayReference::TABLE` is a constant, not a quoted literal, so `LITERAL_TABLE_PATTERN`
           does not capture it. DRIVEN:
           `IyzipayGatewayRefundTest::test_the_credentials_come_from_the_captures_own_store` and
           `::test_an_unrecorded_capture_is_unavailable_and_asks_nobody`.
           569 -> 572 [2026-12-13, `SUPPORT-004`'s fourth clause / `GAP-197`, lane j-support]: THREE new
           `DB::table()` entry points, all three in `App\Support\SupportAccess\SupportAccessConsole`
           -- the scoped support READ console, which serves a `catalogue`, `orders` or `customers`
           grant without impersonation. Every one names `store_id` as a predicate, and the store it
           names is taken from the GRANT ROW the operator was just authorised against, never from
           request input: the handler resolves the grant, the grant carries the store, and the slice
           name is matched against `SupportAccessConsole::DOORS` rather than interpolated. So all
           three per-table rows below move by ONE in the total column and ZERO in the unscoped one
           (`orders` 25 -> 26, `products` 26 -> 27, `customers` 10 -> 11), which is the assertion
           that matters. Raw rather than Eloquent for the reason this census exists to make
           visible: `Product` and `Order` are absent from `config/tenancy.php` `scoped_models` and
           `Customer`'s scope answers for whichever tenant is RESOLVED, which for a platform
           operator reading a merchant's store is not the store being read -- so a model read would
           add no predicate or the wrong one, and the hand-written predicate is the control.
           DRIVEN: `SupportAccessScopedConsoleTest` (26 cases) and
           `tests/Support/bin/mutate-support004-scoped-console.py`, two of whose ten entries delete
           exactly these `store_id` predicates -- one per query, because one case proves one of
           them. The three statements also carry `orderByDesc('id')`, which is why
           `ProductNameIndexCoverageTest::QUERY_READS` gained that spelling in the same lane.
           570 AND 572 -> 573 [2026-12-13, INTEGRATION, lane L]: both deltas above are real and were
           each measured from 569 on their own branch; this tree holds both. RE-MEASURED on the
           merged tree by this case, not summed. The three per-table rows below carry lane
           j-support's +1 each and the iyzico read moves none of them, `GatewayReference::TABLE`
           being a constant rather than a quoted literal. */
        /* 573 -> 574 in app/ on 2026-12-13 [`MKT-005`/`ORD-008`, lane m-parity]: ONE literal-table statement, `App\Support\Api\AdminApiStore::forPrincipal()`'s `DB::table('stores')` -- the OWNERSHIP query the three new `api/admin` doors resolve their store through, which is what makes a caller-sent `store_id` able only to SELECT among the principal's own stores. MEASURED, NOT INCREMENTED, and the measurement mattered: lane m-parity's files hold SIX raw sites, but `App\Support\Orders\{PickList,PackingSlip}`'s four predate it -- the lane added the API door that REUSES the web pick-list, not the builder -- so `git diff df063b1d0..HEAD -- app/` (that commit set 573) names exactly two additions, both in `AdminApiStore`, and only this one is a literal table. The other is the `whereRaw('1 = 0')` counted in the builder-raw figure. */
        /* 574 -> 575 in app/ on 2026-12-14 [`P04-P2-03` / `P4-F120`, lane h-analytics]: ONE
           literal-table statement, `App\Support\Reports\AppliedCouponDiscountPerOrder::load()`'s
           `DB::table('order_coupon_details')`. The owner ruled that *"actual server-calculated
           monetary discounts are authoritative across orders, reports and customer-facing
           surfaces"*, so the merchant reports screen's `Coupon value applied` tile and its
           per-period series stopped summing `orders.coupon_price` and now read the redemption the
           server recorded -- the same basis `/analytics` sums through `Metric::sumByCurrency()`.
           IT CARRIES NO `store_id` PREDICATE AND CANNOT: this table has no such column (measured;
           see the per-table note below and `CouponRedemption`'s own docblock), so the tenant
           predicate is the `order_id` set, taken from orders the caller has already narrowed by
           `where('store_id', OperatorStoreSelection::reportStoreId())`. RAW AND NOT ELOQUENT FOR A
           REASON: the fixture writers and `CouponRedemption` both reach this table with a plain
           builder, and an Eloquent read here would serve a pre-write row under `CACHE_STORE=array`
           (CLAUDE.md's model-caching note) -- a test asserting the tile would then pass or fail for
           the wrong reason. MEASURED on this tree, not incremented. */
            /* 575 -> 576 in app/ on 2026-12-15 [`INV-001` / `INV-002`, `P04-P4-02` gap (b)]: ONE
               `DB::table('product_variants')` statement in
               `App\Http\Controllers\Api\WarehouseApiController::variantBreakdowns()`, the
               per-variant breakdown the admin API's stock door carries. It names BOTH
               `store_id` and `product_id`, so `product_variants` moves 12 -> 13 in the per-table
               map below and ITS UNSCOPED HALF STAYS AT 4 -- the half this ratchet exists to make
               somebody read. Raw rather than through `ProductVariant` deliberately, and for the
               same reason `WarehouseInventory`'s own two statements are: the model is in no
               `scoped_models` list, so Eloquent would supply no predicate either, and the raw form
               puts the hand-written one in front of this census. `packages/` does not move: the
               two routes are first-party and the vendored tree was not touched. */
        /* 577 -> 588 in app/ [2026-12-15, `PRICE-002`'s MARKETS axis]: ELEVEN statements, and every
           one is accounted for below rather than summed from an intent -- `MarketDirectory` TEN
           (nine on `store_markets`, one on `price_lists`) and `StoreMarketController::index()` one.
           `packages/` does not move: nothing vendored was touched. ALL ELEVEN NAME `store_id`, so no
           unscoped half moves anywhere in the table below.
           **AND THE FIRST READING OF THIS FIGURE WAS 589, WHICH IS WORTH THE LINE IT TAKES:** the
           twelfth was a block-comment continuation line in `PriceListDirectory` that spelled the builder
           entry point while explaining this very census. `codeLines()` skips a line only when its
           FIRST non-space character is `*`, `//`, `/*` or `#`, and this codebase's house style
           indents a block comment's later lines with plain text -- so prose about the thing measured
           was counted as the thing. The count returned to 588 when the literal left that sentence,
           measured both ways. CLAUDE.md §3 records the class; this is it arriving inside a comment
           about the instrument. */
        /* 576 -> 577 in app/ [2026-12-15, `INV-003`]: `Api\StocktakeApiController::variantLines()`,
           dispositioned in full against `product_variants` below. MEASURED, not summed. */
        /* 588 -> 589 on 2026-12-15 [`PRICE-002` review fix]: `MarketDirectory::belongsTo()`, the
           ASSIGNMENT predicate an independent review's F1 required -- a merchant whose market had
           since been withdrawn could not save their own price row, because the door asked
           `knows()`, which additionally requires `is_active`. The new statement names `store_id`
           like its nine siblings, so the unscoped figures do not move; itemised in the
           `store_markets` row below. MEASURED, not summed. */
        /* 589 -> 590 in app/ [2026-12-16, `P1-SEC-76`]: ONE `DB::table($table)` statement, in
           `ModuleAdministrativeRouteGuard::tenantOwnsRow()`, the new `tenant-row:<table>:<param>`
           rule's own read. It selects `created_by` on a table named by the RULE (never by request
           input) in order to compare it with the caller's tenant through `sameTenant()` -- the
           comparison IS the control, so a tenant predicate in the statement would presuppose the
           answer, which is the reason the guard's nine sibling reads take the same 'comparison'
           classification rather than an exemption. The table is a VARIABLE, so this site is
           invisible to the per-table map below and moves no per-table figure. Raw rather than
           Eloquent for the reason every read in that guard is: the two tables it names
           (`helpdesk_statuses`, `helpdesk_categories`) have no model in `scoped_models`, so
           Eloquent would add no predicate either, and a model read inside a middleware would be
           served from the model cache. MEASURED, not summed. */
        /*          590 -> 591 in app/ on 2026-12-17 [`GAP-322`]: ONE `DB::table($table)` statement,
           in `App\Http\Middleware\Concerns\ComparesRowOwnership::readRowColumn()`, the sibling of
           `readRowStore()` directly below it. It reads ONE NAMED COLUMN of one row by primary key
           for `AuctionOrderStatusTransitionGuard`, which needs
           `auction_product_orders.delivered_status` -- the state a transition would be LEAVING --
           and not `store_id`. It carries NO tenant predicate ON PURPOSE and the reason is the
           guard's registration order: `ModuleOrderMutationGuard` answers *whose row is this* for
           the same uri and is registered BEFORE it, so by the time this read happens the caller is
           already entitled to the row. That ordering is asserted, and the case that claims to
           assert it had to be rewritten to actually do so -- see
           `AuctionOrderStatusTransitionTest::test_another_tenants_auction_order_is_still_refused_by_the_order_guard`.
           The read is in the TRAIT rather than in the guard so that the raw surface stays in the
           one place this census and `OwnedPathRawQueryInventoryTest` both watch; a per-guard copy
           is the hazard CLAUDE.md §3 records for figures, one layer down. MEASURED, not summed.

           591 -> 592 on 2026-12-17 [GAP-1143]: ONE `DB::table('transaction_orders')` statement in
           `App\Http\Middleware\ModuleStorefrontInputGuard::ownPendingPayoutRequest()`, the guard that
           stops a shopper deleting another shopper's payout request. It names `store_id` on its own
           line. The same slice briefly added a second site -- a `DB::table('stores')` lookup of a
           value the principal already carries -- which is REMOVED rather than counted, for the reason
           `priceQuote()`'s comment in that same guard had already measured. MEASURED, not summed. */
        /* 592 -> 598 in app/ [2026-12-19, `P05-19` integration reconciliation, MEASURED on the
           merged tree not summed]: SIX new raw entry points from admin-API doors several lanes
           merged while `tests/Feature/Tenancy` was in no lane's per-slice set -- the drift CLAUDE.md
           records for this file, landing on the next full-suite run. Attributed by `git diff` of the
           census baseline `9cba868b9..HEAD` over `app/`, and every one verified store-safe by the
           `P05-19` pass: TWO `product_variants` reads in `Api\InventoryApiController` (both name
           `store_id`), ONE `price_lists` read in `Api\StoreMarketApiController` (names `store_id`),
           ONE `shipping_zones` read in `Api\ShippingZoneApiController` (names `store_id`), ONE
           `shipping_methods` read there (no `store_id` column; confined through the store's own
           zones, so its unscoped half is the one that moves below), and ONE `DB::table($table)`
           variable-table read there -- a countries/states NAME lookup over a reference table, not
           tenant data, so it adds to this entry-point total but to no per-table literal row (which
           is why the `[0]`-sum below moves +5 while this moves +6). */
        /* 598 -> 601 in app/ [2026-12-21, PHASE 07 APP BUILDER, Amendment 04, MEASURED by running
           this test]: THREE new raw entry points, all literal `DB::table('app_studio_*')` statements
           added across waves AB-03..AB-05 while `tests/Feature/Tenancy` was in no slice's per-slice
           set -- the drift CLAUDE.md records for this file, landing on the AB-10 full-suite run.
           All three are also literal per-table sites, so the `[0]`-sum below moves +3 in step with
           this (there is no variable-table App Builder read). The four `DB::transaction()` wrappers
           in the same services are transaction controls, not query entry points, and are not
           counted -- this delta of exactly +3 against three `DB::table` sites confirms that. Each is
           verified parent-confined or store-named in the per-table list above:
           `app_studio_assets` (names store_id, D-019 uniqueness), `app_studio_export_events`
           (parent export) and `app_studio_revision_assets` (parent revision). */
        /* 601 -> 602 in app/ [2026-12-21, PHASE 07 AB-04 v6, MEASURED by running this test]: ONE new
           raw entry point, a literal `DB::table('app_studio_export_events')` read added by
           `AppStudioBuildService::exportEventsForStore()` for the AB-04 job-progress door. It is a
           literal per-table site, so the `[0]`-sum below moves +1 in step with this. It is confined to
           ONE export the caller already authorised through `AppStudioProjectService::findForStore()`
           (the explicit 403), reached only by `export_id`; it is the second statement against that
           already-listed table, which is why the per-table row above moves [1,1] -> [2,2] rather than a
           new table appearing. */
        /* 602 -> 604 in app/ [2026-12-22, R07-2, MEASURED by running this test]: two literal
           `DB::table('app_studio_revision_assets')` statements in `AppStudioProjectService`, both on a
           revision of the project `findForStore()` already authorised: `freezeRevisionForStore()`
           inserts the rows of the revision it has just created, and `boundSourceIds()` reads the
           latest revision's own. */
        /* 604 -> 619 in app/ [2026-12-22, R08, MEASURED by running this test]: the reads that let the
           second of two requests at once see what the first one wrote. Each is keyed on a row the
           handler resolved for its own principal before; the per-table rows below name them. */
        $this->assertSame(['app' => 620, 'packages' => 45], $perDir, // 619 -> 620 [2026-12-22, P1-SEC-103]: `InstallerDoorGuard` asks whether there is any account at all
           
            'The raw query-builder entry-point count moved. Every one of these is invisible to '
            . 'every Eloquent global scope, so a NEW site needs an explicit `store_id` predicate '
            . 'written at the call site -- there is no other remedy. A REMOVED one probably means '
            . 'a raw query became Eloquent, which is an improvement worth recording here.');

        // 168 -> 175: seven new raw sites (see the per-directory note above)
        // 175 -> 180: the five ModuleStorefrontInputGuard sites above; 180 -> 181 with sameShopperInStore (the follow-up)
        // 181 -> 184: the three D13 category-delete product counts (see the note on the per-directory assertion above)
        // 184 -> 185 with the API path's missing child-category guard, which DOES carry a store_id predicate
        // 185 -> 186 with the D3 duplicate-refund check (see the note on the per-directory assertion above)
        // 186 -> 187 with P1-SEC-11 criterion 4's review follow-up: DocumentDirection::ownRow() reads one
        // `settings` row of the ORDER'S store directly, WITH a store_id predicate. Raw and not Eloquent
        // for a measured reason -- `Utility::GetValueByName($name, $storeId)` falls through on a miss to
        // `Utility::Setting()`, which IGNORES its store id argument whenever Auth::check() is true and
        // reads the VIEWER's store, so an order document took the reader's logo and direction for any
        // store with no row of its own. The per-table row for `settings` moves 16 -> 17 and its
        // no-store_id column does NOT.
        // 187 -> 188 with P1-ORD-02 criterion 2's pending-balance lookup (see the note above the
        // per-directory assertion). The per-table row for `order_partial_payments` is NEW at [1, 0]
        // -- the statement carries a store_id predicate -- so the unscoped sum below does not move.
        // 188 -> 190 with the two CodCollectionService sites above. The per-table row for
        // `cod_collection_events` is NEW at [2, 0] -- both statements name store_id -- so the
        // unscoped sum below does not move.
        // 190 -> 191 with the Stage 1 token inventory report (see the note above the per-directory
        // assertion). NOTE THE METHOD NAME IS A HISTORICAL LABEL, not a live claim: it says "one
        // hundred and sixty eight" and the trail above shows 168 -> 191 across eight deltas, none
        // of them a rename. Observed rather than renamed, so this delta's diff stays about the one
        // site it adds.
        // 191 -> 192 with F215's `landing_page_settings` existence check (see the note above).
        // 192 -> 193 with F207's product_type read (see the note above).
        // 193 -> 199 [2026-10-30] with SIX sites from the three D-29 slices, each named so the
        // delta is auditable rather than a number that moved:
        //   F207 / D-29.2  -- ModuleResourceOwnershipGuard:523, the `products` existence check
        //       that must run BEFORE any cart cleaning. Raw and not Eloquent because `Product` is
        //       `Cachable`: a cached read can report a just-deleted product as still present,
        //       which would skip the cleaning silently. Carries `store_id`.
        //   F216 / D-29.3  -- GatewayReference:98, :165, :186, :206 (insert, bind, orderFor,
        //       unreconciled). Raw and not Eloquent DELIBERATELY: the insert relies on the
        //       database's own UNIQUE (store_id, gateway, reference) to decide a race, so it must
        //       reach the engine without a model's fill, events or cache layer in between. All
        //       four carry `store_id`; they do not appear in the per-table inventory below because
        //       they name the table through `self::TABLE` rather than a literal.
        //   F217 / D-29.6  -- DownloadExposureReport:52, the read-only exposure census. Its table
        //       is a VARIABLE (`DB::table($table)`), so it likewise cannot appear per-table.
        // 199 -> 205 [2026-10-31] with SIX sites from E13's stock-evidence record,
        //   `app/Services/StockMovement.php`: :93 insert, :146 the per-line read, :182 its
        //   observed-anything fallback, :236 attributeToOrder, :266 unattributed, :283 forOrder.
        //   **Every one carries `store_id`**, so the unscoped sum does not move. Raw and not
        //   Eloquent for the same reason GatewayReference is: it is written on the checkout path
        //   where most models are `Cachable`, and a movement record read out of a cache is no
        //   record at all. Like GatewayReference's four they name the table through `self::TABLE`
        //   rather than a literal, so they do not appear in the per-table inventory below.
        // The unscoped sum does not move for any of them, which is the property that matters.
        // 205 -> 207 [2026-10-31, F237] with TWO more from the same file:
        //   `StockMovement::attributionStateFor()` — the for-this-order probe and the any-row probe.
        //   **Both carry `store_id`**, so the unscoped sum again does not move, and both name the
        //   table through `self::TABLE`, so they too stay out of the per-table inventory below.
        //   They exist because a row count cannot carry the answer: `attributeToOrder()` returning
        //   zero means EITHER already-attributed (success) OR rows that exist and did not move (a
        //   failure), and the caller must not read the second as the first.
        // 214 -> 215 [2026-10-31, F229 Cashfree+Mollie]: consumeForPlanBinding(), see above.
        // 213 -> 214 [2026-10-31, F229 round 3]: recordRecoverableRefusal(), see the note above.
        // 207 -> 213 [2026-10-31, F229 req 1]: the six PlanPurchaseIntent entry points above.
        // The UNSCOPED sum DOES move here, for the first time in this file's history, and that
        // is deliberate rather than drift: the table carries no store_id column at all, so
        // there is nothing to scope by. Each one is declared with its reason and the isolation
        // is per-purchaser. See the note on the per-directory assertion above.
        // 215 -> 224 [2026-11-01]: the same four sites as the per-directory assertion above
        // (174 + 45). Stated here as well because this sum is what a reader quotes.
        // 224 -> 221 [2026-11-10, P0]: the two UserDeletionSafety entry points (176 + 45). The
        // UNSCOPED sum moves again, and for the second time it is deliberate: a `store_id`
        // predicate on a guard that counts a user's dependants before a hard delete would hide
        // dependants rather than hide rows, and the thing it would hide is a store or a wallet
        // the delete then destroys. Declared with that reason in
        // ServiceLayerRawQueryInventoryTest::STORE_LESS_BY_DESIGN; see the per-directory note.
        // 221 -> 222 [2026-11-11, P1-SEC-61]: the logSlugCollision twin lookup (177 + 45). It
        // carries a `store_id` predicate, so the UNSCOPED sum below does not move.
        // 221, DOWN FROM 222: one raw theme_customizes WRITE removed by P3-M3-C. See the
        // per-directory note above.
        // 221 -> 223 [P3-M3-E]: ThemeSchemaGuard's two information_schema reads. Classified in full
        // in the per-directory note above -- schema introspection on tables that HAVE no store_id,
        // parameterised on a literal table name, reachable only from the console, and able to
        // produce exactly one outcome: a RuntimeException that stops the migration.
        /* 223 -> 225: the same two P4 sites counted in the per-directory assertion above. */
        /* 225 -> 227 [P4-F124]: OrderEntitlementReversal's two `store_order_financials`
           statements, both naming `store_id`. Classified in full in the per-directory note. */
        /* 227 -> 228 [P4-F128]: ONE statement, in
           StoreFinanceController::updateFinancialPaymentStatus. It reads the ORDER's own
           payment_status into the new audit row, so the divergence that adjustment creates is
           visible from the audit trail at the moment it is created. It names `store_id`, so the
           unscoped total does not move -- and that is not a coincidence: the first draft read the
           order by id alone, THIS INVENTORY FLAGGED IT, and the scope was added in response. The
           reasoning is in the handler, beside the query. */
        /* 228 -> 229 [P4-F128, after review]: the entitlement-state re-read in the same handler,
           replacing a recorded value that was the REQUEST rather than the RESULT. Scoped. */
        /* 229 -> 233 [P5-2]: the four `App\Support\Metrics\Metric` table accessors, every one
           of them scoped. See the note on the per-directory assertion above. */
        /* 233 -> 235 [P5-10]: the two `store_order_financials` coverage counts in
           StoreFinanceController::index(), both naming `store_id`, so the UNSCOPED totals do not
           move. They exist to qualify the per-order `Profit` column with how many of its rows
           report a margin the data cannot support. Classified in full on the per-table row. */
        /* 235 -> 236 [P5-16]: `LedgerCoverage::forStore()`, which names `store_id`; the unscoped totals
           do not move. See the note on the per-directory figure above. */
        /* 236 -> 237 [P1-SEC-67b]: the `users.type` probe in StoreScope (see the per-directory note); it names no `store_id`, so it is also +1 unscoped. */
        /* 237 -> 238 [P5-5]: `CouponRedemptionCoverage::forStore()`, which names `store_id`; the unscoped
           totals do not move. See the note on the per-directory figure above. */
        /* 238 -> 239 [GAP-222]: the one new `store_wallets` SELECT in `WalletEntitlementFigure::siblings()`. */
        /* 239 -> 240 [MKT-007]: `RecoveryCandidates::payments()`. This line of the trail was never written
           when that site landed -- the per-directory note above (194 -> 195) records it, and the figure
           here had already moved to 240. Added so the trail reaches the number it sits above. */
        /* 240 -> 239 [P05-19]: the operator dashboard's whole-table read of the visit log, REMOVED. See
           the per-directory note above (195 -> 194). */
        /* 239 -> 243 [P1-SEC-69 b and c]: the four sites recorded in the per-directory note above. */
        /* 243 -> 242 [P1-SEC-69 c after review]: the one site removed in the note above. */
        /* 242 -> 243 [2026-11-22, P1-SEC-86]: CampaignsCostOwnershipGuard, per the note above. */
        /* 243 -> 245 [2026-11-23, GAP-156]: the two `CustomerMoneyFigures` sites, per the note
           above the per-directory assertion. Both carry a `store_id` predicate. */
        /* 245 -> 246 [ANA-TOP]: the one `primaryCurrency()` site above. */
        /* 246 -> 245 [ANA-TOP part 3]: that site removed -- it read through `OrderCurrencyStamp`.
           245 -> 246 [part 3 after review]: and back, as a raw scoped read inside
           `OrderCurrencyStamp` itself, for the reason the per-directory note gives.
           246 -> 247 [ANA-TOP part 4]: the one `DimensionPeriodRevenue` products read.
           247 -> 249 [2026-11-25, #204]: the two `PlanPurchaseIntent` reconciliation reads noted
           on the per-directory assertion above (204 + 45). The UNSCOPED sum moves with them, on
           purpose and for the stated reason: the table has no `store_id` to scope by.
           249 -> 262 [the same change]: the thirteen `ModulePaymentLedger` sites (217 + 45).
           262 -> 266 [the review of the same change]: the four above (221 + 45).
           266 -> 268 [the same review's finding 9]: `needingAPerson()` and `acknowledge()`
           (223 + 45).
           268 -> 270 [the two reviews of that change]: the four acknowledgement methods above,
           net +2 (225 + 45).
           272 -> 273 [GAP-140]: the refund door's in-transaction `product_json` re-read
           (228 + 45).
           273 -> 274 [GAP-140 / P4-F086]: `RefundPolicy::allows()`, the one server-side read of the
           store's refund-policy toggles (229 + 45). Scoped, so the UNSCOPED sums do not move.
           274 -> 275 [GAP-278 / P01-B2]: `OrderCurrencyStamp::configuredSymbolFor()`, the scoped
           symbol reader (229 + 45). Its `store_id` predicate was read at the method rather than
           assumed, and the `settings` row below holds its unscoped half at 5.
           275 -> 277 [2026-11-26, ORD-008 / GAP-185]: `PackingSlip`'s two reads (232 + 45); the
           note above the per-directory assertion carries the reasoning and the predicates. */
        /* 277 -> 292 [2026-11-26, OPS-001]: the same fifteen counted above (247 + 45). */
        /* 298 -> 323 [2026-11-27, P04-P4-02 / INV-001 / INV-007]: all NINETEEN of
           `app/Services/WarehouseInventory.php`'s statements. EVERY ONE NAMES `store_id` at the
           call site -- `ServiceLayerRawQueryInventoryTest` carries the split (scoped 37 -> 56,
           store-less UNCHANGED at 51), which is the assertion that matters. Only TWO of the
           nineteen reach the per-table map below (`products` and `product_variants`, the two
           halves of `totalFor()`); the other seventeen name `warehouses` and
           `product_warehouse_stock` through class constants and join the unattributable
           remainder, exactly as `ReturnInspection`'s three and `ModuleTrust`'s two already do
           -- see the note at the per-table sum. */
        /* 292 -> 298 [2026-11-26, the integration reconciliation]: the same six counted above
           (253 + 45), from `ws/p4-ret`, `ws/p6-market` and `ws/p4-price`. Nothing in `packages/`
           moved, which is itself worth recording -- all six are first-party. */
/* 323 -> 326 [2026-11-29, `ORD-008`]: the same three counted above, all in
           `app/Services/OrderFulfilment.php`. Nothing in `packages/` moved. */
/* 326 -> 327 [2026-11-30, `P04-P4-02` hardening]: the one counted above, the
           `store_id`-predicated `lockForUpdate()` in `WarehouseInventory::updateWarehouse()`. */
/* 323 -> 324 [2026-11-29, `J20` / `GAP-257`]: the one `OrderFinancialService` statement
           counted above. First-party, and it names `store_id`. */
                /* 328 -> 330 [2026-11-30, `J30`]: the two `audit_logs` reads counted above. */
        /* 330 -> 331 [2026-12-01, `J39`-b]: the one `store_order_financials` read counted above,
           first-party and `store_id`-predicated from the order's own row. */
        /* 331 -> 325 [2026-12-01]: the SIX `SET FOREIGN_KEY_CHECKS` statements removed from
           `app/Models/Utility.php` by `e0133187d`, counted in the per-directory note above. This
           is the same delta read through the other total, which is why both move together; a
           disagreement between them would mean the enumeration itself had changed. */
        /* 325 -> 326 [2026-12-01, `wk/money`]: the one `order_gateway_references` read counted in
           the per-directory note above -- `GatewayReference::recorded()`, first-party and
           `store_id`-predicated from the server-written checkout session state. This is the same
           delta read through the other total, which is why both move together. */
        /* 326 -> 332 [2026-12-01, OPS-001 / `GAP-368`]: the SIX new `app` entry points read
           through the other total, which is the same delta and moves for the same reason -- all six
           the integration-failure record's. **COMPOSED ON THE MERGE, NOT TAKEN FROM ONE SIDE:** this
           lane asserted 332 against a base of 325 (reading the `GatewayReference` statement as its
           own seventh, because that statement was undeclared on the dev tip and this lane had just
           declared it), and the money lane asserted 326 against the same 325 for that one
           statement. The two deltas are the same statement counted once each, so the integrated
           figure is 332 either way -- and it is asserted here because it was MEASURED on the merged
           tree, which is the only thing CLAUDE.md permits when two figure-moving branches meet. The
           argument for each site is in the per-directory note above. */
        // 333 -> 338 on 2026-12-02 with `J37`'s five referral entry points; see the per-directory
        // note above. `packages` is unchanged at 45, so the whole delta is in `app`.
        /* 333 -> 352 [2026-12-02]: the same nineteen, counted across both trees. The per-directory
           assertion above carries the argument table by table; this is its sum and must move with
           it or one of the two is measuring nothing.
           371 -> 372 [2026-12-02, `PRD-005` / `GAP-184`]: the one new `bundle_products` statement,
           same single site as the per-directory delta above and for the reason recorded there.
           373 -> 374 [2026-12-03, `GAP-143` (a)]: the one new `orders` statement in
           `HistoricalTaxOverchargeReport::forStore()`, same single site as the per-directory
           delta above and for the reason recorded there.
           374 -> 376 [2026-12-03, P1-SEC-97/99]: the two `stores`-by-slug reads in
           `ModuleAdministrativeRouteGuard`, the same two sites as the per-directory delta above
           and for the reason recorded there. */
        // 376 -> 380 with the four `P04-CH-01` sites above; this figure only follows that map.
        /* 380 -> 393 across two merges on 2026-12-05: +1 for the f-mkt lane's
           `ReferralPrecisionSchema` site and +12 for lane C-INV's inventory sites. This figure
           only follows the per-directory map above, where both are attributed, and like that map
           it is MEASURED rather than added -- 381 and 388 were each one lane's correct reading of
           its own tree and neither is true of this one. */
        // 380 -> 381 [2026-12-05, `CUST-005`]: the one `order_refunds` site of clause 3b, same
        // single site as the per-directory delta above and for the reason recorded there.
        // 393 -> 394 [2026-12-05, the `m-reviews` merge]: the one `order_refunds` site; this
        // figure only follows the per-directory map above.
        // 394 -> 396 [2026-12-05, the `n-catalog` merge]: the two collections sites; this figure
        // only follows the per-directory map above.
        // 396 -> 406 [2026-12-05, `PRD-005`]: the ten `ProductComplements` sites; this figure is
        // the sum of the per-directory map above and moves with it by construction.
        // AND LANE P-MKT2'S: 396 -> 397 on its own base, for the one `order_coupon_details`
        // site. Not taken and not added to 406 by arithmetic. EXPECTED RED on this branch. The
        // per-directory map above MEASURES app 362 / packages 45 here, and this figure is the sum
        // of that map by this test's own construction, so 407 follows from that measurement rather
        // than being a second one. The integrator re-measures both in one pass.
        // 396 -> 397 [2026-12-05, lane P-MKT2 / `MKT-001` (d)]: the one `order_coupon_details` site;
        // this figure only follows the per-directory map above.
        // 406 -> 442 [2026-12-05, the eleven-lane integration]: 397 + 45, and it FOLLOWS the
        // per-directory map above rather than being a second measurement -- which is why it is
        // written here with no attribution of its own: the attribution belongs to the figure it
        // is derived from, and restating it would be the duplicated-figure hazard this file is
        // largely a record of.
        // 442 -> 443 [2026-12-05, OPS-001 lane G]: the per-reason count in
        // `SaasOperationsProbe::integrationFailureReasons()` -- 398 + 45.
        // 443 -> 449 [2026-12-05, `SUPPORT-001`, lane B, measured at the lane B/G integration]:
        // the six `SupportTicketAssignments` statements; this figure only follows the
        // per-directory map above and is its sum by this test's own construction.
        // 449 -> 457 [2026-12-06, `INV-002`]: the eight statements attributed in the
        // per-directory note above -- seven in `StockHolds` and one in `StockHoldController`.
        // 457 -> 458 [2026-12-06, INTEGRATION]: DERIVED, not measured separately -- it is the sum of
        // the per-directory map above, which moved by the one `PickList::forOrders()` statement.
        // 449 -> 462 [2026-12-06, `P05-09`, lane G, the campaign composer]: the thirteen
        // `App\Support\Marketing\Campaigns` / `App\Services\Marketing\CampaignSender`
        // statements -- 417 + 45. This figure only follows the per-directory map above and is
        // its sum by this test's own construction; the attribution is on that map.
        // 462 -> 467 [2026-12-06, `MKT-005`, lane G]: the five `ReferralProgramme` statements --
        // 422 + 45. Follows the per-directory map above and is its sum by construction.
        // 467 -> 473 [2026-12-06, `MKT-005`, lane G]: the six `LoyaltyProgramme` statements --
        // 428 + 45. Follows the per-directory map above and is its sum by construction.
        // 473 -> 482 [2026-12-06, INTEGRATION]: DERIVED -- the sum of the per-directory map above,
        // which moved 428 -> 437. Both of this file's derived sums move with it and neither is
        // measured separately; if one of them did NOT move by the same arithmetic, the two
        // measured figures would disagree and that is what these two lines are for.
        // 449 -> 450 [2026-12-06, `CHAN-004`]: this figure only follows the per-directory map above
        // and is its sum by this test's own construction; the one new statement is attributed there.
        // 482 -> 503 [2026-12-06, the lane-E integration]: DERIVED, not measured separately -- it
        // is the sum of the per-directory map above, which moved 437 -> 458. The attribution, the
        // unscoped-count investigation and the independent review all belong to that map and are
        // not restated here; restating them is the duplicated-figure hazard this file records.
        // 503 -> 504 [2026-12-06, lane B's second merge]: DERIVED -- the sum of the per-directory
        // map above, which moved 458 -> 459. The attribution is on that map.
        // 504 -> 507 [2026-12-06, lane G's merge]: DERIVED -- the sum of the per-directory map above,
        // which moved 459 -> 462. The attribution is on that map and is deliberately not restated
        // here.
        /* LANE M: 449 -> 451 -> 469 -> 471 against ITS base, in four steps it records above.
           Not this tree's figure, and not added to it: measured below on the merged tree. One of
           the stamper's two statements never reaches the per-table census, because it names its
           table through `self::DOCUMENTS[$pathSegment]`, a class-constant whitelist of three, so it
           joins the unattributable remainder for the same reason this file records for
           `StockMovement::attributionStateFor()`. What covers it instead is direct and in both
           directions: `OrderDocumentMailLinkTest` asserts a credential IS minted for an order the
           slug's store owns and is NOT minted for one it does not, nor for an id that exists only
           in the other orders table. */
        // 457 -> 458 [2026-12-06, `INV-002`, the binding ruling]: the one `storeForProduct()`
        // statement attributed in the per-directory note above. DERIVED -- it is the sum of that
        // map and carries no attribution of its own.
        // 473 -> 476 [2026-12-06, `MKT-003`, lane G]: four new `BogoRule` statements less the raw
        // `coupons` read that became `Coupon::findByExactCode()` -- 431 + 45. Follows the
        // per-directory map above and is its sum by construction.
        // 476 -> 477 [2026-12-06, `MKT-006`, lane G]: `LoyaltyProgramme::reverseForOrderId()`'s
        // `orders` read -- 432 + 45. Follows the per-directory map above and is its sum by
        // construction.
        // 458 -> 464 [2026-12-06, `INV-003`]: DERIVED again, from the six statements named in the
        // per-directory note above. 419 + 45 = 464.
        // 464 -> 468 [2026-12-06, `INV-002`, the admin API read door]: DERIVED again, from the four
        // statements named in the per-directory note above. 423 + 45 = 468.
        // 449 -> 450 [2026-12-06, `ANA-003`(b)]: `CustomReportRun`'s one `DB::table('orders')`
        // statement; this figure only follows the per-directory map above and is its sum by
        // this test's own construction.
        // 449 -> 472 [2026-12-06, `SUPPORT-001` and `IAM-001`, lane I]: the twenty-three
        // statements attributed file by file on the per-directory assertion above; this figure
        // only follows that map and is its sum by this test's own construction.
        // 472 -> 474 [2026-12-06, `SUPPORT-001`, lane I]: the hand-over writer's two statements,
        // attributed on the per-directory assertion above; this figure only follows that map and is
        // its sum by this test's own construction.
        // 474 -> 480 [2026-12-06, `J31`, lane I]: `KycReviewers`' six statements, attributed on
        // the per-directory assertion above; this figure only follows that map and is its sum by
        // this test's own construction.
        /* 449 -> 454 [2026-12-06, the money lane's five]: DERIVED from the per-directory map
           above, so it is its sum and must never be reconciled on its own.
           454 -> 455 [2026-12-06, the second refund rail]: the same, for
           `BraintreeRefundDriver::storeOfCapture()`.
           455 -> 452 [2026-12-06, the gateway-settings slice]: the same again, for the three
           `settings` writers that became `Setting::putForStore()`.
           452 -> 453 [2026-12-06, the THIRD refund rail]: the same, for
           `MollieRefundDriver::storeOfCapture()`.
           453 -> 454 [2026-12-06, `P04-P6-04`]: the same, for
           `RefundIntegrityService::refundsInFlightAtTheProvider()`.
           454 -> 455 [2026-12-06, the FOURTH refund rail]: the same, for
           `XenditRefundDriver::storeOfCapture()`. */
        /* 454 -> 452 [2026-12-06, `P04-P5-02` residual]: DERIVED from the per-directory map above,
           where the two departed settings writes are attributed. Never reconciled on its own.
           452 -> 453 [2026-12-06, the FOURTH refund rail]: the same again, and for the fourth time
           the same one-line read.
           453 -> 454 [2026-12-06, the FIFTH refund rail]: the same again, and for the FIFTH time
           the same one-line read -- `AuthorizeNetRefundDriver::storeOfCapture()`. Five identical
           sites is itself worth noticing: the shape is `CaptureHandoff`'s mirror image on the
           spending side, and if a sixth rail arrives it belongs in a shared reader rather than in a
           sixth copy. It is not shared yet because each driver's `paymentType()` is its only
           argument and a shared helper would add an indirection for one line. */
        // INTEGRATION 2026-12-06 (lane p-d-money): DERIVED from the per-directory map
        // above, RE-MEASURED to 586 (541 app + 45 packages). HEAD carried a stale 480
        // line above a 541 line (so it was red on 480); both are replaced by the single
        // measured sum. 586 = 541 + 45.
        // 477 -> 478 [2026-12-06, `GAP-964`, lane G]: `alreadyReversedForExchange()`'s
        // `loyalty_point_transactions` read -- 433 + 45. Follows the per-directory map above and is
        // its sum by construction; DERIVED from it, not confirmed against it, which is the mistake
        // the note forty lines above this one records being made twice.
        // INTEGRATION 2026-12-06 (lane p-g-marketing): RE-MEASURED 587 = 542 app + 45 packages.
        // INTEGRATION 2026-12-06 (lane p-b-inv003): RE-MEASURED 588 = 543 app + 45 packages.
        // 588 -> 590 [2026-12-06, `P03-MP-01` §8 bullet 8, lane I integration]: derived, 590 = 545 + 45.
        // The two StorefrontDirectoryListing settings reads moved the app total by the same 2.
        // 590 -> 595 [2026-12-06, lane p-f-storefront integration]: derived, 595 = 550 + 45. CUST-003's
        // five storefront product-grid reads moved the app total by the same 5. RE-MEASURED, not summed.
        // 595 -> 608 [2026-12-07, lane p-h-saas integration]: derived, 608 = 563 + 45. The thirteen
        // SaaS/operator reads moved the app total by the same 13. RE-MEASURED, not summed.
        // 608 -> 607 [2026-12-07, integrator consolidated Feature run; CORRECTION, not code]: derived,
        // 607 = 562 + 45. Follows the app over-count correction above (563 -> 562, a scoped `settings`
        // read); packages unchanged at 45.
        // 607 -> 608 [2026-12-12, `P04-P6-05`, the SIXTH refund rail]: derived, 608 = 563 + 45; the
        // one MidtransRefundDriver::storeOfCapture() read moved the app total by 1.
        // 608 -> 614 [2026-12-12, `PRICE-002` / `GAP-186`, CONSOLIDATION]: derived, 614 = 569 + 45;
        // the six price-list reader/directory reads moved the app total by 6. RE-MEASURED on the
        // consolidated L12 tree, not summed.
        // 614 -> 615 [2026-12-13, `P04-P6-05`, the SEVENTH refund rail]: derived, 615 = 570 + 45; the
        // one IyzipayRefundDriver::storeOfCapture() read moved the app total by 1.
        // 614 -> 617 [2026-12-13, `SUPPORT-004`'s fourth clause / `GAP-197`]: derived, 617 = 572 + 45;
        // the three `SupportAccessConsole` reads moved the app total by 3. See the per-directory note.
        // 615 AND 617 -> 618 [2026-12-13, INTEGRATION, lane L]: derived, 618 = 573 + 45. Both branch
        // figures were right about their own tree. See the per-directory note.
        /* 618 -> 619 on 2026-12-13: app 574 + packages 45, the `AdminApiStore` ownership
           read itemised above carried into the cross-check.
           619 -> 620 on 2026-12-14: app 575 + packages 45, the
           `AppliedCouponDiscountPerOrder` read itemised above carried into the cross-check. */
        /* 621 -> 622 on 2026-12-15 [`INV-003`]: app 577 + packages 45, the
           `Api\StocktakeApiController::variantLines()` statement itemised above carried into the
           cross-check. */
        /* 622 -> 633 on 2026-12-15 [`PRICE-002`'s MARKETS axis]: app 588 + packages 45, the eleven
           statements itemised above carried into the cross-check. */
        /* 633 -> 634 on 2026-12-15 [`PRICE-002` review fix]: `MarketDirectory::belongsTo()`. */
        /* 634 -> 635 on 2026-12-16 [`P1-SEC-76`]: `ModuleAdministrativeRouteGuard::tenantOwnsRow()`, the
           per-directory note above carried into the cross-check. AND THIS CROSS-CHECK EARNED ITSELF ON
           EXACTLY THAT CHANGE: the per-directory figure was raised and this derived sum was not, so the
           half-update was caught here rather than by a reader -- which is this repository's standing rule
           about a duplicated figure arriving as the duplicate that checks the original. */
        /* 635 -> 636 on 2026-12-17 [`GAP-322`]: `ComparesRowOwnership::readRowColumn()`, the
           per-directory note above carried into the cross-check. AND IT EARNED ITSELF A SECOND TIME,
           ON THE VERY NEXT CHANGE AFTER THE NOTE ABOVE RECORDED IT DOING SO: the per-directory
           figure was raised to 591 and this derived sum was left at 635, so the identical
           half-update was caught here again -- by the identical mechanism, one commit later, with
           the warning sitting three lines above the assertion that caught it. A reader who thinks
           the lesson is learned is the reader it catches. */
        /* 636 -> 637 on 2026-12-17 [`GAP-1143`]: the payout guard's `transaction_orders` read,
           the same single site as the per-directory note above. This total is `array_sum($perDir)`,
           so it is 592 + 45 and moves with that assertion by construction; it is asserted separately
           so a compensating pair of changes -- one site gained in `app/` and one lost in `packages/`
           -- cannot leave the total looking untouched. */
        $this->assertSame(665, array_sum($perDir)); // 664 -> 665 [2026-12-22, P1-SEC-103]: 620 + 45. PRIOR: 649 -> 664 [2026-12-22, R08]: 619 + 45. PRIOR: 647 -> 649 [2026-12-22, R07-2]: 604 + 45, the two App Builder binding statements above. PRIOR: 646 -> 647 [2026-12-21, PHASE 07 AB-04 v6]: 602 + 45, the +1 app_studio_export_events read above. PRIOR: 643 -> 646 [2026-12-21, PHASE 07 APP BUILDER]: 601 + 45, the +3 App Builder entry points above. PRIOR: 637 -> 643 [2026-12-19, P05-19]: 598 + 45, the +6 of the app reconciliation above
    }

    /**
     * THE EXPOSURE, PER TABLE. One row per table reached by a literal `DB::table('x')`, with the
     * number of statements that never mention `store_id`.
     *
     * This is the ratchet that matters: if a table's `no-store_id` count GOES UP, a raw
     * cross-tenant query was just added somewhere no scope can see it.
     */
    public function test_the_per_table_raw_query_exposure_is_exactly_this(): void
    {
        $actual = [];

        foreach ($this->literalTableSites() as $table => $info) {
            $actual[$table] = [count($info['all']), count($info['unscoped'])];
        }

        $this->assertSame([
            // table                         [ total sites, sites with no `store_id` anywhere ]
            // NEW WITH P1-INV-19, and unscoped BY DESIGN. AuctionBidIdentityGuard:143 reads
            // `max('bid_amount')` keyed on `product_id` alone, deliberately matching the vendored
            /* NEW ON 2026-12-02 WITH `J37`'s REFERRAL EARN AND REVERSAL PATH, and both tables are
               FULLY SCOPED. `App\Support\Referrals\ReferralRewards` reads the merchant's own
               `affiliate_settings` row (`store_id` + `is_enable`), asks "has this ORDER already
               earned" with `store_id` + `order_id`, writes the log row carrying `store_id`, and
               re-reads the same pair on the reversal. Raw rather than Eloquent deliberately: these
               are vendored module tables and a first-party model over them would be a second
               authority for the same rows. ZERO in the second column, which is the UNSCOPED count
               and not the scoped one -- the integrator declared these `[1, 1]` and `[3, 3]` first
               and the census refused both, which is the pair working: a reader who has the columns
               backwards declares a fully-scoped table as fully unscoped and would have been told
               so either way. */
            'affiliate_settings' => [1, 0],
            /* 3 -> 4 on 2026-12-02: the referral remediation's frequency count, which asks how
               many orders a referred buyer has already been rewarded for. Scoped. */
            /* 4 -> 8 [2026-12-06, `MKT-005`]: `ReferralProgramme`'s four reads -- a shopper's own
               totals, a merchant's reward count, the ledger scan behind the granted figure, and
               the recent-rewards list. All four state the store; the second figure holds. */
            'affiliate_transactions' => [8, 0],
            /* NEW [2026-12-21, PHASE 07 APP BUILDER, Amendment 04]: three App Builder child tables,
               each read or written rawly through a parent row the caller already proved it owns,
               never through an implicit tenant scope (none of the three carries a `store_id`
               column; see TenantModelClassificationTest's platform-global partition). Raw rather
               than Eloquent deliberately: the build/export path copies bytes and appends a state
               row, work that must not fire a model event or warm a cache mid-build.

               `app_studio_assets` [1, 0] -- SCOPED, and the one of the three that names `store_id`.
               `AppStudioAssetService::recordFirebaseAsset()` (app/Services/AppStudio/
               AppStudioAssetService.php) runs the D-019 global-uniqueness probe: it joins
               `app_studio_projects` and asks whether ANOTHER store already registered this Firebase
               app id (`app_studio_projects.store_id != ?`), then refuses 409 without naming the
               other store. It crosses tenants BY DESIGN for a platform-wide uniqueness guarantee
               and leaks nothing but a boolean; the `store_id` reference is why its unscoped half is
               0, not because it narrows to the caller. */
            'app_studio_assets' => [1, 0],
            /* `app_studio_export_events` [2, 2] -- 1 -> 2 [2026-12-21, PHASE 07 AB-04 v6, MEASURED by
               running this test]: UNSCOPED and confined by the PARENT export, BOTH statements.
               `AppStudioBuildService::recordEvent()` inserts one state-transition row keyed on
               `export_id` (the original site), and `AppStudioBuildService::exportEventsForStore()`
               now READS that log keyed on `export_id` for the AB-04 job-progress door -- but only
               AFTER `exportForStore()` has resolved+authorised the owning project through
               `AppStudioProjectService::findForStore()` (the explicit 403; a cross-tenant/cross-project
               export id is a 404 before the query runs). The table has no `store_id` column; an export
               belongs to a project that carries `store_id`, so the event's tenant is the export's
               parent's and a denormalised `store_id` here would be a copy that could drift. Neither
               statement is a cross-tenant read: the write is a short state code, the read is confined
               to one authorised export. */
            'app_studio_export_events' => [2, 2],
            /* `app_studio_revision_assets` [1, 1] -- UNSCOPED and confined by the PARENT revision.
               `AppStudioExportRunner::materialiseBundle()` (:144) reads the bound assets of ONE
               revision, keyed on `revision_id`, joining `app_studio_assets` for the stored path. No
               `store_id` column on either table; the revision belongs to a project the export job
               was created for, so the rows reached are that project's. `isSafeRelative()` is a
               second, path-traversal guard on `bundle_path` before any byte is written. */
            /* [1, 1] -> [3, 3] [2026-12-22, R07-2]: `AppStudioProjectService` now writes the bindings
               (`freezeRevisionForStore()`, under the revision it has just created) and reads them back
               (`boundSourceIds()`, for the latest revision of the project). Both take the revision
               through `findForStore()`'s authorised project, never an id from the request. */
            'app_studio_revision_assets' => [4, 4], // 3 -> 4 [2026-12-22, R07-4]: `FirebaseAppRegistry` asks which files were ever built, over ALL stores on purpose: no Firebase app may serve two of them (D-019). It answers yes or no.
            // display reads at AuctionProductController:1568 and :1635 -- the guard enforces
            // "higher than the current highest bid" and must ask the question the PAGE asks, or it
            // would refuse a bid the page invited. `product_id` is globally unique, since `Product`
            // carries no scope at all, so keying on it does identify one store's product.
            'auction_product_bids' => [1, 1],
            // J30 (2026-11-30): `audit_logs`'s two sites are both inside the `support:access-gap`
            // console command and both unscoped BY DESIGN -- a `store_id` predicate would drop the
            // null-attributed operator rows the report exists to count. The full reasoning is in
            // the tenant-discriminated list below, where the console-only property it rests on is
            // ASSERTED rather than written down.
            /* 2 -> 3 [2026-12-06, `MKT-005`]: `ReferralProgramme::reversalCountFor()`, which counts
               the reversal entries `ReferralRewards::trail()` writes. It states the store, so the
               second figure -- the sites with no discriminator -- is unchanged at 2. */
            'audit_logs' => [3, 2],
            /* NEW ON 2026-12-02 WITH `PRD-005`'s HISTORICAL-READ CONTAINMENT, and SCOPED -- the
               second column is the UNSCOPED count, so `[1, 0]` is one site carrying `store_id`.
               `App\View\Composers\BundleProductStorefrontScope::ownRowMembers()` is the only
               first-party reader of this vendored table, and the predicate is the point of it: the
               module's own `BundleProduct::where('product_id', $product->id)->first()` has none,
               and `BundleProduct` is in neither `config/tenancy.php`'s `scoped_models` nor
               `BelongsToStore`, so a historical row of store B whose `product_id` names store A's
               product was being chosen on A's public product page (measured). Raw rather than
               Eloquent for the reason given at the entry-point total above. */
            'bundle_products' => [1, 0],
            /* ---------------------------------------------------------------------------------
               OPS-001 (2026-11-26): FOUR NEW TABLES, every one of the framework's own, and every
               one unscoped BECAUSE IT HAS NO `store_id` COLUMN TO SCOPE BY.

               `jobs`, `failed_jobs` (`0001_01_01_000002_create_jobs_table.php` and
               `2019_08_19_000000_create_failed_jobs_table.php`), `cache` and `sessions` are
               Laravel's own tables. There is no predicate available here to omit, and there could
               not be: the queue is ONE shared queue, and a depth counted per store would not be a
               queue depth. `SaasOperationsProbe` is the only reader, through
               `SaasPlatformOperations` and `SuperAdminOperationsController`, gated by
               `PlatformOperatorOnly` on the route and by the same test again inside the handler.

               EVERY SITE IS A COUNT, A MIN, A MAX OR A DISTINCT LIST OF QUEUE NAMES. None returns
               a row of anybody's data, and the handler reads nothing from the request at all --
               `PlatformOperationsScreenTest::test_a_query_string_changes_nothing` asserts the
               absence rather than leaving it to be read off the code. Each of the thirteen
               store-less statements is declared with its own reason in
               `ServiceLayerRawQueryInventoryTest::STORE_LESS_BY_DESIGN`.

               THE TABLE NAMES ARE LITERALS ON PURPOSE AND THIS CENSUS IS HALF THE REASON. All four
               are also configuration keys (`DB_QUEUE_TABLE`, `queue.failed.table`,
               `DB_CACHE_TABLE`, `SESSION_TABLE`), and the obvious reader is
               `DB::table(config(...))` -- which this map cannot key on at all, so an unscoped site
               written that way would raise nothing here. The probe compares the configured name
               against the literal instead and WITHHOLDS the figure on a deployment that has
               renamed the table, which is also the honest answer.
               --------------------------------------------------------------------------------- */
            'cache' => [1, 1],
            'campaigns' => [1, 1],
            // NEW WITH THE D13 REVIEW FOLLOW-UP, and store-AWARE: the child-category guard added to
            // Api\DashboardController::DeleteCategory, which the web twin has had since P1-INV-08. Raw because the
            // question is "does any child exist", scoped to the category's OWN store -- asking the CALLER's store
            // whether the victim's category has children is the P1-INV-08 bug, and for an own-store category the two
            // values are the same. Counted as aware, not exposed, which is why its second number is 0.
            'categories' => [1, 0],
            // NEW with the owner's 2026-10-24 COD decision, and BOTH SITES SCOPED -- the [2, 0]
            // is the point. The Delivered-based settlement trigger was withdrawn and replaced by
            // "a separate verified cash collection event, recording the collector ..., collection
            // amount, time and supporting evidence"; App\Services\CodCollectionService is that
            // event, and its insert and read both name store_id at the call site.
            //
            // THE READ'S FIRST VERSION DID NOT, and this ratchet is what caught it -- but only
            // after the service was changed to spell the table as a quoted LITERAL. Written as
            // `DB::table(self::TABLE)` both statements were invisible here: the per-directory
            // count moved and this map gained no row, so an unscoped read would have raised
            // nothing. CodStateMachineTest::test_the_table_constant_and_the_literals_agree keeps
            // the literal and the constant from drifting apart now that they are duplicated.
            //
            // The table itself is a GATE F draft and exists nowhere yet, so both statements are
            // unreachable behind CodCollectionService::isAvailable(). They are inventoried anyway:
            // the day the table lands is the day nobody re-reads this file.
            'cod_collection_events' => [2, 0],
            // NEW WITH P1-SEC-86, and unscoped because THERE IS NOTHING TO SCOPE IT BY.
            // `CampaignsCostOwnershipGuard` counts the `cost_setting` rows a POST body names
            // against `created_by`, which is that table's whole discriminator: its migration
            // declares id, min, max, price, created_by and timestamps and no `store_id`
            // (packages/workdo/Campaigns/src/database/migrations/..._create_cost_setting_table.php).
            // So the second number is 1 and must be -- a `store_id` predicate is not available,
            // let alone omitted. What makes the read safe is the comparison that follows it: the
            // count must equal the number of ids asked for, or the request is refused, and the
            // tenant compared against is UserPolicy::merchantTenantRoot() rather than anything in
            // the request. Classified per-site as 'comparison' in OwnedPathRawQueryInventoryTest.
            'cost_setting' => [1, 1],
        // P1-SEC-04: ModuleAdministrativeRouteGuard::ownsCampaign (the row named by `id`; compared to the caller's tenant)
            'coupon_requests' => [3, 3],
            /* 3 -> 2 [2026-12-06, `MKT-003`, lane G]: the `MKT-005` entry below is WITHDRAWN.
               `LoyaltyProgramme::issueCode()`'s per-store uniqueness check is now
               `Coupon::findByExactCode($code, fn ($q) => $q->where('store_id', ...), false)` --
               the same chokepoint every other coupon lookup uses -- so the raw statement is gone.
               It was not a style preference: `CouponDiscountAuthorizationTest` refuses a raw
               `coupons` read by code, and the chokepoint is also where the portable exact-match
               lives (a `BINARY` comparison is MySQL-only, which is what made `apply_coupon`
               untestable before P01-SEC-14 C4).

               2 -> 3 [2026-12-06, `MKT-005`]: `LoyaltyProgramme::issueCode()`, the per-store
               uniqueness check for a redemption code. `Coupon` carries no global scope at all,
               so a check without a store predicate would ask a platform-wide question. */
            /* 3 -> 8, AND THE UNSCOPED HALF 0 -> 3 [2026-12-06, `P04-P2-02`]. THE FIVE: the
               redemption guard's `lockForUpdate()` on the coupon row, the recorder's own lock on
               the same row, and three in the operator report command -- its two coupon listings,
               which name `coupons.store_id` inside `->when($storeId !== null, ...)`, and its
               `couponCode()` label lookup, which does not. The three unscoped ones are the two
               locks and that label lookup. ALL THREE ARE KEYED ON A COUPON ID THAT WAS ALREADY
               CONFINED: the guard and the recorder each resolved the row one statement earlier
               through `Coupon::findByExactCode()` WITH `->where('store_id', $store->id)`, and the
               report's label lookup takes its id from a group the report itself produced. The
               per-directory note above carries the independent review that established this and the
               caveat about the `when()` predicate. `Coupon` carries NO global scope at all -- it is
               absent from `scoped_models` AND has no `BelongsToStore` -- so Eloquent would supply
               no predicate either; the explicit closure is the whole control. */
            /* 8 -> 7 [2026-12-06, `MKT-003`, lane G]: a statement REMOVED, which is the rarer
               direction. `LoyaltyProgramme::issueCode()`'s mint-time uniqueness probe was a raw
               `DB::table('coupons')->where('coupon_code', ...)` read and now goes through
               `Coupon::findByExactCode($code, fn ($q) => $q->where('store_id', ...), false)`. THE
               UNSCOPED HALF IS UNCHANGED AT 3 because the statement that left was a scoped one, and
               that is the assertion that matters. The arriving branch's own reason is the better
               one and it replaced the integrator's: this census's sibling in
               `CouponDiscountAuthorizationTest` had refused the raw read as a bypass of the
               code-lookup chokepoint, and the integrator had answered it with a DECLARED EXEMPTION
               arguing the probe must not be status-filtered -- true, but `findByExactCode()`'s third
               argument is exactly that, so routing it through the helper with `activeOnly: false`
               keeps the semantics AND the chokepoint. The exemption was removed again in the same
               merge. ONE DIFFERENCE WORTH RECORDING RATHER THAN HIDING: the helper reads through
               Eloquent and `Coupon` is `Cachable`, where the raw statement was not, so a
               never-before-seen random code can now be answered from a negative cache entry. It is
               the shape the other eight storefront lookups already have, an Eloquent write flushes
               the model's cache, and a collision is the rare path to begin with -- but it is a real
               change in kind and not only in count. */
            'coupons' => [7, 3],
            'currency' => [3, 3],
            // 9 -> 10, unscoped 3 -> 4 [2026-12-06, `P04-P2-02`]: the operator report command's
            // `shoppers()` e-mail lookup, `DB::table('customers')->where('id', $id)->value('email')`.
            // Unscoped, and the id is not request-derived: it is a `user_coupons.user_id` from a
            // group the command itself grouped. An artisan command with no HTTP route; see the
            // per-directory note above for why the whole report is unscoped by design.
            /* NEW [2026-12-12, `PRICE-002` / `GAP-186`, pricing lane]: the ONE
               `DB::table('customer_segment_members')` read in
               `App\Support\Commerce\PriceListReader::staticSegmentsForCustomer()`, which resolves the
               static segments the SHOPPER belongs to so a customer-group price can reach them. SCOPED
               (`where('store_id', $storeId)->where('customer_id', $customerId)`) -- the unscoped half
               is 0. The shopper is `auth('customers')`, never request input. */
            'customer_segment_members' => [1, 0],
            'customers' => [14, 4],   // 11 -> 14 [2026-12-22, R08]: the balance rows the reward services and the refund door lock before they change a balance, all WITH a `store_id` predicate. PRIOR: 10 -> 11 [2026-12-13, SUPPORT-004 fourth clause]: `SupportAccessConsole`'s `customers` slice, WITH a `store_id` predicate taken from the grant row (and `whereNull('deleted_at')`, because `DB::table()` does not reach `Customer`'s SoftDeletingScope), so THE UNSCOPED HALF STAYS AT 4 -- the assertion that matters. See the per-directory note above. // 5 -> 6 with P1-SEC-04 ModuleStorefrontInputGuard::customerBelongsTo (it READS `store_id` as the value to compare); 6 -> 7 with the follow-up's sameShopperInStore, WITH a store_id predicate -- so the unscoped column does not move either time; 7 -> 8 with P4-F132's ownership predicate in OrderController::store(), which is `where('id', ...)->where('store_id', $ssOrderStoreId)` -- the unscoped half does not move for that one either
            // NEW WITH P1-INV-20, and the only WRITE in this population.
            // LotteryMailTemplatePrerequisite inserts the authenticated merchant's own
            // `Lottery Win` / `Lottery Fail` / `Lottery Remainder` rows before a draw, because
            // LotteryResultController:157 dereferences a null template and 500s AFTER the draw has
            // written its order and lottery_customers rows -- measured on an otherwise valid
            // own-store draw.
            //
            // IT COUNTS AS UNSCOPED AND THAT IS CORRECT, NOT AN EXCEPTION BEING CARVED OUT:
            // `email_templates` HAS NO `store_id` COLUMN. It is keyed on `created_by`, and the
            // insert sets that from `auth()->user()->id`, never from request input -- so the row
            // cannot land in another tenant even though no `store_id` predicate is possible here.
            // This inventory measures `store_id` predicates, so a table without the column reads
            // as unscoped by construction; the real control is asserted per-site in
            // tests/Feature/Tenancy/OwnedPathRawQueryInventoryTest, where the file is classified
            // 'platform' and the owner-id derivation is pinned.
            'email_templates' => [3, 3],  // 2 -> 3 with P1-SEC-04 ModuleAdministrativeRouteGuard::ownsEmailTemplate (same shape)
            // NEW WITH P1-INV-21, and unscoped BY DESIGN. EnforceLotteryTicketPrice reads
            // `ticket_price` for the ticket's own `lottery_id` by PRIMARY KEY, which is already
            // unique -- and the only `store_id` the listener could add to the predicate is the one
            // on the model being written, i.e. the untrusted side. The question it asks is "what
            // does THAT lottery charge", and the primary key answers it exactly.
            'failed_jobs' => [5, 5],   // OPS-001, see the note above 'cache'.
            'helpdesk_tickets' => [1, 1], // P1-SEC-04: ModuleAdministrativeRouteGuard::ownsTicket
            'jobs' => [3, 3],   // OPS-001, see the note above 'cache'.
            'lottery_settings' => [1, 1],
            /* MKT-005's append-only points ledger. One statement, in `LoyaltyLedger`, which
         * opens with `where('store_id', …)`. RE-DECLARED FOUR TIMES: four successive
         * merges each took one side of this file wholesale.
         *
         * 1 -> 6 [2026-12-06, `MKT-005`, lane G]: `LoyaltyProgramme`'s balance sum, the per-order
         * idempotency check, the earned and already-reversed sums behind a reversal, and
         * `summaryFor()`'s aggregate base closure. All six state the store AND the writer's own
         * `source`, so no figure mixes this programme's rows with the vendored observer's -- the
         * two describe different balances. The second figure holds at 0.
         *
         * THE INDENTATION OF THIS ROW IS WRONG AND IS LEFT WRONG ON PURPOSE: it is the visible
         * trace of the four re-declarations the lines above record, and a tidy-up here would be an
         * edit to a ratcheted map made for cosmetic reasons, which is how a census edit stops being
         * reviewed as one.
         *
         * 6 -> 7 [2026-12-06, `GAP-964`, lane G]: the exchange limb's idempotency check,
         * `LoyaltyProgramme::alreadyReversedForExchange()`. It states the store, the order, the
         * source and the kind, so the second figure still holds at 0. */
        'loyalty_point_transactions' => [7, 0],
        'migrations' => [1, 1],
            // `notify_users` USED TO BE LISTED HERE AT [2, 1] AND HAS LEFT THIS POPULATION
            // ALTOGETHER: it now has no literal raw statement at all. P01-SEC-14 Work Package C
            // deleted both -- the aware read and the unscoped insert -- when
            // Api/ApiController.php::notify_user was made to fail closed. See the site-by-site
            // note in the entry-point test above for why there was no correct value that insert
            // could have written. If a store-scoped replacement write lands after the S22 schema
            // decision, this row comes back and the ratchet will say so.
            // [1, 0], DOWN FROM [2, 1]. Commit 1bd56358 deleted
            // ChatwootOrderNotificationService, whose `DB::table('order_billing_details')
            // ->where('order_id', ...)->value('telephone')` was the single unscoped statement on
            // this table. The one that remains (`ReportController::showCountryOrderReport()`,
            // cited by method for the reason given on the other copy of this claim above) joins `orders` and
            // filters orders.store_id against getCurrentStore(), so the unscoped count is now
            // zero. The ratchet this assertion guards is a count going UP; this one went down.
            'order_billing_details' => [1, 0],
            // NEW WITH P1-ORD-07's review fix, and SCOPED: the FOR UPDATE freshness read in
            // AccountProfileController::order_refund_request (id + store_id + customer_id).
            // `order_refunds` 1 -> 2, and its no-store_id column 1 -> 2, WITH OWNER DECISION D3 / P1-ORD-11. The new
            // site is the duplicate-refund half of the storefront request's eligibility rule. It is store-less for a
            // stated reason rather than by omission: the rule exists because `Order::refund()` is a hasOne and a second
            // row makes that relation resolve by default ordering, so the check has to ask the question the relation
            // asks -- `order_id` alone. Narrowing it to the caller's store would let an anomalous foreign-store refund
            // row sit on the order, invisible to this check and visible to `$order->refund`.
            // NEW with P1-ORD-02 criterion 2, and it is AWARE: ResolvesPendingPartialPayment's lookup
            // carries `->where('store_id', $store)`. The customer predicate is applied in PHP on the
            // row it returns, for the engine reason recorded on the per-directory assertion above.
            // NEW with `MKT-001` (d) [2026-12-05, lane P-MKT2], and SCOPED: the per-coupon
            // redemption count joins `orders` and filters `orders.store_id` against the store id
            // its caller derived from `getCurrentStore()`. The unscoped half is ZERO and cannot be
            // anything else: this table has no `store_id` column, so a predicate on the table
            // itself would not compile and a join without one would read every tenant's coupons.
            /* 1 -> 5, unscoped 0 -> 3 [2026-12-06, `P04-P2-02`]. THE FOUR: the recorder's
               "has this order already been recorded" probe, and three in the operator report
               command -- its duplicate grouping, which joins `orders` and names `orders.store_id`
               inside `->when()`, plus the group's row listing and its label lookup, which do not.
               **THIS TABLE HAS NO `store_id` COLUMN** -- read in
               `2024_02_06_..._create_order_coupon_details_table.php`, not inferred -- so no
               predicate on it is available to write and its unscoped count can only ever equal its
               total minus whatever joins `orders` to borrow one. That is why the sibling assertion
               below does not list it: it is not a tenant-discriminated table. */
            /* 5 -> 6, unscoped 3 -> 4 [2026-12-14, `P04-P2-03` / `P4-F120`, lane h-analytics].
               `AppliedCouponDiscountPerOrder::load()`, the report screens' per-order read of the
               authoritative applied discount. UNSCOPED, like three of its five siblings and for
               the same measured reason stated above: there is no `store_id` column on this table
               to write a predicate against. Its `order_id` set comes from orders the chart
               handler has already narrowed to one store, which is the only tenant predicate this
               table admits short of joining `orders` -- and a join is not available here, because
               the caller needs the figure PER ORDER to bucket it per day for the chart. */
            'order_coupon_details' => [6, 4],
            'order_notes' => [1, 0], // NEW [2026-12-22, R08]: `RefundStock()` asks again, after its wait for the order row, whether the goods of this request went back already.
            'order_partial_payments' => [1, 0],
            'order_refund_settings' => [2, 0],    // GAP-140 / P4-F086: RefundPolicy::allows() -- one site, and it carries an explicit store_id predicate, so the unscoped half is zero
            /* 2 -> 4 ON 2026-12-02 AT INTEGRATION, AND THE UNSCOPED COLUMN DOES NOT MOVE (stays 2).
               Two reads arrived from two lanes that merged the same day and both carry an explicit
               `store_id`: the refund remediation's cumulative bound, which subtracts an order's
               already-settled refunds before the paid ceiling applies, and the returns lane's
               exchange guard, which refuses to refund a line an exchange has already paid for. Both
               are keyed on the order the session already bound, so neither widens what a caller can
               reach -- which is why only the first column moves. */
            /* 4 -> 5 AND THE UNSCOPED HALF 2 -> 3 ON 2026-12-05 [`CUST-005`], AND THE THIRD
               UNSCOPED SITE IS AN EXTRACTOR ARTEFACT RATHER THAN AN EXPOSURE. Clause 3b of
               `VerifiedPurchase` (`settledRefundOrderIds()`) carries
               `and (store_id is null or store_id = ?)` in a nested closure, which `statementAt()`
               cannot reach for this site: see the measurement and the 190-site repo-wide figure
               on the per-directory assertion above. The behavioural proof is
               `VerifiedPurchaseWithdrawalTest::test_a_refund_row_belonging_to_another_store_does_not_disqualify_the_order`,
               which files a store-B refund row naming store A's order and watches store A's
               verification survive -- the predicate is there and it works. A NULL `store_id` row
               counts on purpose: the column is `nullable()`, such rows predate the one writer in
               `app/` that fills it, and refusing them would leave a refunded purchase verified for
               ever, which is `OrderRefundObserver`'s documented degradation policy verbatim.
               AND THIS PAIR WILL GO BACK TO `[5, 2]` BY ITSELF if `VerifiedPurchase.php` ever
               gains enough CODE for its code-line count to exceed the statement's line number,
               because the walk would then run and see the predicate. That is a property of the
               extractor and not of the code, so when it happens the delta is a correction rather
               than a regression -- said here so the next reader does not go looking for a fix
               that was never made. */
            'order_refunds' => [8, 3],    // 5 -> 8 [2026-12-22, R08]: the refund doors read the request again under the order's lock, WITH a `store_id` predicate. PRIOR: P1-ORD-12: OrderDocumentAccessGuard resolves a refund id to its order id; the ORDER's store is what is compared to the caller
            // 1 -> 3 [2026-11-01]: OrderReplacement's lockForUpdate re-read (E13 / D-15 condition 8) and
            // TopSellersByRevenue's line-revenue query (F242). **THE UNSCOPED HALF STAYS AT 0, which is the
            // assertion that matters** -- both new sites name `store_id` at the call site.
            /*
             * 3 -> 4, AND THE UNSCOPED HALF 0 -> 1, WHICH IS THE ASSERTION THAT MATTERS AND IS
             * BEING CHANGED DELIBERATELY. P4-F131.
             *
             * `AppliesCartStockChanges::orderRowSurvived()` asks, from inside the D-13 stock
             * compensation catch, whether the order row THIS REQUEST JUST INSERTED survived. Its
             * argument is the handler's own `new Order()` and its predicate is
             * `where('id', $order->getKey())` -- the primary key the database minted microseconds
             * earlier, never a caller-supplied value.
             *
             * A `store_id` predicate would make it WORSE, not better. A primary key is globally
             * unique, so there is no other tenant's row to reach; what a tenant predicate would
             * add is a SECOND way for the probe to answer "gone" -- a null store_id, or one a
             * rollback has already reverted -- and the gate reads "gone" as "give the stock back".
             * That converts a mis-read tenant value into a stock restore behind a committed order,
             * which is precisely the oversell this guard exists to prevent.
             *
             * `OwnedPathRawQueryInventoryTest` carries the same reasoning as a declaration that is
             * asserted to still match the statement, so this number is not the only place it is
             * written down.
             */
            // 5 raw entry points, 1 of them unscoped. The fifth was added by P4-F128:
            // StoreFinanceController::updateFinancialPaymentStatus reads the order's own
            // payment_status into its audit row, to record the divergence that adjustment
            // creates. It is SCOPED by store_id -- the unscoped count stays at 1 -- because
            // this inventory flagged the first draft, which read by id alone.
            // 5 -> 6 [P5-2]: `Metric::orders()`, which applies `whereIn('orders.store_id', ...)`
            // in the same expression that names the table, so the unscoped half stays at 1.
            // 6 -> 7 [P5-16]: `LedgerCoverage::forStore()` -- `where('orders.store_id', $storeId)`, so the
            // unscoped half stays at 1. See the matching note on the per-directory total above.
            // 7 -> 8 [P5-5]: `CouponRedemptionCoverage::forStore()`, the same shape as LedgerCoverage for a
            // different pair of tables -- `where('orders.store_id', $storeId)` in the same expression that
            // names the table, so the unscoped half stays at 1. Its `leftJoin` reaches
            // `order_coupon_details`, which HAS NO `store_id` column (measured; `CouponRedemption` records
            // it), so that side cannot carry a predicate and the rows are reachable only through the
            // scoped order -- stated here because this inventory exists to make exactly that visible.
            // 8 -> 10 [GAP-156]: `CustomerMoneyFigures::hasDirectOrders()` and `::guestOrderIds()`.
            // The UNSCOPED half does not move -- both write `orders.store_id` at the call site --
            // and that is the column this row exists to ratchet.
            // 10 -> 11 [GAP-140]: the refund door's in-transaction `product_json` re-read. The
            // UNSCOPED half does not move -- it writes `orders.store_id` at the call site -- and
            // that is the column this row exists to ratchet.
            /* 12 -> 13 ON 2026-12-02 WITH `J37`, AND THE SCOPED COLUMN DELIBERATELY DOES NOT
               MOVE. `ReferralRewards`'s reversal reads
               `DB::table('orders')->where('id', $orderId)->value('store_id')` -- the read that
               DERIVES the tenant, keyed on the primary key, so a `store_id` predicate here would be
               circular: there is nothing to compare it to yet. It exists BECAUSE an independent
               review found the earlier form taking the store from the object the caller handed in,
               which would have aimed a balance DEBIT at another tenant's row. Every later predicate
               in that method uses this value, so this one site is what makes the other four
               scoped. AND THE UNSCOPED COLUMN STAYS AT 1 FOR A REASON WORTH KNOWING: this census
               decides "scoped" by `str_contains($statement, 'store_id')`, and that statement
               contains `store_id` as the COLUMN IT READS. So it is counted as scoped, exactly as
               the `customers` note above records for a site that "READS `store_id` as the value to
               compare". Measured, not reasoned -- the census was run before this comment was
               written. */
            /* 13 -> 14 AND THE UNSCOPED COLUMN MOVES 1 -> 2, which is correct and deliberate.
               The referral remediation re-reads the order's own `payment_status` and `store_id` to
               derive the tenant, keyed on the primary key -- so a `store_id` predicate there would
               be circular, exactly as for the reversal's existing derivation read. It is what makes
               the referral path's other reads scoped. */
            /* 14 -> 15 on 2026-12-03, unscoped UNCHANGED at 2: the `GAP-143` historical
               impact assessment's one read, which filters on `store_id` at the call site.
               See the note above the per-directory total. */
            /* 17 -> 18 ON 2026-12-06: `CodReconciliationReport::forStore()`'s
               `DB::table('orders')`, the COD reconciliation read. The second figure is the one
               that matters and it is UNCHANGED at 2 -- that read's only tenant predicate is
               `->where('store_id', $storeId)`, taken from the caller's RESOLVED store and never
               from request input. */
            /* INTEGRATION 2026-12-06 (lane p-d-money): the 'orders' row RE-MEASURED to
               [25, 4] on the merged tree. HEAD-alone measured [24, 4] (its [22, 4] below
               was stale); p-d-money adds one literal DB::table('orders') read
               (CodReconciliationReport::forStore, store_id-predicated), so the ALL count
               moves +1 and the UNSCOPED half stays at 4 -- no new cross-tenant reach. */
            // 18 -> 19, unscoped 2 -> 3 [2026-12-06, `P04-P2-02`]: the operator report command's
            // `orderReference()` lookup, `->where('id', $orderId)->value('product_order_id')`. The
            // id comes from a group the command produced, never from a request -- it has no HTTP
            // route. THIS IS THE FIRST TIME THIS ROW'S UNSCOPED HALF HAS MOVED, and it moved for a
            // read-only operator instrument; every product path that reads `orders` raw still
            // carries its predicate.
            // `orders` 17 -> 18 on 2026-12-06 [`ANA-003`(b)]: CustomReportRun's one statement,
            // whose store predicate is on the same statement -- the no-`store_id` count is unchanged.
            'orders' => [30, 5],    /* 26 -> 30 and the unscoped half 4 -> 5 [2026-12-22, R08]: `RetriedTransaction` and the refund doors read the order again, scoped; `Order::reloadForUpdate()` is the +1 unscoped: it locks and reads back, by primary key, the row its own model was loaded from. PRIOR: */ /* 25 -> 26 [2026-12-13, SUPPORT-004 fourth clause]: `SupportAccessConsole`'s `orders` slice, WITH a `store_id` predicate from the grant row, so THE UNSCOPED HALF STAYS AT 4 -- the assertion that matters. See the per-directory note above. LANE M, 2026-12-06: 17 -> 18 AND THE UNSCOPED HALF STAYS AT 2 [2026-12-06, `P01-B1`/`P01-B2`]: `ModuleStorefrontInputGuard::orderReview()` asks whether the order the `orderreview.store` ciphertext names belongs to the SLUG's store. IT CARRIES A REAL `->where('store_id', ...)` PREDICATE, and it was deliberately written that way rather than as "read the store_id, then compare it in PHP": this census decides scoped by `str_contains($statement, 'store_id')`, so the read form would have been counted as scoped while carrying no predicate at all -- the class two sites in the `store_wallets` notes above are honestly recorded as being in. The comparison is in SQL instead, so the column this row reports means what it says. A NULL `store_id` fails closed for free, which matters because `P01-LEDGER-PLT-02` records writers that produced NULL-store orders. // 15 -> 16 [2026-12-05, `INV-002`]: `InventoryQuantities`'s read of the order lines that hold stock reserved, WITH a `store_id` predicate, so THE UNSCOPED HALF STAYS AT 2 -- which is the assertion that matters. `DeliveryDataEdit` also gained the string `DB::table('orders')` in the same lane and is NOT counted here, because it is inside a docblock arguing AGAINST writing one (`Order` is `Cachable`). The census strips comments, correctly; a reader attributing this +1 by grep would have found two sites and mis-stated which. */ // 17 -> 18 [2026-12-06, INTEGRATION]: `PickList::forOrders()`, the wave pick list's ownership probe, WITH a `store_id` predicate taken from `getCurrentStore()` by way of the controller and never from request input -- so THE UNSCOPED HALF STAYS AT 2, which is the assertion that matters. Two lanes each added a raw `orders` read that day and this moved by ONE, so the other was already counted at the previous head; both were read rather than inferred from this figure holding. // 15 -> 16 [2026-12-05, `INV-002`]: `InventoryQuantities`'s read of the order lines that hold stock reserved, WITH a `store_id` predicate, so THE UNSCOPED HALF STAYS AT 2 -- which is the assertion that matters. `DeliveryDataEdit` also gained the string `DB::table('orders')` in the same lane and is NOT counted here, because it is inside a docblock arguing AGAINST writing one (`Order` is `Cachable`). The census strips comments, correctly; a reader attributing this +1 by grep would have found two sites and mis-stated which.
            /* 17 -> 18 and the unscoped half 2 -> 3 [2026-12-06, `MKT-006`, lane G]:
               `LoyaltyProgramme::reverseForOrderId()`'s read of the order's own row. THE UNSCOPED
               HALF MOVING IS THE POINT AND IT IS DELIBERATE -- see the `orders` note in the
               unscoped set below, whose existing text already describes this exact shape: a
               primary-key read whose purpose is to derive the tenant, which a `store_id` predicate
               could only make circular. */
            /* OPS-001: `otp_integrations` DOES carry a `store_id`, and both sites are deliberately
               platform-wide: the figures are how many stores have configured an SMS or WhatsApp
               provider and how many of those have it switched on, which is a statement about the
               platform's integrations rather than about one merchant's. Both are counts. Raw and
               not Eloquent for a reason worth keeping: `OtpIntegration::$casts` makes `api_secret`
               `encrypted`, so a model read would decrypt every merchant's provider secret into the
               request's memory to answer a count. */
            'otp_integrations' => [2, 2],
            'owner_menu_items' => [1, 1],
            'owner_menu_settings' => [1, 1],
            'owner_menus' => [1, 1],
            // [2,2] -> [3,3] WITH THE STAGE 1 TOKEN INVENTORY REPORT. Both columns rise because
            // this table has NO `store_id` column -- it is on the DO-NOT-SCOPE list below -- so
            // "no store_id predicate" is the only possible shape here and the rise is not the
            // cross-tenant read this ratchet's message warns about. See the per-directory note.
            'personal_access_tokens' => [3, 3],
            // NEW WITH P1-INV-19, and the [1, 0] is a HEURISTIC ARTIFACT worth naming rather than
            // reading as reassurance. AuctionBidIdentityGuard reads
            // `DB::table('products')->where('id', $productId)->first(['id', 'store_id', ...])` --
            // it carries NO store_id PREDICATE, and must not: the guard has to FETCH the row
            // before it can compare anything. It counts as "scoped" only because this inventory
            // looks for the string `store_id` in the statement, and the statement SELECTS that
            // column in order to derive the bid's store from the row instead of from the caller.
            // The real control is asserted per-site in OwnedPathRawQueryInventoryTest.
            //
            // CORRECTED 2026-11-11 (issue #136): this note used to justify the missing predicate
            // with "bidding across stores is the module's own design", which the owner reversed.
            // The guard now refuses a product outside the routed storefront -- as a separate
            // statement after this read, so the counts here are unaffected. Line numbers are
            // deliberately not quoted any more; they drifted once already.
            // `products` 2 -> 5 and ITS NO-store_id COLUMN 0 -> 3 WITH OWNER DECISION D13 / P1-INV-12, and this is the
            // one entry in this table where a RISE in the second number is the correct outcome rather than a regression.
            // The three sites are the product counts in front of each path that can delete a `categories` row:
            //     app/Http/Controllers/CategoryController.php           (destroy(), above categoryImageDelete())
            //     app/Http/Middleware/BulkDeleteTenantGuard.php         (categoriesStillHoldingProducts())
            //     app/Http/Controllers/Api/DashboardController.php      (DeleteCategory(), the endpoint repo B calls)
            // `products.category_id` is ON DELETE CASCADE against `categories.id`, and the constraint does NOT read
            // `store_id` -- so a row carrying another store's `store_id` and this `category_id` is destroyed just the
            // same. A `store_id` predicate on these counts would therefore read zero and PERMIT the cascade: the usual
            // remedy is, uniquely here, the defect. Verified on MySQL 8.0.46 by
            // tests/Support/Security/bin/verify-category-product-cascade-on-mysql.php (6 checks, 0 failures) and by
            // mutant B of the removal check. None of the three returns rows -- each is a COUNT read only to refuse.
            /* CTRL-001's pilot membership. One statement in `FeatureControl::subject()`,
         * carrying `where('store_id', $storeId)`; `decide()` has zero production callers. */
            /* OPS-001 / `GAP-368` (2026-12-01): THE INTEGRATION-FAILURE RECORD, and the second
               number being EQUAL to the first is the correct outcome rather than a regression.
               Five readers in `SaasOperationsProbe::integrationFailures()`, none of them naming
               `store_id`, because `platform_integration_failures` HAS NO SUCH COLUMN: the subject
               is a third-party integration, which has no tenant, and the table is read only behind
               `PlatformOperatorOnly`. It is deliberately absent from `config/tenancy.php`'s
               `scoped_models` for the same reason the two `platform_incidents` tables are.
               THE SIXTH STATEMENT IS THE WRITER AND IS NOT COUNTED HERE: `PlatformIntegration
               FailureLog::record()` names the table through `self::TABLE`, which is not a literal
               this per-table map can key on, so it lands in the per-directory total above instead.
               The reader spells the literal precisely so that it CAN be keyed here --
               `PlatformOperationsMeasurementTest` refuses a variable table name in the probe.
               WHAT A ROW HOLDS, since the unscoped half is 5: a provider label, an exception
               CLASS, a rail, a time, and a `user_id` on the plan rail only. No message, no
               payload, no amount, no order and no customer -- the provider's message is
               deliberately not stored, because it can carry a merchant's key. */
        /* `plan_invoices` AND `plan_orders` ARE NEW ON 2026-12-06 [lane P-H-SAAS, `SAAS-001`],
           AND BOTH ARE [n, n] -- THE WHOLE TOTAL UNSCOPED -- WHICH IS THE CORRECT READING AND HAS
           TO BE ARGUED RATHER THAN ASSERTED. These two tables carry a `store_id` column, so they
           appear in the premise map below and this census is right to ask the question. But a
           SUBSCRIPTION IS BOUGHT BY AN ACCOUNT, NOT BY A STORE: `plan_orders.user_id` is what every
           pre-existing reader keys on, `plan_orders.store_id` is a nullable column that the WorkDo
           checkout does not always write, and `plan_invoices.store_id` is a nullable snapshot copied
           from it. A `store_id` predicate over either would therefore BLANK a legitimate row rather
           than protect one -- the same shape as `audit_logs.store_id`, and the same reason its
           unscoped reads must stay unscoped.

           SO THE PREDICATE IS `user_id`, AND IT IS THE AUTHENTICATED PRINCIPAL'S. Per statement:
           `SubscriptionInvoices::forMerchant()` carries `where('user_id', $id)` on BOTH its
           `plan_orders` read and its `plan_invoices` read; `find()` carries `where('number')` AND
           `where('user_id', $id)`, and its docblock records that the number is caller-supplied and
           is not a tenant predicate; `SubscriptionController` derives that id from
           `$owner->getKey()`, never from request input. The remaining four are named rather than
           averaged: `forPlatform()` is the deliberate operator reader -- a separate method so that
           "every invoice" cannot be reached by passing a falsy owner id to a merchant reader, with
           the operator-first authorization done by its caller; `nextNumber()` reads the
           platform-wide high-water mark of the invoice number series, which must be platform-wide
           or the series is not a series; and `issueFor()`'s two `plan_order_id` reads are an
           idempotency check on a UNIQUE column whose only call site is `forMerchant()`, which has
           already restricted `plan_orders` to `user_id = $id`. Measured, not reasoned: `issueFor`
           has no other caller in `app/` or `resources/`. */
        'plan_invoices' => [8, 8],
        'plan_orders' => [1, 1],
        /* `plans` IS NEW ON 2026-12-02 [owner ruling `J45`], AND IT IS AN EXISTENCE QUESTION.
           `PlatformMaintenanceController::refuseAnAudienceThatNamesNobody()` asks whether ANY plan
           carries the id the operator typed into the announcement-audience form, so that a
           mistyped digit is refused at the form instead of publishing a notice that reaches
           nobody. `exists()`, so it answers a boolean and never a row; `plans` is a platform table
           with no `store_id`, so there is no predicate to omit; and it sits behind
           `PlatformOperatorOnly` on the route AND the same test again in the handler. It is NOT a
           tenant check and is not used as one -- the tenant boundary for a targeted announcement
           is enforced on the READ side by `AnnouncementAudience::reaches()`. */
        /* 1 -> 2 and the unscoped half 1 -> 2 [2026-12-06, `MKT-003`, lane G]:
           `BogoRule::standsDownFor()` reads one plan's `modules` by `id`, to find out whether the
           vendored `ProductPricing` engine is installed for the store's owner. UNSCOPED BY DESIGN
           and unscopable: `plans` has no `store_id` column -- a plan belongs to the platform, not
           to a store. The id is not request input; it comes from the owner row the previous
           statement in that chain read, which came from the store id the handler had already
           resolved from the authenticated principal. */
        'plans' => [2, 2],
        /* 5 -> 6 on 2026-12-05 [OPS-001, lane G]: the per-reason count in
           `SaasOperationsProbe::integrationFailureReasons()`, which surfaces WHY the mail, SMS
           and payment-verification rails failed. Store-less like the other five -- the table has
           no `store_id` column. */
        'platform_integration_failures' => [6, 6],
        'platform_pilot_group_members' => [1, 0],
        /* NEW [2026-12-06, `MKT-003`, lane G]: `BogoRule::standsDownFor()`'s existence check,
           `where('store_id', $storeId)->exists()`, so SCOPED and the unscoped half is 0 -- which is
           the assertion that matters. The table belongs to a vendored module and may not exist at
           all, which is why the method asks `Schema::hasTable()` first: on a platform without the
           module the answer is "no authority here" rather than an exception. The question it
           answers is deliberately narrow -- does THIS store have pricing rules of its own -- and a
           census reader should note that reading the table WITHOUT the predicate would stand every
           store's promotion down because one store had a rule. */
        /* NEW [2026-12-12, `PRICE-002` / `GAP-186`, pricing lane]: FIVE `DB::table('price_lists')`
           statements -- `App\Support\Commerce\PriceListReader::rateFor()` (the read the pricing
           engine consults) and `App\Support\Commerce\PriceListDirectory`'s four merchant-CRUD
           statements (`forStore`, `create`, `update`, `delete`). ALL SCOPED: every statement names
           `store_id`, the reads filter on it and the write doors carry it in their WHERE so a posted
           `{id}` of another store is a no-op -- the unscoped half is 0. `price_lists` is not in
           `config/tenancy.php`, so this hand-written predicate is the only control; the customer-group
           OR in `rateFor` sits inside a `where(Closure)` so it cannot annihilate it (GAP-341). */
        /* [5, 0] -> [7, 0] [2026-12-15, `PRICE-002`'s MARKETS axis]: TWO more statements and the
           UNSCOPED HALF STAYS AT 0 -- which is the half this ratchet exists to make somebody read.
           `MarketDirectory::delete()` returns a withdrawn market's price rows to `market_id = NULL`
           (the fallback the migration's no-foreign-key note describes), and
           `StoreMarketController::index()` reads the market ids a store has priced so the screen can
           say how many prices each region carries. BOTH name `store_id`, and in both the id comes
           from the resolved store rather than from request input.
           **THE UNSCOPED HALF READ 1 ON THE FIRST RUN OF THIS CENSUS AFTER THE AXIS LANDED, AND THE
           PREDICATE WAS NEVER ABSENT -- IT HAD GONE OUT OF THE INSTRUMENT'S WINDOW.** The axis moved
           `PriceListDirectory::create()`'s columns into a `$row` variable, because `market_id` is
           written only where the column exists, and this census reads a statement from the builder
           entry point to the first semicolon -- so `store_id`, now assigned several lines above,
           was no longer inside it. Fixed by spelling the tenant key in the insert call itself, which
           is what this file asks for in so many words; satisfying it with a comment naming the
           column would have been the comment-census trap. */
        /* [7, 0] -> [8, 0] [2026-12-19, `PRICE-002`/`P05-19` integration reconciliation, MEASURED
           on the merged tree not summed]: `Api\StoreMarketApiController::priceCounts()`
           reads `DB::table('price_lists')->where('store_id', $storeId)->whereNotNull('market_id')`
           to count each market's price lists on the store-markets admin-API door. SCOPED -- it names
           `store_id` and `$storeId` is the id `AdminApiStore::forPrincipal()` resolved from the
           PRINCIPAL, never request input, so THE UNSCOPED HALF STAYS AT 0. Found red on the
           integration tree because `tests/Feature/Tenancy` is in no lane's per-slice set (the shape
           CLAUDE.md records for this file); verified store-safe by the `P05-19` reconciliation. */
        'price_lists' => [8, 0],
        'product_pricing_rules' => [1, 0],
        'product_variants' => [16, 5], /* [14, 5] -> [16, 5] [2026-12-19, `INV`/`P05-19` integration reconciliation, MEASURED on the merged tree not summed]: TWO new reads from `Api\InventoryApiController` (`:300` and `:377`), the per-variant lines on the inventory admin-API door. BOTH carry `->where('store_id', $storeId)` AND `->where('product_id', ...)`, with `$storeId` resolved from the PRINCIPAL by `AdminApiStore::forPrincipal()` rather than request input, so THE UNSCOPED HALF STAYS AT 5. Found red on the integration tree because `tests/Feature/Tenancy` is in no lane's per-slice set; verified store-safe by the `P05-19` reconciliation. PRIOR: [13, 4] -> [14, 5] [2026-12-15, `INV-003`, the STOCKTAKE half of the admin API]: `Api\StocktakeApiController::variantLines()`, the per-variant counted-figure boxes on the admin API's stocktake door, and THE UNSCOPED HALF MOVES WITH IT -- the half this ratchet exists to make somebody read. It is the API twin of the `StocktakeController::variantLines()` entry below and carries the SAME predicate for the SAME measured reason: `->where('product_id', $productId)` and NO `store_id`, because `product_variants.store_id` is `->nullable()` and only the merchant product form fills it, so keying on it would hide a legacy or imported variant of the merchant's OWN product from the only door that can correct its figure. WHAT CONFINES IT IS THE PARENT CHAIN, read in the file rather than taken from the docblock: the ONE caller lists products with `Product::where('store_id', $resolved)` -- stated in the handler as *"THE WHOLE TENANCY CONTROL FOR THIS LIST"*, and correct because `Product` carries a `StoreScope` and is in NO `scoped_models` list -- and `variantLines()` is only ever passed a `$product->id` from that filtered page, so a row reached here provably belongs to a product this store owns. `$resolved` comes from the PRINCIPAL via `resolve()`, never from request input. **WHY THIS CENSUS WENT RED ON A PUSHED COMMIT AND IS THE POINT OF THE ENTRY:** `e5d60726b` added `WarehouseApiController::variantBreakdowns()` and its own subject line says *"and four censuses"* -- it extended all four. `cd787c2a1`, the stocktake door, added this statement and extended none, because that slice ran the Contract suite and `tests/Feature/Tenancy` is in no lane's per-slice set. The red therefore landed on the NEXT slice to run a full suite, which is exactly the shape CLAUDE.md records for this file. MEASURED on this tree, not summed. PRIOR: [12, 4] -> [13, 4] [2026-12-15, `INV-001`/`INV-002`, `P04-P4-02` gap (b)]: `Api\WarehouseApiController::variantBreakdowns()`, the per-variant breakdown on the admin API's stock door. SCOPED -- it carries `->where('store_id', $storeId)` AND `->where('product_id', $productId)`, and `$storeId` is the id `AdminApiStore::forPrincipal()` resolved from the PRINCIPAL rather than anything the caller sent, so THE UNSCOPED HALF STAYS AT 4. It is the API twin of the `WarehouseController::variantBreakdowns()` entry further down this comment and carries the same predicate pair for the same reason. PRIOR: [10, 4] -> [12, 4] [2026-12-06, lane p-f-storefront integration, RE-MEASURED on the merged tree, not summed]: TWO more statements from CUST-003's storefront product grid, BOTH naming `store_id` (the storefront resolves its store from the route slug, never from request input), so THE UNSCOPED HALF STAYS AT 4 -- the half this ratchet exists to make somebody read. PRIOR: [9, 3] -> [10, 4] [2026-12-06, `INV-003`, lane p-b-inv003 at integration, MEASURED on the merged tree not summed]: ONE more statement and THE UNSCOPED HALF MOVES WITH IT, which is the half this ratchet exists to make somebody read. The statement is `StocktakeController::variantLines()`, the list of a product's variants on the stocktake screen so each gets its own counted-figure box. IT CARRIES `->where('product_id', ...)` AND NO `store_id`, BY DESIGN: `product_variants.store_id` is `->nullable()` and only the merchant product form fills it, so keying on it would hide a legacy or imported variant of the merchant's OWN product from the only screen that can correct its figure. WHAT CONFINES IT IS THE PARENT CHAIN: `StocktakeController` reads the parent product UNFILTERED, compares `(int) $row->store_id !== $resolved` and refuses with *"That product belongs to another store"* BEFORE this runs, and the variant is keyed on `product_id`, so a row reached here provably belongs to a product this store owns. The write is narrower still -- `ProductStockService::applyCountedStock()` writes `ProductVariant::query()->whereKey($id)->where('stock', $expected)`. Three assertions pin it: `Inv003StocktakeScreenTest::test_a_legacy_variant_with_no_store_id_is_still_countable`, `::test_another_stores_variant_is_not_reachable_through_its_own_product` (the refusal is the FOREIGN_PRODUCT sentence, not the unknown-variant one) and `::test_a_variant_of_another_product_is_refused`. The lane's parallel INV-002 binding reads were dropped in favour of HEAD's, so this is the lane's only product_variants site. PRIOR CHAIN (HEAD): [7, 2] -> [9, 3] AND [21, 3] -> [23, 3] [2026-12-06, `INV-003`, lane B's merge]: THREE new statements, ONE of them unscoped, and the unscoped one is the half this ratchet exists to make somebody read -- so it was attributed BY EXECUTION (`git diff` of the merge over `app/*.php`) rather than from a lane's report. `StockHoldApiController` and `InventoryController` each gained a variant list carrying BOTH `store_id` and `product_id`; the unscoped one is `InventoryController`'s stock-history read at `:208`, keyed on `product_id` alone. WHY IT IS NOT AN EXPOSURE, read in the file rather than taken on trust: the parent `Product` is fetched unfiltered -- correct, because `Product` is in no `scoped_models` and adds no predicate for any principal -- and then COMPARED, `(int) $row->store_id !== $resolved`, with its own refusal sentence distinct from "not found", BEFORE this line runs. So another store's product is refused one statement earlier and the variant is keyed on a parent already proved to be this store's. It is `product_id` and not `store_id` for a measured reason the handler states: a variant's movement row carries `variant_id` with `product_id` NULL, so a history keyed on the product alone returns nothing for exactly the products whose history matters most. */   // [6, 0] -> [7, 1] [2026-12-06, `INV-002`]: `StockHolds::lockedTarget()`'s variant read, and **THIS IS THE FIRST UNSCOPED STATEMENT THIS TABLE HAS EVER CARRIED, so the table joins the rawly-unscoped list below and its argument is written there rather than here. The one-line version: `product_variants.store_id` IS NULLABLE, so it cannot be the tenant predicate -- the store comes from the PARENT product, which was store-checked one statement earlier, and the variant is keyed on `product_id` so it must belong to that parent.** Read the entry below before treating the 1 as an exposure.   // 3 -> 6 [2026-12-05, lane C-INV]: three, one each from `InventoryController`, `WarehouseInventory` and `InventoryQuantities`, all reading a variant's stock for the warehouse dimension and the quantity source. ALL THREE CARRY A `store_id` PREDICATE, so THE UNSCOPED HALF STAYS AT 0 -- which is the assertion that matters. See the per-directory note above for why this landed eleven statements late.   // 2 -> 3 [2026-12-02, P04-P4-02 gap (c), commit `9ffd20226`]: `WarehouseController::variantBreakdowns()` reads `product_variants` so a merchant can see and set a variant's units per warehouse. **THE SCOPED HALF MOVED AND THE UNSCOPED HALF STAYED 0, WHICH IS THE WHOLE OF THE UPDATE:** the new read carries BOTH `->where('store_id', $storeId)` and `->where('product_id', $productId)`, verified by the integrator in the file rather than from the commit message, and `$storeId` is a parameter rather than request input. Attributed by execution: `git show 9ffd20226 -- app/Http/Controllers/WarehouseController.php` adds the `DB::table('product_variants')` line. A reader meeting "the exposure grew" should read the pair, not the total.   // 1 -> 2 [2026-11-27, P04-P4-02 / INV-001]: `WarehouseInventory::totalFor()` reads a variant's own `stock` -- the authoritative total the per-warehouse breakdown is derived from -- WITH a `store_id` predicate AND a `product_id` one, so THE UNSCOPED HALF STAYS AT 0, which is the assertion that matters. It is a READ of the figure, never a write: nothing in the warehouse dimension mutates a stock column. NEW [2026-11-26, ORD-008 / GAP-185]: `PackingSlip::variantSkus()` reads the SKU of every variant the order's own lines name, for the picking and packing list. THE UNSCOPED HALF IS 0 AND THAT IS THIS CENSUS'S DOING: the first version of that method carried no store predicate and argued for it (`product_variants.store_id` is nullable, so a plain filter blanks a legacy row's SKU), and this file put the table in the rawly-unscoped set. The argument was wrong, because `product_json` is written at checkout from the cart and S19 established a cart can carry a FOREIGN product id -- so an order's own recorded `variant_id` is not proof of ownership. The predicate is now `store_id = the ORDER's store OR store_id IS NULL`, the shape five other readers of a nullable store_id already use (`Cart`, `Tax`, `ShippingClassOwnership` and two gateway controllers), which refuses another tenant's variant and keeps the legacy rows. Pinned both ways by `PackingSlipTest::test_the_variant_sku_read_does_not_cross_tenants`.   // [7, 1] -> [7, 2] [2026-12-06, `INV-002`, THE BINDING RULING -- AND THIS ONE IS A PREDICATE DELIBERATELY REMOVED, not a statement added, which is the direction a census note almost never records]: `InventoryQuantities::recordedFor()`'s variant read dropped `->where('store_id', $storeId)` and now confines through the PARENT product instead (`StockHolds::storeForProduct($productId) !== $storeId` refuses before the read). The coordinator ordered it on 2026-12-06 in these words: *"a variant row written with a NULL store projects 0 recorded -- a wrong figure on a screen, not merely an inconsistency... confine through the parent product, which is both the safer predicate and the one your own holds path already uses"*. WHY THE REMOVAL IS NOT AN EXPOSURE: `product_variants.store_id` is `->nullable()` and the merchant product form is the only writer that fills it, so a legacy or imported row matched NO store and reported `recorded = 0` for units it really had -- while the holds path, which took the store from the parent, would happily hold them. The two halves of one feature disagreed about the same row. The new predicate is strictly stronger: the parent's `store_id` is NOT NULL in practice and is compared BEFORE the read, the variant is keyed on `product_id` so it can only belong to that parent, and a variant of ANOTHER store's product is refused one statement earlier than it used to be. `StockHoldLedgerTest::test_a_variant_with_no_store_of_its_own_still_reports_the_stock_it_has` asserts the NULL-store row in terms -- 6 reported, and `OTHER_STORE` still 0 -- which is the case that read 0 before this change.
            // 16 -> 17 [2026-12-05, `PRD-005`]: `ProductComplements::isProductOfStore()`'s row
            // fetch, and THE UNSCOPED HALF STAYS AT 3 -- which is the assertion that matters.
            // It is the SAME HEURISTIC ARTIFACT the `AuctionBidIdentityGuard` note above names:
            // the statement carries no `store_id` predicate and must not, because the question is
            // whether the ROW belongs to this store, and `.claude/skills/store-syria-laravel-tenancy`
            // §4 is explicit that a `where('store_id', …)->exists()` asks the wrong one -- it
            // cannot tell "no such product" from "another tenant's product", which is precisely the
            // distinction `ProductComplements::add()` refuses on. It counts as scoped only because
            // the statement SELECTS the column in order to compare it in PHP. The nine statements
            // on `product_complements` itself name that table through a class constant, so they do
            // not appear in this map at all; they are in the per-directory total above.
            // 19 -> 20 [2026-12-06, `CHAN-004`]: `MerchantChannelController::imports()`'s dropdown
            // listing, WITH a `store_id` predicate, so THE UNSCOPED HALF STAYS AT 3 -- which is the
            // assertion that matters. Attributed in full in the branch's own per-directory note
            // above, which measured it as 17 -> 18 against a base this figure is not.
            // 20 -> 21 [2026-12-06, `INV-002`'s binding ruling]: `StockHolds::storeForProduct()`,
            // and **THE UNSCOPED HALF STAYS AT 3**, which is the assertion that matters. It counts
            // as scoped only because the statement SELECTS `store_id` -- the second of the two
            // sites in that class to reach this map that way, and the branch's own note in
            // `ServiceLayerRawQueryInventoryTest` makes the stronger argument for this one: the
            // statement's whole PURPOSE is to answer the tenancy question for its caller, so a
            // `store_id` predicate on it would be circular, filtering by the value it exists to
            // return and collapsing "not yours" into "no such product". Who compares it is named
            // there rather than left as "the caller checks".
            // DE-DUPLICATED 2026-12-06 BY THE INTEGRATOR, AND THE DE-DUPLICATION IS ITSELF THE FINDING: this
            // literal carried TWO `products` keys and TWO `product_variants` keys, at different indentation,
            // so PHP kept the LATER of each pair and the earlier was DEAD. A dead key is the worst line-keyed
            // trap this file records, because an edit to it appears to work and changes nothing -- two lanes
            // could re-point the same table on the same day and only one of them would be read. Found by `awk
            // ... | sort | uniq -c`, not by a test; nothing in this suite can see a duplicate key, because the
            // value it asserts against is the one PHP kept. The dead `product_variants` prose was contained
            // word for word in the surviving entry and was dropped; the dead `products` entry held ONE note
            // that exists nowhere else, kept verbatim immediately below. ITS ARITHMETIC IS NOT RE-POINTED AND
            // MUST NOT BE READ AS A DELTA ON 21: it was computed against the dead key's own 13, a figure this
            // literal has not asserted for as long as the duplicate existed. The surviving 21 and 3 are
            // MEASURED, by running this census at this merge, which is the only reading either half has ever
            // deserved.
            // KEPT VERBATIM FROM THE DEAD KEY (`P04-CH-01` / `CHAN-001`..`CHAN-004`):
            // 13 -> 14 [2026-12-04, `P04-CH-01` / `CHAN-001`..`CHAN-004`]:
            // `MerchantChannelController::rules()`'s catalogue read for the per-channel rules screen, WITH a
            // `store_id` predicate taken from `MerchantChannelAccess::storeIdFor()` and never from request
            // input, so THE UNSCOPED HALF STAYS AT 3 -- which is the assertion that matters. A READ only; the
            // screen writes through `ChannelCatalogue::setRule()`, which asks `productBelongsToStore()` before
            // it writes. Raw rather than Eloquent for the reason this table makes unavoidable: `Product` is
            // `Cachable` AND absent from `scoped_models`, so an Eloquent read would add no tenant predicate of
            // its own and could still answer from a cache. // 12 -> 13 [2026-11-27, P04-P4-02 / INV-001]: the
            // `products.product_stock` half of `WarehouseInventory::totalFor()`, WITH a `store_id` predicate,
            // so THE UNSCOPED HALF STAYS AT 3 -- which is the assertion that matters. A READ only.
            // `products.product_stock` remains the single authoritative sellable total and the warehouse
            // dimension derives its default warehouse's figure from it rather than storing a second one
            // (ARCH-002). 11 -> 12 [2026-11-26, ORD-008 / GAP-185]: `PackingSlip::productCodes()` reads
            // `products.product_code` (the ProductBarCode module's column, behind `Schema::hasColumn`) for the
            // order's own line items, WITH a `store_id` predicate against the ORDER's store, so THE UNSCOPED
            // HALF STAYS AT 3 -- which is the assertion that matters. 10 -> 11 [2026-11-25, GAP-221 /
            // ANA-002]: `TopSellersByOrderCount:136`'s dimension-by-product lookup, WITH a `store_id`
            // predicate at :137, so THE UNSCOPED HALF STAYS AT 3 -- which is the assertion that matters. Only
            // ONE of that class's two statements lands here: the other names its table through a `$table`
            // VARIABLE (`categories` or `product_brands`), so it is not a literal this per-table map can key
            // on, and it is counted in the per-directory total above instead. It too carries a `store_id`
            // predicate. 9 -> 10 [2026-11-23, ANA-TOP part 4]: `DimensionPeriodRevenue::forOrders()` resolves
            // every product the orders name in ONE query WITH a store_id predicate, replacing a
            // `Product::find()` per ORDER LINE in eight report branches. That `find()` is why a line naming
            // another tenant's product was attributed by the FOREIGN catalogue's category_id/brand_id --
            // `Product` registers no StoreScope and is absent from scoped_models. THE UNSCOPED HALF STAYS AT
            // 3. 10 -> 9 [2026-11-22, P1-SEC-69 c after review]: the guard's two ownership limbs became one
            // `exists()` when the product rule became "one canonical id" -- see the per-directory note above.
            // The unscoped half is unchanged at 3, as it was when they arrived. 8 -> 10 total [2026-11-22,
            // P1-SEC-69 c] with CampaignIntentOwnershipGuard's two ownership limbs over the product ids a
            // campaign names. BOTH carry a `store_id` comparison -- built from the store the caller was just
            // authorised for, never from request input -- so THE UNSCOPED HALF STAYS AT 3, which is the
            // assertion that matters. 7 -> 8 total [2026-11-11, P1-SEC-61] with
            // AuctionBidIdentityGuard::logSlugCollision()'s twin lookup, WITH a store_id predicate -- it asks
            // whether the ROUTED store holds its own product under the colliding slug, so THE UNSCOPED HALF
            // STAYS AT 3, which is again the assertion that matters. 1 -> 2 with P1-SEC-04
            // ModuleStorefrontInputGuard::productOfStoreOrAbsent, WITH a store_id predicate -- the product
            // must be the slug store's own. 5 -> 6 total [2026-10-30, F207 / D-29.2] with
            // ModuleResourceOwnershipGuard:523's existence check; THE UNSCOPED HALF STAYS AT 3, which is the
            // assertion that matters -- the new site names `store_id`. 6 -> 7 [2026-11-01, F242] with
            // TopSellersByRevenue:106's dimension lookup, AGAIN WITH a store_id predicate, so the unscoped
            // half still does not move
            // AND THE DE-DUPLICATION WAS UNDONE BY THE VERY NEXT MERGE, WHICH IS THE PART WORTH READING: lane
            // G's branch was cut BEFORE the sweep, so its copy of this literal still carried the dead
            // `products` key, the dead `product_variants` key AND a THIRD `product_variants` the sweep had
            // never seen -- and all three came back through regions git merged without a conflict. Removed
            // again on the same day they were removed the first time. Two consequences for whoever reads this
            // next. A merge can undo a sweep, which this file already records for the model-caching figure and
            // which is now measured for a duplicate KEY as well; and the resurrection is silent in BOTH
            // instruments -- no test can see a duplicate key, because the value asserted against is the one
            // PHP kept, and git cannot see it either, because each side's lines are individually fine. The
            // only thing that catches it is scanning the keys: `grep -oE "^\s+'[a-z_]+' => \[" | sort | uniq
            // -c | awk '$1>1'`, two seconds, and it belongs in the per-merge set of anyone touching this file.
            // ALSO, SAME DAY, ANOTHER LANE: 17 -> 18 [2026-12-06, CHAN-004 / P04-CH-01 obligation 4]: `MerchantChannelController::imports()` lists the store's own products for the dropdown a merchant answers an unmatched channel line with. WITH a `store_id` predicate, so THE UNSCOPED HALF STAYS AT 3 -- which is the assertion that matters. A READ only, and raw rather than Eloquent on purpose: `Product` is absent from `scoped_models`, so a model read would supply no predicate either and the raw form puts the hand-written one where this census can see it.   // 13 -> 15 [2026-12-05, lane C-INV]: `WarehouseInventory` and `InventoryQuantities`, both reading `products.product_stock` as the authoritative sellable total rather than storing a second one. BOTH CARRY A `store_id` PREDICATE, so THE UNSCOPED HALF STAYS AT 3 -- which is the assertion that matters.   // 12 -> 13 [2026-11-27, P04-P4-02 / INV-001]: the `products.product_stock` half of `WarehouseInventory::totalFor()`, WITH a `store_id` predicate, so THE UNSCOPED HALF STAYS AT 3 -- which is the assertion that matters. A READ only. `products.product_stock` remains the single authoritative sellable total and the warehouse dimension derives its default warehouse's figure from it rather than storing a second one (ARCH-002). 11 -> 12 [2026-11-26, ORD-008 / GAP-185]: `PackingSlip::productCodes()` reads `products.product_code` (the ProductBarCode module's column, behind `Schema::hasColumn`) for the order's own line items, WITH a `store_id` predicate against the ORDER's store, so THE UNSCOPED HALF STAYS AT 3 -- which is the assertion that matters. 10 -> 11 [2026-11-25, GAP-221 / ANA-002]: `TopSellersByOrderCount:136`'s dimension-by-product lookup, WITH a `store_id` predicate at :137, so THE UNSCOPED HALF STAYS AT 3 -- which is the assertion that matters. Only ONE of that class's two statements lands here: the other names its table through a `$table` VARIABLE (`categories` or `product_brands`), so it is not a literal this per-table map can key on, and it is counted in the per-directory total above instead. It too carries a `store_id` predicate. 9 -> 10 [2026-11-23, ANA-TOP part 4]: `DimensionPeriodRevenue::forOrders()` resolves every product the orders name in ONE query WITH a store_id predicate, replacing a `Product::find()` per ORDER LINE in eight report branches. That `find()` is why a line naming another tenant's product was attributed by the FOREIGN catalogue's category_id/brand_id -- `Product` registers no StoreScope and is absent from scoped_models. THE UNSCOPED HALF STAYS AT 3. 10 -> 9 [2026-11-22, P1-SEC-69 c after review]: the guard's two ownership limbs became one `exists()` when the product rule became "one canonical id" -- see the per-directory note above. The unscoped half is unchanged at 3, as it was when they arrived. 8 -> 10 total [2026-11-22, P1-SEC-69 c] with CampaignIntentOwnershipGuard's two ownership limbs over the product ids a campaign names. BOTH carry a `store_id` comparison -- built from the store the caller was just authorised for, never from request input -- so THE UNSCOPED HALF STAYS AT 3, which is the assertion that matters. 7 -> 8 total [2026-11-11, P1-SEC-61] with AuctionBidIdentityGuard::logSlugCollision()'s twin lookup, WITH a store_id predicate -- it asks whether the ROUTED store holds its own product under the colliding slug, so THE UNSCOPED HALF STAYS AT 3, which is again the assertion that matters. 1 -> 2 with P1-SEC-04 ModuleStorefrontInputGuard::productOfStoreOrAbsent, WITH a store_id predicate -- the product must be the slug store's own. 5 -> 6 total [2026-10-30, F207 / D-29.2] with ModuleResourceOwnershipGuard:523's existence check; THE UNSCOPED HALF STAYS AT 3, which is the assertion that matters -- the new site names `store_id`. 6 -> 7 [2026-11-01, F242] with TopSellersByRevenue:106's dimension lookup, AGAIN WITH a store_id predicate, so the unscoped half still does not move
            'products' => [27, 3],    // 26 -> 27 [2026-12-13, SUPPORT-004 fourth clause]: `SupportAccessConsole`'s `catalogue` slice, WITH a `store_id` predicate from the grant row, so THE UNSCOPED HALF STAYS AT 3 -- the assertion that matters. See the per-directory note above. PRIOR: [23, 3] -> [26, 3] [2026-12-06, lane p-f-storefront integration, RE-MEASURED on the merged tree, not summed]: THREE more statements from CUST-003's storefront product grid, all naming `store_id` (the storefront resolves its store from the route slug, never from request input), so THE UNSCOPED HALF STAYS AT 3 -- the assertion that matters. PRIOR: 17 -> 19 [2026-12-06, `INV-002`]: `StockHolds::lockedTarget()`'s product read and `StockHoldController::index()`'s name lookup. **THE UNSCOPED HALF STAYS AT 3 and the two statements get there by opposite routes, which is worth reading rather than counting.** The controller's lookup carries `->where('store_id', $storeId)` outright. `lockedTarget()`'s carries NO predicate and must not -- it is the ASK-ABOUT-THE-ROW lookup that distinguishes *"that product is not yours"* from *"there is no such product"*, two opposite facts behind the same 302 -- so it counts as scoped here only because the statement SELECTS `store_id` in order to compare it in PHP, the same heuristic artifact as `ProductComplements::isProductOfStore()` and `AuctionBidIdentityGuard` above. The real control is the comparison on the next line, and `StockHoldLedgerTest::test_another_stores_product_cannot_be_held` turns red when it is deleted. `Product` is `Cachable` AND absent from `scoped_models`, so an Eloquent read would add no tenant predicate of its own and could answer from a cache -- which is why this is raw.   // 13 -> 15 [2026-12-05, lane C-INV]: `WarehouseInventory` and `InventoryQuantities`, both reading `products.product_stock` as the authoritative sellable total rather than storing a second one. BOTH CARRY A `store_id` PREDICATE, so THE UNSCOPED HALF STAYS AT 3 -- which is the assertion that matters.   // 12 -> 13 [2026-11-27, P04-P4-02 / INV-001]: the `products.product_stock` half of `WarehouseInventory::totalFor()`, WITH a `store_id` predicate, so THE UNSCOPED HALF STAYS AT 3 -- which is the assertion that matters. A READ only. `products.product_stock` remains the single authoritative sellable total and the warehouse dimension derives its default warehouse's figure from it rather than storing a second one (ARCH-002). 11 -> 12 [2026-11-26, ORD-008 / GAP-185]: `PackingSlip::productCodes()` reads `products.product_code` (the ProductBarCode module's column, behind `Schema::hasColumn`) for the order's own line items, WITH a `store_id` predicate against the ORDER's store, so THE UNSCOPED HALF STAYS AT 3 -- which is the assertion that matters. 10 -> 11 [2026-11-25, GAP-221 / ANA-002]: `TopSellersByOrderCount:136`'s dimension-by-product lookup, WITH a `store_id` predicate at :137, so THE UNSCOPED HALF STAYS AT 3 -- which is the assertion that matters. Only ONE of that class's two statements lands here: the other names its table through a `$table` VARIABLE (`categories` or `product_brands`), so it is not a literal this per-table map can key on, and it is counted in the per-directory total above instead. It too carries a `store_id` predicate. 9 -> 10 [2026-11-23, ANA-TOP part 4]: `DimensionPeriodRevenue::forOrders()` resolves every product the orders name in ONE query WITH a store_id predicate, replacing a `Product::find()` per ORDER LINE in eight report branches. That `find()` is why a line naming another tenant's product was attributed by the FOREIGN catalogue's category_id/brand_id -- `Product` registers no StoreScope and is absent from scoped_models. THE UNSCOPED HALF STAYS AT 3. 10 -> 9 [2026-11-22, P1-SEC-69 c after review]: the guard's two ownership limbs became one `exists()` when the product rule became "one canonical id" -- see the per-directory note above. The unscoped half is unchanged at 3, as it was when they arrived. 8 -> 10 total [2026-11-22, P1-SEC-69 c] with CampaignIntentOwnershipGuard's two ownership limbs over the product ids a campaign names. BOTH carry a `store_id` comparison -- built from the store the caller was just authorised for, never from request input -- so THE UNSCOPED HALF STAYS AT 3, which is the assertion that matters. 7 -> 8 total [2026-11-11, P1-SEC-61] with AuctionBidIdentityGuard::logSlugCollision()'s twin lookup, WITH a store_id predicate -- it asks whether the ROUTED store holds its own product under the colliding slug, so THE UNSCOPED HALF STAYS AT 3, which is again the assertion that matters. 1 -> 2 with P1-SEC-04 ModuleStorefrontInputGuard::productOfStoreOrAbsent, WITH a store_id predicate -- the product must be the slug store's own. 5 -> 6 total [2026-10-30, F207 / D-29.2] with ModuleResourceOwnershipGuard:523's existence check; THE UNSCOPED HALF STAYS AT 3, which is the assertion that matters -- the new site names `store_id`. 6 -> 7 [2026-11-01, F242] with TopSellersByRevenue:106's dimension lookup, AGAIN WITH a store_id predicate, so the unscoped half still does not move
            /* `reward_club_points`: ADDED 2026-12-06 at the lane p-g-marketing integration, pre-existing
               HEAD drift reconciled to the measured tree -- one store-scoped read, zero unscoped; lane G
               touches no reward-club site. The roster literal had been missing this row. */
            'reward_club_points' => [1, 0],
            /* OPS-001: `sessions`, the row count of the database-backed session store. Not a count
               of people signed in -- a row survives until the framework's own sweep removes it. It
               is here because a sessions table that stops growing is a session store that stopped
               accepting writes, which signs every principal on the platform out. */
            'sessions' => [1, 1],
            'settings' => [44, 10],   /* 43 -> 44 [2026-12-22, R08-3]: `StoreCurrencyChange` reads the store's currency under a lock, scoped. PRIOR: */ /* 44 -> 43 ON 2026-12-07 (integrator consolidated Feature run; CORRECTION, not a code change): the scoped half was one high. 44 was set by static re-measurement before the full Feature suite had ever run on this branch; given `StorefrontDirectoryListing`'s +2 (verified: two literal `DB::table('settings')` reads in source) and a measured final of 43, the pre-StorefrontDirectoryListing history summed to 41, so the `40 -> 42` lane-G reconciliation below over-added one SCOPED read (the source supports 40 -> 41). The UNSCOPED half is 10 and never moved, so NO store-less settings access was added -- the correction is entirely on the benign scoped half. HISTORY KEPT VERBATIM BELOW: 42 -> 44 AND THE UNSCOPED HALF UNMOVED AT 10 [2026-12-06, `P03-MP-01` §8 bullet 8, lane I integration]: `StorefrontDirectoryListing`'s two literal `DB::table('settings')` reads -- `isListed()` PREDICATES on `store_id`, `excludedStoreIds()` SELECTS it -- so both are counted aware and neither reaches the unscoped column. RE-MEASURED on the merged tree, not summed; the write-path tenancy is the ownership predicate in `StorefrontDirectoryListingController`. */ /* 40 -> 42 ON 2026-12-06 AT THE lane p-g-marketing INTEGRATION, pre-existing HEAD drift reconciled to the measured tree: the `all` half was stale by two SCOPED reads (the unscoped half is unchanged at 10, so no store-less settings access was added); lane G touches no settings site. */ /* 24 -> 40 AND THE UNSCOPED HALF 6 -> 10 [2026-12-06, `P01-LEDGER-SEC-32` (c)/(d)]: sixteen statements, from `App\Services\HostControlProof` (the DNS-control challenge), `App\Services\HostClaimRelease` (the operator's release path), `HostClaims::claimWouldBeLive()` and `DomainVerificationController`. THE SPLIT IS THE THING TO READ: twelve name `store_id` -- every read, every insert and the one table-wide listing -- and the four that do not are writes keyed on the PRIMARY KEY of a row the same method has just read under a `store_id` predicate, so the id is a scoped read's return value and not a request value. Each of the four is declared by name with its reason in `ServiceLayerRawQueryInventoryTest::STORE_LESS_BY_DESIGN`; the release delete is store-less BECAUSE `D4` makes forced release operator-only and the gate is identity (`users.type`), checked in the service, in both actions and on the route. Raw rather than Eloquent for the two reasons both services' docblocks give: `Setting` is `Cachable`, so an Eloquent read of a row just written serves the pre-write miss for the rest of the process under `CACHE_STORE=array` -- which here would mean a challenge token that no longer matches the record the merchant was told to publish -- and `Setting`'s `saving` event IS `HostClaims::assertFree()`, the very rule the challenge is a precondition of. */ /* 22 -> 24 AND THE UNSCOPED HALF STAYS AT 6 [2026-12-06, `P01-LEDGER-ORD-09`]: `App\Services\Orders\OrderDocumentToken`'s two statements for the platform signing secret -- the `whereNull('store_id')` read and the insert that writes `store_id => null`. BOTH name `store_id`, so this census counts them aware, and that is accurate rather than flattering here: being PLATFORM-WIDE is the predicate, not the absence of one. It is deliberately not a per-store key -- a per-store secret would mean a credential minted under one slug could not verify under another, and the uris it opens are reached through a store's slug. Raw rather than Eloquent because `Setting` is `Cachable` and an Eloquent read of a row just inserted serves the pre-insert miss for the rest of the process under `CACHE_STORE=array`, which here would mean a second secret per request and every e-mailed link invalid on arrival. */ /* 19 -> 22 AND THE UNSCOPED HALF 5 -> 6 [2026-11-26, OPS-001]: the platform-wide gateway-enablement reader on `/platform/operations`. THREE statements, and the split is the thing to read: TWO carry `store_id` (they `select('name', 'store_id')`, so the string is present and this census counts them as aware -- but they SELECT the column, they do not PREDICATE on it, and they are as platform-wide as the third; the column is selected precisely so the per-store figures can be computed in PHP, which is what the screen shows). The THIRD names it nowhere and is the +1: it counts on/off rows holding a value that is neither `on` nor `off`, a disagreement between the settings WRITER (which stores only those two literals) and most of the product's READERS (which test the row for emptiness and read anything else as switched ON). NONE of the three selects a `value` -- `on`, `off` and the emptiness test are literals in the PREDICATE -- so no credential is read to produce any of it, and `PlatformOperationsMeasurementTest` asserts that against the SQL actually issued rather than against the source. Declared with their reasons in ServiceLayerRawQueryInventoryTest::STORE_LESS_BY_DESIGN. */ /* 19 -> 22 AND THE UNSCOPED HALF 5 -> 6 [2026-11-26, OPS-001]: the platform-wide gateway-enablement reader on `/platform/operations`. THREE statements, and the split is the thing to read: TWO carry `store_id` (they `select('name', 'store_id')`, so the string is present and this census counts them as aware -- but they SELECT the column, they do not PREDICATE on it, and they are as platform-wide as the third; the column is selected precisely so the per-store figures can be computed in PHP, which is what the screen shows). The THIRD names it nowhere and is the +1: it counts on/off rows holding a value that is neither `on` nor `off`, a disagreement between the settings WRITER (which stores only those two literals) and most of the product's READERS (which test the row for emptiness and read anything else as switched ON). NONE of the three selects a `value` -- `on`, `off` and the emptiness test are literals in the PREDICATE -- so no credential is read to produce any of it, and `PlatformOperationsMeasurementTest` asserts that against the SQL actually issued rather than against the source. Declared with their reasons in ServiceLayerRawQueryInventoryTest::STORE_LESS_BY_DESIGN. */
            // 18 -> 19 [GAP-278 / P01-B2]: `OrderCurrencyStamp::configuredSymbolFor()` -- the SYMBOL twin of `configuredCodeFor()` below, same shape and same reason. It reads a NAMED store's `defult_currancy_symbol` then `currency_symbol` with an explicit `store_id` predicate and `orderByDesc('id')` (readers serve the newest duplicate; `settings` has no unique index). Raw and not `GetValueByName` because that helper falls through on a miss to `Utility::Setting()`, which ignores its store id when Auth::check() is true and reads the VIEWER's store -- measured at the checkout: a store with no symbol row served the NEIGHBOUR merchant's symbol to a viewer holding that neighbour's panel session. `symbolFor()` is deliberately NOT routed through it, because five ORDER writers stamp `orders.currency_symbol` from that method. The UNSCOPED half holds at 5. 17 -> 18 [ANA-TOP part 3 AFTER REVIEW]: `OrderCurrencyStamp::configuredCodeFor()` reads a NAMED store's `defult_currancy` then `currency` with an explicit store_id predicate and `orderByDesc('id')` (readers serve the newest duplicate). Raw and not `GetValueByName` for the measured reason the DocumentDirection::ownRow entry below gives -- that helper falls through to `Utility::Setting()`, which ignores its store id when Auth::check() is true and reads the VIEWER's store. The UNSCOPED half holds at 5. 18 -> 17 [ANA-TOP part 3]: the earlier site REMOVED -- `primaryCurrency()` reads through `OrderCurrencyStamp::configuredCodeFor($storeId)`, whose own `Utility::GetValueByName()` carries the `store_id` predicate, so the scoping moved rather than went away and the unscoped half still holds at 5. 17 -> 18 [ANA-TOP]: TopSellersByRevenue::primaryCurrency() read this store's `defult_currancy` with a raw query, WITH a store_id predicate. Its note said the alternative was "a helper that resolves `getCurrentStore()` -- the bug GAP-156 fixed on the customer timeline"; that is only true of a helper called WITHOUT a store id, and passing the reported store's id is the difference. 16 -> 17 with P1-SEC-11 criterion 4's review follow-up (DocumentDirection::ownRow reads the ORDER store's SITE_RTL and invoice_logo rows, WITH a store_id predicate -- see the entry-point note above for why it cannot go through GetValueByName); 15 -> 16 with P1-SEC-11 (OrderController::shippinglabel reads the order store's five address rows, WITH a store_id predicate); earlier: 15 -> 16 with P1-SEC-27 (StoreSettingsAccess::storedRows, WITH a store_id predicate); 16 -> 15 and 9 -> 5 with P1-SEC-29 (HostClaims)
            'shetabit_visits' => [15, 0],   // 16 -> 15 [P05-19]: the operator dashboard's whole-table read is gone (see the entry-point note). It was counted "aware" here while filtering nothing -- LIMIT 1, in the flesh.
            /* NEW [2026-12-19, `SHIP-ZONES`/`P05-19` integration reconciliation, MEASURED on the
               merged tree not summed]. `Api\ShippingZoneApiController` added two literal reads on
               the shipping-zones admin-API door. `shipping_methods` has NO `store_id` column of its
               own (it carries `zone_id` FK to `shipping_zones`), so its ONE read
               (`methodNames()`, `->whereIn('zone_id', $zoneIds)`) is in the unscoped half BY
               SCHEMA, not by omission -- what confines it is the parent chain: `$zoneIds` is plucked
               from `DB::table('shipping_zones')->where('store_id', $storeId)`, so only this store's
               zones' methods are read. The table therefore joins `$notDiscriminated` below (no
               tenant discriminator; confinement is the parent row), exactly as
               `order_billing_details` and `user_coupons` do. */
            'shipping_methods' => [1, 1],
            /* NEW [2026-12-19, `SHIP-ZONES`/`P05-19`]. `shipping_zones` is in no `scoped_models`
               list, so its ONE read (`index()`, `->where('store_id', $storeId)`) names the
               discriminator explicitly and that predicate is the WHOLE tenancy control -- the
               unscoped half is 0. `$storeId` is resolved from the PRINCIPAL by
               `AdminApiStore::forPrincipal()`, never request input. */
            'shipping_zones' => [1, 0],
            'side_menus_option' => [28, 0],
            'store_devices' => [2, 1],
            // 7 -> 10 AND 3 -> 5 ON 2026-11-02, and NOTHING IN app/ MOVED. This is the scanner's
            // own blind spot being closed -- see the OPEN_TABLE_CALL_PATTERN branch in
            // literalTableSites(). Three calls in the tree write `DB::table(` on one line and the
            // table name on the next, all three on this table, and the line-by-line match could
            // not see them. TWO OF THE THREE ARE THE STORE-LESS MONEY READS:
            //     OrderFinancialService.php:289  ->where('id', $financialId)->lockForUpdate()  [store-LESS]
            //     OrderFinancialService.php:402  ->where('id', $financialId)->lockForUpdate()  [store-LESS]
            //     StoreFinanceController.php:545 ->where('store_id', $storeId)                [aware]
            // So the census was under-reporting this money table by exactly the two sites that
            // matter. Found by independent review of the wave-4 change, which re-derived the
            // number instead of accepting it.
            // 10 -> 12 on 2026-11-16 [P4-F124], AND THE UNSCOPED HALF STAYS AT 5.
            // `App\Services\OrderEntitlementReversal` adds the locked read of the order's
            // financial row and the status update that records the reversal of entitlement.
            // BOTH NAME `store_id`, which is the whole point of this row's second number: the
            // table gained two statements and gained no new cross-tenant exposure.
            //
            // The UPDATE names `store_id` even though the SELECT three statements earlier already
            // did. That is not belt-and-braces -- this census flagged it as store-less when it was
            // keyed on `id` alone, exactly as it flags the two OrderFinancialService reads above,
            // and the predicate was added rather than an exception declared.
            // 12 -> 13 [P4-F128, after review]: the entitlement-state re-read in
            // updateFinancialPaymentStatus. The UNSCOPED count stays at 5 -- it names store_id.
            // 13 -> 14 [P5-2]: `Metric::financials()`, scoped at the call site; unscoped half
            // unchanged at 5.
            // 14 -> 16 [P5-10], AND THE UNSCOPED HALF AGAIN STAYS AT 5. The two ledger-coverage
            // counts StoreFinanceController::index() runs for the ANA-006 disclosure: a total
            // over the store's rows and a count of those whose `product_cost` is <= 0. Both
            // carry `->where('store_id', $storeId)`, and `$storeId` is `getCurrentStore()`, not
            // request input -- verified in independent review. They are COUNTS used to qualify
            // a figure, so they read nothing they do not already display: the table they
            // describe is the one rendered three columns away on the same screen.
            // They are raw because `store_order_financials` has NO MODEL, so there is no
            // Eloquent route to it and no global scope that could help -- the predicate written
            // at the call site is the only control that exists, which is this row's whole point.
            // 16 -> 17 [MKT-007]: `RecoveryCandidates::payments()`, the incomplete-payment detector. It
            // reads the LEDGER rather than `orders.payment_status`, because the ledger is where this
            // project's settled payment state lives (`CollectedCustomerPayments` and
            // `FinanceLedgerFigures` both read it) and a recovery list that disagreed with the finance
            // screen about who has paid would be the worst kind of wrong. It carries the predicate on BOTH
            // tables -- `store_order_financials.store_id` AND `orders.store_id` -- because the join does
            // not carry it across and `orders` is not in `scoped_models`. Store-aware, so the second number
            // does not move. The same method's statuses (`unpaid`, `pending`) deliberately exclude
            // `partially_paid`: money arrived, so that is a different conversation.
            // 17 -> 18 on 2026-12-01 [`J39`-b, `wk/money`]: `RefundIntegrityService::
            // amountActuallyPaid()`'s read of the ledger row that bounds a refund by what the
            // customer actually paid -- the owner's ruling "never refund more than the eligible
            // amount actually paid". IT CARRIES `->where('store_id', $storeId)` AND THE SECOND
            // NUMBER DOES NOT MOVE, which is the assertion that matters: `$storeId` is
            // `$order->store_id`, from the order `findOrderInCurrentStore()` has already resolved
            // under `getCurrentStore()`, and never `$request->store_id` -- a predicate built from
            // caller input is not a tenant check and has produced four defects here. Raw for this
            // row's stated reason: the table has no model, so the call-site predicate is the only
            // control that exists.
            /* NEW [2026-12-15, `PRICE-002`'s MARKETS axis]: NINE `store_markets` statements, ALL
               SCOPED -- `MarketDirectory`'s whole surface (`forStore`, `activeForStore`, `knows`,
               `defaultFor`, `create`'s duplicate-handle pre-check and its insert, `update`,
               `makeDefault`'s clear-then-set pair and `delete`). EVERY ONE NAMES `store_id`, which
               is the table's only control: `store_markets` is not in `config/tenancy.php`, so no
               global scope reaches it. The id is always the store resolved from the principal or
               from the route, never a posted one -- `MarketDirectory::knows()` is the predicate the
               merchant and storefront doors both ask before they let a market id near a price, and
               `Price002MarketAxisTest::test_a_market_of_another_store_cannot_price_or_be_pinned`
               drives all four doors plus the reader from the other tenant's side. Raw rather than
               Eloquent for `PriceListDirectory`'s two stated reasons: no model means no stale model
               cache on a table a merchant edits in place, and the tenant predicate is then visible
               at every call site to a census like this one. */
            /* 9 -> 10 on 2026-12-15 [`PRICE-002` review fix]: `belongsTo()`, which asks whether a
               market is THIS STORE'S AT ALL -- withdrawn ones included -- and is the predicate the
               price-list assignment door uses. `knows()` beside it keeps the `is_active` limb and
               stays the PRICING predicate (the reader and a shopper's pin). Both name `store_id`,
               so the unscoped half of this pair is still 0; the relaxation is about `is_active`
               and nothing else, which `Price002PriceListUiTest` drives in both directions. */
            'store_markets' => [10, 0],
            'store_order_financials' => [18, 5],
            // 18 -> 19 AND 17 -> 18 with P1-INV-20: LotteryRefundOwnershipGuard's slug lookup,
            // `DB::table('stores')->where('slug', $slug)->value('id')`.
            //
            // IT HAS NO `store_id` PREDICATE AND MUST NOT HAVE ONE: `stores` IS the tenant table.
            // The slug is CALLER-SUPPLIED and this read only NAMES a store; the authorisation is
            // the comparison of the resolved id against the signed-in customer's own `store_id`
            // four lines later, which is what makes the slug not a tenant check. That comparison
            // is pinned in OwnedPathRawQueryInventoryTest, where the file is classified
            // 'comparison'.
            //
            // Note the shape of this row generally: 18 of 19 `stores` sites are 'unscoped' for the
            // same structural reason, which is why a rising count on THIS table is not by itself a
            // finding -- the per-site classification is.
            // [23, 22] -> [24, 23] on 2026-11-10 (P0): UserDeletionSafety's store-ownership count,
            // `DB::table('stores')->where('created_by', $user->id)->count()`. It is the ONE of the
            // guard's two entry points with a literal table name, which is why `app` moved by 2
            // above and this row by 1. Unscoped on purpose -- it must see every store the user
            // owns, because one it misses is one the delete destroys.
            // BOTH NEW WITH P5-2 AND BOTH SCOPED, which is what the 0 says. `Metric::
            // transactions()` and `Metric::wallets()` are the movement-record and running-balance
            // halves of the metric layer; §6's net receipts and §7's wallet drift check are built
            // on them. Neither table is in `scoped_models` either, so the predicate at the call
            // site is the only one there is.
            'store_wallet_transactions' => [1, 0],
            // 1 -> 2 WITH GAP-222, AND STILL 0 UNSCOPED. `WalletEntitlementFigure::siblings()`
            // reads the four wallet columns beside `available_balance` for the /finance card, with
            // `where('store_wallets.store_id', $storeId)` -- the store id the handler already
            // resolved, never a request value. It is a raw SELECT only because the four SUM()
            // aliases have to be spelled, and it is a READ: no wallet figure writes anything.
            'store_wallets' => [2, 0],
            /* 26 -> 28, UNSCOPED 25 -> 27 [2026-12-02, owner ruling `J45`]: ONE more, and it is
               the same existence question as `plans` above. The operator's announcement-audience
               form takes a store number, and this asks whether any store carries it so the
               operator is told at the form rather than discovering that nobody saw the notice. A
               predicate would compare the column with itself, exactly as the P1-SEC-69 pair below
               records; what makes it safe is that it returns a boolean to a `PlatformOperatorOnly`
               screen and that the READ side, not this, decides who an announcement reaches. */
            /* 33 -> 34 and the unscoped half 32 -> 33 [2026-12-06, `MKT-003`, lane G]:
               `BogoRule::standsDownFor()` reads the store's `created_by` by `id`, the first step of
               the ownership chain that decides whether the vendored pricing engine is the authority
               for it. UNSCOPED BY DESIGN like every other entry in this row: the row IS the store,
               so a `store_id` predicate would compare the column with itself. The id is the one the
               handler already resolved from the authenticated principal, never request input --
               `BogoPromotionController::resolveStore()` takes it from
               `OperatorStoreSelection::reportStoreId()`, and the two basket readers take it from
               the store the slug resolved. */
            'stores' => [39, 38],    /* 37 -> 38 unscoped [2026-12-22, R08-3]: `StoreCurrencyChange::apply()` locks the store row it was handed; the row IS the store. PRIOR: */ /* 37 -> 38 and the unscoped half 36 -> 37 [2026-12-13, `MKT-005`/`ORD-008`, lane m-parity]: `AdminApiStore::forPrincipal()`'s ownership read, the one the three new `api/admin` doors resolve their store through. UNSCOPED BY DESIGN like every entry in this row -- the row IS the store, so a `store_id` predicate would compare the column with itself. What makes it safe is the predicate it DOES carry: `created_by` from `UserPolicy::merchantTenantRoot()`, never from the request, so a caller-sent `store_id` is INTERSECTED with the principal's own stores and can only select among them. The operator resolves nothing here at all unless they name a store. */    /* 36 -> 37 and the unscoped half 35 -> 36 [2026-12-06, `INV-002`, lane B's merge]: `StockHoldApiController`'s own `stores` read. UNSCOPED BY DESIGN like every entry in this row -- the row IS the store, so a `store_id` predicate would compare the column with itself. */    /* LANE M, 2026-12-06: 34 -> 35 and the unscoped half 33 -> 34 [2026-12-06, `P01-LEDGER-ORD-09` residual]: `StampOrderDocumentCredentialOnMail::storeOwnsOrder()`'s lookup of the store the emailed URL's SLUG names, before it will mint an order-document credential for a link in an outbound mail. UNSCOPED BY DESIGN, like every entry in this row: the row IS the store, so a `store_id` predicate would compare the column with itself. What makes it safe is what the value is then USED FOR -- it is the predicate of the `exists()` on the orders table the URL's path names, so a credential is minted only for an order that store owns; the id in the URL is never trusted on its own, which matters because the two orders tables have independent id spaces and a vendored module mails an auction order's id into the core order route. // 33 -> 34 and the unscoped half 32 -> 33 [2026-12-06, `P01-B1`/`P01-B2`]: `ModuleStorefrontInputGuard::orderReview()`'s slug lookup, which DERIVES the tenant for `orderreview.store` -- the handler took it from `$request->store_id` instead, so an anonymous caller planted a review row on any merchant's screen. UNSCOPED BY DESIGN, like every other entry in this row: the row IS the store, so a `store_id` predicate would compare the column with itself. What makes it safe is that the value is then WRITTEN OVER the body's `store_id` rather than compared with it -- a comparison would have left the handler's own `?? 0` default in place when the body sends none, orphaning the row in store 0, which is its own measured test case. // 31 -> 33 and the unscoped half 30 -> 32 [2026-12-04, `P04-CH-01`]: `MerchantChannelAccess`'s two `stores` reads -- the principal's OWNED SET by `created_by` (from `creatorId()`, with the tenant root required to be a type-`admin` row per P1-SEC-67b) and the existence check on an operator's `current_store` pointer. UNSCOPED BY DESIGN, like every other entry in this row: the row IS the store, so a `store_id` predicate would compare the column with itself. What makes them safe is the comparison that follows -- the `created_by` value comes from the authenticated principal's own `creatorId()`, never from the request, and the pointer is used only to CHOOSE WITHIN the owned set, never to widen it. `users.type` is read separately (that row moves too) precisely so a self-demoted merchant cannot resolve the operator's stores. // 29 -> 31 and the unscoped half 28 -> 30 [2026-12-03, P1-SEC-97/99]: ModuleAdministrativeRouteGuard's two `stores` reads BY SLUG -- the stored-slug SHAPE check and the `tenant-store-slug:` ownership read. Unscoped BY DESIGN: the row IS the store. See OwnedPathRawQueryInventoryTest's 47 -> 49 note. // P1-SEC-10 (DeliverySyriaCredential: stores created by a matched owner), P1-SEC-04 (Duo setting rule) and the P0 deletion guard; the Zid controller's own stores read is gone. 24 -> 26, AND THE UNSCOPED HALF 23 -> 25 [2026-11-22, P1-SEC-69 b and c]: the two ownership reads that fetch the `created_by` of the store a caller NAMED, so that it can be compared with their merchant tenant root and the request refused -- ModuleAdministrativeRouteGuard's `tenant-store:` rule and CampaignIntentOwnershipGuard. Neither can carry a `store_id` predicate, because the row IS the store; a predicate would compare the column with itself. The thing that makes them safe is not a predicate but the comparison that follows, and the value compared against comes from UserPolicy::merchantTenantRoot(), never from the request. This is the one direction this ratchet is designed to make somebody read, so it is spelled out rather than absorbed. */ // 31 -> 33 and the unscoped half 30 -> 32 [2026-12-04, `P04-CH-01`]: `MerchantChannelAccess`'s two `stores` reads -- the principal's OWNED SET by `created_by` (from `creatorId()`, with the tenant root required to be a type-`admin` row per P1-SEC-67b) and the existence check on an operator's `current_store` pointer. UNSCOPED BY DESIGN, like every other entry in this row: the row IS the store, so a `store_id` predicate would compare the column with itself. What makes them safe is the comparison that follows -- the `created_by` value comes from the authenticated principal's own `creatorId()`, never from the request, and the pointer is used only to CHOOSE WITHIN the owned set, never to widen it. `users.type` is read separately (that row moves too) precisely so a self-demoted merchant cannot resolve the operator's stores. // 29 -> 31 and the unscoped half 28 -> 30 [2026-12-03, P1-SEC-97/99]: ModuleAdministrativeRouteGuard's two `stores` reads BY SLUG -- the stored-slug SHAPE check and the `tenant-store-slug:` ownership read. Unscoped BY DESIGN: the row IS the store. See OwnedPathRawQueryInventoryTest's 47 -> 49 note. // P1-SEC-10 (DeliverySyriaCredential: stores created by a matched owner), P1-SEC-04 (Duo setting rule) and the P0 deletion guard; the Zid controller's own stores read is gone. 24 -> 26, AND THE UNSCOPED HALF 23 -> 25 [2026-11-22, P1-SEC-69 b and c]: the two ownership reads that fetch the `created_by` of the store a caller NAMED, so that it can be compared with their merchant tenant root and the request refused -- ModuleAdministrativeRouteGuard's `tenant-store:` rule and CampaignIntentOwnershipGuard. Neither can carry a `store_id` predicate, because the row IS the store; a predicate would compare the column with itself. The thing that makes them safe is not a predicate but the comparison that follows, and the value compared against comes from UserPolicy::merchantTenantRoot(), never from the request. This is the one direction this ratchet is designed to make somebody read, so it is spelled out rather than absorbed.
                                     // 20 -> 23 and 20 -> 22 with ModuleStorefrontInputGuard: two slug resolutions (no store_id to predicate on yet) and the thread read's by-id lookup, whose statement names `store_id` because the id comes from the body and is compared, not trusted
            // [1, 0], DOWN FROM [2, 0]. The remaining raw statement is the READ at
            // Api/DashboardController::extractSocialMediaLinks(), which constrains store_id,
            // theme_id AND name. The raw WRITE is gone -- see the note on the per-directory total.
            /* NEW ON 2026-12-05 with `SUPPORT-001`'s SLA state (lane B), and it is UNSCOPED ON
               PURPOSE -- the one entry in this list whose reason is partly about LEGACY DATA
               rather than only about the caller. `SupportTicketAssignments::firstMerchantResponseAt()`
               reads a ticket's replies to find when the merchant first answered. Two reasons it
               names no `store_id`:

                 1. THE CALLER HAS ALREADY CONFINED THE TICKET.
                    `SupportTicketController` resolves it through
                    `confineToTenant(SupportTicket::query(), $storeIds)->find($id)` and refuses on
                    null, so the id reaching the service is the principal's own. Ratcheted by
                    `ServiceLayerRawQueryInventoryTest::test_every_support_assignment_caller_confines_the_ticket_first`.
                 2. `support_conversions.store_id` IS NOT RELIABLE ON OLD ROWS. Before
                    `conversion_store()` was fixed it held the ACTOR's store -- null for an
                    unresolved staff member, 1 for the operator -- so predicating on it would
                    silently DROP legacy replies and report an SLA breach against a merchant who
                    did answer. The service's own docblock carries that measurement.

               It selects `sender` and `created_at` only: no message body, no customer, no money. */
            /* `subscription_cancellations` IS NEW ON 2026-12-06 [lane P-H-SAAS, `SAAS-002`], AND
               IT HAS NO `store_id` COLUMN AT ALL -- which is why it is absent from the premise map
               below while `plan_invoices` and `plan_orders` are in it, and why [4, 4] is the only
               possible reading. A cancellation is a decision an ACCOUNT takes about its own
               subscription, so the row is keyed on `user_id` with `cancelled_by` recorded
               separately (a staff member may take the decision for the account, and the two are
               different facts). The four statements in
               `App\Support\Saas\SubscriptionCancellations`, read in the file rather than inferred
               from their names: `current()` and `historyFor()` each carry
               `->where('user_id', $id)`; `cancel()`'s INSERT writes `user_id` from
               `$owner->getKey()`; and `resume()`'s UPDATE is keyed on `id` -- the primary key of
               the row `current($owner->getKey())` has just returned, so it inherits that method's
               owner predicate -- plus `whereNull('resumed_at')`, which is the control that stops a
               second withdrawal rewriting a settled decision. Every caller takes the owner id from
               a `User` object, never from request input. */
            'subscription_cancellations' => [4, 4],
            'support_conversions' => [1, 1],
            'theme_customizes' => [1, 0],
            /* NEW ON 2026-12-02 with the referral remediation's payout sum, which is what makes
               the negative-balance clamp measure a balance payouts actually reduce. Scoped. */
            // 1 -> 2 on 2026-12-17 [GAP-1143]: the payout guard's pending-status read. The
            // second element is UNCHANGED at 0 -- the new statement carries a `store_id`
            // predicate -- which is the only half of this pair that can indicate a defect.
            'transaction_orders' => [2, 0],
            /* NEW ON 2026-12-06 WITH `P04-P2-02`, AND 8 OF ITS 9 SITES NAME NO `store_id` --
               WHICH IS STRUCTURAL AND NOT AN EXPOSURE. **`user_coupons` HAS NO `store_id` COLUMN**,
               read in `2023_12_29_100550_create_user_coupons_table.php`: the table carries
               `user_id`, `coupon_id`, `amount`, `order_id`, `date_used` and timestamps, so there is
               no predicate to write and the one site that counts as scoped gets there by JOINING
               `orders` to borrow `orders.store_id`. The sibling assertion below therefore does not
               list this table either.

               THE NINE: four in `CouponRedemptionGuard` (the total count, the per-user count by
               customer id, the narrowed `lockForUpdate()` and the e-mail join) and five in the
               operator report command. Every one of the guard's four is keyed on a `coupon_id`
               resolved one statement earlier WITH `->where('store_id', $store->id)` -- parent
               confinement, the only form available on a table with no discriminator. An independent
               review traced all twelve call sites and found none that derives the store from
               request input; it is recorded in the per-directory note above, together with the one
               defect it DID find in the e-mail join (it counted join rows, not redemptions) and the
               commit that fixed it. */
            'user_coupons' => [9, 8],
            'user_email_templates' => [1, 1], // P1-SEC-04: ModuleAdministrativeRouteGuard::ownsEmailTemplate (the row named in the body)
            // [6, 6], UP FROM [5, 5], WITH P1-SEC-67b: StoreScope::rootIsAMerchant() reads `users.type` of the principal's own tenant root. No `store_id`
            // exists to predicate on (`users` carries none and is not scoped), and the value is one column of one row the principal already resolves
            // through `creatorId()` -- it carries no tenant data out of the scope.
            /* 7 -> 8 [2026-12-02, owner ruling `I10`/`I19`]: `DocumentationEditorialAccess::all()`
               resolves the NAMES of delegated documentation reviewers in ONE query rather than a
               `User::find()` per row, which would be this screen's N+1. `users` has no `store_id`
               -- the paragraph above this array says so and says why counting it as exposure would
               inflate the finding -- and the query is narrowed by `whereIn('id', ...)` to ids that
               are already in `documentation_reviewers`, a table only the platform operator can
               write. It returns `name` keyed by id and nothing else, to an operator-only screen. */
            /* 9 -> 10 and the unscoped half 9 -> 10 [2026-12-06, `MKT-003`, lane G]:
               `BogoRule::standsDownFor()` reads one owner's `plan_id` by `id`. There is no
               `store_id` column on `users` at all, so this cannot be scoped and the table is
               already in this file's not-discriminated set. The id comes from the `stores` row read
               one statement earlier, not from the request. */
            'users' => [12, 12],     /* 11 -> 12 [2026-12-22, P1-SEC-103]: `InstallerDoorGuard` asks whether there is any account at all; an account has no store. PRIOR: 11 */    // 10 -> 11 [2026-12-22, R08-7]: `StorageUsage` locks the account whose bytes it counts; `users` has no `store_id`. PRIOR: 8 -> 9, unscoped half 8 -> 9 [2026-12-04, `P04-CH-01`]: `MerchantChannelAccess::rootIsAMerchant()` reads one `users.type` by id. There is no `store_id` column on `users` at all, so this cannot be scoped and the table is already in this file's not-discriminated set. It exists BECAUSE of P1-SEC-67b: `creatorId()` returns `created_by` for a non-admin type, every merchant has `created_by = 1`, and a merchant can demote their own type through the product -- so without this read the owned-set query would answer the OPERATOR's stores for a demoted principal. `UserPolicy::tenantRootIsAMerchant()` and `StoreScope::rootIsAMerchant()` ask the same question for the same reason.
            /* ---------------------------------------------------------------------------------
               NEW ON 2026-11-26 [PRICE-006, the integration reconciliation], AND UNSCOPED BY
               DESIGN -- the same shape as `auction_product_bids` at the top of this map, and for
               the same reason: a guard or an explanation that reads NARROWER than the engine it
               describes disagrees with the engine.

               `PriceExplanation::matchedTier()` reads `where('product_id', $product->id)` with no
               store predicate. The engine whose number it must reconcile against,
               `WholesaleProduct::Wholesale_Product_price()`, reads
               `WholesaleProduct::where('product_id', $product->id)->get()` -- also with none, and
               nothing adds one for it either: the model is a PACKAGE model, so it is absent from
               `config/tenancy.php`'s `scoped_models` and `StoreScope` short-circuits for it. The
               one property `PriceExplanation` exists to guarantee is that its components sum to the
               price the engine CHARGES, and a tier the engine uses but the explanation filtered out
               would break exactly that -- it would show a merchant a breakdown that is a lie, which
               the class's own docblock names as worse than showing none.

               `wholesale_products` DOES carry a `store_id` column
               (WholesaleProduct/..._create_wholesale_products_table.php, nullable), so this row
               belongs in the unscoped population and listing it is the accurate answer rather than
               an exemption.

               WHAT MAKES IT SAFE IS THE DOOR, NOT THE PREDICATE, and the class says so in terms:
               "IT AUTHORISES NOTHING ... every caller must authorise the target itself". The one
               caller is `ProductController::price_explanation()`, which is operator-first gated on
               `Manage Products`, refuses any product whose `store_id` is not the caller's own
               `getCurrentStore()`, and refuses a variant that is not the product's. A tier row is
               keyed on `product_id` and a product belongs to exactly one store, so the rows this
               read returns are the rows of a product the caller has already been found to own.

               THE RESIDUAL IS THE ENGINE'S, AND IT IS RECORDED RATHER THAN ABSORBED: a tier row
               written against another store's `product_id` would be read here -- and would be
               CHARGED by the engine, not merely explained. Mirroring the engine is what keeps the
               explanation true about the charge; narrowing this read would hide the discrepancy
               instead of fixing it. Whether that write is reachable is the vendored module's
               question, not this census's. */
            'wholesale_products' => [1, 1],
            'zid_events' => [2, 2],
            'zid_orders' => [11, 9],   // 11 -> 9 with P1-SEC-10: the lookup and the local status write now carry the authenticated stores
            'zid_stores' => [7, 2],
        ], $actual, 'The per-table raw-query inventory changed. If a `no-store_id` count went UP, '
            . 'a raw cross-tenant query was added where no global scope can reach it.');

        // 133, DOWN FROM 135, AND 65, DOWN FROM 66 -- the two notify_user deletions above,
        // flowing through both totals. Both were attributable to a literal table name
        // (notify_users) so both come off the first sum; only one of them lacked a store_id
        // predicate, so the second sum moves by one.
        //
        // AND THE MESSAGE BELOW IS CORRECTED WHILE IT IS BEING TOUCHED, which is a separate
        // thing from this delta and is called out so the two are not confused. It read '135
        // literal-table sites of the 155 entry points; the other 20 build their table name from
        // a variable'. 155 and 20 were already stale before P01-SEC-14: the four variable-table
        // sites added since (BulkDeleteTenantGuard.php:431, :454, :469 and
        // OrderDocumentAccessGuard.php:319) are all `DB::table($variable)`, so they raised the
        // unattributable count 20 -> 24 and the entry-point total with it, and the prose was
        // never flowed through. Re-measured rather than arithmetic: 160 entry-point lines, 133
        // literal-table lines, 27 entry-point lines that are not a literal `DB::table('x')`.
        //
        // 24 -> 25 with P1-INV-14: ModuleOrderMutationGuard.php's read is
        // `DB::table($target['table'])`, the table resolved per uri from the guard's TARGETS map,
        // so it is a fifth variable-table site and the PER-TABLE breakdown below is correctly
        // unchanged by it -- LIMIT 2 in this class's docblock. Its own controls are asserted in
        // tests/Feature/Tenancy/OwnedPathRawQueryInventoryTest.
        //
        // The 27 are DashboardController.php:3302, :3374, :3468, :3564, :3665,
        // StoreFinanceController.php:302, BulkDeleteTenantGuard.php:431, :454, :469,
        // OrderDocumentAccessGuard.php:319, ComparesRowOwnership.php x3 (readRowStore plus the
        // two limbs of the set predicate), Customer.php:150,
        // Product.php:97,
        // ProductAttribute.php:48, Tag.php:47, User.php:163, Utility.php:3171, :3173, :3196,
        // :3198, :3212, :3214, OrderFinancialService.php:289, :402 and
        // packages/workdo/Marketing/src/app/Models/Storefield.php:36.
        // 133 -> 136 and 65 -> 68 with P1-INV-20: the `stores` slug lookup and the TWO
        // `email_templates` sites, all naming their table literally. The guard's fourth new site,
        // `$ownedByCaller`, uses `DB::table(self::TABLE)` and so falls into the variable-table
        // population -- 27 -> 28 -- which is why these counts move by three and the entry-point
        // total above moves by four.
        // 136 -> 138 and 68 -> 69 with P1-INV-19: both new sites name their table literally, and
        // only one of the two counts as unscoped -- see the `products` note above for why that
        // asymmetry is an artifact of the heuristic and not a difference in the code.
        // 138 -> 139 and 69 -> 70 with P1-INV-21: the `lottery_settings` read names its table
        // literally and carries no store_id predicate, for the reason in its row above.
        // 139 -> 140 with P1-ORD-07's review fix: the `orders` FOR UPDATE read names its table literally
        // and carries store_id + customer_id, so the unscoped sum below does not move.
        // 140 -> 141 with P1-SEC-27: StoreSettingsAccess::storedRows(), a `settings` read WITH a store_id predicate, so the
        // unscoped sum below does not move.
        // 141 -> 140 and 70 -> 66 with P1-SEC-29: four unscoped `settings` host lookups out, three store-aware reads in (HostClaims).
        // 140 -> 147 with the seven sites of P1-SEC-10/11/04/12 (all name their table literally); the unscoped sum below moves by their no-store_id
        // count: campaigns, helpdesk_tickets, email_templates, user_email_templates, order_refunds, stores x2 added; zid_orders 11 -> 9.
        // 147 -> 152 with the five ModuleStorefrontInputGuard sites (all name their table literally); 152 -> 153 with sameShopperInStore
        // 153 -> 156 with the three D13 category-delete product counts, which all name `products` literally
        // 156 -> 157 with the API child-category guard, which names `categories` literally
        // 157 -> 158 with the D3 duplicate-refund check, which names `order_refunds` literally
        // 158 -> 159 with P1-SEC-11 criterion 4's review follow-up (DocumentDirection::ownRow, which names
        // `settings` literally and carries a store_id predicate, so the unscoped sum below does not move).
        // 159 -> 160 with P1-ORD-02 criterion 2's pending-balance lookup, which names
        // `order_partial_payments` literally and carries a store_id predicate, so the unscoped sum
        // below does not move.
        // 160 -> 162 with the two CodCollectionService sites (owner decision 2026-10-24). Both name
        // `cod_collection_events` literally and both carry a store_id predicate, so the unscoped
        // sum below does not move. They are literals rather than `self::TABLE` precisely so this
        // assertion and the map above can see them -- see the row's own note.
        // 162 -> 163 with the Stage 1 token inventory report's `personal_access_tokens` read. It
        // names the table literally, so it is attributable here; the unattributable remainder is
        // unchanged at 28 (191 - 163).
        // 163 -> 164 [2026-10-30] with F207 / D-29.2's `products` existence check at
        // ModuleResourceOwnershipGuard:523, the ONLY one of that delta's six new raw sites that
        // names its table literally. THE UNATTRIBUTABLE REMAINDER THEREFORE RISES 28 -> 35, and
        // that is not drift to be smoothed over: the other five sites genuinely cannot be
        // attributed to a table by reading one line. F216's four GatewayReference statements name
        // `self::TABLE` because the table name belongs to the service that owns it, and F217's
        // exposure census takes `$table` as a loop variable precisely because its job is to walk
        // several tables. Both are the right code and the wrong shape for this scanner, which is
        // LIMIT 2 in this class's docblock rather than a new weakness. What covers them instead is
        // direct: GatewayReferenceIdempotencyTest drives tenant isolation on the service, and the
        // per-directory assertion above counts all six.
        // 170 -> 171 on 2026-11-10 [P0]: the user-deletion guard's store-ownership count,
        // `DB::table('stores')->where('created_by', $user->id)`. One of the guard's two entry
        // points; the other names its table through a loop variable over two const arrays and so
        // joins the unattributable remainder (49 -> 50), for the same reason F217's exposure
        // census does.
        // 171 -> 172 [2026-11-11, P1-SEC-61]: AuctionBidIdentityGuard::logSlugCollision()'s twin
        // lookup names `products` as a literal, so it is attributable and lands in the per-table
        // count rather than the remainder. 172 literal-table sites of the 222 entry points.
        // 171, DOWN FROM 172: same single removed raw write.
        /* 171 -> 173: P4-F132's customers predicate and P4-F131's orders probe. */
        /* 173 -> 175 [P4-F124]: OrderEntitlementReversal's two `store_order_financials`
           statements. Both name `store_id`, so the companion unscoped total below does not move --
           which is the assertion that would have caught a cross-tenant addition. */
        /* 175 -> 176 [P4-F128]: the audit-row read of `orders` in
           StoreFinanceController::updateFinancialPaymentStatus. Scoped by `store_id`, so again the
           companion unscoped total does not move. It moved on the first draft, which is how the
           missing predicate was found. */
        /* 176 -> 177 [P4-F128, after review]: the entitlement-state re-read. Scoped, so the
           companion unscoped total below again does not move. */
        /* 177 -> 181 [2026-11-17, P5-2]: the four `App\Support\Metrics\Metric` table accessors.
           All four spell their table as a quoted LITERAL, so unlike `StockMovement::TABLE` or
           `TopSellersByRevenue`'s `DB::table($table)` every one of them lands in this per-table
           census rather than the unattributable remainder -- which is the point of spelling them
           that way. All four name `store_id`, so the companion unscoped total below does NOT
           move. */
        /* 181 -> 183 [2026-11-17, P5-10]: the two `store_order_financials` ledger-coverage counts
           in StoreFinanceController::index(). Both spell the table as a quoted literal and both
           name `store_id`, so they land in this per-table census and the companion unscoped total
           below does NOT move. Classified in full on the per-table row above. */
        /* 183 -> 184 [P5-16]: `LedgerCoverage::forStore()` spells `orders` as a quoted literal and names
           `store_id`, so it lands in this per-table census (the `orders` row above, 6 -> 7) and the
           companion unscoped total below does NOT move. */
        /* 184 -> 185 [P1-SEC-67b]: `StoreScope::rootIsAMerchant()`'s read of `users.type`. It spells the table as a quoted literal, so it lands in this
           per-table census (the `users` row above, 5 -> 6). It names no `store_id` -- `users` has none -- so the companion UNSCOPED total below DOES move,
           82 -> 83, and the argument for that is written beside it. */
        /* 185 -> 186 [P5-5]: `CouponRedemptionCoverage::forStore()` spells `orders` as a quoted literal and
           names `store_id`, so it lands in this per-table census (the `orders` row above, 7 -> 8) and the
           companion unscoped total below does NOT move. Its `leftJoin` target `order_coupon_details` has no
           `store_id` column at all, which is why that side carries no predicate -- see the `orders` row. */
        /* 186 -> 187 [GAP-222]: the same single `store_wallets` SELECT as the per-directory note above --
           attributable to its table, so it lands here, and scoped, so the unscoped total does not move. */
        /* 187 -> 188 [MKT-007]: `RecoveryCandidates::payments()`, a quoted-literal table, scoped on both
           sides of its join. The trail line was missing here as it was above; the figure had moved. */
        /* 188 -> 187 [P05-19]: the operator dashboard's whole-table read of `shetabit_visits`, REMOVED
           (that table's row above, 16 -> 15). It was counted as scoped, so the unscoped total below does
           not move -- and that is the point recorded on the per-directory note: it filtered nothing. */
        /* 187 -> 191 [2026-11-22, P1-SEC-69 b and c]: the four ownership reads recorded on the
           per-directory note and on the `products` and `stores` rows above. All four name their
           table as a plain literal, so all four are attributable and land here. */
        /* 191 -> 190 [P1-SEC-69 c after review]: the same one site. */
        /* 190 -> 191 [2026-11-22, P1-SEC-86]: CampaignsCostOwnershipGuard's `cost_setting` count,
           a plain literal and so attributable. THE UNSCOPED SUM BELOW MOVES TOO, 85 -> 86, and
           that is the honest reading rather than an escape: the table has no `store_id` column for
           a statement to carry. See its row above for why the control is the comparison that
           follows the count. */
        // 191 -> 193 [GAP-156]: the same two `orders` sites as the row above. This total counts
        // sites reached by a LITERAL table name, so it moves with them; the unscoped total below
        // does not, which is the pair of numbers worth reading together.
        // 193 -> 194 [ANA-TOP]: the same `settings` site as the row above.
        // 194 -> 193 [ANA-TOP part 3]: and removed again with it.
        // 193 -> 194 [part 3 after review]: and back, in OrderCurrencyStamp. Same table, same
        // predicate, different file; see the note above the per-directory assertion.
        // 194 -> 195 [ANA-TOP part 4]: the `DimensionPeriodRevenue` products read, scoped.
        // 195 -> 196 [2026-11-25, GAP-221 / ANA-002]: `TopSellersByOrderCount`'s products read,
        // also scoped -- the per-table note beside `products` above carries the reasoning. The
        // UNSCOPED sum below does not move, which is the half that matters.
        // 196 -> 197 [2026-11-25, GAP-140]: the refund door's in-transaction `orders` re-read,
        // also scoped, and the unscoped sum again does not move.
        // 197 -> 198 [2026-11-26, GAP-140 / P4-F086]: `RefundPolicy::allows()` on
        // `order_refund_settings`, a table new to this map. Also scoped -- its row is [1, 0] -- so
        // the unscoped sum does not move for a third time, which is the half that matters.
        // 198 -> 199 [2026-11-26, GAP-278 / P01-B2]: `OrderCurrencyStamp::configuredSymbolFor()`'s
        // `settings` read -- the SYMBOL twin of the `configuredCodeFor()` site two entries up, same
        // table and same explicit `store_id` predicate, which is why the UNSCOPED sum below does
        // not move. The `settings` row above carries the measured reason.
        // 197 -> 199 [2026-11-26, ORD-008 / GAP-185]: `PackingSlip`'s `products.product_code` and
        // `product_variants.sku` reads for the picking and packing list, BOTH scoped to the ORDER's
        // store, so the UNSCOPED sum below again does not move. `product_variants` is a new table
        // in this map and arrives with an unscoped half of 0 -- see its per-table note, which
        // records that it arrives scoped because this census refused the first version of the read.
        // 201 -> 216 [2026-11-26, OPS-001]: the fifteen raw statements of
        // `app/Services/SaasOperationsProbe.php`, all fifteen of them attributable because every
        // table is named as a quoted LITERAL -- which is half of why they are written that way, and
        // is recorded in the probe's own docblock. Four of the tables are new to this map (`jobs`,
        // `failed_jobs`, `cache`, `sessions`) and have no `store_id` column to scope by; `settings`
        // and `otp_integrations` already had rows and gained three and two. Their notes above carry
        // the argument.
        // 216 -> 217 [2026-11-26, PRICE-006, the integration reconciliation]: the one
        // `wholesale_products` site, attributable because its table is a quoted LITERAL. The other
        // FIVE statements that arrived with it are NOT here -- `ReturnInspection`'s three name
        // `order_return_inspections` through a class constant and `ModuleTrust`'s two name
        // `module_review_records` through `self::TABLE`, so all five join the unattributable
        // remainder for the reason LIMIT 2 in this class's docblock gives. The per-directory total
        // above moved by six; this one moves by one, and the difference is that remainder.
        // 217 -> 224 [2026-11-27, P04-P4-02]: the TWO literal-table statements of
        // `WarehouseInventory::totalFor()` (`products`, `product_variants`). The other SEVENTEEN
        // that arrived with them name `warehouses` and `product_warehouse_stock` through class
        // constants, so they join the unattributable remainder for the same reason
        // `ReturnInspection`'s three and `ModuleTrust`'s two did. The per-directory total above
        // moved by nineteen; this one moves by two, and the difference is that remainder.
        // 224 -> 225 [2026-11-29, `J20` / `GAP-257`]: the `orders` read in
        // `OrderFinancialService::markFinancialAsPaid()`, which names its table as a literal and so
        // IS attributable -- it lands in the `orders` row above (11 -> 12) with that row's unscoped
        // count unchanged at 1, because the statement carries `->where('store_id', ...)`.
        // 227 -> 228 [2026-12-01, `J39`-b]: the `store_order_financials` read in
        // `RefundIntegrityService::amountActuallyPaid()`, which names its table as a LITERAL and
        // so IS attributable -- it lands in the `store_order_financials` row above (17 -> 18) with
        // that row's unscoped count unchanged at 5, because the statement carries
        // `->where('store_id', $storeId)` taken from the order, not from request input.
        // 228 -> 233 [2026-12-01, OPS-001 / `GAP-368`]: the FIVE literal-table reads of
        // `platform_integration_failures` in `SaasOperationsProbe::integrationFailures()`, which
        // land in the new per-table row above. The sixth statement of that slice is the WRITER and
        // names its table through `self::TABLE`, so it joins the unattributable remainder for the
        // same reason `GatewayReference`'s and `StockMovement`'s statements do -- and what covers
        // it instead is direct: `IntegrationFailureRecordTest` drives the write through the real
        // funnel, including the case where the table does not exist.
        // 234 -> 239 on 2026-12-02 with `J37`: four referral sites attributable to
        // `affiliate_settings`/`affiliate_transactions` plus the `orders` store-derivation read.
        // All five name their table by a literal, so unlike `GatewayReference`'s and
        // `StockMovement`'s `self::TABLE` statements none of them joins the unattributable
        // remainder, and this subtotal moves by the same five as the overall total.
        /* 234 -> 237 [2026-12-02]: the THREE of the nineteen that name their table with a
           LITERAL and so reach this map at all -- `plans` (1), `stores` (+1) and `users` (+1).
           The other sixteen address their table through a `self::TABLE` constant, so they are
           unattributable to a literal and are counted by the entry-point total above and not here.
           That asymmetry is this map's own, recorded for `ModuleTrust`'s pair at PRICE-006; it is
           why the two figures move by different amounts in one change, which would otherwise look
           like one of them being wrong. */
                // 242 -> 244 on 2026-12-02 at integration: the two new `order_refunds` reads, both naming
        // their table by a literal, so both reach this attributable subtotal as well as the overall
        // total. The other nine of the eleven address their table through a constant.
        // 247 -> 248 on 2026-12-02 [`PRD-005` / `GAP-184`]: the one new `bundle_products` site,
        // which names its table by a literal and so reaches this attributable subtotal too.
        // 249 -> 250 on 2026-12-03 [`GAP-143` (a)]: the one new `orders` site in
        // `HistoricalTaxOverchargeReport::forStore()`, which names its table by a literal and so
        // reaches this attributable subtotal too. Its `store_id` predicate is at the call site,
        // so the unscoped half of the `orders` row above does NOT move.
        // 250 -> 252 on 2026-12-03 [P1-SEC-97/99]: the two `stores`-by-slug reads in
        // `ModuleAdministrativeRouteGuard`. Both name their table by a literal, so both reach this
        // subtotal as well as the `stores` row above -- where they DO move the unscoped half, since
        // the row IS the store and a `store_id` predicate on it would compare the column with
        // itself. Four derived figures in this file move on two sites; each is annotated separately
        // because an undated jump is what sends the next reader looking for a defect.
        // 252 -> 256 with the four `P04-CH-01` sites: `products` +1, `stores` +2, `users` +1.
        // 256 -> 262 on 2026-12-05 [lane C-INV]: the SIX of this lane's twelve that name their
        // table as a literal -- orders +1, product_variants +3, products +2. The other six name
        // it through a class constant and so reach the per-directory total only. Every unscoped
        // half is unchanged; see the three table rows above. MEASURED on the merged tree: the
        // lane read 258 from a tree without the four `P04-CH-01` sites, so its own figure was
        // right about its branch and short by four here.
        // 256 -> 257 [2026-12-05, `CUST-005`]: the one clause 3b site, which names `order_refunds`
        // by a LITERAL and so reaches this attributable subtotal as well as the overall total.
        // 262 -> 263 [2026-12-05, the `m-reviews` merge]: the clause 3b site names
        // `order_refunds` by a LITERAL, so it reaches this attributable subtotal too.
        // 263 -> 264 [2026-12-05, `PRD-005`]: `isProductOfStore()`'s read names `products` by a
        // LITERAL, so it reaches this attributable subtotal; the nine statements on
        // `product_complements` name their table through a class constant and do not.
        // 263 -> 264 [2026-12-05, lane P-MKT2 / `MKT-001` (d)]: the redemption count names
        // `order_coupon_details` by a LITERAL, so it reaches this attributable subtotal too.
        // 264 -> 267 [2026-12-05, the eleven-lane integration], and the +3 decomposes into one
        // NEW table row and two bumped ones: `order_coupon_details` [1, 0] arriving with
        // `MKT-001`, `order_refund_settings` 1 -> 2 with `J332`'s entitlement read, and `orders`
        // 16 -> 17. Every one of the three left its no-`store_id` half untouched.
        //
        // THIS FIGURE WAS ALREADY ONE BEHIND ITS OWN MAP WHEN THE BATCH ARRIVED, AND THE WAY IT
        // GOT THERE IS WORTH THE THREE LINES. The lane that added `order_coupon_details` updated
        // the map, and wrote the note above saying `263 -> 264` -- but the assertion already read
        // 264 and needed to become 265. So the comment describes a transition that did not happen,
        // the number it claimed to set was the number already sitting there, and the edit read as
        // done to its author and to review. Measured against the pre-lane commit `81bbc7037`,
        // whose map sums to 264 against an asserted 264: green there, one behind after that lane,
        // three behind now. A derived figure needs deriving, not confirming.
        // 267 -> 268 [2026-12-05, OPS-001 lane G]: the same one statement, whose table is a
        // quoted literal, so it lands in the per-table roster as well as in the entry-point total.
        // 268 -> 269 [2026-12-05, `SUPPORT-001`]: ONE of lane B's six names its table by a
        // LITERAL (`support_conversions`) and so reaches this attributable subtotal; the five on
        // `support_ticket_assignments` name theirs through `self::TABLE` and do not.
        // 269 -> 272 [2026-12-06, `INV-002`]: THREE of the eight new statements name their table
        // by a literal -- two on `products` and one on `product_variants`. The other five name
        // `product_stock_holds` through `self::TABLE` and are therefore in the per-directory
        // total only, which is the standing limit recorded in this class's docblock.
        // 272 -> 273 [2026-12-06, INTEGRATION]: DERIVED from the per-table rows above, which gained
        // the one literal `DB::table('orders')` in `PickList::forOrders()`. Both of this file's
        // derived sums moved by exactly one, which is the cross-check that the two measured figures
        // were re-pointed and nothing else shifted underneath them.
        // 269 -> 274 [2026-12-06, `MKT-005`, lane G]: all five `ReferralProgramme` statements
        // name their table as a quoted literal, so every one of them reaches this attributable
        // subtotal as well as the entry-point total -- `affiliate_transactions` 4 -> 8 and
        // `audit_logs` 2 -> 3. Derived from the map above, not confirmed against it.
        // 280 -> 283 [2026-12-06, `MKT-003`, lane G]: `BogoRule::standsDownFor()`'s four statements
        // all name their table as a quoted literal, so all four reach this attributable subtotal
        // (`stores` 33 -> 34, `users` 9 -> 10, `plans` 1 -> 2, `product_pricing_rules` new at 1),
        // and `coupons` goes 3 -> 2 as `LoyaltyProgramme::issueCode()`'s raw read becomes
        // `Coupon::findByExactCode()`. Net +3, the same net the per-directory total above asserts.
        // Derived from the map above, not confirmed against it.
        // 274 -> 280 [2026-12-06, `MKT-005`, lane G]: all six `LoyaltyProgramme` statements name
        // their table as a quoted literal, so every one reaches this attributable subtotal --
        // `loyalty_point_transactions` 1 -> 6 and `coupons` 2 -> 3. Derived from the map above.
        // 280 -> 284 [2026-12-06, INTEGRATION]: DERIVED from the per-table rows above. FOUR of the
        // nine new statements name their table by a literal and so reach this count; the other
        // five name it through a class constant and are in the per-directory total only, which is
        // the standing limit recorded in this class's docblock.
        // 269 -> 270 [2026-12-06, `CHAN-004`]: `MerchantChannelController::imports()` names
        // `products` by a LITERAL, so it reaches this attributable subtotal as well as the
        // entry-point total; the `products` row above carries the reason and its unscoped half.
        // 284 -> 305 [2026-12-06, `P04-P2-02` + `CHAN-004`, the lane-E integration]: DERIVED from
        // the per-table map above and its sum by this test's own construction. WHAT IT SAYS THAT
        // THE ENTRY-POINT TOTAL DOES NOT: the two figures moved by the SAME 21, so every one of the
        // new raw statements names its table with a LITERAL and none joined the unattributable
        // remainder. A delta that showed here as smaller than the entry-point delta would mean a
        // new statement names its table through a variable or a class constant and is therefore
        // invisible to the per-table ratchet -- which is the only thing in this census that can
        // report "no new exposure" while hiding one.
        // 305 -> 306 [2026-12-06, lane B's second merge]: DERIVED from the per-table map above.
        // It moved by the SAME 1 as the entry-point total, so the new statement names its table
        // with a literal and did not join the unattributable remainder.
        // 306 -> 309 [2026-12-06, lane G's merge]: DERIVED from the per-table map above. IT MOVED BY
        // THE SAME 3 AS THE ENTRY-POINT TOTAL, so every one of `BogoRule`'s four statements names its
        // table with a LITERAL and the removed one did too -- none joined the unattributable
        // remainder. A delta smaller here than there would mean a new statement names its table
        // through a variable or a class constant and is invisible to the per-table ratchet, which is
        // the one thing in this census that can report "no new exposure" while hiding one.
        /* LANE M: 269 -> 271 -> 289 -> 290 against its base. Re-measured here. */
        // 272 -> 273 [2026-12-06, `INV-002`, the binding ruling]: the new `storeForProduct()`
        // statement names `products` by a LITERAL, so it reaches this attributable subtotal as
        // well as the per-directory total. DERIVED from the per-table roster above.
        // 283 -> 284 [2026-12-06, `MKT-006`, lane G]: `LoyaltyProgramme::reverseForOrderId()` names
        // `orders` as a quoted literal, so it reaches this attributable subtotal too. Derived from
        // the map above.
        // 273 -> 274 [2026-12-06, `INV-003`]: DERIVED from the per-table rows above. ONE of the six
        // new statements names its table by a literal -- `InventoryController::history()`'s
        // `DB::table('product_variants')`. The other five name `stock_corrections` or
        // `stock_movements` through `self::TABLE`, so they are in the per-directory total only,
        // which is the standing limit recorded in this class's docblock and the same reason
        // `StockMovement::attributionStateFor()`'s two statements have always been outside it.
        // **AND THIS ONE SURFACED ONLY ON THE RE-RUN, after the per-table row was re-pointed** --
        // this file's own documented hazard, met for the second time in two days by the same lane.
        // 274 -> 278 [2026-12-06, `INV-002`, the admin API read door]: DERIVED from the per-table
        // rows above -- one `product_variants`, two `products`, one `stores`. **AND THIS ONE AGAIN
        // SURFACED ONLY ON THE RE-RUN**, after the three rows were re-pointed, which is this file's
        // own documented hazard met a third time: PHPUnit stops at the first failed assertion, so a
        // derived sum below a re-pointed row is invisible until the row is green.
        // 269 -> 270 [2026-12-06, `ANA-003`(b)]: `CustomReportRun`'s statement names `orders` by a
        // quoted LITERAL, so it reaches this attributable subtotal as well as the entry-point
        // total, and the `orders` row above moves 17 -> 18 with its unscoped half still at 2.
        /* 269 -> 270 [2026-12-06, `P04-COD-01`]: ONE of the money lane's five names its table by
           a string literal (`DB::table('orders')`); the other four key on a class constant, so
           they are outside this literal-table map by construction. DERIVED from the map above. */
        // INTEGRATION 2026-12-06 (lane p-d-money): DERIVED from the per-table map above,
        // RE-MEASURED to 343. HEAD-alone measured 342 here (its 337 was stale);
        // p-d-money's one literal-table statement (CodReconciliationReport's orders read)
        // moves it +1, and it moved by the SAME +1 as the per-directory literal subtotal,
        // so no new statement joined the unattributable remainder. */
        // 284 -> 285 [2026-12-06, `GAP-964`, lane G]: `alreadyReversedForExchange()` names
        // `loyalty_point_transactions` as a quoted literal, so it reaches this subtotal as well as
        // the entry-point total. Derived from the map above.
        // INTEGRATION 2026-12-06 (lane p-g-marketing): RE-MEASURED 344. p-d-money was 343;
        // lane G's GAP-964 loyalty_point_transactions read names a literal table, so +1.
        // INTEGRATION 2026-12-06 (lane p-b-inv003): RE-MEASURED 344 -> 345; INV-003's
        // StocktakeController::variantLines() names the literal table `product_variants`, so +1.
        // INTEGRATION 2026-12-06 (lane p-i-trust): RE-MEASURED 345 -> 347; `P03-MP-01` §8 bullet 8's
        // `StorefrontDirectoryListing` names the literal table `settings` in BOTH its reads, so each
        // reaches this attributable subtotal, moving it by the SAME +2 as the per-directory total.
        // INTEGRATION 2026-12-06 (lane p-f-storefront): RE-MEASURED 347 -> 352; CUST-003's storefront
        // product grid names `products` (+3) and `product_variants` (+2) by quoted literals, so all
        // five reach this attributable subtotal, moving it by the SAME +5 as the per-directory total
        // -- no new statement joined the unattributable remainder. DERIVED from the map above.
        // 352 -> 365 [2026-12-07, lane p-h-saas integration]: the thirteen SaaS/operator
        // `DB::table('literal')` reads, all attributable; DERIVED from the per-table map above.
        // 365 -> 364 [2026-12-07, integrator consolidated Feature run; CORRECTION, not code]: DERIVED
        // -- follows the settings `all` correction above (44 -> 43, the scoped over-count), so the
        // attributable sum drops by the same one. The unscoped-sum assertion below is unaffected
        // because the settings UNSCOPED half did not move.
        // 364 -> 370 [2026-12-12, `PRICE-002` / `GAP-186`, pricing lane]: DERIVED -- the six
        // attributable price-list sites added to the map (`price_lists` => [5, 0],
        // `customer_segment_members` => [1, 0]). The unscoped-sum assertion below is unaffected
        // because both unscoped halves are 0.
        // 370 -> 373 [2026-12-13, `SUPPORT-004`'s fourth clause / `GAP-197`]: DERIVED -- the three
        // attributable `SupportAccessConsole` sites (`orders` 25 -> 26, `products` 26 -> 27,
        // `customers` 10 -> 11). The unscoped-sum assertion below is unaffected: all three name
        // `store_id`, so every unscoped half stands still.
        /* 373 -> 374 on 2026-12-13: the `stores` row's 37 -> 38, itemised in that row.
           374 -> 375 on 2026-12-14 [`P04-P2-03`]: the `order_coupon_details` row's 5 -> 6,
           itemised in that row. The unscoped-sum assertion below DOES move with it, which is
           unusual for an addition here and is the honest reading: that table has no `store_id`
           column, so its site can carry no predicate for this census to read. */
           /* 375 -> 376 on 2026-12-15 [`INV-001`/`INV-002`, `P04-P4-02` gap (b)]: the
              `product_variants` row's 12 -> 13, itemised in that row. The unscoped-sum assertion
              below does NOT move with it -- the new statement carries `store_id` AND `product_id` --
              which is the ordinary reading for an addition here and the opposite of the entry above. */
           /* 376 -> 377 on 2026-12-15 [`INV-003`]: the `product_variants` row's 13 -> 14, itemised
              in that row. UNLIKE the 375 -> 376 note directly above, the unscoped-sum assertion
              further down DOES move with this one, because the new statement is keyed on
              `product_id` alone -- which is the reading this census exists to force. */
           /* 377 -> 388 on 2026-12-15 [`PRICE-002`'s MARKETS axis]: the new `store_markets` row's 9
              and the `price_lists` row's 5 -> 7, both itemised in those rows. The unscoped-sum
              assertion further down does NOT move with this one: all eleven statements name
              `store_id`, which is the pair this census asks a reader to compare rather than the
              total on its own. */
        /* 388 -> 389 on 2026-12-15 [`PRICE-002` review fix]: the `store_markets` row's 9 -> 10,
           itemised in that row. The unscoped-sum assertion further down does NOT move with it. */
        /* 389 -> 390 on 2026-12-17 [`GAP-1143`]: `transaction_orders` 1 -> 2, the payout guard's
           pending-status read. The no-`store_id` column of that row is UNCHANGED at 0, which is the
           half that would indicate a defect; this total counts statements, not exposure. */
        $this->assertSame(417, array_sum(array_map(fn ($r) => $r[0], $actual)), // 416 -> 417 [2026-12-22, P1-SEC-103]: `users`. PRIOR: 401 -> 416 [2026-12-22, R08]: +15, the rows dated so above. PRIOR: 399 -> 401 [2026-12-22, R07-2]: +2, the App Builder binding write and read above. 398 -> 399 [2026-12-21, PHASE 07 AB-04 v6]: +1, the second literal app_studio_export_events statement (the exportEventsForStore read; parent-export confined). PRIOR: 395 -> 398 [2026-12-21, PHASE 07 APP BUILDER]: +3, all literal -- app_studio_assets, app_studio_export_events, app_studio_revision_assets (one statement each). PRIOR: 390 -> 395 [2026-12-19, P05-19]: +1 price_lists, +2 product_variants, +1 shipping_zones, +1 shipping_methods (all literal; the 6th new app site is a variable-table reference read, counted in the entry-point total only)
            'THE FIGURES INSIDE THIS MESSAGE ARE THE 2026-11-02 MEASUREMENT AND ARE NOT RATCHETED; '
            . 'the current totals are the ones ASSERTED above and in the dated notes beside them. '
            . 'That split is itself one of this file\'s findings, recorded rather than tidied away '
            . 'because the history is what explains the numbers. '
            . '[2026-11-02] 167 -> 170 AND the remainder 52 -> 49, with NOTHING IN app/ CHANGED. '
            . 'Three entry points were counted by RAW_ENTRY_POINT_PATTERN and NOT attributed to '
            . 'their table, because they write `DB::table(` on one line and the name on the next: '
            . 'OrderFinancialService.php:289 and :402 and StoreFinanceController.php:545, all '
            . 'three on `store_order_financials`. They were in the 52 "unattributable" remainder '
            . 'for the WRONG reason -- that remainder is for names built from a variable or a '
            . 'class constant, and these are plain literals the scanner simply could not see. '
            . 'OPEN_TABLE_CALL_PATTERN closes it, which moves them from the remainder into the '
            . 'per-table count and leaves 224 unchanged. Two of the three are the store-less money '
            . 'reads of F219, so the blind spot was hiding exactly what this census exists for. '
            . 'Found by independent review re-deriving the number rather than accepting it. '
            . '172 literal-table sites of the 222 entry points; the other 50 build their table name '
            . 'from a variable or a class constant and so cannot be attributed (see LIMIT 2 in '
            . 'this class docblock). [2026-11-01] THIS MESSAGE SAID "164 of 207 / the other 43" '
            . 'while the assertion itself read 164 and the real total was 215 -- the number in the '
            . 'ASSERTION was ratcheted and the numbers in its own MESSAGE were not, which is the '
            . 'same split this file keeps finding elsewhere. Measured now: 167 + 52 = 224. '
            . '164 -> 167 [F242 / E13]: TopSellersByRevenue adds two literal sites (products, '
            . 'orders) and OrderReplacement one (orders); its third statement names the table '
            . 'through a variable and so joins the unattributable remainder. '
            . '41 -> 43 on 2026-10-31 [F237]: both of '
            . '`StockMovement::attributionStateFor()`\'s statements name the table through '
            . '`self::TABLE`, so they join that unattributable remainder for the same reason '
            . 'F216\'s four GatewayReference statements did. What covers them instead is direct: '
            . 'StockAttributionTest drives tenant isolation on the service in both directions.');
        // 66 -> 71: +9 (campaigns 1, helpdesk_tickets 1, email_templates 1, user_email_templates 1, order_refunds 1, stores 2, plus the Duo/credential reads) and -2 (zid_orders)
        // 71 -> 73: of the five new sites only the two `stores` slug resolutions carry no `store_id` in their statement
        // 73 -> 76 with the three D13 category-delete product counts, which carry no `store_id` DELIBERATELY -- see the
        // `products` note above: the cascading foreign key does not read the column, so a predicate would make each
        // count read zero against a populated category and permit the very cascade the refusal exists to stop.
        // 76 -> 77 with the D3 duplicate-refund check, store-less for the reason stated on the `order_refunds` row.
        // 77 -> 78 with the Stage 1 token inventory report. THIS IS THE ONE SUM WHOSE RISE IS
        // ROUTINELY A FINDING, so the reason is spelled out rather than assumed:
        // `personal_access_tokens` has NO `store_id` column -- the sibling test below classifies it
        // as a platform table, and says in terms that counting such tables as exposure "would have
        // inflated the finding by eight sites, which is the kind of error this project has already
        // made in both directions". So this +1 is in the numerator of "statements with no store_id"
        // and NOT in any count of cross-tenant reads. The sibling assertion is what keeps that
        // distinction honest: if `personal_access_tokens` ever gained a `store_id` column it would
        // move to the discriminated list and fail there first.
        // 78 -> 80 on 2026-11-02, and again nothing in app/ moved: OPEN_TABLE_CALL_PATTERN made the
        // scanner see three previously invisible sites, two of which carry no `store_id`
        // (OrderFinancialService.php:289 and :402 -- the F219 money reads). The third,
        // StoreFinanceController.php:545, does carry it and so is counted as aware.
        // 80 -> 81 on 2026-11-10 [P0]: the same single site. It is store-less DELIBERATELY and in
        // the direction opposite to every other row here -- a `store_id` predicate would hide
        // stores the user owns, and a store this guard fails to see is a store the delete
        // destroys. So this +1 is in the numerator of "statements with no store_id" and is NOT a
        // cross-tenant read: it is a count keyed on the target user id that can only produce a
        // refusal, behind a UserPolicy::delete() check that has already refused a foreign target.
        // Declared with that reason in ServiceLayerRawQueryInventoryTest::STORE_LESS_BY_DESIGN.
        /* 81 -> 82, AND THIS IS THE UNSCOPED TOTAL, so it is the one number here that should not
           move without an argument. The single addition is P4-F131's primary-key existence probe
           on `orders`; the argument for why a tenant predicate would weaken rather than strengthen
           it is written in full beside that table's entry, and again as a declaration in
           OwnedPathRawQueryInventoryTest that is asserted to still match the statement. */
        /* 82 -> 83 [P1-SEC-67b], AND AGAIN THIS IS THE UNSCOPED TOTAL, so the argument is written rather than assumed. The addition is
           `StoreScope::rootIsAMerchant()`: `DB::table('users')->where('id', $rootId)->value('type')`. It is a statement with no `store_id`, but it is
           NOT a cross-tenant read, for three reasons that can each be checked: (1) `users` has no `store_id` column (the sibling test classifies it as
           not discriminated, and says why), so a tenant predicate is not expressible; (2) the id it reads is the principal's OWN tenant root, derived
           from `creatorId()` of the authenticated user, never from request input; (3) it returns ONE COLUMN, a role name, and its only consumer is a
           comparison that can make the owned-store set SMALLER (an empty set fails closed through admissibleStoreIds()) -- it cannot widen what a
           principal reaches. It exists because the previous behaviour widened it: a root that is not a merchant (a demoted merchant, or staff the
           operator created) resolved to the OPERATOR'S id and "the stores this principal owns" held the operator's stores. */
        /* 83 -> 85 [2026-11-22, P1-SEC-69 b and c]: the TWO `stores` ownership reads, and this is
           the half of the ratchet that is supposed to make somebody read. Each fetches the
           `created_by` of the store a caller NAMED -- in a POST body's `store_id`, and in the JSON
           intent blob the Campaigns gateway-return handler writes from -- so that it can be
           compared with `UserPolicy::merchantTenantRoot()` and the request REFUSED. A `store_id`
           predicate is not expressible on them: the row IS the store, and the predicate would
           compare the column with itself. What makes them safe is the comparison that follows, and
           the value compared against is never read from the request. The two `products` reads added
           by the same change are NOT here: both carry an explicit `store_id`, so the unscoped total
           moves by two and not by four. */
        // 85 -> 86 [2026-11-22, P1-SEC-86]: CampaignsCostOwnershipGuard's one `cost_setting`
        // statement. It is in the unscoped half because `cost_setting` HAS NO `store_id` -- the
        // column does not exist, so no predicate was omitted -- and its tenancy control is the
        // `created_by` comparison the count feeds, against UserPolicy::merchantTenantRoot() and
        // never against request input. Classified per-site as 'comparison' in
        // OwnedPathRawQueryInventoryTest, which is where its controls are pinned.
        /* 86 -> 99 [2026-11-26, OPS-001], AND THIS IS THE UNSCOPED TOTAL, so the argument is
           written rather than assumed -- the biggest single rise this number has had, and the
           reason is the same for all thirteen.

           `app/Services/SaasOperationsProbe.php` measures the SHARED INFRASTRUCTURE: the queue, the
           failure history, the cache and session stores, and what the platform's integrations are
           configured as. A `store_id` predicate on any of it would not narrow an exposure -- it
           would produce a figure that is wrong by however much belongs to everybody else. A queue
           depth of one store's jobs is not a queue depth, and the queue is one queue.

           ELEVEN OF THE THIRTEEN ARE ON TABLES WITH NO `store_id` COLUMN AT ALL (`jobs`,
           `failed_jobs`, `cache`, `sessions` -- the framework's own), so a predicate is not
           expressible, let alone omitted. The other two are on `otp_integrations`, which does have
           one, and they are counts of how many stores have configured an SMS provider and how many
           of those have it switched on: platform-wide on purpose, because that is the question.
           `settings` contributes the thirteenth +1 for the same kind of reason, recorded beside its
           own row.

           NONE OF THE THIRTEEN RETURNS A ROW OF ANYBODY'S DATA. Every one is a `count()`, a
           `min()`, a `max()` or a `distinct()->pluck()` of queue NAMES. Their only reader is
           `SaasPlatformOperations`, whose only reader is `SuperAdminOperationsController`, gated by
           `PlatformOperatorOnly` on the route AND by the same test again inside the handler; the
           handler reads nothing at all from the request, which its own test asserts rather than
           leaves to be read off the code. Each statement is declared with its reason in
           `ServiceLayerRawQueryInventoryTest::STORE_LESS_BY_DESIGN`. */
        /* 99 -> 102 [2026-11-26, PRICE-006, the integration reconciliation], AND THIS IS THE
           UNSCOPED TOTAL, so the argument is written rather than assumed. The single addition is
           `PriceExplanation::matchedTier()`'s `wholesale_products` tier read. It is in the
           numerator of "statements with no `store_id`" and it is NOT a new cross-tenant reach: the
           table's rows are keyed on `product_id`, the engine this class must agree with reads them
           with no predicate either (and nothing scopes that model), and the only caller has already
           refused any product that is not the authenticated principal's own. The full argument,
           including the residual that belongs to the vendored engine rather than to this read, is
           beside the table's own row above.

           Of the six statements this reconciliation added, this is the ONLY one that moves this
           number: `ReturnInspection`'s three carry explicit `store_id` predicates, and
           `ModuleTrust`'s two are on a table with no such column and are unattributable to a
           literal, so neither pair reaches this map at all. */
/* 102 -> 104 [2026-11-30, `J30`]: the two unscoped `audit_logs` reads. */
        /* 104 -> 109 [2026-12-01, OPS-001 / `GAP-368`], AND THIS IS THE UNSCOPED TOTAL, so the
           argument is written rather than assumed. All five of the new
           `platform_integration_failures` reads are in it, and that is correct rather than a new
           cross-tenant reach: the table HAS NO `store_id` COLUMN, so there is no predicate to
           omit; the subject is a third-party integration, which has no tenant; the whole of it is
           read behind `PlatformOperatorOnly`; and the only values a row can yield are a provider
           label, an exception class, a rail, a time and a plan-rail `user_id`. No message, no
           payload, no amount, no order, no customer. The sixth statement of the slice is the
           writer, which names its table through `self::TABLE` and so does not reach this map.
           The seventh new entry point on the tree -- `GatewayReference`'s fifth statement, which
           left these ratchets red on the dev tip -- carries a `store_id` predicate and therefore
           does NOT move this number, which is the distinction this total exists to make. */
        /* 109 -> 112 [2026-12-02], AND THIS IS THE UNSCOPED TOTAL, so the argument is written
           rather than assumed. All three are the literal-named statements the per-table rows above
           describe, and none is a new cross-tenant reach:

             `plans`  +1  an `exists()` on a platform table with no `store_id`, asked by the
                          OPERATOR about an id they typed, behind `PlatformOperatorOnly` twice.
             `stores` +1  the same question about a store number. A predicate here would compare
                          the column with itself, which that row's own P1-SEC-69 note records for
                          its existing pair.
             `users`  +1  the delegated reviewers' names, in one query, narrowed to ids already in
                          a table only the operator can write. `users` has no `store_id` at all.

           THE SIXTEEN OTHER NEW STATEMENTS OF THIS CHANGE DO NOT REACH THIS NUMBER, and that is
           the asymmetry this map has recorded since PRICE-006: they address their table through a
           `self::TABLE` constant, so they are unattributable to a literal. They are in the
           entry-point total instead, where that assertion carries the argument for each table.

           What decides who a targeted announcement reaches is NOT any of these: it is
           `AnnouncementAudience::reaches()` on the READ side, against axes
           `FeatureControl::subjectAxesFor()` derives from the reader's own store. Keeping those two
           apart is the distinction CLAUDE.md names as the cause of four separate defects, so it is
           stated here, where a reader counting unscoped statements will look for it.

           114 -> 116 ON 2026-12-03 [P1-SEC-97/99], AND THIS IS THE SUBTOTAL TO READ CAREFULLY,
           because it is the one that rises when cross-tenant exposure is added. It does not here.
           Both sites are `ModuleAdministrativeRouteGuard`'s `stores` reads BY SLUG, and both are
           SECURITY CONTROLS: one checks that the STORED slug of every matched row is a single path
           segment, because the handler interpolates that stored string into a path and the
           collation can make the asked-for and stored values differ; the other compares every
           matched row's `created_by` with `UserPolicy::merchantTenantRoot()` and refuses on an
           empty match set or a single foreign owner. They count as UNSCOPED because `stores` is the
           store -- a `store_id` predicate on it compares the column with itself -- so a tightening
           raises this number, which is exactly the reading this map is most likely to get wrong.
           The per-site reasoning is in `OwnedPathRawQueryInventoryTest`'s 47 -> 49 note; the COLUMN
           half (`stores.slug` has no character rule) is `P1-SEC-99` and stays open. */
        /* 116 -> 119 with `P04-CH-01`'s two `stores` reads and one `users` read, none of which
           CAN carry a `store_id` predicate -- the `stores` row IS the store and `users` has no
           such column. The `products` site does carry one, so it does not land here. */
        /* 119 -> 120 [2026-12-05, `CUST-005`], AND THIS ONE IS NOT A NEW UNSCOPED STATEMENT:
           it is this file's `statementAt()` reading only the first line of clause 3b's
           `order_refunds` query, whose `and (store_id is null or store_id = ?)` sits on a
           continuation line inside a closure. The cause, the repo-wide measurement (190 raw
           sites truncated the same way) and the reason it is reported rather than fixed in a
           `CUST-005` slice are on the per-directory assertion above; the behavioural proof that
           the predicate is real and works is
           `VerifiedPurchaseWithdrawalTest::test_a_refund_row_belonging_to_another_store_does_not_disqualify_the_order`.
           So the honest reading of this +1 is "the instrument cannot see one more predicate",
           which is why it is annotated here rather than left to look like an exposure. */
        /* 120 -> 121 [2026-12-05, OPS-001 lane G]: the per-reason count in
           `SaasOperationsProbe::integrationFailureReasons()`, counted here as store-less for the
           same reason as the other five `platform_integration_failures` readers -- the table
           declares no `store_id` column at all, so there is no predicate to leave off. The subject
           of a row is a third-party integration, which has no tenant, and the only reader is
           behind `PlatformOperatorOnly`. */
        /* 121 -> 122 [2026-12-05, `SUPPORT-001`]: THE FIGURE TO READ, because this one counts
           REACH rather than statements -- the SLA reply read is unscoped, so it moves this and not
           only the total. Its two reasons (the caller has confined the ticket; `store_id` on old
           `support_conversions` rows held the ACTOR's store) are in the per-table row above. */
        /* 122 -> 123 [2026-12-06, `INV-002`]: THE FIGURE TO READ, because this one counts REACH
           rather than statements. `StockHolds::lockedTarget()`'s variant read carries no
           `store_id`, so it moves this and not only the total -- and it is the only one of the
           eight new statements that does. Its three reasons are in the rawly-unscoped list
           below: the column is nullable, the tenant is proven one statement earlier by the
           PARENT product, and the variant is keyed on `product_id` so it must belong to that
           parent. A predicate on the nullable column would be weaker than what is written,
           in both of its possible shapes. */
        /* 123 -> 139 [2026-12-06, `P04-P2-02`]: DERIVED from the per-table map above and its sum
           by construction. +16 -- `user_coupons` 8, `coupons` 3, `order_coupon_details` 3,
           `customers` 1, `orders` 1. THIS IS THE FIRST TIME THIS FIGURE HAS MOVED BY MORE THAN A
           COUPLE, and it is the one figure in this file whose rise is an alarm rather than
           bookkeeping, so it was investigated before it was re-pointed and not after: eleven of
           the sixteen are on two tables that HAVE NO `store_id` COLUMN -- which the sibling
           assertion below now states from the LIVE MIGRATED SCHEMA rather than from a migration
           read by hand -- and the other five are keyed on a coupon row resolved one statement
           earlier with an explicit `store_id` predicate, or belong to a read-only artisan command
           with no HTTP route. The per-directory note at the top of this file carries the
           independent review that established it. */
        /* 140 -> 143 [2026-12-06, `MKT-003`, lane G's merge]: THE FIGURE TO READ, because this one
           counts REACH rather than statements -- and all three of the new unscoped statements are
           unscopable rather than unscoped. `BogoRule::standsDownFor()` reads `stores` by `id`, `users`
           by `id` and `plans` by `id`, and NONE of the three CAN carry a `store_id` predicate: `users`
           and `plans` have no such column at all, and on `stores` the row IS the store, so a predicate
           would compare the column with itself. What makes the chain safe is not a predicate but where
           the first id comes from -- the store the handler already resolved from the authenticated
           principal, never request input. The fourth statement, on `product_pricing_rules`, DOES carry
           `where('store_id', ...)` and so does not move this figure, which is the division this number
           exists to make visible. The removed `coupons` statement was a scoped one, so it moved the
           total and not this. */
        /* LANE M: 122 -> 123 -> 127 -> 128 against its base, and the +4 of the sixteen is the
           figure to read: TWELVE of lane M's sixteen `settings` statements carry `store_id`, so
           this column moved by four and not by sixteen. Sixteen is what it would have moved by if
           the feature had reached another tenant's settings without a predicate. Re-measured here,
           and the two halves must still sum to the total -- if they do not, a statement fell
           between the buckets and neither figure means anything. */
        /* 139 -> 140 [2026-12-06, `INV-002`, THE BINDING RULING]: THE FIGURE TO READ, and the honest
           statement about it is that this one DID move and the movement is deliberate --
           `InventoryQuantities::recordedFor()`'s variant read gave up its `store_id` predicate and now
           confines through the PARENT product, on the coordinator's instruction of that day. Counting
           REACH, the statement reaches the same rows it reached before and refuses MORE: a variant of
           another store's product is refused one statement earlier, and a variant of this store's
           product with a NULL `store_id` is no longer invisible. The full argument, the quoted
           instruction and the test that asserts the NULL-store row in both directions are in the rawly-
           unscoped list below, under `product_variants`. A census figure rising because a predicate was
           REMOVED is the one shape that deserves reading rather than counting, which is why neither this
           note nor that entry is a line. */
        /* THE ARRIVING BRANCH WROTE THIS NOTE AS `123 -> 124` AND THE INTEGRATOR RE-POINTED IT TO `139
           -> 140`, WHICH IS THE WHOLE OF THE CORRECTION AND IS WORTH MORE THAN THE DIGIT: 123 was this
           figure's value on the branch's own base, and 139 was its value here, because another branch
           had already added sixteen coupon-table statements. The two deltas are both +1 on the SAME
           statement, so they BRACKET the reading rather than adding to it -- 140 is what this census
           MEASURES at this merge, re-derived by running it, and 124 is what it would have measured on a
           tree that no longer exists. Adding a branch's delta to another branch's total is the error
           this sentence exists to prevent, and it is available in both directions: 123 + 16 and 139 + 1
           happen to agree here, which is luck, not method. The per-table half of the same movement is
           `product_variants` [7, 1] -> [7, 2]; it AUTO-MERGED with no conflict, so nothing asked anyone
           whether a rise in the unscoped column was an exposure. */
        /* 122 -> 125 [2026-12-06, `MKT-003`, lane G]: THE FIGURE TO READ FOR THIS CHANGE, because
           it counts REACH rather than statements. Three of `BogoRule::standsDownFor()`'s four
           statements land here -- `stores` by `id`, `users` by `id`, `plans` by `id` -- and none of
           the three CAN be scoped: `users` and `plans` have no `store_id` column at all, and on
           `stores` the row IS the store, so a predicate would compare the column with itself. What
           makes the chain safe is not a predicate but where the first id comes from: the store the
           handler already resolved from the authenticated principal, never request input. The
           fourth statement, on `product_pricing_rules`, DOES carry `where('store_id', ...)` and so
           does not move this figure -- which is the division this number exists to make visible. */
        /* 125 -> 126 [2026-12-06, `MKT-006`, lane G]: `LoyaltyProgramme::reverseForOrderId()`'s
           `orders` read carries no `store_id` and cannot, which is the division this number exists
           to make visible -- the read's PURPOSE is to establish the tenant, so a predicate would be
           circular. The per-table `orders` note and the unscoped-set note above both carry the
           reasoning; this figure is their sum. */
        /* 123 -> 124 [2026-12-06, `INV-003`]: THE FIGURE TO READ, for the reason stated above it --
           it counts REACH. `InventoryController::history()`'s variant list carries no `store_id`,
           and it is the only one of the six new statements that moves this figure: the other five
           all name theirs. The argument is in the rawly-unscoped list below and it is NOT the same
           argument as the `INV-002` entry above, which is the distinction worth reading: that read
           is unscoped so a CALLER can tell "not yours" from "no such row"; this one is unscoped
           because the handler has ALREADY refused another store's product one statement earlier,
           so a predicate here could only blank a legacy row's label. */
        /* 124 -> 125 [2026-12-06, `INV-002`, the admin API read door]: DERIVED from the per-table
           rows above, and the ONE row that moves is `stores`, for the reason every entry in that
           row gives -- the row IS the store, so a `store_id` predicate would compare the column
           with itself. The three catalogue statements the same slice added do NOT move this sum:
           two name `store_id` and the third, the unfiltered product lookup, is invisible to this
           census because it SELECTS `store_id` to compare in PHP. That artifact is recorded on the
           `products` row itself rather than here, because this number cannot say it. */
        // INTEGRATION 2026-12-06 (lane p-b-inv003): RE-MEASURED 152 -> 153; the new
        // StocktakeController::variantLines() site carries no `store_id`, so the unscoped half moves.
        // INTEGRATION 2026-12-07 (lane p-h-saas): RE-MEASURED 153 -> 166 (+13). The SaaS billing
        // reads carry no `store_id` predicate because they scope by the ACCOUNT, not the store:
        // plan_invoices (8) and plan_orders (1) scope by `user_id` with store_id nullable-secondary
        // (see the discriminated-unscoped list), and subscription_cancellations (4) has no store_id
        // column at all (see the not-discriminated list). None is a store_id cross-tenant read.
        // INTEGRATION 2026-12-13 (lane m-parity): RE-MEASURED 166 -> 167. `AdminApiStore`'s
        // `stores` ownership read carries no `store_id` predicate because the row IS the store;
        // the predicate it carries is `created_by` from `UserPolicy::merchantTenantRoot()`, so a
        // caller-sent `store_id` can only select among the principal's own stores. Not a
        // cross-tenant read.
        // 2026-12-14 (`P04-P2-03` / `P4-F120`, lane h-analytics): RE-MEASURED 167 -> 168.
        // `AppliedCouponDiscountPerOrder`'s per-order read of the applied coupon discount
        // carries no `store_id` predicate because `order_coupon_details` HAS NO SUCH COLUMN --
        // measured in its own migration, and it is already on the not-discriminated list below
        // for that reason. Its `order_id` set comes from orders the chart handler narrowed to
        // one store, so it is not a cross-tenant read; the three siblings already in this
        // table's unscoped half are there on the same ground.
        /* 168 -> 169 on 2026-12-15 [`INV-003`]: the `product_variants` row's unscoped half, 4 -> 5.
           `Api\StocktakeApiController::variantLines()` is keyed on `product_id` and deliberately
           not on `store_id` (that column is nullable), and is confined by a parent product the
           handler filtered on `store_id` one statement earlier. Dispositioned in full in the
           per-table comment. THIS IS THE HALF THAT MATTERS, so it is asserted rather than
           explained away. */
        $this->assertSame(180, array_sum(array_map(fn ($r) => $r[1], $actual))); // 179 -> 180 [2026-12-22, P1-SEC-103]: `users`, `InstallerDoorGuard`, argued in that row. PRIOR: 175 -> 179 [2026-12-22, R08]: +1 each on `app_studio_revision_assets`, `orders`, `stores` and `users`, argued in those rows. PRIOR: 173 -> 175 [2026-12-22, R07-2]: +2, the same two. 172 -> 173 [2026-12-21, PHASE 07 AB-04 v6]: +1, the second app_studio_export_events statement (the exportEventsForStore read); the table has no store_id column and the read is confined through the authorised parent export. PRIOR: 170 -> 172 [2026-12-21, PHASE 07 APP BUILDER]: +2 -- app_studio_export_events (parent-export insert) and app_studio_revision_assets (parent-revision read), both tables having no store_id column; app_studio_assets names store_id (D-019) so its unscoped half is 0. PRIOR: 169 -> 170 [2026-12-19, P05-19]: +1, the shipping_methods read with no store_id column (confined through the store's own zones); the other five new reads all name store_id
    }

    /**
     * WHICH OF THOSE TABLES REALLY ARE TENANT-DISCRIMINATED, read from the LIVE MIGRATED SCHEMA
     * rather than from a name or a model's $fillable.
     *
     * This is what separates a finding from a number. `users` has SIX statements with no (five, plus P1-SEC-67b's `StoreScope::rootIsAMerchant()`)
     * `store_id` and that is correct -- `users` has no such column; membership is
     * `users.current_store` plus `users.created_by`. `migrations` and `personal_access_tokens`
     * are platform tables. Counting those as exposure would have inflated the finding by eight
     * sites, which is the kind of error this project has already made in both directions.
     */
    public function test_only_these_tables_are_both_tenant_discriminated_and_rawly_unscoped(): void
    {
        $discriminated = [];
        $discriminatedSites = [];
        $foreignNamespace = [];
        $foreignNamespaceSites = [];
        $notDiscriminated = [];
        $noSuchTable = [];
        $measuredTypes = [];

        foreach ($this->literalTableSites() as $table => $info) {
            if ($info['unscoped'] === []) {
                continue;
            }

            if (! Schema::hasTable($table)) {
                // ABSENT IS NOT THE SAME AS "no store_id", and must not be reported as either
                // safe or exposed. This was the undeclared-schema family: GATE F's tables and the
                // Zid tables.
                //
                // The LandingPage module's owner_menu* tables were in this set until
                // NEW-ADDON-SCHEMA-02 was fixed in app/Providers/PackageServiceProvider.php.
                // They are now declared and classified below, which is exactly the transition
                // this branch's assertion message asked a reader to make. GATE F closing on
                // 2026-11-02 made the SAME transition for `store_order_financials` and the three
                // `zid_*` tables -- and it is the one that found the defect below.
                $noSuchTable[] = $table;

                continue;
            }

            if (! Schema::hasColumn($table, 'store_id')) {
                $notDiscriminated[] = $table;

                continue;
            }

            // A COLUMN CALLED `store_id` IS NOT NECESSARILY A STORE SYRIA TENANT DISCRIMINATOR,
            // AND THIS BRANCH EXISTS BECAUSE THIS CENSUS WAS ABOUT TO SAY OTHERWISE.
            //
            // Until 2026-11-02 there were two buckets and the test was `hasColumn('store_id')`.
            // GATE F then declared the three Zid tables, each of which HAS a `store_id` column --
            // so all thirteen of their unscoped statements were about to be reported under a
            // message that calls each one "an unconstrained cross-tenant query that NO global
            // scope can reach". That would have been FALSE, and loudly: the value in those
            // columns is not a Store Syria store id at all.
            //
            // MEASURED, not inferred. app/Http/Controllers/ZidOAuthController.php:80-83 writes it:
            //     $profile = Http::...->get('https://api.zid.sa/v1/managers/account/profile')->json();
            //     $storeId = data_get($profile, 'user.store.id');
            //     DB::table('zid_stores')->updateOrInsert(['store_id' => $storeId], [...]);
            // It is **Zid's own merchant id**, read from Zid's API. app/Services/Zid.php:23 names
            // the column in Arabic as "the numbers of all linked stores". That is also why
            // neither Zid table carries a foreign key to `stores`, while every real discriminator
            // either does or holds a bigint that could.
            //
            // HOW THE TWO ARE SEPARATED, structurally rather than by a name list. A tenant
            // discriminator must be able to hold `stores.id`, which is a bigint. Measured on this
            // suite's own engine: `customers`, `settings`, `products`, `order_refunds`,
            // `store_devices` and `store_order_financials` all report `integer`; `zid_events`,
            // `zid_orders` and `zid_stores` all report `varchar` (production: varchar(255),
            // varchar(191), varchar(255)). The premise assertion below pins that, so a table that
            // ever changes type is re-read rather than silently re-bucketed.
            //
            // AND THE BOUNDARY BITES IN THE DANGEROUS DIRECTION. If somebody "repairs" the Zid
            // reach by writing `stores.id` into one of those varchars, the type stays varchar and
            // the table stays here -- while the PR that found this recorded the reason that repair
            // is forbidden: MySQL coerces a varchar to DOUBLE for an integer comparison, so
            // `'2abc' = 2` is TRUE, and SQLite cannot show it. If instead the column is retyped to
            // a bigint, the table moves into the discriminated list and THIS TEST FAILS, which is
            // the correct outcome: that is a tenancy change and it must be read, not absorbed.
            $type = strtolower((string) Schema::getColumnType($table, 'store_id'));
            $measuredTypes[$table] = $type;

            $isTextual = str_contains($type, 'char')
                || str_contains($type, 'text')
                || str_contains($type, 'string')
                || str_contains($type, 'clob');

            if ($isTextual) {
                $foreignNamespace[$table] = count($info['unscoped']);
                $foreignNamespaceSites[$table] = $info['unscoped'];
            } else {
                $discriminated[$table] = count($info['unscoped']);
                $discriminatedSites[$table] = $info['unscoped'];
            }
        }

        ksort($discriminated);
        ksort($foreignNamespace);
        ksort($measuredTypes);
        sort($notDiscriminated);
        sort($noSuchTable);

        // THE PREMISE OF THE SPLIT, asserted rather than assumed. If this ever fails, the
        // classification below is answering a different question than it claims to and must be
        // re-read before any entry in it is trusted.
        $this->assertSame([
            /* J30 (2026-11-30): `audit_logs.store_id` is `unsignedBigInteger(...)->nullable()`,
               so it satisfies this map's premise -- it can hold `stores.id` and is not one of the
               three textual Zid discriminators. Its NULLABILITY is load-bearing and is the reason
               its unscoped reads must stay unscoped; see the note in the list below. */
            'audit_logs' => 'integer',
            /* `P04-P2-02` (2026-12-06): `coupons` joins this list because the redemption guard and
               the recorder each `lockForUpdate()` the coupon row by id, and the operator report
               reads a coupon code by id -- three statements that name no `store_id`. The column IS
               an integer tenant discriminator (nullable; a NULL-store coupon resolves to null for
               every storefront lookup, so it is uniformly unapplicable rather than uncapped). The
               three unscoped statements are keyed on a row resolved one statement earlier WITH
               `->where('store_id', $store->id)`; the per-table row above carries the reasoning and
               the independent review. ITS TWO CHILD TABLES ARE DELIBERATELY NOT HERE:
               `user_coupons` and `order_coupon_details` carry no `store_id` column at all, so this
               test routes them to `$notDiscriminated` -- which is the correct answer and not an
               omission. */
            'coupons' => 'integer',
            'customers' => 'integer',
            'order_refunds' => 'integer',
            /* P4-F131: `orders` joins this list because `orderRowSurvived()` reads it rawly with
               no store_id predicate. `orders.store_id` is an integer, which is what this map
               asserts -- a tenant discriminator must be able to hold `stores.id`. The reason the
               predicate is absent, and why adding one would weaken the probe rather than
               strengthen it, is written where the per-table count lives. */
            'orders' => 'integer',
            /* OPS-001 (2026-11-26): `otp_integrations` joins this list because
               `SaasOperationsProbe` reads it rawly with no `store_id` predicate -- deliberately,
               because the two figures are how many stores across the PLATFORM have configured an
               SMS or WhatsApp provider and how many of those have it switched on. The column is
               an `unsignedBigInteger`, so the premise this map asserts holds for it: it can hold
               `stores.id` and is not one of the three textual Zid discriminators. Both statements
               are counts, behind `PlatformOperatorOnly`, and raw rather than Eloquent because
               `OtpIntegration::$casts` makes `api_secret` `encrypted` -- a model read would
               decrypt every merchant's provider secret to answer a count. */
            'otp_integrations' => 'integer',
            /* NEW ON 2026-12-07 [`SAAS-001`/`SAAS-002`, lane p-h-saas]. `plan_invoices.store_id`
               and `plan_orders.store_id` are each `unsignedBigInteger(...)->nullable()->index()`,
               so they satisfy this map's premise -- they can hold `stores.id` and are not Zid
               varchars. Both are SUBSCRIPTION tables: `App\Support\Saas\SubscriptionInvoices` reads
               them keyed on `plan_order_id` (the invoice's parent subscription order) and on the
               authenticated account's own plan order, not on `store_id` -- the same deliberate
               account-ownership scoping as `audit_logs` and `product_variants`, whose nullable
               store_id is secondary. Their unscoped reads and the ownership chain are itemised in
               the list below. */
            'plan_invoices' => 'integer',
            'plan_orders' => 'integer',
            /* NEW ON 2026-12-06 [`INV-002`]. `product_variants.store_id` is an
               `unsignedBigInteger(...)->nullable()->index()`, so it satisfies this map's premise --
               it can hold `stores.id` and is not one of the three textual Zid discriminators. **Its
               NULLABILITY is the whole reason its one unscoped read is deliberate**, which is the
               same shape as `audit_logs` above and is argued in the list below, not here. */
            'product_variants' => 'integer',
            'products' => 'integer',
            'settings' => 'integer',
            /* NEW [2026-12-19, `SHIP-ZONES`/`P05-19`]: `shipping_methods.store_id` is an integer
               tenant discriminator (it can hold `stores.id` and is not a textual Zid column), so it
               satisfies this map's premise. Its one raw read names `zone_id` and NOT `store_id`
               (see the discriminated list below), which is why it is here rather than vacuous. */
            'shipping_methods' => 'integer',
            'store_devices' => 'integer',
            'store_order_financials' => 'integer',
            /* NEW ON 2026-12-05 [`SUPPORT-001`, lane B]. `support_conversions.store_id` is an
               integer, so it CAN hold `stores.id` and the table belongs in the discriminated list
               below rather than with the three Zid varchars -- which is the split this premise
               exists to pin. Its NULLABILITY and its HISTORY are what make the one unscoped read
               deliberate, and that argument is in the list below, not here. */
            'support_conversions' => 'integer',
            'zid_events' => 'varchar',
            'zid_orders' => 'varchar',
            'zid_stores' => 'varchar',
        ], $measuredTypes, 'The measured type of a `store_id` column changed. A tenant '
            . 'discriminator must be able to hold `stores.id` (a bigint); a textual one holds '
            . 'something else, and in all three measured cases that something else is Zid\'s own '
            . 'merchant id. Re-read the classification before trusting any entry in it.');

        $this->assertSame([
            // TENANT-DISCRIMINATED TABLES REACHED BY RAW SQL WITH NO store_id IN THE STATEMENT,
            // by table and statement count. Alphabetical, because the list is ksort()ed.
            //
            // READ THE PER-TABLE NOTES BEFORE TREATING ANY OF THESE AS A LIVE EXPOSURE. One of
            // the three is not, and the exact sites are named so nobody has to re-derive it.
            // THERE WERE FOUR ENTRIES AND TWO SUCH CAVEATS until P01-SEC-14 Work Package C; the
            // fourth, `notify_users`, has left the list and its note is kept below rather than
            // deleted, because the reason it was a false positive is the same reason the handler
            // that produced it could not be made correct in place:
            //
            /* J30 / P06-SUPPORT (2026-11-30). `audit_logs` joins this list because
               `SupportAccessGapReport` reads it rawly, TWICE, with no `store_id` predicate --
               deliberately, and a predicate here would BREAK the measurement rather than tighten
               it. Two independent reasons, both measured:

               1. THE FIGURE IS THE PLATFORM'S BY DEFINITION. The command is `support:access-gap`,
                  whose own description reads "Read-only count of support access taken without
                  merchant consent (J30: measure before enforcing)". The owner's J30 decision was
                  *measure first, then enforce*, so a count that spanned only one tenant would
                  answer a different question than the one the decision asked.

               2. THE COLUMN IS NULLABLE WITH MEANING, which is the sharper reason.
                  `AuditAttribution::storeFor()` gives the operator `null` rather than a fabricated
                  tenant when the action carries no store-bearing subject, and the console, a queue
                  job and a storefront request all resolve `null` too. That class exists BECAUSE
                  `getCurrentStore()` used to file every operator action under store 1. So
                  `where('store_id', ...)` would silently DROP every null-attributed row -- exactly
                  the platform-wide operator population this report counts -- and the report would
                  then read "fewer violations" rather than "I filtered some out". A predicate here
                  makes the instrument lie in the direction that hides the finding.

               Read-only, console-only, reached by no HTTP route and no authenticated principal.
               That last property is ASSERTED below rather than written down -- the same control
               the independent review asked for on the Zid bucket, and for the same reason: the
               first version of that comment asserted a schedule that did not exist. */
            'audit_logs' => 2,
            /* `coupons` 3 [2026-12-06, `P04-P2-02`]: the redemption guard's and the recorder's
               `lockForUpdate()` on the coupon row, and the operator report command's code lookup
               by id. All three are keyed on a row resolved one statement earlier WITH
               `->where('store_id', $store->id)`, and an independent review traced all twelve call
               sites of the guard and found none that derives the store from request input. The
               per-table row above carries that reasoning in full. NOT a live exposure. */
            'coupons' => 3,

            // `customers` -- NOT a tenancy finding, and this note is a CORRECTION of what was
            // first written here. The first version of this comment called it "the one that
            // matters most" on the reasoning that Customer is now an allowlisted Eloquent model
            // whose raw reads the scope cannot touch. The reasoning is sound; the attribution
            // was not. Measured, all three statements are in ONE one-off backfill migration:
            //     packages/workdo/ProductAffiliate/src/database/migrations/
            //         2024_09_18_033433_add_affiliate_code_to_customers_table.php:24, :29, :30
            // which iterates every customer on the platform to mint affiliate codes. A
            // data-backfill migration is SUPPOSED to be cross-tenant, so there is nothing to fix.
            // And the two raw `customers` reads that ARE live --
            // CustomerLoginController.php:68 and :686, the storefront login and registration
            // validators -- both carry `->where('store_id', $storeId)` and are correctly counted
            // as aware, not exposed.
            // 3 -> 4 [2026-12-06, `P04-P2-02`]: the operator report command's `shoppers()` e-mail
            // lookup by id, where the id comes from a group the command itself grouped. An artisan
            // command with no HTTP route and read-only by construction.
            'customers' => 4,
            // `order_refunds` 1 -> 2 with OWNER DECISION D3 / P1-ORD-11, and like the first it is not an exposure.
            // The new statement is `exists()` on `order_refunds` by `order_id` in the storefront refund request's
            // eligibility check: it returns a BOOLEAN, never rows, and it is reached only after `ownedOrder()` has
            // proven the order belongs to this store AND this shopper. It is store-less deliberately -- see the
            // per-table note -- because `Order::refund()` is a hasOne keyed on `order_id`, and a check narrower than
            // the relation it protects would miss exactly the row that makes the relation ambiguous.
            // `order_refunds` 2 -> 3 ON 2026-12-05 [`CUST-005`], AND THE THIRD IS NOT AN EXPOSURE
            // EITHER -- IT IS THIS FILE'S OWN EXTRACTOR MIS-READING A PREDICATE THAT IS THERE.
            // The statement is clause 3b of `App\Support\Commerce\VerifiedPurchase`
            // (`settledRefundOrderIds()`), which asks which of an already-bound set of the
            // caller's OWN order ids carry a settled refund. It carries
            // `and (store_id is null or store_id = ?)` in a nested closure, and `statementAt()`
            // reads only its first line for the reason measured on the per-directory assertion
            // above (a sparse-array bound; 190 raw sites repo-wide were truncated the same
            // way). The behavioural proof that the predicate works is
            // `VerifiedPurchaseWithdrawalTest::test_a_refund_row_belonging_to_another_store_does_not_disqualify_the_order`:
            // a store-B refund row naming store A's order leaves store A's verification standing.
            // Its `order_id` set comes from the store-predicated `orders` read above it, so even
            // with no `store_id` at all it could not reach another tenant's refunds.
            'order_refunds' => 3,
            // `orders` -- NEW WITH P4-F131, and it is NOT a live exposure. The single site is
            // `AppliesCartStockChanges::orderRowSurvived()`, which asks whether the order row
            // THIS REQUEST JUST INSERTED survived a rollback. Its argument is the handler's own
            // `new Order()`, never caller input, and its predicate is the PRIMARY KEY the database
            // minted for that row microseconds earlier. A primary key is globally unique, so there
            // is no other tenant's row within reach; the table holds exactly one row with that id
            // or none, and "none" is the answer the stock-compensation gate exists to get.
            //
            // A store_id predicate would WEAKEN it. It would add a second way for the probe to
            // answer "gone" -- a null store_id, or one a rollback has already reverted -- and the
            // gate reads "gone" as "give the stock back". That turns a mis-read tenant value into
            // a stock restore behind a committed order: the oversell the guard exists to prevent.
            /* 1 -> 2 on 2026-12-02: the referral remediation's second derivation read. Both of
               `orders`' rawly-unscoped sites are now the same shape -- a read of the order's own
               row, keyed on its primary key, whose PURPOSE is to derive the tenant and the settled
               state before anything else is asked. A `store_id` predicate on either would be
               circular: there is nothing to compare against until this read answers.

               2 -> 3 on 2026-12-06 [`MKT-006`, lane G]: the loyalty reversal's own derivation read,
               `LoyaltyProgramme::reverseForOrderId()`. THE THIRD STATEMENT OF THE SAME SHAPE, and
               it exists for the reason the other two do: an `order_refunds` row names its order by
               a bare integer and knows nothing about the shopper, so the store and the customer are
               read from the stored order and a `store_id` the CALLER states is compared against it
               rather than used. Making this read store-scoped would mean trusting the caller's
               store to find the row that is supposed to establish it. */
            // 2 -> 3 [2026-12-06, `P04-P2-02`]: the operator report command's `orderReference()`
            // lookup by id, same instrument and same reasoning as the `customers` entry above.
            // 4 -> 5 [2026-12-22, R08]: `Order::reloadForUpdate()`, by the key of the model it is called on.
            'orders' => 5,
            // `products` => 3 IS NEW WITH OWNER DECISION D13 / P1-INV-12, and it is the second entry in this list that
            // is NOT a live exposure -- stated here because the list's own header tells a reader to check the per-table
            // note before treating any entry as one.
            //
            // The three statements are the product counts in front of the three paths that can delete a `categories`
            // row (named in the per-table row above). They are store-less deliberately and must stay that way: the
            // `products.category_id` foreign key is ON DELETE CASCADE and does not read `store_id`, so a predicate here
            // would read zero against a populated category and permit exactly the cross-tenant cascade the refusal
            // exists to stop. What makes them not an exposure is what they return: COUNT(*), never rows, consumed only
            // to produce a refusal. The refusal bodies carry no identifiers -- the category ids go to Log::warning
            // only -- and on the bulk path the tenant-side caller passes the ownership-narrowed `$owned` list, so the
            // only principal whose raw input reaches an unnarrowed count is the platform operator.
            /* OPS-001 (2026-11-26): `otp_integrations`, two sites, both counts and both
               deliberately platform-wide -- see this table's entry in the per-table map above and
               the two declarations in ServiceLayerRawQueryInventoryTest::STORE_LESS_BY_DESIGN. */
            'otp_integrations' => 2,
            /* NEW ON 2026-12-07 [`SAAS-001`/`SAAS-002`, lane p-h-saas]. `plan_invoices` (8 sites)
               and `plan_orders` (1) join this list because `App\Support\Saas\SubscriptionInvoices`
               reads them rawly with no `store_id` predicate -- deliberately, and a `store_id`
               predicate would be WRONG here rather than missing. Three measured reasons:

               1. THE TENANT KEY FOR A SUBSCRIPTION IS THE ACCOUNT, NOT THE STORE. These are billing
                  records of a merchant's SaaS plan, keyed to the account. Every read is scoped by
                  `->where('user_id', $ownerId)` (`forMerchant()`, `find()`) or by
                  `->where('plan_order_id', $id)` on an id drawn from that same user-scoped query
                  (`issueFor()`, called only for the uninvoiced orders `forMerchant()` already
                  narrowed to the account). `store_id` is `unsignedBigInteger(...)->nullable()` and
                  secondary; a `where('store_id', ...)` would blank a null-store subscription row.

               2. THE OWNER ID IS THE AUTHENTICATED PRINCIPAL'S, NEVER REQUEST INPUT.
                  `SubscriptionController` passes `$owner->getKey()` resolved from the signed-in
                  account; its own docblock flags that `find()`'s invoice NUMBER is caller-supplied
                  and is paired with the owner id so the number is not a tenant bypass. The operator
                  reads are `forPlatform()` (platform-wide by construction, operator-only) and
                  `StoreThreeSixty`'s `forMerchant($owner->id)` for a chosen merchant.

               3. INDEPENDENTLY RE-VERIFIED by the tenant-authz review of this lane: no caller
                  derives the subscription owner from request input. */
            'plan_invoices' => 8,
            'plan_orders' => 1,
            /* NEW ON 2026-12-06 [`INV-002`, the reservation ledger]. `product_variants` joins this
               list because `StockHolds::lockedTarget()` reads a variant rawly with no `store_id`
               predicate -- deliberately, and a predicate there would be WEAKER than what is
               written, not stronger. Three measured reasons, in order of weight:

               1. **THE COLUMN IS NULLABLE, AND THAT IS NOT A THEORETICAL PROPERTY HERE.**
                  `product_variants.store_id` is `->nullable()`, and the merchant product form is
                  the only writer that fills it (`ProductController` sets `getCurrentStore()` on the
                  row). An importer or a legacy row need not, so `where('store_id', $storeId)` would
                  make a NULL-store variant match NOBODY while leaving it reachable by id -- and the
                  other direction, `store_id = $s OR store_id IS NULL`, lets a null-store variant of
                  ANOTHER store's product be held. `PackingSlip::variantSkus()` above chose the
                  second shape for a different question and the note there explains why it is right
                  for a SKU read of an order's own recorded line.

               2. **THE TENANT IS PROVEN ONE STATEMENT EARLIER, BY THE PARENT.** `lockedTarget()`
                  reads `products` first, compares `store_id` in PHP and returns `FOREIGN_PRODUCT`
                  before the variant is looked at at all. The variant read then carries
                  `->where('product_id', $productId)`, so the row must belong to that parent. A
                  variant whose parent is this store's IS this store's, whatever its own nullable
                  column happens to say -- which is strictly stronger than the column, not weaker.

               3. **IT IS THE ASK-ABOUT-THE-ROW SHAPE.** Keying on the id pair is what lets the
                  service answer `UNKNOWN_VARIANT` rather than silently treating another product's
                  variant as absent, and every door here answers 302, so the REASON is the only
                  thing a merchant can act on.

               The control is the comparison, not the predicate, and it is asserted in both
               directions: `StockHoldLedgerTest::test_a_variant_of_another_product_cannot_be_held`
               drives a NULL-store variant of another store's product and requires
               `UNKNOWN_VARIANT`. **That case exists because of this census's own discipline** -- the
               `INV-002` mutation roster SURVIVED a mutation deleting `->where('product_id', ...)`,
               which is how the gap was found; nothing else covered it. A `lockForUpdate()` sits on
               both reads, and the race is proved on a real engine by
               `tests/Support/Security/bin/verify-inv002-stock-holds-on-mysql.php` because
               /*
               `lockForUpdate()` compiles to nothing on SQLite.

               1 -> 2 ON 2026-12-06 [`INV-002`, THE BINDING RULING]: a SECOND statement joins this
               entry, `InventoryQuantities::recordedFor()`'s variant stock read -- and it arrived by
               a PREDICATE BEING REMOVED rather than by a statement being added, which is the
               direction a census note almost never records and the one CLAUDE.md §3 names as the
               half nobody expects.

               IT IS THE SAME THREE REASONS AS THE STATEMENT ABOVE, now applied to the READ side of
               the same feature, and reason 1 is no longer hypothetical: that method keyed the
               variant on its OWN nullable `store_id`, so a variant written with a NULL store
               reported `recorded = 0` for units it physically had, while the holds path -- which
               took the store from the parent -- would hold those same units. One feature, two
               answers about one row. The coordinator ordered the asymmetry fixed in this direction
               on 2026-12-06: *"confine through the parent product, which is both the safer
               predicate and the one your own holds path already uses. Assert the NULL-store variant
               case in terms, since that is the row that reads 0 today."*

               WHAT GUARDS IT NOW, which is why this is not an exposure: the method refuses before
               the read unless `StockHolds::storeForProduct($productId) === $storeId` -- the PARENT's
               `store_id`, compared in PHP -- and the read then carries
               `->where('product_id', $productId)->where('id', $variantId)`, so the row must belong
               to that parent. A variant of another store's product is refused one statement EARLIER
               than the column predicate refused it, and a variant of this store's product is no
               longer invisible because an importer left a column null.

               ASSERTED IN TERMS, in both directions, by
               `StockHoldLedgerTest::test_a_variant_with_no_store_of_its_own_still_reports_the_stock_it_has`:
               the NULL store is asserted as the PREMISE, the figure 6 is required where 0 was
               reported before, and `OTHER_STORE` is required to still read 0. A mutation restoring
               the column predicate turns the first half red; one deleting the parent comparison
               turns the second half red. */
               /*
               `lockForUpdate()` compiles to nothing on SQLite. */
            /* 1 -> 2 ON 2026-12-06 [`INV-003`, the stock-history record]: a SECOND unscoped
               statement joins this table, `InventoryController::history()`'s variant list, and it
               is deliberate for exactly the reason the entry above gives -- a nullable `store_id`
               cannot be the tenant predicate, so the store is established on the PARENT PRODUCT
               one statement earlier and the variant is keyed on `product_id`.

               **THE DIFFERENCE FROM THE FIRST ENTRY IS WORTH STATING, because it is the half a
               reader of this list will get wrong:** `StockHolds::lockedTarget()`'s read is
               unscoped so that *"not yours"* and *"no such variant"* stay distinguishable to a
               caller that compares. This one is unscoped because the comparison has ALREADY
               happened -- the handler refused another store's product before reaching this line --
               so there is nothing left for a predicate to decide and a `store_id` filter here
               would only be able to blank a legacy row's label. Pinned by
               `Inv003StockHistoryScreenTest::test_another_stores_product_is_refused_for_the_right_reason`
               and `::test_another_stores_rows_are_not_on_this_stores_screen`, the second of which
               writes a row for ANOTHER store naming THIS product's id -- the shape a mis-keyed row
               takes -- and requires the screen to print nothing.

               3 -> 4 [2026-12-06, `INV-003`, lane p-b-inv003]: `StocktakeController::variantLines()`
               adds the fourth unscoped `product_variants` read. Unscoped BY DESIGN (nullable
               `store_id`) and confined through the store-checked parent product; the three
               `Inv003StocktakeScreenTest` cases named on the literalTableSites row above pin it. */
            // 4 -> 5 [2026-12-15, `INV-003`]: `Api\StocktakeApiController::variantLines()`, the
            // API twin of the `StocktakeController::variantLines()` statement already counted
            // here. Keyed on `product_id` alone by design (`store_id` is nullable) and confined
            // by a parent product the handler filtered on `store_id` one statement earlier.
            // Full disposition in the per-table comment above. MEASURED, not summed.
            'product_variants' => 5,

            'products' => 3,
            // `notify_users` => 1 WAS HERE AND IS NOT ANY MORE, and it is not reclassified: it
            // has left the population this list describes, because P01-SEC-14 Work Package C
            // deleted both of its raw statements outright. The note is preserved because it was
            // the right reading of the wrong question.
            //
            // WHAT IT SAID, AND WHY IT WAS CORRECT AS A TENANCY READING. `notify_users` IS an
            // allowlisted Eloquent model (NotifyUser), so the same caveat applied to it as to
            // `customers`: the scope governs its Eloquent reads and cannot touch a raw
            // statement. The one statement counted was the INSERT at
            // Api/ApiController.php:6524, `DB::table('notify_users')->insert($values)`.
            // `$values['store_id']` was assigned six lines earlier at :6518, outside the
            // statement this inventory reads, so the write really did carry the discriminator --
            // which is why LIMIT 1 in this class docblock cuts both ways and is worth reading
            // before acting on any number here. The paired READ at :6522 did filter on
            // `store_id` and was correctly counted as aware. It was kept in the list rather
            // than special-cased, because an inventory with hand-carved exceptions stops being
            // reproducible.
            //
            // WHAT THE TENANCY READING COULD NOT SEE. The discriminator was present and the
            // SUBSCRIBER was not: `$values['user_id']` came from `$request->user_id`, so a
            // storefront shopper chose whose back-in-stock push to enlist, and
            // `notify_users.user_id` is a foreign key to `users`, which makes a customer's own
            // id unstorable there. A store predicate on that insert would have been a correct
            // predicate on an incorrect row. The handler now refuses; the feature waits on the
            // S22 schema decision in docs/security/P01-SECURITY-WORK-QUEUE.md. A per-table
            // count can only ever be a lower bound on the exposure -- this is what that limit
            // looks like in practice.
            // `settings` IS THE REAL ONE, and it is the widest surface in the codebase: read on
            // every page render through getAdminAllSetting() (app/Helper/helper.php:350-382).
            // It is also why Setting is NOT allowlisted. The five sites (nine before P1-SEC-29):
            //     app/Models/Utility.php:830                      (Utility::cookies(), filtered
            //                                                      on created_by, not store_id --
            //                                                      the cookie-consent bleed
            //                                                      already detailed in
            //                                                      ResidualTenancyExposureTest)
            //     (app/Providers/StoreRedirectServiceProvider.php:30, :31 and
            //      app/Providers/ViewServiceProvider.php:89, :90 -- the host lookups -- were here
            //      until P1-SEC-29 moved them into App\Services\HostClaims, which resolves a row
            //      only when its own store has the matching flag on; four sites fewer, five left)
            //     app/Http/Controllers/AITemplateController.php:52
            //     packages/workdo/Donation/.../DonationController.php:187
            //     packages/workdo/PartialPayments/.../PartialPaymentsController.php:459, :470
            /* OPS-001 (2026-11-26): a SIXTH, and it is not one of the five above.
               `SaasOperationsProbe` counts the gateway on/off rows holding a value that is neither
               `on` nor `off` -- the disagreement between the settings WRITER (which stores only
               those two literals) and most of the product's READERS (which test the row for
               emptiness and therefore read anything else as switched ON). The figure is that
               disagreement existing in the data ACROSS the platform, which per-store would say
               nothing at all. It selects no `value` column, so it reads no credential, and its
               only reader is the operator-only operations screen. */
            /* LANE M, `P01-LEDGER-SEC-32` (c)/(d): FOUR primary-key writes, one in
               `HostControlProof::put()` and three in `HostClaimRelease`, each keyed on the id of a
               row the SAME METHOD read three lines earlier under `->where('store_id', $storeId)`.
               The release DELETE is store-less for a different and deliberate reason: owner
               decision `D4` makes forced release operator-only, so the gate is IDENTITY
               (`users.type`, checked in the service, in both controller actions and on the route)
               and a `store_id` predicate would make the one action that service exists to perform
               impossible. All four declared by name in
               `ServiceLayerRawQueryInventoryTest::STORE_LESS_BY_DESIGN`. Re-measured here. */
            'settings' => 10,
            /* NEW [2026-12-19, `SHIP-ZONES`/`P05-19` integration reconciliation]: `shipping_methods`
               joins this list because `Api\ShippingZoneApiController::methodNames()` reads it with
               `->whereIn('zone_id', $zoneIds)` and NO `store_id` predicate, even though the column
               exists. ONE statement, and it is confined rather than exposed: `$zoneIds` is plucked
               from `DB::table('shipping_zones')->where('store_id', $storeId)` one method earlier
               (`$storeId` from `AdminApiStore::forPrincipal()`, never request input), so only this
               store's zones' methods are read. The parent-chain confinement is the same shape
               `coupons` and `orders` carry above; adding `->where('store_id', $storeId)` to the read
               would make it self-contained and is a safe future hardening, recorded not applied
               because the zone_id scope already confines it. */
            'shipping_methods' => 1,
            // `order_refunds` => 1 (P1-ORD-12): OrderDocumentAccessGuard::handle() maps a refund id to its order id so that the ORDER's ownership is
            // what gets judged; it returns no refund data to anyone.
            // `store_devices` -- app/Services/StoreNotificationService.php:195. Push-notification
            // device tokens, read with no store predicate. One statement, genuinely unscoped.
            'store_devices' => 1,
            // `store_order_financials` => 3 IS NEW WITH GATE F (2026-11-02), it is the only one of
            // the four newly-declared tables that belongs in THIS list, and it is a MONEY table --
            // so the three statements are named individually and the reading is given rather than
            // left to a reader.
            //
            // All three are in app/Services/OrderFinancialService.php, and all three are the same
            // shape -- an UPDATE keyed on the primary key:
            //     :272  ->where('id', $financial->id)->update(['payment_status' => $orderStatus, ...])
            //     :350  ->where('id', $financial->id)->update(['payment_status' => 'paid', ...])
            //     :519  ->where('id', $financial->id)->update(['payment_status' => 'unpaid', ...])
            //
            // THIS IS NOT A NEW FINDING AND MUST NOT BE REPORTED AS ONE. It is the SAME latent
            // defect the GATE F integration already recorded from independent review:
            // markFinancialAsPaid()/markFinancialAsUnpaid() resolve a financial row by `id` alone,
            // with no store predicate, and are safe only because their single web caller
            // (StoreFinanceController) scopes first -- a caller-dependent invariant that nothing
            // enforces. The one-line hardening is named in the test that drives the unscoped form
            // directly. What GATE F changed is only that the census can now SEE it.
            //
            // CORRECTED ON 2026-11-02, TWICE, BY INDEPENDENT REVIEW -- and both corrections are
            // kept visible because this is a money table and the first version of this note was
            // confidently wrong in two places.
            //
            // (1) THE COUNT IS 5, NOT 3. The first version said 3 and named only the three UPDATEs.
            // 3 was what the scanner saw, not what the table has: two more store-LESS reads were
            // invisible because they write `DB::table(` and the table name on separate lines --
            // OrderFinancialService.php:289 and :402, both
            // `->where('id', $financialId)->lockForUpdate()->first()`. The scanner now sees them
            // (see literalTableSites()), and they are the two that matter most, because every
            // wallet movement in markFinancialAsPaid()/markFinancialAsUnpaid() derives from the row
            // they resolve. That is F219, already recorded and contained by its single web caller
            // scoping first -- a caller-dependent invariant nothing enforces, with the one-line
            // hardening named in the test that calls the unscoped form directly. NOT a new finding,
            // and not reported as one.
            //
            // (2) THE SINGLE-ROW GUARANTEE IS THE PRIMARY KEY'S, NOT THE UNIQUE KEY'S. The first
            // version credited it to `uq_store_order_financial_order`. That key is UNIQUE on
            // `order_id`; an `->where('id', ...)` update is bounded by the PRIMARY KEY on `id`. The
            // unique key underwrites a different thing -- one P&L row per order -- which is what
            // the two store-AWARE lookups at :28 and :228 rest on. Getting that backwards is the
            // kind of error that makes a correct conclusion unreliable.
            //
            // WHAT STILL BOUNDS THE THREE UPDATES. They return no rows to any caller: their only
            // output is an affected-row count, and the primary key makes that count at most one --
            // the row whose id the caller supplied. A predicate here would not change which row a
            // correct call writes; it would refuse an incorrect one.
            'store_order_financials' => 5,
            /* `support_conversions` => 1 — NEW ON 2026-12-05 WITH `SUPPORT-001`'s SLA STATE (lane
               B), AND IT IS THE ONLY ENTRY IN THIS LIST WHOSE REASON IS PARTLY ABOUT DATA RATHER
               THAN ONLY ABOUT THE CALLER. That is why it is spelled out rather than listed.

               THE STATEMENT. `SupportTicketAssignments::firstMerchantResponseAt()` reads a
               ticket's replies, ordered, selecting `sender` and `created_at` ONLY, to find when
               the merchant first answered — which is what the SLA state is computed from. No
               message body, no customer, no money, no email.

               WHY IT MUST STAY UNSCOPED, both halves, and the second is the one a reader will not
               guess:

                 1. THE CALLER HAS ALREADY CONFINED THE TICKET.
                    `SupportTicketController` resolves it through
                    `confineToTenant(SupportTicket::query(), $storeIds)->find($id)` and REFUSES on
                    null at all four reaching sites, so the id handed to the service is the
                    principal's own. That is a caller-dependent invariant, so it is RATCHETED —
                    `ServiceLayerRawQueryInventoryTest::test_every_support_assignment_caller_confines_the_ticket_first`
                    pins both the caller list and the confinement shape, and fails if a second
                    caller appears or a `SupportTicket::find($id)` replaces the predicate (which is
                    NOT equivalent: `null_tenant => 'open'` makes the global scope add nothing for
                    a principal that resolves no tenant).
                 2. THE COLUMN IS NOT RELIABLE ON OLD ROWS. Before `conversion_store()` was fixed,
                    `support_conversions.store_id` held the ACTOR's store — `null` for an
                    unresolved staff member and `1` for the operator. So a `where('store_id', …)`
                    here would silently DROP those legacy replies and compute the SLA from a
                    shorter history: it would report a BREACH against a merchant who did answer.
                    Adding the predicate would be a visible, wrong product change, and the service's
                    own docblock carries that measurement.

               WHAT WOULD MAKE THIS A FINDING: a caller that takes the ticket id from request input
               without confining it. The ratchet above is the thing that would say so. */
            'support_conversions' => 1,
        ], $discriminated, 'The set of tenant-discriminated tables reached by raw SQL without a '
            . '`store_id` predicate changed. Each statement here is an unconstrained cross-tenant '
            . 'query that NO global scope can reach; the remedy is an explicit predicate at the '
            . 'call site, in files this workstream does not own.');

        /*
         * THE PROPERTY `audit_logs`'S ENTRY RESTS ON, ASSERTED RATHER THAN WRITTEN DOWN.
         *
         * Its note argues the two statements are not a cross-tenant exposure because the caller is
         * not a tenant: both are inside a console command, reached by no HTTP route and no
         * authenticated principal. If either ever appears in a controller, a middleware or a
         * service reachable from a request, that argument stops being true at that moment -- and
         * this fails, which is the correct outcome. Do NOT answer a failure here by adding a
         * `store_id` predicate: reason 2 of the note above explains why that would hide rows
         * rather than protect them.
         */
        $auditOutsideConsole = [];

        foreach ($discriminatedSites['audit_logs'] ?? [] as $site) {
            if (! str_starts_with($site, 'app/Console/Commands/')) {
                $auditOutsideConsole[] = $site;
            }
        }

        $this->assertSame([], $auditOutsideConsole, 'An unscoped raw `audit_logs` statement is no '
            . 'longer inside a console command. The entry for it in the list above is justified '
            . 'ONLY by the caller not being a tenant, so that justification must be re-read before '
            . 'this assertion is changed -- and the remedy is not a `store_id` predicate, which '
            . 'would drop the null-attributed operator rows the gap report exists to count.');

        $this->assertSame([
            // TABLES WITH A `store_id` COLUMN THAT IS NOT A STORE SYRIA TENANT DISCRIMINATOR.
            //
            // Read the branch above for why this bucket exists. In one line: these columns hold
            // **Zid's own merchant id**, written from Zid's API at ZidOAuthController.php:80-83,
            // which is why none of the three carries a foreign key to `stores`. A `store_id`
            // predicate on any statement here would not be a tenant predicate; it would compare a
            // vendor's identifier to a vendor's identifier.
            //
            // THESE STATEMENTS ARE COUNTED, NOT EXCUSED. All thirteen are named below, and the
            // reason each is not a Store Syria cross-tenant exposure is the same reason the
            // `customers` affiliate-code backfill in the list above is not one: the caller is not
            // a tenant. Every one of the thirteen is inside a CONSOLE COMMAND, reached by no HTTP
            // route and by no authenticated principal -- and the assertion below this list proves
            // that mechanically rather than leaving it to this prose.
            //
            // ONE WORD IN THAT SENTENCE WAS WRONG WHEN FIRST WRITTEN, AND IT MATTERED: it said
            // "SCHEDULED console command". `zid:process-events` IS scheduled
            // (routes/console.php:9, `->everyMinute()`), but `zid:refresh` -- which owns both
            // `zid_stores` sites -- is scheduled NOWHERE. That line is the only
            // `Schedule::command` in the repository. So the `zid_stores` statements run only when
            // somebody types the command, and citing a control that does not exist is exactly the
            // error this census exists to prevent. Found by independent review.
            //
            // `zid_events` => 2 -- app/Console/Commands/ZidProcessEvents.php
            //     :47  ->whereNull('processed_at')->orderBy('id')->limit(200)->get()
            //     :57  ->where('id', $e->id)->update(['processed_at' => now()])
            //   The queue drain. :47 claims up to 200 unprocessed webhook events across every
            //   linked Zid merchant -- which is the command's purpose -- and :57 marks one
            //   processed by primary key.
            //
            //   AND THE WRITE SIDE IS NOT IN THIS CENSUS AT ALL, which the first version of this
            //   note got wrong by saying the ingest is "counted as aware". It is counted by
            //   nothing: the ingest is `routes/web.php`, and BOTH scans in this class read only
            //   `app/` and `packages/` (`foreach (['app', 'packages'] as $dir)`). `routes/` is
            //   outside the population. What covers that statement instead is direct --
            //   tests/Feature/Security/ZidWebhookSecretTest, eleven tests over the credential gate
            //   and the destructive write behind it.
            'zid_events' => 2,
            // `zid_orders` => 9 -- all in app/Console/Commands/ZidProcessEvents.php
            //     :90   ->where('zid_order_id', $o['id'])->exists()
            //     :94   ->where('zid_order_id', $o['id'])->update($data)
            //     :96   ->insert($data + ['zid_order_id' => $o['id'], ...])
            //     :107  ->where('parcel_status','pending')->where('attempts','<',5)->limit(50)->get()
            //     :165, :174, :186, :203, :231  ->where('id', $order->id)->update([...])
            //   :90/:94/:96 are keyed on `zid_order_id`, which carries a GLOBAL unique key
            //   (`zid_orders_zid_order_id_unique`), so each names exactly one row platform-wide.
            //   THAT IS A BOUND ON ROW COUNT AND NOT ON OWNERSHIP, and the first version of this
            //   note overstated it as "a stronger guarantee than a predicate" -- corrected after
            //   review. It means the statement cannot fan out; it says nothing about whose row it
            //   reaches. :107 is the dispatch queue, deliberately platform-wide. The five
            //   remaining are status and error updates keyed on the primary key of a row :107 just
            //   returned.
            //   AND THE ONE THING THAT IS NOT IN THIS LIST: the two live HTTP sites,
            //   DeliverySyriaStatusController.php:128 and :240, DO carry `store_id` and are
            //   counted as aware above. They are also the already-recorded finding that the
            //   endpoint compares `stores.id` integers to this varchar and therefore FAILS CLOSED
            //   -- recorded in that controller's test, not reopened here.
            'zid_orders' => 9,
            // `zid_stores` => 2 -- app/Console/Commands/ZidRefreshTokens.php
            //     :14  $query = DB::table('zid_stores');            (every linked merchant)
            //     :36  ->where('id', $s->id)->update([... tokens ...])
            //   The OAuth-token refresh. It MUST see every linked merchant or tokens expire, and
            //   :36 writes one row by primary key. NOT SCHEDULED -- see the correction above:
            //   `zid:refresh` appears in no `Schedule::command`, so nothing renews these tokens
            //   automatically. That is a separate, already-recorded defect and is named here only
            //   because this note used to assert the opposite.
            //
            //   THE OTHER FIVE SITES ON THIS TABLE ARE COUNTED AS AWARE, AND ONE OF THEM SHOULD
            //   NOT BE -- stated because a count that hides a false negative is worse than a
            //   bigger count. The five are Zid.php:11, Zid.php:25,
            //   DeliverySyriaStatusController.php:174, ZidOAuthController.php:83 and
            //   ZidProcessEvents.php:128. Four genuinely filter. `Zid.php:25` is
            //       return DB::table('zid_stores')->pluck('store_id');
            //   which reads EVERY linked merchant and is classified aware only because the column
            //   NAME appears in the statement text -- this scanner tests for the substring
            //   `store_id`, not for a predicate. It is the same shape as the `notify_users`
            //   precedent recorded in the list above, in the opposite direction, and it is why
            //   that note ends "a per-table count can only ever be a lower bound on the
            //   exposure". The call is a platform-wide list by design (its own Arabic comment
            //   reads "the numbers of all linked stores") and its one caller is the unscheduled
            //   refresh command, so it is not an exposure -- but it is not evidence of scoping
            //   either, and the census should not be read as saying it is.
            'zid_stores' => 2,
        ], $foreignNamespace, 'The set of tables whose `store_id` is NOT a Store Syria tenant '
            . 'discriminator changed. Do not resolve a failure here by adding a `store_id` '
            . 'predicate: in every measured case the column holds a foreign vendor\'s identifier, '
            . 'so such a predicate would be a correct-looking filter on the wrong namespace. '
            . 'Read the classification branch above first.');

        // THE ONE PROPERTY THE BUCKET ABOVE RESTS ON, ASSERTED RATHER THAN WRITTEN DOWN.
        //
        // Every note in that list argues the same thing: these statements are not a Store Syria
        // cross-tenant exposure because the caller is not a tenant -- each one is inside a console
        // command, reached by no HTTP route and no authenticated principal. That is the load-bearing
        // claim, and until now it lived only in a comment. Independent review asked for it to be
        // machine-checked, and it was right to: the first version of that same comment asserted a
        // SCHEDULE that does not exist.
        //
        // If a Zid statement ever appears in a controller, a middleware or a service reachable from
        // a request, this fails -- and it should, because every "not an exposure" note above stops
        // being true at that moment.
        ksort($foreignNamespaceSites);

        $outsideConsole = [];

        foreach ($foreignNamespaceSites as $table => $sites) {
            foreach ($sites as $site) {
                if (! str_starts_with($site, 'app/Console/Commands/')) {
                    $outsideConsole[] = $table . ' -> ' . $site;
                }
            }
        }

        $this->assertSame([], $outsideConsole, 'An unscoped statement on a foreign-namespace '
            . '`store_id` table is NO LONGER inside a console command. Every "this is not an '
            . 'exposure" note in the list above rests on exactly that -- the caller is a command, '
            . 'not a tenant -- so each of those notes must be re-read before this assertion is '
            . 'updated. Do not add a `store_id` predicate instead: the column holds Zid\'s own '
            . 'merchant id.');

        $this->assertSame([
            // MEASURED, not assumed from the name. `currency` has a migration in
            // database/migrations and does not declare `store_id`, so its unscoped statements
            // are not tenancy findings -- exactly the distinction that stops this inventory
            // inflating the exposure. `currency` is a platform rate table.
            //
            // `order_billing_details` USED TO BE LISTED HERE and is not any more. It is not
            // reclassified: it has simply left the population this list describes, because it
            // no longer has ANY unscoped raw statement. Its only one was deleted with
            // ChatwootOrderNotificationService in 1bd56358 (see the per-table breakdown above).
            // It still has no `store_id` column, so if a new unscoped statement on it ever
            // appears it belongs back here -- and the per-table ratchet will say so first.
            /* OPS-001 (2026-11-26): `cache`, `failed_jobs` and `jobs` -- THE FRAMEWORK'S OWN
               TABLES, and NOT tenancy findings for the most basic reason available: none of them
               declares a `store_id`, so a predicate is not expressible rather than omitted.
               `jobs` and `failed_jobs` come from `0001_01_01_000002_create_jobs_table.php` and
               `2019_08_19_000000_create_failed_jobs_table.php`, `cache` and `sessions` from
               Laravel's own skeleton migration. They are read by `SaasOperationsProbe` for the
               `/platform/operations` screen, which is the queue depth, the failure history and the
               row counts of the two database-backed stores -- a question about the machine every
               tenant shares rather than about any one of them. Every statement is a count, a min,
               a max or a distinct list of queue NAMES; none returns a row of anybody's data.
               `sessions` is listed with them below, in alphabetical order. */
            /* NEW [2026-12-21, PHASE 07 APP BUILDER, Amendment 04], AND NEITHER IS A TENANCY FINDING
               -- measured, not inferred. Both App Builder child tables genuinely have NO `store_id`
               column, so a tenant predicate is not expressible here; it is not omitted. Their
               confinement is the PARENT row, proved one call earlier, and that is asserted elsewhere
               rather than written down here:

               `app_studio_export_events` -- `AppStudioBuildService::recordEvent()` inserts a state
               row keyed on `export_id`. An export belongs to an `app_studio_projects` row that DOES
               carry `store_id` and that the caller resolved through `AppStudioProjectService`
               (which `abort()`s 403 on a store mismatch, because `null_tenant => 'open'` adds no
               predicate for an operator principal). A `store_id` on the event would be a
               denormalised copy that could drift from its parent's.

               `app_studio_revision_assets` -- `AppStudioExportRunner::materialiseBundle()` reads the
               bound assets of ONE revision, keyed on `revision_id`; the revision belongs to the
               project the export job was created for. `isSafeRelative()` is a second path-traversal
               guard before any byte is written.

               The third App Builder raw table, `app_studio_assets`, is NOT here: its one statement
               names `store_id` (the D-019 cross-store uniqueness probe), so it has no unscoped site
               and never enters this test's loop. */
            'app_studio_export_events',
            'app_studio_revision_assets',
            'cache',
            'currency',
            // NEW WITH P1-INV-20, AND NOT A TENANCY FINDING -- measured, not inferred from the
            // name. `email_templates` genuinely has no `store_id` column: it discriminates on
            // `created_by`, which is the OWNER, the same shape as the `owner_menu*` tables below.
            // So no global scope was ever expected to reach it and nothing about its being
            // unscoped here is a cross-tenant read surface.
            //
            // Its one unscoped statement is LotteryMailTemplatePrerequisite's insert, which sets
            // `created_by` from `auth()->user()->id` -- never from request input -- so the row
            // lands under the authenticated merchant and nowhere else. That derivation is the real
            // control and it is pinned per-site in
            // tests/Feature/Tenancy/OwnedPathRawQueryInventoryTest.
            //
            // WORTH RECORDING AGAINST THIS ENTRY: the module's own read of this table IS a
            // cross-tenant one. LotteryPrizesController::sendOwnerEmailTemplate:715 is
            // `EmailTemplate::where('name', 'LIKE', $emailTemplate)->first()` with no
            // `created_by`, so on a populated install the mail body and the store slug inside it
            // can come from another tenant's template. It is Eloquent, so it is not in THIS
            // inventory's population at all -- and it has no host-side seam (a static call from
            // inside vendored controllers; the only lever, a global scope on the shared
            // App\Models\EmailTemplate, would reach every module's template reads and the
            // operator's own management screens). Recorded as an upstream item on #67 rather than
            // left for the next reader to rediscover from this row.
            'email_templates',
            'failed_jobs',   // OPS-001, see the note above 'cache'.
            'jobs',          // OPS-001, see the note above 'cache'.         // owner-discriminated, like owner_menus below
            'migrations',
            /* `P04-P2-02` (2026-12-06). **THIS TABLE HAS NO `store_id` COLUMN**, and this is the
               LIVE MIGRATED SCHEMA saying so rather than a migration read by hand -- the reading
               that was done first, and that the per-table row above records, is confirmed here by
               the instrument. So its three unscoped statements CANNOT carry a tenant predicate of
               their own: the only one available is the one its single scoped sibling uses, a join
               onto `orders` to borrow `orders.store_id`. It holds `applied_discount_amount`, i.e.
               the refund entitlement cap, so this is the table where a duplicate costs money --
               which is what `coupon:duplicate-redemptions` section [B] exists to find. */
            'order_coupon_details',              // platform
            // THE LANDINGPAGE owner_menu* TABLES, MOVED HERE FROM THE UNDECLARED-SCHEMA LIST
            // BELOW because they now EXIST. They were absent only because of
            // NEW-ADDON-SCHEMA-02, and app/Providers/PackageServiceProvider.php now registers
            // every addon's on-disk migrations from the loader, so the six stranded migrations
            // run and these three tables are declared. This list is where the previous
            // assertion message said they must land, and the classification was re-read rather
            // than assumed:
            //
            // NOT A TENANCY FINDING, and measured rather than inferred from the names. These
            // are the PLATFORM OWNER's landing-page navigation, not store data. `owner_menus`
            // and `owner_menu_settings` discriminate on `created_by`; `owner_menu_items` hangs
            // off `owner_menus` by a `menu_id` foreign key and carries no tenant column by
            // design. None declares `store_id`, so no global scope was ever expected to reach
            // them.
            //
            // Every unscoped raw statement on all three is an INSERT in one seeder --
            // packages/workdo/LandingPage/src/database/seeders/OwnerMenusTableSeeder.php:35,
            // :92 and :115 -- and a seeder is supposed to be cross-tenant, the same reasoning
            // this file already applies to the ProductAffiliate backfill on `customers`. The
            // one LIVE read is Eloquent and owner-pinned:
            // resources/views/layouts/guest.blade.php:96 does
            // `OwnerMenuSetting::where('created_by', 1)->first()` for the platform's own guest
            // layout, of which there is one, not one per store.
            //
            // So making these tables exist did not make a cross-tenant read surface visible;
            // it removed six stranded migrations and an HTTP 500 on /login. If a store-scoped
            // raw statement on any of them ever appears, the per-table ratchet above sees it
            // first.
            'owner_menu_items',
            'owner_menu_settings',
            'owner_menus',
            'personal_access_tokens',  // platform; tokens belong to a user, not a store
            /* OWNER RULING `J45` (2026-12-02). `plans` is the SaaS plan catalogue: a platform
               table with no `store_id`, the same category as `personal_access_tokens` above. Its
               one raw statement is an `exists()` asked by the operator about a plan number they
               typed into the announcement-audience form, behind `PlatformOperatorOnly` on the
               route and the same test again in the handler. It returns a boolean, never a row, and
               it is NOT the tenant check for a targeted announcement -- that is
               `AnnouncementAudience::reaches()` on the read side. */
            'plans',
            /* OPS-001 / `GAP-368` (2026-12-01). A third-party integration has no tenant, so the
               table declares no `store_id` column and its five raw reads are not tenancy findings.
               Read only behind `PlatformOperatorOnly`. */
            'platform_integration_failures',
            /* MOVED HERE FROM THE ABSENT-TABLE LIST BELOW ON 2026-12-17 [`GAP-367`], AND THE NOTE
               THAT USED TO SIT THERE PREDICTED THIS MOVE IN SO MANY WORDS.

               It read: *"`sessions` is in THIS list (tables the suite's database does not have) and
               not in the no-`store_id` list above, because the table genuinely does not exist.
               Measured: `grep -rln "create('sessions'" database/migrations/` is EMPTY"* -- and it
               closed with *"the day a migration for it lands, that test says so rather than silently
               passing."* `GAP-367` is that day:
               `database/migrations/2026_12_17_000100_create_sessions_table.php` now creates it,
               because `.env.example` ships `SESSION_DRIVER=database` and nothing created the table
               the shipped defaults point at.

               SO THE TABLE IS NO LONGER ABSENT AND IS CLASSIFIABLE, and it classifies HERE: the
               Laravel schema has no `store_id` on it in any version, so the one unscoped statement
               on it is not a tenancy finding. The statement is
               `SaasOperationsProbe::sessionRowCount()`'s `DB::table('sessions')->count()`, a
               platform-wide count by design, read only by the operator-only `/platform/operations`
               screen -- the same disposition the absent-table note gave it, reached now by
               measurement rather than by absence.

               AND NEITHER HALF OF THIS WAS SEEN BY THE CHANGE THAT CAUSED IT. `GAP-367` reddened
               this census AND `tests/Unit/Saas/PlatformOperationsMeasurementTest`'s absent-table
               case, the second in the BLOCKING Unit suite, and both were found by a lane working on
               an unrelated middleware. `tests/Feature/Tenancy` is in no lane's per-slice set --
               CLAUDE.md §3 records the same shape twice before this. */
            'sessions',
            'stores',                  // the tenant REGISTRY itself -- ownership, not scoping
            /* NEW ON 2026-12-07 [`SAAS-002`, lane p-h-saas]. **NO `store_id` COLUMN**, read from the
               live migrated schema: `subscription_cancellations` carries `user_id`, `cancelled_by`,
               `resumed_at` and timestamps -- a merchant's stop-at-end-of-term intent, which is an
               ACCOUNT fact, not a store one (there is no auto-renewal in this product). Its raw
               reads scope by `user_id` resolved from the authenticated account, so a predicate is
               not expressible rather than omitted. Not a tenancy finding. */
            'subscription_cancellations',
            /* `P04-P2-02` (2026-12-06). **NO `store_id` COLUMN**, read from the live migrated
               schema here and from the migration in the per-table row above: the table carries
               `user_id`, `coupon_id`, `amount`, `order_id`, `date_used` and timestamps. That is why
               eight of its nine raw statements name no tenant and why that is structural rather
               than an exposure -- the ninth gets a predicate only by joining `orders`. The coupon
               caps are counted on this table, so the confinement has to come from the PARENT
               coupon, which every call site resolves with an explicit `store_id` predicate. */
            'user_coupons',
            'user_email_templates',    // no store_id column: per-USER rows; P1-SEC-04's ownership rule compares the row's user to the caller's tenant
            'users',                   // no store_id column at all; see the DO-NOT-SCOPE list
        ], $notDiscriminated, 'A table moved between "has store_id" and "does not". That changes '
            . 'what the unscoped statements counted above mean, so re-read the classification '
            . 'above. A table ARRIVING in this list is not by itself a finding: it means a raw '
            . 'statement reached a table that carries no tenant discriminator at all, where the '
            . 'only confinement available is the parent row the statement is keyed on.');

        $this->assertSame([
            // `coupon_requests` is declared only by a PACKAGE module
            // (packages/workdo/PDFVouchers/src/database/migrations/..._create_coupon_requests_table.php),
            // and PackageServiceProvider loads a module's migrations only when it is listed in
            // `add_on_managers`, which is empty in a fresh database (NEW-ADDON-SCHEMA-03). So the
            // table is absent HERE while existing in production -- its three unscoped statements
            // are unclassified rather than cleared.
            // NEW WITH P1-INV-19. This table DOES carry a `store_id` column
            // (2024_09_18_070113_create_auction_product_bids_table.php:20, nullable + indexed) and
            // the one raw statement on it has no `store_id` predicate -- so it belongs in this
            // population, and listing it here is the accurate answer rather than an exemption.
            //
            // IT IS NOT A TENANCY FINDING, and the reason is the module's design rather than a
            // judgement call. AuctionBidIdentityGuard:143 reads `max('bid_amount')` keyed on
            // `product_id` to enforce "higher than the current highest bid", and it must ask the
            // same question the page asks (AuctionProductController:1568, :1635 use the identical
            // predicate) or it would refuse a bid the page invited. `product_id` is globally unique
            // because `Product` carries no effective scope at all, so the key does identify one
            // store's product; adding `store_id` would narrow the maximum to one store's rows while
            // the page still showed the global one, and the guard and the page would disagree.
            //
            // What makes the WRITE safe is not a predicate on this read: it is that the bid's
            // `store_id` and `customer_id` are derived from the product row and the authenticated
            // principal, pinned in OwnedPathRawQueryInventoryTest.
            'auction_product_bids',
            // `campaigns` and `helpdesk_tickets` (P1-SEC-04's ModuleAdministrativeRouteGuard reads each row's owner) are declared only by their
            // PACKAGE module's migrations, like `coupon_requests`: absent from a fresh database until the module is in `add_on_managers`.
            'campaigns',
            // NEW WITH P1-SEC-86, and here for the same reason `campaigns` is: `cost_setting` is
            // declared only by the Campaigns module's own migration, and PackageServiceProvider
            // runs a module's migrations only when it is listed in `add_on_managers`, which is
            // empty in a fresh database. So the table does not exist under this suite, and the
            // one raw statement on it cannot be classified by whether it carries a `store_id`
            // predicate -- it could not, the table has no such column. Listing it here is the
            // accurate answer rather than an exemption.
            //
            // IT IS NOT A TENANCY FINDING: the statement IS the tenancy control. It counts the
            // rows a caller named that their merchant tenant root owns, and the request is refused
            // unless every id is accounted for. See the `cost_setting` row in the per-table
            // assertion above, and the per-site classification in OwnedPathRawQueryInventoryTest.
            'cost_setting',
            'coupon_requests',
            'helpdesk_tickets',
            // NEW WITH P1-INV-21, and it belongs HERE rather than in the no-store_id list above --
            // which is where I put it first, and the assertion was right to reject that.
            // `lottery_settings` DOES carry `store_id`
            // (2024_10_21_070929_create_lottery_settings_table.php:29), so it is tenant-
            // discriminated, and the one raw statement on it carries no store predicate.
            //
            // NOT A TENANCY FINDING. EnforceLotteryTicketPrice reads `ticket_price` for the
            // ticket's own `lottery_id` BY PRIMARY KEY, which is already unique; the only
            // `store_id` the listener could add to that predicate is the one on the model it is
            // correcting, i.e. the untrusted side. Classified per-site as 'derivation' in
            // tests/Feature/Tenancy/OwnedPathRawQueryInventoryTest, where its controls are pinned.
            'lottery_settings',
            /* `sessions` WAS HERE FROM OPS-001 (2026-11-26) UNTIL 2026-12-17 and has MOVED to the
               no-`store_id` list above, where its full note now lives. `GAP-367` created the table
               the shipped defaults point at, so it is no longer one the suite's database lacks.
               The entry is DELETED rather than updated -- CLAUDE.md §3's rule about a duplicated
               figure applies to a duplicated disposition: a second copy here, however carefully
               worded, is a second thing to keep in step. */
            /* NEW ON 2026-11-26 [PRICE-006, the integration reconciliation], and here for exactly
               the reason `coupon_requests`, `campaigns` and `cost_setting` are: `wholesale_products`
               is declared only by a PACKAGE module
               (packages/workdo/WholesaleProduct/src/database/migrations/..._create_wholesale_products_table.php),
               and PackageServiceProvider runs a module's migrations only when it is listed in
               `add_on_managers`, which is empty in a fresh database (NEW-ADDON-SCHEMA-03). So the
               table is absent HERE while existing in production, and its one unscoped statement is
               unclassified by THIS test rather than cleared by it.

               IT IS NOT UNEXAMINED, which is the distinction this list exists to keep. The table
               does carry a `store_id` column, the statement carries no predicate on it, and the
               argument for why that is the engine-matching design rather than an omission is
               written in full beside the `wholesale_products` row in the per-table assertion above
               -- where the per-table ratchet will see a second statement the day one appears. */
            'wholesale_products',
            // `owner_menu_items`, `owner_menu_settings` and `owner_menus` USED TO BE LISTED
            // HERE. They are not absent any more: PackageServiceProvider registers each addon's
            // real on-disk migration directory, which fixes NEW-ADDON-SCHEMA-02, so the six
            // LandingPage migrations run and these three tables are declared. They are
            // reclassified, not dropped -- see the owner_menu* note in the list above for the
            // re-read classification and why it is not a tenancy finding.
            // `store_order_financials` AND THE THREE `zid_*` TABLES WERE LISTED HERE UNTIL GATE F
            // CLOSED ON 2026-11-02, and they are reclassified rather than dropped -- which is the
            // transition this assertion's own message asks a reader to make. All four now exist,
            // so their unscoped statements had to move into a classified list:
            // `store_order_financials` into the discriminated list above (with the three
            // OrderFinancialService sites named), and the three Zid tables into the
            // foreign-namespace list, because their `store_id` holds Zid's merchant id and not
            // `stores.id`. Making that move is what exposed the two-bucket defect in this very
            // test, so the transition did its job.
        ], $noSuchTable, 'A table appeared or disappeared from the undeclared-schema set. If one '
            . 'now EXISTS, re-run this suite: its unscoped statements must move into one of the '
            . 'two classified lists above and may be a newly visible tenancy finding.');
    }

    // -------------------------------------------------------------------------------------
    //  Measurement
    // -------------------------------------------------------------------------------------

    private const RAW_ENTRY_POINT_PATTERN = '/\\\\?DB::(table|select|insert|update|delete|statement|unprepared)\s*\(/';

    private const LITERAL_TABLE_PATTERN = '/\\\\?DB::table\s*\(\s*[\'"]([a-zA-Z0-9_]+)[\'"]/';

    /**
     * `DB::table(` with NOTHING after the opening parenthesis -- the table name is on the next
     * line. See the branch in literalTableSites() for what this closes and what was measured.
     */
    private const OPEN_TABLE_CALL_PATTERN = '/\\\\?DB::table\s*\(\s*$/';

    /** @return array<int, string> */
    private function rawEntryPoints(string $dir): array
    {
        $sites = [];

        foreach ($this->phpFiles($dir) as $file) {
            foreach ($this->codeLines($file) as $number => $line) {
                if (preg_match(self::RAW_ENTRY_POINT_PATTERN, $line)) {
                    $sites[] = $file . ':' . $number;
                }
            }
        }

        return $sites;
    }

    /**
     * @return array<string, array{all: array<int, string>, unscoped: array<int, string>}>
     */
    private function literalTableSites(): array
    {
        $byTable = [];

        foreach (['app', 'packages'] as $dir) {
            foreach ($this->phpFiles($dir) as $file) {
                $lines = file(base_path($file)) ?: [];

                foreach ($this->codeLines($file) as $number => $line) {
                    $table = null;

                    if (preg_match(self::LITERAL_TABLE_PATTERN, $line, $match)) {
                        $table = $match[1];
                    } elseif (preg_match(self::OPEN_TABLE_CALL_PATTERN, $line)) {
                        // THE TABLE NAME ON A CONTINUATION LINE. This branch is NEW on 2026-11-02
                        // and it is a correction to the MEASUREMENT, not to a count.
                        //
                        // LITERAL_TABLE_PATTERN requires `DB::table(` and the quoted name on the
                        // SAME line, and the scan is line by line, so a call written
                        //
                        //     $financial = DB::table(
                        //         'store_order_financials'
                        //     )->where('id', $financialId)->lockForUpdate()->first();
                        //
                        // was invisible to this census -- while RAW_ENTRY_POINT_PATTERN, which does
                        // not look for the name at all, counted it. So the two sibling tests
                        // disagreed by construction and neither said so.
                        //
                        // MEASURED ACROSS app/ AND packages/: exactly THREE sites are written this
                        // way, and all three are on `store_order_financials` --
                        // OrderFinancialService.php:289 and :402, both store-LESS
                        // `->where('id', ...)->lockForUpdate()` reads, and
                        // StoreFinanceController.php:545, which does carry `store_id`. Two of the
                        // three hidden sites were therefore the money reads this census exists to
                        // surface, which is why the blind spot is closed rather than documented.
                        //
                        // Found by independent review of the wave-4 census change, which checked
                        // the number instead of accepting it.
                        $next = $lines[$number] ?? '';   // $lines is 0-indexed, so this IS the next line

                        if (preg_match('/^\s*[\'"]([a-zA-Z0-9_]+)[\'"]/', $next, $continued)) {
                            $table = $continued[1];
                        }
                    }

                    if ($table === null) {
                        continue;
                    }

                    $site = $file . ':' . $number;

                    $byTable[$table]['all'][] = $site;

                    if (! str_contains($this->statementAt($lines, $number - 1), 'store_id')) {
                        $byTable[$table]['unscoped'][] = $site;
                    }
                }
            }
        }

        foreach ($byTable as $table => $info) {
            $byTable[$table]['unscoped'] = $info['unscoped'] ?? [];
        }

        ksort($byTable);

        return $byTable;
    }

    /**
     * The whole statement starting at $index: that line plus following lines up to the first `;`.
     * Capped at 25 lines so a file without a semicolon cannot read to the end of itself.
     *
     * @param  array<int, string>  $lines
     */
    private function statementAt(array $lines, int $index): string
    {
        $statement = $lines[$index] ?? '';

        for ($i = $index + 1; $i < min($index + 25, count($lines)); $i++) {
            if (str_contains($statement, ';')) {
                break;
            }

            $statement .= $lines[$i];
        }

        return $statement;
    }

    /**
     * Executable lines of a file, keyed by 1-based line number. Comment and docblock lines are
     * skipped so that a docblock mentioning `DB::table()` -- including this very class's -- is
     * documentation rather than a counted query.
     *
     * @return array<int, string>
     */
    private function codeLines(string $relative): array
    {
        $lines = file(base_path($relative)) ?: [];
        $code = [];

        foreach ($lines as $index => $line) {
            $trimmed = ltrim($line);

            if ($trimmed === '' || str_starts_with($trimmed, '*') || str_starts_with($trimmed, '//')
                || str_starts_with($trimmed, '/*') || str_starts_with($trimmed, '#')) {
                continue;
            }

            $code[$index + 1] = $line;
        }

        return $code;
    }

    /** @return array<int, string> relative paths */
    private function phpFiles(string $dir): array
    {
        $base = base_path($dir);

        if (! is_dir($base)) {
            return [];
        }

        $files = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = ltrim(str_replace(base_path(), '', $file->getPathname()), '/');
            }
        }

        sort($files);

        return $files;
    }
}
