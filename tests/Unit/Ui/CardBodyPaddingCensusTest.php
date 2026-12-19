<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `P2.5-F-03` — A HAND-WRITTEN `.ss-card` WITH NO BODY RENDERS ITS CONTENT AGAINST THE BORDER.
 * =================================================================================================
 *
 * THE DEFECT. `public/css/store-syria-ds.css` splits the premium card in two: `.ss-card` is the
 * FRAME — surface, border, radius, `overflow: hidden`, column flex — and the padding lives on
 * `.ss-card__body`, with `.ss-card__body--flush` as the DECLARED zero-padding opt-out.
 * `components/ss/card.blade.php` always emits a body; a hand-written `<div class="ss-card">` does
 * not. So hand-written content with no body and no padding of its own sits flush against the
 * frame: a heading printed across the rule above it, a `<select>` touching the border.
 *
 * MEASURED IN CHROMIUM, not read off the source, by
 * `tests/Support/bin/measure-card-body-padding-live.cjs` on the dev fixture with `APP_DEBUG=false`
 * and `DEBUGBAR_ENABLED=false`, 1440×900 at `deviceScaleFactor: 2`, in all four
 * theme/direction combinations:
 *
 *     BEFORE   218 cards measured, 212 with `padding: 0px` and no body, across 18 screens
 *     AFTER    220 cards measured, ZERO
 *
 * The signature of the defect is `padding 0` with the first child's border box inset **1px** from
 * the card's own — the border, and nothing else.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE SAFE SET IS ENUMERATED, NOT THE DANGEROUS ONE
 * -------------------------------------------------------------------------------------------------
 *
 * `CLAUDE.md` records that a census hunting for something dangerous is always short by the spelling
 * nobody thought of — a concatenation census keyed on `'literal' . $var` reported ONE dynamic raw
 * SQL site where there were fifteen. So a card here is SAFE only for one of four stated reasons,
 * and anything else is unpadded BY DEFAULT:
 *
 *   1. its content is inside an element whose class begins `ss-card__body` (the padded body, or
 *      the `--flush` opt-out, which is a declaration rather than an accident);
 *   2. the card element itself carries such a class;
 *   3. the card element itself carries a real padding utility — Bootstrap's `p-3` and friends,
 *      which `public/assets/css/style.css` ships and the admin layout loads on every page — or an
 *      inline `style` declaring padding;
 *   4. the PAGE declares its own `.ss-card` rule with padding, and so does not use the design
 *      system's split at all.
 *
 * LIMB 4 IS NOT A CONVENIENCE, AND LEAVING IT OUT WOULD HAVE PRODUCED THREE FALSE FINDINGS. The
 * three standalone marketing pages — `unsubscribe`, `membership`, `communication-preferences` —
 * render their own `<html>`, never load `store-syria-ds.css`, and set `.ss-card { padding: 28px
 * 24px }` in `marketing/partials/page-styles.blade.php`. Their cards are padded; the design
 * system's frame/body split is simply not the mechanism. `CLAUDE.md`'s rule is the general case:
 * a census over source is a census of a different document than the reader gets.
 *
 * AND LIMB 3 IS WHY THIS FILE'S FIGURE DIFFERS FROM THE ONE `PHASE-06-SUPER-ADMIN-UX.md` §21
 * RECORDS. That slice measured "88 across 34 views" on its own parent; the same tree under this
 * safe set gives 82 unpadded, plus 4 cards padded by `p-3` in three files and 3 padded by their
 * own page rule — 89 cards with no `ss-card__body` in 35 files. The two counts are one element and
 * one file apart and they are answering different questions: "has no `ss-card__body`" is not the
 * same as "renders flush", and only the second is a defect.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT A CLASS-NAME CENSUS CANNOT SEE, AND WHY THE BROWSER HAD THE LAST WORD
 * -------------------------------------------------------------------------------------------------
 *
 * `reports/stock_report.blade.php` wrapped its DataTable in `<div class="card-body ...">` —
 * Bootstrap's OWN body, which the vendored theme ships — and read as padded to anyone scanning
 * class names. It was not. `public/assets/css/style.css` declares
 * `.card-body { padding: var(--bs-card-spacer-y) var(--bs-card-spacer-x) }` and declares those two
 * custom properties ON `.card`, never on `:root`. Inside an `.ss-card` with no `.card` ancestor
 * they resolve to nothing, the declaration is INVALID, and the computed padding is `0px` —
 * measured: `padding: 0px`, `--bs-card-spacer-y` unset, `closest('.card')` null, first table cell
 * **1px** from the card's edge. The class was decoration. That is why `card-body` is NOT in the
 * safe set above, and why the repair there replaced it rather than adding beside it.
 *
 * COMMENTS ARE STRIPPED FIRST, in three syntaxes. This file's subject is markup, so the views are
 * full of prose naming the very strings being counted. `CLAUDE.md` records eight occasions on
 * which a census was satisfied — or broken — by a comment about the thing it measures, and a
 * FOURTH syntax measured 2026-12-13: `resources/views/` holds 608 JavaScript `//` comment lines
 * across 80 views that a Blade-only strip reads as live code.
 *
 * -------------------------------------------------------------------------------------------------
 *  BOTH DIRECTIONS
 * -------------------------------------------------------------------------------------------------
 *
 * A census that reports zero because it is looking at nothing reads exactly like one that looked.
 * So: the premise cases re-measure the stylesheet in both directions; the detector is driven over
 * a fixture carrying one example of every shape, safe and unsafe; the view tree's card population
 * is asserted non-trivial; and the `--flush` cards are named one by one, because `--flush` is the
 * escape hatch and a future change could otherwise silence this file by declaring a padded card
 * flush. Proved by reintroducing a bare card into a real view and watching this file fail.
 */
final class CardBodyPaddingCensusTest extends TestCase
{
    /** Where first-party views live. Both trees, because `themes/` is first-party and editable. */
    private const ROOTS = ['resources/views', 'themes'];

    /**
     * THE HAND-WRITTEN CARDS THAT ARE DELIBERATELY FLUSH, each with the reason it is.
     *
     * Every one was judged against the RENDERED box, not the markup: each is a card whose every
     * direct child already carries the card body's own inline inset, edge to edge, so a padded
     * body would inset it twice and pull a full-bleed divider away from the frame.
     */
    private const DELIBERATELY_FLUSH = [
        // `<x-ss.report-filter>` is an `.ss-toolbar`: `padding: var(--ss-space-4) var(--ss-space-5)`
        // and a `border-block-end` meant to run the full width of its container.
        'resources/views/reports/index.blade.php' => 1,
        // A full-bleed row list: `.ss-sort-item` carries `padding-inline: var(--ss-space-5)` and a
        // divider per row, and the zero state is `.ss-empty`, which pads itself.
        'resources/views/attribute_option/index.blade.php' => 1,
        // Either `<x-ss.empty>` (self-padding) or a `.ss-table-wrap`, whose cells carry
        // `padding-inline: var(--ss-space-4)`.
        'resources/views/superadmin/support_access_console_slice.blade.php' => 1,
        // Nothing but `<x-ss.empty>`.
        'resources/views/marketing/campaigns/index.blade.php' => 1,
        // Predates this slice: the same `.ss-sort-list` of `.ss-sort-item` rows as the attribute
        // options above, under a padded header, with two hidden inputs that paint nothing.
        'resources/views/theme_customize/order.blade.php' => 1,
        // The four below also predate this slice and are the pattern the three above copy: a
        // `.ss-table-wrap` holding an `.ss-table`, whose cells carry
        // `padding-inline: var(--ss-space-4)`, under a padded `.ss-card__header`.
        'resources/views/setting/webhook_setting.blade.php' => 1,
        'resources/views/setting/pixel_field_setting.blade.php' => 1,
        'resources/views/setting/currency_setting.blade.php' => 1,
        // A horizontally scrolling board: `.ss-board-wrap` is what stops the whole page scrolling
        // sideways, and an inset here would be an inset inside the scroller.
        'resources/views/order/kanban.blade.php' => 1,
    ];

    /**
     * THE ONE CARD IN THE TREE WHOSE ELEMENT BOUNDARY CANNOT BE FOUND LEXICALLY, and the window
     * the census falls back to for it.
     *
     * `theme_customize/customize.blade.php` renders a `@if`-conditional form whose `<div>`s do not
     * balance as text -- the file ends one `<div>` deep -- so a depth walk from this card's
     * opening tag never reaches a closing tag and the card can be bounded only by what follows it.
     * Bounding it at EOF is what a draft of this census did in another language, and it CREDITS
     * anything later in the file; refusing it outright reports a card that really does carry a
     * `.ss-card__body` as its first child. So the window is the text up to the NEXT `.ss-card`
     * opening tag, which is tighter than the file and wider than nothing, and the set is named
     * here so that a second such card is read by somebody rather than quietly admitted.
     */
    private const BOUNDED_BY_THE_NEXT_CARD = [
        'resources/views/theme_customize/customize.blade.php:49',
    ];

    /** The pages that declare their own padded `.ss-card` instead of loading the design system. */
    private const OWN_STYLESHEET = [
        'resources/views/marketing/unsubscribe.blade.php',
        'resources/views/marketing/membership.blade.php',
        'resources/views/marketing/communication-preferences.blade.php',
    ];

    #[Test]
    public function test_premise_the_design_system_puts_the_card_padding_on_the_body(): void
    {
        $css = $this->cssWithoutComments('public/css/store-syria-ds.css');

        $frame = $this->ruleBody($css, '.ss-card');
        $this->assertNotNull($frame, 'public/css/store-syria-ds.css no longer declares `.ss-card`.');
        $this->assertStringNotContainsString(
            'padding',
            $frame,
            'PREMISE INVERTED: `.ss-card` now declares its own padding, so a hand-written card is no '
            . 'longer flush and this whole file is a style preference rather than a defect guard. '
            . 'Read it again before deleting it.'
        );

        $body = $this->ruleBody($css, '.ss-card__body');
        $this->assertNotNull($body, 'public/css/store-syria-ds.css no longer declares `.ss-card__body`.');
        $this->assertStringContainsString(
            'padding: var(--ss-space-5)',
            $body,
            'PREMISE: `.ss-card__body` is what carries the card padding, and the fix in 27 views '
            . 'depends on it.'
        );

        $flush = $this->ruleBody($css, '.ss-card__body--flush');
        $this->assertNotNull($flush, '`.ss-card__body--flush` is the declared opt-out and must exist.');
        $this->assertStringContainsString('padding: 0', $flush);
    }

    #[Test]
    public function test_no_first_party_view_leaves_a_hand_written_card_unpadded(): void
    {
        $unpadded = [];
        $cards = 0;

        foreach ($this->viewFiles() as $path) {
            foreach ($this->handWrittenCards($path) as $card) {
                $cards++;
                if ($card['safe'] === null) {
                    $unpadded[] = $path . ':' . $card['line'] . '  <' . $card['tag']
                        . ' class="' . $card['classes'] . '">';
                }
            }
        }

        /*
         * THE CENSUS'S OWN LIVENESS. "Zero unpadded cards" and "zero cards looked at" print the
         * same, and this project has recorded that false reading often enough that an unproven
         * clean run is not evidence. 144 hand-written cards in 83 files were measured on the tree
         * this file was written against; the floor is deliberately well below that so an ordinary
         * removal does not fail here, while a scan that has stopped working does.
         */
        $this->assertGreaterThan(
            100,
            $cards,
            'The census found almost no hand-written `.ss-card` elements, which means it has '
            . 'stopped reading the view tree rather than that the tree has stopped using cards.'
        );

        $this->assertSame(
            [],
            $unpadded,
            "A hand-written `.ss-card` renders its content against the frame.\n"
            . "Wrap it in `<div class=\"ss-card__body\">`, or — if zero padding is really intended, "
            . "because every child already carries the card's own inset — in "
            . "`<div class=\"ss-card__body ss-card__body--flush\">` and add it to "
            . "self::DELIBERATELY_FLUSH with the reason.\n"
            . 'Unpadded: ' . implode(', ', $unpadded)
        );
    }

    #[Test]
    public function test_the_deliberately_flush_cards_are_exactly_the_declared_ones(): void
    {
        /*
         * `--flush` IS THE ESCAPE HATCH, so it is the one way this file could be silenced without
         * fixing anything: declare a padded card flush and the case above goes green. The set is
         * therefore named, per view and per count, and a new one has to be argued for here.
         */
        $found = [];

        foreach ($this->viewFiles() as $path) {
            $source = $this->viewCode($path);
            $n = preg_match_all('/ss-card__body--flush/', $source);
            if ($n > 0 && ! str_contains($path, 'components/ss/card.blade.php')) {
                $found[$path] = $n;
            }
        }

        /*
         * The component itself is excluded above: it writes the modifier conditionally from its
         * `flush` prop, which is the mechanism rather than a use of it.
         */
        $handWritten = array_filter(
            $found,
            fn (string $p) => $this->handWrittenCardCount($p) > 0,
            ARRAY_FILTER_USE_KEY
        );

        ksort($handWritten);
        $expected = self::DELIBERATELY_FLUSH;
        ksort($expected);

        $this->assertSame(
            $expected,
            $handWritten,
            'The set of hand-written `.ss-card`s that opt out of padding has changed. Each one '
            . 'must be a card whose every child already carries the body\'s inset — a full-bleed '
            . 'row list, a table, a self-padding empty state — and must be named in '
            . 'self::DELIBERATELY_FLUSH with the reason it is one.'
        );
    }

    #[Test]
    public function test_the_pages_that_declare_their_own_card_padding_are_exactly_the_declared_ones(): void
    {
        $found = [];

        foreach ($this->viewFiles() as $path) {
            if ($this->handWrittenCardCount($path) > 0 && $this->declaresItsOwnPaddedCard($path)) {
                $found[] = $path;
            }
        }

        sort($found);
        $expected = self::OWN_STYLESHEET;
        sort($expected);

        $this->assertSame(
            $expected,
            $found,
            'A view now declares its own `.ss-card` padding. That takes its cards out of the '
            . 'design system\'s frame/body split, so it is a decision rather than an oversight '
            . 'and belongs in self::OWN_STYLESHEET — or the rule belongs in '
            . 'public/css/store-syria-ds.css instead.'
        );
    }

    #[Test]
    public function test_only_the_declared_card_is_bounded_by_the_next_card_rather_than_its_own_close(): void
    {
        $fallbacks = [];

        foreach ($this->viewFiles() as $path) {
            foreach ($this->handWrittenCards($path) as $card) {
                if ($card['safe'] === 'padded-body-inside-an-unbounded-card') {
                    $fallbacks[] = $path . ':' . $card['line'];
                }
            }
        }

        sort($fallbacks);
        $expected = self::BOUNDED_BY_THE_NEXT_CARD;
        sort($expected);

        $this->assertSame(
            $expected,
            $fallbacks,
            'A hand-written `.ss-card` whose closing tag cannot be found lexically is credited on a '
            . 'weaker window than the rest. That is one declared card today. A new one means either '
            . 'a view whose `<div>`s no longer balance as text, or a card this census is now '
            . 'guessing about: read it, and either balance the markup or add it here with its reason.'
        );
    }

    #[Test]
    public function test_the_detector_reports_every_unsafe_shape_and_credits_every_safe_one(): void
    {
        /*
         * THE INSTRUMENT'S OWN CONTROL. Without this, every assertion above passes when the
         * detector matches nothing at all — the failure mode `CLAUDE.md` records as a census that
         * stops looking at part of its subject reading exactly like one that looked and found
         * nothing. One example of each limb, safe and unsafe, in one fixture.
         */
        $fixture = <<<'BLADE'
        <div class="ss-card">UNSAFE a: bare card</div>
        <div class="ss-card mt-3"><p>UNSAFE b: a utility that is not padding</p></div>
        <div class="ss-card p-0"><p>UNSAFE c: p-0 is zero padding, not padding</p></div>
        <div class="ss-card"><div class="ss-card__header">h</div><p>UNSAFE d: header but no body</p></div>
        <div class="ss-card"><p>UNSAFE e: the body belongs to a NESTED card</p>
            <div class="ss-card"><div class="ss-card__body">SAFE</div></div></div>
        {{-- <div class="ss-card">a comment, not a card</div> --}}
        <div class="ss-card"><div class="ss-card__body"><p>SAFE a</p></div></div>
        <div class="ss-card"><div class="ss-card__body ss-card__body--flush"><p>SAFE b</p></div></div>
        <div class="ss-card ss-card__body"><p>SAFE c: the body class on the card</p></div>
        <div class="ss-card p-3"><p>SAFE d: a real padding utility</p></div>
        <div class="ss-card" style="padding: 20px"><p>SAFE e: inline padding</p></div>
        <script>
            // <div class="ss-card">a JS line comment, not a card</div>
            const x = 'https://example.test/not-a-comment';
        </script>
        BLADE;

        $cards = $this->cardsIn($this->codeOf($fixture), false);

        $unsafe = array_values(array_map(
            fn (array $c) => trim(preg_replace('/\s+/', ' ', $c['sample'])),
            array_filter($cards, fn (array $c) => $c['safe'] === null)
        ));
        $safe = array_values(array_map(
            fn (array $c) => $c['safe'],
            array_filter($cards, fn (array $c) => $c['safe'] !== null)
        ));

        $this->assertCount(5, $unsafe, 'The detector missed an unsafe shape: ' . json_encode($unsafe));
        foreach (['a', 'b', 'c', 'd', 'e'] as $letter) {
            $this->assertTrue(
                (bool) array_filter($unsafe, fn (string $s) => str_contains($s, 'UNSAFE ' . $letter . ':')),
                'The detector did not report UNSAFE ' . $letter . '.'
            );
        }

        $this->assertSame(
            [
                /* the NESTED card of UNSAFE e, which is itself padded and must read as such */
                'padded-body-inside',
                'padded-body-inside',
                'padded-body-inside',
                'body-class-on-the-card-itself',
                'padding-utility-on-the-card',
                'inline-padding-style',
            ],
            $safe,
            'The detector refused a card that is padded, which would make this file fail on correct '
            . 'markup: ' . json_encode($safe)
        );

        $this->assertCount(
            11,
            $cards,
            'The comment forms are not being stripped: a `{{-- --}}` card and a card inside a '
            . 'JavaScript `//` comment are both prose, and `https://` is not a comment at all.'
        );
    }

    // ---------------------------------------------------------------------------------------------
    //  the census
    // ---------------------------------------------------------------------------------------------

    /** @return list<string> every first-party Blade file, repository-relative. */
    private function viewFiles(): array
    {
        $out = [];

        foreach (self::ROOTS as $root) {
            $dir = $this->repo() . '/' . $root;
            if (! is_dir($dir)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if ($file->isFile() && str_ends_with($file->getFilename(), '.blade.php')) {
                    $out[] = $root . '/' . ltrim(str_replace($dir, '', $file->getPathname()), '/');
                }
            }
        }

        sort($out);

        return $out;
    }

    private function repo(): string
    {
        return dirname(__DIR__, 3);
    }

    /** The view's code: Blade comments, and JavaScript and CSS comments inside their own blocks. */
    private function viewCode(string $relative): string
    {
        $path = $this->repo() . '/' . $relative;
        $this->assertFileExists($path);

        return $this->codeOf((string) file_get_contents($path));
    }

    private function codeOf(string $raw): string
    {
        $blank = fn (string $text) => preg_replace('/[^\n]/', ' ', $text);

        /* Blade first, always: `{{-- --}}` can legally contain both other comment syntaxes. */
        $src = preg_replace_callback('/\{\{--.*?--\}\}/s', fn ($m) => $blank($m[0]), $raw);

        $src = preg_replace_callback(
            '#(<script\b[^>]*>)(.*?)(</script\s*>)#si',
            function ($m) use ($blank) {
                $body = preg_replace_callback('#/\*.*?\*/#s', fn ($c) => $blank($c[0]), $m[2]);

                return $m[1] . $this->withoutJsLineComments((string) $body) . $m[3];
            },
            (string) $src
        );

        return (string) preg_replace_callback(
            '#(<style\b[^>]*>)(.*?)(</style\s*>)#si',
            fn ($m) => $m[1] . preg_replace_callback('#/\*.*?\*/#s', fn ($c) => $blank($c[0]), $m[2]) . $m[3],
            (string) $src
        );
    }

    /**
     * `//` to end of line inside a script body.
     *
     * `://` is excluded so a URL is not read as a comment, and a `//` after an odd number of
     * quotes on the line is inside a string literal. Both of those are real shapes in this tree.
     */
    private function withoutJsLineComments(string $body): string
    {
        $out = [];

        foreach (explode("\n", $body) as $line) {
            $cut = null;
            $at = 0;
            while (($at = strpos($line, '//', $at)) !== false) {
                if ($at > 0 && $line[$at - 1] === ':') {
                    $at += 2;
                    continue;
                }
                $before = substr($line, 0, $at);
                if (substr_count($before, '"') % 2 || substr_count($before, "'") % 2 || substr_count($before, '`') % 2) {
                    $at += 2;
                    continue;
                }
                $cut = $at;
                break;
            }
            $out[] = $cut === null ? $line : substr($line, 0, $cut);
        }

        return implode("\n", $out);
    }

    /** @return list<array{line:int,tag:string,classes:string,safe:?string,sample:string}> */
    private function handWrittenCards(string $relative): array
    {
        return $this->cardsIn($this->viewCode($relative), $this->declaresItsOwnPaddedCard($relative));
    }

    private function handWrittenCardCount(string $relative): int
    {
        return count($this->cardsIn($this->viewCode($relative), false));
    }

    private const TAG = '/<([A-Za-z][A-Za-z0-9-]*)((?:[^<>"\']|"[^"]*"|\'[^\']*\')*?)(\/?)>/s';

    /** @return list<array{line:int,tag:string,classes:string,safe:?string,sample:string}> */
    private function cardsIn(string $src, bool $pageDeclaresItsOwnPadding): array
    {
        $out = [];

        if (! preg_match_all(self::TAG, $src, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return $out;
        }

        foreach ($matches as $m) {
            $tokens = $this->classTokens($m[2][0]);
            if (! in_array('ss-card', $tokens, true)) {
                continue;
            }

            $tag = $m[1][0];
            $openEnd = $m[0][1] + strlen($m[0][0]);

            $safe = null;
            if ($pageDeclaresItsOwnPadding) {
                $safe = 'page-declares-its-own-padded-card';
            } elseif ($this->hasBodyToken($tokens)) {
                $safe = 'body-class-on-the-card-itself';
            } elseif ($this->hasPaddingUtility($tokens)) {
                $safe = 'padding-utility-on-the-card';
            } elseif (preg_match('/\bstyle\s*=\s*("[^"]*padding[^"]*"|\'[^\']*padding[^\']*\')/i', $m[2][0])) {
                $safe = 'inline-padding-style';
            } elseif ($m[3][0] === '') {
                $end = $this->elementEnd($src, $tag, $openEnd);
                $bounded = $end !== null;
                if (! $bounded) {
                    /* See self::BOUNDED_BY_THE_NEXT_CARD for why this window and not the file. */
                    $end = $this->nextCardOpening($src, $openEnd);
                }
                $content = substr($src, $openEnd, ($end ?? strlen($src)) - $openEnd);
                if ($this->holdsAPaddedBody($content)) {
                    $safe = $bounded ? 'padded-body-inside' : 'padded-body-inside-an-unbounded-card';
                }
            }

            $out[] = [
                'line' => substr_count(substr($src, 0, $m[0][1]), "\n") + 1,
                'tag' => $tag,
                'classes' => implode(' ', $tokens),
                'safe' => $safe,
                'sample' => substr(substr($src, $openEnd), 0, 80),
            ];
        }

        return $out;
    }

    /**
     * Does the card's own content hold a padded body?
     *
     * A NESTED `.ss-card`'s body pads the nested card, not this one, so the walk steps over a
     * nested card entirely rather than crediting what is inside it.
     */
    private function holdsAPaddedBody(string $content): bool
    {
        if (! preg_match_all(self::TAG, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return false;
        }

        $skipTo = 0;

        foreach ($matches as $m) {
            if ($m[0][1] < $skipTo) {
                continue;
            }
            $tokens = $this->classTokens($m[2][0]);
            if ($tokens === []) {
                continue;
            }
            if (in_array('ss-card', $tokens, true) && $m[3][0] === '') {
                $end = $this->elementEnd($content, $m[1][0], $m[0][1] + strlen($m[0][0]));
                $skipTo = $end ?? strlen($content);
                continue;
            }
            if ($this->hasBodyToken($tokens)) {
                return true;
            }
        }

        return false;
    }

    /** Offset of the next `.ss-card` opening tag after `$from`, or null for none. */
    private function nextCardOpening(string $src, int $from): ?int
    {
        $offset = $from;

        while (preg_match(self::TAG, $src, $m, PREG_OFFSET_CAPTURE, $offset)) {
            if (in_array('ss-card', $this->classTokens($m[2][0]), true)) {
                return $m[0][1];
            }
            $offset = $m[0][1] + strlen($m[0][0]);
        }

        return null;
    }

    /** Offset where the element's content ends, or null when the markup does not balance. */
    private function elementEnd(string $src, string $tag, int $from): ?int
    {
        $opener = '/<' . preg_quote($tag, '/') . '\b((?:[^<>"\']|"[^"]*"|\'[^\']*\')*?)(\/?)>/si';
        $closer = '/<\/' . preg_quote($tag, '/') . '\s*>/i';

        $depth = 1;
        $pos = $from;
        $length = strlen($src);

        while ($pos < $length) {
            $hasClose = preg_match($closer, $src, $c, PREG_OFFSET_CAPTURE, $pos);
            if (! $hasClose) {
                return null;
            }
            $hasOpen = preg_match($opener, $src, $o, PREG_OFFSET_CAPTURE, $pos);

            if ($hasOpen && $o[0][1] < $c[0][1]) {
                if ($o[2][0] === '') {
                    $depth++;
                }
                $pos = $o[0][1] + strlen($o[0][0]);
                continue;
            }

            if (--$depth === 0) {
                return $c[0][1];
            }
            $pos = $c[0][1] + strlen($c[0][0]);
        }

        return null;
    }

    /** @return list<string> */
    private function classTokens(string $attributes): array
    {
        if (! preg_match('/\bclass\s*=\s*("([^"]*)"|\'([^\']*)\')/si', $attributes, $m)) {
            return [];
        }

        $value = $m[2] !== '' ? $m[2] : ($m[3] ?? '');

        /*
         * A class attribute can hold a Blade expression. The literal strings inside it are class
         * names the page can really render, so they count; the expression itself does not.
         */
        $literals = [];
        if (preg_match_all('/\{\{(.*?)\}\}|\{!!(.*?)!!\}/s', $value, $expressions, PREG_SET_ORDER)) {
            foreach ($expressions as $expression) {
                $body = $expression[1] ?? '';
                if (preg_match_all('/[\'"]([^\'"]*)[\'"]/', $body . ($expression[2] ?? ''), $strings)) {
                    $literals = array_merge($literals, $strings[1]);
                }
            }
        }

        $plain = preg_replace('/\{\{.*?\}\}|\{!!.*?!!\}|@\w+\([^)]*\)/s', ' ', $value);

        return array_values(array_filter(preg_split('/\s+/', $plain . ' ' . implode(' ', $literals)) ?: []));
    }

    /** @param list<string> $tokens */
    private function hasBodyToken(array $tokens): bool
    {
        foreach ($tokens as $token) {
            if (str_starts_with($token, 'ss-card__body')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $tokens
     *
     * `p-0` is excluded on purpose: it declares zero padding, which is the defect spelled as a
     * utility rather than the fix.
     */
    private function hasPaddingUtility(array $tokens): bool
    {
        foreach ($tokens as $token) {
            if (preg_match('/^(p|px|py|pt|pb|ps|pe|pl|pr)-([1-9]\d*)$/', $token)) {
                return true;
            }
        }

        return false;
    }

    /** Does the page, or a partial it includes, declare its own padded `.ss-card`? */
    private function declaresItsOwnPaddedCard(string $relative): bool
    {
        $sources = [$this->viewCodeRaw($relative)];

        if (preg_match_all("/@include\(\s*'([^']+)'/", $sources[0], $m)) {
            foreach ($m[1] as $name) {
                $candidate = 'resources/views/' . str_replace('.', '/', $name) . '.blade.php';
                if (is_file($this->repo() . '/' . $candidate)) {
                    $sources[] = $this->viewCodeRaw($candidate);
                }
            }
        }

        foreach ($sources as $source) {
            if (preg_match('/\.ss-card\s*\{[^}]*padding[^}]*\}/s', $source)) {
                return true;
            }
        }

        return false;
    }

    private function viewCodeRaw(string $relative): string
    {
        return $this->codeOf((string) file_get_contents($this->repo() . '/' . $relative));
    }

    // ---------------------------------------------------------------------------------------------
    //  the stylesheet
    // ---------------------------------------------------------------------------------------------

    private function cssWithoutComments(string $relative): string
    {
        $path = $this->repo() . '/' . $relative;
        $this->assertFileExists($path);

        return (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents($path));
    }

    /** The declaration block of the first rule whose selector list is exactly `$selector`. */
    private function ruleBody(string $css, string $selector): ?string
    {
        $pattern = '/(?:^|\})\s*' . preg_quote($selector, '/') . '\s*\{([^}]*)\}/m';

        return preg_match($pattern, $css, $m) ? $m[1] : null;
    }
}
