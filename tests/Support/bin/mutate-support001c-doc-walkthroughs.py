#!/usr/bin/env python3
"""
`SUPPORT-001` gap (c) — THE DOCUMENTATION WALKTHROUGHS. Mutation roster.
==================================================================================================

Both test files of this limb passed on their first full run, because the limb was written before
them. This project's TDD rule is stricter than "the test ran": revert the thing and confirm the
test fails again. This roster is that step, made repeatable.

WHY THIS LIMB NEEDS IT PARTICULARLY. Most of what it asserts is an ABSENCE -- no player, no promise
of an asset, no empty section, no `datetime=""` -- and an absence is the easiest kind of claim to
satisfy by accident. `no_documentation_page_embeds_a_player` would pass on a card that renders
nothing at all, and `the_index_renders_no_section_when_nothing_is_declared` would pass on an index
that never learned about walkthroughs. Mutations 1, 2 and 9 are the ones that answer that: each puts
the thing back and the test has to notice.

THE FIVE LINKS OF THE CHAIN, and mutations against each:

  1. `DocumentationVideo::parse()` -- the record: what counts as declared, as a duration, as an asset
  2. `DocumentationLibrary::readArticle()` / `videos()` -- the corpus reading and the public filter
  3. `_video.blade.php` -- the card: the badge, the honest absent line, `<bdi>`, the ISO attribute
  4. `index.blade.php` -- the browsable listing and its empty state
  5. `PlatformDocsController::index()` -- whether the listing is handed anything at all

ONE DECLARED SURVIVOR, and it is a statement about the architecture rather than a gap. Removing
`videos()`'s own `DocumentationStatus::isPublic()` check changes nothing a reader can see, because
`DocumentationLibrary::published()` has already dropped every unpublished article before `videos()`
runs. The check is defence in depth against a future `videos()` built on `all()` instead, and
`a_walkthrough_on_an_unpublished_article_is_not_advertised` says in its own comment that it passes
while either gate holds. Filing it as "uncaught" would be filing a bad argument as a finding.
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

RECORD = 'app/Support/Docs/DocumentationVideo.php'
LIBRARY = 'app/Support/Docs/DocumentationLibrary.php'
CARD = 'resources/views/platform/docs/_video.blade.php'
INDEX = 'resources/views/platform/docs/index.blade.php'
CONTROLLER = 'app/Http/Controllers/PlatformDocsController.php'
CORPUS_AR = 'resources/docs/ar/04-orders/01-how-an-order-moves.md'

RENDERED = 'tests/Feature/Documentation/DocumentationVideoWalkthroughTest.php'
UNIT = 'tests/Unit/Platform/DocumentationVideoRecordTest.php'

MUTATIONS = [
    # ------------------------------------------------- link 3: the decision the limb exists to keep
    Mutation(
        # THE MOST IMPORTANT ENTRY IN THIS FILE. The whole design -- a declared reference and never
        # an embed -- is one `@if` away from being undone by a well-meaning change, and the census
        # over the rendered DOM is the only instrument that would say so.
        name='the card embeds a player for the asset, which is the decision this limb reverses',
        path=CARD,
        old='            <p class="ss-ps-after">\n                <a class="ss-ps-link-plain"',
        new='            <iframe src="{{ $ssVideo[\'url\'] }}" title="{{ $ssVideo[\'title\'] }}"></iframe>\n            <p class="ss-ps-after">\n                <a class="ss-ps-link-plain"',
        test_file=RENDERED,
        filter='test_the_length_renders_as_a_machine_duration_and_a_human_one',
    ),
    Mutation(
        name='the card renders on every article, declared or not',
        path=CARD,
        old="@if (($ssVideo['declared'] ?? false) === true)",
        new='@if (true)',
        test_file=RENDERED,
        filter='test_an_article_with_no_declaration_renders_no_card',
    ),
    Mutation(
        name='the badge claims a video where no asset exists',
        path=CARD,
        old="{{ $ssHasAsset ? __('Video walkthrough') : __('Walkthrough') }}",
        new="{{ __('Video walkthrough') }}",
        test_file=RENDERED,
        filter='test_the_absent_asset_reads_as_a_statement_and_not_as_a_promise',
    ),
    Mutation(
        name='the honest absent line becomes a promise of an asset',
        path=CARD,
        old="__('This walkthrough is written rather than filmed. Every step is on this page.')",
        new="__('A filmed walkthrough is coming soon.')",
        test_file=RENDERED,
        filter='test_the_absent_asset_reads_as_a_statement_and_not_as_a_promise',
    ),
    Mutation(
        name='the clock value loses its bidi isolation inside an Arabic line',
        path=CARD,
        old="<time datetime=\"{{ $ssIso }}\"><bdi>{{ $ssVideo['duration'] }}</bdi></time>",
        new="<time datetime=\"{{ $ssIso }}\">{{ $ssVideo['duration'] }}</time>",
        test_file=RENDERED,
        filter='test_the_length_renders_as_a_machine_duration_and_a_human_one',
    ),
    Mutation(
        name='the machine attribute carries the human string, which no parser accepts',
        path=CARD,
        old='<time datetime="{{ $ssIso }}">',
        new="<time datetime=\"{{ $ssVideo['duration'] }}\">",
        test_file=RENDERED,
        filter='test_the_length_renders_as_a_machine_duration_and_a_human_one',
    ),
    Mutation(
        name='the empty guard goes, so a mistyped duration emits datetime=""',
        path=CARD,
        old="@if (($ssVideo['duration'] ?? '') !== '' && $ssIso !== '')",
        new='@if (true)',
        test_file=RENDERED,
        filter='test_a_mistyped_length_loses_the_time_element_and_keeps_the_card',
    ),
    Mutation(
        name='the third-party link keeps a handle on the window it was opened from',
        path=CARD,
        old='target="_blank" rel="noopener noreferrer">',
        new='target="_blank" rel="noopener">',
        test_file=RENDERED,
        filter='test_the_length_renders_as_a_machine_duration_and_a_human_one',
    ),
    Mutation(
        name='every walkthrough link is named "Watch the walkthrough" and nothing else',
        path=CARD,
        old='                    <span class="ss-visually-hidden">{{ $ssVideo[\'title\'] }}</span>\n',
        new='',
        test_file=RENDERED,
        filter='test_the_length_renders_as_a_machine_duration_and_a_human_one',
    ),
    Mutation(
        name='the declared title is trusted as markup',
        path=CARD,
        old='<h2 class="ss-ps-h3" id="{{ $ssVideoId }}">{{ $ssVideo[\'title\'] }}</h2>',
        new='<h2 class="ss-ps-h3" id="{{ $ssVideoId }}">{!! $ssVideo[\'title\'] !!}</h2>',
        test_file=RENDERED,
        filter='test_the_card_escapes_a_declaration_rather_than_trusting_it',
    ),
    # ----------------------------------------------------------------- link 4: the browsable listing
    Mutation(
        name='the index advertises walkthroughs by showing an empty heading',
        path=INDEX,
        old='@if (count($videos ?? []) > 0)',
        new='@if (true)',
        test_file=RENDERED,
        filter='test_the_index_renders_no_section_when_nothing_is_declared',
    ),
    Mutation(
        name='an index card links to the centre rather than to the article it belongs to',
        path=INDEX,
        old="href=\"{{ route('platform.docs.article', [$entry['category'], $entry['slug']]) }}\"",
        new="href=\"{{ route('platform.docs.index') }}\"",
        test_file=RENDERED,
        filter='test_the_index_lists_every_walkthrough_and_links_it_to_its_article',
    ),
    # ------------------------------------------------ link 5: whether the listing is handed anything
    Mutation(
        name='the controller stops passing the walkthroughs, so the section silently vanishes',
        path=CONTROLLER,
        old="            'videos'     => DocumentationLibrary::videos($locale),",
        new='',
        test_file=RENDERED,
        filter='test_the_index_lists_every_walkthrough_and_links_it_to_its_article',
    ),
    # ------------------------------------------------------------------ link 2: the corpus and reading
    Mutation(
        name='the library stops reading the key, so no article declares anything',
        path=LIBRARY,
        old="'video'    => DocumentationVideo::of($meta),",
        new="'video' => DocumentationVideo::parse(''),",
        test_file=RENDERED,
        filter='test_the_literal_matches_the_corpus',
    ),
    Mutation(
        name='the Arabic file loses its declaration while the English one keeps it',
        path=CORPUS_AR,
        old='video: طلب واحد من الإنشاء إلى التسليم',
        new='x-video: طلب واحد من الإنشاء إلى التسليم',
        test_file=RENDERED,
        filter='test_the_corpus_declares_its_walkthroughs_in_both_locales',
    ),
    Mutation(
        # THE DECLARED SURVIVOR. See the module docblock: `published()` is the operative gate and
        # this check is defence in depth behind it.
        name="`videos()`'s own public filter is removed -- `published()` already did the work",
        path=LIBRARY,
        old="            if (! DocumentationStatus::isPublic($article['status'] ?? '')) {\n                continue;\n            }",
        new='            /* filter removed */',
        test_file=RENDERED,
        filter='test_a_walkthrough_on_an_unpublished_article_is_not_advertised',
        expected='survives',
    ),
    # ------------------------------------------------------------------------ link 1: the record
    Mutation(
        name='an insecure URL counts as an asset, so a help page loads mixed content',
        path=RECORD,
        old="! str_starts_with(strtolower($value), 'https://')",
        new="! str_starts_with(strtolower($value), 'http')",
        test_file=UNIT,
        filter='test_only_an_https_url_counts_as_an_asset',
    ),
    Mutation(
        name='a record with no title is declared anyway, producing a card with no heading',
        path=RECORD,
        old="        if ($title === '') {\n            return $none;\n        }",
        new='        /* refusal removed */',
        test_file=UNIT,
        filter='test_a_record_with_no_title_is_not_a_declaration',
    ),
    Mutation(
        name='any text passes as a duration, so the visible clock value is prose',
        path=RECORD,
        old="        if (preg_match('/^(?:(\\d{1,2}):)?([0-9]{1,2}):([0-9]{2})$/', $value, $m) !== 1) {\n            return '';\n        }",
        new='        /* grammar removed */\n        preg_match(\'/^(?:(\\d{1,2}):)?([0-9]{1,2}):([0-9]{2})$/\', $value, $m);',
        test_file=UNIT,
        filter='test_the_duration_grammar_is_a_clock_value',
    ),
    Mutation(
        name='the ISO duration loses its hour, so a 90-minute value is not canonical',
        path=RECORD,
        old="        return 'PT' . ($hours > 0 ? $hours . 'H' : '') . $minutes . 'M' . $rest . 'S';",
        new="        return 'PT' . intdiv($seconds, 60) . 'M' . $rest . 'S';",
        test_file=UNIT,
        filter='test_the_machine_duration_is_canonical_where_the_visible_one_is_literal',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
