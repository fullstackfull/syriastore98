{{--
    Refund settings, on the design system.
    =============================================================================================

    THREE TOGGLES, THREE EMPTY LABELS. The pattern here put the visible name in a
    `<label class="form-label">` with NO `for`, beside a checkbox whose own associated label —
    `<label class="form-check-label" for="manage_stock"></label>` — was empty. So each control's
    name was on screen and nowhere a screen reader would find it, and the label that WAS
    associated said nothing. The same shape as the WhatsApp notification rows.

    The condition was also written `$order_refunds['x'] ?? '' == 1`, which PHP parses as
    `$order_refunds['x'] ?? ('' == 1)` because `??` binds looser than `==`. It happens to behave
    correctly — a present 0 is falsy and a present 1 is truthy — but it reads as a comparison
    that is not being made. Written as the comparison it means.

    The `hidden` input before each checkbox is NOT decoration: an unchecked checkbox posts
    nothing, so without it the handler cannot tell "switched off" from "not submitted".
--}}
<div class="ss-card" id="Refund_Setting">
    {{ Form::open(['route' => 'refund.settings', 'method' => 'post', 'enctype' => 'multipart/form-data']) }}

    <div class="ss-card__header">
        <div class="ss-page-header__text">
            <h2 class="ss-card__title">{{ __('Refund Settings') }}</h2>
        </div>
    </div>

    @php
        /* GAP-1102: ordered, so the switch shows the row `RefundPolicy::allows()` will use.
           GAP-1112 / GAP-1009: `updateStatus()` keyed its row on (store_id, user_id, name) until
           2026-12-16, so two staff of one store made two rows per name and an unordered read could
           show the other one. The writer now resolves the row this read shows; rows it already left
           behind are not deleted, so the ordering still matters. The explanation lives in
           `OrderRefundController::updateStatus()` and is not restated here. */
        $order_refunds = App\Models\OrderRefundSetting::where('store_id', getCurrentStore())
            ->orderBy('id')
            ->pluck('is_active', 'name')->toArray();

        /* `J371` / `J332`: has this merchant CONFIRMED their shipping-refund preference? Read from
           the service rather than from the array above, so the screen, the refund entitlement and
           an exchange row all take one answer -- the same reason GAP-1102 moved the shipping box's
           condition onto the entitlement's own key. */
        $ssShippingPolicyConfirmed = App\Services\RefundPolicy::shippingRefundDisclosure(getCurrentStore())
            === App\Services\RefundPolicy::DISCLOSURE_CONFIRMED;
    @endphp

    <div class="ss-card__body">
        <div class="row">
            {{-- WRITTEN OUT RATHER THAN LOOPED, on purpose. A `@foreach` over
                 `['manage_stock' => …]` with `:name="$ssName"` renders identically and reads
                 better, and `SettingsPanelContractTest` cannot see a single one of the three
                 field names in it — which it told me immediately when I tried. A contract test
                 that a loop can defeat is weaker than one that requires the names to be literal
                 in the file, so the names stay literal. --}}
            <div class="col-lg-4 col-md-6">
                {{-- The hidden input is NOT decoration: an unchecked checkbox posts nothing, so
                     without it the handler cannot tell "switched off" from "not submitted". --}}
                <input type="hidden" name="manage_stock" value="0">
                <x-ss.switch name="manage_stock" id="manage_stock" value="1"
                             :label="__('Manage Stock')"
                             :checked="(int) ($order_refunds['manage_stock'] ?? 0) === 1" />
            </div>

            <div class="col-lg-4 col-md-6">
                <input type="hidden" name="attachment" value="0">
                <x-ss.switch name="attachment" id="attachment" value="1"
                             :label="__('Attachment')"
                             :checked="(int) ($order_refunds['attachment'] ?? 0) === 1" />
            </div>

            <div class="col-lg-4 col-md-6">
                <input type="hidden" name="shiping_deduct" value="0">
                {{-- GAP-1114. The label read "Shipment amount deduct during" -- BACKWARDS, and on
                     the setting a merchant "discloses". The code reads `is_active = 1` as
                     "shipping MAY be refunded": `RefundPolicy::allows(SHIPPING_DEDUCT, …)` true
                     is what lets `refundEntitlementLimit()` grant the recorded shipping and what
                     renders the refund screen's shipping box. The blade and the code agree, so
                     the CODE is right and the words were wrong -- a merchant switching this ON
                     believing it DEDUCTS shipping was switching shipping refunds on. The
                     constant and the column keep their names (`shiping_deduct`, misspelling and
                     all): renaming either is a data change and this is a copy defect. --}}
                <x-ss.switch name="shiping_deduct" id="shiping_deduct" value="1"
                             :label="__('Refund the shipping amount')"
                             :checked="(int) ($order_refunds['shiping_deduct'] ?? 0) === 1"
                             aria-describedby="shiping_deduct-help" />
                <x-ss.field-help for="shiping_deduct">{{ __('When this is on, a full return can refund the delivery charge as well as the goods. When it is off, the shipping is deducted and is not refunded.') }}</x-ss.field-help>
            </div>
        </div>

        {{--
            `J371` — CONFIRM THE SHIPPING-REFUND POLICY ONCE.
            =========================================================================================

            The owner's ruling of 2026-12-03: «Require merchants to confirm their actual
            shipping-refund policy once. Correct the misleading labels in Arabic and English. Do not
            assume old stored settings necessarily represent the merchant's intention. Preserve
            historical refunds; do not retroactively alter completed settlements.»

            WHY THE QUESTION IS ASKED AT ALL. The switch above read "Shipment amount deduct during"
            in English and Arabic both -- BACKWARDS, on the setting the code reads as "shipping MAY
            be refunded" (`GAP-1114`, corrected in the same change that recorded it). So a merchant
            who switched it ON believing it DEDUCTED shipping was switching shipping refunds on, and
            since `J1` that choice decides a payout. And nothing seeds the table, so a store that has
            never opened this tab has disclosed nothing at all. Both populations are AMBIGUOUS, and
            `J332` says an ambiguous preference must not be guessed at.

            IT BLOCKS NOTHING AND CHANGES NO FIGURE. `RefundPolicy::allows()` is untouched, so the
            ceiling is exactly what shipped: an explicit ON grants the recorded shipping and
            everything else withholds it. A merchant who ignores this keeps the behaviour they have
            -- the same non-breaking posture `J40`'s optional inspection policy takes -- and is
            asked again next time. Narrowing a ceiling because a confirmation is outstanding would be
            the retrospective change the ruling forbids in terms.

            ONCE MEANS ONCE: the block disappears when the confirmation is on record, and
            `OrderRefundController::updateStatus()` writes only the names a save posts and deletes
            none, so a later save of this tab cannot un-confirm it.

            No physical direction anywhere here -- `ms-*`/`me-*` and the design system's own tones,
            which flip with the layout's `dir`.
        --}}
        @if (! $ssShippingPolicyConfirmed)
            <div class="row mt-3">
                <div class="col-lg-8 col-md-12">
                    <div class="ss-card p-3" role="note">
                        <p class="text-sm mb-2">
                            <b>{{ __('Please confirm your shipping-refund policy') }}</b>
                        </p>
                        <p class="text-sm mb-3">
                            {{ __('This switch used to be labelled the wrong way round, so the value stored for your store may not be what you meant. Check the switch above, then confirm it here. Refunds already settled are not affected.') }}
                        </p>
                        <input type="hidden" name="shipping_policy_confirmed" value="0">
                        <x-ss.switch name="shipping_policy_confirmed" id="shipping_policy_confirmed" value="1"
                                     :label="__('I confirm the shipping-refund setting above is my store\'s policy')"
                                     :checked="false"
                                     aria-describedby="shipping_policy_confirmed-help" />
                        <x-ss.field-help for="shipping_policy_confirmed">{{ __('We ask once. Until you confirm, your refund and exchange screens will keep showing this reminder, and nothing about your current refunds changes.') }}</x-ss.field-help>
                    </div>
                </div>
            </div>
        @endif

        {{--
            `J40` / `RET-002` — THE OPTIONAL INSPECTION POLICY, on its own row because it is the one
            switch here that withholds stock rather than changing a form.

            The owner's ruling of 2026-12-02 asks for *"optional inspection policies without
            silently blocking existing merchants"*. OFF is the default and the state of every store
            on the platform — nothing seeds `order_refund_settings`, so an absent row renders as off
            and reads as off at the gate. Switching it ON is the merchant saying "do not return
            goods to sale until somebody has looked at them", and it then applies at all three
            restock doors.

            The help text spells out what the switch does to stock, because the three switches above
            change a form or a figure and this one holds inventory off the shelf. A merchant who
            cannot tell those apart will switch it on and then wonder where their stock went.
        --}}
        <div class="row mt-3">
            <div class="col-lg-8 col-md-12">
                <input type="hidden" name="require_inspection" value="0">
                <x-ss.switch name="require_inspection" id="require_inspection" value="1"
                             :label="__('Require an inspection before returned items go back on sale')"
                             :checked="(int) ($order_refunds['require_inspection'] ?? 0) === 1"
                             aria-describedby="require_inspection-help" />
                <x-ss.field-help for="require_inspection">{{ __('When this is on, a returned item stays out of your sellable stock until somebody records its condition as able to go back on sale. The return itself is still recorded either way. Leave it off to keep the current behaviour.') }}</x-ss.field-help>
            </div>
        </div>
    </div>

    <div class="ss-card__footer ss-card__footer--end">
        <button type="submit" class="ss-btn ss-btn--primary btn-submit">{{ __('Save Changes') }}</button>
    </div>
    {!! Form::close() !!}

    {{--
        `P04-RET-02` -- THE RETURN WINDOW. OWNER DECISION 10, 2026-12-05.

        *"Authorize a configurable return window ... Allow merchant configuration subject to
        applicable statutory customer rights and approved product policy."*

        A SECOND FORM INSIDE THE SAME PANEL, and it has to be. The four switches above post to
        `refund.settings`, whose handler loops over EVERY posted name and writes each into
        `order_refund_settings.is_active` -- a boolean-ish column for a switch. A window is a NUMBER
        OF DAYS in `settings`, so posting it there would store `14` where every reader expects on/off
        and leave the window unreadable. `return.window.settings` is one handler, one field and a
        real range validator; `ReturnPolicySettingController` carries the argument.

        `SettingsPanelContractTest` pins this panel's field set and its route by `contains`, so the
        second `'route' => ...` does not disturb the route assertion and `return_window_days` is
        declared in that file in this same change -- which is how a new settings field is supposed
        to arrive here.

        THE STATUTORY NOTE IS ON SCREEN, NOT INFERRED. A merchant typing `0` into this box is
        entitled to know what it does NOT do: `ReturnWindowPolicy::PROTECTED_REASONS` is a constant,
        the gate consults it BEFORE any window, and defective, incorrect and misdescribed goods come
        back whatever this field says. Decision 10 forbids the setting removing those rights; a
        merchant who believes it does will handle a real claim wrongly.

        The field-help spells out that the figure applies to FUTURE orders only, because the
        immutability is the part a merchant cannot see from the screen and is the part the ruling
        is most specific about.
    --}}
    <div class="ss-card__header">
        <div class="ss-page-header__text">
            <h2 class="ss-card__title">{{ __('Return policy') }}</h2>
        </div>
    </div>

    {{ Form::open(['route' => 'return.window.settings', 'method' => 'post']) }}
    <div class="ss-card__body">
        <div class="row">
            <div class="col-md-6">
                <div class="ss-field">
                    <label class="ss-label" for="return_window_days">{{ __('Return window (calendar days)') }}</label>
                    <input type="number" min="0" max="{{ \App\Services\ReturnWindowPolicy::MAX_WINDOW_DAYS }}"
                           class="ss-input" id="return_window_days" name="return_window_days"
                           aria-describedby="return_window_days-help"
                           value="{{ \App\Services\ReturnWindowPolicy::configuredDaysFor(getCurrentStore()) }}">
                    <x-ss.field-help for="return_window_days">{{ __('Calendar days from confirmed delivery. The window applied to an order is fixed when the order is placed, so changing this does not alter orders you have already taken.') }}</x-ss.field-help>
                </div>
            </div>
        </div>
        <div class="row mt-3">
            <div class="col-md-12">
                {{-- `x-ss.help`, NOT `x-ss.attention`: that component renders a `<ul>` and
                     expects `<li>` children, and its default title is "Needs attention" -- which
                     would label a permanent statement of law as a problem the merchant must fix.
                     Read the component before using it; this is a standing note, not an alert. --}}
                <x-ss.help :title="__('Return policy')">
                    <p>{{ __('Defective, incorrect or misdescribed goods keep their statutory return rights regardless of this window.') }}</p>
                </x-ss.help>
            </div>
        </div>
    </div>

    <div class="ss-card__footer ss-card__footer--end">
        <button type="submit" class="ss-btn ss-btn--primary btn-submit">{{ __('Save Changes') }}</button>
    </div>
    {!! Form::close() !!}
</div>
