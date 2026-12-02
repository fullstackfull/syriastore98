@extends('layouts.app')

@section('page-title')
    {{ __('Features on your account') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Features on your account') }}</li>
@endsection

@section('content')
    @include('layouts.includes.store-syria-ds')

    {{--
        PHASE 06 CTRL-001 / OWNER RULING J47 -- WHAT THIS ACCOUNT HAS, AND NOTHING ABOUT WHY.

        > J47 -- Keep internal pilot membership details private unless explicitly intended for
        > merchant disclosure. Merchants should receive accurate explanations of their available
        > features without exposing internal operational targeting.

        EVERYTHING THIS SCREEN MAY SAY IS ALREADY DECIDED BEFORE IT GETS HERE, and that is the
        design rather than an accident of layering. App\Support\Control\MerchantFeatureExplanations
        hands over a name, a description and ONE OF TWO sentences; there is no bucket, no
        percentage, no axis, no group and no target row in the array, so there is nothing here for a
        later edit to print by mistake. Its docblock carries the reasoning, including why the four
        internal reasons a feature can be unavailable deliberately share one sentence.

        THE WORDS A MERCHANT READS ABOUT A FEATURE ARE THE OPERATOR'S MERCHANT-FACING COPY, NOT THE
        OPERATOR'S OWN LABEL. A flag named "early-access checkout for ring 7" internally appears
        here only if somebody wrote merchant-facing words for it, and then only those words. That
        is J47's "unless explicitly intended for merchant disclosure" as a column rather than as a
        convention.

        `@extends` + `@section`, NEVER the `<x-*-layout>` slot shape: layouts/app.blade.php is the
        vendored WorkDo layout and contains zero `$slot` references, so a view in the component
        shape renders perfect chrome, HTTP 200 and an EMPTY content area.
        tests/Unit/Ui/SlotLayoutViewsRenderTest fails on that shape.

        NOT TAILWIND: `.ss-` classes plus the vendored Bootstrap 5 layout utilities.

        AVAILABILITY IS A WORD AND NOT A COLOUR ALONE. `x-ss.status-badge`'s own contract is that
        the dot is not decoration (WCAG 1.4.1) -- the badge carries its TEXT, so the available and
        the unavailable row differ by a word as well as by a hue. The sentence is printed as well
        as the badge, because a badge is a label and the sentence is the explanation J47 asks for.

        ONE EMPTY STATE FOR THREE SITUATIONS, DELIBERATELY. Nothing disclosed, nothing governed for
        this store, or no store resolved -- two of those three are internal facts, so the screen
        does not try to tell the merchant which. The controller's docblock says so too.

        NO DIRECTION IS PINNED: no `ml-`/`mr-`/`ps-`/`pe-`, no `text-left`, no `dir`. The layout
        forces `dir="rtl"` for an Arabic principal and this mirrors with it.
    --}}

    <div class="row">
        <div class="col-12">
            <x-ss.card>
                <h2 class="h5 mb-1">{{ __('Features on your account') }}</h2>

                <p class="ss-muted mb-0">
                    {{ __('What is switched on for this store. Store Syria releases some features gradually, so a feature may arrive on your account later than on somebody else\'s.') }}
                </p>
            </x-ss.card>
        </div>
    </div>

    @if ($features === [])
        <div class="row mt-4">
            <div class="col-12">
                {{-- `toggle-right` AND NOT `settings`: this screen is about what is switched on,
                     and the gear is the settings surface elsewhere in the panel. Checked against
                     `public/assets/fonts/tabler-icons.min.css` -- a glyph that is not in the
                     shipped font renders an empty box behind an `aria-hidden` wrapper, so nothing
                     on the page and no test would say so. --}}
                <x-ss.empty icon="toggle-right"
                            :title="__('Nothing to show here yet')"
                            :body="__('When Store Syria has something to tell you about a feature on your account, it will appear here.')" />
            </div>
        </div>
    @else
        <ul class="ss-feature-list list-unstyled mt-4 mb-0">
            @foreach ($features as $feature)
                <li class="mb-3">
                    <x-ss.card>
                        <h3 class="h6 mb-2">
                            @if ($feature['available'])
                                <x-ss.status-badge tone="success" :label="__('On')" />
                            @else
                                <x-ss.status-badge tone="neutral" :label="__('Off')" />
                            @endif

                            {{ $feature['name'] }}
                        </h3>

                        @if ($feature['description'] !== '')
                            <p class="ss-announcement__body mb-2">{{ $feature['description'] }}</p>
                        @endif

                        {{-- THE SENTENCE, chosen from exactly two by the resolver. Printed through
                             `__()` on the key it returns so the Arabic reader gets Arabic, and
                             through `sentenceFor()` rather than by indexing the array here: `__()`
                             returns its own argument when nothing is declared, so a typo'd outcome
                             would print the raw identifier `not_available` to a merchant in both
                             languages. --}}
                        <p class="ss-field__hint mb-0">
                            {{ __(\App\Support\Control\MerchantFeatureExplanations::sentenceFor($feature['explanation'])) }}
                        </p>
                    </x-ss.card>
                </li>
            @endforeach
        </ul>
    @endif
    <!-- ss-feature-list-end -->
@endsection
