<?php

namespace App\Support\Channels;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * `P04-CH-01` OBLIGATION 2 — WHAT SYNCED, WHEN, WHAT FAILED, AND WHY.
 * =================================================================================================
 *
 * §04-G's second bullet: «مزامنة ثنائية محكومة مع ملكية واضحة للبيانات» — GOVERNED two-way sync.
 * `ChannelDataOwnership` holds who may write what, `ChannelOutboundSync` decides and sends, and
 * this is the state. Without it the obligation's own word fails: a push whose outcome nobody can
 * read is not governed, it is hopeful.
 *
 * **WHAT A MERCHANT COULD NOT SEE BEFORE THIS CLASS EXISTED.** `push()`'s only record was two
 * `Log::warning` lines — not tenant-scoped, not on a screen, not in Arabic, and holding no state,
 * so *"this product has never reached the channel"* and *"it reached it an hour ago and has failed
 * since"* were the same absence of information. `ChannelSyncReason` turns an outcome into the
 * merchant's own sentence in their own language; this class is where the outcome is kept.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * INSERT AND LET IT FAIL — THE SAME SHAPE AS `ExternalOrderImport::claim()`, AND THE SAME REASON
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * {@see record()} INSERTS and reads a violation of `channel_sync_states_store_channel_product_unique`
 * as *"a row is already there, so update it"*. `if (exists) { update } else { insert }` passes every
 * single-process test and races in production: two pushes of the same product handled concurrently
 * both read "absent" and both insert. The guarantee is the UNIQUE index in the migration.
 *
 * **AND THE CATCH IS NARROWED THE WAY `claim()`'s HAD TO BE.** That method's `catch (QueryException)`
 * was unconditional until 2026-12-03, so every database error answered *"already imported"* and an
 * importer told that SKIPS the order — a silently dropped external order. The same mistake here
 * would report a push as recorded when nothing was written. So the catch asks *does the row really
 * exist* — engine-agnostic, never a SQLSTATE list, which is the dangerous-spellings census this
 * project has been caught by repeatedly — and anything else is {@see NOT_RECORDED}, logged at
 * `error` and returned to the caller.
 *
 * **A FAILED LEDGER WRITE MUST NEVER LOSE A PUSH THAT ALREADY HAPPENED**, which is why
 * {@see record()} returns a string rather than throwing: `ChannelSyncRunner` has by then already
 * spoken to a third party's catalogue, and an exception at the bookkeeping step would turn a
 * completed outbound write into an HTTP 500 with the merchant believing nothing was sent. The
 * bookkeeping is reported; the push is not retracted.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * TENANCY — EVERY STATEMENT NAMES `store_id`, AND THE KEY LEADS WITH IT
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `sales_channels`, `channel_product_rules` and `channel_sync_states` are not in
 * `config/tenancy.php`'s `scoped_models` — there is no model at all, deliberately, since CLAUDE.md's
 * census asserts the contents of `app/Models/` — so no global scope supplies a predicate and
 * `null_tenant => 'open'` would add nothing even if one were registered. Every statement below
 * therefore writes `store_id` out by hand, from the caller's RESOLVED tenant, and
 * `ChannelOutboundSyncTest::test_every_statement_in_the_channels_namespace_names_the_tenant` reads
 * every statement in this namespace to assert it.
 *
 * The tenant is NOT nullable here, unlike `channel_order_imports`: an outbound push begins with a
 * merchant pressing a button on their own screen, so the store is known before anything is sent.
 * The migration's header carries the argument in full.
 *
 * **NO PERMISSION CHECK AND NO OWNERSHIP CHECK HERE.** Whether this principal may push at all is
 * `MerchantChannelAccess`'s question and the controller's; whether the channel and the product are
 * this store's is `ChannelOutboundSync::decide()`'s, which refuses before anything is sent. This
 * class records what it is told, with the store it is told, and a caller that hands it an
 * unresolved store would be the defect — which is why no method here takes one from a request.
 */
final class ChannelSyncLedger
{
    public const TABLE = 'channel_sync_states';

    /** The row was written or updated. */
    public const RECORDED = 'recorded';

    /** There is no ledger table in this environment. The push still happened or was still refused. */
    public const UNAVAILABLE = 'unavailable';

    /**
     * The write was refused by something that is NOT the uniqueness of the key, so NOTHING is
     * recorded. Never conflated with {@see RECORDED}: see the header.
     */
    public const NOT_RECORDED = 'not_recorded';

    public function __construct(private readonly ConnectionInterface $db)
    {
    }

    public function available(): bool
    {
        return $this->db->getSchemaBuilder()->hasTable(self::TABLE);
    }

    /**
     * Record one product's outcome on one channel.
     *
     * `$outcome` is `ChannelOutboundSync`'s own constant, stored verbatim; the STATE is derived by
     * `ChannelSyncReason` so the classification lives in one place, and the merchant's sentence is
     * derived again at render time so it is in the reader's language rather than the writer's.
     *
     * `$detail` is the engine's `missing` field — what is absent, in the engine's English, for an
     * operator. It is truncated to the column's width rather than being allowed to fail the write:
     * losing the end of a diagnostic sentence is a smaller harm than losing the row.
     */
    public function record(
        int $storeId,
        int $channelId,
        string $channelCode,
        int $productId,
        string $outcome,
        string $detail = ''
    ): string {
        if (! $this->available()) {
            return self::UNAVAILABLE;
        }

        $state = ChannelSyncReason::stateFor($outcome);
        $now = now();
        $succeeded = $state === ChannelSyncReason::SYNCED;

        /*
         * A `mb_substr` AND NOT A `substr`. `detail` is `varchar(500)`, which MySQL counts in
         * CHARACTERS, and the engine's sentences are English today while a future one may not be.
         * Cutting by bytes would leave a half-formed UTF-8 sequence, which is a write error on
         * MySQL in strict mode and unobservable on SQLite -- CLAUDE.md's hidden-engine-defect class.
         */
        $detail = mb_substr(trim($detail), 0, 500);
        $code = mb_substr(trim($channelCode), 0, 64);

        try {
            $this->db->table(self::TABLE)->insert([
                'store_id' => $storeId,
                'channel_id' => $channelId,
                'channel_code' => $code,
                'product_id' => $productId,
                'state' => $state,
                'outcome' => mb_substr(trim($outcome), 0, 64),
                'detail' => $detail === '' ? null : $detail,
                'attempts' => 1,
                'last_attempt_at' => $now,
                'last_success_at' => $succeeded ? $now : null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return self::RECORDED;
        } catch (QueryException $e) {
            /*
             * THE ROW MAY SIMPLY HAVE EXISTED ALREADY -- which is the normal case after the first
             * push -- or the write may have been refused for a reason that has nothing to do with
             * the key. Those are opposite facts and `claim()`'s own 2026-12-03 defect is what
             * happens when one answer is given for both, so the question asked is *is the row
             * there*, not *which error code was it*.
             */
            if (! $this->rowExists($storeId, $channelId, $productId)) {
                Log::error('a channel sync outcome could not be recorded', [
                    'store_id' => $storeId,
                    'channel_id' => $channelId,
                    'product_id' => $productId,
                    'outcome' => $outcome,
                    'exception' => get_class($e),
                    'message' => $e->getMessage(),
                ]);

                return self::NOT_RECORDED;
            }
        }

        return $this->updateExisting($storeId, $channelId, $code, $productId, $state, $outcome, $detail, $succeeded, $now);
    }

    /**
     * The current state of one product on one channel, or null when nothing has ever been attempted.
     *
     * NULL IS "NEVER ATTEMPTED" and is a different fact from every stored state. The table has no
     * value for it on purpose — see `ChannelSyncReason`'s header — so a caller must render the
     * absence as an absence, which is the rule `Order::orderSourceLabel()` applies to an unrecorded
     * source.
     *
     * @return array<string, mixed>|null
     */
    public function stateFor(int $storeId, int $channelId, int $productId): ?array
    {
        if (! $this->available()) {
            return null;
        }

        $row = $this->db->table(self::TABLE)
            ->where('store_id', $storeId)
            ->where('channel_id', $channelId)
            ->where('product_id', $productId)
            ->first();

        return $row === null ? null : (array) $row;
    }

    /**
     * Every recorded state on one channel, keyed by product id, for the rules screen.
     *
     * Keyed rather than listed so the screen can ask about one product without a scan — the same
     * shape `ChannelCatalogue::rulesForChannel()` uses, and for the same reason.
     *
     * @return array<int, array<string, mixed>>
     */
    public function statesForChannel(int $storeId, int $channelId): array
    {
        if (! $this->available()) {
            return [];
        }

        $rows = $this->db->table(self::TABLE)
            ->where('store_id', $storeId)
            ->where('channel_id', $channelId)
            ->orderBy('product_id')
            ->get();

        $keyed = [];

        foreach ($rows as $row) {
            $keyed[(int) $row->product_id] = (array) $row;
        }

        return $keyed;
    }

    /**
     * How many products are in each state on one channel, for the channel list.
     *
     * Every state in `ChannelSyncReason::STATES` is present with a zero rather than being absent,
     * so a caller never has to decide what a missing key means — and "0 failed" and "we do not
     * track failures" stop looking the same on a screen.
     *
     * @return array<string, int>
     */
    public function summaryForChannel(int $storeId, int $channelId): array
    {
        $summary = array_fill_keys(ChannelSyncReason::STATES, 0);

        if (! $this->available()) {
            return $summary;
        }

        $rows = $this->db->table(self::TABLE)
            ->where('store_id', $storeId)
            ->where('channel_id', $channelId)
            ->get(['state']);

        foreach ($rows as $row) {
            $state = (string) $row->state;

            if (array_key_exists($state, $summary)) {
                $summary[$state]++;
            }
        }

        return $summary;
    }

    /**
     * Is the claim really on record? The one question that separates "already there" from a failure.
     *
     * ITS OWN FAILURE ANSWERS `false`, which keeps the path fail-closed: a dead connection reports
     * {@see NOT_RECORDED} rather than silently claiming a row was updated.
     */
    private function rowExists(int $storeId, int $channelId, int $productId): bool
    {
        try {
            return $this->db->table(self::TABLE)
                ->where('store_id', $storeId)
                ->where('channel_id', $channelId)
                ->where('product_id', $productId)
                ->exists();
        } catch (QueryException $e) {
            return false;
        }
    }

    /**
     * Move an existing row forward.
     *
     * `last_success_at` IS NOT TOUCHED BY A FAILURE, deliberately: *"it last reached the channel on
     * Tuesday and has failed since"* is the sentence a merchant needs, and a column that reset on
     * failure would destroy it. `attempts` is incremented in SQL rather than read-modify-written,
     * so two concurrent pushes both count.
     */
    private function updateExisting(
        int $storeId,
        int $channelId,
        string $channelCode,
        int $productId,
        string $state,
        string $outcome,
        string $detail,
        bool $succeeded,
        $now
    ): string {
        $changes = [
            'channel_code' => $channelCode,
            'state' => $state,
            'outcome' => mb_substr(trim($outcome), 0, 64),
            'detail' => $detail === '' ? null : $detail,
            'last_attempt_at' => $now,
            'updated_at' => $now,
        ];

        if ($succeeded) {
            $changes['last_success_at'] = $now;
        }

        try {
            /*
             * `increment()` WITH EXTRA COLUMNS, AND NOT `update(['attempts' => DB::raw('attempts + 1')])`.
             *
             * Both produce the same atomic `attempts = attempts + 1` in one statement, which is the
             * property that matters: a read-modify-write loses a count under the concurrency a
             * ledger exists to be correct under. The difference is that the `raw` form adds a
             * builder-raw call site, and three censuses over `app/` count those by bucket --
             * measured here, `BuilderRawQueryVisibilityTest`'s `projection` bucket moved 82 -> 83
             * on the first form of this method. Moving a shared figure to express an increment is a
             * poor trade when the framework has a method for it, and CLAUDE.md records that
             * `tests/Feature/Tenancy` is in no lane's per-slice set, so the red lands on the
             * integrator rather than on whoever caused it.
             */
            $this->db->table(self::TABLE)
                ->where('store_id', $storeId)
                ->where('channel_id', $channelId)
                ->where('product_id', $productId)
                ->increment('attempts', 1, $changes);

            return self::RECORDED;
        } catch (QueryException $e) {
            Log::error('a channel sync outcome could not be updated', [
                'store_id' => $storeId,
                'channel_id' => $channelId,
                'product_id' => $productId,
                'outcome' => $outcome,
                'exception' => get_class($e),
                'message' => $e->getMessage(),
            ]);

            return self::NOT_RECORDED;
        }
    }
}
