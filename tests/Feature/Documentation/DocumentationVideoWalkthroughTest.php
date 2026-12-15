<?php

namespace Tests\Feature\Documentation;

use App\Support\Docs\DocumentationLibrary;
use App\Support\Docs\DocumentationVideo;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `SUPPORT-001` gap (c) — THE WALKTHROUGHS, AS A READER ACTUALLY RECEIVES THEM.
 * =================================================================================================
 *
 * `DocumentationVideoRecordTest` owns the record: the grammar, the duration, the https rule. This
 * file owns the RENDERED half, which is the half the requirement is about, and it is a separate
 * file because the two fail for different reasons and a reader debugging one should not have to
 * read the other.
 *
 * -------------------------------------------------------------------------------------------------
 * THE ASSERTION THIS FILE EXISTS FOR: NO PLAYER REACHES ANY PAGE
 * -------------------------------------------------------------------------------------------------
 *
 * {@see self::test_no_documentation_page_embeds_a_player()} is the one that must never be deleted. The
 * decision recorded in {@see DocumentationVideo}'s docblock is that a walkthrough is a DECLARED
 * REFERENCE and never an embed, and the failure mode it avoids is specific: an `<iframe>` or a
 * `<video>` whose asset is missing, blocked by a corporate network, or served from a host that has
 * gone away paints a black rectangle with a crossed-out play button, on the one page a merchant
 * opened BECAUSE something had already confused them. A later change that "improves" the card by
 * embedding the asset would be invisible to every other test here — the title, the summary and the
 * length would all still render — so the absence is asserted directly, over the real DOM of every
 * page the limb touches.
 *
 * `<embed>` and `<object>` are in the needle list with `<iframe>` and `<video>` because they are
 * the two spellings nobody thinks of, which is `CLAUDE.md` §3's safe-set rule applied to a small
 * enough population to enumerate the dangerous half honestly: these four are the entire set of HTML
 * elements that load and play a remote media resource. `<audio>` is not here because nothing in
 * this limb has ever been audio, and adding a needle for a thing the product does not have is how a
 * census grows noise.
 *
 * -------------------------------------------------------------------------------------------------
 * THE SHIPPED CORPUS DECLARES NO LENGTHS, SO THE `<time>` PATH IS DRIVEN BY A SYNTHETIC RECORD
 * -------------------------------------------------------------------------------------------------
 *
 * Three articles declare a walkthrough in each locale and NOT ONE carries a duration, because a
 * duration is a property of a recording and no recording exists — the reasoning is in
 * {@see DocumentationVideo}'s docblock and it is deliberate rather than unfinished. So a test that
 * only drove the shipped pages would never once render the `<time datetime="...">` branch, and the
 * `<bdi>` isolation and the ISO attribute would ship unmeasured. {@see self::test_the_length_renders_as_a_machine_duration_and_a_human_one()}
 * renders the partial with a parsed record of its own instead. That is a smaller claim than driving
 * a page, and it is stated as one: it measures the partial, not the corpus.
 *
 * -------------------------------------------------------------------------------------------------
 * THE TWO LOCALES MUST AGREE ON WHETHER A WALKTHROUGH EXISTS AT ALL
 * -------------------------------------------------------------------------------------------------
 *
 * {@see self::test_the_corpus_declares_its_walkthroughs_in_both_locales()} compares the SET of article
 * ids carrying a declaration, per locale, as an exact set. A per-file check that each declaration
 * parses would pass on a corpus where the English article offers a walkthrough and the Arabic one
 * does not — and because `DocumentationLibrary::article()` falls back to English when a locale is
 * missing, an Arabic reader would then be shown an ENGLISH walkthrough title inside an Arabic page,
 * which reads as a defect in the translation rather than as a missing declaration. The agreement is
 * the claim; each file parsing is the premise.
 */
class DocumentationVideoWalkthroughTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The three shipped declarations, as `category/slug`.
     *
     * A LITERAL AND NOT A QUERY, so that deleting a declaration is a red test rather than a silently
     * smaller run — the same reason `ThemeSectionOrderScreenOffersRealSectionsTest` keeps its
     * `OFFERED` table. {@see self::test_the_literal_matches_the_corpus()} ties it to the library in both
     * directions, so it cannot drift into a fiction either.
     *
     * @var list<string>
     */
    private const DECLARED = [
        'getting-started/create-your-first-store',
        'orders/how-an-order-moves',
        'products/add-a-product',
    ];

    /** Every page this limb renders on. Drives the no-player census. */
    private const PAGES = [
        '/platform/docs',
        '/platform/docs/getting-started/create-your-first-store',
        '/platform/docs/orders/how-an-order-moves',
        '/platform/docs/products/add-a-product',
    ];

    /** The elements that load and play a remote media resource. See the class docblock. */
    private const PLAYERS = ['iframe', 'video', 'embed', 'object'];

    protected function setUp(): void
    {
        parent::setUp();
        DocumentationLibrary::forget();
    }

    protected function tearDown(): void
    {
        DocumentationLibrary::forget();
        parent::tearDown();
    }

    private function dom(string $html): DOMXPath
    {
        $doc = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        return new DOMXPath($doc);
    }

    private function fetch(string $uri, string $locale): string
    {
        $response = $this->withSession(['LANGUAGE' => $locale])->get($uri);

        $this->assertSame(200, $response->getStatusCode(),
            "PREMISE: `{$uri}` does not answer 200 in `{$locale}`, so nothing below measures a page.");

        return $response->getContent();
    }

    /** The walkthrough card of an article page, or null when the page renders none. */
    private function card(string $html, string $slug): ?DOMElement
    {
        $nodes = $this->dom($html)->query('//div[@role="group"][@aria-labelledby="ss-docs-video-' . $slug . '"]');

        return $nodes->length === 0 ? null : $nodes->item(0);
    }

    /* ---------------------------------------------------------------------------------------------
     * PREMISES
     * ------------------------------------------------------------------------------------------- */

    #[Test]
    public function test_the_literal_matches_the_corpus(): void
    {
        foreach (['en', 'ar'] as $locale) {
            $ids = array_map(
                static fn (array $a) => $a['category'] . '/' . $a['slug'],
                DocumentationLibrary::videos($locale)
            );
            sort($ids);

            $this->assertSame(self::DECLARED, $ids,
                "the `{$locale}` corpus does not declare the walkthroughs this file names. Either a "
                . 'declaration was added or removed without updating `DECLARED`, or a shipped one '
                . 'stopped parsing.');
        }
    }

    #[Test]
    public function test_the_corpus_declares_its_walkthroughs_in_both_locales(): void
    {
        $perLocale = [];

        foreach (['en', 'ar'] as $locale) {
            foreach (DocumentationLibrary::videos($locale) as $article) {
                $id    = $article['category'] . '/' . $article['slug'];
                $video = $article['video'];

                /* THE PREMISE OF THE SET COMPARISON: each declaration is complete. A title is the
                   only field a card cannot render without, and an empty one would leave a labelled
                   group whose label is the empty string. */
                $this->assertNotSame('', trim((string) $video['title']),
                    "`{$locale}` `{$id}` declares a walkthrough with no title.");
                $this->assertNotSame('', trim((string) $video['summary']),
                    "`{$locale}` `{$id}` declares a walkthrough with no summary, so a reader is "
                    . 'offered a title and nothing that says what it covers.');

                $perLocale[$locale][] = $id;
            }

            sort($perLocale[$locale]);
        }

        $this->assertSame($perLocale['en'], $perLocale['ar'],
            'the two locales disagree about which articles have a walkthrough. An Arabic reader '
            . 'would be shown the English declaration through the article fallback. See the class '
            . 'docblock.');
    }

    #[Test]
    public function test_the_arabic_declarations_are_written_in_arabic(): void
    {
        foreach (DocumentationLibrary::videos('ar') as $article) {
            $id = $article['category'] . '/' . $article['slug'];

            /* NOT A TRANSLATION CHECK — nothing automatic can make that claim, and human linguistic
               acceptance of this Arabic remains outstanding. This is the weaker and checkable one:
               the Arabic file is not serving the English string through the locale fallback. */
            foreach (['title', 'summary'] as $field) {
                $this->assertMatchesRegularExpression('/\p{Arabic}/u', (string) $article['video'][$field],
                    "the Arabic `{$id}` walkthrough `{$field}` carries no Arabic character, so the "
                    . 'declaration is missing from the Arabic file and English is being served.');
            }
        }
    }

    /* ---------------------------------------------------------------------------------------------
     * THE CARD, ON A REAL PAGE, IN BOTH LANGUAGES
     * ------------------------------------------------------------------------------------------- */

    #[Test]
    public function test_the_card_renders_on_every_declaring_article_in_both_locales(): void
    {
        foreach (['en', 'ar'] as $locale) {
            foreach (DocumentationLibrary::videos($locale) as $article) {
                $id   = $article['category'] . '/' . $article['slug'];
                $html = $this->fetch('/platform/docs/' . $id, $locale);
                $card = $this->card($html, $article['slug']);

                $this->assertNotNull($card,
                    "`{$locale}` `{$id}` declares a walkthrough and the article page renders no "
                    . 'card for it.');

                $text = preg_replace('/\s+/u', ' ', (string) $card->textContent);

                $this->assertStringContainsString($article['video']['title'], $text,
                    "the `{$locale}` card for `{$id}` does not show the declared title.");
                $this->assertStringContainsString($article['video']['summary'], $text,
                    "the `{$locale}` card for `{$id}` does not show the declared summary.");

                /* THE LABEL IS THE HEADING AND THE HEADING IS THE TITLE. A labelled group whose
                   `aria-labelledby` points at nothing is announced with no name at all, which is
                   worse than an unlabelled group because the markup claims otherwise. */
                $heading = $this->dom($html)->query('//*[@id="ss-docs-video-' . $article['slug'] . '"]');
                $this->assertSame(1, $heading->length,
                    "the `{$locale}` card for `{$id}` names a label element that does not exist "
                    . 'exactly once.');
                $this->assertSame($article['video']['title'], trim((string) $heading->item(0)->textContent),
                    "the `{$locale}` label element for `{$id}` is not the walkthrough title.");
            }
        }
    }

    #[Test]
    public function test_an_article_with_no_declaration_renders_no_card(): void
    {
        /* The counter-case. Without it, a partial that rendered its card unconditionally — on every
           article, with an empty title — would satisfy every assertion above. */
        $html = $this->fetch('/platform/docs/getting-started/create-your-account', 'en');

        $this->assertNull($this->card($html, 'create-your-account'),
            'an article that declares no walkthrough renders a walkthrough card anyway.');

        foreach (['Walkthrough', 'Video walkthrough'] as $needle) {
            $this->assertStringNotContainsString('>' . $needle . '<', $html,
                "an article with no declaration shows the `{$needle}` badge.");
        }
    }

    #[Test]
    public function test_the_absent_asset_reads_as_a_statement_and_not_as_a_promise(): void
    {
        /* Every shipped declaration is unfilmed today, so this is the state a merchant actually
           meets. It must say the walkthrough is written, and it must not say a video is coming:
           a promise on three help pages is three videos the platform has been read as owing. */
        $html = $this->fetch('/platform/docs/orders/how-an-order-moves', 'en');
        $card = $this->card($html, 'how-an-order-moves');
        $this->assertNotNull($card, 'PREMISE: the card does not render.');

        $text = preg_replace('/\s+/u', ' ', (string) $card->textContent);

        $this->assertStringContainsString('written rather than filmed', $text,
            'the card does not say the walkthrough is written rather than filmed.');
        $this->assertStringContainsString('Walkthrough', $text);
        $this->assertStringNotContainsString('Video walkthrough', $text,
            'a walkthrough with no asset is badged as a video.');

        foreach (['coming soon', 'Coming soon', 'will be', 'shortly'] as $promise) {
            $this->assertStringNotContainsString($promise, $text,
                "the absent-asset line promises an asset (`{$promise}`).");
        }

        /* And nothing to click: with no asset there is no link and no `<time>` to mis-render. */
        $this->assertSame(0, $this->dom($html)
            ->query('//div[@aria-labelledby="ss-docs-video-how-an-order-moves"]//a')->length,
            'the card offers a link while declaring no asset.');
    }

    /* ---------------------------------------------------------------------------------------------
     * THE ONE THAT MUST NEVER BE DELETED
     * ------------------------------------------------------------------------------------------- */

    #[Test]
    public function test_no_documentation_page_embeds_a_player(): void
    {
        foreach (['en', 'ar'] as $locale) {
            foreach (self::PAGES as $uri) {
                $html = $this->fetch($uri, $locale);
                $xpath = $this->dom($html);

                foreach (self::PLAYERS as $element) {
                    $this->assertSame(0, $xpath->query('//' . $element)->length,
                        "`{$uri}` renders a <{$element}> in `{$locale}`. A walkthrough is a declared "
                        . 'reference and never an embed — see the class docblock for the failure '
                        . 'mode this prevents.');
                }
            }
        }
    }

    /* ---------------------------------------------------------------------------------------------
     * THE INDEX
     * ------------------------------------------------------------------------------------------- */

    #[Test]
    public function test_the_index_lists_every_walkthrough_and_links_it_to_its_article(): void
    {
        foreach (['en', 'ar'] as $locale) {
            $html  = $this->fetch('/platform/docs', $locale);
            $xpath = $this->dom($html);

            $section = $xpath->query('//section[@aria-labelledby="ss-docs-walkthroughs"]');
            $this->assertSame(1, $section->length,
                "the `{$locale}` documentation index renders no walkthroughs section.");

            $text = preg_replace('/\s+/u', ' ', (string) $section->item(0)->textContent);

            foreach (DocumentationLibrary::videos($locale) as $article) {
                $id = $article['category'] . '/' . $article['slug'];

                $this->assertStringContainsString($article['video']['title'], $text,
                    "the `{$locale}` index does not list the walkthrough for `{$id}`.");

                /* LINKED TO THE ARTICLE AND NOT TO AN ASSET. The decision recorded in
                   `DocumentationLibrary::videos()` is that a walkthrough belongs to an article
                   rather than to a second library, so the card's destination is the written steps. */
                $href = route('platform.docs.article', [$article['category'], $article['slug']]);
                $this->assertSame(1, $xpath->query(
                    '//section[@aria-labelledby="ss-docs-walkthroughs"]//a[@href="' . $href . '"]')->length,
                    "the `{$locale}` index does not link the `{$id}` walkthrough to its article.");
            }
        }
    }

    #[Test]
    public function test_the_index_renders_no_section_when_nothing_is_declared(): void
    {
        /* EMPTY IS SILENT, not an empty heading. Driven through the view rather than the route,
           because emptying the shipped corpus is not something a test should do to measure a
           branch the controller reaches by passing `[]`. */
        $html = view('platform.docs.index', [
            'locale'     => 'en',
            'categories' => DocumentationLibrary::categories('en'),
            'videos'     => [],
        ])->render();

        $this->assertSame(0, $this->dom($html)
            ->query('//section[@aria-labelledby="ss-docs-walkthroughs"]')->length,
            'the index renders a walkthroughs section with nothing in it.');
        $this->assertStringNotContainsString('ss-docs-walkthroughs', $html);
    }

    #[Test]
    public function test_a_walkthrough_on_an_unpublished_article_is_not_advertised(): void
    {
        /* A REAL FILE, because the gate is in the library's own reading of the corpus and nothing
           short of a file exercises it. The operative filter is `DocumentationLibrary::published()`,
           which drops the article before `videos()` ever sees it; `videos()` re-checks the status
           itself, so this passes while either holds and fails if both go. */
        $path = base_path('resources/docs/en/13-support/99-walkthrough-fixture.md');
        $this->assertFileDoesNotExist($path, 'PREMISE: the fixture path is already taken.');

        file_put_contents($path, implode("\n", [
            '---',
            'title: Fixture, unpublished',
            'order: 99',
            'summary: A fixture for DocumentationVideoWalkthroughTest.',
            'updated: 2026-12-06',
            'status: draft',
            'video: A walkthrough nobody approved | 2:00 | It must not reach a reader.',
            '---',
            '',
            '## Not for readers',
            '',
            'This file is written and deleted by a test.',
            '',
        ]));

        try {
            DocumentationLibrary::forget();

            $titles = array_map(
                static fn (array $a) => $a['video']['title'],
                DocumentationLibrary::videos('en')
            );

            $this->assertNotContains('A walkthrough nobody approved', $titles,
                'a draft article\'s walkthrough is offered to readers.');

            $html = $this->fetch('/platform/docs', 'en');
            $this->assertStringNotContainsString('A walkthrough nobody approved', $html,
                'the documentation index advertises a draft article\'s walkthrough.');
        } finally {
            @unlink($path);
            DocumentationLibrary::forget();
        }

        /* THE FIXTURE WAS REACHABLE, or the assertions above proved nothing. With the file present
           and published the library must see it — measured by writing it a second time as
           `published`, which is the only way to tell "filtered" from "never read". */
        file_put_contents($path, implode("\n", [
            '---',
            'title: Fixture, published',
            'order: 99',
            'summary: A fixture for DocumentationVideoWalkthroughTest.',
            'updated: 2026-12-06',
            'status: published',
            'video: A walkthrough nobody approved | 2:00 | It must not reach a reader.',
            '---',
            '',
            '## Reachable',
            '',
            'This file is written and deleted by a test.',
            '',
        ]));

        try {
            DocumentationLibrary::forget();

            $titles = array_map(
                static fn (array $a) => $a['video']['title'],
                DocumentationLibrary::videos('en')
            );

            $this->assertContains('A walkthrough nobody approved', $titles,
                'PREMISE: the library does not read the fixture at all, so the draft case above '
                . 'passed for the wrong reason.');
        } finally {
            @unlink($path);
            DocumentationLibrary::forget();
        }
    }

    /* ---------------------------------------------------------------------------------------------
     * THE LENGTH — DRIVEN THROUGH THE PARTIAL. See the class docblock.
     * ------------------------------------------------------------------------------------------- */

    #[Test]
    public function test_the_length_renders_as_a_machine_duration_and_a_human_one(): void
    {
        $record = DocumentationVideo::parse(
            'A filmed walkthrough | 1:02:03 | What it covers. | https://videos.example.test/a'
        );

        $html = view('platform.docs._video', ['video' => $record, 'articleId' => 'fixture'])->render();
        $xpath = $this->dom($html);

        $time = $xpath->query('//time');
        $this->assertSame(1, $time->length, 'the card renders no <time> element for a declared length.');
        $this->assertSame('PT1H2M3S', $time->item(0)->getAttribute('datetime'),
            'the machine value is not the canonical ISO duration.');

        /* `<bdi>` AND NOT `dir="ltr"`: a clock value is a run of neutral characters the bidi
           algorithm may reorder inside an Arabic line, and `<bdi>` resolves its direction from its
           own content, which is correct in both languages rather than correct in one. */
        $bdi = $xpath->query('//time/bdi');
        $this->assertSame(1, $bdi->length, 'the visible clock value is not isolated with <bdi>.');
        $this->assertSame('1:02:03', trim((string) $bdi->item(0)->textContent));
        $this->assertStringNotContainsString('dir="ltr"', $html,
            'the card forces LTR on a value that must resolve its own direction.');

        /* AND WITH AN ASSET IT IS A LINK, NOT A PLAYER — the same claim the page-wide census makes,
           asserted here on the only path that has a URL at all. */
        foreach (self::PLAYERS as $element) {
            $this->assertSame(0, $xpath->query('//' . $element)->length,
                "a declaration WITH an asset renders a <{$element}>.");
        }

        $link = $xpath->query('//a[@href="https://videos.example.test/a"]');
        $this->assertSame(1, $link->length, 'a declaration with an asset renders no link to it.');
        $this->assertSame('noopener noreferrer', $link->item(0)->getAttribute('rel'),
            'the third-party link does not deny the target a handle on this window.');

        /* THE ACCESSIBLE NAME CARRIES THE TITLE, so a listing of walkthroughs is not nine links
           called "Watch the walkthrough". */
        $this->assertStringContainsString('A filmed walkthrough',
            (string) $link->item(0)->textContent,
            'the link\'s accessible name does not name the walkthrough.');

        /* AND THE BADGE TELLS THE TRUTH IN THIS DIRECTION TOO. */
        $this->assertStringContainsString('Video walkthrough', $html,
            'a declaration with an asset is not badged as a video.');
    }

    #[Test]
    public function test_a_mistyped_length_loses_the_time_element_and_keeps_the_card(): void
    {
        /* A reader came for the help. A duration nobody can parse must not take the walkthrough
           down with it, and it must not emit an empty `datetime`, which no parser accepts. */
        $record = DocumentationVideo::parse('A walkthrough | about ten minutes | What it covers.');

        $html = view('platform.docs._video', ['video' => $record, 'articleId' => 'fixture'])->render();
        $xpath = $this->dom($html);

        $this->assertSame(1, $xpath->query('//div[@role="group"]')->length,
            'a mistyped duration takes the whole card down.');
        $this->assertSame(0, $xpath->query('//time')->length,
            'a mistyped duration renders a <time> element anyway.');
        $this->assertStringNotContainsString('datetime=""', $html);
        $this->assertStringContainsString('A walkthrough', $html);
    }

    #[Test]
    public function test_the_card_escapes_a_declaration_rather_than_trusting_it(): void
    {
        /* The corpus is operator-written, but it is a file a delegate edits and the renderer is the
           only place that can be sure. `{{ }}` is the claim; this is the measurement. */
        $record = DocumentationVideo::parse('<script>x</script> | 1:00 | <b>bold</b> & raw.');

        $html = view('platform.docs._video', ['video' => $record, 'articleId' => 'fixture'])->render();

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<b>bold</b>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }
}
