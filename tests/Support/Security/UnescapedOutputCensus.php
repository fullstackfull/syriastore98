<?php

namespace Tests\Support\Security;

/**
 * `GAP-370` / `J43` -- EVERY PLACE THIS APPLICATION PRINTS WITHOUT ESCAPING, AND WHAT IT PRINTS.
 * =================================================================================================
 *
 * WHY THIS EXISTS. The owner's J43 decision is to stop `App\Http\Middleware\XSS` mutating stored
 * data and rely on escaping at the point of display -- *"behind a census proving every affected
 * surface escapes on output before removing the strip"*. This is that census. It is the PRECONDITION
 * of the removal, not a description of it, so it is committed on its own and the middleware is
 * untouched by the commit that adds it.
 *
 * WHAT A "RAW PRINT" IS HERE. Blade's `{{ }}` escapes; these do not:
 *
 *   - `{!! ... !!}`      the unescaped echo. Compiled inside an HTML comment too, so an
 *                        `<!-- {!! $x !!} -->` still runs -- only `{{-- --}}` is removed by Blade,
 *                        and only `{{-- --}}` is stripped here.
 *   - `<?= ...`          a PHP short echo in a Blade file. `NoRawShortEchoInPanelViewsTest` found
 *   - `<?php echo ...`   this spelling after a first census had counted `{!!` alone and missed the
 *                        store's colour being printed into the admin layout's `<style>`. Both are
 *                        in scope here, across all three view trees rather than one.
 *
 * THE SAFE SET IS ENUMERATED, NOT THE DANGEROUS ONE. CLAUDE.md §3: a list of dangerous spellings is
 * always short by the one nobody thought of -- a concatenation census keyed on `'literal' . $var`
 * was blind to `sprintf`, `implode` and a bare variable, and reported one dynamic raw-SQL site
 * where there were fifteen. So `safeShapes()` whitelists the expression shapes that are safe
 * BECAUSE OF WHAT THEY ARE, every other expression is unsafe BY DEFAULT, and an unsafe one has to
 * be named in `UnescapedOutputCensusTest::INVENTORY` with a disposition before the suite is green.
 * An unthought-of spelling therefore fails loudly instead of passing quietly.
 *
 * COMMENTS, AND THIS ONE BIT WHILE THE CENSUS WAS BEING WRITTEN. A census that reads comments can
 * be satisfied -- or broken -- by prose about the thing it measures (CLAUDE.md §3; eight
 * instances). The first draft stripped `{{-- --}}` alone and reported a raw print with an EMPTY
 * expression in `components/ss/chip.blade.php`, because a PHP block comment inside its `@php`
 * region (the slash-star form, not written out here -- a closer inside a block comment ends it)
 * explains that *"the value is numeric via round(), so `{!! !!}` carries no injection"* -- the
 * census had found the sentence saying the site is safe. So the source is read through
 * `Tests\Support\StripsSourceComments`, which strips Blade, PHP and JavaScript comments and is the
 * shared stripper nine files had private copies of; this class takes it as a reader rather than
 * growing a tenth copy.
 *
 * WHAT THIS DOES NOT COVER, deliberately, because two ratchets already do and duplicating them
 * would mean two lists to keep true:
 *
 *   - a yajra DataTable's `rawColumns()` -> `tests/Unit/Security/DataTableRawColumnsTest` (the
 *     first-party classes, 73 raw cells with a stated reason each; the vendored modules' are
 *     recorded as leads in `docs/security/P01-SECURITY-WORK-QUEUE.md` P1-SEC-80 §h).
 *   - markup built in PHP and handed to a view -> `PosController` (P1-SEC-80 round 2),
 *     `MenuBuilderEscapesStoredValuesTest`, `ReportChartsEscapeSeriesNamesTest`.
 *
 * `@json(...)` is NOT a raw print: Blade compiles it to `json_encode($x, 15)`, i.e.
 * `JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT`, so `</script>` cannot close the block.
 * It is excluded by construction (it is not one of the three spellings above), and
 * `UnescapedOutputCensusTest` asserts those flags rather than trusting this sentence.
 */
final class UnescapedOutputCensus
{
    /** The view trees this application renders from. All three are rendered; one is not editable. */
    public const TREES = ['resources/views', 'themes', 'packages/workdo'];

    /**
     * Expression shapes that are safe because of WHAT THEY ARE, each with the reason.
     *
     * Order is irrelevant; the first match wins and the reason is reported. Anchored with `^...$`
     * on the whole expression, so `__('x') . $stored` does NOT match the translation rule -- a
     * concatenation onto a safe call is a different expression and lands in the inventory.
     *
     * @return array<string, string> regex => why this shape cannot print unescaped input
     */
    public static function safeShapes(): array
    {
        return [
            // ---- escaping builders -----------------------------------------------------------
            /*
             * laravelcollective/html (the `Form::`/`Html::` facades). Every value and attribute
             * goes through `e()` in `FormBuilder::attributes()`/`entities()`; a label escapes its
             * title unless the caller passes `$escape_html = false`, and `Html::decode` is the
             * documented way to opt out. The premise test executes `Form::text` and `Form::label`
             * with a payload rather than trusting this comment.
             */
            '~^(?:\\\\)?(?:Form|Html)::~' => 'laravelcollective/html: values and attributes through e()',

            // `e()` itself, and the line-break wrapper over it.
            '~^e\(~' => 'e() -- htmlspecialchars',
            '~^nl2br\(\s*e\(~' => 'nl2br over e()',

            /*
             * The application's own escaping components.
             *   RichText::clean()               -- the HTML sanitizer (P1-SEC-75; 3,794 Unit cases)
             *   DocumentationRenderer::html()   -- CommonMark with html_input => strip
             *   DsBadge::render() / OrderStatusTone::badge() -- escape their label and title
             */
            '~^(?:\\\\)?App\\\\Support\\\\Html\\\\RichText::clean\(~' => 'RichText::clean -- the HTML sanitizer',
            '~^(?:\\\\)?App\\\\Support\\\\Docs\\\\DocumentationRenderer::html\(~' => 'DocumentationRenderer::html -- CommonMark, html_input => strip',
            '~^(?:\\\\)?App\\\\Support\\\\DsBadge::render\(~' => 'DsBadge::render -- escapes its label and title',
            '~^(?:\\\\)?App\\\\Support\\\\OrderStatusTone::badge\(~' => 'OrderStatusTone::badge -- escapes its label and title',

            /*
             * `P03-MP-01(c)`. THE ONE SHAPE HERE THAT IS SAFE BECAUSE OF ITS ENCODING RATHER THAN
             * BECAUSE OF AN ESCAPER, and it is the only JSON-LD builder on a host surface.
             *
             * The content of a `<script>` element is raw text: a character reference inside it is
             * never decoded, so `{{ }}` would put `&quot;` where a `"` belongs and every consumer
             * would read invalid JSON. There is no shape of the feature with no raw print -- which
             * is exactly the question `PlatformSiteSeo::headLinksForCurrentRequest()`'s docblock
             * answered the OPPOSITE way, by removing a print that did not need to be raw.
             *
             * So the claim is not "the values are clean". It is that
             * `PlatformSiteStructuredData::ENCODING` escapes the five HTML-significant characters
             * to `\uXXXX` wherever they occur in DATA, so no byte of data can be one of them and a
             * closing script tag cannot form. `forCurrentRequest()` only -- not `render()`, which
             * takes a caller's array and is the seam a future caller could widen. Proved by
             * executing it with a payload in
             * `UnescapedOutputCensusTest::test_premise_the_platform_structured_data_builder_cannot_emit_markup`.
             */
            '~^(?:\\\\)?App\\\\Support\\\\Seo\\\\PlatformSiteStructuredData::forCurrentRequest\(~'
                => 'PlatformSiteStructuredData::forCurrentRequest -- server-made JSON-LD, HTML-significant bytes hex-escaped',

            // ---- the application's own text, not anybody's input -----------------------------
            /*
             * A translation of a LITERAL key. The key is a constant and the value comes from
             * `lang/`, which is a file in this repository -- not from a request. A translation of a
             * VARIABLE key (`__($row->label)`) does not match: the pattern requires the quote.
             */
            '~^(?:__|trans)\(\s*[\'"]~' => 'a translated literal: the text is in lang/, not in a request',

            // Framework-made form plumbing.
            '~^csrf_field\(\s*\)$~' => 'csrf_field()',
            '~^method_field\(~' => 'method_field()',

            // ---- framework-rendered fragments -------------------------------------------------
            /*
             * A paginator's own link block and a yajra DataTable's own `<table>` skeleton. Both are
             * rendered by the framework/package from a view, and the DataTable's CELLS are a
             * different census (`DataTableRawColumnsTest`).
             */
            '~^\$[A-Za-z_][A-Za-z0-9_]*->links\(~' => 'a paginator render',
            '~^\$dataTable->table\(~' => 'a yajra DataTable skeleton; its cells are DataTableRawColumnsTest',
            '~^\$attributes->merge\(~' => 'a Blade component attribute bag: escaped by ComponentAttributeBag',
        ];
    }

    /**
     * Every Blade file of every tree, as a repository-relative path.
     *
     * @return list<string>
     */
    public static function bladeFiles(string $root): array
    {
        $paths = [];

        foreach (self::TREES as $tree) {
            $dir = $root . '/' . $tree;

            if (! is_dir($dir)) {
                continue;
            }

            $walker = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($walker as $file) {
                if ($file->isFile() && str_ends_with($file->getFilename(), '.blade.php')) {
                    $paths[] = ltrim(str_replace($root, '', $file->getPathname()), '/');
                }
            }
        }

        sort($paths);

        return $paths;
    }

    /**
     * The Blade files whose RAW bytes hold at least one of the three spellings.
     *
     * WHY A PRE-FILTER, AND WHY IT CANNOT HIDE A SITE. Stripping comments only ever DELETES text,
     * so a file whose raw bytes contain no `{!!`, no `<?=` and no `<?php echo` cannot acquire one
     * by being stripped. The pathological exception -- a comment sitting between the halves of a
     * spelling, `{!` then a comment then `! $x !!}` -- is asserted against, AND every file this
     * skips is re-read with a comment regex to prove none of them hides one, in
     * `UnescapedOutputCensusTest::test_stripping_cannot_create_a_raw_print`. So the guarantee is
     * measured over the real tree rather than argued from the paragraph above.
     *
     * IT IS A PRE-FILTER AND NOT AN OPTIMISATION, because ten of the files it skips cannot be read
     * through the stripper at all: nine Blade files are empty, and `front_end/hooks/`
     * `product_rating.blade.php` is one Blade comment from its first byte to its last.
     * `StripsSourceComments` asserts that stripping did not empty the file -- a real guard against a
     * stripper that eats code -- so those ten would fail its guard, and loosening that guard to
     * suit this census would blunt it for its nine other callers. None of the ten holds a raw
     * print, so none is skipped on a judgement call.
     *
     * @return list<string>
     */
    public static function scannableFiles(string $root): array
    {
        $scannable = [];

        foreach (self::bladeFiles($root) as $path) {
            $raw = (string) file_get_contents($root . '/' . $path);

            if (preg_match('/\{!!|<\?=|<\?php\s+echo\b/i', $raw) === 1) {
                $scannable[] = $path;
            }
        }

        return $scannable;
    }

    /**
     * Every raw-print site under `$root`.
     *
     * @param  callable(string): string  $read  a relative path -> its source WITH COMMENTS REMOVED.
     *                                          `StripsSourceComments::sourceWithoutComments()` is
     *                                          the intended argument; see the class docblock for
     *                                          why this is injected rather than done here.
     * @return list<array{path: string, line: int, expr: string, spelling: string}>
     */
    public static function sites(string $root, callable $read): array
    {
        $found = [];

        foreach (self::scannableFiles($root) as $path) {
            foreach (self::sitesIn($path, $read($path)) as $site) {
                $found[] = $site;
            }
        }

        usort($found, fn ($a, $b) => [$a['path'], $a['line'], $a['expr']] <=> [$b['path'], $b['line'], $b['expr']]);

        return $found;
    }

    /**
     * The scan of one file's comment-free source, exposed so the premise test can drive it over
     * fixtures.
     *
     * @return list<array{path: string, line: int, expr: string, spelling: string}>
     */
    public static function sitesIn(string $path, string $source): array
    {
        $sites = [];

        $patterns = [
            '{!! !!}' => '/\{!!(.*?)!!\}/s',
            '<?=' => '/<\?=(.*?)(?:\?>|$)/s',
            '<?php echo' => '/<\?php\s+echo\b(.*?)(?:;|\?>|$)/is',
        ];

        foreach ($patterns as $spelling => $pattern) {
            if (preg_match_all($pattern, $source, $matches, PREG_OFFSET_CAPTURE) === 0) {
                continue;
            }

            foreach ($matches[1] as $i => [$expr, $_]) {
                $sites[] = [
                    'path' => $path,
                    'line' => substr_count(substr($source, 0, $matches[0][$i][1]), "\n") + 1,
                    'expr' => self::normalise($expr),
                    'spelling' => $spelling,
                ];
            }
        }

        usort($sites, fn ($a, $b) => [$a['line'], $a['expr']] <=> [$b['line'], $b['expr']]);

        return $sites;
    }

    /** One line, single spaces, no surrounding whitespace -- so a reformat is not a new site. */
    public static function normalise(string $expr): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $expr));
    }

    /** The reason this expression is safe by shape, or null if it is not. */
    public static function safeReason(string $expr): ?string
    {
        foreach (self::safeShapes() as $pattern => $reason) {
            if (preg_match($pattern, $expr) === 1) {
                return $reason;
            }
        }

        return null;
    }

    /**
     * The sites that are NOT safe by shape, keyed `path :: expression`.
     *
     * Keyed by the expression and not by the line, because an absolute line citation goes stale on
     * any insertion above it (CLAUDE.md §3) and a disposition is about WHAT is printed, which does
     * not change when the file is reformatted. Two identical expressions in one file share one key
     * and therefore one disposition.
     *
     * @param  callable(string): string  $read  as `sites()`
     * @return array<string, list<int>> key => the lines it occurs on
     */
    public static function unsafeByShape(string $root, callable $read): array
    {
        $out = [];

        foreach (self::sites($root, $read) as $site) {
            if (self::safeReason($site['expr']) !== null) {
                continue;
            }

            $out[self::key($site['path'], $site['expr'])][] = $site['line'];
        }

        ksort($out);

        return $out;
    }

    public static function key(string $path, string $expr): string
    {
        return $path . ' :: ' . $expr;
    }
}
