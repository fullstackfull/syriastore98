<?php

namespace Tests\Unit\Commerce;

use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * EVERY EMPTY-BASKET REFUSAL MUST SAY WHY THE BASKET IS EMPTY — GAP-280 (C).
 * =============================================================================================
 *
 * WHY THIS CENSUS EXISTS. GAP-280's ruling is that a cart line whose product belongs to another
 * store is EXCLUDED from the basket rather than priced into it. That makes the shopper's total
 * honest and payable — and it means a basket whose EVERY line is foreign now arrives at a checkout
 * handler EMPTY. Every one of those handlers opens with
 *
 *     if (empty($cartlist['product_list'])) { return ... 'Cart is empty.' ... }
 *
 * which was a true sentence until the readers started excluding lines and is a FALSE one now: the
 * shopper is looking at a basket with a line in it. A refusal that tells the shopper something
 * false is the GAP-303 class, which the register calls worse than the defect it was found under,
 * and here it would arrive by way of GAP-280's own fix.
 *
 * TWENTY-FOUR SITES, AND NO FEWER — that is why a census and not a comment. The question is asked
 * in `GuardsGatewayReturn::emptyBasketForeignRefusal()` (which also carries the reasoning) and in
 * `foreignCartRowsOf()` for the gateway arms, and both are wired into all twenty-four. A
 * twenty-fifth added later — a new gateway, a new checkout entry point copied from an existing one
 * — would otherwise say "Cart is empty." and nothing would notice, because the sentence looks
 * correct and the case that would catch it does not exist yet.
 *
 * THE SAFE SET IS ENUMERATED, NOT THE DANGEROUS ONE. A guard is safe when the foreign question is
 * asked inside its block; anything else is reported BY DEFAULT. A list of dangerous spellings is
 * always short by the one nobody thought of — CLAUDE.md §3 records a concatenation census that
 * reported one dynamic SQL site where there were fifteen — so this inverts it: the only way to pass
 * is to ask the question, however the refusal itself is spelled. The three refusal shapes in the
 * tree today (`$this->error()`, `Utility::error()`, `return ['error' => ...]`) are therefore not
 * enumerated anywhere here, and a fourth needs no change to this test.
 *
 * COMMENTS ARE STRIPPED, and it is load-bearing rather than hygienic: the blocks this test measures
 * each carry a comment naming `empty($cartlist['product_list'])` while explaining why the question
 * is asked, so a plain grep would count the prose about the guard as a guard. CLAUDE.md records
 * eight occasions of exactly that, four of them in one day.
 */
class EmptyBasketRefusalAsksWhyTest extends TestCase
{
    use StripsSourceComments;

    /** The two spellings of the question. Either satisfies a guard; neither is optional. */
    private const ASKS = ['emptyBasketForeignRefusal(', 'foreignCartRowsOf('];

    /**
     * How far past the `if` to look for the question. The real blocks are 8-14 lines; 40 is slack
     * for a handler that logs or branches first, and it is deliberately not tight — a census that
     * fails because somebody added a log line teaches people to widen censuses.
     */
    private const BLOCK_LINES = 40;

    public function test_every_empty_basket_refusal_asks_why_the_basket_is_empty(): void
    {
        $offenders = [];
        $total = 0;

        foreach ($this->checkoutSources() as $relative) {
            $lines = explode("\n", $this->sourceWithoutComments($relative));

            foreach ($lines as $i => $line) {
                if (! preg_match("/empty\(\\\$\w+\['product_list'\]\)/", $line)) {
                    continue;
                }

                $total++;
                $block = implode("\n", array_slice($lines, $i, self::BLOCK_LINES));

                foreach (self::ASKS as $asks) {
                    if (str_contains($block, $asks)) {
                        continue 2;
                    }
                }

                /*
                 * The index is into the COMMENT-STRIPPED source, not the file, so it is reported
                 * as a locator and never as a citation -- CLAUDE.md's rule about line keys applies
                 * to a failure message too, and a number that looks like a line but is not one
                 * sends a reader to the wrong place to verify a correct complaint.
                 */
                $offenders[] = $relative . ' (stripped line ' . ($i + 1) . '): ' . trim($line);
            }
        }

        /*
         * THE SIZE LINE IS THE PREMISE, for the reason the mutation rosters carry one: a census
         * that found NOTHING reports zero offenders and passes, which is indistinguishable from a
         * clean tree. If the guards are ever renamed or the readers stop publishing
         * `product_list`, this is the assertion that says so instead of going quietly green.
         */
        $this->assertGreaterThanOrEqual(24, $total,
            'this census found ' . $total . ' empty-basket refusals where it measured 24 on '
            . '2026-12-14. Fewer means the shape changed and the census is now looking for '
            . 'something that is not there -- a pass below would mean nothing.');

        $this->assertSame([], $offenders,
            "these checkout handlers still answer \"Cart is empty.\" about a basket the shopper can\n"
            . "see a line in. GAP-280's readers EXCLUDE a line whose product belongs to another\n"
            . "store, so an all-foreign basket reaches them empty and the sentence is false.\n\n"
            . "Ask the question inside the block, as its twenty-four siblings do:\n\n"
            . "    if (empty(\$cartlist['product_list'])) {\n"
            . "        if (\$ssWhyEmpty = \$this->emptyBasketForeignRefusal(\$store, '<handler>')) {\n"
            . "            return \$this->error(['message' => \$ssWhyEmpty['message'],\n"
            . "                'unavailable_products' => \$ssWhyEmpty['lines']], \$ssWhyEmpty['message']);\n"
            . "        }\n\n"
            . "        return \$this->error(['message' => 'Cart is empty.']);\n"
            . "    }\n\n"
            . "-- or, on a gateway return, `foreignCartRowsOf(\$store) !== []` with that gateway's\n"
            . "own refusal. GuardsGatewayReturn::emptyBasketForeignRefusal() carries the argument.\n\n"
            . "Sites: " . implode(', ', $offenders));
    }

    /**
     * The first-party sources that can refuse a basket.
     *
     * `app/` only: `packages/workdo/` is vendored and must not be edited, so a guard there is
     * reported in a review rather than failed in CI. Measured: none of the vendored modules holds
     * one of these guards.
     *
     * @return array<int, string> repository-relative paths
     */
    private function checkoutSources(): array
    {
        $out = [];

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(base_path('app'), \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            if (! str_contains((string) file_get_contents($file->getPathname()), "['product_list']")) {
                continue;
            }

            $out[] = str_replace(base_path() . '/', '', $file->getPathname());
        }

        sort($out);

        return $out;
    }
}
