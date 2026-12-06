<?php

namespace Tests\Unit\Ui;

use App\Models\Menu;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\StripsSourceComments;
use Tests\Support\Ui\LoadedAdminStylesheets;
use Tests\TestCase;

/**
 * `P2.5-F-02` — WHAT IS ACTUALLY DEAD ON THE MENU EDITOR, MEASURED BEFORE ANYTHING IS REDESIGNED.
 * =================================================================================================
 *
 * `resources/views/menu/edit.blade.php` is the last merchant surface on the Phase 2.5 aiming list
 * with no prior Phase 02 work in it (3 `ss-*` tokens in 442 lines, against 16 in `users/index`, 27
 * in `order/grid` and 37 in `dashboard` — so the list's own weights were a defect-density proxy and
 * pointed at the wrong file; this one is the untouched one).
 *
 * THIS TEST EXISTS BECAUSE THE FIRST DEFECT IT FOUND WAS A DEFECT THAT IS NOT THERE, and the fix
 * for it would have been unfalsifiable. The view's own `@push('css')` block hard-codes
 * `background: #ffffff`, `background: #f8f9fa` and `color: #333` — three light-mode literals in a
 * bilingual, dual-scheme admin, which is as clear a dark-mode finding as this branch has seen.
 * Measured: all three rules are scoped to `#menuitems`, and **no element with `id="menuitems"`
 * exists in any view under `resources/views/menu/`**. The selector's only other appearances are
 * the three CSS comments above the rules saying *"only inside #menuitems"* — the
 * census-reads-comments trap supplying three quarters of the evidence for its own defect. Had the
 * literals been "repaired" to design-system tokens, a contrast harness would have read clean before
 * AND after, and the slice would have reported a dark-mode repair that repaired nothing.
 *
 * SO THE DELIVERABLE HERE IS THE MEASUREMENT, NOT A REDESIGN. Every fact below is asserted in both
 * directions, so the redesign that follows starts from something checked rather than from a reading
 * of the markup:
 *
 *   * the two `@if ($menu == '')` branches are unreachable — the view's only renderer is
 *     `MenuController::edit(Menu $menu)`, route-model-bound, and `Model::__toString()` makes the
 *     comparison `'[]' == ''` (or `'{...}' == ''`), never true;
 *   * `#menuitems` is styled and never rendered;
 *   * `custom-control` and `custom-checkbox` match nothing in the 25 stylesheets the admin layout
 *     loads, while `custom-control-label` matches six of them — so the Bootstrap-4 custom-form
 *     classes on this screen are NOT one removable group, and a sweep that treated them as one
 *     would unstyle every checkbox label on the surface. Same shape as the POS till's four
 *     script-bound dead classes, found independently;
 *   * `validation-required`, the class this view uses for its required markers, matches nothing in
 *     those 25 sheets either, while the design system's `.ss-label__required` does exist — so the
 *     asterisks render unstyled, and all four of them are in the dead branches anyway;
 *   * `id="accordionExample "` carries a TRAILING SPACE while five `data-bs-parent` attributes
 *     reference `#accordionExample`, so no element answers them.
 *
 * WHAT IS NOT ASSERTED HERE, AND WHERE IT IS. The source's `<div>`/`</div>` counts balance exactly
 * (65/65) only because the dead branches contribute closers that never render, which suggests the
 * live path emits unbalanced markup. Three successive hand-written parses of that question
 * disagreed with each other -- the first said 3, the two after it said 0 -- so no claim about it is
 * made in THIS file, which reads source and would only be a fourth parse. The instrument for a DOM
 * question is a real render: `Tests\Feature\Merchant\MenuEditorLivePathRendersTest` drives the
 * route in all four combinations and measures **3**, so the first parse was right -- and nothing
 * short of the render could say which of the three to believe.
 *
 * THAT FILE ALSO RE-ASKS EVERY CLAIM ABOVE of the bytes a browser receives, because a source census
 * that looks in the wrong place and a render that was never reached both report green. It found two
 * things this file cannot see: `@permission('Create Menu')` gates all four live "Add to Menu"
 * buttons, so an edit-only merchant gets an inert picker column; and an `id="nestable"` needle
 * matches a JavaScript template literal in `menu/script.blade.php`, which inverts the empty-state
 * finding unless `<script>` blocks are stripped first.
 */
final class MenuEditorDeadMarkupCensusTest extends TestCase
{
    use LoadedAdminStylesheets;
    use StripsSourceComments;

    private const VIEW = 'resources/views/menu/edit.blade.php';

    private const DEAD_CONDITION = "@if (\$menu == '')";

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * The view with `{{-- --}}` comments removed.
     *
     * EVERY DIRECTIVE COUNT MUST GO THROUGH HERE, and this slice proved it on itself for the
     * fourth time. The `@else` count read 3 against a real 2, because the Blade comment this slice
     * wrote to explain the column gate contains the word `@else` while explaining what it does.
     * That is the census-reads-comments trap in the assertion added to pin the thing the comment
     * describes — after the same mechanism inverted the `#nestable` finding (a JS template
     * literal), satisfied the `#menuitems` finding (three CSS comments), and tripped the
     * `brand-item` needle (a delegated binding in a script).
     */
    private function viewWithoutBladeComments(): string
    {
        return (string) preg_replace('/\{\{--.*?--\}\}/s', '', $this->raw(self::VIEW));
    }

    private function raw(string $rel): string
    {
        $path = $this->root() . '/' . $rel;

        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /**
     * Everything above the FIRST `@if ($menu == '')`, which is the part of the view a merchant can
     * actually be served.
     *
     * Parser-free on purpose. The two dead branches are `272-375` entirely and the `@if` side of
     * `378-399`, so every live occurrence of the attributes below sits above the first dead
     * condition and a `strpos` split answers the live/dead question exactly -- without the Blade
     * branch parse that three hand-written attempts disagreed about on this very file. It is also
     * line-free, so an insertion anywhere cannot rot it.
     */
    private function aboveDeadBranches(string $view): string
    {
        $cut = strpos($view, self::DEAD_CONDITION);

        $this->assertNotFalse($cut, 'the dead-branch condition is gone from the menu editor');

        return substr($view, 0, $cut);
    }

    #[Test]
    public function test_the_dead_branch_condition_can_never_be_true(): void
    {
        $view = $this->raw(self::VIEW);

        $this->assertSame(2, substr_count($view, self::DEAD_CONDITION),
            'the number of `@if ($menu == \'\')` branches on the menu editor has changed, so the '
            . 'dead-markup measurement this file carries needs re-taking');

        /* THE ONLY RENDERER. `view('menu.edit')` is called once in the tree, from a method whose
           signature is route-model-bound, so `$menu` is a Menu instance on every request. */
        $controller = $this->sourceWithoutComments($this->root() . '/app/Http/Controllers/MenuController.php');

        $this->assertSame(1, substr_count($controller, "view('menu.edit'"),
            'menu.edit is no longer rendered from exactly one place, so "the condition is dead" '
            . 'may now depend on a caller this test does not know about');
        $this->assertStringContainsString('public function edit(Menu $menu)', $controller,
            'MenuController::edit() no longer takes a route-model-bound Menu, so $menu might not '
            . 'be a model any more and the dead branches could come alive');

        /* AND THE COMPARISON ITSELF, measured rather than reasoned about. `Model` defines
           `__toString()`, so `$menu == ''` is a STRING comparison against `toJson()` -- which is
           `'[]'` for a model with no attributes and `'{...}'` for a loaded one. Neither is `''`.
           Worth measuring: without `__toString()` PHP 8 would compare an object to a string by a
           different rule entirely, and the answer would still be false but for another reason. */
        $this->assertTrue(method_exists(Menu::class, '__toString'),
            'Menu no longer stringifies, so `$menu == \'\'` is no longer a string comparison and '
            . 'the reasoning recorded here does not apply');

        $empty = new Menu;

        $this->assertSame('[]', (string) $empty,
            'an attribute-less Menu no longer stringifies to `[]`, so re-measure the comparison');
        $this->assertFalse($empty == '',
            'an attribute-less Menu now equals the empty string, which would make BOTH dead '
            . 'branches on the menu editor live');

        $loaded = new Menu(['name' => 'Header']);

        $this->assertFalse($loaded == '',
            'a populated Menu now equals the empty string, which would make both dead branches live');
    }

    #[Test]
    public function test_the_hard_coded_light_mode_colours_are_scoped_to_an_element_that_does_not_exist(): void
    {
        $view = $this->raw(self::VIEW);

        /* The literals are really there -- this is the premise, so the withdrawal below is a
           withdrawal of something and not of nothing. */
        foreach (['background: #ffffff;', 'background: #f8f9fa;', 'color: #333;'] as $literal) {
            $this->assertStringContainsString($literal, $view, sprintf(
                'the hard-coded literal `%s` is gone from the menu editor\'s style block. If it '
                . 'was replaced with a design-system token, read this test first: the rule it '
                . 'belongs to selects nothing, so the replacement repairs nothing',
                $literal,
            ));
        }

        /* AND THE SELECTOR THEY HANG OFF MATCHES NOTHING. Both directions: the selector is present
           in the stylesheet block, and no view in the area renders the id. */
        $this->assertSame(6, substr_count($view, '#menuitems'), sprintf(
            'the `#menuitems` occurrence count has changed. Three are CSS selectors and three are '
            . 'the comments above them saying "only inside #menuitems" -- the comments being most '
            . 'of the apparent evidence is the point of this case',
        ));

        foreach (glob($this->root() . '/resources/views/menu/*.blade.php') ?: [] as $path) {
            $this->assertStringNotContainsString('id="menuitems"', (string) file_get_contents($path), sprintf(
                '%s now renders an element with id="menuitems", so the three hard-coded light-mode '
                . 'rules in menu/edit.blade.php are LIVE and are a real dark-mode defect. Measure '
                . 'the contrast and repair them with tokens.',
                basename($path),
            ));
        }
    }

    #[Test]
    public function test_the_bootstrap_four_custom_form_classes_are_not_one_removable_group(): void
    {
        $view = $this->raw(self::VIEW);

        foreach (['custom-control', 'custom-checkbox'] as $dead) {
            $this->assertStringContainsString($dead, $view,
                "`{$dead}` is no longer on the menu editor, so this case measures nothing");
            $this->assertSame([], $this->loadedSheetsDeclaring($dead), sprintf(
                '`.%s` now has a declaration in one of the stylesheets the admin layout loads, so '
                . 'it is no longer safe to call it dead on this surface',
                $dead,
            ));
        }

        /* "ZERO DECLARATIONS" IS NOT QUITE WHAT WAS MEASURED, and the distinction is recorded here
           rather than left to decay the way `pull-right` did on the support-ticket slice. The two
           assertions above ask the 25 stylesheets the admin LAYOUT loads. The view's own
           `@push('css')` block declares `custom-checkbox` as well, in
           `#menuitems .collapse .custom-checkbox .custom-control-label` -- inert, because nothing
           renders `id="menuitems"` (the case above proves that in both directions), but present.
           So the honest claim is "no declaration that can ever apply", not "no declaration". */
        $this->assertSame(1, substr_count($view, '.custom-checkbox .custom-control-label'),
            'the view\'s own inline `custom-checkbox` selector has changed. If the `#menuitems` '
            . 'style block was deleted, delete this assertion with it -- do not renumber it');

        /* THE ONE THAT IS NOT DEAD, which is the whole reason this case exists rather than a
           three-name removal list. A sweep keyed on "Bootstrap 4 custom-form classes" would take
           this with the other two and unstyle every checkbox label on the screen. */
        $this->assertNotSame([], $this->loadedSheetsDeclaring('custom-control-label'),
            '`.custom-control-label` no longer has a declaration in any loaded sheet. If that is '
            . 'true it may now be swept with `custom-control` and `custom-checkbox` -- but check '
            . 'the labels still look right, because this test was the only thing saying otherwise');

        /* AND THE VIEW MUST STILL CARRY IT. Found by inverting this case: without this line the
           test asserts only that the class is STYLED somewhere, so a sweep that stripped
           `custom-control-label` off every checkbox on this screen -- the exact mistake the case
           exists to prevent -- would have passed it. The assertion that a thing is alive in the
           stylesheet is not the assertion that the markup still uses it. */
        $this->assertSame(9, substr_count($view, 'custom-control-label'), sprintf(
            '`custom-control-label` no longer appears exactly 9 times on the menu editor (one CSS '
            . 'selector in the view\'s own dead `#menuitems` block, and eight in markup -- four '
            . 'live, four inside the dead branches). If it was removed alongside `custom-control` '
            . 'and `custom-checkbox`, put it back: it is the only one of the three with a '
            . 'declaration in a loaded sheet, in %s',
            implode(', ', $this->loadedSheetsDeclaring('custom-control-label')),
        ));

        /* AND IT IS NOT SPELLED `class="..."`. Every one of the eight markup occurrences is a
           `'class' => '...'` value in a `Form::label()` array, so the attribute-shaped needle this
           assertion was first written with (`class="custom-control-label"`) matched ZERO of them
           and the case passed for the wrong reason. That is the dangerous-spellings-list hazard
           arriving inside the census written to catch it, which is why the count above is keyed on
           the bare token and this line pins the shape. */
        $this->assertSame(0, substr_count($view, 'class="custom-control-label'),
            'the menu editor now spells `custom-control-label` as an HTML attribute somewhere. '
            . 'That is fine, but the count above was measured against the `Form::label()` array '
            . 'spelling -- re-measure it rather than adjusting the number');
    }

    #[Test]
    public function test_the_required_marker_this_view_uses_is_styled_by_nothing(): void
    {
        $view = $this->raw(self::VIEW);

        $this->assertSame(4, substr_count($view, 'class="validation-required"'),
            'the number of `validation-required` markers on the menu editor has changed');

        $this->assertSame([], $this->loadedSheetsDeclaring('validation-required'),
            '`.validation-required` now has a declaration in a loaded sheet, so the asterisks on '
            . 'this screen are styled after all and the finding should be re-read');

        /* AND A STYLED ONE EXISTS, so this is a wrong-class defect rather than a missing feature.
           Cited by selector, not by line: the same rule's line citation in
           `RequiredFieldMarkerTest` was 95 lines stale. */
        $this->assertNotSame([], $this->loadedSheetsDeclaring('ss-label__required'),
            'the design system no longer declares `.ss-label__required`, so there is nothing to '
            . 'move these markers onto and the remediation in this file is wrong');

        /* THE LINE ABOVE IS NOT ENOUGH, and a mutation proved it. Renaming the design system's
           BASE rule -- `.ss-label__required { color: var(--ss-danger); … }` -- left this case
           GREEN, because the sheet also carries
           `[data-ss-theme="dark"] .modal-content .ss-label__required`, and a search for the class
           anywhere in the file is satisfied by a rule that applies only to a marker inside a modal
           in dark mode. "Declared somewhere" is not "declared in a way that applies to this
           view's markers", which is the third time this distinction has mattered on this branch:
           `pull-right` (one declaration, scoped to summernote's status bar) and
           `custom-control-label` (alive in a sheet, and the question was whether the markup still
           used it). So the remediation this file recommends is pinned to an UNQUALIFIED rule. */
        $this->assertMatchesRegularExpression(
            '/^\s*\.ss-label__required\s*[,{]/m',
            (string) file_get_contents($this->root() . '/public/css/store-syria-ds.css'),
            'the design system no longer declares an UNQUALIFIED `.ss-label__required` rule. A '
            . 'scoped one (inside a modal, inside dark mode) does not style this view\'s four '
            . 'markers, so the remediation recorded here would move them onto a class that paints '
            . 'nothing on this screen.');
    }

    #[Test]
    public function test_the_accordion_parent_id_carries_a_trailing_space_so_nothing_answers_it(): void
    {
        $view = $this->raw(self::VIEW);

        /* An `id` attribute value is taken literally, whitespace included, and HTML forbids ASCII
           whitespace in one. `querySelector('#accordionExample')` -- which is what Bootstrap's
           `data-bs-parent` resolves -- cannot match an element whose id is `accordionExample `, so
           the accordion's exclusive-open behaviour is declared five times and wired zero. */
        $this->assertStringContainsString('id="accordionExample "', $view,
            'the trailing space in the accordion container id is gone. If it was fixed, this case '
            . 'should be inverted to assert the clean id and the five `data-bs-parent` references');

        $this->assertSame(0, substr_count($view, 'id="accordionExample"'),
            'there is now an element whose id is exactly `accordionExample`, so `data-bs-parent` '
            . 'resolves and the finding recorded here is stale');

        /* SIX references, FOUR of them on the live path -- and the split is asserted rather than
           described, because the claim "the accordion's exclusive-open behaviour is broken for a
           merchant" rests on the live four and not on the total. My own first count of this said
           five: a `grep -n` list read off the screen dropped the last one. The total is here so
           that a sixth appearing on the live path cannot hide inside an unchanged total. */
        $this->assertSame(6, substr_count($view, 'data-bs-parent="#accordionExample"'),
            'the number of `data-bs-parent` references to the unreachable id has changed');
        $this->assertSame(4, substr_count($this->aboveDeadBranches($view), 'data-bs-parent="#accordionExample"'),
            'the number of LIVE `data-bs-parent` references to the unreachable id has changed');
    }

    #[Test]
    public function test_the_permission_name_set_is_unchanged_and_the_pickers_share_the_buttons_gate(): void
    {
        $view = $this->raw(self::VIEW);

        /* THE NAME SET, PINNED. Two names, and no third: a slice that widens this screen's gate by
           inventing a permission the product does not define produces a gate that is false for
           everybody, which looks exactly like a correctly refused merchant. */
        $names = [];
        preg_match_all("/@permission\('([^']+)'\)/", $view, $names);

        $this->assertSame(['Create Menu', 'Delete Menu'], array_values(array_unique($names[1])),
            'the `@permission` name set on the menu editor has changed. A name the product does '
            . 'not define gates everybody out and is indistinguishable from a correct refusal, so '
            . 'check it against the seeded permission list before accepting this.');

        /* AND THE COLUMN GATE IS THE BUTTONS' GATE, not a second spelling of it. `@permission`
           compiles to a plain `if`, so the `@else` carrying the read-only state shares the exact
           condition that gates the four submit buttons and the two cannot drift. A fresh
           `isAbleTo()` or a view variable here would be a second spelling, which is how a gated
           control outlives its gate. */
        $this->assertSame(1, preg_match(
            '/@permission\(\'Create Menu\'\)\s*\n\s*<div class="accordion accordion-flush">/',
            $view,
        ), 'the picker column is no longer opened by `@permission(\'Create Menu\')` directly. If '
          . 'the gate was re-expressed as an `@if` over a variable or a fresh `isAbleTo()` call, '
          . 'put it back: the point of the directive here is that the read-only `@else` cannot '
          . 'drift from the condition gating the buttons.');

        /* TWO `@else`, and knowing which is which matters. The one this slice added carries the
           read-only state for the column gate. The other belongs to `@if ($menu == '')` at the
           second dead branch -- and ITS else side is the LIVE one, carrying "Menu Structure", the
           menu-name field and the drop target. So that `@else` is load-bearing while the `@if`
           above it is dead, which is the opposite of how the pair reads. A count alone would not
           say that, so the shape of the one this slice owns is pinned below it. */
        $this->assertSame(2, substr_count($this->viewWithoutBladeComments(), '@else'),
            'the number of `@else` branches on the menu editor has changed. One is the column '
            . 'gate\'s read-only state; the other is the LIVE side of the dead '
            . '`@if ($menu == \'\')` -- do not "simplify" that one away on the strength of its '
            . '`@if` being unreachable.');

        /* The RAW view here, deliberately: this one asserts that the explanatory comment sits
           between the `@else` and the empty state, so it must see the comment. */
        $this->assertSame(1, preg_match(
            '/@else\s*\n\s*\{\{--.*?--\}\}\s*\n\s*<x-ss\.empty /s',
            $view,
        ), 'the column gate\'s `@else` is no longer followed by the design-system empty state. If '
          . 'the read-only state moved or was replaced, check that an edit-only merchant still '
          . 'gets something readable rather than a blank column -- the render test asserts that, '
          . 'and this asserts the shape it reads.');
    }

    #[Test]
    public function test_the_duplicate_ids_are_real_and_sit_in_the_dead_branches(): void
    {
        $view = $this->raw(self::VIEW);

        /* `id="COD"` four times is a copy-paste from a payment accordion, and a duplicate id makes
           every `aria-controls`/`for` reference to it resolve to the first copy only. */
        $this->assertSame(4, substr_count($view, 'id="COD"'),
            'the `id="COD"` duplicate count has changed on the menu editor');
        $this->assertSame(3, substr_count($this->aboveDeadBranches($view), 'id="COD"'),
            'the number of LIVE `id="COD"` duplicates has changed. Three is what a merchant is '
            . 'served, so the duplicate-id defect is real on the live path and not an artefact '
            . 'of the dead branches');

        $this->assertSame(6, substr_count($view, 'id=""'),
            'the number of empty `id` attributes on the menu editor has changed');

        foreach (['select-all-brands', 'custom-links', 'brands-list', 'add-pages', 'add-brands'] as $duplicated) {
            $this->assertSame(2, substr_count($view, 'id="' . $duplicated . '"'), sprintf(
                '`id="%s"` no longer appears exactly twice. These pairs are one live copy in the '
                . 'left panel and one inside a dead `@if ($menu == \'\')` branch, which is why '
                . 'they are a markup-validity finding and NOT a live mis-binding -- a claim that '
                . 'labels bind to the wrong control here would be false',
                $duplicated,
            ));

            $this->assertSame(1, substr_count($this->aboveDeadBranches($view), 'id="' . $duplicated . '"'), sprintf(
                '`id="%s"` no longer has exactly one copy on the live path. That is what makes '
                . 'this pair harmless to a merchant today, so if the live count has risen the '
                . 'duplicate IS now live and every `for`/`aria-controls` pointing at it resolves '
                . 'to the first copy only',
                $duplicated,
            ));
        }
    }
}
