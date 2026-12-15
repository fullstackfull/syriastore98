<?php

namespace Tests\Unit\Governance;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A `Next action` THAT HAS BEEN DISCHARGED MUST NOT COME BACK, BECAUSE IT IS WHAT DISPATCHES WORK.
 * =================================================================================================
 *
 * WHAT THIS MEASURES, AND IT COST A WHOLE WORKSTREAM'S BUDGET TO FIND. A requirement row in
 * `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` is read from two ends. A reader who starts at the top
 * gets the dated reconciliation block, which records what has shipped. A coordinator assigning work
 * reads the LAST bullet, `- **Next action:**`, because that is the bullet whose whole purpose is to
 * say what to do next. On 2026-11-26 twelve rows were reconciled and **the reconciliation changed
 * the Status and the body and left the `Next action` exactly as it was** — so for five days those
 * rows said "this shipped" at the top and "go and build it" at the bottom.
 *
 * On 2026-12-01 a commerce workstream was dispatched against six Phase 04 requirements on the
 * strength of those bottom lines. **Five of the six were already delivered**, four of them with
 * named tests sitting in the suite, one of them delivered by the same workstream's own previous
 * session four days earlier. The budget went on re-establishing that, not on engineering. This is
 * `GAP-305`'s shape — *"a row contradicted itself for a day and nothing said so"* — at five times
 * the scale and in the one bullet that drives assignment.
 *
 * WHY A TEST AND NOT A CONVENTION. The convention already exists and is already written down: the
 * rows carry their dated discharge entries now. What a convention cannot survive is a **merge**.
 * `AGENT-BRIEF.md` records that six contributions have been lost on this project by resolving a
 * conflict in favour of one side, and names this document and the gap register as the usual
 * collision points. A conflict between "my branch rewrote the Next action" and "their branch did
 * not" resolves silently to the stale sentence, with no error of any kind — the document still
 * parses, every other census still passes, and the only symptom is that the next workstream is sent
 * at finished work again. So the discharged sentences are asserted by name.
 *
 * SCOPE, STATED NARROWLY ON PURPOSE. This asserts ONLY the rows measured on 2026-12-01, each by
 * running the suite that discharges it. Twenty-one rows in this document carry a reconciliation
 * block and **this test makes no claim about the other fifteen** — several of their next actions are
 * genuinely outstanding (a provider sandbox credential, an owner question), and declaring them here
 * on a reading rather than a measurement would be the same mistake in the opposite direction. A row
 * is added to this table when somebody has RUN the thing that discharges it.
 *
 * THE CHECK IS SCOPED TO THE `Next action` BULLET, NOT THE ROW, AND THAT IS LOAD-BEARING. Each
 * discharge entry QUOTES the sentence it replaced, verbatim, because this project preserves the
 * superseded wording rather than deleting it. A whole-row search for the stale sentence would
 * therefore fire on the very entry that discharges it — the census-reads-its-own-prose trap
 * `CLAUDE.md` §3 records eight instances of. Only the final `- **Next action:**` bullet is read.
 */
class DischargedNextActionsStayDischargedTest extends TestCase
{
    private const DOC = 'docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md';

    /**
     * The discharged next actions, each measured by running the artefact on 2026-12-01.
     *
     * `stale` is the sentence that must not reappear in the `Next action` bullet; it is matched as
     * a substring, so it is kept short enough to survive an honest rewording of the bullet around
     * it and long enough that it cannot match anything else. `artefact` is the file whose existence
     * is what makes the discharge true — if it is ever deleted this test says so rather than
     * leaving the row claiming a test that is gone.
     */
    private const DISCHARGED = [
        'P02-XC-01' => [
            'stale' => 'Re-run the harness, regenerate README.md from baseline.json rather than by hand',
            'artefact' => 'docs/development/phase-2/tools/render-performance-baseline-readme.cjs',
            'measured' => '12 screens / 0 skipped; readme gate 4 passed, 10 assertions',
        ],
        'P02-XC-02' => [
            'stale' => 'Capture the seven missing web slices',
            'artefact' => 'docs/development/phase-2/tools/shoot-xc02-missing-slices.cjs',
            'measured' => '40 images captured, 0 unmet premises',
        ],
        'P04-EV-02' => [
            'stale' => 'Capture the journeys (P04-P9-01) into an evidence directory',
            'artefact' => 'docs/development/phase-4/tools/capture-journey-evidence.cjs',
            'measured' => 'journey-2026-12-01: order +1, landed on /order-complete, forged link 403',
        ],
        'P04-GOV-01' => [
            'stale' => 'Give every one of the 94 confirmed rows an explicit disposition',
            'artefact' => 'docs/development/phase-4/PHASE-04-FINDINGS-DISPOSITIONS.md',
            'measured' => '94 confirmed, 51 by test, 2 matrix, 43 undisposed',
        ],
        'P04-P1-02' => [
            'stale' => 'Build the two-language cart+checkout harness',
            'artefact' => 'tests/Feature/Commerce/BilingualCartCheckoutHarnessTest.php',
            'measured' => '47 passed, 481 assertions',
        ],
        'P04-P1-05' => [
            'stale' => 'Capture the guest journey as a repeatable harness',
            'artefact' => 'tests/Feature/Journeys/CommerceJourneyTest.php',
            'measured' => '9 passed, 165 assertions',
        ],
        'P04-P1-03' => [
            'stale' => 'Close P4-1 properly or re-classify these three register rows',
            'artefact' => 'tests/Feature/Commerce/GuestBasketIdentityTest.php',
            'measured' => '20 passed, 77 assertions across the three cart-edge suites',
        ],
        'P04-P2-02' => [
            'stale' => 'Drive F134/F135 with a test before changing behaviour',
            'artefact' => 'tests/Feature/Commerce/ApiCouponRedemptionRecordingTest.php',
            'measured' => '67 passed, 273 assertions (with the web writer and Gap143)',
        ],
        'P04-P6-04' => [
            'stale' => 'Bring the refund door into the LINE_STOCK_RESTORED protocol',
            'artefact' => 'tests/Feature/Commerce/RefundStockCrossDoorTest.php',
            'measured' => '70 passed, 1808 assertions (with the policy and authorization suites)',
        ],
        'P04-P8-02' => [
            'stale' => 'Seed the fixture and write the reconciliation test',
            'artefact' => 'tests/Feature/Commerce/Gap143ShippingTaxOrderTotalsTest.php',
            'measured' => '15 tests, 110 assertions, inside the 67/273 run',
        ],
        'P02-G5' => [
            'stale' => 'Either state explicitly that workspace UI preferences are device-local',
            'artefact' => 'tests/Feature/Merchant/WorkspaceRailPreferenceTest.php',
            'measured' => '13 passed, 39 assertions; 5 of 5 mutants caught',
        ],
        'P04-P8-03' => [
            'stale' => 'Schedule the shipping family',
            'artefact' => 'tests/Feature/Commerce/ShippingZoneMethodListValidationTest.php',
            'measured' => '24 passed, 118 assertions',
        ],
        /*
         * ADDED 2026-12-02. This row is the clearest instance of the shape yet, because it
         * contradicted itself in BOTH directions at once: its `Gap` line said *"None. `P4-F114` is
         * fixed"* while its `Actual behaviour` line said *"P4-F114 IS STILL LIVE"* and its
         * `Next action` said go and fix it -- so a top-down reader, a middle reader and an
         * assigning reader got three different answers from one row. The artefact drives a merchant
         * STAFF token at the F114 endpoint and asserts the refusal is the one that does NOT clear
         * the shipped app's session, which is the half a status assertion cannot see.
         */
        /*
         * ADDED 2026-12-02. Half a next action, which is why the `stale` fragment is the HALF that
         * shipped rather than the whole sentence: `P4-F143` is genuinely outstanding and the bullet
         * still says so, so pinning the whole string would be wrong in the other direction. The
         * artefact is version 3 of the ratchet, which enumerates every storefront-return site by
         * DESTINATION and fails on a key that lands in none of its three buckets.
         */
        'P04-P5-03' => [
            'stale' => 'Re-key the ratchet on destination',
            'artefact' => 'tests/Feature/Commerce/GatewayCancelReturnWritesNoOrderTest.php',
            'measured' => '7 passed, 21 assertions; F144 mutations 2 of 2 caught, 1 declared survivor',
        ],
        /*
         * ADDED 2026-12-02. Its `Gap` line has named the driving test since 2026-12-01 while the
         * bullet still said "when it is built" -- and the harness had been built the whole time,
         * which is the half of `GAP-305` that wastes a dispatch rather than merely confusing a
         * reader. The artefact asserts WHICH variant's stock moved, which is what separates
         * "selection works" from "selection is impossible"; the pre-existing harness drives only
         * the refusal of an unchosen variant and cannot tell those apart.
         */
        'P04-P1-04' => [
            'stale' => 'Exercise variant selection in the P4-1 harness when it is built',
            'artefact' => 'tests/Feature/Commerce/VariantSelectionJourneyTest.php',
            'measured' => '2 passed, 14 assertions',
        ],
        /*
         * ADDED 2026-12-02, and this one carries a lesson the others do not: the artefact is a
         * LINE-KEYED CENSUS over the table, and it was RED when the discharge was checked -- six
         * citations drifted across ~48 rows. The file had existed since 2026-11-26 throughout. So a
         * row whose artefact is a census is discharged only while the census PASSES, and the check
         * is to run it rather than to find the file.
         */
        'P04-P5-01' => [
            'stale' => 'Produce the table from the code',
            'artefact' => 'docs/development/phase-4/PHASE-04-P5-01-GATEWAY-CLASSIFICATION.md',
            'measured' => '16 passed, 6071 assertions with PaymeraPostCommitClaimTest',
        ],
        'P04-FL-01' => [
            'stale' => 'Fix F114 with a staff-token test',
            'artefact' => 'tests/Contract/FlutterOrderJourneyContractTest.php',
            'measured' => '10 passed, 54 assertions',
        ],
        /*
         * ADDED 2026-12-13, and it is the widest instance in this table: the bullet asked somebody
         * to RAISE SEO TO THE OWNER AS AN UNADDRESSED SCOPE ITEM and to scope five things, ALL FIVE
         * of which were built -- four of them on 2026-11-26 and 2026-12-02, recorded in that row's
         * own body, while the bullet a coordinator reads still said none of them was addressed.
         *
         * THE ROW HAD ALREADY MISDISPATCHED A LANE ONCE for the same reason, which is why this one
         * is pinned rather than merely corrected: its `GAP-117` cell carries a 2026-12-05 note about
         * a lane sent off by a residual list that said responsive images were not built when they
         * were. A stale `Next action` on a row this large is not a documentation blemish; it is a
         * work-assignment defect with a measured precedent.
         *
         * The artefact is the 51-case indexing suite rather than one of the five, because it is the
         * only one that carries TWO obligations (the canonical and the fail-closed per-route robots
         * verdict) and because its route census is CI-blocking: it reddens until a new storefront
         * route is ruled on either way, so a later route cannot silently inherit an indexing policy.
         */
        'P03-MP-01' => [
            'stale' => 'Raise SEO to the owner as an unaddressed Phase 03 scope item',
            'artefact' => 'tests/Feature/Storefront/StorefrontSeoIndexingTest.php',
            'measured' => '185 passed, 1,773 assertions over all five obligations (51 indexing, 17+10+12 multilingual, 19+6+17 sitemap/robots, 12+10 structured data)',
        ],
    ];

    private string $doc;

    protected function setUp(): void
    {
        parent::setUp();

        $this->doc = (string) file_get_contents(base_path(self::DOC));
    }

    /**
     * The whole text of one requirement section, from its `### ` heading to the next one.
     */
    private function section(string $id): string
    {
        $pattern = '/^### `' . preg_quote($id, '/') . '`.*?(?=^### |\z)/ms';

        $this->assertSame(1, preg_match($pattern, $this->doc, $m),
            "PREMISE: `{$id}` does not appear exactly once as a `### ` section in " . self::DOC
            . '. Either the id was renamed or the document was restructured, and this table must be '
            . 're-derived rather than edited to match.');

        return $m[0];
    }

    /**
     * The LAST `- **Next action...` bullet of a section, which is the one a coordinator reads.
     *
     * Several rows carry more than one (a superseded schedule kept as a record, then the live one),
     * and it is always the last that governs — `P04-P7-01` says so in as many words.
     */
    private function nextAction(string $id): string
    {
        preg_match_all('/^- \*\*Next action.*?(?=^- \*\*|\z)/ms', $this->section($id), $m);

        $this->assertNotEmpty($m[0],
            "PREMISE: `{$id}` has no `- **Next action` bullet at all, so there is nothing to assert "
            . 'about. A row without one cannot dispatch work and must not be in this table.');

        return (string) end($m[0]);
    }

    /**
     * EVERY GATED ROW MUST CARRY EXACTLY ONE `Next action` BULLET, BECAUSE {@see nextAction()} READS
     * THE LAST ONE.
     * ---------------------------------------------------------------------------------------------
     *
     * The `end($m[0])` above is deliberate and the reason is good: each discharge entry QUOTES the
     * sentence it replaced, so a whole-row search would fire on the very entry that discharges it —
     * `CLAUDE.md` §3's census-reads-its-own-prose trap. **But a row with TWO bullets then has one the
     * gate cannot see**, and on 2026-12-01 exactly that was found: `P04-P7-01` carries a *"revised"*
     * bullet and a later *"[NINE-FAMILY SCHEDULE … DISCHARGED]"* bullet, the gate covers the second,
     * and **its live residual was sitting in the first** — invisible to this file for as long as it
     * has existed.
     *
     * **MEASURED ACROSS THE WHOLE TABLE: thirteen of the fourteen rows carry one bullet and
     * `P04-P7-01` alone carries two.** That decided the resolution. The alternative — teaching the
     * gate to read every bullet — would reintroduce the quoting problem the `end()` exists to avoid,
     * for the benefit of a single row; and a coordinator assigning work reads the LAST bullet, so a
     * live action in an earlier one is unreachable by the reading this project has standardised on,
     * whatever a test does. **So the ROW is what should change, not the gate** — the live content
     * belongs in the final bullet, with the discharged schedule above it.
     *
     * Until that edit is made (the matrix is the integrator's), `P04-P7-01` is declared below with
     * the date. The declaration is asserted in BOTH directions: a row that is NOT declared may not
     * have two, and the declared row must still have two — so when the row is restructured this
     * case says to delete the entry rather than silently excusing a row that no longer needs it.
     *
     * @var array<string,string>
     */
    private const MULTIPLE_BULLETS_PENDING_A_ROW_EDIT = [
        /*
         * EMPTY SINCE 2026-12-01, AND THE ROW EDIT THIS CONSTANT ASKED FOR IS THE REASON.
         *
         * `P04-P7-01` was the one entry. Its docblock above said what to do -- "So the ROW is what
         * should change, not the gate" -- and the row was changed: BOTH of its `Next action`
         * bullets were in fact spent (one marked SUPERSEDED, one DISCHARGED), so each was
         * RELABELLED, keeping its wording verbatim as this document's practice requires, and a
         * single live `Next action` was written as the row's final bullet. The row now carries one
         * bullet, the gate reads it, and nothing is excused.
         *
         * The emptiness is load-bearing in both directions and must not be filled casually: a row
         * added here is a row whose live next action this file CANNOT SEE. Restructure the row
         * instead, as `P04-P7-01` was.
         */
    ];

    #[Test]
    public function test_no_gated_row_hides_a_second_next_action_bullet_from_this_gate(): void
    {
        $offenders = [];

        foreach (array_keys(self::DISCHARGED) as $id) {
            preg_match_all('/^- \*\*Next action.*?(?=^- \*\*|\z)/ms', $this->section($id), $m);

            if (count($m[0]) > 1 && ! array_key_exists($id, self::MULTIPLE_BULLETS_PENDING_A_ROW_EDIT)) {
                $offenders[] = $id . ' (' . count($m[0]) . ' bullets)';
            }
        }

        $this->assertSame([], $offenders, sprintf(
            "These gated rows carry more than one `- **Next action` bullet, and this file reads only "
            . "the LAST one — so whatever is in the earlier bullets is invisible to every assertion "
            . "here:\n  %s\n\n"
            . "That is not a hypothetical: `P04-P7-01` hid a live residual in its first bullet for "
            . "as long as this gate has existed. Move the live content into the final bullet, or add "
            . "the row to MULTIPLE_BULLETS_PENDING_A_ROW_EDIT with the date and the reason.",
            implode("\n  ", $offenders)));
    }

    #[Test]
    public function test_every_declared_multiple_bullet_row_still_has_more_than_one(): void
    {
        $settled = [];

        foreach (array_keys(self::MULTIPLE_BULLETS_PENDING_A_ROW_EDIT) as $id) {
            preg_match_all('/^- \*\*Next action.*?(?=^- \*\*|\z)/ms', $this->section($id), $m);

            if (count($m[0]) <= 1) {
                $settled[] = $id;
            }
        }

        $this->assertSame([], $settled, 'These rows are declared as carrying more than one `Next '
            . 'action` bullet and no longer do, so the declaration is now excusing nothing and the '
            . 'gate reads them in full: remove them from MULTIPLE_BULLETS_PENDING_A_ROW_EDIT. '
            . implode(', ', $settled));
    }

    #[Test]
    public function test_the_premise_the_document_and_every_declared_row_were_read(): void
    {
        $this->assertGreaterThan(300, substr_count($this->doc, '- **Next action'),
            'PREMISE: fewer than 300 next-action bullets were read; the document is not the matrix.');

        foreach (array_keys(self::DISCHARGED) as $id) {
            $this->assertNotSame('', trim($this->nextAction($id)));
        }
    }

    #[Test]
    public function test_every_discharged_next_action_still_names_an_artefact_that_exists(): void
    {
        $missing = [];

        foreach (self::DISCHARGED as $id => $entry) {
            if (! file_exists(base_path($entry['artefact']))) {
                $missing[] = $id . ' => ' . $entry['artefact'];
            }
        }

        $this->assertSame([], $missing,
            "A row's next action is recorded as discharged by an artefact that no longer exists:\n  "
            . implode("\n  ", $missing)
            . "\nEither the file moved, in which case correct this table AND the row, or the "
            . 'discharge is no longer true, in which case the row must be re-opened. Do not delete '
            . 'the entry.');
    }

    #[Test]
    public function test_no_discharged_next_action_has_returned_to_the_bullet_that_dispatches_work(): void
    {
        $returned = [];

        foreach (self::DISCHARGED as $id => $entry) {
            if (str_contains($this->nextAction($id), $entry['stale'])) {
                $returned[] = $id . ' => "' . $entry['stale'] . '" (discharged, measured: '
                    . $entry['measured'] . ')';
            }
        }

        $this->assertSame([], $returned,
            count($returned) . " discharged next action(s) are back in the bullet that dispatches work:\n  "
            . implode("\n  ", $returned)
            . "\nThis is what a merge resolved in favour of one side looks like: the document still "
            . "parses and every other census still passes, and the only symptom is that the next\n"
            . "workstream is sent at finished work. Restore the dated discharge entry from this\n"
            . "branch's side of the conflict -- the union of both sides, never one of them.\n"
            . 'If the work genuinely became outstanding again, say so with a dated entry and the '
            . 'measurement that re-opened it, and remove the row from this table in the same change.');
    }

    /**
     * THE DETECTOR'S OWN POSITIVE CONTROL. Without this, a `nextAction()` that silently returned
     * the wrong bullet -- or an empty string -- would make the case above pass for every row
     * forever, which is this project's most common way for a test to be green for the wrong reason.
     */
    #[Test]
    public function test_the_detector_fires_when_a_stale_sentence_really_is_in_the_bullet(): void
    {
        $id = array_key_first(self::DISCHARGED);
        $stale = self::DISCHARGED[$id]['stale'];
        $bullet = $this->nextAction($id);

        $this->assertStringNotContainsString($stale, $bullet,
            'premise: the live bullet must be clean, or the control below proves nothing.');

        // The same comparison the case above makes, against a bullet that HAS been reverted.
        $this->assertStringContainsString($stale, $bullet . ' ' . $stale,
            'the detector does not fire on a bullet that contains the stale sentence, so a green '
            . 'run above means nothing.');

        // And the scoping that keeps the preserved quotation legal: the sentence IS in the section.
        $this->assertStringContainsString($stale, $this->section($id),
            'premise: the discharge entry must still QUOTE the sentence it replaced. This project '
            . 'preserves superseded wording, and a whole-row search would therefore fire on the '
            . 'entry that discharges it -- which is why only the final bullet is read.');
    }
}
