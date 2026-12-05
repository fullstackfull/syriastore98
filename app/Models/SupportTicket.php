<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use GeneaLabs\LaravelModelCaching\Traits\Cachable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SupportTicket extends Model
{
    use HasFactory, Cachable, BelongsToStore;

    protected $fillable = [
        'order_id',
        'ticket_id',
        'customer_id',
        'title',
        'description',
        'attachment',
        // `answer` WAS DECLARED HERE AND `support_tickets` HAS NO SUCH COLUMN -- no migration
        // declares one and no handler reads or writes it. It is the obvious name for "the merchant's
        // reply", which is what makes a lie here expensive: a writer that trusted $fillable would
        // either write nothing or error on a column the model said was mass-assignable. The reply
        // lives in `support_conversions`. Pinned both ways by
        // SupportModelFillableMatchesSchemaTest.
        'status',
        
        'store_id',
        'created_by'
    ];

    public function UserData()
    {
        return $this->hasOne(Customer::class, 'id',
        'customer_id');
    }

    public function conversions()
    {
        return $this->hasMany(SupportConversion::class, 'ticket_id', 'id')->orderBy('id');
    }

    public function orderData()
    {
        return $this->hasOne(Order::class, 'id',
        'order_id');
    }

    /**
     * THE STATUSES THIS WRITER ACCEPTS -- the three the shipped dropdown offers, unchanged.
     *
     * Previously spelled out as three IDENTICAL `if` blocks comparing against three literals, which
     * is how the method came to have a path that returns nothing (see below). Declared once so the
     * controller's validation and this writer cannot disagree about what a valid status is.
     *
     * NOT A NEW WORKFLOW. Which transitions the UI offers from which state is `support/edit.blade.php`'s
     * business and is not changed here; this is only the set a write may name.
     */
    public const STATUSES = ['open', 'In Progress', 'Solved'];

    /**
     * A TICKET NUMBER TWO SHOPPERS CANNOT SHARE.
     *
     * `AccountProfileController::support_ticket_store()` wrote `time()`, and
     * `support_tickets.ticket_id` is a nullable string with NO unique index, so two shoppers who
     * submitted in the same second were silently given the same number -- the one handle either
     * party has for a ticket in an e-mail or a phone call, naming two conversations. Reproduced by
     * driving the real door twice (`ShopperTicketReferenceTest`).
     *
     * STILL CLOCK-LED, and that is the only part of the old format that was doing anything: every
     * reference already in the table is a bare Unix second, so a number that stopped beginning with
     * one would sort a six-month-old ticket after today's wherever a list orders by it. The entropy
     * is appended, not substituted.
     *
     * `random_bytes()`, not `uniqid()` or `rand()`: `uniqid()` IS the clock (its own documentation
     * says so) and would reintroduce the defect under a different spelling, and `rand()` is seeded
     * per process, so two workers that start in the same second can draw the same value.
     *
     * THE UNIQUE INDEX IS NOW PREPARED, in
     * `2026_12_04_000100_add_unique_index_to_support_tickets_ticket_id`, and is still not RUN
     * against production -- that remains CLAUDE.md section 2's owner decision, and the migration
     * refuses outright on a table that already holds duplicates because deciding the fate of an
     * already-issued reference is destructive. 24 bits of entropy per second makes a collision
     * improbable rather than impossible, which is why {@see newUniqueReference()} exists: with the
     * index in place, the improbable case stops being a silent duplicate and becomes an HTTP 500 on
     * a shopper's support request, and a writer has to ask for a reference that is actually free.
     *
     * THIS METHOD STAYS PURE and touches no database, so every caller that only needs a candidate
     * -- a fixture, a probe -- pays for nothing.
     */
    public static function newReference(): string
    {
        return static::referencePrefix() . strtoupper(bin2hex(random_bytes(3)));
    }

    /**
     * The clock-led part of a reference, shared by {@see newReference()} and asserted by the tests.
     *
     * EXTRACTED RATHER THAN RESTATED. A test that spelled `time() . '-'` for itself would be a
     * second copy of the format, and this project's record is that a second copy is wrong and
     * passing: the format claim above ("every reference already in the table is a bare Unix second,
     * so a number that stopped beginning with one would sort a six-month-old ticket after today's")
     * is only worth anything if one expression produces it.
     */
    public static function referencePrefix(): string
    {
        return time() . '-';
    }

    /**
     * A reference no row in `support_tickets` already carries.
     *
     * WHY A WRITER MUST USE THIS AND NOT {@see newReference()}. The unique index prepared for
     * `SUPPORT-001` converts a collision from an invisible duplicate into a `QueryException`, and
     * the shopper's ticket-create door does not wrap its `save()` -- so the index alone would trade
     * a rare permanent defect for a rare HTTP 500 on a support request. Redrawing is the answer
     * that leaves neither.
     *
     * BOUNDED, AND THE FALLBACK ADDS ENTROPY RATHER THAN REFUSING. An unbounded loop would hang a
     * request if a second's draws were genuinely exhausted, and refusing would lose a shopper's
     * support request over a 1-in-16,777,216 event. Six extra hex characters of the same shape
     * extend the space by 2^24 while keeping the prefix -- so the sort order and every stored
     * reference stay valid, which is the format constraint `newReference()`'s docblock records.
     *
     * THE PROBE IS `withoutGlobalScopes()` AND THE REASON IS NOT TENANCY. `SupportTicket` IS in
     * `config/tenancy.php`'s `scoped_models`, so a plain `where()` here would ask "is this
     * reference taken IN THE RESOLVED TENANT" -- and the index this guards is GLOBAL, so a scoped
     * probe would answer the wrong question and hand back a reference another store holds.
     * CLAUDE.md records the same trap from the assertion side: *"a plain `SupportTicket::find()` in
     * a test answers against whichever tenant happens to be resolved, not against the table"*.
     *
     * `$candidate` IS A SEAM AND IT EXISTS BECAUSE THE RETRY CANNOT OTHERWISE BE PROVED. The real
     * collision is a 1-in-16,777,216 event, so a test that waited for one would agree with a helper
     * that probes and ignores the answer 16,777,215 times out of 16,777,216 -- CLAUDE.md's *"the
     * test cannot tell the two readings apart"*, measured here as a surviving mutant. With the draw
     * injectable, the collision is drivable and both the retry AND the fallback are deterministic.
     * It is a parameter with a sensible default rather than a test-only hook: the default IS the
     * production path and every caller uses it.
     *
     * AND IT IS A RACE BY CONSTRUCTION, WHICH IS WHY THE INDEX IS STILL THE CONTROL. Two requests
     * can both probe and both find a reference free. `ExternalOrderImport`'s header makes the same
     * argument for the same reason: the guarantee is the UNIQUE INDEX, and a check-then-insert only
     * stops the overwhelmingly common case from reaching it. This narrows the window; it does not
     * close it, and nothing here should be read as closing it.
     */
    public static function newUniqueReference(int $attempts = 8, ?callable $candidate = null): string
    {
        $draw = $candidate ?? static fn (): string => static::newReference();

        for ($i = 0; $i < max(1, $attempts); $i++) {
            $reference = (string) $draw();

            try {
                $taken = static::withoutGlobalScopes()->where('ticket_id', $reference)->exists();
            } catch (\Throwable $e) {
                // No table, or no connection. A candidate is better than no ticket at all, and the
                // index -- where it exists -- is still the thing that decides.
                return $reference;
            }

            if (! $taken) {
                return $reference;
            }
        }

        return static::referencePrefix()
            . strtoupper(bin2hex(random_bytes(3)))
            . '-'
            . strtoupper(bin2hex(random_bytes(3)));
    }

    /**
     * Change a ticket's status, answering `['status' => 'success'|'error', 'message' => ...]`.
     *
     * AN UNKNOWN STATUS USED TO BE AN HTTP 500, and the cause was the shape rather than the check.
     * The three `if`s each returned on a match and there was no `else`, so for any other value
     * control fell off the end of the `if (! empty($ticket))` block and the method returned PHP's
     * IMPLICIT NULL. `SupportTicketController::ticket_status_change()`'s next line is
     * `$responce['status']`, and reading an offset on null raises a warning Laravel promotes to
     * `ErrorException` -- so the merchant's status dropdown answered 500. Measured by driving the
     * real route with a status of "Escalated to legal".
     *
     * Every path now returns an array. The controller validates first as well, so this is defence
     * in depth rather than the only guard -- but a method whose contract is "an array with a status
     * key" must not have a path that silently returns nothing, and the next caller will not know to
     * check.
     */
    public static function ticket_status_change($date = [])
    {
        $ticket_id = $date['ticket_id'] ?? null;
        $ticket_status = $date['ticket_status'] ?? null;

        if (! in_array($ticket_status, self::STATUSES, true)) {
            return ['status' => 'error', 'message' => 'Unrecognised ticket status.'];
        }

        $ticket = SupportTicket::find($ticket_id);

        if (empty($ticket)) {
            return ['status' => 'error', 'message' => 'Ticket not found.'];
        }

        $ticket->status = $ticket_status;
        $ticket->save();

        return ['status' => 'success', 'message' => 'Ticket status changed.'];
    }
}
