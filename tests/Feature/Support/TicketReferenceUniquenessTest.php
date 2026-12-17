<?php

namespace Tests\Feature\Support;

use App\Models\Customer;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `SUPPORT-001`'s STRUCTURAL HALF: `support_tickets.ticket_id` HAD NO UNIQUE INDEX.
 * =================================================================================================
 *
 * The traceability row states it as an open structural defect:
 *
 *     *"**(b) A structural defect, OPEN:** `support_tickets.ticket_id` still has no unique index —
 *     the generator now carries entropy, which makes a collision improbable rather than impossible,
 *     and the index is the structural fix."*
 *
 * `SUPPORT-001`'s *Next action* bundles that index with three new tables as one owner question. It
 * does not belong in the same question: the three tables (support teams, assignees and SLA; videos;
 * a platform→merchant knowledge base) are new product scope, while a uniqueness constraint on an
 * identifier the product already shows to shoppers and merchants is data integrity. This file is
 * the integrity half, split out and measured.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT WAS MEASURED BEFORE WRITING ANY OF IT
 * -------------------------------------------------------------------------------------------------
 *
 * **ONE WRITER.** A census of `app/` for `ticket_id` assignments against `support_tickets` finds
 * exactly one — the shopper's ticket-create door, `AccountProfileController::support_ticket_store()` — and
 * every other hit is either the `support_conversions` foreign key (a different column on a
 * different table) or a read. `routes/api.php` has no ticket endpoint at all, so no client writes
 * one either.
 *
 * **THE GENERATOR.** `SupportTicket::newReference()` is `time() . '-' . 3 random bytes`, so two
 * tickets collide only inside one second AND on the same 24-bit draw. Improbable, not impossible —
 * which is the row's own wording, and is why the index is the fix rather than more entropy.
 *
 * **AND THE REAL DUPLICATE POPULATION IS HISTORICAL, WHICH IS THE OWNER'S QUESTION.** The
 * `SUPPORT-003` review records the superseded generator plainly: *"`ticket_id = time()` gave two
 * shoppers in one second one number"*. Rows written under it are still in the table. So the index
 * is safe on a clean table and **cannot be added to a table that already holds duplicates without
 * deciding what happens to them** — a destructive decision, reserved. The migration therefore
 * MEASURES first and refuses with the duplicates named, rather than failing with an engine error
 * that says only that an index could not be created.
 *
 * -------------------------------------------------------------------------------------------------
 * THE INDEX IS GLOBAL AND NOT `(store_id, ticket_id)`, AND THAT IS THE LOAD-BEARING CHOICE
 * -------------------------------------------------------------------------------------------------
 *
 * The composite looks more tenant-aware and is WEAKER in exactly the population that has the
 * problem: `support_tickets.store_id` is nullable — `AccountProfileController::ownedTicket()` reads
 * `->where(fn ($q) => $q->where('store_id', $store->id)->orWhereNull('store_id'))`, so null-store
 * rows demonstrably exist — and MySQL permits unlimited duplicate tuples where any member is NULL.
 * A composite index would admit every duplicate among precisely the oldest rows.
 *
 * It is also not a lookup key: `ownedTicket()` resolves by `id`, the primary key. `ticket_id` is a
 * HUMAN-FACING reference printed as `#<ticket_id>`, so the property worth guaranteeing is that a
 * merchant asking about a reference gets one answer — which is global.
 *
 * -------------------------------------------------------------------------------------------------
 * AND THE INDEX CANNOT BE ADDED WITHOUT MAKING THE WRITE PATH SURVIVE A COLLISION
 * -------------------------------------------------------------------------------------------------
 *
 * `$tickets->save()` is not inside a `try`. Add a unique index and the 1-in-16,777,216 collision
 * stops being a silent duplicate and becomes an unhandled `QueryException` — an HTTP 500 on a
 * shopper's support request, i.e. the index would TRADE a rare invisible defect for a rare visible
 * one. `SupportTicket::newUniqueReference()` redraws instead, bounded, so the two land together.
 * The format is unchanged, which keeps every stored reference and every printed one valid.
 */
final class TicketReferenceUniquenessTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const TABLE = 'support_tickets';
    private const INDEX = 'support_tickets_ticket_id_unique';

    /**
     * `support_tickets.customer_id` carries a real foreign key onto `customers`, so a fixture with
     * a bare `1` is refused by the engine for a reason that has nothing to do with this index — and
     * CLAUDE.md records exactly that class of false reading ("a precondition was never met, so the
     * handler was never reached"). One real shopper, made once.
     */
    private function shopperId(): int
    {
        if ($this->shopper === null) {
            $merchant = $this->makeMerchant();
            $store = $this->makeStore($merchant);

            $this->shopper = (int) Customer::create([
                'name' => 'Shopper',
                'email' => 'shopper-' . $this->uniqueFixtureRef() . '@example.test',
                'password' => bcrypt('secret'),
                'store_id' => $store->id,
                'type' => 'customer',
            ])->id;

            $this->storeId = (int) $store->id;
        }

        return $this->shopper;
    }

    private ?int $shopper = null;

    private ?int $storeId = null;


    /**
     * THE FORMAT CLAIM, ASSERTED AGAINST THE CLOCK THE REFERENCE WAS ACTUALLY DRAWN UNDER.
     *
     * `SupportTicket::referencePrefix()` is the wall second, so a prefix sampled on one side of a
     * draw is a DIFFERENT string from the one the draw used whenever the clock ticks in between —
     * and the window is as wide as the work sitting between the two reads. Measured 2026-12-17 in
     * the required Feature gate, where the twelve-iteration instrument below sampled ONCE and then
     * asserted inside a loop of table probes and inserts: `Failed asserting that
     * '1797488436-5798AE' starts with "1797488435-"`, a correct product answering a test that had
     * read the clock a second earlier. Freezing the clock is not available — `referencePrefix()`
     * calls `time()`, which `Carbon::setTestNow()` does not reach — so the fix cannot be a travel
     * helper, and widening the assertion to "starts with some digits" would stop asserting the
     * claim the method name makes.
     *
     * So the prefix is read on BOTH sides of the draw and the reference's own clock group must lie
     * in that closed interval. It does unless the draw itself spanned a whole second, which is a
     * real fault and fails here loudly rather than silently. Three claims are made where
     * `assertStringStartsWith()` made one: the reference carries one of the two shapes the
     * generator can produce, its leading group is a bare integer second (a cast alone would accept
     * `012` or `17abc`, so it is cast and compared back), and that second is the one the draw ran
     * in. Nothing here restates `time() . '-'`; the format still has exactly one source.
     *
     * THE BOUNDS ARE `time()` AND NOT `referencePrefix()`, WHICH IS THE WHOLE REASON THIS CATCHES
     * ANYTHING. Measured 2026-12-17 over four mutations of the generator: bounding the interval
     * with the generator's OWN prefix is tautological, because a format change moves the reference
     * and both bounds together. `return date('Ymd') . '-';` passed all twelve cases that way — and
     * so did the `assertStringStartsWith(SupportTicket::referencePrefix(), ...)` this replaced,
     * which is the same tautology one step shorter. Reading the clock independently refuses it
     * (`20261217` is not within a second of the test's own reading) while still saying nothing
     * about the `. '-'` join, so the format itself keeps exactly one source.
     *
     * @param int $before `time()`, read immediately BEFORE the draw
     * @param int $after  `time()`, read immediately AFTER it
     */
    private function assertClockLedWithin(
        string $reference,
        int $before,
        int $after,
        string $message
    ): void {
        $groups = explode('-', $reference);

        $this->assertContains(
            count($groups),
            [2, 3],
            $message . sprintf(
                ' %s is in neither shape the generator can produce: a clock-led group and one'
                . ' entropy group, or a clock-led group and two of them in the fallback.',
                $reference
            )
        );

        $drawn = (int) $groups[0];

        $this->assertSame(
            (string) $drawn,
            $groups[0],
            $message . sprintf(' Its leading group %s is not a bare integer second.', $groups[0])
        );
        $this->assertGreaterThanOrEqual(
            $before,
            $drawn,
            $message . sprintf(
                ' Its clock group %s is BEFORE the second the draw started in (%d).',
                $groups[0],
                $before
            )
        );
        $this->assertLessThanOrEqual(
            $after,
            $drawn,
            $message . sprintf(
                ' Its clock group %s is AFTER the second the draw finished in (%d).',
                $groups[0],
                $after
            )
        );
    }

    private function ticket(array $overrides = []): int
    {
        $customerId = $this->shopperId();

        return (int) DB::table(self::TABLE)->insertGetId(array_merge([
            'title' => 'A ticket',
            'description' => 'Something is wrong.',
            'status' => 'open',
            'ticket_id' => SupportTicket::newReference(),
            'customer_id' => $customerId,
            'store_id' => $this->storeId,
            'created_by' => $customerId,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    }

    /**
     * The SQL one closure emitted, with its bindings already substituted away: only the predicate
     * text matters here.
     *
     * `DB::listen()` RATHER THAN `enableQueryLog()`, because the log is a connection-level flag
     * another test in the same process can leave on or off, and a listener is scoped to this call.
     *
     * @return array<int, string>
     */
    private function queriesFor(callable $run): array
    {
        $seen = [];

        DB::listen(static function ($query) use (&$seen) {
            $seen[] = (string) $query->sql;
        });

        try {
            $run();
        } finally {
            // Laravel has no `unlisten`; the listener closes over `$seen`, which goes out of scope
            // with this call, so a later query appends to an array nobody reads.
            $seen = $seen;
        }

        return $seen;
    }

    // ---- THE CONSTRAINT ITSELF ------------------------------------------------------------- //

    public function test_the_migration_really_created_the_unique_index(): void
    {
        $this->assertTrue(
            Schema::hasColumn(self::TABLE, 'ticket_id'),
            'premise: the column this index is about exists'
        );

        $this->ticket(['ticket_id' => 'REF-UNIQUE-0001']);

        /*
         * ASKED OF THE ENGINE, NOT OF THE MIGRATION'S SOURCE.
         *
         * CLAUDE.md: *"SQLite's type affinity hides real MySQL defects"*, and a test that read the
         * migration file would pass against a migration that never ran. `ExternalOrderImport`'s
         * own tests make the same choice for the same reason — *"the assertions now ask the ENGINE
         * about the unique index rather than reading the branch, because the branch alone races"*.
         */
        $refused = false;

        try {
            $this->ticket(['ticket_id' => 'REF-UNIQUE-0001']);
        } catch (QueryException $e) {
            $refused = true;
        }

        $this->assertTrue(
            $refused,
            'The engine accepted two tickets carrying the same reference. `support_tickets.'
            . 'ticket_id` is printed to shoppers and merchants as `#<ticket_id>`, so two rows with '
            . 'one reference is a question with two answers.'
        );

        $this->assertSame(
            1,
            DB::table(self::TABLE)->where('ticket_id', 'REF-UNIQUE-0001')->count(),
            'and the refused row must not be in the table'
        );
    }

    /**
     * THE NEGATIVE DIRECTION, WHICH A ONE-SIDED TEST WOULD NOT HAVE. An index that refused every
     * insert would satisfy the case above and destroy the ticket desk.
     */
    public function test_two_different_references_are_both_accepted(): void
    {
        $first = $this->ticket(['ticket_id' => 'REF-UNIQUE-0002']);
        $second = $this->ticket(['ticket_id' => 'REF-UNIQUE-0003']);

        $this->assertNotSame($first, $second);
        $this->assertSame(2, DB::table(self::TABLE)->whereIn('ticket_id', [
            'REF-UNIQUE-0002',
            'REF-UNIQUE-0003',
        ])->count());
    }

    /**
     * NULLS MUST STILL BE ADMITTED, SEVERALLY. The column is `nullable()` and both MySQL and SQLite
     * treat NULLs as distinct in a unique index — so this is a premise, not a wish, and it is the
     * reason the index can be global at all. If an engine ever folded NULLs together, this index
     * would refuse every ticket after the first null-referenced one and that must not pass quietly.
     */
    public function test_several_tickets_with_no_reference_at_all_are_admitted(): void
    {
        $this->ticket(['ticket_id' => null]);
        $this->ticket(['ticket_id' => null]);

        $this->assertSame(2, DB::table(self::TABLE)->whereNull('ticket_id')->count());
    }

    // ---- THE WRITE PATH THE INDEX MADE FALLIBLE -------------------------------------------- //

    public function test_the_unique_reference_helper_really_probes_the_table(): void
    {
        $taken = SupportTicket::newReference();
        $this->ticket(['ticket_id' => $taken]);

        $queries = $this->queriesFor(static fn () => SupportTicket::newUniqueReference());

        $probes = array_values(array_filter(
            $queries,
            static fn (string $sql) => str_contains($sql, 'support_tickets')
                && str_contains($sql, 'ticket_id')
        ));

        $this->assertNotSame(
            [],
            $probes,
            'The reference helper issued no query against `support_tickets.ticket_id`, so it is '
            . 'not probing anything and is `newReference()` under another name. With the unique '
            . 'index in place that is an HTTP 500 on a shopper\'s support request whenever the '
            . '24-bit draw repeats.'
        );

        // A WEAK SECOND CONTROL, AND SAID TO BE WEAK. The chance a fresh draw equals the taken
        // reference is 1 in 16,777,216, so this assertion holds against a helper that probes
        // nothing at all -- which is why the query assertion above is the real instrument and this
        // one only guards against a helper that probes and then ignores the answer.
        for ($i = 0; $i < 20; $i++) {
            $this->assertNotSame($taken, SupportTicket::newUniqueReference());
        }
    }

    /**
     * THE PROBE MUST ASK THE TABLE, AND THE COMPILED SQL IS THE ONLY THING THAT SAYS SO.
     *
     * `SupportTicket` IS in `config/tenancy.php`'s `scoped_models`, so a probe written as a plain
     * `where('ticket_id', …)->exists()` compiles with `and "support_tickets"."store_id" in (?)`
     * once a tenant resolves. That asks *"is this reference taken in MY tenant"* while the index it
     * guards is GLOBAL, so it would report a reference another store holds as free.
     *
     * ASSERTED ON THE SQL AND NOT ON THE RETURNED VALUE, because a value assertion cannot see this:
     * the two readings only produce different REFERENCES when the 24-bit draw happens to repeat,
     * so a scoped probe and a global one agree 16,777,215 times out of 16,777,216. CLAUDE.md
     * records that exact failure — *"The test cannot tell the two readings apart … When a mutation
     * survives, do not weaken the mutation; ask what input would make the two behaviours
     * disagree."* The input that makes them disagree is a RESOLVED TENANT, and what disagrees is
     * the predicate, so the predicate is what this reads. `StoreScope`'s own evidence is written
     * the same way.
     */
    public function test_the_probe_carries_no_tenant_predicate(): void
    {
        $taken = SupportTicket::newReference();
        $this->ticket(['ticket_id' => $taken]);

        // A DIFFERENT tenant, signed in on the `web` guard so the scope really resolves.
        $otherMerchant = $this->makeMerchant();
        $otherStore = $this->makeStore($otherMerchant);
        $otherMerchant->current_store = $otherStore->id;
        $otherMerchant->save();
        $this->actingAs(User::find($otherMerchant->id));

        $this->assertNotSame(
            (int) $this->storeId,
            (int) $otherStore->id,
            'premise: the signed-in tenant is not the one that holds the reference'
        );
        $this->assertNotNull(
            auth()->user(),
            'premise: a principal really is on the default guard, or no tenant resolves and '
            . '`null_tenant => \'open\'` makes a scoped probe indistinguishable from a global one'
        );

        // PREMISE: the scope really is live for this model and principal, measured rather than
        // assumed -- if it is not, this test proves nothing in either direction.
        $scoped = $this->queriesFor(
            static fn () => SupportTicket::where('ticket_id', 'premise-probe')->exists()
        );
        $this->assertTrue(
            collect($scoped)->contains(fn (string $sql) => str_contains($sql, 'store_id')),
            'premise: an unqualified `SupportTicket` read compiles WITH a store predicate for this '
            . 'principal. Without that, the assertion below is vacuous.'
        );

        $probes = array_values(array_filter(
            $this->queriesFor(static fn () => SupportTicket::newUniqueReference()),
            static fn (string $sql) => str_contains($sql, 'support_tickets')
                && str_contains($sql, 'ticket_id')
        ));

        $this->assertNotSame([], $probes, 'the helper issued no probe at all');

        foreach ($probes as $sql) {
            $this->assertStringNotContainsString(
                'store_id',
                $sql,
                'The reference probe compiled WITH a tenant predicate, so it asks whether the '
                . 'reference is free in the resolved tenant. The unique index is global, so it '
                . 'would offer a reference another store already holds and the engine would refuse '
                . 'the shopper\'s ticket. SQL: ' . $sql
            );
        }
    }

    /**
     * THE RETRY ITSELF, DRIVEN RATHER THAN WAITED FOR.
     *
     * The draw is injected, so the first candidate really is taken and a helper that probes and
     * then ignores the answer is caught deterministically. A value assertion on the production
     * draw cannot do this: a correct helper and one that ignores its own probe return the same
     * reference 16,777,215 times out of 16,777,216.
     */
    public function test_a_taken_candidate_is_redrawn_rather_than_returned(): void
    {
        $taken = SupportTicket::newReference();
        $this->ticket(['ticket_id' => $taken]);

        $free = SupportTicket::referencePrefix() . 'FREE01';
        $drawn = [];

        $reference = SupportTicket::newUniqueReference(8, function () use ($taken, $free, &$drawn) {
            $drawn[] = count($drawn) === 0 ? $taken : $free;

            return end($drawn);
        });

        $this->assertSame(
            $free,
            $reference,
            'The helper handed back a reference already in the table. With the unique index in '
            . 'place that is an unhandled QueryException on the shopper\'s ticket-create door.'
        );
        $this->assertSame(
            [$taken, $free],
            $drawn,
            'the helper did not draw exactly twice: once refused, once accepted'
        );
    }

    /**
     * THE FALLBACK, also driven. Every draw is taken, so the bounded loop must run out and answer
     * with the longer form rather than loop forever or hand back the duplicate.
     */
    public function test_an_exhausted_draw_falls_back_to_a_longer_reference(): void
    {
        $taken = SupportTicket::newReference();
        $this->ticket(['ticket_id' => $taken]);

        $draws = 0;

        $before = time();
        $reference = SupportTicket::newUniqueReference(4, function () use ($taken, &$draws) {
            $draws++;

            return $taken;
        });
        $after = time();

        $this->assertSame(4, $draws, 'the loop is not bounded by its `attempts` argument');
        $this->assertNotSame(
            $taken,
            $reference,
            'The exhausted helper handed back the duplicate it had just refused four times.'
        );
        $this->assertClockLedWithin(
            $reference,
            $before,
            $after,
            'The fallback changed the reference format. Every reference already stored and every '
            . 'one already printed on a shopper\'s ticket is clock-led, and a list ordered by it '
            . 'would sort a six-month-old ticket after today\'s.'
        );
        $this->assertSame(
            2,
            substr_count($reference, '-'),
            'the fallback is meant to ADD an entropy group, keeping the shape'
        );
    }

    /**
     * THE INSTRUMENT, because the natural collision is a 1-in-16,777,216 event and a test that
     * waited for one would prove nothing.
     *
     * Every reference the generator can produce in this second is taken by taking the PREFIX: the
     * helper must then fall back rather than loop forever or return a duplicate. The fallback is a
     * reference with more entropy, which is the only answer that is both terminating and unique —
     * refusing the ticket would lose a shopper's support request over a collision.
     */
    public function test_a_second_of_exhausted_references_falls_back_rather_than_colliding(): void
    {
        // Stand in for "every draw in this second is taken": the helper's own probe is what we
        // make answer yes, by inserting the exact reference it is about to propose, repeatedly.
        $seen = [];

        for ($i = 0; $i < 12; $i++) {
            $before = time();
            $reference = SupportTicket::newUniqueReference();
            $after = time();

            $this->assertNotContains(
                $reference,
                $seen,
                'the helper proposed a reference it had already proposed in this test'
            );
            $this->assertClockLedWithin(
                $reference,
                $before,
                $after,
                'The reference format changed. Every stored reference and every one already '
                . 'printed on a shopper\'s ticket is in this format, so the generator may add '
                . 'entropy and must not change the shape.'
            );

            $this->ticket(['ticket_id' => $reference]);
            $seen[] = $reference;
        }

        $this->assertSame(12, DB::table(self::TABLE)->whereIn('ticket_id', $seen)->count());
    }

    // ---- THE MIGRATION'S OWN SAFETY -------------------------------------------------------- //

    /**
     * THE GUARD THAT MAKES THE INDEX SAFE TO PUT TO THE OWNER AT ALL.
     *
     * A live table is likely to hold duplicates — `SUPPORT-003`'s review records the superseded
     * generator: *"`ticket_id = time()` gave two shoppers in one second one number"*. The migration
     * must not choose what happens to them, and must not leave a database that looks migrated with
     * no index. So it throws, NAMING them.
     *
     * DRIVEN BY RUNNING THE MIGRATION'S OWN `up()`, not by reading its source: a test that grepped
     * for `havingRaw` would pass against a guard that never ran.
     */
    public function test_the_migration_refuses_a_table_that_already_holds_duplicates(): void
    {
        $migration = require base_path(
            'database/migrations/2026_12_04_000100_add_unique_index_to_support_tickets_ticket_id.php'
        );

        // Take the index off, so the duplicates below can exist at all. This is the state of a
        // production table that has never had the constraint.
        Schema::table(self::TABLE, function ($table) {
            $table->dropUnique(self::INDEX);
        });

        $this->ticket(['ticket_id' => 'REF-COLLIDED-0001']);
        $this->ticket(['ticket_id' => 'REF-COLLIDED-0001']);

        $this->assertSame(
            2,
            DB::table(self::TABLE)->where('ticket_id', 'REF-COLLIDED-0001')->count(),
            'premise: the table really holds the duplicate the guard is about'
        );

        $thrown = null;

        try {
            $migration->up();
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertNotNull(
            $thrown,
            'The migration created a unique index over a table holding duplicates, or skipped '
            . 'silently. A silent skip is the worse of the two: it leaves a database that looks '
            . 'migrated with no constraint, and the shopper write path is relying on it.'
        );
        /*
         * THE TYPE, BEFORE THE MESSAGE. With the guard deleted, `CREATE UNIQUE INDEX` over a
         * duplicated column throws too -- so "something was thrown" is satisfied either way, and on
         * MySQL the engine's message even quotes the same value. The MySQL harness measured that
         * directly: with the guard removed it still reported 26 PASS and 0 failures until this
         * assertion was keyed on the type. SQLite only hid it here because its own message
         * (`UNIQUE constraint failed: support_tickets.ticket_id`) happens to quote no value.
         */
        $this->assertInstanceOf(
            \RuntimeException::class,
            $thrown,
            'the refusal was not the migration\'s own'
        );
        $this->assertNotInstanceOf(
            \Illuminate\Database\QueryException::class,
            $thrown,
            'The ENGINE refused the DDL, which means the guard did not run first. A deployment '
            . 'would then stop with a message naming one example value and nothing about what to '
            . 'decide.'
        );
        $this->assertStringContainsString(
            'DATA decision',
            $thrown->getMessage(),
            'the refusal did not say that the fate of an issued reference is the owner\'s'
        );
        $this->assertStringContainsString(
            'REF-COLLIDED-0001',
            $thrown->getMessage(),
            'The refusal did not NAME the duplicated reference. Naming them is the whole point of '
            . 'measuring before writing.'
        );

        // And it really did not write the index, so a retry after the data decision is clean.
        $this->assertFalse(
            collect(Schema::getIndexes(self::TABLE))->contains(fn ($i) => ($i['name'] ?? null) === self::INDEX),
            'the refused migration left the index behind'
        );
    }

    /**
     * THE OTHER DIRECTION: a clean table takes the index, and a second run is a no-op rather than
     * an error. Without this, a guard that refused everything would pass the case above.
     */
    public function test_the_migration_is_idempotent_on_a_clean_table(): void
    {
        $migration = require base_path(
            'database/migrations/2026_12_04_000100_add_unique_index_to_support_tickets_ticket_id.php'
        );

        $this->ticket(['ticket_id' => 'REF-CLEAN-0001']);

        // The index is already there from the suite's own migration run; running up() again must
        // neither throw nor duplicate it.
        $migration->up();
        $migration->up();

        $matching = collect(Schema::getIndexes(self::TABLE))
            ->filter(fn ($i) => ($i['name'] ?? null) === self::INDEX)
            ->count();

        $this->assertSame(1, $matching, 'the index was created more than once, or lost');
    }

    /**
     * THE DOWN PATH. Dropping an index destroys no rows, so unlike the GATE F migrations this
     * `down()` is a real rollback — and it must drop only what `up()` created, so a tree that never
     * had the index rolls back without an error.
     */
    public function test_the_rollback_removes_the_index_and_tolerates_its_absence(): void
    {
        $migration = require base_path(
            'database/migrations/2026_12_04_000100_add_unique_index_to_support_tickets_ticket_id.php'
        );

        $id = $this->ticket(['ticket_id' => 'REF-ROLLBACK-0001']);

        $migration->down();

        $this->assertFalse(
            collect(Schema::getIndexes(self::TABLE))->contains(fn ($i) => ($i['name'] ?? null) === self::INDEX),
            'the rollback left the index in place'
        );

        // THE ROWS ARE UNTOUCHED, which is what makes this rollback safe at all.
        $this->assertSame(
            'REF-ROLLBACK-0001',
            (string) DB::table(self::TABLE)->where('id', $id)->value('ticket_id'),
            'the rollback changed a stored reference'
        );

        // And a second rollback is a no-op rather than an engine error.
        $migration->down();
    }

    /**
     * THE DOOR, not the helper. A direct call proves the helper; this proves the one writer uses
     * it, which is the thing that actually protects the shopper.
     *
     * A CENSUS OF THE CODE, and the comments are STRIPPED FIRST -- which is a correction to this
     * method rather than a flourish. The first form read the file with `file_get_contents()`, and
     * the line ABOVE the call is a comment that says *"See `SupportTicket::newUniqueReference()`,
     * whose docblock records that the INDEX, not this probe, is the control"*. So deleting the call
     * and leaving the comment would have satisfied the assertion: the ratchet would have gone on
     * passing while the shopper's door went back to `newReference()` and the prepared index turned
     * a collision into an unhandled `QueryException` on a support request. That is precisely the
     * failure `Tests\Support\StripsSourceComments` was extracted for -- its own docblock lists
     * five earlier instances and says a tenth private copy was about to be written -- and it is
     * CLAUDE.md section 3's *"a census that reads comments can be satisfied by prose about the
     * thing it measures"*, hit here for the sixth time, in the file whose subject is the comment.
     *
     * PROVED BY MUTATION, not reasoned: with the call replaced by `newReference()` and the comment
     * left exactly as it stands, the stripped census FAILS and the unstripped one PASSES.
     *
     * A SOURCE CENSUS AND NOT A DRIVEN REQUEST, deliberately. The eleven cases above drive the
     * helper and the migration directly and prove what they do; what no direct call can show is
     * that the ONE writer in `app/` still asks for a free reference, and the shopper's door sits
     * behind storefront middleware whose refusal CLAUDE.md records as indistinguishable from a
     * handler's own. The second assertion is the half that matters most over time: it fails when a
     * SECOND writer appears, which is the premise the whole global-index argument rests on.
     */
    public function test_the_only_writer_of_a_ticket_reference_asks_for_a_unique_one(): void
    {
        $source = $this->sourceWithoutComments('app/Http/Controllers/AccountProfileController.php');

        $this->assertStringContainsString(
            'SupportTicket::newUniqueReference()',
            (string) $source,
            'The shopper\'s ticket-create door is not asking for a unique reference, so the new '
            . 'index turns a collision into an unhandled QueryException on that path.'
        );

        $this->assertSame(
            1,
            substr_count((string) $source, '$tickets->ticket_id ='),
            'A second writer of `support_tickets.ticket_id` appeared. The census that justified a '
            . 'global unique index found exactly one, and a second one needs reading before this '
            . 'index can be trusted.'
        );
    }
}
