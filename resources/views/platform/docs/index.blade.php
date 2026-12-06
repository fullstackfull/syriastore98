@extends('platform.layout')

@section('title', __('Documentation'))
@section('meta_description', __('How to use Store Syria: opening a shop, themes, products, orders and your account.'))

@section('content')

    <section class="ss-ps-hero">
        <div class="ss-ps-wrap">
            <div class="ss-ps-hero__inner">
                <span class="ss-ps-eyebrow">{{ __('Documentation') }}</span>
                <h1 class="ss-ps-hero__title">{{ __('How to use Store Syria') }}</h1>
                <p class="ss-ps-lede">{{ __('Written for merchants, not for developers. Start at the beginning or search for what you are stuck on.') }}</p>
                @include('platform.docs._search-form', ['query' => ''])
            </div>
        </div>
    </section>

    {{-- `SUPPORT-001` gap (c). THE WALKTHROUGHS, BROWSABLE.

         BEFORE THE CATEGORY GRID, because a reader who prefers watching to reading is looking for
         exactly this and should not have to scan fifteen category cards first. After the hero, so
         the page still says what it is.

         RENDERS NOTHING WHEN NOTHING IS DECLARED, and that is deliberate rather than defensive: an
         empty "Video walkthroughs" heading advertises a feature by showing none of it, which is
         worse than not mentioning it. `$videos` is `[]` on a corpus with no declarations.

         `$videos ?? []` because the editorial and search views do not pass it and a shared partial
         is not worth one variable. --}}
    @if (count($videos ?? []) > 0)
        <section class="ss-ps-section ss-ps-section--plain" aria-labelledby="ss-docs-walkthroughs">
            <div class="ss-ps-wrap">
                <h2 class="ss-ps-h2" id="ss-docs-walkthroughs">{{ __('Walkthroughs') }}</h2>
                <p class="ss-ps-lede">{{ __('Filmed where a recording exists and written where it does not. Each one belongs to an article, and the steps are on the same page.') }}</p>

                <div class="ss-ps-grid ss-ps-grid--2">
                    @foreach ($videos as $entry)
                        <section class="ss-ps-card">
                            <p class="ss-ps-tag">{{ $entry['video']['title'] }}</p>
                            <h3 class="ss-ps-h3">
                                <a class="ss-ps-link-plain"
                                   href="{{ route('platform.docs.article', [$entry['category'], $entry['slug']]) }}">{{ $entry['title'] }}</a>
                            </h3>
                            @if (($entry['video']['summary'] ?? '') !== '')
                                <p class="ss-ps-body">{{ $entry['video']['summary'] }}</p>
                            @endif
                            {{-- `<bdi>` for the same reason as the card partial: a clock value is
                                 neutral characters the bidi algorithm may reorder inside an Arabic
                                 line, and the ISO attribute is the only part a parser accepts. --}}
                            @if (($entry['video']['duration'] ?? '') !== '')
                                <p class="ss-ps-help">
                                    {{ __('Length') }}:
                                    <time datetime="{{ \App\Support\Docs\DocumentationVideo::isoDuration($entry['video']) }}"><bdi>{{ $entry['video']['duration'] }}</bdi></time>
                                </p>
                            @endif
                        </section>
                    @endforeach
                </div>
            </div>
        </section>
    @endif

    <section class="ss-ps-section ss-ps-section--plain">
        <div class="ss-ps-wrap">
            @if (count($categories) === 0)
                <p class="ss-ps-note">{{ __('No documentation has been published yet.') }}</p>
            @else
                <div class="ss-ps-grid ss-ps-grid--2">
                    @foreach ($categories as $cat)
                        <section class="ss-ps-card">
                            <h2 class="ss-ps-h3">
                                <a class="ss-ps-link-plain" href="{{ route('platform.docs.category', $cat['slug']) }}">{{ $cat['title'] }}</a>
                            </h2>
                            @if ($cat['summary'] !== '')
                                <p class="ss-ps-body">{{ $cat['summary'] }}</p>
                            @endif
                            <ul class="ss-ps-doclist">
                                @foreach ($cat['articles'] as $entry)
                                    <li>
                                        <a href="{{ route('platform.docs.article', [$cat['slug'], $entry['slug']]) }}">{{ $entry['title'] }}</a>

                                        {{-- SUPPORT-001's video limb. The same badge as the category
                                             listing's and the help screen's, so one word means one
                                             thing wherever a merchant meets it. --}}
                                        @if (\App\Support\Docs\DocumentationVideo::isPresent($entry['video'] ?? []))
                                            <span class="ss-ps-tag">{{ __('Walkthrough') }}</span>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        </section>
                    @endforeach
                </div>
            @endif
        </div>
    </section>

@endsection
