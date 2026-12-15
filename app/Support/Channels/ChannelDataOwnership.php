<?php

namespace App\Support\Channels;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

/**
 * `P04-CH-01` OBLIGATION 2 — «مزامنة ثنائية محكومة مع ملكية واضحة للبيانات.»
 * =================================================================================================
 *
 * *GOVERNED two-way sync, with CLEAR data ownership.* §04-G's second bullet, verbatim from
 * `docs/development/master-plan/MASTER-PRODUCT-PLAN-v1.0-BASE.md` and `DECISION-ID-REGISTER.md`.
 *
 * `J55` recommended leaving this obligation out because it *"decides what a third party may
 * overwrite"*. **The owner refused the reduction** and told this lane to *"Complete … supported
 * synchronization … wherever originally approved"* and to *"separate credential-dependent
 * verification from missing code"*. This class is the rule; `ChannelOutboundSync` is the door the
 * credential dependency sits at.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT I MEASURED, AND WHY THE ROW'S SUMMARY IS HALF THE OBLIGATION
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `P04-CH-01`'s row records this obligation as *"ONE-WAY ONLY … with no outward write there is no
 * data-ownership rule to govern"*. True of the OUTBOUND direction — `ShopifyAdminApi` really does
 * expose only `urlFor`, `get` and `getWithHeaders` — and it is only half the question, because the
 * INBOUND direction exists and writes rows the platform also writes:
 *
 *   `ShopifyProductController::edit()`  re-syncs an already-mapped product and assigns
 *                                      `price`, `product_stock`, `status = 1`, `track_stock` and
 *                                      `stock_order_status` from the Shopify payload. So a channel
 *                                      sets the merchant's PRICE and STOCK, and republishes a
 *                                      product the merchant had withdrawn.
 *   `WoocomProductController::edit()`   the same for `product_stock` and `price`.
 *   `ZidProcessEvents::saveOrder()`     updates from every later payload, with ONE implicit
 *                                      ownership rule — a comment saying it preserves
 *                                      `parcel_status` — expressed as the shape of an array.
 *
 * The missing piece was never a write client. It was the RULE, in three states: absent, implicit
 * and unwritten.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * TWO KINDS OF OWNERSHIP, AND ONLY ONE OF THEM IS THE OWNER'S TO DECIDE
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * **ABSOLUTE ({@see PLATFORM_ONLY}).** Columns no channel may ever write, whatever any setting
 * says: `products.store_id`, `products.created_by`, `products.cost_price`, and `zid_orders`' parcel
 * bookkeeping. Tenancy is not a sync subject — `P1-INV-04` already removed the ownership re-stamp
 * from both resync doors on exactly this ground, and `cost_price` is the merchant's own margin,
 * which no channel knows. This needs no decision and is enforced unconditionally.
 *
 * **DECLARED ({@see CHANNEL_WRITES_WHEN_AUTHORITY}).** Columns whose owner is a per-channel
 * SETTING: price, sale price, stock, publication status and the stock toggles. CLAUDE.md §2
 * reserves *"material changes to prices/payments/stock/business rules"* to the owner, so this class
 * does not decide them — it makes the decision expressible, records it on the channel, and enforces
 * whichever way it is set.
 *
 * **THE DEFAULT FOR A CHANNEL THE REGISTRY DOES NOT KNOW IS `CHANNEL`, AND THAT IS THE WHOLE
 * SAFETY ARGUMENT.** `sales_channels` is a development-and-test-only migration, so in production no
 * channel is registered, {@see authorityFor()} answers `CHANNEL` for every one of them, and every
 * field the resync doors write today they still write. `ChannelDataOwnershipTest::
 * test_an_unregistered_channel_keeps_todays_behaviour_and_writes_every_field` is the control for
 * that and is the one assertion in this slice that must never be weakened. A channel registered
 * through the new registry defaults the other way (`platform`), because a registry entry is a
 * deliberate act. Which default is right in the end is the owner's and is asked as `J290`.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * THE ZID TABLE CANNOT HAVE AN AUTHORITY LOOKUP, SO ITS RULE IS THE ABSOLUTE ONE
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `zid_orders.store_id` is **ZID's own** identifier and `zid_stores` links it to a Delivery Syria
 * account rather than to a tenant — `ChannelOrderConflicts`'s header records that there is no column
 * to write an ownership predicate against, which is why the two `/zid/{storeId}/…` routes are
 * operator-only (P1-SEC-18 F7). A tenant-keyed authority lookup is therefore impossible there and
 * is not attempted: {@see filterPlatformOwned()} takes no store at all and enforces only the
 * absolute set. Pretending to scope that table would be a predicate built from the channel's own
 * value, which CLAUDE.md records as the shape of four separate defects.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * SAFE SET, NOT DANGEROUS SPELLINGS — AND HERE IT POINTS THE OTHER WAY
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * CLAUDE.md: *"WHEN A CENSUS HUNTS FOR SOMETHING DANGEROUS, ENUMERATE THE SAFE SET INSTEAD. A list
 * of dangerous spellings is always short by the one nobody thought of."* A list of columns the
 * platform owns is a list of the SAFE set from the merchant's side: anything not on it stays the
 * channel's to sync, which is what keeps this additive instead of a refusal engine. The two lists
 * are the governed surface and are declared in one place so a reader can see the whole rule; a
 * column added to `products` is the channel's until somebody says otherwise, which is the same
 * direction the product already has.
 *
 * {@see inboundConflicts()} is obligation 3 («كشف التعارضات») in this direction: a channel
 * proposing a DIFFERENT value for a field it does not own is a disagreement between two systems
 * about one row, which is exactly what `ChannelOrderConflicts` reports for orders.
 */
final class ChannelDataOwnership
{
    public const PLATFORM = 'platform';

    public const CHANNEL = 'channel';

    /** @var array<int, string> */
    public const AUTHORITIES = [self::PLATFORM, self::CHANNEL];

    /**
     * The authority assumed for a channel the registry does not know.
     *
     * **`CHANNEL` DELIBERATELY: today's shipped behaviour, preserved byte for byte.** Every channel
     * in production is unregistered, so this constant decides what the product does. Changing it is
     * a material change to prices and stock and belongs to the owner (`J290`), which is why a test
     * asserts its VALUE and not merely that it is in the vocabulary.
     */
    public const UNREGISTERED_AUTHORITY = self::CHANNEL;

    /**
     * Columns NO channel may write, whatever the authority says.
     *
     * `id` and `created_at` are here because a sync that could rewrite a row's identity is not a
     * sync. `store_id`/`created_by`: `P1-INV-04` — *"no code path reassigns an existing product's
     * store_id"*. `cost_price`: the merchant's margin, which no channel has any version of.
     * `name_normalised`: `CUST-003`'s derived Arabic fold, written by the platform from `name`.
     *
     * @var array<string, array<int, string>>
     */
    public const PLATFORM_ONLY = [
        'products' => ['id', 'store_id', 'created_by', 'cost_price', 'name_normalised', 'created_at'],
        'zid_orders' => ['id', 'parcel_status', 'parcel_tracking', 'parcel_error', 'attempts', 'created_at'],
    ];

    /**
     * Columns a channel may write ONLY when it is the declared catalogue authority.
     *
     * Exactly the set the two resync doors assign today, read from their source: `price`,
     * `product_stock`, `status`, `track_stock`, `stock_order_status`. `sale_price` and
     * `stock_status` are added because they are the same subject and a door that grows one of them
     * tomorrow should be governed by the same decision rather than by its absence from a list.
     *
     * @var array<string, array<int, string>>
     */
    public const CHANNEL_WRITES_WHEN_AUTHORITY = [
        'products' => [
            'price', 'sale_price', 'product_stock', 'status',
            'track_stock', 'stock_order_status', 'stock_status',
        ],
    ];

    public function __construct(private readonly ConnectionInterface $db)
    {
    }

    /**
     * Who owns this store's catalogue data for that channel.
     *
     * The predicate is the store; the channel CODE is only the needle, so a code arriving in a
     * request can never reach another store's setting. An unregistered channel, a missing registry
     * and a stored value outside the vocabulary each have a stated answer:
     *
     *   - unregistered / no registry -> {@see UNREGISTERED_AUTHORITY}, i.e. today's behaviour;
     *   - a value outside the vocabulary -> `PLATFORM`, the side that leaves the merchant's row
     *     alone, because a setting nobody can read is not a licence to overwrite a price.
     */
    public function authorityFor(int $storeId, string $channelCode): string
    {
        if (! $this->db->getSchemaBuilder()->hasTable(ChannelCatalogue::CHANNELS)) {
            return self::UNREGISTERED_AUTHORITY;
        }

        $stored = $this->db->table(ChannelCatalogue::CHANNELS)
            ->where('store_id', $storeId)
            ->where('code', trim($channelCode))
            ->value('catalogue_authority');

        if ($stored === null) {
            return self::UNREGISTERED_AUTHORITY;
        }

        return in_array((string) $stored, self::AUTHORITIES, true) ? (string) $stored : self::PLATFORM;
    }

    /** Is this column the platform's unconditionally? Tenant-free: the answer is the same everywhere. */
    public function platformOnly(string $table, string $column): bool
    {
        return in_array($column, self::PLATFORM_ONLY[$table] ?? [], true);
    }

    /** May this channel write that column of that table for this store? */
    public function mayChannelWrite(int $storeId, string $channelCode, string $table, string $column): bool
    {
        if ($this->platformOnly($table, $column)) {
            return false;
        }

        if (! in_array($column, self::CHANNEL_WRITES_WHEN_AUTHORITY[$table] ?? [], true)) {
            // Not a governed column: the channel syncs it, as it always has. Governance is a list
            // of what the platform owns, not a licence to refuse everything.
            return true;
        }

        return $this->authorityFor($storeId, $channelCode) === self::CHANNEL;
    }

    /**
     * Drop the columns that are ABSOLUTELY the platform's, with no tenant in the question.
     *
     * For `zid_orders`, where no column ties a channel store to a tenant, this is the whole of the
     * enforceable rule. Keys are preserved in their original order so a caller's array shape is
     * unchanged apart from the removals.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function filterPlatformOwned(string $table, array $data): array
    {
        return array_filter(
            $data,
            fn ($column) => ! $this->platformOnly($table, (string) $column),
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * Drop the columns this channel may not write for this store, absolute and declared alike.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function filterInbound(int $storeId, string $channelCode, string $table, array $data): array
    {
        return array_filter(
            $data,
            fn ($column) => $this->mayChannelWrite($storeId, $channelCode, $table, (string) $column),
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * Set on a model only what the channel owns, and answer the columns that were WITHHELD.
     *
     * **IT DOES NOT SAVE, AND THAT IS THE DESIGN.** The handler still calls `save()` where it
     * always did. A service that wrote the product table itself would be a second write path on it,
     * which `ARCH-002` («عدم تكرار محركات المنتجات …») forbids, and the three existing resync doors
     * each have their own side effects around that save.
     *
     * @param  array<string, mixed>  $incoming  column => the channel's value
     * @return array<int, string>  the columns that were not applied, in the order they were offered
     */
    public function applyInbound(
        Model $model,
        int $storeId,
        string $channelCode,
        string $table,
        array $incoming
    ): array {
        $withheld = [];

        foreach ($incoming as $column => $value) {
            $column = (string) $column;

            if (! $this->mayChannelWrite($storeId, $channelCode, $table, $column)) {
                $withheld[] = $column;

                continue;
            }

            $model->setAttribute($column, $value);
        }

        if ($withheld !== []) {
            Log::warning('a channel sync was not allowed to overwrite a field the platform owns', [
                'store_id' => $storeId,
                'channel' => trim($channelCode),
                'table' => $table,
                'columns' => $withheld,
            ]);
        }

        return $withheld;
    }

    /**
     * OBLIGATION 3 IN THIS DIRECTION — the fields where the channel and the platform disagree about
     * a row the channel does not own.
     *
     * Detection, not resolution, exactly as `ChannelOrderConflicts` is: deciding whose price wins
     * is the decision this class deliberately does not make.
     *
     * A channel proposing the SAME value is not a conflict — it agrees. A field the channel OWNS is
     * not a conflict either; it is a sync. Both negatives are asserted, because a detector that
     * always fires is worth nothing.
     *
     * @param  array<string, mixed>  $current  the platform's values
     * @param  array<string, mixed>  $incoming  the channel's values
     * @return array<string, array{platform: mixed, channel: mixed}>
     */
    public function inboundConflicts(
        int $storeId,
        string $channelCode,
        string $table,
        array $current,
        array $incoming
    ): array {
        $conflicts = [];

        foreach ($incoming as $column => $proposed) {
            $column = (string) $column;

            if ($this->mayChannelWrite($storeId, $channelCode, $table, $column)) {
                continue;
            }

            if (! array_key_exists($column, $current)) {
                // Nothing of ours to disagree with. The write is still refused by
                // mayChannelWrite(); it is simply not a CONFLICT.
                continue;
            }

            if ($current[$column] == $proposed) {
                // Loose comparison on purpose: a channel sends '55.00' where the column holds
                // 55.0, and "the same price spelled differently" is agreement, not a conflict.
                continue;
            }

            $conflicts[$column] = ['platform' => $current[$column], 'channel' => $proposed];
        }

        return $conflicts;
    }
}
