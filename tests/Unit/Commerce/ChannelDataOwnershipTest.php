<?php

namespace Tests\Unit\Commerce;

use App\Models\Product;
use App\Support\Channels\ChannelCatalogue;
use App\Support\Channels\ChannelDataOwnership;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `P04-CH-01` OBLIGATION 2 — «مزامنة ثنائية محكومة مع ملكية واضحة للبيانات.»
 * =================================================================================================
 *
 * *GOVERNED two-way sync, with CLEAR data ownership.* §04-G's second bullet, verbatim from
 * `docs/development/master-plan/MASTER-PRODUCT-PLAN-v1.0-BASE.md` and `DECISION-ID-REGISTER.md`.
 *
 * `J55` recommended leaving this obligation out because it *"decides what a third party may
 * overwrite"*. **The owner refused**: *"Preserve ALL applicable original section 04-G channel
 * obligations. … Complete … supported synchronization … wherever originally approved."*
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT I MEASURED FIRST, AND IT IS WORSE THAN THE ROW SAYS
 * -------------------------------------------------------------------------------------------------
 *
 * `P04-CH-01`'s row records obligation 2 as *"ONE-WAY ONLY … with no outward write there is no
 * data-ownership rule to govern"*. That is true of the OUTBOUND direction and it is only half the
 * obligation. The INBOUND direction exists, is two-way in the only sense that matters here — the
 * channel writes rows the platform also writes — and is **ungoverned**:
 *
 *   - `ShopifyProductController::edit()` re-syncs an already-imported product and assigns
 *     `$product->price`, `$product->product_stock`, `$product->status = 1`,
 *     `$product->track_stock` and `$product->stock_order_status` straight from the Shopify payload.
 *     So a channel overwrites the merchant's PRICE and STOCK, and **republishes a product the
 *     merchant had withdrawn** (`status = 1` unconditionally).
 *   - `WoocomProductController::edit()` does the same with `product_stock` and `price`.
 *   - `ZidProcessEvents::saveOrder()` updates an existing row from every later payload. It already
 *     carries ONE implicit ownership rule — its own comment says it preserves `parcel_status` —
 *     and that rule lives in the shape of a `$data` array rather than anywhere a reader can find
 *     it or a test can check it.
 *
 * So the obligation's missing piece is not a write client. It is the RULE, and the rule had three
 * states: absent (the two resync doors), implicit (Zid) and undocumented (everywhere).
 *
 * -------------------------------------------------------------------------------------------------
 * THE DEFAULT PRESERVES TODAY'S BEHAVIOUR, ON PURPOSE, AND THAT IS NOT A HEDGE
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md §2 reserves *"material changes to prices/payments/stock/business rules"* to the owner.
 * Deciding that a channel may no longer set a merchant's price IS such a change. So:
 *
 *   - a channel the registry does not know — which is **every channel in production**, since the
 *     `sales_channels` migration is development-and-test only — is assumed to be the authority, and
 *     every field it writes today it still writes. `test_an_unregistered_channel_keeps_todays_
 *     behaviour` is the control, and it is the one that must never be weakened.
 *   - a channel registered through the new registry carries `catalogue_authority`, whose column
 *     default is `platform`: a GOVERNED channel may not overwrite a merchant-owned field.
 *
 * That is the obligation built, with the owner's decision — *which default is right* — left to the
 * owner as `J290` instead of taken silently in either direction.
 *
 * **ONE SET OF COLUMNS IS ABSOLUTE AND NEEDS NO DECISION:** a channel may never write
 * `products.store_id`, `products.created_by`, `products.cost_price`, or `zid_orders`' parcel
 * bookkeeping, whatever the authority says. Tenancy and the merchant's own cost are not a sync
 * subject, and `P1-INV-04` already removed the ownership re-stamp from both resync doors for the
 * same reason.
 */
final class ChannelDataOwnershipTest extends TestCase
{
    use RefreshDatabase;

    private const STORE_A = 21;
    private const STORE_B = 22;

    private function catalogue(): ChannelCatalogue
    {
        return new ChannelCatalogue(DB::connection());
    }

    private function ownership(): ChannelDataOwnership
    {
        return new ChannelDataOwnership(DB::connection());
    }

    private function channel(int $storeId, string $code, string $authority): int
    {
        $id = (int) $this->catalogue()->registerChannel($storeId, [
            'code' => $code, 'name' => ucfirst($code), 'is_ready' => true,
        ]);

        $this->assertSame(
            ChannelCatalogue::SAVED,
            $this->catalogue()->setCatalogueAuthority($storeId, $id, $authority)
        );

        return $id;
    }

    private function product(int $storeId, float $price = 100.0, int $stock = 7, int $status = 1): Product
    {
        return Product::forceCreate([
            'name' => 'Owned fixture', 'slug' => 'own-' . uniqid(),
            'price' => $price, 'sale_price' => 0, 'status' => $status,
            'product_stock' => $stock, 'track_stock' => 1, 'variant_product' => 0,
            'store_id' => $storeId, 'created_by' => 1,
        ]);
    }

    // ---- THE DEFAULT: TODAY'S BEHAVIOUR, UNCHANGED ----------------------------------------- //

    /**
     * THE CONTROL THAT MUST NEVER BE WEAKENED. Every channel in production is unregistered, so this
     * is the behaviour of the shipped product.
     */
    public function test_an_unregistered_channel_keeps_todays_behaviour_and_writes_every_field(): void
    {
        $this->assertSame(
            ChannelDataOwnership::CHANNEL,
            $this->ownership()->authorityFor(self::STORE_A, 'shopify')
        );

        foreach (['price', 'product_stock', 'status', 'track_stock', 'stock_order_status'] as $column) {
            $this->assertTrue(
                $this->ownership()->mayChannelWrite(self::STORE_A, 'shopify', 'products', $column),
                $column . ' is no longer writable by an unregistered channel: that is a behaviour change'
            );
        }
    }

    public function test_with_the_registry_absent_the_authority_is_still_the_channels(): void
    {
        Schema::drop(ChannelCatalogue::RULES);
        Schema::drop(ChannelCatalogue::CHANNELS);

        $this->assertSame(
            ChannelDataOwnership::CHANNEL,
            $this->ownership()->authorityFor(self::STORE_A, 'shopify')
        );
        $this->assertTrue(
            $this->ownership()->mayChannelWrite(self::STORE_A, 'shopify', 'products', 'price')
        );
    }

    // ---- A GOVERNED CHANNEL ----------------------------------------------------------------- //

    public function test_a_channel_whose_authority_is_the_platform_may_not_overwrite_a_merchant_price(): void
    {
        $this->channel(self::STORE_A, 'shopify', ChannelDataOwnership::PLATFORM);

        $this->assertSame(
            ChannelDataOwnership::PLATFORM,
            $this->ownership()->authorityFor(self::STORE_A, 'shopify')
        );

        foreach (['price', 'sale_price', 'product_stock', 'status', 'track_stock'] as $column) {
            $this->assertFalse(
                $this->ownership()->mayChannelWrite(self::STORE_A, 'shopify', 'products', $column),
                'a governed channel may not overwrite ' . $column
            );
        }

        // A field neither side claims is still the channel's to sync: governance is a list of what
        // the platform OWNS, not a licence to refuse everything.
        $this->assertTrue(
            $this->ownership()->mayChannelWrite(self::STORE_A, 'shopify', 'products', 'description')
        );
    }

    public function test_the_registrys_default_authority_is_the_platform(): void
    {
        $id = (int) $this->catalogue()->registerChannel(self::STORE_A, [
            'code' => 'woocommerce', 'name' => 'Woo', 'is_ready' => true,
        ]);

        $this->assertSame(
            ChannelDataOwnership::PLATFORM,
            (string) DB::table(ChannelCatalogue::CHANNELS)->where('id', $id)->value('catalogue_authority')
        );
        $this->assertSame(
            ChannelDataOwnership::PLATFORM,
            $this->ownership()->authorityFor(self::STORE_A, 'woocommerce')
        );
    }

    /** A stored value outside the vocabulary resolves to the SAFE side: the merchant's row stands. */
    public function test_an_unknown_stored_authority_is_treated_as_the_platforms(): void
    {
        $id = $this->channel(self::STORE_A, 'shopify', ChannelDataOwnership::CHANNEL);

        DB::table(ChannelCatalogue::CHANNELS)->where('id', $id)
            ->update(['catalogue_authority' => 'whoever-wrote-last']);

        $this->assertSame(
            ChannelDataOwnership::PLATFORM,
            $this->ownership()->authorityFor(self::STORE_A, 'shopify')
        );
    }

    // ---- TENANCY ---------------------------------------------------------------------------- //

    public function test_the_authority_is_read_only_from_the_callers_own_store(): void
    {
        $this->channel(self::STORE_B, 'shopify', ChannelDataOwnership::PLATFORM);

        // Store B governs its Shopify channel. Store A's is a different channel entirely and must
        // keep its own (unregistered) answer.
        $this->assertSame(
            ChannelDataOwnership::PLATFORM,
            $this->ownership()->authorityFor(self::STORE_B, 'shopify')
        );
        $this->assertSame(
            ChannelDataOwnership::CHANNEL,
            $this->ownership()->authorityFor(self::STORE_A, 'shopify'),
            'one store\'s channel governed another store\'s sync'
        );
    }

    public function test_the_authority_door_refuses_a_channel_belonging_to_another_store(): void
    {
        $foreign = (int) $this->catalogue()->registerChannel(self::STORE_B, [
            'code' => 'shopify', 'name' => 'Shopify', 'is_ready' => true,
        ]);

        $this->assertSame(
            ChannelCatalogue::REFUSED_FOREIGN_CHANNEL,
            $this->catalogue()->setCatalogueAuthority(self::STORE_A, $foreign, ChannelDataOwnership::CHANNEL)
        );
        $this->assertSame(
            ChannelDataOwnership::PLATFORM,
            (string) DB::table(ChannelCatalogue::CHANNELS)->where('id', $foreign)->value('catalogue_authority'),
            'another store changed who owns this channel\'s data'
        );
    }

    public function test_the_authority_door_refuses_a_value_outside_the_vocabulary(): void
    {
        $id = (int) $this->catalogue()->registerChannel(self::STORE_A, [
            'code' => 'shopify', 'name' => 'Shopify', 'is_ready' => true,
        ]);

        $this->assertSame(
            ChannelCatalogue::REFUSED_UNKNOWN_AUTHORITY,
            $this->catalogue()->setCatalogueAuthority(self::STORE_A, $id, 'both')
        );
        $this->assertSame(
            ChannelDataOwnership::PLATFORM,
            (string) DB::table(ChannelCatalogue::CHANNELS)->where('id', $id)->value('catalogue_authority')
        );
    }

    // ---- THE ABSOLUTE SET: NO AUTHORITY UNLOCKS IT ----------------------------------------- //

    public function test_a_platform_only_column_is_refused_whatever_the_authority(): void
    {
        $this->channel(self::STORE_A, 'shopify', ChannelDataOwnership::CHANNEL);

        foreach (['store_id', 'created_by', 'cost_price', 'id'] as $column) {
            $this->assertTrue(
                $this->ownership()->platformOnly('products', $column),
                $column . ' left the absolute set'
            );
            $this->assertFalse(
                $this->ownership()->mayChannelWrite(self::STORE_A, 'shopify', 'products', $column),
                'a channel declared the authority was allowed to write ' . $column
            );
        }
    }

    /**
     * THE ZID TABLE HAS NO TENANT COLUMN, so its rule cannot be an authority lookup and is not one.
     * `zid_orders.store_id` is ZID's own identifier — `ChannelOrderConflicts`'s header records that
     * no column there ties a channel store to a tenant — so the parcel bookkeeping is absolutely
     * the platform's and the question is asked without a tenant at all.
     */
    public function test_the_hosts_parcel_bookkeeping_is_absolute_and_needs_no_tenant(): void
    {
        foreach (['parcel_status', 'parcel_tracking', 'parcel_error', 'attempts'] as $column) {
            $this->assertTrue($this->ownership()->platformOnly('zid_orders', $column), $column);
        }

        $filtered = $this->ownership()->filterPlatformOwned('zid_orders', [
            'customer_name' => 'from the channel',
            'total' => 10.0,
            'parcel_status' => 'pending',
            'parcel_tracking' => 'TRK-1',
            'attempts' => 0,
        ]);

        $this->assertSame(['customer_name', 'total'], array_keys($filtered));
    }

    /** A table nobody has declared is not silently governed, and is not silently refused either. */
    public function test_an_undeclared_table_is_not_governed(): void
    {
        $this->assertFalse($this->ownership()->platformOnly('categories', 'name'));
        $this->assertTrue(
            $this->ownership()->mayChannelWrite(self::STORE_A, 'shopify', 'categories', 'name')
        );
    }

    // ---- APPLYING THE RULE AT A DOOR -------------------------------------------------------- //

    public function test_applying_inbound_writes_everything_when_the_channel_is_the_authority(): void
    {
        $product = $this->product(self::STORE_A, 100.0, 7);
        $this->channel(self::STORE_A, 'shopify', ChannelDataOwnership::CHANNEL);

        $withheld = $this->ownership()->applyInbound($product, self::STORE_A, 'shopify', 'products', [
            'price' => 55.0,
            'product_stock' => 3,
            'status' => 1,
        ]);

        $this->assertSame([], $withheld);
        $this->assertSame(55.0, (float) $product->price);
        $this->assertSame(3, (int) $product->product_stock);
    }

    public function test_applying_inbound_withholds_what_the_platform_owns_and_says_which(): void
    {
        $product = $this->product(self::STORE_A, 100.0, 7, status: 0);
        $this->channel(self::STORE_A, 'shopify', ChannelDataOwnership::PLATFORM);

        $withheld = $this->ownership()->applyInbound($product, self::STORE_A, 'shopify', 'products', [
            'price' => 55.0,
            'product_stock' => 3,
            'status' => 1,
            'description' => 'the channel owns the copy',
        ]);

        $this->assertSame(['price', 'product_stock', 'status'], $withheld);
        $this->assertSame(100.0, (float) $product->price, 'the channel overwrote a governed price');
        $this->assertSame(7, (int) $product->product_stock);
        $this->assertSame(0, (int) $product->status, 'the channel republished a withdrawn product');
        $this->assertSame('the channel owns the copy', $product->description);
    }

    /**
     * APPLYING THE RULE NEVER SAVES. The door decides; the handler still calls `save()` when it was
     * going to. A service that wrote here would be a second write path on the product table, which
     * is `ARCH-002` again.
     */
    public function test_applying_inbound_does_not_save(): void
    {
        $product = $this->product(self::STORE_A, 100.0, 7);
        $this->channel(self::STORE_A, 'shopify', ChannelDataOwnership::CHANNEL);

        $this->ownership()->applyInbound($product, self::STORE_A, 'shopify', 'products', ['price' => 55.0]);

        $this->assertSame(
            100.0,
            (float) DB::table('products')->where('id', $product->id)->value('price'),
            'applyInbound wrote to the database: the decision and the write are separate'
        );
    }

    // ---- CONFLICT DETECTION AT THE SYNC BOUNDARY (obligation 3, in this direction) ---------- //

    public function test_the_conflict_report_names_the_field_the_channel_tried_to_overwrite(): void
    {
        $this->channel(self::STORE_A, 'shopify', ChannelDataOwnership::PLATFORM);

        $conflicts = $this->ownership()->inboundConflicts(
            self::STORE_A,
            'shopify',
            'products',
            ['price' => 100.0, 'product_stock' => 7, 'description' => 'ours'],
            ['price' => 55.0, 'product_stock' => 7, 'description' => 'theirs']
        );

        $this->assertSame(['price'], array_keys($conflicts));
        $this->assertSame(100.0, $conflicts['price']['platform']);
        $this->assertSame(55.0, $conflicts['price']['channel']);
    }

    /** THE NEGATIVE CONTROL. A detector that always fires is worth nothing. */
    public function test_the_conflict_report_is_empty_when_the_channel_agrees_or_owns_the_field(): void
    {
        $this->channel(self::STORE_A, 'shopify', ChannelDataOwnership::PLATFORM);

        $this->assertSame(
            [],
            $this->ownership()->inboundConflicts(self::STORE_A, 'shopify', 'products',
                ['price' => 100.0], ['price' => 100.0]),
            'the channel proposing the same value is not a conflict'
        );

        $this->channel(self::STORE_B, 'shopify-b', ChannelDataOwnership::CHANNEL);

        $this->assertSame(
            [],
            $this->ownership()->inboundConflicts(self::STORE_B, 'shopify-b', 'products',
                ['price' => 100.0], ['price' => 55.0]),
            'a field the channel OWNS is not a conflict; it is a sync'
        );
    }

    // ---- THE VOCABULARY --------------------------------------------------------------------- //

    public function test_the_authority_vocabulary_is_closed_and_the_unregistered_default_is_in_it(): void
    {
        $this->assertSame(
            [ChannelDataOwnership::PLATFORM, ChannelDataOwnership::CHANNEL],
            ChannelDataOwnership::AUTHORITIES
        );
        $this->assertContains(ChannelDataOwnership::UNREGISTERED_AUTHORITY, ChannelDataOwnership::AUTHORITIES);
        $this->assertSame(
            ChannelDataOwnership::CHANNEL,
            ChannelDataOwnership::UNREGISTERED_AUTHORITY,
            'the unregistered default moved: that changes what every production channel may overwrite'
        );
    }
}
