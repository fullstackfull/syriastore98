<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * F216 / OWNER DECISION D-29.3 + D-29.4 — ONE CAPTURE, ONE ROW, AND NO PAID STATE WITHOUT PROOF.
 * =================================================================================================
 *
 * `order_gateway_references` binds a gateway capture to an order, or records that a capture
 * produced none. This service is the only thing that writes it, and the two owner decisions it
 * serves pull in opposite directions on purpose:
 *
 *   **D-29.3** asks for uniqueness, tenant isolation and idempotency across the gateway return,
 *   the webhook and the retry — so a replay must not create a second row or a second order.
 *
 *   **D-29.4** refuses the obvious shortcut: *"a merchant's statement alone is not payment
 *   proof."* So nothing here sets `payment_status`, releases stock, or declares a capture
 *   successful. It records what a gateway said and whom to ask.
 *
 * IDEMPOTENCY IS THE DATABASE'S JOB, NOT THIS CLASS'S
 * -------------------------------------------------------------------------------------------------
 * `claim()` attempts an INSERT and lets `UNIQUE (store_id, gateway, reference)` decide. A
 * read-then-write — "is this reference known? no? then insert" — races: two concurrent returns
 * both read absent and both insert. That is exactly the shape this repository has measured on the
 * variant-removal path, where SQLite's `lockForUpdate()` compiles to nothing and only MariaDB with
 * two real connections showed the truth. Here the engine refuses the second insert outright, so
 * there is no window to lose.
 *
 * A DUPLICATE IS NOT AN ERROR. It is the answer: *this capture has been seen.* `claim()` returns
 * `false` and the caller refuses the replay — the same contract `claimGatewayReturn()` already
 * uses, and the reason this returns a bool rather than throwing.
 *
 * THE KEY INCLUDES THE REFERENCE, which is the owner's sentence *"another order in the same store
 * is not evidence that this operation succeeded"* turned into a constraint. A store with a hundred
 * paid orders tells you nothing about this capture; only the same (gateway, reference) does.
 *
 * WHAT IS DELIBERATELY ABSENT
 * -------------------------------------------------------------------------------------------------
 *   - **No `markPaid()`.** D-29.3's *"no automatic Paid state without proof of capture"* and
 *     D-29.4's refusal of merchant attestation both land here. An order's payment status is not
 *     this service's to move.
 *   - **No claim release.** D-29.4: *"do not release the Replay Claim unsafely."* The 48-hour
 *     `gateway-return-claim:` keys are `GuardsGatewayReturn`'s and are untouched.
 *   - **No stock movement.** D-29.4: *"release or restore no stock on a guess."*
 *   - **No refund.** `RefundIntegrityService:119-122` refuses every collected payment because no
 *     gateway refund driver exists, which is also E13's blocker. A recovery-by-refund path needs
 *     that driver and a separate owner decision.
 */
final class GatewayReference
{
    public const TABLE = 'order_gateway_references';

    /** The three honest capture states. A boolean would have to lie about one of them. */
    /*
     * ══════════════════════════════════════════════════════════════════════════════════════════
     * THE CLAIM OUTCOMES — because `bool` cannot carry what this method has to say.
     * ══════════════════════════════════════════════════════════════════════════════════════════
     *
     * `claim()` returns `true` on FOUR different paths and they do not mean the same thing:
     *
     *   1. the row was inserted            -> the caller is PROTECTED
     *   2. the table is absent             -> proceed, UNPROTECTED (logged at warning)
     *   3. `usable()` said no              -> proceed, UNPROTECTED (**and it was SILENT**)
     *   4. the insert threw a real fault   -> proceed, UNPROTECTED (logged at error)
     *
     * and `false` on one:
     *
     *   5. the reference was already there -> REPLAY, the caller must refuse
     *
     * Collapsing 1-4 into one value is the defect. A caller that reads `true` as "I am protected"
     * is wrong three times out of four, and in case 3 nothing anywhere said so -- an empty
     * reference or a zero store id sailed through with no row, no log and no signal. That is the
     * worst of the four, because it is the one a BUG produces rather than a missing migration.
     *
     * `claim()` is kept, with its documented meaning intact ("may I proceed"), because that is a
     * real question with a real yes/no answer. `claimState()` is the one a money path should ask,
     * and `isProtected()` is the distinction `claim()` cannot express.
     *
     * THIS IS THE CHEAPEST POSSIBLE MOMENT TO FIX IT: `claim()` and `bind()` have **zero**
     * production callers today, so no behaviour changes anywhere and no caller has to be migrated.
     * Wiring a writer to a control whose success value is ambiguous is how the ambiguity becomes
     * permanent.
     */
    public const CLAIM_RECORDED = 'recorded';
    public const CLAIM_REPLAY = 'replay';
    public const CLAIM_UNPROTECTED_TABLE_ABSENT = 'unprotected_table_absent';
    public const CLAIM_UNPROTECTED_UNUSABLE_INPUT = 'unprotected_unusable_input';
    public const CLAIM_UNPROTECTED_STORE_FAULT = 'unprotected_store_fault';

    public const CONFIRMED = 'confirmed';
    public const UNKNOWN = 'unknown';
    public const REJECTED = 'rejected';

    /**
     * A FOURTH STATE, AND IT IS THE ONLY ONE NO CLAIM CAN BE BORN IN.  `GAP-407` / `J67`.
     * ---------------------------------------------------------------------------------------------
     * `settled_balance` means: **this capture produced no order, and it was never going to — it
     * paid down an outstanding balance on an order that already existed.**
     *
     * WHY A STATE AND NOT A BINDING. `GAP-407` recorded three ways out of the unclearable queue
     * row and this is a fourth that none of them is. Binding the capture to the original order —
     * the register's option (b) — would write `order_id`, and `order_id` on this table means *this
     * capture produced that order*, which is false here: the order was created and paid for
     * earlier by a different payment. A false statement in a financial record is worse than an
     * untidy queue. A merchant-facing "clear" button — option (c) — is the *"new exceptional
     * financial authorisation"* D-29.4 reserves to the owner, because a merchant's statement alone
     * is not payment proof. Leaving it — option (a) — makes an unclearable chore out of every
     * online part payment.
     *
     * THIS IS NONE OF THE THREE, and that is the whole of the reasoning: nobody is attesting to
     * anything. The settlement is written by the SAME code path that just settled the balance,
     * from the gateway's own return, in the same request. It is the server recording what it did.
     * `order_id` stays NULL — so the row still says, truthfully, that no order came of this
     * capture — and {@see unreconciled()} excludes the state for exactly the reason it already
     * excludes {@see REJECTED}: there is nothing for the merchant to do, and a queue of settled
     * items is a queue nobody reads.
     *
     * IT CANNOT BE REACHED BY A CLAIM. {@see state()} whitelists three values and maps anything
     * else to `unknown`, so no return can be born in this state however its caller is spelled;
     * {@see settledAgainstBalance()} is the only writer, and it only ever moves a row that is
     * already here and still unbound. A capture is never born reconciled.
     *
     * FIFTEEN CHARACTERS, against the column's `varchar(16)` — asserted by the test, because a
     * sixteenth would be silently truncated by MySQL out of strict mode and SQLite would keep it,
     * so the two engines would disagree about whether the queue is empty.
     */
    public const SETTLED_BALANCE = 'settled_balance';

    /**
     * Record this capture, or report that it is already recorded.
     *
     * @return bool true when THIS call created the row; false when the reference was already known
     */
    public static function claim(
        $storeId,
        string $gateway,
        string $reference,
        ?string $amount = null,
        string $captureState = self::UNKNOWN
    ): bool {
        /* "May I proceed?" -- a real question with a real yes/no answer, and the only one the old
           signature could express. Everything else now lives in `claimState()`. */
        return self::claimState($storeId, $gateway, $reference, $amount, $captureState) !== self::CLAIM_REPLAY;
    }

    /** Is this outcome one where the capture is actually recorded and therefore replay-proof? */
    public static function isProtected(string $state): bool
    {
        return $state === self::CLAIM_RECORDED;
    }

    /** Is this outcome a replay the caller must refuse? */
    public static function isReplay(string $state): bool
    {
        return $state === self::CLAIM_REPLAY;
    }

    /**
     * The same operation as `claim()`, answering with WHICH of the five outcomes occurred.
     *
     * A money path should branch on this rather than on the bool: `CLAIM_RECORDED` is the only
     * outcome where a replay cannot happen, and the three `UNPROTECTED_*` outcomes say "proceed,
     * but this capture is not idempotent" -- which is a thing a writer may want to log against its
     * own order, or refuse on, depending on the money at stake. The policy is the caller's to set;
     * this method's job is to stop hiding the difference.
     *
     * @return self::CLAIM_* one of the five named outcomes
     */
    public static function claimState(
        $storeId,
        string $gateway,
        string $reference,
        ?string $amount = null,
        string $captureState = self::UNKNOWN
    ): string {
        if (! self::available()) {
            /*
             * THE TABLE IS NOT THERE. That is the state of every environment where the migration
             * has not been run, which by the owner's decision includes production. Returning TRUE
             * means "proceed", so an installation without the table behaves exactly as it did
             * before this service existed -- the feature is additive and cannot refuse a
             * legitimate payment because a migration is outstanding.
             *
             * It is logged at `warning` rather than silently, because an installation that MEANT
             * to have the table and does not has lost its idempotency guarantee and nobody would
             * otherwise know.
             */
            Log::warning('gateway reference not recorded: the table is absent', [
                'gateway' => $gateway,
                'store_id' => $storeId,
            ]);

            return self::CLAIM_UNPROTECTED_TABLE_ABSENT;
        }

        if (! self::usable($storeId, $reference)) {
            /*
             * THIS PATH WAS SILENT, and it is the one that matters most.
             *
             * A missing table is an operator's outstanding migration -- expected, and logged. An
             * unusable store id or an empty reference is a **programming error in the caller**:
             * nothing was recorded, nothing refused, and no line anywhere said so, so a writer
             * that passed `''` believed it was protected forever. Logged at warning with the
             * reason, never with the reference value itself.
             */
            Log::warning('gateway reference not recorded: the store id or reference is unusable', [
                'gateway' => $gateway,
                'store_id' => $storeId,
                'reference_is_empty' => trim($reference) === '',
            ]);

            return self::CLAIM_UNPROTECTED_UNUSABLE_INPUT;
        }

        try {
            DB::table(self::TABLE)->insert([
                'store_id' => (int) $storeId,
                'gateway' => $gateway,
                'reference' => $reference,
                'order_id' => null,
                'amount' => $amount,
                'capture_state' => self::state($captureState),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return self::CLAIM_RECORDED;
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            /* ALREADY SEEN. The engine refused it, which is the answer rather than a failure. */
            Log::warning('gateway capture replayed: the reference is already recorded', [
                'gateway' => $gateway,
                'store_id' => $storeId,
            ]);

            return self::CLAIM_REPLAY;
        } catch (\Illuminate\Database\QueryException $e) {
            /*
             * Older engines and drivers report a duplicate key as a plain QueryException rather
             * than the typed one, so the SQLSTATE is checked rather than the class alone. 23000 is
             * the integrity-constraint class; any other code is a real fault and must not be read
             * as "already seen", because that would turn a broken database into a silent refusal
             * of every payment.
             */
            if ((string) ($e->errorInfo[0] ?? '') === '23000') {
                Log::warning('gateway capture replayed (23000): the reference is already recorded', [
                    'gateway' => $gateway,
                    'store_id' => $storeId,
                ]);

                return self::CLAIM_REPLAY;
            }

            Log::error('gateway reference could not be recorded', [
                'gateway' => $gateway,
                'store_id' => $storeId,
                'error' => $e->getMessage(),
            ]);

            return self::CLAIM_UNPROTECTED_STORE_FAULT;
        }
    }

    /**
     * Bind a recorded capture to the order it produced.
     *
     * Called AFTER the order row exists. It never creates the reference row: a bind with no prior
     * `claim()` would mean an order was written for a capture nobody recorded, which is a defect to
     * see rather than to paper over.
     *
     * @return bool true when a row was bound
     */
    public static function bind($storeId, string $gateway, string $reference, $orderId): bool
    {
        if (! self::available() || ! self::usable($storeId, $reference) || empty($orderId)) {
            return false;
        }

        /*
         * `whereNull('order_id')` is the idempotency of the BIND, distinct from the claim's. A
         * re-delivered webhook must not move an existing binding to a different order, so a row
         * that is already bound is left exactly as it is and the caller learns nothing was done.
         */
        $bound = DB::table(self::TABLE)
            ->where('store_id', (int) $storeId)
            ->where('gateway', $gateway)
            ->where('reference', $reference)
            ->whereNull('order_id')
            ->update([
                'order_id' => (int) $orderId,
                'bound_at' => now(),
                'updated_at' => now(),
            ]);

        return $bound > 0;
    }

    /**
     * Record a capture that is ALREADY KNOWN TO BELONG TO AN ORDER, bound in the one insert.
     *
     * WHY THIS IS NOT `claim()` FOLLOWED BY `bind()`, which is the obvious spelling and the wrong
     * one here. Those two exist for the gateway RETURN, where the sequence is genuinely "may I
     * proceed?" then "the order now exists": the claim is the replay control and it must happen
     * BEFORE any write. This method serves the other shape -- `P04-P6-05`'s refund rail, where the
     * provider's capture identifier was obtained at INITIATION and the order has just been saved,
     * so there is nothing to decide and no window in which the row may sit unbound. A claim-then-
     * bind pair there leaves an ORPHAN on any failure between the two, and an orphan is not
     * cosmetic: {@see unreconciled()} is `whereNull('order_id')`, so it would appear in the
     * merchant's "captures that produced no order" review queue -- a false report of a payment
     * taken without an order, which is the one thing that queue exists to make trustworthy.
     *
     * IDEMPOTENT ON THE UNIQUE KEY, and `insertOrIgnore()` rather than a read-then-insert: the
     * store/gateway/reference index is the authority, and a re-delivered return that records the
     * same Stripe session twice must change nothing rather than raise. A row that is already there
     * -- bound to this order or to another -- is LEFT EXACTLY AS IT IS, which is the same posture
     * `bind()`'s `whereNull('order_id')` takes and for the same reason: a second statement about
     * which order a capture produced is a defect to see, not a value to overwrite.
     *
     * @return bool true when this call wrote the row
     */
    public static function recordBoundCapture(
        $storeId,
        string $gateway,
        string $reference,
        $orderId,
        ?string $amount = null,
        string $captureState = self::UNKNOWN
    ): bool {
        if (! self::available() || ! self::usable($storeId, $reference) || empty($orderId)) {
            return false;
        }

        try {
            return DB::table(self::TABLE)->insertOrIgnore([
                'store_id' => (int) $storeId,
                'gateway' => $gateway,
                'reference' => $reference,
                'order_id' => (int) $orderId,
                'amount' => $amount,
                'capture_state' => self::state($captureState),
                'bound_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]) > 0;
        } catch (\Illuminate\Database\QueryException $theRowCouldNotBeWritten) {
            \App\Support\Database\RetriedTransaction::rethrowIfLost($theRowCouldNotBeWritten);
            /*
             * NEVER FATAL TO THE CALLER. The only caller is on the checkout return, immediately
             * after a PAID order has been saved: a refund reference that cannot be written is a
             * refund that will refuse later for want of evidence, which is the honest degradation
             * this whole rail is built on. Failing the request instead would lose the order.
             */
            Log::error('gateway capture could not be recorded against its order', [
                'gateway' => $gateway,
                'store_id' => $storeId,
                'order_id' => $orderId,
                'error' => $theRowCouldNotBeWritten->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * The PROVIDER's own capture reference for one order on one gateway, or null.
     *
     * The inverse of {@see orderFor()}, and the read `P04-P6-05`'s refund rail needs: a refund
     * names the capture in the provider's identifier, and the order is what the merchant acts on.
     * Indexed by `ogr_store_order_index`.
     *
     * STORE-SCOPED, like every other read here. `orders` is not in `config/tenancy.php`'s
     * `scoped_models` and `null_tenant => 'open'` means the global scope adds no predicate for any
     * principal, so a reference looked up by order id alone would cross tenants -- and the value it
     * returns is about to be handed to a payment provider as the thing to take money back from.
     *
     * ONE ROW IS EXPECTED AND THE NEWEST WINS IF THERE ARE MORE. A store that recorded two captures
     * against one order has a reconciliation break; this read is not where it is adjudicated, and
     * returning the most recent is the answer least likely to name a superseded attempt.
     */
    public static function referenceFor($storeId, string $gateway, $orderId): ?string
    {
        if (! self::available() || ! is_numeric($storeId) || (int) $storeId <= 0 || empty($orderId)) {
            return null;
        }

        $reference = DB::table(self::TABLE)
            ->where('store_id', (int) $storeId)
            ->where('gateway', $gateway)
            ->where('order_id', (int) $orderId)
            ->orderByDesc('id')
            ->value('reference');

        return is_string($reference) && trim($reference) !== '' ? trim($reference) : null;
    }

    /** The order this capture produced, or null — which is the F216 review case, not an error. */
    public static function orderFor($storeId, string $gateway, string $reference)
    {
        if (! self::available() || ! self::usable($storeId, $reference)) {
            return null;
        }

        return DB::table(self::TABLE)
            ->where('store_id', (int) $storeId)
            ->where('gateway', $gateway)
            ->where('reference', $reference)
            ->value('order_id');
    }

    /**
     * Is this capture already recorded? A READ, with no side effect of any kind.
     *
     * WHY A READ EXISTS BESIDE `claimState()`, which already answers "replay" authoritatively.
     * `GuardsGatewayReturn::claimGatewayReturnDurably()` claims EVERY identity a return can be
     * known by, and before this method it did so in ONE pass -- so a replay detected on the second
     * identity had already INSERTED a row for the first. That row can never be bound (the return is
     * refused, so no order exists) and there is no `settle()` by owner decision D-29.4, so it sat
     * in `unreconciled()` for ever: one orphan per attempt, attacker-driven. The caller now reads
     * every identity first and writes nothing when any of them is already there.
     *
     * IT IS NOT A REPLACEMENT FOR THE INSERT'S OWN ANSWER. A read then an insert is not atomic, so
     * `claimState()`'s unique-constraint violation remains the authority on what is a replay; this
     * only avoids WRITING on a refusal that is already visible.
     *
     * FALSE WHEN THE TABLE IS ABSENT, which is production by owner decision -- the same fail-open
     * posture as every other method here, and it leaves `claimState()` to log and classify.
     */
    public static function recorded($storeId, string $gateway, string $reference): bool
    {
        if (! self::available() || ! self::usable($storeId, $reference)) {
            return false;
        }

        return DB::table(self::TABLE)
            ->where('store_id', (int) $storeId)
            ->where('gateway', $gateway)
            ->where('reference', $reference)
            ->exists();
    }

    /**
     * Captures in this store that produced no order — the review queue D-29.4 requires.
     *
     * `rejected` is excluded: the gateway was reachable and said no, so there is nothing to settle
     * and a queue that lists failed payments is a queue nobody reads. The same reasoning
     * `StoreNotificationService::captureWithoutOrder()` records for its own notification.
     */
    public static function unreconciled($storeId)
    {
        if (! self::available() || ! is_numeric($storeId)) {
            return collect();
        }

        return DB::table(self::TABLE)
            ->where('store_id', (int) $storeId)
            ->whereNull('order_id')
            ->whereNotIn('capture_state', [self::REJECTED, self::SETTLED_BALANCE])
            ->orderByDesc('created_at')
            ->get();
    }

    /**
     * This capture settled an outstanding balance on an order that already existed.  `GAP-407`.
     *
     * The queue stops showing it, and the row keeps saying truthfully that no order came of it.
     * {@see SETTLED_BALANCE} carries the whole argument for why this is not a binding and not a
     * merchant attestation; what follows is only what the method refuses.
     *
     * **IT NEVER INSERTS.** An absent row means the claim was one of the three `UNPROTECTED_*`
     * outcomes — no row was ever written — and inserting one here would manufacture a capture
     * record from a settlement, which is the opposite direction of travel. Nothing to reconcile is
     * not a problem to report.
     *
     * **IT NEVER MOVES A BOUND ROW.** `whereNull('order_id')` is the same guard {@see bind()}
     * uses, for a stronger reason: a row that already names an order is a statement that this
     * capture produced it, and a settlement claim arriving afterwards would be a second,
     * contradictory statement about the same money. The row is left exactly as it is.
     *
     * **IT NEVER MOVES A `rejected` ROW.** The gateway was reachable and said no, so there was no
     * money to settle a balance with. A settlement on top of a refusal would hide the refusal.
     *
     * @param  array<int, string>  $references  every identity the claim was keyed on — `B2`: a
     *                                          return is claimed under each one it can be known
     *                                          by, so settling only the first would leave the
     *                                          others in the queue as cosmetic duplicates.
     * @return int how many rows this call moved — 0 is a legitimate answer and the caller logs it
     */
    public static function settledAgainstBalance($storeId, string $gateway, array $references): int
    {
        if (! self::available() || ! is_numeric($storeId) || (int) $storeId <= 0) {
            return 0;
        }

        $moved = 0;

        foreach ($references as $reference) {
            if (! is_string($reference) || ! self::usable($storeId, $reference)) {
                continue;
            }

            try {
                $moved += DB::table(self::TABLE)
                    ->where('store_id', (int) $storeId)
                    ->where('gateway', $gateway)
                    ->where('reference', $reference)
                    ->whereNull('order_id')
                    ->where('capture_state', '!=', self::REJECTED)
                    ->update([
                        'capture_state' => self::SETTLED_BALANCE,
                        'updated_at' => now(),
                    ]);
            } catch (\Throwable $e) {
                /*
                 * FAILS OPEN ON THE QUEUE, which is the safe direction here and the opposite of
                 * the usual rule. The money has already arrived and the balance is already
                 * settled; the only thing at stake is whether the merchant sees a row they cannot
                 * act on. Letting this throw would turn a cosmetic queue entry into a 500 on a
                 * money path, after the charge.
                 */
                Log::warning('Gateway capture not reconciled against a settled balance.', [
                    'site' => self::class . '::settledAgainstBalance',
                    'store_id' => (int) $storeId,
                    'gateway' => $gateway,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $moved;
    }

    private static function state(string $captureState): string
    {
        return in_array($captureState, [self::CONFIRMED, self::UNKNOWN, self::REJECTED], true)
            ? $captureState
            : self::UNKNOWN;
    }

    /**
     * A store and a reference this service can key on.
     *
     * An empty reference would make every unreferenced capture in a store collide on the unique
     * key and refuse the second one as a replay, which would turn a missing gateway field into a
     * refused payment. Proceeding unrecorded is the lesser harm and is logged by the caller.
     */
    private static function usable($storeId, string $reference): bool
    {
        return is_numeric($storeId) && (int) $storeId > 0 && trim($reference) !== '';
    }

    /**
     * PUBLIC because the review surface needs it, and it is a read-only question.
     *
     * It was `private static` and `StoreFinanceController` called it anyway, which made the HTML
     * branch of the review page an UNCONDITIONAL HTTP 500 for every merchant who opened it —
     * `Error: Call to private method ... from scope App\Http\Controllers\StoreFinanceController`.
     * Found by an independent review of my own change, and MISSED BY ALL ELEVEN OF MY OWN TESTS
     * because every one of them drove `getJson()`, which takes the `expectsJson()` branch and
     * returns before this line is reached. A handler with two branches needs a test on each.
     */
    public static function available(): bool
    {
        return \Illuminate\Support\Facades\Schema::hasTable(self::TABLE);
    }
}
