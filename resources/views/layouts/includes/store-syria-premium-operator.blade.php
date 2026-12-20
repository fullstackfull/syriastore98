{{--
    Store Syria — the premium operator composition layer, one line a screen opts in with:

        @section('content')
            @include('layouts.includes.store-syria-ds')
            @include('layouts.includes.store-syria-premium-operator')

    IT COMES AFTER THE DESIGN SYSTEM AND THAT IS LOAD-BEARING. `store-syria-premium-operator.css`
    is additive — it trims a rule off the last `.ss-stat` of a band and seats a table under its
    caption — so at equal specificity source order decides. Included before the design system it
    would be overridden by the file it is meant to extend.

    IT IS A SEPARATE FILE FROM `store-syria-ds.css` BY DESIGN, not for want of a home: that sheet is
    shared by every merchant surface and by three lanes at once, and this layer belongs to the
    operator's register screens alone. Deleting this partial and its stylesheet removes the layer
    and touches no merchant screen — which is the test of whether a second file was the right call.

    `DesignSystemAssets::version()` reads the file, so the cache key changes when and only when the
    bytes do. A hand-bumped literal is a promise every future author has to remember, and the two
    call sites of the DS pair had already disagreed once (see that class's own docblock).
--}}
<link rel="stylesheet"
      href="{{ asset('css/store-syria-premium-operator.css') }}?v={{ \App\Support\DesignSystemAssets::version('css/store-syria-premium-operator.css') }}">
