<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * PHASE 03 M5 — THE OFFICIAL SITE FETCHES NOTHING FROM ANOTHER ORIGIN.
 * =================================================================================================
 *
 * The same ratchet as `ThemeEditorAssetsAreLocalTest`, aimed at the surface M5 owns, and for the
 * same measured reason: `resources/views/theme_customize/order.blade.php:89` loaded jQuery UI from
 * the vendor's PUBLIC DEMO SITE into authenticated merchant sessions, and it read as ordinary
 * markup. A review does not catch that; a ratchet does.
 *
 * The platform site raises the bar from "no third-party script" to "no off-origin request at all",
 * which is cheap to hold here and is not cheap elsewhere: these are seven static pages with two
 * local stylesheets, no web font, no icon pack and no analytics. A visitor to the company's own
 * website should not be announced to a third party by the act of reading it.
 *
 * WHAT IT CHECKS, STATED SO A LATER READER CAN TELL WHAT IT DOES NOT.
 *   - `src=` / `href=` to an absolute http(s) URL in a platform view.
 *   - `@import` and `url(...)` to an absolute http(s) URL in the site stylesheet.
 * It does NOT check the design system stylesheet, which the admin also loads and which is not this
 * milestone's to constrain, nor the LandingPage module that still owns `/`.
 *
 * -------------------------------------------------------------------------------------------------
 *  EXTENDED 2026-12-06 (`P03-A-02`, lane F) — THE ATTRIBUTE LIST WAS SHORT BY TWO SPELLINGS, BOTH
 *  MEASURED RATHER THAN IMAGINED.
 * -------------------------------------------------------------------------------------------------
 *
 * The first case above keys on `(?:src|href)="https?://`, which is a list of dangerous spellings.
 * Measured by adding both of these to `platform/faq.blade.php` and running this file: it stayed
 * GREEN, 4 passed, on
 *
 *     <link rel="stylesheet" href="//fonts.googleapis.com/css2?family=Cairo">
 *     <img srcset="https://cdn.example.com/a.png 1x">
 *
 * A protocol-relative URL is the oldest CDN spelling there is and inherits the page's scheme, and
 * `srcset` is the attribute a responsive image uses -- the one `GAP-274`'s image work makes most
 * likely to appear here. Neither is `src=` or `href=` followed by `http`.
 *
 * So the fourth case below inverts the axis: the population is EVERY absolute or protocol-relative
 * URL in a platform view, in any syntax, and the safe set is a DECLARED list with a reason per
 * entry. It is empty today, which is the measurement. An unthought-of spelling now fails by
 * default, which is the only direction that survives somebody being inventive. The original case
 * is kept exactly as it was: it names the line and the file, which the inverted one cannot do as
 * cheaply, and two assertions over the same property are not a duplicate when one of them is the
 * one that reads well in a failure message.
 *
 * COMMENTS ARE STRIPPED ON THE NEW CASE AND WERE NOT ON THE OLD ONE -- Blade `{{-- --}}` and HTML
 * `<!-- -->` as well as CSS -- because prose naming a CDN is not a CDN, and the stripping is
 * asserted in BOTH directions: a needle inside a comment must be invisible AND the same needle
 * outside one must be seen. Without the second half the case could be passing by reading nothing.
 *
 * AND THE TYPO THAT STARTED THIS, recorded because the lesson is about censuses and not about CSS:
 * `check-platform-docs-keyboard-live.cjs` cited this class as `PlatformAssetsAreLocalTest` -- the
 * word `Site` missing. A census over the harnesses' headers looking for citations of tests that do
 * not exist reported it as a SAFEGUARD CLAIMED IN PROSE AND NEVER BUILT, and the conclusion drawn
 * was to build it; the draft was most of the way written before `git status` showed `M` rather than
 * `??` on a file that was supposed to be new. **A name-not-in-the-index census cannot tell a
 * missing test from a misspelled citation, and it reports the first.** The cheap guard is to look
 * for a near-match before believing the absence, and `BrowserHarnessOwnershipTest` does.
 */
class PlatformSiteAssetsAreLocalTest extends TestCase
{
    private const VIEWS = 'resources/views/platform';
    private const CSS   = 'public/css/store-syria-platform.css';

    /**
     * EXTERNAL REFERENCES THAT ARE ALLOWED, each with the reason it is not a third-party fetch.
     *
     * EMPTY IS THE MEASUREMENT, NOT AN OVERSIGHT: nothing on this surface reaches another origin.
     * The slot exists so that the day something must, it arrives as a line with a reason a
     * reviewer reads rather than as a silent tag.
     *
     * @var array<string, string>
     */
    private const EXTERNAL_ALLOWED = [];

    /**
     * THE VIEW POPULATION, WALKED ONCE. Extracted 2026-12-06 so the fourth case does not carry a
     * second copy of this walk: a duplicated scanner is the same hazard as a duplicated figure,
     * and this repository has a measured case of the second copy being wrong AND passing.
     *
     * @return array<int, string>
     */
    private function viewFiles(): array
    {
        $dir = base_path(self::VIEWS);
        $this->assertDirectoryExists($dir, 'PREMISE: the platform site views moved.');

        /* RECURSIVE. The documentation centre added `platform/docs/`, and a glob that only looked
           at the top level would have stopped covering the views M6 wrote while still passing. */
        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (str_ends_with($file->getFilename(), '.blade.php')) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        $this->assertNotEmpty($files, 'PREMISE: no platform views found, so this would pass vacuously.');
        $this->assertGreaterThanOrEqual(15, count($files),
            'PREMISE: the site is seven pages, a layout and the documentation centre; '
            . 'fewer means the scan is wrong.');

        return $files;
    }

    /** Comments gone, in all three syntaxes a Blade view can carry one in. */
    private function withoutMarkupComments(string $raw): string
    {
        $raw = (string) preg_replace('~\{\{--.*?--\}\}~s', '', $raw);
        $raw = (string) preg_replace('~<!--.*?-->~s', '', $raw);

        return (string) preg_replace('~/\*.*?\*/~s', '', $raw);
    }

    /** @return array<int, string> */
    private function externalReferences(string $text): array
    {
        preg_match_all('~(?:https?:)?//[^\s"\'<>(){}]+~', $text, $matches);

        return $matches[0];
    }

    #[Test]
    public function test_no_platform_site_view_loads_an_asset_from_an_external_host(): void
    {
        $files = $this->viewFiles();

        $offenders = [];

        foreach ($files as $file) {
            foreach (file($file) as $n => $line) {
                /* `{{ asset(...) }}` never matches, which is the point. */
                if (preg_match('~(?:src|href)\s*=\s*["\']https?://~i', $line)) {
                    $offenders[] = str_replace(base_path() . '/', '', $file)
                        . ':' . ($n + 1) . '  ' . trim($line);
                }
            }
        }

        $this->assertSame([], $offenders,
            "A platform site view loads an asset from another origin:\n  " . implode("\n  ", $offenders));
    }

    #[Test]
    public function test_the_platform_stylesheet_imports_nothing_and_fetches_nothing(): void
    {
        $path = base_path(self::CSS);
        $this->assertFileExists($path, 'PREMISE: the platform stylesheet moved.');

        /* Comments are stripped first. The file's own header documents this rule in prose, and
           the word "@import" inside that sentence is not a declaration -- the first draft of this
           test failed against its own documentation. */
        $css = preg_replace('~/\*.*?\*/~s', '', file_get_contents($path));

        $this->assertDoesNotMatchRegularExpression('~@import~i', $css,
            'The platform stylesheet must not @import anything, local or remote.');
        $this->assertDoesNotMatchRegularExpression('~url\(\s*["\']?https?://~i', $css,
            'The platform stylesheet must not fetch from another origin.');
    }

    /**
     * THE INVERTED AXIS: ANY EXTERNAL ORIGIN, IN ANY SYNTAX.
     *
     * See this file's 2026-12-06 header block for the two spellings that passed the case above and
     * the measurement that found them. The safe set is declared; anything else is an external
     * reference by default.
     */
    #[Test]
    public function test_no_platform_view_names_an_external_origin_in_any_syntax(): void
    {
        $needle = 'https://fonts.googleapis.com/css2?family=Cairo';

        foreach ([
            'blade' => '{{-- never load ' . $needle . ' --}}',
            'html'  => '<!-- never load ' . $needle . ' -->',
            'css'   => '/* never load ' . $needle . ' */',
        ] as $syntax => $commented) {
            $this->assertSame([], $this->externalReferences($this->withoutMarkupComments($commented)),
                "PREMISE: a {$syntax} comment naming a CDN is prose about a CDN and must be "
                . 'invisible here, or every finding below may be somebody explaining an absence.');
        }

        $this->assertSame([$needle],
            $this->externalReferences($this->withoutMarkupComments('<link href="' . $needle . '">')),
            'PREMISE, AND IT IS THE HALF THAT MATTERS: the same needle OUTSIDE a comment must be '
            . 'seen. A stripper that removed everything satisfies the three above and measures '
            . 'nothing at all.');

        $found = [];

        foreach ($this->viewFiles() as $file) {
            $text = $this->withoutMarkupComments((string) file_get_contents($file));

            foreach ($this->externalReferences($text) as $reference) {
                if (array_key_exists($reference, self::EXTERNAL_ALLOWED)) {
                    continue;
                }

                $found[] = str_replace(base_path() . '/', '', $file) . ' -> ' . $reference;
            }
        }

        sort($found);

        $this->assertSame([], $found,
            "A platform page names another origin.\n\n"
            . "The official site and the documentation centre are public marketing surfaces, so an "
            . "external reference hands a third party the IP address of every visitor who opens the "
            . "pricing page, before any consent exists. It also breaks both browser harnesses' "
            . "premise -- that these pages render with no outbound network -- which would make "
            . "every contrast figure they have produced a measurement of a fallback face, "
            . "silently.\n\n"
            . "If the reference is genuinely needed, declare it in EXTERNAL_ALLOWED with the reason "
            . "it is not a third-party fetch. Do not delete this assertion.\n\nFound:\n  "
            . implode("\n  ", $found));
    }

    /**
     * EVERY COLOUR IS A TOKEN, SO DARK MODE CANNOT DRIFT.
     *
     * `store-syria-ds.css` redefines its semantic tokens under `[data-ss-theme="dark"]`. A literal
     * colour in the site stylesheet would be correct in one theme and wrong in the other, and the
     * failure is invisible until somebody looks at the page in the other mode — which is how M2
     * shipped 18 contrast failures on greentic.
     */
    #[Test]
    public function test_the_platform_stylesheet_declares_no_literal_colour(): void
    {
        $css = file_get_contents(base_path(self::CSS));

        /* Strip comments first: the file's header prose mentions colours in English and a hash in
           a sentence is not a declaration. */
        $body = preg_replace('~/\*.*?\*/~s', '', $css);

        $literals = [];
        if (preg_match_all('~#[0-9a-fA-F]{3,8}\b~', $body, $m)) {
            $literals = array_merge($literals, $m[0]);
        }
        if (preg_match_all('~\b(?:rgba?|hsla?)\s*\(~i', $body, $m)) {
            $literals = array_merge($literals, $m[0]);
        }

        $this->assertSame([], $literals,
            'The platform stylesheet must take every colour from a --ss-* token so dark mode '
            . 'cannot drift from the design system. Found: ' . implode(', ', $literals));
    }

    /**
     * EVERY TOKEN THE SITE USES IS ONE THE DESIGN SYSTEM ACTUALLY DEFINES.
     *
     * A `var(--ss-typo)` resolves to nothing and the property silently falls back to its initial
     * value — black text, no padding, no radius — with no error anywhere. Measured during M5: the
     * first draft referenced `--ss-success`, which does not exist; the token is `--ss-success-fg`.
     */
    #[Test]
    public function test_every_design_system_token_the_site_references_is_defined(): void
    {
        $site = file_get_contents(base_path(self::CSS));
        $ds   = file_get_contents(base_path('public/css/store-syria-ds.css'));

        preg_match_all('~--ss-[a-z0-9-]+~', $site, $m);
        $referenced = array_unique($m[0]);

        $this->assertNotEmpty($referenced, 'PREMISE: no tokens referenced, so this would pass vacuously.');

        $undefined = array_values(array_filter(
            $referenced,
            static fn (string $t) => preg_match('~^\s*' . preg_quote($t, '~') . '\s*:~m', $ds) !== 1
        ));

        $this->assertSame([], $undefined,
            'The platform stylesheet references design-system tokens that are not defined: '
            . implode(', ', $undefined));
    }
}
