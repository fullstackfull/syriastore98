<?php

namespace Tests\Unit\Commerce;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `??` AFTER A COMPARISON IS ALWAYS A DEFECT, AND THE FIRST CENSUS OF IT WAS SHORT BY TEN.
 * =================================================================================================
 *
 * `??` is the LOWEST-precedence operator in `$a <= $b ?? $c && $d`, so PHP reads it as
 * `($a <= $b) ?? ($c && $d)`. The left operand is a bool and can never be null, so the `??` never
 * fires and **everything to its right is dead** — including any `&&` clause the author wrote
 * believing it was part of the condition.
 *
 * MEASURED, not reasoned:
 *
 *     php -r '$P=5;$O=5;$S="allow"; var_dump($P <= $O ?? 0&& $S == "not_allow");'   // true
 *     php -r '$P=5;$O=5;$S="allow"; var_dump(($P <= $O) && ($S == "not_allow"));'   // false
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT IT COST, AND IT WAS A SHIPPED FEATURE RATHER THAN A STYLE POINT
 * -------------------------------------------------------------------------------------------------
 * Nine sites in `Api\ApiController` — four in `cart_list()`, five in `addtocart()` — wrote
 * `... <= $threshold ?? 0 && $x->stock_order_status == 'not_allow'`. With the second clause dead,
 * the branch refused on the THRESHOLD ALONE, so a product carrying the merchant's explicit
 * permission to backorder (`allow`, `notify_customer`) was refused, and a `track_stock = 0`
 * product — whose `product_stock` column is not maintained and is normally 0 — was refused too.
 * `cart_list`'s arm `return`s an error for the WHOLE basket read, which `place_order`, `ordersave`
 * and `payment_list` all sit behind. That is the opposite direction from `GAP-1008`'s oversell: an
 * oversell lets through what should be refused, and this refused what the merchant had allowed.
 *
 * Five more sites in `PayUPaymentController::getProductStatus()` killed
 * `stock_order_status == 'notify_customer'`, so the back-in-stock mail went to the ordering
 * customer for every product at or below the threshold rather than only the flagged ones.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY THIS CENSUS ENUMERATES THE SAFE SET
 * -------------------------------------------------------------------------------------------------
 * The `#137` audit found the defect by grepping the literal `'?? 0&&'`, which matched **four**
 * sites. The real population was **FOURTEEN**, across three spellings — `?? 0`, `?? ''` and
 * `?? '0'`, the last two in methods the first grep never looked at. That is CLAUDE.md §3 exactly:
 * *"a list of dangerous spellings is always short by the one nobody thought of."*
 *
 * So this test inverts it. It walks PHP's own token stream, tracks parenthesis/bracket/brace depth,
 * and for every `T_COALESCE` walks LEFT at that same depth to the start of the expression. A site
 * is SAFE when nothing in that left operand is a comparison. Anything else is a defect **by
 * default**, so `?? null`, `?? '0.00'`, `?? $fallback` or a spelling nobody has written yet all
 * fail this test rather than hiding from it.
 *
 * THE WALK STOPS AT THE RIGHT TOKENS, and each stop is a real expression boundary rather than a
 * convenience: `;` `,` `{` `}` end the statement or list element; `=`, `=>` and `??=` end an
 * assignment's right-hand side; and `?` / `:` end a ternary arm. Without the ternary stop,
 * `$a == $b ? $c : ($d ?? $e)` would be reported, because `==` really does sit to the left of that
 * `??` at the same depth — and it is harmless there, since the ternary has already consumed it.
 *
 * COMMENTS AND DOC COMMENTS ARE DROPPED FROM THE STREAM, so this file's own prose about `?? 0&&`
 * cannot satisfy or break its own census — the trap CLAUDE.md records being hit eight times.
 *
 * @see \App\Support\Commerce\BackorderPolicy  the predicate these sites will eventually ask
 */
final class CoalescePrecedenceCensusTest extends TestCase
{
    /**
     * The trees this census owns.
     *
     * `app/` is first-party and must be clean. `packages/workdo/` is vendored and must NOT be
     * edited (CLAUDE.md §2), so it is deliberately out of scope here: a defect there is reported
     * and worked around host-side, never fixed in place, and a ratchet over it would demand an
     * edit this project forbids.
     */
    private const ROOTS = ['app'];

    /**
     * Comparison tokens, as PHP's own tokenizer names them. `<` and `>` arrive as single-character
     * tokens rather than named ones, so they are handled separately below.
     */
    private const COMPARISON_TOKENS = [
        T_IS_SMALLER_OR_EQUAL,
        T_IS_GREATER_OR_EQUAL,
        T_IS_EQUAL,
        T_IS_IDENTICAL,
        T_IS_NOT_EQUAL,
        T_IS_NOT_IDENTICAL,
        T_SPACESHIP,
    ];

    // =============================================================================================
    //  THE PREMISE: THE DETECTOR SEES THE DEFECT IT IS LOOKING FOR
    // =============================================================================================

    /**
     * WITHOUT THIS, A ZERO FROM THE CENSUS BELOW MEANS NOTHING. A detector that reports zero
     * because it recognises nothing is indistinguishable from a clean tree, and this project has
     * shipped exactly that: a route-coverage gate that *"reported 13 undriven routes where there
     * are ZERO"* because it keyed on one spelling of a path.
     *
     * All five shapes the real population used, plus five controls that must NOT be reported.
     */
    #[Test]
    public function test_premise_the_detector_catches_every_spelling_and_passes_the_safe_ones(): void
    {
        $defects = [
            'the literal the first grep found' => '<?php if ($a <= $b ?? 0&& $c == "x") { }',
            'the empty-string spelling it missed' => '<?php if ($a < $b ?? \'\' && $c == "x") { }',
            'the quoted-zero spelling it missed' => '<?php if ($a <= $b ?? \'0\' && $c == "x") { }',
            'no trailing clause at all, still dead' => '<?php if ($a <= $b ?? \'0\') { }',
            'a spelling nobody has written yet' => '<?php if ($a >= $b ?? $fallback) { }',
            'strict equality, inside a disjunction' => '<?php if (($a === $b ?? null && $c) || $d) { }',
            'a bare greater-than, single-char token' => '<?php $x = $a > $b ?? 0 && $c;',
        ];

        foreach ($defects as $why => $src) {
            $this->assertNotSame([], $this->coalesceAfterComparison($src), sprintf(
                'the detector did NOT see %s. Every count this file reports is then a lower bound '
                . 'of unknown looseness, and a green run says nothing.',
                $why
            ));
        }

        $safe = [
            'a plain null-coalesce on an array fetch' => '<?php $x = $a[\'k\'] ?? 0;',
            'the coalesce INSIDE the comparison, which is the fix' => '<?php if ($a <= ($b ?? 0) && $c == "x") { }',
            'a comparison consumed by a ternary before the coalesce' => '<?php $x = $a == $b ? $c : ($d ?? $e);',
            'a comparison in an earlier array element' => '<?php $x = [$a == $b, $c ?? 0];',
            'a comparison in an earlier statement' => '<?php $x = $a == $b; $y = $c ?? 0;',
            'a comparison inside a nested call, at another depth' => '<?php $x = f($a == $b) ?? 0;',
            'a null-coalescing assignment' => '<?php $x = $a == $b; $y ??= 0;',
        ];

        foreach ($safe as $why => $src) {
            $this->assertSame([], $this->coalesceAfterComparison($src), sprintf(
                'the detector reported %s as a defect. A census that refuses correct code gets '
                . 'switched off, and this one would then be the thing standing between a money '
                . 'path and a silent dead clause.',
                $why
            ));
        }
    }

    // =============================================================================================
    //  THE RATCHET
    // =============================================================================================

    /**
     * ZERO SITES IN `app/`, AND THE FAILURE MESSAGE NAMES EVERY ONE.
     *
     * **IF THIS GOES RED, DO NOT ADD AN EXEMPTION.** The fix is always the same two characters:
     * put the coalesce inside the comparison's right operand —
     * `$a <= ($b ?? 0) && $c` — which is what the author meant in all fourteen original sites.
     */
    #[Test]
    public function test_no_site_in_app_puts_a_coalesce_after_a_comparison(): void
    {
        $sites = [];

        foreach ($this->phpFiles() as $path) {
            $source = (string) file_get_contents($path);

            if (! str_contains($source, '??')) {
                continue;
            }

            foreach ($this->coalesceAfterComparison($source) as $line) {
                $text = explode("\n", $source)[$line - 1] ?? '';
                $sites[] = sprintf('%s:%d  %s', $path, $line, trim($text));
            }
        }

        $this->assertSame([], $sites, sprintf(
            "a `??` sits to the right of a comparison at %d site(s). PHP reads `\$a <= \$b ?? \$c "
            . "&& \$d` as `(\$a <= \$b) ?? (\$c && \$d)`, so the `??` can never fire and every "
            . "clause after it is DEAD CODE — which is how nine sites in `Api\\ApiController` "
            . "refused every backorder-enabled and stock-untracked product from the cart. Put the "
            . "coalesce inside the comparison: `\$a <= (\$b ?? 0) && \$d`.\n\n%s",
            count($sites),
            implode("\n", $sites)
        ));
    }

    // =============================================================================================
    //  THE SCANNER
    // =============================================================================================

    /**
     * The lines of every `??` whose left operand carries a comparison at the same depth.
     *
     * @return list<int>
     */
    private function coalesceAfterComparison(string $source): array
    {
        $tokens = @token_get_all($source);

        if ($tokens === false || $tokens === []) {
            return [];
        }

        /** @var list<array{0: int|null, 1: string, 2: int, 3: int}> $flat */
        $flat = [];
        $depth = 0;
        $line = 1;

        foreach ($tokens as $token) {
            if (is_array($token)) {
                $line = $token[2];

                /*
                 * COMMENTS ARE DROPPED. A docblock containing `?? 0&&` — such as this file's own,
                 * and the two block comments the repair left in `ApiController` and
                 * `PayUPaymentController` — must not be able to satisfy or break the census.
                 * CLAUDE.md records this trap being hit eight times in three syntaxes.
                 */
                if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true)) {
                    continue;
                }

                $flat[] = [$token[0], $token[1], $line, $depth];

                continue;
            }

            if ($token === '(' || $token === '[' || $token === '{') {
                $flat[] = [null, $token, $line, $depth];
                $depth++;

                continue;
            }

            if ($token === ')' || $token === ']' || $token === '}') {
                $depth--;
                $flat[] = [null, $token, $line, $depth];

                continue;
            }

            $flat[] = [null, $token, $line, $depth];
        }

        $hits = [];

        foreach ($flat as $i => $token) {
            if ($token[0] !== T_COALESCE) {
                continue;
            }

            $ownDepth = $token[3];

            for ($j = $i - 1; $j >= 0; $j--) {
                $earlier = $flat[$j];

                // Left the enclosing group: the expression cannot extend further back.
                if ($earlier[3] < $ownDepth) {
                    break;
                }

                // Inside a nested group, so not part of this expression at this depth.
                if ($earlier[3] > $ownDepth) {
                    continue;
                }

                $text = $earlier[1];

                if ($earlier[0] === null && in_array($text, [';', ',', '{', '}', '=', '?', ':'], true)) {
                    break;
                }

                if ($earlier[0] !== null && in_array($earlier[0], [T_DOUBLE_ARROW, T_COALESCE_EQUAL], true)) {
                    break;
                }

                $isComparison = ($earlier[0] !== null && in_array($earlier[0], self::COMPARISON_TOKENS, true))
                    || ($earlier[0] === null && ($text === '<' || $text === '>'));

                if ($isComparison) {
                    $hits[] = $token[2];

                    break;
                }
            }
        }

        return $hits;
    }

    /** @return list<string> */
    private function phpFiles(): array
    {
        $files = [];

        foreach (self::ROOTS as $root) {
            $base = base_path($root);

            if (! is_dir($base)) {
                continue;
            }

            /** @var \SplFileInfo $file */
            foreach (new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)
            ) as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $files[] = $file->getPathname();
                }
            }
        }

        sort($files);

        return $files;
    }
}
