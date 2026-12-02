<?php

namespace Tests\Unit\Governance;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A `GAP-` ID CITED IN THE CODE MUST BE LOOKABLE UP.
 * =================================================================================================
 *
 * WHY THIS EXISTS, and it is three pieces of landed work rather than a hypothesis.
 *
 * Measured 2026-12-02 across `app/`, `tests/`, `config/`, `routes/` and `database/`: `GAP-524`,
 * `GAP-525` and `GAP-528` were cited in **5, 11 and 6 first-party files** and the gap register had
 * no row for any of them. Each is real, finished work with a passing test behind it -- the category
 * form offering parents the handler refuses, four copies of the coupon spend rule expressing three
 * different rules, and a money formatter printing a space for "without space". A reader meeting
 * `GAP-528` in `app/Helper/helper.php` had nowhere to find out what it was.
 *
 * That is the same defect as an escalation nobody can look up. `OwnerDecisionPackageIntegrityTest`
 * exists because `GAP-257`'s disposition read "belongs with an owner decision" for weeks while the
 * package contained no entry for it; this file is its counterpart one level down. An id is a
 * promise that somewhere there is a row saying what it means, and a promise nothing checks is how
 * `GAP-530`/`J182` -- a cross-tenant storage question -- was raised, measured, and put to nobody.
 *
 * THE SAFE SET IS ENUMERATED, NOT THE DANGEROUS ONE. Every `GAP-<n>` in first-party source is a
 * citation that must resolve, BY DEFAULT. There is exactly one exception, and it is small enough to
 * state: a reserved id BLOCK is written as a range -- "the money lane's is `GAP-440`-`GAP-459`" --
 * and its endpoints name capacity rather than a finding. An id is excluded only when EVERY
 * occurrence of it sits inside such a range. A citation in a shape nobody anticipated fails, which
 * is the direction that gets read. `CLAUDE.md`: "a list of dangerous spellings is always short by
 * the one nobody thought of."
 *
 * `docs/` IS NOW IN SCOPE, and the lane whose rows made that possible ran this census against its
 * own tree first and reported what it would do: nine ids in an evidence document (`GAP-640`...
 * `GAP-648`, including 251 strings that render English on the Arabic page) which it then wrote rows
 * for, and SIX it predicted as false positives. Three of those six were real -- forward references
 * to rows on branches not yet merged, which resolve at integration and did. The other three were
 * the upper bounds of `GAP-440`-`GAP-459`, `GAP-460`-`GAP-479` and `GAP-480`-`GAP-499`, every one a
 * reserved-BLOCK bound in the register's own prose, which is exactly the exception below and the
 * reason it exists rather than being an afterthought. A census that reports a range bound as a
 * missing finding teaches its next reader to ignore it.
 *
 * NOTE THE SHAPE OF THE SENTENCE ABOVE. It had to be rewritten: naming those three ids BARE, in a
 * docblock explaining that bare bounds are excluded, made this file itself fail its own assertion.
 * The rule applies to the rule's own documentation, and that is not a curiosity -- it is the
 * cheapest possible proof that the exception is keyed on the WRITING and not on the file.
 *
 * Both directions are pinned: a premise case asserts the census still finds citations and still
 * finds the register's rows, so it cannot pass by reading nothing.
 */
class CitedGapIdsAreRegisteredTest extends TestCase
{
    private const REGISTER = 'docs/development/MASTER-PLAN-GAP-REGISTER.md';

    /** First-party trees whose citations must resolve. */
    private const TREES = ['app', 'tests', 'config', 'routes', 'database', 'docs'];

    /** @return list<string> every id the register declares as a row */
    private function registeredIds(): array
    {
        $register = (string) file_get_contents(base_path(self::REGISTER));

        preg_match_all('/^\| `(GAP-\d+)` \|/m', $register, $m);

        return array_values(array_unique($m[1]));
    }

    /**
     * @return array<string,list<string>> id => the files citing it
     */
    private function citations(): array
    {
        $found = [];

        foreach (self::TREES as $tree) {
            $directory = new \RecursiveDirectoryIterator(
                base_path($tree),
                \FilesystemIterator::SKIP_DOTS
            );

            foreach (new \RecursiveIteratorIterator($directory) as $file) {
                /** @var \SplFileInfo $file */
                if (! $file->isFile() || ! in_array($file->getExtension(), ['php', 'md'], true)) {
                    continue;
                }

                $source = (string) file_get_contents($file->getPathname());

                if (! str_contains($source, 'GAP-')) {
                    continue;
                }

                preg_match_all('/\b(GAP-\d+)\b/', $source, $m);

                foreach (array_unique($m[1]) as $id) {
                    $found[$id][] = str_replace(base_path() . '/', '', $file->getPathname());
                }
            }
        }

        return $found;
    }

    /**
     * Does this id occur anywhere other than as an endpoint of a reserved-block range?
     *
     * The range forms in use are a hyphen, an en dash, an em dash, an ellipsis character and three
     * dots, with or without surrounding spaces and with or without backticks.
     */
    private function appearsOutsideARange(string $source, string $id): bool
    {
        $quoted = preg_quote($id, '/');

        $total = preg_match_all('/\b' . $quoted . '\b/', $source);

        $asStart = preg_match_all(
            '/`?' . $quoted . '`?\s*(?:[-\x{2013}\x{2014}\x{2026}]|\.\.\.)\s*`?GAP-\d+`?/u',
            $source
        );

        $asEnd = preg_match_all(
            '/`?GAP-\d+`?\s*(?:[-\x{2013}\x{2014}\x{2026}]|\.\.\.)\s*`?' . $quoted . '`?/u',
            $source
        );

        return $total > ($asStart + $asEnd);
    }

    #[Test]
    public function test_premise_the_census_reads_both_sides(): void
    {
        $this->assertGreaterThan(100, count($this->registeredIds()),
            'Fewer than 100 rows found in the gap register. The row pattern has gone blind, and a '
            . 'blind pattern would report every citation in the repository as unregistered -- loud, '
            . 'but for the wrong reason.');

        $this->assertGreaterThan(100, count($this->citations()),
            'Fewer than 100 distinct GAP ids cited across ' . implode(', ', self::TREES) . '. The '
            . 'citation scan has gone blind, and THAT direction passes this test by measuring '
            . 'nothing -- which is the dangerous one.');
    }

    #[Test]
    public function test_every_gap_id_cited_in_first_party_code_has_a_register_row(): void
    {
        $registered = $this->registeredIds();
        $unregistered = [];

        foreach ($this->citations() as $id => $files) {
            if (in_array($id, $registered, true)) {
                continue;
            }

            // Excluded only when every occurrence in every citing file is inside a reserved range.
            $outsideSomewhere = false;

            foreach ($files as $relative) {
                $source = (string) file_get_contents(base_path($relative));

                if ($this->appearsOutsideARange($source, $id)) {
                    $outsideSomewhere = true;

                    break;
                }
            }

            if ($outsideSomewhere) {
                $unregistered[$id] = $files;
            }
        }

        ksort($unregistered);

        $this->assertSame([], $unregistered, sprintf(
            "These GAP ids are cited in first-party code and the register has no row for them:\n\n%s\n\n"
            . "An id is a promise that a row somewhere says what it means. Measured 2026-12-02, "
            . "GAP-524, GAP-525 and GAP-528 were cited in 5, 11 and 6 files with no row -- three "
            . "pieces of finished work, one of them a money-formatter defect, that a reader meeting "
            . "the id in a comment could not resolve. Add the row (the measured schema is "
            . "`| gap | decision id(s) | phase | measured | next action |`, five cells), update the "
            . "register header's own two figures, and run GapRegisterConsistencyTest, which asserts "
            . "them in both directions. If the id is a RESERVED BLOCK endpoint, write it as a range "
            . "(`GAP-440`-`GAP-459`) and it is excluded.",
            implode("\n", array_map(
                fn ($id, $files) => "  {$id}: " . count($files) . ' file(s) -- ' . implode(', ', array_slice($files, 0, 3)),
                array_keys($unregistered),
                $unregistered
            ))
        ));
    }
}
