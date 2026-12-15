#!/usr/bin/env python3
"""
`P05-16` — PROVE THE ROUTE-DERIVED TRANSLATION CENSUS BITES, AND THAT IT IS REALLY DERIVED.

The whole claim of `PanelSurfaceTranslationCensusTest` is that its population comes from the route
table rather than from a list somebody maintains. A census like that has one characteristic way of
failing: the derivation breaks, the population collapses to nothing, and every screen passes. So
half of these mutations attack the DERIVATION rather than the data, and each must be refused by a
premise case rather than by the gate.

  1. AN UNTRANSLATED MERCHANT SENTENCE COMES BACK on a screen no glob covers. `inventory/index`
     is the find this census was built on: 16 of its 20 keys had no Arabic. Dropping one back out
     of `ar.json` must redden the gate -- if it does not, nothing was ever reaching that file.

  2. THE 29 GATEWAY WORDMARKS DRIFT FROM THE RATCHET THAT OWNS THEM. `ar.json` deliberately
     carries NO row for a gateway brand -- `__()` falls back to the key, which is how the Arabic
     screen prints `Stripe` instead of `الشريط` ("the ribbon"), the measured P2.5-SET-03 fix.
     Adding an identity row back, or keying the exemption on anything but
     `PaymentTypeLabel::BRANDS`, must fail.

  3. THE ROUTE FILTER COLLAPSES. One character in the middleware test and the panel is empty.
     This is the mutation that matters most: the gate would pass on an empty population and the
     suite would be green with nothing measured.

  4. THE `view(...)` SCAN COLLAPSES. Same shape, one layer down -- routes are found, no view is
     resolved from them, and the gate passes on an empty set.

  5. THE INCLUDE CLOSURE DIES. Partials go back to being covered only if somebody globs their
     directory, which is the `product/partials` gap this census exists to make impossible.

  6. THE POPULATION SHRINKS TO WHAT THE GLOB LIST ALREADY COVERED. A census that credits only
     what the older one covered is not the wider instrument it claims to be.

  7. A ROUTED VIEW NAME STOPS RESOLVING. A GET route rendering a view that does not exist is a
     500, and a census that silently drops what it cannot resolve is how that survives a green
     suite.

  8. THE EXEMPTION WIDENS BEYOND A BRAND. One `||` and an ordinary merchant sentence is exempt
     from being translated at all, with every other case still green.

  9-11. THE THREE VIEW FIXES ARE RESTORED. A translated JavaScript sample, a key with a trailing
     space that can never match, and a single Latin letter prefixing a version number. Each was
     fixed in the VIEW rather than in a language file, and each must redden the gate if it comes
     back -- otherwise an `ar.json` entry is quietly carrying it.

    python3 tests/Support/bin/mutate-p05-16-panel-translation-census.py [--check]
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main   # noqa: E402

CENSUS = 'tests/Feature/Merchant/PanelSurfaceTranslationCensusTest.php'

AR = 'resources/lang/ar.json'
INVENTORY = 'resources/views/inventory/index.blade.php'
APPSETTING = 'resources/views/AppSetting/index.blade.php'
MENU = 'resources/views/menu/edit.blade.php'
MODULE = 'resources/views/module/index.blade.php'

GATE = 'every_panel_reachable_view_is_translated'
DERIVED = 'the_population_is_derived_and_large'
WIDER = 'the_population_is_wider_than_the_glob_list_and_still_overlaps_it'
RESOLVES = 'only_the_declared_view_names_fail_to_resolve'
EXEMPTED = 'every_exempt_key_is_a_canonical_gateway_brand'

MUTATIONS = [
    Mutation(
        name='1. the stock screen loses its Arabic again (a screen no glob covers)',
        path=AR,
        old='"On hand": "المتوفّر فعليًا",',
        new='',
        test_file=CENSUS,
        filter=GATE,
    ),
    Mutation(
        name='2. an identity row comes back for a wordmark, and the ratchet that OWNS that '
             'decision is what catches it',
        path=AR,
        old='    "On hand": "المتوفّر فعليًا",',
        new='    "Stripe": "Stripe",\n    "On hand": "المتوفّر فعليًا",',
        test_file='tests/Unit/Localisation/ArabicInventoryRatchetTest.php',
        filter='test_english_keys_with_no_arabic_row_are_exactly_the_dispositioned_set',
    ),
    Mutation(
        name='2c. a wordmark with no Arabic row stops being dispositioned by that ratchet',
        path='tests/Unit/Localisation/ArabicInventoryRatchetTest.php',
        old="        'Paystack',",
        new='',
        test_file=CENSUS,
        filter=EXEMPTED,
    ),
    Mutation(
        name='2b. the exemption stops being derived from the canonical brand map',
        path=CENSUS,
        old="        return in_array(mb_strtolower(trim($key)), self::canonicalBrandNames(), true);",
        new="        return in_array(mb_strtolower(trim($key)), ['stripe'], true);",
        test_file=CENSUS,
        filter=EXEMPTED,
    ),
    Mutation(
        name='3. the route filter collapses, so the panel is empty and everything passes',
        path=CENSUS,
        old="            if (! str_contains($middleware, 'auth')) {",
        new="            if (! str_contains($middleware, 'authauth')) {",
        test_file=CENSUS,
        filter=DERIVED,
    ),
    Mutation(
        name='4. the view(...) scan collapses, so no route resolves to a screen',
        path=CENSUS,
        old="                    '/view\\(\\s*[\\'\"]([A-Za-z0-9_\\-\\.\\/]+)[\\'\"]/',",
        new="                    '/viewXX\\(\\s*[\\'\"]([A-Za-z0-9_\\-\\.\\/]+)[\\'\"]/',",
        test_file=CENSUS,
        filter=DERIVED,
    ),
    Mutation(
        name='5. the include closure dies, so a partial is covered only when somebody globs it',
        path=CENSUS,
        old="                '/@(?:include|includeIf|includeWhen|includeUnless|extends|each)\\(\\s*[\\'\"]([A-Za-z0-9_\\-\\.\\/]+)[\\'\"]/',",
        new="                '/@(?:includeXX)\\(\\s*[\\'\"]([A-Za-z0-9_\\-\\.\\/]+)[\\'\"]/',",
        test_file=CENSUS,
        filter=DERIVED,
    ),
    Mutation(
        name='6. the population shrinks to one controller, so it is no longer the wider instrument',
        path=CENSUS,
        old="            if (! str_starts_with($class, 'App\\\\Http\\\\Controllers\\\\')) {",
        new="            if (! str_starts_with($class, 'App\\\\Http\\\\Controllers\\\\ProductController')) {",
        test_file=CENSUS,
        filter=WIDER,
    ),
    Mutation(
        name='7. a routed view name stops resolving, which is a 500 rather than a gap',
        path='app/Http/Controllers/InventoryController.php',
        old="return view('inventory.index'",
        new="return view('inventory.indexx'",
        test_file=CENSUS,
        filter=RESOLVES,
    ),
    Mutation(
        name='8. the exemption widens from a gateway brand to ordinary merchant copy',
        path=CENSUS,
        old="        return $this->isCanonicalGatewayBrand($key);",
        new="        return $this->isCanonicalGatewayBrand($key) || $key === 'On hand';",
        test_file=CENSUS,
        filter=EXEMPTED,
    ),
    Mutation(
        name='8b. the exemption swallows everything, so the gate passes having checked nothing',
        path=CENSUS,
        old="        return $this->isCanonicalGatewayBrand($key);",
        new='        return true;',
        test_file=CENSUS,
        filter=GATE,
    ),
    Mutation(
        name='9. the JavaScript sample goes back inside __()',
        path=APPSETTING,
        old="                                        'placeholder' => 'console.log(\"hello\");'",
        new="                                        'placeholder' => __('console.log(\"hello\");')",
        test_file=CENSUS,
        filter=GATE,
    ),
    Mutation(
        name='10. the trailing space comes back, so the key can never match',
        path=MENU,
        old="                                                    {{ __('Custom Links') }}",
        new="                                                    {{ __('Custom Links ') }}",
        test_file=CENSUS,
        filter=GATE,
    ),
    Mutation(
        name='11. the version marker goes back to a single translated letter',
        path=MODULE,
        old="{{ __('Version') }}",
        new="{{ __('V') }}",
        test_file=CENSUS,
        filter=GATE,
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
