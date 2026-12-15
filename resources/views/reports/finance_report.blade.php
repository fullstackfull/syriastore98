@extends('layouts.app')

@section('page-title')
    {{ __('Finance Report') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Finance Report') }}</li>
@endsection

@section('action-button')
    {{-- `MKT-001` (b) -- THE REVERSE DIRECTION. The traceability row: *"No analytics, report or
         finance screen links to any marketing screen. Buildable with no owner decision: it is the
         mirror of (a), one shared partial plus an include."*

         THIS SCREEN HAD NO `action-button` SECTION AT ALL, so the section is created here rather
         than an existing action area reused. The layout yields this section, so a view that
         defines none simply renders no action area -- adding one is additive and changes nothing
         else on the page. The gate is the DESTINATION's own predicate and lives in the partial. --}}
    <div class="text-end d-flex all-button-box justify-content-md-end justify-content-center">
        @include('marketing._marketing_link')
        {{-- `ANA-003`(c). THE DOWNLOAD, CARRYING THE PERIOD THE SCREEN IS SHOWING.
             `$exportQuery` is built in the handler by `AnalyticsPeriod::asAsked()` from NAMED keys
             only -- never a forwarded query string, which would put whatever a caller put in the
             URL into a link the merchant then clicks. It is the period as ASKED rather than as
             resolved, so a request longer than the cap is shortened once, by the export, and the
             file says so; sending resolved dates would produce the right rows and drop that
             sentence. The measured defect both rules come from is quoted in that method.

             AN ANCHOR AND NOT A BUTTON: the export is a GET of a URL, and the gate is the route's.
             The accessible name says WHICH report, because an icon alone does not. --}}
        <a href="{{ route('reports.finance.export', $exportQuery) }}"
           class="btn btn-sm btn-primary btn-icon"
           title="{{ __('Export to CSV') }}" data-bs-toggle="tooltip" data-bs-placement="top">
            <i class="ti ti-file-export" aria-hidden="true"></i>
            <span class="ss-visually-hidden">{{ __('Export :report to CSV', ['report' => __('Finance Report')]) }}</span>
        </a>
    </div>
@endsection

@section('content')
    {{--
        ANA-001 -- FINANCE IN THE REPORTS CENTRE.

        THREE OF OWNER DECISION D2's FOUR FIGURES, under the labels D2 approved and no others. Each
        comes from the assembler `/finance` already uses, so the two screens cannot disagree:
        `FinanceLedgerFigures` for `Payments received` and `Estimated gross profit`,
        `WalletEntitlementFigure` for `Available to withdraw`.

        THE FOURTH, `Order value`, IS DELIBERATELY NOT HERE. It lives on the sales report, where the
        demand figures it belongs beside are, and it is not a ledger figure: putting it on this card
        would invite the comparison D2 exists to prevent -- a merchant reading order value against
        payments received and concluding money is missing, when the difference is unpaid
        cash-on-delivery. The `ANA-005` row records that no single screen yet shows all four, and
        that is still true after this change rather than quietly resolved by it.

        `<x-ss.stat>` NOT A HAND-WRITTEN TILE: it is what carries the stated period, the visible
        caveat associated with its figure by `aria-describedby`, the honest unavailable state for a
        null value, and the bidi isolates that keep `amount CODE` together on an Arabic page.
    --}}
    {{-- ANA-002 / GAP-221. THE PERIOD CONTROL, and one thing about it worth stating where it is
         read rather than only where it is built.

         IT NARROWS TWO OF THE THREE TILES. `Payments received` and `Estimated gross profit` are
         FLOWS -- money that moved on a day -- so a date range narrows them. `Available to
         withdraw` is a BALANCE: a position at an instant, labelled `right now` by its own
         assembler, which takes no window. A date range over a balance would invent a figure
         rather than filter one, which is why the third tile does not move when this form is
         submitted and why its caption keeps saying so.

         The clamp and the refusal are the assembler's, not this form's: ask for a period that
         ends before the ledger's verified records begin and the tile says so in words, with the
         date it could answer from. --}}
    <x-ss.analytics-period-filter
        :action="route('reports.finance')"
        :period-key="$periodKey"
        :period-options="$periodOptions"
        :period-from="$periodFrom"
        :period-to="$periodTo"
        :period-today="$periodToday"
        :period-clamped="$periodClamped" :screen="$periodScreen" :saved-periods="$savedPeriods" />

    <div class="row mb-4">
        <div class="col-12">
            <x-ss.stats :label="__('Financial ledger')">
                {{-- GAP-152: the carrier, not three strings -- see components/ss/figure.blade.php. --}}
                <x-ss.figure :label="__('Payments received')" :figure="$ledgerFigures['payments']" />

                <x-ss.figure :label="__('Estimated gross profit')" :figure="$ledgerFigures['profit']" />

                <x-ss.stat :label="__('Available to withdraw')"
                       :value="$walletFigure['value']"
                       :period="$walletFigure['period']"
                       :hint="$walletFigure['hint']" />
            </x-ss.stats>
        </div>
    </div>

    <div class="row">
        <div class="col-12">
            <div class="card">
                <div class="card-body">
                    {{-- WHY THIS SCREEN HAS NO PERIOD PICKER, said on the screen rather than only in
                         the code. `store_order_financials` has no backfill, so a window reaching back
                         past the record would read zero for months that merely have no row -- which a
                         merchant reads as a business that stopped. The tiles state the period they
                         can vouch for; narrowing it is ANA-002's slice. --}}
                    <p class="ss-stat__hint mb-0">
                        {{ __('These figures cover the period each tile states. The financial record has no history before that date, so an earlier period would read as zero rather than as unknown.') }}
                    </p>
                    <p class="ss-stat__hint mb-0">
                        {{ __('For the full finance screen, including wallet movements and withdrawals, open Finance.') }}
                    </p>
                </div>
            </div>
        </div>
    </div>
@endsection
