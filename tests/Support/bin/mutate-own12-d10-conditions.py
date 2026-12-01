#!/usr/bin/env python3
"""
`P01-LEDGER-OWN-12` / OWNER DECISION `D10` — MUTATIONS FOR THE FIVE CONDITIONS.

Each mutation is one change, applied alone, run, and reverted byte-for-byte by
`tests/Support/bin/mutate.py` (which also restores mtime and clears compiled Blades -- three
earlier runs in this repository lied for want of that, and six of these mutants are in Blade files,
where a compiled view surviving the revert reverses the result).

WHAT EACH GROUP ATTACKS.

  THE DEFECT ITSELF (L1-L14). (L1-L5) each revert one theme layout to
      `GetValueByName('<name>', getCurrentStore())` -- the state in which a merchant with a panel
      session saw their OWN store's script on every storefront they visited, and the visited
      store's not at all. Three themes times two names, because a layout-level storefront change
      made in fewer than all of them silently does nothing for the others, and nothing would say
      so: the per-theme cases must each redden on their own theme.

      (L8-L11) ARE THE SPELLINGS THE FIRST CENSUS COULD NOT SEE -- three found by an independent
      review and a fourth found by inverting the second axis. (L8) a ONE-ARGUMENT call: the helper
      then resolves `getCurrentStore() ?: getRouteStoreId()` itself, so the viewer's store still
      wins, and `front_end/common/checkout/checkout_js.blade.php` already writes exactly that shape
      for `payfast_mode`, so it is a spelling in USE. (L9) the SIBLING helper `GetValByName`,
      strictly worse: no route fallback at all. (L10) a store read off the authenticated user --
      a fourth expression in the second argument, which a pattern naming `getCurrentStore()` can
      never cover. (L11) a LOWERCASE spelling of the method with whitespace before the parenthesis:
      PHP method names are case-insensitive, so this is the same call, and it is the RECOGNITION
      axis rather than the safe-set axis.

      (L12-L16) ATTACK THE CENSUS ITSELF, ON EVERY AXIS, because `L6` of the first roster taught
      that a census with no fixture is satisfied by its own blindness. (L12) makes the helper
      alternation unmatchable, so the reader finds nothing anywhere. (L13) puts the file set back
      to `glob('**')`, which in PHP is ONE path segment: 125 views against a real 132, losing the
      seven at depth 2 under `common/` -- `checkout/checkout_js.blade.php` among them, the file the
      census's own docblock cites. (L14) stops resolving the NAME argument, so a non-literal first
      argument is skipped instead of reported and a `foreach` over the four names would be
      invisible. (L15) removes the DIRECT-QUERY reader, so stylique's own spelling --
      `Setting::where('name', 'storecss')`, no helper anywhere -- becomes invisible. (L16) stops
      removing the MARKUP, which is the OVER-reporting direction: an HTML `class="storejs"` is a
      perfectly good double-quoted literal, and a census that reports a CSS class is one somebody
      switches off.

      `L6` IS GONE AND ITS LESSON IS WHY `L12`-`L14` EXIST. It made the OLD census's pattern
      unmatchable and SURVIVED, because that census had no fixture; the case was then given one,
      and the census itself was later replaced wholesale by the safe-shape version above. A
      mutation pointed at a test that no longer exists reports "filter matched nothing", which is
      not a result -- so it is deleted rather than carried, and the three above attack the
      replacement's reader, its file set and its name resolution instead.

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
SAFE_SHAPE = 'test_d10_c4_every_storefront_read_of_the_four_names_passes_the_pages_store'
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
    # ---- THE THREE SPELLINGS THE FIRST CENSUS COULD NOT SEE, AND ITS TWO BLIND SPOTS --------
    Mutation(
        'L8  greentic reads `storecss` with ONE argument -- the helper then resolves '
        '`getCurrentStore() ?: getRouteStoreId()` itself, so the viewer still wins and the OLD '
        "census's `, getCurrentStore()` pattern never fired. The spelling is in use at "
        '`front_end/common/checkout/checkout_js.blade.php` for `payfast_mode`.',
        GREENTIC, "    $admin_css = \\App\\Models\\Utility::GetValueByName('storecss', $store->id);",
        "    $admin_css = \\App\\Models\\Utility::GetValueByName('storecss');",
        OWN12, SAFE_SHAPE,
    ),
    Mutation(
        'L9  techzonix reads `storejs` through the SIBLING helper `GetValByName`, whose default '
        'store is `getCurrentStore()` with no route fallback at all -- strictly worse than the '
        'shape the old census caught, and invisible to it',
        TECHZONIX, "    $admin_js = \\App\\Models\\Utility::GetValueByName('storejs', $store->id);",
        "    $admin_js = \\App\\Models\\Utility::GetValByName('storejs');",
        OWN12, SAFE_SHAPE,
    ),
    Mutation(
        "L10  stylique reads `storejs` off the AUTHENTICATED USER's store -- a fourth expression "
        'in the second argument, which a pattern naming `getCurrentStore()` can never cover',
        STYLIQUE, "    $admin_js = \\App\\Models\\Utility::GetValueByName('storejs', $store->id);",
        "    $admin_js = \\App\\Models\\Utility::GetValueByName('storejs', auth()->user()->current_store);",
        OWN12, SAFE_SHAPE,
    ),
    Mutation(
        'L11  greentic reads `storecss` from the viewer under a LOWERCASE spelling of the method. '
        'PHP method names are case-insensitive, so this is the same call -- and it is the '
        'RECOGNITION axis, which CLAUDE.md records a route gate getting wrong after it had '
        'inverted its safe set correctly (13 undriven routes against a real zero).',
        GREENTIC, "    $admin_css = \\App\\Models\\Utility::GetValueByName('storecss', $store->id);",
        "    $admin_css = \\App\\Models\\Utility::getvaluebyname ('storecss', getCurrentStore());",
        OWN12, SAFE_SHAPE,
    ),
    Mutation(
        "L12  THE CENSUS'S OWN READER IS BLINDED: the helper alternation is made unmatchable, so "
        'the census finds nothing in any file. This is what `L6` of the first roster did to the '
        'old pattern -- and it SURVIVED, because that census had no fixture. It must now be '
        'caught by the reader fixture, which drives twelve must-report shapes and five '
        'must-pass ones before the real files are read.',
        OWN12, "    private const DELEGATED_HELPERS = 'GetValueByName|GetValByName';",
        "    private const DELEGATED_HELPERS = 'NeverMatchesAnything';",
        OWN12, SAFE_SHAPE,
    ),
    Mutation(
        "L13  THE CENSUS'S FILE SET GOES BACK TO `glob('**')`, which in PHP is ONE path segment "
        'and not a recursive wildcard: 125 views instead of 132, and the seven it loses are at '
        'depth 2 under `common/` -- including `checkout/checkout_js.blade.php`, the file the '
        "census's own docblock cites as carrying the missed spelling. Must be caught by the "
        'file-set fixture, which names that file.',
        OWN12, "        $views = $this->storefrontViews();",
        "        $views = array_merge((array) glob(base_path('themes/*/views/front_end/**/*.blade.php')),"
        " (array) glob(base_path('resources/views/front_end/**/*.blade.php')));",
        OWN12, SAFE_SHAPE,
    ),
    Mutation(
        'L14  THE NAME ARGUMENT STOPS BEING RESOLVED: a non-literal first argument is SKIPPED '
        'again instead of reported, so a `foreach` over the four names reading them from the '
        'viewer would be invisible. Must be caught by the three unresolvable fixtures.',
        OWN12, "            $findings[] = '(name not a literal, so it cannot be ruled out: '\n"
        "                . ($first === '' ? '(no arguments)' : $first) . ')';",
        "            continue;",
        OWN12, SAFE_SHAPE,
    ),

    Mutation(
        'L15  THE DIRECT-QUERY READER IS REMOVED: stylique reads `storecss` through '
        "`Setting::where('name', 'storecss')` and NOT through the helper, so a helper-only census "
        'cannot tell that query from the same one keyed on `getCurrentStore()`. Must be caught by '
        'the four direct-query must-report fixtures and the two must-pass ones.',
        OWN12, "        return array_merge($findings, $this->directQueryFindings($source, $accountedFor));",
        "        return $findings;",
        OWN12, SAFE_SHAPE,
    ),
    Mutation(
        "L16  THE MARKUP IS NO LONGER REMOVED: `phpOfView()` returns the view verbatim, so an "
        'HTML `class="storejs"` is read as a double-quoted PHP literal and reported. This is the '
        'OVER-reporting direction, which looks like diligence and is just as useless -- a census '
        'that reports a CSS class is one somebody switches off. Must be caught by the six markup '
        'and variable-echo controls.',
        OWN12, "        $source = $this->phpOfView($view);",
        "        $source = $view;",
        OWN12, SAFE_SHAPE,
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
