#!/usr/bin/env python3
"""
MUTATION PROOF for the `P03-A-03` product-detail tab-strip ink repair (2026-12-01).

THE REPAIR IS ONE `var()` INDIRECTION IN EACH OF THREE THEME STYLESHEETS, which is the shape this
project gets wrong most often: a fix applied to some of a duplicated set is live in some
appearances only. CLAUDE.md records it for the four copies of `front_end/layouts/app.blade.php`,
and this very defect is another instance -- `.collection-sec ul li .tab-btn.active` was repaired in
M2-E and `.tab-button.active`, ten lines below it in the same file, was not. So each theme is
reverted SEPARATELY, and each revert must be caught by its own data set rather than by the suite.

WHY THE PREMISES ARE MUTATED TOO. The repair is not a colour; it is a pointer at a token. Three
things have to hold for it to paint anything, and each is mutated:

  * the ink token's DARK arm exists, in both `[data-ss-theme="dark"]` and the `auto` media arm --
    remove the explicit arm and a shopper who chose dark gets the LIGHT ink on a dark card;
  * the ink token's value still clears AA -- a palette edit that leaves the pointer intact is the
    way this comes back, which is why the test computes the WCAG ratio instead of matching the
    token's name;
  * the markup still carries `tab-button` and `active`, because a rule that matches nothing passes
    every source assertion while painting nothing.

ONE MUTATION IS A DECLARED SURVIVOR AND IT IS THE INTERESTING ONE. Dropping `!important` from the
repaired declaration CANNOT be caught by a source test: the competing declaration is
`text-gray-500`, a Tailwind utility that the runtime JIT CDN injects into the document AFTER this
stylesheet, so at equal single-class specificity it wins on SOURCE ORDER -- and source order is a
property of the rendered document, not of the file. The browser is the only instrument that can
see it. Recorded here, with the command that measures it, rather than pretended to be covered.

WHAT IS NOT MUTATED, BECAUSE IT CANNOT BE FROM A UNIT TEST: the browser measurement itself. Driven
2026-12-01 against a real Chromium on a real dev server, axe-core 4.10.2, `APP_DEBUG=false`,
96 page loads over 2 stores x 2 locales x 4 appearance states:

    before   color-contrast  techzonix /product/{slug}  #9952e0 on #262b33  3.14:1   4 nodes
             color-contrast  greentic  /product/{slug}  #39843c on #262b33  3.07:1   4 nodes
    after    no violations of the rules axe can automate

Reproduce with:
    SS_P3_PORT=<yours> SS_P3_STORES="p3fixt-homs-tech,p3fixt-latakia-green" \
      node docs/development/phase-3/tools/verify-a11y-matrix.cjs --detail

Run from the repository root:  python3 tests/Support/bin/mutate-p03-a03-product-tab-strip-ink.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

TEST = 'tests/Unit/Ui/StorefrontProductTabStripInkTest.php'
VIEW = 'resources/views/front_end/theme_common_table.blade.php'

CSS = {
    'stylique': 'themes/stylique/assets/css/main-style.css',
    'greentic': 'themes/greentic/assets/css/main-style.css',
    'techzonix': 'themes/techzonix/assets/css/main-style.css',
}

AA = 'test_the_active_product_tab_clears_aa_in_both_appearances'
ARMS = 'test_each_theme_declares_the_ink_token_in_both_dark_arms'
MARKUP = 'test_the_product_tab_strip_markup_still_carries_tab_button_and_active'

# The repaired INK declaration, per theme. techzonix indents with four spaces; the other two with
# two. ANCHORED ON THE `color` LINE ALONE SINCE 2026-12-02: it used to include the
# `border-color: var(--primary-color);` line below it, and the 1.4.11 border repair moved that line
# to the ink token -- which would have made every mutation below fail to APPLY rather than fail to
# be caught, and `mutate.py` reports an unapplied mutation as an error rather than a survivor.
# Recorded because a mutation battery whose anchors have gone stale is indistinguishable from one
# that is passing.
REPAIRED = {
    'stylique': '  color: var(--brand-ink-on-surface, var(--primary-color)) !important;',
    'greentic': '  color: var(--brand-ink-on-surface, var(--primary-color)) !important;',
    'techzonix': '    color: var(--brand-ink-on-surface, var(--primary-color)) !important;',
}

MUTATIONS = []

# ---- each theme reverted on its own ------------------------------------------------------------
# The measured BEFORE ratio is in each name, so a run's output records what the revert restores.
for theme, before in (
    ('stylique', '2.64:1 light'),
    ('greentic', '3.07:1 dark'),
    ('techzonix', '3.14:1 dark'),
):
    indent = '    ' if theme == 'techzonix' else '  '
    MUTATIONS.append(Mutation(
        name=f'{theme} tab strip back to the raw brand colour ({before})',
        path=CSS[theme],
        old=REPAIRED[theme],
        new=f'{indent}color: var(--primary-color) !important;',
        test_file=TEST,
        filter=AA,
    ))

# ---- THE 2px BORDER, 2026-12-02: the SECOND declaration on the same element -------------------
# The 1.4.11 repair is the same indirection on `border-color`, and each theme is reverted on its own
# for the same reason the ink reverts are separate. TWO OF THE THREE ARE HARDENING RATHER THAN
# DEFECT FIXES -- techzonix measured 3.14:1 and greentic 3.08:1 on the dark card, both above the 3:1
# non-text floor -- so their reverts are caught by the SAME-TOKEN case rather than by the
# arithmetic, and that asymmetry is declared per mutation rather than left for a reader to notice.
BORDER = 'test_the_active_product_tab_border_clears_the_non_text_floor'
SAME_TOKEN = 'test_the_border_and_the_ink_read_the_same_token'

for theme, was, caught_by, why in (
    ('stylique',  '2.64:1 light -- THE ONLY ARM THAT FAILED', BORDER,
     'below the 3:1 floor, so the arithmetic catches it'),
    ('techzonix', '3.14:1 dark -- passed by 0.14', SAME_TOKEN,
     'ABOVE the floor, so only the same-token case can catch it'),
    ('greentic',  '3.08:1 dark -- passed by 0.08', SAME_TOKEN,
     'ABOVE the floor, so only the same-token case can catch it'),
):
    indent = '    ' if theme == 'techzonix' else '  '
    MUTATIONS.append(Mutation(
        name=f'{theme} tab border back to the raw brand colour ({was}) -- {why}',
        path=CSS[theme],
        old=f'{indent}border-color: var(--brand-ink-on-surface, var(--primary-color));',
        new=f'{indent}border-color: var(--primary-color);',
        test_file=TEST,
        filter=caught_by,
    ))

# AND THE ARITHMETIC CASE MUST BE THE THING CATCHING stylique, not the same-token case. Reverting
# stylique's border and running ONLY the same-token filter would also redden, so that pairing proves
# nothing about the 3:1 floor. This mutation keeps the border pointing at a token and gives it a
# value that fails 1.4.11, which ONLY the arithmetic can see.
MUTATIONS.append(Mutation(
    name='stylique border reads a token that resolves to the RAW brand colour '
         '(same-token case still passes; only the 3:1 arithmetic catches it)',
    path=CSS['stylique'],
    old='  --brand-ink-on-surface: hsl(6 91% 45%);',
    new='  --brand-ink-on-surface: hsl(6 72% 70%);',
    test_file=TEST,
    filter=BORDER,
))

# ---- the token the repair points at ------------------------------------------------------------
# A palette edit that leaves the pointer intact is how this defect returns. The test computes the
# ratio, so a value that no longer clears AA is caught even though the selector is untouched.
MUTATIONS.append(Mutation(
    # The EXPLICIT arm, four-space indent. The `auto` media copy is indented eight and is
    # deliberately not the anchor: mutating only `auto` would leave the value the AA case reads
    # untouched and report a false survivor. The two arms agreeing is `ARMS`'s job, not this one's.
    name='techzonix dark ink reverted to the LIGHT value (5.59:1 -> 2.68:1 on the dark card)',
    path=CSS['techzonix'],
    old='    --brand-ink-on-surface: hsl(270 70% 74%);\n    --page-color: hsl(280 16% 13%);',
    new='    --brand-ink-on-surface: hsl(270 70% 56%);\n    --page-color: hsl(280 16% 13%);',
    test_file=TEST,
    filter=AA,
))
MUTATIONS.append(Mutation(
    name='stylique light ink reverted to the DARK value (4.98:1 -> 2.69:1 on white)',
    path=CSS['stylique'],
    old='  --brand-ink-on-surface: hsl(6 91% 45%);',
    new='  --brand-ink-on-surface: hsl(6 91% 69%);',
    test_file=TEST,
    filter=AA,
))

# ---- the dark arms, which are what make `dark` and `auto` agree --------------------------------
MUTATIONS.append(Mutation(
    name='greentic drops the ink token from the explicit [data-ss-theme="dark"] arm',
    path=CSS['greentic'],
    old='[data-ss-theme="dark"] {\n'
        '  /* The green LIGHTENED for text on a dark surface: 5.89 / 5.07 / 5.61 / 5.91. */\n'
        '  --brand-ink-on-surface: hsl(122 39% 49%);',
    new='[data-ss-theme="dark"] {\n'
        '  /* The green LIGHTENED for text on a dark surface: 5.89 / 5.07 / 5.61 / 5.91. */\n'
        '  --removed-by-mutation: hsl(122 39% 49%);',
    test_file=TEST,
    filter=ARMS,
))

# ---- the markup premise, so the measurement cannot be about a rule that paints nothing ---------
MUTATIONS.append(Mutation(
    name='the view stops marking any tab `active`',
    path=VIEW,
    old='transition-all duration-300 active min-w-fit outline-none',
    new='transition-all duration-300 min-w-fit outline-none',
    test_file=TEST,
    filter=MARKUP,
))

# ---- DECLARED SURVIVOR: only a browser can see source order ------------------------------------
MUTATIONS.append(Mutation(
    name='techzonix drops `!important`, which loses to the runtime JIT utility on SOURCE ORDER '
         '(a source test cannot see this -- see the module docstring)',
    path=CSS['techzonix'],
    old='    color: var(--brand-ink-on-surface, var(--primary-color)) !important;',
    new='    color: var(--brand-ink-on-surface, var(--primary-color));',
    test_file=TEST,
    filter=AA,
    expected='survives',
))

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
