#!/usr/bin/env python3
"""
MUTATION PROOF for `MKT-010` (b) — the brand RGB triplet two storefront themes never declared.

THE FIX IS ONE LINE PER THEME, which is the smallest change this project can make and therefore the
easiest to get wrong in a way nothing notices. The whole point of the defect was that it was
SILENT: `rgba(var(--undeclared), .1)` is invalid at computed-value time, so the declaration is
discarded with no error and no console warning. A test over that is worth exactly as much as its
ability to fail, so each half is reverted separately.

  1-2. EACH THEME'S DECLARATION, REMOVED ON ITS OWN. A fix applied to one of a duplicated pair is
       live in one direction only -- the shape CLAUDE.md records for the four copies of the
       storefront layout, and the shape that left greentic and techzonix behind when stylique was
       fixed, because the ratchet covered stylique alone.

  3-4. EACH THEME'S VALUE, CHANGED TO THE WRONG COLOUR. A ring in a colour the theme does not use
       is a DIFFERENT defect from no ring, and the test must separate them. greentic's mutation is
       the real trap rather than an invented one: 76, 175, 80 is `#4CAF50`, the PRE-deepening green
       its own `--primary-light` still holds, so this is the value a plausible-looking derivation
       from the wrong token produces.

  5.   THE CONSUMER DISAPPEARS. With no `var(--primary-color-rgb)` left in the sheet the per-theme
       case must stand down rather than demand a dead declaration -- so this one is a DECLARED
       SURVIVOR, and declaring it is the point: it records that the standing-down branch is
       deliberate and makes it fail if that branch is ever removed.

  6.   THE EXCEPTION LIST ROTS. `--primary-dark` is listed for techzonix as needing a design
       decision; declaring it must make the exception fail, because an exception for something now
       declared silently widens the test for the next property that arrives under that name.

  7.   THE COMMENT STRIPPER IS LOAD-BEARING. stylique's sheet EXPLAINS this very token in a comment
       that quotes `--primary-color-rgb`. Writing the declaration only inside a comment must NOT
       satisfy the test -- the census-reads-comments trap, aimed at the one file in this repository
       whose comments most look like the data.

Run: `python3 tests/Support/bin/mutate-mkt010b-brand-rgb-token.py` from the repository root,
or `--check` for the anchors and filters alone.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

TEST = 'tests/Unit/Ui/StorefrontBrandTokenIsDeclaredInEveryThemeTest.php'

GREENTIC = 'themes/greentic/assets/css/main-style.css'
TECHZONIX = 'themes/techzonix/assets/css/main-style.css'
STYLIQUE = 'themes/stylique/assets/css/main-style.css'

DECLARED = 'test_every_theme_declares_the_brand_rgb_triplet_it_consumes'
GENERAL = 'test_no_theme_uses_an_undeclared_custom_property_except_the_declared_exceptions'
EXCEPTIONS = 'test_every_declared_exception_is_still_a_real_undeclared_use'

MUTATIONS = [
    # ---- 1-2. each declaration, removed alone ---------------------------------------------------
    Mutation(
        name="1. greentic's declaration is removed (the focus ring stops painting there)",
        path=GREENTIC,
        old='  --primary-color-rgb: 57, 132, 60;\n',
        new='',
        test_file=TEST,
        filter=DECLARED,
    ),
    Mutation(
        name="2. techzonix's declaration is removed (one of a pair fixed is not a fix)",
        path=TECHZONIX,
        old='    --primary-color-rgb: 153, 82, 224;\n',
        new='',
        test_file=TEST,
        filter=DECLARED,
    ),

    # ---- 3-4. each value, wrong ------------------------------------------------------------------
    Mutation(
        name='3. greentic takes the PRE-deepening green from --primary-light (the measured trap)',
        path=GREENTIC,
        old='  --primary-color-rgb: 57, 132, 60;',
        new='  --primary-color-rgb: 76, 175, 80;',
        test_file=TEST,
        filter=DECLARED,
    ),
    Mutation(
        name="4. techzonix takes a violet that is not its own brand",
        path=TECHZONIX,
        old='    --primary-color-rgb: 153, 82, 224;',
        new='    --primary-color-rgb: 139, 92, 246;',
        test_file=TEST,
        filter=DECLARED,
    ),

    # ---- 5. the consumer disappears (DELIBERATELY EQUIVALENT) -----------------------------------
    # THE ANCHOR SPANS BOTH CONSUMERS IN ONE BLOCK, and it has to. `mutate.py` requires an anchor
    # to occur EXACTLY ONCE, and stylique's two `box-shadow` lines are byte-identical -- so a
    # one-line anchor is `x2` and proves nothing, while the shortest anchor that IS unique
    # (`rgba(var(--primary-color-rgb), .1)`, with the bare `.1`) occurs only inside the sheet's own
    # COMMENT about this token. Mutating a comment would have read as SURVIVED for the wrong reason,
    # which is the census-reads-comments trap arriving in a mutation written to test for it.
    Mutation(
        name='5. stylique stops consuming the token (the stand-down branch) (DECLARED SURVIVOR)',
        path=STYLIQUE,
        old=""".select2-container--default .select2-search--dropdown .select2-search__field:focus {
  outline: none !important;
  border-color: var(--primary-color) !important;
  box-shadow: 0 0 0 2px rgba(var(--primary-color-rgb), 0.1) !important;
}

/* Match form-input focus state */
.select2-container--default.select2-container--focus .select2-selection--single {
  border-color: var(--primary-color) !important;
  box-shadow: 0 0 0 2px rgba(var(--primary-color-rgb), 0.1) !important;
}""",
        new=""".select2-container--default .select2-search--dropdown .select2-search__field:focus {
  outline: none !important;
  border-color: var(--primary-color) !important;
  box-shadow: 0 0 0 2px rgba(248, 121, 108, 0.1) !important;
}

/* Match form-input focus state */
.select2-container--default.select2-container--focus .select2-selection--single {
  border-color: var(--primary-color) !important;
  box-shadow: 0 0 0 2px rgba(248, 121, 108, 0.1) !important;
}""",
        test_file=TEST,
        filter=DECLARED,
        expected='survives',
    ),

    # ---- 6. the exception list rots --------------------------------------------------------------
    Mutation(
        name='6. techzonix declares --primary-dark, so its exception is now a stale excuse',
        path=TECHZONIX,
        old='    --primary-color: #9952e0;',
        new='    --primary-color: #9952e0;\n    --primary-dark: #7a3fb8;',
        test_file=TEST,
        filter=EXCEPTIONS,
    ),

    # ---- 7. the comment stripper -----------------------------------------------------------------
    Mutation(
        name='7. greentic declares the token ONLY INSIDE A COMMENT (census-reads-comments)',
        path=GREENTIC,
        old='  --primary-color-rgb: 57, 132, 60;',
        new='  /* --primary-color-rgb: 57, 132, 60; */',
        test_file=TEST,
        filter=DECLARED,
    ),
]

if __name__ == '__main__':
    # `main`, not `run`: it accepts `--check`, which asks whether every anchor and filter is still
    # live without running anything.
    sys.exit(main(MUTATIONS))
