<?php

namespace App\Http\Middleware;

use App\Models\Store;
use App\Support\Saas\SubscriptionLifecycle;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * SAAS-004 — NO NEW ORDER ON A STORE WHOSE SUBSCRIPTION IS PAST THE GRACE PERIOD.
 *
 * "تقييد البيع الجديد بعد انتهاء فترة السماح، مع الحفاظ على الطلبات القائمة والتتبع والدعم" —
 * restrict NEW selling after the grace period, while PRESERVING existing orders, tracking and
 * support. Both halves are load-bearing and this middleware is only the first one: it is attached
 * to the six doors that open a new order and to nothing else.
 *
 * WHAT THE PLATFORM DID BEFORE, MEASURED. Nothing. The entire response to a lapsed subscription was
 * `assignPlan(1)` at the next login, which is a DOWNGRADE: it switches off stores past plan 1's
 * `max_stores` and leaves the rest selling. And `ActiveTheme::handle()`'s own
 * `abort('403', 'The store is not active.')` is commented out, so even a store with
 * `is_active = 0` still serves its storefront and still takes orders.
 *
 * THE DOORS — AND THIS LIST SAID **THREE** UNTIL 2026-12-04, WHICH IS THE CAUTIONARY HALF OF THE
 * PARAGRAPH. The three it named were right; "ENUMERATED FROM THE ROUTE TABLE" was the error,
 * because a route table tells you which routes exist and not which handlers write an order. The
 * three it omitted were therefore selling on day 15 of a lapse while these three refused. They
 * were found by inverting `LapsedSubscriptionSellingGuardTest` onto a census of every method in
 * `app/` that constructs or creates an `App\Models\Order`:
 *
 *   POST {storeSlug?}/process-order    `PaymentController::processOrder`  (`payment.process`)
 *   POST {storeSlug?}/whatsapp         `PaymentController::whatsapp`      (`user.whatsapp`)
 *   POST {storeSlug?}/telegram         `PaymentController::whatsapp`      (`user.telegram`)
 *   POST api/{slug}/place-order        `Api\ApiController::place_order`
 *   POST api/{slug}/place-order-guest  `Api\ApiController::place_order`
 *   POST api/{slug}/order-save         `Api\ApiController::ordersave`
 *
 * The first is what the shipped checkout posts to; `GAP-267` records the old
 * `{storeSlug?}/place-order` web route pointing at a method that does not exist and being
 * withdrawn. The relay pair is the checkout payment list's "WhatsApp"/"Telegram" option — the
 * shopper posts there instead of to `process-order` and `whatsapp()` writes an
 * `Order::SOURCE_STOREFRONT` row with no gateway anywhere in it. The last three are the storefront
 * API, which no client in either repository calls.
 *
 * THE EIGHT GATEWAY CONTINUATION WRITERS ARE NOT GATED, DELIBERATELY, and one of them is the same
 * method as a gated door, which is the measurement worth keeping. `Order::create` / `new Order()`
 * appears in the gateway controllers and each is the CONTINUATION of a checkout that already
 * passed a door above. Refusing there would reject a sale after the shopper's money had moved —
 * the worst failure mode available, and the opposite of what SAAS-004 asks. In particular
 * `ANY {storeSlug?}/get-payment-status` routes straight to `PaymentController::getProductStatus`,
 * the writer behind the gated `process-order`, and looks exactly like an ungated bypass: it is
 * not, because `store.payment.status` is built as a `return_url`, `callback_url` or `success_url`
 * **48 times** in `PaymentService`. It is the generic storefront return. Do not gate it. If the
 * owner later wants belt-and-braces there, it is a separate decision with a refund story attached.
 *
 * AND THE FOUR MERCHANT-SIDE WRITERS ARE NO LONGER AN OPEN QUESTION — DECIDED 2026-12-06. This
 * paragraph read *"FOUR MERCHANT-SIDE WRITERS ARE UNGATED PENDING AN OWNER RULING"* for nine days.
 * `OrderController::store`, `DashboardController::createOrderViaApi` and `PosController::store`
 * create orders with no shopper checking out and ARE new selling: they carry
 * `App\Http\Middleware\LapsedSubscriptionMerchantSellingGuard`, which is a SEPARATE middleware
 * from this one because the principal and the message differ — this guard refuses a shopper at a
 * storefront door and says the shop is not accepting orders; that one refuses the MERCHANT in
 * their own panel and says the subscription ended and how to restore it.
 * `OrderReplacement::cancelAndReplace` is deliberately still ungated: it replaces an order the
 * merchant already sold, which `SAAS-004`'s own text protects («مع الحفاظ على الطلبات القائمة»).
 * `docs/development/phase-6/PHASE-06-SAAS-004-SELLING-POLICY-QUESTION.md` §3a states the ruling
 * and its reasons, and
 * `LapsedSubscriptionSellingGuardTest::test_the_merchant_side_selling_gate_is_wired_and_inert_by_default()`
 * asserts it in both directions, so neither half can be undone quietly.
 *
 * THIS GUARD IS LIVE, AND THIS PARAGRAPH SAID IT WAS INERT UNTIL 2026-12-04. It read *"INERT UNTIL
 * THE OWNER SETS THE GRACE PERIOD. `config('saas.grace_period_days')` ships NULL ... attaching this
 * changes nothing for any live merchant"*. Owner decision `J27` settled the period at **14 days**
 * on 2026-11-30 and `config/saas.php` ships `env('SAAS_GRACE_PERIOD_DAYS', 14)`, so day 15 after a
 * lapse refuses on every door this is attached to, today, for every merchant. There is no open
 * question left in `config/saas.php`.
 *
 * `LapsedSubscriptionSellingGuardTest::test_with_no_grace_period_configured_a_lapsed_store_still_
 * sells` REMAINS and is still not to be "fixed" with a default — but it no longer holds the slice
 * inert. It pins a different reachable state: the value explicitly emptied (`SAAS_GRACE_PERIOD_DAYS=`
 * in an environment file), which `graceDays()` answers `null` for and which must stay a sell,
 * because with no period at all nothing knows when a restriction would begin.
 *
 * NEVER 401. The shipped Flutter client force-clears its session on any 401
 * (`lib/network/network.dart`'s `_handleUnauthorized`), so a subscription refusal must not be one —
 * the rule `EnsureCustomerAuthenticated` records at length. A JSON caller gets 403; a browser gets
 * a redirect back with a flash.
 *
 * THE STORE COMES FROM THE ROUTE, NEVER FROM REQUEST INPUT. CLAUDE.md records four separate
 * defects from a predicate built out of a caller-supplied `store_id`, and a caller who could name
 * the store this guard reads could name a paid-up one and sell on a lapsed storefront. The slug is
 * taken from the route parameter — the same segment that chose the handler — which is why this is a
 * middleware and not a check inside `processOrder()`.
 */
class LapsedSubscriptionSellingGuard
{
    /**
     * @param  string|null  $storeSlug  passed only by the direct-call tests; production reads the route
     */
    public function handle(Request $request, Closure $next, ?string $storeSlug = null): Response
    {
        $store = $this->resolveStore($request, $storeSlug);

        if (! SubscriptionLifecycle::restrictsNewSellingForStore($store)) {
            return $next($request);
        }

        /*
         * THE SHOPPER IS NOT THE PARTY AT FAULT and must not be told about the merchant's billing.
         * A subscription state is commercial information about a third party, so the message says
         * only that the store is not accepting orders.
         */
        $message = __('This store is not accepting new orders at the moment.');

        /*
         * THE MEDIUM IS CHOSEN BY THE ROUTE FIRST, AND BY THE CALLER'S HEADER ONLY AFTERWARDS.
         * `GAP-1403` item (g), closed 2026-12-05.
         *
         * This read `if ($request->expectsJson() || $request->ajax())` alone, so an `api/` caller
         * that sent no `Accept: application/json` fell through to `redirect()->back()`. The `api`
         * middleware group has no `StartSession`, so what that caller got was a **302 to `/` and a
         * flash nobody can read** -- measured, on a path where every other answer in the product is
         * JSON.
         *
         * Asking the route is the same rule `CLAUDE.md` §1 records for `P1-SEC-73`: *"decide
         * 'panel' by the route (`PlatformUploadPolicy::panelSession()`), never by
         * `auth('web')->check()`"*. An `Accept` header is caller-supplied in exactly that way, and
         * *"is this an API door"* has an answer nothing outside the application can influence --
         * the path the router matched. The header still decides for the storefront's own doors,
         * where a browser and an XHR both legitimately arrive and only the caller knows which.
         *
         * WHAT IS DELIBERATELY NOT CHANGED. The status stays 403 -- never 401, for the reason in
         * this class's docblock -- and the envelope stays `{status: false}` rather than
         * `ApiResponser`'s `{status: 0}` at 200. That difference is the other half of `GAP-1403`
         * (g) and is a public API compatibility question, which `CLAUDE.md` §2 reserves to the
         * owner; it is restated in `PHASE-06-SAAS-004-SELLING-POLICY-QUESTION.md` rather than
         * decided here. Latent either way: no endpoint in
         * `tests/Support/ApiContract/manifests/flutter-endpoints.json` names any of the three API
         * doors.
         */
        if ($this->isApiDoor($request) || $request->expectsJson() || $request->ajax()) {
            return response()->json([
                'status' => false,
                'message' => $message,
                'data' => [],
            ], 403);
        }

        return redirect()->back()->with('error', $message);
    }

    /**
     * Is this one of the API doors, as the ROUTER sees it rather than as the caller claims?
     *
     * THE MATCHED ROUTE IS THE KEY, AND THE PATH IS ONLY THE FALLBACK. `routes/api.php` is mounted
     * by `bootstrap/app.php`'s `withRouting(api: ...)`, which puts every route in it inside the
     * `api` middleware group -- so `gatherMiddleware()` naming `api` is a fact about the route the
     * router dispatched and about nothing a caller can send. When no route is bound at all, which
     * is how this middleware is driven directly from a test, the decoded path is asked instead.
     *
     * THIS READ `$request->is('api/*')` ALONE UNTIL 2026-12-05, and its own docblock then claimed
     * the prefix "covers all three gated API doors ... and no storefront one". An independent
     * review challenged the second clause: `Store::RESERVED_SLUGS` is `['platform']`, so nothing
     * stops a merchant naming their store "API", and that store's own checkout path would then
     * begin `api/` and satisfy `api/*`.
     *
     * MEASURED BEFORE ACTING ON IT, AND THE PREDICTED DEFECT IS NOT REACHABLE -- for a reason
     * neither the reviewer nor I had in view. A single-segment path under the `api` prefix is
     * swallowed by `routes/api.php`'s own `api/{slug}` base-url endpoint before any storefront route
     * is considered: `POST /api/whatsapp` answers HTTP 200 with
     * `{"message":"Base url get successfully."}`. So a store named "API" never reaches this
     * middleware from its storefront at all, and the medium was never wrong for it. The claim is
     * recorded here as REFUTED rather than deleted, because the next reader will reason as the
     * reviewer did.
     *
     * SO WHY KEY ON THE ROUTE AT ALL, HONESTLY: no reachable input distinguishes the two keys
     * today, and nothing can assert the difference. What the route key buys is the removal of a
     * divergence class rather than a fix. `Str::is()` always matches with the `u` modifier while
     * Symfony's compiled route regex does not (`RouteCompiler::compilePattern()` adds `u` only for
     * the `utf8` option, which Laravel never sets), so a path carrying invalid UTF-8 can match
     * `api/{slug}/place-order` while `is('api/*')` answers false. That is unreachable too --
     * `resolveStore()` resolves no store for such a slug, so `handle()` has already returned
     * `$next($request)` -- and it is the same shape as `F1`, where a trimmed-versus-untrimmed slug
     * diverging between `Request::is()` and the router WAS a live bypass. One line to stop asking a
     * question whose two answers can come apart is worth paying; claiming it fixed something is
     * not.
     *
     * WHAT THE SUITE DOES HOLD. `test_the_medium_is_decided_by_the_matched_route_with_no_accept_header`
     * drives both branches through the real router with NO `Accept` header, so if this method's
     * route arm ever stops recognising the group -- a framework upgrade changing
     * `gatherMiddleware()`, say -- the no-header API caller falls back to a 302 with an unreadable
     * flash and that case goes red. Confirmed by mutation: keying on a middleware name that is not
     * there gives 2 failed / 22 passed.
     *
     * No list of route NAMES is kept here either way: a list of names is the "dangerous spellings"
     * shape this repository records as always short by one.
     */
    private function isApiDoor(Request $request): bool
    {
        $route = $request->route();

        if ($route !== null) {
            return in_array('api', (array) $route->gatherMiddleware(), true);
        }

        return $request->is('api/*');
    }

    /**
     * The store this request is addressed to, from its ROUTE.
     *
     * Both route shapes are handled because the three gated doors do not spell the parameter the
     * same way: `routes/customer.php` uses `{storeSlug?}` and `routes/api.php` uses `{slug}`.
     * `getStore()` would read only `storeSlug`, so the API doors would silently resolve null and
     * the guard would pass everything — a gate that is attached and does nothing.
     */
    private function resolveStore(Request $request, ?string $storeSlug): ?Store
    {
        $slug = $storeSlug
            ?? $request->route('storeSlug')
            ?? $request->route('slug');

        if (! is_string($slug)) {
            return null;
        }

        /*
         * TRIMMED BEFORE THE LOOKUP, AND IT USED NOT TO BE — A BYPASS OF THIS GUARD, found by an
         * independent review on 2026-12-04, the day the relay doors were wired to it.
         *
         * This block read `if (! is_string($slug) || trim($slug) === '') { return null; }` and then
         * queried `Store::where('slug', $slug)` with the UNTRIMMED value. So it trimmed to decide
         * whether to look, and did not trim to look. `PaymentController::whatsapp()` assigns
         * `trim($slug)` and resolves from that, so `POST /%20<slug>/whatsapp` gave this method a
         * slug matching no row — and an unresolvable store answers **false** in
         * `SubscriptionLifecycle::restrictsNewSellingForStore()`, deliberately, so that an
         * unreadable case can never refuse a paid-up store. The guard therefore failed OPEN while
         * the handler went on to resolve the lapsed store and write the order. Measured: HTTP 200,
         * no refusal.
         *
         * WHY THIS IS SAFE IN BOTH DIRECTIONS, which is the only reason to normalise here at all.
         * Trimming can only make this method resolve MORE stores, so it can only ever refuse more —
         * and it can only refuse a store that `restrictsNewSellingForStore()` says is past grace.
         * On the four doors whose handlers use `getStore()` (which does not trim) a padded slug
         * resolves nothing in the handler either, so those requests were already refused there and
         * now get this guard's sentence instead of "Store not found": both refuse, no sale either
         * way. `LapsedSubscriptionSellingGuardTest::test_a_padded_slug_does_not_refuse_a_paid_up_
         * store` pins the direction.
         *
         * THE STILL-BLANK CASE STAYS HERE AND IS REFUSED IN THE HANDLER. A whitespace-only segment
         * leaves this method nothing to resolve and it returns null, as before. It is NOT fixed by
         * reading the posted `slug`: CLAUDE.md §1 records four defects from a tenant predicate
         * built out of caller-supplied input, and this guard's whole contract is that the store
         * comes from the route. `PaymentController::whatsapp()` refuses a present-but-blank
         * segment instead, which is where the body fallback lives.
         */
        $slug = trim($slug);

        if ($slug === '') {
            return null;
        }

        return Store::where('slug', $slug)->first();
    }
}
