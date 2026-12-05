<?php

namespace Tests\Feature\Commerce;

use App\Support\Events\FinancialEventClaim;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `DATA-010` — «منع إعادة تنفيذ الأحداث المالية والمخزنية.»
 * *Prevent re-execution of financial and inventory events.*
 *
 * The primitive's guarantee is that `claim()` answers {@see FinancialEventClaim::CLAIMED} to
 * EXACTLY ONE caller. Everything below drives that, plus the three ways a mechanism of this shape
 * has already gone wrong in this repository.
 *
 * THE DEFECT THIS CLASS WAS BUILT NOT TO REPEAT is its older sibling's, fixed on 2026-12-03:
 * `ExternalOrderImport::claim()` caught `QueryException` UNCONDITIONALLY and answered "already
 * imported" to every database error, so an importer told to skip a duplicate was actually being
 * told to skip an event that had never been recorded — a silently DROPPED event rather than a
 * doubled one. `test_a_unique_violation_on_another_constraint_is_not_reported_as_a_duplicate` is
 * the case that catches that regression here, and it is driven against a real second UNIQUE index
 * rather than by mocking, so it measures the real `catch`.
 */
class FinancialEventClaimTest extends TestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private FinancialEventClaim $claims;

    protected function setUp(): void
    {
        parent::setUp();

        $this->claims = new FinancialEventClaim(DB::connection());

        $this->assertTrue($this->claims->available(),
            'PREMISE: `financial_event_claims` is absent, so every assertion below would be '
            . 'measuring the UNAVAILABLE branch rather than the claim mechanism.');
    }

    /** THE WHOLE POINT: one claim, one winner, however many ask. */
    public function test_only_the_first_claimant_may_run_the_effect(): void
    {
        $first = $this->claims->claim('historical_order_import', 'order:1839', 7);
        $second = $this->claims->claim('historical_order_import', 'order:1839', 7);
        $third = $this->claims->claim('historical_order_import', 'order:1839', 7);

        $this->assertSame(FinancialEventClaim::CLAIMED, $first);
        $this->assertSame(FinancialEventClaim::ALREADY_CLAIMED, $second);
        $this->assertSame(FinancialEventClaim::ALREADY_CLAIMED, $third);

        $this->assertTrue(FinancialEventClaim::mayProceed($first),
            'the winner is not allowed to run the effect it just claimed');
        $this->assertFalse(FinancialEventClaim::mayProceed($second),
            'a second claimant may run the effect, which is the re-execution DATA-010 forbids');
        $this->assertTrue(FinancialEventClaim::isAlreadyDone($second),
            'a second claimant is not told to skip, so a caller cannot distinguish a duplicate '
            . 'from a failure');

        $this->assertSame(1, DB::table(FinancialEventClaim::TABLE)
            ->where('event_key', 'order:1839')->count(),
            'the ledger holds more than one row for one event, so the unique key is not doing the '
            . 'work and two concurrent claimants could both have won');
    }

    /**
     * THE GUARANTEE IS IN THE SCHEMA, NOT IN THE CODE PATH.
     *
     * A read-then-insert passes every test ever written for it because a test does not race, which
     * is `channel_order_imports`' own stated reason for being a table. So this asserts the engine
     * REFUSES a second row written straight past the service — the only check that distinguishes
     * "the method happens to return the right string" from "two concurrent processes cannot both
     * win".
     */
    public function test_the_engine_refuses_a_duplicate_written_past_the_service(): void
    {
        $this->claims->claim('cod_settlement', 'order:55', 3);

        $threw = false;

        try {
            DB::table(FinancialEventClaim::TABLE)->insert([
                'event_type' => 'cod_settlement',
                'event_key' => 'order:55',
                'store_id' => 3,
                'claimed_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (\Illuminate\Database\QueryException) {
            $threw = true;
        }

        $this->assertTrue($threw,
            'the database accepted a second claim for the same event. The guarantee must be a '
            . 'UNIQUE index -- an application-level check cannot stop two concurrent claimants, '
            . 'and `channel_order_imports`\' header records that the obvious reinvention (read, '
            . 'then insert if absent) races.');
    }

    /**
     * THE FAIL-CLOSED PROPERTY, IN ITS HARDEST FORM: THE TEST IS THE ROW, NOT THE SQLSTATE.
     *
     * This is the measured defect from `ExternalOrderImport`, reproduced rather than argued. A
     * SECOND unique index is added, on a column that is not part of the dedup key, and a first row
     * is written that occupies it. The claim below then fails with the SAME SQLSTATE CLASS A
     * DUPLICATE WOULD GIVE (23000, "UNIQUE constraint failed") while NO ROW FOR ITS KEY EXISTS.
     *
     * A `catch` that reads the exception answers `already_claimed` here and the caller SKIPS a
     * financial event that was never recorded — an absence, which is invisible, rather than a
     * double, which somebody notices. Only a `catch` that asks the TABLE gets this right, and only
     * a test whose failure carries the duplicate's own signature can tell the two apart.
     */
    public function test_a_unique_violation_on_another_constraint_is_not_reported_as_a_duplicate(): void
    {
        Schema::table(FinancialEventClaim::TABLE, function ($table) {
            $table->unique('context', 'uniq_financial_event_claim_context_probe');
        });

        $shared = ['probe' => 'one context value, two different events'];

        $this->assertSame(FinancialEventClaim::CLAIMED,
            $this->claims->claim('wallet_credit', 'settlement:9000', 4, $shared),
            'PREMISE: the first claim did not succeed, so the constraint below is not the thing '
            . 'being measured');

        $outcome = $this->claims->claim('wallet_credit', 'settlement:9001', 4, $shared);

        $this->assertSame(FinancialEventClaim::REFUSED_WRITE_FAILED, $outcome,
            'a write refused by a constraint OTHER than the dedup key was reported as a duplicate. '
            . 'That is the measured defect this primitive inherited the fix for: a caller told '
            . '"already claimed" SKIPS the event, so the failure becomes a SILENTLY DROPPED '
            . 'financial event -- worse than a doubled one, because an absence is invisible. The '
            . 'exception here carries a duplicate\'s own SQLSTATE, so only asking the TABLE '
            . 'distinguishes them.');

        $this->assertFalse(FinancialEventClaim::isAlreadyDone($outcome),
            'the caller would skip the event');
        $this->assertFalse(FinancialEventClaim::mayProceed($outcome),
            'the caller would run the effect with no claim recorded, so a retry would run it again');

        $this->assertSame(0, DB::table(FinancialEventClaim::TABLE)
            ->where('event_key', 'settlement:9001')->count(),
            'PREMISE: a row DID appear for the refused key, so this test is measuring the '
            . 'duplicate path rather than the failure path and proves nothing');
    }

    /**
     * `mayProceed()` AND `isAlreadyDone()` ARE NOT COMPLEMENTS, AND THE GAP IS THE WHOLE SAFETY.
     *
     * The one API misuse that reintroduces the defect is deciding with `!== CLAIMED`. Asserted as a
     * property over every outcome the class can return, so a new outcome added later cannot quietly
     * fall into the wrong bucket.
     */
    public function test_an_unknown_outcome_is_neither_a_licence_to_run_nor_a_licence_to_skip(): void
    {
        foreach ([FinancialEventClaim::UNAVAILABLE,
                  FinancialEventClaim::REFUSED_BAD_KEY,
                  FinancialEventClaim::REFUSED_WRITE_FAILED] as $unknown) {
            $this->assertFalse(FinancialEventClaim::mayProceed($unknown),
                "`{$unknown}` allows the effect to run with nothing recorded");
            $this->assertFalse(FinancialEventClaim::isAlreadyDone($unknown),
                "`{$unknown}` tells the caller to skip an event that was never recorded");
        }

        /* AND THE TWO THAT DO DECIDE ARE EXCLUSIVE, so no outcome is ever both. */
        $this->assertTrue(FinancialEventClaim::mayProceed(FinancialEventClaim::CLAIMED));
        $this->assertFalse(FinancialEventClaim::isAlreadyDone(FinancialEventClaim::CLAIMED));
        $this->assertTrue(FinancialEventClaim::isAlreadyDone(FinancialEventClaim::ALREADY_CLAIMED));
        $this->assertFalse(FinancialEventClaim::mayProceed(FinancialEventClaim::ALREADY_CLAIMED));
    }

    /** An empty key would collide with every other empty one, so "duplicate" would mean nothing. */
    public function test_an_unusable_key_is_refused_rather_than_normalised(): void
    {
        foreach ([['', 'order:1'], ['import', ''], ['import', '   '], ['  ', 'order:1']] as [$type, $key]) {
            $this->assertSame(FinancialEventClaim::REFUSED_BAD_KEY,
                $this->claims->claim($type, $key),
                'an empty type or key was accepted. The FIRST such event would then block every '
                . 'other one of its type, because they would all share one key.');
        }

        /* TOO LONG IS REFUSED IN PHP, NOT LEFT TO THE ENGINE: SQLite enforces no length and MySQL
           in strict mode errors, so without this guard the same call would claim on one engine and
           answer `refused_write_failed` on the other -- and the suite, running on SQLite, could
           never show it. That is the type-affinity blindness that let P01-SEC-13 survive. */
        $this->assertSame(FinancialEventClaim::REFUSED_BAD_KEY,
            $this->claims->claim('import', str_repeat('k', 191)),
            'a key one character longer than the column was accepted on SQLite');
        $this->assertSame(FinancialEventClaim::REFUSED_BAD_KEY,
            $this->claims->claim(str_repeat('t', 51), 'order:1'),
            'a type one character longer than the column was accepted on SQLite');

        $this->assertSame(FinancialEventClaim::CLAIMED,
            $this->claims->claim('import', str_repeat('k', 190)),
            'a key at exactly the column width was refused, so the guard is off by one');
    }

    /** A claim is trimmed to one identity, so whitespace cannot mint a second claim. */
    public function test_whitespace_cannot_mint_a_second_claim_for_the_same_event(): void
    {
        $this->assertSame(FinancialEventClaim::CLAIMED, $this->claims->claim('import', 'order:7'));
        $this->assertSame(FinancialEventClaim::ALREADY_CLAIMED, $this->claims->claim(' import ', ' order:7 '));

        $this->assertTrue($this->claims->isClaimed(' import ', "\torder:7 "),
            'the read does not trim, so a caller checking with whitespace is told an event is '
            . 'unclaimed while the claim exists');
    }

    /**
     * THE SAME EVENT CANNOT BE CLAIMED ONCE PER STORE, which is the design decision most likely to
     * be "simplified" later by adding `store_id` to the unique key.
     */
    public function test_the_tenant_is_recorded_but_does_not_open_a_second_claim(): void
    {
        $this->assertSame(FinancialEventClaim::CLAIMED, $this->claims->claim('import', 'order:42', 1));
        $this->assertSame(FinancialEventClaim::ALREADY_CLAIMED, $this->claims->claim('import', 'order:42', 2));

        $this->assertSame(1, (int) DB::table(FinancialEventClaim::TABLE)
            ->where('event_key', 'order:42')->value('store_id'),
            'the recorded tenant is not the first claimant\'s, so attribution follows whoever asked '
            . 'last rather than whoever ran the effect');
    }

    /** A crashed effect can be retried; a finished one cannot be re-armed. */
    public function test_a_released_claim_can_be_retried_and_a_completed_one_cannot(): void
    {
        $this->assertSame(FinancialEventClaim::CLAIMED, $this->claims->claim('import', 'order:100'));

        $this->assertTrue($this->claims->release('import', 'order:100', 'the importer threw'),
            'an uncompleted claim could not be released, so a crashed effect leaves the event stuck '
            . 'with nobody able to retry it');

        $this->assertSame(FinancialEventClaim::CLAIMED, $this->claims->claim('import', 'order:100'),
            'the retry was refused as a duplicate, so releasing a claim did not actually free the '
            . 'key and the release is cosmetic');

        $this->assertTrue($this->claims->complete('import', 'order:100', 'imported'));

        $this->assertFalse($this->claims->release('import', 'order:100', 'a mistaken release'),
            'a COMPLETED claim was released. That re-arms the double execution this primitive '
            . 'exists to prevent, so a caller calling release() on the wrong path must not be able '
            . 'to cause one.');

        $this->assertSame(FinancialEventClaim::ALREADY_CLAIMED,
            $this->claims->claim('import', 'order:100'),
            'a completed event can be claimed again, which is a second execution');
    }

    /** A completion is recorded once, so a crashed run stays distinguishable from a finished one. */
    public function test_a_completion_is_recorded_once_and_names_what_the_effect_reported(): void
    {
        $this->claims->claim('import', 'order:200');

        $this->assertTrue($this->claims->complete('import', 'order:200', 'imported'));
        $this->assertFalse($this->claims->complete('import', 'order:200', 'imported again'),
            'a second completion was accepted, so `outcome` would follow the last caller rather '
            . 'than the run that actually happened');

        $row = DB::table(FinancialEventClaim::TABLE)->where('event_key', 'order:200')->first();

        $this->assertSame('imported', $row->outcome);
        $this->assertNotNull($row->completed_at);

        /* COMPLETING SOMETHING NEVER CLAIMED IS REFUSED rather than silently doing nothing -- the
           caller's sequencing is wrong and the return value is how it finds out. */
        $this->assertFalse($this->claims->complete('import', 'order:no-such-claim', 'imported'));

        /* AND AN UNCOMPLETED CLAIM IS VISIBLE AS ONE: the state a crashed effect leaves behind. */
        $this->claims->claim('import', 'order:201');
        $this->assertNull(
            DB::table(FinancialEventClaim::TABLE)->where('event_key', 'order:201')->value('completed_at'),
            'a fresh claim already reads as completed, so a crashed effect would be '
            . 'indistinguishable from a finished one');
    }

    /**
     * THE MERCHANT-FACING READ REFUSES AN UNRESOLVED TENANT rather than answering broadly.
     *
     * CLAUDE.md: `null_tenant => 'open'` means an unresolved tenant adds NO predicate, so a read
     * that passed a null store through would return every tenant's rows and look like an empty
     * filter. Driven with real foreign rows present, because an empty table cannot tell a refusal
     * from a correct empty answer.
     */
    public function test_the_store_read_is_scoped_and_refuses_an_unresolved_tenant(): void
    {
        $this->claims->claim('import', 'order:300', 11);
        $this->claims->claim('cod_settlement', 'order:303', 11);
        $this->claims->claim('import', 'order:301', 22);
        $this->claims->claim('import', 'order:302', null);

        $mine = $this->claims->claimsForStore(11);

        $this->assertCount(2, $mine,
            'the store read returned another tenant\'s claims or the untenanted one');
        $this->assertSame(['order:300', 'order:303'],
            collect($mine)->pluck('event_key')->sort()->values()->all());

        $this->assertCount(1, $this->claims->claimsForStore(11, 'import'),
            'the type filter is not applied, so a surface asking for one kind of event gets them all');

        foreach ([null, 0, -1] as $unresolved) {
            $this->assertSame([], $this->claims->claimsForStore($unresolved),
                'an unresolved tenant was answered with rows. With `null_tenant => open` that is a '
                . 'cross-tenant read dressed as an empty filter, and the NULL-store rows belong to '
                . 'an operator surface rather than to a merchant.');
        }
    }

    /**
     * A DATABASE WITHOUT THE TABLE IS SAFE AND SAYS SO, rather than throwing into a money path.
     *
     * The migration is development-and-test-only, so this is the state of any database that has not
     * had it. `UNAVAILABLE` is neither a licence to run nor a licence to skip, which the property
     * test above asserts over every outcome.
     */
    public function test_a_database_without_the_table_answers_unavailable_rather_than_throwing(): void
    {
        Schema::drop(FinancialEventClaim::TABLE);

        $this->assertFalse($this->claims->available());
        $this->assertSame(FinancialEventClaim::UNAVAILABLE, $this->claims->claim('import', 'order:1'));
        $this->assertFalse($this->claims->complete('import', 'order:1', 'x'));
        $this->assertFalse($this->claims->release('import', 'order:1', 'x'));
        $this->assertFalse($this->claims->isClaimed('import', 'order:1'));
        $this->assertSame([], $this->claims->claimsForStore(1));
    }

    /**
     * THIS PRIMITIVE RE-DECIDES NOTHING THAT ALREADY WORKS.
     *
     * `ARCH-002` and `EX-002` forbid a parallel engine, and two deciders that can disagree need a
     * reconciler nobody has written. The six existing mechanisms stay the authority for their own
     * events, and the way that is kept true is that NO existing call site uses this class — so if
     * somebody wires it beside one of them, this fails and the question gets asked.
     *
     * Comments are stripped, because this file's own prose names the class and a census that reads
     * comments can be broken by prose about the thing it measures.
     */
    public function test_no_existing_mechanism_has_been_rewired_through_this_primitive(): void
    {
        $callers = $this->filesNaming('FinancialEventClaim');

        /*
         * THE DETECTOR IS NOT VACUOUS, PROVED BEFORE ITS ANSWER IS BELIEVED.
         *
         * This case asserts an EMPTY set, which is exactly the shape that passes when the
         * instrument is broken: a wrong `base_path`, a walk that visits nothing, a stripper that
         * throws and leaves the list empty. So the same walk is first asked for a string that is
         * certainly in `app/` -- the older sibling this class inherits its fix from -- and must
         * find it. An empty answer there means the walk, not the codebase, is empty.
         */
        $control = $this->filesNaming('ExternalOrderImport');

        $this->assertContains('app/Support/Channels/ExternalOrderImport.php', $control,
            'the walk did not find a class that IS in `app/`, so its empty answer below would '
            . 'prove nothing about whether this primitive has been wired in');
        $this->assertGreaterThan(1, count($control),
            'the walk found the class only in its own file, so it is not reaching call sites');

        $this->assertSame([], $callers,
            "this primitive is now used by application code:\n  " . implode("\n  ", $callers)
            . "\n\nThat may well be right -- it is what the class is FOR -- but it must be a "
            . 'deliberate step, not a drive-by. If the call site is a NEW financial or inventory '
            . 'event, add it to this list and say which event it claims. If it replaces one of the '
            . 'six mechanisms the migration header measures (COD collection, external channel '
            . 'orders, plan payment completion, operator approvals, cancelled-order stock restore, '
            . 'commission reversal), STOP: ARCH-002 and EX-002 forbid a second decider, and the '
            . 'two would need a reconciler nobody has written.');
    }

    /**
     * Every PHP file under `app/` and `packages/workdo/` whose CODE names the given symbol.
     *
     * Comments are stripped, because this file's own prose names the class it is looking for and a
     * census that reads comments can be satisfied -- or broken -- by prose about the thing it
     * measures. The raw prefilter is an optimisation that cannot change the answer: a file whose
     * bytes do not contain the string cannot contain it once comments are removed.
     *
     * @return list<string> relative paths, sorted
     */
    private function filesNaming(string $symbol): array
    {
        $found = [];

        foreach (['app', 'packages/workdo'] as $root) {
            foreach (new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(base_path($root), \FilesystemIterator::SKIP_DOTS)
            ) as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $path = $file->getPathname();

                if (! str_contains((string) file_get_contents($path), $symbol)) {
                    continue;
                }

                $relative = ltrim(str_replace(base_path(), '', $path), '/');

                if ($relative === 'app/Support/Events/FinancialEventClaim.php') {
                    continue;
                }

                if (str_contains($this->sourceWithoutComments($relative), $symbol)) {
                    $found[] = $relative;
                }
            }
        }

        sort($found);

        return $found;
    }
}
