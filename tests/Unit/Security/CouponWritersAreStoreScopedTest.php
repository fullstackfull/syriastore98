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

    #[Test]
    public function test_no_coupon_is_resolved_from_a_request_supplied_id(): void
    {
        $offenders = [];

        /*
         * The request-derived argument spellings this application actually uses. `Coupon::find()`
         * on a SERVER-derived id is not the subject -- what makes this a tenancy defect is that
         * the id came from the caller.
         */
        /*
         * `(?<![A-Za-z])Coupon` EXCLUDES `PlanCoupon`, AND THE DISTINCTION WAS MEASURED RATHER
         * THAN ASSUMED — the first version of this pattern caught eight extra files and every one
         * was a false positive of my own regex. `PlanCoupon` is the PLATFORM's plan-purchase
         * coupon: it carries no store dimension, so a caller-supplied id there crosses no tenant
         * and is a different question (`P01-D2`'s). `Coupon` is the per-store one this row is
         * about.
         *
         * **But two of those eight were not false positives and are registered in `GAP-410`
         * rather than fixed here:** `SspayController` and `ToyyibpayController` resolve
         * `Coupon::find($request->coupon_id)` — the STORE model — on the PLAN-PURCHASE path, where
         * their six siblings all use `PlanCoupon`. Whether a platform plan purchase may redeem a
         * merchant's store coupon is a business rule on the platform-revenue path, not a predicate
         * to add. They are excluded by argument spelling (`$request->coupon_id`), so this census
         * does not silently pass them either — it does not claim them.
         */
        $pattern = '#(?<![A-Za-z])Coupon::find\s*\(\s*\$(?:coupon_data|requests_data)\b#';

        foreach ($this->sources() as $relative => $source) {
            if (preg_match_all($pattern, $source, $matches) >= 1) {
                $offenders[] = $relative . '  (' . count($matches[0]) . ')';
            }
        }

        $this->assertSame([], $offenders, sprintf(
            "These files resolve a coupon from a REQUEST-SUPPLIED id with no store predicate, so "
            . "the writer reaches every tenant's coupons — `Coupon` is not in "
            . "`config/tenancy.php`'s `scoped_models`:\n  %s\n\nUse\n"
            . "    Coupon::where('id', \$id)->where('store_id', \$store->id)->first()\n"
            . "and take the recorded fields off the resolved row, not off the request: "
            . "`coupon_discount_type` and `coupon_discount_number` are inputs to "
            . "`Order::returnedAmountOf()`, so a posted `percentage` changes what a later RETURN "
            . "subtracts from `final_price`. See GAP-409 and GAP-410.",
            implode("\n  ", $offenders)));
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
            $scoped += preg_match_all(
                "#Coupon::where\s*\(\s*'id'\s*,.*?->where\s*\(\s*'store_id'#s",
                $source
            );
        }

        $this->assertGreaterThanOrEqual(15, $scoped,
            'only ' . $scoped . ' store-scoped coupon-by-id resolutions remain in app/. There were '
            . '15 writers plus the pre-existing guest-cap sites when GAP-410 was closed, so a '
            . 'figure below that means coupon recording was DELETED rather than scoped — which '
            . 'passes the cases above and re-opens P4-F134, because every coupon cap is a count '
            . 'on `user_coupons`.');
    }
}
