<?php

namespace Tests\Unit\Commerce;

use App\Support\Channels\ExternalOrderImport;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `P04-CH-01` OBLIGATION 4 — «استيراد الطلبات الخارجية دون تكرار.»
 * =================================================================================================
 *
 * *Importing external orders WITHOUT DUPLICATION.* §04-G's fourth bullet, read from
 * `docs/development/master-plan/MASTER-PRODUCT-PLAN-v1.0-BASE.md` and `DECISION-ID-REGISTER.md`.
 *
 * `P04-CH-01`'s row calls this *"the one obligation with real coverage"* and that is correct about
 * the Zid path. **Nothing asserted it** — measured: no test in the repository named the Zid order
 * import outside the OAuth install and the conflict detector — and the guarantee belonged to one
 * integration rather than to the platform. `ZidExternalOrderImportTest` pins the existing Zid
 * behaviour including its schema-level unique index; this file is the claim point a SECOND importer
 * would use, and the reason it is a table.
 *
 * -------------------------------------------------------------------------------------------------
 * THE ONE DESIGN DECISION: INSERT AND LET IT FAIL, NEVER READ-THEN-INSERT
 * -------------------------------------------------------------------------------------------------
 *
 * The obvious implementation is `if (! isImported(...)) { insert(...); }`. It passes every
 * single-process test and races in production: two webhook deliveries handled concurrently both
 * read "absent" and both insert. So {@see ExternalOrderImport::claim()} INSERTS and treats a unique
 * violation as `already_imported`, and the uniqueness lives in the schema.
 *
 * **THAT PROPERTY IS ASSERTED BY DRIVING THE ENGINE, not by reading the code**: the test below
 * inserts a duplicate row directly and asserts the database refuses it, so a migration that lost
 * the index fails here instead of silently converting the guarantee into a lucky branch.
 *
 * -------------------------------------------------------------------------------------------------
 * IT DOES NOT DECIDE ANYTHING FOR ZID, AND THAT IS DELIBERATE
 * -------------------------------------------------------------------------------------------------
 *
 * `zid_orders.zid_order_id` carries its own UNIQUE index and `saveOrder()` keys on it. Making this
 * ledger a second decider would be two mechanisms that can disagree about whether an order is new,
 * which needs a reconciler — `ARCH-002` («عدم تكرار محركات ... الطلبات ...») and `EX-002` forbid
 * exactly that. Zid RECORDS here and still decides there, and
 * `ZidExternalOrderImportTest::test_the_ledger_does_not_decide_whether_a_zid_order_is_new` asserts
 * the separation rather than leaving it to this comment.
 */
final class ExternalOrderImportTest extends TestCase
{
    use RefreshDatabase;

    private const STORE_A = 41;

    private function ledger(): ExternalOrderImport
    {
        return new ExternalOrderImport(DB::connection());
    }

    public function test_the_first_sighting_is_claimed_and_the_second_is_not(): void
    {
        $this->assertSame(
            ExternalOrderImport::CLAIMED,
            $this->ledger()->claim('shopify', 'shop-1', '9001', self::STORE_A)
        );
        $this->assertSame(
            ExternalOrderImport::ALREADY_IMPORTED,
            $this->ledger()->claim('shopify', 'shop-1', '9001', self::STORE_A)
        );
        $this->assertSame(1, DB::table(ExternalOrderImport::TABLE)->count());

        /*
         * AND THE CLAIM RECORDS WHEN. Added after a mutation nulling `first_seen_at` at the insert
         * left every other case green -- the sibling that guards `first_seen_at` sets it by hand
         * before re-claiming, so it never saw the initial write. "When did this order first arrive"
         * is half of what a ledger is for.
         */
        $row = DB::table(ExternalOrderImport::TABLE)->where('external_order_id', '9001')->first();
        $this->assertNotNull($row->first_seen_at, 'the ledger did not record when the order arrived');
        $this->assertNotNull($row->last_seen_at);
    }

    /**
     * THE SCHEMA IS THE GUARANTEE, so the engine is asked rather than the code read. A migration
     * that lost this index would turn `claim()` into a branch that races, and nothing else would
     * notice.
     */
    public function test_the_unique_index_is_what_refuses_a_duplicate(): void
    {
        $this->ledger()->claim('shopify', 'shop-1', '9001', self::STORE_A);

        $this->expectException(QueryException::class);

        DB::table(ExternalOrderImport::TABLE)->insert([
            'store_id' => self::STORE_A, 'channel_code' => 'shopify',
            'channel_store_id' => 'shop-1', 'external_order_id' => '9001',
            'first_seen_at' => now(), 'last_seen_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * THE KEY INCLUDES THE CHANNEL'S OWN SHOP ID. An external order id is unique only inside the
     * channel's namespace, so two shops' order #1 are two imports and not a duplicate.
     */
    public function test_two_shops_on_one_channel_may_share_an_external_order_id(): void
    {
        $this->assertSame(
            ExternalOrderImport::CLAIMED,
            $this->ledger()->claim('shopify', 'shop-1', '1', self::STORE_A)
        );
        $this->assertSame(
            ExternalOrderImport::CLAIMED,
            $this->ledger()->claim('shopify', 'shop-2', '1', self::STORE_A + 1)
        );
        $this->assertSame(2, DB::table(ExternalOrderImport::TABLE)->count());
    }

    public function test_two_channels_may_share_an_external_order_id(): void
    {
        $this->assertSame(ExternalOrderImport::CLAIMED, $this->ledger()->claim('shopify', 's', '1'));
        $this->assertSame(ExternalOrderImport::CLAIMED, $this->ledger()->claim('zid', 's', '1'));
        $this->assertSame(2, DB::table(ExternalOrderImport::TABLE)->count());
    }

    public function test_a_repeat_sighting_moves_last_seen_and_never_first_seen(): void
    {
        $this->ledger()->claim('shopify', 'shop-1', '9001', self::STORE_A);

        $first = DB::table(ExternalOrderImport::TABLE)->where('external_order_id', '9001')->first();

        DB::table(ExternalOrderImport::TABLE)->where('id', $first->id)->update([
            'first_seen_at' => '2020-01-01 00:00:00',
            'last_seen_at' => '2020-01-01 00:00:00',
        ]);

        $this->ledger()->claim('shopify', 'shop-1', '9001', self::STORE_A);

        $after = DB::table(ExternalOrderImport::TABLE)->where('id', $first->id)->first();

        $this->assertSame('2020-01-01 00:00:00', (string) $after->first_seen_at,
            'a repeat sighting rewrote first_seen_at, so the ledger no longer says when the order arrived');
        $this->assertNotSame('2020-01-01 00:00:00', (string) $after->last_seen_at);
    }

    public function test_the_local_row_is_linked_after_the_claim(): void
    {
        $this->ledger()->claim('zid', 'zid-store-7', '55001');

        $this->assertTrue($this->ledger()->linkTo('zid', 'zid-store-7', '55001', 'zid_orders', 12));

        $row = DB::table(ExternalOrderImport::TABLE)->where('external_order_id', '55001')->first();

        $this->assertSame('zid_orders', $row->local_table);
        $this->assertSame(12, (int) $row->local_id);
    }

    public function test_linking_an_unclaimed_import_changes_nothing(): void
    {
        $this->assertFalse($this->ledger()->linkTo('zid', 'zid-store-7', 'never-seen', 'zid_orders', 12));
        $this->assertSame(0, DB::table(ExternalOrderImport::TABLE)->count());
    }

    public function test_is_imported_answers_per_channel_and_per_shop(): void
    {
        $this->ledger()->claim('shopify', 'shop-1', '9001', self::STORE_A);

        $this->assertTrue($this->ledger()->isImported('shopify', 'shop-1', '9001'));
        $this->assertFalse($this->ledger()->isImported('shopify', 'shop-2', '9001'));
        $this->assertFalse($this->ledger()->isImported('zid', 'shop-1', '9001'));
        $this->assertFalse($this->ledger()->isImported('shopify', 'shop-1', '9002'));
    }

    // ---- THE TENANT, AND WHAT THE LEDGER REFUSES TO GUESS ---------------------------------- //

    /**
     * A ROW WITH NO TENANT MAY NOT BE ANSWERED FOR A MERCHANT. `zid_stores` links a channel store
     * to a Delivery Syria account rather than to a tenant, so the one channel that imports orders
     * today writes `store_id = NULL` — and `ChannelOrderConflicts`'s header records the
     * consequence: a surface over such rows must be operator-only. So the merchant-scoped reader
     * refuses rather than treating "no tenant recorded" as "this merchant's".
     */
    public function test_a_row_with_no_tenant_is_not_answered_for_a_merchant(): void
    {
        $this->ledger()->claim('zid', 'zid-store-7', '55001');

        $this->assertTrue($this->ledger()->isImported('zid', 'zid-store-7', '55001'),
            'the operator-level question is still answerable');
        $this->assertSame([], $this->ledger()->importsForStore(self::STORE_A),
            'a row with no tenant was shown to a merchant');
    }

    public function test_a_merchants_reader_shows_only_that_merchants_imports(): void
    {
        $this->ledger()->claim('shopify', 'shop-1', '9001', self::STORE_A);
        $this->ledger()->claim('shopify', 'shop-2', '9002', self::STORE_A + 1);

        $mine = $this->ledger()->importsForStore(self::STORE_A);

        $this->assertCount(1, $mine);
        $this->assertSame('9001', $mine[0]['external_order_id']);
    }

    // ---- PRODUCTION POSTURE ----------------------------------------------------------------- //

    public function test_with_the_table_absent_every_door_answers_its_empty_answer(): void
    {
        Schema::drop(ExternalOrderImport::TABLE);

        $this->assertFalse($this->ledger()->available());
        $this->assertSame(
            ExternalOrderImport::UNAVAILABLE,
            $this->ledger()->claim('shopify', 'shop-1', '9001', self::STORE_A)
        );
        $this->assertFalse($this->ledger()->isImported('shopify', 'shop-1', '9001'));
        $this->assertFalse($this->ledger()->linkTo('shopify', 'shop-1', '9001', 'orders', 1));
        $this->assertSame([], $this->ledger()->importsForStore(self::STORE_A));
    }

    /** An empty external id is not an import. A claim on one would collide with every other. */
    public function test_an_empty_external_order_id_is_refused(): void
    {
        $this->assertSame(
            ExternalOrderImport::REFUSED_NO_EXTERNAL_ID,
            $this->ledger()->claim('shopify', 'shop-1', '   ', self::STORE_A)
        );
        $this->assertSame(
            ExternalOrderImport::REFUSED_NO_EXTERNAL_ID,
            $this->ledger()->claim('shopify', '', '9001', self::STORE_A)
        );
        $this->assertSame(0, DB::table(ExternalOrderImport::TABLE)->count());
    }

    public function test_the_outcomes_are_distinct(): void
    {
        $outcomes = [
            ExternalOrderImport::CLAIMED,
            ExternalOrderImport::ALREADY_IMPORTED,
            ExternalOrderImport::UNAVAILABLE,
            ExternalOrderImport::REFUSED_NO_EXTERNAL_ID,
            ExternalOrderImport::REFUSED_WRITE_FAILED,
        ];

        $this->assertSame($outcomes, array_values(array_unique($outcomes)));
    }

    // ---- FAIL CLOSED: "ALREADY IMPORTED" MUST MEAN A ROW IS REALLY THERE ------------------- //

    /*
     * ═══════════════════════════════════════════════════════════════════════════════════════════
     *  AN UNCONDITIONAL `catch (QueryException)` ANSWERED "ALREADY IMPORTED" FOR EVERY DATABASE
     *  ERROR, AND THAT IS FAIL-OPEN IN THE DIRECTION THAT LOSES AN ORDER.  (found 2026-12-03)
     * ═══════════════════════════════════════════════════════════════════════════════════════════
     *
     * `claim()`'s design is right and the file argues it well: INSERT and read the unique index's
     * refusal as the answer, because read-then-insert races. **But the catch was not narrowed to
     * that refusal.** Any `QueryException` on the INSERT was answered `already_imported` -- with no
     * row written and nothing logged.
     *
     * WHY THAT IS A MONEY-ADJACENT DEFECT RATHER THAN UNTIDINESS. The class's own header states
     * what it is for: *"A new importer gets the guarantee from the index here, through an INSERT
     * that is allowed to fail rather than a read-then-write."* So `claim()` IS the gate for any
     * second importer, and an importer told `already_imported` **skips the order**. A guard that
     * answers "we already have this" when nothing was recorded does not produce a duplicate; it
     * produces a **dropped external order**, silently, which is worse, because a duplicate is
     * visible and a missing order is not.
     *
     * THE SHAPES THAT REACH IT, each a real refusal that is not the dedup key's:
     *
     *   - a **data-too-long** value. `channel_store_id` and `external_order_id` are `varchar(191)`;
     *     on MySQL in strict mode a longer provider reference is an error. **This one CANNOT be
     *     shown in this suite** -- SQLite's type affinity enforces no length, which is exactly the
     *     class of MySQL defect CLAUDE.md records SQLite hiding -- so it is named here and the
     *     portable instrument below stands in for it;
     *   - a **deadlock or lock-wait timeout** under concurrency, which is the condition this class
     *     exists to be correct under;
     *   - a column missing after a partial migration, or any other `NOT NULL` refusal.
     *
     * AND THE EVIDENCE WAS ALREADY IN HAND AND DISCARDED: the `update()` in the catch block
     * matched **zero rows** in every one of those cases and the method still returned
     * `already_imported`.
     *
     * THE INSTRUMENT. A second unique index on `external_order_id` alone makes the INSERT fail for
     * a reason that is **not** the dedup key -- two different shops' order `9001` have different
     * key tuples, so neither is a duplicate by the key that decides. It is deterministic, portable,
     * and it stands for the whole class: *a refusal the dedup key did not cause.*
     *
     * THE FIX IS ENGINE-AGNOSTIC AND DOES NOT PARSE A SQLSTATE: the only way to `already_imported`
     * is now a row that is really present. Anything else is `refused_write_failed`, logged, and a
     * caller cannot read it as a duplicate -- {@see ExternalOrderImport::isDuplicate()} is the
     * discriminator and names only the one outcome.
     */

    /** Make the INSERT fail for a reason that is not the dedup key's. */
    private function addAForeignUniqueIndex(): void
    {
        Schema::table(ExternalOrderImport::TABLE, function ($table) {
            $table->unique(['external_order_id'], 'eoi_test_foreign_unique');
        });
    }

    public function test_a_refusal_the_dedup_key_did_not_cause_is_not_answered_as_a_duplicate(): void
    {
        $this->assertSame(
            ExternalOrderImport::CLAIMED,
            $this->ledger()->claim('zid', 'shop-1', '9001')
        );

        $this->addAForeignUniqueIndex();

        /* A DIFFERENT shop's order 9001. By the key that decides -- (channel, channel_store_id,
           external_order_id) -- this is NOT a duplicate; only the foreign index refuses it. */
        $outcome = $this->ledger()->claim('zid', 'shop-2', '9001');

        $this->assertNotSame(ExternalOrderImport::ALREADY_IMPORTED, $outcome,
            'claim() answered `already_imported` for an INSERT the dedup key did not refuse. '
            . 'Nothing was recorded, so an importer that trusts this answer SKIPS a real external '
            . 'order -- a dropped order rather than a duplicate, and silent.');

        $this->assertSame(ExternalOrderImport::REFUSED_WRITE_FAILED, $outcome);

        $this->assertFalse(ExternalOrderImport::isDuplicate($outcome),
            'isDuplicate() is the discriminator a second importer uses, and it must name only the '
            . 'one outcome that means a row really exists.');

        /* AND THE LEDGER DID NOT QUIETLY GAIN A ROW EITHER. */
        $this->assertSame(0, DB::table(ExternalOrderImport::TABLE)
            ->where('channel_store_id', 'shop-2')->count());
    }

    /**
     * THE OTHER DIRECTION, WITHOUT WHICH THE CASE ABOVE COULD BE SATISFIED BY REFUSING EVERYTHING.
     *
     * A genuine duplicate -- the same key tuple a second time -- must still answer
     * `already_imported`, and `isDuplicate()` must agree. A fix that made every refusal
     * `refused_write_failed` would pass the test above and destroy the obligation.
     */
    public function test_a_real_duplicate_still_answers_already_imported_with_the_foreign_index_present(): void
    {
        $this->assertSame(
            ExternalOrderImport::CLAIMED,
            $this->ledger()->claim('zid', 'shop-1', '9001')
        );

        $this->addAForeignUniqueIndex();

        $outcome = $this->ledger()->claim('zid', 'shop-1', '9001');

        $this->assertSame(ExternalOrderImport::ALREADY_IMPORTED, $outcome,
            'the same key tuple twice is a duplicate and must be answered as one, foreign index or '
            . 'not. If this is now a refusal, the fix traded the obligation for the guard.');

        $this->assertTrue(ExternalOrderImport::isDuplicate($outcome));

        $this->assertSame(1, DB::table(ExternalOrderImport::TABLE)->count());
    }

    /**
     * THE DISCRIMINATOR NAMES EXACTLY ONE OUTCOME, asserted over the whole vocabulary.
     *
     * The enumerate-the-safe-set discipline: a test that only checked the two outcomes it had in
     * mind would be silent about the next one somebody adds, and the dangerous mistake is a NEW
     * outcome being read as a duplicate. Every constant is driven, so an addition has to come here.
     */
    public function test_only_already_imported_counts_as_a_duplicate(): void
    {
        $duplicate = [];

        foreach ([
            ExternalOrderImport::CLAIMED,
            ExternalOrderImport::ALREADY_IMPORTED,
            ExternalOrderImport::UNAVAILABLE,
            ExternalOrderImport::REFUSED_NO_EXTERNAL_ID,
            ExternalOrderImport::REFUSED_WRITE_FAILED,
        ] as $outcome) {
            if (ExternalOrderImport::isDuplicate($outcome)) {
                $duplicate[] = $outcome;
            }
        }

        $this->assertSame([ExternalOrderImport::ALREADY_IMPORTED], $duplicate,
            'exactly one outcome may mean "do not import this order". Any other one reading as a '
            . 'duplicate drops a real order.');
    }

    /**
     * A REFUSED WRITE IS REPORTED, because an unreported one is indistinguishable from a duplicate
     * in every log the operator has.
     *
     * `ZidProcessEvents::recordExternalImport()` already catches `\Throwable` and logs a warning,
     * but `claim()` never threw here -- it returned a cheerful `already_imported` -- so that
     * handler saw nothing. The level is `error`: a channel order that could not be claimed is a
     * possible lost order, and `warning` is this codebase's level for a recorded degradation.
     */
    public function test_a_refused_write_is_logged(): void
    {
        $this->ledger()->claim('zid', 'shop-1', '9001');
        $this->addAForeignUniqueIndex();

        Log::shouldReceive('error')
            ->once()
            ->withArgs(function (string $message, array $context = []) {
                return str_contains($message, 'channel order import')
                    && ($context['channel_code'] ?? null) === 'zid'
                    && ($context['external_order_id'] ?? null) === '9001';
            });

        $this->assertSame(
            ExternalOrderImport::REFUSED_WRITE_FAILED,
            $this->ledger()->claim('zid', 'shop-2', '9001')
        );
    }
}
