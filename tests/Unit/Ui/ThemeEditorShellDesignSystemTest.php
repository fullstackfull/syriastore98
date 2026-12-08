<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;

/**
 * `P03-B-02` / `P03-E-01` — THE THEME EDITOR SHELL, ON THE DESIGN SYSTEM.
 * =================================================================================================
 *
 * WHAT THIS FILE IS NOT. `ThemeEditorShellLegibilityTest` is the CONTRAST ratchet for this surface:
 * it pins the four elements the 16-cell capture measured below AA and the tokens that replaced
 * their light-only literals. This file is the other half of `P03-B-02` — *"the editor shell is
 * rebuilt on the Store Syria Design System"* — which is a question about VISUAL LANGUAGE, not about
 * one element's ratio, and the two need different instruments.
 *
 * `PHASE-03-THEME-EDITOR-SHELL-DISPOSITION.md` §3 measured the remainder from git and put a number
 * on it: **544 class tokens across the five views, 46 of them `ss-`, 8.5%**, with
 * `customize.blade.php` alone holding 301 of the 544. That number is what this file closes.
 *
 * ------------------------------------------------------------------------------------------------
 *  THE CENSUS IS INVERTED, BECAUSE A LIST OF HOST CLASSES IS ALWAYS SHORT BY THE ONE NOBODY THOUGHT
 *  OF
 * ------------------------------------------------------------------------------------------------
 *
 * The obvious test is "assert `card`, `btn`, `form-control` … are gone". `CLAUDE.md` records what
 * that shape produces: a concatenation census keyed on the dangerous spellings reported ONE dynamic
 * raw-SQL site where there are fifteen, because `sprintf`, `implode` and a bare variable were not
 * on the list. The same trap applies here — `badge`, `input-group-text`, `form-text`, `fs-5`,
 * `rounded-circle`, `border-0`, `flex-1` and `bg-whight` (sic) are all in these views today and a
 * hand-written list of "host component classes" would have missed at least three of them.
 *
 * So the SAFE set is enumerated instead, and anything outside it is a host component class BY
 * DEFAULT:
 *
 *   1. a `ss-` token DECLARED by `store-syria-ds.css` or `store-syria-theme-editor.css`. An
 *      UNDECLARED `ss-` token is a failure too, and that is not hypothetical: `ss-version-panel`
 *      sat on the panel's root element and is declared in neither sheet, so it read as adoption
 *      and painted nothing.
 *   2. a Bootstrap GRID or UTILITY token, from an explicit list with a stated reason. The design
 *      system deliberately owns no grid and no spacing scale — `brand_setting.blade.php`, the
 *      exemplar conversion, keeps `row`, `col-lg-4` and `mt-3` — so removing these would be
 *      inventing a rule the rest of the admin does not follow.
 *   3. a BEHAVIOUR HOOK: a class a script or plugin selects on. Every hook in the list is asserted
 *      to be referenced by a script, so this half of the allowlist is measured rather than
 *      declared — a hook nothing reads is dead markup and fails here.
 *
 * ------------------------------------------------------------------------------------------------
 *  AND THE COMMENTS ARE STRIPPED FIRST, IN BOTH SYNTAXES
 * ------------------------------------------------------------------------------------------------
 *
 * A census that reads comments can be satisfied — or broken — by PROSE ABOUT THE THING IT MEASURES,
 * which this project has hit eight times. This file's own header names `form-control` and `card`,
 * and the views carry comments explaining what was converted away from. `{{-- --}}` goes for Blade
 * and `/* *\/` for CSS before any assertion reads a byte.
 */
final class ThemeEditorShellDesignSystemTest extends TestCase
{
    private const INDEX = 'resources/views/theme_customize/index.blade.php';
    private const PAGES = 'resources/views/theme_customize/pages.blade.php';
    private const CUSTOMIZE = 'resources/views/theme_customize/customize.blade.php';
    private const ORDER = 'resources/views/theme_customize/order.blade.php';
    private const VERSION_PANEL = 'resources/views/theme_customize/_version-panel.blade.php';
    private const SCRIPT = 'resources/views/theme_customize/customize-script.blade.php';

    private const DS_SHEET = 'public/css/store-syria-ds.css';
    private const EDITOR_SHEET = 'public/css/store-syria-theme-editor.css';

    /** The five views `P03-E-03` names: "index, pages, section editor, order screen, version panel". */
    private const SHELL = [self::INDEX, self::PAGES, self::CUSTOMIZE, self::ORDER, self::VERSION_PANEL];

    /** The four that `@extends('layouts.app')` and therefore own a `@push('css')` of their own. */
    private const SHELL_PAGES = [self::INDEX, self::PAGES, self::CUSTOMIZE, self::ORDER];

    /**
     * BOOTSTRAP GRID AND UTILITY TOKENS THE DESIGN SYSTEM DELIBERATELY DOES NOT OWN.
     *
     * Each entry is a regex over ONE class token. They are layout primitives, not components: the
     * design system has no grid, no spacing scale and no display utilities, and the exemplar
     * conversions in `setting/` keep exactly these. Nothing here paints a colour, a border, a
     * radius or a shadow — that is the line, and it is why `bg-*`, `text-muted`, `text-white`,
     * `border`, `rounded*` and `shadow*` are NOT on this list even though they look like utilities.
     */
    private const LAYOUT_TOKENS = [
        '/^row$/',
        '/^row-gap-[0-5]$/',
        '/^col(-(sm|md|lg|xl|xxl))?(-(auto|[0-9]|1[0-2]))?$/',
        '/^g[xy]?-[0-5]$/',
        '/^[mp][btsexy]?-[0-5]$/',
        '/^gap-[0-5]$/',
        '/^d-(none|block|inline|inline-block|flex|inline-flex|grid)$/',
        '/^d-(sm|md|lg|xl|xxl)-(none|block|inline|inline-block|flex)$/',
        '/^flex-(row|column|wrap|nowrap|fill)$/',
        '/^flex-(sm|md|lg|xl|xxl)-(row|column|wrap|nowrap)$/',
        '/^align-items-(start|center|end|baseline|stretch)$/',
        '/^align-self-(start|center|end|stretch)$/',
        '/^justify-content-(start|center|end|between|around|evenly)$/',
        '/^text-(start|center|end|break|nowrap|truncate)$/',
        '/^[wh]-(25|50|75|100|auto)$/',
        '/^position-(relative|absolute|static)$/',
        '/^(min|max)-[wh]-100$/',
    ];

    /**
     * BEHAVIOUR HOOKS. A class that exists so a script can find the element.
     *
     * `test_premise_every_behaviour_hook_is_really_read_by_a_script` asserts each one appears in a
     * script AS A SELECTOR (`.name`) or as a class-name ARGUMENT (`'name'`), so this list cannot
     * become a place to park a host class by calling it a hook. The icon-picker family and the
     * two repeater roots are read by `customize-script.blade.php`, `sortable` by
     * `order.blade.php`'s own script, and `summernote-simple`, `select2` and `file` by the
     * admin's global initialisers.
     *
     * FIVE CANDIDATES FAILED THAT PREMISE AND WERE REMOVED FROM THE MARKUP RATHER THAN
     * ALLOWLISTED, which is the inverted census doing the job it exists for:
     *
     *   `date-input`           the only `.date-input` rules in the repository are in three
     *                          VENDORED MARKETING EMAIL-TEMPLATE stylesheets; no script reads it,
     *                          and the control is `<input type="date">`, which needs no initialiser
     *   `link-type-container`  read by nothing; wrapped one `<select>`
     *   `icp`, `icp-dd`        bootstrap-iconpicker's trigger classes. The string `iconpicker`
     *                          appears in NO script and NO stylesheet in this repository, so the
     *                          control opened an empty Bootstrap dropdown
     *   `ui-sortable-handle`   a class jQuery UI ADDS to the rows it manages. It was hard-coded
     *                          onto the list, onto every row, and onto two HIDDEN INPUTS outside
     *                          the list, which cannot be drag handles
     */
    private const BEHAVIOUR_HOOKS = [
        'sortable',
        'summernote-simple', 'select2', 'file',
        'choose-files', 'selected-files',
        'icon-input', 'icon-preview', 'icon-picker-button', 'icon-field-label',
        'repeater', 'repeater1', 'repeater-slider',
    ];

    /**
     * ICON FONT FAMILIES. `ti`/`ti-*` is Tabler, `fa*` is Font Awesome, `feather*` is Feather —
     * three glyph fonts the vendored admin ships. They are a typeface, not a component, and the
     * design system has no icon set of its own.
     */
    private const ICON_TOKEN = '/^(ti|ti-[a-z0-9-]+|fa[a-z]?|fa-[a-z0-9-]+|feather|feather-[a-z0-9-]+)$/';

    private function repoRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    private function read(string $relative): string
    {
        $path = $this->repoRoot() . '/' . $relative;
        $this->assertFileExists($path, $relative . ' is gone, so this file describes nothing.');

        return (string) file_get_contents($path);
    }

    /** Blade comments stripped. See the header: a census that reads prose measures the prose. */
    private function blade(string $relative): string
    {
        return (string) preg_replace('/\{\{--.*?--\}\}/s', '', $this->read($relative));
    }

    /** CSS comments stripped, for the same reason. */
    private function css(string $relative): string
    {
        return (string) preg_replace('#/\*.*?\*/#s', '', $this->read($relative));
    }

    /**
     * Every `class` token a view really puts on an element.
     *
     * BOTH SYNTAXES, because this shell uses both: `class="…"` in markup and `'class' => '…'` in
     * the `Form::` helper calls that render 23 of its fields. A census that read only the first
     * would report `customize.blade.php` as far cleaner than it is.
     *
     * Blade expressions inside a class attribute are removed before splitting, so `{{ $slug }}`
     * and `@if(...) active @endif` do not arrive as class names. `active` is deliberately NOT
     * removed with them: it is a real state class and has to answer to the allowlist like any
     * other.
     *
     * @return array<string,int>
     */
    private function classTokens(string $relative): array
    {
        $source = $this->blade($relative);
        $tokens = [];

        $values = [];

        foreach (['/class\s*=\s*"([^"]*)"/s', "/'class'\\s*=>\\s*'([^']*)'/s"] as $pattern) {
            preg_match_all($pattern, $source, $matches);
            $values = array_merge($values, $matches[1]);
        }

        foreach ($values as $value) {
            /* Blade echoes and directives out; what is left is literal class text. */
            $value = (string) preg_replace('/\{\{.*?\}\}|\{!!.*?!!\}|@\w+\s*\([^)]*\)|@\w+/s', ' ', $value);

            foreach (preg_split('/\s+/', $value) ?: [] as $token) {
                $token = trim($token);

                if ($token === '' || ! preg_match('/^[A-Za-z][A-Za-z0-9_:-]*$/', $token)) {
                    continue;   // a fragment of an expression, not a class
                }

                $tokens[$token] = ($tokens[$token] ?? 0) + 1;
            }
        }

        return $tokens;
    }

    /** @return array<string,true> every `.ss-…` class either stylesheet declares */
    private function declaredDesignSystemClasses(): array
    {
        $declared = [];

        foreach ([self::DS_SHEET, self::EDITOR_SHEET] as $sheet) {
            preg_match_all('/\.(ss-[A-Za-z0-9_-]+)/', $this->css($sheet), $matches);

            foreach ($matches[1] as $class) {
                $declared[$class] = true;
            }
        }

        return $declared;
    }

    // =============================================================================================
    //  PREMISES
    // =============================================================================================

    public function test_premise_the_editor_stylesheet_exists_and_is_additive_over_the_design_system(): void
    {
        /*
         * WHY A SECOND SHEET AT ALL, when `store-syria-ds.css` is global and every admin screen has
         * it. Two things this shell needs are genuinely absent from the design system and would be
         * a change to a sheet shared by every merchant screen and all 70 vendored modules if added
         * there: a fixed-ratio media box for a theme thumbnail, and a VERTICAL navigation rail
         * (`.ss-tabs`/`.ss-tab` is a horizontal tab strip with an underline). The precedent is
         * `store-syria-platform.css`, which is additive over the same base for the public site and
         * is pinned by `PlatformSiteAssetsAreLocalTest` in exactly this way.
         *
         * ADDITIVE MEANS TOKEN-ONLY. A literal colour here would be the same defect this slice
         * exists to close, one file further out — so every colour must be a `var(--ss-…)` the
         * design system really declares.
         */
        $sheet = $this->css(self::EDITOR_SHEET);

        $this->assertNotSame('', trim($sheet), 'the editor stylesheet is empty');

        preg_match_all(
            '/#[0-9A-Fa-f]{3,8}\b|\brgba?\s*\(|\bhsla?\s*\(/',
            $sheet,
            $literals
        );

        $this->assertSame(
            [],
            $literals[0],
            'the editor stylesheet names a literal colour: ' . implode(', ', array_unique($literals[0]))
            . '. Every colour must be a design-system token, or this sheet reintroduces the '
            . 'light-only literals GAP-098 recorded.'
        );

        $ds = $this->css(self::DS_SHEET);
        preg_match_all('/var\(\s*(--ss-[A-Za-z0-9_-]+)/', $sheet, $used);

        foreach (array_unique($used[1]) as $token) {
            $this->assertStringContainsString(
                $token . ':',
                $ds,
                $token . ' is used by the editor stylesheet and declared nowhere in the design '
                . 'system, so it resolves to nothing.'
            );
        }
    }

    public function test_premise_every_shell_page_links_the_editor_stylesheet(): void
    {
        /*
         * THE SHEET IS NOT IN THE LAYOUT, deliberately. `layouts/app.blade.php` is shared chrome
         * on every merchant screen and all 70 modules — `D-25` territory, which
         * `ThemeEditorShellLegibilityTest::test_the_shared_chrome_finding_is_left_for_the_owner`
         * reserves to the owner. Four views push it instead.
         *
         * `@stack('css')` sits AFTER the design-system link in the layout, which is what makes a
         * push able to extend it rather than fight it. `_version-panel` is an include rendered
         * inside `customize`, so it needs no push of its own and must not have one — a second
         * `<link>` to the same file on one page.
         */
        foreach (self::SHELL_PAGES as $relative) {
            $source = $this->blade($relative);

            $this->assertStringContainsString(
                'store-syria-theme-editor.css',
                $source,
                $relative . ' uses the editor stylesheet\'s classes and never links it.'
            );
            $this->assertStringContainsString(
                "@push('css')",
                $source,
                $relative . ' must link the sheet through the css stack, not inline in the body.'
            );
        }

        $this->assertStringNotContainsString(
            'store-syria-theme-editor.css',
            $this->blade(self::VERSION_PANEL),
            '_version-panel is included INSIDE customize.blade.php, so a link here is a duplicate.'
        );
    }

    public function test_premise_the_admin_layout_yields_and_holds_no_slot(): void
    {
        /*
         * THE INVISIBLE FAILURE THIS SHELL MUST NOT ACQUIRE. `layouts/app.blade.php` `@yield`s and
         * contains ZERO `$slot` references, so a view written in the `<x-…-layout>` shape renders
         * perfect chrome, HTTP 200 and an EMPTY content area — measured in all four combinations.
         * Asserted as a premise here so "the shell extends the layout" is a fact rather than an
         * assumption, and asserted on the shell so a future rewrite into that shape fails.
         */
        $layout = $this->read('resources/views/layouts/app.blade.php');

        $this->assertStringContainsString('@yield(\'content\')', $layout);
        $this->assertSame(0, substr_count($layout, '$slot'), 'the layout now prints a $slot');

        foreach (self::SHELL_PAGES as $relative) {
            $this->assertStringContainsString(
                "@extends('layouts.app')",
                $this->blade($relative),
                $relative . ' no longer extends the admin layout.'
            );
        }
    }

    public function test_premise_every_behaviour_hook_is_really_read_by_a_script(): void
    {
        /*
         * THE ALLOWLIST'S HOOK HALF, MEASURED. Without this, "it is a behaviour hook" would be a
         * sentence anybody could write beside any host class, and the inverted census would have
         * the same hole as the list-of-dangerous-spellings it replaces.
         *
         * The scripts searched are the ones that really run on these pages: the shell's own two
         * inline scripts, and the admin's global bundle.
         */
        $scripts = $this->blade(self::SCRIPT)
            . $this->blade(self::ORDER)
            . $this->read('public/js/custom.js')
            . $this->read('public/js/store-syria-ds.js');

        foreach (self::BEHAVIOUR_HOOKS as $hook) {
            /*
             * AS A SELECTOR OR AS A CLASS-NAME ARGUMENT, not as a bare substring. `file` occurs 25
             * times in these scripts as ordinary English and in `input[type="file"]`; only
             * `.file` is evidence that something selects on the class. Measured both ways before
             * choosing: with the bare-substring test every one of the five dead hooks above
             * PASSED, because each appears in the markup string the script itself builds.
             */
            $read = substr_count($scripts, '.' . $hook)
                + substr_count($scripts, "'" . $hook . "'")
                + substr_count($scripts, '"' . $hook . '"');

            $this->assertGreaterThan(
                0,
                $read,
                "'" . $hook . "' is allowlisted as a behaviour hook and no script selects it or "
                . 'names it as a class, so it is dead markup rather than a hook.'
            );
        }
    }

    /**
     * CLASSES THE SHELL'S SCRIPTS CREATE THEMSELVES, or that a third-party plugin creates.
     *
     * `icon-dropdown`, `icon-item` and `icon-item__name` are built by `customize-script` as
     * strings and inserted; `note-editor` is Summernote's own wrapper; `ss-sort-item--dragging` is
     * the class `order.blade.php` ADDS to a row while it is being dragged. None of them can be in
     * the markup, so none of them is evidence of a broken selector.
     */
    private const SCRIPT_CREATED_CLASSES = [
        'icon-dropdown', 'icon-item', 'icon-item__name', 'note-editor', 'ss-sort-item--dragging',
    ];

    public function test_every_class_the_shell_scripts_select_on_exists_in_the_shell(): void
    {
        /*
         * THE CENSUS IN THE OTHER DIRECTION, AND IT EXISTS BECAUSE THE CONVERSION REALLY BROKE
         * SOMETHING THAT NO MARKUP CENSUS COULD SEE.
         *
         * `customize-script.blade.php` walks the DOM with `closest('.form-group')` in EIGHT places
         * and `closest('.input-group')` in one: a control, up to its field wrapper, back down to
         * the preview, the label or the input. The design system's wrappers are `.ss-field` and
         * `.ss-input-group`, so the moment `customize.blade.php` stopped rendering the host names
         * all nine resolved to an EMPTY jQuery set — and every one of them failed in SILENCE,
         * because `.append()`, `.val()` and `.attr()` on an empty set are no-ops.
         *
         * MEASURED IN A REAL BROWSER, which is the only instrument that could find it: clicking
         * the icon-picker trigger produced `.icon-dropdown` count 0, with no console error and no
         * page error. After repointing the eight, the dropdown opened; after repointing the ninth,
         * choosing a tile moved `.icon-input` from `fab fa-facebook-f` to `fab fa-x-twitter` and
         * the preview followed.
         *
         * `test_premise_every_behaviour_hook_is_really_read_by_a_script` asks "does a script read
         * this class in the markup". THIS asks the reverse — "does the markup still have every
         * class a script reads" — and only the pair can catch a rename.
         */
        $markup = '';

        foreach (self::SHELL as $relative) {
            $markup .= $this->blade($relative);
        }

        $scripts = '';

        foreach ([self::SCRIPT, self::ORDER] as $relative) {
            $source = $this->blade($relative);
            // JS comments too: this file's own notes name `.form-group` while explaining its removal.
            $source = (string) preg_replace('#/\*.*?\*/#s', '', $source);
            $scripts .= (string) preg_replace('#//[^\n]*#', '', $source);
        }

        preg_match_all('/[\'"]\.([A-Za-z][A-Za-z0-9_-]*)/', $scripts, $matches);

        /*
         * THE MARKUP SIDE IS TOKENISED, NOT MATCHED WITH `\b`, AND A MUTATION IS WHY. The first
         * version of this asked `/\binput-group\b/` of the markup and PASSED against
         * `class="ss-input-group"` -- `-` is a non-word character, so `\b` sits happily in the
         * middle of a longer class name. Mutation 11 in
         * `tests/Support/bin/mutate-p03-b02-theme-editor-shell.py` (`closest('.ss-input-group')`
         * reverted to `closest('.input-group')`) SURVIVED it, which is exactly the live defect
         * this test exists to catch. Splitting the class attributes into tokens is the only form
         * that cannot be satisfied by a prefix.
         */
        $rendered = [];

        foreach (['/class\s*=\s*"([^"]*)"/s', "/'class'\s*=>\s*'([^']*)'/s"] as $pattern) {
            preg_match_all($pattern, $markup, $found);

            foreach ($found[1] as $value) {
                foreach (preg_split('/\s+/', $value) ?: [] as $token) {
                    $rendered[trim($token)] = true;
                }
            }
        }

        $missing = [];

        foreach (array_unique($matches[1]) as $class) {
            if (in_array($class, self::SCRIPT_CREATED_CLASSES, true)) {
                continue;
            }

            if (! isset($rendered[$class])) {
                $missing[] = $class;
            }
        }

        $this->assertSame(
            [],
            $missing,
            "the shell's scripts select on classes its markup no longer renders, so those "
            . "selectors resolve to an empty set and fail silently:\n  " . implode("\n  ", $missing)
        );
    }

    // =============================================================================================
    //  THE CENSUS
    // =============================================================================================

    public function test_no_host_component_class_survives_anywhere_in_the_shell(): void
    {
        $declared = $this->declaredDesignSystemClasses();
        $offenders = [];

        foreach (self::SHELL as $relative) {
            foreach (array_keys($this->classTokens($relative)) as $token) {
                if (str_starts_with($token, 'ss-')) {
                    $this->assertArrayHasKey(
                        $token,
                        $declared,
                        $relative . ' carries `' . $token . '`, which NEITHER stylesheet declares. '
                        . 'An undeclared ss- class reads as adoption and paints nothing.'
                    );

                    continue;
                }

                if (preg_match(self::ICON_TOKEN, $token)) {
                    continue;
                }

                if (in_array($token, self::BEHAVIOUR_HOOKS, true)) {
                    continue;
                }

                foreach (self::LAYOUT_TOKENS as $pattern) {
                    if (preg_match($pattern, $token)) {
                        continue 2;
                    }
                }

                $offenders[] = $relative . ': ' . $token;
            }
        }

        $this->assertSame(
            [],
            $offenders,
            "the shell still carries host component classes, which is exactly what P03-B-02 says "
            . "was never done:\n  " . implode("\n  ", $offenders)
        );
    }

    public function test_the_design_system_share_of_the_shell_is_ratcheted(): void
    {
        /*
         * THE DISPOSITION'S OWN NUMBER, TURNED INTO A FLOOR. §3 measured 544 class tokens with 46
         * `ss-` — 8.5% — and named that as what remained. Measured again here with THIS
         * tokeniser, which also reads the `'class' => '…'` form inside the `Form::` helper calls
         * that render 23 of this view's fields: `git show HEAD:` gives 568 / 50 / 8.8% before, and
         * the working tree 383 / 273 / 71.3% after. The 24-token difference from the disposition's
         * figure is extraction rather than drift.
         *
         * A SHARE RATHER THAN A COUNT, because a count moves whenever markup is added or removed
         * for unrelated reasons and would make this ratchet noisy enough to be deleted.
         *
         * 65% AND NOT 100%: the grid and the spacing scale are Bootstrap's by design (see
         * LAYOUT_TOKENS), and `d-flex`/`col-xxl-8`/`mb-3` are a large share of any real admin view.
         * The census above is what proves no COMPONENT class remains; this is the blunt instrument
         * that says the conversion was not achieved by deleting markup.
         */
        $total = 0;
        $ds = 0;
        $perView = [];

        foreach (self::SHELL as $relative) {
            $tokens = $this->classTokens($relative);
            $viewTotal = array_sum($tokens);
            $viewDs = 0;

            foreach ($tokens as $token => $count) {
                if (str_starts_with($token, 'ss-')) {
                    $viewDs += $count;
                }
            }

            $total += $viewTotal;
            $ds += $viewDs;
            $perView[] = sprintf('%s %d/%d', basename($relative), $viewDs, $viewTotal);
        }

        $this->assertGreaterThan(0, $total, 'the shell has no class attributes at all');

        $share = $ds / $total;

        $this->assertGreaterThanOrEqual(
            0.65,
            $share,
            sprintf(
                'the design-system share of the shell is %.1f%% (%d of %d tokens); it was 8.8%% '
                . 'before this slice and 71.3%% after, and must not slip back. Per view: %s',
                $share * 100,
                $ds,
                $total,
                implode(', ', $perView)
            )
        );
    }

    // =============================================================================================
    //  THE INDIVIDUAL REPAIRS, each named by what it closes
    // =============================================================================================

    public function test_the_restore_control_is_converted_and_it_was_a_measured_failure(): void
    {
        /*
         * A FINDING THE PREVIOUS CAPTURE COULD NOT SEE, because its fixture had no restorable
         * version. `button.btn.btn-sm.btn-outline-danger` — "Restore this version" — measures
         * rgb(255,58,110) on rgb(255,255,255) = 3.45:1 LIGHT and on rgb(41,42,51) = 4.13:1 DARK,
         * against a 4.5:1 floor. FAILS IN BOTH, which is rarer than the other findings on this
         * surface and is why it is worth naming here rather than only in the shared ratchet.
         *
         * `.ss-btn--danger-quiet` is the design system's own quiet destructive control and takes
         * `--ss-danger-fg`, which is solved against both surfaces.
         */
        $panel = $this->blade(self::VERSION_PANEL);

        $this->assertSame(
            0,
            substr_count($panel, 'btn-outline-danger'),
            'the Restore control still carries the host outline button, measured at 3.45:1 light '
            . 'and 4.13:1 dark — a failure in BOTH themes.'
        );
        $this->assertStringContainsString('ss-btn--danger-quiet', $panel);
    }

    public function test_the_pushed_style_block_is_gone_from_the_section_editor(): void
    {
        /*
         * A `<style>` IN A VIEW IS THE THING THE DESIGN SYSTEM EXISTS INSTEAD OF. The four rules
         * it held are not deleted — they are the icon picker's dropdown and hover surface, the
         * upload thumbnail's border and the repeater item's border, all of which the screen needs
         * — they move to the editor stylesheet, where a token audit can see them and a browser can
         * cache them.
         */
        $customize = $this->blade(self::CUSTOMIZE);

        $this->assertSame(0, substr_count($customize, '<style'), 'the pushed <style> block is back');

        $sheet = $this->css(self::EDITOR_SHEET);

        foreach (['.icon-dropdown', '.icon-item', '.choose-files', '[data-repeater-item]'] as $selector) {
            $this->assertStringContainsString(
                $selector,
                $sheet,
                $selector . ' was in the pushed block and is in neither place now, so the rule was '
                . 'deleted rather than moved.'
            );
        }
    }

    public function test_no_shell_view_carries_an_inline_style_attribute(): void
    {
        /*
         * AN INLINE `style=` BEATS EVERY STYLESHEET AND NO TOKEN AUDIT CAN SEE IT. Three sat in
         * `customize.blade.php` — `cursor: pointer`, `font-size: 24px` — and each is a rule the
         * editor stylesheet now owns under a named class.
         */
        foreach (self::SHELL as $relative) {
            $this->assertSame(
                0,
                preg_match_all('/\sstyle\s*=\s*"/', $this->blade($relative)),
                $relative . ' carries an inline style attribute, which outranks both stylesheets '
                . 'and is invisible to the token audit.'
            );
        }
    }

    public function test_every_icon_only_control_in_the_shell_carries_an_accessible_name(): void
    {
        /*
         * THE REPEATER DELETE CONTROLS HAD NO NAME AT ALL. Three of them —
         * `<button class="btn btn-sm bg-danger" data-repeater-delete><i class="ti ti-trash"></i>`
         * — are announced as "button" and nothing else: an `<i>` glyph contributes no accessible
         * name, and there was no `aria-label`, no `title` and no visually-hidden text.
         *
         * Asserted on the DATA ATTRIBUTE rather than on a class, because the attribute is what the
         * repeater plugin binds to and therefore what a future rewrite will keep.
         */
        $customize = $this->blade(self::CUSTOMIZE);

        preg_match_all('/<(?:a|button)\b[^>]*data-repeater-(?:delete|create)[^>]*>(.*?)<\/(?:a|button)>/s',
            $customize, $controls);

        $this->assertGreaterThanOrEqual(
            4,
            count($controls[0]),
            'the repeater controls have moved; re-read this assertion rather than lowering it.'
        );

        foreach ($controls[0] as $index => $control) {
            $hasHiddenText = str_contains($controls[1][$index], 'ss-visually-hidden');
            $hasAria = (bool) preg_match('/aria-label\s*=/', $control);
            $hasVisibleText = (bool) preg_match('/>\s*[^<>\s][^<>]*</', $controls[1][$index]);

            $this->assertTrue(
                $hasHiddenText || $hasAria || $hasVisibleText,
                'a repeater control has no accessible name: ' . preg_replace('/\s+/', ' ', $control)
            );
        }
    }

    public function test_every_file_upload_trigger_is_a_label_and_not_a_span(): void
    {
        /*
         * A DEFECT THIS SLICE NEARLY SHIPPED, CAUGHT BY READING ITS OWN MARKUP BACK.
         *
         * The host's upload control was a bare `<div class="bg-primary">` inside a `<label>`: the
         * thing that LOOKED like a button had no role, no focus ring and no keyboard affordance,
         * and the only focusable element was the raw file input beside it. The conversion paints
         * that trigger properly and clips the input to a pixel -- which makes the trigger the ONLY
         * thing a person can click, so it has to be a `<label>`. The first draft made one of the
         * four a `<span>`: identical on screen, and activating nothing at all.
         *
         * `.ss-filepick__input` is asserted too, because a trigger with nothing clipped beside it
         * is a label for a visible file input and the whole treatment is pointless.
         */
        $customize = $this->blade(self::CUSTOMIZE);

        preg_match_all('/<(\w+)[^>]*class="[^"]*ss-filepick__trigger/', $customize, $elements);

        $this->assertGreaterThanOrEqual(
            4,
            count($elements[1]),
            'the upload triggers have moved; re-read this assertion rather than lowering it.'
        );

        foreach ($elements[1] as $tag) {
            $this->assertSame(
                'label',
                $tag,
                'an upload trigger is a <' . $tag . '>. The file input beside it is clipped to a '
                . 'pixel, so only a <label> activates it — this is a control that does nothing.'
            );
        }

        $this->assertSame(
            count($elements[1]),
            substr_count($customize, 'ss-filepick__input'),
            'an upload trigger has no clipped input of its own.'
        );
    }

    public function test_the_theme_index_names_the_live_theme_and_has_an_empty_state(): void
    {
        /*
         * TWO DEFECTS THE FIRST REAL CAPTURE OF THIS SCREEN FOUND, neither of them a contrast
         * failure.
         *
         *  1. NO EMPTY STATE. `index.blade.php` renders a card per theme `@if (in_array($folder,
         *     $addons))` and nothing at all when that is empty — measured on a fixture whose
         *     `addons` table had no rows: a blank white bar, `h1` "Themes", HTTP 200, in all four
         *     combinations. A capture premise keyed on the heading passes on that screen.
         *
         *  2. THE LIVE THEME WAS IDENTIFIABLE ONLY BY ABSENCE. The active theme's card differs
         *     from the others only in that its "Make Active" button is NOT rendered, so the one
         *     piece of state on the screen is carried by a missing control.
         *
         *  3. AND A DANGLING `for`. Every card wrapped its contents in `<label for="theme-1">` —
         *     the same id on every card, matching no control on the page, around two real
         *     controls. A label that points at nothing is announced as a label for nothing.
         */
        $index = $this->blade(self::INDEX);

        $this->assertStringContainsString('x-ss.empty', $index, 'the index has no empty state');
        $this->assertStringContainsString('ss-badge--success', $index, 'the live theme is not named');
        $this->assertSame(0, substr_count($index, 'for="theme-1"'), 'the dangling label for= is back');
    }

    public function test_the_order_screen_uses_the_design_system_sort_list_and_keeps_its_hooks(): void
    {
        /*
         * `.ss-sort-list` / `.ss-sort-item` ALREADY EXISTS AND ALREADY KNOWS ABOUT jQuery UI: the
         * design system carries `.ss-sort-item--dragging` and a `.ui-sortable-placeholder` rule
         * written for exactly this interaction. The host `list-group` it replaces knows none of
         * that.
         *
         * THE HOOKS ARE ASSERTED TOO, because this screen's keyboard path (`GAP-100` / `P03-B-07`)
         * is driven entirely by data attributes and `.sortable`. A conversion that renamed one of
         * them would leave a screen that looks right and cannot be reordered by keyboard — and the
         * failure is silent.
         */
        $order = $this->blade(self::ORDER);

        $this->assertStringContainsString('ss-sort-list', $order);
        $this->assertStringContainsString('ss-sort-item', $order);
        $this->assertSame(0, substr_count($order, 'list-group'), 'the host list-group is back');

        foreach (['data-ss-order-item', 'data-ss-order-move', 'data-ss-order-position',
                  'data-ss-order-announce', 'ss-sort-list sortable', 'id="hidden_order"'] as $hook) {
            $this->assertStringContainsString(
                $hook,
                $order,
                $hook . ' is gone; the keyboard reorder path is driven by it.'
            );
        }
    }

    public function test_the_section_editor_offers_one_save_and_not_two(): void
    {
        /*
         * THE SAME FORM HAD TWO IDENTICAL `Save` SUBMITS, one in the settings card's header and
         * one in its footer, both posting `#setting-form`. Two controls with the same accessible
         * name and the same effect in one form is a duplicate, not a convenience: a screen-reader
         * user hears "Save, button" twice with nothing to tell them apart.
         */
        $customize = $this->blade(self::CUSTOMIZE);

        $this->assertSame(
            1,
            preg_match_all("/__\('Save'\)/", $customize),
            'the section editor renders more than one control labelled Save.'
        );
    }
}
