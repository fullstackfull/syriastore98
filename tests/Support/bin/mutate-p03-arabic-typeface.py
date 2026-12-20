#!/usr/bin/env python3
"""
MUTATION PROOF for the `P03` STOREFRONT ARABIC TYPEFACE change, 2026-12-16.

WHAT THE CHANGE DOES. Three storefront themes declared a Latin-only body family and nothing else,
so every Arabic glyph on every storefront page fell through the whole stack to the device's
generic `sans-serif`. Measured in Chromium over 32 page loads with CDP's
`CSS.getPlatformFontsForNode` -- the renderer's own report, which is the only instrument that can
tell a declared face from a fallback one:

    before   ARABIC  168 glyphs in a declared family,  3,048 UNDECLARED
             LATIN 15,730 glyphs in a declared family, 17,703 UNDECLARED
    after    0 undeclared glyphs of either script, on all 32 rows

The repair appends the self-hosted `IBM Plex Sans Arabic` after each theme's own Latin family, in
the FIVE places a comment-stripped census found a storefront font declaration, and removes a Google
Fonts link from the three layouts whose own rules never name the family it fetched.

WHY EVERY MUTATION HERE IS A SOURCE REVERT AND NONE IS A BROWSER CLAIM. No unit test can see which
family rasterised a glyph; only the CDP harness can, and it needs a server and a seeded fixture.
So this battery proves the SOURCE ratchet is load-bearing, and the rendered claim is reproduced
separately with:

    SS_SF_BASE=http://127.0.0.1:<port> node docs/development/phase-3/tools/verify-storefront-typeface.cjs

THE ORDER MUTATION IS THE ONE WORTH READING. Putting the Arabic family FIRST still leaves every
assertion about its PRESENCE green -- the family is named, the face is self-hosted, the editors
declare it -- and it silently re-sets all three themes' Latin in one family, erasing the difference
between three themes a merchant chooses between. Only `test_the_theme_latin_family_is_declared_
before_the_arabic_one` can see it, which is why that case exists separately from the presence one.

THE EDITOR CASE HAS NOW FAILED THIS BATTERY TWICE, EACH TIME DIFFERENTLY, AND THE SECOND TIME WAS
ONLY VISIBLE BECAUSE OF THE BASELINE ADDED BELOW. Run 2 reported all 13 CAUGHT while the case was
RED ON CORRECT SOURCE (a `{...}`-delimited pattern holding a bare `}` -- see `baseline()`); with the
pattern fixed, run 3 showed mutation 10 SURVIVING. Renaming the **400-weight** `@font-face` to a
family nothing hosts left the 700-weight one naming the real family, so a presence check still
passed -- the shopper's Arabic BODY text would fall back while headings rendered correctly. The case
now COUNTS: every `@font-face` the editor declares must name the family, and both weights must point
at a self-hosted subset. Three runs, three different readings of the same twelve mutations, and only
the third means anything.

THE EDITOR PAIR FOUND A REAL HOLE ON ITS FIRST RUN, which is the whole point of running it. The
test asserted only that the view CONTAINS the family somewhere, and the family legitimately appears
twice in that view -- once in the `@font-face` descriptor and once in the editor's body rule.
Removing it from the BODY rule therefore left the string in the file, the case green, and the
shopper's Arabic falling back exactly as before. Both mutations SURVIVED. The test now asserts each
role where it has to be, with a pattern rather than a substring, and both are caught. A substring
assertion over a whole file cannot tell two roles of one string apart.

THE GOOGLE-LINK PAIR IS MUTATED IN BOTH DIRECTIONS, for the reason the repair is asymmetric:
greentic genuinely renders in Poppins and the other three layouts fetched a family no rule of
theirs names. Deleting ALL FOUR links would pass the removal case on its own, so the "greentic
keeps its link" case is mutated too.

Run from the repository root:
    python3 tests/Support/bin/mutate-p03-arabic-typeface.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

TEST = 'tests/Unit/Ui/StorefrontArabicTypefaceTest.php'

PRESENCE = 'test_every_theme_font_declaration_names_the_self_hosted_arabic_family'
ORDER = 'test_the_theme_latin_family_is_declared_before_the_arabic_one'
HOSTED = 'test_the_named_family_is_one_the_design_system_really_self_hosts'
DELIVERY = 'test_every_storefront_layout_links_the_stylesheet_that_delivers_the_faces'
NO_GOOGLE = 'test_the_three_layouts_that_named_no_google_family_no_longer_fetch_one'
GREENTIC = 'test_greentic_keeps_the_one_google_link_that_is_load_bearing'
EDITORS = 'test_the_rich_text_editors_carry_the_face_and_not_only_its_name'
CENSUS = 'test_the_census_finds_no_font_declaration_site_outside_this_map'

STY_JS = 'themes/stylique/assets/js/custom.js'
TZ_CSS = 'themes/techzonix/assets/css/main-style.css'
GR_CSS = 'themes/greentic/assets/css/main-style.css'
TZ_LAYOUT = 'themes/techzonix/views/front_end/layouts/app.blade.php'
GR_LAYOUT = 'themes/greentic/views/front_end/layouts/app.blade.php'
STY_LAYOUT = 'themes/stylique/views/front_end/layouts/app.blade.php'
PARTIAL = 'resources/views/front_end/partials/appearance.blade.php'
TICKET = 'resources/views/front_end/pages/add_tickets.blade.php'

GOOGLE_LINK = ('<link\n    href="https://fonts.googleapis.com/css2?family=Poppins:ital,wght@0,100;'
               '0,200;0,300;0,400;0,500;0,600;0,700;0,800;0,900;1,100;1,200;1,300;1,400;1,500;'
               '1,600;1,700;1,800;1,900&display=swap"\n    rel="stylesheet">')

MUTATIONS = [
    # ---------------------------------------------------------------------------------------------
    # 1-4. THE ARABIC FAMILY REMOVED, one declaration site at a time. This is the exact state the
    #      storefront shipped in through four milestones, per theme.
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name="stylique's Tailwind `sans` back to Roboto alone (its real pre-change state: "
             "1,047 undeclared Arabic glyphs and 9,477 undeclared Latin)",
        path=STY_JS,
        old="""        sans: [
          'Roboto',
          'IBM Plex Sans Arabic',""",
        new="""        sans: [
          'Roboto',""",
        test_file=TEST, filter=PRESENCE,
    ),
    Mutation(
        name="techzonix's body family back to Inter alone (703 undeclared Arabic glyphs)",
        path=TZ_CSS,
        old="    font-family: 'Inter', 'IBM Plex Sans Arabic',",
        new="    font-family: 'Inter', 'Noto Sans Arabic MISSING-COMPANION',",
        test_file=TEST, filter=PRESENCE,
    ),
    Mutation(
        name="greentic's body family back to Poppins alone (381 undeclared Arabic glyphs)",
        path=GR_CSS,
        old='  font-family: "Poppins", "IBM Plex Sans Arabic",',
        new='  font-family: "Poppins", "Noto Sans Arabic MISSING-COMPANION",',
        test_file=TEST, filter=PRESENCE,
    ),
    Mutation(
        name="techzonix's inline `font-inter` utility back to Latin only -- the declaration the "
             "census found and reading would not have",
        path=TZ_LAYOUT,
        old="                        inter: ['Inter', 'IBM Plex Sans Arabic',",
        new="                        inter: ['Inter', 'Noto Sans Arabic MISSING-COMPANION',",
        test_file=TEST, filter=PRESENCE,
    ),

    # ---------------------------------------------------------------------------------------------
    # 5. THE ORDER INVERTED. Every presence assertion stays green; the themes lose their Latin
    #    identity. Only the order case can see it, which is the reason it is a separate case.
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name="greentic declares the Arabic family BEFORE Poppins -- present, self-hosted, and it "
             "silently re-sets the theme's Latin in the shared family",
        path=GR_CSS,
        old='  font-family: "Poppins", "IBM Plex Sans Arabic", "Noto Sans Arabic", Cairo,',
        new='  font-family: "IBM Plex Sans Arabic", "Poppins", "Noto Sans Arabic", Cairo,',
        test_file=TEST, filter=ORDER,
    ),

    # ---------------------------------------------------------------------------------------------
    # 6. NAMING A FAMILY IS NOT DELIVERING ONE. The whole defect was a family that resolved to
    #    nothing, so a face pointed at a file that is not on disk must not read as a pass.
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='the design system points its 400 Arabic face at a file that is not on disk',
        path='public/css/store-syria-ds.css',
        old='url("../fonts/store-syria/ibm-plex-sans-arabic-arabic-400.woff2")',
        new='url("../fonts/store-syria/ibm-plex-sans-arabic-arabic-400-GONE.woff2")',
        test_file=TEST, filter=HOSTED,
    ),

    # ---------------------------------------------------------------------------------------------
    # 7. THE DELIVERY PREMISE. The stacks above would still read perfectly with the stylesheet
    #    that carries the faces gone from the page -- the same invisible failure, one layer out.
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='the appearance partial stops linking store-syria-ds.css, so no face reaches any page',
        path=PARTIAL,
        old="<link rel=\"stylesheet\" href=\"{{ asset('css/store-syria-ds.css') }}\">",
        new="<link rel=\"stylesheet\" href=\"{{ asset('css/storefront-appearance.css') }}\">",
        test_file=TEST, filter=DELIVERY,
    ),
    Mutation(
        name='stylique stops including the appearance partial',
        path=STY_LAYOUT,
        old="@include('front_end.partials.appearance')",
        new="{{-- include removed --}}",
        test_file=TEST, filter=DELIVERY,
    ),

    # ---------------------------------------------------------------------------------------------
    # 8-9. THE GOOGLE LINK, BOTH DIRECTIONS. One case cannot hold an asymmetric repair: deleting
    #      all four links passes the removal case, and restoring a dead one passes the keep case.
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='stylique fetches the dead Poppins link again (a family no rule of its own names)',
        path=STY_LAYOUT,
        old='  <link rel="stylesheet" href="{{ asset(\'themes/\' . $currentTheme . \'/assets/css/all.min.css\') }}">',
        new='  ' + GOOGLE_LINK + '\n  <link rel="stylesheet" href="{{ asset(\'themes/\' . $currentTheme . \'/assets/css/all.min.css\') }}">',
        test_file=TEST, filter=NO_GOOGLE,
    ),
    Mutation(
        name="greentic's link is tidied away too -- the over-removal that drops the ONE delivered "
             "Latin face in the three themes and changes a theme's identity",
        path=GR_LAYOUT,
        old=GOOGLE_LINK,
        new='{{-- link removed --}}',
        test_file=TEST, filter=GREENTIC,
    ),

    # ---------------------------------------------------------------------------------------------
    # 10-11. THE EDITOR IFRAME, where naming the family is exactly the no-op the change removes.
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='the ticket editor names the family but declares no face inside its iframe -- the '
             'family then resolves to nothing and the shopper\'s Arabic falls back as before',
        path=TICKET,
        old="content_style: '@font-face{font-family:\"IBM Plex Sans Arabic\";font-style:normal;'",
        new="content_style: '@font-face{font-family:\"Nothing Hosted Here\";font-style:normal;'",
        test_file=TEST, filter=EDITORS,
    ),
    Mutation(
        name='the ticket editor body font loses the family and keeps the faces',
        path=TICKET,
        old="+ 'body { font-family: \"Inter\", \"IBM Plex Sans Arabic\",",
        new="+ 'body { font-family: \"Inter\",",
        test_file=TEST, filter=EDITORS,
    ),

    # ---------------------------------------------------------------------------------------------
    # 12. THE SAFE SET ITSELF. A new font declaration anywhere in the storefront must be reported,
    #     because the hole it opens is exactly the one this change closed and it is invisible.
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='a sixth font declaration appears in a shared storefront view, Latin only',
        path='resources/views/front_end/partials/appearance.blade.php',
        old='<link rel="stylesheet" href="{{ asset(\'css/store-syria-ds.css\') }}">',
        new='<style>.promo { font-family: "Poppins", sans-serif; }</style>\n'
            '<link rel="stylesheet" href="{{ asset(\'css/store-syria-ds.css\') }}">',
        test_file=TEST, filter=CENSUS,
    ),
]

def baseline() -> int:
    """
    RUN THE WHOLE TEST ON UNMUTATED SOURCE FIRST, AND REFUSE TO MUTATE IF IT IS NOT GREEN.

    THIS EXISTS BECAUSE ITS ABSENCE PRODUCED A PERFECT SCORE OVER A BROKEN ASSERTION. The first
    strengthening of the editor case wrote its body-rule pattern as `{body \\{ font-family:[^}]*...}`
    -- a `{…}`-delimited pattern holding a BARE `}` in a character class. PHP's bracket delimiters
    count brace nesting and know nothing of character classes, so the pattern ended at that `}`,
    `preg_match()` raised *Unknown modifier ']'* and returned **false**, and
    `assertMatchesRegularExpression` read that as "no match". The case was RED ON CORRECT SOURCE,
    and this battery reported all 13 mutations CAUGHT -- correctly, by its own rule, because a
    permanently-failing test is also failing while mutated. The red was found by the required
    `tests/Unit/Ui` slice afterwards, not here.

    `mutate.py`'s shared `run()` takes NO clean-source baseline; it applies a mutation, runs the
    filtered case and reads red as CAUGHT. So "all caught" from that runner alone is consistent
    with a test that can never pass, and EVERY battery in this repository inherits that gap. Fixing
    the shared runner would redden any battery whose subject is currently red for an unrelated
    reason, which is a cross-lane change this lane cannot verify; the gap is reported rather than
    patched here, and this script closes it for its own subject.
    """
    import subprocess

    print('BASELINE: the whole test on unmutated source (a battery cannot read red as CAUGHT '
          'unless green is established first)')
    result = subprocess.run(
        ['php', 'artisan', 'test', TEST],
        capture_output=True, text=True, errors='replace', timeout=900,
    )
    if result.returncode != 0:
        print(result.stdout[-4000:])
        print('BASELINE FAILED -- the test is not green on correct source, so NOTHING below would '
              'mean anything: every mutation would read as CAUGHT. No mutation applied.')
        return 2

    for line in result.stdout.splitlines():
        if line.strip().startswith(('Tests:', 'OK')):
            print(f'  baseline {line.strip()}')
    print('  baseline GREEN -- a red run below is now attributable to the mutation.\n')

    return 0


if __name__ == '__main__':
    code = baseline()
    sys.exit(code if code else run(MUTATIONS))
