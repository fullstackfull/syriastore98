{{--
    Review settings, on the design system. `CUST-005` / owner question `J19`.

    THE ONE CONTROL ON THIS PANEL IS THE ANSWER TO `J19`, and it is a per-store setting rather than
    a platform rule because a single answer is wrong in both directions -- a shop that sells in
    person, or whose orders predate the verified-purchase record, would refuse every genuine buyer.
    The whole argument is in `App\Support\Commerce\ReviewEligibility`.

    IT IS OFF BY DEFAULT, which is what lets it ship with no migration and no backfill: a store
    with no row behaves exactly as it does today.

    THE HINT SAYS WHAT THE SWITCH DOES *AND* WHAT IT DOES NOT DO. A merchant turning this on will
    reasonably expect the reviews already on their storefront to be re-checked, and they are not --
    the setting governs admission and never retrospect. Saying so on the screen is the only place
    that expectation can be corrected, and an unstated one becomes a support ticket about missing
    reviews that were never going to disappear.
--}}
<div class="ss-card" id="Review_Setting">
    {{ Form::model($setting, ['route' => 'review.settings', 'method' => 'POST']) }}

    <div class="ss-card__header">
        <div class="ss-page-header__text">
            <h2 class="ss-card__title">{{ __('Review Settings') }}</h2>
        </div>
    </div>

    <div class="ss-card__body">
        <div class="row">
            <div class="col-md-12">
                <fieldset class="ss-field" aria-describedby="review_requires_purchase-help">
                    <legend class="ss-label">{{ __('Who can review a product') }}</legend>

                    <x-ss.switch name="review_requires_purchase" id="review_requires_purchase" value="on"
                                 :label="__('Only customers who bought the product can review it')"
                                 :checked="isset($setting['review_requires_purchase']) && $setting['review_requires_purchase'] == 'on'" />

                    <p class="ss-field__hint" id="review_requires_purchase-help">
                        {{ __('While this is off, any signed-in customer can review any product in your store. While it is on, a customer must have an order containing the product that has not been cancelled or returned. Reviews already published are not affected either way, and every review keeps showing whether the reviewer bought the product.') }}
                    </p>
                </fieldset>
            </div>
        </div>
    </div>

    <div class="ss-card__footer ss-card__footer--end">
        <button type="submit" class="ss-btn ss-btn--primary btn-submit">{{ __('Save Changes') }}</button>
    </div>

    {{ Form::close() }}
</div>
