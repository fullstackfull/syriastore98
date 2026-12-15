<?php

namespace Tests\Feature\Merchant;

use App\Models\Product;
use App\Models\Setting;
use App\Models\Store;
use App\Models\Tax;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P2.5-F-02` — THE REDESIGNED POS TILL RENDERS, IN ALL FOUR COMBINATIONS.
 * =================================================================================================
 *
 * `PosTillScreenCompositionTest` asserts the composition over source. Necessary, not sufficient:
 * two views in this repository returned HTTP 200 with perfect chrome and an EMPTY content area
 * while every source assertion about them passed. So this drives `GET /pos` with a real basket in
 * the session — English LTR and Arabic RTL, light and dark — and looks for the composition in the
 * DOM.
 *
 * THE 200 IS A PREMISE, NOT CEREMONY. `PosController::index()` answers `redirect()->back()` when
 * `Manage Pos` is absent, and a redirect from a missing permission is indistinguishable from a
 * redirect from a broken fixture, so the failure messages say which to read.
 *
 * THE BASKET IS THE WHOLE FIXTURE, and it is the half a naive test would skip. Every repair this
 * slice made — the stepper, the tax chip, the thumbnail's `alt`, the per-row delete button's name,
 * the store guard's ordering, the drawn-row counter — lives inside the `@foreach` over
 * `session('pos_<store>')`. With an empty session the page renders the empty state and EVERY one of
 * those assertions passes vacuously. So each leg seeds a line, and the first case asserts the line
 * is on the page before it asserts anything about it.
 *
 * WHAT THIS DOES NOT ESTABLISH, stated rather than implied: no visual capture was taken, no pixel
 * was measured, no focus ring was observed in a real browser, and no human has accepted either the
 * Arabic or the English copy. The contrast figures in the view's docblock and in the design
 * system's POS block are computed from the resolved declarations, not sampled from a rendered page.
 */
final class PosTillScreenRendersTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $actor;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $owner = $this->makeMerchant();
        $this->store = $this->makeStore($owner, ['default_language' => 'en']);
        $owner->current_store = $this->store->id;
        $owner->save();
        (new User)->flushCache();

        $this->grantPermission(User::find($owner->id), 'Manage Pos');
        $this->grantPermission(User::find($owner->id), 'Create Pos');
        $this->actor = User::find($owner->id);

        $this->assertTrue($this->actor->isAbleTo('Manage Pos'),
            'premise: the actor cannot open the till, so every case here is vacuous.');
    }

    /** The cart key the view builds: the last URI segment, then the resolved store. */
    private function basketKey(): string
    {
        return 'pos_' . $this->store->id;
    }

    /**
     * One taxable line in the basket, plus the two `TaxOption` rows the chip's condition reads.
     *
     * @return array{0: Product, 1: array<string, mixed>}
     */
    private function seedBasket(): array
    {
        /* `taxes` carries only `name`, `store_id` and timestamps — no `status`, no `created_by`.
           Measured against the migration rather than assumed from the sibling tables, two of
           which DO have a non-nullable `created_by`. */
        $tax = Tax::forceCreate([
            'name' => 'VAT',
            'store_id' => $this->store->id,
        ]);

        DB::table('tax_methods')->insert([
            'name' => 'VAT',
            'tax_id' => $tax->id,
            'tax_rate' => 11,
            'store_id' => $this->store->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $product = Product::forceCreate([
            'name' => 'Aleppo soap bar',
            'slug' => 'aleppo-soap-bar',
            'track_stock' => 0,
            'product_type' => 'physical',
            'tax_id' => (string) $tax->id,
            /* `StoredPathPolicy::product()` rejects any path whose first segment after
               `uploads/` is not the owning store's id in canonical spelling, so the fixture has
               to name the real store folder — `uploads/products/...` is refused outright. */
            'cover_image_path' => 'uploads/' . $this->store->id . '/soap.jpg',
            'price' => 1200.0,
            'product_stock' => 40,
            'store_id' => $this->store->id,
            'created_by' => (int) $this->actor->id,
        ]);

        /* `price_type` must not be `inclusive` and `shop_price` must not be `including`, or the
           view renders `--` instead of the chip and the badge assertions pass vacuously. */
        foreach (['price_type' => 'exclusive', 'shop_price' => 'excluding'] as $name => $value) {
            DB::table('tax_options')->insert([
                'name' => $name,
                'value' => $value,
                'created_by' => (string) $this->actor->id,
                'store_id' => $this->store->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $line = [
            'id' => $product->id,
            'name' => 'Aleppo soap bar',
            'quantity' => 2,
            'orignal_price' => 1200.0,
            'total_orignal_price' => 2400.0,
        ];

        return [$product, $line];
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

    #[Test]
    public function test_the_till_renders_its_composed_parts_in_both_directions_and_schemes(): void
    {
        [$product, $line] = $this->seedBasket();

        foreach ([['en', false], ['en', true], ['ar', false], ['ar', true]] as [$language, $dark]) {
            $leg = $language . '/' . ($dark ? 'dark' : 'light');

            $principal = User::find($this->actor->id);
            $principal->language = $language;
            $principal->save();
            (new User)->flushCache();

            $this->setDarkLayout($principal, $dark);

            $response = $this->actingAs(User::find($this->actor->id), 'web')
                ->withSession([
                    'LANGUAGE' => $language,
                    $this->basketKey() => [$product->id => $line],
                ])
                ->get(route('pos.index'));

            $response->assertStatus(200);
            $html = $response->getContent();

            /* THE LINE IS ON THE PAGE. Without this the whole leg is an empty-state render and
               every assertion below is about markup that was never emitted. */
            $this->assertStringContainsString('id="product-id-' . $product->id . '"', $html,
                "premise: the basket line did not render on the {$leg} leg, so the cart-row "
                . 'assertions below would pass against an empty table');
            $this->assertStringNotContainsString('No Data Found', $html,
                "the empty state rendered beside a real line on the {$leg} leg");

            $this->assertStringContainsString($language === 'ar' ? 'dir="rtl"' : 'dir="ltr"', $html,
                "the page direction is wrong on the {$leg} leg");

            if ($dark) {
                $this->assertStringContainsString('data-ss-theme="dark"', $html,
                    "the dark scheme attribute is missing on the {$leg} leg");
            } else {
                $this->assertStringNotContainsString('data-ss-theme="dark"', $html,
                    "the dark scheme attribute is present on the light {$leg} leg");
            }

            /* The two section titles, as h2 on the DS title vehicle, and no h6 anywhere. */
            $this->assertSame(2, preg_match_all('~<h2[^>]*class="ss-card__title[^"]*"~', $html),
                "the two section titles are not both h2 on the design-system title vehicle on the {$leg} leg");
            $this->assertSame(0, substr_count($html, '<h6'),
                "an h6 is back on the {$leg} leg, three levels below the page h1");

            /* The stepper carries no host fill class and keeps the classes custom.js binds to. */
            $this->assertMatchesRegularExpression(
                '~<input type="button" value="-" class="minus"\s+aria-label="[^"]+">~',
                $html,
                "the decrement button is not a bare named `.minus` on the {$leg} leg",
            );
            $this->assertMatchesRegularExpression(
                '~<input type="button" value="\+" class="plus"\s+aria-label="[^"]+">~',
                $html,
                "the increment button is not a bare named `.plus` on the {$leg} leg",
            );
            $this->assertStringNotContainsString('class="minus bg-primary"', $html,
                "`bg-primary` is back on the stepper on the {$leg} leg");

            /* The cart container carries the hook the stylesheet repair is keyed on. */
            $this->assertStringContainsString('carttable ss-pos-cart ', $html,
                "the cart container lost `ss-pos-cart` on the {$leg} leg, so the stepper repair "
                . 'does not apply and AJAX-appended rows would not be covered either');

            /* The tax chip is the DS badge with its dot, not the host `badge-primary`. */
            $this->assertMatchesRegularExpression(
                '~<span class="ss-badge ss-badge--brand">\s*<span class="ss-badge__dot" aria-hidden="true"></span>\s*VAT 11%~',
                $html,
                "the tax chip is not the design-system brand badge on the {$leg} leg",
            );
            $this->assertStringNotContainsString('badge badge-primary', $html,
                "the host `badge-primary` chip is back on the {$leg} leg at 2.45:1");

            /* The money figures sit on the deflist vehicle, and the Sub Total reflects the line. */
            $this->assertMatchesRegularExpression(
                '~<span class="ss-deflist__val subtotal_price" id="displaytotal">\s*[^<]*2,400~',
                $html,
                "the Sub Total is not on the deflist vehicle, or does not reflect the seeded line, "
                . "on the {$leg} leg",
            );

            /* The thumbnail is decorative beside the name cell that repeats it. */
            $this->assertStringNotContainsString('alt="Image placeholder"', $html,
                "the thumbnail still announces \"Image placeholder\" on the {$leg} leg");

            /* Free text a merchant typed is direction-isolated. */
            $this->assertStringContainsString('<bdi>Aleppo soap bar</bdi>', $html,
                "the product name is not direction-isolated on the {$leg} leg");

            /* Both actions are on DS button vehicles. */
            $this->assertStringContainsString('class="ss-btn ss-btn--danger-quiet show_confirm m-0"', $html,
                "Empty Cart is not on the quiet danger vehicle on the {$leg} leg");
            $this->assertStringContainsString('class="ss-btn ss-btn--primary h-100"', $html,
                "PAY is not on the primary vehicle on the {$leg} leg");
            $this->assertStringNotContainsString('disabled="disabled"', $html,
                "PAY is disabled on the {$leg} leg although a line was drawn");

            /* THE HOST CARD VEHICLE IS STILL THERE, on purpose — three POS layout rules key on it.
               Asserted in the DOM as well as in source so a layout change cannot drop it quietly. */
            foreach (['class="sop-card card ', 'class="sop-card billing-table card ', 'card-body carttable'] as $host) {
                $this->assertStringContainsString($host, $html,
                    "the POS panels lost the host `{$host}` vehicle on the {$leg} leg; see the "
                    . 'view docblock for the three rules that require it');
            }

            /* Every control in the billing panel is named. */
            foreach (['searchproduct', 'searchproductsku', 'customer', 'discount'] as $field) {
                $this->assertMatchesRegularExpression(
                    '~<label for="' . $field . '"[^>]*>~',
                    $html,
                    "`#{$field}` has no label on the {$leg} leg",
                );
            }
        }
    }

    #[Test]
    public function test_a_basket_whose_only_line_belongs_to_another_store_shows_the_empty_state(): void
    {
        /* BEFORE 7 AND 8 TOGETHER, in the DOM. The store guard used to sit below the accumulation,
           so a foreign line moved the displayed Sub Total; and the empty state was keyed on the
           SESSION, so a basket of nothing but foreign lines drew an empty table with no message.
           Both are one render. */
        $otherOwner = $this->makeMerchant();
        $otherStore = $this->makeStore($otherOwner);

        $foreign = Product::forceCreate([
            'name' => 'Someone else\'s product',
            'slug' => 'someone-elses-product',
            'track_stock' => 0,
            'product_type' => 'physical',
            'price' => 9999.0,
            'product_stock' => 5,
            'store_id' => $otherStore->id,
            'created_by' => (int) $otherOwner->id,
        ]);

        $response = $this->actingAs(User::find($this->actor->id), 'web')
            ->withSession([
                'LANGUAGE' => 'en',
                $this->basketKey() => [$foreign->id => [
                    'id' => $foreign->id,
                    'name' => 'Someone else\'s product',
                    'quantity' => 1,
                    'orignal_price' => 9999.0,
                    'total_orignal_price' => 9999.0,
                ]],
            ])
            ->get(route('pos.index'));

        $response->assertStatus(200);
        $html = $response->getContent();

        $this->assertStringNotContainsString('id="product-id-' . $foreign->id . '"', $html,
            'premise: a product from another store was drawn as a cart row, so the store guard is '
            . 'not running at all and the rest of this case says nothing');

        $this->assertStringContainsString('No Data Found', $html,
            'a basket whose every line the store guard rejected rendered an empty table with no '
            . 'empty state — the defect the drawn-row counter replaced');

        $this->assertStringNotContainsString('9,999', $html,
            'the rejected line still moved the displayed Sub Total, so the accumulation is back '
            . 'above the guard — fail-open ordering on a money figure');

        $this->assertStringContainsString('disabled="disabled"', $html,
            'PAY is offered on a cart that drew no rows');
    }

    #[Test]
    public function test_a_product_deleted_while_it_sat_in_the_basket_does_not_500_the_till(): void
    {
        /* BEFORE 6. `Product::find()` answered null and `->product_type` was dereferenced on the
           next line, so a cashier whose colleague deleted a product mid-shift met an HTTP 500 at
           the counter and could not take money at all until the session was cleared. */
        [$product, $line] = $this->seedBasket();

        $deletedId = $product->id;
        $product->forceDelete();
        (new Product)->flushCache();

        $this->assertNull(Product::withoutGlobalScopes()->find($deletedId),
            'premise: the product is still readable, so this case does not exercise the null path');

        $response = $this->actingAs(User::find($this->actor->id), 'web')
            ->withSession([
                'LANGUAGE' => 'en',
                $this->basketKey() => [$deletedId => $line],
            ])
            ->get(route('pos.index'));

        $response->assertStatus(200);

        $html = $response->getContent();

        $this->assertStringContainsString('No Data Found', $html,
            'the till rendered neither the deleted line nor the empty state');
        $this->assertStringNotContainsString('id="product-id-' . $deletedId . '"', $html,
            'a row was drawn for a product that no longer exists');
    }
}
