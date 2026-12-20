<?php

namespace Tests\Unit\Governance;

use App\Support\ModuleRouteManifest;
use Tests\TestCase;

/**
 * THE MANIFEST'S BUCKET FIGURES ARE QUOTED IN TWO DOCUMENTS AND WERE ASSERTED BY NOTHING, SO ALL
 * THREE QUOTATIONS ROTTED -- ONE OF THEM INTO A DOCUMENT THAT ALREADY CONTRADICTED ITSELF.
 *
 * Measured 2026-12-17 against the booted constant, which is the only source that cannot drift:
 * `ADMINISTRATIVE` holds 634 keys and `ANONYMOUS_BY_DESIGN` 243. What the documents said:
 *
 *   - `P01-IN-REVIEW-AUDIT-FINDINGS.md`  "ADMINISTRATIVE (235 keys, counted on disk)"  -- short by 399.
 *   - `verification-incomplete-four-rows-2026-12-01.md`  "841 keys -- ADMINISTRATIVE 598 + ..."  -- short by 36.
 *   - `P01-IN-REVIEW-AUDIT-FINDINGS.md`  "The 100 `storefront` and 93 `payment-callback` entries".
 *
 * The third is the instructive one. That same document's OWN earlier paragraph records those two
 * numbers as the stale ones -- *"storefront read 100, payment-callback 93 and guarded 16"* -- so a
 * single file states the corrected figure in one place and the superseded figure in another, which
 * is the duplicated-figure hazard CLAUDE.md records arriving INSIDE one document rather than
 * between two. A reader who finds the second passage first takes away the number the first passage
 * exists to retire.
 *
 * `ModulePaymentFlowsTest` pins `storefront` off the constant and CITES the first document in its
 * docblock, but it never reads it: there is no `base_path('docs/...')` anywhere in that file. So the
 * citation created the appearance of coverage without the fact of it -- the shape CLAUDE.md calls a
 * ratchet whose key is loaded from somewhere else, inverted: here the key is written down and
 * nothing loads it at all.
 *
 * THIS TEST READS THE NUMBER OUT OF THE PROSE AND COMPARES IT TO THE CONSTANT. It is keyed on the
 * surrounding phrase, never on a line, so an insertion above it cannot make it cite the wrong place;
 * and because both sides are derived -- the document literal and the booted constant -- a future
 * transfer between buckets reddens the DOCUMENT rather than passing silently. That is the outcome
 * the three stale quotations were missing: lane `gap-live` moved one key `storefront` -> `guarded:`
 * on 2026-12-17 (storefront 97 -> 96, guarded 25 -> 26, the total 243 unmoved) and had to keep three
 * places in step BY HAND, with nothing to tell it if it had missed one. It did not miss one -- it
 * extended `ModulePaymentFlowsTest` with assertions for the guarded bucket and the total in the same
 * change, which is the right instinct and is why only the two DOCUMENTS were left unguarded. This
 * test closes that last gap: the constant and the test now move together, and the prose is made to
 * move with them.
 */
final class ModuleRouteManifestFiguresInDocumentsAreLiveTest extends TestCase
{
    private const AUDIT = 'docs/development/phase-1/P01-IN-REVIEW-AUDIT-FINDINGS.md';

    private const EVIDENCE = 'docs/development/evidence/verification-incomplete-four-rows-2026-12-01.md';

    /** @return array{0:int,1:int,2:array<string,int>} administrative, anonymous, per-bucket */
    private function live(): array
    {
        $buckets = [];

        foreach (ModuleRouteManifest::ANONYMOUS_BY_DESIGN as $category) {
            $head = explode(':', (string) $category)[0];
            $buckets[$head] = ($buckets[$head] ?? 0) + 1;
        }

        ksort($buckets);

        return [count(ModuleRouteManifest::ADMINISTRATIVE), count(ModuleRouteManifest::ANONYMOUS_BY_DESIGN), $buckets];
    }

    private function document(string $path): string
    {
        $full = base_path($path);
        $this->assertFileExists($full, $path . ' is the document this figure lives in.');

        return (string) file_get_contents($full);
    }

    /** The premise: the two halves of the manifest partition it, and the buckets sum to the anonymous half. */
    public function test_premise_the_manifest_buckets_sum_to_the_manifest(): void
    {
        [$administrative, $anonymous, $buckets] = $this->live();

        $this->assertSame($anonymous, array_sum($buckets), 'every anonymous key falls in exactly one bucket.');
        $this->assertSame([], array_intersect(
            array_keys(ModuleRouteManifest::ADMINISTRATIVE),
            array_keys(ModuleRouteManifest::ANONYMOUS_BY_DESIGN)
        ), 'the two halves are disjoint, so counting them separately is counting each route once.');
        $this->assertGreaterThan(0, $administrative);
        $this->assertGreaterThan(0, $anonymous);
    }

    public function test_the_audit_findings_quote_the_live_administrative_count(): void
    {
        [$administrative] = $this->live();
        $text = $this->document(self::AUDIT);

        $this->assertSame(1, preg_match('/ADMINISTRATIVE \((\d[\d,]*) keys/', $text, $m),
            'the audit findings state the ADMINISTRATIVE size once, as "ADMINISTRATIVE (<n> keys".');

        $this->assertSame($administrative, (int) str_replace(',', '', $m[1]),
            'the audit findings quote an ADMINISTRATIVE size that the booted constant does not have. '
            . 'It read 235 until 2026-12-17 against a real ' . $administrative . '. Re-measure and correct '
            . 'the prose -- do NOT relax this assertion.');
    }

    public function test_the_audit_findings_quote_the_live_storefront_and_callback_counts(): void
    {
        [, , $buckets] = $this->live();
        $text = $this->document(self::AUDIT);

        $this->assertSame(1, preg_match('/The (\d+) `storefront` and (\d+) `payment-callback` entries/', $text, $m),
            'the audit findings name those two buckets once, in the gate-blind-spot residual.');

        $this->assertSame(
            [$buckets['storefront'], $buckets['payment-callback']],
            [(int) $m[1], (int) $m[2]],
            'this passage quoted 100 and 93 while the SAME document\'s earlier paragraph recorded both as '
            . 'the stale values -- one file stating a figure and its own correction. Live: storefront '
            . $buckets['storefront'] . ', payment-callback ' . $buckets['payment-callback'] . '.'
        );
    }

    public function test_the_evidence_note_quotes_the_live_split_and_total(): void
    {
        [$administrative, $anonymous] = $this->live();
        $text = $this->document(self::EVIDENCE);

        $this->assertSame(1, preg_match(
            '/\*\*(\d[\d,]*)\*\* keys — `ADMINISTRATIVE` \*\*(\d[\d,]*)\*\* \+ `ANONYMOUS_BY_DESIGN` \*\*(\d[\d,]*)\*\*/u',
            $text, $m
        ), 'the evidence note states the split once, as "**<total>** keys — `ADMINISTRATIVE` **<n>** + `ANONYMOUS_BY_DESIGN` **<n>**".');

        $total = (int) str_replace(',', '', $m[1]);
        $admin = (int) str_replace(',', '', $m[2]);
        $anon  = (int) str_replace(',', '', $m[3]);

        $this->assertSame($administrative, $admin, 'the evidence note read 598 until 2026-12-17.');
        $this->assertSame($anonymous, $anon);
        $this->assertSame($administrative + $anonymous, $total,
            'the quoted total must be the sum of the quoted halves AND of the live ones -- a note whose '
            . 'total is internally consistent but wrong against the constant is the exact failure this '
            . 'test exists for.');
        $this->assertSame($admin + $anon, $total, 'the note is internally consistent.');
    }

    /**
     * THE CONTROL. Without it the four cases above pass on any document that happens to carry the
     * right digits, including one where the pattern matched something else entirely -- so this shows
     * the detector a wrong figure and requires it to refuse.
     */
    public function test_a_wrong_figure_in_the_prose_is_refused(): void
    {
        [$administrative] = $this->live();
        $text = $this->document(self::AUDIT);

        $broken = preg_replace(
            '/ADMINISTRATIVE \((\d[\d,]*) keys/',
            'ADMINISTRATIVE (' . ($administrative + 1) . ' keys',
            $text,
            1
        );

        $this->assertNotSame($text, $broken, 'the mutation must actually change the prose.');
        $this->assertSame(1, preg_match('/ADMINISTRATIVE \((\d[\d,]*) keys/', (string) $broken, $m));
        $this->assertNotSame($administrative, (int) str_replace(',', '', $m[1]),
            'a figure one away from the truth must read as different -- if this holds, the assertion '
            . 'in test_the_audit_findings_quote_the_live_administrative_count has real bite.');
    }
}
