<?php

namespace Tests\Unit\Commerce;

use App\Models\Product;
use App\Support\Channels\ChannelCatalogue;
use App\Support\Channels\ChannelDataOwnership;
use App\Support\Channels\ChannelOutboundSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `P04-CH-01` OBLIGATION 2, THE OUTBOUND HALF — and where the credential dependency actually sits.
 * =================================================================================================
 *
 * The owner's ruling, verbatim: *"Use existing integration architecture and provider capabilities.
 * **Separate credential-dependent verification from missing code.**"* This file is where that
 * separation is made measurable, so the report cannot blur the two:
 *
 *   MISSING CODE, NOW WRITTEN      the governed push door below, and `ShopifyAdminApi::write()`,
 *                                  which did not exist: the client set `CURLOPT_CUSTOMREQUEST =>
 *                                  'GET'` and offered no `post`/`put` at all, which is what
 *                                  `P04-CH-01`'s row measured.
 *   CREDENTIAL-DEPENDENT           the provider's ANSWER. Pushing a price to a real Shopify shop
 *                                  needs a token with `write_products`, and no such token exists in
 *                                  this repository or this container. The door therefore refuses
 *                                  with `refused_no_verified_credential` and names what is missing.
 *   STILL MISSING CODE, DECLARED   WooCommerce has no write client of any kind. The door refuses it
 *                                  with `refused_no_provider_write_capability`, which is a
 *                                  different answer from the credential one on purpose.
 *
 * -------------------------------------------------------------------------------------------------
 * THE TRANSPORT IS INJECTABLE, AND THAT IS NOT A WAY OF AVOIDING THE REAL CLIENT
 * -------------------------------------------------------------------------------------------------
 *
 * Every line of the door is driven here with a fake transport that RECORDS what it was handed, so
 * the governance is exercised end to end and deterministically. A test that dialled
 * `*.myshopify.com` would depend on DNS and on a token, which is the environment-dependent harness
 * CLAUDE.md records failing in both directions — *"a harness can be date-dependent, and the
 * required run then reads as a money regression"* is the same lesson one axis over.
 *
 * What a fake transport cannot prove is that the DEFAULT is the real client, so that is asserted
 * separately and from source: `test_the_default_transport_is_the_real_shopify_client`. The pair is
 * the evidence; either alone is not.
 *
 * -------------------------------------------------------------------------------------------------
 * THE RULE FOR PUSHING IS THE MIRROR OF THE RULE FOR RECEIVING
 * -------------------------------------------------------------------------------------------------
 *
 * You may push outward only what you OWN. A channel declared the catalogue authority owns its own
 * price, so pushing ours over it would be the same ungoverned overwrite in the other direction —
 * the thing §04-G's «محكومة» (governed) forbids. `refused_platform_does_not_own_it` is that limb,
 * and it is the one a reader is most likely to think is backwards, which is why it has its own case.
 */
final class ChannelOutboundSyncTest extends TestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const STORE_A = 31;

    private const STORE_B = 32;

    /** @var array<int, array{shop: ?string, path: string, token: ?string, method: string, body: array}> */
    private array $sent = [];

    private function sync(): ChannelOutboundSync
    {
        return new ChannelOutboundSync(DB::connection());
    }

    private function transport(bool $succeeds = true): callable
    {
        return function (?string $shop, string $path, ?string $token, string $method, array $body) use ($succeeds) {
            $this->sent[] = compact('shop', 'path', 'token', 'method', 'body');

            return $succeeds ? '{"product":{"id":1}}' : false;
        };
    }

    private function product(int $storeId, float $price = 100.0): int
    {
        return (int) Product::forceCreate([
            'name' => 'Outbound fixture', 'slug' => 'out-' . uniqid(),
            'price' => $price, 'sale_price' => 0, 'status' => 1,
            'product_stock' => 4, 'track_stock' => 0, 'variant_product' => 0,
            'store_id' => $storeId, 'created_by' => 1,
        ])->id;
    }

    private function readyShopifyChannel(int $storeId, string $authority = ChannelDataOwnership::PLATFORM): int
    {
        $catalogue = new ChannelCatalogue(DB::connection());

        $id = (int) $catalogue->registerChannel($storeId, [
            'code' => 'shopify', 'name' => 'Shopify', 'is_ready' => true,
        ]);
        $catalogue->setCatalogueAuthority($storeId, $id, $authority);

        return $id;
    }

    private function credential(int $storeId): void
    {
        foreach (['shopify_store_url' => 'mystore', 'shopify_access_token' => 'shpat_fixture'] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value, 'created_by' => 1,
                'store_id' => $storeId, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /**
     * THE SHOPIFY MAPPING, which is what makes an outward UPDATE possible at all. A product nobody
     * has imported has no Shopify id, so there is nothing to PUT -- and the door says so rather
     * than inventing a create.
     */
    private function mapping(int $storeId, int $productId, int $shopifyId = 7001): void
    {
        DB::table('shopify_conections')->insert([
            'store_id' => $storeId, 'module' => 'product',
            'shopify_id' => $shopifyId, 'original_id' => $productId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function publish(int $storeId, int $channelId, int $productId, ?float $override = null): void
    {
        $attributes = ['publication_state' => ChannelCatalogue::PUBLISHED];

        if ($override !== null) {
            $attributes['price_override'] = $override;
        }

        $catalogue = new ChannelCatalogue(DB::connection());

        $this->assertSame(
            ChannelCatalogue::SAVED,
            $catalogue->setRule($storeId, $channelId, $productId, $attributes)
        );
    }

    // ---- THE ONE PATH THAT REACHES A PROVIDER ---------------------------------------------- //

    public function test_a_governed_published_product_with_a_credential_is_pushed_at_its_channel_price(): void
    {
        $product = $this->product(self::STORE_A, 100.0);
        $channel = $this->readyShopifyChannel(self::STORE_A);
        $this->publish(self::STORE_A, $channel, $product, 85.5);
        $this->credential(self::STORE_A);
        $this->mapping(self::STORE_A, $product);

        $result = $this->sync()->push(self::STORE_A, 'shopify', $product, $this->transport());

        $this->assertSame(ChannelOutboundSync::PUSHED, $result['outcome'], json_encode($result));
        $this->assertCount(1, $this->sent);
        $this->assertSame('mystore', $this->sent[0]['shop']);
        $this->assertSame('shpat_fixture', $this->sent[0]['token']);
        $this->assertSame('PUT', $this->sent[0]['method']);

        // THE CHANNEL PRICE, not the central one. This is the only place a per-channel price
        // leaves the platform, which is why obligation 1's override has a door at all.
        $this->assertSame(85.5, $this->sent[0]['body']['product']['price']);
    }

    public function test_a_published_product_with_no_override_is_pushed_at_the_central_price(): void
    {
        $product = $this->product(self::STORE_A, 100.0);
        $channel = $this->readyShopifyChannel(self::STORE_A);
        $this->publish(self::STORE_A, $channel, $product);
        $this->credential(self::STORE_A);
        $this->mapping(self::STORE_A, $product);

        $this->assertSame(
            ChannelOutboundSync::PUSHED,
            $this->sync()->push(self::STORE_A, 'shopify', $product, $this->transport())['outcome']
        );
        $this->assertSame(100.0, $this->sent[0]['body']['product']['price']);
    }

    public function test_a_provider_that_answers_false_is_reported_and_not_claimed_as_a_push(): void
    {
        $product = $this->product(self::STORE_A);
        $channel = $this->readyShopifyChannel(self::STORE_A);
        $this->publish(self::STORE_A, $channel, $product);
        $this->credential(self::STORE_A);
        $this->mapping(self::STORE_A, $product);

        $result = $this->sync()->push(self::STORE_A, 'shopify', $product, $this->transport(succeeds: false));

        $this->assertSame(ChannelOutboundSync::REFUSED_PROVIDER_CALL_FAILED, $result['outcome']);
        $this->assertCount(1, $this->sent, 'the call was not attempted at all');
    }

    // ---- EVERY REFUSAL, AND NOT ONE OF THEM DIALS ------------------------------------------ //

    public function test_an_unregistered_channel_is_refused_before_anything_is_dialled(): void
    {
        $product = $this->product(self::STORE_A);
        $this->credential(self::STORE_A);

        $result = $this->sync()->push(self::STORE_A, 'shopify', $product, $this->transport());

        $this->assertSame(ChannelOutboundSync::REFUSED_UNREGISTERED_CHANNEL, $result['outcome']);
        $this->assertSame([], $this->sent);
    }

    public function test_a_channel_that_is_not_ready_is_refused(): void
    {
        $product = $this->product(self::STORE_A);
        $catalogue = new ChannelCatalogue(DB::connection());
        $channel = (int) $catalogue->registerChannel(self::STORE_A, [
            'code' => 'shopify', 'name' => 'Shopify', 'is_ready' => false,
        ]);
        $catalogue->setRule(self::STORE_A, $channel, $product, [
            'publication_state' => ChannelCatalogue::PUBLISHED,
        ]);
        $this->credential(self::STORE_A);

        $result = $this->sync()->push(self::STORE_A, 'shopify', $product, $this->transport());

        $this->assertSame(ChannelOutboundSync::REFUSED_CHANNEL_NOT_READY, $result['outcome']);
        $this->assertSame([], $this->sent);
    }

    public function test_a_product_the_channel_does_not_publish_is_refused(): void
    {
        $product = $this->product(self::STORE_A);
        $this->readyShopifyChannel(self::STORE_A);
        $this->credential(self::STORE_A);

        $result = $this->sync()->push(self::STORE_A, 'shopify', $product, $this->transport());

        $this->assertSame(ChannelOutboundSync::REFUSED_NOT_PUBLISHED, $result['outcome']);
        $this->assertSame([], $this->sent);
    }

    /**
     * THE LIMB A READER THINKS IS BACKWARDS. A channel declared the catalogue AUTHORITY owns its
     * own price, so pushing ours over it is the ungoverned overwrite «محكومة» forbids — in the
     * other direction.
     */
    public function test_a_channel_that_owns_the_catalogue_is_not_pushed_to(): void
    {
        $product = $this->product(self::STORE_A);
        $channel = $this->readyShopifyChannel(self::STORE_A, ChannelDataOwnership::CHANNEL);
        $this->publish(self::STORE_A, $channel, $product, 85.5);
        $this->credential(self::STORE_A);

        $result = $this->sync()->push(self::STORE_A, 'shopify', $product, $this->transport());

        $this->assertSame(ChannelOutboundSync::REFUSED_PLATFORM_DOES_NOT_OWN_IT, $result['outcome']);
        $this->assertSame([], $this->sent);
    }

    public function test_a_store_with_no_stored_credential_is_refused_and_the_refusal_names_it(): void
    {
        $product = $this->product(self::STORE_A);
        $channel = $this->readyShopifyChannel(self::STORE_A);
        $this->publish(self::STORE_A, $channel, $product);

        $result = $this->sync()->push(self::STORE_A, 'shopify', $product, $this->transport());

        $this->assertSame(ChannelOutboundSync::REFUSED_NO_CREDENTIAL, $result['outcome']);
        $this->assertStringContainsString('shopify_access_token', $result['missing']);
        $this->assertStringContainsString('write_products', $result['missing']);
        $this->assertSame([], $this->sent);
    }

    /**
     * WOOCOMMERCE IS A DIFFERENT ANSWER FROM SHOPIFY'S, ON PURPOSE. Shopify's refusal is about a
     * credential; WooCommerce's is about code that does not exist. Collapsing the two would be
     * exactly the blur the owner's ruling forbids.
     */
    public function test_woocommerce_is_refused_for_a_missing_write_client_not_a_missing_credential(): void
    {
        $product = $this->product(self::STORE_A);
        $catalogue = new ChannelCatalogue(DB::connection());
        $channel = (int) $catalogue->registerChannel(self::STORE_A, [
            'code' => 'woocommerce', 'name' => 'Woo', 'is_ready' => true,
        ]);
        $this->publish(self::STORE_A, $channel, $product);

        $result = $this->sync()->push(self::STORE_A, 'woocommerce', $product, $this->transport());

        $this->assertSame(ChannelOutboundSync::REFUSED_NO_PROVIDER_WRITE, $result['outcome']);
        $this->assertStringContainsString('woocommerce', $result['missing']);
        $this->assertSame([], $this->sent);
        $this->assertNull(ChannelOutboundSync::PROVIDER_WRITE_CAPABILITY['woocommerce']);
    }

    /**
     * A PRODUCT WITH NO SHOPIFY MAPPING IS NOT PUSHED, and the door does not invent a create.
     * `decide()` passes -- the governance is satisfied -- and the push stops at the mapping, which
     * is why the outcome is asserted on `push()` and the permission separately on `decide()`.
     */
    public function test_a_product_with_no_shopify_mapping_is_not_pushed(): void
    {
        $product = $this->product(self::STORE_A);
        $channel = $this->readyShopifyChannel(self::STORE_A);
        $this->publish(self::STORE_A, $channel, $product);
        $this->credential(self::STORE_A);

        $this->assertSame(
            ChannelOutboundSync::PUSHED,
            $this->sync()->decide(self::STORE_A, 'shopify', $product)['outcome'],
            'the governance refused, so this case is not measuring the mapping at all'
        );

        $result = $this->sync()->push(self::STORE_A, 'shopify', $product, $this->transport());

        $this->assertSame(ChannelOutboundSync::REFUSED_NOT_PUBLISHED, $result['outcome']);
        $this->assertStringContainsString('mapping', $result['missing']);
        $this->assertSame([], $this->sent);
    }

    /** Another store's mapping for the same product is not this store's mapping. */
    public function test_the_mapping_is_read_only_from_the_pushing_stores_own_rows(): void
    {
        $product = $this->product(self::STORE_A);
        $channel = $this->readyShopifyChannel(self::STORE_A);
        $this->publish(self::STORE_A, $channel, $product);
        $this->credential(self::STORE_A);
        $this->mapping(self::STORE_B, $product);

        $result = $this->sync()->push(self::STORE_A, 'shopify', $product, $this->transport());

        $this->assertSame(ChannelOutboundSync::REFUSED_NOT_PUBLISHED, $result['outcome']);
        $this->assertSame([], $this->sent);
    }

    // ---- TENANCY ---------------------------------------------------------------------------- //

    public function test_another_stores_product_is_never_pushed_on_this_stores_channel(): void
    {
        $foreign = $this->product(self::STORE_B);
        $channel = $this->readyShopifyChannel(self::STORE_A);
        $this->credential(self::STORE_A);

        // Store A's channel, store B's product: the publication read is scoped, so it is not
        // published and the push is refused before the credential is even looked for.
        $result = $this->sync()->push(self::STORE_A, 'shopify', $foreign, $this->transport());

        $this->assertSame(ChannelOutboundSync::REFUSED_NOT_PUBLISHED, $result['outcome']);
        $this->assertSame([], $this->sent);
    }

    public function test_the_credential_is_read_only_from_the_pushing_stores_own_settings(): void
    {
        $product = $this->product(self::STORE_A);
        $channel = $this->readyShopifyChannel(self::STORE_A);
        $this->publish(self::STORE_A, $channel, $product);

        // Another store's Shopify token must not be used to push this store's catalogue.
        $this->credential(self::STORE_B);

        $result = $this->sync()->push(self::STORE_A, 'shopify', $product, $this->transport());

        $this->assertSame(ChannelOutboundSync::REFUSED_NO_CREDENTIAL, $result['outcome']);
        $this->assertSame([], $this->sent);
    }

    // ---- PRODUCTION POSTURE AND THE DEFAULT TRANSPORT -------------------------------------- //

    public function test_with_the_registry_absent_nothing_is_pushed(): void
    {
        $product = $this->product(self::STORE_A);
        $this->credential(self::STORE_A);

        Schema::drop(ChannelCatalogue::RULES);
        Schema::drop(ChannelCatalogue::CHANNELS);

        $result = $this->sync()->push(self::STORE_A, 'shopify', $product, $this->transport());

        $this->assertSame(ChannelOutboundSync::REFUSED_UNAVAILABLE, $result['outcome']);
        $this->assertSame([], $this->sent);
    }

    /**
     * THE FAKE TRANSPORT PROVES THE GOVERNANCE; THIS PROVES THE DEFAULT IS REAL. Without it the
     * whole file could be green against a door that dials nothing in production.
     */
    public function test_the_default_transport_is_the_real_shopify_client(): void
    {
        $source = $this->sourceWithoutComments('app/Support/Channels/ChannelOutboundSync.php');

        $this->assertStringContainsString('ShopifyAdminApi::write', $source,
            'the push door no longer names the real Shopify client, so nothing it does reaches a provider');

        $this->assertTrue(
            method_exists(\App\Services\ShopifyAdminApi::class, 'write'),
            'ShopifyAdminApi::write() is gone: the outbound capability this obligation added'
        );
    }

    /**
     * The write client refuses a verb it does not make, before any byte leaves.
     *
     * **ASSERTED ON THE REASON, NOT ON `false`, and the first form of this test was the wrong one.**
     * `write()` answers `false` for several reasons — an unusable shop label, an address
     * `SafeRemoteFetch` refuses, a transport failure — so with the method check REMOVED this case
     * would still have gone green: the call would have reached a DNS lookup for
     * `mystore.myshopify.com`, failed, and returned `false`. That is CLAUDE.md's rule exactly:
     * *"key a refusal assertion on the REASON"*, because two `false`s can be opposite facts. The
     * log line is the reason, so the log is what is asserted.
     */
    public function test_the_shopify_client_refuses_a_method_it_does_not_make(): void
    {
        \Illuminate\Support\Facades\Log::shouldReceive('warning')
            ->once()
            ->withArgs(fn (string $message, array $context = []): bool => $message
                === 'a Shopify Admin API write used a method this client does not make'
                && ($context['method'] ?? null) === 'DELETE');

        $this->assertFalse(
            \App\Services\ShopifyAdminApi::write('mystore', 'admin/api/2023-07/products/1.json', 'tok', 'DELETE', [])
        );
    }

    /**
     * EVERY STATEMENT IN THE WHOLE `app/Support/Channels` NAMESPACE NAMES THE TENANT — WITH ONE
     * DECLARED EXCEPTION, AND THE EXCEPTION IS THE POINT.
     *
     * The namespace's classes use an injected `ConnectionInterface`, like `ChannelOrderConflicts`
     * did before them, so `RawQueryTenancyInventoryTest` and `ServiceLayerRawQueryInventoryTest` —
     * both keyed on the literal `DB::` — never see them and nothing would otherwise ask the
     * question those censuses exist for. A count that moves is weaker evidence than an assertion
     * that reads every statement, so this reads every statement.
     *
     * **THE EXCEPTION IS DECLARED, NOT DISCOVERED.** `ChannelOrderConflicts` has no tenant
     * predicate and cannot have one: `zid_orders.store_id` is ZID's own identifier and `zid_stores`
     * links it to a Delivery Syria account rather than a tenant, so there is no column to write one
     * against — which is why any surface over it must be operator-only (P1-SEC-18 F7). Listing it
     * here keeps that a stated fact rather than an omission, and a SECOND unscoped file in this
     * namespace fails instead of joining it silently.
     */
    public function test_every_statement_in_the_channels_namespace_names_the_tenant(): void
    {
        $declaredExceptions = ['ChannelOrderConflicts.php'];

        /*
         * THE CHANNEL-KEYED FILE, with its own rule rather than an exemption.
         *
         * `ExternalOrderImport`'s operator-level reads are keyed on the CHANNEL's own identifiers,
         * because for the one channel that imports orders today no column ties a channel store to a
         * tenant. Its merchant-scoped reader names `store_id` and is subject to the normal rule;
         * the channel-keyed statements must name all three key columns, so a statement that names
         * neither a tenant nor the full channel key still fails.
         *
         * **AND THE SUBSTRING TRAP IS THE REASON THIS IS SPELLED OUT.** `channel_store_id` contains
         * `store_id`, so a census asking `str_contains($statement, 'store_id')` would have passed
         * every statement in that file for the wrong reason -- CLAUDE.md's census trap in its
         * cheapest form. The match below requires the QUOTED column name.
         */
        $channelKeyed = [
            'ExternalOrderImport.php' => ['channel_code', 'channel_store_id', 'external_order_id'],
        ];

        $files = glob(base_path('app/Support/Channels/*.php')) ?: [];
        $this->assertGreaterThanOrEqual(5, count($files),
            'the channels namespace is not where this expects it: the census is vacuous');

        $unscoped = [];

        foreach ($files as $file) {
            if (in_array(basename($file), $declaredExceptions, true)) {
                continue;
            }

            $source = $this->sourceWithoutComments('app/Support/Channels/' . basename($file));

            foreach (preg_split('/(?<=;)/', $source) ?: [] as $statement) {
                if (! preg_match('/\$this->db->(table|select|insert|update|delete)\s*\(/', $statement)) {
                    continue;
                }

                /*
                 * `store_id` AS A WHOLE IDENTIFIER, matching both a PHP column name (`'store_id'`)
                 * and a SQL one (`WHERE store_id = ?`) and NOT `channel_store_id`, whose preceding
                 * character is `_`. A plain `str_contains` would have passed every channel-keyed
                 * statement in `ExternalOrderImport` for the wrong reason, which is CLAUDE.md's
                 * census trap in its cheapest form -- caught here by the file being added, not by
                 * anybody reading it.
                 */
                if (preg_match('/(?<![A-Za-z0-9_])store_id\b/', $statement) === 1) {
                    continue;
                }

                $key = $channelKeyed[basename($file)] ?? null;

                if ($key !== null) {
                    $namesWholeKey = true;

                    foreach ($key as $column) {
                        $namesWholeKey = $namesWholeKey && str_contains($statement, "'" . $column . "'");
                    }

                    if ($namesWholeKey) {
                        continue;
                    }
                }

                $unscoped[] = basename($file) . ': ' . trim((string) preg_replace('/\s+/', ' ', $statement));
            }
        }

        $this->assertSame([], $unscoped,
            'a statement in app/Support/Channels names no tenant. Product and Category are not in '
            . 'scoped_models, so no global scope supplies one, and null_tenant => open adds nothing '
            . 'when no tenant resolves.');
    }

    /** The declared exception really is the only unscoped file, measured rather than assumed. */
    public function test_premise_the_declared_exception_is_really_unscoped(): void
    {
        $source = $this->sourceWithoutComments('app/Support/Channels/ChannelOrderConflicts.php');

        $this->assertStringNotContainsString("where('store_id'", $source,
            'ChannelOrderConflicts has gained a tenant predicate: it should leave the exception list, '
            . 'and a merchant surface over it may become possible -- read its header first.');
    }

    /** Every outcome is a distinct string, so a caller keying on one cannot match another. */
    public function test_the_outcomes_are_distinct(): void
    {
        $outcomes = [
            ChannelOutboundSync::PUSHED,
            ChannelOutboundSync::REFUSED_UNAVAILABLE,
            ChannelOutboundSync::REFUSED_UNREGISTERED_CHANNEL,
            ChannelOutboundSync::REFUSED_CHANNEL_NOT_READY,
            ChannelOutboundSync::REFUSED_NOT_PUBLISHED,
            ChannelOutboundSync::REFUSED_PLATFORM_DOES_NOT_OWN_IT,
            ChannelOutboundSync::REFUSED_NO_PROVIDER_WRITE,
            ChannelOutboundSync::REFUSED_NO_CREDENTIAL,
            ChannelOutboundSync::REFUSED_PROVIDER_CALL_FAILED,
        ];

        $this->assertSame($outcomes, array_values(array_unique($outcomes)));
    }
}
