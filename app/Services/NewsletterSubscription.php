<?php

namespace App\Services;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;

/**
 * D-27 — ONE E-MAIL ADDRESS MAY SUBSCRIBE TO TWO STORES.
 * =================================================================================================
 *
 * The three newsletter writers all validated `'email' => ['required', 'unique:newsletters']`, which
 * carries NO TENANT TERM. On a multi-tenant platform that rule says: a shopper who subscribed to
 * one merchant's newsletter is permanently refused by every other merchant on the platform. Worse,
 * the refusal the second merchant's storefront prints is *"The email has already been taken"* — so
 * the rule also answers *"is this address already a subscriber somewhere on this platform?"* to
 * anyone who can type into a footer form. A duplicate check that spans tenants is both a product
 * defect and a cross-tenant disclosure.
 *
 * Ruled `D-27` (`P01-LEDGER-MIG-04`): uniqueness is **per store**. This class is the single place
 * that says so, deliberately — the three writers previously shared one rule string, and narrowing
 * it in one of them would have left the three disagreeing about what a duplicate is.
 *
 * -------------------------------------------------------------------------------------------------
 * IT WIDENS AND REFUSES NOTHING IT USED TO ACCEPT
 * -------------------------------------------------------------------------------------------------
 *
 * `unique(email) AND store_id = X` is strictly weaker than `unique(email)`: every pair the old rule
 * accepted is still accepted, because a row that was unique platform-wide is unique within any
 * store. So an existing production row keeps working and no subscriber who could subscribe before
 * is refused now. The change is additive in exactly one direction — addresses that used to be
 * refused by a *different* merchant's row are now accepted.
 *
 * There is no unique INDEX on `newsletters.email` (the table declares only an index on `store_id`),
 * so this needed no migration and no data operation.
 *
 * -------------------------------------------------------------------------------------------------
 * THE STORE COMES FROM THE PRINCIPAL OR THE ROUTE, AND THE PREDICATE USES THE SAME VALUE THE INSERT
 * WRITES
 * -------------------------------------------------------------------------------------------------
 *
 * `CLAUDE.md` records that a tenant predicate built from caller-supplied input has produced four
 * separate defects here, so each caller resolves its store ONCE and hands the resolved id to both
 * `uniqueEmailRule()` and the write:
 *
 *   - `NewsletterController::store()` and `ApiController::subscribe()` resolve a real `Store` ROW
 *     through `getStore($slug)` — a route value, 404/`error` if no store matches — and pass
 *     `$store->id`.
 *   - `AccountProfileController::add_newsletter()` has no slug to resolve (`add-newsletter` is
 *     declared with no `{storeSlug}`) and takes the store from the authenticated SHOPPER, or NULL.
 *
 * That "same value for both" is the invariant worth keeping: were the predicate to read a different
 * store from the one the insert records, the rule would be checking a list the row never joins, and
 * the duplicate check would be decorative. Nothing here reads `getCurrentStore()`, which answers
 * from the MUTABLE DEFAULT guard and would name whichever merchant happens to hold a panel session
 * in the same browser.
 *
 * NOTE WHAT THE PREDICATE IS AND IS NOT. It is a duplicate check within the store a subscription is
 * being recorded against; it is NOT a tenant-isolation check, and no row from another tenant becomes
 * readable or writable through it. The caller choosing which store they subscribe to is the caller's
 * own prerogative — that is what a storefront footer form is for.
 *
 * -------------------------------------------------------------------------------------------------
 * THE ANONYMOUS, STORE-LESS SUBSCRIBER IS A REAL CASE AND IS NOT COLLAPSED INTO STORE ZERO
 * -------------------------------------------------------------------------------------------------
 *
 * `add-newsletter` records a guest with `store_id` NULL (`NewsletterSubscribeGuardTest`,
 * `CustomerAccountBoundaryTest`), and SQL equality never matches NULL, so a `where('store_id', null)`
 * predicate would match nothing and that endpoint would accept the same address without limit.
 * `whereNull()` is therefore explicit here rather than left to the framework: Laravel's
 * `DatabaseRule::where()` does convert a null value to `whereNull`, but a rule this file exists to
 * state should not rest on that being true in the next minor version.
 */
final class NewsletterSubscription
{
    /**
     * The `email` rule for a subscription being recorded against `$storeId`.
     *
     * @param  int|null  $storeId  The id of the resolved store, or NULL for a subscription no store
     *                             can be derived for. Never a value read straight from request input.
     */
    public static function uniqueEmailRule(?int $storeId): Unique
    {
        $rule = Rule::unique('newsletters', 'email');

        // A non-positive id is not a store. `0` reaching here would otherwise make one bucket out of
        // every store-less subscription AND any row a future caller mis-resolves to zero.
        return $storeId === null || $storeId <= 0
            ? $rule->whereNull('store_id')
            : $rule->where('store_id', $storeId);
    }

    /**
     * The store a subscription by `$shopper` belongs to, for the endpoint that has no slug.
     *
     * NULL is the honest answer for a guest, and for a principal that is not a shopper at all: a
     * merchant holding a panel session in the same browser is not a customer of any store, and
     * `add-newsletter` carries no gate, so that principal does reach here.
     */
    public static function shopperStoreId(?object $shopper): ?int
    {
        if (! $shopper instanceof \App\Models\Customer || empty($shopper->store_id)) {
            return null;
        }

        $storeId = (int) $shopper->store_id;

        return $storeId > 0 ? $storeId : null;
    }
}
