{{--
    The premium-merchant composition sheet — the one line a screen needs to opt in:

        @push('css')
            @include('layouts.includes.store-syria-premium')
        @endpush

    It sits beside `store-syria-ds.blade.php` and `datatable-css.blade.php` and is pulled in the
    same way, but it is NOT a second design system. `store-syria-ds.css` is already loaded by
    `layouts/app.blade.php` for every admin page; `@stack('css')` renders AFTER that link, so this
    sheet lands later in the cascade and can refine a design-system composition without raising its
    specificity or touching the shared file.

    WHY IT IS PUSHED PER SCREEN RATHER THAN ADDED TO THE LAYOUT. `store-syria-ds.css` paints every
    admin page across all 70 vendored WorkDo modules; a rule added there is a change to all of them.
    The compositions in this sheet belong to four merchant surfaces, so they reach four merchant
    surfaces. That is also what keeps parallel workstreams out of each other's way — nothing here
    edits a file another lane is editing.

    The cache key is read from the file, not typed, by the same `DesignSystemAssets` helper the
    design-system include uses, and for the reason recorded there: a hand-bumped literal is a
    promise every future author has to remember, and this project has already measured two call
    sites disagreeing about one.
--}}
<link rel="stylesheet"
      href="{{ asset('css/store-syria-premium-merchant.css') }}?v={{ \App\Support\DesignSystemAssets::version('css/store-syria-premium-merchant.css') }}">
