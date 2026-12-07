#!/usr/bin/env python3
"""
P2.5-F-02 -- inversion roster for the menu editor's two instruments.

   tests/Unit/Ui/MenuEditorDeadMarkupCensusTest          (source census)
   tests/Feature/Merchant/MenuEditorLivePathRendersTest  (real render, four combinations)

A census test states that things are DEAD, and the failure mode of such a test is that it passes
because it looked in the wrong place. No amount of re-reading it finds that out: the report is green
either way. So every claim in both files is inverted here -- the dead thing is made live, the live
thing is swept -- and the roster asserts the instrument goes red for each.

THIS SCRIPT IS A CALLER OF `mutate.py`, NOT A SECOND COPY OF IT. The first draft reimplemented the
apply/restore loop: it wrote the file, moved a backup back, and restored the mtime (Blade recompiles
only when the source is NEWER, so a careless restore leaves the mutant live or makes a mutation read
as CAUGHT when the test never saw it). It still got something wrong that the shared harness has
right -- it rewrote `resources/views/menu/edit.blade.php` with default permissions and **silently
dropped the file's executable bit**, which showed up as a `mode change 100755 => 100644` in
`git status` with an empty diff. That is the second-copy hazard this project records for figures and
for brace walks, arriving in a 250-line tool nobody would think to review. Reusing `mutate.py` also
buys the roster two things the copy did not have: `--check`, so a dead anchor is caught by the Unit
suite rather than by a human reading a skip, and the refusal of any anchor that does not occur
EXACTLY ONCE, which is why every `old` below carries surrounding context.

WHAT THE RUN ESTABLISHED, recorded here because two entries exist only because they failed first:

  * `M3` survived in the first draft. The census asserted that `custom-control-label` is declared in
    a loaded sheet, but never that the VIEW still uses it -- so a sweep stripping the class off every
    checkbox on the screen, the exact mistake the case exists to prevent, passed. "Alive in the
    stylesheet" is not "still used by the markup".
  * The assertion added to close that gap then passed for the wrong reason one layer down: it was
    keyed on `class="custom-control-label"`, and all eight markup occurrences are `'class' => '...'`
    values in `Form::label()` arrays, so the needle matched zero of them. A dangerous-spellings list
    inside the census written to catch dangerous-spellings lists.
  * `M8` and `M10` come from the render, which found what neither the census nor the worklist could:
    `@permission('Create Menu')` gates all four live "Add to Menu" buttons, and the live path leaves
    exactly three `<div>`s unclosed.

Run from the repository root: `python3 tests/Support/bin/mutate-p25-f02-menu-editor.py`, or
`--check` for the static half. Measured 2026-12-06: 12 entries, 11 caught and 1 deliberately equivalent (entry 9c, which records that the four inner button gates are redundant on purpose).
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main   # noqa: E402

VIEW = 'resources/views/menu/edit.blade.php'
DS = 'public/css/store-syria-ds.css'
CENSUS = 'tests/Unit/Ui/MenuEditorDeadMarkupCensusTest.php'
RENDER = 'tests/Feature/Merchant/MenuEditorLivePathRendersTest.php'

MUTATIONS = [
    Mutation(
        name='1. an element really gets id="menuitems", making the three hard-coded light-mode '
             'literals live -- the dark-mode finding that was withdrawn',
        path=VIEW,
        old='<div class="col-xxl-3 col-lg-5 col-md-6 cat-form menu-tab-view" id="accordionExample ">',
        new='<div class="col-xxl-3 col-lg-5 col-md-6 cat-form menu-tab-view" id="accordionExample ">\n'
            '                            <div id="menuitems"></div>',
        test_file=CENSUS,
        filter='test_the_hard_coded_light_mode_colours_are_scoped_to_an_element_that_does_not_exist',
    ),
    Mutation(
        name='2. the trailing space in the accordion id is tidied away, so data-bs-parent resolves '
             'and the recorded finding is stale (census half)',
        path=VIEW,
        old='cat-form menu-tab-view" id="accordionExample ">',
        new='cat-form menu-tab-view" id="accordionExample">',
        test_file=CENSUS,
        filter='test_the_accordion_parent_id_carries_a_trailing_space_so_nothing_answers_it',
    ),
    Mutation(
        name='3. the same tidy-up, asked of the RENDER -- because a Blade echo or a component could '
             'in principle normalise the attribute on the way out, and only the response says',
        path=VIEW,
        old='cat-form menu-tab-view" id="accordionExample ">',
        new='cat-form menu-tab-view" id="accordionExample">',
        test_file=RENDER,
        filter='test_the_accordion_parent_id_reaches_the_browser_still_broken',
    ),
    Mutation(
        name='4. custom-control-label is swept off a LIVE label as part of the "dead Bootstrap 4 '
             'custom-form classes" group -- the mutation that survived the first draft',
        path=VIEW,
        old="'class' => 'form-check-input brand-item',\n"
            "                                                        ]) !!}\n"
            "                                                        {!! Form::label('brandCheck' . $brand_id, $brand, ['class' => 'custom-control-label ms-1']) !!}",
        new="'class' => 'form-check-input brand-item',\n"
            "                                                        ]) !!}\n"
            "                                                        {!! Form::label('brandCheck' . $brand_id, $brand, ['class' => 'ms-1']) !!}",
        test_file=CENSUS,
        filter='test_the_bootstrap_four_custom_form_classes_are_not_one_removable_group',
    ),
    Mutation(
        name='5. a fifth data-bs-parent arrives on the LIVE path while the source total stays six',
        path=VIEW,
        old='id="add-categories">',
        new='data-bs-parent="#accordionExample" id="add-categories">',
        test_file=RENDER,
        filter='test_the_accordion_parent_id_reaches_the_browser_still_broken',
    ),
    Mutation(
        name='6. the design system stops declaring .ss-label__required, so there is nothing to move '
             'this view\'s four markers onto and the recorded remediation is wrong',
        path=DS,
        old='.ss-label__required { color: var(--ss-danger); margin-inline-start: 2px; }',
        new='.ss-label__req2 { color: var(--ss-danger); margin-inline-start: 2px; }',
        test_file=CENSUS,
        filter='test_the_required_marker_this_view_uses_is_styled_by_nothing',
    ),
    Mutation(
        name='7. one of the four validation-required markers is dropped',
        path=VIEW,
        old="<div class=\"col-6\">\n"
            "                                            <div class=\"form-group\">\n"
            "                                                {!! Form::label('menu_name', __('Name'), ['class' => 'col-form-label']) !!} <span class=\"validation-required\">*</span>",
        new="<div class=\"col-6\">\n"
            "                                            <div class=\"form-group\">\n"
            "                                                {!! Form::label('menu_name', __('Name'), ['class' => 'col-form-label']) !!}",
        test_file=CENSUS,
        filter='test_the_required_marker_this_view_uses_is_styled_by_nothing',
    ),
    Mutation(
        name='8. the dead branch condition is INVERTED, bringing 103 lines of unreachable markup -- '
             'three pull-right buttons and three required markers -- to life. Note the `!=`: the '
             'first attempt used `$menu->name == \'\'`, which is ALSO false for a named menu, so '
             'the branch stayed dead and the mutation SURVIVED against a correct test. An '
             'equivalent mutation reads exactly like a weak assertion',
        path=VIEW,
        # RE-POINTED 2026-12-06: the `P2.5-F-02` repair swapped these two lines (the column's
        # opening tag moved INSIDE the condition), so the old anchor matched nothing and `--check`
        # said so immediately. This is the cheap case of the stale-key class -- the anchor is a
        # string, not a line number, and it still rotted, because the change was to the very
        # structure it named.
        old="                            @if ($menu == '')\n"
            '                                <div class="col-xxl-9 col-lg-7 col-md-6 cat-view">',
        new="                            @if ($menu->name != '')\n"
            '                                <div class="col-xxl-9 col-lg-7 col-md-6 cat-view">',
        test_file=RENDER,
        filter='test_the_dead_branches_send_nothing_and_the_live_branch_sends_its_heading',
    ),
    Mutation(
        name='9. the column gate is narrowed back to `Edit Menu`, which is the regression this '
             'slice repaired: an edit-only merchant is served every picker and selection control '
             'again, and never sees the read-only state',
        path=VIEW,
        old="                                @permission('Create Menu')\n"
            "                                <div class=\"accordion accordion-flush\">",
        new="                                @permission('Edit Menu')\n"
            "                                <div class=\"accordion accordion-flush\">",
        test_file=RENDER,
        filter='test_an_edit_only_merchant_gets_a_readable_read_only_state_not_a_dead_form',
    ),
    Mutation(
        name='9b. the read-only state is deleted, leaving an edit-only merchant a blank column '
             'with no explanation -- a different defect, not a fix for the dead form',
        path=VIEW,
        old='                                <x-ss.empty icon="lock" :title="__(\'Adding menu items needs permission\')"',
        new='                                <x-ss.nothing-here-at-all icon="lock" :title="__(\'Adding menu items needs permission\')"',
        test_file=RENDER,
        filter='test_an_edit_only_merchant_gets_a_readable_read_only_state_not_a_dead_form',
    ),
    Mutation(
        name='9c. DELIBERATELY EQUIVALENT: the categories button\'s OWN `@permission` pair is '
             'removed, BOTH directives together. It survives, and that is the point -- the button '
             'now also sits inside the column-wide gate, so the four inner gates are redundant '
             'defence in depth. They are kept rather than tidied away precisely because a later '
             'change narrowing the outer wrapper would otherwise expose four submit controls at '
             'once. If this entry ever reports CAUGHT, the outer wrapper has been narrowed and '
             'entry 9 is the one to read. NOTE THE "BOTH DIRECTIVES": the first version removed '
             'only the opening one and was CAUGHT, because the orphaned `@endpermission` closed '
             'the OUTER gate early and spilled the rest of the column out of it. That mutation '
             'was measuring Blade structure, not the gate, and its equivalence argument described '
             'an edit it did not make.',
        path=VIEW,
        old="                                                    @permission('Create Menu')\n"
            "                                                    <button type=\"button\" class=\"pull-right btn btn-primary btn-sm\"\n"
            "                                                        id=\"add-categories\">{{ __('Add to Menu') }}</button>\n"
            "                                                    @endpermission\n",
        new="                                                    <button type=\"button\" class=\"pull-right btn btn-primary btn-sm\"\n"
            "                                                        id=\"add-categories\">{{ __('Add to Menu') }}</button>\n",
        test_file=RENDER,
        filter='test_an_edit_only_merchant_gets_a_readable_read_only_state_not_a_dead_form',
        expected='survives',
    ),
    Mutation(
        name='10. the drop target is emitted unconditionally, which is what a careless repair of the '
             'empty-state row looks like -- and it also closes one of the three unclosed divs',
        path=VIEW,
        old='@if (count($menuItems) > 0)',
        new='@if (true)',
        test_file=RENDER,
        filter='test_a_new_menu_is_served_with_no_drop_target_at_all',
    ),
    Mutation(
        name='11. the right-hand column is re-orphaned -- its opening tag moves back OUTSIDE the '
             'dead `@if` that holds its closer, which is the defect exactly as it shipped. This is '
             'the mutant that matters: it is balanced in SOURCE (65/65) and unbalanced only when '
             'rendered, so a source census cannot see it and a status assertion cannot either. '
             'What it costs is 223px of the editor at 1440 and 103 of 339 at 768, because the '
             'browser recovers by making the content column a CHILD of the orphan.',
        path=VIEW,
        old="                            @if ($menu == '')\n"
            '                                <div class="col-xxl-9 col-lg-7 col-md-6 cat-view">\n',
        new='                            <div class="col-xxl-9 col-lg-7 col-md-6 cat-view">\n'
            "                                @if ($menu == '')\n",
        test_file=RENDER,
        filter='test_the_live_path_leaves_exactly_three_divs_unclosed_in_all_four_combinations',
    ),
    Mutation(
        name="12. the section's two outermost closers go away again, leaving `col-xl-12` and the "
             "section's own `row` open so the LAYOUT's closers are consumed closing them. The "
             'stack dump then names `dash-container` and `dash-content`, two elements this view '
             'does not contain -- which is how the defect was mistaken for shared chrome, and '
             'four other admin screens measuring balanced on the same shell is what refuted that.',
        path=VIEW,
        old='    </div>\n</div>\n    @endsection\n',
        new='    @endsection\n',
        test_file=RENDER,
        filter='test_the_live_path_leaves_exactly_three_divs_unclosed_in_all_four_combinations',
    ),
    Mutation(
        name='13. the live content column goes back to `col-sm-9`, which balances the count and '
             'is still wrong -- the exact failure the superseded "pinned at 3, not 0" comment '
             'warned about. `col-sm-9` is not the complement of the picker column\'s `col-xxl-3 '
             "col-lg-5 col-md-6`: 6+9 and 5+9 both overflow a 12-column row. It only ever looked "
             'right because the orphan above was swallowing it.',
        path=VIEW,
        # THE ANCHOR CARRIES THE LINE ABOVE IT, AND THE REASON IS WORTH KEEPING. Written as the
        # bare indented tag, it matched TWICE: the dead branch holds the same tag at 32 spaces, and
        # a 24-space anchor is a SUBSTRING of a 32-space line. So a whitespace-led anchor can
        # silently match a more deeply indented twin, and the "exactly once" rule is what caught it
        # -- a mutation applied to the dead branch would have changed nothing a merchant can reach
        # and SURVIVED, reading as a weak test.
        old='--}}\n                        <div class="col-xxl-9 col-lg-7 col-md-6 cat-view">\n',
        new='--}}\n                        <div class="col-sm-9 cat-view">\n',
        test_file=RENDER,
        filter='test_an_edit_only_merchant_gets_a_readable_read_only_state_not_a_dead_form',
    ),
]


if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
