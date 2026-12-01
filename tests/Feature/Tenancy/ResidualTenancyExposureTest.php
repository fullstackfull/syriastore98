<?php

namespace Tests\Feature\Tenancy;

use App\Scopes\StoreScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * WHAT TENANCY STILL DOES NOT COVER -- pinned as a test, not written up as prose.
 *
 * This is the brief's items 3 and 4. Both are inventories, and an inventory in a document is
 * wrong within a week. These assertions fail, loudly and by name, the moment the exposure
 * changes in either direction: a model added to the bulk-delete map, a model allowlisted, or a new
 * raw-SQL site added to the files this workstream owns.
 *
 * NOTHING HERE IS A FIX. It is a measurement of what is still open, deliberately kept adjacent to
 * the thing being measured so it cannot quietly drift out of date.
 *
     * ANCHOR DRIFT, 2026-11-16 (P4-F123): the six `SET FOREIGN_KEY_CHECKS` sites moved +38 in
     * app/Models/Utility.php when CustomerAuthCheck()'s docblock was written. VERIFIED site by site
     * that each new line holds the IDENTICAL statement (3368->3406, 3370->3408, 3393->3431,
     * 3395->3433, 3409->3447, 3411->3449), so this is a coordinate change and no raw-query entry
     * point moved. Same keying caveat as its sibling: `file:line` is a coordinate, not a fact.
 */
class ResidualTenancyExposureTest extends TestCase
{
    use RefreshDatabase;

    private const BULK_DELETE_CONTROLLER =
        'packages/workdo/BulkDelete/src/app/Http/Controllers/BulkDeleteController.php';

    // =====================================================================================
    //  ITEM 3 -- CROSS-TENANT BULK DELETION
    // =====================================================================================

    /**
     * The model map is READ FROM THE CONTROLLER'S OWN SOURCE, every time this test runs.
     *
     * Hand-copying it would make this test a snapshot of someone's reading rather than of the
     * code. The map is a local variable inside bulkDelete(), so reflection cannot reach it and
     * parsing the source is the only honest option.
     *
     * TWO SHAPES EXIST IN THAT FILE: `'key' => Model::class` for the always-present models
     * (resolved through the file's own `use` statements) and `'key' => 'Workdo\...\Model'` strings
     * for the addon models that loadConditionalModels() adds behind a `class_exists()` check.
     *
     * @return array<string, class-string> bulk-delete type key => fully qualified model
     */
    private function bulkDeleteModelMap(): array
    {
        $path = base_path(self::BULK_DELETE_CONTROLLER);

        $this->assertFileExists($path, 'The BulkDelete addon has moved; this inventory needs rewriting.');

        $source = (string) file_get_contents($path);

        $imports = [];
        preg_match_all('/^use\s+([A-Za-z0-9_\\\\]+);/m', $source, $useMatches);

        foreach ($useMatches[1] as $fqcn) {
            $imports[substr($fqcn, strrpos($fqcn, '\\') + 1)] = $fqcn;
        }

        $map = [];

        preg_match_all("/'([^']+)'\s*=>\s*([A-Za-z_\\\\]+)::class/", $source, $classConst, PREG_SET_ORDER);

        foreach ($classConst as $entry) {
            $short = ltrim($entry[2], '\\');
            $map[$entry[1]] = $imports[$short] ?? $short;
        }

        preg_match_all("/'([^']+)'\s*=>\s*'(Workdo\\\\[^']+)'/", $source, $strings, PREG_SET_ORDER);

        foreach ($strings as $entry) {
            $map[$entry[1]] = $entry[2];
        }

        return $map;
    }

    public function test_the_bulk_delete_map_is_larger_than_the_forty_models_previously_recorded(): void
    {
        $map = $this->bulkDeleteModelMap();

        // CORRECTION WITH EVIDENCE. Earlier notes in this project describe BulkDeleteController's
        // map as "a ~40-model map". Measured from the source it is 65 type keys over 61 distinct
        // model classes -- 38 unconditional plus 23 added by loadConditionalModels(). The
        // conclusion (an unconstrained delete over a wide model map) is unchanged; the number was
        // understated and is corrected here rather than repeated.
        $this->assertCount(65, $map, 'The bulk-delete type map changed size. Re-run this inventory '
            . 'and review each new entry before trusting the exposure lists below.');
        $this->assertCount(61, array_unique(array_values($map)));
    }

    /**
     * EXACTLY which models the global scope now constrains on the bulk-delete path, by name.
     *
     * BulkDeleteController.php:115 runs `$model::whereIn('id', $request->ids)->delete()` with no
     * tenant predicate at all, and :113 runs the `customer_id` variant for `abandoncart` and
     * `wishlist`. packages/ cannot be edited by this workstream, so the ONLY lever is which models
     * are scoped -- which is why this list is the deliverable.
     */
    public function test_the_bulk_delete_models_the_scope_now_protects_are_exactly_these_five(): void
    {
        $protected = [];

        foreach (array_unique(array_values($this->bulkDeleteModelMap())) as $class) {
            if (class_exists($class) && StoreScope::isAllowlisted($class)) {
                $protected[] = $class;
            }
        }

        sort($protected);

        // FIVE. It was three for one increment, because Cart and Customer had to be removed on
        // integration: every storefront read site filters them by a SLUG-resolved store id, so a
        // predicate derived from the actor's ADMIN store ANDed to zero rows and silently broke
        // the storefront for any web-guard principal. That condition no longer holds. The scope
        // now resolves the tenant PER CONTEXT -- on a storefront request the slug-resolved store
        // is admissible -- so those reads work and the two models are back, this time with the
        // authenticated-web-guard case driven explicitly rather than assumed.
        //
        // Evidence for the re-enablement, in the order it should be read:
        //   App\Scopes\StoreScope::resolveTenant()                     (the contexts)
        //   config/tenancy.php `storefront_tenant`                     (why additive)
        //   tests/Feature/Tenancy/StorefrontContextTenantResolutionTest (the resolver)
        //   tests/Feature/Tenancy/StorefrontContextModelIsolationTest   (the model matrix)
        //   tests/Feature/Tenancy/StorefrontWebGuardScopeTest           (the five exact sites)
        //
        // WHAT THIS BUYS ON THIS PATH SPECIFICALLY: BulkDeleteController.php:115 deletes
        // `customer` by bare id and :113 deletes `abandoncart` by `customer_id` -- not even by
        // id -- with no tenant predicate at all, so one merchant could clear another merchant's
        // carts for any customer id. Both are now constrained.
        $this->assertSame(
            [
                \App\Models\Cart::class,        // batch 3 (re-enabled)
                \App\Models\Customer::class,    // batch 3 (re-enabled)
                \App\Models\Menu::class,        // batch 1
                \App\Models\OrderRefund::class, // batch 2
                \App\Models\SupportTicket::class, // batch 1
            ],
            $protected,
            'The set of bulk-delete-reachable models that tenancy actually constrains has changed.'
        );
    }

    /**
     * EXACTLY which models remain deletable across the tenant boundary. This is the residual
     * exposure the brief asks to be reported precisely, by model.
     *
     * Every entry here has a `store_id` column -- so it COULD be scoped -- and is deliberately not
     * on the allowlist. The reason differs by group and the reason is the point:
     *
     *   PUBLIC STOREFRONT CONTENT (scoping blanks the shop for a signed-in merchant browsing
     *   another store, and buys nothing because anonymous visitors were never filtered):
     *     Blog, BlogCategory, Category, Faq, FlashSale, Page, Product, ProductAttribute,
     *     ProductBrand, ProductLabel, ProductQuestion, Tag, Testimonial
     *
     *   CHECKOUT / PRICING read on the storefront during an anonymous or customers-guard
     *   checkout: Coupon, Shipping, ShippingMethod, ShippingZone, Tax, TaxMethod
     *
     *   CUSTOMER-OWNED, written anonymously on the storefront: Contact (contact form),
     *   Newsletter (signup -- the control that has ALREADY been broken once here, when a brace
     *   move behind `auth` killed newsletter signup on every store), Wishlist
     *
     *   STRUCTURALLY UNSCOPABLE DESPITE THE COLUMN:
     *     Role       -- roles.store_id is NULLABLE and platform roles carry NULL
     *                   (laratrust_setup_tables.php:25); `store_id = ?` matches no NULL, so
     *                   scoping it would hide every platform role and take Laratrust down.
     *     PlanOrder  -- a SaaS subscription record, platform-level by nature.
     *
     *   NOT STOREFRONT CONTENT AND THEREFORE THE NEXT BATCH'S BEST CANDIDATE:
     *     Order -- deferred here only because it does not yet carry the BelongsToStore trait and
     *     its 37 admin-API call sites plus every payment-gateway callback need the same
     *     per-site audit the four batch-2 models got. Reported as OPEN, not as safe.
     *
     * TWENTY-FIVE, DOWN FROM TWENTY-SEVEN. Cart and Customer have LEFT this list -- they are
     * enforced again, and per this test's own failure message that move "needs its own
     * negative/positive isolation proof". It has one:
     * tests/Feature/Tenancy/StorefrontContextModelIsolationTest asserts every negative through
     * raw `DB::table()` so the scope cannot hide damage it failed to prevent, and asserts the
     * legitimate storefront and admin workflows still work. The condition that forced their
     * removal (one predicate serving five contexts) is gone, not waived -- see
     * App\Scopes\StoreScope::resolveTenant().
     */
    public function test_the_bulk_delete_models_still_exposed_are_exactly_these_twenty_five(): void
    {
        $exposed = [];

        foreach (array_unique(array_values($this->bulkDeleteModelMap())) as $class) {
            if (! class_exists($class)) {
                continue;
            }

            $table = (new $class())->getTable();

            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'store_id')) {
                continue;
            }

            if (! StoreScope::isAllowlisted($class)) {
                $exposed[] = $class;
            }
        }

        sort($exposed);

        $this->assertSame([
            \App\Models\Blog::class,
            \App\Models\BlogCategory::class,
            \App\Models\Category::class,
            \App\Models\Contact::class,
            \App\Models\Coupon::class,
            \App\Models\Faq::class,
            \App\Models\FlashSale::class,
            \App\Models\Newsletter::class,
            \App\Models\Order::class,
            \App\Models\Page::class,
            \App\Models\PlanOrder::class,
            \App\Models\Product::class,
            \App\Models\ProductAttribute::class,
            \App\Models\ProductBrand::class,
            \App\Models\ProductLabel::class,
            \App\Models\ProductQuestion::class,
            \App\Models\Role::class,
            \App\Models\Shipping::class,
            \App\Models\ShippingMethod::class,
            \App\Models\ShippingZone::class,
            \App\Models\Tag::class,
            \App\Models\Tax::class,
            \App\Models\TaxMethod::class,
            \App\Models\Testimonial::class,
            \App\Models\Wishlist::class,
        ], $exposed, 'The residual bulk-delete exposure changed. If a model LEFT this list it was '
            . 'allowlisted and needs its own negative/positive isolation proof; if one JOINED it, '
            . 'enforcement was removed.');
    }

    public function test_platform_global_bulk_delete_models_have_no_discriminator_to_scope_on(): void
    {
        // These eight are a DIFFERENT finding from the 25 above and must not be reported with
        // them: they have no `store_id` column at all, so no global scope can ever constrain
        // them. Country, State, City and Currency are platform reference data a merchant should
        // not be able to bulk-delete at all, and the remedy is an authorization check on the
        // BulkDelete route -- not tenancy. Recorded here so the distinction survives.
        $withoutDiscriminator = [];

        foreach (array_unique(array_values($this->bulkDeleteModelMap())) as $class) {
            if (! class_exists($class)) {
                continue;
            }

            $table = (new $class())->getTable();

            if (Schema::hasTable($table) && ! Schema::hasColumn($table, 'store_id')) {
                $withoutDiscriminator[] = $class;
            }
        }

        sort($withoutDiscriminator);

        $this->assertSame([
            \App\Models\City::class,
            \App\Models\Country::class,
            \App\Models\Currency::class,
            \App\Models\PlanCoupon::class,
            \App\Models\PlanRequest::class,
            \App\Models\PlanUserCoupon::class,
            \App\Models\State::class,
            \App\Models\UserCoupon::class,
        ], $withoutDiscriminator);
    }

    public function test_the_addon_models_in_the_map_cannot_be_measured_in_this_install(): void
    {
        // HONESTY, NOT A PASS. 23 of the 65 entries name addon model classes under `Workdo\`.
        // Their SOURCE FILES EXIST (e.g. packages/workdo/Helpdesk/src/app/Models/
        // HelpdeskTicket.php), but `Workdo\` is absent from composer.json's psr-4 block -- which
        // holds only App\, Database\Factories\, Database\Seeders\ and Easebuzz\ -- so
        // class_exists() is false here and loadConditionalModels() never adds them to the map.
        //
        // THAT IS A PROPERTY OF THIS WORKTREE, NOT OF PRODUCTION. On a deployment where those
        // addons are active the classes resolve, the entries join the map, and they are deleted by
        // bare id with no tenant predicate exactly like the 25 above. Their exposure is therefore
        // UNMEASURED here, which is not the same as zero, and is reported as such. composer.json
        // is another workstream's file and packages/ cannot be edited by this one, so this is
        // recorded rather than resolved.
        //
        // ====================================================================================
        //  AND IT IS A PROPERTY OF THE PROCESS, NOT JUST THE WORKTREE -- WHICH COST A GREEN RUN.
        // ====================================================================================
        //
        // `assertCount(23, ...)` was order-dependent and nobody knew until it broke. A test
        // elsewhere in the same PHPUnit process that enables a module through the production
        // loader -- `PackageServiceProvider::loadAddons()`, which calls `$loader->addPsr4()` --
        // registers that module's namespace for the REST OF THE PROCESS. Its models then resolve
        // here and the count drops. Measured: adding
        // tests/Feature/Security/ModuleOrderMutationGuardTest, which enables LotteryPrizes and
        // AuctionProduct, took this from 23 to 21, and the test PASSED in isolation and FAILED in
        // the full run. (tests/Feature/Security/OrderDocumentRouteResolutionTest had been doing
        // the same thing for AutomaticOrderPrinting all along without tripping it, only because
        // that module contributes no model to this map.)
        //
        // So the count is replaced by a claim that holds in BOTH orders: every recorded class is
        // either unresolvable, or its module's service provider has been registered in this
        // process -- which is the only way it could have become resolvable. That keeps the real
        // ratchet (a first-party model vanishing from the map, or an addon model quietly
        // appearing) while surviving the module-enabling tests the security suites need.
        $recorded = array_values(array_filter(
            array_unique(array_values($this->bulkDeleteModelMap())),
            fn ($class) => str_starts_with($class, 'Workdo\\')
        ));

        $this->assertCount(23, $recorded,
            "The set of addon model classes IN THE MAP changed -- this is the part that does not "
            . "depend on what resolved:\n  " . implode("\n  ", $recorded));

        /*
         * WHICH MODULE NAMESPACES THIS PROCESS HAS HAD REGISTERED -- READ OFF THE COMPOSER
         * AUTOLOADER, NOT OFF THE APPLICATION.
         *
         * The first version of this asked `$this->app->getLoadedProviders()` and was wrong for a
         * precise reason worth keeping: the Application is rebuilt for every test, so a provider
         * another test registered is gone by the time this one runs. What PERSISTS is the
         * autoloader -- `PackageServiceProvider::loadAddons()` calls `$loader->addPsr4()` on the
         * Composer ClassLoader singleton, which is process-global and survives every app
         * teardown. That is exactly the scope of the pollution, so it is the right thing to ask.
         */
        $loader = require base_path('vendor/autoload.php');
        $loadedModules = [];

        foreach (array_keys($loader->getPrefixesPsr4()) as $prefix) {
            if (str_starts_with($prefix, 'Workdo\\')) {
                $loadedModules[$prefix] = true;
            }
        }

        $unresolvable = [];
        $resolvedAnyway = [];

        foreach ($recorded as $class) {
            if (! class_exists($class)) {
                $unresolvable[] = $class;
                continue;
            }

            $prefix = preg_replace('/^(Workdo\\\\[^\\\\]+\\\\).*$/', '$1', $class);
            $resolvedAnyway[$class] = isset($loadedModules[$prefix]);
        }

        foreach ($resolvedAnyway as $class => $explained) {
            $this->assertTrue($explained,
                $class . ' resolves although no provider for its module was registered in this '
                . 'process. `Workdo\\` is absent from the psr-4 block of composer.json, so the only '
                . 'way that happens is someone adding it there -- in which case these entries '
                . 'join the bulk-delete map for real and their exposure is no longer unmeasured. '
                . 'Loaded module namespaces: [' . implode(', ', array_keys($loadedModules)) . ']');
        }

        // The floor: with nothing enabled all 23 are unresolvable, and each enabled module can
        // only account for the ones it owns. A class that resolves with NO explanation is caught
        // above; this catches the opposite, a first-party model that has fallen out of the map.
        $this->assertSame([], array_values(array_filter(
            $unresolvable,
            fn ($class) => ! str_starts_with($class, 'Workdo\\')
        )), 'A non-addon class is unresolvable, which means a first-party model in the map has '
            . 'gone missing.');
    }

    // =====================================================================================
    //  ITEM 4 -- RAW SQL, WHICH NO ELOQUENT GLOBAL SCOPE CAN EVER REACH
    // =====================================================================================

    /**
     * The files this workstream owns, for the raw-SQL scan below.
     *
     * @return array<int, string>
     */
    private function ownedPhpFiles(): array
    {
        $files = array_merge(
            glob(base_path('app/Models/*.php')) ?: [],
            glob(base_path('app/Models/Concerns/*.php')) ?: [],
            glob(base_path('app/Scopes/*.php')) ?: [],
            [base_path('app/Helper/helper.php')]
        );

        sort($files);

        return $files;
    }

    /**
     * Every raw query-builder entry point in the owned files, as `relative/path.php:line`.
     *
     * `DB::table()`, `DB::select()` and friends bypass Eloquent entirely, so NO global scope
     * reaches them -- proven by execution, not assumed, in
     * EnforcedModelIsolationTest::test_raw_db_table_queries_bypass_the_scope_entirely. The remedy
     * at such a site is always an explicit predicate at the call site.
     *
     * @return array<int, string>
     */
    private function rawSqlSites(string $pattern): array
    {
        $sites = [];

        foreach ($this->ownedPhpFiles() as $file) {
            $relative = ltrim(str_replace(base_path(), '', $file), '/');
            $lines = file($file) ?: [];

            foreach ($lines as $index => $line) {
                // A docblock mentioning DB::table() is documentation, not a query.
                $trimmed = ltrim($line);

                if (str_starts_with($trimmed, '*') || str_starts_with($trimmed, '//')) {
                    continue;
                }

                if (preg_match($pattern, $line)) {
                    $sites[] = $relative . ':' . ($index + 1);
                }
            }
        }

        return $sites;
    }

    /**
     * A TRUE SCOPE BYPASS is a raw query ENTRY POINT: DB::table(), DB::select(), DB::insert(),
     * DB::update(), DB::delete(), DB::statement(), DB::unprepared(). Those build their own query
     * from nothing, so no Eloquent global scope is ever consulted -- proven by execution in
     * EnforcedModelIsolationTest::test_raw_db_table_queries_bypass_the_scope_entirely. The only
     * remedy at such a site is an explicit predicate written there.
     *
     * `DB::raw()` is NOT in that list and is asserted separately below, because it is a select
     * EXPRESSION inside an Eloquent builder and the surrounding query still carries its scopes.
     * Conflating the two would have overstated this inventory by one site.
     */
    private const RAW_ENTRY_POINT_PATTERN = '/\\\\?DB::(table|select|insert|update|delete|statement|unprepared)\\s*\\(/';

    private const RAW_EXPRESSION_PATTERN = '/\\\\?DB::raw\\s*\\(/';

    /**
     * WHY THIS ASSERTION IS SPLIT IN TWO, which is a correction to how it was written.
     *
     * The inventory used to be one exact `path:line` list covering all fourteen sites, including
     * the two inside App\Scopes\StoreScope. That made it BRITTLE IN A WAY THAT HURT: this
     * workstream edits StoreScope's docblocks every increment, so adding a paragraph of
     * explanation above a method shifted the two line numbers and turned this test red -- twice
     * in this increment alone -- for a change that altered no query and introduced no bypass.
     * A ratchet that cries wolf gets its expectations rubber-stamped, and then it stops catching
     * the thing it exists for. Worse, it would fire again during integration if another
     * workstream's change to an owned file landed above any of these lines.
     *
     * So the twelve sites in files this workstream rarely edits keep their exact `path:line`
     * form, which is the most navigable, and StoreScope's own two are asserted BY WHAT THEY DO
     * instead -- same strictness (a third raw query in that class still fails the count), no
     * sensitivity to prose above them.
     */
    public function test_the_raw_query_entry_points_in_the_owned_models_are_exactly_these_twelve(): void   // the name is an identity; it is SIX since e0133187d -- see the 2026-12-01 note below
    {
        $sites = array_values(array_filter(
            $this->rawSqlSites(self::RAW_ENTRY_POINT_PATTERN),
            fn (string $site) => ! str_starts_with($site, 'app/Scopes/StoreScope.php:')
        ));

        $this->assertSame([
            // ------------------------------------------------------------------------------
            // THE SLUG-UNIQUENESS HELPER. Five live copies of one method, each
            //     DB::table($table)->where('slug','like',$slug.'%')->where('id','<>',$id)->get()
            // with NO tenant predicate, so slug generation reads slugs across EVERY store.
            // CONSEQUENCE: slugs are globally unique rather than per-store, and the "-1" suffix a
            // merchant is given discloses that SOME other store already uses that slug -- a weak
            // existence oracle, not a disclosure of data.
            // DELIBERATELY NOT FIXED. Adding `where('store_id', ...)` makes slugs unique only
            // WITHIN a store, so two stores could mint the same product slug. Whether the
            // storefront can still resolve a product from a slug then depends on every slug
            // lookup also carrying a store predicate, across app/Http/** and themes/** which this
            // workstream neither owns nor can verify. Changing URL generation on that assumption
            // is the exact class of change that has already broken this storefront twice, so it
            // is recorded rather than attempted.
            //
            // NOTE on the two models that are NOT here: ProductBrand.php:43 and
            // ProductLabel.php:43 declare the same method but implement it with ELOQUENT
            // (`ProductBrand::select()->...`), so they do carry global scopes and are not
            // bypasses. Found by measuring, after a name-based assumption put them on this list.
            'app/Models/Customer.php:150',
            // ^ and this one is UNREACHABLE: Customer.php declares getRelatedSlugs() but contains
            //   no `self::getRelatedSlugs(` caller, unlike the four below. Dead code -- which is
            //   why the one model in this group that IS now scoped has no live bypass.
            'app/Models/Product.php:108',
            'app/Models/ProductAttribute.php:48',
            // :47 -> :76 when F62/F62b added the empty-slug guard and the non-null
            //   fallthrough ABOVE this method in Tag::slugs(). The SET is unchanged -- same
            //   method, same DB::table() call, and NO store predicate was added, so the
            //   deliberate decision recorded above still stands. The line is only how a site
            //   is named, exactly as the User.php note below says.
            'app/Models/Tag.php:76',
            // :155 -> :160 when B4 added the `mobile_verified_at` cast above it, and :163 -> :187
            // when Phase 03 M5/M6 added the reserved-slug check and its note to `slugs()`, which
            // sits ABOVE this method. The SET is unchanged both times -- same method, same
            // DB::table() call, no predicate added and none removed -- which is what this census
            // measures; the line is only how a site is named.
            //
            // RE-READ AT THE M5/M6 MOVE, because a line that drifts is the moment to check the
            // claim rather than the number. `getRelatedSlugs()` still takes a table name and a
            // slug and still carries NO store predicate, so the finding recorded above stands
            // exactly as written. What changed in `slugs()` is a refusal of one reserved word
            // (`Store::RESERVED_SLUGS`), which narrows what may be minted and touches neither the
            // query nor its tenancy.
            // :187 -> :247 on 2026-11-25, when the domain audit's STAGE 4 landed in `slugs()`, which
            // again sits ABOVE this method: the unusable-slug fallback moved below the ASCII pass
            // (it could never fire for an Arabic name while it sat above it) and the suffix loop
            // gained a final `return 'store-' . uniqid();` instead of falling off the end into null.
            //
            // RE-READ AT THE MOVE, per this file's own rule that a drifting line is the moment to
            // check the CLAIM rather than the number. `getRelatedSlugs()` is byte-for-byte
            // unchanged -- `git diff app/Models/User.php` shows no `getRelatedSlugs` or `DB::table`
            // line touched -- and it still takes a table name and a slug and still carries NO store
            // predicate, so the finding recorded above stands exactly as written. What changed in
            // `slugs()` narrows what may be MINTED and touches neither this query nor its tenancy.
            'app/Models/User.php:247',

            // ------------------------------------------------------------------------------
            // Utility::cookies(). `DB::table('settings')` filtered on `created_by`, NOT on
            // `store_id`: the authenticated branch uses creatorId(), the anonymous branch the
            // HARDCODED literal 1.
            // CONSEQUENCE, and this one is a real cross-tenant content bleed rather than an
            // oracle: an anonymous visitor to ANY storefront is served the cookie-consent text
            // belonging to user 1, and a merchant owning several stores gets one shared banner
            // across all of them.
            // DELIBERATELY NOT FIXED here: the correct store id on the anonymous branch has to
            // come from the slug-resolved store, which is plumbing in app/Http/** and themes/**.
            // SHIFTED (+1 here, +2 below) on 2026-11-19: P1-SEC-73 added the remote-write checks to the uploader functions above these sites.
            // THE SITES ARE UNCHANGED -- each was verified to be the same construct it named before.
            // SHIFTED BY +22 on 2026-11-24 (P06-MOD-2: the symlink guard and its docblock in
            // `Utility::delete_directory()`). MEASURED, not assumed: the previous revision was read
            // back out of git and every line below compared against its new position -- all are
            // byte-identical statements, the shift is uniform, and no raw-query site was added or
            // removed. `EloquentScopeBypassInventoryTest` records the same shift for the three
            // truncate sites interleaved with these.
            // [2026-11-24] 934 -> 953 (+19). P06-STORAGE's docblock in updateStorageLimit() and
            // changeStorageLimit() sits above this line; changeproductStorageLimit()'s sits below
            // it, which is why this row moved +19 while the truncate rows below moved +24. Both
            // figures were measured, not inferred.
            'app/Models/Utility.php:953',

            // ------------------------------------------------------------------------------
            // FOREIGN_KEY_CHECKS toggles around the country/state/city reference-data import.
            // Platform-global data with no store_id at all, so tenancy does not apply. Listed so
            // this inventory is exhaustive rather than curated -- a filtered inventory is how a
            // site gets missed.
            // LINE NUMBERS SHIFTED BY 56 on 2026-10-23 (P1-ORD-01): a docblock was added to
            // Utility::paymentWebhook() above these sites. The SITES ARE UNCHANGED -- each
            // entry below was verified to point at the same construct it named before -- and
            // nothing was added to or removed from this inventory. A census keyed on line
            // numbers moves whenever a comment does, which is why the D13 store-less
            // declaration in OwnedPathRawQueryInventoryTest keys on a statement fragment
            // instead.
            // [2026-11-24] all six +24, located by the truncate statement each one brackets
            // rather than by its own text, which is identical in all three blocks.
            // [2026-11-26] all six +56, and the cause is a change about neither tenancy nor
            // reference data: MARKET-001 hardened `Utility::BuyMoreTheme()` -- the vendor add-on
            // catalogue fetch that used to return null and render HTTP 500 -- some 2,200 lines
            // above these sites, net +56. Located exactly as the previous note describes, by the
            // truncate statement each one brackets rather than by its own text, which is identical
            // in all three blocks: each old line was read out of `git show
            // ws/p6-ops:app/Models/Utility.php` and compared as a string with the line at old+56.
            // All six are byte-identical, the shift is uniform, and no raw-query site was added or
            // removed. `EloquentScopeBypassInventoryTest` records the same shift for the three
            // truncate sites interleaved with these.
            // [2026-12-01] ALL SIX REMOVED, AND THIS IS THE "a REMOVED one means a finding above
            // was addressed" CASE THE FAILURE MESSAGE BELOW DESCRIBES -- so the note goes with
            // them rather than the rows being deleted silently.
            //
            // `e0133187d` ("A clean database could not be seeded on the documented dev path")
            // replaced all six `DB::statement('SET FOREIGN_KEY_CHECKS=0/1;')` calls in
            // `Utility::country_insert()`, `state_insert()` and `city_insert()` with
            // `\Schema::disableForeignKeyConstraints()` / `::enableForeignKeyConstraints()`,
            // because SQLite -- which CLAUDE.md names as the dev and test database -- rejects that
            // statement as a syntax error and `migrate:fresh --seed` aborted on it. Laravel 11's
            // `MySqlGrammar` emits the same string verbatim, so MySQL receives byte-identical SQL;
            // the change is equivalent on the engine and removes the raw ENTRY POINT, which is
            // what this inventory counts.
            //
            // THE FINDING THEY RECORDED IS DISCHARGED RATHER THAN MERELY MOVED. The note above
            // said these six were "platform-global data with no store_id at all, so tenancy does
            // not apply -- listed so this inventory is exhaustive rather than curated". There is
            // now no raw query at those positions to list: `app/Models/Utility.php` holds exactly
            // ONE site matching `RAW_ENTRY_POINT_PATTERN` (`:953`, `Utility::cookies()`), measured
            // by grep against the booted tree, and `Schema::` calls are not scope bypasses in this
            // inventory's sense -- they issue DDL and touch no model and no row.
            //
            // FOUND BY A DIFFERENT LANE'S FOCUSED RUN, which is worth recording: `e0133187d` did
            // not update this inventory, so the dev branch carried a RED required-gate ratchet
            // from that commit. CLAUDE.md §6b exists for exactly this -- four inventories are
            // keyed on `file:line` and an edit above one breaks them -- and the lesson here is the
            // sharper half of it: a REMOVAL breaks them too, and a removal looks like a tidy-up
            // rather than like a census edit.

        ], $sites, 'The raw-query inventory in the owned models changed. A NEW site here is '
            . 'invisible to every global scope and needs an explicit predicate written at the '
            . 'call site; a REMOVED one means a finding above was addressed and its note should '
            . 'go with it.');
    }

    /**
     * THE SCOPE'S OWN RAW LOOKUPS -- TWO WHEN THIS WAS WRITTEN, THREE SINCE P1-SEC-67b -- asserted by what they
     * query rather than by line number. (The method name keeps its original wording: it is an identity.)
     *
     * Each is raw ON PURPOSE and the reasons are worth stating, because "the tenancy scope
     * contains unscoped raw queries" reads like a contradiction until you see why:
     *   - no Eloquent, so neither can re-enter this scope from inside query compilation;
     *   - no `Cachable`, so neither can re-enter the model-cache key machinery either;
     *   - and `stores` is the tenant REGISTRY -- a `stores` row has no tenant above it, so there
     *     is no predicate that could correctly be written here.
     * They are the machinery that WRITES the predicate, so the "needs an explicit predicate"
     * remedy that applies to every other site in this file does not apply to these two.
     *
     * The COUNT is what makes this a real ratchet: a third raw query appearing in this class
     * fails here regardless of what it does.
     *
     * P1-SEC-67b MADE IT THREE, ON PURPOSE, AND THE RATCHET DID ITS JOB BY FIRING. The third is one read of `users.type` for the principal's own
     * tenant root (`rootIsAMerchant()`): without it the owned-store set could not refuse a root that is not a merchant, so a merchant who demoted
     * their own `type` -- or staff the operator created -- had `creatorId()` = the OPERATOR'S id and "the stores this principal owns" held the
     * operator's stores (executed: with the check reverted, the test that drives `DELETE /menus/{id}` as a self-demoted merchant fails -- the handler answers a
     * redirect where the narrowed scope answers 404). It is NOT a read of a
     * TENANT-OWNED table, which is what this ratchet exists to prevent: `users` is the principals' registry on the do-not-scope list, and the
     * statement reads a single column of the single row `creatorId()` already names. It is raw for the SECOND reason above (no `Cachable`: a cached `type` could be
     * stale, and the cache-key machinery would run inside query compilation), NOT the first: `User` carries no `store_id` and is on the do-not-scope list, so a
     * model read could not re-enter this scope. The first review of this change called that reason unsupported for `users`; it is.
     */
    public function test_the_scopes_own_raw_lookups_are_exactly_two_and_both_read_the_store_registry(): void   // the name is an identity; it now allows three -- see above
    {
        $file = 'app/Scopes/StoreScope.php';

        $sites = array_values(array_filter(
            $this->rawSqlSites(self::RAW_ENTRY_POINT_PATTERN),
            fn (string $site) => str_starts_with($site, $file . ':')
        ));

        $this->assertCount(3, $sites,
            'App\Scopes\StoreScope must contain EXACTLY three raw queries (two on the `stores` registry, one on the principals\' `users` registry). A fourth one is a new '
            . 'scope bypass written inside the scope itself. Found: ' . implode(', ', $sites));

        $statements = [];

        foreach ($sites as $site) {
            $line = (int) substr($site, strlen($file) + 1);
            $statements[] = trim(preg_replace('/\s+/', ' ', (file(base_path($file)) ?: [])[$line - 1] ?? ''));
        }

        sort($statements);

        // Sorted, so the order below is byte order ('$' < 'D') rather than a choice.
        $this->assertSame([
            // StoreScope::storeIdForSlug() -- slug => store id, i.e. the STOREFRONT tenant. This
            // one is new in this increment and is what makes per-context resolution possible.
            "\$id = DB::table('stores')->where('slug', \$slug)->value('id');",
            // StoreScope::rootIsAMerchant() -- the type of the principal's own tenant root (P1-SEC-67b). `users`, the principals' registry.
            "\$type = DB::table('users')->where('id', \$rootId)->value('type');",
            // StoreScope::ownedStoreIds() -- creatorId => the stores this principal owns.
            "DB::table('stores')->where('created_by', \$creatorId)->pluck('id')->all()",
        ], $statements, 'The raw lookups inside the scope changed shape. Two must read the '
            . '`stores` registry and one the `users` registry (one column of the principal\'s own root) and nothing else -- a raw read of a TENANT-OWNED table from '
            . 'inside the scope would be an unscoped cross-tenant query in the one place that '
            . 'cannot be defended by adding a predicate.');
    }

    public function test_the_single_db_raw_expression_site_is_inside_an_eloquent_query(): void
    {
        // ActivityLog::totalspend(). `\DB::raw('SUM(final_price) ..., COUNT(*) ...')` is a select
        // expression on an Eloquent query, so the surrounding builder carries its global scopes
        // and this is NOT a bypass. That half of this test is unchanged and still holds.
        //
        // THE CROSS-TENANT HARM THIS COMMENT USED TO RECORD IS CLOSED (P2.5-PKG-C, F-C-09).
        //
        // What it said, and it was right at the time: the query filtered on `customer_id` ALONE
        // with no store predicate, and `Order` is not on the allowlist, so a customer's "total
        // spend" and "total orders" summed their purchases across EVERY store -- one merchant's
        // page showing another merchant's revenue. It was recorded here as "the concrete harm that
        // deferral leaves behind".
        //
        // MEASURED before the fix (`CustomerTimelineTenancyTest`): a customer with a $25 order in
        // store A and a $775 order in store B returned total_orders 2 and total_spend 800 for
        // store A's merchant.
        //
        // `totalspend()` now takes a REQUIRED `$storeId` and the query carries
        // `->where('store_id', $storeId)`. The raw expression stays, because the raw SQL was never
        // the defect -- the missing predicate was. `Order` remains off the allowlist and remains
        // reported OPEN above; this particular consequence of that deferral no longer exists, so
        // the claim is rewritten rather than left standing. A resolved declaration is fiction.
        //
        /*
         * THE LINE NUMBER IS GONE FROM THIS ASSERTION, AND THAT IS A STRENGTHENING.
         *
         * It read `['app/Models/ActivityLog.php:97']`. On 2026-11-08 it failed in CI reporting
         * `:194` -- and the statement at 194 was BYTE-IDENTICAL to the one that had been at 97.
         * Nothing moved but the line, pushed down by ninety-seven lines of DOCBLOCK added above it
         * when `products()` and `variants()` were scoped. A comment-only edit was reported as
         * "a regression unless you can show otherwise".
         *
         * SO THE LINE COMPONENT HAD NEGATIVE VALUE HERE. Ask what each component detects:
         *
         *   count    -- a SECOND raw expression anywhere in the owned tree. Real detection.
         *   file     -- the site moving to a different file. Real detection.
         *   STATEMENT-- the expression's shape changing (a new column, a different table, a
         *               predicate dropped). Real detection, and this assertion NEVER HAD IT: a
         *               line pin says where something is, never what it is.
         *   line     -- nothing the file component does not already cover, while raising a FALSE
         *               POSITIVE on every comment added above it.
         *
         * So the line is dropped and the statement is pinned in its place. The guard now catches
         * strictly MORE than it did -- including a changed expression at the same line, which it
         * would previously have passed -- and is immune to the one thing that broke it.
         *
         * THIS IS THE IDIOM THE SIBLING ASSERTION IN THIS FILE ALREADY USES:
         * test_..._inside_the_scope above pins count plus normalised statement TEXT, deliberately,
         * for the same reason. This brings the two into line rather than inventing a convention.
         *
         * NOT weakened and NOT added to .github/known-test-outcomes.json -- that file records
         * failures the owner accepted with a named root cause, and a stale line number is not one.
         * Mutation-proved in three directions: a second raw expression fails the count, a changed
         * expression fails the statement, and a comment inserted above it PASSES.
         */
        $sites = $this->rawSqlSites(self::RAW_EXPRESSION_PATTERN);

        $this->assertCount(1, $sites,
            'There must be EXACTLY ONE DB::raw EXPRESSION site in the owned tree. A second one is '
            . 'a new raw expression that has not been argued for. Found: ' . implode(', ', $sites));

        $this->assertStringStartsWith('app/Models/ActivityLog.php:', $sites[0],
            'The single raw expression moved out of ActivityLog::totalspend(). Wherever it went, '
            . 'the argument that it is a select expression on a scoped Eloquent builder has to be '
            . 'made again there. Found: ' . $sites[0]);

        $line = (int) substr($sites[0], strrpos($sites[0], ':') + 1);
        $statement = trim(preg_replace(
            '/\s+/',
            ' ',
            (file(base_path('app/Models/ActivityLog.php')) ?: [])[$line - 1] ?? ''
        ));

        $this->assertSame(
            "->select(\\DB::raw('SUM(final_price) as total_price ,COUNT(*) as order_count'))",
            $statement,
            'The raw expression changed shape. It must remain a SELECT expression -- an aggregate '
            . 'over the surrounding scoped builder\'s rows and nothing else. A raw expression that '
            . 'named a table, or carried its own WHERE, would be a bypass in the one place a later '
            . 'predicate cannot defend.'
        );
    }

    public function test_the_helper_file_itself_contains_no_raw_sql(): void
    {
        // app/Helper/helper.php holds getCurrentStore(), the single tenant resolver, plus ~2,500
        // lines of view helpers. Asserted raw-SQL-free so the resolver's inputs stay reachable by
        // the scope and by any future audit.
        $helperSites = array_values(array_filter(
            array_merge(
                $this->rawSqlSites(self::RAW_ENTRY_POINT_PATTERN),
                $this->rawSqlSites(self::RAW_EXPRESSION_PATTERN)
            ),
            static fn (string $site) => str_starts_with($site, 'app/Helper/helper.php:')
        ));

        $this->assertSame([], $helperSites);
    }
}
