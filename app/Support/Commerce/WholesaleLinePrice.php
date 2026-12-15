<?php

namespace App\Support\Commerce;

use App\Models\Product;
use App\Models\Tax;

/**
 * `J17` ROUTE TWO — THE HOST-SIDE SEAM OVER THE VENDORED PRICE-LIST ENGINE.
 * =================================================================================================
 *
 * `WholesaleProduct::Wholesale_Product_price()` resolves its no-tier base as
 *
 *     $product_price = $product->sale_price;      // UNGUARDED
 *
 * where the host engine guards the same assignment (`Product::ProductPrice()`,
 * `!empty($product->sale_price) ? … : $product->price`). So with that module active a product whose
 * merchant left the sale price blank was charged **0.00** — with no flash sale, no tier row and no
 * coupon. `GAP-346`; the owner's `J17` decision says to close it.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS IS A SEAM AND NOT A ONE-WORD EDIT
 * -------------------------------------------------------------------------------------------------
 * `packages/workdo/` is vendored and must not be edited (`CLAUDE.md` §2; `LynomiaChat` is the only
 * exemption and this is not it), and the owner's decision says so in its own words. Three
 * host-side alternatives were considered and rejected by measurement rather than by taste:
 *
 *   - **Normalise the model the host passes in.** The engine ignores its own `$product` argument
 *     and re-finds the row itself from `$data['product_id']`, so an in-memory change to the model
 *     the caller holds is discarded. Rejected: it would have looked like a fix and done nothing.
 *
 *   - **An accessor on `Product::sale_price`.** 535 readings of that column across 60 files
 *     include the product CREATE and EDIT forms, so an accessor returning the list price would
 *     show the list price in the sale-price field and the next save would PERSIST it — silently
 *     rewriting merchant data. Rejected outright.
 *
 *   - **Ask the host engine instead when the base is absent.** `Product::ProductPrice()` also
 *     applies the flash sale, which this engine deliberately does not, so substituting it would
 *     decide which discounts apply — that is `J18` and it is undecided. Rejected for exceeding the
 *     decision.
 *
 * What is left, and what this class does: let the vendored engine answer, then correct ONLY the
 * line whose base was the absent `sale_price`, using the host's own `Tax::TaxCount()` — the same
 * call the engine makes on the next line. Every other line is returned byte-for-byte as the engine
 * produced it.
 *
 * **THE REPRODUCED STEP IS PINNED AGAINST THE ENGINE ITSELF**, which is the only reason a copy of
 * its arithmetic is safe here:
 * `J17ZeroSalePriceIsAbsentTest::test_route_two_the_seam_answers_exactly_what_the_module_answers_for_an_equivalent_row`
 * asserts, key by key, that this seam's answer for (`price` 100.00, `sale_price` 0) equals the
 * vendored engine's own answer for (`price` 100.00, `sale_price` 100.00) — two rows that must price
 * identically once `0` means absent. If the engine's non-variant arm ever changes, that reddens
 * rather than this seam quietly charging the old arithmetic.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IT DELIBERATELY LEAVES ALONE
 * -------------------------------------------------------------------------------------------------
 *   - **A matching tier.** The tier arm reads `per_product_price` and never `sale_price`.
 *   - **A variant line.** The variant arm reads `product_variants.price` / `variation_price`.
 *   - **The engine's error paths.** They return a `status`/`message` array or nothing at all, and
 *     the host readers turn that into `?? 0`. That is `GAP-346`'s separate finding, not `J17`'s,
 *     and inventing a price for a refusal would be worse than the zero.
 *   - ~~**The flash sale this engine discards.**~~ **NO LONGER LEFT ALONE — `J18` (owner ruling,
 *     2026-12-03) ordered `GAP-346` completed consistently, and `line()` below now prices a line
 *     with NO matching tier through the host engine's own campaign function. A line WITH a
 *     matching tier is still the module's outright.**
 *
 * It also AUTHORISES NOTHING: like the engine it stands in front of, it prices whatever product id
 * it is handed. `Product` is not in `config/tenancy.php`'s `scoped_models` and carries no effective
 * global scope, so every caller must derive the product from the authenticated principal or from
 * the storefront being served — never from request input. The call sites already do.
 *
 * @see \App\Support\Commerce\SalePriceBase
 * @see \Tests\Feature\Commerce\J17ZeroSalePriceIsAbsentTest
 * @see \Tests\Feature\Commerce\Price002WholesaleTierLayerMeasurementTest
 */
final class WholesaleLinePrice
{
    /**
     * The price-list engine's answer for one cart line, with `J17` applied.
     *
     * The signature mirrors the engine's own — `($product, $data, $store)` — so a call site swaps
     * the class name and nothing else, which keeps the eight readers diff-reviewable.
     *
     * @param  array<string, mixed>  $data  the engine's own request shape: `product_id`, `qty`, `varint`
     * @return array<string, mixed>|null    the engine's array, corrected only where `J17` applies
     */
    public static function line($product, array $data, $store)
    {
        $answer = \Workdo\WholesaleProduct\app\Models\WholesaleProduct::Wholesale_Product_price(
            $product, $data, $store);

        if (! is_array($answer) || ! array_key_exists('final_price', $answer)) {
            // A refusal, or the engine's fall-through NULL. Left exactly as it was: see the
            // docblock — the readers' `?? 0` on an error is GAP-346's finding, not J17's.
            return $answer;
        }

        // The row the ENGINE priced, resolved the way the engine resolves it. Not the `$product`
        // argument: the engine ignores that and re-finds the row from `$data['product_id']`, and a
        // seam that read the argument would correct a different product from the one charged.
        $priced = Product::find($data['product_id'] ?? null);

        if ($priced === null || (int) $priced->variant_product !== 0) {
            return $answer;
        }

        /*
         * `PRICE-002` / `GAP-186` — THE FIRST-PARTY PRICE LIST WINS OVER THE QUANTITY TIER.
         * ==============================================================================
         *
         * Owner decision 2026-12-12 (J18/GAP-346 reservation lifted): the price list is a LAYER of
         * the one engine, not a second engine. BOTH the vendored quantity tier and the first-party
         * list fill `DiscountStackPolicy::LAYER_PRICE_LIST` (rank 1). WITHIN that slot the precedence
         * is DETERMINISTIC and documented: a merchant's deliberate per-product (and per-segment)
         * CONFIGURED LIST outranks the quantity-driven volume tier, because it is the more specific,
         * explicitly-chosen price — not a "lowest price" search (`PRICE-005`), a declared rank.
         *
         * So a configured list, when present for this (store, product) and SHOPPER, REPLACES the
         * line outright: the tier, the sale price and the campaign below do not modify it, exactly as
         * a matching tier replaces them. The shopper's segments are resolved SERVER-SIDE
         * (`auth('customers')`, never request input). OFF BY DEFAULT: with no row the reader answers
         * null and the vendored tier / `J17` / campaign behaviour below is byte-for-byte unchanged.
         * `relinedAt()` taxes the list price through the engine's own `Tax::TaxCount()`, so a
         * list-priced wholesale line matches a list-priced `Product::ProductPrice()` line to the cent.
         */
        $ssListUnit = \App\Support\Commerce\PriceListReader::unitPriceForShopper(
            (int) $store->id, (int) $priced->id, 0
        );

        if ($ssListUnit !== null) {
            return self::relinedAt($ssListUnit, $priced, $answer, $data, $store);
        }

        /*
         * `GAP-346` / `PRICE-001` — THE PRICE LIST GOVERNS ONLY WHERE IT ACTUALLY APPLIES.
         * ==============================================================================
         *
         * AUTHORITY: `docs/development/OWNER-RULINGS-2026-12-03.md` §2 (`J18`), APPROVED —
         * *"**The same basket must produce the same financial result across every supported
         * checkout and payment path.** … Complete `GAP-143` and **`GAP-346`** consistently."*
         * This is `GAP-346`'s main finding, which its register row left owner-gated on `J18` and
         * `J18` has since answered. Development and test implementation only.
         *
         * WHAT WAS MEASURED, and it is a merchant's configured promotion silently not applying:
         * with `WholesaleProduct` active and **no tier rows at all**, the cart readers stop
         * calling `Product::ProductPrice()` and ask the module instead, which knows nothing about
         * flash sales. Driven through `POST /api/{slug}/cart-list` on one 100.00 product with an
         * 80.00 sale price and a 10% campaign:
         *
         *     module OFF   72.00     100.00 -> 80.00 sale -> 72.00 campaign
         *     module ON    80.00     the campaign is DISCARDED, and nothing reports that it was
         *
         * A HIGHER charge than the control, so this is not an auto-pick of the lowest price —
         * `PRICE-005` forbids that and `DiscountStackPolicy` consults a declared priority instead.
         * `LAYER_PRICE_LIST` outranks `LAYER_FLASH_SALE`, and that ordering is unchanged here: a
         * line with a matching quantity tier is still the module's outright, tier price and all
         * (`test_route_two_...` case (b), 5 x 60.00 = 300.00). What changes is the line where NO
         * tier matches, where the price-list layer does not apply at all — so by the same declared
         * priority the next layer down governs, and that layer is the host engine's campaign.
         *
         * THE BASE IS THE ENGINE'S OWN DISCOUNT FUNCTION, NOT AN EXPRESSION OF THIS SEAM'S.
         * `FlashSale::saleDiscount()` is what `ProductController::product_price()` calls, it
         * returns a PRE-TAX figure, and `relinedAt()` then applies `Tax::TaxCount()` exactly as
         * the module's own non-variant arm does. Handing `Product::ProductPrice()`'s answer here
         * instead would apply the band TWICE, which is `GAP-143`/`S21.4` — the defect the other
         * half of this very ruling exists to close.
         *
         * AND IT RE-LINES ONLY WHERE THE FIGURE REALLY MOVES. For a genuine sale price with no
         * campaign, `saleDiscount()` returns its argument unchanged, the two bases agree, and the
         * engine's answer is returned untouched — so `J17`'s existing early return is preserved
         * rather than replaced by an arithmetic that merely ought to agree with it.
         */
        if (self::tierMatches($priced, $data)) {
            return $answer;
        }

        $ssEngineBase = SalePriceBase::baseFor($priced);
        $ssGovernedBase = (float) \App\Models\FlashSale::saleDiscount(
            $store, $priced, $priced->id, 0, $ssEngineBase
        );

        if (SalePriceBase::present($priced->sale_price)
            && abs($ssGovernedBase - $ssEngineBase) < 0.000001) {
            return $answer;
        }

        return self::relinedAt($ssGovernedBase, $priced, $answer, $data, $store);
    }

    /**
     * Does a quantity tier match this line?
     *
     * @param  array<string, mixed>  $data
     */
    private static function tierMatches(Product $product, array $data): bool
    {
        return self::tierApplies($product, (int) ($data['qty'] ?? 1));
    }

    /**
     * Does a quantity tier cover `$qty` for this product?  `PRICE-002`'s eligibility, in one place.
     *
     * Read with the engine's own model and its own predicate — `where('product_id', …)` and
     * `$qty >= min_qty && $qty <= max_qty` — so "a tier applies" is the ENGINE's answer and not a
     * second opinion. The engine `break`s on the first match, which makes "any row matches"
     * equivalent.
     *
     * PUBLIC SINCE owner Decision 4, and only because a SECOND caller needs the same answer:
     * `DiscountStackPolicy::higherPriorityLayersFor()` has to know whether a line is priced at its
     * declared quantity-tier basis before it can decide whether a coupon may reach it. A copy of
     * the comparison there is how the suppression and the price come to disagree about whether a
     * tier applied — the error direction that withholds a shopper's coupon for a discount the
     * engine never gave them. `line()` above still asks through `tierMatches()`, so there is one
     * predicate and two callers rather than two predicates.
     *
     * NO MODULE TEST HERE, deliberately. `class_exists` only says the class is loaded; whether the
     * price-list engine GOVERNS a store is `PriceExplanation::engineFor()`'s question, and the
     * caller asks it. Answering it here too would put the module gate in two places.
     */
    public static function tierApplies(Product $product, int $qty): bool
    {
        $wholesale = \Workdo\WholesaleProduct\app\Models\WholesaleProduct::class;

        if (! class_exists($wholesale)) {
            return false;
        }

        foreach ($wholesale::where('product_id', $product->id)->get() as $tier) {
            if ($qty >= $tier->min_qty && $qty <= $tier->max_qty) {
                return true;
            }
        }

        return false;
    }

    /**
     * The engine's own non-variant line, recomputed at `$base`.
     *
     * Deliberately a transcription of the engine's `variant_product == 0` arm rather than an
     * improvement of it: the same `Tax::TaxCount()` call, the same keys, the same mapping of
     * `original_price` onto `sub_total` and `product_original_price`. Anything "tidied" here would
     * make this seam charge a different number from the engine it replaces for one input, which is
     * the whole failure mode it exists to avoid.
     *
     * @param  array<string, mixed>  $answer  the engine's own answer, for keys this does not own
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function relinedAt(float $base, Product $product, array $answer, array $data, $store): array
    {
        $qty = $data['qty'] ?? 1;

        $data['store_id'] = $store->id;
        $data['product_tax_id'] = $product->tax_id;
        $data['sub_total'] = $base * $qty;
        $data['product_original_price'] = $base * $qty;

        $cart_array = Tax::TaxCount($data);

        $answer['currency'] = $cart_array['currency'];
        $answer['sub_total'] = $cart_array['original_price'];
        $answer['product_original_price'] = $cart_array['original_price'];
        $answer['variant_id'] = 0;
        $answer['original_price'] = $cart_array['original_price'];
        $answer['final_price'] = $cart_array['final_price'];
        $answer['final_price_text'] = currency_format_with_sym($cart_array['final_price'], $store->id);
        $answer['currency_name'] = $cart_array['currency_name'];
        $answer['total_tax_price'] = $cart_array['total_tax_price'];

        return $answer;
    }
}
