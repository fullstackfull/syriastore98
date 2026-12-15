{{--
    Switch. A real checkbox underneath, so it keeps every native keyboard and
    form behaviour; this only draws it.
--}}
@props(['name', 'label', 'checked' => false, 'value' => 1, 'id' => null, 'disabled' => false])

@php $inputId = $id ?? 'ss-switch-' . $name; @endphp

{{-- GAP-526. `$attributes->merge()`, NOT `class="ss-switch__input"` BESIDE `{{ $attributes }}`.
     The second shape emits TWO `class` attributes whenever a caller passes one, and an HTML parser
     keeps the FIRST -- so every caller's class was silently discarded. MEASURED in a browser on
     `setting/whatsapp_notify_setting`: the rendered input read
     `class="ss-switch__input" ... data-notification-id="2"` and
     `document.querySelectorAll('.whatsapp-notification').length` was **0**, so the toggle's own
     `change` handler was bound to nothing and the switch was INERT -- a merchant's click did
     nothing at all, which is worse than the HTTP 500 the route answers when it IS called, and is
     why GAP-526 was found by driving the browser rather than the route. `data-notification-id`
     survived, which is what names the mechanism: it is not a `class`, so it was not duplicated.

     Two of the three callers were live JavaScript hooks. See
     `Tests\Unit\Ui\SwitchComponentForwardsItsClassTest`, which censuses every `<x-ss.switch>` call
     site rather than the three that exist today. --}}
<label class="ss-switch" for="{{ $inputId }}">
    <input type="checkbox"
           {{ $attributes->merge(['class' => 'ss-switch__input']) }}
           id="{{ $inputId }}"
           name="{{ $name }}"
           value="{{ $value }}"
           @checked($checked)
           @disabled($disabled)>
    <span class="ss-switch__track" aria-hidden="true"></span>
    <span class="ss-switch__label">{{ $label }}</span>
</label>
