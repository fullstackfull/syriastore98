{{-- THE PRICING-RULE CHOOSER, included once per form because a control may belong to only one form.

     WHAT IS SHOWN AND WHAT IS REFUSED. `product_pricing_rules` HAS NO NAME COLUMN AT ALL -- id,
     pricing_method, quantity_type, field_json, product_json, product_get_json, conditions,
     rule_status, created_by, store_id, timestamps, measured against the module's own migration -- so
     the merchant tells one rule from another by its method and its status. `field_json` is where the
     rule's figures live and `ProductBundleDefinitions::rulesFor()` deliberately does not read it:
     the ruling is "Do not create a second pricing engine", and a screen that prints a figure out of
     a rule has started being one.

     WHEN THIS STORE HAS NO RULES THE SELECT IS NOT RENDERED AT ALL, rather than rendered empty. An
     absent `pricing_rule_id` key is how a definition says "no bundle pricing"; an empty select whose
     only option was blank would say the same thing while looking like a broken control. --}}
@if ($rules !== [])
    <div class="ss-field mt-3">
        <label class="ss-label" for="pricing_rule_id-{{ $kind }}">{{ __('Priced by') }}</label>
        {{-- The options are this store's own rules, from `rulesFor()`, which names `store_id`. The
             handler does NOT trust that: `remember()` re-asks whether the posted id names a rule of
             this store, because a `<select>` is a suggestion to the browser and not a constraint on
             the post. --}}
        <select name="pricing_rule_id" id="pricing_rule_id-{{ $kind }}" class="ss-select"
            aria-describedby="pricing_rule_id-{{ $kind }}-help">
            <option value="">{{ __('No pricing rule — each member is priced as usual') }}</option>
            @foreach ($rules as $rule)
                <option value="{{ $rule['id'] }}"
                    @selected($bundle !== null && $bundle->pricingRuleId() === $rule['id'])>
                    {{ __('Rule #:id — :method (:status)', [
                        'id' => $rule['id'],
                        'method' => str_replace('_', ' ', $rule['method']),
                        'status' => str_replace('_', ' ', $rule['status']),
                    ]) }}
                </option>
            @endforeach
        </select>
        <x-ss.field-help for="pricing_rule_id-{{ $kind }}">
            {{ __('Your existing pricing rule decides what the bundle costs. This screen never changes a price.') }}
        </x-ss.field-help>
    </div>
@endif
