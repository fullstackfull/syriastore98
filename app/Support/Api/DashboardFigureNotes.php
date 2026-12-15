<?php

namespace App\Support\Api;

use App\Support\Metrics\MetricCaveat;
use App\Support\Reports\ReportFigureNote;

/**
 * `ANA-007`(f) — THE ADMIN APP'S DASHBOARD FIGURES GET A PERIOD, A BASIS AND AN OMISSION FIELD.
 * =================================================================================================
 *
 * Clause (f) is the one limb of `ANA-007` that was about the CONTRACT rather than a screen:
 * *"POST api/admin/dashboard returns products, sales, order, product, recent_order, coupons,
 * orderchart, visitorchart as bare values with no caveat field, no period label and no omission
 * field."* Every merchant-facing web figure had been given a visible definition by then; the Flutter
 * admin app had no field that could carry one.
 *
 * -------------------------------------------------------------------------------------------------
 * A SIBLING KEY, AND **NEVER** A WRAPPER AROUND AN EXISTING ONE
 * -------------------------------------------------------------------------------------------------
 *
 * **MEASURED IN THE SHIPPED CLIENT, AND THIS IS THE PARAGRAPH TO READ BEFORE TIDYING THIS PAYLOAD.**
 * In `StoreSyria_app98`, `lib/core/model/dashboard_model.dart` declares `int? sales;` and assigns it
 * `sales = json['sales'];` — a bare assignment out of a `dynamic` with **no type check**. So:
 *
 *   * `"sales": 12` beside `"figure_notes": {...}` is inert in every installed build, because
 *     `DashboardData.fromJson` reads named keys only and ignores the ones it does not know;
 *   * `"sales": {"value": 12, "basis": "..."}` is a **Dart `TypeError` at parse time** and the
 *     merchant's dashboard stops rendering. The declared types are `int? products`, `int? sales`,
 *     `int? order`; the list keys are `List<...>?` and behave the same way.
 *
 * The app cannot be redeployed alongside the server, so that is a shipped-app crash and not a
 * degradation. **Do not fold these notes into the figures they describe.** If a future change needs
 * a figure to carry its own metadata, it needs a new key, not a new shape for an old one.
 *
 * `Tests\Contract\DashboardFigureNotesContractTest` asserts the key, its four fields and the
 * untouched scalar shape of the figures beside it — because the response-key ratchet is a SUBSET
 * check (`array_diff($published, $present)`), which is exactly why an additive key is safe and also
 * why that ratchet cannot see whether this one is still right.
 *
 * -------------------------------------------------------------------------------------------------
 * ALL FOUR FIELDS, ALWAYS, AND `authoritative: false` STILL SENDS THE VALUE
 * -------------------------------------------------------------------------------------------------
 *
 * `caveats` is spelled `[]` rather than omitted: an absent array and "no caveats" are the same bytes
 * to a client and opposite facts to a merchant, which is the `(int) null === 0` hazard in JSON.
 *
 * And a non-authoritative figure is still SENT. No shipped build reads this flag, so withholding the
 * value would blank a merchant's tile today in order to serve a correctness claim nothing can act on
 * — the `<x-ss.stat>` `Not available` branch exists for a surface that can render it, and this
 * surface cannot yet. The flag is the honest statement; the blanking is the client's decision to
 * make when it is ready to make it.
 *
 * -------------------------------------------------------------------------------------------------
 * ONLY FOR FIGURES THE HANDLER REALLY SERVED
 * -------------------------------------------------------------------------------------------------
 *
 * `Api\DashboardController::dashboard()` gates `products`, `sales` and `order` on `Manage Products`
 * and `Manage Order`/`Show Order`, and the two charts on those and `Manage Store Analytics`. A note
 * for a figure the caller may not read would publish which figures exist to a principal refused the
 * figure itself — a small disclosure, and avoidable for free: {@see self::forServedFigures()} takes
 * the payload that is about to be returned and describes what is in it.
 *
 * NOT `array_keys($payload)` BLINDLY, either: the payload also carries `user`, `store`, `qr-code`,
 * `product`, `recent_order` and `coupons`, which are records and lists rather than figures. Only the
 * five keys this class has a measured definition for are described.
 *
 * -------------------------------------------------------------------------------------------------
 * THE SENTENCES LIVE IN `ReportFigureNote`
 * -------------------------------------------------------------------------------------------------
 *
 * Not here. `ReportFigureNoteIsTheOnlySourceTest` refuses a second copy of a definition anywhere in
 * `app/` or `resources/views/`, and the reason is the measured one: duplication is what let two of
 * the four report screens carry the precision caveat while the other two silently did not. The web
 * `Orders` definition and the app's are now the same string from the same method, which is
 * `ANA-007`(h) held one surface further out.
 *
 * @see \Tests\Contract\DashboardFigureNotesContractTest
 */
final class DashboardFigureNotes
{
    /** The payload key this class adds. Named once, so a test cannot disagree with the handler. */
    public const KEY = 'figure_notes';

    /**
     * The figures this class can describe, and nothing else is described.
     *
     * A key absent from here is a record or a list rather than a figure ({@see the class docblock}),
     * and a key present here but absent from the payload was gated away by a permission.
     */
    public const DESCRIBED = ['products', 'sales', 'order', 'orderchart', 'visitorchart'];

    /**
     * Describe exactly the figures in `$payload`, in the request's locale.
     *
     * @param  array<string, mixed>  $payload  the dashboard response as it is about to be returned
     * @return array<string, array{period: string, basis: string, caveats: list<string>, authoritative: bool}>
     */
    public static function forServedFigures(array $payload): array
    {
        $notes = [];

        foreach (self::DESCRIBED as $key) {
            if (! array_key_exists($key, $payload)) {
                continue;
            }

            $notes[$key] = self::noteFor($key);
        }

        return $notes;
    }

    /** @return array{period: string, basis: string, caveats: list<string>, authoritative: bool} */
    private static function noteFor(string $key): array
    {
        /*
         * THE PERIODS ARE THE HANDLER'S, MEASURED, AND TWO OF THEM ARE NOT A PERIOD AT ALL.
         * `products`, `sales` and `order` carry no date predicate of any kind, so they are
         * all-time counts and saying "this month" would be a false statement beside a true number.
         * The charts' windows are `strtotime('-1 week +1 day')` over 7 iterations and
         * `strtotime('-2 week +0 day')` over 15 -- seven and fifteen DAYS, not a week and a month,
         * which is why these name the number of days rather than the word the handler's own
         * `$arrParam['duration']` uses for them.
         */
        return match ($key) {
            'products' => self::describe(
                __('as it stands now'),
                ReportFigureNote::catalogueProductsCounted(),
            ),
            'sales' => self::describe(
                __('all time'),
                ReportFigureNote::deliveredOrdersCounted(),
            ),
            'order' => self::describe(
                __('all time'),
                /* `ANA-007`(h)'s sentence, reused. See `ReportFigureNote`'s docblock for why. */
                ReportFigureNote::ordersPlaced(),
            ),
            'orderchart' => self::describe(
                __('the last 7 days'),
                ReportFigureNote::dailyOrderCountsCounted(),
            ),
            'visitorchart' => self::describe(
                __('the last 15 days'),
                ReportFigureNote::dailyStoreVisitsCounted(),
            ),
            default => self::describe('', ''),
        };
    }

    /**
     * Build one note. PUBLIC, so the `caveats` and `authoritative` fields can be driven in the
     * states the shipped payload does not currently produce.
     *
     * **EVERY FIGURE ON THIS PAYLOAD CARRIES `caveats: []` TODAY, AND THAT IS A MEASURED STATEMENT
     * RATHER THAN AN UNFINISHED ONE.** It is worth saying plainly, because an empty array reads like
     * a stub. All five are COUNTS with no money, no currency, no cost basis and no join — so not one
     * of `MetricCaveat`'s nineteen sentences is true of them. What each figure needed was a
     * DEFINITION, and those are in `basis`, which is why clause (f) asked for a basis field and a
     * caveat field separately.
     *
     * Attaching one anyway to make the field look exercised would be the defect `ANA-007` is about,
     * one layer in: a caveat beside a figure it is not true of, which a merchant has no way to
     * check. What would populate it is a figure whose problem is a data-quality defect rather than a
     * definition — the cost basis of a margin, a mixed-currency total, an incomplete cancel date.
     * None of those is on this endpoint.
     *
     * So the FIELD is tested rather than the absence: a unit test drives this method with a
     * qualifying caveat and with a blocking one, which is what stops the shape being green by
     * construction when the first real caveat arrives on this payload.
     *
     * @param  list<string>  $caveats  `MetricCaveat` keys, resolved to their sentences here
     * @return array{period: string, basis: string, caveats: list<string>, authoritative: bool}
     */
    public static function describe(string $period, string $basis, array $caveats = []): array
    {
        $blocking = false;
        $messages = [];

        foreach ($caveats as $caveat) {
            if (! MetricCaveat::exists($caveat)) {
                /*
                 * An unknown key is DROPPED rather than printed. A client showing a merchant a raw
                 * `cost_unknown` would be showing them an identifier, and `MetricCaveat::message()`
                 * has no sentence for a key the vocabulary does not hold.
                 */
                continue;
            }

            $messages[] = MetricCaveat::message($caveat);

            if (MetricCaveat::isBlocking($caveat)) {
                $blocking = true;
            }
        }

        return [
            'period' => $period,
            'basis' => $basis,
            /* Spelled out even when empty. See the class docblock on why, and this one on why it is. */
            'caveats' => $messages,
            /*
             * `false` for a BLOCKING caveat only -- a qualifying one means "this number is right,
             * and here is what it does not include". And the value is still SENT beside either.
             * See the class docblock: no shipped build reads this flag, so withholding a figure
             * would blank a merchant's tile today to serve a claim nothing can act on.
             */
            'authoritative' => ! $blocking,
        ];
    }
}
