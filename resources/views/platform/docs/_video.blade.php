{{--
    `SUPPORT-001` gap (c) — THE WALKTHROUGH CARD. One article's declared video reference.

    A DECLARED REFERENCE AND NEVER AN EMBED, and the three reasons are in
    `App\Support\Docs\DocumentationVideo`'s docblock. The one that governs this file: a `<video>` or
    an `<iframe>` whose asset is missing, blocked by a corporate network, or served from a host that
    has gone away paints a black rectangle with a crossed-out play button, and it does so on the one
    page a merchant opened BECAUSE something was already confusing them. There is nothing here that
    can break -- with no asset the card is prose, and with one it is a link.

    NO NEW CSS AND NO NEW CLASS, deliberately. `ss-ps-card`, `ss-ps-h3`, `ss-ps-body`, `ss-ps-tag`
    and `ss-ps-help` are the platform stylesheet's own, every one of them already validated in light
    and dark by the platform-site work, and every one written in logical properties so it mirrors
    under RTL without a second rule. A new colour here would be a new contrast question for no gain,
    which is the same call `article.blade.php`'s audience badge records making.

    THE ABSENT LINE IS A STATEMENT, NOT A PROMISE. It says the walkthrough is written rather than
    filmed and that the steps below are complete. No "coming soon", no date, nothing that commits
    the platform to producing an asset nobody has decided to produce -- a merchant who reads a
    promise on five help pages has been told they are owed five videos.

    `role="group"` WITH `aria-labelledby`, NOT A `<section>` WITH A HEADING ALONE. The card sits
    between the article's lede and its body, so promoting it to a document section would put a
    second heading level into the article outline before the article has started. A labelled group
    is announced by name, is skippable, and leaves the outline alone.
--}}
@php
    $ssVideo = $video ?? [];
    $ssHasAsset = \App\Support\Docs\DocumentationVideo::hasAsset($ssVideo);
    $ssIso = \App\Support\Docs\DocumentationVideo::isoDuration($ssVideo);
    $ssVideoId = 'ss-docs-video-' . ($articleId ?? 'article');
@endphp

@if (($ssVideo['declared'] ?? false) === true)
    <div class="ss-ps-card" role="group" aria-labelledby="{{ $ssVideoId }}">

        {{-- NAMED FOR WHAT IT IS, NOT FOR WHAT IT WILL BE. "Video walkthrough" on a card with
             nothing to watch is the misleading half of shipping this limb before an asset exists,
             and it is the half that costs a merchant's trust. The reasoning is in
             `DocumentationVideo`'s docblock. --}}
        <p class="ss-ps-tag">{{ $ssHasAsset ? __('Video walkthrough') : __('Walkthrough') }}</p>

        <h2 class="ss-ps-h3" id="{{ $ssVideoId }}">{{ $ssVideo['title'] }}</h2>

        @if (($ssVideo['summary'] ?? '') !== '')
            <p class="ss-ps-body">{{ $ssVideo['summary'] }}</p>
        @endif

        {{-- THE MACHINE VALUE AND THE HUMAN ONE ARE DIFFERENT STRINGS, the same split
             `article.blade.php` makes for `updated`: `datetime` carries the ISO-8601 duration,
             which is the only part a parser accepts, and the visible text is what a reader reads.

             `<bdi>` AND NOT `dir="ltr"`. `4:20` is a run of neutral characters the bidi algorithm
             is otherwise free to reorder inside an Arabic sentence; `<bdi>` isolates it from the
             label beside it and resolves its direction from its own content, which is correct for
             both languages rather than correct for one. Forcing LTR is what `article.blade.php`
             had to stop doing once its dates became Arabic words.

             GUARDED ON EMPTY, because `DocumentationVideo` empties a mistyped duration and keeps
             the card -- a reader came for the help. An unguarded render would emit an empty
             `datetime`, which no parser accepts. --}}
        @if (($ssVideo['duration'] ?? '') !== '' && $ssIso !== '')
            <p class="ss-ps-help">
                {{ __('Length') }}:
                <time datetime="{{ $ssIso }}"><bdi>{{ $ssVideo['duration'] }}</bdi></time>
            </p>
        @endif

        @if ($ssHasAsset)
            {{-- A LINK, NOT A PLAYER. `rel="noopener noreferrer"` because the target is a third
                 party: `noopener` denies it a handle on this window, `noreferrer` stops it being
                 told which help page the merchant was reading.

                 THE ACCESSIBLE NAME CARRIES THE TITLE. "Watch the video" repeated down a listing
                 is nine links with one name; a screen-reader user tabbing through them learns
                 nothing. The visible text stays short and the visually-hidden half names the
                 walkthrough, which is the same pattern as the reorder screen's move controls. --}}
            <p class="ss-ps-after">
                <a class="ss-ps-link-plain" href="{{ $ssVideo['url'] }}"
                   target="_blank" rel="noopener noreferrer">
                    {{ __('Watch the walkthrough') }}
                    <span class="ss-visually-hidden">{{ $ssVideo['title'] }}</span>
                </a>
            </p>
        @else
            <p class="ss-ps-help">{{ __('This walkthrough is written rather than filmed. Every step is on this page.') }}</p>
        @endif

    </div>
@endif
