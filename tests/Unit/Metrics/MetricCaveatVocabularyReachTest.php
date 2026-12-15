<?php

namespace Tests\Unit\Metrics;

use App\Support\Metrics\MetricCaveat;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `ANA-007`(e) — EVERY SENTENCE IN THE CAVEAT VOCABULARY IS ATTACHED TO A FIGURE, OR DECLARED.
 * =================================================================================================
 *
 * WHAT THIS FILE IS THE ANSWER TO, AND WHY IT IS A CENSUS RATHER THAN A CLEAN-UP. `ANA-007`(e)
 * stood as a design question: either route the bespoke disclosure sentences through `MetricCaveat`,
 * or declare the figures classes the single source and **delete the unreferenced vocabulary**. Both
 * options rested on the clause's measurement — *"12 of the 14 `MetricCaveat` sentences never reach
 * a merchant verbatim; every shipped disclosure is bespoke"* — and measuring it refuted both:
 * there are **18** constants, **17** are attached to a figures class, **17** are named by a test,
 * and the generic renderer the clause called unreached (`x-ss.figure`) is used by two merchant
 * screens.
 *
 * `D-L-CAV-1` IS THEREFORE NEITHER OPTION. `MetricCaveat` keeps the FIXED data-quality claims and
 * the figures classes keep the PARAMETERISED sentences, which carry counts and amounts a constant
 * string cannot. Folding either into the other would be a second single-source beside a working
 * one: report sentences already have `ReportFigureNote` and a ratchet refusing a second copy of
 * them. Nothing is deleted wholesale, and nothing is parameterised into this vocabulary.
 *
 * SO THE REAL DELIVERABLE IS THE INSTRUMENT. A clause that turns on *"how much of the vocabulary
 * reaches a merchant"* cannot be settled once by a person reading greps — it has to be measured on
 * every run, in BOTH directions, or the next constant is added unattached and the clause reopens
 * silently. That is what this file does.
 *
 * THE CENSUS'S OWN TRAP, HIT WHILE WRITING IT AND WORTH THE WARNING. The first pass excluded
 * `app/Support/Metrics/` on the theory that it is "the vocabulary's own home" — and that is exactly
 * where the figures classes live, so it reported **10** unreferenced constants where there is
 * **one**. Only `MetricCaveat.php` itself is excluded here. The same reading is what the stale
 * clause recorded, which is the likeliest explanation of its figure.
 *
 * AND COMMENTS ARE STRIPPED, IN BOTH SCANS, which is load-bearing rather than tidy:
 * `OrderRefundController::updateFinalPrice()` and `RefundAmountCarriesTheOrdersCurrencyTest` both
 * NAME `REFUND_AMOUNT_UNCONVERTED` in prose, explaining why it is not attached. A census reading
 * raw bytes would count each as an attachment and declare the exception satisfied by the
 * documentation of the exception — the census-reads-comments trap, in the census.
 */
final class MetricCaveatVocabularyReachTest extends TestCase
{
    use StripsSourceComments;

    /**
     * The constants with no figure attachment, and the measured reason for each.
     *
     * A DECLARATION IS NOT A DISPENSATION: an entry here is a claim that the sentence has no
     * subject in the shipped product, and the test refuses an entry that turns out to be attached
     * after all. To attach one, delete its row.
     */
    private const WITHOUT_A_FIGURE = [
        /*
         * `D-L-CAV-2`, measured 2026-12-06. The sentence is "Refund amounts carry no currency and
         * have not been converted", and the schema half is TRUE: `order_refunds` has
         * `refund_amount` and no currency column. But a caveat needs a FIGURE, and no shipped
         * figure sums that column across currencies -- `OrderRefundDataTable` renders no money
         * column at all (its columns are action, order_id, created_at, refund_status), and
         * `CompletedRefunds` deliberately reads `store_wallet_transactions`, which has its own
         * `currency_code` and is summed by currency. The two in-request sums
         * (`RefundIntegrityService`, `OrderExchange`) are per-order, so single-currency by
         * construction.
         *
         * WHERE THE SCHEMA FACT DID BITE, it was a wrong label rather than a missing disclosure,
         * and it is fixed rather than disclosed: `updateFinalPrice()` formatted the amount in the
         * STORE's currency and now formats it in the ORDER's
         * (`RefundAmountCarriesTheOrdersCurrencyTest`). The constant is KEPT, not deleted: it is
         * the record of a schema fact that is still true, and it becomes attachable the moment a
         * cross-currency refund total is built.
         */
        MetricCaveat::REFUND_AMOUNT_UNCONVERTED =>
            'no shipped figure sums order_refunds.refund_amount across currencies; the one surface '
            . 'that shows a single refund amount labels it in the order\'s own currency instead',
    ];

    /** Every first-party file that could attach a caveat, as real paths. */
    private function sourceFiles(): array
    {
        $files = [];

        foreach (['app', 'resources/views'] as $root) {
            $rii = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(base_path($root))
            );

            foreach ($rii as $file) {
                if ($file->isDir() || ! str_ends_with($file->getFilename(), '.php')) {
                    continue;
                }

                $relative = str_replace(base_path() . '/', '', $file->getPathname());

                /* Only the vocabulary's own file. See the class docblock: excluding the whole
                   directory is what produced the figure this test exists to correct. */
                if ($relative === 'app/Support/Metrics/MetricCaveat.php') {
                    continue;
                }

                if ($this->isEmptyFile($relative)) {
                    continue;
                }

                $files[] = $relative;
            }
        }

        sort($files);

        return $files;
    }

    /**
     * A FILE WITH NO CODE IN IT IS SKIPPED, AND THE DEFINITION IS "NOTHING LEFT AFTER THE COMMENTS".
     *
     * `Tests\Support\StripsSourceComments` asserts that stripping did not remove the whole file,
     * because a stripper that empties its input turns every absence assertion into a free pass.
     * That guard is right and it fires here on EIGHT first-party views, which is worth recording
     * because the two halves look the same from a census and are different facts:
     * `front_end/hooks/{cart_sidebar,header_button,header_nav_link}.blade.php` are **0 bytes**,
     * while `front_end/hooks/product_rating.blade.php`, three `sections/homepage/*_section` views
     * and `sections/partision/footer_section.blade.php` are **entirely one `{{-- --}}` comment** —
     * real files, 344 to 3,478 bytes, that render nothing at all.
     *
     * Either way they can attach no caveat, so skipping is sound rather than convenient, and it is
     * the same principle the class docblock applies to comments generally: prose is not an
     * attachment. The premise case asserts every skipped file really does strip to nothing, so this
     * cannot grow into a way of excusing a file the stripper chokes on for a real reason.
     */
    private function isEmptyFile(string $relative): bool
    {
        $raw = (string) file_get_contents(base_path($relative));

        /* Blade comments first, for the reason the shared stripper gives: a `{{-- --}}` comment may
           legally contain PHP comment syntax. */
        return trim((string) preg_replace('/\{\{--.*?--\}\}/s', '', $raw)) === '';
    }

    private function testFiles(): array
    {
        $files = [];
        $rii = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(base_path('tests'))
        );

        foreach ($rii as $file) {
            if ($file->isDir() || ! str_ends_with($file->getFilename(), '.php')) {
                continue;
            }

            $relative = str_replace(base_path() . '/', '', $file->getPathname());

            if ($relative === 'tests/Unit/Metrics/MetricCaveatVocabularyReachTest.php') {
                continue;
            }

            if ($this->isEmptyFile($relative)) {
                continue;
            }

            $files[] = $relative;
        }

        sort($files);

        return $files;
    }

    /** @param list<string> $files */
    private function filesNaming(string $constant, array $files): array
    {
        $needle = 'MetricCaveat::' . $constant;
        $found = [];

        foreach ($files as $relative) {
            if (str_contains($this->sourceWithoutComments($relative), $needle)) {
                $found[] = $relative;
            }
        }

        return $found;
    }

    /**
     * The constant NAME for a caveat key, read by REFLECTION rather than derived.
     *
     * Every key happens to be the lower-case of its constant name, so `strtoupper($key)` would
     * work today — and would be an undeclared assumption that fails silently in the safe-looking
     * direction: a constant whose key did not match would simply read as unattached for ever, and
     * a reader would hunt the codebase for an attachment that is really spelled differently.
     * Reflection asks the class what the name IS, and `test_the_premise_*` asserts every key has
     * one, so a key with no constant is a failure rather than a permanent false negative.
     */
    private function nameOf(string $key): string
    {
        foreach ((new \ReflectionClass(MetricCaveat::class))->getConstants() as $name => $value) {
            if ($value === $key) {
                return $name;
            }
        }

        $this->fail("No MetricCaveat constant holds the key `{$key}`, so this census cannot look "
            . 'for its attachments. A caveat reachable only by its string value is a sentence no '
            . 'grep can trace to a figure.');
    }

    public function test_the_premise_that_the_census_reads_the_tree_and_finds_attachments(): void
    {
        $source = $this->sourceFiles();

        $this->assertGreaterThan(500, count($source),
            'The census read only ' . count($source) . ' first-party files, so every assertion '
            . 'below would pass vacuously.');
        $this->assertNotContains('app/Support/Metrics/MetricCaveat.php', $source,
            'The vocabulary file is in the scanned set, so every constant would count as attached '
            . 'to its own declaration.');
        $this->assertContains('app/Support/Metrics/FinanceLedgerFigures.php', $source,
            'The census did not reach the figures classes, which is the exact mis-scoping that '
            . 'produced the stale figure in ANA-007(e).');

        $this->assertNotSame([], $this->filesNaming('FLOAT_PRECISION', $source),
            'The scanner found no attachment for FLOAT_PRECISION, which is attached in at least '
            . 'three files. The scanner is broken, not the codebase.');

        /* The skipped set is EMPTY FILES ONLY. See `isEmptyFile()`: skipping is how the shared
           stripper's own guard is respected without giving this census a way to excuse a file it
           cannot read for a real reason. */
        $skipped = [];

        foreach (['app', 'resources/views'] as $root) {
            $rii = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(base_path($root))
            );

            foreach ($rii as $file) {
                if ($file->isDir() || ! str_ends_with($file->getFilename(), '.php')) {
                    continue;
                }

                $relative = str_replace(base_path() . '/', '', $file->getPathname());

                if ($relative !== 'app/Support/Metrics/MetricCaveat.php' && ! in_array($relative, $source, true)) {
                    $skipped[] = $relative;
                }
            }
        }

        foreach ($skipped as $relative) {
            $this->assertTrue($this->isEmptyFile($relative),
                "{$relative} was skipped by the census and has code in it, so a file that could "
                . 'attach a caveat is going unscanned.');
        }

        $this->assertLessThan(20, count($skipped),
            'The census skipped ' . count($skipped) . ' files. Eight first-party views hold no code '
            . 'at all; a number much larger than that means the skip predicate has stopped meaning '
            . '"this file is empty" and the census is quietly shrinking.');

        /* Every key is reachable as a named constant; see `nameOf()` for why this is asserted
           rather than assumed. */
        foreach (MetricCaveat::all() as $key) {
            $this->assertNotSame('', $this->nameOf($key));
        }

        $this->assertGreaterThanOrEqual(18, count(MetricCaveat::all()),
            'The vocabulary shrank below the 18 this census was written against. A removal is a '
            . 'decision, not a tidy-up: say which sentence a merchant no longer reads and why.');
    }

    public function test_the_detector_fires_on_a_constant_nothing_names(): void
    {
        /* Without this the census cannot tell "attached everywhere" from "scanner matches
           anything": a name no file contains must come back empty. */
        $this->assertSame([], $this->filesNaming('A_CAVEAT_THAT_WAS_NEVER_WRITTEN', $this->sourceFiles()));
    }

    public function test_every_caveat_is_attached_to_a_figure_or_declared_as_having_no_subject(): void
    {
        $source = $this->sourceFiles();
        $unattached = [];

        foreach (MetricCaveat::all() as $key) {
            if ($this->filesNaming($this->nameOf($key), $source) === []) {
                $unattached[] = $key;
            }
        }

        sort($unattached);
        $declared = array_keys(self::WITHOUT_A_FIGURE);
        sort($declared);

        $this->assertSame($declared, $unattached, sprintf(
            "The set of caveats with no figure attachment is not the declared set.\n"
            . "  unattached and undeclared: %s\n  declared but actually attached: %s\n"
            . 'A sentence attached to nothing can never reach a merchant, which is what ANA-007(e) '
            . 'is about; a declaration that is wrong is worse, because it records a decision '
            . 'nobody made.',
            json_encode(array_values(array_diff($unattached, $declared))),
            json_encode(array_values(array_diff($declared, $unattached)))
        ));
    }

    /**
     * AND THE SECOND DIRECTION, WHICH IS THE ONE THE CLAUSE ASKED ABOUT: a sentence a merchant
     * really reads has a test that says so.
     *
     * An attachment is not evidence of reach — a figures class can carry a caveat that no surface
     * renders. A test naming the constant is the evidence, and the declared set is the same one,
     * because a sentence with no figure cannot have a test driving it to a screen either.
     */
    public function test_every_caveat_is_named_by_a_test_or_declared(): void
    {
        $tests = $this->testFiles();

        /*
         * WHICH TREE WAS SCANNED, ASSERTED -- AND A MUTATION IS WHY. Swapping `testFiles()` for
         * `sourceFiles()` here SURVIVED the first version of this file: the one declared exception
         * is unattached in BOTH trees, so the set comparison below came out identical and the case
         * could not tell the question it asks from the question the case above asks.
         *
         * THE FIRST REPAIR NAMED A FILE, AND THAT IS THE WRONG INSTRUMENT -- MEASURED, BECAUSE THE
         * REPAIR ITSELF FAILED. It was an `assertContains` naming `MetricLayerTest` as a path, and
         * it spelled that file's parent as this file's own directory when the class lives under
         * `tests/Feature/Metrics/`. (The wrong path is NOT written out here: a non-resolving file
         * citation in prose is the thing the censuses hunt, and recording a mistake is no reason to
         * leave one behind.) So the case failed on every run, for a reason that has nothing
         * to do with what it asserts -- which is the citation-rot hazard CLAUDE.md records,
         * arriving in an assertion written to close a mutation. The shape of the PATHS is the real
         * question and it cannot go stale: every entry of the tests tree begins `tests/`, and no
         * entry of the source tree does.
         */
        $this->assertNotSame([], $tests, 'the scanned set is empty, so nothing below can fail.');

        foreach ($tests as $relative) {
            $this->assertStringStartsWith('tests/', $relative,
                "{$relative} is in the scanned set, so this case is not reading the tests tree and "
                . 'is re-asking the question the case above asks: an ATTACHMENT in a figures class '
                . 'would be accepted as evidence that a merchant READS the sentence.');
        }

        $untested = [];

        foreach (MetricCaveat::all() as $key) {
            if ($this->filesNaming($this->nameOf($key), $tests) === []) {
                $untested[] = $key;
            }
        }

        sort($untested);
        $declared = array_keys(self::WITHOUT_A_FIGURE);
        sort($declared);

        $this->assertSame($declared, $untested, sprintf(
            "The set of caveats no test names is not the declared set.\n"
            . "  unasserted and undeclared: %s\n  declared but actually asserted: %s\n"
            . 'A caveat with no test is a sentence whose arrival on a merchant screen nothing '
            . 'protects: the figure it is attached to can stop carrying it and every suite stays '
            . 'green.',
            json_encode(array_values(array_diff($untested, $declared))),
            json_encode(array_values(array_diff($declared, $untested)))
        ));
    }

    /** A declared exception states a reason, because the reason is the whole value of the entry. */
    public function test_each_declared_exception_carries_a_measured_reason(): void
    {
        $this->assertNotSame([], self::WITHOUT_A_FIGURE,
            'The declared set is empty, which would be good news -- every sentence attached. Delete '
            . 'this assertion and say so in ANA-007(e) rather than leaving a case that cannot fail.');

        foreach (self::WITHOUT_A_FIGURE as $key => $reason) {
            $this->assertTrue(MetricCaveat::exists($key),
                "The declared exception `{$key}` is not a caveat this vocabulary holds, so the "
                . 'declaration protects nothing.');
            $this->assertGreaterThan(40, strlen($reason),
                "The reason declared for `{$key}` is too short to be a measurement. Say what was "
                . 'looked at and what was found.');
        }
    }
}
