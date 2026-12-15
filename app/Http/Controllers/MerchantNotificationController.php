<?php

namespace App\Http\Controllers;

use App\Models\StoreNotification;
use App\Policies\UserPolicy;
use App\Services\MerchantPermissions;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * P2-06-3 -- the merchant's notifications on the WEB. Workstream H.
 * =============================================================================================
 *
 * THE ROWS ALREADY EXISTED AND THE WEB COULD NOT SEE THEM. `store_notifications` is written by
 * `App\Services\StoreNotificationService` on every order created and every order paid, and the
 * shipped Flutter app reads them through `GET api/admin/notification`
 * (`Api\DashboardController::noti`). Nothing in the merchant web admin read them at all -- so a
 * merchant who works at a desk had no notifications and a merchant with the app had them. This
 * closes that half of the parity, against the SAME TABLE, without a schema change and without
 * touching the API the app depends on.
 *
 * TENANCY IS EXPLICIT, AND THERE IS NOTHING ELSE. `StoreNotification` is **not** in
 * `config/tenancy.php`'s `scoped_models`, so `StoreScope::isActiveFor()` short-circuits and the
 * model adds NO predicate for any principal. The `where('store_id', ...)` in every query below
 * is the only control. The store comes from the authenticated principal --
 * `getCurrentStore($user->id)`, with the id passed explicitly because the no-argument form reads
 * the MUTABLE default guard -- never from request input.
 *
 * READING ACROSS STORES IS THE OPERATOR'S CONTRACT; WRITING ACROSS THEM IS NOT. `scope()` omits
 * the store predicate for an operator, which is right for the three reads. `markAllRead` adds one
 * back explicitly, because a mass `update()` with no tenant predicate is one button that clears
 * every merchant on the platform.
 *
 * AND AN UNRESOLVED TENANT IS REFUSED rather than queried. A principal with no current store
 * would otherwise reach `where('store_id', null)`; that compiles to `IS NULL` and happens to
 * match nothing today, but relying on that is relying on an accident. The operator is exempt,
 * because reading across stores is their contract.
 *
 * PERMISSION IS BY NOTIFICATION TYPE, NOT BY SCREEN, and that is the substantive decision here.
 * A notification is not a neutral envelope: `order_created`'s own message carries an order
 * reference, and its `data` payload carries `final_price`, `payment_type` and `payment_status`.
 * Letting a staff member who may not open the order list read the notification about it would
 * route around `Manage Order` through the bell. So each type names the permission it needs, the
 * list is filtered to the types the caller holds, and -- operator first, because Laratrust has
 * no super-admin bypass.
 *
 * AN UNREGISTERED TYPE IS REFUSED, deliberately, and `MerchantNotificationAuthorizationTest`
 * pins the registry so adding a type to the service FAILS A TEST rather than silently
 * publishing an unguarded one to the web. Refusing is the safe direction for a row that may
 * carry a price or a customer's name; the cost is that a new type needs one line here, which is
 * exactly the review this is for.
 *
 * WHAT IS NOT CHANGED, AND WHY -- AND THIS PARAGRAPH SAID "THE API IS UNTOUCHED" UNTIL
 * `P02-K12` (2026-12-06), WHICH IS NO LONGER TRUE. `Api\DashboardController::noti` still returns
 * `count` as the TOTAL number of notifications this caller may read, and the shipped Flutter app
 * still diffs it against a locally-stored previous total
 * (`NotificationController._calculateUnreadCount`) when nothing better is offered -- so `count`
 * keeps its meaning and that arithmetic is intact. What changed is ADDITIVE in both directions:
 * `noti()` now also carries `unread_count`, the real unread figure, which a client that does not
 * know the key ignores; and the two writers below are reachable from the app through
 * {@see apiMarkRead()} / {@see apiMarkAllRead()}, which are adapters over them and not a second
 * implementation. Marking a row read is still safe for a client reading only `count`, precisely
 * because that number is a total, which marking does not change.
 */
class MerchantNotificationController extends Controller
{
    /*
     * `P02-K12`. The two API adapters at the bottom of this class answer the shipped app's
     * envelope, which is `ApiResponser`'s and nothing else's. See `apiMarkRead()`.
     */
    use ApiResponser;

    /** How many the bell shows. The full list is its own screen. */
    private const FEED_LIMIT = 8;

    /**
     * THE REGISTRY: which permission each notification type requires.
     *
     * Both current types are order notifications and both name `Manage Order` -- the permission
     * the ORDER LIST gates on (`OrderController::index`), so the bell cannot be a way around the
     * list.
     *
     * THE ORDER PREVIEW GATES ON SOMETHING ELSE: `Show Order`, via `mayUseOrderScreen`
     * (`OrderController::order_preview`). An earlier version of this note said the two were the
     * same permission, which was wrong -- found by the independent review. The consequence is
     * not a hole (the preview fails closed on its own) but a "View order" button that answers
     * 403, so the view is told separately whether this caller holds `Show Order` and omits the
     * button when they do not.
     *
     * A type absent from this map is refused; see the class note.
     *
     * @var array<string, string>
     */
    public const TYPE_PERMISSIONS = [
        'order_created' => 'Manage Order',
        'order_paid' => 'Manage Order',
        /*
         * D-22. A gateway capture that produced no order, because the basket named a product or
         * variant row that had been deleted. `Manage Order` for the same reason as the two above:
         * the message names a gateway and an amount, so letting a staff member who may not open
         * the order list read it would route money information around that permission through
         * the bell. `Show Order` is NOT the right gate here -- there is no order to show, which
         * is the whole content of the notification.
         */
        'payment_needs_attention' => 'Manage Order',
        /*
         * `P4-F093`. A shopper has asked to return items from an order.
         *
         * `Manage Order Refund Request` AND NOT `Manage Order`, for the same reason
         * `payment_needs_attention` records for its own choice: this notification is a CLAIM
         * AGAINST THE MERCHANT'S MONEY, and the permission that governs acting on it is the refund
         * one. Gating it on `Manage Order` would route a refund claim to staff who cannot open the
         * refund list, through the bell -- the permission routed around rather than enforced.
         *
         * The permission name is the one `index()` and `canManageRefunds()` already use, and
         * unlike the finance names it IS created by `Utility::addNewData()`, so this gate works on
         * a database built from source.
         */
        'refund_requested' => 'Manage Order Refund Request',
        /*
         * ANA-009. A figure of the merchant's own has fallen below a floor the merchant set.
         *
         * `Manage Reports` AND NOT `Manage Order`, which is the opposite choice from the row above
         * and for a reason that is about audience rather than about money. The message does name an
         * amount -- so does `payment_needs_attention` -- but THIS amount is one the reader can
         * already see: it is a tile on `/analytics`, and both that screen and the form that sets
         * the floor are gated by `ReportPermission`, which resolves to this same seeded
         * `Manage Reports`. Gating the alert on `Manage Order` would NARROW it incoherently: a
         * staff member who may read `Payments received` on the screen, and may configure the alert
         * about it, could not read the alert when it fired. Nothing is widened either -- the
         * audience is exactly the screen's.
         *
         * `Manage Reports` is seeded (`Utility::addNewData()`), which matters more than it sounds:
         * a permission name absent from the seed cannot exist as a row and evaluates false for
         * EVERYBODY, the tenant owner included. That exact lockout has happened in this repository.
         */
        'metric_threshold_breached' => 'Manage Reports',
        /*
         * `SAAS-002`. The platform declined this merchant's plan request, and why.
         *
         * `Manage Plan` AND NOT `Manage Order`: the content is a plan name, a billing period and
         * the platform's own sentence about a subscription decision, and `Manage Plan` is the
         * permission the merchant's subscription screen (`SubscriptionController::index()`) and the
         * plan list (`PlanController::index()`) already gate on -- so the bell is not a way around
         * either. Nothing is widened: the audience is exactly those two screens'.
         *
         * `Manage Plan` is seeded by `Utility::addNewData()`'s `$companyNewPermission`, which
         * matters more than it sounds: a permission name with no row evaluates false for EVERYBODY,
         * the tenant owner included, and that lockout has happened in this repository.
         */
        'plan_request_declined' => 'Manage Plan',
    ];

    /** The full-page list. */
    public function index(Request $request)
    {
        $user = auth()->user();

        if ($user === null) {
            return redirect()->route('login');
        }

        $context = $this->context($user);

        if ($context === null) {
            // No tenant resolved: an empty screen, not a query. See the class note.
            return view('notification.index', [
                'notifications' => collect(),
                'unread' => 0,
                'readableTypes' => [],
                'noTenant' => ! UserPolicy::isOperator($user) && empty(getCurrentStore($user->id)),
                'mayOpenOrders' => false,
            ]);
        }

        [$isOperator, $storeId, $types] = $context;

        return view('notification.index', [
            'notifications' => $this->newestFirst($this->scope($storeId, $isOperator, $types))
                ->limit(50)
                ->get(),
            'unread' => $this->unreadCount($storeId, $isOperator, $types),
            'readableTypes' => $types,
            'noTenant' => false,
            // SEPARATE FROM THE TYPE GATE, because the preview gates on `Show Order` and the
            // notification on `Manage Order`. A caller can hold one and not the other.
            'mayOpenOrders' => $isOperator || $user->isAbleTo('Show Order'),
        ]);
    }

    /**
     * The bell's JSON: the unread count and the latest few.
     *
     * Rendered server-side into strings the client only has to place, because the client has no
     * translator and no currency formatter -- the same reason the panel component takes its
     * loading and error text as props.
     */
    public function feed(Request $request): JsonResponse
    {
        $user = auth()->user();

        if ($user === null) {
            return response()->json(['unread' => 0, 'items' => []], 403);
        }

        $context = $this->context($user);

        if ($context === null) {
            return response()->json(['unread' => 0, 'items' => []]);
        }

        [$isOperator, $storeId, $types] = $context;

        $items = $this->newestFirst($this->scope($storeId, $isOperator, $types))
            ->limit(self::FEED_LIMIT)
            ->get()
            ->map(fn (StoreNotification $n) => [
                'id' => $n->id,
                'title' => (string) $n->title,
                'message' => (string) $n->message,
                'read' => (bool) $n->is_read,
                'when' => $n->created_at ? $n->created_at->diffForHumans() : null,
                'href' => $this->hrefFor($n),
            ])
            ->all();

        return response()->json([
            'unread' => $this->unreadCount($storeId, $isOperator, $types),
            'items' => $items,
        ]);
    }

    /** Mark one notification read. POST, because it changes state. */
    public function markRead(Request $request, $id)
    {
        $user = auth()->user();

        if ($user === null) {
            return response()->json(['message' => __('Permission denied.')], 403);
        }

        $context = $this->context($user);

        if ($context === null) {
            return response()->json(['message' => __('Notification not found.')], 404);
        }

        [$isOperator, $storeId, $types] = $context;

        // `filter_var`, not `is_numeric`: is_numeric accepts '5.9' and rejects '5abc', while
        // MySQL coerces '5abc' to row 5 in a `WHERE id = ?` comparison.
        $notificationId = filter_var($id, FILTER_VALIDATE_INT);

        if ($notificationId === false || $notificationId <= 0) {
            return response()->json(['message' => __('Notification not found.')], 404);
        }

        /*
         * THE SAME PREDICATE AS THE READ, not a weaker one. The row is found through
         * `scope()`, so a notification of a type this caller may not read cannot be marked
         * either -- a write gated more loosely than the read it accompanies is how a guard
         * authorises one row while the handler touches another.
         */
        $notification = $this->scope($storeId, $isOperator, $types)
            ->where('id', $notificationId)
            ->first();

        if ($notification === null) {
            return response()->json(['message' => __('Notification not found.')], 404);
        }

        $notification->is_read = true;
        $notification->save();

        return $this->marked($request, $this->unreadCount($storeId, $isOperator, $types));
    }

    /** Mark every notification this caller can read, read. */
    public function markAllRead(Request $request)
    {
        $user = auth()->user();

        if ($user === null) {
            return response()->json(['message' => __('Permission denied.')], 403);
        }

        $context = $this->context($user);

        if ($context === null) {
            return $this->marked($request, 0);
        }

        [$isOperator, $storeId, $types] = $context;

        /*
         * THE WRITE IS ALWAYS CONFINED TO ONE STORE, including for the operator -- and the
         * operator is the whole reason this is not just `scope()`.
         *
         * `scope()` deliberately omits the store predicate for an operator, because reading
         * across stores is their contract and every other controller here treats them that way.
         * A WRITE is a different contract. Without this limb one POST by a `super admin` flipped
         * `is_read` on EVERY tenant's rows -- clearing every merchant's badge at once, with no
         * mark-unread anywhere to undo it. Found by the independent review; the comment that
         * used to sit here claimed the opposite of what the code did.
         *
         * `$user->current_store` DIRECTLY, not `$storeId`. `getCurrentStore()` answers the
         * literal **1** for a `super admin` whose `current_store` is empty
         * (`app/Helper/helper.php:636-637`), so confining the write through it would silently
         * mass-mark whichever tenant happens to be store 1. An operator who is not looking at a
         * store marks nothing, which is the honest answer: "all" has no referent.
         */
        $writeStore = $isOperator ? $user->current_store : $storeId;

        if (empty($writeStore)) {
            return $this->marked($request, $this->unreadCount($storeId, $isOperator, $types));
        }

        // Scoped, so "all" means all of THIS store's and of the types this caller may read.
        $this->scope($storeId, $isOperator, $types)
            ->where('store_id', $writeStore)
            ->where('is_read', false)
            ->update(['is_read' => true, 'updated_at' => now()]);

        return $this->marked($request, $this->unreadCount($storeId, $isOperator, $types));
    }

    // ============================================================= the admin API's two adapters

    /**
     * `P02-K12` — `POST api/admin/notification/mark-as-read`, FOR THE SHIPPED FLUTTER ADMIN APP.
     * =============================================================================================
     *
     * WHAT WAS WRONG, IN THE APP'S OWN WORDS. `NotificationController.markAsRead` mutated an
     * in-memory list and a `Prefs` set of "tapped" ids and **made no request**, so every reading a
     * merchant did was destroyed by the next refresh, a second device never saw it, and the web
     * bell above never moved. `store_notifications.is_read` is a column the server owns and this
     * class already reads and writes it; what was missing was a route the app could reach.
     *
     * THIS IS AN ADAPTER AND DELIBERATELY NOT A SECOND IMPLEMENTATION. It reads one request key,
     * parses it, and delegates to {@see markRead()} — which already settles four things that took
     * an independent review to get right, all four recorded in its own comments: the write is
     * scoped by **the same predicate as the read** (`scope()`), so a notification of a type this
     * caller may not read cannot be marked either; `markAllRead()`'s write is confined to ONE
     * STORE EVEN FOR THE OPERATOR; it reads `$user->current_store` directly because
     * `getCurrentStore()` answers the literal `1` for an operator with an empty `current_store`;
     * and it parses the id with `filter_var(FILTER_VALIDATE_INT)` rather than `is_numeric`,
     * because MySQL coerces `'5abc'` to row 5. A copy of that guard here would be a second place
     * for all four to be got wrong.
     *
     * THE ID COMES FROM THE BODY AND THE SHAPES DISAGREE, WHICH IS THE WHOLE OF THIS METHOD.
     * `markRead(Request $request, $id)` takes the id as a **method argument**, i.e. the route
     * parameter, and the app sends it in the body. `$request->input('notification_id')` is an
     * EXPLICIT read of the input bag and is not the `Request::__get` hazard CLAUDE.md records —
     * that one is `$request->id` resolving to the posted body *while a route parameter of the same
     * name exists*, which is a question about which of two values you get. There is one value
     * here and it is named.
     *
     * `store_id` IN THE BODY IS A SELECTOR, NOT A CREDENTIAL, AND IS THEREFORE NOT READ AT ALL.
     * The store comes from the authenticated principal inside `context()` — the same source the
     * READ endpoint the app lists from uses (`Api\DashboardController::noti()` scopes on
     * `$user->current_store`). So the two agree by construction, and a predicate built out of
     * caller-supplied input — the shape behind four defects in this codebase — never exists. The
     * app sends the key and documents it as a selector; nothing here widens on it. A consistency
     * check against it was considered and refused: it could only ever REFUSE a request the read
     * endpoint would have answered for the same store, which is a new refusal for a client that
     * is already coherent with itself.
     *
     * 404 IS WHAT THE CONTRACT ASKS FOR, AND THE COST IT USED TO HAVE IN THE CLIENT IS NOW A
     * REQUIREMENT ON THIS BODY — CORRECTED 2026-12-06, AND THE CORRECTION IS THE POINT.
     * `LANE-J-BACKEND-CONTRACT-REQUESTS.md` requests *"absent row / unreadable type: 404"*, which
     * is both the HTTP-correct answer and the one `markRead()` already gives.
     *
     * THIS PARAGRAPH USED TO SAY the client reads *404 alone* as "this server does not have the
     * endpoint" and then sends no further write that session. That was true when it was measured
     * and is **no longer true**: re-read from the shipped app (read-only) on 2026-12-06,
     * `NotificationReadState.supportAfterFailure(current, reason, {required carriedApiEnvelope})`
     * latches `NotificationReadSupport.deviceOnly` only when `FailureReason.notFound` arrives
     * **without** this API's envelope, and `carriedApiEnvelope` comes from `apiEnvelopePresent()`
     * (`lib/network/result.dart`), which whitelists a recognised `status`/`success` key and reads
     * every other shape — an empty body, a proxy's HTML, a JSON array, Laravel's own
     * `{"message":"The route … could not be found."}` — as a routing answer. So the app has closed
     * its half, and a stale notification id now costs one row rather than the session.
     *
     * WHAT THAT LEAVES HERE IS AN OBLIGATION, NOT A DISAGREEMENT: this door's 404 must carry the
     * envelope. `error(..., 404)` does; an `abort(404)` or a `noContent(404)` in its place would be
     * the same status code, would satisfy every status-code assertion in
     * `NotificationReadStateApiDoorTest`, and would turn server-backed read state off for a whole
     * session in the shipped app. That is why it is pinned by REASON rather than by code, in
     * `tests/Contract/NotificationRefusalCarriesTheApiEnvelopeContractTest`, which is red on
     * exactly that substitution (measured). The cross-repo entry for Lane J's document — which
     * lives in the app repository, readable from here but not writable — is
     * `docs/development/phase-2/LANE-N-CLIENT-SIDE-FINDINGS-FOR-LANE-J.md`.
     */
    public function apiMarkRead(Request $request)
    {
        /*
         * STRICT: `filter_var(FILTER_VALIDATE_INT)` and not `is_numeric`, which accepts `'5.9'`
         * and rejects `'5abc'` while MySQL coerces `'5abc'` to row 5 in a `WHERE id = ?`.
         *
         * **AND IT IS A SECOND PARSE THAT CANNOT CURRENTLY DISAGREE WITH THE FIRST — SAID OUT
         * LOUD, BECAUSE A CHECK NO TEST CAN FAIL IS A TRAP RATHER THAN DEPTH.** `markRead()` makes
         * the identical call on whatever it is handed, so deleting these four lines and delegating
         * `$request->input('notification_id')` raw leaves every case in
         * `NotificationReadStateApiDoorTest` green -- MEASURED, 16 passed, including the seven
         * hostile ids. It is kept so that this door's parse does not depend on the delegate's
         * continuing to make it (the web route reaches `markRead()` with a ROUTE parameter, which
         * is a different intake), and it is documented as redundant so nobody reads it as the
         * thing that makes the hostile ids safe. The guard's own parse is that thing.
         */
        $notificationId = filter_var($request->input('notification_id'), FILTER_VALIDATE_INT);

        if ($notificationId === false || $notificationId <= 0) {
            return $this->error(['message' => __('Notification not found.')], __('fail'), 404);
        }

        return $this->apiShape(
            $this->markRead($this->wantingJson($request), $notificationId),
            __('Notification marked as read.')
        );
    }

    /**
     * `P02-K12` — `POST api/admin/notification/mark-all-as-read`.
     *
     * One body key, `store_id`, and it is the same selector `apiMarkRead()` does not read, for the
     * same reason. {@see markAllRead()} carries the limb that confines the mass write to one store
     * even for the platform operator; without it one POST by a `super admin` flipped `is_read` on
     * every tenant's rows, with no mark-unread anywhere to undo it.
     *
     * A CALLER WHO MAY READ NOTHING GETS `{status: 1, unread_count: 0}` AND NOT A REFUSAL, which
     * is `markAllRead()`'s own answer for an unresolved context and is honest: the count of unread
     * rows this principal may read really is zero, and nothing was written. The app adopts the
     * figure and stops guessing from a device-local total.
     */
    public function apiMarkAllRead(Request $request)
    {
        return $this->apiShape(
            $this->markAllRead($this->wantingJson($request)),
            __('All notifications marked as read.')
        );
    }

    /**
     * The same request, asking for JSON.
     *
     * `marked()` answers a REDIRECT unless `expectsJson()`, because the web list posts a real
     * `<form>` and must work with no JavaScript. A token-bearing client that omits
     * `Accept: application/json` — which is not hypothetical: Laravel's own `post()` test helper
     * sends no Accept header at all — would otherwise get a 302 here and `apiShape()` would have
     * no count to read. Duplicating rather than mutating, so nothing downstream (`AdminApiLog`)
     * sees a request whose headers this method rewrote.
     */
    private function wantingJson(Request $request): Request
    {
        $json = $request->duplicate();
        $json->headers->set('Accept', 'application/json');

        return $json;
    }

    /**
     * The web writers' answer, in the shipped app's envelope.
     *
     * `marked()` IS NOT CHANGED AND MUST NOT BE. The bell's fetch
     * (`resources/views/components/...`) and the no-JavaScript `<form>` on the notification list
     * both depend on its two shapes — `{'unread': N}` and a redirect — so the translation belongs
     * here, on the API's own side of the seam.
     *
     * WHY EACH CODE MAPS WHERE IT DOES:
     *
     *   200 + `unread`   the write happened        `{status: 1, data: {message, unread_count}}`
     *   403             no `User` on the `web` guard (a shopper's or driver's token passes
     *                   `custom.auth` and lands in another guard)   403 + `{status: 0}`
     *   404             no tenant, no readable type, or no such row          404 + `{status: 0}`
     *
     * **NEVER 401, ON ANY PATH.** The shipped app force-clears its session on any 401
     * (`network.dart`'s `case 401:` calls `onUnauthorized()`), so a 401 for a merchant who may not
     * read a notification type would sign them out of the whole app. `custom.auth`'s own 401 for a
     * MISSING token is unchanged and is correct — that is a token that is not there.
     *
     * `unread_count` IS THE REAL UNREAD FIGURE, taken from the writer's own `unreadCount()` over
     * the permitted set, and it is ABSENT on a refusal rather than `0`: the client reads an absent
     * count as "keep what you have", and a `0` sent to mean "unknown" would clear a merchant's
     * badge. Hence `error()` here and never `success()` with a zero.
     */
    private function apiShape(Response $answer, string $message)
    {
        $status = $answer->getStatusCode();
        $body = $answer instanceof JsonResponse ? (array) $answer->getData(true) : [];

        if ($status === 200 && array_key_exists('unread', $body)) {
            /*
             * `success()` also emits a top-level `max_price: 0` — measured, not assumed, and it is
             * on every `success()` response this API sends. Reusing the trait keeps one envelope
             * for the whole admin API rather than inventing a second shape for two routes.
             */
            return $this->success([
                'message' => $message,
                'unread_count' => (int) $body['unread'],
            ]);
        }

        return $this->error(
            ['message' => (string) ($body['message'] ?? __('Notification not found.'))],
            __('fail'),
            in_array($status, [403, 404], true) ? $status : 200
        );
    }

    /**
     * THE PAGE WORKS WITHOUT JAVASCRIPT, so the two marks answer in whichever shape the caller
     * asked for.
     *
     * `resources/views/notification/index.blade.php` posts a real `<form>` with a token -- so a
     * browser with no script, or a script that failed to load, still marks the row and lands
     * back on the list rather than staring at a JSON body. The bell's fetch sends
     * `Accept: application/json` and gets the count it needs to redraw the badge.
     *
     * `expectsJson()`, not `ajax()`: yajra's own leg-picking in this codebase requires BOTH
     * `ajax()` and `wantsJson()`, and a request carrying only `X-Requested-With` silently takes
     * the wrong branch. Here the question is only what the caller can read, which is the Accept
     * header.
     */
    private function marked(Request $request, int $unread)
    {
        if ($request->expectsJson()) {
            return response()->json(['unread' => $unread]);
        }

        return redirect()->back();
    }

    /**
     * NEWEST FIRST, BY `created_at` AND THEN BY ID. P2-06-3.
     *
     * `orderByDesc('id')` alone is reverse-chronological ONLY while ids and timestamps ascend
     * together. They normally do -- but relying on that is relying on an accident, and the
     * Flutter sibling (`Api\DashboardController::noti`) orders by `latest()`, i.e. `created_at`.
     * Two surfaces reading one table should not disagree about which notification is newest.
     *
     * FOUND BY LOOKING AT A SCREENSHOT. The P2-06-3 fixture happened to create rows whose ids
     * ascend while their timestamps descend, and the rendered feed showed the OLDEST row at the
     * top. The fixture was unrealistic; the ordering was fragile; both are fixed.
     *
     * The id is kept as a TIEBREAK, not as the key: `created_at` has second precision here, so
     * two notifications written in the same second would otherwise come back in whatever order
     * the engine chose, which is how a list flickers between page loads.
     */
    private function newestFirst($query)
    {
        return $query->orderByDesc('created_at')->orderByDesc('id');
    }

    // =============================================================================== internals

    /**
     * `[$isOperator, $storeId, $readableTypes]`, or null when this principal must be served
     * nothing at all.
     *
     * One place, so the four handlers above cannot drift: three of them used to be the shape
     * that has produced the most defects in this codebase -- authenticate, then act on request
     * input.
     *
     * @return array{0: bool, 1: mixed, 2: array<int, string>}|null
     */
    private function context($user): ?array
    {
        $isOperator = UserPolicy::isOperator($user);
        $storeId = getCurrentStore($user->id);

        if (! $isOperator && empty($storeId)) {
            return null;
        }

        $types = $this->readableTypes($user, $storeId);

        /*
         * No readable type means no readable row. Returning null keeps every handler from having
         * to special-case an empty `whereIn`, which in SQL matches nothing anyway -- but saying
         * so explicitly is cheaper to read than relying on that.
         *
         * BOTH NULL CAUSES LOOK THE SAME HERE AND MUST NOT LOOK THE SAME TO THE MERCHANT.
         * `index()` therefore computes `noTenant` separately: a merchant whose store was deleted
         * was being told "your role does not include reading them", which is a different and
         * wrong explanation. Found by the independent review.
         */
        if ($types === []) {
            return null;
        }

        return [$isOperator, $storeId, $types];
    }

    /**
     * The notification types this caller may read IN THIS STORE, from the web bell's own registry.
     *
     * F181 RESIDUAL, 2026-10-30 — THE STORE PREDICATE WAS MISSING AND THIS WAS THE WRONG QUESTION.
     * The first version of this method asked `$user->isAbleTo($permission)`, which is Laratrust's
     * `allPermissions()` — a **union across every store the person holds a role in, with no store
     * predicate at all**. One merchant with two stores, a staff member granted `Manage Order` in
     * store A, `current_store` switched to store B: `isAbleTo()` answered yes for B, and the
     * `order_paid` and `order_created` rows it then served carry `final_price`, `payment_type` and
     * `payment_status`. The switch itself is legitimate — the staff member belongs to the tenant
     * that owns both stores — so what the gate had to stop was gaining a permission by moving,
     * which is precisely the defect `MerchantPermissions::names()` was written for and says so in
     * its own docblock: *"an employee permitted in A would read B."*
     *
     * SO IT NOW ASKS THE STORE-SCOPED READER, and `$storeId` is a REQUIRED parameter rather than
     * one defaulted from `current_store` inside here — `names()` makes that argument mandatory for
     * the same reason, so that a future caller serving some OTHER store's rows cannot evaluate the
     * wrong store's grants by omission.
     *
     * THE OPERATOR LIMB IS GONE AND THAT IS NOT A LOCKOUT. `names()` short-circuits to `['*']` for
     * the platform operator and `held()` treats the wildcard as every permission, so the operator
     * still reads all three types — now through the one wildcard this codebase already has, rather
     * than a second string comparison on `users.type` that could drift from it. The operator case
     * in `MerchantNotificationAuthorizationTest` is what holds that true.
     *
     * `names()` IS RESOLVED ONCE and asked three times through `held()`. Calling `allows()` per
     * type would re-run two queries per type — the exact waste `held()`'s docblock records as a
     * defect found in the dashboard gate.
     *
     * @param  int|string|null  $storeId  the store whose rows are about to be served
     * @return array<int, string>
     */
    private function readableTypes($user, $storeId): array
    {
        $held = MerchantPermissions::names($user, $storeId);

        $readable = [];

        foreach (self::TYPE_PERMISSIONS as $type => $permission) {
            if (MerchantPermissions::held($held, [$permission])) {
                $readable[] = $type;
            }
        }

        return $readable;
    }

    /**
     * The one query shape every handler starts from: this store's rows, of a readable type.
     *
     * `whereIn('type', $types)` rather than filtering in PHP after the fetch, so the LIMIT
     * applies to rows the caller may actually see -- filtering afterwards would return eight
     * rows and show two.
     */
    private function scope($storeId, bool $isOperator, array $types)
    {
        $query = StoreNotification::query()->whereIn('type', $types);

        if (! $isOperator) {
            $query->where('store_id', $storeId);
        }

        return $query;
    }

    private function unreadCount($storeId, bool $isOperator, array $types): int
    {
        return (int) $this->scope($storeId, $isOperator, $types)->where('is_read', false)->count();
    }

    /**
     * Where a notification leads.
     *
     * The order PREVIEW, not the full order page: it is the read-only surface, its own uri is
     * registered in `OrderDocumentAccessGuard`, and that request is judged again on its own. A
     * link from here is not authorisation for what it points at.
     */
    private function hrefFor(StoreNotification $notification): ?string
    {
        if ($notification->reference_type === 'order' && ! empty($notification->reference_id)) {
            return route('order.preview', (int) $notification->reference_id);
        }

        return null;
    }
}
