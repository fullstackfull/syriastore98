<?php

namespace Tests\Unit\Governance;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * EVERY BROWSER HARNESS HAS AN OWNER, AND THE "MANUAL, NOT CI" DECISION IS ASSERTED BOTH WAYS.
 * =================================================================================================
 *
 * THE DECISION THIS FILE ENFORCES (`P03-A-02`, taken 2026-12-06 under lane authority, recorded in
 * `docs/development/phase-3/PHASE-03-BROWSER-HARNESS-DISPOSITION.md`). That row's `Next action`
 * asks for two things: owner visual acceptance, which engineering cannot supply, and a DECISION on
 * *"whether the harnesses become CI gates or are declared manual-by-design"*. The decision is
 * MANUAL-BY-DESIGN, and the reasons are measured rather than preferred:
 *
 *   1. Every one of them needs Chromium, a served application and -- for three of them -- a seeded
 *      store set or a MySQL fixture. A required gate standing on three environment preconditions
 *      is a gate that goes red for reasons that are not the code's, and a gate that goes red for
 *      the wrong reason stops being read.
 *   2. THE FAILURE MODE IS ALREADY ON THE RECORD IN THIS REPOSITORY, which is why this is not a
 *      guess: `CLAUDE.md` §3 records four scripts sitting on the MySQL roster "asserting
 *      nothing", each printing a skip or a precondition banner against a running server, with one
 *      of them announcing *"SKIP: no MySQL reachable"* while the runner was handing it a socket.
 *      A conditionally-skipping CI job is worse than a manual tool, because it reads as green.
 *   3. What a harness measures cannot be asserted from source at all -- composited contrast, a
 *      computed focus ring, the document's sequential focus navigation starting point, tab order
 *      under `position: sticky`. So the harness cannot be replaced by a PHPUnit test. But its
 *      SOURCE-LEVEL premises can be, and that is what keeps a manual tool honest between runs.
 *
 * SO THE RULE IS NOT "run them in CI", IT IS "none of them may be an orphan". A harness nobody's
 * test names is an instrument whose subject can be deleted or renamed without anything saying so,
 * and the evidence it produced then decays silently in an evidence directory that still looks
 * authoritative. Three axes:
 *
 *   AXIS 1 -- NO DEAD CITATION. Every `*Test` class a harness names must exist. This axis found
 *     exactly one, in the file this lane had committed hours earlier, and the way it was wrong is
 *     the reason the failure message offers near-matches: the citation read
 *     `PlatformAssetsAreLocalTest` against a real `PlatformSiteAssetsAreLocalTest`. A census keyed
 *     on "not in the index" cannot distinguish a MISSING TEST from a MISSPELLED CITATION, and it
 *     reports the first -- so the conclusion drawn was that a safeguard had been claimed in prose
 *     and never built, and a duplicate was most of the way written (and the original briefly
 *     overwritten) before `git status` said `M` rather than `??`. The near-match hint costs four
 *     lines and is the whole difference between a two-minute fix and that.
 *
 *   AXIS 2 -- EVERY HARNESS HAS AN ANCHOR: it names at least one existing test, or it is declared
 *     in `MANUAL_ONLY` with a reason. The DECLARED set is the safe side, deliberately: a list of
 *     harnesses-known-to-be-orphaned would be short by the one added next week, whereas a
 *     twenty-first harness with no owning test and no declaration fails this by default.
 *
 *   AXIS 3 -- THE DECISION IS ASSERTED IN BOTH DIRECTIONS. No file under `.github/` may name a
 *     harness. Measured 2026-12-06: zero do, for all twenty. This is not a prohibition on ever
 *     gating one -- it is the requirement that promoting a manual tool to a required gate be a
 *     decision somebody makes on purpose, with this declaration and that document moved in the
 *     same change, rather than a line added to a workflow.
 *
 * WHY COMMENTS ARE *NOT* STRIPPED HERE, stated because this project's standing rule is to strip
 * them and a reader is entitled to ask. The artefact being measured IS the documentary link: a
 * harness names its owning test in its header, in prose, and that sentence is the only thing
 * connecting the two files. Stripping comments would leave nothing to measure. The hazard the
 * stripping rule exists for -- prose about a thing satisfying a census for the thing -- is handled
 * instead by axis 1, which requires every name found to resolve to a real class, so a sentence
 * mentioning a test that does not exist fails rather than counting.
 */
class BrowserHarnessOwnershipTest extends TestCase
{
    /** Where the committed browser harnesses live. */
    private const HARNESS_DIR = 'tests/Support/bin';

    /**
     * HARNESSES WITH NO OWNING PHPUNIT TEST, each with the reason it has none.
     *
     * Four of twenty. None of them is an oversight: a harness whose subject is a whole SURFACE in
     * four configurations, or another harness, has no single test class to be the other half of.
     *
     * @var array<string, string>
     */
    private const MANUAL_ONLY = [
        'measure-lynomia-merchant-live.cjs' =>
            'GAP-179: the LynomiaChat merchant surfaces in four configurations. Its subject is a '
            . 'surface sweep across locale and appearance, not one test class\'s assertion set; it '
            . 'is cited by six committed tests in the other direction, which is the link that '
            . 'exists for it.',
        'measure-payment-document-mode.cjs' =>
            'J197: an owner ruling about rendering mode, document direction and the box model at '
            . 'two widths. Standards-mode and computed direction are browser facts with no source '
            . 'form a PHPUnit test could assert, so there is no owning test to name.',
        'measure-report-chart-bodies-live.cjs' =>
            'P05-17: the three report chart routes are JSON fragment producers that answer 500 on '
            . 'SQLite and 200 on MySQL, so no test in this suite can reach them at all. The '
            . 'harness stands the MySQL fixture up itself and assembles the fragment the way the '
            . 'product does; its own header records that the row\'s premise was right and its '
            . 'instrument was wrong.',
        'verify-contrast-harness-settles.cjs' =>
            'META: its subject is another harness. It proves that the contrast harness\'s settle '
            . 'premise REFUSES a page that will not settle, which five green runs cannot '
            . 'establish. An instrument\'s instrument has no product surface and so no owning '
            . 'test.',
    ];

    /**
     * NAMES THAT APPEAR IN A HARNESS AS HISTORY AND NOT AS A CITATION, each with its reason.
     *
     * THIS SLOT EXISTS BECAUSE AXIS 1 CAUGHT ITS OWN DOCUMENTATION, which is the comment-reading
     * hazard arriving inside the paragraph that records it. The fix for the 2026-12-06 typo wrote
     * the WRONG name into the harness's header in order to say that it had been wrong -- and a
     * census that reads comments, as axis 1 must (the citation lives in prose and there is nothing
     * else to read), sees a sentence about a dead name as a dead citation. Not stripping comments
     * is deliberate and argued in this class's header; the consequence is that a name mentioned as
     * history has to be declared, which costs one line and keeps the record.
     *
     * @var array<string, string>  'harness.cjs|ClassName' => reason
     */
    private const CITATIONS_THAT_ARE_HISTORY = [
        'check-platform-docs-keyboard-live.cjs|PlatformAssetsAreLocalTest' =>
            'The misspelling itself, quoted in the correction that records it: the header says the '
            . 'sentence read `PlatformAssetsAreLocalTest` until this axis found it, against a real '
            . '`PlatformSiteAssetsAreLocalTest` which it now names. Keeping the wrong name in the '
            . 'record is what makes the correction readable, and it is the only mention of it.',
    ];

    private function repoPath(string $relative = ''): string
    {
        return dirname(__DIR__, 3) . ($relative === '' ? '' : '/' . $relative);
    }

    /** @return array<int, string> */
    private function harnesses(): array
    {
        $files = glob($this->repoPath(self::HARNESS_DIR) . '/*.cjs') ?: [];

        sort($files);

        return $files;
    }

    /** Every committed PHPUnit class name under `tests/`, by short name. @return array<string, string> */
    private function testIndex(): array
    {
        $index = [];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->repoPath('tests'), \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($it as $file) {
            $name = $file->getFilename();

            if (str_ends_with($name, 'Test.php')) {
                $index[substr($name, 0, -4)] = str_replace($this->repoPath() . '/', '', $file->getPathname());
            }
        }

        return $index;
    }

    /** @return array<int, string> */
    private function citedTestNames(string $source): array
    {
        preg_match_all('~\b([A-Z][A-Za-z0-9]*Test)\b~', $source, $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * THE NEAR-MATCH HINT, AND IT IS THE POINT OF AXIS 1 RATHER THAN A CONVENIENCE.
     *
     * @param  array<string, string>  $index
     * @return array<int, string>
     */
    private function nearMatches(string $missing, array $index): array
    {
        $candidates = [];

        foreach (array_keys($index) as $known) {
            if (levenshtein($missing, $known) <= 6
                || str_contains(strtolower($known), strtolower($missing))
                || str_contains(strtolower($missing), strtolower($known))) {
                $candidates[] = $known;
            }
        }

        sort($candidates);

        return $candidates;
    }

    #[Test]
    public function test_premise_the_population_and_the_index_are_both_derived_and_non_empty(): void
    {
        $harnesses = $this->harnesses();
        $index = $this->testIndex();

        $this->assertGreaterThanOrEqual(15, count($harnesses),
            'PREMISE: the harnesses are derived from a glob. 20 measured on 2026-12-06. A glob that '
            . 'stops matching turns all three axes below green by reading nothing, which is the '
            . 'failure this file exists to prevent in other instruments.');

        $this->assertGreaterThan(1000, count($index),
            'PREMISE: the test index is a recursive walk of tests/. If it under-reads, axis 1 '
            . 'reports a real class as missing and sends somebody to build a duplicate -- which is '
            . 'exactly what a one-word typo in a citation did on 2026-12-06.');

        $this->assertArrayHasKey('BrowserHarnessOwnershipTest', $index,
            'PREMISE: the index does not contain this file, so it is not reading what it thinks.');
    }

    #[Test]
    public function test_no_harness_cites_a_test_class_that_does_not_exist(): void
    {
        $index = $this->testIndex();
        $dead = [];

        foreach ($this->harnesses() as $harness) {
            $source = (string) file_get_contents($harness);
            $name = basename($harness);

            foreach ($this->citedTestNames($source) as $cited) {
                if (array_key_exists($cited, $index)) {
                    continue;
                }

                if (array_key_exists($name . '|' . $cited, self::CITATIONS_THAT_ARE_HISTORY)) {
                    continue;
                }

                $near = $this->nearMatches($cited, $index);

                $dead[] = $name . ' cites ' . $cited
                    . ($near === [] ? ' (no near match)' : ' -- did you mean: ' . implode(', ', $near) . '?');
            }
        }

        sort($dead);

        $this->assertSame([], $dead,
            "A harness names a PHPUnit test class that does not exist.\n\n"
            . "READ THE NEAR MATCHES BEFORE CONCLUDING THE TEST IS MISSING. This census cannot "
            . "distinguish a safeguard that was never built from a citation with a typo in it, and "
            . "it reports the first. On 2026-12-06 the one finding here was "
            . "`PlatformAssetsAreLocalTest` against a real `PlatformSiteAssetsAreLocalTest`, and "
            . "acting on the first reading meant briefly overwriting the real test with a "
            . "replacement for it.\n\n"
            . "If the citation is a typo, fix the citation. If the test really is gone, either the "
            . "harness has lost its subject or the sentence is now false -- both are edits to the "
            . "harness, not to this list.\n\nFound:\n  " . implode("\n  ", $dead));
    }

    #[Test]
    public function test_every_harness_names_an_owning_test_or_is_declared_manual_only(): void
    {
        $index = $this->testIndex();
        $orphans = [];

        foreach ($this->harnesses() as $harness) {
            $name = basename($harness);
            $source = (string) file_get_contents($harness);

            /* A HISTORICAL NAME IS NOT AN OWNER EITHER, and it could not be: a name declared as
               history does not resolve in the index, so it never reaches this filter. The filter
               is written to require the index rather than to exclude the history list for exactly
               that reason -- one condition, not two that can disagree. */
            $owners = array_values(array_filter(
                $this->citedTestNames($source),
                static fn (string $cited): bool => array_key_exists($cited, $index)
            ));

            if ($owners !== []) {
                $this->assertArrayNotHasKey($name, self::MANUAL_ONLY,
                    "{$name} is declared MANUAL_ONLY -- having no owning test -- and names one: "
                    . implode(', ', $owners) . ". A declaration outliving the thing it was written "
                    . 'for is how a reason becomes decoration. Delete the declaration.');

                continue;
            }

            if (array_key_exists($name, self::MANUAL_ONLY)) {
                $this->assertGreaterThan(80, strlen(self::MANUAL_ONLY[$name]),
                    "{$name}'s MANUAL_ONLY reason is too short to be a reason. Say what the "
                    . 'harness measures and why no single test class can be the other half of it.');

                continue;
            }

            $orphans[] = $name;
        }

        sort($orphans);

        $this->assertSame([], $orphans,
            "A browser harness is an orphan: no committed test names it and it is not declared.\n\n"
            . "The harnesses are MANUAL-BY-DESIGN, not CI gates, for the reasons in this file's "
            . "header and in PHASE-03-BROWSER-HARNESS-DISPOSITION.md. That decision only holds if "
            . "each one is anchored to something the suite runs: otherwise its subject can be "
            . "renamed or deleted with nothing saying so, and the evidence directory it filled "
            . "goes on looking authoritative while measuring a surface that has moved.\n\n"
            . "Name the owning test in the harness's header -- the test that asserts in source "
            . "what the harness measures in a browser -- or declare it in MANUAL_ONLY with the "
            . "reason it has none.\n\nFound:\n  " . implode("\n  ", $orphans));
    }

    #[Test]
    public function test_no_ci_workflow_names_a_browser_harness(): void
    {
        $ciFiles = [];
        $root = $this->repoPath('.github');

        if (is_dir($root)) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($it as $file) {
                if ($file->isFile()) {
                    $ciFiles[$file->getPathname()] = (string) file_get_contents($file->getPathname());
                }
            }
        }

        $this->assertNotEmpty($ciFiles,
            'PREMISE: nothing was read under .github/, so this axis would pass vacuously.');

        $gated = [];

        foreach ($this->harnesses() as $harness) {
            $name = basename($harness);

            foreach ($ciFiles as $path => $contents) {
                if (str_contains($contents, $name)) {
                    $gated[] = str_replace($this->repoPath() . '/', '', $path) . ' names ' . $name;
                }
            }
        }

        sort($gated);

        $this->assertSame([], $gated,
            "A CI workflow names a browser harness, and the standing decision is that none does.\n\n"
            . "THIS IS NOT A PROHIBITION. It is the requirement that promoting a manual tool to a "
            . "required gate be deliberate: a harness in CI needs Chromium, a served application "
            . "and in three cases a seeded fixture, and a gate that goes red for an environment "
            . "reason stops being read -- this repository already records four roster scripts "
            . "'asserting nothing' while printing skips against a running server.\n\n"
            . "If a harness should become a gate, say so in "
            . "PHASE-03-BROWSER-HARNESS-DISPOSITION.md, move this assertion to name the exception, "
            . "and make the job fail rather than skip when its preconditions are absent.\n\n"
            . "Found:\n  " . implode("\n  ", $gated));
    }
}
