<?php

namespace Tests\Feature\Merchant;

use App\Http\Controllers\OrderRefundController;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P2.5-C-01` / `P05-17` — `/refund-request/{id}` RENDERS, IN ALL FOUR COMBINATIONS.
 * =================================================================================================
 *
 * **AND THE FIRST THING IN THIS FILE IS A CORRECTION OF MY OWN CLAIM.** `OrderScreenIconBadgeTest`
 * and the commit that introduced it said *"nothing in the suite renders `order/refund_details` over
 * HTTP -- every reference to it in `tests/` is a source census"*. That was wrong, and it was wrong
 * because of how I looked: I grepped `tests/` for the VIEW NAME. `RefundSettlementCarriesTheTaxTest`
 * drives the real route (`GET /refund-request/{Crypt::encrypt($order->id)}`) and asserts 200 on it,
 * and it names the view only inside a comment. **A census keyed on the name of the thing rendered
 * cannot see a test that renders it by ROUTE** -- the same shape as `CLAUDE.md` §3's route-coverage
 * gate that reported 13 undriven routes where there were zero, because two harnesses did not spell
 * the path the way the gate expected. The honest version of the original sentence was *"no test
 * renders it in four combinations, and none of them looks at the badges"*, which is what this file
 * closes.
 *
 * WHY IT IS WORTH CLOSING ANYWAY. A screen whose only coverage is a source census can render blank
 * at HTTP 200 while every assertion passes -- measured twice in this project, and
 * `OrderRefundController::show()` is a sharper case than most: it wraps its whole body in `try {}`
 * and answers a 302 with *"Something Went wrong."* on any throwable, so a fixture missing one row
 * produces a redirect that cannot be told from a refusal. Hence the per-leg premise: 200 first,
 * then the direction, then the scheme, then the content.
 *
 * THE FIXTURE GOES THROUGH THE REAL DOORS, which is the expensive choice and the right one here. A
 * hand-inserted `order_refunds` row would be shorter, and it is exactly how this test could pass
 * against a page with empty regions: `show()` resolves every returned line to a `Product`, reads
 * `product_refund_id` as JSON, and the view's boxes are `@if`-gated on figures the storefront
 * writes. So the shopper requests the return through `/{slug}/order-refund-request/{order}` and an
 * operator accepts it through `updateRefundStatus()`, as the merchant's own workflow does.
 *
 * WHAT THIS DOES NOT CLAIM: no pixel, no capture, no contrast. The tile colours come from tokens
 * through a stylesheet this harness does not execute; the arithmetic is in
 * `OrderScreenIconBadgeTest` and nobody has looked at this screen in a browser.
 */
class RefundDetailsScreenRendersTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** @return array{0: User, 1: Store, 2: Order} */
    private function refundUnderReview(): array
    {
        [$merchant, $store] = $this->makeTenant();

        $this->grantPermission($merchant, 'Manage Order');
        $this->grantPermission($merchant, 'Manage Order Refund Request');

        $merchant->current_store = $store->id;
        $merchant->plan_id = $this->planWithShipping()->id;
        $merchant->save();

        /* The store has to offer a shipping deduction before the screen draws that box at all. */
        DB::table('order_refund_settings')->insert([
            'name' => 'shiping_deduct', 'is_active' => 1, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->catalogue($store);

        $shopper = Customer::forceCreate([
            'first_name' => 'Shop', 'last_name' => 'Per',
            'email' => 'shopper' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'store_id' => $store->id, 'status' => 1,
            'billable_id' => $store->created_by, 'billable_type' => User::class,
        ]);

        /*
         * `payment_type` IS NAMED AND IS NOT `cod`, and the reason is recorded rather than
         * inherited: `SecurityTestCase::makeOrder()` defaults to cash on delivery, whose
         * collection nobody has recorded writes an UNPAID financial row, and the refund ceiling
         * since `J39-b` is `store_order_financials.paid_amount`. On a `cod` fixture every figure
         * on this screen would be the shipping line alone and the boxes this test asserts are
         * present would be gated off. `'pos'` is a settled off-gateway sale -- the vocabulary
         * `RefundSettlementCarriesTheTaxTest` established for exactly this.
         */
        $order = $this->makeOrder($store, [
            'product_order_id' => 'REFDET-' . strtoupper($this->uniqueFixtureRef()),
            'customer_id' => $shopper->id,
            'is_guest' => 0,
            'delivered_status' => 1,
            'payment_status' => 'Paid',
            'payment_type' => 'pos',
            'product_price' => 500, 'delivery_price' => 20, 'tax_price' => 20,
            'coupon_price' => 0, 'final_price' => 540,
            'product_json' => json_encode([
                ['product_id' => 501, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 3, 'final_price' => 300],
                ['product_id' => 502, 'name' => 'Beta', 'variant_id' => 0, 'qty' => 2, 'final_price' => 200],
            ]),
        ]);

        /* ---- the shopper asks, through the storefront door ---- */
        $this->actingAs($shopper, 'customers')
            ->post('/' . $store->slug . '/order-refund-request/' . $order->id, [
                'order_id' => $order->id,
                'product_refund_id' => [501, 502],
                'quantity' => [3, 2],
                'return_price' => ['P', 'P'],
                'product_sub_total' => 500,
                'refund_reason' => 'Other',
                'custom_refund_reason' => 'x',
            ])->assertStatus(302);

        $refundId = (int) DB::table('order_refunds')->where('order_id', $order->id)->max('id');

        $this->assertGreaterThan(0, $refundId,
            'premise: the storefront did not record a refund, so the screen below has nothing to '
            . 'show and `show()` would redirect with "Something Went wrong."');

        /* ---- and an operator accepts it, because a `Processing` refund renders a different page ---- */
        $operator = $this->makePlatformAdmin([
            'current_store' => $store->id,
            'plan_id' => $this->planWithShipping()->id,
        ]);

        $this->actingAs($operator, 'web');

        $accepted = (new OrderRefundController())->updateRefundStatus(
            Request::create('/', 'POST', ['refund_id' => $refundId]));

        $this->assertSame(200, $accepted->status(),
            'premise: the refund must reach `Accept`. ' . $accepted->getContent());

        return [$merchant->fresh(), $store, $order];
    }

    private function planWithShipping(): Plan
    {
        $id = DB::table('plans')->insertGetId([
            'name' => 'Shipping plan ' . $this->uniqueFixtureRef(),
            'price' => 0,
            'duration' => 'Lifetime',
            /* Both NOT NULL with no default. */
            'themes' => json_encode(['stylique']),
            'storage_limit' => '1000',
            'shipping_method' => 'on',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return Plan::findOrFail($id);
    }

    /** `show()` resolves every returned line to a `Product`, so the rows have to exist. */
    private function catalogue(Store $store): void
    {
        foreach ([501 => 'Alpha', 502 => 'Beta'] as $id => $name) {
            if (DB::table('products')->where('id', $id)->exists()) {
                continue;
            }

            DB::table('products')->insert([
                'id' => $id, 'name' => $name,
                'slug' => strtolower($name) . '-' . $this->uniqueFixtureRef(),
                'product_stock' => 10, 'variant_product' => 0, 'track_stock' => 1,
                'store_id' => $store->id, 'created_by' => $store->created_by,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function setDarkLayout(User $principal, bool $dark): void
    {
        Setting::query()
            ->where('name', 'cust_darklayout')
            ->where('created_by', $principal->creatorId())
            ->delete();

        if ($dark) {
            Setting::forceCreate([
                'name' => 'cust_darklayout', 'value' => 'on',
                'created_by' => $principal->creatorId(),
                'store_id' => $principal->current_store,
            ]);
        }

        Cache::forget('admin_details');
        (new Setting)->flushCache();
    }

    /* --------------------------------------------------------------------------------------- */

    #[Test]
    public function test_the_refund_screen_renders_its_glyph_tiles_in_both_directions_and_schemes(): void
    {
        [$merchant, , $order] = $this->refundUnderReview();

        $encrypted = Crypt::encrypt($order->id);

        foreach ([['en', false], ['en', true], ['ar', false], ['ar', true]] as [$language, $dark]) {
            $leg = $language . '/' . ($dark ? 'dark' : 'light');

            /* BOTH, and the session alone is not enough: `SetLocate::handle()` reads
               `Session::get('LANGUAGE')` only inside `if (file_exists(storage_path()
               . "/installed"))`, so with no install marker the request falls back to the user's
               own column. Measured on the sibling order-detail harness, where the session-only
               version rendered `lang="en" dir="ltr"` on the Arabic leg. */
            $merchant->language = $language;
            $merchant->save();

            $this->setDarkLayout($merchant, $dark);

            $response = $this->actingAs($merchant->fresh(), 'web')
                ->withSession(['LANGUAGE' => $language])
                ->get('/refund-request/' . $encrypted);

            /* THE FIRST PREMISE IS THE STATUS, AND ON THIS HANDLER IT IS NOT CEREMONY.
               `show()` wraps its whole body in `try {}` and answers 302 + "Something Went wrong."
               on any throwable, so a fixture that is one row short produces a redirect that reads
               exactly like a refusal. */
            $this->assertSame(200, $response->getStatusCode(), sprintf(
                'premise: /refund-request answered %d on the %s leg. If it is a 302, read the '
                . '`error` flash: "Permission denied." is the refund-permission gate and '
                . '"Something Went wrong." is the catch-all around a broken fixture.',
                $response->getStatusCode(), $leg));

            $html = (string) preg_replace('~<script\b[^>]*>.*?</script>~is', '',
                (string) $response->getContent());

            $this->assertStringContainsString($language === 'ar' ? 'dir="rtl"' : 'dir="ltr"', $html,
                "premise: the {$leg} leg did not render in that direction");

            if ($dark) {
                $this->assertStringContainsString('data-ss-theme="dark"', $html,
                    "premise: the {$leg} leg carries no dark scope, so every token the screen "
                    . 'reads resolves to its light value and this is the light leg twice.');
            } else {
                $this->assertStringNotContainsString('data-ss-theme="dark"', $html,
                    "premise: the {$leg} leg carries the dark scope, so it is not the light leg.");
            }

            $this->assertStringContainsString('store-syria-ds.css', $html,
                "premise: the design system stylesheet is not linked on the {$leg} leg.");

            /* ---- THE SCREEN IS NOT BLANK. The reason this file exists: a source census cannot
                   tell a rendered region from a region gated off by a missing fixture row. ---- */
            foreach (['Shipping Information', 'Billing Information', 'Order Refund Information'] as $heading) {
                $this->assertStringContainsString(e(__($heading)), $html, sprintf(
                    '%s: the "%s" region is not on the page. The glyph tiles this case is about '
                    . 'open two of these three regions, so their absence means the assertions '
                    . 'below would be measuring an empty document at HTTP 200.', $leg, $heading));
            }

            if ($language === 'ar') {
                $this->assertNotSame('Shipping Information', __('Shipping Information'),
                    'premise: the Arabic leg has no translation for a heading this case asserts, '
                    . 'so `__()` returned the key and the two legs are the same page.');
            }

            /* ---- and the tiles, on the rendered element ---- */
            foreach (['ss-iconbadge--info', 'ss-iconbadge--danger'] as $variant) {
                $this->assertStringContainsString($variant, $html, sprintf(
                    '%s: the %s tile is not on the rendered page. `OrderScreenIconBadgeTest` '
                    . 'asserts the markup is written; this is the case that asserts it is reached.',
                    $leg, $variant));
            }

            $this->assertSame(2, preg_match_all(
                '~<div class="ss-iconbadge ss-iconbadge--(?:info|danger)" aria-hidden="true">~', $html),
                $leg . ': the two tiles did not both render hidden from assistive technology.');

            $this->assertSame(0, preg_match_all(
                '~\b(?:fill|stroke)\s*=\s*"[^"]*!important[^"]*"~i', $html),
                $leg . ': a rendered SVG paint attribute carries `!important`, which voids it -- '
                . 'that element then inherits `fill: none` from its `<svg>` root and paints '
                . 'nothing at all.');
        }
    }
}
