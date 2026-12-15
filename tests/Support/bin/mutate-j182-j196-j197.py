#!/usr/bin/env python3
"""MUTATION PROOF for J182 (the uploader door), J196 (the override recogniser) and J197 (the mode).

THREE THINGS THE BRIEF NAMED, and each is here for its own reason:

  * "Mutation-prove the viewport recogniser"  -- MUTATIONS 1-6. The recogniser is a SAFE SET, so the
    mutations are the spellings nobody thought of: `user-scalable=no`, `maximum-scale=1.5`, a
    `minimum-scale`/`maximum-scale` pair that pins the scale, and a bare token. A list of the two
    spellings that were FOUND would have passed every one of them.
  * "Mutation-prove anything touching an upload path"  -- MUTATIONS 7-9. J182 removes a merchant's
    storage controls, and the thing that must not move is WHICH DISK an upload lands on. One
    mutation turns the panel refusal off, one turns the WRITER's refusal off, and one makes the
    resolution read the MERCHANT's row instead of the operator pool -- which is the change a reader
    might think J182 asks for and which would redirect every tenant's uploads.
  * J197's own assertions -- MUTATIONS 10-14: the doctype, the direction, the hardcoded attribute,
    the `GAP-760` stylesheet and the J198 accent.

MUTATION 15 IS DECLARED TO SURVIVE and the reasoning is the point: each override's banner QUOTES
the vendored tag it replaced, including `user-scalable=0`, and the test file's own docblock quotes
it too. A recogniser that read comments would be red on its own documentation, and the equality
assertion between an override and its module view would be satisfiable by prose. `CLAUDE.md` §3
records eight occasions of exactly that.

    python3 tests/Support/bin/mutate-j182-j196-j197.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

MODE_TEST = 'tests/Unit/Ui/PaymentDocumentModeTest.php'
STORAGE_TEST = 'tests/Feature/Merchant/StorageSettingsArePlatformManagedTest.php'

OVERRIDE = 'resources/views/vendor/campaigns/payment/Braintree.blade.php'
NMI = 'resources/views/payment/nmi-payment.blade.php'
DPO = 'resources/views/DPO/pay.blade.php'
POWERTRANZ = 'resources/views/plans/Powertranz-payment.blade.php'
CONTROLLER = 'app/Http/Controllers/SettingController.php'
UTILITY = 'app/Models/Utility.php'

SAFE = 'content="width=device-width, initial-scale=1"'

MUTATIONS = [
    # ---- 1-6: THE VIEWPORT RECOGNISER, in the spellings that were NOT found -------------------
    Mutation(
        name='1  override: user-scalable=no (the word, not the digit)',
        path=OVERRIDE,
        old=SAFE,
        new='content="width=device-width, initial-scale=1, user-scalable=no"',
        test_file=MODE_TEST,
        filter='test_each_override_permits_zoom_where_its_module_view_does_not',
    ),
    Mutation(
        name='2  override: maximum-scale=1.5 (below the 200% floor, above 1)',
        path=OVERRIDE,
        old=SAFE,
        new='content="width=device-width, initial-scale=1, maximum-scale=1.5"',
        test_file=MODE_TEST,
        filter='test_each_override_permits_zoom_where_its_module_view_does_not',
    ),
    Mutation(
        name='3  override: minimum-scale=2, maximum-scale=2 pins the scale with neither token wrong',
        path=OVERRIDE,
        old=SAFE,
        new='content="width=device-width, initial-scale=1, minimum-scale=2, maximum-scale=2"',
        test_file=MODE_TEST,
        filter='test_each_override_permits_zoom_where_its_module_view_does_not',
    ),
    Mutation(
        name='4  override: a bare token (minimal-ui), which is not a key=value pair at all',
        path=OVERRIDE,
        old=SAFE,
        new='content="width=device-width, initial-scale=1, minimal-ui"',
        test_file=MODE_TEST,
        filter='test_each_override_keeps_a_responsive_viewport',
    ),
    Mutation(
        name='5  override: a fixed width restricts nothing and permits zoom, and is still unreadable',
        path=OVERRIDE,
        old=SAFE,
        new='content="width=1024, initial-scale=1"',
        test_file=MODE_TEST,
        filter='test_each_override_keeps_a_responsive_viewport',
    ),
    Mutation(
        name='6  override: the whole fork reverted to the vendored tag',
        path=OVERRIDE,
        old=SAFE,
        new='content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=0"',
        test_file=MODE_TEST,
        filter='test_each_override_permits_zoom_where_its_module_view_does_not',
    ),

    # ---- 7-9: THE UPLOAD PATH. What must not move is WHICH DISK. -----------------------------
    Mutation(
        name='7  J182: the storage PANEL refusal turned off, so a merchant sees the tab again',
        path=CONTROLLER,
        old=("                if (($refusal = \\App\\Services\\PlatformManagedSettings::refusalJson($user)) !== null) "
             "{ return $refusal; }"),
        new='                /* MUTANT: the panel refusal is gone. */',
        test_file=STORAGE_TEST,
        filter='test_a_merchant_is_refused_the_storage_panel_with_its_own_reason',
    ),
    Mutation(
        name='8  J182: the storage WRITER refusal turned off, so a merchant writes dead rows again',
        path=CONTROLLER,
        old=("        if (($refusal = \\App\\Services\\PlatformManagedSettings::refusalBack(auth()->user())) !== null) "
             "{ return $refusal; }"),
        new='        /* MUTANT: the writer refusal is gone. */',
        test_file=STORAGE_TEST,
        filter='test_a_merchant_cannot_write_any_storage_setting',
    ),
    Mutation(
        name='9  THE DISK ITSELF: upload_file() reads the CALLER\'s store instead of the operator pool',
        path=UTILITY,
        # THE ANCHOR CARRIES THE LINE ABOVE IT, because the expression occurs TWICE in Utility.php:
        # once in `upload_file()` and once in `jsonUpload_file()`. The first run reported
        # "anchor appears 2 times -- NOT APPLIED, proves nothing", which is the harness doing its
        # first job (CLAUDE.md §6 trap 7: a mutation that never reached the file reports the most
        # dangerous possible result). `$store_id = getCurrentStore() ?? 1` is unique to upload_file().
        old=("            $store_id = getCurrentStore() ?? 1;\n"
             "            $settings = Setting::where('created_by', 1)->pluck('value', 'name')->toArray();"),
        new=("            $store_id = getCurrentStore() ?? 1;\n"
             "            /* MUTANT: the resolution reads the caller's own store -- the change a reader might think\n"
             "               J182 asks for, and the one that redirects every tenant's uploads to whatever bucket\n"
             "               they typed. The ruling says the architecture is platform-managed; the control goes,\n"
             "               the resolution stays. */\n"
             "            $settings = Setting::where('store_id', getCurrentStore())->pluck('value', 'name')->toArray();"),
        test_file=STORAGE_TEST,
        filter='test_no_stored_upload_moves_and_the_disk_is_unchanged',
    ),

    # ---- 10-14: J197 and J198 ----------------------------------------------------------------
    Mutation(
        name='10 J197: the doctype removed from a payment document (back to quirks mode)',
        path=NMI,
        old='<!DOCTYPE html>\n<html ',
        new='<html ',
        test_file=MODE_TEST,
        filter='test_every_payment_document_declares_a_doctype',
    ),
    Mutation(
        name='11 J197: `dir` dropped from the <html> element',
        path=NMI,
        old=' dir="{{ \\App\\Support\\Html\\DocumentDirection::dir($currantLang ?? null) }}"',
        new='',
        test_file=MODE_TEST,
        filter='test_every_payment_document_declares_a_language_and_a_direction',
    ),
    Mutation(
        name='12 J197: `lang` hardcoded back to en, which five of the nine used to do',
        path=NMI,
        old='lang="{{ \\App\\Support\\Html\\DocumentDirection::lang($currantLang ?? null) }}"',
        new='lang="en"',
        test_file=MODE_TEST,
        filter='test_neither_attribute_is_hardcoded',
    ),
    Mutation(
        name='13 GAP-760: the missing RTL stylesheet link put back',
        path=POWERTRANZ,
        old="    <link rel=\"stylesheet\" href=\"{{ asset('themes/' . $currentTheme .  '/assets/css/main-style.css') }}\">",
        new=("    @if($currantLang == 'ar' || $currantLang == 'he')\n"
             "    <link rel=\"stylesheet\" href=\"{{ asset('themes/' . $currentTheme .  '/assets/css/rtl-main-style.css') }}\">\n"
             "    @else\n"
             "    <link rel=\"stylesheet\" href=\"{{ asset('themes/' . $currentTheme .  '/assets/css/main-style.css') }}\">\n"
             "    @endif"),
        test_file=MODE_TEST,
        filter='test_no_view_links_the_rtl_stylesheet_that_exists_in_no_theme',
    ),
    Mutation(
        name='14 J198: the accent reverted to the brand fill "to match the original"',
        path=DPO,
        old='            background-color: #287B78;\n            color: #ffffff;',
        new='            background-color: #54C7C3;\n            color: #ffffff;',
        test_file=MODE_TEST,
        filter='test_the_darkened_payment_accent_is_not_reverted_to_the_brand_fill',
    ),

    # ---- 15: DECLARED TO SURVIVE ------------------------------------------------------------
    Mutation(
        name='15 a zoom-blocking viewport written inside a BLADE COMMENT (must NOT be a finding)',
        path=OVERRIDE,
        old='    WHAT THE VENDORED TAG SAID: ',
        new=('    A <meta name="viewport" content="width=device-width, user-scalable=0"> in prose.\n'
             '    WHAT THE VENDORED TAG SAID: '),
        test_file=MODE_TEST,
        filter='test_each_override_permits_zoom_where_its_module_view_does_not',
        expected='survives',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
