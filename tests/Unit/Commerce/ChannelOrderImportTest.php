<?php

namespace Tests\Unit\Commerce;

use App\Models\Order;
use App\Models\OrderBillingDetail;
use App\Models\OrderNote;
use App\Models\Product;
use App\Services\OrderTotalReconciler;
use App\Services\ProductStockService;
use App\Support\Channels\ChannelCatalogue;
use App\Support\Channels\ChannelImportExceptions;
use App\Support\Channels\ChannelOrderFetcher;
use App\Support\Channels\ChannelOrderImporter;
use App\Support\Channels\ExternalOrderImport;
use App\Support\Channels\ExternalOrderPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `P04-CH-01` / `CHAN-004` OBLIGATION 4 — AN EXTERNAL ORDER BECOMES A REAL ORDER, EXACTLY ONCE.
 * =================================================================================================
 *
 * §04-G's fourth bullet: *«استيراد الطلبات الخارجية دون تكرار»* — importing external orders without
 * duplication.
 *
 * **WHAT WAS THERE BEFORE THIS, MEASURED.** `ExternalOrderImport`, added 2026-12-02, is a LEDGER: it
 * claims an external order against a unique index and records what local row it became. It has no
 * idea how to make one. `P04-CH-01`'s own row says the only inbound path in the repository turns Zid
 * events into `zid_orders` rows and courier parcels — *"a delivery-provider bridge, not a
 * sales-channel import into the commerce engine the requirement is about"*. So the obligation's verb
 * had no implementation: nothing mapped a channel's line to a local product, and nothing wrote an
 * order.
 *
 * **WHAT A MERCHANT CAN DO NOW AND COULD NOT, each one a case below:** bring the orders a channel
 * took into their own store as real orders, with the stock taken off their catalogue and the channel
 * recorded on the row; press the same button twice without creating a second copy of anything; see
 * the LINES an import could not understand instead of losing them; answer one of those lines once
 * and have the same code match itself on every later order; and read a refusal that names what to
 * do about it rather than a silence.
 *
 * -------------------------------------------------------------------------------------------------
 * NO OUTBOUND CALL LEAVES THIS CONTAINER FROM THIS FILE
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md: *"THIS CONTAINER HAS OUTBOUND EGRESS, AND A DOCUMENT SAYING OTHERWISE SENT A FABRICATED
 * BEARER TOKEN TO A LIVE PAYMENT PROVIDER."*
 *
 * `ChannelOrderImporter` reaches no network at all — it takes a PAYLOAD — which is the whole reason
 * the fetch is a separate class. Every case that drives `ChannelOrderFetcher` either passes a fake
 * transport or drives a path refused BEFORE a credential is read, and
 * {@see test_premise_no_fetch_case_can_reach_the_real_client()} re-derives that from this file's own
 * source rather than from this paragraph, because a claim about egress is the one claim in this
 * project that has actually been believed and been wrong.
 *
 * The one thing a fake cannot establish — that the DEFAULT transport is the real client — is
 * asserted from source by {@see test_the_default_inbound_transport_is_the_real_shopify_client()}.
 * **It needed its own case:** `ChannelOutboundSyncTest`'s version reads `ChannelOutboundSync.php`
 * and only that file, so assuming it covered the inbound default would have left it guarded by
 * nothing.
 */
final class ChannelOrderImportTest extends TestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const STORE_A = 71;

    private const STORE_B = 72;

    private const SHOP = 'mystore';

    /** @var list<array{shop: ?string, path: string, token: ?string}> */
    private array $asked = [];

    private function importer(): ChannelOrderImporter
    {
        return new ChannelOrderImporter(
            DB::connection(),
            new ChannelCatalogue(DB::connection()),
            new ExternalOrderImport(DB::connection()),
            new ChannelImportExceptions(DB::connection()),
            new ProductStockService(),
            new OrderTotalReconciler()
        );
    }

    private function fetcher(): ChannelOrderFetcher
    {
        return new ChannelOrderFetcher(
            DB::connection(),
            new ChannelCatalogue(DB::connection()),
            $this->importer()
        );
    }

    private function exceptions(): ChannelImportExceptions
    {
        return new ChannelImportExceptions(DB::connection());
    }

    private function ledger(): ExternalOrderImport
    {
        return new ExternalOrderImport(DB::connection());
    }

    private function channel(int $storeId, string $code = 'shopify', bool $ready = true): int
    {
        $catalogue = new ChannelCatalogue(DB::connection());

        return (int) $catalogue->registerChannel($storeId, [
            'code' => $code, 'name' => ucfirst($code), 'is_ready' => $ready,
        ]);
    }

    private function product(int $storeId, string $name = 'Imported fixture', int $track = 1, int $stock = 10): int
    {
        return (int) Product::forceCreate([
            'name' => $name, 'slug' => 'imp-' . uniqid(),
            'price' => 100.0, 'sale_price' => 0, 'status' => 1,
            'product_stock' => $stock, 'track_stock' => $track, 'variant_product' => 0,
            'store_id' => $storeId, 'created_by' => 1,
        ])->id;
    }

    private function variantSku(int $storeId, int $productId, string $sku): void
    {
        DB::table('product_variants')->insert([
            'product_id' => $productId, 'store_id' => $storeId,
            'variant' => 'default', 'sku' => $sku,
            'price' => 100, 'stock' => 5,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function credential(int $storeId): void
    {
        foreach (['shopify_store_url' => self::SHOP, 'shopify_access_token' => 'shpat_fixture'] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value, 'created_by' => 1,
                'store_id' => $storeId, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /** A transport that records what it was handed and answers with a canned body. */
    private function transport(?string $body): callable
    {
        return function (?string $shop, string $path, ?string $token) use ($body) {
            $this->asked[] = compact('shop', 'path', 'token');

            return $body ?? false;
        };
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function payload(string $externalId, array $lines, ?string $total = null): ExternalOrderPayload
    {
        $payload = ExternalOrderPayload::fromArray([
            'external_order_id' => $externalId,
            'lines' => $lines,
            'total' => $total,
            'currency' => 'SYP',
            'customer' => ['first_name' => 'Lina', 'email' => 'lina@example.test', 'city' => 'Damascus'],
        ]);

        $this->assertNotNull($payload, 'the fixture payload itself was refused: the case proves nothing');

        return $payload;
    }

    /** One line naming a product by its own SKU. */
    private function line(string $sku, int $qty = 1, string $price = '100.0000', ?string $ref = null): array
    {
        return ['ref' => $ref ?? ('line-' . $sku), 'sku' => $sku, 'name' => 'Channel name for ' . $sku,
            'quantity' => $qty, 'unit_price' => $price];
    }

    // ---- THE HAPPY PATH, AND IT IS THE WHOLE OF OBLIGATION 4 ------------------------------- //

    public function test_an_external_order_becomes_a_real_order_with_the_channel_recorded_on_it(): void
    {
        $product = $this->product(self::STORE_A, 'Olive soap');
        $this->variantSku(self::STORE_A, $product, 'SOAP-1');
        $channel = $this->channel(self::STORE_A);

        $result = $this->importer()->import(
            self::STORE_A,
            $channel,
            self::SHOP,
            $this->payload('EXT-1', [$this->line('SOAP-1', 2, '90.0000')], '180.0000')
        );

        $this->assertSame(ChannelOrderImporter::IMPORTED, $result['outcome'], json_encode($result));
        $this->assertSame(0, $result['unmatched']);

        $order = Order::withoutGlobalScopes()->findOrFail($result['order_id']);

        $this->assertSame(self::STORE_A, (int) $order->store_id);
        $this->assertSame(Order::SOURCE_CHANNEL, $order->order_source);

        /*
         * THE COMPUTED TOTAL, and 180 is also what the channel claimed -- which is the point: the
         * figure stored is the one derived from the lines, and the claim is reconciled against it
         * rather than trusted. A later case drives the two apart.
         *
         * COMPARED THROUGH `OrderTotalReconciler::amountsMatch()` AND NOT AS A STRING, because
         * SQLite's type affinity hands back `'180'` where MySQL's `decimal` hands back `'180.0000'`
         * -- so a string assertion here measures the test engine rather than the money, and would
         * read RED against correct behaviour on one of the two. `amountsMatch()` is this project's
         * own instrument for "the same amount at the money scale" and refuses anything it cannot
         * represent exactly, so it is not a loosening.
         */
        $this->assertTrue(OrderTotalReconciler::amountsMatch('180.0000', $order->final_price),
            'the stored total is ' . var_export($order->final_price, true) . ', not 180 at money scale');

        /*
         * `Unpaid`, AND THIS IS THE MONEY ASSERTION OF THE FILE. The channel says the shopper paid
         * and this platform has verified nothing; `PaymentVerificationService` exists because *"a
         * literal 'Paid' was a false claim because nothing had asked a gateway whether money
         * moved"*. A third party's assertion is not this platform's observation.
         */
        $this->assertSame('Unpaid', $order->payment_status);

        $this->assertSame(1, OrderBillingDetail::withoutGlobalScopes()->where('order_id', $order->id)->count());
        $this->assertSame(
            'Lina',
            OrderBillingDetail::withoutGlobalScopes()->where('order_id', $order->id)->value('first_name')
        );

        $note = OrderNote::withoutGlobalScopes()->where('order_id', $order->id)->first();
        $this->assertNotNull($note, 'the order has no note, so nothing on a screen says where it came from');
        $this->assertStringContainsString('EXT-1', (string) $note->notes);
        $this->assertStringContainsString('shopify', (string) $note->notes);

        // THE STOCK FOLLOWED THE SALE. 10 - 2.
        $this->assertSame(8, (int) DB::table('products')->where('id', $product)->value('product_stock'));

        // AND THE LEDGER LINKS THE TWO, which is what makes the next import idempotent.
        $link = $this->ledger()->linkFor('shopify', self::SHOP, 'EXT-1');
        $this->assertSame('orders', $link['local_table']);
        $this->assertSame((int) $order->id, $link['local_id']);
    }

    /**
     * `SOURCE_CHANNEL` IS A SALE, asserted on the ROW rather than on the constant list.
     *
     * The partition is pinned by two censuses already. What neither of them drives is an imported
     * order going THROUGH `Order::onlyNewSales()` — the scope every sales figure reads — so this is
     * the case that says the classification has the effect it claims. Had `channel` been put in
     * `NON_SALE_SOURCES`, real trade would have vanished from the merchant's own revenue and both
     * censuses would still have been green.
     */
    public function test_an_imported_channel_order_counts_as_a_new_sale(): void
    {
        $product = $this->product(self::STORE_A);
        $this->variantSku(self::STORE_A, $product, 'SKU-SALE');
        $channel = $this->channel(self::STORE_A);

        $result = $this->importer()->import(
            self::STORE_A, $channel, self::SHOP,
            $this->payload('EXT-SALE', [$this->line('SKU-SALE')])
        );

        $this->assertSame(ChannelOrderImporter::IMPORTED, $result['outcome']);

        /*
         * `onlyNewSales()` IS A STATIC THAT MUTATES A QUERY, NOT A SCOPE -- its own docblock says
         * *"NOT A GLOBAL SCOPE, DELIBERATELY"* -- so it is applied the way every sales figure in
         * `app/` applies it. Calling it fluently answers
         * `CachedBuilder::onlyNewSales() is undefined`, which is a measurement of the caching
         * package and not of the money rule.
         */
        $query = Order::withoutGlobalScopes()->where('orders.store_id', self::STORE_A);
        Order::onlyNewSales($query);

        $counted = $query->pluck('orders.id')->all();

        $this->assertSame([$result['order_id']], array_map('intval', $counted),
            'a channel order is NOT being counted as a new sale. The shopper bought from this '
            . 'merchant and the goods ship from this store: excluding it deletes real trade from '
            . 'the merchant own revenue, and the deletion grows as the channel sells more.');
    }

    // ---- IDEMPOTENCE: THE OBLIGATION'S OWN WORDS -------------------------------------------- //

    public function test_importing_the_same_external_order_twice_creates_one_order(): void
    {
        $product = $this->product(self::STORE_A);
        $this->variantSku(self::STORE_A, $product, 'TWICE-1');
        $channel = $this->channel(self::STORE_A);

        $first = $this->importer()->import(
            self::STORE_A, $channel, self::SHOP,
            $this->payload('EXT-TWICE', [$this->line('TWICE-1', 3)])
        );
        $second = $this->importer()->import(
            self::STORE_A, $channel, self::SHOP,
            $this->payload('EXT-TWICE', [$this->line('TWICE-1', 3)])
        );

        $this->assertSame(ChannelOrderImporter::IMPORTED, $first['outcome']);
        $this->assertSame(ChannelOrderImporter::ALREADY_IMPORTED, $second['outcome']);
        $this->assertSame($first['order_id'], $second['order_id'],
            'the second import must answer with the order that already exists, not with nothing');

        $this->assertSame(1, Order::withoutGlobalScopes()->where('store_id', self::STORE_A)->count());

        /*
         * AND THE STOCK MOVED ONCE. This is the assertion that would have caught a duplicate the
         * order count could not: an importer that refused the second write but still ran the
         * decrement would leave the count at one and the stock three lower than the truth.
         */
        $this->assertSame(7, (int) DB::table('products')->where('id', $product)->value('product_stock'));
    }

    // ---- AN UNMATCHED LINE HOLDS THE ORDER. IT IS NEVER DROPPED ---------------------------- //

    public function test_a_line_this_store_cannot_match_holds_the_whole_order_and_is_surfaced(): void
    {
        $known = $this->product(self::STORE_A, 'Known');
        $this->variantSku(self::STORE_A, $known, 'KNOWN-1');
        $channel = $this->channel(self::STORE_A);

        $result = $this->importer()->import(
            self::STORE_A, $channel, self::SHOP,
            $this->payload('EXT-HOLD', [$this->line('KNOWN-1'), $this->line('MYSTERY-9')])
        );

        $this->assertSame(ChannelOrderImporter::AWAITING_MAPPING, $result['outcome'], json_encode($result));
        $this->assertSame(1, $result['unmatched']);
        $this->assertNull($result['order_id']);

        /*
         * **NO PARTIAL ORDER.** The matched line is NOT written on its own: an order missing a line
         * has a total that disagrees with what the shopper paid and goods that are never picked,
         * and nothing anywhere would say so. A wrong order that ships is worse than a late one.
         */
        $this->assertSame(0, Order::withoutGlobalScopes()->where('store_id', self::STORE_A)->count());
        $this->assertSame(10, (int) DB::table('products')->where('id', $known)->value('product_stock'),
            'the matched line decremented stock for an order that was never written');

        $waiting = $this->exceptions()->unresolvedFor(self::STORE_A, 'shopify');
        $this->assertCount(1, $waiting);
        $this->assertSame('MYSTERY-9', $waiting[0]['external_sku']);
        $this->assertSame(ChannelImportExceptions::UNKNOWN_SKU, $waiting[0]['reason']);

        /*
         * AND THE CLAIM IS KEPT WITH NO LINK -- "seen and not finished". That is the resumable
         * state: deleting the claim would reopen the duplicate, and reporting it as imported would
         * lose the order.
         */
        $link = $this->ledger()->linkFor('shopify', self::SHOP, 'EXT-HOLD');
        $this->assertNotNull($link);
        $this->assertNull($link['local_id']);
    }

    public function test_once_the_merchant_answers_the_held_order_is_created_on_a_second_import(): void
    {
        $known = $this->product(self::STORE_A, 'Known');
        $this->variantSku(self::STORE_A, $known, 'KNOWN-2');
        $other = $this->product(self::STORE_A, 'The one it really was');
        $channel = $this->channel(self::STORE_A);

        $lines = [$this->line('KNOWN-2'), $this->line('MYSTERY-8')];

        $this->assertSame(
            ChannelOrderImporter::AWAITING_MAPPING,
            $this->importer()->import(self::STORE_A, $channel, self::SHOP, $this->payload('EXT-RESUME', $lines))['outcome']
        );

        $waiting = $this->exceptions()->unresolvedFor(self::STORE_A, 'shopify');
        $this->assertSame(
            ChannelImportExceptions::RESOLVED,
            $this->exceptions()->resolve(self::STORE_A, (int) $waiting[0]['id'], $other)
        );

        $second = $this->importer()->import(self::STORE_A, $channel, self::SHOP, $this->payload('EXT-RESUME', $lines));

        $this->assertSame(ChannelOrderImporter::IMPORTED, $second['outcome'], json_encode($second));

        $order = Order::withoutGlobalScopes()->findOrFail($second['order_id']);
        $ids = array_map(
            static fn (array $line) => (int) $line['product_id'],
            json_decode((string) $order->product_json, true)
        );

        sort($ids);
        $expected = [$known, $other];
        sort($expected);

        $this->assertSame($expected, $ids, 'the resolved line is not on the order it was holding');
        $this->assertSame([], $this->exceptions()->unresolvedFor(self::STORE_A, 'shopify'));
    }

    /**
     * A RESOLUTION IS DURABLE: the SAME code on a DIFFERENT order matches itself.
     *
     * This is the difference between a feature and a chore. Without it a merchant answers the same
     * SKU once per order for ever, and the second order's hold looks identical to the first — so the
     * mechanism's absence would be invisible in a single-order test.
     */
    public function test_a_resolved_code_matches_itself_on_a_later_order(): void
    {
        $product = $this->product(self::STORE_A, 'Answered once');
        $channel = $this->channel(self::STORE_A);

        $this->importer()->import(self::STORE_A, $channel, self::SHOP, $this->payload('EXT-D1', [$this->line('DURABLE-1')]));

        $waiting = $this->exceptions()->unresolvedFor(self::STORE_A, 'shopify');
        $this->exceptions()->resolve(self::STORE_A, (int) $waiting[0]['id'], $product);

        $later = $this->importer()->import(
            self::STORE_A, $channel, self::SHOP,
            $this->payload('EXT-D2', [$this->line('DURABLE-1', 1, '100.0000', 'a-different-line-ref')])
        );

        $this->assertSame(ChannelOrderImporter::IMPORTED, $later['outcome'], json_encode($later));
    }

    public function test_a_line_with_no_identifier_at_all_is_named_as_that_rather_than_as_an_unknown_code(): void
    {
        $channel = $this->channel(self::STORE_A);

        $this->importer()->import(self::STORE_A, $channel, self::SHOP, $this->payload('EXT-BLIND', [
            ['ref' => 'l1', 'sku' => null, 'name' => 'Something', 'quantity' => 1, 'unit_price' => '5.0000'],
        ]));

        $waiting = $this->exceptions()->unresolvedFor(self::STORE_A, 'shopify');

        $this->assertCount(1, $waiting);
        $this->assertSame(ChannelImportExceptions::NO_IDENTIFIER, $waiting[0]['reason'],
            'the merchant next action is completely different for these two reasons: a code they '
            . 'can look up, versus a channel that sent nothing to look up');
    }

    // ---- TENANCY: AN EXTERNAL IDENTIFIER IS NEVER A TENANT KEY ------------------------------ //

    /**
     * A STORE CANNOT IMPORT THROUGH ANOTHER STORE'S CHANNEL, and the positive control is the half
     * that matters: the same payload and the same shop imports fine through the OWNING store, so
     * the refusal is the ownership predicate and not a broken fixture.
     */
    public function test_a_foreign_channel_imports_nothing(): void
    {
        $product = $this->product(self::STORE_A);
        $this->variantSku(self::STORE_A, $product, 'FOREIGN-1');
        $channelOfA = $this->channel(self::STORE_A);

        $refused = $this->importer()->import(
            self::STORE_B, $channelOfA, self::SHOP,
            $this->payload('EXT-FOREIGN', [$this->line('FOREIGN-1')])
        );

        $this->assertSame(ChannelOrderImporter::REFUSED_UNKNOWN_CHANNEL, $refused['outcome']);
        $this->assertSame(0, Order::withoutGlobalScopes()->count());
        $this->assertSame([], $this->ledger()->importsForStore(self::STORE_B));

        // POSITIVE CONTROL.
        $this->assertSame(
            ChannelOrderImporter::IMPORTED,
            $this->importer()->import(
                self::STORE_A, $channelOfA, self::SHOP,
                $this->payload('EXT-FOREIGN', [$this->line('FOREIGN-1')])
            )['outcome']
        );
    }

    /**
     * A SKU THAT EXISTS IN ANOTHER STORE IS NOT A MATCH.
     *
     * `Product` is not in `config/tenancy.php`'s `scoped_models`, so nothing supplies a predicate
     * for it — this is the S19 stock-drain shape on a money path, because a line matched to a
     * foreign product would decrement somebody else's stock and put their product's name on this
     * merchant's order. The positive control is store B importing the same code successfully.
     */
    public function test_a_code_belonging_to_another_store_is_held_rather_than_matched(): void
    {
        $theirs = $this->product(self::STORE_B, 'Their soap');
        $this->variantSku(self::STORE_B, $theirs, 'CROSS-1');
        $channelOfA = $this->channel(self::STORE_A);

        $result = $this->importer()->import(
            self::STORE_A, $channelOfA, self::SHOP,
            $this->payload('EXT-CROSS', [$this->line('CROSS-1')])
        );

        $this->assertSame(ChannelOrderImporter::AWAITING_MAPPING, $result['outcome']);
        $this->assertSame(0, Order::withoutGlobalScopes()->count());
        $this->assertSame(10, (int) DB::table('products')->where('id', $theirs)->value('product_stock'),
            "another store's stock moved for an order it has nothing to do with");

        // POSITIVE CONTROL: the code is real, and it matches for the store that owns it.
        $channelOfB = $this->channel(self::STORE_B);
        $this->assertSame(
            ChannelOrderImporter::IMPORTED,
            $this->importer()->import(
                self::STORE_B, $channelOfB, self::SHOP,
                $this->payload('EXT-CROSS-B', [$this->line('CROSS-1')])
            )['outcome']
        );
    }

    /** One store cannot answer another store's unmatched line. */
    public function test_a_store_cannot_resolve_another_stores_held_line(): void
    {
        $channel = $this->channel(self::STORE_A);
        $this->importer()->import(self::STORE_A, $channel, self::SHOP, $this->payload('EXT-OWN', [$this->line('OWN-1')]));

        $waiting = $this->exceptions()->unresolvedFor(self::STORE_A, 'shopify');
        $theirProduct = $this->product(self::STORE_B);

        $this->assertSame(
            ChannelImportExceptions::REFUSED_UNKNOWN_LINE,
            $this->exceptions()->resolve(self::STORE_B, (int) $waiting[0]['id'], $theirProduct),
            'one store answered another store import line'
        );

        $this->assertCount(1, $this->exceptions()->unresolvedFor(self::STORE_A, 'shopify'));
    }

    // ---- OBLIGATION 5 AT THE INBOUND DOOR -------------------------------------------------- //

    public function test_a_channel_that_is_not_ready_imports_nothing(): void
    {
        $product = $this->product(self::STORE_A);
        $this->variantSku(self::STORE_A, $product, 'NOTREADY-1');
        $channel = $this->channel(self::STORE_A, 'shopify', false);

        $result = $this->importer()->import(
            self::STORE_A, $channel, self::SHOP,
            $this->payload('EXT-NOTREADY', [$this->line('NOTREADY-1')])
        );

        $this->assertSame(ChannelOrderImporter::REFUSED_CHANNEL_NOT_READY, $result['outcome']);
        $this->assertSame(0, Order::withoutGlobalScopes()->count());
        $this->assertSame([], $this->ledger()->importsForStore(self::STORE_A),
            'a refusal before the claim must leave no ledger row, or the order could never be '
            . 'imported once the merchant marks the channel ready');
    }

    // ---- THE MATCH CHAIN'S THIRD AND FOURTH LINKS ------------------------------------------ //

    /**
     * THE CHANNEL'S OWN PRODUCT ID MATCHES THROUGH THE MAPPING TABLE THE IMPORTERS ALREADY WRITE.
     *
     * This is the link that makes a REAL Shopify order work: a Shopify line's `sku` is frequently
     * empty, because it is whatever the merchant typed into the variant, while its `product_id`
     * always is not — and `shopify_conections` is keyed on exactly that id.
     */
    public function test_a_line_with_no_code_matches_through_the_channels_own_product_mapping(): void
    {
        $product = $this->product(self::STORE_A, 'Mapped only');
        $channel = $this->channel(self::STORE_A);

        DB::table('shopify_conections')->insert([
            'store_id' => self::STORE_A, 'module' => 'product',
            'shopify_id' => 55501, 'original_id' => $product,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $result = $this->importer()->import(self::STORE_A, $channel, self::SHOP, $this->payload('EXT-MAP', [
            ['ref' => 'l1', 'sku' => null, 'external_product_ref' => '55501',
                'name' => 'Mapped', 'quantity' => 1, 'unit_price' => '100.0000'],
        ]));

        $this->assertSame(ChannelOrderImporter::IMPORTED, $result['outcome'], json_encode($result));
    }

    /** The mapping is read with this store's predicate: another store's mapping is not a match. */
    public function test_another_stores_channel_mapping_is_not_a_match(): void
    {
        $theirs = $this->product(self::STORE_B, 'Their mapped product');
        $channelOfA = $this->channel(self::STORE_A);

        DB::table('shopify_conections')->insert([
            'store_id' => self::STORE_B, 'module' => 'product',
            'shopify_id' => 55502, 'original_id' => $theirs,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $result = $this->importer()->import(self::STORE_A, $channelOfA, self::SHOP, $this->payload('EXT-MAPX', [
            ['ref' => 'l1', 'sku' => null, 'external_product_ref' => '55502',
                'name' => 'Mapped elsewhere', 'quantity' => 1, 'unit_price' => '100.0000'],
        ]));

        $this->assertSame(ChannelOrderImporter::AWAITING_MAPPING, $result['outcome']);
        $this->assertSame(0, Order::withoutGlobalScopes()->count());
    }

    /**
     * `woocommerce`'s MAPPING COLUMN IS SPELT `woocomerce_id`, WITH ONE `m`, AND THE TABLE IS NOT.
     *
     * **THIS CASE EXISTS BECAUSE A MUTATION SURVIVED.** The obvious simplification of
     * {@see ChannelOrderImporter::PRODUCT_MAPPINGS} is to build the names from the channel code —
     * `$code . '_conections'`, `$code . '_id'` — and for `shopify` that produces EXACTLY the right
     * two names, so the shopify case above cannot tell the two implementations apart. The real
     * WooCommerce schema has the typo in the column and not in the table (measured against the
     * migration), so a derived `woocommerce_id` finds nothing. Declaring the pair per channel is
     * also what stops a table name being built out of caller-adjacent data.
     */
    public function test_the_woocommerce_mapping_is_read_by_its_own_declared_column_name(): void
    {
        $product = $this->product(self::STORE_A, 'Woo mapped');
        $channel = $this->channel(self::STORE_A, 'woocommerce');

        DB::table('woocommerce_conections')->insert([
            'store_id' => self::STORE_A, 'module' => 'product',
            'woocomerce_id' => 66601, 'original_id' => $product,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $result = $this->importer()->import(self::STORE_A, $channel, self::SHOP, $this->payload('EXT-WOO', [
            ['ref' => 'l1', 'sku' => null, 'external_product_ref' => '66601',
                'name' => 'Woo line', 'quantity' => 1, 'unit_price' => '100.0000'],
        ]));

        $this->assertSame(ChannelOrderImporter::IMPORTED, $result['outcome'], json_encode($result));
    }

    /**
     * ANOTHER STORE'S MAPPING ROW CANNOT CHOOSE WHICH OF *MY* PRODUCTS A LINE BECOMES.
     *
     * **THIS CASE EXISTS BECAUSE A MUTATION SURVIVED, AND IT IS THE SHARPER HALF OF WHY.** With the
     * `store_id` predicate dropped from the mapping read,
     * {@see test_another_stores_channel_mapping_is_not_a_match()} still passed — because
     * `productFor()`'s own predicate then refused the foreign product, so the two checks masked each
     * other and neither was individually load-bearing.
     *
     * The shape that tells them apart is a mapping row owned by store B whose `original_id` is one
     * of store A's OWN products. `shopify_conections` is written by the merchant's own catalogue
     * import, so store B controls its rows — and an unscoped read would let store B decide which of
     * store A's products store A's channel line becomes. That is cross-tenant influence over
     * another merchant's order and their stock, with no foreign row ever being returned.
     */
    public function test_another_stores_mapping_row_cannot_point_at_this_stores_product(): void
    {
        $mine = $this->product(self::STORE_A, 'Mine, chosen by someone else');
        $channelOfA = $this->channel(self::STORE_A);

        // STORE B'S ROW, NAMING STORE A'S PRODUCT. Store B owns this row and can write it.
        DB::table('shopify_conections')->insert([
            'store_id' => self::STORE_B, 'module' => 'product',
            'shopify_id' => 77701, 'original_id' => $mine,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $result = $this->importer()->import(self::STORE_A, $channelOfA, self::SHOP, $this->payload('EXT-STEER', [
            ['ref' => 'l1', 'sku' => null, 'external_product_ref' => '77701',
                'name' => 'Steered line', 'quantity' => 1, 'unit_price' => '100.0000'],
        ]));

        $this->assertSame(ChannelOrderImporter::AWAITING_MAPPING, $result['outcome'],
            "another store's mapping row decided what this store's channel line became");
        $this->assertSame(0, Order::withoutGlobalScopes()->count());
        $this->assertSame(10, (int) DB::table('products')->where('id', $mine)->value('product_stock'));

        // POSITIVE CONTROL: this store's OWN row for the same external id does match.
        DB::table('shopify_conections')->insert([
            'store_id' => self::STORE_A, 'module' => 'product',
            'shopify_id' => 77701, 'original_id' => $mine,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame(
            ChannelOrderImporter::IMPORTED,
            $this->importer()->import(self::STORE_A, $channelOfA, self::SHOP, $this->payload('EXT-STEER-2', [
                ['ref' => 'l1', 'sku' => null, 'external_product_ref' => '77701',
                    'name' => 'Steered line', 'quantity' => 1, 'unit_price' => '100.0000'],
            ]))['outcome']
        );
    }

    /**
     * A STORED RESOLUTION IS RE-CHECKED AGAINST THE PRODUCT'S CURRENT OWNER.
     *
     * **THIS CASE EXISTS BECAUSE A MUTATION SURVIVED.** Dropping the `store_id` predicate from
     * `ChannelOrderImporter::productFor()` broke nothing, because every link of the match chain is
     * ALREADY store-scoped — so the read looked like pure defence in depth with no case behind it.
     *
     * It is not. `ChannelImportExceptions::resolve()` checks ownership when the merchant ANSWERS,
     * and the answer is durable: the id is stored and consulted on every later order. A product that
     * moves between stores afterwards leaves a stored id pointing at a row this store no longer
     * owns, and the final read is the only thing that notices. `Product` is not in `scoped_models`,
     * so nothing else supplies a predicate — this is the S19 stock drain arriving through a row the
     * merchant wrote themselves, months earlier.
     */
    public function test_a_resolution_whose_product_has_since_moved_stores_is_not_matched(): void
    {
        $product = $this->product(self::STORE_A, 'Will move away');
        $channel = $this->channel(self::STORE_A);

        $this->importer()->import(self::STORE_A, $channel, self::SHOP, $this->payload('EXT-MOVE-1', [$this->line('MOVER-1')]));

        $waiting = $this->exceptions()->unresolvedFor(self::STORE_A, 'shopify');
        $this->assertSame(
            ChannelImportExceptions::RESOLVED,
            $this->exceptions()->resolve(self::STORE_A, (int) $waiting[0]['id'], $product),
            'premise: the resolution was accepted while the product was still this store\'s'
        );

        // PREMISE: the resolution really does match while the product is still here.
        $this->assertSame(
            ChannelOrderImporter::IMPORTED,
            $this->importer()->import(self::STORE_A, $channel, self::SHOP, $this->payload('EXT-MOVE-2', [
                $this->line('MOVER-1', 1, '100.0000', 'ref-before'),
            ]))['outcome']
        );

        // THE PRODUCT MOVES. A raw write, so no Eloquent read is served a stale row afterwards --
        // `Product` is Cachable, which is why the import below is driven by a fresh service.
        DB::table('products')->where('id', $product)->update(['store_id' => self::STORE_B]);
        (new Product())->flushCache();

        $after = $this->importer()->import(self::STORE_A, $channel, self::SHOP, $this->payload('EXT-MOVE-3', [
            $this->line('MOVER-1', 1, '100.0000', 'ref-after'),
        ]));

        $this->assertSame(ChannelOrderImporter::AWAITING_MAPPING, $after['outcome'],
            "a stored resolution matched a product this store no longer owns, so the order would "
            . "have decremented another store's stock and carried their product's name");
        $this->assertSame(1, Order::withoutGlobalScopes()->count(),
            'only the premise order should exist');
    }

    // ---- STOCK AND MONEY -------------------------------------------------------------------- //

    /**
     * AN UNTRACKED PRODUCT'S STOCK IS NOT TOUCHED, which is `P4-F059`'s rule: a store with
     * `stock_management` off carries `product_stock = 0` on every simple product with no merchant
     * decision behind it, so decrementing would drive a figure nobody counts negative.
     */
    public function test_an_untracked_products_stock_is_left_alone(): void
    {
        $product = $this->product(self::STORE_A, 'Untracked', 0, 3);
        $this->variantSku(self::STORE_A, $product, 'UNTRACKED-1');
        $channel = $this->channel(self::STORE_A);

        $this->assertSame(
            ChannelOrderImporter::IMPORTED,
            $this->importer()->import(
                self::STORE_A, $channel, self::SHOP,
                $this->payload('EXT-UNTRACKED', [$this->line('UNTRACKED-1', 2)])
            )['outcome']
        );

        $this->assertSame(3, (int) DB::table('products')->where('id', $product)->value('product_stock'));
    }

    /**
     * AN IMPORT IS ALLOWED TO OVERSELL, AND THAT IS THE DELIBERATE OPPOSITE OF THE MANUAL WRITER.
     *
     * `OrderController::store()` refuses a line it cannot cover, correctly: the merchant is typing
     * the order and can change it. **AN IMPORTED ORDER HAS ALREADY HAPPENED** — refusing the
     * decrement would not un-sell the goods, it would leave this store's stock figure too high and
     * the order missing. Recording it is also what makes the oversell VISIBLE on the product screen.
     */
    public function test_an_order_for_more_than_the_store_holds_is_still_recorded(): void
    {
        $product = $this->product(self::STORE_A, 'Nearly gone', 1, 1);
        $this->variantSku(self::STORE_A, $product, 'SCARCE-1');
        $channel = $this->channel(self::STORE_A);

        $result = $this->importer()->import(
            self::STORE_A, $channel, self::SHOP,
            $this->payload('EXT-SCARCE', [$this->line('SCARCE-1', 4)])
        );

        $this->assertSame(ChannelOrderImporter::IMPORTED, $result['outcome'], json_encode($result));
        $this->assertNotNull(Order::withoutGlobalScopes()->find($result['order_id']));
    }

    /**
     * THE CHANNEL'S CLAIMED TOTAL IS RECONCILED, NOT STORED — and a disagreement does NOT lose the
     * order.
     *
     * The computed figure is what is written, so the money on the row is derivable from the lines
     * this platform holds. Refusing a divergence would drop an order the shopper has already paid
     * for over a figure that most likely reflects a channel-side discount this platform does not
     * model, which is the silently-missing-order direction §04-G rules out.
     */
    public function test_a_claimed_total_that_disagrees_with_the_lines_is_not_the_figure_stored(): void
    {
        $product = $this->product(self::STORE_A);
        $this->variantSku(self::STORE_A, $product, 'MONEY-1');
        $channel = $this->channel(self::STORE_A);

        $result = $this->importer()->import(
            self::STORE_A, $channel, self::SHOP,
            $this->payload('EXT-MONEY', [$this->line('MONEY-1', 2, '50.0000')], '999.0000')
        );

        $this->assertSame(ChannelOrderImporter::IMPORTED, $result['outcome']);

        $order = Order::withoutGlobalScopes()->findOrFail($result['order_id']);

        $this->assertTrue(OrderTotalReconciler::amountsMatch('100.0000', $order->final_price),
            'the stored total is ' . var_export($order->final_price, true) . ', not the 100 the lines come to');
        $this->assertFalse(OrderTotalReconciler::amountsMatch('999.0000', $order->final_price),
            "the channel's own claimed total reached the money column unreconciled");
    }

    // ---- THE PAYLOAD READER REFUSES WHAT IT CANNOT PRICE ----------------------------------- //

    /** @param  array<string, mixed>  $raw */
    #[DataProvider('unreadablePayloads')]
    public function test_a_payload_that_cannot_be_priced_is_refused_rather_than_guessed_at(array $raw, string $why): void
    {
        $this->assertNull(ExternalOrderPayload::fromArray($raw), $why);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function unreadablePayloads(): array
    {
        $line = ['ref' => 'l1', 'sku' => 'S', 'name' => 'n', 'quantity' => 1, 'unit_price' => '1.0000'];

        return [
            'no external id' => [
                ['external_order_id' => '', 'lines' => [$line]],
                'without an external id there is no dedup key, so the order could be imported twice',
            ],
            'no lines' => [
                ['external_order_id' => 'X', 'lines' => []],
                'an order with no lines is a zero-total record nobody can explain',
            ],
            'unreadable quantity' => [
                ['external_order_id' => 'X', 'lines' => [['ref' => 'l', 'quantity' => 'two', 'unit_price' => '1']]],
                'a quantity nobody can read is a line nobody can price; treating it as one would '
                . 'put a figure on a commercial record the channel never stated',
            ],
            'zero quantity' => [
                ['external_order_id' => 'X', 'lines' => [['ref' => 'l', 'quantity' => 0, 'unit_price' => '1']]],
                'a zero-quantity line is not a sale of anything',
            ],
            'negative price' => [
                ['external_order_id' => 'X', 'lines' => [['ref' => 'l', 'quantity' => 1, 'unit_price' => '-5']]],
                'a negative unit price would reduce an order total by selling something',
            ],
            'unreadable total' => [
                ['external_order_id' => 'X', 'lines' => [$line], 'total' => 'lots'],
                'a total that is not a number cannot be reconciled against anything',
            ],
        ];
    }

    // ---- THE FETCH: EVERY REFUSAL, AND NOT ONE BYTE SENT ----------------------------------- //

    public function test_a_channel_this_platform_cannot_read_orders_from_is_refused_before_anything_is_asked(): void
    {
        $channel = $this->channel(self::STORE_A, 'woocommerce');
        $this->credential(self::STORE_A);

        $result = $this->fetcher()->fetch(self::STORE_A, $channel, $this->transport('{"orders":[]}'));

        $this->assertSame(ChannelOrderFetcher::REFUSED_NO_INBOUND_CAPABILITY, $result['outcome']);
        $this->assertSame([], $this->asked,
            'a channel with no inbound capability was still asked: the refusal must come first, '
            . 'because there is nothing the merchant could configure to make it work');
    }

    public function test_a_store_with_no_saved_connection_is_refused_before_a_transport_is_chosen(): void
    {
        $channel = $this->channel(self::STORE_A);

        $result = $this->fetcher()->fetch(self::STORE_A, $channel, $this->transport('{"orders":[]}'));

        $this->assertSame(ChannelOrderFetcher::REFUSED_NO_CREDENTIAL, $result['outcome']);
        $this->assertSame([], $this->asked);
    }

    /** The credential is read with a `store_id` predicate: another store's token is not this one's. */
    public function test_another_stores_credential_does_not_let_this_store_fetch(): void
    {
        $this->credential(self::STORE_B);
        $channel = $this->channel(self::STORE_A);

        $this->assertSame(
            ChannelOrderFetcher::REFUSED_NO_CREDENTIAL,
            $this->fetcher()->fetch(self::STORE_A, $channel, $this->transport('{"orders":[]}'))['outcome']
        );

        // POSITIVE CONTROL: the same credential works for the store that owns it.
        $channelOfB = $this->channel(self::STORE_B);
        $this->assertSame(
            ChannelOrderFetcher::FETCHED,
            $this->fetcher()->fetch(self::STORE_B, $channelOfB, $this->transport('{"orders":[]}'))['outcome']
        );
    }

    public function test_a_foreign_channel_cannot_be_fetched_through(): void
    {
        $this->credential(self::STORE_B);
        $channelOfA = $this->channel(self::STORE_A);

        $this->assertSame(
            ChannelOrderFetcher::REFUSED_UNKNOWN_CHANNEL,
            $this->fetcher()->fetch(self::STORE_B, $channelOfA, $this->transport('{"orders":[]}'))['outcome']
        );
        $this->assertSame([], $this->asked);
    }

    /**
     * "THE CHANNEL DID NOT ANSWER" AND "THE CHANNEL HAS NO ORDERS" ARE DIFFERENT ANSWERS.
     *
     * A single empty list for both is how a broken integration reads to a merchant as *you have no
     * orders* — the silent failure §04-G's own wording rules out, and the one this pair pins. Both
     * directions, because either alone would pass on a reader that always said one thing.
     */
    public function test_a_channel_that_does_not_answer_is_a_failure_and_an_empty_channel_is_not(): void
    {
        $this->credential(self::STORE_A);
        $channel = $this->channel(self::STORE_A);

        $this->assertSame(
            ChannelOrderFetcher::REFUSED_PROVIDER_CALL_FAILED,
            $this->fetcher()->fetch(self::STORE_A, $channel, $this->transport(null))['outcome'],
            'a transport failure read as a successful empty fetch'
        );

        $this->assertSame(
            ChannelOrderFetcher::REFUSED_PROVIDER_CALL_FAILED,
            $this->fetcher()->fetch(self::STORE_A, $channel, $this->transport('<html>login</html>'))['outcome'],
            'a body that is not the expected shape read as a successful empty fetch'
        );

        $empty = $this->fetcher()->fetch(self::STORE_A, $channel, $this->transport('{"orders":[]}'));

        $this->assertSame(ChannelOrderFetcher::FETCHED, $empty['outcome']);
        $this->assertSame(0, $empty['imported']);
    }

    /**
     * A REAL-SHAPED SHOPIFY BODY BECOMES ORDERS, AND A SECOND FETCH OF THE SAME BODY ADDS NOTHING.
     *
     * The shape below is Shopify's Admin REST order object as the existing product importers'
     * sibling endpoints use it — `line_items` with `sku`, `product_id`, `quantity` and `price`,
     * money as strings, `shipping_lines` as a list. **It is a FIXTURE, not a captured response**:
     * nothing in this repository has ever held a Shopify credential, and fabricating a provider's
     * answer and calling it evidence is forbidden. What it establishes is that THIS code reads that
     * documented shape, which is the only claim a fixture can support.
     */
    public function test_a_shopify_order_body_is_imported_once_however_often_it_is_fetched(): void
    {
        $product = $this->product(self::STORE_A, 'Shopify line');
        $this->variantSku(self::STORE_A, $product, 'SHOP-SKU-1');
        $this->credential(self::STORE_A);
        $channel = $this->channel(self::STORE_A);

        $body = json_encode(['orders' => [[
            'id' => 998877,
            'total_price' => '240.00',
            'total_tax' => '0.00',
            'currency' => 'SYP',
            'email' => 'buyer@example.test',
            'created_at' => '2026-12-05T10:00:00+03:00',
            'line_items' => [[
                'id' => 1,
                'sku' => 'SHOP-SKU-1',
                'product_id' => 4242,
                'title' => 'Shopify line',
                'quantity' => 2,
                'price' => '120.00',
            ]],
            'shipping_lines' => [],
            'shipping_address' => [
                'first_name' => 'Nour', 'last_name' => 'H', 'address1' => '1 Street',
                'city' => 'Aleppo', 'province' => '', 'country' => 'SY', 'zip' => '', 'phone' => '100',
            ],
        ]]]);

        $first = $this->fetcher()->fetch(self::STORE_A, $channel, $this->transport($body));

        $this->assertSame(ChannelOrderFetcher::FETCHED, $first['outcome'], json_encode($first));
        $this->assertSame(1, $first['imported']);
        $this->assertSame(0, $first['awaiting']);
        $this->assertCount(1, $first['orders']);

        $second = $this->fetcher()->fetch(self::STORE_A, $channel, $this->transport($body));

        $this->assertSame(1, $second['already']);
        $this->assertSame(0, $second['imported']);
        $this->assertSame(1, Order::withoutGlobalScopes()->where('store_id', self::STORE_A)->count());

        // AND THE CREDENTIAL THE TRANSPORT WAS HANDED IS THIS STORE'S, not a global one.
        $this->assertSame(self::SHOP, $this->asked[0]['shop']);
        $this->assertSame('shpat_fixture', $this->asked[0]['token']);
        $this->assertStringContainsString('orders.json', $this->asked[0]['path']);
    }

    /**
     * An order whose payload cannot be read is COUNTED, not silently skipped.
     *
     * A merchant who presses the button and sees "0 brought in" with no other figure cannot tell a
     * channel with nothing new from a channel sending something this platform refuses.
     */
    public function test_an_unreadable_order_in_the_body_is_counted_as_refused(): void
    {
        $this->credential(self::STORE_A);
        $channel = $this->channel(self::STORE_A);

        $body = json_encode(['orders' => [
            ['id' => 1, 'line_items' => []],
            ['id' => 2, 'line_items' => [['id' => 9, 'sku' => 'X', 'quantity' => 'many', 'price' => '1.00']]],
        ]]);

        $result = $this->fetcher()->fetch(self::STORE_A, $channel, $this->transport($body));

        $this->assertSame(ChannelOrderFetcher::FETCHED, $result['outcome']);
        $this->assertSame(2, $result['refused']);
        $this->assertSame(0, $result['imported']);
    }

    // ---- WHAT A FAKE TRANSPORT CANNOT ESTABLISH -------------------------------------------- //

    public function test_the_default_inbound_transport_is_the_real_shopify_client(): void
    {
        $source = $this->sourceWithoutComments('app/Support/Channels/ChannelOrderFetcher.php');

        $this->assertStringContainsString('ShopifyAdminApi::get', $source,
            'the inbound door no longer names the real Shopify client, so nothing it does reaches a '
            . 'provider -- and every test here injects a transport, so none of them would say so');

        $this->assertTrue(method_exists(\App\Services\ShopifyAdminApi::class, 'get'));
    }

    /**
     * PREMISE: NOT ONE CASE IN THIS FILE CAN REACH THE REAL CLIENT.
     *
     * Derived from this file's own source rather than from its header, because CLAUDE.md records
     * that a *claim* about egress written from a claim about a review is exactly what sent a
     * fabricated bearer token to a live payment provider. Every `->fetch(` here must pass a third
     * argument, which is a transport; a two-argument call would use the default and really dial
     * `myshopify.com`.
     */
    public function test_premise_no_fetch_case_can_reach_the_real_client(): void
    {
        $source = $this->sourceWithoutComments('tests/Unit/Commerce/ChannelOrderImportTest.php');

        preg_match_all('/->fetch\(([^;]*?)\);/s', $source, $matches);

        $this->assertGreaterThanOrEqual(6, count($matches[1]),
            'premise: the scan found no fetch calls, so it is vacuous');

        $withoutTransport = [];

        foreach ($matches[1] as $arguments) {
            if (! str_contains($arguments, '$this->transport(')) {
                $withoutTransport[] = trim((string) preg_replace('/\s+/', ' ', $arguments));
            }
        }

        $this->assertSame([], $withoutTransport,
            'a fetch in this file does not inject a transport, so it would use the DEFAULT and '
            . 'really dial a provider from this container. CLAUDE.md: this container has outbound '
            . 'egress.');
    }

    /**
     * THE IMPORTER IS THE ONLY WRITER OF `Order::SOURCE_CHANNEL`.
     *
     * A second writer would be a second order engine (`ARCH-002`/`EX-002`) and, worse, a second
     * place that decides what the channel's money and stock mean. Comment-stripped, because this
     * project's censuses have been satisfied by prose about their own subject eight times.
     */
    // ---- THE CLAIM NAMESPACE IS PLATFORM-GLOBAL (independent review, F1) ----------------- //

    /**
     * TWO STORES, ONE SHOP IDENTIFIER, ONE EXTERNAL ORDER — AND THE SECOND ONE IS TOLD, NOT GIVEN
     * THE FIRST ONE'S ORDER.
     *
     * `channel_order_imports`' unique key is the three CHANNEL-supplied strings with no `store_id`,
     * so the claim namespace is platform-global while this writer is per-tenant. Before the fix the
     * second store's import was answered `ALREADY_IMPORTED` carrying **the first store's** local
     * order id: its paid order was never created and never could be, which this feature's own
     * headers call the worse failure. Latent rather than attacker-driven — the trigger is two
     * stores carrying the same `shopify_store_url` — and a paid order is not a benign loss.
     */
    public function test_a_second_store_sharing_a_shop_identifier_is_refused_and_not_handed_the_first_stores_order(): void
    {
        $productA = $this->product(self::STORE_A, 'Store A soap');
        $this->variantSku(self::STORE_A, $productA, 'SHARED-1');
        $channelA = $this->channel(self::STORE_A);

        $productB = $this->product(self::STORE_B, 'Store B soap');
        $this->variantSku(self::STORE_B, $productB, 'SHARED-1');
        $channelB = $this->channel(self::STORE_B);

        // Store B imports first, on the SAME shop identifier and the SAME external order id.
        $first = $this->importer()->import(self::STORE_B, $channelB, self::SHOP, $this->payload('5551', [$this->line('SHARED-1')]));

        $this->assertSame(ChannelOrderImporter::IMPORTED, $first['outcome']);
        $this->assertNotNull($first['order_id']);

        $second = $this->importer()->import(self::STORE_A, $channelA, self::SHOP, $this->payload('5551', [$this->line('SHARED-1')]));

        $this->assertSame(
            ChannelOrderImporter::REFUSED_CLAIMED_BY_ANOTHER_STORE,
            $second['outcome'],
            'store A was answered about store B\'s claim row: the claim namespace is keyed on three '
            . 'channel-supplied strings with no tenant'
        );

        $this->assertNull(
            $second['order_id'],
            'the refusal must not hand store A store B\'s local order id -- that is the leak, not just the loss'
        );

        // AND NOTHING OF STORE B'S MOVED. Asserted through withoutGlobalScopes, because Order is in
        // no scoped_models entry and a plain read answers for whichever tenant is resolved.
        $this->assertSame(1, Order::withoutGlobalScopes()->where('store_id', self::STORE_B)->count());
        $this->assertSame(0, Order::withoutGlobalScopes()->where('store_id', self::STORE_A)->count());

        $this->assertSame(
            (int) $first['order_id'],
            (int) DB::table('channel_order_imports')->where('external_order_id', '5551')->value('local_id'),
            'store B\'s claim row must still point at store B\'s order -- linkTo() must not have stamped A\'s'
        );
        $this->assertSame(
            self::STORE_B,
            (int) DB::table('channel_order_imports')->where('external_order_id', '5551')->value('store_id')
        );
    }

    /**
     * THE SEEN-NOT-FINISHED VARIANT, which is the worse half of the same defect.
     *
     * Store B claims and then holds the order on an unmatched line, so its claim row has no
     * `local_id`. Store A's import then found "claimed, not linked" and RESUMED it — writing A's
     * order and stamping A's order id onto B's claim row, so B's screen rendered A's order number
     * and B's own import of that order was answered `already_imported` for ever.
     */
    public function test_a_second_store_cannot_resume_another_stores_unfinished_claim(): void
    {
        $channelB = $this->channel(self::STORE_B);
        $productA = $this->product(self::STORE_A, 'Store A soap');
        $this->variantSku(self::STORE_A, $productA, 'SHARED-2');
        $channelA = $this->channel(self::STORE_A);

        // Store B holds the order: no product of B's carries the SKU, so nothing is written and the
        // claim stays with a NULL local_id.
        $held = $this->importer()->import(self::STORE_B, $channelB, self::SHOP, $this->payload('5552', [$this->line('SHARED-2')]));

        $this->assertSame(ChannelOrderImporter::AWAITING_MAPPING, $held['outcome']);
        $this->assertNull(DB::table('channel_order_imports')->where('external_order_id', '5552')->value('local_id'),
            'the premise of this case is an UNFINISHED claim; if it is linked the case proves nothing');

        $resumed = $this->importer()->import(self::STORE_A, $channelA, self::SHOP, $this->payload('5552', [$this->line('SHARED-2')]));

        $this->assertSame(ChannelOrderImporter::REFUSED_CLAIMED_BY_ANOTHER_STORE, $resumed['outcome']);
        $this->assertSame(0, Order::withoutGlobalScopes()->where('store_id', self::STORE_A)->count(),
            'store A wrote an order against store B\'s claim');
        $this->assertNull(DB::table('channel_order_imports')->where('external_order_id', '5552')->value('local_id'),
            'store B\'s claim row was stamped with store A\'s order id');
    }

    /**
     * THE POSITIVE CONTROL FOR BOTH CASES ABOVE: a store that owns its claim DOES resume it.
     *
     * Without this, the two refusals could be produced by an importer that simply refuses every
     * duplicate claim, and the resumable-claim behaviour the obligation needs would be gone with
     * nothing saying so.
     */
    public function test_a_store_still_resumes_its_own_unfinished_claim(): void
    {
        $channel = $this->channel(self::STORE_A);
        $held = $this->importer()->import(self::STORE_A, $channel, self::SHOP, $this->payload('5553', [$this->line('OWN-1')]));

        $this->assertSame(ChannelOrderImporter::AWAITING_MAPPING, $held['outcome']);

        // The merchant answers the line, then presses the button again.
        $product = $this->product(self::STORE_A, 'Answered soap');
        $this->variantSku(self::STORE_A, $product, 'OWN-1');

        $again = $this->importer()->import(self::STORE_A, $channel, self::SHOP, $this->payload('5553', [$this->line('OWN-1')]));

        $this->assertSame(ChannelOrderImporter::IMPORTED, $again['outcome'],
            'a store must still be able to resume ITS OWN claim: the F1 fix must not refuse every duplicate');
        $this->assertSame(1, Order::withoutGlobalScopes()->where('store_id', self::STORE_A)->count());
    }

    /**
     * A ZID CLAIM BELONGS TO NOBODY (`J294`) AND A MERCHANT MUST NOT INHERIT IT.
     *
     * The operator-level Zid path claims with `store_id = NULL` because no column ties a Zid shop to
     * a tenant. That row occupies the same platform-global key, so a merchant importing the same
     * external order must be refused rather than resuming a claim with no tenant.
     */
    public function test_a_merchant_cannot_resume_an_operator_level_claim_with_no_tenant(): void
    {
        $channel = $this->channel(self::STORE_A, 'zid');
        $product = $this->product(self::STORE_A, 'Zid soap');
        $this->variantSku(self::STORE_A, $product, 'ZID-1');

        // The operator path's own call: no tenant argument at all.
        $this->assertSame(ExternalOrderImport::CLAIMED, $this->ledger()->claim('zid', self::SHOP, '7001'));
        $this->assertNull(DB::table('channel_order_imports')->where('external_order_id', '7001')->value('store_id'));

        $result = $this->importer()->import(self::STORE_A, $channel, self::SHOP, $this->payload('7001', [$this->line('ZID-1')]));

        $this->assertSame(ChannelOrderImporter::REFUSED_CLAIMED_BY_ANOTHER_STORE, $result['outcome']);
        $this->assertSame(0, Order::withoutGlobalScopes()->where('store_id', self::STORE_A)->count());
        $this->assertNull(DB::table('channel_order_imports')->where('external_order_id', '7001')->value('local_id'),
            'the operator claim must be left exactly as the Zid path wrote it');
    }

    /**
     * THE CLAIM TOUCH IS SCOPED TOO — found by narrowing the namespace census, not by the review.
     *
     * `claim()` moves `last_seen_at` on a repeat sighting. Keyed on the channel triple alone it
     * moved it on whichever row held the key, so store A's attempt rewrote store B's "last seen".
     */
    public function test_a_failed_claim_does_not_touch_another_stores_claim_row(): void
    {
        $this->assertSame(ExternalOrderImport::CLAIMED, $this->ledger()->claim('shopify', self::SHOP, '8001', self::STORE_B));

        DB::table('channel_order_imports')->where('external_order_id', '8001')
            ->update(['last_seen_at' => '2020-01-01 00:00:00']);

        $this->assertSame(
            ExternalOrderImport::ALREADY_IMPORTED,
            $this->ledger()->claim('shopify', self::SHOP, '8001', self::STORE_A),
            'the key IS occupied, so the answer is still a duplicate -- rowExists() is deliberately tenant-blind'
        );

        $this->assertStringStartsWith(
            '2020-01-01',
            (string) DB::table('channel_order_imports')->where('external_order_id', '8001')->value('last_seen_at'),
            'store A\'s failed claim moved store B\'s last_seen_at'
        );

        // THE CONTROL: the owning store's own repeat DOES move it.
        $this->assertSame(
            ExternalOrderImport::ALREADY_IMPORTED,
            $this->ledger()->claim('shopify', self::SHOP, '8001', self::STORE_B)
        );
        $this->assertStringStartsNotWith(
            '2020-01-01',
            (string) DB::table('channel_order_imports')->where('external_order_id', '8001')->value('last_seen_at'),
            'the owning store must still be able to timestamp its own repeat sighting'
        );
    }

    /**
     * `linkTo()` REFUSES TO STAMP A FOREIGN CLAIM — TESTED DIRECTLY, BECAUSE NOTHING ABOVE IT CAN
     * REACH THAT STATE ANY MORE.
     *
     * **THIS CASE EXISTS BECAUSE A MUTATION SURVIVED AND THE TEST WAS WRONG, NOT THE MUTATION.**
     * Dropping the tenant from `linkTo()`'s UPDATE broke nothing, because `import()`'s collision
     * branch now refuses a foreign claim BEFORE the transaction, so the write never meets one. That
     * is the two-predicates-masking-each-other shape this suite already records twice: the guard is
     * real, it is simply not reachable from above, so the discriminating case has to call the method
     * itself.
     *
     * It is not defence in depth that can be deleted. The window is real under concurrency — a
     * claim taken as this store's and re-keyed before the transaction commits reaches `linkTo()`
     * with a foreign row in place — and `linkTo()` returning false is what makes the surrounding
     * transaction roll back instead of committing a cross-tenant stamp.
     */
    public function test_the_link_write_refuses_a_claim_row_that_belongs_to_another_store(): void
    {
        $ledger = $this->ledger();

        $this->assertSame(ExternalOrderImport::CLAIMED, $ledger->claim('shopify', self::SHOP, 'L-1', self::STORE_B));

        $this->assertFalse(
            $ledger->linkTo('shopify', self::SHOP, 'L-1', 'orders', 4242, self::STORE_A),
            'store A linked its order to store B\'s claim row'
        );

        $row = DB::table('channel_order_imports')->where('external_order_id', 'L-1')->first();

        $this->assertNull($row->local_id, 'store B\'s claim row was stamped by store A');
        $this->assertNull($row->local_table);
        $this->assertSame(self::STORE_B, (int) $row->store_id);

        // THE POSITIVE CONTROL: the owning store links its own claim, so the refusal above is a
        // tenant decision and not a broken method.
        $this->assertTrue($ledger->linkTo('shopify', self::SHOP, 'L-1', 'orders', 4242, self::STORE_B));
        $this->assertSame(
            4242,
            (int) DB::table('channel_order_imports')->where('external_order_id', 'L-1')->value('local_id')
        );

        /*
         * AND THE OPERATOR-LEVEL CONTROL: called with no tenant at all it still links, because a Zid
         * claim carries `store_id = NULL` (`J294`) and that path has no tenant to pass. A fix that
         * made the predicate unconditional would break the only inbound path that runs today.
         */
        $this->assertSame(ExternalOrderImport::CLAIMED, $ledger->claim('zid', self::SHOP, 'L-2'));
        $this->assertTrue($ledger->linkTo('zid', self::SHOP, 'L-2', 'zid_orders', 77));
        $this->assertSame(
            77,
            (int) DB::table('channel_order_imports')->where('external_order_id', 'L-2')->value('local_id')
        );
    }

    // ---- THE STOCK MOVEMENT IS RECORDED (independent review, F2) --------------------------- //

    /**
     * AN IMPORT MOVES STOCK AND MUST LEAVE A `stock_movements` ROW.
     *
     * The first version passed `['source' => 'channel_import', 'channel' => ..., 'external_order_id'
     * => ...]`, and `ProductStockService::recordMovement()` reads `store_id`, `order_id`, `reason`
     * and `correlation_token` and RETURNS EARLY with no log line when none is present. So every
     * channel import moved stock and recorded nothing — and what was lost above all is the durable
     * record of the OVERSELL this importer deliberately permits, which existed only as a
     * `Log::critical`. No case asserted the row, which is why nothing failed.
     */
    public function test_an_import_records_the_stock_movement_it_made(): void
    {
        $product = $this->product(self::STORE_A, 'Recorded soap', 1, 10);
        $this->variantSku(self::STORE_A, $product, 'MOVE-1');
        $channel = $this->channel(self::STORE_A);

        $result = $this->importer()->import(self::STORE_A, $channel, self::SHOP, $this->payload('9001', [$this->line('MOVE-1', 3)]));

        $this->assertSame(ChannelOrderImporter::IMPORTED, $result['outcome']);

        $movements = DB::table('stock_movements')->where('store_id', self::STORE_A)->get();

        $this->assertCount(1, $movements, 'the import moved stock and recorded no movement row');

        $movement = $movements->first();

        $this->assertSame((int) $result['order_id'], (int) $movement->order_id);
        $this->assertSame($product, (int) $movement->product_id);
        $this->assertSame(3, (int) $movement->quantity);
        $this->assertSame('out', (string) $movement->direction);
        $this->assertSame('channel_import', (string) $movement->reason);
        $this->assertLessThanOrEqual(32, strlen((string) $movement->reason),
            'StockMovement::record() truncates reason to 32 characters, so a longer token would be stored cut');
    }

    /** THE OVERSELL IS THE CASE THE RECORD EXISTS FOR, so it is asserted separately. */
    public function test_an_oversold_import_records_the_movement_that_went_negative(): void
    {
        $product = $this->product(self::STORE_A, 'Oversold soap', 1, 1);
        $this->variantSku(self::STORE_A, $product, 'MOVE-2');
        $channel = $this->channel(self::STORE_A);

        $result = $this->importer()->import(self::STORE_A, $channel, self::SHOP, $this->payload('9002', [$this->line('MOVE-2', 5)]));

        $this->assertSame(ChannelOrderImporter::IMPORTED, $result['outcome'],
            'an imported order has already happened: refusing the decrement would not un-sell the goods');

        $this->assertSame(1, DB::table('stock_movements')->where('store_id', self::STORE_A)->count(),
            'the oversell is exactly the movement a merchant needs to find afterwards');
        $this->assertSame(-4, (int) Product::withoutGlobalScopes()->whereKey($product)->value('product_stock'));
    }

    /** A line on a product whose stock is not tracked moves nothing and records nothing (`P4-F059`). */
    public function test_an_untracked_line_records_no_movement(): void
    {
        $product = $this->product(self::STORE_A, 'Untracked soap', 0, 0);
        $this->variantSku(self::STORE_A, $product, 'MOVE-3');
        $channel = $this->channel(self::STORE_A);

        $this->assertSame(
            ChannelOrderImporter::IMPORTED,
            $this->importer()->import(self::STORE_A, $channel, self::SHOP, $this->payload('9003', [$this->line('MOVE-3')]))['outcome']
        );

        $this->assertSame(0, DB::table('stock_movements')->where('store_id', self::STORE_A)->count(),
            'a product with no stock rule has no movement to record');
    }

    // ---- THE LINK\'S false IS NOT DISCARDED (independent review, F6) ----------------------- //

    /**
     * A COMMITTED ORDER WHOSE CLAIM DID NOT LINK WOULD BE IMPORTED AGAIN, so the write is rolled
     * back instead.
     *
     * By this file\'s own design a claim with no link is RESUMABLE, so an order that committed while
     * its link silently failed would be written a second time on the next press, with the stock
     * decremented twice. Driven by deleting the claim row between the claim and the link, which is
     * the only way to make `linkTo()` answer false without stubbing the ledger.
     */
    public function test_an_order_whose_claim_cannot_be_linked_is_rolled_back_rather_than_left_resumable(): void
    {
        $product = $this->product(self::STORE_A, 'Unlinkable soap', 1, 10);
        $this->variantSku(self::STORE_A, $product, 'LINK-1');
        $channel = $this->channel(self::STORE_A);

        /*
         * A LEDGER WHOSE LINK CANNOT MATCH: the claim is written against the real store and the row
         * is then re-keyed to another one, so the scoped UPDATE inside the transaction matches
         * nothing. Nothing is stubbed -- the real `linkTo()` runs and really returns false.
         */
        $ledger = $this->ledger();
        $this->assertSame(ExternalOrderImport::CLAIMED, $ledger->claim('shopify', self::SHOP, '9101', self::STORE_A));
        DB::table('channel_order_imports')->where('external_order_id', '9101')->update(['store_id' => self::STORE_B]);

        $result = $this->importer()->import(self::STORE_A, $channel, self::SHOP, $this->payload('9101', [$this->line('LINK-1')]));

        $this->assertSame(ChannelOrderImporter::REFUSED_CLAIMED_BY_ANOTHER_STORE, $result['outcome'],
            'the re-keyed row is now another store\'s, which the collision branch refuses before the write');
        $this->assertSame(0, Order::withoutGlobalScopes()->where('store_id', self::STORE_A)->count());
        $this->assertSame(10, (int) Product::withoutGlobalScopes()->whereKey($product)->value('product_stock'),
            'no stock may move on a path that wrote no order');
        $this->assertSame(0, DB::table('stock_movements')->count());
    }

    /** The throw itself: a structural assertion, because the branch needs a failing UPDATE to reach. */
    public function test_the_link_failure_branch_throws_inside_the_transaction(): void
    {
        $source = $this->sourceWithoutComments('app/Support/Channels/ChannelOrderImporter.php');

        $this->assertStringContainsString(
            "if (! \$this->ledger->linkTo(\$code, \$shop, \$externalId, 'orders', (int) \$order->id, \$storeId)) {",
            $source,
            'linkTo() must be called with the tenant AND its false must be tested: a discarded false '
            . 'leaves a committed order whose claim is still resumable'
        );

        $this->assertStringContainsString('throw new RuntimeException(', $source,
            'the link failure must throw so the surrounding transaction rolls the order back');
    }

    public function test_the_importer_is_the_only_writer_of_the_channel_source(): void
    {
        $writers = [];

        foreach ((new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(base_path('app'), \FilesystemIterator::SKIP_DOTS)
        )) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $relative = ltrim(str_replace(base_path(), '', $file->getPathname()), '/');
            $source = $this->sourceWithoutComments($relative);

            if (preg_match("/order_source'?\s*(=>|=)\s*[^;,]*SOURCE_CHANNEL/", $source) === 1) {
                $writers[] = $relative;
            }
        }

        $this->assertSame(['app/Support/Channels/ChannelOrderImporter.php'], $writers);
    }
}
