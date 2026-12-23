{{--
    `ORD-005` — THE MERCHANT CORRECTS THE DELIVERY DATA. `ORD-004` — AND NOTHING ELSE.
    =============================================================================================

    «السماح بتعديل بيانات التوصيل والملاحظات ضمن الصلاحيات والحالة» — *allow editing delivery data
    and notes, within permissions and status*.

    WHY THIS CARD EXISTS. Measured across `app/` before it did: every write to
    `orders.delivery_comment` was at ORDER CREATION, in one of fifteen payment-gateway callbacks,
    and every write to `delivery_date` was `now()` at a status transition. The only two exceptions
    were outside the web panel — the admin Flutter app's `updateStatus` and the courier's
    `DeliverySyriaOrderController`. So a merchant who mistyped a delivery instruction had no way to
    correct it from this screen at all, and `ORD-006`'s cancel-and-replace was the only recourse:
    a new order number, a refund and a re-charge, to fix a typo.

    ---------------------------------------------------------------------------------------------
    IT IS DRAWN ONLY FROM `$ssDeliveryEditOffered`, which `OrderController::order_view()` computed
    from the `editDeliveryData` policy AND `DeliveryDataEdit::permits()` — the permission and the
    status, both, because the requirement names both. `@permission` would be the wrong gate here
    for the reason the fulfilment partial beside it records: it answers nothing about WHICH store's
    order this is, and `Order` is in neither `config/tenancy.php`'s `scoped_models` nor under any
    global scope.

    THE HANDLER RE-CHECKS EVERY ONE. This is an affordance, never the control.

    ---------------------------------------------------------------------------------------------
    THE THREE FIELDS ARE `DeliveryDataEdit::EDITABLE` AND THE FORM CANNOT NAME A FOURTH, because
    `changesFrom()` reads the input through that set rather than through the request's key set. A
    hand-crafted POST naming `final_price` or `product_json` reaches nothing. That is `ORD-004`
    enforced by construction; `Ord005DeliveryDataEditTest` drives exactly that case.

    DESIGN SYSTEM CLASSES, not Tailwind utilities: this is the merchant admin, which is Blade plus
    the vendored Bootstrap 5 theme plus `public/css/store-syria-ds.css`, and loads no Tailwind at
    all. `ss-card`, `ss-input`, `ss-btn` and `form-label` are the classes the neighbouring cards on
    this screen use.

    NO PHYSICAL-DIRECTION UTILITY ANYWHERE BELOW. The panel must mirror under `dir="rtl"`, and a
    `ms-`/`me-` pair chosen for English is wrong in Arabic only — the direction nobody checks
    first. The grid and the DS classes handle it.
--}}
@if (!empty($ssDeliveryEditOffered))
    <div class="ss-card p-0 mb-4">
        <div class="ss-card__header pb-0">
            <h4 class="mb-2">{{ __('Delivery Details') }}</h4>
            {{-- The scope of the card, stated. A merchant reading "edit" on an order screen will
                 reasonably expect to be able to fix a wrong product, and `ORD-004` forbids exactly
                 that, so the boundary is said here rather than discovered by trying. --}}
            <p class="text-muted mb-0">
                {{ __('You can correct the delivery instructions and your own note. The products and quantities of an order cannot be changed — cancel it and create a replacement instead.') }}
            </p>
        </div>
        <div class="card-body ss-card__body">
            <form method="POST" action="{{ route('order.delivery.detail.update', ['id' => $order['id']]) }}">
                @csrf
                {{--
                    THERE IS NO DATE FIELD HERE AND THAT IS MEASURED, NOT AN OMISSION.

                    `orders.delivery_date` is a RECORD of delivery, not a plan: every writer stamps
                    it with `now()` at a status transition, and `Order::getDeliveryDateAttribute()`
                    returns NULL unless `delivered_status == '1'`. A draft of this form had the
                    field, and the test caught the consequence — the raw column held the date the
                    merchant typed and the screen came back empty, because the accessor hid it.
                    `create_orders_table` declares six date columns and every one of them records
                    something that happened; there is no requested-delivery-date column at all, so
                    that half of `ORD-005` needs a migration and is the owner's to authorise.
                    `DeliveryDataEdit::EDITABLE`'s docblock carries the whole measurement.
                --}}
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label" for="ss-additional-note">{{ __('Additional Note') }}</label>
                        <input type="text" class="form-control ss-input" id="ss-additional-note"
                               name="additional_note" maxlength="255"
                               value="{{ $ssDeliveryEditValues['additional_note'] ?? '' }}">
                    </div>
                    <div class="col-12 mb-3">
                        <label class="form-label" for="ss-delivery-comment">{{ __('Delivery Instructions') }}</label>
                        <textarea class="form-control ss-input" id="ss-delivery-comment" aria-describedby="ss-delivery-comment-help"
                                  name="delivery_comment" rows="3" maxlength="5000"
                                  >{{ $ssDeliveryEditValues['delivery_comment'] ?? '' }}</textarea>
                        {{-- Said because it is not obvious and the handler really does it: an
                             empty field CLEARS the stored value, since clearing a wrong
                             instruction is itself a correction. `changesFrom()` uses
                             `array_key_exists` rather than `filled` for exactly that. --}}
                        <small class="text-muted" id="ss-delivery-comment-help">{{ __('Leave a field empty to clear it.') }}</small>
                    </div>
                </div>
                {{-- `ss-btn--primary` AND NOT `ss-btn` ALONE. The design system declares
                     `background: transparent` on the base class, so a button with no colour
                     variant renders unpainted and its inherited text colour can land on a surface
                     of the same colour. `SsButtonVariantTest` caught exactly that here. --}}
                <button type="submit" class="ss-btn ss-btn--primary">{{ __('Save Delivery Details') }}</button>
            </form>
        </div>
    </div>
@endif
