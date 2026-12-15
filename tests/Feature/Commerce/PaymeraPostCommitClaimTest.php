<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\PaymentController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\ScansPhpMethods;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * F96 — THE CLAIM MUST SURVIVE A THROW THAT HAPPENED *AFTER* THE ORDER COMMITTED.
 * =============================================================================================
 *
 * THE DEFECT THIS COVERS WAS IN THE REMEDY, NOT IN THE ORIGINAL FINDING, and it was found by the
 * mandated independent review of the F96 change rather than by a test. The first version of the
 * guard released its duplicate-write claim in a `catch (\Throwable)` unconditionally, with a
 * comment asserting *"the write did not complete"*. That assertion is false for a whole class of
 * throws:
 *
 *   `getProductStatus()` commits at `PaymentController:3187` and then runs roughly 110 lines of
 *   **unguarded** post-commit work — the store notification, the activity log, the store owner's
 *   email (`$owner->email` is a null dereference when the owner row is missing), three order
 *   notes, an event with synchronous listeners, the affiliate transaction — and
 *   `OrderCompleteBinding::remember()` is the **last** of them.
 *
 * So a throw in that tail leaves an order written, `$pending['processed']` still false, and **no
 * in-process marker of either**: not a return value, not a session binding, not a flag. Releasing
 * the claim there hands the next replay precisely the second order F96's guard exists to prevent
 * — and the comment told the next reviewer that arm was impossible, which is worse than the code.
 *
 * The only witness to a commit is the row, so the handler asks the database. These cases drive the
 * two private methods that ask it. They are **driven, not source-asserted**: the sibling file
 * `PaymeraCallbackIdempotencyTest` pins the claim's POSITION in the source because no Feature test
 * can stage the interleave, but this question is a plain query and nothing stops a test asking it.
 *
 * WHY A SEPARATE FILE. `PaymeraCallbackIdempotencyTest` deliberately has no `RefreshDatabase` —
 * its 26 cases are cache, session and source assertions, and adding the trait there would migrate
 * a database for every one of them.
 */
class PaymeraPostCommitClaimTest extends TestCase
{
    use ScansPhpMethods;
    use StripsSourceComments;
    use RefreshDatabase;

    public function test_nothing_committed_reads_as_nothing_committed(): void
    {
        $mark = $this->highWaterMark(1);

        $this->assertSame(0, $mark, 'the premise: this store has no paymera order yet');
        $this->assertFalse(
            $this->committedSince(1, $mark),
            'a throw with no order written must release the claim, or a legitimate retry is'
            . ' refused until the claim expires'
        );
    }

    public function test_an_order_written_after_the_mark_is_seen(): void
    {
        $mark = $this->highWaterMark(1);
        $this->makeOrder(['store_id' => 1, 'payment_type' => 'paymera']);

        $this->assertTrue(
            $this->committedSince(1, $mark),
            'the order committed and the throw happened in the writer\'s post-commit tail; keeping'
            . ' the claim is the only thing standing between the buyer\'s refresh and a SECOND'
            . ' order for one payment'
        );
    }

    public function test_an_order_that_predates_the_mark_is_not_mistaken_for_this_write(): void
    {
        $this->makeOrder(['store_id' => 1, 'payment_type' => 'paymera']);
        $mark = $this->highWaterMark(1);

        $this->assertGreaterThan(0, $mark, 'the premise: the earlier order moved the mark');
        $this->assertFalse(
            $this->committedSince(1, $mark),
            'an order this store already had was read as one THIS request wrote, so a failed write'
            . ' keeps its claim forever and the retry is refused'
        );
    }

    /**
     * THE TENANT QUESTION, and it is the one that would not have shown up in a single-store test.
     *
     * The mark and the test are both per store. Another merchant's Paymera order committing
     * between the two reads must not make this store's failed write look successful — that would
     * refuse a legitimate retry on one tenant because an unrelated tenant was busy.
     */
    public function test_another_stores_order_is_not_this_stores_commit(): void
    {
        $mark = $this->highWaterMark(1);
        $this->makeOrder(['store_id' => 2, 'payment_type' => 'paymera']);

        $this->assertFalse(
            $this->committedSince(1, $mark),
            'another tenant\'s order was counted as this tenant\'s commit'
        );
    }

    public function test_a_different_payment_type_is_not_this_commit(): void
    {
        $mark = $this->highWaterMark(1);
        $this->makeOrder(['store_id' => 1, 'payment_type' => 'cod']);

        $this->assertFalse(
            $this->committedSince(1, $mark),
            'a COD order placed in the same store while the paymera write was failing was counted'
            . ' as the paymera commit'
        );
    }

    /**
     * FAIL CLOSED WHEN THE QUESTION CANNOT BE ASKED.
     *
     * Without a usable store id there is no query to run, and the answer decides whether to
     * release a duplicate-write claim. This codebase's own doctrine for a partial money claim is
     * to refuse rather than tidy up — `GuardsGatewayReturn:252-255`: *"un-refusing it to keep two
     * cache entries tidy would be the wrong direction for a money control"*. The claim's bounded
     * TTL is what keeps that from stranding a payment.
     *
     * @dataProvider unusableStoreIds
     */
    public function test_an_unusable_store_id_keeps_the_claim(mixed $storeId): void
    {
        $this->assertTrue(
            $this->committedSince($storeId, 0),
            'an unanswerable question released a money control\'s claim'
        );

        /*
         * The mark is asserted in its own case rather than here. A second review pointed out that
         * `assertSame(0, $this->highWaterMark($storeId))` CANNOT FAIL on this empty table: with the
         * guard, without it, and under a degraded `whereNull('store_id')` predicate, `max('id')`
         * returns null -> 0 either way. See
         * test_an_unusable_store_id_reads_no_mark_even_when_rows_would_match_a_degraded_predicate,
         * which inserts the rows that make the question answerable.
         */
    }

    /**
     * THE MARK, WITH A PREMISE THAT CAN ACTUALLY FAIL.
     *
     * `where('store_id', null)` compiles to `whereNull('store_id')` in Laravel — the fail-open trap
     * this codebase records as its own — and `where('store_id', 0)` matches a guest-ish zero row. So
     * the rows that a degraded predicate would pick up have to EXIST for the assertion to mean
     * anything. Here they do: one paymera order per unusable store value. Remove the
     * `$storeId <= 0` guard and each of these reads a mark it has no business reading.
     */
    public function test_an_unusable_store_id_reads_no_mark_even_when_rows_would_match_a_degraded_predicate(): void
    {
        $nullStore = $this->makeOrder(['store_id' => null, 'payment_type' => 'paymera']);
        $zeroStore = $this->makeOrder(['store_id' => 0, 'payment_type' => 'paymera']);
        $negative = $this->makeOrder(['store_id' => -1, 'payment_type' => 'paymera']);

        $this->assertGreaterThan(0, $nullStore + $zeroStore + $negative, 'the premise: the rows exist');

        foreach ([null, 0, -1, '', 'not-a-store'] as $storeId) {
            $this->assertSame(
                0,
                $this->highWaterMark($storeId),
                'the mark was read for an unusable store id ' . var_export($storeId, true)
                . ' -- which on null means the predicate degraded to whereNull() and read a row'
                . ' belonging to no store at all'
            );
        }
    }

    /**
     * THE QUESTION ITSELF CAN FAIL, AND THAT MUST NOT THROW.
     *
     * Both helpers are called from inside the handler's `catch`, and the exception being handled
     * there is most plausibly a DATABASE failure — the writer's work is database work. A second
     * review established that without this the catch throws its own exception instead of
     * rethrowing: the original error is lost, `Cache::forget()` is never reached, and the critical
     * log that is the only record of a post-commit order never fires.
     *
     * Dropping the table is how the query is made to fail without a fixture that pretends to be a
     * broken connection. What it proves is the shape: a query that raises reaches the helper's own
     * catch rather than the caller's.
     */
    public function test_a_question_that_cannot_be_asked_keeps_the_claim(): void
    {
        \Illuminate\Support\Facades\Schema::drop('orders');

        $this->assertTrue(
            $this->committedSince(1, 0),
            'a failing query propagated out of the helper. Inside the handler\'s catch that'
            . ' replaces the original exception, skips the rethrow and skips the critical log.'
        );
    }

    public function test_a_mark_that_cannot_be_read_is_zero(): void
    {
        \Illuminate\Support\Facades\Schema::drop('orders');

        $this->assertSame(
            0,
            $this->highWaterMark(1),
            'a failing mark read propagated. It runs in the normal path inside the writer\'s own'
            . ' try, so it would be handled by the catch with $ssPaymeraOrdersBefore unassigned.'
        );
    }

    /**
     * THE COMMENT'S ANCHORS ARE ASSERTED — AND SINCE 2026-12-02 THEY ARE NOT LINE NUMBERS.
     *
     * `paymeraOrderCommittedSince()`'s docblock establishes that the order writer's post-commit
     * tail is unguarded by naming four points in it. It used to name them as LINE NUMBERS, and
     * this method asserted those numbers. **It worked, and it was the wrong key.** The block went
     * stale TEN times; the tenth, on 2026-12-02, was a merged lane's 190 lines moving the four by
     * **four different amounts** (+41, +68, +68, +68), and two of the earlier ten were caught only
     * by the full Feature suite because a targeted filter of
     * `Payment|Reward|Checkout|ClubPoint|Order` does not match "Paymera". One repair was stale the
     * moment it was written, by the very edit that was correcting it. Every claim in the block was
     * true each time; only the key had rotted. `CLAUDE.md` §3 states the convention that follows:
     * cite the METHOD, not the line.
     *
     * SO WHAT IS ASSERTED NOW IS THE STRUCTURE THE PROSE ACTUALLY CLAIMS, which the line numbers
     * never asserted at all. The block names the four anchors IN SOURCE ORDER; this method reads
     * that order out of the block, locates each anchor inside `getProductStatus()`'s brace-matched,
     * comment-stripped body, and asserts
     *
     *   - each anchor is present, so a removal fails;
     *   - exactly ONCE in that method, so a second copy fails and the citation keeps naming one
     *     place (measured 2026-12-02: all four occur once in the method and TWICE in the file, so
     *     the method scope is doing the work the line number used to do);
     *   - in the order the block writes, with `OrderCompleteBinding::remember()` last — which IS
     *     the claim the surrounding prose makes and which a `file:line` key never checked;
     *   - and that the tail between `DB::commit()` and that last statement is still long, because
     *     "roughly 145 lines of unguarded post-commit work" is the point of the whole docblock;
     *   - and that NO line citation has been reintroduced into the block, in both directions, so
     *     the old key cannot come back by habit.
     *
     * An insertion anywhere above now changes nothing here, which is the only failure the old key
     * ever actually produced.
     *
     * THE CASCADE THIS USED TO HAVE IS GONE, AND THAT WAS THE SECOND REASON TO CONVERT.
     * PaymentController.php also carries the `Log::critical` and `Log::warning` call sites that
     * `Tests\Feature\Security\SecurityLogInventoryTest` keys on by `file:line` against
     * docs/security/P01-OBSERVABILITY-INVENTORY.md — so re-pointing the anchors meant ADDING prose
     * to this file, which moved those log rows too: measured on 2026-11-17 (P5-9), an anchor
     * correction of four lines shifted **22** inventory rows, and the documented remedy was to run
     * `python3 docs/development/phase-1/tools/resync-observability-inventory.py --write` and re-run
     * both tests. A structural key needs no re-pointing, so it triggers no resync. The conversion
     * itself was done at **zero line delta** for the same reason (6,527 lines before and after,
     * and `getProductStatus()`'s span unchanged -- the span is deliberately NOT quoted here, since
     * a line pair in prose is the very key this conversion removed, and the first draft of this
     * sentence quoted one that was already off by one), so no inventory row moved.
     */
    public function test_the_cited_anchors_still_name_what_they_claim(): void
    {
        $relative = 'app/Http/Controllers/PaymentController.php';
        $source = (string) file_get_contents(base_path($relative));

        $block = (string) strstr($source, '(Measured anchors:');
        $block = substr($block, 0, (int) strpos($block, 'Read the structure as the claim'));

        $this->assertNotSame('', $block,
            'the measured-anchor block is gone from the docblock. THE NEEDLE USED TO CARRY A DATE '
            . '(`(Measured 2026-10-29:`), and re-measuring the anchors on 2026-10-30 — writing '
            . '`(Re-measured 2026-10-30:` — emptied it, so this assertion fired while the four '
            . 'pointers were perfectly correct. A ratchet whose needle rots on the very edit it '
            . 'exists to police is not a ratchet, so the marker is now date-free and the date '
            . 'lives in the prose beside it.');

        /*
         * THE OLD KEY MUST NOT COME BACK. This is the half that makes the conversion stick: the
         * next reader to re-measure something here will reach for a line number, because that is
         * what this block did for ten iterations.
         */
        preg_match_all('/`([^`]+)`[\s*]*:(\d+)/', $block, $stale, PREG_SET_ORDER);

        $this->assertCount(0, $stale,
            'the anchor block has a `token`:line citation in it again. That key rotted ten times '
            . 'in this one block; the anchors are named by METHOD and ORDER now, and a line number '
            . 'here would be unasserted by the rest of this method and would drift on the next '
            . 'insertion above line 1167.');

        /*
         * The ordered list lives between two literal sentinels, so no other backticked token in
         * the block -- and it holds several -- can be read as an anchor.
         */
        $open = 'ANCHORS, in source order:';
        $close = '(last statement of the tail)';

        $this->assertStringContainsString($open, $block,
            'the anchor block no longer carries the "' . $open . '" sentinel, so there is no '
            . 'ordered list for this method to read. It is not decoration: it bounds the span, and '
            . 'without it the block\'s other backticked tokens would be read as anchors.');

        $this->assertStringContainsString($close, $block, 'the closing sentinel is gone.');

        $span = substr(
            $block,
            (int) strpos($block, $open) + strlen($open),
            (int) strpos($block, $close) - (int) strpos($block, $open) - strlen($open)
        );

        preg_match_all('/`([^`]+)`/', $span, $m, PREG_SET_ORDER);

        $this->assertCount(4, $m,
            'the block no longer names four anchors between its sentinels; it names '
            . count($m) . '. The surrounding prose claims a specific four-step shape -- open the '
            . 'transaction, commit, then a long unguarded tail ending in the binding -- so a '
            . 'different count means the claim itself changed.');

        $tokens = array_map(
            /*
             * The trailing `()` is dropped: the block names the CALL (`remember()`) and the source
             * carries its arguments (`remember($order->id)`). What is left is class-and-method,
             * which is still specific enough that a wrong member fails.
             */
            static fn (array $set): string => rtrim($set[1], '()'),
            $m
        );

        $body = explode("
", $this->methodBody($relative, 'getProductStatus'));

        $positions = [];

        foreach ($tokens as $token) {
            $hits = [];

            foreach ($body as $i => $line) {
                if (str_contains($line, $token)) {
                    $hits[] = $i;
                }
            }

            $this->assertCount(1, $hits,
                'the block names `' . $token . '` as an anchor and getProductStatus() contains it '
                . count($hits) . ' times, not once. ZERO means the post-commit tail no longer has '
                . 'the step the docblock describes -- the claim, not the pointer, is what has '
                . 'changed. MORE THAN ONE means the anchor no longer names a single place. Neither '
                . 'can be caused by an insertion above the method, which is why this is not a line '
                . 'number any more.');

            $positions[$token] = $hits[0];
        }

        $this->assertSame(
            array_values($positions),
            array_values(array_unique($positions)),
            'two anchors resolved to the same line of getProductStatus().'
        );

        $sorted = $positions;
        asort($sorted);

        $this->assertSame(array_keys($positions), array_keys($sorted),
            'the anchors do not appear in getProductStatus() in the order the block writes them. '
            . 'The ORDER IS THE CLAIM: the docblock says the transaction opens, commits, and then '
            . 'runs an unguarded tail whose LAST statement is the binding. Source order: '
            . implode(' then ', array_keys($sorted)));

        /*
         * AND THE MAGNITUDE, because "roughly 145 lines of unguarded post-commit work" is what the
         * docblock is for. A floor rather than the figure: the exact distance is a line count and
         * would drift, while a tail that had shrunk to nothing would make the whole claim obsolete
         * and must not pass quietly.
         */
        $tail = $positions[$tokens[3]] - $positions[$tokens[1]];

        $this->assertGreaterThan(100, $tail,
            'the unguarded tail between ' . $tokens[1] . ' and ' . $tokens[3] . ' is now ' . $tail
            . ' lines. The docblock describes "roughly 145 lines of unguarded post-commit work" '
            . 'and the helper exists because of it, so a tail this short means the docblock and '
            . 'quite possibly the helper need re-reading rather than this number adjusting.');
    }

    /**
     * One method's body, comment-stripped, FROM THE SHARED SCANNER.
     *
     * `Tests\Support\ScansPhpMethods::methodSpansIn()` is what the inventories converted on
     * 2026-12-01 are keyed on. Reusing it rather than writing a brace walk here is the whole
     * point: a second copy of a scanner that must agree is the same drift hazard as a second copy
     * of a figure, and the first draft of this very method carried the defect that trait had
     * already found -- `"a{$x}b"` tokenises as `T_CURLY_OPEN`, an ARRAY token whose text is `{`,
     * closing with a PLAIN `}`, so a walk counting `$token === '{'` sees the closer and not the
     * opener and ends the method inside the string literal. Measured when that was found: **85
     * methods truncated, 157,827 characters of `app/` never scanned.** `getProductStatus()` is
     * 1,497 lines of a payment writer; a span one brace short would move an anchor out of its own
     * method and this ratchet would report the claim as broken when it is not.
     *
     * The span is sliced out of `sourceWithoutComments()`, not out of the trait's own body text,
     * because the stripper replaces each comment with the newlines it contained -- so line
     * distances inside the slice are the file's real ones, which the tail-length assertion needs.
     */
    private function methodBody(string $relativePath, string $method): string
    {
        $found = array_values(array_filter(
            $this->methodSpansIn($relativePath),
            static fn (array $span): bool => $span['name'] === $method
        ));

        $this->assertCount(1, $found,
            $relativePath . ' declares ' . $method . '() ' . count($found) . ' times, so the '
            . 'anchors cannot be scoped to it. Zero means it was RENAMED OR REMOVED, and the '
            . 'docblock then names code that does not exist.');

        $lines = explode("\n", $this->sourceWithoutComments($relativePath));

        return implode(
            "\n",
            array_slice($lines, $found[0]['from'] - 1, $found[0]['to'] - $found[0]['from'] + 1)
        );
    }

    /** @return array<string, array{0: mixed}> */
    public static function unusableStoreIds(): array
    {
        return [
            'null' => [null],
            'zero' => [0],
            'empty string' => [''],
            'not a number' => ['not-a-store'],
            'negative' => [-1],
        ];
    }

    // ---------------------------------------------------------------- reflection

    /** Private by design; reflection keeps it that way. */
    private function committedSince(mixed $storeId, int $mark): bool
    {
        $m = new \ReflectionMethod(PaymentController::class, 'paymeraOrderCommittedSince');
        $m->setAccessible(true);

        return $m->invoke(app(PaymentController::class), $storeId, $mark);
    }

    private function highWaterMark(mixed $storeId): int
    {
        $m = new \ReflectionMethod(PaymentController::class, 'paymeraOrderHighWaterMark');
        $m->setAccessible(true);

        return $m->invoke(app(PaymentController::class), $storeId);
    }

    private function makeOrder(array $attributes = []): int
    {
        return DB::table('orders')->insertGetId(array_merge([
            'product_order_id' => 'ORD-' . uniqid(),
            'product_json' => json_encode([]),
            'product_price' => 0.0, 'delivery_price' => 0.0, 'tax_price' => 0.0,
            'coupon_price' => 0.0, 'final_price' => 0.0,
            'payment_type' => 'cod', 'payment_status' => 'Paid',
            'store_id' => 1, 'created_at' => now(), 'updated_at' => now(),
        ], $attributes));
    }
}
