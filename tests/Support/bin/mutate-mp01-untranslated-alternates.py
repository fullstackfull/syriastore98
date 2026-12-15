#!/usr/bin/env python3
"""
`P03-MP-01`, THE UNTRANSLATED ARTICLE — DOES THE SUITE NOTICE WHEN AN `hreflang` STARTS LYING?

Every claim in this slice is a NEGATIVE one: a tag that must NOT appear for a page that exists in
one language. A negative assertion is the easiest kind to satisfy by accident — emit nothing at all
and every one of them passes — so the roster drives the positive control in the same breath, and
three of the eight mutations below are the "emit nothing / emit everything" pair that a filter
written the wrong way round would produce.

  M1  the head stops passing the filter, which is the defect exactly as it was found.
  M2  the filter answers null for every route, i.e. the fix is present and inert.
  M3  the filter answers every locale, which is M2 by a different route.
  M4  the sitemap stops passing the filter.
  M5  an EMPTY filter is treated as "no filter", so an article in no locale claims both.
  M6  a lone `x-default` is emitted, which is the `J112` shape the docblock rejects.
  M7  the corpus reader becomes the EDITORIAL one, so a DRAFT counterpart counts as a version.
  M8  the filter is hardcoded to `['en']`, which passes every English-only case and would be wrong
      the first time an article ships in Arabic first -- the likelier direction on this product.
      IT SURVIVED ITS FIRST RUN against the filter-mechanism case, which drives
      `PublicLocales::alternates()` directly with an array it is HANDED: a mechanism test cannot see
      the wiring. Closed by an Arabic-only fixture driven through a real page, which is the whole
      lesson -- the symmetric case has to be a REQUEST, not a function call.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

SEO = 'app/Support/Seo/PlatformSiteSeo.php'
LOCALES = 'app/Support/Seo/PublicLocales.php'
LIBRARY = 'app/Support/Docs/DocumentationLibrary.php'
SITEMAP = 'app/Http/Controllers/Seo/PlatformSitemapController.php'
TEST = 'tests/Feature/Seo/UntranslatedArticleLanguageVersionsTest.php'

MUTATIONS = [
    Mutation(
        name='M1 the head stops narrowing the claim',
        path=SEO,
        old="        return $url === null ? [] : PublicLocales::alternates(\n            $url,\n            PublicLocales::officialSiteDefault(),\n            $this->localesWithContent()\n        );",
        new="        return $url === null ? [] : PublicLocales::alternates($url, PublicLocales::officialSiteDefault());",
        test_file=TEST,
        filter='test_an_english_only_article_does_not_advertise_an_arabic_version',
    ),
    Mutation(
        name='M2 the filter is present and inert',
        path=SEO,
        old="        if ($this->routeName !== 'platform.docs.article') {\n            return null;\n        }",
        new="        if (true) {\n            return null;\n        }",
        test_file=TEST,
        filter='test_an_english_only_article_does_not_advertise_an_arabic_version',
    ),
    Mutation(
        name='M3 the filter answers every locale',
        path=SEO,
        old="        return DocumentationLibrary::localesHolding($category, $article);",
        new="        return PublicLocales::LOCALES;",
        test_file=TEST,
        filter='test_an_english_only_article_does_not_advertise_an_arabic_version',
    ),
    Mutation(
        name='M4 the sitemap stops narrowing the claim',
        path=SITEMAP,
        old="                'alternates' => PublicLocales::alternates($loc, $default, $locales),",
        new="                'alternates' => PublicLocales::alternates($loc, $default),",
        test_file=TEST,
        filter='test_the_sitemap_does_not_offer_the_untranslated_article_in_arabic',
    ),
    Mutation(
        name='M5 an empty filter is treated as no filter',
        path=LOCALES,
        old="        $holds = static fn (string $locale): bool => $onlyLocales === null || in_array($locale, $onlyLocales, true);",
        new="        $holds = static fn (string $locale): bool => $onlyLocales === null || $onlyLocales === [] || in_array($locale, $onlyLocales, true);",
        test_file=TEST,
        filter='test_the_filter_is_the_corpus_and_not_a_hardcoded_locale',
    ),
    Mutation(
        name='M6 a lone x-default is emitted',
        path=LOCALES,
        old="        if ($alternates === []) {\n            /* Only `x-default` would remain, and it claims no language. See the docblock. */\n            return [];\n        }",
        new="",
        test_file=TEST,
        filter='test_the_filter_is_the_corpus_and_not_a_hardcoded_locale',
    ),
    Mutation(
        name='M7 the corpus reader becomes the editorial one',
        path=LIBRARY,
        old="        $id = $category . '/' . $slug;\n        $all = self::published();\n\n        $out = [];\n\n        foreach (self::LOCALES as $locale) {\n            if (isset($all[$locale]['articles'][$id])) {",
        new="        $id = $category . '/' . $slug;\n        $all = self::all();\n\n        $out = [];\n\n        foreach (self::LOCALES as $locale) {\n            if (isset($all[$locale]['articles'][$id])) {",
        test_file=TEST,
        filter='test_an_unpublished_counterpart_is_not_a_language_version',
    ),
    Mutation(
        name='M8 the filter is hardcoded to english',
        path=SEO,
        old="        return DocumentationLibrary::localesHolding($category, $article);",
        new="        return ['en'];",
        test_file=TEST,
        filter='test_an_arabic_only_article_advertises_arabic_and_not_english',
    ),
]

if __name__ == '__main__':
    main(MUTATIONS)
