@extends('layouts.app')

@section('page-title')
    {{ __('Finance') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">
        {{ __('Finance') }}
    </li>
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
    </div>
@endsection

@push('styles')
<style>
    .finance-tabs .nav-link {
        padding: 0.5rem 1.25rem !important;
        font-size: 0.9rem !important;
        font-weight: 600 !important;
        color: #6c757d !important;
        border-radius: 0.5rem !important;
        transition: all 0.2s ease-in-out !important;
        margin: 0 0.25rem !important;
    }
    .finance-tabs .nav-link:hover {
        background-color: #f8f9fa !important;
        color: #495057 !important;
        transform: translateY(-1px);
    }
    .finance-tabs .nav-link.active {
        background-color: #0d6efd !important;
        color: #ffffff !important;
        box-shadow: 0 4px 6px rgba(13, 110, 253, 0.25) !important;
    }
    .finance-tabs .nav-link i {
        font-size: 1rem !important;
    }
    /* تنسيق خاص لحقل البحث الذكي */
    .smart-search-label {
        font-size: 0.8rem;
        text-transform: uppercase;
        letter-spacing: 0.5px;
    }
</style>
@endpush

@section('content')

{{-- الإحصائيات والأزرار العلوية --}}
{{-- P2.5-WAVE-24: two scoped hooks, so the phone rules do not have to target `.d-flex.gap-2` or
     `.col-xl.col-md-6`, which appear all over the admin. MEASURED at 320x568 before them: these
     four buttons stacked one per line at four different widths (199, 148, 170, 206) for 196px, and
     the five stat cards below them stacked at 102px each, putting the first ledger row at y=2131
     on a 568px screen. --}}
<div class="row ss-finance-overview">
    <div class="d-flex gap-2 mb-3 flex-wrap ss-finance-actions">
        
        {{-- ✅ زر طلب السحب --}}
        {{-- D-29, ruled 2026-12-06: a lapsed verification restricts withdrawals and nothing else.
             The button is hidden rather than disabled, because a disabled control a merchant cannot
             act on invites the guess that the balance is gone; the sentence below says what is
             paused, what is not, and what to do. THIS IS NOT THE CONTROL -- the handler refuses an
             arriving POST whatever this renders, which is the ruling's own instruction and the
             reason the test drives the door and not the markup. --}}
        @if(auth()->user()->isAbleTo('Request Finance Withdrawal') && ! ($kycWithdrawalsBlocked ?? false))
        <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#withdrawalModal">
            <i class="ti ti-wallet me-1"></i> {{ __('Request Withdrawal') }}
        </button>
        @endif

        {{-- ✅ زر إضافة الرصيد --}}
        @if(auth()->user()->isAbleTo('Add Finance Balance'))
        <button type="button" class="btn btn-success" data-bs-toggle="modal" data-bs-target="#addBalanceModal">
            <i class="ti ti-plus me-1"></i> {{ __('Add Balance') }}
        </button>
        @endif

        {{-- ✅ زر خصم الرصيد --}}
        @if(auth()->user()->isAbleTo('Deduct Finance Balance'))
        <button type="button" class="btn btn-danger" data-bs-toggle="modal" data-bs-target="#deductBalanceModal">
            <i class="ti ti-minus me-1"></i> {{ __('Deduct Balance') }}
        </button>
        @endif

        {{-- ✅ رابط طلبات السحب --}}
        @if(auth()->user()->isAbleTo('View Finance Withdrawal Requests'))
        <a href="{{ route('finance.withdrawals') }}" class="btn btn-dark">
            <i class="ti ti-list me-1"></i> {{ __('Withdrawal Requests') }}
        </a>
        @endif

    </div>

    {{-- D-29. What a lapse costs, said on the money screen itself. The refusal sentence is built in
         `KycWithdrawalRestriction::refusalMessage()` and not here, because the verification screen
         says the same thing and a second copy of a money refusal's wording is how one surface comes
         to promise something the door does not do. --}}
    @if ($kycWithdrawalsBlocked ?? false)
        <div class="col-12">
            <x-ss.card :title="__('Withdrawals are paused')">
                <p class="mb-0">{{ $kycWithdrawalRefusal }}</p>
            </x-ss.card>
        </div>
    @elseif (($kycWithdrawalNotices ?? collect())->isNotEmpty())
        <div class="col-12">
            <x-ss.attention :title="__('Verification expires soon')" severity="warning">
                @foreach ($kycWithdrawalNotices as $ssKycNotice)
                    <x-ss.attention-item
                        :count="optional($ssKycNotice->expires_on)->toDateString()"
                        :text="__(':kind expires then. Withdrawals will be paused until a current document is approved; selling and payments into your balance will carry on.', ['kind' => \App\Services\Kyc\KycAuthority::label($ssKycNotice->authority)])"
                        :href="route('kyc.index')"
                        :action="__('Upload a document')" />
                @endforeach
            </x-ss.attention>
        </div>
    @endif

    {{-- بطاقات الإحصائيات --}}
    {{-- D2 + GAP-222: THE LABELS SAY WHAT THE FIGURES ARE, AND THE FIGURES SAY WHICH MONEY THEY ARE IN.
         All five are columns of the SAME `store_wallets` row and were all printed as bare decimals. The
         first is owner decision D2's third figure: `available_balance` is a RUNNING balance -- what the
         merchant may withdraw now. It has no period and is not revenue; a merchant who withdraws their own
         earnings would otherwise read that sales had fallen.

         THE CURRENCY IS THE WALLET'S, NOT THE PAGE'S. `store_wallets.currency_code` is written once when
         the wallet is provisioned, from `defult_currancy`, and nothing rewrites it when that setting later
         changes -- so a store that switched currency keeps a wallet holding the old one. Nothing here
         converts: when the two disagree the hint says so and both codes stand.

         ONE GRID, NOT FIVE CARDS. `<x-ss.stat>` is what gives a figure a stated period, a visible caveat
         and the bidi isolates that keep `amount CODE` together on an Arabic page, and `.ss-stat` needs its
         `.ss-stats` parent for the grid and hairlines. The caveat is carried once, by the tile it qualifies,
         rather than repeated five times on one card. --}}
    <div class="col-12 mb-4">
        <x-ss.stats :label="__('Wallet')">
            <x-ss.stat :label="__('Available to withdraw')"
                   :value="$walletFigure['value']"
                   :period="$walletFigure['period']"
                   :hint="$walletFigure['hint']" />

            @foreach ($walletFigure['siblings'] as $siblingLabel => $siblingValue)
                <x-ss.stat :label="__($siblingLabel)"
                       :value="$siblingValue"
                       :period="$walletFigure['period']" />
            @endforeach
        </x-ss.stats>
    </div>
</div>

{{-- P5-16 / D1 + D2 -- the two LEDGER figures, each with its period stated and its limits visible.
     `$ledgerFigures` is built by App\Support\Metrics\FinanceLedgerFigures from the metric layer over
     the period `LedgerCoverage` can vouch for: `store_order_financials` has no backfill, so an earlier
     window would read zero for months that simply have no record, and a merchant would read that as
     a business that stopped. The start date is stated instead. `value` of null renders as "Not
     available" -- never as a zero. --}}
<div class="row mb-4">
    <div class="col-12">
        <x-ss.stats :label="__('Financial ledger')">
            {{-- GAP-152: `<x-ss.figure>` TAKES THE CARRIER, SO THERE IS NO `hint` TO FORGET. Spelled
                 as three strings, this tile rendered `EXCLUDES_PAYMENT_FEES` -- which
                 `StoreRevenueMargin` attaches to every margin figure -- nowhere at all. --}}
            <x-ss.figure :label="__('Payments received')" :figure="$ledgerFigures['payments']" />

            <x-ss.figure :label="__('Estimated gross profit')" :figure="$ledgerFigures['profit']" />
        </x-ss.stats>

        {{-- ANA-007(d). THE ONE DEDICATED DATA-QUALITY SCREEN IN THE PRODUCT, WHICH NOTHING
             LINKED TO. `/finance/unreconciled-captures` lists payments a gateway reports as
             captured that no order can be matched to, and until 2026-11-22 it was reachable only
             by typing the URL: measured, zero references in resources/views/ and zero in
             config/merchant-navigation.php. A screen a merchant cannot find shows them nothing,
             which for a requirement about SHOWING data quality is the same as absent.

             THE GATE IS THE ROUTE'S OWN QUESTION. `finance.permission:View Finance Dashboard`
             resolves `Gate::allows('finance', ...)` (AuthServiceProvider:109-123), which admits
             the platform operator before consulting Laratrust. `@can('finance', ...)` asks that
             same gate; `@permission(...)` would be `isAbleTo()` alone and would hide the link
             from the operator the route admits. CLAUDE.md's "@can is always false" rule is about
             Laratrust permissions used as gates, not about an explicitly defined Gate ability --
             checked before relying on it. --}}
        @can('finance', 'View Finance Dashboard')
            <p class="mt-2 mb-0">
                <a href="{{ route('finance.unreconciled.captures') }}" class="ss-link">
                    {{ __('Review unmatched payments') }}
                </a>
                <span class="ss-muted d-block">
                    {{ __('Payments a gateway reported as captured that no order could be matched to.') }}
                </span>
            </p>
        @endcan
    </div>
</div>

{{-- إحصائيات المخزون --}}
<div class="row mb-4">
    <div class="col-md-3">
        <div class="card">
            <div class="card-body">
                <div class="text-muted">{{ __('Inventory Units') }}</div>
                <h4 class="mb-0">{{ number_format($inventoryUnits) }}</h4>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card">
            <div class="card-body">
                <div class="text-muted">{{ __('Inventory Capital') }}</div>
                <h4 class="mb-0">{{ number_format($inventoryCost, 2) }}</h4>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card">
            <div class="card-body">
                <div class="text-muted">{{ __('Inventory Retail Value') }}</div>
                <h4 class="mb-0">{{ number_format($inventoryRetailValue, 2) }}</h4>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card">
            <div class="card-body">
                <div class="text-muted">{{ __('Potential Profit') }}</div>
                {{-- THE TONE IS ON THE SPAN, NOT ON THE <h4>, AND THAT IS NOT A STYLE CHOICE.
                     `style-dark.css:29442` and `rtl-style-dark.css:29398` declare
                     `h1,h2,h3,h4,h5,h6 { color: var(--bs-white) !important; }`. An !important on
                     an element selector beats an ordinary class rule, so with the tone on the
                     <h4> this figure rendered WHITE in dark mode -- measured in Chromium at
                     rgb(255,255,255), 14.25:1, with `.ss-money--credit` matched and overridden.
                     Readable, but the sign was no longer in the colour, and the repair was a
                     silent no-op here while the light theme looked fixed. The two light sheets
                     carry no such rule, which is why only dark mode was affected.
                     A <span> is not a heading, so the host rule cannot reach it and the design
                     system wins with no !important of its own. --}}
                <h4 class="mb-0">
                    <span class="ss-money {{ $inventoryPotentialProfit >= 0 ? 'ss-money--credit' : 'ss-money--debit' }}">
                        {{ number_format($inventoryPotentialProfit, 2) }}
                    </span>
                </h4>
            </div>
        </div>
    </div>
</div>

{{-- P5-10 / ANA-006 -- "do NOT claim precise profitability when cost or fee data is missing".

     `products.cost_price` is `decimal(15,2) NOT NULL DEFAULT 0.00`, so a cost nobody entered
     reads 0.00 and is indistinguishable from a product that genuinely cost nothing. Every such
     product hands its WHOLE retail value to Potential Profit with nothing subtracted.

     The numbers are MEASURED in the same pass that builds the tiles, so this names how many
     products and exactly how much is exposed instead of saying "some data may be missing", and
     it disappears by itself once cost is filled in. `ss-attention` states the reason a caveat
     must not be permanent furniture; the same reasoning applies here.

     `.ss-help` is used rather than a hand-rolled box because it is built from DS tokens
     (`--ss-info-bg` / `--ss-info-fg`, ratcheted by CI's token-contrast gate) and its accent uses
     `border-inline-start`, so it flips correctly in Arabic RTL without a second rule. --}}
{{-- GAP-152 / P05-04. THE SENTENCES ARE NO LONGER CHOSEN HERE.

     `$inventoryDisclosure` is a `CaveatedFigure::forFigures()` built in the controller from
     `StoreInventoryValuation`'s own caveat list, and its `hint()` is composed FROM that list -- so
     every caveat the valuation attaches is stated, and a new one arrives here without this file
     changing. Measured before this: the view printed the cost sentence from three numbers and the
     valuation's OTHER caveat, `MONEY_FLOAT_PRECISION` (the retail columns are `double`, measured on
     MariaDB), reached no surface in the product at all.

     The cost sentence is unchanged and under the same translation key; it moved into the controller
     so the carrier knows it is the answer to `COST_UNKNOWN` -- §16 requires this surface to answer
     that caveat itself, because the vocabulary's wording is written for §8's per-ORDER margin and
     this screen counts PRODUCTS.

     THE TITLE STAYS CONDITIONAL and the box does not. The title is an attention cue for the cost
     gap -- `ss-attention`'s rule is that a caveat must not be permanent furniture -- while the
     precision statement is permanently true and §11 rule 5 says a known gap is displayed.
     `FinanceInventoryValuationTest` pins the title's absence when there is nothing to disclose. --}}
<div class="row mb-4">
    <div class="col-12">
        <div class="ss-help">
            @if ($inventoryDisclosure->hasCaveat(\App\Support\Metrics\MetricCaveat::COST_UNKNOWN))
                <p class="ss-help__title">{{ __('Potential Profit is not precise') }}</p>
            @endif
            {{ $inventoryDisclosure->hint() }}
        </div>
    </div>
</div>

{{-- نظام Tabs المحسن --}}
<div class="card">
    {{-- `bg-white` REMOVED (P2.5-WAVE-31). Bootstrap's utility is `!important` and has no dark
                             arm, so this header rendered 1145x55 of PURE WHITE on the dark page -- measured
                             lum 1.00. `.card-header`'s own `var(--bs-card-cap-bg)` already follows the theme,
                             which is why removing the utility is the fix and an override would not be. --}}
                        <div class="card-header border-bottom-0 pt-3 pb-0">
        <ul class="nav nav-pills finance-tabs justify-content-center gap-2" id="financeTabs" role="tablist">
            <li class="nav-item" role="presentation">
                <button class="nav-link active" 
                        id="transactions-tab" 
                        data-bs-toggle="pill" 
                        data-bs-target="#transactions" 
                        type="button" 
                        role="tab" 
                        aria-controls="transactions" 
                        aria-selected="true">
                    <i class="ti ti-exchange me-2"></i>
                    {{ __('Financial Transactions') }}
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" 
                        id="orders-tab" 
                        data-bs-toggle="pill" 
                        data-bs-target="#orders" 
                        type="button" 
                        role="tab" 
                        aria-controls="orders" 
                        aria-selected="false">
                    <i class="ti ti-shopping-cart me-2"></i>
                    {{ __('Order Financial Records') }}
                </button>
            </li>
        </ul>
    </div>

    <div class="card-body pt-3">
        <div class="tab-content" id="financeTabsContent">
            
            {{-- Tab 1: Financial Transactions --}}
            <div class="tab-pane fade show active" id="transactions" role="tabpanel" aria-labelledby="transactions-tab">
                <div class="card border-0 shadow-sm">
                    <div class="card-body">
                        <h5 class="card-title mb-3">{{ __('Financial Transactions') }}</h5>
                        
                        {{-- 🔍 نموذج البحث الذكي + الفلاتر القديمة --}}
                        <form method="GET" action="{{ route('finance.index') }}" id="smartSearchForm" class="mb-4">
                            
                            {{-- الصف الأول: البحث الذكي --}}
                            <div class="row align-items-end g-3 mb-3">
                                <div class="col-md-3">
                                    <label class="form-label fw-bold text-muted smart-search-label" for="searchField">
                                        <i class="ti ti-filter me-1"></i> {{ __('Search By Field') }}
                                    </label>
                                    <select name="search_field" id="searchField" class="form-select">
                                        <option value="">{{ __('Select a field...') }}</option>
                                        <option value="id" {{ request('search_field') == 'id' ? 'selected' : '' }}>{{ __('ID') }}</option>
                                        <option value="created_at" {{ request('search_field') == 'created_at' ? 'selected' : '' }}>{{ __('Date') }}</option>
                                        <option value="type" {{ request('search_field') == 'type' ? 'selected' : '' }}>{{ __('Type') }}</option>
                                        <option value="description" {{ request('search_field') == 'description' ? 'selected' : '' }}>{{ __('Description') }}</option>
                                        <option value="currency_code" {{ request('search_field') == 'currency_code' ? 'selected' : '' }}>{{ __('Currency') }}</option>
                                        <option value="credit" {{ request('search_field') == 'credit' ? 'selected' : '' }}>{{ __('Credit') }}</option>
                                        <option value="debit" {{ request('search_field') == 'debit' ? 'selected' : '' }}>{{ __('Debit') }}</option>
                                        <option value="balance_before" {{ request('search_field') == 'balance_before' ? 'selected' : '' }}>{{ __('Balance Before') }}</option>
                                        <option value="balance_after" {{ request('search_field') == 'balance_after' ? 'selected' : '' }}>{{ __('Balance After') }}</option>
                                        <option value="status" {{ request('search_field') == 'status' ? 'selected' : '' }}>{{ __('Status') }}</option>
                                    </select>
                                </div>

                                <div class="col-md-7" id="searchValueContainer" style="display: {{ request('search_field') ? 'block' : 'none' }};">
                                    <label class="form-label fw-bold text-muted smart-search-label" for="searchValue">
                                        <i class="ti ti-pencil me-1"></i> {{ __('Search Value') }}
                                    </label>
                                    <div id="searchInputContainer">
                                        <!-- يتم ملؤه بواسطة JavaScript -->
                                    </div>
                                </div>

                                <div class="col-md-2" id="searchButtonContainer" style="display: {{ request('search_field') ? 'block' : 'none' }};">
                                    <button type="submit" class="btn btn-primary w-100 d-flex align-items-center justify-content-center" style="height: 42px;">
                                        <i class="ti ti-search" style="font-size: 1.2rem; color: #ffffff;"></i>
                                    </button>
                                </div>
                            </div>

                            {{-- الصف الثاني: الفلاتر القديمة (محفوظة كما هي) --}}
                            <div class="row align-items-end g-3">
                                <div class="col-md-3">
                                    <label class="form-label fw-bold" for="financeFromDate">{{ __('From Date') }}</label>
                                    <input type="date" name="from_date" id="financeFromDate" class="form-control" value="{{ request('from_date') }}">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label fw-bold" for="financeToDate">{{ __('To Date') }}</label>
                                    <input type="date" name="to_date" id="financeToDate" class="form-control" value="{{ request('to_date') }}">
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label fw-bold" for="financeType">{{ __('Type') }}</label>
                                    <select name="type" id="financeType" class="form-control">
                                        <option value="">{{ __('All') }}</option>
                                        <option value="sale" {{ request('type') == 'sale' ? 'selected' : '' }}>{{ __('Sale') }}</option>
                                        <option value="manual_deposit" {{ request('type') == 'manual_deposit' ? 'selected' : '' }}>{{ __('Deposit') }}</option>
                                        <option value="manual_withdrawal" {{ request('type') == 'manual_withdrawal' ? 'selected' : '' }}>{{ __('Withdrawal') }}</option>
                                        <option value="refund" {{ request('type') == 'refund' ? 'selected' : '' }}>{{ __('Refund') }}</option>
                                        <option value="commission" {{ request('type') == 'commission' ? 'selected' : '' }}>{{ __('Commission') }}</option>
                                        <option value="adjustment" {{ request('type') == 'adjustment' ? 'selected' : '' }}>{{ __('Adjustment') }}</option>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label fw-bold" for="financeStatus">{{ __('Status') }}</label>
                                    <select name="status" id="financeStatus" class="form-control">
                                        <option value="">{{ __('All') }}</option>
                                        <option value="completed" {{ request('status') == 'completed' ? 'selected' : '' }}>{{ __('Completed') }}</option>
                                        <option value="pending" {{ request('status') == 'pending' ? 'selected' : '' }}>{{ __('Pending') }}</option>
                                        <option value="cancelled" {{ request('status') == 'cancelled' ? 'selected' : '' }}>{{ __('Cancelled') }}</option>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <button type="submit" class="btn btn-primary w-100">
                                        <i class="ti ti-filter me-1"></i> {{ __('Filter') }}
                                    </button>
                                </div>
                            </div>
                            
                            {{-- زر إعادة التعيين --}}
                            @if(request('search_field') || request('search_value') || request('from_date') || request('to_date') || request('type') || request('status'))
                                <div class="mt-3">
                                    <a href="{{ route('finance.index') }}" class="btn btn-light btn-sm">
                                        <i class="ti ti-x me-1"></i> {{ __('Reset All Filters') }}
                                    </a>
                                </div>
                            @endif
                        </form>

                        {{-- جدول الحركات المالية --}}
                        <div class="table-responsive mt-2">
                            <table class="table ss-table ss-table--stack align-middle">
                                <thead>
                                    <tr>
                                        <th class="text-nowrap">{{ __('ID') }}</th>
                                        <th class="text-nowrap">{{ __('Date') }}</th>
                                        <th>{{ __('Type') }}</th>
                                        <th>{{ __('Description') }}</th>
                                        <th class="text-nowrap">{{ __('Currency') }}</th>
                                        <th class="text-end">{{ __('Credit') }}</th>
                                        <th class="text-end">{{ __('Debit') }}</th>
                                        <th class="text-end">{{ __('Balance Before') }}</th>
                                        <th class="text-end">{{ __('Balance After') }}</th>
                                        <th class="text-center">{{ __('Status') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse($transactions as $transaction)
                                        <tr>
                                            <td class="text-nowrap fw-bold text-muted">#{{ $transaction->id }}</td>
                                            {{-- J183. Was `->format('Y-m-d H:i')`: a literal clock AND a literal date, so neither the
                                                 merchant's Time Format nor their Date Format choice reached this cell.
                                                 `Utility::dateTimeFormat()` joins the two stored patterns. --}}
                                            <td class="text-nowrap">{{ optional($transaction->created_at) ? \App\Models\Utility::dateTimeFormat($transaction->created_at) : '' }}</td>
                                            <td>
                                                {{-- A TYPE, not a status, so this is the DS chip and not x-ss.status-badge: status-badge.blade.php:3-5 states the dot IS the status signal. The old `badge bg-light text-dark border` measured 1.09:1 in dark mode -- `.bg-light` keeps its near-white #f8f9fa fill while the shipped A-05 block lifts `.text-dark` to #eeeff1 outside `.modal-content`. `.ss-chip` keeps the border (store-syria-ds.css:2058) at 8.12:1 light / 8.98:1 dark. --}}
                                                <x-ss.chip :interactive="false"
                                                    :label="ucwords(str_replace('_', ' ', $transaction->type))" />
                                            </td>
                                            <td>
                                                {{ $transaction->description ?? '-' }}
                                                @if($transaction->reference_type && $transaction->reference_id)
                                                    <div class="small text-muted mt-1">
                                                        <i class="ti ti-link me-1"></i>{{ $transaction->reference_type }} #{{ $transaction->reference_id }}
                                                    </div>
                                                @endif
                                            </td>
                                            <td class="text-nowrap">
                                                @if(!empty($transaction->currency_code))
                                                    <span class="text-primary fw-semibold">
                                                        {{ $transaction->currency_code }}
                                                    </span>
                                                @else
                                                    <span class="text-muted">-</span>
                                                @endif
                                            </td>
                                            <td class="text-end">
                                                @if($transaction->direction == 'credit')
                                                    <span class="ss-money ss-money--credit fw-bold">+{{ number_format($transaction->amount, 2) }}</span>
                                                @else
                                                    <span class="text-muted">-</span>
                                                @endif
                                            </td>
                                            <td class="text-end">
                                                @if($transaction->direction == 'debit')
                                                    <span class="ss-money ss-money--debit fw-bold">-{{ number_format($transaction->amount, 2) }}</span>
                                                @else
                                                    <span class="text-muted">-</span>
                                                @endif
                                            </td>
                                            <td class="text-end text-muted"><span class="ss-money">{{ number_format($transaction->balance_before, 2) }}</span></td>
                                            <td class="text-end fw-bold"><span class="ss-money">{{ number_format($transaction->balance_after, 2) }}</span></td>
                                            <td class="text-center">
                                                @if($transaction->status == 'completed')
                                                    <x-ss.status-badge tone="success" :label="__('Completed')" />
                                                @elseif($transaction->status == 'pending')
                                                    <x-ss.status-badge tone="warning" :label="__('Pending')" />
                                                @else
                                                    <x-ss.status-badge tone="danger" :label="__('Cancelled')" />
                                                @endif
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="10" class="text-center py-4 text-muted">
                                                <i class="ti ti-inbox fs-1 d-block mb-2 opacity-50"></i>
                                                {{ __('No financial transactions found.') }}
                                            </td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                        {{-- `->links()` WITH NO VIEW NAME RENDERS LARAVEL'S TAILWIND PAGINATOR, AND THIS ADMIN
                             HAS NO TAILWIND. Measured 2026-12-01 on /warehouses/stock in dark mode:
                             1.21:1 and 3.07:1, because Bootstrap shares `bg-white` and `border` with
                             Tailwind, so the paginator paints a WHITE background in both themes while
                             its text colour comes from the dark cascade. `layouts.global-pagination`
                             is the paginator five other admin screens already name.
                             `MerchantAdminPaginatorViewTest` is the census. --}}
                        <div class="mt-3">{{ $transactions->withQueryString()->links('layouts.global-pagination') }}</div>
                    </div>
                </div>
            </div>

            {{-- Tab 2: Order Financial Records --}}
            <div class="tab-pane fade" id="orders" role="tabpanel" aria-labelledby="orders-tab">
                <div class="card border-0 shadow-sm">
                    <div class="card-body">
                        <h5 class="card-title mb-3">{{ __('Order Financial Records') }}</h5>

                        {{-- P5-10 / ANA-006, the SECOND profit figure on this screen. The `Profit`
                             column below prints `store_order_financials.gross_profit` raw, and
                             `product_cost` is `decimal(15,2) NOT NULL DEFAULT '0.00'` -- so a row
                             whose cost was never captured reports the WHOLE order value as margin,
                             to two decimal places, as though it were measured.

                             The row does print its own `Cost` of 0.00 alongside, but nothing says
                             why it is zero and nothing adds the rows up, so the column still reads
                             as a precise margin. Counted over the store's whole ledger, not the
                             visible page -- see the controller for why. --}}
                        @if (($orderFinancialsWithoutCost ?? 0) > 0)
                            <div class="ss-help mb-3">
                                <p class="ss-help__title">{{ __('Some of these margins cannot be computed') }}</p>
                                {{-- "discounted product subtotal", NOT "order value", and the
                                     difference is the whole point of the block. `gross_profit` is
                                     `(product_amount - discount_amount) - product_cost`
                                     (`OrderFinancialService.php:82-83`), so with no cost it is the
                                     product subtotal after discount — NOT the order total, which is
                                     the adjacent `Total` column (`customer_total`, tax and shipping
                                     included, :481). On a screen whose purpose is to stop a figure
                                     claiming more than it can, the caveat must not overstate either.
                                     Caught in independent review. --}}
                                {{ __('Cost is not recorded for :uncosted of :total orders in this ledger. Those rows show the discounted product subtotal as margin, because there is no cost to subtract from it.', [
                                    'uncosted' => number_format($orderFinancialsWithoutCost),
                                    'total'    => number_format($orderFinancialsTotal),
                                ]) }}
                            </div>
                        @endif

                        <div class="table-responsive">
                            <table class="table ss-table ss-table--stack align-middle">
                                <thead>
                                    <tr>
                                        <th>{{ __('Order') }}</th>
                                        <th>{{ __('Products') }}</th>
                                        <th>{{ __('Discount') }}</th>
                                        <th>{{ __('Tax') }}</th>
                                        <th>{{ __('Shipping') }}</th>
                                        <th>{{ __('Total') }}</th>
                                        <th>{{ __('Cost') }}</th>
                                        <th>{{ __('Profit') }}</th>
                                        <th>{{ __('Paid') }}</th>
                                        <th>{{ __('Remaining') }}</th>
                                        <th>{{ __('Payment Status') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse($orderFinancials as $financial)
                                        <tr>
                                            <td>#{{ $financial->order_id }}</td>
                                            <td><span class="ss-money">{{ number_format($financial->product_amount, 2) }}</span></td>
                                            <td class="ss-money ss-money--debit">-{{ number_format($financial->discount_amount, 2) }}</td>
                                            <td><span class="ss-money">{{ number_format($financial->tax_amount, 2) }}</span></td>
                                            <td><span class="ss-money">{{ number_format($financial->shipping_amount, 2) }}</span></td>
                                            <td><strong class="ss-money">{{ number_format($financial->customer_total, 2) }}</strong></td>
                                            <td><span class="ss-money">{{ number_format($financial->product_cost, 2) }}</span></td>
                                            <td>
                                                @if($financial->gross_profit >= 0)
                                                    <span class="ss-money ss-money--credit fw-bold">{{ number_format($financial->gross_profit, 2) }}</span>
                                                @else
                                                    <span class="ss-money ss-money--debit fw-bold">{{ number_format($financial->gross_profit, 2) }}</span>
                                                @endif
                                            </td>
                                            <td><span class="ss-money">{{ number_format($financial->paid_amount, 2) }}</span></td>
                                            <td><span class="ss-money">{{ number_format($financial->remaining_amount, 2) }}</span></td>
                                            <td>
                                                {{-- ✅ حماية زر تحديث حالة الدفع --}}
                                                @if(auth()->user()->isAbleTo('Edit Finance Payment Status'))
                                                    <form method="POST" action="{{ route('finance.order-financial.status', $financial->id) }}">
                                                        @csrf
                                                        <div class="d-flex gap-2 align-items-center">
                                                            {{-- P2.5 -- AN UNNAMED SELECT, AND THE FALSE EVIDENCE IS WHY IT SURVIVED.
                                                                 This control had no `<label>`, no `aria-label` and no text, so its
                                                                 accessible name was the empty string -- a combobox announced as
                                                                 "combobox" and nothing else, once per row, in a table where every
                                                                 row looks the same and the control CHANGES WHETHER MONEY IS
                                                                 RECORDED AS RECEIVED.

                                                                 It went unfound through a whole capture wave because this surface's
                                                                 four captures were 16x16 blank tiles: the form lives in the
                                                                 `#orders` tab-pane (:402), which was never opened, so the harness
                                                                 measured a 0x0 rect, wrote valid-but-empty PNGs, and reported
                                                                 `combos=4`. The screenshot SUCCEEDED, so no premise fired. Opening
                                                                 the tab found this on the first real run.

                                                                 The name identifies the ORDER, because a screen-reader user moving
                                                                 by column meets this select with no row context. It does NOT carry
                                                                 the current status: the selected option already announces that, and
                                                                 a name repeating it would disagree with itself the moment the
                                                                 merchant changes the selection. --}}
                                                            <select name="payment_status"
                                                                aria-label="{{ __('Payment status for order :order', ['order' => '#' . $financial->order_id]) }}"
                                                                @if(\App\Support\Finance\EntitlementStateLabel::writtenBy($financial->payment_status)) aria-describedby="ss-entitlement-note-{{ $financial->id }}" @endif
                                                                class="form-control form-control-sm" style="min-width: 130px;">
                                                                {{-- P5-1 -- A REVERSED ROW MUST SHOW WHAT IT IS.

                                                                     F124 and F127 write `cancelled` and `refunded` into this
                                                                     column. With only these two options, NEITHER carried
                                                                     `selected` on such a row, so the browser displayed the
                                                                     first one -- the merchant was told a refunded order was
                                                                     "Not Received", and any click submitted `unpaid`.

                                                                     The terminal state is rendered as a DISABLED option, which
                                                                     is deliberate in both directions: selected, so the true
                                                                     state is what the merchant reads; disabled, so it cannot be
                                                                     CHOSEN. Setting `cancelled` or `refunded` by hand would
                                                                     fabricate a reversal, and the validator refuses them for
                                                                     the same reason -- they are written by
                                                                     OrderEntitlementReversal, never typed.

                                                                     paid/unpaid stay selectable, so the escape hatch
                                                                     syncFromOrder's docblock describes is not removed. --}}
                                                                {{-- P5-R4 / GAP-149 -- FOUR ENGINE-WRITTEN STATES, NOT TWO.
                                                                     The branch above named `cancelled` and `refunded` and the
                                                                     ternary could not grow past them. But the column's production
                                                                     enum holds SIX values -- `pending` written by the gateway
                                                                     normaliser, `partially_paid` written by nothing today but
                                                                     permitted by the enum and queried by `UnpaidOrders` (see
                                                                     EntitlementStateLabel's docblock, corrected after review):
                                                                     such a row reached here with
                                                                     NEITHER option selected, so the browser rendered the first
                                                                     one and the merchant was shown "Not Received" as the current
                                                                     state of a row where money had partly arrived -- the exact
                                                                     defect P5-1 fixed for `refunded`, still live for two more.

                                                                     The condition is now "not one of the two a merchant may
                                                                     CHOOSE", asked of the one definition, so a seventh state
                                                                     added to the enum renders correctly instead of silently
                                                                     pre-selecting a lie. `isKnown()` guards it because an
                                                                     unrecognised value must not be offered back as a submittable
                                                                     option -- it falls through to the two real ones, which is the
                                                                     only way out of a row nothing recognises. --}}
                                                                @if(\App\Support\Finance\EntitlementStateLabel::isKnown($financial->payment_status)
                                                                    && ! \App\Support\Finance\EntitlementStateLabel::isSelectable($financial->payment_status))
                                                                    <option value="{{ $financial->payment_status }}" selected disabled>
                                                                        {{ \App\Support\Finance\EntitlementStateLabel::label($financial->payment_status) }}
                                                                    </option>
                                                                @endif
                                                                {{-- P05-01 -- THE OFFERED SET AND ITS WORDS COME FROM ONE PLACE.

                                                                     These were two hard-coded options with their labels written
                                                                     out again, which made THREE copies of one list: this markup,
                                                                     `EntitlementStateLabel::SELECTABLE`, and the handler's own
                                                                     `in:paid,unpaid`. The branch above already asks the helper
                                                                     which states a merchant may choose, so the list it is the
                                                                     negation of was still a literal here.

                                                                     The labels were duplicated too: `STATES` already maps
                                                                     `unpaid => 'Not Received'` and `paid => 'Received'`, so the
                                                                     badge below and this option could disagree about the same
                                                                     state's name -- the `ReportFigureNote` failure mode, where
                                                                     one definition in four Blades let two of them drift.

                                                                     Order is the helper's, so it does not depend on this file. --}}
                                                                @foreach(\App\Support\Finance\EntitlementStateLabel::selectable() as $selectableState)
                                                                    <option value="{{ $selectableState }}" {{ $financial->payment_status === $selectableState ? 'selected' : '' }}>
                                                                        {{ \App\Support\Finance\EntitlementStateLabel::label($selectableState) }}
                                                                    </option>
                                                                @endforeach
                                                            </select>
                                                            {{-- P05-01 / D-N43 -- A DISABLED OPTION THAT EXPLAINS ITSELF.

                                                                 The option above shows a reversed or in-flight row its true
                                                                 state and refuses to let the merchant change it. That was
                                                                 correct and it was a dead end: the merchant read "Refunded",
                                                                 could not touch it, and was told neither why nor where it IS
                                                                 changed. This screen's own comment about the hidden withdrawal
                                                                 button says in terms that a disabled control a merchant cannot
                                                                 explain is the thing to avoid.

                                                                 So `D-N43` is answered here rather than by widening
                                                                 `SELECTABLE`: both engine paths already exist and are
                                                                 reachable -- `Order::order_status_change()` for a cancellation
                                                                 and `OrderRefundController` for a refund -- so the merchant
                                                                 needs the route, not the ability to type a reversal that never
                                                                 happened.

                                                                 Printed only when there is something to say, so a `paid` or
                                                                 `unpaid` row gains no empty element and no `aria-describedby`
                                                                 pointing at nothing. The id carries the row, because a screen
                                                                 reader moving by column meets this note with no row context --
                                                                 the same reason the select's own name identifies the order.

                                                                 AND THERE IS NO LOCAL VARIABLE, WHICH LOOKS LIKE A MISSED
                                                                 TIDY-UP AND IS NOT. The first draft hoisted the sentence into
                                                                 `@php($ssStateWrittenBy = ...)` above the select. This file
                                                                 already holds a PAIRED `@php` ... `@endphp` block further down,
                                                                 and `storeUncompiledBlocks()` runs before anything else and does
                                                                 not care which form opened a block -- so the one-line form was
                                                                 taken as a raw-block OPENER and paired with that `@endphp` three
                                                                 hundred lines below. Everything between them, this note
                                                                 included, was left uncompiled inside an open `<?php` tag, and
                                                                 the whole screen answered 500 with a message naming neither the
                                                                 directive nor the comment. CLAUDE.md records the mirror image of
                                                                 this (a paired block inside a one-line-form file); it is the same
                                                                 trap from the other side. Calling the helper twice is an array
                                                                 lookup and a `__()`, and it cannot do that. --}}
                                                            @if(\App\Support\Finance\EntitlementStateLabel::writtenBy($financial->payment_status))
                                                                <small id="ss-entitlement-note-{{ $financial->id }}" class="ss-field__hint d-block mt-1">
                                                                    {{ \App\Support\Finance\EntitlementStateLabel::writtenBy($financial->payment_status) }}
                                                                </small>
                                                            @endif
                                                            {{-- P4-F128 -- the reason, required by the handler.

                                                                 This adjustment moves the merchant's entitlement and the
                                                                 wallet WITHOUT touching the customer's settlement, so after
                                                                 it the two deliberately disagree. Whether that is correct
                                                                 (cash arrived outside the gateway) or a mistake is a fact
                                                                 only the person clicking holds, and it is unrecoverable
                                                                 afterwards. It goes into an AuditLog row, not a new column.

                                                                 The label is visually hidden rather than absent: the input
                                                                 sits in a dense table cell where a visible label would wrap
                                                                 the row, but a screen-reader user still needs to be told
                                                                 what this box is and that it names an order. --}}
                                                            <label for="finance-reason-{{ $financial->id }}" class="visually-hidden">
                                                                {{ __('Reason for changing the payment status of order :order', ['order' => '#' . $financial->order_id]) }}
                                                            </label>
                                                            <input type="text"
                                                                id="finance-reason-{{ $financial->id }}"
                                                                name="reason"
                                                                required
                                                                maxlength="255"
                                                                class="form-control form-control-sm"
                                                                style="min-width: 160px;"
                                                                placeholder="{{ __('Reason (required)') }}">
                                                            <button type="submit" class="btn btn-sm btn-primary">{{ __('Update') }}</button>
                                                        </div>
                                                        {{-- A server-side refusal on this form is a 302 back to this page. Without
                                                             this block the merchant gets a silent reload and no idea why: the
                                                             browser's `required` catches the ordinary case, but the encoding rule
                                                             and anyone who defeats the attribute land here. --}}
                                                        @error('reason')
                                                            <div class="text-danger small mt-1" role="alert">{{ $message }}</div>
                                                        @enderror
                                                        {{-- P5-R4 ROUND 2 -- A REFUSED STATE MUST SAY SO, found by the
                                                             independent review of the commit that widened the control.

                                                             A `<option ... selected disabled>` submits NO value, so on any
                                                             engine-written row a merchant who presses Update without first
                                                             choosing paid or unpaid sends nothing, `required|in:paid,unpaid`
                                                             refuses it, and the handler redirects back. This cell had an
                                                             error surface for `reason` ONLY, so that refusal was INVISIBLE:
                                                             the page reloaded, the row was unchanged, and nothing said why.

                                                             The shape predates this slice -- P5-1 introduced the
                                                             selected+disabled option for `cancelled` and `refunded` -- but
                                                             widening it to `pending` and `partially_paid` made it reachable
                                                             on an ordinary uncollected-COD row, which is what turns a rare
                                                             dead end into a routine one. Surfacing it serves all four. --}}
                                                        @error('payment_status')
                                                            <div class="text-danger small mt-1" role="alert">{{ $message }}</div>
                                                        @enderror
                                                    </form>
                                                @else
                                                    {{-- P5-1 -- FOUR STATES, NOT TWO. The @else arm used to label every
                                                         non-paid row "Not Received" in red, so a REFUNDED order -- one the
                                                         customer was paid back for -- read as money the merchant was still
                                                         waiting on. That is not a nuance, it is the opposite of what
                                                         happened. A reader without the edit permission saw it too.

                                                         P5-R4 / GAP-149 -- SIX, AND FROM THE SAME DEFINITION AS THE
                                                         <option> ABOVE. The chain still sent `pending` and
                                                         `partially_paid` to the red "Not Received", and it held the state
                                                         vocabulary a second time, so the two could disagree. A row whose
                                                         money has PARTLY arrived is counted as collected by
                                                         `CollectedCustomerPayments` while this cell called it money that
                                                         had not arrived at all. One class now answers both, which is why
                                                         there is one tag here and not six. --}}
                                                    <x-ss.status-badge
                                                        :tone="\App\Support\Finance\EntitlementStateLabel::tone($financial->payment_status)"
                                                        :label="\App\Support\Finance\EntitlementStateLabel::label($financial->payment_status)" />
                                                @endif
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="11" class="text-center py-4">{{ __('No order financial records found.') }}</td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                        <div class="mt-3">{{ $orderFinancials->withQueryString()->links('layouts.global-pagination') }}</div>
                    </div>
                </div>
            </div>

        </div>
    </div>
</div>

{{-- ==================== MODALS ==================== All three carry data-ss-theme="light" on their .modal-content, and it is load-bearing rather than tidy: the host keeps --bs-modal-bg #ffffff even in dark mode (pinned in BOTH dark sheets by DarkModalSurfaceContrastTest::test_the_host_still_carries_the_three_rules_this_slice_exists_to_beat), so a design-system token inside one resolves its DARK value onto white. store-syria-ds.css:3902-3905 restyles .invalid-feedback unconfined and dark --ss-danger is #f3a9a4 = 1.91:1 on white, while the light --ss-red-700 #b3261e is 6.54:1 and the focus ring goes from #68cbe1 1.87:1 to #4f77c0 4.44:1. Same idiom and same measured reason as category/create:49, users/create:23, attributes/create:19. The maxlength values below are copied from the server rules (StoreFinanceController 671/791/916), not chosen. --}}

{{-- ✅ Modal: Add Balance --}}
@if(auth()->user()->isAbleTo('Add Finance Balance'))
<div class="modal fade" id="addBalanceModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content" data-ss-theme="light">
            <form method="POST" action="{{ route('finance.add.balance') }}">
                @csrf
                <div class="modal-header">
                    <h5 class="modal-title">{{ __('Add Balance') }}</h5>
                    {{-- P2.5 -- THE CLOSE CONTROL HAD NO NAME. Bootstrap's `.btn-close` paints its
                         glyph with a background-image SVG and carries no text, so the accessible
                         name was the empty string: the harness reported `button[button]` nameless
                         four times per modal, three modals, every combination. `aria-label="Close"`
                         is what layouts/app.blade.php:720 already does for the shell's own
                         dialogs -- this follows it rather than inventing a second convention. --}}
                    <button type="button" aria-label="{{ __('Close') }}" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label" for="addBalanceAmount">{{ __('Amount') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                        <input type="number" name="amount" id="addBalanceAmount" class="form-control" min="0.01" step="0.01" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="addBalanceDescription">{{ __('Reason / Description') }}</label>
                        <textarea name="description" id="addBalanceDescription" aria-describedby="addBalanceDescription-help" class="form-control" rows="3" maxlength="255" required></textarea>
                        <x-ss.field-help for="addBalanceDescription">{{ __('Kept with this entry in your list of transactions, where you can also search for it.') }}</x-ss.field-help>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
                    <button type="submit" class="btn btn-success">{{ __('Add Balance') }}</button>
                </div>
            </form>
        </div>
    </div>
</div>
@endif

{{-- ✅ Modal: Deduct Balance --}}
@if(auth()->user()->isAbleTo('Deduct Finance Balance'))
<div class="modal fade" id="deductBalanceModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content" data-ss-theme="light">
            <form method="POST" action="{{ route('finance.deduct.balance') }}">
                @csrf
                <div class="modal-header">
                    <h5 class="modal-title">{{ __('Deduct Balance') }}</h5>
                    <button type="button" aria-label="{{ __('Close') }}" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="alert alert-warning">
                        {{-- GAP-222, FOUND BY THE AUTHORIZATION REVIEW OF THE TILE ABOVE: this modal printed the
                             balance with NO CURRENCY while the tile 600 lines up said `1,234.56 SYP ... not converted`.
                             Same defect, same file, and reachable by a merchant holding `Deduct Finance Balance` --
                             who is precisely the person about to move that money. `$walletFigure['currency']` is the
                             WALLET's code, already resolved by the assembler. --}}
                        {{ __('Available balance:') }} <strong>{{ \App\Support\Metrics\MoneyText::amount((float) $wallet->available_balance, $walletFigure['currency']) }}</strong>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="deductBalanceAmount">{{ __('Amount') }}</label>
                        <input type="number" name="amount" id="deductBalanceAmount" class="form-control" min="0.01" max="{{ $wallet->available_balance }}" step="0.01" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="deductBalanceDescription">{{ __('Reason / Description') }}</label>
                        <textarea name="description" id="deductBalanceDescription" aria-describedby="deductBalanceDescription-help" class="form-control" rows="3" maxlength="255" required></textarea>
                        <x-ss.field-help for="deductBalanceDescription">{{ __('Kept with this entry in your list of transactions, where you can also search for it.') }}</x-ss.field-help>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
                    <button type="submit" class="btn btn-danger">{{ __('Deduct Balance') }}</button>
                </div>
            </form>
        </div>
    </div>
</div>
@endif

{{-- ✅ Modal: Withdrawal Request --}}
@if(auth()->user()->isAbleTo('Request Finance Withdrawal'))
<div class="modal fade" id="withdrawalModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content" data-ss-theme="light">
            <form method="POST" action="{{ route('finance.withdrawal.request') }}">
                @csrf
                <div class="modal-header">
                    <h5 class="modal-title">{{ __('Request Withdrawal') }}</h5>
                    <button type="button" aria-label="{{ __('Close') }}" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="alert alert-info">
                        {{-- The same correction as the deduct modal above, and this one also still carried the OLD
                             label `Available Balance` that P5-16 replaced on the tile with D2's `Available to withdraw`.
                             A test asserted that old label was gone from the page and could not fail, because this
                             markup sits behind `Request Finance Withdrawal` and the fixture granted only
                             `View Finance Dashboard`. The fixture now grants both. --}}
                        {{ __('Available to withdraw') }}: <strong>{{ \App\Support\Metrics\MoneyText::amount((float) $wallet->available_balance, $walletFigure['currency']) }}</strong>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="withdrawalAmount">{{ __('Amount') }}</label>
                        <input type="number" name="amount" id="withdrawalAmount" class="form-control" min="0.01" max="{{ $wallet->available_balance }}" step="0.01" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="withdrawalPaymentMethod">{{ __('Payment Method') }}</label>
                        <select name="payment_method" id="withdrawalPaymentMethod" class="form-control" required>
                            <option value="">{{ __('Select') }}</option>
                            <option value="bank">{{ __('Bank Transfer') }}</option>
                            <option value="cash">{{ __('Cash') }}</option>
                            <option value="other">{{ __('Other') }}</option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="withdrawalPaymentDetails">{{ __('Payment Details') }}</label>
                        <textarea name="payment_details" id="withdrawalPaymentDetails" aria-describedby="withdrawalPaymentDetails-help" class="form-control" rows="3" maxlength="2000" required></textarea>
                        <x-ss.field-help for="withdrawalPaymentDetails">{{ __('Where the money should be sent, such as the account name and number for a bank transfer.') }}</x-ss.field-help>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="withdrawalNote">{{ __('Note') }}</label>
                        <textarea name="store_note" id="withdrawalNote" class="form-control" rows="2" maxlength="500"></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
                    <button type="submit" class="btn btn-primary">{{ __('Submit Withdrawal Request') }}</button>
                </div>
            </form>
        </div>
    </div>
</div>
@endif

@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function() {
    const searchField = document.getElementById('searchField');
    const searchValueContainer = document.getElementById('searchValueContainer');
    const searchInputContainer = document.getElementById('searchInputContainer');
    const searchButtonContainer = document.getElementById('searchButtonContainer');

    @php
        $currentSearchValue = request('search_value', '');
        // P1-SEC-80. The search field is written below with innerHTML, and `search_value` is the REQUEST's: a link carrying `?search_field=description&search_value="><img ...>` fired this
        // script's change handler on load and put the value into the markup unescaped. The script gets TWO copies: the raw one, which is only ever COMPARED (the select templates), and an
        // HTML-escaped one for every `value="..."` it writes.
        $currentSearchValue = is_scalar($currentSearchValue) ? (string) $currentSearchValue : '';
        $currentSearchValueHtml = e($currentSearchValue);
    @endphp
    const currentSearchValue = {!! json_encode($currentSearchValue, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!};
    const currentSearchValueHtml = {!! json_encode($currentSearchValueHtml, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!};

    searchField.addEventListener('change', function() {
        const selectedField = this.value;

        if (!selectedField) {
            searchValueContainer.style.display = 'none';
            searchButtonContainer.style.display = 'none';
            return;
        }

        searchValueContainer.style.display = 'block';
        searchButtonContainer.style.display = 'block';
        {{-- Seven mutually exclusive branches write into #searchInputContainer, which the line below clears first, so only one control named `search_value` is ever in the DOM. Each template therefore carries the SAME literal id="searchValue" -- the target of the label on the Search Value column -- and seven copies in this source are not a duplicate-id bug. FinanceControlLabellingTest asserts the two counts stay equal, so an eighth branch cannot be added without one. --}}
        searchInputContainer.innerHTML = '';

        if (selectedField === 'id') {
            searchInputContainer.innerHTML = `<input type="number" name="search_value" id="searchValue" class="form-control" placeholder="{{ __('Enter Transaction ID...') }}" value="${currentSearchValueHtml || ''}" min="1">`;
        } else if (selectedField === 'created_at') {
            searchInputContainer.innerHTML = `<input type="date" name="search_value" id="searchValue" class="form-control" value="${currentSearchValueHtml || ''}">`;
        } else if (selectedField === 'type') {
            searchInputContainer.innerHTML = `
                <select name="search_value" id="searchValue" class="form-select">
                    <option value="">{{ __('All Types') }}</option>
                    <option value="sale" ${currentSearchValue === 'sale' ? 'selected' : ''}>{{ __('Sale') }}</option>
                    <option value="manual_deposit" ${currentSearchValue === 'manual_deposit' ? 'selected' : ''}>{{ __('Deposit') }}</option>
                    <option value="manual_withdrawal" ${currentSearchValue === 'manual_withdrawal' ? 'selected' : ''}>{{ __('Withdrawal') }}</option>
                    <option value="order_paid" ${currentSearchValue === 'order_paid' ? 'selected' : ''}>{{ __('Order Paid') }}</option>
                    <option value="order_payment_reversed" ${currentSearchValue === 'order_payment_reversed' ? 'selected' : ''}>{{ __('Order Payment Reversed') }}</option>
                    <option value="order_cancelled" ${currentSearchValue === 'order_cancelled' ? 'selected' : ''}>{{ __('Order Cancelled') }}</option>
                    <option value="order_refunded" ${currentSearchValue === 'order_refunded' ? 'selected' : ''}>{{ __('Order Refunded') }}</option>
                    <option value="withdrawal_request" ${currentSearchValue === 'withdrawal_request' ? 'selected' : ''}>{{ __('Withdrawal Request') }}</option>
                    <option value="withdrawal_paid" ${currentSearchValue === 'withdrawal_paid' ? 'selected' : ''}>{{ __('Withdrawal Paid') }}</option>
                    <option value="withdrawal_refund" ${currentSearchValue === 'withdrawal_refund' ? 'selected' : ''}>{{ __('Withdrawal Refund') }}</option>
                    <option value="commission" ${currentSearchValue === 'commission' ? 'selected' : ''}>{{ __('Commission') }}</option>
                    <option value="adjustment" ${currentSearchValue === 'adjustment' ? 'selected' : ''}>{{ __('Adjustment') }}</option>
                </select>`;
        } else if (selectedField === 'description') {
            searchInputContainer.innerHTML = `<input type="text" name="search_value" id="searchValue" class="form-control" placeholder="{{ __('Enter description...') }}" value="${currentSearchValueHtml || ''}">`;
        } else if (selectedField === 'currency_code') {
            searchInputContainer.innerHTML = `<input type="text" name="search_value" id="searchValue" class="form-control" placeholder="{{ __('e.g., USD, SYP, EUR') }}" value="${currentSearchValueHtml || ''}" style="text-transform: uppercase;">`;
        } else if (selectedField === 'credit' || selectedField === 'debit' || selectedField === 'balance_before' || selectedField === 'balance_after') {
            searchInputContainer.innerHTML = `<input type="number" name="search_value" id="searchValue" class="form-control" placeholder="{{ __('Enter amount...') }}" value="${currentSearchValueHtml || ''}" min="0" step="0.01">`;
        } else if (selectedField === 'status') {
            searchInputContainer.innerHTML = `
                <select name="search_value" id="searchValue" class="form-select">
                    <option value="">{{ __('All Statuses') }}</option>
                    <option value="completed" ${currentSearchValue === 'completed' ? 'selected' : ''}>{{ __('Completed') }}</option>
                    <option value="pending" ${currentSearchValue === 'pending' ? 'selected' : ''}>{{ __('Pending') }}</option>
                    <option value="cancelled" ${currentSearchValue === 'cancelled' ? 'selected' : ''}>{{ __('Cancelled') }}</option>
                </select>`;
        }
    });

    if (searchField.value) {
        searchField.dispatchEvent(new Event('change'));
    }
    
    const urlParams = new URLSearchParams(window.location.search);
    if (urlParams.has('search_field') || urlParams.has('search_value') || urlParams.has('from_date') || urlParams.has('to_date') || urlParams.has('type') || urlParams.has('status')) {
        const transactionsTab = new bootstrap.Tab(document.querySelector('#transactions-tab'));
        transactionsTab.show();
    }
});
</script>
@endpush