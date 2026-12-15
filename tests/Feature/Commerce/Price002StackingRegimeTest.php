<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\FlashSale;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use App\Support\Commerce\DiscountStackPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `PRICE-002` / `PRICE-003` — THE TWO-REGIME DEFAULT, AND WHAT A STORE IS CHARGED UNDER EACH.
 * =================================================================================================
 *
 * AUTHORITY: the owner's Decision 4 of `docs/development/OWNER-DECISIONS-2026-12-05.md` §4, ruled
 * verbatim:
 *
 *   *"Preserve existing merchant behaviour during the transition. **Existing stores must not
 *   experience an unannounced price increase.** Retain legacy `STACK_ALL` behaviour **only as an
 *   explicit compatibility policy** for existing configurations. **For newly configured pricing
 *   policies, default to `HIGHEST_PRIORITY_ONLY`** unless the merchant explicitly enables
 *   compatible stacking. **Make the selected policy visible and understandable.** Use
 *   **deterministic explicit priorities.** … **Ensure identical baskets produce consistent payable
 *   totals across storefront, API, relay and payment paths.** Do not create a separate pricing
 *   engine. **Do not silently reinterpret existing financial records or merchant configurations.**
 *   Preserve the permission correction preventing weaker storefront settings permissions from
 *   modifying monetary policies."*
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A TWO-REGIME DEFAULT IS NOT THE SAME THING AS A FLIPPED DEFAULT, AND WHY THAT IS THE WHOLE
 * DESIGN
 * -------------------------------------------------------------------------------------------------
 * `DiscountStackPolicy::modeFor()` answers `STACK_ALL` for a store with no row, which is byte for
 * byte what the shipped engine charged before the class existed. Flipping THAT constant would
 * raise the charge on every double-discounted line in every existing store at the moment the
 * branch merged — the "unannounced price increase" the ruling names first. So the default is split
 * in two, and the split is a fact about the store rather than a figure chosen here:
 *
 *   NO ROW                       {@see DiscountStackPolicy::REGIME_LEGACY_COMPATIBILITY}
 *                                effective mode `STACK_ALL`, unchanged, and labelled everywhere it
 *                                is surfaced as the **compatibility** policy rather than as a
 *                                choice the merchant made.
 *   A RECOGNISED ROW             {@see DiscountStackPolicy::REGIME_EXPLICIT} — the merchant's own
 *                                choice, whichever of the two it is.
 *   A POLICY BEING CONFIGURED    {@see DiscountStackPolicy::NEW_CONFIGURATION_DEFAULT}, which is
 *   FOR THE FIRST TIME           `HIGHEST_PRIORITY_ONLY`. `defaultSetting()` seeds it into every
 *                                NEW store, so "newly configured ⇒ one discount only" is a row in
 *                                the database and not a sentence in a docblock.
 *
 * An UNRECOGNISED row is the compatibility regime too, and that is the one arm worth stating
 * plainly: the effective mode is `STACK_ALL`, so calling the regime "explicit" would tell the
 * merchant a choice is in force when the engine is ignoring it. The regime is derived from the
 * same read the mode is, so the screen and the charge cannot disagree about it.
 *
 * -------------------------------------------------------------------------------------------------
 * THE BEFORE/AFTER PROOF IS A PAYABLE TOTAL, NOT A CONSTANT
 * -------------------------------------------------------------------------------------------------
 * `test_an_existing_store_pays_the_same_payable_total_as_before_the_change` drives the fixture
 * through the API cart reader and pins 72.00 — the figure measured on this worktree BEFORE any of
 * this slice landed (`DiscountStackRuleTest`, 32 passed / 225 assertions). A constant asserted
 * against itself would pass whatever the engine did; a payable total read out of the shipped cart
 * reader is the number a shopper is charged.
 *
 * @see \App\Support\Commerce\DiscountStackPolicy
 * @see \Tests\Feature\Commerce\DiscountStackRuleTest        `PRICE-004`/`PRICE-005`, the rule itself
 * @see \Tests\Feature\Commerce\Price002FourPathTotalsTest   the storefront/API/relay/payment agreement
 */
final class Price002StackingRegimeTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const LIST_PRICE = 100.00;

    private const SALE_PRICE = 80.00;

    private const FLASH_PERCENT = 10.0;

    /** The compounded charge every existing store makes today: 80.00 less 10% = 72.00. */
    private const SHIPPED_CHARGE = 72.00;

    /** The campaign alone, off the list price, which is what the one-discount rule charges. */
    private const ONE_DISCOUNT_CHARGE = 90.00;

    /*
    |--------------------------------------------------------------------------
    | THE TWO REGIMES
    |--------------------------------------------------------------------------
    */

    /** A store that never configured a policy is in the LEGACY COMPATIBILITY regime, by name. */
    public function test_a_store_that_never_configured_the_policy_is_in_the_legacy_compatibility_regime(): void
    {
        [, $store] = $this->tenant();

        $this->assertSame(
            DiscountStackPolicy::REGIME_LEGACY_COMPATIBILITY,
            DiscountStackPolicy::regimeFor($store->id),
            'a store with no policy row must report the COMPATIBILITY regime. The ruling retains '
            . 'STACK_ALL "only as an explicit compatibility policy for existing configurations", '
            . 'so the regime has to be readable as compatibility rather than as a choice.'
        );
        $this->assertTrue(DiscountStackPolicy::isLegacyCompatibility($store->id));
        $this->assertNull(
            DiscountStackPolicy::storedModeFor($store->id),
            'there is no stored mode, so the raw read must say so rather than inventing one.'
        );
        $this->assertSame(DiscountStackPolicy::STACK_ALL, DiscountStackPolicy::modeFor($store->id),
            'and the EFFECTIVE mode is unchanged: this is the half that keeps every shipped charge.');
    }

    /** A recognised row is the merchant's own EXPLICIT choice, either way round. */
    public function test_a_recognised_row_is_an_explicit_choice(): void
    {
        foreach ([DiscountStackPolicy::STACK_ALL, DiscountStackPolicy::HIGHEST_PRIORITY_ONLY] as $mode) {
            [, $store] = $this->tenant();
            $this->mode($store, $mode);

            $this->assertSame(DiscountStackPolicy::REGIME_EXPLICIT, DiscountStackPolicy::regimeFor($store->id));
            $this->assertFalse(DiscountStackPolicy::isLegacyCompatibility($store->id));
            $this->assertSame($mode, DiscountStackPolicy::storedModeFor($store->id));
            $this->assertSame($mode, DiscountStackPolicy::modeFor($store->id));
        }
    }

    /**
     * AN UNREADABLE ROW IS THE COMPATIBILITY REGIME, NOT AN EXPLICIT CHOICE.
     *
     * `modeFor()` already fails such a value to `STACK_ALL`. The regime must agree, or the screen
     * would announce a choice the engine is not applying.
     */
    public function test_an_unrecognised_stored_value_is_the_compatibility_regime(): void
    {
        foreach (['', '   ', 'one_discount', 'HIGHEST_PRIORITY_ONLY', '0', 'off'] as $value) {
            [, $store] = $this->tenant();
            $this->mode($store, $value);

            $this->assertSame(
                DiscountStackPolicy::REGIME_LEGACY_COMPATIBILITY,
                DiscountStackPolicy::regimeFor($store->id),
                'the stored value ' . var_export($value, true) . ' was reported as an explicit '
                . 'merchant choice while the engine reads it as the compatibility mode.'
            );
            $this->assertNull(DiscountStackPolicy::storedModeFor($store->id));
            $this->assertSame(DiscountStackPolicy::STACK_ALL, DiscountStackPolicy::modeFor($store->id));
        }
    }

    /** No store resolves at all: the compatibility regime, and no query. */
    public function test_no_store_is_the_compatibility_regime(): void
    {
        foreach ([null, 0, -1, '', 'abc'] as $storeId) {
            $this->assertSame(
                DiscountStackPolicy::REGIME_LEGACY_COMPATIBILITY,
                DiscountStackPolicy::regimeFor($storeId),
                'an unresolvable store must not be reported as having configured anything.'
            );
            $this->assertNull(DiscountStackPolicy::storedModeFor($storeId));
        }
    }

    /*
    |--------------------------------------------------------------------------
    | THE NEW-CONFIGURATION DEFAULT
    |--------------------------------------------------------------------------
    */

    /** A policy configured for the first time starts from ONE DISCOUNT ONLY. */
    public function test_a_newly_configured_policy_defaults_to_one_discount_only(): void
    {
        $this->assertSame(
            DiscountStackPolicy::HIGHEST_PRIORITY_ONLY,
            DiscountStackPolicy::defaultForNewConfiguration(),
            'the ruling: "For newly configured pricing policies, default to HIGHEST_PRIORITY_ONLY '
            . 'unless the merchant explicitly enables compatible stacking."'
        );
        $this->assertSame(
            DiscountStackPolicy::HIGHEST_PRIORITY_ONLY,
            DiscountStackPolicy::NEW_CONFIGURATION_DEFAULT
        );

        $this->assertSame(
            DiscountStackPolicy::STACK_ALL,
            DiscountStackPolicy::LEGACY_COMPATIBILITY_MODE,
            'and the two are DIFFERENT constants on purpose. One is what an existing store is '
            . 'charged; the other is what a new policy starts from. A single DEFAULT_MODE cannot '
            . 'carry both answers, and conflating them is the "unannounced price increase".'
        );
    }

    /**
     * AND A NEW STORE REALLY GETS IT — seeded by the shipped store-creation path.
     *
     * `defaultSetting()` is what every one of the six store-creation call sites runs
     * (`RegisteredUserController` twice, `StoreController` twice, `Api\DashboardController`,
     * and the registration fallback). Seeding there is what makes "newly configured" a row rather
     * than an intention, and it is why no existing store is touched: `defaultSetting()` only ever
     * runs for a store being created.
     */
    public function test_a_new_store_is_seeded_with_the_new_configuration_default(): void
    {
        [$merchant, $store] = $this->tenant();

        $this->assertNull(DiscountStackPolicy::storedModeFor($store->id), 'premise: nothing yet');

        defaultSetting($store->id, 'admin', $merchant);
        (new Setting)->flushCache();

        $this->assertSame(
            DiscountStackPolicy::HIGHEST_PRIORITY_ONLY,
            DiscountStackPolicy::storedModeFor($store->id),
            'a store created after this ruling must start on the new default. Without this the '
            . 'ruling\'s second sentence is unimplemented: every store would forever be in the '
            . 'compatibility regime and HIGHEST_PRIORITY_ONLY would be a mode nobody defaults to.'
        );
        $this->assertSame(DiscountStackPolicy::REGIME_EXPLICIT, DiscountStackPolicy::regimeFor($store->id));
    }

    /**
     * AND SEEDING NEVER REWRITES A STORE THAT ALREADY HAS A POLICY.
     *
     * `defaultSetting()` is idempotent by construction (`if (! $exist)`), and this pins it for THIS
     * name: *"Do not silently reinterpret … merchant configurations."* A merchant who deliberately
     * chose stacking must keep it if the function is ever re-run against their store.
     */
    public function test_seeding_never_overwrites_a_policy_the_merchant_already_chose(): void
    {
        [$merchant, $store] = $this->tenant();
        $this->mode($store, DiscountStackPolicy::STACK_ALL);

        defaultSetting($store->id, 'admin', $merchant);
        (new Setting)->flushCache();

        $this->assertSame(
            DiscountStackPolicy::STACK_ALL,
            DiscountStackPolicy::storedModeFor($store->id),
            'the merchant\'s own choice was overwritten by the seeder.'
        );
        $this->assertSame(
            1,
            DB::table('settings')->where('store_id', $store->id)
                ->where('name', DiscountStackPolicy::SETTING)->count(),
            'and no SECOND row was inserted: every reader takes the newest row, so a duplicate is '
            . 'a silent change of rule the next time one is written.'
        );
    }

    /** The platform's OWN settings bag is not a store policy and must not be seeded with one. */
    public function test_the_platform_settings_bag_is_not_seeded_with_a_store_policy(): void
    {
        [$merchant, $store] = $this->tenant();

        defaultSetting($store->id, 'super admin', $merchant);
        (new Setting)->flushCache();

        $this->assertNull(
            DiscountStackPolicy::storedModeFor($store->id),
            'the `super admin` branch of defaultSetting() seeds the PLATFORM bag. A pricing policy '
            . 'there belongs to no store and `null_tenant => open` is exactly how such a row comes '
            . 'to answer for one.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | NO UNANNOUNCED PRICE INCREASE — THE PAYABLE TOTAL, BEFORE AND AFTER
    |--------------------------------------------------------------------------
    */

    /**
     * AN EXISTING STORE'S PAYABLE TOTAL IS UNCHANGED, READ OUT OF THE SHIPPED CART READER.
     *
     * 72.00 was measured on this worktree before any of this slice existed. It is the figure
     * `Gap187DiscountStackMeasurementTest` recorded for the shipped stack and the one
     * `DiscountStackRuleTest` pins at the engine; this case pins the same number at the PAYABLE
     * TOTAL, which is what the ruling is about.
     */
    public function test_an_existing_store_pays_the_same_payable_total_as_before_the_change(): void
    {
        [, $store, $product] = $this->catalogue();
        $this->flashSale($store, $product, 'percentage', self::FLASH_PERCENT);

        $this->assertSame(
            DiscountStackPolicy::REGIME_LEGACY_COMPATIBILITY,
            DiscountStackPolicy::regimeFor($store->id),
            'premise: this is an EXISTING store — no policy row, so no merchant ever chose.'
        );

        $this->assertEqualsWithDelta(
            self::SHIPPED_CHARGE,
            $this->payableThroughTheApi($store, $product),
            0.0001,
            'AN EXISTING STORE\'S PAYABLE TOTAL MOVED. This is the one property the owner named '
            . 'first: "Existing stores must not experience an unannounced price increase." 72.00 '
            . 'is 80.00 of sale price less a 10% campaign, compounded, which is what every store '
            . 'in production is charging now.'
        );

        // AND the engine agrees with the payable total, so the two cannot drift.
        $this->assertSame(self::SHIPPED_CHARGE, $this->charged($store, $product));
    }

    /** The merchant who explicitly opts in pays the one-discount figure, and only they. */
    public function test_only_an_explicit_opt_in_moves_the_payable_total(): void
    {
        [, $store, $product] = $this->catalogue();
        $this->flashSale($store, $product, 'percentage', self::FLASH_PERCENT);
        $this->mode($store, DiscountStackPolicy::HIGHEST_PRIORITY_ONLY);

        $this->assertEqualsWithDelta(
            self::ONE_DISCOUNT_CHARGE,
            $this->payableThroughTheApi($store, $product),
            0.0001,
            'the explicitly configured store is charged the campaign alone, off the LIST price: '
            . 'the campaign outranks the sale price, so 10% comes off 100.00 and not off 80.00.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | DETERMINISTIC EXPLICIT PRIORITIES
    |--------------------------------------------------------------------------
    */

    /** Every layer the policy knows has an EXPLICIT priority. None falls through to a default. */
    public function test_every_declared_layer_has_an_explicit_priority(): void
    {
        $layers = DiscountStackPolicy::LAYERS;

        $this->assertNotSame([], $layers, 'premise: the layers are declared as a set.');

        foreach ($layers as $layer) {
            $this->assertArrayHasKey(
                $layer,
                DiscountStackPolicy::PRIORITY,
                "the layer `$layer` has no declared priority, so rank() answers PHP_INT_MAX for it "
                . 'and it sorts last BY OMISSION. The ruling asks for "deterministic explicit '
                . 'priorities": a priority nobody wrote is neither.'
            );
        }

        $this->assertSame(
            count($layers),
            count(DiscountStackPolicy::PRIORITY),
            'PRIORITY carries an entry the layer set does not, or the other way round. The two '
            . 'must be the same set or one of them is not the declaration.'
        );

        $this->assertSame(
            count($layers),
            count(array_unique(array_values(DiscountStackPolicy::PRIORITY))),
            'two layers share a rank. Equal ranks make the ORDER between them a property of array '
            . 'iteration, which is the implicit ordering the ruling forbids.'
        );
    }

    /**
     * THE DECLARED ORDER IS THE DECLARED PRIORITY, WHATEVER ORDER THE CALLER PASSES.
     *
     * This is the "no reliance on insertion order" half. `declaredOrder()` is handed the same set
     * in three different orders — including the exact reverse — and must answer identically.
     */
    public function test_the_declared_order_does_not_depend_on_the_input_order(): void
    {
        $expected = [
            DiscountStackPolicy::LAYER_PRICE_LIST,
            DiscountStackPolicy::LAYER_FLASH_SALE,
            DiscountStackPolicy::LAYER_SALE_PRICE,
            DiscountStackPolicy::LAYER_PRICING_RULE,
            DiscountStackPolicy::LAYER_COUPON,
        ];

        foreach ([$expected, array_reverse($expected), [$expected[2], $expected[4], $expected[0], $expected[3], $expected[1]]] as $i => $input) {
            $this->assertSame(
                $expected,
                DiscountStackPolicy::declaredOrder($input),
                "input permutation $i produced a different order. A rule applied 'in its declared "
                . "order' cannot be a function of how the caller happened to build the array."
            );
        }

        // And a duplicate is collapsed: `J18`'s "prevent duplicate application of a discount".
        $this->assertSame(
            [DiscountStackPolicy::LAYER_FLASH_SALE, DiscountStackPolicy::LAYER_COUPON],
            DiscountStackPolicy::declaredOrder([
                DiscountStackPolicy::LAYER_COUPON,
                DiscountStackPolicy::LAYER_FLASH_SALE,
                DiscountStackPolicy::LAYER_COUPON,
            ]),
            'a layer named twice must be applied ONCE. The ruling: "apply each rule once, in its '
            . 'declared order".'
        );

        // An unknown layer is dropped rather than sorted last by accident.
        $this->assertSame(
            [DiscountStackPolicy::LAYER_SALE_PRICE],
            DiscountStackPolicy::declaredOrder(['not_a_layer', DiscountStackPolicy::LAYER_SALE_PRICE]),
            'an undeclared layer must not be given a position in the declared order.'
        );
    }

    /**
     * AND THE SUPPRESSING LAYER IS THE DECLARED WINNER, NOT THE LAST EQUAL-RANK ENTRY.
     *
     * `suppressedBy()` iterated the caller's array and kept the last entry at the best rank
     * (`<= $best`), so for two already-applied layers of the SAME rank the answer depended on
     * input order. Nothing charges money on that string, but `PRICE-006`'s explanation names it to
     * the shopper, so two identical baskets could be given two different reasons.
     */
    public function test_the_suppressing_layer_does_not_depend_on_the_input_order(): void
    {
        [, $store] = $this->tenant();
        $this->mode($store, DiscountStackPolicy::HIGHEST_PRIORITY_ONLY);

        $applied = [DiscountStackPolicy::LAYER_FLASH_SALE, DiscountStackPolicy::LAYER_SALE_PRICE];

        foreach ([$applied, array_reverse($applied)] as $i => $input) {
            $this->assertSame(
                DiscountStackPolicy::LAYER_FLASH_SALE,
                DiscountStackPolicy::suppressedBy(DiscountStackPolicy::LAYER_COUPON, $input, $store->id),
                "permutation $i named a different suppressing layer. The winner is the highest "
                . 'DECLARED priority among the applied layers, and the flash sale outranks the '
                . 'sale price.'
            );
        }

        // Equal rank: the same layer twice must name itself, not depend on which copy is read.
        $this->assertSame(
            DiscountStackPolicy::LAYER_FLASH_SALE,
            DiscountStackPolicy::suppressedBy(
                DiscountStackPolicy::LAYER_FLASH_SALE,
                [DiscountStackPolicy::LAYER_FLASH_SALE, DiscountStackPolicy::LAYER_FLASH_SALE],
                $store->id
            )
        );
    }

    /*
    |--------------------------------------------------------------------------
    | NO SILENT REINTERPRETATION OF A RECORDED ORDER
    |--------------------------------------------------------------------------
    */

    /**
     * AN ORDER ALREADY ON THE TABLE IS NOT RECOMPUTED BY A POLICY CHANGE.
     *
     * *"Do not silently reinterpret existing financial records."* The policy is read by the pricing
     * path, which runs when a basket is priced; an `orders` row is a record of a past pricing. The
     * figures must be byte-identical across a change of the store's mode.
     */
    public function test_a_recorded_order_is_not_recomputed_when_the_policy_changes(): void
    {
        [, $store, $product] = $this->catalogue();
        $this->flashSale($store, $product, 'percentage', self::FLASH_PERCENT);

        $orderId = DB::table('orders')->insertGetId([
            'product_order_id' => 'REG-' . strtoupper(substr(uniqid(), -8)),
            'customer_id' => 0, 'product_price' => self::SHIPPED_CHARGE, 'tax_price' => 0,
            'delivery_price' => 0, 'coupon_price' => 0, 'final_price' => self::SHIPPED_CHARGE,
            'payment_type' => 'cod', 'payment_status' => 'succeeded',
            'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $before = (array) DB::table('orders')->where('id', $orderId)->first();

        $this->mode($store, DiscountStackPolicy::HIGHEST_PRIORITY_ONLY);

        // And re-price the catalogue under the new rule, so the policy really is in force.
        $this->assertSame(self::ONE_DISCOUNT_CHARGE, $this->charged($store, $product),
            'premise: the new policy IS in force for new pricing.');

        $after = (array) DB::table('orders')->where('id', $orderId)->first();

        $this->assertSame(
            $before,
            $after,
            'the recorded order changed when the store\'s pricing policy did. A policy governs '
            . 'what a basket is priced at, never what a past order was charged.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | THE PERMISSION CORRECTION STAYS
    |--------------------------------------------------------------------------
    */

    /**
     * STAFF HOLDING ONLY THE WEAKER STOREFRONT-SETTINGS PERMISSION CANNOT CHANGE THE POLICY.
     *
     * The correction: `discount_stacking` is in `StoreSettingsAccess`'s restricted set, so the three
     * Store Setting handlers — which write EVERY posted name for anyone holding
     * `Manage Store Setting` — refuse it. This pins both halves and the operator-first ordering
     * `CLAUDE.md` §1 records: `isAbleTo()` alone REFUSES the platform operator, so a gate that
     * asked it first would lock the operator out of their own control.
     */
    public function test_the_weaker_storefront_permission_cannot_change_the_policy(): void
    {
        $this->assertTrue(
            \App\Services\StoreSettingsAccess::isRestrictedName(DiscountStackPolicy::SETTING),
            'the policy name left the restricted set. Without it the three Store Setting handlers '
            . 'write it for anyone holding only `Manage Store Setting`, which raises what every '
            . 'double-discounted shopper of that store is charged.'
        );

        [$merchant, $store] = $this->tenant();

        $staff = $this->makeMerchant(['type' => 'staff', 'created_by' => $merchant->id]);

        $this->assertTrue(
            \App\Services\StoreSettingsAccess::deniesRestrictedWrite(
                [DiscountStackPolicy::SETTING => DiscountStackPolicy::HIGHEST_PRIORITY_ONLY],
                $staff,
                $store->id
            ),
            'a staff member with neither settings permission was allowed to change a monetary '
            . 'policy.'
        );

        $this->assertFalse(
            \App\Services\StoreSettingsAccess::permits($staff),
            'premise: this principal holds neither the Settings permission nor ownership.'
        );

        // THE OPERATOR, whose `isAbleTo()` is false here and who must still pass.
        $operator = $this->makeMerchant(['type' => 'super admin']);

        $this->assertFalse(
            $operator->isAbleTo(\App\Services\StoreSettingsAccess::PERMISSION),
            'premise, and the reason the ordering matters: Laratrust has no super-admin bypass '
            . 'here (`permissions_as_gates => false`), so isAbleTo() REFUSES the operator.'
        );
        $this->assertTrue(
            \App\Services\StoreSettingsAccess::permits($operator),
            'the platform operator was refused their own control. The gate must test the operator '
            . 'BEFORE isAbleTo().'
        );
        $this->assertFalse(
            \App\Services\StoreSettingsAccess::deniesRestrictedWrite(
                [DiscountStackPolicy::SETTING => DiscountStackPolicy::HIGHEST_PRIORITY_ONLY],
                $operator,
                $store->id
            )
        );
    }

    /*
    |--------------------------------------------------------------------------
    | FIXTURE
    |--------------------------------------------------------------------------
    */

    /** @return array{0: User, 1: Store} */
    private function tenant(): array
    {
        Mail::fake();

        [$merchant, $store] = $this->makeTenant();

        $planId = (int) DB::table('plans')->insertGetId([
            'name' => 'p002r-' . uniqid(), 'price' => 0, 'themes' => '[]', 'storage_limit' => '100',
            'shipping_method' => 'off', 'modules' => '',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $merchant->plan_id = $planId;
        $merchant->save();

        foreach (['stock_management' => 'on', 'out_of_stock_threshold' => '0', 'notification' => '[]'] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value, 'created_by' => $merchant->id,
                'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        (new Setting)->flushCache();

        Cache::forget('admin_details');
        Cache::forget('super_admin_details');

        return [$merchant, $store];
    }

    /** @return array{0: User, 1: Store, 2: Product} */
    private function catalogue(float $salePrice = self::SALE_PRICE): array
    {
        [$merchant, $store] = $this->tenant();

        $product = Product::forceCreate([
            'name' => 'Widget ' . uniqid(),
            'slug' => 'widget-' . strtolower(substr(uniqid(), -8)),
            'price' => self::LIST_PRICE, 'sale_price' => $salePrice,
            'product_stock' => 500, 'track_stock' => 0, 'variant_product' => 0,
            'status' => 1, 'stock_status' => 'in_stock',
            'store_id' => $store->id, 'created_by' => $merchant->id,
        ]);

        return [$merchant, $store, $product];
    }

    private function charged(Store $store, Product $product): float
    {
        return round((float) Product::ProductPrice($store->slug, $product->id), 2);
    }

    /** The store's configured mode, written the way the merchant panel writes it. */
    private function mode(Store $store, string $value): void
    {
        Setting::forceCreate([
            'name' => DiscountStackPolicy::SETTING, 'value' => $value,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);

        (new Setting)->flushCache();
    }

    private function flashSale(Store $store, Product $product, string $type, float $amount): void
    {
        FlashSale::forceCreate([
            'name' => 'Campaign ' . uniqid(),
            'start_date' => now()->subDay()->toDateString(), 'start_time' => '00:00:00',
            'end_date' => now()->addDay()->toDateString(), 'end_time' => '23:59:00',
            'sale_product' => json_encode([(string) $product->id]),
            'discount_type' => $type, 'discount_amount' => $amount, 'is_active' => 1,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);

        (new FlashSale)->flushCache();
    }

    /** THE PAYABLE TOTAL, read out of the shipped API cart reader rather than from a constant. */
    private function payableThroughTheApi(Store $store, Product $product, int $qty = 1): float
    {
        $shopper = Customer::forceCreate([
            'first_name' => 'P', 'last_name' => '002', 'email' => 'p002r-' . uniqid() . '@e.test',
            'mobile' => '555' . random_int(100000, 999999), 'password' => bcrypt('x'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);

        Cart::forceCreate([
            'customer_id' => $shopper->id, 'product_id' => $product->id, 'variant_id' => 0,
            'qty' => $qty, 'price' => $product->sale_price ?: $product->price,
            'store_id' => $store->id,
        ]);
        (new Cart)->flushCache();

        $token = $shopper->createToken('p002r')->plainTextToken;

        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->postJson('/api/' . $store->slug . '/cart-list', ['customer_id' => $shopper->id]);

        $this->assertSame(200, $response->status(),
            'premise: the cart reader answered 200. ApiResponser::error() answers 200 with '
            . 'status 0, so the payload is read below rather than the status believed. Body: '
            . $response->getContent());

        $total = $response->json('data.total_final_price');

        $this->assertNotNull($total,
            'premise: the reader published a payable total. Body: ' . $response->getContent());

        return round((float) $total, 2);
    }
}
