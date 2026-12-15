<?php

namespace App\Http\Controllers;

use App\Services\WorkspacePreferences;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * P02-G5 — the employee records one workspace UI choice.
 *
 * TWO INPUTS AND BOTH ARE CLOSED VOCABULARIES. The request carries a preference `name` and a
 * `value`, and nothing else: no user id, no store id. `WorkspacePreferences` derives the principal
 * from `auth()` and the store from `getCurrentStore()`, and refuses any name or value outside
 * `VOCABULARY`. So the worst a caller can do with this endpoint is set their own rail to one of two
 * states in their own session.
 *
 * NO PERMISSION MIDDLEWARE, for the same reason `MerchantPageShortcutController` carries none and
 * then one weaker: there is nothing here to be permitted to. The value is the caller's own UI
 * choice, it is stored in the caller's own session, it discloses nothing and it affects no other
 * principal. A route-level permission would only answer the question "may this employee use the
 * panel at all", which the `auth` middleware already answers.
 *
 * POST, because it changes state. A state-changing GET is reachable from a third-party `<img>` and
 * by link prefetching — F12 and F14 on this phase's ledger.
 *
 * AND IT ANSWERS 200 WITH A BODY RATHER THAN A REDIRECT, because the only caller is `fetch()` in
 * `public/js/store-syria-nav.js`. A refusal is a real status (403/409) so the script can tell "not
 * stored" from "stored", and the rail still works without it: the class toggle is `dash.js`'s and
 * the device's `localStorage` is written whatever this endpoint answers. A preference that fails to
 * persist is a degraded preference, never a broken page.
 */
class MerchantWorkspacePreferenceController extends Controller
{
    public function store(Request $request, WorkspacePreferences $preferences): JsonResponse
    {
        $outcome = $preferences->set(
            (string) $request->input('name', ''),
            $request->input('value') === null ? null : (string) $request->input('value')
        );

        if ($outcome === WorkspacePreferences::REFUSED) {
            return response()->json([
                'status' => 0,
                'message' => __('That is not a workspace preference this screen can save.'),
            ], 403);
        }

        if ($outcome === WorkspacePreferences::NO_STORE) {
            return response()->json([
                'status' => 0,
                'message' => __('No store is selected, so your workspace preference was not saved.'),
            ], 409);
        }

        return response()->json([
            'status' => 1,
            'message' => __('Your workspace preference was saved.'),
        ]);
    }
}
