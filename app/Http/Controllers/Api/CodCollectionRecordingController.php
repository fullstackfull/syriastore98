<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\User;
use App\Services\CodCollectionService;
use App\Services\CodSettlementRule;
use App\Traits\ApiResponser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * THE MERCHANT'S CASH-COLLECTION RECORDING, FOR A TOKEN-BEARING CLIENT. `P04-COD-01`, 2026-12-04.
 * =================================================================================================
 *
 * WHY THIS FILE EXISTS, AND IT IS NOT "PARITY FOR ITS OWN SAKE".
 *
 * `P04-COD-01` migrated `cod_collection_events` on 2026-12-04 under the owner's authorisation:
 * *"Development and test preparation of the COD collection-evidence table and surface is
 * authorized. No production execution is authorized."* `CodSettlementRule::mechanismIsAvailable()`
 * is keyed on that table existing, so promoting it flipped BOTH payment-status doors from
 * permissive to requiring an authoritative collection event -- the merchant panel's
 * `OrderController::order_payment_status()` **and the shipped Flutter admin app's**
 * `Api\DashboardController::updateStatus()`.
 *
 * The recording surface that resolves that refusal existed on ONE of those two sides.
 * {@see \App\Http\Controllers\CodCollectionController} is declared in `routes/web.php` inside the
 * `auth` group, so it needs a session cookie; the Flutter app holds a Sanctum token. **So the gate
 * would have told a merchant using the app to record the cash collection, in an app with nowhere to
 * record it** -- which is the locked door owner ruling `J57` refused in terms: *"Complete the
 * approved collection and settlement workflow rather than declaring the functionality complete
 * through a disabled door alone."* A refusal whose remedy is unreachable from the surface that
 * shows it is that ruling's own failure mode, one client over.
 *
 * `ORD-008` IS THE PRECEDENT AND THIS FOLLOWS IT DELIBERATELY. That decision authorised *"an
 * additive, backward-compatible admin API endpoint"* because `ORD-008`'s write half shipped on the
 * web door only, so "the shipped admin app could see a stage and not move one"
 * ({@see \App\Http\Controllers\Api\DashboardController::updateFulfilmentStage()}). Same shape, same
 * envelope, same policy, same principal check, same 403-never-401 rule. Nothing here is invented.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT IS ADDITIVE, AND WHAT A STILL-INSTALLED COPY OF THE APP SEES
 * -------------------------------------------------------------------------------------------------
 *
 * A NEW ROUTE AND NO EXISTING RESPONSE CHANGES. No payload gains or loses a key, no status code on
 * an existing path moves, and a client that never calls this endpoint behaves exactly as it did.
 * What such a client DOES see is the gate it would see anyway: `updateStatus()` refuses an
 * unevidenced COD settlement with `success: false` and `MESSAGE_EVIDENCE_REQUIRED`, which is
 * `P04-COD-01`'s deliberate behaviour and is pinned by
 * `OrderStatusEchoCompatibilityTest::test_a_cod_order_is_refused_the_paid_transition_and_keeps_its_delivery_status`.
 * This endpoint is how a merchant resolves it rather than being told to use a browser.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE PRINCIPAL IS ESTABLISHED BEFORE THE ROW IS LOOKED UP -- `GAP-393`'s ORDERING
 * -------------------------------------------------------------------------------------------------
 *
 * `custom.auth` logs a Sanctum token's owner into the guard matching the TOKENABLE CLASS:
 * `Customer` -> `customers`, `User` -> `web`, `DeliveryBoy` -> `deliveryboy`. **So a shopper's and
 * a courier's token both PASS that middleware while `\Auth::user()` -- the `web` guard -- stays
 * null.** CLAUDE.md records that shape as the single most productive defect class in this codebase,
 * 31 measured handlers, each one `if (! auth('x')->user()) { $id = $request->some_id; }`. **This
 * handler has no such fallback**: no `User`, no recording, and nothing read from input in its
 * place.
 *
 * The `instanceof` limb comes BEFORE `Order::find()` for the reason the independent review of
 * `updateFulfilmentStage()` raised as `GAP-393`: with the lookup first, the deliberate
 * 403-versus-not-found distinction is handed to principals whose reasons do not cover it, and
 * walking `order_id` from 1 enumerates platform orders for a token anyone can mint.
 *
 * -------------------------------------------------------------------------------------------------
 *  OWNERSHIP IS THE POLICY AND NOTHING ELSE SUPPLIES IT
 * -------------------------------------------------------------------------------------------------
 *
 * `Order` is **not** in `config/tenancy.php`'s `scoped_models`, so `Order::find()` reaches every
 * tenant's orders and no global scope narrows it -- and `null_tenant => 'open'` means the scope
 * would add no predicate even if it were registered. {@see \App\Policies\OrderPolicy::recordCashCollection()}
 * is the only control on the row: operator FIRST (there is no super-admin bypass and `isAbleTo()`
 * alone refuses the platform operator), then `Manage Order`, then `sameStore()` against
 * `getCurrentStore()`.
 *
 * **THE STORE IS NEVER TAKEN FROM INPUT, AND THIS ENDPOINT ACCEPTS NO `store_id` AT ALL.**
 * `CodCollectionService::record()` files the event under `$order->store_id`, after the policy has
 * vouched for the order. A tenant predicate built from caller-supplied input only compares the
 * caller's own two values with each other, which CLAUDE.md records as having produced four separate
 * defects.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT THE CALLER MAY SAY, AND WHAT IT MAY NOT
 * -------------------------------------------------------------------------------------------------
 *
 *   order_id           drives the lookup; the policy decides whether this caller may touch it.
 *   collector_type     the caller's, exactly as on the web door -- and `J410` is why that is safe
 *                      now. The owner ruled (2026-12-03, `J270`) that *"caller-selected strings
 *                      must not determine which security or evidence policy applies"*, and
 *                      `CodSettlementRule::evidencePolicySubjects()` answers that by applying the
 *                      STRICTEST cell across every self-selectable collector type to any event
 *                      whose type was not derived from authenticated context. So a merchant
 *                      choosing a label cannot choose a weaker policy. A label still records WHO
 *                      the merchant says took the cash, which the 2026-10-24 decision requires be
 *                      kept.
 *   collector_id       the caller's, resolved against rows:
 *                      `CodCollectionService::collectorDoesNotBelongToThisStore()` checks a
 *                      `merchant` collector against the store's own owner and a `courier` against
 *                      `delivery_boys` for the ORDER's store.
 *   amount             must settle the order's own `final_price`, so a merchant cannot under-report
 *                      a collection into a settlement.
 *   collected_at       judged by the service, bounded to what a `timestamp` column holds.
 *   evidence           judged by the service; length bounded here for the reason below.
 *   recorded_by        the AUTHENTICATED user's id. Never the caller's.
 *   recorded_by_type   the literal `'user'`. Never the caller's -- a merchant posting
 *                      `recorded_by_type=deliveryboy` would self-attest a COURIER confirmation,
 *                      which is the whole of what `J410` reported and `J270` answered. It is not in
 *                      the validator and must never be.
 *
 * **AND A MERCHANT-ENTERED COURIER COLLECTION RECORDS WITHOUT SETTLING, WHICH IS THE OWNER'S OWN
 * WORDING AND NOT A SOFTENING.** *"An unconfirmed collection may remain pending, but must not be
 * represented as settled."* `CodSettlementRule::collectorAuthorityRefusal()` answers
 * `REASON_COURIER_NOT_SELF_CONFIRMED` for such an event, so the row exists, the liability trail is
 * kept, and the wallet does not move until the assigned courier confirms through
 * {@see \App\Http\Controllers\Api\CodCourierConfirmationController}. This endpoint therefore
 * preserves legitimate merchant-side pending recording without treating it as confirmed settlement.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE ENVELOPE
 * -------------------------------------------------------------------------------------------------
 *
 * `ApiResponser::error()` answers **HTTP 200** with `{status: 0}`, which is this family's
 * convention and is what the shipped app's `apiRefused()` / `apiMessage()` pair reads. The sentence
 * is passed both as the envelope's `message` and inside `data`, because `error(['message' => $m])`
 * alone answers the literal `'fail'` at the top level where the app looks.
 *
 * **403 ONLY FROM THE POLICY, AND NEVER 401.** CLAUDE.md records that the shipped Flutter admin app
 * force-clears its session on any 401, so a 401 here would sign a merchant out for pressing a
 * button they were not allowed to press. 409 is reserved by decision `H3` for the courier webhook,
 * which is a different client's shape.
 *
 * @see \App\Http\Controllers\CodCollectionController               the merchant WEB door, same rules
 * @see \App\Http\Controllers\Api\CodCourierConfirmationController  the courier's own confirmation
 * @see \App\Services\CodCollectionService                          the approved fields and rules
 * @see \App\Services\CodSettlementRule                             what a recorded event permits
 */
class CodCollectionRecordingController extends Controller
{
    use ApiResponser;

    /**
     * THE FAMILY'S 403, AND IT IS A LOCAL COPY BECAUSE THE ORIGINAL IS PRIVATE.
     *
     * `Api\DashboardController::orderPermissionDenied()` is `private`, so it is not inherited --
     * and calling it from here was a **BadMethodCallException and an HTTP 500** on every refusal
     * path, found by `CodCollectionApiDoorTest` driving a shopper's token. That is the failure mode
     * `OrderStatusEchoCompatibilityTest`'s own constants warn about by name: a 500 leaves the row
     * in exactly the state a "nothing was written" assertion demands, so three of this door's four
     * refusal cases would have passed while the shipped app got a crash.
     *
     * THE SHAPE IS COPIED EXACTLY -- `status: 'error'` (a STRING, unlike `error()`'s integer `0`)
     * and HTTP 403 -- because a client cannot tell two doors' permission refusals apart if they
     * disagree. Promoting the original to `protected` would have been the other fix; a second
     * three-line method in a sibling controller is the smaller change than altering the visibility
     * of a member on a 7,000-line class that 147 call sites share.
     *
     * **403 AND NEVER 401.** CLAUDE.md records that the shipped Flutter admin app force-clears its
     * session on any 401, so a 401 here signs a merchant out of the whole app for pressing a button
     * they were not allowed to press.
     */
    private function orderPermissionDenied()
    {
        return response()->json([
            'status' => 'error',
            'message' => __('You do not have permission to perform this action.'),
        ], 403);
    }

    public function store(Request $request, CodCollectionService $collections)
    {
        /*
         * SHAPE ONLY. EVERY RULE ABOUT THE EVENT IS THE SERVICE'S, which is this workflow's settled
         * division of labour and is argued at length in `CodCollectionController`: a validator rule
         * in front of `CodCollectionService::rejectionReason()` is a SECOND COPY of the owner's
         * 2026-10-24 rules, it answers "the selected collector type is invalid" where the service
         * would have named the field and the permitted set, and two copies drift --
         * `SettledOrderRule` exists because exactly that happened to the settled-order predicate.
         *
         * `order_id` TAKES `integer` BECAUSE IT DRIVES THE LOOKUP. Without it `Order::find([])`
         * returns an empty *Collection*, which is truthy, and the handler would then be asking a
         * Collection for a `store_id`.
         *
         * IT TAKES NO `exists:orders,id` RULE, UNLIKE THE WEB DOOR, AND THAT IS A SMALLER
         * DIFFERENCE THAN IT SOUNDS -- SAID PLAINLY HERE BECAUSE AN EARLIER DRAFT OF THIS COMMENT
         * CLAIMED IT CLOSED THE EXISTENCE ORACLE, AND THAT WAS FALSE OF THIS VERY HANDLER.
         *
         * What the rule changes is the SHAPE of the answer, not whether there are two answers.
         * With it (the web door) a non-existent id gets **422 from the validator, before the
         * policy runs**; without it, this handler answers `{status: 0, message: 'Order not
         * found.'}` from the branch below. Either way a FOREIGN order answers **403** from the
         * policy, so a caller walking `order_id` 1..N can still tell an id that exists somewhere
         * on the platform from one that does not. `updateFulfilmentStage()` carries exactly this
         * disclosure and three reasons it is a deliberate trade, which hold here unchanged:
         * `orders.id` is a platform-wide sequence of opaque integers and what leaks is a COUNT and
         * nothing about any order's store, customer, contents or money; folding the 403 into "not
         * found" would tell a staff member of the order's OWN store, who merely lacks `Manage
         * Order`, that their employer's order does not exist; and the web twin behaves identically,
         * so diverging here would make the two doors answer differently about the same order.
         *
         * WHAT DROPPING THE RULE DOES BUY is that the refusal reaches the shipped app at all: the
         * client turns a 422 into `FailureReason.validation` and `failureMessage()` returns the
         * SCREEN's fallback for every reason but `unauthorized`, so a 422 throws the sentence away
         * and shows "could not update" -- while `status: 0` lands in `onSuccess` where
         * `apiRefused()` catches it and `apiMessage()` prints `data.message`. That is
         * `updateFulfilmentStage()`'s own measured reason for the same choice.
         *
         * `nullable` ON THE STRING FIELDS IS LOAD-BEARING, and it was found by a red test on the web
         * door rather than reasoned to: `ConvertEmptyStringsToNull` turns a posted `''` into `null`,
         * so `present` plus `string` answers "The collected at must be a string" for an EMPTY
         * evidence or time field -- a shape refusal standing in front of the service's named one.
         *
         * `collector_id` AND `amount` TAKE NO `string`/`numeric` RULE because the service judges
         * them with `filter_var(..., FILTER_VALIDATE_INT)` and `is_numeric()`, both of which answer
         * false for an array rather than warning -- and NOTHING HERE CASTS THEM, which on the web
         * door was a one-character finding: a `(int)` before the service saw it made
         * `collector_id[]=99` arrive as the integer 1 and `7abc` as 7, both ACCEPTED, writing a
         * false id into the collector-liability trail.
         *
         * `max:16000` ON `evidence` BOUNDS WHAT A `text` COLUMN CAN PHYSICALLY CARRY, which is the
         * one thing a validator can say that the service cannot. Laravel's `max` counts CHARACTERS
         * (`Str::length()`); the column counts BYTES (65,535). Arabic is this product's primary
         * language at ~2 bytes per character, and production's `strict => false` connection
         * TRUNCATES silently rather than refusing -- so a merchant's evidence would be stored as a
         * prefix of what they typed with nothing saying so. 16,000 characters cannot exceed the
         * column even at utf8mb4's worst case of 4 bytes each.
         */
        $validator = Validator::make($request->all(), [
            'order_id' => 'required|integer|min:1',
            'collector_type' => 'present|nullable|string',
            'collector_id' => 'present',
            'amount' => 'present',
            'collected_at' => 'present|nullable|string',
            'evidence' => 'present|nullable|string|max:16000',
        ]);

        if ($validator->fails()) {
            $message = $validator->errors()->first();

            return $this->error(['message' => $message], $message);
        }

        /*
         * THE PRINCIPAL FIRST -- `GAP-393`. See the docblock: with the lookup first, a `Customer`
         * or `DeliveryBoy` token (which passes `custom.auth` while the `web` guard stays null) is
         * handed the 403-versus-not-found distinction and can walk `order_id` from 1.
         */
        $actor = \Auth::user();

        if (! $actor instanceof User) {
            return $this->orderPermissionDenied();
        }

        $order = Order::find((int) $request->input('order_id'));

        if (! $order) {
            $message = __('Order not found.');

            return $this->error(['message' => $message], $message);
        }

        /*
         * `Gate::forUser(...)->allows()` RATHER THAN `authorize()`, exactly as `updateStatus()` and
         * `updateFulfilmentStage()` do, so the STATUS is ours to choose instead of whatever the
         * exception handler renders for an API route.
         */
        if (! Gate::forUser($actor)->allows('recordCashCollection', $order)) {
            return $this->orderPermissionDenied();
        }

        if (! $collections->isAvailable()) {
            /*
             * THE UNMIGRATED ENVIRONMENT, WHICH IS PRODUCTION UNTIL THE OWNER RUNS THE MIGRATION --
             * the 2026-12-04 authorisation says *"No production execution is authorized"* in terms.
             * Answering "your event is invalid" would be a lie and answering success would be
             * worse. The panel's sentence names GATE F so a merchant and an operator both read it
             * as a remaining act rather than as a bug; this door answers the merchant's own app, so
             * it uses that same panel sentence rather than the courier's shorter one.
             */
            Log::warning('COD collection recording attempted over the admin API while the mechanism is unavailable', [
                'order_id' => (int) $order->id,
                'store_id' => $order->store_id,
                'actor_id' => (int) $actor->id,
                'gate' => 'the cod_collection_events migration has not been run in this environment',
            ]);

            $message = __(CodSettlementRule::MESSAGE_MECHANISM_UNAVAILABLE);

            return $this->error(['message' => $message], $message);
        }

        $event = [
            'collector_type' => $request->input('collector_type'),
            /* UNCAST. See the validator block: a `(int)` here defeats the service's strict rule. */
            'collector_id' => $request->input('collector_id'),
            'amount' => $request->input('amount'),
            'collected_at' => $request->input('collected_at'),
            'evidence' => $request->input('evidence'),
            /*
             * FROM THE AUTHENTICATED PRINCIPAL, NOT THE REQUEST. The person who types an event in is
             * often not the person who took the money, and the owner's 2026-10-24 decision asks for
             * the collector-liability trail to be kept -- a caller-supplied `recorded_by` would let
             * a merchant attribute their own entry to somebody else.
             */
            'recorded_by' => (int) $actor->id,
            /*
             * A LITERAL -- `J270`/`J410`. This door's principal is always a `users` row, because the
             * `instanceof` limb above refuses everything else. Writing the literal is what lets
             * `CodSettlementRule::collectorAuthorityRefusal()` tell this door's events from the
             * courier surface's, and the two id spaces COLLIDE so nothing downstream could work it
             * out. A caller-supplied value here would hand `J410` straight back.
             */
            'recorded_by_type' => 'user',
        ];

        $refusal = $collections->refusalFor($order, $event);

        if ($refusal !== null) {
            return $this->error(['message' => $refusal], $refusal);
        }

        if (! $collections->record($order, $event)) {
            /*
             * `record()` re-asks `refusalFor()` and the availability question, both of which have
             * already answered here, so reaching this is a write that failed for a reason neither
             * names -- the designed one being the unique index on `order_id`, which is what makes a
             * REPLAYED recording a refusal rather than a second collection. *"Prevent replay,
             * duplicate collection."*
             */
            Log::warning('COD collection could not be written over the admin API although the event was verifiable', [
                'order_id' => (int) $order->id,
                'store_id' => $order->store_id,
                'actor_id' => (int) $actor->id,
            ]);

            /*
             * THE MESSAGE IS CHOSEN BY A READ, NOT ASSUMED. This said "already has a recorded cash
             * collection" for EVERY failed write until 2026-12-05; see
             * `CodCollectionService::writeFailureMessage()` for the cross-store case where that is
             * false, and `CodCollectionApiDoorTest` for both directions.
             */
            $message = __($collections->writeFailureMessage($order));

            return $this->error(['message' => $message], $message);
        }

        /*
         * THE OUTCOME IS READ BACK FROM THE STORE OF RECORD RATHER THAN ASSUMED, which is
         * `updateFulfilmentStage()`'s own rule and matters more here: the merchant's next action
         * depends on whether this collection SETTLES the order or only records it.
         * `refusalForCredit()` answering non-null is the owner's *"may remain pending"* case -- a
         * merchant-entered courier collection, awaiting that courier's own confirmation.
         *
         * `payment_status` IS ECHOED FROM THE MODEL ALREADY IN HAND, AND AN EARLIER DRAFT READ IT
         * BACK WITH A QUERY-BUILDER READ OF `orders` ON AN ARGUMENT THAT IS FALSE OF THIS HANDLER.
         * (The entry point is spelled out in prose here rather than written as code, because the
         * censuses named below read source and one of them strips comments only by line prefix --
         * so a comment ABOUT a raw statement can be counted AS one. CLAUDE.md records that trap
         * eight times; this is the ninth, in the comment explaining why the statement went.) That
         * draft's comment said "raw, not through `Order`, which is `Cachable`: an Eloquent read can
         * serve the row from before the write". The hazard is real and CLAUDE.md records three
         * measured instances of it -- but it needs a write to `orders`, and **this path writes only
         * `cod_collection_events`**. `CodCollectionService::record()` inserts that one row and
         * touches nothing else (its own `catch` and both log lines name only that table), and
         * `CodSettlementRule::refusalForCredit()` is a pure read. So no write can have made
         * `$order->payment_status` stale, and the extra statement answered the same value its own
         * model already held.
         *
         * **AND REMOVING IT WAS NOT A TIDY-UP: IT TURNED FOUR RED RATCHETS GREEN.** Measured
         * 2026-12-04 -- that one line moved `BuilderRawQueryVisibilityTest`'s premise (331 -> 332
         * raw entry points in `app/`) and all three methods of `RawQueryTenancyInventoryTest`,
         * including *"only these tables are both tenant discriminated and rawly unscoped"*, because
         * it read `orders` keyed on `id` ALONE with no `store_id` predicate. The alternative was to
         * move four ratchets to admit a statement that answers a question the handler had already
         * answered. CLAUDE.md records this pair going red two merges late on the integrator because
         * `tests/Feature/Tenancy` is in no lane's per-slice set; this one was caught on the branch.
         */
        $settlementRefusal = CodSettlementRule::refusalForCredit($order);

        return $this->success([
            'order_id' => (int) $order->id,
            'product_order_id' => $order->product_order_id,
            /*
             * UNCHANGED BY THIS CALL, AND THAT IS THE POINT RATHER THAN AN OMISSION. Recording a
             * collection is deliberately NOT a settlement: `payment_status` moves only when a
             * merchant asserts it through `OrderController::order_payment_status()` or the app's
             * `updateStatus()`, which is the separation owner decision `D-06` requires. A client
             * therefore reads this key as "still Unpaid, as expected" and `settles` as "and you may
             * now assert Paid".
             */
            'payment_status' => (string) $order->payment_status,
            /*
             * TWO KEYS AND NOT ONE BOOLEAN, so a client can both branch and explain. `settles` is
             * what tells the app whether to offer "mark paid" next; `settlement_pending_reason` is
             * null when it settles and otherwise names WHICH rule holds it -- the vocabulary is
             * `CodSettlementRule`'s `REASON_*` constants, which an operator reading a support
             * ticket can match against the log.
             */
            'settles' => $settlementRefusal === null,
            'settlement_pending_reason' => $settlementRefusal,
        ], __('The cash collection has been recorded.'));
    }
}
