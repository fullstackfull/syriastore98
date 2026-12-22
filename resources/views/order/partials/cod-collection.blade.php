{{--
    `P04-COD-01` -- THE CASH-COLLECTION CARD.

    THE OWNER'S DECISION OF 2026-10-24, which is what this card is for:

        "Require a separate verified cash collection event, recording the collector (merchant,
         courier or delivery company), collection amount, time and supporting evidence."

    AND THE AUTHORISATION OF 2026-12-04, whose second half is why this card exists at all:

        "Recording and settlement must become available coherently."

    WHAT WAS INCOHERENT. Once `cod_collection_events` was created, two gates changed state together:
    COD wallet credit became releasable, and the `payment_status` door began REFUSING `Paid` on a
    COD order with no authoritative collection. The door to satisfy that refusal --
    `POST order/cod-collection`, with its policy, its rules and its tests -- was built, and
    NOTHING IN `resources/views/` POSTED TO IT. Measured: a search for the route name over the whole
    of `resources/` returned the declaration and nothing else. So the merchant was refused the
    status and offered no way to earn it, which is the locked door ruling `J57` refuses, one layer
    further out: the door was built and then opened by nothing.

    THIS CARD DECIDES NOTHING. Every rule about what makes an event verifiable is
    `CodCollectionService::refusalFor()`, which is the owner's wording, and the door reports its
    sentence verbatim. A second copy of the collector vocabulary, the amount tolerance or the time
    bounds in Blade is the duplication `J20` had to collapse for the settled-order predicate -- so
    the select below is built FROM the service's own constant and the labels are DERIVED from the
    vocabulary rather than written out beside it.

    THE FIVE STATES EACH NAME THEMSELVES, and that is this card's own rule rather than a style: a
    blank card would make a non-COD order, an installation without the table, an already-recorded
    collection, an unauthorised reader and an order still awaiting collection look identical, and
    four of those are not problems. `CodCollectionCardTest` drives all five.

    @see \App\Http\Controllers\CodCollectionController::store()   the door, and its validator
    @see \App\Services\CodCollectionService::refusalFor()         the owner's rules, in one place
    @see \App\Services\CodSettlementRule                          what a recorded event then permits
    @see \Tests\Unit\Ui\CodCollectionCardTest
--}}
@if (! empty($ssCodApplies))
    <div class="ss-card p-0 mb-4" id="ss-cod-collection-card">
        <div class="ss-card__header pb-0">
            <h4 class="mb-2">{{ __('Cash Collection') }}</h4>
            <p class="text-muted mb-0">
                {{ __('A cash-on-delivery order is settled by a recorded collection, not by its delivery status.') }}
            </p>
        </div>
        <div class="card-body ss-card__body">
            @if (empty($ssCodMechanism))
                {{-- THE INSTALLATION CANNOT ACCEPT ONE. This is the opposite fact from "nothing has
                     been collected yet", and saying the wrong one would read as a merchant who has
                     not done the work rather than a platform that cannot take the record. --}}
                <p class="ss-help mb-0">
                    {{ __('Cash collection recording is not available on this installation yet.') }}
                </p>
            @elseif (! empty($ssCodCollection))
                <p class="ss-help">{{ __('A cash collection is recorded for this order.') }}</p>

                <dl class="row mt-3 align-items-center mb-0">
                    <dt class="col-sm-4 ss-dl__term">{{ __('Collector') }}</dt>
                    <dd class="col-sm-8 text-sm">
                        {{-- DERIVED FROM THE VOCABULARY, never a map written out here: the service
                             owns the set and a label list beside it could disagree with it. --}}
                        {{ __(ucwords(str_replace('_', ' ', (string) $ssCodCollection->collector_type))) }}
                        <span class="ss-muted">#{{ (int) $ssCodCollection->collector_id }}</span>
                    </dd>

                    <dt class="col-sm-4 ss-dl__term">{{ __('Amount Collected') }}</dt>
                    <dd class="col-sm-8 text-sm">{{ $ssCodCollection->amount }}</dd>

                    <dt class="col-sm-4 ss-dl__term">{{ __('Collected At') }}</dt>
                    <dd class="col-sm-8 text-sm">
                        {{ $ssCodCollection->collected_at }}
                        {{-- SAID BECAUSE THE TWO REALLY DIFFER and reconciliation keys on this one:
                             a courier round is entered after the fact, so this is not `created_at`. --}}
                        <span class="d-block ss-muted">{{ __('When the cash changed hands, which is not when this record was written.') }}</span>
                    </dd>

                    <dt class="col-sm-4 ss-dl__term">{{ __('Supporting Evidence') }}</dt>
                    <dd class="col-sm-8 text-sm">{{ $ssCodCollection->evidence }}</dd>

                    <dt class="col-sm-4 ss-dl__term">{{ __('Recorded By') }}</dt>
                    <dd class="col-sm-8 text-sm">
                        {{-- WHO ENTERED IT IS NOT WHO TOOK THE MONEY, and collapsing the two
                             destroys the collector-liability trail the 2026-10-24 decision asks to
                             preserve. Which KIND of principal is read from the service's own
                             recorder-to-collector derivation rather than from a literal here,
                             because the id spaces collide: a courier is a `delivery_boys` row and
                             every other principal is a `users` row. --}}
                        @if (array_key_exists((string) $ssCodCollection->recorded_by_type, \App\Services\CodCollectionService::DERIVED_COLLECTOR_TYPE_BY_RECORDER))
                            {{ __('Entered from the courier app') }}
                        @else
                            {{ __('Entered from the merchant panel') }}
                        @endif
                        <span class="ss-muted">#{{ (int) $ssCodCollection->recorded_by }}</span>
                    </dd>
                </dl>

                {{-- NO FORM HERE, AND THE REASON IS AT THE ENGINE: `cod_collection_events.order_id`
                     is UNIQUE, so a second submission is refused whatever this screen offers.
                     Partial collection is a concept this product does not have. An offered control
                     that can only refuse is the defect `P4-F033` found on this very page. --}}
            @elseif (empty($ssCodMayRecord))
                <p class="ss-help">{{ __('No cash collection is recorded for this order yet.') }}</p>
                <p class="ss-muted mb-0">
                    {{ __('You do not have permission to record a cash collection on this order.') }}
                </p>
            @else
                <p class="ss-help">{{ __('No cash collection is recorded for this order yet.') }}</p>

                @if (! empty($ssCodSettlementRefusal))
                    {{-- THE REFUSAL THE PAYMENT CONTROL ON THIS SAME SCREEN ANSWERS, printed beside
                         the form that satisfies it. Reading one without the other is what made
                         recording and settlement incoherent. --}}
                    <div class="ss-attention ss-attention--warning mb-3" role="status"
                        data-ss-cod-settlement-refused="1">
                        <i class="ti ti-alert-triangle" aria-hidden="true"></i>
                        {{-- PRINTED AS GIVEN, NOT RE-TRANSLATED: `refusalForAssertedSettlement()`
                             returns the sentence already through `__()`, so a second call here
                             would look up an Arabic string as a key and is at best a no-op. --}}
                        <span>{{ $ssCodSettlementRefusal }}</span>
                    </div>
                @endif

                <form method="POST" action="{{ route('cod.collection.store') }}" id="ss-cod-collection-form">
                    @csrf
                    {{-- THE ORDER IS CARRIED IN THE BODY because this route has no `{id}` segment,
                         which is its sibling `order-payment-status`' shape too. It is not a tenant
                         check and is not treated as one: `OrderPolicy::recordCashCollection()`
                         compares the ORDER's store against the authenticated principal's, and a
                         posted `store_id` would only compare the caller's own two values. --}}
                    <input type="hidden" name="order_id" value="{{ (int) $order['id'] }}">

                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label" for="ss-cod-collector-type">{{ __('Collector') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            <select class="form-control ss-input" id="ss-cod-collector-type" name="collector_type" required aria-required="true">
                                <option value="">{{ __('Select') }}</option>
                                @foreach ($ssCodCollectorTypes as $ssCodType)
                                    <option value="{{ $ssCodType }}">{{ __(ucwords(str_replace('_', ' ', (string) $ssCodType))) }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div class="col-md-6 mb-3">
                            <label class="form-label" for="ss-cod-collector-id">{{ __('Collector Reference') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            <input type="number" class="form-control ss-input" id="ss-cod-collector-id" aria-describedby="ss-cod-collector-id-help"
                                   name="collector_id" min="1" step="1" required aria-required="true">
                            <small class="text-muted" id="ss-cod-collector-id-help">{{ __('Which merchant account, courier or delivery company took the cash.') }}</small>
                        </div>

                        <div class="col-md-6 mb-3">
                            <label class="form-label" for="ss-cod-amount">{{ __('Amount Collected') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            <input type="number" class="form-control ss-input" id="ss-cod-amount" aria-describedby="ss-cod-amount-help"
                                   name="amount" min="0" step="0.01" required aria-required="true"
                                   value="{{ $ssCodAmountDue }}">
                            {{-- PREFILLED WITH THE ORDER TOTAL AND STILL EDITABLE: the rule compares
                                 the two and refuses a disagreement, so this is a convenience and
                                 never the check. --}}
                            <small class="text-muted" id="ss-cod-amount-help">{{ __('This order\'s total is filled in. A collection that does not match it cannot settle the order.') }}</small>
                        </div>

                        <div class="col-md-6 mb-3">
                            <label class="form-label" for="ss-cod-collected-at">{{ __('Collected At') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            {{-- DELIBERATELY NOT PREFILLED WITH THE CURRENT TIME. The rule's own
                                 words are that this must record when the cash changed hands and not
                                 when the row was written, and a prefilled "now" invites exactly the
                                 value it refuses. --}}
                            <input type="datetime-local" class="form-control ss-input" id="ss-cod-collected-at" aria-describedby="ss-cod-collected-at-help"
                                   name="collected_at" required aria-required="true">
                            <small class="text-muted" id="ss-cod-collected-at-help">{{ __('When the cash changed hands, which is not when this record was written.') }}</small>
                        </div>

                        <div class="col-12 mb-3">
                            <label class="form-label" for="ss-cod-evidence">{{ __('Supporting Evidence') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            <textarea class="form-control ss-input" id="ss-cod-evidence" aria-describedby="ss-cod-evidence-help"
                                      name="evidence" rows="2" maxlength="16000" required aria-required="true"></textarea>
                            <small class="text-muted" id="ss-cod-evidence-help">{{ __('A receipt number, a signature reference or a photo reference. What counts as sufficient depends on who collected.') }}</small>
                        </div>
                    </div>

                    {{-- `ss-btn--primary` AND NOT `ss-btn` ALONE: the design system declares
                         `background: transparent` on the base class, so a variantless button
                         renders unpainted on a surface that can match its inherited text colour.
                         `SsButtonVariantTest` caught exactly that on the neighbouring card. --}}
                    <button type="submit" class="ss-btn ss-btn--primary" id="ss-cod-collection-submit">
                        {{ __('Record Cash Collection') }}
                    </button>
                </form>
            @endif
        </div>
    </div>
@endif
