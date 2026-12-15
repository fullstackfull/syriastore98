#!/usr/bin/env python3
"""
`P03-B-02` / `P03-E-01` / `P03-E-03` -- PROVE EVERY RATCHET ON THE THEME EDITOR SHELL BITES.

This project's TDD rule is stricter than the vendored skill's: after a fix, revert it and confirm
the test fails again. The whole-slice revert is recorded separately (19 of 30 tests reddened, 10
contrast findings in 3 groups came back against 2 in 1). THESE are the finer-grained checks: one
mutation per repaired group, plus two that attack the TEST FILE's own claims rather than the views,
because a census whose allowlist has gone stale and a premise that is false both read exactly like
a finished repair.

    group                                           mutation
    the index's live-theme state and empty state    1, 2
    the page list's direct Edit link                3
    the section editor's rails                      4
    the section editor's generated form controls    5, 6
    the version panel's Restore control             7
    the order screen's sort list                    8
    the editor stylesheet's token discipline        9
    the shell's inline-style ban                   10
    the upload trigger that must be a `<label>`    13
    the reverse census (a script selector)         11
    the allowlist itself                           12

Run from the repository root:

    python3 tests/Support/bin/mutate-p03-b02-theme-editor-shell.py

`mutate.py` restores each file's mtime and runs `view:clear` after any Blade change, because a
stale compiled view serves the MUTATION after the revert -- measured in this repository, in both
directions.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

DS_TEST = 'tests/Unit/Ui/ThemeEditorShellDesignSystemTest.php'
LEG_TEST = 'tests/Unit/Ui/ThemeEditorShellLegibilityTest.php'
FEAT_TEST = 'tests/Feature/Theme/ThemeEditorShellRendersTest.php'

INDEX = 'resources/views/theme_customize/index.blade.php'
PAGES = 'resources/views/theme_customize/pages.blade.php'
CUSTOMIZE = 'resources/views/theme_customize/customize.blade.php'
ORDER = 'resources/views/theme_customize/order.blade.php'
PANEL = 'resources/views/theme_customize/_version-panel.blade.php'
SCRIPT = 'resources/views/theme_customize/customize-script.blade.php'
SHEET = 'public/css/store-syria-theme-editor.css'

MUTATIONS = [
    # ---- the index --------------------------------------------------------------------------
    Mutation(
        name='1. the live theme stops being named',
        path=INDEX,
        old='<span class="ss-badge ss-badge--success">{{ __(\'Live on your storefront\') }}</span>',
        new='<span>{{ __(\'Live on your storefront\') }}</span>',
        test_file=DS_TEST,
        filter='test_the_theme_index_names_the_live_theme_and_has_an_empty_state',
    ),
    Mutation(
        name='2. the empty state is dropped and the blank bar comes back',
        path=INDEX,
        old='''            <x-ss.empty
                :title="__('No themes available')"''',
        new='''            <x-ss.nothing
                :title="__('No themes available')"''',
        test_file=FEAT_TEST,
        filter='test_the_index_shows_an_empty_state_rather_than_an_empty_card',
    ),

    # ---- the page list ----------------------------------------------------------------------
    Mutation(
        name='3. a page card goes back to the host button',
        path=PAGES,
        old='class="ss-btn ss-btn--secondary ss-btn--sm">',
        new='class="btn btn-outline-primary btn-sm">',
        test_file=DS_TEST,
        filter='test_no_host_component_class_survives_anywhere_in_the_shell',
    ),

    # ---- the section editor -----------------------------------------------------------------
    Mutation(
        name='4. a navigation rail goes back to the host nav-pills',
        path=CUSTOMIZE,
        old='<ul class="ss-navlist" aria-label="{{ __(\'Jump To Settings\') }}">',
        new='<ul class="nav nav-pills flex-column" aria-label="{{ __(\'Jump To Settings\') }}">',
        test_file=DS_TEST,
        filter='test_no_host_component_class_survives_anywhere_in_the_shell',
    ),
    Mutation(
        name='5. the header Save comes back, so the form has two',
        path=CUSTOMIZE,
        old='''                    <div class="ss-card__body">
                        <div class="ss-stack">''',
        new='''                    <button type="submit" class="ss-btn ss-btn--primary ss-btn--sm">{{ __('Save') }}</button>
                    <div class="ss-card__body">
                        <div class="ss-stack">''',
        test_file=FEAT_TEST,
        filter='test_the_section_editor_offers_exactly_one_save_control',
    ),
    Mutation(
        name='6. a repeater delete control loses its accessible name again',
        path=CUSTOMIZE,
        old='''                                                    <span class="ss-visually-hidden">{{ __('Remove this item') }}</span>
                                                </button>
                                            </div>
                                        </div>
                                        <hr>''',
        new='''                                                </button>
                                            </div>
                                        </div>
                                        <hr>''',
        test_file=DS_TEST,
        filter='test_every_icon_only_control_in_the_shell_carries_an_accessible_name',
    ),

    # ---- the version panel ------------------------------------------------------------------
    Mutation(
        name='7. the Restore control goes back to the 3.45:1 host outline button',
        path=PANEL,
        old='<button type="submit" class="ss-btn ss-btn--danger-quiet ss-btn--sm"',
        new='<button type="submit" class="btn btn-sm btn-outline-danger"',
        test_file=DS_TEST,
        filter='test_the_restore_control_is_converted_and_it_was_a_measured_failure',
    ),

    # ---- the order screen -------------------------------------------------------------------
    Mutation(
        name='8. the sort list goes back to the host list-group',
        path=ORDER,
        old='<ul class="ss-sort-list sortable" role="list"',
        new='<ul class="list-unstyled list-group sortable" role="list"',
        test_file=DS_TEST,
        filter='test_the_order_screen_uses_the_design_system_sort_list_and_keeps_its_hooks',
    ),

    # ---- the stylesheet ---------------------------------------------------------------------
    Mutation(
        name='9. a literal colour is smuggled into the editor stylesheet',
        path=SHEET,
        old='.ss-navlist__link[aria-current="page"] {\n    background: var(--ss-brand-subtle);',
        new='.ss-navlist__link[aria-current="page"] {\n    background: #eef4ff;',
        test_file=DS_TEST,
        filter='test_premise_the_editor_stylesheet_exists_and_is_additive_over_the_design_system',
    ),
    Mutation(
        name='10. an inline style attribute comes back to the section editor',
        path=CUSTOMIZE,
        old='<div class="icon-preview ss-icon-preview">',
        new='<div class="icon-preview ss-icon-preview" style="font-size: 24px;">',
        test_file=DS_TEST,
        filter='test_no_shell_view_carries_an_inline_style_attribute',
    ),

    Mutation(
        name='13. an upload trigger becomes a span again, which activates nothing',
        path=CUSTOMIZE,
        old='<label class="ss-filepick__trigger" for="{{ $imageKey }}">',
        new='<span class="ss-filepick__trigger" for="{{ $imageKey }}">',
        test_file=DS_TEST,
        filter='test_every_file_upload_trigger_is_a_label_and_not_a_span',
    ),

    # ---- the reverse census, and the allowlist that makes the forward one honest -------------
    Mutation(
        name='11. a script selector is left pointing at the host wrapper it used to find',
        path=SCRIPT,
        old="var iconInput = currentButton.closest('.ss-input-group').find('.icon-input');",
        new="var iconInput = currentButton.closest('.input-group').find('.icon-input');",
        test_file=DS_TEST,
        filter='test_every_class_the_shell_scripts_select_on_exists_in_the_shell',
    ),
    Mutation(
        name='12. a dead class is parked on the hook allowlist instead of being removed',
        path=DS_TEST,
        old="        'sortable',\n        'summernote-simple', 'select2', 'file',",
        new="        'sortable', 'date-input',\n        'summernote-simple', 'select2', 'file',",
        test_file=DS_TEST,
        filter='test_premise_every_behaviour_hook_is_really_read_by_a_script',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
