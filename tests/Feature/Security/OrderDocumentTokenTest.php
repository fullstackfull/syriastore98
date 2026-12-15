<?php

namespace Tests\Feature\Security;

use App\Models\AddOnManager;
use App\Services\Orders\OrderDocumentToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * `P01-LEDGER-ORD-09` — THE EMAILED ORDER-DOCUMENT CREDENTIAL.
 * =================================================================================================
 *
 * The ledger row records three open items on this credential: *"no expiring per-order token"*,
 * *"Guest emailed links are broken (a disclosed behaviour regression)"*, and *"Owner decides the
 * document-token lifetime"*. The lifetime is decided at 30 days (see `config/order_documents.php`), and
 * this file is the token's behaviour and the guard's use of it.
 *
 * WHY THE GUARD'S DOOR IS DRIVEN THROUGH `/shippinglabel/{id}` AND NOT `{storeSlug}/order/{id}`:
 * the latter's handler needs a resolved storefront theme, so a 200 from it would be measuring the
 * theme stack rather than the guard. `shippinglabel/{id?}/{template?}/{color?}` is in the same
 * `TARGETS` table against the same `orders` table, so it exercises the identical decision — which
 * is the point, since the credential is spent in `handle()` before any handler runs. The existing
 * `OrderDocumentAccessTest` drives the same uri for the same reason.
 *
 * AND THE REFUSALS ARE KEYED ON 403, NOT ON "NOT 200". `CLAUDE.md`: a 302 from a handler's own
 * "not found" branch and a 302 from a gate are the same status and opposite facts. `deny()` here
 * is an `abort(403)`, so 403 means the guard spoke.
 */
class OrderDocumentTokenTest extends SecurityTestCase
{
    use RefreshDatabase;

    /**
     * THE GUARDED URI IS ONLY REACHABLE WITH THE ADDON LOADED, AND WITHOUT THIS THE WHOLE FILE
     * MEASURED NOTHING. `/shippinglabel/{id}` is declared by the `AutomaticOrderPrinting` module,
     * so with the `add_on_managers` row absent every request 404s -- and a 404 satisfied every
     * `assertForbidden`-shaped expectation I had written as "not 200". Measured: 12 failed on the
     * 404, and the one case asserting `!== 403` PASSED on it, which is `CLAUDE.md`'s "a test that
     * passes for the wrong reason" exactly. Copied from `OrderDocumentAccessTest::enableAddon()`,
     * which is the same route for the same reason.
     */
    private function enableAddon(): void
    {
        AddOnManager::create([
            'module' => 'AutomaticOrderPrinting',
            'name' => 'Automatic Order Printing',
            'monthly_price' => 0,
            'yearly_price' => 0,
            'is_enable' => 1,
            'package_name' => 'automatic-order-printing',
        ]);

        Cache::flush();

        $provider = new \App\Providers\PackageServiceProvider($this->app);
        $loadAddons = new \ReflectionMethod($provider, 'loadAddons');
        $loadAddons->setAccessible(true);
        $loadAddons->invoke($provider, ['AutomaticOrderPrinting']);
    }

    private function guardedUri(int $orderId): string
    {
        return '/shippinglabel/' . Crypt::encrypt($orderId);
    }

    /** The order, with the module route loaded so the guard is really reached. */
    private function reachableOrder(): \App\Models\Order
    {
        $this->enableAddon();
        $merchant = $this->makeMerchant();

        return $this->makeOrder($this->makeStore($merchant));
    }

    public function test_an_anonymous_caller_with_no_credential_is_still_refused(): void
    {
        $order = $this->reachableOrder();

        $this->get($this->guardedUri((int) $order->id))->assertForbidden();
    }

    public function test_an_anonymous_caller_holding_the_orders_own_credential_is_admitted(): void
    {
        $order = $this->reachableOrder();

        $uri = $this->guardedUri((int) $order->id) . '?' . OrderDocumentToken::PARAMETER
            . '=' . urlencode(OrderDocumentToken::mint('orders', (int) $order->id));

        // NOT assertOk: the handler behind this uri is the merchant label renderer and may answer
        // any number of ways. What is under test is that the GUARD let the request through, so the
        // assertion is on its refusal and nothing else.
        $this->assertNotSame(403, $this->get($uri)->getStatusCode(), 'The guard refused a caller holding this order\'s own credential.');
    }

    public function test_a_credential_minted_for_another_order_does_not_open_this_one(): void
    {
        $this->enableAddon();
        $store = $this->makeStore($this->makeMerchant());
        $mine = $this->makeOrder($store);
        $theirs = $this->makeOrder($store);

        $uri = $this->guardedUri((int) $theirs->id) . '?' . OrderDocumentToken::PARAMETER
            . '=' . urlencode(OrderDocumentToken::mint('orders', (int) $mine->id));

        $this->get($uri)->assertForbidden();
    }

    public function test_a_credential_minted_for_another_table_does_not_open_an_order(): void
    {
        $order = $this->reachableOrder();

        $uri = $this->guardedUri((int) $order->id) . '?' . OrderDocumentToken::PARAMETER
            . '=' . urlencode(OrderDocumentToken::mint('auction_product_orders', (int) $order->id));

        $this->get($uri)->assertForbidden();
    }

    public function test_an_expired_credential_is_refused(): void
    {
        $order = $this->reachableOrder();

        // Minted, then time moved past its expiry. `mint()`'s shortest honest lifetime is one day,
        // so the clock is moved rather than the lifetime being forced to zero -- which would be
        // testing a value `days()` refuses to produce.
        $token = OrderDocumentToken::mint('orders', (int) $order->id, 1);

        $this->travel(2)->days();

        $this->get($this->guardedUri((int) $order->id) . '?' . OrderDocumentToken::PARAMETER . '=' . urlencode($token))
            ->assertForbidden();
    }

    /**
     * THE SIGNATURE IS NOT FORGEABLE FROM THE REPOSITORY, which is the whole reason this class
     * exists rather than a `Crypt`/`URL::signedRoute` credential: `APP_KEY` is in git history, so
     * anything keyed on it is mintable by anyone holding a clone.
     */
    public function test_a_token_signed_with_the_app_key_is_refused(): void
    {
        $order = $this->reachableOrder();

        $expiry = now()->getTimestamp() + 86400;
        $forged = rtrim(strtr(base64_encode(
            $expiry . ':' . hash_hmac('sha256', 'orders|' . $order->id . '|' . $expiry, (string) config('app.key'))
        ), '+/', '-_'), '=');

        $this->get($this->guardedUri((int) $order->id) . '?' . OrderDocumentToken::PARAMETER . '=' . urlencode($forged))
            ->assertForbidden();
    }

    /** @return array<string, array{0: string}> */
    public static function malformedCredentials(): array
    {
        return [
            'empty' => [''],
            'not base64url' => ['!!!!'],
            'one part' => [self::b64('12345')],
            'three parts' => [self::b64('1:2:3')],
            'non numeric expiry' => [self::b64('soon:' . str_repeat('a', 64))],
            'empty signature' => [self::b64((string) (time() + 864000) . ':')],
        ];
    }

    private static function b64(string $plain): string
    {
        return rtrim(strtr(base64_encode($plain), '+/', '-_'), '=');
    }

    /**
     * @dataProvider malformedCredentials
     */
    public function test_a_malformed_credential_fails_closed(string $token): void
    {
        $order = $this->reachableOrder();

        $this->assertFalse(
            OrderDocumentToken::admits('orders', (int) $order->id, $token),
            'A malformed credential was admitted.'
        );

        $uri = $this->guardedUri((int) $order->id)
            . ($token === '' ? '' : '?' . OrderDocumentToken::PARAMETER . '=' . urlencode($token));

        $this->get($uri)->assertForbidden();
    }

    /**
     * THE SECRET IS NOT `APP_KEY` AND IS NOT DERIVED FROM IT. Asserted directly, because the one
     * way this whole repair can be silently undone is a later "simplification" to the app key.
     */
    public function test_the_signing_secret_is_generated_and_is_not_the_app_key(): void
    {
        $order = $this->reachableOrder();

        $this->assertSame(
            0,
            (int) DB::table('settings')->where('name', OrderDocumentToken::SECRET_SETTING)->count(),
            'Premise: the secret row exists before anything minted.'
        );

        OrderDocumentToken::mint('orders', (int) $order->id);

        $rows = DB::table('settings')->where('name', OrderDocumentToken::SECRET_SETTING)->get();

        $this->assertCount(1, $rows, 'Minting did not store exactly one platform secret.');
        $this->assertNull($rows[0]->store_id, 'The secret is a PLATFORM secret: a per-store key would not verify across slugs.');
        $this->assertNotSame((string) config('app.key'), (string) $rows[0]->value, 'The secret IS the published app key.');
        $this->assertSame(64, strlen((string) $rows[0]->value), '32 random bytes, hex encoded.');
    }

    /** A second mint reuses the stored secret, so a link does not stop verifying on the next request. */
    public function test_a_second_mint_reuses_the_stored_secret(): void
    {
        $order = $this->reachableOrder();

        $first = OrderDocumentToken::mint('orders', (int) $order->id);
        OrderDocumentToken::mint('orders', (int) $order->id);

        $this->assertSame(
            1,
            (int) DB::table('settings')->where('name', OrderDocumentToken::SECRET_SETTING)->count(),
            'A second secret was generated, so the first link would stop verifying.'
        );
        $this->assertTrue(OrderDocumentToken::admits('orders', (int) $order->id, $first), 'The first credential stopped verifying.');
    }

    /** The environment's key wins, which is the production-correct configuration. */
    public function test_an_environment_secret_is_used_and_nothing_is_stored(): void
    {
        config(['order_documents.secret' => 'a-secret-from-the-environment']);

        $order = $this->reachableOrder();

        $token = OrderDocumentToken::mint('orders', (int) $order->id);

        $this->assertSame(
            0,
            (int) DB::table('settings')->where('name', OrderDocumentToken::SECRET_SETTING)->count(),
            'A secret was stored although the environment named one.'
        );
        $this->assertTrue(OrderDocumentToken::admits('orders', (int) $order->id, $token));

        // And a token minted under one secret does not verify under another.
        config(['order_documents.secret' => 'a-different-secret']);
        $this->assertFalse(OrderDocumentToken::admits('orders', (int) $order->id, $token));
    }

    public function test_the_decided_lifetime_is_thirty_days_and_is_configurable(): void
    {
        $this->assertSame(30, OrderDocumentToken::days(), 'The decided default lifetime is 30 days.');

        config(['order_documents.days' => 7]);
        $this->assertSame(7, OrderDocumentToken::days(), 'The configured lifetime is not read.');

        // A nonsense configuration falls back rather than minting a token that never expires or
        // expires immediately.
        foreach ([0, -1, 'soon', null] as $nonsense) {
            config(['order_documents.days' => $nonsense]);
            $this->assertSame(30, OrderDocumentToken::days(), 'A nonsense lifetime was honoured.');
        }
    }

    public function test_append_to_preserves_an_existing_query_string(): void
    {
        $order = $this->reachableOrder();

        $this->assertStringContainsString(
            '?a=1&' . OrderDocumentToken::PARAMETER . '=',
            OrderDocumentToken::appendTo('https://example.test/x?a=1', 'orders', (int) $order->id)
        );
        $this->assertStringContainsString(
            '?' . OrderDocumentToken::PARAMETER . '=',
            OrderDocumentToken::appendTo('https://example.test/x', 'orders', (int) $order->id)
        );
    }

    /**
     * THE CREDENTIAL DOES NOT OPEN THE MERCHANT SURFACE THAT CARRIES NO ORDER. `invoice_preview`
     * is a `TARGETS` entry whose table is null, so there is nothing for a per-order credential to
     * be bound to; it must stay a `web`-user door.
     */
    public function test_the_credential_does_not_open_the_invoice_preview(): void
    {
        $order = $this->reachableOrder();

        $token = OrderDocumentToken::mint('orders', (int) $order->id);

        $this->get('/invoices/preview/template1/blue?' . OrderDocumentToken::PARAMETER . '=' . urlencode($token))
            ->assertForbidden();
    }

    // =============================================================================================
    //  THE CUSTOMER-VISIBLE HALF: the link `order_track` hands to a caller who has PROVED control
    // =============================================================================================

    /**
     * THE REGRESSION THIS ROW RECORDS, END TO END, AND IT IS THE REASON ANY OF THIS EXISTS.
     *
     * `HomeController::order_track()` is `P1-ORD-08`'s gate: a caller must supply the order NUMBER
     * and the e-mail the order was PLACED with, compared `hash_equals` against
     * `order_billing_details`. It then shows them a `{slug}/order/<ciphertext>` link -- which
     * `OrderDocumentAccessGuard` refuses, because a guest order's `customer_id` is 0 and nobody
     * owns it. So the page offered a dead link to the one caller who had earned it.
     *
     * DRIVEN BY CALLING THE METHOD, for the reason `UnscopedCustomerEmailLookupTest` gives for the
     * same handler: the view it returns needs a storefront theme to render, so an HTTP request
     * would measure the theme stack. The url is read out of the view's data and the credential in
     * it is then put to the GUARD, which is the only thing that decides whether the link works.
     */
    public function test_the_tracked_order_link_carries_a_credential_the_guard_admits(): void
    {
        $this->enableAddon();
        $store = $this->makeStore($this->makeMerchant());
        $order = $this->makeOrder($store, ['product_order_id' => 'TRK-0042', 'customer_id' => 0]);

        DB::table('order_billing_details')->insert([
            'order_id' => $order->id,
            'email' => 'guest@example.test',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $view = app(\App\Http\Controllers\HomeController::class)->order_track(
            \Illuminate\Http\Request::create('/' . $store->slug . '/order-track', 'POST', [
                'order_number' => 'TRK-0042',
                'email' => 'guest@example.test',
            ]),
            $store->slug
        );

        $data = method_exists($view, 'getData') ? $view->getData() : [];

        $this->assertNotNull($data['order'] ?? null, 'Premise: the proof did not resolve the order, so no link is measured.');
        $url = (string) ($data['url'] ?? '');
        $this->assertStringContainsString(OrderDocumentToken::PARAMETER . '=', $url, 'The tracked-order link carries no credential.');

        // THE CREDENTIAL IS PUT TO THE GUARD, not merely inspected: a link with a parameter the
        // guard rejects is the same dead link in a longer form.
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertNotSame(
            403,
            $this->get($this->guardedUri((int) $order->id) . '?' . OrderDocumentToken::PARAMETER . '=' . urlencode($query[OrderDocumentToken::PARAMETER]))->getStatusCode(),
            'The guard refuses the credential order_track just handed a caller who proved control of the order.'
        );
    }

    /**
     * AND THE WRONG E-MAIL GETS NO CREDENTIAL. Without this the case above would pass on a handler
     * that minted a token for every caller, which is a worse defect than the one being fixed.
     */
    public function test_a_caller_who_fails_the_proof_is_handed_no_credential(): void
    {
        $store = $this->makeStore($this->makeMerchant());
        $order = $this->makeOrder($store, ['product_order_id' => 'TRK-0043', 'customer_id' => 0]);

        DB::table('order_billing_details')->insert([
            'order_id' => $order->id,
            'email' => 'guest@example.test',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $view = app(\App\Http\Controllers\HomeController::class)->order_track(
            \Illuminate\Http\Request::create('/' . $store->slug . '/order-track', 'POST', [
                'order_number' => 'TRK-0043',
                'email' => 'not-the-buyer@example.test',
            ]),
            $store->slug
        );

        $data = method_exists($view, 'getData') ? $view->getData() : [];

        $this->assertNull($data['order'] ?? null, 'The wrong e-mail resolved the order.');
        $this->assertSame('', (string) ($data['url'] ?? ''), 'A caller who failed the proof was handed a url.');
    }

    /**
     * THE SHOPPER'S AUCTION ORDER PAGE IS NOW IN `TARGETS`, which is the second half of this row's
     * *"two consumer routes outside the guard"*. The module's own route cannot be driven here --
     * `auction_product_orders` is not in the test schema and the module's routes do not load -- so
     * the entry itself is what is pinned, exactly as `OrderDocumentAccessTest` pins `columnsFor()`
     * for the same table and for the same reason.
     */
    public function test_the_shoppers_auction_order_page_is_a_guarded_target(): void
    {
        $targets = new \ReflectionClassConstant(\App\Http\Middleware\OrderDocumentAccessGuard::class, 'TARGETS');
        $value = $targets->getValue();

        $this->assertArrayHasKey('{storeSlug}/auction-order/{id}', $value, 'The shopper auction order page is not guarded.');
        $this->assertSame(
            ['table' => 'auction_product_orders', 'param' => 'id'],
            $value['{storeSlug}/auction-order/{id}'],
            'The auction order page must be judged against the auction orders table.'
        );
    }
}
