<?php

namespace Tests\Feature\Saas;

use App\Models\Plan;
use App\Models\Product;
use App\Models\User;
use App\Support\Saas\PlanEntitlements;
use App\Support\Saas\SubscriptionLifecycle;
use App\Support\Saas\SubscriptionStateText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\ScansPhpMethods;
use Tests\Support\StripsSourceComments;

/**
 * `GAP-353`'s SEVENTH SPELLING, AND IT IS THE ONE IN FRONT OF REAL MERCHANTS TODAY.
 * =================================================================================================
 *
 * `Api\DashboardController::indexAllPlan()` is what the shipped admin app calls for its My Plan
 * screen. It computed the subscription state, the days remaining and three usage figures with its
 * own arithmetic, and it disagreed with this platform's own authorities in three measured places.
 * Found by the Flutter lane reading `lib/core/model/my_plan_model.dart` against this handler.
 *
 * **(1) A MERCHANT INSIDE THE GRACE PERIOD WAS TOLD THEIR SUBSCRIPTION HAD EXPIRED while their
 * store was still selling.** `$today->greaterThan($expireDate)` answered `status: 'expired'`, the
 * app painted a red `expired` badge and printed *"Your plan has expired on …"*, and
 * `SubscriptionLifecycle::stateFor()` answered `in_grace` with `restrictsNewSelling()` still false.
 * The product was telling a paying merchant they had lost a service they still had, and the obvious
 * merchant response is to pay again or to stop trusting the screen. **The payload had no way to say
 * "ended, still selling" at all** — the vocabulary was `active|expiring_soon|expired|unlimited`,
 * which has no word for the grace period.
 *
 * **(2) `days_remaining` was 0 on the expiry date where the web screen says 1.** The expiry date is
 * the LAST DAY of the subscription — `SaasRevenueFigures` states it, `SubscriptionController` counts
 * it inclusively, and `GAP-353` records three auth sites cutting merchants off on a day they had
 * paid for. The app was counting exclusively.
 *
 * **(3) THE USAGE FIGURES WERE NOT THE FIGURES ANY DOOR ENFORCES.** Products counted the whole
 * tenant's catalogue (`created_by = owner`), while every one of the SIX product-creation doors
 * counts `created_by` AND `store_id` (`User::countProducts()`). Staff counted everything except
 * `super admin`, including the merchant's own `admin` rows, where the seat door excludes both. And
 * `storage` was printed only as a feature string — *"100 MB"* — beside three quota rows, so the one
 * quota that is enforced on every upload looked like a brochure line.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT CHANGES FOR THE SHIPPED CLIENT, STATED HERE BECAUSE A CONTRACT CHANGE MUST NOT BE SILENT.
 * -------------------------------------------------------------------------------------------------
 *
 * `is_expired` KEEPS ITS MEANING AND ITS VALUE: it is *the paid period has ended*, which is
 * `SubscriptionLifecycle::hasLapsed()` — and the old expression `$today->greaterThan($expireDate)`
 * is that same boundary, so no merchant sees this key flip. `LoginExpiryBoundaryTest` pins it false
 * on the expiry day and stays green.
 *
 * `status` NOW CARRIES THE LIFECYCLE STATE (`in_grace`, `past_grace`, `trialling`, …) instead of a
 * four-word vocabulary of its own. That is the point of the fix — a seventh spelling cannot drift if
 * there is no seventh vocabulary — and `lib/view/screen/plans/my_plan_screen.dart` prints this value
 * RAW in its status row, so the Flutter lane must move that row to the new `state_label`, which is
 * the same state in the merchant's own language. Three keys are added for them: `state_label`,
 * `restricts_new_selling` and `selling_message`.
 *
 * NO KEY IS REMOVED and nothing answers 401 that did not before.
 */
final class AdminAppPlanScreenAgreesWithTheAuthoritiesTest extends SecurityTestCase
{
    use RefreshDatabase;
    use ScansPhpMethods;
    use StripsSourceComments;

    /** @return array{0: User, 1: \App\Models\Store, 2: Plan} */
    private function merchantOnPlan(array $planAttributes = [], array $userAttributes = []): array
    {
        $plan = Plan::create(array_merge([
            'name' => 'Plan ' . $this->uniqueFixtureRef(),
            'price' => 25,
            'duration' => 'Month',
            'max_users' => '3',
            'max_stores' => 2,
            'max_products' => 10,
            'storage_limit' => 100,
            'themes' => 'stylique',
            'trial' => 0,
            'trial_days' => 0,
        ], $planAttributes));

        $merchant = $this->makeMerchant(array_merge([
            'plan_id' => $plan->id,
            'plan_is_active' => 1,
        ], $userAttributes));

        $store = $this->makeStore($merchant);

        (new User)->flushCache();

        return [$merchant, $store, $plan];
    }

    private function planScreen(User $merchant, int $storeId): array
    {
        $token = $merchant->createToken('auth_token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/admin/indexAllPlan?store_id=' . $storeId);

        $this->assertSame(200, $response->getStatusCode(),
            'premise: the endpoint did not answer 200. Body: '
            . substr((string) $response->getContent(), 0, 400));

        $plan = $response->json('data.current_plan');

        $this->assertIsArray($plan, 'premise: the response carries no current_plan block. Body: '
            . substr((string) $response->getContent(), 0, 400));

        return $plan;
    }

    // ------------------------------------------------------------------------------- the premises

    #[Test]
    public function test_premise_the_endpoint_answers_a_merchant_and_still_refuses_a_missing_token(): void
    {
        [$merchant, $store] = $this->merchantOnPlan();

        /* THE TOKENLESS CALL COMES FIRST, and the order is the control: `withHeader()` sets a
           DEFAULT header for every later request in the same test, so asking this after the
           authenticated call measures the authenticated call again -- it answered 200 and read as
           a missing refusal. */
        $this->assertSame(401, $this->getJson('/api/admin/indexAllPlan?store_id=' . $store->id)->getStatusCode(),
            'premise: a request with no token is no longer refused with 401. CLAUDE.md records '
            . 'that the shipped app FORCES A LOGOUT on any 401, so this status is contract.');

        $plan = $this->planScreen($merchant, (int) $store->id);

        foreach (['plan_status', 'limits', 'features'] as $block) {
            $this->assertIsArray($plan[$block] ?? null, "the {$block} block is gone from the payload");
        }
    }

    // ------------------------------------------------------- (1) the grace period, the worst of the three

    #[Test]
    public function test_a_merchant_in_the_grace_period_is_not_told_their_store_has_stopped(): void
    {
        config(['saas.grace_period_days' => 14]);

        [$merchant, $store] = $this->merchantOnPlan([], [
            'plan_expire_date' => now()->subDays(3)->toDateString(),
        ]);

        $fresh = User::find($merchant->id);
        $plan = Plan::find($fresh->plan_id);

        $this->assertSame(SubscriptionLifecycle::IN_GRACE,
            SubscriptionLifecycle::stateFor($fresh, $plan),
            'premise: this fixture is not in the grace period, so the case under test is not set up');
        $this->assertFalse(SubscriptionLifecycle::restrictsNewSelling($fresh, $plan),
            'premise: selling is already restricted here, so the disagreement cannot be measured');

        $status = $this->planScreen($merchant, (int) $store->id)['plan_status'];

        $this->assertSame(SubscriptionLifecycle::IN_GRACE, $status['status'],
            'the app still has no word for "ended, still selling": it reads the handler\'s own '
            . 'vocabulary rather than the lifecycle authority');

        $this->assertSame(SubscriptionStateText::label(SubscriptionLifecycle::IN_GRACE),
            $status['state_label'] ?? null,
            'the payload carries no translated state, so a client that prints the machine word '
            . 'shows a merchant `in_grace`');

        $this->assertFalse($status['restricts_new_selling'] ?? true,
            'the app is told new selling is stopped while the grace period is still running');

        $this->assertSame(
            SubscriptionStateText::sellingSentence(false, SubscriptionLifecycle::REASON_IN_GRACE),
            $status['selling_message'] ?? null,
            'the selling consequence is not the one the operator and the web screen read'
        );

        /* AND THE SENTENCE THE APP ACTUALLY PRINTS. The shipped widget shows `expire_message` only
           when `is_expired` is true -- which is exactly the grace case -- and it used to read
           "Your plan has expired on X" with nothing about the store still selling. */
        $this->assertSame(
            SubscriptionStateText::sellingSentence(false, SubscriptionLifecycle::REASON_IN_GRACE),
            $status['expire_message'] ?? null,
            'the one sentence this client prints for a lapsed merchant still omits whether the '
            . 'store is selling, which is the half the merchant needs'
        );

        /* THE KEY THAT MUST NOT MOVE. `is_expired` says the PAID PERIOD has ended, which is true in
           the grace period and is exactly what the old expression answered. */
        $this->assertTrue((bool) $status['is_expired'],
            'is_expired changed meaning: it is `hasLapsed()`, and a merchant in the grace period '
            . 'HAS reached the end of what they paid for');
        $this->assertSame(SubscriptionLifecycle::hasLapsed($fresh), (bool) $status['is_expired']);
    }

    #[Test]
    public function test_past_the_grace_period_the_app_says_new_selling_is_stopped(): void
    {
        config(['saas.grace_period_days' => 14]);

        [$merchant, $store] = $this->merchantOnPlan([], [
            'plan_expire_date' => now()->subDays(40)->toDateString(),
        ]);

        $fresh = User::find($merchant->id);

        $this->assertSame(SubscriptionLifecycle::PAST_GRACE,
            SubscriptionLifecycle::stateFor($fresh, Plan::find($fresh->plan_id)),
            'premise: the fixture is not past the grace period');

        $status = $this->planScreen($merchant, (int) $store->id)['plan_status'];

        $this->assertSame(SubscriptionLifecycle::PAST_GRACE, $status['status']);
        $this->assertTrue($status['restricts_new_selling'] ?? false);
        $this->assertSame(SubscriptionStateText::sellingSentence(true, null), $status['selling_message'] ?? null);
    }

    // ------------------------------------------------------------- (2) the day the merchant paid for

    #[Test]
    public function test_the_days_remaining_figure_is_the_one_the_web_screen_prints(): void
    {
        [$merchant, $store] = $this->merchantOnPlan([], [
            'plan_expire_date' => now()->toDateString(),
        ]);

        $this->grantPermission($merchant, 'Manage Plan');
        (new User)->flushCache();

        $status = $this->planScreen($merchant, (int) $store->id)['plan_status'];

        $web = $this->actingAs(User::find($merchant->id))->get('subscription');
        $web->assertStatus(200);

        $this->assertSame(1, (int) $web->viewData('daysRemaining'),
            'premise: the web screen no longer counts the expiry date itself, which is the figure '
            . 'this case compares against');

        $this->assertSame((int) $web->viewData('daysRemaining'), (int) $status['days_remaining'],
            'the merchant\'s phone and the merchant\'s browser disagree about how long they have '
            . 'left, on the day the expiry date arrives -- the exact off-by-one GAP-353 records '
            . 'three auth sites getting wrong in the direction that cut merchants off');

        $this->assertFalse((bool) $status['is_expired'],
            'the expiry date is the last day of the subscription, so it is not expired yet');
    }

    // -------------------------------------------------------------------- (3) the figures no door agrees with

    #[Test]
    public function test_the_products_figure_counts_the_store_the_app_asked_about(): void
    {
        [$merchant, $store] = $this->merchantOnPlan();
        $other = $this->makeStore($merchant);

        foreach ([[$store->id, 2], [$other->id, 3]] as [$storeId, $count]) {
            for ($i = 0; $i < $count; $i++) {
                /* ATTRIBUTE BY ATTRIBUTE: `created_by` is not fillable and `track_stock` is NOT
                   NULL with no default, so `Product::create()` throws a constraint violation that
                   reads like a defect in the handler. */
                $product = new Product();
                $product->name = 'P' . $storeId . '-' . $i . '-' . $this->uniqueFixtureRef();
                $product->slug = 'p-' . $storeId . '-' . $i . '-' . $this->uniqueFixtureRef();
                $product->price = 10;
                $product->store_id = $storeId;
                $product->created_by = $merchant->id;
                $product->is_active = 1;
                $product->track_stock = 0;
                $product->save();
            }
        }

        $limits = $this->planScreen($merchant, (int) $store->id)['limits'];

        $this->assertSame(2, (int) $limits['products']['used'],
            'the app reports the whole tenant\'s catalogue (5 here) where every product-creation '
            . 'door counts the store the caller is in. A merchant reading 5 of 10 cannot create a '
            . 'sixth product in a store that holds 2, and no door anywhere agrees with the figure');

        $this->assertSame(8, (int) $limits['products']['remaining']);
    }

    #[Test]
    public function test_the_staff_figure_uses_the_same_exclusions_as_the_seat_door(): void
    {
        [$merchant, $store] = $this->merchantOnPlan();

        $this->makeStaff($merchant);

        /* A SECOND `admin` ROW UNDER THE SAME CREATOR. The seat door excludes `admin` as well as
           `super admin` -- a tenant root is not a seat -- and the app excluded only the operator,
           so this row was counted as staff. */
        $this->makeMerchant(['created_by' => $merchant->id]);
        (new User)->flushCache();

        $limits = $this->planScreen($merchant, (int) $store->id)['limits'];

        $this->assertSame(1, (int) $limits['users']['used'],
            'the app counts an `admin` row as a staff seat, which the door that refuses a seat '
            . 'does not');
    }

    #[Test]
    public function test_storage_is_a_quota_row_and_not_only_a_feature_string(): void
    {
        [$merchant, $store] = $this->merchantOnPlan(['storage_limit' => 100]);

        $merchant->storage_limit = 25;        // CONSUMED mebibytes; see StorageUsage
        $merchant->save();
        (new User)->flushCache();

        $plan = $this->planScreen($merchant, (int) $store->id);

        $this->assertIsArray($plan['limits']['storage'] ?? null,
            'storage is enforced on every upload by Utility::updateStorageLimit(), and the app '
            . 'showed it only as a brochure line beside three real quota rows');

        $this->assertSame(25, (int) $plan['limits']['storage']['used']);
        $this->assertSame(100, (int) $plan['limits']['storage']['max']);
        $this->assertSame(75, (int) $plan['limits']['storage']['remaining']);

        /* THE LEGACY KEY IS STILL THERE. The shipped `PlanFeatures.storageLimit` reads it, so
           removing it would blank a line on a screen a merchant is looking at today. */
        $this->assertSame('100 MB', $plan['features']['storage_limit'] ?? null);
    }

    // ------------------------------------------------------------------ and no seventh spelling left

    #[Test]
    public function test_the_handler_computes_no_subscription_arithmetic_of_its_own(): void
    {
        $methods = $this->methodsIn('app/Http/Controllers/Api/DashboardController.php');
        $body = null;

        foreach ($methods as $method) {
            if ($method['name'] === 'indexAllPlan') {
                $body = $method['body'];
            }
        }

        $this->assertNotNull($body, 'premise: indexAllPlan is not in that file under that name');

        /* THE SAFE SET IS "ASKS AN AUTHORITY"; these are the spellings that ANSWER the question
           locally. `methodsIn()` drops comments by token type, so this file's own prose about the
           arithmetic it removed cannot satisfy or break the census -- CLAUDE.md records that
           happening eight times. */
        $spellings = ['greaterThan', 'diffInDays', 'expiring_soon', "'expired'"];

        /* THE VACUITY GUARD, and it is not ceremony: a census whose list is empty passes over
           nothing and reports success, which is how a local expiry could come back unseen. Measured
           as a mutation on this very file -- emptying the list SURVIVED until this line existed. */
        $this->assertNotSame([], $spellings,
            'premise: this census has nothing to look for, so it cannot refuse anything');

        foreach ($spellings as $spelling) {
            $this->assertStringNotContainsString($spelling, $body,
                'indexAllPlan still computes `' . $spelling . '` itself. GAP-353 exists to stop a '
                . 'seventh spelling of expiry: route the question through SubscriptionLifecycle '
                . 'rather than answering it here.');
        }

        foreach (['SubscriptionLifecycle::stateFor', 'restrictsNewSelling', 'PlanEntitlements'] as $authority) {
            $this->assertStringContainsString($authority, $body,
                'indexAllPlan does not ask ' . $authority . ', so the absence above proves nothing');
        }
    }
}
