<?php

namespace Tests\Feature\Commerce;

use App\Models\User;
use App\Services\StockHolds;
use App\Support\Commerce\InventoryQuantities;
use App\Support\Help\ContextualHelp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `INV-002` — THE RESERVED-STOCK SCREEN: A WAY IN, A HOLD A MERCHANT CAN PLACE AND END, AND A FIGURE
 * THEY CAN ACT ON.
 * =================================================================================================
 *
 * «مصدر موحد للكميات الفعلية والمحجوزة والمتاحة.» / *a single source for actual, reserved and
 * available quantities*, §04-B.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A SCREEN IS PART OF THE REQUIREMENT AND NOT POLISH ON TOP OF IT
 * -------------------------------------------------------------------------------------------------
 *
 * A reservation ledger with no door is a set of rows a merchant cannot see and cannot end — and the
 * failure that follows is the worst kind to diagnose, because nothing is missing anywhere: the shop
 * simply refuses to sell goods that are standing in the stockroom. {@see test_the_stock_screen_links_to_the_reserved_screen}
 * and {@see test_a_merchant_releases_a_hold_and_the_units_come_back} are therefore load-bearing, not
 * decoration. `BusinessTypeRegistry` sat built and doorless for weeks and `PRD-002` read as blocked
 * on an owner decision the whole time.
 *
 * REFUSALS ARE KEYED ON THE REASON. Every door here answers 302 — the permission gate, the
 * unchosen-operator limb and each of the eight save refusals — so a status code cannot tell *"that
 * is not your product"* from *"you do not have that many free"*, which are opposite facts.
 *
 * THE LEDGER IS READ FROM THE RAW TABLE. It has no Eloquent model at all, so there is no scope to
 * bypass; `Product` and `Setting` are both outside `config/tenancy.php`'s `scoped_models`, so an
 * Eloquent read in a test body answers against whichever tenant happens to be resolved — the false
 * reading CLAUDE.md records a cart test getting, reporting a row deleted while the table still held
 * it.
 */
class StockHoldScreenTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** @return array{merchant:User,store:\App\Models\Store} */
    private function merchant(): array
    {
        $decoy = $this->makeMerchant();
        $this->makeStore($decoy);

        [$merchant, $store] = $this->makeTenant();

        foreach (['Manage Products', 'Edit Products'] as $permission) {
            $this->grantPermission(User::find($merchant->id), $permission);
        }

        $merchant = User::find($merchant->id);
        $merchant->current_store = $store->id;
        $merchant->save();

        Cache::forget('admin_details');

        return ['merchant' => User::find($merchant->id), 'store' => $store];
    }

    /** See `StockHoldLedgerTest::product()` for why this is a raw insert. */
    private function product(int $storeId, int $stock, string $backorder = 'not_allow'): int
    {
        return DB::table('products')->insertGetId([
            'name' => 'P-' . uniqid(),
            'slug' => 'p-' . uniqid(),
            'price' => 10,
            'track_stock' => 1,
            'product_stock' => $stock,
            'stock_order_status' => $backorder,
            'store_id' => $storeId,
            'created_by' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    private function form(int $productId, array $overrides = []): array
    {
        return array_merge([
            'product_id' => $productId,
            'quantity' => 2,
            'holder_type' => StockHolds::HOLDER_MERCHANT_COMMITMENT,
            'holder_id' => 'walk-in-customer',
            'expires_at' => now()->addDays(5)->format('Y-m-d'),
        ], $overrides);
    }

    private function body($response): string
    {
        return (string) preg_replace('/\s+/', ' ', $response->getContent());
    }

    // ───────────────────────────────────────────────────────────────── THE SCREEN AND THE WAY IN

    public function test_the_screen_renders_with_an_honest_empty_state(): void
    {
        $f = $this->merchant();

        $response = $this->actingAs($f['merchant'])->get(route('stock-hold.index'));

        $this->assertNotSame(404, $response->getStatusCode(),
            'the route does not exist, so every other case here measures a 404');
        $this->assertNotSame(500, $response->getStatusCode(), 'the screen 500s');
        $this->assertSame(200, $response->getStatusCode());

        $body = $this->body($response);

        $this->assertStringContainsString('Nothing is reserved', $body);
        $this->assertStringContainsString('Reserve units for something', $body);

        $this->assertStringNotContainsString(
            'Reservations are not available on this installation',
            $body,
            'the screen says the ledger is absent while the suite runs every migration, so either '
            . 'the table is missing or `StockHolds::available()` is answering the wrong question'
        );
    }

    public function test_the_stock_screen_links_to_the_reserved_screen(): void
    {
        $f = $this->merchant();

        $response = $this->actingAs($f['merchant'])->get(route('inventory.index'));

        // MEASURED, 2026-12-06: the hint added below rendered `{{ {{ $product->id }}-0 }}`, which
        // Blade compiles into a PHP syntax error -- so this screen answered HTTP 500 with a 716 KB
        // Whoops page. A body assertion alone reports that as "the link is missing", which sends
        // the reader to the view's anchor rather than to the print two lines under it. Assert the
        // status before the string, and say what it means.
        $this->assertSame(200, $response->getStatusCode(),
            'the stock screen no longer renders at all, which is a broken print or directive in the '
            . 'view and not a missing link');

        $body = $this->body($response);

        $this->assertStringContainsString(
            route('stock-hold.index'),
            $body,
            'the stock screen no longer links to reserved stock, so the ledger is reachable only by '
            . 'typing a URL -- and a hold a merchant cannot find is a hold nothing will ever end'
        );
    }

    public function test_the_screen_has_a_contextual_help_surface(): void
    {
        $this->assertSame(
            'inventory',
            ContextualHelp::surfaceForRoute('stock-hold.index'),
            'the reserved-stock screen resolves no help surface, so ContextualHelpPanelCoverageTest '
            . 'counts it as an unanswered merchant screen'
        );
    }

    public function test_reading_requires_the_read_permission(): void
    {
        $f = $this->merchant();

        $stranger = $this->makeMerchant();
        $this->makeStore($stranger);
        $stranger = User::find($stranger->id);
        $stranger->current_store = $f['store']->id;
        $stranger->save();

        $response = $this->actingAs($stranger)->get(route('stock-hold.index'));

        $this->assertNotSame(200, $response->getStatusCode());
        $this->assertSame('Permission denied.', session('error'),
            'the refusal did not come from the permission gate, and a 302 is also what "no store is '
            . 'selected" and the web stack answer');
    }

    public function test_reserving_requires_the_write_permission(): void
    {
        $f = $this->merchant();
        $product = $this->product($f['store']->id, 10);

        $reader = $this->makeMerchant();
        $this->makeStore($reader);
        $this->grantPermission(User::find($reader->id), 'Manage Products');
        $reader = User::find($reader->id);
        $reader->current_store = $f['store']->id;
        $reader->save();

        $this->actingAs($reader)->post(route('stock-hold.store'), $this->form($product));

        $this->assertSame('Permission denied.', session('error'));
        $this->assertSame(0, StockHolds::heldFor($f['store']->id, $product),
            'a principal holding only the READ permission reserved another merchant\'s stock');
    }

    public function test_releasing_requires_the_write_permission(): void
    {
        $f = $this->merchant();
        $product = $this->product($f['store']->id, 10);

        $this->actingAs($f['merchant'])->post(route('stock-hold.store'), $this->form($product));
        $holdId = (int) DB::table('product_stock_holds')->value('id');

        $reader = $this->makeMerchant();
        $this->makeStore($reader);
        $this->grantPermission(User::find($reader->id), 'Manage Products');
        $reader = User::find($reader->id);
        $reader->current_store = $f['store']->id;
        $reader->save();

        $this->actingAs($reader)->post(route('stock-hold.release', ['hold' => $holdId]));

        $this->assertSame('Permission denied.', session('error'));
        $this->assertSame(
            2,
            StockHolds::heldFor($f['store']->id, $product),
            'a read-only principal RELEASED a hold, which makes promised units sellable again -- the '
            . 'direction that costs the merchant a sale they had committed'
        );
    }

    // ──────────────────────────────────────────────────────────────────── THE JOURNEY, END TO END

    public function test_a_merchant_reserves_units_and_sees_what_is_left(): void
    {
        $f = $this->merchant();
        $product = $this->product($f['store']->id, 10);

        $this->actingAs($f['merchant'])->post(route('stock-hold.store'), $this->form($product, [
            'quantity' => 4,
            'note' => 'Collecting on Thursday',
        ]));

        $this->assertSame('Stock reserved.', session('success'),
            'the reservation was refused: ' . (string) session('error'));

        $this->assertSame(4, StockHolds::heldFor($f['store']->id, $product));

        $row = DB::table('product_stock_holds')->first();

        $this->assertSame((int) $f['store']->id, (int) $row->store_id);
        $this->assertSame('walk-in-customer', $row->holder_id);
        $this->assertSame('Collecting on Thursday', $row->note);
        $this->assertSame(
            (int) $f['merchant']->id,
            (int) $row->held_by,
            'the owner was not taken from the authenticated principal, so the ledger records '
            . 'whoever the request named'
        );

        $body = $this->body($this->actingAs($f['merchant'])->get(route('stock-hold.index')));

        $this->assertStringContainsString('data-ss-held="' . $product . '"', $body);
        $this->assertStringContainsString('Collecting on Thursday', $body);
        $this->assertMatchesRegularExpression(
            '/data-ss-free="' . $product . '">\s*6\s*</',
            $body,
            'the screen does not show 6 units free out of 10 with 4 reserved, so the figure the '
            . 'merchant reorders against is not the one the form checks'
        );
    }

    public function test_the_stock_screen_explains_why_available_is_lower_than_recorded(): void
    {
        $f = $this->merchant();
        $product = $this->product($f['store']->id, 10);

        $this->actingAs($f['merchant'])->post(route('stock-hold.store'), $this->form($product, ['quantity' => 4]));

        $response = $this->actingAs($f['merchant'])->get(route('inventory.index'));

        $this->assertSame(200, $response->getStatusCode(),
            'the stock screen no longer renders at all -- see the note in '
            . 'test_the_stock_screen_links_to_the_reserved_screen for why that is asserted here '
            . 'ahead of the figures');

        $body = $this->body($response);

        $this->assertStringContainsString(
            'data-ss-held-figure="' . $product . '-0"',
            $body,
            'the stock screen shows a lower available figure and does not say why. That figure is '
            . 'what a merchant reorders against, and an unexplained drop in it reads as lost stock'
        );

        $this->assertMatchesRegularExpression(
            '/data-ss-inventory-figure="' . $product . '-0-available">\s*6\s*</',
            $body,
            'the available figure on the stock screen is not recorded minus held'
        );

        $this->assertMatchesRegularExpression(
            '/data-ss-inventory-figure="' . $product . '-0-recorded">\s*10\s*</',
            $body,
            'the RECORDED figure moved. A hold is not a stock movement and must leave the column '
            . 'exactly as it was'
        );
    }

    public function test_a_merchant_releases_a_hold_and_the_units_come_back(): void
    {
        $f = $this->merchant();
        $product = $this->product($f['store']->id, 10);

        $this->actingAs($f['merchant'])->post(route('stock-hold.store'), $this->form($product, ['quantity' => 4]));
        $holdId = (int) DB::table('product_stock_holds')->value('id');

        $this->actingAs($f['merchant'])->post(route('stock-hold.release', ['hold' => $holdId]));

        $this->assertSame('Stock released.', session('success'),
            'the release was refused: ' . (string) session('error'));

        $this->assertSame(0, StockHolds::heldFor($f['store']->id, $product));
        $this->assertSame(10, InventoryQuantities::forProduct((int) $f['store']->id, $product)['available']);

        $this->assertSame(
            1,
            DB::table('product_stock_holds')->whereNotNull('released_at')->count(),
            'the row was deleted rather than stamped. "It was released on Tuesday" and "there was '
            . 'never a hold" are different facts and a merchant asking where their stock went needs '
            . 'the first'
        );
    }

    /**
     * THE IMPORTER DISPOSITION, DRIVEN: an absolute catalogue write leaves the promises alone and
     * the screen says so.
     *
     * `WoocomProductController`, `ShopifyProductController` and the merchant's own product form all
     * set `products.product_stock` ABSOLUTELY, outside `ProductStockService`, recording no movement
     * row. That is correct — a catalogue edit is not a stock movement — and `INV-002` makes it
     * visible: a merchant who corrects 10 down to 2 with 4 units promised now holds more than they
     * have.
     *
     * **THE HOLDS ARE NOT TRIMMED.** A hold is the merchant's record of a promise to a named person
     * and nothing reconstructs it, so a stocktake must not delete it. What must not happen is the
     * SILENT version: `available` clamps to zero, and *"0 free"* is indistinguishable from
     * *"nothing is promised"*. Both halves are asserted here.
     */
    public function test_an_absolute_catalogue_write_keeps_the_promises_and_the_screen_says_so(): void
    {
        $f = $this->merchant();
        $product = $this->product($f['store']->id, 10);

        $this->actingAs($f['merchant'])->post(route('stock-hold.store'), $this->form($product, ['quantity' => 4]));

        $this->assertSame(4, StockHolds::heldFor($f['store']->id, $product));

        /*
         * THE CATALOGUE WRITE, in the shape the importers and the product form use: an absolute
         * UPDATE of the column, through no service. `DB::table()` and not Eloquent on purpose —
         * that is literally what `WoocomProductController` does.
         */
        DB::table('products')->where('id', $product)->update(['product_stock' => 2]);

        $this->assertSame(
            4,
            StockHolds::heldFor($f['store']->id, $product),
            'the catalogue write TRIMMED the merchant\'s promises. Nothing reconstructs a hold, and '
            . 'cutting it to fit a stocktake deletes the promise while leaving the customer.'
        );

        $figures = InventoryQuantities::forProduct((int) $f['store']->id, $product);

        $this->assertSame(2, $figures['recorded']);
        $this->assertSame(0, $figures['available'], 'nothing is free to promise, which is correct');
        $this->assertSame(2, $figures['over_committed'],
            'the screen has no way to say HOW FAR past the shelf the promises go: `available` has '
            . 'clamped the magnitude away, so "0 free" reads exactly like "nothing is promised"');

        $body = $this->body($this->actingAs($f['merchant'])->get(route('stock-hold.index')));

        $this->assertStringContainsString('data-ss-over-committed="' . $product . '"', $body,
            'the reserved screen shows 0 free and does not say that two units more are promised '
            . 'than the merchant now has');

        $this->assertStringContainsString('2 more units are promised than you now have', $body);
    }

    public function test_a_hold_beyond_what_is_free_is_refused_with_its_own_sentence(): void
    {
        $f = $this->merchant();
        $product = $this->product($f['store']->id, 3);

        $this->actingAs($f['merchant'])->post(route('stock-hold.store'), $this->form($product, ['quantity' => 9]));

        $this->assertSame('You do not have that many units free to reserve.', session('error'));
        $this->assertSame(0, StockHolds::heldFor($f['store']->id, $product));
    }

    public function test_each_refusal_says_which_one_it_is(): void
    {
        $f = $this->merchant();
        $product = $this->product($f['store']->id, 10);

        foreach ([
            [['expires_at' => ''], 'Say when the reservation ends.'],
            [['expires_at' => now()->subDay()->format('Y-m-d')], 'Choose a date that has not already passed.'],
            [['expires_at' => now()->addDays(StockHolds::MAX_DAYS + 3)->format('Y-m-d')], 'A reservation cannot be kept that long.'],
            [['expires_at' => '2099-02-31'], 'Give a product, a quantity and what the units are for.'],
            [['quantity' => 0], 'Give a product, a quantity and what the units are for.'],
            [['holder_id' => ''], 'Give a product, a quantity and what the units are for.'],
            [['holder_type' => 'because_i_said_so'], 'Choose what the units are being held for.'],
            [['holder_type' => StockHolds::HOLDER_CART_LINE], 'Choose what the units are being held for.'],
            [['product_id' => 99999999], 'That product no longer exists.'],
        ] as [$overrides, $expected]) {
            $this->actingAs($f['merchant'])->post(route('stock-hold.store'), $this->form($product, $overrides));

            $this->assertSame($expected, session('error'), 'posted: ' . json_encode($overrides));
        }

        $this->assertSame(0, DB::table('product_stock_holds')->count());
    }

    /**
     * A `cart_line` HOLD CANNOT BE PLACED BY HAND, and the reason is not tidiness.
     *
     * No door in this repository places one, so a cart event could later release units out from
     * under a merchant who had promised them to a person standing in front of them.
     */
    public function test_a_merchant_cannot_place_a_holder_type_only_a_cart_would_own(): void
    {
        $f = $this->merchant();
        $product = $this->product($f['store']->id, 10);

        foreach ([StockHolds::HOLDER_CART_LINE, StockHolds::HOLDER_UNPAID_ORDER] as $type) {
            $this->actingAs($f['merchant'])->post(route('stock-hold.store'), $this->form($product, [
                'holder_type' => $type,
            ]));

            $this->assertSame('Choose what the units are being held for.', session('error'), $type);
        }

        $this->assertSame(0, StockHolds::heldFor($f['store']->id, $product));
    }

    // ──────────────────────────────────────────────────────────────────────── TENANT ISOLATION

    public function test_another_stores_product_cannot_be_reserved_from_this_screen(): void
    {
        $f = $this->merchant();

        $other = $this->makeMerchant();
        $otherStore = $this->makeStore($other);
        $foreign = $this->product($otherStore->id, 10);

        $this->actingAs($f['merchant'])->post(route('stock-hold.store'), $this->form($foreign));

        $this->assertSame(
            'That product is not in your store.',
            session('error'),
            'a foreign product was reserved, or it was reported as MISSING rather than as another '
            . 'store\'s -- two different facts'
        );

        $this->assertSame(0, DB::table('product_stock_holds')->count());
    }

    public function test_another_stores_hold_is_neither_listed_nor_releasable(): void
    {
        $f = $this->merchant();

        $other = $this->makeMerchant();
        $otherStore = $this->makeStore($other);
        $this->grantPermission(User::find($other->id), 'Edit Products');
        $other = User::find($other->id);
        $other->current_store = $otherStore->id;
        $other->save();

        $theirProduct = $this->product($otherStore->id, 10);
        $this->actingAs($other)->post(route('stock-hold.store'), $this->form($theirProduct, [
            'holder_id' => 'their-reference',
        ]));

        $theirHold = (int) DB::table('product_stock_holds')->value('id');
        $this->assertGreaterThan(0, $theirHold, 'premise: the other store reserved nothing');

        $body = $this->body($this->actingAs($f['merchant'])->get(route('stock-hold.index')));

        $this->assertStringNotContainsString('their-reference', $body,
            'one store\'s reservations are listed on another store\'s screen');
        $this->assertStringContainsString('Nothing is reserved', $body);

        $this->actingAs($f['merchant'])->post(route('stock-hold.release', ['hold' => $theirHold]));

        $this->assertSame(
            'That reservation is not in your store.',
            session('error'),
            'another store\'s reservation was released, or reported as MISSING rather than as '
            . 'another store\'s'
        );

        $this->assertSame(
            2,
            StockHolds::heldFor($otherStore->id, $theirProduct),
            'the other store\'s promised units became sellable, with no record of who freed them'
        );
    }

    public function test_releasing_a_reservation_that_is_not_there_is_not_a_500(): void
    {
        $f = $this->merchant();

        $response = $this->actingAs($f['merchant'])->post(route('stock-hold.release', ['hold' => 99999999]));

        $this->assertNotSame(500, $response->getStatusCode());
        $this->assertSame('That reservation no longer exists.', session('error'));
    }

    // ──────────────────────────────────────────────────────────────────────────── BOTH LANGUAGES

    public function test_the_screen_renders_in_arabic(): void
    {
        $f = $this->merchant();

        $response = $this->actingAs($f['merchant'])
            ->withSession(['LANGUAGE' => 'ar'])
            ->get(route('stock-hold.index'));

        $this->assertSame(200, $response->getStatusCode());

        $body = $this->body($response);

        /*
         * THE LOCALE GOES THROUGH THE SESSION. `SetLocate` runs on the whole `web` group and
         * re-reads the language every request, so an `App::setLocale()` in a test body is
         * overwritten before the view renders -- and an ABSENCE assertion then holds against an
         * English page. The premise is therefore asserted POSITIVELY first.
         */
        $this->assertStringContainsString('المخزون المحجوز', $body,
            'the page did not arrive in Arabic, so every Arabic assertion below is about an '
            . 'English page');

        $this->assertStringContainsString('احجز وحدات لغرض ما', $body);
        $this->assertStringContainsString('لا شيء محجوز', $body);

        $this->assertStringNotContainsString('Reserve units for something', $body,
            'an English string survives on the Arabic page, so a key is missing from ar.json -- '
            . 'which renders at HTTP 200 with English words in it and no error anywhere');
    }
}
