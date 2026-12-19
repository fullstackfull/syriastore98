<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * P1-SEC-04 follow-up (found by the review of the route census) -- the storefront comment and review handlers act on identity and tenant
 * columns taken straight from the request.
 * ==========================================================================================================================
 *
 * The same shape the AuctionBidIdentityGuard (P1-INV-19) derives instead of refusing: authenticate a principal, then write whatever the body
 * says. packages/workdo/ is vendored, so the control is a host route guard keyed on ROUTE NAME, deriving the columns from the session:
 *
 *   spamprevent.store         POST {storeSlug}/spamprevent  (SpamPrevent: a shopper's comment on a product)
 *       - an anonymous visitor posted a comment as ANY customer id (customer_id and created_by were the body's) with raw HTML in it, and the
 *         merchant's reply modal renders refreshed comments with `${comment.comment}` UNESCAPED (reply.blade.php:302-312): stored script in the
 *         merchant admin origin. Now: a signed-in SHOPPER OF THE SLUG'S STORE only (the widget exists only for one), `customer_id` is the
 *         session's -- RESOLVED to the slug store's own row for that shopper, not merely compared, so the journey the storefront offers
 *         a shopper registered at two stores survives -- a `product_id` must belong to that store, and the comment is stripped of markup.
 *         The store and product checks are P1-SEC-34; they close a cross-tenant WRITE whose downstream exposure is latent rather than
 *         live (the two screens that read these columns were measured and neither crashes nor leaks).
 *   fetch.comments            GET spam-fetch-prevent  (the thread read, used by the shopper's widget AND the merchant's modal)
 *       - read any customer's thread in any store by id, anonymously. Now: a shopper reads their own thread; a merchant-side user reads a thread
 *         of a customer of THEIR current store (the platform operator may read any); anonymous is refused.
 *   spamprevent.admin.store   POST spam-prevent  (the merchant's reply)  -- the customer must belong to the caller's CURRENT store (the store the
 *       module writes the reply into; the operator is not exempt); comment stripped.
 *   spamprevent.edit / spamprevent.destroy   GET spamprevent/{id}/edit, DELETE spamprevent/{id}  ({id} is a CUSTOMER id)
 *       - signed-in, plan-entitled users of ANY tenant could read or delete any customer's whole thread. Now: the customer must belong to the
 *         caller's current store (operator exempt).
 *   orderreview.store         POST order-review-store/{slug}/{order?}  (ReviewReminder)  -- P01-B1/P01-B2, 2026-12-06
 *       - FOUND BY FOLLOWING THIS GUARD'S OWN CENSUS INTO THE MODULE IT DID NOT COVER. The census that built this list read SpamPrevent
 *         and ProductReview. `ReviewReminder` declares the same shape in a `['web']`-only group and
 *         `ReviewReminderController::orderReviewStore()` writes `store_id = $request->store_id ?? 0` -- the BODY's tenant -- after
 *         `Order::find(Crypt::decrypt($order_id))` with no predicate (`Order` is not in `scoped_models`, and APP_KEY is in git history,
 *         so neither limb narrows anything). The row then lands on the named merchant's screen: `ReviewOrdersDataTable::query()` reads
 *         `where('store_id', getCurrentStore())`. MEASURED before the fix, four ways: a review written into store B while store A's slug
 *         was driven; store B's order reviewed under store A's slug; `store_id` 0 when the body sent none, orphaning the row; and a review
 *         stored for a slug naming no store at all. Now: the store is the SLUG's, derived not compared, the order must belong to it, and an
 *         unknown slug is refused.
 *       - NO XSS LIMB HERE, deliberately, and this is where the ProductReview analogy STOPS. `ReviewOrdersDataTable` also lists
 *         `description` in `rawColumns(...)`, which predicts the same stored-script finding -- and it is wrong: that DataTable's
 *         `editColumn('description', ...)` wraps the value in `e($description)` before building the cell, so the module escapes it itself.
 *         Checked rather than inferred; adding an encode here would have been a second escape and would have shown `&lt;` to the merchant.
 *       - RESIDUAL, STATED: a caller holding a forged ciphertext can still review an order OF THE SLUG'S OWN STORE without owning it --
 *         fake reviews inside one tenant. `product_review.store` requires no ownership either, and matching that precedent is deliberate:
 *         what closes here is the tenant boundary, which is what P01-B2 is about. The emailed review link is anonymous by design (guest
 *         orders), so requiring a session would break the feature rather than scope it.
 *   product_review.store      POST {storeSlug}/product-review  (ProductReview)
 *       - an anonymous visitor planted a review into ANY store (store_id from the body) with a status of their choosing, and the title and
 *         description went in raw although the merchant's review table prints `description` UNESCAPED through the DataTable's rawColumns
 *         (ProductReviewDataTable:59) -- anonymous stored script in the merchant admin origin. Now: `store_id` is the slug's store,
 *         `status` is the form's own value (1), a `product_id` must belong to that store, and title/description are HTML-ENCODED
 *         (P1-SEC-34; encoded rather than stripped -- strip_tags truncated ordinary reviews at the first '<', see review()).
 *
 *   request.amount.cancel     GET request-amount-cancel/{id}  (ProductAffiliate)  -- `GAP-1143`
 *       - `{id}` is a CUSTOMER id and was never compared with the signed-in shopper, and the delete carried no status predicate: any
 *         shopper of the store destroyed any other shopper's newest payout row, an APPROVED payout (`status = 2`) included -- the
 *         merchant's own record of money that has left, and the input to three entitlement readers. Now: the route's `{id}` must be the
 *         signed-in shopper's own, and the row the handler would delete must be a PENDING request. See ownPendingPayoutRequest().
 *
 * Every refusal is a 403 JSON / redirect, never a 401. Who the operator is: `users.type` 'super admin', tested first.
 */
class ModuleStorefrontInputGuard
{
    /** The route NAMES this guard acts on (RouteCensusGateTest reads it to prove a manifest `guarded:ModuleStorefrontInputGuard` key is really covered). */
    public const ROUTE_NAMES = ['spamprevent.store', 'fetch.comments', 'spamprevent.admin.store', 'spamprevent.edit', 'spamprevent.destroy', 'product_review.store', 'orderreview.store', 'skip.cart.empty',
        'boost.sales.get.sale.price', 'get.sale.price', 'request.amount.cancel'];

    /**
     * The two price-quote routes, and the slug parameter each declares.  P1-SEC-102.
     *
     * Kept as a map rather than a second `match` arm list so that the handler's own store resolution
     * and this guard's cannot drift: both routes are declared `{storeSlug}/...`, and the vendored
     * handlers resolve the store from `request()->segment(1)`, which for these two uris IS that
     * parameter. `priceQuote()` asserts the two agree rather than assuming it.
     */
    private const PRICE_QUOTE_ROUTES = [
        'boost.sales.get.sale.price' => 'storeSlug',
        'get.sale.price' => 'storeSlug',
    ];

    /**
     * `transaction_orders.status` for a payout the shopper has REQUESTED and the merchant has not yet
     * decided -- the only state {@see self::ownPendingPayoutRequest()} lets the cancel door delete.
     *
     * MEASURED IN THE MODULE, NOT CHOSEN, and in four places that agree.
     * `Workdo\ProductAffiliate\app\Models\TransactionOrder::$status` is
     * `['Rejected', 'In Progress', 'Approved']`, so the column is an INDEX into that array and `1`
     * is *In Progress*; `ProductAffiliateController::requestedAmountStore()` creates a request with
     * `status = 1`; `requestedAmount()` writes `2` on its accept arm and `0` on both rejection arms;
     * and the payouts view offers the Cancel link only while a `where('status', 1)` row for the
     * signed-in shopper exists. The column itself is an untyped integer with no enum, so that static
     * array is the whole of the module's vocabulary and is named here rather than copied as a bare
     * `1` with no provenance.
     */
    private const PAYOUT_REQUESTED = 1;

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $name = $route?->getName();

        if (! in_array($name, self::ROUTE_NAMES, true)) {
            return $next($request);
        }

        return match ($name) {
            'spamprevent.store' => $this->shopperComment($request, $next, $route->parameter('storeSlug')),
            'fetch.comments' => $this->threadRead($request, $next),
            'spamprevent.admin.store' => $this->merchantReply($request, $next),
            'spamprevent.edit', 'spamprevent.destroy' => $this->threadOfOwnCustomer($request, $next, $route->parameter('spamprevent')),
            'product_review.store' => $this->review($request, $next, $route->parameter('storeSlug')),
            // `slug`, not `storeSlug`: ReviewReminder names its parameter differently, and the handler reads `$request->slug`.
            'orderreview.store' => $this->orderReview($request, $next, $route->parameter('slug'), $route->parameter('order')),
            'skip.cart.empty' => $this->emptyOwnCart($request, $next),
            'boost.sales.get.sale.price', 'get.sale.price' => $this->priceQuote($request, $next, $route),
            'request.amount.cancel' => $this->ownPendingPayoutRequest($request, $next, $route->parameter('id')),
        };
    }

    /**
     * A SHOPPER CANCELS THEIR OWN PENDING PAYOUT REQUEST, AND NOTHING ELSE.  `GAP-1143`.
     *
     * `ProductAffiliateController::requestCancel()` requires a `customers` session and takes the
     * STORE from that principal -- so it is neither anonymous nor cross-tenant, and both halves were
     * measured rather than assumed. What it does NOT do is compare the route's `{id}` with the
     * signed-in shopper, or ask what the row it is about to delete IS:
     *
     *     TransactionOrder::where('req_user_id', $id)->where('store_id', $store->id)
     *         ->orderBy('id', 'desc')->first()->delete();
     *
     * Two consequences, both driven through the real route in
     * `Feature\Security\AffiliatePayoutCancellationOwnershipTest` before this arm existed:
     *
     *   IDENTITY -- any shopper of the store destroys any other shopper's newest payout row. The
     *   module's own view builds the link only with `auth()->guard('customers')->user()->id`
     *   (`pages/tabs_view.blade.php`, the `request.amount.cancel` anchor), so no legitimate journey
     *   names a foreign id.
     *
     *   STATUS -- there is no status predicate, so the newest row may be a rejection (`0`) or an
     *   APPROVED PAYOUT (`2`): the merchant's own record of money that has left. The same view only
     *   offers the button while a PENDING row exists (its `$paymentRequest` is
     *   `where('status', 1)->where('req_user_id', <the signed-in shopper>)`), so a shopper reaches
     *   this with no attack at all -- by re-visiting the cancel link once their request was
     *   approved.
     *
     * WHY THE STATUS LIMB IS A MONEY LIMB AND NOT TIDY-UP. Three readers compute a referrer's real
     * entitlement as `commission_amount - SUM(req_amount WHERE status = 2)`:
     * {@see \App\Support\Referrals\ReferralRewards::paidOutTo()} (the reversal clamp),
     * `requestedAmount()` (the merchant's accept gate, `req_amount > netAmount`) and
     * `requestedAmountSent()` (the shopper's own request screen). Deleting an approved row makes
     * that sum smaller and the entitlement larger in ALL THREE: the shopper can request money they
     * have already been paid and the merchant's gate admits it, and a later reversal recovers more
     * than the referrer still owes while writing no `referral.commission.shortfall` row -- the sole
     * evidence behind the owner question `J310`.
     *
     * THE ROW SELECTION IS THE HANDLER'S OWN, REPEATED RATHER THAN APPROXIMATED, which is the
     * standing error `ComparesRowOwnership` records: a guard that authorises one row while the
     * handler mutates another is not a guard. Same table, same two predicates, same
     * `orderBy('id', 'desc')`, and the store is the principal's OWN `store_id` column -- the very
     * key the handler's `Store::find(...)` resolves -- so guard and handler agree on the row
     * wherever that store row exists. The read is deliberately the
     * QUERY BUILDER rather than the model: `TransactionOrder` is `Cachable`, and a guard that
     * decided from a cached row while the handler deleted a newer one would be CLAUDE.md's
     * stale-read hazard arriving in the control itself. Where the principal's `store_id` is NULL or
     * names a store with no row, this arm's predicate is `store_id = <that value>` (`= 0` for NULL,
     * which never matches NULL), finds nothing and passes the request through to the handler --
     * whose own `Store::find()` then returns null and whose `->id` read on it raises an
     * `ErrorException`, because `HandleExceptions` sets `error_reporting(-1)` and throws on any
     * reported level. So that principal reaches a 500 rather than a deletion: a pre-existing
     * condition on a door this arm only ever narrows.
     *
     * NO ROW AT ALL IS NOT REFUSED, for the reason `ModuleCartWriteGuard` and `priceQuote()` both
     * record: the handler's own `if ($transaction)` already does nothing, and turning a dead click
     * into a 403 is a visible regression that discloses nothing. A MISSING TABLE is not refused
     * either -- the handler would throw for every caller, and converting that 500 into a 403 would
     * hide it behind what looks like a refusal.
     *
     * NOBODY IS EXEMPT AND THERE IS NO OPERATOR LIMB, deliberately: this is a shopper's own door on
     * a `customers` session, the operator holds no such session, and the merchant's decision door is
     * the separate `request-amount/{id}/{status}` that `ModuleAdministrativeRouteGuard` owns. A
     * merchant-side principal reaching here is refused by the handler itself and, now, here.
     */
    private function ownPendingPayoutRequest(Request $request, Closure $next, mixed $id): Response
    {
        $customer = auth('customers')->user();

        if (! $customer || $this->id($id) !== (int) $customer->id) {
            return $this->deny($request);
        }

        if (! \Illuminate\Support\Facades\Schema::hasTable('transaction_orders')) {
            return $next($request);
        }

        /*
         * THE STORE ID COMES OFF THE PRINCIPAL, NOT OUT OF A SECOND QUERY, and `priceQuote()`
         * below records the same decision for the same reason: a `DB::table('stores')` here was
         * measured moving `RawQueryTenancyInventoryTest`'s app total and reddening FOUR assertions
         * across THREE files, for a value the caller already carries. This slice paid that cost
         * exactly as that comment predicted -- the census lives in `tests/Feature/Tenancy`, which
         * is in no lane's per-slice set, so it went red on the integrator two merges later.
         *
         * IT ALSO SETTLES A DIVERGENCE, and the first draft of this comment got the mechanism
         * BACKWARDS -- corrected by an independent review and then MEASURED rather than re-read.
         * The draft said `where('store_id', null)` "matches no row". It does not: the builder
         * rewrites a two-argument null into `whereNull`, so the old predicate compiled to
         * `store_id IS NULL` over a column both migrations declare `->nullable()`. Executed on the
         * booted container: `where('req_user_id', 7)->where('store_id', null)` compiles to
         * `... where "req_user_id" = ? and "store_id" is null` with ONE binding. So the old lookup
         * did not select nothing -- it selected the NULL-store rows.
         *
         * WHICH MAKES THE HONEST CLAIM NARROWER THAN "STRICTLY STRICTER": there is one sub-case
         * running the other way -- a principal whose `store_id` names a MISSING store who also has
         * a payout row with `store_id IS NULL`. The old form found that row and could deny on
         * status; this form does not. It costs nothing, because that is the same principal for whom
         * the handler's `Store::find()` returns null and fatals, as the docblock above records. The
         * defensible statement is NEVER LOOSER WHEREVER THE HANDLER IS ALIVE -- and for the legacy
         * `store_id = 0` row `config/tenancy.php` warns a deployment may hold, this form keeps the
         * status check live where the old one skipped it.
         */
        $newest = DB::table('transaction_orders')
            ->where('req_user_id', (int) $customer->id)
            ->where('store_id', (int) $customer->store_id)
            ->orderBy('id', 'desc')
            ->first(['status']);

        if ($newest !== null && (int) $newest->status !== self::PAYOUT_REQUESTED) {
            return $this->deny($request);
        }

        return $next($request);
    }

    /**
     * A SHOP QUOTES FOR WHAT IT SELLS.  P1-SEC-102, found by P05-09's authenticated-route inventory.
     *
     * `BoostSalesController::product_price()` and `FrequentlyProductController::product_price()` are
     * the same handler to the byte apart from one body key, and both open
     *
     *     $product_id = Product::find($request->product_id);   // no tenant predicate anywhere
     *     $subtotal   = $request->price +/- $product_id->sale_price;   // and it is RETURNED
     *
     * with `Product` absent from `config/tenancy.php` `scoped_models`, so `StoreScope` adds nothing
     * for any principal. MEASURED before this arm existed, anonymously through store A's slug: a
     * store-B product with `status = 0` came back as `{"subtotal":777}`, and an id no product has
     * came back 500 -- a cross-tenant read of unpublished pricing plus an enumeration oracle over
     * the whole table, with no credential at all.
     *
     * THE RULE IS THE SAME ONE `productOfStoreOrAbsent()` ALREADY ENFORCES for the review and
     * comment doors (P1-SEC-34), and it is reused rather than copied: a second copy of a predicate
     * is the hazard this repository has measured being wrong AND passing.
     *
     *   - the slug must resolve a store, through the same shared helper the sibling cart guard uses,
     *     so that what is AUTHORISED here and what the handler ACTS ON cannot be two different rows
     *     -- which is `ComparesRowOwnership`'s standing error and `P1-SEC-97`'s collation lesson. A
     *     slug the helper cannot resolve is refused;
     *   - a `product_id` that is PRESENT must name a product of that store;
     *   - ABSENT is not refused, for the reason `ModuleCartWriteGuard` records: turning a handler's
     *       own missing-input error into a 403 is a visible regression for an ordinary mis-click,
     *       and an absent key discloses nothing -- the handler answers the same 500 for every
     *       caller, which is not an oracle.
     *
     * NOBODY IS EXEMPT, THE PLATFORM OPERATOR INCLUDED: `P1-SEC-68`'s shape-before-whose rule. The
     * question is what THIS shop charges for a product, and a shop cannot answer it for a product
     * it does not sell whoever asks. `StorefrontPriceQuoteTenantScopeTest` pins that decision.
     *
     * NOT A `status` CHECK, AND THAT IS MEASURED RATHER THAN CONCEDED: both modules' own
     * `ViewComposer` offers the popup's products with no `status` predicate, so a rule demanding
     * `status = 1` would refuse a quote for a product the shop's popup is DISPLAYING. The sibling
     * `ModuleCartWriteGuard` draws the line in the same place. The residual -- an anonymous caller
     * can price an unpublished product of the shop they are browsing -- is recorded under
     * `P1-SEC-102` as a product decision, and pinned in both modules so it cannot move silently.
     *
     * ON THE ROUTE-NAME KEY: `FrequentlyProduct`'s name is the generic `get.sale.price`. Measured on
     * the booted table, both names resolve to exactly one uri, and the failure direction is closed
     * rather than open -- a route with no `storeSlug`, or whose slug is not the first segment, is
     * REFUSED here rather than passed through unchecked.
     */
    private function priceQuote(Request $request, Closure $next, \Illuminate\Routing\Route $route): Response
    {
        $parameter = self::PRICE_QUOTE_ROUTES[(string) $route->getName()] ?? 'storeSlug';
        $slug = $route->parameter($parameter);

        /*
         * WHICH SLUG THE HANDLER WILL USE. Both vendored handlers read `request()->segment(1)`, not
         * the parameter -- `ComparesRowOwnership`'s standing error is a guard that authorises one
         * row while the handler acts on another -- so the two are required to agree. For these uris
         * they do by construction; a module update that moves the slug out of the first segment
         * makes this refuse rather than silently check the wrong store.
         */
        if (! is_string($slug) || $slug === '' || $slug !== (string) $request->segment(1)) {
            return $this->deny($request);
        }

        /*
         * `getRouteStoreId()`, THE SHARED HELPER, AND NOT A LOOKUP OF THIS GUARD'S OWN.
         *
         * `ModuleCartWriteGuard` -- the already-merged sibling on the CART half of these same two
         * vendored handlers -- resolves the slug's store with it, so guard and guard cannot drift on
         * the same two routes. It reads the `storeSlug` parameter, falls back to `{slug}`, memoises
         * per request and resolves through Eloquent (`Store::where('slug', $slug)->value('id')`),
         * which is the same row the handlers' own `->first()` takes: `Store` is absent from
         * `config/tenancy.php` `scoped_models` and carries no scope, so neither form adds a
         * predicate and the two cannot disagree.
         *
         * It also keeps this guard out of the raw-query censuses. A `DB::table('stores')` here was
         * measured moving `RawQueryTenancyInventoryTest`'s app total by one and reddening four
         * assertions across three files -- a real cost for a lookup the host already had.
         */
        $storeId = getRouteStoreId();

        if ($storeId === null || ! $this->productOfStoreOrAbsent($request, (int) $storeId)) {
            return $this->deny($request);
        }

        return $next($request);
    }

    /**
     * A SHOPPER MAY EMPTY THEIR OWN BASKET AND NOBODY ELSE'S.  P1-SEC-22 (f).
     *
     * `Workdo\SkipCart`'s `emptyCart` runs
     *
     *     if (\Auth::guard('customers')->check()) { Cart::where('customer_id', $request->customer_id)->delete(); }
     *
     * -- the id from the REQUEST, with the guard check proving only that SOMEBODY is signed in. The task
     * row recorded this as "behind `auth` ... can delete any customer's basket IN THEIR STORES", and both
     * halves are measurably wrong, in the direction that matters:
     *
     *   * THE ROUTE CARRIES NO `auth`. `Route::post('/skip-empty-cart', ...)` sits in a
     *     `Route::middleware(['web'])` group with no `auth` and no `PlanModuleCheck`
     *     (SkipCart/src/routes/web.php:20-26), so the customers-guard check is the ONLY gate.
     *   * AND IT IS NOT CONTAINED BY TENANCY. `Cart` is allowlisted in config/tenancy.php, but
     *     `StoreScope::resolveTenant()` deliberately does not consult the `customers` guard (it would
     *     re-enter the Customer provider), and the uri carries no `{storeSlug}` for the storefront branch
     *     to resolve. So the request is MODE_UNRESOLVED, `null_tenant => 'open'` adds NO predicate, and
     *     the delete reaches EVERY store.
     *
     * So any shopper signed in at any store could empty any customer's basket anywhere on the platform,
     * and `customer_id = ''` -- which MySQL reads as 0 -- would wipe every GUEST basket on the platform.
     *
     * The endpoint's own purpose is "empty my basket", so the fix is the same one this guard applies to
     * every other module storefront write: derive the identity from the principal and refuse without one.
     * A guest has no `customer_id` at all and takes the module's own cookie branch, which is why the
     * absence of a principal is a refusal here rather than a pass-through -- the module only reaches the
     * delete when it believes a customer is signed in.
     */
    private function emptyOwnCart(Request $request, Closure $next): Response
    {
        $customer = auth('customers')->user();

        if (! $customer) {
            // No customers-guard principal: the module would take its cookie branch anyway, and letting
            // the request through with a posted customer_id is the hole. Refuse.
            return $this->deny($request);
        }

        $request->merge(['customer_id' => (string) $customer->id]);

        return $next($request);
    }

    private function shopperComment(Request $request, Closure $next, mixed $slug): Response
    {
        $customer = auth('customers')->user();
        $store = is_string($slug) ? DB::table('stores')->where('slug', $slug)->first(['id']) : null;

        if (! $customer || ! $store) {
            return $this->deny($request);
        }

        // P1-SEC-34, as CORRECTED by its own review. The row must be the SLUG STORE'S OWN customer: `customers` is one session guard on
        // one host, so a shopper signed in at store A reaches store B's `{storeSlug}/spamprevent` carrying A's session, and deriving
        // `customer_id` from that session -- which is what closed the impersonation -- still files an A customer under store B.
        //
        // BUT REFUSING THAT OUTRIGHT DENIES A JOURNEY THE PLATFORM ITSELF OFFERS, which the first version of this fix did. Customer
        // e-mail uniqueness is per (email, store_id) -- the register validator only rejects an address already present IN THAT STORE
        // (CustomerLoginController:880-888) -- so one person legitimately holds a row at A and at B. The platform's own "is this shopper
        // signed in here" helper, `Utility::CustomerAuthCheck()`, answers BY E-MAIL INSIDE THE SLUG STORE (Utility:1054), so on store B it
        // says yes while `auth('customers')->user()` is still A's row; SpamPrevent's ViewComposer renders the widget on that basis alone
        // (ViewComposer:25-33 asks only that a customer is signed in and that B enables the feature); and the widget's send AJAX has a
        // `success` callback and NO `error` one (theme/icon_view.blade.php:363-393), so a 403 showed the shopper nothing at all -- no
        // toast, textarea not cleared, comment gone.
        //
        // So RESOLVE rather than refuse, using the platform's own definition: the slug store's own row for this e-mail. The write is still
        // always a customer OF THE STORE BEING WRITTEN -- which is the whole point of the check -- and the journey survives.
        $customerId = (int) $customer->store_id === (int) $store->id
            ? (int) $customer->id
            : $this->sameShopperInStore($customer, (int) $store->id);

        if ($customerId === null) {
            return $this->deny($request);
        }

        if (! $this->productOfStoreOrAbsent($request, (int) $store->id)) {
            return $this->deny($request);
        }

        $request->merge(['customer_id' => (string) $customerId, 'comment' => $this->plain($request->input('comment'))]);

        return $next($request);
    }

    /**
     * The slug store's OWN customer row for the signed-in shopper, matched exactly as `Utility::CustomerAuthCheck()` matches when it tells
     * the storefront this shopper is signed in here: same `email`, `store_id` = the slug store. Returns null when the store has no such
     * row, which is the case that still has to be refused -- there is then no customer of that store to attribute the comment to.
     *
     * Deliberately NOT a fallback to the session id: that is the cross-tenant write this guard exists to stop.
     */
    private function sameShopperInStore(object $customer, int $storeId): ?int
    {
        $email = $customer->email ?? null;

        if (! is_string($email) || $email === '' || $storeId <= 0) {
            return null;
        }

        /*
         * P2.5-PKG-E (F2). `whereNull('deleted_at')` -- WITHOUT IT THIS RESOLVES TO THE ARCHIVED
         * TWIN, and the docblock above was already claiming otherwise.
         *
         * This is a RAW query builder, so `Customer`'s `SoftDeletingScope` does not apply, and
         * `orderBy('id')` ascending takes the OLDEST matching row. An archived customer is always
         * older than the live one who replaced them. So for a store holding both -- a state
         * `CustomerController::store()` permits since P2.5-PKG-E narrowed its uniqueness rule to
         * live rows -- a storefront review or comment was attributed to the SOFT-DELETED customer
         * rather than the live one. Same store, so a wrong answer rather than a cross-tenant
         * write, but a wrong answer on an attribution.
         *
         * THE DOCBLOCK ABOVE SAYS THIS MATCHES `Utility::CustomerAuthCheck()`. That one is
         * ELOQUENT (`Utility.php:1079`), where the soft-delete scope DOES apply -- so the two
         * disagreed, and this line is what made them disagree. Raised by the tenant-authz review
         * of P2.5-PKG-E as a consequence of that repair rather than a pre-existing fault: a
         * trashed-ONLY row already resolved here, but a trashed row sitting beside a correct LIVE
         * one is new.
         */
        $id = DB::table('customers')
            ->where('store_id', $storeId)
            ->where('email', $email)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->value('id');

        return $id === null ? null : (int) $id;
    }

    private function threadRead(Request $request, Closure $next): Response
    {
        $customer = auth('customers')->user();

        if ($customer) {
            // the shopper reads their own thread, in the store the widget names (it must exist)
            $store = DB::table('stores')->where('id', $this->id($request->input('store_id')))->first(['id']);

            if (! $store) {
                return $this->deny($request);
            }

            $request->merge(['customer_id' => (string) $customer->id, 'store_id' => (string) $store->id]);

            return $next($request);
        }

        $user = auth('web')->user();

        if (! $user) {
            return $this->deny($request);
        }

        $customerId = $this->id($request->input('customer_id'));
        $storeId = $this->isOperator($user) ? $this->id($request->input('store_id')) : (int) getCurrentStore($user->id);

        if ($customerId === null || ! $storeId || ! $this->customerBelongsTo($customerId, $storeId)) {
            return $this->deny($request);
        }

        $request->merge(['customer_id' => (string) $customerId, 'store_id' => (string) $storeId]);

        return $next($request);
    }

    private function merchantReply(Request $request, Closure $next): Response
    {
        $user = auth('web')->user();

        if (! $user) {
            return $this->deny($request);
        }

        // NO operator exemption: the module stores the reply in the CALLER'S current store (Store::find(getCurrentStore())), so for the operator
        // (whose current store resolves to the default 1) an exemption would write a store-1 row for another store's customer.
        if (! $this->customerBelongsTo($this->id($request->input('customer_id')), (int) getCurrentStore($user->id))) {
            return $this->deny($request);
        }

        $request->merge(['comment' => $this->plain($request->input('comment'))]);

        return $next($request);
    }

    private function threadOfOwnCustomer(Request $request, Closure $next, mixed $customerId): Response
    {
        $user = auth('web')->user();

        if (! $user) {
            return $this->deny($request);
        }

        if (! $this->isOperator($user) && ! $this->customerBelongsTo($this->id($customerId), (int) getCurrentStore($user->id))) {
            return $this->deny($request);
        }

        return $next($request);
    }

    private function review(Request $request, Closure $next, mixed $slug): Response
    {
        $store = is_string($slug) ? DB::table('stores')->where('slug', $slug)->first(['id']) : null;

        if (! $store) {
            return $this->deny($request);
        }

        if (! $this->productOfStoreOrAbsent($request, (int) $store->id)) {
            return $this->deny($request);
        }

        // `store_id` is the slug's; `status` is the value the module's own form posts (1 = shown), not the visitor's choice
        $merge = ['store_id' => (string) $store->id, 'status' => '1'];

        // P1-SEC-34. This route is ANONYMOUS and the merchant's review table prints `description` through the DataTable's
        // rawColumns(['...','description','...']) -- i.e. UNESCAPED into the admin origin (ProductReviewDataTable:59). The module is
        // vendored, so the value is made safe at the door. `title` gets the same treatment because the same row is re-rendered by the
        // merchant's edit form. Only keys the caller actually SENT are rewritten, so an absent `title` stays absent and the module still
        // writes NULL for it rather than ''.
        //
        // ENCODED, NOT STRIPPED, and that is a correction to this task's first version. `strip_tags()` enters tag state on ANY '<' not
        // followed by whitespace and discards everything to the next '>' or end of string, so it silently truncated ordinary reviews --
        // measured on PHP 8.3.6: "Arrived in <2 days, great seller" became "Arrived in", and "<3" became '' and was then refused by the
        // module's own `description` => `required` rule for text containing no markup at all. The shopper saw the success message either
        // way. Encoding loses nothing and still executes nothing, because `description`'s only two consumers both decode exactly once:
        // the rawColumns cell is written with innerHTML, and the merchant's edit form renders through konekt/html's
        // `e($value, false)` (FormBuilder:573, double_encode OFF), so '&lt;2' stays '&lt;2' in the source and shows as '<2'.
        //
        // NOT applied to the comment path's plain(): `product_comments.comment` also has SERVER-escaped `{{ }}` sinks
        // (SpamPrevent reply.blade.php:169,175 and theme/icon_view.blade.php:286,292), which would then display a literal '&lt;'.
        foreach (['title', 'description'] as $field) {
            if ($request->exists($field)) {
                $merge[$field] = $this->encoded($request->input($field));
            }
        }

        $request->merge($merge);

        return $next($request);
    }

    /**
     * A STORE'S REVIEW SCREEN SHOWS ONLY REVIEWS OF ITS OWN ORDERS.  P01-B1 / P01-B2.
     *
     * `ReviewReminderController::orderReviewStore()` is anonymous by design -- the review link is
     * e-mailed after delivery and a guest order has no session to check -- so the control is the
     * SLUG, exactly as `review()` does it for ProductReview.
     *
     * THREE THINGS, AND THE THIRD IS THE ONE A "COMPARE, DON'T DERIVE" FIX WOULD HAVE MISSED:
     *
     *   1. the slug must name a store, or nothing is stored;
     *   2. the order the ciphertext resolves to must belong to THAT store -- the handler's own
     *      `Order::find()` has no predicate and `Order` is not in `config/tenancy.php`'s
     *      `scoped_models`, so this is the only place the question is asked;
     *   3. `store_id` is REPLACED with the slug store's id rather than merely compared against
     *      the body's. A guard that only refused a mismatch would leave the handler's
     *      `$request->store_id ?? 0` default in place when the body sends none, and the row would
     *      land in store 0 -- in no tenant, invisible to every merchant screen. That case was
     *      measured before the fix and is its own test.
     *
     * THE ID IS RESOLVED THE WAY THE HANDLER RESOLVES IT. `orderReviewStore()` reads the route's
     * `{order?}` and `Crypt::decrypt()`s it, so this reads the same parameter the same way; the
     * raw-integer form is accepted too for the reason `OrderDocumentAccessGuard::resolveOrderId()`
     * gives -- the encryption is not a control here (APP_KEY is published), authorization is the
     * store comparison below, and accepting both forms means the guard and the handler cannot
     * disagree about which row was authorised. A raw id the handler will then reject is refused
     * here as "not this store's" or passes to the handler's own DecryptException branch; either
     * way nothing is stored.
     *
     * NEVER A 401: deny() answers 403 JSON for a POST.
     */
    private function orderReview(Request $request, Closure $next, mixed $slug, mixed $order): Response
    {
        $store = is_string($slug) && $slug !== ''
            ? DB::table('stores')->where('slug', $slug)->first(['id'])
            : null;

        if (! $store) {
            return $this->deny($request);
        }

        $orderId = $this->orderIdFrom($order);

        if ($orderId === null) {
            return $this->deny($request);
        }

        /*
         * ASKED AS A SCOPED `exists()` RATHER THAN "READ THE store_id, THEN COMPARE IT IN PHP",
         * and the reason is an instrument rather than a preference. `RawQueryTenancyInventoryTest`
         * decides "scoped" by `str_contains($statement, 'store_id')`, so the read form -- which
         * names `store_id` as the COLUMN IT READS -- would have been counted as scoped while
         * carrying no predicate at all; that census records two earlier sites in exactly that
         * class. Putting the comparison in SQL makes the statement genuinely what the census says
         * it is, and it is the simpler question besides.
         *
         * A NULL `store_id` fails closed for free: `where('store_id', <id>)` never matches NULL.
         * That matters here -- `Order` is in no scope and `P01-LEDGER-PLT-02` records writers that
         * produced NULL-store rows -- so such an order is reviewable under no slug.
         *
         * "no such order" and "another store's order" deny identically and deliberately: the
         * status must not tell the two apart, which is `OrderDocumentAccessGuard::deny()`'s rule
         * for the same reason.
         */
        $ownOrder = DB::table('orders')
            ->where('id', $orderId)
            ->where('store_id', (int) $store->id)
            ->exists();

        if (! $ownOrder) {
            return $this->deny($request);
        }

        $request->merge(['store_id' => (string) $store->id]);

        return $next($request);
    }

    /** The order id a `{order}` parameter denotes -- encrypted or raw -- or null. */
    private function orderIdFrom(mixed $value): ?int
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            $decrypted = \Illuminate\Support\Facades\Crypt::decrypt($value);
        } catch (\Throwable $e) {
            $decrypted = null;
        }

        return $this->id($decrypted ?? $value);
    }

    /**
     * `product_id` is optional on BOTH forms (SpamPrevent requires only `comment`, ProductReview only `description`), so absence is
     * allowed -- but a value that is present must name a product of $storeId. Why that matters: `Product` carries NO global scope at
     * all (config/tenancy.php `scoped_models`), so an unchecked `product_id` lets a storefront write attach ANY tenant's product to a
     * row in this one, and nothing further downstream re-asks the ownership question.
     *
     * MEASURED, so the comment does not outlive the code it cites: the disclosure this looked like on
     * SpamPreventController::index does NOT happen there. index() builds `$result` (which is where its unscoped `Product::find()`
     * lives, derefed with no null check) but `spam-prevent::admin.index` renders only `<x-datatable>` -- `$result` is dead, and the
     * DataTable's own `product_id` renderer is both null-safe and htmlspecialchars-escaped. Probed with a real foreign product: its
     * name does not reach the page. The check is the tenant boundary, not a fix for a live leak on that screen.
     *
     * Normalises the value it accepts so the module stores the digits that were checked.
     */
    private function productOfStoreOrAbsent(Request $request, int $storeId): bool
    {
        $productId = $request->input('product_id');

        if ($productId === null || $productId === '') {
            return true;
        }

        $productId = $this->id($productId);

        if ($productId === null || ! DB::table('products')->where('id', $productId)->where('store_id', $storeId)->exists()) {
            return false;
        }

        $request->merge(['product_id' => (string) $productId]);

        return true;
    }

    private function customerBelongsTo(?int $customerId, int $storeId): bool
    {
        return $customerId !== null && $storeId > 0
            && (int) DB::table('customers')->where('id', $customerId)->value('store_id') === $storeId;
    }

    private function isOperator(User $user): bool
    {
        return strtolower(trim((string) $user->type)) === 'super admin';
    }

    private function id(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        return (is_string($value) && ctype_digit($value) && strlen($value) <= 18 && (int) $value > 0) ? (int) $value : null;
    }

    /** The comment as plain text: the modules print it unescaped in places, so markup is removed at the door. */
    private function plain(mixed $value): string
    {
        return is_string($value) ? trim(strip_tags($value)) : '';
    }

    /**
     * The review's text made inert for an HTML sink WITHOUT losing any of it -- see review()'s note for why encoding rather than
     * stripping, and for the two consumers that decode it exactly once. A non-string (e.g. `description[]=<script>`) becomes '', which the
     * module's own `required` rule then refuses, rather than being cast and stored.
     */
    private function encoded(mixed $value): string
    {
        return is_string($value) ? htmlspecialchars(trim($value), ENT_QUOTES, 'UTF-8') : '';
    }

    private function deny(Request $request): Response
    {
        $message = __('Permission denied');

        return $request->expectsJson() || $request->isMethod('post') || $request->ajax()
            ? response()->json(['status' => false, 'message' => $message], 403)
            : redirect()->back()->with('error', $message);
    }
}
