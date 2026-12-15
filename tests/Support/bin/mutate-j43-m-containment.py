#!/usr/bin/env python3
"""
`J43` disposition `M` -- the mutation group for the two fixes of 2026-11-30.

Each mutation is the smallest edit that undoes ONE behaviour this change added, and each is named for
the sentence it is evidence for. This project's rule is "revert the fix and confirm the test fails
again", so every row here is a revert of something this change added, never an invented defect.

THE MARKETING CARD COMPOSER (`App\\View\\Composers\\MarketingCardStoreText`)

  1. THE ESCAPE REVERTED        -- `e($industry)` back to `$industry`. The composer still runs and
     still replaces the key, so a test that asserted only "the composer fired" would pass this. The
     DOM oracle is what has to notice.
  2. THE REGISTRATION DEFEATED  -- `VIEWS` names a theme that does not exist, so the composer is
     registered for a view nothing renders. This is the shape of the defect as FOUND (no composer at
     all) and it is the mutation for "the fix is wired to the view the controller really renders":
     the controller builds the name as `'marketing::card.' . $card_theme['theme'] . '.index'`, so a
     fix keyed on the wrong theme name is invisible.
  3. THE COSTLY DIRECTION       -- `e(e($industry))`. Over-escaping is how this fix could do real
     damage: every merchant's card page would show `&amp;` for an ampersand, and NO assertion about
     payloads would notice. It is caught by the control case, which is the only reason that case
     exists.

THE BARCODE BUILDER (`App\\Support\\Html\\SanitisedBarcode`)

  4. THE WHOLE FIX, REVERTED    -- `getBarcodeHTML()` hands the package the colour it was given. The
     subclass is still bound, so "the container returns our class" is satisfied; the markup is not.
  5. THE FALLBACK DROPPED       -- a value that is not a colour is passed through instead of being
     replaced by the default. `RichText::cssColor()` is still CALLED, which is the state a reader
     skimming the diff would call fixed.
  6. THE BINDING REMOVED        -- `AppServiceProvider` binds the package's own `DNS1D` again. This
     is the defect as found, and it is the mutation that proves the container route is what carries
     the fix: nothing in the vendored view or the vendored DataTable changed.
  7. THE COSTLY DIRECTION       -- every colour is replaced by the default, so the six colours the
     settings screen offers stop painting. A barcode that is always black still refuses the payload,
     so the hostile cases cannot see this; the control case can.

THE CENSUS BINDING

  8. THE RE-DISPOSITION REVERTED -- the ProductBarCode entry goes back to `M` in
     `UnescapedOutputCensusTest::INVENTORY`. The containment test's premise case reads that
     inventory through reflection, so this proves the two files are really bound together and that
     a future re-disposition cannot happen without the containment document being re-read.

THE TWO ADDED ON RE-VERIFICATION (2026-11-30), BOTH AIMED AT THE MERCHANT-PROSE CASES

  9. THE COMPOSER STRIPS INSTEAD OF ESCAPING -- `strip_tags($industry)`. This is the OTHER way to
     make the hostile case pass, and it is the one this product has already been bitten by: the
     `xss` middleware's strip corrupts merchant text (`XssStripMutatesMerchantProseTest`), and
     `strip_tags` on `5 < 10 & "best" prices` DELETES the rest of the sentence. Every hostile
     assertion in this file passes with it. Only the DOM-text case can see it.
 10. THE COLOUR RULE NARROWED TO THE SIX NAMES THE SCREEN OFFERS -- an allowlist instead of
     `RichText::cssColor()`. Every payload is still refused, so no hostile case moves; a merchant
     whose stored colour is a hex or an `rgb()` triple silently gets a black barcode.

THE ONE ADDED ON SELF-REVIEW (2026-12-01), AND IT IS A REVERT OF A REAL MISTAKE

 11. THE SVG OVERRIDE ESCAPES ON THE WAY **IN** -- `parent::getBarcodeSVG(e($code), ...)`, which is
     exactly how this class was written on 2026-11-30. The package calls `setBarcode($code, $type)`
     before it prints the code, so `&` in a product code gets `&amp;` encoded into the BARS: a
     scanner reads a code the merchant never entered. Every escaping assertion still passes with
     it -- the `<text>` element is escaped either way -- and only the comparison against the
     PACKAGE'S OWN bars can see it. This is the corrupting direction, on the data side rather than
     the prose side.

NOT MUTATED, AND SAID RATHER THAN LEFT AS A GAP:

  - The ProductAffiliate statement (#15) rests on the ABSENCE of a column and of a writer. Its test
    asserts all three halves, but a mutation would have to INVENT a column, i.e. a migration, which
    is not a revert of anything this change made. The test fails on a `guideline` column, a
    `$fillable` entry, or the string appearing in any file under `app/` or `packages/workdo/`;
    that was verified by hand by adding the string to a scratch file under `app/` and watching it
    redden, and the scratch file was removed.
  - The Helpdesk statement (#7-#10) and the mail-body census (#6, #14) are pins on files this change
    does not touch, so there is nothing of this change's to revert in them.
  - The EMailBox and Marketing-note route assertions measure the MODULES' own middleware. Mutating
    `packages/workdo/` is prohibited here, and mutating the host guard would be a change to a
    different control's evidence.

Run: python3 tests/Support/bin/mutate-j43-m-containment.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

COMPOSER = 'app/View/Composers/MarketingCardStoreText.php'
BARCODE = 'app/Support/Html/SanitisedBarcode.php'
PROVIDER = 'app/Providers/AppServiceProvider.php'
CENSUS = 'tests/Unit/Security/UnescapedOutputCensusTest.php'

TEST = 'tests/Feature/Security/VendoredModuleRawPrintContainmentTest.php'

CARD_HOSTILE = 'test_a_stores_industry_reaches_the_public_card_page_as_text'
CARD_CONTROL = 'test_an_ordinary_sub_title_still_renders_on_the_card_page'
BARCODE_HOSTILE = 'test_a_stored_barcode_colour_cannot_break_out_of_the_cart_markup'
BARCODE_CONTROL = 'test_a_colour_the_settings_screen_offers_still_paints_the_barcode'
PREMISE = 'test_premise_these_sixteen_are_the_censuss_own_non_landingpage_module_sinks'
CARD_PROSE = 'test_a_sub_title_that_looks_like_markup_is_shown_as_the_merchant_typed_it'
BARCODE_FORMS = 'test_the_colour_forms_the_rule_admits_still_paint_the_barcode'
BARCODE_SVG = 'test_the_svg_builder_escapes_the_printed_code_and_leaves_the_encoded_one_alone'

MUTATIONS = [
    Mutation(
        name='1. the card composer stops escaping',
        path=COMPOSER,
        old="$copy->setAttribute('industry', e($industry));",
        new="$copy->setAttribute('industry', $industry);",
        test_file=TEST,
        filter=CARD_HOSTILE,
    ),
    Mutation(
        name='2. the card composer is registered for a theme that does not exist',
        path=COMPOSER,
        old="public const VIEWS = ['marketing::card.theme2.index'];",
        new="public const VIEWS = ['marketing::card.theme99.index'];",
        test_file=TEST,
        filter=CARD_HOSTILE,
    ),
    Mutation(
        name='3. the card composer escapes TWICE (the costly direction)',
        path=COMPOSER,
        old="$copy->setAttribute('industry', e($industry));",
        new="$copy->setAttribute('industry', e(e($industry)));",
        test_file=TEST,
        filter=CARD_CONTROL,
    ),
    Mutation(
        name='4. the barcode subclass hands the package the colour unchanged',
        path=BARCODE,
        old='return parent::getBarcodeHTML($code, $type, $w, $h, self::colour($color), $showCode);',
        new='return parent::getBarcodeHTML($code, $type, $w, $h, $color, $showCode);',
        test_file=TEST,
        filter=BARCODE_HOSTILE,
    ),
    Mutation(
        name='5. the barcode fallback drops, so a non-colour passes through',
        path=BARCODE,
        old='? (RichText::cssColor($color) ?? self::DEFAULT_COLOUR)',
        new='? (RichText::cssColor($color) ?? $color)',
        test_file=TEST,
        filter=BARCODE_HOSTILE,
    ),
    Mutation(
        name="6. the container binds the package's own DNS1D again",
        path=PROVIDER,
        old='return new \\App\\Support\\Html\\SanitisedBarcode();',
        new='return new \\Milon\\Barcode\\DNS1D();',
        test_file=TEST,
        filter=BARCODE_HOSTILE,
    ),
    Mutation(
        name='7. every barcode colour becomes the default (the costly direction)',
        path=BARCODE,
        old='? (RichText::cssColor($color) ?? self::DEFAULT_COLOUR)',
        new='? self::DEFAULT_COLOUR',
        test_file=TEST,
        filter=BARCODE_CONTROL,
    ),
    Mutation(
        name='9. the card composer STRIPS instead of escaping (the corrupting direction)',
        path=COMPOSER,
        old="$copy->setAttribute('industry', e($industry));",
        new="$copy->setAttribute('industry', strip_tags($industry));",
        test_file=TEST,
        filter=CARD_PROSE,
    ),
    Mutation(
        name='10. the colour rule narrowed to the six names the settings screen offers',
        path=BARCODE,
        old='? (RichText::cssColor($color) ?? self::DEFAULT_COLOUR)',
        new="? (in_array($color, ['black', 'blue', 'brown', 'green', 'yellow', 'orange'], true) ? $color : self::DEFAULT_COLOUR)",
        test_file=TEST,
        filter=BARCODE_FORMS,
    ),
    Mutation(
        name='11. the SVG override escapes on the way IN (corrupts the encoded barcode)',
        path=BARCODE,
        old='$svg = parent::getBarcodeSVG($code, $type, $w, $h, self::colour($color), $showCode, $inline);',
        new='$svg = parent::getBarcodeSVG(is_string($code) ? e($code) : $code, $type, $w, $h, self::colour($color), $showCode, $inline);',
        test_file=TEST,
        filter=BARCODE_SVG,
    ),
    Mutation(
        name='8. the census re-disposition reverted to M',
        path=CENSUS,
        old="'packages/workdo/ProductBarCode/src/resources/views/pages/qrcode.blade.php :: DNS1D::getBarcodeHTML($code, $barcode_type, 1, 30, $barcode_color)' => 'E',",
        new="'packages/workdo/ProductBarCode/src/resources/views/pages/qrcode.blade.php :: DNS1D::getBarcodeHTML($code, $barcode_type, 1, 30, $barcode_color)' => 'M',",
        test_file=TEST,
        filter=PREMISE,
    ),
]

if __name__ == '__main__':
    print(__doc__)
    sys.exit(run(MUTATIONS))
