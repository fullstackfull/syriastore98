<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\OrderPickListController;
use App\Models\Order;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Support\Orders\PickList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `ORD-008` — THE WAVE PICK LIST DOOR AND ITS DOCUMENT.
 *
 * ===============================================================================================
 *  EVERY REFUSAL IS KEYED ON ITS REASON, NOT ON ITS STATUS.
 * ===============================================================================================
 *
 * CLAUDE.md: *"key a refusal assertion on the REASON: a gateless handler's own 'not found' branch
 * is also a 302, so a 302 from a missing row and a 302 from a gate are the same status and
 * opposite facts."* This door answers 302 for **four different reasons** — no permission, an
 * operator who has selected no merchant, no resolvable store, and an empty wave — so a status
 * assertion here would be satisfied by all four and prove none. Each case below reads the flashed
 * message.
 *
 * AND THE ORDERING OF THE GATE IS ITSELF ASSERTED. `permissions_as_gates => false`, so
 * `isAbleTo()` alone REFUSES the platform operator — on a database built from source no role holds
 * the order permissions at all. `OrderPolicy::allow()` records that exact ordering mistake having
 * locked the operator out of four handlers. The operator case is therefore not a nicety: it is the
 * half that fails if somebody "simplifies" the handler to a single `isAbleTo()`.
 */
class Ord008PickListDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $merchant;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        /* Burn store id 1: `getCurrentStore()` answers the literal 1 for an operator with an empty
           `current_store`, so a store under test that IS store 1 collapses two distinct numbers —
           and the unselected-operator case below would then pass for the wrong reason. */
        $decoy = $this->makeMerchant();
        $this->makeStore($decoy);

        $this->merchant = $this->makeMerchant();
        $this->store = $this->makeStore($this->merchant, ['default_language' => 'en']);
        $this->merchant->current_store = $this->store->id;
        $this->merchant->save();

        $this->grantPermission(User::find($this->merchant->id), 'Show Order');
        $this->merchant = User::find($this->merchant->id);
    }

    private function orderOf(Store $store, string $name = 'Woollen scarf', int $qty = 3): Order
    {
        $product = Product::forceCreate([
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name) . '-' . uniqid(),
            'description' => 'x',
            'price' => 10,
            'trending' => 0,
            'status' => 1,
            'variant_product' => 0,
            'track_stock' => 1,
            'product_stock' => 50,
            'stock_status' => 'in_stock',
            'store_id' => $store->id,
            'created_by' => $this->merchant->id,
        ]);
        (new Product)->flushCache();

        return $this->makeOrder($store, [
            'product_id' => (string) $product->id,
            'delivered_status' => 4,
            'payment_status' => 'Paid',
            'product_json' => json_encode([[
                'product_id' => $product->id,
                'name' => $name,
                'qty' => $qty,
                'quantity' => $qty,
                'price' => 10,
                'orignal_price' => 10,
                'final_price' => 10,
                'variant_id' => null,
                'variant_name' => null,
            ]]),
        ]);
    }

    private function wave(User $actor, array $orderIds)
    {
        return $this->actingAs($actor->fresh())
            ->from(route('order.index'))
            ->get(route('order.pick_list', ['orders' => $orderIds]));
    }

    /** PREMISE: the route exists and the owning merchant gets the document. */
    public function test_the_owning_merchant_gets_the_document(): void
    {
        $order = $this->orderOf($this->store);

        $response = $this->wave($this->merchant, [$order->id]);

        $this->assertSame(200, $response->getStatusCode(),
            'the pick list did not render for the owning merchant, so every refusal case below '
            . 'would pass against a door that refuses everybody. Body: '
            . substr((string) $response->getContent(), 0, 400));

        $body = (string) $response->getContent();
        $this->assertStringContainsString('data-pick-list', $body);
        $this->assertStringContainsString('Woollen scarf', $body);
        $this->assertStringContainsString('#' . $order->product_order_id, $body,
            'the document does not name the order by the reference every other order surface shows');
    }

    /** A staff member of the same store with no `Show Order` is refused BY REASON. */
    public function test_a_merchant_without_the_read_permission_is_refused_by_reason(): void
    {
        $order = $this->orderOf($this->store);

        $staff = $this->makeStaff($this->merchant);

        $response = $this->wave($staff, [$order->id]);

        $response->assertSessionHas('error', __(OrderPickListController::REFUSED_NOT_AUTHORISED));
        $this->assertStringNotContainsString('Woollen scarf', (string) $response->getContent());
    }

    /**
     * ANOTHER TENANT'S ORDER IS NOT IN THE DOCUMENT, and the refusal is a COUNT rather than the
     * order's own reference: echoing back an id that belongs to another tenant confirms its
     * existence, and the merchant can neither act on nor verify a number they do not own.
     */
    public function test_a_foreign_order_is_absent_from_the_document_and_only_counted(): void
    {
        $mine = $this->orderOf($this->store);

        [, $otherStore] = $this->makeTenant();
        $theirs = $this->orderOf($otherStore, 'THEIR SECRET PRODUCT', 9);

        $response = $this->wave($this->merchant, [$mine->id, $theirs->id]);

        $this->assertSame(200, $response->getStatusCode());
        $body = (string) $response->getContent();

        $this->assertStringNotContainsString('THEIR SECRET PRODUCT', $body,
            'ANOTHER TENANT\'S PRODUCT NAME IS ON THIS MERCHANT\'S PICK LIST.');
        $this->assertStringNotContainsString((string) $theirs->product_order_id, $body,
            'the foreign order\'s reference leaked onto the document');
        $this->assertStringContainsString('data-pick-list-refused', $body,
            'the merchant was not told an order they asked for was left out, so a short wave is '
            . 'silent and the picker finds out at dispatch');
    }

    /** A wave naming only foreign or missing orders is refused BY REASON, not rendered empty. */
    public function test_a_wave_of_nothing_this_store_owns_is_refused_by_reason(): void
    {
        [, $otherStore] = $this->makeTenant();
        $theirs = $this->orderOf($otherStore, 'Not mine', 1);
        $missing = (int) DB::table('orders')->max('id') + 5000;

        $response = $this->wave($this->merchant, [$theirs->id, $missing]);

        $response->assertSessionHas('error', __(OrderPickListController::REFUSED_NO_ORDERS));
    }

    /** And naming no orders at all gets the same reason, not a 500 and not an empty document. */
    public function test_naming_no_orders_is_refused_by_reason(): void
    {
        $response = $this->actingAs($this->merchant->fresh())
            ->from(route('order.index'))
            ->get(route('order.pick_list'));

        $response->assertSessionHas('error', __(OrderPickListController::REFUSED_NO_ORDERS));
    }

    /**
     * THE PLATFORM OPERATOR, BOTH HALVES, AND THE SECOND IS THE ONE A READER SKIPS.
     *
     * (1) An operator who HAS selected a merchant gets the document — `isAbleTo()` alone would
     *     refuse them, which is the ordering defect `OrderPolicy::allow()` records.
     * (2) An operator who has selected NOBODY is refused, because `getCurrentStore()` answers the
     *     literal `1` for them ("Default store for super admin", its own comment) and would
     *     otherwise print whichever tenant owns store 1 — a disclosure, since this handler reads.
     *     `P4-F031` and Owner Decision 7 forbid the write form of exactly this.
     */
    public function test_the_operator_is_served_when_a_merchant_is_selected_and_refused_when_not(): void
    {
        $order = $this->orderOf($this->store);

        $operator = $this->makeMerchant();
        $operator->type = 'super admin';
        $operator->current_store = $this->store->id;
        $operator->save();

        $served = $this->wave($operator, [$order->id]);

        $this->assertSame(200, $served->getStatusCode(),
            'THE PLATFORM OPERATOR WAS REFUSED A DOCUMENT THEY MAY LEGITIMATELY PRINT. '
            . 'isAbleTo() alone refuses the operator -- no role holds the order permissions on a '
            . 'database built from source -- so the operator limb must be asked FIRST. Body: '
            . substr((string) $served->getContent(), 0, 300));
        $this->assertStringContainsString('Woollen scarf', (string) $served->getContent());

        $operator->current_store = null;
        $operator->save();

        $unselected = $this->wave($operator, [$order->id]);

        $unselected->assertSessionHas('error', __(OrderPickListController::REFUSED_NO_STORE));
        $this->assertStringNotContainsString('Woollen scarf', (string) $unselected->getContent(),
            'AN OPERATOR WHO HAS CHOSEN NO MERCHANT PRINTED STORE 1\'S ORDERS. getCurrentStore() '
            . 'answers the literal 1 for them.');
    }

    /**
     * THE DOCUMENT IS BILINGUAL AND DIRECTIONAL FROM THE STORE, not from the viewer.
     *
     * `P1-SEC-11` criteria 1 and 4: a read of `Utility::Setting()` in the view would resolve the
     * VIEWER's store, so a platform operator printing an Arabic merchant's wave got an
     * `lang="en"` with no `dir` that no Arabic stylesheet could match.
     */
    public function test_the_document_takes_its_language_and_direction_from_the_store(): void
    {
        /*
         * THE LANGUAGE AND THE DIRECTION ARE TWO SEPARATE STORED FACTS, and a first draft of this
         * case conflated them: it set `stores.default_language = 'ar'` and asserted `dir="rtl"`,
         * which failed against CORRECT behaviour — the document rendered `lang="ar" dir="ltr"`.
         * MEASURED: `DocumentDirection::localeFor()` reads the `stores.default_language` COLUMN,
         * while `::isRtl()` reads the `SITE_RTL` SETTING row and treats an absent row as `off`,
         * which is `Utility::Setting()`'s own documented default. So an Arabic store that never
         * set the flag legitimately prints left-to-right, and both halves are asserted here rather
         * than one being inferred from the other.
         */
        DB::table('stores')->where('id', $this->store->id)->update(['default_language' => 'ar']);
        \Illuminate\Support\Facades\Cache::flush();

        $order = $this->orderOf($this->store);

        $beforeFlag = (string) $this->wave($this->merchant, [$order->id])->getContent();

        $this->assertStringContainsString('lang="ar"', $beforeFlag,
            'the language did not come from the store\'s own column');
        $this->assertStringContainsString('dir="ltr"', $beforeFlag,
            'an Arabic store with no SITE_RTL row printed right-to-left, so the direction is being '
            . 'inferred from the language instead of read from the setting');

        /* `Setting` is `Cachable` and several handlers read the platform admin through
           `Cache::remember('admin_details')`, so a fixture written without a flush leaves the
           document rendering the pre-fixture value — the measured false reading CLAUDE.md records
           three times. The sibling packing-list test does exactly this. */
        \App\Models\Setting::create([
            'name' => 'SITE_RTL',
            'value' => 'on',
            'store_id' => $this->store->id,
            'created_by' => $this->merchant->id,
        ]);
        (new \App\Models\Setting)->flushCache();
        \Illuminate\Support\Facades\Cache::flush();

        $body = (string) $this->wave($this->merchant, [$order->id])->getContent();

        $this->assertStringContainsString('dir="rtl"', $body,
            'the store turned SITE_RTL on and its pick list still rendered left-to-right');
        $this->assertStringContainsString('lang="ar"', $body);
        $this->assertStringNotContainsString('text-align: right', $body,
            'a PHYSICAL direction reached the stylesheet; this document must use logical '
            . 'properties (`start`/`end`) so one stylesheet serves both directions');
        $this->assertStringNotContainsString('text-align: left', $body,
            'a physical direction reached the stylesheet');
    }

    /**
     * THE BARCODE IS AN ESCAPED DATA URI AND THE DOCUMENT HOLDS NO RAW PRINT.
     *
     * `UnescapedOutputCensusTest` requires every `{!! !!}` to be safe by shape or named in its
     * inventory with a disposition code. Rendering the barcode as inline SVG would have added one;
     * a base64 PNG in an `<img src>` through `{{ }}` adds none. Asserted on the SOURCE, because
     * that is what the census reads, and on the rendered body, because an `<img>` that is not
     * there proves nothing.
     */
    public function test_the_document_renders_an_escaped_barcode_and_adds_no_raw_print(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/resources/views/order/pick-list.blade.php');

        // Blade comments stripped first: this file's own prose explains why it has no raw print,
        // and a census that read the comment would be satisfied by the explanation.
        $code = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source);

        $this->assertStringNotContainsString('{!!', $code,
            'the pick list document gained a raw print, which UnescapedOutputCensusTest requires '
            . 'to be classified. Render the barcode as a base64 PNG data URI instead.');
        $this->assertStringContainsString('data:image/png;base64,{{', $code,
            'the barcode is no longer an escaped data URI');
    }

    /**
     * THE MERCHANT ENTRY POINT, because a controller plus a route is not a finished feature. The
     * board column IS the wave, and the control is offered only when the column is whole — a
     * truncated column would hand a picker a silently short wave.
     */
    public function test_the_board_offers_the_wave_control_and_the_control_reaches_the_document(): void
    {
        $board = (string) file_get_contents(dirname(__DIR__, 3) . '/resources/views/order/kanban.blade.php');
        $code = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $board);

        $this->assertStringContainsString("route('order.pick_list'", $code,
            'the order board no longer links to the wave pick list, so the feature has no door '
            . 'onto it from anywhere a merchant stands');
        $this->assertStringContainsString('PickList::MAX_ORDERS', $code,
            'the board offers the control without bounding it by the service\'s own cap');
        $this->assertStringContainsString('$ssCount <= $ssOrders->count()', $code,
            'the control is offered on a TRUNCATED column, so a picker would be handed a wave '
            . 'silently short of orders -- the exact failure the refused count exists to surface');

        // And the cap the view cites is the service's, not a copy of its value.
        $this->assertGreaterThan(0, PickList::MAX_ORDERS);
    }

    /**
     * THE CARDS SCREEN ASKS FOR A DIFFERENT PERMISSION FROM THE DOCUMENT IT LINKS TO, and that is
     * measured rather than assumed: `OrderController::order_grid_view()` is
     * `mayUseOrderScreen('Manage Order')` while `OrderPickListController` asks `Show Order`,
     * because printing is a read. So a principal holding only the read permission never reaches
     * the screen that offers the control. The asymmetry is PRE-EXISTING and is not changed here —
     * widening or narrowing an order permission is a security-control change — but a test that did
     * not grant the screen's own permission would read the 302 as a missing link.
     */
    private function grantOrderScreenPermission(): void
    {
        $this->grantPermission(User::find($this->merchant->id), 'Manage Order');
        $this->merchant = User::find($this->merchant->id);
    }

    /**
     * THE SECOND MERCHANT DOOR, AND IT IS DRIVEN RATHER THAN READ OFF THE BLADE.
     *
     * The board case above scans source, which is the weaker instrument: it proves the markup
     * exists and not that a merchant standing on a screen is offered the control. `order.pick_list`
     * had exactly ONE door, the board's per-column link — its own note says the route *"otherwise
     * has no door onto it"* — so a merchant triaging on the CARDS view had to change screens to
     * print a wave. This drives the cards screen itself and then FOLLOWS the link it finds, so the
     * assertion is reach, not presence.
     *
     * No new contract: the ids travel in `orders[]` exactly as the board sends them and
     * `OrderPickListController::index()` re-filters them against the PRINCIPAL's store, which is
     * why `test_a_foreign_order_is_absent_from_the_document_and_only_counted` still bounds this
     * door too.
     */
    public function test_the_cards_screen_offers_the_wave_control_and_the_link_reaches_the_document(): void
    {
        $this->grantOrderScreenPermission();

        $first = $this->orderOf($this->store, 'Woollen scarf');
        $second = $this->orderOf($this->store, 'Leather belt');

        $cards = $this->actingAs($this->merchant->fresh())->get(route('order.grid'));

        $cards->assertStatus(200);
        /* `e()` and not the bare URL: Blade escapes the `&` between the two `orders[]` parameters,
           so a literal `route()` string is absent from correct markup. Asserted as the ESCAPED
           href rather than loosened to a path, because the ids are the whole claim — the control
           must carry the page's orders, newest first, exactly as the screen lists them. */
        /* THE SET, NOT THE SEQUENCE, and the href is read out of the page rather than reconstructed.
           Two reasons, both measured: Blade escapes the `&` between the two `orders[]` parameters,
           so a literal `route()` string is absent from correct markup; and the cards screen orders
           by `created_at desc`, which for two rows inserted in the same second is a tie the
           database breaks by insertion. Asserting a sequence would therefore red on a cosmetic
           re-sort while saying nothing more than this does -- the claim is that the control
           carries exactly the orders the page is showing. */
        preg_match('~order-pick-list\?[^"]*~', (string) $cards->getContent(), $m);

        $this->assertNotEmpty($m, 'the cards screen offers no link to the wave pick list, so the '
            . 'feature still has only the board as a door onto it.');

        parse_str(html_entity_decode((string) parse_url($m[0], PHP_URL_QUERY)), $query);

        $offered = array_map('intval', (array) ($query['orders'] ?? []));
        sort($offered);
        $expected = [$first->id, $second->id];
        sort($expected);

        $this->assertSame($expected, $offered,
            'the wave control does not carry exactly the orders on the page.');

        /* And the link WORKS from here, which is the half a markup assertion cannot reach: both
           orders' lines are on the document the control leads to. */
        $document = $this->actingAs($this->merchant->fresh())
            ->from(route('order.grid'))
            ->get(route('order.pick_list', ['orders' => [$first->id, $second->id]]));

        $document->assertStatus(200);
        $document->assertSee('Woollen scarf', false);
        $document->assertSee('Leather belt', false);
    }

    /**
     * AND IT IS WITHHELD WHEN THE PAGE IS NOT THE WHOLE WAVE — the cards analogue of the board's
     * "only when the column is whole" rule, and the reason the control is conditional rather than
     * always present.
     *
     * `order_grid_view()` paginates at 16. On a filtered set of 17 the page a merchant is looking
     * at is an arbitrary SLICE, so a link built from `$orders->pluck('id')` would hand a picker a
     * wave silently short of the rest — the exact failure `PickList`'s `refused` count exists to
     * surface. Driven at the boundary: 16 offers the control, 17 does not.
     */
    public function test_the_cards_screen_withholds_the_control_when_the_filtered_set_spills_a_page(): void
    {
        $this->grantOrderScreenPermission();

        for ($i = 0; $i < 16; $i++) {
            $this->makeOrder($this->store);
        }

        $whole = $this->actingAs($this->merchant->fresh())->get(route('order.grid'));
        $whole->assertStatus(200);
        $this->assertStringContainsString('order-pick-list', (string) $whole->getContent(),
            'premise: at exactly one page the control must be offered, or the negative below '
            . 'passes because the control is never offered at all.');

        $this->makeOrder($this->store);

        $spilled = $this->actingAs($this->merchant->fresh())->get(route('order.grid'));
        $spilled->assertStatus(200);
        $this->assertStringNotContainsString('order-pick-list', (string) $spilled->getContent(),
            'the cards screen offers a wave built from ONE PAGE of a multi-page filtered set, so '
            . 'a picker would be handed a wave silently short of every order on the later pages.');
    }

    /**
     * IT WRITES NOTHING. Printing a document must not advance a fulfilment stage: that stays with
     * `OrderFulfilment`, per order, where the owner's 2026-11-29 stage decision put it. A document
     * with a side effect is a state change nobody can see in the route list.
     */
    public function test_printing_the_wave_changes_no_order_state(): void
    {
        $order = $this->orderOf($this->store);

        $before = DB::table('orders')->where('id', $order->id)->first();
        $stagesBefore = \Illuminate\Support\Facades\Schema::hasTable('order_fulfilment_stages')
            ? DB::table('order_fulfilment_stages')->count()
            : null;

        $this->assertSame(200, $this->wave($this->merchant, [$order->id])->getStatusCode());

        $after = DB::table('orders')->where('id', $order->id)->first();

        $this->assertEquals($before, $after, 'printing the pick list changed the order row');

        if ($stagesBefore !== null) {
            $this->assertSame($stagesBefore, DB::table('order_fulfilment_stages')->count(),
                'printing the pick list recorded a fulfilment stage');
        }
    }
}
