<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * A VERIFIED CASH COLLECTION EVENT -- the only thing that settles a COD order.
 * ===========================================================================
 *
 * OWNER DECISION, 2026-10-24, FINAL:
 *
 *     "Withdraw the Delivered-based COD payment/settlement trigger now. Delivered must never, by
 *      itself, mark COD as Paid or credit a merchant wallet. Require a separate verified cash
 *      collection event, recording the collector (merchant, courier or delivery company),
 *      collection amount, time and supporting evidence. Keep order delivery reporting separate
 *      from cash collection and financial settlement reporting. Preserve historical records and
 *      avoid destructive migration. Implement the safe state transitions and required tests now;
 *      any schema-dependent accounting functionality remains gated on GATE F."
 *
 * This class is the "separate verified cash collection event". It is the seam, and the seam is
 * what the decision asks for NOW; the persistence behind it is schema-dependent and therefore
 * waits for GATE F, which is the other half of the same sentence.
 *
 * ===========================================================================================
 *  WHY A SERVICE THAT CANNOT YET WRITE ANYTHING IS THE RIGHT THING TO BUILD
 * ===========================================================================================
 *
 * The alternative was to withdraw the Delivered trigger and stop -- leaving COD with no route to
 * Paid except a merchant flipping a dropdown, and no definition anywhere of what a collection IS.
 * That would make the next person to implement this invent the four fields again, probably
 * differently, and probably inside whatever controller happened to need them. The decision names
 * those four fields precisely; they belong in one place, with the rules that make an event
 * VERIFIED rather than merely recorded.
 *
 * So: the shape is defined and enforced here, `record()` refuses loudly while the table is
 * absent, and `verifiedCollectionFor()` answers null. Nothing silently half-works.
 *
 * ===========================================================================================
 *  WHAT MAKES AN EVENT *VERIFIED* RATHER THAN MERELY WRITTEN
 * ===========================================================================================
 *
 * All four of the owner's fields, each refused when missing rather than defaulted:
 *
 *   collector_type   one of COLLECTOR_TYPES -- merchant, courier, delivery_company. Not free text:
 *                    "who collected" is a question with three answers in this product, and an
 *                    unrecognised fourth is a mistake, not a new kind of collector.
 *   collector_id     WHICH merchant, courier or company. A type without an id names nobody and
 *                    cannot support the collector-liability distinction the decision asks to keep.
 *   amount           strictly positive. Zero is not a collection.
 *   collected_at     when the cash changed hands -- NOT when the row was written. They differ, and
 *                    reconciliation keys on the former.
 *   evidence         the supporting evidence, non-empty. What counts as sufficient is the owner's
 *                    to define per store; that it EXISTS is enforced here.
 *
 * `recorded_by` is captured separately from `collector_id` on purpose: the person who enters the
 * event into the system is often not the person who took the money, and collapsing them destroys
 * exactly the collector-liability trail the decision asks to preserve.
 *
 * ===========================================================================================
 *  WHAT THIS CLASS DELIBERATELY DOES NOT DO
 * ===========================================================================================
 *
 * IT DOES NOT CREDIT A WALLET. It records that cash was collected; `OrderFinancialService` decides
 * what that means for a merchant's balance, and that service's tables are themselves behind
 * GATE F. The decision asks for delivery, collection and settlement to stay SEPARATE, and three
 * separate things are three separate classes.
 *
 * IT DOES NOT TOUCH HISTORICAL ROWS. "Preserve historical records and avoid destructive
 * migration": existing COD orders already marked Paid under the withdrawn trigger keep that
 * status. They are not re-opened, not reversed and not back-filled with invented events. The
 * draft migration creates a table and alters nothing.
 */
class CodCollectionService
{
    /**
     * The table this writes. Declared by NO migration -- see the draft under _gate_f_pending/.
     *
     * AND THE TWO `DB::table()` CALLS BELOW SPELL IT OUT AS A LITERAL RATHER THAN USING THIS
     * CONSTANT, WHICH IS DELIBERATE DUPLICATION. `RawQueryTenancyInventoryTest`'s per-table
     * exposure ratchet -- the one its own docblock calls "the ratchet that matters", because it
     * fails when a table's unscoped-query count goes UP -- matches
     * `/DB::table\s*\(\s*['"]([a-zA-Z0-9_]+)['"]/`. It can only see a QUOTED LITERAL. Written
     * as `DB::table(self::TABLE)` these two statements were invisible to it: the per-directory
     * COUNT moved from 143 to 145 and the per-table exposure map did not gain a row at all, so a
     * later change dropping the `store_id` predicate would have raised no alarm anywhere.
     *
     * Being legible to the tenancy ratchet is worth more than not repeating a string. The
     * constant stays for `Schema::hasTable()` and as the public name other code and the tests
     * refer to, and `test_the_table_constant_and_the_literals_agree` pins the two together so
     * they cannot drift.
     */
    public const TABLE = 'cod_collection_events';

    /** Who may have taken the cash. The decision names exactly these three. */
    public const COLLECTOR_TYPES = ['merchant', 'courier', 'delivery_company'];

    /** Money comparison tolerance, matching PaymentVerificationService::codMayBeSettled(). */
    private const AMOUNT_TOLERANCE = 0.005;

    /** Is the schema-dependent half available? Everything else keys on this. */
    public function isAvailable(): bool
    {
        try {
            return Schema::hasTable(self::TABLE);
        } catch (\Throwable $e) {
            // A connection that cannot answer is not an invitation to assume yes.
            return false;
        }
    }

    /**
     * Validate an event WITHOUT persisting it. Returns the reason it is not verifiable, or null.
     *
     * Separated from record() so the rules can be asserted, and asserted NOW, without a table --
     * which is what lets the required tests exist before GATE F rather than after.
     */
    public function rejectionReason(array $event): ?string
    {
        $type = strtolower(trim((string) ($event['collector_type'] ?? '')));

        if (!in_array($type, self::COLLECTOR_TYPES, true)) {
            return 'collector_type must be one of: ' . implode(', ', self::COLLECTOR_TYPES);
        }

        if (filter_var($event['collector_id'] ?? null, FILTER_VALIDATE_INT) === false
            || (int) $event['collector_id'] <= 0) {
            return 'collector_id must identify WHICH ' . $type . ' collected the cash';
        }

        if (!is_numeric($event['amount'] ?? null) || (float) $event['amount'] <= 0.0) {
            return 'amount must be a positive number; zero is not a collection';
        }

        $collectedAt = is_scalar($event['collected_at'] ?? null) ? trim((string) $event['collected_at']) : '';

        if ($collectedAt === '') {
            return 'collected_at must record WHEN the cash changed hands, not when this row was written';
        }

        /*
         * AND IT MUST BE A TIME. `J57`.
         *
         * The non-empty check above is all this method had, and the draft column is a `timestamp`.
         * Under production's `strict => false` MySQL connection an unparseable string does not
         * fail the insert -- it coerces, and a zero date is a collection that happened at no time,
         * which is the one field reconciliation keys on. SQLite's affinity hides that entirely,
         * which is the class of defect `P01-SEC-13` survived on. Judged here rather than with a
         * `date` rule in the door, so the event's rules stay in ONE place and the refusal names
         * the field.
         */
        if (strtotime($collectedAt) === false) {
            return 'collected_at must be a date and time that can be read; "' . $collectedAt . '" cannot';
        }

        if (trim((string) ($event['evidence'] ?? '')) === '') {
            return 'evidence must be present; what counts as sufficient is the store owner\'s to define';
        }

        return null;
    }

    /**
     * WHY THIS EVENT MAY NOT BE RECORDED AGAINST THIS ORDER, or null when it may. `J57`.
     *
     * SPLIT OUT OF `record()` SO THE RECORDING DOOR CAN SHOW THE MERCHANT THE REASON. That is not
     * cosmetic: `record()` answered a bare `false` for five different refusals, so a merchant whose
     * event was rejected could not tell a short collection from a missing signature, and neither
     * could a test -- the skill's fourteenth way a test passes for the wrong reason is a refusal
     * asserted without its reason, and a mutant that changes WHICH rule refuses is invisible to it.
     *
     * THE AVAILABILITY OF THE TABLE IS DELIBERATELY NOT ASKED HERE. It is an OPERATOR condition and
     * not a property of the event, the door reports it in its own sentence naming GATE F, and
     * `record()` still asks it separately with its own `critical` log. Folding it in would make
     * "your evidence is wrong" and "this platform cannot store anything yet" the same answer.
     *
     * @param  \App\Models\Order|object  $order
     */
    public function refusalFor($order, array $event): ?string
    {
        /*
         * A COLLECTION IS ONLY MEANINGFUL FOR CASH ON DELIVERY, and this check was missing.
         *
         * The owner's decision of 2026-10-24 is about COD; an event recorded against a card order
         * would assert that cash changed hands when the gateway already holds the money, and
         * `CodSettlementRule` would then read it as settling evidence. Asked through
         * `PaymentVerificationService::isCashOnDelivery()` so every spelling the platform
         * recognises is covered and this is not a fourth place that decides what COD means.
         */
        $paymentType = $order->payment_type ?? null;

        if (! app(PaymentVerificationService::class)->isCashOnDelivery(
            $paymentType === null ? null : (string) $paymentType
        )) {
            return 'payment_type is not cash on delivery, so there is no cash collection to record';
        }

        $reason = $this->rejectionReason($event);

        if ($reason !== null) {
            return $reason;
        }

        // The amount must settle what is owed. A short collection is a PARTIAL collection, which is
        // a different record this product does not yet have, and must not be written as if it were
        // a full one.
        $owed = (float) ($order->final_price ?? 0);

        if (abs((float) $event['amount'] - $owed) > self::AMOUNT_TOLERANCE) {
            return sprintf(
                'amount %.2f does not settle the order total %.2f; a partial collection is a '
                . 'different record this product does not have',
                (float) $event['amount'],
                $owed
            );
        }

        return null;
    }

    /**
     * Record a verified collection against an order.
     *
     * Returns false and logs when it cannot -- never throws, because the caller is a merchant
     * workflow and a missing table is an operator problem rather than that merchant's.
     *
     * @param \App\Models\Order $order
     */
    public function record($order, array $event): bool
    {
        $reason = $this->refusalFor($order, $event);

        if ($reason !== null) {
            Log::warning('COD collection refused: the event is not verifiable', [
                'order_id' => $order->id ?? null,
                'store_id' => $order->store_id ?? null,
                'reason' => $reason,
            ]);

            return false;
        }

        if (!$this->isAvailable()) {
            Log::critical('COD collection cannot be recorded: cod_collection_events has no table', [
                'order_id' => $order->id ?? null,
                'store_id' => $order->store_id ?? null,
                'gate' => 'GATE F -- promote the draft under database/migrations/_gate_f_pending/',
            ]);

            return false;
        }

        /*
         * THE INSERT IS GUARDED BECAUSE THE DRAFT SCHEMA HAS A UNIQUE INDEX ON `order_id`, AND THIS
         * METHOD'S OWN DOCBLOCK PROMISES IT NEVER THROWS. `J57`.
         *
         * One event per order is deliberate -- the draft says so in terms, because a second
         * collection against the same order is either a duplicate or a partial-collection record
         * and partial collection is a concept this product does not have. So a merchant recording
         * the same collection twice is an ORDINARY thing to do, and before this guard it was an
         * uncaught QueryException, i.e. HTTP 500 on a merchant workflow. The duplicate is refused
         * and logged, which is what "one event per order" should feel like.
         */
        try {
            DB::table('cod_collection_events')->insert([
                'order_id' => (int) $order->id,
                'store_id' => $order->store_id,
                'collector_type' => strtolower(trim((string) $event['collector_type'])),
                'collector_id' => (int) $event['collector_id'],
                'amount' => (float) $event['amount'],
                /*
                 * NORMALISED, NOT PASSED THROUGH. `rejectionReason()` has already proved this
                 * parses; writing the parsed value means the `timestamp` column receives a real
                 * time whatever format the merchant typed, instead of relying on the engine to
                 * interpret it -- and the engines disagree.
                 */
                'collected_at' => date('Y-m-d H:i:s', (int) strtotime(trim((string) $event['collected_at']))),
                'evidence' => (string) $event['evidence'],
                'recorded_by' => $event['recorded_by'] ?? (auth('web')->id() ?: null),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('COD collection refused: the event could not be written', [
                'order_id' => $order->id ?? null,
                'store_id' => $order->store_id ?? null,
                'reason' => 'one event per order is enforced by a unique index; this order may '
                    . 'already have a recorded collection',
                'exception' => $e::class,
            ]);

            return false;
        }

        return true;
    }

    /**
     * The verified collection for an order, or null.
     *
     * Null while the table is absent, which is what keeps
     * `PaymentVerificationService::codMayBeSettled()` refusing every COD order until GATE F.
     *
     * @param \App\Models\Order $order
     */
    public function verifiedCollectionFor($order): ?object
    {
        if ($order === null) {
            return null;
        }

        return $this->verifiedCollectionForOrder((int) ($order->id ?? 0), $order->store_id ?? null);
    }

    /**
     * The same read, keyed on the two values rather than on a model. `J57`.
     *
     * WHY BOTH EXIST. The credit guard in `OrderFinancialService::markFinancialAsPaid()` runs
     * inside a transaction that has already read the financial row RAW, so it holds an `order_id`
     * and a `store_id` and no `Order` instance -- and loading one there would be an Eloquent read
     * of a `Cachable` model from inside the write that brought us there, which CLAUDE.md records as
     * three measured false readings. `verifiedCollectionFor()` keeps its model-shaped signature for
     * the callers that have a model, and delegates, so there is still exactly ONE query.
     *
     * AND THERE IS STILL EXACTLY ONE `DB::table()` SITE FOR THE READ, which matters beyond tidiness:
     * `RawQueryTenancyInventoryTest`'s per-table exposure ratchet counts quoted literals, so a
     * second copy of this statement would move its figures and a second place would have to carry
     * the `store_id` predicate correctly for ever.
     *
     * @param  int  $orderId
     * @param  mixed  $storeId  the order's own store, from the caller's authenticated context
     */
    public function verifiedCollectionForOrder(int $orderId, $storeId): ?object
    {
        if ($orderId <= 0 || $storeId === null || !$this->isAvailable()) {
            return null;
        }

        try {
            /*
             * THE store_id PREDICATE IS WRITTEN AT THE CALL SITE, and it has to be: a raw
             * `DB::table()` query is invisible to every Eloquent global scope, so there is no
             * other remedy. `RawQueryTenancyInventoryTest` exists to make exactly this omission
             * impossible to ship quietly, and it caught the first version of this method, which
             * keyed on `order_id` alone.
             *
             * `order_id` IS UNIQUE IN THE DRAFT SCHEMA, so the predicate looks redundant today.
             * It is not, for two reasons. The unique index is the first thing that has to change
             * when partial collection is designed -- the draft says so in terms -- and at that
             * moment a read keyed on order_id alone becomes ambiguous rather than wrong, which is
             * the harder kind of bug to notice. And an order whose store_id disagrees with the
             * event's is a data fault that should return nothing rather than settle something.
             */
            return DB::table('cod_collection_events')
                ->where('order_id', $orderId)
                ->where('store_id', $storeId)
                ->orderBy('id')
                ->first();
        } catch (\Throwable $e) {
            return null;
        }
    }
}
