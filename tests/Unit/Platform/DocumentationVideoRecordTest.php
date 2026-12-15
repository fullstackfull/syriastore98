<?php

namespace Tests\Unit\Platform;

use App\Support\Docs\DocumentationVideo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `SUPPORT-001` gap (c) — THE WALKTHROUGH RECORD'S GRAMMAR.
 * =================================================================================================
 *
 * The obligation is §06-F's «...وقاعدة المعرفة والفيديوهات» — *a knowledge base and videos*. The
 * knowledge-base half of gap (c) was answered by measurement (it is this corpus, and it exists);
 * this is the videos half, and `App\Support\Docs\DocumentationVideo` holds the decision: a video is
 * a **declared reference and never an embed**.
 *
 * THIS FILE OWNS THE PARSE AND NOTHING ELSE. The rendered pages, the corpus census and the absence
 * of every embedding element are `DocumentationVideoWalkthroughTest`'s — a second copy of either
 * claim would be the duplicated-figure hazard `CLAUDE.md` §3 records.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT COULD GO WRONG HERE THAT A HAPPY-PATH TEST WOULD NOT SEE
 * -------------------------------------------------------------------------------------------------
 *
 *   1. **LENIENCY IN THE WRONG DIRECTION.** The library empties a malformed field and keeps the
 *      article, because a reader came for the help and refusing to serve it over a typo in a label
 *      is the cure being worse than the disease. That is right for a duration and WRONG for a
 *      title: a card with no title is a box with a duration in it. Both directions are asserted —
 *      a bad duration keeps the card, a missing title is not a declaration at all.
 *   2. **A DURATION THAT PARSES AND IS NOT A TIME.** `99:99` matches a naive `\d+:\d+`, and `1:2`
 *      is not a clock value. Seconds over 59, minutes over 59 in the three-part form, and a
 *      one-digit seconds field are all refused by name below.
 *   3. **AN `http` URL SILENTLY ACCEPTED.** A plain-HTTP reference on a page served over TLS is a
 *      mixed-content warning in the merchant's browser and an invitation to tamper with the one
 *      asset they were told to trust. It must degrade to "no asset", not to "an asset over http".
 *      `javascript:` is in the same case and is asserted separately, because that one is a defect
 *      with a victim rather than a warning.
 *   4. **THE SEPARATOR INSIDE REAL PROSE.** Both locales' summaries contain a colon, and the
 *      front-matter parser splits a line on its FIRST colon only — so a summary reading
 *      *"From start to finish: the name, ..."* must survive intact. Driven with the real Arabic and
 *      English records this slice ships, not with fixtures shaped to pass.
 */
class DocumentationVideoRecordTest extends TestCase
{
    /* ============================================================================= the happy path */

    #[Test]
    public function test_a_full_record_parses_into_its_four_parts(): void
    {
        $video = DocumentationVideo::parse(
            'Opening a shop | 6:40 | Start to finish. | https://videos.example.test/open-a-shop'
        );

        $this->assertTrue($video['declared']);
        $this->assertSame('Opening a shop', $video['title']);
        $this->assertSame('6:40', $video['duration']);
        $this->assertSame(400, $video['seconds']);
        $this->assertSame('Start to finish.', $video['summary']);
        $this->assertSame('https://videos.example.test/open-a-shop', $video['url']);
        $this->assertTrue(DocumentationVideo::hasAsset($video));
        $this->assertSame('PT6M40S', DocumentationVideo::isoDuration($video));
    }

    /**
     * THE SHAPE EVERY SHIPPED DECLARATION ACTUALLY HAS: a title, an EMPTY duration and a summary.
     *
     * A length is a property of a recording, so stating one for a recording nobody has made would
     * be inventing a fact — the reasoning is in the class docblock. The empty middle field is
     * therefore the normal case rather than an edge case, and `hasAsset()` being false is what the
     * card branches on to say so in plain words.
     */
    #[Test]
    public function test_the_shipped_shape_declares_a_walkthrough_with_no_asset_and_no_length(): void
    {
        $video = DocumentationVideo::parse('Putting your first product on the shelf | | One product, end to end.');

        $this->assertTrue($video['declared'], 'a title and a summary are a declaration');
        $this->assertSame('Putting your first product on the shelf', $video['title']);
        $this->assertSame('', $video['duration'], 'no length is claimed where there is no recording');
        $this->assertSame(0, $video['seconds']);
        $this->assertSame('One product, end to end.', $video['summary']);
        $this->assertSame('', $video['url']);
        $this->assertFalse(DocumentationVideo::hasAsset($video),
            'there is nothing to watch, so the card must not offer a link');
        $this->assertSame('', DocumentationVideo::isoDuration($video),
            'an empty `datetime` attribute is worse than no `<time>` element: no parser accepts it');
    }

    /* ====================================================== (1) leniency, in both directions */

    #[Test]
    public function test_an_unreadable_duration_keeps_the_card(): void
    {
        $video = DocumentationVideo::parse('A walkthrough | four minutes | What you will see.');

        $this->assertTrue($video['declared'],
            'a mistyped duration must not hide a walkthrough: the reader came for the help, and '
            . 'this is the same call `DocumentationLibrary` makes for a mistyped `updated`');
        $this->assertSame('', $video['duration']);
        $this->assertSame('What you will see.', $video['summary']);
    }

    #[Test]
    public function test_a_record_with_no_title_is_not_a_declaration(): void
    {
        foreach (['', '   ', ' | 4:20 | A summary.', '|||'] as $record) {
            $video = DocumentationVideo::parse($record);

            $this->assertFalse($video['declared'],
                "`{$record}` was read as a declaration. A card with no title is a box with a "
                . 'duration in it, which tells a reader nothing and looks like a defect — the same '
                . 'reason a file with no `title` is invisible to the library.');
            $this->assertSame('', $video['title']);
            $this->assertFalse(DocumentationVideo::hasAsset($video));
        }
    }

    #[Test]
    public function test_an_article_that_declares_nothing_gets_the_undeclared_record(): void
    {
        $video = DocumentationVideo::of(['title' => 'Some article', 'status' => 'published']);

        $this->assertFalse($video['declared'],
            'every article gets a record so the view needs no isset(); an article with no `video` '
            . 'key must get the UNDECLARED one.');
        $this->assertSame(['declared', 'title', 'duration', 'seconds', 'summary', 'url'],
            array_keys($video),
            'the undeclared record must have the same keys as a declared one, or the view and the '
            . 'index section need two shapes of guard.');
    }

    /* ================================================== (2) a duration that is not a clock value */

    public static function durations(): array
    {
        return [
            'minutes and seconds' => ['4:20', '4:20', 260],
            'two-digit minutes' => ['12:05', '12:05', 725],
            'hours' => ['1:02:03', '1:02:03', 3723],
            'long minutes with no hour' => ['90:00', '90:00', 5400],
            'zero' => ['0:00', '0:00', 0],
            'seconds over 59' => ['4:60', '', 0],
            'seconds at 99' => ['99:99', '', 0],
            'minutes over 59 in the hour form' => ['1:60:00', '', 0],
            'single-digit seconds' => ['1:2', '', 0],
            'three-digit seconds' => ['4:200', '', 0],
            'a bare number' => ['240', '', 0],
            'prose' => ['four minutes', '', 0],
            'empty' => ['', '', 0],
            'negative' => ['-4:20', '', 0],
        ];
    }

    #[Test]
    #[DataProvider('durations')]
    public function test_the_duration_grammar_is_a_clock_value(string $given, string $expected, int $seconds): void
    {
        $this->assertSame($expected, DocumentationVideo::duration($given),
            "`{$given}` parsed to something other than `{$expected}`.");
        $this->assertSame($seconds, DocumentationVideo::seconds($given),
            "`{$given}`'s seconds value is wrong, so the `<time datetime>` attribute would be too.");
    }

    /**
     * THE MACHINE VALUE IS NORMALISED AND THE VISIBLE ONE IS NOT, which a first draft of this case
     * got backwards and the run said so.
     *
     * It expected `90:00` to give `PT90M0S`, mirroring the text. It gives `PT1H30M0S`, because
     * `isoDuration()` is built from the SECONDS and ISO-8601 carries the hour — and that is the
     * better answer: a `<time datetime>` is read by a parser, which wants a canonical duration,
     * while the visible `90:00` is what a reader writing it down would recognise. The two audiences
     * of a `<time>` element want different things, which is the same split the freshness label
     * already makes for `updated`. The expectation was wrong, not the code.
     */
    #[Test]
    public function test_the_machine_duration_is_canonical_where_the_visible_one_is_literal(): void
    {
        $this->assertSame('PT4M20S', DocumentationVideo::isoDuration(DocumentationVideo::parse('T | 4:20')));
        $this->assertSame('PT1H2M3S', DocumentationVideo::isoDuration(DocumentationVideo::parse('T | 1:02:03')));

        $ninety = DocumentationVideo::parse('T | 90:00');
        $this->assertSame('90:00', $ninety['duration'], 'the visible value stays as it was written');
        $this->assertSame('PT1H30M0S', DocumentationVideo::isoDuration($ninety),
            'the attribute must be a canonical ISO duration, so 90 minutes carries its hour');

        $this->assertSame('', DocumentationVideo::isoDuration(DocumentationVideo::parse('T | 0:00')),
            'a zero-length recording is not a length; an empty attribute is what this prevents');
    }

    /* ========================================================= (3) the url, and what it refuses */

    #[Test]
    public function test_only_an_https_url_counts_as_an_asset(): void
    {
        $refused = [
            'http://videos.example.test/x' => 'plain HTTP is a mixed-content warning on a TLS page',
            'javascript:alert(1)' => 'a script URL is a defect with a victim, not a warning',
            'data:text/html;base64,PHA+' => 'a data URL is the same class',
            '//videos.example.test/x' => 'a protocol-relative URL inherits whatever the page had',
            'videos.example.test/x' => 'a bare host is not a URL',
            'HTTPS:/broken' => 'the scheme alone is not enough',
            'https://' => 'a scheme with no host',
        ];

        foreach ($refused as $url => $why) {
            $video = DocumentationVideo::parse('A walkthrough | 4:20 | Summary. | ' . $url);

            $this->assertSame('', $video['url'], "`{$url}` was accepted as an asset: {$why}.");
            $this->assertFalse(DocumentationVideo::hasAsset($video),
                "`{$url}` made `hasAsset()` true, so the card would render a link to it.");
            $this->assertTrue($video['declared'],
                "`{$url}` hid the whole walkthrough. A bad URL must degrade the card to its honest "
                . 'state, not remove the title and summary a reader can still use.');
        }

        /*
         * AN UPPERCASE SCHEME IS THE SAME SCHEME AND IS ACCEPTED, pinned here because the refusal
         * list above is a case-insensitive test and a reader could reasonably expect either answer.
         * The value is returned as written: a URL's scheme is case-insensitive to every browser, so
         * rewriting it would be a cosmetic change to a merchant-visible link for no gain.
         */
        $upper = DocumentationVideo::parse('A | 4:20 | S. | HTTPS://videos.example.test/x');

        $this->assertSame('HTTPS://videos.example.test/x', $upper['url'],
            'an uppercase scheme is the same scheme and must not be dropped as "not https"');
        $this->assertTrue(DocumentationVideo::hasAsset($upper));
    }

    /* ============================================ (4) the separator inside the prose that ships */

    #[Test]
    public function test_the_shipped_records_survive_their_own_punctuation(): void
    {
        /*
         * THE REAL RECORDS, READ OFF THE SHIPPED FILES rather than retyped. Both locales' summaries
         * contain a colon, and `DocumentationLibrary::readFrontMatter()` splits a line on its FIRST
         * colon only — so a fixture written to be easy would not test the thing that could break.
         */
        $files = [
            'en' => 'resources/docs/en/01-getting-started/03-create-your-first-store.md',
            'ar' => 'resources/docs/ar/01-getting-started/03-create-your-first-store.md',
        ];

        foreach ($files as $locale => $relative) {
            $meta = \App\Support\Docs\DocumentationLibrary::readFrontMatter(base_path($relative));

            $this->assertNotNull($meta, "PREMISE: {$relative} has no front matter.");
            $this->assertArrayHasKey('video', $meta,
                "PREMISE: {$relative} declares no walkthrough, so this case measures nothing.");

            $video = DocumentationVideo::of($meta);

            $this->assertTrue($video['declared'],
                "the {$locale} record on {$relative} did not parse into a declaration.");
            $this->assertNotSame('', $video['title'], "the {$locale} record has no title.");
            $this->assertNotSame('', $video['summary'],
                "the {$locale} record's summary is empty — the pipe split or the colon split ate it.");
            $this->assertStringNotContainsString('|', $video['summary'],
                "the {$locale} summary still contains a separator, so the record was not split.");
            $this->assertSame('', $video['url'],
                "the {$locale} record claims an asset. No video asset exists in this repository and "
                . 'none may be invented.');
            $this->assertSame('', $video['duration'],
                "the {$locale} record claims a length. A length is a property of a recording and "
                . 'nobody has made this one.');
        }
    }
}
