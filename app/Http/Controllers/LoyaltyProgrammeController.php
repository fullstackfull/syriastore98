<?php

namespace App\Http\Controllers;

use App\Services\MarketingScreenAccess;
use App\Support\Loyalty\LoyaltyBalance;
use App\Support\Loyalty\LoyaltyProgramme;
use App\Support\Tenancy\OperatorStoreSelection;
use Illuminate\Http\Request;

/**
 * `MKT-005` — «نقاط ولاء». THE MERCHANT'S LOYALTY RULES AND WHAT THE PROGRAMME HAS DONE.
 * =================================================================================================
 *
 * {@see LoyaltyProgramme} owns every rule, every figure and the one-authority invariant; this
 * handler is the door and the form. No figure is computed here, so this screen and a shopper's own
 * panel cannot disagree — the mistake this project keeps finding when a controller counts rows its
 * own way.
 *
 * THE DOOR IS `MarketingScreenAccess::refusal()`, the shared predicate, operator-first, on
 * `Manage Loyalty` — a name of its own and not the section's `Manage Marketing`, for the reason
 * `ReferralProgrammeController` records: the marketing overview filters its tiles by permission and
 * `Manage Marketing` gates the overview itself, so a tile asking for it is visible to everybody who
 * can reach the page and the overview's honest empty state becomes unreachable. That mistake has
 * been made twice in this lane; it is not made a third time.
 *
 * THE WRITE IS ALL-OR-NOTHING AND EVERY FIELD IS BOUNDED. These rules decide what a shopper earns
 * and what a redemption is worth, so an out-of-range value is money: a validator that let one field
 * through while refusing another would leave the programme in a state the merchant did not choose
 * and could not see. {@see LoyaltyProgramme} clamps on READ as well, because a `settings` row can
 * be written by a console command or a seeder that never passed through this validator.
 */
class LoyaltyProgrammeController extends Controller
{
    private const PERMISSION = 'Manage Loyalty';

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

        return view('marketing.loyalty.index', [
            'storeId' => $resolved,
            'programme' => LoyaltyProgramme::forStore($resolved),
            'summary' => LoyaltyProgramme::summaryFor($resolved),
            /*
             * THE VENDORED MODULE'S PRESENCE IS PART OF THE ANSWER AND NOT A DETAIL. Where its
             * balance column exists it is the authority and this programme refuses to switch on, so
             * a merchant seeing a disabled form needs to be told WHY in words rather than left to
             * conclude the feature is broken.
             */
            'vendoredInstalled' => LoyaltyBalance::available(),
            'maxPointsPerUnit' => LoyaltyProgramme::MAX_POINTS_PER_UNIT,
            'maxPointValue' => LoyaltyProgramme::MAX_POINT_VALUE,
            'maxMinRedeem' => LoyaltyProgramme::MAX_MIN_REDEEM,
            'maxCouponDays' => LoyaltyProgramme::MAX_COUPON_DAYS,
        ]);
    }

    public function store(Request $request)
    {
        $resolved = $this->resolveStore();

        if (! is_int($resolved)) {
            return $resolved;
        }

        $validator = \Validator::make($request->all(), [
            'enabled' => 'nullable|in:1',
            'points_per_unit' => 'required|numeric|min:0|max:' . LoyaltyProgramme::MAX_POINTS_PER_UNIT,
            'point_value' => 'required|numeric|min:0|max:' . LoyaltyProgramme::MAX_POINT_VALUE,
            'min_redeem_points' => 'required|integer|min:1|max:' . LoyaltyProgramme::MAX_MIN_REDEEM,
            'max_order_share' => 'required|integer|min:1|max:100',
            'coupon_days' => 'required|integer|min:1|max:' . LoyaltyProgramme::MAX_COUPON_DAYS,
        ]);

        $validator->after(function ($validator) use ($request): void {
            /*
             * A PROGRAMME CANNOT BE SWITCHED ON AND REWARD NOTHING. Both of these pass every
             * field-level rule above — 0 is within every range — and together they produce a
             * programme that is "on" and pays nobody, which every surface then has to explain. The
             * refusal names the field a merchant has to change.
             */
            if ($request->input('enabled') !== '1') {
                return;
            }

            if ((float) $request->input('points_per_unit') <= 0) {
                $validator->errors()->add('points_per_unit',
                    __('A programme that is switched on has to earn points. Set how many points a customer earns per unit they spend.'));
            }

            if ((float) $request->input('point_value') <= 0) {
                $validator->errors()->add('point_value',
                    __('A programme that is switched on has to be worth something. Set what one point is worth.'));
            }
        });

        if ($validator->fails()) {
            return redirect()->route('marketing.loyalty.index')
                ->with('error', $validator->errors()->first());
        }

        if ($request->input('enabled') === '1' && LoyaltyBalance::available()) {
            /*
             * THE ONE-AUTHORITY INVARIANT, REFUSED AT THE DOOR AS WELL AS IN THE SERVICE.
             * `rewardsAnything()` would answer false anyway, so nothing would pay — but a merchant
             * who saved a form and saw "on" stored while nothing happened would have no way to find
             * out why. The refusal is the explanation.
             */
            return redirect()->route('marketing.loyalty.index')->with('error', __('The reward club point add-on is installed for this store and manages points itself, so this programme cannot be switched on as well.'));
        }

        LoyaltyProgramme::saveFor(
            $resolved,
            (int) (auth('web')->id() ?? 0),
            $request->input('enabled') === '1',
            (float) $request->input('points_per_unit'),
            (float) $request->input('point_value'),
            (int) $request->input('min_redeem_points'),
            (int) $request->input('max_order_share'),
            (int) $request->input('coupon_days'),
        );

        return redirect()->route('marketing.loyalty.index')
            ->with('success', __('Your loyalty rules have been saved.'));
    }
}
