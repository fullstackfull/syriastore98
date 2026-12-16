<?php

namespace Tests\Unit\Governance;

use App\Support\Docs\DocumentationRenderer;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * THE GAP REGISTER DID NOT RENDER AS A TABLE, AND NO SOURCE CENSUS COULD HAVE SEEN IT.
 * =================================================================================================
 *
 * Measured 2026-12-16 on `docs/development/MASTER-PLAN-GAP-REGISTER.md`: of its **614** distinct
 * `` | `GAP-nnn` `` rows, only **221** reached a `<td>`. The other **393 — sixty-four per cent of
 * the project's gap ledger — reached the reader as literal pipe-separated text.** Two contiguous
 * runs of rows (19 rows, then 375) had no header-and-delimiter pair above them, so CommonMark read
 * each run as a paragraph: every `|` stayed literal and every row ran into the next. Six lines
 * (a blank, a header and a delimiter, twice) took it to **614 of 614 in a cell and 0 literal**,
 * `<tr>` from 257 to 653.
 *
 * **WHY THIS IS A TEST AND NOT A ONE-OFF REPAIR.** `CLAUDE.md` records the rule the defect broke:
 * *a census over source is a census of a different document than the reader gets — read the
 * RENDERER.* Every instrument this repository points at the register reads its SOURCE: the
 * consistency gate, the traceability cross-check, the cited-id gate, the disposition generators.
 * All of them parse `^\| ` lines with a regex, so all of them were perfectly happy — the rows were
 * well-formed, they simply were not in a table. A document can satisfy every gate written about it
 * and still be unreadable, and the only way to catch that is to render it and look at the DOM.
 *
 * **THE RENDERER IS THE PRODUCT'S OWN, DELIBERATELY.** `DocumentationRenderer::html()` carries this
 * repository's CommonMark options (`html_input => strip`, `allow_unsafe_links => false`). A second
 * copy of that configuration here would be the duplicated-figure hazard this file's own project
 * records eleven times: the copy would drift, and the drift would make this gate measure a document
 * nobody reads. **One honest limitation:** the register is also read on GitHub, whose GFM is not
 * byte-identical to this converter. The *structural* defect is the same in both — a table needs a
 * delimiter row in every GFM implementation — but a difference in some other detail would be
 * invisible here, and this gate does not claim otherwise.
 *
 * **THE DECLARED SET IS ASSERTED IN BOTH DIRECTIONS.** A file absent from `DECLARED_BROKEN` must
 * have ZERO ids outside a cell. A file present must have EXACTLY the declared number — so a
 * REPAIR fails this gate until its entry is corrected or deleted, which is the only way a debt
 * register stays honest. The same rule `CitedTestMethodsExistTest` states for its own declarations:
 * when the thing is fixed, DELETE the line; do not leave a discharged entry behind.
 *
 * The 55 files below hold 110 such ids between them and were NOT repaired in the change that fixed
 * the register — they are other documents' authors' and a separate slice's work, and repairing 55
 * files blind, in the change that found them, is how a sweep becomes its own defect. They are
 * declared so that nothing NEW joins them silently.
 */
class DocumentationTablesReachTheReaderTest extends TestCase
{
    /** A row opening with a backticked id: the shape every register and matrix in `docs/` uses. */
    private const ROW_ID = '/^\| `([A-Za-z0-9][A-Za-z0-9\-\.]*)`/m';

    /**
     * path => how many of its row ids do NOT reach a `<td>`, measured 2026-12-16.
     *
     * NOT a licence to add to. Each entry is a document whose rows a reader gets as literal text.
     */
    private const DECLARED_BROKEN = [
        'docs/BUILD-REPRODUCIBILITY.md' => 1,
        'docs/development/AUDIT-137-FINDINGS-REGISTER.md' => 1,
        'docs/development/IMPLEMENTATION-BACKLOG-2026-12-02.md' => 14,
        'docs/development/MASTER-PLAN-SOURCE-VERIFICATION.md' => 1,
        'docs/development/OWNER-DECISION-BRIEF-2026-12-01.md' => 3,
        'docs/development/PROJECT-STATE.md' => 5,
        'docs/development/REMAINING-ACTION-REGISTER.md' => 1,
        'docs/development/evidence/inv-004-inv-006-oversell-optin-2026-12-01.md' => 1,
        'docs/development/evidence/p03-a02-p04-fl-02-classification-2026-12-01.md' => 1,
        'docs/development/evidence/p04-p7-01-p8-02-p8-03-classification-2026-12-01.md' => 4,
        'docs/development/lynomia-integration/PHASE-6-COMPLETION-REPORT.md' => 3,
        'docs/development/lynomia-integration/PHASE-7-PREREQUISITES.md' => 1,
        'docs/development/master-plan/DECISION-ID-REGISTER.md' => 1,
        'docs/development/phase-1/03-DATABASE-RECOVERY-PLAN.md' => 2,
        'docs/development/phase-1/04-INCREMENTAL-IMPLEMENTATION-PLAN.md' => 1,
        'docs/development/phase-1/PR3-DESCRIPTION-ARCHIVE.md' => 7,
        'docs/development/phase-2.5/PHASE-2.5-BRAND-AUDIT.md' => 1,
        'docs/development/phase-2.5/PHASE-2.5-OPEN-OWNER-DECISIONS-2026-11-30.md' => 1,
        'docs/development/phase-2.5/PHASE-2.5-OWNER-VISUAL-CORRECTIONS.md' => 2,
        'docs/development/phase-2.5/PHASE-2.5-REPORT-AR-2026-11-08.md' => 1,
        'docs/development/phase-2.5/PHASE-2.5-VERIFICATION-RESULTS.md' => 4,
        'docs/development/phase-2.5/evidence/web-closure-2026-11-10/README.md' => 2,
        'docs/development/phase-2.5/evidence/web-modals-2026-11-10/README.md' => 2,
        'docs/development/phase-2/PHASE-02-HANDOFF.md' => 2,
        'docs/development/phase-2/PHASE-02-INTEGRATION-READINESS-AR.md' => 1,
        'docs/development/phase-2/PHASE-02-TEST-EVIDENCE.md' => 6,
        'docs/development/phase-3/PHASE-03-DOCS-EDITORIAL-WORKFLOW.md' => 1,
        'docs/development/phase-3/PHASE-03-M1-THREE-THEME-BASELINE.md' => 1,
        'docs/development/phase-3/PHASE-03-M5-OFFICIAL-WEBSITE.md' => 1,
        'docs/development/phase-3/PHASE-03-M7-INTEGRATION.md' => 1,
        'docs/development/phase-3/PHASE-03-MP-01-MULTILINGUAL-SEO.md' => 1,
        'docs/development/phase-3/PHASE-03-SEO-ROLE-DOCS-AND-KEYBOARD-APPEARANCE.md' => 4,
        'docs/development/phase-3/evidence/p03-d03-arabic-typography-2026-12-06/README.md' => 1,
        'docs/development/phase-4/PHASE-04-J39-REFUND-FIGURE-COMPLETION.md' => 1,
        'docs/development/phase-4/PHASE-04-J400-SETTLED-RECOMPUTE-DOOR-DIVERGENCE.md' => 1,
        'docs/development/phase-5/PHASE-05-D6-WIRING-MEASUREMENT.md' => 1,
        'docs/development/phase-5/PHASE-05-MKT-ANA-DISPOSITIONS.md' => 1,
        'docs/development/phase-5/PHASE-05-P05-09-AUTHENTICATED-ROUTE-INVENTORY.md' => 1,
        'docs/development/phase-6/PHASE-06-DISABLED-APPLICATION-BOUNDARY.md' => 1,
        'docs/development/phase-6/PHASE-06-IAM-FAMILY.md' => 2,
        'docs/development/phase-6/PHASE-06-LANGUAGE-CREATE-CONFINEMENT.md' => 1,
        'docs/development/phase-6/PHASE-06-PLATFORM-DECISIONS-W6.md' => 1,
        'docs/development/phase-6/PHASE-06-POPULAR-COUPON-METRIC-RECONCILIATION.md' => 2,
        'docs/development/phase-6/PHASE-06-RECURSIVE-DELETE-CONFINEMENT.md' => 1,
        'docs/development/phase-6/PHASE-06-SAAS-REMEASUREMENT-2026-11-30.md' => 1,
        'docs/security/F146-POS-PAYMENT-TYPE-DATA-INVENTORY.md' => 1,
        'docs/security/F190-UPLOAD-TYPE-RECOMMENDATION.md' => 4,
        'docs/security/HUMAN-REVIEW-GATE.md' => 1,
        'docs/security/J43-DISPOSITION-M-CONTAINMENT.md' => 1,
        'docs/security/P01-LOTTERY-PAYMENT-SELECTION-PROPOSAL.md' => 2,
        'docs/security/P01-SECURITY-WORK-QUEUE.md' => 3,
        'docs/security/P05-PR140-DELETION-AUDIT-DIGEST.md' => 1,
        'docs/security/P1-SEC-55-OUTBOUND-SENDER-CENSUS.md' => 1,
        'docs/security/SECURITY-DIFF-REVIEW-DELETIONS-2026-11-22-B.md' => 1,
        'docs/tooling/SKILL-USAGE-POLICY.md' => 2,
    ];

    /** The register this gate was written for. Zero, and it must stay zero. */
    #[Test]
    public function test_every_row_of_the_gap_register_reaches_the_reader_in_a_table_cell(): void
    {
        $path = 'docs/development/MASTER-PLAN-GAP-REGISTER.md';
        [$declared, $literal] = $this->measure(base_path($path));

        $this->assertGreaterThan(600, $declared,
            'the register declares only ' . $declared . ' id rows; it held 614 when this gate was '
            . 'written, so either the file moved or the row shape changed and this gate is now '
            . 'measuring nothing.');
        $this->assertSame([], $literal,
            count($literal) . ' of the gap register\'s ' . $declared . ' rows render as literal '
            . "pipe-separated text rather than in a table cell.\n"
            . "A run of rows with no `|---|` delimiter above it is read as a paragraph, so every\n"
            . "`|` stays literal. Put a header and a delimiter row above the run.\n"
            . 'First affected: ' . implode(', ', array_slice($literal, 0, 10)));
    }

    /** Nothing new may join the broken set, and a repair must update its entry. */
    #[Test]
    public function test_the_declared_set_of_unrendered_documents_is_exact_in_both_directions(): void
    {
        $undeclared = [];
        $drifted = [];

        foreach ($this->corpus() as $relative => $absolute) {
            [, $literal] = $this->measure($absolute);
            $count = count($literal);
            $declared = self::DECLARED_BROKEN[$relative] ?? 0;

            if ($count === $declared) { continue; }
            if ($declared === 0) { $undeclared[$relative] = $count; continue; }
            $drifted[$relative] = $declared . ' declared, ' . $count . ' measured';
        }

        $this->assertSame([], $undeclared,
            "a document's table rows stopped reaching the reader and nothing declared it.\n"
            . "Put a header and a `|---|` delimiter above the run of rows; do not add it here.\n"
            . json_encode($undeclared, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->assertSame([], $drifted,
            "a declared document's count moved. If you REPAIRED it, delete or correct its entry in\n"
            . "DECLARED_BROKEN in the same change — a debt register that keeps a discharged entry\n"
            . "tells the next reader a repair has not happened when it has.\n"
            . json_encode($drifted, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /**
     * THE DETECTOR ITSELF, PROVED ON A FIXTURE CARRYING BOTH HALVES.
     *
     * Without this, a detector that answered "nothing is broken" for every input would pass the two
     * cases above and read as a clean bill of health. The fixture is the exact shape of the real
     * defect: rows with no delimiter above them, beside the identical rows with one.
     */
    #[Test]
    public function test_the_detector_sees_a_missing_delimiter_and_is_quiet_when_one_is_present(): void
    {
        $rows = "| `ID-1` | first |\n| `ID-2` | second |\n";
        $intact = "| id | note |\n|---|---|\n" . $rows;
        $broken = "Some prose that opens a paragraph.\n" . $rows;

        $this->assertSame([], $this->literalIdsIn($intact),
            'the detector reported a well-formed table as broken, so every quiet answer above is '
            . 'worthless.');
        $this->assertSame(['ID-1', 'ID-2'], $this->literalIdsIn($broken),
            'the detector did not see rows that render as literal text, which is the whole defect.');
    }

    // =============================================================================================

    /** @return array{0:int,1:list<string>} declared row ids, and those not reaching a `<td>` */
    private function measure(string $absolute): array
    {
        $markdown = (string) file_get_contents($absolute);
        preg_match_all(self::ROW_ID, $markdown, $m);

        return [count(array_unique($m[1])), $this->literalIdsIn($markdown)];
    }

    /** @return list<string> */
    private function literalIdsIn(string $markdown): array
    {
        preg_match_all(self::ROW_ID, $markdown, $m);
        $ids = array_values(array_unique($m[1]));
        if ($ids === []) { return []; }

        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        // The encoding hint keeps an Arabic cell legible in the failure message; without it
        // `loadHTML()` assumes ISO-8859-1 and the offender arrives as mojibake.
        $dom->loadHTML('<?xml encoding="UTF-8">' . DocumentationRenderer::html($markdown));
        libxml_clear_errors();

        $inCell = [];
        foreach ($dom->getElementsByTagName('td') as $cell) {
            $text = trim((string) $cell->textContent);
            foreach ($ids as $id) {
                if ($text === $id || str_starts_with($text, $id . ' ') || str_starts_with($text, $id . "\n")) {
                    $inCell[$id] = true;
                }
            }
        }

        return array_values(array_diff($ids, array_keys($inCell)));
    }

    /** @return array<string,string> relative path => absolute path, for every doc with id rows */
    private function corpus(): array
    {
        $found = [];
        $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('docs')));
        foreach ($walk as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'md') { continue; }
            $absolute = $file->getPathname();
            if (! preg_match(self::ROW_ID, (string) file_get_contents($absolute))) { continue; }
            $found[ltrim(str_replace(base_path(), '', $absolute), '/')] = $absolute;
        }
        ksort($found);

        return $found;
    }
}
