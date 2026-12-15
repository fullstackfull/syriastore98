<?php

namespace Tests\Unit\Commerce;

use App\Support\Channels\ChannelCatalogue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `P04-CH-01` OBLIGATION 1 — «كتالوج مركزي مع قواعد ظهور ونشر وتسعير حسب القناة.»
 * =================================================================================================
 *
 * *A central catalogue, with rules of VISIBILITY, PUBLICATION and PRICING per channel.* Read from
 * source — `docs/development/master-plan/MASTER-PRODUCT-PLAN-v1.0-BASE.md` §04-G and
 * `DECISION-ID-REGISTER.md`'s verbatim copy of the same five bullets — and not from any row's
 * summary of it.
 *
 * THE OWNER REFUSED THE REDUCTION THAT WOULD HAVE LEFT THIS UNBUILT. `J55`'s recommendation was to
 * take obligations 3 and 5 only, on the ground that this one *"changes what a merchant is
 * charged"*. The owner's ruling (2026-12-02): *"Preserve ALL applicable original section 04-G
 * channel obligations. Do not reduce scope to only obligations 3 and 5."* So this obligation is
 * built — and the pricing concern that motivated the recommendation is answered by MEASUREMENT
 * rather than by deferral: `ChannelCatalogueLeavesTheStorefrontPriceAloneTest` drives
 * `Product::ProductPrice()` with and without channel rules present and asserts the shopper's price
 * is identical, and `test_no_storefront_price_path_reads_the_channel_catalogue` asserts no price
 * path even references this class.
 *
 * -------------------------------------------------------------------------------------------------
 * THE GOVERNANCE ASYMMETRY THIS FILE EXISTS TO PIN
 * -------------------------------------------------------------------------------------------------
 *
 * «مركزي» is the load-bearing word. `products` stays the one authoritative catalogue, so a channel
 * rule may only ever be MORE restrictive than it:
 *
 *     a channel rule MAY withhold a product the central catalogue publishes;
 *     a channel rule MAY NOT publish a product the central catalogue does not sell.
 *
 * Without that direction the table would be a second catalogue, which `ARCH-002` («عدم تكرار محركات
 * المنتجات والمخزون والطلبات والتسعير.») and `EX-002` forbid, and something would have to reconcile
 * the two. Both halves are asserted below, and the second is mutation-proved.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY EVERY REFUSAL IS KEYED ON ITS REASON AND NOT ON A STATUS
 * -------------------------------------------------------------------------------------------------
 *
 * `setRule()` answers a REASON string, never a boolean, because CLAUDE.md records that a gateless
 * handler's own "not found" branch and a real gate produce the same 302 — *"a 302 from a missing
 * row and a 302 from a gate are the same status and opposite facts"*. A refusal asserted by reason
 * cannot be satisfied by the row simply not existing.
 *
 * `Product` is NOT in `config/tenancy.php`'s `scoped_models`, so `Product::find($id)` reaches every
 * tenant's catalogue and no global scope supplies a predicate for any principal. Every ownership
 * test below therefore drives a REAL foreign row rather than relying on a scope to hide it.
 */
final class ChannelCataloguePerChannelRulesTest extends TestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const STORE_A = 11;
    private const STORE_B = 12;

    private function catalogue(): ChannelCatalogue
    {
        return new ChannelCatalogue(DB::connection());
    }

    private function makeProduct(int $storeId, float $price, float $salePrice = 0.0, int $status = 1): int
    {
        return (int) DB::table('products')->insertGetId([
            'name' => 'Channel fixture',
            'slug' => 'chan-' . uniqid(),
            'price' => $price,
            'sale_price' => $salePrice,
            'status' => $status,
            'product_stock' => 10,
            'track_stock' => 0,
            'variant_product' => 0,
            'store_id' => $storeId,
            'created_by' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeChannel(int $storeId, array $attributes = []): int
    {
        $id = $this->catalogue()->registerChannel($storeId, array_merge([
            'code' => 'shopify-' . uniqid(),
            'name' => 'A channel',
            'is_ready' => true,
        ], $attributes));

        $this->assertNotNull($id, 'the fixture channel was not registered');

        return (int) $id;
    }

    // ---- «نشر» PUBLICATION: the asymmetry ------------------------------------------------- //

    public function test_a_channel_rule_may_withhold_a_product_the_central_catalogue_publishes(): void
    {
        $product = $this->makeProduct(self::STORE_A, 100.0);
        $channel = $this->makeChannel(self::STORE_A);

        $this->assertSame(
            ChannelCatalogue::SAVED,
            $this->catalogue()->setRule(self::STORE_A, $channel, $product, [
                'publication_state' => ChannelCatalogue::PUBLISHED,
            ])
        );
        $this->assertSame(
            ChannelCatalogue::PUBLISHED,
            $this->catalogue()->publicationFor(self::STORE_A, $channel, $product)
        );

        $this->assertSame(
            ChannelCatalogue::SAVED,
            $this->catalogue()->setRule(self::STORE_A, $channel, $product, [
                'publication_state' => ChannelCatalogue::WITHHELD,
            ])
        );
        $this->assertSame(
            ChannelCatalogue::WITHHELD,
            $this->catalogue()->publicationFor(self::STORE_A, $channel, $product)
        );
    }

    /**
     * THE MUTATION TARGET. Remove the central-catalogue limb from `publicationFor()` and this is
     * the test that goes red; nothing else would notice, because every other case has a saleable
     * product.
     */
    public function test_a_channel_rule_may_not_publish_a_product_the_central_catalogue_does_not_sell(): void
    {
        $product = $this->makeProduct(self::STORE_A, 100.0, 0.0, status: 0);
        $channel = $this->makeChannel(self::STORE_A);

        // The rule is accepted -- a merchant may prepare a channel rule for a product that is
        // currently off sale -- and it does not override the central catalogue.
        $this->assertSame(
            ChannelCatalogue::SAVED,
            $this->catalogue()->setRule(self::STORE_A, $channel, $product, [
                'publication_state' => ChannelCatalogue::PUBLISHED,
            ])
        );

        $this->assertSame(
            ChannelCatalogue::WITHHELD,
            $this->catalogue()->publicationFor(self::STORE_A, $channel, $product),
            'a channel rule published a product the central catalogue does not sell: that is a second catalogue'
        );
        $this->assertNotContains(
            $product,
            $this->catalogue()->publishableProductIds(self::STORE_A, $channel)
        );
    }

    public function test_a_product_with_no_rule_takes_the_channels_default_publication(): void
    {
        $product = $this->makeProduct(self::STORE_A, 100.0);

        $withheld = $this->makeChannel(self::STORE_A, ['default_publication' => ChannelCatalogue::WITHHELD]);
        $published = $this->makeChannel(self::STORE_A, ['default_publication' => ChannelCatalogue::PUBLISHED]);

        $this->assertNull($this->catalogue()->ruleFor(self::STORE_A, $withheld, $product));

        $this->assertSame(
            ChannelCatalogue::WITHHELD,
            $this->catalogue()->publicationFor(self::STORE_A, $withheld, $product)
        );
        $this->assertSame(
            ChannelCatalogue::PUBLISHED,
            $this->catalogue()->publicationFor(self::STORE_A, $published, $product)
        );
    }

    // ---- «ظهور» VISIBILITY is a separate rule from publication ---------------------------- //

    public function test_visibility_and_publication_are_separate_rules(): void
    {
        $product = $this->makeProduct(self::STORE_A, 100.0);
        $channel = $this->makeChannel(self::STORE_A);

        $this->catalogue()->setRule(self::STORE_A, $channel, $product, [
            'publication_state' => ChannelCatalogue::PUBLISHED,
            'is_visible' => false,
        ]);

        // Published to the channel, and not to be SHOWN by it: the plan names ظهور and نشر
        // separately, so one may not stand in for the other.
        $this->assertSame(
            ChannelCatalogue::PUBLISHED,
            $this->catalogue()->publicationFor(self::STORE_A, $channel, $product)
        );
        $this->assertFalse($this->catalogue()->isVisibleOn(self::STORE_A, $channel, $product));
    }

    // ---- «تسعير» PRICING ------------------------------------------------------------------ //

    public function test_a_price_override_replaces_the_central_price_for_that_channel_only(): void
    {
        $product = $this->makeProduct(self::STORE_A, 100.0);
        $one = $this->makeChannel(self::STORE_A);
        $two = $this->makeChannel(self::STORE_A);

        $this->assertSame(
            ChannelCatalogue::SAVED,
            $this->catalogue()->setRule(self::STORE_A, $one, $product, ['price_override' => 85.5])
        );

        $this->assertSame(85.5, $this->catalogue()->priceFor(self::STORE_A, $one, $product));
        $this->assertSame(100.0, $this->catalogue()->priceFor(self::STORE_A, $two, $product));
        $this->assertSame(100.0, $this->catalogue()->centralPriceFor(self::STORE_A, $product));
    }

    /**
     * OWNER DECISION `J17` APPLIED TO THE CHANNEL PRICE. A stored `0` in `sale_price` means "no
     * sale price", so the central base is the same expression `Product::ProductPrice()` uses. A
     * channel price built off a raw `sale_price` would read 0.00 for every product that has none,
     * which is `GAP-310`'s defect arriving in a new place.
     */
    public function test_the_central_base_honours_the_j17_sale_price_predicate(): void
    {
        $noSale = $this->makeProduct(self::STORE_A, 100.0, 0.0);
        $onSale = $this->makeProduct(self::STORE_A, 100.0, 70.0);

        $this->assertSame(100.0, $this->catalogue()->centralPriceFor(self::STORE_A, $noSale));
        $this->assertSame(70.0, $this->catalogue()->centralPriceFor(self::STORE_A, $onSale));
    }

    /**
     * THE MONEY GUARD, AND IT IS A MUTATION TARGET. A stored non-positive override must not price
     * anything: it is the same ambiguity `J17` settled for `sale_price`, and the failure direction
     * here is goods leaving at zero.
     */
    public function test_a_non_positive_price_override_is_ignored_and_the_central_price_stands(): void
    {
        $product = $this->makeProduct(self::STORE_A, 100.0);
        $channel = $this->makeChannel(self::STORE_A);

        $this->catalogue()->setRule(self::STORE_A, $channel, $product, ['price_override' => 85.5]);

        // Written past the door, as a row from before the door existed would be.
        DB::table(ChannelCatalogue::RULES)
            ->where('channel_id', $channel)
            ->where('product_id', $product)
            ->update(['price_override' => 0]);

        $this->assertSame(
            100.0,
            $this->catalogue()->priceFor(self::STORE_A, $channel, $product),
            'a stored zero override priced the product at zero'
        );

        DB::table(ChannelCatalogue::RULES)
            ->where('channel_id', $channel)
            ->where('product_id', $product)
            ->update(['price_override' => -5]);

        $this->assertSame(100.0, $this->catalogue()->priceFor(self::STORE_A, $channel, $product));
    }

    public function test_the_write_door_refuses_a_negative_price_override(): void
    {
        $product = $this->makeProduct(self::STORE_A, 100.0);
        $channel = $this->makeChannel(self::STORE_A);

        $this->assertSame(
            ChannelCatalogue::REFUSED_NEGATIVE_PRICE,
            $this->catalogue()->setRule(self::STORE_A, $channel, $product, ['price_override' => -1])
        );
        $this->assertSame(
            ChannelCatalogue::REFUSED_NEGATIVE_PRICE,
            $this->catalogue()->setRule(self::STORE_A, $channel, $product, ['price_override' => 0])
        );
        $this->assertNull($this->catalogue()->ruleFor(self::STORE_A, $channel, $product));
    }

    // ---- TENANCY: the global scope supplies nothing here, so every door asks ---------------- //

    public function test_the_write_door_refuses_a_channel_belonging_to_another_store(): void
    {
        $product = $this->makeProduct(self::STORE_A, 100.0);
        $foreign = $this->makeChannel(self::STORE_B);

        $this->assertSame(
            ChannelCatalogue::REFUSED_FOREIGN_CHANNEL,
            $this->catalogue()->setRule(self::STORE_A, $foreign, $product, [
                'publication_state' => ChannelCatalogue::PUBLISHED,
            ])
        );
        $this->assertSame(0, DB::table(ChannelCatalogue::RULES)->count());
    }

    public function test_the_write_door_refuses_a_product_belonging_to_another_store(): void
    {
        $foreignProduct = $this->makeProduct(self::STORE_B, 100.0);
        $channel = $this->makeChannel(self::STORE_A);

        $this->assertSame(
            ChannelCatalogue::REFUSED_FOREIGN_PRODUCT,
            $this->catalogue()->setRule(self::STORE_A, $channel, $foreignProduct, [
                'price_override' => 1.0,
            ])
        );
        $this->assertSame(0, DB::table(ChannelCatalogue::RULES)->count());
    }

    /**
     * A CHANNEL CODE IS THE ONE VALUE A REQUEST WOULD CARRY, so the lookup is scoped by the
     * store the caller is acting for. CLAUDE.md: *"a tenant predicate built from caller-supplied
     * input is not a tenant check"* — the predicate here is the authenticated store, and the code
     * is only ever the needle.
     */
    public function test_a_channel_code_resolves_only_within_the_callers_own_store(): void
    {
        $code = 'woo-' . uniqid();
        $mine = $this->makeChannel(self::STORE_A, ['code' => $code]);
        $theirs = $this->makeChannel(self::STORE_B, ['code' => $code]);

        $this->assertNotSame($mine, $theirs);
        $this->assertSame($mine, $this->catalogue()->channelIdFor(self::STORE_A, $code));
        $this->assertSame($theirs, $this->catalogue()->channelIdFor(self::STORE_B, $code));
        $this->assertNull($this->catalogue()->channelIdFor(99, $code));
    }

    public function test_a_read_for_the_wrong_store_answers_the_default_and_never_the_foreign_rule(): void
    {
        $product = $this->makeProduct(self::STORE_B, 100.0);
        $channel = $this->makeChannel(self::STORE_B, ['default_publication' => ChannelCatalogue::PUBLISHED]);

        $this->catalogue()->setRule(self::STORE_B, $channel, $product, [
            'publication_state' => ChannelCatalogue::PUBLISHED,
            'price_override' => 42.0,
        ]);

        // Store A asking about store B's channel and product must learn nothing about either.
        $this->assertNull($this->catalogue()->ruleFor(self::STORE_A, $channel, $product));
        $this->assertNull($this->catalogue()->priceFor(self::STORE_A, $channel, $product));
        $this->assertSame(
            ChannelCatalogue::WITHHELD,
            $this->catalogue()->publicationFor(self::STORE_A, $channel, $product)
        );
        $this->assertSame([], $this->catalogue()->publishableProductIds(self::STORE_A, $channel));
    }

    // ---- OBLIGATION 5 at the registry ------------------------------------------------------ //

    public function test_a_channel_that_is_not_ready_publishes_nothing(): void
    {
        $product = $this->makeProduct(self::STORE_A, 100.0);
        $channel = $this->makeChannel(self::STORE_A, ['is_ready' => false]);

        $this->catalogue()->setRule(self::STORE_A, $channel, $product, [
            'publication_state' => ChannelCatalogue::PUBLISHED,
        ]);

        $this->assertSame([], $this->catalogue()->publishableProductIds(self::STORE_A, $channel));
        $this->assertSame(
            ChannelCatalogue::WITHHELD,
            $this->catalogue()->publicationFor(self::STORE_A, $channel, $product),
            'a channel that is not ready published a product'
        );
    }

    public function test_a_disabled_channel_publishes_nothing_and_keeps_its_rules(): void
    {
        $product = $this->makeProduct(self::STORE_A, 100.0);
        $channel = $this->makeChannel(self::STORE_A);

        $this->catalogue()->setRule(self::STORE_A, $channel, $product, [
            'publication_state' => ChannelCatalogue::PUBLISHED,
            'price_override' => 85.5,
        ]);
        $this->assertSame([$product], $this->catalogue()->publishableProductIds(self::STORE_A, $channel));

        DB::table(ChannelCatalogue::CHANNELS)->where('id', $channel)->update(['is_enabled' => 0]);

        $this->assertSame([], $this->catalogue()->publishableProductIds(self::STORE_A, $channel));
        $this->assertNotNull(
            $this->catalogue()->ruleFor(self::STORE_A, $channel, $product),
            'disabling a channel destroyed the rules a merchant typed'
        );
    }

    // ---- PRODUCTION POSTURE and the vocabulary --------------------------------------------- //

    /**
     * THE PREMISE THAT MAKES THE MIGRATION SAFE. It is development-and-test only, so in production
     * neither table exists; every door must answer its empty answer rather than raise.
     */
    public function test_with_the_tables_absent_every_door_answers_its_empty_answer(): void
    {
        Schema::drop(ChannelCatalogue::RULES);
        Schema::drop(ChannelCatalogue::CHANNELS);

        $this->assertFalse($this->catalogue()->available());
        $this->assertNull($this->catalogue()->channelIdFor(self::STORE_A, 'anything'));
        $this->assertNull($this->catalogue()->registerChannel(self::STORE_A, ['code' => 'x', 'name' => 'x']));
        $this->assertSame(
            ChannelCatalogue::REFUSED_UNAVAILABLE,
            $this->catalogue()->setRule(self::STORE_A, 1, 1, ['price_override' => 1.0])
        );
        $this->assertNull($this->catalogue()->ruleFor(self::STORE_A, 1, 1));
        $this->assertSame(ChannelCatalogue::WITHHELD, $this->catalogue()->publicationFor(self::STORE_A, 1, 1));
        $this->assertFalse($this->catalogue()->isVisibleOn(self::STORE_A, 1, 1));
        $this->assertNull($this->catalogue()->priceFor(self::STORE_A, 1, 1));
        $this->assertSame([], $this->catalogue()->publishableProductIds(self::STORE_A, 1));
    }

    public function test_the_write_door_refuses_a_publication_state_outside_the_vocabulary(): void
    {
        $product = $this->makeProduct(self::STORE_A, 100.0);
        $channel = $this->makeChannel(self::STORE_A);

        $this->assertSame(
            ChannelCatalogue::REFUSED_UNKNOWN_PUBLICATION,
            $this->catalogue()->setRule(self::STORE_A, $channel, $product, [
                'publication_state' => 'live',
            ])
        );
        $this->assertSame(0, DB::table(ChannelCatalogue::RULES)->count());
    }

    /**
     * THE VOCABULARY IS READ, NOT RESTATED. CLAUDE.md's rule about a duplicated figure applies to
     * a duplicated LIST: *"a duplicated figure is only safe if something checks it"*.
     */
    public function test_the_publication_vocabulary_is_closed_and_the_default_is_in_it(): void
    {
        $this->assertContains(ChannelCatalogue::PUBLISHED, ChannelCatalogue::PUBLICATION_STATES);
        $this->assertContains(ChannelCatalogue::WITHHELD, ChannelCatalogue::PUBLICATION_STATES);
        $this->assertCount(2, ChannelCatalogue::PUBLICATION_STATES);

        $channel = $this->makeChannel(self::STORE_A);
        $stored = DB::table(ChannelCatalogue::CHANNELS)->where('id', $channel)->value('default_publication');
        $this->assertContains($stored, ChannelCatalogue::PUBLICATION_STATES);
    }

    /** One rule per (channel, product, variant), enforced by the schema and not by a read-modify-write. */
    public function test_the_target_is_unique_so_a_second_rule_updates_rather_than_duplicates(): void
    {
        $product = $this->makeProduct(self::STORE_A, 100.0);
        $channel = $this->makeChannel(self::STORE_A);

        $this->catalogue()->setRule(self::STORE_A, $channel, $product, ['price_override' => 10.0]);
        $this->catalogue()->setRule(self::STORE_A, $channel, $product, ['price_override' => 20.0]);

        $this->assertSame(1, DB::table(ChannelCatalogue::RULES)->count());
        $this->assertSame(20.0, $this->catalogue()->priceFor(self::STORE_A, $channel, $product));

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table(ChannelCatalogue::RULES)->insert([
            'store_id' => self::STORE_A, 'channel_id' => $channel, 'product_id' => $product,
            'variant_id' => 0, 'is_visible' => 1, 'publication_state' => ChannelCatalogue::WITHHELD,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * EVERY STATEMENT NAMES THE TENANT. This asks the question the `DB::`-keyed censuses only
     * COUNT, and it asks it of this file directly: `ChannelCatalogue` uses an injected
     * `ConnectionInterface` like its sibling `ChannelOrderConflicts`, so
     * `RawQueryTenancyInventoryTest` and `ServiceLayerRawQueryInventoryTest` — both keyed on the
     * literal `DB::` — do not see it, and nothing would otherwise ask.
     *
     * Comments are stripped with `token_get_all()`: CLAUDE.md records eight occasions when a census
     * was satisfied, or broken, by prose about the thing it measures, and this file's own header
     * contains the strings it searches for.
     */
    public function test_every_statement_in_the_catalogue_names_the_tenant(): void
    {
        $source = $this->sourceWithoutComments('app/Support/Channels/ChannelCatalogue.php');

        $statements = preg_split('/(?<=;)/', $source) ?: [];
        $unscoped = [];

        foreach ($statements as $statement) {
            if (! preg_match('/\$this->db->(table|select|insert|update|delete)\s*\(/', $statement)) {
                continue;
            }
            // `store_id` AS A WHOLE IDENTIFIER -- a PHP column name (`'store_id'`) or a SQL one
            // (`WHERE store_id = ?`), and NOT `channel_store_id`, whose preceding character is `_`.
            // A plain substring match would credit a channel-keyed statement with a tenant it has
            // not got.
            if (preg_match('/(?<![A-Za-z0-9_])store_id\b/', $statement) !== 1) {
                $unscoped[] = trim(preg_replace('/\s+/', ' ', $statement));
            }
        }

        $this->assertSame([], $unscoped, 'a statement in ChannelCatalogue names no tenant');
    }

    /**
     * NO STOREFRONT PRICE PATH REFERENCES THIS CLASS. The sibling behavioural control drives
     * `Product::ProductPrice()` itself; this one is the cheap standing ratchet that says a future
     * edit cannot quietly wire a per-channel override into what a shopper is charged.
     */
    public function test_no_storefront_price_path_reads_the_channel_catalogue(): void
    {
        $paths = [
            'app/Models/Product.php',
            'app/Models/Cart.php',
            'app/Http/Controllers/Api/ApiController.php',
            'app/Services/Commerce/PriceExplanation.php',
        ];

        foreach ($paths as $path) {
            $this->assertStringNotContainsString(
                'ChannelCatalogue',
                $this->sourceWithoutComments($path),
                $path . ' reads the per-channel catalogue on a price path: that reaches a shopper'
            );
        }
    }
}
