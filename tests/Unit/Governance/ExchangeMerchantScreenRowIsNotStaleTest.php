<?php

namespace Tests\Unit\Governance;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `GAP-1003` — THE REGISTER MAY NOT SAY THE EXCHANGE HAS NO MERCHANT SCREEN WHILE THE SCREEN IS ON DISK.
 * =================================================================================================
 *
 * WHAT THIS COST, MEASURED RATHER THAN WARNED ABOUT. `GAP-1003`'s row read *"**OPEN** — THE EXCHANGE
 * OPERATION HAS A DOOR AND NO MERCHANT SCREEN"* and *"**Next action: a Phase 02 UI slice**, after the
 * owner question named on `GAP-1001` is answered"*. The screen shipped on **2026-12-05** (`5e2346dbf`)
 * and the owner question — `J330` — was **answered the same day**. On **2026-12-16**, eleven days
 * later, a lane was briefed from those sentences to build the picker and the price field, created a
 * worktree, and discovered both already in `resources/views/order/refund_details.blade.php` with
 * `ExchangeControlRendersTest` driving nine cases over them. The whole brief was scoped from a
 * sentence that was a week and a half out of date.
 *
 * **THAT IS THE SECOND TIME THIS EXACT CLASS HAS DISPATCHED A LANE TO REBUILD SHIPPED WORK.**
 * `OpenOwnerDecisionsDoNotNameBuiltCodeTest` exists for the first — `J38`/`CUST-003`, where three
 * build commits touched no governance file and a Phase 03 lane was sent to build
 * `App\Support\Storefront\ProductFacets` after it was already applied at both web doors. Its own
 * docblock says *"ADDING A ROW IS THE WAY TO EXTEND THIS"*, and this gap is **not** one of its rows:
 * its pair list enumerates three `CUST-003` clauses, each keyed on a `Blocks: IMPLEMENTATION`
 * paragraph inside the `J38` entry of `OWNER-DECISION-PACKAGE.md`. `GAP-1003` has no such entry, and
 * creating one moves counters `OwnerDecisionPackageIntegrityTest` asserts and is the integrator's
 * reconciliation rather than a lane's. So this file is the narrower gate that fits where that one
 * does not reach.
 *
 * -------------------------------------------------------------------------------------------------
 * BOTH DIRECTIONS, AND THE SECOND IS WHAT KEEPS THE FIRST HONEST
 * -------------------------------------------------------------------------------------------------
 *
 * A gate that only asked *"does the row still say OPEN"* would pass the moment somebody deleted the
 * screen, because then the row would be right again — and it would also pass if the row were simply
 * erased, which loses the fact that the gap existed. So three things are asserted:
 *
 *   1. THE SCREEN IS REALLY THERE. If it is not, every other assertion here is about nothing, and
 *      the failure message says to put the row BACK rather than to edit this file.
 *   2. THE ROW DOES NOT PRESENT THE MISSING SCREEN AS A LIVE FINDING.
 *   3. THE ORIGINAL FINDING IS STILL QUOTED. This project's rule: an answered question whose
 *      reasoning has been erased cannot be audited. The correction must say when it was overtaken,
 *      not delete what was overtaken.
 *
 * WHAT THIS DOES NOT CLAIM: that the screen is COMPLETE. Two residuals are recorded on the row
 * itself as of 2026-12-16 — the replacement picker offers no variant, so a store whose catalogue is
 * variant products can record no exchange at all, and there is no Flutter or `api/admin` parity. A
 * row may be closed and still carry named residuals; what it may not do is tell a reader the control
 * does not exist.
 */
final class ExchangeMerchantScreenRowIsNotStaleTest extends TestCase
{
    private const REPO = __DIR__ . '/../../..';

    private const REGISTER = 'docs/development/MASTER-PLAN-GAP-REGISTER.md';

    /** The recording control's own screen, and the hook each of its two required inputs carries. */
    private const SCREEN = 'resources/views/order/refund_details.blade.php';

    /** The sentence the correction must keep rather than delete. */
    private const ORIGINAL_FINDING = 'THE EXCHANGE OPERATION HAS A DOOR AND NO MERCHANT SCREEN';

    private function read(string $relative): string
    {
        $path = self::REPO . '/' . $relative;

        $this->assertFileExists($path, $relative . ' is not on disk');

        return (string) file_get_contents($path);
    }

    /** The one `GAP-1003` row of the register, as a single line. */
    private function row(): string
    {
        $matched = preg_grep(
            '/^\| `GAP-1003` \|/',
            preg_split('/\R/', $this->read(self::REGISTER)) ?: []
        );

        $this->assertCount(1, $matched, sprintf(
            'the register does not carry exactly one `GAP-1003` row (found %d). Either the id was '
            . 'renamed — re-point this file — or the row was deleted, which loses the record of a '
            . 'gap that really existed.',
            count($matched)
        ));

        return (string) reset($matched);
    }

    /*
    |--------------------------------------------------------------------------
    | DIRECTION ONE — the screen is really on disk
    |--------------------------------------------------------------------------
    */

    /**
     * THE PREMISE. Without it, the row-text assertions below pass for the worst possible reason:
     * somebody removed the control, the row became accurate again, and this gate congratulated
     * them.
     */
    #[Test]
    public function test_premise_the_merchant_exchange_screen_is_on_disk_with_both_required_inputs(): void
    {
        $view = $this->read(self::SCREEN);

        /* Blade comments stripped: this repository has been bitten eight times by a census that a
           comment about its own subject could satisfy, and this very view carries several
           paragraphs naming `order-exchange` in prose. */
        $live = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $view);

        $this->assertStringContainsString("route('order.exchange')", $live, sprintf(
            '%s no longer posts to the exchange door. If the control was REMOVED, `GAP-1003` should '
            . 'go back to reading OPEN and this file should be deleted with it — do not edit the '
            . 'assertions below to match a screen that is gone.', self::SCREEN
        ));

        /*
         * ANCHORED TO THE ELEMENT, NOT TO THE CLASS NAME — AND THE FIRST DRAFT WAS NOT, WHICH ITS
         * OWN MUTATION PROVED. Removing `exchange-replacement` from the `<select>` tag left this
         * premise GREEN, because the string occurs TWICE in this view (measured, not estimated:
         * `refund_details.blade.php:197` on the control and `:908` in a jQuery selector), so
         * replacing the first left the second standing. So the assertion was
         * satisfied by a selector that could have been pointing at nothing — a control that does
         * not exist and a script that looks for it is precisely the state `GAP-1003` describes.
         * `CLAUDE.md`'s *"scope the search to the block"* applied to a tag: each hook must appear
         * INSIDE an opening tag of the right kind.
         */
        foreach ([
            'select' => ['exchange-replacement', 'the store-scoped replacement picker'],
            'input' => ['exchange-price', 'the quoted-price field, the second input the row names'],
        ] as $tag => [$hook, $what]) {
            $this->assertMatchesRegularExpression(
                '/<' . $tag . '\b[^>]*\b' . preg_quote($hook, '/') . '\b/',
                $live,
                sprintf(
                    '%s no longer renders %s as a `<%s>` carrying `.%s`. That is one of the two '
                    . 'inputs `GAP-1003` was raised for; if it has gone, the row is accurate again '
                    . 'and this gate is not — put the row back rather than loosening this.',
                    self::SCREEN, $what, $tag, $hook
                )
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | DIRECTION TWO — the row does not describe that screen as absent
    |--------------------------------------------------------------------------
    */

    /**
     * THE CLAIM ITSELF, scoped to how the finding cell OPENS.
     *
     * The status word a reader acts on is the first one in the cell, which is why the assertion is
     * on the opening and not on the whole row: the row goes on to quote the original finding
     * verbatim, so a row-wide search for the word `OPEN` would report a correct row as stale —
     * `CLAUDE.md`'s census-reads-prose trap arriving inside the ratchet written to stop a document
     * going stale, which is exactly what happened to the first draft of
     * `OpenOwnerDecisionsDoNotNameBuiltCodeTest`.
     */
    #[Test]
    public function test_the_row_does_not_open_by_calling_the_missing_screen_a_live_finding(): void
    {
        $cells = explode(' | ', $this->row());

        $this->assertGreaterThanOrEqual(4, count($cells),
            'the `GAP-1003` row does not parse into the register\'s five columns');

        /*
         * `| gap | requirement | phase | finding | disposition |`, so index 3 is the finding and
         * index 2 is the phase. **THE FIRST DRAFT ASSERTED `04 | **` ON INDEX 3 AND WENT RED
         * AGAINST A CORRECT REGISTER**, because an `awk -F'|'` reading taken while the row was
         * being drafted splits on the BARE pipe and puts the phase in field 4, while this splits on
         * `' | '` and puts it in element 2. Two readings of one table, one off by a column — the
         * same shape as the key-space confusion `RefundExchangeGuardReadsTheRefundTest` records,
         * arriving in an instrument rather than in a handler. The phase is now asserted where it
         * really is, which also pins the column index this case depends on.
         */
        $this->assertSame('04', trim($cells[2]), sprintf(
            'the `GAP-1003` row no longer carries its phase in the third column, so the finding '
            . 'cell is not where this case looks for it. Columns read: %s',
            implode(' // ', array_map(static fn ($c) => substr((string) $c, 0, 24), $cells))
        ));

        $finding = $cells[3];

        $this->assertStringStartsWith('**', $finding, sprintf(
            'the finding cell no longer begins with a bold status, so this case cannot tell the '
            . 'claim from the record. Cell begins: %s',
            substr($finding, 0, 80)
        ));

        $opening = substr($finding, 0, 200);

        $this->assertStringNotContainsString('**OPEN', $opening, sprintf(
            "the `GAP-1003` row still OPENS as an open finding while the merchant screen is on "
            . "disk (`%s` posts to `order.exchange` and renders both inputs). This is the sentence "
            . "a lane reads first and scopes its work from — on 2026-12-16 one did, and rebuilt "
            . "nothing because the work was already there. Amend the row with what was built and "
            . "keep the original finding quoted; do not delete either.\n\nThe cell opens:\n\n  %s",
            self::SCREEN, $opening
        ));

        $this->assertMatchesRegularExpression('/\*\*CLOSED 20\d\d-\d\d-\d\d/', $opening,
            'the row\'s opening does not say WHEN the gap closed. A correction that drops the date '
            . 'cannot be reconciled against the commit that closed it, which is the whole reason '
            . 'the twelve-day drift above was invisible.');
    }

    /**
     * THE CORRECTION MAY NOT BE MADE BY ERASURE.
     *
     * The absence of `**OPEN` from the cell's opening is satisfiable by deleting the finding
     * altogether, which loses the fact that the operation really did ship without a screen — and
     * that fact is the evidence for `F237`, this repository's standing cautionary case about a
     * mechanism recorded as DONE whose production callers never existed.
     */
    #[Test]
    public function test_the_original_finding_is_still_quoted_rather_than_deleted(): void
    {
        $row = $this->row();

        $this->assertStringContainsString(self::ORIGINAL_FINDING, $row,
            'the original `GAP-1003` finding has been deleted rather than marked as overtaken. '
            . 'This project\'s rule is that an answered question whose reasoning has been erased '
            . 'cannot be audited: keep the sentence, say when it stopped being true.');

        $this->assertMatchesRegularExpression('/OVERTAKEN|no longer true|KEPT VERBATIM/i', $row,
            'the row quotes its original finding without saying that it was overtaken, so a reader '
            . 'meeting the quotation has no way to tell it from a live claim.');
    }

    /**
     * AND THE NEXT-ACTION SENTENCE, WHICH IS THE ONE A LANE IS ACTUALLY DISPATCHED BY.
     *
     * `GapRegisterAndTraceabilityAgreeTest::test_no_register_next_action_dispatches_something_the_matrix_has_struck_through`
     * guards the other direction of this — a next action naming work the matrix has struck out. This
     * guards the direction that bit: a next action naming work the CODE has already done.
     */
    #[Test]
    public function test_the_next_action_sentence_is_marked_overtaken_rather_than_left_live(): void
    {
        $row = $this->row();

        $position = strpos($row, 'Next action: a Phase 02 UI slice');

        $this->assertNotFalse($position,
            'the `GAP-1003` row no longer carries its original next action. If it was deleted, the '
            . 'record of what a lane was dispatched to do went with it; mark it struck through '
            . 'instead.');

        /* The strike-through must be on the sentence, not merely somewhere in the row. */
        $this->assertSame('~~**Next action', substr($row, (int) $position - 4, 15), sprintf(
            'the original next action is not struck through where it stands. A reader scanning for '
            . '"Next action" finds this sentence first and acts on it; a correction placed further '
            . 'down the cell is not read in time. Found instead: %s',
            substr($row, max(0, (int) $position - 20), 40)
        ));
    }

    /**
     * THE INSTRUMENT CONTROL. A ratchet that cannot fail is this project's named failure mode, so
     * the detector is shown a row carrying the stale opening and must refuse it.
     */
    #[Test]
    public function test_the_detector_fires_on_an_injected_stale_opening(): void
    {
        $stale = '| `GAP-1003` | `RET-003`, `P02-E` | 04 | **OPEN — THE EXCHANGE OPERATION HAS A '
            . 'DOOR AND NO MERCHANT SCREEN.** | **Next action: a Phase 02 UI slice.** |';

        $cells = explode(' | ', $stale);
        $opening = substr($cells[3], 0, 200);

        $this->assertStringContainsString('**OPEN', $opening,
            'the detector does not see a stale opening in a row that plainly carries one, so the '
            . 'case above proves nothing about the real register');

        $this->assertDoesNotMatchRegularExpression('/\*\*CLOSED 20\d\d-\d\d-\d\d/', $opening,
            'the detector reads a closure date out of a row that has none');
    }
}
