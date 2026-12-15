<?php

namespace Tests\Unit\Commerce;

use App\Support\Commerce\SalePriceBase;
use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * `J17`'s PREDICATE, PINNED IN THE BLOCKING SUITE.
 * =================================================================================================
 *
 * `J17ZeroSalePriceIsAbsentTest` drives the three routes end to end and is the evidence that the
 * decision is implemented. It lives in the Feature suite, which CI SKIPS ENTIRELY when Unit is red,
 * so the one-line predicate every one of those figures rests on is pinned here as well: an
 * inversion of `present()` is a silent price change on every product in the catalogue and should
 * not need a 43-minute suite to be noticed.
 *
 * Pure in both directions, with no database: `present()` is asked about every spelling of the
 * column a reader can hand it, and `baseFor()` about a plain object shaped like a `products` row.
 *
 * @see \App\Support\Commerce\SalePriceBase
 * @see \Tests\Feature\Commerce\J17ZeroSalePriceIsAbsentTest   the three routes, end to end
 * @see tests/Support/Security/bin/verify-j17-sale-price-base-on-mysql.php  the same off a real double
 */
final class J17SalePriceBasePredicateTest extends TestCase
{
    use StripsSourceComments;

    /**
     * ZERO IS ABSENT -- IN EVERY SPELLING A READER CAN HAND IT.
     *
     * The float `0.0` is what Eloquent gives off a `double` column; `0` is what a raw `DB::table()`
     * read or an `insert` array holds; and `'0.00'` is what a form echo and some raw drivers
     * produce. **The last one is why this is not `!empty()`:** `empty('0.00')` is FALSE, so an
     * `!empty()` guard would read a blank sale price as PRESENT on exactly the paths that read the
     * column as a string, and charge 0.00 again.
     */
    public function test_every_spelling_of_zero_is_absent(): void
    {
        foreach ([0.0, 0, '0', '0.0', '0.00', '0.000'] as $spelling) {
            $this->assertFalse(SalePriceBase::present($spelling), sprintf(
                'J17: %s is "no sale price". True here means a blank sale price is read as a real '
                . 'one and the product is charged at 0.00 -- GAP-310 / GAP-346 re-opened.',
                var_export($spelling, true)
            ));
        }
    }

    /** AND A REAL SALE PRICE IS PRESENT, down to the smallest unit a merchant can type. */
    public function test_a_real_sale_price_is_present_including_one_cent(): void
    {
        foreach ([80.0, 0.01, '0.01', 100, 2500000.49, '80.00'] as $spelling) {
            $this->assertTrue(SalePriceBase::present($spelling), sprintf(
                'J17 must not read a real sale price as absent: %s. False here is a silent price '
                . 'RISE on every product actually on sale, which is worse than the defect J17 '
                . 'fixes.', var_export($spelling, true)
            ));
        }
    }

    /**
     * A NEGATIVE SALE PRICE IS STILL HONOURED, and that is a decision rather than an oversight.
     *
     * `J17` was asked about `0`. `Product::ProductPrice()`'s own guard has always been
     * `!empty($product->sale_price)`, which is TRUE for a negative, so honouring one keeps the
     * decision to the single input it was given. `StoreInventoryValuation` deliberately uses `> 0`
     * instead, because a metric that values stock at a negative selling price is worse than one
     * that falls through to the list price -- and three MODULE writers of this column accept a
     * negative because they lack the `min:0` the four host validators enforce.
     *
     * If this is ever changed, it is a NEW decision and the finance reading has to be looked at in
     * the same change.
     */
    public function test_a_negative_sale_price_is_present_which_keeps_j17_to_the_input_it_was_given(): void
    {
        $this->assertTrue(SalePriceBase::present(-5.0),
            'a negative sale price is PRESENT, matching Product.php\'s long-standing `!empty()`. '
            . 'False here widens J17 to an input the owner was not asked about.');

        $this->assertSame(-5.0, SalePriceBase::baseFor(
            (object) ['sale_price' => -5.0, 'price' => 100.0]));
    }

    /** `baseFor()` is the fallback, and the fallback target is the LIST price -- never 0. */
    public function test_the_base_falls_back_to_the_list_price_and_never_to_zero(): void
    {
        $this->assertSame(100.0, SalePriceBase::baseFor(
            (object) ['sale_price' => 0.0, 'price' => 100.0]),
            'a blank sale price falls through to the list price. 0.0 here is the whole defect.');

        $this->assertSame(80.0, SalePriceBase::baseFor(
            (object) ['sale_price' => 80.0, 'price' => 100.0]),
            'and a real sale price still overrides the list price -- an override, not a `min()`: '
            . 'GAP-311 measured that a sale price ABOVE list is honoured, and PRICE-005 forbids '
            . 'auto-picking the lowest, so this must not become a comparison.');

        $this->assertSame(120.0, SalePriceBase::baseFor(
            (object) ['sale_price' => 120.0, 'price' => 100.0]),
            'the override above list, asserted so a well-meaning `min()` reddens here.');

        $this->assertSame(0.0, SalePriceBase::baseFor(
            (object) ['sale_price' => 0.0, 'price' => 0.0]),
            'and a merchant who set the LIST price to 0 still gives the product away. That is the '
            . 'only way to express "free" after J17, and the product form allows it '
            . '(`price` is `min:0`, `sale_price` is `lt:price`, so nothing is `lt:0`).');
    }

    /**
     * THE GUARD IS AT EVERY SITE J17 NAMED, asserted as a census over comment-stripped source so
     * that prose about the decision cannot satisfy it -- the failure this repository has hit eight
     * times.
     *
     * Enumerating the SAFE spelling rather than hunting the dangerous one: each reader must name
     * `SalePriceBase`, and the specific raw expressions `J17` replaced must be gone. A list of
     * dangerous spellings is always short by the one nobody thought of; these three are the exact
     * strings the decision removed, so their absence is checkable and their return is a regression.
     *
     * **ONE OF THE THREE NOW REACHES THE PREDICATE THROUGH A SEAM, AND THIS GUARD CAUGHT THAT
     * RATHER THAN BEING WEAKENED FOR IT.** `PRICE-004` / `PRICE-005` (owner ruling `J18`,
     * 2026-12-03) made `ProductPrice()`'s flash-sale base come from
     * `DiscountStackPolicy::flashSaleBaseFor()`, which returns `SalePriceBase::baseFor()` for a
     * store that stacks — every store until a merchant configures otherwise — and the LIST price
     * for a store configured for one discount only. Both arms honour `J17` (a stored `0` is never
     * the base either way), so the decision is intact; what moved is one level of indirection.
     *
     * So the assertion became a CHAIN rather than a single mention, asserted at both links:
     * `Product.php` must name the seam, and the seam must name the predicate. That is strictly
     * more than the original — cutting either link reddens this test — where a direct
     * `assertStringContainsString('SalePriceBase', $product)` would now have been satisfied by
     * nothing but a comment, which is the failure mode this file's own docblock warns about.
     */
    public function test_the_three_corrected_readers_all_name_the_predicate(): void
    {
        $product = $this->sourceWithoutComments('app/Models/Product.php');
        $flashSale = $this->sourceWithoutComments('app/Models/FlashSale.php');
        $seam = $this->sourceWithoutComments('app/Support/Commerce/WholesaleLinePrice.php');
        $policy = $this->sourceWithoutComments('app/Support/Commerce/DiscountStackPolicy.php');

        foreach (['app/Support/Commerce/WholesaleLinePrice.php' => $seam] as $path => $source) {
            $this->assertStringContainsString('SalePriceBase', $source, sprintf(
                '%s is one of the three readers J17 corrected and must take its base from the '
                . 'shared predicate. Without it the three can drift, which is how one route stayed '
                . 'open while the other was reported fixed.', $path));
        }

        /* THE TWO INDIRECT READERS' CHAIN, both links each. */
        $this->assertStringContainsString('DiscountStackPolicy::flashSaleBaseFor', $flashSale,
            'FlashSale::saleDiscount() takes its base from neither the shared predicate nor the '
            . 'J18 stacking seam. It answers ProductController::product_price(), the storefront '
            . 'product-detail price, so a drift here shows the shopper one price and charges '
            . 'another.');
        $this->assertStringContainsString('DiscountStackPolicy::flashSaleBaseFor', $product,
            'ProductPrice() takes its flash-sale base from neither the shared predicate nor the '
            . 'J18 stacking seam, so it can now drift from the other two readers -- which is the '
            . 'exact failure J17 was corrected to prevent.');
        $this->assertStringContainsString('SalePriceBase::baseFor($product)', $policy,
            'DiscountStackPolicy::flashSaleBaseFor() no longer delegates to the shared predicate, '
            . 'so the J17 zero-sale-price rule is now re-implemented inside the stacking seam. '
            . 'ProductPrice() reaches the predicate only through this call.');

        $this->assertStringNotContainsString('$price = $product->sale_price - $saleData', $product,
            'ProductPrice()\'s flat flash-sale arm must not read `sale_price` raw again (GAP-310).');
        $this->assertStringNotContainsString('$discount_price =  $product->sale_price *', $product,
            'nor its percentage arm.');
        $this->assertStringNotContainsString('$product->sale_price ?? $product->final_price', $flashSale,
            'and `saleDiscount()` must not go back to the `??` chain whose second operand is dead '
            . 'against a NOT NULL column.');

        /*
         * ROUTE THREE'S CALL SITES, ADDED 2026-11-30 AFTER AN INDEPENDENT REVIEW SHOWED THIS
         * CENSUS COULD NOT SEE THEM.
         *
         * `FlashSale::saleDiscount()` takes its base as an ARGUMENT, and route three's three
         * arguments live in `ProductController::product_price()` -- including the outermost `else`,
         * the arm taken when the wholesale module is simply off, i.e. the ordinary storefront. The
         * review drove the gap: revert that ONE argument to `($product->sale_price ??
         * $product->final_price)` and `POST {slug}/product_price` answers `final_price 0.00` for a
         * 100.00 product again, with no module and no flash sale -- while THIS SUITE STAYS GREEN,
         * because the re-introduced string lands in a file the loop above never read. Only a
         * Feature case reddened, and `CLAUDE.md` section 3 records that CI skips the Feature suite
         * entirely when Unit is red.
         *
         * So the argument at the call site is as load-bearing as the predicate inside the
         * function, and it is pinned in the BLOCKING suite now. Both directions: the file must
         * name the predicate, and must not carry the dead `??` chain back.
         */
        $controller = $this->sourceWithoutComments('app/Http/Controllers/ProductController.php');

        $this->assertStringContainsString('SalePriceBase', $controller,
            'ProductController::product_price() passes route three\'s base to '
            . 'FlashSale::saleDiscount() as an ARGUMENT, so this file must name the shared '
            . 'predicate too. Without this assertion a revert of the live storefront arm leaves '
            . 'the blocking suite green.');

        $this->assertStringNotContainsString('$product->sale_price ?? $product->final_price', $controller,
            'and route three\'s arguments must not go back to the `??` chain whose second operand '
            . 'is dead against a NOT NULL column -- that chain is the original GAP-310 figure.');
    }

    /**
     * **EVERY HOST CALL INTO THE VENDORED ENGINE GOES THROUGH THE SEAM, asserted as a census so a
     * NINTH call site added later cannot quietly re-open route two.**
     *
     * This is the cheapest way to cover the eight sites, and it covers the two that no Feature case
     * reaches directly -- `Cart::cart_list_cookie()`'s wholesale arms, the GUEST basket. Those two
     * took the identical one-line swap as the two in `ApiController::cart_list()` that ARE driven
     * end to end, and this is what says so rather than an assumption that they look the same.
     *
     * Enumerating the SAFE spelling rather than hunting the dangerous one, per CLAUDE.md: exactly
     * one file in `app/` may name the engine's method, and every other caller must name the seam.
     * Read with comments stripped, because `PriceExplanation`'s own docblock discusses
     * `Wholesale_Product_price()` by name -- a census that read comments would be satisfied by
     * prose ABOUT the thing it measures, which this repository has hit eight times.
     */
    public function test_every_host_call_into_the_vendored_engine_goes_through_the_seam(): void
    {
        $seam = 'app/Support/Commerce/WholesaleLinePrice.php';
        $direct = [];
        $throughSeam = [];

        foreach ($this->phpFilesUnder('app') as $file) {
            $source = $this->sourceWithoutComments($file);

            if (str_contains($source, 'Wholesale_Product_price') && $file !== $seam) {
                $direct[] = $file;
            }

            if (str_contains($source, 'WholesaleLinePrice::line')) {
                $throughSeam[] = $file;
            }
        }

        $this->assertSame([], $direct, sprintf(
            'these files call the vendored price-list engine DIRECTLY instead of through '
            . '%s, so a blank sale price is charged as 0.00 on whatever surface they serve '
            . '(GAP-346). The seam is the only place that may name the engine.', $seam));

        sort($throughSeam);

        $this->assertSame([
            'app/Http/Controllers/Api/ApiController.php',
            'app/Http/Controllers/ProductController.php',
            'app/Models/Cart.php',
            'app/Services/Commerce/PriceExplanation.php',
        ], $throughSeam,
            'and these are the four host files that reach the price-list engine -- eight call '
            . 'sites: two in Cart::cart_list_cookie() (the GUEST basket), two in '
            . 'ApiController::cart_list(), two in ApiController::addtocart(), two in '
            . 'ProductController::product_price(), plus PriceExplanation. A file ARRIVING here is '
            . 'a new surface that must be driven for the blank-sale-price case; a file LEAVING is '
            . 'a surface that stopped asking the engine at all, which is a bigger change than it '
            . 'looks.');
    }

    /**
     * THE ROOT IS COMPUTED, NOT RESOLVED THROUGH THE CONTAINER -- the same reason
     * `StripsSourceComments` computes its own: this is a plain `PHPUnit\Framework\TestCase`, so no
     * application exists, `app()` returns a bare `Container` and `base_path()` fatals. That fatal
     * HIDES when the whole Unit suite runs, because an earlier booted test leaves an application
     * bound, and appears only when this file is run alone -- which is exactly when somebody is
     * editing it.
     *
     * `dirname(__DIR__, 3)` is `tests/Unit/Commerce` -> `tests/Unit` -> `tests` -> the root.
     *
     * @return list<string>
     */
    private function phpFilesUnder(string $dir): array
    {
        $root = dirname(__DIR__, 3);
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = ltrim(str_replace($root, '', $file->getPathname()), '/');
            }
        }

        return $files;
    }

    /**
     * AND THE VENDORED ENGINE IS STILL UNGUARDED, which is the premise the host seam exists for.
     *
     * Asserted in BOTH directions and deliberately: if a vendor update ever adds the guard, this
     * reddens and somebody reads it -- at which point the seam becomes a no-op worth removing
     * rather than a correction quietly applied twice. It also fails if anybody "fixes" the module
     * in place, which this project forbids.
     */
    public function test_premise_the_vendored_engine_is_still_the_unguarded_one(): void
    {
        $engine = $this->sourceWithoutComments(
            'packages/workdo/WholesaleProduct/src/app/Models/WholesaleProduct.php');

        $this->assertStringContainsString('$product_price = $product->sale_price;', $engine,
            'premise: `Wholesale_Product_price()` still assigns the sale price UNGUARDED, which is '
            . 'why `WholesaleLinePrice` stands in front of it. If this line has changed, the '
            . 'vendored file was either updated upstream -- read it and consider retiring the seam '
            . '-- or edited here, which CLAUDE.md 2 forbids.');

        $this->assertStringNotContainsString('SalePriceBase', $engine,
            'and the guard is NOT in the vendored file: J17 was implemented host-side, as the '
            . 'owner\'s decision requires.');
    }
}
