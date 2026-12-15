<?php

namespace Tests\Unit\Ui;

use App\Support\Docs\DocumentationAudience;
use App\Support\Docs\DocumentationLibrary;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * GAP-105 (P03-D-02) — ROLE-BASED HOW-TOS AND A TROUBLESHOOTING CATEGORY, AS A STRUCTURE.
 * =================================================================================================
 *
 * THE OBLIGATION, verbatim from Phase 03's workstream `03-D`: a documentation centre "with
 * categories, role-based how-tos, onboarding, troubleshooting and merchant/employee workflows".
 * Five content types. The traceability row measured three present, one thin, and TWO ABSENT:
 *
 *     "THERE IS NO TROUBLESHOOTING CATEGORY OR ARTICLE, and there are no role-separated tracks —
 *      every article is written for the merchant/owner voice."
 *
 * MEASURED AT HEAD, before this change: `grep -rli troubleshoot resources/docs/` returned nothing,
 * and `DocumentationLibrary`'s front-matter parser had no audience, role or reader field of any
 * kind (`title`, `order`, `summary`, `related`, `updated`, `version`, `status`).
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE TEST IS BUILT IN TWO HALVES, which is `DocumentationCorpusLinkTest`'s lesson applied.
 *
 *   1. THE VOCABULARY IS PROVEN AGAINST VALUES, not against the corpus. `of()` is driven with
 *      every spelling a writer can produce — absent, recognised, shouted, padded, misspelt — so
 *      these cases keep failing on a regression whatever the corpus contains.
 *   2. THE CORPUS IS THEN CENSUSED. Every file that declares the key must declare a RECOGNISED
 *      value; the two locales of one article must AGREE; and the troubleshooting category must
 *      cover MORE THAN ONE ROLE. That last one is the only assertion that keeps "role-separated"
 *      from decaying back into one voice — a category of four owner articles satisfies "a
 *      troubleshooting category exists" and fails the requirement that was actually written.
 *
 * A CENSUS THAT FINDS NOTHING IS A GREEN RUN OVER AN EMPTY SET, so the premises come first and are
 * asserted rather than assumed: both locales must hold the same number of article files, and the
 * troubleshooting category must exist in both.
 *
 * -------------------------------------------------------------------------------------------------
 * THE DEFAULTS LEAN THE OPPOSITE WAY TO `status`'s, AND THAT IS THE DESIGN.
 *
 * `DocumentationStatus::WHEN_UNRECOGNISED` is `draft`: an unintelligible publication state must
 * withhold the page, because publishing something unapproved is the expensive mistake. Audience is
 * a LABEL and not a gate — nothing filters a read by it — so here the expensive mistake is the
 * reverse, and an unreadable value that HID a working help page would be a worse outcome than a
 * missing badge. Both defaults are therefore `everyone`.
 * `test_an_unreadable_audience_does_not_hide_the_article` is the case that states it as a
 * behaviour rather than a comment.
 */
class DocumentationAudienceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DocumentationLibrary::forget();
    }

    /*
    |--------------------------------------------------------------------------
    | 1 — the vocabulary, proven against values
    |--------------------------------------------------------------------------
    */

    /** @return array<string, array{0: array<string,string>, 1: string}> */
    public static function writtenValues(): array
    {
        return [
            'owner'            => [['audience' => 'owner'], DocumentationAudience::OWNER],
            'staff'            => [['audience' => 'staff'], DocumentationAudience::STAFF],
            'everyone'         => [['audience' => 'everyone'], DocumentationAudience::EVERYONE],
            'mixed case'       => [['audience' => 'Owner'], DocumentationAudience::OWNER],
            'shouted'          => [['audience' => 'STAFF'], DocumentationAudience::STAFF],
            'padded'           => [['audience' => '  owner  '], DocumentationAudience::OWNER],
            'absent'           => [[], DocumentationAudience::EVERYONE],
            'empty'            => [['audience' => ''], DocumentationAudience::EVERYONE],
            'misspelt'         => [['audience' => 'ownr'], DocumentationAudience::EVERYONE],
            'a role we do not have' => [['audience' => 'courier'], DocumentationAudience::EVERYONE],
        ];
    }

    /** @param array<string,string> $meta */
    #[Test]
    #[DataProvider('writtenValues')]
    public function test_every_spelling_a_writer_can_produce_resolves(array $meta, string $expected): void
    {
        $this->assertSame($expected, DocumentationAudience::of($meta));
    }

    #[Test]
    public function test_an_unreadable_audience_does_not_hide_the_article(): void
    {
        /* The whole asymmetry with `status`, as a behaviour. A typo in a LABEL must not remove a
           working help page, which is why both defaults are `everyone` rather than fail-closed. */
        $this->assertSame(DocumentationAudience::EVERYONE, DocumentationAudience::WHEN_UNDECLARED);
        $this->assertSame(DocumentationAudience::EVERYONE, DocumentationAudience::WHEN_UNRECOGNISED);
        $this->assertFalse(DocumentationAudience::isNamed(DocumentationAudience::EVERYONE),
            '`everyone` is the ABSENCE of a role, so it must draw no badge — a badge on every page '
            . 'of the centre carries no information.');
    }

    #[Test]
    public function test_only_a_named_role_has_a_label_and_both_labels_are_translated(): void
    {
        $this->assertTrue(DocumentationAudience::isNamed(DocumentationAudience::OWNER));
        $this->assertTrue(DocumentationAudience::isNamed(DocumentationAudience::STAFF));

        $en = json_decode(file_get_contents(base_path('resources/lang/en.json')), true);
        $ar = json_decode(file_get_contents(base_path('resources/lang/ar.json')), true);

        foreach ([DocumentationAudience::OWNER, DocumentationAudience::STAFF] as $role) {
            $key = DocumentationAudience::labelKeyFor($role);

            $this->assertIsString($key, "no label key for {$role}");
            $this->assertArrayHasKey($key, $en, "en.json has no row for '{$key}'");
            $this->assertArrayHasKey($key, $ar, "ar.json has no row for '{$key}'");
            $this->assertNotSame($key, $ar[$key],
                "ar.json's value for '{$key}' is byte-identical to the key, so the badge renders "
                . 'in English on an Arabic page.');
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $ar[$key],
                "ar.json's value for '{$key}' contains no Arabic-script character.");
        }

        $this->assertNull(DocumentationAudience::labelKeyFor(DocumentationAudience::EVERYONE));
    }

    /*
    |--------------------------------------------------------------------------
    | 2 — the corpus, censused by the proven vocabulary
    |--------------------------------------------------------------------------
    */

    /**
     * Every article file, both locales, read from DISK rather than from the index — the index
     * filters drafts, and an unpublished article's front matter must satisfy the census too.
     *
     * @return array<string, array{0: string, 1: string, 2: string}> label => [locale, category, path]
     */
    public static function articleFiles(): array
    {
        $root = dirname(__DIR__, 3) . '/' . DocumentationLibrary::ROOT;
        $out = [];

        foreach (DocumentationLibrary::LOCALES as $locale) {
            foreach (glob($root . '/' . $locale . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
                foreach (glob($dir . '/*.md') ?: [] as $file) {
                    if (basename($file) === '_category.md') {
                        continue;
                    }

                    $out[$locale . '/' . basename($dir) . '/' . basename($file)]
                        = [$locale, basename($dir), $file];
                }
            }
        }

        return $out;
    }

    /** A provider that found nothing is a green run over zero cases. */
    #[Test]
    public function test_the_census_really_found_both_halves_of_the_corpus(): void
    {
        $cases = self::articleFiles();
        $en = count(array_filter(array_keys($cases), static fn ($k) => str_starts_with($k, 'en/')));
        $ar = count(array_filter(array_keys($cases), static fn ($k) => str_starts_with($k, 'ar/')));

        $this->assertGreaterThan(10, $en, 'the census found almost no English articles.');
        $this->assertSame($en, $ar, 'the two locales hold different numbers of article files.');
    }

    #[Test]
    #[DataProvider('articleFiles')]
    public function test_a_declared_audience_is_one_this_application_recognises(
        string $locale,
        string $category,
        string $file
    ): void {
        $meta = DocumentationLibrary::readFrontMatter($file);

        $this->assertIsArray($meta, basename($file) . ' has no front-matter block at all.');

        if (! array_key_exists('audience', $meta)) {
            /* Declaring it is optional: 32 articles predate the field. What is NOT optional is
               that a declared value means something. */
            $this->assertTrue(true);

            return;
        }

        $written = strtolower(trim((string) $meta['audience']));

        $this->assertContains($written, DocumentationAudience::ALL, sprintf(
            "%s declares `audience: %s`, which this application does not recognise. The runtime "
            . 'falls back to `everyone` rather than hiding the page, so nothing but this census '
            . 'would ever tell you the badge is missing. Recognised: %s.',
            $locale . '/' . $category . '/' . basename($file),
            (string) $meta['audience'],
            implode(', ', DocumentationAudience::ALL)
        ));
    }

    /**
     * The two locales of ONE article must name the same role.
     *
     * An Arabic reader and an English reader are reading the same how-to; if the badges disagree
     * one of them is being told the article is not for them.
     */
    #[Test]
    public function test_the_two_locales_of_an_article_agree_on_its_audience(): void
    {
        $byId = [];

        foreach (self::articleFiles() as [$locale, $category, $file]) {
            $meta = DocumentationLibrary::readFrontMatter($file) ?? [];
            $byId[$category . '/' . basename($file)][$locale] = DocumentationAudience::of($meta);
        }

        $this->assertGreaterThan(10, count($byId), 'PREMISE: the census found almost nothing.');

        foreach ($byId as $id => $perLocale) {
            $this->assertCount(2, $perLocale, $id . ' exists in only one locale.');
            $this->assertCount(1, array_unique($perLocale), sprintf(
                '%s declares different audiences per locale (%s). One of the two readers is being '
                . 'told the article is not for them.',
                $id,
                json_encode($perLocale, JSON_UNESCAPED_UNICODE)
            ));
        }
    }

    /*
    |--------------------------------------------------------------------------
    | 3 — the content the requirement actually names
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function test_a_troubleshooting_category_exists_in_both_locales(): void
    {
        foreach (DocumentationLibrary::LOCALES as $locale) {
            $categories = DocumentationLibrary::categories($locale);
            $slugs = array_column($categories, 'slug');

            $this->assertContains('troubleshooting', $slugs, sprintf(
                'The %s centre has no troubleshooting category. The plan names it as one of five '
                . 'content types and the traceability row measured it absent; categories are '
                . 'globbed from `%s/%s`, so this is a content assertion, not a routing one. '
                . 'Found: %s.',
                $locale, DocumentationLibrary::ROOT, $locale, implode(', ', $slugs)
            ));

            $index = array_search('troubleshooting', $slugs, true);

            $this->assertGreaterThanOrEqual(3, count($categories[$index]['articles']), sprintf(
                'The %s troubleshooting category holds %d published article(s). One article is a '
                . 'placeholder, not a category.',
                $locale, count($categories[$index]['articles'])
            ));
        }
    }

    /**
     * THE ASSERTION THAT MAKES THIS "ROLE-BASED" RATHER THAN "A CATEGORY EXISTS".
     *
     * Four owner articles would satisfy every assertion above and would be exactly the state the
     * row complained about — "every article is written for the merchant/owner voice". Both named
     * roles must be present, in both locales.
     */
    #[Test]
    public function test_the_troubleshooting_category_is_separated_by_role_in_both_locales(): void
    {
        foreach (DocumentationLibrary::LOCALES as $locale) {
            $roles = [];

            foreach (self::articleFiles() as [$fileLocale, $category, $file]) {
                if ($fileLocale !== $locale || $category !== '06-troubleshooting') {
                    continue;
                }

                $roles[] = DocumentationAudience::of(
                    DocumentationLibrary::readFrontMatter($file) ?? []
                );
            }

            $this->assertNotEmpty($roles, "PREMISE: no {$locale} troubleshooting files were read.");

            foreach ([DocumentationAudience::OWNER, DocumentationAudience::STAFF] as $role) {
                $this->assertContains($role, $roles, sprintf(
                    'The %s troubleshooting category has no `%s` article. "Role-based how-tos" is '
                    . 'the requirement; a category written entirely in one voice is the state the '
                    . 'traceability row measured. Found: %s.',
                    $locale, $role, implode(', ', array_unique($roles))
                ));
            }
        }
    }

    /**
     * The field reaches the reader's page, which is the only thing a badge is for.
     *
     * Through the library rather than by re-reading the file: a field parsed into an array nobody
     * renders is not delivered, and the index is what every view is handed.
     */
    #[Test]
    public function test_the_audience_reaches_the_rendered_index_for_both_locales(): void
    {
        foreach (DocumentationLibrary::LOCALES as $locale) {
            $article = DocumentationLibrary::article(
                $locale,
                'troubleshooting',
                'a-colleague-cannot-reach-a-screen'
            );

            $this->assertIsArray($article, "the {$locale} staff article is not in the index.");
            $this->assertArrayHasKey('audience', $article,
                'the library does not carry `audience`, so no view can draw the badge.');
            $this->assertSame(DocumentationAudience::STAFF, $article['audience']);
        }
    }
}
