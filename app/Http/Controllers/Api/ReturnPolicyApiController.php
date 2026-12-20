<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Setting;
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
 * -------------------------------------------------------------------------------------------------
 * THE WRITE DOOR, ADDED FOR FULL PARITY — `POST api/admin/return-policy`
 * -------------------------------------------------------------------------------------------------
 *
 * {@see update()} is the admin-API mirror of the web panel's own `POST return-policy.update`
 * ({@see \App\Http\Controllers\ReturnPolicySettingController::update()}). It invents NO new business
 * rule: the authorization is the SAME `StoreSettingsAccess::permits()` gate (store-unaware, checked
 * first, exactly as the web twin orders it), the validator is the web twin's own
 * `required|integer|min:0|max:` {@see ReturnWindowPolicy::MAX_WINDOW_DAYS} (0 is a legitimate window —
 * the delivery day itself), and the write is the same `Setting::updateOrCreate` keyed on
 * `(name, store_id)` that `GetValueByName()` reads back. It CANNOT remove a statutory right — the
 * protected-reason carve-out is a constant consulted before any window — and it CANNOT move an order
 * already placed, whose terms are snapshotted at creation; both are properties of the one authority,
 * not of this door. The success body is the SAME `return_policy` envelope the read door answers, read
 * back through `configuredDaysFor()` so the app adopts the authoritative figure (including the
 * fallback) rather than echoing the posted value. `ApiResponser::success()` stamps a `max_price => 0`
 * default on every SUCCESS envelope on this API (a refusal envelope, from `error()`, carries none); no
 * other money travels on either, because a window is a number of days.
 *
 * @see \App\Http\Controllers\ReturnPolicySettingController::update()  the web twin this mirrors
 * @see \App\Services\ReturnWindowPolicy                               the one policy authority
 */
class ReturnPolicyApiController extends Controller
{
    use ApiResponser;

    private const OUTCOME_NOT_AUTHORISED = 'not_authorised';
    private const OUTCOME_NO_STORE = 'no_store';
    private const OUTCOME_INVALID_WINDOW = 'invalid_window';
    private const OUTCOME_SAVED = 'saved';

    private const REFUSED_NOT_AUTHORISED = 'You do not have permission to view the return policy.';
    private const REFUSED_NOT_AUTHORISED_WRITE = 'You do not have permission to change the return policy.';
    private const REFUSED_NO_STORE = 'Choose a store first.';
    private const REFUSED_INVALID_WINDOW = 'Enter a return window between 0 and 365 days.';
    private const SAVED = 'Return policy saved.';

    /** The request field the web twin validates, mirrored here for parity. */
    private const FIELD = 'return_window_days';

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

        return $this->success($this->policyPayload($storeId, $locale), 'return_policy');
    }

    /**
     * `POST api/admin/return-policy` — set the store's return window.
     *
     *     return_window_days   required; integer 0..{@see ReturnWindowPolicy::MAX_WINDOW_DAYS}.
     *     store_id             optional; selects among the PRINCIPAL's own stores only {@see AdminApiStore}.
     *     lang                 optional; the language of any refusal phrase.
     *
     * The web twin's own gate, validator and writer, called — not reproduced. The success body is the
     * SAME envelope the read door answers, read back through the one authority so the fallback and the
     * ceiling are applied to what is returned, never the raw posted value.
     */
    public function update(Request $request): JsonResponse
    {
        $principal = auth('web')->user();

        if (! $principal instanceof User) {
            return $this->refuse($request, null, self::OUTCOME_NOT_AUTHORISED, self::REFUSED_NOT_AUTHORISED_WRITE);
        }

        // THE PERMISSION FIRST, store-UNAWARE — the web twin's own order and gate, so the write and the
        // read admit exactly the same callers.
        if (! StoreSettingsAccess::permits($principal)) {
            return $this->refuse($request, $principal, self::OUTCOME_NOT_AUTHORISED, self::REFUSED_NOT_AUTHORISED_WRITE);
        }

        $storeId = AdminApiStore::forPrincipal($request, $principal);

        if ($storeId === null) {
            // No store resolved. Refused rather than written with a null `store_id`: such a row is
            // readable by every store's `GetValueByName()`, so it would publish one merchant's window
            // to the whole platform — the web twin refuses here for the same reason.
            return $this->refuse($request, $principal, self::OUTCOME_NO_STORE, self::REFUSED_NO_STORE);
        }

        $locale = AdminApiStore::locale($request, $principal);

        // A RANGE, NOT `required` alone — the web twin's exact rule. 0 is a legitimate window (the
        // delivery day itself) and the ceiling is the service's own constant, so the form and the
        // reader cannot disagree about what is storable.
        $days = $this->validWindow($request->input(self::FIELD));

        if ($days === null) {
            return $this->refuse($request, $principal, self::OUTCOME_INVALID_WINDOW, self::REFUSED_INVALID_WINDOW);
        }

        // The same `updateOrCreate` keyed on (name, store_id) the web twin writes and
        // `configuredDaysFor()` reads back. Through Eloquent, so the model cache is flushed and the
        // read below sees the new figure. `store_id` is NEVER taken from the request body — only from
        // `AdminApiStore::forPrincipal()`, which resolves among the principal's own stores.
        Setting::updateOrCreate(
            ['name' => ReturnWindowPolicy::SETTING_NAME, 'store_id' => $storeId],
            ['value' => (string) $days, 'created_by' => (int) $principal->id]
        );

        // The read envelope, with `saved` on it so the app can flash a confirmation. The figure is read
        // back through the one authority, so the body carries what the gate will enforce.
        $payload = $this->policyPayload($storeId, $locale);
        $payload['outcome'] = self::OUTCOME_SAVED;
        $payload['message'] = StockHoldPayload::phraseFor(self::SAVED, $locale);

        return $this->success($payload, 'return_policy');
    }

    /**
     * The `return_policy` envelope both doors answer — the configured window with the authorised
     * fallback already applied, plus the service's own constants and the statutory carve-out.
     *
     * @return array<string, mixed>
     */
    private function policyPayload(int $storeId, string $locale): array
    {
        return [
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
        ];
    }

    /**
     * The posted window as an int in `0..MAX_WINDOW_DAYS`, or null if it is absent, non-integer or out
     * of range. This is the web twin's `required|integer|min:0|max:MAX` expressed as a parse: a decimal
     * string, a float, a negative or anything non-numeric answers null and the caller refuses — the
     * value is never clamped, because a silent clamp would store a figure the merchant did not choose.
     */
    private function validWindow($value): ?int
    {
        if (is_bool($value) || $value === null) {
            return null;
        }

        // Reject a float or a non-integer string outright (FILTER_VALIDATE_INT does), matching the
        // web validator's `integer` rule rather than PHP's lenient numeric cast.
        $days = filter_var(is_string($value) ? trim($value) : $value, FILTER_VALIDATE_INT);

        if ($days === false || $days < 0 || $days > ReturnWindowPolicy::MAX_WINDOW_DAYS) {
            return null;
        }

        return $days;
    }

    private function refuse(Request $request, ?User $principal, string $outcome, string $phrase): JsonResponse
    {
        return $this->error(
            ['outcome' => $outcome],
            StockHoldPayload::phraseFor($phrase, AdminApiStore::locale($request, $principal))
        );
    }
}
