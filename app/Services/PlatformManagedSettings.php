<?php

namespace App\Services;

use App\Models\User;

/**
 * Settings that belong to the PLATFORM, not to a store. `J182`.
 *
 * THE OWNER'S RULING, VERBATIM: "Storage infrastructure is platform-managed under the currently
 * approved architecture. Remove misleading merchant-facing infrastructure controls that have no
 * actual effect. Preserve existing stored files and platform storage settings. Do not expose
 * operator cloud credentials."
 *
 * WHY THE STORAGE TAB HAD NO EFFECT FOR A MERCHANT, measured rather than inferred:
 *
 *   `Utility::upload_file()` resolves the driver from `Setting::where('created_by', 1)` — the
 *   platform operator's own rows, with **no store predicate** — and pushes that row-set's
 *   `s3_*` / `wasabi_*` values into `config('filesystems.disks.*')` for the request.
 *   `jsonUpload_file()` and `helper.php`'s `getAdminAllSetting()`-fed twin do the same.
 *
 *   A merchant's `storage_setting` row is stamped with their OWN tenant root by
 *   `App\Services\SettingOwnership::keep()` (P1-SEC-67c), which exists precisely so that a
 *   merchant's row cannot enter that pool. So the row is written, stored, rendered back into the
 *   form — and read by nothing. Selecting "AWS S3" and typing a bucket moved no file.
 *
 * SO THE REMEDY IS A REMOVAL, NOT A REWIRING. Making the control work per store would be a new
 * architecture (per-tenant object storage, per-tenant credentials, a migration of existing
 * objects); the ruling says the architecture is platform-managed, so the control goes.
 *
 * THE SHAPE IS THE ONE P1-SEC-19 ALREADY USED FOR `chat_gpt_setting`, deliberately: operator
 * status is a string comparison on `users.type` (`CLAUDE.md` §1 — Laratrust has no super-admin
 * bypass here, so `isAbleTo()` alone REFUSES the operator and a permission is the wrong
 * instrument), the read answers **403 and never 401** because the shipped Flutter app forces a
 * logout on any 401, and the write answers a redirect with an error like its nine siblings.
 *
 * THE REFUSAL HAS ITS OWN MESSAGE, AND THAT IS NOT COSMETIC. `settingForm()` already answers 403
 * with `Permission denied.` for a principal who lacks `Manage Setting`, and `StorageSettings()`
 * already redirects with the same words. Sharing that message would make two opposite facts — "you
 * may not use the settings screen" and "nobody but the platform uses this tab" — indistinguishable
 * to a reader and to a test (`CLAUDE.md` §1: key a refusal assertion on the REASON).
 *
 * NOTHING HERE DELETES DATA. Rows a merchant saved before the removal stay exactly as they are:
 * they were never read and they are not read now, and deleting stored rows is an owner decision
 * about live data rather than part of removing a control.
 */
final class PlatformManagedSettings
{
    /**
     * The settings tabs whose values are platform infrastructure.
     *
     * A LIST, THOUGH IT HOLDS ONE ENTRY, because `settingForm()`'s dispatch is a chain of
     * `elseif ($tabType == '...')` limbs and the next infrastructure tab should join this constant
     * rather than copy the branch. `cache_setting` is deliberately NOT here: it is already
     * operator-only in the nav AND its handler writes no credential, so adding it would be an
     * unmeasured widening of a ruling that named storage.
     */
    public const TABS = ['storage_setting'];

    /** True for the platform operator, by the normalised `users.type` comparison used everywhere else. */
    public static function isPlatformOperator(?User $user): bool
    {
        return $user !== null && strtolower(trim((string) $user->type)) === 'super admin';
    }

    /** May this principal see or change platform infrastructure settings at all? */
    public static function permits(?User $user): bool
    {
        return self::isPlatformOperator($user);
    }

    /** The one sentence both refusals use, so they cannot drift apart. */
    public static function reason(): string
    {
        return __('Storage is managed by the platform.');
    }

    /**
     * The JSON refusal `settingForm()` returns, or null when the caller may have the panel.
     *
     * The body carries `data.content => null`, the same shape as every other refusal from that
     * method, so the caller's JavaScript renders nothing rather than `undefined`.
     */
    public static function refusalJson(?User $user): ?\Illuminate\Http\JsonResponse
    {
        if (self::permits($user)) {
            return null;
        }

        return response()->json([
            'is_success' => false,
            'msg' => self::reason(),
            'data' => ['content' => null],
        ], 403);
    }

    /** The redirect refusal a settings WRITER returns, or null when the caller may save. */
    public static function refusalBack(?User $user): ?\Illuminate\Http\RedirectResponse
    {
        if (self::permits($user)) {
            return null;
        }

        return redirect()->back()->with('error', self::reason());
    }
}
