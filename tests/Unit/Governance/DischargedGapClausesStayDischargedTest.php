<?php

namespace Tests\Unit\Governance;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A `Gap` BULLET THAT HAS BEEN REFUTED MUST NOT COME BACK EITHER.
 * =================================================================================================
 *
 * `DischargedNextActionsStayDischargedTest` is the sibling of this file and it states the mechanism:
 * a requirement row is read from two ends, the reconciliation block at the top records what shipped,
 * and the bullets at the bottom are what a coordinator reads. It asserts the `Next action` bullet.
 *
 * THIS ASSERTS THE `Gap` BULLET, AND THE MATRIX ITSELF ALREADY DIAGNOSED WHY THAT IS A SEPARATE
 * FAILURE. `P05-20`'s own text names it: *"`Next action` is revised by the lane doing the work,
 * while `Gap` and `Responsible` are written at triage and then read — so the two stale fields here
 * are stale in the same direction and for the same reason"*, and counts that shape at **six**
 * instances on 2026-12-01. A lane that discharges a clause updates the bullet it was dispatched
 * from. Nobody is dispatched from `Gap`, so nobody revises it, and it keeps asserting an absence
 * that the row's own body has already refuted two paragraphs above.
 *
 * MEASURED 2026-12-01 — the seventh instance, and the one this file is opened with. `P05-MKT-ANA`'s
 * `Gap` bullet says *"`ANA-007`: the `MetricCaveat` vocabulary has zero consumers, and
 * `<x-ss.stat>` cannot display a hint at all"*, and names those two as the reasons `ANA-007`
 * *"outranks the rest"* and is *"not actionable without an owner decision"*. Both halves are false,
 * and the row's OWN `ANA-007` cell says so explicitly — it carries *"(b) IMPLEMENTED — the row's
 * Gap bullet said 'the `MetricCaveat` vocabulary has zero consumers'"* and *"(c) IMPLEMENTED — the
 * same bullet said '`<x-ss.stat>` cannot display a hint at all'"*, dated 2026-11-22. So for nine
 * days one bullet of this row refuted the other, and the refuted one is the one a reader uses to
 * decide whether anything is actionable.
 *
 * Re-measured here rather than taken from the cell:
 *   - `MetricCaveat` is referenced by **21** files outside `app/Support/Metrics/`, among them
 *     `app/Support/Reports/ReportFigureNote.php`, `StoreFinanceController`, `HomeController` and
 *     nine report blades.
 *   - `resources/views/components/ss/stat.blade.php` emits `<p class="ss-stat__hint">` with the
 *     value carrying `aria-describedby` to it.
 *
 * THE CHECK IS SCOPED TO THE `Gap` BULLET, NOT THE ROW, AND THAT IS LOAD-BEARING — the same
 * decision the sibling file makes, for the same reason. This document's convention is to PRESERVE
 * superseded wording rather than delete it, so the `ANA-007` cell quotes both stale sentences
 * verbatim in the act of refuting them. A whole-row search would fire on the refutation itself:
 * the census-reads-its-own-prose trap `CLAUDE.md` §3 records eight instances of.
 *
 * AND EVERY ENTRY CARRIES THE ARTEFACT THAT MAKES ITS DISCHARGE TRUE, asserted to exist and to
 * contain the thing it is cited for. Without that this file would be a ratchet against a sentence
 * rather than against a fact: delete `ReportFigureNote`'s use of `MetricCaveat` and the stale
 * sentence becomes TRUE again, at which point a test forbidding it would be the defect.
 */
class DischargedGapClausesStayDischargedTest extends TestCase
{
    private const DOC = 'docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md';

    /**
     * Row id => the refuted sentences that must not reappear in its `Gap` bullet, plus the
     * artefacts whose content is what refutes them.
     *
     * `stale` entries are matched as substrings and are kept short enough to survive an honest
     * rewording around them, long enough that they cannot match anything else. `artefacts` maps a
     * path to a fragment that must be in it.
     */
    private const REFUTED = [
        'P05-MKT-ANA' => [
            'stale' => [
                'the `MetricCaveat` vocabulary has zero consumers',
                '`<x-ss.stat>` cannot display a hint at all',
            ],
            'artefacts' => [
                'app/Support/Reports/ReportFigureNote.php' => 'MetricCaveat',
                'resources/views/components/ss/stat.blade.php' => 'ss-stat__hint',
            ],
            'measured' => 'MetricCaveat: 21 referencing files outside app/Support/Metrics/; '
                . 'stat.blade.php renders a visible hint with aria-describedby',
        ],
        /*
         * ADDED 2026-12-13, and it is the EIGHTH instance of the shape this file was opened for --
         * with all three of the row's read-only bullets stale in the same direction at once.
         *
         * `P03-MP-01`'s `Gap` said the scope item *"was never built, never dispositioned and never
         * reported"*; its `Actual behaviour` listed, as measurements, that there is *"no sitemap
         * route anywhere"*, *"no rel=canonical, no hreflang, no application/ld+json"*; and its
         * `Next action` asked somebody to raise SEO to the owner as unaddressed. Every one of those
         * was true when taken and false when read. A bullet that says a thing does not exist is
         * what a reader checks BEFORE building it, so this set was an instruction to build what is
         * already there.
         *
         * The artefacts are the two routes and the two head emitters, each cited for a fragment
         * that IS the refutation rather than merely a file that exists -- delete the sitemap route
         * declaration and the stale sentence becomes true again, at which point forbidding it would
         * itself be the defect. `StorefrontSitemapRoute::URI` is the per-store sitemap's own URI,
         * declared into `routes/web.php` by that class; `StorefrontSeo` is the single head emitter,
         * reached from `metaKeywordSetting()` -- the ONE call site present in all four layout
         * copies, which is why the canonical and the hreflang set are emitted from there and not
         * from the appearance partial, where one theme would have been missed.
         *
         * THE CITED PATHS WERE CORRECTED BY RUNNING THIS TEST. The first version cited
         * `app/Helper/helper.php` for `rel="canonical"`, which that file only MENTIONS, in a
         * comment about the line that used to be absent -- a census reading prose about its own
         * subject, arriving inside the entry whose whole purpose is to forbid a stale claim.
         */
        'P03-MP-01' => [
            'stale' => [
                'was never built, never dispositioned and never reported',
            ],
            'artefacts' => [
                'app/Support/Storefront/StorefrontSitemapRoute.php' => '{storeSlug}/sitemap.xml',
                'app/Support/Storefront/StorefrontSeo.php' => '<link rel="canonical" href="',
            ],
            'measured' => '185 passed, 1,773 assertions over ten SEO suites on 2026-12-13: canonical, '
                . 'hreflang ar/en/x-default, per-store sitemap + sitemapindex, GET /robots.txt, and '
                . 'Organization/WebSite/Product/official-site JSON-LD',
        ],
    ];

    /**
     * Artefacts a row's body claims as delivered, which no substring ratchet can protect because
     * the claim's own wording is preserved beside its refutation.
     *
     * `ANA-007(d)` is the case: the row said the one dedicated data-quality screen was linked from
     * nowhere and asked for *"a test that the link exists and resolves"*. Both shipped. If that
     * test is deleted the row keeps claiming it, so its existence is asserted here instead.
     */
    private const CITED_TESTS = [
        'tests/Feature/Reports/UnreconciledCapturesIsReachableTest.php' => [
            'finance.unreconciled.captures',
            'Review unmatched payments',
        ],
    ];

    private function doc(): string
    {
        $path = base_path(self::DOC);

        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /** The row's `- **Gap:**` bullet alone, up to the next top-level bullet. */
    private function gapBullet(string $rowId): string
    {
        $doc = $this->doc();
        $heading = '### `' . $rowId . '`';
        $start = strpos($doc, $heading);

        $this->assertNotFalse($start, "row {$rowId} is not in " . self::DOC);

        $next = strpos($doc, "\n### ", $start + strlen($heading));
        $row = substr($doc, $start, $next === false ? null : $next - $start);

        $gapAt = strpos($row, '- **Gap:**');

        $this->assertNotFalse($gapAt, "row {$rowId} has no `Gap` bullet");

        $rest = substr($row, $gapAt);
        // The bullet ends at the next bullet that starts a line, not at the next "- " inside it.
        $end = preg_match('/\n- \*\*/', $rest, $m, PREG_OFFSET_CAPTURE)
            ? $m[0][1]
            : strlen($rest);

        /*
         * WHITESPACE IS NORMALISED, AND THE FIRST VERSION OF THIS METHOD WAS NOT — MEASURED, from
         * inside this file's own red run. The bullet is hard-wrapped at about 100 columns with a
         * two-space continuation indent, so the clause in the tree reads
         *
         *     `ANA-007`: the `MetricCaveat`\n  vocabulary has zero consumers, and ...
         *
         * and a substring search for the sentence found NOTHING. One of the two cases below passed
         * for that reason and only the clause that happened to fit on one line reddened. A ratchet
         * over wrapped Markdown that matches raw bytes is blind to any claim long enough to wrap,
         * which is every claim worth ratcheting.
         */
        return (string) preg_replace('/\s+/', ' ', substr($rest, 0, $end));
    }

    #[Test]
    public function the_premise_every_refuting_artefact_is_present_and_still_refutes(): void
    {
        foreach (self::REFUTED as $rowId => $entry) {
            foreach ($entry['artefacts'] as $path => $fragment) {
                $full = base_path($path);

                $this->assertFileExists($full, "{$rowId}: the artefact that refutes its stale Gap clause is gone");
                $this->assertStringContainsString(
                    $fragment,
                    (string) file_get_contents($full),
                    "{$rowId}: {$path} no longer contains '{$fragment}', so the sentence this test "
                    . 'forbids may have become TRUE again. Re-measure the row before changing this test.'
                );
            }
        }
    }

    #[Test]
    public function a_refuted_gap_clause_does_not_reappear_in_the_gap_bullet(): void
    {
        foreach (self::REFUTED as $rowId => $entry) {
            $gap = $this->gapBullet($rowId);

            foreach ($entry['stale'] as $stale) {
                $this->assertStringNotContainsString(
                    $stale,
                    $gap,
                    "{$rowId}'s `Gap` bullet carries a clause this row's own body refutes:\n"
                    . "  \"{$stale}\"\n"
                    . '  measured: ' . $entry['measured'] . "\n"
                    . '  The superseded wording belongs in the row body, where the refutation '
                    . 'quotes it; it must not stay in the bullet a reader uses to decide what is '
                    . 'outstanding. Do not delete this case to make a merge resolve.'
                );
            }
        }
    }

    #[Test]
    public function every_test_a_row_cites_as_delivered_exists_and_asserts_what_it_is_cited_for(): void
    {
        foreach (self::CITED_TESTS as $path => $fragments) {
            $full = base_path($path);

            $this->assertFileExists($full, "a row claims this test as delivered evidence: {$path}");

            $source = (string) file_get_contents($full);

            foreach ($fragments as $fragment) {
                $this->assertStringContainsString(
                    $fragment,
                    $source,
                    "{$path} no longer asserts '{$fragment}', so ANA-007(d)'s delivered claim is "
                    . 'unevidenced. The screen it covers was reachable only by typing the URL.'
                );
            }
        }
    }
}
