<?php

namespace Tests\Feature\Documentation;

use App\Support\Docs\DocumentationLibrary;
use App\Support\Docs\DocumentationVideo;
use App\Support\Help\ContextualHelp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `SUPPORT-001`'s VIDEO LIMB — THE WALKTHROUGH, END TO END, IN BOTH LANGUAGES.
 * =================================================================================================
 *
 * The requirement names five things and the traceability row measured videos as *"no table, model
 * or route anywhere"*. Its gap (c) asked which phase owns videos and the knowledge base, because
 * both overlap Phase 03's Documentation Centre. **Decided 2026-12-06 as REUSE** — the centre owns
 * the corpus, Phase 06's support surfaces own the merchant's path to it, and a video is a PROPERTY
 * OF AN ARTICLE rather than a second library. `DocumentationVideo`'s header carries the whole
 * argument, including the privacy decision that an external video is a named LINK and never an
 * embedded third-party player.
 *
 * DRIVEN BY FIXTURES AND NOT BY THE CORPUS, which is the trap `DocumentationReleaseLabelTest`
 * records and this limb walks straight into: no shipped article declares a video today, so a test
 * that iterated the corpus looking for one would iterate an empty set, pass, and keep passing on
 * the day the parse broke. The fixtures write real files into the real tree, read them through the
 * real parser and the real routes, and are removed again. The corpus is measured separately, as a
 * COUNT with a message rather than as a requirement — there is nothing dishonest about a capability
 * with no content yet, and a test that demanded content would be demanding that somebody invent a
 * video.
 *
 * WHY A FEATURE TEST AND NOT ONLY A UNIT ONE. Every one of this project's "a controller and a table
 * is not a finished feature" conditions is a rendered-page question: is the badge in the LISTING so
 * a merchant can find the walkthrough, is it in the IN-PANEL help screen, does the Arabic page say
 * it in Arabic with the English absent, and is the external case a link rather than an `<iframe>`.
 * None of those can be asked of the parser.
 */
class ArticleVideoWalkthroughTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\StripsSourceComments;

    /** Written here and removed in `tearDown`; the name is distinctive on purpose. */
    private const FIXTURE_DIR = 'resources/docs';

    private const FIXTURE_CATEGORY = '13-support';

    private const FIXTURE_FILE = '97-video-walkthrough-fixture.md';

    private const FIXTURE_SLUG = 'video-walkthrough-fixture';

    protected function setUp(): void
    {
        parent::setUp();
        DocumentationLibrary::forget();
    }

    protected function tearDown(): void
    {
        /* A leaked fixture breaks `DocumentationLibraryTest`'s bilingual parity case in a way that
           reads as somebody else's fault, so both locales are cleaned up unconditionally. */
        foreach (DocumentationLibrary::LOCALES as $locale) {
            @unlink(base_path(self::FIXTURE_DIR . '/' . $locale . '/' . self::FIXTURE_CATEGORY . '/' . self::FIXTURE_FILE));
        }

        DocumentationLibrary::forget();

        parent::tearDown();
    }

    /**
     * Writes the fixture article into BOTH locales — an article is a bilingual pair in this corpus
     * and a one-sided fixture would trip the parity case rather than measure anything here.
     *
     * @param  array<string, string>  $extraByLocale  front-matter lines, per locale
     */
    private function fixture(array $extraByLocale): void
    {
        $titles = ['en' => 'Video Walkthrough Fixture', 'ar' => 'مادة شرح بالفيديو'];

        foreach (DocumentationLibrary::LOCALES as $locale) {
            $path = base_path(self::FIXTURE_DIR . '/' . $locale . '/' . self::FIXTURE_CATEGORY . '/' . self::FIXTURE_FILE);

            file_put_contents($path, "---\ntitle: " . $titles[$locale] . "\norder: 97\n"
                . "summary: A fixture.\nupdated: 2026-12-06\nstatus: published\n"
                . ($extraByLocale[$locale] ?? '') . "\n---\n\n## Fixture Heading\n\nFixture body.\n");
        }

        DocumentationLibrary::forget();
    }

    private function article(string $locale = 'en'): ?array
    {
        return DocumentationLibrary::article($locale, 'support', self::FIXTURE_SLUG);
    }

    /* ===================================================================== the parse and its refusals */

    #[Test]
    public function a_first_party_path_is_playable_in_place(): void
    {
        $this->fixture(['en' => "video: /storage/docs/videos/first-order.mp4\nvideo_label: Packing your first order",
                        'ar' => "video: /storage/docs/videos/first-order.mp4\nvideo_label: تجهيز أول طلب"]);

        $article = $this->article();

        $this->assertNotNull($article, 'PREMISE: the fixture did not parse, so nothing below measures the video.');
        $this->assertTrue(DocumentationVideo::isPresent($article['video']));
        $this->assertTrue(DocumentationVideo::isPlayable($article['video']),
            'a path on this application\'s own origin must be playable in place -- that is the '
            . 'whole point of the first-party form, because no third party is contacted at all.');
        $this->assertSame('video/mp4', DocumentationVideo::mimeTypeOf($article['video']));
        $this->assertSame('Packing your first order', $article['video']['label']);
    }

    #[Test]
    public function an_https_address_is_offered_as_a_named_link_and_never_as_an_embed(): void
    {
        $this->fixture(['en' => 'video: https://videos.example.com/walkthroughs/orders',
                        'ar' => 'video: https://videos.example.com/walkthroughs/orders']);

        $video = $this->article()['video'];

        $this->assertSame(DocumentationVideo::KIND_EXTERNAL, $video['kind']);
        $this->assertFalse(DocumentationVideo::isPlayable($video),
            'an address on another origin must NOT be marked playable: rendering it in place would '
            . 'be the third-party embed this limb refuses.');
        $this->assertSame('videos.example.com', $video['host'],
            'the host is what the link NAMES, so a reader knows where they are being sent before '
            . 'they go.');
    }

    /**
     * THE REFUSALS, EACH ONE A REASON RATHER THAN A STYLE RULE.
     *
     * `http://` downgrades a reader to cleartext from a help page. `//host/x` is protocol-relative:
     * its scheme is whatever the page happens to be, so treating it as a local path would serve
     * another origin's bytes as ours. `javascript:` and `data:` are the obvious ones. A path with no
     * video extension is a link to a page, and a `..` segment is a traversal shape that has no
     * business in a corpus file. A single-label host would make the link read "watch on localhost".
     *
     * @return array<string, array{string}>
     */
    public static function refusedAddresses(): array
    {
        return [
            'cleartext http' => ['http://videos.example.com/x.mp4'],
            'protocol relative' => ['//videos.example.com/x.mp4'],
            'javascript scheme' => ['javascript:alert(1)'],
            'data scheme' => ['data:video/mp4;base64,AAAA'],
            'a local path that is not a video' => ['/storage/docs/videos/first-order'],
            'a local path with a traversal segment' => ['/storage/../../etc/passwd.mp4'],
            'a host with no dot' => ['https://localhost/x.mp4'],
            'an address with a quote in it' => ['/storage/a".mp4'],
        ];
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('refusedAddresses')]
    public function an_unusable_address_yields_no_video_and_still_serves_the_article(string $address): void
    {
        $this->fixture(['en' => 'video: ' . $address, 'ar' => 'video: ' . $address]);

        $article = $this->article();

        $this->assertNotNull($article,
            'THE ARTICLE MUST STILL BE THERE. A reader came for the text; refusing to serve working '
            . 'help because a video address is unusable would be the cure being worse than the '
            . 'disease, which is the default `DocumentationAudience` argues for too.');
        $this->assertSame([], $article['video'],
            'an unusable video address produced a video anyway: ' . $address);

        $response = $this->get('/platform/docs/support/' . self::FIXTURE_SLUG);
        $response->assertStatus(200);
        $response->assertDontSee($address, false);
    }

    /* ============================================================================ the rendered page */

    #[Test]
    public function the_article_page_plays_a_first_party_walkthrough_and_says_the_prose_covers_it(): void
    {
        $this->fixture(['en' => "video: /storage/docs/videos/first-order.mp4\nvideo_label: Packing your first order",
                        'ar' => "video: /storage/docs/videos/first-order.mp4\nvideo_label: تجهيز أول طلب"]);

        $html = $this->withSession(['LANGUAGE' => 'en'])
            ->get('/platform/docs/support/' . self::FIXTURE_SLUG)->getContent();

        $this->assertStringContainsString('<video class="ss-ps-video" controls preload="metadata"', $html,
            'the walkthrough is not rendered as a player at all.');
        $this->assertStringNotContainsString('autoplay', $html,
            'a help video that starts by itself talks over a screen reader and spends a '
            . 'merchant\'s mobile data before they have chosen to watch.');
        $this->assertStringContainsString('type="video/mp4"', $html,
            'the source declares no type, so the browser must sniff the bytes.');
        $this->assertStringContainsString(__('Video walkthrough'), $html);
        $this->assertStringContainsString('Packing your first order', $html);
        $this->assertStringContainsString(__('Everything in the video is also written below.'), $html,
            'a walkthrough with no transcript is unusable for a deaf reader; the article IS the '
            . 'text alternative and the page has to say so.');
        $this->assertStringContainsString(__('Download the video'), $html,
            'a browser that cannot play the file would otherwise get a blank rectangle with no way '
            . 'out of it.');
    }

    #[Test]
    public function the_article_page_never_embeds_a_third_party_player(): void
    {
        $this->fixture(['en' => 'video: https://videos.example.com/walkthroughs/orders',
                        'ar' => 'video: https://videos.example.com/walkthroughs/orders']);

        $html = $this->withSession(['LANGUAGE' => 'en'])
            ->get('/platform/docs/support/' . self::FIXTURE_SLUG)->getContent();

        $this->assertStringNotContainsString('<iframe', $html,
            'AN EMBED SENDS THIS READER\'S ADDRESS AND THAT HOST\'S COOKIES TO A THIRD PARTY from '
            . 'inside a help page. Whether this product shares its readers with a video platform is '
            . 'an owner decision about data and nobody has taken it.');
        $this->assertStringNotContainsString('<video', $html,
            'another origin\'s file must not be played in place either: the browser still fetches '
            . 'it from that host on page view, which is the same disclosure by another element.');
        $this->assertStringContainsString('videos.example.com', $html,
            'the link does not name the host, so leaving is not an informed act.');
        $this->assertStringContainsString('rel="noopener noreferrer"', $html);
        $this->assertStringContainsString(__('Opens in a new tab on another website.'), $html);
    }

    #[Test]
    public function an_article_with_no_video_renders_no_player_and_no_badge(): void
    {
        $this->fixture(['en' => 'related:', 'ar' => 'related:']);

        $html = $this->withSession(['LANGUAGE' => 'en'])
            ->get('/platform/docs/support/' . self::FIXTURE_SLUG)->getContent();

        $this->assertStringNotContainsString(__('Video walkthrough'), $html);
        $this->assertStringNotContainsString('ss-ps-video', $html);

        $listing = $this->withSession(['LANGUAGE' => 'en'])->get('/platform/docs/support')->getContent();

        $this->assertStringContainsString('Video Walkthrough Fixture', $listing,
            'PREMISE: the fixture is not in the listing, so the badge assertion below is vacuous.');
        $this->assertStringNotContainsString(__('Walkthrough') . '</span>', $listing,
            'a badge was drawn for an article with no video.');
    }

    #[Test]
    public function the_arabic_page_says_it_in_arabic_and_not_in_english(): void
    {
        $this->fixture(['en' => "video: /storage/docs/videos/first-order.mp4\nvideo_label: Packing your first order",
                        'ar' => "video: /storage/docs/videos/first-order.mp4\nvideo_label: تجهيز أول طلب"]);

        $html = $this->withSession(['LANGUAGE' => 'ar'])
            ->get('/platform/docs/support/' . self::FIXTURE_SLUG)->getContent();

        $this->assertStringContainsString('dir="rtl"', $html, 'PREMISE: the Arabic page is not RTL.');
        $this->assertStringContainsString('شرح بالفيديو', $html,
            'the Arabic page does not carry the Arabic heading, so a missing key is rendering the '
            . 'English one.');
        $this->assertStringNotContainsString('Video walkthrough', $html,
            'THE DIRECTION THAT CAN ACTUALLY FAIL: `__()` returns its key when a translation is '
            . 'missing, and the key here IS the English sentence, so English on the Arabic page is '
            . 'what a missing entry looks like.');
        $this->assertStringContainsString('تجهيز أول طلب', $html,
            'the Arabic article\'s own label is not on the page, so the label is being read from '
            . 'the English file.');
    }

    /* ======================================================================= discoverability */

    #[Test]
    public function both_centre_listings_badge_an_article_that_has_a_walkthrough(): void
    {
        $this->fixture(['en' => 'video: /storage/docs/videos/first-order.mp4',
                        'ar' => 'video: /storage/docs/videos/first-order.mp4']);

        foreach (['/platform/docs', '/platform/docs/support'] as $url) {
            $html = $this->withSession(['LANGUAGE' => 'en'])->get($url)->getContent();

            $this->assertStringContainsString('Video Walkthrough Fixture', $html,
                "PREMISE: the fixture is not listed on {$url}.");
            $this->assertStringContainsString(__('Walkthrough') . '</span>', $html,
                "a merchant browsing {$url} cannot tell which article has a walkthrough, so the "
                . 'video limb is only discoverable by opening articles one at a time.');
        }
    }

    /**
     * THE IN-PANEL PATH, which is the half that makes this Phase 06's rather than Phase 03's.
     *
     * `ContextualHelp::hasVideo()` is asked per article rather than read off the row, because that
     * row's key list is a shipped API contract the Flutter app reads. The badge therefore reaches
     * the web panel without moving that contract — recorded in that method and as a parity item.
     */
    #[Test]
    public function the_in_panel_help_question_answers_for_a_real_corpus_id(): void
    {
        $this->fixture(['en' => 'video: /storage/docs/videos/first-order.mp4',
                        'ar' => 'video: /storage/docs/videos/first-order.mp4']);

        $this->assertTrue(ContextualHelp::hasVideo('support/' . self::FIXTURE_SLUG, 'en'),
            'the in-panel help screen cannot see a walkthrough that the centre is showing.');
        $this->assertTrue(ContextualHelp::hasVideo('support/' . self::FIXTURE_SLUG, 'ar'),
            'the Arabic reader is not offered a walkthrough the Arabic article declares.');

        $this->assertFalse(ContextualHelp::hasVideo('support/your-customers-tickets', 'en'),
            'an article with no video is reported as having one, so the badge would be drawn on '
            . 'every row.');
        $this->assertFalse(ContextualHelp::hasVideo('not-a-category/not-an-article', 'en'));
        $this->assertFalse(ContextualHelp::hasVideo('malformed-id', 'en'),
            'an id with no category must answer false rather than throwing: this is called from a '
            . 'view, where an exception is a blank help screen.');
    }

    /**
     * THE IN-PANEL SCREEN DRAWS IT, ASKED AT THE LEVEL OF THE TEMPLATE AND NOT OF A RENDER — AND
     * THE REASON IS A MEASUREMENT, NOT CONVENIENCE.
     *
     * The help screen lists only the articles `ContextualHelp::SURFACES` maps, and that map is a
     * class constant naming shipped article ids. A fixture article cannot be in it, and no shipped
     * article declares a video yet, so a rendered assertion would be vacuous today and would stay
     * vacuous silently — the same trap the corpus case below is written around. The template is
     * therefore read directly, comments stripped, which is exactly how `ContextualHelpScreenTest`
     * holds this same view to its surface headings.
     *
     * BOTH LISTS, because the screen has two — "Help for this screen" and "All guides" — and a
     * badge in one of them is a merchant who finds the walkthrough only if they arrived from the
     * right page.
     */
    #[Test]
    public function the_in_panel_help_screen_draws_the_badge_in_both_of_its_lists(): void
    {
        $source = $this->sourceWithoutComments('resources/views/help/index.blade.php');

        $this->assertSame(2, substr_count($source, 'ContextualHelp::hasVideo('), sprintf(
            'the in-panel help screen asks about walkthroughs %d time(s); it has TWO lists of '
            . 'articles and both need the badge, or a merchant finds a walkthrough only when they '
            . 'arrive from the right screen.',
            substr_count($source, 'ContextualHelp::hasVideo(')
        ));

        $this->assertStringContainsString("{{ __('Walkthrough') }}", $source,
            'the badge label is not a translated literal on this screen, so an Arabic merchant '
            . 'reads an English word -- or, if the key is built by concatenation, the key itself.');
    }

    /**
     * THE API CONTRACT IS DELIBERATELY UNCHANGED, and asserting that is what stops the parity item
     * from being closed by accident instead of on purpose.
     */
    #[Test]
    public function the_flutter_help_contract_has_not_gained_a_video_key(): void
    {
        $articles = ContextualHelp::articlesForSurface('support', 'en');

        $this->assertNotSame([], $articles, 'PREMISE: the support surface resolved no articles.');

        $this->assertSame(
            ['id', 'title', 'summary', 'url', 'locale', 'is_fallback'],
            array_keys($articles[0]),
            'The shape the Flutter app reads has changed. That is a shipped API contract '
            . '(`SupportHelpEndpointContractTest` asserts it with assertSame and the app compiles '
            . 'the names in), so adding `has_video` here is an owner-facing compatibility decision '
            . 'and not a side effect of a web badge. If this is deliberate, move the contract test '
            . 'and the app together.'
        );
    }

    /**
     * THE CORPUS, AS A COUNT WITH A MESSAGE AND NOT AS A REQUIREMENT.
     *
     * No shipped article declares a video today: the capability is engineering's and the content is
     * editorial, and a test that demanded content would be demanding somebody invent a walkthrough.
     * This case exists so the day content arrives, it arrives having been PARSED — a declared
     * address that `DocumentationVideo` refuses would otherwise be a badge that never appears and
     * nobody investigates.
     */
    #[Test]
    public function every_video_the_corpus_declares_is_usable(): void
    {
        $declared = 0;
        $broken = [];

        foreach (DocumentationLibrary::LOCALES as $locale) {
            foreach (DocumentationLibrary::articles($locale) as $article) {
                $meta = DocumentationLibrary::readFrontMatter(
                    (string) DocumentationLibrary::pathOf($locale, $article['category'], $article['slug'])
                );

                if ($meta === null || trim((string) ($meta[DocumentationVideo::KEY] ?? '')) === '') {
                    continue;
                }

                $declared++;

                if (! DocumentationVideo::isPresent(DocumentationVideo::of($meta))) {
                    $broken[] = $locale . ' ' . $article['id'] . ': ' . $meta[DocumentationVideo::KEY];
                }
            }
        }

        $this->assertSame([], $broken, sprintf(
            "These articles declare a video address this product refuses, so the badge will never "
            . "appear and the walkthrough is invisible:\n  %s\n"
            . 'See DocumentationVideo for the two accepted forms and why every other one is '
            . 'refused.',
            implode("\n  ", $broken)
        ));

        $this->addToAssertionCount(1);

        if ($declared === 0) {
            /* Said out loud rather than skipped: a skip in a required suite is a declared outcome
               in this project, and the honest state is "the plumbing is built, the content is
               editorial". The fixtures above prove the mechanism without it. */
            $this->assertTrue(true, 'No shipped article declares a video yet.');
        }
    }
}
