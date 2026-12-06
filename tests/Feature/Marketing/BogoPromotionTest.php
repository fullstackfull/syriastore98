<?php

namespace Tests\Feature\Marketing;

use App\Models\Plan;
use App\Models\Setting;
use App\Support\Promotions\BogoRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `MKT-003` — THE MERCHANT'S RULE: WHAT IT SHIPS AS, WHAT IT REFUSES TO READ, AND WHEN IT STANDS DOWN.
 * =================================================================================================
 *
 * {@see \App\Services\Commerce\BogoBasketAllocator} decides which units are free and
 * `BogoBasketAllocatorTest` drills that arithmetic without a database. This file is about the ROW:
 * the shipped state, the bounds applied on READ as well as on write, and the one-authority boundary
 * against the vendored pricing engine.
 *
 * THE BOUNDS ARE ASSERTED ON READ AND NOT ONLY THROUGH THE FORM, because `settings` rows are
 * written by console commands, seeders and (in this deployment's history) by hand. `SavedView` and
 * `SegmentDefinition` already re-sanitise on read for the same reason: the row outlives the code
 * that wrote it, and this row decides what a shopper is charged.
 */
final class BogoPromotionTest extends SecurityTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    private function setting($store, string $name, $value): void
    {
        Setting::putForStore($name, (string) $value, (int) $store->id, 1);
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The shipped state
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_store_that_has_set_nothing_gives_nothing_away(): void
    {
        /*
         * THE SHIPPED STATE IS THE ONE EVERY EXISTING STORE IS IN, and this requirement changes what
         * a shopper is charged -- so the default has to be "nothing". A migration, a seeder or this
         * code landing must not start a promotion anybody's customers can see.
         */
        [, $store] = $this->makeTenant();

        $rule = BogoRule::forStore((int) $store->id);

        $this->assertFalse($rule->enabled);
        $this->assertFalse($rule->givesAnythingAway());
    }

    public function test_the_defaults_are_pre_filled_for_the_form_without_being_switched_on(): void
    {
        /*
         * A FORM OF EMPTY BOXES IS A WORSE DEFAULT THAN A FORM OF SENSIBLE NUMBERS THAT IS OFF: the
         * merchant can see what the feature would do before deciding. The TOGGLE is the only thing
         * that ships unset.
         */
        [, $store] = $this->makeTenant();

        $rule = BogoRule::forStore((int) $store->id);

        $this->assertSame(BogoRule::DEFAULT_BUY_QTY, $rule->buyQty);
        $this->assertSame(BogoRule::DEFAULT_FREE_QTY, $rule->freeQty);
        $this->assertSame(BogoRule::DEFAULT_SCOPE, $rule->scope);
        $this->assertSame(BogoRule::DEFAULT_MAX_FREE_UNITS, $rule->maxFreeUnits);
        $this->assertFalse($rule->enabled, 'the defaults arrived switched ON');
    }

    public function test_the_default_scope_is_the_product_and_not_the_basket(): void
    {
        // POLICY DECISION 5, asserted as a fact rather than left in a docblock: the default must not
        // be the widest reading, because that gives away the cheapest thing in a basket for buying
        // two of something else.
        $this->assertSame(BogoRule::SCOPE_PRODUCT, BogoRule::DEFAULT_SCOPE);
        $this->assertNotSame(BogoRule::SCOPE_BASKET, BogoRule::DEFAULT_SCOPE);
    }

    public function test_a_rule_is_stored_and_read_back_whole(): void
    {
        [, $store] = $this->makeTenant();

        BogoRule::saveFor((int) $store->id, 1, true, 3, 2, BogoRule::SCOPE_VARIANT, 6);

        $rule = BogoRule::forStore((int) $store->id);

        $this->assertTrue($rule->enabled);
        $this->assertSame(3, $rule->buyQty);
        $this->assertSame(2, $rule->freeQty);
        $this->assertSame(BogoRule::SCOPE_VARIANT, $rule->scope);
        $this->assertSame(6, $rule->maxFreeUnits);
        $this->assertTrue($rule->givesAnythingAway());
        $this->assertSame(5, $rule->groupSize(), 'buy 3 get 2 is a group of five units');
    }

    public function test_one_stores_rule_is_not_another_stores_rule(): void
    {
        /*
         * `Setting` IS NOT IN `scoped_models`, so nothing filters it by tenant for any principal --
         * CLAUDE.md's table. The store predicate in `forStore()` is therefore the only thing keeping
         * one merchant's promotion out of another's baskets.
         */
        [, $mine] = $this->makeTenant();
        [, $theirs] = $this->makeTenant();

        BogoRule::saveFor((int) $mine->id, 1, true, 1, 1, BogoRule::SCOPE_BASKET, 3);

        $this->assertTrue(BogoRule::forStore((int) $mine->id)->enabled);
        $this->assertFalse(BogoRule::forStore((int) $theirs->id)->enabled,
            "one store's promotion switched on in another store");
        $this->assertSame(BogoRule::DEFAULT_SCOPE, BogoRule::forStore((int) $theirs->id)->scope);
    }

    public function test_there_is_no_ambient_rule_for_no_store(): void
    {
        $this->assertFalse(BogoRule::forStore(0)->givesAnythingAway());
        $this->assertFalse(BogoRule::forStore(-1)->givesAnythingAway());
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * What the reader refuses to believe
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_quantity_out_of_range_is_clamped_on_read(): void
    {
        [, $store] = $this->makeTenant();

        $this->setting($store, BogoRule::SETTING_ENABLED, '1');
        $this->setting($store, BogoRule::SETTING_BUY_QTY, '999999');
        $this->setting($store, BogoRule::SETTING_FREE_QTY, '-4');
        $this->setting($store, BogoRule::SETTING_MAX_FREE_UNITS, '10000000');

        $rule = BogoRule::forStore((int) $store->id);

        $this->assertSame(BogoRule::MAX_BUY_QTY, $rule->buyQty);
        $this->assertSame(1, $rule->freeQty, 'a negative free quantity became the floor, not a credit');
        $this->assertSame(BogoRule::MAX_MAX_FREE_UNITS, $rule->maxFreeUnits);
    }

    public function test_a_quantity_that_is_not_a_number_falls_back_to_the_default(): void
    {
        /*
         * `filter_var(..., FILTER_VALIDATE_INT)` AND NOT `(int)`, which is the difference between
         * reading `'3 free'` as a refusal and reading it as THREE. The same choice
         * `ReferralProgramme::parseCode()` records.
         */
        [, $store] = $this->makeTenant();

        foreach (['', '   ', 'two', '3 free', '2.5', 'null'] as $junk) {
            $this->setting($store, BogoRule::SETTING_BUY_QTY, $junk);

            $this->assertSame(BogoRule::DEFAULT_BUY_QTY, BogoRule::forStore((int) $store->id)->buyQty,
                "[{$junk}] was read as a quantity");
        }
    }

    public function test_an_unrecognised_scope_falls_back_to_the_default_and_not_to_the_widest(): void
    {
        /*
         * THE DIRECTION OF THIS FALLBACK IS THE WHOLE POINT. A stored scope nobody can account for
         * -- a renamed constant, a hand-edited row, a future scope rolled back -- must not become
         * "any units in the basket", which is the most expensive reading there is.
         */
        [, $store] = $this->makeTenant();

        $this->setting($store, BogoRule::SETTING_ENABLED, '1');

        foreach (['', 'anything', 'BASKET', 'category', '1'] as $junk) {
            $this->setting($store, BogoRule::SETTING_SCOPE, $junk);

            $this->assertSame(BogoRule::DEFAULT_SCOPE, BogoRule::forStore((int) $store->id)->scope,
                "[{$junk}] was accepted as a scope");
        }

        // And a real one still reads through, so the fallback is a fallback.
        $this->setting($store, BogoRule::SETTING_SCOPE, BogoRule::SCOPE_BASKET);

        $this->assertSame(BogoRule::SCOPE_BASKET, BogoRule::forStore((int) $store->id)->scope);
    }

    public function test_the_toggle_is_the_only_thing_that_decides_whether_it_is_on(): void
    {
        /*
         * `trim(...) !== ''` IS THE TEST, so the OFF state is an empty string and not the literal
         * `'0'`. That matters because `saveFor()` writes `''` for off: a reader asking `== '1'`
         * would agree, but a reader asking `(bool)` would read `'0'` as TRUE and switch a promotion
         * on for every store that had ever turned one off.
         */
        [, $store] = $this->makeTenant();

        BogoRule::saveFor((int) $store->id, 1, true, 2, 1, BogoRule::SCOPE_PRODUCT, 5);
        $this->assertTrue(BogoRule::forStore((int) $store->id)->enabled);

        BogoRule::saveFor((int) $store->id, 1, false, 2, 1, BogoRule::SCOPE_PRODUCT, 5);
        $this->assertFalse(BogoRule::forStore((int) $store->id)->enabled);

        $this->assertSame('', (string) Setting::where('store_id', $store->id)
            ->where('name', BogoRule::SETTING_ENABLED)->value('value'),
            'the off state is stored as something other than an empty string, so a (bool) reader '
            . 'elsewhere would read it as on');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * One authority per basket
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_store_with_no_pricing_module_does_not_stand_down(): void
    {
        [, $store] = $this->makeTenant();

        $this->assertFalse(BogoRule::standsDownFor((int) $store->id));
    }

    public function test_a_store_whose_plan_carries_the_pricing_module_and_has_rules_stands_down(): void
    {
        /*
         * THE TWO HALVES ARE BOTH REQUIRED, and this drives each separately -- because the two
         * basket readers' own condition is `plan carries the module AND the store has rules`, and a
         * stand-down keyed on only one of them would either disable a first-party promotion for a
         * store the vendored engine never runs for, or let both engines discount one basket.
         */
        $this->requireTable('plans');

        [$merchant, $store] = $this->makeTenant();

        if (! Schema::hasTable('product_pricing_rules')) {
            Schema::create('product_pricing_rules', function ($table): void {
                $table->id();
                $table->integer('store_id')->default(0);
                $table->timestamps();
            });
        }

        $plan = Plan::create([
            'name' => 'Pricing plan ' . uniqid('', true),
            'price' => 0,
            'duration' => 'Lifetime',
            'modules' => 'ProductPricing,Campaigns',
            'enable_chatgpt' => 0,
            'created_by' => 1,
            'themes' => '[]',
            'storage_limit' => 0,
        ]);

        // (a) the plan alone is not enough.
        DB::table('users')->where('id', $merchant->id)->update(['plan_id' => $plan->id]);
        DB::table('stores')->where('id', $store->id)->update(['created_by' => $merchant->id]);

        $this->assertFalse(BogoRule::standsDownFor((int) $store->id),
            'the plan carries the module but the store has no rules, so the vendored engine never '
            . 'runs for it and this promotion must not stand down');

        // (b) a rule row for ANOTHER store is still not enough.
        DB::table('product_pricing_rules')->insert([
            'store_id' => (int) $store->id + 9999,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertFalse(BogoRule::standsDownFor((int) $store->id),
            "another store's pricing rule stood this store's promotion down");

        // (c) both halves, for this store.
        DB::table('product_pricing_rules')->insert([
            'store_id' => (int) $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertTrue(BogoRule::standsDownFor((int) $store->id),
            'two engines would now discount one basket');
    }

    public function test_a_plan_without_the_module_does_not_stand_down_even_with_rules(): void
    {
        $this->requireTable('plans');

        [$merchant, $store] = $this->makeTenant();

        if (! Schema::hasTable('product_pricing_rules')) {
            Schema::create('product_pricing_rules', function ($table): void {
                $table->id();
                $table->integer('store_id')->default(0);
                $table->timestamps();
            });
        }

        $plan = Plan::create([
            'name' => 'Plain plan ' . uniqid('', true),
            'price' => 0,
            'duration' => 'Lifetime',
            'modules' => 'Campaigns,Marketing',
            'enable_chatgpt' => 0,
            'created_by' => 1,
            'themes' => '[]',
            'storage_limit' => 0,
        ]);

        DB::table('users')->where('id', $merchant->id)->update(['plan_id' => $plan->id]);
        DB::table('stores')->where('id', $store->id)->update(['created_by' => $merchant->id]);
        DB::table('product_pricing_rules')->insert([
            'store_id' => (int) $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertFalse(BogoRule::standsDownFor((int) $store->id),
            'the rules exist but the plan does not carry the module, so the basket readers never '
            . 'invoke the vendored engine and this promotion is the only authority there is');
    }

    public function test_the_sentence_names_both_numbers(): void
    {
        [, $store] = $this->makeTenant();

        $rule = BogoRule::saveFor((int) $store->id, 1, true, 3, 2, BogoRule::SCOPE_PRODUCT, 5);

        $sentence = $rule->sentence();

        $this->assertStringContainsString('3', $sentence);
        $this->assertStringContainsString('2', $sentence);
    }
}
