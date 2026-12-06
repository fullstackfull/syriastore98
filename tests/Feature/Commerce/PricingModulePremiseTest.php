<?php

namespace Tests\Feature\Commerce;

use App\Facades\ModuleFacade as Module;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Commerce\SeedsTaxedCheckoutFixture;

/**
 * `P4-F069` — THE PREMISE A PRICING TEST NEEDS, AND THE FIVE WAYS ONE SILENTLY FAILS WITHOUT IT.
 *
 * The finding: *"`ProductPricing` and `WholesaleProduct` rewrite the cart line price in both readers
 * with zero test coverage."* Its disposition says the remedy can only ever be a TEST, because the
 * code is vendored — and that any such test needs a premise case proving the module really loaded,
 * since `CLAUDE.md` records that a module gate answers `redirect()->route('dashboard')` at **HTTP
 * 200** and a status assertion photographs the dashboard as though it were the screen.
 *
 * **THIS FILE IS THAT PREMISE AND NOTHING MORE. IT DOES NOT PRICE A BASKET THROUGH EITHER MODULE
 * AND MUST NOT BE READ AS COVERAGE OF THE ARITHMETIC `P4-F069` NAMES.** What it does is measure,
 * in both directions, the five premise legs a pricing test must satisfy, each of which was found by
 * driving the real storefront cart reader rather than by reading the helper.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FIVE, EACH MEASURED 2026-12-06
 * -------------------------------------------------------------------------------------------------
 *
 *   1. **`Module::has()` IS TRUE WITH ZERO `add_on_managers` ROWS.** It reads the filesystem, so the
 *      obvious premise check — *"the module exists"* — passes in a suite that cannot reach a line of
 *      the module's code. Anyone keying a premise on `has()` has keyed it on the repository's
 *      directory listing.
 *
 *   2. **`Module::getByStatus(1)` AND `Module::find()->isEnabled()` DISAGREE IN THE SAME PROCESS.**
 *      `find()` is `Cache::rememberForever`, so once anything has read a module in this process the
 *      row inserted afterwards changes nothing it reads: measured `getByStatus(1)` = 2 while
 *      `find('ProductPricing')->isEnabled()` = **false**, in one test body, immediately after
 *      inserting both rows. `Cache::flush()` reconciles them. A premise keyed on the row COUNT or on
 *      `getByStatus` therefore reads *active* while the gate the product consults reads *inactive*.
 *
 *   3. **ON A STOREFRONT `{slug}` ROUTE THE GATE NEVER CALLS `ActivatedModule()` AT ALL.**
 *      `module_is_active()` has two resolution paths and takes the first when the route has a
 *      `storeSlug` or `slug` parameter — which every storefront cart route does. That path resolves
 *      the STORE's owner and asks whether the owner's **`plans.modules`** list contains the module;
 *      the activation table and `ActivatedModule()` are not consulted. `plans.modules` is **null**
 *      in this project's standard fixture, so the gate is shut no matter how many rows a test
 *      inserts. This leg is not in `CLAUDE.md`'s account of the trap, which describes the *no-slug*
 *      branch.
 *
 *   4. **THE ROW OPENS THE GATE WITHOUT LOADING THE CODE, AND THAT IS AN INVARIANCE RATHER THAN A
 *      CRASH.** Driven for real in a clean process: with all three legs satisfied the reader
 *      answers **HTTP 500**, `Error: Class "Workdo\WholesaleProduct\app\Models\WholesaleProduct"
 *      not found` out of `WholesaleLinePrice.php`. That is `CLAUDE.md`'s *"a module is LOADED and
 *      REACHABLE by two different mechanisms"* arriving as a crash, and **a status assertion here
 *      reads 500 and invites the conclusion that the product is broken, when what is incomplete is
 *      the test's premise.** What `test_premise_4` asserts is the order-independent half: the rows,
 *      the plan column and a flushed cache change **nothing** about whether the class resolves.
 *
 *   5. **BUT THE CLASS DOES LOAD, BY A DIFFERENT MECHANISM, AND SO `P4-F069` IS WRITABLE TODAY.**
 *      `PackageServiceProvider::loadAddons()` resolves the provider and the class;
 *      `tests/Feature/Commerce/Price002WholesaleTierLayerMeasurementTest` already drives the loaded
 *      module end to end, its own migration included. **This file's first version claimed the
 *      opposite — that the class is simply not autoloadable in a test run — and that claim was
 *      false.** So the remaining obstacle on `P4-F069` is not loading: it is that somebody must
 *      write the arithmetic, and the recipe exists next door.
 *
 * SO THE INSTRUCTION TO WHOEVER WRITES THE PRICING TEST: satisfy legs 1-3, load the module the way
 * leg 5 does, and assert the LANDED PRICE rather than a status.
 *
 * -------------------------------------------------------------------------------------------------
 * HOW LEG 4 WAS GOT WRONG FIRST, BECAUSE IT IS THE MORE USEFUL LESSON
 * -------------------------------------------------------------------------------------------------
 *
 * `test_premise_4` originally asserted `class_exists(...) === false`. **It passed alone and FAILED in
 * a run of the whole `tests/Feature/Commerce` directory** (1 failed, 3,888 passed), because the
 * sibling test above loads the module by reflection and a Composer `ClassLoader` registered that way
 * is **process-global**. The assertion was a claim about test ORDER wearing the costume of a claim
 * about the product — the pollution `CLAUDE.md` names, measured here. A premise harness that is
 * itself order-dependent is worse than none, so both cases below are written to assert the same
 * thing whichever state the process starts in.
 */
final class PricingModulePremiseTest extends SecurityTestCase
{
    use RefreshDatabase, SeedsTaxedCheckoutFixture;

    /** Both modules named by `P4-F069`, in the order the readers consult them. */
    private const PRICING_MODULES = ['WholesaleProduct', 'ProductPricing'];

    /** The vendored model the storefront reader dereferences once the gate opens. */
    private const WHOLESALE_MODEL = 'Workdo\\WholesaleProduct\\app\\Models\\WholesaleProduct';

    private function seedBasket(): void
    {
        $this->seedTaxedCheckout(100.0, 1, 10.0, 25.00, [
            'price_type' => 'exclusive', 'shop_price' => 'exclusive',
        ]);
    }

    private function cartList()
    {
        return $this->withHeaders([
            'Authorization' => 'Bearer ' . $this->ssShopper->createToken('premise')->plainTextToken,
        ])->postJson('/api/' . $this->ssStore->slug . '/cart-list', [
            'customer_id' => $this->ssShopper->id,
        ]);
    }

    private function enableRows(): void
    {
        foreach (self::PRICING_MODULES as $name) {
            DB::table('add_on_managers')->insert([
                'module' => $name, 'name' => $name, 'is_enable' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function test_premise_1_module_has_is_true_with_no_activation_rows_at_all(): void
    {
        $this->assertSame(0, DB::table('add_on_managers')->count(),
            'premise of the premise: the activation table starts empty in a test run');

        foreach (self::PRICING_MODULES as $name) {
            $this->assertTrue(Module::has($name),
                "`Module::has('{$name}')` is TRUE with zero activation rows, because it reads the "
                . 'filesystem. A premise keyed on this checks that the repository contains a '
                . 'directory, not that any of its code can run.');
        }
    }

    public function test_premise_2_the_row_count_and_the_gates_own_lookup_disagree_in_one_process(): void
    {
        // Warm whatever the boot has not: this is the ordinary state of a test body.
        Module::has('ProductPricing');

        $this->enableRows();

        $this->assertCount(2, Module::getByStatus(1),
            '`getByStatus(1)` reads the table fresh, so it sees both rows at once');

        $this->assertFalse(Module::find('ProductPricing')->isEnabled(),
            'AND `find()->isEnabled()` STILL READS FALSE, in the same test body, because '
            . '`Module::find()` is `Cache::rememberForever`. This is the disagreement: a premise '
            . 'that counts rows or calls `getByStatus` reports the module active while the helper '
            . 'the product actually consults reports it inactive.');

        Cache::flush();

        $this->assertTrue(Module::find('ProductPricing')->isEnabled(),
            'and a cache flush reconciles them, which is the only reason the rest of this file '
            . 'can open the gate at all');
    }

    public function test_premise_3_a_storefront_slug_route_asks_the_owners_plan_and_not_the_activation_table(): void
    {
        $this->seedBasket();

        $owner = User::find($this->ssStore->created_by);
        $this->assertNotNull($owner, 'premise: the fixture store has an owner row');

        $plan = Plan::find($owner->plan_id);
        $this->assertNotNull($plan, 'premise: and the owner holds a plan');

        $this->assertNull($plan->modules,
            'THE LEG NOBODY EXPECTS: `plans.modules` is NULL in the standard fixture. On a '
            . '`{slug}` route `module_is_active()` resolves the store owner and asks whether THIS '
            . 'column lists the module — `ActivatedModule()` and the activation table are not '
            . 'consulted on that path — so the gate is shut however many rows a test inserts. If '
            . 'this is ever seeded non-null by default, a pricing test\'s premise changes meaning.');

        $this->enableRows();
        Cache::flush();

        $response = $this->cartList();

        $this->assertSame(200, $response->status(),
            'and with the rows in but the plan column empty the cart still prices normally: the '
            . 'module arm is not entered, so this 200 is the module-ABSENT arm wearing a success '
            . 'code. A pricing test that stopped here would assert the product\'s own arithmetic '
            . 'and report it as the module\'s.');

        $this->assertSame(110.0, round((float) $response->json('data.final_price'), 2),
            'proved by the figure: one 100.00 line with the 10% band on top, i.e. the product\'s '
            . 'own arithmetic with no module rewrite in it. This file seeds ONE line, unlike the '
            . 'two-line sweep fixture next door — the 220.00 I first wrote here was that other '
            . 'basket, and the test said so rather than agreeing.');
    }

    /**
     * THE ROW IS REACHABILITY AND `loadAddons()` IS LOADING — ASSERTED AS AN INVARIANCE, BECAUSE
     * THE FIRST VERSION OF THIS CASE WAS ORDER-DEPENDENT AND THAT IS HOW IT WAS CAUGHT.
     *
     * **It asserted `class_exists(...) === false` and passed alone, then FAILED in a run of the
     * whole `tests/Feature/Commerce` directory** — because `Price002WholesaleTierLayerMeasurementTest`
     * loads the module for real (`PackageServiceProvider::loadAddons()` by reflection), and a
     * Composer `ClassLoader` registered that way is **process-global**: every later test in the
     * same process sees the class. So the original assertion was a claim about test ORDER wearing
     * the costume of a claim about the product. `CLAUDE.md` names that pollution by name and this
     * is it, measured.
     *
     * What is asserted here instead is order-independent and is the real claim: inserting the
     * activation rows, populating the plan column and flushing the cache change **nothing** about
     * whether the class resolves. Whichever state the process starts in, the answer before equals
     * the answer after.
     *
     * **MEASURED, AND RECORDED HERE RATHER THAN ASSERTED:** in a process where nothing has loaded
     * the addons, satisfying every leg and driving the reader answers HTTP 500 with
     * `Class "Workdo\WholesaleProduct\app\Models\WholesaleProduct" not found`. That is the proof
     * that the gate opens on the row while the class is still missing. It is not asserted because
     * it is only reachable in a process no earlier test has polluted, which is exactly the
     * property this case exists to stop anyone relying on.
     */
    public function test_premise_4_the_activation_row_changes_nothing_about_loading(): void
    {
        $this->seedBasket();

        $before = class_exists(self::WHOLESALE_MODEL);

        $owner = User::find($this->ssStore->created_by);
        Plan::where('id', $owner->plan_id)->update([
            'modules' => implode(',', self::PRICING_MODULES),
        ]);
        $this->enableRows();
        Cache::flush();

        $this->assertSame($before, class_exists(self::WHOLESALE_MODEL),
            'THE ROW IS REACHABILITY, NOT LOADING. Two rows, the plan column listing both modules '
            . 'and a flushed cache move the gate and move nothing about the autoloader. This is '
            . 'asserted as an invariance rather than as `false` because the first version asserted '
            . '`false`, passed alone and failed in a directory run: a sibling test loads the '
            . 'addons and the ClassLoader it registers is process-global.');
    }

    /**
     * THE CASE THE INSTRUCTION ASKED FOR: THE MODULE REALLY LOADS, AND SO `P4-F069` IS WRITABLE.
     *
     * This is the half the first version of this file lacked, and its absence is what let the
     * register claim *"the module cannot be driven here"* — which is **false**. `loadAddons()`
     * resolves the provider and the class, and `Price002WholesaleTierLayerMeasurementTest` already
     * drives the loaded module end to end, migration included. So `P4-F069`'s remaining obstacle
     * is not loading at all: it is that somebody must write the arithmetic, and the recipe already
     * exists next door. That citation is the useful output of this file.
     *
     * Idempotent, so it is order-independent in the other direction too: in a process where the
     * class is already loaded it asserts the same thing.
     */
    public function test_premise_5_the_module_really_loads_and_that_is_the_recipe(): void
    {
        $this->enableRows();
        Cache::flush();

        $provider = new \App\Providers\PackageServiceProvider($this->app);
        $loadAddons = new \ReflectionMethod($provider, 'loadAddons');
        $loadAddons->invoke($provider, ['WholesaleProduct']);

        $this->assertTrue(class_exists(self::WHOLESALE_MODEL),
            'THE MODULE REALLY LOADS. `loadAddons()` is the mechanism, separate from the row, and '
            . 'with it the vendored model resolves — so a real `P4-F069` pricing test is writable '
            . 'today. `tests/Feature/Commerce/Price002WholesaleTierLayerMeasurementTest` already '
            . 'does it, migration and plan column included; that is the recipe to copy rather '
            . 'than re-derive.');

        $this->assertTrue(Module::has('WholesaleProduct'),
            'and the filesystem answer is unchanged by loading, which is premise 1 from the other '
            . 'side: `has()` was already true before any of this.');
    }
}
