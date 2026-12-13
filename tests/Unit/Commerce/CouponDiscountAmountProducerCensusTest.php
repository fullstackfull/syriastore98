<?php

namespace Tests\Unit\Commerce;

use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ScansPhpMethods;
use Tests\TestCase;

/**
 * `PRICE-007` / `P4-F120` — WHAT PRODUCES `coupon_info.coupon_discount_amount`, AND WHY THE
 * SEVENTEEN RECORDED WRITERS CANNOT BE TAKEN OFF IT BY READING THE COUPON ROW.
 * =================================================================================================
 *
 * `PRICE-007`'s residual is that `order_coupon_details.coupon_discount_amount` is written from
 * `$coupon_data['coupon_discount_amount'] ?? 0` at seventeen gateway writers in nine payment files,
 * and that key is request-reachable on the paths `GAP-410` and
 * `PaymentController::getProductStatus()`'s docblock name. The obvious repair is to read the figure
 * from the store-scoped `coupons` row each writer has already resolved — the row whose
 * `discount_amount` the neighbouring `coupon_discount_number` line reads two lines above.
 *
 * **THAT REPAIR WAS BUILT ON 2026-12-13, MEASURED, AND WITHDRAWN. THIS FILE IS WHY**, and it exists
 * so the next person does not rebuild it: the repair is not value-preserving, and no rule keyed on
 * anything the writer can see makes it so.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE KEY HAS SIX PRODUCERS IN `apply_coupon()` ALONE, AND NOT ONE OF THEM IS A FUNCTION OF THE
 *  COUPON ROW
 * -------------------------------------------------------------------------------------------------
 * `coupons.free_shipping_coupon` is **a flag, not a `coupon_type`** — the type select offers only
 * `percentage`, `flat` and `fixed product discount` — and `apply_coupon()` branches on the flag into
 * two parallel structures, each carrying its own copy of the arithmetic. Inside the flagged one it
 * branches again on whether the STORE HAS A SHIPPING METHOD CONFIGURED, and inside that on a
 * per-method cost gate within a `foreach`. The resulting producers:
 *
 *   L5886  unflagged, fixed product discount       MONEY      `$discount_amounts`
 *   L5888  unflagged, any other type               CONFIGURED `$coupon->discount_amount`
 *   L6155  flagged, a shipping method, fixed …     MONEY      `$discount_amounts`
 *   L6157  flagged, a shipping method, other       CONFIGURED `$coupon->discount_amount`
 *   L6288  flagged, NO shipping method, fixed …    MONEY      `$response->data->total_coupon_price`
 *   L6290  flagged, NO shipping method, other      MONEY      the same expression again — a no-op
 *                                                             `if`/`else` on the type, both sides
 *                                                             identical
 *
 * plus two hard-`0` refusal arms (L6179, L6196) inside the per-method gates, and the propagation at
 * L6360 that copies whichever figure was built into the nested `coupon_info`. Line numbers are given
 * to be checked ONCE and are not what this file keys on — see the last paragraph.
 *
 * So a `percentage` coupon with the free-shipping box ticked records the RATE in a store that has a
 * shipping method and the MONEY in a store that does not. A writer holding `$Coupon` can see the
 * type and the flag; it cannot see whether the store had a shipping method configured when the
 * coupon was applied, nor which gate inside the `foreach` the basket passed. **The producer is not
 * recoverable at the writer, so "read the row instead of the payload" cannot store what was stored
 * before** — and a rule that widens until the flagged cases pass breaks the unflagged ones.
 *
 * `Api\ApiController::cart_list()` is a SEVENTH producer of the same key —
 * `SetNumber($coupon_price ?? 0)`, the per-line allocation, i.e. money for every type — and its
 * array reaches seven of the seventeen writers as `$requests_data['cartlist']['coupon_info']`. It is
 * asserted here too, because it is the one that makes six a floor rather than a total.
 *
 * -------------------------------------------------------------------------------------------------
 *  HOW THE WITHDRAWN REPAIR FAILED, in the order it failed, because each step is a reusable lesson
 * -------------------------------------------------------------------------------------------------
 *  1. A helper keyed on `coupon_type` passed eleven unit cases written from the same model as the
 *     helper. `Tests\Feature\Commerce\FreeShippingCouponPrintedFigureTest` — which drives a real
 *     flagged checkout and had MEASURED `22.00` printed against a `10.00` rate before any of this —
 *     went red. A unit test cannot catch a wrong model of the code it was written from.
 *  2. Widening the helper to treat the flag as basket-derived turned that test green again, and it
 *     was STILL wrong: the fixture takes the no-shipping-method branch, so the green covered one of
 *     the two flagged sub-branches and said nothing about the other.
 *  3. The condition chains were then measured with PHP's own tokenizer, which is what this file
 *     asserts. A naive brace walk reports the wrong boundary in this file — braces inside its
 *     strings and comments corrupt the depth, `CLAUDE.md` §3 — and that wrong boundary is exactly
 *     what made the tail look like an unconditional overwrite.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT THIS FILE DOES AND DOES NOT CLAIM
 * -------------------------------------------------------------------------------------------------
 * It does NOT claim the residual is closed; it is open, and it is `P4-F120`'s — *what the two
 * recorded columns should mean across two checkouts that disagree*. It does not claim a defect in
 * `apply_coupon()` either: each producer is correct for its own branch. What it claims is the
 * STRUCTURE, so that the next attempt starts from the measurement instead of from the two-branch
 * model every reader forms from the first `if` they find.
 *
 * **IT IS KEYED ON CONDITION TEXT, NOT ON LINE NUMBERS.** `CLAUDE.md` §3 records a `\Log::warning`
 * that moved 82 lines and was reported as undocumented — *"the entry did not rot; the KEY rotted"*.
 * An insertion anywhere in this 870-line method leaves every assertion below standing; a change to
 * which CONDITION governs a producer is what fails it, which is the thing worth knowing.
 */
final class CouponDiscountAmountProducerCensusTest extends TestCase
{
    use ScansPhpMethods;

    private const HOST = 'app/Http/Controllers/Api/ApiController.php';

    /** The key every producer below assigns. */
    private const KEY = "['coupon_discount_amount']";

    /**
     * Each producer as `governing conditions => the expression assigned`, both normalised.
     *
     * The chain is every enclosing `if` / `elseif` / `else` / `foreach` inside the method, outermost
     * first. `else` carries no condition of its own, so it is written as `else` and takes its
     * meaning from the branch above it — which is the whole point at the two `else` producers.
     */
    private const PRODUCERS = [
        'unflagged, fixed product discount — basket money' => [
            'chain' => [
                "if (\$coupon->free_shipping_coupon == 0)",
                "if (\$coupon->coupon_type == 'fixed product discount')",
            ],
            'money' => true,
        ],
        'unflagged, any other type — the configured value' => [
            'chain' => [
                "if (\$coupon->free_shipping_coupon == 0)",
                'else',
            ],
            'money' => false,
        ],
        'flagged, a shipping method configured, fixed product discount — basket money' => [
            'chain' => [
                'else',
                "if (\$shipping_Methods != null)",
                "if (\$coupon->coupon_type == 'fixed product discount')",
            ],
            'money' => true,
        ],
        'flagged, a shipping method configured, any other type — THE CONFIGURED VALUE, and this is
           the branch that defeats the repair: a percentage coupon with the free-shipping box ticked
           records the RATE here and the MONEY two rows below, on a difference the writer cannot see'
        => [
            'chain' => [
                'else',
                "if (\$shipping_Methods != null)",
                'else',
            ],
            'money' => false,
        ],
        'flagged, NO shipping method configured, fixed product discount — basket money' => [
            'chain' => [
                'else',
                'else',
                "if (\$coupon->coupon_type == 'fixed product discount')",
            ],
            'money' => true,
        ],
        'flagged, NO shipping method configured, any other type — basket money, from the OTHER half
           of a no-op if/else that assigns the same expression on both sides'
        => [
            'chain' => [
                'else',
                'else',
                'else',
            ],
            'money' => true,
        ],
    ];

    /**
     * Every assignment to the key inside one method, with the condition chain that governs it.
     *
     * @return list<array{chain: list<string>, expression: string, line: int}>
     */
    private function producersIn(string $method): array
    {
        $path = base_path(self::HOST);
        $this->assertFileExists($path);

        $spans = $this->methodSpansIn(self::HOST);
        $span = null;

        foreach ($spans as $candidate) {
            if ($candidate['name'] === $method) {
                $span = $candidate;
                break;
            }
        }

        $this->assertNotNull($span, sprintf(
            '%s::%s() is gone, so nothing was measured. If it was renamed, re-point this census at '
            . 'the new name — the producers it asserts are a property of the handler, not of the '
            . 'name.', self::HOST, $method));

        $tokens = token_get_all((string) file_get_contents($path));

        $found = [];
        $stack = [];
        $depth = 0;
        $pending = null;
        $buffer = '';
        $statement = '';
        $line = 0;

        foreach ($tokens as $token) {
            if (is_array($token)) {
                $line = $token[2];
                $text = $token[1];
                $id = $token[0];
            } else {
                $text = $token;
                $id = null;
            }

            if ($line < $span['from'] || $line > $span['to']) {
                continue;
            }

            if (in_array($id, [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            if (in_array($id, [T_IF, T_ELSEIF, T_ELSE, T_FOREACH, T_WHILE, T_FOR], true)) {
                $pending = trim($text);
                $buffer = '';
            }

            if ($pending !== null && $text !== '{') {
                $buffer .= $text;
            }

            if ($text === '{') {
                $depth++;
                $stack[$depth] = $pending === null
                    ? null
                    : trim((string) preg_replace('/\s+/', ' ', $buffer));
                $pending = null;
            } elseif ($text === '}') {
                unset($stack[$depth]);
                $depth--;
            }

            $statement .= $text;

            if ($text === ';') {
                $flat = trim((string) preg_replace('/\s+/', ' ', $statement));

                /*
                 * The assignment, and only the assignment. A READ of the same key (`$coupon_price =
                 * $requests_data['coupon_info']['coupon_discount_amount']`) is not a producer, and
                 * counting one would inflate the census with the very readers whose behaviour this
                 * census exists to leave alone.
                 */
                /*
                 * Only the SELF-copy, matched on both sides. `cart_list()` writes straight into the
                 * nested array (`$cart_array['coupon_info']['coupon_discount_amount'] =
                 * SetNumber(...)`), so a filter keyed on the TARGET alone discards a real producer —
                 * measured, and it is the safe-set lesson again: recognise the thing you mean to
                 * skip, not the shape it happens to share with something else.
                 */
                $isPropagation = preg_match(
                    '/\[.coupon_info.\]' . preg_quote(self::KEY, '/') . '\s*=\s*\$\w+' . preg_quote(self::KEY, '/') . '\s*;$/',
                    $flat
                ) === 1;

                if ($isPropagation) {
                    /*
                     * `$coupon_array['coupon_info']['coupon_discount_amount'] =
                     *  $coupon_array['coupon_discount_amount'];` — the PROPAGATION, not a producer.
                     * It is what carries whichever of the six figures was built into the nested array
                     * the seventeen writers actually read, so it is asserted in its own case rather
                     * than counted here. Counting it made the census report seven chains for six
                     * producers, with the seventh governed by nothing.
                     */
                    $statement = '';
                    continue;
                }

                if (str_contains($flat, self::KEY) && preg_match('/' . preg_quote(self::KEY, '/') . '\s*=\s*(?!=)/', $flat) === 1) {
                    $expression = trim((string) preg_replace('/^.*' . preg_quote(self::KEY, '/') . '\s*=\s*/s', '', rtrim($flat, ';')));

                    $found[] = [
                        'chain' => array_values(array_filter($stack, static fn ($c) => $c !== null)),
                        'expression' => $expression,
                        'line' => $line,
                    ];
                }

                $statement = '';
            }
        }

        return $found;
    }

    /**
     * PREMISE: the method was really found and really walked. Without this, "five producers" could
     * be a statement about an empty walk — the failure mode a census cannot otherwise distinguish
     * from a clean result.
     */
    #[Test]
    public function test_premise_the_handler_was_read_and_its_producers_were_seen(): void
    {
        $found = $this->producersIn('apply_coupon');

        $this->assertNotEmpty($found,
            'no assignment to ' . self::KEY . ' was found inside apply_coupon(), so every assertion '
            . 'in this file would pass against a handler that no longer builds the key at all.');

        foreach ($found as $producer) {
            $this->assertNotEmpty($producer['chain'],
                'a producer at line ' . $producer['line'] . ' was attributed no governing condition, '
                . 'which means the chain walk broke rather than that the producer is unconditional.');
        }
    }

    /**
     * THE CENSUS ITSELF: SIX producers, at six distinct condition chains, FOUR of them money.
     *
     * A `money` producer is one whose expression is derived from the recomputed basket rather than
     * from the coupon row — recognised by naming neither `discount_amount` on the row nor a literal.
     * Recognition is deliberately coarse, because the claim is about WHICH BRANCH produces money,
     * not about the exact expression, and an expression can be refactored without the branch moving.
     */
    #[Test]
    public function test_the_key_has_six_producers_in_this_handler_and_four_of_them_are_basket_money(): void
    {
        $found = $this->producersIn('apply_coupon');

        $chains = [];

        foreach ($found as $producer) {
            $signature = implode(' > ', $producer['chain']);

            /*
             * The chain is reported from the method's own first brace, so it carries the gates the
             * census does not key on (`maximum_spend`, `method_name`, `cost < $spendBaseline`).
             * Those are eligibility, not production: a basket that fails one gets no coupon at all.
             * So the signature is reduced to the three conditions that SELECT A PRODUCER.
             */
            /*
             * `foreach` is excluded even though its subject names `$shipping_Methods`: it iterates
             * the methods, it does not select a producer, and leaving it in made two chains read as
             * four. The three gates it encloses (`method_name`, `cost < $spendBaseline`,
             * `maximum_spend`) are eligibility — a basket failing one gets no coupon at all — so
             * they are excluded for the same reason. What is kept is exactly the three conditions a
             * reader must know to say what the key means, plus `else`, which carries its meaning
             * from whichever of them is above it.
             */
            $selectors = array_values(array_filter(
                $producer['chain'],
                static fn ($c) => ! str_starts_with($c, 'foreach') && (
                    str_contains($c, 'free_shipping_coupon')
                    || str_contains($c, 'shipping_Methods')
                    || str_contains($c, 'coupon_type')
                    || $c === 'else'
                )
            ));

            $this->assertNotEmpty($selectors, sprintf(
                'the producer at line %d is governed by no selecting condition at all (chain: %s). '
                . 'Either the walk broke, or a producer was added outside the flag/shipping/type '
                . 'structure entirely — which would be a seventh answer to what this key means.',
                $producer['line'], implode(' > ', $producer['chain'])));

            $chains[implode(' > ', $selectors)][] = $producer['expression'];
        }

        /*
         * The hard-`0` producers (`$coupon_array['coupon_discount_amount'] = 0;`) are real and are
         * not asserted as separate rows: they are the refusal arms of the per-method gates, so they
         * record no discount rather than a differently-sourced one. They are counted here only so
         * the total is honest about them.
         */
        $literalZero = 0;
        $substantive = [];

        foreach ($chains as $signature => $expressions) {
            foreach ($expressions as $expression) {
                if (preg_match('/^0$/', $expression) === 1) {
                    $literalZero++;
                    continue;
                }

                $substantive[$signature][] = $expression;
            }
        }

        $this->assertGreaterThanOrEqual(2, $literalZero,
            'the per-method refusal arms that record a hard 0 are gone. They are not a producer of a '
            . 'sourced figure, but their absence means the flagged structure changed shape and the '
            . 'chains below should be re-measured rather than trusted.');

        $this->assertCount(count(self::PRODUCERS), $substantive, sprintf(
            "apply_coupon() now has %d distinct producer chains for %s where %d were measured.\n"
            . "MEASURED:\n  %s\nFOUND:\n  %s\n"
            . 'Each chain is a different answer to "what does this key mean", and PRICE-007 rests on '
            . 'the count: a writer holding only the coupon row cannot tell these apart, which is why '
            . 'the recorded column cannot be re-sourced from the row. If a chain was ADDED, the '
            . 'residual got wider; if one was removed, say which and whether the meaning converged.',
            count($substantive), self::KEY, count(self::PRODUCERS),
            implode("\n  ", array_map(
                static fn ($p) => implode(' > ', $p['chain']) . '   [' . ($p['money'] ? 'money' : 'configured') . ']',
                self::PRODUCERS)),
            implode("\n  ", array_keys($substantive))));

        foreach (self::PRODUCERS as $label => $expected) {
            $signature = implode(' > ', $expected['chain']);

            $this->assertArrayHasKey($signature, $substantive,
                'the producer "' . $label . '" is no longer governed by `' . $signature . '`. '
                . 'A producer that MOVED between branches changes what a stored figure means on the '
                . 'branch it left and the one it joined, and neither shows up as a failing money '
                . 'assertion anywhere.');

            foreach ($substantive[$signature] as $expression) {
                $readsTheRow = str_contains($expression, 'coupon->discount_amount');

                $this->assertSame(! $expected['money'], $readsTheRow, sprintf(
                    'the producer "%s" now assigns `%s`, which %s the coupon row. It was measured as '
                    . '%s. This is the assertion that says whether the recorded column could be '
                    . 're-sourced from the row on this branch.',
                    $label, $expression, $readsTheRow ? 'reads' : 'does not read',
                    $expected['money'] ? 'basket money' : 'the configured value'));
            }
        }
    }

    /**
     * THE PROPAGATION, which is the step that makes any of this reach a stored column at all.
     *
     * Whichever of the six figures a request built, `apply_coupon()` copies it into the NESTED
     * `coupon_info` array — and that nested array is what `PaymentController::processCoupon()`
     * returns, what `processOrder()` merges into the request and the stored checkout state, and
     * therefore what the seventeen writers read as `$coupon_data`. Asserted because the census
     * above is only interesting if its producers are the ones that reach the column: if this copy
     * ever took its value from somewhere else, the six chains would be measuring a dead key.
     */
    #[Test]
    public function test_whichever_figure_was_built_is_what_reaches_the_nested_coupon_info(): void
    {
        $spans = $this->methodSpansIn(self::HOST);
        $span = null;

        foreach ($spans as $candidate) {
            if ($candidate['name'] === 'apply_coupon') {
                $span = $candidate;
                break;
            }
        }

        $this->assertNotNull($span);

        $lines = explode("\n", (string) file_get_contents(base_path(self::HOST)));
        $body = implode("\n", array_slice($lines, $span['from'] - 1, $span['to'] - $span['from'] + 1));

        $this->assertMatchesRegularExpression(
            '/\$coupon_array\[.coupon_info.\]\[.coupon_discount_amount.\]\s*=\s*\$coupon_array\[.coupon_discount_amount.\]\s*;/',
            (string) preg_replace('/\s+/', ' ', $body),
            'apply_coupon() no longer copies the figure it built into the nested `coupon_info`. The '
            . 'seventeen recorded writers read that nested array, so if the copy is gone or now '
            . 'takes a different source, this census measures a key nothing reads and PRICE-007 '
            . 'should be re-measured against whatever reaches them instead.');
    }

    /**
     * THE SEVENTH PRODUCER, IN A DIFFERENT METHOD, WHICH IS WHAT MAKES SIX A FLOOR.
     *
     * `cart_list()` writes the same key from the per-line allocation — money for every coupon type —
     * and its array reaches seven of the seventeen writers as `cartlist.coupon_info`. Asserted
     * separately because a census of one method cannot see it, and a reader who had measured
     * `apply_coupon()` exhaustively would still be wrong about what those seven writers read.
     */
    #[Test]
    public function test_the_cart_reader_is_a_seventh_producer_of_the_same_key(): void
    {
        $found = $this->producersIn('cart_list');

        $this->assertNotEmpty($found, sprintf(
            'cart_list() no longer assigns %s. Seven of the seventeen recorded writers read their '
            . '`$coupon_data` from `cartlist.coupon_info`, so if this producer is gone they now read '
            . 'something else and PRICE-007 should be re-measured against whatever that is.',
            self::KEY));

        foreach ($found as $producer) {
            $this->assertStringNotContainsString('coupon->discount_amount', $producer['expression'],
                'cart_list() now sources this key from the coupon row. If that is deliberate it '
                . 'narrows PRICE-007 for the seven cartlist writers and this census should say so '
                . 'rather than fail — but it is a change in what a recorded figure means, which is '
                . 'P4-F120 and the owner\'s.');
        }
    }
}
