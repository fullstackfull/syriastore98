<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Api\AdminApiStore;
use App\Support\Api\StockHoldPayload;
use App\Support\Channels\ChannelCatalogue;
use App\Support\Channels\ChannelDataOwnership;
use App\Support\Channels\ChannelSyncLedger;
use App\Support\Channels\ChannelSyncReason;
use App\Support\Channels\ExternalOrderImport;
use App\Support\Channels\MerchantChannelAccess;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `CHAN-001` — THE SALES-CHANNEL LIST ON A PHONE, READ-ONLY.
 * =================================================================================================
 *
 * The merchant web panel has had the sales-channel screen for a while
 * ({@see \App\Http\Controllers\MerchantChannelController::index()}): every channel this store has
 * registered, with its two switches (enabled / ready), who owns the catalogue data
 * (platform vs channel), the default publication, how many product rules it carries, and the
 * per-channel sync tally (in step / failed / held back), plus the ledger of external orders the
 * store has claimed. The admin API had NO door onto any of it, so a merchant away from a desk could
 * not see whether a connected channel was in step or failing. This is that door, READ ONLY — every
 * write (register, the switches, the rules, the imports) stays on the web panel, behind
 * `OperatorCatalogueWrite` (owner decision F206).
 *
 * -------------------------------------------------------------------------------------------------
 * ONE AUTHORITY, READ A SECOND TIME — NO SECOND RULE INVENTED HERE
 * -------------------------------------------------------------------------------------------------
 *
 * The data comes back from the SAME services the web screen renders — {@see ChannelCatalogue},
 * {@see ChannelSyncLedger} and {@see ExternalOrderImport} — and the authorization is
 * {@see MerchantChannelAccess} called WHOLE (`refusalFor()` then `storeIdFor()`), not reproduced.
 * That service is this surface's one tenancy authority: it answers the panel-principal question
 * first (a `Customer` has no `isAbleTo()`), the operator-first permission question second
 * (`Manage Products`, store-UNAWARE, exactly as the web screen gates), and resolves the store from
 * the PRINCIPAL's `current_store` within their owned set — never from request input. So this door
 * takes NO `?store_id`: the web twin does not, and `MerchantChannelAccess` is the reason four
 * separate defects did not happen on the web screen.
 *
 * -------------------------------------------------------------------------------------------------
 * READ ONLY, AND NO MONEY TRAVELS
 * -------------------------------------------------------------------------------------------------
 *
 * A channel is a code, a name, two switches, an authority, a publication default, a rule count and a
 * sync tally; an import is a channel code, the channel's own shop id, the external order reference
 * and two timestamps. No price, cost or currency is read or emitted — the catalogue authority
 * decides WHO may write a price elsewhere, but no price travels here. The imports projection is the
 * web table's own five columns, so no external payload or address rides along.
 *
 * -------------------------------------------------------------------------------------------------
 * WHEN THE CHANNEL TABLES ARE NOT INSTALLED
 * -------------------------------------------------------------------------------------------------
 *
 * The web twin renders `channels.unavailable` when `ChannelCatalogue::available()` is false. This
 * door answers a SUCCESS with `available: false` and empty lists rather than a refusal, so the app
 * shows "channels are not set up on this store" rather than an error offering a retry that cannot
 * succeed — the same degrade-to-a-stated-absence the stock-history door uses for its own table.
 *
 * **`custom.auth` IS NOT THE GATE** (a `Customer`/`DeliveryBoy` token passes it with `auth('web')`
 * null), and **NEVER A 401** — every refusal is HTTP 200 + `status: 0` keyed on `data.outcome`.
 *
 * @see \App\Http\Controllers\MerchantChannelController::index()  the web twin this mirrors
 * @see \App\Support\Channels\MerchantChannelAccess               the one tenancy authority
 */
class SalesChannelApiController extends Controller
{
    use ApiResponser;

    public function __construct(
        private readonly MerchantChannelAccess $access,
        private readonly ChannelCatalogue $catalogue,
        private readonly ChannelSyncLedger $syncStates,
        private readonly ExternalOrderImport $imports
    ) {
    }

    private const OUTCOME_NOT_AUTHORISED = 'not_authorised';
    private const OUTCOME_NO_STORE = 'no_store';

    private const REFUSED_NOT_AUTHORISED = 'You do not have permission to view this store\'s sales channels.';
    private const REFUSED_NO_STORE = 'Choose a store first.';

    /**
     * `GET api/admin/sales-channels` — this store's registered channels, their sync state, and the
     * ledger of external orders claimed.
     *
     *     lang   optional; the language of any refusal phrase.
     *
     * No `store_id`: the store comes from the principal, exactly as the web twin resolves it. READ ONLY.
     */
    public function index(Request $request): JsonResponse
    {
        $principal = auth('web')->user();

        // ONE AUTHORITY, WHOLE. `refusalFor()` bundles the three questions in the order this codebase
        // gets wrong by default (panel principal, then operator-first permission, then a resolvable
        // store); its reasons map onto this API's outcome vocabulary below.
        $refusal = $this->access->refusalFor($principal);

        if ($refusal !== null) {
            [$outcome, $phrase] = $refusal === MerchantChannelAccess::REFUSED_NO_STORE
                ? [self::OUTCOME_NO_STORE, self::REFUSED_NO_STORE]
                : [self::OUTCOME_NOT_AUTHORISED, self::REFUSED_NOT_AUTHORISED];

            return $this->refuse($request, $outcome, $phrase);
        }

        // Non-null because `refusalFor()` returned null, which it does only when a store resolves.
        $storeId = (int) $this->access->storeIdFor($principal);
        $locale = AdminApiStore::locale($request, $principal);

        if (! $this->catalogue->available()) {
            // The channel tables are not installed. A stated absence, not an error — the web twin
            // renders its own `channels.unavailable` screen here.
            return $this->success($this->envelope([], [], false, $storeId, $locale), 'sales_channels');
        }

        $syncAvailable = $this->syncStates->available();

        $channels = [];
        foreach ($this->catalogue->channelsForStore($storeId) as $channel) {
            $id = (int) ($channel['id'] ?? 0);

            $channels[] = [
                'id' => $id,
                'code' => (string) ($channel['code'] ?? ''),
                'name' => (string) ($channel['name'] ?? ''),
                // The two switches, as booleans — the web view reads them the same way.
                'is_enabled' => (bool) ($channel['is_enabled'] ?? false),
                'is_ready' => (bool) ($channel['is_ready'] ?? false),
                'catalogue_authority' => (string) ($channel['catalogue_authority'] ?? ''),
                'default_publication' => (string) ($channel['default_publication'] ?? ''),
                'rule_count' => count($this->catalogue->rulesForChannel($storeId, $id)),
                // Three figures, not one "healthy" badge — a channel with 40 in step and 2 failed is a
                // different thing from one with 0 and 42, and the web screen refuses to collapse them.
                'sync' => $this->syncOf($storeId, $id),
            ];
        }

        $imports = array_map(static fn (array $row): array => [
            'channel_code' => (string) ($row['channel_code'] ?? ''),
            'channel_store_id' => (string) ($row['channel_store_id'] ?? ''),
            'external_order_id' => (string) ($row['external_order_id'] ?? ''),
            'first_seen_at' => isset($row['first_seen_at']) ? (string) $row['first_seen_at'] : null,
            'last_seen_at' => isset($row['last_seen_at']) ? (string) $row['last_seen_at'] : null,
        ], $this->imports->importsForStore($storeId));

        return $this->success(
            $this->envelope($channels, $imports, true, $storeId, $locale, $syncAvailable),
            'sales_channels'
        );
    }

    // =============================================================================================

    /**
     * The per-channel sync tally, keyed by the ledger's own states, always carrying every key so the
     * app lays out its badges without hard-coding the set. Zeroes when the ledger is unavailable.
     *
     * @return array<string, int>
     */
    private function syncOf(int $storeId, int $channelId): array
    {
        $summary = $this->syncStates->summaryForChannel($storeId, $channelId);

        $tally = [];
        foreach (ChannelSyncReason::STATES as $state) {
            $tally[$state] = (int) ($summary[$state] ?? 0);
        }

        return $tally;
    }

    /**
     * @param  array<int, array<string, mixed>>  $channels
     * @param  array<int, array<string, mixed>>  $imports
     * @return array<string, mixed>
     */
    private function envelope(
        array $channels,
        array $imports,
        bool $available,
        int $storeId,
        string $locale,
        bool $syncAvailable = false
    ): array {
        return [
            'channels' => $channels,
            'imports' => $imports,
            // The whole vocabulary of each enumerated field, in the web screen's own order, so the app
            // lays out groups and badges without hard-coding the sets.
            'authorities' => ChannelDataOwnership::AUTHORITIES,
            'publication_states' => ChannelCatalogue::PUBLICATION_STATES,
            'sync_states' => ChannelSyncReason::STATES,
            // Whether the channel tables and the sync ledger are installed on this store. `available`
            // false is a stated absence (the web twin's `channels.unavailable`), never an error.
            'available' => $available,
            'sync_available' => $available && $syncAvailable,
            'store_id' => $storeId,
            'locale' => $locale,
        ];
    }

    private function refuse(Request $request, string $outcome, string $phrase): JsonResponse
    {
        return $this->error(
            ['outcome' => $outcome],
            StockHoldPayload::phraseFor($phrase, AdminApiStore::locale($request, auth('web')->user()))
        );
    }
}
