<?php

namespace App\Support\Channels;

use App\Services\ShopifyAdminApi;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Log;

/**
 * `P04-CH-01` OBLIGATION 2, THE OUTBOUND HALF — «مزامنة ثنائية محكومة», GOVERNED TWO-WAY SYNC.
 * =================================================================================================
 *
 * THE OWNER'S RULING IS THE DESIGN BRIEF, so it is quoted rather than paraphrased: *"Preserve ALL
 * applicable original section 04-G channel obligations. Do not reduce scope to only obligations 3
 * and 5. Complete central catalogue governance, per-channel visibility and pricing, supported
 * synchronization, conflict handling and external-order integration wherever originally approved.
 * Use existing integration architecture and provider capabilities. **Separate credential-dependent
 * verification from missing code.**"*
 *
 * This class is where that last sentence is enforced mechanically. Every refusal names its reason,
 * and three of the reasons are different KINDS of unfinished:
 *
 *   {@see REFUSED_NO_PROVIDER_WRITE}  code that does not exist. WooCommerce has no write client of
 *                                     any kind in this repository.
 *   {@see REFUSED_NO_CREDENTIAL}      code that exists and cannot be exercised here. Shopify's
 *                                     write client was added with this obligation; pushing to a
 *                                     real shop needs a token with `write_products`, which no
 *                                     environment in this project has.
 *   {@see REFUSED_PLATFORM_DOES_NOT_OWN_IT}  not unfinished at all — a governance decision that
 *                                     this channel's catalogue is the channel's.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * THE RULE: YOU MAY PUSH OUTWARD ONLY WHAT YOU OWN
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The mirror of {@see ChannelDataOwnership}'s inbound rule, and the limb a reader is most likely to
 * think is backwards. A channel declared the catalogue AUTHORITY owns its own price, so pushing
 * ours over it would be the same ungoverned overwrite in the other direction — which is the whole
 * of what «محكومة» (governed) rules out. So an unregistered channel, whose assumed authority is the
 * CHANNEL's (today's behaviour, see that class's header), is never pushed to either: nothing starts
 * publishing a merchant's catalogue outward because a registry row happens not to exist.
 *
 * Obligation 5 is a limb here too: a channel that is not `is_ready` is refused before anything is
 * dialled, which is «عزل التكاملات غير الجاهزة حتى لا توقف المتجر» at the outbound door.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT IS DELIBERATELY NOT HERE, EACH FOR A STATED REASON
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 *   - **NO CALLER.** Nothing in the product calls {@see push()}: no route, no command, no listener.
 *     A merchant-facing "publish to channel" surface belongs to a UI phase, and a scheduled pusher
 *     changes what a third party's catalogue says on its own timetable, which is the owner's
 *     (`J292`). This is the engine Phase 04's own deliverable asks for («محركات تشغيل تجاري
 *     متكاملة مع اختبارات … وتكامل القنوات» — engines WITH TESTS, including channel integration).
 *   - **NO RETRY, NO QUEUE, NO IDEMPOTENCY KEY.** A retried write to a third party's catalogue can
 *     duplicate a product. One attempt, reported (`J291`).
 *   - **NO STOCK PUSH.** The payload carries the price and the publication state only. Pushing
 *     stock outward makes this platform's figure authoritative on a channel that is also selling,
 *     which is an oversell decision and reserved.
 *   - **NO DELETE.** Withdrawing a product from a channel is expressible as a publication state and
 *     is not a destructive provider call made from here.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * TENANCY AND THE CREDENTIAL
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * Every statement names `store_id`, including the credential read: a store may only ever push with
 * its OWN Shopify token. `settings` is written per store and
 * `ChannelOutboundSyncTest::test_the_credential_is_read_only_from_the_pushing_stores_own_settings`
 * drives another store's token being present and this store's push still being refused — because
 * "the token exists somewhere" and "this store has a token" are different questions, and CLAUDE.md
 * records four defects from predicates that compared the caller's own two values.
 *
 * The token is read and handed to the transport and is **never logged**: {@see push()}'s log lines
 * carry the store, the channel and the outcome. The `missing` field names WHAT is absent — *"a
 * `shopify_access_token` setting for this store, with the `write_products` scope"* — and never a
 * value, so a refusal can be shown to a merchant.
 *
 * **NO PERMISSION CHECK HERE EITHER, AND A FUTURE DOOR MUST SUPPLY ONE.** Everything below is an
 * ownership and readiness question. Whether a given principal may make a merchant's catalogue leave
 * the platform is a permission question, and the handler that eventually calls {@see push()} owns
 * it — with the OPERATOR LIMB FIRST, since `isAbleTo()` alone refuses the platform operator.
 */
final class ChannelOutboundSync
{
    public const PUSHED = 'pushed';

    public const REFUSED_UNAVAILABLE = 'refused_unavailable';

    public const REFUSED_UNREGISTERED_CHANNEL = 'refused_unregistered_channel';

    public const REFUSED_CHANNEL_NOT_READY = 'refused_channel_not_ready';

    public const REFUSED_NOT_PUBLISHED = 'refused_not_published';

    public const REFUSED_PLATFORM_DOES_NOT_OWN_IT = 'refused_platform_does_not_own_it';

    public const REFUSED_NO_PROVIDER_WRITE = 'refused_no_provider_write_capability';

    public const REFUSED_NO_CREDENTIAL = 'refused_no_verified_credential';

    public const REFUSED_PROVIDER_CALL_FAILED = 'refused_provider_call_failed';

    /**
     * The outward WRITE capability each channel's client actually has — measured from the client
     * code, not assumed from the provider's documentation.
     *
     * `null` means no write client exists in this repository. That is a statement about THIS
     * codebase: WooCommerce's REST API has a products endpoint, and the vendored SDK used for
     * reads is driven through `Automattic\WooCommerce` facades that no host code writes with.
     *
     * Zid is listed and is not reachable from here: `App\Services\Zid::store()` returns a general
     * `Http` client that CAN post — `ZidOAuthController::callback()` already POSTs webhook
     * subscriptions with it — but a Zid store is keyed by ZID's own identifier with no column
     * tying it to a tenant (`ChannelOrderConflicts`'s header; P1-SEC-18 F7), so a per-store push
     * cannot be authorised. Recorded here so the next reader does not conclude the capability is
     * absent when what is absent is the tenant column.
     *
     * @var array<string, string|null>
     */
    public const PROVIDER_WRITE_CAPABILITY = [
        'shopify' => 'App\Services\ShopifyAdminApi::write()',
        'woocommerce' => null,
        'zid' => 'App\Services\Zid::store() — a general Http client that can POST; blocked by the missing tenant column',
    ];

    /**
     * What a Shopify push needs that this project does not have. Named in the refusal so the
     * dependency is readable at the door.
     */
    private const SHOPIFY_CREDENTIAL = 'a `shopify_access_token` setting for this store, with the '
        . '`write_products` scope, plus `shopify_store_url`';

    public function __construct(private readonly ConnectionInterface $db)
    {
    }

    /**
     * Decide, without dialling anything.
     *
     * Separate from {@see push()} so a caller — or a test — can ask what would happen, and so the
     * refusals are provably reached before any transport is consulted.
     *
     * @return array{outcome: string, missing: string, price: float|null}
     */
    public function decide(int $storeId, string $channelCode, int $productId): array
    {
        $catalogue = new ChannelCatalogue($this->db);

        if (! $catalogue->available()) {
            return $this->answer(self::REFUSED_UNAVAILABLE, 'the sales-channel registry is not installed');
        }

        $channelId = $catalogue->channelIdFor($storeId, $channelCode);

        if ($channelId === null) {
            return $this->answer(
                self::REFUSED_UNREGISTERED_CHANNEL,
                'this store has no channel with the code ' . trim($channelCode)
            );
        }

        $row = $this->db->table(ChannelCatalogue::CHANNELS)
            ->where('store_id', $storeId)
            ->where('id', $channelId)
            ->first();

        if (! $row || ! (bool) $row->is_enabled || ! (bool) $row->is_ready) {
            // Obligation 5 at this door: an integration nobody has recorded as working does not
            // get to act on a merchant's catalogue.
            return $this->answer(
                self::REFUSED_CHANNEL_NOT_READY,
                'the channel is disabled or has not been recorded as ready'
            );
        }

        if ($catalogue->publicationFor($storeId, $channelId, $productId) !== ChannelCatalogue::PUBLISHED) {
            // Obligation 1's asymmetry reaches outward here: the central catalogue, the channel's
            // own rule and this store's ownership of the product all have to agree.
            return $this->answer(
                self::REFUSED_NOT_PUBLISHED,
                'the product is not published to this channel, or is not this store\'s'
            );
        }

        $ownership = new ChannelDataOwnership($this->db);

        if ($ownership->authorityFor($storeId, $channelCode) !== ChannelDataOwnership::PLATFORM) {
            return $this->answer(
                self::REFUSED_PLATFORM_DOES_NOT_OWN_IT,
                'this channel is the catalogue authority, so its own price stands'
            );
        }

        $capability = self::PROVIDER_WRITE_CAPABILITY[trim($channelCode)] ?? null;

        if ($capability === null) {
            return $this->answer(
                self::REFUSED_NO_PROVIDER_WRITE,
                'no outward write client exists for ' . trim($channelCode) . ' in this repository'
            );
        }

        if (trim($channelCode) !== 'shopify') {
            // Listed as capable and not reachable per store -- Zid. The reason is in
            // PROVIDER_WRITE_CAPABILITY and is a missing column, not a missing credential.
            return $this->answer(
                self::REFUSED_NO_PROVIDER_WRITE,
                'the ' . trim($channelCode) . ' client can write and cannot be authorised per store: '
                . (string) self::PROVIDER_WRITE_CAPABILITY[trim($channelCode)]
            );
        }

        [$shop, $token] = $this->shopifyCredential($storeId);

        if ($shop === null || $token === null) {
            return $this->answer(self::REFUSED_NO_CREDENTIAL, self::SHOPIFY_CREDENTIAL);
        }

        $price = $catalogue->priceFor($storeId, $channelId, $productId);

        if ($price === null) {
            // Unreachable through publicationFor() above, which already required this store to own
            // the product. Kept because a null price must never be sent as a number.
            return $this->answer(self::REFUSED_NOT_PUBLISHED, 'no price could be resolved for this product');
        }

        return ['outcome' => self::PUSHED, 'missing' => '', 'price' => $price];
    }

    /**
     * Push, if {@see decide()} allows it.
     *
     * @param  callable|null  $transport  `fn(?string $shop, string $path, ?string $token, string $method, array $body)`,
     *                                    defaulting to the real client. Injectable so the governance
     *                                    above can be driven deterministically; the DEFAULT being
     *                                    real is asserted separately, from source, because a fake
     *                                    transport cannot establish it.
     * @return array{outcome: string, missing: string, price: float|null}
     */
    public function push(int $storeId, string $channelCode, int $productId, ?callable $transport = null): array
    {
        $decision = $this->decide($storeId, $channelCode, $productId);

        if ($decision['outcome'] !== self::PUSHED) {
            Log::warning('a channel push was refused before anything was sent', [
                'store_id' => $storeId,
                'channel' => trim($channelCode),
                'product_id' => $productId,
                'outcome' => $decision['outcome'],
                'missing' => $decision['missing'],
            ]);

            return $decision;
        }

        [$shop, $token] = $this->shopifyCredential($storeId);

        $send = $transport ?? static fn (?string $s, string $p, ?string $t, string $m, array $b) => ShopifyAdminApi::write($s, $p, $t, $m, $b);

        $externalId = $this->externalIdFor($storeId, $productId);

        if ($externalId === null) {
            return $this->answer(
                self::REFUSED_NOT_PUBLISHED,
                'this product has no Shopify mapping, so there is nothing to update outward'
            );
        }

        $answer = $send(
            $shop,
            'admin/api/2023-07/products/' . $externalId . '.json',
            $token,
            'PUT',
            ['product' => ['id' => $externalId, 'price' => $decision['price']]]
        );

        if ($answer === false) {
            Log::warning('a channel push reached the provider and failed', [
                'store_id' => $storeId,
                'channel' => trim($channelCode),
                'product_id' => $productId,
            ]);

            return $this->answer(self::REFUSED_PROVIDER_CALL_FAILED, 'the provider did not accept the write');
        }

        return $decision;
    }

    /**
     * This store's Shopify shop name and token, or nulls.
     *
     * READ WITH A `store_id` PREDICATE, which is the whole of this method's reason for existing
     * rather than a call to the generic settings helper: "a token exists somewhere" and "this store
     * has a token" are different questions, and the second is the only safe one. An empty string
     * counts as absent — a settings row written and then cleared is not a credential.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private function shopifyCredential(int $storeId): array
    {
        if (! $this->db->getSchemaBuilder()->hasTable('settings')) {
            return [null, null];
        }

        $rows = $this->db->table('settings')
            ->where('store_id', $storeId)
            ->whereIn('name', ['shopify_store_url', 'shopify_access_token'])
            ->pluck('value', 'name');

        $shop = trim((string) ($rows['shopify_store_url'] ?? ''));
        $token = trim((string) ($rows['shopify_access_token'] ?? ''));

        return [$shop === '' ? null : $shop, $token === '' ? null : $token];
    }

    /**
     * The Shopify id this store's product is mapped to, or null.
     *
     * `shopify_conections` is the mapping table the import layer already uses, and
     * `ImportMappingOwnership` exists because a mapping may name a row the caller's store does not
     * own. The predicate here is the store's, and `original_id` is the local product.
     */
    private function externalIdFor(int $storeId, int $productId): ?string
    {
        if (! $this->db->getSchemaBuilder()->hasTable('shopify_conections')) {
            return null;
        }

        $id = $this->db->table('shopify_conections')
            ->where('store_id', $storeId)
            ->where('module', 'product')
            ->where('original_id', $productId)
            ->value('shopify_id');

        return $id === null ? null : (string) $id;
    }

    /**
     * @return array{outcome: string, missing: string, price: float|null}
     */
    private function answer(string $outcome, string $missing): array
    {
        return ['outcome' => $outcome, 'missing' => $missing, 'price' => null];
    }
}
