<?php

namespace Tests\Feature\Merchant;

use App\Models\Order;
use App\Models\ShippingMethod;
use App\Models\ShippingZone;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * SECTION 04-D, BULLET 10 — THE CARRIER-PERFORMANCE SCREEN AS A MERCHANT MEETS IT.
 * =================================================================================================
 *
 * The figures themselves are held by `Tests\Feature\Commerce\CarrierPerformanceTest`, and the
 * THREE AUTHORIZATION CASES EVERY REPORT SCREEN GETS are held by
 * `Tests\Feature\Security\ReportAuthorizationTest`, whose `screens()` provider this route was added
 * to in the same change — a staff member with no permission is refused, the matching permission
 * opens it while a different report permission does not, and the owner and the operator are
 * admitted. A second copy of those three here would drift from the originals, so this class holds
 * only what is specific to this screen.
 *
 * WHY THESE CASES RENDER OVER HTTP RATHER THAN CALLING THE HANDLER. The handler returns a view that
 * `@extends('layouts.app')`, and that layout evaluates `\Request::route()->getName()` — a
 * hand-made `Request` has no route, so a direct call cannot render the screen at all. The gate is a
 * REDIRECTING middleware rather than an `abort()`ing one (`ReportPermission` answers
 * `redirect()->back()->with('error', …)`), so an HTTP test really does see the handler's own
 * answers; the trap `CLAUDE.md` §1 records — a handler check made invisible by an `abort()`ing
 * middleware — does not apply to this family.
 *
 * AND THE STATUS CODE IS NOT THE ASSERTION. A merchant with no `add_on_managers` rows is redirected
 * to the DASHBOARD by any module gate, which is HTTP 200 on a different screen; every case below
 * therefore asserts something only this screen emits.
 */
final class DeliveryPerformanceReportScreenTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const URI = '/delivery-performance-reports';

    /** @return array{0: User, 1: int} */
    private function merchant(): array
    {
        [$user, $store] = $this->makeTenant();

        return [$user->fresh(), (int) $store->id];
    }

    private function carrier(int $storeId, string $name): int
    {
        $zone = ShippingZone::forceCreate([
            'zone_name' => $name . ' zone ' . $storeId,
            'shipping_method' => $name,
            'store_id' => $storeId,
        ]);

        return (int) ShippingMethod::forceCreate([
            'method_name' => $name,
            'zone_id' => $zone->id,
            'cost' => '0',
            'calculation_type' => 'fixed',
            'store_id' => $storeId,
        ])->id;
    }

    private function order(int $storeId, int $carrierId, int $status = 1): Order
    {
        return Order::forceCreate([
            'product_order_id' => 'ORD-' . $storeId . '-' . uniqid(),
            'order_date' => '2026-11-02 10:00:00',
            'customer_id' => 0,
            'is_guest' => 1,
            'product_json' => '[]',
            'final_price' => 100,
            'payment_type' => 'cod',
            'delivery_id' => $carrierId,
            'delivered_status' => $status,
            'shipped_date' => '2026-11-03',
            'delivery_date' => '2026-11-05',
            'store_id' => $storeId,
        ]);
    }

    /**
     * The rendered screen, proved to BE this screen.
     *
     * The caption is the signature: it is written by this view and by nothing else, so a dashboard
     * a module gate redirected to cannot satisfy it. Asserting the landed content rather than the
     * status is `CLAUDE.md` §1's rule for this codebase.
     */
    private function screenHtml(User $caller): string
    {
        $this->satisfyUpdaterGate();

        $response = $this->actingAs($caller)->get(self::URI);

        $this->assertSame(200, $response->getStatusCode(), 'premise: the screen is reachable');

        $html = (string) $response->getContent();

        $this->assertStringContainsString(
            'Carrier performance',
            $html,
            'premise: this is really the carrier report and not the dashboard a module gate would '
            . 'have redirected to'
        );

        return $html;
    }

    // ---------------------------------------------------------------------------------------------
    // tenancy, on the rendered screen
    // ---------------------------------------------------------------------------------------------

    /**
     * ANOTHER STORE'S CARRIER IS NOT ON THIS MERCHANT'S SCREEN.
     *
     * The two stores' methods have DIFFERENT names on purpose, so the assertion can tell them
     * apart; the merchant's own name is asserted present in the same breath, which is what stops
     * this passing because the table failed to render at all.
     */
    #[Test]
    public function test_another_stores_carrier_never_appears_on_the_screen(): void
    {
        [$merchant, $storeId] = $this->merchant();
        [, $otherStore] = $this->makeTenant();
        $otherStoreId = (int) $otherStore->id;

        $this->order($storeId, $this->carrier($storeId, 'Mine Express'));
        $this->order($otherStoreId, $this->carrier($otherStoreId, 'Theirs Express'));

        $html = $this->screenHtml($merchant);

        $this->assertStringContainsString('Mine Express', $html);
        $this->assertStringNotContainsString('Theirs Express', $html);
    }

    /**
     * AN ORDER CARRYING ANOTHER STORE'S `delivery_id` IS COUNTED WITHOUT NAMING THAT STORE'S METHOD.
     *
     * Nothing validates the pair when an order is written (`$order->delivery_id =
     * $requests_data['method_id'] ?? 0`), so this row really occurs. The order is the merchant's
     * and must be counted; the NAME belongs to someone else and must not be printed.
     */
    #[Test]
    public function test_a_foreign_delivery_id_is_shown_as_unknown_and_not_by_name(): void
    {
        [$merchant, $storeId] = $this->merchant();
        [, $otherStore] = $this->makeTenant();
        $otherStoreId = (int) $otherStore->id;

        $foreign = $this->carrier($otherStoreId, 'Competitor Courier');
        $this->order($storeId, $foreign);

        $html = $this->screenHtml($merchant);

        $this->assertStringNotContainsString('Competitor Courier', $html);
        $this->assertStringContainsString('Unknown carrier', $html);
    }

    /**
     * THE PLATFORM OPERATOR WITH NO STORE CHOSEN READS AN EMPTY REPORT, NOT STORE 1'S.
     *
     * `getCurrentStore()` answers a literal `1` for an operator with no `current_store`, and store
     * 1 is a real merchant's store — so the naive handler shows one merchant's carriers to the
     * operator and calls it a platform view. `OperatorStoreSelection::reportStoreId()` answers
     * `NO_STORE` instead, which matches no row.
     *
     * The premise is the whole case: the first store created in this test IS store 1, and it has
     * orders, so an empty screen is a refusal rather than an empty database.
     */
    #[Test]
    public function test_an_operator_with_no_store_selected_is_shown_nothing(): void
    {
        [$merchant, $storeId] = $this->merchant();
        $this->order($storeId, $this->carrier($storeId, 'Mine Express'));

        $this->assertSame(1, $storeId, 'premise: the first store really is store 1');
        $this->assertStringContainsString('Mine Express', $this->screenHtml($merchant), 'premise: the data is visible to its owner');

        $operator = $this->makePlatformAdmin();
        $this->assertEmpty($operator->current_store, 'premise: the operator has chosen no store');

        $html = $this->screenHtml($operator->fresh());

        $this->assertStringNotContainsString('Mine Express', $html);
        $this->assertStringContainsString('No orders to report on yet', $html);
    }

    // ---------------------------------------------------------------------------------------------
    // what the screen says
    // ---------------------------------------------------------------------------------------------

    /**
     * THE MISSING METRIC IS STATED ON THE SCREEN.
     *
     * This requirement asks for carrier performance "from actual data", and the metric a merchant
     * looks for first — an on-time rate — cannot be computed because no expected delivery date is
     * recorded anywhere. A screen that simply omitted it would read as complete. The sentence is
     * part of the deliverable, so it is asserted like any other behaviour.
     */
    #[Test]
    public function test_the_screen_says_why_there_is_no_on_time_figure(): void
    {
        [$merchant, $storeId] = $this->merchant();
        $this->order($storeId, $this->carrier($storeId, 'Mine Express'));

        $this->assertStringContainsString(
            'no expected delivery date is recorded',
            $this->screenHtml($merchant)
        );
    }

    /**
     * AN AVERAGE IS PRINTED WITH THE SAMPLE IT WAS TAKEN OVER.
     *
     * "4 days" over one order and over four hundred are different claims. The cancelled order in
     * this fixture has no shipped or delivery date at all, so the sample is deliberately smaller
     * than the order count and the screen has to say so.
     */
    #[Test]
    public function test_an_average_is_shown_with_its_sample_size(): void
    {
        [$merchant, $storeId] = $this->merchant();
        $carrier = $this->carrier($storeId, 'Mine Express');

        $this->order($storeId, $carrier);
        $cancelled = $this->order($storeId, $carrier, 2);
        $cancelled->timestamps = false;
        $cancelled->forceFill(['shipped_date' => null, 'delivery_date' => null])->save();

        $html = $this->screenHtml($merchant);

        $this->assertStringContainsString('Average days to ship', $html);
        /* `over 1 order`, singular, and the singular is the half worth asserting: the string is a
           `trans_choice` so that Arabic can carry its six plural forms (ar.json spells them
           out with explicit ranges, as the order-attention strings already do), and a
           two-form English key would still read "1 orders" if the choice were dropped. */
        $this->assertStringContainsString('over 1 order', $html, 'the sample, not the order count');
    }

    /**
     * THE SCREEN RENDERS IN ARABIC, AND THE LOCALE COMES FROM THE PRODUCT'S OWN PATH.
     *
     * `app()->setLocale()` in a test body is overwritten by `SetLocate`, which resolves the locale
     * from the session, then the cookie, then `users.language` — so the merchant's own column is
     * what a real Arabic merchant has and what this case sets.
     */
    #[Test]
    public function test_the_screen_renders_in_arabic(): void
    {
        [$merchant, $storeId] = $this->merchant();
        $this->order($storeId, $this->carrier($storeId, 'Mine Express'));

        $merchant->language = 'ar';
        $merchant->save();

        $this->satisfyUpdaterGate();
        $response = $this->actingAs($merchant->fresh())->get(self::URI);
        $html = (string) $response->getContent();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('أداء شركات التوصيل', $html, 'the card title in Arabic');
        $this->assertStringContainsString('lang="ar"', $html);
        $this->assertStringNotContainsString('Carrier performance', $html, 'no English fallback left on the screen');
    }
}
