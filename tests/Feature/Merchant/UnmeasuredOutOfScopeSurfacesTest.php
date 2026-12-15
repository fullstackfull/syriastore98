<?php

namespace Tests\Feature\Merchant;

use App\Models\PlanOrder;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P2.5-B-03` — THE TWO OUT-OF-SCOPE ROWS THAT CARRIED NO MEASUREMENT, MEASURED.
 * =================================================================================================
 *
 * B-03's gap, in its own words: of the 28 surfaces classified OUT OF SCOPE, "25 are measurements
 * but THREE are phase-scope assignments carrying no measurement of the surface at all", and for two
 * of those three no owner boundary is traceable. The Super Admin dashboard's assignment to Phase 06
 * does follow the approved six-phase plan and is defensible, so it is not re-argued here. The other
 * two are:
 *
 *     row 332   Plan-order bank-transfer review modal   (OUT OF SCOPE — Phase 06)
 *     row 333   Top brand/category chart fragment       (OUT OF SCOPE — Phase 05)
 *
 * Both rows give the SAME reason — "as the inventory row title itself states" — which is the shape
 * B-03 names: the classification was read off the row's own name. This file measures the surfaces.
 *
 * ROW 332 IS NOT AN OPERATOR-ONLY SURFACE, and the measurement is below. `PlanOrderPolicy::view()`
 * returns true for the platform admin AND for the user whose `plan_orders.user_id` it is, and
 * `PlanOrderViewGate` is the only gate on `plan.order.show`. So a merchant opens their own
 * subscription receipt — their plan name, the price they paid, the payment status and a download
 * link to the bank slip THEY uploaded. That is a merchant surface by reachability, whatever the
 * row is called. (It is also no longer unredesigned: `order/show.blade.php` is a `.ss-deflist`
 * today, under `P05-17` / `P2.5-TBL-RESIDUAL`.)
 *
 * AND MEASURING IT FOUND A LIVE MERCHANT-FACING DEFECT, WHICH IS WHY A CLASSIFICATION READ OFF A
 * TITLE COSTS SOMETHING. `routes/web.php`'s own note at `order.approve` says verbatim that "the
 * Approval/Reject buttons rendering for the payer (resources/views/order/show.blade.php) is the
 * defect itself, not a workflow to preserve". The ROUTES were gated — `PlatformOperatorOnly`, so
 * pressing either is refused — and the MARKUP never changed: the payer is still shown an "Approval"
 * and a "Reject" control on their own unpaid receipt, both of which refuse them. The third case
 * below PINS that, as a defect rather than as intended behaviour: when the markup is gated the case
 * fails and says so.
 *
 * AND A SECOND DEFECT, FOUND BY THE FIRST CASE ANSWERING 500 RATHER THAN 200. The view prints
 * `{!! $admin_payment_setting['bank_transfer'] !!}` with no guard, and `getSuperAdminAllSetting()`
 * plucks only the Setting rows the super admin has actually SAVED — so until the operator fills in
 * the bank-transfer instructions, every merchant who paid that way gets *Undefined array key
 * "bank_transfer"*, i.e. a white error page instead of their own receipt. No seeder writes that
 * row: `grep -rn bank_transfer database/seeders/` is empty. Whether the SHIPPED PRODUCTION dump
 * carries one is NOT KNOWN HERE and is not guessed — incident #120 forbids bringing a production
 * copy into this environment — so this is stated as reachable on a migrated-and-seeded install,
 * which is what the suite can see, and no claim is made about the live platform.
 *
 * NEITHER FIX IS TAKEN HERE, and each has a coupling worth naming rather than discovering:
 *
 *   * The approve/reject controls are two controls on a surface that converts money into an
 *     entitlement, and CLAUDE.md §2 reserves material changes on payment surfaces for the owner.
 *   * `?? ''` on the bank-details print would change the EXPRESSION, and that expression is a
 *     KEYED entry of `UnescapedOutputCensusTest::INVENTORY`
 *     (`resources/views/order/show.blade.php :: $admin_payment_setting['bank_transfer']` => 'R').
 *     The view's own docblock says so: "the key is the path plus the expression". So the one-line
 *     guard and the inventory key move together or a required gate goes red.
 *
 * The measurement is the deliverable B-03 asked for; both repairs are decisions.
 *
 * ROW 333 IS A DUPLICATE OF A ROW THE SAME MATRIX ALREADY CARRIES AS DONE — see
 * `UnmeasuredOutOfScopeSurfaceSourceTest` for that half, which is a source measurement rather than
 * a request.
 */
final class UnmeasuredOutOfScopeSurfacesTest extends SecurityTestCase
{
    use RefreshDatabase;

    /**
     * THE OPERATOR'S SAVED BANK INSTRUCTIONS, without which this screen is a 500 (see the docblock
     * and the dedicated case below). Written for the super admin's own `created_by`/`store_id`,
     * because that is the pair `getSuperAdminAllSetting()` plucks on — and the caches it reads
     * through are cleared, or the fixture is invisible to the request.
     */
    private function seedBankInstructions(): void
    {
        /* THE OPERATOR IS BUILT, NOT LOOKED UP. `RefreshDatabase` leaves `users` empty, so a
           first draft of this helper read `User::where('type', 'super admin')->first()` and found
           null — which would have made the seeded row invisible and the case below pass for the
           wrong reason. The premise says so rather than the comment alone. */
        $operator = User::where('type', 'super admin')->first() ?? $this->makePlatformAdmin();

        $this->assertNotNull($operator,
            'premise: no super admin exists, so getSuperAdminAllSetting() returns [] whatever is '
            . 'seeded and the case below would pass for the wrong reason');

        Setting::forceCreate([
            'name' => 'bank_transfer',
            'value' => '<p>IBAN SY00 0000</p>',
            'created_by' => $operator->id,
            'store_id' => $operator->current_store,
        ]);

        Cache::forget('super_admin_details');
        Cache::forget('admin_details');
        (new Setting)->flushCache();
    }

    private function planOrderFor(User $payer): PlanOrder
    {
        return PlanOrder::forceCreate([
            'order_id' => 'PO-' . bin2hex(random_bytes(4)),
            'plan_name' => 'Growth',
            'plan_id' => 1,
            'price' => 49.0,
            'price_currency' => 'USD',
            'txn_id' => 'bank-transfer',
            'payment_status' => 'Pending',
            'payment_type' => 'Bank Transfer',
            'receipt' => 'uploads/plan/slip.pdf',
            'user_id' => (int) $payer->id,
        ]);
    }

    #[Test]
    public function test_the_plan_order_receipt_opens_for_the_merchant_who_paid_for_it(): void
    {
        $payer = $this->makeMerchant();
        $store = $this->makeStore($payer);
        $payer->current_store = $store->id;
        $payer->save();
        (new User)->flushCache();

        $order = $this->planOrderFor($payer);
        $this->seedBankInstructions();

        $response = $this->actingAs(User::find($payer->id), 'web')
            ->get(route('plan.order.show', $order->id));

        $this->assertSame(200, $response->getStatusCode(), sprintf(
            'The plan-order receipt answered %d for the merchant who PAID for it. If this is 403 '
            . 'the surface really is operator-only and row 332 of the coverage matrix is right '
            . 'after all; read PlanOrderPolicy::view() before changing this case.',
            $response->getStatusCode()));

        $html = (string) $response->getContent();

        /* The merchant's OWN money and the merchant's OWN upload, which is what makes this a
           merchant surface by reachability rather than by its row title. */
        $this->assertStringContainsString('Growth', $html,
            'the receipt does not name the plan, so the premise above is not established');
        $this->assertStringContainsString('uploads/plan/slip.pdf', $html,
            'the receipt does not offer the bank slip the merchant uploaded');
    }

    #[Test]
    public function test_the_same_receipt_is_refused_to_a_different_merchant(): void
    {
        $payer = $this->makeMerchant();
        $this->makeStore($payer);

        $stranger = $this->makeMerchant();
        $this->makeStore($stranger);
        (new User)->flushCache();

        $order = $this->planOrderFor($payer);

        $response = $this->actingAs(User::find($stranger->id), 'web')
            ->get(route('plan.order.show', $order->id));

        /* THE OTHER HALF OF "IT IS A MERCHANT SURFACE": reachable by its owner is only half a
           measurement, and without this case the first one is satisfied by a route with no gate
           at all — which is what `NEW-PLAN-ORDER-SHOW-IDOR-01` fixed. */
        $this->assertSame(403, $response->getStatusCode(),
            'another merchant can read this merchant\'s subscription receipt and bank slip');
    }

    /**
     * PINNING A DEFECT, NOT BLESSING ONE. When the markup is gated this case FAILS, and its message
     * says that is the repair rather than a regression.
     */
    #[Test]
    public function test_the_payer_is_still_shown_approve_and_reject_controls_that_refuse_them(): void
    {
        $payer = $this->makeMerchant();
        $store = $this->makeStore($payer);
        $payer->current_store = $store->id;
        $payer->save();
        (new User)->flushCache();

        $order = $this->planOrderFor($payer);
        $this->seedBankInstructions();

        $html = (string) $this->actingAs(User::find($payer->id), 'web')
            ->get(route('plan.order.show', $order->id))
            ->getContent();

        $this->assertStringContainsString(route('order.approve', [$order->id]), $html,
            'THE APPROVE CONTROL IS NO LONGER RENDERED FOR THE PAYER. If that is deliberate, this '
            . 'case has done its job and should be deleted with a note: routes/web.php calls the '
            . 'payer seeing it "the defect itself". Nothing else about the screen asserts it.');
        $this->assertStringContainsString(route('order.reject', [$order->id]), $html,
            'the reject control is no longer rendered for the payer — see the message above');

        /* AND THE CONTROLS DO NOTHING FOR THEM, which is the half that makes this a UI defect
           rather than a security one: `PlatformOperatorOnly` already refuses the write. */
        $this->assertSame(403,
            $this->actingAs(User::find($payer->id), 'web')
                ->get(route('order.approve', [$order->id]))->getStatusCode(),
            'the payer can approve their own bank-transfer plan order. That is no longer a UI '
            . 'defect, it is NEW-PLAN-APPROVE-UNGATED-01 re-opened.');
        $this->assertSame(403,
            $this->actingAs(User::find($payer->id), 'web')
                ->get(route('order.reject', [$order->id]))->getStatusCode(),
            'the payer can reject their own plan order');
    }

    /**
     * PINNING THE SECOND DEFECT. This case is GREEN while the screen is broken, and its message
     * says which direction a failure means — the same shape as the approve/reject case above.
     */
    #[Test]
    public function test_the_receipt_is_a_500_until_the_operator_saves_bank_instructions(): void
    {
        $payer = $this->makeMerchant();
        $store = $this->makeStore($payer);
        $payer->current_store = $store->id;
        $payer->save();
        (new User)->flushCache();

        $order = $this->planOrderFor($payer);

        /* DELIBERATELY NOT SEEDED. `getSuperAdminAllSetting()` plucks saved Setting rows only, and
           no seeder writes `bank_transfer`, so the key is absent on a migrated install. */
        $this->assertSame([], Setting::query()->where('name', 'bank_transfer')->get()->all(),
            'premise: a bank_transfer setting exists after all, so this case is measuring nothing');

        $response = $this->actingAs(User::find($payer->id), 'web')
            ->get(route('plan.order.show', $order->id));

        $this->assertSame(500, $response->getStatusCode(),
            'THE RECEIPT NO LONGER 500s WITH THE BANK INSTRUCTIONS UNSET. If that is the one-line '
            . 'guard, this case has done its job and should be deleted together with the '
            . 'UnescapedOutputCensusTest::INVENTORY key for this expression, which changes with it. '
            . 'If it is something else, read the docblock before adjusting this number.');
    }
}
