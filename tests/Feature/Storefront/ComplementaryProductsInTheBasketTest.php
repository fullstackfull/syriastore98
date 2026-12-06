<?php

namespace Tests\Feature\Storefront;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use App\Services\ProductComplements;
use App\Support\Commerce\ComplementSuggestions;
use App\Support\Commerce\GuestBasketIdentity;
use App\Support\Commerce\SaleAvailability;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `PRD-005` CLAUSE (iii) — COMPLEMENTARY PRODUCTS WHERE THE SHOPPER ACTUALLY BUYS: THE BASKET AND
 * THE CHECKOUT SUMMARY.
 * =================================================================================================
 *
 * WHAT WAS ALREADY THERE, measured before anything was written and recorded here because the
 * reassignment expected otherwise: the merchant screen, the storage AND the product-page grid all
 * existed — `HomeController::product_detail()` has called `ProductComplements::forStorefront()`
 * since `PRD-005`'s first slice, and `ComplementaryProductsOnProductPageTest` drives it. So the
 * gap was not "no shopper leg"; it was **two surfaces and one fact**:
 *
 *   * the basket and the checkout summary never mentioned a complement at all, so a suggestion
 *     only ever reached a shopper on the page of the product they had already decided to buy;
 *   * and nothing said whether a suggested item could be BOUGHT. The grid printed a working
 *     "Add to cart" button for an out-of-stock item, so the shopper learned by clicking.
 *
 * This file drives both. `ComplementaryProductsOnProductPageTest` keeps the product-page cases and
 * is untouched; the one product-page case here is the availability marking, which is new.
 *
 * -------------------------------------------------------------------------------------------------
 * HOW THESE CASES AVOID PASSING FOR THE WRONG REASON
 * -------------------------------------------------------------------------------------------------
 *
 * 1. **THE BASKET IS NOT RENDERED BY `/{slug}/cart`.** That is a shell;
 *    `CartController::cart_list_sidebar()` is the only site that renders `cart-list.blade.php` and
 *    `checkout-cart-list.blade.php`, as HTML fragments inside a JSON envelope. Measured in this
 *    lane the hard way — three cases of a sibling suite first read as a missing feature.
 *    {@see basketSurfaces()} drives that handler and returns both fragments, so every case here
 *    asserts BOTH surfaces rather than whichever one happened to be reachable.
 *
 * 2. **EVERY ROW ASSERTION IS RAW.** `Cart` IS in `config/tenancy.php`'s `scoped_models`, so a
 *    `Cart::where(...)` in a test answers against whichever tenant happens to be resolved rather
 *    than against the table — `CLAUDE.md` records a cart test that reported a store-B row deleted
 *    while the raw table still held it.
 *
 * 3. **EVERY ABSENCE CASE HAS A POSITIVE CONTROL.** A rail that rendered nothing would satisfy
 *    "not suggested", "not duplicated" and "nothing for an empty definition" all at once, so each
 *    of those drives a second fixture in which the rail DOES appear.
 *
 * 4. **THE ADD DOOR IS ASSERTED BY THE ROW IT WROTE, NOT BY ITS FLASH.** A flash is this lane's
 *    own sentence; the basket row is the product. And the refusal cases assert that NOTHING was
 *    written, because a door that refuses while writing is worse than one that accepts.
 *
 * 5. **A SHOPPER SIGNED IN WITH `actingAs($c, 'customers')` IS NOT A PRODUCTION SHOPPER** — it also
 *    makes `customers` the default guard, which `getCurrentStore()` and `StoreScope` read, so a
 *    tenant resolves that never resolves in production. {@see asAShopper()} puts `web` back and
 *    asserts it is empty.
 *
 * 6. **NEITHER STORE UNDER TEST IS STORE 1, AND NEITHER STORE'S ID IS ITS OWNER'S** — two
 *    throwaway tenants are built first, so "the route's store", "store 1" and "its owner's id" are
 *    three different numbers and a wrong-store mutant cannot survive by coincidence.
 */
class ComplementaryProductsInTheBasketTest extends TestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private Store $storeA;

    private Store $storeB;

    private Product $phone;

    private Product $case;

    private Product $charger;

    private string $guestCookie;

    protected function setUp(): void
    {
        parent::setUp();

        /* `CLAUDE.md` §6: with `APP_DEBUG` on the debug bar injects nodes a DOM census counts. The
           setting is the control, never a subtracted constant. */
        config(['app.debug' => false]);

        $this->makeTenant('cb-burn-one', 'en');
        $this->makeTenant('cb-burn-two', 'en');

        $this->storeA = $this->makeTenant('cb-store-a', 'en')[1];
        $this->storeB = $this->makeTenant('cb-store-b', 'ar')[1];

        $this->phone = $this->product($this->storeA, 'Grey phone');
        $this->case = $this->product($this->storeA, 'Leather case');
        $this->charger = $this->product($this->storeA, 'Fast charger');

        $this->guestCookie = 'complementbasket' . bin2hex(random_bytes(8));

        $this->assertTrue(
            GuestBasketIdentity::isUsable($this->guestCookie),
            'premise: the test\'s own guest identifier is of a shape the basket refuses'
        );

        $this->assertTrue(
            ProductComplements::available(),
            'premise: product_complements is absent, so every case here would be measuring the '
            . 'feature\'s absence rather than the feature'
        );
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
            ['slug' => 'cb-cat-' . $store->slug, 'store_id' => $store->id],
            ['name' => 'Phones ' . $store->slug, 'status' => 1]
        );

        return Product::forceCreate(array_merge([
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name) . '-' . $store->id,
            'price' => 100.00,
            'product_stock' => 7,
            'track_stock' => 0,
            'variant_product' => 0,
            'status' => 1,
            'stock_status' => 'in_stock',
            'category_id' => $category->id,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ], $overrides));
    }

    /** The merchant says `$complement` goes with `$parent`, through the service that owns the rule. */
    private function suggest(Store $store, Product $parent, Product $complement): void
    {
        $this->assertSame(
            ProductComplements::ADDED,
            ProductComplements::add($store->id, $parent->id, $complement->id),
            'premise: the merchant\'s own definition was refused, so the fixture is not what this '
            . 'case says it is'
        );
    }

    /** A guest basket line, planted raw: this file is about the RAIL, not about the add path. */
    private function basketLine(Product $product, int $qty = 1): void
    {
        DB::table('carts')->insert([
            'customer_id' => 0,
            'product_id' => $product->id,
            'variant_id' => 0,
            'qty' => $qty,
            'price' => 100 * $qty,
            'store_id' => $product->store_id,
            'cookie_session_id' => $this->guestCookie,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** The store counts stock — a `settings` row, which is where `SaleAvailability` really reads it. */
    private function storeCountsStock(Store $store): void
    {
        Setting::forceCreate([
            'store_id' => $store->id,
            'name' => 'stock_management',
            'value' => 'on',
            'created_by' => $store->created_by,
        ]);

        $this->assertTrue(
            SaleAvailability::storeCountsStock($store),
            'premise: the store still does not count stock, so an out-of-stock suggestion is '
            . 'sellable and the case proves nothing'
        );
    }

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

    private function browser(): self
    {
        return $this->withCookie(GuestBasketIdentity::COOKIE, $this->guestCookie);
    }

    /**
     * THE TWO RENDERED BASKET SURFACES — see trap 1 on the class.
     *
     * @return array<string, string>
     */
    private function basketSurfaces(Store $store, bool $expectLines = true): array
    {
        $response = $this->browser()->post('/' . $store->slug . '/cart-list-sidebar', ['slug' => $store->slug]);

        $this->assertSame(200, $response->getStatusCode(), 'the basket handler did not answer');

        $body = json_decode((string) $response->getContent(), true) ?: [];

        if ($expectLines) {
            $this->assertSame(1, (int) ($body['status'] ?? 0), sprintf(
                'premise: the basket handler reports no lines (%s), so both fragments are empty',
                (string) ($body['message'] ?? '')
            ));
        }

        return [
            'cart page' => (string) ($body['checkout_html'] ?? ''),
            'checkout summary' => (string) ($body['checkout_html_2'] ?? ''),
        ];
    }

    /** @return list<int> the product ids the rail offers, in document order */
    private function railIds(string $html): array
    {
        $xpath = $this->document($html);
        $sections = $xpath->query('//*[@data-ss-section="complement-rail"]');

        if ($sections->length === 0) {
            return [];
        }

        $out = [];

        foreach ($xpath->query('.//*[@data-ss-complement]', $sections->item(0)) as $node) {
            $out[] = (int) $node->getAttribute('data-ss-complement');
        }

        return $out;
    }

    /** @return list<string> every `product_id` the rail's add forms post, in document order */
    private function railAddableIds(string $html): array
    {
        $xpath = $this->document($html);
        $sections = $xpath->query('//*[@data-ss-section="complement-rail"]');

        if ($sections->length === 0) {
            return [];
        }

        $out = [];

        foreach ($xpath->query('.//form//input[@name="product_id"]', $sections->item(0)) as $input) {
            $out[] = $input->getAttribute('value');
        }

        return $out;
    }

    /** @return array<int, array<string, mixed>> */
    private function cartRows(): array
    {
        return array_map(fn ($row) => (array) $row, DB::table('carts')->orderBy('id')->get()->all());
    }

    // ---------------------------------------------------------------------------------------------
    // the rail — presence and absence
    // ---------------------------------------------------------------------------------------------

    /**
     * THE MERCHANT'S SUGGESTION FOR A BASKET LINE IS OFFERED ON BOTH BASKET SURFACES.
     *
     * The case the whole clause exists for, and it asserts the `because` sentence too: a rail that
     * showed four products with no statement of what they go with is a random strip, which is
     * exactly what `PRD-005` exists to replace (`packages/workdo/FrequentlyProduct` renders the
     * same category in random order on every page view).
     */
    #[Test]
    public function test_the_basket_offers_what_the_merchant_said_goes_with_its_lines(): void
    {
        $this->suggest($this->storeA, $this->phone, $this->case);
        $this->basketLine($this->phone);

        foreach ($this->basketSurfaces($this->storeA) as $surface => $html) {
            $this->assertSame([$this->case->id], $this->railIds($html), 'the ' . $surface . ' does not offer the suggestion');
            $this->assertStringContainsString('Leather case', $html, $surface);
            $this->assertStringContainsString(
                __('Goes with your :name', ['name' => 'Grey phone']),
                $html,
                'the ' . $surface . ' offers the item without saying what it goes with'
            );
        }
    }

    /**
     * NOTHING RENDERS WHEN THE MERCHANT HAS CHOSEN NOTHING — with a positive control.
     *
     * The absence half, driven on a store that HAS products and HAS a basket, so it cannot pass
     * because the fixture is empty. The control is the same request after one definition is added.
     */
    #[Test]
    public function test_the_rail_is_absent_entirely_when_the_merchant_has_chosen_nothing(): void
    {
        $this->basketLine($this->phone);

        foreach ($this->basketSurfaces($this->storeA) as $surface => $html) {
            $this->assertSame(
                0,
                $this->document($html)->query('//*[@data-ss-section="complement-rail"]')->length,
                'the ' . $surface . ' rendered a suggestions section with no suggestions in it'
            );
        }

        // THE CONTROL: the same basket, the same request, one definition.
        $this->suggest($this->storeA, $this->phone, $this->case);

        foreach ($this->basketSurfaces($this->storeA) as $surface => $html) {
            $this->assertSame([$this->case->id], $this->railIds($html), $surface);
        }
    }

    /**
     * WHAT IS ALREADY IN THE BASKET IS NOT SUGGESTED BACK.
     *
     * Two reasons and both are product reasons: suggesting what the shopper is holding reads as a
     * shop that is not paying attention, and adding it would put a second line of the same product
     * beside the first. The charger is the positive control in the same request — one suggestion
     * is held, the other is not, and only one may appear.
     */
    #[Test]
    public function test_a_product_already_in_the_basket_is_not_suggested(): void
    {
        $this->suggest($this->storeA, $this->phone, $this->case);
        $this->suggest($this->storeA, $this->phone, $this->charger);

        $this->basketLine($this->phone);
        $this->basketLine($this->case);

        foreach ($this->basketSurfaces($this->storeA) as $surface => $html) {
            $this->assertSame([$this->charger->id], $this->railIds($html), sprintf(
                'the %s suggested something already in the basket, or dropped the one it should '
                . 'have offered',
                $surface
            ));
        }
    }

    /**
     * ONE SUGGESTION APPEARS ONCE, however many basket lines name it.
     *
     * A de-duplication case has to be driven rather than reasoned about: the natural
     * implementation is a loop per basket line, and the second loop re-offers the shared item.
     */
    #[Test]
    public function test_a_complement_shared_by_two_basket_lines_is_offered_once(): void
    {
        $tablet = $this->product($this->storeA, 'Grey tablet');

        $this->suggest($this->storeA, $this->phone, $this->charger);
        $this->suggest($this->storeA, $tablet, $this->charger);

        $this->basketLine($this->phone);
        $this->basketLine($tablet);

        foreach ($this->basketSurfaces($this->storeA) as $surface => $html) {
            $this->assertSame([$this->charger->id], $this->railIds($html), $surface);
        }
    }

    /**
     * THE RAIL IS BOUNDED, and the bound is the class's own constant rather than a literal here.
     *
     * The basket is a page the shopper is trying to LEAVE. Without a ceiling a ten-line basket of
     * twelve-complement products would put a hundred and twenty cards between them and the
     * checkout button.
     */
    #[Test]
    public function test_the_rail_shows_at_most_its_own_limit(): void
    {
        for ($i = 0; $i < ComplementSuggestions::LIMIT + 3; $i++) {
            $this->suggest($this->storeA, $this->phone, $this->product($this->storeA, 'Extra ' . $i));
        }

        $this->basketLine($this->phone);

        foreach ($this->basketSurfaces($this->storeA) as $surface => $html) {
            $this->assertCount(ComplementSuggestions::LIMIT, $this->railIds($html), $surface);
        }
    }

    /**
     * THE MERCHANT'S ORDER IS THE SHOPPER'S ORDER.
     *
     * `position` is the merchant's only expressive control over this list, so an implementation
     * that returned the rows in id order would silently discard it. Driven by REORDERING after
     * the rows exist, so the assertion cannot pass on insertion order.
     */
    #[Test]
    public function test_the_rail_keeps_the_merchants_order(): void
    {
        $this->suggest($this->storeA, $this->phone, $this->case);
        $this->suggest($this->storeA, $this->phone, $this->charger);

        $this->assertSame(
            ProductComplements::REORDERED,
            ProductComplements::reorder($this->storeA->id, $this->phone->id, [
                $this->charger->id => 1,
                $this->case->id => 2,
            ]),
            'premise: the reorder was refused'
        );

        $this->basketLine($this->phone);

        foreach ($this->basketSurfaces($this->storeA) as $surface => $html) {
            $this->assertSame([$this->charger->id, $this->case->id], $this->railIds($html), $surface);
        }
    }

    // ---------------------------------------------------------------------------------------------
    // availability — shown with its reason, never silently dropped
    // ---------------------------------------------------------------------------------------------

    /**
     * AN OUT-OF-STOCK SUGGESTION IS LISTED, SAYS SO, AND HAS NO ADD CONTROL.
     *
     * The decision the reassignment asked for, and the same one `BundleBasket` §5(b) took: listed
     * with its reason rather than dropped. The in-stock charger is the control in the same request,
     * so "no add form" cannot be passing because the rail renders no forms at all.
     */
    #[Test]
    public function test_an_out_of_stock_suggestion_is_shown_with_its_reason_and_cannot_be_added(): void
    {
        $this->storeCountsStock($this->storeA);

        $gone = $this->product($this->storeA, 'Sold out case', [
            'track_stock' => 1,
            'product_stock' => 0,
            'stock_status' => 'out_of_stock',
            'stock_order_status' => 'not_allow',
        ]);

        $this->suggest($this->storeA, $this->phone, $gone);
        $this->suggest($this->storeA, $this->phone, $this->charger);
        $this->basketLine($this->phone);

        foreach ($this->basketSurfaces($this->storeA) as $surface => $html) {
            $this->assertSame([$gone->id, $this->charger->id], $this->railIds($html), sprintf(
                'the %s hid the unavailable suggestion rather than explaining it — a shopper shown '
                . 'one of two items reads the other as never having existed',
                $surface
            ));

            $this->assertStringContainsString(
                ComplementSuggestions::sentenceFor(ComplementSuggestions::UNAVAILABLE),
                $html,
                'the ' . $surface . ' marks the item without saying why'
            );

            $this->assertSame(
                [(string) $this->charger->id],
                $this->railAddableIds($html),
                'the ' . $surface . ' offers an add control for an item the writer will refuse'
            );

            $reason = $this->document($html)
                ->query('//*[@data-ss-complement="' . $gone->id . '"]')
                ->item(0)
                ->getAttribute('data-ss-complement-reason');

            $this->assertSame(ComplementSuggestions::UNAVAILABLE, $reason, $surface);
        }
    }

    /**
     * A VARIANT SUGGESTION SAYS "OPEN ITS PAGE" AND IS NOT THE SAME REASON AS OUT OF STOCK.
     *
     * Two facts, two sentences, two actions — wait, versus go and choose an option. A boolean
     * `offerable` would have collapsed them, and `product_cartlist()` refuses a variant product
     * with no variant chosen, so a one-click add could not have satisfied it anyway.
     */
    #[Test]
    public function test_a_variant_suggestion_is_marked_with_its_own_reason(): void
    {
        $variant = $this->product($this->storeA, 'Case in three colours', ['variant_product' => 1]);

        $this->suggest($this->storeA, $this->phone, $variant);
        $this->basketLine($this->phone);

        $surfaces = $this->basketSurfaces($this->storeA);

        foreach ($surfaces as $surface => $html) {
            $this->assertSame([$variant->id], $this->railIds($html), $surface);
            $this->assertSame([], $this->railAddableIds($html), $surface);
            $this->assertStringContainsString(
                ComplementSuggestions::sentenceFor(ComplementSuggestions::NEEDS_VARIANT),
                $html,
                $surface
            );
            $this->assertStringNotContainsString(
                ComplementSuggestions::sentenceFor(ComplementSuggestions::UNAVAILABLE),
                $html,
                'the ' . $surface . ' gave the out-of-stock sentence for a variant product'
            );
        }

        // AND THE TWO SENTENCES ARE TWO SENTENCES. A map answering one string for both reasons
        // would satisfy every assertion above.
        $sentences = array_map(
            static fn (string $reason): string => ComplementSuggestions::sentenceFor($reason),
            ComplementSuggestions::reasons()
        );

        $this->assertCount(count(ComplementSuggestions::reasons()), array_unique($sentences));
        $this->assertNotContains('', $sentences, 'a reason has no sentence of its own');
    }

    /**
     * AN UNPUBLISHED SUGGESTION IS ABSENT ENTIRELY, and that boundary is deliberate.
     *
     * Unsellable and unpublished are different facts: the first is "not today", the second is "not
     * any more", and an unpublished product's page 404s, so a card linking to it would be worse
     * than silence. The filter is `ProductComplements::forStorefront()`'s own, which is why this
     * case belongs here — it pins the boundary my availability layer must NOT cross.
     */
    #[Test]
    public function test_an_unpublished_suggestion_is_not_offered_at_all(): void
    {
        $withdrawn = $this->product($this->storeA, 'Withdrawn case', ['status' => 0]);

        $this->suggest($this->storeA, $this->phone, $withdrawn);
        $this->suggest($this->storeA, $this->phone, $this->charger);
        $this->basketLine($this->phone);

        foreach ($this->basketSurfaces($this->storeA) as $surface => $html) {
            $this->assertSame([$this->charger->id], $this->railIds($html), $surface);
            $this->assertStringNotContainsString('Withdrawn case', $html, $surface);
        }
    }

    /**
     * THE PRODUCT PAGE MARKS AN UNSELLABLE SUGGESTION TOO — the one product-page case here.
     *
     * The grid existed; what it never said was whether the item could be bought, and it carries
     * the shop's ordinary add-to-cart control, so before this a shopper learned by clicking. The
     * in-stock case is the control in the same page.
     */
    #[Test]
    public function test_the_product_page_marks_an_unsellable_suggestion(): void
    {
        $this->storeCountsStock($this->storeA);

        $gone = $this->product($this->storeA, 'Sold out charger', [
            'track_stock' => 1,
            'product_stock' => 0,
            'stock_status' => 'out_of_stock',
            'stock_order_status' => 'not_allow',
        ]);

        $this->suggest($this->storeA, $this->phone, $gone);
        $this->suggest($this->storeA, $this->phone, $this->case);

        $response = $this->browser()->get('/' . $this->storeA->slug . '/product/' . $this->phone->slug);

        $this->assertSame(200, $response->getStatusCode());

        $html = (string) $response->getContent();

        $this->assertStringContainsString('Grey phone', $html, 'premise: this is not the product page');

        $xpath = $this->document($html);

        $this->assertSame(
            ComplementSuggestions::UNAVAILABLE,
            $xpath->query('//*[@data-ss-complement="' . $gone->id . '"]')->item(0)->getAttribute('data-ss-complement-reason'),
            'the product page does not mark the unsellable suggestion'
        );

        $this->assertSame(
            '',
            $xpath->query('//*[@data-ss-complement="' . $this->case->id . '"]')->item(0)->getAttribute('data-ss-complement-reason'),
            'the product page marked a sellable suggestion as unavailable'
        );

        $this->assertStringContainsString(
            ComplementSuggestions::sentenceFor(ComplementSuggestions::UNAVAILABLE),
            $html
        );
    }

    // ---------------------------------------------------------------------------------------------
    // the add door — the shop's own writer, reached without JavaScript
    // ---------------------------------------------------------------------------------------------

    /**
     * ADDING A SUGGESTION WRITES AN ORDINARY BASKET LINE, AND THE SHOPPER LANDS ON A PAGE.
     *
     * The door exists because `product_cartlist()` answers JSON for the storefront's own script, so
     * a plain form pointed at it would land a shopper on a page of JSON. Asserted by the ROW — the
     * product is the basket, not the flash — and by the redirect, which is what makes the rail
     * work with no JavaScript.
     */
    #[Test]
    public function test_adding_a_suggestion_writes_an_ordinary_basket_line(): void
    {
        $this->suggest($this->storeA, $this->phone, $this->case);
        $this->basketLine($this->phone);

        $response = $this->browser()
            ->from('/' . $this->storeA->slug . '/cart')
            ->post('/' . $this->storeA->slug . '/complement/add', [
                'product_id' => $this->case->id,
                'variant_id' => 0,
                'qty' => 1,
            ]);

        $response->assertRedirect('/' . $this->storeA->slug . '/cart');
        $response->assertSessionHas('success');

        $rows = $this->cartRows();

        $this->assertCount(2, $rows, 'the add did not write a line, or wrote more than one');

        $added = array_values(array_filter($rows, fn ($row) => (int) $row['product_id'] === $this->case->id));

        $this->assertCount(1, $added);
        $this->assertSame(1, (int) $added[0]['qty']);
        $this->assertSame((int) $this->storeA->id, (int) $added[0]['store_id']);
        $this->assertSame(0, (int) $added[0]['variant_id']);
        $this->assertSame($this->guestCookie, $added[0]['cookie_session_id']);

        // AND IT IS AN ORDINARY LINE, carrying no bundle grouping — the directive's "not a new
        // basket concept", asserted rather than asserted-about.
        $this->assertNull($added[0][\App\Support\Commerce\CartBundleSelection::COLUMN] ?? null);

        // AND THE RAIL STOPS OFFERING IT, because it is now in the basket.
        foreach ($this->basketSurfaces($this->storeA) as $surface => $html) {
            $this->assertSame([], $this->railIds($html), 'the ' . $surface . ' still offers what the shopper just added');
        }
    }

    /**
     * THE DOOR INHERITS THE WRITER'S REFUSALS RATHER THAN RE-IMPLEMENTING THEM.
     *
     * Each leg is a refusal `CartController::product_cartlist()` already owns, and each asserts
     * that NOTHING was written — so if this door had re-implemented any of them, the copy would
     * have to be wrong in exactly the same way to pass. The control at the end proves the door is
     * not simply refusing everything.
     */
    #[Test]
    public function test_the_door_refuses_what_the_basket_writer_refuses_and_writes_nothing(): void
    {
        $this->suggest($this->storeA, $this->phone, $this->case);

        $foreign = $this->product($this->storeB, 'Another shops case');

        $cases = [
            'another store\'s product' => ['product_id' => $foreign->id, 'qty' => 1],
            'a fractional quantity' => ['product_id' => $this->case->id, 'qty' => 2.5],
            'a zero quantity' => ['product_id' => $this->case->id, 'qty' => 0],
            'a non-numeric quantity' => ['product_id' => $this->case->id, 'qty' => 'two'],
            'a product that does not exist' => ['product_id' => 999999, 'qty' => 1],
        ];

        foreach ($cases as $label => $payload) {
            $response = $this->browser()
                ->from('/' . $this->storeA->slug . '/cart')
                ->post('/' . $this->storeA->slug . '/complement/add', $payload + ['variant_id' => 0]);

            $response->assertRedirect('/' . $this->storeA->slug . '/cart');
            $response->assertSessionHas('error');
            $response->assertSessionMissing('success');

            $this->assertSame([], $this->cartRows(), 'a refused add wrote a basket row: ' . $label);
        }

        // THE POSITIVE CONTROL — same door, same fixture, a request the writer accepts.
        $this->browser()
            ->from('/' . $this->storeA->slug . '/cart')
            ->post('/' . $this->storeA->slug . '/complement/add', [
                'product_id' => $this->case->id,
                'variant_id' => 0,
                'qty' => 1,
            ])
            ->assertSessionHas('success');

        $this->assertCount(1, $this->cartRows(), 'the control add wrote nothing, so the refusals '
            . 'above may be about the fixture rather than about the rule');
    }

    /**
     * A SHOPPER SIGNED IN AT STORE B MAY NOT ADD A SUGGESTION IN STORE A.
     *
     * `P4-F003`, inherited from the writer: without it a `carts` row in store A carries store B's
     * `customer_id`, which `PaymentController::processOrder()` then puts on an order in store A —
     * cross-tenant ATTRIBUTION. The global scope does not stop it: a shopper authenticates on the
     * `customers` guard, so the default guard is empty, `StoreScope::resolveTenant()` resolves
     * nothing and `null_tenant => 'open'` adds NO predicate.
     */
    #[Test]
    public function test_a_shopper_of_another_store_cannot_add_a_suggestion_here(): void
    {
        $this->suggest($this->storeA, $this->phone, $this->case);
        $this->asAShopper($this->storeB);

        $response = $this->browser()
            ->from('/' . $this->storeA->slug . '/cart')
            ->post('/' . $this->storeA->slug . '/complement/add', [
                'product_id' => $this->case->id,
                'variant_id' => 0,
                'qty' => 1,
            ]);

        $response->assertSessionMissing('success');
        $this->assertSame([], $this->cartRows(), 'a cross-store add wrote a basket row');
    }

    /**
     * AN UNKNOWN SLUG IS REFUSED WITHOUT A CRASH AND WITHOUT A ROW.
     *
     * `P4-F007`'s family: `getStore()` answers null for a slug that names no store, and every
     * statement after it assumes otherwise — the measured instance answered HTTP 500. This door
     * resolves no store of its own, so the case proves the writer's own guard is reached.
     */
    #[Test]
    public function test_an_unknown_slug_is_refused_and_writes_nothing(): void
    {
        $response = $this->browser()
            ->from('/' . $this->storeA->slug . '/cart')
            ->post('/no-such-store-at-all/complement/add', [
                'product_id' => $this->case->id,
                'variant_id' => 0,
                'qty' => 1,
            ]);

        $this->assertContains($response->getStatusCode(), [302, 404], 'the unknown slug crashed');
        $this->assertSame([], $this->cartRows());
    }

    // ---------------------------------------------------------------------------------------------
    // tenancy
    // ---------------------------------------------------------------------------------------------

    /**
     * ANOTHER STORE'S DEFINITION NEVER REACHES THIS STORE'S BASKET.
     *
     * The row is planted RAW and crossed on purpose: it carries store B's `store_id` while naming
     * store A's product as its parent and store B's product as the suggestion. That is the shape a
     * leaked definition would have, and it is the one a `where('product_id', …)` with no store
     * predicate would render. `forStorefront()` carries both predicates — on the row and on its
     * target — and this proves the rail inherits them rather than re-querying.
     */
    #[Test]
    public function test_another_stores_definition_does_not_reach_this_basket(): void
    {
        $foreign = $this->product($this->storeB, 'Store B charger');

        DB::table(ProductComplements::TABLE)->insert([
            'store_id' => $this->storeB->id,
            'product_id' => $this->phone->id,          // store A's product, named by store B's row
            'complement_product_id' => $foreign->id,
            'position' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->basketLine($this->phone);

        foreach ($this->basketSurfaces($this->storeA) as $surface => $html) {
            $this->assertSame([], $this->railIds($html), 'the ' . $surface . ' rendered another store\'s definition');
            $this->assertStringNotContainsString('Store B charger', $html, $surface);
        }

        // THE CONTROL: store A's own row for the same parent DOES appear, so the assertion above
        // is about the store predicate and not about the fixture being unreachable.
        $this->suggest($this->storeA, $this->phone, $this->case);

        foreach ($this->basketSurfaces($this->storeA) as $surface => $html) {
            $this->assertSame([$this->case->id], $this->railIds($html), $surface);
        }
    }

    /**
     * A SIGNED-IN SHOPPER'S BASKET GETS THE SAME RAIL — the OTHER arm of the basket renderer.
     *
     * `cart_list_sidebar()` branches on the guard: `Cart::cart_list_cookie()` for a guest and
     * `Api\ApiController::cart_list()` for a signed-in shopper. Every case above drives the guest
     * arm, so without this one half the rendering path is unmeasured — and the two readers build
     * the line array separately, which is the shape `GAP-241` recorded (a key added on one arm
     * only is shown to half the shoppers).
     */
    #[Test]
    public function test_the_signed_in_arm_renders_the_same_rail(): void
    {
        $shopper = $this->asAShopper($this->storeA);

        $this->suggest($this->storeA, $this->phone, $this->case);

        DB::table('carts')->insert([
            'customer_id' => $shopper->id,
            'product_id' => $this->phone->id,
            'variant_id' => 0,
            'qty' => 1,
            'price' => 100,
            'store_id' => $this->storeA->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($this->basketSurfaces($this->storeA) as $surface => $html) {
            $this->assertSame([$this->case->id], $this->railIds($html), sprintf(
                'the signed-in arm of the %s does not render the rail, so half the shoppers never '
                . 'see a suggestion',
                $surface
            ));
        }
    }

    // ---------------------------------------------------------------------------------------------
    // source ratchets — the two things the directive forbids
    // ---------------------------------------------------------------------------------------------

    /**
     * THE SUGGESTION LAYER PRICES NOTHING. *"Zero new pricing code"*, as a property of the source.
     *
     * A complement is sold at its own price; where the merchant has named a rule, the existing
     * engine applies it to the basket line. Comments are stripped first, because this file's own
     * prose explains at length why there is no pricing here — the census-reads-comments trap
     * arriving in the census that forbids it.
     */
    #[Test]
    public function test_the_suggestion_layer_contains_no_pricing_arithmetic(): void
    {
        $source = $this->sourceWithoutComments('app/Support/Commerce/ComplementSuggestions.php');

        foreach (['price', 'discount', 'total', 'ProductPricingRule', 'currency'] as $forbidden) {
            $this->assertStringNotContainsStringIgnoringCase($forbidden, $source, sprintf(
                'ComplementSuggestions names "%s". A complement is sold at its own price and the '
                . 'existing engine applies any rule the merchant named — a second price path here '
                . 'is the thing the directive forbids in bold.',
                $forbidden
            ));
        }

        foreach (['*', '/', '+ $', '-= ', '+= '] as $arithmetic) {
            $this->assertStringNotContainsString($arithmetic, $source, 'arithmetic in ' . $arithmetic);
        }
    }

    /**
     * THE DOOR WRITES NO BASKET ROW OF ITS OWN — *"not a new basket concept"*, over the source.
     *
     * It must forward to the one writer, so it may not name a model, a table or a column. The
     * positive half is in the same assertion: it must name `product_cartlist`, because a door that
     * forwarded to nothing would satisfy every prohibition.
     */
    #[Test]
    public function test_the_add_door_forwards_and_writes_nothing_itself(): void
    {
        $source = $this->sourceWithoutComments('app/Http/Controllers/ComplementBasketController.php');

        $this->assertStringContainsString('product_cartlist', $source,
            'the door does not call the shop\'s basket writer at all');

        foreach (['DB::', 'Cart::', 'new Cart', 'carts', 'Product::', 'getStore(', 'Cookie::'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $source, sprintf(
                'ComplementBasketController names "%s" — every one of those is the writer\'s own '
                . 'job, and a copy here is a second basket path to keep in step.',
                $forbidden
            ));
        }
    }

    /**
     * THE SUGGESTION LAYER ISSUES NO RAW QUERY, which is a tenancy claim and a census claim at once.
     *
     * `RawQueryTenancyInventoryTest` is a COUNTED inventory of every raw statement in `app/`, with
     * a per-directory total and a per-table map. A `DB::table()` here would have moved both, and
     * the set it would have to be declared in is the one `ProductComplements` already occupies —
     * so composing that service's existing reads rather than writing new ones keeps the census
     * untouched and keeps both store predicates in one place.
     */
    #[Test]
    public function test_the_suggestion_layer_issues_no_raw_query(): void
    {
        $source = $this->sourceWithoutComments('app/Support/Commerce/ComplementSuggestions.php');

        foreach (['DB::table', 'DB::select', 'selectRaw', 'whereRaw', '::query('] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $source, 'ComplementSuggestions names ' . $forbidden);
        }

        $this->assertStringContainsString('ProductComplements::forStorefront', $source,
            'the layer does not read the merchant\'s definition through the service that owns it');
    }
}
