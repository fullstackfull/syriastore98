{{--
    `MKT-001` (d) — WHAT THE `Redemptions` COLUMN BESIDE THIS SENTENCE ACTUALLY COUNTS.

    A COUNT WHOSE BASIS IS NOT STATED IS THE THING `PHASE-05-METRIC-DEFINITIONS.md` EXISTS TO
    PREVENT. "4" means two different things for a store whose redemption record is complete and for
    one whose record starts in November, and the merchant is the only person who can tell which
    they are looking at — so the screen says it rather than leaving them to assume the first.

    THE WORDING IS `MetricCaveat`'s AND IS NOT RE-INVENTED HERE. The analytics screen already says
    these two sentences about this exact subject; saying them differently on this screen would give
    a translator two strings for one claim and a merchant two accounts of one limitation. Only the
    all-time line is new, because `MetricCaveat` has no entry for "nothing is wrong with this
    figure" — a caveat vocabulary should not.

    NOTHING IS COMPUTED HERE. `$redemptionCoverage` arrives resolved from the controller, which is
    the rule `analytics/index.blade.php` states for its own tiles: a Blade that does arithmetic is
    a figure no test covers.

    `Utility::dateFormat()` IS THE SAME CALL THE LIST USES FOR AN EXPIRY DATE, so the two dates on
    this screen are written the same way.
--}}
@php($couponRedemptionCountedFrom = $redemptionCoverage->countedFrom())

<p class="ss-muted mb-3">
    @if ($redemptionCoverage->coverage() === \App\Support\Metrics\CouponRedemptionsByCoupon::ALL_TIME)
        {{ __('Redemptions count every order this store has on record with the coupon applied.') }}
    @elseif ($redemptionCoverage->coverage() === \App\Support\Metrics\CouponRedemptionsByCoupon::FROM)
        {{ \App\Support\Metrics\MetricCaveat::message(\App\Support\Metrics\MetricCaveat::COUPON_REDEMPTION_COVERAGE) }}
        {{ __('Redemptions are counted from :date onwards.', ['date' => \App\Models\Utility::dateFormat($couponRedemptionCountedFrom->toDateString())]) }}
    @else
        {{ \App\Support\Metrics\MetricCaveat::message(\App\Support\Metrics\MetricCaveat::COUPON_REDEMPTION_UNRELIABLE) }}
    @endif
</p>
