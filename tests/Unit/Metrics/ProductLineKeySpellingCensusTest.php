<?php

namespace Tests\Unit\Metrics;

use App\Support\TopSellersByRevenue;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * THE `qty`/`quantity` CENSUS, WHICH TWO DOCBLOCKS QUOTED AND NOTHING CHECKED.
 * =================================================================================================
 *
 * `App\Support\TopSellersByRevenue` reads a product line defensively -- `qty` then `quantity`,
 * `price` then `orignal_price` -- and its docblock justified that with a census: *"Measured across
 * `app/` and the vendored modules ... `product_id` 97 sites, `price` 56, `final_price` 37,
 * `variant_id` 36, `quantity` 33 and `qty` 23"*. `TopSellersRevenueAccuracyTest`'s own docblock
 * restated four of those six numbers. Neither was asserted by anything.
 *
 * IT DID NOT REPRODUCE, AND THE REASON IS BOTH HALVES OF WHAT A STALE FIGURE CAN BE WRONG ABOUT.
 * Measured 2026-12-01:
 *
 *   1. **The scope sentence was wrong about its own scope.** Those six numbers are reproduced
 *      EXACTLY -- 97, 56, 37, 36, 33, 23 -- by
 *      `grep -roh --include='*.php' "'<key>' *=>" app | wc -l`, over **`app/` ALONE**, at the
 *      commit that wrote them (`59c79155d`, 2026-11-01). Add `packages/workdo` and not one of the
 *      six matches. So *"across `app/` and the vendored modules"* described a census that had not
 *      been run, which is why a later reader measuring the stated scope concluded the figures were
 *      invented. **The app+packages figures at that commit, both ways, since a commit message for
 *      this change quoted one under the other's label:** the same grep answers **124, 70, 47, 38,
 *      45, 30**, and the tokenised writer-position census answers **127, 68, 51, 41, 49, 32**.
 *      Neither reproduces the docblock's six, which is the point; mixing the two labels is the
 *      smaller version of the mistake this whole file is about.
 *   2. **And they had since drifted.** The same `app/`-only census on this head answers 122, 58,
 *      41, 52, 38, 26.
 *
 * The original census also counted COMMENTS, which in this particular file is not academic: the
 * docblock making the claim is one `'quantity' =>` away from counting itself.
 *
 * SO THE DEFINITION IS NOW STATED PRECISELY, WIDENED TO THE SCOPE THE SENTENCE ALWAYS CLAIMED, AND
 * ASSERTED FROM THE DOCBLOCKS THEMSELVES. The figures are parsed out of both files and compared
 * against the census computed here, so neither copy can drift and a tree that gains a writer says
 * so in a red test rather than in nobody noticing.
 *
 * WHAT THE CENSUS COUNTS, exactly: every `*.php` under `app/` and `packages/workdo/`, tokenised, in
 * which a single- or double-quoted string equal to the key is followed -- whitespace and comments
 * skipped -- by `=>`. That is the WRITER position: somebody building a line that names this key.
 * Reads (`$line['qty']`) are deliberately not counted; the claim is about what writers emit.
 *
 * `TestCase`, not `Tests\TestCase`: this boots no application. `TopSellersByRevenue::lineRevenue()`
 * is a pure static over an array.
 */
final class ProductLineKeySpellingCensusTest extends TestCase
{
    /** The keys the two docblocks quote, in the order they quote them. */
    private const KEYS = ['product_id', 'price', 'final_price', 'variant_id', 'quantity', 'qty'];

    private const ROOTS = ['app', 'packages/workdo'];

    private const QUOTING_FILES = [
        'app/Support/TopSellersByRevenue.php',
        'tests/Feature/Merchant/TopSellersRevenueAccuracyTest.php',
    ];

    /** @var array<string,array{writes:int,files:int}>|null */
    private static ?array $census = null;

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * @return array<string,array{writes:int,files:int}>
     */
    private function census(): array
    {
        if (self::$census !== null) {
            return self::$census;
        }

        $writes = array_fill_keys(self::KEYS, 0);
        $files = array_fill_keys(self::KEYS, []);
        $scanned = 0;

        foreach (self::ROOTS as $relative) {
            $root = $this->root() . '/' . $relative;

            if (! is_dir($root)) {
                continue;
            }

            $walk = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)
            );

            foreach ($walk as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $scanned++;
                $tokens = @token_get_all((string) file_get_contents($file->getPathname()));
                $count = count($tokens);

                for ($i = 0; $i < $count; $i++) {
                    $token = $tokens[$i];

                    if (! is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING) {
                        continue;
                    }

                    $value = trim($token[1], "'\"");

                    // The literal must be the WHOLE string, so `'qty_total'` is not a `qty` site.
                    if (! in_array($value, self::KEYS, true)
                        || ($token[1] !== "'" . $value . "'" && $token[1] !== '"' . $value . '"')) {
                        continue;
                    }

                    for ($j = $i + 1; $j < $count; $j++) {
                        $next = $tokens[$j];

                        if (is_array($next)
                            && in_array($next[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                            continue;
                        }

                        if (is_array($next) && $next[0] === T_DOUBLE_ARROW) {
                            $writes[$value]++;
                            $files[$value][$file->getPathname()] = true;
                        }

                        break;
                    }
                }
            }
        }

        $this->assertGreaterThan(
            2000,
            $scanned,
            'the census scanned almost nothing, so every figure below would be about an empty tree'
        );

        self::$census = [];

        foreach (self::KEYS as $key) {
            self::$census[$key] = ['writes' => $writes[$key], 'files' => count($files[$key])];
        }

        return self::$census;
    }

    /**
     * The figures a file states, in the deterministic form both docblocks now use: `` `key` = N ``.
     *
     * @return array<string,int>
     */
    private function statedFigures(string $relativePath): array
    {
        $source = (string) file_get_contents($this->root() . '/' . $relativePath);
        $stated = [];

        // Normalised first: the list wraps across docblock lines, so `qty` and its number are
        // separated by "\n * " in the file. An earlier version of this parser read five of six.
        $flat = preg_replace('/\s+/', ' ', $source);

        if (preg_match_all('/`(' . implode('|', self::KEYS) . ')` = (\d+)/', (string) $flat, $m, PREG_SET_ORDER)) {
            foreach ($m as $hit) {
                $stated[$hit[1]] = (int) $hit[2];
            }
        }

        return $stated;
    }

    public function test_the_premise_both_quoting_files_are_where_this_test_says(): void
    {
        foreach (self::QUOTING_FILES as $relative) {
            $this->assertFileExists($this->root() . '/' . $relative);
        }
    }

    public function test_every_key_the_docblocks_name_really_is_written_somewhere(): void
    {
        foreach ($this->census() as $key => $seen) {
            $this->assertGreaterThan(
                0,
                $seen['writes'],
                "the census found no writer naming `{$key}`, so the claim about it is about nothing"
            );
        }
    }

    /**
     * THE RATCHET. Both docblocks state the whole six-key list, and both are compared against the
     * census rather than against each other -- two copies agreeing with one another is exactly how
     * a duplicated figure survives.
     */
    public function test_each_quoting_docblock_states_the_census_it_was_measured_from(): void
    {
        $census = $this->census();

        foreach (self::QUOTING_FILES as $relative) {
            $stated = $this->statedFigures($relative);

            $this->assertSame(
                self::KEYS,
                array_keys($stated),
                $relative . ' does not state the six-key census in the parseable `key` = N form. '
                . 'Expected every key of: ' . implode(', ', self::KEYS)
            );

            foreach (self::KEYS as $key) {
                $this->assertSame(
                    $census[$key]['writes'],
                    $stated[$key],
                    $relative . " states `{$key}` = {$stated[$key]} and the census measures "
                    . $census[$key]['writes'] . '. Re-measure and correct the docblock; do not '
                    . 'relax this assertion. Definition: a quoted literal equal to the key, '
                    . 'followed by `=>`, in any *.php under ' . implode(' and ', self::ROOTS)
                    . ', tokenised so comments do not count.'
                );
            }
        }
    }

    /**
     * THE PROPERTY THE NUMBERS EXIST TO SUPPORT, asserted separately from the numbers.
     *
     * A census is evidence for a design decision -- read both spellings -- and if that decision
     * were reverted every figure above would still be correct. So the reader is driven too.
     */
    public function test_both_quantity_spellings_are_in_real_use_and_both_are_read(): void
    {
        $census = $this->census();

        foreach (['qty', 'quantity'] as $spelling) {
            $this->assertGreaterThan(
                1,
                $census[$spelling]['files'],
                "`{$spelling}` is written in {$census[$spelling]['files']} file(s); if that ever "
                . 'reaches zero the defensive read for it can go, but not before'
            );
        }

        // Driven, not inferred: a reader that knew one spelling would answer 0.0 for the other.
        $this->assertSame(60.0, TopSellersByRevenue::lineRevenue(['qty' => 3, 'price' => 20]));
        $this->assertSame(20.0, TopSellersByRevenue::lineRevenue(['quantity' => 4, 'price' => 5]));
        $this->assertSame(20.0, TopSellersByRevenue::lineRevenue(['qty' => 2, 'quantity' => 9, 'price' => 10]));
    }
}
