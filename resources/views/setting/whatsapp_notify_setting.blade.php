{{--
    WhatsApp notifications, on the design system.
    =============================================================================================

    EVERY NOTIFICATION TOGGLE HAD NO ACCESSIBLE NAME. The pattern was a visible
    `<label class="form-label">` with NO `for`, beside a checkbox whose own
    `<label class="form-check-label" for="…"></label>` was EMPTY — so the name was on screen and
    nowhere a screen reader would find it, and the one label that WAS associated said nothing.
    Thirteen of them on one screen, depending on how many notification types the store has.

    `<x-ss.switch>` takes the name as text, so the control cannot ship without one.

    The toggles post under the notification's numeric id, which is why this panel's field
    contract pins only the two named fields.
--}}
<div id="whatsapp-notification-settings" class="ss-card">
    {{ Form::model($setting, ['route' => 'whatsapp-notification', 'method' => 'post']) }}
    @csrf

    <div class="ss-card__header">
        <div class="ss-page-header__text">
            <h2 class="ss-card__title">{{ __('WhatsApp Business API') }}</h2>
        </div>
    </div>

    <div class="ss-card__body">
        <div class="row">
            <div class="col-lg-6">
                <div class="ss-field">
                    <label class="ss-label" for="whatsapp_phone_number_id">{{ __('WhatsApp Phone number ID') }}</label>
                    <input type="text" class="ss-input" id="whatsapp_phone_number_id"
                           name="whatsapp_phone_number_id"
                           value="{{ $setting['whatsapp_phone_number_id'] ?? '' }}"
                           placeholder="{{ __('WhatsApp Phone number ID') }}">
                </div>
            </div>
            <div class="col-lg-6">
                {{-- F117: the stored credential never reaches the page; the handler keeps it when
                     this box posts empty. Both halves, because either alone is a defect. --}}
                <x-ss.secret-field
                    name="whatsapp_access_token"
                    :label="__('WhatsApp Access Token')"
                    :stored="$setting['whatsapp_access_token'] ?? null" />
            </div>
        </div>

        {{-- GAP-526. INSTRUCTED ONLY NOW THAT THE SWITCHES SAVE. `DeferredChoiceGuidanceTest`
             declared this group OPEN with the reason "the switches answer HTTP 500 and save
             nothing; an instruction for a control that does not work is a false statement" -- the
             same disposition `storage_setting` and `display_tax_option` still carry. The handler is
             fixed in this change, so the sentence can now be true.

             AND IT STATES THE FACT A MERCHANT CANNOT SEE: `Utility::SendMsgs()` (Utility.php:2770)
             sends only when `whatsapp_phone_number_id` AND `whatsapp_access_token` are both set AND
             the template's `is_active == 1` -- all three in one condition. So a merchant who flips
             every switch and leaves the two boxes above empty has configured nothing, and the
             screen said so nowhere. `AbandonedMessageDispatch` agrees from the other side: a
             switched-off template answers "...is switched off. Turn it on to message shoppers."

             The two labels are QUOTED EXACTLY and are registered in
             `test_every_label_an_instruction_quotes_is_a_label_that_really_exists`, in both
             languages, so a rename of either box cannot leave this sentence pointing at a control
             that no longer has that name. --}}
        {{-- THE FIELDSET STAYS INLINE rather than becoming `x-ss.choice-group`, for the reason
             `email_notify_setting.blade.php:44` states for its own group: the settings census in
             `DeferredChoiceGuidanceTest` finds these groups by counting literal `<fieldset>`
             elements and reading their legends out of the SOURCE, so a component-based group
             disappears from it -- measured here, `fieldsets` fell 11 to 10 and this group left the
             census entirely while the accounted-for case stayed green, because a control that
             vanishes is not an UNACCOUNTED one. Same blind spot `MerchantChoiceInstructionResidual
             Test`'s docblock records for the source-read `aria-describedby`. --}}
        <fieldset class="ss-field" aria-describedby="whatsapp_notify-group-help">
            <legend class="ss-label">{{ __('Send a WhatsApp message when') }}</legend>
            <p class="ss-field__hint" id="whatsapp_notify-group-help">
                {{ __('Each of these decides whether one event sends a WhatsApp message. Nothing is sent until WhatsApp Phone number ID and WhatsApp Access Token above are both filled in.') }}
            </p>
            <div class="row">
                @foreach ($WhatsappNotification as $notification)
                    <div class="col-lg-4 col-md-6">
                        {{-- GAP-526. `data-notification-id` IS THE ROW ID AND SAYS SO, and it is
                             why these switches now save at all: the toggle in
                             `setting/index.blade.php` sent `$(this).attr('id')`, which is the
                             PREFIXED id this element carries so that its `for` target is usable and
                             unique on a panel that also holds two text inputs. The server read it
                             as a row id, found nothing and assigned to null -- HTTP 500 on every
                             toggle, for every merchant.

                             NOT `name`, although `name` already holds the bare id: these checkboxes
                             also POST under that name with "Save Changes", so reading it here would
                             couple two meanings and a rename of the form field would silently break
                             the toggle instead of failing visibly. `x-ss.switch` forwards
                             `{{ $attributes }}`, so this needs no change to the component. --}}
                        <x-ss.switch :name="(string) $notification->id"
                                     :id="'whatsapp-notify-' . $notification->id"
                                     value="1"
                                     :label="$notification->name"
                                     :checked="$notification->is_active == 1"
                                     data-notification-id="{{ $notification->id }}"
                                     class="whatsapp-notification" />
                    </div>
                @endforeach
            </div>
        </fieldset>
    </div>

    <div class="ss-card__footer ss-card__footer--between">
        <a href="#" data-ajax-popup1="true" data-size="md"
           data-title="{{ __('Send Test whatsapp massage') }}"
           data-url="{{ route('whatsappmassage.test') }}"
           class="ss-btn ss-btn--secondary test-whatsapp-massage">{{ __('Send Test Message') }}</a>

        <button type="submit" class="ss-btn ss-btn--primary btn-submit">{{ __('Save Changes') }}</button>
    </div>
    {{ Form::close() }}
</div>
