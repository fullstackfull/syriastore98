{{--
    ORD-008 (GAP-185) — THE PICKING AND PACKING STAGE, ON THE SCREEN A MERCHANT IS ALREADY ON.

    The plan's 04-C clause is «Picking وPacking والباركود والملصقات والفواتير». Four of its five
    nouns were already delivered and the fifth — the fulfilment STAGE — was approved by the owner on
    2026-11-29 as an ADDITIVE representation rather than two new `delivered_status` values, because
    the shipped Flutter admin app reads the integer and renders `status_unrecognised` for anything
    outside 0..8. `App\Support\Orders\FulfilmentStage` carries that measurement.

    WHY HERE AND NOT ON A SCREEN OF ITS OWN. The parcel, the picking list, the shipping label, the
    invoice and the status menu are all on this page, so this is where a merchant is standing when
    they pick and pack. A route of its own would be a second place to go for one fact about the
    order in front of them — and `DeliveredScreenReachabilityTest` records what unlinked screens
    cost: five operator screens were built, gated and tested with nothing naming them.

    NOTHING HERE DECIDES ANYTHING. Every control is drawn from `$ssFulfilmentTargets`, which
    `OrderController::order_view()` computes from `FulfilmentStage::targetsFrom()` — the door's own
    `refusalFor()` asked in a loop — and which it leaves EMPTY for a caller the `updateStatus`
    policy refuses. So this page cannot offer a move the door declines, which is the `P4-F033`
    defect found on this very screen: five hand-written lists of status integers, four of whose
    controls could only ever answer with a refusal. The door re-checks all of it.

    NO PHYSICAL DIRECTION ANYWHERE IN THIS FILE. Only Bootstrap 5's logical utilities — `ms-*`,
    `me-*`, `text-start`, `text-end` — which flip with the layout's `dir`; their physical
    predecessors (`ml-*`, `text-left`, `float: right`) do not, and a card that names one is correct
    in English and wrong in Arabic. `Ord008FulfilmentStageScreenTest` asserts the absence, over the
    comment-stripped source, because CLAUDE.md records eight times a census was satisfied or broken
    by prose about the thing it measures — a sentence here naming `text-left` would be one.
--}}
@php
    $ssStage = \App\Support\Orders\FulfilmentStage::class;

    /* The icon per stage. Declared here rather than inline so the three controls below read the
       same and a reader can see there is no fourth. */
    $ssStageIcons = [
        $ssStage::NOT_STARTED => 'ti ti-circle-dashed',
        $ssStage::PICKED => 'ti ti-list-check',
        $ssStage::PACKED => 'ti ti-package',
    ];

    /* The tone per stage, from the design system's five. `not_started` is informational rather
       than a warning: an order nobody has picked yet is the normal state of a new order. */
    $ssStageTones = [
        $ssStage::NOT_STARTED => 'info',
        $ssStage::PICKED => 'warning',
        $ssStage::PACKED => 'success',
    ];

    /* THE ACTION WORD PER TARGET, and it depends on the DIRECTION of the step rather than on the
       target alone: `picked` is "Mark as picked" when advancing from nothing and "Reopen the
       parcel" when coming back from packed, and a single label per target would say "Mark as
       picked" on a button that undoes a packing. */
    $ssCurrentPosition = $ssStage::positionOf($ssFulfilmentStage ?? $ssStage::NOT_STARTED);

    $ssStageIsKnown = $ssStage::isStage($ssFulfilmentStage ?? null);
@endphp

<div class="ss-card p-0 mb-4" id="ss-fulfilment-card">
    <div class="ss-card__header d-flex justify-content-between pb-0">
        <h4 class="mb-4">{{ __('Fulfilment stage') }}</h4>
    </div>
    <div class="card-body ss-card__body">
        @if (empty($ssFulfilmentAvailable))
            {{--
                THE MIGRATION IS DEVELOPMENT-AND-TEST ONLY UNTIL AN OWNER AUTHORISES IT, so this
                is what the card says in an installation that has not run it. The honest sentence
                rather than an empty card or a broken button: `OrderFulfilment::available()` is
                false there and the door answers 503, so offering a control would be offering a
                refusal.
            --}}
            <p class="ss-help mb-0">{{ __('Fulfilment stages are not available on this installation yet.') }}</p>
        @else
            <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                {{--
                    `data-ss-fulfilment-current` IS A TEST HOOK AND IS SAID TO BE ONE. The stage's
                    name is printed TWICE on this card -- here as the badge, and below as the label
                    of the `picked_at` row -- so an assertion that merely searches the page for the
                    Arabic word cannot tell which print produced it. MEASURED: a mutant that
                    printed the badge's label WITHOUT `__()` survived
                    `test_the_arabic_card_is_arabic_and_the_english_card_is_english` outright,
                    because the timestamp row's own `__('Picked')` had already put the Arabic on the
                    page. CLAUDE.md's rule: *a test that drives one copy of a print that is written
                    twice leaves the other open.* This attribute lets the assertion name the badge.
                    `data-ss-copy` and `data-ss-field-help` are the same convention.
                --}}
                <span class="ss-badge ss-badge--{{ $ssStageTones[$ssFulfilmentStage] ?? 'info' }}"
                    data-ss-fulfilment-current="{{ $ssFulfilmentStage }}">
                    <i class="{{ $ssStageIcons[$ssFulfilmentStage] ?? 'ti ti-alert-circle' }}" aria-hidden="true"></i>
                    {{ $ssStageIsKnown ? __(\App\Support\Orders\FulfilmentStage::phraseOf($ssFulfilmentStage)) : __('That fulfilment stage is not recognised.') }}
                </span>
            </div>

            {{--
                THE SENTENCE THAT KEEPS THE TWO REPRESENTATIONS APART, and it is not decoration.
                The whole additive design rests on `delivered_status` not moving, so a merchant must
                not read this card as a replacement for the order status above — nor read the
                unchanged "Confirmed" badge as stale once a parcel is packed. Saying it once here is
                cheaper than a support conversation per merchant.
            --}}
            <p class="ss-help">{{ __('Picking and packing are recorded here. They do not change the order status.') }}</p>

            @if (! empty($ssFulfilmentRow))
                <ul class="list-unstyled mb-3">
                    @if (! empty($ssFulfilmentRow->picked_at))
                        <li class="d-flex justify-content-between">
                            <span>{{ __('Picked') }} :</span>
                            <span class="text-end ms-3"><b>{{ \App\Models\Utility::dateFormat($ssFulfilmentRow->picked_at) }}</b></span>
                        </li>
                    @endif
                    @if (! empty($ssFulfilmentRow->packed_at))
                        <li class="d-flex justify-content-between">
                            <span>{{ __('Packed') }} :</span>
                            <span class="text-end ms-3"><b>{{ \App\Models\Utility::dateFormat($ssFulfilmentRow->packed_at) }}</b></span>
                        </li>
                    @endif
                </ul>
            @endif

            @if (! empty($ssFulfilmentTargets))
                @if (! empty($ssFulfilmentWarehouses))
                    {{--
                        THE MULTI-WAREHOUSE COORDINATION POINT. The owner's decision says
                        "Coordinate this implementation with the multi-warehouse merchant workflow",
                        and picking is a warehouse activity — so a pick may name the shelf the goods
                        came off. The set is read by `WarehouseInventory::warehousesFor()`, that
                        workstream's own store-scoped reader, and `OrderFulfilment` asks
                        `ownsWarehouse()` again of the ORDER's store before storing anything, so a
                        hand-edited option cannot attribute a pick to another store's warehouse.

                        Drawn only when the store has warehouses. The tables are absent in an
                        installation that has not run that workstream's migration either, and a
                        picker with one empty option is a control that asks a question with no
                        answer.
                    --}}
                    <div class="mb-3">
                        <label class="form-label" for="ss-fulfilment-warehouse">{{ __('Picked from') }}</label>
                        <select class="form-select" id="ss-fulfilment-warehouse"
                            aria-describedby="ss-fulfilment-warehouse-help">
                            <option value="">{{ __('Not recorded') }}</option>
                            @foreach ($ssFulfilmentWarehouses as $ssWarehouse)
                                <option value="{{ $ssWarehouse['id'] }}"
                                    @selected(! empty($ssFulfilmentRow) && (int) ($ssFulfilmentRow->warehouse_id ?? 0) === (int) $ssWarehouse['id'])>
                                    {{ $ssWarehouse['name'] }}@if (! empty($ssWarehouse['is_default'])) — {{ __('Default') }}@endif
                                </option>
                            @endforeach
                        </select>
                        <x-ss.field-help for="ss-fulfilment-warehouse">{{ __('Recorded with the pick, so you can see which warehouse the parcel came from.') }}</x-ss.field-help>
                    </div>
                @endif

                @php
                    /*
                     * THE FORWARD STEP FIRST, AND THE MACHINE IS NOT ASKED TO CARE.
                     *
                     * `FulfilmentStage::targetsFrom()` answers in SEQUENCE order, which is the
                     * right contract for a predicate -- a reader can lay it beside the sequence --
                     * and out of `picked` that is `[not_started, packed]`, so the card drew "Undo
                     * picking" before the primary "Mark as packed". Seen on the rendered card, not
                     * reasoned about. The leading control should be the one a merchant came to
                     * press, so the ORDER is a presentation decision and is taken here rather than
                     * by widening the machine's contract into one about screens.
                     */
                    $ssForward = [];
                    $ssBackward = [];

                    foreach ($ssFulfilmentTargets as $ssTarget) {
                        if ($ssCurrentPosition !== null && $ssStage::positionOf($ssTarget) > $ssCurrentPosition) {
                            $ssForward[] = $ssTarget;
                        } else {
                            $ssBackward[] = $ssTarget;
                        }
                    }

                    $ssOrderedTargets = array_merge($ssForward, $ssBackward);
                @endphp
                <div class="d-flex flex-wrap gap-2">
                    @foreach ($ssOrderedTargets as $ssTarget)
                        @php
                            $ssTargetPosition = $ssStage::positionOf($ssTarget);
                            $ssIsForward = $ssCurrentPosition !== null && $ssTargetPosition > $ssCurrentPosition;

                            /* FOUR LABELS FOR THREE TARGETS, because the direction is what a
                               merchant is doing. Keys, not sentences, so the catalogue carries
                               both languages and `Ord008FulfilmentStageScreenTest` can assert that
                               nothing here is a bare literal. */
                            if ($ssTarget === $ssStage::PICKED) {
                                $ssLabel = $ssIsForward ? __('Mark as picked') : __('Reopen the parcel');
                            } elseif ($ssTarget === $ssStage::PACKED) {
                                $ssLabel = __('Mark as packed');
                            } else {
                                $ssLabel = __('Undo picking');
                            }
                        @endphp
                        <button type="button"
                            class="ss-btn ss-btn--sm {{ $ssIsForward ? 'ss-btn--primary' : 'ss-btn--secondary' }} ss-fulfilment-stage-btn"
                            data-ss-fulfilment-stage="{{ $ssTarget }}"
                            aria-label="{{ $ssLabel }}">
                            <i class="{{ $ssStageIcons[$ssTarget] ?? 'ti ti-circle' }}" aria-hidden="true"></i>
                            {{ $ssLabel }}
                        </button>
                    @endforeach
                </div>
            @else
                {{--
                    NO CONTROLS, AND THE REASON IS NAMED. Two different facts reach this branch and
                    a blank card would make them look like one: a settled order (delivered,
                    cancelled or returned — `FulfilmentStateMachine::FORWARD_ONLY`, the published
                    set) genuinely has nowhere to go, while a caller the `updateStatus` policy
                    refuses is being told they may look and not touch. Saying "no further step" to
                    the second would be false.
                --}}
                @if (\App\Support\Orders\FulfilmentStage::targetsFrom($ssFulfilmentStage, $order['order_status']) === [])
                    <p class="ss-help mb-0">{{ __('This order is closed, so its fulfilment stage cannot be changed.') }}</p>
                @else
                    <p class="ss-help mb-0">{{ __('You do not have permission to change this order\'s fulfilment stage.') }}</p>
                @endif
            @endif
        @endif
    </div>
</div>

@if (! empty($ssFulfilmentTargets))
    @push('custom-script')
        <script>
            /*
             * ORD-008. ONE HANDLER FOR EVERY STAGE CONTROL, posting the target the button carries.
             *
             * The REFUSALS ARE PRINTED AS THE SERVER WORDS THEM. `FulfilmentStage` returns one of
             * four sentences through `__()`, each an entry in both `en.json` and `ar.json`, and the
             * door puts it in `message` with a 422. Inventing a client-side sentence here would be
             * a second vocabulary that drifts, and would be English on an Arabic page.
             *
             * The page reloads on success rather than patching the badge, the timestamps, the
             * warehouse selection and the button set in JavaScript: the server already computes
             * all five from one rule set, and a client-side copy is how a screen drifts past the
             * door — the `P4-F033` defect this card exists not to repeat.
             */
            $(document).on('click', '.ss-fulfilment-stage-btn', function() {
                var button = $(this);

                if (button.prop('disabled')) {
                    return;
                }

                button.prop('disabled', true);
                $('#loader').fadeIn();

                $.ajax({
                    url: '{{ route('order.fulfilment.stage') }}',
                    method: 'POST',
                    data: {
                        id: '{{ $order['id'] }}',
                        stage: button.attr('data-ss-fulfilment-stage'),
                        warehouse_id: $('#ss-fulfilment-warehouse').val() || '',
                        _token: '{{ csrf_token() }}'
                    },
                    success: function(data) {
                        $('#loader').fadeOut();
                        show_toastr('{{ __('Success') }}', data.message, 'success');
                        window.location.reload();
                    },
                    error: function(xhr) {
                        $('#loader').fadeOut();
                        button.prop('disabled', false);

                        var message = (xhr.responseJSON && xhr.responseJSON.message)
                            ? xhr.responseJSON.message
                            : '{{ __('Something was wrong.') }}';

                        show_toastr('{{ __('Error') }}', message, 'error');
                    }
                });
            });
        </script>
    @endpush
@endif
