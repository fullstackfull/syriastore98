<?php

namespace Tests\Feature\Seo;

use App\Support\Docs\DocumentationLibrary;
use App\Support\Seo\PublicLocales;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `P03-MP-01` — AN `hreflang` MUST NOT NAME A LANGUAGE THE PAGE IS NOT IN.
 * =================================================================================================
 *
 * The documentation centre is the one public surface whose content can exist in ONE language while
 * its URL exists in both. `DocumentationLibrary::article()` falls back across locales on purpose —
 * an Arabic reader asking for an English-only article gets the English text with a notice rather
 * than a 404, which is the right product answer and its own comment says the caller "must say so".
 *
 * THE SEO ANNOTATION DID NOT SAY SO. `PlatformSiteSeo` and the official sitemap both built their
 * language versions from `PublicLocales::alternates()`, which is ROUTE-SHAPED: it knows the URL has
 * two addressable forms and nothing about whether the corpus holds both. So an English-only article
 * advertised `hreflang="ar"` at a page serving English, in the `<head>` AND in the sitemap. That is
 * not a cosmetic inaccuracy: a language version that is not really a version is the defect `J112`
 * named, and a crawler acting on it offers an Arabic searcher a page it cannot read.
 *
 * WHY THIS IS A LATENT DEFECT AND NOT A LIVE ONE, measured rather than assumed: the shipped corpus
 * is paired, 67 files in each locale with identical ids, so no shipped URL is affected today.
 * `test_premise_the_shipped_corpus_is_paired_in_both_locales` is that measurement, and it is the
 * reason this test writes its own one-language fixture: without it there is nothing in the
 * repository that can exhibit the defect, and the first unpaired article anybody adds would ship
 * the lie silently.
 *
 * THE FIXTURE IS REMOVED IN `tearDown()` and the corpus cache forgotten in both directions, the
 * pattern `EditorialWorkflowGateTest` established.
 */
class UntranslatedArticleLanguageVersionsTest extends TestCase
{
    /* `SetLocate` runs on the whole `web` group and reads `users`, so a public page needs a schema. */
    use RefreshDatabase;

    private const DIR = '01-getting-started';

    private const SLUG = 'english-only-seo-fixture';

    private const FILE = '97-english-only-seo-fixture.md';

    private const AR_SLUG = 'arabic-only-seo-fixture';

    private const AR_FILE = '98-arabic-only-seo-fixture.md';

    protected function setUp(): void
    {
        parent::setUp();

        file_put_contents(
            base_path('resources/docs/en/' . self::DIR . '/' . self::FILE),
            "---\ntitle: English Only SEO Fixture\norder: 97\nsummary: A fixture.\n"
            . "updated: 2026-12-06\nstatus: published\n---\n\n## Fixture Heading\n\nEnglish body.\n"
        );

        /*
         * THE OTHER DIRECTION, AND IT IS THE ONE THAT CAUGHT A SURVIVING MUTATION. A filter
         * hardcoded to `['en']` passes every English-only case in this file and is wrong the first
         * time an article ships in Arabic first — the likelier direction on an Arabic-first product.
         * Roster `M8`.
         */
        file_put_contents(
            base_path('resources/docs/ar/' . self::DIR . '/' . self::AR_FILE),
            "---\ntitle: مادة عربية فقط\norder: 98\nsummary: تجربة.\n"
            . "updated: 2026-12-06\nstatus: published\n---\n\n## عنوان\n\nنص عربي.\n"
        );

        DocumentationLibrary::forget();
    }

    protected function tearDown(): void
    {
        @unlink(base_path('resources/docs/en/' . self::DIR . '/' . self::FILE));
        @unlink(base_path('resources/docs/ar/' . self::DIR . '/' . self::FILE));
        @unlink(base_path('resources/docs/en/' . self::DIR . '/' . self::AR_FILE));
        @unlink(base_path('resources/docs/ar/' . self::DIR . '/' . self::AR_FILE));

        DocumentationLibrary::forget();

        parent::tearDown();
    }

    /**
     * PREMISE, and it is also the ratchet this file exists to add.
     *
     * Every article id must exist in BOTH locales. Nothing asserted this before: the sitemap's own
     * comment says it reads the corpus "in ONE locale on purpose — the article ids are shared
     * across the pair", which is true of the corpus as it stands and was true of nothing but
     * convention. An article added in one language only is a legitimate editorial state, and the
     * code below handles it; this premise exists so that the state is a DECISION somebody records
     * rather than an accident that reaches search engines.
     */
    #[Test]
    public function test_premise_the_shipped_corpus_is_paired_in_both_locales(): void
    {
        $ids = [];

        foreach (DocumentationLibrary::LOCALES as $locale) {
            $found = [];

            foreach (glob(base_path('resources/docs/' . $locale . '/*/*.md')) as $file) {
                $found[] = basename(dirname($file)) . '/' . basename($file);
            }

            sort($found);
            $ids[$locale] = $found;
        }

        /* This test's two fixtures are the deliberate exceptions while it runs. */
        $ids['en'] = array_values(array_diff($ids['en'], [self::DIR . '/' . self::FILE]));
        $ids['ar'] = array_values(array_diff($ids['ar'], [self::DIR . '/' . self::AR_FILE]));

        $this->assertSame(
            $ids['en'],
            $ids['ar'],
            'the documentation corpus is no longer paired. An article present in one language only '
            . 'is served to the other language as a FALLBACK — the right product answer, with a '
            . 'notice — but its language versions and its sitemap entry must then stop claiming the '
            . 'language it is not in. If this is deliberate, the article is correct and this '
            . 'assertion is the record: add the counterpart or state the asymmetry here.'
        );

        $this->assertSame(80, count($ids['ar']),
            'the paired corpus size (67 on 2026-12-06; 72 on 2026-12-07 after the integration added '
            . 'five paired articles; 75 on 2026-12-16, when `402cc18c2` -- the `PRICE-003` priced '
            . 'customisation slice -- added the `17-prices` section: two articles and the '
            . '`_category.md` the glob also counts, in BOTH locales; 80 on 2026-12-19, when the '
            . 'Phase 02/03 documentation pairs landed -- `04-orders/04-orders-that-need-attention`, '
            . '`04-orders/05-exchanges`, `04-orders/06-picking-packing-and-dispatch`, '
            . '`07-customers/04-membership-tiers` and `15-other-sales-channels/02-keeping-your-'
            . 'channels-in-step`, five articles in BOTH locales. RE-DERIVED from the files, not '
            . 'adjusted by the difference, and the pairing assertion above is the reason the figure '
            . 'can be trusted: it measured 0 unpaired in either direction at the same time. Those '
            . 'doc slices moved this ratchet and extended it in no lane per-slice set -- '
            . '`tests/Feature/Seo` is in none, which is the hazard CLAUDE.md section 3 records for '
            . '`tests/Feature/Tenancy`.)');
    }

    /** PREMISE: the fixture really is one-language, or every assertion below is about nothing. */
    #[Test]
    public function test_premise_the_fixture_exists_in_english_only(): void
    {
        $this->assertNotNull(DocumentationLibrary::article('en', 'getting-started', self::SLUG));

        $arabic = DocumentationLibrary::article('ar', 'getting-started', self::SLUG);

        $this->assertNotNull($arabic, 'the fallback must still serve it');
        $this->assertSame('en', $arabic['locale'], 'and it must be the ENGLISH row, i.e. a fallback');
    }

    #[Test]
    public function test_an_english_only_article_does_not_advertise_an_arabic_version(): void
    {
        $response = $this->get('/platform/docs/getting-started/' . self::SLUG);

        $response->assertOk();

        $html = $response->getContent();

        $this->assertStringNotContainsString(
            'hreflang="ar"',
            $html,
            'the head offers an Arabic language version of a page that exists only in English. A '
            . 'crawler acting on it shows an Arabic searcher a page in a language they did not ask '
            . 'for, which is worse than offering them nothing.'
        );

        $this->assertStringContainsString('hreflang="en"', $html, 'the language it IS in must stay');
        $this->assertStringContainsString('rel="canonical"', $html, 'and the address is still a fact');
    }

    #[Test]
    public function test_a_paired_article_still_advertises_both_versions(): void
    {
        /* THE POSITIVE CONTROL. Without it the assertion above is satisfied by emitting nothing. */
        $paired = DocumentationLibrary::articles('en')[0] ?? null;

        $this->assertNotNull($paired);
        $this->assertNotSame(self::SLUG, $paired['slug'], 'pick a real paired article, not the fixture');

        $html = $this->get('/platform/docs/' . $paired['category'] . '/' . $paired['slug'])->getContent();

        $this->assertStringContainsString('hreflang="ar"', $html);
        $this->assertStringContainsString('hreflang="en"', $html);
    }

    #[Test]
    public function test_the_sitemap_does_not_offer_the_untranslated_article_in_arabic(): void
    {
        $xml = $this->get(route('platform.sitemap', [], false))->getContent();

        $this->assertStringContainsString(self::SLUG, $xml, 'premise: the article is in the sitemap');

        /*
         * SCOPED TO THIS ENTRY'S OWN `<url>` BLOCK. CLAUDE.md: an assertion over the whole document
         * answers "does this string exist anywhere", and `hreflang="ar"` is correct on every OTHER
         * entry — so an unscoped assertion would be satisfied by them and prove nothing.
         */
        $block = null;

        foreach (explode('<url>', $xml) as $candidate) {
            if (str_contains($candidate, self::SLUG)) {
                $block = $candidate;
                break;
            }
        }

        $this->assertNotNull($block);

        $this->assertStringNotContainsString(
            'hreflang="ar"',
            $block,
            'the sitemap tells a crawler this English-only article has an Arabic version'
        );

        $this->assertStringContainsString('hreflang="en"', $block);
    }

    #[Test]
    public function test_an_unpublished_counterpart_is_not_a_language_version(): void
    {
        /*
         * THE CASE THAT DECIDES WHICH READER `localesHolding()` USES. An Arabic file that exists but
         * is a DRAFT is not a version anybody can read: the public page 404s for it and the fallback
         * serves English. `published()` is therefore the right reader and `all()` — the editorial
         * one — would advertise an Arabic page to a crawler that gets English, which is the same
         * defect one step quieter, because the file IS there and a census of filenames reads clean.
         */
        file_put_contents(
            base_path('resources/docs/ar/' . self::DIR . '/' . self::FILE),
            "---\ntitle: مادة تجريبية\norder: 97\nsummary: A fixture.\n"
            . "updated: 2026-12-06\nstatus: draft\n---\n\n## عنوان\n\nنص عربي.\n"
        );

        DocumentationLibrary::forget();

        $this->assertSame(
            ['en'],
            DocumentationLibrary::localesHolding('getting-started', self::SLUG),
            'a draft Arabic counterpart must not count as an Arabic language version'
        );

        $html = $this->get('/platform/docs/getting-started/' . self::SLUG)->getContent();

        $this->assertStringNotContainsString('hreflang="ar"', $html);
    }

    #[Test]
    public function test_an_arabic_only_article_advertises_arabic_and_not_english(): void
    {
        /*
         * THE SYMMETRY, DRIVEN THROUGH A REAL PAGE and not through the filter function. Roster `M8`
         * SURVIVED until this case existed: `localesWithContent()` hardcoded to `['en']` satisfied
         * every assertion in this file, because the only Arabic-only case drove
         * `PublicLocales::alternates()` directly with an array it was handed. A mechanism test and a
         * wiring test are different tests, and the mechanism one cannot see the wiring.
         */
        $this->assertSame(
            ['ar'],
            DocumentationLibrary::localesHolding('getting-started', self::AR_SLUG),
            'premise: the second fixture is Arabic-only'
        );

        $html = $this->get('/platform/docs/getting-started/' . self::AR_SLUG)->getContent();

        $this->assertStringContainsString('hreflang="ar"', $html, 'the language it IS in');
        $this->assertStringNotContainsString(
            'hreflang="en"',
            $html,
            'the head offers an English version of an article that exists only in Arabic — the '
            . 'mirror of the defect this file was written for, and the direction a filter written '
            . 'around the English default gets wrong'
        );
    }

    #[Test]
    public function test_the_filter_is_the_corpus_and_not_a_hardcoded_locale(): void
    {
        /*
         * The shape of the fix matters: `alternates()` must take the locales it is TOLD, so the
         * same code serves an Arabic-only article. A filter that special-cased `ar` would pass
         * every test above and be wrong the first time an article ships in Arabic first — which is
         * the likelier direction on this product.
         */
        $url = route('platform.docs.article', ['getting-started', self::SLUG]);

        $this->assertSame(
            ['ar', 'x-default'],
            array_keys(PublicLocales::alternates($url, 'ar', ['ar'])),
            'an Arabic-only article must advertise Arabic and nothing else'
        );

        $this->assertSame(
            ['en', 'ar', 'x-default'],
            array_keys(PublicLocales::alternates($url, 'en', ['en', 'ar'])),
            'and a paired one must advertise both, in the default-first order this already had'
        );

        $this->assertSame(
            [],
            PublicLocales::alternates($url, 'en', []),
            'no locale holds it: a lone x-default claims nothing, so nothing is emitted (`J112`)'
        );
    }
}
