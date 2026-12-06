<?php

namespace App\Support\Channels;

/**
 * `P04-CH-01` OBLIGATION 2 — THE TRIGGER, AND THE ONE PLACE A PUSH AND ITS RECORD ARE JOINED.
 * =================================================================================================
 *
 * §04-G's second bullet asks for sync to be «محكومة» — GOVERNED. `ChannelOutboundSync` holds the
 * governance and sends; `ChannelSyncLedger` holds the state; this joins them, and it is the ONLY
 * caller of `ChannelOutboundSync::push()` in the product.
 *
 * **IT IS NOT A SECOND SYNC ENGINE AND MUST NEVER BECOME ONE.** `ARCH-002` («عدم تكرار محركات…»)
 * and `EX-002` forbid a parallel engine, and this class holds **no** governance rule of its own: it
 * does not decide whether a channel is ready, whether a product is published, who owns the
 * catalogue, or what the price is. Every one of those questions is answered inside `push()`, which
 * refuses before anything is dialled. What this class adds is *who asks*, *how many at once*, and
 * *that the answer is written down* — the three things §04-G needs and an engine with no caller
 * cannot have.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * OWNER-RESERVED QUESTIONS `J292` AND `J291`, DECIDED AND RECORDED
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `ChannelOutboundSync`'s header reserved both and carries the decisions in full. In one sentence
 * each, because this is the file that implements them:
 *
 *   **`J292` — the MERCHANT triggers a push, from their own channel screen. No scheduler**, because
 *   an unattended job that rewrites a third party's catalogue on its own timetable is a change a
 *   merchant cannot explain afterwards, and §04-G asks for governance rather than automation.
 *
 *   **`J291` — ONE attempt, never an automatic retry**, because a retried write to a third party's
 *   catalogue can duplicate a product; the outcome is recorded with its reason and the merchant may
 *   press again, which makes the retry a human act on a visible failure.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * THE PER-RUN CAP IS A CORRECTNESS CONTROL, NOT A PERFORMANCE ONE
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * {@see syncChannel()} makes ONE synchronous provider call per product. A store with two thousand
 * published products would make two thousand of them inside one HTTP request: the request dies at
 * the PHP or web-server timeout, the merchant sees a blank error, and the ledger holds a partial
 * run with no statement anywhere that it was partial — the silent half-failure §04-G's second
 * obligation exists to forbid. So a run is capped at {@see MAX_PER_RUN} and the answer SAYS how
 * many were left, which the screen turns into *"press it again to carry on"*. Products are taken in
 * `product_id` order (`ChannelCatalogue::publishableProductIds()` orders by id) and the ones already
 * `synced` are skipped by default, so pressing again makes progress instead of re-pushing the same
 * fifty.
 *
 * **NO QUEUE JOB.** A queued pusher is the scheduler `J292` rules out wearing different clothes:
 * it runs when nobody is looking and the merchant cannot see it finish. The cap plus a visible
 * remainder keeps the whole operation in front of the person who asked for it.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * TENANCY
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `$storeId` is the caller's RESOLVED tenant — `MerchantChannelAccess::storeIdFor()` from the
 * authenticated principal — and never a request key. `$channelId` and `$productId` arrive from a
 * URL and a form, so the FIRST thing either method does is ask `ChannelCatalogue::channelForStore()`
 * whether the channel is this store's, and nothing is recorded and nothing is sent when it is not:
 * a ledger row keyed on a foreign channel id would be this store writing about another store's
 * channel. The product is checked inside `push()`, which refuses a product that is not this store's
 * before any transport is consulted.
 *
 * **"NOT YOURS" AND "NOT THERE" GIVE ONE ANSWER** ({@see NOT_THIS_STORES_CHANNEL}), matching the
 * controller's own `refuseUnknownChannel()`: telling them apart would make this an existence oracle
 * over every store's channel ids.
 */
final class ChannelSyncRunner
{
    /**
     * The most products one run will push. See the header: this is a correctness control.
     *
     * Fifty synchronous provider calls is the figure chosen for the slowest plausible provider at
     * the default `max_execution_time`, with room for the rest of the request. It is deliberately a
     * constant rather than a setting: a merchant raising it would be choosing a timeout.
     */
    public const MAX_PER_RUN = 50;

    /** The channel is not this store's, or does not exist. One answer for both, deliberately. */
    public const NOT_THIS_STORES_CHANNEL = 'not_this_stores_channel';

    public function __construct(
        private readonly ChannelOutboundSync $sync,
        private readonly ChannelCatalogue $catalogue,
        private readonly ChannelSyncLedger $ledger
    ) {
    }

    /**
     * Push ONE product at ONE channel and record what happened.
     *
     * The returned `state` and `sentence_key` are what a screen renders; `outcome` is the engine's
     * own constant and `detail` is its operator-facing `missing` field. `recorded` is the LEDGER's
     * answer and is reported separately on purpose: a push that reached the provider and a ledger
     * row that could not be written are different facts, and collapsing them would let a successful
     * outbound write be reported as a failure.
     *
     * @param  callable|null  $transport  Injected in tests. Null uses `ShopifyAdminApi::write()`,
     *                                    which `ChannelOutboundSyncTest` asserts from source,
     *                                    because a fake transport cannot establish the default.
     * @return array{outcome: string, state: string, detail: string, recorded: string}
     */
    public function syncProduct(
        int $storeId,
        int $channelId,
        int $productId,
        ?callable $transport = null
    ): array {
        $channel = $this->catalogue->channelForStore($storeId, $channelId);

        if ($channel === null) {
            /*
             * NOTHING SENT AND NOTHING RECORDED. A ledger row carries `store_id` and `channel_id`
             * together, so writing one for a channel this store does not own would be this store
             * making a record about somebody else's channel -- and the row would then appear on
             * this merchant's own screen.
             */
            return [
                'outcome' => self::NOT_THIS_STORES_CHANNEL,
                'state' => ChannelSyncReason::UNRECOGNISED,
                'detail' => '',
                'recorded' => ChannelSyncLedger::UNAVAILABLE,
            ];
        }

        $code = (string) ($channel['code'] ?? '');

        $answer = $this->sync->push($storeId, $code, $productId, $transport);

        $recorded = $this->ledger->record(
            $storeId,
            $channelId,
            $code,
            $productId,
            (string) $answer['outcome'],
            (string) $answer['missing']
        );

        return [
            'outcome' => (string) $answer['outcome'],
            'state' => ChannelSyncReason::stateFor((string) $answer['outcome']),
            'detail' => (string) $answer['missing'],
            'recorded' => $recorded,
        ];
    }

    /**
     * Push every product this channel publishes, up to {@see MAX_PER_RUN}, and say what is left.
     *
     * `$includeAlreadySynced` false — the default — skips products whose ledger row is already
     * `synced`, so repeated presses walk forward through a large catalogue instead of re-pushing the
     * first fifty for ever. Passing true is how a merchant re-publishes everything after changing
     * prices in bulk, and the screen offers both.
     *
     * **THE FIRST REFUSAL THAT IS ABOUT THE CHANNEL RATHER THAN THE PRODUCT STOPS THE RUN.** A
     * channel that is not ready, has no credential or owns its own catalogue will answer identically
     * for all fifty products, so continuing would write fifty identical rows and make fifty pointless
     * passes. {@see CHANNEL_WIDE_REFUSALS} is the set, and the one row written before stopping is the
     * record of why — so the merchant reads one sentence naming what to change rather than a wall of
     * the same one.
     *
     * @return array{attempted: int, synced: int, failed: int, refused: int, remaining: int, stopped_on: string}
     */
    public function syncChannel(
        int $storeId,
        int $channelId,
        ?callable $transport = null,
        bool $includeAlreadySynced = false
    ): array {
        $empty = [
            'attempted' => 0,
            'synced' => 0,
            'failed' => 0,
            'refused' => 0,
            'remaining' => 0,
            'stopped_on' => '',
        ];

        if ($this->catalogue->channelForStore($storeId, $channelId) === null) {
            /*
             * `array_merge` AND NOT `+`. The union operator keeps the LEFT operand's value for a
             * key both sides hold, so `$empty + [...]` would have answered `stopped_on => ''` --
             * the refusal silently erased by the idiom that looks like it sets it.
             */
            return array_merge($empty, ['stopped_on' => self::NOT_THIS_STORES_CHANNEL]);
        }

        $candidates = $this->catalogue->publishableProductIds($storeId, $channelId);

        if (! $includeAlreadySynced) {
            $states = $this->ledger->statesForChannel($storeId, $channelId);

            $candidates = array_values(array_filter(
                $candidates,
                static fn (int $id) => (string) ($states[$id]['state'] ?? '') !== ChannelSyncReason::SYNCED
            ));
        }

        $result = $empty;
        $position = 0;

        foreach ($candidates as $productId) {
            if ($result['attempted'] >= self::MAX_PER_RUN) {
                break;
            }

            $position++;
            $answer = $this->syncProduct($storeId, $channelId, $productId, $transport);
            $result['attempted']++;

            $state = $answer['state'];

            if ($state === ChannelSyncReason::SYNCED) {
                $result['synced']++;
            } elseif ($state === ChannelSyncReason::FAILED) {
                $result['failed']++;
            } else {
                $result['refused']++;
            }

            if (in_array($answer['outcome'], self::CHANNEL_WIDE_REFUSALS, true)) {
                $result['stopped_on'] = $answer['outcome'];
                break;
            }
        }

        $result['remaining'] = max(0, count($candidates) - $position);

        return $result;
    }

    /**
     * Refusals that are a property of the CHANNEL, so every product gets the same answer.
     *
     * The SAFE set is the complement and is the one that matters: `REFUSED_NOT_PUBLISHED` is
     * per-product and must NOT be here, or one withheld product would stop a run over a catalogue
     * that is otherwise publishable. `REFUSED_PROVIDER_CALL_FAILED` is not here either — a single
     * provider hiccup on one product is not evidence about the next one, and stopping on it would
     * hide fifty products that would have gone out.
     *
     * @var list<string>
     */
    public const CHANNEL_WIDE_REFUSALS = [
        ChannelOutboundSync::REFUSED_UNAVAILABLE,
        ChannelOutboundSync::REFUSED_UNREGISTERED_CHANNEL,
        ChannelOutboundSync::REFUSED_CHANNEL_NOT_READY,
        ChannelOutboundSync::REFUSED_PLATFORM_DOES_NOT_OWN_IT,
        ChannelOutboundSync::REFUSED_NO_PROVIDER_WRITE,
        ChannelOutboundSync::REFUSED_NO_CREDENTIAL,
    ];
}
