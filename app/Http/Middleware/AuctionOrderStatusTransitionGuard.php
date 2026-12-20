<?php

namespace App\Http\Middleware;

use App\Http\Middleware\Concerns\ComparesRowOwnership;
use App\Support\Orders\FulfilmentStateMachine;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * GAP-322 — THE VENDORED AUCTION STATUS WRITER IS `GAP-321` HAND-COPIED, AND IT ASKS THE STATE
 * MACHINE NOTHING AT ALL.
 * ================================================================================================
 *
 * `packages/workdo/AuctionProduct/src/app/Models/AuctionProductOrder::order_status_change()`
 * duplicates the first-party writer's whole branch chain over `auction_product_orders` with LOOSE
 * comparisons and **no** call to `FulfilmentStateMachine`. Its door,
 * `POST auction-order-status-change/{id}`, hands it `$request->delivered` raw
 * (`AuctionOrdersController::order_status_change()`). Three defects follow, every one measured by
 * `tests/Feature/Security/AuctionOrderStatusTransitionTest` on the live route before this guard
 * existed:
 *
 *   (a) `{"delivered": true}` RAN THE CANCEL ARM -- `delivered_status` 0 -> 2 and `cancel_date`
 *       stamped -- because under PHP 8 `true == 'cancel'` is TRUE. This is `GAP-321`'s shape
 *       exactly; the host writer's fix was `FulfilmentStateMachine::wordOf()`, i.e. `is_string()`
 *       and NOT a `(string)` cast, for the reason that row records (a cast would produce the
 *       literal `'cancel'` for a stringable and keep the hole open).
 *
 *   (b) A CANCELLED ORDER WAS SHIPPED -- 2 -> 6 -- and a DELIVERED one moved back to `pickedup`
 *       -- 1 -> 5. The vendored copy has exactly two ad-hoc from-state rules (cancel refused when
 *       `delivered_status != 0`, return refused when it IS 0) and nothing else, so every other
 *       pair of states is unguarded in both directions.
 *
 * ------------------------------------------------------------------------------------------------
 * WHY THE MACHINE GOVERNS A TABLE IT WAS NOT WRITTEN FOR.
 *
 * `FulfilmentStateMachine` is written for `orders.delivered_status`. It governs this table because
 * the two vocabularies are IDENTICAL -- 0 pending, 1 delivered, 2 cancelled, 3 returned,
 * 4 confirmed, 5 picked up, 6 shipped. That is read off the vendored arms AND driven through the
 * live door, one word per state, by `test_premise_the_auction_delivered_status_vocabulary_is_the_machines`,
 * so an upstream renumbering fails that test instead of silently re-pointing these rules at the
 * wrong states. The column's own migration comment documents only `0=>pending/1=>diliver/2=>cancel/
 * 3=>return` and is therefore stale against its own writer, which is a reason to measure rather
 * than to read.
 *
 * ------------------------------------------------------------------------------------------------
 * IT ANSWERS 200 WITH `{status: error, message}`, NOT 403, AND THAT IS DELIBERATE.
 *
 * The two sibling guards on this module (`ModuleOrderMutationGuard`,
 * `AuctionReturnProductOwnershipGuard`) answer a JSON **403** because their question is
 * AUTHORIZATION -- *is this row yours*. This guard's question is a BUSINESS RULE, and the product
 * already has one shape for that: the vendored handler's own two refusals and the first-party
 * `Order::refuseIllegalTransition()` both return `['status' => 'error', 'message' => $sentence]` at
 * HTTP 200. Answering in that shape keeps every existing caller working -- CLAUDE.md records that a
 * new refusal STATUS on a path a client calls is a user-visible regression -- and for `cancel` and
 * `return` the sentence is byte-identical to the one the handler itself would have produced, which
 * is why `FulfilmentStateMachine` keeps those two as raw literals rather than translated keys.
 *
 * A consequence worth stating: a test cannot tell this guard's refusal from the handler's by STATUS,
 * only by the fact that the row did not move. That is the right way round -- the assertion that
 * must fail first is the one about the row.
 *
 * ------------------------------------------------------------------------------------------------
 * WHAT THIS GUARD DELIBERATELY DOES NOT DO.
 *
 *   - **It does not authorise the row.** `ModuleOrderMutationGuard` owns that question for this uri
 *     (`'auction-order-status-change/{id}' => ['table' => 'auction_product_orders', 'keys' => ['id'],
 *     'permission' => 'Manage Auction Product Order']`) and is registered BEFORE this one, so a
 *     cross-tenant caller is refused with a 403 and never reaches a business-rule sentence. The
 *     ordering is asserted by `test_another_tenants_auction_order_is_still_refused_by_the_order_guard`
 *     -- **and that sentence was false when first written**, which is worth more than the claim
 *     itself: the case seeded the victim at PENDING and posted `confirmed`, a PERMITTED transition,
 *     so BOTH orders produce a 403 and nothing discriminated them. Swapping the two registrations
 *     would have left it green. It now seeds a TERMINAL state and posts a forward word, so this
 *     guard running first would answer its own 200 and the case reds. Found by the independent
 *     review of this change; the two other claims it refuted are recorded at their own limbs.
 *
 *   - **It does not refuse an unrecognised WORD.** `delivered=banana` matches no vendored arm, so
 *     the handler writes nothing and answers in its own way. Refusing it here would be a behaviour
 *     change with no defect behind it.
 *
 *   - **A non-string IS refused, as a TYPE -- and the reason is narrower than an earlier draft of
 *     this line claimed.** It said "because the loose comparison really does reach an arm", which
 *     overstates it: the machine's own measured table records that of the non-string shapes only
 *     `true` and a `Stringable('cancel')` reach an arm, while `false`, `1`, `0`, `''` and an array
 *     reach none -- and a multipart part named `delivered` is a third shape that reaches none,
 *     since an `UploadedFile` compares as its temporary PATH. So a blanket type refusal does newly
 *     refuse several shapes the handler used to ignore, which is the very thing the item above
 *     promises not to do for `banana`. It is kept deliberately, and the narrower argument is the
 *     honest one: the vendored writer cannot be given `wordOf()`, ONE non-string shape really does
 *     reach an arm and writes a state, a guard cannot tell the shapes apart without reproducing
 *     PHP 8's loose-comparison table, and normalising the value instead would mean rewriting the
 *     request, which the next item refuses on its own grounds. Refusing the type is the narrowest
 *     control that closes the measured write. Corrected after the independent review of this
 *     change, which is also how the `$id` limb below came to be a refusal.
 *
 *   - **It does not rewrite the request.** Merging `wordOf()`'s answer back into the input bag would
 *     make the vendored writer behave exactly like the fixed first-party one, and was rejected: it
 *     changes what the handler sees without saying so, and leaves no refusal for anyone to read.
 *     One mechanism, stated out loud.
 *
 *   - **It does not fix the broken `return` arm.** That arm writes `return_date` and `return_status`
 *     and `auction_product_orders` has NEITHER column, so from the only state its own rule admits
 *     the door answers HTTP 500 (`no such column: return_date`, measured). The machine PERMITS
 *     `return` out of `STATE_DELIVERED`, so this guard passes it and the write then faults.
 *     Refusing a permitted transition because the writer is broken would MASK it. Registered with
 *     `GAP-322`'s row as a separate finding with its own next action.
 *
 * ------------------------------------------------------------------------------------------------
 * LATENT TODAY, BY AN OWNER DECISION RATHER THAN BY A CONTROL.
 *
 * `auction_product_orders` has exactly one writer -- the `auction:order` command, kept UNSCHEDULED
 * by owner decision **D-03**, pinned by `AuctionOrderDormancyTest`. `GAP-322`'s disposition is
 * "MUST CLOSE BEFORE D-03 IS REVISITED". This guard closes it now, so that revisiting D-03 is not
 * also a release decision about a defect nobody re-reads.
 */
class AuctionOrderStatusTransitionGuard
{
    use ComparesRowOwnership;

    /**
     * The one uri, and the two request keys the handler reads.
     *
     * `AuctionOrderStatusTransitionTest` drives the live route with the module enabled through the
     * production loader, so an upstream rename leaves this guard inert on a live route noisily
     * rather than silently -- the vacuity `ModuleResourceOwnershipGuard` exists with its own
     * version of.
     */
    private const TARGET_URI = 'auction-order-status-change/{id}';

    private const STATUS_KEY = 'delivered';

    private const ROW_KEY = 'id';

    private const TABLE = 'auction_product_orders';

    private const STATE_COLUMN = 'delivered_status';

    public function handle(Request $request, Closure $next): Response
    {
        // FIRST STATEMENTS, so this guard is inert on every other route in the application.
        $route = $request->route();

        if ($route === null || $route->uri() !== self::TARGET_URI) {
            return $next($request);
        }

        /*
         * THE SAME BAG THE HANDLER READS, WHICH `input()` IS NOT. `Request::__get` reads `all()`,
         * which is the input bag PLUS the file bag, so a multipart part named `delivered` is
         * invisible to `input()` and visible to the handler. The sibling guard records the same
         * divergence, found by an independent review; reading what the handler reads is the
         * invariant worth keeping independently of today's reachability.
         */
        $raw = Arr::get($request->all(), self::STATUS_KEY);

        /*
         * NOTHING NAMED. `$order_status` is then null, every loose comparison against a non-empty
         * string literal is false, and the handler writes nothing. There is no transition to judge
         * and this guard must not replace the handler's own answer.
         */
        if ($raw === null) {
            return $next($request);
        }

        /*
         * (a) THE `GAP-321` SHAPE, AND THE TEST IS `is_string()` RATHER THAN `wordOf() === ''`.
         *
         * `wordOf()` is the host's one definition of "a status word": a string passes through
         * unchanged, everything else becomes `''`. A NON-STRING reaching the vendored chain is
         * compared LOOSELY against six literals and `true == 'cancel'` is TRUE under PHP 8 --
         * measured on the live door, 0 -> 2 with `cancel_date` stamped. There is no legitimate
         * caller: every button on the screen posts one of the six words.
         *
         * Keying this on `wordOf($raw) === ''` was the first draft and it was WRONG in a way worth
         * recording, because it collapses two opposite cases: a non-string, which reaches an arm,
         * and the literal `''`, which reaches none (`'' == 'cancel'` is false in PHP 8, so the
         * handler writes nothing and answers in its own way). Refusing `''` would have been exactly
         * the new refusal this guard's docblock promises not to invent for `banana`, and the
         * inconsistency would have sat inside a method whose comment claimed otherwise. So `''`
         * falls through to the `governs()` limb below with every other ungoverned word.
         *
         * AND OVER HTTP THAT `''` ARRIVES AS `null` ANYWAY, which is worth knowing before anyone
         * tries to drive it: Laravel's global `ConvertEmptyStringsToNull` runs ahead of every
         * middleware group, `bootstrap/app.php` neither removes nor excepts it, and
         * `TransformsRequest::clean()` cleans the query bag, the JSON body and the form body alike
         * -- so `delivered=` and `{"delivered": ""}` are both read by the `$raw === null` limb
         * above, not by this one. The distinction is still the right one to KEY on, because a
         * `Stringable` that renders empty is not converted and must still be refused as a type;
         * this paragraph just records that the `''` reasoning is a property of the comparison and
         * not a reachable request shape. Reported by the independent review of this change.
         */
        if (! is_string($raw)) {
            return $this->refuse($request, 'non-string status',
                (string) __(FulfilmentStateMachine::MESSAGE_NOT_PERMITTED));
        }

        $word = FulfilmentStateMachine::wordOf($raw);

        /*
         * AN UNGOVERNED WORD IS LEFT EXACTLY AS IT IS TODAY. See the docblock: it matches no arm,
         * so nothing is written, and `refusalFor()` would answer `null` for it anyway out of any
         * state that is not forward-only. Asked explicitly so the next reader does not have to
         * re-derive it from that method's two-limbed contract.
         */
        if (! FulfilmentStateMachine::governs($word)) {
            return $next($request);
        }

        $id = $this->resolveRowId($request, $route);

        /*
         * PRESENT AND UNUSABLE -- REFUSED. THE FIRST DRAFT PASSED IT THROUGH, ON A PREMISE THAT WAS
         * FALSE FOR EXACTLY ONE PRINCIPAL, AND THAT PRINCIPAL IS THE ONE WITH THE MOST REACH.
         *
         * The draft read: `ModuleOrderMutationGuard` runs first and its own "a key that is present
         * decides, even when it is unusable" rule "already denies every shape that could reach a
         * row", so there is nothing here to judge and fail-closed would be theatre. The first half
         * is true; the conclusion does not follow. That guard EXEMPTS THE PLATFORM OPERATOR above
         * its own `no id` limb -- `isPlatformOperator($user)` then `return $next($request)`, BEFORE
         * `resolveId()` is consulted for authorisation -- and its docblock states it in as many
         * words: *"an id this guard cannot use fires only on the platform operator's path, which
         * reaches this method before the `no id` limb exists for it."* So for `type = 'super admin'`
         * nothing had denied the shape, and passing through here handed the vendored writer a
         * `$request->id` of `'05'`: `usableId()` refuses it (FILTER_VALIDATE_INT rejects a leading
         * zero), `auction_product_orders.id` has INTEGER affinity, and `find('05')` therefore
         * reaches auction order **5** -- whose state this guard never read and whose transition it
         * never judged. Found by the independent tenancy review OF THIS CHANGE, not by a test, and
         * `test_an_operator_cannot_coerce_an_unusable_id_past_this_guard` now drives it.
         *
         * SO THE LIMB IS A REFUSAL, in the shape `AuctionReturnProductOwnershipGuard` already uses
         * for its own present-and-unusable key (*"Falling through would leave MySQL to decide which
         * row the handler reaches"*). It refuses nobody who was not refused already: for every
         * non-operator `ModuleOrderMutationGuard` answered 403 before this guard ran, and an
         * UNGOVERNED word never arrives here at all, because the `governs()` limb above passes it
         * through first. The only principal whose behaviour changes is the operator, and only on a
         * word the writer would really have acted on.
         *
         * AND "NAMED NOTHING AT ALL" CANNOT ARISE ON THIS URI, which is why no pass-through is left
         * for a test to isolate: `{id}` is a REQUIRED route segment, so a request naming no id does
         * not match the route and reaches no middleware. The body key is optional and the route key
         * is not, so `resolveRowId()` answering null means one of the two WAS named and could not be
         * used -- which is the only reading under which refusing is the conservative answer rather
         * than a new one.
         */
        if ($id === null) {
            return $this->refuse($request, 'unusable id',
                (string) __(FulfilmentStateMachine::MESSAGE_NOT_PERMITTED));
        }

        [$status, $from] = $this->readRowColumn(self::TABLE, $id, self::STATE_COLUMN);

        if ($status === 'unreadable table') {
            return $this->refuse($request, 'unreadable table',
                (string) __(FulfilmentStateMachine::MESSAGE_NOT_PERMITTED));
        }

        /*
         * NO ROW. Pass through -- there is no state to judge a transition against, and the one
         * thing the limb rests on is that NOTHING IS WRITTEN on this path.
         *
         * AN EARLIER FORM OF THIS COMMENT NAMED THE WRONG ANSWER, and the correction is kept
         * because the wrong one reads plausibly: it said the handler "answers 'Order not found.'
         * and writes nothing, which is a better answer than any this guard could give". The MODEL's
         * `!empty($order)` else-branch does return that sentence, but the CONTROLLER never renders
         * it -- the statement after the write call is `getStoreById($d_order->store_id)` on a
         * `find()` that answered null, which `HandleExceptions` turns into an `ErrorException`, so
         * the door answers HTTP 500. The "writes nothing" half survives and is the whole basis for
         * passing through; the 500 is the same class of vendored defect as the dead `return` arm
         * and is recorded with `GAP-322`'s row rather than masked here.
         *
         * Reachable only by the platform operator, for the reason the limb above records:
         * `ModuleOrderMutationGuard` denies `'no row'` with 403 for every other principal.
         */
        if ($status === 'no row') {
            return $next($request);
        }

        /*
         * (b) THE TRANSITION ITSELF, asked of the host's one definition, on the row's RAW value.
         * Raw because `stateOf()` is deliberately specific about `null`, `''` and a non-numeric
         * string -- an `''` is read as NO known state rather than as Pending, which is what the
         * writer's own comparisons have always done -- and a cast here would answer a different
         * question than the arms do.
         */
        $refusal = FulfilmentStateMachine::refusalFor($from, $word);

        if ($refusal !== null) {
            return $this->refuse($request, 'transition not permitted', $refusal);
        }

        return $next($request);
    }

    /**
     * The row id this request denotes, from the first key the handler would read.
     *
     * `Request::__get` reads `all()` BEFORE the route parameters, so the body is what the handler
     * acts on when both are present -- `AuctionOrdersController::order_status_change()` reads
     * `$request->id`, and a guard preferring the route segment would judge a transition on the
     * wrong row. `ModuleOrderMutationGuard::resolveId()` is the authority for this rule and
     * carries the MySQL measurement behind it (`id=5abc` coerced to 5 and reached another store's
     * row); it is private and keyed to a LIST of keys, and this door has exactly one, so the rule
     * is restated for one key rather than the two-loop walk being copied. The trait's `usableId()`
     * is shared, so the strict-integer decision itself is not duplicated.
     */
    private function resolveRowId(Request $request, $route): ?int
    {
        $body = Arr::get($request->all(), self::ROW_KEY);

        if ($body !== null && $body !== '') {
            // PRESENT. From here the answer is this key's, or it is nothing.
            return $this->usableId($body);
        }

        return $this->usableId($route->parameter(self::ROW_KEY));
    }

    /**
     * Refuse in the shape this door already answers refusals in.
     *
     * HTTP 200 with `{status: error, message}` -- see the class docblock for why this is not a 403.
     * `$reason` is LOGGED and never returned: a reason asserted without its cause is one of the
     * measured ways a test passes for the wrong reason, and a reason returned to the caller is an
     * oracle. The MESSAGE is the state machine's, so `cancel` and `return` keep the exact sentence
     * the vendored handler would have sent.
     */
    private function refuse(Request $request, string $reason, string $message): Response
    {
        $actorId = optional(auth('web')->user())->id;

        Log::warning('auction order status transition refused', [
            'reason' => $reason,
            'uri' => $request->route() ? $request->route()->uri() : null,
            'user_id' => $actorId,
            'current_store' => $actorId === null ? null : getCurrentStore($actorId),
        ]);

        return response()->json(['status' => 'error', 'message' => $message]);
    }
}
