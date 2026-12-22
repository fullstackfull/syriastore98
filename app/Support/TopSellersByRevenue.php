<?php

namespace App\Support;

use App\Support\Money\CurrencySymbol;
use App\Support\Money\OrderCurrencyStamp;
use App\Support\Metrics\MoneyText;
use App\Support\Reports\ReportFigureNote;
use Illuminate\Support\Facades\DB;

/**
 * F242 — "TOP CATEGORY / TOP BRAND BY SALES", COMPUTED FROM THE REAL PER-LINE VALUES.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT WAS WRONG, and it was wrong in two independent ways
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `HomeController::top_brand_category_chart()` built twelve queries that CROSS JOINED a generated
 * series `numbers.n` of 1..100 and matched
 * `products.id = SUBSTRING_INDEX(SUBSTRING_INDEX(orders.product_id, ',', numbers.n), ',', -1)`,
 * then took `SUM(orders.final_price)` and the view divided by 100.
 *
 * **1. THE FAN-OUT IS NOT UNIFORM, so no divisor can correct it.** Nothing bounds `n` to the number
 * of elements in the list. For `n` past the end, `SUBSTRING_INDEX(list, ',', n)` returns the WHOLE
 * list and the `-1` then takes its LAST element. So for an order of `k` products:
 *
 *     products 1 … k-1   match exactly 1 time each
 *     product  k         matches 101 - k times
 *
 * With `k = 1` that is 100 matches and `/100` is exact — which is why the divisor looked right.
 * With `k = 2` the first product's category is credited 1/100th of the order and the second 99/100.
 * With `k = 3`, 1/100, 1/100 and 98/100. The divisor is only ever correct for single-product orders,
 * and every multi-product order under-reports its earlier categories a hundredfold.
 *
 * **2. THE WHOLE ORDER TOTAL WAS ATTRIBUTED TO EVERY MATCHED CATEGORY.** Even with the fan-out
 * removed, `SUM(orders.final_price)` credits each category the ENTIRE order — shipping, tax and all
 * — so a two-category order would be counted twice over. "Top categories by sales" cannot be
 * computed from an order-level total at all; it needs the per-line values.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT THIS DOES INSTEAD
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `orders.product_json` is the authoritative per-line record — it is what the order detail page,
 * the invoice and the replacement engine all read. Each line carries its own product, quantity and
 * price. So revenue is summed per line, attributed to that line's product's category or brand, in
 * plain PHP:
 *
 *   - **No divisor**, arbitrary or otherwise.
 *   - **No cross join**, so no fan-out to compensate for.
 *   - **Correct for 1, 2, 3 and more products**, because each line is read once.
 *   - **Store isolation is explicit on every query.** `Product` registers no `StoreScope` and is
 *     absent from `config/tenancy.php`'s `scoped_models` (the S19 shape), so `whereIn('id', …)`
 *     alone would read every tenant's catalogue. The store predicate is written, not inherited.
 *   - **Date isolation is a half-open window** `[from, to)`, so an order at exactly midnight
 *     belongs to one period and not two.
 *   - **Runs on SQLite as well as MySQL**, which matters more than it sounds: the old query used
 *     `SUBSTRING_INDEX` and `CURDATE`, so the Feature suite could not execute it at all and the
 *     only coverage was a MariaDB script. These figures are now testable in the ordinary suite.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT A LINE'S REVENUE IS, and why the reader is defensive
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The writers do not agree on key names. Census, 2026-12-01, and **the definition is part of the
 * claim**: every `*.php` under `app/` and `packages/workdo/`, tokenised, counting each place a
 * quoted literal equal to the key is followed by `=>` — the WRITER position, comments excluded
 * because the tokenizer sees them as comments:
 *
 *     `product_id` = 229, `price` = 85, `final_price` = 65, `variant_id` = 111,
 *     **`quantity` = 75 and `qty` = 53**, in 39 and 24 distinct files respectively.
 *
 * (Re-measured 2026-12-22: `price` is 85 in 54 files, `final_price` 65 in 38. `price` read 87 for a day, until the free plans of
 * three gateways were given in one shared place instead of three.)
 *
 * (RE-MEASURED 2026-12-18 -- THE EIGHTH TIME, THE SAME TWO KEYS AGAIN. `product_id` 222 -> 228 in
 * 84 -> 89 files and `variant_id` 106 -> 111 in 44 -> 48 files; the other four unmoved. The new
 * sites are the admin-API inventory and price-list door payloads integrated 2026-12-13..18, which
 * echo the product and variant a stock or price row is for -- `StockHoldPayload` (2 each),
 * `PriceListApiController` and `WarehouseApiController` (1 each) and their siblings. Re-measured in
 * ONE pass, not bumped: both keys moved, so correcting only the one the ratchet named first would
 * have gone red on the next run -- this docblock's standing lesson. The red landed in
 * `tests/Unit/Metrics`, outside the door lanes' per-slice set, which is the CLAUDE.md §3 hazard.)
 *
 * (RE-MEASURED 2026-12-16 -- THE SEVENTH TIME, THE SAME TWO KEYS AGAIN, AND THIS TIME THE CAUSE IS
 * WORTH NAMING: `product_id` 221 -> 222 and `variant_id` 105 -> 106, the other four unmoved. Both
 * new sites are ONE `\Log::warning` context in `OrderRefundController::show()`, added by the
 * commit whose own subject was stale figures -- a drift warning for a variant the order names that
 * does not resolve. **The FILE counts did not move**, 84 and 44 as before, because that controller
 * already held both keys; so a reader comparing only file counts would have seen nothing, which is
 * this docblock's own lesson about a figure that reconciles while another does not. The census went
 * red in `tests/Unit/Metrics`, the one census directory that commit's verification did not run --
 * exactly the hazard `CLAUDE.md` §3 records, where a census outside a lane's per-slice set reddens
 * on a pushed commit. Found by an independent harness-anchor census, which first MISATTRIBUTED it to
 * the `INV-003` lane because that lane's commits were the last to touch the census file; the keys
 * were added by a later commit to a different file, so "who last touched the test" is not "who moved
 * the figure".)
 *
 * (RE-MEASURED 2026-12-15 BY THE LANE PUBLISHING `INV-003`'S STOCKTAKE AND ADJUSTMENT DOORS -- THE
 * SIXTH TIME, THE SECOND IN ONE DAY, AND THE SAME TWO KEYS AS THE PARAGRAPH DIRECTLY BELOW IT.
 * `product_id` 218 -> 221 in 83 -> 84 files and `variant_id` 102 -> 105 in 43 -> 44 files; `price`,
 * `final_price`, `quantity` and `qty` did not move. ALL SIX NEW SITES ARE ONE FILE,
 * `Api\StocktakeApiController`, which held none of these keys at the previous commit: the pair in
 * `index()` and `variantLines()` that names the product and the option a count is offered for, the
 * pair in `record()` that hands `StockCorrections` the row it is writing history against, and the
 * pair in `stateAfterWriting()`'s post-write payload. Three of the six are therefore an ARGUMENT
 * shape and a RESPONSE shape rather than a revenue line, which is the same reading the warehouse
 * paragraph below records and is again why the census counts them: it counts SPELLINGS, so an
 * envelope and an audit-record argument each count exactly as a row does.
 *
 * AND THE DELTA WAS CROSS-CHECKED BEFORE THE FIGURES ABOVE WERE WRITTEN, which is the one thing
 * this round did that the five before it did not: the new file alone was censused with the same
 * token definition and holds exactly 3 and 3, so `218 + 3 = 221` and `102 + 3 = 105` reconciled the
 * measurement against the quoted base from two directions rather than one. That matters here
 * because the base is exactly what a quoted figure cannot vouch for -- `CLAUDE.md` §3 records a
 * Contract figure that passed its own `182 + 6 = 188` cross-check while being wrong by one case,
 * because arithmetic over a quoted base carries an error already in the base straight through.
 * Here the direct census and the delta agree, so the base is confirmed rather than inherited.
 *
 * The lane's slice set was Unit/ApiContract, Contract and two Feature directories, and
 * `tests/Unit/Metrics` was in none of them -- the FIFTH census this session to go red outside the
 * per-slice set, which is now a pattern rather than an accident: a new `app/` file that merely
 * NAMES a product or a variant reddens this ratchet, whatever it does with them. Run
 * `tests/Unit/Metrics` for any slice that adds a file under `app/`.)
 *
 * (RE-MEASURED 2026-12-15 BY THE LANE PUBLISHING THE `INV-001`/`INV-003` WAREHOUSE WRITE DOORS, IN
 * ONE PASS OVER ALL SIX KEYS -- this docblock's standing instruction, and the FIFTH time it has
 * mattered, in the identical shape the paragraph below records: the failing run named `product_id`
 * and `product_id` ALONE, and TWO keys had moved. `product_id` 217 -> 218 in 82 -> 83 files and
 * `variant_id` 101 -> 102 in 42 -> 43 files; `price`, `final_price`, `quantity` and `qty` did not
 * move. BOTH NEW SITES ARE ONE FILE AND ONE ARRAY: `Api\WarehouseApiController` held NONE of these
 * six keys at the previous commit and now holds exactly two, the `product_id` and `variant_id` of
 * `stateAfterWriting()`'s post-write payload -- a RESPONSE shape, not a revenue line, which is again
 * the point of counting it: the census counts SPELLINGS, so an envelope counts exactly as a row
 * does. The lane's own slice set was Unit/ApiContract, Contract and two Feature directories, and
 * `tests/Unit/Metrics` was in none of them -- the fourth census this session to go red outside the
 * per-slice set, after `AdminApiCensusVerdictCoverageGateTest`, `J21CourierReturnDoorCensusTest`
 * and the warehouse translation census.)
 *
 * (RE-MEASURED 2026-12-14 BY THE LANE CLOSING `GAP-280`, IN ONE PASS OVER ALL SIX KEYS, which is
 * this docblock's standing instruction and the FOURTH time it has mattered: the ratchet iterates
 * the keys in order and stops at the first mismatch, so the failing run named `product_id` and
 * `product_id` ALONE -- correcting only that would have left `variant_id` wrong and gone red on
 * the next run. TWO keys moved: `product_id` 215 -> 217 in 81 -> 82 files and `variant_id`
 * 99 -> 101 in 41 -> 42 files; `price`, `final_price`, `quantity` and `qty` did not move at all.
 * BOTH NEW SITES ARE THIS LANE'S AND BOTH ARE REFUSAL RECORDS RATHER THAN LINE SHAPES:
 * `Product::ProductPrice()`'s log context, which names the product and variant it refused to price
 * for belonging to another store, and `GuardsGatewayReturn::foreignCartRowsOf()`'s returned line,
 * which carries the identifiers a shopper needs to remove it. Neither is a revenue writer, which is
 * the point of counting them here: the census is a census of SPELLINGS, so a context array counts
 * exactly as a row does and the reader below must still not assume either name.)
 *
 * (`qty` 51 -> 53 and its file count 23 -> 24, RE-MEASURED 2026-12-13 AT THE FULL-COMPLETION
 * INTEGRATION -- and in ONE PASS over all six keys, which is this docblock's own standing
 * instruction and the third time it has mattered: the ratchet iterates the keys in order and
 * stops at the first mismatch, so a reader correcting only the key the failing run named would
 * go red again on the next run. The other five did NOT move: `product_id` 215, `price` 81,
 * `final_price` 64, `variant_id` 99, `quantity` 75, each in 81, 52, 37, 41 and 39 files.
 *
 * WHAT THE PROVENANCE OF THE TWO NEW SITES IS, AND WHAT IT IS NOT. They are NOT this round's:
 * every file carrying a `qty` writer was counted by the census's own token definition at this
 * head AND at `995855ab8`, the branch point of the whole lane round, and not one file's count
 * differs -- nor is any of them a file that round added. So the figure was already stale at
 * that commit and this integration is where it surfaced, not where it moved. A grep-level
 * comparison would have said the opposite, because the tokenizer excludes comments and grep
 * does not, which is the trap recorded three paragraphs below arriving in the check for it.)
 *
 * (RE-MEASURED AT THE LARAVEL-12 CONSOLIDATION, 2026-12-12, integrating PRICE-002 and PRD-002:
 * TWO keys moved and the other four did not -- `product_id` 213 -> 215 and `variant_id` 98 -> 99.
 * MEASURED IN ONE PASS through the census's own token definition, NOT bumped off the single key the
 * failing run named: the ratchet iterates the keys in order and stops at `product_id`, so a reader
 * correcting only that figure would have left `variant_id` wrong and gone red on the next run --
 * the "figures read off successive failing runs" mistake this docblock already records twice. Both
 * new sites are PRICE-002's and both are new files: `App\Http\Controllers\PriceListController`
 * writes `'product_id' => 'required|integer|min:1'` (a validation rule) and
 * `App\Support\Commerce\PriceListDirectory` writes `'product_id' => $productId` and
 * `'variant_id' => 0` in its row shape. So product_id gains two and variant_id one, which is the
 * whole of the move; the three price keys and `qty` did not change.)
 *
 * (RE-MEASURED AT THE 2026-12-07 INTEGRATION, through the suite's own scanner in ONE pass as the
 * recovered lanes landed: all six moved. Bundles, multi-warehouse stock and the shipment reader
 * write a product and a quantity per line, so they drive the three NON-price keys hardest
 * (`product_id` 184 -> 213, `variant_id` 79 -> 98, `quantity` 61 -> 75), while the money keys moved
 * less (`price` 77 -> 81, `final_price` 61 -> 64, `qty` 45 -> 51). Re-measured, not bumped: the
 * failure named `product_id` and the other five were taken in the same pass so the next run is
 * green rather than red on the next key. The property these counts support is unchanged.)
 *
 * (`P05-04` MOVED ONE KEY BY ONE, 2026-12-06: `final_price` 60 -> 61, and the other five were
 * re-measured in the same pass on this tree and did not move. THE NEW SITE IS NOT A LINE WRITER
 * AND NOT A PRICE. It is the single `'final_price' => $amount` inside
 * `App\Support\Customers\CustomerOrderValue::forOrders()`, where a per-CURRENCY grouped total
 * is handed to `ReportCurrencyNarrowing::accepts()`, whose contract is an (amount, code) pair
 * spelled like an order row. So the key names a customer's whole denominated spend, not one
 * product line, and this reader never sees it -- which is why the figure moved and the property
 * the figure exists to support did not. Attributed per file rather than by diff: a writer-position
 * count of the two files the slice touched is 4 at `HEAD` and 4 now in
 * `Api\DashboardController`, 0 and 0 in `Customer` and `CustomerDataTable`, so the whole +1 is
 * the new file.)
 *
 * (RE-MEASURED AGAIN ON THE INTEGRATED HEAD, 2026-12-05, AFTER `INV-008`: THREE MOVED --
 * `product_id` 179 -> 184, `variant_id` 75 -> 79, `quantity` 59 -> 61 in 26 -> 28 files --
 * and `price`, `final_price` and `qty` did not. The new sites are the shipment reader and its
 * line rows (`App\Services\OrderShipments`, the two migrations and the order partial): a parcel
 * line names a product and a quantity, so it writes those keys and no money key, which is why
 * the three that moved are exactly the three that are not prices. **ALL SIX WERE RE-MEASURED IN
 * ONE PASS THROUGH THE SUITE'S OWN SCANNER** -- not by bumping the one key the failure named,
 * which would have left `variant_id` and `quantity` wrong and failed on the next run. That is
 * the "figures read off successive failing runs" mistake this docblock already records twice.
 * (FIVE MOVED ON 2026-12-05 ACROSS TWO LANES AND ALL SIX WERE RE-MEASURED IN ONE PASS, as this
 * docblock's own history twice records having to do after reading figures off successive failing
 * runs. Measured per key with the census's own definition on the MERGED head, not by counting
 * either lane's diff: a diff count cannot tell a moved line from a new one, and this file's
 * history already records a grep over-counting by 3 against the same census. Neither lane's
 * figures are true of this tree -- `variant_id` and `quantity` moved on one branch and not the
 * other, `price` on the other and not the first, so the two docblocks disagreed on four of the
 * six keys and each was right about itself.
 *
 * `INV-003` -- NO ORDER LINE. `WarehouseInventory::transfer()` upserts and increments a row of
 * `product_warehouse_stock`, a per-depot HOLDING -- how many of a product one warehouse has --
 * which this reader never sees. A transfer moves units between a store's own depots and changes
 * no order, no cart and no revenue, which is exactly why it needed no owner authority.
 *
 * `PRD-005` -- NOR IS THIS, AND IT MOVED ONLY `product_id` (177 -> 179; the other five were
 * re-measured in the same pass on this tree and none moved). The two sites are both in
 * `App\Services\ProductComplements`: the `product_id` key of the row shape `chosenFor()` returns
 * to the merchant's screen, and the `product_id` column of the row `add()` inserts into
 * `product_complements`. That column names the product a SUGGESTION hangs off. The table has no
 * price and no quantity column at all -- deliberately, because a complementary product is bought
 * as an ordinary line at its ordinary price and bundle pricing is `PRICE-003`'s -- so neither site
 * can be a line writer even in principle. `App\Support\Database\ProductComplementSchema` is the
 * guard that keeps it that way: a migration adding either column fails it.
 *
 * `PRD-003`/`PRD-006` -- NOR ARE THESE. The four new `product_id` sites are
 * `ProductCustomisationController::store()` and `ProductCustomisations::put()`, which write the
 * PRODUCT a customisation field belongs to and the product an ANSWER was given for, plus two
 * `casts` entries on the two new models. A customisation answer is keyed on a cart line or an
 * order, but it is not a line: it carries no quantity and no money.
 *
 * AND THE THREE NEW `price` SITES WRITE NOTHING AT ALL -- they are the only three in this
 * census's history that are READS, and the distinction is load-bearing because `PRD-004`'s
 * customisation price is explicitly another lane's (`PRICE-003`). All three are in
 * `App\Support\Catalogue\CollectionRule`: the operator list a smart collection may use against
 * `products.price`, that field's KIND, and its label. They name an EXISTING column so a merchant
 * can write "price at most 50"; no price column was added to any table and no existing one was
 * touched.)
 *
 * (FOUR MOVED ON 2026-12-03 WITH THE `GAP-143` SINGLE-TAX CORRECTION, AND UNLIKE THE
 * 2026-12-02 BATCH BELOW EVERY ONE OF THE 29 NEW SITES *IS* A CART- OR ORDER-LINE WRITER:
 * `product_id` 163 -> 171, `variant_id` 63 -> 73, `qty` 35 -> 45 and `final_price` 59 -> 60,
 * while `price` and `quantity` held. They are the line descriptor each cart, till and API
 * reader now hands `SingleTaxApplication::lineComponents()` instead of re-deriving the band
 * from a tax-inclusive figure -- `ProductController` 9, `PosController` 6, `ApiController` 5,
 * `Cart` 5, `SingleTaxApplication` 3 -- plus one `final_price` in
 * `HistoricalTaxOverchargeReport`'s read-only row shape. Measured per file with the census's
 * OWN definition on the merge base and on this head, not by counting the diff's `+` lines:
 * a diff count cannot tell a moved line from a new one, and this file's history already
 * records a grep over-counting by 3 against the same census.
 *
 * **AND `final_price` WAS ALREADY STALE BEFORE THIS BRANCH, so this ratchet was red on
 * arrival rather than reddened here:** the merge base `37bd9ac2c` states 57 and measures 59.
 * `claude/wizardly-turing-yx6ndm` has since corrected that one copy to 59, so an integrator
 * resolving a conflict on this line reads 60 as that 59 plus this slice's single new site,
 * and takes 171 / 73 / 45 as final -- the other three base figures did not move.)
 *
 * (THREE MOVED AGAIN LATER ON 2026-12-02, AND UNLIKE THE BATCH BELOW SOME OF THESE *ARE*
 * ORDER-LINE WRITERS, so do not reuse that reassurance: `product_id` 155 → 163,
 * `final_price` 56 → 57, `variant_id` 58 → 63, while `price`, `quantity` and `qty` held.
 * Measured with the census's own `census()` rather than a grep, and ALL SIX were re-measured
 * rather than only the one the test reported — it stops at its first failure, so correcting
 * just `product_id` would have gone red again on the next run. Tokenised per file, the new
 * code sites are `OrderExchange` 9 (`product_id` x6, `variant_id` x3) and `ReturnInspection`
 * +2, both genuine order-line writers from the exchange and inspection work, plus
 * `ReferralRewards` 1 (`final_price`). **A GREP SAID +17 AND THE CENSUS SAYS +14, AND THE
 * CENSUS IS RIGHT:** `ProductBundle` holds 0 of these keys in CODE and 2 in COMMENTS, so a
 * comment-reading probe over-counts — the census-reads-comments trap arriving inside the
 * probe written to check it, which is this repository's most repeated lesson.)
 *
 * (Three of the six moved on 2026-12-02 — `product_id` 152 → 155, `price` 70 → 74, `variant_id`
 * 57 → 58 — and **not one of the eight new sites is an order-line writer.** They are
 * `CHAN-001`…`CHAN-004`'s channel work: three `Log::warning` context keys, three keys of
 * `ChannelOutboundSync`'s own return shape, one key of the JSON body it would send to Shopify, and
 * one column name in `ChannelCatalogue`'s rule insert. Re-measured and corrected rather than
 * relaxed, which is what `ProductLineKeySpellingCensusTest`'s message asks for — the census is doing
 * exactly what its definition says, because the definition is a SPELLING and not a semantics:
 * *"a quoted literal equal to the key, followed by `=>`"*. **So do not read these six as counts of
 * code that puts a product line on an order**; they are counts of the SPELLING a reader of such code
 * has to know about, which is what makes them the right instrument for this card and the wrong one
 * for anything else.)
 *
 * `final_price` went 55 -> 56 on 2026-12-02 (`J57`): the COD credit guard in
 * `OrderFinancialService::markFinancialAsPaid()` builds the rule's input as an object literal and
 * names the key. Re-measured by this census, not adjusted by the difference.
 *
 * So a reader that knows only one spelling is blind to the other's writers — silently, which is the
 * failure mode this card already had.
 *
 * **THESE SIX FIGURES ARE ASSERTED BY `Tests\Unit\Metrics\ProductLineKeySpellingCensusTest`, and
 * that exists because the previous version of this sentence was wrong in both available ways.** It
 * read *"Measured across `app/` and the vendored modules … `product_id` 97 sites, `price` 56,
 * `final_price` 37, `variant_id` 36, `quantity` 33 and `qty` 23"*. Those six numbers are reproduced
 * EXACTLY by `grep -roh --include='*.php' "'<key>' *=>" app | wc -l` over **`app/` alone**, at the
 * commit that wrote them (`59c79155d`, 2026-11-01) — add the vendored modules and not one of the
 * six matches, so the stated scope described a census that had not been run, and a later reader who
 * measured the stated scope concluded the figures were invented. They had also drifted: the same
 * `app/`-only census answers 122, 58, 41, 52, 38, 26 on this head. The numbers above are not safe
 * because they are freshly measured; they are safe because something re-measures them.
 *
 * The rule: a line's own stated total (`final_price`, then `total_orignal_price`) wins when it is
 * present and numeric, because that is what the line says it was sold for. Otherwise quantity ×
 * unit price. Quantity reads `qty` then `quantity`; unit price reads `price` then `orignal_price`.
 *
 * **THIS IS PRODUCT REVENUE, NOT ORDER TOTAL, and the difference is deliberate.** Shipping, tax and
 * coupon discounts are order-level and belong to no category, so the sum across categories does not
 * equal the sum of `final_price` — it should not. The card's label says so.
 */
class TopSellersByRevenue
{
    /*
     * ──────────────────────────────────────────────────────────────────────────────────────────
     * ANA-TOP — WHAT A MERCHANT WHO CHANGED CURRENCY WILL ACTUALLY SEE, stated because it is a
     * large visible change and the honest answer at the same time.
     * ──────────────────────────────────────────────────────────────────────────────────────────
     *
     * `StoreCurrencyConversionService::convertStoreCurrentValues()` rewrites `orders.currency_code`
     * on ONLY `payment_type = 'cod'` AND `delivered_status = 0` rows (that service, :138-142 and
     * :205). So a store that switched currency keeps its entire DELIVERED history under the old
     * code -- which is also the measured proof that mixed `currency_code` within one store really
     * happens, rather than being a theoretical worry.
     *
     * On the all-time tab such a store now sees every row's headline figure WITHHELD, with the old
     * currency's money in the caveat beside it, because there is no approved basis for adding the
     * two. Before this change it saw one confident number that was the two added together under one
     * symbol. The new reading is worse-looking and correct; the old one was comfortable and false.
     *
     * NOT HIDDEN FROM THE OWNER: this is the one consequence of the slice a merchant will notice
     * without being told, and it is a product question (offer a per-currency tab? a stated rate?)
     * rather than an engineering one. No conversion is invented here to avoid it.
     */
    public const CATEGORY = 'category';
    public const BRAND = 'brand';

    /* The same last-resort label `FinanceLedgerFigures` uses, and for the same reason: a code is
       needed to name an amount, and inventing a different default here would make two screens
       disagree about an unconfigured store. It labels; it never converts. */
    private const FALLBACK_CURRENCY = 'USD';

    /**
     * @param  string      $dimension  self::CATEGORY | self::BRAND
     * @param  int|string  $storeId
     * @param  string|null $from       inclusive lower bound (Y-m-d H:i:s), or null for all time
     * @param  string|null $to         EXCLUSIVE upper bound, or null for all time
     * @return list<object{sale_name:string, sale_image_path:?string, total_sale:?float, currency:string, currency_is_configured:bool, other_currencies:array<string,float>, unrecorded_currency_amount:float, caveat:string}>
     */
    public static function compute(string $dimension, $storeId, ?string $from = null, ?string $to = null): array
    {
        if (! is_numeric($storeId) || (int) $storeId <= 0) {
            /* No tenant, no figures. Returning every store's revenue because a store did not
               resolve is the shape S19 keeps producing, so it is refused rather than defaulted. */
            return [];
        }

        $storeId = (int) $storeId;
        $revenueByProduct = self::revenueByProduct($storeId, $from, $to);

        if ($revenueByProduct === []) {
            return [];
        }

        [$column, $table, $nameColumn, $imageColumn] = $dimension === self::BRAND
            ? ['brand_id', 'product_brands', 'name', 'logo']
            : ['category_id', 'categories', 'name', 'image_path'];

        /* THE STORE PREDICATE IS THE POINT OF THIS QUERY, not an optimisation. */
        $products = DB::table('products')
            ->where('store_id', $storeId)
            ->whereIn('id', array_keys($revenueByProduct))
            ->whereNotNull($column)
            ->pluck($column, 'id');

        $revenueByDimension = [];

        foreach ($products as $productId => $dimensionId) {
            if (! is_numeric($dimensionId) || (int) $dimensionId <= 0) {
                continue;
            }

            $dimensionId = (int) $dimensionId;

            /* PER CURRENCY, so two currencies are never added. The inner key is the normalised
               code, or `''` for a row whose currency could not be read. */
            foreach ($revenueByProduct[$productId] ?? [] as $currency => $amount) {
                $revenueByDimension[$dimensionId][$currency] =
                    ($revenueByDimension[$dimensionId][$currency] ?? 0.0) + $amount;
            }
        }

        if ($revenueByDimension === []) {
            return [];
        }

        $labels = DB::table($table)
            ->where('store_id', $storeId)
            ->whereIn('id', array_keys($revenueByDimension))
            ->get(['id', $nameColumn . ' as sale_name', $imageColumn . ' as sale_image_path'])
            ->keyBy('id');

        [$primary, $primaryIsConfigured] = self::primaryCurrency($storeId, $revenueByDimension);
        $rows = [];

        foreach ($revenueByDimension as $dimensionId => $byCurrency) {
            if (! isset($labels[$dimensionId])) {
                /* A category or brand belonging to another store, or deleted. Dropped rather than
                   rendered nameless — a row with revenue and no label is worse than no row. */
                continue;
            }

            /*
             * THE UNRECORDED BUCKET FOLDS INTO THE PRIMARY, AND SAYS SO. Dropping it would be the
             * other failure: trading a wrong number for a quietly smaller one. `MetricResult`
             * makes the same choice for an UNKNOWN currency, through
             * `assumingUnknownCurrencyIs()` plus a `CURRENCY_UNRECORDED` caveat, and this follows
             * it.
             *
             * IT DOES NOT FOLLOW IT FOR THE MIXED CASE, and the first version of this comment
             * claimed otherwise. `MetricResult::total()` REFUSES a multi-currency result outright;
             * this publishes the primary bucket as a single number and lists the rest. That is a
             * second rule, defensible for a RANKING -- a ranking with no number cannot be ranked
             * -- but it is a different choice and saying it mirrored the first was wrong.
             */
            $unrecorded = round($byCurrency[''] ?? 0.0, 2);
            $own = round(($byCurrency[$primary] ?? 0.0) + $unrecorded, 2);

            $others = [];

            foreach ($byCurrency as $code => $amount) {
                if ($code === '' || $code === $primary) {
                    continue;
                }

                $amount = round($amount, 2);

                if ($amount > 0) {
                    $others[$code] = $amount;
                }
            }

            if ($own <= 0 && $others === []) {
                continue;
            }

            /* Ordered, so a row's foreign list reads the same way twice. `MoneyText::buckets()`
               ksorts for this reason and an unsorted list here would have been the one place the
               app's currency lists were unstable. */
            ksort($others);

            $row = (object) [
                'sale_name' => (string) $labels[$dimensionId]->sale_name,
                'sale_image_path' => $labels[$dimensionId]->sale_image_path,
                /* `null`, never 0.00, when this row earned nothing in the store's own currency.
                   A zero would rank it against rows that really did earn nothing. */
                'total_sale' => $own > 0 ? $own : null,
                'currency' => $primary,
                /*
                 * WHETHER THE STORE CHOSE THIS CURRENCY OR WE INFERRED IT, because the VIEW has to
                 * know. `currency_format_with_sym()` prints `settings.defult_currancy_symbol` --
                 * a DIFFERENT row from the `defult_currancy` this figure is denominated in. When
                 * the store configured neither, the amount is denominated in the busiest bucket
                 * while the symbol still defaults to `$`: the figure would read `$100.00` and its
                 * own caveat, built from the real code, would say `100.00 EUR` -- disagreeing
                 * about the unit on one line.
                 *
                 * That is the GAP-156 shape again, between two settings ROWS rather than two
                 * stores, and the independent review of this slice found it. False here means the
                 * view must label with the CODE instead of the store's symbol.
                 */
                'currency_is_configured' => $primaryIsConfigured,
                'other_currencies' => $others,
                'unrecorded_currency_amount' => $unrecorded,
            ];

            /* THE CAVEAT IS BUILT HERE, not in the view. A Blade template that calls a static to
               decide what disclosure to print is a second place the rule lives, and the reports
               and exports would each need their own copy of the call. One row, carrying its own
               disclosure, is what lets four surfaces agree. */
            $row->caveat = self::rowCaveat($row);

            $rows[] = $row;
        }

        /* Ranked on the store's OWN currency only, because ranking across currencies would need a
           conversion basis nobody has approved. A row with revenue only in another currency is
           still listed -- after the ranked ones, and never silently dropped -- with its own amount
           disclosed instead of a comparable position it cannot honestly hold. */
        usort($rows, fn ($a, $b) => ($b->total_sale ?? -1) <=> ($a->total_sale ?? -1));

        return $rows;
    }

    /**
     * Which currency this store's ranking is denominated in.
     *
     * THE STORE'S CONFIGURED CODE WHEN IT HAS ONE, because that is the currency the merchant reads
     * every other figure in. Otherwise the bucket carrying the most money, which keeps a store
     * whose setting is missing or unreadable from having its whole ranking classed as foreign.
     *
     * @param  array<int, array<string, float>>  $revenueByDimension
     * @return array{0: string, 1: bool}  the code, and whether the STORE configured it
     */
    private static function primaryCurrency(int $storeId, array $revenueByDimension): array
    {
        /*
         * READ THROUGH `OrderCurrencyStamp`, NOT FROM A QUERY OF OUR OWN.
         *
         * The first draft of this method read `settings.defult_currancy` directly. That made it a
         * SECOND reader of a decision that already had an owner -- and it read one key where the
         * owner reads two. A store configured under the fallback `currency` key was therefore
         * called unconfigured here and the ranking was denominated in whichever currency happened
         * to be busiest, while every order that store placed was being stamped with the configured
         * one. Reading through the stamp also picks up the P1-SEC-80 sanitisation that
         * `Utility::GetValueByName()` applies at the point of read.
         */
        $configured = CurrencySymbol::code(
            (string) (OrderCurrencyStamp::configuredCodeFor($storeId) ?? '')
        );

        if ($configured !== '') {
            return [$configured, true];
        }

        $totals = [];

        foreach ($revenueByDimension as $byCurrency) {
            foreach ($byCurrency as $code => $amount) {
                if ($code !== '') {
                    $totals[$code] = ($totals[$code] ?? 0.0) + $amount;
                }
            }
        }

        if ($totals === []) {
            return [self::FALLBACK_CURRENCY, false];
        }

        /* `krsort` BEFORE `arsort` so an exact tie resolves by currency code rather than by the
           order the database happened to return rows in. PHP 8's sort is stable, so without this
           two engines could denominate an exactly-tied unconfigured store differently -- a
           difference nobody could explain from the data. */
        krsort($totals);
        arsort($totals);

        return [(string) array_key_first($totals), false];
    }

    /**
     * The one-line disclosure a row needs, or '' when it needs none.
     *
     * Built here rather than in the view so the dashboard card, the reports and the exports can
     * carry the same sentence. A figure whose caveat differs between two screens showing the same
     * number is two figures.
     *
     * BUT THE SENTENCES HERE ARE NEW, AND THAT IS A DEBT RATHER THAN A DESIGN. The review of this
     * slice measured it: `MetricCaveat` already owns texts for two of these three situations --
     * "These amounts are in more than one currency and have not been converted." and "Some of
     * these orders predate currency recording and are counted in your store's currency." So the
     * app now has FOUR sentences for two situations, not one each, and the reports and exports are
     * not yet wired to any of them. Reconciling the wording onto `MetricCaveat` belongs with the
     * report/export half of ANA-TOP, where all four surfaces can be changed together; doing it
     * here alone would move the card's wording away from the two screens it already matches.
     *
     * @param  object{currency: string, other_currencies: array<string, float>, unrecorded_currency_amount: float, total_sale: ?float}  $row
     */
    public static function rowCaveat($row): string
    {
        /*
         * WHAT THE FIGURE IS, FIRST, AND FROM THE SHARED SOURCE -- this is the ranking-semantics
         * half of ANA-TOP.
         *
         * The cards were labelled "By Sales" while counting every order line in the window: unpaid,
         * cancelled and refunded at full value, with no payment predicate anywhere
         * (`revenueByProduct()` has none, by design -- owner Option A means
         * `orders.payment_status` is the customer's settlement record and a cancellation does not
         * rewrite it, so no predicate on `orders` could turn this into collected money). It is an
         * ORDER-DEMAND ranking and it now says so.
         *
         * `ReportFigureNote::orderValue()` IS THE APPROVED SENTENCE and §11 makes it the single
         * source both a screen's hint and an export cell read, "so the two cannot drift". Writing a
         * fourth sentence here would be the drift that rule exists to prevent -- and the figure's
         * own definition is exactly what this card never stated: "The total value of items ordered.
         * This is not payments received, and not profit."
         */
        $notes = [ReportFigureNote::orderValue()];

        /*
         * `J81` — AND WHAT THE RANKING LEAVES OUT, SECOND.
         *
         * The population changed on 2026-12-06 (see `revenueByProduct()` for the decision), so the
         * card must say so: a merchant who watches a figure fall and is told nothing has lost
         * confidence in both the old number and the new one. The sentence names the two exclusions
         * and, just as importantly, the one thing that is NOT excluded -- an unpaid order -- because
         * "cancelled orders are out" invites the reader to assume payment was filtered too, and it
         * was not.
         */
        $notes[] = __('Cancelled orders, replacement orders and imported history are left out of this ranking. Unpaid orders are still counted.');

        if (($row->total_sale ?? null) === null) {
            $notes[] = __('Nothing was earned in your store currency here, so this row has no comparable total.');
        }

        if (! empty($row->other_currencies)) {
            $listed = [];

            foreach ($row->other_currencies as $code => $amount) {
                $listed[] = MoneyText::amount((float) $amount, (string) $code);
            }

            $notes[] = __('Also earned in another currency, which is not added in and not converted: :amounts.', [
                'amounts' => implode(', ', $listed),
            ]);
        }

        if (($row->unrecorded_currency_amount ?? 0.0) > 0) {
            $notes[] = __('Includes :amount from orders that carry no currency, counted in your store currency.', [
                'amount' => MoneyText::amount((float) $row->unrecorded_currency_amount, (string) $row->currency),
            ]);
        }

        return implode(' ', $notes);
    }

    /**
     * Sum every order line's revenue per product id, for one store and one window.
     *
     * @return array<int|string, float>
     */
    private static function revenueByProduct(int $storeId, ?string $from, ?string $to): array
    {
        $query = DB::table('orders')->where('store_id', $storeId);

        /*
         * ═══════════════════════════════════════════════════════════════════════════════════════
         *  `J81` — THE RANKING'S POPULATION, DECIDED. TWO PREDICATES, AND NEITHER IS A PAYMENT ONE.
         * ═══════════════════════════════════════════════════════════════════════════════════════
         *
         * WHAT WAS WRONG. This method carried **no** row predicate beyond the store and the window:
         * zero occurrences of `payment_status`, `order_status`, `delivered_status` or `status`. So
         * the merchant's Top Category and Top Brand cards ranked by order value including CANCELLED
         * orders, REISSUES and IMPORTED HISTORY -- which made them strictly broader than `J48`, the
         * only ranking rule this product has an approved text for, and broader than `DATA-007`,
         * whose predicate is meant to be applied by "every figure that reports what a store SOLD".
         * `P05-04` lodged the discrepancy as `J81` and called it a cheap decision either way.
         *
         * THE DECISION (lane L, 2026-12-06, under the standing authority over reporting
         * definitions): **apply `J48`'s rule to these two cards.** A ranking of what sold must not
         * be led by goods a customer ordered and then cancelled, and the operator's equivalent two
         * cards already exclude exactly that; one product should not hold two answers to "what is
         * a top seller". So:
         *
         *   1. **CANCELLED ORDERS OUT**, as `(delivered_status IS NULL OR delivered_status != 2)`
         *      -- the identical predicate `GrossMerchandiseValue(includeCancelled: false)` applies,
         *      spelt the same way for the same reason: `delivered_status` is nullable, and a bare
         *      `!= 2` silently drops every row that has no fulfilment state at all.
         *   2. **`DATA-007`'s POPULATION**, through `Order::onlyNewSales()` -- so a reissue is not
         *      counted twice (its every economic value is COPIED from the order it replaces, so
         *      the pair is one sale in two rows) and imported historical orders are not reported as
         *      new sales. This is not a second decision: that predicate's own contract says it is
         *      applied by every figure reporting what a store sold, and this one was missed.
         *
         * WHAT IS DELIBERATELY *NOT* ADDED, AND THIS IS THE LOAD-BEARING HALF. **NO PAYMENT
         * PREDICATE.** `J48` says "retaining valid orders regardless of payment status", and owner
         * Option A makes that permanent here rather than merely unapproved: `orders.payment_status`
         * is the customer's settlement record and a cancellation does not rewrite it, so no
         * predicate on `orders` could turn this into collected money. An UNPAID order still counts,
         * and `TopSellersRevenueAccuracyTest` asserts that in as many words -- the figure remains an
         * order-DEMAND ranking, which is what its caveat says. **RETURNS (status 3) STILL COUNT**,
         * for the same reason `HomeController`'s order-value tile keeps them: `F257` and `J48` name
         * cancelled orders and nothing else, and widening it here would be inventing the next
         * decision rather than implementing this one.
         *
         * THE FIGURES MOVE, AND A MERCHANT MUST BE TOLD WHAT CHANGED RATHER THAN SEE A NUMBER FALL.
         * `rowCaveat()` now states the exclusion, so the card discloses its own population instead
         * of a merchant discovering the drop and trusting neither figure.
         */
        $query->where(function ($notCancelled) {
            $notCancelled->whereNull('orders.delivered_status')
                ->orWhere('orders.delivered_status', '!=', \App\Http\Controllers\HomeController::ORDER_STATUS_CANCEL);
        });

        \App\Models\Order::onlyNewSales($query);

        /* HALF-OPEN `[from, to)`. A closed upper bound counts a midnight order in two periods, and
           `whereDate` would additionally force a per-row function call that no index can serve. */

        /*
         * `created_at`, AND THAT IS DELIBERATE RATHER THAN AN OVERSIGHT -- IT WAS MEASURED.
         * ------------------------------------------------------------------------------------
         * Every other panel on this dashboard, and every report, windows on `orders.order_date`
         * (HomeController has 20-odd such predicates). This one object is the outlier, which
         * looked like a defect worth a slice: two cards on one screen, one "This Month" tab,
         * different sets of orders.
         *
         * THE CENSUS REFUTED THE SWAP. All 19 sites in this repository that create an `orders`
         * row set `order_date` in the same statement block, every one of them to
         * `date('Y-m-d H:i:s')` or `now()` -- the same instant Eloquent stamps into `created_at`.
         * Nothing anywhere updates the column afterwards: there is no merchant-facing order-date
         * editor, so the value is write-once. For every row the application has ever written the
         * two columns therefore agree to the second, and the two windows select the same orders.
         *
         * What the swap WOULD change is the one case where they differ. `order_date` is
         * `dateTime()->nullable()` and `created_at` is not, so a row imported or back-filled
         * outside the application can hold a null `order_date`. Today this card counts such a row
         * and every other panel silently drops it. Swapping would align the card by making it
         * drop the row too -- agreement bought by losing data, which is the wrong direction.
         *
         * So the card keeps `created_at` and the divergence is recorded instead of "fixed".
         * `TopSellersRevenueAccuracyTest` pins both halves: that an order written the way the
         * application writes one lands in the same window under either column, and that a row
         * with a null `order_date` is still counted here.
         *
         * STILL OPEN, and NOT fixed by this slice: the HomeController panels' null-dropping.
         * Correcting those means a fallback on ~20 predicates, several inside the `MONTH(`/
         * `YEAR(` selectRaw handlers that cannot run under this suite at all, so it needs the
         * MySQL harness and a slice of its own.
         */
        if ($from !== null) {
            $query->where('created_at', '>=', $from);
        }

        if ($to !== null) {
            $query->where('created_at', '<', $to);
        }

        $revenue = [];

        /* Chunked, because a busy store's year has more orders than one array should hold, and the
           old query's cost was the database's problem rather than the request's.

           ANA-TOP: `currency_code` IS NOW SELECTED, and that is the whole defect. This method used
           to return one bare float per product, so a store that changed currency had its USD and
           EUR line amounts added together as plain numbers and the view then printed the total
           under a single symbol. The amount was arithmetic on incommensurable units, and nothing
           on screen said so.

           `CurrencySymbol::code()` is the single definition of "is a currency code" in this
           repository and returns `''` for anything that is not three letters -- which is not
           hypothetical: P5-R14 measured the storefront API writing a SYMBOL into this column, and
           the column is nullable. Those rows land in the `''` bucket and are NOT dropped; see
           `compute()`, which folds them into the store's own currency and discloses the amount. */
        $query->orderBy('id')->select('id', 'product_json', 'currency_code')
            ->chunk(500, function ($orders) use (&$revenue) {
                foreach ($orders as $order) {
                    $lines = json_decode((string) $order->product_json, true);

                    if (! is_array($lines)) {
                        continue;
                    }

                    $currency = CurrencySymbol::code($order->currency_code ?? '');

                    foreach ($lines as $line) {
                        if (! is_array($line)) {
                            continue;
                        }

                        $productId = $line['product_id'] ?? null;

                        if (! is_numeric($productId) || (int) $productId <= 0) {
                            continue;
                        }

                        $amount = self::lineRevenue($line);

                        if ($amount <= 0) {
                            continue;
                        }

                        $productId = (int) $productId;
                        $revenue[$productId][$currency] =
                            ($revenue[$productId][$currency] ?? 0.0) + $amount;
                    }
                }
            });

        return $revenue;
    }

    /**
     * One line's revenue, reading every spelling the platform's writers actually use.
     *
     * Public so a test can drive the key precedence directly rather than inferring it from a total.
     */
    public static function lineRevenue(array $line): float
    {
        foreach (['final_price', 'total_orignal_price'] as $statedTotal) {
            if (isset($line[$statedTotal]) && is_numeric($line[$statedTotal]) && (float) $line[$statedTotal] > 0) {
                return (float) $line[$statedTotal];
            }
        }

        $quantity = 0;

        foreach (['qty', 'quantity'] as $key) {
            if (isset($line[$key]) && is_numeric($line[$key])) {
                $quantity = (int) $line[$key];
                break;
            }
        }

        $unitPrice = 0.0;

        foreach (['price', 'orignal_price'] as $key) {
            if (isset($line[$key]) && is_numeric($line[$key])) {
                $unitPrice = (float) $line[$key];
                break;
            }
        }

        return max(0, $quantity) * max(0.0, $unitPrice);
    }
}
