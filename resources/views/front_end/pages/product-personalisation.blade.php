{{-- `PRD-003` — THE SHOPPER'S PERSONALISATION FORM («متغيرات وخيارات وتخصيصات نصية وملفات وألوان»).

     `product_customisations` and its answer table shipped on 2026-12-05 with a merchant screen and
     NO shopper surface: measured, `App\Services\ProductCustomisations::record()` had ZERO callers
     in `app/`, so a merchant could declare that a mug takes an engraving and no shopper could ever
     type one. This is the shopper's end of it, and the directive's §9 test of a finished feature is
     what it is built against.

     `$ssPersonalisation` is computed in `HomeController::product_detail()` by
     `App\Support\Catalogue\PersonalisationOffer::forProduct()`, from the ROUTE'S OWN STORE
     (`getStore($storeSlug)`) and never from `getCurrentStore()`: that reads the default `web` guard,
     which is null for a shopper and answers for the WRONG store for a shopper who also holds a
     panel login (`CLAUDE.md` §1). It is `[]` for every product that offers no customisation field
     and for every environment whose migration has not run, so this include renders NOTHING in both
     cases and the page is byte-identical to the page before this feature existed.
     `ShopperPersonalisationFormTest` asserts that in both directions.

     ---------------------------------------------------------------------------------------------
     A REAL `<form>`, AND THE VARIANT CHOOSER IS INSIDE IT.

     The shipped add-to-cart is a `<button>` carrying `product_id` / `variant_id` / `qty` as HTML
     ATTRIBUTES, which `public/assets/js/front-theme.js` reads — a shape that cannot carry a field
     map at all — and the variant selects live in `<form class="variant_form">`, which exists only
     to be SERIALISED by that script and posts to nothing. So the selects are rendered again here,
     inside the form that posts, and `App\Support\Catalogue\VariantCombination::resolve()` turns the
     chosen terms into a variant id on the server. Without that, a shopper would choose red, type a
     name, and receive the page's DEFAULT colour with the right engraving.

     A real form is also operable by keyboard and submittable before any script has run, and the
     refusal comes back two ways: `Session::get('error')` for the one-sentence toast all four copies
     of `front_end/layouts/app.blade.php` already render, and `$errors` — the shared `ViewErrorBag` —
     for the sentence beside each field. Neither needs a layout edit.

     ---------------------------------------------------------------------------------------------
     THE PRICE IS PRINTED NOW, AND THE RULE THAT KEPT IT OFF THIS FORM IS WHY IT IS SAFE TO.

     This section used to read *"NO PRICE IS PRINTED, AND THAT IS THE RULING RATHER THAN AN
     OMISSION"*, on the grounds that not one of the nine customisation and option tables carried a
     price column and that *"a figure printed here would be a figure this view worked out, which is
     the second pricing engine `J62` forbids"*. `PRICE-003` built the column, and the second half of
     that sentence is the reason this view may now print one: every figure here is READ from the
     offer the merchant stored -- `$ssField->flatCharge()` and the `surcharge` key inside
     `optionList()` -- and NOTHING on this page adds, multiplies or compares them. The arithmetic
     lives in `App\Support\Catalogue\CustomisationSurcharge` and runs in the cart readers, which
     is the one place a line's money is decided.

     So the test of a change to this file is unchanged and is worth stating as a rule: a figure may
     be printed here only if some other file put it in a row. `currency_format_with_sym()` is called
     with the amount and the STORE, never with a `$productId` -- the third argument makes that helper
     re-read the product's own price and discard the amount it was handed, which would silently turn
     every surcharge on this page into the product's price.

     WHAT A SHOPPER IS TOLD, AND WHY THE TWO KINDS READ DIFFERENTLY. A flat per-field amount is a
     sentence about the field (*"Engraving — +5.00 per item"*), so it goes beside the field's name. An
     amount on an OPTION is a sentence about that choice (*"Gold plating (+12.00)"*), so it goes in
     the option's own accessible name rather than in a separate element -- a shopper using a screen
     reader hears the price as part of the choice they are selecting, which is the only placement
     that survives a `<select>`.

     ---------------------------------------------------------------------------------------------
     A FILE FIELD IS NOT COLLECTED HERE, STATED SO THAT THE GAP IS VISIBLE.

     `PRD-003` names file customisations; `ProductCustomisations::recordFile()` is the hook that
     stores one and `StoredPathPolicy` is what judges the path. What does not exist is the
     COLLECTOR, because an upload door on this form would take a file from an unauthenticated
     visitor — a guest may fill a basket, correctly — and that is its own decision. So
     `PersonalisationOffer` keeps file fields out of `fields`, `judge()` never refuses an add for an
     unanswered file field (which is what stops a merchant's file field making their product
     unbuyable), and nothing is rendered for one rather than promising the shopper something.

     ---------------------------------------------------------------------------------------------
     COLOURS: DESIGN-SYSTEM CONTROLS AND MAPPED UTILITIES ONLY. The measured trap, not a preference.

     The storefront loads the Tailwind RUNTIME JIT CDN, so a utility is injected after the theme
     stylesheet and wins on source order at equal specificity. Dark mode is delivered by
     `public/css/storefront-appearance.css`, which re-points a FIXED set of utilities at tokens:
     `bg-white`, `bg-gray-50/100/200`, `bg-primary`, `text-black`, `text-white`, `text-primary`,
     `text-gray-400..900`, `border-gray-100/200/300`, and nothing else. Anything outside that set
     stays LIGHT on a dark page while looking perfectly correct in every light-mode check — the
     exact shape that let 18 contrast failures survive a stylesheet that had already been fixed.

     Every CONTROL here is therefore a design-system class (`.ss-input`, `.ss-select`,
     `.ss-textarea`, `.ss-label`, `.ss-field__hint`, `.ss-field__error`), which are painted from
     `--ss-*` tokens that `:root` and `[data-ss-theme="dark"]` both define — so they re-theme by
     construction rather than by being on a list. The three theme layouts load
     `store-syria-ds.css` through `front_end.partials.appearance`; the `resources/views` fallback
     does not, and `config('theme.active')` is always set so `Theme::set()` makes that copy
     unreachable (the same measurement `front_end/layouts/app.blade.php` carries in its own note).

     RTL NEEDS NO SECOND RULE: there is no physical-direction utility below. Spacing is on the
     block axis (`mt-*`, `mb-*`) or symmetric (`gap-*`, `p-*`), and the design-system controls are
     built on logical properties. A swatch's own colour is the one thing that does not re-theme, and
     must not: it is a sample of what the shopper will receive. --}}
@php
    $ssPersonalisationOffer = $ssPersonalisation ?? [];
@endphp

@if (!empty($ssPersonalisationOffer) && !empty($ssPersonalisationOffer['fields']))
    <section class="mt-6 mb-6" data-ss-section="product-personalisation">
        <div class="bg-gray-50 border border-gray-200 rounded-md p-4 md:p-6">
            <form method="POST" action="{{ route('personalise.add', [$store->slug, $product->id]) }}">
                @csrf

                {{-- A `<fieldset>` with a `<legend>`, because the controls below are ONE question
                     with several parts: a screen reader announces the legend with each control, so
                     "Engraving, edit text" becomes "Personalise this item, engraving, edit text".
                     Without it each input is an unrelated field, which is what `P03-A-03` measured
                     on this very page's quantity stepper. --}}
                <fieldset class="border-0 p-0 m-0">
                    <legend class="text-xl font-bold text-gray-900 mb-1 p-0">
                        {{ __('Personalise this item') }}
                    </legend>

                    <p class="text-gray-700 mb-4">
                        {{ __('This shop makes this item to order. Fill in your choices below and add it to your basket.') }}
                    </p>

                    @if (!empty($ssPersonalisationOffer['variants']))
                        {{-- THE VARIANT CHOOSER, INSIDE THE POSTING FORM. The names are the same
                             `varint[<attribute>]` the shipped chooser uses, so the server-side
                             resolution reads exactly what the script would have serialised. --}}
                        @foreach ($ssPersonalisationOffer['variants'] as $ssAttributeIndex => $ssAttribute)
                            <div class="mb-4">
                                <label class="ss-label ss-label-line" for="ss-personalise-variant-{{ $product->id }}-{{ $ssAttributeIndex }}">
                                    <span>{{ $ssAttribute['name'] }}</span>
                                    <span class="ss-label__required" aria-hidden="true">*</span>
                                </label>
                                <select class="ss-select w-full"
                                        id="ss-personalise-variant-{{ $product->id }}-{{ $ssAttributeIndex }}"
                                        name="varint[{{ $ssAttribute['name'] }}]" required>
                                    <option value="">{{ __('Select an option') }}</option>
                                    @foreach ($ssAttribute['options'] as $ssTerm)
                                        <option value="{{ $ssTerm }}"
                                            @if (old('varint.' . $ssAttribute['name']) === $ssTerm) selected @endif>
                                            {{ $ssTerm }}
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                        @endforeach
                    @endif

                    @foreach ($ssPersonalisationOffer['fields'] as $ssField)
                        @php
                            /*
                             * ONE PLACE PER FIELD FOR THE FOUR THINGS EVERY CONTROL NEEDS, so the
                             * control markup below cannot drift from the label and the message
                             * that describe it. `$ssFieldError` is read from the SHARED error bag
                             * under the input's own posted name, which is why the association
                             * needs no second index to keep in step.
                             */
                            $ssFieldId = (int) $ssField->id;
                            $ssFieldKey = 'customisation.' . $ssFieldId;
                            $ssFieldError = $errors->first($ssFieldKey);
                            $ssFieldHelp = trim((string) $ssField->help_text);
                            $ssFieldDomId = 'ss-personalise-' . $product->id . '-' . $ssFieldId;
                            $ssFieldCeiling = (int) $ssField->max_length;
                            $ssFieldDescribedBy = trim(
                                ($ssFieldHelp !== '' ? $ssFieldDomId . '-hint ' : '')
                                . ($ssFieldError !== '' ? $ssFieldDomId . '-error' : '')
                            );
                            $ssFieldType = \App\Support\Catalogue\CustomisationFieldType::normalise($ssField->type);
                            $ssFieldAnswer = (string) old('customisation.' . $ssFieldId, '');

                            /*
                             * `PRICE-003`. THE FLAT PER-FIELD AMOUNT, ALREADY FORMATTED, or `''`
                             * when this field charges nothing flat. Worked out ONCE per field
                             * rather than inside each of the two places it prints -- the colour
                             * group's legend and the ordinary field's label -- because
                             * `currency_format_with_sym()` reads the store's settings on every
                             * call and a product with eight customisations would hit that eight
                             * times for one figure.
                             *
                             * `per item`, SPELLED OUT, because the amount is multiplied by the
                             * line's quantity: two of the same engraved mug are charged twice, and
                             * a shopper who reads a bare `+5.00` beside a quantity box of 2 has
                             * been told the wrong total.
                             */
                            $ssFieldFlatCharge = $ssField->hasFlatCharge()
                                ? __('+:amount per item', [
                                    'amount' => currency_format_with_sym($ssField->flatCharge(), $store->id ?? null),
                                ])
                                : '';
                        @endphp

                        @if ($ssFieldType === \App\Support\Catalogue\CustomisationFieldType::COLOUR)
                            {{-- A SWATCH LIST IS A RADIO GROUP, so one of several is chosen with
                                 the keyboard and announced as a group. `<fieldset>`/`<legend>` and
                                 not a `<label>`, because a label can only name ONE control. --}}
                            <fieldset class="border-0 p-0 m-0 mb-4">
                                <legend class="ss-label ss-label-line p-0">
                                    <span>{{ $ssField->label }}</span>
                                    @if ($ssField->isRequired())
                                        <span class="ss-label__required" aria-hidden="true">*</span>
                                    @endif
                                    @if ($ssFieldFlatCharge !== '')
                                        {{-- Inside the legend, so it is part of the group's own
                                             accessible name rather than a loose figure a screen
                                             reader meets after the radios. `text-gray-700` is in
                                             the mapped set `storefront-appearance.css` re-points
                                             for dark mode; an unmapped grey would stay light. --}}
                                        <span class="text-gray-700">{{ $ssFieldFlatCharge }}</span>
                                    @endif
                                </legend>
                                @if ($ssFieldHelp !== '')
                                    <p class="ss-field__hint mb-2" id="{{ $ssFieldDomId }}-hint">{{ $ssFieldHelp }}</p>
                                @endif
                                <div class="flex flex-wrap gap-3">
                                    @foreach ($ssField->optionList() as $ssSwatchIndex => $ssSwatch)
                                        <label class="flex items-center gap-2 text-gray-900"
                                               for="{{ $ssFieldDomId }}-{{ $ssSwatchIndex }}">
                                            <input type="radio"
                                                   id="{{ $ssFieldDomId }}-{{ $ssSwatchIndex }}"
                                                   name="customisation[{{ $ssFieldId }}]"
                                                   value="{{ $ssSwatch['value'] }}"
                                                   @if ($ssFieldAnswer === $ssSwatch['value']) checked @endif
                                                   @if ($ssFieldDescribedBy !== '') aria-describedby="{{ $ssFieldDescribedBy }}" @endif>
                                            {{-- The swatch is DECORATION: the accessible name is
                                                 the label text beside it, never the colour, because
                                                 a colour is not a name and 1.5% of men cannot read
                                                 one. `aria-hidden` keeps it out of the name. --}}
                                            <span class="inline-block w-5 h-5 rounded-full border border-gray-300"
                                                  style="background-color: {{ $ssSwatch['value'] }}"
                                                  aria-hidden="true"></span>
                                            <span>{{ $ssSwatch['label'] }}{{ \App\Support\Catalogue\CustomisationSurcharge::isCharged((string) ($ssSwatch['surcharge'] ?? '0')) ? ' ' . __('(+:amount)', ['amount' => currency_format_with_sym($ssSwatch['surcharge'], $store->id ?? null)]) : '' }}</span>
                                        </label>
                                    @endforeach
                                </div>
                                @if ($ssFieldError !== '')
                                    <p class="ss-field__error mt-1" id="{{ $ssFieldDomId }}-error" role="alert">{{ $ssFieldError }}</p>
                                @endif
                            </fieldset>
                        @else
                            <div class="mb-4">
                                <label class="ss-label ss-label-line" for="{{ $ssFieldDomId }}">
                                    <span>{{ $ssField->label }}</span>
                                    @if ($ssField->isRequired())
                                        <span class="ss-label__required" aria-hidden="true">*</span>
                                    @endif
                                    @if ($ssFieldFlatCharge !== '')
                                        <span class="text-gray-700">{{ $ssFieldFlatCharge }}</span>
                                    @endif
                                </label>
                                @if ($ssFieldHelp !== '')
                                    <p class="ss-field__hint mb-2" id="{{ $ssFieldDomId }}-hint">{{ $ssFieldHelp }}</p>
                                @endif

                                @if ($ssFieldType === \App\Support\Catalogue\CustomisationFieldType::SELECT)
                                    <select class="ss-select w-full"
                                            id="{{ $ssFieldDomId }}"
                                            name="customisation[{{ $ssFieldId }}]"
                                            @if ($ssField->isRequired()) required @endif
                                            @if ($ssFieldError !== '') aria-invalid="true" @endif
                                            @if ($ssFieldDescribedBy !== '') aria-describedby="{{ $ssFieldDescribedBy }}" @endif>
                                        <option value="">{{ __('Select an option') }}</option>
                                        @foreach ($ssField->optionList() as $ssOption)
                                            <option value="{{ $ssOption['value'] }}"
                                                @if ($ssFieldAnswer === $ssOption['value']) selected @endif>
                                                {{-- The price joins the option's TEXT, which is its
                                                     accessible name: an `<option>` takes no child
                                                     element, so there is nowhere else for it to
                                                     go, and a figure in a `title` or a `data-`
                                                     attribute is read by nothing. --}}
                                                {{ $ssOption['label'] }}{{ \App\Support\Catalogue\CustomisationSurcharge::isCharged((string) ($ssOption['surcharge'] ?? '0')) ? ' ' . __('(+:amount)', ['amount' => currency_format_with_sym($ssOption['surcharge'], $store->id ?? null)]) : '' }}
                                            </option>
                                        @endforeach
                                    </select>
                                @elseif ($ssFieldType === \App\Support\Catalogue\CustomisationFieldType::TEXTAREA)
                                    <textarea class="ss-textarea w-full" rows="3"
                                              id="{{ $ssFieldDomId }}"
                                              name="customisation[{{ $ssFieldId }}]"
                                              @if ($ssFieldCeiling > 0) maxlength="{{ $ssFieldCeiling }}" @endif
                                              @if ($ssField->isRequired()) required @endif
                                              @if ($ssFieldError !== '') aria-invalid="true" @endif
                                              @if ($ssFieldDescribedBy !== '') aria-describedby="{{ $ssFieldDescribedBy }}" @endif>{{ $ssFieldAnswer }}</textarea>
                                @else
                                    <input type="text" class="ss-input w-full"
                                           id="{{ $ssFieldDomId }}"
                                           name="customisation[{{ $ssFieldId }}]"
                                           value="{{ $ssFieldAnswer }}"
                                           @if ($ssFieldCeiling > 0) maxlength="{{ $ssFieldCeiling }}" @endif
                                           @if ($ssField->isRequired()) required @endif
                                           @if ($ssFieldError !== '') aria-invalid="true" @endif
                                           @if ($ssFieldDescribedBy !== '') aria-describedby="{{ $ssFieldDescribedBy }}" @endif>
                                @endif

                                @if ($ssFieldCeiling > 0)
                                    <p class="ss-field__hint mt-1">{{ __('Up to :count characters.', ['count' => $ssFieldCeiling]) }}</p>
                                @endif
                                @if ($ssFieldError !== '')
                                    <p class="ss-field__error mt-1" id="{{ $ssFieldDomId }}-error" role="alert">{{ $ssFieldError }}</p>
                                @endif
                            </div>
                        @endif
                    @endforeach

                    {{-- THE QUANTITY IS THIS FORM'S OWN, and it is `qty` because that is the key
                         `CartController::product_cartlist()` reads — which refuses `0`, `-1`, `2.5`
                         and `'abc'` with its own sentence (`P01-SEC-14` F1, a non-integer that
                         reached `carts.qty`). The page's existing stepper posts nothing: it is read
                         by the script off `.quantity`. --}}
                    <div class="mb-4">
                        <label class="ss-label ss-label-line" for="ss-personalise-qty-{{ $product->id }}">
                            <span>{{ __('quantity:') }}</span>
                            <span class="ss-label__required" aria-hidden="true">*</span>
                        </label>
                        <input type="number" class="ss-input w-24"
                               id="ss-personalise-qty-{{ $product->id }}"
                               name="qty" min="1" step="1" required
                               value="{{ (int) old('qty', 1) < 1 ? 1 : (int) old('qty', 1) }}">
                    </div>

                    <button type="submit" class="btn-primary w-full max-w-sm mt-2">
                        <i class="fa-solid fa-cart-shopping" aria-hidden="true"></i>
                        {{ __('Add to basket') }}
                    </button>
                </fieldset>
            </form>
        </div>
    </section>
@endif
