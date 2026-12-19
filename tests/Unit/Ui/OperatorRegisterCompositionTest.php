<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * P06-06 — THE OPERATOR'S REGISTER SCREENS KEEP THEIR COMPOSITION.
 * =================================================================================================
 *
 * Phase 06's `premium Super Admin UX` clause. The three slices before this one closed CONTRAST on
 * the operator surface and left COMPOSITION untouched, which the harness itself shows: on
 * 2026-12-16 `measure-superadmin-premium-live.cjs` reported **0 contrast findings in 0 groups** on
 * `/platform/host-claims`, `/platform/security-log` and `/platform/operations` across all four
 * theme/direction combinations, while every one of them was a vertical stack of equal-weight
 * full-width boxes. A screen can be perfectly legible and still tell you nothing at a glance.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE DEFECT THESE SCREENS CARRIED, MEASURED IN CHROMIUM RATHER THAN READ OFF THE SOURCE
 * -------------------------------------------------------------------------------------------------
 *
 * `.ss-card` CARRIES NO PADDING OF ITS OWN. The padding is declared on `.ss-card__body`, which
 * `<x-ss.card>` supplies and a hand-written `<div class="ss-card">` does not. Probed as
 * `operator@example.test` on the running admin: every hand-written card on both screens computed
 * `padding: 0px 0px 0px 0px`, with its first child's bounding box inset **1px** from the card's own
 * — the border. So each section's `<h2>` was printed across the rule above it.
 *
 * `test_premise_a_hand_written_ss_card_really_is_unpadded` re-measures that from the stylesheet, in
 * both directions, because the whole file rests on it: if `.ss-card` ever gains padding, the
 * `__body` requirement below becomes a style preference rather than a defect guard, and this test
 * should say so instead of passing.
 *
 * ACROSS THE FIRST-PARTY VIEW TREE the same shape appears **88 times in 34 files**; this slice owns
 * the operator's, and the figure is recorded in `docs/development/phase-6/PHASE-06-SUPER-ADMIN-UX.md`
 * §20 rather than asserted here, because the other 30 files belong to other lanes and a ratchet
 * over them would go red on somebody else's merge.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT IS ASSERTED, AND WHY EACH LIMB IS SEPARATE
 * -------------------------------------------------------------------------------------------------
 *
 * Each of the five composition properties below was ABSENT from these screens before this slice and
 * is what the redesign consists of, so each gets its own case and its own message. A single
 * "the view looks right" assertion would go red for five different reasons with one explanation.
 *
 *   the page header     a subtitle, so the h1 is not the only thing above the fold
 *   the ruled head      a real `<x-ss.stats>` band, every tile carrying an explicit `period`
 *   the split           `ss-op__split` + `ss-op__rail`, so teaching copy annotates rather than leads
 *   the sections        `ss-op-section__head`, captions outside the surfaces they introduce
 *   the cards           no hand-written `.ss-card`; `<x-ss.card>` or `.ss-alert`, both padded
 *
 * AND THE STYLESHEET IS ASSERTED THE WAY THE DESIGN SYSTEM'S OWN IS: confined by `ss-` classes, no
 * literal colour, logical properties only. Those three are not taste. The first keeps a sheet
 * loaded on a shared page from reaching an element outside the design system; the second is what
 * makes both themes correct BY CONSTRUCTION rather than by a measurement somebody has to repeat;
 * the third is what makes the Arabic page mirror without a second stylesheet — and `CLAUDE.md`
 * records that an admin RTL build is a separate vendored sheet nobody here may edit.
 *
 * COMMENTS ARE STRIPPED FIRST, in Blade and in CSS. This file's own subject is markup and selectors,
 * so the views and the sheet are full of prose naming the very strings being counted — `CLAUDE.md`
 * records eight separate times a census was satisfied, or broken, by a comment about the thing it
 * measures.
 */
final class OperatorRegisterCompositionTest extends TestCase
{
    use StripsSourceComments;

    /**
     * The operator register screens held to this composition. All are operator-only page GETs:
     * the first three were the P06-06 recompose of 2026-12-16; `/platform/verification` (the KYC
     * review queue) joined them on 2026-12-17. The count is deliberately not restated in prose —
     * `test_every_recomposed_screen_declares_the_sentence_it_must_keep` asserts VIEWS and
     * RAIL_HEADING carry the same keys, which is the figure that would otherwise drift.
     */
    private const VIEWS = [
        '/platform/host-claims' => 'resources/views/superadmin/host_claims.blade.php',
        '/platform/security-log' => 'resources/views/superadmin/security_log.blade.php',
        '/platform/incidents' => 'resources/views/superadmin/platform_incidents/index.blade.php',
        '/platform/verification' => 'resources/views/kyc/queue.blade.php',
        '/platform/support-access' => 'resources/views/superadmin/support_access_queue.blade.php',
        '/platform/operator-access' => 'resources/views/iam/operator-access.blade.php',
        '/platform/staff' => 'resources/views/superadmin/operator_staff.blade.php',
        '/platform/revenue' => 'resources/views/superadmin/platform_revenue.blade.php',
        '/platform/analytics' => 'resources/views/platform/analytics.blade.php',
    ];

    /**
     * THE TEACHING SENTENCE EACH SCREEN KEEPS, keyed by screen rather than written once.
     *
     * This slice DEMOTED the copy that explained each register from the first and widest block on
     * the page to the margin rail. It did not delete it, and deleting it is not the same change —
     * which a reader cannot tell from a diff that moves a hundred lines. Each screen heads that
     * copy in its own words, so a single literal would have been satisfied by the one screen that
     * happens to use it and silent about the others.
     */
    private const RAIL_HEADING = [
        '/platform/host-claims' => "__('What this screen is for')",
        '/platform/security-log' => "__('What this screen is for')",
        '/platform/incidents' => "__('What this log is for')",
        '/platform/verification' => "__('What this screen is for')",
        '/platform/support-access' => "__('What this screen is for')",
        '/platform/operator-access' => "__('What this screen is for')",
        '/platform/staff' => "__('What this screen is for')",
        '/platform/revenue' => "__('What this screen is for')",
        '/platform/analytics' => "__('What this screen is for')",
    ];

    private const SHEET = 'public/css/store-syria-premium-operator.css';

    private const PARTIAL = 'resources/views/layouts/includes/store-syria-premium-operator.blade.php';

    private const DS_SHEET = 'public/css/store-syria-ds.css';

    #[Test]
    public function test_every_recomposed_screen_declares_the_sentence_it_must_keep(): void
    {
        $this->assertSame(
            array_keys(self::VIEWS),
            array_keys(self::RAIL_HEADING),
            'VIEWS and RAIL_HEADING have drifted apart. A screen in one and not the other is '
            . 'either unchecked for its teaching copy or checked against a key that is not read.'
        );
    }

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private function blade(string $relative): string
    {
        $path = $this->root() . '/' . $relative;

        $this->assertFileExists($path, $relative . ' is missing.');

        return $this->sourceWithoutComments($path);
    }

    /** CSS comments only — `sourceWithoutComments()` is for PHP and Blade. */
    private function css(string $relative): string
    {
        $path = $this->root() . '/' . $relative;

        $this->assertFileExists($path, $relative . ' is missing.');

        return (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents($path));
    }

    /**
     * PREMISE, AND THE WHOLE FILE RESTS ON IT: a hand-written `.ss-card` is unpadded, because the
     * padding lives on `.ss-card__body`.
     */
    #[Test]
    public function test_premise_a_hand_written_ss_card_really_is_unpadded(): void
    {
        $ds = $this->css(self::DS_SHEET);

        $this->assertSame(
            1,
            preg_match('~\.ss-card__body\s*\{[^}]*padding:\s*var\(--ss-space-5\)~', $ds),
            'PREMISE: `.ss-card__body` no longer declares the card padding, so "a hand-written '
            . 'card is unpadded" is no longer the measured claim this file rests on. Re-measure in '
            . 'a browser before changing anything below.'
        );

        $this->assertSame(
            1,
            preg_match('~\n\.ss-card\s*\{(?<body>[^}]*)\}~', $ds, $match),
            'PREMISE: `.ss-card` is not declared as a single top-level rule any more; the '
            . 'measurement below cannot be read off this stylesheet.'
        );

        $this->assertDoesNotMatchRegularExpression(
            '~(^|;)\s*padding\s*:~',
            $match['body'],
            'PREMISE INVERTED: `.ss-card` now declares its own padding, so a hand-written card is '
            . 'no longer flush against its border and the `__body` requirement below has become a '
            . 'preference rather than a defect guard. That is good news, but this file must be '
            . 'rewritten to say so rather than left passing for the wrong reason.'
        );
    }

    /** PREMISE: the layer is a real, loaded file and both screens opt in to it. */
    #[Test]
    public function test_premise_the_premium_operator_layer_is_loaded_by_every_screen(): void
    {
        $partial = $this->blade(self::PARTIAL);

        $this->assertStringContainsString(
            "asset('css/store-syria-premium-operator.css')",
            $partial,
            'The include partial no longer links the premium operator stylesheet, so every rule in '
            . 'it is dead and the composition below is unstyled.'
        );

        $this->assertStringContainsString(
            'DesignSystemAssets::version',
            $partial,
            'The stylesheet is linked without a content-derived cache key, so a change to it will '
            . 'be served from a browser cache against the new markup. `DesignSystemAssets` exists '
            . 'because two hand-bumped literals had already disagreed.'
        );

        foreach (self::VIEWS as $uri => $relative) {
            $source = $this->blade($relative);

            $this->assertStringContainsString(
                "@include('layouts.includes.store-syria-premium-operator')",
                $source,
                $uri . ' does not include the premium operator layer, so its composition classes '
                . 'resolve to nothing and the page renders as an unstyled stack.'
            );

            $this->assertStringContainsString(
                "@include('layouts.includes.store-syria-ds')",
                $source,
                $uri . ' does not include the design system, which the premium layer extends. '
                . 'Order matters: the premium layer must come second or it is overridden by the '
                . 'file it exists to extend.'
            );

            $this->assertLessThan(
                strpos($source, "@include('layouts.includes.store-syria-premium-operator')"),
                strpos($source, "@include('layouts.includes.store-syria-ds')"),
                $uri . ' includes the premium operator layer BEFORE the design system. At equal '
                . 'specificity source order decides, so the trims and seats in the premium layer '
                . 'are silently overridden.'
            );
        }
    }

    /** The page header carries a subtitle — one of 46 operator surfaces did, before this slice. */
    #[Test]
    public function test_each_register_screen_declares_a_page_subtitle(): void
    {
        foreach (self::VIEWS as $uri => $relative) {
            $this->assertStringContainsString(
                "@section('page-subtitle')",
                $this->blade($relative),
                $uri . ' no longer declares `page-subtitle`. The layout renders that section only '
                . 'when a view defines it (`@hasSection`), so removing it leaves the h1 alone '
                . 'above the fold and the screen says nothing about itself until the rail is read.'
            );
        }
    }

    /** The ruled head: a real stats band, and every tile states its period. */
    #[Test]
    public function test_each_register_screen_opens_with_a_summary_band(): void
    {
        foreach (self::VIEWS as $uri => $relative) {
            $source = $this->blade($relative);

            $this->assertStringContainsString(
                '<x-ss.stats class="ss-op-band"',
                $source,
                $uri . ' no longer opens with a summary band. Before this slice four of the 46 '
                . 'declared operator surfaces carried one, and the state of the register was '
                . 'below the longest paragraph on the page.'
            );

            /* To the self-closing `/>`, not to the first `>`: a tile's value is an expression
               and `$trail->count()` carries a `>` of its own, which truncated the match and read
               as a missing `period` on a tile that declares one. */
            preg_match_all('~<x-ss\.stat\b.*?/>~s', $source, $statTiles);

            /* A BAND TILE MAY ALSO BE A `<x-ss.figure>` CARRIER — added 2026-12-18 for
               `/platform/analytics`, whose six count tiles are carriers by GAP-152 / P05-04 and
               must NOT be converted back to `<x-ss.stat>`. This is an extension, not a relaxation:
               `components/ss/figure.blade.php` RENDERS THROUGH `<x-ss.stat>`, passing
               `:period="$figure->period()"` and `:hint="$figure->hint()"` off a `CaveatedFigure`
               it refuses to render without — so a figure tile carries its period and its
               disclosure BY CONSTRUCTION, which is a STRONGER guarantee than the `:period=` this
               case checks on a hand-written stat tile. Each shape keeps its own requirement below:
               a stat tile must state `:period=`; a figure tile must pass a `:figure=` carrier, the
               thing that supplies the period it cannot omit. (Both regexes scan the whole source,
               as the stat one always has — a `<x-ss.figure>` anywhere throws at render without a
               `CaveatedFigure`, so there is no looser spelling to let through.) */
            preg_match_all('~<x-ss\.figure\b.*?/>~s', $source, $figureTiles);

            $this->assertNotSame(
                [],
                array_merge($statTiles[0], $figureTiles[0]),
                $uri . ' declares a band with no tiles in it.'
            );

            foreach ($statTiles[0] as $tile) {
                $this->assertStringContainsString(
                    ':period=',
                    $tile,
                    $uri . ' has a stat tile with no period: ' . $tile . "\n"
                    . '`<x-ss.stat>` requires `period` and has no default on purpose — a count '
                    . 'with no period is the commonest way a dashboard misleads.'
                );
            }

            foreach ($figureTiles[0] as $tile) {
                $this->assertStringContainsString(
                    ':figure=',
                    $tile,
                    $uri . ' has a figure tile with no carrier: ' . $tile . "\n"
                    . '`<x-ss.figure>` renders a `CaveatedFigure` and refuses an array, which is '
                    . 'how a figure and its caveats cannot be separated on the way to the screen. '
                    . 'A `<x-ss.figure>` without `:figure=` is not that.'
                );
            }
        }
    }

    /** The split and the margin rail: teaching copy annotates the record instead of leading it. */
    #[Test]
    public function test_each_register_screen_puts_its_teaching_copy_in_a_margin_rail(): void
    {
        foreach (self::VIEWS as $uri => $relative) {
            $source = $this->blade($relative);

            $this->assertStringContainsString(
                'ss-op__split',
                $source,
                $uri . ' no longer composes a split, so every block on it is the same width and '
                . 'the same weight again.'
            );

            $this->assertStringContainsString(
                'ss-op__rail',
                $source,
                $uri . ' no longer has a margin rail.'
            );

            $this->assertSame(
                1,
                preg_match('~<aside class="ss-op__rail"[^>]*aria-label=~', $source),
                $uri . ' has a rail that is not an `<aside>` with an `aria-label`. The rail is a '
                . 'complementary region: without the label a screen reader announces an unnamed '
                . 'landmark, and without the element it is not a landmark at all.'
            );

            $this->assertStringContainsString(
                self::RAIL_HEADING[$uri],
                $source,
                $uri . ' has lost the sentence that explains it. This slice DEMOTED that copy to '
                . 'the rail; it did not delete it, and deleting it is not the same change.'
            );
        }
    }

    /** Section captions sit outside the surfaces they introduce, each with its own rule. */
    #[Test]
    public function test_each_register_screen_captions_its_sections_outside_the_surface(): void
    {
        foreach (self::VIEWS as $uri => $relative) {
            $source = $this->blade($relative);

            $this->assertGreaterThanOrEqual(
                2,
                substr_count($source, 'ss-op-section__head'),
                $uri . ' no longer captions its sections. The captions are what make a run of '
                . 'blocks read as one ruled document rather than a tray of widgets.'
            );

            $this->assertSame(
                substr_count($source, '<section class="ss-op-section"'),
                substr_count($source, 'ss-op-section__title'),
                $uri . ' has a register section with no title, or a title outside a section. '
                . 'Each `aria-labelledby` on a section must resolve to the caption inside it.'
            );
        }
    }

    /**
     * THE DEFECT ITSELF: no hand-written `.ss-card` survives on either screen.
     *
     * `<x-ss.card>` renders `.ss-card` with a `.ss-card__body`, so the rendered page still has the
     * class — what must not come back is the hand-written OPENING TAG, which is the shape that has
     * no body and therefore no padding.
     */
    #[Test]
    public function test_no_register_screen_hand_writes_an_unpadded_card(): void
    {
        foreach (self::VIEWS as $uri => $relative) {
            $source = $this->blade($relative);

            preg_match_all('~<div[^>]*class="[^"]*\bss-card\b[^"]*"~', $source, $hits);

            $this->assertSame(
                [],
                $hits[0],
                $uri . ' hand-writes ' . count($hits[0]) . ' `<div class="ss-card">`: '
                . implode(' | ', $hits[0]) . "\n"
                . 'Measured in Chromium, such a card computes `padding: 0px` and its first child '
                . 'is inset 1px — the border — so the section heading is printed across the rule. '
                . 'Use `<x-ss.card>`, which supplies the `.ss-card__body` that carries the padding, '
                . 'or `.ss-alert`, which is padded in its own right.'
            );
        }
    }

    /** The stylesheet keeps the design system's three disciplines. */
    #[Test]
    public function test_the_premium_operator_stylesheet_is_confined_tokenised_and_logical(): void
    {
        $css = $this->css(self::SHEET);

        /*
         * EVERY SELECTOR IN THE SHEET — including the ones INSIDE a media query, which the first
         * version of this census could not see.
         *
         * It anchored on `(^|\})`, i.e. a selector follows the END of the previous rule. That is
         * true at the top level and false for the first rule inside `@media (min-width: 64rem) {`,
         * which follows an OPENING brace. This sheet has two media blocks and the census read 20
         * of its 22 rules — so the two rules that place the margin rail, the whole responsive half
         * of the design, were exempt from the confinement check that is the reason this case
         * exists. Measured, not reasoned: 24 opening braces, 2 at-rules, 22 rule blocks, 20
         * captured.
         *
         * `[{}]` fixes the anchor. The premise below is the part worth copying: the census asserts
         * that it SAW every rule block, so it cannot silently miss one again. A census that hunts
         * for something dangerous has to enumerate the safe set, and a count it can check itself
         * against is how it proves it did.
         */
        preg_match_all('~(^|[{}])\s*([^{}@]+?)\s*\{~s', $css, $matches, PREG_SET_ORDER);

        $selectors = [];

        foreach ($matches as $match) {
            foreach (explode(',', $match[2]) as $one) {
                $one = trim($one);

                if ($one !== '') {
                    $selectors[] = $one;
                }
            }
        }

        $this->assertNotSame([], $selectors, 'No selector was parsed out of ' . self::SHEET . '.');

        $ruleBlocks = substr_count($css, '{') - (int) preg_match_all('~@[a-zA-Z-]+[^{;]*\{~', $css);

        $this->assertSame(
            $ruleBlocks,
            count($matches),
            'PREMISE: the selector census saw ' . count($matches) . ' rule blocks and ' . self::SHEET
            . ' has ' . $ruleBlocks . '. Every rule it misses is exempt from the three checks below '
            . 'and nothing says so — which is exactly how the first version of this case let the '
            . 'two rules inside its media queries through.'
        );

        foreach ($selectors as $selector) {
            $this->assertSame(
                1,
                preg_match('~\.ss-~', $selector),
                'A selector in ' . self::SHEET . ' is not confined by an `ss-` class: ' . $selector
                . "\nThis sheet loads on a page it shares with the vendored WorkDo theme and 70 "
                . 'modules, so an unconfined selector reaches markup the design system does not own.'
            );
        }

        /* A literal colour would be correct in exactly one theme. Hex, rgb(), hsl() and the named
           blacks and whites people reach for. `currentColor` and `transparent` are not colours in
           that sense: they inherit, so they re-theme with whatever declared them. */
        foreach ([
            '~#[0-9a-fA-F]{3,8}\b~' => 'a hex colour',
            '~\brgba?\s*\(~' => 'an rgb() colour',
            '~\bhsla?\s*\(~' => 'an hsl() colour',
            '~:\s*(white|black)\s*[;}]~' => 'a named colour',
        ] as $pattern => $what) {
            $this->assertSame(
                0,
                preg_match($pattern, $css),
                self::SHEET . ' declares ' . $what . '. Every colour here must come from an '
                . '`--ss-*` token, which is re-declared under `data-ss-theme="dark"` — that is what '
                . 'makes both themes correct by construction instead of by a measurement somebody '
                . 'has to repeat on every change.'
            );
        }

        /* A physical direction would need a mirrored twin, and the admin's RTL build is a vendored
           sheet nobody here may edit. */
        foreach ([
            'margin-left', 'margin-right', 'padding-left', 'padding-right',
            'border-left', 'border-right', 'text-align: left', 'text-align: right',
        ] as $physical) {
            $this->assertStringNotContainsString(
                $physical,
                $css,
                self::SHEET . ' uses the physical property `' . $physical . '`. Use the logical '
                . 'form (`-inline-start` / `-inline-end` / `-block-start` / `-block-end`) so the '
                . 'Arabic page mirrors by construction. Half of this product is read right to left.'
            );
        }
    }
}
