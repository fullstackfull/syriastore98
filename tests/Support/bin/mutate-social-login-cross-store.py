#!/usr/bin/env python3
"""
MUTATION BATTERY FOR `P4-F101`'s HOST-SIDE CONTROL.

The control is `App\\Http\\Middleware\\RefuseCrossStoreCustomerSession`, appended to the `web` group.
It is a cross-tenant AUTHENTICATION control, so every clause gets a mutation and so does every
preservation arm — a control that only denies is indistinguishable from the feature being broken,
and that direction is the one a denial-only battery never measures.

THE FIRST MUTATION IS THE WHOLE POINT: remove the group registration. If that does not redden all
three adoption cases, the test is not measuring the control.

AND THE PRESERVATION MUTANTS RUN THE COMPARISON BACKWARDS (`===` -> `!==`), which is the input that
separates "refuses an adoption" from "refuses everyone". Four of the six cases must then fail: the
three preservation arms go red because a legitimate shopper is refused, and the adoption arms go
GREEN for the wrong reason — so each preservation arm is named individually rather than relying on
one filter.

A TEXT-KEYED BATTERY IS AN INVENTORY, AND IT GOES STALE ON THE CODE IT MUTATES. Measured
2026-12-01: the F1/F2 review rewrote `handle()`, and FIVE of these anchors stopped matching --
the comparison gained F2's `$storeId !== null &&` on the same line, and `logout()` became
`logoutCurrentDevice()`. The harness said so (`anchor appears 0 times -- NOT APPLIED, proves
nothing`) rather than reporting a kill, which is the only reason this was visible; but they were
then listed among the SURVIVORS, where a reader could take five unapplied mutants for five weak
ones. Re-point anchors in the same change that edits the control, and read the `!!` lines before
the summary -- an unapplied mutant is not a survivor, it is no measurement at all.

Run from the repository root:  python3 tests/Support/bin/mutate-social-login-cross-store.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

BOOT = 'bootstrap/app.php'
GUARD = 'app/Http/Middleware/RefuseCrossStoreCustomerSession.php'
TEST = 'tests/Feature/Security/SocialLoginCrossStoreAdoptionTest.php'

GOOGLE = 'test_google_does_not_adopt_another_stores_customer_by_social_id'
GITHUB = 'test_github_does_not_adopt_another_stores_customer_by_social_id'
SLACK = 'test_slack_does_not_adopt_a_password_account_by_email_alone'
KEEP_GOOGLE = 'test_google_still_signs_in_a_customer_of_this_store'
KEEP_NEW = 'test_google_still_creates_and_signs_in_a_brand_new_shopper'
KEEP_SLACK = 'test_slack_still_signs_in_a_customer_of_this_store_by_email'

REGISTRATION = "        $middleware->appendToGroup('web', \\App\\Http\\Middleware\\RefuseCrossStoreCustomerSession::class);"

MUTATIONS = [
    # ---- the registration itself, against each of the three modules -------------------------
    Mutation(
        name='the-control-is-not-registered-google',
        path=BOOT,
        old=REGISTRATION,
        new='',
        test_file=TEST,
        filter=GOOGLE,
    ),
    Mutation(
        name='the-control-is-not-registered-github',
        path=BOOT,
        old=REGISTRATION,
        new='',
        test_file=TEST,
        filter=GITHUB,
    ),
    Mutation(
        name='the-control-is-not-registered-slack',
        path=BOOT,
        old=REGISTRATION,
        new='',
        test_file=TEST,
        filter=SLACK,
    ),

    # ---- the store comparison, the one line the whole control turns on ------------------------
    Mutation(
        name='the-store-comparison-is-dropped',
        path=GUARD,
        old="""        if ($storeId !== null && (int) $customer->store_id === (int) $storeId) {
            // The ordinary case, and the one the preservation tests drive.
            return $response;
        }""",
        new='        return $response;',
        test_file=TEST,
        filter=GOOGLE,
    ),
    Mutation(
        name='the-logout-is-dropped',
        path=GUARD,
        old="        Auth::guard('customers')->logoutCurrentDevice();",
        new='',
        test_file=TEST,
        filter=SLACK,
    ),
    # SURVIVES, MEASURED, AND RECORDED RATHER THAN CHASED. On the `customers` guard the provider IS
    # `App\Models\Customer`, so `! $x instanceof Customer` and `$x === null` cannot disagree on any
    # input these tests produce. The input that would separate them is `Auth::guard('customers')
    # ->setUser($nonCustomer)` -- a shape CLAUDE.md records elsewhere on the WEB guard -- and nothing
    # in the product does it on the shopper guard. Worth noting which way they differ: under the
    # mutant a `User` pushed onto the shopper guard would have `store_id` (absent on `users`) read as
    # null, mismatch, and be logged out -- i.e. the mutant is STRICTER, not weaker. The clause is
    # kept as written because acting on principals this control was not designed for is scope creep
    # on an authentication path, and because `instanceof` is the fail-closed reading of "is this a
    # shopper". Not weakened to make the mutant die.
    Mutation(
        name='the-customer-class-check-admits-anything',
        path=GUARD,
        old="""        if (! $customer instanceof Customer) {
            return $response;
        }""",
        new="""        if ($customer === null) {
            return $response;
        }""",
        test_file=TEST,
        filter=GITHUB,
    ),

    # ---- THE PRESERVATION ARMS: run the comparison backwards -----------------------------------
    # The input that separates "refuses an adoption" from "refuses everyone". Each arm is named
    # individually, because under this mutant the ADOPTION arms pass for the wrong reason and a
    # single filter would read as a kill.
    Mutation(
        name='the-comparison-runs-backwards-vs-google-preservation',
        path=GUARD,
        old='        if ($storeId !== null && (int) $customer->store_id === (int) $storeId) {',
        new='        if ($storeId !== null && (int) $customer->store_id !== (int) $storeId) {',
        test_file=TEST,
        filter=KEEP_GOOGLE,
    ),
    Mutation(
        name='the-comparison-runs-backwards-vs-new-shopper-preservation',
        path=GUARD,
        old='        if ($storeId !== null && (int) $customer->store_id === (int) $storeId) {',
        new='        if ($storeId !== null && (int) $customer->store_id !== (int) $storeId) {',
        test_file=TEST,
        filter=KEEP_NEW,
    ),
    Mutation(
        name='the-comparison-runs-backwards-vs-slack-preservation',
        path=GUARD,
        old='        if ($storeId !== null && (int) $customer->store_id === (int) $storeId) {',
        new='        if ($storeId !== null && (int) $customer->store_id !== (int) $storeId) {',
        test_file=TEST,
        filter=KEEP_SLACK,
    ),

    # ---- F1: THE BYPASS AN INDEPENDENT REVIEW FOUND ------------------------------------------
    # Reverting the identity test to the presence test is the pre-review code exactly. It must
    # redden the already-signed-in case -- and NOTHING ELSE IN THE FILE CAN SEE IT, which is why
    # that case had to be written: every other case starts with nobody on the shopper guard, so
    # `$before` is null and the clause is never reached.
    Mutation(
        name='F1-identity-test-reverted-to-presence',
        path=GUARD,
        old='        if ($after === null || (string) $after === (string) $before) {',
        new='        if ($before !== null) {',
        test_file=TEST,
        filter='test_an_already_signed_in_shopper_cannot_be_adopted_by_another_stores_button',
    ),
    # And the control: the same revert must leave the ORIGINAL google case green, which is the
    # measurement that the old clause was invisible to the suite rather than merely weak.
    Mutation(
        name='F1-the-revert-is-invisible-to-the-original-case',
        path=GUARD,
        old='        if ($after === null || (string) $after === (string) $before) {',
        new='        if ($before !== null) {',
        test_file=TEST,
        filter=GOOGLE,
    ),

    # ---- F2: fail open on an unknown slug ----------------------------------------------------
    Mutation(
        name='F2-an-unknown-slug-fails-open-again',
        path=GUARD,
        old='        if ($storeId !== null && (int) $customer->store_id === (int) $storeId) {',
        new='        if ($storeId === null || (int) $customer->store_id === (int) $storeId) {',
        test_file=TEST,
        filter='test_slack_fails_closed_when_the_route_slug_names_no_store',
    ),
    # And the slug rule cannot be simplified to a raw parameter read -- 45 of 126 `{slug}` routes
    # do not carry a STORE slug, so a raw read would make the control act on panel pages.
    Mutation(
        name='F2-the-slug-rule-is-simplified-to-a-raw-read',
        path=GUARD,
        old="""        $slug = $route->parameter('storeSlug');

        if (! is_string($slug) || $slug === '') {
            $segments = explode('/', ltrim($route->uri(), '/'));

            if (($segments[0] ?? '') === 'api') {
                array_shift($segments);
            }

            $slug = in_array($segments[0] ?? '', ['{slug}', '{slug?}'], true)
                ? $route->parameter('slug')
                : null;
        }""",
        new="""        $slug = $route->parameter('storeSlug') ?? $route->parameter('slug');""",
        test_file=TEST,
        filter='test_the_slug_rule_agrees_with_the_project_helper',
    ),

    # ---- the two behavioural one-liners the review also found --------------------------------
    Mutation(
        name='the-modules-success-flash-survives-the-refusal',
        path=GUARD,
        old="        $request->session()->forget('success');",
        new='',
        test_file=TEST,
        filter=SLACK,
    ),
    Mutation(
        name='the-control-writes-to-the-foreign-tenants-row',
        path=GUARD,
        old="        Auth::guard('customers')->logoutCurrentDevice();",
        new="        Auth::guard('customers')->logout();",
        test_file=TEST,
        filter=GOOGLE,
    ),

    # ---- the premise that the module code is really reached ------------------------------------
    # `assertReachedTheLookup()` exists because the GitHub case passed vacuously on a wrong settings
    # key. Breaking the key again must redden it, or that premise is decoration.
    Mutation(
        name='premise-a-wrong-settings-key-is-caught',
        path=TEST,
        old="            'Github_client_secret_key' => 'secret',",
        new="            'Github_client_secret' => 'secret',",
        test_file=TEST,
        filter=GITHUB,
    ),
    # And the premise that the module is LOADED at all -- the `add_on_managers` blindness CLAUDE.md
    # names. Without the route file the route is absent and the drive is a 404.
    Mutation(
        name='premise-the-module-route-file-is-not-required',
        path=TEST,
        old="        require base_path('packages/workdo/' . $module . '/src/routes/web.php');",
        new='',
        test_file=TEST,
        filter=SLACK,
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
