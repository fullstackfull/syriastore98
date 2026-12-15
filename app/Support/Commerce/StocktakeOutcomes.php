<?php

namespace App\Support\Commerce;

use App\Services\ProductStockService;

/**
 * `INV-003` — THE ONE VOCABULARY THE STOCKTAKE DOOR SPEAKS.
 * =================================================================================================
 *
 * Every outcome of a count and of an adjustment, each with exactly one sentence, in one file.
 *
 * **WHY A VOCABULARY CLASS RATHER THAN SENTENCES AT THE CALL SITES.** The same lesson this lane
 * paid for at the reserved-stock doors: `StockHoldController::release()` and the API's own release
 * handler were written a day apart and spelled the same refusal two different ways, so a merchant's
 * phone and their browser described one refusal differently -- which is worse than either
 * describing it badly, because the merchant concludes one of the two is broken. The sentences live
 * here and both doors read them; `Inv003StocktakeScreenTest::test_the_refusal_vocabulary_has_one_source`
 * asserts that neither door spells one out.
 *
 * **AND THE SENTENCES ARE DISTINCT BY REASON, NOT BY STATUS.** Every refusal here arrives as the
 * same thing a merchant sees -- a redirect carrying a flash message -- so the sentence is the ONLY
 * thing that distinguishes "that product is not yours" from "there is no such product", and a
 * status code cannot tell two opposite facts apart. The pair that a reader would expect to share a
 * sentence and must not is {@see FIGURE_MOVED} against {@see NOT_ENOUGH_TO_REMOVE}: the first means
 * *count again*, the second means *you are wrong about what you have*.
 */
class StocktakeOutcomes
{
    /** The count was applied and the recorded figure is now what was counted. */
    public const COUNTED = 'counted';

    /** The adjustment was applied. */
    public const ADJUSTED = 'adjusted';

    /** The count agreed with the record. Not a refusal, and not a write either. */
    public const UNCHANGED = ProductStockService::UNCHANGED;

    /** A sale moved the figure between the screen rendering and the submission. */
    public const FIGURE_MOVED = ProductStockService::FIGURE_MOVED;

    /** No product id, or one that names no row anywhere. */
    public const UNKNOWN_PRODUCT = 'unknown_product';

    /** The row exists and belongs to another store. A DIFFERENT fact from the one above. */
    public const FOREIGN_PRODUCT = 'foreign_product';

    /** A variant id that is not that product's. */
    public const UNKNOWN_VARIANT = 'unknown_variant';

    /** No counted figure, a non-numeric one, or a negative one. */
    public const NO_COUNT = 'no_count';

    /** No delta, a non-numeric one, or zero. */
    public const NO_DELTA = 'no_delta';

    /** A removal larger than the recorded figure. */
    public const NOT_ENOUGH_TO_REMOVE = 'not_enough_to_remove';

    /** No adjustment reason, or one outside {@see \App\Services\StockCorrections::ADJUSTMENT_EVENTS}. */
    public const NO_REASON = 'no_reason';

    /**
     * THE GATE REFUSED — and the two below exist for the API door, not for the browser.
     *
     * The web twin answers both of these with `__('Permission denied.')` and
     * `__('No store is selected.')` written at its own `resolveStore()`, which is correct there: a
     * flash message on a redirect to the dashboard is all a browser can say, and the sentence is the
     * whole of the answer. The API door cannot stop at a sentence. It never answers 401 — the
     * shipped app force-clears its session on one — so a gate refusal and a count that disagreed
     * arrive in the SAME envelope (`status: 0`, HTTP 200), and only the `outcome` field tells them
     * apart. A client that could not distinguish them would show *"enter how many units you
     * counted"* to a merchant whose employee simply lacks `Edit Products`.
     *
     * **THE SENTENCES ARE THE WEB TWIN'S OWN, CHARACTER FOR CHARACTER**, which is the point: both
     * are existing keys in `resources/lang/ar.json`, so adding an outcome here adds no untranslated
     * string. A new spelling of *"permission denied"* would be a second Arabic sentence for one fact
     * — exactly what this class exists to prevent.
     */
    public const NOT_AUTHORISED = 'not_authorised';

    /** No store resolved for this principal. See {@see NOT_AUTHORISED} for why these two are here. */
    public const NO_STORE = 'no_store';

    /**
     * THE SENTENCE FOR AN OUTCOME.
     *
     * The `default` arm is a real sentence and not a placeholder: an outcome this file has not been
     * taught is still shown to a merchant, and a blank flash reads as "nothing happened" about a
     * request that may have done something.
     */
    public static function phrase(string $outcome): string
    {
        return match ($outcome) {
            self::COUNTED => 'Your count has been recorded and the stock figure updated.',
            self::ADJUSTED => 'The stock figure has been adjusted.',
            self::UNCHANGED => 'Your count matches the recorded figure, so nothing was changed.',
            self::FIGURE_MOVED => 'The recorded figure changed while you were counting, so nothing was written. Check the new figure and count again.',
            self::UNKNOWN_PRODUCT => 'That product no longer exists.',
            self::FOREIGN_PRODUCT => 'That product is not in your store.',
            self::UNKNOWN_VARIANT => 'That option does not belong to that product.',
            self::NO_COUNT => 'Enter how many units you counted.',
            self::NO_DELTA => 'Enter how many units to add or remove.',
            self::NOT_ENOUGH_TO_REMOVE => 'You do not have that many units to remove.',
            self::NO_REASON => 'Choose why you are adjusting the figure.',
            self::NOT_AUTHORISED => 'Permission denied.',
            self::NO_STORE => 'No store is selected.',
            default => 'That count could not be recorded.',
        };
    }

    /**
     * WHICH OUTCOMES ARE A SUCCESS TO A MERCHANT.
     *
     * {@see UNCHANGED} is in the list and {@see FIGURE_MOVED} is not, which is the distinction worth
     * stating: a count that agreed with the record did the job the merchant came to do and wrote
     * nothing, while a count against a figure that has moved did NOT do the job and must not read
     * like it did. Both wrote no row; only one is an answer.
     */
    public static function isSuccess(string $outcome): bool
    {
        return in_array($outcome, [self::COUNTED, self::ADJUSTED, self::UNCHANGED], true);
    }
}
