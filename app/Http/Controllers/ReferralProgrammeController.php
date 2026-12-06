<?php

namespace App\Http\Controllers;

use App\Services\MarketingScreenAccess;
use App\Support\Referrals\ReferralProgramme;
use App\Support\Referrals\ReferralRewards;
use App\Support\Tenancy\OperatorStoreSelection;

/**
 * `MKT-005` — THE MERCHANT'S VIEW OF THEIR OWN REFERRAL PROGRAMME.
 * =================================================================================================
 *
 * The third missing piece of the journey. The money path is built and correct; the shopper now has
 * a link; and a merchant had no way to see whether any of it was happening. The vendored
 * `ProductAffiliate` module has its own screens, but they exist only where that module is in the
 * store owner's plan and they show the module's own reading of its own tables -- so a merchant
 * whose plan does not carry it has a referral programme that pays commission and reports nothing,
 * and one whose plan does carry it still has no first-party statement of what this application
 * granted and took back.
 *
 * IT IS READ-ONLY, AND THAT IS A DECISION. The RULE -- the percentage and the payout threshold --
 * lives in `affiliate_settings`, which is a vendored-owned table with a vendored editor. A second
 * writer for the same row is the "two authorities for the same rows" drift `ReferralRewards`'s
 * docblock refuses, and it would also let a merchant set a percentage that the module's own screen
 * then shows differently. So this screen REPORTS the rule and says plainly where it is set.
 *
 * THE DOOR IS `MarketingScreenAccess::refusal()`, the shared predicate, operator-first -- so the
 * question this handler asks is the question the marketing section's other screens answer, with
 * `Manage Referrals` as the capability.
 *
 * A NAME OF ITS OWN RATHER THAN THE SECTION'S `Manage Marketing`, AND THE FIRST ATTEMPT GOT THAT
 * WRONG WITH THE REASONING WRITTEN OUT BESIDE IT. The marketing overview filters its tiles by
 * permission, and `Manage Marketing` is what gates the overview itself, so a tile asking for it is
 * visible to everyone who can reach the page and the screen's honest empty state becomes
 * unreachable. `MarketingOverviewScreenTest` said so. The argument that "one such tile is harmless
 * because the campaign tile is still filterable" was the mistake: the empty state needs EVERY tile
 * to be filterable. The name is seeded in `Utility::addNewData()`'s `$companyNewPermission`, which
 * grants it to the merchant `admin` role on every login, so its arrival locks nobody out.
 *
 * NO FIGURE IS COMPUTED HERE. {@see ReferralProgramme::summaryFor()} owns every number, so the
 * screen and any later report cannot disagree -- the mistake this project keeps finding when a
 * controller counts rows its own way.
 */
class ReferralProgrammeController extends Controller
{
    private const PERMISSION = 'Manage Referrals';

    /** @return int|\Illuminate\Http\RedirectResponse the store, or the refusal */
    private function resolveStore()
    {
        $refusal = MarketingScreenAccess::refusal(auth('web')->user(), self::PERMISSION);

        if ($refusal !== null) {
            return redirect()->route('dashboard')->with('error', $refusal === MarketingScreenAccess::NO_STORE
                ? __('No store is selected.')
                : __('Permission denied.'));
        }

        $storeId = OperatorStoreSelection::reportStoreId();

        if ($storeId <= 0) {
            return redirect()->route('dashboard')->with('error', __('No store is selected.'));
        }

        return $storeId;
    }

    public function index()
    {
        $resolved = $this->resolveStore();

        if (! is_int($resolved)) {
            return $resolved;
        }

        return view('marketing.referrals.index', [
            'summary' => ReferralProgramme::summaryFor($resolved),
            'rewards' => ReferralProgramme::recentRewards($resolved, 20),
            'storeId' => $resolved,
            /*
             * THE REVERSAL ACTIONS, NAMED SO THE VIEW DOES NOT SPELL THEM. They are
             * `audit_logs.action` values owned by `ReferralRewards`; a copy in a Blade template is
             * a second place to keep them in step.
             */
            'reversedAction' => ReferralRewards::REVERSED,
            'shortfallAction' => ReferralRewards::SHORTFALL,
        ]);
    }
}
