<?php

namespace Tests\Feature\Commerce;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Store;
use App\Models\User;
use App\Services\OrderTotalReconciler;
use App\Services\ProductStockService;
use App\Support\Channels\ChannelCatalogue;
use App\Support\Channels\ChannelImportExceptions;
use App\Support\Channels\ChannelOrderFetcher;
use App\Support\Channels\ChannelOrderImporter;
use App\Support\Channels\ExternalOrderImport;
use App\Support\Channels\ExternalOrderPayload;
use App\Support\Channels\MerchantChannelAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `P04-CH-01` / `CHAN-004` — THE MERCHANT'S OWN IMPORT SCREEN, AND WHAT IT IS ALLOWED TO REACH.
 * =================================================================================================
 *
 * §04-G's fourth obligation is *«استيراد الطلبات الخارجية دون تكرار»* — importing external orders
 * without duplication — and `ChannelOrderImportTest` is the evidence for the engine. This file is
 * the evidence for the three HTTP doors, which is where the risk actually is: a channel id arriving
 * from a URL, an exception-line id and a product id arriving from a form, and a principal who may be
 * a shopper, another merchant or the platform operator.
 *
 * **WHAT A MERCHANT COULD NOT DO BEFORE AND CAN NOW, each a case below:** see the orders a channel
 * has sent and what each one became; see the LINES an import could not understand, with a reason
 * rather than a silence; answer one of those lines from a dropdown of their own products; and press
 * a button to bring new orders in.
 *
 * -------------------------------------------------------------------------------------------------
 * NO OUTBOUND CALL LEAVES THIS CONTAINER FROM THIS FILE
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md: *"THIS CONTAINER HAS OUTBOUND EGRESS."* The controller injects NO transport, so a
 * reachable fetch would use the real `ShopifyAdminApi::get()`. Every fetch case here therefore
 * drives a channel whose code has **no inbound capability at all**, which
 * `ChannelOrderFetcher::fetch()` refuses before the credential is read, let alone the transport —
 * and {@see test_premise_no_fetch_this_file_drives_can_reach_a_transport()} re-derives that from
 * `ChannelOrderFetcher::INBOUND_CAPABILITY` rather than from this paragraph, because a promise in
 * prose about egress is the exact thing CLAUDE.md records being believed and being wrong.
 *
 * The held lines these cases need are produced by calling the IMPORTER directly, which touches no
 * network by construction: it takes a payload.
 *
 * -------------------------------------------------------------------------------------------------
 * EVERY REFUSAL IS DRIVEN BY CALLING THE HANDLER, AND KEYED ON ITS REASON
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md, twice: *"A HANDLER-LEVEL CHECK BEHIND AN `abort()`ING MIDDLEWARE IS INVISIBLE TO AN
 * HTTP TEST"*, and *"key a refusal assertion on the REASON"* — a 302 from a missing row and a 302
 * from a gate are the same status and opposite facts. So the gate cases call the controller method
 * and assert the flash sentence this feature alone emits.
 */
final class MerchantChannelImportScreenTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const SHOP = 'merchant-shop';

    private function catalogue(): ChannelCatalogue
    {
        return new ChannelCatalogue(DB::connection());
    }

    private function controller(): \App\Http\Controllers\MerchantChannelController
    {
        return app(\App\Http\Controllers\MerchantChannelController::class);
    }

    private function importer(): ChannelOrderImporter
    {
        return new ChannelOrderImporter(
            DB::connection(),
            $this->catalogue(),
            new ExternalOrderImport(DB::connection()),
            new ChannelImportExceptions(DB::connection()),
            new ProductStockService(),
            new OrderTotalReconciler()
        );
    }

    private function exceptions(): ChannelImportExceptions
    {
        return new ChannelImportExceptions(DB::connection());
    }

    /** @return array{0: User, 1: Store} */
    private function merchantWithStore(string $language = 'en'): array
    {
        $merchant = $this->makeMerchant(['language' => $language]);
        $store = $this->makeStore($merchant);

        $merchant->current_store = $store->id;
        $merchant->save();

        $this->grantPermission($merchant, MerchantChannelAccess::PERMISSION);

        return [User::find($merchant->id), $store];
    }

    /**
     * A ready channel whose code has NO inbound order capability.
     *
     * The code is unique per fixture and is deliberately not `shopify`:
     * `ChannelOrderFetcher::INBOUND_CAPABILITY` has no entry for it, so `fetch()` answers
     * `refused_no_inbound_capability` and no credential lookup and no transport is ever reached.
     * That is what makes every fetch case in this file safe in a container with egress.
     */
    private function channelWithNoInboundClient(int $storeId): int
    {
        $id = $this->catalogue()->registerChannel($storeId, [
            'code' => 'chan-' . $this->uniqueFixtureRef(),
            'name' => 'A channel with no inbound client',
            'is_ready' => true,
        ]);

        $this->assertNotNull($id, 'the fixture channel was not registered');

        return (int) $id;
    }

    private function makeProduct(int $storeId, string $name = 'Import screen fixture'): int
    {
        return (int) DB::table('products')->insertGetId([
            'name' => $name . ' ' . $this->uniqueFixtureRef(),
            'slug' => 'import-screen-' . $this->uniqueFixtureRef(),
            'price' => 100, 'sale_price' => 0, 'status' => 1,
            'product_stock' => 10, 'track_stock' => 0, 'variant_product' => 0,
            'store_id' => $storeId, 'created_by' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Hold one order on one unmatchable line, through the engine, with no network involved. */
    private function holdAnOrder(int $storeId, int $channelId, string $externalId = 'EXT-SCREEN'): void
    {
        $payload = ExternalOrderPayload::fromArray([
            'external_order_id' => $externalId,
            'lines' => [[
                'ref' => 'l1', 'sku' => 'NOT-MINE-7', 'name' => 'Something the channel sells',
                'quantity' => 2, 'unit_price' => '55.0000',
            ]],
            'customer' => ['first_name' => 'Rana', 'email' => 'rana@example.test'],
        ]);

        $this->assertNotNull($payload, 'premise: the fixture payload was refused');

        $this->assertSame(
            ChannelOrderImporter::AWAITING_MAPPING,
            $this->importer()->import($storeId, $channelId, self::SHOP, $payload)['outcome'],
            'premise: the fixture order was not held, so the screen has nothing to show'
        );
    }

    private function body($response): string
    {
        return (string) preg_replace('/\s+/', ' ', $response->getContent());
    }

    // ---- WHAT THE MERCHANT SEES ------------------------------------------------------------ //

    /**
     * THE SCREEN CARRIES BOTH LISTS AND THE ANSWER FORM.
     *
     * The second list is what makes the obligation complete: a screen with only the ledger would
     * tell a merchant an order arrived and never why it has not become an order.
     */
    public function test_the_import_screen_shows_the_held_line_its_reason_and_a_way_to_answer_it(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $channel = $this->channelWithNoInboundClient($store->id);
        $product = $this->makeProduct($store->id, 'Mine');
        $this->holdAnOrder($store->id, $channel);

        $response = $this->actingAs($merchant)->get(route('merchant.channels.imports', $channel));

        $response->assertOk();
        $body = $this->body($response);

        // THE LEDGER HALF: the order was seen, and it is not finished.
        $this->assertStringContainsString('EXT-SCREEN', $body);
        $this->assertStringContainsString('Seen, not finished', $body);

        // THE EXCEPTION HALF: what the channel called it, and WHY it is waiting.
        $this->assertStringContainsString('NOT-MINE-7', $body);
        $this->assertStringContainsString('This code is not one of your products', $body);

        // AND THE WAY TO ANSWER, with this merchant's own product offered.
        $this->assertStringContainsString(route('merchant.channels.imports.resolve', $channel), $body);
        $this->assertStringContainsString('value="' . $product . '"', $body);

        $this->assertStringContainsString('ss-channel-import-screen-end', $body,
            'the screen did not render to its end, so an assertion above could pass on chrome alone');
    }

    /**
     * ONLY THIS STORE'S PRODUCTS ARE OFFERED, and both halves are asserted.
     *
     * A dropdown is not a control — {@see test_a_merchant_cannot_answer_a_line_with_another_stores_product()}
     * drives the server side — but offering another store's catalogue would show one merchant
     * another's product names, which is a disclosure on its own.
     */
    public function test_the_answer_dropdown_offers_only_this_stores_products(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        [$otherMerchant, $otherStore] = $this->merchantWithStore();

        $mine = $this->makeProduct($store->id, 'Soap of mine');
        $theirs = $this->makeProduct($otherStore->id, 'Soap of theirs');

        $channel = $this->channelWithNoInboundClient($store->id);
        $this->holdAnOrder($store->id, $channel);

        $body = $this->body($this->actingAs($merchant)->get(route('merchant.channels.imports', $channel)));

        $this->assertStringContainsString('value="' . $mine . '"', $body);
        $this->assertStringNotContainsString('value="' . $theirs . '"', $body);
        $this->assertStringNotContainsString('Soap of theirs', $body);
    }

    /** The import screen is reachable from the channel list, or a merchant never finds it. */
    public function test_the_channel_list_links_to_the_import_screen(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $channel = $this->channelWithNoInboundClient($store->id);

        $body = $this->body($this->actingAs($merchant)->get(route('merchant.channels')));

        $this->assertStringContainsString(route('merchant.channels.imports', $channel), $body);
        $this->assertStringContainsString('See orders from this channel', $body);
    }

    /**
     * AN ARABIC-READING MERCHANT GETS THE ARABIC SENTENCES.
     *
     * Every string the screen says itself is `__()` and declared in both files, so this case is
     * what proves the Arabic half is wired rather than merely present in `ar.json`.
     */
    public function test_an_arabic_reading_merchant_sees_the_screen_in_arabic(): void
    {
        [$merchant, $store] = $this->merchantWithStore('ar');
        $channel = $this->channelWithNoInboundClient($store->id);
        $this->holdAnOrder($store->id, $channel);

        $body = $this->body($this->actingAs($merchant)->get(route('merchant.channels.imports', $channel)));

        $this->assertStringContainsString('بنود تنتظر قرارك', $body);
        $this->assertStringContainsString('هذا الرمز ليس من رموز منتجاتك', $body);
        $this->assertStringContainsString('وصل ولم يكتمل', $body);
    }

    // ---- THE FETCH DOOR -------------------------------------------------------------------- //

    /**
     * A CHANNEL THIS PLATFORM CANNOT READ ORDERS FROM SAYS SO, AND SAYS NOTHING WILL CHANGE IT.
     *
     * The sentence matters as much as the refusal: a merchant told only *"could not fetch"* goes
     * looking for a setting to fix, and there is none. A missing CAPABILITY and a missing CREDENTIAL
     * are different facts with different next actions, which is why the engine keeps two outcomes.
     */
    public function test_a_channel_with_no_inbound_client_refuses_the_fetch_and_names_why(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $channel = $this->channelWithNoInboundClient($store->id);

        $response = $this->actingAs($merchant)->post(route('merchant.channels.imports.fetch', $channel));

        $response->assertRedirect(route('merchant.channels.imports', $channel));
        $response->assertSessionHas(
            'error',
            'This platform cannot yet read orders from this kind of channel. Nothing you change here will alter that.'
        );

        $this->assertSame(0, Order::withoutGlobalScopes()->count(),
            'a refused fetch wrote an order');
    }

    /** The screen itself says so too, rather than offering a button that always refuses. */
    public function test_the_screen_offers_no_fetch_button_for_a_channel_it_cannot_read(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $channel = $this->channelWithNoInboundClient($store->id);

        $body = $this->body($this->actingAs($merchant)->get(route('merchant.channels.imports', $channel)));

        $this->assertStringNotContainsString(
            route('merchant.channels.imports.fetch', $channel),
            $body,
            'a button that can only ever refuse teaches a merchant to press it and be told no'
        );
        $this->assertStringContainsString(
            'This platform cannot yet read orders from this kind of channel. You can still see anything it has already sent, below.',
            $body
        );
    }

    // ---- THE RESOLVE DOOR ------------------------------------------------------------------ //

    public function test_a_merchant_answers_a_held_line_and_it_leaves_the_waiting_list(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $channel = $this->channelWithNoInboundClient($store->id);
        $product = $this->makeProduct($store->id, 'What it really was');
        $this->holdAnOrder($store->id, $channel);

        $waiting = $this->exceptions()->unresolvedFor($store->id, $this->codeOf($store->id, $channel));
        $this->assertCount(1, $waiting);

        $response = $this->actingAs($merchant)->post(route('merchant.channels.imports.resolve', $channel), [
            'exception_id' => $waiting[0]['id'],
            'product_id' => $product,
        ]);

        $response->assertRedirect(route('merchant.channels.imports', $channel));
        $response->assertSessionHas(
            'success',
            'Saved. Bring in new orders to finish any order that was waiting on that line.'
        );

        $this->assertSame([], $this->exceptions()->unresolvedFor($store->id, $this->codeOf($store->id, $channel)));

        /*
         * AND THE ORDER IS NOT WRITTEN BY THE RESOLUTION, which is a deliberate choice recorded on
         * the handler: a resolution says what a LINE means, not that the merchant has finished with
         * the order, and an order with three held lines would otherwise be re-attempted twice for
         * nothing. The flash says what to press next.
         */
        $this->assertSame(0, Order::withoutGlobalScopes()->count());
    }

    public function test_a_merchant_cannot_answer_a_line_with_another_stores_product(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        [$otherMerchant, $otherStore] = $this->merchantWithStore();

        $channel = $this->channelWithNoInboundClient($store->id);
        $theirs = $this->makeProduct($otherStore->id, 'Theirs');
        $this->holdAnOrder($store->id, $channel);

        $waiting = $this->exceptions()->unresolvedFor($store->id, $this->codeOf($store->id, $channel));

        $response = $this->actingAs($merchant)->post(route('merchant.channels.imports.resolve', $channel), [
            'exception_id' => $waiting[0]['id'],
            'product_id' => $theirs,
        ]);

        /*
         * THE SAME SENTENCE A MISSING PRODUCT GETS. The engine keeps `refused_foreign_product` and
         * `refused_unknown_product` apart so a test can tell them apart; the merchant is told one
         * thing, because telling them apart would make this form an existence oracle over every
         * store's catalogue.
         */
        $response->assertSessionHas('error', 'That product was not found in this store.');

        $this->assertCount(1, $this->exceptions()->unresolvedFor($store->id, $this->codeOf($store->id, $channel)),
            "a merchant mapped their channel line onto another store's product");
    }

    public function test_a_merchant_cannot_answer_another_stores_held_line(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        [$otherMerchant, $otherStore] = $this->merchantWithStore();

        $theirChannel = $this->channelWithNoInboundClient($otherStore->id);
        $this->holdAnOrder($otherStore->id, $theirChannel);

        $myChannel = $this->channelWithNoInboundClient($store->id);
        $myProduct = $this->makeProduct($store->id);

        $waiting = $this->exceptions()->unresolvedFor($otherStore->id, $this->codeOf($otherStore->id, $theirChannel));
        $this->assertCount(1, $waiting);

        $response = $this->actingAs($merchant)->post(route('merchant.channels.imports.resolve', $myChannel), [
            'exception_id' => $waiting[0]['id'],
            'product_id' => $myProduct,
        ]);

        $response->assertSessionHas(
            'error',
            "That line is not one of this store's unmatched channel lines."
        );

        $this->assertCount(
            1,
            $this->exceptions()->unresolvedFor($otherStore->id, $this->codeOf($otherStore->id, $theirChannel)),
            "one merchant answered another merchant's held import line"
        );
    }

    public function test_a_resolution_with_no_product_chosen_says_so(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $channel = $this->channelWithNoInboundClient($store->id);
        $this->holdAnOrder($store->id, $channel);

        $waiting = $this->exceptions()->unresolvedFor($store->id, $this->codeOf($store->id, $channel));

        $response = $this->actingAs($merchant)->post(route('merchant.channels.imports.resolve', $channel), [
            'exception_id' => $waiting[0]['id'],
        ]);

        $response->assertSessionHas('error', 'Choose which of your products that line is.');
        $this->assertCount(1, $this->exceptions()->unresolvedFor($store->id, $this->codeOf($store->id, $channel)));
    }

    // ---- WHO MAY BE HERE AT ALL ------------------------------------------------------------ //

    /**
     * THE HANDLERS THEMSELVES REFUSE A SHOPPER, AND THE CASE CALLS THEM DIRECTLY.
     *
     * CLAUDE.md: a handler-level check behind an `abort()`ing middleware is invisible to an HTTP
     * test — the route answers 403 whether or not the handler checks anything. And the refusal is
     * keyed on this feature's own flash sentence rather than on a status, because
     * `refuseUnknownChannel()`'s 302 and the platform guard's 302 are the same bytes.
     */
    public function test_each_import_handler_itself_refuses_a_shopper(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $channel = $this->channelWithNoInboundClient($store->id);
        $this->holdAnOrder($store->id, $channel);

        $shopper = Customer::create([
            'name' => 'Not a merchant', 'email' => 'shopper-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('x'), 'type' => 'customer', 'store_id' => $store->id, 'created_by' => 1,
        ]);

        $this->actingAs($shopper, 'customers');

        $expected = "You do not have permission to manage this store's sales channels.";

        foreach (['imports', 'fetchOrders', 'resolveImportLine'] as $method) {
            $response = $this->controller()->{$method}(Request::create('/', 'POST'), $channel);

            $this->assertSame(route('dashboard'), $response->getTargetUrl(), $method);
            $this->assertSame($expected, $response->getSession()->get('error'), $method);
        }

        $this->assertSame(0, Order::withoutGlobalScopes()->count());
        $this->assertCount(1, $this->exceptions()->unresolvedFor($store->id, $this->codeOf($store->id, $channel)));
    }

    /** A merchant cannot read, fetch through, or answer a line on another store's channel. */
    public function test_a_merchant_cannot_reach_another_stores_channel_through_any_of_the_three_doors(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        [$otherMerchant, $otherStore] = $this->merchantWithStore();

        $theirChannel = $this->channelWithNoInboundClient($otherStore->id);
        $this->holdAnOrder($otherStore->id, $theirChannel);

        $expected = 'That sales channel was not found in this store.';

        foreach (['merchant.channels.imports.fetch', 'merchant.channels.imports.resolve'] as $name) {
            $response = $this->actingAs($merchant)->post(route($name, $theirChannel), [
                'exception_id' => 1, 'product_id' => $this->makeProduct($store->id),
            ]);

            $response->assertRedirect(route('merchant.channels'));
            $response->assertSessionHas('error', $expected);
        }

        $read = $this->actingAs($merchant)->get(route('merchant.channels.imports', $theirChannel));
        $read->assertRedirect(route('merchant.channels'));
        $read->assertSessionHas('error', $expected);

        $this->assertCount(
            1,
            $this->exceptions()->unresolvedFor($otherStore->id, $this->codeOf($otherStore->id, $theirChannel))
        );
    }

    /**
     * OWNER DECISION F206 — THE OPERATOR MAY READ THE IMPORT SCREEN AND MAY NOT WRITE.
     *
     * *"The platform operator can read merchant catalogues and diagnose their problems, but cannot
     * edit merchants' products, their prices, their stock or their variants."* An import is further
     * from "read and diagnose" than the outbound push was, not closer: it CREATES ORDERS and
     * DECREMENTS STOCK. The read is what F206 preserves in the same sentence, so both limbs are in
     * one case — a test that only drove the refusal could be satisfied by an operator lockout.
     */
    public function test_the_operator_may_read_the_import_screen_and_may_not_import_or_resolve(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $channel = $this->channelWithNoInboundClient($store->id);
        $product = $this->makeProduct($store->id);
        $this->holdAnOrder($store->id, $channel);

        $operator = $this->makePlatformAdmin();
        $operator->current_store = $store->id;
        $operator->save();

        $this->assertSame('super admin', strtolower(trim((string) $operator->type)),
            'premise: the principal really is the platform operator, since operator status in this '
            . 'codebase is a STRING COMPARISON on users.type and nothing else');

        $read = $this->actingAs(User::find($operator->id))->get(route('merchant.channels.imports', $channel));
        $read->assertOk();
        $this->assertStringContainsString('NOT-MINE-7', $this->body($read));

        $waiting = $this->exceptions()->unresolvedFor($store->id, $this->codeOf($store->id, $channel));

        foreach ([
            'merchant.channels.imports.fetch' => [],
            'merchant.channels.imports.resolve' => ['exception_id' => $waiting[0]['id'], 'product_id' => $product],
        ] as $name => $payload) {
            $response = $this->actingAs(User::find($operator->id))->post(route($name, $channel), $payload);

            $response->assertRedirect(route('merchant.channels'));
            $response->assertSessionHas('error', \App\Services\OperatorCatalogueWrite::message());
        }

        $this->assertSame(0, Order::withoutGlobalScopes()->count(),
            "the operator created an order in a merchant's store, which F206 forbids");
        $this->assertCount(1, $this->exceptions()->unresolvedFor($store->id, $this->codeOf($store->id, $channel)),
            "the operator answered a merchant's import line, which F206 forbids");
    }

    /**
     * NEITHER WRITING DOOR ANSWERS A `GET`.
     *
     * An import creates orders and moves stock, so a state-changing GET would be reachable by a
     * prefetch, a crawler and an `<img src>`. `StateChangingGetInventoryTest` exists for this class.
     */
    public function test_neither_writing_import_door_answers_a_get(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $channel = $this->channelWithNoInboundClient($store->id);

        foreach (['merchant.channels.imports.fetch', 'merchant.channels.imports.resolve'] as $name) {
            /*
             * `imports.fetch` SHARES ITS URI WITH THE READ-ONLY `imports` GET, so a GET there is
             * answered by that handler (200) rather than by a 405 -- which is the honest outcome and
             * not a gap: the GET reaches the READER, and the writer is unreachable by GET. The
             * resolve door has its own URI and answers 405.
             */
            $expected = $name === 'merchant.channels.imports.fetch' ? 200 : 405;

            $this->actingAs($merchant)->get(route($name, $channel))->assertStatus($expected);
        }

        $this->assertSame(0, Order::withoutGlobalScopes()->count());
    }

    // ---- THE FILE'S OWN PREMISE: NOTHING HERE REACHES THE INTERNET ------------------------- //

    /**
     * EVERY CHANNEL THIS FILE BUILDS IS ONE `fetch()` REFUSES BEFORE A TRANSPORT IS CHOSEN.
     *
     * Rather than promise it in prose, this reads the fixture's own channel code back out of the
     * database and asks `ChannelOrderFetcher::INBOUND_CAPABILITY` about it. A code with an entry
     * there would reach the credential read and, with a credential, the real client — and this
     * container has egress.
     *
     * It is a premise case and claims nothing about coverage: what it establishes is that the one
     * channel shape this file builds cannot send.
     */
    /**
     * THE "FIRST CLAIMED" COLUMN PRINTS A DATE — AND IT PRINTED NOTHING, IN BOTH TABLES.
     *
     * Both the import screen and the channel list read `$import['claimed_at']`. The table's column
     * is `first_seen_at`; there is no `claimed_at` anywhere in `channel_order_imports`, and the
     * `?? ''` swallowed the miss, so the cell was empty for every row on every run. The existing
     * screen cases assert the table RENDERS and passed with it blank, which is why nothing failed —
     * so this asserts the VALUE, not the markup.
     *
     * The review named one of the two views. Both were wrong and both are fixed.
     */
    public function test_the_import_tables_print_the_date_the_order_was_first_claimed(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $channel = $this->channelWithNoInboundClient($store->id);
        $this->holdAnOrder($store->id, $channel, 'EXT-DATED');

        /*
         * A DATE NO CLOCK IN THIS TEST COULD PRODUCE BY ACCIDENT. Asserting "today" would pass
         * against a cell printing `now()` from somewhere else entirely, and against a column this
         * screen does not read.
         */
        DB::table('channel_order_imports')
            ->where('external_order_id', 'EXT-DATED')
            ->update(['first_seen_at' => '2019-03-04 05:06:07']);

        $imports = $this->body($this->actingAs($merchant)->get(route('merchant.channels.imports', $channel)));
        $this->assertStringContainsString('2019-03-04', $imports,
            'the import screen\'s "first claimed" cell is blank: it reads a column that does not exist');

        $list = $this->body($this->actingAs($merchant)->get(route('merchant.channels')));
        $this->assertStringContainsString('2019-03-04', $list,
            'the channel list\'s "first claimed" cell is blank for the same reason');

        /*
         * AND THE CONTROL: the column name that was being read is really absent, so this case is
         * not passing because both names happen to work.
         */
        $this->assertFalse(Schema::hasColumn('channel_order_imports', 'claimed_at'),
            'if claimed_at ever becomes a column, this case stops proving which one the views read');
    }

    public function test_premise_no_fetch_this_file_drives_can_reach_a_transport(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $channel = $this->channelWithNoInboundClient($store->id);

        $code = $this->codeOf($store->id, $channel);

        $this->assertArrayNotHasKey($code, ChannelOrderFetcher::INBOUND_CAPABILITY,
            'the fixture channel code now has an inbound capability, so a fetch in this file would '
            . 'dial a provider from a container that has outbound egress');

        $this->assertSame(
            ChannelOrderFetcher::REFUSED_NO_INBOUND_CAPABILITY,
            (new ChannelOrderFetcher(DB::connection(), $this->catalogue(), $this->importer()))
                ->fetch($store->id, $channel, static function (): string {
                    throw new \RuntimeException('a transport was reached, which this premise forbids');
                })['outcome']
        );
    }

    /** The channel code as the row holds it, read with this store's predicate. */
    private function codeOf(int $storeId, int $channelId): string
    {
        $row = $this->catalogue()->channelForStore($storeId, $channelId);

        $this->assertNotNull($row, 'premise: the fixture channel is not this store\'s');

        return (string) $row['code'];
    }
}
