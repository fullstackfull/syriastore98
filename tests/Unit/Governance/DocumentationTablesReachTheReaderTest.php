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
 * -------------------------------------------------------------------------------------------
 *
 * **AND THEN THE DECLARED SET WAS RE-MEASURED AND 105 OF ITS 110 IDS REACHED THE READER PERFECTLY
 * WELL. THE DEBT WAS THE INSTRUMENT'S, NOT THE DOCUMENTS'.** This class shipped declaring **55
 * files holding 110 such ids**. Re-measured 2026-12-16 on the same tree, per row rather than per
 * id: **5 ids in 2 files** are genuinely outside every table cell, and the other **105 in 53 files
 * are in one** — the gate could not see them. Two distinct mis-recognitions, both on the axis
 * `CLAUDE.md` names: *a safe-set census has two axes and inverting only the first is not enough —
 * what counts as SAFE, and how the thing is RECOGNISED.* This gate inverted the first correctly
 * (it declares the broken set and asserts it in both directions) and then keyed recognition on one
 * spelling of a cell: *the id, followed by a space.*
 *
 * - **100 ids across 49 files — the row is a `<td>` whose text does not continue with a SPACE.**
 *   `` | `GAP-244`, `GAP-245`, `GAP-247`, `GAP-248` | `` renders a cell reading
 *   `GAP-244, GAP-245, GAP-247, GAP-248`; the old check accepted `=== $id`, `$id . ' '` and
 *   `$id . "\n"`, so a COMMA — or `` | `mayOffer`'s fail-open | ``, or `` | `I10`/`I19` | `` —
 *   read as *"this row never reached the reader"*. Forty-nine documents were declared unreadable
 *   on the strength of a punctuation mark.
 * - **5 ids across 5 files — the row IS the table's header, and the walk never visited `<th>`.**
 *   `` | `code` | directory | sidecar | `` in `PHASE-06-LANGUAGE-CREATE-CONFINEMENT.md` is a
 *   column heading naming what that column varies, which is correct authoring; it reaches the
 *   reader in a `<th>`. Same for `` `main` `` (Arabic readiness), `` `en.json` ``,
 *   `` `letter-spacing` `` and `` `isTrendingChecked` ``.
 *
 * **HOW THE RE-MEASUREMENT WAS PROVED, because "the detector is wrong" is the easiest thing in the
 * world to assert and the hardest to be trusted on.** Each declared row's own source line was
 * rendered ALONE inside a one-column synthetic table — GFM keeps a row's first cell whatever the
 * header's width, so the result is that row's own cell text and nothing else — and then looked for
 * among the real document's cells. For 105 the exact text was present. For 5 it was absent from
 * every `<th>` and `<td>` of the document AND present inside a `<p>` as literal pipe text, which is
 * the defect this class was written for. The two halves agree, and neither is the detector's own
 * prefix rule.
 *
 * **SO THE RECOGNISER NOW MATCHES THE ROW, NOT THE ID**, which is the same correction as citing a
 * METHOD rather than a line: no spelling of a delimiter can fool it, because no delimiter is named.
 * It is also strictly STRONGER than what it replaces, in a way a fixture case below asserts: a
 * `<td>` that merely *starts with* `<id> ` no longer exonerates a row whose own cell is absent from
 * the document. The old rule passes that case and the new one catches it, so this is a correction
 * and not a relaxation — the figure it reports went 110 to 5, and every one of the 105 was checked
 * individually rather than waved through by a looser rule. Cost: one extra conversion per document,
 * measured at 22.7s to 25.7s over the 274 documents of the corpus.
 *
 * **THE TWO REAL DEFECTS, REPAIRED IN THE SAME CHANGE.** `AUDIT-137-FINDINGS-REGISTER.md` carried a
 * stray blank line inside §2.2 that orphaned two rows (`GAP-962` and the TLS residual) from the
 * four-column table whose header they match — the blank was deleted and the rows rejoin it; no
 * header was invented, because the section already has one. `PROJECT-STATE.md`'s BATCH 2 table had
 * five rows that lost the blockquote's `> ` prefix, so they fell out of a table that continues
 * above and below them — the prefix was restored, at **zero line delta**, which matters because
 * that file is the canonical handoff and is cited by line from elsewhere (highest: `:385`).
 *
 * **`DECLARED_BROKEN` IS NOW EMPTY, AND AN EMPTY SET IS NOT A LICENCE TO PARK THE NEXT BROKEN RUN
 * IN IT** — the rule `.github/known-test-outcomes.json`'s two empty declared sets carry. The
 * residual this gate still cannot see is unchanged and small: two rows with identical first cells
 * in one document, one in a table and one not, collapse to the reached one.
 */
class DocumentationTablesReachTheReaderTest extends TestCase
{
    /** A row opening with a backticked id: the shape every register and matrix in `docs/` uses. */
    private const ROW_ID = '/^\| `([A-Za-z0-9][A-Za-z0-9\-\.]*)`/m';

    /** The same shape, anchored for a single line rather than multiline over a whole document. */
    private const ROW_ID_LINE = '/^\| `([A-Za-z0-9][A-Za-z0-9\-\.]*)`/';

    /**
     * path => how many of its row ids do NOT reach a table cell.
     *
     * EMPTY, and measured empty — see the docblock. NOT a licence to add to: a document whose rows
     * a reader gets as literal text is a repair, not a declaration.
     */
    private const DECLARED_BROKEN = [];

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
     * THE DETECTOR ITSELF, PROVED ON FIXTURES CARRYING EVERY SHAPE IT HAS BEEN WRONG ABOUT.
     *
     * Without this, a detector that answered "nothing is broken" for every input would pass the two
     * cases above and read as a clean bill of health. The first pair is the exact shape of the real
     * defect: rows with no delimiter above them, beside the identical rows with one. The rest are
     * the four shapes measured on 2026-12-16, three of which the previous recogniser got wrong in
     * the direction that invents debt, and one of which it got wrong in the direction that hides
     * it.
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

        // A first cell that lists several ids: a comma, not a space, follows the one the row is
        // keyed on. 100 of the 110 ids this class once declared were exactly this.
        $listed = "| id | note |\n|---|---|\n| `ID-3`, `ID-4` | both at once |\n";
        $this->assertSame([], $this->literalIdsIn($listed),
            'a cell listing several ids reaches the reader; reporting it is how 49 well-formed '
            . 'documents came to be declared unreadable.');
        $this->assertSame(['ID-3'], $this->literalIdsIn("Prose.\n| `ID-3`, `ID-4` | both at once |\n"),
            'the same multi-id row with no delimiter above it must still be caught — the fix for '
            . 'the false positive must not cost the true one.');

        // A header row whose first cell is a backticked identifier naming what the column varies.
        // It reaches the reader in a `<th>`, which the old walk never visited.
        $heading = "| `code` | directory |\n|---|---|\n| `ar` | `lang/ar` |\n";
        $this->assertSame([], $this->literalIdsIn($heading),
            'a column heading reaches the reader in a `<th>`; five documents were declared broken '
            . 'for having one.');

        // THE CASE THAT PROVES THIS IS A CORRECTION AND NOT A RELAXATION. The broken run's own
        // cell is absent from the document, but an unrelated cell elsewhere STARTS WITH the id and
        // a space — which satisfied the rule this replaces, so the old detector passed this input.
        $cunning = "| what | note |\n|---|---|\n| a row | `ID-9` extra detail |\n\n"
            . "Prose that opens a paragraph.\n| `ID-9`, `ID-10` | a run with no delimiter above it |\n";
        $this->assertSame(['ID-9'], $this->literalIdsIn($cunning),
            'a row whose own cell is nowhere in the document was exonerated by an unrelated cell '
            . 'that merely starts with its id — the hole the row-keyed recogniser closes.');
    }

    // =============================================================================================

    /** @return array{0:int,1:list<string>} declared row ids, and those not reaching a table cell */
    private function measure(string $absolute): array
    {
        $markdown = (string) file_get_contents($absolute);
        preg_match_all(self::ROW_ID, $markdown, $m);

        return [count(array_unique($m[1])), $this->literalIdsIn($markdown)];
    }

    /**
     * The row ids whose rows reach no table cell.
     *
     * KEYED ON THE ROW, NOT ON A SPELLING OF THE ID. Each row's own source line is rendered alone
     * inside a one-column synthetic table: GFM keeps a row's FIRST cell whatever the header's
     * width and discards the rest, so one conversion yields every row's own cell text in order.
     * A row reached the reader when that exact text is one of the document's own `<th>`/`<td>`
     * texts. No delimiter, prefix or punctuation is named anywhere, so none can be overlooked.
     *
     * @return list<string>
     */
    private function literalIdsIn(string $markdown): array
    {
        $rows = [];
        foreach (explode("\n", $markdown) as $line) {
            if (preg_match(self::ROW_ID_LINE, $line, $m)) { $rows[] = [$m[1], $line]; }
        }
        if ($rows === []) { return []; }

        $synthetic = "| x |\n|---|\n" . implode("\n", array_column($rows, 1)) . "\n";
        $own = $this->cellTexts($synthetic, ['td']);
        $present = $this->cellTexts($markdown, ['th', 'td']);

        $reached = [];
        foreach ($rows as $i => [$id,]) {
            $cell = $own[$i] ?? '';
            if ($cell !== '' && in_array($cell, $present, true)) { $reached[$id] = true; }
        }

        return array_values(array_diff(array_unique(array_column($rows, 0)), array_keys($reached)));
    }

    /**
     * @param  list<string>  $tags
     * @return list<string>  the trimmed text of every such cell, in document order
     */
    private function cellTexts(string $markdown, array $tags): array
    {
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        // The encoding hint keeps an Arabic cell legible in the failure message; without it
        // `loadHTML()` assumes ISO-8859-1 and the offender arrives as mojibake.
        $dom->loadHTML('<?xml encoding="UTF-8">' . DocumentationRenderer::html($markdown));
        libxml_clear_errors();

        $texts = [];
        foreach ($tags as $tag) {
            foreach ($dom->getElementsByTagName($tag) as $cell) {
                $texts[] = trim((string) $cell->textContent);
            }
        }

        return $texts;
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
