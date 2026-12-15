#!/usr/bin/env python3
"""
`P03-MP-01(b)`/`(c)` — THE OFFICIAL SITE'S CRAWL POLICY AND STRUCTURED DATA. Mutation roster.
==================================================================================================

Both test files passed on their first full run because the limb was written before them. This
project's rule is stricter than "the test ran": revert the thing and confirm the test fails again.

WHY THIS LIMB NEEDS IT MORE THAN MOST. Everything it asserts is a claim made to a MACHINE that will
never read a test report, and most of the claims are shaped as absences -- no index, no empty block,
no English inside an Arabic page, no fabricated contact field. A card that renders nothing satisfies
half of them. The mutations below put each thing back.

AND ONE OF THEM GUARDS A SECURITY CLASSIFICATION RATHER THAN A FEATURE. `Census::safeShapes()` now
carries `PlatformSiteStructuredData::forCurrentRequest()`, and the whole justification is that
`ENCODING` hex-escapes the five HTML-significant characters. Mutation 1 drops those flags: if the
premise test does not go red, the census is classifying a raw print on a promise.

THE FIVE LINKS:

  1. `PlatformSiteStructuredData::ENCODING` -- the property the safe shape rests on
  2. the per-route dispatch -- which page publishes what, and which publishes nothing
  3. the no-fabrication rule -- `Organization` carrying a field nobody supplied
  4. `PlatformSiteSeo::robotsDirectiveForCurrentRequest()` -- the crawl split
  5. `platform/layout.blade.php` -- whether either reaches a rendered page at all

NO MUTATION TOUCHES `PublicLocales::PLATFORM_SITE_ROUTES`. Both new censuses DERIVE their
expectation from that list, so corrupting it moves the expectation with the behaviour and proves
nothing -- the measured-survivor trap this project records from the greentic `orders` string. The
list is `PublicLocalesTest`'s and `MultilingualHreflangHeadTest`'s subject, not this roster's.
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

DATA = 'app/Support/Seo/PlatformSiteStructuredData.php'
SEO = 'app/Support/Seo/PlatformSiteSeo.php'
LAYOUT = 'resources/views/platform/layout.blade.php'

CENSUS = 'tests/Unit/Security/UnescapedOutputCensusTest.php'
UNIT = 'tests/Unit/Seo/PlatformSiteStructuredDataTest.php'
RENDER = 'tests/Feature/Seo/PlatformSiteStructuredDataRenderTest.php'

MUTATIONS = [
    # ------------------------------------------- link 1: the property the safe shape is built on
    Mutation(
        name='the hex-escaping flags go, so a value could close the script element',
        path=DATA,
        old="    public const ENCODING = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT\n        | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;",
        # `0` AND NOT AN UNDEFINED CONSTANT. A nonsense identifier here would throw `Error:
        # Undefined constant` and the test would go red on a fatal rather than on the escaping
        # property -- a mutation that is CAUGHT for the wrong reason proves nothing, which is the
        # same failure as a test that passes for the wrong reason. `0` is `json_encode`'s real
        # default and is exactly the state this limb must not ship in.
        new="    public const ENCODING = 0;",
        test_file=CENSUS,
        filter='test_premise_the_platform_structured_data_builder_cannot_emit_markup',
    ),
    Mutation(
        name='only the tag flag survives, which still lets a data quote close a JSON string',
        path=DATA,
        old="JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT",
        new="JSON_HEX_TAG",
        test_file=CENSUS,
        filter='test_premise_the_platform_structured_data_builder_cannot_emit_markup',
    ),
    Mutation(
        name='an unencodable block is printed as an empty script element',
        path=DATA,
        old="            if (! is_string($json) || $json === '') {\n                continue;\n            }",
        new='            $json = (string) $json;',
        test_file=UNIT,
        filter='test_a_value_json_encode_refuses_drops_its_block_rather_than_printing_false',
    ),
    # ------------------------------------------------------ link 2: which page publishes what
    Mutation(
        name='every page publishes the organisation, including the pages that should say nothing',
        path=DATA,
        old="            default => [],",
        new="            default => array_values(array_filter([self::organization()])),",
        test_file=RENDER,
        filter='test_a_page_with_nothing_to_say_publishes_no_empty_block',
    ),
    Mutation(
        # THE FIRST VERSION OF THIS MUTATION WAS A NO-OP AND THE RUN REPORTED IT AS A SURVIVOR,
        # which is worth recording rather than quietly replacing. It was
        # `'platform.docs.article' => [] ?: array_values(...)` -- and `[] ?: X` evaluates to `X`,
        # because an empty array is falsy. So the "mutated" tree was byte-equivalent in behaviour
        # and a green test was the correct answer. A survivor is a claim about a TEST; before
        # believing one, check that the mutation changed anything at all.
        name='an article publishes no block at all',
        path=DATA,
        old="            'platform.docs.article' => array_values(array_filter([",
        new="            'platform.docs.article' => [],\n            'platform.docs.article.unreachable' => array_values(array_filter([",
        test_file=RENDER,
        filter='test_an_article_publishes_itself_in_both_languages',
    ),
    Mutation(
        name='an article slug nobody wrote is published as a document anyway',
        path=DATA,
        old="        return is_array($article) ? $article : null;",
        new="        return is_array($article) ? $article : ['title' => $slug, 'locale' => $locale];",
        test_file=UNIT,
        filter='test_an_article_that_does_not_exist_publishes_nothing',
    ),
    Mutation(
        name='the language is taken from the request rather than from the body that was served',
        path=DATA,
        old="            'inLanguage' => (string) ($article['locale'] ?? $locale),",
        new="            'inLanguage' => $locale,",
        test_file=UNIT,
        filter='test_the_language_follows_the_body_and_not_the_request',
    ),
    Mutation(
        # THE SAME MUTATION AGAINST THE SWEEP THAT USED TO BE THE WHOLE CLAIM, kept deliberately as
        # a DECLARED SURVIVOR because it is the evidence for why that case was rebuilt. Every
        # shipped article exists in both languages, so `$article['locale']` is always the locale
        # that was asked for and the sweep's 188 assertions cannot tell the two readings apart. The
        # case above creates the counter-example instead; this entry stops the sweep being mistaken
        # for the measurement again.
        name='the language is taken from the request -- against the sweep, which cannot see it',
        path=DATA,
        old="            'inLanguage' => (string) ($article['locale'] ?? $locale),",
        new="            'inLanguage' => $locale,",
        test_file=UNIT,
        filter='test_premise_a_translated_article_is_annotated_in_its_own_language',
        expected='survives',
    ),
    Mutation(
        name='the search action names a parameter the handler does not read',
        path=DATA,
        old="'urlTemplate' => $search . '?q={search_term_string}',",
        new="'urlTemplate' => $search . '?query={search_term_string}',",
        test_file=UNIT,
        filter='test_the_search_action_names_the_key_the_handler_reads',
    ),
    Mutation(
        # A DECLARED SURVIVOR, AND THE REASON IS A MEASUREMENT RATHER THAN A SHRUG: no input can
        # reach the branch today, so no test can distinguish `return null` from `continue`.
        # A hole needs an empty NAME or a null URL. Every name in the three trails is either
        # `__('Documentation')` (a translated literal), a category title with the category SLUG as
        # its fallback, or an article title -- and `DocumentationVideo`'s sibling parser,
        # `DocumentationLibrary::readArticle()`, refuses a file with no `title` outright, so none of
        # the three can be empty. Every URL is `route()` over a registered route with parameters
        # that already resolved an article, so none can be null.
        #
        # THE GUARD WAS KEPT ANYWAY, and deleting it was considered and rejected: the trail gains a
        # level the day the corpus gains sub-categories, and that level's name would come from a
        # source that CAN be absent. A `continue` there publishes a hierarchy missing a level --
        # telling a consumer an article's parent is the documentation index -- which is a wrong
        # claim rather than a smaller one. An unreachable guard whose cost is four lines is a better
        # trade than a reachable hole later.
        name='a breadcrumb trail with a hole in it is published rather than dropped',
        path=DATA,
        old="                /* A trail with a hole in it is not a trail: a consumer reading positions 1 and 3\n                   would publish a wrong hierarchy. Drop the whole block instead. */\n                return null;",
        new='                continue;',
        test_file=UNIT,
        filter='test_a_breadcrumb_trail_is_whole_or_absent',
        expected='survives',
    ),
    Mutation(
        name='the breadcrumb names are route slugs rather than the reader\'s own language',
        path=DATA,
        old="            [__('Documentation'), self::url('platform.docs.index')],\n            [(string) ($row['title'] ?? $category), self::url('platform.docs.category', [$category])],\n            [(string) $article['title'], self::url('platform.docs.article', [$category, $slug])],",
        new="            ['Documentation', self::url('platform.docs.index')],\n            [$category, self::url('platform.docs.category', [$category])],\n            [$slug, self::url('platform.docs.article', [$category, $slug])],",
        test_file=RENDER,
        filter='test_the_arabic_page_publishes_arabic_rather_than_the_english_fallback',
    ),
    # -------------------------------------------------------- link 3: the no-fabrication rule
    Mutation(
        # The field is INVENTED, which is the point: a telephone number nobody supplied is exactly
        # what this rule exists to keep out of a machine-readable block.
        name='the organisation publishes a contact detail the installation was never given',
        path=DATA,
        old="            '@type' => 'Organization',\n            'name' => self::brand(),\n            'url' => self::url('platform.home'),\n        ];\n    }",
        new="            '@type' => 'Organization',\n            'name' => self::brand(),\n            'url' => self::url('platform.home'),\n            'telephone' => '+963 11 000 0000',\n        ];\n    }",
        test_file=UNIT,
        filter='test_the_organization_block_claims_only_what_the_installation_knows',
    ),
    # ----------------------------------------------------------- link 4: the crawl split
    Mutation(
        name='every page is indexable again, which is the defect this limb closes',
        path=SEO,
        old="        return self::forRequest() === null ? self::ROBOTS_PRIVATE : self::ROBOTS_PUBLIC;",
        new='        return self::ROBOTS_PUBLIC;',
        test_file=RENDER,
        filter='test_the_search_page_is_withheld_from_the_index_and_keeps_its_links',
    ),
    Mutation(
        name='every page is indexable again -- the whole-layout census says so too',
        path=SEO,
        old="        return self::forRequest() === null ? self::ROBOTS_PRIVATE : self::ROBOTS_PUBLIC;",
        new='        return self::ROBOTS_PUBLIC;',
        test_file=RENDER,
        filter='test_every_page_on_this_layout_is_classified_and_the_split_is_the_route_list',
    ),
    Mutation(
        name='the split inverts, so the public site is withheld and the search page is indexed',
        path=SEO,
        old="        return self::forRequest() === null ? self::ROBOTS_PRIVATE : self::ROBOTS_PUBLIC;",
        new='        return self::forRequest() === null ? self::ROBOTS_PUBLIC : self::ROBOTS_PRIVATE;',
        test_file=RENDER,
        filter='test_every_page_on_this_layout_is_classified_and_the_split_is_the_route_list',
    ),
    Mutation(
        name='the withheld page loses its links as well as its index entry',
        path=SEO,
        old="    public const ROBOTS_PRIVATE = 'noindex,follow';",
        new="    public const ROBOTS_PRIVATE = 'noindex,nofollow';",
        test_file=RENDER,
        filter='test_the_search_page_is_withheld_from_the_index_and_keeps_its_links',
    ),
    # ------------------------------------------- link 5: whether either reaches a rendered page
    Mutation(
        name='the layout stops printing the structured data',
        path=LAYOUT,
        old="    {!! \\App\\Support\\Seo\\PlatformSiteStructuredData::forCurrentRequest() !!}",
        new='    {{-- removed --}}',
        test_file=RENDER,
        filter='test_the_home_page_publishes_the_organisation_in_both_languages',
    ),
    Mutation(
        # THE PROOF THAT SHARPENING THE OLD SAFEGUARD DID NOT WEAKEN IT. `P03-MP-01(c)` replaced
        # `PlatformDocsArticleRenderTest`'s whole-page `assertStringNotContainsString('<script')`
        # -- which could not survive a layout that now publishes JSON-LD -- with a scoped assertion
        # plus an exact accounting of every script on the document. This mutation is the thing the
        # old needle existed to catch, applied to the new one: an unrelated script element in the
        # layout. If it survived, the replacement would have been a loosening.
        name='an unrelated script element is smuggled into the layout',
        path=LAYOUT,
        old='    <link rel="stylesheet" href="{{ asset(\'css/store-syria-ds.css\') }}">',
        new='    <script src="/x.js"></script>\n    <link rel="stylesheet" href="{{ asset(\'css/store-syria-ds.css\') }}">',
        test_file='tests/Feature/Storefront/PlatformDocsArticleRenderTest.php',
        filter='test_the_code_block_content_is_escaped_and_not_rendered_as_markup',
    ),
    Mutation(
        # And the other half of the accounting: the count must track what the builder publishes.
        name='an article stops publishing its breadcrumb, so the counted pair is wrong',
        path=DATA,
        old="        if ($article === null) {\n            return null;\n        }\n\n        $row = DocumentationLibrary::category($locale, $category);",
        new="        if (true) {\n            return null;\n        }\n\n        $row = DocumentationLibrary::category($locale, $category);",
        test_file='tests/Feature/Storefront/PlatformDocsArticleRenderTest.php',
        filter='test_the_code_block_content_is_escaped_and_not_rendered_as_markup',
    ),
    Mutation(
        name='the layout goes back to a literal robots directive',
        path=LAYOUT,
        old='<meta name="robots" content="{{ \\App\\Support\\Seo\\PlatformSiteSeo::robotsDirectiveForCurrentRequest() }}">',
        new='<meta name="robots" content="index,follow">',
        test_file=RENDER,
        filter='test_the_withheld_page_is_the_one_with_no_canonical_and_the_rest_have_one',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
