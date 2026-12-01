<?php

namespace Tests\Unit\Security;

use PHPUnit\Framework\Attributes\Test;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `GAP-410` — NO COUPON WRITER MAY RESOLVE A COUPON FROM A CALLER-SUPPLIED ID WITHOUT A STORE
 * PREDICATE. ENFORCED OVER THE WHOLE APPLICATION, NOT OVER A LIST OF FILES.
 * =================================================================================================
 *
 * `GAP-409` closed one such writer. The independent review of that fix then found **the same defect
 * live in fourteen siblings** — every one `Coupon::find($coupon_data['coupon_id'])`, writing
 * `order_coupon_details` and `user_coupons` from caller-supplied `coupon_info`, across the generic
 * gateway-return writer, the WhatsApp order path and seven gateway controllers. Two were reachable
 * by the same anonymous principal with the same payload; the WhatsApp path needs no precondition at
 * all, because two of its three posting views bypass `processOrder()` and therefore
 * `processCoupon()` entirely.
 *
 * **WHAT MAKES THIS AN OMISSION RATHER THAN A DESIGN, and it is the fact that settles it:** in
 * every one of those same files the *guest-cap* site was **already store-scoped** —
 * `Coupon::where('id', …)->where('store_id', $store->id)`. **The caps were scoped and the writers
 * were not.** One file had been made to agree with its own cap; nine still disagreed with theirs.
 *
 * -------------------------------------------------------------------------------------------------
 * **THE SAFE SET IS ENUMERATED AND IT IS NOT A LIST OF FILENAMES**, which is the whole point:
 * `CLAUDE.md` §3 records that a census keyed on the dangerous spellings is always short by the one
 * nobody thought of, and a census keyed on *the files we happen to know about* is short by the
 * sixteenth site somebody adds tomorrow.
 *
 * So the rule is structural and application-wide: **a `Coupon::find(...)` call is permitted only
 * when its argument is not a request-derived coupon id.** In practice the whole family is spelled
 * `Coupon::find($coupon_data['coupon_id'])` / `$request->coupon_id` / `$requests_data[...]`, and
 * every one of those now reads
 * `Coupon::where('id', …)->where('store_id', $store->id)->first()`.
 *
 * **COMMENTS ARE STRIPPED FIRST, AND HERE THAT IS LOAD-BEARING RATHER THAN DEFENSIVE.** Four
 * docblocks in `app/` quote `Coupon::find($coupon_data['coupon_id'])` verbatim while EXPLAINING why
 * it was wrong — `CouponRedemptionRecorder`'s, `ApiController`'s two, and `PaymentService`'s
 * `GAP-409` note. Without stripping, this file would be red against a fully fixed application, and
 * the obvious "fix" would be to delete the explanations. That is `CLAUDE.md`'s eight-instance trap
 * pointing straight at the prose that documents the defect.
 *
 * -------------------------------------------------------------------------------------------------
 * **WHERE `$store` COMES FROM AT EACH OF THE FIFTEEN, BECAUSE "IT IS ROUTE-DERIVED" WOULD BE FALSE
 * FOR ELEVEN OF THEM AND THAT EXACT OVER-CLAIM WAS CORRECTED IN THIS FAMILY ONCE ALREADY.** A
 * predicate built from caller-supplied input is not a tenant check, so the provenance is traced per
 * group rather than asserted once:
 *
 *  - `PaymentController::getProductStatus()` (2) and `::whatsapp()` (2) — `$slug` is the **route
 *    parameter**, and `whatsapp()` additionally logs and overrides a mismatching body slug.
 *  - the seven gateway controllers (11 in total with the two above's siblings) — `$slug` comes from
 *    `$requests_data['slug']`, and `$requests_data` is **`storedCheckoutState()`**: state written
 *    server-side at initiation, reached only with the gateway's own nonce and behind
 *    `claimGatewayReturn()`. `processBillingInfo()` pinned the route store's slug into that state
 *    before it was stored.
 *  - `PaymentService::getProductStatus()` (1) — the body's slug, sound for the same reason: pinned
 *    by `processBillingInfo()` and independently held by `basketHasForeignProduct()`.
 *
 * **So the coupon id is the caller's and the store is the server's, at every site. That asymmetry
 * is what makes the predicate a check rather than a comparison of two values the caller chose.**
 *
 * **WHY NOT ROUTE THEM ALL THROUGH `CouponRedemptionRecorder`**, which already takes a CODE and
 * resolves store-scoped: because it also records *only what the server granted*, so switching these
 * fifteen sites to it would change what a gateway return records, not merely who it can reach. That
 * is the right destination and it is `GAP-411`'s subject; this change is the narrow one.
 */
final class CouponWritersAreStoreScopedTest extends TestCase
{
    use StripsSourceComments;

    /**
     * Every `.php` file under `app/`, with comments stripped.
     *
     * @return array<string,string>
     */
    private function sources(): array
    {
        $sources = [];
        $root = base_path('app');

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
            $root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.php')) {
                continue;
            }

            $relative = str_replace(base_path() . '/', '', $file->getPathname());
            $sources[$relative] = $this->sourceWithoutComments($relative);
        }

        return $sources;
    }

    #[Test]
    public function test_premise_the_corpus_was_really_read_and_comments_really_stripped(): void
    {
        $sources = $this->sources();

        $this->assertGreaterThan(300, count($sources),
            'only ' . count($sources) . ' files under app/ were read, so "no writer does this" '
            . 'would be a statement about the walk.');

        /*
         * THE STRIPPING IS PROVED, not assumed: `PaymentService`'s GAP-409 note quotes the forbidden
         * expression verbatim, so the raw file contains it and the stripped one must not.
         */
        $anchor = 'app/Services/CouponRedemptionRecorder.php';
        $raw = (string) file_get_contents(base_path($anchor));

        $this->assertStringContainsString("Coupon::find(\$coupon_data['coupon_id'])", $raw,
            'premise: ' . $anchor . "'s docblock no longer quotes the forbidden expression, so "
            . 'this file can no longer prove its own comment-stripping works. Point the premise '
            . 'at another comment that does — four files in app/ quote it while explaining it.');
        $this->assertStringNotContainsString(
            "Coupon::find(\$coupon_data['coupon_id'])",
            $sources[$anchor] ?? '',
            'comment stripping is NOT working: the docblock quotation survived, so this census '
            . 'measures prose about the defect rather than the defect.');
    }

    /**
     * Statements, with their original line numbers, comments already stripped and blank lines
     * dropped. A "statement" ends at the first `;` at any nesting — crude, and sufficient, because
     * a `Coupon::` resolve is never spread across two of them in this codebase.
     *
     * @return list<array{line:int, text:string}>
     */
    private function statements(string $source): array
    {
        $statements = [];
        $current = '';
        $startLine = 1;
        $line = 1;

        foreach (preg_split('//u', $source) ?: [] as $char) {
            if ($char === "\n") {
                $line++;
            }

            /*
             * `trim($current)` AND NOT `$current === ''` — this is a real bug the per-site case
             * caught in its first run, and it would have made every future failure message
             * useless: after a `;` the buffer is reset, but the very next character is the newline,
             * so `$current` was `"\n"` rather than `''` and the line anchor never re-armed. Every
             * statement in every file reported **line 1**.
             */
            if (trim($current) === '' && trim($char) !== '') {
                $startLine = $line;
            }

            $current .= $char;

            if ($char === ';') {
                $text = trim((string) preg_replace('/\s+/', ' ', $current));

                if ($text !== '') {
                    $statements[] = ['line' => $startLine, 'text' => $text];
                }

                $current = '';
            }
        }

        return $statements;
    }

    /**
     * **THE RECOGNITION AXIS, REBUILT — THE FIRST VERSION COULD NOT TELL THE FIX FROM A RENAME.**
     *
     * It keyed on `Coupon::find($coupon_data|$requests_data…)`, which catches the PRE-FIX form (so
     * it was falsifiable, which is why it looked sound) and misses **the fix with its content
     * deleted**: `Coupon::where('id', $coupon_data['coupon_id'])->first()` without the store
     * predicate. It also missed `Coupon::find($request->coupon_id)` — three existing sites use
     * that spelling — and `findOrFail`, `whereKey`, `query()->find`, and an id assigned to a local
     * first. **Fourteen of the sixteen sites could have been reverted green.** Found by the
     * independent review; `CLAUDE.md` §3's two-axis rule, failed on the second axis twice in one
     * day by the same author.
     *
     * **SO THIS NO LONGER ASKS "WHICH METHOD NAME IS USED". It asks: does a statement that resolves
     * a `Coupon` from caller data carry a store predicate?** Spelling-independent by construction —
     * `find`, `findOrFail`, `whereKey`, `where('id', …)` and `query()->find` all occur inside such
     * a statement, and a new spelling nobody has thought of does too.
     *
     * `(?<![A-Za-z])Coupon::` excludes `PlanCoupon` and `PlanUserCoupon`, which carry no store
     * dimension — measured, after the first version caught eight files that were all its own
     * regex's false positives.
     */
    #[Test]
    public function test_every_coupon_resolved_from_caller_data_carries_a_store_predicate(): void
    {
        $offenders = [];

        foreach ($this->sources() as $relative => $source) {
            foreach ($this->statements($source) as $statement) {
                $text = $statement['text'];

                if (preg_match('#(?<![A-Za-z])Coupon::#', $text) !== 1) {
                    continue;
                }

                /* Does it resolve by an id, in ANY spelling? */
                $resolvesById = preg_match(
                    '#(?:find|findOrFail|whereKey)\s*\(|where\s*\(\s*[\'"]id[\'"]\s*,#',
                    $text
                ) === 1;

                if (! $resolvesById) {
                    continue;
                }

                /* Is the id caller-derived? `$request->`, a request array, or a local named for one. */
                $callerDerived = preg_match(
                    '#\$(?:coupon_data|requests_data|request|input|data)#',
                    $text
                ) === 1;

                if (! $callerDerived) {
                    continue;
                }

                if (! str_contains($text, "->where('store_id'")
                    && ! str_contains($text, '->where("store_id"')) {
                    $offenders[] = $relative . ':' . $statement['line'] . '  ' . substr($text, 0, 120);
                }
            }
        }

        $this->assertSame([], $offenders, sprintf(
            "These statements resolve a `Coupon` from caller-supplied data with NO store predicate, "
            . "so the lookup reaches every tenant's coupons — `Coupon` is not in "
            . "`config/tenancy.php`'s `scoped_models`:\n  %s\n\nUse\n"
            . "    Coupon::where('id', \$id)->where('store_id', \$store->id)->first()\n"
            . "and take the RECORDED fields off the resolved row, not off the request: "
            . "`coupon_discount_type` and `coupon_discount_number` are inputs to "
            . "`Order::returnedAmountOf()`, and posting a SMALLER discount than the real coupon's "
            . "makes a later return subtract less and OVER-REFUND the caller. That is a payable, "
            . "not a label. See GAP-409 and GAP-410.",
            implode("\n  ", $offenders)));
    }

    /**
     * **AND PER SITE: every `order_coupon_details` writer's own `$Coupon` resolve must be
     * store-scoped.** The case above is application-wide and keyed on caller data; this one is
     * keyed on the WRITER, so a resolve whose id provenance is not recognisable still cannot ship
     * unscoped at the sixteen places that record a redemption. Nothing in the blocking suite
     * asserted this before — the review's finding.
     */
    #[Test]
    public function test_every_coupon_writer_resolves_its_coupon_within_the_store(): void
    {
        $unscoped = [];
        $writers = 0;

        foreach ($this->sources() as $relative => $source) {
            $statements = $this->statements($source);

            foreach ($statements as $i => $statement) {
                if (! str_contains($statement['text'], 'new OrderCouponDetail(')) {
                    continue;
                }

                $writers++;

                /* The nearest preceding `$Coupon = …` statement is this writer's resolve. */
                /*
                 * `$coupon` OR `$Coupon`, case-insensitively — `CouponRedemptionRecorder`, which is
                 * the CANONICAL writer and the one the other sixteen should eventually route
                 * through, names it `$coupon` and resolves by CODE through `findByExactCode()`
                 * with a store-scoped constraint closure. The first version of this rule reported
                 * it as unscoped, which was a false positive against the one implementation that
                 * is right.
                 */
                $resolve = null;
                for ($j = $i; $j >= 0 && $j > $i - 12; $j--) {
                    /* `=(?!=)` — an ASSIGNMENT, not a comparison. Without the lookahead this
                       matched `if ($coupon === null)` and reported the guard as the resolve. */
                    if (preg_match('#\$coupon\s*=(?!=)#i', $statements[$j]['text']) === 1) {
                        $resolve = $statements[$j];
                        break;
                    }
                }

                if ($resolve === null) {
                    $unscoped[] = $relative . ':' . $statement['line'] . '  (no `$Coupon =` resolve found above the writer)';
                    continue;
                }

                if (! str_contains($resolve['text'], "->where('store_id'")
                    && ! str_contains($resolve['text'], '->where("store_id"')) {
                    $unscoped[] = $relative . ':' . $resolve['line'] . '  ' . substr($resolve['text'], 0, 120);
                }
            }
        }

        $this->assertGreaterThanOrEqual(16, $writers,
            'only ' . $writers . ' `order_coupon_details` writers were found; there were SIXTEEN '
            . 'when GAP-410 closed (fifteen siblings plus `PaymentService`\'s mirror arm). A lower '
            . 'figure means a writer was deleted or the statement splitter broke.');

        $this->assertSame([], $unscoped, sprintf(
            "These `order_coupon_details` writers resolve their coupon with NO store predicate:\n  %s",
            implode("\n  ", $unscoped)));
    }

    /**
     * AND THE ROW IS NOT WRITTEN WHEN NOTHING RESOLVED. Eight of the fifteen sites called
     * `$OrderCouponDetail->save()` **unconditionally**, so a null coupon still produced a row
     * carrying the request's own `coupon_id` — worse than the site `GAP-409` fixed, because the
     * store predicate alone does not stop it.
     */
    #[Test]
    public function test_no_order_coupon_detail_is_saved_without_a_resolved_coupon(): void
    {
        $offenders = [];

        foreach ($this->sources() as $relative => $source) {
            /*
             * CODE LINES ONLY, WITH THEIR ORIGINAL NUMBERS KEPT FOR THE MESSAGE.
             *
             * Comment stripping replaces a docblock with BLANK LINES, so a long explanation
             * silently pushes the code apart and any line-distance window measures prose length
             * instead of code. That is not hypothetical: it reported `PaymentService`'s own
             * GAP-409 site, where the guard is present, because the forty-line note explaining
             * GAP-409 sat between the `if` and the write. **A census that measures distance must
             * measure it in code.**
             */
            $lines = [];
            foreach (explode("\n", $source) as $number => $text) {
                if (trim($text) !== '') {
                    $lines[$number] = $text;
                }
            }

            $lines = array_values(array_map(
                static fn ($number, $text) => ['number' => $number + 1, 'text' => $text],
                array_keys($lines),
                $lines
            ));

            foreach ($lines as $i => $entry) {
                $line = $entry['text'];

                if (trim($line) !== '$OrderCouponDetail->save();') {
                    continue;
                }

                /*
                 * THE WINDOW IS ANCHORED ON THE OBJECT'S OWN CONSTRUCTION, NOT ON A LINE COUNT.
                 * A fixed lookback is a guess, and the first version's guess of 14 lines reported
                 * the two sites in `PaymentService` -- where the guard IS present -- because that
                 * block carries nine assignments between the `if` and the `save()`. Searching from
                 * `new OrderCouponDetail()` backwards a few lines finds the guard wherever the
                 * block's length happens to put it, and cannot drift when somebody adds a column.
                 */
                $construct = null;
                for ($j = $i; $j >= 0 && $j > $i - 30; $j--) {
                    if (str_contains($lines[$j]['text'], 'new OrderCouponDetail(')) {
                        $construct = $j;
                        break;
                    }
                }

                $from = $construct === null ? max(0, $i - 20) : max(0, $construct - 6);
                $above = implode("\n", array_map(
                    static fn (array $e): string => $e['text'],
                    array_slice($lines, $from, $i - $from + 1)
                ));

                if (preg_match('#if\s*\(\s*(?:isset\s*\(\s*)?\$Coupon#', $above) !== 1) {
                    $offenders[] = $relative . ':' . $entry['number'];
                }
            }
        }

        $this->assertSame([], $offenders, sprintf(
            "These `order_coupon_details` writes are not gated on a resolved coupon, so a coupon "
            . "id that resolves to nothing in this store still produces a row:\n  %s\n\n"
            . "Wrap the save in `if (\$Coupon) { … }`. GAP-410.",
            implode("\n  ", $offenders)));
    }

    /**
     * THE COUNTERPART THAT STOPS THIS FILE BEING SATISFIED BY DELETION: the writers must still
     * EXIST. A change that removed every coupon-recording block would pass both cases above and
     * re-open `P4-F134` — a redemption missing from `user_coupons` is a cap that cannot fire.
     */
    #[Test]
    public function test_the_store_scoped_writers_are_still_there(): void
    {
        $scoped = 0;

        foreach ($this->sources() as $source) {
            /*
             * **BOUNDED TO ONE STATEMENT, AND WITH THE `PlanCoupon` LOOKBEHIND — both corrections
             * from the independent review, and the honest report is that NEITHER MOVED THE NUMBER
             * TODAY.** The first form was `.*?` under `/s` with no bound, so it could pair a
             * `Coupon::where('id', …)` with ANY later `->where('store_id'` in the same file —
             * including a `TaxMethod` query in `PaymentController` — and it lacked
             * `(?<![A-Za-z])`, so `PlanCoupon::where('id', …)` could count. Measured both ways on
             * 2026-12-01: **29 either way**, and the two files that do carry
             * `PlanCoupon::where('id', …)` (`Flutterwave`, `SSLCommerz`) match under neither. So
             * the latent false-positive channels were real and currently unexercised — which is
             * worth closing and NOT worth claiming a figure change for.
             */
            $scoped += preg_match_all(
                "#(?<![A-Za-z])Coupon::where\s*\(\s*'id'\s*,[^;]*?->where\s*\(\s*'store_id'#s",
                $source
            );
        }

        /*
         * THE THRESHOLD IS THE MEASURED NUMBER, NOT A SLACK ONE. It was 15 against a real 29, i.e.
         * fourteen writers could have been deleted with this case still green — which is most of
         * the population it exists to protect. Derived 2026-12-01 across 10 files: the 16 writer
         * resolves plus the pre-existing guest-cap sites.
         */
        $this->assertGreaterThanOrEqual(29, $scoped,
            'only ' . $scoped . ' store-scoped coupon-by-id resolutions remain in app/, against 29 '
            . 'measured when GAP-410 closed (16 writers plus the guest-cap sites). A LOWER figure '
            . 'means coupon recording was DELETED rather than scoped — which passes every other '
            . 'case in this file and re-opens P4-F134, because every coupon cap is a count on '
            . '`user_coupons`. A HIGHER one is a new writer: raise this deliberately and say why.');
    }
}
