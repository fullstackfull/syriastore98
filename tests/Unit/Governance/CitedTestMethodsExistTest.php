<?php

namespace Tests\Unit\Governance;

use ReflectionClass;
use Tests\TestCase;

/**
 * A CITED TEST METHOD EXISTS — THE SHAPE `CitedMethodsExistTest` CANNOT SEE.
 * =================================================================================================
 *
 * `CitedMethodsExistTest` requires PARENTHESES: `self::CITATION` ends in `\(\)`. That is not a
 * detail, it is what makes that census safe — without it `Cart::where` (a live Eloquent call),
 * `Order::class` (a language construct) and `MetricCaveat::FLOAT_PRECISION` all become "citations",
 * and a naive relaxation reports **8,797 findings, almost every one real code**. Measured.
 *
 * BUT THE WAY THIS PROJECT CITES A TEST IS WITHOUT PARENTHESES. Measured over the same corpus:
 * **548 `<Class>::<test_name>` citations, of which 534 carry no `()`**. So the commonest citation shape in
 * the repository was invisible to the gate whose whole purpose is "every cited method exists".
 *
 * WHAT THAT HID, AND WHY IT IS THE WORST KIND OF STALE CITATION. A requirement row named a test
 * `test_the_durable_reference_exists_and_is_wired_into_no_order_writer_yet` on the class
 * `GatewayReplayGuardCensusTest` — written here apart from its class, because that method does not
 * exist and this file refuses such a name in the citation shape, which is the disposition it
 * prescribes below. It had been RENAMED when the behaviour changed: the live case is
 * `test_the_durable_reference_is_wired_into_the_gateway_return_claim`, and it passes with 61
 * assertions. So the citation did not merely rot — it asserted the OPPOSITE of what the shipped
 * code does, in a requirement row, with a required CI gate standing over it that could not see it.
 * Found by a reviewer, not by a test.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY `test_` IS THE RIGHT NARROWING, rather than dropping `()` in general
 * -------------------------------------------------------------------------------------------------
 * A method name beginning `test_` is never a static call in this codebase: PHPUnit invokes test
 * methods by reflection and nothing invokes one as a static method. So the whole false-positive
 * population that forces the parentheses rule — model `__callStatic`, `::class`, constants — cannot
 * occur in this shape. The safe set is enumerated rather than the dangerous one, which is CLAUDE.md
 * §3's rule: a `test_`-prefixed name after `::` is a citation **by default**, and the exemptions
 * below are named one by one with a reason.
 *
 * -------------------------------------------------------------------------------------------------
 * THE TWO WAYS THIS CENSUS WOULD HAVE LIED, BOTH MEASURED AND BOTH HANDLED
 * -------------------------------------------------------------------------------------------------
 *
 * **1. A LINE-WRAPPED CITATION IS NOT A WRONG ONE.** Test names here are long, so a docblock wraps
 * them: a line ending in `...Test`, then `::`, then a name cut off at `_expiring_`, with
 * `today_still_counts` on the next line. A per-line regex sees the truncation and reports it. The first version of this census did
 * exactly that and reported **73 findings where there are 30** — 43 false, every one a wrap. So a
 * match that runs to the end of its line, or whose name ends in `_` (no test method does), is read
 * as a PREFIX and is satisfied by any method of the class that starts with it. A match followed by
 * more text on the same line is COMPLETE and must match exactly.
 *
 * **2. AN UNRESOLVABLE CITATION MUST REPORT, NOT SKIP** — the defect this file exists to answer, so
 * it would be absurd to reproduce it. A `<Class>::<test_name>` whose class nothing declares is a FINDING,
 * because unlike `DB::table()` there is no third-party explanation for it. The exemptions are the
 * synthetic class names a harness builds its own fixtures from, each named below.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS FILE DOES NOT CLAIM
 * -------------------------------------------------------------------------------------------------
 * It does not check that the cited test is the RIGHT test for the sentence — no census can. It does
 * not check line numbers. It says only: the test named exists, under that name, today.
 */
final class CitedTestMethodsExistTest extends TestCase
{
    /**
     * `<Class>::<test_name>`, parentheses optional.
     *
     * The negative lookbehind is `CitedMethodsExistTest::CITATION`'s, for the same reasons: a
     * preceding `\`, word character, `$`, `>` or `-` means this is the tail of something else.
     */
    private const CITATION = '/(?<![\\\\\w$>-])((?:[A-Z][A-Za-z0-9_]*\\\\)*[A-Z][A-Za-z0-9_]*)::(test_[A-Za-z0-9_]*)/';

    /** The same first-party roots whose comments and strings carry citations. */
    private const CORPUS_DIRS = ['app', 'tests', 'routes', 'database', 'config'];

    /**
     * THE DOCUMENTARY CORPUS IS THE WHOLE OF `docs/`, READ RECURSIVELY — AND IT WAS NOT.
     * =============================================================================================
     *
     * This was `glob()`ed as a single pattern naming one directory level. **`glob()` is not
     * recursive.** Measured 2026-12-02: that pattern matched **10** files against **505** Markdown
     * files under `docs/`, so the gate whose entire purpose is "every cited test method exists" read
     * **2.0 %** of its own subject and reported clean. Every document under `phase-1`, `phase-2`,
     * `phase-2.5`, `phase-4`, `phase-5`, `phase-6`, `lynomia-integration`, `security`, `discovery`,
     * `design-system`, `integrations` and `finance` was invisible to it.
     *
     * WHAT THAT HID: **60 findings in 24 documents**, of which **14 were sentences asserting the
     * OPPOSITE of what the code does** — the exact defect class this file was written for, including
     * a money path (`GAP-138` / `P5-FIN-6`) recorded as "NOT started" against a shipped branch.
     *
     * AND THE PROOF THAT A DECLARED ENTRY IS NOT COVERAGE OF A CLAIM: **two** of the sentences in
     * `DECLARED_STALE` below had a SECOND site in the invisible 98 %. The gate stood over a named,
     * understood, owner-assigned defect at that second site the whole time. An exemption is keyed to
     * one spelling of one line, never to the claim — which is why widening this corpus was paired
     * with repairing what it then saw, and why NOT ONE entry was added to `DECLARED_STALE` to do it.
     *
     * The triage of all 60 is `docs/development/evidence/cited-test-method-corpus-triage-2026-12-02.md`.
     */
    private const CORPUS_DOCS = 'docs';

    /** The documentary corpus's file extension, so the walk below states what it collects. */
    private const CORPUS_DOC_EXTENSION = 'md';

    /** Where a class, trait, interface or enum may be declared. */
    private const DECLARATION_DIRS = ['app', 'tests', 'database'];

    /**
     * INVENTED CLASS NAMES THAT ARE FIXTURE DATA, declared PER FILE AND PER NAME.
     * =============================================================================================
     *
     * THE FIRST DESIGN EXEMPTED THE WHOLE FILE AND HID A REAL FINDING, measured on this census's
     * own second run: `tests/Unit/Ci/KnownTestOutcomesCheckerTest.php` invents class names to feed
     * the known-outcome checker it tests, and skipping the file also skipped the one citation in it
     * that names a REAL class and a RETIRED test. A whole-file exemption is "an exemption so broad
     * it excuses every case" — the fourth way CLAUDE.md says a test cannot fail.
     *
     * So the exemption is the NAME, inside the FILE that invents it. A name invented here excuses
     * nothing anywhere else, and every other citation in the same file is still checked.
     *
     * @var array<string, list<string>>
     */
    private const FIXTURE_CLASS_NAMES = [
        'tests/Unit/Ci/KnownTestOutcomesCheckerTest.php' => [
            /* JUnit and TeamCity documents built from invented names, so that the checker under
               test is driven on data rather than on this repository's real suite. */
            'A', 'B', 'C', 'E', 'S', 'T', 'Z', 'DeeperTest', 'DenialTest',
        ],
    ];

    /**
     * STALE CITATIONS THIS CENSUS FOUND ON ITS FIRST RUN THAT ARE NOT MINE TO CORRECT, declared one
     * by one with what is wrong — AND ASSERTED IN BOTH DIRECTIONS.
     * =============================================================================================
     *
     * THIRTEEN of the 22 findings were name-only, with the sentence's meaning untouched, and were
     * corrected in the same change as this file. These are different in kind: the citation is a
     * SYMPTOM of a claim that has gone stale, so correcting the name alone would leave a right name
     * beside a wrong sentence — CLAUDE.md's worst case (*"it sends a reader to the wrong place to
     * verify a correct statement and they conclude the statement is wrong"*), inverted.
     *
     * Three of them assert the OPPOSITE of what the code now does, which is the same defect class
     * as the citation that prompted this file. That is a finding for the row's owner, not a rename.
     *
     * **THE CLASS AND THE METHOD ARE SEPARATE FIELDS, AND THAT IS NOT STYLE.** Writing them joined
     * put nine citations of non-existent tests into this very file, and this very census reported
     * every one of them — the census trap CLAUDE.md records eight times, reproduced by the
     * declaration ABOUT the thing being measured. `CitedMethodsExistTest` already solved it the
     * same way: build the shape at run time, never write it down. So the key is assembled in
     * `declaredStaleKeys()` and nothing here is in the citation shape.
     *
     * **THIS IS NOT A PARKING SPACE.** CLAUDE.md is explicit that an empty accepted-failure set is
     * not a licence to park the next red test. The set is asserted in BOTH directions: a tenth
     * stale citation fails this gate, and a declared entry whose citation has been CORRECTED also
     * fails it, because the entry must then be deleted.
     *
     * @var list<array{file: string, class: string, method: string, why: string}>
     */
    private const DECLARED_STALE = [
        /*
         * DELETED AT INTEGRATION, 2026-12-01 -- the entry this file was WRITTEN FOR, discharged by
         * the money lane's correction to `P01-D2` and by this gate's own prescribed remedy.
         *
         * It named the class `GatewayReplayGuardCensusTest` and, separately, a method called
         * `test_the_durable_reference_exists_and_is_wired_into_no_order_writer_yet` -- which never
         * existed, and which asserted the OPPOSITE of what the code now does. The two are written
         * apart here ON PURPOSE: joined by `::` this sentence would itself be a citation, and the
         * sibling gate would report it. I wrote it joined on the first attempt and that gate caught
         * me, which is the cheapest possible demonstration that it works. The row
         * no longer carries it in citation shape: it names the class and the method SEPARATELY and
         * says the method does not exist, which is exactly the second remedy this gate's own
         * failure message offers ("keep the sentence and take it out of the citation shape"). So the
         * detector correctly no longer sees a citation there, the entry became a declaration of
         * something that is no longer true, and the both-directions assertion above required it to
         * be DELETED rather than left as a parking space. That is this comment.
         *
         * The lesson is worth more than the row: the first citation this gate ever caught was
         * discharged by REWORDING rather than by renaming, because the sentence was about a method's
         * ABSENCE and a citation cannot say that. Eight sites in this corpus already read that way.
         */
        /*
         * DELETED 2026-12-17, by the integrator who amended `GAP-265`. The entry read "SENSE
         * INVERTED" and named the class `CustomerJourneyTest` and, separately, a premise about the
         * admin layout name being shadowed by the stylique theme -- a method that was renamed on
         * 2026-11-26 by `ec7fc5d12`, which also INVERTED its sense. The live case asserts the
         * closure and is named for no longer being shadowed.
         *
         * The deletion is this gate's own prescribed remedy, taken in the same change as the
         * correction: the register row was rewritten to record the closure, so the citation left
         * the corpus and the declaration ABOUT that citation stopped being true. The both-directions
         * assertion below then required it to go, and said so in a red run before this comment
         * existed -- which is the cheapest demonstration that the second direction works. It is the
         * THIRD entry discharged this way, and all three were discharged by correcting the cited
         * document rather than by renaming anything here.
         *
         * Worth carrying: the entry's `why` was a useful finding and not merely a stale key. It
         * said the row "may no longer be OPEN", eleven days before anyone acted on it, and it was
         * right -- the row had been stale for twenty-one days. A declaration that records WHY a
         * citation is stale can outlive the citation as a lead; this one dispatched the amendment
         * that deleted it.
         */
        [
            'file' => 'docs/development/MASTER-PLAN-GAP-REGISTER.md',
            'class' => 'MerchantJourneyTest',
            'method' => 'test_control_the_plan_seat_cascade_can_deactivate_the_subject_itself',
            'why' => 'SENSE INVERTED by owner decision I17 — the live case is named '
                . '`..._does_not_deactivate_the_subject_itself`. GAP-324 quotes the old test\'s own '
                . 'instruction to delete itself on the fix, so the row needs re-reading rather than '
                . 'renaming.',
        ],
        [
            'file' => 'docs/development/MASTER-PLAN-GAP-REGISTER.md',
            'class' => 'AddonMigrationStrandingTest',
            'method' => 'test_the_profile_page_failure_is_not_this_bug',
            'why' => 'TEST RETIRED, and GAP-216\'s own prose says so in the same cell ("retired, '
                . 'with the manifest entry deleted"). A sentence about a retired test belongs '
                . 'outside the citation shape; rewriting the cell is the register owner\'s.',
        ],
        /*
         * DELETED 2026-12-13, by the lane that reconciled `P01-DEFECT-PROFILE`. The entry read
         * "TEST RETIRED -- the same sentence, in the matrix", and the remedy its sibling entry
         * prescribes was applied to the row rather than to this table: the `Evidence` bullet now
         * names the class and the method APART, so the detector correctly no longer sees a citation
         * there and the both-directions assertion below REQUIRED this entry to go.
         *
         * Worth knowing before repeating it: striking the sentence through was NOT enough. A class
         * name, two colons and a `test_` name still match CITATION inside `~~ ~~` -- strikethrough
         * is a reader's convention and this census reads bytes -- so the first attempt left the gate
         * passing for the wrong reason and nothing moved. Splitting class from method is what
         * discharges it, which is the same conclusion the sibling entry reached for a different file.
         *
         * AND THIS COMMENT COULD NOT SAY THAT THE OBVIOUS WAY. The first draft wrote the shape out
         * as an example, inside backticks and inside a struck span, and the gate reported it as a
         * citation naming a class that does not exist -- so EXPLAINING the citation shape writes a
         * citation, and a census over its own source cannot tell the explanation from the thing.
         * The fourth instance of that trap in one task, and the one closest to home.
         *
         * The sentence itself is still in the row, verbatim and struck, because that row's own
         * blockquote keeps what was true when it was written. Only the citation SHAPE was wrong.
         */
        [
            'file' => 'tests/Unit/Ci/KnownTestOutcomesCheckerTest.php',
            'class' => 'AddonMigrationStrandingTest',
            'method' => 'test_the_profile_page_failure_is_not_this_bug',
            'why' => 'TEST RETIRED — the same sentence again, in a comment explaining why a '
                . 'manifest entry was deleted. The sentence is historically true; the citation '
                . 'shape is what is wrong.',
        ],
        [
            'file' => 'docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md',
            'class' => 'CodStateMachineTest',
            'method' => 'test_gate_f_cannot_be_released_while_marked_delivered_is_the_settlement_trigger',
            'why' => 'NO SUCH TEST, and which of two real ones is meant is a judgement about the '
                . 'sentence: the class carries `test_the_delivered_trigger_is_withdrawn_and_says_so` '
                . 'and `test_the_delivered_trigger_has_not_been_reinstated_anywhere`. P01-D3\'s '
                . 'owner; guessing would be the wrong kind of fix, because a wrong citation reads '
                . 'as verified.',
        ],

        /*
         * FROZEN HANDOVER TRANSCRIPT TAILS, preserved 2026-12-06 at the account transfer. Each file
         * under docs/development/handover/lane-reports-2026-12-06/ opens with its own heading --
         * "final transcript tail (preserved 2026-12-06) ... It is model output and carries NO
         * AUTHORITY; read it as evidence of what the lane measured and what it still owed." These
         * citations are a lane agent's MID-WORK names for tests it proposed. The CLASS exists on the
         * merged tree in every case (the lane WAS integrated), but under a different final method
         * name, so the transcript's name does not resolve -- the "renamed / proposed" case this
         * gate's own message names. They are PARKED rather than corrected for the one reason the
         * other entries do not share: a preserved transcript is EVIDENCE, and editing it to rename a
         * method would falsify the record of what the lane actually said at the time. Keyed, so if a
         * future change edits or removes the transcript the both-directions assertion reddens and the
         * entry must go with it. The corpus is NOT narrowed (CLAUDE.md §3 forbids it); the citation
         * is annotated here, in the test, exactly as this gate's second remedy prescribes.
         */
        [
            'file' => 'docs/development/handover/lane-reports-2026-12-06/a1d020f85b088337f.md',
            'class' => 'SupportAccessElevationCeilingTest',
            'method' => 'test_the_emergency_block_declares_no_elevated_permission_set',
            'why' => 'FROZEN TRANSCRIPT TAIL (support-access lane). The class exists on the merged '
                . 'tree; its final method name differs from this mid-work one. Evidence, not a doc.',
        ],
        [
            'file' => 'docs/development/handover/lane-reports-2026-12-06/a3a67f9d3d9485113.md',
            'class' => 'GatewayRefundRailTest',
            'method' => 'test_premise_authorizenet_holds_its_transaction_id_and_drops_it',
            'why' => 'FROZEN TRANSCRIPT TAIL (gateway refund-rail lane). The class exists; its final '
                . 'method name differs from this mid-work one. Evidence, not a doc.',
        ],
        [
            'file' => 'docs/development/handover/lane-reports-2026-12-06/ae2eeef425407032f.md',
            'class' => 'InventoryQuantitySourceAndWarehouseTest',
            'method' => 'test_the_schema_knows_nothing_of_reservations_or_shipments',
            'why' => 'FROZEN TRANSCRIPT TAIL (inventory/ship-COD lane). The class exists; its final '
                . 'method name differs from this mid-work one. Evidence, not a doc.',
        ],
        [
            'file' => 'docs/development/handover/lane-reports-2026-12-06/ae2eeef425407032f.md',
            'class' => 'ShipCod04DFamilyCensusTest',
            'method' => 'test_bullets_3_and_4_no_shipment_entity_exists_in_the_whole_schema',
            'why' => 'FROZEN TRANSCRIPT TAIL (inventory/ship-COD lane). The class exists; its final '
                . 'method name differs from this mid-work one. Evidence, not a doc.',
        ],
        [
            'file' => 'docs/development/handover/lane-reports-2026-12-06/a31935c718acfad11.md',
            'class' => 'StockHoldLedgerTest',
            'method' => 'test_a_hold_changes_neither_the_page_nor_the_gate_when_the_store_says_they_do_not_bind',
            'why' => 'FROZEN TRANSCRIPT TAIL (stock-holds lane). The class exists; its final method '
                . 'names differ from these mid-work ones. Evidence, not a doc.',
        ],
        [
            'file' => 'docs/development/handover/lane-reports-2026-12-06/a31935c718acfad11.md',
            'class' => 'StockHoldLedgerTest',
            'method' => 'test_a_binding_hold_refuses_the_sale_and_the_page_agrees',
            'why' => 'FROZEN TRANSCRIPT TAIL (stock-holds lane). The class exists; its final method '
                . 'names differ from these mid-work ones. Evidence, not a doc.',
        ],
    ];

    /**
     * A FLOOR, not an exact count, so honest work does not redden the gate — but high enough that a
     * corpus or universe collapse cannot hide behind it.
     *
     * **IT WAS 420 AGAINST A CORPUS THAT READ 2 % OF THE DOCUMENTS, AND THAT IS THE SECOND HALF OF
     * THE DEFECT.** A floor is only a collapse detector relative to what the corpus should hold:
     * 420 was 77 % of the 548 then measured, but after the recursive corpus landed it is 39 % of
     * the real figure — low enough that the documentary half could fall back to TEN files and this
     * premise would still pass. Re-measured 2026-12-02 on the recursive corpus: **1,070 citations
     * over 3,266 corpus files (2,760 PHP + 506 Markdown).** The floors below keep the original
     * ratios against those figures, so a collapse in either half still reddens this file.
     */
    private const MIN_CITATIONS_CHECKED = 820;

    /** The same ratio, for the file count. Measured 3,266; a collapse must not hide behind it. */
    private const MIN_CORPUS_FILES = 2600;

    /**
     * THE DEFECT'S OWN SIGNATURE, and the one assertion a non-recursive corpus cannot satisfy.
     *
     * A Markdown document inside a SUBDIRECTORY of `docs/` — `docs/<area>/<file>` and deeper — is
     * reachable only by a recursive walk. The one-level pattern this file used to carry produces
     * **ZERO** of them. Measured 2026-12-02: **501** of the 506, and 412 of those are deeper still.
     * So this is not a restatement of the count above; it is the SHAPE, which is what rotted, and
     * the floor is deliberately well under 501 so that moving documents about cannot redden it.
     */
    private const MIN_NESTED_CORPUS_DOCS = 300;

    /** @var array<string, string>|null */
    private static ?array $declared = null;

    // =============================================================================================

    /**
     * THE PREMISE. A census that read nothing passes, so the figure is asserted before the verdict.
     */
    public function test_the_premise_that_the_corpus_and_the_universe_were_actually_read(): void
    {
        $census = $this->census();

        $this->assertGreaterThanOrEqual(self::MIN_CORPUS_FILES, $census['files'],
            'the corpus collapsed to ' . $census['files'] . ' files, against a floor of '
            . self::MIN_CORPUS_FILES . '; this census would pass having read almost nothing');

        $this->assertGreaterThanOrEqual(self::MIN_CITATIONS_CHECKED, $census['checked'],
            'only ' . $census['checked'] . ' cited test methods were checked, against a floor '
            . 'of ' . self::MIN_CITATIONS_CHECKED . '. Either the corpus shrank or the citation '
            . 'pattern stopped matching the way this project writes them — and a census that '
            . 'matches nothing is green for the wrong reason');

        $this->assertGreaterThanOrEqual(2000, count($this->declaredFirstParty()),
            'the class universe collapsed; every citation would then read as unresolvable');
    }

    /**
     * THE DOCUMENTARY CORPUS IS READ RECURSIVELY — the premise that the 2026-12-02 defect cannot
     * come back quietly.
     *
     * The count floors above are collapse detectors; this one is keyed on the SHAPE, because the
     * shape is what was wrong. A one-level pattern over `docs` can match any number of files and
     * still match **none** that live in a subdirectory of it, which is where every phase, security
     * and discovery document is. So the assertion is on nesting depth, not on volume: it fails for
     * a non-recursive corpus however large that corpus happens to be.
     */
    public function test_the_premise_that_the_documentary_corpus_is_read_recursively(): void
    {
        $docs = array_values(array_filter(
            $this->corpusFiles(),
            fn (string $path): bool => str_ends_with($path, '.' . self::CORPUS_DOC_EXTENSION)
        ));

        $nested = array_values(array_filter($docs, function (string $path): bool {
            $relative = str_replace(base_path() . DIRECTORY_SEPARATOR, '', $path);

            return substr_count(str_replace(DIRECTORY_SEPARATOR, '/', $relative), '/') >= 2;
        }));

        $this->assertGreaterThanOrEqual(450, count($docs),
            'the documentary corpus holds ' . count($docs) . ' files; it held 10 until 2026-12-02 '
            . 'because the pattern was not recursive, and 505 were reachable');

        $this->assertGreaterThanOrEqual(
            self::MIN_NESTED_CORPUS_DOCS,
            count($nested),
            'only ' . count($nested) . ' documentary corpus files lie in a SUBDIRECTORY of '
            . self::CORPUS_DOCS . '/, against a floor of ' . self::MIN_NESTED_CORPUS_DOCS
            . '. A one-level pattern produces zero of these, and that is exactly how this gate came '
            . 'to read 2% of its own subject while reporting clean: every phase, security and '
            . 'discovery document was invisible to it, hiding 60 findings of which 14 asserted the '
            . 'OPPOSITE of the code. Do not narrow this corpus; widen the repairs instead.'
        );
    }

    /**
     * THE PREMISE OF THE PREMISE: this file is inside its own corpus, so a bad citation written here
     * fails here. `CitedMethodsExistTest` carries the same assertion for the same reason.
     */
    public function test_the_premise_that_this_file_is_itself_inside_the_corpus(): void
    {
        $mine = str_replace(base_path() . DIRECTORY_SEPARATOR, '', __FILE__);

        $this->assertContains(
            $mine,
            array_map(
                fn (string $p): string => str_replace(base_path() . DIRECTORY_SEPARATOR, '', $p),
                $this->corpusFiles()
            ),
            'this census does not read itself, so a wrong citation in its own docblock would pass'
        );
    }

    /**
     * THE DETECTOR FIRES, AND NOT ON A GOOD CITATION — both directions, built at RUN TIME from
     * fragments so that neither string is written down anywhere this census reads.
     */
    public function test_the_detector_fires_on_an_absent_test_and_not_on_a_present_one(): void
    {
        $class = self::class;
        $separator = '::';
        $present = 'test_' . 'the_detector_fires_on_an_absent_test_and_not_on_a_present_one';
        $absent = 'test_' . 'a_method_this_class_most_certainly_does_not_have';

        $this->assertSame(
            [],
            $this->findingsIn('A line citing ' . $class . $separator . $present . ' and more text.'),
            'the detector reported a citation of a test method that DOES exist'
        );

        $found = $this->findingsIn('A line citing ' . $class . $separator . $absent . ' and more text.');

        $this->assertCount(1, $found,
            'the detector did not notice a citation of a test method that does not exist, so the '
            . 'verdict below would be green whatever the corpus says');
        $this->assertStringContainsString($absent, $found[0]);
    }

    /**
     * AND A LINE-WRAPPED CITATION IS SATISFIED BY A PREFIX. This is the rule that took the first
     * version's 73 findings down to 30, so it is asserted rather than trusted — and asserted in
     * both directions, because a prefix rule that accepted everything would be worse than none.
     */
    public function test_a_wrapped_citation_is_read_as_a_prefix_and_a_wrong_prefix_still_fails(): void
    {
        $class = self::class;
        $separator = '::';
        $truncated = 'test_' . 'a_wrapped_citation_is_read_as';
        $nonsense = 'test_' . 'a_wrapped_citation_that_names_nothing';

        /* Running to the end of the line, so a prefix. */
        $this->assertSame([], $this->findingsIn('cites ' . $class . $separator . $truncated),
            'a citation truncated by a line break was reported as absent');

        /* The SAME text with more after it is complete, and must match exactly. */
        $this->assertCount(1, $this->findingsIn('cites ' . $class . $separator . $truncated . ' here.'),
            'a COMPLETE citation of a name no test carries was accepted as a prefix, which would '
            . 'make every truncated-looking citation unfalsifiable');

        $this->assertCount(1, $this->findingsIn('cites ' . $class . $separator . $nonsense),
            'a prefix that matches no test method at all was accepted');
    }

    /** AN UNRESOLVABLE CITATION REPORTS. The whole point: a skip is indistinguishable from no check. */
    public function test_an_unresolvable_class_is_a_finding_and_not_a_silent_skip(): void
    {
        $name = 'Nonexistent' . 'CensusClassForThisAssertion';
        $found = $this->findingsIn('cites ' . $name . '::test_' . 'anything at all.');

        $this->assertCount(1, $found,
            'a citation naming a class nothing declares was SKIPPED. That is the defect this file '
            . 'exists to answer: `CitedMethodsExistTest` skipped every test-class citation for '
            . 'exactly this reason, and a silent skip cannot be told from a passing check');
        $this->assertStringContainsString('nothing declares', $found[0]);
    }

    /**
     * THE DECLARED SET IS ASSERTED IN BOTH DIRECTIONS, which is what keeps it from becoming a
     * parking space: an entry whose citation has been CORRECTED must be deleted, or this fails.
     */
    public function test_every_declared_stale_citation_is_still_there_and_still_stale(): void
    {
        $seen = $this->census()['declared'];
        $keys = $this->declaredStaleKeys();

        $this->assertNotEmpty($keys, 'the declared set is empty, so this assertion checks nothing');

        foreach (array_keys($keys) as $key) {
            $this->assertContains($key, $seen,
                'the declared stale citation `' . $key . '` is no longer in the corpus. If it was '
                . 'CORRECTED, delete its entry from DECLARED_STALE in the same change — a '
                . 'declaration nobody prunes is how an accepted-failure list turns into a parking '
                . 'space, which CLAUDE.md names outright. If the file moved, re-key it.');
        }

        $this->assertSame(
            count($keys),
            count($seen),
            'the census matched ' . count($seen) . ' declared stale citations against '
            . count($keys) . ' declarations, so a declaration is being matched by more than one '
            . 'site or one is being matched by none'
        );
    }

    /** THE VERDICT. */
    public function test_every_cited_test_method_exists_on_the_class_the_citation_names(): void
    {
        $findings = $this->census()['findings'];

        $this->assertSame(
            [],
            $findings,
            count($findings) . " citation(s) name a test method that does not exist.\n"
            . "A citation of a test is the load-bearing kind: a reader checks a claim by running the\n"
            . "test it names. One that names nothing sends them away believing the claim is unproven\n"
            . "-- and one that names a RENAMED test can assert the opposite of what the code does.\n"
            . "FIX IT ONE OF THESE TWO WAYS, never by relaxing this test:\n"
            . "  - the test was renamed: cite the real name. Grep for the BEHAVIOUR the sentence\n"
            . "    describes, not for the old name, and re-read the sentence -- a renamed test often\n"
            . "    means the behaviour changed, so the sentence may be wrong and not just the name.\n"
            . "  - the sentence is ABOUT a test that does not exist (one that was removed, or one\n"
            . "    that is proposed): say so outside the citation shape, as\n"
            . "    `CitedMethodsExistTest` prescribes for the same case.\n"
            . implode("\n", $findings)
        );
    }

    // =============================================================================================
    //  THE CENSUS
    // =============================================================================================

    /** @return array{findings: list<string>, declared: list<string>, checked: int, files: int} */
    private function census(): array
    {
        $findings = [];
        $declared = [];
        $checked = 0;
        $files = 0;

        foreach ($this->corpusFiles() as $path) {
            $files++;
            $relative = str_replace(base_path() . DIRECTORY_SEPARATOR, '', $path);
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', $relative);

            $fixtureNames = self::FIXTURE_CLASS_NAMES[$relative] ?? [];

            $source = (string) file_get_contents($path);

            foreach (explode("\n", $source) as $index => $line) {
                foreach ($this->citationsIn($line) as $citation) {
                    $cited = $citation['cited'];
                    $cut = strrpos($cited, '\\');

                    if (in_array($cut === false ? $cited : substr($cited, $cut + 1), $fixtureNames, true)) {
                        continue;
                    }

                    $checked++;
                    $verdict = $this->judge($citation);

                    if ($verdict === null) {
                        continue;
                    }

                    $key = $relative . '|' . $cited . '::' . $citation['method'];

                    if (isset($this->declaredStaleKeys()[$key])) {
                        $declared[] = $key;
                        continue;
                    }

                    $findings[] = sprintf('  %s:%d  %s', $relative, $index + 1, $verdict);
                }
            }
        }

        return [
            'findings' => $findings,
            'declared' => array_values(array_unique($declared)),
            'checked' => $checked,
            'files' => $files,
        ];
    }

    /** The findings of one synthetic line — the routine every assertion above goes through. */
    private function findingsIn(string $text): array
    {
        $out = [];

        foreach (explode("\n", $text) as $line) {
            foreach ($this->citationsIn($line) as $citation) {
                $verdict = $this->judge($citation);

                if ($verdict !== null) {
                    $out[] = $verdict;
                }
            }
        }

        return $out;
    }

    /**
     * @return list<array{cited: string, method: string, prefix: bool}>
     */
    private function citationsIn(string $line): array
    {
        if (preg_match_all(self::CITATION, $line, $hits, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) < 1) {
            return [];
        }

        $trimmed = rtrim($line, "\r \t");
        $out = [];

        foreach ($hits as $hit) {
            $end = $hit[0][1] + strlen($hit[0][0]);
            $method = $hit[2][0];

            /*
             * A PREFIX IF IT COULD HAVE BEEN CUT OFF. Two independent signals, and the second is
             * needed: a citation wrapped inside backticks has the closing backtick after it, so it
             * does not reach the end of the line, yet it is still truncated. No test method name
             * ends in an underscore, so a trailing `_` is a wrap by itself.
             */
            $out[] = [
                'cited' => $hit[1][0],
                'method' => $method,
                'prefix' => $end >= strlen($trimmed) || str_ends_with($method, '_'),
            ];
        }

        return $out;
    }

    /** The finding text, or null when the citation is satisfied. */
    private function judge(array $citation): ?string
    {
        $cited = $citation['cited'];
        $method = $citation['method'];
        $cut = strrpos($cited, '\\');
        $short = $cut === false ? $cited : substr($cited, $cut + 1);

        $class = $this->resolve($cited);

        if ($class === null) {
            return $cited . '::' . $method . '  — nothing declares a class named `' . $short
                . '` under ' . implode('/, ', self::DECLARATION_DIRS) . '/';
        }

        $methods = $this->methodsOf($class);

        $satisfied = $citation['prefix']
            ? (bool) array_filter($methods, fn (string $m): bool => str_starts_with($m, $method))
            : in_array($method, $methods, true);

        if ($satisfied) {
            return null;
        }

        return $cited . '::' . $method . '  — ' . $class . ' has no such test'
            . ($citation['prefix'] ? ' (read as a prefix, since the citation is line-wrapped)' : '');
    }

    /**
     * The declared set, keyed `file|Class::method` — ASSEMBLED HERE so the citation shape appears
     * nowhere in this file's source. See `DECLARED_STALE`'s docblock for why that matters.
     *
     * @return array<string, string>
     */
    private function declaredStaleKeys(): array
    {
        $out = [];

        foreach (self::DECLARED_STALE as $entry) {
            $out[$entry['file'] . '|' . $entry['class'] . '::' . $entry['method']] = $entry['why'];
        }

        return $out;
    }

    private function resolve(string $cited): ?string
    {
        $declared = $this->declaredFirstParty();
        $cut = strrpos($cited, '\\');

        if ($cut !== false) {
            $written = ltrim($cited, '\\');

            if (isset($declared[$written])) {
                return $this->resolvable($written) ? $written : null;
            }

            $suffix = array_values(array_filter(
                array_keys($declared),
                fn (string $candidate): bool => str_ends_with($candidate, '\\' . $written)
            ));

            return count($suffix) === 1 && $this->resolvable($suffix[0]) ? $suffix[0] : null;
        }

        $same = array_values(array_filter(
            array_keys($declared),
            fn (string $candidate): bool => substr($candidate, strrpos($candidate, '\\') + 1) === $cited
        ));

        return count($same) === 1 && $this->resolvable($same[0]) ? $same[0] : null;
    }

    private function resolvable(string $class): bool
    {
        try {
            return class_exists($class) || trait_exists($class)
                || interface_exists($class) || enum_exists($class);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** @return list<string> */
    private function methodsOf(string $class): array
    {
        try {
            return array_map(
                fn (\ReflectionMethod $m): string => $m->getName(),
                (new ReflectionClass($class))->getMethods()
            );
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** @return array<string, true> */
    private function declaredFirstParty(): array
    {
        if (self::$declared !== null) {
            return self::$declared;
        }

        $out = [];

        foreach (self::DECLARATION_DIRS as $dir) {
            foreach ($this->phpFilesIn(base_path($dir)) as $path) {
                $source = (string) file_get_contents($path);

                if (preg_match('/^namespace\s+([^;]+);/m', $source, $namespace) !== 1) {
                    continue;
                }

                $pattern = '/^\s*(?:final\s+|abstract\s+|readonly\s+)*(?:class|trait|interface|enum)\s+(\w+)/m';

                if (preg_match_all($pattern, $source, $names) < 1) {
                    continue;
                }

                foreach ($names[1] as $name) {
                    $out[trim($namespace[1]) . '\\' . $name] = true;
                }
            }
        }

        return self::$declared = $out;
    }

    /** @return list<string> */
    private function corpusFiles(): array
    {
        $out = [];

        foreach (self::CORPUS_DIRS as $dir) {
            foreach ($this->phpFilesIn(base_path($dir)) as $path) {
                $out[] = $path;
            }
        }

        foreach ($this->filesIn(base_path(self::CORPUS_DOCS), self::CORPUS_DOC_EXTENSION) as $path) {
            $out[] = $path;
        }

        return $out;
    }

    /** @return list<string> */
    private function phpFilesIn(string $dir): array
    {
        return $this->filesIn($dir, 'php');
    }

    /**
     * ONE recursive walk, used for both halves of the corpus.
     *
     * The documentary half used to be a `glob()` and the source half this iterator, which is how the
     * two drifted 50-fold apart without anybody reading the line. A second traversal is the same
     * hazard as a second figure: `CLAUDE.md` 3 records a duplicated brace walk that was wrong AND
     * passing. So there is one.
     *
     * @return list<string>
     */
    private function filesIn(string $dir, string $extension): array
    {
        if (! is_dir($dir)) {
            return [];
        }

        $out = [];

        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        ) as $file) {
            if ($file->isFile() && $file->getExtension() === $extension) {
                $out[] = $file->getPathname();
            }
        }

        return $out;
    }
}
