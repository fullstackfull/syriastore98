<?php

namespace Tests\Unit\Governance;

use Tests\TestCase;

/**
 * EVERY CONFIRMED PHASE 04 FINDING HAS A DISPOSITION, AND THE DOCUMENT THAT SAYS SO IS DERIVED.
 * =================================================================================================
 *
 * `P04-GOV-01` carries the owner's standing rule — *"EVERY ORIGINAL REQUIREMENT MUST REMAIN
 * ACCOUNTED FOR"* — and records what Phase 04's closure was missing: *"No disposition line for ~60
 * confirmed medium/low findings"*, with the ask being *"every one of the 94 confirmed rows an
 * explicit disposition"*.
 *
 * NINETY-FOUR HAND-WRITTEN LINES WOULD BE NINETY-FOUR FIGURES NOBODY CHECKS. That mistake has
 * already been made one directory along: the performance baseline's hand-written README disagreed
 * with its own data file about four figures and reached the OPPOSITE conclusion on a threshold, and
 * `CLAUDE.md` names the shape — *a duplicated figure is only safe if something checks it*. So the
 * dispositions are derived by `render-findings-dispositions.php` from where each id is actually
 * named, and this file asserts the committed document is that script's output, byte for byte, by
 * running the script's own `--check` rather than re-deriving the content here. A test that
 * re-implemented the rendering would be a second copy of the thing whose duplication is the defect.
 *
 * THE PREMISE CASE IS THE IMPORTANT ONE, AND IT EXISTS BECAUSE THE PARSER ALREADY LIED TO ME ONCE.
 * The register bolds the ids in its high-severity table (`**P4-F001**`) and does not in the medium
 * and low tables (`P4-F002`). The first pattern required the asterisks, parsed **18 of 94 rows**,
 * and reported **zero undisposed findings** — which is the answer this requirement would most like
 * to hear and the one a reader would have believed. A parser that silently matches a third of its
 * input looks exactly like a clean result. So the premise asserts the parsed total against the
 * register's OWN section headings, which state their counts, rather than against a number this file
 * chose.
 */
final class Phase04FindingDispositionsAreGeneratedTest extends TestCase
{
    private const GENERATOR = 'docs/development/phase-4/tools/render-findings-dispositions.php';
    private const DOCUMENT = 'docs/development/phase-4/PHASE-04-FINDINGS-DISPOSITIONS.md';
    private const REGISTER = 'docs/development/phase-4/PHASE-04-FINDINGS-REGISTER.md';

    private function document(): string
    {
        return (string) file_get_contents(base_path(self::DOCUMENT));
    }

    /**
     * THE REGISTER'S OWN STATED COUNTS, read from its `## … confirmed (N)` headings.
     *
     * @return array<string,int>
     */
    private function declaredSectionCounts(): array
    {
        preg_match_all('/^## (.+?) \((\d+)\)$/m',
            (string) file_get_contents(base_path(self::REGISTER)), $m, PREG_SET_ORDER);

        $counts = [];

        foreach ($m as $heading) {
            $counts[trim($heading[1])] = (int) $heading[2];
        }

        return $counts;
    }

    public function test_the_premise_the_parser_reads_every_confirmed_row_and_not_a_third_of_them(): void
    {
        $declared = $this->declaredSectionCounts();

        $this->assertNotEmpty($declared,
            'PREMISE: no `## … (N)` section headings were read from the findings register, so there '
            . 'is nothing to check the parsed total against.');

        $confirmed = 0;

        foreach ($declared as $section => $count) {
            $lower = strtolower($section);

            if (str_contains($lower, 'confirmed') && ! str_contains($lower, 'refuted')) {
                $confirmed += $count;
            }
        }

        $this->assertGreaterThan(50, $confirmed,
            'PREMISE: the register declares fewer than 50 confirmed findings across its own section '
            . 'headings. Either the register was restructured or the heading pattern no longer '
            . 'matches -- do not relax this against a broken read.');

        $this->assertMatchesRegularExpression(
            '/\| \*\*total confirmed\*\* \| \*\*' . $confirmed . '\*\* \|/',
            $this->document(),
            sprintf(
                'The generated document counts a different number of confirmed findings than the '
                . "register's own section headings declare (%d). This is the failure that already "
                . 'happened once: the high-severity table bolds its ids and the other two do not, so '
                . 'a pattern requiring the asterisks parsed 18 of 94 and reported ZERO undisposed '
                . 'findings. A parser that matches a third of its input looks like a clean result.',
                $confirmed
            )
        );
    }

    public function test_the_committed_document_is_exactly_what_the_generator_produces(): void
    {
        $command = escapeshellcmd('php') . ' ' . escapeshellarg(base_path(self::GENERATOR)) . ' --check';
        $output = [];
        $status = 0;
        exec($command . ' 2>&1', $output, $status);

        $this->assertSame(0, $status,
            "The committed PHASE-04-FINDINGS-DISPOSITIONS.md is not the generator's output.\n\n"
            . implode("\n", $output) . "\n\n"
            . "Every disposition must be derived from where the id is actually named, because 94 "
            . "hand-written lines are 94 figures nobody checks. Run:\n"
            . '  php ' . self::GENERATOR);
    }

    /**
     * THE GENERATOR'S OWN POSITIVE CONTROL. Without it, a `--check` that always exited 0 would make
     * the case above pass forever against any document at all.
     */
    public function test_the_check_mode_really_fails_when_the_document_does_not_match(): void
    {
        $path = base_path(self::DOCUMENT);
        $original = (string) file_get_contents($path);

        try {
            file_put_contents($path, $original . "\nnot the generated file\n");

            $command = escapeshellcmd('php') . ' ' . escapeshellarg(base_path(self::GENERATOR)) . ' --check';
            $output = [];
            $status = 0;
            exec($command . ' 2>&1', $output, $status);

            $this->assertSame(1, $status,
                'the generator\'s --check did not fail on a document that has been edited, so a '
                . 'green run of the case above means nothing. Output: ' . implode("\n", $output));
        } finally {
            file_put_contents($path, $original);
        }
    }

    /**
     * AND THE UNDISPOSED SET IS REAL, spot-checked in BOTH directions against the files themselves.
     * A census that reported everything as undisposed would satisfy the cases above just as well as
     * a correct one.
     */
    public function test_the_undisposed_set_is_measured_and_not_merely_asserted(): void
    {
        $document = $this->document();

        preg_match('/\| \*\*undisposed\*\* \| \*\*(\d+)\*\* \|/', $document, $m);

        $this->assertNotEmpty($m, 'the document no longer states an undisposed count.');

        $undisposed = (int) $m[1];

        /* Pull the ids out of the undisposed table: the rows between its heading and the next one. */
        $start = strpos($document, '## 1. Undisposed');
        $end = strpos($document, '## 2. Every confirmed finding');
        $ids = [];

        preg_match_all('/^\| `(P4-F\d+)` \|/m', substr($document, (int) $start, (int) $end - (int) $start), $found);
        $ids = $found[1];

        $this->assertCount($undisposed, $ids,
            'the undisposed COUNT and the undisposed TABLE disagree, so one of them is wrong.');

        foreach ($ids as $id) {
            $this->assertSame([], $this->filesNaming($id), sprintf(
                '`%s` is listed as undisposed but IS named outside the findings register: %s. The '
                . 'census is over-reporting, which would send somebody to write a disposition that '
                . 'already exists.',
                $id,
                implode(', ', $this->filesNaming($id))
            ));
        }

        /* THE OTHER DIRECTION: a finding the document calls covered must really be named. */
        preg_match_all('/^\| `(P4-F\d+)` \| [^|]+ \| test \|/m', $document, $covered);

        $this->assertNotEmpty($covered[1],
            'the document reports no finding as driven by a test, which would make the check below '
            . 'vacuous. Either the census broke or every finding really is undisposed -- read it.');

        $sample = array_slice($covered[1], 0, 5);

        foreach ($sample as $id) {
            $this->assertNotSame([], $this->filesNaming($id), sprintf(
                '`%s` is reported as driven by a test and is named by no file under tests/. The '
                . 'census is under-reporting, which is the direction that hides work.',
                $id
            ));
        }
    }

    /**
     * The corpus, read ONCE: path => searchable content, with PHP comments stripped.
     *
     * TWO REASONS, AND THE FIRST IS THIS FILE. Its own docblock quotes two finding ids to explain a
     * parser defect, so an unstripped search finds them here and reports two findings as "driven by
     * a test" because a file ABOUT the census mentions them. `CLAUDE.md` records that shape eight
     * times in three syntaxes. The generator strips for the same reason, and the two must agree or
     * this test contradicts the document it is checking.
     *
     * The second reason is the measurement itself: a finding named only in a COMMENT is not driven
     * by a test.
     *
     * Read once rather than per id, because walking `tests/` 94 times took 107 seconds.
     *
     * @var array<string,string>|null
     */
    private static ?array $corpus = null;

    /** @return array<string,string> */
    private function corpus(): array
    {
        if (self::$corpus !== null) {
            return self::$corpus;
        }

        $corpus = [];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(base_path('tests'), \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($it as $entry) {
            if (! $entry->isFile() || ! preg_match('/\.(php|cjs|py|md|json|sh)$/', $entry->getFilename())) {
                continue;
            }

            $path = ltrim(str_replace(base_path(), '', $entry->getPathname()), '/');
            $corpus[$path] = str_ends_with($path, '.php')
                ? $this->stripped((string) file_get_contents($entry->getPathname()))
                : (string) file_get_contents($entry->getPathname());
        }

        foreach ([
            'docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md',
            'docs/development/MASTER-PLAN-GAP-REGISTER.md',
        ] as $file) {
            $corpus[$file] = (string) file_get_contents(base_path($file));
        }

        return self::$corpus = $corpus;
    }

    private function stripped(string $source): string
    {
        $out = '';

        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    continue;
                }

                $out .= $token[1];

                continue;
            }

            $out .= $token;
        }

        return $out;
    }

    /** @return list<string> */
    private function filesNaming(string $id): array
    {
        $found = [];

        foreach ($this->corpus() as $path => $content) {
            if (str_contains($content, $id)) {
                $found[] = $path;
            }
        }

        sort($found);

        return $found;
    }
}
