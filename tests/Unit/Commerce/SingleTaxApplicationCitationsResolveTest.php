<?php

namespace Tests\Unit\Commerce;

use PHPUnit\Framework\TestCase;

/**
 * `GAP-143` (a) — A CITATION OF A TEST THAT DOES NOT EXIST IS WORSE THAN NO CITATION.
 * =================================================================================================
 *
 * WHY THIS EXISTS, AND IT IS NOT A STYLE RULE. Four docblocks in `app/` named
 * `SingleTaxApplicationLandedChargeTest` as the thing that asserts a claim — *"asserts both
 * halves"*, *"asserts that the excess really was removed rather than merely relabelled"* — and the
 * file did not exist for two days of this lane's work. The failure mode is the one `CLAUDE.md`
 * records costing a real false reading: the citation tells the next reader the claim is pinned, so
 * nobody looks, and the claim is load-bearing on a money path. It is the same shape as a pinned
 * *"known divergence"* that does not exist, and the same shape as a stale `file:line` key — except
 * that a line key at least points somewhere.
 *
 * SCOPED TO THE FILES THIS LANE CHANGED, DELIBERATELY, and the reason is a measurement rather than
 * modesty. A repo-wide run of this census over `app/` finds **635** distinct `*Test` names cited
 * and about two dozen that resolve to no file under `tests/` — in `SupportAccess`, `Kyc`,
 * `Metrics`, `Marketing` and the operator controllers, none of them this lane's. **THE FIGURE IS
 * DELIBERATELY NOT STATED AS A FINDING COUNT**, because a one-line regex gets it wrong in both
 * directions and this project has paid for that twice: a name wrapped across two docblock lines
 * (`…Declared` / `Test`) is counted as a phantom `DeclaredTest`, and at least one absence is
 * DISCLOSED on purpose — `ProductStockService`'s docblock says of its own citation *"THAT DOES NOT
 * EXIST — a claim about the filesystem"*. A census that cannot tell a disclosed absence from an
 * accidental one is not ready to report a number. `GAP-1400` carries the repo-wide class with the
 * method to count it properly; this file keeps THIS lane's five files honest, which is what a lane
 * can assert without absorbing another lane's debt (owner ruling §1 Q4: *"Do not absorb unrelated
 * defects into a single closed row."*).
 */
class SingleTaxApplicationCitationsResolveTest extends TestCase
{
    /** The files `GAP-143` (a), `GAP-1397` and `GAP-1398` changed, relative to the repository root. */
    private const FILES = [
        'app/Support/Commerce/SingleTaxApplication.php',
        'app/Support/Commerce/OrderPriceComponents.php',
        'app/Http/Controllers/Api/ApiController.php',
        'app/Http/Controllers/PaymentController.php',
        'app/Http/Controllers/ProductController.php',
        'app/Http/Controllers/PosController.php',
        'app/Services/HistoricalTaxOverchargeReport.php',
    ];

    public function test_every_test_class_these_files_cite_resolves_to_a_file_under_tests(): void
    {
        $root = dirname(__DIR__, 3) . '/';
        $cited = [];

        foreach (self::FILES as $relative) {
            $path = $root . $relative;
            $this->assertFileExists($path, 'premise: `' . $relative . '` is one of this lane\'s files');

            /*
             * THE DOCBLOCK IS UNWRAPPED FIRST. A class name split across two comment lines is the
             * measured false positive in BOTH directions: it invents a name out of the first half
             * and hides the real one. Dropping the leading ` * ` and collapsing whitespace joins
             * them before anything is matched.
             */
            $joined = preg_replace('/\s*\n\s*\*?\s*/', ' ', (string) file_get_contents($path));

            preg_match_all('/\b([A-Z][A-Za-z0-9_]*Test)\b/', (string) $joined, $m);

            foreach (array_unique($m[1]) as $name) {
                $cited[$name][] = $relative;
            }
        }

        /*
         * THE PREMISE, so the case cannot pass by matching nothing. It is keyed on the citation
         * that caused this file to be written, which is also the one a reader is most likely to
         * follow.
         */
        $this->assertArrayHasKey('SingleTaxApplicationLandedChargeTest', $cited,
            'premise: the citation this census exists for is still in these files. If it is gone, '
            . 'this test matched nothing and proves nothing.');

        $unresolved = [];

        foreach ($cited as $name => $files) {
            $hits = glob($root . 'tests/*/*/' . $name . '.php')
                ?: glob($root . 'tests/*/*/*/' . $name . '.php')
                ?: glob($root . 'tests/*/' . $name . '.php');

            if (! $hits) {
                $unresolved[] = $name . ' <- ' . implode(', ', array_unique($files));
            }
        }

        $this->assertSame([], $unresolved,
            "A DOCBLOCK IN `app/` CITES A TEST CLASS THAT HAS NO FILE UNDER `tests/`.\n\n"
            . "The claim beside the citation is therefore unpinned while reading as pinned, which "
            . "is how `SingleTaxApplicationLandedChargeTest` was cited four times for two days "
            . "before it was written. Either write the test or remove the citation — and if the "
            . "absence is deliberate, say so in the docblock the way `ProductStockService` does, "
            . "and add the name to this census's exemptions with that reasoning.\n\n"
            . implode("\n", $unresolved));
    }
}
