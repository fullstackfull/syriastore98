@extends('layouts.app')

@section('page-title')
    {{ __('Announcements from Store Syria') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Announcements from Store Syria') }}</li>
@endsection

@section('content')
    @include('layouts.includes.store-syria-ds')

    {{--
        PHASE 06 SUPPORT-002 -- THE MERCHANT'S DURABLE LIST OF WHAT THE PLATFORM ANNOUNCED.

        WHY THIS EXISTS BESIDE CTRL-003's BANNER. The banner shows what is live, on the page you
        happen to be on, while the window is open. A merchant who was not signed in on Thursday
        night has no other way to learn what the platform said about Thursday night. So this list
        carries the ENDED announcements too -- flagged, never silently mixed in with the live ones --
        and never a draft and never a window that has not opened.

        THE WORDS ARE THE OPERATOR'S, SO THEY ARE NOT `__()`. Everything this view says ITSELF is
        `__()` and declared in both language files; the title and body come out of the table in the
        reader's own language with the other language as a fallback. Both are printed through Blade
        `{{ }}`: CTRL-003's write route drops `xss` deliberately, so this escaping is the control
        and not a convenience.

        `nl2br` IS NOT USED, for the reason CTRL-003's banner records: it emits a `<br>` that Blade
        would escape, and emitting it raw would mean printing operator text through `{!! !!}`.
        `white-space: pre-line` on `.ss-announcement__body` gives the same result from CSS, where no
        markup is involved at all.

        NO DIRECTION IS PINNED HERE: no `ml-`/`mr-`/`ps-`/`pe-`, no `text-left`, no `dir`. The layout
        already forces `dir="rtl"` for an Arabic principal and this mirrors with it. `mb-*` is block
        direction and is safe.

        COLOUR CARRIES NOTHING ALONE. The severity and the live/ended state are both
        `x-ss.status-badge`, whose own contract is that the dot is not decoration (WCAG 1.4.1) -- the
        badge carries its TEXT, so the urgent and the quiet announcement differ by a word as well as
        by a hue, and so does last night's from tonight's.
    --}}

    @php
        $severityLabels = [
            'notice' => __('Notice'),
            'urgent' => __('Urgent'),
        ];

        $severityTones = ['notice' => 'info', 'urgent' => 'warning'];
    @endphp

    <div class="row">
        <div class="col-12">
            <x-ss.card>
                <h2 class="h5 mb-1">{{ __('Announcements from Store Syria') }}</h2>

                <p class="ss-muted mb-2">
                    {{ __('Maintenance windows and platform notices, newest first. Announcements that have ended are kept here so you can read what happened while you were away.') }}
                </p>

                {{-- OWNER RULING J46's SECOND SURFACE, ENTERED FROM HERE.

                     The two screens answer different questions -- this one is what is HAPPENING to
                     the platform, that one is what the PRODUCT now does -- and a merchant looking
                     for one will reasonably look here for the other, so the link is a sentence
                     rather than a nav item. It is also what makes that screen REACHABLE from
                     outside its own feature, which `DeliveredScreenReachabilityTest` requires:
                     the gates once reported `merchant.announcements` itself as a delivered screen
                     that NO FILE IN THE APPLICATION NAMED, with handler, view, service and tests
                     all passing and the uri the only way in. --}}
                <p class="ss-muted mb-0">
                    {{-- TWO COMPLETE KEYS AND AN ANCHOR BETWEEN THEM, not one key with markup
                         interpolated into it. The first draft passed an `<a>` through a `:link`
                         placeholder, which Blade's `{{ }}` escapes -- so the merchant would have
                         read the tag. The alternative, raw output, is the one thing these screens
                         must not do. Each sentence here is its own single `__()` literal, which is
                         also what CLAUDE.md requires: a key split across concatenation "is
                         satisfied by the English fallback while the real key stays untranslated and
                         the Arabic merchant reads English". --}}
                    {{ __('Looking for what changed in the product?') }}
                    <a class="ss-link" href="{{ route('merchant.release_notes') }}">{{ __("What's new in Store Syria") }}</a>
                </p>
            </x-ss.card>
        </div>
    </div>

    @if ($announcements === [])
        <div class="row mt-4">
            <div class="col-12">
                {{-- `speakerphone` AND NOT `bell`: the bell is the NOTIFICATION surface, which
                     carries a tenant's own rows about its own orders. An announcement is the
                     platform talking to every tenant, and the two screens should not look like one
                     feature. Both glyphs were checked against `public/assets/fonts/tabler-icons.min.css`
                     -- `.ti-campaign` does NOT exist in the shipped font and would have rendered an
                     empty box. --}}
                <x-ss.empty icon="speakerphone"
                            :title="__('No announcements yet')"
                            :body="__('When Store Syria announces maintenance or a platform change, it will appear here.')" />
            </div>
        </div>
    @else
        <ul class="ss-announcement-list list-unstyled mt-4 mb-0">
            @foreach ($announcements as $announcement)
                <li class="mb-3">
                    <x-ss.card>
                        <h3 class="h6 mb-2">
                            <x-ss.status-badge :tone="$severityTones[$announcement['severity']] ?? 'info'"
                                               :label="$severityLabels[$announcement['severity']] ?? $announcement['severity']" />

                            {{-- THE LIVE/ENDED BADGE IS THE ONE THING THIS SCREEN ADDS OVER THE
                                 BANNER, so it carries a word rather than a tone alone. --}}
                            @if ($announcement['is_live'])
                                <x-ss.status-badge tone="success" :label="__('Happening now')" />
                            @else
                                <x-ss.status-badge tone="neutral" :label="__('Ended')" />
                            @endif

                            {{ $announcement['title'] }}
                        </h3>

                        @if ($announcement['body'] !== '')
                            <p class="ss-announcement__body mb-2">{{ $announcement['body'] }}</p>
                        @endif

                        @if ($announcement['starts_at'] !== null || $announcement['ends_at'] !== null)
                            <p class="ss-field__hint mb-0">
                                @if ($announcement['starts_at'] !== null && $announcement['ends_at'] !== null)
                                    {{ __('From :from until :until.', [
                                        'from' => $announcement['starts_at'],
                                        'until' => $announcement['ends_at'],
                                    ]) }}
                                @elseif ($announcement['ends_at'] !== null)
                                    {{ __('Until :until.', ['until' => $announcement['ends_at']]) }}
                                @else
                                    {{ __('From :from.', ['from' => $announcement['starts_at']]) }}
                                @endif
                            </p>
                        @endif
                    </x-ss.card>
                </li>
            @endforeach
        </ul>
    @endif
    <!-- ss-announcement-list-end -->
@endsection
