<?php

namespace Tests\Feature\Saas;

use App\Models\Plan;
use App\Models\Store;
use App\Models\User;
use App\Support\Saas\SubscriptionCancellations;
use App\Support\Saas\SubscriptionInvoices;
use App\Support\Saas\SubscriptionLifecycle;
use App\Support\Saas\SubscriptionStateText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * ADM-002 + SAAS-004 — THE OPERATOR CAN SEE WHY A STORE WILL NOT SELL.
 * =================================================================================================
 *
 * WHAT THIS IS FOR. `SAAS-004`'s ruling (2026-12-06) stops NEW selling once a subscription's grace
 * period has passed: `LapsedSubscriptionMerchantSellingGuard` refuses the merchant's own order, POS
 * and admin-app order doors. That refusal is a flash message the MERCHANT sees. Until this slice no
 * operator screen said it, so the support call it generates — *"my store will not take orders"* —
 * had no answer anywhere in the platform's own administration: Store 360 printed
 * `plan_expire_date` and `plan_is_active` raw and left the operator to do the arithmetic that
 * `GAP-353` recorded SIX surfaces getting separately wrong.
 *
 * THE SCREEN IS ASSERTED BY ITS CONTENT, NEVER BY ITS STATUS. CLAUDE.md records both halves of why
 * a 200 proves nothing here: a module gate answers `redirect()->route('dashboard')`, which is
 * *HTTP 200 on the dashboard, which a status-code assertion photographs as the screen*; and
 * `layouts/app.blade.php` holds zero `$slot` references, so a view in the component shape renders
 * perfect chrome and an empty body. Every case below looks for a sentence only this block emits.
 *
 * AND THE NO-WRITE-FROM-A-READ CASE IS THE ONE WORTH HAVING. `SubscriptionInvoices::forMerchant()`
 * issues the invoices a merchant's settled payments have earned — correct on the merchant's own
 * page, wrong on an operator's. `test_opening_the_operator_screen_issues_no_invoice` drives a
 * settled, uninvoiced payment and asserts `plan_invoices` is untouched; it fails if anyone
 * "simplifies" the call by dropping the `false`.
 */
final class StoreThreeSixtySubscriptionTruthTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        $this->operator = $this->makePlatformAdmin(['language' => 'en']);
        $this->makeStore($this->operator);

        (new User)->flushCache();
        Cache::forget('admin_details');
    }

    /** A merchant, their store and a plan, with the plan's expiry placed where the case needs it. */
    private function merchantOnPlan(array $planAttributes, array $userAttributes): array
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
            'modules' => 'Pos,LoyaltyProgram',
        ], $planAttributes));

        $merchant = $this->makeMerchant(array_merge([
            'plan_id' => $plan->id,
            'plan_is_active' => 1,
        ], $userAttributes));

        $store = $this->makeStore($merchant);

        (new User)->flushCache();

        return [$merchant, $store, $plan];
    }

    private function screen(Store $store, ?string $language = null): string
    {
        if ($language !== null) {
            $this->operator->language = $language;
            $this->operator->save();
            (new User)->flushCache();
        }

        $request = $this->actingAs(User::find($this->operator->id));

        if ($language !== null) {
            $request = $request->withSession(['LANGUAGE' => $language]);
        }

        $response = $request->get('platform/stores/' . $store->id);

        $response->assertOk();

        return (string) $response->getContent();
    }

    // ---------------------------------------------------------------- the selling consequence

    #[Test]
    public function test_a_store_past_its_grace_period_reads_as_stopped(): void
    {
        config(['saas.grace_period_days' => 14]);

        [, $store] = $this->merchantOnPlan([], [
            'plan_expire_date' => now()->subDays(40)->toDateString(),
        ]);

        $body = $this->screen($store);

        $this->assertStringContainsString('Ended — new selling is stopped', $body);
        $this->assertStringContainsString('New selling is stopped.', $body);
        $this->assertStringContainsString('This store cannot take new orders', $body);
    }

    #[Test]
    public function test_a_store_inside_its_grace_period_reads_as_still_selling(): void
    {
        config(['saas.grace_period_days' => 14]);

        [, $store] = $this->merchantOnPlan([], [
            'plan_expire_date' => now()->subDays(3)->toDateString(),
        ]);

        $body = $this->screen($store);

        $this->assertStringContainsString('Ended — in the grace period', $body);
        $this->assertStringContainsString('the grace period is still running', $body);
        $this->assertStringNotContainsString('New selling is stopped.', $body);
    }

    #[Test]
    public function test_a_paid_up_store_reads_as_selling_normally(): void
    {
        [, $store] = $this->merchantOnPlan([], [
            'plan_expire_date' => now()->addDays(20)->toDateString(),
        ]);

        $body = $this->screen($store);

        $this->assertStringContainsString('Selling continues normally.', $body);
        $this->assertStringNotContainsString('This store cannot take new orders', $body);
    }

    #[Test]
    public function test_the_screen_says_so_when_no_grace_period_is_configured(): void
    {
        config(['saas.grace_period_days' => null]);

        [, $store] = $this->merchantOnPlan([], [
            'plan_expire_date' => now()->subDays(40)->toDateString(),
        ]);

        $body = $this->screen($store);

        /* The platform configures no grace period, so nothing stops selling — the operator must
           not read "stopped" from an expired date alone, which is the `GAP-353` arithmetic. */
        $this->assertStringContainsString('no grace period is configured', $body);
        $this->assertStringNotContainsString('New selling is stopped.', $body);
        $this->assertStringContainsString('Not configured on this platform', $body);
    }

    #[Test]
    public function test_a_store_with_no_owner_row_says_there_is_no_subscription_to_check(): void
    {
        /* `stores.created_by` NAMING NO LIVE USER is exactly the case an operator needs to see
           rather than a blank panel, and `roster()` already flags it with `owner_missing` — which
           nothing drove until this case.
           WHY THIS ONE IS DRIVEN THROUGH THE PRODUCER AND THE VIEW RATHER THAN THE ROUTE, measured
           rather than assumed: `stores.created_by` is `unsignedBigInteger` carrying a real foreign
           key onto `users` with `onDelete('cascade')`, so no insert or update can point it at a
           missing row while the constraint is enforced, and deleting the owner takes the store with
           it. `Schema::withoutForeignKeyConstraints()` does NOT open the door either — on SQLite it
           is `PRAGMA foreign_keys = OFF`, which SQLite silently ignores inside a transaction, and
           `RefreshDatabase` wraps every test in one: the update still failed with
           *"FOREIGN KEY constraint failed"*. So the row state is reachable in production data that
           predates the constraint or a load with checks disabled, and reachable here only by
           handing the producer a `Store` with no owner — which is the same input `forStore()` sees
           and renders through the same template. */
        $store = $this->makeStore($this->operator);

        /* THE OWNER IS DROPPED ON THE MODEL AND NOT IN THE TABLE, which keeps the store's own id
           real — `forStore()` reaches `GrossMerchandiseValue` through `MetricScope::store($id)`,
           which THROWS on a zero id, so an unsaved `Store` is not a valid input to the producer
           (measured: *"A metric scope takes positive store ids; received 0"*). `User::find(999999)`
           then misses exactly as it would for a store whose owner row is gone. */
        $store->created_by = 999999;

        $facts = \App\Support\Operator\StoreThreeSixty::forStore($store);

        $this->assertNull($facts['subscription']['new_selling_restricted']);
        $this->assertSame([], $facts['subscription']['quotas']);
        $this->assertSame([], $facts['subscription']['invoices']);

        /* THE TEMPLATE IS RENDERED INSIDE A REAL REQUEST, which is not ceremony: rendering it out
           of band dies twice over in the WorkDo layout — `partision/sidebar.blade.php` reaches
           `helper.php`'s settings reader, which does `User::where('type', 'admin')->first()->id`
           with no null check, and `layouts/app.blade.php` calls `getName()` on `Route::current()`,
           which is null when there is no request. Both were measured here before this route
           existed. The route is declared in this test only and carries the real `web` stack. */
        $this->makeMerchant();

        \Illuminate\Support\Facades\Route::middleware('web')->get(
            '/__store_360_ownerless',
            fn () => view('superadmin.store_360', ['store' => $store, 'facts' => $facts]),
        );

        $body = (string) $this->actingAs(User::find($this->operator->id))
            ->get('/__store_360_ownerless')
            ->getContent();

        $this->assertStringContainsString('No merchant account is recorded for this store', $body);
        $this->assertStringNotContainsString('Plan limits and usage', $body);
    }

    // ---------------------------------------------------------------------- limits and usage

    #[Test]
    public function test_an_exhausted_quota_reads_as_full_with_both_figures(): void
    {
        [$merchant, $store] = $this->merchantOnPlan(['max_stores' => 1], [
            'plan_expire_date' => now()->addDays(20)->toDateString(),
        ]);

        $body = $this->screen($store);

        $this->assertStringContainsString('Plan limits and usage', $body);
        $this->assertStringContainsString('Full', $body);
        /* "x of y" as TEXT, not only as a bar length: one store used, one allowed. */
        $this->assertMatchesRegularExpression('/Storefronts.*>1</s', $body);

        $this->assertSame(1, Store::query()->where('created_by', $merchant->id)->count());
    }

    #[Test]
    public function test_a_quota_with_room_left_reads_as_room_left(): void
    {
        [, $store] = $this->merchantOnPlan(['max_stores' => 9], [
            'plan_expire_date' => now()->addDays(20)->toDateString(),
        ]);

        $body = $this->screen($store);

        $this->assertStringContainsString('Room left', $body);
    }

    #[Test]
    public function test_an_unlimited_quota_reads_as_unlimited_and_gets_no_figure_to_compare(): void
    {
        [, $store] = $this->merchantOnPlan(['max_products' => -1], [
            'plan_expire_date' => now()->addDays(20)->toDateString(),
        ]);

        $body = $this->screen($store);

        $this->assertStringContainsString('Unlimited', $body);
    }

    // ------------------------------------------------------------------------------- invoices

    private function settledPlanOrder(User $merchant, Store $store, Plan $plan): int
    {
        return (int) DB::table('plan_orders')->insertGetId([
            'order_id' => 'ORD-' . $this->uniqueFixtureRef(),
            'plan_name' => $plan->name,
            'plan_id' => $plan->id,
            'price' => 25,
            'price_currency' => 'USD',
            'txn_id' => 'TXN-' . $this->uniqueFixtureRef(),
            'payment_type' => 'Bank Transfer',
            'payment_status' => 'succeeded',
            'receipt' => null,
            'user_id' => $merchant->id,
            'store_id' => $store->id,
            'created_at' => now()->subDays(5),
            'updated_at' => now()->subDays(5),
        ]);
    }

    #[Test]
    public function test_an_issued_invoice_appears_with_its_number_and_total(): void
    {
        [$merchant, $store, $plan] = $this->merchantOnPlan([], [
            'plan_expire_date' => now()->addDays(20)->toDateString(),
        ]);

        $invoice = SubscriptionInvoices::issueFor($this->settledPlanOrder($merchant, $store, $plan));

        $this->assertNotNull($invoice);
        $number = $invoice['number'];

        $body = $this->screen($store);

        $this->assertStringContainsString('Subscription invoices', $body);
        $this->assertStringContainsString((string) $number, $body);
        $this->assertStringContainsString('25.00', $body);
        $this->assertStringContainsString('USD', $body);
    }

    #[Test]
    public function test_opening_the_operator_screen_issues_no_invoice(): void
    {
        [$merchant, $store, $plan] = $this->merchantOnPlan([], [
            'plan_expire_date' => now()->addDays(20)->toDateString(),
        ]);

        $this->settledPlanOrder($merchant, $store, $plan);

        $this->assertSame(0, DB::table('plan_invoices')->count());

        $body = $this->screen($store);

        /* THE WHOLE POINT: a settled payment that has earned an invoice, and the operator's read
           still creates nothing. The merchant's own page is where issuing happens. */
        $this->assertSame(0, DB::table('plan_invoices')->count());
        $this->assertStringContainsString('No invoices issued to this merchant', $body);
        $this->assertStringContainsString('opening this screen does not create one', $body);
    }

    #[Test]
    public function test_the_operator_screen_does_not_link_to_the_merchants_invoice_door(): void
    {
        [$merchant, $store, $plan] = $this->merchantOnPlan([], [
            'plan_expire_date' => now()->addDays(20)->toDateString(),
        ]);

        $number = SubscriptionInvoices::issueFor($this->settledPlanOrder($merchant, $store, $plan))['number'];

        $body = $this->screen($store);

        /* `SubscriptionController::invoice()` refuses a platform operator outright, so a link here
           would be an operator-facing control that answers a refusal by design. */
        $this->assertStringContainsString((string) $number, $body);
        $this->assertStringNotContainsString('subscription/invoice/' . $number, $body);
        $this->assertStringContainsString('belongs to the merchant', $body);
    }

    #[Test]
    public function test_a_merchants_stop_request_is_visible_to_the_operator(): void
    {
        [$merchant, $store] = $this->merchantOnPlan([], [
            'plan_expire_date' => now()->addDays(20)->toDateString(),
        ]);

        SubscriptionCancellations::cancel($merchant, $merchant, 'Too expensive');

        $body = $this->screen($store);

        $this->assertStringContainsString('Merchant has asked not to renew', $body);
    }

    // ------------------------------------------------------------- one vocabulary, both screens

    #[Test]
    public function test_the_state_text_has_a_word_for_every_lifecycle_state(): void
    {
        $reflected = new \ReflectionClass(SubscriptionLifecycle::class);

        $states = [];
        foreach ($reflected->getConstants() as $name => $value) {
            if (str_starts_with($name, 'REASON_')) {
                continue;
            }
            if (is_string($value)) {
                $states[$name] = $value;
            }
        }

        $covered = SubscriptionStateText::states();

        /* BOTH DIRECTIONS. A state added to the lifecycle without a word here would render as
           "Not available" on two screens, and a word here for a state that no longer exists is a
           sentence nothing can reach. */
        foreach ($states as $name => $value) {
            $this->assertContains($value, $covered, $name . ' has no word in SubscriptionStateText');
            $this->assertNotSame('Not available', SubscriptionStateText::label($value));
        }

        foreach ($covered as $value) {
            $this->assertContains($value, array_values($states));
        }
    }

    #[Test]
    public function test_the_merchant_and_the_operator_read_the_same_words_for_one_state(): void
    {
        config(['saas.grace_period_days' => 14]);

        [$merchant, $store] = $this->merchantOnPlan([], [
            'plan_expire_date' => now()->subDays(3)->toDateString(),
        ]);

        $this->grantPermission($merchant, 'Manage Plan');
        (new User)->flushCache();

        $operatorBody = $this->screen($store);

        $merchantBody = (string) $this->actingAs(User::find($merchant->id))
            ->get('subscription')
            ->getContent();

        $label = SubscriptionStateText::label(SubscriptionLifecycle::IN_GRACE);

        $this->assertStringContainsString($label, $operatorBody);
        $this->assertStringContainsString($label, $merchantBody);
    }

    // ----------------------------------------------------------------------------- in Arabic

    #[Test]
    public function test_the_stopped_selling_sentence_renders_in_arabic(): void
    {
        config(['saas.grace_period_days' => 14]);

        [, $store] = $this->merchantOnPlan([], [
            'plan_expire_date' => now()->subDays(40)->toDateString(),
        ]);

        $body = $this->screen($store, 'ar');

        $this->assertStringContainsString('توقّف البيع الجديد', $body);
        $this->assertStringContainsString('حالة الاشتراك', $body);
        $this->assertStringNotContainsString('New selling is stopped.', $body);
    }
}
