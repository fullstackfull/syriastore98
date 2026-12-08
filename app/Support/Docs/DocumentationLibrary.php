<?php

namespace App\Support\Docs;

use Illuminate\Support\Facades\Cache;

/**
 * PHASE 03 M6 — THE DOCUMENTATION CENTRE'S CONTENT, AND WHY IT LIVES IN THE REPOSITORY.
 * =================================================================================================
 *
 * The owner asked for a bilingual documentation centre — explicitly NOT the vendored `/api-docs`,
 * which is `packages/workdo/Api/src/routes/web.php:18` behind the merchant auth stack and documents
 * the API rather than the product.
 *
 * THE CONTENT IS MARKDOWN IN `resources/docs/<locale>/<category>/<article>.md`, for the same
 * measured reasons that put the M5 marketing pages in git rather than in the LandingPage builder:
 *
 *   - A database-backed centre only has content after somebody runs a seeder ON PRODUCTION, and
 *     Phase 03 is not authorised to apply a production migration or seed.
 *   - Prose in a database row cannot be reviewed in a diff, cannot be searched in the editor, and
 *     cannot be asserted by a test. Prose in the repository is all three.
 *   - A bilingual pair is visible as two files side by side; a bilingual pair in a row is a column
 *     somebody forgets to fill.
 *
 * The owner's brief allows a database-backed search. It is not needed: the corpus is tens of
 * articles, the index is built from the files and cached, and `DocumentationSearch` ranks in PHP.
 * No migration, no seeder, no second CMS, and nothing to keep in step between environments.
 *
 * -------------------------------------------------------------------------------------------------
 * FRONT MATTER IS A DELIBERATELY TINY SUBSET, NOT YAML. A `---` block of `key: value` lines, where
 * `related` takes a comma-separated list. There is no YAML parser in this application's
 * dependencies and adding one for four keys would be a dependency decision the owner has not been
 * asked for. The parser is strict: an unknown key is ignored, a missing `title` makes the file
 * invisible rather than half-rendered, and `DocumentationLibraryTest` asserts every shipped file
 * parses.
 *
 * LOCALE FALLBACK IS EXPLICIT AND VISIBLE. An article that exists in English and not yet in Arabic
 * is served in English WITH A NOTICE, never as a 404 and never silently. A reader looking for help
 * is better served by text they can struggle through than by a dead link, and the notice is what
 * stops the gap being invisible to us.
 */
final class DocumentationLibrary
{
    /** Relative to the application root. */
    public const ROOT = 'resources/docs';

    /** The locales the centre ships. The first is the fallback and must always be complete. */
    public const LOCALES = ['en', 'ar'];

    /* BUMPED WITH EVERY CHANGE TO THE ARTICLE ARRAY'S SHAPE, and that is not housekeeping. The
       index is cached for an hour, so a deploy that adds a key leaves the PREVIOUS shape in the
       cache store for up to an hour afterwards — and the view reads `$article['status']` without a
       `??`, so the old shape is a warning on a live page rather than a missing label. `v2` adds
       `status` and `version`; `v3` adds `video` (`SUPPORT-001`'s video limb), and bumping it is
       what stops an hour of cached `v2` articles reaching a view that reads `$article['video']`. */
    private const CACHE_KEY = 'platform.docs.index.v3';

    /** @var array<string, array>|null  In-process memo; the request may ask several times. */
    private static ?array $memo = null;

    /** @var array<string, array>|null  The same index with every unpublished article removed. */
    private static ?array $publicMemo = null;

    /**
     * The whole catalogue, keyed by locale.
     *
     * Shape per locale:
     *   categories => [ slug => ['slug','title','summary','order','articles' => [ ...article ]] ]
     *   articles   => [ 'category/slug' => article ]
     *
     * An article is:
     *   ['id','slug','category','title','summary','order','related' => [...ids],
     *    'updated' => ISO date or '', 'version' => release label or '',
     *    'status' => a DocumentationStatus value, 'audience' => a DocumentationAudience value,
     *    'video' => a DocumentationVideo record (always present; `declared` false when none),
     *    'body' => raw markdown,
     *    'locale' => the locale it was actually READ from]
     *
     * `all()` IS THE UNFILTERED INDEX AND INCLUDES DRAFTS. Every public read method goes through
     * `published()` instead; only the operator's editorial surface calls this one.
     */
    public static function all(): array
    {
        if (self::$memo !== null) {
            return self::$memo;
        }

        /* Cached because the build reads every file on disk. `Cache::flexible` is not used: the
           index must be correct immediately after a deploy, and a stale read here is a wrong
           answer rather than a slow one. In tests `CACHE_STORE=array`, so each test gets a fresh
           store; `forget()` exists for the cases that write files mid-test. */
        $index = Cache::remember(self::CACHE_KEY, 3600, static fn () => self::build());

        self::$memo = $index;

        return $index;
    }

    public static function forget(): void
    {
        self::$memo = null;
        self::$publicMemo = null;
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * GAP-107 (P03-D-04) — THE WHOLE CATALOGUE WITH EVERY UNPUBLISHED ARTICLE REMOVED.
     *
     * THE PUBLIC READ METHODS BELOW ALL GO THROUGH THIS, AND NONE OF THEM TAKES A FLAG. That is the
     * point: a boolean argument defaulting to "published only" is a boolean somebody eventually
     * passes the other way, or forgets in a new method, and the failure is a draft on the public
     * site. `all()` is the unfiltered index and only the operator's editorial surface reads it.
     * `DocumentationSearch` needs no change at all for the same reason — it calls `articles()`.
     *
     * A CATEGORY WITH NO PUBLISHED ARTICLES IS REMOVED TOO, not rendered empty: the index and the
     * sidebar both list categories, and a reader clicking a heading that leads to nothing is told
     * the product is broken rather than that an article is unfinished.
     */
    public static function published(): array
    {
        if (self::$publicMemo !== null) {
            return self::$publicMemo;
        }

        $out = [];

        foreach (self::all() as $locale => $bag) {
            $out[$locale] = ['categories' => [], 'articles' => []];

            foreach ($bag['articles'] as $id => $article) {
                if (DocumentationStatus::isPublic($article['status'])) {
                    $out[$locale]['articles'][$id] = $article;
                }
            }

            foreach ($bag['categories'] as $slug => $category) {
                $category['articles'] = array_values(array_filter(
                    $category['articles'],
                    static fn ($a) => DocumentationStatus::isPublic($a['status'])
                ));

                if ($category['articles'] === []) {
                    continue;
                }

                $out[$locale]['categories'][$slug] = $category;
            }
        }

        self::$publicMemo = $out;

        return $out;
    }

    /** @return list<array> the categories of a locale, in order. */
    /**
     * Every published article of this locale that declares a video walkthrough, in corpus order.
     *
     * `SUPPORT-001` gap (c). THE BROWSABLE HALF OF THE LIMB, AND WHY IT IS NOT A NEW ROUTE: the
     * requirement asks for videos in the knowledge base, not for a second knowledge base. A
     * `docs/videos` route would be a third listing surface to keep in step with the index and the
     * category pages, and a merchant looking for "the video about orders" looks in the orders
     * section. So the centre's own index carries a walkthroughs section built from this, and every
     * card links to the article the walkthrough belongs to -- where the written steps are.
     *
     * READS `articles()`, WHICH IS BUILT FROM `published()`, so a draft article's walkthrough is
     * never advertised on a public page. The explicit status check below is therefore belt and
     * braces and is kept for a stated reason rather than caution: `articles()` is also the locale
     * -fallback reader, so an English article shown to an Arabic reader arrives through it, and a
     * future change to either behaviour must not be able to publish a draft's walkthrough
     * silently. `DocumentationVideoWalkthroughTest` drives a draft declaring one.
     *
     * @return list<array<string, mixed>>
     */
    public static function videos(string $locale): array
    {
        $out = [];

        foreach (self::articles($locale) as $article) {
            if (! DocumentationStatus::isPublic($article['status'] ?? '')) {
                continue;
            }

            if (($article['video']['declared'] ?? false) === true) {
                $out[] = $article;
            }
        }

        return $out;
    }

    public static function categories(string $locale): array
    {
        $all = self::published();

        return array_values($all[self::resolveLocale($locale)]['categories'] ?? []);
    }

    public static function category(string $locale, string $slug): ?array
    {
        $all = self::published();

        return $all[self::resolveLocale($locale)]['categories'][$slug] ?? null;
    }

    /**
     * One article, with the locale fallback applied.
     *
     * Returns null only when the article does not exist in ANY locale, which is a genuine 404.
     */
    public static function article(string $locale, string $category, string $slug): ?array
    {
        $locale = self::resolveLocale($locale);
        $id     = $category . '/' . $slug;
        $all    = self::published();

        if (isset($all[$locale]['articles'][$id])) {
            return $all[$locale]['articles'][$id];
        }

        foreach (self::LOCALES as $other) {
            if (isset($all[$other]['articles'][$id])) {
                /* The caller can see this is not the requested locale and must say so. */
                return $all[$other]['articles'][$id];
            }
        }

        return null;
    }

    /**
     * `P03-MP-01` — THE LOCALES THIS ARTICLE REALLY EXISTS IN, with NO fallback applied.
     *
     * The deliberate opposite of {@see article()}, which falls back across locales so that an
     * Arabic reader asking for an English-only article gets the English text with a notice instead
     * of a 404. That is the right answer for a READER and the wrong one for a CRAWLER: an
     * `hreflang` naming a language the page is not in sends an Arabic searcher to English prose.
     *
     * So the SEO head and the official sitemap ask this instead, and pass the answer to
     * `PublicLocales::alternates()` as its locale filter. Published only — an unpublished
     * counterpart is not a language version of anything, and {@see published()} is the one reader
     * every public path goes through for exactly that reason.
     *
     * An id in NO locale answers the empty list rather than null: the caller's question is "which
     * languages", and "none" is an answer it can act on.
     *
     * @return list<string>
     */
    public static function localesHolding(string $category, string $slug): array
    {
        $id = $category . '/' . $slug;
        $all = self::published();

        $out = [];

        foreach (self::LOCALES as $locale) {
            if (isset($all[$locale]['articles'][$id])) {
                $out[] = $locale;
            }
        }

        return $out;
    }

    /** @return list<array> every article of a locale, with fallbacks filled in. */
    public static function articles(string $locale): array
    {
        $locale = self::resolveLocale($locale);
        $all    = self::published();

        $ids = [];
        foreach (self::LOCALES as $l) {
            foreach (array_keys($all[$l]['articles'] ?? []) as $id) {
                $ids[$id] = true;
            }
        }

        $out = [];
        foreach (array_keys($ids) as $id) {
            [$category, $slug] = explode('/', $id, 2);
            $article = self::article($locale, $category, $slug);
            if ($article !== null) {
                $out[] = $article;
            }
        }

        usort($out, static fn ($a, $b) => [$a['category'], $a['order'], $a['slug']] <=> [$b['category'], $b['order'], $b['slug']]);

        return $out;
    }

    /**
     * The articles an article points at, resolved and filtered.
     *
     * A `related` id that names nothing is DROPPED rather than rendered as a dead link — a typo in
     * front matter should not become a 404 for a reader. `DocumentationLibraryTest` asserts that no
     * shipped article has one, so the drop never silently hides a real mistake.
     *
     * @return list<array>
     */
    public static function related(string $locale, array $article): array
    {
        $out = [];

        foreach ($article['related'] as $id) {
            if ($id === $article['id'] || ! str_contains($id, '/')) {
                continue;
            }
            [$category, $slug] = explode('/', $id, 2);
            $found = self::article($locale, $category, $slug);
            if ($found !== null) {
                $out[] = $found;
            }
        }

        return $out;
    }

    /**
     * The article before and after this one inside its category.
     *
     * @return array{prev: ?array, next: ?array}
     */
    public static function neighbours(string $locale, array $article): array
    {
        $category = self::category($locale, $article['category']);
        $list     = $category['articles'] ?? [];

        $i = null;
        foreach ($list as $n => $candidate) {
            if ($candidate['id'] === $article['id']) {
                $i = $n;
                break;
            }
        }

        if ($i === null) {
            return ['prev' => null, 'next' => null];
        }

        return [
            'prev' => $list[$i - 1] ?? null,
            'next' => $list[$i + 1] ?? null,
        ];
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * GAP-107 (P03-D-04) — THE EDITORIAL READS. ONLY THE OPERATOR'S OWN SURFACE MAY CALL THESE.
     *
     * They go through `all()` and therefore see drafts. Every one of them is named `editorial*` so
     * that a reviewer of a future change can see at a glance whether a handler reads the public
     * catalogue or the whole of it; `DocumentationEditorialController` is their only caller and the
     * platform-operator gate is on its routes AND inside its handlers.
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * One article INCLUDING an unpublished one, for the reviewer's preview.
     *
     * The locale fallback is the public method's, deliberately: a reviewer reading the Arabic
     * preview of an article whose Arabic file does not exist yet should see exactly what a reader
     * would see — the English text with the notice — rather than a 404 that the public page would
     * not have given.
     */
    public static function editorialArticle(string $locale, string $category, string $slug): ?array
    {
        $locale = self::resolveLocale($locale);
        $id     = $category . '/' . $slug;
        $all    = self::all();

        if (isset($all[$locale]['articles'][$id])) {
            return $all[$locale]['articles'][$id];
        }

        foreach (self::LOCALES as $other) {
            if (isset($all[$other]['articles'][$id])) {
                return $all[$other]['articles'][$id];
            }
        }

        return null;
    }

    /**
     * Every article in the corpus, once per article rather than once per file, with what each
     * locale says about it.
     *
     * ONCE PER ARTICLE AND NOT ONCE PER FILE, because the question the screen answers is "where is
     * this article in the pipeline", and an article is a bilingual pair. A row per file would list
     * every article twice and make the parity question — is the Arabic as far along as the
     * English? — the reader's job instead of the screen's.
     *
     * THE UNION OF IDS, not the English list. English is the fallback locale and
     * `DocumentationLibraryTest` asserts the two corpora match today, but a screen whose job is to
     * show translation gaps must not be built on the assumption that there are none.
     *
     * @return list<array{id: string, category: string, slug: string, title: string,
     *                    categoryTitle: string, locales: array<string, ?array>}>
     */
    public static function editorialRows(): array
    {
        $all = self::all();

        $ids = [];
        foreach (self::LOCALES as $locale) {
            foreach ($all[$locale]['articles'] ?? [] as $id => $article) {
                $ids[$id] = [$article['category'], $article['slug'], $article['order']];
            }
        }

        $rows = [];

        foreach ($ids as $id => [$category, $slug, $order]) {
            $locales = [];
            foreach (self::LOCALES as $locale) {
                $locales[$locale] = $all[$locale]['articles'][$id] ?? null;
            }

            /* The title and the category heading are shown in the OPERATOR'S language where the
               corpus has it, falling back to whichever locale does — the screen must be able to
               name an article that exists in one language only. */
            $preferred = $locales[self::resolveLocale((string) app()->getLocale())] ?? null;
            $named     = $preferred ?? array_values(array_filter($locales))[0] ?? null;

            $rows[] = [
                'id'            => $id,
                'category'      => $category,
                'slug'          => $slug,
                'order'         => $order,
                'title'         => $named['title'] ?? $id,
                'categoryTitle' => self::categoryTitleFor($category) ?? $category,
                'locales'       => $locales,
            ];
        }

        usort($rows, static fn ($a, $b) => [$a['category'], $a['order'], $a['slug']] <=> [$b['category'], $b['order'], $b['slug']]);

        return $rows;
    }

    /** The reader-facing heading of a category, in the operator's language where there is one. */
    private static function categoryTitleFor(string $slug): ?string
    {
        $all     = self::all();
        $ordered = [self::resolveLocale((string) app()->getLocale()), ...self::LOCALES];

        foreach ($ordered as $locale) {
            if (isset($all[$locale]['categories'][$slug]['title'])) {
                return $all[$locale]['categories'][$slug]['title'];
            }
        }

        return null;
    }

    /** A locale this library actually ships; anything else falls back to the first. */
    public static function resolveLocale(string $locale): string
    {
        return in_array($locale, self::LOCALES, true) ? $locale : self::LOCALES[0];
    }

    // ---------------------------------------------------------------------------------------------

    private static function build(): array
    {
        $index = [];

        foreach (self::LOCALES as $locale) {
            $index[$locale] = ['categories' => [], 'articles' => []];

            $root = base_path(self::ROOT . '/' . $locale);
            if (! is_dir($root)) {
                continue;
            }

            foreach (glob($root . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
                $categorySlug = self::slugOf(basename($dir));
                $meta         = self::readFrontMatter($dir . '/_category.md');

                if ($meta === null || ($meta['title'] ?? '') === '') {
                    /* A category with no `_category.md` has no title to show, so it is skipped
                       rather than rendered as its directory name. The test asserts none is. */
                    continue;
                }

                $articles = [];

                foreach (glob($dir . '/*.md') ?: [] as $file) {
                    if (basename($file) === '_category.md') {
                        continue;
                    }

                    $parsed = self::readArticle($file, $categorySlug, $locale);
                    if ($parsed === null) {
                        continue;
                    }

                    $articles[] = $parsed;
                    $index[$locale]['articles'][$parsed['id']] = $parsed;
                }

                usort($articles, static fn ($a, $b) => [$a['order'], $a['slug']] <=> [$b['order'], $b['slug']]);

                $index[$locale]['categories'][$categorySlug] = [
                    'slug'     => $categorySlug,
                    'title'    => $meta['title'],
                    'summary'  => $meta['summary'] ?? '',
                    'order'    => (int) ($meta['order'] ?? self::orderOf(basename($dir))),
                    'articles' => $articles,
                ];
            }

            uasort(
                $index[$locale]['categories'],
                static fn ($a, $b) => [$a['order'], $a['slug']] <=> [$b['order'], $b['slug']]
            );
        }

        return $index;
    }

    private static function readArticle(string $file, string $categorySlug, string $locale): ?array
    {
        $meta = self::readFrontMatter($file);

        if ($meta === null || ($meta['title'] ?? '') === '') {
            return null;
        }

        $slug = self::slugOf(pathinfo($file, PATHINFO_FILENAME));

        return [
            'id'       => $categorySlug . '/' . $slug,
            'slug'     => $slug,
            'category' => $categorySlug,
            'locale'   => $locale,
            'title'    => $meta['title'],
            'summary'  => $meta['summary'] ?? '',
            'order'    => (int) ($meta['order'] ?? self::orderOf(pathinfo($file, PATHINFO_FILENAME))),
            'related'  => array_values(array_filter(array_map(
                'trim',
                explode(',', (string) ($meta['related'] ?? ''))
            ))),
            /* GAP-108 (P03-D-05). WHEN THIS ARTICLE WAS LAST LOOKED AT, as an ISO date.
               A reader had no way to tell whether an article described the product as it is or as
               it was a year ago, and nothing in the centre carried a date of any kind.

               A MALFORMED OR MISSING VALUE EMPTIES THE FIELD; IT DOES NOT HIDE THE ARTICLE. A
               missing `title` makes a file invisible on purpose (half a heading is worse than no
               article), but a reader came for the BODY: refusing to serve working help because its
               date is mistyped would be the cure being worse than the disease. The empty string is
               what the view guards on, and `DocumentationArticleFreshnessTest` is what stops the
               fallback being silent — it asserts a valid date on every shipped file, in both
               locales, so an article can never reach production without one.

               NOT A VERSION, and that is measured rather than preferred: this application carries
               no release identifier anywhere (no `version` in `composer.json`, none in
               `config/app.php`), so the gap's other option would have meant inventing a release
               number, which on a help page looks authoritative and means nothing. */
            'updated'  => self::isoDate((string) ($meta['updated'] ?? '')),
            /* GAP-108 (P03-D-05), the gap's second clause: "or which release it describes".
               OPTIONAL, and no shipped article declares one.

               This application carries NO release identifier -- no `version` in `composer.json`,
               none in `config/app.php`, nothing in the repository that numbers a release -- so the
               value would have had to be invented, and an invented release number on a help page
               looks authoritative while meaning nothing. Whether the product has releases to name
               is an owner decision. What is built here is the plumbing, so that the answer is a
               front-matter edit rather than a code change; `DocumentationReleaseLabelTest` proves
               the parse and the render against FIXTURES, because a corpus that declares none would
               make a corpus-only test vacuous forever.

               CAPPED AND SINGLE-LINE. It is printed into the article chrome, so a 2,000-character
               value would be a wall of text where a label belongs. Front matter is already
               line-based, so the only shaping needed is the length. */
            'version'  => mb_substr(trim((string) ($meta['version'] ?? '')), 0, 40),
            /* GAP-107 (P03-D-04). THE EDITORIAL STATE. `DocumentationStatus` owns the vocabulary
               and the two defaults (a file with no key predates the workflow and is published; a
               file whose value nobody can read is a draft) and explains both. Nothing else in the
               application may decide what "published" means. */
            'status'   => DocumentationStatus::of($meta),
            /* GAP-105 (P03-D-02). WHOSE JOB THIS ARTICLE IS ABOUT. `DocumentationAudience` owns
               the vocabulary and both defaults, and explains why they lean the OPPOSITE way to the
               status field's: audience decides only which badge is drawn, so an unreadable value
               must not hide a working help page. Nothing in this class filters a read by it. */
            'audience' => DocumentationAudience::of($meta),
            /* `SUPPORT-001` gap (c). THE «الفيديوهات» LIMB. `DocumentationVideo` owns the record
               format, the duration grammar, the https rule and the reasoning -- including why a
               video here is a declared REFERENCE and never an embed, and why the absent state is a
               statement rather than a promise. ONE front-matter key producing ONE record field, on
               purpose: `DocumentationProcessListsItsOwnFieldsTest` compares that document's field
               table against these keys as an EXACT set.

               LENIENT HERE, STRICT IN CI, the same pairing as `updated` and `audience`: a mistyped
               duration empties the duration and keeps the card, because a reader came for the
               help; `DocumentationVideoWalkthroughTest` is what stops a malformed declaration ever
               shipping, and requires the two locales to agree on whether a video exists at all. */
            'video'    => DocumentationVideo::of($meta),
            'body'     => $meta['__body'],
        ];
    }

    /** An ISO `YYYY-MM-DD` that is also a real calendar date, or the empty string. */
    private static function isoDate(string $value): string
    {
        $value = trim($value);

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) !== 1) {
            return '';
        }

        /* `2026-02-31` matches the pattern and is not a date. `checkdate` is what stops the view
           emitting a `datetime` attribute no parser will accept. */
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $value : '';
    }

    /**
     * The tiny front-matter parser.
     *
     * ```
     * ---
     * title: Create your account
     * summary: One sentence.
     * order: 1
     * related: getting-started/choose-a-plan, themes/edit-your-theme
     * updated: 2026-11-25
     * status: published
     * ---
     * # Body markdown…
     * ```
     *
     * Returns null when the file is missing or has no front-matter block, so a stray `.md` in the
     * tree is invisible rather than half-rendered. `__body` carries everything after the block.
     *
     * @return array<string, string>|null
     */
    public static function readFrontMatter(string $file): ?array
    {
        if (! is_file($file)) {
            return null;
        }

        $raw = file_get_contents($file);
        if ($raw === false) {
            return null;
        }

        $raw = str_replace("\r\n", "\n", $raw);

        if (! str_starts_with($raw, "---\n")) {
            return null;
        }

        $end = strpos($raw, "\n---", 3);
        if ($end === false) {
            return null;
        }

        $block = substr($raw, 4, $end - 3);
        $body  = ltrim(substr($raw, $end + 4), "\n");

        $meta = ['__body' => $body];

        foreach (explode("\n", $block) as $line) {
            $line = trim($line);
            if ($line === '' || ! str_contains($line, ':')) {
                continue;
            }
            [$k, $v] = explode(':', $line, 2);
            $k = strtolower(trim($k));
            if ($k === '' || $k === '__body') {
                continue;
            }
            $meta[$k] = trim($v);
        }

        return $meta;
    }

    /** `01-create-your-account` -> `create-your-account`; also the guard against a path escape. */
    /**
     * The real file behind one article's (locale, category, slug), or null.
     *
     * `I19` NEEDS THIS AND NOTHING ELSE COULD GIVE IT. `DocumentationReviewHistory` records a review
     * decision against the SHA-256 of an article's bytes, so it needs the file — and a path cannot
     * be built from the slug, because this library deliberately strips an ordering prefix:
     * `resources/docs/en/01-getting-started/01-create-your-account.md` has the slug
     * `getting-started/create-your-account`. A first draft of that class concatenated the slug onto
     * the root and found no file at all, which the delegation test caught as a premise failure.
     *
     * **AND RESOLVING IT HERE IS A SECURITY PROPERTY RATHER THAN TIDINESS.** The category and the
     * slug arrive from a route. This method never concatenates either into a path: it globs the
     * corpus and compares `slugOf(basename(...))`, so every candidate path was produced by `glob()`
     * inside `base_path(self::ROOT)` and request bytes decide only which of those paths MATCHES.
     * A traversal is therefore not refused — it simply matches nothing, which is the shape
     * `EditorialWorkflowGateTest` already records for the handler's own lookup: *"No filesystem
     * call anywhere takes a request value, so even a surviving key is a miss and a 404."* The
     * earlier draft's `realpath()` confinement was the weaker form of the same idea, because it
     * built the path first and then asked where it had landed.
     *
     * NOT MEMOISED, DELIBERATELY. `all()` caches the parsed index for the request; this re-globs,
     * because its one caller hashes the file immediately afterwards and a cached PATH beside a live
     * READ would be two sources of truth about which file is current — exactly the staleness the
     * review history exists to detect.
     */
    public static function pathOf(string $locale, string $category, string $slug): ?string
    {
        $locale = self::resolveLocale($locale);
        $root = base_path(self::ROOT . '/' . $locale);

        if (! is_dir($root)) {
            return null;
        }

        $category = self::slugOf($category);
        $slug = self::slugOf($slug);

        if ($category === '' || $slug === '') {
            return null;
        }

        foreach (glob($root . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (self::slugOf(basename($dir)) !== $category) {
                continue;
            }

            foreach (glob($dir . '/*.md') ?: [] as $file) {
                if (basename($file) === '_category.md') {
                    continue;
                }

                if (self::slugOf(pathinfo($file, PATHINFO_FILENAME)) === $slug) {
                    return $file;
                }
            }
        }

        return null;
    }

    private static function slugOf(string $name): string
    {
        $name = preg_replace('/^\d+[-_]/', '', $name) ?? $name;

        return strtolower(preg_replace('/[^A-Za-z0-9-]/', '', $name) ?? '');
    }

    /** `01-create-your-account` -> 1; files with no prefix sort last. */
    private static function orderOf(string $name): int
    {
        return preg_match('/^(\d+)[-_]/', $name, $m) === 1 ? (int) $m[1] : 9999;
    }
}
