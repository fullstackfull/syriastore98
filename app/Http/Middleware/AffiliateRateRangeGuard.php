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
 * **AND THE RANGE IS NOT THE WHOLE NARROWING (`F-6`), which the sentence above left unsaid.** The
 * rule is `numeric|min:0|max:<limit>`, so on BOTH fields it additionally refuses a **negative**
 * value — `$table->integer('percentage')` is signed, so `-5` is storable today — and any
 * **non-numeric** one, including the comma decimal `2,5` and the Arabic-Indic `٢٫٥` a bilingual
 * product really receives, where MySQL's coercion would have taken a leading numeric prefix (`2`
 * and `0`) and said nothing. Both are improvements and both are behaviour changes on a shipped
 * surface, so they belong in the financial review's statement of this change. **Not** newly
 * refused, measured rather than assumed: an empty string, because Laravel skips a non-implicit
 * rule for `''`, leaving that decision to the vendored `'required'`; and `'0'`, a legitimate
 * zero-commission configuration. All four are pinned in `AffiliateRateRangeGuardTest`.
 *
 * -------------------------------------------------------------------------------------------------
 * A REFUSAL AND NOT A REWRITE — AND THE FIRST FORM OF THAT CLAIM WAS FALSE ON THIS PRODUCT'S SURFACE
 * -------------------------------------------------------------------------------------------------
 *
 * This guard ended in `Validator::make(...)->validate()` and the sentence here said the merchant
 * *"is told"*. An independent authorization review (`F-1`) measured the opposite, and the measurement
 * is about the LAYOUT rather than about the exception: `resources/views/layouts/app.blade.php`
 * renders exactly **two** flash sources, both toasts — `Session::get('success')` and
 * `Session::get('error')`. A `ValidationException` populates **neither**; it populates `$errors`.
 * The one partial that would render `session('errors')`,
 * `resources/views/layouts/includes/alerts.blade.php`, is deliberately orphaned and **pinned
 * orphaned** because it is an XSS sink (`ValidationFeedbackVisibilityTest`), and the destination
 * view `packages/workdo/ProductAffiliate/src/resources/views/index.blade.php` renders no `$errors`,
 * no `@error`, no `invalid-feedback` and no `old(`. So the merchant typed 5000, the page reloaded
 * showing the value they already had, and nothing on it said why — a silent refusal, which is a
 * better failure than a silent clamp and still not the one claimed.
 *
 * THE FIX IS THE SHAPE THE VENDORED HANDLER ONE FRAME LATER ALREADY USES.
 * `ProductAffiliateController::store()` answers its own failed validation with
 * `redirect()->back()->with('error', $messages->first())`, which lands in the `error` toast. Doing
 * the same here means the guard and the handler it fronts refuse in one shape rather than two, the
 * message is escaped through `Js::from()` on the way out, and `FlashedMessageSafety` passes it
 * through untouched (that middleware is keyed on `Throwable`, not on the key name).
 *
 * A STATUS CODE IS NOT THE EVIDENCE, HERE OR IN THE TESTS. The route group is
 * `['auth', 'web', 'PlanModuleCheck:ProductAffiliate']` and all three of those also answer 302, so
 * what separates this refusal from theirs is the REASON — the message names the field and the
 * bound, and the tests key on that.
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

            /*
             * EACH OF THE THREE RULES REFUSES SOMETHING DIFFERENT, AND TWO OF THEM LOOK REDUNDANT
             * WHEN THEY ARE NOT -- measured, because both naive readings invite a simplification
             * that silently widens what a merchant may configure (`F-6`).
             *
             *   `min:0`  IS WHAT REFUSES A NEGATIVE, NOT `numeric`. `is_numeric('-5')` is **true**,
             *            so dropping `min:0` on the belief that `numeric` covers the sign readmits
             *            `-5` -- which `$table->integer('percentage')` is signed enough to store.
             *   `numeric` IS WHAT REFUSES `2,5` AND `٢٫٥`. `is_numeric()` is false for both, where
             *            MySQL's string-to-number coercion would have taken the leading numeric
             *            prefix (`2` and `0`) and said nothing. A bilingual product receives both.
             *   `max:`   is the column's own ceiling, rendered exactly by `limitForColumn()`.
             *
             * AND `numeric` DOES NOT REFUSE AN EMPTY STRING HERE, although `is_numeric('')` is
             * false: Laravel skips a non-implicit rule for `''`, so that decision stays with the
             * vendored `'required'` and this guard does not duplicate it. `'0'` passes, being a
             * legitimate zero-commission configuration. All four directions are pinned by
             * {@see \Tests\Feature\Marketing\AffiliateRateRangeGuardTest}.
             */
            $rules[$field] = 'numeric|min:0|max:' . $limit;
            $names[$field] = __($field === 'percentage' ? 'Commission Percentage' : 'Minimum Threshold Amount');
        }

        if ($rules !== []) {
            $validator = Validator::make($request->all(), $rules, [], $names);

            if ($validator->fails()) {
                return redirect()->back()->with('error', $validator->errors()->first());
            }
        }

        return $next($request);
    }

    /**
     * The largest value the column can hold, from the schema table rather than from a literal.
     *
     * Returns null for a column the targets table does not name, so a rename upstream makes this
     * guard stand down rather than enforce a bound for a column that is no longer there.
     *
     * AS AN EXACT DECIMAL STRING, AND THE FIRST FORM OF THIS METHOD WAS NOT. It cast the float, and
     * `(string) ReferralPrecisionSchema::limitFor(15, 2)` is `10000000000000` rather than
     * `9999999999999.99`: the value needs 16 significant digits and PHP's default `precision` is
     * 14. The payout-minimum rule therefore read `max:10000000000000`, one cent ABOVE
     * `decimal(15,2)`, so a merchant posting exactly that was admitted here and clamped by the
     * engine — the rewrite this guard exists to prevent, arriving through the guard (`F-3`).
     * {@see ReferralPrecisionSchema::limitLiteralFor()} is the schema's own exact rendering, the
     * one its raw predicate already uses.
     */
    private static function limitForColumn(string $column): ?string
    {
        foreach (ReferralPrecisionSchema::TARGETS as $target) {
            if ($target['table'] === 'affiliate_settings' && $target['column'] === $column) {
                return ReferralPrecisionSchema::limitLiteralFor($target['precision'], $target['scale']);
            }
        }

        return null;
    }
}
