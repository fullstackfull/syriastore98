<?php

namespace Tests\Feature\Storefront;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use App\Services\Commerce\ProductBundleDefinitions;
use App\Support\Commerce\BundleRefusalMessages;
use App\Support\Commerce\CartBundleSelection;
use App\Support\Commerce\GuestBasketIdentity;
use App\Support\Commerce\SaleAvailability;
use App\Support\Commerce\ProductBundle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `J62` / `PRD-005` CLAUSE (ii) — THE WHOLE SHOPPER JOURNEY, DRIVEN.
 * =================================================================================================
 *
 * The owner directive, verbatim: *"Immediately complete the remaining PRD-005 functionality,
 * including the shopper-facing flexible selector and its actual checkout integration. Use the
 * existing ProductBundle architecture and refusalForSelection contract, including storefront
 * themes, cart behaviour, pricing, inventory and order integration."*
 *
 * `ShopperBundleSelectionContractTest` is the pure half — the document, the sentence map, the two
 * source ratchets. This file drives the real product page, the real doors and the real basket.
 *
 * -------------------------------------------------------------------------------------------------
 * HOW THESE CASES AVOID PASSING FOR THE WRONG REASON — the seventeen, as they apply here
 * -------------------------------------------------------------------------------------------------
 *
 * 1. **EVERY PAGE READ CARRIES A PREMISE.** `assertSame(200, …)` is not enough on this storefront:
 *    a followed redirect is also a page and the WorkDo layouts `@yield`, so a 200 with an empty
 *    content area is indistinguishable from the screen by status code alone. {@see detailHtml()}
 *    asserts the product's own name is printed before anything is read off the page.
 *
 * 2. **EVERY ROW ASSERTION IS RAW.** `Cart` IS in `config/tenancy.php`'s `scoped_models`, so a
 *    plain `Cart::where(...)` in a test answers against whichever tenant happens to be resolved
 *    rather than against the table — `CLAUDE.md` records a cart test that reported a store-B row
 *    deleted while the raw table still held it. Every count and every value below goes through
 *    `DB::table('carts')`.
 *
 * 3. **EVERY REFUSAL IS ASSERTED BY ITS REASON.** The directive requires one sentence per refusal
 *    constant, so each hostile case asserts the flash equals `BundleRefusalMessages::forReason()`
 *    for the reason it is a case FOR — not merely that something was refused. A mutant that
 *    changed WHICH rule refuses rather than whether is invisible to a test asking only "whether"
 *    (`ProductBundle::refusalForSelection()`'s own docblock).
 *
 * 4. **EVERY NEGATIVE CASE HAS A POSITIVE CONTROL.** A door that refused everything would satisfy
 *    all six refusal cases, so {@see assertRefused()} is paired with
 *    {@see assertTheSameFixtureAccepts()}, which drives a valid selection against the same fixture
 *    and asserts rows appear.
 *
 * 5. **A SHOPPER SIGNED IN WITH `actingAs($customer, 'customers')` IS NOT A PRODUCTION SHOPPER.**
 *    It also calls `shouldUse('customers')`, so `auth()->user()` — the DEFAULT guard, which
 *    `getCurrentStore()` and `StoreScope::resolveTenant()` read — becomes the Customer and a tenant
 *    resolves for a shopper that never resolves in production. {@see asAShopper()} puts the default
 *    guard back and asserts it is empty, which is `PlatformUploaderDoorsTest::asAShopper()`'s rule.
 *
 * 6. **THE STORE UNDER TEST IS NOT STORE 1 AND ITS ID IS NOT ITS OWNER'S.** The same file's
 *    `aStoreWhoseIdIsNobodyElses()` rule: with store 1 owned by user 1, "the route's store",
 *    "store 1" and "its owner's id" are ONE number and four wrong-store mutants survive. The
 *    fixture builds two throwaway stores first.
 *
 * 7. **THE COLUMN'S ABSENCE IS DRIVEN RATHER THAN DESCRIBED.** One case DROPS
 *    `carts.bundle_selection` and drives the page, the add door and the basket read, because that
 *    is the shape a production storefront has until an owner authorises the migration — and a
 *    mocked `Schema` would be a test of the mock.
 */
class ShopperBundleSelectorTest extends TestCase
{
    use RefreshDatabase;

    private Store $storeA;

    private Store $storeB;

    private Product $parent;

    private Product $mug;

    private Product $tin;

    private Product $pot;

    /**
     * THE GUEST'S BASKET IDENTIFIER, HELD BY THE TEST AND SENT ON EVERY REQUEST.
     *
     * MEASURED, and it is why five cases first read as product defects: the Laravel test client
     * does NOT carry a response's cookies into the next request, and `StartSession` with no cookie
     * mints a NEW session id per request — so `GuestBasketIdentity::forRequest()`'s fallback
     * answered a different identifier for the POST that wrote the lines and the GET that read them,
     * and a removal keyed on the principal's own rows therefore matched nothing. A production
     * browser does carry it (the add door re-queues it through `Cookie::queue()`), so a test that
     * does not send it is testing the client rather than the feature.
     *
     * Shaped to satisfy `GuestBasketIdentity::isUsable()` — 20-64 of `[A-Za-z0-9_-]` — because an
     * identifier of the wrong shape is refused by `Cart::forGuestCookie()` by MATCHING NOTHING
     * (P1-SEC-23 / P1-SEC-24), which would read exactly like an empty basket.
     */
    private string $guestCookie;

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * TWO THROWAWAY TENANTS FIRST, so neither store under test has id 1 and neither store's id
         * equals its owner's — see trap 6 on the class.
         */
        $this->makeTenant('sb-burn-one', 'en');
        $this->makeTenant('sb-burn-two', 'en');

        [, $this->storeA] = $this->makeTenant('sb-store-a', 'en');
        [, $this->storeB] = $this->makeTenant('sb-store-b', 'ar');

        $this->parent = $this->product($this->storeA, 'Tea set');
        $this->mug = $this->product($this->storeA, 'Blue mug');
        $this->tin = $this->product($this->storeA, 'Tea tin');
        $this->pot = $this->product($this->storeA, 'Clay pot');

        $this->guestCookie = 'bundlebasket' . bin2hex(random_bytes(10));

        $this->assertTrue(
            GuestBasketIdentity::isUsable($this->guestCookie),
            'premise: the test\'s own guest identifier is of a shape the basket refuses'
        );

        CartBundleSelection::forget();

        $this->assertTrue(CartBundleSelection::available(), sprintf(
            'premise: carts.%s is absent, so every case in this file would be measuring the '
            . 'production-shaped arm rather than the feature',
            CartBundleSelection::COLUMN
        ));
    }

    // ---------------------------------------------------------------------------------------------
    // fixture
    // ---------------------------------------------------------------------------------------------

    /** @return array{0: User, 1: Store} */
    private function makeTenant(string $slug, string $language): array
    {
        $merchant = User::forceCreate([
            'name' => 'Merchant ' . $slug,
            'email' => $slug . '@example.test',
            'password' => bcrypt('x'),
            'type' => 'admin',
            'created_by' => 1,
            'email_verified_at' => now(),
        ]);

        $store = Store::forceCreate([
            'name' => 'Store ' . $slug,
            'email' => 'store-' . $slug . '@example.test',
            'slug' => $slug,
            'theme_id' => 'stylique',
            'created_by' => $merchant->id,
            'is_active' => 1,
            'default_language' => $language,
        ]);

        $merchant->current_store = $store->id;
        $merchant->save();

        return [$merchant->fresh(), $store];
    }

    private function product(Store $store, string $name, array $overrides = []): Product
    {
        $category = Category::firstOrCreate(
            ['slug' => 'sb-cat-' . $store->slug, 'store_id' => $store->id],
            ['name' => 'Kitchen ' . $store->slug, 'status' => 1]
        );

        return Product::forceCreate(array_merge([
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name) . '-' . $store->id,
            'price' => 100.00,
            'product_stock' => 9,
            'track_stock' => 0,
            'variant_product' => 0,
            'status' => 1,
            'stock_status' => 'in_stock',
            'category_id' => $category->id,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ], $overrides));
    }

    /**
     * THE STORE COUNTS STOCK — a `settings` row, because that is where the flag really lives.
     *
     * `SaleAvailability::storeCountsStock()` reads `settings` (`store_id` + `name` =
     * `stock_management`), NOT a column on `stores`: this test first set `$store->stock_management`
     * and SQLite answered *"no such column"*. `PaymentController::assertCartAvailable()` returns
     * early unless the flag is `'on'`, so without this row every member is sellable whatever its
     * stock columns say and the two availability cases below would be vacuous — hence the premise
     * assertion rather than a bare insert.
     */
    private function storeCountsStock(): void
    {
        Setting::forceCreate([
            'store_id' => $this->storeA->id,
            'name' => 'stock_management',
            'value' => 'on',
            'created_by' => $this->storeA->created_by,
        ]);

        $this->assertTrue(
            SaleAvailability::storeCountsStock($this->storeA),
            'premise: the store still does not count stock, so an out-of-stock member is sellable '
            . 'and this case proves nothing'
        );
    }

    private function rememberFlexible(array $eligible, int $min, int $max, ?Product $on = null): void
    {
        $outcome = (new ProductBundleDefinitions())->remember(
            $this->storeA->id,
            ($on ?? $this->parent)->id,
            [
                'kind' => ProductBundle::FLEXIBLE,
                'eligible' => $eligible,
                'select_min' => $min,
                'select_max' => $max,
            ],
            $this->storeA->created_by
        );

        $this->assertSame('', $outcome, 'premise: the definition was refused (' . $outcome . ')');
    }

    private function rememberFixed(array $members): void
    {
        $outcome = (new ProductBundleDefinitions())->remember(
            $this->storeA->id,
            $this->parent->id,
            ['kind' => ProductBundle::FIXED, 'members' => $members],
            $this->storeA->created_by
        );

        $this->assertSame('', $outcome, 'premise: the definition was refused (' . $outcome . ')');
    }

    /**
     * Sign a shopper in the way production has one — see trap 5 on the class.
     *
     * `actingAs(..., 'customers')` also makes `customers` the DEFAULT guard, which
     * `getCurrentStore()` and `StoreScope::resolveTenant()` read; in production the default guard
     * is `web` with nobody in it. Putting it back is what makes this a measurement of the handler's
     * own predicates rather than of an accidentally tighter global scope.
     */
    private function asAShopper(Store $store): Customer
    {
        $customer = Customer::forceCreate([
            'first_name' => 'Shopper',
            'last_name' => $store->slug,
            'email' => 'shopper-' . $store->slug . '@example.test',
            'password' => bcrypt('x'),
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);

        $this->actingAs($customer, 'customers');
        $this->app['auth']->shouldUse('web');

        $this->assertNull(auth()->user(), 'premise: the default guard still holds a principal');
        $this->assertSame($customer->id, auth('customers')->id());

        return $customer;
    }

    // ---------------------------------------------------------------------------------------------
    // oracles
    // ---------------------------------------------------------------------------------------------

    private function document(string $html): \DOMXPath
    {
        $previous = libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new \DOMXPath($dom);
    }

    /**
     * A REQUEST CARRYING THE GUEST'S BASKET IDENTIFIER — every call in this file goes through it.
     *
     * Harmless for a signed-in shopper: `BundleSelectionController::basketOwner()` takes the
     * `customers`-guard branch first and never looks at the cookie, which the signed-in cases
     * assert by reading `cookie_session_id` back as NULL.
     */
    private function browser(): self
    {
        return $this->withCookie(GuestBasketIdentity::COOKIE, $this->guestCookie);
    }

    /** The product page, with the PREMISE that it really is this product's detail page. */
    private function detailHtml(Store $store, Product $product): string
    {
        $response = $this->browser()->get('/' . $store->slug . '/product/' . $product->slug);

        $this->assertSame(200, $response->getStatusCode(), sprintf(
            'premise: /%s/product/%s answered %d — a followed redirect is also a page',
            $store->slug, $product->slug, $response->getStatusCode()
        ));

        $html = (string) $response->getContent();

        $this->assertStringContainsString($product->name, $html, sprintf(
            'premise: the detail page for "%s" did not print the product name, so it rendered '
            . 'some other screen and nothing read from it means anything',
            $product->name
        ));

        return $html;
    }

    /** @return array{0: ?\DOMElement, 1: \DOMXPath} */
    private function selector(string $html): array
    {
        $xpath = $this->document($html);
        $nodes = $xpath->query('//*[@data-ss-section="bundle-selector"]');

        return [$nodes->length === 0 ? null : $nodes->item(0), $xpath];
    }

    /** Every `selection[...]` input name the selector renders, in document order. @return list<string> */
    private function selectionInputs(string $html): array
    {
        [$section, $xpath] = $this->selector($html);

        if ($section === null) {
            return [];
        }

        $out = [];

        foreach ($xpath->query('.//input[starts-with(@name, "selection[")]', $section) as $input) {
            $out[] = $input->getAttribute('name') . '=' . $input->getAttribute('value')
                . '|min:' . $input->getAttribute('min') . '|max:' . $input->getAttribute('max');
        }

        return $out;
    }

    /**
     * THE RENDERED BASKET, FROM THE ONE HANDLER THAT RENDERS IT.
     *
     * MEASURED, and it is why three cases first read as a missing feature: `/{slug}/cart` is the
     * page SHELL. `front-theme.js`'s `get_cartlist()` fetches `/{slug}/cart-list-sidebar`, and
     * `CartController::cart_list_sidebar()` is the ONLY site that renders `cart-list.blade.php`,
     * `checkout-cart-list.blade.php` and `cart-list-sidebar.blade.php` — as three HTML fragments
     * inside a JSON envelope. So a GET of `/{slug}/cart` contains none of the basket's own markup
     * and an assertion over it says nothing about the basket.
     *
     * ALL THREE FRAGMENTS ARE RETURNED, because the same shopper reaches all three and the
     * measured shape of `GAP-241`'s own first fix was a key added on ONE arm only. The handler also
     * branches on the guard — `Cart::cart_list_cookie()` for a guest, `Api\ApiController::cart_list()`
     * for a signed-in shopper — so driving it exercises whichever arm the case signed in as.
     *
     * @return array<string, string>  surface name => rendered html
     */
    private function basketSurfaces(bool $expectLines = true): array
    {
        $response = $this->browser()->post(
            '/' . $this->storeA->slug . '/cart-list-sidebar',
            ['slug' => $this->storeA->slug]
        );

        $this->assertSame(200, $response->getStatusCode(), 'the basket handler did not answer');

        $body = json_decode((string) $response->getContent(), true) ?: [];

        if ($expectLines) {
            $this->assertSame(1, (int) ($body['status'] ?? 0), sprintf(
                'premise: the basket handler reports no lines (%s), so every fragment is empty and '
                . 'an assertion over them would pass or fail for the wrong reason',
                (string) ($body['message'] ?? '')
            ));
        }

        return [
            'cart page' => (string) ($body['checkout_html'] ?? ''),
            'checkout summary' => (string) ($body['checkout_html_2'] ?? ''),
            'basket sidebar' => (string) ($body['html'] ?? ''),
        ];
    }

    /**
     * THE BASKET SLICE AN ORDER IS BUILT FROM — `Cart::cart_list_cookie()`'s own answer.
     *
     * `cart_list_cookie()` IGNORES ITS `$data` ARGUMENT FOR THE IDENTIFIER and reads
     * `Cookie::get('cart')`, which the facade resolves against the CURRENT REQUEST
     * (`Illuminate\Support\Facades\Cookie::get()` is an override that calls
     * `$app['request']->cookie()`). Measured: passing `['cart' => $sid]` returned ZERO lines, which
     * reads exactly like a basket the writer never filled. So the identifier is put where the
     * reader really looks, on the request this test last made.
     *
     * @return array<string, mixed>
     */
    private function guestSlice(): array
    {
        request()->cookies->set(GuestBasketIdentity::COOKIE, $this->guestCookie);

        $answer = json_decode(json_encode(
            \App\Models\Cart::cart_list_cookie([], $this->storeA->id)
        ), true) ?: [];

        /*
         * `cart_list_cookie()` RETURNS `Utility::success($cart_array)`, i.e. the slice is under
         * `data` inside a `{status, message, data}` envelope — measured: reading `product_list`
         * off the top level answered an empty list, which is indistinguishable from a basket the
         * writer never filled. `cart_list_sidebar()` unwraps it the same way (`$response->data`),
         * and so do the nine checkout copies that write `orders.product_json`.
         */
        return is_array($answer['data'] ?? null) ? $answer['data'] : [];
    }

    /** @return array<int, array<string, mixed>> every `carts` row, read RAW — see trap 2. */
    private function cartRows(): array
    {
        return array_map(
            fn ($row) => (array) $row,
            DB::table('carts')->orderBy('id')->get()->all()
        );
    }

    private function addResponse(Store $store, Product $parent, array $selection, string $from = null)
    {
        return $this->browser()
            ->from($from ?? ('/' . $store->slug . '/product/' . $parent->slug))
            ->post('/' . $store->slug . '/bundle/' . $parent->id . '/add', ['selection' => $selection]);
    }

    /**
     * The door refused, and it refused FOR THIS REASON.
     *
     * Keyed on the sentence `BundleRefusalMessages` maps the reason to, because a 302 with an
     * `error` flash is also what the store-not-found branch and a validator produce — `CLAUDE.md`:
     * *"a 302 from a missing row and a 302 from a gate are the same status and opposite facts"*.
     * And NOTHING may have been written: a refusal that leaves half a bundle in the basket is worse
     * than an acceptance.
     */
    private function assertRefused($response, string $reason, ?ProductBundle $bundle = null, array $selection = [], array $names = []): void
    {
        $response->assertSessionHas('error', BundleRefusalMessages::forReason($reason, $bundle, $selection, $names));
        $response->assertSessionMissing('success');
        $this->assertSame([], $this->cartRows(), 'a refused add wrote basket rows');
    }

    /**
     * THE POSITIVE CONTROL every refusal case needs — see trap 4 on the class.
     *
     * A door that refused unconditionally would satisfy every hostile case in this file, so each
     * one ends here: the same fixture, a selection the definition permits, rows written.
     */
    private function assertTheSameFixtureAccepts(array $selection): void
    {
        $response = $this->addResponse($this->storeA, $this->parent, $selection);

        $response->assertSessionHas('success', __('The bundle was added to your basket.'));
        $this->assertNotSame([], $this->cartRows(), 'the control selection wrote nothing, so the '
            . 'refusals above may be about the fixture rather than about the rule');

        DB::table('carts')->delete();
    }

    // ---------------------------------------------------------------------------------------------
    // the page — presence, absence, and both kinds
    // ---------------------------------------------------------------------------------------------

    /**
     * A PRODUCT WITH NO BUNDLE IS THE PAGE IT ALWAYS WAS.
     *
     * The absence half, and it is driven on a store that HAS products and HAS the column, so it
     * cannot pass merely because the fixture is empty.
     */
    #[Test]
    public function test_the_selector_is_absent_entirely_when_the_product_has_no_bundle(): void
    {
        [$section] = $this->selector($this->detailHtml($this->storeA, $this->parent));

        $this->assertNull($section);
        $this->assertSame([], $this->selectionInputs($this->detailHtml($this->storeA, $this->parent)));
    }

    /** A FIXED bundle shows its members and their quantities, and posts them. */
    #[Test]
    public function test_a_fixed_bundle_shows_its_members_and_their_quantities(): void
    {
        $this->rememberFixed([
            ['product_id' => $this->mug->id, 'quantity' => 2],
            ['product_id' => $this->tin->id, 'quantity' => 1],
        ]);

        $html = $this->detailHtml($this->storeA, $this->parent);
        [$section] = $this->selector($html);

        $this->assertNotNull($section, 'the selector is absent for a product that has a fixed bundle');
        $this->assertSame(ProductBundle::FIXED, $section->getAttribute('data-ss-bundle-kind'));

        $this->assertStringContainsString(__('This bundle includes'), $html);
        $this->assertStringContainsString('Blue mug', $html);
        $this->assertStringContainsString('Tea tin', $html);

        // THE QUANTITIES ARE THE MERCHANT'S AND ARE POSTED, NOT CHOSEN. `min`/`max` are empty on a
        // hidden input, which is what tells a fixed member from a flexible one in this oracle.
        $this->assertSame([
            'selection[' . $this->mug->id . ']=2|min:|max:',
            'selection[' . $this->tin->id . ']=1|min:|max:',
        ], $this->selectionInputs($html));
    }

    /** A FLEXIBLE bundle shows the eligible members, each one's range, and the select limits. */
    #[Test]
    public function test_a_flexible_bundle_shows_the_eligible_members_and_both_limits(): void
    {
        $this->rememberFlexible([
            ['product_id' => $this->mug->id, 'min' => 0, 'max' => 2],
            ['product_id' => $this->tin->id, 'min' => 0, 'max' => 3],
            ['product_id' => $this->pot->id, 'min' => 1, 'max' => 1],
        ], 2, 3);

        $html = $this->detailHtml($this->storeA, $this->parent);
        [$section] = $this->selector($html);

        $this->assertNotNull($section);
        $this->assertSame(ProductBundle::FLEXIBLE, $section->getAttribute('data-ss-bundle-kind'));

        $this->assertStringContainsString(__('Build your bundle'), $html);
        $this->assertStringContainsString(
            __('Choose between :min and :max different items from the list below.', ['min' => 2, 'max' => 3]),
            $html,
            'the select limits are not stated, so a shopper cannot know how many to choose'
        );

        $this->assertSame([
            'selection[' . $this->mug->id . ']=0|min:0|max:2',
            'selection[' . $this->tin->id . ']=0|min:0|max:3',
            'selection[' . $this->pot->id . ']=1|min:1|max:1',
        ], $this->selectionInputs($html));
    }

    /**
     * WHEN `select_min` EQUALS `select_max`, THE SENTENCE IS THE SINGULAR ONE.
     *
     * The two readings differ for exactly this input, which is what makes it a case: *"choose
     * between 2 and 2"* is a sentence no shop would write, and a view with one sentence for both
     * would read correctly in every other case.
     */
    #[Test]
    public function test_an_exact_count_is_stated_as_an_exact_count(): void
    {
        $this->rememberFlexible([
            ['product_id' => $this->mug->id, 'min' => 0, 'max' => 1],
            ['product_id' => $this->tin->id, 'min' => 0, 'max' => 1],
            ['product_id' => $this->pot->id, 'min' => 0, 'max' => 1],
        ], 2, 2);

        $html = $this->detailHtml($this->storeA, $this->parent);

        $this->assertStringContainsString(__('Choose :count different items from the list below.', ['count' => 2]), $html);
        $this->assertStringNotContainsString(
            __('Choose between :min and :max different items from the list below.', ['min' => 2, 'max' => 2]),
            $html
        );
    }

    /**
     * EVERY ACCESSIBLE CONTROL HAS A NAME, AND THE GROUP HAS A LEGEND.
     *
     * `P03-A-03` measured 32 `button-name` and 16 `label` violations on this very page and zero on
     * the four routes the Phase 03 sweep scanned, because this surface was never in the sweep. A
     * new set of number inputs here is exactly where that repeats.
     */
    #[Test]
    public function test_every_control_in_the_selector_has_an_accessible_name(): void
    {
        $this->rememberFlexible([
            ['product_id' => $this->mug->id, 'min' => 0, 'max' => 2],
            ['product_id' => $this->tin->id, 'min' => 0, 'max' => 2],
        ], 1, 2);

        $html = $this->detailHtml($this->storeA, $this->parent);
        [$section, $xpath] = $this->selector($html);

        $this->assertNotNull($section);
        $this->assertSame(1, $xpath->query('.//legend', $section)->length, 'the fieldset has no legend');

        foreach ($xpath->query('.//input[@type="number"]', $section) as $input) {
            $id = $input->getAttribute('id');

            $this->assertNotSame('', $id, 'a number input has no id, so no label can point at it');
            $this->assertSame(
                1,
                $xpath->query('.//label[@for="' . $id . '"]', $section)->length,
                'the number input ' . $id . ' has no <label for>'
            );
        }

        foreach ($xpath->query('.//button', $section) as $button) {
            $this->assertNotSame(
                '',
                trim($button->textContent) . $button->getAttribute('aria-label'),
                'a button in the selector has no accessible name'
            );
        }
    }

    /**
     * NO COLOUR UTILITY OUTSIDE THE DARK LAYER'S MAPPED SET, AND NO PHYSICAL-DIRECTION UTILITY.
     *
     * The measured trap: the storefront loads the Tailwind runtime JIT CDN, so a utility is
     * injected after the theme stylesheet and wins on source order, and
     * `public/css/storefront-appearance.css` re-points only a FIXED set of them for dark mode. A
     * utility outside that set stays light on a dark page while looking correct in every light-mode
     * check — the shape that let 18 contrast failures survive a stylesheet that had already been
     * fixed. The mapped set is READ FROM THE LAYER rather than hard-coded here, so a change to the
     * layer changes this assertion.
     *
     * Scoped to the SELECTOR'S OWN SOURCE, not to the rendered page: a page-wide scan answers
     * "does this string exist anywhere", which `CLAUDE.md` records a mutation surviving.
     */
    #[Test]
    public function test_the_selector_uses_only_utilities_the_dark_mode_layer_maps(): void
    {
        $source = file_get_contents(base_path('resources/views/front_end/pages/bundle-selector.blade.php'));
        $source = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source);

        $mapped = [];
        preg_match_all(
            '/\.((?:text|bg|border)-(?:gray-\d{2,3}|white|black|primary))\b/',
            (string) file_get_contents(base_path('public/css/storefront-appearance.css')),
            $m
        );
        $mapped = array_unique($m[1]);

        $this->assertNotEmpty($mapped, 'premise: no mapped utility was read out of the dark-mode layer');

        preg_match_all('/\b((?:text|bg|border)-[a-z]+-\d{2,3}|(?:text|bg)-(?:white|black))\b/', $source, $used);

        foreach (array_unique($used[1]) as $utility) {
            $this->assertContains($utility, $mapped, sprintf(
                'bundle-selector.blade.php uses "%s", which public/css/storefront-appearance.css '
                . 'does not re-point for dark mode — so it would stay light on a dark page while '
                . 'passing every light-mode check. Use a .ss-* design-system class instead.',
                $utility
            ));
        }

        foreach (['ltr:', 'rtl:', 'ml-', 'mr-', 'pl-', 'pr-', 'text-left', 'text-right'] as $directional) {
            $this->assertStringNotContainsString($directional, $source, sprintf(
                'bundle-selector.blade.php uses the physical-direction utility "%s", which is wrong '
                . 'in Arabic only — the direction nobody checks first. The design-system components '
                . 'are built on logical properties.',
                $directional
            ));
        }
    }

    // ---------------------------------------------------------------------------------------------
    // the add door — one sentence per refusal constant, in both languages
    // ---------------------------------------------------------------------------------------------

    /**
     * EVERY ONE OF THE SIX REFUSAL CONSTANTS REACHES THE SHOPPER AS ITS OWN SENTENCE.
     *
     * The directive's own clause. Each leg is a selection chosen so that
     * `ProductBundle::refusalForSelection()` returns that reason and no other, and each is asserted
     * against the sentence the map gives for it — so a mutant that changed which rule refuses is
     * caught, which a bare "it was refused" cannot do. The control at the end proves the fixture is
     * usable, so none of the six can be passing because the door refuses everything.
     */
    #[Test]
    public function test_each_refusal_constant_reaches_the_shopper_as_its_own_sentence(): void
    {
        $this->rememberFlexible([
            ['product_id' => $this->mug->id, 'min' => 1, 'max' => 2],
            ['product_id' => $this->tin->id, 'min' => 0, 'max' => 2],
            ['product_id' => $this->pot->id, 'min' => 0, 'max' => 2],
        ], 2, 2);

        $bundle = (new ProductBundleDefinitions())->forProduct($this->storeA->id, $this->parent->id);
        $this->assertNotNull($bundle, 'premise: the definition did not read back');

        $names = [
            $this->mug->id => 'Blue mug',
            $this->tin->id => 'Tea tin',
            $this->pot->id => 'Clay pot',
        ];

        $cases = [
            ProductBundle::EMPTY_SELECTION => [],
            ProductBundle::NOT_ELIGIBLE => [$this->mug->id => 1, $this->product($this->storeA, 'Saucer')->id => 1],
            ProductBundle::BELOW_SELECT_MINIMUM => [$this->mug->id => 1],
            ProductBundle::ABOVE_SELECT_MAXIMUM => [$this->mug->id => 1, $this->tin->id => 1, $this->pot->id => 1],
            ProductBundle::BELOW_MEMBER_MINIMUM => [$this->tin->id => 1, $this->pot->id => 1],
            ProductBundle::ABOVE_MEMBER_MAXIMUM => [$this->mug->id => 3, $this->tin->id => 1],
        ];

        foreach ($cases as $reason => $selection) {
            $this->assertSame($reason, $bundle->refusalForSelection($selection), sprintf(
                'premise: the engine does not answer %s for %s, so this leg would assert the '
                . 'wrong sentence',
                $reason, json_encode($selection)
            ));

            $this->assertRefused(
                $this->addResponse($this->storeA, $this->parent, $selection),
                $reason,
                $bundle,
                $selection,
                $names
            );
        }

        // THE SIX SENTENCES ARE SIX SENTENCES. A map answering one string for two reasons would
        // satisfy every leg above.
        $seen = [];
        foreach (array_keys($cases) as $reason) {
            $seen[] = BundleRefusalMessages::forReason($reason, $bundle, $cases[$reason], $names);
        }
        $this->assertCount(6, array_unique($seen));

        $this->assertTheSameFixtureAccepts([$this->mug->id => 1, $this->tin->id => 1]);
    }

    /** THE SAME SIX, IN ARABIC — because a refusal in the wrong language is a refusal with no reason. */
    #[Test]
    public function test_the_refusal_sentences_are_arabic_in_an_arabic_store(): void
    {
        $parent = $this->product($this->storeB, 'طقم شاي');
        $cup = $this->product($this->storeB, 'كوب');
        $other = $this->product($this->storeB, 'إبريق');

        $outcome = (new ProductBundleDefinitions())->remember(
            $this->storeB->id,
            $parent->id,
            [
                'kind' => ProductBundle::FLEXIBLE,
                'eligible' => [
                    ['product_id' => $cup->id, 'min' => 0, 'max' => 2],
                    ['product_id' => $other->id, 'min' => 0, 'max' => 2],
                ],
                'select_min' => 2,
                'select_max' => 2,
            ],
            $this->storeB->created_by
        );
        $this->assertSame('', $outcome, 'premise: the Arabic store\'s definition was refused');

        $response = $this->browser()
            ->from('/' . $this->storeB->slug . '/product/' . $parent->slug)
            ->post('/' . $this->storeB->slug . '/bundle/' . $parent->id . '/add', ['selection' => [$cup->id => 1]]);

        $flash = session('error');

        $this->assertIsString($flash);
        $this->assertSame(
            'تحتاج هذه الحزمة إلى 2 عناصر مختلفة على الأقل. يُرجى اختيار المزيد.',
            $flash,
            'the Arabic store got an English refusal, or a different Arabic sentence than the '
            . 'catalogue carries'
        );

        // AND THE ENGLISH WORDING IS ABSENT, which is the half that catches a half-translated
        // surface: a sentence that merely CONTAINS Arabic could be an English frame with an Arabic
        // product name in it.
        $this->assertStringNotContainsString('This bundle needs at least', $flash);
    }

    /**
     * THE ARABIC PRODUCT PAGE RENDERS THE SELECTOR IN ARABIC AND RIGHT TO LEFT.
     *
     * `dir` is read off `<html>` because `ViewServiceProvider` builds it from `$currantLang`, which
     * `MultilingualLocaleResolutionTest` records as the attribute all three theme layouts depend
     * on — an Arabic page laid out left to right is the failure that change exists to prevent.
     */
    #[Test]
    public function test_the_arabic_product_page_renders_the_selector_in_arabic_and_rtl(): void
    {
        $parent = $this->product($this->storeB, 'طقم شاي');
        $cup = $this->product($this->storeB, 'كوب');

        (new ProductBundleDefinitions())->remember(
            $this->storeB->id,
            $parent->id,
            ['kind' => ProductBundle::FIXED, 'members' => [['product_id' => $cup->id, 'quantity' => 2]]],
            $this->storeB->created_by
        );

        $html = $this->detailHtml($this->storeB, $parent);
        [$section] = $this->selector($html);

        $this->assertNotNull($section, 'the selector is absent on the Arabic store\'s page');
        $this->assertStringContainsString('تتضمّن هذه الحزمة', $html);
        $this->assertStringNotContainsString('This bundle includes', $html);
        $this->assertMatchesRegularExpression('/<html[^>]+dir="rtl"/i', $html, 'the Arabic page is not RTL');
    }

    // ---------------------------------------------------------------------------------------------
    // tenancy
    // ---------------------------------------------------------------------------------------------

    /**
     * A SELECTION NAMING ANOTHER STORE'S PRODUCT IS REFUSED.
     *
     * `Product` registers `StoreScope` and is NOT in `config/tenancy.php`'s `scoped_models`, so
     * the scope adds no predicate for ANY principal — `Product::find($id)` reaches every tenant's
     * catalogue, which is the S19 stock drain. The id is planted in the SELECTION, which is the
     * attacker-controlled half: a `customer_id` sweep cannot find this family, because the
     * identifier is the PRODUCT's.
     *
     * Refused by `NOT_ELIGIBLE` and not by a store message, and that is correct rather than a
     * missed predicate: a foreign product is not in this bundle's eligible set, which is the first
     * thing the definition is asked, and a shopper is told nothing about another shop's catalogue.
     * The ownership predicate is a SECOND wall — `BundleBasket::memberRows()` names
     * `products.store_id`, so even a foreign id that were somehow eligible writes no row.
     */
    #[Test]
    public function test_a_selection_naming_another_stores_product_writes_nothing(): void
    {
        $foreign = $this->product($this->storeB, 'Someone elses mug');

        $this->rememberFlexible([
            ['product_id' => $this->mug->id, 'min' => 0, 'max' => 2],
            ['product_id' => $this->tin->id, 'min' => 0, 'max' => 2],
        ], 1, 2);

        $bundle = (new ProductBundleDefinitions())->forProduct($this->storeA->id, $this->parent->id);

        $this->assertRefused(
            $this->addResponse($this->storeA, $this->parent, [$this->mug->id => 1, $foreign->id => 1]),
            ProductBundle::NOT_ELIGIBLE,
            $bundle,
            [$this->mug->id => 1, $foreign->id => 1]
        );

        $this->assertTheSameFixtureAccepts([$this->mug->id => 1]);
    }

    /**
     * THE PARENT PRODUCT IS RESOLVED IN THE ROUTE'S STORE, so another store's product id names
     * nothing here.
     *
     * The route segment is the parent, and route-model binding would have handed over store B's
     * product — the same reason `ProductBundleDefinitionController` resolves it by hand.
     */
    #[Test]
    public function test_another_stores_product_cannot_be_the_parent_of_an_add_to_this_store(): void
    {
        $foreignParent = $this->product($this->storeB, 'Store B set');

        (new ProductBundleDefinitions())->remember(
            $this->storeB->id,
            $foreignParent->id,
            ['kind' => ProductBundle::FIXED, 'members' => [['product_id' => $this->product($this->storeB, 'B cup')->id, 'quantity' => 1]]],
            $this->storeB->created_by
        );

        $response = $this->browser()
            ->from('/' . $this->storeA->slug . '/product/' . $this->parent->slug)
            ->post('/' . $this->storeA->slug . '/bundle/' . $foreignParent->id . '/add', ['selection' => [1 => 1]]);

        $this->assertRefused($response, BundleRefusalMessages::PARENT_GONE);
    }

    /**
     * A SHOPPER SIGNED IN AT STORE B MAY NOT FILL A BASKET IN STORE A — `P4-F003`'s comparison.
     *
     * Without it a `carts` row in store A carries store B's `customer_id`, which
     * `PaymentController::processOrder()` then carries onto an order in store A: cross-tenant
     * ATTRIBUTION, an order from a customer who does not exist in that store. The global scope does
     * not stop it — a shopper authenticates on the `customers` guard, so the default guard is empty,
     * `StoreScope::resolveTenant()` resolves nothing and `null_tenant => 'open'` adds NO predicate.
     */
    #[Test]
    public function test_a_shopper_of_another_store_cannot_add_a_bundle_here(): void
    {
        $this->rememberFixed([['product_id' => $this->mug->id, 'quantity' => 1]]);

        $this->asAShopper($this->storeB);

        $this->assertRefused(
            $this->addResponse($this->storeA, $this->parent, [$this->mug->id => 1]),
            BundleRefusalMessages::NO_BASKET
        );
    }

    // ---------------------------------------------------------------------------------------------
    // the basket — persistence, grouping, removal, re-validation
    // ---------------------------------------------------------------------------------------------

    /**
     * A GUEST'S BUNDLE BECOMES ORDINARY BASKET LINES CARRYING ONE GROUP DOCUMENT.
     *
     * The rows are what the existing pricing engine prices and the existing checkout path
     * decrements — the whole of *"pricing"* and *"inventory"* in the directive — so this case is
     * about their SHAPE: one row per member, the member's own `product_id`, the chosen quantity,
     * this store, no variant, and the same group token on every one.
     */
    #[Test]
    public function test_a_guests_bundle_is_written_as_ordinary_basket_lines_in_one_group(): void
    {
        $this->rememberFlexible([
            ['product_id' => $this->mug->id, 'min' => 0, 'max' => 2],
            ['product_id' => $this->tin->id, 'min' => 0, 'max' => 2],
            ['product_id' => $this->pot->id, 'min' => 0, 'max' => 2],
        ], 2, 3);

        $response = $this->addResponse($this->storeA, $this->parent, [$this->mug->id => 2, $this->tin->id => 1]);
        $response->assertSessionHas('success', __('The bundle was added to your basket.'));

        $rows = $this->cartRows();

        $this->assertCount(2, $rows, 'one row per chosen member, and nothing for the unchosen one');

        $tokens = [];

        foreach ($rows as $row) {
            $this->assertSame((int) $this->storeA->id, (int) $row['store_id']);
            $this->assertSame(0, (int) $row['variant_id']);
            $this->assertSame(0, (int) $row['customer_id'], 'a guest line must carry customer_id 0');
            $this->assertNotNull($row['cookie_session_id'], 'a guest line must name its own basket');

            $document = CartBundleSelection::decode($row[CartBundleSelection::COLUMN]);

            $this->assertNotSame([], $document, 'a bundle line carries no readable document');
            $this->assertSame((int) $this->parent->id, $document['parent']);
            $this->assertSame(ProductBundle::FLEXIBLE, $document['kind']);
            $this->assertSame([$this->mug->id => 2, $this->tin->id => 1], $document['selection']);

            $tokens[] = $document['group'];
        }

        $this->assertCount(1, array_unique($tokens), 'the two lines of one add carry different group tokens');

        $byProduct = [];
        foreach ($rows as $row) {
            $byProduct[(int) $row['product_id']] = (int) $row['qty'];
        }

        $this->assertSame([$this->mug->id => 2, $this->tin->id => 1], $byProduct);
    }

    /**
     * A SIGNED-IN SHOPPER'S BUNDLE IS KEYED ON THEIR OWN ID, and it survives a reload.
     *
     * "Survives a reload" is the directive's word, and the instrument is the CART PAGE: a fresh GET
     * with no state from the POST, reading the basket back through the two cart readers.
     */
    #[Test]
    public function test_a_signed_in_shoppers_bundle_survives_a_reload_and_is_shown_in_the_basket(): void
    {
        $this->rememberFixed([
            ['product_id' => $this->mug->id, 'quantity' => 2],
            ['product_id' => $this->tin->id, 'quantity' => 1],
        ]);

        $shopper = $this->asAShopper($this->storeA);

        $this->addResponse($this->storeA, $this->parent, [$this->mug->id => 2, $this->tin->id => 1])
            ->assertSessionHas('success');

        foreach ($this->cartRows() as $row) {
            $this->assertSame((int) $shopper->id, (int) $row['customer_id']);
            $this->assertNull($row['cookie_session_id'], 'a signed-in line must not name a guest basket');
        }

        foreach ($this->basketSurfaces() as $surface => $html) {
            $groups = $this->document($html)->query('//*[@data-ss-cart-bundle-group]');

            if ($surface === 'basket sidebar') {
                /*
                 * THE SIDEBAR CARRIES THE PER-LINE BADGE AND NOT THE GROUP BLOCK, by design: it is
                 * a narrow drawer with no room for a members list and a Remove form, and the two
                 * surfaces a shopper acts on are the cart page and the checkout summary. The badge
                 * is asserted here so the sidebar cannot silently lose it.
                 */
                $this->assertSame(
                    2,
                    $this->document($html)->query('//*[@data-ss-cart-bundle]')->length,
                    'the sidebar does not carry the badge on BOTH lines of the bundle — one per '
                    . 'line is the claim, because a shopper scrolling the drawer sees one line at '
                    . 'a time'
                );
                continue;
            }

            $this->assertSame(1, $groups->length, sprintf(
                'the %s does not show the bundle, so the shopper cannot tell it from two loose lines',
                $surface
            ));

            $this->assertStringContainsString('Blue mug', $html, $surface);
            $this->assertStringContainsString('Tea tin', $html, $surface);
            $this->assertStringContainsString('Tea set', $html, 'the ' . $surface . ' does not name the bundle');
        }
    }

    /**
     * REMOVING A BUNDLE REMOVES ITS LINES AND NOTHING ELSE.
     *
     * The loose line is the control: a removal keyed on the product rather than on the group would
     * take it too, and a removal that took nothing would also leave it — so the case needs a row
     * that must SURVIVE as well as rows that must go.
     */
    #[Test]
    public function test_removing_a_bundle_takes_its_own_lines_and_leaves_everything_else(): void
    {
        $this->rememberFlexible([
            ['product_id' => $this->mug->id, 'min' => 0, 'max' => 2],
            ['product_id' => $this->tin->id, 'min' => 0, 'max' => 2],
        ], 1, 2);

        $this->addResponse($this->storeA, $this->parent, [$this->mug->id => 1, $this->tin->id => 1]);

        $rows = $this->cartRows();
        $this->assertCount(2, $rows, 'premise: the bundle was not added');

        $group = CartBundleSelection::decode($rows[0][CartBundleSelection::COLUMN])['group'];

        // A LOOSE LINE OF ONE OF THE SAME PRODUCTS. Planted raw on purpose: this case is about what
        // the removal predicate matches, and the ordinary add path would be a second thing to go
        // wrong inside it.
        DB::table('carts')->insert([
            'customer_id' => 0,
            'product_id' => $this->mug->id,
            'variant_id' => 0,
            'qty' => 4,
            'price' => 400,
            'store_id' => $this->storeA->id,
            'cookie_session_id' => $rows[0]['cookie_session_id'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->browser()
            ->from('/' . $this->storeA->slug . '/cart')
            ->post('/' . $this->storeA->slug . '/bundle/remove', ['group' => $group]);

        $response->assertSessionHas('success', __('The bundle was removed from your basket.'));

        $left = $this->cartRows();

        $this->assertCount(1, $left, 'the removal took the wrong number of lines');
        $this->assertSame($this->mug->id, (int) $left[0]['product_id']);
        $this->assertSame(4, (int) $left[0]['qty'], 'the loose line of the same product was taken too');
        $this->assertNull($left[0][CartBundleSelection::COLUMN]);
    }

    /**
     * A FORGED OR STALE GROUP TOKEN REMOVES NOTHING, and says so.
     *
     * The token is the only thing that can name a bundle, so it comes from the request — and this
     * is the case that proves it narrows rather than authorises. `BundleBasket::remove()` selects
     * the principal's own rows first and the token only filters them.
     */
    #[Test]
    public function test_a_group_token_that_names_nothing_of_this_basket_removes_nothing(): void
    {
        $this->rememberFixed([['product_id' => $this->mug->id, 'quantity' => 1]]);
        $this->addResponse($this->storeA, $this->parent, [$this->mug->id => 1]);

        $this->assertCount(1, $this->cartRows(), 'premise: nothing was added');

        foreach ([CartBundleSelection::newGroup(), 'not-a-token', ''] as $token) {
            $response = $this->browser()
                ->from('/' . $this->storeA->slug . '/cart')
                ->post('/' . $this->storeA->slug . '/bundle/remove', ['group' => $token]);

            $response->assertSessionHas('error', __('That bundle is no longer in your basket.'));
            $this->assertCount(1, $this->cartRows(), 'a bogus token (' . var_export($token, true) . ') removed a line');
        }
    }

    /**
     * THE BASKET RE-VALIDATES AGAINST THE DEFINITION AS IT STANDS NOW, NOT AS IT STOOD.
     *
     * The directive: *"be re-validated on the way to checkout (a definition can change after the
     * line was added)"*. The merchant tightens `select_min` after the add, and the cart page must
     * carry the reason's OWN sentence — asserted by equality, because an "a warning appeared"
     * assertion would be satisfied by the stale-line notice that lives beside it.
     */
    #[Test]
    public function test_the_basket_names_the_reason_a_bundle_no_longer_matches_its_definition(): void
    {
        $this->rememberFlexible([
            ['product_id' => $this->mug->id, 'min' => 0, 'max' => 2],
            ['product_id' => $this->tin->id, 'min' => 0, 'max' => 2],
            ['product_id' => $this->pot->id, 'min' => 0, 'max' => 2],
        ], 1, 3);

        $this->addResponse($this->storeA, $this->parent, [$this->mug->id => 1]);
        $this->assertCount(1, $this->cartRows(), 'premise: nothing was added');

        // THE PREMISE OF THE PREMISE: the basket is clean BEFORE the definition changes, so the
        // sentence below cannot be something the page always said.
        foreach ($this->basketSurfaces() as $surface => $before) {
            $this->assertSame(
                0,
                $this->document($before)->query('//*[@data-ss-cart-bundle-refusal]')->length,
                'premise: the ' . $surface . ' already reported a refusal before the definition changed'
            );
        }

        $this->rememberFlexible([
            ['product_id' => $this->mug->id, 'min' => 0, 'max' => 2],
            ['product_id' => $this->tin->id, 'min' => 0, 'max' => 2],
            ['product_id' => $this->pot->id, 'min' => 0, 'max' => 2],
        ], 3, 3);

        $bundle = (new ProductBundleDefinitions())->forProduct($this->storeA->id, $this->parent->id);
        $surfaces = $this->basketSurfaces();

        foreach (['cart page', 'checkout summary'] as $surface) {
            $after = $surfaces[$surface];
            $nodes = $this->document($after)->query('//*[@data-ss-cart-bundle-refusal]');

            $this->assertSame(1, $nodes->length, 'the ' . $surface . ' says nothing about a bundle that no longer matches');
            $this->assertSame(
                ProductBundle::BELOW_SELECT_MINIMUM,
                $nodes->item(0)->getAttribute('data-ss-cart-bundle-refusal')
            );

            $this->assertStringContainsString(
                BundleRefusalMessages::forReason(ProductBundle::BELOW_SELECT_MINIMUM, $bundle),
                $after,
                'the ' . $surface . ' warns without naming the reason, which is the generic refusal '
                . 'the directive forbids'
            );
        }

        // AND THE LINES ARE STILL THERE. The decision is to inform and offer a remedy, not to
        // empty a basket the shopper filled -- BundleBasket §4.
        $this->assertCount(1, $this->cartRows());
    }

    /** A WITHDRAWN DEFINITION is its own reason, not the same one as a selection that got too small. */
    #[Test]
    public function test_the_basket_says_when_the_merchant_withdrew_the_bundle_entirely(): void
    {
        $this->rememberFixed([['product_id' => $this->mug->id, 'quantity' => 1]]);
        $this->addResponse($this->storeA, $this->parent, [$this->mug->id => 1]);
        $this->assertCount(1, $this->cartRows(), 'premise: nothing was added');

        $this->assertSame('', (new ProductBundleDefinitions())->forget($this->storeA->id, $this->parent->id));

        $surfaces = $this->basketSurfaces();

        foreach (['cart page', 'checkout summary'] as $surface) {
            $html = $surfaces[$surface];
            $nodes = $this->document($html)->query('//*[@data-ss-cart-bundle-refusal]');

            $this->assertSame(1, $nodes->length, $surface);
            $this->assertSame(
                BundleRefusalMessages::DEFINITION_WITHDRAWN,
                $nodes->item(0)->getAttribute('data-ss-cart-bundle-refusal'),
                $surface
            );
            $this->assertStringContainsString(
                BundleRefusalMessages::forReason(BundleRefusalMessages::DEFINITION_WITHDRAWN),
                $html,
                $surface
            );
        }
    }

    // ---------------------------------------------------------------------------------------------
    // availability — the merchant's side of a bundle nobody can complete
    // ---------------------------------------------------------------------------------------------

    /**
     * AN OUT-OF-STOCK MEMBER IS MARKED AND NOT OFFERED, AND THE OTHERS STILL ARE.
     *
     * Every member is LISTED whether or not it can be bought — a shopper shown four of five members
     * with no explanation reads the fifth as never having existed.
     */
    #[Test]
    public function test_an_unavailable_member_is_shown_with_its_reason_and_has_no_control(): void
    {
        $gone = $this->product($this->storeA, 'Sold out cup', [
            'track_stock' => 1,
            'product_stock' => 0,
            'stock_status' => 'out_of_stock',
            'stock_order_status' => 'not_allow',
        ]);

        $this->storeCountsStock();

        $this->rememberFlexible([
            ['product_id' => $this->mug->id, 'min' => 0, 'max' => 2],
            ['product_id' => $this->tin->id, 'min' => 0, 'max' => 2],
            ['product_id' => $gone->id, 'min' => 0, 'max' => 2],
        ], 1, 2);

        $html = $this->detailHtml($this->storeA, $this->parent);

        $this->assertStringContainsString('Sold out cup', $html, 'the unavailable member was hidden rather than explained');
        $this->assertStringContainsString(
            BundleRefusalMessages::forReason(BundleRefusalMessages::MEMBER_UNAVAILABLE),
            $html
        );

        $this->assertSame([
            'selection[' . $this->mug->id . ']=0|min:0|max:2',
            'selection[' . $this->tin->id . ']=0|min:0|max:2',
        ], $this->selectionInputs($html), 'the unavailable member still has a control');

        // AND THE DOOR REFUSES IT INDEPENDENTLY, so a hand-made request cannot buy it.
        $bundle = (new ProductBundleDefinitions())->forProduct($this->storeA->id, $this->parent->id);

        $this->assertSame('', $bundle->refusalForSelection([$gone->id => 1]), sprintf(
            'premise: the DEFINITION already refuses %d, so the refusal below would be the '
            . 'definition speaking rather than the availability rule',
            $gone->id
        ));

        $this->assertRefused(
            $this->addResponse($this->storeA, $this->parent, [$gone->id => 1]),
            BundleRefusalMessages::MEMBER_UNAVAILABLE
        );

        $this->assertTheSameFixtureAccepts([$this->mug->id => 1]);
    }

    /**
     * A BUNDLE NOBODY CAN COMPLETE IS ONE SENTENCE, NOT A BROKEN CHOOSER.
     *
     * Two of three members are out of stock while `select_min` is 2, so the remaining one cannot
     * satisfy it. `BundleBasket` §5(b) carries the decision.
     */
    #[Test]
    public function test_a_bundle_that_cannot_be_completed_renders_a_sentence_instead_of_a_chooser(): void
    {
        $this->storeCountsStock();

        $outA = $this->product($this->storeA, 'Gone one', [
            'track_stock' => 1, 'product_stock' => 0,
            'stock_status' => 'out_of_stock', 'stock_order_status' => 'not_allow',
        ]);
        $outB = $this->product($this->storeA, 'Gone two', [
            'track_stock' => 1, 'product_stock' => 0,
            'stock_status' => 'out_of_stock', 'stock_order_status' => 'not_allow',
        ]);

        $this->rememberFlexible([
            ['product_id' => $this->mug->id, 'min' => 0, 'max' => 2],
            ['product_id' => $outA->id, 'min' => 0, 'max' => 2],
            ['product_id' => $outB->id, 'min' => 0, 'max' => 2],
        ], 2, 3);

        $html = $this->detailHtml($this->storeA, $this->parent);
        [$section] = $this->selector($html);

        $this->assertNotNull($section, 'the whole section vanished, so the shopper is told nothing');
        $this->assertSame([], $this->selectionInputs($html), 'a chooser was rendered that cannot be completed');
        $this->assertStringContainsString(
            BundleRefusalMessages::forReason(BundleRefusalMessages::MEMBER_UNAVAILABLE),
            $html
        );
    }

    /**
     * A VARIANT PRODUCT CANNOT BE A BUNDLE MEMBER, and the reason is its own sentence.
     *
     * `BundleBasket` §5(a): the merchant's composer collects a `product_id` and quantities and no
     * variant, so a definition cannot say WHICH variant is in the bundle — and
     * `CartController::product_cartlist()` refuses a variant product with no variant chosen. The
     * member is therefore un-addable by construction, and this makes that legible rather than
     * reporting it as a stock problem.
     */
    #[Test]
    public function test_a_variant_product_member_is_refused_with_its_own_reason(): void
    {
        $variantProduct = $this->product($this->storeA, 'Mug in three colours', ['variant_product' => 1]);

        $this->rememberFlexible([
            ['product_id' => $this->mug->id, 'min' => 0, 'max' => 2],
            ['product_id' => $variantProduct->id, 'min' => 0, 'max' => 2],
        ], 1, 2);

        $html = $this->detailHtml($this->storeA, $this->parent);

        $this->assertStringContainsString(
            BundleRefusalMessages::forReason(BundleRefusalMessages::MEMBER_NEEDS_VARIANT),
            $html
        );

        $this->assertRefused(
            $this->addResponse($this->storeA, $this->parent, [$variantProduct->id => 1]),
            BundleRefusalMessages::MEMBER_NEEDS_VARIANT
        );

        $this->assertTheSameFixtureAccepts([$this->mug->id => 1]);
    }

    // ---------------------------------------------------------------------------------------------
    // order integration
    // ---------------------------------------------------------------------------------------------

    /**
     * THE BASKET SLICE CARRIES THE BUNDLE KEY, WHICH IS HOW IT REACHES AN ORDER.
     *
     * `orders.product_json` is `json_encode()` of this very slice, copied verbatim by nine
     * near-copies of the checkout block — so this case is the order integration, measured at the
     * one place all nine read. Driven through `Cart::cart_list_cookie()`, the guest arm, which is
     * also what `HomeController::cart_page()` renders from.
     */
    #[Test]
    public function test_the_basket_slice_an_order_is_built_from_carries_the_bundle_on_each_line(): void
    {
        $this->rememberFlexible([
            ['product_id' => $this->mug->id, 'min' => 0, 'max' => 2],
            ['product_id' => $this->tin->id, 'min' => 0, 'max' => 2],
        ], 1, 2);

        $this->addResponse($this->storeA, $this->parent, [$this->mug->id => 2, $this->tin->id => 1]);

        $rows = $this->cartRows();
        $this->assertCount(2, $rows, 'premise: nothing was added');

        $slice = $this->guestSlice();

        $lines = $slice['product_list'] ?? [];

        $this->assertCount(2, $lines, 'premise: the cart reader did not return both lines');

        $sentences = [];

        foreach ($lines as $line) {
            $this->assertArrayHasKey('bundle', $line, 'the cart reader did not write the bundle key');

            $described = \App\Support\Commerce\BundleOrderLine::describe($line, $lines);

            $this->assertNotSame([], $described, 'an order line built from this slice names no bundle');
            $this->assertSame(ProductBundle::FLEXIBLE, $described['kind']);

            $sentences[] = \App\Support\Commerce\BundleOrderLine::sentence($line, $lines);
        }

        $this->assertCount(1, array_unique($sentences), 'the two lines of one bundle describe it differently');
        $this->assertStringContainsString('Blue mug', $sentences[0]);
        $this->assertStringContainsString('Tea tin', $sentences[0]);
    }

    /** A loose line in the same basket carries `bundle` as an empty value and is never described. */
    #[Test]
    public function test_a_loose_line_in_the_same_basket_is_not_called_part_of_a_bundle(): void
    {
        $this->rememberFixed([['product_id' => $this->mug->id, 'quantity' => 1]]);
        $this->addResponse($this->storeA, $this->parent, [$this->mug->id => 1]);

        $rows = $this->cartRows();
        $this->assertCount(1, $rows, 'premise: nothing was added');

        DB::table('carts')->insert([
            'customer_id' => 0,
            'product_id' => $this->tin->id,
            'variant_id' => 0,
            'qty' => 1,
            'price' => 100,
            'store_id' => $this->storeA->id,
            'cookie_session_id' => $rows[0]['cookie_session_id'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $slice = $this->guestSlice();

        $lines = $slice['product_list'] ?? [];
        $this->assertCount(2, $lines);

        $described = 0;

        foreach ($lines as $line) {
            if (\App\Support\Commerce\BundleOrderLine::isBundleLine($line)) {
                $described++;
            }
        }

        $this->assertSame(1, $described, 'the loose line was counted as part of the bundle');
    }

    // ---------------------------------------------------------------------------------------------
    // the production shape — the column absent
    // ---------------------------------------------------------------------------------------------

    /**
     * WITH `carts.bundle_selection` ABSENT THE WHOLE FEATURE IS ABSENT, NOT BROKEN.
     *
     * That is what makes a development-and-test-only migration honest, and it is the posture
     * `CartProductSnapshot` and `ORD-008` set. Driven by DROPPING the column rather than by mocking
     * `Schema`, because a mocked `Schema` would be a test of the mock.
     *
     * The ADD DOOR is driven too, not only the page: a feature whose UI is hidden while its door
     * still writes is the worse half of this failure, because nothing would show the rows.
     */
    #[Test]
    public function test_everything_still_works_with_the_column_absent(): void
    {
        $this->rememberFixed([['product_id' => $this->mug->id, 'quantity' => 1]]);

        // PREMISE: with the column present the same fixture renders a selector and the door writes.
        $this->assertNotNull($this->selector($this->detailHtml($this->storeA, $this->parent))[0]);
        $this->addResponse($this->storeA, $this->parent, [$this->mug->id => 1])->assertSessionHas('success');
        $this->assertCount(1, $this->cartRows());

        DB::table('carts')->delete();

        Schema::table('carts', function ($table) {
            $table->dropColumn(CartBundleSelection::COLUMN);
        });
        CartBundleSelection::forget();

        $this->assertFalse(CartBundleSelection::available());

        $html = $this->detailHtml($this->storeA, $this->parent);

        $this->assertNull($this->selector($html)[0], 'the selector rendered with no column to store it in');

        $this->assertRefused(
            $this->addResponse($this->storeA, $this->parent, [$this->mug->id => 1]),
            BundleRefusalMessages::STORAGE_ABSENT
        );

        foreach ($this->basketSurfaces(false) as $surface => $html) {
            $this->assertSame(
                0,
                $this->document($html)->query('//*[@data-ss-cart-bundle-group]')->length,
                'the ' . $surface . ' showed a bundle with no column to store one in'
            );
        }
    }

    /**
     * AND THE ROUTES EXIST UNDER THE NAMES THE VIEWS CALL THEM BY.
     *
     * A row assertion is satisfied by a 404 — trap 2 of the seventeen. The two forms are generated
     * with `route()`, so a renamed or dropped declaration would throw there rather than silently
     * rendering no button; this asserts it where the failure is legible.
     */
    #[Test]
    public function test_both_doors_are_declared_under_the_names_the_views_use(): void
    {
        $this->assertSame(
            url('/' . $this->storeA->slug . '/bundle/' . $this->parent->id . '/add'),
            route('bundle.add', [$this->storeA->slug, $this->parent->id])
        );

        $this->assertSame(
            url('/' . $this->storeA->slug . '/bundle/remove'),
            route('bundle.remove', $this->storeA->slug)
        );

        $add = \Illuminate\Support\Facades\Route::getRoutes()->getByName('bundle.add');
        $remove = \Illuminate\Support\Facades\Route::getRoutes()->getByName('bundle.remove');

        $this->assertSame(
            'App\Http\Controllers\BundleSelectionController@add',
            $add->getActionName(),
            'bundle.add does not point at the handler — a later declaration for the same '
            . 'method+URI REPLACES an earlier one and silently drops its middleware'
        );
        $this->assertSame('App\Http\Controllers\BundleSelectionController@remove', $remove->getActionName());

        foreach ([$add, $remove] as $route) {
            $this->assertSame(['POST'], array_values(array_diff($route->methods(), ['HEAD'])));
        }
    }

    // ---------------------------------------------------------------------------------------------
    // a refusal does not erase what the shopper chose -- PRD-005's partially-filled selection
    // ---------------------------------------------------------------------------------------------

    /**
     * A REFUSED PARTIAL SELECTION COMES BACK FILLED IN.
     *
     * MEASURED BEFORE `BundleSelectionController::refuse()` CARRIED INPUT: a shopper who filled two
     * of the three items a flexible bundle asks for got the right sentence and a form in which
     * every quantity had gone back to its `min` -- zero, here -- so the page said nothing had been
     * typed while the toast said "choose more". That is the shape of the defect this lane closed on
     * the catalogue filter panel, where the filters applied and the boxes rendered unticked: a
     * refusal a shopper cannot locate is a refusal they have to start over from.
     *
     * The GET after the refused POST is the whole point: `old()` reads flashed input, so this is
     * the request a redirected shopper really makes.
     */
    #[Test]
    public function test_a_refused_partial_selection_comes_back_with_the_shoppers_own_quantities(): void
    {
        $this->rememberFlexible([
            ['product_id' => $this->mug->id, 'min' => 0, 'max' => 4],
            ['product_id' => $this->tin->id, 'min' => 0, 'max' => 4],
            ['product_id' => $this->pot->id, 'min' => 0, 'max' => 4],
        ], 3, 3);

        $bundle = (new ProductBundleDefinitions())->forProduct($this->storeA->id, $this->parent->id);
        $this->assertNotNull($bundle, 'premise: the definition did not read back');

        $selection = [$this->mug->id => 2, $this->tin->id => 1];

        $this->assertSame(
            ProductBundle::BELOW_SELECT_MINIMUM,
            $bundle->refusalForSelection($selection),
            'premise: the engine accepts this selection, so there is no refusal to come back from'
        );

        $this->assertRefused(
            $this->addResponse($this->storeA, $this->parent, $selection),
            ProductBundle::BELOW_SELECT_MINIMUM,
            $bundle
        );

        $html = $this->detailHtml($this->storeA, $this->parent);

        $this->assertSame([
            'selection[' . $this->mug->id . ']=2|min:0|max:4',
            'selection[' . $this->tin->id . ']=1|min:0|max:4',
            'selection[' . $this->pot->id . ']=0|min:0|max:4',
        ], $this->selectionInputs($html), 'the shopper\'s own quantities did not come back');

        /*
         * AND THE READOUT AGREES WITH THE CONTROLS. It is computed from the same map the inputs
         * are, because a count that disagrees with the boxes under it is worse after a refusal than
         * before one -- and a readout left on the definition's defaults would still have said
         * "Items chosen: 0" over two filled boxes.
         */
        $this->assertStringContainsString(
            __('Items chosen: :count', ['count' => 2]),
            $html,
            'the live count did not follow the restored quantities'
        );
        $this->assertStringNotContainsString(__('Items chosen: :count', ['count' => 0]), $html);

        $this->assertTheSameFixtureAccepts([
            $this->mug->id => 2,
            $this->tin->id => 1,
            $this->pot->id => 1,
        ]);
    }

    /**
     * AND IT IS A RESTORE, NOT A STICKY STATE.
     *
     * The flashed input lives for exactly one request, so the NEXT visit to the product page is
     * the definition's own defaults again. Without this half, a view that cached the shopper's
     * numbers -- or a controller that stored them -- would satisfy the case above and quietly offer
     * every later visitor a pre-filled bundle they did not choose.
     */
    #[Test]
    public function test_a_later_visit_shows_the_definitions_own_defaults_again(): void
    {
        $this->rememberFlexible([
            ['product_id' => $this->mug->id, 'min' => 0, 'max' => 4],
            ['product_id' => $this->tin->id, 'min' => 0, 'max' => 4],
        ], 2, 2);

        $this->addResponse($this->storeA, $this->parent, [$this->mug->id => 3]);

        $restored = $this->detailHtml($this->storeA, $this->parent);
        $this->assertStringContainsString('selection[' . $this->mug->id . ']', $restored);
        $this->assertSame([
            'selection[' . $this->mug->id . ']=3|min:0|max:4',
            'selection[' . $this->tin->id . ']=0|min:0|max:4',
        ], $this->selectionInputs($restored), 'premise: nothing was restored, so the second read '
            . 'below would pass whatever the view does');

        $again = $this->detailHtml($this->storeA, $this->parent);

        $this->assertSame([
            'selection[' . $this->mug->id . ']=0|min:0|max:4',
            'selection[' . $this->tin->id . ']=0|min:0|max:4',
        ], $this->selectionInputs($again), 'a later visitor was offered the previous shopper\'s '
            . 'quantities');

        $this->assertStringContainsString(__('Items chosen: :count', ['count' => 0]), $again);
    }

    /**
     * A FIXED MEMBER'S QUANTITY IS THE MERCHANT'S, AND A REFUSAL DOES NOT MOVE IT.
     *
     * The hidden input is "stated and posted, not chosen" -- the badge beside it says what the
     * bundle contains. Echoing a posted quantity back into it would make the page state a bundle
     * the merchant never defined, and the badge and the input would then disagree: the shopper
     * reads 2 and submits 7. So the restore is deliberately flexible-only, and this is the case
     * that holds it that way.
     */
    #[Test]
    public function test_a_refusal_does_not_move_a_fixed_members_stated_quantity(): void
    {
        $this->rememberFixed([
            ['product_id' => $this->mug->id, 'quantity' => 2],
        ]);

        $bundle = (new ProductBundleDefinitions())->forProduct($this->storeA->id, $this->parent->id);
        $this->assertNotNull($bundle, 'premise: the definition did not read back');

        $selection = [$this->mug->id => 7];

        $this->assertSame(
            ProductBundle::ABOVE_MEMBER_MAXIMUM,
            $bundle->refusalForSelection($selection),
            'premise: a fixed member accepts 7, so there is no refusal to re-render from'
        );

        $this->addResponse($this->storeA, $this->parent, $selection);

        $html = $this->detailHtml($this->storeA, $this->parent);

        $this->assertSame(
            ['selection[' . $this->mug->id . ']=2|min:|max:'],
            $this->selectionInputs($html),
            'the fixed member came back at the quantity the shopper posted rather than the one the '
            . 'merchant defined'
        );

        $this->assertStringContainsString(
            __('Quantity: :count', ['count' => 2]),
            $html,
            'the badge no longer states the merchant\'s quantity'
        );
    }

    /**
     * THE SELECTOR IS RESPONSIVE, AND IT IS ASSERTED MOBILE-FIRST RATHER THAN DESCRIBED.
     *
     * The storefront loads the Tailwind runtime JIT CDN, so the layout IS the utility list and
     * there is no stylesheet rule to read instead. What can be measured is the mobile-first shape:
     * each member row stacks by DEFAULT (`flex-col`, the narrow-viewport case) and becomes a row
     * only from the `sm:` breakpoint up. A row that laid out horizontally by default and stacked at
     * a breakpoint would look identical on a desktop screenshot and overflow on a phone, which is
     * why the direction and its breakpoint are asserted separately.
     *
     * AND NOTHING INSIDE THE SELECTOR CARRIES A FIXED PIXEL WIDTH. A `style="width:…px"` or an
     * arbitrary `w-[…px]` utility above a phone viewport is the one thing a utility list can hide
     * from a reader, and it cannot be seen in any of the other cases in this file.
     */
    #[Test]
    public function test_the_selector_lays_out_mobile_first_with_no_fixed_pixel_width(): void
    {
        $this->rememberFlexible([
            ['product_id' => $this->mug->id, 'min' => 0, 'max' => 2],
            ['product_id' => $this->tin->id, 'min' => 0, 'max' => 2],
        ], 1, 2);

        $html = $this->detailHtml($this->storeA, $this->parent);
        [$section, $xpath] = $this->selector($html);

        $this->assertNotNull($section);

        $rows = $xpath->query('.//ul/li', $section);

        $this->assertSame(2, $rows->length, 'premise: the member rows did not render, so a layout '
            . 'assertion over them would be vacuous');

        foreach ($rows as $row) {
            $classes = preg_split('/\s+/', trim($row->getAttribute('class'))) ?: [];

            $this->assertContains('flex-col', $classes, 'a member row does not stack on a narrow '
                . 'viewport, so the quantity control sits beside the product name on a phone');
            $this->assertContains('sm:flex-row', $classes, 'a member row never becomes a row, so '
                . 'the selector is a single column on a desktop screen');
        }

        foreach ($xpath->query('.//*[@style]', $section) as $styled) {
            $this->assertDoesNotMatchRegularExpression(
                '/width\s*:\s*\d{3,}px/i',
                $styled->getAttribute('style'),
                'an element inside the selector carries a fixed pixel width that can overflow a '
                . 'phone viewport'
            );
        }

        $this->assertDoesNotMatchRegularExpression(
            '/\bw-\[\d{3,}px\]/',
            $section->ownerDocument->saveHTML($section),
            'an arbitrary fixed-width utility inside the selector can overflow a phone viewport'
        );
    }

    /**
     * A KEY THAT IS NOT A PRODUCT ID FILLS NOTHING IN.
     *
     * `selection` is caller-supplied on both axes, and PHP's own int cast is lossy in the direction
     * that matters here: `(int) "7abc"` is `7`, so a map posted under a mangled key would come back
     * in the box belonging to product 7. `selectionForRedisplay()` requires the key to BE its own
     * int spelling, and this is what holds that -- the refusal itself is unaffected, because
     * `ProductBundle::refusalForSelection()` sees the posted map and not this one.
     */
    #[Test]
    public function test_a_selection_key_that_is_not_a_product_id_restores_nothing(): void
    {
        $this->rememberFlexible([
            ['product_id' => $this->mug->id, 'min' => 0, 'max' => 4],
            ['product_id' => $this->tin->id, 'min' => 0, 'max' => 4],
        ], 2, 2);

        $response = $this->addResponse($this->storeA, $this->parent, [
            $this->mug->id . 'abc' => 3,
        ]);

        $response->assertSessionHas('error');
        $this->assertSame([], $this->cartRows(), 'a mangled key wrote basket rows');

        $this->assertSame([
            'selection[' . $this->mug->id . ']=0|min:0|max:4',
            'selection[' . $this->tin->id . ']=0|min:0|max:4',
        ], $this->selectionInputs($this->detailHtml($this->storeA, $this->parent)));
    }

    /**
     * THE RESTORED PAGE IS ARABIC TOO, COUNT INCLUDED.
     *
     * The count is a translated sentence with a number in it, and an Arabic store rendering the
     * English one is the half-translated surface the refusal cases above exist to catch. Driven on
     * the Arabic tenant's own products, because the locale comes off the STORE.
     */
    #[Test]
    public function test_an_arabic_store_restores_the_selection_in_arabic(): void
    {
        $parent = $this->product($this->storeB, 'طقم شاي');
        $cup = $this->product($this->storeB, 'كوب');
        $pot = $this->product($this->storeB, 'إبريق');

        $outcome = (new ProductBundleDefinitions())->remember(
            $this->storeB->id,
            $parent->id,
            [
                'kind' => ProductBundle::FLEXIBLE,
                'eligible' => [
                    ['product_id' => $cup->id, 'min' => 0, 'max' => 3],
                    ['product_id' => $pot->id, 'min' => 0, 'max' => 3],
                ],
                'select_min' => 2,
                'select_max' => 2,
            ],
            $this->storeB->created_by
        );
        $this->assertSame('', $outcome, 'premise: the Arabic store\'s definition was refused');

        $this->browser()
            ->from('/' . $this->storeB->slug . '/product/' . $parent->slug)
            ->post('/' . $this->storeB->slug . '/bundle/' . $parent->id . '/add', [
                'selection' => [$cup->id => 2],
            ]);

        $html = $this->detailHtml($this->storeB, $parent);

        $this->assertSame([
            'selection[' . $cup->id . ']=2|min:0|max:3',
            'selection[' . $pot->id . ']=0|min:0|max:3',
        ], $this->selectionInputs($html));

        $this->assertStringContainsString('العناصر المختارة: 1', $html, 'the restored count is not '
            . 'the Arabic sentence');
        $this->assertStringNotContainsString('Items chosen:', $html);
    }
}
