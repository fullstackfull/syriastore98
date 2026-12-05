{{--
    INV-008 — RECORDED SHIPMENTS, ON THE SCREEN A MERCHANT IS ALREADY ON.

    The plan's 04-B clause is «توزيع التنفيذ على عدة مستودعات وشحنات جزئية» and 04-D repeats it as
    «شحنات جزئية ومستودعات متعددة». The owner's ruling of 2026-12-05 approved *"proper recorded
    shipments with an independent shipment data model"* and asked for *"the intended merchant-facing
    workflow"* — a merchant creates a shipment from an order, chooses lines and quantities, sees what
    remains unshipped, and sees the order's fulfilment state follow.

    WHY HERE AND NOT ON A SCREEN OF ITS OWN. The parcel, the picking list, the shipping label, the
    invoice, the fulfilment stage and the status menu are all on this page, so this is where a
    merchant is standing when they pack a box. A route of its own would be a second place to go for
    one fact about the order in front of them — and `DeliveredScreenReachabilityTest` records what
    unlinked screens cost: five operator screens built, gated and tested with nothing naming them.

    NOTHING HERE DECIDES ANYTHING. Every figure comes from `$ssShipping`, which
    `OrderController::order_view()` takes from `OrderShipments::remainingFor()` — the door's own
    arithmetic — and every control is drawn from `$ssShipmentTargets`, which is
    `ShipmentState::targetsFrom()` asked per parcel. `$ssCanShip` is the `updateStatus` policy, asked
    once. So this page cannot offer a move the door declines, which is the `P4-F033` defect found on
    this very screen: five hand-written lists of status integers, four of whose controls could only
    ever answer with a refusal.

    THE ORDER-LEVEL STATE IS DERIVED AND STORED NOWHERE, which is why this card can print it beside
    the order's own status badge without the two being able to drift. Where `orders.delivered_status`
    and this record DO disagree — a different pair, and one nine other doors write — the
    reconciliation sentence below says so. That is the owner's *"so the two cannot silently
    disagree"*: the screen is the non-silent half.

    NO PHYSICAL DIRECTION ANYWHERE IN THIS FILE. Only Bootstrap 5's logical utilities — `ms-*`,
    `me-*`, `text-start`, `text-end` — which flip with the layout's `dir`; their physical
    predecessors (`ml-*`, `text-left`, `float: right`) do not, and a card that names one is correct
    in English and wrong in Arabic. `Inv008ShipmentScreenTest` asserts the absence over the
    comment-stripped source, because CLAUDE.md records eight times a census was satisfied or broken
    by prose about the thing it measures — a sentence here naming `text-left` would be one.
--}}
@php
    $ssShipmentState = \App\Support\Orders\ShipmentState::class;

    /* The tone per shipment state, from the design system's five. A draft is INFORMATIONAL and not a
       warning: a parcel nobody has handed over yet is the normal state of a new shipment. */
    $ssShipmentTones = [
        $ssShipmentState::DRAFT => 'info',
        $ssShipmentState::DISPATCHED => 'brand',
        $ssShipmentState::DELIVERED => 'success',
        $ssShipmentState::CANCELLED => 'danger',
    ];

    $ssShipmentIcons = [
        $ssShipmentState::DRAFT => 'ti ti-box',
        $ssShipmentState::DISPATCHED => 'ti ti-truck-delivery',
        $ssShipmentState::DELIVERED => 'ti ti-circle-check',
        $ssShipmentState::CANCELLED => 'ti ti-circle-x',
    ];

    /* The tone of the ORDER-LEVEL derived figure. `partially_shipped` is a warning because it is
       the state that needs a merchant's attention — a box is out and the rest of the order is not. */
    $ssShippingTones = [
        $ssShipmentState::ORDER_NOTHING_TO_SHIP => 'info',
        $ssShipmentState::ORDER_UNSHIPPED => 'info',
        $ssShipmentState::ORDER_PARTIALLY_SHIPPED => 'warning',
        $ssShipmentState::ORDER_FULLY_SHIPPED => 'success',
        $ssShipmentState::ORDER_UNREADABLE => 'danger',
    ];
@endphp

<div class="ss-card p-0 mb-4" id="ss-shipments-card">
    <div class="ss-card__header d-flex justify-content-between pb-0">
        <h4 class="mb-4">{{ __('Shipments') }}</h4>
    </div>
    <div class="card-body ss-card__body">
        @if (empty($ssShipping['available']))
            {{--
                THE MIGRATIONS ARE DEVELOPMENT-AND-TEST ONLY UNTIL AN OWNER AUTHORISES THEM, so this
                is what the card says in an installation that has not run them. The honest sentence
                rather than an empty card or a broken button: `OrderShipments::available()` is false
                there and both doors refuse, so offering a control would be offering a refusal.
            --}}
            <p class="ss-help mb-0">{{ __('Shipments are not available on this installation yet.') }}</p>
        @elseif (empty($ssShipping['readable']))
            {{--
                TWO DIFFERENT FACTS REACH HERE AND A BLANK CARD WOULD MAKE THEM LOOK LIKE ONE. A POS
                order's lines carry no `product_id` at all, so they cannot be shipped item by item;
                and a read that could not answer must not be reported as "nothing shipped", because
                that would hand back headroom for units that may already have gone.
            --}}
            @if (($ssShipping['fulfilment'] ?? '') === $ssShipmentState::ORDER_UNREADABLE)
                <p class="ss-help mb-0">{{ __('The shipment record could not be read, so it could not be checked against the order status.') }}</p>
            @else
                <p class="ss-help mb-0">{{ __('This order\'s lines cannot be shipped item by item.') }}</p>
            @endif
        @else
            <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                {{--
                    `data-ss-shipping-state` IS A TEST HOOK AND IS SAID TO BE ONE. The derived state's
                    phrase can appear more than once on this page — once here and once in a
                    reconciliation sentence that names it — so an assertion that merely searches the
                    page for the Arabic words cannot tell which print produced it. CLAUDE.md's rule:
                    *a test that drives one copy of a print written twice leaves the other open.*
                --}}
                <span class="ss-badge ss-badge--{{ $ssShippingTones[$ssShipping['fulfilment']] ?? 'info' }}"
                    data-ss-shipping-state="{{ $ssShipping['fulfilment'] }}">
                    <i class="ti ti-truck" aria-hidden="true"></i>
                    {{ __($ssShipmentState::fulfilmentPhrase($ssShipping['fulfilment'])) }}
                </span>
                <span class="ss-chip ss-chip--static" data-ss-shipping-remaining="{{ (int) $ssShipping['remaining'] }}">
                    {{ __(':shipped of :shippable units shipped', [
                        'shipped' => (int) $ssShipping['shipped'],
                        'shippable' => (int) $ssShipping['shippable'],
                    ]) }}
                </span>
            </div>

            {{--
                THE SENTENCE THAT KEEPS THE TWO REPRESENTATIONS APART, and it is not decoration. The
                whole additive design rests on `delivered_status` not moving, so a merchant must not
                read this card as a replacement for the order status above — nor read an unchanged
                "Confirmed" badge as stale once a parcel is out. `ORD-008`'s card carries the same
                sentence about picking for the same reason.
            --}}
            <p class="ss-help">{{ __('Shipments are recorded here. They do not change the order status.') }}</p>

            @if (! empty($ssShipping['diverges']))
                {{--
                    THE OWNER'S *"so the two cannot silently disagree"*, made non-silent. The verdict
                    is `ShipmentState::reconcile()`'s and nothing here re-derives it; the card
                    REPORTS and repairs nothing, because choosing which side is authoritative is open
                    question `H4` and the owner's. `ss-attention--warning` and not `--danger`: the
                    pair being out of step is something to look at, and in every one of the five
                    cases the merchant's own next action resolves it.
                --}}
                <div class="ss-attention ss-attention--warning mb-3" role="status"
                    data-ss-shipping-reconciliation="{{ $ssShipping['reconciliation'] }}">
                    <i class="ti ti-alert-triangle" aria-hidden="true"></i>
                    <span>{{ __($ssShipmentState::reconciliationPhrase($ssShipping['reconciliation'])) }}</span>
                </div>
            @endif

            {{-- ───────────────────────────────── WHAT IS STILL HERE, PER LINE ───────────────── --}}
            <div class="table-responsive mb-4">
                <table class="table ss-table mb-0" id="ss-shipping-lines">
                    <caption class="ss-visually-hidden">{{ __('Units of this order still to ship, line by line') }}</caption>
                    <thead>
                        <tr>
                            <th scope="col">{{ __('Item') }}</th>
                            <th scope="col" class="text-end">{{ __('Ordered') }}</th>
                            <th scope="col" class="text-end">{{ __('Cancelled, returned or exchanged') }}</th>
                            <th scope="col" class="text-end">{{ __('Shipped') }}</th>
                            <th scope="col" class="text-end">{{ __('Still to ship') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($ssShipping['lines'] as $ssLineKey => $ssLine)
                            <tr data-ss-shipping-line="{{ $ssLineKey }}">
                                <td class="text-sm">
                                    {{ $ssLine['name'] ?: __('Item :id', ['id' => $ssLine['product_id']]) }}
                                </td>
                                <td class="text-sm text-end">{{ (int) $ssLine['ordered'] }}</td>
                                <td class="text-sm text-end">{{ (int) $ssLine['withdrawn'] }}</td>
                                <td class="text-sm text-end">{{ (int) $ssLine['shipped'] }}</td>
                                <td class="text-sm text-end" data-ss-shipping-line-remaining="{{ (int) $ssLine['remaining'] }}">
                                    <b>{{ (int) $ssLine['remaining'] }}</b>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{-- ───────────────────────────────── THE PARCELS ALREADY RECORDED ───────────────── --}}
            @if (! empty($ssShipments))
                <div class="table-responsive mb-4">
                    <table class="table ss-table mb-0" id="ss-shipment-list">
                        <caption class="ss-visually-hidden">{{ __('Parcels recorded against this order') }}</caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ __('Reference') }}</th>
                                <th scope="col">{{ __('Carrier') }}</th>
                                <th scope="col">{{ __('Contents') }}</th>
                                <th scope="col">{{ __('State') }}</th>
                                @if (! empty($ssCanShip))
                                    <th scope="col" class="text-end">{{ __('Action') }}</th>
                                @endif
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($ssShipments as $ssShipment)
                                @php
                                    $ssShipmentStateValue = (string) ($ssShipment->state ?? '');
                                    $ssTargets = $ssShipmentTargets[(int) $ssShipment->id] ?? [];
                                @endphp
                                <tr data-ss-shipment="{{ (int) $ssShipment->id }}">
                                    <td class="text-sm">{{ $ssShipment->reference }}</td>
                                    <td class="text-sm">
                                        {{ $ssShipment->carrier ?: '-' }}
                                        @if (! empty($ssShipment->tracking_number))
                                            <span class="d-block ss-muted">{{ $ssShipment->tracking_number }}</span>
                                        @endif
                                    </td>
                                    <td class="text-sm">
                                        @forelse ($ssShipment->lines as $ssShipmentLine)
                                            <span class="d-block">
                                                {{ __(':units × :item', [
                                                    'units' => (int) $ssShipmentLine->quantity,
                                                    'item' => $ssShipping['lines'][(string) $ssShipmentLine->line_key]['name']
                                                        ?? __('Item :id', ['id' => (int) $ssShipmentLine->product_id]),
                                                ]) }}
                                            </span>
                                        @empty
                                            {{-- A parcel whose line rows are gone. Said rather than
                                                 rendered as an empty cell: the reconciliation notice
                                                 above counts it as live, and a merchant needs to see
                                                 which parcel it is. --}}
                                            <span class="ss-text-danger">{{ __('This parcel\'s contents are not recorded.') }}</span>
                                        @endforelse
                                    </td>
                                    <td class="text-sm">
                                        <span class="ss-badge ss-badge--{{ $ssShipmentTones[$ssShipmentStateValue] ?? 'info' }}"
                                            data-ss-shipment-state="{{ $ssShipmentStateValue }}">
                                            <i class="{{ $ssShipmentIcons[$ssShipmentStateValue] ?? 'ti ti-alert-circle' }}" aria-hidden="true"></i>
                                            {{ $ssShipmentState::isState($ssShipmentStateValue)
                                                ? __($ssShipmentState::phraseOf($ssShipmentStateValue))
                                                : __('That shipment is in a state this platform does not recognise, so it cannot be moved.') }}
                                        </span>
                                    </td>
                                    @if (! empty($ssCanShip))
                                        <td class="text-sm text-end">
                                            @forelse ($ssTargets as $ssTarget)
                                                <form method="POST"
                                                    action="{{ route('order.shipment.state', ['id' => $order['id'], 'shipment' => $ssShipment->id]) }}"
                                                    class="d-inline-block ms-1">
                                                    @csrf
                                                    <input type="hidden" name="state" value="{{ $ssTarget }}">
                                                    <button type="submit"
                                                        class="ss-btn ss-btn--sm {{ $ssTarget === $ssShipmentState::CANCELLED ? 'ss-btn--danger-quiet' : 'ss-btn--primary' }}">
                                                        <i class="{{ $ssShipmentIcons[$ssTarget] ?? 'ti ti-circle' }}" aria-hidden="true"></i>
                                                        @switch($ssTarget)
                                                            @case($ssShipmentState::DISPATCHED)
                                                                {{ __('Mark as dispatched') }}
                                                                @break
                                                            @case($ssShipmentState::DELIVERED)
                                                                {{ __('Mark as delivered') }}
                                                                @break
                                                            @default
                                                                {{ __('Cancel this shipment') }}
                                                        @endswitch
                                                    </button>
                                                </form>
                                            @empty
                                                {{-- A delivered or cancelled parcel is terminal. The
                                                     reason is NAMED rather than left as an empty
                                                     cell, because a merchant looking for the button
                                                     needs to know it is finished and not missing. --}}
                                                <span class="ss-muted">{{ __('No further step.') }}</span>
                                            @endforelse
                                        </td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            {{-- ───────────────────────────────── RECORD A NEW PARCEL ───────────────────────── --}}
            @if (empty($ssCanShip))
                {{--
                    A CALLER THE POLICY REFUSES IS BEING TOLD THEY MAY LOOK AND NOT TOUCH, and that
                    is a different fact from "this order has nothing left to ship" below. Saying the
                    second to the first would be false.
                --}}
                <p class="ss-help mb-0">{{ __('You do not have permission to record a shipment for this order.') }}</p>
            @elseif ((int) $ssShipping['remaining'] < 1)
                <p class="ss-help mb-0">
                    {{ (int) $ssShipping['shippable'] < 1
                        ? __('Nothing on this order is left to ship.')
                        : __('Every unit of this order is on a shipment.') }}
                </p>
            @else
                <form method="POST" action="{{ route('order.shipment.store', ['id' => $order['id']]) }}" id="ss-shipment-form">
                    @csrf
                    <fieldset class="mb-3">
                        <legend class="ss-form-legend">{{ __('Record a shipment') }}</legend>
                        <p class="ss-help">{{ __('Enter how many units of each line are in this parcel. Leave a line blank to keep it for a later shipment.') }}</p>

                        <div class="row">
                            @foreach ($ssShipping['lines'] as $ssLineKey => $ssLine)
                                @if ((int) $ssLine['remaining'] > 0)
                                    <div class="col-md-6 mb-3">
                                        <label class="ss-label" for="ss-shipment-line-{{ $ssLineKey }}">
                                            {{ $ssLine['name'] ?: __('Item :id', ['id' => $ssLine['product_id']]) }}
                                        </label>
                                        {{--
                                            `max` IS AN AFFORDANCE AND NOT THE CONTROL. The door
                                            re-reads the remaining units inside a lock and refuses
                                            anything over, so a hand-edited field cannot over-ship;
                                            this stops a merchant typing a number that is certain to
                                            be refused. A view that decided the bound would be the
                                            defect rather than the fix.
                                        --}}
                                        <input type="number" class="form-control ss-input"
                                            id="ss-shipment-line-{{ $ssLineKey }}"
                                            name="shipment_lines[{{ $ssLineKey }}]"
                                            min="0" step="1" max="{{ (int) $ssLine['remaining'] }}"
                                            placeholder="0"
                                            aria-describedby="ss-shipment-line-help-{{ $ssLineKey }}">
                                        <x-ss.field-help for="ss-shipment-line-{{ $ssLineKey }}">{{ __(':count still to ship', ['count' => (int) $ssLine['remaining']]) }}</x-ss.field-help>
                                    </div>
                                @endif
                            @endforeach
                        </div>

                        <div class="row">
                            <div class="col-md-4 mb-3">
                                <label class="ss-label" for="ss-shipment-reference">{{ __('Reference') }}</label>
                                <input type="text" class="form-control ss-input" id="ss-shipment-reference"
                                    name="reference" maxlength="64"
                                    aria-describedby="ss-shipment-reference-help">
                                <x-ss.field-help for="ss-shipment-reference">{{ __('Leave it blank and one is generated for you.') }}</x-ss.field-help>
                            </div>
                            <div class="col-md-4 mb-3">
                                <label class="ss-label" for="ss-shipment-carrier">{{ __('Carrier') }}</label>
                                <input type="text" class="form-control ss-input" id="ss-shipment-carrier"
                                    name="carrier" maxlength="191">
                            </div>
                            <div class="col-md-4 mb-3">
                                <label class="ss-label" for="ss-shipment-tracking">{{ __('Tracking number') }}</label>
                                <input type="text" class="form-control ss-input" id="ss-shipment-tracking"
                                    name="tracking_number" maxlength="191">
                            </div>
                        </div>

                        @if (! empty($ssShipmentWarehouses))
                            {{--
                                THE MULTI-WAREHOUSE COORDINATION POINT, which is `INV-008`'s other
                                half: §04-B asks for split fulfilment ACROSS WAREHOUSES as well as
                                partial shipments, so a parcel may name the depot it left from. The
                                set is `WarehouseInventory::warehousesFor()` — that workstream's own
                                store-scoped reader, read into a variable of this card's own rather
                                than `ORD-008`'s, so the picker does not vanish on an installation
                                that ran this migration and not that one — and
                                `OrderShipments` asks `ownsWarehouse()` again of the ORDER's store
                                before storing anything, so a hand-edited option cannot attribute a
                                parcel to another store's warehouse.

                                It records WHERE THE PARCEL WENT OUT FROM and moves no stock: the
                                units left when the sale was committed. Drawn only where the store
                                has warehouses, because a picker with one empty option is a control
                                that asks a question with no answer.
                            --}}
                            <div class="mb-3">
                                <label class="ss-label" for="ss-shipment-warehouse">{{ __('Shipped from') }}</label>
                                <select class="form-select ss-select" id="ss-shipment-warehouse" name="warehouse_id"
                                    aria-describedby="ss-shipment-warehouse-help">
                                    <option value="">{{ __('Not recorded') }}</option>
                                    @foreach ($ssShipmentWarehouses as $ssWarehouse)
                                        <option value="{{ $ssWarehouse['id'] }}">
                                            {{ $ssWarehouse['name'] }}@if (! empty($ssWarehouse['is_default'])) — {{ __('Default') }}@endif
                                        </option>
                                    @endforeach
                                </select>
                                <x-ss.field-help for="ss-shipment-warehouse">{{ __('Recorded with the parcel. It does not move stock between warehouses.') }}</x-ss.field-help>
                            </div>
                        @endif

                        <div class="mb-3">
                            <label class="ss-label" for="ss-shipment-notes">{{ __('Notes about this parcel') }}</label>
                            <textarea class="form-control ss-textarea" id="ss-shipment-notes" name="notes" rows="2"></textarea>
                        </div>
                    </fieldset>

                    <button type="submit" class="ss-btn ss-btn--primary ss-btn--sm">
                        <i class="ti ti-package-export" aria-hidden="true"></i>
                        {{ __('Record this shipment') }}
                    </button>
                </form>
            @endif
        @endif
    </div>
</div>
