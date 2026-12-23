@extends('layouts.app')

@section('page-title', __('Order Detail'))

@php
    if ($order['deliveryboy_id'] == 0 && $order['order_status'] == 0) {
        $disableSelectBox = false;
    } else {
        $disableSelectBox = true;
    }
@endphp
@section('action-button')
    <div class="text-end d-flex flex-wrap all-button-box justify-content-md-end justify-content-center">

        @if ($order['payment_receipt'])
            <a href="{{ asset($order['payment_receipt']) }}"
                target="_blank" rel="noopener noreferrer" class="ss-btn ss-btn--sm ss-btn--icon ss-btn--secondary" data-bs-toggle="tooltip"
                data-bs-placement="top" title="{{ __('Payment Receipt') }}" aria-label="{{ __('Payment Receipt') }}" download>
                <i class="ti ti-download" aria-hidden="true"></i>
            </a>
        @endif
        @if (module_is_active('AutomaticOrderPrinting'))
            @stack('invoice-button')
        @else
            <a href="{{ route('shippinglabel.pdf', \Illuminate\Support\Facades\Crypt::encrypt($order['id'])) }}"
                target="_blank" rel="noopener noreferrer" class="ss-btn ss-btn--sm ss-btn--icon ss-btn--secondary" data-bs-toggle="tooltip"
                data-bs-placement="top" title="{{ __('Print') }}" aria-label="{{ __('Print') }}">
                <i class="ti ti-printer" aria-hidden="true"></i>
            </a>
        @endif
        <a href="{{ route('order.receipt', \Illuminate\Support\Facades\Crypt::encrypt($order['id'])) }}"
            class="ss-btn ss-btn--sm ss-btn--icon ss-btn--secondary" data-bs-toggle="tooltip" aria-label="{{ __('Receipt') }}"
            data-bs-placement="top" title="{{ __('Receipt') }}"><i class="ti ti-receipt" aria-hidden="true"></i>
        </a>
        {{--
            ORD-008 (GAP-185) -- THE PACKING DOCUMENT WAS BUILT AND NOTHING LINKED IT.

            `order-packing-list/{id}` has a route, a handler (`OrderController::order_packing_list`),
            a view, an `OrderDocumentAccessGuard` entry of its own and `OrderPackingListScreenTest`
            driving all three of its answers -- and no screen in the application named it, so the
            only way to open the picking and packing list was to type the uri. Measured by
            `Tests\Feature\Ui\DeliveredScreenReachabilityTest`, whose census reads route names
            out of comment-stripped sources precisely so that a sentence like this one cannot
            satisfy it.

            It goes HERE, beside its two siblings: the shipping label and the invoice are the other
            two documents 04-C names (`Picking وPacking والباركود والملصقات والفواتير`), both are
            already on this screen, and all three take the same `Crypt::encrypt($order['id'])`
            segment and are guarded by the same middleware entry keyed on the uri.

            `target="_blank"` and `rel="noopener noreferrer"` match the shipping label above rather
            than the receipt: a picking list is printed while the order screen stays open.
        --}}
        <a href="{{ route('order.packing_list', \Illuminate\Support\Facades\Crypt::encrypt($order['id'])) }}"
            target="_blank" rel="noopener noreferrer"
            class="ss-btn ss-btn--sm ss-btn--icon ss-btn--secondary" data-bs-toggle="tooltip"
            aria-label="{{ __('Picking and packing list') }}" data-bs-placement="top"
            title="{{ __('Picking and packing list') }}"><i class="ti ti-package" aria-hidden="true"></i>
        </a>
        {{--
            P2-04-6. THREE THINGS, one of which only breaks in production.

            `config('app.url')`, NOT `env('APP_URL')`. `env()` reads `$_ENV`, which
            `php artisan config:cache` does not populate -- and caching config is the normal
            production posture. So on a cached deployment this button copied
            `/<slug>/order/<cipher>` with NO HOST: a broken link, broken only in production,
            which is why nobody had seen it. (Ledger F48: 29 such calls across host views, three
            distinct variables. The sweep is its own slice; this is the one on this page.)

            `data-ss-copy`, NOT `id`. The full url was stored in the element's `id` and read back
            as `element.id` -- not what the attribute is for, and not valid as an id.

            And the tooltip was a bare English string with no `__()`, so the Arabic page said
            "Copy Link".
        --}}
        <a href="#"
            data-ss-copy="{{ config('app.url') . '/' . $store->slug . '/order/' . \Illuminate\Support\Facades\Crypt::encrypt($order['id']) }}"
            class="ss-btn ss-btn--sm ss-btn--icon ss-btn--secondary" onclick="copyToClipboard(this)"
            title="{{ __('Copy Link') }}" data-bs-toggle="tooltip" data-original-title="{{ __('Click to copy') }}"
            aria-label="{{ __('Copy the public link to this order') }}"><i class="ti ti-link" aria-hidden="true"></i></a>
        @php
            $btn_class = 'btn-info';
            if ($order['order_status'] == 2 || $order['order_status'] == 3) {
                $btn_class = 'btn-danger';
            } elseif ($order['order_status'] == 1) {
                $btn_class = 'btn-success';
            } elseif ($order['order_status'] == 4) {
                $btn_class = ' btn-warning';
            } elseif ($order['order_status'] == 5) {
                $btn_class = 'btn-secondary';
            } elseif ($order['order_status'] == 6 || $order['order_status'] == 8) {
                $btn_class = 'btn-dark';
            }

        @endphp


    </div>
@endsection

@section('breadcrumb')
    <li class="ss-breadcrumb__item"><a class="ss-breadcrumb__link" href="{{ route('order.index') }}">{{ __('Order') }}</a></li>
    <li aria-current="page" class="ss-breadcrumb__item"> {{ __('Items from Order') }} {{ $order['order_id'] }}</li>
@endsection

@section('content')
    @php
        /*
         * P4-F033 — WHICH STATUS MOVES THIS PAGE MAY OFFER. ASKED OF THE WRITER'S OWN MACHINE.
         * =========================================================================================
         *
         * WHAT WAS WRONG. The "Set order status" menu below was five hand-written lists of
         * `delivered_status` integers, one per control, and the `cancel` list read
         * `0, 4, 5, 7, 8`. `FulfilmentStateMachine` — which `Order::order_status_change()` now asks
         * before any arm writes — permits `cancel` out of PENDING ALONE: the rule is literally
         * `$rawFrom != 0 ? MESSAGE_CANCEL_REFUSED : null`. So on a Confirmed, a Picked Up, a
         * Partially Paid and a Pre Order order this page drew "Cancel Order", and the only answer
         * it could ever get back was "The order has been delivered. So you cannot cancel the
         * order." FOUR offered-and-refused controls, measured on the rendered page.
         *
         * The server half was already right and is not touched. What follows is the UI half.
         *
         * THE MACHINE IS THE GATE, AND IT IS ASKED IN EXACTLY ONE PLACE — the `permits()` call in
         * the loop. Nothing below may be offered unless it answers yes, so this menu cannot drift
         * past the server again: narrow the matrix and the controls narrow with it.
         *
         * THE `from` LISTS ARE A NARROWING, AND THEY ARE NOT THE MACHINE'S JOB.
         * =========================================================================================
         *
         * `FulfilmentStateMachine`'s own docblock is explicit that it is NOT a full workflow
         * restriction: "Backwards moves AMONG the in-flight states -- Shipped back to Confirmed,
         * say -- stay permitted, because a merchant correcting a mis-click is a business-rule
         * question". Its matrix is therefore BROADER than this screen's affordances on purpose,
         * and three of them matter:
         *
         *   - it permits `return` out of Confirmed, Picked Up and Shipped. This page has only ever
         *     offered Return Order out of Delivered, and widening that would put undelivered goods
         *     into the return and refund workflow (`return_status = 1`, and `product_return()`
         *     reduces `final_price`) — a material business-rule change, which CLAUDE.md section 2
         *     puts in the escalate-to-owner set.
         *   - it permits `confirmed` out of Picked Up and Shipped, and `pickedup` out of Shipped.
         *     This page offers no backwards step and adding one is a product decision.
         *   - it permits `delivered` out of Delivered (a re-stamp). Not a move, so not offered.
         *
         * So each row keeps the states this screen has ALWAYS drawn it for, written out with the
         * machine's own state constants so a reader can lay them beside `matrix()` — and the
         * machine then has the last word on every one of them. The intersection can only ever
         * remove a control, never add one. Widening any `from` list is a product change and needs
         * an owner decision; it is not a tidy-up.
         *
         * `stateOf()` RATHER THAN THE RAW VALUE for the `from` test, because `delivered_status`
         * really does hold values outside 0..8 — one shipped handler writes the literal `'-'`
         * (`Api\ApiController:10471`). It answers `null` for those, which matches no `from` list,
         * so such an order draws no status menu. That is what it does today: the enclosing
         * condition was `in_array($order['order_status'], [0, 1, 4, 5, 6, 7, 8])`, and 2, 3 and
         * anything unrecognised have never had one. Measured, not assumed.
         */
        $ssFsm = \App\Support\Orders\FulfilmentStateMachine::class;

        $ssRawStatus = $order['order_status'];
        $ssState = $ssFsm::stateOf($ssRawStatus);

        /* Short handles, so the markup below names no status word of its own. */
        $ssConfirmed = $ssFsm::CONFIRMED;
        $ssPickedUp  = $ssFsm::PICKED_UP;
        $ssShipped   = $ssFsm::SHIPPED;
        $ssDelivered = $ssFsm::DELIVERED;
        $ssCancel    = $ssFsm::CANCEL;
        $ssReturn    = $ssFsm::RETURNED;

        $ssScreenOffers = [
            $ssConfirmed => [$ssFsm::PENDING, $ssFsm::STATE_PRE_ORDER],
            $ssPickedUp  => [$ssFsm::PENDING, $ssFsm::STATE_CONFIRMED, $ssFsm::STATE_PARTIALLY_PAID, $ssFsm::STATE_PRE_ORDER],
            $ssShipped   => [$ssFsm::PENDING, $ssFsm::STATE_CONFIRMED, $ssFsm::STATE_PICKED_UP, $ssFsm::STATE_PARTIALLY_PAID, $ssFsm::STATE_PRE_ORDER],
            $ssDelivered => [$ssFsm::PENDING, $ssFsm::STATE_CONFIRMED, $ssFsm::STATE_PICKED_UP, $ssFsm::STATE_SHIPPED, $ssFsm::STATE_PARTIALLY_PAID, $ssFsm::STATE_PRE_ORDER],
            $ssCancel    => [$ssFsm::PENDING, $ssFsm::STATE_CONFIRMED, $ssFsm::STATE_PICKED_UP, $ssFsm::STATE_PARTIALLY_PAID, $ssFsm::STATE_PRE_ORDER],
            $ssReturn    => [$ssFsm::STATE_DELIVERED],
        ];

        $ssStatusMenu = [];

        foreach ($ssScreenOffers as $ssWord => $ssFromStates) {
            if ($ssState === null || ! in_array($ssState, $ssFromStates, true)) {
                continue;
            }

            if (! $ssFsm::permits($ssRawStatus, $ssWord)) {
                continue;
            }

            $ssStatusMenu[$ssWord] = true;
        }

        /*
         * THE GUEST RULE IS THIS SCREEN'S AND SURVIVES THE REWRITE. Return Order has always been
         * gated on `is_guest == 0` as well as on delivery, and the machine knows nothing about it.
         */
        if ($order['is_guest'] != 0) {
            unset($ssStatusMenu[$ssReturn]);
        }
    @endphp
    <div class="row">
    <div class="col-md-12">
            <div class="mt-2 " id="multiCollapseExample1">
                <div class="ss-card">
                    <div class="ss-card__body">
                        <div class="row row-gap  justify-content-end">
                            {{-- GAP-060 / P02-I4. ONE INSTRUCTION FOR BOTH TOOLBAR SELECTS, and the
                                 shape is measured rather than preferred.

                                 WHY NOT ONE HINT PER CONTROL, which is the pattern everywhere else
                                 in this round: each of these columns is `d-flex align-items-center`
                                 and measures **188x40 at 1440px, 340x40 at 390px**, with the select
                                 as its only child. A `<p>` added as a second flex ROW child sits
                                 BESIDE the select and halves it; stacked with `flex-column`, a
                                 ~150-character sentence in a 172px box wraps to seven or eight
                                 lines and takes this toolbar from 40px to roughly 190px. That is a
                                 redesign of the order screen's header, not an instruction.

                                 AND THE FACT IS SHARED, which is what makes one sentence correct
                                 rather than merely convenient. `:1012` and `:1033` below bind
                                 `change` on `#payment_status` and `#delivery_boy` straight to
                                 `order.payment.status` and `order.assign`: both POST IMMEDIATELY,
                                 there is no Save button in this toolbar and no confirmation step,
                                 and both only raise a success toast afterwards. Neither control
                                 says so. `aria-describedby` may name the same id from more than one
                                 control, so describing both from here is exact, not approximate.

                                 It takes its own full-width column FIRST, so the row's gap and its
                                 `justify-content-end` are untouched and the toolbar keeps its shape.

                                 A DESCRIPTION IS NOT A NAME: both selects keep the `aria-label`
                                 they already had, because they have no visible label to fall back
                                 on. --}}
                            <div class="col-12 px-2">
                                <x-ss.field-help for="order-controls">{{ __('The payment status and delivery assignment below save immediately when you change them. There is no Save button for these two and no confirmation step.') }}</x-ss.field-help>
                            </div>
                            <div class="col-xxl-2 col-lg-3 col-sm-4 col-12 px-2 d-flex align-items-center">
                                <div class="btn-group w-100" id="deliver_btn">
                                    <button
                                        {{-- P2-04-6. `ss-badge` + THE SAME TONE THE ORDER LIST USES.
                                             `OrderStatusTone` already answers "what colour is this
                                             status" for `OrderDataTable`; before this, the detail
                                             page answered it differently with `$btn_class`, which
                                             measured 2.52:1 in LIGHT mode -- below AA on the most
                                             prominent control on the page. Added rather than
                                             substituted: `btn`, `btn-badge` and `order_status_btn`
                                             are kept because the dropdown's own behaviour and the
                                             theme's sizing hang off them. --}}
                                        class="btn-badge w-100  d-flex align-items-center  justify-content-between text-wrap  btn {{ $btn_class }} ss-badge ss-badge--{{ \App\Support\OrderStatusTone::for((int) $order['order_status']) }} {{ in_array($order['order_status'], [0, 1, 4, 5, 6]) ? 'dropdown-toggle' : '' }} order_status_btn"
                                        type="button" {{ in_array($order['order_status'], [2, 3]) ? 'data-bs-toggle="dropdown"' : '' }}
                                        data-bs-toggle="dropdown" aria-haspopup="true" aria-expanded="true">
                                        {{ __('Status') }} : {{ $order['order_status_text'] }}
                                    </button>
                                    {{-- P4-F033. `$ssStatusMenu` is built at the top of this
                                         section, and the menu is drawn when it holds something:
                                         the shell is no longer rendered for an order with nothing
                                         to offer, which is what a delivered GUEST order used to
                                         get -- a dropdown containing a heading and no controls. --}}
                                    @if (! empty($ssStatusMenu))
                                        <div class="dropdown-menu ss-menu" data-popper-placement="bottom-start">
                                            <h5 class="dropdown-header text-wrap ss-menu__group" style="font-size: 14px;">{{ __('Set order status') }}</h5>
                                            @if (isset($ssStatusMenu[$ssConfirmed]))
                                                <a class="dropdown-item order_status ss-menu__item" href="#" data-value="{{ $ssConfirmed }}">
                                                    <i class="ti ti-circle-check text-success me-1"></i> {{ __(' Confirmed') }}
                                                </a>
                                                @stack('AddOrderStatus')
                                            @endif
                                            @if (isset($ssStatusMenu[$ssPickedUp]))
                                                <a class="dropdown-item order_status ss-menu__item" href="#" data-value="{{ $ssPickedUp }}">
                                                    <i class="ti ti-package text-success me-1"></i> {{ __(' Picked Up') }}
                                                </a>
                                            @endif
                                            @if (isset($ssStatusMenu[$ssShipped]))
                                                <a class="dropdown-item order_status ss-menu__item" href="#" data-value="{{ $ssShipped }}">
                                                    <i class="ti ti-truck-delivery text-success me-1"></i> {{ __(' Shipped') }}
                                                </a>
                                            @endif
                                            @if (isset($ssStatusMenu[$ssDelivered]))
                                                <a class="dropdown-item order_status ss-menu__item" href="#" data-value="{{ $ssDelivered }}">
                                                    <i class="ti ti-check text-success me-1"></i> {{ __(' Delivered') }}
                                                </a>
                                            @endif
                                            @if (isset($ssStatusMenu[$ssCancel]))
                                                <a class="dropdown-item order_status ss-menu__item ss-menu__item--danger" href="#" data-value="{{ $ssCancel }}">
                                                    <i class="ti ti-ban text-danger me-1"></i> {{ __(' Cancel Order') }}
                                                </a>
                                            @endif
                                            {{--
                                                E13 / D-32 — cancel the order and issue ONE linked
                                                replacement with identical products, quantities and
                                                prices.

                                                `$ssCanReplaceOrder` is computed in
                                                `OrderController::order_view()` and asks the SAME
                                                four questions the service refuses on, so this is
                                                offered only when it could proceed. The service
                                                re-checks all four, including inside its
                                                transaction — this is an affordance, not the
                                                control.

                                                It sits beside Cancel Order because that is what it
                                                is: a cancel plus a reissue, gated on the same
                                                `updateStatus` policy as any other status change.
                                            --}}
                                            @if (!empty($ssCanReplaceOrder))
                                                <a class="dropdown-item ss-menu__item ss-menu__item--danger order_replace"
                                                    href="#"
                                                    data-url="{{ route('order.replace', $order['id']) }}"
                                                    data-confirm="{{ __('Cancel and replace this order?') }}"
                                                    data-text="{{ __('The original order is cancelled and a new order is created with the same products, quantities and prices. The original is kept and linked. This cannot be undone.') }}"
                                                    data-text-yes="{{ __('Yes') }}"
                                                    data-text-no="{{ __('No') }}"
                                                    aria-label="{{ __('Cancel and replace order :id', ['id' => $order['order_id'] ?? $order['id']]) }}">
                                                    <i class="ti ti-refresh text-danger me-1" aria-hidden="true"></i> {{ __('Cancel and Replace') }}
                                                </a>
                                            @endif
                                            {{-- The `is_guest == 0` half of this gate now lives
                                                 beside the rest of the menu's rules, at the top of
                                                 the section: it is this screen's own rule and the
                                                 state machine knows nothing about it, so it is
                                                 written where a reader can see it is not the
                                                 machine's. --}}
                                            @if (isset($ssStatusMenu[$ssReturn]))
                                                <a class="dropdown-item order_status ss-menu__item ss-menu__item--danger" href="#" data-value="{{ $ssReturn }}">
                                                    <i class="ti ti-arrow-back-up text-danger me-1"></i> {{ __(' Return Order') }}
                                                </a>
                                            @endif
                                        </div>
                                    @endif
                                </div>
                            </div>
                            <div class="col-xxl-2 col-lg-3 col-sm-4 col-12  px-2 d-flex align-items-center">
                                {{-- P2-04-6. `ss-select` ADDED, not substituted. Measured in the
                                     running page: this control's options read 4.03:1 in dark mode,
                                     below AA. The existing classes stay because `form-control` and
                                     `select category` may be matched by theme CSS or a handler, and
                                     a restyle that silently removed a hook would break the control
                                     rather than recolour it. --}}
                                {{-- P2.5 detail-note-form-labels-unassociated. This select had NO name of
                                     any kind -- no `<label for>`, no `aria-label`, no `title` -- so it
                                     announced as its selected option only, and it ASSIGNS THE DRIVER. There
                                     is no visible label in this toolbar row to associate, so the name is
                                     given with `aria-label`. `__()` inside a PHP attributes array renders
                                     the translated string directly, so this deliberately does NOT match
                                     `OrderDetailShellContractTest`'s source-level
                                     /\baria-label="\{\{\s*__\(/ ratchet -- that loop (:275-279) inspects
                                     `<a>` tags only. Do not "fix" it into a Blade interpolation. --}}
                                {!! Form::select('delivery_boy', $deliveryboys, $order['deliveryboy_id'], [
                                    'class' => 'form-control select category h-100 ss-select',
                                    'style' => 'padding-right: 35px !important;',
                                    'id' => 'delivery_boy',
                                    'aria-describedby' => 'order-controls-help',
                                    'aria-label' => __('Delivery Boy'),
                                    'disabled' => $disableSelectBox,
                                ]) !!}
                            </div>
                            <div class="col-xxl-2 col-lg-3 col-sm-4 col-12 px-2 d-flex align-items-center">
                                {{-- P2-04-6. TRANSLATED AT THE CALL SITE, not in the model.
                                     `Order::payment_status()` returns `['Paid' => 'Paid', 'Unpaid' => 'Unpaid']`
                                     -- the KEY is what gets posted and stored, the value is only a label, and
                                     the label was rendering in English on the Arabic page. Translating inside
                                     the model would put presentation in the data layer and would surprise any
                                     future caller that reads the values as data (the LynomiaChat fixture seeder
                                     comments on these exact spellings). Mapping here changes only the label. --}}
                                @php
                                    $ssPaymentOptions = collect(App\Models\Order::payment_status())
                                        ->map(fn ($label) => __($label))->all();
                                @endphp
                                {{-- P2-04-6. `ss-select` added; see the delivery select above. --}}
                                {{-- P2.5 detail-note-form-labels-unassociated. Unnamed for the same
                                     reason as the driver select above, and it CHANGES THE PAYMENT STATUS.
                                     See that comment for why `aria-label` and not a Blade interpolation. --}}
                                {{-- `J57`. `data-ss-last-value` carries the STORED value so the script below can put
                                     the select back when the write is refused. Without it the reset guard
                                     (`typeof previous !== 'undefined'`) skips the FIRST refusal and the select
                                     keeps showing a status the column does not hold -- the half-fix is worse
                                     than none, because the merchant then believes the second state. `data-ss-*`
                                     is the convention this file already uses (`data-ss-copy`). --}}
                                {!! Form::select('payment_status', $ssPaymentOptions, $order['payment_status'], [
                                    'class' => 'form-control select category btn-badge h-100 ss-select',
                                    'id' => 'payment_status',
                                    'aria-describedby' => 'order-controls-help',
                                    'aria-label' => __('Payment Status'),
                                    'data-ss-last-value' => $order['payment_status'],
                                ]) !!}
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-sm-12">
            <div class="row" id="printableArea">
                <div class="col-xxl-7">
                    <div class="ss-card">
                        <div class="row">
                            <div class="col-md-6 col-sm-12 col-lg-6 ">
                                <div class="p-3 d-flex gap-3">
                                    <div class="ss-iconbadge ss-iconbadge--info" aria-hidden="true">
                                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 36 36" fill="none">
                                            <path d="M16.98 28.055C17.0959 28.2289 17.291 28.3333 17.5 28.3333C17.709 28.3333 17.9041 28.2289 18.02 28.055C19.4992 25.8364 21.6778 23.0963 23.196 20.3096C24.4099 18.0815 25 16.1811 25 14.5C25 10.3645 21.6355 7 17.5 7C13.3645 7 10 10.3645 10 14.5C10 16.1811 10.5901 18.0815 11.804 20.3096C13.3211 23.0942 15.5039 25.841 16.98 28.055ZM17.5 8.25C20.9462 8.25 23.75 11.0538 23.75 14.5C23.75 15.9668 23.2097 17.6716 22.0983 19.7116C20.7897 22.1137 18.9222 24.5503 17.5 26.5987C16.078 24.5506 14.2104 22.1138 12.9017 19.7116C11.7903 17.6716 11.25 15.9668 11.25 14.5C11.25 11.0538 14.0538 8.25 17.5 8.25Z" fill="currentColor"></path>
                                            <path d="M17.5 18.25C19.5677 18.25 21.25 16.5677 21.25 14.5C21.25 12.4323 19.5677 10.75 17.5 10.75C15.4323 10.75 13.75 12.4323 13.75 14.5C13.75 16.5677 15.4323 18.25 17.5 18.25ZM17.5 12C18.8785 12 20 13.1215 20 14.5C20 15.8785 18.8785 17 17.5 17C16.1215 17 15 15.8785 15 14.5C15 13.1215 16.1215 12 17.5 12Z" fill="currentColor"></path>
                                        </svg>
                                    </div>
                                    {{-- `data-ss-address` IS THE VERIFICATION HOOK. The heading cannot be
                                         one: it is translated, so a browser check that found these two cards
                                         by an English fragment reported "card not found" on the Arabic page
                                         and passed on the English one. Same lesson as the dashboard's
                                         `data-ss-list`. --}}
                                    <h5 class="d-flex align-items-center mb-0" data-ss-address="shipping">{{ __('Shipping Information') }}</h5>
                                </div>

                                <div class="ss-card__body pb-3 pt-0">
                                    <address class="mb-0 text-sm">
                                        <dl class="ss-deflist">
                                            <dt class="ss-deflist__key">{{ __('Name') }}</dt>
                                            <dd class="ss-deflist__val">
                                                {{ !empty($order['delivery_informations']['name']) ? $order['delivery_informations']['name'] : '' }}
                                            </dd>
                                            <dt class="ss-deflist__key">{{ __('Email') }}</dt>
                                            <dd class="ss-deflist__val">
                                                {{ !empty($order['delivery_informations']['email']) ? $order['delivery_informations']['email'] : '' }}
                                            </dd>
                                            <dt class="ss-deflist__key">{{ __('City') }}</dt>
                                            <dd class="ss-deflist__val">
                                                {{ !empty($order['delivery_informations']['city']) ? $order['delivery_informations']['city'] : '' }}
                                            </dd>
                                            <dt class="ss-deflist__key">{{ __('State') }}</dt>
                                            <dd class="ss-deflist__val">
                                                {{ !empty($order['delivery_informations']['state']) ? $order['delivery_informations']['state'] : '' }}
                                            </dd>
                                            <dt class="ss-deflist__key">{{ __('Country') }}</dt>
                                            <dd class="ss-deflist__val">
                                                {{ !empty($order['delivery_informations']['country']) ? $order['delivery_informations']['country'] : '' }}
                                            </dd>
                                            <dt class="ss-deflist__key">{{ __('Postal Code') }}</dt>
                                            <dd class="ss-deflist__val">
                                                {{ !empty($order['delivery_informations']['post_code']) ? $order['delivery_informations']['post_code'] : '' }}
                                            </dd>
                                            <dt class="ss-deflist__key">{{ __('Phone') }}</dt>
                                            <dd class="ss-deflist__val">
                                                <a href="https://api.whatsapp.com/send?phone={{ !empty($order['delivery_informations']['phone']) ? $order['delivery_informations']['phone'] : '' }}&amp;text=Hi"
                                                    target="_blank" rel="noopener noreferrer">
                                                    {{ !empty($order['delivery_informations']['phone']) ? $order['delivery_informations']['phone'] : '' }}
                                                </a>
                                            </dd>
                                        </dl>
                                    </address>
                                </div>
                            </div>
                            <div class="col-md-6 col-sm-12 col-lg-6 ">
                            <div class="p-3 d-flex gap-3">
                                <div class="ss-iconbadge ss-iconbadge--danger" aria-hidden="true">
                                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 36 36" fill="none">
                                        <path d="M27.1475 22.2505V22.2605C27.1421 22.9341 26.5923 23.4806 25.9175 23.4806H10.0834C9.40525 23.4806 8.85336 22.9287 8.85336 22.2505V13.0835C8.85336 12.4053 9.40525 11.8534 10.0834 11.8534H25.9175C26.5956 11.8534 27.1475 12.4053 27.1475 13.0835V22.2505ZM25.9175 10.98H10.0834C8.924 10.98 7.98 11.924 7.98 13.0835V22.2506C7.98 23.41 8.924 24.354 10.0834 24.354H25.9175C27.0769 24.354 28.0209 23.41 28.0209 22.2506V13.0835C28.0209 11.924 27.0769 10.98 25.9175 10.98Z" fill="currentColor" stroke="currentColor" stroke-width="0.04" />
                                        <path d="M27.1475 15.9801H8.85336V14.3534H27.1475V15.9801ZM27.5842 13.48H8.4167C8.17564 13.48 7.98 13.6756 7.98 13.9167V16.4168C7.98 16.6579 8.17564 16.8535 8.4167 16.8535H27.5843C27.8253 16.8535 28.021 16.6579 28.021 16.4168V13.9167C28.0209 13.6756 27.8253 13.48 27.5842 13.48Z" fill="currentColor" stroke="currentColor" stroke-width="0.04" />
                                        <path d="M14.2503 19.314H10.9168C10.6757 19.314 10.4801 19.5096 10.4801 19.7507C10.4801 19.9917 10.6757 20.1873 10.9168 20.1873H14.2503C14.4913 20.1873 14.687 19.9917 14.687 19.7506C14.687 19.5096 14.4913 19.314 14.2503 19.314Z" fill="currentColor" stroke="currentColor" stroke-width="0.04" />
                                        <path d="M16.7504 20.98H10.9168C10.6757 20.98 10.4801 21.1756 10.4801 21.4167C10.4801 21.6578 10.6757 21.8534 10.9168 21.8534H16.7504C16.9914 21.8534 17.1871 21.6578 17.1871 21.4167C17.1871 21.1756 16.9914 20.98 16.7504 20.98Z" fill="currentColor" stroke="currentColor" stroke-width="0.04" />
                                    </svg>
                                </div>
                                <h5 class="d-flex align-items-center mb-0" data-ss-address="billing">{{ __('Billing Information') }}</h5>
                            </div>

                                <div class="ss-card__body pb-3 pt-0">
                                    <dl class="ss-deflist">
                                        <dt class="ss-deflist__key">{{ __('Name') }}</dt>
                                        <dd class="ss-deflist__val">
                                            {{ !empty($order['billing_informations']['name']) ? $order['billing_informations']['name'] : '' }}
                                        </dd>
                                        <dt class="ss-deflist__key">{{ __('Email') }}</dt>
                                        <dd class="ss-deflist__val">
                                            {{ !empty($order['billing_informations']['email']) ? $order['billing_informations']['email'] : '' }}
                                        </dd>
                                        <dt class="ss-deflist__key">{{ __('City') }}</dt>
                                        <dd class="ss-deflist__val">
                                            {{ !empty($order['billing_informations']['city']) ? $order['billing_informations']['city'] : '' }}
                                        </dd>
                                        <dt class="ss-deflist__key">{{ __('State') }}</dt>
                                        <dd class="ss-deflist__val">
                                            {{ !empty($order['billing_informations']['state']) ? $order['billing_informations']['state'] : '' }}
                                        </dd>
                                        <dt class="ss-deflist__key">{{ __('Country') }}</dt>
                                        <dd class="ss-deflist__val">
                                            {{ !empty($order['billing_informations']['country']) ? $order['billing_informations']['country'] : '' }}
                                        </dd>
                                        <dt class="ss-deflist__key">{{ __('Postal Code') }}</dt>
                                        <dd class="ss-deflist__val">
                                            {{ !empty($order['billing_informations']['post_code']) ? $order['billing_informations']['post_code'] : '' }}
                                        </dd>
                                        <dt class="ss-deflist__key">{{ __('Phone') }}</dt>
                                        <dd class="ss-deflist__val">
                                            <a href="https://api.whatsapp.com/send?phone={{ !empty($order['billing_informations']['phone']) ? $order['billing_informations']['phone'] : '' }}&amp;text=Hi"
                                                target="_blank" rel="noopener noreferrer">
                                                {{ !empty($order['billing_informations']['phone']) ? $order['billing_informations']['phone'] : '' }}
                                            </a>
                                        </dd>
                                    </dl>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="ss-card">
                        <div class="ss-card__header d-flex justify-content-between">
                            <h4 class="mb-0">{{ __('Items from Order') }} {{ $order['order_id'] }} </h4>
                        </div>
                        <div class="ss-card__body">
                            @php
                                /* P2-04-6. ONE query each, scoped to the ORDER's store.
                                   Not the CALLER's: the platform operator legitimately opens another store's order
                                   (the operator limb is first in both OrderController::mayUseOrderScreen() and
                                   OrderDocumentAccessGuard), so `getCurrentStore()` here would blank the line items
                                   for exactly the principal the guard admits. `order_detail()` now returns the
                                   order's own store_id for this. */
                                $ssOrderStore = $order['store_id'] ?? null;

                                $ssItemProductIds = collect($order['product'])->pluck('product_id')->filter()->unique();
                                $ssItemVariantIds = collect($order['product'])->pluck('variant_id')->filter()->unique();

                                $ssItemProducts = $ssOrderStore === null || $ssItemProductIds->isEmpty()
                                    ? collect()
                                    : \App\Models\Product::whereIn('id', $ssItemProductIds)
                                        ->where('store_id', $ssOrderStore)->get()->keyBy('id');

                                $ssItemVariants = $ssOrderStore === null || $ssItemVariantIds->isEmpty()
                                    ? collect()
                                    : \App\Models\ProductVariant::whereIn('id', $ssItemVariantIds)
                                        ->where('store_id', $ssOrderStore)->get()->keyBy('id');
                            @endphp
                            <div class="table-responsive">
                                <table class="table ss-table">
                                    <thead>
                                        <tr>
                                            <th>{{ __('Item') }}</th>
                                            <th>{{ __('Quantity') }}</th>
                                            @if ($order['order_status'] == 1)
                                                <th>{{ __('Downloadable Product') }}</th>
                                            @endif
                                            <th>{{ __('Total') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($order['product'] as $item)
                                            @php
                                                /* P2-04-6. Two lookups that used to run PER ITEM and carried NO store
                                                   predicate. `Product` and `ProductVariant` both register no StoreScope
                                                   and neither is in config/tenancy.php's `scoped_models`, so
                                                   `Product::where('id', $item['product_id'])` returned whichever product
                                                   held that id -- and the only field read from it is
                                                   `downloadable_product`, which this view turns into a download link.
                                                   Measured: store A's order naming store B's product id rendered store
                                                   B's file path. `product_json` is written at checkout from the cart,
                                                   and S19 established a cart can carry a foreign product id.

                                                   Both are now resolved once, above the loop, against the ORDER's store
                                                   (see $ssItemProducts below). */
                                                $product = $ssItemProducts[$item['product_id'] ?? null] ?? null;
                                                $variant = $ssItemVariants[$item['variant_id'] ?? null] ?? null;
                                            @endphp

                                            <tr>
                                                <td class="total">
                                                    {{-- P2-04-6. TEXT, NOT A LINK. It was `<a href="#">`: a link to
                                                         nowhere on every line item, which a keyboard user tabs to
                                                         and a screen reader announces as a link. It also measured
                                                         2.59:1 in light mode, because an anchor inherits the brand
                                                         colour on a white surface -- F9's case a third time. A line
                                                         item is a record of what was ordered, including products
                                                         that have since been deleted, so there is nothing it can
                                                         reliably link to. --}}
                                                    <span class="h6 text-sm ss-text-strong">{{ $item['name'] }}</span> <br>
                                                    <span class="text-sm"> {{ $item['variant_name'] }} </span>
                                                    {{-- INV-006. WAS THIS LINE SOLD BEYOND AVAILABLE STOCK?
                                                         `place_order()` writes product_json from the cart list
                                                         verbatim, so the basket slice's `availability` key is
                                                         already on every line of every order placed since and
                                                         nothing read it: a pre-ordered line printed here exactly
                                                         like one on the shelf. The word, not the colour, carries
                                                         the meaning, and a line from before that slice has no key
                                                         at all and is left unmarked rather than called in stock. --}}
                                                    @if (\App\Support\Commerce\SaleAvailability::lineWasBackorder($item))
                                                        <br><span class="ss-badge ss-badge--info"
                                                                  data-ss-line-backorder="1">{{ \App\Support\Commerce\SaleAvailability::backorderLineLabel() }}</span>
                                                        <br><span class="text-sm">{{ \App\Support\Commerce\SaleAvailability::backorderLineNote() }}</span>
                                                        {{-- `INV-006` (i). THE DATE PROMISED AT THE SALE, if the record carries one.
                                                             `lineBackorderPromise()` reads only a backorder line's own strict date and
                                                             answers null for a legacy line, so this prints nothing for an order placed
                                                             before the promise feature -- clause (iii) -- and no colour carries meaning
                                                             because this screen is printed in black and white. --}}
                                                        @php $ssLinePromise = \App\Support\Commerce\SaleAvailability::lineBackorderPromise($item); @endphp
                                                        @if ($ssLinePromise !== null)
                                                            <br><span class="text-sm" data-ss-line-backorder-promise="1">{{ \App\Support\Commerce\SaleAvailability::orderLinePromisedArrivalNote($ssLinePromise) }}</span>
                                                        @endif
                                                    @endif
                                                    {{-- `J62` / `PRD-005` clause (ii). WHICH BUNDLE THIS LINE WAS BOUGHT AS.
                                                         The same shape as the backorder badge above: a key the two cart
                                                         readers already write onto every basket line, and therefore onto
                                                         every `product_json` line of every order placed afterwards, read
                                                         back by one class. `BundleOrderLine::sentence()` names the members
                                                         and quantities from the order's OWN sibling lines and issues no
                                                         query -- a catalogue lookup from an order line is the shape this
                                                         view's own note above records as a measured cross-tenant read, and
                                                         an order is a record of what was bought rather than of today's
                                                         catalogue. A line from before this feature has no key at all and
                                                         is left unmarked. --}}
                                                    @php $ssLineBundleSentence = \App\Support\Commerce\BundleOrderLine::sentence($item, $order['product']); @endphp
                                                    @if ($ssLineBundleSentence !== '')
                                                        {{-- THE GROUP MARKER WRAPS THE BADGE AND THE SENTENCE TOGETHER, which is
                                                             the shopper screen's shape too. It used to sit on the badge alone, and
                                                             the two screens therefore needed two different readers: a harness that
                                                             found the marker here read the label and NOT the members, which is what
                                                             this screen exists to show. One marker per bought-as-a-bundle line, on
                                                             an element containing everything that line says about it. --}}
                                                        <br><span data-ss-line-bundle="{{ \App\Support\Commerce\BundleOrderLine::groupOn($item) }}"><span class="ss-badge ss-badge--info">{{ \App\Support\Commerce\BundleOrderLine::label(\App\Support\Commerce\BundleOrderLine::on($item)['kind'] ?? '') }}</span><br><span class="text-sm">{{ $ssLineBundleSentence }}</span></span>
                                                    @endif

                                                    {{-- `PRD-003` / `PRD-004`. WHAT THE SHOPPER ASKED THIS STORE TO MAKE.
                                                         *«حفظ خيارات التخصيص … في سجل الطلب»* — and this is the read
                                                         that makes the record useful: a merchant filling the order has
                                                         to see the engraving on the line it belongs to.

                                                         THE PAIRS AND NOT ONE SENTENCE, unlike the shopper's basket.
                                                         This cell is where the work is read off, so each field gets its
                                                         own row; `CustomisationOrderLine::sentence()` is for the
                                                         surfaces that have room for one line.

                                                         FROM THE LINE'S OWN KEY AND NOT FROM THE PIVOT, which is a
                                                         correctness point rather than a performance one:
                                                         `ProductCustomisations::attachCartToOrder()` nulls `cart_id`
                                                         as it stamps `order_id`, so after checkout the rows no longer
                                                         say which LINE each answer came from — and two
                                                         differently-engraved copies of one product are now two lines.
                                                         A per-line read from the pivot would print both engravings
                                                         under both. `CustomisationOrderLine` issues no query at all,
                                                         which this view's own note above explains is also why a
                                                         catalogue lookup from an order line is forbidden here.

                                                         THE LABEL IS THE MERCHANT'S OWN WORDING, SNAPSHOT AT THE TIME
                                                         — never `__()`, which would print a lookup key for an Arabic
                                                         store, and never re-read from the live field, which would
                                                         rewrite a past receipt when a field is renamed. A line from
                                                         before this feature has no key and is left unmarked. --}}
                                                    @php $ssLineCustomisations = \App\Support\Catalogue\CustomisationOrderLine::on($item); @endphp
                                                    @if ($ssLineCustomisations !== [])
                                                        <br><span data-ss-line-customisation="{{ count($ssLineCustomisations) }}">
                                                            <span class="ss-badge ss-badge--info">{{ __('Personalised') }}</span>
                                                            @foreach ($ssLineCustomisations as $ssAnswer)
                                                                <br><span class="text-sm ss-text-strong">{{ $ssAnswer['label'] }}:</span>
                                                                <span class="text-sm">{{ $ssAnswer['value'] !== '' ? $ssAnswer['value'] : __('an uploaded file') }}</span>
                                                                {{-- `PRICE-003`. WHAT THE CUSTOMER PAID FOR IT, beside what to make.
                                                                     The independent review of that slice found this screen printing
                                                                     the label and the value and NOT the amount, while the Flutter
                                                                     admin app prints all three from the same recorded key -- so a
                                                                     merchant reading the web screen could not tell which answers
                                                                     carried a charge, which is the one question the shared reader
                                                                     says it exists to answer.

                                                                     THE ORDER'S OWN STORE, EXPLICITLY. `currency_format_with_sym()`
                                                                     falls back to the ambient resolution with no store, which on a
                                                                     panel route is the MERCHANT's current store -- the same store
                                                                     here, but only by coincidence of who is looking. The third
                                                                     argument is deliberately absent: it makes that helper re-read
                                                                     the product's own price and discard the amount handed to it.

                                                                     A line from before this feature has no key and renders
                                                                     nothing; `isCharged()` is false for '0.00' as well as for an
                                                                     absence, so a free answer is not annotated either. --}}
                                                                @if (\App\Support\Catalogue\CustomisationSurcharge::isCharged((string) ($ssAnswer[\App\Support\Catalogue\CustomisationSurcharge::KEY] ?? '0')))
                                                                    <span class="text-sm ss-muted" data-ss-line-customisation-charge="1">{{ __('(+:amount)', ['amount' => currency_format_with_sym($ssAnswer[\App\Support\Catalogue\CustomisationSurcharge::KEY], $order['store_id'] ?? null)]) }}</span>
                                                                @endif
                                                            @endforeach
                                                        </span>
                                                    @endif
                                                </td>
                                                <td>
                                                    @if ($order['paymnet_type'] == 'POS')
                                                        {{ $item['quantity'] }}
                                                    @else
                                                        {{ $item['qty'] }}
                                                    @endif
                                                </td>
                                                {{-- P2-04-6. ONE condition, the SAME one the header uses.
                                                     It read `@if ($product || $variant)` wrapped around
                                                     `@if ($order['order_status'] == 1)`, while the header only
                                                     asks the second -- so a DELIVERED order naming a product that
                                                     has since been deleted rendered three cells against four
                                                     headers and slid Total under "Downloadable Product". The cell
                                                     is now emitted whenever the header is, and what goes INSIDE it
                                                     is the only thing the product's existence decides.

                                                     `text-white` is also gone from the icon: it overrode the
                                                     button's own `--ss-onbrand` colour and left that one icon at
                                                     2.59:1 on the merchant's brand while every other
                                                     `.btn-primary` on the page is correct. --}}
                                                @if ($order['order_status'] == 1)
                                                    @php
                                                        $ssDownloads = array_values(array_filter([
                                                            $variant->downloadable_product ?? null,
                                                            $product->downloadable_product ?? null,
                                                        ]));
                                                    @endphp
                                                    <td>
                                                        @if (!empty($ssDownloads))
                                                            @foreach ($ssDownloads as $ssFile)
                                                                <a class="downloadable_product_{{ $item['product_id'] }}"
                                                                    href="{{ get_file($ssFile) }}"
                                                                    download style="display: none;"></a>
                                                            @endforeach
                                                            <button
                                                                class="download-btn action-btn btn-primary btn btn-sm align-items-center"
                                                                data-bs-toggle="tooltip" data-bs-placement="top"
                                                                title="{{ __('Download') }}"
                                                                aria-label="{{ __('Download :name', ['name' => $item['name'] ?? '']) }}"
                                                                data-product-id="{{ $item['product_id'] }}">
                                                                <i class="ti ti-download" aria-hidden="true"></i>
                                                            </button>
                                                        @else
                                                            -
                                                        @endif
                                                    </td>
                                                @endif
                                                <td>
@if ($order['paymnet_type'] == 'POS')
    {{ order_currency_format_with_sym(($item['orignal_price'] ?? 0) * ($item['quantity'] ?? 0), $order['id']) }}
@else
    @if (module_is_active('ProductPricing') && isset($item['sale_price']))
        {{ order_currency_format_with_sym($item['sale_price'] ?? 0, $order['id']) }}
    @else
        {{ order_currency_format_with_sym($item['final_price'] ?? 0, $order['id']) }}
    @endif
@endif                                                </td>


                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                            <div class="sub-total-footer">
                                <ul class="list-unstyled mt-4">
                                    <li class="d-flex justify-content-end">
                                        <span>{{ __('Sub Total') }} :</span>
                                        <span
<span class="text-start ps-3"><b>{{ order_currency_format_with_sym($order['sub_total'] ?? 0, $order['id'] ?? ($order['order_id'] ?? 0)) }}</b></span>                                    </li>
                                    <li class="d-flex justify-content-end">
                                        <span>{{ __('Estimated Tax') }} :</span>
                                        <span class="text-start ps-3"><b>
                                            
                                            
@if ($order['paymnet_type'] == 'POS')
    {{ order_currency_format_with_sym($order['tax_price'] ?? 0, $order['id']) }}
@else
    {{ order_currency_format_with_sym($order['tax_price'] ?? 0, $order['id']) }}
@endif                                                
                                                
                                            </b></span>
                                    </li>
                                    @if ($order['paymnet_type'] == 'POS')
                                        <li class="d-flex justify-content-end">
                                            <span>{{ __('Discount') }} :</span>
                                            <span
                                            
class="text-start ps-3"><b>{{ order_currency_format_with_sym($order['coupon_price'] ?? 0, $order['id']) }}</b></span>                                                
                                                
                                                
                                                
                                        </li>
                                    @else
                                    
                                    
<li class="d-flex justify-content-end">
                                    <span>{{ __('Discount') }} :</span>
                                    <span class="text-start ps-3"><b>{{ order_currency_format_with_sym($order['coupon_info']['discount_amount'] ?? 0, $order['id']) }}</b></span>
                                </li>
                            @endif
                            @stack('savePriceShowAdminOrder')
                            <li class="d-flex justify-content-end">
                                <span>{{ __('Delivered Charges') }} :</span>
                                <span class="text-start ps-3"><b>{{ order_currency_format_with_sym($order['delivered_charge'] ?? 0, $order['id']) }}</b></span>
                            </li>
                            <li class="d-flex justify-content-end">
                                <span><b>{{ __('Grand Total') }} :</b></span>
                                <span class="text-start ps-3"><b>{{ order_currency_format_with_sym($order['final_price'] ?? 0, $order['id']) }}</b></span>
                            </li>

<li class="d-flex justify-content-end">
    <span>{{ __('Return') }} :</span>
    <span class="text-start ps-3"><b>{{ order_currency_format_with_sym($order['return_price'] ?? 0, $order['id']) }}</b></span>
</li>
<li class="d-flex justify-content-end">
                                        <span>{{ __('Payment Type') }} :</span>
                                        <span class="text-start ps-3"><b>{{ $order['paymnet_type'] }}</b></span>
                                    </li>


@if(!empty($order['shipping_method']))
<li class="d-flex justify-content-end">
    <span>{{ __('Shipping Method') }} :</span>
    <span class="text-start ps-3">
        <b>{{ $order['shipping_method'] }}</b>
    </span>
</li>
@endif



                                    {{-- P2-04-11. WHICH PATH CREATED THIS ORDER.

                                         Two different statements, not one with a blank value. A
                                         recorded source is named; an unrecorded one says so IN
                                         WORDS rather than showing a dash, because this page has
                                         the room and because "-" beside the labelled rows around
                                         it reads as "the field is empty" instead of "nobody
                                         recorded this". Orders written before the column existed
                                         are in the second case -- and so are orders from writers
                                         the host may not edit (F148, `LotteryPrizes`), which is
                                         why this row states the absence WITHOUT inferring the
                                         order's age. Presenting any of them as storefront orders
                                         is the one thing this row must not do.

                                         `$orderSource` is passed by `OrderController::order_view`
                                         and is store-scoped there; it is NOT part of
                                         `order_detail()`'s array, so no API payload changed. --}}
                                    <li class="d-flex justify-content-end">
                                        <span>{{ __('Source') }} :</span>
                                        <span class="text-start ps-3">
                                            @if (\App\Models\Order::orderSourceLabel($orderSource ?? null) !== null)
                                                <b>{{ \App\Models\Order::orderSourceLabel($orderSource) }}</b>
                                            @else
                                                <b title="{{ __('The source of this order was not recorded.') }}">{{ __('Not recorded') }}</b>
                                            @endif
                                        </span>
                                    </li>
                                    <li class="d-flex justify-content-end">
                                        <span>{{ __('Order Status') }} :</span>
                                        <span class="text-start ps-3"><b>{{ $order['order_status_text'] }}</b></span>
                                    </li>
                                    {{--
                                        `P04-RET-02` -- THE RETURN WINDOW THAT APPLIES TO THIS
                                        ORDER. Owner Decision 10, 2026-12-05.

                                        THIS LINE PRINTED A HARD-CODED `-` FOR EVERY ORDER EVER
                                        SHOWN. The label said *"Last Return Date"*, the value was
                                        the literal dash, and nothing anywhere computed it -- the
                                        merchant-facing half of the same gap `14f514dcf` closed on
                                        the shopper's side, where an accessor answered the ORDER
                                        DATE under the label *"Returned on"*. There was no window
                                        to print, so there was nothing a non-dash could have said.

                                        Now it answers from `Order::order_detail()`'s own
                                        `return_window_*` keys, which is the SAME answer the
                                        shipped Flutter admin app receives from
                                        `Api\DashboardController::ViewOrder` -- one computation,
                                        two surfaces, so the web screen and the app cannot disagree
                                        about a customer's entitlement.

                                        THE DASH SURVIVES AS ONE OF FIVE ANSWERS, not as the only
                                        one: an order with no recorded policy (every order placed
                                        before this change) and an order with no recorded delivery
                                        date each say so in words, because *"do not invent a
                                        delivery date for historical orders where evidence is
                                        missing"* applies to what the MERCHANT is shown too. A
                                        merchant told a window closed on a date the platform
                                        fabricated would refuse a real claim on it.
                                    --}}
                                    <li class="d-flex justify-content-end">
                                        <span>{{ __('Last day to return') }} :</span>
                                        <span class="text-start ps-3">
                                            @switch($order['return_window_state'] ?? \App\Services\ReturnWindowPolicy::STATE_NOT_RECORDED)
                                                @case(\App\Services\ReturnWindowPolicy::STATE_OPEN)
                                                    <b>{{ \Carbon\Carbon::parse($order['return_window_closes_on'])->translatedFormat('F j, Y') }}</b>
                                                    @if (($order['return_window_days_left'] ?? null) !== null)
                                                        <span>({{ __(':count days left', ['count' => $order['return_window_days_left']]) }})</span>
                                                    @endif
                                                    @break
                                                @case(\App\Services\ReturnWindowPolicy::STATE_CLOSED)
                                                    <b>{{ __('Returns closed on :date', ['date' => \Carbon\Carbon::parse($order['return_window_closes_on'])->translatedFormat('F j, Y')]) }}</b>
                                                    @break
                                                @case(\App\Services\ReturnWindowPolicy::STATE_NOT_DELIVERED)
                                                    <b>{{ __('The return window starts when this order is delivered.') }}</b>
                                                    @break
                                                @case(\App\Services\ReturnWindowPolicy::STATE_DELIVERY_DATE_NOT_RECORDED)
                                                    <b>{{ __('This order has no recorded delivery date, so no return window can be shown.') }}</b>
                                                    @break
                                                @default
                                                    <b>{{ __('No return policy was recorded for this order.') }}</b>
                                            @endswitch
                                        </span>
                                    </li>
                                    {{-- The carve-out is stated beside the window on the merchant's
                                         screen as well as the shopper's: a merchant reading
                                         "Returns closed" is the person who will refuse a claim for
                                         damaged goods, and Decision 10 forbids the setting removing
                                         that right. --}}
                                    @if (($order['return_window_state'] ?? null) === \App\Services\ReturnWindowPolicy::STATE_CLOSED)
                                        <li class="d-flex justify-content-end">
                                            <span class="text-start">{{ __('Defective, incorrect or misdescribed goods keep their statutory return rights regardless of this window.') }}</span>
                                        </li>
                                    @endif
                                </ul>
                                @if(isset($order['additional_note']) || isset($order['payment_comment']))
                                <div>
                                    <span class="text-danger"><b>{{ __('Note') }} :</b></span>
                                    <span class="text-start ps-3"><p>{{ $order['additional_note'] ?? ($order['payment_comment'] ?? '-') }}</p></span>
                                </div>
                                @endif
                            </div>
                        </div>
                    </div>
                    @stack('OrderPartialPaymentView')
                </div>
                <div class="col-xxl-5">
                    {{--
                        ORD-008 (GAP-185) — THE PICKING AND PACKING STAGE, ABOVE THE ORDER NOTES.

                        THIS IS THE NAVIGATION, and there is deliberately no screen of its own: the
                        parcel, the picking list, the shipping label, the invoice and the status
                        menu are all already on this page, so a merchant picking and packing is
                        standing here. The project's own standard is that *"an unreachable screen
                        ... is not complete product delivery"*, and the packing DOCUMENT was exactly
                        that until a link was added a few lines above — built, guarded, tested, and
                        named by nothing.

                        NOT behind `@permission`, unlike the Order Notes card below it. The CARD is
                        readable by anyone who may open this screen, because a packer holding `Show
                        Order` needs to see where the parcel is; the CONTROLS are drawn only from
                        `$ssFulfilmentTargets`, which `OrderController::order_view()` leaves empty
                        for a caller the `updateStatus` policy refuses. A Laratrust `@permission`
                        here would also be the wrong gate: it answers nothing about WHICH store's
                        order this is, and `Order` is not in `config/tenancy.php`'s `scoped_models`.
                    --}}
                    @include('order.partials.delivery-detail-edit')

                    @include('order.partials.fulfilment-stage')

                    {{-- INV-008. THE RECORDED SHIPMENTS, WHAT IS STILL TO SHIP, AND THE FORM THAT
                         RECORDS A PARCEL. Beneath ORD-008's card because the sequence a merchant
                         works in is pick, pack, then hand over -- and because the two are separate
                         additive dimensions: neither writes the other, and an order may be packed
                         with nothing shipped or shipped with nothing recorded as packed. The card
                         states its own unavailability rather than drawing nothing, because the
                         migrations are development-and-test only until an owner authorises them. --}}
                    @include('order.partials.shipments')

                    {{-- RET-003 / RET-004 / RET-007. Draws nothing when this order records no
                         exchange, so the common case is unchanged. See the partial's own header
                         for why a card is needed at all on a screen the exchange deliberately
                         does not touch. --}}
                    @include('order.partials.exchange-record')

                    {{-- `P04-COD-01`. THE CASH COLLECTION, AND THE FORM THAT RECORDS IT.

                         HERE, BENEATH THE FULFILMENT CARDS, because the sequence a merchant works
                         in is pack, hand over, then take the money -- and because the payment
                         control at the top of this screen now REFUSES `Paid` on a COD order with
                         no authoritative collection. Until this card there was nothing anywhere in
                         `resources/views/` that posted to the door which satisfies that refusal:
                         the merchant was refused the status and offered no way to earn it.

                         DRAWS NOTHING on an order that is not cash-on-delivery, so the common case
                         is unchanged -- and when it does draw, it says WHICH of five situations it
                         is in rather than going blank. See the partial's own header. --}}
                    @include('order.partials.cod-collection')

                    @permission('Manage Order Note')
                    <div class="ss-card p-0">
                        <div class="ss-card__header d-flex justify-content-between pb-0">
                            <h4 class="mb-4">{{ __('Order Notes') }}</h4>
                        </div>
                        <div class="card-body ss-card__body">
                            {{-- D-25 STEP 3 — ONE BLOCK, WHERE THERE WERE FIVE.

                                 The five `@elseif` branches differed in exactly one token: the
                                 tone class. PROVED rather than asserted — normalising whitespace
                                 and substituting that class made all five byte-identical, 912
                                 characters each. So this is one block and four copies of the
                                 delete form are gone, which is what
                                 `OrderDetailContractTest::test_every_note_has_exactly_one_delete_control`
                                 was written to guard.

                                 F180 IS NOW FIXED, AND THE `@if` THAT DROPPED A NOTE IS GONE.
                                 `timelineTone()` used to return NULL for a shape none of the five
                                 branches matched, and this loop skipped it, reproducing the old
                                 chain's missing `@else` deliberately: D-25 Step 3's condition was
                                 to preserve behaviour. Three of the four `order_notes` writers
                                 produce such shapes, measured as 5 rendered blocks against 8
                                 stored rows. The method now returns `''` and is NON-NULLABLE, so
                                 there is no value that means "skip" and this loop renders every
                                 note; an unmatched one gets the base `note-bg-color` styling with
                                 no tint, which is already contrast-checked in both themes. --}}
                            @foreach ($order_notes as $note)
                                @php($ssNoteTone = $note->timelineTone())
                                    <div class="card">
                                        <div class="card-header note-bg-color {{ $ssNoteTone }}">
                                            <span class="tl-btn licence-btn ">
                                                {{ $note->notes }}
                                            </span>
                                            <div class="cart-time-wrapper">
                                                {{-- P2-04-6. The author comes from
                                                     `order_notes.created_by`, added by that slice;
                                                     before it, this read `Auth::user()->name` —
                                                     the name of whoever was LOOKING at the page, so
                                                     one note read "by Amina" to Amina and "by
                                                     Khalid" to Khalid. `authorNameFor()` returns
                                                     null for a system note and for an author
                                                     outside the viewer's tenant, and the partial
                                                     renders nothing then. --}}
                                                <span
                                                    class="time">{{ $note->created_at->format('d M Y h:i A') }}</span>
                                                @include('order.partials.note-author', ['note' => $note])
                                                @permission('Delete Order Note')
                                                {!! Form::open([
                                                    'method' => 'DELETE',
                                                    'route' => ['order-note.destroy', $note->id],
                                                    'class' => 'd-inline',
                                                ]) !!}
                                                <button type="button"
                                                    class="ss-btn ss-btn--sm ss-btn--icon ss-btn--danger-quiet show_confirm order-not-dlt"
                                                    data-confirm="{{ __('Are You Sure?') }}"
                                                    data-text="{{ __('This action can not be undone. Do you want to continue?') }}"
                                                    data-text-yes="{{ __('Yes') }}" data-text-no="{{ __('No') }}"
                                                    data-bs-toggle="tooltip" title="{{ __('Delete') }}"
                                                    aria-label="{{ __('Delete this note') }}">
                                                    <i class="ti ti-trash" aria-hidden="true"></i>
                                                </button>
                                                {!! Form::close() !!}
                                                @endpermission
                                            </div>
                                            {{-- ORD-005. The "edited" marker for every reader, and
                                                 the correction form for the note's own author.
                                                 OUTSIDE `cart-time-wrapper` on purpose: that
                                                 wrapper is a one-line flex row justified to the
                                                 end, and a disclosure panel inside it would open
                                                 into a narrow column. The partial's own docblock
                                                 carries why its marker uses no `.time` class. --}}
                                            @include('order.partials.note-edit', ['note' => $note])
                                        </div>
                                    </div>
                            @endforeach
                            @permission('Create Order Note')
                            {{ Form::open(['route' => 'order-note.store', 'method' => 'POST', 'id' => 'choice_form', 'enctype' => 'multipart/form-data']) }}
                            <div class="row">
                                <input type="hidden" class="hidden" name="order_id" value="{{ $order['id'] }}">
                                <div class="form-group col-md-8">
                                    {{-- P2.5 detail-note-form-labels-unassociated. The FIRST argument of
                                         `Form::label()` is interpolated straight into the `for` attribute
                                         (konekt/html FormBuilder.php:259), so the `''` that used to be here
                                         rendered `for=""` -- present, matching nothing. The textarea is a
                                         SIBLING of this label, not nested, so there was no implicit
                                         association either. --}}
                                    {!! Form::label('note', __('Note'), ['class' => 'form-label']) !!}
                                    <textarea name="note" id="note" rows="3" class="autogrow form-control" placeholder="{{ __('Enter Message here...') }}"></textarea>
                                </div>
                                <div class="form-group col-md-4">
                                    {!! Form::label('note_type', __('Note Type'), ['class' => 'form-label']) !!}
                                    {{-- P2-04-6. `ss-select` added: these two options measured
                                         4.03:1 in dark mode. The labels are translated at the call
                                         site for the same reason the payment select's are -- the
                                         KEY is what gets posted and stored. --}}
                                    {!! Form::select('note_type', [
                                        'private_note' => __('Private Note'),
                                        'to_customer' => __('To Customer'),
                                    ], null, [
                                        'class' => 'form-control ss-select',
                                        // EXPLICIT, although the label fix above would now also make
                                        // konekt/html auto-assign `id="note_type"`
                                        // (FormBuilder.php:1268-1277 returns the field name as the id when
                                        // a previous `label()` pushed that name). That implicit path
                                        // couples this id to label call ORDER through a mutable singleton
                                        // whose only reset is `Form::close()`, so inserting a close or
                                        // swapping the two columns would silently drop the id and re-break
                                        // the `for` with no visible change.
                                        'id' => 'note_type',
                                        // GAP-060 / WS I4. The instruction is bound here; the
                                        // `x-ss.field-help` below owns only the id.
                                        'aria-describedby' => 'note_type-help',
                                    ]) !!}
                                    {{-- GAP-060 / WS I4. MEASURED, not guessed: a `to_customer`
                                         note is read back by `AccountProfileController::customerorder()`
                                         and by the storefront order-detail handler, both filtering
                                         `note_type = 'to_customer'`, and rendered on the shopper's
                                         own order page. A `private_note` is read by neither. So the
                                         two options differ in who can see the note, which is the
                                         one thing this control did not say. --}}
                                    <x-ss.field-help for="note_type">{{ __('A private note is for your team only. To customer shows the note to the customer on their order page.') }}</x-ss.field-help>
                                </div>
                                <div class="form-group col-md-4">
                                    <input type="submit" value="Create" class="btn btn-primary btn-badge">
                                </div>
                            </div>
                            {!! Form::close() !!}
                            @endpermission
                        </div>
                    </div>
                    @endpermission
                    {{-- ORD-008 (GAP-185). The picking and packing half of
                         "Picking وPacking والباركود والملصقات والفواتير"; the label and invoice
                         halves are the two buttons at the top of this page. --}}
                    @include('order.partials.packing-slip')
                    @stack('showdigitalproductattachment')
                    @stack('CheckoutAttachment')
                    @stack('ViewAdditionalFields')
                </div>
            </div>
        </div>
    </div>
@endsection

@push('custom-script')
    <script src="{{ asset('js/html2pdf.bundle.min.js') }}{{ '?' . time() }}"></script>
    <script>
        var filename = $('#filesname').val();

        function saveAsPDF() {
            var element = document.getElementById('printableArea');
            var opt = {
                margin: 0.3,
                filename: filename,
                image: {
                    type: 'jpeg',
                    quality: 1
                },
                html2canvas: {
                    scale: 4,
                    dpi: 72,
                    letterRendering: true
                },
                jsPDF: {
                    unit: 'in',
                    format: 'A2'
                }
            };
            html2pdf().set(opt).from(element).save();

        }

        $(document).on('click', '.order_return', function() {
            var product_id = $(this).attr('product-id');
            var variant_id = $(this).attr('variant-id');
            var order_id = $(this).attr('order-id');

            var data = {
                product_id: product_id,
                variant_id: variant_id,
                order_id: order_id
            }
            $.ajax({
                url: '{{ route('order.return') }}',
                method: 'POST',
                data: data,
                context: this,
                success: function(data) {
                    $('#loader').fadeOut();
                    if (data.status == 'error') {
                        show_toastr('{{ __('Error') }}', data.message, 'error')
                    } else {
                        show_toastr('{{ __('Success') }}', data.message, 'success')
                        $(this).parent().append('<h6 class="text-danger">{{ __('Returned') }}</h6>');
                        $(this).parent().find('.order_return').remove();
                    }
                },
                error: function (xhr) {
                    /*
                     * P1-INV-15 (F). There was NO error: handler, so every non-2xx answer was a
                     * SILENT no-op: the spinner stayed up and the merchant was told nothing. That
                     * matters now because the return endpoints legitimately answer 403 (P1-INV-02
                     * added the ownership and permission check) and 419 on an expired CSRF token,
                     * and a refusal the user cannot see reads as a broken button.
                     */
                    $('#loader').fadeOut();
                    var message = (xhr.responseJSON && xhr.responseJSON.message)
                        ? xhr.responseJSON.message
                        : (xhr.status === 403
                            ? '{{ __('You are not allowed to do this.') }}'
                            : (xhr.status === 419
                                ? '{{ __('Your session has expired. Please reload the page.') }}'
                                : '{{ __('Something went wrong. Please try again.') }}'));
                    show_toastr('{{ __('Error') }}', message, 'error')
                }
            });
        });

        /*
         * E13 / D-32 — cancel and replace.
         *
         * NOT `.show_confirm`, deliberately. That shared handler ends in `form.submit()` on the
         * trigger's closest form (custom.js:161), and this control is a menu anchor posting by
         * AJAX — reusing it would either submit the wrong form or nothing. The DIALOG is mirrored
         * exactly, including `reverseButtons` and the Bootstrap button classes, so a merchant sees
         * the same confirmation they see everywhere else, and it reads the same four data-
         * attributes.
         *
         * `e.preventDefault()` first, for the reason F204 records on the shared handler:
         * SweetAlert resolves on a later tick, so the click's own default would otherwise run
         * before the merchant has answered.
         */
        $(document).on('click', '.order_replace', function(e) {
            e.preventDefault();

            var url = $(this).attr('data-url');
            var title = $(this).attr('data-confirm') || '{{ __('Are You Sure?') }}';
            var text = $(this).attr('data-text') || '';
            var yes = $(this).attr('data-text-yes') || '{{ __('Yes') }}';
            var no = $(this).attr('data-text-no') || '{{ __('No') }}';

            Swal.mixin({
                customClass: {
                    confirmButton: 'btn btn-success',
                    cancelButton: 'btn btn-danger'
                },
                buttonsStyling: false
            }).fire({
                title: title,
                text: text,
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: yes,
                cancelButtonText: no,
                reverseButtons: true
            }).then(function(result) {
                if (!result.isConfirmed) {
                    return;
                }

                $('#loader').fadeIn();

                $.ajax({
                    url: url,
                    method: 'POST',
                    data: { _token: '{{ csrf_token() }}' },
                    success: function(data) {
                        $('#loader').fadeOut();

                        /* THE HANDLER'S NAMED REFUSALS REACH THE MERCHANT. `order_replace()`
                           answers `{status:false, message:<one of seven>}` at HTTP 200, so a
                           refusal arrives HERE and not in `error:` — the same shape WS K found
                           across the Flutter app. Showing `data.message` is what tells a merchant
                           the order was already replaced rather than leaving the menu to look
                           broken. */
                        if (data.status == false) {
                            show_toastr('{{ __('Error') }}', data.message, 'error');
                            return;
                        }

                        show_toastr('{{ __('Success') }}', data.message, 'success');

                        /* The original is cancelled and a new order exists; the page is showing
                           stale status and no link to the replacement, so reload rather than
                           patch half of it. */
                        window.location.reload();
                    },
                    error: function(xhr) {
                        $('#loader').fadeOut();
                        var message = (xhr.responseJSON && xhr.responseJSON.message)
                            ? xhr.responseJSON.message
                            : '{{ __('Something was wrong.') }}';
                        show_toastr('{{ __('Error') }}', message, 'error');
                    }
                });
            });
        });

        $(document).on('click', '.order_status', function() {
            var status = $(this).attr('data-value');

            var data = {
                delivered: status,
                id: "{{ $order['id'] }}",
            }
            $('#loader').fadeIn();
            $.ajax({
                url: '{{ route('order.status.change', $order['id']) }}',
                method: 'POST',
                data: data,
                context: this,
                /*
                 * P4-F040 -- THE SUCCESS TOAST USED TO FIRE ON EVERY OUTCOME, THE REFUSAL INCLUDED.
                 *
                 * `show_toastr('Success', 'Order status changed.', 'success')` sat in `complete:`,
                 * which jQuery runs after `success:` AND after `error:`, unconditionally. The
                 * branch below was already right -- `data.status == false` is the server's refusal
                 * -- so a merchant whose move `FulfilmentStateMachine` had REFUSED saw the refusal
                 * and "Order status changed." side by side, and a merchant whose request failed at
                 * the network saw an error and a success. The literal was also not translated, so
                 * it reached an Arabic merchant in English on an otherwise Arabic page.
                 *
                 * THIS IS P4-F038 ON THE OTHER SIDE OF THE WIRE: there the admin API wrapped a
                 * refusal in a success ENVELOPE; here the server was right and the SCREEN overrode
                 * it. The toast is MOVED, not deleted -- a merchant who sees nothing cannot tell a
                 * success from a dropped click, and a test asserts it is still shown.
                 *
                 * `complete:` keeps the loader hide, which must happen on every outcome.
                 * Pinned in both directions by OrderStatusToastTellsTheTruthTest.
                 */
                success: function(data) {
                    $('#loader').fadeOut();
                    if (data.status == false) {
                        show_toastr('{{ __('Error') }}', data.message, 'error')
                    } else {
                        var newStatusText = data.order_status;
                        $('.order_status_btn').text('{{ __('Status') }} : ' + newStatusText);
                        show_toastr('{{ __('Success') }}', '{{ __('Order status changed.') }}', 'success');
                    }
                },
                error: function(xhr, status, error) {
                    $('#loader').fadeOut();
                    show_toastr('{{ __('Error') }}', error, 'error');
                },
                complete: function() {
                    $('#loader').fadeOut();
                }
            });
        });

        {{-- `J57` -- THIS HANDLER SHOWED EVERY ANSWER AS A SUCCESS, AND THE NEW REFUSAL MADE THAT
             A LIE RATHER THAN MERELY UNHELPFUL. Found by the independent review of the J57 change,
             not by its tests.

             `order_payment_status` answers HTTP 200 for a refusal as well as for a write -- that is
             deliberate (`ApiResponser`'s shape, and a 401/409 here is a client contract change) --
             and it now has a refusal to answer: a COD order with no authoritative cash-collection
             evidence, once the collection mechanism is available. The old `success` callback read
             only `data.message` and always passed `'success'`, so the merchant would have seen the
             REFUSAL sentence in a GREEN toast while the select kept showing `Paid` and the column
             stayed `Unpaid`.

             This is P1-PLT-08's defect in the mirror -- that one showed the merchant NOTHING on a
             refusal; this one would have shown them a confirmation of something that did not
             happen. The `error` callback the sibling `#delivery_boy` handler gained for P1-PLT-08
             is reproduced here for the 403 the policy throws, and `data.status` is read for the
             in-band refusal.

             LATENT, NOT LIVE, AT THE TIME OF WRITING: `cod_collection_events` has no migration, so
             `CodSettlementRule::refusalForAssertedSettlement()` answers null and this door still
             writes. It goes live with the migration, which is the owner's act -- so the branch has
             to exist before then, or the gate ships a green toast for a refused settlement. --}}
        $(document).on('change', '#payment_status', function() {
            var payment_status = $(this).val();
            var select = $(this);
            var previous = select.data('ssLastValue');
            var data = {
                payment_status: payment_status,
                order_id: "{{ $order['id'] }}",

            }
            $.ajax({
                url: '{{ route('order.payment.status') }}',
                method: 'POST',
                data: data,
                context: this,
                success: function(data) {
                    $('#loader').fadeOut();

                    if (data && data.status === false) {
                        var refusal = data.message
                            ? data.message
                            : '{{ __('The payment status could not be changed.') }}';

                        show_toastr('{{ __('Error') }}', refusal, 'error');

                        if (typeof previous !== 'undefined') {
                            select.val(previous);
                        }

                        return;
                    }

                    select.data('ssLastValue', payment_status);
                    show_toastr('{{ __('Success') }}', data.message, 'success')


                },
                error: function(xhr) {
                    $('#loader').fadeOut();

                    var message = (xhr.responseJSON && xhr.responseJSON.message)
                        ? xhr.responseJSON.message
                        : '{{ __('The payment status could not be changed.') }}';

                    show_toastr('{{ __('Error') }}', message, 'error');

                    if (typeof previous !== 'undefined') {
                        select.val(previous);
                    }
                }
            });
        });

        /*
         * `P04-COD-01` -- RECORDING A CASH COLLECTION.
         *
         * AJAX AND NOT A PLAIN FORM POST, because `CodCollectionController::store()` answers a
         * `JsonResponse` for every outcome and has tests pinning that shape; a browser-navigated
         * POST would render raw JSON at the merchant. The handler sits HERE, beside the
         * `#payment_status` handler immediately above, because the refusal this form satisfies is
         * the one that handler reports -- and a reader looking for "why can I not mark this paid"
         * finds both in one place.
         *
         * EVERY REFUSAL IS THE SERVER'S SENTENCE. `CodCollectionService::refusalFor()` names the
         * field and the rule that refused, and `record()` answered a bare `false` for five
         * different reasons before the door started reporting them. Replacing that with a generic
         * message here would undo the thing that made the door usable; the fallback below is only
         * for a response that carries no message at all.
         */
        $(document).on('submit', '#ss-cod-collection-form', function(event) {
            event.preventDefault();

            var form = $(this);
            var submit = form.find('#ss-cod-collection-submit');

            /* The submit is disabled for the round trip. `cod_collection_events.order_id` is
               UNIQUE, so a double submission is refused at the engine -- but the merchant would
               read that refusal as a failure rather than as their own second click. */
            submit.prop('disabled', true);
            $('#loader').fadeIn();

            $.ajax({
                type: 'POST',
                url: '{{ route('cod.collection.store') }}',
                data: form.serialize(),
                success: function(data) {
                    $('#loader').fadeOut();

                    if (data && data.status === false) {
                        submit.prop('disabled', false);

                        show_toastr(
                            '{{ __('Error') }}',
                            data.message ? data.message : '{{ __('The cash collection could not be recorded.') }}',
                            'error'
                        );

                        return;
                    }

                    show_toastr(
                        '{{ __('Success') }}',
                        data && data.message ? data.message : '{{ __('The cash collection has been recorded.') }}',
                        'success'
                    );

                    /* RELOADED RATHER THAN PATCHED IN PLACE. A recorded collection changes three
                       things on this screen at once -- this card becomes a record, the payment
                       control stops refusing `Paid`, and the wallet credit is released -- and all
                       three are computed server-side. Re-rendering is the only way the screen
                       cannot disagree with the rule. */
                    location.reload();
                },
                error: function(xhr) {
                    $('#loader').fadeOut();
                    submit.prop('disabled', false);

                    var message = (xhr.responseJSON && xhr.responseJSON.message)
                        ? xhr.responseJSON.message
                        : '{{ __('The cash collection could not be recorded.') }}';

                    show_toastr('{{ __('Error') }}', message, 'error');
                }
            });
        });

        $(document).on('change', '#delivery_boy', function() {
            var delivery_boy = $(this).val();

            var data = {
                delivery_boy: delivery_boy,
                order_id: "{{ $order['id'] }}",
            }

            $.ajax({
                url: '{{ route('order.assign') }}',
                method: 'POST',
                data: data,
                context: this,
                success: function(data) {
                    $('#loader').fadeOut();
                    show_toastr('{{ __('Success') }}', data.message, 'success')


                },
                {{-- P1-PLT-08. There was no error callback, so a refusal from this endpoint -- the 403 the
                     assignment guard returns, or the one authorize('assign') already threw -- showed the
                     merchant nothing: no toast, and the dropdown left showing a driver that was not saved.
                     The same gap P1-SEC-34 found in SpamPrevent's widget. --}}
                error: function(xhr) {
                    $('#loader').fadeOut();

                    var message = (xhr.responseJSON && xhr.responseJSON.message)
                        ? xhr.responseJSON.message
                        : '{{ __('The delivery boy could not be assigned.') }}';

                    show_toastr('{{ __('Error') }}', message, 'error');
                }
            });
        });

        function myFunction() {
            var copyText = document.getElementById("myInput");
            copyText.select();
            copyText.setSelectionRange(0, 99999)
            document.execCommand("copy");
            show_toastr('Success', 'Link copied', 'success');
        }

        function copyToClipboard(element) {

            // `data-ss-copy`, not `id`: the url used to be stored in the element's id.
            var copyText = element.dataset.ssCopy || element.id;
            document.addEventListener('copy', function(e) {
                e.clipboardData.setData('text/plain', copyText);
                e.preventDefault();
            }, true);

            document.execCommand('copy');
            show_toastr('success', 'Url copied to clipboard', 'success');
        }

        document.querySelectorAll('.download-btn').forEach(button => {
            button.addEventListener('click', function() {
                const productId = this.getAttribute('data-product-id');
                const downloadLink = document.querySelector('.downloadable_product_' + productId);

                if (downloadLink) {
                    downloadLink.click();
                } else {
                    console.error('Download link not found for product ID:', productId);
                }
            });
        });
    </script>
@endpush