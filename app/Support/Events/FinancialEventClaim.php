<?php

namespace App\Support\Events;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * `DATA-010` — «منع إعادة تنفيذ الأحداث المالية والمخزنية.»
 * *Prevent re-execution of financial and inventory events.*
 *
 * THE SHARED CLAIM PRIMITIVE: take the right to run an effect ONCE, from the database, without
 * reading first. `claim()` returns {@see CLAIMED} to exactly one caller however many ask, because
 * the answer is a UNIQUE index refusing the second INSERT rather than a check in PHP.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *  WHY THIS EXISTS WHEN SIX MECHANISMS ALREADY WORK, AND WHAT IT DOES NOT DO
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The migration's header carries the measurement: COD collection, external channel orders, plan
 * payment completion, operator approvals, stock restored on a cancel and commission reversal each
 * already refuse re-execution, each by its own correct mechanism. **None of them is touched by this
 * class, and that is a scope rule rather than caution** — `ARCH-002` and `EX-002` forbid a parallel
 * engine, and two deciders that can disagree need a reconciler nobody has written.
 *
 * What is missing is the primitive, and the cost of its absence is already written down in this
 * repository, in `channel_order_imports`' own header:
 *
 *   > *"A second channel that imports orders would have to reinvent it, and the obvious
 *   > reinvention is the broken one: read, then insert if absent, which races."*
 *
 * A read-then-write passes every test ever written for it, because a test does not race. That is
 * what makes this worth sharing rather than re-deriving: the next financial or inventory event gets
 * the guarantee from the schema instead of from an author's care.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *  THE LESSON THIS CLASS INHERITS, AND IT WAS PAID FOR ONCE ALREADY
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `ExternalOrderImport::claim()` caught `QueryException` UNCONDITIONALLY and answered "already
 * imported" to EVERY database error — a data-too-long value, a deadlock under the very concurrency
 * it existed to be correct under, a column missing after a partial migration. An importer told
 * "already imported" SKIPS the event. So the failure mode was not a duplicate but a SILENTLY
 * DROPPED one, which is strictly worse, because a duplicate is visible and an absence is not. Fixed
 * there on 2026-12-03.
 *
 * So, here, by construction:
 *
 *   - **THE TEST IS THE ROW, NOT THE SQLSTATE.** Parsing driver error codes would be a per-engine
 *     census of exactly the kind this project's standing lesson says is always short by one
 *     spelling. Asking whether the row is really on record is engine-agnostic and answers the
 *     question that matters. Under a race it is still right: the winner's row is committed by the
 *     time the loser's violation fires, so the loser sees it.
 *   - **AN UNKNOWN IS ITS OWN ANSWER.** {@see REFUSED_WRITE_FAILED} is not {@see ALREADY_CLAIMED}.
 *     A deadlock leaves no row, so it reads as "nothing is known", which is the fail-closed answer:
 *     the caller must neither run the effect nor record it as done.
 *   - **NEVER DECIDE WITH `!== CLAIMED`.** Use {@see isAlreadyDone()} to decide whether to SKIP and
 *     {@see mayProceed()} to decide whether to RUN. Those two are not complements, and the gap
 *     between them is the unknown above. This is the one API misuse that reintroduces the defect.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *  THE CALLER'S CONTRACT
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * 1. `claim()` BEFORE the effect, never after. A claim taken afterwards cannot prevent anything.
 * 2. Run the effect only on {@see mayProceed()}.
 * 3. `complete()` when it has finished, with what it reported.
 * 4. `release()` if it THREW, so the event can be retried. Without that a crash leaves a claim
 *    nobody can satisfy and nobody can retry — `TwoPersonApproval`'s own history is the precedent:
 *    an executor that threw left a row that could be neither retried nor rejected, and it was
 *    invisible because nothing distinguished it from a decided one.
 *
 * A caller that cannot honour step 4 should say so, because the failure is a stuck event rather
 * than a double one — the safer of the two, and still a defect.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *  NO METHOD HERE IS SAFE BEHIND A REQUEST-DRIVEN SURFACE
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * **EVERY WRITE AND EVERY LOOKUP ON THIS CLASS FILTERS ON `event_type` + `event_key` AND NOTHING
 * ELSE.** That is the design — the key is globally unique within its type, and `store_id` is
 * deliberately outside it — but it means NONE of these methods is a tenant boundary, and a route
 * that passed a request value into any of them would hand one tenant another tenant's claim:
 *
 *   - `complete()` would let any caller mark another tenant's in-flight event FINISHED, with an
 *     outcome of their choosing. The real effect never ran, and nothing would ever retry it.
 *   - `release()` would re-arm a second execution of somebody else's event — the single harm this
 *     class exists to prevent.
 *   - `isClaimed()` is a cross-tenant EXISTENCE ORACLE: it answers for any key, so it discloses
 *     whether another store has processed a given order, settlement or payment.
 *
 * `claimsForStore()` is the ONE method shaped for a surface, and even it performs no
 * authorization — see its own docblock. These belong on the code path that owns the effect: a
 * `catch`, a job's retry, a console command. If an operator ever needs to clear a stuck claim by
 * hand, that is a dangerous action in `IAM-003`'s sense and belongs behind `TwoPersonApproval`,
 * not behind a button.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *  THE FAILURE MODE THE FIRST CALLER CANNOT SEE, AND MUST BE TOLD ABOUT
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `claim()` answers {@see ALREADY_CLAIMED} the same way whether the existing row is THE CALLER'S
 * OWN EVENT or **another tenant's row under a colliding key** — and the caller cannot tell the
 * difference, because `claimsForStore()` is scoped and will never show them the row that blocked
 * them. Tenant B is told to skip a real financial event, the reason is invisible to B, and the
 * evidence sits in a row B is not allowed to read.
 *
 * **A SILENTLY SKIPPED FINANCIAL EVENT WITH NO OBSERVABLE CAUSE IS THE WORST OUTCOME THIS CLASS
 * CAN PRODUCE** — worse than the double execution it prevents, because a double is noticed and an
 * absence is not. It is reachable ONLY by breaking the key rule, which is why that rule is stated
 * at {@see claim()} and in the migration header as well as here: key on something globally unique
 * (`'order:' . $order->id`), never on a per-tenant counter (an invoice number, a per-store import
 * row number).
 *
 * Two things a caller should therefore do. Namespace the key with the identifier's SOURCE when it
 * is not a platform primary key — `'zid:order:' . $external` rather than `'order:' . $external` —
 * and log the `ALREADY_CLAIMED` answer at the call site with its key, so a skipped event leaves a
 * trace somebody can correlate even when the blocking row is not theirs to see.
 */
final class FinancialEventClaim
{
    public const TABLE = 'financial_event_claims';

    /** The right to run is YOURS. Exactly one caller is ever told this for a given key. */
    public const CLAIMED = 'claimed';

    /** Somebody already claimed it. The effect has run, or is running. Do NOT run it. */
    public const ALREADY_CLAIMED = 'already_claimed';

    /** The table is absent — a database that has not had the migration. Nothing is recorded. */
    public const UNAVAILABLE = 'unavailable';

    /** The key was empty or too long to be an identity. Nothing is recorded. */
    public const REFUSED_BAD_KEY = 'refused_bad_key';

    /**
     * The write was refused by something that is NOT the dedup key, and no row exists.
     *
     * NOT a duplicate and NOT a claim: nothing is known. Fail closed.
     */
    public const REFUSED_WRITE_FAILED = 'refused_write_failed';

    public function __construct(private readonly ConnectionInterface $db)
    {
    }

    /**
     * May the caller run the effect? TRUE for exactly one claimant.
     *
     * Deliberately NOT `$outcome !== self::ALREADY_CLAIMED`: that reading would run the effect on
     * {@see UNAVAILABLE} and on {@see REFUSED_WRITE_FAILED}, which is an unguarded execution
     * wearing a guard's clothes.
     */
    public static function mayProceed(string $outcome): bool
    {
        return $outcome === self::CLAIMED;
    }

    /**
     * Has this event already been done, so the caller should SKIP it quietly?
     *
     * Deliberately NOT `! mayProceed()`. The two are not complements, and the gap between them —
     * an unknown — must be handled as neither: not run, and not recorded as done.
     */
    public static function isAlreadyDone(string $outcome): bool
    {
        return $outcome === self::ALREADY_CLAIMED;
    }

    public function available(): bool
    {
        return $this->db->getSchemaBuilder()->hasTable(self::TABLE);
    }

    /**
     * Claim the right to run one financial or inventory event, identified by type and key.
     *
     * **THE KEY MUST BE UNIQUE INSIDE ITS TYPE ACROSS THE WHOLE PLATFORM, NOT PER STORE.**
     * `store_id` is recorded for attribution and is NOT part of the unique key — if it were, the
     * same event could be claimed once per store, which is the re-execution this prevents. So a key
     * built from a per-tenant counter (an invoice number, a per-store import row number) would
     * collide across tenants and refuse a second merchant's REAL event as a duplicate. Key on
     * something globally unique: `'order:' . $order->id` is, because `orders.id` is; `'invoice:7'`
     * is not. This is the one way to use this class wrongly.
     *
     * @param  string  $type     the kind of event, e.g. `historical_order_import`
     * @param  string  $key      its platform-unique identity within that type
     * @param  int|null  $storeId the tenant, where one is known. Recorded, never part of the key
     * @param  array<string,mixed>  $context  anything a human auditing the ledger should see.
     *                                        NEVER an amount: the figure belongs on the ledger the
     *                                        event writes, and a second copy here would be a
     *                                        second figure that nothing reconciles
     */
    public function claim(string $type, string $key, ?int $storeId = null, array $context = []): string
    {
        if (! $this->available()) {
            return self::UNAVAILABLE;
        }

        $type = trim($type);
        $key = trim($key);

        /*
         * AN EMPTY IDENTIFIER WOULD COLLIDE WITH EVERY OTHER EMPTY ONE, so "duplicate" would stop
         * meaning anything and the FIRST event of every type would block all the others. Refused
         * rather than normalised into something, which is `ExternalOrderImport`'s choice and for
         * the same reason.
         *
         * AND TOO LONG IS REFUSED HERE RATHER THAN BY THE ENGINE, because SQLite enforces no length
         * and MySQL in strict mode errors — so without this the same call would claim on one engine
         * and answer `refused_write_failed` on the other, and the suite could not show it. The
         * widths are the migration's: `varchar(50)` and `varchar(190)`.
         */
        if ($type === '' || $key === '' || mb_strlen($type) > 50 || mb_strlen($key) > 190) {
            return self::REFUSED_BAD_KEY;
        }

        try {
            $this->db->table(self::TABLE)->insert([
                'event_type' => $type,
                'event_key' => $key,
                'store_id' => $storeId,
                'claimed_at' => now(),
                'completed_at' => null,
                'outcome' => null,
                'context' => $context === [] ? null : json_encode($context),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return self::CLAIMED;
        } catch (QueryException $e) {
            /*
             * THE ROW DECIDES. See the class docblock: an unconditional catch here is the measured
             * defect that silently DROPPED events in this class's older sibling.
             */
            if (! $this->rowExists($type, $key)) {
                /*
                 * `$e->getMessage()` IS NOT JUST AN ERROR STRING — IT CONTAINS THE BOUND VALUES.
                 * `QueryException::formatMessage()` builds it as the driver's message plus
                 * `Str::replaceArray('?', $bindings, $sql)`, so this line writes the whole INSERT
                 * with every binding substituted — INCLUDING the caller's `context` JSON — into
                 * `storage/logs`. Measured in `vendor/laravel/framework`, not assumed.
                 *
                 * It is logged anyway, because a non-duplicate write failure on a money path is
                 * exactly what an operator has to be able to read. What bounds the exposure is the
                 * rule already stated at `claim()`: `context` is for what a human auditing the
                 * ledger should see and NEVER an amount, because the figure belongs on the ledger
                 * the event writes. A caller that puts a card number, an address or a token in
                 * `context` puts it in the log file too, and the same is true at the two
                 * `Log::warning`/`Log::error` calls below.
                 */
                Log::error('a financial event claim failed and is NOT a duplicate', [
                    'event_type' => $type,
                    'event_key' => $key,
                    'store_id' => $storeId,
                    'exception' => get_class($e),
                    'message' => $e->getMessage(),
                ]);

                return self::REFUSED_WRITE_FAILED;
            }

            return self::ALREADY_CLAIMED;
        }
    }

    /**
     * Record that the claimed effect finished, and what it reported.
     *
     * NOT REQUIRED FOR CORRECTNESS — the claim alone prevents the second execution. This is what
     * makes a crashed run DISTINGUISHABLE from a finished one, which is the state
     * `TwoPersonApproval` learned the hard way is worth being able to see.
     *
     * @return bool whether the row was updated. False means the claim is not there, which a caller
     *              should treat as a bug in its own sequencing rather than ignore
     */
    public function complete(string $type, string $key, string $outcome): bool
    {
        if (! $this->available()) {
            return false;
        }

        try {
            return $this->db->table(self::TABLE)
                ->where('event_type', trim($type))
                ->where('event_key', trim($key))
                ->whereNull('completed_at')
                ->update([
                    'completed_at' => now(),
                    'outcome' => mb_substr($outcome, 0, 50),
                    'updated_at' => now(),
                ]) === 1;
        } catch (QueryException $e) {
            Log::warning('a financial event claim could not be completed', [
                'event_type' => $type, 'event_key' => $key, 'message' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Give the claim back because the effect THREW, so the event can be retried.
     *
     * ONLY AN UNCOMPLETED CLAIM, and the `whereNull('completed_at')` is the whole safety of this
     * method: releasing a COMPLETED claim would re-arm the double execution the class exists to
     * prevent, so a caller that calls this on the wrong path cannot cause one.
     *
     * The row is DELETED rather than flagged. A flag would need every reader to remember to filter
     * it, and the unique key is what gives the guarantee — a released claim must stop occupying the
     * key or the retry is refused as a duplicate. The attempt is not lost: it is logged here, and
     * the caller's own failure path is where an operator-visible record belongs.
     *
     * **NOT FOR A REQUEST-DRIVEN SURFACE**, and neither are `complete()` and `isClaimed()` — the
     * warning was written here first and then moved to the class docblock, because it is a
     * property of every method on this class and not of this one. Releasing a claim happens to be
     * the most dangerous of the three, since it is what makes a second execution possible again.
     *
     * @return bool whether a claim was released
     */
    public function release(string $type, string $key, string $reason): bool
    {
        if (! $this->available()) {
            return false;
        }

        try {
            $released = $this->db->table(self::TABLE)
                ->where('event_type', trim($type))
                ->where('event_key', trim($key))
                ->whereNull('completed_at')
                ->delete() === 1;
        } catch (QueryException $e) {
            Log::error('a financial event claim could not be released and the event is now stuck', [
                'event_type' => $type, 'event_key' => $key, 'message' => $e->getMessage(),
            ]);

            return false;
        }

        if ($released) {
            Log::warning('a financial event claim was released after a failed effect', [
                'event_type' => $type, 'event_key' => $key, 'reason' => $reason,
            ]);
        }

        return $released;
    }

    /** Has this event been claimed at all — whether or not it completed? */
    public function isClaimed(string $type, string $key): bool
    {
        return $this->available() && $this->rowExists(trim($type), trim($key));
    }

    /**
     * Claims this store has taken, most recent first.
     *
     * REFUSES AN UNRESOLVED TENANT rather than answering for the rows whose `store_id` is NULL.
     * CLAUDE.md records that `null_tenant => 'open'` makes an unresolved tenant add no predicate,
     * and a merchant-facing read that returned the untenanted rows would be a cross-tenant answer
     * dressed as an empty filter. `ExternalOrderImport` refuses the same question for the same
     * reason: a surface over NULL-tenant rows must be operator-only.
     *
     * **`$storeId` MUST BE DERIVED FROM THE AUTHENTICATED PRINCIPAL, NEVER FROM REQUEST INPUT.**
     * This method filters on the id it is handed and performs NO authorization — it cannot, because
     * it has no principal. `->claimsForStore($request->store_id)` is therefore not a tenant check
     * at all: it compares the caller's own two values, which CLAUDE.md records as the shape behind
     * four separate defects in this codebase. A handler calling this derives the store from the
     * principal (`getCurrentStore()`, the owned-store resolver its own surface already uses) and
     * passes that. The refusal of `null`/`<= 0` is a fail-closed default, not a substitute.
     *
     * @return list<object>
     */
    public function claimsForStore(?int $storeId, ?string $type = null): array
    {
        if (! $this->available() || $storeId === null || $storeId <= 0) {
            return [];
        }

        $query = $this->db->table(self::TABLE)->where('store_id', $storeId);

        if ($type !== null && trim($type) !== '') {
            $query->where('event_type', trim($type));
        }

        return $query->orderByDesc('claimed_at')->orderByDesc('id')->get()->all();
    }

    /**
     * Is the claim really on record? The one question that separates a duplicate from a failure.
     *
     * ITS OWN FAILURE ANSWERS `false`, which keeps the whole path fail-closed: a connection that
     * has gone away cannot produce {@see ALREADY_CLAIMED}, because the only route to that answer is
     * a row this method SAW.
     */
    private function rowExists(string $type, string $key): bool
    {
        try {
            return $this->db->table(self::TABLE)
                ->where('event_type', $type)
                ->where('event_key', $key)
                ->exists();
        } catch (QueryException) {
            return false;
        }
    }
}
