<?php

namespace App\Support\Reports;

/**
 * THE CALENDAR PERIODS THE REPORT SCREENS NAME, derived ONCE -- GAP-223(a).
 *
 * `ReportController` derived "last month" in five places with `strtotime('-1 month')`, and that
 * expression OVERFLOWS: PHP's relative month arithmetic keeps the day-of-month, so on 31 March it
 * yields 3 March, and `date('Y-m-01', ...)` on that is 1 MARCH. The window is then the WHOLE
 * CURRENT MONTH while `chartPeriodLabels()` -- which already used the correct
 * `'first day of last month'` -- names the previous one. MEASURED over 2024-01-01..2028-12-31
 * (1,827 days): **33 overflow days**, and on every one of them the card's label names a different
 * month from its figures. On 31 December the card reads "Last month (November 2025)" over
 * December's orders.
 *
 * THE LABEL AND THE WINDOW NOW COME FROM THE SAME EXPRESSION, which is the part that makes this a
 * fix rather than a second copy of the same hazard. `lastMonth()` and `lastMonthLabel()` both call
 * `firstDayOfLastMonth()`; there is no way for them to drift because there is nothing to keep in
 * step. The old arrangement was not a typo -- it was two writers reaching for two idioms for the
 * same idea, and one of them was wrong.
 *
 * `days` IS RETURNED WITH THE BOUNDS, AND NOT COMPUTED BY THE CALLER. The handlers build their
 * chart series by looping over the days of the window, and two of them derived the loop bound
 * separately (`(int) date('j', strtotime($end))`, `date('j', strtotime($lastDayOfPreviousMonth))`).
 * A day count derived from a second expression is the same defect one level down: correct dates
 * with a stale bound give a chart whose series is shorter or longer than its axis. One call, three
 * values, no way to disagree.
 *
 * `$now` IS INJECTABLE BECAUSE THE BUG IS ONLY VISIBLE ON 33 DAYS A YEAR AND A TEST CANNOT WAIT
 * FOR THEM. `Carbon::setTestNow()` moves `Carbon::now()` but NOT `date()` or `strtotime()` --
 * measured in this project, and it is why the earlier evidence for this defect had to be a
 * standalone script. Passing a timestamp makes every one of the 1,827 days assertable in the
 * ordinary Unit suite, which is what `CalendarPeriodTest` does.
 */
final class CalendarPeriod
{
    /**
     * The previous calendar month: its first day, its last day, and how many days it has.
     *
     * @param  ?int  $now  a reference timestamp; null means now. Tests pass one; callers do not.
     * @return array{from: string, to: string, days: int}
     */
    public static function lastMonth(?int $now = null): array
    {
        $first = self::firstDayOfLastMonth($now);

        return [
            'from' => date('Y-m-01', $first),
            'to' => date('Y-m-t', $first),
            'days' => (int) date('t', $first),
        ];
    }

    /** How that period is NAMED on screen, from the same expression as its bounds. */
    public static function lastMonthLabel(?int $now = null): string
    {
        return date('F Y', self::firstDayOfLastMonth($now));
    }

    /**
     * THE DAY OR DAYS A CALLER PICKED, resolved ONCE for both the bounds and the label.
     *
     * This arm is the one `lastMonth()` above was not about, and it carried three separate
     * defects that the comment at `firstDayOfLastMonth()` had already named in the abstract --
     * *"a silent `false` would be read by `date()` as the epoch ... zero is the one wrong answer
     * that looks like a right one."* All three measured on 2026-12-17 against the five routes
     * that read `Date`:
     *
     *   (a) `?Date[]=x` answered **HTTP 500 on all five**. `strtotime(array)` is a TypeError in
     *       PHP 8. The F2 review had guarded `ReportController::chartPeriodLabels()` and its
     *       comment says six handlers "stop answering 500 to this" -- true of the LABEL helper,
     *       false of the ROUTE, because every data arm still did a bare `strtotime()`.
     *   (b) `?Date=a to b to c` answered **500 on three of the five**, and the three were exactly
     *       the handlers whose malformed-range branch assigns `$start_date`/`$end_date` while the
     *       query below reads `$form_date`/`$to_date`. The other two assign `$from_date` in both
     *       branches and answered 200 with a one-day window. The 3-versus-2 split is what proves
     *       the cause: it is the variable names, not the parsing.
     *   (c) an ABSENT or unparseable `Date` gave a window of **1 January 1970** under a label
     *       reading "Today (<today>)". Measured: three orders placed today, `/reports-chart` with
     *       no query rendered "No data for this period yet" and ZERO tables, while the same route
     *       with `Date=<today>` rendered two tables holding them. Same day, same data, opposite
     *       answers -- the only difference being whether the caller spelled the day out.
     *
     * WHY THE LABEL IS DERIVED FROM THIS AND NOT BESIDE IT. Fixing only the bounds would have
     * inverted (c) rather than closed it: `strtotime('rubbish')` is also `false`, so a label built
     * separately would have read "01 Jan 1970" over today's figures. `fellBack` is returned for
     * exactly that reason -- it is true when the input named no parseable day, which is the one
     * thing the label needs to know and cannot recover from the dates alone.
     *
     * EVERY PARSEABLE INPUT IS UNCHANGED. A single date, a two-part range, and a range whose
     * parts both parse all resolve to what the previous expressions produced. Only the three
     * shapes above move, and each moves from a 500 or a 1970 window to the day the label names.
     *
     * An unparseable END falls back to the START rather than to today, so `'2026-03-01 to '` is
     * one day on the date the caller typed and not a silent widening to a nine-month window.
     *
     * @param  mixed  $raw  whatever arrived as `Date`; anything but a string is treated as absent.
     * @param  ?int  $now  a reference timestamp; null means now. Tests pass one; callers do not.
     * @return array{from: string, to: string, fellBack: bool, isRange: bool}
     */
    public static function pickedDays(mixed $raw, ?int $now = null): array
    {
        $base = $now ?? time();
        $today = date('Y-m-d', $base);

        /* NOT TRIMMED BEFORE THE RANGE CHECK, and that is not an oversight: `'2026-03-01 to '`
           trims to `'2026-03-01 to'`, which no longer CONTAINS `' to '`, so trimming first
           reclassifies a half-typed range as an unparseable single date and sends it to today.
           Measured while writing this -- the first draft trimmed here and the case for that shape
           went red. The old code did not trim, so the range detection is kept byte-for-byte and
           the parts are trimmed individually in `day()`. */
        $text = is_string($raw) ? $raw : '';

        if (trim($text) === '') {
            return ['from' => $today, 'to' => $today, 'fellBack' => true, 'isRange' => false];
        }

        $isRange = str_contains($text, ' to ');
        $parts = $isRange ? explode(' to ', $text) : [$text];

        $from = self::day($parts[0], $today);

        /* EXACTLY TWO PARTS reads the second; anything else takes the START for both ends -- which
           is what the two handlers that never crashed already did, and is the behaviour this
           restores to the three that did. `> 1` was the first draft and it read `$parts[1]` out of
           a three-part range, i.e. it honoured a window the caller never asked for. */
        $to = self::day(count($parts) === 2 ? $parts[1] : $parts[0], $from);

        return [
            'from' => $from,
            'to' => $to,
            'fellBack' => $from === $today && self::day($parts[0], '') === '',
            'isRange' => $isRange,
        ];
    }

    /** One date, or `$fallback` when the caller's text names no day `strtotime()` can read. */
    private static function day(string $text, string $fallback): string
    {
        $stamp = strtotime(trim($text));

        return $stamp === false ? $fallback : date('Y-m-d', $stamp);
    }

    /**
     * HOW THAT PERIOD IS NAMED, from the same call as its bounds -- the rule this whole class
     * exists to keep. `fellBack` is what distinguishes "the caller asked for no particular day"
     * from "the caller asked for today", which read identically in the dates.
     */
    public static function pickedDaysLabel(array $picked, string $todayWord): string
    {
        $from = date('d M Y', (int) strtotime($picked['from']));
        $to = date('d M Y', (int) strtotime($picked['to']));

        if ($picked['fellBack']) {
            return $todayWord.' ('.$from.')';
        }

        return $from === $to ? $from : $from.' – '.$to;
    }

    /**
     * The one expression. `'first day of last month'` sets the day to 1 BEFORE subtracting the
     * month, so there is no day-of-month to overflow -- which is exactly what `'-1 month'` gets
     * wrong.
     */
    private static function firstDayOfLastMonth(?int $now): int
    {
        $base = $now ?? time();
        $first = strtotime('first day of last month', $base);

        if ($first === false) {
            // Unreachable for any real timestamp, and a silent `false` would be read by `date()`
            // as the epoch -- a window in January 1970, which would quietly report zero orders
            // rather than failing. Zero is the one wrong answer that looks like a right one.
            throw new \RuntimeException(
                'Could not derive the previous calendar month from timestamp '.var_export($base, true).'.'
            );
        }

        return $first;
    }
}
