{{--
    `RET-002` — THE RETURNS TO INSPECT: EVERY RETURNED LINE OF THIS STORE, ACROSS ORDERS.

    The plan's §04-F clause is «فحص حالة المنتج قبل إعادته للبيع». `RET-002` delivered the door that
    records one line's condition and the gate the three restock doors consult. This screen is the
    half that had no surface at all — *which goods of mine are sitting unexamined* — a question that
    belongs to no single order.

    THREE MEASUREMENTS MADE IT A JOURNEY GAP, and they are in
    `App\Support\Orders\ReturnInspectionQueue`'s header in full. In short: the only control that
    posts to the inspection door lives on `order/refund_details.blade.php`, so examining returned
    goods was reachable only through a refund REQUEST; `OrderDataTable::applyFilters()` narrows the
    return dimension on `return_status = 1` alone, so an APPROVED return cannot be reached from the
    order list at all; and for a store with `RefundPolicy::REQUIRE_INSPECTION` on, every uninspected
    line is stock the merchant is holding and cannot sell.

    NOTHING HERE DECIDES ANYTHING. Every row comes from `ReturnInspectionQueue::forStore()`, every
    verdict offered is a key of `ReturnInspection::VERDICTS`, and every control posts to
    `order.return.inspection` — the door that already existed, with `OrderPolicy::updateStatus`
    checked inside it. So this page cannot offer a move the door declines, which is the `P4-F033`
    defect found on the order screen: five hand-written lists of status integers, four of whose
    controls could only ever answer with a refusal.

    IT PRINTS NO MONEY FIGURE. Not a refund total, not a credit, not an entitlement.
    `RefundIntegrityService` owns those and a second answer to a money question is `ARCH-002`'s
    parallel engine; a worklist does not need one to say what is waiting.

    THE VERDICT LABELS ARE THE REFUND SCREEN'S OWN WORDS, reused key for key, so one returned item
    is not described two ways on two screens. They are already in both language files; only the
    worklist's own sentences are new.

    `@extends` + `@section`, NEVER the `<x-*-layout>` slot shape. `layouts/app.blade.php` is the
    vendored WorkDo layout and contains zero `$slot` references — it `@yield`s — so a view in the
    component shape renders perfect chrome, HTTP 200 and an EMPTY content area, measured in all four
    language/theme combinations. `tests/Unit/Ui/SlotLayoutViewsRenderTest` fails on that shape
    because the failure is otherwise invisible.

    NOT TAILWIND. The merchant admin is Blade plus the vendored Bootstrap 5 WorkDo theme plus
    `public/css/store-syria-ds.css`; `@vite` appears in zero views and there is no build, so a
    utility class written here would simply not paint.

    NO PHYSICAL DIRECTION ANYWHERE IN THIS FILE. Only Bootstrap 5's logical utilities — `ms-*`,
    `me-*`, `text-start`, `text-end` — which flip with the layout's `dir`; their physical
    predecessors (`ml-*`, `text-left`, `float: right`) do not, and a screen that names one is correct
    in English and wrong in Arabic. `Ret002ReturnQueueScreenTest` asserts the absence over the
    COMMENT-STRIPPED source, because CLAUDE.md records eight times a census was satisfied or broken
    by prose about the thing it measures — the sentence you are reading would be one.

    `ss-num` ON EVERY FIGURE so a number stays left-to-right on an Arabic page, and `<bdi>` on every
    reference, because a `#` is bidi-neutral and a leading neutral before a Latin run is resolved to
    the far end of it: `#ORD-2043` would render `ORD-2043#`. The order list's own identifier cell
    carries the same `<bdi>` for the same measurement.
--}}
@extends('layouts.app')

@php
    $ssQ = \App\Support\Orders\ReturnInspectionQueue::class;
    $ssInspection = \App\Services\ReturnInspection::class;

    /* The tone per line condition. AWAITING is a WARNING and not merely informational: on a store
       that requires inspection it is stock the merchant cannot sell, and the notice above the table
       says which of the two it is for this store. */
    $ssTones = [
        $ssQ::LINE_AWAITING => 'warning',
        $ssQ::LINE_RESELLABLE => 'success',
        $ssQ::LINE_WITHHELD => 'danger',
    ];

    $ssIcons = [
        $ssQ::LINE_AWAITING => 'ti ti-clock',
        $ssQ::LINE_RESELLABLE => 'ti ti-circle-check',
        $ssQ::LINE_WITHHELD => 'ti ti-circle-x',
    ];

    /*
     * THE FALLBACKS LIVE HERE AND NOT AT THE ECHOES, for the two reasons the dispatch queue's own
     * `@php` block records.
     *
     * ONE DEFAULT INSTEAD OF SIX COPIES: `?? 'info'` written at each echo is the same figure
     * duplicated, and a condition added to the queue without a tone would paint differently in
     * different cells of the same row.
     *
     * AND IT KEEPS THE BARE-LITERAL CENSUS STRICT WITH NO EXCEPTIONS.
     * `Ret002ReturnQueueScreenTest::test_the_view_echoes_no_bare_english_literal` examines every
     * `{{ }}` expression for quoted text, and a `?? 'info'` inside one is indistinguishable from
     * untranslated prose by any rule short of "is this echo inside an attribute" — which would stop
     * the census checking `title=` and `aria-label=`, where real sentences live. So the literals are
     * moved out of the echoes rather than excused in the census. CLAUDE.md's safe-set rule, applied
     * to the view instead of to the test.
     */
    $ssToneOf = static fn ($condition) => $ssTones[$condition] ?? 'info';
    $ssIconOf = static fn ($condition) => $ssIcons[$condition] ?? 'ti ti-circle';

    /* THE STATE PHRASES ARE A MAP AND NOT A `@switch`, so the filter and any future badge read the
       same two words from one place. `return_status` has a fourth value — 3, cancelled — which the
       queue's `STATES` deliberately excludes: a withdrawn return has nothing coming back to look
       at. A value outside the map therefore prints its own number rather than nothing. */
    $ssStatePhrases = [
        $ssQ::RETURN_REQUESTED => __('Return requested'),
        $ssQ::RETURN_APPROVED => __('Return approved'),
    ];
@endphp

@section('page-title')
    {{ __('Returns to inspect') }}
@endsection

@section('breadcrumb')
    <li class="ss-breadcrumb__item">
        {{-- `ss-breadcrumb__link` IS NOT OPTIONAL, and `BreadcrumbContractTest` is what says so:
             without it the link keeps the host theme's own brand colour instead of the token the
             design system redefines per theme. --}}
        <a class="ss-breadcrumb__link" href="{{ route('order.index') }}">{{ __('Orders') }}</a>
    </li>
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Returns to inspect') }}</li>
@endsection

@section('content')
<div class="row mb-4">
    <div class="col-12">
        <p class="ss-muted">
            {{ __('Every order with goods coming back, newest first. Record the condition of each item so stock and refunds can follow.') }}
        </p>

        @if (! $ssQueue['available'])
            {{--
                THE TABLE IS NOT INSTALLED HERE, AND THE SCREEN SAYS SO.

                No production migration is authorised for `RET-002`, so on a real installation
                `order_return_inspections` is absent and `ReturnInspectionQueue::available()` is
                false. An empty worklist with no explanation would be a confident lie — "you have
                nothing to inspect" — and a redirect would be a menu item that goes nowhere for no
                stated reason.
            --}}
            <div class="ss-scope ss-alert ss-alert--warning" role="status">
                <div class="ss-alert__content">
                    {{ __('Recording the condition of returned items is not available on this installation yet.') }}
                </div>
            </div>
        @elseif (! $ssQueue['readable'])
            {{-- A READ FAILURE IS NOT AN EMPTY WORKLIST, and `forStore()` keeps the two apart with a
                 `readable` flag for exactly this. Reporting "nothing to inspect" for a question that
                 could not be asked is a positive answer to a question nobody managed to ask. --}}
            <div class="ss-scope ss-alert ss-alert--danger" role="status">
                <div class="ss-alert__content">
                    {{ __('Your returns could not be read just now. Please try again in a moment.') }}
                </div>
            </div>
        @elseif ($ssQueue['inspection_required'])
            {{--
                WHAT SILENCE MEANS ON THIS STORE, STATED. `RefundPolicy::REQUIRE_INSPECTION` is what
                decides whether an uninspected line may go back on sale, and the two answers are
                different news for a merchant reading the same table: with it on, every row below
                marked as awaiting is stock they are holding; with it off, the rows are a record and
                nothing is blocked. A worklist that did not say which would be read as the stricter
                one by a cautious merchant and the looser one by a hurried one.
            --}}
            <div class="ss-scope ss-alert ss-alert--info" role="status">
                <div class="ss-alert__content">
                    {{ __('This store requires inspection before resale, so an item with no recorded condition is held out of stock until you record one.') }}
                </div>
            </div>
        @else
            <div class="ss-scope ss-alert ss-alert--info" role="status">
                <div class="ss-alert__content">
                    {{ __('This store does not require inspection before resale, so these items are not being held out of stock. Recording a damaged condition is what keeps one off sale.') }}
                </div>
            </div>
        @endif
    </div>
</div>

@if ($ssQueue['available'] && $ssQueue['readable'])
<div class="row mb-4">
    <div class="col-12">
        {{--
            THE STATE FILTER. A plain GET form with no JavaScript, the same mechanism as the order
            list's filter bar, and the same reason: one form, no second leg to keep in step.

            BOTH STATES ARE OFFERED AND NEITHER IS COUNTED. The dispatch queue prints a count beside
            each state because a parcel's state is a column and four indexed `count()`s answer it.
            An AWAITING line is not a column — the lines live in `orders.product_json` — so a count
            per state would mean reading and decoding every returned order in the store on every
            page view. The page states what IS cheap and true: the orders in this state, and the
            lines awaiting on the page in front of you.
        --}}
        <form method="GET" action="{{ route('order.return.queue') }}"
              class="ss-scope ss-filterbar" role="search" aria-label="{{ __('Filter returns') }}">
            <div class="ss-filterbar__field">
                <label class="ss-label" for="ss-filter-return-state">{{ __('Return state') }}</label>
                <select class="ss-select" id="ss-filter-return-state" name="ss_return_state">
                    <option value="">{{ __('Any state') }}</option>
                    @foreach ($ssQ::STATES as $ssOption)
                        <option value="{{ $ssOption }}" @selected($ssAskedState === (string) $ssOption)>
                            {{ $ssStatePhrases[$ssOption] ?? $ssOption }}
                        </option>
                    @endforeach
                </select>
            </div>

            <div class="ss-filterbar__actions">
                <button type="submit" class="ss-btn ss-btn--primary">{{ __('Apply filters') }}</button>

                @if ($ssAskedState !== '')
                    {{-- A LINK, not `type="reset"`: reset restores the form's initial values, which
                         on a filtered page are the filter itself. --}}
                    <a class="ss-btn ss-btn--ghost" href="{{ route('order.return.queue') }}">{{ __('Clear filters') }}</a>
                @endif
            </div>
        </form>
    </div>
</div>

<div class="row">
    <div class="col-12">
        @if (count($ssQueue['orders']) > 0)
            <p class="ss-muted">
                {{--
                    TWO FIGURES, AND EACH SAYS WHAT IT COUNTS. The first is store-wide and comes from
                    a `count()` on an indexed column. The second is explicitly SCOPED TO THIS PAGE,
                    because a store-wide awaiting-LINE total would require decoding every returned
                    order in the store — and a figure labelled as a total while being a page's
                    subtotal is how a merchant concludes the queue is lying to them. The label
                    carries the scope, not a footnote.
                --}}
                {{ __('Showing :shown of :total orders with returns. :awaiting items on this page are waiting to be inspected.', [
                    'shown' => count($ssQueue['orders']),
                    'total' => $ssQueue['total_orders'],
                    'awaiting' => $ssQueue['awaiting_on_this_page'],
                ]) }}
            </p>

            @foreach ($ssQueue['orders'] as $ssOrder)
                <x-ss.card>
                    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                        <h2 class="h6 mb-0">
                            <a class="ss-dt-ident__link"
                               href="{{ route('order.view', \Illuminate\Support\Facades\Crypt::encrypt($ssOrder['order_id'])) }}"
                               title="{{ __('Invoice ID') }}">
                                <bdi>#{{ $ssOrder['order_reference'] }}</bdi>
                            </a>
                        </h2>

                        <span class="ss-badge ss-badge--info">
                            {{ $ssStatePhrases[$ssOrder['return_status']] ?? $ssOrder['return_status'] }}
                        </span>

                        @if ($ssOrder['awaiting'] > 0)
                            <span class="ss-badge ss-badge--warning">
                                <i class="ti ti-clock" aria-hidden="true"></i>
                                {{ __('Awaiting inspection') }}
                                <span class="ss-num">{{ $ssOrder['awaiting'] }}</span>
                            </span>
                        @endif
                    </div>

                    @if (! $ssOrder['readable'])
                        {{-- AN UNREADABLE LINE SET IS NOT AN EMPTY ONE. `forStore()` answers
                             `readable => false` for an order whose `product_json` will not decode,
                             and the restock gate will still be asked about that order's lines — so
                             "nothing to inspect" here would be a positive answer to a question that
                             could not be asked. --}}
                        <p class="ss-muted">
                            {{ __('The returned items on this order could not be read. Open the order to look at it directly.') }}
                        </p>
                    @elseif (count($ssOrder['lines']) === 0)
                        <p class="ss-muted">
                            {{ __('This order is marked as a return but lists no item that can be inspected.') }}
                        </p>
                    @else
                        <div class="table-responsive">
                            <table class="table ss-table">
                                <caption class="ss-visually-hidden">
                                    {{ __('Items on this order and the condition recorded for each') }}
                                </caption>
                                <thead>
                                    <tr>
                                        <th scope="col">{{ __('Item') }}</th>
                                        <th scope="col">{{ __('Quantity') }}</th>
                                        <th scope="col">{{ __('Condition') }}</th>
                                        <th scope="col">{{ __('Record a condition') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($ssOrder['lines'] as $ssLine)
                                        @php
                                            /* ONE id per control, and it must be unique across the
                                               whole page: the same product can be on two orders of
                                               this worklist, and a repeated `id` would make a label
                                               point at the wrong order's select. */
                                            $ssControlId = 'ss-return-condition-'
                                                . $ssOrder['order_id'] . '-'
                                                . $ssLine['product_id'] . '-'
                                                . $ssLine['variant_id'];
                                        @endphp
                                        <tr>
                                            <th scope="row">
                                                @if ($ssLine['name'] === null)
                                                    {{-- NAMED AS AN ABSENCE RATHER THAN FILLED IN.
                                                         A line whose stored name is empty gets its
                                                         product id, which is what the merchant can
                                                         actually look up — but it is labelled as an
                                                         id and not presented as a product name. --}}
                                                    <span class="ss-muted">{{ __('Item reference') }}</span>
                                                    <bdi class="ss-num">{{ $ssLine['product_id'] }}</bdi>
                                                @else
                                                    {{ $ssLine['name'] }}
                                                @endif

                                                @if ($ssLine['variant_name'] !== null)
                                                    <span class="ss-muted d-block">{{ $ssLine['variant_name'] }}</span>
                                                @endif

                                                @if ($ssLine['shopper_flagged'])
                                                    {{-- THE SHOPPER'S OWN FLAG, SHOWN AND NEVER USED
                                                         TO NARROW. `OrderController::restoreReturnedStock()`
                                                         consults the restock gate for EVERY line of
                                                         a returned order with a usable product id
                                                         and a positive quantity, ignoring any
                                                         per-line `return` flag — so a worklist that
                                                         hid the unflagged lines would hide exactly
                                                         the lines the gate will still ask about. It
                                                         is a hint about where to look first. --}}
                                                    <span class="ss-badge ss-badge--info d-block mt-1">
                                                        {{ __('Flagged by the shopper') }}
                                                    </span>
                                                @endif
                                            </th>

                                            {{-- A PLAIN COLUMN AND NO `trans_choice`. A pluralised
                                                 phrase would need an Arabic form for each of that
                                                 language's six plural categories, and a wrong one is
                                                 the quietest failure on this screen -- the page
                                                 renders perfectly in the right direction saying
                                                 something a reader would not write. --}}
                                            <td class="ss-num">{{ $ssLine['quantity'] }}</td>

                                            <td>
                                                <span class="ss-badge ss-badge--{{ $ssToneOf($ssLine['condition']) }}">
                                                    <i class="{{ $ssIconOf($ssLine['condition']) }}" aria-hidden="true"></i>
                                                    @switch($ssLine['condition'])
                                                        @case($ssQ::LINE_RESELLABLE)
                                                            {{ __('Can go back on sale') }}
                                                            @break
                                                        @case($ssQ::LINE_WITHHELD)
                                                            {{ __('Not for sale') }}
                                                            @break
                                                        @default
                                                            {{ __('Awaiting inspection') }}
                                                    @endswitch
                                                </span>
                                            </td>

                                            <td>
                                                {{--
                                                    THE CONTROL POSTS TO THE DOOR THAT ALREADY
                                                    EXISTS, and the verdicts offered are the keys of
                                                    `ReturnInspection::VERDICTS` rather than a list
                                                    written here — a hand-written vocabulary is how a
                                                    screen comes to offer a value the door refuses.

                                                    THE VARIANT ID IS THE ONE THE SERVER RESOLVED
                                                    from the order's own `product_json`, never 0 for
                                                    a variant line: the gate the three restock doors
                                                    consult keys a verdict on
                                                    (store, order, product, variant), so a verdict
                                                    filed under the wrong variant would show the
                                                    merchant "damaged" while the goods went back on
                                                    sale.
                                                --}}
                                                <label class="ss-label" for="{{ $ssControlId }}">
                                                    {{ __('Condition of the returned item') }}
                                                </label>
                                                <select class="ss-select ss-return-condition"
                                                        id="{{ $ssControlId }}"
                                                        data-order-id="{{ $ssOrder['order_id'] }}"
                                                        data-product-id="{{ $ssLine['product_id'] }}"
                                                        data-variant-id="{{ $ssLine['variant_id'] }}">
                                                    <option value="">{{ __('Not inspected yet') }}</option>
                                                    @foreach (array_keys($ssInspection::VERDICTS) as $ssVerdict)
                                                        <option value="{{ $ssVerdict }}"
                                                                @selected($ssLine['verdict'] === $ssVerdict)>
                                                            @switch($ssVerdict)
                                                                @case($ssInspection::VERDICT_RESELLABLE)
                                                                    {{ __('Inspected - can go back on sale') }}
                                                                    @break
                                                                @case($ssInspection::VERDICT_DAMAGED)
                                                                    {{ __('Inspected - damaged, not for sale') }}
                                                                    @break
                                                                @case($ssInspection::VERDICT_QUARANTINED)
                                                                    {{ __('Held for inspection - not for sale') }}
                                                                    @break
                                                                @default
                                                                    {{ __('Never arrived - nothing to put back') }}
                                                            @endswitch
                                                        </option>
                                                    @endforeach
                                                </select>
                                                <button type="button"
                                                        class="ss-btn ss-btn--secondary ss-btn--sm mt-2 ss-save-return-condition"
                                                        data-control="{{ $ssControlId }}">{{ __('Save Condition') }}</button>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </x-ss.card>
            @endforeach

            {{--
                PAGING THROUGH `layouts.global-pagination`, the paginator six other admin screens
                already name, built by `OrderReturnQueueController::pagerFor()`.

                THE VIEW NAME IS NOT OPTIONAL. `->links()` with no argument renders Laravel's
                TAILWIND paginator, and this admin has no Tailwind build -- `@vite` appears in zero
                views -- so the controls would not paint at all.
            --}}
            {{ $ssOrders->links('layouts.global-pagination') }}
        @else
            <x-ss.card :title="__('Returns to inspect')">
                {{--
                    THE EMPTY STATE SAYS WHICH EMPTINESS IT IS.

                    A filtered worklist with no rows and an unfiltered one with no rows are different
                    facts, and a single sentence for both is how a merchant concludes the feature is
                    broken. The second sentence names where returns come from, because this screen
                    cannot create one.
                --}}
                @if ($ssAskedState !== '')
                    <p class="ss-muted">
                        {{ __('No order of yours is in that return state. Clear the filter to see them all.') }}
                    </p>
                @else
                    <p class="ss-muted">
                        {{ __('You have nothing to inspect. When a shopper asks to send an item back, that order will appear here.') }}
                    </p>
                @endif

                <a class="ss-btn ss-btn--primary" href="{{ route('order.index') }}">{{ __('Go to your orders') }}</a>
            </x-ss.card>
        @endif
    </div>
</div>
@endif
@endsection

@push('custom-script')
<script>
    /*
     * `RET-002` -- RECORD THE INSPECTED CONDITION OF ONE RETURNED LINE, FROM THE WORKLIST.
     *
     * IT POSTS TO THE SAME DOOR AS THE REFUND SCREEN'S OWN CONTROL and sends the same four keys.
     * `order.return.inspection` answers JSON, which is why this is a request and not a plain form:
     * a form POST to a JSON door leaves the merchant looking at a raw object. The door has no route
     * parameter at all, so there is nothing for a posted `id` to shadow -- the `P1-ORD-04` hazard
     * is a body key OVERRIDING a URL segment, and the door resolves its order and then authorises
     * it with `OrderPolicy::updateStatus`.
     *
     * IT INVENTS NO SENTENCE. Every message shown is the server's own `message`, success or
     * refusal, so this screen and the refund screen cannot start describing the same refusal
     * differently. The only strings here are the generic fallbacks for a status that carries no
     * authored body -- the same three the refund screen falls back to.
     *
     * THE PAGE RELOADS ON SUCCESS, deliberately: the condition badge, the per-order awaiting count
     * and the page's awaiting figure all come from the server, and patching three of them in
     * JavaScript would be a second place that decides what a verdict means. A reload is one.
     */
    document.addEventListener('DOMContentLoaded', function () {
        var buttons = document.querySelectorAll('.ss-save-return-condition');

        Array.prototype.forEach.call(buttons, function (button) {
            button.addEventListener('click', function () {
                var select = document.getElementById(button.getAttribute('data-control'));

                if (!select) {
                    return;
                }

                if (!select.value) {
                    show_toastr('{{ __('Error') }}', '{{ __('Choose a condition for the returned item.') }}', 'error');
                    return;
                }

                /* Disabled for the duration, so a second click cannot file two verdicts for one
                   line. The door upserts anyway -- one row per (store, order, product, variant) --
                   so this is courtesy, not the control. */
                button.disabled = true;

                var body = new FormData();
                body.append('_token', '{{ csrf_token() }}');
                body.append('id', select.getAttribute('data-order-id'));
                body.append('product_id', select.getAttribute('data-product-id'));
                body.append('variant_id', select.getAttribute('data-variant-id'));
                body.append('verdict', select.value);

                fetch('{{ route('order.return.inspection') }}', {
                    method: 'POST',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    body: body
                }).then(function (response) {
                    return response.json().catch(function () {
                        return {};
                    }).then(function (payload) {
                        return { ok: response.ok, status: response.status, payload: payload };
                    });
                }).then(function (result) {
                    var authored = typeof result.payload.message === 'string' && result.payload.message !== '';

                    if (result.ok) {
                        show_toastr('{{ __('Success') }}', authored
                            ? result.payload.message
                            : '{{ __('Condition recorded.') }}', 'success');
                        window.location.reload();
                        return;
                    }

                    button.disabled = false;

                    if (authored) {
                        show_toastr('{{ __('Error') }}', result.payload.message, 'error');
                    } else if (result.status === 403) {
                        show_toastr('{{ __('Error') }}', '{{ __('You are not allowed to do this.') }}', 'error');
                    } else if (result.status === 419) {
                        show_toastr('{{ __('Error') }}', '{{ __('Your session has expired. Please reload the page.') }}', 'error');
                    } else {
                        show_toastr('{{ __('Error') }}', '{{ __('Something went wrong. Please try again.') }}', 'error');
                    }
                }).catch(function () {
                    button.disabled = false;
                    show_toastr('{{ __('Error') }}', '{{ __('Something went wrong. Please try again.') }}', 'error');
                });
            });
        });
    });
</script>
@endpush
