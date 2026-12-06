{{-- ADM-001 / `J35` — EVERYTHING AWAITING A PLATFORM-OPERATOR DECISION.
     =============================================================================================

     THE RULING THIS SCREEN IS: `docs/development/phase-6/PHASE-06-J35-OPERATOR-DECISION-QUEUE.md`.
     The six sources, the two measured exclusions and the read-and-route constraint are in
     `App\Support\Operator\OperatorDecisionQueue`'s class docblock; nothing is decided here.

     NO DECIDE CONTROL ON THIS PAGE, ON PURPOSE. Each row links to the screen that already owns its
     decision, where the operator sees the full record and the existing door records the actor, the
     timestamp and the reason. A button here would be a second way to perform the action.

     THE CONSEQUENCES ARE STATED ONCE PER SOURCE, ABOVE THE TABLE, rather than repeated on every
     row — they are a property of the KIND of decision, not of the individual item, and restating
     them per row would make a 200-row queue unreadable while adding nothing.

     `@extends('layouts.app')` with `@section('page-title')` and NO `<x-ss.page-header>`: a view
     that does both prints the title twice (`MerchantPageHeadingOutlineTest`), and the layout feeds
     `@yield('page-title')` into `<title>`. --}}
@extends('layouts.app')

@section('page-title', __('Decisions waiting for you'))

@section('page-subtitle', __('Everything on this platform that needs an operator to decide it.'))

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Decisions waiting for you') }}</li>
@endsection

@section('content')
    @php
        use App\Support\Operator\OperatorDecisionQueue;
    @endphp

    @if ($total === 0)
        {{-- NO ATTENTION BLOCK WHEN THERE IS NOTHING: `x-ss.attention`'s own docblock makes that the
             caller's job, because a permanent "0 items need attention" panel teaches an operator to
             stop looking at that part of the screen. --}}
        <x-ss.empty :title="__('Nothing is waiting for a decision')"
            :body="__('When a merchant asks for verification, a plan or support access, or when a second operator must approve a dangerous action, it appears here.')" />
    @else
        <x-ss.attention :title="__(':count waiting', ['count' => $total])" severity="warning" class="mb-4">
            @foreach ($counts as $source => $count)
                @if ($count > 0)
                    <x-ss.attention-item :count="$count"
                        :text="OperatorDecisionQueue::sourceLabel($source)" />
                @endif
            @endforeach
        </x-ss.attention>

        {{-- WHAT EACH OUTCOME DOES. Shown only for the sources that actually have something
             waiting, so the page never explains a decision the operator does not have to make. --}}
        <div class="row g-3 mb-4">
            @foreach ($counts as $source => $count)
                @if ($count > 0)
                    <div class="col-xl-6">
                        <x-ss.card :title="OperatorDecisionQueue::sourceLabel($source)">
                            <dl class="ss-deflist mb-0">
                                @foreach (OperatorDecisionQueue::outcomes($source) as $outcome)
                                    <dt class="ss-deflist__key">{{ $outcome['outcome'] }}</dt>
                                    <dd class="ss-deflist__val">{{ $outcome['consequence'] }}</dd>
                                @endforeach
                            </dl>
                        </x-ss.card>
                    </div>
                @endif
            @endforeach
        </div>

        <x-ss.card :title="__('Oldest first')">
            <p class="ss-muted">
                {{ __('The item that has waited longest is first, because that is the one a merchant is chasing. Deciding happens on each item\'s own screen, where the full record is.') }}
            </p>

            <div class="ss-table-wrap">
                <table class="table ss-table ss-table--stack mb-0">
                    <caption class="visually-hidden">
                        {{ __('Every item awaiting an operator decision, what is being asked, who asked, when, and which store it concerns') }}
                    </caption>
                    <thead>
                        <tr>
                            <th scope="col">{{ __('What is being asked') }}</th>
                            <th scope="col">{{ __('Kind') }}</th>
                            <th scope="col">{{ __('Who asked') }}</th>
                            <th scope="col">{{ __('Waiting since') }}</th>
                            <th scope="col">{{ __('On behalf of') }}</th>
                            <th scope="col">{{ __('Where to decide') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($items as $item)
                            <tr>
                                <th scope="row" data-label="{{ __('What is being asked') }}">
                                    {{ $item['asked'] }}
                                    @if ($item['detail'])
                                        <span class="ss-page-header__subtitle d-block">{{ $item['detail'] }}</span>
                                    @endif
                                </th>
                                <td data-label="{{ __('Kind') }}">
                                    <x-ss.status-badge tone="warning" :label="$item['source_label']" />
                                </td>
                                <td data-label="{{ __('Who asked') }}">
                                    {{ $item['requested_by'] ?: __('Not recorded') }}
                                </td>
                                <td data-label="{{ __('Waiting since') }}">
                                    @if ($item['requested_at'])
                                        <span class="ss-num">{{ \Illuminate\Support\Str::before((string) $item['requested_at'], ' ') }}</span>
                                    @else
                                        {{ __('Not recorded') }}
                                    @endif
                                </td>
                                <td data-label="{{ __('On behalf of') }}">
                                    @if ($item['scope'] === OperatorDecisionQueue::SCOPE_STORE)
                                        @if ($item['store_name'])
                                            <a href="{{ route('platform.stores.show', ['store' => $item['store_id']]) }}">{{ $item['store_name'] }}</a>
                                        @else
                                            {{-- A STORE ROW THAT IS GONE IS NOT PAPERED OVER: the operator
                                                 is exactly the person who needs to see it. --}}
                                            {{ __('A store that no longer exists (:id)', ['id' => $item['store_id']]) }}
                                        @endif
                                    @elseif ($item['scope'] === OperatorDecisionQueue::SCOPE_MERCHANT)
                                        {{ __('This merchant\'s whole account') }}
                                    @else
                                        {{ __('The platform itself') }}
                                    @endif
                                </td>
                                <td data-label="{{ __('Where to decide') }}">
                                    {{--
                                        `btn-outline-secondary` MEASURED 3.03:1 IN DARK MODE, ON ALL SIX
                                        ROWS AND IN BOTH LANGUAGES -- the whole action column of this
                                        screen, against a 4.5 floor. Bootstrap's outline ink is a fixed
                                        `rgb(108,117,125)`, which is legible on a light card and not on
                                        `rgb(38,43,51)`. `.ss-btn--secondary` takes `var(--ss-fg)`, which
                                        flips with the theme, and is what `platform/feature_control.blade.php`
                                        uses on the equivalent control -- the surface that measured clean.

                                        `btn` and `btn-sm` are KEPT (geometry and the theme's own hooks);
                                        only the pure colour utility is replaced, which is the one
                                        exception the project's add-don't-substitute rule names.
                                    --}}
                                    <a class="btn btn-sm ss-btn ss-btn--secondary ss-btn--sm" href="{{ route($item['surface_route']) }}">
                                        {{ __('Open') }}
                                    </a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-ss.card>
    @endif

    {{-- WHAT IS NOT IN THIS QUEUE, SAID ON THE SCREEN AND NOT ONLY IN A DOCBLOCK. An operator who
         believes this list is everything will stop looking at the two populations it excludes, so
         the exclusions and their reasons belong where the list is. --}}
    <x-ss.card :title="__('What this list does not include')" class="mt-4">
        <dl class="ss-deflist mb-0">
            <dt class="ss-deflist__key">{{ __('Plan payments marked pending') }}</dt>
            <dd class="ss-deflist__val">
                {{ __('A pending plan payment may be waiting for the payer rather than for you, and nothing in the record says which. Listing them here would send you to rows you cannot act on.') }}
            </dd>

            <dt class="ss-deflist__key">{{ __('Withdrawal requests') }}</dt>
            <dd class="ss-deflist__val">
                {{ __('A withdrawal is approved inside the merchant\'s own store by someone holding that store\'s finance permissions. It is their decision, not yours.') }}
            </dd>
        </dl>
    </x-ss.card>
@endsection
