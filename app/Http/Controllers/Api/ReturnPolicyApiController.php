<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\ReturnWindowPolicy;
use App\Services\StoreSettingsAccess;
use App\Support\Api\AdminApiStore;
use App\Support\Api\StockHoldPayload;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `RET-02` — THE RETURN WINDOW, READ ON A PHONE.  OWNER DECISION 10, 2026-12-05.  `P04-RET-02`.
 * =================================================================================================
 *
 * The merchant web panel configures the return window through
 * {@see \App\Http\Controllers\ReturnPolicySettingController::update()} — one field, in the Refund tab
 * of the Settings screen. The admin API had NO door onto that figure at all, so the shipped Flutter
 * app could neither show a merchant their configured window nor tell them which reasons the window
 * can never bound. This is that door, and it is READ ONLY — the write stays on the web panel, where
 * its validator and its on-screen statutory notice already live.
 *
 * -------------------------------------------------------------------------------------------------
 * ONE AUTHORITY, READ A SECOND TIME — NO SECOND RULE INVENTED HERE
 * -------------------------------------------------------------------------------------------------
 *
 * Every figure comes from {@see ReturnWindowPolicy}, the SAME service the storefront refund gate and
 * the merchant panel read. `window_days` is `configuredDaysFor($storeId)` — the one place the
 * fallback-to-default is decided, so an unusable stored value answers the authorised default here
 * exactly as it does at the gate, rather than a second parse drifting from it. The ceiling, the
 * default, the basis, the terms version and the protected-reason set are the service's own constants,
 * emitted so the app can render the window and its statutory carve-out without a second copy of the
 * vocabulary. `PROTECTED_REASONS` is three keys of `OrderRefund::RefundReason()` verbatim; a
 * `ReturnWindowPolicyTest` case already pins that they stay reachable, so the app shows the real
 * reasons a window cannot remove.
 *
 * -------------------------------------------------------------------------------------------------
 * READ ONLY, AND NO MONEY TRAVELS
 * -------------------------------------------------------------------------------------------------
 *
 * A return window is a NUMBER OF DAYS and a policy, never an amount. No order total, price or currency
 * is read or emitted, and this door writes nothing. `configuredDaysFor()` is a settings read, not an
 * order read, so it discloses nothing about any individual order.
 *
 * -------------------------------------------------------------------------------------------------
 * AUTHORIZATION: `StoreSettingsAccess::permits()`, THE SAME GATE AS THE PANEL IT MIRRORS
 * -------------------------------------------------------------------------------------------------
 *
 *   1. THE PLATFORM OPERATOR FIRST — `isAbleTo()` alone refuses them under `permissions_as_gates => false`.
 *   2. THE TENANT OWNER (`creatorId() === id`), the service's own second limb.
 *   3. `Manage Setting`, the ability behind the Settings menu entry this panel lives under.
 *
 * This is the web twin's gate called DIRECTLY ({@see StoreSettingsAccess::permits()}) rather than
 * reproduced, and it is deliberately STORE-UNAWARE — which is faithful parity here, because the web
 * twin itself is store-unaware (it gates on `permits(Auth::user())` with no store argument and resolves
 * the store only afterwards through `getCurrentStore()`). That is the OPPOSITE of the `ORD-009`
 * follow-up door, whose web twin gates store-scoped and whose API twin therefore must too: the rule is
 * to mirror EACH web twin's own gate, not to apply one convention to every door. So the permission is
 * checked FIRST, exactly as the web twin orders it, and the store is resolved after.
 *
 * **`custom.auth` IS NOT THE GATE** (a `Customer`/`DeliveryBoy` token passes it with `auth('web')`
 * null), and **NEVER A 401** — every refusal is HTTP 200 + `status: 0` keyed on `data.outcome`.
 * The store comes from {@see AdminApiStore::forPrincipal()}, never request input; a principal for whom
 * no store resolves is refused with `no_store` rather than served a null-store figure, the same reason
 * the web twin refuses an unresolved store.
 *
 * @see \App\Http\Controllers\ReturnPolicySettingController::update()  the web twin this mirrors
 * @see \App\Services\ReturnWindowPolicy                               the one policy authority
 */
class ReturnPolicyApiController extends Controller
{
    use ApiResponser;

    private const OUTCOME_NOT_AUTHORISED = 'not_authorised';
    private const OUTCOME_NO_STORE = 'no_store';

    private const REFUSED_NOT_AUTHORISED = 'You do not have permission to view the return policy.';
    private const REFUSED_NO_STORE = 'Choose a store first.';

    /**
     * `GET api/admin/return-policy` — the store's configured return window and its statutory carve-out.
     *
     *     store_id   optional; selects among the PRINCIPAL's own stores only {@see AdminApiStore}.
     *     lang       optional; the language of any refusal phrase.
     *
     * READ ONLY.
     */
    public function index(Request $request): JsonResponse
    {
        $principal = auth('web')->user();

        if (! $principal instanceof User) {
            return $this->refuse($request, null, self::OUTCOME_NOT_AUTHORISED, self::REFUSED_NOT_AUTHORISED);
        }

        // THE PERMISSION FIRST, then the store — the web twin's own order. `StoreSettingsAccess::permits()`
        // is store-UNAWARE, so there is no store id it needs in hand, and the web panel gates on exactly
        // this with no store argument. Mirroring that order keeps the two surfaces admitting the same
        // callers.
        if (! StoreSettingsAccess::permits($principal)) {
            return $this->refuse($request, $principal, self::OUTCOME_NOT_AUTHORISED, self::REFUSED_NOT_AUTHORISED);
        }

        $storeId = AdminApiStore::forPrincipal($request, $principal);

        if ($storeId === null) {
            return $this->refuse($request, $principal, self::OUTCOME_NO_STORE, self::REFUSED_NO_STORE);
        }

        $locale = AdminApiStore::locale($request, $principal);

        return $this->success([
            // The figure the web panel stores and the refund gate enforces, with the authorised
            // fallback already applied by the one authority.
            'window_days' => ReturnWindowPolicy::configuredDaysFor($storeId),
            'default_window_days' => ReturnWindowPolicy::DEFAULT_WINDOW_DAYS,
            'max_window_days' => ReturnWindowPolicy::MAX_WINDOW_DAYS,
            'basis' => ReturnWindowPolicy::BASIS_CONFIRMED_DELIVERY,
            'terms_version' => ReturnWindowPolicy::TERMS_VERSION,
            // The reasons a window can never bound — defective, incorrect or misdescribed goods — as the
            // exact stored strings the shopper's refund form posts, so the app shows the real carve-out.
            'protected_reasons' => ReturnWindowPolicy::PROTECTED_REASONS,
            'store_id' => $storeId,
            'locale' => $locale,
        ], 'return_policy');
    }

    private function refuse(Request $request, ?User $principal, string $outcome, string $phrase): JsonResponse
    {
        return $this->error(
            ['outcome' => $outcome],
            StockHoldPayload::phraseFor($phrase, AdminApiStore::locale($request, $principal))
        );
    }
}
