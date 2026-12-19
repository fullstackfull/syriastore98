<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Support\Api\AdminApiStore;
use App\Support\Api\StockHoldPayload;
use App\Support\Loyalty\LoyaltyProgramme;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `MKT-005(a)` — THE MERCHANT'S LOYALTY PROGRAMME ON A PHONE, READ-ONLY.
 * =================================================================================================
 *
 * The merchant web panel has had the loyalty screen since `MKT-005`
 * ({@see \App\Http\Controllers\LoyaltyProgrammeController::index()}): the rules the merchant set
 * (how many points a unit of spend earns, what a point is worth, the redemption minimum, the share
 * cap and the coupon lifetime) and a summary of what the programme has done (members, points earned,
 * redeemed, reversed and outstanding, and how many redemptions). The admin API had NO door and the
 * admin app NO screen, so a merchant away from a desk could not SEE their own programme's rules or
 * how it was performing. This is that door.
 *
 * It computes NOTHING of its own. Every figure comes from {@see LoyaltyProgramme::forStore()} (the
 * rules) and {@see LoyaltyProgramme::summaryFor()} (the aggregates), the SAME authority the web
 * screen reads, so this screen and the web screen and a shopper's own panel cannot disagree — the
 * one-authority invariant the programme was built around. No new business rule and no monetary
 * semantics are introduced here.
 *
 * -------------------------------------------------------------------------------------------------
 * READ ONLY, AND THE ONLY MONEY IS A FIGURE THE WEB SCREEN ALREADY SHOWS THE SAME MERCHANT
 * -------------------------------------------------------------------------------------------------
 *
 * This is the READ half. It cannot switch the programme on or off, change any rule, grant, reverse
 * or redeem a point. The two money-adjacent figures it carries — the value of one point and the
 * money value of the outstanding balance — are the merchant's OWN stored rule and an aggregate of
 * their OWN ledger, exactly as the web screen presents them; they are quoted to the minor unit as
 * strings and reach only the authorised principal. No per-shopper balance and no ledger row travels
 * on this door: it is the programme's shape and its totals, nothing customer-identifying.
 *
 * It takes NO id of any kind from the request. The only inputs are `store_id` (which selects among
 * the PRINCIPAL's own stores only, {@see AdminApiStore::forPrincipal()}) and `lang`.
 *
 * -------------------------------------------------------------------------------------------------
 * THE AUTHORIZATION MIRRORS THE WEB TWIN EXACTLY — AND HAS NO TENANT-OWNER PASS, BY OWNER DECISION
 * -------------------------------------------------------------------------------------------------
 *
 * The web door gates on {@see \App\Services\MarketingScreenAccess::refusal()}, which is
 * operator-first then `isAbleTo('Manage Loyalty')` with **no** `creatorId() === id` tenant-owner
 * pass. That absence is deliberate and is an OWNER DECISION, recorded in `MarketingScreenAccess`'s
 * own docblock and pinned by `SavedViewPolicy` (admitting a marketing screen's owner would make
 * configuring more permissive than seeing). So unlike the inventory/pricing/shipping read doors,
 * this one carries NO tenant-owner limb — adding one would make the API more permissive than the web
 * screen it mirrors and silently reduce that decision.
 *
 *   1. **OPERATOR FIRST.** `permissions_as_gates => false`, so `isAbleTo()` ALONE refuses the
 *      platform operator; {@see UserPolicy::isOperator()} decides them by the `users.type` string.
 *      {@see AdminApiStore::forPrincipal()} refuses an operator who has NAMED no store (→ `no_store`),
 *      never store 1 by a literal — the same guard the web `MarketingScreenAccess` applies.
 *   2. **THEN `Manage Loyalty`**, the web twin's permission and nothing broader.
 *
 * **`custom.auth` IS NOT THE GATE.** A `Customer`'s and a `DeliveryBoy`'s token both PASS it while
 * `auth('web')` stays null, so a non-`User` principal is refused before any store or figure resolves.
 *
 * **NEVER A 401 ON ANY PATH** (the shipped app force-clears its session on one). Every refusal is
 * HTTP 200 + `status: 0` keyed on `data.outcome`, translated into the MERCHANT's language through
 * {@see StockHoldPayload::phraseFor()} with {@see AdminApiStore::locale()}.
 *
 * @see \App\Http\Controllers\LoyaltyProgrammeController::index()  the web twin this mirrors
 * @see \App\Support\Loyalty\LoyaltyProgramme                      the one authority for every figure
 */
class LoyaltyProgrammeApiController extends Controller
{
    use ApiResponser;

    /** The permission the web twin requires. No tenant-owner pass — see the class docblock. */
    public const PERMISSION = 'Manage Loyalty';

    private const OUTCOME_NOT_AUTHORISED = 'not_authorised';
    private const OUTCOME_NO_STORE = 'no_store';

    private const REFUSED_NOT_AUTHORISED = 'You do not have permission to view the loyalty programme.';
    private const REFUSED_NO_STORE = 'Choose a store first.';

    /**
     * `GET api/admin/loyalty-programme` — the store's loyalty rules and performance summary.
     *
     *     store_id   optional; selects among the PRINCIPAL's own stores only {@see AdminApiStore}.
     *     lang       optional; the language the refusal sentences come back in.
     *
     * READ ONLY. Reuses the web screen's authority; computes nothing of its own.
     */
    public function index(Request $request): JsonResponse
    {
        $principal = auth('web')->user();

        /* A non-`User` principal (a shopper's or driver's token through `custom.auth`) learns
           nothing: refused before any store or figure is resolved. */
        if (! $principal instanceof User) {
            return $this->refuse($request, null, self::OUTCOME_NOT_AUTHORISED, self::REFUSED_NOT_AUTHORISED);
        }

        /* Operator-first, then the permission — and NO tenant-owner pass, mirroring
           MarketingScreenAccess exactly (an owner decision; see the class docblock). */
        $isOperator = UserPolicy::isOperator($principal);

        if (! $isOperator && ! $principal->isAbleTo(self::PERMISSION)) {
            return $this->refuse($request, $principal, self::OUTCOME_NOT_AUTHORISED, self::REFUSED_NOT_AUTHORISED);
        }

        $storeId = AdminApiStore::forPrincipal($request, $principal);

        if ($storeId === null) {
            return $this->refuse($request, $principal, self::OUTCOME_NO_STORE, self::REFUSED_NO_STORE);
        }

        $programme = LoyaltyProgramme::forStore($storeId);
        $summary = LoyaltyProgramme::summaryFor($storeId);

        return $this->success([
            'programme' => [
                /* The toggle the merchant set, and whether the programme is ACTUALLY paying — the
                   two can differ (a programme switched on but earning 0 rewards nobody), so both
                   are published rather than collapsed. */
                'configured_on' => (bool) $programme->enabled,
                'rewards_anything' => (bool) $summary['enabled'],
                'points_per_unit' => round($programme->pointsPerUnit, 2),
                /* Money: what one point is worth. The merchant's own stored rule. */
                'point_value' => $this->money($programme->pointValue),
                'min_redeem_points' => (int) $programme->minRedeemPoints,
                'max_order_share' => (int) $programme->maxOrderSharePercent,
                'coupon_days' => (int) $programme->couponDays,
            ],
            'summary' => [
                'members' => (int) $summary['members'],
                'earned' => round((float) $summary['earned'], 2),
                'redeemed' => round((float) $summary['redeemed'], 2),
                'reversed' => round((float) $summary['reversed'], 2),
                'outstanding' => round((float) $summary['outstanding'], 2),
                /* Money: the outstanding points valued at the point rule. An aggregate of the
                   merchant's own ledger, as the web screen shows it. */
                'outstanding_value' => $this->money((float) $summary['outstanding_value']),
                'redemptions' => (int) $summary['redemptions'],
            ],
            /* WHY a disabled programme is disabled, so the app can say it in words rather than
               leaving the merchant to conclude the feature is broken. */
            'substrate_available' => (bool) $summary['substrate'],
            'vendored_installed' => (bool) $summary['vendored'],
            'availability' => $this->availability($summary),
        ], 'loyalty');
    }

    /**
     * A one-word state the app branches on, mirroring the web screen's own explanation:
     *   active             — the programme is on and paying.
     *   vendored_elsewhere — the reward-club add-on owns points for this store, so this programme
     *                        cannot switch on.
     *   unavailable        — the ledger substrate is absent on this platform at all.
     *   off                — available, but the merchant has not switched it on (or it rewards none).
     *
     * @param  array<string, mixed>  $summary
     */
    private function availability(array $summary): string
    {
        if ($summary['enabled']) {
            return 'active';
        }

        if ($summary['vendored']) {
            return 'vendored_elsewhere';
        }

        if (! $summary['substrate']) {
            return 'unavailable';
        }

        return 'off';
    }

    /** Money to the minor unit, as a string, so no float representation reaches the client. */
    private function money(float $value): string
    {
        return number_format(round($value, 2), 2, '.', '');
    }

    private function refuse(Request $request, ?User $principal, string $outcome, string $phrase): JsonResponse
    {
        return $this->error(
            ['outcome' => $outcome],
            StockHoldPayload::phraseFor($phrase, AdminApiStore::locale($request, $principal))
        );
    }
}
