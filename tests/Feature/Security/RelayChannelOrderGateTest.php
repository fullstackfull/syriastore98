<?php

namespace Tests\Feature\Security;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\Product;
use App\Support\Commerce\RelayChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/**
 * GAP-389 — THE RELAY CHECKOUT TOOK A PAID ORDER FOR A CHANNEL THE STORE HAD NEVER ENABLED.
 * =================================================================================================
 *
 * THREE DOORS, ONE ROOT CAUSE. `payment_type` decides whether an order is born `Paid`
 * (`PaymentVerificationService::OFFLINE_PAYMENT_TYPES`) and therefore whether the merchant's
 * wallet is credited at once (`OrderFinancialService::createForOrder()`), and NOT ONE of these
 * order writers asked whether the store offers the channel that value names:
 *
 *   DOOR 1  `PaymentController::whatsapp()`   — `POST {storeSlug?}/telegram` and `/whatsapp`.
 *           Anonymous. No session state required: `$requests_data` falls back to
 *           `$request->all()`, so the body supplied `payment_type`.
 *   DOOR 2  `Api\ApiController::ordersave()`  — `POST api/{slug}/order-save`. Authenticated as a
 *           genuine shopper of the store, whose `payment_type` rule is a bare `required`.
 *   DOOR 3  `PaymentController::getProductStatus()` — `Route::any('{storeSlug?}/get-payment-status')`.
 *           Anonymous, with NO principal on any guard: the shopper's own relay checkout, stored by
 *           the SERVER at initiation, is what names the channel. This is the generic storefront
 *           gateway return — `store.payment.status`, named 48 times in `PaymentService` as a
 *           `return_url`, `cancel_url` or `callback_url` — and the one return handler
 *           `GuardsGatewayReturn::stateBelongsToAnotherRail()` exempts outright
 *           (`MULTI_RAIL_RETURN`), on the stated grounds that *"its own control is the
 *           `payment_type` switch inside it"*. That switch has arms for `PhonePe`, `toyyibpay`,
 *           `Tap` and `benefit` and none for either relay spelling, so there was no control at all.
 *           **Measured on the tree that had already closed doors 1 and 2** — which is why the owner
 *           held the whole merge until all three were closed.
 *
 * THE GATE ALREADY EXISTED IN FIRST-PARTY CODE, ON THE ADJACENT ROUTE IN THE SAME CONTROLLER.
 * `PaymentController::getWhatsappUrl()` (the `get-massage` route) reads
 * `is_telegram_enabled` / `is_whatsapp_enabled` for the route's own store and `abort(403)`s when it
 * is not `on`. Comment-stripped, `whatsapp()` contained ZERO occurrences of either flag name — so
 * this was an omission rather than a design choice, and the remedy is that same read.
 *
 * ------------------------------------------------------------------------------------------------
 * PRE-EXISTING, AND MEASURED IN BOTH DIRECTIONS RATHER THAN INFERRED.
 * ------------------------------------------------------------------------------------------------
 * `routes/customer.php` points BOTH relay uris at one handler, so the `whatsapp` spelling already
 * behaved this way on the base checkout before decision `I15` was even proposed; `I15` (adding
 * `telegram` to the offline constant) only changes HOW MANY spellings reach it. The two halves are
 * driven here: a channel-mismatched post is refused whatever it spells, and an enabled store's
 * post is written exactly as before.
 *
 * ------------------------------------------------------------------------------------------------
 * WHAT IS ASSERTED, AND WHY IT IS THE WHOLE SET RATHER THAN A STATUS CODE.
 * ------------------------------------------------------------------------------------------------
 * `ApiResponser::error()` answers HTTP **200** with `{status: 0}`, and `whatsapp()`'s own success
 * payload is HTTP 200 too, so a status code cannot tell a refusal from a sale on doors 1 and 2 —
 * and on door 3 it is worse: that handler's SUCCESS is a **302**, and so are a missing stored
 * state, a cancel marker, an unfinished payment and a replayed claim. Every case therefore reads
 * the ORDER ROW, the STOCK COLUMN, `store_order_financials` and `store_wallets` together, and keys
 * the refusal on the REASON — the message only this gate produces — so a refusal from an empty
 * basket, a missing fixture row or a crash cannot be mistaken for the gate working.
 *
 * EVERY MONEY ASSERTION READS A RAW `DB::table()` ROW. `Order` and `Product` are `Cachable` and the
 * suite runs under `CACHE_STORE=array`, so an Eloquent read can serve a pre-write instance;
 * `StoreWallet` and `StoreWalletTransaction` are not cached and are read the same way for
 * uniformity. `Order`, `Store` and `Product` carry no global scope at all, so a bare `find()` would
 * reach every tenant — every query here names the store.
 *
 * THE REFUSAL IS NOT A 401 ON EITHER DOOR, and that is a product property rather than a detail:
 * the shipped admin Flutter app force-logs-out on any 401, so a new 401 on a path a client calls is
 * a user-visible regression. Asserted explicitly.
 *
 * ------------------------------------------------------------------------------------------------
 * WHAT THIS FILE DOES NOT COVER, SAID HERE SO A READER CANNOT INFER IT DOES.
 * ------------------------------------------------------------------------------------------------
 * THREE DOORS, NOT THE WHOLE FAMILY. The owner authorised these three and said not to widen. One
 * further first-party order writer in the same checkout family still accepts a relay `payment_type`
 * for a store that never enabled the channel; it was measured, reported to the owner, and is
 * withheld from this public repository pending remediation under the same decision that keeps
 * `GAP-390` to `GAP-392` as placeholders. It does NOT reach the money end state these three did.
 * **A green run of this file is not evidence that the family is closed** — see the `GAP-389` row of
 * `docs/development/MASTER-PLAN-GAP-REGISTER.md` and
 * `docs/security/P01-SECURITY-WORK-QUEUE.md`, which also carries the census of what WAS read.
 *
 * AND THE SIBLING GATEWAY RETURNS ARE OUT OF SCOPE HERE BECAUSE AN EXISTING CONTROL ALREADY HOLDS
 * THEM, not because nobody looked: `authorizenet`, `nmi`, `khalti`, `easebuzz`, `paiementpro` and
 * `cinetpay` each pass their OWN rail label to `storedCheckoutState()`, and `GAP-284`'s
 * `stateBelongsToAnotherRail()` refuses a state stamped for a different rail — which a relay
 * checkout always is. Driven on three of the six (302, no order, no stock movement, no wallet row)
 * and recorded in the work queue; `CrossRailCheckoutAdoptionTest` ratchets the general property.
 *
 * @see \App\Support\Commerce\RelayChannel
 * @see \App\Http\Controllers\PaymentController::whatsapp()
 * @see \App\Http\Controllers\PaymentController::getProductStatus()
 * @see \App\Http\Controllers\PaymentController::getWhatsappUrl()
 * @see \App\Http\Controllers\Api\ApiController::ordersave()
 * @see \App\Rules\StoreOffersRelayChannel
 */
class RelayChannelOrderGateTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const OPENING_STOCK = 50;
    private const UNIT_PRICE = 100.00;

    // =============================================================================================
    //  PREMISES. Each one is a fact a case below depends on, asserted rather than assumed.
    // =============================================================================================

    /**
     * ONE HANDLER, TWO URIS — keyed on `getActionName()`, not on a uri word or a `Route::post`
     * line, because a census keyed on spelling has missed the live defect four times here.
     *
     * The route NAME is load-bearing for the fix: the channel is resolved from the matched route,
     * never from the body, so if either name moved the gate would stop being able to tell the two
     * channels apart.
     */
    public function test_premise_exactly_two_named_routes_reach_the_relay_order_writer(): void
    {
        $found = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (str_contains($route->getActionName(), 'PaymentController@whatsapp')) {
                $found[$route->getName()] = $route->uri();
            }
        }

        $this->assertSame(
            ['user.telegram' => '{storeSlug?}/telegram', 'user.whatsapp' => '{storeSlug?}/whatsapp'],
            $found,
            'the relay order writer is no longer reached by exactly these two NAMED routes. The '
            . 'gate resolves the channel from Route::currentRouteName(), so a renamed, added or '
            . 'unnamed route pointing here would arrive with no channel — which the gate refuses, '
            . 'but which also means this file is no longer measuring the live surface.'
        );
    }

    /** And the names the gate maps really are those two. Measured, not read off the route file. */
    public function test_premise_the_channel_resolver_maps_those_two_route_names_and_nothing_else(): void
    {
        $this->assertSame('telegram', RelayChannel::forRouteName('user.telegram'));
        $this->assertSame('whatsapp', RelayChannel::forRouteName('user.whatsapp'));
        $this->assertNull(RelayChannel::forRouteName('payment.process'));
        $this->assertNull(RelayChannel::forRouteName(null),
            'a request with no matched route must resolve no channel, so the gate fails closed');
    }

    /**
     * THE STORE UNDER TEST OFFERS NEITHER CHANNEL, and nothing supplies a default.
     *
     * Without this the refusal cases could be passing because the fixture happened to be enabled
     * all along, and `Utility::Setting()`'s default map does carry `is_cod_enabled => 'on'` and
     * `is_bank_transfer_enabled => 'on'` — so "a flag with no row reads as off" is a fact about
     * these two names specifically and is checked rather than generalised.
     */
    public function test_premise_a_fresh_store_offers_neither_relay_channel(): void
    {
        [, $store] = $this->relayTenant();

        foreach (['is_telegram_enabled', 'is_whatsapp_enabled'] as $flag) {
            $this->assertNotSame('on', \App\Models\Utility::GetValueByName($flag, $store->id),
                $flag . ' now defaults to on for a store with no row, so every refusal case in '
                . 'this file would be measuring an enabled store');
        }

        $this->assertFalse(RelayChannel::isEnabledFor('whatsapp', $store->id));
        $this->assertFalse(RelayChannel::isEnabledFor('telegram', $store->id));
    }

    // =============================================================================================
    //  DOOR 1 — THE ANONYMOUS RELAY WRITER
    // =============================================================================================

    /**
     * THE FINDING. Anonymous, no session state, no channel flag: the `/telegram` uri accepted a
     * body spelling `whatsapp` and wrote a PAID order that credited the merchant's wallet.
     *
     * The posted spelling is `whatsapp` on purpose. It is the spelling that is in
     * `OFFLINE_PAYMENT_TYPES` on this branch's base, so it is the one that reaches `Paid` WITHOUT
     * decision `I15` — which is what makes the finding pre-existing rather than introduced by it.
     */
    public function test_the_telegram_uri_refuses_a_body_naming_the_other_channel(): void
    {
        [, $store] = $this->relayTenant();
        $product = $this->productIn($store);
        $cookie = $this->guestCart($store, $product);

        $response = $this->postRelay($store, 'telegram', $cookie, 'whatsapp');

        $this->assertRelayRefusal($response, RelayChannel::CHANNEL_REFUSAL);
        $this->assertNothingWasSold($store, $product);
    }

    /** The mirror image, so the gate is not simply hard-coded against one direction. */
    public function test_the_whatsapp_uri_refuses_a_body_naming_the_other_channel(): void
    {
        [, $store] = $this->relayTenant();
        $product = $this->productIn($store);
        $cookie = $this->guestCart($store, $product);

        /* The flag IS on, so the only thing that can refuse this is the channel match. */
        $this->enableChannel($store, 'whatsapp');

        $response = $this->postRelay($store, 'whatsapp', $cookie, 'telegram');

        $this->assertRelayRefusal($response, RelayChannel::CHANNEL_REFUSAL);
        $this->assertNothingWasSold($store, $product);
    }

    /**
     * AND A `payment_type` THAT IS NOT A RELAY CHANNEL AT ALL IS REFUSED HERE TOO.
     *
     * `cod` is the sharpest case available: it is a live, shipped method that every store offers
     * by default (`Utility::Setting()`'s `is_cod_enabled => 'on'`), and it has its own state
     * machine and its own writer. Reaching the relay writer with it would record a cash-on-delivery
     * sale through a channel nobody arranged.
     */
    public function test_the_relay_writer_refuses_a_payment_type_that_is_not_its_channel(): void
    {
        [, $store] = $this->relayTenant();
        $product = $this->productIn($store);
        $cookie = $this->guestCart($store, $product);

        $this->enableChannel($store, 'whatsapp');

        $response = $this->postRelay($store, 'whatsapp', $cookie, 'cod');

        $this->assertRelayRefusal($response, RelayChannel::CHANNEL_REFUSAL);
        $this->assertNothingWasSold($store, $product);
    }

    /**
     * THE SECOND ADDITION, ON ITS OWN. Channel and body agree; the store has simply never switched
     * the channel on. This is the business rule the owner approved, and it is the limb that
     * `getWhatsappUrl()` already had.
     */
    public function test_a_store_that_never_enabled_the_channel_takes_no_relay_order(): void
    {
        [, $store] = $this->relayTenant();
        $product = $this->productIn($store);
        $cookie = $this->guestCart($store, $product);

        $response = $this->postRelay($store, 'whatsapp', $cookie, 'whatsapp');

        $this->assertRelayRefusal($response, RelayChannel::DISABLED_REFUSAL);
        $this->assertNothingWasSold($store, $product);
    }

    /**
     * AND A VALUE THAT IS NOT THE LITERAL `on` IS NOT ENABLED.
     *
     * `getWhatsappUrl()` tests `!== 'on'`, and the settings writer stores whatever the toggle
     * posts, so `off`, `1`, `true` and the empty string all exist in the wild. A gate written as
     * `!empty($flag)` would admit three of those.
     */
    public function test_a_channel_flag_that_is_not_on_is_not_enabled(): void
    {
        [, $store] = $this->relayTenant();
        $product = $this->productIn($store);
        $cookie = $this->guestCart($store, $product);

        $this->enableChannel($store, 'whatsapp', 'off');

        $response = $this->postRelay($store, 'whatsapp', $cookie, 'whatsapp');

        $this->assertRelayRefusal($response, RelayChannel::DISABLED_REFUSAL);
        $this->assertNothingWasSold($store, $product);

        /* And `1` is not `on` either — the same column, a different falsehood. */
        DB::table('settings')->where('store_id', $store->id)
            ->where('name', 'is_whatsapp_enabled')->update(['value' => '1']);
        Cache::flush();

        $again = $this->postRelay($store, 'whatsapp', $this->guestCart($store, $product), 'whatsapp');

        $this->assertRelayRefusal($again, RelayChannel::DISABLED_REFUSAL);
        $this->assertNothingWasSold($store, $product);
    }

    // =============================================================================================
    //  DOOR 1 — THE ACCEPTANCE CONDITION: AN ENABLED STORE SEES NO CHANGE AT ALL
    // =============================================================================================

    /**
     * THE CONTROL, AND THE OWNER'S ACCEPTANCE CONDITION IN ONE CASE. A store that HAS switched
     * WhatsApp on takes exactly the order it took before, with the same figures end to end: the
     * order row, the stock column, the order's financial record and the merchant's wallet.
     *
     * Without this every refusal above is also what a broken fixture produces.
     */
    public function test_an_enabled_store_still_takes_a_whatsapp_relay_order_with_the_same_figures(): void
    {
        [, $store] = $this->relayTenant();
        $product = $this->productIn($store);
        $cookie = $this->guestCart($store, $product);

        $this->enableChannel($store, 'whatsapp');

        $response = $this->postRelay($store, 'whatsapp', $cookie, 'whatsapp');

        $this->assertSame(200, $response->getStatusCode());

        $order = DB::table('orders')->where('store_id', $store->id)->first();

        $this->assertNotNull($order,
            'an enabled store stopped taking relay orders, which is the one outcome the owner '
            . 'excluded. Body: ' . substr((string) $response->getContent(), 0, 400));
        $this->assertSame('whatsapp', (string) $order->payment_type);
        $this->assertSame('Paid', (string) $order->payment_status,
            'the enabled store\'s relay order is no longer born Paid. That figure is '
            . 'OFFLINE_PAYMENT_TYPES\' and is ratcheted elsewhere; it is read here only to show '
            . 'that the gate changed nothing for a store that offers the channel.');
        $this->assertEquals(self::UNIT_PRICE, (float) $order->final_price);

        $this->assertSame(self::OPENING_STOCK - 1, $this->stockOf($product),
            'the enabled store\'s order took no stock, so this control is not a complete sale');

        $financial = DB::table('store_order_financials')
            ->where('store_id', $store->id)->where('order_id', $order->id)->first();

        $this->assertNotNull($financial, 'no financial record was written for the enabled sale');
        $this->assertEquals(self::UNIT_PRICE, (float) $financial->paid_amount);

        $this->assertEquals(self::UNIT_PRICE, $this->walletBalanceOf($store));
        $this->assertSame(1, $this->orderPaidCreditsOf($store),
            'the enabled store was not credited exactly once for its relay order');
    }

    /**
     * AND THE OTHER CHANNEL, ENABLED, STILL REACHES THE WRITER.
     *
     * The order's `payment_status` is DELIBERATELY NOT asserted here. On this branch's base
     * `telegram` is absent from `OFFLINE_PAYMENT_TYPES`, so it is `Pending`; decision `I15` moves
     * that figure, and `TelegramOrderPaymentStatusTest` already ratchets it in both directions.
     * Restating it here would make this file fail for `I15`'s reason rather than its own.
     */
    public function test_an_enabled_store_still_takes_a_telegram_relay_order(): void
    {
        [, $store] = $this->relayTenant();
        $product = $this->productIn($store);
        $cookie = $this->guestCart($store, $product);

        $this->enableChannel($store, 'telegram');

        $response = $this->postRelay($store, 'telegram', $cookie, 'telegram');

        $order = DB::table('orders')->where('store_id', $store->id)->first();

        $this->assertNotNull($order,
            'an enabled store stopped taking Telegram relay orders. Body: '
            . substr((string) $response->getContent(), 0, 400));
        $this->assertSame('telegram', (string) $order->payment_type);
        $this->assertSame(self::OPENING_STOCK - 1, $this->stockOf($product));
    }

    /**
     * THE SHIPPED JOURNEY, WITH THE SERVER'S OWN STORED STATE AND THE VIEW'S OWN BODY.
     *
     * This is the acceptance condition in its strongest available form, because nothing about it is
     * hand-built. The guest posts the real checkout to `payment.process`;
     * `PaymentService::processWhatsapp()` writes `request_data` itself from that request (so
     * `payment_type` is the SERVER's, not a fixture's) and renders
     * `resources/views/payment/whatsapp.blade.php`; and the second post carries exactly what that
     * view's AJAX sends — `type`, `order_id`, `wts_number` and NO `payment_type` at all.
     *
     * That last detail is why this case exists. The live caller does not send `payment_type`, so a
     * gate that read the field from the BODY rather than from the state the handler already uses
     * would refuse every real relay checkout while passing every synthesised one. The intermediate
     * page's own render is not asserted — the view reads `$data['cartlist']` out of
     * `$request->all()`, which the checkout post does not carry — but `Session::put()` runs before
     * `view()`, so the state under test is the real one either way.
     */
    public function test_the_shipped_relay_journey_still_completes_with_the_servers_own_state(): void
    {
        [, $store] = $this->relayTenant();
        $product = $this->productIn($store);
        $cookie = $this->guestCart($store, $product);

        $this->enableChannel($store, 'whatsapp');

        $this->withCookie('cart', $cookie)->post('/' . $store->slug . '/process-order', [
            'slug' => $store->slug,
            'payment_type' => 'whatsapp',
            'wts_number' => '123456789',
            'billing_info' => $this->billing(),
        ]);

        $state = session('request_data');

        $this->assertIsArray($state,
            'premise: the checkout stored no state, so the second post below would be driving the '
            . 'request_data fallback rather than the shipped journey');
        $this->assertSame('whatsapp', $state['payment_type'] ?? null,
            'premise: the SERVER did not store whatsapp as the payment type, so this case is not '
            . 'measuring the real relay journey');

        /* Exactly what payment/whatsapp.blade.php posts: no `payment_type`, no `billing_info`. */
        $response = $this->withCookie('cart', $cookie)
            ->post('/' . $store->slug . '/whatsapp', [
                'type' => 'whatsapp',
                'order_id' => '1',
                'wts_number' => '123456789',
            ]);

        $order = DB::table('orders')->where('store_id', $store->id)->first();

        $this->assertNotNull($order,
            'the shipped relay journey no longer completes for a store that offers the channel. '
            . 'Body: ' . substr((string) $response->getContent(), 0, 400));
        $this->assertSame('whatsapp', (string) $order->payment_type);
        $this->assertEquals(self::UNIT_PRICE, $this->walletBalanceOf($store));
    }

    /**
     * THE FLAG IS READ FOR ONE NAMED STORE, AND AN EMPTY ID READS NOTHING.
     *
     * Measured mechanism, not a hypothetical: `Utility::GetValueByName()` applies its
     * `where('store_id', …)` ONLY when the id is non-empty, so an empty id plucks EVERY store's
     * settings into one map and a neighbouring tenant's `is_whatsapp_enabled => on` would answer
     * for everybody. `RelayChannel::isEnabledFor()` refuses an empty id before asking, which is
     * what keeps that from being reachable.
     */
    public function test_an_empty_store_id_is_not_enabled_even_when_another_store_has_the_channel_on(): void
    {
        [, $enabled] = $this->relayTenant();
        $this->enableChannel($enabled, 'whatsapp');

        $this->assertTrue(RelayChannel::isEnabledFor('whatsapp', $enabled->id), 'premise');

        /* The unpredicated read, shown to be the hazard it is guarded against. */
        $this->assertSame('on', \App\Models\Utility::GetValueByName('is_whatsapp_enabled', ''),
            'premise: an empty store id no longer answers from every store\'s settings, so the '
            . 'guard below is protecting against something that has changed');

        foreach (['', 0, null] as $emptyId) {
            $this->assertFalse(RelayChannel::isEnabledFor('whatsapp', $emptyId),
                'an empty store id resolved another tenant\'s channel flag');
        }
    }

    /**
     * ONE STORE'S FLAG IS NOT ANOTHER'S. The flag is read for the store the ROUTE names, so a
     * merchant who enables WhatsApp cannot open the channel on a neighbouring tenant — which is
     * the shape of the four defects this codebase has recorded from a tenant predicate built out
     * of caller-supplied input.
     */
    public function test_one_stores_enabled_channel_does_not_open_anothers(): void
    {
        [, $enabled] = $this->relayTenant();
        [, $neighbour] = $this->relayTenant();

        $this->enableChannel($enabled, 'whatsapp');

        $product = $this->productIn($neighbour);
        $cookie = $this->guestCart($neighbour, $product);

        /* Posting the enabled store's id and slug in the body as well, which the gate must ignore. */
        $response = $this->postRelay($neighbour, 'whatsapp', $cookie, 'whatsapp', [
            'store_id' => $enabled->id,
            'slug' => $enabled->slug,
        ]);

        $this->assertRelayRefusal($response, RelayChannel::DISABLED_REFUSAL);
        $this->assertNothingWasSold($neighbour, $product);
        $this->assertSame(0, (int) DB::table('orders')->where('store_id', $enabled->id)->count(),
            'the post landed on the ENABLED store instead, so the route is not what resolves the '
            . 'store this gate reads');
    }

    // =============================================================================================
    //  DOOR 2 — THE AUTHENTICATED `order-save` SIBLING
    // =============================================================================================

    /**
     * THE FINDING ON DOOR 2. A genuine signed-in shopper OF THIS STORE — the principal
     * `resolveStoreCustomer()` admits, so nothing about authentication is in question — obtained a
     * `Paid` order by naming a channel the store does not offer.
     */
    public function test_order_save_refuses_a_relay_channel_the_store_does_not_offer(): void
    {
        [$store, $customer, $product, $shippingId] = $this->apiCheckout();

        $response = $this->postOrderSave($store, $customer, $shippingId, 'whatsapp');

        $this->assertSame(200, $response->getStatusCode(),
            'the order-save refusal must not be a 401 or a 403: the shipped Flutter app '
            . 'force-logs-out on any 401, and this handler answers every other refusal with '
            . 'HTTP 200 {status: 0}');
        $this->assertSame(0, (int) $response->json('status'));
        $this->assertStringContainsString(RelayChannel::DISABLED_REFUSAL, (string) $response->getContent(),
            'order-save refused for some other reason than the channel gate, so this case cannot '
            . 'tell the gate from a validator, a missing fixture row or a crash. Body: '
            . substr((string) $response->getContent(), 0, 400));

        $this->assertNothingWasSold($store, $product);
    }

    /** Telegram too, so door 2 is not closed against one spelling only. */
    public function test_order_save_refuses_the_other_relay_channel_as_well(): void
    {
        [$store, $customer, $product, $shippingId] = $this->apiCheckout();

        $response = $this->postOrderSave($store, $customer, $shippingId, 'telegram');

        $this->assertSame(0, (int) $response->json('status'));
        $this->assertStringContainsString(RelayChannel::DISABLED_REFUSAL, (string) $response->getContent());
        $this->assertSame(0, (int) DB::table('orders')->where('store_id', $store->id)->count());
    }

    /**
     * AND THE SAME SHOPPER'S ORDER IS TAKEN WHEN THE STORE OFFERS THE CHANNEL — the acceptance
     * condition on door 2, with the figures.
     */
    public function test_order_save_still_takes_a_relay_order_for_an_enabled_store(): void
    {
        [$store, $customer, $product, $shippingId] = $this->apiCheckout();

        $this->enableChannel($store, 'whatsapp');

        $response = $this->postOrderSave($store, $customer, $shippingId, 'whatsapp');

        $this->assertSame(1, (int) $response->json('status'),
            'order-save refused an enabled store\'s relay order. Body: '
            . substr((string) $response->getContent(), 0, 400));

        $order = DB::table('orders')->where('store_id', $store->id)->first();

        $this->assertNotNull($order);
        $this->assertSame('whatsapp', (string) $order->payment_type);
        $this->assertSame('Paid', (string) $order->payment_status);
        $this->assertEquals(self::UNIT_PRICE, $this->walletBalanceOf($store));
        $this->assertSame(1, $this->orderPaidCreditsOf($store));
    }

    /**
     * THE GATE IS NOT A WIDENING OF `order-save`'s VALIDATION, and this is the case that says so.
     *
     * A `cod` checkout on a store with no settings rows at all is the ordinary storefront journey
     * and must be untouched. Refusing it would be the failure this project names worst: a control
     * that stops a store selling.
     */
    public function test_order_save_still_takes_an_ordinary_cod_checkout(): void
    {
        [$store, $customer, $product, $shippingId] = $this->apiCheckout();

        $response = $this->postOrderSave($store, $customer, $shippingId, 'cod');

        $this->assertSame(1, (int) $response->json('status'),
            'an ordinary COD checkout was refused, so the channel gate has widened into every '
            . 'payment type. Body: ' . substr((string) $response->getContent(), 0, 400));
        $this->assertSame(1, (int) DB::table('orders')->where('store_id', $store->id)->count());
        $this->assertSame(self::OPENING_STOCK - 2, $this->stockOf($product));
    }

    // =============================================================================================
    //  DOOR 3 — THE GENERIC STOREFRONT GATEWAY RETURN, `store.payment.status`
    // =============================================================================================

    /**
     * ONE ROUTE, ONE HANDLER — keyed on `getActionName()` for the same reason as the relay premise
     * above: a census keyed on a uri word or a `Route::post` line has missed the live surface four
     * times in this repository.
     *
     * `Route::any`, so the door answers GET as well as POST. The gate is inside the handler rather
     * than on the route, so both verbs are gated by one line; `test_the_storefront_return_refuses_a
     * _relay_state_on_a_GET_as_well` drives the other verb.
     *
     * MATCHED ON THE WHOLE ACTION NAME AND NOT A SUBSTRING, because the first form of this census
     * was wrong in exactly the way §7 of the tenancy skill describes. `str_contains($action,
     * 'PaymentController@getProductStatus')` also matches
     * `PaiementProPaymentController@getProductStatus` — the sibling gateway controller's own
     * method, whose class name ENDS with the string being searched for — so the premise failed
     * naming a second route. Those siblings are real and are named in the class docblock as
     * out-of-scope by the owner's boundary; they are not this route.
     */
    public function test_premise_one_named_route_reaches_the_generic_storefront_return(): void
    {
        $found = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if ($route->getActionName() === \App\Http\Controllers\PaymentController::class . '@getProductStatus') {
                $found[$route->getName()] = $route->uri();
            }
        }

        $this->assertSame(
            ['store.payment.status' => '{storeSlug?}/get-payment-status'],
            $found,
            'the generic storefront return is no longer reached by exactly this one named route, '
            . 'so the cases below may no longer be measuring the live surface.'
        );
    }

    /**
     * THE PREMISE THAT MAKES DOOR 3 A DOOR AT ALL: this handler adopts a relay checkout's state.
     *
     * `storedCheckoutState()` refuses a state stamped for another rail (`GAP-284`) — but
     * `stateBelongsToAnotherRail()` returns false outright for `MULTI_RAIL_RETURN`, which is this
     * handler, because it is the return for roughly forty rails and cannot be bound to one stamp.
     * Its own docblock says "its own control is the `payment_type` switch inside it", and that
     * switch has no arm for either relay spelling. So a `whatsapp` checkout is adoptable here by
     * design, and nothing upstream of this handler was going to refuse it.
     */
    public function test_premise_a_relay_checkout_state_is_adoptable_by_the_multi_rail_return(): void
    {
        /* Read off the CONTROLLER, not the trait: a trait constant cannot be accessed through the
           trait's own name in PHP 8.3 ("Cannot access trait constant ... directly"), measured. */
        $this->assertSame(
            'storefront-return',
            \App\Http\Controllers\PaymentController::MULTI_RAIL_RETURN,
            'the multi-rail label this handler passes to storedCheckoutState() has changed'
        );

        [, $store] = $this->relayTenant();
        [$state] = $this->storedRelayCheckout($store, $this->productIn($store));

        $this->assertSame('whatsapp', $state['checkout_gateway'] ?? null,
            'the relay initiation no longer stamps its own rail, so the GAP-284 premise above is '
            . 'measuring nothing');
    }

    /**
     * ============================================================================================
     * THE THIRD DOOR. MEASURED ON THE TREE THAT HAD ALREADY CLOSED THE OTHER TWO.
     * ============================================================================================
     *
     * A store with ZERO channel-flag rows, and no principal on any guard. The shopper initiates a
     * real `whatsapp` checkout — `PaymentService::processWhatsapp()` stores `request_data` itself,
     * so `payment_type` is the SERVER's — and then, instead of posting the relay view's AJAX to
     * `{slug}/whatsapp` (door 1, closed), fetches `{slug}/get-payment-status`.
     *
     * BEFORE THE FIX, measured: HTTP 302 to order-complete; orders 0 → 1 with `payment_type`
     * `whatsapp`, `payment_status` `Paid` and `final_price` 100.0; product stock 50 → 49;
     * `store_order_financials` 1 row; `store_wallets.available_balance` 100; one `order_paid`
     * credit. Exactly the end state door 1 produced, through a handler that never names a channel.
     *
     * THE WHOLE SET IS ASSERTED, not the status code: this handler answers 302 on SUCCESS, so a
     * 302 proves nothing on its own, and `assertNothingWasSold()` is what separates a refusal from
     * a sale.
     */
    public function test_the_storefront_return_takes_no_relay_order_for_a_channel_the_store_never_enabled(): void
    {
        [, $store] = $this->relayTenant();
        $product = $this->productIn($store);

        [, $cookie] = $this->storedRelayCheckout($store, $product);

        $response = $this->withCookie('cart', $cookie)
            ->post('/' . $store->slug . '/get-payment-status', []);

        $this->assertStorefrontReturnRefusal($response, $store->slug);
        $this->assertNothingWasSold($store, $product);
    }

    /** The other verb on the same `Route::any`, so the gate is not a POST-only guard. */
    public function test_the_storefront_return_refuses_a_relay_state_on_a_GET_as_well(): void
    {
        [, $store] = $this->relayTenant();
        $product = $this->productIn($store);

        [, $cookie] = $this->storedRelayCheckout($store, $product);

        $response = $this->withCookie('cart', $cookie)
            ->get('/' . $store->slug . '/get-payment-status');

        $this->assertStorefrontReturnRefusal($response, $store->slug);
        $this->assertNothingWasSold($store, $product);
    }

    /** And the other channel, so door 3 is not closed against one spelling only. */
    public function test_the_storefront_return_refuses_a_telegram_relay_state_as_well(): void
    {
        [, $store] = $this->relayTenant();
        $product = $this->productIn($store);

        [, $cookie] = $this->storedRelayCheckout($store, $product, 'telegram');

        $response = $this->withCookie('cart', $cookie)
            ->post('/' . $store->slug . '/get-payment-status', []);

        $this->assertStorefrontReturnRefusal($response, $store->slug);
        $this->assertNothingWasSold($store, $product);
    }

    /**
     * AND A FLAG THAT IS NOT THE LITERAL `on` IS NOT ENABLED AT THIS DOOR EITHER.
     *
     * The same falsehoods door 1 is driven with (`off`, then `1`), because the settings writer
     * stores whatever the toggle posts and rows predate every rule. A gate written `!empty($flag)`
     * would admit both.
     */
    public function test_the_storefront_return_is_refused_when_the_flag_is_not_the_literal_on(): void
    {
        [, $store] = $this->relayTenant();
        $this->enableChannel($store, 'whatsapp', 'off');

        $product = $this->productIn($store);
        [, $cookie] = $this->storedRelayCheckout($store, $product);

        $this->assertStorefrontReturnRefusal(
            $this->withCookie('cart', $cookie)->post('/' . $store->slug . '/get-payment-status', []),
            $store->slug
        );
        $this->assertNothingWasSold($store, $product);

        DB::table('settings')->where('store_id', $store->id)
            ->where('name', 'is_whatsapp_enabled')->update(['value' => '1']);
        Cache::flush();

        $second = $this->productIn($store);
        [, $secondCookie] = $this->storedRelayCheckout($store, $second);

        $this->assertStorefrontReturnRefusal(
            $this->withCookie('cart', $secondCookie)->post('/' . $store->slug . '/get-payment-status', []),
            $store->slug
        );
        $this->assertNothingWasSold($store, $second);
    }

    /**
     * ============================================================================================
     * THE ACCEPTANCE CONDITION THAT MATTERS MOST ON THIS DOOR — AN ENABLED STORE IS UNCHANGED.
     * ============================================================================================
     *
     * This is the handler EVERY legitimate gateway return flows through: `store.payment.status` is
     * named 48 times in `app/Services/PaymentService.php` as a `return_url`, `cancel_url` or
     * `callback_url`. A gate that refused here would stop the platform selling, which is strictly
     * worse than the defect. So the complete figures are read back: the order row, the stock
     * column, the financial record, the wallet balance and the credit count.
     */
    public function test_an_enabled_store_still_completes_the_storefront_return_with_the_same_figures(): void
    {
        [, $store] = $this->relayTenant();
        $this->enableRelayChannel($store, 'whatsapp');

        $product = $this->productIn($store);
        [, $cookie] = $this->storedRelayCheckout($store, $product);

        $response = $this->withCookie('cart', $cookie)
            ->post('/' . $store->slug . '/get-payment-status', []);

        $this->assertSame(302, $response->getStatusCode(),
            'the enabled store\'s return no longer lands on a redirect. Body: '
            . substr((string) $response->getContent(), 0, 400));
        $this->assertSame(route('order.complete', $store->slug), $response->headers->get('Location'),
            'the enabled store\'s return no longer lands on order-complete, which is this '
            . 'handler\'s success. Flash: ' . var_export(session('error'), true));

        $order = DB::table('orders')->where('store_id', $store->id)->first();

        $this->assertNotNull($order, 'an enabled store stopped taking orders through the generic '
            . 'storefront return, which is the one outcome the owner excluded');
        $this->assertSame('whatsapp', (string) $order->payment_type);
        $this->assertSame('Paid', (string) $order->payment_status);
        $this->assertEquals(self::UNIT_PRICE, (float) $order->final_price);
        $this->assertSame(self::OPENING_STOCK - 1, $this->stockOf($product));

        $financial = DB::table('store_order_financials')
            ->where('store_id', $store->id)->where('order_id', $order->id)->first();

        $this->assertNotNull($financial);
        $this->assertEquals(self::UNIT_PRICE, (float) $financial->paid_amount);
        $this->assertEquals(self::UNIT_PRICE, $this->walletBalanceOf($store));
        $this->assertSame(1, $this->orderPaidCreditsOf($store));
    }

    /**
     * ============================================================================================
     * A NON-RELAY PAYMENT TYPE IS NOT TOUCHED — THE WIDER HALF OF THE SAME CONDITION.
     * ============================================================================================
     *
     * Three spellings through the identical stored state, differing in one field: `cod`, the
     * ordinary offline journey; `payu`, whose real return URL this is; and `stripe`, the most
     * common hosted gateway. None is a relay channel, none of these stores has any channel flag,
     * and each must write its order exactly as it did before. `RelayChannel::canonicalise()`
     * answers null for all three, so the gate returns before it reads any flag.
     *
     * DRIVEN FROM A REAL CHECKOUT'S STATE with `payment_type` SWAPPED, rather than a hand-built
     * array, so the only difference between this case and the refusal above is that one field.
     */
    public function test_the_storefront_return_is_untouched_for_a_non_relay_payment_type(): void
    {
        [, $store] = $this->relayTenant();
        [$template] = $this->storedRelayCheckout($store, $this->productIn($store));

        foreach (['cod', 'payu', 'stripe'] as $paymentType) {
            $product = $this->productIn($store);
            $cookie = $this->guestCart($store, $product);

            $state = $template;
            $state['payment_type'] = $paymentType;
            $state['checkout_nonce'] = 'gap389-d3-' . $paymentType . '-' . uniqid();

            $response = $this->withCookie('cart', $cookie)
                ->withSession(['request_data' => $state])
                ->post('/' . $store->slug . '/get-payment-status', []);

            $this->assertSame(route('order.complete', $store->slug), $response->headers->get('Location'),
                'a ' . $paymentType . ' return no longer completes. A gate that refuses the '
                . 'non-relay payment types would break every checkout on the platform, which is '
                . 'strictly worse than the defect. Flash: ' . var_export(session('error'), true));

            $this->assertSame(1, (int) DB::table('orders')->where('store_id', $store->id)
                ->where('payment_type', $paymentType)->count(),
                'exactly one ' . $paymentType . ' order should have been written');
            $this->assertSame(self::OPENING_STOCK - 1, $this->stockOf($product),
                'the ' . $paymentType . ' order took no stock, so this control is not a sale');
        }

        $this->assertSame(3, (int) DB::table('orders')->where('store_id', $store->id)->count(),
            'the three non-relay controls did not each write exactly one order');
    }

    /**
     * ============================================================================================
     * THE FLAG IS READ FOR THE STORE THE ORDER LANDS ON — NOT THE ROUTE'S, AND NEVER THE BODY'S.
     * ============================================================================================
     *
     * MEASURED, and it is why this gate does not reuse the `$store` the top of the handler already
     * holds. That one is `getStore($slug)` for the ROUTE's slug; the order is written against
     * `getStore($requests_data['slug'])`, re-resolved from the stored state below the claim. Those
     * can differ, because a session cookie is the browser's and the return URL is a URL:
     *
     *   initiate on store A (which offers nothing), then fetch `{B-slug}/get-payment-status`.
     *
     * Before this gate existed: the order was written to **A** (A's order count 3 → 4, B's 0), so
     * a gate reading the ROUTE's store would have asked B — which offers the channel — and written
     * A's order anyway. The route is the right authority for a handler that takes its store from
     * the route; this handler does not.
     */
    public function test_the_storefront_return_judges_the_store_the_order_lands_on_not_the_routes(): void
    {
        [, $disabled] = $this->relayTenant();
        [, $enabled] = $this->relayTenant();
        $this->enableRelayChannel($enabled, 'whatsapp');

        $this->assertTrue(RelayChannel::isEnabledFor('whatsapp', $enabled->id), 'premise');
        $this->assertFalse(RelayChannel::isEnabledFor('whatsapp', $disabled->id), 'premise');

        $product = $this->productIn($disabled);
        [, $cookie] = $this->storedRelayCheckout($disabled, $product);

        $response = $this->withCookie('cart', $cookie)
            ->post('/' . $enabled->slug . '/get-payment-status', []);

        $this->assertStorefrontReturnRefusal($response, $enabled->slug);
        $this->assertNothingWasSold($disabled, $product);
        $this->assertSame(0, (int) DB::table('orders')->where('store_id', $enabled->id)->count(),
            'the order landed on the ENABLED store instead, which would mean the handler no longer '
            . 'writes to the store its own stored state names');
    }

    /** And a `store_id` posted on the return itself chooses nothing. */
    public function test_a_store_id_posted_on_the_storefront_return_does_not_choose_the_flag(): void
    {
        [, $disabled] = $this->relayTenant();
        [, $enabled] = $this->relayTenant();
        $this->enableRelayChannel($enabled, 'whatsapp');

        $product = $this->productIn($disabled);
        [, $cookie] = $this->storedRelayCheckout($disabled, $product);

        $response = $this->withCookie('cart', $cookie)
            ->post('/' . $disabled->slug . '/get-payment-status', [
                'store_id' => $enabled->id,
                'slug' => $enabled->slug,
                'payment_type' => 'cod',
            ]);

        $this->assertStorefrontReturnRefusal($response, $disabled->slug);
        $this->assertNothingWasSold($disabled, $product);
        $this->assertSame(0, (int) DB::table('orders')->where('store_id', $enabled->id)->count());
    }

    /**
     * THE REFUSAL CONSUMES NOTHING, so a shopper refused at 10:00 completes the same checkout the
     * moment the merchant switches the channel on.
     *
     * That is a property of WHERE the gate sits — above `claimGatewayReturn()`, whose claim lasts
     * 48 hours and which nothing on this path releases, and above `Session::forget('request_data')`.
     * A gate placed below either would refuse the order AND strand the checkout, which is the
     * shape of a defect this handler has already recorded once (`F121`: "the crash is recoverable;
     * the claim is what makes it not").
     */
    public function test_a_refused_storefront_return_consumes_neither_the_state_nor_the_claim(): void
    {
        [, $store] = $this->relayTenant();
        $product = $this->productIn($store);

        [, $cookie] = $this->storedRelayCheckout($store, $product);

        $this->assertStorefrontReturnRefusal(
            $this->withCookie('cart', $cookie)->post('/' . $store->slug . '/get-payment-status', []),
            $store->slug
        );
        $this->assertNothingWasSold($store, $product);

        $this->assertIsArray(session('request_data'),
            'the refusal forgot the stored checkout, so the shopper cannot retry once the merchant '
            . 'enables the channel — and on a real gateway rail their payment would already be taken');

        $this->enableRelayChannel($store, 'whatsapp');

        $retry = $this->withCookie('cart', $cookie)
            ->post('/' . $store->slug . '/get-payment-status', []);

        $this->assertSame(route('order.complete', $store->slug), $retry->headers->get('Location'),
            'the retry was refused after the merchant enabled the channel, so the first refusal '
            . 'consumed the 48-hour gateway-return claim or the stored state. Flash: '
            . var_export(session('error'), true));
        $this->assertSame(1, (int) DB::table('orders')->where('store_id', $store->id)->count());
        $this->assertEquals(self::UNIT_PRICE, $this->walletBalanceOf($store));
    }

    // ================================================================================ assertions

    /**
     * DOOR 3's REFUSAL, KEYED ON ITS REASON — AND THE REASON IS ALL THERE IS.
     *
     * This handler answers **302 on success** (`route('order.complete', $slug)`), and the four
     * gateway-finality refusals that sit beside this gate — the cancel marker, PhonePe, toyyibpay,
     * Tap and benefit — are all 302s to `route('checkout', $slug)` as well. So neither the status
     * code nor even the destination separates this gate from its neighbours: the flashed message
     * does, and `RelayChannel::DISABLED_REFUSAL` is a constant precisely so a reworded sentence
     * cannot make this assertion vacuous.
     *
     * NOT A 401, asserted rather than implied: the shipped admin Flutter app force-logs-out on any
     * 401, so a 401 anywhere a client can reach is a user-visible regression.
     */
    private function assertStorefrontReturnRefusal($response, string $routeSlug): void
    {
        $status = $response->getStatusCode();

        $this->assertNotSame(401, $status, 'the refusal answered 401, which the shipped Flutter '
            . 'app turns into a forced logout');
        $this->assertNotSame(404, $status, 'the route does not exist, so every row assertion '
            . 'below it would hold for the wrong reason');
        $this->assertNotSame(500, $status, 'the handler crashed rather than refusing, and "the '
            . 'row did not change" holds either way');
        $this->assertSame(302, $status,
            'the refusal changed shape. Every refusal placed beside this gate answers 302 to the '
            . 'store\'s checkout page, and the caller is a browser mid-redirect from a gateway. '
            . 'Body: ' . substr((string) $response->getContent(), 0, 300));

        $this->assertSame(route('checkout', $routeSlug), $response->headers->get('Location'),
            'the refusal no longer sends the shopper back to the checkout they came from');

        $this->assertSame(RelayChannel::DISABLED_REFUSAL, session('error'),
            'the return was refused for a different reason than the gate under test — a missing '
            . 'stored state, a cancel marker, an unfinished payment and a replayed claim are all '
            . 'ALSO 302s from this handler, so without the message this case cannot tell the gate '
            . 'from a fixture fault. Flash: ' . var_export(session('error'), true));
    }

    /**
     * A REFUSAL KEYED ON ITS REASON.
     *
     * "Nothing was written" is also what an empty basket, a missing geography row and an
     * uncaught throw produce, and `$this->error()` answers HTTP 200 exactly like success — so the
     * message is the only thing that separates this gate from the dozen other refusals in the same
     * method.
     */
    private function assertRelayRefusal($response, string $reason): void
    {
        $body = (string) $response->getContent();

        $this->assertSame(200, $response->getStatusCode(),
            'the relay refusal changed status. Every other refusal in this method answers HTTP '
            . '200 with {status: 0} and the only browser caller reads `status`, so a 403 or a 401 '
            . 'here is a client-visible change. Body: ' . substr($body, 0, 400));
        $this->assertStringNotContainsString('"status":"success"', $body,
            'the relay writer answered with its success payload. Body: ' . substr($body, 0, 400));
        $this->assertStringContainsString($reason, $body,
            'the request was refused for a different reason than the gate under test, so this '
            . 'case cannot tell the gate from a fixture fault. Body: ' . substr($body, 0, 400));
    }

    /** The money and the shelf, together — a status code proves neither. */
    private function assertNothingWasSold($store, Product $product, ?int $expectedStock = null): void
    {
        $this->assertSame(0, (int) DB::table('orders')->where('store_id', $store->id)->count(),
            'an order was written for a channel the store does not offer');
        $this->assertSame($expectedStock ?? self::OPENING_STOCK, $this->stockOf($product),
            'stock moved for an order that was refused');
        $this->assertSame(0, (int) DB::table('store_order_financials')->where('store_id', $store->id)->count(),
            'a financial record was written for a refused order');
        $this->assertEquals(0.00, $this->walletBalanceOf($store),
            'the merchant was credited for an order the store never agreed to take');
        $this->assertSame(0, $this->orderPaidCreditsOf($store),
            'an order_paid wallet credit exists for a refused order');
    }

    // =================================================================================== fixture

    /** Read through the table: `Product` is `Cachable`. */
    private function stockOf(Product $product): int
    {
        return (int) DB::table('products')->where('id', $product->id)->value('product_stock');
    }

    private function walletBalanceOf($store): float
    {
        return (float) (DB::table('store_wallets')
            ->where('store_id', $store->id)->value('available_balance') ?? 0.00);
    }

    private function orderPaidCreditsOf($store): int
    {
        return (int) DB::table('store_wallet_transactions')
            ->where('store_id', $store->id)
            ->where('type', 'order_paid')
            ->where('direction', 'credit')
            ->count();
    }

    /**
     * Switch a relay channel on for a store, exactly as the merchant's payment-settings screen
     * does: a `settings` row named by `SettingController`'s own gateway table.
     */
    private function enableChannel($store, string $channel, string $value = 'on'): void
    {
        DB::table('settings')->insert([
            'name' => 'is_' . $channel . '_enabled', 'value' => $value,
            'created_by' => $store->created_by, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        /* `Setting` is `Cachable` and `Utility::Setting()` memoises; the fixture write must be
           visible to the handler's own read. */
        Cache::flush();
    }

    /** A merchant, a store, a plan and the rows the relay writer reads. */
    private function relayTenant(): array
    {
        [$merchant, $store] = $this->makeTenant();

        $planId = DB::table('plans')->insertGetId([
            'name' => 'gap389-plan-' . uniqid(), 'price' => 0, 'themes' => '[]',
            'storage_limit' => '100', 'shipping_method' => 'off',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $merchant->plan_id = $planId;
        $merchant->save();
        Cache::forget('admin_details');

        foreach (['stock_management' => 'on', 'out_of_stock_threshold' => '0', 'notification' => '[]'] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value,
                'created_by' => $merchant->id, 'store_id' => $store->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        DB::table('countries')->insertOrIgnore([
            'id' => 101, 'name' => 'Syria', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('states')->insertOrIgnore([
            'id' => 1, 'name' => 'Damascus', 'country_id' => 101,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('cities')->insertOrIgnore([
            'id' => 1, 'name' => 'Damascus', 'country_id' => 101, 'state_id' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$merchant, $store];
    }

    private function productIn($store): Product
    {
        return Product::forceCreate([
            'name' => 'gap389-' . uniqid(), 'slug' => 'gap389-' . uniqid(),
            'product_stock' => self::OPENING_STOCK, 'track_stock' => 1, 'variant_product' => 0,
            'price' => self::UNIT_PRICE, 'sale_price' => self::UNIT_PRICE,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);
    }

    /**
     * A GUEST BASKET, ONE UNIT. Every request gets its own, because an order consumes the basket
     * and a later request would then be refused `Cart is empty.` before the code under test —
     * which is how a measured door test once held whatever the policy did.
     */
    private function guestCart($store, Product $product): string
    {
        $sid = 'gap389-cookie-' . uniqid();

        Cart::forceCreate([
            'customer_id' => 0, 'product_id' => $product->id, 'variant_id' => 0,
            'qty' => 1, 'price' => self::UNIT_PRICE, 'store_id' => $store->id,
            'cookie_session_id' => $sid,
        ]);
        (new Cart)->flushCache();

        return $sid;
    }

    private function billing(): array
    {
        return [
            'firstname' => 'A', 'lastname' => 'B', 'email' => 'gap389@example.test',
            'billing_user_telephone' => '123', 'billing_address' => 'x',
            'billing_postecode' => '1', 'billing_country' => '101',
            'billing_state' => '1', 'billing_city' => '1', 'billing_company_name' => '',
            'delivery_address' => 'x', 'delivery_postcode' => '1',
            'delivery_country' => '101', 'delivery_state' => '1', 'delivery_city' => '1',
        ];
    }

    /**
     * ANONYMOUS, AND WITH NO SESSION STATE AT ALL.
     *
     * No `actingAs` on any guard and no `request_data` in the session, so `$requests_data` falls
     * back to `$request->all()` and `payment_type` is the BODY's — which is the shape the finding
     * was measured in. Driving it through the stored state instead would be testing the legitimate
     * caller's path.
     */
    private function postRelay($store, string $channel, string $cookie, string $paymentType, array $extra = [])
    {
        return $this->withCookie('cart', $cookie)
            ->post('/' . $store->slug . '/' . $channel, array_merge([
                'wts_number' => '123456789',
                'payment_type' => $paymentType,
                'billing_info' => $this->billing(),
            ], $extra));
    }

    /**
     * A REAL RELAY CHECKOUT, STORED BY THE SERVER — the state door 3 is driven with.
     *
     * Nothing about it is hand-built, which is the point: the guest posts the actual checkout to
     * `payment.process`, `PaymentService::processWhatsapp()` / `processTelegram()` writes
     * `request_data` from that request itself, and the three fields the gate depends on are
     * asserted as PREMISES rather than assumed. A fixture that hand-wrote `payment_type` would
     * prove the gate reads a fixture; this proves it reads the server's own record of what the
     * shopper chose.
     *
     * THE BASKET SURVIVES INITIATION. Both relay arms only store the state and render a view, so
     * the same cookie is still a live basket for the return below — which is what makes the
     * refusal cases meaningful: without it every later request would be refused `Cart is empty.`
     * before the code under test, which is how a measured door test once held whatever the policy
     * did.
     *
     * @return array{0: array<string, mixed>, 1: string}  the stored state, and the cart cookie
     */
    private function storedRelayCheckout($store, Product $product, string $channel = 'whatsapp'): array
    {
        $cookie = $this->guestCart($store, $product);

        $this->withCookie('cart', $cookie)->post('/' . $store->slug . '/process-order', [
            'slug' => $store->slug,
            'payment_type' => $channel,
            'wts_number' => '123456789',
            'billing_info' => $this->billing(),
        ]);

        $state = session('request_data');

        $this->assertIsArray($state,
            'premise: the relay initiation stored no checkout state, so the return below would be '
            . 'refused by gatewayReturnRefusal() before the gate under test ever ran');
        $this->assertSame($channel, $state['payment_type'] ?? null,
            'premise: the SERVER did not store ' . $channel . ' as the payment type, so door 3 is '
            . 'not being driven with a relay checkout at all');
        $this->assertSame($store->slug, $state['slug'] ?? null,
            'premise: the stored state does not name this store, and the order is written against '
            . 'the store THIS field resolves — so the gate would be judging a different store '
            . 'than the one the cases below read their figures from');

        return [$state, $cookie];
    }

    private function postOrderSave($store, Customer $customer, int $shippingId, string $paymentType)
    {
        return $this->withHeaders([
            'Authorization' => 'Bearer ' . $customer->createToken('gap389')->plainTextToken,
        ])->postJson('/api/' . $store->slug . '/order-save', [
            'customer_id' => $customer->id,
            'billing_info' => [
                'firstname' => 'A', 'lastname' => 'B', 'email' => 'gap389api@example.test',
                'billing_user_telephone' => '555111222',
                'billing_address' => 'Street', 'billing_postecode' => '11111',
                'billing_country' => 'Testland', 'billing_state' => 'Teststate',
                'billing_city' => 'Testcity', 'billing_company_name' => '',
                'delivery_address' => 'Street', 'delivery_postcode' => '11111',
                'delivery_country' => 'Testland', 'delivery_state' => 'Teststate',
                'delivery_city' => 'Testcity',
            ],
            'payment_type' => $paymentType,
            'delivery_id' => $shippingId,
            'method_id' => $shippingId,
        ]);
    }

    /**
     * The authenticated storefront checkout: a store, a shopper of that store, a two-unit basket
     * and a shipping row. Shaped after `StorefrontOrderIntakeIdempotencyTest::checkout()` so the
     * two files cannot drift into different ideas of what an `order-save` journey needs.
     *
     * @return array{0: \App\Models\Store, 1: Customer, 2: Product, 3: int}
     */
    private function apiCheckout(): array
    {
        [, $store] = $this->relayTenant();

        $shippingId = (int) DB::table('shippings')->insertGetId([
            'name' => 'standard', 'slug' => 'standard-' . uniqid(),
            'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $customer = Customer::forceCreate([
            'first_name' => 'GAP389', 'last_name' => 'Shopper',
            'email' => 'gap389-' . uniqid() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('not-a-real-password'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);

        $product = Product::forceCreate([
            'name' => 'gap389api-' . uniqid(), 'slug' => 'gap389api-' . uniqid(),
            'product_stock' => self::OPENING_STOCK, 'track_stock' => 1, 'variant_product' => 0,
            'price' => 50.00, 'sale_price' => 50.00,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);

        Cart::forceCreate([
            'customer_id' => $customer->id, 'product_id' => $product->id, 'variant_id' => 0,
            'qty' => 2, 'price' => 100.00, 'store_id' => $store->id,
        ]);
        (new Cart)->flushCache();

        return [$store, $customer, $product, $shippingId];
    }
}
