<?php

namespace Tests\Feature\Saas;

use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `SAAS-001` — THE TRIALS LIMB, AT ITS ONE DOOR.
 * =================================================================================================
 *
 * «الباقات والتجارب والفواتير وحدود الاستخدام.» — *Plans, trials, invoices and usage limits*. Three
 * of the four limbs carry test files of their own; **the trials limb carried none**, measured by
 * searching the whole suite for `plan.trial`, `planTrial` and `trial_plan`. The row's `Gap (c)`
 * credits `PlanOrderRailTest` with driving this door, and it does drive `GET /plan-trial/{id}` — but
 * from the PAYMENT rail's side, over the once-only rule and the trials-disabled refusal. What was
 * never asserted is this door's own contract: that each of its three eligibility rules refuses for
 * ITS OWN reason, and that an eligible merchant is actually granted the three things a trial is.
 *
 * -------------------------------------------------------------------------------------------------
 * KEYED ON THE REASON, NEVER ON THE STATUS
 * -------------------------------------------------------------------------------------------------
 *
 * Every refusal here is a 302, and so is the success — `planTrial()` redirects on all five paths.
 * CLAUDE.md: *"a 302 from a missing row and a 302 from a gate are the same status and opposite
 * facts."* So each case asserts the flash, and where state is at stake the RAW row through
 * `DB::table()` rather than through Eloquent, because `User` is `Cachable` and a read warmed earlier
 * in the request would answer the pre-write row.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS FILE DELIBERATELY DOES NOT ASSERT, AND WHY IT IS RECORDED RATHER THAN FIXED
 * -------------------------------------------------------------------------------------------------
 *
 * `PlanController::planTrial()` opens with `Crypt::decrypt($plan)` over a **path segment**, outside
 * any `try`. `DecryptException` is thrown for anything that is not a valid payload — a truncated,
 * pasted or half-copied link, or a typed one — so the door answers **HTTP 500** before the plan is
 * looked up and before any of the three rules below can refuse anything. **Measured on three inputs
 * 2026-12-13: a bare integer, a truncated payload and a half-copied link all gave 500.**
 *
 * `PlanRequestController::userRequest()` had exactly this shape and it was closed on 2026-12-01,
 * with the refusal deliberately identical to the one a missing row gets. **This door is NOT fixed
 * here, and that is an owner reservation and not an oversight:** `OWNER-DECISION-PACKAGE.md` §`J60`
 * reserves the whole 53-file `Crypt::decrypt` set as one escalation, names this method in its text,
 * and says in terms that *"no lane may narrow your reservation on its own"*. A fix was written,
 * measured and REVERTED on reading it. No assertion here pins the 500 either — pinning it would
 * fight the owner's eventual fix as surely as fixing it would pre-empt their decision.
 *
 * So what every case below does is reach the handler through a segment that DOES decrypt, which is
 * what the product's own link produces.
 *
 * -------------------------------------------------------------------------------------------------
 * AND THE SUITE'S OWN CACHE STORE CHANGES WHAT THIS DOOR DOES
 * -------------------------------------------------------------------------------------------------
 *
 * Measured here and recorded in full at the last case: under `phpunit.xml`'s `CACHE_STORE=array` the
 * handler NULLS the trial end date it has just written, and under production's `database` store it
 * does not. Every case in this file therefore names its store, and the default is production's.
 */
final class PlanTrialDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
        Cache::forget('super_admin_details');
        Cache::forget('admin_details');
    }

    private function plan(array $overrides = []): Plan
    {
        return Plan::create(array_merge([
            'name' => 'Trialable ' . $this->uniqueFixtureRef(),
            'price' => 20,
            'duration' => 'Month',
            'max_stores' => 1,
            'max_products' => 10,
            'max_users' => 0,
            'storage_limit' => 10,
            'themes' => 'stylique',
            'trial' => 1,
            'trial_days' => 14,
        ], $overrides));
    }

    private function merchant(): User
    {
        [$merchant] = $this->makeTenant();

        return $merchant->fresh();
    }

    /**
     * The door, driven the way the product's own link drives it.
     *
     * THE CACHE STORE IS A PARAMETER AND ITS DEFAULT IS PRODUCTION'S, which is not a detail: see
     * `test_the_suites_own_cache_store_makes_this_door_behave_differently_from_production`. Under
     * `phpunit.xml`'s `CACHE_STORE=array` this handler nulls the trial end date it has just
     * written, and under production's `database` store it does not.
     */
    private function takeTrial(User $actor, int $planId, string $store = 'database'): string
    {
        config(['cache.default' => $store]);
        Cache::clearResolvedInstances();

        $this->actingAs(User::find($actor->id))
            ->get('/plan-trial/' . urlencode(Crypt::encrypt($planId)));

        return (string) (session('error') ?? session('success') ?? '');
    }

    /** The raw row, never the model: `User` is `Cachable`. */
    private function rawTrialMarker(int $userId): int
    {
        return (int) DB::table('users')->where('id', $userId)->value('trial_plan');
    }

    #[Test]
    public function test_premise_the_trial_is_offered_on_the_merchants_plan_screen(): void
    {
        /*
         * A server-side rule on a door nobody can reach is not the trials limb. The link is the
         * only entry point in the application -- measured by searching every view and listener for
         * the route name -- so this premise is what makes the rest of the file about a product.
         */
        $markup = (string) file_get_contents(resource_path('views/plans/index.blade.php'));

        $this->assertStringContainsString("route('plan.trial'", $markup,
            "the merchant's plan screen no longer offers the free trial, so SAAS-001's trials limb "
            . 'has no entry point in the product. A server-side eligibility rule on a door nobody '
            . 'can reach is not the limb.');
    }

    #[Test]
    public function test_a_plan_id_naming_no_row_is_refused_and_stamps_nothing(): void
    {
        /*
         * `plan_id` IS NULLABLE AND A PLAN CAN BE DELETED, so this arm is reachable from the
         * product and not only from a guess. What makes it worth an assertion is the WRITE: the
         * one-trial marker `trial_plan` is stamped by this handler and reset by nothing anywhere in
         * the codebase, so a refusal that stamps it on the way out costs the merchant their only
         * free trial for good.
         */
        $merchant = $this->merchant();

        /*
         * A PLAN MUST EXIST FOR "NOT FOUND" TO MEAN "NOT THIS ID". Without this row the table is
         * empty, and a handler that resolved an unknown id to `Plan::first()` would ALSO answer
         * "not found" -- measured: that mutation survived this case until the row was added, an
         * equivalent mutant manufactured by the fixture rather than by the assertion.
         */
        $this->plan();

        $flash = $this->takeTrial($merchant, 987654321);

        $this->assertStringContainsString('not found', $flash,
            'a plan id naming no row is refused for some other reason than that, so this case is '
            . 'measuring a different arm of the handler than it names.');

        $this->assertSame(0, $this->rawTrialMarker((int) $merchant->id),
            'the one-trial marker was stamped by a request that never found a plan.');
    }

    #[Test]
    public function test_a_merchant_who_has_already_trialled_is_refused_for_that_reason(): void
    {
        $merchant = $this->merchant();
        DB::table('users')->where('id', $merchant->id)->update(['trial_plan' => 4242]);
        (new User)->flushCache();

        $flash = $this->takeTrial($merchant, $this->plan()->id);

        $this->assertStringContainsString('already used', $flash,
            'a merchant who has already trialled is refused for some other reason than that, so '
            . 'the permanent one-trial rule is not what answered. `trial_plan` is never reset '
            . 'anywhere in the codebase, which is what makes it the once-only marker.');
    }

    #[Test]
    public function test_a_plan_that_offers_no_trial_is_refused_for_that_reason(): void
    {
        $merchant = $this->merchant();

        $flash = $this->takeTrial($merchant, $this->plan(['trial' => 0])->id);

        $this->assertStringContainsString('does not offer', $flash,
            'a plan whose `trial` flag is off is refused for some other reason than that, so the '
            . "operator's own choice not to offer a trial is not what answered.");

        $this->assertSame(0, $this->rawTrialMarker((int) $merchant->id),
            'the one-trial marker was stamped for a plan that offers no trial.');
    }

    #[Test]
    public function test_a_plan_with_no_trial_days_is_refused_even_with_the_flag_on(): void
    {
        /*
         * THE TWO HALVES OF "OFFERS A TRIAL" ARE SEPARATE COLUMNS, and an operator can set the flag
         * and leave the length empty. Without this case the rule reads as one condition; with it,
         * a plan that says "trial: yes, for zero days" is refused rather than granting a trial that
         * has already ended.
         */
        $merchant = $this->merchant();

        $flash = $this->takeTrial($merchant, $this->plan(['trial_days' => 0])->id);

        $this->assertStringContainsString('does not offer', $flash,
            'a plan with the trial flag on and no trial length granted a trial, which writes an '
            . 'expiry of today and burns the merchant\'s only trial on nothing.');

        $this->assertSame(0, $this->rawTrialMarker((int) $merchant->id),
            'the one-trial marker was stamped for a plan with no trial length.');
    }

    #[Test]
    public function test_a_free_plan_does_not_consume_the_one_trial(): void
    {
        $merchant = $this->merchant();

        $this->takeTrial($merchant, $this->plan(['price' => 0])->id);

        $this->assertSame(0, $this->rawTrialMarker((int) $merchant->id),
            'a free plan granted a trial, which burns the permanent one-trial marker on a plan that '
            . 'costs nothing to hold anyway.');
    }

    #[Test]
    public function test_an_eligible_merchant_really_gets_the_trial(): void
    {
        /*
         * THE HAPPY PATH IS WHAT STOPS EVERY REFUSAL ABOVE PASSING BECAUSE THE DOOR REFUSES
         * EVERYBODY -- and it asserts all three writes, because a trial is three facts and not one:
         * the once-only marker, the entitlement, and the date it ends.
         */
        $merchant = $this->merchant();
        $plan = $this->plan();

        $flash = $this->takeTrial($merchant, (int) $plan->id);

        $this->assertStringContainsString('successfully activated', $flash,
            'the happy path no longer grants a trial, so every refusal in this file passes because '
            . 'the door refuses everybody.');

        $row = DB::table('users')->where('id', $merchant->id)->first();

        $this->assertSame((int) $plan->id, (int) $row->trial_plan,
            'the permanent one-trial marker was not written, so the trial can be taken again.');
        $this->assertSame((int) $plan->id, (int) $row->plan_id,
            'the trial did not actually assign the plan, so the merchant holds no entitlement.');
        $this->assertNotNull($row->trial_expire_date,
            'the trial has no expiry, so it never ends. `SetLocate::handle()` is what enforces that '
            . 'date, and it cannot enforce a null, so a trial with no end date is a paid plan held '
            . 'free for its whole period.');
    }

    #[Test]
    public function test_the_suites_own_cache_store_makes_this_door_behave_differently_from_production(): void
    {
        /*
         * MEASURED 2026-12-13, AFTER THE CASE ABOVE FAILED FOR A REASON THAT WAS NOT A REGRESSION.
         *
         *      store      trial_plan  plan_id  trial_expire_date  plan_expire_date
         *      array      set         set      NULL               +1 month
         *      database   set         set      +14 days           +1 month
         *
         * WHY. `planTrial()` loads a SECOND instance of the acting user -- `$user =
         * User::find($objUser->id)` -- writes the trial date on it, saves, and then calls
         * `assignPlan()` on the FIRST (`\Auth::user()`). `assignPlan()` nulls `trial_expire_date`
         * when its own instance holds one. Under the array store the model cache hands back the
         * very same PHP object, so the two instances ARE one: the date written a line earlier is
         * visible to `assignPlan()`, which nulls it and saves. Under a serializing store they are
         * two objects, the first never saw the write, and the date stands.
         *
         * WHAT THIS MEANS, AND WHY NOTHING IS CHANGED HERE. Production is `CACHE_STORE=database`
         * (CLAUDE.md section 3), so the trial really does get an end date and `SetLocate::handle()`
         * really does downgrade on it -- the money reading is REFUTED for the shipped
         * configuration. What is real is the FRAGILITY: the handler's write order is only safe
         * because two reads of one row happen to be two objects, and in the aliased case the
         * merchant holds a PAID plan for its full period free with the once-only marker spent.
         * Re-ordering those writes is a change to what a trial grants on a money path, which is an
         * escalation and not this lane's to take, so it is recorded and left.
         *
         * THIS CASE ASSERTS THE DISAGREEMENT RATHER THAN EITHER VALUE, so it cannot rot in the
         * direction that matters: if somebody fixes the aliasing the two stores agree, this case
         * goes red, and its message says that is the good outcome and the case should be retired.
         */
        $underArray = $this->merchant();
        $this->takeTrial($underArray, (int) $this->plan()->id, 'array');
        $arrayDate = DB::table('users')->where('id', $underArray->id)->value('trial_expire_date');

        $underDatabase = $this->merchant();
        $this->takeTrial($underDatabase, (int) $this->plan()->id, 'database');
        $databaseDate = DB::table('users')->where('id', $underDatabase->id)
            ->value('trial_expire_date');

        $this->assertNotNull($databaseDate,
            "production's cache store no longer yields a trial end date either, which makes this a "
            . 'live defect rather than an environment difference: a trial with no end date is '
            . 'never enforced and the merchant holds the paid plan for its whole period free.');

        $this->assertNull($arrayDate,
            'the two cache stores now AGREE, which is the good outcome: the second instance of the '
            . "acting user in `PlanController::planTrial()` no longer aliases `\Auth::user()`, or "
            . "`assignPlan()` no longer nulls a date it did not write. Retire this case and fold "
            . 'its assertion into the happy path above.');
    }
}
