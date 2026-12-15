<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `P2.5-C-01` (D-41) — the two order screens' tinted glyph tiles, one of which never painted.
 * =================================================================================================
 *
 * `/order/view` and `/order/refund_details` each open their Shipping and Billing sections with a
 * tinted square holding a glyph: an address pin and a payment card. Four hard-coded colours
 * between them, no token in sight, and the pair had drifted into two different pictures of one
 * design:
 *
 *     order/view            a tinted `<div>` WRAPS the svg (`#E8F8FF`, and
 *                           `rgba(255, 174, 189, 0.41)` in a `style` attribute), and the
 *                           `<circle>` inside it is a SECOND tint of the same colour
 *     order/refund_details  no tile at all -- the `<circle>` IS the tint (`#E8F8FF`, and
 *                           `#FFAEBD` at `fill-opacity="0.31"`)
 *
 * AND ONE OF THOSE SPELLINGS NEVER PAINTED, WHICH IS THE DEFECT THIS FILE EXISTS FOR.
 * `order/view`'s danger `<circle>` read `fill="rgba(255, 174, 189, 0.41) !important"`.
 *
 * **THE DISTINCTION THAT MATTERS, BECAUSE THE SAME TWO WORDS ARE VALID ONE TAG ATTRIBUTE AWAY.**
 * `!important` is a CSS *declaration* keyword. In the `style` ATTRIBUTE on the wrapping `<div>` it
 * is perfectly valid and that tile really did paint. In a PRESENTATION ATTRIBUTE -- `fill="…"` --
 * the value must match the `<color>` grammar and nothing else; `!important` is not part of it, so
 * the whole value is invalid, the attribute is dropped, and `fill` falls back to what the element
 * inherits. Both `<svg>` roots carry `fill="none"`, and `fill` is an inherited CSS property, so
 * the circle painted NOTHING -- not even the black an initial value would have given. A reader
 * repairing this by deleting the `!important` from the `style` attribute would have changed the
 * one that worked.
 *
 * Nothing in this repository could see it. The project's contrast instrument is a text-node
 * compositing walk, so a glyph is structurally invisible to it; this is the second defect of that
 * class this lane has found, after the four header glyphs at 1.42:1 (`AppbarGlyphInkTest`).
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A TOKEN RATHER THAN A CORRECTED HEX, AND THE FIGURES
 * -------------------------------------------------------------------------------------------------
 *
 * `#E8F8FF` is a pale cyan and `#FFAEBD` a pink. Both are fixed light-mode values, so in DARK mode
 * the screen showed two pale tiles on a `#262b33` surface. Nothing failed a contrast check,
 * because the tile is its own background and the glyph was dark ON the pale tile -- which is
 * exactly why a dark-mode sweep passed over it.
 *
 * On `.ss-iconbadge--info` / `--danger`, computed from the declared token values by the case
 * below rather than quoted from a draft:
 *
 *                 light (glyph on its tile)        dark (glyph on its tile)
 *   info          #3f3a8f on #f0eefb = 8.28:1      #b6b1ef on #1d1b3d = 8.25:1
 *   danger        #8c1d17 on #fdeeee = 8.09:1      #f3a9a4 on #2c1413 = 9.06:1
 *
 * **AND THE HONEST READING OF THOSE NUMBERS: WCAG 1.4.11 DOES NOT APPLY TO THESE GLYPHS.** They
 * are decorative, `aria-hidden="true"`, and the information is in the `<h5>` beside them -- a
 * graphic that carries nothing owes no 3:1. They are measured anyway because a tile whose ink
 * does not follow the scheme is a visible defect whether or not a success criterion names it, and
 * because a figure nobody computes is how `#E8F8FF` survived. The TILE against the page surface
 * is deliberately 1.15:1 to 1.21:1: it is a tint, not a boundary.
 */
class OrderScreenIconBadgeTest extends TestCase
{
    private const DS = 'public/css/store-syria-ds.css';

    /** The two screens, and the badge each section opens with. */
    private const SCREENS = [
        'resources/views/order/view.blade.php',
        'resources/views/order/refund_details.blade.php',
    ];

    private const VARIANTS = ['ss-iconbadge--info', 'ss-iconbadge--danger'];

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private function read(string $relative): string
    {
        $path = $this->root() . '/' . $relative;

        $this->assertFileExists($path, 'premise: ' . $relative . ' is not there');

        return (string) file_get_contents($path);
    }

    /* --------------------------------------------------------------------------------------- */

    /**
     * BOTH SCREENS DRAW THE SAME DESIGN FROM THE SAME COMPONENT, with no colour of its own.
     *
     * Scoped to the badge ELEMENT and not to the file: `order/view` is 1,900 lines of other
     * markup, and `CLAUDE.md` §3 records that a whole-file assertion answers "does this string
     * exist anywhere" -- which is how a mutation dropping one component's rule survived.
     */
    #[Test]
    public function test_both_order_screens_draw_their_glyph_tiles_from_the_component(): void
    {
        foreach (self::SCREENS as $screen) {
            $source = $this->read($screen);

            foreach (self::VARIANTS as $variant) {
                $badge = $this->badgeElement($source, $variant, $screen);

                $this->assertStringContainsString('aria-hidden="true"', $badge, sprintf(
                    '%s: the %s tile is not hidden from assistive technology. It is decorative --'
                    . ' the section name is in the <h5> beside it -- so an exposed unnamed graphic'
                    . ' is one more thing for a screen reader to announce and nothing for it to'
                    . ' say.', $screen, $variant));

                $this->assertDoesNotMatchRegularExpression(
                    '~#[0-9a-fA-F]{3,8}\b|rgba?\s*\(~', $badge, sprintf(
                        "%s: the %s tile still carries a literal colour:\n%s\n\nThe point of the"
                        . ' component is that the tint and the ink come from `--ss-info-*` /'
                        . ' `--ss-danger-*`, which have values in BOTH dark scopes. A literal here'
                        . ' is a light-mode value that stays pale on a `#262b33` surface, and it'
                        . ' fails no contrast check because the tile is its own background.',
                        $screen, $variant, $badge));

                $this->assertStringNotContainsString('!important', $badge, sprintf(
                    '%s: the %s tile is back on an `!important`. In the `style` attribute that is'
                    . ' valid and unnecessary; in a presentation attribute it voids the value.'
                    . ' Neither belongs on a tile whose colour is a token.', $screen, $variant));
            }
        }
    }

    /**
     * THE DEFECT ITSELF, AS A DEFAULT-DENY CENSUS OVER THE WHOLE VIEW TREE.
     *
     * `CLAUDE.md` §3: enumerate the safe set, because a list of dangerous spellings is short by
     * the one nobody thought of. The safe set here is "a presentation attribute whose value is a
     * colour and nothing else", so ANY `!important` inside one fails -- on a screen this lane
     * never opened, in a view somebody adds next year, in any of the SVG paint attributes rather
     * than only the two that happened to carry the bug.
     *
     * It is over `resources/views` rather than the two files, for the same reason `P05-17`'s table
     * census is: the first instance was found by reading one screen, and reading screens does not
     * scale. `themes/` is excluded deliberately -- Phase 03's storefront, four copies, another
     * lane's surface.
     */
    #[Test]
    public function test_no_view_voids_an_svg_presentation_attribute_with_important(): void
    {
        $attributes = ['fill', 'stroke', 'stop-color', 'flood-color', 'lighting-color', 'color'];
        $pattern = '~\b(' . implode('|', array_map(
            static fn (string $a): string => preg_quote($a, '~'), $attributes)) . ')\s*=\s*"([^"]*)"~i';

        $filesRead = 0;
        $offenders = [];

        $directory = $this->root() . '/resources/views';
        $this->assertDirectoryExists($directory, 'premise: the view tree is not where this census '
            . 'looked, so a clean result means nothing');

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
            $directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }

            $filesRead++;
            $source = (string) file_get_contents($file->getPathname());

            if (preg_match_all($pattern, $source, $matches, PREG_SET_ORDER) === 0) {
                continue;
            }

            foreach ($matches as $match) {
                if (stripos($match[2], '!important') === false) {
                    continue;
                }

                $offenders[] = str_replace($this->root() . '/', '', $file->getPathname())
                    . ': ' . $match[1] . '="' . $match[2] . '"';
            }
        }

        $this->assertGreaterThan(600, $filesRead, 'premise: only ' . $filesRead . ' Blade files '
            . 'were read, so "no view does this" is a statement about a census that did not run.');

        $this->assertSame([], $offenders, sprintf(
            "An SVG PRESENTATION ATTRIBUTE carries `!important`, which voids it:\n\n  %s\n\n"
            . '`!important` is a CSS declaration keyword. A presentation attribute takes a bare'
            . " <color> and nothing else, so the whole value is invalid and the attribute is\n"
            . 'dropped -- the element then paints whatever it INHERITS, which on an `<svg'
            . ' fill="none">` root is nothing at all. It does not fall back to black, it does not'
            . " warn, and no contrast harness in this repository looks at a glyph.\n\n"
            . 'Put the colour in a CSS rule (a declaration beats a presentation attribute) or'
            . ' write a bare colour. Do not simply delete the `!important`: if the value is a'
            . ' light-mode literal it is still wrong in dark mode, which is the other half of'
            . " `P2.5-C-01`.", implode("\n  ", $offenders)));
    }

    /**
     * THE COMPONENT IS TOKEN-DRIVEN AND THE TOKENS REALLY HAVE DARK VALUES.
     *
     * The second half is the one that is usually assumed. A `var(--ss-info-bg)` that resolves in
     * `:root` only is a light-mode literal with extra steps, and the screen stays pale in dark --
     * which is precisely the defect being fixed, reintroduced through the token system.
     */
    #[Test]
    public function test_the_component_is_token_driven_in_every_scheme(): void
    {
        $css = $this->withoutCssComments($this->read(self::DS));

        foreach (self::VARIANTS as $variant) {
            $block = $this->cssBlock($css, '.' . $variant);

            $this->assertDoesNotMatchRegularExpression('~#[0-9a-fA-F]{3,8}\b|rgba?\s*\(~', $block,
                '.' . $variant . ' declares a literal colour: ' . $block);

            preg_match_all('~var\(\s*(--ss-[a-z0-9-]+)\s*\)~', $block, $used);

            $this->assertNotEmpty($used[1], '.' . $variant . ' uses no token at all: ' . $block);

            foreach (array_unique($used[1]) as $token) {
                foreach ([':root, [data-ss-theme="light"]', '[data-ss-theme="dark"]'] as $scope) {
                    $this->assertMatchesRegularExpression(
                        '~' . preg_quote($token, '~') . '\s*:~',
                        $this->cssBlock($css, $scope),
                        $token . ' (used by .' . $variant . ') has no value in `' . $scope . '`, so '
                        . 'the tile does not follow the scheme.');
                }

                $this->assertSame(3, preg_match_all('~' . preg_quote($token, '~') . '\s*:~', $css),
                    $token . ' is declared in ' . preg_match_all('~' . preg_quote($token, '~') . '\s*:~', $css)
                    . ' scopes, not 3. A scheme-dependent token needs `:root`, `[data-ss-theme="dark"]` '
                    . 'AND the `prefers-color-scheme: dark` block that serves `[data-ss-theme="auto"]` '
                    . '-- a merchant who never touched the toggle is on `auto`.');
            }
        }
    }

    /**
     * THE FOUR FIGURES IN THE DOCBLOCK ARE THE ARITHMETIC, recomputed from the stylesheet.
     *
     * `CLAUDE.md` §3 on duplicated figures: a number restated in prose is only safe if something
     * checks it. These four are quoted above, so they are computed here.
     */
    #[Test]
    public function test_the_quoted_contrast_figures_are_the_arithmetic(): void
    {
        $css = $this->withoutCssComments($this->read(self::DS));

        $expected = [
            'info light' => ['--ss-info-fg', '--ss-info-bg', 'light', '8.28'],
            'info dark' => ['--ss-info-fg', '--ss-info-bg', 'dark', '8.25'],
            'danger light' => ['--ss-danger-fg', '--ss-danger-bg', 'light', '8.09'],
            'danger dark' => ['--ss-danger-fg', '--ss-danger-bg', 'dark', '9.06'],
        ];

        foreach ($expected as $label => [$fg, $bg, $scheme, $quoted]) {
            $ink = $this->resolve($css, $fg, $scheme);
            $tile = $this->resolve($css, $bg, $scheme);

            $this->assertSame($quoted, $this->ratio($ink, $tile), sprintf(
                '%s: the docblock quotes %s:1 for %s on %s, the stylesheet now gives %s:1. Either '
                . 'a token moved or the prose is stale -- fix whichever is wrong, and note that '
                . 'WCAG 1.4.11 does not apply to these glyphs (they are `aria-hidden`), so a '
                . 'figure below 3:1 is a design judgement and not automatically a failure.',
                $label, $quoted, $fg, $bg, $this->ratio($ink, $tile)));

            $this->assertGreaterThan(3.0, (float) $this->ratio($ink, $tile), sprintf(
                '%s: the glyph is at %s:1 on its own tile. It owes no success criterion, but '
                . 'below 3:1 a merchant cannot make out the shape and the tile may as well be '
                . 'empty.', $label, $this->ratio($ink, $tile)));
        }
    }

    /**
     * PREMISE FOR THE NARROWED STROKE RULE, and the reason it is a case rather than a comment.
     *
     * The component sets `fill: currentColor` on every paintable element but `stroke` only on
     * `[stroke]`. That is not tidiness: the payment-card glyph declares `stroke` on all four of
     * its paths, the address pin declares none and is a pure fill, and giving the pin a stroke at
     * the initial `stroke-width: 1` thickens a 36px glyph visibly -- in a direction no test here
     * can see. If a future glyph arrives that needs a stroke it must say so in its markup, and
     * this case is what tells the next reader that the asymmetry is deliberate.
     */
    #[Test]
    public function test_premise_the_pin_is_a_pure_fill_and_the_card_is_stroked(): void
    {
        $css = $this->withoutCssComments($this->read(self::DS));

        $this->assertMatchesRegularExpression('~\.ss-iconbadge\s+svg\s+\[stroke\]\s*\{~', $css,
            'the stroke rule is no longer narrowed to `[stroke]`. If it was widened back to the '
            . 'element list, the address pin gains a stroke it never had.');

        foreach (self::SCREENS as $screen) {
            $source = $this->read($screen);

            $info = $this->badgeElement($source, 'ss-iconbadge--info', $screen);
            $danger = $this->badgeElement($source, 'ss-iconbadge--danger', $screen);

            $this->assertSame(0, preg_match_all('~\sstroke\s*=~i', $info), $screen
                . ': the address pin now declares a stroke, so the `[stroke]` rule applies to it '
                . 'and the premise of the narrowing has changed.');

            $this->assertGreaterThan(0, preg_match_all('~\sstroke\s*=~i', $danger), $screen
                . ': the payment card declares no stroke any more, so `[stroke]` matches nothing '
                . 'and its outline is no longer repainted with the scheme.');
        }
    }

    /**
     * AND THE MARKUP SAYS WHAT THE PIXEL DOES.
     *
     * The CSS is what makes the glyph follow the scheme -- a declaration beats a presentation
     * attribute, so a path carrying `fill="#D80027"` would be repainted regardless. The attribute
     * is changed as well because one that says `#D80027` while the pixel is `var(--ss-danger-fg)`
     * is a lie left for the next reader, and `AppbarGlyphInkTest` records a reader marking a
     * glyph done on exactly that evidence.
     */
    #[Test]
    public function test_the_glyph_markup_does_not_name_a_colour_it_no_longer_paints(): void
    {
        foreach (self::SCREENS as $screen) {
            $source = $this->read($screen);

            foreach (self::VARIANTS as $variant) {
                $badge = $this->badgeElement($source, $variant, $screen);

                $this->assertSame(0, preg_match_all('~(fill|stroke)\s*=\s*"(?!none|currentColor")~i',
                    $badge), sprintf('%s: a paint attribute in the %s glyph names something other '
                        . 'than `none` or `currentColor`:%s%s', $screen, $variant, PHP_EOL, $badge));
            }
        }
    }

    /* --------------------------------------------------------------------------------------- */

    /**
     * The badge element carrying `$variant`, from its opening `<div` to the matching `</div>`.
     *
     * Walked rather than matched with a lazy `.*?`: the badge holds an `<svg>` with its own
     * nesting, and the first `</div>` after the opening tag is not the badge's.
     */
    private function badgeElement(string $source, string $variant, string $screen): string
    {
        $at = strpos($source, $variant);

        $this->assertNotFalse($at, $screen . ' does not use `' . $variant . '`. Both order screens '
            . 'draw the same two tinted tiles and `P2.5-C-01` is that they draw them from one '
            . 'component; a screen that stops using it has gone back to a literal.');

        $open = strrpos(substr($source, 0, $at), '<div');
        $this->assertNotFalse($open, $screen . ': `' . $variant . '` is not on a `<div`.');

        $depth = 0;
        $offset = $open;

        while (preg_match('~<div\b|</div\s*>~i', $source, $m, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $offset = $m[0][1] + strlen($m[0][0]);
            $depth += str_starts_with(strtolower($m[0][0]), '</') ? -1 : 1;

            if ($depth === 0) {
                return substr($source, $open, $offset - $open);
            }
        }

        $this->fail($screen . ': the `' . $variant . '` div is never closed, so the badge element '
            . 'could not be isolated -- which is itself the bug to fix.');
    }

    /**
     * The declaration block of the first rule whose selector is EXACTLY `$selector`, whitespace
     * normalised.
     *
     * Both halves of that are a correction of the first draft, and each was a real red run.
     * `strpos($css, $selector)` found nothing for the light scope, because the stylesheet writes
     * it across two lines (`:root,\n[data-ss-theme="light"] {`). And a CONTAINS match on
     * `[data-ss-theme="dark"]` is satisfied by any of the ~90 rules that merely begin with it,
     * so "the dark scope's block" would have been whichever one came first in the file.
     */
    private function cssBlock(string $css, string $selector): string
    {
        $wanted = $this->normalise($selector);
        $offset = 0;

        while (($open = strpos($css, '{', $offset)) !== false) {
            $previous = max(
                (int) strrpos(substr($css, 0, $open), '}'),
                (int) strrpos(substr($css, 0, $open), '{'),
            );

            $close = strpos($css, '}', $open);

            if ($close === false) {
                break;
            }

            if ($this->normalise(substr($css, $previous + 1, $open - $previous - 1)) === $wanted) {
                return substr($css, $open + 1, $close - $open - 1);
            }

            $offset = $open + 1;
        }

        $this->fail('no rule in ' . self::DS . ' has the selector `' . $selector . '`');
    }

    private function normalise(string $selector): string
    {
        return trim((string) preg_replace('~\s+~', ' ', $selector));
    }

    /** A token's value in one scheme, following `var()` indirection to a literal. */
    private function resolve(string $css, string $token, string $scheme): string
    {
        $scope = $scheme === 'dark' ? '[data-ss-theme="dark"]' : ':root, [data-ss-theme="light"]';

        for ($hop = 0; $hop < 5; $hop++) {
            $block = $this->cssBlock($css, $scope);

            if (preg_match('~' . preg_quote($token, '~') . '\s*:\s*([^;]+);~', $block, $m) !== 1) {
                $this->fail($token . ' has no value in `' . $scope . '`');
            }

            $value = trim($m[1]);

            if (preg_match('~^var\(\s*(--ss-[a-z0-9-]+)\s*\)$~', $value, $inner) === 1) {
                $token = $inner[1];
                /* A primitive is declared once, in `:root`, and is the same in both schemes --
                   that is what makes it a primitive. The semantic token above it is what changes,
                   so the hop leaves the scheme behind on purpose. */
                $scope = ':root';

                continue;
            }

            $this->assertMatchesRegularExpression('~^#[0-9a-fA-F]{6}$~', $value,
                $token . ' in `' . $scope . '` is `' . $value . '`, which this test cannot composite. '
                . 'If a token became an `rgba()` or an `hsl()`, the arithmetic above needs the '
                . 'compositing walk rather than a hex pair.');

            return $value;
        }

        $this->fail($token . ': more than five `var()` hops, so something is circular.');
    }

    private function ratio(string $a, string $b): string
    {
        $first = $this->luminance($a);
        $second = $this->luminance($b);

        $lighter = max($first, $second);
        $darker = min($first, $second);

        return number_format(($lighter + 0.05) / ($darker + 0.05), 2, '.', '');
    }

    private function luminance(string $hex): float
    {
        $hex = ltrim($hex, '#');

        $channel = static function (int $value): float {
            $srgb = $value / 255;

            return $srgb <= 0.03928 ? $srgb / 12.92 : (($srgb + 0.055) / 1.055) ** 2.4;
        };

        return 0.2126 * $channel((int) hexdec(substr($hex, 0, 2)))
            + 0.7152 * $channel((int) hexdec(substr($hex, 2, 2)))
            + 0.0722 * $channel((int) hexdec(substr($hex, 4, 2)));
    }

    private function withoutCssComments(string $css): string
    {
        return (string) preg_replace('~/\*.*?\*/~s', '', $css);
    }
}
