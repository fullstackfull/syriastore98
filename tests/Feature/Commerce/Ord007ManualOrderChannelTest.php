<?php

namespace Tests\Feature\Commerce;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `ORD-007` — A MANUAL ORDER RECORDS WHICH CHANNEL IT CAME OUT OF.
 * =================================================================================================
 *
 * THE REQUIREMENT, verbatim from `docs/development/master-plan/MASTER-PRODUCT-PLAN-v1.0-WITH-AMENDMENTS.md`
 * §04-C «الطلبات والتجهيز»:
 *
 *     «طلبات يدوية من الهاتف والمحادثة ونقاط البيع.»
 *     MANUAL ORDERS FROM THE PHONE, THE CONVERSATION AND POINTS OF SALE.
 *
 * THREE CHANNELS ARE NAMED AND THE COLUMN COULD TELL APART ONE. `orders.order_source` shipped with
 * `pos`, `manual` and `storefront`: the till was separate (`PosController` stamps `SOURCE_POS`) and
 * BOTH of the plan's other two channels — a phone call and a chat conversation — landed on the same
 * `manual`. So a merchant could see that an order had been typed and never which conversation it
 * came out of, and «كم من هذه الطلبات وصلت من واتساب بدل الهاتف» — a question about where to put
 * staff — had no answer on any screen.
 *
 * WHAT A MERCHANT CAN DO AFTER THIS THAT THEY COULD NOT DO BEFORE: say, on the order they are
 * typing, that the customer rang or that the customer messaged; read it back in the order list's
 * Source cell and on the order's own page; filter the list to one channel; and see the split in the
 * channel breakdown, which already groups by this column.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY THIS IS ADDITIVE RATHER THAN A NEW COLUMN, AND WHAT THAT BUYS
 * -------------------------------------------------------------------------------------------------
 *
 * Every reader of `order_source` already reads it THROUGH `Order::SOURCES` and
 * `Order::orderSourceLabel()` — the list's filter (`OrderDataTable::applyFilters()`, whose own
 * comment says "a value added to `Order::SOURCES` cannot become filterable in one place and not the
 * other"), the filter bar's `<select>`, `TableFilterMemory`'s receipt, and both analytics
 * `groupBy('order_source')` figures. So two values added to the vocabulary reach all of them with
 * no edit, and this file asserts that they did rather than assuming it.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE REFUSALS ARE THE POINT, NOT THE PERMISSIVENESS
 * -------------------------------------------------------------------------------------------------
 *
 * `Order::MANUAL_CHANNELS` is a STRICT SUBSET of `Order::SOURCES`, and a merchant-facing form may
 * post only from the subset. `storefront` is written by `PaymentService` and the gateway return
 * handlers and `pos` by the till; each of those writes records something the platform OBSERVED.
 * Accepting either from the manual form would let a typed order be labelled as a shopper's own
 * checkout or a counter sale — a fabrication of provenance in the one column built to answer
 * "which path created this order", and the same fabrication `order_source`'s no-default decision
 * forbids for NULL. Four cases below drive that refusal on both writers.
 */
class Ord007ManualOrderChannelTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private User $merchant;
    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->merchant = $this->makeMerchant();
        $this->store = $this->makeStore($this->merchant, ['default_language' => 'en']);
        $this->merchant->current_store = $this->store->id;
        $this->merchant->save();

        $this->grantPermission(User::find($this->merchant->id), 'Manage Order');
        $this->grantPermission(User::find($this->merchant->id), 'Show Order');

        $this->merchant = User::find($this->merchant->id);
    }

    // =============================================================================================
    //  1. THE VOCABULARY
    // =============================================================================================

    /**
     * THE SUBSET IS THE CONTROL. If `MANUAL_CHANNELS` ever equalled `SOURCES`, every refusal case
     * below would still pass on the merchant form (because `storefront` would then be a legal
     * channel) and the file would read green while a typed order could claim a shopper's checkout.
     * Asserted as a set relationship rather than as a literal list, so it holds when either list
     * grows.
     */
    public function test_the_manual_channels_are_a_strict_subset_of_the_vocabulary(): void
    {
        $this->assertSame([], array_diff(Order::MANUAL_CHANNELS, Order::SOURCES),
            'a channel the form offers that the vocabulary does not hold is a value the list '
            . 'filter refuses and the label map answers NULL for -- a brand new order rendering '
            . 'with no source at all');

        $this->assertNotContains(Order::SOURCE_STOREFRONT, Order::MANUAL_CHANNELS,
            'a typed order must not be able to claim a shopper\'s own checkout');
        $this->assertNotContains(Order::SOURCE_POS, Order::MANUAL_CHANNELS,
            'a typed order must not be able to claim a counter sale');

        $this->assertSame(Order::SOURCE_MANUAL, Order::MANUAL_CHANNELS[0],
            'MANUAL STAYS FIRST, which is what makes it the default: a merchant who does not '
            . 'answer records exactly what this form recorded before the field existed');
    }

    /**
     * THE PLAN'S THREE CHANNELS ARE THREE DISTINGUISHABLE STORED VALUES WITH THREE LABELS. This is
     * the requirement restated as an assertion, and it is the case that fails if somebody later
     * "simplifies" phone and chat back onto `manual`.
     */
    public function test_the_plans_three_channels_are_all_distinguishable(): void
    {
        $channels = [Order::SOURCE_POS, Order::SOURCE_PHONE, Order::SOURCE_CHAT];

        $this->assertSame($channels, array_values(array_unique($channels)),
            'two of the plan\'s three channels share a stored value, so one can never be told '
            . 'apart from the other');

        foreach ($channels as $channel) {
            $this->assertContains($channel, Order::SOURCES,
                "`{$channel}` is not in the vocabulary, so the list filter refuses it");
            $this->assertNotNull(Order::orderSourceLabel($channel),
                "`{$channel}` has no merchant-facing label, so an order from it renders as having "
                . 'no source at all');
        }
    }

    /**
     * AND THE ABSENCE STILL HAS NO NAME. The widening must not have introduced a value that means
     * "nobody recorded this": that is the fabrication `order_source`'s no-default decision exists
     * to prevent, and a wider vocabulary is exactly where somebody would add one.
     */
    public function test_the_absence_of_a_source_still_has_no_name(): void
    {
        foreach ([null, '', 'unknown', 'not_recorded', 'whatsapp', 'PHONE', 'Chat'] as $notAChannel) {
            $this->assertNull(Order::orderSourceLabel($notAChannel),
                'a name for the absence of a record -- or a spelling the writers never store -- is '
                . 'a name somebody can store, compare and filter on');
        }
    }

    // =============================================================================================
    //  2. THE MERCHANT WEB FORM
    // =============================================================================================

    public function test_a_merchant_records_an_order_taken_by_phone(): void
    {
        $this->assertSame(Order::SOURCE_PHONE, $this->postOrder(['order_source' => Order::SOURCE_PHONE]));
    }

    public function test_a_merchant_records_an_order_taken_in_chat(): void
    {
        $this->assertSame(Order::SOURCE_CHAT, $this->postOrder(['order_source' => Order::SOURCE_CHAT]));
    }

    /**
     * THE UNCHANGED PATH. No key posted is every call this form made before the field existed, and
     * it must still record `manual` -- not NULL, which would quietly un-stamp a writer the
     * `OrderSourceWriterCensusTest` ratchet exists to keep stamped.
     */
    public function test_an_unanswered_channel_still_records_a_typed_order(): void
    {
        $this->assertSame(Order::SOURCE_MANUAL, $this->postOrder([]));
    }

    /**
     * `?:` AND NOT `??`, measured. An empty-string post is what a `<select>` submits when a browser
     * or a script sends the field with no value chosen; `??` would store `''`, which the label map
     * answers NULL for -- so the order would reach the list with no source although the writer
     * stamped one.
     */
    public function test_an_empty_channel_still_records_a_typed_order(): void
    {
        $this->assertSame(Order::SOURCE_MANUAL, $this->postOrder(['order_source' => '']));
    }

    public function test_a_typed_order_cannot_claim_the_storefront(): void
    {
        $this->assertOrderRefused(['order_source' => Order::SOURCE_STOREFRONT]);
    }

    public function test_a_typed_order_cannot_claim_the_till(): void
    {
        $this->assertOrderRefused(['order_source' => Order::SOURCE_POS]);
    }

    public function test_a_channel_outside_the_vocabulary_is_refused(): void
    {
        $this->assertOrderRefused(['order_source' => 'whatsapp']);
    }

    /**
     * AND A SPELLING IS NOT A CHANNEL. `Rule::in` is case-sensitive, and that is deliberate here:
     * the analytics breakdown folds spellings when it READS, but the column must hold one spelling
     * per channel or `groupBy('order_source')` splits one channel into two rows.
     */
    public function test_a_different_spelling_of_a_real_channel_is_refused(): void
    {
        $this->assertOrderRefused(['order_source' => 'Phone']);
    }

    // =============================================================================================
    //  3. THE ADMIN APP'S OWN WRITER  (`POST api/admin/createOrderViaApi`)
    // =============================================================================================

    /**
     * PARITY, which Phase 02 requires for both surfaces: a merchant taking an order by phone while
     * standing in the shop should be able to say so from the app as well as from the web form.
     */
    public function test_the_admin_app_order_writer_records_the_channel_too(): void
    {
        $this->assertSame(Order::SOURCE_CHAT, $this->postOrderViaApi(['order_source' => Order::SOURCE_CHAT]));
    }

    /**
     * THE SHIPPED CLIENT IS UNAFFECTED, and this is the contract case rather than a nicety. The
     * Flutter admin app does not send this key, so every call it makes today takes the same branch
     * it took before: `manual`, byte for byte. `ApiResponser::error()` answers HTTP 200 and the
     * shipped app force-logs-out on any 401, so a rule that refused an absent key would be a
     * user-visible regression rather than a validation improvement.
     */
    public function test_an_existing_admin_app_call_is_unchanged(): void
    {
        $this->assertSame(Order::SOURCE_MANUAL, $this->postOrderViaApi([]));
    }

    public function test_the_admin_app_writer_refuses_an_observed_provenance(): void
    {
        $before = $this->orderCount();

        $response = $this->postOrderViaApiRaw(['order_source' => Order::SOURCE_STOREFRONT]);

        $this->assertSame($before, $this->orderCount(),
            'the admin API wrote an order claiming a provenance nobody observed');
        /*
         * KEYED ON THE REASON, AND MEASURED RATHER THAN ASSUMED. This handler validates with
         * `$request->validate()`, which throws `ValidationException` -- so a JSON caller gets
         * **422 with an `errors.order_source` entry**, not the `{status: 0}` envelope
         * `ApiResponser::error()` builds. My first version of this case asserted the envelope and
         * failed against correct behaviour.
         *
         * 422 IS THIS ENDPOINT'S EXISTING SHAPE for every other invalid field, so no client's
         * handling changes -- and the shipped app cannot reach this branch at all, because it does
         * not send the key. The one status that WOULD be a regression is 401, which the app treats
         * as a forced logout; this is not one.
         */
        $response->assertStatus(422);
        $response->assertJsonValidationErrors('order_source');
    }

    // =============================================================================================
    //  4. THE SCREENS
    // =============================================================================================

    /**
     * THE CONTROL OFFERS EXACTLY WHAT THE RULE ACCEPTS. A select offering `storefront` would be a
     * control that cannot work; a select missing `chat` would be a channel the merchant cannot
     * reach. Both halves asserted, because the two failures look identical on a screenshot.
     */
    public function test_the_create_order_screen_offers_exactly_the_manual_channels(): void
    {
        $body = $this->actingAs($this->merchant)->get('order/create')->getContent();

        $this->assertStringContainsString('name="order_source"', $body,
            'premise: the form carries the field the writer reads');

        foreach (Order::MANUAL_CHANNELS as $channel) {
            $this->assertStringContainsString('value="' . $channel . '"', $body);
            $this->assertStringContainsString((string) Order::orderSourceLabel($channel), $body);
        }

        $this->assertStringNotContainsString('value="' . Order::SOURCE_STOREFRONT . '"', $body,
            'the form offers a provenance only the storefront may write');
        $this->assertStringNotContainsString('value="' . Order::SOURCE_POS . '"', $body,
            'the form offers a provenance only the till may write');

        $this->assertMatchesRegularExpression(
            '/value="' . Order::SOURCE_MANUAL . '"[^>]*\bselected\b/',
            $body,
            'MANUAL MUST BE PRESELECTED. The default is what a merchant who does not touch this '
            . 'control records, and it has to be the honest one -- a typed order, channel '
            . 'unstated. An empty preselected option would offer the ABSENCE as a choice.'
        );
    }

    /**
     * THE LIST AND THE FILTER, together, because the cell without the filter is a label nobody can
     * act on and the filter without the cell is a predicate nobody can verify.
     */
    public function test_the_list_names_the_channel_and_the_filter_finds_only_it(): void
    {
        $phone = $this->listedOrder(['order_source' => Order::SOURCE_PHONE]);
        $chat = $this->listedOrder(['order_source' => Order::SOURCE_CHAT]);

        $cell = $this->sourceCellFor($phone);

        $this->assertStringContainsString('Taken by phone', $cell);
        $this->assertStringNotContainsString('Entered manually', $cell,
            'the cell flattens the channel back onto `manual`, which is the defect this slice '
            . 'exists to remove');

        /*
         * AND THE BADGE SAYS THE SAME KIND OF THING AS `manual`, deliberately: all three manual
         * channels carry `ss-badge--info` because they are one kind of provenance -- a human typed
         * this order -- and the LABEL beside the badge is what distinguishes them. The DS's rule is
         * that colour alone never carries the meaning; three new colours would be three decisions
         * the reader has to learn, and `ss-badge--brand` would stop meaning "the till".
         */
        $this->assertStringContainsString('ss-badge--info', $cell,
            'a manual channel draws no badge variant at all, so the cell reads as an '
            . 'unrecognised value');
        $this->assertStringNotContainsString('ss-badge--brand', $cell,
            '`ss-badge--brand` is the till\'s; a phone order wearing it makes the two '
            . 'indistinguishable at a glance, which is what this slice exists to fix');

        $this->assertSame([$phone], $this->dataTableRows(['ss_source' => Order::SOURCE_PHONE]),
            'the phone filter must return the phone order and nothing else');
        $this->assertSame([$chat], $this->dataTableRows(['ss_source' => Order::SOURCE_CHAT]));
    }

    /** The bar reads `Order::SOURCES`, so the two new channels must be offered without an edit. */
    public function test_the_filter_bar_offers_the_two_new_channels(): void
    {
        $body = $this->actingAs($this->merchant)->get(route('order.index'))->getContent();

        foreach ([Order::SOURCE_PHONE, Order::SOURCE_CHAT] as $channel) {
            $this->assertStringContainsString('value="' . $channel . '"', $body);
            $this->assertStringContainsString((string) Order::orderSourceLabel($channel), $body);
        }
    }

    /**
     * BILINGUAL, IN BOTH DIRECTIONS. Asserting the Arabic alone would pass if `en.json` happened to
     * carry the Arabic too; asserting the English absent is what proves the key resolved.
     *
     * The locale is set the way a real Arabic merchant sets it -- the `LANGUAGE` cookie -- because
     * `app()->setLocale('ar')` from a test body is undone by the `setlocate` middleware during the
     * request.
     */
    public function test_both_new_labels_are_arabic_in_arabic(): void
    {
        $body = $this->actingAs($this->merchant)
            ->withCookie('LANGUAGE', 'ar')
            ->get('order/create')
            ->getContent();

        foreach (['مأخوذ بالهاتف', 'مأخوذ بالمحادثة', 'كيف وصل هذا الطلب'] as $arabic) {
            $this->assertStringContainsString($arabic, $body,
                'an untranslated string here is a merchant-facing English word on an Arabic screen');
        }

        foreach (['Taken by phone', 'Taken in chat', 'How this order came in'] as $english) {
            $this->assertStringNotContainsString($english, $body,
                'the English is still on the Arabic screen, so the key did not resolve');
        }
    }

    // =============================================================================================
    //  5. THE STRUCTURAL CENSUS
    // =============================================================================================

    /**
     * NEITHER WRITER READS THE CHANNEL OFF THE REQUEST OBJECT.
     *
     * `CLAUDE.md`'s `P1-ORD-04`: `Request::__get` reads `all()` BEFORE route parameters, so
     * `$request->order_source` is caller input with no constraint attached -- it would bypass
     * `Rule::in(MANUAL_CHANNELS)` entirely and put `storefront` in the column. The validated array
     * carries only keys the rules named.
     *
     * Comment-stripped, because this file and both controllers discuss the very spellings it hunts
     * for, and a census that reads comments is satisfied -- or broken -- by prose about the thing it
     * measures.
     */
    public function test_neither_writer_reads_the_channel_off_the_request_object(): void
    {
        $writers = [
            'app/Http/Controllers/OrderController.php',
            'app/Http/Controllers/Api/DashboardController.php',
        ];

        foreach ($writers as $writer) {
            $source = $this->sourceWithoutComments($writer);

            foreach (['$request->order_source', "request('order_source')", "input('order_source')"] as $unchecked) {
                $this->assertStringNotContainsString($unchecked, $source,
                    "{$writer} reads the channel straight off the request, so `Rule::in` does not "
                    . 'constrain what reaches the column');
            }

            $this->assertStringContainsString('MANUAL_CHANNELS', $source,
                "{$writer} no longer constrains the channel to the manual subset");
        }
    }

    /**
     * THE SCREEN AND THE RULE READ ONE LIST, so the options cannot drift from what the validator
     * accepts. The failure this prevents is silent in both directions: an option the rule refuses
     * is a control that cannot work, and a channel the rule accepts but the screen omits is a
     * requirement nobody can reach.
     */
    public function test_the_screen_and_the_rule_read_the_same_list(): void
    {
        $form = (string) file_get_contents(base_path('resources/views/order/createOrder.blade.php'));
        $form = preg_replace('/\{\{--.*?--\}\}/s', '', $form) ?? $form;

        $this->assertStringContainsString('MANUAL_CHANNELS', $form,
            'the form spells its own option list, which can drift from the validator');

        foreach ([Order::SOURCE_PHONE, Order::SOURCE_CHAT] as $channel) {
            $this->assertStringNotContainsString('"' . $channel . '"', $form,
                "the form writes `{$channel}` as a literal rather than reading the vocabulary");
        }
    }

    // =============================================================================================
    //  HELPERS
    // =============================================================================================

    /** Post the merchant form and return the stored `order_source`, read from the raw table. */
    private function postOrder(array $extra): string
    {
        $before = $this->orderCount();

        $this->actingAs($this->merchant)->post('order', $this->validOrderPayload() + $extra);

        $this->assertSame($before + 1, $this->orderCount(),
            'premise: the form actually wrote an order. Without this every assertion about the '
            . 'stored value would be made against a row that is not there.');

        return (string) $this->latestSource();
    }

    private function assertOrderRefused(array $extra): void
    {
        $before = $this->orderCount();

        $response = $this->actingAs($this->merchant)->post('order', $this->validOrderPayload() + $extra);

        $this->assertSame($before, $this->orderCount(),
            'an order was written with a channel the rule refuses, so the provenance column now '
            . 'holds a value no path observed');

        // KEYED ON THE REASON, not on the status. A 302 is also what a permission redirect and a
        // "customer not found" branch answer, so the status alone cannot tell a refusal for THIS
        // reason from a refusal for any other.
        $response->assertSessionHasErrors('order_source');
    }

    /** The admin API half; returns the stored source. */
    private function postOrderViaApi(array $extra): string
    {
        $before = $this->orderCount();

        $this->postOrderViaApiRaw($extra);

        $this->assertSame($before + 1, $this->orderCount(),
            'premise: the admin API actually wrote an order');

        return (string) $this->latestSource();
    }

    private function postOrderViaApiRaw(array $extra)
    {
        $payload = $this->validOrderPayload();

        return $this->withHeader('Authorization', 'Bearer ' . $this->merchant->createToken('auth_token')->plainTextToken)
            ->postJson('/api/admin/createOrderViaApi?store_id=' . $this->store->id, [
                'customer_id' => $payload['customer_id'],
                'products' => [[
                    'product_id' => $payload['products'][0]['product_id'],
                    'quantity' => 1,
                    'price' => 10.00,
                ]],
                'payment_type' => 'cod',
                'payment_status' => 'Unpaid',
                'first_name' => 'Src', 'last_name' => 'Buyer',
                'email' => 'src@example.test', 'telephone' => '555000111',
                'address' => 'Street 1',
            ] + $extra);
    }

    /**
     * `withoutGlobalScopes()` and a raw read of the newest row.
     *
     * `Order` is in no `scoped_models` list so the scope adds no predicate either way, but the
     * store predicate is not optional: the fixture has one store today and an assertion that
     * holds only for that reason starts lying the moment a second one appears in `setUp()`.
     */
    private function latestSource(): ?string
    {
        $row = DB::table('orders')->where('store_id', $this->store->id)
            ->orderByDesc('id')->first();

        $this->assertNotNull($row, 'premise: there is an order to read');

        return $row->order_source;
    }

    private function orderCount(): int
    {
        return (int) DB::table('orders')->where('store_id', $this->store->id)->count();
    }

    /**
     * A listed order with a given channel. `SecurityTestCase::makeOrder()` writes through
     * `Order::create()` -- an Eloquent write, so the caching package flushes and a later read of
     * the list is not served the pre-write row. A raw `DB::table()->insert()` here would not.
     */
    private function listedOrder(array $attributes): int
    {
        return (int) $this->makeOrder($this->store, $attributes)->id;
    }

    /** The rendered Source cell for one order, taken from the list's own AJAX leg. */
    private function sourceCellFor(int $orderId): string
    {
        foreach ($this->dataTablePayload([]) as $row) {
            if ((int) ($row['id'] ?? 0) === $orderId) {
                $this->assertArrayHasKey('order_source', $row,
                    'premise: the list renders a source cell at all');

                return (string) $row['order_source'];
            }
        }

        $this->fail("order {$orderId} is not on the list, so its cell cannot be read");
    }

    private function dataTablePayload(array $query): array
    {
        $response = $this->actingAs($this->merchant)->get(route('order.index', $query + [
            'draw' => 1, 'start' => 0, 'length' => 100,
        ]), ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json']);

        $response->assertStatus(200);

        $payload = $response->json();

        $this->assertIsArray($payload, 'premise: the DataTable answered with JSON');
        $this->assertArrayHasKey('data', $payload, 'premise: the DataTable returned rows');

        return $payload['data'];
    }

    private function dataTableRows(array $query): array
    {
        return array_values(array_filter(array_map(
            static fn ($row) => isset($row['id']) ? (int) $row['id'] : null,
            $this->dataTablePayload($query)
        )));
    }

    private function validOrderPayload(): array
    {
        $product = Product::forceCreate([
            'name' => 'ord7', 'slug' => 'ord7-' . uniqid(),
            'price' => 10, 'sale_price' => 10, 'cost_price' => 4,
            'product_stock' => 9, 'track_stock' => 1, 'variant_product' => 0,
            'stock_status' => 'in_stock', 'status' => 1,
            'store_id' => $this->store->id, 'created_by' => $this->store->created_by,
        ]);

        $customer = Customer::forceCreate([
            'first_name' => 'Ord', 'last_name' => 'Seven',
            'email' => 'ord7' . uniqid() . '@example.test',
            'password' => bcrypt('not-a-real-password'), 'store_id' => $this->store->id,
        ]);

        return [
            'customer_id' => $customer->id,
            'products' => [['product_id' => $product->id, 'quantity' => 1, 'price' => 10]],
            'payment_type' => 'cod',
            'payment_status' => 'Unpaid',
            'final_price' => 10,
            'first_name' => 'Ord', 'last_name' => 'Seven',
            'email' => 'ord7@example.test', 'telephone' => '1',
            'address' => 'x', 'city' => 'y', 'state' => 'z', 'country' => 'q',
        ];
    }
}
