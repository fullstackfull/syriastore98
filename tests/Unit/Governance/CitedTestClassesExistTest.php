<?php

namespace Tests\Unit\Governance;

use Tests\TestCase;

/**
 * A CITED BARE TEST-CLASS EXISTS — THE SHAPE THE TWO METHOD-CENSUSES CANNOT SEE.
 * =================================================================================================
 *
 * `GAP-1400`. A prose citation can name a test CLASS with no `::method` after it — "`<Something>`
 * drives it", "asserts the absence", "pins both halves" — and name a class that nothing declares.
 * Both existing method-censuses require a `::` to fire: one wants `::test_`, the other `::name()`.
 * So a bare class-name citation is invisible to both, and four such citations stood for two days in
 * `app/`, each naming the thing that supposedly "asserts both halves" of a money claim. The
 * measuring INSTRUMENT (`tests/Support/bin/census-cited-test-classes.php`) has reported them since;
 * this file is the permanent GATE that keeps them at zero.
 *
 * WHAT A BARE CITATION IS, AND WHY THE `::`-CENSUSES MISS IT
 * -------------------------------------------------------------------------------------------------
 * A name ending in `Test` that is NOT immediately followed by `::`. A citation written with a path,
 * `tests/Feature/Api/Foo.php::test_x`, puts `.php` between the class and the `::`, so the token
 * before `::` is lowercase `php` and the sibling's `[A-Z]...::` pattern never matches it — while the
 * class segment matches HERE. This gate therefore sees the Phase-1A specification lists that the
 * sibling's own triage could not, and the register's own reports of the finding.
 *
 * THE SAFE SET IS THE RESOLVABLE ONE — the inversion CLAUDE.md §3 requires
 * -------------------------------------------------------------------------------------------------
 * A cited name is a FINDING unless a first-party class file of that name exists. The alternative — a
 * list of "suspicious" spellings — is always short by the one nobody thought of. Resolution is by
 * FILE BASENAME under app/, tests/ and database/, which is exactly what the instrument this gate
 * wires does, so the two cannot drift apart and report different populations.
 *
 * THE SECOND AXIS IS RECOGNITION, and an aggressive normalisation MAY ONLY EVER EXONERATE
 * -------------------------------------------------------------------------------------------------
 * Citations wrap. A long class name broken across two comment lines looks truncated to a per-line
 * regex. So each PHP comment is normalised twice: continuation lines joined with a SPACE (the text
 * candidates are GENERATED from) and joined with NOTHING (consulted ONLY to RESCUE a name that
 * wrapped). Joining with nothing welds the preceding English word onto the identifier, so it can
 * never be allowed to ACCUSE — only to forgive. That asymmetry is what makes "wrong in both
 * directions" a thing this gate cannot do, and it is the instrument's hardest-won lesson.
 *
 * WHAT IS READ, AND WHY PHP COMMENTS AND NOT PHP CODE
 * -------------------------------------------------------------------------------------------------
 * In PHP files only COMMENTS (`T_COMMENT`, `T_DOC_COMMENT`) are read — citations live in docblocks,
 * never in executable code — which is also why this very file does not trip its own gate: the
 * declared non-defect set below is STRING LITERALS, which are not comments, so a class name written
 * there is never harvested. Markdown under `docs/` is read whole and recursively. This matches the
 * instrument token for token.
 *
 * WHAT THIS FILE DOES NOT CLAIM
 * -------------------------------------------------------------------------------------------------
 * It does not check that the cited test is the RIGHT test for the sentence — no census can. It says
 * only: the class named exists, under that name, today.
 */
final class CitedTestClassesExistTest extends TestCase
{
    /** The same roots the instrument reads. PHP in these is read as COMMENTS; docs whole. */
    private const CODE_DIRS = ['app', 'tests', 'routes', 'database', 'config'];

    /** The documentary corpus — the whole of `docs/`, recursively. */
    private const CORPUS_DOCS = 'docs';

    private const CORPUS_DOC_EXTENSION = 'md';

    /** Where a class may be declared — a test under `tests/`, a fixture under the others. */
    private const DECLARATION_DIRS = ['app', 'tests', 'database'];

    /**
     * A FLOOR, not an exact count, so honest work does not redden the gate — but high enough that a
     * corpus or universe collapse cannot hide behind it. Measured 2026-12-12 by the instrument:
     * 4,260 comment-bearing code files, 614 markdown, 3,585 declared class files, 2,018 distinct
     * bare names cited. The floors sit well under each so that moving files about cannot redden it.
     */
    private const MIN_CORPUS_CODE_FILES = 3000;
    private const MIN_CORPUS_DOCS = 450;
    private const MIN_DECLARED_CLASSES = 3000;
    private const MIN_DISTINCT_NAMES_CITED = 1500;

    /**
     * A NESTED-DOCS floor keyed on the SHAPE a non-recursive walk cannot satisfy. Every phase,
     * security and discovery document lives in a SUBDIRECTORY of `docs/`; a one-level pattern
     * produces zero of these, which is how the sibling gate once read 2 % of its own subject while
     * reporting clean. The floor is well under the measured ~500 so moving documents cannot redden
     * it, but a non-recursive corpus fails it however large that corpus is.
     */
    private const MIN_NESTED_CORPUS_DOCS = 300;

    /**
     * GENUINE NON-DEFECTS, declared PER FILE AND PER NAME, asserted in BOTH directions.
     * =============================================================================================
     *
     * **THIS IS NOT A PARKING SPACE.** Every entry is a bare `<Name>Test` citation that is a
     * non-defect for a stated reason, not a real finding waved through. The set is asserted in both
     * directions: a NEW phantom fails the verdict, and a declared entry whose citation was fixed or
     * removed fails `test_every_declared_entry_is_still_a_phantom_in_the_corpus` and must be deleted
     * in the same change. No whole file is exempted — each site is named one by one.
     *
     * The `class` is kept in its OWN field and the `file|class` key is assembled at run time in
     * `declaredKeys()`, so this array can hold a name like a specification without the gate reading
     * its own source as a citation — the same discipline the two sibling gates use for `::name`.
     *
     * CATEGORIES (each entry carries its own reason):
     *   - RECOGNITION FALSE POSITIVE: a camelCase field name in a payment provider's documented
     *     response hash order (named in `config/payments.php` and the gateway docs that quote that
     *     order) that happens to end in the four letters this gate hunts for. Not a class. Its
     *     literal spelling is deliberately NOT written in this comment — doing so would make the
     *     gate report its own docblock, the census-reads-its-own-prose trap CLAUDE.md §3 records.
     *   - ABSENCE DISCLOSED ON PURPOSE: a sentence whose entire point is that the named test does
     *     NOT exist (a former draft's citation, a renamed file's old name, a proposal). Rewording it
     *     away would delete the disclosure, so it is kept verbatim and declared.
     *   - SYNTHETIC / FIXTURE NAME: a name a harness or a doc invents as data or as a worked example.
     *   - FROZEN HANDOVER TRANSCRIPT: model output preserved at the 2026-12-06 account transfer under
     *     docs/development/handover/. NEVER edited — editing would falsify the record — so declared.
     *   - DATED PHASE-1A SPECIFICATION: a proposed test name in a 2026-10-11 plan document whose own
     *     front matter says "NOTHING HAS BEEN IMPLEMENTED". A name in those lists is a specification,
     *     not a citation — a different speech act — and confidently repointing each to its shipped
     *     counterpart is a judgement this gate's lane does not own; guessing a wrong class "reads as
     *     verified". Where the document already names the shipped class beside the spec, that real
     *     citation is what a reader follows.
     *   - FINDING-REPORT DISCLOSURE: a register, closure package, traceability matrix or evidence
     *     triage that REPORTS this very finding and must name the phantom to describe it — the
     *     "absence disclosed on purpose" case, one level up.
     *
     * @var list<array{file: string, class: string, why: string}>
     */
    private const DECLARED = [
        ['file' => 'docs/development/FINAL-CLOSURE-PACKAGE.md', 'class' => 'CodCollectionEventsStillAbsentTest',
            'why' => 'ABSENCE DISCLOSED ON PURPOSE (2026-12-12) -- the closure package\'s section 10 names this class to record '
                . 'that it was DELETED, by commit 9c452e71f, and why the deletion was right: it was a '
                . '"still absent" test asserting that `cod_collection_events` did not exist, correctly retired '
                . 'when P04-COD-01 created the table. The sentence is evidence that no work was lost on a '
                . 'branch, so rewording away the name would delete the disclosure -- which is this list\'s '
                . 'first declared category, and the reason option (b) does not fit: the citation is not in a '
                . 'docblock that could simply drop it, it is the subject of the sentence.'],
        ['file' => 'app/Services/PlanPurchaseIntent.php', 'class' => 'PlanPurchaseIntentReferenceLimitTest',
            'why' => 'ABSENCE DISCLOSED ON PURPOSE — a docblock whose point is that this test does not exist (a former draft\'s citation, or a renamed file\'s old name); rewording away the name would delete the disclosure.'],
        ['file' => 'app/Services/ProductStockService.php', 'class' => 'StockMovementCoverageTest',
            'why' => 'ABSENCE DISCLOSED ON PURPOSE — a docblock whose point is that this test does not exist (a former draft\'s citation, or a renamed file\'s old name); rewording away the name would delete the disclosure.'],
        ['file' => 'app/Support/Commerce/InventoryFigures.php', 'class' => 'Inv002StockFigureScreenTest',
            'why' => 'ABSENCE DISCLOSED ON PURPOSE — a docblock whose point is that this test does not exist (a former draft\'s citation, or a renamed file\'s old name); rewording away the name would delete the disclosure.'],
        ['file' => 'app/Support/Marketing/MarketingSection.php', 'class' => 'MarketingSectionGateTest',
            'why' => 'ABSENCE DISCLOSED ON PURPOSE — a docblock whose point is that this test does not exist (a former draft\'s citation, or a renamed file\'s old name); rewording away the name would delete the disclosure.'],
        ['file' => 'config/payments.php', 'class' => 'IsTest',
            'why' => 'RECOGNITION FALSE POSITIVE — a payment-gateway response field in Ozow\'s documented hash order, not a class; its spelling is fixed by the provider.'],
        ['file' => 'docs/design-system/evidence/design-e-2026-11-05/README.md', 'class' => 'ContrastTest',
            'why' => 'DATED RECORD — a proposed, former or reported test name in a dated planning, traceability or evidence document; repointing would require guessing which shipped case is meant.'],
        ['file' => 'docs/development/AUDIT-137-FINDINGS-REGISTER.md', 'class' => 'IsTest',
            'why' => 'FINDING-REPORT DISCLOSURE — this document reports GAP-1400 itself and must name the phantom to describe it (absence disclosed on purpose, one level up).'],
        ['file' => 'docs/development/AUDIT-137-FINDINGS-REGISTER.md', 'class' => 'OrderStatusModuleArmFallThroughTest',
            'why' => 'FINDING-REPORT DISCLOSURE — this document reports GAP-1400 itself and must name the phantom to describe it (absence disclosed on purpose, one level up).'],
        ['file' => 'docs/development/AUDIT-137-FINDINGS-REGISTER.md', 'class' => 'OutboundVerificationChannelCensusTest',
            'why' => 'FINDING-REPORT DISCLOSURE — this document reports GAP-1400 itself and must name the phantom to describe it (absence disclosed on purpose, one level up).'],
        ['file' => 'docs/development/FINAL-CLOSURE-PACKAGE.md', 'class' => 'IsTest',
            'why' => 'FINDING-REPORT DISCLOSURE — this document reports GAP-1400 itself and must name the phantom to describe it (absence disclosed on purpose, one level up).'],
        ['file' => 'docs/development/FINAL-CLOSURE-PACKAGE.md', 'class' => 'OrderStatusModuleArmFallThroughTest',
            'why' => 'FINDING-REPORT DISCLOSURE — this document reports GAP-1400 itself and must name the phantom to describe it (absence disclosed on purpose, one level up).'],
        ['file' => 'docs/development/FINAL-CLOSURE-PACKAGE.md', 'class' => 'OutboundVerificationChannelCensusTest',
            'why' => 'FINDING-REPORT DISCLOSURE — this document reports GAP-1400 itself and must name the phantom to describe it (absence disclosed on purpose, one level up).'],
        ['file' => 'docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md', 'class' => 'CodCollectionEventsStillAbsentTest',
            'why' => 'DATED RECORD — a proposed, former or reported test name in a dated planning, traceability or evidence document; repointing would require guessing which shipped case is meant.'],
        ['file' => 'docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md', 'class' => 'CrossReferencedRowsStayOutstandingTest',
            'why' => 'DATED RECORD — a proposed, former or reported test name in a dated planning, traceability or evidence document; repointing would require guessing which shipped case is meant.'],
        ['file' => 'docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md', 'class' => 'NudgeLedgerTest',
            'why' => 'DATED RECORD — a proposed, former or reported test name in a dated planning, traceability or evidence document; repointing would require guessing which shipped case is meant.'],
        ['file' => 'docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md', 'class' => 'PlatformAssetsAreLocalTest',
            'why' => 'SYNTHETIC / TYPO-LESSON NAME — the deliberate misspelling the browser-harness-ownership census is built around; the real class PlatformSiteAssetsAreLocalTest is named beside it at every site.'],
        ['file' => 'docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md', 'class' => 'ShopperMessagingDuplicationTest',
            'why' => 'DATED RECORD — a proposed, former or reported test name in a dated planning, traceability or evidence document; repointing would require guessing which shipped case is meant.'],
        ['file' => 'docs/development/OWNER-DECISION-PACKAGE.md', 'class' => 'OperatorDashboardRankingsCountSettledOnlyTest',
            'why' => 'DATED RECORD — a proposed, former or reported test name in a dated planning, traceability or evidence document; repointing would require guessing which shipped case is meant.'],
        ['file' => 'docs/development/evidence/cited-test-method-corpus-triage-2026-12-02.md', 'class' => 'AdminListEndpointAuthTest',
            'why' => 'TRIAGE EVIDENCE — the sibling method-census\'s dated triage names this absent specification class as its subject; editing the record to rename it would falsify the measurement.'],
        ['file' => 'docs/development/evidence/cited-test-method-corpus-triage-2026-12-02.md', 'class' => 'AdminListRouteAuthTest',
            'why' => 'TRIAGE EVIDENCE — the sibling method-census\'s dated triage names this absent specification class as its subject; editing the record to rename it would falsify the measurement.'],
        ['file' => 'docs/development/evidence/cited-test-method-corpus-triage-2026-12-02.md', 'class' => 'ApiLogRedactionTest',
            'why' => 'TRIAGE EVIDENCE — the sibling method-census\'s dated triage names this absent specification class as its subject; editing the record to rename it would falsify the measurement.'],
        ['file' => 'docs/development/evidence/cited-test-method-corpus-triage-2026-12-02.md', 'class' => 'ApiThrottleTest',
            'why' => 'TRIAGE EVIDENCE — the sibling method-census\'s dated triage names this absent specification class as its subject; editing the record to rename it would falsify the measurement.'],
        ['file' => 'docs/development/evidence/cited-test-method-corpus-triage-2026-12-02.md', 'class' => 'ChangeStoreOwnershipTest',
            'why' => 'TRIAGE EVIDENCE — the sibling method-census\'s dated triage names this absent specification class as its subject; editing the record to rename it would falsify the measurement.'],
        ['file' => 'docs/development/evidence/cited-test-method-corpus-triage-2026-12-02.md', 'class' => 'CheckoutTamperingTest',
            'why' => 'TRIAGE EVIDENCE — the sibling method-census\'s dated triage names this absent specification class as its subject; editing the record to rename it would falsify the measurement.'],
        ['file' => 'docs/development/evidence/cited-test-method-corpus-triage-2026-12-02.md', 'class' => 'CurrencyConversionTest',
            'why' => 'TRIAGE EVIDENCE — the sibling method-census\'s dated triage names this absent specification class as its subject; editing the record to rename it would falsify the measurement.'],
        ['file' => 'docs/development/evidence/cited-test-method-corpus-triage-2026-12-02.md', 'class' => 'CustomerSoftDeleteTest',
            'why' => 'TRIAGE EVIDENCE — the sibling method-census\'s dated triage names this absent specification class as its subject; editing the record to rename it would falsify the measurement.'],
        ['file' => 'docs/development/evidence/cited-test-method-corpus-triage-2026-12-02.md', 'class' => 'DeliverySyriaRouteInventoryTest',
            'why' => 'TRIAGE EVIDENCE — the sibling method-census\'s dated triage names this absent specification class as its subject; editing the record to rename it would falsify the measurement.'],
        ['file' => 'docs/development/evidence/cited-test-method-corpus-triage-2026-12-02.md', 'class' => 'DeliverySyriaStatusAuthTest',
            'why' => 'TRIAGE EVIDENCE — the sibling method-census\'s dated triage names this absent specification class as its subject; editing the record to rename it would falsify the measurement.'],
        ['file' => 'docs/development/evidence/cited-test-method-corpus-triage-2026-12-02.md', 'class' => 'MerchantOrderTotalTest',
            'why' => 'TRIAGE EVIDENCE — the sibling method-census\'s dated triage names this absent specification class as its subject; editing the record to rename it would falsify the measurement.'],
        ['file' => 'docs/development/evidence/cited-test-method-corpus-triage-2026-12-02.md', 'class' => 'ModelHasTableTest',
            'why' => 'TRIAGE EVIDENCE — the sibling method-census\'s dated triage names this absent specification class as its subject; editing the record to rename it would falsify the measurement.'],
        ['file' => 'docs/development/evidence/cited-test-method-corpus-triage-2026-12-02.md', 'class' => 'NoHardcodedSecretsTest',
            'why' => 'TRIAGE EVIDENCE — the sibling method-census\'s dated triage names this absent specification class as its subject; editing the record to rename it would falsify the measurement.'],
        ['file' => 'docs/development/evidence/cited-test-method-corpus-triage-2026-12-02.md', 'class' => 'OrderConcurrencyTest',
            'why' => 'TRIAGE EVIDENCE — the sibling method-census\'s dated triage names this absent specification class as its subject; editing the record to rename it would falsify the measurement.'],
        ['file' => 'docs/development/evidence/cited-test-method-corpus-triage-2026-12-02.md', 'class' => 'OrderCurrencySnapshotTest',
            'why' => 'TRIAGE EVIDENCE — the sibling method-census\'s dated triage names this absent specification class as its subject; editing the record to rename it would falsify the measurement.'],
        ['file' => 'docs/development/evidence/cited-test-method-corpus-triage-2026-12-02.md', 'class' => 'OrderFinancialWriteTest',
            'why' => 'TRIAGE EVIDENCE — the sibling method-census\'s dated triage names this absent specification class as its subject; editing the record to rename it would falsify the measurement.'],
        ['file' => 'docs/development/evidence/cited-test-method-corpus-triage-2026-12-02.md', 'class' => 'OrderMoneyPrecisionTest',
            'why' => 'TRIAGE EVIDENCE — the sibling method-census\'s dated triage names this absent specification class as its subject; editing the record to rename it would falsify the measurement.'],
        ['file' => 'docs/development/evidence/cited-test-method-corpus-triage-2026-12-02.md', 'class' => 'OrderNoteAuthTest',
            'why' => 'TRIAGE EVIDENCE — the sibling method-census\'s dated triage names this absent specification class as its subject; editing the record to rename it would falsify the measurement.'],
        ['file' => 'docs/development/evidence/cited-test-method-corpus-triage-2026-12-02.md', 'class' => 'RouteInventoryTest',
            'why' => 'TRIAGE EVIDENCE — the sibling method-census\'s dated triage names this absent specification class as its subject; editing the record to rename it would falsify the measurement.'],
        ['file' => 'docs/development/evidence/cited-test-method-corpus-triage-2026-12-02.md', 'class' => 'SecretHygieneTest',
            'why' => 'TRIAGE EVIDENCE — the sibling method-census\'s dated triage names this absent specification class as its subject; editing the record to rename it would falsify the measurement.'],
        ['file' => 'docs/development/evidence/cited-test-method-corpus-triage-2026-12-02.md', 'class' => 'StoreResetPasswordTest',
            'why' => 'TRIAGE EVIDENCE — the sibling method-census\'s dated triage names this absent specification class as its subject; editing the record to rename it would falsify the measurement.'],
        ['file' => 'docs/development/evidence/cited-test-method-corpus-triage-2026-12-02.md', 'class' => 'UserMassAssignmentTest',
            'why' => 'TRIAGE EVIDENCE — the sibling method-census\'s dated triage names this absent specification class as its subject; editing the record to rename it would falsify the measurement.'],
        ['file' => 'docs/development/evidence/cited-test-method-corpus-triage-2026-12-02.md', 'class' => 'UsersPlanIdTypeTest',
            'why' => 'TRIAGE EVIDENCE — the sibling method-census\'s dated triage names this absent specification class as its subject; editing the record to rename it would falsify the measurement.'],
        ['file' => 'docs/development/handover/lane-reports-2026-12-06/a18203d4d9a662ccb.md', 'class' => 'ZzzMendelMergeCensusProbeTest',
            'why' => 'FROZEN HANDOVER TRANSCRIPT preserved 2026-12-06 at the account transfer; model output, never edited, so the name is declared rather than reworded.'],
        ['file' => 'docs/development/handover/lane-reports-2026-12-06/a31935c718acfad11.md', 'class' => 'D05HoldBindingScreenTest',
            'why' => 'FROZEN HANDOVER TRANSCRIPT preserved 2026-12-06 at the account transfer; model output, never edited, so the name is declared rather than reworded.'],
        ['file' => 'docs/development/handover/lane-reports-2026-12-06/ab116b115339418e0.md', 'class' => 'PlatformAssetsAreLocalTest',
            'why' => 'FROZEN HANDOVER TRANSCRIPT preserved 2026-12-06 at the account transfer; model output, never edited, so the name is declared rather than reworded.'],
        ['file' => 'docs/development/phase-1/01-SAFE-BASELINE.md', 'class' => 'SecretHygieneTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/01-SAFE-BASELINE.md', 'class' => 'SomeFeatureTest',
            'why' => 'WORKED EXAMPLE — an illustrative class inside a fenced code block, not a real class.'],
        ['file' => 'docs/development/phase-1/01-SAFE-BASELINE.md', 'class' => 'StorageSkeletonTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/02-P0-SECURITY-REVALIDATION.md', 'class' => 'AdminListEndpointAuthTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/02-P0-SECURITY-REVALIDATION.md', 'class' => 'ApiLogRedactionTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/02-P0-SECURITY-REVALIDATION.md', 'class' => 'ApiThrottleTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/02-P0-SECURITY-REVALIDATION.md', 'class' => 'DebugModeTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/02-P0-SECURITY-REVALIDATION.md', 'class' => 'DeliverySyriaStatusAuthTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/02-P0-SECURITY-REVALIDATION.md', 'class' => 'LoginThrottleTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/02-P0-SECURITY-REVALIDATION.md', 'class' => 'NoHardcodedSecretsTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/02-P0-SECURITY-REVALIDATION.md', 'class' => 'RegistrationPrivilegeTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/02-P0-SECURITY-REVALIDATION.md', 'class' => 'RouteInventoryTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/02-P0-SECURITY-REVALIDATION.md', 'class' => 'SecretHygieneTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/02-P0-SECURITY-REVALIDATION.md', 'class' => 'StoreResetPasswordTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/02-P0-SECURITY-REVALIDATION.md', 'class' => 'UserMassAssignmentTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/03-DATABASE-RECOVERY-PLAN.md', 'class' => 'CheckoutTamperingTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/03-DATABASE-RECOVERY-PLAN.md', 'class' => 'CurrencyConversionTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/03-DATABASE-RECOVERY-PLAN.md', 'class' => 'DeclaredSchemaTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/03-DATABASE-RECOVERY-PLAN.md', 'class' => 'FromZeroParityTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/03-DATABASE-RECOVERY-PLAN.md', 'class' => 'MerchantOrderTotalTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/03-DATABASE-RECOVERY-PLAN.md', 'class' => 'ModelHasTableTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/03-DATABASE-RECOVERY-PLAN.md', 'class' => 'OrderConcurrencyTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/03-DATABASE-RECOVERY-PLAN.md', 'class' => 'OrderFinancialWriteTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/03-DATABASE-RECOVERY-PLAN.md', 'class' => 'PaymeraAmountTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/03-DATABASE-RECOVERY-PLAN.md', 'class' => 'PaymeraCallbackTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/03-DATABASE-RECOVERY-PLAN.md', 'class' => 'WholesalePriceParseTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'AdminListEndpointAuthTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'AdminListRouteAuthTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'AnonymousErrorShapeTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'ApiLogRedactionTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'ApiThrottleTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'CartPricePrecisionTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'ChangeStoreOwnershipTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'CheckoutTamperingTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'CurrencyConversionTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'CustomAuthGateTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'CustomerSoftDeleteTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'DebugModeTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'DeliverySyriaStatusAuthTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'FinanceAuthorizationTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'FromZeroParityTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'GuestCartShippingPrecisionTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'LoginThrottleTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'MerchantOrderTotalTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'ModelHasTableTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'NoHardcodedSecretsTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'OrderConcurrencyTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'OrderCurrencySnapshotTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'OrderFinancialWriteTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'OrderMoneyPrecisionTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'OrderNoteAuthTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'PaymeraAmountTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'PaymeraCallbackTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'RouteInventoryTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'SecretHygieneTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'StorageSkeletonTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'StoreResetPasswordTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'UserMassAssignmentTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'UsersPlanIdTypeTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'ViewUsedCouponScopingTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'WebRootHygieneTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md', 'class' => 'WholesalePriceParseTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/05-REGRESSION-TEST-PLAN.md', 'class' => 'AdminListRouteAuthTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/05-REGRESSION-TEST-PLAN.md', 'class' => 'ApiLogRedactionTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/05-REGRESSION-TEST-PLAN.md', 'class' => 'ApiThrottleTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/05-REGRESSION-TEST-PLAN.md', 'class' => 'ChangeStoreOwnershipTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/05-REGRESSION-TEST-PLAN.md', 'class' => 'CheckoutTamperingTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/05-REGRESSION-TEST-PLAN.md', 'class' => 'CrossTenantDenialMatrixTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/05-REGRESSION-TEST-PLAN.md', 'class' => 'CurrencyConversionTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/05-REGRESSION-TEST-PLAN.md', 'class' => 'CustomAuthGateTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/05-REGRESSION-TEST-PLAN.md', 'class' => 'CustomerSoftDeleteTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/05-REGRESSION-TEST-PLAN.md', 'class' => 'DebugModeTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/05-REGRESSION-TEST-PLAN.md', 'class' => 'DeliverySyriaStatusAuthTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/05-REGRESSION-TEST-PLAN.md', 'class' => 'FinanceAuthorizationTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/05-REGRESSION-TEST-PLAN.md', 'class' => 'FromZeroParityTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/05-REGRESSION-TEST-PLAN.md', 'class' => 'GuestCartShippingPrecisionTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/05-REGRESSION-TEST-PLAN.md', 'class' => 'LoginThrottleTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/05-REGRESSION-TEST-PLAN.md', 'class' => 'MerchantOrderTotalTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/05-REGRESSION-TEST-PLAN.md', 'class' => 'NoHardcodedSecretsTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/05-REGRESSION-TEST-PLAN.md', 'class' => 'OrderConcurrencyTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/05-REGRESSION-TEST-PLAN.md', 'class' => 'OrderCurrencySnapshotTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/05-REGRESSION-TEST-PLAN.md', 'class' => 'OrderFinancialWriteTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/05-REGRESSION-TEST-PLAN.md', 'class' => 'OrderMoneyPrecisionTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/05-REGRESSION-TEST-PLAN.md', 'class' => 'OrderNoteAuthTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/05-REGRESSION-TEST-PLAN.md', 'class' => 'PaymentStatusTransitionTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/05-REGRESSION-TEST-PLAN.md', 'class' => 'PaymeraAmountTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/05-REGRESSION-TEST-PLAN.md', 'class' => 'PublicRouteExposureTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/05-REGRESSION-TEST-PLAN.md', 'class' => 'RouteInventoryTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/05-REGRESSION-TEST-PLAN.md', 'class' => 'SecretHygieneTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/05-REGRESSION-TEST-PLAN.md', 'class' => 'StorageSkeletonTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/05-REGRESSION-TEST-PLAN.md', 'class' => 'StoreResetPasswordTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/05-REGRESSION-TEST-PLAN.md', 'class' => 'UserImpersonationTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/05-REGRESSION-TEST-PLAN.md', 'class' => 'UserMassAssignmentTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/05-REGRESSION-TEST-PLAN.md', 'class' => 'ViewUsedCouponScopingTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/05-REGRESSION-TEST-PLAN.md', 'class' => 'WebRootHygieneTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/06-COMPATIBILITY-AND-ROLLBACK.md', 'class' => 'AdminListEndpointAuthTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/06-COMPATIBILITY-AND-ROLLBACK.md', 'class' => 'AdminListRouteAuthTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/06-COMPATIBILITY-AND-ROLLBACK.md', 'class' => 'ApiLogRedactionTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/06-COMPATIBILITY-AND-ROLLBACK.md', 'class' => 'ApiThrottleTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/06-COMPATIBILITY-AND-ROLLBACK.md', 'class' => 'ChangeStoreOwnershipTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/06-COMPATIBILITY-AND-ROLLBACK.md', 'class' => 'CheckoutTamperingTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/06-COMPATIBILITY-AND-ROLLBACK.md', 'class' => 'ContractFixtureTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/06-COMPATIBILITY-AND-ROLLBACK.md', 'class' => 'DeliverySyriaRouteInventoryTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/06-COMPATIBILITY-AND-ROLLBACK.md', 'class' => 'DeliverySyriaStatusAuthTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/06-COMPATIBILITY-AND-ROLLBACK.md', 'class' => 'NoHardcodedSecretsTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/06-COMPATIBILITY-AND-ROLLBACK.md', 'class' => 'OrderConcurrencyTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/06-COMPATIBILITY-AND-ROLLBACK.md', 'class' => 'OrderFinancialWriteTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/06-COMPATIBILITY-AND-ROLLBACK.md', 'class' => 'OrderMoneyPrecisionTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/06-COMPATIBILITY-AND-ROLLBACK.md', 'class' => 'OrderNoteAuthTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/06-COMPATIBILITY-AND-ROLLBACK.md', 'class' => 'PaymeraAmountTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/06-COMPATIBILITY-AND-ROLLBACK.md', 'class' => 'RouteInventoryTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/06-COMPATIBILITY-AND-ROLLBACK.md', 'class' => 'SecretHygieneTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/06-COMPATIBILITY-AND-ROLLBACK.md', 'class' => 'StoreResetPasswordTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/06-COMPATIBILITY-AND-ROLLBACK.md', 'class' => 'UserMassAssignmentTest',
            'why' => 'DATED PHASE-1A SPECIFICATION (2026-10-11, front matter "NOTHING HAS BEEN IMPLEMENTED") — a proposed test name, a specification not a citation; where it shipped, the live class is named beside it in the document.'],
        ['file' => 'docs/development/phase-1/PHASE-01-CLOSURE-EXECUTION.md', 'class' => 'CodCollectionEventsStillAbsentTest',
            'why' => 'DATED RECORD — a proposed, former or reported test name in a dated planning, traceability or evidence document; repointing would require guessing which shipped case is meant.'],
        ['file' => 'docs/development/phase-2.5/PHASE-2.5-DECISION-REGISTER.md', 'class' => 'ZzScratchStockSortProbeTest',
            'why' => 'DATED RECORD — a proposed, former or reported test name in a dated planning, traceability or evidence document; repointing would require guessing which shipped case is meant.'],
        ['file' => 'docs/development/phase-2.5/PHASE-2.5-REMAINING-AREAS-WORKLIST.md', 'class' => 'MenuEditorMutationRosterIsLiveTest',
            'why' => 'DATED RECORD — a proposed, former or reported test name in a dated planning, traceability or evidence document; repointing would require guessing which shipped case is meant.'],
        ['file' => 'docs/development/phase-2/E14-GATEWAY-MATRIX-2026-10-31.md', 'class' => 'E14PaymentWallProbeTest',
            'why' => 'DATED RECORD — a proposed, former or reported test name in a dated planning, traceability or evidence document; repointing would require guessing which shipped case is meant.'],
        ['file' => 'docs/development/phase-2/PHASE-02-COVERAGE-AUDIT-2026-10-25.md', 'class' => 'PaymentGatewayValidationIsDeadTest',
            'why' => 'DATED RECORD — a proposed, former or reported test name in a dated planning, traceability or evidence document; repointing would require guessing which shipped case is meant.'],
        ['file' => 'docs/development/phase-2/PHASE-02-TASK-LEDGER.md', 'class' => 'PaymentGatewayValidationIsDeadTest',
            'why' => 'DATED RECORD — a proposed, former or reported test name in a dated planning, traceability or evidence document; repointing would require guessing which shipped case is meant.'],
        ['file' => 'docs/development/phase-2/PHASE-02-TEST-EVIDENCE.md', 'class' => 'CodCollectionEventsStillAbsentTest',
            'why' => 'DATED RECORD — a proposed, former or reported test name in a dated planning, traceability or evidence document; repointing would require guessing which shipped case is meant.'],
        ['file' => 'docs/development/phase-3/PHASE-03-BROWSER-HARNESS-DISPOSITION.md', 'class' => 'PlatformAssetsAreLocalTest',
            'why' => 'SYNTHETIC / TYPO-LESSON NAME — the deliberate misspelling the browser-harness-ownership census is built around; the real class PlatformSiteAssetsAreLocalTest is named beside it at every site.'],
        ['file' => 'docs/development/phase-3/PHASE-03-DOCS-EDITORIAL-WORKFLOW.md', 'class' => 'ArticleVideoWalkthroughTest',
            'why' => 'DATED RECORD — a proposed, former or reported test name in a dated planning, traceability or evidence document; repointing would require guessing which shipped case is meant.'],
        ['file' => 'docs/development/phase-4/findings/cart.md', 'class' => 'AbandonedDestroyStorelessCallerTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/cart.md', 'class' => 'CartQuantityUnknownVariantTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/cart.md', 'class' => 'CartRemoveStoreResolutionTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/cart.md', 'class' => 'GetTaxDataResolvesProductInSlugStoreTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/cart.md', 'class' => 'GuestBasketSurvivesANewSessionTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/cart.md', 'class' => 'MultiLineFlatCouponTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/cart.md', 'class' => 'StorefrontCartCustomerStoreBindingTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/checkout.md', 'class' => 'CheckoutBillingAddressOwnershipTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/checkout.md', 'class' => 'CheckoutBillingKeyGuardTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/checkout.md', 'class' => 'CheckoutDisabledPaymentMethodTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/checkout.md', 'class' => 'GuestCheckoutBillingRefusalTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/checkout.md', 'class' => 'OrderTotalPlanSourceTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/checkout.md', 'class' => 'UnknownStoreSlugCheckoutPostsFailClosedTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/customer-identity.md', 'class' => 'CheckoutAddressGeographyTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/customer-identity.md', 'class' => 'GuestCheckoutBillingRefusalTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/flutter-contract.md', 'class' => 'AdminApiCustomerSurfacePermissionTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/flutter-contract.md', 'class' => 'AdminApiExceptionMessageDisclosureTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/flutter-contract.md', 'class' => 'AdminApiOrderAssignPermissionTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/flutter-contract.md', 'class' => 'ApiCancellationFinancialWalkBackTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/flutter-contract.md', 'class' => 'ApiOrderViewPermissionTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/flutter-contract.md', 'class' => 'ApiReturnTransitionStockTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/flutter-contract.md', 'class' => 'OrderNotePermissionTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/inventory-stock.md', 'class' => 'ProductVariantChoicePathStoreStampTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/order-lifecycle.md', 'class' => 'AdminApiStatusChangeLabelTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/order-lifecycle.md', 'class' => 'AdminApiStatusChangePermissionTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/order-lifecycle.md', 'class' => 'ApiOrderStatusIsServerControlledTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/order-lifecycle.md', 'class' => 'OrderCancelOfferMatchesWriterTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/order-lifecycle.md', 'class' => 'OrderStatusTransitionTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/order-lifecycle.md', 'class' => 'StorefrontOrderCancelControlRendersTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/order-write.md', 'class' => 'ApiOrderWriteAtomicityTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/order-write.md', 'class' => 'CheckoutOrderIntakeIdempotencyTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/order-write.md', 'class' => 'OperatorImplicitStoreOrderWriteTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/order-write.md', 'class' => 'OrderFinancialWalletProvisioningTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/order-write.md', 'class' => 'OrderSaveShippingTotalTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/order-write.md', 'class' => 'OrderWriterPlanResolutionTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/payments-core.md', 'class' => 'PhonePeReturnCredentialSourceTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/payments-gateways.md', 'class' => 'CinetPayNotifyReconciliationTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/payments-gateways.md', 'class' => 'CyberSourceStorefrontInitiatorBlobTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/payments-gateways.md', 'class' => 'PaymentServiceDeadPaypalConfigTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/payments-gateways.md', 'class' => 'PaymentServicePaypalConfigTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/payments-gateways.md', 'class' => 'VerifiedGatewayIsRecordedTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/pricing-discounts.md', 'class' => 'CartCouponSpendGateTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/pricing-discounts.md', 'class' => 'GuestCouponCheckoutRefusalTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/pricing-discounts.md', 'class' => 'ModuleLinePricingSourceTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/refunds-returns.md', 'class' => 'RefundAuditTrailTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/refunds-returns.md', 'class' => 'RefundSettingsAreEnforcedTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/tax-shipping.md', 'class' => 'DeliverySyriaQuoteLoggingTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/tax-shipping.md', 'class' => 'GuestCartShippingPrecisionTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/tax-shipping.md', 'class' => 'NoDebugLoggingInFirstPartyPhpTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/tax-shipping.md', 'class' => 'ShippingQuoteAddressOwnershipTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/tax-shipping.md', 'class' => 'ShippingZoneValidationTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/tax-shipping.md', 'class' => 'StorefrontDeliveryListZoneTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/tax-shipping.md', 'class' => 'TaxMethodPriorityBandingTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-4/findings/tax-shipping.md', 'class' => 'TaxOptionSettingsTenancyTest',
            'why' => 'DATED COMMERCE-FINDINGS RECORD — a proposed or former test name in a dated finding; repointing would require guessing which shipped case is meant, which a wrong citation would present as verified.'],
        ['file' => 'docs/development/phase-5/PHASE-05-MARKETING-MODULE-AUTHENTICATED-ROUTE-INVENTORY.md', 'class' => 'MarketingStatusCellEscapingTest',
            'why' => 'DATED RECORD — a proposed, former or reported test name in a dated planning, traceability or evidence document; repointing would require guessing which shipped case is meant.'],
        ['file' => 'docs/development/phase-5/PHASE-05-P05-09-AUTHENTICATED-ROUTE-INVENTORY.md', 'class' => 'MarketingStatusCellEscapingTest',
            'why' => 'DATED RECORD — a proposed, former or reported test name in a dated planning, traceability or evidence document; repointing would require guessing which shipped case is meant.'],
        ['file' => 'docs/development/phase-6/PHASE-06-DASHBOARD-CARD-LABELS.md', 'class' => 'OperatorDashboardPopularPlanTest',
            'why' => 'DATED RECORD — a proposed, former or reported test name in a dated planning, traceability or evidence document; repointing would require guessing which shipped case is meant.'],
        ['file' => 'docs/development/phase-6/PHASE-06-POPULAR-COUPON-METRIC-RECONCILIATION.md', 'class' => 'OperatorDashboardRankingsCountSettledOnlyTest',
            'why' => 'DATED RECORD — a proposed, former or reported test name in a dated planning, traceability or evidence document; repointing would require guessing which shipped case is meant.'],
        ['file' => 'docs/discovery/04-DATABASE-AND-MULTITENANCY.md', 'class' => 'CrossTenantDenialTest',
            'why' => 'DATED RECORD — a proposed, former or reported test name in a dated planning, traceability or evidence document; repointing would require guessing which shipped case is meant.'],
        ['file' => 'docs/security/P01-ORD-13-GATEWAY-TEST-REQUIREMENTS.md', 'class' => 'IsTest',
            'why' => 'RECOGNITION FALSE POSITIVE — a payment-gateway response field in Ozow\'s documented hash order, not a class; its spelling is fixed by the provider.'],
        ['file' => 'docs/security/P01-SECURITY-WORK-QUEUE.md', 'class' => 'GapProbeTest',
            'why' => 'DATED SECURITY RECORD — a throwaway probe name or documented gateway field in a security queue/requirements note, not a shipped class.'],
        ['file' => 'docs/security/P01-SECURITY-WORK-QUEUE.md', 'class' => 'OrderReturnProbeTest',
            'why' => 'DATED SECURITY RECORD — a throwaway probe name or documented gateway field in a security queue/requirements note, not a shipped class.'],
        ['file' => 'docs/security/P01-SECURITY-WORK-QUEUE.md', 'class' => 'ProductUpdateProbeTest',
            'why' => 'DATED SECURITY RECORD — a throwaway probe name or documented gateway field in a security queue/requirements note, not a shipped class.'],
        ['file' => 'docs/security/P01-SECURITY-WORK-QUEUE.md', 'class' => 'QtyCeilingProbeTest',
            'why' => 'DATED SECURITY RECORD — a throwaway probe name or documented gateway field in a security queue/requirements note, not a shipped class.'],
        ['file' => 'tests/Feature/Documentation/PlatformDocsKeyboardMeasurementTest.php', 'class' => 'PlatformAssetsAreLocalTest',
            'why' => 'SYNTHETIC / TYPO-LESSON NAME — the deliberate misspelling the browser-harness-ownership census is built around; the real class PlatformSiteAssetsAreLocalTest is named beside it at every site.'],
        ['file' => 'tests/Feature/Platform/OperatorDashboardCardLabelsTest.php', 'class' => 'OperatorDashboardPopularPlanTest',
            'why' => 'ABSENCE DISCLOSED ON PURPOSE — a docblock whose point is that this test does not exist (a former draft\'s citation, or a renamed file\'s old name); rewording away the name would delete the disclosure.'],
        ['file' => 'tests/Feature/Saas/OperatorRankingsMirrorF257Test.php', 'class' => 'OperatorDashboardRankingsCountSettledOnlyTest',
            'why' => 'ABSENCE DISCLOSED ON PURPOSE — a docblock whose point is that this test does not exist (a former draft\'s citation, or a renamed file\'s old name); rewording away the name would delete the disclosure.'],
        ['file' => 'tests/Feature/Security/RelayChannelOrderGateTest.php', 'class' => 'ApiStorefrontPrincipalTest',
            'why' => 'ABSENCE DISCLOSED ON PURPOSE — a docblock whose point is that this test does not exist (a former draft\'s citation, or a renamed file\'s old name); rewording away the name would delete the disclosure.'],
        ['file' => 'tests/Feature/Storefront/PlatformDocsArticleRenderTest.php', 'class' => 'DocumentationRendererTest',
            'why' => 'ABSENCE DISCLOSED ON PURPOSE — a docblock whose point is that this test does not exist (a former draft\'s citation, or a renamed file\'s old name); rewording away the name would delete the disclosure.'],
        ['file' => 'tests/Unit/Database/CodCollectionEventsTablePromotedTest.php', 'class' => 'CodCollectionEventsStillAbsentTest',
            'why' => 'ABSENCE DISCLOSED ON PURPOSE — a docblock whose point is that this test does not exist (a former draft\'s citation, or a renamed file\'s old name); rewording away the name would delete the disclosure.'],
        ['file' => 'tests/Unit/Governance/BrowserHarnessOwnershipTest.php', 'class' => 'PlatformAssetsAreLocalTest',
            'why' => 'SYNTHETIC / TYPO-LESSON NAME — the deliberate misspelling the browser-harness-ownership census is built around; the real class PlatformSiteAssetsAreLocalTest is named beside it at every site.'],
        ['file' => 'tests/Unit/Ui/PlatformSiteAssetsAreLocalTest.php', 'class' => 'PlatformAssetsAreLocalTest',
            'why' => 'SYNTHETIC / TYPO-LESSON NAME — the deliberate misspelling the browser-harness-ownership census is built around; the real class PlatformSiteAssetsAreLocalTest is named beside it at every site.'],
    ];

    /** @var array<string, true>|null */
    private static ?array $declared = null;

    // =============================================================================================
    //  PREMISES
    // =============================================================================================

    /** A census that read nothing passes, so the figures are asserted before the verdict. */
    public function test_the_premise_that_the_corpus_and_the_universe_were_actually_read(): void
    {
        $census = $this->census();

        $this->assertGreaterThanOrEqual(self::MIN_CORPUS_CODE_FILES, $census['code_files'],
            'the code corpus collapsed to ' . $census['code_files'] . ' comment-bearing files, '
            . 'against a floor of ' . self::MIN_CORPUS_CODE_FILES . '; this gate would pass having '
            . 'read almost nothing');

        $this->assertGreaterThanOrEqual(self::MIN_CORPUS_DOCS, $census['doc_files'],
            'the documentary corpus holds ' . $census['doc_files'] . ' files, against a floor of '
            . self::MIN_CORPUS_DOCS);

        $this->assertGreaterThanOrEqual(self::MIN_DISTINCT_NAMES_CITED, $census['distinct_names'],
            'only ' . $census['distinct_names'] . ' distinct bare test-class names were cited, '
            . 'against a floor of ' . self::MIN_DISTINCT_NAMES_CITED . '. Either the corpus shrank '
            . 'or the citation pattern stopped matching the way this project writes them — and a '
            . 'census that matches nothing is green for the wrong reason');

        $this->assertGreaterThanOrEqual(self::MIN_DECLARED_CLASSES, count($this->declaredClasses()),
            'the class universe collapsed; every citation would then read as unresolvable');
    }

    /**
     * THE DOCUMENTARY CORPUS IS READ RECURSIVELY — keyed on nesting depth, the shape a non-recursive
     * walk cannot satisfy however large the corpus happens to be.
     */
    public function test_the_premise_that_the_documentary_corpus_is_read_recursively(): void
    {
        $nested = 0;

        foreach ($this->corpusDocFiles() as $path) {
            $relative = str_replace(base_path() . DIRECTORY_SEPARATOR, '', $path);
            if (substr_count(str_replace(DIRECTORY_SEPARATOR, '/', $relative), '/') >= 2) {
                $nested++;
            }
        }

        $this->assertGreaterThanOrEqual(self::MIN_NESTED_CORPUS_DOCS, $nested,
            'only ' . $nested . ' documentary corpus files lie in a SUBDIRECTORY of '
            . self::CORPUS_DOCS . '/, against a floor of ' . self::MIN_NESTED_CORPUS_DOCS
            . '. A one-level pattern produces zero of these, which is how a census comes to read a '
            . 'fraction of its own subject while reporting clean.');
    }

    /** This file is inside its own corpus, so a bad citation written in a comment here fails here. */
    public function test_the_premise_that_this_file_is_itself_inside_the_corpus(): void
    {
        $mine = str_replace(base_path() . DIRECTORY_SEPARATOR, '', __FILE__);

        $seen = array_map(
            fn (string $p): string => str_replace(base_path() . DIRECTORY_SEPARATOR, '', $p),
            $this->corpusCodeFiles()
        );

        $this->assertContains($mine, $seen,
            'this census does not read itself, so a wrong citation in its own docblock would pass');
    }

    /**
     * THE DETECTOR FIRES, AND NOT ON A GOOD CITATION — both directions, built at RUN TIME from
     * fragments so that neither name is written down anywhere this census reads.
     */
    public function test_the_detector_fires_on_an_absent_class_and_not_on_a_present_one(): void
    {
        $present = 'CitedTestClassesExist' . 'Test';          // this file; resolves
        $absent = 'NoClassOfThisName' . 'MostCertainlyTest';  // nothing declares it

        $this->assertSame([], $this->phantomsIn('A line citing `' . $present . '` and more text.'),
            'the detector reported a citation of a class that DOES exist');

        $found = $this->phantomsIn('A line citing `' . $absent . '` and more text.');
        $this->assertSame([$absent], $found,
            'the detector did not notice a citation of a class that does not exist, so the verdict '
            . 'below would be green whatever the corpus says');
    }

    /**
     * A WRAPPED CITATION IS RESCUED BY THE GLUE-JOIN, AND THE RESCUE MAY ONLY EXONERATE.
     *
     * A real class name split across two comment lines must be forgiven; an English word welded onto
     * a would-be identifier must NEVER be turned into an accusation. Both directions are built at
     * run time from fragments.
     */
    public function test_a_wrapped_real_name_is_rescued_but_the_glue_join_cannot_accuse(): void
    {
        $realHead = 'CitedTestClasses';
        $realTail = 'Exist' . 'Test';                         // CitedTestClassesExistTest, wrapped

        $this->assertSame([], $this->phantomsInComment("* a citation of `{$realHead}\n     * {$realTail}` here"),
            'a real class name that wrapped across two comment lines was reported as absent');

        // The glue-join of "...and NudgeLedger\nReadsTest" must not weld "and" onto anything, nor
        // invent a phantom the space-join did not already generate.
        $weld = 'the ledger and ' . 'NudgeLedger';
        $this->assertSame([], $this->phantomsInComment("* {$weld}\n     * ReadsTest drives it"),
            'the glue-join accused a name the space-join never generated — it must only exonerate');
    }

    // =============================================================================================
    //  THE DECLARED SET, BOTH DIRECTIONS
    // =============================================================================================

    public function test_every_declared_entry_is_still_a_phantom_in_the_corpus(): void
    {
        $keys = $this->declaredKeys();
        $seen = $this->census()['declared'];

        $this->assertNotEmpty($keys, 'the declared set is empty, so this assertion checks nothing');

        foreach (array_keys($keys) as $key) {
            $this->assertContains($key, $seen,
                'the declared non-defect `' . $key . '` is no longer a phantom citation in the '
                . 'corpus. If the citation was repaired or removed, DELETE its entry from DECLARED '
                . 'in the same change — a declaration nobody prunes is how an accepted set turns '
                . 'into the parking space CLAUDE.md names outright. If the file moved, re-key it.');
        }

        $this->assertSame(count($keys), count($seen),
            'the census matched ' . count($seen) . ' declared sites against ' . count($keys)
            . ' declarations, so a declaration is matched by more than one site or by none');
    }

    // =============================================================================================
    //  THE VERDICT
    // =============================================================================================

    public function test_every_cited_bare_test_class_exists_or_is_a_declared_non_defect(): void
    {
        $findings = $this->census()['findings'];

        $this->assertSame([], $findings,
            count($findings) . " bare test-class citation(s) name a class that does not exist.\n"
            . "A citation of a test is load-bearing: a reader checks a claim by reading the test it\n"
            . "names. One that names nothing sends them away believing the claim is unproven. FIX IT\n"
            . "ONE OF THESE THREE WAYS, never by relaxing this test:\n"
            . "  (a) the test was RENAMED: cite the real class. Grep for the BEHAVIOUR the sentence\n"
            . "      describes, not the old name, and re-read the sentence — a rename often means\n"
            . "      the behaviour changed, so the sentence may be wrong and not only the name.\n"
            . "  (b) the sentence is ABOUT a test that does not exist (removed, or proposed): say so\n"
            . "      and keep it OUT of the `<Name>Test` citation shape.\n"
            . "  (c) it is a genuine non-defect (a config field, a fixture, a frozen transcript, a\n"
            . "      dated specification, a report OF this finding): add it to DECLARED, per name,\n"
            . "      with a reason. Guessing a real class instead is worse — a wrong citation reads\n"
            . "      as verified.\n\n"
            . implode("\n", $findings));
    }

    // =============================================================================================
    //  THE CENSUS — a faithful port of tests/Support/bin/census-cited-test-classes.php
    // =============================================================================================

    /** @return array{findings: list<string>, declared: list<string>, code_files:int, doc_files:int, distinct_names:int} */
    private function census(): array
    {
        $declaredKeys = $this->declaredKeys();

        $cites = [];            // name => ['ok'=>[file=>true], 'phantom'=>[file=>true]]
        $codeFiles = 0;

        foreach ($this->corpusCodeFiles() as $path) {
            $codeFiles++;
            $relative = $this->relative($path);
            foreach ($this->commentsOf($path) as $comment) {
                $this->harvest($comment, $relative, $cites);
            }
        }

        $docFiles = 0;
        foreach ($this->corpusDocFiles() as $path) {
            $docFiles++;
            $this->harvest((string) file_get_contents($path), $this->relative($path), $cites);
        }

        $findings = [];
        $declaredSeen = [];

        foreach ($cites as $name => $buckets) {
            if (isset($buckets['ok'])) {
                continue;                                     // resolves somewhere — safe
            }
            foreach (array_keys($buckets['phantom']) as $file) {
                $key = $file . '|' . $name;
                if (isset($declaredKeys[$key])) {
                    $declaredSeen[] = $key;
                    continue;
                }
                $findings[] = $file . '  —  `' . $name . '` names a class nothing declares under '
                    . implode('/, ', self::DECLARATION_DIRS) . '/';
            }
        }

        sort($findings);

        return [
            'findings' => $findings,
            'declared' => array_values(array_unique($declaredSeen)),
            'code_files' => $codeFiles,
            'doc_files' => $docFiles,
            'distinct_names' => count($cites),
        ];
    }

    /**
     * GENERATE candidates from the space-joined text; RESCUE a wrapped name from the glue-joined
     * text. The glue-join may only exonerate, never accuse.
     *
     * @param array<string, array<string, array<string, true>>> $cites
     */
    private function harvest(string $text, string $where, array &$cites): void
    {
        $clean = array_map(
            static fn (string $line): string => (string) preg_replace('{^\s*(/\*+|\*+/?|//|#|>)\s?}', '', $line),
            preg_split('/\R/', $text) ?: []
        );

        $spaced = implode(' ', $clean);
        $glued = implode('', $clean);

        if (! preg_match_all(
            '/(?<![\\\\\w$>-])(?:[A-Z][A-Za-z0-9_]*\\\\)*([A-Z][A-Za-z0-9_]*Test)(?!::)\b/',
            $spaced,
            $hits
        )) {
            return;
        }

        $declared = $this->declaredClasses();

        foreach ($hits[1] as $name) {
            if (isset($declared[$name])) {
                $cites[$name]['ok'][$where] = true;
                continue;
            }

            foreach (array_keys($declared) as $real) {
                if (str_contains($real, $name) && str_contains($glued, $real)) {
                    $cites[$name]['ok'][$where] = true;           // a real name wrapped to look like this
                    continue 2;
                }
            }

            $cites[$name]['phantom'][$where] = true;
        }
    }

    /** The phantom names found in one synthetic line of prose (markdown read whole). */
    private function phantomsIn(string $text): array
    {
        $cites = [];
        $this->harvest($text, 'synthetic', $cites);

        return $this->onlyPhantoms($cites);
    }

    /** The phantom names found when a snippet is read as a PHP comment (so markers are stripped). */
    private function phantomsInComment(string $comment): array
    {
        $cites = [];
        $this->harvest($comment, 'synthetic', $cites);

        return $this->onlyPhantoms($cites);
    }

    /** @return list<string> */
    private function onlyPhantoms(array $cites): array
    {
        $out = [];
        foreach ($cites as $name => $buckets) {
            if (! isset($buckets['ok'])) {
                $out[] = $name;
            }
        }
        sort($out);

        return $out;
    }

    /** @return array<string, string> file|class => why */
    private function declaredKeys(): array
    {
        $out = [];
        foreach (self::DECLARED as $entry) {
            $out[$entry['file'] . '|' . $entry['class']] = $entry['why'];
        }

        return $out;
    }

    /** @return array<string, true> every declared class, keyed by FILE BASENAME (as the instrument). */
    private function declaredClasses(): array
    {
        if (self::$declared !== null) {
            return self::$declared;
        }

        $out = [];
        foreach (self::DECLARATION_DIRS as $dir) {
            foreach ($this->filesIn(base_path($dir), 'php') as $path) {
                $out[basename($path, '.php')] = true;
            }
        }

        return self::$declared = $out;
    }

    /** @return list<string> */
    private function corpusCodeFiles(): array
    {
        $out = [];
        foreach (self::CODE_DIRS as $dir) {
            foreach ($this->filesIn(base_path($dir), 'php') as $path) {
                $out[] = $path;
            }
        }

        return $out;
    }

    /** @return list<string> */
    private function corpusDocFiles(): array
    {
        return $this->filesIn(base_path(self::CORPUS_DOCS), self::CORPUS_DOC_EXTENSION);
    }

    /** @return list<string> the text of every comment in a PHP file. */
    private function commentsOf(string $path): array
    {
        $out = [];
        foreach (token_get_all((string) file_get_contents($path)) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                $out[] = $token[1];
            }
        }

        return $out;
    }

    private function relative(string $path): string
    {
        return str_replace(DIRECTORY_SEPARATOR, '/', str_replace(base_path() . DIRECTORY_SEPARATOR, '', $path));
    }

    /**
     * ONE recursive walk, used for both halves of the corpus and for the declared universe — a
     * second traversal is the duplicated-scanner hazard CLAUDE.md §3 records.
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
