<?php

namespace Tests\Feature\Storefront;

use App\Models\AddOnManager;
use App\Models\Customer;
use App\Models\FlashSale;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `PRICE-001` — THE SALE BADGE AND THE PRICE NOW COME FROM ONE PREDICATE.
 * =======================================================================
 *
 *   `PRICE-001`  محرك تسعير مركزي واحد.  — *one central pricing engine*
 *
 * `app/Models/Product.php` held FOUR copies of the flash-sale window comparison: two inside
 * `ProductPrice()` (the two arms of a `PreOrder` branch whose `else` was a byte-for-byte copy of
 * its `if`) and one each in `productSalesPage()` and `productSalesTag()`, which decide what the
 * storefront LABELS as on sale. `FlashSale::saleDiscount()` held two more. What a shopper is
 * SHOWN and what a shopper is CHARGED were therefore decided by different code.
 *
 * AND THEY HAD ALREADY DRIFTED. `productSalesTag()` carried no `PreOrder` arm, so for a caller
 * without its own guard it announced a flash sale on a product whose price had none applied. The
 * product-detail controller carries a fifth copy of that guard and is therefore safe;
 * `ProductQuickView`'s view does not, and it is vendored, so the correction belongs in the host
 * model. It also never checked that the product belonged to the slug's store, which `Product`'s
 * absent tenant scope makes a real predicate rather than a formality (`CLAUDE.md` §1).
 *
 * Each case below asserts the AGREEMENT, not one side of it: the badge and the charge are read in
 * the same test against the same fixture, because a case that only read the badge would pass just
 * as happily with the two disagreeing.
 */
class FlashSaleBadgeMatchesTheChargeTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const LIST_PRICE = 100.00;
    private const SALE_PRICE = 80.00;

    /**
     * `Product::ProductPrice()`'s contractual floor, which `GAP-280` also made its refusal for a
     * product belonging to another store. Named rather than written as a bare 0.00 so that a
     * reader of the assertion below can tell a refusal from an arithmetic zero.
     */
    private const FOREIGN_REFUSED = 0.00;

    /**
     * THE ORDINARY CASE, which is also the premise for the two below: with a live campaign the
     * badge appears AND the price falls. If this stops holding, the other cases' zero answers
     * stop meaning "suppressed" and start meaning "nothing was configured".
     */
    public function test_a_live_campaign_is_both_labelled_and_charged(): void
    {
        [$merchant, $store, $product] = $this->catalogue();
        $this->flashSale($store, $product, 'percentage', 10.0);

        $tag = Product::productSalesTag($store->slug, $product->id);

        $this->assertArrayHasKey($product->id, $tag,
            'the storefront would show no sale label for a campaign that is live.');
        $this->assertSame('percentage', $tag[$product->id]['discount_type']);
        $this->assertArrayHasKey('end_date', $tag[$product->id],
            'the label needs the window for its countdown, so the shared predicate must return '
            . 'it; without these keys the countdown renders empty.');

        $this->assertSame(72.00, round((float) Product::ProductPrice($store->slug, $product->id), 2),
            'premise: the same campaign reaches the charge. 80.00 would mean it did not.');
    }

    /**
     * THE DRIFT, FIXED: a pre-order suppresses the campaign, so the badge must go with it.
     *
     * `ProductPrice()` has always suppressed the flash sale for a signed-in customer looking at
     * an out-of-stock line while the store has pre-ordering on. `productSalesTag()` did not, so
     * the two disagreed — a label saying "sale" above a price with no discount in it.
     */
    public function test_a_pre_order_suppresses_the_badge_exactly_as_it_suppresses_the_discount(): void
    {
        [$merchant, $store, $product] = $this->catalogue(outOfStock: true);
        $this->flashSale($store, $product, 'percentage', 10.0);

        $this->activatePreOrder($merchant, $store);

        $this->assertTrue(module_is_active('PreOrder'),
            'premise: the module is active for this principal. With it off the guard never '
            . 'engages and this case measures nothing.');

        $charged = round((float) Product::ProductPrice($store->slug, $product->id), 2);

        $this->assertSame(self::SALE_PRICE, $charged, sprintf(
            'premise: the pre-order guard suppresses the campaign in the CHARGE, so the price is '
            . 'the sale price with no 10%% taken off. Got %s.', (string) $charged
        ));

        $this->assertSame([], Product::productSalesTag($store->slug, $product->id), sprintf(
            'the storefront still labels this product as on sale while it is charged %s with no '
            . 'discount applied — the shown-versus-charged disagreement PRICE-001 exists to '
            . 'remove, and the reason ProductQuickView showed a sale badge on a full-price line.',
            (string) $charged
        ));
    }

    /**
     * ANOTHER STORE'S PRODUCT IS NOT LABELLED BY THIS STORE'S CAMPAIGN.
     *
     * `Product` is not in `config/tenancy.php`'s `scoped_models`, ids are global, and a campaign
     * stores its products as a JSON list of ids — so a row of store A naming an id that belongs
     * to store B used to label B's product on A's storefront. The shared predicate refuses it.
     */
    public function test_a_campaign_cannot_label_a_product_of_another_store(): void
    {
        [, $storeA, $productA] = $this->catalogue();
        [, $storeB, $productB] = $this->catalogue();

        // Store A's campaign names store B's product id.
        $this->flashSale($storeA, $productB, 'percentage', 10.0);

        $this->assertSame([], Product::productSalesTag($storeA->slug, $productB->id),
            'store A labelled store B\'s product from its own campaign.');

        $this->assertSame([], Product::productSalesTag($storeB->slug, $productB->id),
            'premise: store B has no campaign of its own, so the empty answer above is the '
            . 'predicate refusing and not the absence of any campaign anywhere.');

        $this->assertArrayHasKey($productA->id, (array) $this->labelFor($storeA, $productA),
            'premise: store A\'s own products are still labelled, so the refusal above is not '
            . 'this method answering empty for everything.');
    }

    /**
     * AND THE SAME CAMPAIGN DOES NOT REACH ITS **PRICE** EITHER, WHICH IS THE HALF THAT COSTS MONEY.
     *
     * The case above pins the badge. The store predicate that refuses it lived INSIDE the
     * `$product === null` arm of `Product::activeFlashSaleFor()`, so it ran only for the callers
     * that do not already hold the row — the two badge methods. Every caller that decides money
     * passes the row it already loaded (`Product::ProductPrice()`, `FlashSale::saleDiscount()`,
     * `PriceExplanation::matchedFlashSale()`), so the predicate was skipped and store A's campaign
     * still came off store B's product. Badge suppressed, price discounted: the shown-versus-
     * charged split this whole file exists to remove, with the two halves disagreeing in the one
     * direction that moves a figure.
     *
     * The three money readers are asserted together because they are three separate copies of the
     * same call and a fix to one proves nothing about the others.
     *
     * =============================================================================================
     * SUPERSEDED IN PART BY `GAP-280`, 2026-12-14 -- AND THE SUPERSESSION IS STRICTLY STRONGER.
     * =============================================================================================
     *
     * This case originally asserted that `ProductPrice($storeA->slug, $productB->id)` answers
     * **80.00**: store B's own price, with store A's campaign not applied. That closed the campaign
     * layer and nothing else. `GAP-280` then measured what the REST of the method does to a foreign
     * pair -- store A's tax bands, currency, price list and stacking rule applied to store B's base,
     * *"a number that belongs to neither store and that no merchant set"*, driven at
     * `total_final_price = 87.00` on a basket whose honest total is 10.00 -- and made the method
     * refuse the pair outright, returning its contractual floor of 0.
     *
     * So the expected figure here moved from 80.00 to 0.00 while this case's PURPOSE did not: store
     * A's 10% must not reach store B's product, and a refusal proves that more strongly than B's own
     * price did. The premise above (store A's own product still priced at 72.00) is what keeps the
     * 0.00 discriminating -- without it a method that answered 0 for everything would pass -- and
     * `assertNotSame(72.00, ...)` keeps the leak itself named, because the refusal now answers
     * BEFORE the campaign layer is reached and a future narrowing of the refusal must not take the
     * campaign assertion with it.
     *
     * HOW THIS WAS FOUND, because it is the useful part: by the REQUIRED `Tests` job, as the one
     * undeclared failure in 22,374 -- not by the lane that wrote `GAP-280` (whose per-slice set is
     * `tests/Feature/Security` and `tests/Feature/Commerce`) and not by the integrator's own merge
     * battery (the same two, plus the Unit directories and Contract). `tests/Feature/Storefront` is
     * in neither, which is the shape CLAUDE.md already records for `tests/Feature/Tenancy`.
     * Behind it sat a second failure the first one hid: `PriceExplanation` went on accounting for
     * store B's 80.00 against a charge of 0.00 -- `residual -80`, `reconciled => false` -- so a
     * working control read as a broken explanation. That is fixed in
     * `PriceExplanation::explainProductPrice()`, and the two assertions at the end of this case are
     * what say so.
     */
    public function test_a_campaign_cannot_price_a_product_of_another_store(): void
    {
        [, $storeA, $productA] = $this->catalogue();
        [, $storeB, $productB] = $this->catalogue();

        // Store A's campaigns. One names its OWN product (the premise), one names store B's
        // product id (the attack). Store B has no campaign of its own at all.
        $this->flashSale($storeA, $productA, 'percentage', 10.0);
        $this->flashSale($storeA, $productB, 'percentage', 10.0);

        $this->assertSame(
            72.00,
            round((float) Product::ProductPrice($storeA->slug, $productA->id), 2),
            'premise: store A\'s campaign does reach store A\'s own product, so the figures below '
            . 'are the predicate refusing and not a campaign that never resolved. 80.00 here would '
            . 'mean this fixture measures nothing.'
        );

        $this->assertSame([], Product::productSalesTag($storeA->slug, $productB->id),
            'premise: the badge is already suppressed for the foreign product, which is what makes '
            . 'the charge below a DISAGREEMENT rather than a consistent mistake.');

        $this->assertSame(
            self::FOREIGN_REFUSED,
            round((float) Product::ProductPrice($storeA->slug, $productB->id), 2),
            'store A\'s flash sale was taken off store B\'s product in the CHARGE while the badge '
            . 'for the same pair is suppressed. 72.00 is the discounted figure; 0.00 is GAP-280\'s '
            . 'refusal, which SUPERSEDED this case\'s original expectation of 80.00 -- see the '
            . 'docblock. 80.00 here now means the foreign-product refusal has been removed from '
            . '`Product::ProductPrice()`, which is a wider regression than the campaign leak this '
            . 'case was written for.'
        );

        $this->assertNotSame(
            72.00,
            round((float) Product::ProductPrice($storeA->slug, $productB->id), 2),
            'the campaign leak this case exists for is back: store A\'s 10% came off store B\'s '
            . 'product. Asserted separately from the figure above so that the leak is still named '
            . 'even though the refusal now answers before the campaign layer is reached.'
        );

        $this->assertSame(
            self::SALE_PRICE,
            round((float) \App\Models\FlashSale::saleDiscount(
                $storeA, $productB, $productB->id, 0,
                \App\Support\Commerce\SalePriceBase::baseFor($productB)
            ), 2),
            'the product-detail price endpoint (`ProductController::product_price()`) still shows '
            . 'store A\'s campaign off store B\'s product.'
        );

        $explanation = \App\Services\Commerce\PriceExplanation::forProduct($storeA->slug, $productB->id);

        $this->assertNotContains('flash_sale', array_column($explanation['components'], 'code'),
            'the merchant-facing breakdown names a campaign the charge no longer applies, so the '
            . 'explanation disagrees with the charge — which is the one thing PriceExplanation '
            . 'must never do.');

        $this->assertTrue($explanation['reconciled'], sprintf(
            'the breakdown no longer accounts for the charge on a foreign product. Residual %s.',
            (string) $explanation['residual']
        ));
    }

    /**
     * AND THE RECONCILED BREAKDOWN MUST SAY *WHY*, NOT JUST ADD UP.
     *
     * `reconciled => true` is cheap to satisfy wrongly: a breakdown with NO components at all
     * reconciles against a charge of 0.00 by arithmetic, and the merchant is then shown an empty
     * table for a price the engine deliberately refused. That is the failure the case above cannot
     * see, so it is asserted here -- the refusal must be a NAMED component, and the engine must
     * still be the product-price engine rather than the `unexplainable()` shape, which reports
     * `reconciled => false` and is the wrong answer for a charge that is correct.
     */
    public function test_the_breakdown_names_the_refusal_rather_than_reconciling_on_an_empty_table(): void
    {
        [, $storeA, $productA] = $this->catalogue();
        [, $storeB, $productB] = $this->catalogue();

        $this->flashSale($storeA, $productB, 'percentage', 10.0);

        $foreign = \App\Services\Commerce\PriceExplanation::forProduct($storeA->slug, $productB->id);

        $this->assertSame(\App\Services\Commerce\PriceExplanation::ENGINE_PRODUCT_PRICE, $foreign['engine'],
            'the foreign pair was reported through the wrong engine.');

        $this->assertSame(self::FOREIGN_REFUSED, round((float) $foreign['unit_charged'], 2),
            'premise: the engine refused, so the breakdown below is being checked against a refusal '
            . 'and not against a real price.');

        $this->assertContains('foreign_product_refused', array_column($foreign['components'], 'code'),
            'the breakdown reconciles against a charge of 0.00 without naming WHY it is 0.00, so a '
            . 'merchant reading it is shown an empty table for a deliberate refusal.');

        $this->assertContains('foreign_product_refused', $foreign['notes'],
            'the refusal is not in the notes, which is what a client reads when it does not render '
            . 'the component table.');

        $this->assertTrue($foreign['reconciled'],
            'premise: the named refusal still reconciles.');

        $own = \App\Services\Commerce\PriceExplanation::forProduct($storeA->slug, $productA->id);

        $this->assertNotContains('foreign_product_refused', array_column($own['components'], 'code'),
            'premise: the store\'s OWN product is not reported as foreign, so the assertions above '
            . 'are the predicate firing and not this component being pushed unconditionally.');
    }

    /**
     * AND THE PROCESS TIMEZONE IS STILL SET ON EVERY PATH THROUGH THE PREDICATE.
     *
     * `date_default_timezone_set('Asia/Kolkata')` is PROCESS-GLOBAL and all four shipped copies of
     * this loop set it as their first statement, so the leak reaches everything that calls `now()`
     * later in the same request — an order's `created_at` included. The lift must not quietly stop
     * that happening on a path that refuses, which would move a timestamp by five and a half hours
     * on exactly the inputs nobody tests. The method's own docblock states the ordering; this
     * asserts it.
     */
    public function test_the_predicate_sets_the_process_timezone_even_on_the_paths_that_refuse(): void
    {
        [, $storeA] = $this->catalogue();
        [, , $productB] = $this->catalogue();

        /* The process zone is global and outlives this method, so it is put back. */
        $ssZoneBefore = date_default_timezone_get();

        foreach ([
            'a foreign product supplied by the caller' => fn () => Product::activeFlashSaleFor(
                $storeA->id, $productB->id, $productB),
            'a foreign product the predicate loads itself' => fn () => Product::activeFlashSaleFor(
                $storeA->id, $productB->id),
            'no resolvable store' => fn () => Product::activeFlashSaleFor(0, $productB->id),
        ] as $what => $call) {
            date_default_timezone_set('UTC');

            $this->assertNull($call(), "premise: {$what} resolves no campaign.");

            $this->assertSame('Asia/Kolkata', date_default_timezone_get(), sprintf(
                'the predicate returned for %s without setting the process timezone the four '
                . 'shipped copies set as their first statement.', $what
            ));
        }

        date_default_timezone_set($ssZoneBefore);
    }

    /** The rendered label still renders — `productSalesPage()` shares the predicate too. */
    public function test_the_rendered_label_still_shows_a_live_campaign(): void
    {
        [, $store, $product] = $this->catalogue();
        $this->flashSale($store, $product, 'flat', 15.0);

        $html = Product::productSalesPage($store->slug, $product->id);

        $this->assertNotSame('', trim(strip_tags($html)),
            'the rendered sale label is empty for a live campaign, so the storefront card shows '
            . 'nothing where the discount should be.');
    }

    /*
    |--------------------------------------------------------------------------
    | fixture
    |--------------------------------------------------------------------------
    */

    /** @return array{0: User, 1: Store, 2: Product} */
    private function catalogue(bool $outOfStock = false): array
    {
        [$merchant, $store] = $this->makeTenant();
        Cache::forget('admin_details');

        $product = new Product();
        $product->forceFill([
            'name' => 'Badge Widget ' . uniqid(),
            'slug' => 'badge-widget-' . strtolower(substr(uniqid(), -8)),
            'description' => 'x',
            'price' => self::LIST_PRICE,
            'sale_price' => self::SALE_PRICE,
            'product_stock' => $outOfStock ? 0 : 50,
            'track_stock' => 0,
            'stock_status' => $outOfStock ? 'out_of_stock' : 'in_stock',
            'status' => 1,
            'variant_product' => 0,
            'store_id' => $store->id,
            'created_by' => $merchant->id,
        ])->save();

        return [$merchant, $store, $product];
    }

    private function labelFor(Store $store, Product $product): array
    {
        $this->flashSale($store, $product, 'percentage', 5.0);

        return Product::productSalesTag($store->slug, $product->id);
    }

    private function flashSale(Store $store, Product $product, string $type, float $amount): void
    {
        $sale = new FlashSale();
        $sale->forceFill([
            'name' => 'Campaign ' . uniqid(),
            'start_date' => now()->subDay()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'start_time' => '00:00:00',
            'end_time' => '23:59:00',
            'sale_product' => json_encode([$product->id]),
            'discount_type' => $type,
            'discount_amount' => $amount,
            'is_active' => 1,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ])->save();

        (new FlashSale)->flushCache();
    }

    /**
     * Make `module_is_active('PreOrder')` true for this principal, load the module's class, and
     * switch the store's pre-ordering on.
     *
     * BOTH GUARDS ARE SIGNED IN, IN THIS ORDER, and the order is the whole trick. The suppression
     * reads `auth('customers')->user()`, so a customer must hold the `customers` guard; but
     * `module_is_active()` with no route resolves its principal from `Auth::check()` on the
     * DEFAULT guard, and `actingAs($customer, 'customers')` MAKES `customers` the default
     * (`CLAUDE.md` §1). Signing the merchant in afterwards puts the default back to `web` while
     * the customer keeps its own guard, so both reads answer the way a real storefront request
     * answers.
     *
     * Two switches are set because `module_is_active()` reads a different one depending on the
     * route, and `ActivatedModule()` intersects the owner's rows with `Module::getByStatus(1)` —
     * which IS the `add_on_managers` table — so the row controls REACHABILITY and `loadAddons()`
     * controls whether the class exists. A fixture with only one of them gets a module the helper
     * admits and whose class is missing, which is a fatal rather than a failure.
     */
    private function activatePreOrder(User $merchant, Store $store): void
    {
        AddOnManager::create([
            'module' => 'PreOrder', 'name' => 'PreOrder',
            'monthly_price' => 0, 'yearly_price' => 0, 'is_enable' => 1,
            'package_name' => 'pre-order',
        ]);

        \App\Models\userActiveModule::create(['user_id' => $merchant->id, 'module' => 'PreOrder']);

        DB::table('plans')->where('id', $merchant->plan_id)->update(['modules' => 'PreOrder']);

        Cache::flush();

        $provider = new \App\Providers\PackageServiceProvider($this->app);
        $loadAddons = new \ReflectionMethod($provider, 'loadAddons');
        $loadAddons->invoke($provider, ['PreOrder']);

        /*
         * Only the columns the guard reads. The module's own migration does not run in this
         * suite, and a fuller hand copy of a file this repository must not edit would be a second
         * transcription of it -- the same reasoning `PreOrderAndBackorderStayIndependentTest`
         * records for this table.
         */
        if (! Schema::hasTable('pre_orders')) {
            Schema::create('pre_orders', function ($table) {
                $table->id();
                $table->string('enable_pre_order')->default('off');
                $table->unsignedBigInteger('store_id')->nullable()->index();
            });
        }

        DB::table('pre_orders')->insert(['enable_pre_order' => 'on', 'store_id' => $store->id]);

        $customer = new Customer();
        $customer->forceFill([
            /* `customers` has `first_name`/`last_name`, not `name` -- measured as a red run. */
            'first_name' => 'Shopper',
            'last_name' => (string) substr(uniqid(), -6),
            'email' => 'shopper' . uniqid() . '@example.test',
            'password' => bcrypt('secret-' . uniqid()),
            'store_id' => $store->id,
            'created_by' => $merchant->id,
        ])->save();

        $this->actingAs($customer, 'customers');
        $this->actingAs($merchant);
    }
}
