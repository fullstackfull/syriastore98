#!/usr/bin/env python3
"""
MUTATION PROOF for `P2.5-E-02` / D-42.2's closure record.

This record's whole claim is "both halves were already delivered; here is what can be judged".
A test that only RESTATES existing code is the easiest kind to write vacuously, so every limb is
mutated in the direction that would make the claim false:

  - the gate stops being the existing policy, or stops asking the operator first (which, with
    `permissions_as_gates` false, locks the platform operator out of every store's settings);
  - authorization IS widened in one of the two named controllers -- the one thing D-42.2 forbade
    doing silently;
  - a tenant comparison is dropped from one id-taking method, which is the half that WAS a defect;
  - the report prose is emptied;
  - a fresh `routes/web.php:<n>` citation is added, which is how the one this change corrected got
    there in the first place.

Run from the repository root:  python3 tests/Support/bin/mutate-p25-e02-d422-closure.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

TEST = 'tests/Unit/Security/D422SettingsWriterAndReportTest.php'
POLICY = 'app/Services/StoreSettingsAccess.php'
WEBHOOK = 'app/Http/Controllers/WebhookController.php'
PIXEL = 'app/Http/Controllers/PixelFieldsController.php'

GATE = 'test_the_settings_gate_is_the_existing_policy_and_asks_the_operator_first'
WIDTH = 'test_neither_named_controller_had_its_authorization_widened_or_narrowed'
TENANT = 'test_every_id_taking_method_in_both_controllers_compares_the_store'
REPORT = 'test_the_report_d422_asked_for_still_states_its_three_findings'
CITATION = 'test_the_report_cites_declarations_rather_than_line_numbers'

MUTATIONS = [
    # ---- limb 1: the existing policy, operator first -----------------------------------------
    Mutation(
        name='a NEW permission model: the gate invents its own permission name',
        path=POLICY,
        old="    public const PERMISSION = 'Manage Setting';",
        new="    public const PERMISSION = 'Manage Integration Settings';",
        test_file=TEST,
        filter=GATE,
    ),
    Mutation(
        name='the gate asks the permission BEFORE the operator, locking the operator out',
        path=POLICY,
        old="""        if (strtolower(trim((string) $user->type)) === 'super admin') {
            return true;
        }

        if ((int) $user->creatorId() === (int) $user->id) {
            return true;
        }

        return $user->isAbleTo(self::PERMISSION);""",
        new="""        if ($user->isAbleTo(self::PERMISSION)) {
            return true;
        }

        if ((int) $user->creatorId() === (int) $user->id) {
            return true;
        }

        return strtolower(trim((string) $user->type)) === 'super admin';""",
        test_file=TEST,
        filter=GATE,
    ),
    Mutation(
        name='the two settings permissions collapse into one, handing the SMTP password to a store-setting role',
        path=POLICY,
        old="    public const STORE_PERMISSION = 'Manage Store Setting';",
        new="    public const STORE_PERMISSION = 'Manage Setting';",
        test_file=TEST,
        filter=GATE,
    ),

    # ---- limb 2: authorization width ----------------------------------------------------------
    Mutation(
        name='authorization is WIDENED in WebhookController (the thing D-42.2 forbade silently)',
        path=WEBHOOK,
        old='    public function create()\n    {\n        return view(\'webhook.create\');',
        new='    public function create()\n    {\n        abort_unless(auth()->user()->isAbleTo(\'Manage Setting\'), 403);\n        return view(\'webhook.create\');',
        test_file=TEST,
        filter=WIDTH,
    ),
    Mutation(
        name='authorization is widened in PixelFieldsController',
        path=PIXEL,
        old='        $pixel_plateforms = Utility::pixel_plateforms();\n        return view(\'pixel.create\',compact(\'store_settings\',\'pixel_plateforms\'));',
        new='        $pixel_plateforms = Utility::pixel_plateforms();\n        abort_unless(Auth::user()->isAbleTo(\'business pixel settings\'), 403);\n        return view(\'pixel.create\',compact(\'store_settings\',\'pixel_plateforms\'));',
        test_file=TEST,
        filter=WIDTH,
    ),

    # ---- limb 3: the tenant comparison, the half that WAS a defect ---------------------------
    Mutation(
        name="WebhookController::update() stops comparing the store (a bare id rewrites any tenant's row)",
        path=WEBHOOK,
        old="$webhook = Webhook::where('id', $id)->where('store_id', $store->id)->first();",
        new="$webhook = Webhook::where('id', $id)->first();",
        test_file=TEST,
        filter=TENANT,
    ),
    Mutation(
        name='PixelFieldsController::edit() stops comparing the store',
        path=PIXEL,
        old="""        $pixelFields = PixelFields::find($id);

        // P2.5-PKG-B. This read was completely unguarded: any authenticated web principal could
        // open any store's pixel settings and read its third-party tracking id. 404 for a foreign
        // or absent row, so the two are indistinguishable and the response is not an existence
        // oracle.
        if (! $this->callerOwnsPixel($pixelFields)) {
            abort(404);
        }
""",
        new="""        $pixelFields = PixelFields::find($id);
""",
        test_file=TEST,
        filter=TENANT,
    ),

    # ---- limb 4: the report prose -------------------------------------------------------------
    Mutation(
        name='the report drops the residual gap it names rather than leaves implicit',
        path=PIXEL,
        old='any principal INSIDE the tenant',
        new='some principals',
        test_file=TEST,
        filter=REPORT,
    ),
    Mutation(
        name='the report drops the correction the tenant-authz review forced',
        path=PIXEL,
        old='AN EARLIER VERSION OF THIS COMMENT SAID NO PIXEL PERMISSION EXISTS',
        new='A pixel permission exists',
        test_file=TEST,
        filter=REPORT,
    ),
    Mutation(
        name='the WebhookController half of the report loses its label',
        path=WEBHOOK,
        # A UNIQUE ANCHOR: `P1-SEC-33` appears three times in that controller.
        old='// P1-SEC-33: only the caller\'s own store\'s webhook',
        new='// an earlier fix: only the caller\'s own store\'s webhook',
        test_file=TEST,
        filter=REPORT,
    ),

    # ---- limb 5: the citation ------------------------------------------------------------------
    Mutation(
        name='a fresh line citation is added, which is how the stale one got there',
        path=PIXEL,
        old='     * worth stating. `Route::resource(',
        new='     * worth stating (routes/web.php:766). `Route::resource(',
        test_file=TEST,
        filter=CITATION,
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
