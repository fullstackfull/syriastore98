<?php

namespace Tests\Unit\Reports;

use App\Support\Metrics\MetricCaveat;
use App\Support\Reports\ReportFigureNote;
use Tests\TestCase;

/**
 * THE REPORT FIGURE SENTENCES EXIST IN EXACTLY ONE PLACE, and this test exists because a
 * mutation proved the other tests could not see a copy.
 * =================================================================================================
 *
 * `ReportExportsCarryTheScreensCaveatTest` asserts the exported sentence is identical to
 * `ReportFigureNote`'s own return value. That catches a DRIFTED copy. Measured 2026-11-21: it does
 * NOT catch a VERBATIM one -- pasting
 *
 *     __('The total value of items ordered. ...') . ' ' . MetricCaveat::message(FLOAT_PRECISION)
 *
 * back into `ReportController` in place of the call left all seven of those tests green, because
 * an identical string is identical. An earlier draft of that file's docblock claimed otherwise and
 * was wrong.
 *
 * A verbatim copy is not harmless -- it is precisely the state this work started from. The
 * definition sentence was duplicated as an identical literal in FOUR blades, and because nothing
 * read it from one place, two of those four carried the precision caveat beside it and two did
 * not. The duplication is what allowed the divergence; the divergence is what hid the defect.
 *
 * So the invariant is structural and that is the only way to assert it: in first-party application
 * code, these sentences appear in `ReportFigureNote` and nowhere else.
 *
 * WHAT IS DELIBERATELY NOT IN SCOPE:
 *
 *  - `resources/lang/*.json` -- the translation catalogue must contain the key; that is its job.
 *  - `tests/` -- a test SHOULD hardcode the text it expects, so that it still fails if the
 *    constant and the catalogue are changed together. Scoping the census to `app/` and
 *    `resources/views/` is what keeps this test from forbidding the very assertions that give it
 *    its meaning.
 *  - `packages/workdo/` and `storage/framework/views/` -- vendored code and the compiled Blade
 *    cache, neither of which is a source file anyone edits.
 */
final class ReportFigureNoteIsTheOnlySourceTest extends TestCase
{
    /**
     * The hints that carry `MONEY_FLOAT_PRECISION` ("these figures") rather than `FLOAT_PRECISION`
     * ("this figure"), because they serve rows with six money columns.
     *
     * DEFINED ONCE AND USED BY BOTH CASES. A mutation removing `moneyRowHint` from the plural
     * case's own hint list SURVIVED while this was two hand-kept lists: the singular census
     * excluded it and the plural case simply stopped checking it, so a hint could fall between
     * them and be asserted nowhere -- which is how `moneyRowHint` came to be unchecked in the
     * first place. The plural case now asserts it covers this list exactly.
     */
    private const PLURAL_FAMILY = ['moneyRowHint', 'salesRowHint'];

    /**
     * THE THIRD FAMILY: a hint for a row with NO money column at all.
     *
     * `P05-15`(a) / `D-N38`. The customer report writes five columns and every one is a COUNT --
     * orders by their `is_guest` flag, customers by a registration date -- so there is no float to
     * be imprecise and neither precision sentence is true of it. It is excluded from both censuses
     * above for that reason and, per this file's own rule, excluding a hint does NOT exempt it:
     * `test_the_count_only_hint_carries_what_it_counts_and_no_precision_caveat()` holds it to the
     * claim that IS true of it, and asserts the absence of the two that are not.
     */
    private const COUNTS_FAMILY = ['customerRowHint'];

    /** The sentences that must have exactly one home, and the file that is allowed to be it. */
    private const HOME = 'app/Support/Reports/ReportFigureNote.php';

    private function sentences(): array
    {
        return [
            'the Order value definition' =>
                'The total value of items ordered. This is not payments received, and not profit.',
            'the gross Order value definition' =>
                'The full amount the orders came to: after coupons, and including shipping and tax. '
                . 'This is what customers were asked to pay, not what they paid, and not profit.',
            'the Shipping charged definition' =>
                'What customers were charged for delivery on these orders, whatever their payment '
                . 'status. Where the plan charges shipping, it is already part of order value '
                . 'including shipping and tax.',
            /*
             * `P04-P2-03` / `P4-F120`, 2026-12-14. THE SENTENCE MOVED WITH THE FIGURE: the tile was
             * re-pointed off `orders.coupon_price` (the line-level component) onto the
             * authoritative applied discount, so its definition now names that basis instead of
             * only saying the discount is already deducted. Matched from `as the server calculated
             * it` onward -- the clause the re-point added, and the one a reversion would drop --
             * so the census string carries no comma-heavy prefix that a re-wording of the opening
             * would make fail for the wrong reason.
             */
            'the Coupon value applied definition' =>
                'as the server calculated it for each order, not the configured coupon rate. It is '
                . 'already deducted from order value.',

            /*
             * P5-R7-B, added on the independent review's note that the new sentence was outside
             * this census -- a verbatim copy of it into a controller or blade would have passed.
             *
             * THE FRAGMENT STOPS SHORT OF THE APOSTROPHE DELIBERATELY. The source literal is
             * `report\'s` (an escaped apostrophe inside a single-quoted PHP string), so a census
             * string containing a plain `report's` does not match the file's bytes and the census
             * would fail for the wrong reason -- the review flagged exactly this trap. Matching
             * from `from the payment ledger` onward is unambiguous and apostrophe-free.
             */
            'the collected-payments export sentence' =>
                'from the payment ledger: :value. This is one total for the whole period, not a '
                . 'figure for each row.',

            /*
             * P05-15(1) / ANA-007(h), 2026-11-30. BOTH OF THESE WERE LITERALS SOMEWHERE ELSE and
             * both are now read from `ReportFigureNote` by two callers each, which is exactly the
             * condition this census exists to hold.
             *
             * `Items ordered` was a literal in `reports/_sales_stats.blade.php`, where no export
             * handler could read it -- so the file dropped a qualifier the screen printed, which is
             * the row's point (4). `Orders` was a literal in `MerchantAnalyticsFigures`, where the
             * sales card could not read it -- so the same word named the same quantity, defined on
             * `/analytics` and undefined on the sales report, which is `ANA-007`(h).
             */
            'the Items ordered qualifier' =>
                'How many units were ordered, not how many were delivered or paid for.',
            'the Orders definition' =>
                'Orders placed in this period, whatever their payment status. It is not a money '
                . 'figure and does not exclude orders later cancelled or refunded.',

            /*
             * `D-L-CUR-1`, 2026-12-06. THE TWO DENOMINATION SENTENCES, AND THE FIRST OF THEM WAS
             * THE EXACT DEFECT THIS CENSUS EXISTS TO CATCH, SITTING OUTSIDE IT.
             *
             * `Amounts are counted in :code.` was written out as a literal in BOTH
             * `ReportCurrencyNarrowing::note()` and a private method on
             * `DimensionPeriodRevenue` -- named `denominationNote`, which NO LONGER EXISTS on that
             * class and is named here in prose rather than as a citation for that reason -- each
             * carrying a comment naming the other as the reason the two matched. Two hand-kept
             * copies of one sentence, which is the state the class docblock above describes as what
             * allowed the original divergence; nothing failed if one of them changed. Both call
             * sites now use `ReportFigureNote::denominationSentence()`, the dead private method is
             * deleted, and this entry is what stops the copy coming back.
             *
             * The second is the sentence that slice added for a store which configured no code. It
             * is here from the start rather than after a copy appears, and the prose in
             * `CustomerOrderValue` that quoted it was paraphrased in the same change: this census
             * reads raw bytes, so a DOCBLOCK about a single-homed sentence is a second home to it.
             */
            'the chosen-denomination sentence' =>
                'Amounts are counted in :code.',
            'the unset-store-currency sentence' =>
                'Your store currency is not set, so these amounts are counted in :code because '
                . 'that is what your orders recorded, not because it was chosen. Nothing is '
                . 'converted. You can set your store currency in Settings.',

            /*
             * `ANA-007`(f), 2026-12-06. THE FOUR DASHBOARD SENTENCES, ENROLLED FROM THE START.
             *
             * These are born single-homed and are listed here before any copy exists, which is the
             * lesson the two entries above record: the denomination sentence was enrolled only
             * AFTER it had been written out twice, and nothing failed in between. The transport is
             * `App\Support\Api\DashboardFigureNotes`, which calls them rather than restating
             * them — so a future handler that inlines one of these for a second endpoint fails
             * here instead of drifting.
             *
             * THE `order` KEY IS DELIBERATELY ABSENT from this list and from the sentences above:
             * it reuses the `Orders definition` already enrolled, because `ANA-007`(h) was exactly
             * the defect of that word being defined on one surface and undefined on another, and a
             * third definition for the app would reopen it one surface further out.
             */
            'the delivered-orders definition' =>
                'Orders marked delivered, counted whatever their payment status. It is a count of '
                . 'orders and not a money figure.',
            'the catalogue-products definition' =>
                'Every product row in your catalogue as it stands now, not a figure for a period. '
                . 'Variant rows are counted as well, so a product sold in several variants can '
                . 'count more than once.',
            'the daily-order-counts definition' =>
                'One count for each of the last seven days, dated by when the order was recorded '
                . 'rather than by the order date shown on it, and counting orders whatever their '
                . 'status or value.',
            'the daily-store-visits definition' =>
                'One count for each of the last fifteen days of visits recorded on your '
                . 'storefront. A visit is not a customer: the same person returning counts again, '
                . 'and the unique figure beside it counts distinct network addresses for that day, '
                . 'which is not the same as distinct people.',
        ];
    }

    /** Every first-party source file that could hold one, as real paths on disk. */
    private function searchedFiles(): array
    {
        $files = [];

        foreach (['app', 'resources/views'] as $root) {
            $rii = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(base_path($root))
            );

            foreach ($rii as $file) {
                if ($file->isDir()) {
                    continue;
                }

                if (! str_ends_with($file->getFilename(), '.php')) {
                    continue;
                }

                $files[] = str_replace(base_path() . '/', '', $file->getPathname());
            }
        }

        sort($files);

        return $files;
    }

    public function test_premise_the_census_really_reads_the_tree(): void
    {
        $files = $this->searchedFiles();

        $this->assertGreaterThan(500, count($files),
            'The census read only ' . count($files) . ' files. It is meant to walk app/ and '
            . 'resources/views/, so a number this small means the walk is broken and every '
            . 'assertion below would pass vacuously.');

        $this->assertContains(self::HOME, $files,
            'The census did not even reach ' . self::HOME . ', so it cannot be measuring anything.');
    }

    public function test_each_sentence_lives_in_exactly_one_first_party_file(): void
    {
        foreach ($this->sentences() as $what => $sentence) {
            $holders = [];

            foreach ($this->searchedFiles() as $relative) {
                if (str_contains((string) file_get_contents(base_path($relative)), $sentence)) {
                    $holders[] = $relative;
                }
            }

            $this->assertSame([self::HOME], $holders, sprintf(
                '%s is written out in %d first-party file(s): %s. It must appear only in %s, '
                . 'because duplication is what let two of the four report screens carry the '
                . 'precision caveat while the other two silently did not. Call '
                . 'ReportFigureNote instead of restating the sentence.',
                $what,
                count($holders),
                implode(', ', $holders) ?: '(none)',
                self::HOME
            ));
        }
    }

    /**
     * And the composition itself is not re-assembled anywhere: a caller that glued the definition
     * to `MetricCaveat::FLOAT_PRECISION` by hand would be a copy of `orderValueHint()`, which is
     * the same defect one level up.
     */
    public function test_no_other_file_re_assembles_the_definition_and_its_caveat(): void
    {
        foreach ($this->searchedFiles() as $relative) {
            if ($relative === self::HOME) {
                continue;
            }

            $source = (string) file_get_contents(base_path($relative));

            if (! str_contains($source, 'FLOAT_PRECISION')) {
                continue;
            }

            $this->assertStringNotContainsString('items ordered', $source, sprintf(
                '%s mentions FLOAT_PRECISION next to the Order value wording, so it is composing '
                . 'the hint by hand instead of calling ReportFigureNote::orderValueHint().',
                $relative
            ));
        }
    }

    /**
     * EVERY MONEY COMPOSITION CARRIES THE PRECISION CAVEAT, which nothing else asserts.
     *
     * The `<x-ss.stat>` census counts hints; it cannot see a caveat silently dropped from one. So
     * each `*Hint()` on this class is checked for the sentence, by name, from the vocabulary --
     * which also means adding a new money figure here without its caveat fails rather than ships.
     *
     * `moneyRowHint()` is deliberately excluded: it IS the plural caveat and carries no definition,
     * because no single definition covers a nine-column export row.
     */
    public function test_every_money_hint_carries_the_precision_caveat(): void
    {
        $caveat = MetricCaveat::message(MetricCaveat::FLOAT_PRECISION);

        $hints = [
            'orderValueHint' => ReportFigureNote::orderValueHint(),
            'grossOrderValueHint' => ReportFigureNote::grossOrderValueHint(),
            'shippingChargedHint' => ReportFigureNote::shippingChargedHint(),
            'couponValueAppliedHint' => ReportFigureNote::couponValueAppliedHint(),
            /* P05-15(4). ONE money column plus a COUNT, so it is singular: the count carries no
               precision claim, and the money figure beside it carries the same one its siblings do. */
            'productRowHint' => ReportFigureNote::productRowHint(),
        ];

        /*
         * THE PLURAL FAMILY IS EXCLUDED HERE AND ASSERTED SEPARATELY BELOW.
         *
         * `moneyRowHint` and `salesRowHint` serve the two sales reports, whose rows carry NINE
         * columns, six of them money -- so they carry `MONEY_FLOAT_PRECISION` ("these figures")
         * rather than `FLOAT_PRECISION` ("this figure"), and the singular sentence is not in them
         * by design. `moneyRowHint` was already excluded; P5-R7-B added `salesRowHint` and this
         * census caught it, which is the census working.
         *
         * EXCLUDING A HINT FROM THIS CASE NO LONGER MEANS IT GOES UNCHECKED, which it did before:
         * `moneyRowHint` was named here and asserted nowhere. Both are now held to the plural
         * caveat by `test_every_plural_money_hint_carries_the_plural_precision_caveat()`, so the
         * exclusion classifies a hint rather than exempting it.
         */
        $plural = self::PLURAL_FAMILY;

        /* P05-15(a): and the count-only family, which carries no precision caveat because it
           carries no money. Classified, not exempted -- see COUNTS_FAMILY's own case below. */
        $counts = self::COUNTS_FAMILY;

        $declared = array_filter(
            get_class_methods(ReportFigureNote::class),
            static fn (string $m): bool => str_ends_with($m, 'Hint')
                && ! in_array($m, $plural, true)
                && ! in_array($m, $counts, true)
        );

        sort($declared);
        $checked = array_keys($hints);
        sort($checked);

        $this->assertSame($declared, $checked, sprintf(
            'ReportFigureNote declares the money hint(s) %s but this test checks %s. A new money '
            . 'figure was added without being held to the caveat rule.',
            implode(', ', $declared),
            implode(', ', $checked)
        ));

        foreach ($hints as $name => $sentence) {
            $this->assertStringContainsString($caveat, $sentence, sprintf(
                'ReportFigureNote::%s() no longer carries the precision caveat. Every one of these '
                . 'figures is accumulated in PHP as += (float) off a FLOAT column, so the caveat is '
                . 'true of all of them, and the hint census counts hints rather than their content.',
                $name
            ));
        }
    }

    /**
     * `P05-15`(a) / `D-N38`. THE COUNT-ONLY HINT: WHAT IT COUNTS, AND NO PRECISION CLAIM.
     *
     * The customer export's five columns are counts, so this hint is excluded from both censuses
     * above -- and this case is what stops that exclusion from being an exemption, the same
     * argument that case's own docblock records for `moneyRowHint`.
     *
     * THE ABSENCES ARE ASSERTED, because an absence nothing asserts is an absence that drifts back:
     * a precision caveat here would state a limitation that does not apply, and the plural one
     * would imply money columns that are not there.
     *
     * The conditional omission line is asserted in BOTH directions. A hint that states "rows
     * excluded: 0" on a clean store reads as a defect report about nothing, and one that never
     * states it drops the only sentence saying the sign-ups figure is incomplete.
     */
    public function test_the_count_only_hint_carries_what_it_counts_and_no_precision_caveat(): void
    {
        $this->assertSame(['customerRowHint'], self::COUNTS_FAMILY,
            'the count-only family has changed; this case covers one member by name.');

        $clean = ReportFigureNote::customerRowHint(0);
        $withOmission = ReportFigureNote::customerRowHint(3);

        foreach ([MetricCaveat::FLOAT_PRECISION, MetricCaveat::MONEY_FLOAT_PRECISION] as $caveat) {
            $this->assertStringNotContainsString(MetricCaveat::message($caveat), $clean, sprintf(
                'ReportFigureNote::customerRowHint() carries %s although not one of the five '
                . 'columns it describes is money.',
                $caveat
            ));
        }

        foreach ([ReportFigureNote::ordersPlaced(), ReportFigureNote::guestFlagSplit(), ReportFigureNote::signUpsCounted()] as $sentence) {
            $this->assertStringContainsString($sentence, $clean,
                'customerRowHint() dropped a sentence its screen prints: ' . $sentence);
        }

        $this->assertStringNotContainsString('excluded', $clean,
            'with nothing omitted the hint still claimed rows were left out.');
        $this->assertStringContainsString(ReportFigureNote::undatedCustomersExcluded(3), $withOmission,
            'with three rows omitted the hint does not say so, which is the one sentence that '
            . 'tells a reader the sign-ups figure is incomplete.');
    }

    public function test_every_plural_money_hint_carries_the_plural_precision_caveat(): void
    {
        /*
         * P5-R7-B. The two sales exports write nine columns per period, six of them money, so
         * "this figure" cannot say which one it means -- which is the whole reason
         * `MONEY_FLOAT_PRECISION` exists beside `FLOAT_PRECISION`. These hints are excluded from
         * the singular census above; they are NOT excluded from having to carry a caveat, and
         * before this case they were: `moneyRowHint` was named in that exclusion and asserted
         * nowhere at all.
         *
         * `salesRowHint(null)` is the unavailable branch -- no ledger figure to state -- and it
         * must still carry the caveat, because the money columns are still floats whatever the
         * ledger could answer.
         */
        $caveat = MetricCaveat::message(MetricCaveat::MONEY_FLOAT_PRECISION);

        $hints = [
            'moneyRowHint' => ReportFigureNote::moneyRowHint(),
            'salesRowHint (no ledger figure)' => ReportFigureNote::salesRowHint(null),
            'salesRowHint (valueless tile)' => ReportFigureNote::salesRowHint(['value' => null]),
            'salesRowHint (with a figure)' => ReportFigureNote::salesRowHint(['value' => '40.00 EUR']),
        ];

        /*
         * THIS CASE CENSUSES ITSELF, the way the singular one does. A mutation that removed
         * `moneyRowHint` from the array above survived without this: the loop only checks what the
         * array holds, so dropping a hint from the array silently dropped it from the gate. Every
         * member of PLURAL_FAMILY must appear in a key here.
         */
        foreach (self::PLURAL_FAMILY as $method) {
            $covered = array_filter(
                array_keys($hints),
                static fn (string $k): bool => str_starts_with($k, $method)
            );

            $this->assertNotEmpty($covered, sprintf(
                'ReportFigureNote::%s() is excluded from the singular caveat census and is not '
                . 'exercised here either, so it is held to no caveat rule at all.',
                $method
            ));
        }

        foreach ($hints as $name => $sentence) {
            $this->assertStringContainsString($caveat, $sentence, sprintf(
                'ReportFigureNote::%s no longer carries the plural precision caveat. These rows are '
                . 'six money columns accumulated as += (float) off FLOAT columns, so it is true of '
                . 'every one of them and dropping it is the export defect in reverse.',
                $name
            ));
        }

        /* And the figure only appears when there IS one. */
        $this->assertStringNotContainsString('Payments received over', $hints['salesRowHint (no ledger figure)'],
            'the unavailable branch promises a collected figure it does not have');
        $this->assertStringNotContainsString('Payments received over', $hints['salesRowHint (valueless tile)'],
            'a tile whose value is null promised a collected figure it does not have');
        $this->assertStringContainsString('40.00 EUR', $hints['salesRowHint (with a figure)'],
            'the available branch dropped the figure it exists to carry');
    }

    /**
     * The two compositions are what the exports and the screens actually send, so their SHAPE is
     * pinned here too: definition first, then one space, then the caveat. A change of order or a
     * missing separator would run two sentences together in a CSV cell.
     *
     * `P05-05` [2026-12-06]: THE SHARED BASIS SENTENCE SITS BETWEEN THEM, and the ORDER is the
     * claim this case makes rather than a detail of it. `ReportFigureNote::cancellationsIncluded()`
     * is appended by `ReportFigureNote::figure()` to every money figure on these report surfaces,
     * so each hint now reads "<what this figure is> <what it does with a cancelled order> <how
     * precisely it is held>". That is definition, then basis, then caveat -- a reader meets what
     * the number means before what qualifies it, which is the ordering the sentence above already
     * asserts for the pair and the reason this case exists.
     */
    public function test_the_compositions_are_definition_then_caveat(): void
    {
        $this->assertSame(
            ReportFigureNote::orderValue()
                . ' ' . ReportFigureNote::cancellationsIncluded()
                . ' ' . MetricCaveat::message(MetricCaveat::FLOAT_PRECISION),
            ReportFigureNote::orderValueHint()
        );

        $this->assertSame(
            ReportFigureNote::grossOrderValue()
                . ' ' . ReportFigureNote::cancellationsIncluded()
                . ' ' . MetricCaveat::message(MetricCaveat::FLOAT_PRECISION),
            ReportFigureNote::grossOrderValueHint()
        );

        $this->assertSame(
            MetricCaveat::message(MetricCaveat::MONEY_FLOAT_PRECISION),
            ReportFigureNote::moneyRowHint(),
            'moneyRowHint() must be the plural statement alone: no single definition covers a '
            . 'nine-column row, and inventing one would be a monetary definition this code does '
            . 'not get to make.'
        );
    }
}
