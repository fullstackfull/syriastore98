#!/usr/bin/env python3
"""
`SUPPORT-001`'s VIDEO LIMB -- MUTATIONS OVER THE WALKTHROUGH, ITS REFUSALS AND ITS DISCOVERABILITY.

Ten mutations, each of which must redden
`tests/Feature/Documentation/ArticleVideoWalkthroughTest.php` -- except the two that must redden
somebody else's file, which is itself the point of those two.

WHY THESE TEN.

  - THE PRIVACY DECISION IS THE WHOLE DESIGN, SO IT IS MUTATED FIRST (M1, M2). An external address
    marked playable is rendered in place, and the browser then fetches another origin's file on page
    view -- the third-party disclosure this limb refuses, by a different element from the `<iframe>`
    everybody expects. M1 flips the kind; M2 makes the template embed whatever it is given.

  - THE REFUSALS ARE A SET AND EACH MEMBER IS ONE (M3, M4, M5). `http://` would downgrade a reader
    to cleartext from a help page. A protocol-relative `//host/x` would be served as a LOCAL path,
    so another origin's bytes would be played as ours -- the subtlest of the three and the one a
    reviewer skims past. A `..` segment in a corpus file has no business being there.

  - THE LENIENT DEFAULT IS A DECISION TOO (M6). An unusable address must yield NO VIDEO and still
    serve the article: the reader came for the text. M6 makes a bad address hide the page, which is
    the cure being worse than the disease -- and it reads like strictness, which is why it needs a
    test rather than a comment.

  - THE PLAYER'S OWN PROPERTIES (M7, M8). Autoplay on a help page talks over a screen reader and
    spends a merchant's data before they chose to watch. A player with no fallback link is a blank
    rectangle with no way out of it for a browser that cannot play the file.

  - DISCOVERABILITY IS THE HALF THAT MAKES IT A FEATURE (M9). A walkthrough nobody can find without
    opening every article is a controller and a column, which this project's own rules say is not a
    finished feature. M9 removes the badge from the centre's listings.

  - AND THE TWO THAT MUST REDDEN ANOTHER FILE (M10, M11). The library's cache key carries the shape
    of the article array; forgetting to bump it leaves an hour of cached rows with no `video` key
    reaching a view -- a defect that cannot be seen in a test that always starts with a cold cache,
    so it is asserted where the key is declared. And adding the key to the Flutter help contract is
    an owner-facing compatibility decision: M11 does it, and the case that refuses it must be the
    one that notices.
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

VIDEO = 'app/Support/Docs/DocumentationVideo.php'
LIBRARY = 'app/Support/Docs/DocumentationLibrary.php'
HELP = 'app/Support/Help/ContextualHelp.php'
ARTICLE_VIEW = 'resources/views/platform/docs/article.blade.php'
CATEGORY_VIEW = 'resources/views/platform/docs/category.blade.php'
TEST = 'tests/Feature/Documentation/ArticleVideoWalkthroughTest.php'

MUTATIONS = [
    Mutation(
        name='M1 an external address is marked playable, so it is embedded after all',
        path=VIDEO,
        old="""        return ($video['kind'] ?? '') === self::KIND_FIRST_PARTY;""",
        new="""        return self::isPresent($video);""",
        test_file=TEST,
        filter='an_https_address_is_offered_as_a_named_link_and_never_as_an_embed',
    ),
    Mutation(
        name='M2 the template plays whatever it is given, third party included',
        path=ARTICLE_VIEW,
        old="""                            @if (\\App\\Support\\Docs\\DocumentationVideo::isPlayable($ssVideo))""",
        new="""                            @if (\\App\\Support\\Docs\\DocumentationVideo::isPresent($ssVideo))""",
        test_file=TEST,
        filter='the_article_page_never_embeds_a_third_party_player',
    ),
    Mutation(
        name='M3 cleartext http is accepted, so a help page downgrades its reader',
        path=VIDEO,
        old="""        if (! str_starts_with(strtolower($raw), 'https://')) {""",
        new="""        if (! str_starts_with(strtolower($raw), 'http')) {""",
        test_file=TEST,
        filter='an_unusable_address_yields_no_video_and_still_serves_the_article',
    ),
    Mutation(
        name="M4 a protocol-relative address is treated as a local path",
        path=VIDEO,
        old="""        if (str_starts_with($raw, '/') && ! str_starts_with($raw, '//')) {""",
        new="""        if (str_starts_with($raw, '/')) {""",
        test_file=TEST,
        filter='an_unusable_address_yields_no_video_and_still_serves_the_article',
    ),
    Mutation(
        name='M5 a traversal segment in a corpus address is allowed through',
        path=VIDEO,
        old="""            if (str_contains($raw, '..') || ! self::hasPlayableExtension($raw)) {""",
        new="""            if (! self::hasPlayableExtension($raw)) {""",
        test_file=TEST,
        filter='an_unusable_address_yields_no_video_and_still_serves_the_article',
    ),
    Mutation(
        name='M6 an unusable address hides the article instead of the video',
        path=LIBRARY,
        old="""        if ($meta === null || ($meta['title'] ?? '') === '') {
            return null;
        }""",
        new="""        if ($meta === null || ($meta['title'] ?? '') === '') {
            return null;
        }

        if (trim((string) ($meta['video'] ?? '')) !== '' && DocumentationVideo::of($meta) === []) {
            return null;
        }""",
        test_file=TEST,
        filter='an_unusable_address_yields_no_video_and_still_serves_the_article',
    ),
    Mutation(
        name='M7 the walkthrough starts by itself',
        path=ARTICLE_VIEW,
        old="""                                <video class="ss-ps-video" controls preload="metadata" playsinline>""",
        new="""                                <video class="ss-ps-video" controls autoplay preload="metadata" playsinline>""",
        test_file=TEST,
        filter='the_article_page_plays_a_first_party_walkthrough_and_says_the_prose_covers_it',
    ),
    Mutation(
        name='M8 the player has no way out for a browser that cannot play the file',
        path=ARTICLE_VIEW,
        old="""                                    <a href="{{ $ssVideo['url'] }}">{{ __('Download the video') }}</a>""",
        new="""""",
        test_file=TEST,
        filter='the_article_page_plays_a_first_party_walkthrough_and_says_the_prose_covers_it',
    ),
    Mutation(
        name='M9 the category listing stops saying which article has a walkthrough',
        path=CATEGORY_VIEW,
        old="""                                            @if (\\App\\Support\\Docs\\DocumentationVideo::isPresent($entry['video'] ?? []))
                                                <span class="ss-ps-tag">{{ __('Walkthrough') }}</span>
                                            @endif""",
        new="""""",
        test_file=TEST,
        filter='both_centre_listings_badge_an_article_that_has_a_walkthrough',
    ),
    Mutation(
        name='M10 the index cache key is not bumped with the article shape',
        path=LIBRARY,
        old="""    private const CACHE_KEY = 'platform.docs.index.v3';""",
        new="""    private const CACHE_KEY = 'platform.docs.index.v2';""",
        test_file='tests/Unit/Ui/DocumentationCacheKeyTest.php',
        filter='test_the_cache_key_names_the_shape_it_caches',
    ),
    Mutation(
        name='M11 the Flutter help contract silently gains a video key',
        path=HELP,
        old="""                'is_fallback' => $served !== $asked,
            ];""",
        new="""                'is_fallback' => $served !== $asked,
                'has_video' => DocumentationVideo::isPresent($article['video'] ?? []),
            ];""",
        test_file=TEST,
        filter='the_flutter_help_contract_has_not_gained_a_video_key',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
