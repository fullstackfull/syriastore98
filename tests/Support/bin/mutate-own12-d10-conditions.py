#!/usr/bin/env python3
"""
`P01-LEDGER-OWN-12` / OWNER DECISION `D10` — MUTATIONS FOR THE FIVE CONDITIONS.

Each mutation is one change, applied alone, run, and reverted byte-for-byte by
`tests/Support/bin/mutate.py` (which also restores mtime and clears compiled Blades -- three
earlier runs in this repository lied for want of that, and six of these mutants are in Blade files,
where a compiled view surviving the revert reverses the result).

WHAT EACH GROUP ATTACKS.

  THE DEFECT ITSELF (L1-L6). Each one reverts one theme layout to
      `GetValueByName('<name>', getCurrentStore())` -- the state in which a merchant with a panel
      session saw their OWN store's script on every storefront they visited, and the visited
      store's not at all. Three themes times two names, because a layout-level storefront change
      made in fewer than all of them silently does nothing for the others, and nothing would say
      so: the per-theme cases must each redden on their own theme.

  THE REMOVED DUPLICATE (L7). stylique's second `storecss` site, restored. It renders the viewer's
      CSS alongside the page's, which is the defect in its additive form -- and the shape a reader
      "fixing" the layout by symmetry with greentic would reintroduce.

  TENANT OWNERSHIP (T1-T2). (T1) files the setting row under a request-supplied store, which is the
      shape CLAUDE.md records as having produced four separate defects: a predicate built from the
      caller's own input is not a tenant check. (T2) files it under the store the *saving user*
      names rather than the session's.

  AUTHENTICATION (A1-A2). (A1) admits a null principal to the Store Setting screen, which is the
      handler-level check an HTTP test cannot see behind an authenticating middleware. (A2) drops
      the operator-first ordering's `$user === null` guard so the predicate throws instead of
      refusing -- a 500 is not a refusal.

  THE DOCUMENT (D1-D2). (D1) restores section 2.3's refuted sentence. (D2) drops a theme file from
      the document's render-site list. Both are assertions about PROSE, so the case that catches
      them reads the file RAW -- a comment-stripping census cannot see either.
"""

from __future__ import annotations

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

STYLIQUE = 'themes/stylique/views/front_end/layouts/app.blade.php'
GREENTIC = 'themes/greentic/views/front_end/layouts/app.blade.php'
TECHZONIX = 'themes/techzonix/views/front_end/layouts/app.blade.php'
WRITER = 'app/Http/Controllers/AppSettingController.php'
ACCESS = 'app/Services/StoreSettingsAccess.php'
DOC = 'docs/security/P01-OWN-12-STOREFRONT-SCRIPT-DELEGATION.md'

OWN12 = 'tests/Feature/Security/Own12ScriptDelegationConditionsTest.php'
CENSUS = 'tests/Unit/Security/UnescapedOutputCensusTest.php'

MERCHANT = 'test_d10_c4_a_merchant_browsing_another_store_carries_only_that_stores_script'
OPERATOR = 'test_d10_c4_the_operator_browsing_a_storefront_carries_only_that_stores_script'
LAYOUT_CENSUS = 'test_d10_c4_no_storefront_layout_resolves_the_store_script_from_the_viewer'
OWN_STOREFRONT = 'test_d10_c4_each_stores_own_script_renders_on_its_own_storefront'
C1_REQUEST = 'test_d10_c1_the_script_write_takes_its_store_from_the_session_and_never_from_the_request'
C1_CENSUS = 'test_d10_c1_every_setting_write_files_its_row_under_the_session_store'
C2_PREDICATE = 'test_d10_c2_the_handlers_own_predicate_refuses_an_unauthenticated_principal'
C2_LANDED = 'test_d10_c2_an_unauthenticated_post_writes_nothing_and_is_sent_to_the_login_screen'
C6_DOC = 'test_d10_c6_the_delegation_risk_document_exists_and_its_render_sites_resolve'

PUT_FOR_STORE = "                    Setting::putForStore($key, $data, getCurrentStore(), auth()->user()->id);"

PERMITS_NULL = """        if ($user === null) {
            return false;
        }"""

MUTATIONS = [
    # ---- THE DEFECT ITSELF -------------------------------------------------------------------
    Mutation(
        'L1  stylique resolves its store JS from the VIEWER again',
        STYLIQUE, "    $admin_js = \\App\\Models\\Utility::GetValueByName('storejs', $store->id);",
        "    $admin_js = \\App\\Models\\Utility::GetValueByName('storejs', getCurrentStore());",
        OWN12, MERCHANT,
    ),
    Mutation(
        'L2  greentic resolves its store JS from the VIEWER again',
        GREENTIC, "    $admin_js = \\App\\Models\\Utility::GetValueByName('storejs', $store->id);",
        "    $admin_js = \\App\\Models\\Utility::GetValueByName('storejs', getCurrentStore());",
        OWN12, MERCHANT,
    ),
    Mutation(
        'L3  techzonix resolves its store JS from the VIEWER again',
        TECHZONIX, "    $admin_js = \\App\\Models\\Utility::GetValueByName('storejs', $store->id);",
        "    $admin_js = \\App\\Models\\Utility::GetValueByName('storejs', getCurrentStore());",
        OWN12, OPERATOR,
    ),
    Mutation(
        'L4  greentic resolves its store CSS from the VIEWER again',
        GREENTIC, "    $admin_css = \\App\\Models\\Utility::GetValueByName('storecss', $store->id);",
        "    $admin_css = \\App\\Models\\Utility::GetValueByName('storecss', getCurrentStore());",
        OWN12, MERCHANT,
    ),
    Mutation(
        'L5  techzonix resolves its store CSS from the VIEWER again',
        TECHZONIX, "    $admin_css = \\App\\Models\\Utility::GetValueByName('storecss', $store->id);",
        "    $admin_css = \\App\\Models\\Utility::GetValueByName('storecss', getCurrentStore());",
        OWN12, MERCHANT,
    ),
    Mutation(
        'L6  the census that covers a theme nobody drove stops looking (its pattern is made '
        'unmatchable). SURVIVED on the first run, which is why that case now drives the pattern '
        'against a known-bad and a known-good string before using it.',
        OWN12, "return \"/GetValueByName\\(\\s*'{$name}'\\s*,\\s*getCurrentStore\\(\\)/\";",
        "return \"/GetValueByName\\(\\s*'{$name}'\\s*,\\s*NEVER_MATCHES\\(\\)/\";",
        OWN12, LAYOUT_CENSUS,
    ),

    # ---- THE REMOVED DUPLICATE ---------------------------------------------------------------
    Mutation(
        "L7  stylique's second `storecss` site comes back, rendering the VIEWER's CSS beside "
        "the page's",
        STYLIQUE, "</head>",
        """@php
    $admin_css = \\App\\Models\\Utility::GetValueByName('storecss', getCurrentStore());
@endphp
@if(!empty($admin_css))
    <style>
        {!! $admin_css !!}
    </style>
@endif
</head>""",
        CENSUS, 'test_every_raw_print_is_safe_by_shape_or_named_in_the_inventory',
    ),

    # ---- TENANT OWNERSHIP --------------------------------------------------------------------
    Mutation(
        'T1  the setting row is filed under a REQUEST-SUPPLIED store',
        WRITER, PUT_FOR_STORE,
        "                    Setting::putForStore($key, $data, $request->store_id, auth()->user()->id);",
        OWN12, C1_REQUEST,
    ),
    Mutation(
        'T2  the same, by a spelling the arity of the call cannot see',
        WRITER, PUT_FOR_STORE,
        "                    Setting::putForStore($key, $data, request()->input('store_id'), auth()->user()->id);",
        OWN12, C1_CENSUS,
    ),

    # ---- AUTHENTICATION ----------------------------------------------------------------------
    Mutation(
        'A1  the Store Setting predicate admits a NULL principal',
        ACCESS, """    public static function permitsStoreScreen(?User $user): bool
    {
        return self::permits($user) || ($user !== null && $user->isAbleTo(self::STORE_PERMISSION));""",
        """    public static function permitsStoreScreen(?User $user): bool
    {
        return true;""",
        OWN12, C2_PREDICATE,
    ),
    Mutation(
        'A2  the null guard is dropped, so an anonymous principal throws instead of being refused',
        ACCESS, PERMITS_NULL,
        """        if (false) {
            return false;
        }""",
        OWN12, C2_PREDICATE,
    ),

    # ---- THE DOCUMENT ------------------------------------------------------------------------
    Mutation(
        "D1  section 2.3's refuted sentence is restored",
        DOC, "**This section used to say, in one sentence and with nothing behind it:",
        "The storefront renders the **visited store's** rows, so a merchant's script runs on their "
        "own storefront only.\n\n**This section used to say, in one sentence and with nothing behind it:",
        OWN12, C6_DOC,
    ),
    Mutation(
        'D2  a theme is dropped from the document\'s render-site list',
        DOC, '| `themes/greentic/views/front_end/layouts/app.blade.php` |',
        '| `themes/REMOVED/views/front_end/layouts/app.blade.php` |',
        OWN12, C6_DOC,
    ),
]

if __name__ == '__main__':
    print(__doc__)
    sys.exit(run(MUTATIONS))
