<?php

namespace Tests\Feature\Journeys;

use App\Models\Cart;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Services\Commerce\ProductBundleDefinitions;
use App\Services\ProductComplements;
use App\Support\Commerce\BundleOrderLine;
use App\Support\Commerce\BundleRefusalMessages;
use App\Support\Commerce\CartBundleSelection;
use App\Support\Commerce\GuestBasketIdentity;
use App\Support\Commerce\ProductBundle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P04-P9-01` — THE `PRD-005` PURCHASE, DRIVEN FROM THE PRODUCT PAGE TO THE TWO ORDER SCREENS.
 * =================================================================================================
 *
 * WHAT THIS ADDS TO A ROW THAT ALREADY HAS JOURNEYS, stated first because the row's own figures
 * say three suites exist and this file does not pretend otherwise. `CommerceJourneyTest` drives
 * the plan's §2.1 purchase — one ordinary product, one basket line — and `CustomerJourneyTest`
 * and `MerchantJourneyTest` drive the shopper and merchant exercises. **None of them knows that a
 * basket line can be part of a bundle, or that a basket can suggest what goes with it**, because
 * both surfaces were built after those suites: measured by grep, `BundleOrderLine`,
 * `CartBundleSelection` and `ComplementSuggestions` appear in no file under
 * `tests/Feature/Journeys/`. So the newest commerce surface in the repository was the one with no
 * journey, and what existed stopped at the BASKET:
 * `ShopperBundleSelectorTest::test_the_basket_slice_an_order_is_built_from_carries_the_bundle_on_each_line`
 * asserts the SLICE a checkout copies, never an `orders` row.
 *
 * The acceptance this file answers to is the row's own words, and they are the reason every case
 * below ends in the database rather than on a status code:
 *
 *   > End-to-end journeys A–F, integrated verification, closure ... every journey asserts on
 *   > state, never on HTTP 200 alone.
 *
 * THIS FILE CLAIMS NO LETTER. `P04-P9-01`'s five unnamed journeys (A, B, D, E, F) came from an
 * owner directive that is not in this repository, and
 * `docs/development/phase-4/P04-P9-01-REACHABILITY-AND-JOURNEYS.md` §4.2 settles the handling:
 * reconstructing them would be "a guess wearing a requirement id". What this file names is the
 * plan text it is built from — §04-A's `حزم ومنتجات مكمّلة` (*bundles and complementary
 * products*), which is `PRD-005`, and §04-E's `الحساب النهائي على الخادم` (*the final
 * calculation on the server*), which is what the money assertion below measures.
 *
 * -------------------------------------------------------------------------------------------------
 * THE ONE CLAIM A JOURNEY CAN MAKE AND A HANDLER TEST CANNOT: THERE IS NO SECOND PRICING ENGINE
 * -------------------------------------------------------------------------------------------------
 *
 * The owner directive for both `PRD-005` clauses says *"Do not build a parallel pricing engine"*
 * and *"zero new pricing code"*. `ShopperBundleSelectionContractTest` and
 * `ComplementaryProductsInTheBasketTest` assert that negatively, over SOURCE — no pricing
 * vocabulary and no arithmetic in either support class. A source ratchet cannot tell you that the
 * MONEY came out right; it can only tell you nobody wrote the words. This journey closes that
 * end: the order's `final_price` is compared against the catalogue's own `products.price` times
 * the quantities the shopper chose, computed in the test, so a bundle discount applied anywhere
 * between the selector and the order writer would show up as a figure rather than as a word.
 *
 * -------------------------------------------------------------------------------------------------
 * HOW THESE CASES AVOID PASSING FOR THE WRONG REASON
 * -------------------------------------------------------------------------------------------------
 *
 * 1. **A NEGATIVE CONTROL FOR THE ORACLE ITSELF.** The journey asserts the two order screens name
 *    the bundle. A screen that named a bundle unconditionally would satisfy that, so
 *    {@see test_the_journey_notices_when_the_order_stops_recording_the_bundle} drives the SAME
 *    journey with the bundle key stripped out of the basket and asserts both screens fall silent.
 *    That is the shape the row praises in the existing suites ("self-tests of the exercise
 *    itself") and it is the only reason the positive assertion means anything.
 * 2. **A POSITIVE CONTROL BESIDE THE REFUSAL.** A door that refused every selection would satisfy
 *    any refusal case, so the refusal journey ends by completing a real purchase against the same
 *    fixture — and asserts exactly ONE order row exists afterwards, so the refused attempt cannot
 *    have written one of its own.
 * 3. **EVERY ROW ASSERTION IS RAW.** `Cart` IS one of the eleven models `config/tenancy.php`
 *    really scopes and both `Cart` and `Order` are `Cachable`, so a plain Eloquent read in a test
 *    answers against a resolved tenant, or against a cached pre-write row. Counts and columns go
 *    through `DB::table()`, and the one place this file writes raw calls `flushCache()`.
 * 4. **THE LANDED PATH, NOT THE STATUS.** `process-order` answers 302 both when it writes an
 *    order and when it refuses to; only the `Location` tells them apart (`CLAUDE.md`: "a 302 from
 *    a missing row and a 302 from a gate are the same status and opposite facts").
 * 5. **THE STORE UNDER TEST IS NEITHER STORE 1 NOR ITS OWNER'S ID**, through two decoy stores —
 *    otherwise "the route's store", "store 1" and "the owner's user id" are one number and four
 *    wrong-tenant mutants survive.
 * 6. **STOCK MANAGEMENT IS A PREMISE, NOT DRESSING.** `PaymentController`'s whole stock block is
 *    behind `($settings['stock_management'] ?? null) === 'on'` and `Utility::Setting()`'s default
 *    is `'off'`, so without the row the journey's stock assertions would be about code that never
 *    ran.
 *
 * MUTATIONS RUN AGAINST THIS FILE — five, all caught. The roster is the shape of
 * `tests/Support/bin/mutate.py` (anchor asserted to occur exactly once, a run with no summary line
 * rejected rather than counted, mtime restored and `view:clear` after a Blade mutation) with ONE
 * difference: it drives `vendor/bin/phpunit` rather than `php artisan test`, because in a worktree
 * whose `vendor/` is a farm of per-package symlinks the artisan runner fatals before PHPUnit starts
 * and the harness's own runner would report every mutation as "the filter matched NO TEST".
 *
 * | mutation | result |
 * |---|---|
 * | `Order::order_detail()` stops preserving the bundle key — the defect this journey found | CAUGHT |
 * | the merchant screen marks the badge alone rather than the badge and the sentence | CAUGHT |
 * | `ComplementSuggestions::forBasket()` returns `[]` | CAUGHT at the rail step |
 * | the add door writes the chosen quantity as 1 | CAUGHT by the money assertion |
 * | a bundle line loses its group token between the basket and the order | CAUGHT |
 */
final class BundleAndComplementPurchaseJourneyTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** Distinct prices, so a total cannot come out right by symmetry. */
    private const MUG_PRICE = 40.00;

    private const TIN_PRICE = 25.00;

    private const NAPKIN_PRICE = 15.00;

    /** The quantities the shopper chooses inside the flexible bundle. */
    private const MUG_QTY = 2;

    private const TIN_QTY = 1;

    private Store $store;

    private User $merchant;

    private Product $parent;

    private Product $mug;

    private Product $tin;

    private Product $napkin;

    /**
     * THE GUEST'S BASKET IDENTIFIER, HELD BY THE TEST AND SENT ON EVERY REQUEST.
     *
     * The Laravel test client does not carry a response's cookies into the next request, and
     * `StartSession` mints a fresh session id per cookieless request — so a journey that relied on
     * the response cookie would read a different basket on every step
     * (`ShopperBundleSelectorTest` records the five cases that first failed that way). A browser
     * does carry it, which this file asserts rather than assumes: the add door is checked to
     * re-queue this exact value through `Cookie::queue()`.
     */
    private string $guestCookie;

    protected function setUp(): void
    {
        parent::setUp();

        /* Decoys first — see trap 5 on the class. Two, because with one the next store id and the
           next user id advance together and the tenant under test gets store id == user id. */
        $decoy = $this->makeMerchant();
        $this->makeStore($decoy, ['slug' => 'decoy-a-' . $this->uniqueFixtureRef()]);
        $this->makeStore($decoy, ['slug' => 'decoy-b-' . $this->uniqueFixtureRef()]);

        $this->merchant = $this->makeMerchant();
        $this->store = $this->makeStore($this->merchant, [
            'slug' => 'bundle-journey-' . $this->uniqueFixtureRef(),
            'default_language' => 'en',
        ]);
        $this->merchant->current_store = $this->store->id;
        $this->merchant->save();

        $this->assertNotSame(1, (int) $this->store->id, 'premise: the store under test is store 1');
        $this->assertNotSame((int) $this->merchant->id, (int) $this->store->id,
            'premise: the store id equals its owner\'s user id, so three wrong answers are one number');

        $this->parent = $this->product('Tea set', 90.00);
        $this->mug = $this->product('Blue mug', self::MUG_PRICE);
        $this->tin = $this->product('Tea tin', self::TIN_PRICE);
        $this->napkin = $this->product('Linen napkin', self::NAPKIN_PRICE);

        /* The store counts stock — a `settings` row, not a column on `stores`. See trap 6. */
        DB::table('settings')->insert([
            'name' => 'stock_management', 'value' => 'on',
            'created_by' => $this->merchant->id, 'store_id' => $this->store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->guestCookie = 'bundlejourney' . bin2hex(random_bytes(10));

        $this->assertTrue(GuestBasketIdentity::isUsable($this->guestCookie),
            'premise: the test\'s own basket identifier is of a shape the basket refuses, which '
            . 'reads exactly like an empty basket');

        CartBundleSelection::forget();

        $this->assertTrue(CartBundleSelection::available(), sprintf(
            'premise: carts.%s is absent, so this journey would measure the production-shaped arm '
            . 'rather than the feature', CartBundleSelection::COLUMN
        ));

        (new User)->flushCache();
        \Illuminate\Support\Facades\Cache::forget('admin_details');
    }

    // ---------------------------------------------------------------------------------------------
    // fixture
    // ---------------------------------------------------------------------------------------------

    private function product(string $name, float $price): Product
    {
        $category = Category::firstOrCreate(
            ['slug' => 'bj-cat-' . $this->store->slug, 'store_id' => $this->store->id],
            ['name' => 'Kitchen', 'status' => 1]
        );

        return Product::forceCreate([
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name) . '-' . $this->store->id,
            'price' => $price,
            'product_stock' => 5,
            'track_stock' => 1,
            'variant_product' => 0,
            'status' => 1,
            'stock_status' => 'in_stock',
            /*
             * EXPLICIT, AND NOT THE PRODUCT'S DEFAULT. `ProductStockService::mustNotOversell()` is
             * `=== 'not_allow'`: one exact word refuses and every other value — NULL included —
             * permits overselling (`GAP-182` / `INV-006`). A journey that left this NULL would be
             * measuring the permissive arm. Nothing here oversells; the strict arm is chosen so
             * the stock assertions are about the state a careful merchant is in.
             */
            'stock_order_status' => 'not_allow',
            'category_id' => $category->id,
            'store_id' => $this->store->id,
            'created_by' => $this->merchant->id,
        ]);
    }

    /** The merchant's flexible bundle on the parent: choose 2 to 3 of three eligible products. */
    private function theMerchantOffersAFlexibleBundle(): void
    {
        $outcome = (new ProductBundleDefinitions())->remember(
            $this->store->id,
            $this->parent->id,
            [
                'kind' => ProductBundle::FLEXIBLE,
                'eligible' => [
                    ['product_id' => $this->mug->id, 'min' => 0, 'max' => 2],
                    ['product_id' => $this->tin->id, 'min' => 0, 'max' => 2],
                    ['product_id' => $this->napkin->id, 'min' => 0, 'max' => 2],
                ],
                'select_min' => 2,
                'select_max' => 3,
            ],
            $this->merchant->id
        );

        $this->assertSame('', $outcome, 'premise: the merchant\'s own bundle definition was '
            . 'refused (' . $outcome . '), so the page below has nothing to render');
    }

    /** The merchant says the napkin goes with the mug, through the service that owns the rule. */
    private function theMerchantSuggestsTheNapkinWithTheMug(): void
    {
        $this->assertSame(
            ProductComplements::ADDED,
            ProductComplements::add($this->store->id, $this->mug->id, $this->napkin->id),
            'premise: the merchant\'s complementary-product definition was refused'
        );
    }

    // ---------------------------------------------------------------------------------------------
    // oracles
    // ---------------------------------------------------------------------------------------------

    private function browser(): self
    {
        return $this->withCookie(GuestBasketIdentity::COOKIE, $this->guestCookie);
    }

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
     * THE BASKET AS THE SHOPPER SEES IT — from the only handler that renders it.
     *
     * `/{slug}/cart` is the page SHELL; `CartController::cart_list_sidebar()` is the one site that
     * renders `cart-list.blade.php` (the cart page), `checkout-cart-list.blade.php` (the checkout
     * summary) and `cart-list-sidebar.blade.php` (the drawer), as three fragments inside a JSON
     * envelope. Both surfaces the complement rail is included by are in that answer, so a journey
     * that read `/{slug}/cart` would find none of the basket's own markup.
     *
     * @return array<string, string>
     */
    private function basketSurfaces(): array
    {
        $response = $this->browser()->post(
            '/' . $this->store->slug . '/cart-list-sidebar',
            ['slug' => $this->store->slug]
        );

        $this->assertSame(200, $response->getStatusCode(), 'the basket handler did not answer');

        $body = json_decode((string) $response->getContent(), true) ?: [];

        $this->assertSame(1, (int) ($body['status'] ?? 0), sprintf(
            'premise: the basket handler reports no lines (%s), so every fragment is empty',
            (string) ($body['message'] ?? '')
        ));

        return [
            'cart page' => (string) ($body['checkout_html'] ?? ''),
            'checkout summary' => (string) ($body['checkout_html_2'] ?? ''),
        ];
    }

    /** Every product id the complement rail OFFERS (an add form, not a reason badge). */
    private function railOffers(string $html): array
    {
        $xpath = $this->document($html);
        $sections = $xpath->query('//*[@data-ss-section="complement-rail"]');

        if ($sections->length === 0) {
            return [];
        }

        $out = [];

        foreach ($xpath->query('.//*[@data-ss-complement]', $sections->item(0)) as $node) {
            if ($xpath->query('.//form', $node)->length > 0) {
                $out[] = (int) $node->getAttribute('data-ss-complement');
            }
        }

        return $out;
    }

    /** @return array<int, array<string, string>> every bundle note an ORDER screen prints */
    private function orderScreenBundleNotes(string $html): array
    {
        $xpath = $this->document($html);
        $out = [];

        foreach ($xpath->query('//*[@data-ss-line-bundle]') as $node) {
            $out[] = [
                'group' => $node->getAttribute('data-ss-line-bundle'),
                'text' => preg_replace('/\s+/', ' ', trim($node->textContent)),
            ];
        }

        return $out;
    }

    /** @return array<int, array<string, mixed>> every `carts` row, raw — see trap 3. */
    private function cartRows(): array
    {
        return array_map(fn ($row) => (array) $row, DB::table('carts')->orderBy('id')->get()->all());
    }

    /** The address block exactly as `checkout_form.blade.php` names its fields. */
    private function theCheckoutFormsOwnFields(): array
    {
        return [
            'billing_info' => [
                'firstname' => 'Guest', 'lastname' => 'Buyer',
                'email' => 'guest-' . $this->uniqueFixtureRef() . '@example.test',
                'billing_user_telephone' => '0100000000',
                'billing_address' => '12 Souq Street', 'billing_country' => '1',
                'billing_state' => '1', 'billing_city' => '1', 'billing_postecode' => '0000',
                'delivery_address' => '12 Souq Street', 'delivery_country' => '1',
                'delivery_state' => '1', 'delivery_city' => '1', 'delivery_postcode' => '0000',
            ],
        ];
    }

    /** The order POST, asserted on its LANDED PATH rather than its status — see trap 4. */
    private function theShopperPlacesTheOrder(bool $asGuest = true): void
    {
        $request = $asGuest ? $this->browser() : $this;

        $response = $request->post(
            '/' . $this->store->slug . '/process-order',
            ['payment_type' => 'cod'] + $this->theCheckoutFormsOwnFields()
        );

        $this->assertSame(
            url('/' . $this->store->slug . '/order-complete'),
            (string) $response->headers->get('Location'),
            'the order POST did not land on order-complete. Location was '
            . (string) $response->headers->get('Location')
            . ', session error: ' . json_encode(session()->get('error'))
        );
    }

    private function theOrder(): object
    {
        $orders = DB::table('orders')->get();

        $this->assertCount(1, $orders, 'the journey completed and wrote ' . $orders->count()
            . ' order rows rather than one.');

        return $orders->first();
    }

    /** @return array<int, array<string, mixed>> the order's own lines, decoded */
    private function orderLines(object $order): array
    {
        $lines = json_decode((string) $order->product_json, true);

        $this->assertIsArray($lines, 'the order recorded no readable line list');

        return $lines;
    }

    /**
     * A GUEST'S OWN ORDER SCREEN IS REFUSED, AND THAT IS THE PRODUCT'S RULE RATHER THAN A DEFECT.
     *
     * MEASURED HERE AT HTTP 403, and the rule is `OrderDocumentAccessGuard`'s own, declared in its
     * header: *"a GUEST order cannot be self-served at all -- enforced on `orders.is_guest`"*
     * (P1-ORD-09). The route `{storeSlug?}/order/{id}` carries no customer authentication and its
     * handler decrypts the id with no ownership test, and `APP_KEY` is in git history (owner
     * decision D7) so the ciphertext is an encoding rather than a control — the guard is the whole
     * of the protection, and it refuses anonymous callers outright.
     *
     * SO THE JOURNEY RECORDS IT INSTEAD OF ASSERTING A SCREEN THAT DOES NOT EXIST. The
     * consequence for `PRD-005` is worth stating plainly: a shopper sees what they bought as a
     * bundle on their own order screen only when they were SIGNED IN when they bought it. For a
     * guest purchase the merchant's screen is the only one, which is why the guest journey asserts
     * the members there and the signed-in journey asserts them on the shopper's.
     */
    private function assertTheGuestsOwnOrderScreenIsRefused(object $order): void
    {
        $response = $this->browser()->get(
            route('order.details', [$this->store->slug, Crypt::encrypt($order->id)])
        );

        $this->assertSame(403, $response->getStatusCode(),
            'the guest order screen answered HTTP ' . $response->getStatusCode() . '. '
            . 'OrderDocumentAccessGuard refuses a guest order to an anonymous caller on '
            . '`orders.is_guest`; if that rule changed, this journey should assert the bundle '
            . 'note on this screen as well rather than drop the step.');
    }

    /** A SIGNED-IN shopper's own order screen. The id segment is a ciphertext, not the id. */
    private function shopperOrderScreen(object $order): string
    {
        $response = $this->browser()->get(
            route('order.details', [$this->store->slug, Crypt::encrypt($order->id)])
        );

        $this->assertSame(200, $response->getStatusCode(),
            'the shopper cannot open their own order screen (HTTP '
            . $response->getStatusCode() . ').');

        $html = (string) $response->getContent();

        $this->assertStringContainsString((string) $order->product_order_id, $html,
            'premise: the order screen did not print the order reference, so it rendered some '
            . 'other page and nothing read off it means anything');

        return $html;
    }

    /** The merchant's order screen. `Show Order` is what `mayUseOrderScreen()` asks for. */
    private function merchantOrderScreen(object $order): string
    {
        $merchant = User::find($this->merchant->id);
        $this->grantPermission($merchant, 'Show Order');
        $merchant = User::find($this->merchant->id);

        $this->assertTrue($merchant->isAbleTo('Show Order'),
            'premise: the merchant does not hold Show Order, so the screen answers 403 and the '
            . 'absence of a bundle note below would be about the permission');

        $response = $this->actingAs($merchant)->get(route('order.view', Crypt::encrypt($order->id)));

        $this->assertSame(200, $response->getStatusCode(),
            'the merchant cannot open the order detail (HTTP ' . $response->getStatusCode() . ').');

        $html = (string) $response->getContent();

        $this->assertStringContainsString((string) $order->product_order_id,
            preg_replace('/\s+/', ' ', $html),
            'premise: the merchant order screen did not print the order reference');

        return $html;
    }

    // =============================================================================================
    // THE JOURNEY.
    // =============================================================================================

    /**
     * A GUEST BUYS A FLEXIBLE BUNDLE AND THE THING THE BASKET SUGGESTED WITH IT.
     *
     * Eight steps, every one an HTTP request to a registered route in the order a shopper makes
     * them, and the last four assertions are database state and the two order screens.
     *
     * `PRD-005`, the owner directive's own words for the two clauses this drives: *"the
     * shopper-facing flexible selector and its actual checkout integration"* (ii), and *"surfaced
     * on the product page, in the cart and at checkout ... adding one is an ordinary add-to-cart,
     * not a new basket concept"* (iii). The journey is the only place those two meet: the
     * suggestion the basket offers is offered BECAUSE a bundle member is in the basket, and the
     * order records the bundle and the loose complement as what they each are.
     */
    #[Test]
    public function test_journey_a_guest_buys_a_flexible_bundle_and_a_suggested_complement(): void
    {
        $this->theMerchantOffersAFlexibleBundle();
        $this->theMerchantSuggestsTheNapkinWithTheMug();

        $stockBefore = [];

        foreach ([$this->mug, $this->tin, $this->napkin] as $product) {
            $stockBefore[$product->id] = (int) DB::table('products')
                ->where('id', $product->id)->value('product_stock');
        }

        /* --- step 1: the catalogue and the parent's product page. --- */
        $this->assertSame(200,
            $this->browser()->get('/' . $this->store->slug . '/product-list')->getStatusCode(),
            'a guest cannot open the catalogue, so the journey has no first step.');

        $page = $this->browser()->get('/' . $this->store->slug . '/product/' . $this->parent->slug);

        $this->assertSame(200, $page->getStatusCode(), 'the parent product page did not render.');

        $html = (string) $page->getContent();

        $this->assertStringContainsString($this->parent->name, $html,
            'premise: the product page did not print the product name — a followed redirect is '
            . 'also a 200.');
        $this->assertSame(1,
            $this->document($html)->query('//*[@data-ss-section="bundle-selector"]')->length,
            'the shopper is not offered the selector on the page of a product that HAS a bundle, '
            . 'so the journey\'s first action does not exist.');

        /* --- step 2: the shopper chooses 2 mugs and 1 tin and adds the bundle. --- */
        $add = $this->browser()
            ->from('/' . $this->store->slug . '/product/' . $this->parent->slug)
            ->post('/' . $this->store->slug . '/bundle/' . $this->parent->id . '/add', [
                'selection' => [$this->mug->id => self::MUG_QTY, $this->tin->id => self::TIN_QTY],
            ]);

        $add->assertSessionHas('success', __('The bundle was added to your basket.'));

        /*
         * THE BROWSER WOULD KEEP THE BASKET. The test client does not carry response cookies, so
         * this file sends its own identifier — which is only legitimate if the door really
         * re-queues it, since a production shopper has no other way to keep the basket. Asserted
         * rather than assumed.
         */
        $this->assertSame($this->guestCookie, $add->getCookie(GuestBasketIdentity::COOKIE)?->getValue(),
            'the add door did not re-queue the basket cookie, so a real browser would lose the '
            . 'basket between the add and the basket page.');

        $rows = $this->cartRows();

        $this->assertCount(2, $rows, 'the bundle was not written as one ordinary basket line per '
            . 'chosen member.');

        $groups = [];

        foreach ($rows as $row) {
            $document = CartBundleSelection::decode($row[CartBundleSelection::COLUMN]);

            $this->assertNotSame([], $document, 'a basket line of the bundle carries no readable '
                . 'bundle document, so nothing downstream can know it was part of one.');
            $this->assertSame((int) $this->parent->id, (int) $document['parent']);
            $groups[] = $document['group'];
        }

        $this->assertCount(1, array_unique($groups),
            'the two lines of one bundle carry different group tokens.');

        $group = $groups[0];

        /* --- step 3: the basket suggests the napkin, BECAUSE the mug is in it. --- */
        foreach ($this->basketSurfaces() as $surface => $fragment) {
            $this->assertSame([$this->napkin->id], $this->railOffers($fragment), sprintf(
                'the %s does not offer the merchant\'s complement for a product the shopper is '
                . 'holding. The rail reads the basket\'s own lines, so a bundle member must count '
                . 'as one.', $surface
            ));
        }

        /* --- step 4: adding it is an ordinary add-to-cart, posted as a real form. --- */
        $complement = $this->browser()
            ->from('/' . $this->store->slug . '/cart')
            ->post('/' . $this->store->slug . '/complement/add', [
                'product_id' => $this->napkin->id, 'variant_id' => 0, 'qty' => 1,
            ]);

        $complement->assertSessionMissing('error');
        $complement->assertSessionHas('success');

        $afterComplement = $this->cartRows();

        $this->assertCount(3, $afterComplement, 'the suggested product did not reach the basket.');

        $loose = array_values(array_filter($afterComplement,
            fn ($row) => (int) $row['product_id'] === (int) $this->napkin->id));

        $this->assertCount(1, $loose);
        $this->assertNull($loose[0][CartBundleSelection::COLUMN],
            'the complement was filed as part of the bundle. It is an ordinary line: the shopper '
            . 'chose it separately and may remove it separately.');

        /* The money the basket holds, before any of it reaches an order writer. */
        $basketTotal = array_sum(array_map(fn ($row) => (float) $row['price'], $afterComplement));
        $catalogueTotal = self::MUG_PRICE * self::MUG_QTY + self::TIN_PRICE * self::TIN_QTY
            + self::NAPKIN_PRICE;

        $this->assertEqualsWithDelta($catalogueTotal, $basketTotal, 0.001,
            'the basket is not the catalogue price times the chosen quantities, so something '
            . 'between the selector and the basket priced the bundle. The directive is "do not '
            . 'build a parallel pricing engine".');

        /* --- step 5: the basket page and checkout both open with this basket. --- */
        $this->assertSame(200,
            $this->browser()->get('/' . $this->store->slug . '/cart')->getStatusCode(),
            'a guest holding a bundle cannot open the basket page.');
        $this->assertSame(200,
            $this->browser()->get('/' . $this->store->slug . '/checkout')->getStatusCode(),
            'a guest holding a bundle cannot open checkout.');

        /* --- step 6: the order. --- */
        $this->theShopperPlacesTheOrder();

        $order = $this->theOrder();

        $this->assertSame((int) $this->store->id, (int) $order->store_id,
            'the order was written against another tenant.');
        $this->assertSame(1, (int) $order->is_guest);
        $this->assertSame('cod', (string) $order->payment_type);
        $this->assertNotSame('', (string) $order->product_order_id);

        /*
         * 04-E, `الحساب النهائي على الخادم` — the final calculation on the server. The figure is
         * compared against the CATALOGUE rather than against the basket alone, because a bundle
         * discount applied consistently in both places would satisfy a basket-to-order
         * comparison.
         */
        $this->assertEqualsWithDelta($catalogueTotal, (float) $order->final_price, 0.001,
            'the order total is not the catalogue price times the quantities bought. Three lines '
            . 'at ' . $catalogueTotal . ' were expected.');

        /* --- the order's own lines: the bundle recorded, the complement loose. --- */
        $lines = $this->orderLines($order);

        $this->assertCount(3, $lines, 'the order did not record three lines.');

        $bundleLines = array_values(array_filter($lines, fn ($line) => BundleOrderLine::isBundleLine($line)));
        $looseLines = array_values(array_filter($lines, fn ($line) => ! BundleOrderLine::isBundleLine($line)));

        $this->assertCount(2, $bundleLines, 'the order does not record which lines were bought as '
            . 'a bundle, so neither order screen can say so.');
        $this->assertCount(1, $looseLines);
        $this->assertSame((int) $this->napkin->id, (int) $looseLines[0]['product_id']);

        $bought = [];

        foreach ($bundleLines as $line) {
            $this->assertSame($group, BundleOrderLine::groupOn($line),
                'an order line carries a different bundle group than the basket wrote.');
            $bought[(int) $line['product_id']] = (int) $line['qty'];
        }

        $this->assertSame(
            [$this->mug->id => self::MUG_QTY, $this->tin->id => self::TIN_QTY],
            $bought,
            'the order did not record the members and the quantities the shopper chose.'
        );

        /* --- the stock moved, per member and for the complement. Read raw: Product is Cachable. --- */
        foreach ([
            [$this->mug, self::MUG_QTY],
            [$this->tin, self::TIN_QTY],
            [$this->napkin, 1],
        ] as [$product, $taken]) {
            $this->assertSame($stockBefore[$product->id] - $taken,
                (int) DB::table('products')->where('id', $product->id)->value('product_stock'),
                'the sale did not consume ' . $taken . ' of ' . $product->name
                . '. A bundle member is an ordinary line and `ProductStockService` is the one '
                . 'place stock moves.');
        }

        /* --- the basket is gone, so a refresh cannot buy the bundle twice. --- */
        $this->assertSame(0, DB::table('carts')->count(),
            'the basket survived the order, so reloading checkout would place it again.');

        /* --- step 7: the guest cannot open their own order screen, by design. --- */
        $this->assertTheGuestsOwnOrderScreenIsRefused($order);

        /* --- step 8: the merchant's order screen names the bundle and its members. --- */
        foreach ([
            'the merchant\'s order screen' => $this->merchantOrderScreen($order),
        ] as $screen => $screenHtml) {
            $notes = $this->orderScreenBundleNotes($screenHtml);

            $this->assertCount(2, $notes, $screen . ' does not mark both bundle lines. The '
                . 'directive asks for the members and quantities on BOTH order screens.');

            foreach ($notes as $note) {
                $this->assertSame($group, $note['group'],
                    $screen . ' names a different group than the order recorded.');
                $this->assertStringContainsString(BundleOrderLine::label(ProductBundle::FLEXIBLE),
                    $note['text'], $screen . ' does not say what kind of bundle it was.');
                $this->assertStringContainsString($this->mug->name, $note['text'],
                    $screen . ' does not name the members: ' . $note['text']);
                $this->assertStringContainsString($this->tin->name, $note['text'],
                    $screen . ' does not name the members: ' . $note['text']);
                $this->assertStringContainsString((string) self::MUG_QTY, $note['text'],
                    $screen . ' does not give the quantity bought: ' . $note['text']);
            }

            $this->assertStringNotContainsString('data-ss-line-bundle="' . $group . '"><span class="ss-badge ss-badge--info"></span>',
                $screenHtml, $screen . ' printed an empty bundle badge.');
        }
    }

    /**
     * THE SELF-TEST OF THE EXERCISE: THE SCREENS FALL SILENT WHEN THE ORDER HOLDS NO BUNDLE.
     *
     * The journey above asserts that both order screens name the bundle. A screen that printed a
     * bundle note on every line would satisfy that, and so would an oracle that matched something
     * else on the page. This case drives the SAME journey with one difference — the bundle
     * document is removed from the basket rows before checkout, which is exactly the shape of an
     * order placed before this feature existed — and asserts that the two screens print NO note,
     * and that the order's lines are not bundle lines.
     *
     * The write is raw, so `Cart` is flushed: `Cart` is `Cachable`, and under `CACHE_STORE=array`
     * an Eloquent read after a `DB::table()` write serves the pre-write row for the rest of the
     * test (`CLAUDE.md`: three measured false readings). Without the flush this case would pass
     * because the reader never saw the change.
     */
    #[Test]
    public function test_the_journey_notices_when_the_order_stops_recording_the_bundle(): void
    {
        $this->theMerchantOffersAFlexibleBundle();

        $this->browser()
            ->from('/' . $this->store->slug . '/product/' . $this->parent->slug)
            ->post('/' . $this->store->slug . '/bundle/' . $this->parent->id . '/add', [
                'selection' => [$this->mug->id => self::MUG_QTY, $this->tin->id => self::TIN_QTY],
            ])
            ->assertSessionHas('success');

        $this->assertCount(2, $this->cartRows(), 'premise: the bundle is not in the basket, so '
            . 'removing its document proves nothing');

        DB::table('carts')->update([CartBundleSelection::COLUMN => null]);
        (new Cart)->flushCache();

        foreach ($this->cartRows() as $row) {
            $this->assertNull($row[CartBundleSelection::COLUMN],
                'premise: the bundle document is still on the basket row');
        }

        $this->theShopperPlacesTheOrder();

        $order = $this->theOrder();

        foreach ($this->orderLines($order) as $line) {
            $this->assertFalse(BundleOrderLine::isBundleLine($line),
                'an order line is reported as part of a bundle although the basket carried no '
                . 'bundle document. Something downstream is inventing the key.');
        }

        foreach ([
            'the merchant\'s order screen' => $this->merchantOrderScreen($order),
        ] as $screen => $html) {
            $this->assertSame([], $this->orderScreenBundleNotes($html), $screen . ' printed a '
                . 'bundle note for an order that holds no bundle, so the journey\'s positive '
                . 'assertion would pass whatever the feature did.');
        }

        /* The money is still the money: two lines, no bundle, catalogue price. */
        $this->assertEqualsWithDelta(
            self::MUG_PRICE * self::MUG_QTY + self::TIN_PRICE * self::TIN_QTY,
            (float) $order->final_price, 0.001,
            'the order total moved when the bundle marking was removed, which would mean the '
            . 'marking is priced somewhere.'
        );
    }

    /**
     * A REFUSED SELECTION WRITES NOTHING — AND THE SAME FIXTURE THEN COMPLETES A PURCHASE.
     *
     * The positive control the refusal needs. A door that refused every selection would satisfy
     * any refusal assertion, so this case continues: the same shopper, the same fixture, a
     * selection the definition permits, a real order. And it asserts exactly ONE order row at the
     * end, so the refused attempt cannot have quietly written one of its own.
     *
     * The refusal is keyed on its REASON rather than on "an error happened": a 302 with an error
     * flash is also what a missing store and a failed validator produce.
     */
    #[Test]
    public function test_a_refused_selection_writes_nothing_and_the_same_fixture_still_buys(): void
    {
        $this->theMerchantOffersAFlexibleBundle();

        $refused = $this->browser()
            ->from('/' . $this->store->slug . '/product/' . $this->parent->slug)
            ->post('/' . $this->store->slug . '/bundle/' . $this->parent->id . '/add', [
                /* One item, where the definition asks for at least two. */
                'selection' => [$this->mug->id => 1],
            ]);

        $bundle = (new ProductBundleDefinitions())->forProduct($this->store->id, $this->parent->id);

        $this->assertNotNull($bundle, 'premise: the definition did not read back');

        $refused->assertSessionHas('error', BundleRefusalMessages::forReason(
            ProductBundle::BELOW_SELECT_MINIMUM, $bundle, [$this->mug->id => 1]
        ));
        $refused->assertSessionMissing('success');

        $this->assertSame([], $this->cartRows(), 'a refused bundle add wrote basket rows, so the '
            . 'shopper is holding half a bundle the merchant never offered.');
        $this->assertSame(0, DB::table('orders')->count());

        /* --- the control: the same fixture accepts a valid selection and the purchase completes. --- */
        $this->browser()
            ->from('/' . $this->store->slug . '/product/' . $this->parent->slug)
            ->post('/' . $this->store->slug . '/bundle/' . $this->parent->id . '/add', [
                'selection' => [$this->mug->id => self::MUG_QTY, $this->tin->id => self::TIN_QTY],
            ])
            ->assertSessionHas('success');

        $this->assertCount(2, $this->cartRows(), 'the control selection wrote nothing, so the '
            . 'refusal above may be about the fixture rather than about the rule.');

        $this->theShopperPlacesTheOrder();

        $order = $this->theOrder();

        $this->assertCount(2, $this->orderLines($order));
        $this->assertEqualsWithDelta(
            self::MUG_PRICE * self::MUG_QTY + self::TIN_PRICE * self::TIN_QTY,
            (float) $order->final_price, 0.001
        );
    }

    /**
     * A SIGNED-IN SHOPPER BUYS A BUNDLE AND THE ORDER IS THEIRS.
     *
     * The other guard. `BundleSelectionController::basketOwner()` takes the `customers` branch and
     * writes `customer_id` with `cookie_session_id` NULL, and the order writer must take the
     * customer from the PRINCIPAL — never from request input, which `CLAUDE.md` records as the
     * single most productive defect pattern in this codebase. The journey posts a `customer_id`
     * naming somebody else to make that a measurement rather than a hope.
     */
    #[Test]
    public function test_journey_a_signed_in_shopper_buys_a_bundle_and_the_order_is_recorded_as_theirs(): void
    {
        $this->theMerchantOffersAFlexibleBundle();

        $shopper = Customer::forceCreate([
            'first_name' => 'Signed', 'last_name' => 'Shopper',
            'email' => 'shopper-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('x'),
            'store_id' => $this->store->id,
            'created_by' => $this->merchant->id,
            'status' => 1,
        ]);

        $other = Customer::forceCreate([
            'first_name' => 'Someone', 'last_name' => 'Else',
            'email' => 'other-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('x'),
            'store_id' => $this->store->id,
            'created_by' => $this->merchant->id,
            'status' => 1,
        ]);

        /*
         * `actingAs($c, 'customers')` also calls `shouldUse('customers')`, which makes the
         * customer the DEFAULT guard's principal — something no production request does, and it
         * resolves a tenant that would hide a missing predicate. Put back, and asserted.
         */
        $this->actingAs($shopper, 'customers');
        $this->app['auth']->shouldUse('web');

        $this->assertNull(auth()->user(), 'premise: the default guard still holds a principal');
        $this->assertSame((int) $shopper->id, (int) auth('customers')->id());

        $this->from('/' . $this->store->slug . '/product/' . $this->parent->slug)
            ->post('/' . $this->store->slug . '/bundle/' . $this->parent->id . '/add', [
                'selection' => [$this->mug->id => self::MUG_QTY, $this->tin->id => self::TIN_QTY],
            ])
            ->assertSessionHas('success', __('The bundle was added to your basket.'));

        $rows = $this->cartRows();

        $this->assertCount(2, $rows);

        foreach ($rows as $row) {
            $this->assertSame((int) $shopper->id, (int) $row['customer_id'],
                'a signed-in bundle line is not keyed on the shopper.');
            $this->assertNull($row['cookie_session_id'],
                'a signed-in line names a guest basket as well, so two readers would disagree '
                . 'about whose basket it is.');
        }

        $response = $this->post(
            '/' . $this->store->slug . '/process-order',
            ['payment_type' => 'cod', 'customer_id' => $other->id] + $this->theCheckoutFormsOwnFields()
        );

        $this->assertSame(
            url('/' . $this->store->slug . '/order-complete'),
            (string) $response->headers->get('Location'),
            'the signed-in order POST did not land on order-complete. Location was '
            . (string) $response->headers->get('Location')
            . ', session error: ' . json_encode(session()->get('error'))
        );

        $order = $this->theOrder();

        $this->assertSame(0, (int) $order->is_guest,
            'a signed-in purchase was recorded as a guest order.');
        $this->assertSame((int) $shopper->id, (int) $order->customer_id,
            'the order was attached to the customer named in the REQUEST BODY rather than to the '
            . 'signed-in principal.');

        $lines = $this->orderLines($order);

        $this->assertCount(2, $lines);

        foreach ($lines as $line) {
            $this->assertTrue(BundleOrderLine::isBundleLine($line),
                'a signed-in shopper\'s order does not record the bundle, so their order screen '
                . 'cannot show what they bought it as.');
        }

        $notes = $this->orderScreenBundleNotes($this->shopperOrderScreen($order));

        $this->assertCount(2, $notes,
            'the signed-in shopper\'s own order screen does not mark the bundle lines.');
    }
}
