<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Support\Api\AdminApiStore;
use App\Support\Api\StockHoldPayload;
use App\Support\Referrals\ReferralProgramme;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `MKT-005(a)` — THE MERCHANT'S REFERRAL PROGRAMME ON A PHONE, READ-ONLY.
 * =================================================================================================
 *
 * The merchant web panel has had the referral screen since `MKT-005`
 * ({@see \App\Http\Controllers\ReferralProgrammeController::index()}): the rule the merchant's plan
 * sets (the commission percentage and the payout threshold) and a summary of what the programme has
 * done (how many customers hold a referral code, how many signed up with one, how many rewards were
 * granted and how much, and how many were reversed). The admin API had NO door and the admin app NO
 * screen, so a merchant away from a desk could not SEE whether their referral programme was paying.
 * This is that door — the sibling of {@see LoyaltyProgrammeApiController}, built the same way.
 *
 * It computes NOTHING of its own. Every figure comes from {@see ReferralProgramme::summaryFor()}, the
 * SAME authority the web screen reads, so this screen and the web screen cannot disagree — the
 * one-authority invariant the programme was built around. No new business rule and no monetary
 * semantics are introduced here.
 *
 * -------------------------------------------------------------------------------------------------
 * READ ONLY, SUMMARY ONLY — NO LEDGER ROW AND NO MONEY FLOAT TRAVELS
 * -------------------------------------------------------------------------------------------------
 *
 * This is the READ half and it cannot change the rule (the rule lives in the vendored-owned
 * `affiliate_settings`, which the web screen itself only REPORTS — a second writer is the
 * two-authorities drift `ReferralRewards` refuses). The web twin also lists the recent reward ROWS;
 * this door DELIBERATELY DOES NOT, the same decision {@see LoyaltyProgrammeApiController} took: a
 * ledger row carries a money amount and is customer-adjacent, and this door's contract is the
 * programme's SHAPE and its TOTALS, nothing customer-identifying. A merchant reads the per-reward
 * detail on the web. The two money-adjacent figures that DO travel — the payout threshold (the
 * merchant's own stored rule) and the total granted (an aggregate of their own ledger, exactly as
 * the web screen presents it) — are quoted to the minor unit as STRINGS, so no float reaches the
 * client and a money-key census over the body finds nothing.
 *
 * It takes NO id of any kind from the request. The only inputs are `store_id` (which selects among
 * the PRINCIPAL's own stores only, {@see AdminApiStore::forPrincipal()}) and `lang`.
 *
 * -------------------------------------------------------------------------------------------------
 * THE AUTHORIZATION MIRRORS THE WEB TWIN EXACTLY — AND HAS NO TENANT-OWNER PASS, BY OWNER DECISION
 * -------------------------------------------------------------------------------------------------
 *
 * The web door gates on {@see \App\Services\MarketingScreenAccess::refusal()}, operator-first then
 * `isAbleTo('Manage Referrals')` with **no** `creatorId() === id` tenant-owner pass — the same owner
 * decision {@see LoyaltyProgrammeApiController}'s docblock records (admitting a marketing screen's
 * owner would make configuring more permissive than seeing). So this door carries NO tenant-owner
 * limb; adding one would make the API more permissive than the web screen it mirrors.
 *
 *   1. **OPERATOR FIRST.** `permissions_as_gates => false`, so `isAbleTo()` ALONE refuses the
 *      platform operator; {@see UserPolicy::isOperator()} decides them by the `users.type` string.
 *      {@see AdminApiStore::forPrincipal()} refuses an operator who NAMED no store (→ `no_store`),
 *      never store 1 by a literal.
 *   2. **THEN `Manage Referrals`**, the web twin's permission and nothing broader.
 *
 * **`custom.auth` IS NOT THE GATE.** A `Customer`'s and a `DeliveryBoy`'s token both PASS it while
 * `auth('web')` stays null, so a non-`User` principal is refused before any store or figure resolves.
 *
 * **NEVER A 401 ON ANY PATH** (the shipped app force-clears its session on one). Every refusal is
 * HTTP 200 + `status: 0` keyed on `data.outcome`, translated into the MERCHANT's language through
 * {@see StockHoldPayload::phraseFor()} with {@see AdminApiStore::locale()}.
 *
 * @see \App\Http\Controllers\ReferralProgrammeController::index()  the web twin this mirrors
 * @see \App\Support\Referrals\ReferralProgramme                    the one authority for every figure
 * @see \App\Http\Controllers\Api\LoyaltyProgrammeApiController      the sibling built the same way
 */
class ReferralProgrammeApiController extends Controller
{
    use ApiResponser;

    /** The permission the web twin requires. No tenant-owner pass — see the class docblock. */
    public const PERMISSION = 'Manage Referrals';

    private const OUTCOME_NOT_AUTHORISED = 'not_authorised';
    private const OUTCOME_NO_STORE = 'no_store';

    private const REFUSED_NOT_AUTHORISED = 'You do not have permission to view the referral programme.';
    private const REFUSED_NO_STORE = 'Choose a store first.';

    /**
     * `GET api/admin/referral-programme` — the store's referral rule and performance summary.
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

        /* Operator-first, then the permission — and NO tenant-owner pass, mirroring the web
           MarketingScreenAccess exactly (an owner decision; see the class docblock). */
        $isOperator = UserPolicy::isOperator($principal);

        if (! $isOperator && ! $principal->isAbleTo(self::PERMISSION)) {
            return $this->refuse($request, $principal, self::OUTCOME_NOT_AUTHORISED, self::REFUSED_NOT_AUTHORISED);
        }

        $storeId = AdminApiStore::forPrincipal($request, $principal);

        if ($storeId === null) {
            return $this->refuse($request, $principal, self::OUTCOME_NO_STORE, self::REFUSED_NO_STORE);
        }

        $summary = ReferralProgramme::summaryFor($storeId);

        return $this->success([
            'programme' => [
                /* The rule the plan sets, REPORTED (the merchant cannot edit it here — it lives in
                   the vendored `affiliate_settings`). */
                'configured_on' => (bool) $summary['enabled'],
                /* A percentage, not a currency amount — kept a number like loyalty's points_per_unit. */
                'percentage' => $summary['percentage'] === null ? null : round((float) $summary['percentage'], 2),
                /* Money: the payout threshold, the merchant's own stored rule, as a string. */
                'minimum_payout' => $summary['minimum_payout'] === null
                    ? null
                    : $this->money((float) $summary['minimum_payout']),
            ],
            'summary' => [
                'referrers' => (int) $summary['referrers'],
                'referred' => (int) $summary['referred'],
                'rewards' => (int) $summary['rewards'],
                /* Money: the total granted, an aggregate of the merchant's own ledger, as a string. */
                'granted' => $this->money((float) $summary['granted']),
                /* The granted figure is a capped scan; the app says so in words when this is true. */
                'granted_is_partial' => (bool) $summary['granted_is_partial'],
                'reversals' => (int) $summary['reversals'],
            ],
            /* WHY a disabled programme is disabled, so the app can say it in words rather than
               leaving the merchant to conclude the feature is broken. */
            'substrate_available' => (bool) $summary['substrate'],
            'availability' => $this->availability($summary),
        ], 'referral programme');
    }

    /**
     * A one-word state the app branches on, mirroring the web screen's own explanation:
     *   active       — the programme has a rule and is paying.
     *   unavailable  — the affiliate substrate is absent on this platform at all.
     *   off          — available, but no rule is configured (the plan does not carry it, or it is
     *                  switched off in the vendored editor).
     *
     * @param  array<string, mixed>  $summary
     */
    private function availability(array $summary): string
    {
        if ($summary['enabled']) {
            return 'active';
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
