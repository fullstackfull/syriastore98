<?php

namespace App\Http\Middleware;

use App\Support\Referrals\ReferralPrecisionSchema;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * `GAP-962` (F2) — THE SILENT CLAMP THE WIDENING MOVES FROM MIGRATION TIME TO WRITE TIME.
 * =================================================================================================
 *
 * The owner authorised the precision work on 2026-12-04 with *"preserve historical financial
 * evidence"* and *"do not invent historical compensation amounts"*, and
 * `2026_12_04_000100_widen_referral_money_columns_to_decimal.php` honours the first by **refusing**
 * rather than clamping a stored row that would lose its value.
 *
 * AN INDEPENDENT AUTHORIZATION REVIEW THEN POINTED AT THE OTHER END OF THE SAME PROBLEM. After the
 * migration, `affiliate_settings.percentage` is `decimal(5,2)` — maximum **999.99** — while its only
 * writer is the vendored `ProductAffiliateController::store()`, whose rule set for that field is
 * `'percentage' => 'required'` and nothing else (`packages/workdo/ProductAffiliate/src/app/Http/`
 * `Controllers/ProductAffiliateController.php:112-118`), assigned raw at `:137`. On production's
 * `'strict' => false` connection a merchant posting `5000` is therefore **CLAMPED to 999.99 with a
 * warning** — no exception, no flash, no record. That is precisely the *"silently rewriting a
 * merchant's stored configuration"* the migration refuses to do to historical rows, arriving at
 * write time instead of promotion time.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A HOST MIDDLEWARE ON THE `web` GROUP, which is the house pattern and not an invention
 * -------------------------------------------------------------------------------------------------
 *
 * `packages/workdo/` must not be edited, and the route cannot be re-declared either: the addon
 * registers its routes from `$this->app->booted()` (`app/Providers/PackageServiceProvider.php`),
 * i.e. **after** `routes/web.php` is read, so a host re-declaration loses route matching and the
 * guard would silently not apply. `BulkDeleteTenantGuard`, `FlashedCredentialScrubber` and
 * `FlashedMessageSafety` are all registered on the group for exactly this reason, and this follows
 * them.
 *
 * SCOPED BY ROUTE NAME AND INERT EVERYWHERE ELSE. `Route::resource('productaffiliate', …)`
 * (`packages/workdo/ProductAffiliate/src/routes/web.php:18`) names the write routes
 * `productaffiliate.store` and `productaffiliate.update`, and this middleware short-circuits on
 * anything else before it looks at the body. A guard keyed on *"a request carrying a `percentage`
 * field"* would reach every form in the product, which is the dangerous-spellings shape CLAUDE.md
 * §3 warns about pointed at request keys.
 *
 * THE BOUNDS ARE READ FROM {@see ReferralPrecisionSchema::TARGETS}, not restated. A duplicated
 * figure is only safe if something checks it, and the one thing worse than a clamp at 999.99 would
 * be a validation rule that disagreed with the column.
 *
 * -------------------------------------------------------------------------------------------------
 * THIS NARROWS A MONEY RULE'S CONFIGURABLE RANGE, AND THAT IS FOR THE FINANCIAL REVIEW TO ACCEPT
 * -------------------------------------------------------------------------------------------------
 *
 * Today the product accepts a 5000% referral rate and stores it. After this middleware it refuses
 * it. Every value a sane programme uses — 0 to 999.99 — is unaffected, so the blast radius is the
 * nonsense end of the range, and the pre-fix `(int)` cast wrote such a value straight into
 * `affiliate_transactions.commission`, which the reversal recomputes from. But it IS a narrowing of
 * what a merchant may configure on a shipped surface, so it is named in the migration's docblock and
 * in the owner-facing financial review that the authorisation already requires, rather than treated
 * as a bug fix. **It is also what keeps the migration applicable:** an out-of-range row is the one
 * thing that makes the promotion refuse, and this is what stops new ones being created.
 *
 * A REFUSAL AND NOT A REWRITE. `ValidationException` sends the merchant back with the field named,
 * which is the opposite of the clamp: the value they typed is not stored, and they are told.
 */
class AffiliateRateRangeGuard
{
    /**
     * The two routes `Route::resource('productaffiliate', …)` declares for a settings write.
     *
     * `update` is included even though the vendored form posts to `store()`: the resource route
     * exists, the controller has the method, and a guard that covered only the verb the form happens
     * to use would be one route declaration away from being bypassed.
     */
    private const GUARDED_ROUTES = ['productaffiliate.store', 'productaffiliate.update'];

    /** The fields a merchant posts on that form, each with the column it is stored in. */
    private const GUARDED_FIELDS = [
        'percentage' => 'percentage',
        'minimum_threshold_amount' => 'minimum_threshold_amount',
    ];

    public function handle(Request $request, Closure $next)
    {
        if (! $request->routeIs(self::GUARDED_ROUTES)) {
            return $next($request);
        }

        $rules = [];
        $names = [];

        foreach (self::GUARDED_FIELDS as $field => $column) {
            if (! $request->has($field)) {
                /*
                 * ABSENT IS NOT INVALID. The vendored form posts both fields, but a partial POST
                 * must not be turned into a validation error by this guard -- the controller's own
                 * `'required'` rule is the thing that decides whether a field may be missing, and
                 * duplicating that decision here would be a second place the question is asked.
                 */
                continue;
            }

            $limit = self::limitForColumn($column);

            if ($limit === null) {
                continue;
            }

            $rules[$field] = 'numeric|min:0|max:' . $limit;
            $names[$field] = __($field === 'percentage' ? 'Commission Percentage' : 'Minimum Threshold Amount');
        }

        if ($rules !== []) {
            Validator::make($request->all(), $rules, [], $names)->validate();
        }

        return $next($request);
    }

    /**
     * The largest value the column can hold, from the schema table rather than from a literal.
     *
     * Returns null for a column the targets table does not name, so a rename upstream makes this
     * guard stand down rather than enforce a bound for a column that is no longer there.
     */
    private static function limitForColumn(string $column): ?string
    {
        foreach (ReferralPrecisionSchema::TARGETS as $target) {
            if ($target['table'] === 'affiliate_settings' && $target['column'] === $column) {
                return (string) ReferralPrecisionSchema::limitFor($target['precision'], $target['scale']);
            }
        }

        return null;
    }
}
