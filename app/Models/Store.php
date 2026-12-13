<?php

namespace App\Models;

use GeneaLabs\LaravelModelCaching\Traits\Cachable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class Store extends Model
{
    use HasFactory, Cachable;

    /**
     * SLUGS A MERCHANT'S STORE MAY NOT TAKE. PHASE 03 M5/M6.
     * =============================================================================================
     *
     * `routes/web.php` declares the platform's own public pages under `/platform/...` BEFORE it
     * requires `routes/customer.php`, so those declarations win every collision with the
     * storefront's `{storeSlug?}/...` patterns. That precedence is what keeps the company website
     * reachable. The cost is the mirror case: a store whose slug really is `platform` would be
     * shadowed on the paths the platform owns, and -- worse -- would still answer on the ones it
     * does NOT own. `routes/customer.php` declares `{storeSlug?}/login` and `{storeSlug?}/register`,
     * so that merchant's CUSTOMER SIGN-IN AND REGISTRATION FORMS would be served at
     * `/platform/login` and `/platform/register`, which a visitor reads as the platform's own.
     * That is a brand-impersonation surface reachable by an ordinary merchant.
     *
     * THERE ARE FOUR WRITERS OF `stores.slug`, AND THE COUNT HAS BEEN WRONG TWICE -- BOTH TIMES LOW,
     * BOTH TIMES FOUND BY SOMEBODY ELSE. A comment in `User::slugs()` first called itself the single
     * mint; an independent review of M5 found two more and this paragraph then said THREE. A writer
     * census for `P1-SEC-99` (2026-12-13) measured a fourth. THE WRITER SET IS STATED ONLY HERE --
     * `ReservedStoreSlugTest`, `MarketingStoreSlugWriteRuleTest` and the P1-SEC-99 queue entry point
     * at this docblock rather than restating a number that has already rotted twice:
     *
     *   - `User::slugs()`                                 -- creation (StoreController, registration).
     *                                                        SUFFIXES a reserved slug; value is `Str::slug()`.
     *   - `AppSettingController::ThemeSettings()`                 -- the merchant's own App Setting screen.
     *                                                        REFUSES a reserved slug, and is the only writer
     *                                                        with a character rule: `regex:/^[a-z0-9-]+$/`.
     *   - `Api\DashboardController` store-settings update -- the same rename from the Flutter app.
     *                                                        REFUSES a reserved slug; value is `Str::slug()`.
     *   - `Workdo\Marketing\...\StoreController::updatedata()` -- the vendored business-card screen.
     *                                                        CONSULTED NOTHING: it assigned `$request->slug`
     *                                                        after a uniqueness count, so a merchant took
     *                                                        `platform` on their own store and wrote
     *                                                        `../../etc/passwd` into this column (measured).
     *                                                        The controller is vendored and not edited, so the
     *                                                        rule is host-side: `ModuleRouteManifest::STORE_SLUG_WRITERS`
     *                                                        enforced by `ModuleAdministrativeRouteGuard::mayWriteStoreSlug()`.
     *
     * The two host rename paths REFUSE a reserved slug with a validation message, because a merchant
     * typing a name is told what happened; the mint path SUFFIXES it (`platform-1`) the way it already
     * handles a slug that is taken, because nobody is watching a registration form's slug derivation
     * and failing it would block the sign-up. The vendored door refuses with the module guard's
     * `Permission denied`, the only refusal that vehicle has.
     *
     * The four do NOT agree on what a slug may SPELL -- `[a-z0-9-]+` at one, `Str::slug()` at two, and
     * the single-path-segment rule at the fourth -- and that divergence is P1-SEC-99's remaining limb,
     * an owner-facing question because it decides the storefront's public identity space.
     */
    public const RESERVED_SLUGS = ['platform'];

    /** Case-insensitive, trimmed: the comparison a validator needs. */
    public static function slugIsReserved(?string $slug): bool
    {
        return in_array(strtolower(trim((string) $slug)), self::RESERVED_SLUGS, true);
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'theme_id',
        'slug',
        'default_language',
        'created_by',
        'is_active',
        'enable_pwa_store',
        'duo_setting_enabled',
        'duo_api_host_name',
        'duo_secret_key',
        'duo_integration_key'
    ];

    /**
     * Columns that must never leave the server inside a serialised Store. P1-SEC-20.
     *
     * The Duo2FA module adds the first two to `stores`, and the Donation and LotteryPrizes payment
     * handlers return `'store' => $store` as JSON to ANONYMOUS callers, so without this every column of
     * the row went out.
     */
    public const NEVER_SERIALISED = ['duo_secret_key', 'duo_integration_key'];

    /**
     * Strip them where the array form is built, rather than through `$hidden`.
     *
     * `$hidden` is object STATE, and Eloquent's `__sleep()` serialises every property -- including
     * `hidden`. `Store` is Cachable, so with a non-taggable cache store (CACHE_STORE=database) a Store
     * cached before this change comes back from `unserialize()` carrying the OLD, empty `$hidden` and
     * keeps leaking until the cache is flushed (found by the SEC-20 review; the test suite's array cache
     * holds live objects and cannot show it). A method comes from the class, not from the cached state.
     *
     * Serialisation only: every reader of the values (LaravelDuo, Duo2FAController, the module's settings
     * form) uses property access, which this does not touch. `toArray()`, `toJson()` and `jsonSerialize()`
     * all pass through here.
     */
    public function attributesToArray()
    {
        return \Illuminate\Support\Arr::except(parent::attributesToArray(), self::NEVER_SERIALISED);
    }

    public static function pwa_store($slug)
    {
        $store = getStore($slug);
        try {

            $pwa_data = \File::get(storage_path('uploads/customer_app/store_' . $store->id . '/manifest.json'));

            $pwa_data = json_decode($pwa_data);
        } catch (\Throwable $th) {
            $pwa_data = [];
        }
        return $pwa_data;
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
