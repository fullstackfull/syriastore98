<?php

namespace Tests\Unit\Ui;

use App\Support\Docs\DocumentationLibrary;
use App\Support\Docs\DocumentationRenderer;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * GAP-109 (P03-D-06) — LINK CHECKING AS A STANDING CONTROL, NOT A ONE-OFF RUN.
 * =================================================================================================
 *
 * The gap, verbatim: "The only link class present in the corpus is checked in CI; the browser crawl
 * that would catch the rest is manual and samples one article per locale. If a body link is ever
 * added, nothing checks it." Its next action offers two routes; this file takes the second, "add a
 * corpus-wide Markdown link assertion".
 *
 * MEASURED FIRST, AND THE MEASUREMENT SHAPES THE WHOLE FILE: the corpus contains **zero** body
 * links today. No inline `[text](target)`, no autolink, no reference definition, no bare URL, in
 * either locale. `DocumentationLibraryTest::every_related_id_names_a_real_article` covers the one
 * class that does exist — `related:` ids in front matter — which is exactly the "only link class
 * present in the corpus is checked" the gap describes.
 *
 * SO A PLAIN "EVERY LINK RESOLVES" TEST WOULD BE VACUOUS, AND VACUOUS FOREVER. It would iterate an
 * empty set, assert nothing, and report green — and it would still report green on the day somebody
 * added a dead link, if the extractor had a bug, because an extractor that finds nothing is
 * indistinguishable from a corpus with nothing to find. That is the failure this repository has
 * recorded repeatedly under a different name: a census satisfied by its own blind spot.
 *
 * THE CONTROL IS THEREFORE BUILT IN TWO HALVES.
 *
 *   1. THE VALIDATOR IS PROVEN AGAINST FIXTURES. Every kind of broken link is driven through
 *      `problems()` and must be rejected; every kind of good one must be accepted. These cases do
 *      not depend on the corpus at all, so they keep working — and keep failing on a regression —
 *      whether the corpus has zero links or four hundred.
 *   2. THE PROVEN VALIDATOR IS THEN RUN OVER THE WHOLE CORPUS, both locales, every article. Today
 *      that finds nothing to complain about because there is nothing to complain about. The day a
 *      writer adds `[the theme editor](/platform/docs/your-storefront/edit-your-theme)` it is
 *      checked, with no further work, which is what "standing control" means.
 *
 * WHAT IS CHECKED, AND WHAT IS NOT. REWRITTEN 2026-11-29, BECAUSE THE INSTRUMENT CHANGED.
 *
 * THE INSTRUMENT IS THE RENDERER, NOT A REGEX OVER THE MARKDOWN. This file first read the source
 * with four regexes, and that instrument was measurably blind: `Str::markdown` builds a
 * `GithubFlavoredMarkdownConverter`, whose autolink extension makes a real anchor out of a bare
 * URL, a bare `www.host` (rendered `http://`, insecure) and a bare email address, and the regexes
 * saw none of them; a link in a list item indented four spaces or one tab was DELETED before
 * extraction by the indented-code strip; a link in an angle-bracketed destination or inside a
 * `~~~` fence was reported broken when it was not. The scan now renders the article with
 * `DocumentationRenderer::html()` and reads every `<a href>` and `<img src>` out of the DOM, so
 * the set it checks is by construction the set the reader can click — autolinks, reference links,
 * images, table cells and nested lists included, code samples excluded without a single fence
 * regex. Five of those shapes are rejection cases below, each measured against the renderer first.
 *
 *   - A docs link is resolved against the real index: `/platform/docs/<category>/<article>` must
 *     name an article the library holds, `/platform/docs/<category>` a category it holds.
 *   - A FRAGMENT IS RESOLVED IN THE READER'S OWN LANGUAGE, on the linking article and on the
 *     article linked to. Heading ids come from the heading TEXT, so the Arabic copy of an article
 *     and the English copy carry different ones, and the docs routes have no locale segment — one
 *     href serves both files. An Arabic article linking `#the-shape-of-it` is therefore a dead link
 *     for every reader who will ever be served that page, and nothing else in the suite says so.
 *   - Any other absolute internal path must be one of the application's STATIC GET paths, which are
 *     enumerated from the route table. Matching through the router instead — the first version —
 *     accepts a typo absorbed by a storefront pattern: `{storeSlug?}/cart` matches `/typo-page/cart`
 *     for any first segment at all. A list of safe paths is short by nothing; a list of dangerous
 *     ones is always short by the one nobody thought of.
 *   - The scheme is a WHITELIST: https, mailto, tel. `ftp:` is the worked example of why — GFM
 *     autolinks a bare `ftp://…` into a real anchor, and no list of dangerous schemes would have
 *     named it. A destination the renderer itself refused (`javascript:`, `data:`) reaches the page
 *     as an anchor with no address at all, and that is reported rather than passed over as "no
 *     link found".
 *   - RAW HTML IS REPORTED, which is the quietest failure of the lot: `html_input => strip` means
 *     `<a href="/x">the centre</a>` renders as the words `the centre` with no link, no error and
 *     nothing for a writer to notice. The exemption for code samples is computed from the rendered
 *     `<code>`/`<pre>` text rather than guessed from the source.
 *   - A relative target and a protocol-relative one are refused. The docs routes are two-segment,
 *     so `../x/y` resolves differently from a category page than from an article page, and a link
 *     that works on one page and 404s on another is worse than one that never worked.
 *
 * TWO THINGS THIS CONTROL DOES NOT DO, SAID PLAINLY.
 *
 *   - NO NETWORK. An external host is not fetched: CI has no egress, a fetch would make the suite
 *     depend on somebody else's uptime, and a 200 today says nothing about tomorrow. The assertion
 *     is on the form of the URL, not its availability.
 *   - A FRAGMENT ON A PAGE WRITTEN IN BLADE IS REFUSED RATHER THAN TRUSTED. There is no corpus to
 *     resolve `#plans` against on `/platform/pricing`, and "every link resolves" cannot be claimed
 *     for a link nobody checked, so the page is accepted and the fragment is not.
 *
 * `related:` ids in front matter are the OTHER link class and are checked by
 * `DocumentationLibraryTest::every_related_id_names_a_real_article`, which walks both locales. The
 * two tests together are every link class the corpus can contain.
 */
class DocumentationCorpusLinkTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string, 2: string}> locale, id, body */
    public static function articleBodies(): array
    {
        $root = dirname(__DIR__, 3) . '/' . DocumentationLibrary::ROOT;

        $out = [];

        foreach (DocumentationLibrary::LOCALES as $locale) {
            foreach (glob($root . '/' . $locale . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
                $category = preg_replace('/^\d+[-_]/', '', basename($dir));

                foreach (glob($dir . '/*.md') ?: [] as $file) {
                    if (basename($file) === '_category.md') {
                        continue;
                    }

                    $slug = preg_replace('/^\d+[-_]/', '', pathinfo($file, PATHINFO_FILENAME));
                    $meta = DocumentationLibrary::readFrontMatter($file);

                    $out[$locale . '/' . $category . '/' . $slug] = [
                        $locale,
                        $category . '/' . $slug,
                        (string) ($meta['__body'] ?? ''),
                    ];
                }
            }
        }

        return $out;
    }

    // ---------------------------------------------------------------------------------------------
    // THE INSTRUMENT: WHAT THE RENDERER ACTUALLY MAKES CLICKABLE
    // ---------------------------------------------------------------------------------------------

    /** @var list<string>|null  the application's static GET paths; built once per test. */
    private ?array $staticPaths = null;

    /**
     * The article's Markdown, rendered by the real renderer and parsed as HTML.
     *
     * THE CHARSET META IS DEFENSIVE, AND SAYING SO IS THE POINT. An earlier version of this
     * comment claimed it was load-bearing for Arabic fragments; it is not, and the claim was
     * refuted by deleting it — 84 tests, 0 failures without it. The reason is worth keeping: every
     * destination the renderer emits is percent-encoded ASCII, even `#شكل-العملية`, and attribute
     * values are the only thing read here, so `libxml`'s encoding guess never touches a compared
     * string today. It stays because the guess WOULD matter to anything that ever reads an
     * element's TEXT, and a `<meta>` costs nothing; it is not covered by a test, which is exactly
     * why it is labelled rather than justified.
     */
    private function render(string $markdown): \DOMDocument
    {
        $doc      = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);

        $doc->loadHTML(
            '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; '
            . 'charset=utf-8"></head><body>' . DocumentationRenderer::html($markdown) . '</body></html>'
        );

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $doc;
    }

    /**
     * Every link the rendered page contains, as `['kind' => …, 'target' => …]`.
     *
     * A NULL TARGET IS ITSELF A FINDING rather than nothing to check: CommonMark runs with
     * `allow_unsafe_links => false`, so a `javascript:`, `data:` or `vbscript:` destination is
     * dropped and the element is emitted WITHOUT an `href` — a word that looks like a link and does
     * nothing. `hasAttribute` is what tells that apart from `href=""`, which an empty destination
     * (`[text]()`) produces and which is a different message.
     *
     * @return list<array{kind: string, target: ?string}>
     */
    private function links(string $markdown): array
    {
        $xpath = new \DOMXPath($this->render($markdown));
        $out   = [];

        foreach (['a' => ['link', 'href'], 'img' => ['image', 'src']] as $tag => [$kind, $attribute]) {
            /** @var \DOMElement $element */
            foreach ($xpath->query('//' . $tag) ?: [] as $element) {
                $out[] = [
                    'kind'   => $kind,
                    'target' => $element->hasAttribute($attribute)
                        ? $element->getAttribute($attribute)
                        : null,
                ];
            }
        }

        return $out;
    }

    /** The destinations only, for the premise test. @return list<string> */
    private function targets(string $markdown): array
    {
        return array_values(array_unique(array_filter(
            array_column($this->links($markdown), 'target'),
            static fn ($t) => $t !== null
        )));
    }

    /**
     * RAW HTML LINKS, WHICH ARE REMOVED AT RENDER TIME AND THEREFORE INVISIBLE TO EVERY CHECK
     * ABOVE.
     *
     * `DocumentationRenderer` sets `html_input => strip`, so `<a href="/x">the centre</a>` in a
     * source file renders as the words `the centre` with no link at all — measured. A writer who
     * pastes markup out of a vendor's page (the exact scenario that docblock names) gets no error,
     * no link, and no way to notice. That is a broken link in every sense a reader cares about, so
     * it is reported here.
     *
     * CODE SAMPLES ARE EXEMPT, AND THE EXEMPTION IS COMPUTED FROM THE RENDER RATHER THAN GUESSED
     * FROM THE SOURCE. An article documenting HTML will contain `<a href=…>` inside a fence; the
     * renderer escapes it into a `<code>` element, so the text of every `<code>`/`<pre>` in the
     * output is exactly the set of strings that are samples. Guessing instead — stripping
     * four-space-indented lines — is what blinded the first version of this file to links in nested
     * list items.
     *
     * @return list<string>
     */
    private function strippedMarkup(string $markdown): array
    {
        $xpath = new \DOMXPath($this->render($markdown));

        $samples = '';
        foreach ($xpath->query('//code | //pre') ?: [] as $element) {
            $samples .= $element->textContent . "\n";
        }

        $out = [];

        if (preg_match_all('~<(?:a|img|area|iframe)\s[^>]*>~i', $markdown, $m) > 0) {
            foreach ($m[0] as $tag) {
                if (! str_contains($samples, $tag)) {
                    $out[] = $tag;
                }
            }
        }

        return $out;
    }

    // ---------------------------------------------------------------------------------------------
    // THE VALIDATOR
    // ---------------------------------------------------------------------------------------------

    /**
     * What is wrong with each link in a body, as human-readable sentences.
     *
     * @return list<string>
     */
    private function problems(string $locale, string $articleId, string $body): array
    {
        $problems = [];

        foreach ($this->links($body) as $link) {
            if ($link['target'] === null) {
                $problems[] = $articleId . ' (' . $locale . '): a ' . $link['kind']
                    . ' whose destination the renderer refused and dropped. `allow_unsafe_links` '
                    . 'is off, so a `javascript:`, `data:` or `vbscript:` destination leaves an '
                    . 'element with no address at all — a reader sees something that looks like a '
                    . 'link and does nothing when clicked.';
                continue;
            }

            $problem = $this->problemWith($locale, $body, $link['target']);

            if ($problem !== null) {
                $problems[] = $articleId . ' (' . $locale . '): `' . $link['target'] . '` — ' . $problem;
            }
        }

        foreach ($this->strippedMarkup($body) as $tag) {
            $problems[] = $articleId . ' (' . $locale . '): `' . $tag . '` is raw HTML, which the '
                . 'renderer strips (`html_input => strip`), so the link does not exist on the '
                . 'page at all. Write it as Markdown.';
        }

        return $problems;
    }

    private function problemWith(string $locale, string $body, string $target): ?string
    {
        $target = trim($target);

        if ($target === '') {
            return 'an empty destination.';
        }

        /* BEFORE the single-slash test below, because `//example.com/a` starts with a slash and is
           not an internal path: a browser reads it as a protocol-relative URL and leaves the site. */
        if (str_starts_with($target, '//')) {
            return 'a protocol-relative destination. Write the scheme, or an absolute path.';
        }

        if (str_starts_with($target, '#')) {
            /* The renderer percent-encodes a non-ASCII destination, so an Arabic fragment arrives
               as `%D8%B4%D9%83%D9%84…` and has to be decoded before it can be compared with the
               heading id the same renderer wrote. */
            return $this->fragmentProblem($body, rawurldecode(substr($target, 1)), 'this article');
        }

        if (preg_match('~^([a-z][a-z0-9+.-]*):~i', $target, $m) === 1) {
            return $this->schemeProblem(strtolower($m[1]), $target);
        }

        if (! str_starts_with($target, '/')) {
            return 'a relative destination. The docs routes are two-segment, so this resolves '
                . 'differently from a category page than from an article page. Use an absolute path.';
        }

        return $this->internalPathProblem($locale, $target);
    }

    /**
     * THE SCHEMES ARE A WHITELIST, which is the rule this repository arrived at the hard way: a
     * list of the dangerous ones is always short by the one nobody thought of. `ftp:` is the
     * worked example — GFM autolinks a bare `ftp://…` in prose into a real anchor, and no list of
     * dangerous schemes would have mentioned it.
     */
    private function schemeProblem(string $scheme, string $target): ?string
    {
        if ($scheme === 'https') {
            return filter_var($target, FILTER_VALIDATE_URL) !== false
                ? null
                : 'not a well-formed URL.';
        }

        if ($scheme === 'http') {
            return 'an insecure http destination; use https. A bare `www.example.com` in prose '
                . 'becomes one of these: GFM autolinks it to `http://www.example.com` — measured — '
                . 'so write the full https URL as a Markdown link instead.';
        }

        if ($scheme === 'mailto') {
            $address = strtok(substr($target, strlen('mailto:')), '?');

            return filter_var((string) $address, FILTER_VALIDATE_EMAIL) !== false
                ? null
                : 'a mailto link whose address is not an address.';
        }

        if ($scheme === 'tel') {
            return preg_match('/\d{3}/', $target) === 1
                ? null
                : 'a tel link with no number in it.';
        }

        return 'a `' . $scheme . ':` destination. Only https, mailto and tel are allowed; anything '
            . 'else is either stripped at render time or leaves the product for somewhere this '
            . 'control cannot follow. If a new scheme is genuinely needed, add it here on purpose.';
    }

    private function internalPathProblem(string $locale, string $target): ?string
    {
        $parts    = parse_url($target);
        $path     = rtrim((string) ($parts['path'] ?? ''), '/');
        $fragment = isset($parts['fragment']) ? rawurldecode((string) $parts['fragment']) : '';
        $trimmed  = trim($path, '/');

        if ($trimmed === 'platform/docs' || $trimmed === 'platform/docs/search') {
            return $fragment === '' ? null : $this->unverifiableFragment();
        }

        if (str_starts_with($trimmed, 'platform/docs/')) {
            $rest = explode('/', substr($trimmed, strlen('platform/docs/')));

            if (count($rest) === 1) {
                if (DocumentationLibrary::category($locale, $rest[0]) === null) {
                    return 'names no documentation category.';
                }

                return $fragment === '' ? null : $this->unverifiableFragment();
            }

            if (count($rest) === 2) {
                $article = DocumentationLibrary::article($locale, $rest[0], $rest[1]);

                if ($article === null) {
                    return 'names no documentation article.';
                }

                if ($fragment === '') {
                    return null;
                }

                /* RESOLVED IN THE READER'S OWN LOCALE, through the library's own fallback, because
                   that is the file the reader is actually served. The ids come from the heading
                   TEXT, so the Arabic copy and the English copy of one article have different ones
                   and a single href cannot satisfy both. */
                return $this->fragmentProblem(
                    $article['body'],
                    $fragment,
                    'the ' . $article['locale'] . ' copy of `' . $article['id'] . '`'
                );
            }

            return 'has more path segments than any documentation route takes.';
        }

        /* THE SAFE SET IS ENUMERATED: the application's STATIC GET paths, the ones whose URI carries
           no parameter. Matching through the router instead — which is what this file did first —
           lets a typo be absorbed by a storefront pattern: `{storeSlug?}/cart` matches
           `/typo-page/cart` for any first segment at all, so a dead link resolves and passes. */
        if (in_array($trimmed, $this->staticRoutePaths(), true)) {
            /* NOTHING IS ACCEPTED ON TRUST, INCLUDING A FRAGMENT THIS CONTROL CANNOT READ. The ids
               on a Blade page live in the template and some of them are generated, so there is no
               corpus to resolve `#plans` against — and "every link resolves" cannot be claimed for
               a link nobody checked. The page itself is accepted; the fragment is refused with a
               sentence saying why, which is a visible cost to the writer rather than an invisible
               hole in the control. Docs articles are the opposite case and are resolved exactly,
               fragment included, in the reader's own language. */
            return $fragment === '' ? null : $this->unverifiableFragment();
        }

        /* A DESTINATION THAT NAMES A FILE IS RESOLVED AGAINST `public/`, BECAUSE THE ROUTE TABLE
           CAN ONLY EVER ANSWER "NO" FOR ONE.

           `public/` is this application's document root, so `/images/product-placeholder.png` is
           served by the web server and `Route::getRoutes()` knows nothing about it. Until
           2026-11-30 the branch below was the only one an asset path could reach, so every asset
           — the four this application serves on every page load included — was refused with
           'matches no static route', the same sentence a mistyped PAGE gets. The corpus has no
           image yet (`grep -rn '!\[' resources/docs/` finds nothing), so what that actually
           blocked was the first screenshot anybody added to a help article, with a message
           pointing at the one place that could not have helped.

           AFTER THE ROUTE CHECK AND NOT BEFORE, which is measured rather than tidy: two static
           GET routes of this application — `livewire/livewire.js` and
           `livewire/livewire.min.js.map` — look exactly like files and are served by the ROUTER,
           with nothing of that name under `public/`. Asking the filesystem first would refuse
           them. `test_a_path_that_looks_like_a_file_but_is_a_route_is_accepted_as_one` pins the
           ordering so it cannot be "simplified" back.

           THE SAFE SET IS STILL ENUMERATED, just against the right register: a file is accepted
           because `is_file()` found it where the server will look for it, not because a pattern
           matched. `test_a_real_public_asset_and_a_missing_one_are_told_apart` drives one path
           pair differing only in whether the file is on disk. */
        if (self::namesAFile($path)) {
            return $this->publicAssetProblem($path, $fragment);
        }

        return 'matches no static route in this application. Documentation may link to a page '
            . 'whose address carries no parameter; a parameterised one (a store slug, an id) is '
            . 'not a stable documentation target, so if one is genuinely needed it has to be added '
            . 'to this resolver on purpose rather than resolved by pattern.';
    }

    /**
     * Does this path name a FILE rather than a page?
     *
     * The last segment carrying an extension is the whole test, and it is deliberately the SHAPE
     * of the path rather than a list of extensions: a list of the ones a help article might link
     * (`png`, `jpg`, `pdf`, `csv`, …) is the dangerous-spelling census this repository has been
     * bitten by eight times, and it is always short by the one nobody thought of. Anything that
     * looks like a file is resolved as one; a path with no extension is a page and goes to the
     * route table, which is where every documentation page address actually lives.
     *
     * No documentation page of this application carries a dot in its last segment —
     * `test_a_missing_page_and_a_missing_file_are_refused_for_different_reasons` is what says the
     * two branches stay disjoint, and `goodLinks()` drives every real page shape through the
     * route branch.
     */
    private static function namesAFile(string $path): bool
    {
        $last = basename(rtrim($path, '/'));

        return preg_match('/\.[A-Za-z0-9]{1,8}$/', $last) === 1;
    }

    /**
     * What is wrong with an asset destination, resolved against the document root.
     *
     * CONTAINED BY `realpath`, AND DECODED FIRST. A path is percent-decoded before the filesystem
     * is touched, so a guard applied to the raw string would pass `%2e%2e` and the literal `..`
     * would be the only spelling refused; both are driven by
     * `test_the_asset_check_cannot_be_walked_out_of_the_document_root`. The corpus is ours and
     * reviewed in git, so this is not a live attack surface — it is what keeps a test harness
     * that stats paths out of a content file from statting arbitrary ones.
     *
     * A FRAGMENT ON A FILE IS REFUSED rather than ignored, for the same reason as a fragment on a
     * Blade page: `#page=3` on a PDF is a real thing, nothing here can confirm it, and "every link
     * resolves" cannot be claimed for a link nobody checked.
     */
    private function publicAssetProblem(string $path, string $fragment): ?string
    {
        $relative = ltrim(rawurldecode($path), '/');
        $root     = realpath(public_path());

        if ($root === false) {
            return 'could not be checked because the `public/` directory was not found, which '
                . 'means this control is not running where it thinks it is.';
        }

        $resolved = realpath($root . DIRECTORY_SEPARATOR . $relative);

        if ($resolved !== false && ! str_starts_with($resolved, $root . DIRECTORY_SEPARATOR)) {
            return 'climbs out of the document root. A documentation link may address a file '
                . 'inside `public/` and nothing above it.';
        }

        if ($resolved === false || ! is_file($resolved)) {
            return 'names no file under `public/`. A documentation image or download is served '
                . 'from the document root by the web server, not by the router, so the file has '
                . 'to exist at `public/' . $relative . '`. If a PAGE was meant, drop the '
                . 'extension — a page address is resolved against the route table instead.';
        }

        return $fragment === '' ? null : $this->unverifiableAssetFragment();
    }

    private function unverifiableAssetFragment(): string
    {
        return 'a fragment on a FILE. The file exists, but nothing here can confirm what a '
            . 'fragment means inside it, and a link nobody checked is not a link that resolves. '
            . 'Link to the file without the fragment.';
    }

    private function unverifiableFragment(): string
    {
        return 'a fragment on a page whose headings are written in Blade rather than in the '
            . 'corpus, so this control cannot confirm it exists. Link to the page without the '
            . 'fragment, or to a documentation article, whose fragments ARE checked.';
    }

    private function fragmentProblem(string $body, string $fragment, string $where): ?string
    {
        foreach (DocumentationRenderer::tableOfContents($body) as $heading) {
            if ($heading['id'] === $fragment) {
                return null;
            }
        }

        return 'a fragment naming no heading in ' . $where . '. Heading ids are built from the '
            . 'heading text by `DocumentationRenderer::slug`, so rewording a heading moves them.';
    }

    /** @return list<string> every GET path of this application whose URI carries no parameter. */
    private function staticRoutePaths(): array
    {
        if ($this->staticPaths !== null) {
            return $this->staticPaths;
        }

        $out = [];

        foreach (Route::getRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true) || str_contains($route->uri(), '{')) {
                continue;
            }

            $out[] = trim($route->uri(), '/');
        }

        return $this->staticPaths = array_values(array_unique($out));
    }

    // ---------------------------------------------------------------------------------------------
    // HALF ONE: THE VALIDATOR IS PROVEN, WHATEVER THE CORPUS CONTAINS
    // ---------------------------------------------------------------------------------------------

    /**
     * A body that must be rejected, AND THE REASON IT MUST BE REJECTED FOR.
     *
     * The second element is not decoration. This repository has recorded a refusal assertion that
     * passed for the wrong reason — a gateless handler's own "not found" branch answering with the
     * same status as the gate it was supposed to prove — and the shape repeats here:
     * `//example.com/a` is refused as a protocol-relative URL by the branch that exists for it AND,
     * with that branch deleted, as a path matching no route. Both are red; only one is the control
     * working. So each case names the sentence it expects, and a mutation that refuses it for some
     * other reason fails instead of passing.
     *
     * @return array<string, array{0: string, 1: string}> the body, and the reason expected
     */
    public static function brokenLinks(): array
    {
        return [
            'dead docs article' => ['See [this](/platform/docs/products/no-such-article).', 'names no documentation article'],
            'dead docs category' => ['See [this](/platform/docs/no-such-category).', 'names no documentation category'],
            'too many docs segments' => ['See [this](/platform/docs/products/add-a-product/extra).', 'more path segments'],
            'dead internal path' => ['See [this](/definitely-not-a-route-xyzzy/nope/nope).', 'matches no static route'],
            'relative target' => ['See [this](../orders/how-an-order-moves).', 'a relative destination'],
            'bare relative target' => ['See [this](how-an-order-moves).', 'a relative destination'],
            'javascript scheme' => ['See [this](javascript:alert(1)).', 'the renderer refused'],
            'data scheme' => ['See [this](data:text/html;base64,PHA+).', 'the renderer refused'],
            'autolink with a bad scheme' => ['See <javascript:alert(1)> here.', 'the renderer refused'],
            'insecure http' => ['See [this](http://example.com/page).', 'an insecure http destination'],
            'bare insecure url in prose' => ['Read more at http://example.com/thing for details.', 'an insecure http destination'],
            'empty target' => ['See [this]().', 'an empty destination'],
            'unknown fragment' => ["## Real heading\n\nSee [this](#not-a-heading).", 'no heading in this article'],
            'reference definition to a dead path' => ["See [a][b].\n\n[b]: /nope-nope-nope/x/y", 'matches no static route'],

            /* ADDED 2026-11-29, each one MEASURED against the renderer before it was written here:
               every body below is one this application turns into a real, clickable, broken link —
               or silently into no link at all — and the first version of this file saw none of
               them. */
            'www autolink, which GFM renders as insecure http' => ['Read more at www.example.com/typo for details.', 'an insecure http destination'],
            'link in a four-space-indented list item' => ["- item\n    - [nested](/platform/docs/products/no-such-article)\n", 'names no documentation article'],
            'link in a tab-indented list item' => ["- item\n\t- [nested](/platform/docs/products/no-such-article)\n", 'names no documentation article'],
            'fragment naming no heading in the TARGET article' => ['See [this](/platform/docs/products/add-a-product#what-you-need).', 'no heading in the en copy of'],
            'path absorbed by a storefront catch-all' => ['See [this](/typo-page/cart).', 'matches no static route'],
            'raw HTML anchor, which the renderer strips' => ['See <a href="/platform/docs">the centre</a> for more.', 'is raw HTML'],
            'protocol-relative target' => ['See [this](//example.com/a).', 'a protocol-relative destination'],
            'bare ftp url, which GFM autolinks' => ['Fetch it from ftp://example.com/a today.', 'a `ftp:` destination'],
            /* `allow_unsafe_links` EMPTIES an image source rather than dropping the attribute --
               measured -- so this is the empty-destination sentence and not the refused one. */
            'unsafe image source' => ['An ![x](javascript:alert(1)) here.', 'an empty destination'],

            /* ADDED 2026-11-30 (GAP-109, the asset class). A DESTINATION THAT NAMES A FILE IS
               RESOLVED AGAINST `public/` AND NOT AGAINST THE ROUTE TABLE, so its refusal has to
               say so. Until this change every one of these was refused by the route branch with
               the sentence 'matches no static route' -- the same sentence a mistyped PAGE gets --
               and so was every asset that REALLY EXISTS. A reason that cannot tell a missing file
               from a file the router simply does not know about is a reason that goes on passing
               when the file check is deleted. */
            'image whose file is absent from public/' => ['An ![x](/images/no-such-image-xyzzy.png) here.', 'names no file under `public/`'],
            'link to a stylesheet that is not there' => ['See [the sheet](/css/no-such-sheet-xyzzy.css).', 'names no file under `public/`'],
            'asset path that climbs out of the document root' => ['See [this](/images/../../composer.json).', 'climbs out of'],
            'percent-encoded climb out of the document root' => ['See [this](/images/%2e%2e/%2e%2e/composer.json).', 'climbs out of'],
            'mailto that is not an address' => ['Write to [us](mailto:not-an-address).', 'not an address'],
            'tel with no number' => ['Call [us](tel:abc).', 'no number in it'],
            'fragment on a page written in Blade' => ['See [plans](/platform/pricing#plans).', 'cannot confirm it exists'],
        ];
    }

    #[Test]
    #[DataProvider('brokenLinks')]
    public function test_the_validator_rejects_every_kind_of_broken_link(string $body, string $reason): void
    {
        DocumentationLibrary::forget();

        $problems = $this->problems('en', 'products/add-a-product', $body);

        $this->assertNotSame([], $problems,
            'The validator accepted a link it must refuse. The corpus has no body links today, so '
            . 'these fixtures are the ONLY thing standing between a dead link and a green build.');

        $this->assertStringContainsString($reason, implode("\n", $problems),
            "The link was refused, but not for the reason this case is about ({$reason}). A "
            . 'refusal for the wrong reason goes on passing after the branch it is meant to prove '
            . "is deleted. What it actually said:\n  " . implode("\n  ", $problems));
    }

    /** @return array<string, array{0: string}> a body, and it must be accepted. */
    public static function goodLinks(): array
    {
        return [
            'docs index' => ['See [the centre](/platform/docs).'],
            'docs search' => ['See [search](/platform/docs/search).'],
            'real category' => ['See [products](/platform/docs/products).'],
            'real article' => ['See [adding a product](/platform/docs/products/add-a-product).'],
            'real article in another category' => ['See [orders](/platform/docs/orders/how-an-order-moves).'],
            'https url' => ['See [the spec](https://www.w3.org/TR/WCAG21/).'],
            'mailto' => ['Write to [us](mailto:help@example.com).'],
            'own heading' => ["## Prepare the file\n\nSee [above](#prepare-the-file)."],
            'arabic heading fragment' => ["## جهّز الملف\n\nانظر [أعلاه](#جهّز-الملف)."],
            'autolink https' => ['Read <https://www.w3.org/TR/WCAG21/> for the detail.'],
            'link inside a fenced block is not a link' => ["```\n[x](/nope-nope/a/b)\n```"],

            /* ADDED 2026-11-29. The first five were REFUSED by the first version of this file or
               accepted for the wrong reason; `#what-you-need` was shipped here as a good link and
               is not a heading of `add-a-product` at all -- it is now a rejection case above. */
            'fragment naming a real heading in the target article' => ['See [this](/platform/docs/products/add-a-product#the-fields-that-matter).'],
            'link inside a tilde-fenced block is a sample, not a link' => ["~~~\n[x](/nope-nope/a/b)\n~~~"],
            'link inside an inline code span is a sample, not a link' => ['Write `[x](/nope-nope/a/b)` in the file.'],
            'raw HTML inside a fence is a sample, not a link' => ["```html\n<a href=\"/nope-nope/a/b\">x</a>\n```"],
            'angle-bracketed destination' => ['See [this](</platform/docs/products/add-a-product>).'],
            'docs path with a trailing slash' => ['See [this](/platform/docs/products/).'],
            'docs search with a query string' => ['See [search](/platform/docs/search?q=stock).'],
            'email autolink' => ['Write to help@example.com please.'],

            /* ADDED 2026-11-30 (GAP-109, the asset class). EVERY ONE OF THESE WAS REFUSED BEFORE
               THIS CHANGE, and they are real files this application serves. See
               `test_a_real_public_asset_and_a_missing_one_are_told_apart` for what that cost: the
               first screenshot anybody adds to a help article failed the build, with a message
               about the route table, for a file that was sitting in `public/`. The files are
               pinned as a premise by `test_the_public_assets_these_fixtures_name_really_exist`,
               because a fixture naming a file that is not there is how this surface already
               shipped a 'good link' pointing at a heading that does not exist. */
            'image whose file really exists under public/' => ['An ![placeholder](/images/product-placeholder.png) here.'],
            'link to a real stylesheet' => ['See [the design system](/css/store-syria-ds.css).'],
            /* `/favicon.ico` AND NOT `/robots.txt`, WHICH IS WHAT THIS FIXTURE NAMED UNTIL
               2026-12-02. `public/robots.txt` is gone: `P03-MP-01(b)` made `/robots.txt` a ROUTE so
               it could carry a `Sitemap:` directive, which needs an absolute URL a static file
               cannot know -- and the standard `try_files` would have served the file instead of the
               route. The path is still served, with more in it than before, but this validator
               resolves an ASSET by file existence under `public/` BY DESIGN (see
               `test_a_real_public_asset_and_a_missing_one_are_told_apart`, which measured that
               resolving an asset against the route table answers "no" for every asset there has
               ever been). So `/robots.txt` is no longer the right example of "a real file at the
               document root"; `favicon.ico` is. Measured: the corpus links neither, so no shipped
               article changed meaning. */
            'link to a real file at the document root' => ['See [the icon](/favicon.ico).'],
        ];
    }

    /**
     * THE PREMISE OF THE THREE ASSET FIXTURES ABOVE.
     *
     * A "good link" fixture naming something that does not exist is not a hypothetical on this
     * surface: `…/add-a-product#what-you-need` was shipped here as a good link and names no
     * heading of that article. An asset fixture has the same failure available to it in reverse —
     * once `public/` is consulted, a fixture whose file was deleted would turn the acceptance case
     * into a rejection case and read as a regression in the validator.
     */
    #[Test]
    public function test_the_public_assets_these_fixtures_name_really_exist(): void
    {
        foreach (['images/product-placeholder.png', 'css/store-syria-ds.css', 'favicon.ico'] as $relative) {
            $this->assertFileExists(public_path($relative),
                "The acceptance fixtures above link `/{$relative}` as a file this application "
                . 'really serves. It is not there, so that case is no longer measuring what it '
                . 'claims to. Point the fixture at a file that exists.');
        }
    }

    /**
     * A FILE THAT IS THERE AND A FILE THAT IS NOT MUST BE TOLD APART, AND THAT IS THE WHOLE POINT.
     *
     * Measured at HEAD before this change, through the validator itself: `/css/store-syria-ds.css`,
     * `/favicon.ico`, `/robots.txt` and `/images/product-placeholder.png` — four files this
     * application serves on every page load — were ALL refused, with the same sentence as
     * `/images/no-such-image-xyzzy.png`. (`/robots.txt` was one of those four FILES when this was
     * measured and is no longer one: `P03-MP-01(b)` replaced it with a route on 2026-12-02. The
     * measurement stands as the record of what was refused then; the path is still served, and the
     * acceptance fixture above now names `favicon.ico` instead.) `public/` is the document root, so an image or a download
     * is served by the web server and the ROUTER knows nothing about it; resolving an asset path
     * against the route table therefore answers "no" for every asset there has ever been.
     *
     * The cost was not theoretical. The corpus contains no image today (`grep -rn '!\['
     * resources/docs/` finds nothing), so the first screenshot added to a help article would have
     * failed this control, and the message it failed with — "matches no static route in this
     * application … if one is genuinely needed it has to be added to this resolver on purpose" —
     * pointed the writer at the route table, which is the one place that could never have helped.
     *
     * AND THE OLD REJECTION FIXTURE PASSED FOR THE WRONG REASON. `image with a dead internal
     * source` expected `matches no static route`, which it got — not because the file was missing
     * but because no asset path can ever be a route. It would have gone on passing with the file
     * check deleted, which is the definition of a fixture that proves nothing.
     *
     * Both directions are asserted here against one path pair that differs only in whether the
     * file is on disk, so neither can be satisfied by a validator that answers the same way twice.
     */
    #[Test]
    public function test_a_real_public_asset_and_a_missing_one_are_told_apart(): void
    {
        DocumentationLibrary::forget();

        $present = $this->problems('en', 'products/add-a-product',
            'An ![x](/images/product-placeholder.png) here.');

        $absent = $this->problems('en', 'products/add-a-product',
            'An ![x](/images/product-placeholder-xyzzy.png) here.');

        $this->assertSame([], $present,
            'A file that this application really serves from `public/` was refused. The control '
            . 'then blocks the first screenshot anybody puts in a help article.');

        $this->assertNotSame([], $absent,
            'A file that is NOT in `public/` was accepted, so a mistyped image source reaches a '
            . 'reader as a broken image.');

        $this->assertStringContainsString('names no file under `public/`', implode("\n", $absent),
            'The missing file was refused for some other reason than its absence, so the refusal '
            . "would survive the file check being deleted. What it said:\n  "
            . implode("\n  ", $absent));
    }

    /**
     * A PAGE THAT IS NOT A ROUTE AND A FILE THAT IS NOT ON DISK ARE DIFFERENT MISTAKES.
     *
     * One sentence for both would make the asset branch untestable: every asset fixture would be
     * satisfiable by the route branch it is meant to replace. The reasons are therefore disjoint,
     * and this asserts the disjointness rather than trusting the two messages to stay different.
     */
    #[Test]
    public function test_a_missing_page_and_a_missing_file_are_refused_for_different_reasons(): void
    {
        DocumentationLibrary::forget();

        $page = implode("\n", $this->problems('en', 'products/add-a-product',
            'See [this](/definitely-not-a-route-xyzzy/nope/nope).'));

        $file = implode("\n", $this->problems('en', 'products/add-a-product',
            'An ![x](/images/no-such-image-xyzzy.png) here.'));

        $this->assertStringContainsString('matches no static route', $page);
        $this->assertStringNotContainsString('names no file under `public/`', $page,
            'A path with no file extension is a PAGE reference; telling the writer to put a file '
            . 'in `public/` would send them the wrong way.');

        $this->assertStringContainsString('names no file under `public/`', $file);
        $this->assertStringNotContainsString('matches no static route', $file,
            'An asset path was refused by the route branch as well, so an asset fixture can be '
            . 'satisfied without the file check existing at all.');
    }

    /**
     * A PATH THAT LOOKS LIKE A FILE BUT IS A ROUTE IS ACCEPTED AS A ROUTE, AND THAT IS WHY THE
     * ROUTE TABLE IS CONSULTED FIRST.
     *
     * Measured 2026-11-30 over the route table: two static GET routes of this application have a
     * last segment that matches `namesAFile()` — `livewire/livewire.js` and
     * `livewire/livewire.min.js.map` — and NEITHER has a file of that name under `public/`. They
     * are generated and served by the router. An asset check placed before the route check would
     * refuse them, which is the shape of mistake that makes a control something writers route
     * around.
     *
     * The paths are READ FROM THE ROUTE TABLE rather than written here, so this test cannot pass
     * by agreeing with a stale copy of a package's asset route, and it skips its own body with a
     * stated premise if that package ever stops registering one.
     */
    #[Test]
    public function test_a_path_that_looks_like_a_file_but_is_a_route_is_accepted_as_one(): void
    {
        DocumentationLibrary::forget();

        $filelike = array_values(array_filter(
            $this->staticRoutePaths(),
            static fn (string $uri): bool => self::namesAFile($uri) && ! is_file(public_path($uri))
        ));

        $this->assertNotSame([], $filelike,
            'PREMISE: no static route of this application has a file-shaped last segment without '
            . 'a matching file under `public/`, so the ordering this test exists to pin is '
            . 'currently unobservable. Measured on 2026-11-30 there were two '
            . '(`livewire/livewire.js`, `livewire/livewire.min.js.map`). If that is genuinely no '
            . 'longer true, the ordering is still correct and this premise needs rewriting rather '
            . 'than deleting.');

        foreach ($filelike as $uri) {
            $this->assertSame([], $this->problems('en', 'products/add-a-product',
                'See [this](/' . $uri . ').'),
                "`/{$uri}` is a static GET route of this application served by the router, with no "
                . 'file of that name under `public/`. It was refused, which means the asset check '
                . 'is running before the route check.');
        }
    }

    /**
     * THE FILESYSTEM CHECK READS A PATH OUT OF A CONTENT FILE, SO IT IS CONTAINED.
     *
     * The corpus is ours and reviewed in git, so this is not a live attack surface — it is the
     * rule that survives the day documentation is written by somebody else, and the cost of
     * getting it wrong is a test harness that stats arbitrary paths. `realpath` containment is
     * asserted in both spellings, because percent-decoding happens before the filesystem is
     * touched and a guard applied on the wrong side of it would pass the literal case and fail
     * the encoded one.
     */
    #[Test]
    public function test_the_asset_check_cannot_be_walked_out_of_the_document_root(): void
    {
        DocumentationLibrary::forget();

        /* PREMISE: the file it climbs to must really exist outside `public/`, or the refusal
           would be the ordinary "no such file" one and the containment guard would be unproven. */
        $this->assertFileExists(base_path('composer.json'),
            'PREMISE: the traversal target does not exist, so this test cannot tell a contained '
            . 'check from a missing file.');
        $this->assertFileDoesNotExist(public_path('composer.json'),
            'PREMISE: `composer.json` is inside `public/`, so climbing to it is not a climb out.');

        foreach ([
            'literal'          => '/images/../../composer.json',
            'percent-encoded'  => '/images/%2e%2e/%2e%2e/composer.json',
        ] as $spelling => $target) {
            $problems = implode("\n", $this->problems('en', 'products/add-a-product',
                'See [this](' . $target . ').'));

            $this->assertStringContainsString('climbs out of', $problems,
                "The {$spelling} climb out of the document root was not refused as one. What it "
                . "said:\n  " . $problems);
        }
    }

    #[Test]
    #[DataProvider('goodLinks')]
    public function test_the_validator_accepts_every_kind_of_good_link(string $body): void
    {
        DocumentationLibrary::forget();

        $this->assertSame([], $this->problems('en', 'products/import-from-a-file', $body),
            'The validator refused a link that is fine, which would make the control something a '
            . 'writer has to work around rather than something that helps them.');
    }

    /**
     * A FRAGMENT BELONGS TO ONE LANGUAGE'S COPY OF AN ARTICLE, AND THIS IS THE RULE A BILINGUAL
     * CORPUS HAS THAT A MONOLINGUAL ONE DOES NOT.
     *
     * Heading ids come from the heading TEXT (`DocumentationRenderer::slug`), so the Arabic copy of
     * an article and the English copy carry different ids for the same section. The docs routes
     * have no locale segment -- `setlocate` resolves the reader's language -- so one href serves
     * both files, and an Arabic article that links `#the-shape-of-it` sends an Arabic reader to a
     * fragment that exists in no page they will ever be served.
     *
     * The ids are READ FROM THE CORPUS rather than written here, so this cannot pass by agreeing
     * with a stale copy of a heading somebody has since reworded.
     */
    #[Test]
    public function test_a_cross_article_fragment_is_resolved_in_the_readers_own_language(): void
    {
        DocumentationLibrary::forget();

        $en = DocumentationLibrary::article('en', 'orders', 'how-an-order-moves');
        $ar = DocumentationLibrary::article('ar', 'orders', 'how-an-order-moves');

        $this->assertNotNull($en);
        $this->assertNotNull($ar);
        $this->assertSame('ar', $ar['locale'],
            'PREMISE: the Arabic file must really exist, or the library has handed back the '
            . 'English one and both halves of this test are measuring English headings.');

        $enId = DocumentationRenderer::tableOfContents($en['body'])[0]['id'] ?? '';
        $arId = DocumentationRenderer::tableOfContents($ar['body'])[0]['id'] ?? '';

        $this->assertNotSame('', $enId, 'PREMISE: no English heading to link to.');
        $this->assertNotSame('', $arId, 'PREMISE: no Arabic heading to link to.');
        $this->assertNotSame($enId, $arId,
            'PREMISE: the two languages produced the same heading id, so this test cannot tell '
            . 'the locales apart.');

        $link = static fn (string $id): string
            => 'See [this](/platform/docs/orders/how-an-order-moves#' . $id . ').';

        $this->assertSame([], $this->problems('en', 'products/add-a-product', $link($enId)),
            "An English article linking the English fragment `#{$enId}` was refused.");
        $this->assertSame([], $this->problems('ar', 'products/add-a-product', $link($arId)),
            "An Arabic article linking the Arabic fragment `#{$arId}` was refused.");

        $this->assertNotSame([], $this->problems('ar', 'products/add-a-product', $link($enId)),
            "An Arabic article linked `#{$enId}`, which is a heading of the ENGLISH copy only. An "
            . 'Arabic reader following it lands on a page where that fragment does not exist.');
        $this->assertNotSame([], $this->problems('en', 'products/add-a-product', $link($arId)),
            "An English article linked `#{$arId}`, which is a heading of the ARABIC copy only.");
    }

    /**
     * THE INSTRUMENT'S OWN PREMISE, AND THE REASON IT IS THE RENDERER AND NOT A REGEX.
     *
     * Everything above depends on the scan finding links at all: a scan that returns an empty list
     * makes every rejection case pass for the wrong reason, because `problems()` would be comparing
     * two empty sets over and over.
     *
     * EACH SHAPE BELOW WAS MEASURED AGAINST THE RENDERER BEFORE IT WAS WRITTEN HERE, and the last
     * four are why this file no longer reads the Markdown source. `Str::markdown` builds a
     * `GithubFlavoredMarkdownConverter`, whose autolink extension turns a bare URL, a bare
     * `www.host` and a bare email address into real anchors — the first version of this file said
     * in a comment that "CommonMark's default does not autolink it, so it renders as text and is
     * NOT a link", which is false in this application and was measured false. A `www.` autolink is
     * the one that matters: it is rendered as `http://`, insecure, by the product itself.
     */
    #[Test]
    public function test_the_scan_finds_every_shape_the_renderer_makes_clickable(): void
    {
        $body = <<<'MD'
            Inline [one](/platform/docs) and [two](https://example.com/a).

            An autolink <https://example.com/b> and a reference [three][r].

            [r]: /platform/docs/search

            A bare https://example.com/c in prose, a bare www.example.com/d, and mail to
            someone@example.com.

            ![an image](/platform/docs/e.png)

            - a list item
                - [four](/platform/docs/f) nested four spaces deep

            | heading |
            |---|
            | [five](/platform/docs/g) |
            MD;

        $found = $this->targets($body);

        foreach ([
            '/platform/docs'                => 'an inline link',
            'https://example.com/a'         => 'an inline link to an external URL',
            'https://example.com/b'         => 'an autolink',
            '/platform/docs/search'         => 'a reference definition',
            'https://example.com/c'         => 'a bare URL in prose',
            'http://www.example.com/d'      => 'a bare www host in prose',
            'mailto:someone@example.com'    => 'a bare email address in prose',
            '/platform/docs/e.png'          => 'an image source',
            '/platform/docs/f'              => 'a link in a nested list item',
            '/platform/docs/g'              => 'a link in a table cell',
        ] as $expected => $shape) {
            $this->assertContains($expected, $found,
                "The scan missed {$shape} (`{$expected}`), so every link of that shape is "
                . 'unchecked. The renderer emits it as a real anchor; this is measured.');
        }
    }

    /**
     * AND THE OTHER DIRECTION: a destination the renderer REFUSES must be reported rather than
     * silently absent, which is what makes `javascript:` a failed build instead of a word that
     * looks like a link and does nothing.
     */
    #[Test]
    public function test_a_destination_the_renderer_refuses_is_reported_rather_than_missed(): void
    {
        $links = $this->links('See [this](javascript:alert(1)).');

        $this->assertCount(1, $links, 'The renderer emitted no anchor at all for an unsafe link.');
        $this->assertNull($links[0]['target'],
            'PREMISE: `allow_unsafe_links => false` is expected to drop the destination and leave '
            . 'the anchor. If it now keeps it, the null branch in `problems()` is dead and the '
            . 'scheme whitelist is what must catch this instead.');
    }

    /** And it must NOT find a link that CommonMark does not render as one. */
    #[Test]
    public function test_the_extractor_ignores_links_inside_code(): void
    {
        $fenced = "Text.\n\n```markdown\n[x](/nope-nope-nope)\n```\n\nMore text.";

        $this->assertSame([], $this->targets($fenced),
            'A link inside a fenced code block was extracted. CommonMark renders it as text, so '
            . 'treating it as a link would make a Markdown example impossible to document.');
    }

    // ---------------------------------------------------------------------------------------------
    // HALF TWO: THE PROVEN VALIDATOR, OVER THE WHOLE CORPUS
    // ---------------------------------------------------------------------------------------------

    #[Test]
    #[DataProvider('articleBodies')]
    public function test_every_link_in_every_article_resolves(string $locale, string $id, string $body): void
    {
        DocumentationLibrary::forget();

        /* The body must be real: a front-matter parse that failed would hand this an empty string
           and the article would pass with nothing read. */
        $this->assertGreaterThan(200, strlen($body),
            "{$locale}/{$id}: the body came back too short to be the article, so this case is "
            . 'measuring a parse failure rather than its links.');

        /* AND IT MUST RENDER. The scan reads the RENDERED page, so a body that rendered to
           nothing — an exception swallowed by libxml, a renderer change, an empty file — would
           produce zero links to check and a green case. Every article in this corpus is written
           with `##` headings, so the rendered document must contain at least one. */
        $headings = (new \DOMXPath($this->render($body)))->query('//h2');

        $this->assertGreaterThan(0, $headings === false ? 0 : $headings->length,
            "{$locale}/{$id}: the rendered article contains no heading, so the link scan read "
            . 'nothing and this case proves nothing.');

        $problems = $this->problems($locale, $id, $body);

        $this->assertSame([], $problems,
            "Broken links in the documentation corpus:\n  " . implode("\n  ", $problems));
    }

    /**
     * THE SAFE SET IS REALLY POPULATED, AND REALLY NARROW.
     *
     * Every non-docs internal link is resolved against this list, so a list that came back empty
     * would refuse every such link (loud, survivable) and a list built from route PATTERNS would
     * accept a typo absorbed by `{storeSlug?}/cart` (silent, which is the failure that matters).
     */
    #[Test]
    public function test_the_enumerated_safe_set_of_internal_paths_is_what_it_claims_to_be(): void
    {
        $paths = $this->staticRoutePaths();

        $this->assertGreaterThan(100, count($paths),
            'The static-route census found almost nothing, so this control is refusing links it '
            . 'should accept.');

        foreach (['platform', 'platform/pricing', 'platform/docs', 'login'] as $expected) {
            $this->assertContains($expected, $paths, "`/{$expected}` is a real page and is missing.");
        }

        foreach (['typo-page/cart', 'platform/pricig', 'nope/nope'] as $absent) {
            $this->assertNotContains($absent, $paths,
                "`/{$absent}` is not a page of this application and must not be in the safe set.");
        }
    }

    /** The census reached both halves of the corpus. */
    #[Test]
    public function test_the_census_covers_both_locales(): void
    {
        $keys = array_keys(self::articleBodies());

        $en = count(array_filter($keys, static fn ($k) => str_starts_with($k, 'en/')));
        $ar = count(array_filter($keys, static fn ($k) => str_starts_with($k, 'ar/')));

        $this->assertGreaterThan(10, $en, 'The link census found almost no English articles.');
        $this->assertSame($en, $ar,
            "The link census covers {$en} English articles and {$ar} Arabic ones. An Arabic "
            . 'article nobody reads is an Arabic article nobody checks.');
    }
}
