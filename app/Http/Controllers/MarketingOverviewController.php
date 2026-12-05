<?php

namespace App\Http\Controllers;

use App\Support\Marketing\MarketingSection;

/**
 * `MKT-001` (c) — THE MARKETING SECTION'S LANDING PAGE.
 *
 * Before this, `CompanyMenuListener` registered `marketing` with `'route' => ''`: the sidebar
 * parent was a container with nowhere to go, so a merchant had to already know which of seven
 * children they wanted. This is the page that answers "marketing".
 *
 * IT ROUTES AND IT DOES NOT MEASURE, which is a scope line and not a shortcut. `MKT-001`'s clause
 * (d) — rate figures on this surface — is recorded in the decision register because the figures
 * *"need a definition first"*, and `PHASE-05-METRIC-DEFINITIONS.md` exists so that a number is not
 * shown before anybody has said what it means. So there is no arithmetic here and no query: the
 * whole handler is a permission question and a list.
 *
 * NOTHING IS READ FROM THE REQUEST. There is no identifier, no filter and no store parameter, so
 * the handler shape CLAUDE.md calls the most productive defect in this codebase — *"authenticate a
 * principal, then act entirely on request input"* — has nothing to act on. The store is never
 * consulted at all; {@see MarketingSection::permitsOverview()} refuses a principal with no store in
 * scope through the shared predicate, which is `GAP-223(b)`'s refusal rather than store 1.
 *
 * THE REFUSAL GOES TO `dashboard` AND NOT `back()`. `CustomerSegmentController::resolveStore()`
 * records why: *"`back()` on a refused GET resolves to this handler and loops."*
 */
class MarketingOverviewController extends Controller
{
    public function index()
    {
        $user = auth('web')->user();

        if ($refusal = MarketingSection::permitsOverview($user)) {
            return redirect()->route('dashboard')->with('error', __($refusal));
        }

        return view('marketing.overview', [
            /*
             * ONLY WHAT THIS PRINCIPAL CAN OPEN. The alternative -- render all seven and grey out
             * the rest -- was rejected for the reason `_analytics_link` gives for direction (a): a
             * refused principal is shown nothing rather than a link to a refusal. A greyed tile is
             * also a disclosure, telling a delegated staff member exactly which capabilities the
             * store has that they may not touch.
             */
            'capabilities' => MarketingSection::visibleFor($user),
        ]);
    }
}
