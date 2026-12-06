{{-- `J62` / `PRD-005` CLAUSE (ii) — THE SHOPPER-FACING BUNDLE SELECTOR.

     The owner directive, verbatim: *"Immediately complete the remaining PRD-005 functionality,
     including the shopper-facing flexible selector and its actual checkout integration. Use the
     existing ProductBundle architecture and refusalForSelection contract, including storefront
     themes, cart behaviour, pricing, inventory and order integration."*

     `$ssBundleOffer` is computed in `HomeController::product_detail()` by
     `App\Services\Commerce\BundleBasket::offer()`, from the ROUTE'S OWN STORE
     (`getStore($storeSlug)`) and never from `getCurrentStore()`: that reads the default `web`
     guard, which is null for a shopper and answers for the WRONG store for a shopper who also
     holds a panel login (`CLAUDE.md` §1). It is `[]` when the product has no bundle definition and
     when `carts.bundle_selection` has not been created, so this include is inert until the
     migration has run and the page is then byte-identical to the page before this feature existed.

     ---------------------------------------------------------------------------------------------
     A REAL `<form>`, NOT THE ATTRIBUTE-DRIVEN AJAX BUTTON BESIDE IT.

     `public/assets/js/front-theme.js` adds a loose product by reading HTML ATTRIBUTES off the
     button (`product_id`, `variant_id`, and a `qty` it finds with `closest('div').find(...)`) --
     a shape that cannot carry a per-member quantity map at all. A real form with real inputs is
     also operable by keyboard and submittable before any script has run, and the refusal comes
     back through `Session::get('error')`, which ALL FOUR copies of `front_end/layouts/app.blade.php`
     already render as a toast (measured: one occurrence of each flash key in each of the four). So
     every theme a shopper can land on carries the refusal with NO layout edit.

     ---------------------------------------------------------------------------------------------
     NO BUNDLE TOTAL IS PRINTED, AND THAT IS THE RULING RATHER THAN AN OMISSION.

     `J62`'s ruling is *"Do not create a second pricing engine"*, and
     `ProductBundleDefinitions::rulesFor()` records that `field_json` -- where a rule's figures live
     -- is deliberately never read: *"a layer that hands a figure to a screen has started being
     one"*. So each member prints ITS OWN price through the same `currency_format_with_sym()` every
     other storefront surface uses, and the bundle's discount is stated as a FACT about the basket
     rather than as a number this view worked out. `ProductPricingRule::productPricingApply()`
     computes it when the basket is read, from the `conditions` document
     `ProductBundle::engineConditions()` emits.

     ---------------------------------------------------------------------------------------------
     COLOURS: MAPPED UTILITIES AND DESIGN-SYSTEM CLASSES ONLY. The measured trap, not a preference.

     The storefront loads the Tailwind RUNTIME JIT CDN, so a utility is injected after the theme
     stylesheet and wins on source order at equal specificity. Dark mode is delivered by
     `public/css/storefront-appearance.css`, which re-points a FIXED set of utilities at tokens --
     read from that file: `bg-white`, `bg-gray-50/100/200`, `bg-primary`, `text-black`,
     `text-white`, `text-primary`, `text-gray-400..900`, `border-gray-100/200/300`, and nothing
     else. Anything outside that set stays LIGHT on a dark page while looking perfectly correct in
     every light-mode check -- the exact shape that let 18 contrast failures survive a stylesheet
     that had already been fixed. Every status colour here is therefore `.ss-alert` / `.ss-badge`
     from `public/css/store-syria-ds.css`, whose `--ss-*` pairs have explicit values in every theme
     block.

     RTL NEEDS NO SECOND RULE, because there is no physical-direction utility anywhere below:
     spacing is on the block axis (`mt-*`, `mb-*`, `py-*`) or symmetric (`gap-*`, `px-*`), and the
     design-system components are built on logical properties. A `ltr:`/`rtl:` pair would be a
     statement that this block has a direction, which it does not. --}}
@php
    $ssBundle = $ssBundleOffer['bundle'] ?? null;
@endphp

@if (!empty($ssBundleOffer) && $ssBundle)
    <section class="mt-6 mb-6" data-ss-section="bundle-selector" data-ss-bundle-kind="{{ $ssBundleOffer['kind'] }}">
        <div class="bg-gray-50 border border-gray-200 rounded-md p-4 md:p-6">

            @if (! $ssBundleOffer['offerable'])
                {{-- NOTHING IS OFFERED AND THE REASON IS GIVEN. A chooser that cannot be completed
                     -- a fixed bundle missing a member, a flexible one with fewer offerable members
                     than `select_min` -- is worse than an absence, because the shopper fills it in
                     and is refused. `BundleBasket` §5(b) carries the decision. --}}
                <h2 class="text-xl font-bold text-gray-900 mb-2">{{ __('Bundle') }}</h2>
                <div class="ss-alert ss-alert--warning" role="status" aria-live="polite">
                    <div class="ss-alert__content">
                        <p class="ss-alert__body">{{ \App\Support\Commerce\BundleRefusalMessages::forReason($ssBundleOffer['reason']) }}</p>
                    </div>
                </div>
            @else
                <form method="POST" action="{{ route('bundle.add', [$store->slug, $product->id]) }}">
                    @csrf

                    {{-- A `<fieldset>` with a `<legend>`, because the controls below are ONE
                         question with several parts: a screen reader announces the legend with
                         each control, so "quantity, 2" becomes "build your bundle, quantity of
                         <product>, 2". Without it each number input is an unrelated field, which
                         is what `P03-A-03` measured on the stepper on this same page (32
                         `button-name` and 16 `label` nodes, and zero on the four routes the Phase
                         03 sweep scanned, because this surface was never in the sweep). --}}
                    <fieldset class="border-0 p-0 m-0">
                        <legend class="text-xl font-bold text-gray-900 mb-1 p-0">
                            @if ($ssBundleOffer['kind'] === \App\Support\Commerce\ProductBundle::FIXED)
                                {{ __('This bundle includes') }}
                            @else
                                {{ __('Build your bundle') }}
                            @endif
                        </legend>

                        @if ($ssBundleOffer['kind'] === \App\Support\Commerce\ProductBundle::FLEXIBLE)
                            <p class="text-gray-700 mb-4" id="ss-bundle-rule-{{ $product->id }}">
                                @if ($ssBundleOffer['select_min'] === $ssBundleOffer['select_max'])
                                    {{ __('Choose :count different items from the list below.', ['count' => $ssBundleOffer['select_min']]) }}
                                @else
                                    {{ __('Choose between :min and :max different items from the list below.', ['min' => $ssBundleOffer['select_min'], 'max' => $ssBundleOffer['select_max']]) }}
                                @endif
                            </p>
                        @else
                            <p class="text-gray-700 mb-4">
                                {{ __('Everything below is included in this bundle, at the quantities shown.') }}
                            </p>
                        @endif

                        @php
                            /*
                             * THE EFFECTIVE QUANTITY OF EVERY MEMBER, COMPUTED ONCE.
                             *
                             * `BundleSelectionController::refuse()` flashes the shopper's own
                             * quantities back, so a refused selection re-renders filled in rather
                             * than reset to `min`. This map is the ONE source both the number
                             * inputs and the "Items chosen" readout below read, because a readout
                             * computed separately from the controls it describes is free to
                             * disagree with them -- and after a refusal is exactly when a shopper
                             * is reading it.
                             *
                             * A FIXED member is not read back: its quantity is the merchant's,
                             * stated and posted rather than chosen, so there is nothing of the
                             * shopper's to restore. An unofferable member has no control at all
                             * and counts as zero.
                             */
                            $ssFlexibleOffer = $ssBundleOffer['kind'] === \App\Support\Commerce\ProductBundle::FLEXIBLE;
                            $ssChosenQuantities = [];

                            foreach ($ssBundleOffer['members'] as $ssCountMember) {
                                $ssCountId = (int) $ssCountMember['product_id'];

                                if (! $ssCountMember['offerable']) {
                                    $ssChosenQuantities[$ssCountId] = 0;
                                    continue;
                                }

                                $ssChosenQuantities[$ssCountId] = $ssFlexibleOffer
                                    ? (int) old('selection.' . $ssCountId, $ssCountMember['min'])
                                    : (int) $ssCountMember['min'];
                            }

                            $ssChosenCount = count(array_filter(
                                $ssChosenQuantities,
                                function ($ssQuantity) {
                                    return $ssQuantity > 0;
                                }
                            ));
                        @endphp

                        <ul class="list-none p-0 m-0 space-y-3">
                            @foreach ($ssBundleOffer['members'] as $ssMember)
                                @php
                                    $ssMemberProduct = $ssMember['product'];
                                    $ssMemberName = $ssMemberProduct->name ?? '';
                                    $ssInputId = 'ss-bundle-' . $product->id . '-' . $ssMember['product_id'];
                                @endphp
                                <li class="bg-white border border-gray-200 rounded-md p-3 flex flex-col sm:flex-row sm:items-center gap-3">
                                    <div class="grow">
                                        <p class="font-medium text-gray-900 m-0">
                                            @if ($ssMemberProduct && !empty($ssMemberProduct->slug))
                                                <a class="text-gray-900 hover:text-primary"
                                                   href="{{ url($store->slug . '/product/' . $ssMemberProduct->slug) }}">{{ $ssMemberName }}</a>
                                            @else
                                                {{ $ssMemberName !== '' ? $ssMemberName : __('This item is no longer listed') }}
                                            @endif
                                        </p>
                                        @if ($ssMemberProduct)
                                            <p class="text-sm text-gray-600 m-0">{{ currency_format_with_sym($ssMemberProduct->final_price ?? 0, $store->id) }}</p>
                                        @endif
                                        @if (! $ssMember['offerable'])
                                            <p class="m-0 mt-1">
                                                <span class="ss-badge ss-badge--warning">{{ __('Unavailable') }}</span>
                                                <span class="text-sm text-gray-600">{{ \App\Support\Commerce\BundleRefusalMessages::forReason($ssMember['reason']) }}</span>
                                            </p>
                                        @endif
                                    </div>

                                    <div class="shrink-0">
                                        @if (! $ssMember['offerable'])
                                            {{-- NO INPUT AT ALL for a member that cannot be bought,
                                                 so nothing is posted for it and the server's own
                                                 refusal can never be triggered by a control this
                                                 page rendered. A `disabled` input would look the
                                                 same and post nothing either, but it would also be
                                                 a focus stop that announces a dead control. --}}
                                        @elseif ($ssBundleOffer['kind'] === \App\Support\Commerce\ProductBundle::FIXED)
                                            {{-- A FIXED member's quantity is the merchant's, so it
                                                 is stated and posted, not chosen. The hidden input
                                                 carries it and the badge says what it is, which is
                                                 the pair a shopper can check. --}}
                                            <span class="ss-badge ss-badge--info">{{ __('Quantity: :count', ['count' => $ssMember['min']]) }}</span>
                                            {{-- READ FROM THE SAME MAP THE NUMBER INPUTS READ, so
                                                 that EVERY control on this form has one source and
                                                 the kind decision lives in exactly one place. The
                                                 map holds the merchant's quantity for a fixed
                                                 member by construction; reading `$ssMember['min']`
                                                 here instead would be a second spelling of the
                                                 same fact, and it would make that decision
                                                 unobservable -- measured: a mutation that restores
                                                 a fixed member SURVIVED while this input read the
                                                 member directly, because nothing then depended on
                                                 the gate. --}}
                                            <input type="hidden" name="selection[{{ $ssMember['product_id'] }}]" value="{{ $ssChosenQuantities[(int) $ssMember['product_id']] ?? $ssMember['min'] }}">
                                        @else
                                            <label for="{{ $ssInputId }}" class="text-sm text-gray-700 block mb-1">
                                                {{ __('Quantity of :name', ['name' => $ssMemberName]) }}
                                            </label>
                                            {{-- `min`/`max` come off the bundle's own
                                                 `allowedRangeOf()`, so the control cannot offer a
                                                 quantity the definition forbids. They are a
                                                 courtesy and NOT the check: the server asks
                                                 `ProductBundle::refusalForSelection()` regardless,
                                                 and a request that ignores these attributes is
                                                 refused with the member's own sentence. A browser
                                                 constraint that is treated as a guard is the
                                                 "the UI prevents X" claim the tenancy skill §6.11
                                                 records somebody making without reading the
                                                 script. --}}
                                            <input type="number" id="{{ $ssInputId }}"
                                                   class="form-input w-20 text-center ss-bundle-qty"
                                                   name="selection[{{ $ssMember['product_id'] }}]"
                                                   value="{{ $ssChosenQuantities[(int) $ssMember['product_id']] ?? $ssMember['min'] }}"
                                                   min="{{ $ssMember['min'] }}" max="{{ $ssMember['max'] }}" step="1"
                                                   inputmode="numeric"
                                                   aria-describedby="ss-bundle-rule-{{ $product->id }}">
                                            <span class="text-sm text-gray-600 block mt-1">{{ __('Up to :count', ['count' => $ssMember['max']]) }}</span>
                                        @endif
                                    </div>
                                </li>
                            @endforeach
                        </ul>

                        @if ($ssBundleOffer['kind'] === \App\Support\Commerce\ProductBundle::FLEXIBLE)
                            {{-- A LIVE COUNT, as PROGRESSIVE ENHANCEMENT ONLY. The server decides;
                                 this tells the shopper where they are before they submit. It is
                                 inside `role="status" aria-live="polite"` so a screen-reader user
                                 is told the count changed, and the markup it starts with is the
                                 true count for the rendered defaults -- so with no JavaScript at
                                 all it is correct rather than empty. --}}
                            <p class="text-sm text-gray-700 mt-4 mb-0" role="status" aria-live="polite"
                               data-ss-bundle-count="{{ $product->id }}"
                               data-ss-bundle-count-text="{{ __('Items chosen: :count', ['count' => ':count']) }}">
                                {{ __('Items chosen: :count', ['count' => $ssChosenCount]) }}
                            </p>
                        @endif

                        @if ($ssBundle->pricingRuleId() !== null)
                            {{-- TRANSPARENT PRICING WITHOUT A SECOND ENGINE. The ruling asks for
                                 "transparent pricing"; it also forbids a second engine, and the
                                 figure lives in the rule's `field_json`, which this project
                                 deliberately never reads outside the engine. So the shopper is
                                 told the TRUE and checkable thing: a bundle price applies and the
                                 basket shows it. Saying a number here would mean computing one. --}}
                            <p class="text-sm text-gray-700 mt-2 mb-0">
                                {{ __('This shop has set a bundle price for these items. Your basket shows it once they are in it.') }}
                            </p>
                        @endif

                        <button type="submit" class="btn-primary w-full max-w-sm mt-4">
                            <i class="fa-solid fa-cart-shopping" aria-hidden="true"></i>
                            {{ __('Add bundle to basket') }}
                        </button>
                    </fieldset>
                </form>
            @endif
        </div>
    </section>

    @once
        @push('page-script')
            <script>
                /*
                 * `J62` / `PRD-005` -- THE LIVE COUNT, AND NOTHING ELSE.
                 *
                 * This script VALIDATES NOTHING and SUBMITS NOTHING. It reads the number inputs of
                 * one bundle and rewrites a sentence. The form works identically with it removed,
                 * which is why the server-rendered count is the true one for the rendered defaults.
                 *
                 * Vanilla rather than jQuery: this block is pushed onto the layouts' page-script
                 * stack, which lands before their trailing scripts on at least one theme, and a
                 * handler that depends on `$` being defined would then be a console error rather
                 * than a missing nicety.
                 *
                 * AND THE STACK'S DIRECTIVE IS NOT NAMED IN THIS COMMENT, DELIBERATELY. Measured
                 * as NINE RISKY TESTS -- *"Test code or tested code did not close its own output
                 * buffers"* -- and no failure and no error: Blade compiles a directive wherever it
                 * appears, a JavaScript comment inside a `<script>` block included. The name
                 * written here therefore opened a SECOND push, buffering the rest of this script
                 * into a stack nothing closes. A status-code assertion cannot see it, which is why
                 * it surfaced only as PHPUnit's buffer complaint.
                 *
                 * The sentence template is read out of a `data-` attribute that Blade filled with
                 * `__()`, so the Arabic page updates in Arabic. Building the sentence in JavaScript
                 * from an English fragment is how a surface ends up half-translated.
                 */
                (function () {
                    var readouts = document.querySelectorAll('[data-ss-bundle-count]');

                    Array.prototype.forEach.call(readouts, function (readout) {
                        var form = readout.closest('form');

                        if (!form) {
                            return;
                        }

                        var inputs = form.querySelectorAll('.ss-bundle-qty');
                        var template = readout.getAttribute('data-ss-bundle-count-text') || '';

                        var update = function () {
                            var chosen = 0;

                            Array.prototype.forEach.call(inputs, function (input) {
                                if (parseInt(input.value, 10) > 0) {
                                    chosen++;
                                }
                            });

                            if (template !== '') {
                                readout.textContent = template.replace(':count', String(chosen));
                            }
                        };

                        Array.prototype.forEach.call(inputs, function (input) {
                            input.addEventListener('input', update);
                            input.addEventListener('change', update);
                        });
                    });
                })();
            </script>
        @endpush
    @endonce
@endif
