<?php

namespace Tests\Feature\Saas;

use App\Models\Plan;
use App\Models\PlanOrder;
use App\Models\User;
use App\Support\Saas\SubscriptionCancellations;
use App\Support\Saas\SubscriptionInvoices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * SAAS-001 / SAAS-002 — THE MERCHANT'S SUBSCRIPTION SCREEN, ITS INVOICES AND ITS CANCELLATION.
 * =================================================================================================
 *
 * THE LANDED PATH IS ASSERTED, NEVER THE STATUS CODE. CLAUDE.md §1: with `add_on_managers` empty
 * every module gate answers `redirect()->route('dashboard')`, which is **HTTP 200 on the
 * dashboard** — a status assertion photographs that as the screen. So every reachability case here
 * asserts a string the subscription screen alone renders, and every refusal case asserts the
 * REASON.
 *
 * THE REFUSAL CASES CALL THE HANDLER DIRECTLY where the control is the handler's own, which is the
 * `GAP-307` rule: `PlanController::planDisable` admitted a `Customer` typed `super admin` behind a
 * gate whose HTTP tests were green, because the middleware answered first and the handler was never
 * reached.
 *
 * THE INVOICE CASES DRIVE NO GATEWAY. A `plan_orders` row is inserted directly, which is what every
 * gateway controller writes on a settled payment; no payment provider is contacted, and CLAUDE.md's
 * Paystack paragraph is the reason that is stated rather than assumed — this container has outbound
 * egress.
 */
final class MerchantSubscriptionScreenTest extends SecurityTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
        config(['saas.grace_period_days' => 14]);
        Cache::forget('super_admin_details');
        Cache::forget('admin_details');
    }

    private function plan(array $overrides = []): Plan
    {
        return Plan::create(array_merge([
            'name' => 'Growth ' . $this->uniqueFixtureRef(),
            'price' => 49,
            'duration' => 'Month',
            'max_stores' => 2,
            'max_products' => 10,
            'max_users' => 3,
            'storage_limit' => 500,
            'themes' => 'stylique',
            'trial' => 0,
            'trial_days' => 0,
            'modules' => 'Pos,LoyaltyProgram',
        ], $overrides));
    }

    /** @return array{0: User, 1: Plan} */
    private function subscriber(array $planOverrides = [], array $userOverrides = []): array
    {
        $plan = $this->plan($planOverrides);

        [$merchant] = $this->makeTenant();
        $merchant->plan_id = $plan->id;
        $merchant->plan_expire_date = now()->addDays(20)->format('Y-m-d');

        foreach ($userOverrides as $key => $value) {
            $merchant->{$key} = $value;
        }

        $merchant->save();

        $this->grantPermission($merchant, 'Manage Plan');

        return [$merchant->fresh(), $plan];
    }

    private function settledPayment(User $owner, Plan $plan, array $overrides = []): PlanOrder
    {
        return PlanOrder::create(array_merge([
            'order_id' => 'ORD-' . $this->uniqueFixtureRef(),
            'plan_name' => $plan->name,
            'plan_id' => $plan->id,
            'price' => 49.00,
            'discount_price' => 0,
            'price_currency' => 'USD',
            'txn_id' => 'TXN-' . $this->uniqueFixtureRef(),
            'payment_status' => 'Paid',
            'payment_type' => 'Stripe',
            'user_id' => $owner->getKey(),
            'store_id' => $owner->current_store,
        ], $overrides));
    }

    // ------------------------------------------------------------------------ the screen renders

    #[Test]
    public function test_the_subscriber_sees_their_plan_its_term_and_its_paid_up_date(): void
    {
        [$merchant, $plan] = $this->subscriber();

        $response = $this->actingAs($merchant)->get(route('subscription.index'));

        /* THE LANDED PATH, not the status: see the class docblock. */
        $response->assertSee('Your plan, what you are using of it, and what you have paid.', false);
        $response->assertSee($plan->name, false);
        $response->assertSee('Paid up to', false);
        $response->assertSee($merchant->plan_expire_date, false);
    }

    #[Test]
    public function test_the_screen_shows_every_quota_with_its_usage(): void
    {
        [$merchant] = $this->subscriber();

        $response = $this->actingAs($merchant)->get(route('subscription.index'));

        $response->assertSee('What you are using', false);
        $response->assertSee('Storefronts', false);
        $response->assertSee('Products in this store', false);
        $response->assertSee('Staff accounts', false);
        $response->assertSee('File storage', false);
    }

    /**
     * AN UNLIMITED QUOTA GETS NO BAR AND A WORD INSTEAD. A full bar would read as exhausted, which
     * is the opposite of the fact.
     */
    #[Test]
    public function test_an_unlimited_quota_is_stated_as_unlimited(): void
    {
        [$merchant] = $this->subscriber(['max_stores' => -1]);

        $this->actingAs($merchant)->get(route('subscription.index'))->assertSee('Unlimited', false);
    }

    /**
     * A LIMIT THAT IS NOT A NUMBER IS "not recorded" AND NEVER `0`.
     *
     * `plans.max_users` is a string column, so an imported plan can hold anything. Rendering it as
     * `0 of 0` would tell a merchant their plan includes nothing — the dashboard-misleading shape
     * `<x-ss.stat>`'s docblock exists to prevent.
     */
    #[Test]
    public function test_an_unreadable_limit_reads_as_not_recorded(): void
    {
        [$merchant] = $this->subscriber(['max_users' => 'lots']);

        $this->actingAs($merchant)->get(route('subscription.index'))->assertSee('Not recorded', false);
    }

    #[Test]
    public function test_the_features_the_plan_includes_are_named(): void
    {
        [$merchant] = $this->subscriber();

        $response = $this->actingAs($merchant)->get(route('subscription.index'));

        $response->assertSee('Features your plan includes', false);
        $response->assertSee('Pos', false);
        $response->assertSee('LoyaltyProgram', false);
    }

    #[Test]
    public function test_a_merchant_with_no_plan_is_told_so_and_offered_one(): void
    {
        [$merchant] = $this->subscriber();
        $merchant->plan_id = null;
        $merchant->save();

        $response = $this->actingAs($merchant->fresh())->get(route('subscription.index'));

        $response->assertSee('This account holds no plan, so nothing new can be created. Choose a plan to continue.', false);
        $response->assertSee('Choose a plan', false);
    }

    #[Test]
    public function test_the_grace_period_is_stated_with_its_configured_length(): void
    {
        [$merchant] = $this->subscriber();

        $this->actingAs($merchant)->get(route('subscription.index'))
            ->assertSee('Grace period', false)
            ->assertSee('14 days after the end date', false);
    }

    // ---------------------------------------------------------------------------- authorization

    /**
     * THE PERMISSION IS REQUIRED, AND THE HANDLER IS CALLED DIRECTLY so that the refusal measured
     * is this handler's own and not a middleware's.
     */
    #[Test]
    public function test_a_merchant_without_the_permission_is_refused_by_the_handler_itself(): void
    {
        [$merchant] = $this->makeTenant();

        $this->actingAs($merchant);

        $response = app(\App\Http\Controllers\SubscriptionController::class)->index();

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('Permission denied.', $response->getSession()->get('error'),
            'keyed on the REASON: a 302 from a gate and a 302 from anything else are the same status');
    }

    /**
     * A `Customer` ROW CARRYING THE OPERATOR'S WORD IS NOT A PRINCIPAL HERE.
     *
     * `GAP-307`: `'type'` is in `Customer::$fillable`, so a class-blind operator test reads the
     * word off whatever it is handed — measured admitting one at `PlanController::planDisable`.
     */
    #[Test]
    public function test_a_customer_typed_super_admin_cannot_reach_the_billing_screen(): void
    {
        $customer = \App\Models\Customer::create([
            'name' => 'Shopper ' . $this->uniqueFixtureRef(),
            'email' => 'shopper' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('Str0ng-passw0rd!'),
            'type' => 'super admin',
            'store_id' => 1,
            'created_by' => 1,
        ]);

        $this->actingAs($customer);

        $response = app(\App\Http\Controllers\SubscriptionController::class)->index();

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('Permission denied.', $response->getSession()->get('error'));
    }

    /**
     * A STAFF MEMBER HOLDING THE PERMISSION SEES THEIR MERCHANT'S SUBSCRIPTION, not a blank one.
     */
    #[Test]
    public function test_a_staff_member_sees_their_merchants_subscription(): void
    {
        [$merchant, $plan] = $this->subscriber();

        $staff = $this->makeStaff($merchant, ['plan_id' => null, 'plan_expire_date' => null]);
        $this->grantPermission($staff, 'Manage Plan');

        $this->actingAs($staff->fresh())->get(route('subscription.index'))->assertSee($plan->name, false);
    }

    /**
     * THE OPERATOR IS TOLD WHOSE ACCOUNT THIS IS, AND CANNOT WRITE THROUGH IT.
     *
     * `creatorId()` answers `$this->id` for a `super admin`, so this screen can only ever show an
     * operator their own row — and `getCurrentStore()` answers a hard-coded `1` for an operator
     * with no `current_store`, where store 1 is a real merchant's shop. Both write doors refuse.
     */
    #[Test]
    public function test_the_operator_cannot_cancel_through_the_merchant_screen(): void
    {
        $operator = $this->makePlatformAdmin();

        $this->actingAs($operator);

        $response = app(\App\Http\Controllers\SubscriptionController::class)
            ->cancel(new \Illuminate\Http\Request());

        $this->assertSame(302, $response->getStatusCode());
        $this->assertStringContainsString(
            'platform operator cannot cancel',
            (string) $response->getSession()->get('error'),
            'the refusal names the reason, so it cannot be confused with a missing row'
        );
        $this->assertSame(0, DB::table('subscription_cancellations')->count(),
            'and nothing was recorded against anybody');
    }

    // ---------------------------------------------------------------------------- cancellation

    #[Test]
    public function test_cancelling_is_end_of_term_and_records_the_paid_through_date(): void
    {
        [$merchant] = $this->subscriber();

        $response = $this->actingAs($merchant)->post(route('subscription.cancel'), ['reason' => 'Too quiet this season']);

        $response->assertSessionHas('success');
        $this->assertStringContainsString('stays active until', (string) session('success'));

        $row = DB::table('subscription_cancellations')->where('user_id', $merchant->getKey())->first();

        $this->assertNotNull($row, 'the decision is recorded');
        $this->assertSame($merchant->plan_expire_date, $row->effective_at,
            'service ends on the last day the merchant paid for, never on the day they asked — an '
            . 'immediate cancellation would destroy paid-for time, which is `J28`s money defect '
            . 'inverted');
        $this->assertSame('Too quiet this season', $row->reason);
        $this->assertSame((int) $merchant->getKey(), (int) $row->cancelled_by);
        $this->assertNull($row->resumed_at);
    }

    #[Test]
    public function test_the_screen_then_says_it_will_not_renew_and_offers_to_undo(): void
    {
        [$merchant] = $this->subscriber();

        $this->actingAs($merchant)->post(route('subscription.cancel'));

        $this->actingAs($merchant)->get(route('subscription.index'))
            ->assertSee('This subscription is marked not to renew', false)
            ->assertSee('Keep my subscription', false);
    }

    #[Test]
    public function test_cancelling_twice_records_one_decision(): void
    {
        [$merchant] = $this->subscriber();

        $this->actingAs($merchant)->post(route('subscription.cancel'));
        $this->actingAs($merchant)->post(route('subscription.cancel'));

        $this->assertSame(1, DB::table('subscription_cancellations')->where('user_id', $merchant->getKey())->count(),
            'a double-submitted form is one decision, not two');
    }

    #[Test]
    public function test_resuming_withdraws_the_cancellation_without_erasing_it(): void
    {
        [$merchant] = $this->subscriber();

        $this->actingAs($merchant)->post(route('subscription.cancel'));
        $response = $this->actingAs($merchant)->post(route('subscription.resume'));

        $response->assertSessionHas('success');

        $row = DB::table('subscription_cancellations')->where('user_id', $merchant->getKey())->first();

        $this->assertNotNull($row, 'the record of the decision survives: a reversal is two facts');
        $this->assertNotNull($row->resumed_at);
        $this->assertFalse(SubscriptionCancellations::isCancelled($merchant->getKey()));
    }

    /**
     * "UNDONE" AND "THERE WAS NOTHING TO UNDO" ARE OPPOSITE FACTS BEHIND THE SAME REDIRECT.
     */
    #[Test]
    public function test_resuming_when_nothing_was_cancelled_says_so(): void
    {
        [$merchant] = $this->subscriber();

        $response = $this->actingAs($merchant)->post(route('subscription.resume'));

        $response->assertSessionHas('error');
        $this->assertStringContainsString('no cancellation to withdraw', (string) session('error'));
    }

    /**
     * A PLAN WITH NO EXPIRY HAS NO EFFECTIVE DATE, AND A NULL IS A FACT.
     */
    #[Test]
    public function test_cancelling_an_unlimited_plan_records_no_end_date(): void
    {
        [$merchant] = $this->subscriber(['duration' => 'Unlimited'], ['plan_expire_date' => null]);

        $response = $this->actingAs($merchant)->post(route('subscription.cancel'));

        $response->assertSessionHas('success');
        $this->assertStringContainsString('no end date', (string) session('success'));

        $row = DB::table('subscription_cancellations')->where('user_id', $merchant->getKey())->first();

        $this->assertNull($row->effective_at,
            'writing `now()` here would make the product claim an end date nobody agreed to');
    }

    // -------------------------------------------------------------------------------- invoices

    #[Test]
    public function test_a_settled_payment_gets_a_numbered_invoice_on_the_screen(): void
    {
        [$merchant, $plan] = $this->subscriber();
        $this->settledPayment($merchant, $plan);

        $response = $this->actingAs($merchant)->get(route('subscription.index'));

        $response->assertSee('Invoices', false);
        $response->assertSee('SS-' . now()->year . '-000001', false);
    }

    #[Test]
    public function test_the_invoice_states_the_issuer_the_plan_the_period_and_the_total(): void
    {
        [$merchant, $plan] = $this->subscriber();
        $order = $this->settledPayment($merchant, $plan);

        $invoice = SubscriptionInvoices::issueFor($order->id);

        $this->assertNotNull($invoice);

        $response = $this->actingAs($merchant)->get(route('subscription.invoice', ['number' => $invoice['number']]));

        $response->assertSee($invoice['number'], false);
        $response->assertSee($invoice['issuer_name'], false);
        $response->assertSee($plan->name, false);
        $response->assertSee('49.00', false);
        $response->assertSee('USD', false);
        $response->assertSee('Period paid for', false);

        /* THE PERIOD IS `PaidPeriod`'s, measured from the payment. A month after the order date. */
        $this->assertSame($order->created_at->format('Y-m-d'), $invoice['period_start']);
        $this->assertSame(
            $order->created_at->copy()->addMonths(1)->format('Y-m-d'),
            $invoice['period_end'],
            'the service period comes from `PaidPeriod`, the existing authority, and not from a '
            . 'second copy of `assignPlan()`s arithmetic'
        );
    }

    /**
     * NO TAX RATE IS INVENTED. The platform records no tax registration for its own sales, so the
     * invoice states the treatment in words.
     */
    #[Test]
    public function test_the_invoice_states_its_tax_treatment_and_shows_no_rate(): void
    {
        [$merchant, $plan] = $this->subscriber();
        $order = $this->settledPayment($merchant, $plan);

        $invoice = SubscriptionInvoices::issueFor($order->id);

        /* STORED AS NULL AND RENDERED PER READER. A stored default sentence would be frozen in
           whichever language first rendered the invoice; the producer's docblock records the
           measurement. A CONFIGURED sentence is stored verbatim, which the case below asserts. */
        $this->assertNull($invoice['tax_note']);
        $this->assertSame(
            'No tax has been applied to this subscription charge.',
            SubscriptionInvoices::noteFor($invoice)
        );

        $this->actingAs($merchant)->get(route('subscription.invoice', ['number' => $invoice['number']]))
            ->assertSee('No tax has been applied to this subscription charge.', false)
            ->assertDontSee('VAT', false);
    }

    /**
     * A TAX SENTENCE THE OWNER HAS WRITTEN IS STORED VERBATIM AND NEVER RE-WORDED.
     *
     * The other half of the nullable `tax_note`: a real tax statement is a legal sentence the
     * platform wrote, so it is snapshotted and is not re-rendered from a translation key that
     * could later change.
     */
    #[Test]
    public function test_a_configured_tax_sentence_is_stored_on_the_document(): void
    {
        [$merchant, $plan] = $this->subscriber();

        $operator = \App\Models\User::where('type', 'super admin')->first() ?? $this->makePlatformAdmin();

        \App\Models\Setting::create([
            'name' => 'plan_invoice_tax_note',
            'value' => 'VAT registration 1234567; VAT charged at the rate in force.',
            'created_by' => $operator->id,
            'store_id' => $operator->current_store,
        ]);

        Cache::forget('super_admin_details');

        $invoice = SubscriptionInvoices::issueFor($this->settledPayment($merchant, $plan)->id);

        $this->assertSame(
            'VAT registration 1234567; VAT charged at the rate in force.',
            $invoice['tax_note'],
            'the owner`s own sentence is stored as written'
        );

        $this->actingAs($merchant)
            ->withSession(['LANGUAGE' => 'ar'])
            ->get(route('subscription.invoice', ['number' => $invoice['number']]))
            ->assertSee('VAT registration 1234567', false);
    }

    #[Test]
    public function test_a_coupon_discount_is_a_line_on_the_invoice(): void
    {
        [$merchant, $plan] = $this->subscriber();
        $order = $this->settledPayment($merchant, $plan, [
            'price' => 39.00,
            'discount_price' => 10.00,
        ]);

        /* `coupon` IS NOT IN `PlanOrder::$fillable`, so `create()` silently drops it -- measured,
           and the reason this is set through the model rather than in the payload. An Eloquent
           write and not `DB::table()`: `PlanOrder` is `Cachable`, so a raw write would leave
           `PlanOrder::find()` inside the producer serving the pre-write row (CLAUDE.md). */
        $order->coupon = 'LAUNCH10';
        $order->save();

        $invoice = SubscriptionInvoices::issueFor($order->id);

        /* COMPARED AS NUMBERS AND NOT AS STRINGS. The column is `DECIMAL(15,2)` and SQLite's type
           affinity hands back `'10'` where MySQL hands back `'10.00'` — CLAUDE.md's own point
           about SQLite hiding real engine differences, arriving as a false red rather than a
           false green. The FIGURE is the claim. */
        $this->assertSame(10.00, (float) $invoice['discount_amount']);
        $this->assertSame(49.00, (float) $invoice['gross_amount'],
            '`plan_orders.price` is what was CHARGED, so the gross is the charge plus the discount; '
            . 'the other way round would make every coupon purchase disagree with the money that moved');
        $this->assertSame(39.00, (float) $invoice['net_amount']);
        $this->assertSame('LAUNCH10', $invoice['coupon_code']);

        $this->actingAs($merchant)->get(route('subscription.invoice', ['number' => $invoice['number']]))
            ->assertSee('Discount', false)
            ->assertSee('LAUNCH10', false);
    }

    #[Test]
    public function test_an_unsettled_payment_has_no_invoice_yet(): void
    {
        [$merchant, $plan] = $this->subscriber();
        $order = $this->settledPayment($merchant, $plan, ['payment_status' => 'Pending']);

        $this->assertNull(SubscriptionInvoices::issueFor($order->id),
            'a bank transfer awaiting approval has no invoice; it gets one when it is approved');
        $this->assertSame(0, DB::table('plan_invoices')->count());
    }

    #[Test]
    public function test_issuing_is_idempotent(): void
    {
        [$merchant, $plan] = $this->subscriber();
        $order = $this->settledPayment($merchant, $plan);

        $first = SubscriptionInvoices::issueFor($order->id);
        $second = SubscriptionInvoices::issueFor($order->id);

        $this->assertSame($first['number'], $second['number']);
        $this->assertSame(1, DB::table('plan_invoices')->count(),
            'a refreshed page and a replayed gateway return must not mint a second document');
    }

    #[Test]
    public function test_the_number_series_advances_within_the_year(): void
    {
        [$merchant, $plan] = $this->subscriber();

        $a = SubscriptionInvoices::issueFor($this->settledPayment($merchant, $plan)->id);
        $b = SubscriptionInvoices::issueFor($this->settledPayment($merchant, $plan)->id);

        $year = now()->year;

        $this->assertSame('SS-' . $year . '-000001', $a['number']);
        $this->assertSame('SS-' . $year . '-000002', $b['number']);
    }

    /**
     * ANOTHER MERCHANT'S INVOICE NUMBER ANSWERS NOTHING.
     *
     * `plan_invoices` is not a scoped model and CLAUDE.md records `null_tenant => 'open'` meaning an
     * unresolved tenant adds no predicate, so the owner predicate is the whole control.
     */
    #[Test]
    public function test_one_merchant_cannot_open_anothers_invoice(): void
    {
        [$victim, $victimPlan] = $this->subscriber();
        $invoice = SubscriptionInvoices::issueFor($this->settledPayment($victim, $victimPlan)->id);

        [$attacker] = $this->subscriber();

        $this->assertNull(SubscriptionInvoices::find($invoice['number'], $attacker->getKey()),
            'the repository predicates on the owner, so a guessed number is not a document');

        $response = $this->actingAs($attacker)->get(route('subscription.invoice', ['number' => $invoice['number']]));

        $response->assertSessionHas('error');
        $this->assertStringContainsString('not found in your account', (string) session('error'));
    }

    #[Test]
    public function test_a_merchants_invoice_list_holds_only_their_own(): void
    {
        [$mine, $minePlan] = $this->subscriber();
        $myOrder = $this->settledPayment($mine, $minePlan);

        [$theirs, $theirsPlan] = $this->subscriber();
        $this->settledPayment($theirs, $theirsPlan);

        $list = SubscriptionInvoices::forMerchant($mine->getKey());

        $this->assertCount(1, $list);
        $this->assertSame((int) $myOrder->id, (int) $list[0]['plan_order_id']);
    }

    /**
     * A PAYMENT TAKEN BEFORE THIS TABLE EXISTED STILL GETS ITS DOCUMENT.
     */
    #[Test]
    public function test_an_older_payment_is_invoiced_when_the_merchant_opens_the_screen(): void
    {
        [$merchant, $plan] = $this->subscriber();
        $order = $this->settledPayment($merchant, $plan);

        $this->assertSame(0, DB::table('plan_invoices')->count(), 'premise: nothing issued yet');

        $this->actingAs($merchant)->get(route('subscription.index'));

        $this->assertSame(1, DB::table('plan_invoices')->where('plan_order_id', $order->id)->count(),
            'opening the billing page issues the documents for payments already made');
    }

    // ---------------------------------------------------------------------------- bilingual

    /**
     * THE SCREEN RENDERS IN ARABIC, AND NOT AS ITS OWN ENGLISH SOURCE.
     *
     * Asserted by setting the locale and rendering, which is what an Arabic merchant causes. A test
     * that greps `ar.json` proves the key is in the file and nothing about whether the view looks
     * it up.
     */
    #[Test]
    public function test_the_screen_renders_in_arabic(): void
    {
        [$merchant] = $this->subscriber();

        /* THE LOCALE IS SET THE WAY A MERCHANT SETS IT, through the session `SetLocate` reads.
           `app()->setLocale()` in a test body is overwritten by that middleware on the request, so
           it would prove nothing about what the merchant sees — the trap
           `TroubleshootingRoleBadgesRenderTest`'s docblock records. */
        $response = $this->actingAs($merchant)
            ->withSession(['LANGUAGE' => 'ar'])
            ->get(route('subscription.index'));

        $response->assertSee('باقتك، وما تستخدمه منها، وما دفعته.', false);
        $response->assertSee('ما تستخدمه', false);
        $response->assertSee('إيقاف اشتراكك', false);
        $response->assertDontSee('Your plan, what you are using of it, and what you have paid.', false);
    }

    #[Test]
    public function test_the_invoice_renders_in_arabic(): void
    {
        [$merchant, $plan] = $this->subscriber();
        $invoice = SubscriptionInvoices::issueFor($this->settledPayment($merchant, $plan)->id);

        $response = $this->actingAs($merchant)
            ->withSession(['LANGUAGE' => 'ar'])
            ->get(route('subscription.invoice', ['number' => $invoice['number']]));

        $response->assertSee('ما تغطّيه هذه الفاتورة', false);
        $response->assertSee('الإجماليّ المدفوع', false);
        $response->assertSee('لم تُطبّق أيّ ضريبة على رسم الاشتراك هذا.', false);
    }

    /**
     * THE SCREEN IS REACHABLE FROM THE MERCHANT'S NAVIGATION, which is what makes it a feature
     * rather than a route. `CompanyMenuListener` registers it under Administration on the existing
     * `Manage Plan` permission; this asserts the registration, which is the half a route test
     * cannot see.
     */
    #[Test]
    public function test_the_screen_is_registered_in_the_merchant_navigation(): void
    {
        $listener = (string) file_get_contents(base_path('app/Listeners/CompanyMenuListener.php'));

        $this->assertStringContainsString("'route' => 'subscription.index'", $listener,
            'a screen a merchant cannot find from the sidebar is not delivered');

        $zones = require base_path('config/merchant-navigation.php');

        $this->assertContains('subscription', $zones['zones']['administration']['items'],
            'an entry the zone map does not claim renders under "More", away from the work it '
            . 'belongs to — `MenuZoneCoverageTest` records why that is not the same as placed');
    }

    /**
     * AND THE SCREEN HAS CONTEXTUAL HELP, which `ContextualHelpPanelCoverageTest` requires of every
     * new merchant GET route.
     */
    #[Test]
    public function test_the_screen_resolves_a_contextual_help_surface(): void
    {
        $surface = \App\Support\Help\ContextualHelp::surfaceForRoute('subscription.index');

        $this->assertSame('subscription', $surface);

        $articles = \App\Support\Help\ContextualHelp::SURFACES['subscription'];

        $this->assertContains('your-account/your-subscription-and-invoices', $articles);
    }
}
