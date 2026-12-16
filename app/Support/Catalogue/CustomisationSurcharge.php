<?php

namespace App\Support\Catalogue;

use App\Models\ProductCustomisation;

/**
 * `PRICE-003` / `PRD-004` — THE ONE PLACE A CUSTOMISATION'S SURCHARGE IS RESOLVED AND SUMMED.
 * =================================================================================================
 *
 *     PRD-004  حفظ خيارات التخصيص والسعر في سجل الطلب.
 *              Store the customisation choice and its price in the order record
 *
 * The CHOICE half shipped on 2026-12-05 ({@see CartCustomisationLine}, {@see CustomisationOrderLine}).
 * This is the PRICE half, and it is ONE class because the alternative is two answers to *"what does
 * this line cost"*, which is the thing `J62` forbids and `PRICE-007` had to unpick on a money path.
 *
 * -------------------------------------------------------------------------------------------------
 * A SURCHARGE IS NOT A DISCOUNT LAYER, AND IT MUST NEVER BECOME ONE
 * -------------------------------------------------------------------------------------------------
 *
 * `App\Support\Commerce\DiscountStackPolicy::LAYERS` holds FIVE DISCOUNTS — `price_list_tier`,
 * `flash_sale`, `sale_price`, `product_pricing_rule`, `coupon` — under *"lower rank wins"*: they
 * COMPETE, and exactly one of them decides the unit price. A surcharge does not compete with
 * anything. It is ADDED after the stack has decided, so it is deliberately NOT a sixth layer, is not
 * registered with that policy, and nothing here reads or re-derives a discount.
 *
 * Which means the order of operations is fixed and stated: the stack resolves the unit price, the
 * quantity multiplies it, and the surcharge is added to the resulting LINE. So a SALE never reduces
 * an extra — engraving a name costs the same on a sale item as on a full-price one, which is what a
 * merchant means by "+5.00 to engrave".
 *
 * A COUPON IS NOT A SALE, AND THIS HEADER SAID IT WAS UNTIL 2026-12-16. It claimed the extra was
 * *"never discounted"* and that this was *"the only reading that cannot be gamed by stacking a
 * coupon onto a made-to-order extra"*. The code did the opposite and still does: the coupon is
 * allocated across the basket by `App\Services\Commerce\CouponBasketAllocator` over a line figure
 * that CARRIES the extra, so a 50% coupon on a 40.00 mug with a 5.00 engraving takes 22.50 and a
 * `minimum_spend` of 45.00 is satisfied by engraving a 40.00 basket. That is the conventional
 * reading and the one `PaymentController::processCoupon()` independently takes on the order path,
 * so the CLAIM is corrected rather than the arithmetic — excluding the extra would need a second
 * definition of the basket and would leave the two paths disagreeing. Found by the independent
 * review of this slice; the cart readers' own comment carries the same correction.
 *
 * What the extra genuinely never does is reach the TAX base: see the note at either reader's tax
 * pass, where it is taken out of the figure the band is decomposed from and added back to the
 * charge afterwards.
 *
 * -------------------------------------------------------------------------------------------------
 * TWO PLACES A MERCHANT CAN PUT AN AMOUNT, AND THE PER-OPTION ONE WINS
 * -------------------------------------------------------------------------------------------------
 *
 *   PER OPTION   a third key inside the `options` JSON (`{value, label, surcharge}`) — "Gold leaf
 *                +12.00, silver +4.00". Normalised by {@see CustomisationFieldType::cleanOptions()}
 *                and OMITTED when absent or zero, so every option list written before this feature
 *                serialises byte-identically.
 *   PER FIELD    `product_customisations.surcharge` — "any engraving, +5.00".
 *
 * The per-option amount wins when the chosen option carries one, so a field may hold both: a base
 * charge for the field, overridden by a priced option. Resolved in {@see offeredFor()} and nowhere
 * else, because a second copy of a precedence rule is the hazard this repository keeps measuring.
 *
 * -------------------------------------------------------------------------------------------------
 * THE BASKET READS THE RECORDED SNAPSHOT, NOT THE LIVE OFFER — AND THAT IS A DECISION
 * -------------------------------------------------------------------------------------------------
 *
 * {@see forEntries()} is what the two cart readers call, and it reads the `surcharge` that
 * `ProductCustomisations::put()` wrote onto the answer row when the shopper answered — the THIRD
 * snapshot beside `label_snapshot` and `type_snapshot`. {@see offeredFor()} reads the live offer and
 * is called only at answer time.
 *
 *   * WHAT IT BUYS: the amount shown to the shopper and the amount charged are THE SAME NUMBER, by
 *     construction, because there is only one number. A basket cannot display one surcharge and
 *     bill another.
 *   * WHAT IT COSTS: raising an engraving from 5.00 to 10.00 does not re-price an open basket. The
 *     shopper pays what they were quoted. That is the correct side to err on for a quoted extra and
 *     it is what `carts.product_name_snapshot` already does for the product's own name.
 *
 * The BASE price is still read live on every basket read by `Product::ProductPrice()`. Nothing here
 * changes that.
 *
 * -------------------------------------------------------------------------------------------------
 * STRINGS OF 2 dp, NOT FLOATS, AND THE ARITHMETIC IS IN INTEGER MINOR UNITS
 * -------------------------------------------------------------------------------------------------
 *
 * `0.1 + 0.2 !== 0.3` in binary floating point, and a basket adds a surcharge per line and then
 * compares the total with what the gateway was told. So every amount crosses this class's boundary
 * as a 2-dp STRING and every sum is computed in integer cents. The one place a float appears is the
 * caller's own `$final_price`, which this class never touches — it returns the amount to ADD and
 * lets the caller add it, so there is exactly one addition and it is visible at the call site.
 */
final class CustomisationSurcharge
{
    /** The per-option key inside the `options` JSON, and the column name on both tables. */
    public const KEY = 'surcharge';

    /** Nothing extra, in the form every method here returns. */
    public const NONE = '0.00';

    /**
     * WHAT THE MERCHANT IS OFFERING for one field and one chosen option — the LIVE read.
     *
     * Called at ANSWER TIME only ({@see \App\Services\ProductCustomisations::put()}), never from a
     * basket read. The per-option amount wins over the per-field one; both absent is `'0.00'`.
     *
     * A NEGATIVE AMOUNT IS NOT A DISCOUNT DOOR. `cleanAmount()` refuses anything below zero, so a
     * merchant cannot turn a customisation into a price reduction and route around
     * `DiscountStackPolicy` — which would be a sixth discount layer wearing a surcharge's name, and
     * the one shape this class exists to prevent.
     */
    public static function offeredFor(ProductCustomisation $field, ?string $chosenValue): string
    {
        $perOption = self::optionAmount($field->optionList(), (string) $chosenValue);

        if ($perOption !== null) {
            return $perOption;
        }

        return self::cleanAmount($field->surcharge ?? null) ?? self::NONE;
    }

    /**
     * The amount recorded against one chosen option, or `null` when that option carries none.
     *
     * `null` AND NOT `'0.00'`, because the two are different facts here: "this option costs nothing
     * extra, so fall back to the field's own charge" is what `null` means, and an option that
     * explicitly carries `0.00` is the merchant saying "this one is free even though the field is
     * not". {@see cleanOptions()} omits a zero key, so only the first case is reachable today — the
     * distinction is kept because collapsing it is how a future "free option" would silently charge.
     *
     * @param  list<array{value: string, label: string, surcharge?: string}>  $options
     */
    public static function optionAmount(array $options, string $chosenValue): ?string
    {
        if ($chosenValue === '') {
            return null;
        }

        foreach ($options as $option) {
            if (! is_array($option) || ($option['value'] ?? null) !== $chosenValue) {
                continue;
            }

            return self::cleanAmount($option[self::KEY] ?? null);
        }

        return null;
    }

    /**
     * WHAT TO ADD TO ONE BASKET LINE, given the answers already recorded on it and its quantity.
     *
     * THE ENTRIES ARE THE SNAPSHOT, so this issues NO query: it is handed the array
     * {@see CartCustomisationLine::forLine()} built from rows a `(store_id, cart_id)` lookup had
     * already narrowed to this line. `CustomisationOrderLine`'s own header records why a per-line
     * read from the pivot is wrong after checkout, and the same argument applies before it.
     *
     * PER UNIT TIMES QUANTITY. Two engraved mugs cost two engravings. The quantity is the caller's
     * own `carts.qty`, which `CartController::product_cartlist()` has already refused `0`, `-1`,
     * `2.5` and `'abc'` for (`P01-SEC-14` F1); a non-positive quantity here answers `'0.00'` rather
     * than a negative line, because a negative amount must never leave this class.
     *
     * @param  list<array{label: string, type: string, value: string, file_path: string, surcharge?: string}>  $entries
     */
    public static function forEntries(array $entries, int $qty): string
    {
        if ($qty < 1) {
            return self::NONE;
        }

        $cents = 0;

        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $amount = self::cleanAmount($entry[self::KEY] ?? null);

            if ($amount === null) {
                continue;
            }

            $cents += self::toCents($amount);
        }

        return self::fromCents($cents * $qty);
    }

    /** The per-UNIT sum of the surcharges on one line, for a surface that prints it beside the unit price. */
    public static function perUnitForEntries(array $entries): string
    {
        return self::forEntries($entries, 1);
    }

    /** Does this line carry any surcharge at all? Used to decide whether to print one. */
    public static function isCharged(string $amount): bool
    {
        return self::toCents($amount) > 0;
    }

    /**
     * ONE NORMALISER FOR EVERY DOOR — the merchant's form, the stored column, the stored JSON key
     * and a recorded snapshot all arrive here, because a second copy drifts.
     *
     * `null` for "no amount": absent, empty, non-numeric, negative, or zero-after-rounding. Returning
     * `null` rather than `'0.00'` for a zero is what lets {@see cleanOptions()} OMIT the key, which
     * is what keeps every option list written before this feature byte-identical.
     *
     * NEGATIVE IS REFUSED RATHER THAN CLAMPED. A clamp would store the merchant's `-5` as `0.00` and
     * tell them it saved; `null` means the field keeps whatever it had and the door says why.
     */
    public static function cleanAmount(mixed $raw): ?string
    {
        if ($raw === null || $raw === '' || is_array($raw) || is_bool($raw)) {
            return null;
        }

        if (! is_numeric($raw)) {
            return null;
        }

        $value = round((float) $raw, 2);

        if ($value <= 0.0) {
            return null;
        }

        /* 15,2 on both columns. A merchant typing more than that is refused rather than truncated:
           a truncated amount is a wrong price that looks like a right one. */
        if ($value > 9999999999999.99) {
            return null;
        }

        return number_format($value, 2, '.', '');
    }

    /** A 2-dp string to integer minor units. The only place a monetary string becomes a number. */
    public static function toCents(mixed $amount): int
    {
        if (! is_numeric($amount)) {
            return 0;
        }

        return (int) round(((float) $amount) * 100);
    }

    /** Integer minor units back to the 2-dp string every surface and column expects. */
    public static function fromCents(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
