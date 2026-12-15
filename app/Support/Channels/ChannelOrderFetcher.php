<?php

namespace App\Support\Channels;

use App\Services\ShopifyAdminApi;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Log;

/**
 * `P04-CH-01` OBLIGATION 4, THE INBOUND HALF — ASKING A CHANNEL WHAT ORDERS IT HAS.
 * =================================================================================================
 *
 * {@see ChannelOrderImporter} turns a payload into an order. This asks the channel for the payloads,
 * and it is the ONLY place in the channel feature that makes an outbound call for orders.
 *
 * **SPLIT FROM THE IMPORTER ON PURPOSE, AND THE REASON IS TESTABILITY RATHER THAN TIDINESS.** The
 * importer holds every tenant, matching and money decision and must be drivable with no transport at
 * all; this holds the one call that leaves the machine. So the whole of obligation 4's logic is
 * exercised without a network, and what is left here is small enough to read.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * WHO TRIGGERS IT: THE MERCHANT, FROM THEIR OWN SCREEN
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `J292` asked who triggers a sync and the outbound half answered *the merchant, from their own
 * channel screen; no scheduler and no queue job*. The same answer holds here, for the same two
 * reasons and one more:
 *
 *   A merchant pressing a button has decided to do it, which is the honest default for a feature
 *   whose provider answer nobody in this project can verify against a live credential.
 *   A scheduler would run it for every store on an interval, so a provider outage becomes a
 *   platform-wide load pattern nobody chose.
 *   **AND AN IMPORT WRITES ORDERS AND MOVES STOCK**, which is a stronger reason than the outbound
 *   push had: an unattended path that creates commercial records is one whose first bad day is
 *   discovered in the stock figures.
 *
 * The capability is a method on a service, so a scheduled caller is a later decision and not a
 * rewrite — `ChannelSyncRunner` made the same shape available for the outbound direction.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * THE TRANSPORT IS INJECTABLE, AND THE DEFAULT IS REAL
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `$transport` defaults to `ShopifyAdminApi::get()`, exactly as `ChannelOutboundSync::push()` does.
 * That default is asserted FROM SOURCE — a fake transport cannot establish it, and a test that
 * injects one proves nothing about what ships — by
 * `ChannelOrderImportTest::test_the_default_inbound_transport_is_the_real_shopify_client()`. **It
 * needed its own assertion and does not inherit the push's:**
 * `ChannelOutboundSyncTest::test_the_default_transport_is_the_real_shopify_client` reads
 * `ChannelOutboundSync.php` and only that file, so believing it covered this class would have left
 * the inbound default guarded by nothing — the duplicated-claim hazard arriving in the paragraph
 * that was making the claim.
 *
 * **AND NO TEST IN THIS REPOSITORY MAY EXERCISE THE DEFAULT.** CLAUDE.md: this container has
 * outbound egress, and a document claiming otherwise once sent a fabricated bearer token to a live
 * payment provider. So every case that reaches a transport injects one, and every case that does not
 * is refused BEFORE the credential is read — which is why {@see REFUSED_NO_CREDENTIAL} exists as a
 * distinct outcome rather than being folded into a provider failure.
 */
final class ChannelOrderFetcher
{
    public const FETCHED = 'fetched';

    public const REFUSED_UNKNOWN_CHANNEL = 'refused_unknown_channel';

    public const REFUSED_CHANNEL_NOT_READY = 'refused_channel_not_ready';

    /** This channel has no inbound ORDER read in this repository. See {@see INBOUND_CAPABILITY}. */
    public const REFUSED_NO_INBOUND_CAPABILITY = 'refused_no_inbound_capability';

    public const REFUSED_NO_CREDENTIAL = 'refused_no_verified_credential';

    /** The channel was asked and did not answer usably. Nothing was imported. */
    public const REFUSED_PROVIDER_CALL_FAILED = 'refused_provider_call_failed';

    /**
     * WHICH CHANNELS CAN BE ASKED FOR ORDERS IN THIS REPOSITORY, naming the client method.
     *
     * A STATEMENT ABOUT THIS CODEBASE, NOT ABOUT THE PROVIDERS. All three publish order APIs; what
     * differs is whether a client here can call one:
     *
     *   **shopify** — `ShopifyAdminApi::get()` already existed and reads ANY admin path. What was
     *   missing was a caller asking for `orders.json` rather than `products.json`.
     *   **woocommerce** — no client at all. `WooCommerceController` builds its own requests inline
     *   and there is no service to call, so an inbound read would be a new HTTP client written
     *   against a provider nobody here can exercise. Declared absent rather than half-written, which
     *   is `EX-009`/`EX-010`'s rule for how an unverifiable integration may ship.
     *   **zid** — excluded by `J294` and not by capability: `zid_stores` ties a Zid store to a
     *   Delivery Syria account rather than to a tenant, so there is no store-scoped credential to
     *   read and `ZidProcessEvents` keeps deciding that path. A merchant-triggered Zid order read
     *   would have to resolve a tenant from Zid's own identifier, which is the exact mistake
     *   `ChannelOrderConflicts`' header forbids.
     *
     * @var array<string, string|null>
     */
    public const INBOUND_CAPABILITY = [
        'shopify' => 'App\Services\ShopifyAdminApi::get()',
        'woocommerce' => null,
        'zid' => null,
    ];

    /** At most this many orders are read in one press. See {@see fetch()} for why there is a cap. */
    public const MAX_PER_FETCH = 50;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ChannelCatalogue $catalogue,
        private readonly ChannelOrderImporter $importer
    ) {
    }

    /**
     * Ask one of this store's channels for its recent orders and import each one.
     *
     * `$storeId` is the caller's RESOLVED tenant, from `MerchantChannelAccess::storeIdFor()`. The
     * channel's ownership is asked FIRST: a caller cannot reach another store's channel, and a
     * channel that is not this store's is answered the same way as one that does not exist.
     *
     * THE CAP IS THE SAME DECISION `ChannelSyncRunner::MAX_PER_RUN` RECORDS. A merchant pressing a
     * button gets a bounded amount of work, so a store with a thousand channel orders cannot turn
     * one request into a timeout, and `remaining` tells them there is more rather than leaving them
     * to guess. Pressing again continues, and the import ledger makes repeating safe.
     *
     * @param  callable|null  $transport  `fn (?string $shop, string $path, ?string $token): string|false`,
     *                                    defaulting to the real Shopify client. Injectable so this
     *                                    is drivable with no egress; the default being REAL is
     *                                    asserted from source, because a fake cannot establish it.
     * @return array{outcome: string, imported: int, already: int, awaiting: int, refused: int, orders: list<int>}
     */
    public function fetch(int $storeId, int $channelId, ?callable $transport = null): array
    {
        $channel = $this->catalogue->channelForStore($storeId, $channelId);

        if ($channel === null) {
            return $this->answer(self::REFUSED_UNKNOWN_CHANNEL);
        }

        if (! (bool) $channel['is_enabled'] || ! (bool) $channel['is_ready']) {
            // Obligation 5 at the inbound door, as in `ChannelOrderImporter::import()`.
            return $this->answer(self::REFUSED_CHANNEL_NOT_READY);
        }

        $code = (string) $channel['code'];

        if ((self::INBOUND_CAPABILITY[$code] ?? null) === null) {
            /*
             * A MISSING CAPABILITY IS NOT A MISSING CREDENTIAL, and the merchant's next action is
             * completely different: there is nothing they can configure that would make this work.
             * `ChannelOutboundSync::REFUSED_NO_PROVIDER_WRITE` draws the same line outward.
             */
            return $this->answer(self::REFUSED_NO_INBOUND_CAPABILITY);
        }

        [$shop, $token] = $this->shopifyCredential($storeId);

        if ($shop === null || $token === null) {
            /*
             * REFUSED BEFORE THE TRANSPORT IS EVEN CHOSEN, which is what makes this feature safe to
             * test in this container: with no credential there is no call, so no test can send a
             * fabricated token to a live provider host (CLAUDE.md records the day one did).
             */
            return $this->answer(self::REFUSED_NO_CREDENTIAL);
        }

        $send = $transport ?? static fn (?string $s, string $p, ?string $t) => ShopifyAdminApi::get($s, $p, $t);

        /*
         * `status=any` AND NOTHING ELSE NARROWED. A date window would need a cursor this platform
         * does not store, and a `financial_status=paid` filter would hide exactly the orders a
         * merchant most needs to see. The ledger is what stops a re-read duplicating, so reading
         * the same page twice is cheap and safe -- which is the property that lets the query stay
         * simple.
         */
        $raw = $send(
            $shop,
            'admin/api/2023-07/orders.json?status=any&limit=' . self::MAX_PER_FETCH,
            $token
        );

        $orders = $this->shopifyOrdersFrom($raw);

        if ($orders === null) {
            Log::warning('a channel order fetch got no usable answer', [
                'store_id' => $storeId,
                'channel' => $code,
            ]);

            return $this->answer(self::REFUSED_PROVIDER_CALL_FAILED);
        }

        $imported = 0;
        $already = 0;
        $awaiting = 0;
        $refused = 0;
        $collided = 0;
        $ids = [];

        foreach (array_slice($orders, 0, self::MAX_PER_FETCH) as $rawOrder) {
            $payload = is_array($rawOrder) ? ExternalOrderPayload::fromShopifyOrder($rawOrder) : null;

            if ($payload === null) {
                /*
                 * A PAYLOAD THIS PLATFORM CANNOT READ IS COUNTED, NOT GUESSED AT. `fromArray()`
                 * refuses an order with no external id, an unreadable quantity, a negative price or
                 * no lines -- and every one of those is a figure that would end up on a commercial
                 * record. Counted so the merchant sees that something was skipped.
                 */
                $refused++;

                continue;
            }

            $result = $this->importer->import($storeId, $channelId, $shop, $payload);

            if ($result['outcome'] === ChannelOrderImporter::IMPORTED) {
                $imported++;
                $ids[] = (int) $result['order_id'];
            } elseif ($result['outcome'] === ChannelOrderImporter::ALREADY_IMPORTED) {
                $already++;
            } elseif ($result['outcome'] === ChannelOrderImporter::AWAITING_MAPPING) {
                $awaiting++;
            } elseif ($result['outcome'] === ChannelOrderImporter::REFUSED_CLAIMED_BY_ANOTHER_STORE) {
                /*
                 * COUNTED APART FROM `refused`, BECAUSE THE SENTENCE IS DIFFERENT AND ACTIONABLE.
                 * `refused` renders as *"could not be read at all"*, which is wrong here and would
                 * send the merchant to look at the order: nothing was unreadable. Another store on
                 * this platform holds the claim for this external order, which can only be a shared
                 * shop identifier -- so the sentence names the setting to check.
                 */
                $collided++;
            } else {
                $refused++;
            }
        }

        return [
            'outcome' => self::FETCHED,
            'imported' => $imported,
            'already' => $already,
            'awaiting' => $awaiting,
            'refused' => $refused,
            'collided' => $collided,
            'orders' => $ids,
        ];
    }

    /**
     * Shopify's `orders.json` body → a list of raw orders, or NULL when it cannot be read.
     *
     * NULL AND AN EMPTY LIST ARE DIFFERENT ANSWERS and the caller treats them differently: an empty
     * list means *the channel has no orders*, which is a successful fetch, while NULL means *the
     * channel did not answer usably*, which must reach the merchant as a failure with a reason. A
     * single return of `[]` for both is how "the integration is broken" reads as "you have no
     * orders" — the silent failure §04-G's own wording rules out.
     *
     * @param  mixed  $raw
     * @return list<mixed>|null
     */
    private function shopifyOrdersFrom($raw): ?array
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded) || ! is_array($decoded['orders'] ?? null)) {
            return null;
        }

        return array_values($decoded['orders']);
    }

    /**
     * This store's Shopify shop name and token, or nulls.
     *
     * READ WITH A `store_id` PREDICATE, which is this method's whole reason for existing rather
     * than a call to the generic settings helper: *"a token exists somewhere"* and *"this store has
     * a token"* are different questions and only the second is safe. Deliberately the same shape as
     * `ChannelOutboundSync::shopifyCredential()` — a shared private helper would have to live on one
     * of the two classes and make the other depend on it, and this is the cheaper duplication: four
     * lines of query, no figure and no decision, with both covered by their own tests.
     *
     * An empty string counts as absent: a settings row written and then cleared is not a credential.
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

    /** @return array{outcome: string, imported: int, already: int, awaiting: int, refused: int, orders: list<int>} */
    private function answer(string $outcome): array
    {
        return [
            'outcome' => $outcome,
            'imported' => 0,
            'already' => 0,
            'awaiting' => 0,
            'refused' => 0,
            'collided' => 0,
            'orders' => [],
        ];
    }
}
