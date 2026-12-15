<?php

namespace App\Support\Api;

use App\Models\User;
use App\Policies\UserPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * THE STORE AN `api/admin` READ DOOR MAY ANSWER FOR, DERIVED FROM THE AUTHENTICATED PRINCIPAL.
 * =================================================================================================
 *
 * WHY THIS IS A SHARED CLASS AND NOT A FOURTH PRIVATE COPY. The predicate below already exists
 * three times in first-party code — {@see \App\Http\Controllers\Api\DashboardController}'s
 * `resolveOwnedStore()` (which its own docblock says carries the tenancy decision for 102 call
 * sites), {@see \App\Http\Controllers\StoreController}'s sibling of the same name, and
 * {@see \App\Http\Controllers\Api\StockHoldApiController}'s private `store()`. CLAUDE.md records
 * that a second copy of a brace walk was *"wrong AND passing"*, and the same argument applies to a
 * tenancy predicate: the two doors added in this slice both need it, so they share one.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY NOT `getCurrentStore()`, WHICH IS WHAT BOTH WEB TWINS CALL
 * -------------------------------------------------------------------------------------------------
 *
 * `getCurrentStore()` ends in a HARD-CODED LITERAL `1` for a user whose `type` is `'super admin'`
 * and whose `current_store` is empty — and store 1 is an ordinary merchant's tenant, not a platform
 * scope. {@see \App\Support\Tenancy\OperatorStoreSelection} is the web's guard against exactly that
 * and the two web handlers this slice mirrors both ask it. This class is **narrower on both of the
 * paths that carry risk**: the operator resolves NOTHING unless they name a store, and the
 * merchant's own `users.current_store` — which is caller-writable through the product — is accepted
 * only after the OWNERSHIP query confirms it, where `getCurrentStore()` accepts it on trust.
 *
 * IT SAID *"NEVER WEAKER"* UNTIL 2026-12-13, AND THAT WAS TOO STRONG BY ONE PRINCIPAL — named here
 * because an unqualified claim is what a later reader checks a change against. A **staff member**
 * of a merchant, holding the permission, whose `current_store` is empty: on the web
 * `getCurrentStore()` falls back to `Store::where('created_by', $user->id)` — the staff member's
 * OWN id, which owns no store — so the web twin refuses them for want of a store. Limb 3 below
 * keys its ownership query on `UserPolicy::merchantTenantRoot()`, the EMPLOYER, so it resolves the
 * employer's single store and serves them. That is a widening WITHIN ONE TENANT, of data they hold
 * the ability for and can reach on the web by selecting a store, and it is limb 3 working as
 * described rather than a hole — but it is not "never weaker", so do not reason from that phrase.
 *
 * -------------------------------------------------------------------------------------------------
 * THE THREE LIMBS, IN THE ORDER THEY HAVE TO BE IN
 * -------------------------------------------------------------------------------------------------
 *
 *   1. A `store_id` WAS SENT. Accepted only if the ownership query — built from the PRINCIPAL —
 *      returns that row. CLAUDE.md: a tenant predicate built from caller-supplied input is not a
 *      tenant check, so the value selects AMONG the principal's own stores and can never widen the
 *      set. Read from `query()` and not `$request->store_id`, because `Request::__get` reads `all()`
 *      BEFORE route parameters and a body key of the same name would win.
 *   2. NOTHING WAS SENT: `users.current_store`, but only after the SAME ownership query confirms it.
 *   3. STILL NOTHING, AND THE TENANT OWNS EXACTLY ONE STORE: that store. A single-store merchant is
 *      the common case and asking their app to name an id it never learned would make the endpoint
 *      unusable for them.
 *
 * The operator falls through limbs 2 and 3 on purpose: they own no store and must say which tenant
 * they are looking at. That is the API shape of the web twins' *"an operator who has selected no
 * merchant is refused"*, and FOR THE OPERATOR it is narrower, because it does not read
 * `current_store` for them at all and so never reaches the hard-coded `1`. Scoped to the operator
 * deliberately: see the staff-member exception above for the one principal it is wider for.
 *
 * READ-ONLY. Nothing here writes, and nothing here decides a PERMISSION: each door asks its own
 * seeded ability, operator-first, because `isAbleTo()` alone REFUSES the platform operator.
 */
final class AdminApiStore
{
    /**
     * The store this principal may be answered for, or null.
     *
     * @return int|null a positive store id, or null when nothing resolves
     */
    public static function forPrincipal(Request $request, User $principal): ?int
    {
        $operator = UserPolicy::isOperator($principal);

        /* RESOLVED ONCE, OUTSIDE THE CLOSURE, which runs up to three times below:
           `merchantTenantRoot()` performs a `User::find()`, so asking it per limb would be three
           lookups for one answer that cannot change inside one request. */
        $root = $operator ? null : UserPolicy::merchantTenantRoot($principal);

        $owned = static function () use ($operator, $root) {
            $query = DB::table('stores');

            if ($operator) {
                return $query;
            }

            if ($root === null) {
                /*
                 * NO MERCHANT TENANT ROOT, NO STORES — AND THE REFUSAL IS EXPLICIT BECAUSE THE
                 * OBVIOUS ALTERNATIVE IS NOT FAIL-CLOSED. Letting a null root fall through to
                 * `->where('created_by', null)` looks safe and is not: `Builder::where()` turns a
                 * null value with `=` into `whereNull($column)`, so the predicate would select every
                 * store whose `created_by` IS NULL rather than none. `1 = 0` can only narrow, and it
                 * says so whatever the schema does next.
                 */
                return $query->whereRaw('1 = 0');
            }

            return $query->where('created_by', $root);
        };

        $asked = self::integer($request->query('store_id'));

        if ($asked !== null) {
            $row = $owned()->where('id', $asked)->first(['id']);

            return $row === null ? null : (int) $row->id;
        }

        if ($operator) {
            return null;
        }

        $current = self::integer($principal->current_store);

        if ($current !== null) {
            $row = $owned()->where('id', $current)->first(['id']);

            if ($row !== null) {
                return (int) $row->id;
            }
        }

        $only = $owned()->limit(2)->pluck('id');

        return $only->count() === 1 ? (int) $only->first() : null;
    }

    /**
     * THE LANGUAGE A SENTENCE GOES BACK IN: `?lang=` first, then the merchant's own setting.
     *
     * PROMOTED HERE 2026-12-15 FROM `Api\StockHoldApiController::locale()`, WHICH NOW DELEGATES,
     * and the reason is that method's own recorded lesson rather than tidiness: its first draft
     * ended with `OrderStatusContract::localeForRequest()`, a SECOND reader of the very column the
     * loop already tries, and the mutation that removed the merchant's language from the loop
     * SURVIVED because the duplicate silently did the same job. The warehouse doors are the second
     * consumer, so copying the method would have recreated exactly that -- two readers of one
     * value, one able to mask the other's removal. One implementation, two callers.
     *
     * THE APP'S LANGUAGE IS A DEVICE CHOICE THE SERVER CANNOT KNOW, which is why `lang` is accepted
     * at all: a merchant who set the phone to Arabic must not be served English because
     * `users.language` still says `en`.
     *
     * THE VALUE REACHES `trans(..., $locale)` AND THEREFORE A FILE PATH, since Laravel's JSON loader
     * resolves `lang_path("{$locale}.json")`, which a `../` would walk. So it is not merely trimmed:
     * the region is stripped (`ar-SY`, `ar_SA` -> `ar`, because a device locale usually carries one),
     * then TWO LOWERCASE LETTERS AND NOTHING ELSE is the whole accepted alphabet, and the file must
     * exist. Anything else falls through to the next candidate and finally to the application
     * default. It is NOT `ContextualHelp::normaliseLocale()`, which folds to the documentation
     * centre's two locales and would hand a German merchant English.
     *
     * `$merchant` is nullable because the earliest refusal on a door -- the one answering a
     * principal who is not a `User` at all -- has no merchant in hand. `?lang=` still applies there,
     * which is the right answer: it is the only thing that caller has said about language.
     */
    public static function locale(Request $request, ?User $merchant = null): string
    {
        foreach ([$request->query('lang'), $merchant->language ?? ''] as $candidate) {
            $asked = is_string($candidate) ? $candidate : '';
            $asked = strtolower(trim($asked));
            $asked = explode('-', str_replace('_', '-', $asked))[0];

            if (preg_match('/^[a-z]{2}$/', $asked) !== 1) {
                continue;
            }

            if (is_file(lang_path($asked . '.json'))) {
                return $asked;
            }
        }

        return (string) app()->getLocale();
    }

    /**
     * A strict positive integer, or null.
     *
     * `is_scalar` FIRST, because `?store_id[]=1` makes `query()` an ARRAY and `(string)` on an array
     * is a TypeError — an HTTP 500 where a refusal belongs. `FILTER_VALIDATE_INT` and not
     * `is_numeric`, which accepts `'5.9'` and rejects `'5abc'` while MySQL coerces `'5abc'` to 5.
     *
     * PUBLIC, because the same coercion is needed for every OTHER integer a caller may send to these
     * doors — a `?page[]=1` is the same TypeError on the same line of reasoning. A second copy of
     * this three-line body is the hazard this project records about a second copy of anything: the
     * second copy is the one that forgets `is_scalar`.
     */
    public static function integer(mixed $value): ?int
    {
        if (! is_scalar($value)) {
            return null;
        }

        $parsed = filter_var((string) $value, FILTER_VALIDATE_INT);

        return $parsed === false || $parsed <= 0 ? null : (int) $parsed;
    }
}
