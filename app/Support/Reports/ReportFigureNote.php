<?php

namespace App\Support\Reports;

use App\Support\Metrics\CaveatedFigure;
use App\Support\Metrics\MetricCaveat;

/**
 * ONE SENTENCE PER REPORT FIGURE, read by the screen AND by the export that screen downloads.
 * =================================================================================================
 *
 * P05-15 / ANA-007. The Phase 05 rule is that an export carries the same caveats as the screen it
 * came from, and that an export which drops one is a defect. That rule is unenforceable while the
 * sentence lives as a string literal in the Blade, because the export is built somewhere else --
 * in `ReportController`, from a different file -- and nothing makes the two agree.
 *
 * WHAT WAS ACTUALLY MEASURED before this class existed (2026-11-21):
 *
 *  - The "Order value" definition was duplicated as an identical literal in FOUR blades:
 *    `_sales_stats`, `order_product_chart`, `order_category_chart`, `order_brand_chart`.
 *  - Only TWO of those four carried the precision caveat beside it, although all four figures are
 *    built the same way, so two screens disclosed a limitation the other two hid.
 *  - NONE of the five CSV exports carried either sentence. A merchant who downloaded the file got
 *    a bare money column with no statement that it is not payments received and not profit --
 *    the single most important thing the D1/D2 labelling work exists to say.
 *
 * So the sentences move here, every caller reads them from here, and the export cannot disagree
 * with the screen because there is only one string.
 *
 * WHY THE CAVEAT IS `FLOAT_PRECISION` AND WHY NOTHING ELSE WAS ADDED. Measured in
 * `ReportController`: every money figure on these report screens is accumulated in PHP as
 * `+= (float) $order->...` (or `array_sum()` / `->sum()`) off `orders.final_price`,
 * `delivery_price` and `coupon_price`, which are FLOAT columns. That is exactly the condition
 * `MetricCaveat::FLOAT_PRECISION` describes, and it holds for all of them with no exceptions.
 *
 * It is also the ONLY caveat these figures get. `payment_status` appears ZERO times in the
 * controller's report handlers, so a sentence about payments collected, settlement or refunds
 * would be an invented inclusion rule rather than a measured one -- and inventing monetary
 * definitions is precisely what the owner's D1/D2 decisions reserve to the owner. The definitions
 * these figures DO have are the labels those decisions settled, and the exports carry those labels
 * as their column headers already.
 */
final class ReportFigureNote
{
    /**
     * GAP-152 / P05-04 — THE CAVEAT LIST THESE FIGURES CARRY, DECLARED ONCE.
     * =============================================================================================
     *
     * Before this, every one of the five composites below ended with its own
     * `MetricCaveat::message(MetricCaveat::FLOAT_PRECISION)`. That is five literals naming one
     * claim, which is the shape GAP-217's own next action warned about in terms -- "never a fresh
     * literal, since one literal duplicated across four blades is what let two of them diverge in
     * the first place". The sentences moved here and the CAVEAT did not: it was still composed per
     * method. Now the list is declared once and the words are DERIVED from it by
     * `CaveatedFigure`, whose `hint()` is computed from `caveats()`, so a caveat added here reaches
     * every screen and every export without a composite changing.
     *
     * WHY `FLOAT_PRECISION` AND NOTHING ELSE, unchanged and still measured: every money figure on
     * these report screens is accumulated in PHP as `+= (float) $order->...` off
     * `orders.final_price`, `delivery_price` and `coupon_price`. `payment_status` appears ZERO
     * times in the controller's report handlers, so a settlement caveat would be an invented
     * inclusion rule -- the owner's D1/D2 territory.
     *
     * @return list<string>
     */
    private static function moneyCaveats(): array
    {
        return [MetricCaveat::FLOAT_PRECISION];
    }

    /**
     * ONE MONEY FIGURE ON A REPORT SCREEN, as a carrier: its definition, and the caveats derived
     * from the one list above.
     *
     * THE PERIOD IS THE CALLER'S, AND AN EMPTY ONE IS NOT AN OVERSIGHT. The five `*Hint()`
     * composites are read as TEXT by surfaces that state the period themselves -- `<x-ss.stat>`
     * makes `period` a required prop, and the exports write a Period column of their own -- so a
     * carrier built only to be asked for `hint()` makes no period claim, and nothing renders one.
     * A caller with a real period (`_sales_stats` has `$periodLabel`) passes it and gets a carrier
     * `<x-ss.figure>` can render whole.
     */
    public static function figure(?string $value, string $period, string ...$meaning): CaveatedFigure
    {
        /*
         * `P05-05`. THE CANCELLATION BASIS IS APPENDED TO EVERY MONEY FIGURE ON THESE SCREENS, and
         * it is appended HERE rather than written into the four definitions for the reason this
         * class exists: one sentence, read by the screen and by the file the screen downloads.
         *
         * MEASURED 2026-12-06, comments stripped by PHP's own tokenizer: `delivered_status` occurs
         * THREE times in the whole of `ReportController`, all three inside
         * `showOrderStatusReport()`. So no money figure on any of these report surfaces carries the
         * `F257`/`J48` cancellation exclusion -- a cancelled order's `final_price` is in all of
         * them -- and only the `Orders` COUNT tile said so, through `ordersPlaced()`. That is the
         * same defect `ANA-007`(h) fixed for the count itself: the same basis declared on one tile
         * of a card and not on the one beside it.
         *
         * THE SUM IS NOT NARROWED, DELIBERATELY. `ordersPlaced()` already declares this report's
         * basis as what was ORDERED in the window; narrowing the money would make it disagree with
         * the count next to it on a card a merchant reconciles, which is the `GAP-223`(a) shape
         * introduced on purpose. The dashboard's `GrossMerchandiseValue(includeCancelled: false)`
         * is a different figure with its own stated basis, and these screens' own convention is to
         * state the basis rather than force one -- `Payments received` sits on the same card and
         * deliberately disagrees with its neighbours. `ReportMoneyDisclosesCancellationsTest`
         * asserts BOTH halves, so a later change that narrows the sum fails rather than passing.
         *
         * IT REACHES EVERY CALLER AND IS TRUE OF EVERY CALLER, checked rather than assumed: the
         * five composites below are read by `_sales_stats` (the two order-report charts), the
         * product, category and brand chart bodies, the three `sale_by_*` tables and two exports --
         * and `DimensionPeriodRevenue`, which those bodies compute through, carries no cancellation
         * predicate either. `TopSellersByRevenue` does NOT read these composites (it builds
         * `rowCaveat()` from its own four sentences) and must not: `J81` gave it the exclusion, so
         * this sentence would be false there.
         */
        $meaning[] = self::cancellationsIncluded();

        return CaveatedFigure::of($value, $period, self::moneyCaveats(), $meaning);
    }

    /**
     * WHAT THESE REPORTS DO WITH AN ORDER THAT WAS CANCELLED AFTER IT WAS PLACED.
     *
     * One sentence, one source. `ordersPlaced()` says the same thing about the count in its own
     * words and is NOT changed to read this one: that literal is an existing translated key, and
     * rewording it would move it in `en.json` and `ar.json` for no gain.
     */
    public static function cancellationsIncluded(): string
    {
        return __('Orders cancelled after they were placed are still counted here.');
    }

    /** The "Order value" figure, whole: value, period and the words derived from the caveat list. */
    public static function orderValueFigure(?string $value, string $period): CaveatedFigure
    {
        return self::figure($value, $period, self::orderValue());
    }

    public static function grossOrderValueFigure(?string $value, string $period): CaveatedFigure
    {
        return self::figure($value, $period, self::grossOrderValue());
    }

    public static function shippingChargedFigure(?string $value, string $period): CaveatedFigure
    {
        return self::figure($value, $period, self::shippingCharged());
    }

    public static function couponValueAppliedFigure(?string $value, string $period): CaveatedFigure
    {
        return self::figure($value, $period, self::couponValueApplied());
    }

    /**
     * THE NINE-COLUMN ROW'S DISCLOSURE: a set, not a figure, and `CaveatedFigure::forFigures()` is
     * the carrier shape for exactly that -- caveats qualifying SEVERAL figures, with no value of
     * its own, so `isSingleFigure()` is false and a tile component refuses it rather than printing
     * "Not available" where a number belongs.
     *
     * `MONEY_FLOAT_PRECISION` rather than `FLOAT_PRECISION`: the same measured claim, pluralised,
     * because "This figure" leaves the reader of a six-money-column row guessing which.
     *
     * @param  list<string>  $meaning
     * @param  array<string, string>  $statedAs
     */
    public static function moneyRowFigures(string $period = '', array $meaning = [], array $statedAs = [], array $extraCaveats = []): CaveatedFigure
    {
        return CaveatedFigure::forFigures(
            $period,
            array_merge([MetricCaveat::MONEY_FLOAT_PRECISION], $extraCaveats),
            $meaning,
            $statedAs,
        );
    }

    /**
     * What "Order value" is, and -- the load-bearing half -- what it is not.
     *
     * The literal is kept verbatim from the four blades it replaces so that `en.json` and
     * `ar.json` keep resolving it; it is an existing translated key, not a new one.
     */
    public static function orderValue(): string
    {
        return __('The total value of items ordered. This is not payments received, and not profit.');
    }

    /** The same for the gross figure, whose settled label already says it includes shipping and tax. */
    public static function grossOrderValue(): string
    {
        return __('The full amount the orders came to: after coupons, and including shipping and tax. This is what customers were asked to pay, not what they paid, and not profit.');
    }

    /**
     * The screen hint, and the export cell, for a surface showing ONE money figure: the definition
     * and the one caveat that applies to it, in that order, separated by a single space.
     *
     * `order_category_chart` and `order_brand_chart` built exactly this string inline before this
     * class existed, so for those two the change is a refactor with no visible difference. For
     * `order_product_chart` and `_sales_stats` it adds the caveat they were missing.
     */
    public static function orderValueHint(): string
    {
        return self::orderValueFigure(null, '')->hint();
    }

    /** The same composition for the gross figure. */
    public static function grossOrderValueHint(): string
    {
        return self::grossOrderValueFigure(null, '')->hint();
    }

    /**
     * `D-L-CUR-1` / `ANA-007` — WHAT A STORE IS TOLD WHEN IT HAS SET NO REPORTING CURRENCY.
     *
     * THE SENTENCE THAT WAS MISSING, NOT A SECOND VERSION OF ONE THAT EXISTED.
     * *"Amounts are counted in :code."* is a claim about what the merchant CHOSE, and both
     * disclosure classes withhold it for an unconfigured store -- correctly, and
     * `ProductReportCurrencyTest::test_an_unconfigured_store_is_not_told_a_default_code_is_its_currency`
     * has pinned that since `P5-R7-A`. **Withholding that claim is not the same as saying nothing,
     * and saying nothing is what the code did.** The figures ARE denominated for such a store --
     * in `OrderCurrencyStamp::DEFAULT_CODE` for {@see \App\Support\Reports\ReportCurrencyNarrowing},
     * and in the BUSIEST RECORDED code for {@see \App\Support\Reports\DimensionPeriodRevenue} --
     * so the merchant read a labelled total with no statement of its denomination and no hint that
     * the label was inferred. Silence renders identically to *"there is nothing to disclose"*, and
     * those mean opposite things: the same confusion `D-L-AOV-2` resolved for an absent average,
     * one layer down on the currency itself.
     *
     * IT LIVES HERE SO THE TWO CLASSES CANNOT DRIFT. They already phrase the configured case from
     * one key for exactly that reason; a second copy of this sentence would be the duplicated-
     * figure hazard applied to prose, and the two surfaces would come to say different things about
     * the same store.
     *
     * FOUR CLAUSES, AND EACH IS LOAD-BEARING:
     *   the currency is NOT SET -- the fact, first, because it is the one the merchant can fix;
     *   the amounts ARE in `:code` -- so the number is not left unexplained;
     *   *because that is what your orders recorded, not because it was chosen* -- the denial that
     *       makes this sentence legal where the configured one is not;
     *   *Nothing is converted* -- the same promise the other sentences make, which a merchant
     *       reading an inferred code will otherwise reasonably doubt;
     * and then where the setting is, NAMED IN WORDS AND NOT LINKED, because this string reaches CSV
     * export cells and an `<a href>` in one puts markup in a spreadsheet. The screens carry the
     * anchor beside it.
     *
     * NO NEW SETTING IS IMPLIED. `OrderCurrencyStamp::configuredCodeFor()` already reads the
     * merchant's own `defult_currancy` / `currency` rows and `setting/currency_setting.blade.php`
     * is a working form for them, so the readers were right about where to look and wrong only
     * about what to say when they found nothing.
     */
    public static function storeCurrencyNotSet(string $inferredCode): string
    {
        return __('Your store currency is not set, so these amounts are counted in :code because that is what your orders recorded, not because it was chosen. Nothing is converted. You can set your store currency in Settings.', [
            'code' => $inferredCode,
        ]);
    }

    /**
     * `D-L-CUR-1` — THE ONE PLACE THAT DECIDES WHICH DENOMINATION SENTENCE A STORE IS OWED, and
     * the only place either of the two is written out.
     *
     * THERE ARE THREE ANSWERS, NOT TWO, and the third is why this method exists rather than a
     * ternary at each call site: a store that CHOSE its code is told so; a store that chose none is
     * told the code came from its own orders ({@see self::storeCurrencyNotSet()}); and a principal
     * for whom NO store resolved is told nothing, because "your store currency is not set" is a
     * claim about a store and there is none to make it about. `$storeKnown` carries that third
     * answer, and inverting `$configured` alone collapses it into the second — which would tell a
     * storeless principal its non-existent store needs configuring.
     *
     * WHY IT IS CENTRAL RATHER THAN REPEATED. This branch stood in THREE places —
     * `ReportCurrencyNarrowing::note()` and both of `DimensionPeriodRevenue`'s caveat builders —
     * and the configured sentence's key was written out in TWO of them, with a comment in each
     * pointing at the other as the reason they matched. Two copies that agree by hand are the
     * duplicated-figure hazard applied to prose: nothing failed if one changed. They now call this,
     * so the decision has one home and `ReportFigureNoteIsTheOnlySourceTest` can hold the sentence
     * to it — which it now does, that census having been blind to this key until this slice.
     *
     * An empty `$code` returns `''`: a sentence naming no currency states nothing and would print
     * a bare "Amounts are counted in ." on a screen.
     */
    public static function denominationSentence(string $code, bool $configured, bool $storeKnown): string
    {
        if ($code === '') {
            return '';
        }

        if ($configured) {
            return __('Amounts are counted in :code.', ['code' => $code]);
        }

        return $storeKnown ? self::storeCurrencyNotSet($code) : '';
    }

    /**
     * `D-L-CUR-1` — THE SAME SENTENCE ON THE REPLAYED SESSION A REPORT EXPORT ANSWERS FROM.
     *
     * WHY THE EXPORTS NEEDED THIS AND IT IS NOT A SECOND DECISION. `ReportController`'s five
     * report exports answer from `Session::get('<report>_report')`, the payload the screen handler
     * stored; the screen puts `figureCurrency` and `figureCurrencyIsConfigured` in it precisely so
     * the file can state what the screen stated without re-deriving it. Re-deriving would be the
     * worse bug rather than mere duplication: `DimensionPeriodRevenue` denominates an unconfigured
     * store in its BUSIEST RECORDED code while `ReportCurrencyNarrowing` falls back to
     * `OrderCurrencyStamp::DEFAULT_CODE`, so a fresh computation in the export could legitimately
     * name a DIFFERENT code than the screen the merchant is looking at. Two codes for one set of
     * figures is worse than silence. These are the screen's own two values, so they cannot differ.
     *
     * MEASURED, AND IT IS WHAT MADE THE DEFECT VISIBLE: the per-row caveat each CSV writes
     * (`figureCaveats[name]`, else this note) already carried the sentence, because the screen
     * composed it. The SHARED fallback did not — so the file a merchant downloads without having
     * run the chart first stated the definition and the precision caveat and said nothing about
     * denomination. `ReportExportsCarryTheScreensCaveatTest::test_every_sentence_the_screen_renders_is_in_the_file`
     * is what said so, in the direction that file was rewritten to protect.
     *
     * `$storeKnown` IS TRUE HERE, NOT GUESSED: the payload exists only because a screen request
     * resolved a store and stored it. An ABSENT payload yields an empty `figureCurrency`, so the
     * note is returned untouched and an export driven with no session reads exactly as before —
     * which is what keeps the identity assertion in that same file green.
     *
     * @param  array<string, mixed>  $payload  the replayed `Session` payload, as the handler read it
     */
    public static function withDenomination(string $note, array $payload): string
    {
        $sentence = self::denominationSentence(
            (string) ($payload['figureCurrency'] ?? ''),
            (bool) ($payload['figureCurrencyIsConfigured'] ?? true),
            true
        );

        return $sentence === '' ? $note : trim($note . ' ' . $sentence);
    }

    /**
     * P05-15(4). THE PRODUCT REPORT'S OWN CELL: its ONE money figure's definition and caveat, PLUS
     * the units qualifier its screen prints beside them.
     *
     * The product file writes `NetSaleTotal` and `PurchasedItemTotal` -- one money column and one
     * COUNT -- and its screen carries a hint on each. It was sending `orderValueHint()`, which
     * covers only the money one, so the count's qualifier was dropped: measured as point (4) of
     * the row, "the product file has no *units ordered, not delivered or paid for*".
     *
     * NOT FOLDED INTO `orderValueHint()`, deliberately. The category and brand screens have no
     * units tile, so adding the qualifier there would make those two files state a sentence their
     * screens do not show -- the other direction of the same rule, which
     * `ReportExportsCarryTheScreensCaveatTest` also asserts. A third composition is the honest
     * answer; three callers, one source each.
     *
     * STILL THE SINGULAR PRECISION SENTENCE, because there is still only ONE money column: the
     * count is not money and carries no precision claim.
     */
    public static function productRowHint(): string
    {
        return self::figure(null, '', self::orderValue(), self::itemsOrdered())->hint();
    }

    /**
     * `P05-15`(a) / `D-N38`, DECIDED 2026-12-06: THE CUSTOMER FILE'S COUNT QUALIFIERS TRAVEL WITH IT.
     * =============================================================================================
     *
     * `D-N38` asked whether a qualifier on a COUNT is a caveat that an export must carry. **Taken as
     * (a) -- yes, every qualifying sentence on a screen travels with its figure** -- by the
     * engineering lane under Phase-wide autonomous decision authority, which is this register row's
     * own engineering recommendation and its stated reason: *a count read apart from what it counts
     * misleads as easily as a sum does, and the mechanism that carries one sentence carries
     * another*. The customer file was the last export carrying none; the mechanism it needed is the
     * one the other five already use.
     *
     * NO MONEY, SO NO PRECISION CAVEAT -- and that absence is the point rather than an omission.
     * `ReportController::export()` writes `monthList`, `userTotal`, `guest`, `registerTotal` and
     * `newguestTotal`: five columns, every one a COUNT off `orders.is_guest` or a customer
     * registration date. There is no float to be imprecise, so this composition attaches no
     * caveat at all and `ReportExportsCarryTheScreensCaveatTest` asserts the plural money statement
     * is ABSENT from it. What it carries is the three sentences the screen's own tiles carry.
     *
     * NO LABEL PREFIX, unlike `salesCardDefinitions()`, and the reason is measurable rather than
     * stylistic: each of these sentences NAMES ITS OWN SUBJECT (*"Orders placed in this period…"*,
     * *"Split by the flag the order carries from checkout…"*, *"Counts customer accounts whose
     * registration date…"*), so a prefix would add nothing a reader needs -- and it would break the
     * set equality `ReportExportsCarryTheScreensCaveatTest` asserts between the screen's sentences
     * and the file's, because the screen renders them bare. The column HEADERS carry the labels,
     * which is the same division the nine-column sales row uses.
     *
     * THE UNDATED LINE IS CONDITIONAL IN BOTH PLACES OR IN NEITHER. `chart_data.blade.php` appends
     * `undatedCustomersExcluded()` only when the count is above zero, for the house reason that an
     * "excluded: 0" reads as a defect report about nothing. The file must make the same choice with
     * the same number, so the count is carried in the session the screen writes and read back here
     * -- not recomputed, which would be a second expression for one figure.
     */
    public static function customerCountFigures(int $undatedCustomerTotal = 0): CaveatedFigure
    {
        $meaning = [self::ordersPlaced(), self::guestFlagSplit(), self::signUpsCounted()];

        if ($undatedCustomerTotal > 0) {
            $meaning[] = self::undatedCustomersExcluded($undatedCustomerTotal);
        }

        return CaveatedFigure::forFigures('', [], $meaning);
    }

    /** The customer export's cell: the same sentences its screen prints, in the screen's order. */
    public static function customerRowHint(int $undatedCustomerTotal = 0): string
    {
        return self::customerCountFigures($undatedCustomerTotal)->hint();
    }

    /**
     * What "Shipping charged" is. GAP-217.
     *
     * Measured: `$TotalShippingCharge += (float) $order->delivery_price` over the orders in the
     * window (ReportController :585, :653, and via `->sum()` at :748). No payment-status
     * predicate, so it is what customers were ASKED for delivery, not what was collected.
     *
     * The second sentence is conditional because the arithmetic is: `SalesSummaryLabelTruthTest`
     * verified that `orders.final_price` includes shipping ONLY when the plan charges it
     * (`$delivery_price` is initialised to 0 and computed only when `shipping_method == 'on'`), so
     * claiming it is always part of the gross figure would be false for a plan that does not.
     */
    public static function shippingCharged(): string
    {
        return __('What customers were charged for delivery on these orders, whatever their payment status. Where the plan charges shipping, it is already part of order value including shipping and tax.');
    }

    /** The same composition for shipping: its definition and the one caveat that applies. */
    public static function shippingChargedHint(): string
    {
        return self::shippingChargedFigure(null, '')->hint();
    }

    /**
     * The coupon tile's EXISTING definition, kept verbatim so `en.json` and `ar.json` keep
     * resolving it, plus the caveat it was missing.
     *
     * This one already said what it is -- it is the only money tile on that card that did and
     * still had no precision statement -- which is why GAP-217 had to be corrected the same day it
     * was written: the row claimed both tiles carried nothing.
     */
    public static function couponValueAppliedHint(): string
    {
        return self::couponValueAppliedFigure(null, '')->hint();
    }

    /**
     * `P04-P2-03` / `P4-F120`. WHAT THE COUPON TILE'S FIGURE MEANS, RE-STATED WHEN THE FIGURE MOVED.
     *
     * OWNER RULING: *"Actual server-calculated monetary discounts are authoritative across orders,
     * reports and customer-facing surfaces."* The tile summed `orders.coupon_price` until that
     * ruling, and `P4-F120` measured that column to be the LINE-LEVEL COMPONENT of the recorded
     * total rather than the discount given -- so on an order whose discount spans more than one
     * line the tile printed a fraction of what the customer saved. It now sums the authoritative
     * applied discount, the same basis `/analytics`' *Coupon discounts given* reports
     * ({@see \App\Support\Reports\AppliedCouponDiscountPerOrder}).
     *
     * SO THE SENTENCE HAD TO MOVE WITH IT, and that is the whole reason this is not still the old
     * literal. The previous wording -- *"The amount discounted by coupons, already deducted from
     * order value"* -- was TRUE of the applied total and FALSE of the component it actually sat
     * beside, which is what made the divergence a defect rather than two figures with two names.
     * Keeping it unchanged now would be true but silent: every other money tile on this card is
     * accumulated straight off `orders`, and a merchant reconciling them needs to know this one is
     * read from the redemption the server recorded.
     *
     * `already deducted from order value` IS KEPT, AND IS STILL TRUE OF THE NEW FIGURE. The WHOLE
     * applied discount is reflected in `final_price` -- 245.00 charged without the coupon, 223.00
     * with it, on {@see \App\Support\Commerce\AppliedCouponDiscount}'s measured fixture -- which is
     * exactly what the gross tile beside it means by *"after coupons"*.
     * `SalesSummaryLabelTruthTest::test_the_card_does_not_contradict_itself_about_the_coupon()`
     * holds the card to agreeing with itself on that pair, so dropping the clause would redden it.
     *
     * A NEW TRANSLATION KEY, DELIBERATELY, and both catalogues carry it. The old literal is an
     * existing key in `en.json` and `ar.json`; rewording in place would have left the Arabic
     * describing the OLD basis while the English described the new one, which is the quietest way
     * for a bilingual surface to state two different things about one number.
     */
    public static function couponValueApplied(): string
    {
        return __('The money coupons actually took off these orders, as the server calculated it for each order, not the configured coupon rate. It is already deducted from order value.');
    }

    /**
     * ANA-007(h) / P05-15(4). WHAT THE `Items ordered` COUNT IS, moved here from a literal in
     * `reports/_sales_stats.blade.php`.
     *
     * It is a COUNT, so no money caveat applies to it -- and the row's point (4) is that the
     * product file "has no *units ordered, not delivered or paid for*", i.e. a qualifier on a count
     * is dropped by an export just as a money caveat is. Whether a count qualifier is a "caveat"
     * under the requirement is `D-N38` and the owner's; carrying the sentence the screen already
     * prints needs no ruling, and dropping it needs one.
     *
     * The literal is kept verbatim from the blade it replaces so `en.json` and `ar.json` keep
     * resolving it; it is an existing translated key, not a new one.
     */
    public static function itemsOrdered(): string
    {
        return __('How many units were ordered, not how many were delivered or paid for.');
    }

    /**
     * ANA-007(h). WHAT THE `Orders` COUNT IS -- the tile on the sales card that had no definition
     * while the identically named `/analytics` tile did.
     *
     * ONE SOURCE FOR THE TWO SCREENS, which is the whole reason this lives here rather than being
     * written out a second time: `MerchantAnalyticsFigures` built this exact sentence inline for
     * its own `Orders` tile, and a second literal is the shape that let two of four report blades
     * carry the precision caveat while the other two silently did not. Both now read it from here,
     * and `ReportFigureNoteIsTheOnlySourceTest` refuses a third copy.
     *
     * The literal is unchanged, so no translation moves and no figure changes.
     */
    public static function ordersPlaced(): string
    {
        return __('Orders placed in this period, whatever their payment status. It is not a money figure and does not exclude orders later cancelled or refunded.');
    }

    /**
     * `ANA-007`(f) — THE FOUR DASHBOARD SENTENCES THE ADMIN APP HAD NO FIELD FOR.
     * =============================================================================================
     *
     * Clause (f) measured it: *"POST api/admin/dashboard returns products, sales, order, product,
     * recent_order, coupons, orderchart, visitorchart as bare values with no caveat field, no
     * period label and no omission field."* The transport is
     * {@see \App\Support\Api\DashboardFigureNotes}; these are the sentences, here rather than
     * there because `ReportFigureNoteIsTheOnlySourceTest` is what stops a definition being written
     * out twice and drifting — the defect that let two of four report screens carry a caveat while
     * the other two silently did not.
     *
     * THE `order` KEY HAS NO SENTENCE OF ITS OWN: it reuses {@see self::ordersPlaced()}, deliberately.
     * It is the same quantity the web sales card and `/analytics` both label `Orders`, and
     * `ANA-007`(h) was precisely the defect of that word being defined on one screen and undefined
     * on the other. A third definition for the app would reopen it one surface further out. Its
     * *"in this period"* resolves against the `period` field beside it, which says `all time`.
     *
     * EVERY SENTENCE BELOW WAS MEASURED OFF THE HANDLER, not inferred from the key's name, because
     * a confidently wrong definition beside a figure is worse than no definition — which is the
     * whole of `ANA-007`. Two of the four say something a reader of the key name would get wrong:
     * the product count includes variant rows while the `product` LIST beside it filters them out
     * (`variant_product = 0`), and both charts are dated by `created_at` and not by `order_date`.
     */
    public static function deliveredOrdersCounted(): string
    {
        return __('Orders marked delivered, counted whatever their payment status. It is a count of orders and not a money figure.');
    }

    /** `ANA-007`(f). Measured: `Product::where(store_id)->count()`, with no `variant_product` predicate. */
    public static function catalogueProductsCounted(): string
    {
        return __('Every product row in your catalogue as it stands now, not a figure for a period. Variant rows are counted as well, so a product sold in several variants can count more than once.');
    }

    /** `ANA-007`(f). Measured: seven `whereDate(created_at)` counts over `orders`. */
    public static function dailyOrderCountsCounted(): string
    {
        return __('One count for each of the last seven days, dated by when the order was recorded rather than by the order date shown on it, and counting orders whatever their status or value.');
    }

    /** `ANA-007`(f). Measured: fifteen `whereDate(created_at)` counts over `shetabit_visits`. */
    public static function dailyStoreVisitsCounted(): string
    {
        return __('One count for each of the last fifteen days of visits recorded on your storefront. A visit is not a customer: the same person returning counts again, and the unique figure beside it counts distinct network addresses for that day, which is not the same as distinct people.');
    }

    /**
     * ANA-007(g). WHAT `From registered customers` / `From guests` REALLY SPLIT ON.
     * =============================================================================================
     *
     * The customer report's two middle tiles are `Order::where('is_guest', 0|1)`, and the labels
     * invite the reading that one means "a customer we know" and the other "a stranger". MEASURED
     * against every first-party writer of that column, and it does not:
     *
     *   `PaymentService` (the storefront checkout) sets `is_guest = 1` unless
     *     `auth('customers')->check()` -- AND keeps `$request->customer_id` on that branch, the id
     *     of the Customer the handler found or created from the billing info. So a `1` can name a
     *     real account.
     *   `OrderController::store` (a merchant typing an order in the admin) writes
     *     `'is_guest' => 0` UNCONDITIONALLY, whatever `customer_id` was posted.
     *   `Api\DashboardController::createOrderViaApi` (the same thing from the Flutter admin app)
     *     writes `'is_guest' => 0` unconditionally too.
     *   `OrderReplacement` copies the original order's flag.
     *
     * So `From registered customers` includes every merchant-recorded order on both surfaces, and
     * `From guests` can include an order attached to an account. The figures are NOT changed -- the
     * basis is stated, which is this requirement -- and `P05-12` records the same column failing
     * the same way for retention, where an `is_guest` predicate silently dropped identified repeat
     * buyers and a mutation caught it.
     */
    public static function guestFlagSplit(): string
    {
        return __('Split by the flag the order carries from checkout, not by whether a customer account exists: a guest order can still name an account, and an order a merchant records in the admin or the app is always counted as from a registered customer.');
    }

    /**
     * ANA-007(g). WHAT `New customer sign-ups` COUNTS -- and the rows it does not.
     * =============================================================================================
     *
     * THIS IS THE TILE THE CLAUSE MEANS BY "one silently omits rows". Every arm of
     * `ReportController::reports_chart` builds it as
     * `Customer::where('regiester_date', '!=', NULL)->where...`, and Laravel turns
     * `where($column, '!=', null)` into `whereNotNull`, so a customer whose `regiester_date` is
     * NULL -- the column is `$table->date('regiester_date')->nullable()`, so that is an ordinary
     * value and not a broken row -- is excluded from the figure with nothing saying so.
     *
     * THE CLAUSE'S OWN REMEDY WOULD HAVE MADE IT WORSE, and that is why this sentence is the
     * tile's own rather than the chart's. (g) says to reuse "the sentences the sibling charts
     * already carry". The `New sign-ups` chart's note is *"Counts accounts registered, and guests
     * seen for the first time, in the period"* because that chart draws TWO series -- the excluded
     * undated customers are its second one. Lending that sentence to this tile would state that the
     * figure includes exactly the rows it drops.
     */
    public static function signUpsCounted(): string
    {
        return __('Counts customer accounts whose registration date falls in this period. A customer with no recorded registration date is not counted here.');
    }

    /**
     * ANA-007(g). HOW MANY ROWS THE SIGN-UPS TILE LEFT OUT, said in the shape this product already
     * uses for an omission -- `MerchantAnalyticsFigures`' *"Orders with no customer account,
     * excluded: :count."* -- so a merchant meets one phrasing for one kind of statement.
     *
     * THE CALLER MUST ONLY ASK WHEN THERE IS SOMETHING TO SAY. The guarded shape is the house one:
     * every omission line in `MerchantAnalyticsFigures` sits behind `if ((int) $n > 0)`, because an
     * "excluded: 0" on a clean store reads as a defect report about nothing.
     *
     * NO BIDI ISOLATE, deliberately and consistently with this surface. The three `ltr()` helpers
     * in `app/Support/Metrics/` are private to their classes, and every number already on the
     * customer report and the sales card is a bare `number_format()`. Wrapping this one would
     * isolate a single sentence's number on a screen whose tile VALUES are not isolated, which is
     * a surface-wide decision and not a one-sentence one.
     */
    public static function undatedCustomersExcluded(int $count): string
    {
        return __('Customers with no recorded registration date, excluded: :count.', [
            'count' => number_format($count),
        ]);
    }

    /**
     * P05-15 (1) AND (4) — WHAT EACH COLUMN OF THE SALES ROW IS, LABELLED.
     * =============================================================================================
     *
     * MEASURED, and this is the defect the row records: the two sales files carried the plural
     * precision sentence and nothing else, while the screen printed six disclosures. "The
     * nine-column export note is the plural precision sentence and nothing else; the screen says
     * *this is not payments received, and not profit* and five more."
     *
     * EACH DEFINITION IS PREFIXED WITH ITS FIGURE'S OWN LABEL, and that is forced by the shape of
     * the row rather than chosen for tidiness. `FLOAT_PRECISION` says "This figure", which is why
     * `MONEY_FLOAT_PRECISION` exists for a six-money-column row -- and an UNLABELLED
     * "The total value of items ordered…" has the same problem one level up: the reader of a
     * nine-column row cannot tell which column it describes. The labels are the same keys the
     * column headers already use, so nothing new is translated.
     *
     * WHY NOT A COLUMN PER DEFINITION: the same reason `salesRowHint()` keeps the collected figure
     * out of one. Every other column in these files is PER PERIOD; a definition is a property of
     * the column, not of the row, so repeating it on every period row invites it to be read as that
     * row's value. A sentence can say which figure it is about; a cell in a repeated row cannot.
     *
     * THE `Orders` AND `Items ordered` COUNTS ARE IN HERE TOO. They are counts, so no money caveat
     * applies -- but point (4) of the row is precisely that count QUALIFIERS are dropped by the
     * exports, and the screen prints both. Including them makes the file say what the screen says,
     * which is the requirement; whether a count qualifier is a "caveat" is `D-N38` and is not
     * settled here.
     *
     * @return list<string>
     */
    public static function salesCardDefinitions(): array
    {
        return [
            __('Order value, including shipping and tax') . ': ' . self::grossOrderValue(),
            __('Order value') . ': ' . self::orderValue(),
            __('Orders') . ': ' . self::ordersPlaced(),
            __('Items ordered') . ': ' . self::itemsOrdered(),
            __('Shipping charged') . ': ' . self::shippingCharged(),
            __('Coupon value applied') . ': ' . self::couponValueApplied(),
            /* `P05-05`. The basis every money column in these two files shares, stated once for the
               row rather than prefixed onto each of the six -- see `figure()` for why the sum is
               not narrowed. Unlabelled on purpose: it is true of all six, so a label would invite
               the reader to think it is true of one. */
            self::cancellationsIncluded(),
        ];
    }

    /**
     * The export cell for a row carrying SEVERAL money columns, where "This figure" cannot say
     * which one it means.
     *
     * `order_report` and `bar_chart_order_report` write nine columns per period, SIX of them money.
     * Those files' column headers already carry the settled label of each figure, so what the
     * caveat column adds is the precision statement -- in the plural, which is the whole reason
     * `MONEY_FLOAT_PRECISION` exists beside `FLOAT_PRECISION`. No definition is repeated here,
     * because no single definition covers a nine-column row.
     */
    public static function moneyRowHint(): string
    {
        return self::moneyRowFigures('')->hint();
    }

    /**
     * The export cell for the two sales reports: the precision caveat PLUS the screen's own
     * ledger-sourced collected-payments figure.
     *
     * P5-R7-B. `_sales_stats.blade.php` has shown a "Payments received" tile since ANA-005, and
     * the file those screens download carried nothing about it -- the chart handlers passed the
     * tile to the view and never into the session the export replays. So the page said what
     * customers paid and the spreadsheet said only what they were asked to pay, which is the
     * largest caveat an export of these reports can drop.
     *
     * IT GOES IN THE DISCLOSURE COLUMN, NOT A NEW ONE, and that is a correctness decision rather
     * than a convenience. Every other column in these files is PER PERIOD; the collected figure
     * is ONE total for the whole window. An eleventh column would repeat that window total on
     * every period row, and a reader sorting or filtering the file would take it for that row's
     * collected amount -- inviting exactly the misreading this work exists to prevent. A sentence
     * can say "over this report's period" and a column header cannot.
     *
     * COMPOSED SERVER-SIDE from the tile the screen rendered, so the file is in the request's
     * locale and cannot drift from the page. `$tile['value']` is already a formatted money string
     * carrying its own currency; it is not re-formatted here and no arithmetic is done on it.
     *
     * GAP-152 / P05-04 — AND THE LEDGER FIGURE'S OWN CAVEATS, WHICH THIS CELL USED TO DROP.
     *
     * MEASURED FROM SOURCE before this change: the cell was `moneyRowHint() . ' ' . <the value>`.
     * It read `$tile['value']` and nothing else -- not `$tile['hint']`, not `$tile['caveats']` --
     * so the file carried the ledger NUMBER with none of the disclosures the screen prints beside
     * the same number: the orders with no financial record, the amount assumed into the store
     * currency, the two-currency refusal. Phase 05's rule is that an export which drops a caveat is
     * a defect, and `ReportController::salesCollectionTile()` had already flattened a
     * `CaveatedFigure` with `->toArray()`, whose wire form carries `caveats` for precisely this
     * reason ("so a gate can assert the mechanism GENERICALLY" -- `CaveatedFigure::toArray()`).
     * The list was in this method's hand and it composed a sentence instead of deriving one.
     *
     * THE TILE'S CAVEATS ARE ANSWERED BY THE TILE'S OWN HINT, which is `FinanceLedgerFigures`'
     * pattern rather than a shortcut: that hint is itself DERIVED from the same caveat list and
     * already holds one sentence per caveat, several of them quantified in ways the vocabulary's
     * generic sentence cannot be ("At least 3 paid orders have no product cost on record"). So
     * declaring it as the answer to each of the tile's caveats records where they are discharged,
     * `hint()` collapses the duplicate, and the reader sees the screen's own words once. The
     * generic sentence would be a second, weaker wording of the same facts.
     *
     * A TILE WITH NO `caveats` KEY IS NOT AN ERROR. A session saved before GAP-152, and every
     * fixture written against the old shape, holds `value`/`period`/`hint` only; the cell then says
     * what it said before plus whatever hint it was given, and nothing throws.
     *
     * @param array{value: ?string, period?: string, hint?: string, caveats?: list<string>}|\App\Support\Metrics\CaveatedFigure|null $tile
     */
    public static function salesRowHint($tile): string
    {
        return self::salesRowFigures($tile)->hint();
    }

    /**
     * The same disclosure as a carrier, so a caller or a gate can read the caveat KEYS the cell's
     * words came from rather than matching sentences.
     *
     * @param array{value: ?string, period?: string, hint?: string, caveats?: list<string>}|\App\Support\Metrics\CaveatedFigure|null $tile
     */
    public static function salesRowFigures($tile = null): CaveatedFigure
    {
        /* NULL IS "the question cannot be asked" -- no store chosen, or a window the report
           cannot express -- and a null `value` is the same thing one level in. Neither is zero,
           so neither gets a figure: the file simply says what it said before. */
        if ($tile === null || ($tile['value'] ?? null) === null) {
            /*
             * P05-15(1). THE DEFINITIONS DO NOT DEPEND ON THE LEDGER and this branch used to drop
             * them with the tile. A null is "the question cannot be asked" -- no store chosen, or a
             * window the report cannot express -- and it says nothing about what the six money
             * columns beside it are. The screen prints those five definitions whether or not the
             * ledger answered, so the file must too.
             */
            return self::moneyRowFigures('', self::salesCardDefinitions());
        }

        $meaning = array_merge(self::salesCardDefinitions(), [__('Payments received over this report\'s period, from the payment ledger: :value. This is one total for the whole period, not a figure for each row.', [
            'value' => (string) $tile['value'],
        ])]);

        $tileHint = trim((string) ($tile['hint'] ?? ''));
        $tileCaveats = [];
        $statedAs = [];

        foreach ((array) ($tile['caveats'] ?? []) as $caveat) {
            $caveat = (string) $caveat;

            /* AN UNKNOWN KEY IS SKIPPED RATHER THAN PASSED ON. `CaveatedFigure` throws on one, and
               this list can come out of a SESSION written by an earlier revision of the product --
               a stale key would turn a merchant's download into an HTTP 500. */
            if (! MetricCaveat::exists($caveat)) {
                continue;
            }

            $tileCaveats[] = $caveat;

            /*
             * THE ROW'S OWN CAVEAT KEEPS ITS OWN SENTENCE. If a future ledger metric ever attaches
             * `MONEY_FLOAT_PRECISION` too, `array_unique` in the carrier would collapse the two
             * keys into one and this declaration would REPLACE the plural precision statement with
             * the tile's hint -- silently deleting from the file the one sentence GAP-217 added to
             * it. Not live today (`CollectedCustomerPayments` attaches no caveat of its own and the
             * tile's come from `MetricResult::make()` and `assumingUnknownCurrencyIs()`), which is
             * exactly why it is guarded now rather than after.
             */
            if ($tileHint !== '' && $caveat !== MetricCaveat::MONEY_FLOAT_PRECISION) {
                $statedAs[$caveat] = $tileHint;
            }
        }

        if ($tileHint !== '') {
            $meaning[] = $tileHint;
        }

        return self::moneyRowFigures('', $meaning, $statedAs, $tileCaveats);
    }
}
