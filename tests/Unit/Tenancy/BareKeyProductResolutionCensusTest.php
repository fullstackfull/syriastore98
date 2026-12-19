<?php

namespace Tests\Unit\Tenancy;

use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `P01-E1` — THE PER-HANDLER CENSUS THE ROW FALLS BACK ON, RATCHETED.
 * =================================================================================================
 *
 * THE DECISION THIS EXISTS BECAUSE OF. `P01-E1`'s criterion is *"Product and variant ownership is
 * checked on every reachable mutation — 'scoping the product does not scope the variant'"*, and its
 * next action offered two branches: *"Owner decision on adding Product to `scoped_models`; if
 * declined, record why and keep the per-handler census ratcheted."* Under the 2026-12-06 directive
 * putting this row's open decision to engineering it is **DECLINED**, on a measurement rather than
 * on caution, and the fallback is this file. The reasons are recorded in the row and in
 * `config/tenancy.php`'s own deferral block; the short form is that `Product` is read by bare
 * primary key on the PUBLIC STOREFRONT, the scope cannot tell a merchant reading their own admin
 * panel from the same merchant browsing a shop they do not own — both are `web`-guard principals —
 * and scoping it therefore blanks the catalogue for that principal, silently, while buying no
 * confidentiality at all, because the anonymous visitor those pages exist for resolves no tenant
 * and was never filtered. This repository has already shipped that exact failure twice; `Menu`
 * needed a `withoutGlobalScope` escape in `app/Helper/helper.php` to undo it.
 *
 * **AND THE REFUSAL IS ALREADY LOAD-BEARING IN A TEST, which is why this file does not restate it:**
 * `TenantModelClassificationTest::publicStorefrontModels()` names `Product`, `Category` and
 * `Shipping` with the surface each renders, and `test_no_public_storefront_model_is_enforced`
 * asserts that none of them is allowlisted. So allowlisting `Product` turns that suite red on
 * purpose and its failure message says what evidence would be needed first. The premise case below
 * asserts that door is still shut, and nothing more.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT THIS CENSUS CLAIMS, AND — MORE IMPORTANTLY — WHAT IT DOES NOT
 * -------------------------------------------------------------------------------------------------
 *
 * It claims ONE thing: the population of **bare-primary-key** `Product` / `ProductVariant`
 * resolutions in first-party `app/` code is exactly the map below, so the population **cannot grow
 * or shrink unnoticed**. A new `Product::find($id)` in a first-party file fails this test and has
 * to be declared, with a reason, in the same change that adds it.
 *
 * IT DOES NOT CLAIM THAT EVERY ONE OF THESE 148 SITES IS OWNERSHIP-CHECKED, and saying so plainly
 * is the point. `config/tenancy.php` records that classifying these sites as storefront or admin is
 * *"a reviewed per-site exercise and NOT something to infer from a grep count"*, and a test whose
 * docblock implied the classification had been done would be exactly the "census that passes for
 * the wrong reason" this project keeps paying for. Most of these sites are READS on the shopper
 * path (`Cart`, `Wishlist`, the gateway return handlers), where the known defects are closed by
 * per-handler predicates — `GuardsGatewayReturn::basketHasForeignProduct()` for the basket,
 * `AdminApiOrderStockOwnershipTest`, `StorefrontCrossTenantProductTest`,
 * `AttributeTermResolutionTenancyTest`, `VariantImageOwnershipTest` and
 * `ProductShippingClassOwnershipTest` for the handlers each covers. Those tests, not this one, are
 * what assert a given door.
 *
 * **THE MUTATING SITES *HAVE* NOW BEEN CLASSIFIED, AND ONLY THOSE — 2026-12-13, `P01-E1`.** The
 * criterion's words are *"every reachable **mutation**"*, so the write-reaching subset was taken
 * first: **five of these sites reach a write**, and the recognition was widened past "`->save()` on
 * the same variable" to include a write chained on the resolution, a property assignment, a relation
 * write and the object handed on as an argument. Four are authorised where they stand —
 * `ProductController::store()` writes a product it created itself, `::update()`'s two sites
 * re-resolve a route-bound product behind `MerchantPermissions::allowsAny()` and its ownership block
 * (route-model binding on `Product` is unscoped, so that gate is the whole control), and
 * `WoocomProductController` refuses on `store_id` explicitly. The fifth, `Testimonial::AvregeRating()`,
 * had no control of its own and now scopes its aggregation to the product's own store
 * (`Tests\Feature\Security\ReviewAverageIsScopedToTheProductsStoreTest`). **ONE CANDIDATE THE
 * DETECTOR RAISED WAS A FALSE POSITIVE** — `Api\ApiController::addtocart()`'s `$product_stock_datas`,
 * which no writer touches — and it is recorded because a classification that reports a site nobody
 * read is the census failure this file exists to avoid. **THE READ-SIDE CLASSIFICATION IS STILL
 * OUTSTANDING** and the paragraph above stands unchanged for it.
 *
 * WHY A FILE-AND-COUNT KEY RATHER THAN A LINE. A line citation goes stale on any insertion above
 * it and this project has measured 147 hard-stale citations across its own test files
 * (`CLAUDE.md` §3). A per-file count survives every edit that does not change the population, which
 * is the only thing being measured.
 *
 * WHY COMMENTS ARE STRIPPED BY TOKEN TYPE. Three of these files DISCUSS `Product::find()` in prose
 * — `ChannelCataloguePerChannelRulesTest`, `SensitiveDiffGateTest` and `BundleProductRawSinksTest`
 * all quote the call while explaining the hazard, and so does this docblock. A regex census over
 * raw source would count the explanation, which is the trap `CLAUDE.md` §3 records being hit eight
 * times in three syntaxes.
 *
 * `packages/workdo/` IS DELIBERATELY OUT OF SCOPE. It is vendored and this lane may not edit it, so
 * a ratchet over it would fail on somebody else's upgrade with no first-party remedy. The vendored
 * `\App\Models\Product::find()` sites that matter are already pinned by name, in both directions, by
 * `tests/Unit/Packages/BundleProductRawSinksTest`.
 */
class BareKeyProductResolutionCensusTest extends TestCase
{
    use StripsSourceComments;

    /**
     * The four spellings that resolve a catalogue row from an id alone.
     *
     * `find`/`findOrFail` are what the scope would have governed and are therefore the population
     * the declined decision is about. A `where('id', …)` chain is a different question and is
     * covered by the raw-query and builder censuses in `tests/Feature/Tenancy`.
     */
    private const SIGNALS = [
        'Product::find(',
        'Product::findOrFail(',
        'ProductVariant::find(',
        'ProductVariant::findOrFail(',
    ];

    /**
     * Every first-party `app/` file that resolves a product or variant by bare key, and how many
     * times. Measured 2026-12-06 with comments stripped by `token_get_all()`.
     *
     * The surface each file sits on is given because a bare count is not a census. These are FILE
     * level notes, not per-site verdicts — see the class docblock.
     */
    private const SITES = [
        // Merchant-admin export of an order's lines.
        'app/Exports/OrderExport.php' => 1,
        // Merchant admin (profile/store surfaces).
        'app/Http/Controllers/AccountProfileController.php' => 1,
        // BOTH the admin API and the storefront API live in this class; 31 of the 39 are variants,
        // which is the half `P01-E1`'s criterion calls out ("scoping the product does not scope the
        // variant"). The known doors here are pinned by AdminApiOrderStockOwnershipTest,
        // AdminApiProductWritePermissionTest and CatalogueEndpointIntegrityTest.
        'app/Http/Controllers/Api/ApiController.php' => 39,
        // PRICE-006, 2026-12-17. The admin-API price-explanation door's one Product::find($productId),
        // guarded immediately by a principal-derived store_id predicate (classified
        // HANDLER_STORE_PREDICATE by BareKeyProductReadClassificationTest).
        'app/Http/Controllers/Api/ProductPriceExplanationApiController.php' => 1,
        // Gateway RETURN handlers: the shopper comes back from the provider and the basket is
        // priced and stock moved. The cross-tenant basket limb is closed for all of these by
        // GuardsGatewayReturn::basketHasForeignProduct(), which checks product AND variant.
        'app/Http/Controllers/AuthorizeNetPaymnetController.php' => 2,
        'app/Http/Controllers/CartController.php' => 2,
        'app/Http/Controllers/CinetPayController.php' => 3,
        'app/Http/Controllers/EasebuzzController.php' => 3,
        'app/Http/Controllers/KhaltiPaymnetController.php' => 3,
        'app/Http/Controllers/NMIPayController.php' => 2,
        'app/Http/Controllers/OrderRefundController.php' => 1,
        'app/Http/Controllers/PaiementProPaymentController.php' => 3,
        'app/Http/Controllers/PayUPaymentController.php' => 3,
        'app/Http/Controllers/PaymentController.php' => 6,
        // Merchant point of sale.
        'app/Http/Controllers/PosController.php' => 2,
        // Merchant catalogue administration — the surface the criterion is chiefly about.
        'app/Http/Controllers/ProductController.php' => 14,
        // Merchant-triggered WooCommerce import.
        'app/Http/Controllers/WoocomProductController.php' => 3,
        // Shopper path. The largest single population, and all of it reads: a cart line names a
        // product id and a variant id supplied by the caller, which is why the basket guard exists.
        'app/Models/Cart.php' => 24,
        'app/Models/Product.php' => 5,
        'app/Models/ProductVariant.php' => 4,
        'app/Models/Testimonial.php' => 1,
        'app/Models/Utility.php' => 5,
        'app/Models/Wishlist.php' => 7,
        // Pricing and display services on the shopper path.
        'app/Services/Commerce/PriceExplanation.php' => 2,
        'app/Services/PaymentService.php' => 8,
        'app/Services/ProductMediaReclaimer.php' => 1,
        'app/Support/Commerce/CartLineProduct.php' => 1,
        'app/Support/Commerce/DiscountStackPolicy.php' => 1,
        'app/Support/Commerce/WholesaleLinePrice.php' => 1,
    ];

    /** The total, stated separately so a compensating pair of edits cannot cancel out.
        148 -> 149 [2026-12-17, PRICE-006]: the admin-API price-explanation door's one bare-key read. */
    private const TOTAL = 149;

    /** @return array<string,int> relative path => number of bare-key resolutions */
    private function census(): array
    {
        $found = [];
        $root = base_path('app');

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $entry) {
            if (! $entry->isFile() || $entry->getExtension() !== 'php') {
                continue;
            }

            $relative = 'app' . str_replace('\\', '/', substr($entry->getPathname(), strlen($root)));
            $source = $this->sourceWithoutComments($relative);

            $count = 0;

            foreach (self::SIGNALS as $signal) {
                $count += substr_count($source, $signal);
            }

            if ($count > 0) {
                $found[$relative] = $count;
            }
        }

        ksort($found);

        return $found;
    }

    public function test_the_census_reads_the_application_at_all(): void
    {
        $this->assertGreaterThan(300, count(iterator_to_array(new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(base_path('app'), \FilesystemIterator::SKIP_DOTS)
        ))), 'PREMISE: fewer than 300 entries under app/ were walked, so the scan is broken rather than clean.');

        $this->assertNotSame([], $this->census(),
            'PREMISE: not one bare-key product resolution was found in app/. `Product` is unscoped and this '
            . 'application resolves it by id in dozens of places, so an empty census is a broken matcher.');
    }

    public function test_the_population_of_bare_key_product_resolutions_is_exactly_the_declared_set(): void
    {
        $census = self::SITES;
        ksort($census);

        $this->assertSame($census, $this->census(),
            "P01-E1. `Product` and `ProductVariant` add NO tenant predicate for any principal — "
            . "`StoreScope::isActiveFor()` short-circuits for a model that is not in config/tenancy.php's\n"
            . "`scoped_models`, so `Product::find(\$id)` reaches every tenant's catalogue. That decision is\n"
            . "DECLINED-with-reasons (see this class's docblock and the row), which makes this census the\n"
            . "control of record: the population may not grow or shrink unnoticed.\n\n"
            . "IF YOU ADDED A SITE: derive the row from the authenticated principal or the slug-resolved store\n"
            . "and add a store predicate at the call — never `\$request->product_id` alone — then declare the\n"
            . "new count here with a one-line note saying which surface it is on. If the site is a storefront\n"
            . "read that legitimately carries no tenant, say that; it is a real category and four of the files\n"
            . "below are in it.\n"
            . "IF YOU REMOVED ONE: lower the count in the same change. A census that is only checked in one\n"
            . 'direction stops noticing the thing it was built for.');
    }

    public function test_the_total_is_the_declared_total(): void
    {
        // Stated separately from the map: two compensating edits in different files leave the map
        // wrong and the sum right, which is the shape CLAUDE.md §3 records hiding a figure's drift.
        $this->assertSame(self::TOTAL, array_sum($this->census()),
            'The declared total no longer matches the measured one. Update TOTAL and SITES together.');
    }

    public function test_the_structural_decision_this_census_replaces_is_still_in_force(): void
    {
        /*
         * THE PREMISE OF THE DECLINE. If `Product` were ever allowlisted, this census would stop
         * being the control of record and this file's whole argument would be obsolete — so it
         * fails here rather than going quietly out of date. The confidentiality assertion itself
         * belongs to TenantModelClassificationTest and is not duplicated.
         */
        $scoped = array_map(
            fn (string $class): string => ltrim($class, '\\'),
            config('tenancy.scoped_models', [])
        );

        $this->assertNotContains(\App\Models\Product::class, $scoped,
            '`Product` is now in scoped_models. That is the decision P01-E1 recorded as DECLINED, and taking '
            . 'it changes behaviour on the public storefront for every signed-in merchant browsing a shop they '
            . 'do not own. If it has been taken deliberately, this census is no longer the control of record: '
            . 'rewrite this class rather than editing this assertion.');

        $this->assertNotContains(\App\Models\Category::class, $scoped,
            '`Category` is now in scoped_models — the same decision, recorded against the category navigation.');
    }

    public function test_the_configuration_still_records_why_the_decision_went_that_way(): void
    {
        // A decision whose REASONS are deleted is a decision nobody can revisit on the merits. The
        // reasons live in config/tenancy.php's deferral block; these two phrases are its claim.
        $config = file_get_contents(base_path('config/tenancy.php'));

        $this->assertStringContainsString('PUBLIC STOREFRONT', $config,
            "config/tenancy.php no longer records that the deferred commerce models are read on the public "
            . 'storefront, which is the measurement the P01-E1 decision rests on.');

        $this->assertStringContainsString('reviewed per-site exercise', $config,
            'config/tenancy.php no longer records that classifying these call sites is a reviewed per-site '
            . 'exercise rather than a grep count. That sentence is why this census claims a population and '
            . 'not a verdict.');
    }
}
