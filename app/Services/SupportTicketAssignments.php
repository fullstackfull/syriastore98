<?php

namespace App\Services;

use App\Support\Database\SupportTicketAssignmentSchema;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `SUPPORT-001` — THE OWNER AND THE RESPONSE DEADLINE OF A SUPPORT TICKET.
 * =================================================================================================
 *
 * The only writer and the only reader of `support_ticket_assignments`.
 * {@see \App\Support\Database\SupportTicketAssignmentSchema} holds the measured structure and the
 * migration's header holds the design; this file holds the rules.
 *
 * -------------------------------------------------------------------------------------------------
 *  NO ELOQUENT MODEL, AND FOUR REASONS RATHER THAN A HOUSE STYLE
 * -------------------------------------------------------------------------------------------------
 *
 * `OrderShipments` and `OrderExchange` take the same shape and the reasons transfer intact:
 *
 *   1. **CACHING.** Most of `app/Models/` is `Cachable`, and under `CACHE_STORE=array` a row written
 *      and read back in the same request can be served pre-write. This service's reads are
 *      `DB::table()` throughout, which never reaches the model layer and so has no cache to go
 *      stale. CLAUDE.md measures the inverse hazard too — `DB::table()->decrement()` leaves an
 *      Eloquent read STALE — so the rule here is: **nothing in this file may be mixed with an
 *      Eloquent read of the same row.** Nothing is.
 *   2. **A SCOPE THAT WOULD LOOK LIKE A TENANT CHECK AND NOT BE ONE.** `BelongsToStore` registers a
 *      `StoreScope` that adds NO predicate for a model absent from `config/tenancy.php`'s
 *      `scoped_models`, while `getGlobalScopes()` reports one — the `Product`/`Category` trap
 *      verbatim. Joining `scoped_models` is a config decision outside this slice, and
 *      `null_tenant => 'open'` means the scope would add nothing for an unresolved principal
 *      anyway. So the caller confines the TICKET (`SupportTicketController::actingTenantStoreIds()`)
 *      and every statement here carries the store it was handed.
 *   3. **`ClaudeMdCachableModelClaimTest`** asserts CLAUDE.md's model-caching figures against
 *      `glob('app/Models/*.php')`, so a new file there reddens a required CI test. That is the
 *      second reason and not the first — CLAUDE.md is explicit that dodging the census is not an
 *      acceptable reason on its own, and reasons 1, 2 and 4 stand without it.
 *   4. **THERE IS NOTHING FOR A MODEL TO DO.** No relations are traversed, no events are wanted, no
 *      mass assignment happens, and the one write is an upsert behind a unique key.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT THE SLA ACTUALLY MEASURES
 * -------------------------------------------------------------------------------------------------
 *
 * The FIRST MERCHANT REPLY against a stored deadline. Not resolution, and not "any activity":
 * `support_conversions.sender` is the string `user` for a SHOPPER's reply and the replying user's
 * id for a MERCHANT's, so an SLA counting any reply would be MET by the shopper chasing their own
 * unanswered ticket.
 *
 * **THE MERCHANT SIDE IS RECOGNISED BY A SAFE SET, NOT BY EXCLUDING `user`.** CLAUDE.md's rule:
 * *"when a census hunts for something dangerous, enumerate the safe set instead — a list of
 * dangerous spellings is always short by the one nobody thought of"*. A merchant reply is one whose
 * `sender` is a POSITIVE INTEGER (a `users.id`). Everything else — `user`, null, an empty string,
 * and the name `conversion_store()` writes on its own fallback branch
 * (`$ticket->UserData->name`, a SHOPPER's name, when no user is signed in) — is not one. Excluding
 * the literal `user` alone would have counted that fallback branch as a merchant response.
 */
final class SupportTicketAssignments
{
    public const TABLE = SupportTicketAssignmentSchema::TABLE;

    /**
     * THE RESPONSE WINDOWS A MERCHANT MAY CHOOSE, in hours — a SAFE SET over request input.
     *
     * A free-text window lets one request park a deadline beyond any horizon the screen can show,
     * so the ticket renders as permanently within target and the SLA becomes decoration. These five
     * are the ordinary desk answers (half a working day up to three days) and the screen offers
     * exactly them, so the control and the validator cannot disagree about what is valid.
     */
    public const DUE_WITHIN_HOURS = [4, 8, 24, 48, 72];

    /** What a request that names no window gets. One working day. */
    public const DEFAULT_DUE_WITHIN_HOURS = 24;

    /** Every state {@see slaStateFor()} can answer, which the view's badge map is keyed on. */
    public const STATES = ['unassigned', 'no_target', 'pending', 'breached', 'met', 'missed'];

    /**
     * Is the capability installed? The migration is NOT authorised against production (CLAUDE.md
     * §2), so every surface must be able to ask rather than assume — the `OrderShipments::available()`
     * pattern. A desk whose assignment card simply vanishes is better than one that answers 500.
     */
    public static function available(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    /** Is this a window a request may name? */
    public static function isAllowedWindow(mixed $hours): bool
    {
        return is_numeric($hours) && in_array((int) $hours, self::DUE_WITHIN_HOURS, true);
    }

    /**
     * Give a ticket an owner and a response deadline, replacing any it already has.
     *
     * `$storeId` MUST come from the ticket row and `$assignedTo` MUST already have been checked
     * against the acting principal's tenant — neither is validated here, because a service cannot
     * see who is asking. `SupportTicketController::assign()` is the only caller and does both;
     * `TicketAssignmentAndSlaTest` drives the refusals through the route for that reason.
     *
     * UPSERT WRITTEN OUT RATHER THAN `updateOrInsert()`, which applies ONE array to both halves and
     * so rewrites `created_at` on every re-assignment — the measured defect `ReturnInspection` hit.
     * `created_at` here means *when this ticket first got an owner*, which re-assignment must not
     * erase.
     */
    public static function assign(
        int $ticketId,
        ?int $storeId,
        int $assignedTo,
        ?int $assignedBy,
        ?int $dueWithinHours = null
    ): void {
        $hours = self::isAllowedWindow($dueWithinHours) ? (int) $dueWithinHours : self::DEFAULT_DUE_WITHIN_HOURS;

        $values = [
            'store_id' => $storeId,
            'assigned_to' => $assignedTo,
            'assigned_by' => $assignedBy,
            'response_due_at' => Carbon::now()->addHours($hours),
            'updated_at' => Carbon::now(),
        ];

        $existing = DB::table(self::TABLE)->where('support_ticket_id', $ticketId)->first();

        if ($existing !== null) {
            DB::table(self::TABLE)->where('id', $existing->id)->update($values);

            return;
        }

        DB::table(self::TABLE)->insert($values + [
            'support_ticket_id' => $ticketId,
            'created_at' => Carbon::now(),
        ]);
    }

    /**
     * HAND A TICKET THAT ALREADY HAS AN OWNER TO SOMEBODY ELSE, LEAVING ITS DEADLINE ALONE.
     *
     * `SUPPORT-001`'s hand-over path, for the one case that produced it: a colleague leaves, and
     * every ticket they owned is still theirs with nothing on any screen saying so
     * ({@see \App\Services\SupportQueue}'s header has the measurement).
     *
     * WHY NOT {@see assign()}, WHICH ALREADY REPLACES AN OWNER. Because it also writes
     * `response_due_at = now() + hours` on every call, so handing over a BREACHED ticket through it
     * would move the deadline into the future and the SLA state would flip from `breached` to
     * `pending`. The desk's record of a promise already broken would be repaired by an
     * administrative action that has nothing to do with whether the shopper was answered, and a
     * merchant reassigning a departed colleague's twelve late tickets would clear twelve breaches
     * by doing the right thing. `slaStateFor()` reads `response_due_at` and the first merchant
     * reply, so leaving the column untouched is the whole of the fix.
     *
     * `created_at` IS UNTOUCHED FOR THE REASON `assign()` RECORDS: it means *when this ticket first
     * got an owner*, and a hand-over is not that moment either.
     *
     * NO TENANT PREDICATE HERE, and that is the caller's job rather than an omission — the same
     * division `assign()` states: a service cannot see who is asking.
     * {@see \App\Http\Controllers\SupportQueueController::reassign()} selects the ticket ids from a
     * query already confined to the acting principal's tenant and checks the new owner against
     * `assignableUserIds()` before calling this at all.
     *
     * @return bool  whether a row was handed over — false when the ticket has no owner to move,
     *               which is not an error: an UNASSIGNED ticket is the absence of a row, so there is
     *               nothing to hand over and {@see assign()} is the door for giving it one.
     */
    public static function handOver(int $ticketId, int $assignedTo, ?int $assignedBy): bool
    {
        if (! self::available() || $ticketId <= 0 || $assignedTo <= 0) {
            return false;
        }

        $existing = DB::table(self::TABLE)->where('support_ticket_id', $ticketId)->first();

        if ($existing === null) {
            return false;
        }

        DB::table(self::TABLE)->where('id', $existing->id)->update([
            'assigned_to' => $assignedTo,
            'assigned_by' => $assignedBy,
            'updated_at' => Carbon::now(),
        ]);

        return true;
    }

    /**
     * Drop a ticket's assignment. Called when the ticket itself is deleted.
     *
     * UN-ASSIGNED IS THE ABSENCE OF A ROW, not a row with a null assignee, so there is one state
     * for the screen to render and `assigned_to` can stay NOT NULL.
     */
    public static function forget(int $ticketId): void
    {
        if (! self::available()) {
            return;
        }

        DB::table(self::TABLE)->where('support_ticket_id', $ticketId)->delete();
    }

    /** This ticket's assignment row, or null. */
    public static function forTicket(int $ticketId): ?object
    {
        if (! self::available()) {
            return null;
        }

        return DB::table(self::TABLE)->where('support_ticket_id', $ticketId)->first();
    }

    /**
     * WHERE THIS TICKET STANDS AGAINST ITS SLA.
     *
     * @return array{state: string, due_at: ?Carbon, assigned_to: ?int, first_response_at: ?Carbon}
     *
     * The six states, and each one is a different sentence on the screen:
     *
     *   `unassigned`  nobody owns it — the absence of a row
     *   `no_target`   it has an owner but no deadline (storable, and not reachable through the door)
     *   `pending`     no merchant reply yet and the deadline has not passed
     *   `breached`    no merchant reply and the deadline HAS passed — the one that needs attention
     *   `met`         the first merchant reply landed at or before the deadline
     *   `missed`      the first merchant reply landed after it
     *
     * `met` AND `missed` ARE FINAL, which is the whole reason the first response is read rather than
     * the clock: a ticket answered inside its window must not drift into `breached` as time passes,
     * and one answered late must not be repaired by answering again.
     * `TicketAssignmentAndSlaTest::test_a_merchant_reply_before_the_target_meets_the_sla` sets the
     * clock a DAY past the deadline for exactly that reason — a state computed from the clock alone
     * would read `breached` there and the case would fail.
     */
    public static function slaStateFor(int $ticketId): array
    {
        $row = self::forTicket($ticketId);

        if ($row === null) {
            return ['state' => 'unassigned', 'due_at' => null, 'assigned_to' => null, 'first_response_at' => null];
        }

        $assignedTo = (int) $row->assigned_to;
        $due = $row->response_due_at === null ? null : Carbon::parse($row->response_due_at);
        $responded = self::firstMerchantResponseAt($ticketId);

        if ($due === null) {
            return ['state' => 'no_target', 'due_at' => null, 'assigned_to' => $assignedTo, 'first_response_at' => $responded];
        }

        if ($responded !== null) {
            $state = $responded->lessThanOrEqualTo($due) ? 'met' : 'missed';
        } else {
            $state = Carbon::now()->lessThanOrEqualTo($due) ? 'pending' : 'breached';
        }

        return [
            'state' => $state,
            'due_at' => $due,
            'assigned_to' => $assignedTo,
            'first_response_at' => $responded,
        ];
    }

    /**
     * WHEN THE MERCHANT FIRST ANSWERED, or null if they have not.
     *
     * FILTERED IN PHP RATHER THAN IN SQL, deliberately. The safe set is *"`sender` is a positive
     * integer"*, and `REGEXP` / `GLOB` spell that differently on MySQL and SQLite — the production
     * and test engines respectively — so a single SQL predicate would be verified on one engine and
     * guessed at on the other. A ticket's replies are a handful of rows.
     *
     * KEYED ON `ticket_id` ALONE AND **NOT** ALSO ON `store_id`, which looks like a missing tenant
     * predicate and is the opposite. The caller has already confined the TICKET, so the store adds
     * no authority here — and `support_conversions.store_id` is only reliable for rows written since
     * `conversion_store()` was fixed: before that it held the ACTOR's store, which was `null` for an
     * unresolved staff member and `1` for the operator. Predicating on it would silently drop those
     * legacy replies and understate the response, reporting a breach against a merchant who
     * answered.
     *
     * A reply with NO `created_at` is not counted: it cannot be placed against a deadline, and
     * guessing would be inventing a time. The edit screen null-guards the same column for the same
     * reason.
     */
    public static function firstMerchantResponseAt(int $ticketId): ?Carbon
    {
        $replies = DB::table('support_conversions')
            ->where('ticket_id', $ticketId)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['sender', 'created_at']);

        foreach ($replies as $reply) {
            if ($reply->created_at === null || ! self::isMerchantSender($reply->sender)) {
                continue;
            }

            return Carbon::parse($reply->created_at);
        }

        return null;
    }

    /**
     * The safe set: a merchant reply's `sender` is a `users.id`.
     *
     * `ctype_digit` over the trimmed string, so `'12'` passes and `'user'`, `''`, `null`, `'12a'`,
     * `'-1'` and a shopper's NAME (which `conversion_store()`'s fallback branch writes) do not.
     */
    private static function isMerchantSender(mixed $sender): bool
    {
        $value = trim((string) $sender);

        return $value !== '' && ctype_digit($value) && (int) $value > 0;
    }
}
