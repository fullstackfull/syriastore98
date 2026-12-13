<?php

namespace Tests\Feature\Security;

use App\Models\Setting;
use App\Models\Store;
use App\Services\SafeRemoteFetch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\ScansPhpMethods;

/**
 * P1-SEC-57 -- the importer fetch that was JUDGED and then NOT PINNED.
 * =============================================================================================
 *
 * `WoocomCategoryController::store()` ran the merchant's stored WooCommerce base address through
 * `ImportStoreUrl::woocommerceBase()` -- which resolves the host, refuses private, loopback,
 * link-local and metadata answers, and then returns THE ORIGINAL STRING -- and handed that string
 * to `\Http::get()`. Two consequences, both measured from the source rather than argued:
 *
 *   1. the name is resolved A SECOND TIME by the HTTP client, so a DNS answer that changes between
 *      the judgement and the dial is never judged (rebinding);
 *   2. `\Http::get()` sets no redirect options, so Guzzle follows up to FIVE, and a public host the
 *      caller controls can `302` the request to `169.254.169.254` or any private address.
 *
 * That is the P01-SEC-45 shape exactly -- `SafeWebhook::allows()` judged a webhook destination and
 * handed back an unpinned string, and `OtpTransport` was written to end it. The work queue (S56,
 * "What stays OPEN") and `docs/security/P1-SEC-55-OUTBOUND-SENDER-CENSUS.md` §2 recorded this one
 * as escalated and not fixed, with the request's own properties measured.
 *
 * WHAT WAS DONE INSTEAD OF PINNING IT, and why that is the stronger answer.
 * ---------------------------------------------------------------------------------------------
 * The census's own closing instruction was: *"The `$jsonData` variable is currently unused, so the
 * import feature may be unfinished -- establish that first, because if nothing consumes the
 * response the honest fix may be to remove the request."* Established, five ways:
 *
 *   - `store()` assigned `$jsonData` and returned NOTHING, so the fetched body reached no caller,
 *     no view and no table;
 *   - `create()` in the same controller is an empty stub, so no form posts to `store`;
 *   - no Blade in `resources/views/` or `packages/workdo/` names `woocom_category.store`;
 *   - the three sibling importers' `store()` -- coupon, customer, product -- are empty stubs too,
 *     so an empty one here matches the family rather than departing from it;
 *   - the category import that the product actually ships is `index()` (the list) and `show()`
 *     (import one), both through the SDK and both behind their own permission.
 *
 * So the request was scaffolding debris whose only effect was the outbound dial. Hardening it would
 * have preserved a permission-free trigger for a request nothing consumes; removing it takes the
 * door out of the building. The handler keeps its route, because withdrawing one would change the
 * route list for a sibling-consistent no-op (`GAP-268` withdrew routes whose handlers were 500s;
 * this one answers an empty 200 before and after).
 *
 * WHAT THIS DOES NOT CLOSE, stated because a census of one site is the failure this project keeps
 * paying for. `woocommerceBase()` is read at ELEVEN other sites (index/show/edit across the four
 * `Woocom*` controllers), each of which hands the judged-but-unpinned base to the
 * `codexshaper/laravel-woocommerce` SDK. Measured in the vendored client rather than assumed:
 * `Automattic\WooCommerce\HttpClient\Options::getFollowRedirects()` defaults to FALSE and
 * `codexshaper` passes no `follow_redirects`, so `CURLOPT_FOLLOWLOCATION` is never set on that path
 * -- the redirect half of this finding does not reach those eleven. The rebinding half does, and
 * closing it needs a host-side client wrapper (the SDK is reached through static facades, so there
 * is no container binding to replace), which is a refactor of eleven paginating call sites on a
 * merchant feature and is recorded as a lead in the work queue rather than taken here.
 *
 * THE FIRST FORM OF THIS FILE PASSED ON THE UNFIXED TREE, and the reason is trap 3 of
 * `.claude/skills/store-syria-laravel-tenancy` §6 (*"a precondition was never met, so the handler
 * was never reached"*). `shop.example.test` does not resolve in this container, so
 * `SafeRemoteFetch::check()` threw, `woocommerceBase()` answered null, and the handler took its own
 * refusal limb and redirected BEFORE the fetch -- `Http::assertNothingSent()` then held whether or
 * not anything had been removed. Measured, not reasoned: the same case with a resolver installed
 * recorded one request to `shop.example.test/wp-json/wc/v3/products/categories`. Every case below
 * therefore pins a base address this server MAY dial and asserts that as a premise, so the quiet is
 * the absence of the fetch and never the address check answering first.
 */
class ImportStoreUrlPinnedFetchTest extends SecurityTestCase
{
    use RefreshDatabase;
    use ScansPhpMethods;

    protected function tearDown(): void
    {
        SafeRemoteFetch::resolveUsing(null);

        parent::tearDown();
    }

    /**
     * The stored base address, written the way the settings form writes it (one row per store),
     * AND a resolver that makes it dialable, which is the premise the whole file rests on.
     */
    private function storedDialableBase(Store $store, string $url = 'https://shop.example.test'): void
    {
        Setting::create([
            'name' => 'woocommerce_store_url',
            'value' => $url,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);

        // a public answer, so woocommerceBase() returns the address instead of null
        SafeRemoteFetch::resolveUsing(fn () => ['93.184.216.34']);

        $this->assertNotNull(
            \App\Services\ImportStoreUrl::woocommerceBase($url),
            'premise: the address check ACCEPTS this base, so it is not what stops the request'
        );
    }

    /**
     * THE PREMISE. The door is reachable, and by a principal holding no WooCommerce permission at
     * all -- which is why the dial mattered. `store()` carries no `isAbleTo()` check of any kind
     * (its siblings `index`, `show` and `edit` each carry one), so `['auth','xss','setlocate',
     * 'verified']` is the whole gate.
     *
     * Keyed on the handler's OWN answer rather than on a status alone: an empty 200 body is what a
     * handler returning nothing produces, where every refusal on this surface is a 302.
     */
    public function test_the_category_import_door_is_reachable_by_a_verified_account_with_no_permission(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->storedDialableBase($store);

        Http::fake();

        $response = $this->actingAs($merchant)->post('/woocom_category');

        $this->assertNotSame(404, $response->status(), 'the route is gone, so nothing below measures the handler');
        $this->assertNotSame(405, $response->status(), 'the verb is not routed, so nothing below measures the handler');
        $this->assertSame(200, $response->status(), 'a refusal on this surface is a 302; 200 is the handler answering');
        $this->assertSame('', $response->getContent(), 'the handler returns nothing, which is what makes the dial its only effect');
    }

    /**
     * THE FIX. The same request, from the same principal, makes no outbound request at all.
     *
     * `Http::fake()` records every request Laravel's client issues -- which is the exact client the
     * removed `\Http::get()` used -- so `assertNothingSent()` is a measurement of this handler and
     * not of a double. Reverting the fix turns this red with one recorded request to
     * `shop.example.test/wp-json/wc/v3/products/categories`.
     */
    public function test_the_category_import_door_issues_no_outbound_request(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->storedDialableBase($store);

        Http::fake();

        $this->actingAs($merchant)->post('/woocom_category');

        Http::assertNothingSent();
    }

    /**
     * THE HANDLER ITSELF HOLDS NO REQUEST OF ANY KIND, so the dial cannot come back under another
     * spelling. Keyed on the METHOD (CLAUDE.md §3: cite the symbol, not the line) and read from a
     * comment-stripped body, so prose about the removed fetch cannot satisfy or break it.
     *
     * The safe set is enumerated rather than the dangerous one: the body may contain NOTHING but
     * the statements listed, which is what makes an unthought-of spelling a failure by default.
     */
    public function test_the_category_import_handler_contains_no_outbound_call(): void
    {
        $methods = collect($this->methodsIn('app/Http/Controllers/WoocomCategoryController.php'))
            ->where('name', 'store');

        $this->assertCount(1, $methods, 'WoocomCategoryController::store() was not found -- the census is vacuous');

        $body = $methods->first()['body'];

        // every token that issues, or builds, an outbound request in this codebase
        foreach ([
            'Http::',
            'curl_',
            'file_get_contents',
            'fopen',
            'SafeWebhook',
            'SafeRemoteFetch',
            'WooCategory',
            'ImportStoreUrl',
            'woocommerce.store_url',
        ] as $token) {
            $this->assertStringNotContainsString(
                $token,
                $body,
                "WoocomCategoryController::store() names {$token}: the removed fetch has come back"
            );
        }
    }
}
