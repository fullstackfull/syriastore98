{{--
    The customer-report body, re-rendered by AJAX each time the period changes.
    =============================================================================================

    PRD-001 — EVERY FIGURE CARRIES ITS PERIOD. This partial used to render
    `<h5><b>{{ $totaluser }} {{ __('orders') }}</b></h5>`: a bare number over three charts, with
    the selected window shown only as a pressed-looking button at the top of the page. Switch
    from "This year" to "Last 7 days" and the number changes with nothing beside it saying so,
    which is exactly the reading PRD-001 exists to stop. `$periodLabel` is derived in
    `ReportController::chartPeriodLabels()` from the same input the data was built from.

    AND THE CHARTS ARE NOW READABLE. The three ApexCharts here had no accessible representation
    of any kind — no table, no summary, not even a `role="img"` label — so a merchant using a
    screen reader got three empty divs. `<x-ss.bar-chart>` draws the same comparison and ships
    the numbers as a real `<table>` with a caption and `scope` on both axes, which is also how
    the dashboard's weekly chart works (P2-02-8). One chart mechanism, not two.
--}}

{{--
    ANA-007(g) — THESE FOUR TILES DISCLOSED NOTHING, while the two charts beneath them both carried
    a `:note`. So the screen explained its SERIES and said nothing about the four numbers a merchant
    reads first. Every sentence here is read from `App\Support\Reports\ReportFigureNote` rather than
    written out, because one literal duplicated across four report blades is what let two of them
    carry the precision caveat while the other two silently did not, and
    `ReportFigureNoteIsTheOnlySourceTest` refuses a second copy.

    NO FIGURE MOVES. Every `:value` here is byte-identical to what it was; what is added is what
    each number is and, on the fourth, which rows it leaves out.
--}}
<div class="col-12">
    <x-ss.stats>
        {{-- The same definition as `/analytics`' `Orders` tile and the sales card's, which is what
             ANA-007(h) settled: one sentence for one word naming one quantity, on every screen that
             prints it. A third wording here would be the drift (h) closed. --}}
        <x-ss.stat :label="__('Orders')"
                   :value="number_format($totaluser)"
                   :period="$periodLabel"
                   :hint="\App\Support\Reports\ReportFigureNote::ordersPlaced()" />

        {{-- These two are `orders.is_guest`, and the labels invite a reading the column does not
             support -- a merchant-recorded order is ALWAYS on the registered side, and a guest order
             can name a real account. Measured per writer in `ReportFigureNote::guestFlagSplit()`. --}}
        <x-ss.stat :label="__('From registered customers')"
                   :value="number_format($customer)"
                   :period="$periodLabel"
                   :hint="\App\Support\Reports\ReportFigureNote::guestFlagSplit()" />

        <x-ss.stat :label="__('From guests')"
                   :value="number_format($guest)"
                   :period="$periodLabel"
                   :hint="\App\Support\Reports\ReportFigureNote::guestFlagSplit()" />

        {{-- THE TILE THAT OMITS ROWS. It counts only customers with a recorded registration date;
             the chart below draws those AND the undated ones as a second series, so the chart's own
             note would be a false sentence here. The omission is stated by COUNT, and only when
             there is something to state -- an "excluded: 0" on a clean store reads as a defect
             report about nothing, which is the guard every omission line in
             `MerchantAnalyticsFigures` already uses. --}}
        <x-ss.stat :label="__('New customer sign-ups')"
                   :value="number_format($customer_total)"
                   :period="$periodLabel"
                   :hint="\App\Support\Reports\ReportFigureNote::signUpsCounted()
                       . (((int) ($undatedCustomerTotal ?? 0)) > 0
                           ? ' ' . \App\Support\Reports\ReportFigureNote::undatedCustomersExcluded((int) $undatedCustomerTotal)
                           : '')" />
    </x-ss.stats>

    {{-- "Order count", not "sales" or "revenue": these series count ORDERS, whatever their
         value or status, and naming them anything richer would be the claim PRD-001 forbids. --}}
    <x-ss.card :title="__('Orders placed')"
               :note="__('Counts every order placed in the period, whatever its status or value. Not revenue.')"
               class="mt-3">
        <x-ss.bar-chart
            :labels="$monthList"
            :values="$userTotal"
            :values2="$guestTotal"
            :title="__('Orders placed')"
            :value-label="__('Registered customers')"
            :value-label2="__('Guests')"
            :column-label="$columnLabel"
            :period="$periodLabel" />
    </x-ss.card>

    <x-ss.card :title="__('New sign-ups')"
               :note="__('Counts accounts registered, and guests seen for the first time, in the period.')"
               class="mt-3">
        <x-ss.bar-chart
            :labels="$monthList"
            :values="$registerTotal"
            :values2="$newguestTotal"
            :title="__('New sign-ups')"
            :value-label="__('Registered customers')"
            :value-label2="__('Guests')"
            :column-label="$columnLabel"
            :period="$periodLabel" />
    </x-ss.card>
</div>
