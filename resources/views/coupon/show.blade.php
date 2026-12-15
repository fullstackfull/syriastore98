@extends('layouts.app')

@section('page-title', __('Coupon Detail'))

@section('action-button')
@endsection

@section('breadcrumb')
    <li class="ss-breadcrumb__item"><a class="ss-breadcrumb__link" href="{{ route('coupon.index') }}">{{ __('Coupon') }}</a></li>
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Coupon Detail') }}</li>
@endsection

@section('content')
<div class="row">
    <div class="col-xl-12">
        {{-- `P05-10` / `GAP-542`. THE `Amount` COLUMN OF THIS LIST SUMS `user_coupons.amount`, which
             is written from the coupon-redemption records. Those records are the subject of
             `P4-F134` (a redemption that is never recorded — under-counts) and `P4-F135` (a
             redemption recorded for a refused coupon — over-counts), so the figure is not
             authoritative. Its two sibling surfaces already say so — `ReportController`'s coupon
             tile via `ReportFigureNote`, and `/analytics` via `MetricCaveat::COUPON_REDEMPTION_UNRELIABLE`
             — and this screen was the one that said nothing. The wording is `MetricCaveat`'s and is
             NOT re-invented here, so the three surfaces say one sentence about one subject and a
             translator has one string. Unlike the coupon LIST's coverage note, this is unconditional:
             `user_coupons.amount` is in the unreliable-records path on every branch. The owner's
             `P4-F134`/`P4-F135` review (`P05-10`) is a separate decision this disclosure does not
             pre-empt — it stops shipping an un-caveated figure, it does not declare one authoritative. --}}
        <p class="ss-muted mb-3">
            {{ __(\App\Support\Metrics\MetricCaveat::message(\App\Support\Metrics\MetricCaveat::COUPON_REDEMPTION_UNRELIABLE)) }}
        </p>
        <x-datatable :dataTable="$dataTable" />
    </div>
</div>
@endsection

{{-- P06-06. THE jsPDF BLOCK THAT USED TO SIT HERE IS GONE, and the reason is worth keeping
     because it was recorded once with the right conclusion and the wrong cause.

     It was the jsPDF demo snippet, at TOP LEVEL in a pushed script: no button, no handler, no
     condition. Every view of this screen called the library's constructor, serialised the whole
     document body and asked for the result in a new window.

     The constructor and method names are deliberately NOT spelled out in this comment. A census
     that reads comments is satisfied -- or, worse, misled -- by prose about the thing it measures,
     and this slice met that mechanism five times in a day: a JS template literal inverted a
     finding, three CSS comments supplied the evidence for a defect that did not exist, a delegated
     binding reported a removed control as present, a Blade comment explaining a gate inflated an
     `@else` count, and the first draft of THIS comment made both files still match a grep for the
     constructor. The test below strips Blade comments anyway, but the cheaper fix is not to write
     the needle.

     `PHASE-06-SUPER-ADMIN-UX.md` §17 left it in place on the grounds that "jsPDF is loaded by
     nothing", so the block merely threw and did nothing. Measured 2026-12-06, that cause is
     wrong in the direction that matters: `partision/footerlink.blade.php` loads
     `public/js/jspdf.umd.min.js`, and `layouts/app.blade.php` includes that partial, so the
     library IS on every admin page. What actually stopped it is the UMD build's namespace -- the
     bundle sets `jsPDF` on a `window.jspdf` object and creates NO bare global -- so the only
     thing between an operator and a PDF window on every page view was the spelling of one
     identifier, and the one-line shim `window.jsPDF = window.jspdf.jsPDF` is a snippet people add
     without thinking.

     The second half of §17's note needs the same correction: it would NOT have popped a PDF.
     `fromHTML` was removed in jsPDF 2.x and is absent from the shipped bundle (measured), so a
     shim would have produced a different thrown error. The block could not work in any
     configuration reachable from this repository -- which is exactly why deleting it is not a
     behaviour change, and why keeping it was a trap rather than a feature.

     The identical block was on `coupon/show.blade.php` too, a MERCHANT screen, which §17 never
     mentioned. Found by censusing the constructor instead of re-reading the one site already
     named. Both are asserted gone, in both directions, by
     `tests/Unit/Ui/CouponPdfLandmineCensusTest`. --}}
