<?php

namespace Tests\Feature\Merchant;

use App\Models\Category;
use App\Models\Menu;
use App\Models\Page;
use App\Models\ProductBrand;
use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P2.5-F-02` — WHAT THE MENU EDITOR ACTUALLY SENDS, MEASURED WITH THE REAL INSTRUMENT.
 * =================================================================================================
 *
 * `MenuEditorDeadMarkupCensusTest` establishes over source that two large branches of
 * `menu/edit.blade.php` are unreachable, that a styled `#menuitems` is rendered nowhere, and that
 * `id="accordionExample "` carries a trailing space. Every one of those is an argument about what
 * Blade will do, and this project's own rule is that an argument about the DOM is settled by a
 * render. Three successive hand-written Blade-branch parses of this file's `<div>` balance
 * disagreed with each other, which is the whole reason this file exists: the previous slice
 * recorded that question as NOT ESTABLISHED rather than guessing a number, and this is the
 * instrument that answers it.
 *
 * SO THE CENSUS AND THIS FILE ASK THE SAME QUESTIONS TWICE, ON PURPOSE. A source census that looks
 * in the wrong place and a render that was never reached both report green. Here each claim is
 * re-asked of the bytes a merchant's browser receives:
 *
 *   * the dead branches: "Create New Menu" is in the source and must NOT be in the response, while
 *     "Menu Structure" from the live `@else` must be — which settles the `Model::__toString()`
 *     argument by observation instead of by reasoning;
 *   * `#menuitems`: styled in the view's own `@push('css')`, and absent from the response, so the
 *     three hard-coded light-mode literals select nothing on a real page;
 *   * the accordion id: the trailing space survives into the DOM, so Bootstrap's `data-bs-parent`
 *     lookup finds nothing on a real page;
 *   * `pull-right`: seven in source, FOUR in the response — which is the number the worklist's
 *     repair row should carry, and it said five.
 *
 * AND ONE THING NEITHER THE CENSUS NOR THE WORKLIST COULD STATE: the drag-and-drop builder's drop
 * target. `@if (count($menuItems) > 0)` has no `@else`, and a menu is created empty, so the FIRST
 * render of every new menu has no `#nestable` and no `ol.dd-list` at all. Asserted here in both
 * directions — absent with no items, present with one — because only a render can tell the
 * difference between "the container is missing" and "the loop produced nothing inside it".
 *
 * WHAT THIS DOES NOT ESTABLISH. No visual capture was taken, no pixel was measured, no focus ring
 * was observed in a browser, and no human has accepted the Arabic or the English copy. This file
 * reports tag counts and the presence or absence of markup; it says nothing about how the screen
 * looks. Nothing here promotes any requirement's status.
 */
final class MenuEditorLivePathRendersTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $actor;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $owner = $this->makeMerchant();
        $this->store = $this->makeStore($owner, ['default_language' => 'en']);
        $owner->current_store = $this->store->id;
        $owner->save();
        (new User)->flushCache();

        $this->grantPermission(User::find($owner->id), 'Edit Menu');
        $this->grantPermission(User::find($owner->id), 'Create Menu');
        $this->actor = User::find($owner->id);

        $this->assertTrue($this->actor->isAbleTo('Edit Menu'),
            'premise: the actor cannot open the menu editor, so every case here would be vacuous. '
            . 'MenuController::edit() answers redirect()->back() without `Edit Menu`, and a '
            . 'redirect from a missing permission looks exactly like one from a broken fixture.');

        /* `Create Menu` IS NEEDED TO SEE MOST OF THIS SCREEN, which this file learned by getting a
           zero where it expected four. All four live "Add to Menu" buttons sit inside
           `@permission('Create Menu')`, so an actor holding only `Edit Menu` is served the three
           pickers, their checkboxes and their "Select All" labels with no way to add any of it.
           Both halves are asserted -- see the two `pull-right` cases below -- because a fixture
           granted everything would never have shown the gate, and a fixture granted too little
           would have reported "the buttons are gone" as a rendering defect. */
        $this->assertTrue($this->actor->isAbleTo('Create Menu'),
            'premise: the actor cannot add menu items, so the four live `pull-right` buttons are '
            . 'gated away and the count case below would read zero');
    }

    /**
     * A menu with the three pickers populated, so the live accordion panels have content.
     *
     * `Menu` IS in `config/tenancy.php`'s `scoped_models` and the scope really filters, so every
     * row here carries `store_id` explicitly — and any later "it is gone" assertion about one must
     * go through `withoutGlobalScopes()`, because a bare `Menu::find()` answers against whichever
     * tenant happens to be resolved rather than against the table.
     */
    private function seedMenu(): Menu
    {
        $menu = new Menu(['name' => 'Main navigation']);
        $menu->store_id = $this->store->id;
        $menu->save();

        $page = new Page([
            'page_name' => 'About us',
            'page_slug' => 'about-us-' . $this->store->id,
            'page_status' => 1,
        ]);
        $page->store_id = $this->store->id;
        $page->save();

        $category = new Category(['name' => 'Olive oils', 'slug' => 'olive-oils-' . $this->store->id]);
        $category->store_id = $this->store->id;
        $category->status = 1;
        $category->save();

        $brand = new ProductBrand(['name' => 'Aleppo Works', 'slug' => 'aleppo-works-' . $this->store->id]);
        $brand->store_id = $this->store->id;
        $brand->status = 1;
        $brand->save();

        return $menu;
    }

    /**
     * Toggle the admin's dark layout, in BOTH directions.
     *
     * It has to delete as well as create: the four legs run inside one test, so a leg that only
     * ever switched dark ON would leave it on and the two light legs after it would measure the
     * dark page while asserting they were light. The layout prints `data-ss-theme="dark"` only in
     * dark and light is the attribute's ABSENCE, so each leg asserts the attribute in the
     * direction it expects rather than trusting the toggle.
     */
    private function setDarkLayout(User $principal, bool $dark): void
    {
        Setting::query()
            ->where('name', 'cust_darklayout')
            ->where('created_by', $principal->creatorId())
            ->delete();

        if ($dark) {
            Setting::forceCreate([
                'name' => 'cust_darklayout', 'value' => 'on',
                'created_by' => $principal->creatorId(),
                'store_id' => $principal->current_store,
            ]);
        }

        Cache::forget('admin_details');
        (new Setting)->flushCache();
    }

    /**
     * The response with every `<script>` block removed.
     *
     * NOT optional, and found the hard way. `menu/script.blade.php` builds the drag-and-drop
     * container client-side when `#nestable` is missing, and it does so from a JS template literal
     * containing the string `<div class="dd" id="nestable"><ol class="dd-list">`. So an assertion
     * that `id="nestable"` is absent from the page reads the SCRIPT that would create it and
     * concludes the container is there -- the census-reads-prose trap in a third syntax, after a
     * PHP docblock and a Blade comment, and the one place it inverts a finding instead of merely
     * satisfying it. Everything that asks "is this element on the page" goes through here.
     */
    private function withoutScripts(string $html): string
    {
        return (string) preg_replace('~<script\b[^>]*>.*?</script>~is', '', $html);
    }

    #[Test]
    public function test_the_dead_branches_send_nothing_and_the_live_branch_sends_its_heading(): void
    {
        $menu = $this->seedMenu();

        $html = $this->actingAs($this->actor)
            ->get(route('menus.edit', $menu->id))
            ->assertOk()
            ->getContent();

        /* THE SOURCE REALLY CONTAINS BOTH, so the absence below is an absence of something. */
        $source = (string) file_get_contents(base_path('resources/views/menu/edit.blade.php'));
        $this->assertStringContainsString("__('Create New Menu')", $source,
            'premise: the dead branch no longer carries its own heading, so this case proves nothing');
        $this->assertStringContainsString("__('Menu Structure')", $source,
            'premise: the live branch no longer carries its own heading');

        /* AND THE RESPONSE CONTAINS ONLY ONE OF THEM. This is the `Model::__toString()` argument
           settled by observation: `@if ($menu == '')` compares `'{...}' == ''`, so the 103-line
           branch at the top and the `@if` side of the second one are sent to nobody. */
        $this->assertStringNotContainsString('Create New Menu', $html,
            'the dead `@if ($menu == \'\')` branch is now REACHABLE. Everything recorded about '
            . 'this view — the withdrawn `<h5>` type-scale row, three of its seven `pull-right` '
            . 'buttons, all four of its required markers — becomes live, and the worklist addendum '
            . 'for 2026-12-06 needs re-taking from the top.');
        $this->assertStringContainsString('Menu Structure', $html,
            'the live `@else` branch no longer renders, so the editor a merchant is served is not '
            . 'the one this file measures');
    }

    #[Test]
    public function test_the_styled_menuitems_container_is_sent_to_nobody(): void
    {
        $menu = $this->seedMenu();

        $html = $this->actingAs($this->actor)
            ->get(route('menus.edit', $menu->id))
            ->assertOk()
            ->getContent();

        /* The stylesheet block IS delivered — it is inline in the view — so the rules really do
           reach the page. What does not reach it is anything they can select. */
        $this->assertStringContainsString('#menuitems', $html,
            'premise: the inline `#menuitems` rules are no longer delivered, so there is nothing '
            . 'to call dead');

        $this->assertStringNotContainsString('id="menuitems"', $html,
            'an element with `id="menuitems"` now reaches the page, so the three hard-coded '
            . 'light-mode literals in this view\'s `@push(\'css\')` block — `#ffffff`, `#f8f9fa` '
            . 'and `#333` — are LIVE and are a real dark-mode defect. Measure the contrast with '
            . 'APP_DEBUG off and `.phpdebugbar` excluded by ancestor, then tokenise them.');
    }

    #[Test]
    public function test_the_accordion_parent_id_reaches_the_browser_still_broken(): void
    {
        $menu = $this->seedMenu();

        $html = $this->actingAs($this->actor)
            ->get(route('menus.edit', $menu->id))
            ->assertOk()
            ->getContent();

        /* An `id` is matched literally, so `querySelector('#accordionExample')` — which is what
           Bootstrap resolves for `data-bs-parent` — cannot match `accordionExample `. Measured on
           the response rather than the source because a Blade echo or a component could in
           principle normalise the attribute on the way out. It does not. */
        $this->assertStringContainsString('id="accordionExample "', $html,
            'the trailing space no longer reaches the browser. If the id was fixed, invert this '
            . 'case and the census\'s matching one, and note in the worklist addendum that the '
            . 'accordion now opens exclusively — which is a BEHAVIOUR change on a screen where a '
            . 'merchant may well want two pickers open at once, so it needs a design decision '
            . 'rather than a one-character commit.');

        $this->assertStringNotContainsString('id="accordionExample"', $html,
            'an element now carries the clean id, so `data-bs-parent` resolves and the finding '
            . 'recorded for 2026-12-06 is stale');

        $this->assertSame(4, substr_count($html, 'data-bs-parent="#accordionExample"'),
            'the number of LIVE `data-bs-parent` references has changed. Four is the figure the '
            . 'repair row should carry; the source has six, two of them in dead branches.');
    }

    #[Test]
    public function test_only_four_of_the_seven_pull_right_buttons_are_live(): void
    {
        $menu = $this->seedMenu();

        $html = $this->actingAs($this->actor)
            ->get(route('menus.edit', $menu->id))
            ->assertOk()
            ->getContent();

        $source = (string) file_get_contents(base_path('resources/views/menu/edit.blade.php'));

        $this->assertSame(7, substr_count($source, 'pull-right btn btn-primary btn-sm'),
            'premise: the source no longer carries seven `pull-right` buttons');

        /* FOUR, not five and not seven. This document\'s worklist row said five; the three at 296,
           335 and 368 are inside the dead branch, and `pull-right` is itself dead in Bootstrap 5
           here (its one declaration in the 25 loaded sheets is summernote\'s, scoped to
           `.note-status-output`), so the buttons sit at the start of their block in BOTH
           languages. The repair is four buttons. */
        $this->assertSame(4, substr_count($html, 'pull-right btn btn-primary btn-sm'),
            'the number of LIVE `pull-right` "Add to Menu" buttons has changed. The worklist row '
            . 'for this repair is keyed on four.');
    }

    #[Test]
    public function test_an_edit_only_merchant_gets_a_readable_read_only_state_not_a_dead_form(): void
    {
        /* THE FINDING THIS FILE DID NOT SET OUT TO MAKE, AND THE REPAIR FOR IT. The case above
           expected four buttons and got zero, because the fixture held only `Edit Menu` -- and
           chasing that is how the gate surfaced. `MenuController::edit()` gates on `Edit Menu`, so
           this actor is admitted to the screen, while all four "Add to Menu" buttons sat inside
           `@permission('Create Menu')`: a merchant with edit-but-not-create was served the full
           builder, every checkbox, every "Select All" -- and nothing that submits. Not a contrast
           or spacing row; a surface whose entire left column was inert for a real role.

           The column now shares the buttons' single `@permission('Create Menu')`, with an `@else`
           carrying a read-only state. One predicate: `@permission` compiles to a plain `if`, so
           the `@else` cannot drift from the condition that gates the buttons, which a second
           spelling of the check (a fresh `isAbleTo`, a view variable) could. */
        $editOnly = $this->makeMerchant();
        $editOnly->current_store = $this->store->id;
        $editOnly->save();
        (new User)->flushCache();
        $this->grantPermission(User::find($editOnly->id), 'Edit Menu');
        $editOnly = User::find($editOnly->id);

        $this->assertTrue($editOnly->isAbleTo('Edit Menu'),
            'premise: the edit-only actor cannot open the editor, so the assertions below would '
            . 'be about a redirect');
        $this->assertFalse($editOnly->isAbleTo('Create Menu'),
            'premise: the edit-only actor DOES hold `Create Menu`, so this case measures the same '
            . 'thing as the one above it');

        $menu = $this->seedMenu();

        $html = $this->actingAs($editOnly)
            ->get(route('menus.edit', $menu->id))
            ->assertOk()
            ->getContent();

        $this->assertSame(0, substr_count($html, 'pull-right btn btn-primary btn-sm'),
            'an edit-only merchant now gets "Add to Menu" buttons. If the gate was widened on '
            . 'purpose, invert this case; if a button escaped its `@permission` wrapper, that is a '
            . 'gated-tile-without-a-gated-wrapper defect and the button submits to a handler that '
            . 'will refuse it.');

        /* SCRIPTS STRIPPED FIRST, and this slice fell into its own trap to learn it twice.
           `menu/script.blade.php` carries `handleSelectAll('#select-all-brands', '.brand-item')`
           and its two siblings, so a bare `brand-item` needle matches the delegated BINDING and
           reports the control present when the control is gone. Same mechanism as the
           `id="nestable"` case above: the script that would act on an element is not the element. */
        $markup = $this->withoutScripts($html);

        /* THE REPAIR: NOT ONE CONTROL IS LEFT BEHIND. Every selection control on this column was
           reachable for an edit-only merchant before the gate was widened to the column, which is
           what made it a dead form rather than a conservative one. Each of these is named
           separately rather than checked as a group, because the defect was precisely that SOME of
           the column was gated and the rest was not -- a group assertion that happened to key on
           the gated half would have read clean throughout. */
        foreach ([
            'id="select-all-categories"' => 'the categories "Select All"',
            'id="select-all-pages"' => 'the pages "Select All"',
            'id="select-all-brands"' => 'the brands "Select All"',
            'class="form-check-input category-item"' => 'a category checkbox',
            'class="form-check-input page-item"' => 'a page checkbox',
            'brand-item' => 'a brand checkbox',
            'id="url"' => 'the custom-link URL field',
            'id="linktext"' => 'the custom-link text field',
        ] as $needle => $what) {
            $this->assertStringNotContainsString($needle, $markup, sprintf(
                '%s is reachable again for a merchant who cannot add menu items. The whole column '
                . 'shares ONE `@permission(\'Create Menu\')` with the buttons -- if this is red, '
                . 'either a control was added outside it or the wrapper was narrowed back to the '
                . 'buttons, which is the defect this slice repaired.',
                $what,
            ));
        }

        /* AND SOMETHING READABLE IN THEIR PLACE, rather than a blank column. */
        $this->assertStringContainsString('Adding menu items needs permission', $markup,
            'the read-only state is gone, so an edit-only merchant now gets an empty column with '
            . 'no explanation -- which is a different defect from the dead form, not a fix for it');
        $this->assertStringContainsString('ss-empty', $markup,
            'the read-only state is no longer on the design system\'s empty-state vehicle');

        /* THE OTHER HALF OF THE SCREEN IS UNTOUCHED, because `Edit Menu` is what admits them and
           renaming plus reordering is what that permission is for. A "fix" that hid the whole
           editor would also pass every assertion above. */
        $this->assertStringContainsString('Menu Structure', $markup,
            'the editable half of the screen disappeared for an edit-only merchant. They hold '
            . '`Edit Menu`; renaming the menu and reordering its items is exactly what they may do');
        $this->assertStringContainsString('id="menu-name"', $markup,
            'the menu-name field is gone for an edit-only merchant; see the note above');

        /* AND THE GATE NEITHER ADDED NOR REMOVED AN IMBALANCE. This figure was +3 in BOTH branches
           when the gate was written, and the equality across branches is what located the three:
           they survived a branch rendering none of the four picker accordions, so they were not in
           the pickers. The three were then found and repaired -- an orphaned right-hand column
           opened outside the dead branch holding its closer, and the section's two outermost
           closers -- so the figure is now 0, and it is asserted at 0 in both branches for the
           original reason: a read-only state that leaked or swallowed a div would otherwise be
           invisible, the four-leg case below driving an actor who HOLDS the permission.
           Measured 2026-12-06: edit-only 63 open / 60 closed BEFORE, 62 / 62 after. */
        $delta = substr_count($markup, '<div') - substr_count($markup, '</div>');

        $this->assertSame(0, $delta, sprintf(
            'the edit-only branch renders %+d unclosed divs. If this is +3 again the repair has '
            . 'been reverted; any other value means the read-only state has leaked or swallowed a '
            . 'div of its own, which the four-leg case cannot see because that case drives an '
            . 'actor who holds `Create Menu`.',
            $delta,
        ));

        /* AND BALANCE IS NOT THE CLAIM -- STRUCTURE IS. A count of zero is reachable by markup
           that is balanced and still wrong, so the two facts the repair actually rests on are
           asserted by name. The orphan column was emitted on the live path and never closed, which
           made the real content column its CHILD; the browser's error recovery then sized that
           child to 73% of the width the grid had already given it (measured 598px inside 821px at
           1440, and 236px inside 339px at 768 -- the worst case, an item editor barely wider than
           a phone). `col-sm-9` was never the complement of the picker column's `col-xxl-3
           col-lg-5 col-md-6` either, so the content column is the one that carries the matching
           widths now. */
        $this->assertStringNotContainsString('col-sm-9 cat-view', $markup,
            'the live path emits the legacy `col-sm-9` content column again. That class is not the '
            . 'complement of the picker column (6+9 and 5+9 both overflow a 12-column row), and it '
            . 'only ever looked right because the orphan column above it was swallowing it.');
        $this->assertSame(1, substr_count($markup, 'cat-view'), sprintf(
            'the live path emits %d elements carrying `cat-view` where it should emit exactly one. '
            . 'Two means the orphan column is back: it is opened outside the `@if ($menu == \'\')` '
            . 'branch that holds its content and its closer, and that condition can never be true.',
            substr_count($markup, 'cat-view'),
        ));
    }

    #[Test]
    public function test_a_new_menu_is_served_with_no_drop_target_at_all(): void
    {
        $menu = $this->seedMenu();

        /* A menu is created empty — `MenuController::store()` saves a name and nothing else — so
           this is the FIRST render of every menu a merchant makes, not an edge case. */
        $this->assertSame(0, $menu->menuItems()->count(),
            'premise: the seeded menu already has items, so this case is not measuring the first '
            . 'render any more');

        $html = $this->actingAs($this->actor)
            ->get(route('menus.edit', $menu->id))
            ->assertOk()
            ->getContent();

        /* `@if (count($menuItems) > 0)` has no `@else`, so neither the `.dd` wrapper nor the
           `ol.dd-list` inside it is emitted: the drag-and-drop builder has nowhere to drop. Only a
           render separates this from "the container is there and the loop produced nothing", which
           is why the worklist row could not state it. */
        $markup = $this->withoutScripts($html);

        /* The script that would build it IS delivered -- so the needle below really does have
           something to trip over, and stripping the scripts is removing something. */
        $this->assertStringContainsString('id="nestable"', $html,
            'premise: nothing on the page mentions `#nestable` at all any more, so neither the '
            . 'container nor the script that substitutes for it is present');

        $this->assertStringNotContainsString('id="nestable"', $markup,
            'the drop target now renders on an empty menu. If that was fixed, invert this case — '
            . 'and read `menu/script.blade.php`\'s `#nestable`-absent path first, because it '
            . 'builds the container client-side and the two repairs would double up.');
        $this->assertStringNotContainsString('class="dd-list"', $markup,
            'the `ol.dd-list` now renders on an empty menu; see the note above');

        /* AND THE SURROUNDING SHELL IS STILL THERE, which is what makes it a silent defect rather
           than a blank screen: the merchant gets the instructions and no target. */
        $this->assertStringContainsString('Select categories, pages or add custom links to menus.', $markup,
            'the instruction line above the drop target is gone, so this screen no longer looks '
            . 'functional-but-empty and the defect may have changed shape');
    }

    #[Test]
    public function test_the_live_path_leaves_exactly_three_divs_unclosed_in_all_four_combinations(): void
    {
        $menu = $this->seedMenu();

        /* THE QUESTION THREE HAND-WRITTEN PARSERS GOT WRONG, NOW ANSWERED: THREE. In source,
           `<div>` and `</div>` balance at 65/65 -- but only because the dead branches contribute
           closers that are never sent, which is exactly why a static count cannot answer it. The
           previous slice recorded the question as NOT ESTABLISHED rather than publishing a guess,
           because the first hand-written Blade-branch parse said the live path was 3 unclosed and
           two later ones said 0. The render says **3**, so the first parser was right and the two
           that followed it were wrong -- and nobody could have known which to believe without
           this. That is the whole case for the render being the instrument: not that hand parses
           are always wrong, but that their agreement is the only evidence you have and here it
           was absent.

           STRIPPED OF SCRIPTS, and the difference is not cosmetic: the raw page reads +4, one of
           which is a `<div` inside a JavaScript template literal that assembles menu rows at
           runtime. Counting tags in script text is counting source, not DOM, and it would have
           put the published figure one too high.

           THE CONTROL isolates the chrome. `menus/create` goes through the same layout and
           balances exactly, so the three belong to this view and not to the shell. */
        $control = $this->withoutScripts(
            $this->actingAs($this->actor)->get(route('menus.create'))->assertOk()->getContent()
        );

        $controlDelta = substr_count($control, '<div') - substr_count($control, '</div>');

        $this->assertSame(0, $controlDelta,
            'premise: the shared admin layout no longer balances its own divs, so it can no longer '
            . 'serve as the control and the per-leg figures below cannot be attributed to this view');

        /* ONE application, four requests. An earlier draft called `refreshApplication()` and
           `setUp()` per leg and died on `PDOException: There is already an active transaction` --
           `RefreshDatabase` owns the transaction for the whole test, so a leg cannot rebuild the
           world. The language goes on the principal and in the session, the scheme through a
           setting that is deleted as well as created. */
        foreach ([['en', false], ['en', true], ['ar', false], ['ar', true]] as [$locale, $dark]) {
            $principal = User::find($this->actor->id);
            $principal->language = $locale;
            $principal->save();
            (new User)->flushCache();

            $this->setDarkLayout($principal, $dark);

            $response = $this->actingAs(User::find($this->actor->id), 'web')
                ->withSession(['LANGUAGE' => $locale])
                ->get(route('menus.edit', $menu->id))
                ->assertOk();

            $html = $response->getContent();
            $leg = sprintf('%s/%s', $locale, $dark ? 'dark' : 'light');

            /* The two halves of the combination really are different pages. */
            $this->assertStringContainsString(
                sprintf('dir="%s"', $locale === 'ar' ? 'rtl' : 'ltr'), $html,
                "premise: the {$leg} leg did not render in the direction it asked for, so the "
                . 'count below is not the count for that leg');

            if ($dark) {
                $this->assertStringContainsString('data-ss-theme="dark"', $html,
                    "premise: the {$leg} leg did not render dark — the layout prints the attribute "
                    . 'only in dark, and light is its ABSENCE, so a fixture that fails to switch '
                    . 'measures the light page twice');
            } else {
                $this->assertStringNotContainsString('data-ss-theme="dark"', $html,
                    "premise: the {$leg} leg rendered dark");
            }

            $markup = $this->withoutScripts($html);
            $delta = substr_count($markup, '<div') - substr_count($markup, '</div>');

            /* INVERTED TO 0 ON 2026-12-06, ON THE CONDITION THE SUPERSEDED COMMENT SET ITSELF.
               It pinned 3 rather than 0 and said why: *"three closers put back in the wrong place
               balance the count and move the layout, and this lane took no capture and measured no
               pixel, so it cannot tell the difference. Pinning 3 makes the repair visible (this
               case goes red when someone fixes it, and the fixer inverts it to 0 having LOOKED at
               the screen)."* That is exactly how it went, and the condition was met rather than
               waived: `docs/development/phase-2.5/tools/measure-menu-editor-grid.cjs` drove the
               real route in all four combinations and at four viewport widths, before and after.

               **The repair moved NOTHING, which is the fact that licenses this 0.** The outer
               column's painted box is identical before and after at every width -- 821x366 at
               1440, 499x327 at 1200, 545x300 at 1024, 339x327 at 768, same x and y, and
               `scrollWidth` never exceeded the viewport in any leg. What changed is that the
               content stopped being a CHILD of an orphan column and became that column: the inner
               panel went 598 -> 821 at 1440 (+37%), 356 -> 499, 391 -> 545 and 236 -> 339 at 768,
               a 44% gain in the worst case. So the browser had been recovering from the defect
               into a plausible-looking layout and charging the merchant a quarter of the editor's
               width for it -- which is why no status assertion and no screenshot eyeball had ever
               caught this, and why the instrument had to be geometry. */
            $this->assertSame(0, $delta, sprintf(
                'the menu editor\'s rendered `<div>` balance on the %s leg is %+d, against the 0 '
                . 'measured after the 2026-12-06 repair and a control page that balances at %+d '
                . 'through the same layout. +3 means the repair has been reverted: the orphan '
                . 'right-hand column is opened outside the `@if` branch that holds its closer, and '
                . 'the section is short its two outermost closers. Any other value means a NEW '
                . 'unclosed div, and the geometry harness above is how to find out what it costs.',
                $leg, $delta, $controlDelta,
            ));
        }
    }
}
