<?php

namespace Tests\Feature\Commerce;

use Tests\TestCase;

/**
 * P1-ORD-02 (#21) CRITERION 3 -- WHICH ORDER WRITERS RECONCILE THEIR TOTAL, AS A DECLARED SET.
 * =================================================================================================
 *
 * Owner direction, 2026-10-24: *"Enforce server-authoritative payable totals across active order
 * paths."*
 *
 * WHY THIS IS A CENSUS AND NOT THIRTEEN MORE CALL SITES. Discovering the writers found **16 files
 * that persist an order total and 3 that call App\Services\OrderTotalReconciler**. Wiring the other
 * thirteen would mean editing seven gateway controllers, the admin API, the refund controller, the
 * POS, two models and a currency service -- money paths this environment cannot drive end to end,
 * so I could neither measure the change nor prove it harmless. The ledger already records why those
 * paths resist it: their pricing branches build the total from different bases.
 *
 * AND THE FIGURE 16 IS ITSELF A CORRECTION. A first pass used a shell `grep`, which does not strip
 * comments: it reported 14, MISSED PayUPaymentController, PosController and Models/Utility.php, and
 * wrongly included Concerns/ResolvesPartialPaymentDeposit.php, whose only mention of the construct
 * is in prose. The scan below uses PHP's tokenizer and is the authority; the grep is exactly the
 * census-by-spelling failure this project has recorded four times.
 *
 * SO THE DELIVERABLE IS DIFFERENT, AND BETTER THAN A GUESS: the coverage becomes a DECLARED SET
 * that this test asserts in both directions. Before, "which writers reconcile?" had no answer
 * anywhere; now it has one, it is visible, and it cannot drift silently:
 *
 *   - a NEW file that persists an order total and appears in neither list FAILS this test, so a
 *     fifteenth writer cannot be added without a decision about its arithmetic;
 *   - a file declared UNCOVERED that quietly gains a reconciler call also FAILS, because that is
 *     progress the ledger should record rather than absorb -- the same both-directions rule
 *     `.github/known-test-outcomes.json` applies to the suite.
 *
 * WHAT WAS ACTUALLY FIXED IN THIS PACKAGE: `ApiController::place_order` -- the storefront writer
 * every mobile client uses -- carried only a COMMENT referring to the reconciler while calling
 * nothing, so the most-used writer was the one with no arithmetic check. It is wired now, and it
 * would have caught the coupon defect fixed alongside it (product_price 200.00, coupon_price 50.00,
 * final_price 200.00 -- a row that does not add up).
 *
 * WHAT THIS TEST DOES NOT CLAIM: that the writers in `DECLARED_UNCOVERED` are correct. They are
 * uncovered, which is a different and weaker statement, and it is written down here rather than
 * left to be rediscovered.
 *
 * -------------------------------------------------------------------------------------------------
 * 2026-12-16 -- `P01-C1` LIMB 1: THE PARTITION MOVED 3/12 TO 7/8, AND THE PREMISE OF THE PARAGRAPH
 * ABOVE ("money paths this environment cannot drive end to end") WAS FALSE FOR FOUR OF THEM.
 * -------------------------------------------------------------------------------------------------
 * `OrderRefundController` (both writers), `PosController`, `Models/Order` and
 * `StoreCurrencyConversionService` are each driven end to end by a Feature test in this directory
 * today -- `RefundRecomputationRepresentationTest` already drove the refund settlement before this
 * change, and `PosTillSingleTaxApplicationTest` already drove the till -- so the reason given for
 * leaving them out had been overtaken by the suite that grew around them. Each now calls
 * `warnIfInconsistent()` at the statement that persists the total, and each has a test that reads the
 * warn-only line back rather than asserting the call exists in source.
 *
 * THE SEVEN GATEWAY RETURNS ARE STILL OUT, for the reason this file always gave and `CLAUDE.md` §3
 * restates as a property of the machine: driving one needs an input refused BEFORE its outbound call,
 * and this container HAS egress -- a lane once really sent a fabricated bearer token to
 * `api.paystack.co` acting on a document that said otherwise.
 *
 * AND THE EIGHTH ENTRY IS NOT A WRITER: see the note on `Api/DashboardController.php` in
 * `DECLARED_UNCOVERED`. It stays declared because the CONSTRUCT still matches it.
 *
 * THE SCAN STRIPS COMMENTS WITH PHP'S OWN TOKENIZER. A docblock mentioning `warnIfInconsistent` --
 * and several in this codebase do -- would otherwise make a file read as covered. That is this
 * project's recorded ratchet failure, committed twice before.
 */
class OrderTotalReconcilerCoverageTest extends TestCase
{
    /**
     * Files that persist an order total AND reconcile it. Each is a path relative to app/.
     *
     * `PaymentController` holds two writers and `ApiController` one; the count of CALLS is not
     * asserted, only that the file reconciles at all, because a file with two writers and one call
     * is a question this test cannot answer from source alone.
     */
    private const COVERED = [
        'Services/PaymentService.php',
        'Http/Controllers/PaymentController.php',
        'Http/Controllers/Api/ApiController.php',
        // `P01-C1` limb 1, 2026-12-16 -- the four REACHABLE writers that were declared uncovered.
        // Each now calls `warnIfInconsistent()` at the statement that persists the total, with the
        // components THAT writer derived the total from, and each is driven by its own Feature test
        // that reads the warn-only line back. All four are warn-only: promoting any of them to
        // `assertConsistent()` would refuse a refund cancellation, a settled refund, a till sale, a
        // product return or a store's currency conversion, which is `P1-ORD-02` criterion 1 and the
        // owner's call. See `OrderTotalReconcilerSeamCoverageTest` and the four per-writer tests.
        'Http/Controllers/OrderRefundController.php',
        'Http/Controllers/PosController.php',
        'Models/Order.php',
        'Services/StoreCurrencyConversionService.php',
    ];

    /**
     * Files that persist an order total and do NOT reconcile it. Declared, not approved.
     *
     * The seven gateway controllers are the group the ledger records as undrivable here: a full
     * checkout per provider needs that provider's sandbox. **The five "reachable but each carries its
     * own base question" entries that used to follow them left on 2026-12-16 (`P01-C1` limb 1): four
     * moved to `COVERED`, and the fifth -- `Api/DashboardController.php` -- stayed with a different
     * reason, because it was measured not to be a writer at all.** The cutover from warn-only to
     * refusal is still P1-ORD-02 criterion 1 and still open for every entry in `COVERED`.
     *
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *  `Models/Utility.php` LEFT THIS LIST ON 2026-12-02, AND A **REMOVAL** IS HOW A CENSUS BREAKS.
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     * `3d9fef1dc` (`J37`, the referral scope) replaced the body of `Utility::affiliateTransaction()`
     * with a delegation to `App\Support\Referrals\ReferralRewards::grantFor()`, and the line this
     * census was keyed on — `$transaction->final_price = $order->final_price;` — went with it. The
     * file now holds **zero** `->final_price =` assignments (measured with the tokenizer below), so
     * `test_no_declared_writer_has_disappeared` failed on an entry describing a tree that no longer
     * exists. CLAUDE.md §3 records this half as the one nobody expects: a removal reads as a
     * tidy-up rather than as a census edit, and the commit's own author did not notice.
     *
     * **THE WRITE SURVIVED, AND IT WAS NEVER AN ORDER TOTAL.** It is at
     * `ReferralRewards::grantFor()`, as `'final_price' => $finalPrice` in the `affiliate_transactions`
     * insert payload — a copy of the order's total onto a COMMISSION LEDGER row, which is what
     * `AffiliateTransaction::$final_price` has always been. The order's own total is not written
     * anywhere in either file, before or after. So this entry was a **false positive of the
     * construct** from the start: `/->\s*final_price\s*=(?!=)/` matches that property on ANY model,
     * and the census's own comment calls it *"an assignment TO an order's final_price"*. Removing
     * the entry therefore loses no coverage of a payable total, and nothing on the money path
     * changed — which is the question a disappeared order-total writer has to be asked before its
     * declaration is edited away.
     *
     * **AND THE NEW SITE IS INVISIBLE TO THIS SCAN, WHICH IS STATED RATHER THAN LEFT TO BE FOUND.**
     * `writers()` requires the PROPERTY form before it will classify a file, so a payload-only
     * writer (`'final_price' =>` with no `->final_price =`) is skipped — 13 files in `app/` are in
     * that shape today, `ReferralRewards` among them. That is the construct's deliberate boundary
     * (an array key alone is "a response or an update() payload"), and it is the reason this
     * particular departure is safe; it is not a claim that every payload writer is.
     */
    private const DECLARED_UNCOVERED = [
        // the seven gateway returns -- the group the ledger records as undrivable here, because a
        // full checkout per provider needs that provider's sandbox
        'Http/Controllers/AuthorizeNetPaymnetController.php',
        'Http/Controllers/CinetPayController.php',
        'Http/Controllers/EasebuzzController.php',
        'Http/Controllers/KhaltiPaymnetController.php',
        'Http/Controllers/NMIPayController.php',
        'Http/Controllers/PaiementProPaymentController.php',
        'Http/Controllers/PayUPaymentController.php',
        /*
         * AND ONE THAT IS NOT A WRITER AT ALL -- MEASURED 2026-12-16, `P01-C1` limb 1.
         * -----------------------------------------------------------------------------------------
         *
         * `Api/DashboardController.php` IS A FALSE POSITIVE OF THE CONSTRUCT, exactly as
         * `Models/Utility.php` was before it left this list, and the previous reason on this line
         * (*"reachable, but each carries its own base question"*) was wrong about it. It holds two
         * `->final_price =` assignments and NEITHER persists anything:
         *
         *   `ProductList()`  writes it on a **Product**, inside `$Products->getCollection()
         *                    ->transform(...)`, right after `setAppends(array_diff(..., ['final_price']))`
         *                    so the formatted scalar is what serialises. Not an order at all.
         *   `OrderList()`    writes it on an Order inside `$orders->getCollection()->transform(...)`,
         *                    beside the same `number_format(..., 2, '.', '')` treatment of
         *                    `product_price`, `delivery_price`, `coupon_price` and `tax_price`,
         *                    immediately before `response()->json(...)`.
         *
         * MEASURED: neither method contains `save`, `update(` or `push` anywhere in its body, so both
         * are response FORMATTING of rows read moments earlier. Forcing `warnIfInconsistent()` into
         * either would compare a response payload against itself -- the meaningless comparison this
         * limb was told to rule out rather than manufacture -- and in `ProductList()`'s case it would
         * be reconciling a catalogue row as if it were an order.
         *
         * IT STAYS DECLARED RATHER THAN BEING DELETED, which is the opposite of what `Models/Utility.php`
         * did, and the difference is the construct: `writers()` still MATCHES this file, so removing
         * the entry would fail `test_every_order_total_writer_is_declared` as an undeclared writer.
         * `Utility.php` could leave because its matching assignment was removed from the tree. The
         * honest record is therefore "declared, and known not to persist an order total".
         */
        'Http/Controllers/Api/DashboardController.php',
    ];

    /** Source with every comment and docblock removed, so prose cannot satisfy the scan. */
    private function codeOnly(string $path): string
    {
        $out = '';

        foreach (token_get_all((string) file_get_contents($path)) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $out .= is_array($token) ? $token[1] : $token;
        }

        return $out;
    }

    /** @return array<string, bool> relative path => whether it reconciles */
    private function writers(): array
    {
        $root = base_path('app');
        $found = [];

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));

        foreach ($files as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $code = $this->codeOnly($file->getPathname());

            // The construct, not a word: an assignment TO an order's final_price.
            if (! preg_match('/->\s*final_price\s*=(?!=)/', $code)
                && ! preg_match('/[\'"]final_price[\'"]\s*=>/', $code)) {
                continue;
            }

            // Only files that actually write an ORDER total, not a response payload. An assignment
            // to `->final_price` on a model instance is the shape; a `'final_price' =>` array key
            // alone is a response or an update() payload, which still persists one.
            if (! preg_match('/->\s*final_price\s*=(?!=)/', $code)) {
                continue;
            }

            $relative = str_replace($root . DIRECTORY_SEPARATOR, '', $file->getPathname());
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', $relative);

            $found[$relative] = (bool) preg_match('/warnIfInconsistent|assertConsistent/', $code);
        }

        ksort($found);

        return $found;
    }

    /**
     * THE PREMISE: the scan finds the writers at all.
     *
     * Every assertion below is satisfied by a scan that finds nothing, so this has to hold first.
     */
    public function test_the_scan_reaches_the_order_writers_it_claims_to(): void
    {
        $writers = $this->writers();

        $this->assertGreaterThanOrEqual(10, count($writers),
            'the scan found ' . count($writers) . ' order-total writers, which is too few: the '
            . 'construct or the comment-stripping has drifted and every assertion below is vacuous');

        $this->assertArrayHasKey('Http/Controllers/Api/ApiController.php', $writers,
            'Premise: place_order is an order-total writer.');
    }

    /** No writer may be absent from both lists: a fifteenth one needs a decision, not silence. */
    public function test_every_order_total_writer_is_declared(): void
    {
        $declared = array_merge(self::COVERED, self::DECLARED_UNCOVERED);
        $undeclared = array_diff(array_keys($this->writers()), $declared);

        $this->assertSame([], array_values($undeclared),
            "A NEW ORDER-TOTAL WRITER IS NOT DECLARED HERE:\n  " . implode("\n  ", $undeclared)
            . "\n\nDecide whether it reconciles its total. If it does, add it to COVERED; if it "
            . 'does not, add it to DECLARED_UNCOVERED with the reason. Do not delete this test to '
            . 'get green -- the point is that the answer is written down.');
    }

    /** And nothing declared may have vanished, which would make its entry a stale claim. */
    public function test_no_declared_writer_has_disappeared(): void
    {
        $writers = array_keys($this->writers());

        foreach (array_merge(self::COVERED, self::DECLARED_UNCOVERED) as $declared) {
            $this->assertContains($declared, $writers,
                "{$declared} is declared as an order-total writer and is no longer one. If it was "
                . 'refactored, remove its entry; leaving it makes this census describe a tree that '
                . 'does not exist.');
        }
    }

    /** The covered ones really do reconcile. */
    public function test_the_covered_writers_reconcile_their_total(): void
    {
        $writers = $this->writers();

        foreach (self::COVERED as $path) {
            $this->assertTrue($writers[$path] ?? false,
                "{$path} is declared as reconciling its order total and does not call "
                . 'warnIfInconsistent() or assertConsistent() in code (comments stripped).');
        }
    }

    /**
     * AND THE OTHER DIRECTION, which is what stops this file becoming a rubber stamp.
     *
     * A writer declared uncovered that gains a reconciler call is PROGRESS -- and it must be
     * recorded as such rather than absorbed silently, because the count of uncovered writers is
     * the measure P1-ORD-02 criterion 3 is tracked by.
     */
    public function test_no_uncovered_writer_has_quietly_gained_coverage(): void
    {
        $writers = $this->writers();
        $gained = [];

        foreach (self::DECLARED_UNCOVERED as $path) {
            if ($writers[$path] ?? false) {
                $gained[] = $path;
            }
        }

        $this->assertSame([], $gained,
            "THESE WRITERS NOW RECONCILE AND ARE STILL DECLARED UNCOVERED:\n  "
            . implode("\n  ", $gained)
            . "\n\nMove them to COVERED and update the P1-ORD-02 ledger row: criterion 3 is "
            . 'measured by how many writers are left, so an unrecorded improvement loses the count.');
    }
}
