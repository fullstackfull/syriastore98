<?php

namespace Tests\Unit\Governance;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A ROW'S BODY MUST NOT NAME ANOTHER REQUIREMENT AS OUTSTANDING ONCE THAT REQUIREMENT HAS CLOSED.
 * =================================================================================================
 *
 * WHAT THIS MEASURES, AND IT COST SIX DISPATCHES IN ONE DAY. `DischargedNextActionsStayDischargedTest`
 * covers a row whose own `Next action` has been discharged and not rewritten. This is one level
 * over: a row whose **body names OTHER rows** as outstanding, where those rows have since closed.
 * On 2026-12-01 `P03-ACC-05` -- the HONESTY row, whose whole requirement is *"anything blocked gets
 * a disposition, not a silent omission"* -- carried an enumeration of items it said appeared in no
 * outstanding list. **Four of them were `VERIFIED COMPLETE`.** A lane was dispatched to build all
 * four, verified each by execution rather than by its label, and built nothing. The honesty row was
 * not exempt from the staleness it exists to expose, and nothing said so.
 *
 * Same failure as `GAP-305`, different bullet. `DischargedNextActionsStayDischargedTest` cannot
 * catch it and states that itself: it is scoped to the `Next action` bullet of rows somebody has
 * RUN, and makes no claim about the others.
 *
 * ------------------------------------------------------------------------------------------------
 *  WHY A DECLARED SET OF PAIRS AND NOT A READING OF THE PROSE
 * ------------------------------------------------------------------------------------------------
 *
 * The obvious census reads each sentence and asks "is this naming the row as outstanding?". It
 * cannot be made to work, and the measurement that settles it is in this document today: of **107**
 * cross-references between rows, **31** point at a `VERIFIED COMPLETE` row, and **29 of those 31
 * are entirely legitimate** --
 *
 *   - *"is tracked on <row>"* routes a residual to the row that owns it, and that row's own `Gap`
 *     carries it. The named row being complete is not a contradiction;
 *   - *"see <row>"* and *"beyond the shipping-charge plan source (<row>)"* are references, not
 *     claims;
 *   - *"<row>'s note that variant SELECTION is still not exercised"* accurately describes a
 *     residual the named row really does record while reading complete;
 *   - and a row that RECORDS a closure necessarily names the closed row -- which is what the
 *     corrected `P03-ACC-05` now does, deliberately and in bold.
 *
 * A marker list that tried to separate those from a live claim would be short by the phrasing
 * nobody thought of, in the direction that goes QUIET. And one tuned the other way would fire on
 * legitimate prose until somebody switched it off. CLAUDE.md records the comment-census trap eight
 * times; a census whose subject matter IS prose about other rows is the worst-shaped case for it,
 * because its own explanatory text is the richest possible source of false matches.
 *
 * **SO THE SAFE SET IS ENUMERATED LITERALLY, AS PAIRS.** `LEGITIMATE` lists each (naming row,
 * named row) pair that may exist with a `VERIFIED COMPLETE` target, each with the reason a human
 * established by reading it. Anything else is a claim **by default**. There is no wording in the
 * rule at all, so no phrasing can evade it and no prose can satisfy it -- including this docblock,
 * which this census never reads: its only input is the Markdown document named in `DOCUMENT`.
 *
 * ------------------------------------------------------------------------------------------------
 *  BOTH DIRECTIONS, AND THE SECOND ONE IS THE ONE THAT WILL ACTUALLY FIRE
 * ------------------------------------------------------------------------------------------------
 *
 *  1. **A named row closes.** A pair appears whose target is now complete and which is not
 *     declared -> fail. This is the 2026-12-01 case.
 *  2. **A row is PROMOTED while another row still names it.** Promotion makes every undeclared
 *     mention of that row fire at once. This is the direction that will fire in future, because
 *     promotions are the integrator's and a promotion touches one row while the mentions live in
 *     others.
 *  3. **A declaration rots.** A declared pair whose mention has gone, or whose target is no longer
 *     complete, also fails -- so the table cannot fill up with entries that stopped meaning
 *     anything, which is how a declared set becomes a place to park things.
 *
 * ------------------------------------------------------------------------------------------------
 *  THIS TEST WAS COMMITTED **RED**, ON PURPOSE -- AND IS GREEN NOW. BOTH ROWS WERE FIXED FIRST.
 * ------------------------------------------------------------------------------------------------
 *
 * **READ THIS BEFORE YOU READ THE TWO `LEGITIMATE` ENTRIES FOR `P03-ACC-01` AND `P04-P8-01`.** The
 * section below is kept verbatim because it is the record of why the file shipped failing; what it
 * does NOT say, and what a reader needs next, is how the red was cleared. Verified 2026-12-13 by
 * reading both entries and both rows: **the ROWS were rewritten to RECORD each closure, and only
 * then were the pairs declared** -- "records it as closed" is what each entry's reason says, which
 * is the legitimate shape this docblock names above (*"a row that RECORDS a closure necessarily
 * names the closed row"*). The census was not widened to silence a red run.
 *
 * That distinction is the whole point and it is invisible from the two entries alone: a declared
 * pair added AFTER a red run looks exactly like the violation the last paragraph of this docblock
 * forbids. Anyone meeting them without this paragraph would reasonably conclude the set had been
 * widened to go green, and would either revert a correct fix or copy the wrong precedent.
 *
 * The paragraph that follows is therefore HISTORY, not the current state of this file.
 *
 * It failed on **two** pairs, and both were the defect it was built to find. They were left red on the
 * instruction of the integrator who owns these rows: *"if it comes up red on something other than
 * what I just fixed, report it and leave it red -- do not widen the census to make a run green."*
 * Widening `LEGITIMATE` to go green would reintroduce the blindness, so the red run IS the report.
 *
 *   1. **`P03-ACC-01` names `P03-E-03`** -- *"they cannot speak for the surface that was NEVER
 *      CAPTURED (P03-E-03)"*. `P03-E-03` is `VERIFIED COMPLETE` and the capture exists: 20 PNG
 *      cells in `docs/development/phase-3/evidence/p03-b02-theme-editor-shell/`, verified by
 *      counting them. "Never captured" was true when written and is false now.
 *
 *   2. **`P04-P8-01`'s `Next action` reads "Carry to `P04-EV-01`"** -- and `P04-EV-01` is
 *      `VERIFIED COMPLETE`, its own `Gap` recording *"CLOSED 2026-11-29, BY EXECUTION -- and this
 *      row's own Gap line had gone stale."* So a `Next action` routes work INTO a row that closed,
 *      which is `DischargedNextActionsStayDischargedTest`'s own failure mode arriving from the
 *      other side: that test asks whether a row's next action is discharged, and this one is
 *      discharged by pointing somewhere that is also finished.
 *
 * **Correcting those two rows belongs to the integrator, not to this lane.** When they are
 * corrected this file goes green with no edit of its own -- which is the property that makes the
 * red honest rather than parked. **BOTH WERE CORRECTED, and the prediction held exactly:** each row
 * now records its named row's closure instead of claiming work from it, the two pairs are declared
 * with that as the stated reason, and this file passes. The last sentence of this docblock still
 * governs -- an entry added to silence a red run, without the row being fixed first, is the thing
 * it forbids.
 *
 * ------------------------------------------------------------------------------------------------
 *  MUTATION-PROVED IN ALL THREE DIRECTIONS IT CLAIMS
 * ------------------------------------------------------------------------------------------------
 *
 *   - a declared pair fabricated so its mention does not exist -> **caught** by the rot test
 *     (*"P01-G1 no longer names P01-E3 at all -- delete this entry"*);
 *   - a legitimate declaration dropped, which is what a named row closing looks like -> **caught**;
 *   - the HTML-comment stripper removed, then `<!-- note: P02-D13 is still open -->` injected into
 *     an unrelated row -> **caught**, a false finding appears. With the stripper restored the same
 *     comment is correctly ignored. So the stripper is load-bearing and measured in both
 *     directions, not asserted.
 *
 * DO NOT WIDEN `LEGITIMATE` TO MAKE A RUN GREEN. An entry is added only after somebody has read
 * the sentence and can state why naming a completed row there is correct. Adding a pair to silence
 * a red run reintroduces exactly the blindness this file exists to remove, and the reason column
 * is what makes that visible.
 */
class RowsDoNotNameCompletedRequirementsTest extends TestCase
{
    private const DOCUMENT = 'docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md';

    /**
     * FLOORS, NOT FIGURES. Measured 2026-12-01 on the integrated tree: **379 rows**, **193**
     * VERIFIED COMPLETE, **107** cross-references between rows, **31** of them pointing at a
     * completed row — and 29 declared below + 2 undeclared = 31, so the arithmetic closes.
     *
     * Each floor is set well below its measurement, because the job of these three is to catch a
     * census that has STOPPED READING, not to restate a count that drifts every day. CLAUDE.md
     * records suite totals drifting by 139, 6 and 156 inside one session; a floor survives that
     * and an exact figure does not.
     */
    private const MIN_ROWS = 340;
    private const MIN_COMPLETE = 170;
    private const MIN_CROSS_REFERENCES = 70;

    /**
     * THE SAFE SET: (naming row) => (named row) => why naming a completed requirement is correct here.
     *
     * Every entry was established by reading the sentence and the named row's own `Gap`. The reason
     * is not decoration -- it is the thing a reviewer checks when somebody wants to add an entry.
     *
     * @var array<string, array<string, string>>
     */
    private const LEGITIMATE = [
        /*
         * A RULE BEING CITED BY THE ROWS IT BARS — the shape this census must not punish, arriving
         * 2026-12-01 when `CTRL-001`'s and `CTRL-002`'s contrast caveat was discharged by
         * measurement (`evidence/control-views-contrast-2026-12-01/`, 240 readings, 0 findings).
         *
         * The obvious move after a measurement closes a row's missing verification is to promote
         * the row. `P06-08` is the row that says you may not: *"no matrix row may be marked
         * VERIFIED COMPLETE on that pairing alone"* for this family's ordered reading, and *"no
         * human acceptance exists for any Phase 06 surface"*. So both rows now cite it as the
         * reason they STAY at IMPLEMENTED - VERIFICATION INCOMPLETE with their verification done.
         *
         * That is the opposite of the defect this census hunts. The defect is a row naming a
         * completed requirement as though work were still owed from it; here the completed row is
         * being named as the AUTHORITY FOR NOT PROMOTING — a citation that makes the non-promotion
         * auditable instead of looking like an oversight. Read the sentences before touching these
         * two entries: if either row ever moves, the citation is what has to be re-argued, not
         * deleted.
         */
        /*
         * THE SAME SHAPE AS `CTRL-001`/`CTRL-002` BELOW, arriving 2026-12-01 from a different
         * phase: `P05-17`'s chart bodies were measured in all four combinations, and the row cites
         * `P06-08` for the reason that does NOT close it -- a measurement is not an acceptance, and
         * no human acceptance exists for any Phase 06 surface. A completed row named as the
         * authority for NOT promoting is the inverse of this census's defect.
         */
        /*
         * A ROW ROUTING ITS OWN DETAIL TO THE ROW THAT OWNS IT — added 2026-12-13, when
         * `P01-LEDGER-OWN-05` reached VERIFIED COMPLETE by its last limb (b, pint) being decided
         * under the delegated authority. `P01-G8` does not claim anything is owed from that row:
         * it points a reader at where the browser-suite account lives so the figures are not
         * restated in two places, which is the same discipline as citing a method rather than a
         * line. The sentence was read before this entry was written.
         */
        'P01-G8' => ['P01-LEDGER-OWN-05' => 'routes the detail to the row that owns it — "The full account, the measured dependency and runtime, the rot it was found in, and the one declared-failing check are in `P01-LEDGER-OWN-05`\'s 2026-12-06 entry; they are not restated here, because a duplicated figure is only safe if something checks it." Nothing is owed from the named row: all three of its limbs are settled'],
        'P05-19' => ['P06-08' => 'cites it for why acceptance is still owed — "`P06-08`\'s rule holds, so a measurement is not an acceptance"'],
        'P05-17' => ['P06-08' => 'cites it for why the measurement does not close the row — "a measurement is not an acceptance (`P06-08`)"'],

        /*
         * A COMPLETED ROW CITED AS THE PRECEDENT FOR A PROMOTION'S SHAPE, arriving 2026-12-01 when
         * `P03-M7-01`'s fourth closeout artefact landed. `P03-B-02` is `VERIFIED COMPLETE` with an
         * explicit caveat that human visual acceptance is a SEPARATE STATE and has not happened;
         * `P03-M7-01` is now promoted in exactly that shape and names `P03-B-02` as where the shape
         * comes from.
         *
         * Read the sentence before touching this: it is not a residual routed to `P03-B-02` and it
         * owes nothing from that row. It is the opposite of this census's defect — a citation that
         * makes the caveat on a promotion auditable instead of leaving the reader to wonder why a
         * row is complete while the phase is not accepted. If `P03-B-02`'s own caveat is ever
         * discharged, this citation is what has to be re-argued, not deleted.
         */
        'P03-M7-01' => ['P03-B-02' => 'cites it as the PRECEDENT for promoting on engineering plus evidence while human visual acceptance stays a separate, open state — "Same shape as `P03-B-02`"'],

        /* ADDED 2026-12-03 BY THE INTEGRATOR, AND IT IS THIS CENSUS'S CASE 2 ARRIVING EXACTLY AS
           THE DOCBLOCK PREDICTED: a row was promoted in one lane while another lane's row went on
           naming it, so the pair existed only in the MERGE of the two and no lane's own green suite
           could see it. `P2.5-F-04` became `VERIFIED COMPLETE`; `P2.5-G-03` cites it for the rule
           about WHO OWNS A PROMOTION, quoting F-04's own words -- *"whether it moves is a promotion
           decision, which is not engineering's"*.

           Read before touching: this is a citation of REASONING, not a claim about `P2.5-F-04`'s
           state, and nothing is owed from that row. F-04's promotion does not stale it -- if
           anything it confirms the precedent, since an integrator is what eventually moved F-04.
           The sentence was checked against the document rather than declared on its shape: the
           alternative reading, that `P2.5-G-03` routes a residual to F-04, is false. The one thing
           that would require re-argument rather than deletion is `P2.5-G-03` itself being
           promoted, because then the sentence explaining why it stays would no longer be true. */
        'P2.5-G-03' => ['P2.5-F-04' => 'cites it as the PRECEDENT for who owns a promotion decision, quoting F-04 — "whether it moves is a promotion decision, which is not engineering\'s"'],

        /* ADDED 2026-12-06, WITH `PRD-002`'s PROMOTION, AND BOTH OF ITS MENTIONS WERE READ BEFORE
           ANYTHING WAS DECLARED — which is what this census asks for, and the two mentions wanted
           opposite treatments.

           The one declared here is a PLAIN REFERENCE to a shape: `PRD-005` says its complementary-
           products screen *"is not the `PRD-002` shape of a delivered feature with no way in"*.
           That names a historical FAILURE MODE (`BusinessTypeRegistry` sat built and doorless for
           weeks) as a thing this slice avoided. Nothing is owed from `PRD-002`, and the sentence is
           still true of the period it describes.

           The OTHER mention in the same row WAS stale and was corrected in the document rather than
           declared here: it said the registry has no production caller because the taxonomy *"is
           still the owner's"*. That premise died when the taxonomy was supplied, and the hazard it
           describes went from latent to live — so declaring it would have buried a real change.
           That asymmetry is the argument for reading the sentence: one mention needed a line here,
           the other needed a correction, and a reflex in either direction would have got one wrong.

           If the historical shape is ever rewritten out of `PRD-005`'s prose, delete this entry. */
        /* ADDED 2026-12-13 BY LANE K (Laravel-Flutter parity), AND IT IS THE SAME SHAPE AS
           `P2.5-G-03` ABOVE: a completed row cited as the authority for WHO OWNS A PROMOTION.

           `P02-K8`'s two remaining limbs -- `order_source` on `/vieworder` and a resolved
           `author_name` per `notes` row -- have both landed, and all four surfaces are now driven
           by `ShippedClientResponseKeysContractTest` against the Flutter repository's own published
           key block. The obvious move is to promote the row. The row instead records the closure
           and cites `P04-P1-05` for why it does not: that row carries this document's own ruling
           that *"re-terming the row and re-deriving the counts belongs to the integrator in one
           place"*, which exists because `MasterPlanTraceabilityCountsTest` asserts the derived
           totals and two lanes moving them in parallel is how two branches come to disagree about
           one figure.

           Read before touching: nothing is owed from `P04-P1-05`, and this is not a residual routed
           to it. It is a citation of REASONING about promotion ownership, and `P04-P1-05` being
           VERIFIED COMPLETE is what makes it a precedent rather than a plan. If `P02-K8` is itself
           promoted, the sentence explaining why it stays stops being true and this entry is deleted
           with it -- not kept. */
        'P02-K8' => ['P04-P1-05' => 'cites it as the PRECEDENT for who owns a re-terming, quoting this document\'s own ruling — "re-terming the row and re-deriving the counts belongs to the integrator in one place". Nothing is owed from `P04-P1-05`; `P02-K8`\'s engineering is closed and the row says so'],

        /*
         * `PRD-005` AND `PRICE-003` GAIN PAIRS ON 2026-12-16, when `PRICE-003` was promoted by
         * the priced customisation being built. Both sentences were read first, and both are
         * plain references rather than claims that work is owed:
         *
         *  - `PRD-005`'s `Owner decisions` bullet says `PRICE-003` is *"a separate recovered id
         *    with no recovered detail"* -- i.e. it routes the bundle-PRICING question away from
         *    this row to the row that owns it, which is the `P01-G8` shape above.
         *  - `PRICE-003`'s `Evidence` bullet names `Price002TierPriceBasisTest` and the
         *    two-armed falsification *"`PRICE-002` left behind"*. It cites a completed row's
         *    TEST METHOD as the pattern its own tests copy; nothing is owed from `PRICE-002`.
         *  - `PRICE-002`'s own Status line lists `PRICE-003` among the siblings that HAD a
         *    section while `PRICE-002` had none (`GAP-186`) -- a historical enumeration.
         *
         * The three are mutually naming because they are one plan clause split across ids, so
         * promoting any of them fires the census on the other two at once. That is the census
         * working: each sentence had to be read before the pair was declared.
         */
        'PRD-005' => ['PRD-002' => 'a plain reference to the HISTORICAL shape `PRD-005` avoided — "it is not the `PRD-002` shape of a delivered feature with no way in". Nothing is owed from `PRD-002`; its other mention in the same row was stale and was corrected in the document instead',
            'PRICE-003' => 'routes the bundle-pricing detail to the row that owns it — "`PRICE-003` («أسعار للمتغيرات والتخصيصات والباقات») is a separate recovered id with no recovered detail". Nothing is owed from the named row: it is `VERIFIED COMPLETE` as of 2026-12-16'],
        /* ADDED 2026-12-06 WITH THE `support/edit` COMPOSITION REDESIGN, and the sentence was
           read before the entry was written rather than after. F-02's new paragraph names
           `P2.5-A-05` to record that one of its FOUR candidate contrast defects was WITHDRAWN
           because A-05 has already repaired it: `.text-dark` reads 1.11:1 in dark against the
           host's own declaration, and `custom.css`'s `html[data-ss-theme="dark"] body .text-dark`
           arm lifts it to 12.39:1. So the mention is a plain reference to a CLOSED row and
           nothing is owed from it -- the opposite of a stale claim, since the point of the
           sentence is that A-05's work is done and must not be re-done. The reading that would
           make this illegitimate -- F-02 routing a residual to A-05 -- is false: F-02's residual
           is the owner's premium judgement, named in its own Next action. */
        'P2.5-F-02' => ['P2.5-A-05' => 'names it to record that a candidate contrast defect was WITHDRAWN because A-05 already repaired it — "`custom.css`\'s P2.5-A-05 … arm (12.39:1)"; nothing is owed from the named row'],

        'CTRL-001' => ['P06-08' => 'cites it as the rule BARRING this row\'s promotion — "`P06-08` bars a VERIFIED COMPLETE here on the ordered reading alone, so this row stays where it is"'],
        'CTRL-002' => ['P06-08' => 'cites it as the rule barring promotion — "`P06-08` bars a VERIFIED COMPLETE here on the register\'s ordered reading alone"'],

        /* ADDED 2026-12-01 WITH `GAP-368`'s CLOSURE FOR THE PAYMENT-START RAIL. The sentence is the
           same shape as the four above it: the row records what was built, then cites `P06-08` for
           the one thing engineering cannot discharge. It is a plain reference to a rule, not a
           claim about `P06-08`'s own state. */
        'OPS-001' => ['P06-08' => 'cites it for why human acceptance of /platform/operations stays owed — "which `P06-08`\'s rule keeps owed"'],

        /* ADDED 2026-12-05 WITH THE ALERT LIMB (`OPS-003`). The same shape as the three above it,
           and the sentence was read before this entry was written, as this file's own instruction
           requires: the row records that threshold evaluation and automatic incident opening are
           now built, and then cites `P06-08` for the one thing engineering cannot discharge — "`P06-08`
           bars a VERIFIED COMPLETE here on the ordered reading alone". A plain reference to a rule,
           not a claim about `P06-08`'s own state, and the row deliberately does NOT move: the
           notification clause is still absent by `D2`'s ruling and no human acceptance exists. */
        'OPS-003' => ['P06-08' => 'cites it as the rule barring promotion while the notification clause and acceptance are both still owed — "`P06-08` bars a VERIFIED COMPLETE here on the ordered reading alone"'],

        /* ADDED 2026-12-05 BY THE INTEGRATOR WITH THE PROMOTION OF `P04-P1-05`, AND IT IS CASE 2
           AGAIN: the promotion moved one row and this mention lives in another, so no lane could
           have seen the pair. The sentence was read before this entry was written, as this file
           requires, and it is the plainest shape there is -- a RUN RECORD. `P04-P6-04` says its
           four refund suites *"ran inside a **173 passed / 2,703 assertion** batch with the
           `P04-P8-02`, `P04-P1-05` and `P04-FIN-04` suites, 0 failed"*: it names which suites were
           green together, which is evidence ABOUT `P04-P6-04` and asks nothing of `P04-P1-05`.
           Nothing is owed from the named row and no residual is routed to it. The alternative
           reading -- that `P04-P6-04` is waiting on guest-checkout work -- was checked against the
           document and is false. If `P04-P1-05` were ever re-traced downward this entry would
           still be true, because a batch that ran, ran. */
        'P04-P6-04' => ['P04-P1-05' => 'names it in a RUN RECORD of which suites were green in one batch — "ran inside a 173 passed / 2,703 assertion batch with the `P04-P8-02`, `P04-P1-05` and `P04-FIN-04` suites, 0 failed"; nothing is owed from the named row'],

        /* ADDED 2026-12-01 WITH THE PROMOTION OF `SAAS-003` AND `SAAS-006`. Promoting two rows in a
           family that cross-reference each other makes every neighbour's mention of them a new
           entry here, which is this census working rather than noise: ONE of the seven really had
           gone stale and was corrected instead of declared — `SAAS-005`'s gap bullet borrowed
           *"the same two reasons as `SAAS-003`"*, and those two reasons are exactly what the
           promotion discharged, so the sentence pointed at an empty set. It now states this row's
           own blockers, with the asymmetry (a positive obligation has no universal-negative escape
           from the ordered reading) written out. The six below are plain references. */
        /* `SAAS-002`'s pairs are NOT here: this key already existed further down and PHP keeps only
           the LAST declaration of a duplicate key, silently. Its `SAAS-003` pair is merged into
           that entry rather than added here. */
        'SAAS-003' => [
            'SAAS-004' => 'cites it as the precedent that a prohibition needs no human acceptance to be VERIFIED COMPLETE — "`SAAS-004` is already VERIFIED COMPLETE on the same reading"',
            'SAAS-006' => 'names its sibling while CORRECTING the recommendation that the two be promoted "together" — they were promoted on arguments of different strengths and each row says which',
        ],
        'SAAS-005' => [
            'SAAS-003' => 'cites the deactivate-rather-than-delete guarantee its own positive obligation rests on, and (restated 2026-12-01) the asymmetry that keeps this row where its neighbour moved',
            'SAAS-006' => 'names both promoted neighbours in the restatement that explains why a POSITIVE obligation cannot use the universal-negative argument that freed them',
        ],
        'SAAS-006' => ['SAAS-003' => 'names its sibling to say it is NOT simply "promoted with `SAAS-003`" — it has no `EX-*` cross-reference of its own and leans on the universal-negative argument alone'],
        'CTRL-004' => [
            'SAAS-003' => 'cites the pair as the same PROHIBITION shape, and records that their MySQL half is closed while no equivalent run exists here — then argues the hazard is absent by construction for this clause',
            'SAAS-006' => 'the same sentence; the pair is named together as the precedent',
            /* ADDED 2026-12-16. A reconciliation pass put this row to its own evidence and found
               the sentence "at the same bar `SAAS-006` was promoted on" claimed more than the
               evidence carries, so the correction has to name the rule that does the barring. The
               register settles it: of the four recovered CTRL texts only `CTRL-004` is a
               prohibition and the other three are positive obligations, so the universal negative
               that freed the SAAS pair cannot free this one. Not a claim about `P06-08`'s state. */
            'P06-08' => 'cites it as the rule under which the `SAAS-006` bar does NOT transfer to this family — "`P06-08`\'s count-matched ordered reading cannot land either of them on an obligation the evidence misses"',
        ],

        /*
         * THE CORRECTED HONESTY ROW. `P03-ACC-05` now RECORDS the removal of five closed items
         * rather than quietly shortening its list, so it necessarily names them. That is the
         * opposite of the defect: the row says, in bold, that its own enumeration had gone stale
         * by four items and misdispatched a lane.
         */
        'P03-ACC-05' => [
            'P03-E-03' => 'records it as closed — "20 PNG cells exist", "are all VERIFIED COMPLETE"',
            'P03-B-02' => 'records it as closed — "32 passing cases"',
            'P03-B-07' => 'records it as closed, and that its quoted "keydown count 0" is preserved M4-9 text',
            'P03-ACC-02' => 'records it as closed — "re-measured 35/26/28", the ratchet asserts the exact set',
        ],

        /*
         * THIS ONE CAUGHT THE INTEGRATOR, THE SAME DAY THE CENSUS LANDED, AND IS WORTH KEEPING AS
         * THE WORKED EXAMPLE OF DIRECTION 2.
         *
         * `SAAS-002`'s body carried a stale claim in its worst form -- a stale reading recorded as
         * FRESHLY VERIFIED: *"I read the config file in this pass and confirm the value ships
         * unset"*, against a `config/saas.php` that ships `env('SAAS_GRACE_PERIOD_DAYS', 14)`.
         * Correcting it meant writing that `J27` is DECIDED and `SAAS-004` closed against it -- so
         * the correction itself named a VERIFIED COMPLETE row, and this census reddened on the
         * integrator's own edit within minutes of being merged.
         *
         * That is the census working as designed, not an inconvenience: a row recording a closure
         * necessarily names the closed row, which is why the safe set is read-and-declare rather
         * than a wording rule. Declared on a reading of the sentence, as every entry here is.
         */
        'SAAS-002' => [
            'SAAS-004' => 'records it as closed — "`J27` is DECIDED … with `SAAS-004` closed against it"',
            /* MERGED IN 2026-12-01 when `SAAS-003` was promoted. Not a second `SAAS-002` key: the
               duplicate-key case in this file refuses that, and it refuses it because PHP would
               keep only one of them without an error. */
            'SAAS-003' => 'routes the proof of its own upgrade/downgrade limb to the row that carries it — "proved by execution under `SAAS-003` below"',
        ],

        /*
         * THE TWO THIS CENSUS WAS COMMITTED RED ON, NOW CORRECTED AT SOURCE RATHER THAN DECLARED
         * AROUND. Both mentions were live claims when the census found them and both are now
         * records of a closure, which is the only reason they belong here.
         *
         * `P03-ACC-01` said its captures *"cannot speak for the surface that was never captured
         * (P03-E-03)"* -- a present-tense claim, false since the capture landed. It now says the
         * surface was never captured AT THE TIME THAT ROW WAS WRITTEN and that `P03-E-03` is
         * VERIFIED COMPLETE with 20 PNG cells counted.
         *
         * `P04-P8-01`'s next action read *"Carry to `P04-EV-01`"* -- work routed INTO a row whose
         * own Gap records *"CLOSED 2026-11-29, BY EXECUTION"*. It now says so, and says what is
         * actually owed instead: re-measure against the MySQL verification that landed, rather
         * than forward the row again. That shape is `DischargedNextActionsStayDischargedTest`'s
         * blind spot from the other side -- a next action satisfied by a redirection.
         */
        'P03-ACC-01' => ['P03-E-03' => 'records it as closed — "VERIFIED COMPLETE: the capture exists, 20 PNG cells, counted"'],

        /*
         * DIRECTION 2 AGAIN, AND THIS TIME THE DOCBLOCK PREDICTED THE EXACT CALLER: *"promotions
         * are the integrator's and a promotion touches one row while the mentions live in others."*
         * `P01-C5` was promoted to VERIFIED COMPLETE on 2026-12-01 and both mentions of it fired in
         * the same run, on the integrator's own edit, minutes after it.
         *
         * Neither mention is a claim about C5's state that could go stale -- both are records of
         * WHY the naming row stands where it does, and promotion made each one MORE accurate, not
         * less. That is the whole test for this table, and it is why these are declared rather than
         * corrected at source: there is nothing at source to correct.
         *
         * `P01-E4` had no defect of its own. Its one open half WAS C5's, so the sentence naming C5
         * is the reason E4 is closed -- and E4 was promoted in the same edit, on the same evidence,
         * re-run by the integrator independently of the lane that re-assessed it.
         *
         * `P01-G5` is the more interesting half, because it names C5 and STAYS unpromoted. G5 was
         * FAIL for one stated reason, *"C5 / E4"*, and that reason is gone; what remains is not a
         * defect but the EXERCISE -- G5 asks for the restoration to be verified INSIDE the
         * phase-wide end-to-end run, which is `P01-G1`/`P01-G2` and needs a provider sandbox
         * credential this container does not have. So the mention records a closed reason while the
         * row stays open on an environment blocker, which is exactly the distinction §4.1's four
         * states exist to keep visible: engineering has discharged its half and cannot discharge
         * the other.
         */
        /*
         * DIRECTION 2 FOR THE THIRD TIME, AND AGAIN ON THE INTEGRATOR'S OWN PROMOTION. `P04-EV-02`,
         * `P04-P1-02` and `P04-P1-03` were promoted together on 2026-12-01 because all three
         * deferred to ONE sentence in `P04-P1-04`, which a new journey test closed. Promoting three
         * rows at once makes every mention between them fire at once.
         *
         * Both pairs are records, not claims, and promotion made each MORE accurate:
         *
         * `P04-P1-02` names `P04-P1-03` as part of the shared-residual chain -- the three rows cite
         * each other precisely because they were blocked on the same thing, which is the fact the
         * promotion established rather than removed.
         *
         * `P04-P1-05` names `P04-EV-02` because the Phase 04 evidence directory was BUILT FOR
         * `P04-EV-02` and its README names that row -- which is why nobody linked it back to
         * `P04-P1-05`, and is the sentence the integrator added to `P04-P1-05` earlier the same day.
         * The mention is the correction, so it cannot be stale.
         */
        /* `P04-P1-02`'s pair is declared at its EXISTING key below. A second key here silently
         * overwrites the first in PHP -- the SECOND time the integrator made that exact mistake
         * today, in the file whose own comment records the first. */
        'P04-P1-05' => ['P04-EV-02' => 'records that the Phase 04 evidence directory was built for that row and its README names it -- the mention IS the correction'],

        'P01-E4' => ['P01-C5' => 'records it as closed — "C5\'s two mechanisms are closed and mutation-proved", and E4 was promoted on the same evidence'],
        /* `P01-G5`'s C5 pair is declared at its EXISTING key below, not here: a second
         * 'P01-G5' => [...] key in this same literal SILENTLY OVERWRITES the first, so the
         * declaration read as absent and the census stayed red on a pair I had just declared.
         * One key per row, both pairs inside it. */
        'P04-P8-01' => ['P04-EV-01' => 'records it as closed — "is VERIFIED COMPLETE", and states what is owed instead of forwarding'],

        /* ADDED 2026-12-15 WITH THE PROMOTION OF `PRICE-002`, and the sentence was READ before this
           entry was written, which is what this file's message asks for. `P04-CH-01`'s obligation 1
           says a central catalogue with per-channel pricing rules is NOTHING, and then adds a
           parenthesis telling a reader not to confuse that with the adjacent recovered id whose
           clause also ends in the word *channels*. That is a plain disambiguation reference: it
           makes no claim about `PRICE-002`'s state, forwards no work to it, and is MORE useful now
           that the named row is complete, not less — a reader meeting a complete `PRICE-002` and an
           empty `CHAN-001` needs exactly this sentence to see they are different requirements.
           Nothing is owed from the named row. If `P04-CH-01`'s own obligation-1 verdict ever
           changes, it is that verdict that has to be re-measured, not this citation. */
        'P04-CH-01' => ['PRICE-002' => 'a plain disambiguation reference — "(The adjacent `PRICE-002` … is a separate recovered id also routed to Phase 04.)" — distinguishing two recovered ids whose clauses both end in the word channels; it makes no claim about the named row and forwards nothing to it'],

        /*
         * THE SHAPE THIS FILE'S OWN DOCBLOCK NAMES AS LEGITIMATE, arriving the day after it was
         * written. `P04-EV-02`'s capture harness picks a `variant_product = 0` product on purpose,
         * because the fixture's first product is a variant one and `product_cart` refuses it -- and
         * the entry says so, routing variant SELECTION to the row that owns it. `P04-P1-04` is
         * VERIFIED COMPLETE *and* its own `Gap` reads "variant SELECTION is still not exercised end
         * to end by a driven journey", with a next action to exercise it when the P4-1 harness is
         * built. Naming it is how the §2.1 capture says what it deliberately does NOT cover.
         */
        'P04-EV-02' => ['P04-P1-04' => 'routes a residual to the row that owns it — that row\'s own Gap records variant SELECTION as unexercised by any driven journey'],

        /*
         * ROUTING A RESIDUAL TO THE ROW THAT OWNS IT. Both of these say the editor's HUMAN visual
         * acceptance is tracked on `P03-B-02`, and `P03-B-02`'s own `Gap` carries exactly that:
         * "Human visual acceptance of a merchant-facing redesign has not happened and is not
         * engineering's to give. The captures exist; nobody has approved them." A row can be
         * engineering-complete and still own an outstanding owner item — CLAUDE.md §4.1's four
         * states are the reason that is not a contradiction.
         */
        'P03-E-01' => ['P03-B-02' => 'routes the human-acceptance residual to the row whose Gap carries it'],
        'P03-E-03' => ['P03-B-02' => 'routes the human-acceptance residual to the row whose Gap carries it'],

        /*
         * A REFERENCE, NOT A CLAIM. "Arithmetic verified on SQLite decimals only — see P04-EV-01."
         * It points a reader at the MySQL verification row; it asserts nothing about its state.
         */
        'P04-P2-01' => ['P04-EV-01' => 'a "see also" pointer, asserting nothing about that row\'s state'],

        /*
         * A CAUTIONARY PRECEDENT, NOT A STATE CLAIM, AND IT FIRED ON THE DAY THE NAMED ROW CLOSED.
         *
         * `P04-GOV-01` cites `P02-XC-01` for one historical fact — *"the performance baseline's
         * hand-written README disagreed with its own data file about four figures and reached the
         * OPPOSITE conclusion on a threshold"* — as the argument for why its own document knows
         * only WHERE each id is named and claims nothing about whether the work is finished. The
         * sentence is about a defect that happened, is in the past tense, and stays true however
         * `P02-XC-01` is labelled; it was repaired by generating that README from its data file,
         * which is what makes it a usable precedent rather than an open complaint.
         *
         * DECLARED ON 2026-12-13, when `P02-XC-01` was promoted to VERIFIED COMPLETE. The census
         * named it immediately, which is this gate working: promoting a row makes every undeclared
         * mention of it fire at once, and a reader of the naming row then has to decide whether the
         * mention was a precedent or a stale residual. Here it is the first.
         */
        'P04-GOV-01' => ['P02-XC-01' => 'cites it as a past documentary defect — the hand-written baseline README that disagreed with its own data file — in support of its own "where an id is named is not a judgement that the work is finished"; the sentence is historical and the defect was repaired by generating that README'],

        /*
         * A WITHDRAWAL, WHICH IS THE THIRD KIND THIS CENSUS SEES AND THE MOST USEFUL ONE TO DECLARE.
         *
         * `P01-RP-2`'s `Next action` used to dispatch *"Apply P1-MIG-02 under D-15's conditions on
         * real MySQL"*. On 2026-12-13 that row names `P01-LEDGER-MIG-02` in order to say the OPPOSITE
         * — that the apply is unnecessary rather than outstanding, because the defect was repaired
         * another way (`CustomerPasswordResetService::issueOtp()` replaced the column write) and
         * `database/migrations/_sec13_pending/README.md` says in terms *"DO NOT APPLY THIS DRAFT
         * BECAUSE `P01-LEDGER-MIG-02` ASKED FOR IT"*. Re-measured on 10.11.14-MariaDB the same day:
         * 19 checks / 0 failures, the last of which is *"nothing was migrated to make any of that
         * true"*.
         *
         * WHY IT IS DECLARED RATHER THAN REWORDED OUT. A row that withdraws a dispatch has to NAME
         * the requirement it is withdrawing, or the next reader cannot tell which instruction is
         * being cancelled — and this census would otherwise push every such withdrawal into vague
         * prose, which is the opposite of what it exists for. The mention is in the past tense about
         * a completed requirement and routes nothing to anybody.
         */
        'P01-RP-2' => ['P01-LEDGER-MIG-02' => 'names it to WITHDRAW a dispatch, not to route one: the row used to ask for that migration to be applied on real MySQL, and it now records that the apply is unnecessary because the OTP flow stopped using the column — re-measured on MariaDB 10.11 at 19 checks / 0 failures, with the repository\'s own draft README saying not to apply it on this row\'s behalf'],

        /*
         * DESCRIPTIVE. "No fulfilment workflow work appears in the plan beyond the shipping-charge
         * plan source (P04-P3-01)" — naming the scope boundary, not calling that row outstanding.
         * `P04-P3-01`'s Gap is empty.
         */
        'P04-P8-03' => ['P04-P3-01' => 'names a scope boundary; the named row has no Gap at all'],

        /*
         * ACCURATELY DESCRIBING A RESIDUAL THE NAMED ROW REALLY DOES RECORD. Both cite
         * `P04-P1-04`'s note that variant SELECTION is not exercised by a driven journey, and that
         * row's `Gap` says precisely that while reading complete. The citation is true, so it is
         * not stale — if the residual is ever closed, the pair fires and these two get corrected,
         * which is the behaviour wanted.
         */
        'P04-P1-02' => [
            'P04-P1-04' => 'cites a residual that row\'s own Gap still records',
            'P04-P1-03' => 'records the shared-residual chain -- all three rows deferred to one sentence in `P04-P1-04`, closed 2026-12-01',
        ],
        'P04-P1-03' => ['P04-P1-04' => 'cites a residual that row\'s own Gap still records'],

        /*
         * SAME SHAPE, ON A `Next action`. "Classify each gateway (P04-P5-01)" — and `P04-P5-01`'s
         * `Gap` still records the missing gateway classification table. The reference is accurate.
         */
        'P04-P5-02' => ['P04-P5-01' => 'cites the classification table that row\'s own Gap still records'],

        /*
         * THE COD PAIR WAS DECLARED HERE ON 2026-12-01 AND IS GONE ON 2026-12-05 — DELETED, NOT
         * RE-WORDED, WHICH IS WHAT THIS SET'S OWN RULE ASKS FOR.
         *
         * It declared `P04-COD-01` naming `P04-COD-02`, for a residual both rows stated in words:
         * *"Guards the CREATION door only; a merchant can still move a COD order to Paid later
         * with no collection event, because no collection event can exist."* That residual is
         * CLOSED — `cod_collection_events` is migrated in dev/test under the owner's Decision 3
         * and `OrderController::order_payment_status()` now asks
         * `CodSettlementRule::refusalForAssertedSettlement()` — so `P04-COD-01` no longer names
         * `P04-COD-02` at all, and this census said so in the same run that removed the citation.
         *
         * THE ENTRY IS NOT KEPT AS HISTORY. A safe set that is never pruned becomes a place to
         * park findings, which is this file's own message, and the history lives in the two rows'
         * struck-through `Gap` bullets where a reader of the requirement will actually find it.
         */

        /*
         * PHASES 01 AND 02 USE A DIFFERENT ID SHAPE (`P01-F4`, `P02-D12` -- no second hyphen), and
         * a first probe of this census used a hand-written `P0\d-[A-Z]+-\d+` pattern that matched
         * NEITHER of those families. It reported 38 cross-references where there are 58, and found
         * 13 of the 33 pairs below. That is why the id set is derived from the real headings and
         * not from a pattern, and it is the same lesson as the `'id' => 'x'` spelling a label
         * census missed earlier today: a hand-written matcher is short by the shape nobody thought
         * of, and here it was short by two entire phases.
         *
         * Each entry below was classified by reading the sentence AND the named row's own `Gap`.
         */

        /* CLOSURE RECORDS: the sentence's point is that the named row closed something. */
        'P01-F4' => ['P01-E3' => 'records that the previous next action asked for a file that already existed'],
        'P02-K11' => ['P02-H1' => 'records the web-side gap as "now closed by P02-H1"'],

        /*
         * CITING A RESIDUAL THE NAMED ROW REALLY DOES RECORD. Each of these was checked against
         * that row's own `Gap`, and in every case the cited residual is there and live. A row can
         * be engineering-complete and still own an outstanding owner item or exercise -- CLAUDE.md
         * §4.1's four states are why that is not a contradiction.
         */
        'P01-G5' => [
            'P01-G1' => 'cites the phase-wide exercise; P01-G1\'s Gap still reads "No end-to-end merchant journey exercise exists"',
            'P01-C5' => 'records it as closed — "that reason is gone: both are re-assessed and mutation-proved"; G5 itself stays open on a provider-credential blocker, not on C5',
        ],
        'P01-G3' => [
            'P01-G1' => 'records the dependency CLEARING — this row\'s own next action read "Depends on G1/G2 existing first", and naming G1 is how the row says that half is satisfied and the sweep was therefore buildable',
            'P01-B3' => 'routes a residual to the row that owns it — the sweep drives SESSION principals because the journeys walk the web surface, and `custom.auth`\'s bearer-token guard-class trap is B3\'s per-endpoint question, which B3\'s own Gap already states ("Proven per endpoint, not per journey step — that shortfall is tracked separately as G3")',
        ],
        'P02-K12' => ['P02-H7' => 'cites the unread-count asymmetry; P02-H7\'s Gap records it as "unfixed"'],
        'P02-K14' => ['P02-I6' => 'cites the standing caveat that no native Arabic reviewer has signed off'],
        'P02-D6' => ['P02-K9' => 'routes parity gap G6 to the row that owns it'],

        /*
         * PLAIN REFERENCES AND COMPARISONS. "See X", "same contract as X", "as X", "the reference
         * implementation (X)" -- these assert nothing at all about the named row's state, which is
         * why no wording rule could ever separate them from a claim: the difference is semantic,
         * not lexical.
         */
        'P01-G9' => ['P01-F4' => 'a comparison — "the distinction P01-F4 does not have"'],
        'P02-C6' => ['P02-B5' => 'descriptive — names the quick-action surface it is reachable from'],
        'P02-F1' => ['P02-D5' => 'names the reference implementation it follows'],
        'P02-F5' => ['P02-A7' => '"same contract as" — a reference'],
        'P02-F6' => ['P02-D12' => '"same mechanism as" — a reference'],
        'P02-F8' => ['P02-D13' => '"as P02-D13" — a reference'],
        'P02-G4' => ['P02-B8' => '"see P02-B8" — names the implementation it shares'],
        /*
         * A PROMOTION FIRING IN A ROW THAT IS NOT THE PROMOTED ONE — direction 2 of this
         * docblock, added 2026-12-13 when the integrator's single figure pass re-termed `P02-G5`.
         * `P02-B3` is the collapsible sidebar and its `Gap` pointed at `P02-G5` for the
         * persistence scope, so the moment `P02-G5` reached VERIFIED COMPLETE an undeclared pair
         * existed in a row nobody had touched. THE ROW WAS CORRECTED FIRST, as `P03-ACC-01` and
         * `P04-P8-01` were: its `Gap` now records the closure, names what closed it (`J53`, the
         * table-backed `WorkspacePreferences`) and the measurement (22 passed / 78 assertions),
         * and keeps the original sentence verbatim because it was true when written. Only then
         * was this pair declared.
         */
        'P02-B3' => ['P02-G5' => 'records it as closed — "CLOSED, AND `P02-G5` IS NOW `VERIFIED '
            . 'COMPLETE` (2026-12-13)", with what closed it and the measurement, and states that '
            . 'the one residual there (the production migration) is an owner action and not this '
            . "row's"],
        'P02-K9' => ['P02-D6' => 'descriptive — contrasts the app with the organised web editor'],
        'P05-11' => ['P05-24' => 'attribution — names the workstream whose report found this'],
        'P05-23' => ['P05-24' => 'names where a per-slice record may live, and says it does not replace the work'],

        /*
         * A REFERENCE, AND THE SENTENCE WAS READ BEFORE THIS LINE WAS ADDED — it was written in the
         * same change (2026-12-02, `ANA-007`(g)). The naming sentence is *"`P05-12` records the same
         * column failing the same way for retention"*, about `orders.is_guest`: `ANA-007`(g) put a
         * disclosure on the customer report's two `is_guest` tiles after measuring that
         * `OrderController::store` and `Api\DashboardController::createOrderViaApi` both write
         * `'is_guest' => 0` unconditionally, so a merchant-recorded order is always counted as from
         * a registered customer.
         *
         * `P05-12` IS VERIFIED COMPLETE AND ITS OWN TEXT CARRIES THE CITED FACT, which is what makes
         * this a reference rather than a stale forward: *"Customers are identified on
         * `customer_id > 0` alone — deliberately **not** on `is_guest`, because `PaymentService`
         * assigns a real `Customer` id on its guest branch, so an `is_guest` predicate silently
         * dropped identified repeat buyers (found by a mutation that failed to redden)."* Nothing is
         * routed to it and nothing is owed by it; the mention credits the row that measured the
         * column first, so a reader of the new disclosure can see it is not a fresh guess.
         */
        'P05-MKT-ANA' => ['P05-12' => 'a reference — credits the row that first measured `orders.is_guest`, whose own text carries the cited fact; nothing is routed to it'],
        'P06-04' => ['P06-08' => 'cites the id RANGE P06-01…P06-08 in a statement about the recovered mapping'],
        'P06-06' => ['P2.5-A-01' => 'cites the design-system decision slice whose finding it builds on'],

        /*
         * A ROW RECORDING THAT IT CLOSED ANOTHER ROW'S GAP, arriving 2026-12-03. `P03-D-01` is
         * `VERIFIED COMPLETE` and its `Gap` bullet carried one bounded residual it could not fix
         * itself: *"discoverability from outside the platform site is bounded by P03-C-02 --
         * nothing outside resources/views/platform/ links to /platform/docs"*. `P03-C-02`'s
         * branch-B change -- the official-site section pushed into the vendored landing page --
         * links to `platform.docs.index`, so that residual is discharged, and `P03-D-01`'s bullet
         * now says so.
         *
         * NOTHING IS OWED FROM `P03-D-01` AND NOTHING IS ROUTED TO IT. The naming runs the other
         * way from this census's defect: the completed row is named as the thing this change
         * FINISHED, which is why the two bullets have to agree. If `P03-D-01`'s `Gap` is ever
         * reopened, this sentence is what has to be re-argued rather than deleted.
         */
        'P03-C-02' => ['P03-D-01' => 'records a closure — its branch-B link discharged `P03-D-01`\'s one bounded `Gap` residual (nothing outside resources/views/platform/ linked to /platform/docs); nothing is routed to or owed from that row'],
        /*
         * A COMPLETED ROW NAMED AS THE EVENT THAT CREATED AN OPERATOR NEED, arriving 2026-12-06.
         * `SAAS-004` is `VERIFIED COMPLETE`: past the grace period a lapsed merchant may not open
         * new sales. `ADM-002` (Store 360°) names it because that closure is what turned a weak
         * panel into a defect — the refusal `SAAS-004` delivers is a flash message only the
         * MERCHANT sees, so the support call it generates ("my store will not accept orders") had
         * no answer on any operator screen until the subscription block was given the lifecycle
         * state and the selling consequence.
         *
         * NOTHING IS OWED FROM `SAAS-004` BY THIS MENTION, which is the distinction this census
         * exists to keep: the work was done in `ADM-002`'s own files and `SAAS-004`'s text is
         * satisfied either way. If the operator block is ever removed, this citation is what has
         * to be re-argued rather than deleted — the merchant-side refusal would still exist and
         * would still be invisible to the operator.
         */
        /*
         * THE §04-E PRICING FAMILY, CARRIED INTO THE MATRIX 2026-12-12 UNDER `GAP-347` — AND ALL
         * FOUR MENTIONS FIRED IN THE SAME RUN AS THE SECTIONS THAT CARRY THEM, which is the
         * cheapest possible instance of this census's own subject: six rows were written at once,
         * two of them VERIFIED COMPLETE, and the four cross-references between them existed before
         * either promotion was visible to the author of the other row.
         *
         * `PRICE-001`…`PRICE-007` had NO matrix section at all until that day — `GAP-347` measured
         * 0 mentions of `PRICE-001` and `PRICE-007` in this matrix, in the gap register and in the
         * source-verification document, independently twice. So none of these four mentions can be
         * a stale claim about a row's state: each was written with the other row's status in front
         * of the author, in the same edit.
         *
         * WHAT EACH ONE DOES, and none of them is a claim that could rot:
         *
         *   * Three ROUTE a subject to the row that owns it. §04-E's seven requirements interlock —
         *     one engine (`001`), the layers it charges (`002`/`003`), the declared priority
         *     (`004`), the two prohibitions on that priority (`005`), the preview of its result
         *     (`006`) and where the result is computed and stored (`007`) — so a row that did not
         *     point at its neighbours would have to restate them, which is the duplicated-figure
         *     hazard `CLAUDE.md` §3 records and this document's own convention forbids.
         *
         *   * One records a SHARED SURFACE. `PRICE-004` and `PRICE-005` are configured on one
         *     merchant screen (`resources/views/setting/discount_setting.blade.php`), so one human
         *     acceptance covers both, and `PRICE-005`'s next action says so rather than asking for
         *     a second acceptance of the same screen.
         *
         * IF EITHER PROMOTION IS EVER REVERSED, these citations are what has to be re-argued rather
         * than deleted: the interlock between the seven requirements is a property of §04-E and not
         * of any row's status.
         */
        /*
         * DIRECTION 2 AGAIN, ON 2026-12-12, AND THE MENTION IS A CITATION OF THIS MATRIX'S OWN
         * CONVENTION RATHER THAN A CLAIM ABOUT ANOTHER ROW'S WORK.
         *
         * `P01-LEDGER-MIG-04` was promoted to VERIFIED COMPLETE on its own evidence that day, and
         * its promotion note cites `PRD-002` for ONE thing: that a `VERIFIED COMPLETE` in this
         * document has never claimed human acceptance, because §4.1's "four states, never one
         * label" keeps acceptance separate. `PRD-002` is the precedent for exactly that — it is
         * VERIFIED COMPLETE with human acceptance of its Arabic explicitly absent.
         *
         * So the citation cannot go stale in the way this census exists to catch: it is about what
         * the LABEL means, not about whether `PRD-002`'s work is done, and `PRD-002` being VERIFIED
         * COMPLETE is the premise of the citation rather than a fact it could outlive. If `PRD-002`
         * were ever demoted, this citation would need a different precedent — which is a reason to
         * re-argue it, not to delete it.
         */
        'P01-LEDGER-MIG-04' => ['PRD-002' => 'cites it as the PRECEDENT for what `VERIFIED COMPLETE` means in this matrix — that it claims no human acceptance, which §4.1 keeps as a separate state — and not as a claim about `PRD-002`\'s own work'],

        'PRICE-001' => ['PRICE-005' => 'routes the stacking regime to the row that owns it — "Owner Decision 4 … then settled the stacking regime (see `PRICE-005`)". A pointer, not a claim about `PRICE-005`\'s state; `PRICE-001`\'s own subject is the engine, not the stacking rule'],
        'PRICE-003' => [
            'PRICE-005' => 'a plain cross-reference routing how the three priced axes INTERACT to the two rows that carry the interaction rules — "`J18` and Owner Decision 4 bear on how these prices interact (see `PRICE-001`, `PRICE-005`)"',
            'PRICE-002' => 'names a completed row\'s TEST METHOD as the pattern its own evidence copies — "the two-armed precedence pair … so *\"the larger wins\"* cannot explain a pass, which is the falsification `PRICE-002` left behind". Nothing is owed from `PRICE-002`; the citation is to `Price002TierPriceBasisTest`, which this row also runs',
        ],
        'PRICE-002' => ['PRICE-003' => 'a historical enumeration of the siblings that HAD a requirement section while this row had none — "**this requirement had NO SECTION IN THIS DOCUMENT AT ALL** while `PRICE-001` and `PRICE-003`…`PRICE-007` each had one — `GAP-186`". It records `GAP-186`, not an obligation on the named row'],
        'PRICE-005' => ['PRICE-004' => 'records the SHARED merchant screen, so one human acceptance covers both rows — "schedule human acceptance with `PRICE-004`\'s screen". Promotion of `PRICE-004` made this MORE accurate, not stale: the screen it names is the one that was verified'],
        'PRICE-006' => ['PRICE-004' => 'cites Owner Decision 4\'s "make the selected policy visible and understandable" clause at the row that carries it — "bears on it (see `PRICE-004`)" — because the preview and the policy screen are the same obligation seen from two requirements'],

        'ADM-002' => [
            'SAAS-004' => 'names it as the closure that made the operator-side gap a defect — the guard SAAS-004 delivered refuses the merchant where no operator screen could see it',
            /* ADDED 2026-12-16. This row's promotion sentence said "the only thing between this
               row and VERIFIED COMPLETE is (d) human acceptance" while its own `Gap` also lists
               `(e)`, the family pairing caveat — it understated its bars by one, so the correction
               names the rule that acting on "only (d)" would have breached. */
            'P06-08' => 'cites it as the rule the understated promotion sentence would have breached — "Acting on \"only (d)\" would promote in breach of `P06-08`\'s ordered reading"',
        ],

    ];

    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * The document, with HTML comments removed.
     *
     * Markdown has no comment syntax of its own, so `<!-- -->` is the one form a note could hide
     * in, and a note is exactly where somebody would write "P03-B-07 is still open" while editing.
     * Removed rather than read, for the reason CLAUDE.md gives eight times over.
     */
    private static function document(): string
    {
        $path = self::root() . '/' . self::DOCUMENT;

        self::assertFileExists($path, self::DOCUMENT . ' is missing, so this census has no subject.');

        return (string) preg_replace('{<!--.*?-->}s', '', (string) file_get_contents($path));
    }

    /**
     * Every row in the document: id => ['body' => ..., 'status' => ...].
     *
     * @return array<string, array{body: string, status: string}>
     */
    private static function rows(): array
    {
        $parts = preg_split(
            '{^### `([^`]+)` — (.*?)$}m',
            self::document(),
            -1,
            PREG_SPLIT_DELIM_CAPTURE
        ) ?: [];

        $rows = [];

        for ($i = 1; $i + 2 < count($parts) + 1; $i += 3) {
            if (! isset($parts[$i], $parts[$i + 2])) {
                break;
            }

            $body = $parts[$i + 2];
            preg_match('{\*\*Status: ([^*]+)\*\*}', $body, $m);

            $rows[$parts[$i]] = [
                'body' => $body,
                'status' => trim($m[1] ?? ''),
            ];
        }

        return $rows;
    }

    /** True when a row's status line declares it complete. */
    private static function isComplete(string $status): bool
    {
        return str_starts_with($status, 'VERIFIED COMPLETE');
    }

    /**
     * Every (naming row, named row) pair in the document, for named rows that are REAL headings.
     *
     * THE ID SET IS DERIVED FROM THE HEADINGS RATHER THAN FROM A PATTERN, which is the same
     * safe-set discipline one level down: a regex like `P0\d-[A-Z]+-\d+` would also match a
     * plausible-looking id that no row carries, and a census that invents its own subjects reports
     * findings nobody can act on.
     *
     * @param  array<string, array{body: string, status: string}>  $rows
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private static function crossReferences(array $rows): array
    {
        $ids = array_keys($rows);

        /* Longest first, so `P04-P1-04` cannot be matched as `P04-P1-0` by a shorter sibling. */
        usort($ids, static fn ($a, $b) => strlen($b) <=> strlen($a));

        $pattern = '{(?<![A-Za-z0-9-])(' . implode('|', array_map(
            static fn ($id) => preg_quote($id, '}'),
            $ids
        )) . ')(?![A-Za-z0-9-])}';

        $pairs = [];

        foreach ($rows as $naming => $row) {
            preg_match_all($pattern, $row['body'], $found);

            foreach (array_unique($found[1] ?? []) as $named) {
                if ($named === $naming) {
                    continue;
                }

                $pairs[] = [$naming, $named, $rows[$named]['status']];
            }
        }

        return $pairs;
    }

    // =============================================================================================
    // premises — a census that has stopped reading must say so, not report a reassuring zero
    // =============================================================================================

    #[Test]
    public function test_premise_the_document_parses_into_rows_that_carry_statuses(): void
    {
        $rows = self::rows();

        $this->assertGreaterThan(self::MIN_ROWS, count($rows), sprintf(
            'only %d requirement rows parsed out of %s. The heading shape changed and every '
            . 'assertion below is now about almost nothing.', count($rows), self::DOCUMENT
        ));

        $complete = array_filter($rows, static fn ($r) => self::isComplete($r['status']));

        $this->assertGreaterThan(self::MIN_COMPLETE, count($complete), sprintf(
            'only %d rows read as VERIFIED COMPLETE. If the status wording changed, this census '
            . 'can no longer tell a closed requirement from an open one and will pass silently.',
            count($complete)
        ));
    }

    #[Test]
    public function test_premise_the_id_matcher_finds_real_ids_and_not_prose(): void
    {
        $rows = self::rows();

        $this->assertArrayHasKey('P03-ACC-05', $rows, 'the honesty row is not in the parsed set.');
        $this->assertArrayHasKey('P03-B-07', $rows, 'the reorder row is not in the parsed set.');

        /* A negative control: a plausible-looking id no row carries must not become a subject. */
        $this->assertArrayNotHasKey('P03-ZZ-99', $rows,
            'the parser invented a row id, so this census could report findings about requirements '
            . 'that do not exist.');
    }

    #[Test]
    public function test_premise_cross_references_between_rows_are_found_at_all(): void
    {
        $pairs = self::crossReferences(self::rows());

        $this->assertGreaterThan(self::MIN_CROSS_REFERENCES, count($pairs), sprintf(
            'only %d cross-references between rows were found. These rows cite each other '
            . 'constantly, so a figure this low means the matcher has stopped working and the '
            . 'census below is vacuous.', count($pairs)
        ));
    }

    // =============================================================================================
    // the rule, in both directions
    // =============================================================================================

    /**
     * DIRECTION 1 AND 2: no row names a completed requirement outside the declared safe set.
     *
     * Fires when a named row closes, and when a row is promoted while others still name it.
     */
    #[Test]
    public function test_no_row_names_a_verified_complete_requirement_outside_the_declared_set(): void
    {
        $undeclared = [];

        foreach (self::crossReferences(self::rows()) as [$naming, $named, $status]) {
            if (! self::isComplete($status)) {
                continue;
            }

            if (isset(self::LEGITIMATE[$naming][$named])) {
                continue;
            }

            $undeclared[] = "{$naming} names {$named}, which is {$status}";
        }

        sort($undeclared);

        $this->assertSame([], $undeclared, sprintf(
            "%d row(s) name a VERIFIED COMPLETE requirement without a declared reason.\n  %s\n\n"
            . "EITHER the naming row's prose has gone stale and should be corrected -- which is the "
            . "defect this census exists to catch, and the one that misdispatched six times on "
            . "2026-12-01 -- OR the mention is legitimate (it records a closure, routes a residual "
            . "to the row that owns it, or is a plain reference) and belongs in LEGITIMATE WITH ITS "
            . "REASON.\n\nDo not add an entry to make this green without reading the sentence "
            . "first. That is the blindness this file removes.",
            count($undeclared), implode("\n  ", $undeclared)
        ));
    }

    /**
     * DIRECTION 3: a declaration that has stopped meaning anything must be deleted.
     *
     * Without this the safe set becomes somewhere to park things — the shape
     * `.github/known-test-outcomes.json` is kept empty to avoid.
     */
    #[Test]
    public function test_every_declared_pair_still_exists_and_still_points_at_a_completed_row(): void
    {
        $rows = self::rows();

        $present = [];

        foreach (self::crossReferences($rows) as [$naming, $named, $status]) {
            $present["{$naming}|{$named}"] = $status;
        }

        $rotted = [];

        foreach (self::LEGITIMATE as $naming => $named) {
            foreach ($named as $target => $reason) {
                $key = "{$naming}|{$target}";

                if (! isset($present[$key])) {
                    $rotted[] = "{$naming} no longer names {$target} at all — delete this entry";

                    continue;
                }

                if (! self::isComplete($present[$key])) {
                    $rotted[] = "{$naming} names {$target}, which is now {$present[$key]} rather "
                        . 'than VERIFIED COMPLETE — this entry no longer excuses anything';
                }
            }
        }

        sort($rotted);

        $this->assertSame([], $rotted, sprintf(
            "%d declared pair(s) have stopped meaning anything:\n  %s\n\nA safe set that is never "
            . 'pruned becomes a place to park findings. Delete the entry rather than leaving it.',
            count($rotted), implode("\n  ", $rotted)
        ));
    }

    /** Every declared entry states a reason, because the reason is what a reviewer checks. */
    #[Test]
    public function test_every_declared_pair_states_a_reason(): void
    {
        $empty = [];

        foreach (self::LEGITIMATE as $naming => $named) {
            foreach ($named as $target => $reason) {
                if (trim($reason) === '') {
                    $empty[] = "{$naming} -> {$target}";
                }
            }
        }

        $this->assertSame([], $empty,
            'a declared pair with no reason is an unexplained exemption: ' . implode(', ', $empty));
    }

    /**
     * A DECLARED-SET CENSUS CAN BE DEFEATED BY A DUPLICATE KEY, AND NOTHING ANYWHERE SAID SO.
     *
     * Measured 2026-12-01, on the integrator, minutes after this file landed. They promoted a row,
     * this census reddened on two rows naming it — direction 2, which the docblock above predicts
     * will fire on *"the integrator"* specifically — and they declared the pair. **The run stayed
     * red.** A second `'P01-G5' => [...]` key had been added to this array literal while one
     * already existed further down, and **PHP silently keeps only the last**: no error, no notice,
     * no duplicate-key diagnostic at any error level. The new declaration simply was not there, and
     * the failure message said the pair was undeclared — which was true, and unexplainable from the
     * source, because the source plainly contains it.
     *
     * THAT IS THE WORST SHAPE A SAFE-SET CENSUS CAN FAIL IN. Every other way of getting this array
     * wrong is loud: a missing reason fails above, a pair pointing at a row that is no longer
     * VERIFIED COMPLETE fails above that. A duplicate key is the one edit that changes the array's
     * MEANING while leaving the file looking correct — and the natural next move, when a
     * declaration you can see does not take, is to doubt the census rather than the literal.
     *
     * SO IT IS CHECKED AGAINST THE SOURCE AND NOT THE ARRAY. By the time `self::LEGITIMATE` exists
     * the collision has already happened and the evidence is gone: the constant holds 34 keys
     * whether the file declares 34 or 35. The only place the duplicate survives is the text.
     */
    #[Test]
    public function test_the_declared_set_declares_each_naming_row_exactly_once(): void
    {
        $source = file_get_contents(__FILE__);

        $this->assertIsString($source);

        $start = strpos((string) $source, 'private const LEGITIMATE = [');
        $this->assertNotFalse($start,
            'The LEGITIMATE literal cannot be located, so this scan proves nothing about it.');

        $end = strpos((string) $source, "\n    ];", (int) $start);
        $this->assertNotFalse($end, 'The LEGITIMATE literal has no closing bracket at this indent.');

        $literal = substr((string) $source, (int) $start, (int) $end - (int) $start);

        /* Top-level keys only: eight spaces of indent inside the literal. A nested (naming row ->
           named row) key sits deeper and is a different question — repeating one of those is
           visible as a repeated pair, and the array built from it would carry one entry either way. */
        preg_match_all("/^        '([A-Za-z0-9._-]+)' =>/m", $literal, $matches);

        $declared = $matches[1];

        $this->assertGreaterThanOrEqual(count(self::LEGITIMATE), count($declared), sprintf(
            'The scan found %d top-level keys in the literal but the constant holds %d. The regular '
            . 'expression has stopped matching the way they are written, so a duplicate could no '
            . 'longer be seen and this assertion is vacuous.',
            count($declared),
            count(self::LEGITIMATE)
        ));

        $duplicates = [];

        foreach (array_count_values($declared) as $key => $times) {
            if ($times > 1) {
                $duplicates[] = "{$key} is declared {$times} times";
            }
        }

        sort($duplicates);

        $this->assertSame([], $duplicates, implode("\n", array_merge(
            ['A naming row is declared more than once in LEGITIMATE. PHP keeps only the LAST of '
                . 'them, with no error, so every pair in the earlier entries is silently NOT '
                . 'declared and the census above will report them as undeclared while the source '
                . 'visibly contains them. Merge them into one key — do not delete either set of '
                . 'pairs, and leave a comment at the site you emptied:'],
            $duplicates
        )));
    }
}
