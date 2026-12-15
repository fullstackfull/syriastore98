@extends('layouts.app')

@section('page-title')
    {{ __("What's new in Store Syria") }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">{{ __("What's new in Store Syria") }}</li>
@endsection

@section('content')
    @include('layouts.includes.store-syria-ds')

    {{--
        PHASE 06 CTRL-003 / OWNER RULING J46 -- THE MERCHANT-READABLE RELEASE NOTES.

        > J46 -- Preserve an operator audit-oriented change record and provide a separate
        > merchant-readable release-notes surface where required by the original plan.

        THIS IS THAT SURFACE, and it is the SECOND of J46's two. The first is
        `platform/feature-control`'s and `platform/maintenance`'s change-log card, which reads
        `platform_control_changes` -- the operator's audit record, which no merchant ever sees a row
        of. Confusing the two is the only way to get this feature wrong, so the division is written
        at the top of App\Support\Control\ReleaseNotes as well.

        NOT THE SAME SCREEN AS `merchant-announcements`. An announcement says what is HAPPENING to
        the platform: a window, a severity, and since J45 possibly an audience. A release note says
        what the PRODUCT now does: platform-wide, dated by release, no severity and no audience.

        `@extends` + `@section`, NEVER the `<x-*-layout>` slot shape. `layouts/app.blade.php` is the
        vendored WorkDo layout and contains zero `$slot` references, so a view written in the
        component shape renders perfect chrome, HTTP 200 and an EMPTY content area -- measured, in
        all four language/theme combinations. tests/Unit/Ui/SlotLayoutViewsRenderTest fails on it.

        NOT TAILWIND: `.ss-` classes plus the vendored Bootstrap 5 layout utilities. `@vite` appears
        in zero views here and there is no `public/build`, so a utility class would not paint.

        THE WORDS ARE THE OPERATOR'S, SO THEY ARE NOT `__()`. Everything this view says ITSELF is
        `__()` and declared in both language files; the title, the body and the version label come
        out of the table in the reader's own language, with the other language as a fallback. All
        three are printed through Blade `{{ }}`: the operator's write route drops `xss`
        deliberately, so this escaping is the control and not a convenience, and
        ReleaseNotesSurfaceTest drives a hostile title through the real route to this screen.

        `nl2br` IS NOT USED, for the reason CTRL-003's banner records: it emits a `<br>` that Blade
        would escape, and emitting it raw would mean printing operator text through unescaped
        output. `white-space: pre-line` on `.ss-announcement__body` -- the class this screen reuses
        rather than declaring a second one -- gives the same result from CSS, with no markup
        involved at all.

        THE DATE RENDERS THROUGH `TimelineMoment`, WHICH ASKS FOR `ar_SY` AND NOT `ar`. GAP-108
        records what the alternative cost: the documentation centre printed a raw ISO string in both
        languages, justified by a view comment claiming this application ships no Arabic calendar
        data -- measurably false, three directories away. A Syrian reader gets
        `3 كانون الأول 2026`, not `3 ديسمبر 2026`.

        `<time datetime>` STAYS ISO -- the only part a machine reads -- and `<bdi>` wraps the
        visible text rather than forcing `dir="ltr"`. GAP-108 again: forcing an LTR base is right
        for a run of bidi-neutral ISO digits and WRONG for Arabic words beside numerals.

        NO DIRECTION IS PINNED: no `ml-`/`mr-`/`ps-`/`pe-`, no `text-left`, no `dir` attribute. The
        layout already forces `dir="rtl"` for an Arabic principal and this mirrors with it. `mb-*`
        is block direction and is safe.

        A VERSION LABEL IS OPTIONAL AND ITS ABSENCE IS NOT AN ERROR. GAP-108 measured that nothing
        in this repository carries a version to populate one from -- `composer.json` and
        `config/app.php` both have none -- so most notes will have none, and a badge is only
        rendered when the operator typed one.
    --}}

    <div class="row">
        <div class="col-12">
            <x-ss.card>
                <h2 class="h5 mb-1">{{ __("What's new in Store Syria") }}</h2>

                <p class="ss-muted mb-2">
                    {{ __('Changes to the product, newest release first. Everything here applies to the whole platform; nothing on this page depends on your plan or your store.') }}
                </p>

                {{-- OWNER RULING J47's SCREEN, ENTERED FROM HERE, AND THE SENTENCE IS THE REASON.

                     A release note is platform-wide by design (see App\Support\Control\ReleaseNotes
                     on J47), so a merchant reading about a feature they cannot find needs to be
                     told where to look -- and the answer is their own account, not this page. That
                     is also what makes `my-features` REACHABLE from outside its own feature, which
                     DeliveredScreenReachabilityTest requires: the gates once reported
                     `merchant.announcements` as a delivered screen that NO FILE in the application
                     named, with handler, view, service and tests all passing.

                     TWO COMPLETE `__()` KEYS AND AN ANCHOR BETWEEN THEM, not one key with markup
                     interpolated into it: Blade's `{{ }}` escapes a tag passed through a
                     placeholder, so the merchant would read it, and raw output is the one thing
                     these screens must not do. --}}
                <p class="ss-muted mb-0">
                    {{ __('Not seeing a feature described here?') }}
                    <a class="ss-link" href="{{ route('merchant.features') }}">{{ __('Features on your account') }}</a>
                </p>
            </x-ss.card>
        </div>
    </div>

    @if ($notes === [])
        <div class="row mt-4">
            <div class="col-12">
                {{-- `rocket` AND NOT `speakerphone`: the speakerphone is the ANNOUNCEMENT surface
                     one route away, and the two screens should not look like one feature.

                     CHECKED AGAINST `public/assets/fonts/tabler-icons.min.css`, AND THE FIRST
                     CHOICE FAILED THAT CHECK -- `.ti-sparkles` is NOT in the shipped font and
                     would have rendered an empty box behind an `aria-hidden` wrapper, so nothing
                     on the page and no test would have said so. `.ti-rocket` is present. The
                     announcement screen's own comment records the same trap with `.ti-campaign`,
                     which is how this one came to be verified rather than assumed. --}}
                <x-ss.empty icon="rocket"
                            :title="__('No release notes yet')"
                            :body="__('When Store Syria publishes a change to the product, it will appear here.')" />
            </div>
        </div>
    @else
        <ul class="ss-release-note-list list-unstyled mt-4 mb-0">
            @foreach ($notes as $note)
                <li class="mb-3">
                    <x-ss.card>
                        <h3 class="h6 mb-2">
                            @if ($note['version_label'] !== '')
                                <x-ss.status-badge tone="info" :label="$note['version_label']" />
                            @endif

                            {{ $note['title'] }}
                        </h3>

                        @if ($note['released_at'] !== null)
                            <p class="ss-field__hint mb-2">
                                <time datetime="{{ $note['released_at']->toDateString() }}">
                                    <bdi>{{ \App\Support\TimelineMoment::formatDate($note['released_at']) }}</bdi>
                                </time>
                            </p>
                        @endif

                        @if ($note['body'] !== '')
                            <p class="ss-announcement__body mb-0">{{ $note['body'] }}</p>
                        @endif
                    </x-ss.card>
                </li>
            @endforeach
        </ul>
    @endif
    <!-- ss-release-note-list-end -->
@endsection
