<?php

namespace App\Support\Webhooks;

use Illuminate\Http\Request;

/**
 * S39-6 / #62 — WITHHOLD A WEBHOOK WHOSE PAYLOAD WOULD DESCRIBE AN ORDER THE CALLER DOES NOT OWN.
 *
 * ONE REQUEST-SCOPED FLAG, ARMED BY A GUARD AND READ BY `Utility::webhook()`. That is a longer
 * route than a predicate at the sink, and it is the only one available: the sink is in
 * `packages/workdo/AuctionProduct/src/app/Http/Controllers/AuctionOrdersController.php`, which is
 * vendored and must not be edited (CLAUDE.md §2). The two ends that ARE host code are the guard
 * already running on the route and `App\Models\Utility::webhook()` — the function the vendored
 * handler asks *"is a webhook configured for this store"* before it builds a payload at all. A
 * `false` there makes the handler skip its own block, which is exactly the behaviour wanted: the
 * action succeeds and only the egress is withheld.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *  WHY NOT REFUSE THE REQUEST, WHICH IS WHAT EVERY OTHER GUARD IN THIS DIRECTORY DOES
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `POST auction-order-status-change/{id}` names an `auction_product_orders` row, and
 * `ModuleOrderMutationGuard` already authorises it against that table with a permission limb. The
 * handler then reads `Order::order_detail($request->id)` — the HOST `orders` table — with the same
 * integer. The two tables have independent id sequences, so requiring the integer to ALSO name an
 * own-store row in `orders` would refuse a legitimate status change on every collision between two
 * unrelated sequences, which is most of them. The work queue records that reasoning as the reason
 * the row stayed open: *"Not closable by widening the guard … The fix belongs where the leak is."*
 * The leak is the egress, so the egress is what is withheld.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *  THE SAFE SET IS ENUMERATED, NOT THE DANGEROUS ONE
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * CLAUDE.md §3: *"when a census hunts for something dangerous, enumerate the safe set instead."*
 * The caller's own store is the only state in which the payload is theirs to receive, so the guard
 * arms this flag unless it has positively established that — a missing row, an unreadable table, an
 * unusable id and a foreign row all arm it. (The *unusable id* limb is reachable only from the
 * platform operator's path: every other principal is refused by the guard's own `no id` limb before
 * the arming call, and the operator has no such limb because the authorisation checks it belongs to
 * are short-circuited for them.) A reader tempted to narrow this to *"arm it only when
 * the row is foreign"* should read `AuctionStatusChangeWebhookPayloadTest::
 * test_no_host_order_at_that_id_sends_nothing`, which exists to say so.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *  REQUEST-SCOPED BY CONSTRUCTION, AND THAT IS LOAD-BEARING
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * The flag lives in the current request's attribute bag and nowhere else — no static property, no
 * container binding, no cache. `Utility::webhook()` is called from nine sites across the
 * application (New User, New Product, New Order and Status Change, in the host and in two
 * modules), so a flag that outlived the request that armed it would silently stop integrations
 * that have nothing to do with this finding.
 *
 * **AND THE REASON A CONSOLE COMMAND OR A QUEUE WORKER ANSWERS `false` IS NOT THE ONE THAT READS
 * NATURALLY, SO IT IS MEASURED RATHER THAN ASSUMED.** It is NOT that `request` is unbound there.
 * `Illuminate\Foundation\Console\Kernel`'s bootstrapper list includes
 * `Illuminate\Foundation\Bootstrap\SetRequestForConsole`, whose `bootstrap()` calls
 * `$app->instance('request', Request::create(config('app.url'), 'GET', ...))` -- so in every
 * Artisan command and every queue worker `request` IS bound, to a synthetic GET with an EMPTY
 * attribute bag. The `false` comes from the bag, not from the binding. Read out of `vendor/`
 * because the natural reading is wrong, and a later reader who "simplified" `currentRequest()` on
 * the strength of it would be simplifying against a premise that does not hold.
 *
 * This class deliberately holds no knowledge of auctions. It states one thing — *the payload this
 * request would send is not this caller's to send* — so the next handler found reading an order by
 * a right-looking id out of the wrong table is armed the same way, from its own guard.
 */
final class ForeignOrderWebhookSuppression
{
    /**
     * The attribute key. Namespaced, because the bag is shared with the framework and with every
     * other middleware in the stack.
     */
    public const ATTRIBUTE = 'ss_foreign_order_webhook_suppressed';

    /** The reason, for the log line only. Never rendered to a caller. */
    public const REASON = 'ss_foreign_order_webhook_reason';

    /**
     * Withhold any webhook this request would send.
     *
     * `$reason` is recorded so the log line can say which limb armed it -- a foreign row and an
     * absent row are different facts and a single boolean cannot tell an investigator which it was.
     *
     * ONLY THE FOREIGN-ROW LIMB LOGS, which is a decision and not an omission, and this sentence
     * exists because the first draft of it claimed otherwise. The absent-row and unreadable-table
     * limbs are the ordinary *this id names nothing here* cases; a line per such request is noise a
     * human is asked to read, and `docs/security/P01-OBSERVABILITY-INVENTORY.md`'s section for the
     * row states the same division, so the code and the inventory cannot drift apart quietly.
     * `ModuleOrderMutationGuard` passes this reason into that one line's context, which is what
     * gives `reason()` a reader outside the test.
     */
    public static function arm(Request $request, string $reason): void
    {
        $request->attributes->set(self::ATTRIBUTE, true);
        $request->attributes->set(self::REASON, $reason);
    }

    /**
     * Is the current request's webhook withheld?
     *
     * Reads the CURRENT request rather than taking one as an argument, because the caller is
     * `Utility::webhook()`, a static with no request in scope and nine call sites. `request()`
     * resolves the bound instance; outside an HTTP request there is none to examine and the answer
     * is `false`.
     */
    public static function isArmed(): bool
    {
        $request = self::currentRequest();

        return $request !== null && $request->attributes->get(self::ATTRIBUTE) === true;
    }

    /** The reason the current request was armed, or null. */
    public static function reason(): ?string
    {
        $request = self::currentRequest();

        if ($request === null) {
            return null;
        }

        $reason = $request->attributes->get(self::REASON);

        return is_string($reason) ? $reason : null;
    }

    /**
     * The bound request, or null.
     *
     * `app()->bound('request')` FIRST -- AND THE REASON IS NOT THE ONE THE FIRST DRAFT GAVE. That
     * draft said resolving `request` out of a container with none registered *"would bind a fresh
     * empty Request"*, so the guard merely avoided a side effect. MEASURED IN `vendor/`, THAT IS
     * WRONG IN BOTH HALVES: `Application::registerCoreContainerAliases()` registers `'request'` as
     * the ABSTRACT (`'request' => [Illuminate\Http\Request::class, Symfony\...\Request::class]`)
     * and `Container::alias($abstract, $alias)` writes `aliases[$alias] = $abstract` -- the OTHER
     * direction -- so `request` is not itself an alias of a resolvable class. `app('request')` with
     * nothing bound therefore reaches `Container::build('request')`, finds no such class, and
     * throws `BindingResolutionException`. The guard prevents an EXCEPTION, not a side effect, and
     * the only context that reaches it is a test that called `forgetInstance('request')`.
     *
     * The call is still right; only its justification was wrong. Recorded rather than quietly
     * corrected, because a reason that is wrong in the SAFE direction is the kind a later reader
     * deletes as redundant.
     */
    private static function currentRequest(): ?Request
    {
        if (! app()->bound('request')) {
            return null;
        }

        $request = app('request');

        return $request instanceof Request ? $request : null;
    }
}
