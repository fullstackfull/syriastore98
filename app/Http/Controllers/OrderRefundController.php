<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\OrderRefundSetting;
use App\Models\Plan;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use App\DataTables\OrderRefundDataTable;

class OrderRefundController extends Controller
{
    /**
     * R4-04. Shared authorization + tenant scoping for the refund mutators.
     *
     * index() below already had the correct shape -- an isAbleTo() check plus
     * `where('store_id', getCurrentStore())` -- while updateRefundStatus,
     * CancelRefundStatus, RefundStock, updateFinalPrice and RefundAmonut each
     * did a bare OrderRefund::findOrFail($request->refund_id) with no permission
     * check and no store predicate. Any authenticated merchant could accept,
     * cancel, re-stock or mark-refunded another store's refund request by
     * guessing an id, and RefundAmonut and CancelRefundStatus also WRITE to the
     * underlying order (final_price, product_json, delivery_price).
     *
     * `Manage Order Refund Request` is the permission index() uses, and unlike
     * the finance names it IS created by Utility::addNewData() (two occurrences,
     * verified), so gating on it is safe on a database built from source.
     *
     * The super-admin limb is the same shape as OrderPolicy::allow() and the
     * `finance` gate: it keeps the platform operator working without depending
     * on a seeded row, which is the defect class that locked the finance surface
     * out for everybody.
     */
    /**
     * `$user` IS OPTIONAL AND ADDITIVE, added 2026-12-03, and every one of the six existing call
     * sites passes nothing and is unchanged in behaviour.
     *
     * It exists because `recordCorrection()` resolves its principal on the `web` guard EXPLICITLY
     * — CLAUDE.md's rule, because `CustomAuth` can leave the DEFAULT guard set to `customers` or
     * `deliveryboy`, and the actor this door writes into an audit row must be the same object the
     * door authorised. Reading `auth()` here and `auth('web')` there would be two readings that can
     * disagree, which is the shape of "a guard that authorises one principal while the handler acts
     * as another". Passing the principal in is how the two become one reading.
     *
     * It does NOT weaken the gate: a caller can only pass a principal it has already resolved, and
     * the operator and permission limbs below are untouched.
     */
    protected function canManageRefunds(?\App\Models\User $user = null): bool
    {
        $user ??= auth()->user();

        if ($user === null) {
            return false;
        }

        /*
         * THE AUTHORIZATION REVIEW OF `wk/money`, FIX 2 (2026-11-30) -- A RAW `===` ON
         * `users.type` LOCKED THE OPERATOR OUT OF ALL SIX REFUND DOORS.
         *
         * This read `$user->type === UserPolicy::PLATFORM_ADMIN`. `UserPolicy::isOperator()`
         * normalises with `strtolower(rtrim($type, ' '))` -- rtrim of SPACE only, matching MySQL's
         * PAD SPACE -- and `StoreScope::isSuperAdmin()` with `strtolower(trim())`. `UserPolicy`'s
         * own note records the trap and three sibling methods corrected for it: MySQL's
         * `utf8mb4_unicode_ci` treats `'Super Admin'` and `'super admin '` as EQUAL to that
         * literal while PHP's `===` does not.
         *
         * THE FAILURE DIRECTION IS REFUSAL, NOT ADMISSION, and that is the whole finding. An
         * operator row spelled `'Super Admin'` failed this literal, then failed
         * `isAbleTo('Manage Order Refund Request')` -- Laratrust's `permissions_as_gates` is false
         * and there is NO super-admin bypass -- and was refused `index()`, `show()` and all five
         * mutators. Meanwhile `StoreScope` DOES recognise that row and gives it unscoped reads. So
         * the operator could see every store's refunds and action none of them: exactly P4-F089,
         * which this method was written to fix, surviving in the spelling.
         *
         * A LOOSENING, AND ONLY FOR THE OPERATOR. It admits a row the database already treats as
         * the platform admin and nobody else; the permission limb is untouched. THE ORDERING IS
         * UNCHANGED and must stay operator-first, because `isAbleTo()` alone refuses the operator.
         */
        if (\App\Policies\UserPolicy::isOperator($user)) {
            return true;
        }

        return $user->isAbleTo('Manage Order Refund Request');
    }

    /**
     * Resolve a refund request that genuinely belongs to the caller's tenant.
     *
     * Returns null rather than throwing so each caller can answer in its own
     * shape -- these endpoints are called by JS and must stay JSON.
     */
    protected function findRefundInCurrentStore($refundId): ?OrderRefund
    {
        $storeId = getCurrentStore();

        if (empty($storeId) || empty($refundId)) {
            return null;
        }

        /*
         * `GAP-1228` -- PARSE THE IDENTIFIER STRICTLY, BECAUSE `empty()` IS NOT A PARSE.
         *
         * `$refundId` comes from the request body (`$request->refundId`), and `empty()` only
         * refuses `''`, `'0'` and null. MySQL coerces a leading-numeric string in a `WHERE id = ?`
         * comparison, so `'5abc'` reads ROW 5 -- CLAUDE.md's standing rule for this codebase is
         * `filter_var(..., FILTER_VALIDATE_INT)` rather than `is_numeric()`, which accepts `'5.9'`
         * and rejects `'5abc'`, i.e. exactly the wrong way round.
         *
         * HARMLESS AS THINGS STAND, and said so rather than overstated: the `store_id` predicate
         * beside it is the tenant control, and `RefundAmonut()` additionally refuses a refund whose
         * `order_id` is not the route's order (`GAP-390`). So a coerced id lands on a row of the
         * caller's own store and then on that comparison. What this removes is the CLASS: a reader
         * who copies this method for a lookup WITHOUT those two neighbours inherits the coercion.
         *
         * Applied to both finders rather than one, because a rule that holds at one of two doors is
         * the shape this file has already been corrected for twice.
         */
        if (filter_var($refundId, FILTER_VALIDATE_INT) === false) {
            return null;
        }

        return OrderRefund::where('id', (int) $refundId)
            ->where('store_id', $storeId)
            ->first();
    }

    /**
     * Resolve an order inside the caller's tenant.
     */
    protected function findOrderInCurrentStore($orderId): ?Order
    {
        $storeId = getCurrentStore();

        if (empty($storeId) || empty($orderId)) {
            return null;
        }

        /* `GAP-1228`: the same strict parse as {@see findRefundInCurrentStore()}, whose note
           carries the reasoning. This one reads a ROUTE segment rather than a body key, which is
           always a string, so the coercion question is the same. */
        if (filter_var($orderId, FILTER_VALIDATE_INT) === false) {
            return null;
        }

        return Order::where('id', (int) $orderId)
            ->where('store_id', $storeId)
            ->first();
    }

    /**
     * A single JSON refusal shape for these endpoints.
     *
     * 403 for "not allowed", 404 for "not in your tenant" -- deliberately NOT
     * 403 for the second case, so the response does not confirm that an id
     * exists in some other store.
     */
    protected function refundDenied(string $message, int $status)
    {
        return response()->json(['message' => __($message)], $status);
    }

    /**
     * WHO DID THIS. GAP-140 / P4-F086's sibling, P4-F087.
     *
     * WHAT WAS MISSING. Measured at HEAD: the only actor identifier anywhere in this controller
     * was `user_id` on the SETTINGS row written by `updateStatus()`. None of the mutators recorded
     * who accepted a return, who rejected one (which rewrites the order's `final_price`,
     * `product_price` and `product_json`), who put the goods back on the shelf, or who marked the
     * money paid out. A merchant with several staff could not answer "who approved this refund",
     * and neither could the platform operator after the fact.
     *
     * `AuditLog::record()` IS THE MECHANISM THIS APPLICATION ALREADY USES for exactly this -- 18
     * call sites before this change, across the finance, plan, store, user and theme writers -- so
     * no column, no table and no migration is added. It reads the `web` guard EXPLICITLY (a
     * `Customer` or a `DeliveryBoy` on the default guard writes `null` rather than a foreign id),
     * and `AuditAttribution::storeFor()` files the row under the SUBJECT's own `store_id`, which
     * is what keeps an operator's action out of the fabricated store 1 that `getCurrentStore()`
     * hands them.
     *
     * CALLED AFTER THE WRITE HAS COMMITTED, NEVER BEFORE, AND NEVER ON A REFUSAL. A row claiming
     * an action that did not happen is worse than no row -- the same reasoning
     * `markRefundedLinesRestored()` records for the stock marker -- and it is asserted from both
     * sides by `RefundPolicyEnforcementTest::test_a_refused_mutation_records_no_actor_row`.
     *
     * OUTSIDE the mutation's own transaction, also deliberately: an audit insert that failed would
     * otherwise roll back the refund it describes, which would turn a recording gap into a
     * financial one. The trade is the opposite residual -- a committed refund whose audit row
     * failed to write -- and that is the safe direction for this pair.
     *
     * AND THEREFORE GUARDED, WHICH IS THE ONE PLACE THIS DIFFERS FROM THE 18 EXISTING CALL SITES.
     * Each of those records a write it is PART of: a throw there refuses the write, which is
     * correct. This one runs after the commit, so an unguarded throw would answer HTTP 500 with the
     * refund, the stock movement or the payout ALREADY STANDING -- the half-written state
     * CLAUDE.md records as the shape of a real defect (a 500 after a commit is not a refusal).
     * That is not hypothetical for this table: `audit_logs` was applied to production out of band
     * and its migration is a documented no-op there, so the schema it depends on is not something
     * this code can assert.
     *
     * The failure is LOUD in the log and silent to the caller, at `error` rather than `warning` or
     * `critical`, which keeps it out of `docs/security/P01-OBSERVABILITY-INVENTORY.md`'s declared
     * set -- it is a recording fault, not a control firing. The rows themselves are pinned by
     * `RefundPolicyEnforcementTest`, so a regression that stops them being written is caught there
     * rather than by this catch going quiet.
     *
     * THE PREVIOUS STATUS IS PASSED IN, AND THAT IS A CORRECTION TO THIS METHOD'S FIRST FORM
     * RATHER THAN A STYLE CHOICE. It read `$refund->getOriginal('refund_status')`, which is the
     * NEW value by the time this runs: `Model::save()` calls `finishSave()` and that calls
     * `syncOriginal()`, so after `$refund->update(['refund_status' => 'Accept'])` the original and
     * the attribute are both `Accept`. Every row would therefore have claimed the refund was
     * already in the state the action had just moved it to -- `Processing -> Accept` recorded as
     * `Accept -> Accept`, which is a FALSE old value in an audit table whose whole purpose is to
     * say what changed. A null means "this action does not move the status" (the restock door),
     * which is a different claim from "it was already there"; both are pinned by
     * `RefundPolicyEnforcementTest::test_an_audit_row_records_the_status_the_refund_came_from`.
     *
     * @param  array<string, mixed>  $details  what changed, as the audit row's new values
     * @param  string|null  $previousStatus  the status read BEFORE the write, or null when this
     *                                       action does not move the status
     */
    protected function recordRefundAction(
        string $action,
        OrderRefund $refund,
        array $details = [],
        ?string $previousStatus = null
    ): void {
        try {
            \App\Models\AuditLog::record(
                $action,
                $refund,
                ['refund_status' => $previousStatus],
                array_merge([
                    'refund_id' => (int) $refund->id,
                    'order_id' => (int) $refund->order_id,
                ], $previousStatus === null
                    /*
                     * THE KEY CHANGES WITH THE CLAIM, which is a correction an independent review
                     * forced. Every row used to carry `refund_status => <current>` in its NEW
                     * values, so the restock row read `old {refund_status: null} -> new
                     * {refund_status: "Accept"}` -- which a reader takes for a transition INTO
                     * Accept. The null old value is honest (`RefundStock()` writes no status, and
                     * `test_an_audit_row_records_the_status_the_refund_came_from` drives it); it
                     * was the NEW value that lied, i.e. exactly the false reading this method
                     * exists to remove, reintroduced one key along.
                     */
                    ? ['refund_status_unchanged' => $refund->refund_status]
                    : ['refund_status' => $refund->refund_status]
                , $details)
            );
        } catch (\Throwable $e) {
            \Log::error('A refund action could not be attributed; the action itself stands', [
                'action' => $action,
                'refund_id' => $refund->id ?? null,
                'order_id' => $refund->order_id ?? null,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * THE REFUND STATE MACHINE.
     *
     * WHY THIS EXISTS. None of the four mutators below looked at the refund's
     * CURRENT state before writing the next one. Each simply assigned. The
     * vocabulary is not invented here -- it is read off the platform's own code:
     * 'Processing' is the state a request is created in
     * (AccountProfileController:967), and 'Accept', 'Cancel' and 'Refunded' are
     * the three the mutators here write and that OrderRefundDataTable:51 and the
     * refund views already branch on.
     *
     * THE DEFECTS THE MISSING GUARD CAUSED, each independently reachable by
     * replaying one authenticated POST:
     *
     *  1. CancelRefundStatus() does not merely set a status -- it ADDS the
     *     refunded quantities back onto the order's product_json and then
     *     recomputes product_price and final_price from the result
     *     (see that method). With no state check, a second POST ran the restore
     *     loop again: qty, product_price and final_price all grew, without
     *     bound, on every replay. That is an order total inflating on request.
     *
     *  2. updateRefundStatus() wrote 'Accept' from ANY state, so a refund
     *     already 'Refunded' could be moved back to 'Accept' -- un-refunding a
     *     paid-out refund in the records while the money stayed gone -- and a
     *     'Cancel'led request could be silently revived.
     *
     *  3. RefundAmonut() wrote 'Refunded' from any state, including from
     *     'Cancel', so a rejected request could still be paid out.
     *
     * THE LEGAL TRANSITIONS, derived from what each mutator actually does to the
     * order rather than from a guess about intent:
     *
     *   Processing -> Accept     the merchant agrees to the return
     *   Processing -> Cancel     the merchant rejects the request
     *   Accept     -> Refunded   the money is paid back
     *   Accept     -> Cancel     the merchant withdraws before paying out
     *   Refunded   -> (terminal) money has moved; nothing may follow
     *   Cancel     -> (terminal) the order has already been restored
     *
     * Both terminal states are terminal precisely because reaching them had an
     * irreversible side effect: 'Refunded' moved money, 'Cancel' rewrote the
     * order's totals.
     */
    public const STATE_PROCESSING = 'Processing';
    public const STATE_ACCEPT = 'Accept';
    public const STATE_CANCEL = 'Cancel';
    public const STATE_REFUNDED = 'Refunded';

    public const LEGAL_TRANSITIONS = [
        self::STATE_PROCESSING => [self::STATE_ACCEPT, self::STATE_CANCEL],
        self::STATE_ACCEPT => [self::STATE_REFUNDED, self::STATE_CANCEL],
        self::STATE_REFUNDED => [],
        self::STATE_CANCEL => [],
    ];

    /**
     * The states in which the goods are agreed to be coming back, and a stock
     * restoration is therefore defensible.
     */
    public const RESTOCKABLE_STATES = [self::STATE_ACCEPT, self::STATE_REFUNDED];

    /**
     * Refuse an illegal transition, naming both ends of it.
     *
     * An UNKNOWN current state is refused rather than waved through: the column
     * is a plain `string` with no database constraint
     * (2024_02_07_071800_create_order_refunds_table.php), so a row can hold
     * anything, and "I do not know what state this is in" is not a licence to
     * move money.
     *
     * @return array|null null when the move is legal; a [message, status] pair
     *                    otherwise.
     */
    protected function illegalTransition($refund, string $to): ?array
    {
        $from = (string) ($refund->refund_status ?? '');

        if (!array_key_exists($from, self::LEGAL_TRANSITIONS)) {
            \Log::warning('Refund transition refused: unrecognised current state', [
                'refund_id' => $refund->id ?? null,
                'from' => $from,
                'to' => $to,
            ]);

            return [
                'message' => 'This refund request is in a state this action cannot be applied to.',
                'status' => 422,
            ];
        }

        if ($from === $to) {
            // Not merely redundant. For Cancel this is the replay that inflated
            // the order total, and for Refunded it is a second payout record.
            return [
                'message' => 'This refund request is already in that state.',
                'status' => 422,
            ];
        }

        if (!in_array($to, self::LEGAL_TRANSITIONS[$from], true)) {
            \Log::warning('Refund transition refused: illegal transition', [
                'refund_id' => $refund->id ?? null,
                'from' => $from,
                'to' => $to,
            ]);

            return [
                'message' => 'This refund request cannot move from ' . $from . ' to ' . $to . '.',
                'status' => 422,
            ];
        }

        return null;
    }

    /**
     * Lock this request's row for the rest of the caller's transaction: is it still in the state it
     * was judged in?
     *
     * TWO PEOPLE CAN WORK ON ONE REQUEST AT ONCE. Every door here reads the request, judges it and
     * writes afterwards, so without this a request rejected in between was accepted or paid out all
     * the same. On a "no" the caller writes nothing and answers 409, and the person tries again.
     */
    private function requestHasNotMoved(OrderRefund $refund): bool
    {
        /* After the commit as well as at the save: a reader in between would put the old row, and the
           old sum of settled refunds, back into the model cache. {@see Order::reloadForUpdate()} */
        \DB::afterCommit(fn () => rescue(fn () => $refund->flushCache()));

        $state = \DB::table('order_refunds')
            ->where('id', $refund->id)
            ->where('store_id', $refund->store_id)
            ->lockForUpdate()
            ->value('refund_status');

        return (string) $state === (string) $refund->refund_status;
    }

    /**
     * The same question for a door that also works from the order's lines: a cancel gives units back
     * to them, a payout computes the new total from them, and a restock reads what they lost. Another
     * return, refund or restock may have rewritten them since. The order is locked first, as at every
     * other order door, so two of them cannot wait for each other.
     */
    private function nothingHasMoved(Order $order, OrderRefund $refund): bool
    {
        $lines = $order->product_json;

        return $order->reloadForUpdate()
            && $order->product_json === $lines
            && $this->requestHasNotMoved($refund);
    }

    /**
     * What this order's settled refunds add up to now. A payout's ceiling is what was paid less this
     * sum, so a payout of another request of the same order in the meantime makes that ceiling old.
     * Read from the table: the model cache can be behind it.
     */
    private function settledOn(Order $order): float
    {
        return round((float) \DB::table('order_refunds')
            ->where('order_id', $order->id)
            ->where('store_id', $order->store_id)
            ->where('refund_status', self::STATE_REFUNDED)
            ->sum('refund_amount'), 2);
    }

    /** Do the tables still hold what this payout was worked out from? */
    private function isAsRead(Order $order, OrderRefund $refund, array $entitlement): bool
    {
        return \DB::table('orders')->where('store_id', $order->store_id)->where('id', $order->id)->value('product_json') === $order->getRawOriginal('product_json')
            && (string) \DB::table('order_refunds')->where('store_id', $order->store_id)->where('id', $refund->id)->value('refund_status') === (string) $refund->refund_status
            && $this->settledOn($order) === round((float) ($entitlement['already_refunded'] ?? 0), 2);
    }

    /** The one answer of these doors when somebody else was faster. */
    private function refundJustMoved()
    {
        return $this->refundDenied('This order was just updated. Please review it and try again.', 409);
    }

    /**
     * `GAP-1004` — HAS AN EXCHANGE ALREADY PAID FOR A LINE OF THIS REFUND, IN GOODS?
     *
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     * TWO PAYOUT CHANNELS AGAINST ONE RETURNED LINE, DRIVEN END TO END BY AN INDEPENDENT FINANCIAL
     * REVIEW
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     *
     * `App\Services\OrderExchange` credits the customer the line's refundable value against a
     * replacement item. This door pays that same value in cash. Neither read the other, and the
     * `paid_amount` bound cannot connect them because `OrderEntitlementReversal` deliberately
     * preserves that column (`P4-F124`).
     *
     * MEASURED, not reasoned: an exchange credits 200.00 against a 130.00 replacement, then this
     * door answers HTTP 200 `{"status":"Refunded","amount":200}` and stores 200.00. For one
     * returned line worth 200.00 on an order paid 280.00 — **270.00 in cash plus goods quoted at
     * 130.00, so 400.00 of value out and a net loss of 200.00.**
     *
     * The owner's `J41` is *"Any difference must be collected or refunded through approved financial
     * rails. No fabricated settlement or double inventory movement."* A second unreconciled payout
     * channel against the same goods is that prohibition in its money form.
     *
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     * A REFUSAL AND NOT A NETTING-OFF, AND THAT KEEPS IT INSIDE A LANE'S AUTHORITY
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     * Netting the exchange credit off the refund would change what this door PAYS, which this
     * project reserves to the owner even as a conservative tightening — the disposition `GAP-398`
     * records for this same engine. **Refusing changes nothing in the world:** no figure moves, no
     * customer is paid less than before, and the merchant is told which item and what to do. The
     * exchange row is immutable, so the merchant's route is to refund a different line or to treat
     * the exchange as the settlement for that one.
     *
     * **It refuses the WHOLE refund when ANY of its lines is exchanged, which is coarse and
     * deliberate.** A refund row covers several lines in one `product_refund_id` JSON array and
     * this door pays one amount for all of them; there is no per-line payout to withhold. Splitting
     * the payment would be inventing an apportionment on a money path.
     *
     * **FAILS CLOSED, IN EVERY DIRECTION, AND TWO OF THEM WERE OPEN UNDER THIS VERY SENTENCE.**
     * `productsAlreadyExchanged()` answers `null` when it could not read, and that refuses — the
     * reading under which money leaves twice must not be reachable by a dropped connection. An
     * independent review then found that the posture held for the whole list and not for an
     * individual entry: an entry failing `FILTER_VALIDATE_INT` was `continue`d, i.e. the one entry
     * that could not be shown NOT to overlap was the one allowed through, one paragraph below the
     * declared posture. It now refuses, and so does an unreadable store or order id on the refund
     * row itself. **Not reachable today** —
     * `test_premise_the_only_writer_of_product_refund_id_emits_json_entries` pins the only writer of
     * the column to `json_encode`d entries carrying an integer id — so this closes a CLASS rather
     * than a live hole, and a refusal changes nothing in the world, which is the test this project
     * applies to a tightening a lane may make on its own authority.
     *
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     * ONE PARAMETER, AND IT IS THE REFUND. THE TWO-PARAMETER FORM PUT A REFUND ROW WHERE AN ORDER
     * ID WAS READ
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     * This took `($order, $refund)` and derived the exchange question from the FIRST — and
     * `updateRefundStatus()` passed its `OrderRefund` as both, because its only row IS a refund
     * (`findRefundInCurrentStore()`). So the approval door asked *"which products were exchanged on
     * the order whose id equals this REFUND's id"*: `where('original_order_id', $refund->id)`,
     * different key spaces, measured at HTTP **200** with the refund moved to `Accept` once the
     * fixture's ids were made to differ. Both failure directions were real — the approval guard
     * inert in the common case (the payout door's correct call still stopped the cash, so this was
     * never a live double payment), and a FALSE REFUSAL whenever some order of the same store
     * happens to carry the refund's id and has an exchange on a product the refund also names.
     *
     * **The parameter is now TYPE-HINTED `OrderRefund`**, which is the half that stops the mistake
     * coming back: the defect was an `Order`-shaped read of a refund row, and that shape no longer
     * compiles. Both ids come off the refund, so no caller can disagree with another about which
     * order is being asked about.
     *
     * @return array|null  a [message, status] pair to refuse with, or null when the refund may proceed
     */
    protected function exchangeAlreadyPaidForALine(OrderRefund $refund): ?array
    {
        $exchanged = \App\Services\OrderExchange::productsAlreadyExchanged(
            $refund->store_id ?? null,
            $refund->order_id ?? null
        );

        if ($exchanged === null) {
            return [
                'message' => 'This refund could not be checked against the order\'s exchanges. Nothing was changed.',
                'status' => 422,
            ];
        }

        if ($exchanged === []) {
            return null;
        }

        $named = json_decode((string) ($refund->product_refund_id ?? ''), true);

        if (! is_array($named)) {
            /* The approval path refuses such a refund on its own account elsewhere; here an
               unreadable list cannot be shown NOT to overlap, so it refuses. */
            return [
                'message' => 'This refund request has no readable products, so it cannot be checked against the order\'s exchanges.',
                'status' => 422,
            ];
        }

        foreach ($named as $entry) {
            $productId = filter_var(
                is_array($entry) ? ($entry['product_refund_id'] ?? null) : $entry,
                FILTER_VALIDATE_INT
            );

            /* THE SKIP THAT CONTRADICTED THE POSTURE. An entry whose product cannot be read cannot
               be shown not to overlap the exchanged set, so it refuses rather than being passed
               over -- see the FAILS CLOSED paragraph on this method. */
            if ($productId === false) {
                return [
                    'message' => 'This refund request names an item that could not be read, so it cannot be checked against the order\'s exchanges.',
                    'status' => 422,
                ];
            }

            if (in_array((int) $productId, $exchanged, true)) {
                return [
                    'message' => 'An exchange has already been recorded for an item in this refund request, so it cannot also be refunded in cash.',
                    'status' => 422,
                ];
            }
        }

        return null;
    }

    /** The atomic stock writer, shared with the order paths. */
    protected function stockService(): \App\Services\ProductStockService
    {
        return app(\App\Services\ProductStockService::class);
    }

    /**
     * RET-002 — has a merchant inspected these goods and recorded that they cannot be sold again?
     *
     * The plan's 04-F clause is *"فحص حالة المنتج قبل إعادته للبيع"* — inspect the product's
     * condition before returning it to sale. Every control already on this door is about HOW MANY
     * units (`unitsLostByProduct()`'s clamp) or WHETHER TWICE (`stockAlreadyRestored()`, the cache
     * lock, the note marker). None of them asked what state the goods came back in, so a damaged
     * return became sellable inventory on the same evidence as a pristine one.
     *
     * TRUE ONLY WHEN A VERDICT EXISTS AND SAYS NOT RESELLABLE, so a store that has recorded none
     * — every store on the platform today — sees no change at all. The gate can only ever credit
     * LESS stock, never more.
     *
     * THE CALLER SKIPS WITHOUT TOUCHING `$creditedProducts`, which is what
     * `markRefundedLinesRestored()` stamps `Order::LINE_STOCK_RESTORED` from. Stamping a line whose
     * stock was withheld would be the false "the goods are back" claim this door's own
     * `unitsLostByProduct()` then reads as evidence — it would suppress the legitimate restock once
     * the item is re-inspected as resellable. The units the clamp already took off `$lostLeft` are
     * not lost either: `$lostLeft` is rebuilt from the order's lines on every call, and the line
     * stays unstamped, so the bound is whole again next time.
     */
    /**
     * `J40` — GUARDED BY THE STATE, NOT THE BOOLEAN. See the matching note on
     * `OrderController::returnedGoodsAreNotSellable()`: since 2026-12-02 a line can also be withheld
     * because the store REQUIRES an inspection and none is recorded, and this sentence —
     * *"its recorded condition"* — is not true of that case. `ReturnInspection` logs it once with
     * this door's name.
     *
     * `GAP-364`'s relaxation composes with the new cause unchanged, and that is worth stating: the
     * caller relaxes its replay marker when `$restored === 0 && $withheldByCondition > 0`, i.e.
     * nothing was credited so a retry has nothing to duplicate. Under the policy with no verdicts
     * recorded, EVERY line is withheld and nothing is credited, so the marker is not written and the
     * merchant can credit the units later — once somebody has inspected them. That is the behaviour
     * the policy is for.
     */
    protected function returnedGoodsAreNotSellable(OrderRefund $refund, $storeId, $productId, $variantId): bool
    {
        $eligibility = app(\App\Services\ReturnInspection::class)->restockEligibility(
            $storeId,
            $refund->order_id,
            $productId,
            $variantId,
            'OrderRefundController::RefundStock'
        );

        if ($eligibility['eligible']) {
            return false;
        }

        if ($eligibility['state'] === \App\Services\ReturnInspection::INELIGIBLE_RECORDED) {
            \Log::warning('Refund restock withheld a line from sale: its recorded condition is not resellable', [
                'refund_id' => $refund->id,
                'order_id' => $refund->order_id,
                'store_id' => $storeId,
                'product_id' => $productId,
                'variant_id' => $variantId,
                'verdict' => $eligibility['verdict'],
                'decision' => 'RET-002',
            ]);
        }

        return true;
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */

    public function index(OrderRefundDataTable $dataTable)
    {
        /*
         * P4-F089 -- THE PLATFORM OPERATOR WAS LOCKED OUT OF THE LIST OF REFUNDS THEY COULD
         * OTHERWISE ACCEPT, REJECT, RESTOCK AND PAY OUT.
         *
         * This read `auth()->user()->isAbleTo('Manage Order Refund Request')` with NO operator
         * limb, while the five mutators below all share `canManageRefunds()`, which tests the
         * operator FIRST. There is no super-admin bypass in this application -- operator status is
         * a string comparison on `users.type` and Laratrust's `permissions_as_gates` is false --
         * so `isAbleTo()` ALONE REFUSES THE OPERATOR. Measured before the fix: the operator was
         * redirected with "Permission denied." while `updateRefundStatus` answered them 200.
         *
         * Reusing the shared predicate rather than copying its two limbs is the point: a second
         * copy is a second thing to drift, and this family has already produced a gate that
         * refused the store's own owner.
         */
        if (! $this->canManageRefunds()) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        $refund_requests = OrderRefund::where('store_id', getCurrentStore())->get();

        return $dataTable->render('order.refund_request', compact('refund_requests'));
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        /*
         * THE AUTHORIZATION REVIEW OF `wk/money`, FIX 1 (2026-11-30) -- THIS METHOD HAD NO
         * PERMISSION CHECK, AND `J39` PUT THE PAYOUT FIGURES INTO IT.
         *
         * `canManageRefunds()` guards `index()` and all five mutators -- `updateRefundStatus()`,
         * `CancelRefundStatus()`, `RefundStock()`, `updateFinalPrice()`, `RefundAmonut()` -- and
         * did not guard this one. The asymmetry is PRE-EXISTING (the review confirmed it on the
         * integration base too) and the docblock above `index()` describes it, so this is not a
         * defect `J39` introduced. What `J39` DID introduce is what the gap discloses: the
         * refund-entitlement breakdown below -- returned goods, shipping charged, tax paid, the
         * most that can be refunded, and the nil-cause flags -- is the merchant's payout, and it
         * was readable by a principal refused every door that could act on it.
         *
         * THE EXPOSURE IS WITHIN-TENANT, which is why it is LOW and not a blocker: the ownership
         * predicate lives in `OrderDocumentAccessGuard::TARGETS` and already refuses another
         * store's order with `abort(403)`. The principal this admits and this check now refuses is
         * staff of THIS store holding `Manage Order` but not `Manage Order Refund Request`.
         *
         * THE SHARED PREDICATE, NOT A COPY OF ITS LIMBS -- the same reason `index()`'s own note
         * gives: a second copy is a second thing to drift, and this family has already produced a
         * gate that refused the store's own owner (P4-F089). It is therefore operator-first by
         * construction, which matters because there is no super-admin bypass in this application.
         *
         * BEFORE THE `try`, DELIBERATELY. Inside it, a future edit that raised rather than
         * returned would be swallowed by the catch-all below and the refusal would reach the
         * merchant as *"Something Went wrong."* -- a refusal that cannot be told from a bug.
         *
         * NOTHING WIDER THAN `index()`. This grants nobody anything; it refuses a reader. The
         * ownership and tenancy of the route are untouched, and the method's own cross-tenant
         * posture is unchanged (see the note on `Order::order_detail()` below).
         * `RefundSettlementCarriesTheTaxTest::test_the_refund_screen_refuses_a_principal_without_the_refund_permission`
         * drives it over the REAL route -- a direct handler call cannot see this check, and the
         * case's positive control is what makes the refusal attributable to the permission rather
         * than to the guard.
         */
        if (! $this->canManageRefunds()) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        try {
            $id = Crypt::decrypt($id);
            $order = Order::order_detail($id);
            $refund_requests = OrderRefund::where('order_id', $order['id'])->first();

            $product_refund_id_json = $refund_requests["product_refund_id"];
            $product_refund_id_array = json_decode($product_refund_id_json, true);

            $productRefundData = []; // Initialize an array to store product_refund data

            /*
             * `GAP-366` (second half) / `P01-E1` — THE ORDER IS RESOLVED **BEFORE** THE DISPLAY
             * LOOP, BECAUSE THE DISPLAY NAME NEEDS THE VARIANT AND THE ORDER IS WHERE IT LIVES.
             * =========================================================================================
             *
             * These two statements were a few blocks further down, feeding the condition column
             * only. They are HOISTED rather than duplicated: a second resolver would be a second
             * thing to drift, which is the hazard `RefundStock()`'s own correction records.
             * Everything below that used them is unchanged and still reads these variables.
             */
            $orderModel = $this->findOrderInCurrentStore($order['id']);
            $returnVariantIds = $orderModel === null ? [] : $this->resolveVariantIdsFromOrder($orderModel);

            foreach ($product_refund_id_array as $item) {
                if (isset($item['product_refund_id'])) {
                    $productRefundId = $item['product_refund_id'];
                    $quantity = $item['quantity'];
                    $returnPrice = $item['return_price'];

                    // Retrieve product data based on product_refund_id
                    $product = Product::find($productRefundId);

                    /*
                     * A REFUND LINE CAN NAME A PRODUCT THAT IS GONE, and `$product->name` on null
                     * raised *"Attempt to read property on null"* inside this `try` — so one
                     * deleted product took the WHOLE refund screen down with
                     * *"Something Went wrong."*, for every line. `order_refunds.product_refund_id`
                     * is JSON with no foreign key onto `products`, so a merchant's own delete
                     * leaves exactly this row behind; it is ordinary, not exotic.
                     *
                     * The id is still the KEY of the row below, so the quantity and the return
                     * price the merchant filed are still shown — only the name is unknown.
                     *
                     * THE EXISTING KEY, NOT A NEW ONE. `__('Product no longer available')` is
                     * already declared in `en.json` AND `ar.json` and already used in exactly this
                     * sense by `cart/show.blade.php` and `wishlist/show.blade.php` (a line whose
                     * product row is gone). Inventing a synonym would add an undeclared string in
                     * fifteen locales and move the localisation ratchets for nothing.
                     */
                    $productName = $product === null
                        ? __('Product no longer available')
                        : (string) $product->name;

                    // Check if the product has a variant
                    if ($product !== null && $product->variant_product == '1') {
                        /*
                         * `GAP-366` — THIS READ WAS `ProductVariant::where('id', $product->id)`:
                         * A VARIANT LOOKED UP BY A **PRODUCT** ID.
                         * =================================================================
                         *
                         * `products.id` and `product_variants.id` are different key spaces — two
                         * independent auto-increment sequences over one shared database — so the
                         * numbers collide as a matter of arithmetic rather than of attack. The read
                         * therefore returned a variant of a DIFFERENT product, and
                         * `ProductVariant` CARRIES NO `StoreScope` AT ALL. It is absent from
                         * `config/tenancy.php` entirely and the model is `use HasFactory, Cachable;`
                         * with no `BelongsToStore` — so this is NOT the `Product` case, where a
                         * scope IS registered and `StoreScope::isActiveFor()` short-circuits it to
                         * nothing. The CONCLUSION is identical, no predicate for ANY principal, and
                         * the MECHANISM is not: `getGlobalScopes()` answers `[]` here and the
                         * misleading `[StoreScope]` there, so a reader who checks it gets a
                         * straight answer on this model and a trap on the other. Measured in both
                         * directions 2026-12-16, after an independent review of this very fix found
                         * this comment asserting the `Product` mechanism of a model that has none.
                         * Either way the row could be another
                         * STORE's, and its `variant` string was printed on this merchant's screen.
                         * Where no row carried the number at all, `$product->variant` on null
                         * raised and the screen was lost — the failure a merchant actually hits.
                         *
                         * THE CORRECTION IS `RefundStock()`'s, NOT A SECOND SPELLING OF IT. That
                         * method was fixed for precisely this read (`ProductVariant::find(
                         * $product->id)`, which restored stock to the wrong row) and its shape is:
                         * take the variant id from the ORDER's own `product_json` — the refund
                         * payload records none — then ask with the PARENT and the STORE both in
                         * the predicate, and where the order names no single variant, do not guess.
                         *
                         * IT FAILS SOFT, exactly like the condition column beside it: an
                         * unresolvable variant, or an order this store does not own, yields the
                         * product's own name rather than a wrong name and rather than a dead
                         * screen. `resolveVariantIdsFromOrder()` answers null for a product whose
                         * lines carry DIFFERENT variant ids, because that choice is undecidable —
                         * the same lines `RefundStock()` already skips.
                         *
                         * NOTE IT NO LONGER REASSIGNS `$product`. The old line overwrote the
                         * Product with a ProductVariant, so every later reader of `$product` in
                         * this loop would have been reading the wrong model.
                         *
                         * WHAT IT COSTS THE PLATFORM OPERATOR — WRITTEN DOWN HERE BECAUSE
                         * `RefundStock()` WRITES ITS OWN COST DOWN AND THIS DID NOT.
                         * `getCurrentStore()` answers store 1 for a `super admin` whose
                         * `current_store` is empty, so an operator reading store 7's refund screen —
                         * which `OrderDocumentAccessGuard` admits them to, and which
                         * `Order::order_detail()` serves unscoped — resolves no order through
                         * `findOrderInCurrentStore()` and loses the variant suffix, exactly as the
                         * inspection column, the entitlement block and the exchange panel beside it
                         * already degrade. For a DISPLAY door that is the safe direction, and it is
                         * still a real capability cost rather than a no-op: the route back is to
                         * switch `current_store`, not to widen the predicate.
                         *
                         * AND THE UNRESOLVED-VARIANT BRANCH NO LONGER REFUSES IN SILENCE.
                         * `product_variants.store_id` is nullable, carries no foreign key, and
                         * GAP-237 records it drifting — so a LEGITIMATE legacy row can fail this
                         * predicate. The restock door logs that case loudly; this one said nothing,
                         * so a merchant learned of a drifted row only when stock failed to move,
                         * which is the late signal. The warning below fires only where the order
                         * NAMED a variant and it did not resolve. An ordinary line with no variant
                         * is not that case and stays quiet.
                         */
                        $variantId = $returnVariantIds[(string) $productRefundId] ?? null;

                        $variantRow = $variantId === null ? null : ProductVariant::where('id', $variantId)
                            ->where('product_id', $product->id)
                            ->where('store_id', $orderModel->store_id)
                            ->first();

                        if ($variantId !== null && $variantRow === null) {
                            \Log::warning('Refund screen could not resolve the variant the order names; the line shows the product name', [
                                'store_id' => $orderModel->store_id,
                                'order_id' => $orderModel->id,
                                'product_id' => $product->id,
                                'variant_id' => $variantId,
                            ]);
                        }

                        if ($variantRow !== null) {
                            $productName = $productName . ' - ' . $variantRow->variant;
                        }
                    }

                    // Store the data in an associative array with product_refund_id as the key
                    $productRefundData[$productRefundId] = [
                        'product_name' => $productName,
                        'quantity' => $quantity,
                        'return_price' => $returnPrice,
                    ];
                }
            }

            /*
             * RET-002 — THE CONDITION COLUMN'S DATA, and the one thing about it that matters.
             *
             * THE VARIANT IS RESOLVED THE SAME WAY THE GATE RESOLVES IT. `App\Services\
             * ReturnInspection` keys a verdict on (store, order, product, variant), and
             * `RefundStock()` asks it with the variant it took from
             * `resolveVariantIdsFromOrder()` — the ORDER's own `product_json`, because the refund
             * payload records no variant id. A screen that posted `variant_id = 0` for a variant
             * line would file the verdict under a key the gate never reads: the merchant would see
             * "damaged" recorded and the goods would still go back on sale. So the same resolver is
             * called here, and the control posts what it returns.
             *
             * (The display name above HAD the opposite bug and this paragraph said it was not fixed
             * here. `GAP-366`'s second half closed it: `ProductVariant::where('id', $product->id)`
             * looked a variant up by a PRODUCT id — different key spaces, the same wrong-row read
             * `RefundStock()` was corrected for — and it is now resolved from this same
             * `$returnVariantIds` map, which is why the two statements below are HOISTED above that
             * loop rather than left here. **It was not merely cosmetic:** `ProductVariant` carries
             * no tenant predicate for anybody, so a colliding id printed ANOTHER STORE's variant
             * name on this merchant's screen, and a missing one took the screen down through this
             * method's own catch-all. Driven by
             * `Tests\Feature\Security\RefundScreenVariantNameIsTheOrdersOwnVariantTest`.)
             *
             * Both reads are store-scoped and both fail SOFT: a cross-tenant or missing order
             * yields no variants and no verdicts, so the column renders as "not recorded" rather
             * than taking the screen down.
             *
             * ONE EDGE WHERE A VERDICT RECORDED FROM THIS SCREEN IS INERT, said rather than left to
             * be found: `resolveVariantIdsFromOrder()` answers `null` for a product whose lines
             * carry DIFFERENT variant ids, because the choice is undecidable and must not be
             * guessed. The control then posts `variant_id = 0` and the verdict is filed under a key
             * the gate will not read for that line. It costs nothing, because `RefundStock()`
             * SKIPS exactly those lines anyway — *"Refund restock could not resolve which variant
             * was returned; line skipped"* — so no stock is credited for them with or without a
             * verdict. The day that skip is replaced by a real per-line choice, this control needs
             * the same choice.
             */
            /* `$orderModel` and `$returnVariantIds` are resolved ONCE, above the display loop that
               now also needs them — see the hoist there. Re-resolving them here would be a second
               read of the same two rows and a second thing to keep in step. */
            $returnInspections = app(\App\Services\ReturnInspection::class)
                ->forOrder(getCurrentStore(), $order['id']);

            foreach ($productRefundData as $pid => $row) {
                $variantId = (int) ($returnVariantIds[(string) $pid] ?? 0);
                $productRefundData[$pid]['variant_id'] = $variantId;
                $productRefundData[$pid]['inspection'] =
                    $returnInspections[(int) $pid . ':' . $variantId] ?? null;
            }

            $returnVerdicts = \App\Services\ReturnInspection::VERDICTS;

            /*
             * `RET-003` / `RET-004` — THE EXCHANGE CONTROL'S DATA (`GAP-1003`).
             *
             * `App\Services\OrderExchange` and `POST order-exchange` shipped on owner ruling `J41`
             * with **no view in the repository referencing them** — measured: zero occurrences of
             * `order-exchange` under `resources/views/`. So the operation existed and no merchant
             * could perform one, which is `F237`: a mechanism recorded as DONE whose production
             * callers never existed.
             *
             * THREE THINGS, AND NONE OF THEM IS A RULE OF ITS OWN.
             *
             * 1. **Eligibility comes from the ENGINE**, line by line
             *    ({@see \App\Services\OrderExchange::eligibilityFor()}), which asks the same
             *    private predicates `record()` asks, in the same order. A loop here deciding
             *    *"is this line returned"* would be a second answer to one question and would
             *    drift towards offering a control the door refuses.
             *
             * 2. **The authorisation asked is the DOOR's, not this screen's**, and the three
             *    permissions really are three: `OrderDocumentAccessGuard::PERMISSION` is
             *    `'Show Order'`, `canManageRefunds()` wants `'Manage Order Refund Request'`, and
             *    the exchange door's `OrderPolicy::updateStatus` wants `'Manage Order'`. Order-desk
             *    staff can hold the first two and not the third, so the panel is rendered on the
             *    gate that will actually answer the POST. `eligibilityFor()` is handed the
             *    principal and asks `updateStatus` itself, operator-first.
             *
             * 3. **The replacement catalogue is explicitly store-scoped.** `Product` is NOT in
             *    `config/tenancy.php`'s `scoped_models` and `null_tenant` is `open`, so
             *    `getGlobalScopes()` answering `[StoreScope]` is the wrong question and the
             *    predicate has to be written. The store comes from `$orderModel->store_id` — the
             *    row this handler already resolved through `findOrderInCurrentStore()` — and never
             *    from request input, which would only compare the caller's own two values. The
             *    engine validates the chosen replacement against the same store again, so a
             *    tampered option id is refused (`REFUSED_REPLACEMENT_FOREIGN`) rather than trusted.
             *
             * NO FIGURE IS PREVIEWED. The credit, the difference and its direction are
             * `RefundIntegrityService`'s answer and are produced once, by `record()`, at commit.
             * The screen shows what the recorded row carries.
             */
            $exchangeActor = Auth::user();
            $exchangeReplacements = [];
            $recordedExchanges = [];
            $recordedExchangeRequests = [];

            if ($orderModel !== null) {
                foreach ($productRefundData as $pid => $row) {
                    $productRefundData[$pid]['exchange'] = \App\Services\OrderExchange::eligibilityFor(
                        $orderModel,
                        $pid,
                        $row['variant_id'] ?? 0,
                        $exchangeActor
                    );
                }

                /* Keyed by product id so the view can show an exchange beside the line it belongs
                   to. `forOrder()` is store-scoped and fails soft to an empty list. */
                foreach (\App\Services\OrderExchange::forOrder($orderModel->store_id, $orderModel->id) as $recorded) {
                    $recordedExchanges[(int) ($recorded->product_id ?? 0)] = $recorded;
                }

                /*
                 * `J330` -- WHAT HAS BEEN ASKED OF THE CUSTOMER FOR AN UNEVEN EXCHANGE, AND WHETHER
                 * IT ARRIVED. Owner ruling, 2026-12-05: *"Until the difference is genuinely
                 * settled, display an honest pending-payment state."*
                 *
                 * This screen is where the exchange is RECORDED, so it is where a merchant first
                 * sees "The customer owes the difference" -- and before this ruling that sentence
                 * had no next step on any surface. The state is mirrored here rather than
                 * duplicated: the control lives on the order view's exchange card, which is the
                 * one entry point for the operation, and a second form here would be the
                 * two-surfaces-two-rules hazard that card's own note records.
                 *
                 * KEYED BY EXCHANGE ID BY THE SERVICE and re-keyed by PRODUCT id here, so the view
                 * can read it beside the line it belongs to exactly as it reads `$recordedExchanges`.
                 * The store comes from the ORDER row, never from request input, and the read fails
                 * soft to an empty array.
                 */
                $byExchangeId = app(\App\Services\ExchangeDifferenceCollection::class)
                    ->governingRequestsForOrder($orderModel->store_id, $orderModel->id);

                foreach ($recordedExchanges as $productId => $recorded) {
                    if (isset($byExchangeId[(int) ($recorded->id ?? 0)])) {
                        $recordedExchangeRequests[$productId] = $byExchangeId[(int) $recorded->id];
                    }
                }

                /* Only fetched when some line can actually be exchanged: a catalogue read for a
                   screen that will offer no control is work nobody asked for. */
                $anyOffered = false;

                foreach ($productRefundData as $row) {
                    if (($row['exchange']['offered'] ?? false) === true) {
                        $anyOffered = true;
                        break;
                    }
                }

                if ($anyOffered) {
                    /*
                     * TWO PREDICATES, AND THE SECOND IS NOT COSMETIC.
                     *
                     * `store_id` because `Product` is absent from `config/tenancy.php`'s
                     * `scoped_models`, so `StoreScope` adds nothing and the tenant predicate has
                     * to be written -- `getGlobalScopes()` answering `[StoreScope]` is the wrong
                     * question for this model.
                     *
                     * `variant_product = 0` because the form posts `replacement_product_id` and
                     * NO variant id, while `OrderExchange::resolveReplacement()` branches on the
                     * posted variant id alone: an absent id takes the non-variant limb and routes
                     * the stock movement to `products.product_stock`. Offering a variant parent
                     * here therefore decrements the parent while the variant that actually ships
                     * is never debited -- or, on a `not_allow` row, tells the merchant there is no
                     * stock of something that is in stock. Every other caller picks that branch
                     * from the ORDER LINE, where an absent id means "this line has no variant";
                     * here it would mean "this product has no variants", which is a different
                     * question. Until there is a variant selector, the picker offers only what
                     * the door ships correctly.
                     *
                     * `= 0` AND NOT `!= 1`: the column is 0/1 with a DEFAULT OF 1, so whitelisting
                     * the safe value keeps a third value or a NULL out, where blacklisting the
                     * dangerous one would let it through.
                     */
                    $exchangeReplacements = Product::where('store_id', $orderModel->store_id)
                        ->where('variant_product', 0)
                        ->orderBy('name')
                        ->get(['id', 'name', 'price']);
                }
            }

            $plan = Plan::find(Auth::user()->plan_id);
            $store = Store::find(getCurrentStore());
            /* `GAP-1102`: ORDERED, so this read is deterministic rather than inheriting whatever
               order the engine happens to return, and so it answers with the row
               `RefundPolicy::allows()` answers with -- `orderBy('id')` then the LAST value for a
               name. `GAP-1112`/`GAP-1009`: `updateStatus()` keyed its row on
               (store_id, user_id, name) until 2026-12-16, so two staff of one store made two rows
               per name; it now resolves the row this read answers with, and the rows it already
               left behind are not deleted, so the ordering is still load-bearing. See
               {@see updateStatus()} -- the explanation lives there and is not restated here. */
            $RefundStatus = OrderRefundSetting::where('store_id',$store->id)
                    ->orderBy('id')
                    ->pluck('is_active', 'name')->toArray();

            /*
             * J39-a -- WHAT THE MERCHANT IS ABOUT TO PAY OUT, AND WHERE EACH PART OF IT COMES FROM.
             *
             * The owner's ruling of 2026-11-30 requires a full refund to INCLUDE the recorded tax,
             * server-side. The server does that in `RefundAmonut()`; this is the other half of the
             * requirement -- *"the merchant must be able to see what they are paying out"* -- and
             * before it this screen named the tax nowhere at all.
             *
             * THE SAME METHOD THAT BOUNDS THE PAYOUT, so the screen cannot disagree with the
             * settlement: one source of truth, read twice. Nothing computed here is posted back;
             * the refund button still posts the cell it always posted, and the server completes it.
             *
             * `$orderModel` is the store-scoped lookup already made above for the inspection
             * column, so this adds no second order read. It can be null (a cross-tenant or missing
             * id, which that lookup fails SOFT on), and the view simply omits the block then --
             * the same posture as the inspection column beside it.
             */
            $refundEntitlement = null;

            if ($orderModel !== null) {
                $entitlement = app(\App\Services\RefundIntegrityService::class)
                    ->refundEntitlementLimit($orderModel, __METHOD__);

                /*
                 * `$store->id` AND NOT `$store`, which the first form of this block got wrong and
                 * which no assertion could have caught. `currency_format_with_sym()`'s second
                 * parameter is a store ID: it reaches `Setting::where('store_id', $x)`, and an
                 * Eloquent model binds there as its own JSON through `Model::__toString()` -- so
                 * the lookup matched no row, threw nothing, and the breakdown rendered with the
                 * DEFAULT symbol and separators instead of the store's. A test asserting that
                 * "540.00" appears passes either way.
                 */
                $refundEntitlement = [
                    'goods' => currency_format_with_sym($entitlement['goods'], $store->id),
                    'shipping' => currency_format_with_sym($entitlement['shipping'], $store->id),
                    'tax' => currency_format_with_sym($entitlement['tax'], $store->id),
                    'limit' => currency_format_with_sym($entitlement['limit'], $store->id),
                    /*
                     * THE SENTENCE THE SCREEN SHOWS ASKS THE SAME QUESTION THE PAYOUT ASKS, and
                     * `F1` of the second independent financial review is that the question was the
                     * wrong one in BOTH places. `includes_tax` read
                     * `! $entitlement['paid_ceiling_applied']`, so on every couponed order the
                     * screen also told the merchant no tax would be added -- which was true, and
                     * was the defect. The flags below are the shape the payout now reads, so the
                     * two still cannot disagree.
                     */
                    /*
                     * `J49-A`, 2026-12-03: THE BASIS CONDITION IS MIRRORED HERE BECAUSE THE
                     * COMMENT ABOVE PROMISES THE TWO CANNOT DISAGREE, AND WITHOUT IT THEY COULD.
                     * `settlementAmount()` now also requires a `taxable_base` the recorded tax
                     * could actually have been charged on (`basis >= tax`, `F1` of the third
                     * review), so a tax-on-top order whose recorded total does not exceed its own
                     * shipping and tax, or whose coupon has eaten the basis, withholds the
                     * completion -- while this flag would still have told the merchant the tax
                     * would be added. One more read of a key the entitlement always populates, no
                     * second derivation; the comparison is spelled the same way in both places so
                     * a future change to the threshold is one grep.
                     *
                     * WHAT THIS FLAG CLAIMS, AND THE FIRST VERSION OF THIS PARAGRAPH GOT IT
                     * WRONG -- `F5`/`F6` OF THE THIRD INDEPENDENT FINANCIAL REVIEW.
                     *
                     * It said the flag's sentence *"stays true"* because *"the shipped screen has
                     * no editable amount input, so the only figures it can post are the goods and
                     * the goods plus shipping, and BOTH still carry the whole recorded tax"*. The
                     * first clause is true and the conclusion does not follow. The screen has no
                     * editable input, but the figure it posts is NOT computed here: it is read
                     * from `order_refunds.product_refund_price`, which
                     * `AccountProfileController::order_refund_request()` stores from the
                     * SHOPPER's own `product_sub_total` hidden field
                     * (`front_end/pages/refund_order.blade.php`), rendered into
                     * `refund_details.blade.php`'s `refunded_amount` cell and read back by the
                     * settle handler's own JS. So a payout SMALLER than the taxable base needs no
                     * crafted request at all -- it is the ordinary path for any order whose stored
                     * shopper figure is below the goods -- and the old sentence would have
                     * promised a full tax refund beside a payout carrying a fraction of it.
                     *
                     * THE SENTENCE IS THEREFORE REWORDED RATHER THAN THE PREMISE DEFENDED: the
                     * screen and the post-settlement message both now say the tax ON THE AMOUNT
                     * REFUNDED is added, which is true of a full payout and of a share. The
                     * no-editable-input fact is still worth keeping and still has its own test
                     * (`test_premise_the_refund_screen_has_no_editable_amount_input`) -- it is
                     * what stops a MERCHANT choosing the figure -- but it was never what made the
                     * tax claim safe.
                     */
                    'includes_tax' => $entitlement['tax'] > 0
                        && $entitlement['whole_order_returned']
                        && $entitlement['charge_shape'] === \App\Services\RefundIntegrityService::CHARGE_TAX_ON_TOP
                        && (float) ($entitlement['taxable_base'] ?? 0)
                            >= (float) ($entitlement['tax'] ?? 0),
                    'tax_inside_the_lines' => $entitlement['tax'] > 0
                        && $entitlement['whole_order_returned']
                        && $entitlement['charge_shape'] === \App\Services\RefundIntegrityService::CHARGE_TAX_INSIDE_THE_LINES,
                    'tax_not_decomposable' => $entitlement['tax'] > 0
                        && $entitlement['whole_order_returned']
                        && $entitlement['charge_shape'] === \App\Services\RefundIntegrityService::CHARGE_NOT_DECOMPOSABLE,
                    /*
                     * `GAP-1102` -- THE SHIPPING BOX IS RENDERED FROM THE ANSWER THE CEILING TOOK,
                     * NOT FROM A SECOND READ OF THE SAME SETTING.
                     *
                     * The box used to render on `$RefundStatus['shiping_deduct']`, an Eloquent
                     * `pluck('is_active', 'name')` with NO `ORDER BY`, while the server's gate read
                     * the same rows raw with `orderBy('id')->last()`. `updateStatus()` then keyed
                     * its row on (store_id, user_id, name), so two staff of one store made two rows
                     * per name and the two reads can pick different ones -- including the direction
                     * that matters since `J1`: the screen renders the box and the server answers
                     * 422, telling a merchant to switch on a setting their own screen shows as on.
                     * (The writer's half of that is `GAP-1112`, closed 2026-12-16; this paragraph
                     * describes the state the box was moved for and is left as the record.)
                     *
                     * ONE ANSWER MAKES THE DISAGREEMENT UNEXPRESSIBLE, whatever the row order or
                     * the cache does, which is why this is the fix rather than adding an `ORDER BY`
                     * to three view reads. `refundEntitlementLimit()` is the single door that reads
                     * the toggle (`GAP-1100`), and the ceiling, the refusal and this box now all
                     * take its answer.
                     *
                     * FAIL-CLOSED when the order could not be loaded: `$refundEntitlement` is null
                     * and the box does not render. The screen has no figures at all in that case,
                     * and offering a control whose server-side answer is unknown is the shape this
                     * row exists to remove.
                     */
                    'shipping_offered' => (bool) ($entitlement['shipping_offered'] ?? false),
                    /*
                     * `GAP-1221` -- THE SECOND AXIS OF THE SAME DISAGREEMENT, WHICH `GAP-1102`
                     * DID NOT COVER.
                     *
                     * `RefundPolicy`'s docblock says the box, the ceiling and the 422 are *"ONE
                     * answer"*. The LITERAL property holds -- the 422 fires only when the policy
                     * is off and the box renders only when it is on, so no refusal ever
                     * contradicted a rendered box. The stronger sentence did not: the ceiling's
                     * shipping ARM also requires the whole order to have come back
                     * (`$wholeOrderReturned ? … : 0.0`), and the box asked about the policy and
                     * the plan alone. So it was on the screen of a PARTIALLY returned order,
                     * where ticking it adds a delivery charge the server will not pay -- and
                     * recorded a column write in `audit_logs` that did not happen.
                     *
                     * REPORTED AS THE CEILING'S OWN ANSWER, for the same reason
                     * `shipping_offered` is: one source, read twice, rather than a second
                     * derivation of "the whole order came back" on the screen.
                     */
                    'whole_order_returned' => (bool) ($entitlement['whole_order_returned'] ?? false),
                    'bounded_by_what_was_paid' => (bool) $entitlement['paid_ceiling_applied'],
                    'nothing_paid' => $entitlement['basis'] === \App\Services\RefundIntegrityService::BASIS_NOTHING_PAID,
                    /* `F3`: a DIFFERENT nil cause with a different remedy -- record the order's
                       total, not its payment -- so it gets its own sentence rather than the one
                       above, which would send the merchant to fix the wrong thing. */
                    'no_recorded_amount' => $entitlement['basis'] === \App\Services\RefundIntegrityService::BASIS_NO_RECORDED_AMOUNT,
                    /*
                     * `GAP-1224` -- THE THIRD NIL CAUSE, WHICH THE SERVER GOT A SENTENCE FOR AND
                     * THE SCREEN DID NOT.
                     *
                     * `GAP-1103` introduced `BASIS_ALREADY_REFUNDED` and gave `RefundAmonut()` its
                     * own refusal. This array kept TWO flags, so a fully refunded order fell
                     * through the view's disclosure chain to one of the TAX arms: MEASURED on the
                     * canonical 540.00 order after one settled 540.00 refund -- `limit` 0.00,
                     * `tax` 20.00, `whole_order_returned` true -- the merchant read *"This order's
                     * goods, shipping and tax do not add up to the amount it records as charged"*
                     * beside a 0.00 ceiling. The sentence is about a decomposition nobody asked
                     * about and the fact is that there is nothing left to refund.
                     *
                     * THE SAME STRING THE REFUSAL USES, deliberately: one sentence for one fact,
                     * already translated in both language files, so the screen and the server
                     * cannot describe the same ceiling two ways.
                     */
                    'already_refunded_in_full' => $entitlement['basis'] === \App\Services\RefundIntegrityService::BASIS_ALREADY_REFUNDED,
                ];
            }

            return view('order.refund_details', compact(
                'order',
                'refund_requests',
                'RefundStatus',
                'plan',
                'productRefundData',
                'returnVerdicts',
                'refundEntitlement',
                'exchangeReplacements',
                'recordedExchanges',
                'recordedExchangeRequests'
            ));
        } catch (\Throwable $th) {
            return redirect()->back()->with('error', __('Something Went wrong.'));
        }
    }

    /**
     * SAVE THE SETTINGS SCREEN'S REFUND TAB. `GAP-1112` / `GAP-1009`.
     * =========================================================================================
     *
     * THE ROW THIS WRITES IS THE ROW THE READERS READ, and it was not. Every consumer of
     * `order_refund_settings` keys on **(store_id, name) at the highest id** -- the two gates in
     * {@see \App\Services\RefundPolicy::allows()} and
     * {@see \App\Services\RefundPolicy::shippingRefundDisclosure()} by `orderBy('id')->pluck()
     * ->last()`, and the three screen reads ({@see show()},
     * {@see \App\Http\Controllers\AccountProfileController::order_refund()} and
     * `resources/views/setting/refund_setting.blade.php`) by `orderBy('id')->pluck('is_active',
     * 'name')`, where an array key written twice keeps the value written LAST, which over an
     * ordered set is the highest id. One tuple, five readers.
     *
     * This handler resolved its row on **(store_id, user_id, name)**. So two staff of one store
     * produced two rows per name, and whoever saved the tab FIRST owned the store's policy for
     * good: their row has the lower id, every later save of theirs updates that row, and no reader
     * ever looks at it again.
     *
     * **WHY THAT IS NOT A TIDINESS QUESTION ANY MORE.** `require_inspection` WITHHOLDS INVENTORY at
     * all three restock doors ({@see \App\Services\ReturnInspection::restockEligibility()}), so a
     * merchant who cannot switch it off has their own returned goods held back indefinitely, with
     * nothing but a refusal note to show for it. That is `GAP-1009`, raised by the independent
     * tenancy/authorization review of `GAP-1000`; `GAP-1112` is the same shape recorded against the
     * writer itself.
     *
     * **THE HIGHEST ID, NOT "A ROW KEYED ON (store_id, name)", AND THE DIFFERENCE IS THE WHOLE
     * REASON NO DATA MIGRATION IS NEEDED.** Keying on the pair alone is ambiguous while duplicates
     * exist -- `first()` would pick the LOWEST id, i.e. the one row no reader answers with, so a
     * merchant's save would still be invisible on a store that already holds two. Resolving the
     * row the readers resolve makes the merchant's own save authoritative immediately, on a store
     * with duplicates and on one without, and leaves every existing row untouched. A store that has
     * never been saved by two people gets exactly one row per name from here on.
     *
     * **PRE-EXISTING DUPLICATES ARE LEFT IN PLACE, DELIBERATELY.** Deleting or merging them is a
     * destructive operation on live data and is the owner's, not this handler's; it is recorded as
     * an owner/production action in `GAP-1112` with the exact statement a human would run. They are
     * inert: nothing reads a lower-id row, and nothing writes one either once this is in.
     *
     * **IT MOVES NO MONEY BY ITSELF.** No stored value changes, no amount changes, and no setting
     * changes what it MEANS. What changes is which row a merchant's own save lands on -- and only
     * when a merchant saves. On a store already holding conflicting rows the first save after this
     * lands on the row the gates read, which is what the screen has been claiming all along.
     * `shiping_deduct` decides a refund ceiling since the owner's `J1`, so that is stated rather
     * than implied: honouring the merchant's own save is the point of the control, and no completed
     * settlement is revisited (`J371` / `J332`).
     *
     * **`user_id` NOW RECORDS WHO SAVED THE STORE'S SETTING, not whose setting it is.** The column's
     * only reader is {@see \App\Services\UserDeletionSafety::CASCADE_DEPENDENCIES}, which counts it
     * as a cascade foreign key and REFUSES to hard-delete a user who is named on one -- so the row
     * cannot be destroyed behind the store's back either way. Writing the current saver keeps that
     * guard pointing at somebody who exists.
     *
     * **A PRINCIPAL WITH NO RESOLVABLE STORE IS REFUSED RATHER THAN DEFAULTED**, which is the rule
     * {@see \App\Http\Controllers\ReturnPolicySettingController::update()} -- the sibling writer in
     * this same panel -- already states: `store_id` is nullable here, `RefundPolicy` refuses an
     * empty store outright, and all three Eloquent reads compile `where('store_id', null)` to
     * `store_id IS NULL`. So a null-store row was a silent no-op for its own author and one
     * merchant's switches displayed to every principal for whom no store resolves. Measured: a
     * type-`admin` user with no store at all passes `StoreSettingsAccess::permits()` and reaches
     * here.
     *
     * **ONE RESIDUAL, FOUND BY THE REVIEW PASS ON THIS CHANGE AND NOT CLOSED HERE: TWO SIMULTANEOUS
     * FIRST SAVES OF ONE STORE CAN STILL CREATE TWO ROWS.** The lookup and the write are not atomic
     * and `order_refund_settings` carries no unique key on `(store_id, name)` -- measured against the
     * repository's own migration, which declares an index on `store_id` alone. So if two staff save
     * the tab at the same moment on a store that holds NO row for a name, both lookups miss and both
     * `create()`. It is strictly narrower than what this change removed -- before, two staff ALWAYS
     * produced two rows; now only a race does -- and it degrades to exactly the pre-fix state rather
     * than to anything new: two rows, the highest id wins, and every reader still agrees with every
     * other. Closing it needs a unique key on `(store_id, name)`, which is a persistent migration
     * against live data that already holds duplicates, so it is the OWNER's and is recorded in
     * `GAP-1112` beside the reconciliation statement rather than taken here. No Feature test in this
     * repository can show it: SQLite is single-writer (CLAUDE.md §1).
     *
     * **WHAT THE SAME PASS MEASURED AND DELIBERATELY DID NOT CHANGE**, so a later reader does not
     * read silence as absence: the platform operator's `getCurrentStore()` answers **1** -- the
     * helper's own *"Default store for super admin"* -- so an operator saving this tab writes store
     * 1's settings, which is pre-existing and true of every sibling settings writer; `$request->all()`
     * still makes a row out of ANY posted name (a key named `store_id` becomes a setting called
     * `store_id`, which is junk and not a predicate -- the column is still written from `$storeId`);
     * and an ARRAY posted as a value answers HTTP 500 having written the names before it in the loop,
     * because there is no validator and no transaction. All three are reachable only by a holder of
     * `Manage Setting` for their own store, none moves money, and all three are exactly as they were.
     *
     * Driven in both directions by `tests/Feature/Commerce/RefundSettingIsPerStoreTest.php`.
     */
    public function updateStatus(Request $request)
    {
        // P1-SEC-27 (third review). The refund-policy tab of the Settings screen, which settingForm() refuses to a user without
        // `Manage Setting`; the route (`refund.settings`) wrote one row per posted name for any logged-in user of the store.
        if (! \App\Services\StoreSettingsAccess::permits(Auth::user())) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
        session()->put(['setting_tab' => 'refund_setting']);
        $post = $request->all();
        unset($post['_token']);
        $usr = Auth::user();
        if ($usr) {
            /* Resolved ONCE, from the principal. Three separate calls read the same answer, and a
               predicate built from request input would not be a tenant check at all (CLAUDE.md). */
            $storeId = getCurrentStore();

            if (empty($storeId)) {
                /* See the method docblock: a row with a null `store_id` is read by no gate and by
                   every store whose own resolution is null. Refused, not defaulted. */
                return redirect()->back()->with('error', __('Permission denied.'));
            }

            foreach ($post as $key => $value) {
                /* THE ROW EVERY READER ANSWERS WITH: `(store_id, name)` at the HIGHEST id.
                   `orderByDesc('id')->first()` is the same row as the readers' `orderBy('id')
                   ->pluck(...)->last()`, asked for directly instead of loading the set. */
                $order_refunds = OrderRefundSetting::where('store_id', $storeId)
                    ->where('name', $key)
                    ->orderByDesc('id')
                    ->first();

                if ($order_refunds) {
                    $order_refunds->is_active = $value;
                    $order_refunds->user_id = $usr->id;
                    $order_refunds->store_id = $storeId;
                    $order_refunds->save();
                    $status = true;
                } else {
                    /* `create()`, not the `updateOrCreate()` this replaces: that call put all four
                       attributes in the MATCH array, `is_active` included, so it was a
                       `firstOrCreate` over a tuple no row can match -- the branch above has just
                       established that this store has no row for this name. */
                    $status = OrderRefundSetting::create([
                        'name' => $key,
                        'user_id' => $usr->id,
                        'is_active' => $value,
                        'store_id' => $storeId,
                    ]);
                }
            }
            if (isset($status)) {
                return redirect()->back()->with('success', __('Refund Setting successfully updated!'));
            } else {
                return redirect()->back()->with('error', __('Something is wrong'));
            }
        } else {
            return redirect()->back()->with('error', __('Permission Denied.'));
        }

    }

    public function updateRefundStatus(Request $request)
    {
        if (!$this->canManageRefunds()) {
            return $this->refundDenied('Permission denied.', 403);
        }

        $order = $this->findRefundInCurrentStore($request->refund_id);

        if (!$order) {
            return $this->refundDenied('Refund request not found.', 404);
        }

        // STATE GUARD. Previously this wrote 'Accept' over whatever was there,
        // so a 'Refunded' request could be moved back to 'Accept' and a
        // 'Cancel'led one revived. See illegalTransition().
        if ($illegal = $this->illegalTransition($order, self::STATE_ACCEPT)) {
            return $this->refundDenied($illegal['message'], $illegal['status']);
        }

        /* `GAP-1004`: refuse at the EARLIEST door, so a refund an exchange has already paid for in
           goods is never approved rather than being approved and then blocked at the payout. See
           {@see exchangeAlreadyPaidForALine()}, whose note records that this call used to hand the
           refund row to a parameter read as an ORDER -- the guard asked about
           `original_order_id = $refund->id` and was inert. `$order` is an `OrderRefund` here, as
           its `findRefundInCurrentStore()` says; the name is the vendored one and is left alone. */
        if ($exchanged = $this->exchangeAlreadyPaidForALine($order)) {
            return $this->refundDenied($exchanged['message'], $exchanged['status']);
        }

        // Read BEFORE the write: `update()` syncs the model's original, so a read after it
        // answers with the new value. See recordRefundAction().
        $cameFrom = (string) $order->refund_status;

        /* The order this request is about is locked as well, and the exchange question is asked again
           while it is: an exchange of the same line locks that row before it is recorded. */
        $itsOrder = $this->findOrderInCurrentStore($order->order_id);

        $accepted = \App\Support\Database\RetriedTransaction::run(fn (): bool => ($itsOrder
                ? $this->nothingHasMoved($itsOrder, $order)
                : $this->requestHasNotMoved($order))
            && $this->exchangeAlreadyPaidForALine($order) === null
            && $order->update(['refund_status' => self::STATE_ACCEPT]), $order, ...array_filter([$itsOrder]));

        if (! $accepted) {
            return $this->refundJustMoved();
        }

        // P4-F087: who agreed to the return.
        $this->recordRefundAction('refund.accepted', $order, [], $cameFrom);

        return response()->json([
            'status' => $order->refund_status,
            'message' => 'Request accept successfully!'
        ]);
    }

    public function CancelRefundStatus(Request $request)
    {
        if (!$this->canManageRefunds()) {
            return $this->refundDenied('Permission denied.', 403);
        }

        $order_refund = $this->findRefundInCurrentStore($request->refund_id);

        if (!$order_refund) {
            return $this->refundDenied('Refund request not found.', 404);
        }

        // Scoped independently: this method WRITES final_price, product_price and
        // product_json back onto the order, so the order's own tenancy is checked
        // rather than inferred from the refund row.
        $order = $this->findOrderInCurrentStore($order_refund->order_id);

        if (!$order) {
            return $this->refundDenied('Order not found.', 404);
        }

        // STATE GUARD, and here it is a MONEY guard, not hygiene. The loop below
        // adds the refunded quantities back onto the order and then recomputes
        // product_price and final_price from the result. With no state check a
        // replayed POST ran it a second time, so qty, product_price and
        // final_price grew on every replay, without bound. The guard makes
        // 'Cancel' reachable once, from 'Processing' or 'Accept' only.
        if ($illegal = $this->illegalTransition($order_refund, self::STATE_CANCEL)) {
            return $this->refundDenied($illegal['message'], $illegal['status']);
        }

        /*
         * `GAP-1004`, THE THIRD DOOR — AND IT WAS THE ONE LEFT OPEN WHILE THE OTHER TWO WERE BEING
         * ARGUED ABOUT.
         * ═════════════════════════════════════════════════════════════════════════════════════════
         *
         * The guard was added at the approval door and at the payout door, and
         * `exchangeAlreadyPaidForALine` (named without its parens, per CLAUDE.md, because several
         * censuses here are text searches that cannot tell prose from a call site) had exactly two
         * of them. This door has no payout, so it read as the harmless one. It is not: **it writes the order's `product_json`, `product_price` and `final_price`
         * UPWARDS** — it gives the refunded quantities back to the lines and rebuilds the totals
         * from them — and it does that with the exchange row untouched.
         *
         * THE SEQUENCE, EVERY STEP A MERCHANT CLICK, ONE TENANT, ONE ORDER. Shopper requests a
         * refund of a line, so it sits in `Processing` — which `aRefundIsAwaitingSettlement()` does
         * not see (`Accept` only) and `creditAlreadyCommitted()` does not count (settled/approved
         * only), so the exchange is recorded against that same line at full credit, the replacement
         * stock is decremented, and the row is born `refund_rail_unavailable`. The merchant then
         * approves the refund — which **succeeded**, because the guard here used to be handed the
         * refund row where it reads an order id and was inert. Clicking Refund is correctly refused
         * by the payout door. The refund is now in `Accept`, which blocks every further exchange,
         * **so Cancel is the only door still answering** — and it bills the customer in full for
         * goods they returned while the exchange row says they were credited for them. Worse, the
         * state it leaves is `Cancel`, which is not in `RESTOCKABLE_STATES`, so `RefundStock()`
         * refuses and the returned units are never credited to inventory although the replacement
         * units have left the building.
         *
         * **THE REMEDY IS THE SAME REFUSAL, FOR THE SAME REASON: it changes nothing in the world.**
         * No figure moves, no stock moves, and the merchant is told which item and why. The
         * alternative — widening `aRefundIsAwaitingSettlement()` to include `Processing` so the
         * exchange is refused at the front — would block an exchange whenever ANY refund request
         * exists against the order, which is a far larger behaviour change on a shipped surface and
         * is not this lane's to make.
         *
         * WHAT IT COSTS, SAID PLAINLY, AND IT IS WIDER THAN THE SEQUENCE ABOVE — `GAP-1232`.
         * **A refund request against an exchanged line can now reach no terminal state at all.**
         * `LEGAL_TRANSITIONS` gives `Processing` exactly two exits, `Accept` and `Cancel`, and after
         * this change both refuse; `Accept` then has `Refunded` and `Cancel`, and both refuse too.
         * So the request **freezes** — and the `Processing` case is reachable by ordinary clicks
         * rather than only by the window in which the approval guard was inert, because nothing
         * stops a merchant recording an exchange while a request sits in `Processing`:
         * `aRefundIsAwaitingSettlement()` looks only at `Accept` and `creditAlreadyCommitted()`
         * counts only settled and approved rows.
         *
         * **That is the safe direction and it is still a cost. Frozen is the only state in which no
         * wrong figure is written**, and the merchant is left a request they cannot clear — the
         * same shape as `GAP-407`'s unclearable follow-up row. It is recorded as `GAP-1232` with its
         * remedy named (a terminal *"settled by exchange"* state, which is a new state plus merchant
         * UI and so not this lane's) rather than left for somebody to discover. **Allowing the
         * cancellation instead is not the cheaper answer: that is the measured corruption above.**
         * `test_a_processing_request_against_an_exchanged_line_can_reach_no_terminal_state` drives
         * the freeze, so the cost is asserted rather than described.
         *
         * AFTER `illegalTransition()`, deliberately, matching the order at the approval door: a
         * refund in a terminal state keeps hearing *"already Refunded/Cancel"* rather than being
         * told about an exchange it can no longer do anything about. And it inherits this guard's
         * documented coarseness — it refuses the WHOLE refund when ANY of its lines is exchanged,
         * because this door restores all of them in one transaction and there is no per-line
         * restoration to withhold.
         */
        if ($exchanged = $this->exchangeAlreadyPaidForALine($order_refund)) {
            return $this->refundDenied($exchanged['message'], $exchanged['status']);
        }

        $productJson = json_decode($order->product_json, true);
        $productRefunds = json_decode($order_refund->product_refund_id, true);

        if (!is_array($productJson) || !is_array($productRefunds)) {
            // Both are free-text columns, so either can be unparseable. The old
            // code walked the result of json_decode() unconditionally, which
            // made a foreach over null the failure mode.
            return $this->refundDenied('This refund request has no restorable product data.', 422);
        }

        // WHICH LINE EACH RECORDED ENTRY GOES BACK ONTO (P1-ORD-14). The record lists the TICKED lines only, so it is NOT parallel to
        // the order's lines: reading `$productRefunds[$key]` with `$key` the line's position gave the first entry to the first line
        // whatever product it named (order A qty 3 + B qty 2, one unit of B returned, request rejected -> A grew, B did not come back).
        // Entries are matched to lines by PRODUCT ID; where a product sits on several lines (variants) the line that actually lost
        // units takes it (`refunded_qty`, kept by the storefront request); and what is given back is bounded by what the line lost.
        $plan = $this->restorationPlan($productJson, $productRefunds);

        if ($plan === null) {
            \Log::warning('Refund cancellation refused: the record does not match the order', ['refund_id' => $order_refund->id, 'order_id' => $order->id]);

            return $this->refundDenied('This refund request does not match the order\'s lines, so nothing was restored.', 422);
        }

        // ATOMIC with the status write. Previously the order's totals were saved
        // and the refund status was updated as two separate statements: a
        // failure between them left the order's quantities and final_price
        // already restored while the refund still read 'Processing' or
        // 'Accept' -- so the next POST restored them a second time. Making the
        // pair atomic is what lets the state guard above actually hold.
        // Read BEFORE the write, for the same reason as at the accept door.
        $cameFrom = (string) $order_refund->refund_status;

        try {
            $cancelled = \App\Support\Database\RetriedTransaction::run(function () use ($order, $order_refund, $productJson, $plan, $request): bool {
                if (! $this->nothingHasMoved($order, $order_refund)
                    || $this->exchangeAlreadyPaidForALine($order_refund) !== null
                ) {
                    return false;
                }

                $total_product_price = 0.0;

                foreach ($productJson as $key => &$product) {
                    $quantitie = $plan[$key] ?? 0;
                    $old_qty = $product['qty'];

                    $product['qty'] = $product['qty'] + $quantitie;

                    // the value this line lost when it was refunded, given back in proportion to the units that come back (new data only)
                    $lostValue = null;

                    if ($quantitie > 0 && isset($product['refunded_qty'])) {
                        $lostQty = (int) $product['refunded_qty'];
                        $lostValue = isset($product['refunded_value']) && $lostQty > 0 ? (float) $product['refunded_value'] * $quantitie / $lostQty : null;
                        $product['refunded_qty'] = max(0, $lostQty - $quantitie);

                        if ($lostValue !== null) {
                            $product['refunded_value'] = max(0.0, (float) $product['refunded_value'] - $lostValue);
                        }
                    }

                    if ($old_qty != 0) {
                        $product['final_price'] = ($product['final_price'] * $product['qty']) / $old_qty;
                    } elseif ($lostValue !== null) {
                        // A line refunded down to nothing has no price left to scale. The value it lost was recorded when it lost it, so the
                        // restored price no longer depends on a figure posted with this request (the cancel button sends the SHOPPER's
                        // display subtotal).
                        $product['final_price'] = $lostValue;
                    } else {
                        $product['final_price'] = $request->subtotal;
                    }

                    $total_product_price = $total_product_price + $product['final_price'];
                }
                unset($product);

                $grand_total_price = ($total_product_price + $order->delivery_price + $order->tax_price) - $order->coupon_price;
                $order->final_price = $grand_total_price;
                $order->product_price = $total_product_price;
                /*
                 * `P01-C1` limb 1 -- THIS WRITER NOW DERIVES ITS TOTAL THROUGH THE ONE SEAM.
                 * =====================================================================================
                 *
                 * WARN-ONLY, AND THAT IS AN OWNER BOUNDARY RATHER THAN A SHORTCUT. Promoting this to
                 * `assertConsistent()` would REFUSE a refund cancellation whose numbers disagree, which
                 * is a material change to what the platform charges; the cutover is `P1-ORD-02`
                 * criterion 1 and belongs to the owner. Nothing here changes a figure: the four
                 * arguments are the values the two lines above already computed and are about to
                 * persist, and the call's only effect is a log line when they do not add up.
                 *
                 * THE ORDINARY PATH IS SILENT BY IDENTITY -- `$grand_total_price` IS the sum of these
                 * four, so the call reports nothing on a correct cancellation, which
                 * `RefundRecomputationRepresentationTest` already measured for the sibling door
                 * (*"the instrument a reviewer would reach for ... answers CLEAN"*). WHAT IT DOES CATCH
                 * is the one thing that identity cannot guarantee: that the float the writer persists
                 * is REPRESENTABLE as money at all. Measured 2026-12-16 on this door: a 10.00 line with
                 * 0.10 of carriage and 0.20 of tax persists 10.299999999999999 into the cash column,
                 * which the reconciler refuses as `claimed_total_not_representable` rather than
                 * rounding it away. `OrderTotalReconciler`'s own docblock is why: *"Anything that does
                 * not fit is REJECTED rather than approximated."*
                 *
                 * THE SITE IS A LITERAL AND NOT `__METHOD__`, which the three pre-existing covered
                 * writers use. MEASURED on PHP 8.3.6: inside a closure `__METHOD__` is the string
                 * `{closure}`, not `Class::method` -- and this write is inside the
                 * transaction's closure above, so `__METHOD__` would log a `site` that
                 * names nothing. `self::class . '::<method>'` is the same shape the other sites log
                 * and cannot go stale the way a line number does.
                 */
                (new \App\Services\OrderTotalReconciler())->warnIfInconsistent(
                    [
                        'product_price' => $total_product_price,
                        'tax_price' => $order->tax_price,
                        'delivery_price' => $order->delivery_price,
                        'coupon_price' => $order->coupon_price,
                    ],
                    $order->final_price,
                    self::class . '::CancelRefundStatus'
                );
                $order->product_json = json_encode($productJson);
                $order->save();

                $order_refund->update(['refund_status' => self::STATE_CANCEL]);

                return true;
            }, $order, $order_refund);
        } catch (\Throwable $e) {
            \Log::error('Refund cancellation rolled back', [
                'refund_id' => $order_refund->id,
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);

            return $this->refundDenied('The refund could not be cancelled. Nothing was changed.', 500);
        }

        if (! $cancelled) {
            return $this->refundJustMoved();
        }

        // P4-F087: who rejected the return -- and this door rewrites the order's totals, so the
        // figures it left behind are recorded with the actor rather than only the status.
        $this->recordRefundAction('refund.rejected', $order_refund, [
            'order_final_price' => $order->final_price,
            'order_product_price' => $order->product_price,
        ], $cameFrom);

        return response()->json([
            'status' => $order_refund->refund_status,
            'message' => 'Request cancel successfully!'
        ]);
    }

    /**
     * Which order line each recorded refund entry is given back to, and how many units: line index => units; null when the record cannot be
     * applied to this order without guessing or inflating it.
     *
     * An entry is {product_refund_id, return_price, quantity}. It goes to the first line (in order) of that product that has not been
     * given an entry yet and that LOST at least that many units -- `refunded_qty`, written by the storefront request. A line that predates
     * the counter (no such key) takes it unbounded, as before (recorded residual: nothing says how many units it lost). An entry for a
     * product that is on no line, an entry larger than every candidate line lost, or a quantity that is not a positive whole number makes the
     * whole plan unusable: a half-applied cancellation would leave the order and the request disagreeing.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @param  array<int, mixed>  $entries
     * @return array<int, int>|null
     */
    private function restorationPlan(array $lines, array $entries): ?array
    {
        $plan = [];

        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                return null;
            }

            $productId = $entry['product_refund_id'] ?? null;
            $units = $entry['quantity'] ?? ($entry['qty'] ?? null);

            if ($productId === null || ! is_scalar($productId) || ! is_numeric($units) || (float) $units != (int) $units || (int) $units <= 0) {
                return null;
            }

            $units = (int) $units;
            $placed = false;

            // IS THERE A COUNTER FOR THIS PRODUCT AT ALL? (P1-ORD-14, second pass.) The legacy limb below is
            // deliberately unbounded, for records that predate the counter -- but `refunded_qty` is written
            // PER LINE by the refund, so a product on two lines where only one has ever been refunded has one
            // counted line and one legacy line. That is the normal state of any order whose variants were
            // partly returned, and it let an entry larger than the counted line's counter skip the bound and
            // land on the legacy sibling instead of being refused: the product HAD a counter and the bound was
            // still escaped (measured; the order grew from 3 units to 52).
            //
            // So the legacy limb is allowed only when NO line of this product carries a counter. Where one
            // does, that counter is authoritative and an entry exceeding every counted line is refused.
            $hasCounter = false;

            foreach ($lines as $line) {
                if (is_array($line) && (string) ($line['product_id'] ?? '') === (string) $productId && array_key_exists('refunded_qty', $line)) {
                    $hasCounter = true;

                    break;
                }
            }

            // a line that KEEPS the counter and lost at least this many units is the right one; only then a line that predates it
            foreach ($hasCounter ? [true] : [true, false] as $counted) {
                foreach ($lines as $key => $line) {
                    if (isset($plan[$key]) || ! is_array($line) || (string) ($line['product_id'] ?? '') !== (string) $productId
                        || array_key_exists('refunded_qty', $line) !== $counted) {
                        continue;
                    }

                    if ($counted && $units > (int) $line['refunded_qty']) {
                        continue;
                    }

                    $plan[$key] = $units;
                    $placed = true;

                    break 2;
                }
            }

            if (! $placed) {
                return null;
            }
        }

        return $plan;
    }

    /**
     * Product id => the units its order lines have lost to refunds (`refunded_qty`), or null ONLY when no line
     * of that product carries the counter. A product on no line is absent from the map.
     *
     * P1-ORD-14, second pass. This used to return null as soon as ANY line of a product predated the counter,
     * and `RefundStock` skips its clamp on null -- so one legacy sibling made the counter unreadable and an
     * oversized record restocked unbounded. `refunded_qty` is written PER LINE by the refund, so a product on
     * two lines where only one has ever been refunded hits that every time: the normal state of an order whose
     * variants were partly returned. Measured: a record claiming 500 units restocked 500 against a counter of 1.
     *
     * A counter that EXISTS is now authoritative -- the sum over the counted lines bounds the product, and the
     * legacy lines contribute nothing rather than erasing the bound.
     *
     * TWO SENTENCES STOOD HERE AND GAP-140 MADE BOTH FALSE; they are corrected rather than left to
     * mislead. (1) "Only a product whose lines are ALL legacy is unknown" -- no longer true: a
     * product with a MARKED line is bounded at 0 even when every line is legacy, which is the whole
     * of the GAP-140 read half below. (2) "Same rule as `restorationPlan()`, so the cancel path and
     * the restock path agree" -- no longer true either: `restorationPlan()` reads neither marker.
     * That is deliberate and not an oversight to fix here, because the cancel path restores `qty`
     * (the units still on the line) while this path credits the units a refund took OFF it, so the
     * two ask different questions; making them agree is a separate decision. The residual criterion
     * 5 permits is unchanged ("they may be wrong; they must not be able to inflate").
     *
     * GAP-140 / P4-F083 -- A LINE WHOSE GOODS ARE ALREADY BACK ON THE SHELF LENDS THIS PRODUCT NOTHING.
     *
     * This is the whole of the refund door's entry into the cross-door stock protocol, and it is deliberately
     * made HERE rather than as a second guard in the restock loop: the allowance is already the one place that
     * decides how many units a record may honestly give back, and the two markers are evidence about exactly
     * that. Before this, `OrderRefundController` referenced neither of them -- measured at HEAD: zero
     * occurrences of `LINE_STOCK_RESTORED`, `lineStockAlreadyRestored` or `LINE_STOCK_CARRIED` in this file --
     * although the constant's own docblock (app/Models/Order.php) asserts "a refund or return reads it as
     * evidence". A merchant marking a delivered line returned (+3) and then restocking the shopper's refund of
     * that same line credited the three units TWICE: 16 where 13 was due, measured through the real doors by
     * `RefundStockCrossDoorTest`.
     *
     *   LINE_STOCK_RESTORED  these goods have already been credited, by this line's return, by a whole-order
     *                        return approval, by any of the six cancel doors, or by an earlier refund restock.
     *   LINE_STOCK_CARRIED   these goods never left and never will: the line was reissued by
     *                        `OrderReplacement::cancelAndReplace()`, whose cancel-and-reissue pair must net -N.
     *                        Crediting it invents stock. Read here for the same reason the cancel loop reads it.
     *
     * A MARKED LINE IS EVIDENCE, SO IT ALSO MAKES THE PRODUCT **BOUNDED** rather than leaving it unknown. That
     * closes the null-permissive hole for exactly the shape this gap is about: a marked line carrying no
     * `refunded_qty` would otherwise leave the product unknown, the clamp would be skipped, and the recorded
     * quantity would restock unbounded onto goods that are already in.
     *
     * THE RESIDUAL, STATED RATHER THAN HIDDEN, because it is the one case the stored line cannot answer. The
     * other doors credit `qty` -- the units still ON the line -- while this door credits the units the refund
     * took OFF it, so the two are normally disjoint. They overlap only when a return door credited the line
     * BEFORE the refund request reclassified some of those units into `refunded_qty`, and the stored line
     * cannot distinguish that from a return door crediting the remainder AFTER a partial refund: both end as
     * `{qty: 1, refunded_qty: 2, stock_restored: 1}`. This reads a marked line as fully accounted for, which
     * is the conservative direction -- it can leave refunded units uncredited (visible, and recoverable by
     * hand) rather than inventing stock that was never on the shelf (an oversell).
     *
     * "THE STORED LINE CANNOT ANSWER IT" IS TRUE; "NOTHING RECORDS THE ORDERING" WAS NOT, AND AN
     * EARLIER DRAFT SAID SO. The ORDER ROW differs between the two sequences: `product_return()`
     * sums the flagged line's `final_price` AT THE TIME IT RUNS and writes `orders.return_price`,
     * while a refund request reduces the line's `final_price` and writes no order totals -- so on a
     * single-line order the two orderings leave different `return_price` values and are
     * distinguishable. The residual stands anyway, for a better reason: that column is **not a
     * reliable trace**. `order_return_request` overwrites it unconditionally on BOTH approve and
     * reject, `RefundAmonut` recomputes `final_price` from the lines on settlement, and it
     * aggregates across lines with any coupon folded in -- so it is ambiguous for any multi-line
     * order and deciding a stock credit from it is exactly the inference this project forbids.
     * `StockMovement::movedOutFor()` would answer it exactly, but its migration is
     * development-and-test-only, so production reads UNKNOWN. Resolving it properly means recording
     * the ordering where it is known, in the storefront request writer.
     *
     * @return array<string, int|null>
     */
    private function unitsLostByProduct(Order $order): array
    {
        $lines = json_decode((string) $order->product_json, true);
        $counted = [];
        $seen = [];

        foreach (is_array($lines) ? $lines : [] as $line) {
            if (! is_array($line) || ! isset($line['product_id'])) {
                continue;
            }

            $key = (string) $line['product_id'];
            $seen[$key] = true;

            if (Order::lineStockAlreadyRestored($line) || Order::lineStockCarriedFromOriginal($line)) {
                // Known, and nothing: whatever this line lost is already accounted for elsewhere.
                $counted[$key] = $counted[$key] ?? 0;

                continue;
            }

            if (array_key_exists('refunded_qty', $line)) {
                $counted[$key] = ($counted[$key] ?? 0) + max(0, (int) $line['refunded_qty']);
            }
        }

        $lost = [];

        foreach (array_keys($seen) as $key) {
            // a counted line anywhere on the product makes the sum of the counters the bound; no counted line at
            // all leaves it unknown
            $lost[$key] = array_key_exists($key, $counted) ? $counted[$key] : null;
        }

        return $lost;
    }

    /**
     * Marker note_type written when a refund's stock has been given back.
     *
     * WHY A NOTE IS THE MARKER, and what the real fix is.
     *
     * Replaying this endpoint added stock again, every time: there was nothing
     * recording that a restock had happened. `order_refunds` has no column for
     * it -- see
     * database/migrations/2024_02_07_071800_create_order_refunds_table.php,
     * which has id, order_id, refund_status, refund_reason,
     * custom_refund_reason, attachments, product_refund_id,
     * product_refund_price, refund_amount, store_id, timestamps -- and adding
     * one means a migration, which belongs to another agent in this phase. So
     * the marker is an `order_notes` row, which is durable, uses only columns
     * that exist and are in OrderNote::$fillable, and has the side benefit of
     * being visible to the merchant on the order.
     *
     * The state can't carry the marker instead: RESTOCKABLE_STATES is
     * ['Accept', 'Refunded'] and 'Accept' must stay reachable by RefundAmonut(),
     * so moving the status on restock would break the payout step.
     *
     * LIMITATION, stated rather than implied: a merchant who deletes that note
     * row could restock a second time. The durable fix is a dedicated column and
     * is recorded as a cross-agent dependency. This closes the replay; it does
     * not make the record tamper-proof.
     */
    public const STOCK_RESTORED_NOTE_TYPE = 'refund_stock_restored';

    public function RefundStock(Request $request)
    {
        if (!$this->canManageRefunds()) {
            return $this->refundDenied('Permission denied.', 403);
        }

        $order_refund = $this->findRefundInCurrentStore($request->refundId);

        if (!$order_refund) {
            return $this->refundDenied('Refund request not found.', 404);
        }

        // STATE GUARD. Stock may only come back once the return is agreed. With
        // no check at all this ran against a 'Processing' request -- i.e. before
        // the merchant had accepted anything -- and against a 'Cancel'led one,
        // whose quantities CancelRefundStatus() has already put back onto the
        // order, so the goods were counted twice.
        if (!in_array((string) $order_refund->refund_status, self::RESTOCKABLE_STATES, true)) {
            return $this->refundDenied(
                'Stock can only be restored for a refund that has been accepted.',
                422
            );
        }

        $storeId = getCurrentStore();

        /*
         * THE STORE'S OWN REFUND POLICY, ENFORCED HERE AND NOT ONLY IN BLADE. GAP-140 / P4-F086.
         *
         * `resources/views/order/refund_details.blade.php:224` renders the "Manage Stock" button
         * only when this store's refund setting is on, and that was the WHOLE of the control:
         * measured at HEAD, no mutator anywhere consulted the setting, so this endpoint credited
         * the goods back for a merchant who had switched restocking off. The button was hidden and
         * the door was open.
         *
         * PLACED AFTER THE PERMISSION, *BOTH* TENANT LOOKUPS AND THE STATE GUARD. A policy refusal
         * in front of an ownership lookup would answer differently for an id that exists in another
         * store than for one that exists nowhere, which is the existence oracle the uniform 404
         * exists to close.
         *
         * "BOTH" IS A CORRECTION THIS DOCBLOCK EARNED BY BEING WRONG. Its first form said "the
         * tenant lookup", singular, and the gate sat between the two: `findRefundInCurrentStore()`
         * above and the `Order::where('store_id', $storeId)` below. So a refund row inside the
         * caller's tenant whose ORDER belongs to another store answered 403 where every other
         * ownership failure answers 404 -- and, worse, the policy then refused before the ORDER and
         * PRODUCT store predicates ran at all, which made the two cases
         * `RefundStockCrossDoorTest::test_negative_ownership_another_stores_refund_cannot_credit_this_stores_stock`
         * exists for pass for the wrong reason: "no stock moved" holds when a policy refusal came
         * first. That test found it; the reasoning above was right and its placement did not match it.
         *
         * 403 rather than 422: this is "your store does not permit this action", and the screen's
         * `refundAjaxRefusal()` trusts the body of a 403 (as of the four statuses this controller
         * authors), so the merchant reads the reason rather than "Something went wrong".
         *
         * WHAT THIS CHANGES FOR A MERCHANT WHO HAD IT OFF -- stated rather than left to be found:
         * the restock action is now refused instead of silently succeeding. It is a STOCK movement
         * and never a money one; nothing about the refund's amount, the order's totals or the
         * refund's status is touched by this refusal, and the per-refund idempotency marker is NOT
         * written, so switching the setting on later leaves a legitimate credit still available.
         * The three other stock doors -- `Order::product_return()`, the whole-order return
         * approval and the six cancel doors -- are untouched, so a merchant with this toggle off
         * can still put returned goods back through them.
         *
         * AND IT CHANGES THE SAME THING FOR THE PLATFORM OPERATOR, which the paragraph above did
         * not say until a review asked. The gate is on the STORE, not the principal: it reads
         * `getCurrentStore()`, so an operator working in a store whose merchant has the toggle off
         * is refused too, and a support action they previously had is gone. That is held to be
         * correct -- it is the store's policy about the store's stock, and an operator quietly
         * crediting inventory a merchant has switched off would be the stranger behaviour -- but it
         * is a capability REMOVED from the operator, so it is written down rather than discovered.
         * The route back is the Refund tab, not a code change. Every test here that restocks drives
         * `makePlatformAdmin()` with the row present, so the operator's own path is exercised.
         */
        /*
         * The order is needed for TWO reasons, and it is resolved inside the
         * caller's tenant like everything else here.
         *
         *  1. Its `product_json` is where the variant id lives -- see
         *     resolveVariantIdsFromOrder() below.
         *  2. The idempotency marker is an order note, so it needs an order.
         */
        $order = Order::where('id', $order_refund->order_id)
            ->where('store_id', $storeId)
            ->first();

        if (!$order) {
            return $this->refundDenied('The order this refund belongs to was not found.', 404);
        }

        if (! \App\Services\RefundPolicy::allows(\App\Services\RefundPolicy::MANAGE_STOCK, $storeId)) {
            return $this->refundDenied(
                'This store does not restore stock from refund requests. Switch Manage Stock on in '
                . 'the refund settings first.',
                403
            );
        }

        $product_refund_id_array = json_decode($order_refund->product_refund_id, true);

        if (!is_array($product_refund_id_array)) {
            return $this->refundDenied('Refund request has no refundable products.', 422);
        }

        /*
         * IDEMPOTENCY, in two layers, because replaying this added stock again
         * EVERY time and that is an unbounded inventory inflation from one
         * authenticated POST held down.
         *
         *  - The LOCK stops two concurrent requests both passing the
         *    already-restored check. Without it the check is a classic
         *    check-then-act.
         *  - The NOTE (written inside the transaction below) stops a sequential
         *    replay, durably. See STOCK_RESTORED_NOTE_TYPE.
         */
        $lock = \Illuminate\Support\Facades\Cache::lock(
            'refund_restock_' . $order_refund->id,
            10
        );

        if (!$lock->get()) {
            return $this->refundDenied('This refund request is already being restocked.', 409);
        }

        try {
            if ($this->stockAlreadyRestored($order_refund, $order)) {
                return $this->refundDenied(
                    'Stock for this refund request has already been restored.',
                    422
                );
            }

            $variantIds = $this->resolveVariantIdsFromOrder($order);

            // P1-ORD-14: the units each product's order lines lost -- the most that can honestly come back (null = unknown, a legacy line)
            $lostLeft = $this->unitsLostByProduct($order);

            $restored = 0;
            // GAP-140: the products this call really did credit units for, so the marker below is
            // stamped only where a credit happened. See markRefundedLinesRestored().
            $creditedProducts = [];
            /* RET-002: how many lines a RECORDED CONDITION kept off the shelf. Counted separately
               from every other skip because it is the one reason that is meant to change — see the
               marker's own note below for why that distinction decides whether the refund stays
               retryable. */
            $withheldByCondition = 0;

            $applied = \App\Support\Database\RetriedTransaction::run(function () use (
                $product_refund_id_array,
                $order_refund,
                $order,
                $storeId,
                $variantIds,
                $lostLeft,
                &$restored,
                &$creditedProducts,
                &$withheldByCondition
            ): bool {
                // counted from the start on every attempt
                [$restored, $creditedProducts, $withheldByCondition] = [0, [], 0];

                if (! $this->nothingHasMoved($order, $order_refund)) {
                    return false;
                }

                // Asked again under the lock: another press may have waited longer than the claim above holds, and a
                // partial return leaves no mark on the line. From the table, because the model cache can be behind it.
                if (\DB::table('order_notes')->where('store_id', $storeId)->where('order_id', $order->id)
                    ->where('note_type', self::stockRestoredNoteType($order_refund->id))->exists()) {
                    return false;
                }

                foreach ($product_refund_id_array as $product_refund) {
                    $product_id = $product_refund['product_refund_id'] ?? null;
                    $quantity = $product_refund['quantity'] ?? null;

                    if ($product_id === null || $quantity === null) {
                        continue;
                    }

                    // A refund quantity is read out of a JSON blob, so it is
                    // neither typed nor validated. A negative value here would
                    // have SUBTRACTED stock through a restore endpoint, and a
                    // non-numeric one would have been coerced to 0 silently.
                    if (!is_numeric($quantity) || (int) $quantity <= 0) {
                        \Log::warning('Refund restock skipped a line with an unusable quantity', [
                            'refund_id' => $order_refund->id,
                            'product_id' => $product_id,
                        ]);

                        continue;
                    }

                    $quantity = (int) $quantity;

                    // A record is a claim; the order's lines say how many units were actually taken off them. Two entries for one product
                    // draw on the same allowance, so listing a unit twice does not restock it twice.
                    if (array_key_exists((string) $product_id, $lostLeft) && $lostLeft[(string) $product_id] !== null) {
                        $allowed = min($quantity, $lostLeft[(string) $product_id]);

                        if ($allowed < $quantity) {
                            \Log::warning('Refund restock clamped to the units the order lines lost', [
                                'refund_id' => $order_refund->id,
                                'product_id' => $product_id,
                                'recorded' => $quantity,
                                'allowed' => $allowed,
                            ]);
                        }

                        $lostLeft[(string) $product_id] -= $allowed;
                        $quantity = $allowed;

                        if ($quantity <= 0) {
                            continue;
                        }
                    }

                    // product_refund_id comes out of a JSON blob on the refund
                    // row, so it is attacker-influenced input, not a validated
                    // foreign key. Without the store predicate this loop wrote
                    // product_stock onto any product in any store. The null
                    // guard matters too: Product::find() returned null for a
                    // deleted product and the next line dereferenced it.
                    $product = Product::where('id', $product_id)
                        ->where('store_id', $storeId)
                        ->first();

                    if (!$product) {
                        continue;
                    }

                    if ($product->variant_product == 0) {
                        // ATOMIC. This was `$final_stock = $product->product_stock
                        // + $quantity; $product->product_stock = $final_stock;
                        // $product->save();` -- a read-modify-write, i.e. the same
                        // lost update ProductStockService was built to remove from
                        // the order paths: two concurrent restores both wrote
                        // `stock + qty` and the second overwrote the first, so
                        // returned goods vanished from inventory.
                        /* E13-C residual: recorded, so the refund's give-back nets against
                           the placement instead of being invisible to `movedOutFor()`. */
                        if ($this->returnedGoodsAreNotSellable($order_refund, $storeId, $product->id, 0)) {
                            $withheldByCondition++;

                            continue;
                        }

                        $this->stockService()->restoreProductStock($product->id, $quantity, [
                            'store_id' => $storeId,
                            'order_id' => $order->id ?? null,
                            'reason' => \App\Services\StockMovement::REASON_REFUND,
                        ]);
                        $restored++;
                        $creditedProducts[(string) $product->id] = true;

                        continue;
                    }

                    /*
                     * THE WRONG-ROW WRITE, now fixed.
                     *
                     * This was `ProductVariant::find($product->id)` -- a VARIANT
                     * looked up by PRODUCT id. Those are different key spaces, so
                     * it restored stock to whichever variant happened to share the
                     * product's id, or to none. A silent wrong-row inventory write.
                     *
                     * The previous phase reported it as uncorrectable because the
                     * refund payload records no variant id, which is true: the JSON
                     * written by AccountProfileController.php:971-981 carries only
                     * product_refund_id, return_price and quantity. But the variant
                     * id is not missing from the SYSTEM -- it is on the ORDER, in
                     * every writer's product_json line
                     * (OrderController.php:213, PaymentService.php:2321), which is
                     * the same place the refund feature already resolves its lines
                     * from: AccountProfileController.php:947 matches a refund line
                     * to an order line by product_id alone, and
                     * CancelRefundStatus() (:393-419) walks product_json the same
                     * way. So resolving the variant from the order by product_id is
                     * exactly as determinate as the refund feature already is --
                     * it adds no new assumption.
                     *
                     * Where it is NOT determinate -- two order lines for the same
                     * product with different variants -- resolveVariantIdsFromOrder()
                     * returns null rather than picking one, and the line is skipped
                     * with a log. Guessing there would be inventing data.
                     */
                    $variantId = $variantIds[(string) $product_id] ?? null;

                    if ($variantId === null) {
                        \Log::error('Refund restock could not resolve which variant was returned; line skipped', [
                            'refund_id' => $order_refund->id,
                            'order_id' => $order->id,
                            'product_id' => $product->id,
                            'note' => 'The order product_json carries no single variant_id for this '
                                . 'product (absent, zero, or several differing ones). Nothing is '
                                . 'guessed.',
                        ]);

                        continue;
                    }

                    // Tenant- and parent-checked, unlike find(): the row must be
                    // this product's variant and this store's.
                    $variantProduct = ProductVariant::where('id', $variantId)
                        ->where('product_id', $product->id)
                        ->where('store_id', $storeId)
                        ->first();

                    if (!$variantProduct) {
                        \Log::error('Refund restock resolved a variant id that is not this product\'s; line skipped', [
                            'refund_id' => $order_refund->id,
                            'product_id' => $product->id,
                            'variant_id' => $variantId,
                        ]);

                        continue;
                    }

                    if ($this->returnedGoodsAreNotSellable($order_refund, $storeId, $product->id, $variantProduct->id)) {
                        $withheldByCondition++;

                        continue;
                    }

                    $this->stockService()->restoreVariantStock($variantProduct->id, $quantity, [
                        'store_id' => $storeId,
                        'order_id' => $order->id ?? null,
                        'reason' => \App\Services\StockMovement::REASON_REFUND,
                    ]);
                    $restored++;
                    $creditedProducts[(string) $product->id] = true;
                }

                /*
                 * THE PROTOCOL MARKER, THE WRITE HALF. GAP-140 / P4-F083.
                 *
                 * Inside the same transaction as the credits it describes, exactly like
                 * `markCancelledLinesRestored()`: a marker that survived a rolled-back restore
                 * would block a legitimate return credit for ever.
                 */
                $this->markRefundedLinesRestored($order, $creditedProducts);

                /*
                 * THE MARKER, written LAST and inside the same transaction as the
                 * restores, so the two cannot disagree: either the stock came back
                 * and the refund is marked restored, or neither happened. Written
                 * even when every line was skipped, because a replay of a refund
                 * whose lines are all unresolvable must still not be retried into
                 * a partial double-restore later.
                 *
                 * RET-002 — ONE EXCEPTION, AND THE ONLY ONE: a call that credited NOTHING and was
                 * stopped ONLY by a recorded condition stays retryable.
                 *
                 * ══════════════════════════════════════════════════════════════════════════════
                 * FOUND BY A TEST, NOT BY READING. `ReturnConditionInspectionTest::
                 * test_a_block_then_a_re_inspection_credits_the_line_exactly_once_across_both_doors`
                 * went red: the fully-withheld call wrote this marker, `stockAlreadyRestored()`
                 * then read it, and the goods could NEVER be credited after the merchant
                 * re-inspected them and passed them. Stock the merchant physically holds,
                 * permanently invisible — the exact failure direction that test's docblock warns
                 * about one layer down, at the per-line marker.
                 *
                 * THE RULE ABOVE IS KEPT INTACT FOR EVERY OTHER SKIP. An unusable quantity, an
                 * unresolvable variant, a product that is not this store's, a clamp to zero — all
                 * still write the marker, because those are DATA problems that will read the same
                 * way on every retry, and the paragraph above is the previous author's reason for
                 * refusing a retry on them. A recorded condition is the opposite kind of fact: it
                 * exists precisely to be changed by a person looking at the goods again.
                 *
                 * AND IT CANNOT CAUSE A DOUBLE RESTORE, which is what the rule protects. The
                 * exception requires `$restored === 0` — nothing was credited, so a retry has
                 * nothing to duplicate. A retry after re-inspection credits that line for the
                 * FIRST time.
                 *
                 * THE MIXED CASE IS DELIBERATELY NOT COVERED, and the residual is real: when one
                 * line is credited and another withheld, the marker IS written and the withheld
                 * line cannot be credited after a re-inspection. Relaxing that would be unsafe,
                 * because `markRefundedLinesRestored()` stamps `LINE_STOCK_RESTORED` only on a line
                 * whose `qty` has reached 0 — a PARTIALLY refunded line is never stamped, so this
                 * marker is the only replay guard it has, and dropping it could credit that line
                 * twice. Pinned by
                 * `test_a_mixed_order_keeps_the_marker_so_a_withheld_line_cannot_be_credited_later`,
                 * which states the trade rather than leaving it to be discovered.
                 */
                if ($restored === 0 && $withheldByCondition > 0) {
                    return true;
                }

                \App\Models\OrderNote::create([
                    'order_id' => $order->id,
                    'customer_id' => $order->customer_id ?: null, // 0 on a guest's order, and no customer 0 exists
                    'status' => 'Stock Manage',
                    // The refund id goes in note_type so the replay check is an
                    // exact equality rather than a LIKE on prose. A prefix match
                    // on the message would confuse refund #5 with #50.
                    'note_type' => self::stockRestoredNoteType($order_refund->id),
                    'notes' => 'Stock restored for refund request #' . $order_refund->id
                        . ' (' . $restored . ' line(s)).',
                    'store_id' => $storeId,
                ]);

                return true;
            }, $order, $order_refund);
        } catch (\Throwable $e) {
            \Log::error('Refund restock rolled back; no stock was changed', [
                'refund_id' => $order_refund->id,
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);

            return $this->refundDenied('The stock could not be restored. Nothing was changed.', 500);
        } finally {
            $lock->release();
        }

        if (! $applied) {
            return $this->refundJustMoved();
        }

        // P4-F087: who put the goods back, and how many lines were credited -- the figure beside
        // the marker, for the same reason `MerchantCancelRestockTest` pins it there.
        // No `$previousStatus`: this door credits stock and leaves `refund_status` where it was,
        // so there is no transition to record. A null is that claim; repeating the current status
        // as the "old" one would be the false reading recordRefundAction() exists to avoid.
        $this->recordRefundAction('refund.stock_restored', $order_refund, [
            'lines_credited' => $restored,
            'product_ids_credited' => array_keys($creditedProducts),
        ]);

        return response()->json([
            'message' => 'Manage Stock updated successfully!'
        ]);
    }

    /**
     * Stamp `Order::LINE_STOCK_RESTORED` on the lines this restock has left with nothing outstanding.
     *
     * GAP-140 / P4-F083 -- THE WRITE HALF OF JOINING THE PROTOCOL, AND WHY IT IS NEEDED AT ALL.
     *
     * Reading the marker (see `unitsLostByProduct()`) closes the direction where another door ran
     * first. The other direction looks closed without a write, because every return and cancel door
     * credits `qty` -- the units still ON the line -- and a refund request has already taken the
     * refunded units OFF it. But `CancelRefundStatus()` puts them BACK onto `qty`, so a withdrawn
     * refund makes units this door has already credited creditable a second time by a later return.
     * The stamp is what stops that, and nothing else does: the per-refund note marker is keyed on
     * the refund id and is invisible to the other doors.
     *
     * THREE CONDITIONS, ALL REQUIRED, because an unconditional stamp is worse than no stamp -- it
     * is a false claim that goods came back, and every return, cancel and refund surface reads it
     * as evidence (`markCancelledLinesRestored()`'s docblock; `MerchantCancelRestockTest` pins the
     * figure beside the marker for exactly that reason):
     *
     *   1. the line's product is one this call really credited units for;
     *   2. the line has NOTHING LEFT OUT with the customer (`qty` 0), so the claim is true. A
     *      partially refunded line still holds returnable units and must stay unstamped --
     *      `RefundStockCrossDoorTest::test_the_refund_door_does_not_stamp_a_line_that_still_holds_units`;
     *   3. the line actually lost units to a refund (`refunded_qty` > 0), so a legacy `qty: 0` line
     *      that merely shares a product with the refund is not swept up.
     *
     * Inert on every path except the one it exists for: all three other doors already skip a line
     * whose `qty` is 0, so stamping such a line changes nothing until `CancelRefundStatus()` has
     * put the units back.
     *
     * THE LINES ARE RE-READ RAW, INSIDE THE TRANSACTION, AND NOT TAKEN FROM `$order`. That instance
     * was loaded before the stock writes, so re-encoding it would persist a snapshot and silently
     * discard anything another door committed to `product_json` in between -- a clobber this door
     * could not cause before, because it wrote nothing to `orders` at all. Raw because `Order` is
     * `Cachable` and an Eloquent read can serve the pre-write row; the WRITE then goes back through
     * the model for the opposite reason, so the cache is flushed.
     *
     * THE CALLER HOLDS THE ORDER'S ROW LOCK by now ({@see nothingHasMoved()} is the first thing its
     * transaction does), so nobody can change the lines between this read and the save. Without that
     * lock this read answered the transaction's own snapshot, and the save discarded whatever another
     * door had written to `product_json` meanwhile.
     *
     * @param  array<string, true>  $creditedProducts  product ids this call credited, as keys
     */
    private function markRefundedLinesRestored(Order $order, array $creditedProducts): void
    {
        if ($creditedProducts === []) {
            return;
        }

        $stored = \DB::table('orders')
            ->where('id', $order->id)
            ->where('store_id', $order->store_id)
            ->value('product_json');

        $lines = json_decode((string) $stored, true);

        if (! is_array($lines)) {
            return;
        }

        $keys = [];

        foreach ($lines as $key => $line) {
            // `is_scalar` as well as `isset`: a line whose `product_id` decoded to an array makes
            // `(string)` an "Array to string conversion" warning, and this block runs INSIDE the
            // restock transaction -- where an ErrorException would roll back a credit that had
            // already succeeded and answer 500. Such shapes exist (`StoreCurrencyConversionService`
            // carries a branch for a non-canonical `product_json`), so the stamp skips the line
            // rather than risking the credit.
            if (! is_array($line) || ! isset($line['product_id']) || ! is_scalar($line['product_id'])) {
                continue;
            }

            if (! isset($creditedProducts[(string) $line['product_id']])) {
                continue;
            }

            if (Order::creditableReturnQty($line) > 0) {
                continue;
            }

            if (max(0, (int) ($line['refunded_qty'] ?? 0)) <= 0) {
                continue;
            }

            $keys[] = $key;
        }

        $stamped = Order::linesWithStockRestoredStamp($lines, $keys);

        if ($stamped === null) {
            return;
        }

        /* Through the model, so the `Cachable` read path is flushed; only `product_json` is dirty,
           so no money column is rewritten, and `OrderObserver::updated` returns early because
           `payment_status` did not change. */
        $order->product_json = json_encode($stamped);
        $order->save();
    }

    /**
     * Has this refund's stock already been given back?
     *
     * Reads the durable marker note. See STOCK_RESTORED_NOTE_TYPE for why the
     * marker is a note and what the real fix is.
     */
    protected function stockAlreadyRestored(OrderRefund $order_refund, Order $order): bool
    {
        return \App\Models\OrderNote::where('order_id', $order->id)
            ->where('note_type', self::stockRestoredNoteType($order_refund->id))
            ->exists();
    }

    /** The exact marker note_type for one refund request. */
    public static function stockRestoredNoteType($refundId): string
    {
        return self::STOCK_RESTORED_NOTE_TYPE . ':' . $refundId;
    }

    /**
     * product_id => the one variant_id that product was ordered with, or null.
     *
     * Returns null for a product whose variant cannot be determined without
     * guessing, which is any of:
     *
     *   - no `variant_id` on the line, or a zero one (a non-variant line);
     *   - more than one line for the product carrying DIFFERENT variant ids.
     *
     * Keys are strings so a JSON id of 7 and an int 7 resolve the same.
     *
     * @return array<string, int|null>
     */
    protected function resolveVariantIdsFromOrder(Order $order): array
    {
        $lines = json_decode((string) $order->product_json, true);

        if (!is_array($lines)) {
            return [];
        }

        $seen = [];

        foreach ($lines as $line) {
            if (!is_array($line) || !isset($line['product_id'])) {
                continue;
            }

            $productId = (string) $line['product_id'];
            $variantId = $line['variant_id'] ?? null;
            $variantId = is_numeric($variantId) ? (int) $variantId : null;

            if ($variantId !== null && $variantId <= 0) {
                $variantId = null;
            }

            if (!array_key_exists($productId, $seen)) {
                $seen[$productId] = $variantId;

                continue;
            }

            // A second line for the same product. Agreeing is fine; disagreeing
            // makes the choice undecidable and must not be guessed.
            if ($seen[$productId] !== $variantId) {
                $seen[$productId] = null;
            }
        }

        return $seen;
    }

    public function updateFinalPrice(Request $request, $id)
    {
        if (!$this->canManageRefunds()) {
            return $this->refundDenied('Permission denied.', 403);
        }

        $order = $this->findOrderInCurrentStore($id);
        $order_refund = $this->findRefundInCurrentStore($request->refundId);

        if (!$order) {
            return $this->refundDenied('Order not found.', 404);
        }

        if (!$order_refund) {
            return $this->refundDenied('Refund request not found.', 404);
        }

        $refundAmount = $request->finalPrice;

        /*
         * `D-L-CAV-2`. THE ORDER'S CURRENCY, NOT THE STORE'S, AND THE OLD CALL WAS A WRONG LABEL
         * RATHER THAN A MISSING ONE.
         *
         * This was `currency_format_with_sym($refundAmount, getCurrentStore())`, which names the
         * STORE's currency on an amount belonging to an ORDER -- and `$order` is loaded and
         * tenant-checked a few lines above, carrying its own `currency_code`/`currency_symbol`
         * snapshot. Measured: a refund on a EUR order was answered to the merchant as `$90.00`.
         * `order_currency_format_with_sym()` is the formatter this codebase already wrote for that
         * question: it prefers the order's stored snapshot precisely so a completed order does not
         * change currency when a merchant changes a setting.
         *
         * NO AMOUNT MOVES AND THE ORDINARY CASE IS BYTE-IDENTICAL. Both formatters read
         * `getAdminAllSetting(null, $storeId)` for separators, decimals, symbol position and
         * spacing, and `findOrderInCurrentStore()` guarantees the order belongs to the current
         * store, so only the currency NAMED can differ. An order with no snapshot still falls back
         * to the store's setting, which is what every order got before.
         *
         * `order_refunds.refund_amount` carries no currency column, which is the schema fact
         * `MetricCaveat::REFUND_AMOUNT_UNCONVERTED` records; the order is the only place the
         * currency can honestly come from. Both directions are pinned by
         * `RefundAmountCarriesTheOrdersCurrencyTest`.
         */
        return response()->json([
            'refund_amount' => order_currency_format_with_sym(($refundAmount ?? 0), $order->id) ?? SetNumberFormat($refundAmount),
            'message' => 'Add shipping price successfully!'
        ], 200);
    }

    public function RefundAmonut(Request $request, $id)
    {
        if (!$this->canManageRefunds()) {
            return $this->refundDenied('Permission denied.', 403);
        }

        $order = $this->findOrderInCurrentStore($id);
        $order_refund = $this->findRefundInCurrentStore($request->refundId);

        if (!$order) {
            return $this->refundDenied('Order not found.', 404);
        }

        if (!$order_refund) {
            return $this->refundDenied('Refund request not found.', 404);
        }

        /*
         * `GAP-390` -- THE REFUND MUST BELONG TO THE ORDER WHOSE CEILING IS ABOUT TO BE COMPUTED.
         *
         * The two rows above come from two INDEPENDENT caller-supplied values -- the order from the
         * route segment, the refund from the request body -- and nothing compared them. So
         * `refundEntitlementLimit($order)` was handed whichever order the caller named, and the
         * ceiling `J39` exists to impose was computed from an order that need not be the refund's.
         * The consequence was a false financial record inside one tenant: a settled refund whose own
         * order keeps its entitlement, and an order marked refunded against which no refund exists.
         *
         * THE CORRECT SHAPE WAS ALREADY IN THIS FILE, TWICE, which is why this is three lines and
         * not a redesign: `CancelRefundStatus()` derives its order as
         * `findOrderInCurrentStore($order_refund->order_id)` and `RefundStock()` as
         * `Order::where('id', $order_refund->order_id)`. Both take the order FROM the refund. This
         * one took it from the caller. A COMPARISON is used rather than re-deriving, so that a
         * caller who posts a mismatch is REFUSED rather than silently served the refund's own order
         * -- an observable refusal beats a quiet correction on a money path.
         *
         * 404 AND NOT 403, DELIBERATELY, and the same message as a missing row: a distinct status or
         * sentence here would tell the caller that a refund id they cannot otherwise see EXISTS, in
         * another of their own store's orders. `RefundBelongsToTheOrderTest` asserts the two answers
         * are byte-identical, so that cannot drift back.
         */
        if ((int) $order_refund->order_id !== (int) $order->id) {
            return $this->refundDenied('Refund request not found.', 404);
        }

        /* MERGE NOTE, 2026-12-02: the returns lane's hunk arrived carrying BOTH this guard
           and its own copy of the `J1` shipping-policy block. Only the guard is taken. Its
           `J1` copy is SUPERSEDED by the refund-remediation version below, which reads the
           policy out of the entitlement's own `shipping_offered` rather than re-deriving
           it, and by that lane's `F1` fix, which gates the `delivery_price` write on the
           refund actually reaching a settled state. Taking the hunk whole would have
           reverted both -- the second one being a HIGH, LIVE defect an independent review
           had just closed. */
        /*
         * `GAP-1004`: AND AGAIN HERE, which is not redundant. This is the door that MOVES MONEY and
         * it is reachable for a refund already in `Accept` — including one accepted before the
         * exchange was recorded, which the approval guard above could not have seen. The two guards
         * ask one predicate so they cannot disagree.
         *
         * **THIS CALL'S BEHAVIOUR IS UNCHANGED BY THE ONE-PARAMETER CONVERSION, AND IT IS PROVABLE
         * HERE RATHER THAN ARGUABLE.** It used to pass `($order, $order_refund)` and read the ORDER
         * for both ids; it now reads the REFUND for both. The two agree because of the two
         * statements above this one, not by convention:
         *
         *   * `order_id` — the `GAP-390` check immediately above returns 404 unless
         *     `(int) $order_refund->order_id === (int) $order->id`, so execution reaches this line
         *     only when they are the same number. It also disposes of a NULL `order_id` (the column
         *     is nullable): null casts to 0 and `$order->id` is at least 1, so such a refund 404s
         *     before this guard.
         *   * `store_id` — both rows come from finders that filter `where('store_id',
         *     getCurrentStore())` within this one request, so both columns equal that one value.
         *
         * `RefundBelongsToTheOrderTest` pins the first and `RefundExchangeGuardReadsTheRefundTest`
         * asserts both as the premise of the equivalence, so a later change that removes either
         * statement fails a test instead of quietly re-opening the question.
         */
        if ($exchanged = $this->exchangeAlreadyPaidForALine($order_refund)) {
            return $this->refundDenied($exchanged['message'], $exchanged['status']);
        }
        $currentStatus = (string) $order_refund->refund_status;

        // TERMINAL STATES. A 'Refunded' request paid out already; a 'Cancel'led
        // one was REJECTED and CancelRefundStatus() has already restored its
        // quantities to the order. Previously 'Refunded' was written over either
        // of them, so a rejected refund could still be paid and a paid one could
        // be paid twice.
        if (array_key_exists($currentStatus, self::LEGAL_TRANSITIONS)
            && self::LEGAL_TRANSITIONS[$currentStatus] === []
        ) {
            return $this->refundDenied(
                'This refund request is already ' . $currentStatus . ' and cannot be changed.',
                422
            );
        }

        /*
         * A GATEWAY IS NOT ASKED FOR MONEY THAT COULD NOT BE RECORDED. It pays when it is asked,
         * further down, and the move to `Refunded` is judged after its answer. So a payout of a
         * request nobody had accepted yet sent the money and then answered "cannot move from
         * Processing to Refunded", and the request could still be rejected as if nothing had been
         * paid. A payment type with no refund rail asks nobody and keeps its own answer.
         */
        if (! in_array(self::STATE_REFUNDED, self::LEGAL_TRANSITIONS[$currentStatus] ?? [], true)
            && app(\App\Services\RefundIntegrityService::class)->hasGatewayRefundDriver($order->payment_type)
        ) {
            $illegal = $this->illegalTransition($order_refund, self::STATE_REFUNDED);

            return $this->refundDenied($illegal['message'], $illegal['status']);
        }

        // WIRING App\Services\RefundIntegrityService, which already existed,
        // already had tests (tests/Feature/Commerce/RefundIntegrityTest.php) and
        // had NO production caller anywhere -- `grep -rn RefundIntegrityService
        // app/` matched only its own definition. It was built and never
        // connected, so none of what it establishes was actually in force. This
        // connects it; it does NOT reimplement it, and no second refund path is
        // introduced.
        $refundIntegrity = app(\App\Services\RefundIntegrityService::class);

        // SERVER-SIDE AMOUNT. `refund_amount` went from the request straight
        // into a financial column, compared against nothing, so a refund larger
        // than the order could be stored. The ceiling is the order's own
        // persisted total -- authoritative, server-side -- and the service also
        // refuses a signed request, which the controller's own
        // preg_replace('/[^0-9.]/', '') would have turned from '-500' into a
        // positive 500.
        /*
         * J39 / `RET-005` -- THE CEILING IS WHAT CAME BACK, NOT WHAT THE ORDER WAS FOR.
         * =========================================================================================
         *
         * OWNER DECISION, 2026-11-29, verbatim: **"Goods plus shipping."**
         *
         * EXTENDED BY THE OWNER ON 2026-11-30, verbatim: **"A full refund must include the
         * applicable tax actually paid by the customer, in addition to the refundable goods and
         * shipping amounts. Use the original recorded order amounts, not current tax settings. …
         * Never refund more than the eligible amount actually paid."** So a whole-order return's
         * ceiling is now goods + shipping + `orders.tax_price`, bounded by the total the order
         * records as charged. MEASURED on the 540.00 fixture: a full return went from **520.00** to
         * **540.00**, and the 20.00 of tax the customer handed over can come back.
         *
         * NOTHING IN THIS METHOD COMPUTES A TAX. The arm is `refundEntitlementLimit()`'s, it reads
         * one column the return workflow does not write, and the only change HERE is one more arm
         * in the capped-message `match` below -- because "reduced to the value of the returned
         * goods plus the shipping charged" became a FALSE sentence for a taxed order, which is the
         * GAP-316 failure mode one branch down.
         *
         * WHAT STOOD HERE PASSED `$order->final_price` AS THE LIMIT, so the ceiling on a refund was
         * the ORDER'S OWN TOTAL however little had come back. MEASURED: a one-unit return worth
         * 100.00 on a 540.00 order admitted a **540.00** refund -- and because 540.00 WAS the
         * ceiling, `capped` came back `false`, so the merchant was not even told the amount was at
         * the limit. The cap could not report, because it never bit.
         *
         * {@see \App\Services\RefundIntegrityService::refundEntitlementLimit()} computes the
         * ceiling from the ORDER'S OWN LINES -- the per-line `refunded_value` counters the
         * storefront request writes server-side -- plus `delivery_price` when every line and every
         * unit has come back. Nothing is read from the request, and nothing about the ORDER is
         * recomputed or rewritten: this is a ceiling, not a calculation.
         *
         * `cappedRefundAmount()` IS UNCHANGED AND STILL DOES THE CAPPING. It remains the one place
         * that coerces the merchant's typed figure, refuses a signed one and reports whether the
         * limit bit; only the LIMIT it is handed is different. So its own tests, its two MySQL
         * harnesses and the sign-refusal behaviour all still describe the live primitive.
         */
        $entitlement = $refundIntegrity->refundEntitlementLimit($order, __METHOD__);

        /*
         * `J1` -- THE STORE'S DISCLOSED DEDUCT-SHIPPING POLICY IS NOW HONOURED SERVER-SIDE, AND
         * SHIPPING IS COUNTED EXACTLY ONCE.
         * =========================================================================================
         *
         * **THIS GATE GUARDED THE FLAG AND NOT THE MONEY, AND `GAP-1100` IS THAT DEFECT.** The
         * paragraphs below are KEPT VERBATIM because the reasoning in them is correct about the
         * flag; what was wrong is the SCOPE claimed for it. A request that simply did not mention
         * `isTrendingChecked` was never asked about, and
         * `RefundIntegrityService::refundEntitlementLimit()`'s shipping arm granted the recorded
         * shipping unconditionally -- so a store with the policy OFF was paid the shipping anyway.
         * Measured: 540.00 settled where 520.00 was right, `delivery_price` left standing at 20.00.
         *
         * THE CEILING IS NOW WHERE THE POLICY IS READ, and this gate reads the ANSWER THAT CEILING
         * TOOK (`$entitlement['shipping_offered']`) rather than asking `RefundPolicy` a second
         * time. Two consequences worth stating. (1) The gate now runs AFTER the entitlement, which
         * is a deliberate move of ~90 lines down this method: nothing between the two writes
         * anything, and a ticked request on a terminal refund now gets the terminal refusal, which
         * is the more fundamental fact. (2) There is still exactly ONE read of the toggle in
         * `app/`, which is what `RefundPolicyEnforcementTest` asserts in both directions -- it has
         * simply moved to the file that decides the money.
         */
        /*
         *
         * OWNER RULING, 2026-12-02, verbatim: *"Honour the merchant's disclosed deduct-shipping
         * refund policy where applicable. **Never deduct shipping twice.** Do not apply
         * retrospective financial changes. Preserve statutory and customer refund rights."*
         *
         * **THIS IS THE RULING `GAP-140` WAS WAITING FOR.** `RefundPolicy`'s docblock records that
         * `shiping_deduct` gated MARKUP AND NOTHING ELSE, that enforcing it *"is a money-policy
         * change reserved to the owner, so it is REPORTED and not implemented"*, and that
         * `isTrendingChecked` *"itself is applied unconditionally"*.
         * `RefundPolicyEnforcementTest` pinned that non-enforcement in a case whose own message was
         * the instruction *"If this assertion fails, somebody has enforced it: read GAP-140's row and
         * get an owner decision first."* The decision is above. That case is now
         * `test_the_shipping_deduction_toggle_is_read_at_exactly_one_door`; its former name is not
         * cited, because a citation of a renamed test is worse than none -- it can assert the
         * opposite of what the code does.
         * That pin is INVERTED rather than deleted, which is what this repository did with the two
         * `J39` pins when the owner ruled.
         *
         * WHAT WAS ACTUALLY WRONG, measured: `$request->isTrendingChecked` is a CLIENT flag, the
         * box that sets it renders only when the store has switched `shiping_deduct` ON
         * (`refund_details.blade.php` reads the same row the settings screen writes), and this
         * handler never asked. So a hand-crafted POST carrying `isTrendingChecked=true` against a
         * store whose disclosed policy is *"shipping is not refundable"* zeroed
         * `orders.delivery_price` and had the shipping added to the payout -- the store's own
         * disclosed terms bypassed by a field the screen does not offer.
         *
         * **REFUSED, NOT IGNORED, AND THE DIFFERENCE IS THE MONEY.** Ignoring the flag would leave
         * `delivery_price` standing while the posted figure -- which the page computes, and which
         * on a ticked box ALREADY CONTAINS the shipping -- was paid out anyway: the shipping
         * refunded to the customer and still recorded as owed on the order, which is the "twice"
         * the ruling names, in the direction that quietly costs the merchant. A refusal names the
         * cause and changes nothing.
         *
         * **NO RETROSPECTIVE CHANGE**, by the ruling's third sentence: this decides one request at
         * the door. No stored order, refund, total or `delivery_price` is revisited, and the
         * direction `RefundPolicy` warned about -- declining to zero `delivery_price` RAISES
         * `orders.final_price` by the delivery charge -- cannot arise here, because a refused
         * request writes nothing at all.
         *
         * STATUTORY AND CUSTOMER REFUND RIGHTS ARE PRESERVED, by the ruling's fourth sentence: the
         * refund itself is untouched. The goods and, on a whole-order return, the tax are
         * refundable exactly as before; it is the SHIPPING COMPONENT ALONE that a store which
         * discloses a deduct-shipping policy may not be made to pay through a field its own screen
         * does not render.
         */
        if ($request->isTrendingChecked == 'true' && ! ($entitlement['shipping_offered'] ?? false)) {
            \Log::warning('Refund refused the shipping component: the store does not offer a shipping refund', [
                'refund_id' => $order_refund->id,
                'order_id' => $order->id,
                'store_id' => $order->store_id,
                /* `shipping_source` carries the entitlement's own named reason, which is what an
                   operator needs: the column's name is deliberately NOT spelled in the sentence
                   below. `RefundPolicyEnforcementTest`'s one-door census is a TEXT search over
                   `app/` with comments stripped, and it cannot tell a log payload from a read -- so
                   writing the column literal here would report this file as a second opinion about
                   one merchant's disclosed terms, which is exactly what that census exists to
                   catch. Neither the column literal NOR the constant's own name belongs in the
                   string: the first reword put `RefundPolicy::SHIPPING_DEDUCT` there and the
                   census flagged the file again, because that spelling is one of the two it
                   matches. The policy class is where to look. */
                'shipping_source' => (string) ($entitlement['shipping_source'] ?? ''),
                'reason' => 'J1 / GAP-140 / GAP-1100. The store\'s refund-shipping setting is off '
                    . '(the shipping_source key above names it), so refund_details.blade.php '
                    . 'renders no shipping box and this flag cannot have come from the screen. '
                    . 'Honouring the disclosed policy means the shipping component is not paid out and '
                    . 'delivery_price is not zeroed -- and since GAP-1100 the CEILING withholds it '
                    . 'too, so this refusal is about the flag rather than about the money.',
            ]);

            return $this->refundDenied(
                'This store does not offer a shipping refund, so the shipping amount cannot be included. Switch the refund shipping setting on first, or refund without it.',
                422
            );
        }


        /*
         * J39-a -- THE FIGURE CARRIES THE TAX, AND THE SERVER IS WHAT PUTS IT THERE.
         * =========================================================================================
         *
         * OWNER DECISION, 2026-11-30 (batch five), verbatim: **"Complete it: the figure must carry
         * the tax"**, server-side, *"rather than relying on a client to send it."*
         *
         * WHAT THIS REPLACES, AND WHY IT HAD TO BE REPLACED. This method took the posted figure,
         * capped it at the ceiling and stored it. The tax ruling of the same day had raised the
         * CEILING from 520.00 to 540.00 -- and changed nothing about what any client sends, so the
         * requirement (a full refund MUST INCLUDE the tax actually paid) was not met. Measured end
         * to end on the canonical 540.00 order with the shipping box ticked: the screen posts
         * **$520.00**, this handler stored **520.00**, `capped` came back false, and the 20.00 of
         * tax did not come back. `refund_details.blade.php` HAD ZERO occurrences of `tax` (it now
         * renders the breakdown this change added, which is the other half of the ruling) and has
         * ZERO editable `refund_amount` inputs to this day -- it posts the TEXT of a rendered cell
         * -- so no merchant could have caused the tax to be refunded, deliberately or otherwise.
         *
         * NOTHING IN THIS METHOD COMPUTES A TAX, exactly as before. The arithmetic is
         * {@see \App\Services\RefundIntegrityService::settlementAmount()}, which still calls
         * `cappedRefundAmount()` for the capping, the sign refusal and the `capped` flag, and adds
         * the ceiling's own tax term to a POSITIVE request for a WHOLE-order return. A refused
         * request stays refused, a partial return acquires nothing, and the sum is bounded by the
         * ceiling -- which is bounded by what was actually paid.
         */
        $capped = $refundIntegrity->settlementAmount(
            $request->refund_amount,
            $entitlement,
            __METHOD__
        );

        $amount = $capped['amount'];

        if ($amount <= 0) {
            /*
             * GAP-316 -- NAME THE CAUSE, NOT THE MERCHANT'S NUMBER.
             *
             * The ceiling here is the ORDER'S OWN TOTAL, and when that is absent the ceiling is 0
             * (`RefundIntegrityService::toAmount()` ends `return $amount > 0 ? $amount : 0.0`). Every
             * positive request is then capped to 0 and lands in this branch -- so the single message
             * that used to live here told the merchant their amount was too large when the amount was
             * never the problem. They try a smaller number and are refused identically. MEASURED over
             * 500, 50 and 1: byte-identical refusals. There is no number that works, and the sentence
             * named the only thing they could change while withholding the only thing they could not.
             *
             * Found while measuring GAP-294, which is the reachability: orders really do carry a NULL
             * `final_price`.
             *
             * THE CAUSE WAS ALREADY IN HAND. `cappedRefundAmount()` returns `limit` beside `amount`;
             * this method read `amount` and discarded the rest. No new query and no recomputation --
             * the limit is simply consulted before the sentence is chosen.
             *
             * A ZERO TOTAL IS NOT AN ABSENT TOTAL. An order that genuinely came to zero has nothing
             * to refund; an order with no recorded total has a data problem upstream that the
             * merchant cannot fix from this screen. Telling the first that its total is missing would
             * be a second wrong answer, so they are separated -- `RefundRefusalNamesTheCauseTest`
             * asserts which sentence each one gets.
             *
             * "NOT A POSITIVE AMOUNT" RATHER THAN "ZERO", so the recorded branch stays true without a
             * third one. `limit <= 0` also covers a NEGATIVE total, which a coupon exceeding the
             * subtotal could produce, and telling that merchant their total "is zero" would be the
             * same kind of confidently wrong sentence this change exists to remove.
             *
             * NOTHING ELSE CHANGES: same refusal, same 422, no money moves, and the cap itself is
             * untouched (`RefundIntegrityTest` owns that). Only the sentence differs.
             *
             * TRANSLATION -- AND IT IS NOW DONE, WHICH THIS PARAGRAPH USED TO ARGUE AGAINST.
             * It said both sentences go through `refundDenied()` (which wraps in `__()`), that
             * neither had an `ar.json` entry, and that *"Arabic copy for a merchant-facing
             * financial refusal is a content decision and is not invented here."* That posture
             * stopped being the project's: the `J39`-b refusal beside them and all SIX cap-basis
             * hints below were translated, leaving exactly three sentences on this branch
             * rendering ENGLISH on an Arabic merchant's screen -- and no ratchet could see it,
             * because the Arabic ratchet compares `en.json` with `ar.json` and these three were in
             * NEITHER. Translating an existing English sentence is not inventing a financial
             * statement; it is making one an Arabic merchant can read, which CLAUDE.md requires in
             * both directions. All three are now in both files.
             * ('Refund request not found.' is untouched: it is a generic not-found message shared
             * with three other doors, not a financial sentence, and changing it is that shape's
             * decision rather than this branch's.)
             */
            if ($capped['limit'] <= 0) {
                /*
                 * J39 ADDS A THIRD CAUSE HERE, AND GAP-316'S WHOLE POINT IS THAT THE SENTENCE MUST
                 * NAME THE REAL ONE. The ceiling is no longer always the order total, so a zero
                 * ceiling now has two quite different meanings: the order has no usable total (the
                 * two sentences below, unchanged), or the lines say nothing of value came back. A
                 * merchant told "this order's total is not a positive amount" about a 540.00 order
                 * would be given the same confidently wrong answer GAP-316 was raised to remove.
                 */
                /*
                 * J39-b ADDS A FOURTH CAUSE, AND IT IS FIRST BECAUSE IT IS THE ONE THE OTHER THREE
                 * SENTENCES ARE MOST CONFIDENTLY WRONG ABOUT. The ceiling is now bounded by
                 * `store_order_financials.paid_amount`, so a 540.00 order whose goods ALL came back
                 * can have a nil ceiling for a reason that has nothing to do with the goods or with
                 * the order's total: nothing was ever collected on it (a delivered, Unpaid, cod
                 * order -- the measured gap this bound closes). Telling that merchant "this refund
                 * request records no returned goods with any value" is GAP-316 exactly: they try a
                 * smaller figure and are refused identically, and the sentence names the only thing
                 * they cannot change while withholding the only thing they can.
                 */
                if ($entitlement['basis'] === \App\Services\RefundIntegrityService::BASIS_NOTHING_PAID) {
                    return $this->refundDenied(
                        'Nothing has been recorded as paid on this order, so there is nothing to refund. Record the payment against the order first.',
                        422
                    );
                }

                /*
                 * `GAP-1103` ADDS A SIXTH CAUSE, AND IT IS THE ONE WITH NO REMEDY -- which is
                 * exactly why it needs its own sentence rather than joining an arm.
                 *
                 * The bound is now cumulative across the order's SETTLED refunds, so a nil ceiling
                 * has a new meaning: everything this order records as collected has already gone
                 * back. Every other sentence on this branch would send the merchant to fix
                 * something -- record the payment, record the total, return some goods -- and none
                 * of those is the fact. `GAP-316` is the standing instruction that a refusal must
                 * name the cause the merchant can act on, and where there is nothing to act on it
                 * must say THAT instead of naming something else.
                 */
                if ($entitlement['basis'] === \App\Services\RefundIntegrityService::BASIS_ALREADY_REFUNDED) {
                    return $this->refundDenied(
                        'This order has already been refunded in full, so there is nothing left to refund against it.',
                        422
                    );
                }

                /*
                 * `P04-P6-04` ADDS A SIXTH CAUSE AND IT **DOES** NEED ITS OWN SENTENCE, which is
                 * the opposite conclusion from `F3`'s below and for the opposite reason.
                 *
                 * An asynchronous rail can leave a payout IN FLIGHT: the gateway has accepted a
                 * refund and is paying the customer, and `I6` forbids recording that as refunded,
                 * so the row stays `Accept` and the entitlement is reduced by what has already
                 * left. A merchant pressing again then reaches a ceiling of 0.00 — and every
                 * sentence below is FALSE for them. *"This refund request records no returned
                 * goods with any value"* is false twice over (the goods came back and they have
                 * value); *"already been refunded in full"* is false because it has NOT settled;
                 * and the order-total sentences name a figure that is perfectly fine. That is
                 * `GAP-316` in its exact form — a refusal naming a cause that is not the cause —
                 * and the cost is specific: the merchant believes the return was not recorded,
                 * goes and records it again, and presses a third time.
                 *
                 * So this arm asks the entitlement what it did, rather than inferring it from a
                 * zero. `RefundIntegrityService::BASIS_LESS_REFUNDS_IN_FLIGHT` is set only when a
                 * non-confirmed gateway refund row was subtracted, and the sentence says the one
                 * thing the merchant can act on: wait for the gateway, and the figure will be
                 * whatever is genuinely left.
                 */
                if ($entitlement['basis'] === \App\Services\RefundIntegrityService::BASIS_LESS_REFUNDS_IN_FLIGHT) {
                    return $this->refundDenied(
                        'A refund for this order has already been sent to the payment gateway and '
                        . 'is still being paid out, so there is nothing left to refund against it '
                        . 'yet. Wait until the gateway confirms that refund before refunding any '
                        . 'more.',
                        422
                    );
                }

                /*
                 * `F3` ADDS A FIFTH CAUSE AND DELIBERATELY DOES NOT ADD A FIFTH SENTENCE.
                 *
                 * `BASIS_NO_RECORDED_AMOUNT` means the platform holds no figure to bound the
                 * refund by: the ledger states a payment and records no amount, and the order
                 * records no total either. The cause the merchant can act on is the ORDER'S
                 * TOTAL -- and the two sentences below already say exactly that, correctly, and
                 * already separate "recorded as zero" from "not recorded at all". So this basis
                 * joins the arm whose sentences are true for it rather than growing a sixth
                 * string: one more way to say the same thing is one more thing to translate and
                 * one more thing to drift. Telling this merchant "this refund request records no
                 * returned goods with any value" would be GAP-316 exactly -- every unit came back.
                 */
                if (! in_array($entitlement['basis'], [
                    \App\Services\RefundIntegrityService::BASIS_ORDER_TOTAL,
                    \App\Services\RefundIntegrityService::BASIS_NO_RECORDED_AMOUNT,
                ], true)) {
                    return $this->refundDenied(
                        'This refund request records no returned goods with any value, so there is nothing to refund against it.',
                        422
                    );
                }

                $totalIsRecorded = $order->final_price !== null && trim((string) $order->final_price) !== '';

                return $this->refundDenied(
                    $totalIsRecorded
                        ? 'This order\'s total is not a positive amount, so there is nothing to refund against it.'
                        : 'This order has no recorded total, so a refund cannot be checked against it. The order total has to be recorded before a refund amount can be entered.',
                    422
                );
            }

            /*
             * `F7` OF THE SECOND INDEPENDENT FINANCIAL REVIEW, 2026-11-30 -- THE CLAUSE NAMED THE
             * ORDER TOTAL AS THE BOUND, AND `J39` STOPPED THE ORDER TOTAL BEING THE BOUND.
             *
             * This read *"... no greater than the order total."* That was accurate when it was
             * written: `RefundAmonut()` passed `$order->final_price` as the ceiling. `J39`
             * replaced it with the value of the returned LINES, plus shipping and tax when the
             * whole order comes back, bounded by what `store_order_financials` records as paid --
             * so on every PARTIAL return the sentence quoted a figure that is not the limit.
             * MEASURED: one unit of three back, worth 100.00, on an order recorded at 320.00; the
             * ceiling is 100.00 and the merchant was told their amount had to be no greater than
             * 320.00. That is GAP-316 -- the defect this whole branch was rewritten for -- one
             * sentence further down, and the review listed it as the "stale, wrong, untranslated
             * refusal on a live path".
             *
             * THE CAUSE IT NAMES IS UNCHANGED, which is the point: the amount really was not a
             * positive number (`toAmount()` collapses a signed, empty or non-numeric request to
             * 0.00 and this branch is where that lands), and `RefundRefusalNamesTheCauseTest`'s
             * two existing controls still assert exactly that wording. Only the clause describing
             * the BOUND moves, and it now points at the figure the screen already renders from
             * `$refundEntitlement['limit']` rather than at a column that is no longer the limit.
             *
             * NO FIGURE IS INTERPOLATED, deliberately. Printing the ceiling here would put a money
             * amount in a refusal string, which needs `currency_format_with_sym()` and a store id
             * on a path that has neither in hand, and would make the sentence untranslatable as
             * one key. The screen shows the figure; this says which figure it is.
             *
             * AND IT IS TRANSLATED. The old string had no entry in either language file -- the
             * other half of the review's "untranslated" -- and the replacement has one in both.
             */
            return $this->refundDenied(
                'A refund amount must be a positive number, and no greater than the refundable amount shown for this order.',
                422
            );
        }

        // THE HONEST STATUS. For a gateway with no refund rail no money moves
        // when this endpoint is called; the service returns the existing
        // 'Accept' -- approved, not settled -- instead of asserting a
        // settlement that did not happen. For an offline type the merchant
        // hands the cash back themselves and 'Refunded' stays true and
        // unchanged. For a gateway that HAS a rail -- Stripe and Braintree,
        // since `P04-P6-05` -- the provider is asked here and its answer
        // decides; `RefundDriverRegistry::paymentTypes()` is the live list and
        // this comment is not it.
        /*
         * `GAP-1109` -- THE `I6` GATE IS NOW WIRED, AND IT WAS WIRED TO NOTHING.
         * =========================================================================================
         *
         * `RefundIntegrityService::settlementStatusFor()` was written as *"the owner's `I6`
         * sentence ... as a gate rather than as a rule somebody has to remember"* -- and it
         * appeared ONLY in its own definition and two docblock mentions across `app/`, `packages/`
         * and `resources/`. The live writer of `order_refunds.refund_status` was this line, through
         * `resolveRefundStatus()`. So the gate was a rule somebody had to remember.
         *
         * **THE OUTCOME WAS `null` AND IS NOW A PROVIDER'S ANSWER (`P04-P6-05`, 2026-12-06).** This
         * comment used to record *"no refund rail exists ... so A n B = 0. No provider has been
         * asked, so there is no answer to pass"*, and the day a driver landed was named here as the
         * day this line *"refuses rather than settles"*. That day is this commit, and both halves
         * held: `App\Services\Payments\Refunds\GatewayRefundExecutor` asks the gateway and
         * returns one of {@see \App\Services\Payments\Refunds\RefundOutcome}'s four states, and
         * for every gateway that still has no driver it returns `null` -- so every one of those
         * behaves exactly as it did, which is what the second assertion below is for.
         *
         * NOTHING ABOUT THE DECISION MOVED. The executor does not write a status, a ledger row or a
         * column: it resolves the driver, converts the amount to the provider's unit, derives the
         * idempotency key from the refund row and its order, asks, and hands back what it was told.
         * The four conditions stay here, where they can compare the provider's figure with the one
         * this request asked for -- a comparison made by the code that produced both figures would
         * be vacuous.
         *
         * THE CAP IS STILL THE CAP, AND IT IS APPLIED BEFORE THE PROVIDER IS ASKED. `$amount` is
         * `settlementAmount()`'s output: the merchant's figure capped at
         * `refundEntitlementLimit()`'s ceiling. The gateway is asked for THAT, never for
         * `$request->refund_amount` -- so a merchant who posts more than the entitlement has the
         * smaller figure sent to Stripe, which is `I6`'s *"Never refund more than the eligible
         * amount actually paid"* holding at the provider and not only in this platform's columns.
         *
         * THE EXPECTED AMOUNT AND CURRENCY ARE PASSED, so conditions 2 and 3 are live the moment an
         * outcome is. The amount is the SETTLED figure this request is about to record -- not
         * `$request->refund_amount`, which `settlementAmount()` has already capped and bounded --
         * and the currency is the order's own recorded code, never a request value.
         * `resolveRefundStatus()` keeps its callers and its tightening; it remains the authority for
         * "what may be stored when nobody holds a provider's answer", which is what this call asks.
         */
        /*
         * `GAP-1116` -- THE `* 100` THAT USED TO BE HERE WAS INERT AND IS NOT ANY MORE.
         *
         * This call's expected figure was `(int) round($amount * 100)`, under a comment saying it
         * *"ASSUMES A TWO-DECIMAL CURRENCY, AND THAT IS A PREMISE THE FIRST DRIVER MUST CHECK
         * RATHER THAN INHERIT"* -- true for JPY, KRW and VND by a factor of 100. It was harmless
         * while the outcome was `null`, because conditions 2 and 3 were never reached. With a
         * provider answering, a correct refund of a zero-decimal order would have been recorded as
         * a DISAGREEMENT and left at `Accept`. `GatewayRefundExecutor::minorUnitsFor()` is now the
         * ONE conversion -- the same number is sent to the provider and compared against its
         * answer, which is the only way those two cannot disagree by construction -- and for Stripe
         * it is `App\Services\Payments\StripeMoney`, the list this project already uses to CHARGE.
         */
        // One payout of an order at a time, and only if nothing moved since it was read: the gateway pays when it is
        // asked, and two requests at once with different amounts are two refunds. Held until the payout is written down.
        $payout = \Illuminate\Support\Facades\Cache::lock('refund_payout_' . $order->id, 300);

        if (! $payout->get()) {
            return $this->refundJustMoved();
        }
        if (! $this->isAsRead($order, $order_refund, $entitlement)) {
            $payout->release();

            return $this->refundJustMoved();
        }

        $gatewayRefund = app(\App\Services\Payments\Refunds\GatewayRefundExecutor::class)
            ->settle($order, $order_refund, $amount, __METHOD__);

        $targetStatus = $refundIntegrity->settlementStatusFor(
            $order->payment_type,
            /* The provider's answer, or null for a gateway with no rail. See above. */
            $gatewayRefund['outcome'],
            __METHOD__,
            $gatewayRefund['minor_units'],
            (string) ($order->currency_code ?? '')
        );

        // Only guard a real transition. When the honest target equals the
        // current state -- the online-gateway refund already sitting at 'Accept'
        // -- there is no transition to police and the amount is still recorded,
        // so the merchant's figure is not lost.
        if ($targetStatus !== $currentStatus) {
            if ($illegal = $this->illegalTransition($order_refund, $targetStatus)) {
                $payout->release();

                return $this->refundDenied($illegal['message'], $illegal['status']);
            }
        }

        /*
         * `GAP-1220` -- THE COLUMN FOLLOWS THE **PAYOUT**, AND IT USED TO FOLLOW THE **CEILING**.
         * `GAP-1221` -- AND THE AUDIT ROW NOW RECORDS THIS EXPRESSION RATHER THAN RE-DERIVING IT.
         * =========================================================================================
         *
         * COMPUTED HERE, ONCE, ABOVE THE TRANSACTION, FOR TWO REASONS. The write inside the
         * transaction and the `shipping_zeroed` key of the `refund.settled` audit row below are
         * two statements about ONE fact, and they disagreed: the row carried
         * `$request->isTrendingChecked == 'true'` while the write was a conjunction. One
         * expression read twice is what makes the disagreement unexpressible rather than unlikely
         * -- the same argument `GAP-1102` makes for the shipping box and
         * `OrderReplacement::paymentVerdict()` for its two callers. Every term is already known
         * at this point and nothing between here and the write changes any of them.
         *
         * THE THIRD TERM IS THE NEW ONE. See the paragraph at the write itself for the measured
         * chain; in one sentence: the first two terms both ask whether the shipping was
         * REFUNDABLE, and neither asks whether it was REFUNDED.
         */
        $theShippingColumnWillBeZeroed = $request->isTrendingChecked == 'true'
            && ($entitlement['shipping'] ?? 0.0) > 0
            && $targetStatus === self::STATE_REFUNDED;

        /* Money the gateway has paid out, or is paying out, is recorded whatever else happened. */
        $gatewayActed = in_array($gatewayRefund['outcome']?->state, [
            \App\Services\Payments\Refunds\RefundOutcome::SETTLED,
            \App\Services\Payments\Refunds\RefundOutcome::PENDING,
        ], true);

        // ATOMIC. The delivery-price write and the refund record were two
        // separate saves: a failure between them left shipping zeroed on the
        // order with no refund recorded against it.
        try {
            $recorded = \App\Support\Database\RetriedTransaction::run(function () use ($order, $order_refund, $amount, $targetStatus, $entitlement, $theShippingColumnWillBeZeroed, $gatewayActed): bool {
                $asJudged = $this->nothingHasMoved($order, $order_refund)
                    && $this->settledOn($order) === round((float) ($entitlement['already_refunded'] ?? 0), 2);

                if (! $asJudged && ! $gatewayActed) {
                    return false;
                }
                if (! $asJudged) {
                    \Log::warning('A refund the gateway has paid was recorded over an order or request that had moved meanwhile', [
                        'refund_id' => $order_refund->id,
                        'order_id' => $order->id,
                        'state_when_paid' => $order_refund->getRawOriginal('refund_status'),
                    ]);
                }

                /*
                 * `GAP-1101` / `J1` -- THE COLUMN IS ZEROED ONLY WHEN THE SHIPPING WAS ACTUALLY
                 * REFUNDABLE. IT USED TO BE ZEROED ON THE FLAG ALONE, ON ANY ORDER.
                 * =====================================================================
                 *
                 * THE OLD COMMENT, KEPT VERBATIM BECAUSE IT IS STILL TRUE OF THE WRITE ITSELF:
                 * *"Behaviour PRESERVED, and reported: this zeroes the order's delivery_price on a
                 * client-supplied flag and does NOT recompute final_price afterwards, so the
                 * order's total stops agreeing with its own components. Recomputing it would
                 * change what the merchant is shown and what a wallet is credited, which is an
                 * owner decision, not a fix."* -- the recompute DOES now happen on a settled
                 * refund (D3's own branch below), which is how the zeroed column reaches
                 * `orders.final_price`, and that is exactly what made the condition a money bug.
                 *
                 * WHAT WAS WRONG, MEASURED. The box at `resources/views/order/refund_details.blade.php`
                 * renders on the store's policy and the plan's shipping method, and looks at the
                 * RETURN STATE not at all -- so it is on the screen of a **partially** returned
                 * order, where `refundEntitlementLimit()` grants no shipping at all
                 * (`$wholeOrderReturned ? ... : 0.0`). Ticking it on such an order: policy ON,
                 * canonical 500/20/20 order with ONE line of 300.00 back, POST 320.00 ticked ->
                 * ceiling 300.00 (`returned_goods`), payout clamped to **300.00** with the merchant
                 * told it was *"reduced to the value of the returned goods"*, **and the same request
                 * zeroed `delivery_price`**; the settled recompute then wrote `final_price` 520.00
                 * where 540.00 was right. The shipping left the order's recorded total with nobody
                 * having been paid for it -- `J1`'s *"never deduct shipping twice"* and *"do not
                 * apply retrospective financial changes"*, in the direction that costs the
                 * merchant a revenue record rather than the customer a payout.
                 *
                 * THE CONDITION IS THE CEILING'S OWN SHIPPING ARM, deliberately, rather than a
                 * second derivation of "the whole order came back and the store offers it". The
                 * entitlement is the thing that decided whether this refund may pay the shipping;
                 * reading its answer is what stops the write and the ceiling from drifting apart,
                 * which is the same argument `OrderReplacement::paymentVerdict()` makes for routing
                 * its two callers through one method.
                 *
                 * **MEASURED: `shipping > 0` AND `whole_order_returned` ARE BEHAVIOURALLY
                 * EQUIVALENT HERE TODAY, AND THE DIFFERENCE IS DEFENCE IN DEPTH RATHER THAN A
                 * DEFECT.** A mutant swapping one for the other SURVIVED the whole refund suite,
                 * and the reason is worth knowing rather than treating as a gap in the tests: they
                 * differ only when the whole order came back AND the policy withholds the shipping
                 * (`GAP-1100`), and the 422 above refuses a ticked flag in exactly that case, so no
                 * request reaches here with the two disagreeing. `shipping > 0` is kept because it
                 * does not depend on that gate standing where it is -- if the refusal were ever
                 * reordered or relaxed, this write would still be right. That property cannot be
                 * pinned without deleting the gate, so it is written down instead of asserted.
                 *
                 * NOT AN ANTI-DOUBLE-COUNT DEVICE ANY MORE, AND THAT MATTERS. This write used to be
                 * the only thing stopping a second refund on one order acquiring the shipping arm
                 * again -- and it never worked, because an UNTICKED first refund leaves the column
                 * standing (`GAP-1103`, measured at 1080.00 paid against 540.00 collected). The
                 * defence is now `lessWhatIsAlreadyRefunded()` in the engine, which does not depend
                 * on a client flag at all.
                 */
                /*
                 * `GAP-1220` -- AND THE CONDITION STILL ASKED WHETHER THE SHIPPING WAS
                 * **REFUNDABLE** RATHER THAN WHETHER IT WAS **REFUNDED**.
                 * =====================================================================
                 *
                 * BOTH OF `GAP-1101`'s TERMS ARE ABOUT THE CEILING. The flag is the merchant's
                 * request and `$entitlement['shipping']` is what this refund MAY pay; neither is
                 * evidence that anything was paid. The recompute three statements below -- the
                 * only thing that carries this column into `orders.final_price` -- is gated on
                 * `$targetStatus === STATE_REFUNDED`, and this write was not. So the gate is now
                 * the one its own neighbour already used, which is what makes `GAP-1101`'s
                 * comment above true of a REFUNDED order rather than of a refundable one.
                 *
                 * WHY IT MATTERS, MEASURED (the full chain is on
                 * `RefundSettlementColumnWriteGateTest`): `RefundDriverRegistry::DRIVERS` is
                 * empty, so `settlementStatusFor()` answers `Accept` for every ONLINE payment
                 * type -- approved, no money moved, no settlement recorded -- and this write
                 * fired anyway. On the canonical 500/20/20 order, policy ON, whole order back,
                 * `payment_type = stripe`, box ticked: 540.00 recorded, status `Accept`,
                 * `orders.delivery_price` **20.00 -> 0.00** with nothing having left the
                 * business. That is `J1`'s *"do not apply retrospective financial changes"* with
                 * no money behind it.
                 *
                 * AND IT DEFEATED `GAP-1117`'S FIX THROUGH THE COLUMN, WHICH IS THE HALF THAT
                 * REACHED A RECORDED PAYOUT. That fix hands `howTheTaxWasCharged()` the
                 * order's RECORDED shipping (`orders.delivery_price`) instead of the
                 * policy-narrowed component, precisely so a shipping policy cannot narrow the
                 * tax question. It reads the COLUMN -- which this write had zeroed, so the
                 * narrowing arrived persistently and the fix read the narrowed value anyway. A
                 * second click (admitted: `illegalTransition()` is bypassed when the honest
                 * target EQUALS the current state, and the screen's success handler only hides
                 * the button on `Refunded`) then measured `excess = cents(500 + 0 + 20) -
                 * cents(540) = -2000`, matching neither `coupon` nor `coupon + tax`, so
                 * `charge_does_not_decompose`, the tax completion withheld, and
                 * `order_refunds.refund_amount` overwritten **540.00 -> 520.00** on an order
                 * whose customer is owed 540.00.
                 *
                 * NO SETTLED PAYOUT MOVES. For an OFFLINE type both the old and the new
                 * condition are satisfied, so every refund that has ever actually settled
                 * zeroes the column exactly as before -- asserted as the control, because a
                 * gate that stopped THAT write would be `J1`'s *"never deduct shipping twice"*
                 * broken in the other direction.
                 *
                 * ONE RESIDUAL, STATED BECAUSE THIS GATE CREATES IT. On an ONLINE order the
                 * shipping box is still offered (the ceiling grants the shipping, so it is
                 * payable) and ticking it now moves NO column -- the figure grows and is
                 * recorded, and `orders.delivery_price` stands until something settles. That is
                 * the honest state: the box's effect is on what is REFUNDED, and the column is a
                 * bookkeeping consequence of SETTLEMENT. Narrowing the box by payment type
                 * instead would withhold a payable component from an online order, which is the
                 * opposite error -- so the box is left alone and the residual is written down.
                 */
                if ($theShippingColumnWillBeZeroed) {
                    $order['delivery_price'] = 0.0;
                    $order->save();
                }

                /*
                 * OWNER DECISION D3 -- THE FINANCIAL ADJUSTMENT HAPPENS HERE, AND ONLY HERE.
                 * P1-ORD-11.
                 *
                 * "Track approval, execution and financial adjustment separately. Adjust only on
                 * reliable execution." The storefront request used to write `final_price` and
                 * `product_price` the moment a shopper submitted -- refund still `Processing`, no
                 * merchant having acted, recorded revenue already reduced. It no longer does
                 * (AccountProfileController::order_refund_request), so the adjustment lands here.
                 *
                 * ONLY ON `Refunded`, WHICH IS WHAT MAKES THIS "RELIABLE EXECUTION". `$targetStatus`
                 * comes from `RefundIntegrityService::resolveRefundStatus()`, which returns
                 * `Accept` -- approved, NOT settled -- for an online gateway payment, because no
                 * gateway refund driver exists anywhere in this platform. So an unsettled refund
                 * leaves the order's totals whole, and only an offline type (the merchant hands the
                 * cash back themselves, out of band) reaches this branch. That is the same
                 * principle D2 states for gateways: no verified settlement, no paid ledger entry.
                 *
                 * COMPUTED FROM THE ORDER'S OWN LINES, not from anything the request posted. The
                 * lines already carry what was returned -- the storefront request reduced `qty` and
                 * wrote the `refunded_qty` counter, which it must keep doing because
                 * `RefundStock`'s clamp is null-permissive without it (P1-ORD-14). So the
                 * adjustment is a recomputation of a figure the order already implies, which is why
                 * it needs no new stored state and is safe to apply once.
                 *
                 * FLOORED AT ZERO. A FIXED coupon is not prorated when lines are refunded, so a
                 * coupon larger than the remaining line total drove `final_price` NEGATIVE
                 * (measured on this task: coupon 450, lines 500, every unit refunded ->
                 * final_price -410). The floor stops a negative total being recorded; PRORATING the
                 * coupon is a revenue-reporting decision and is recorded as remaining, not guessed
                 * at here.
                 *
                 * IDEMPOTENT BY THE GUARD ABOVE. `Refunded` is terminal in LEGAL_TRANSITIONS, and
                 * the terminal-state check at the top of this method refuses a second payout, so
                 * this cannot run twice for one refund.
                 */
                if ($targetStatus === self::STATE_REFUNDED) {
                    $lines = json_decode((string) $order->product_json, true);

                    if (is_array($lines)) {
                        $lineTotal = 0.0;

                        foreach ($lines as $line) {
                            if (is_array($line) && isset($line['final_price']) && is_numeric($line['final_price'])) {
                                $lineTotal += (float) $line['final_price'];
                            }
                        }

                        /*
                         * J39-c -- A FULLY REFUNDED ORDER NO LONGER KEEPS ITS TAX IN ITS TOTAL.
                         * =============================================================================
                         *
                         * OWNER DECISION, 2026-11-30 (batch five), verbatim: **"Drop tax from the
                         * recomputation on a full refund."**
                         *
                         * MEASURED BEFORE THIS LINE: the platform paid out 540.00 and left
                         * `orders.final_price` at **40.00** -- exactly delivery + tax -- because
                         * this sum added `tax_price` back after every line had been emptied. The
                         * tax half of that residual DOUBLED with the tax ruling, because the
                         * platform now pays the tax out and still recorded it as revenue.
                         *
                         * `orders.final_price` IS READ AS REVENUE, which is why this is not
                         * cosmetic. Found by reading the tree rather than assumed:
                         * `Support\Metrics\GrossMerchandiseValue` (`SUM(orders.final_price)`),
                         * `Support\Metrics\PlatformAnalyticsFigures` (the same sum across every
                         * store), `Support\Metrics\Metric`'s money-column map,
                         * `Support\Metrics\CustomerLedgerMoney`, `Support\TopSellersByRevenue`,
                         * `Customer::total_spend()`, `ActivityLog::totalspend()`,
                         * `CustomerDataTable`, `OrderDataTable`, `OrderExport`,
                         * `CodCollectionService` (the cash a driver is owed) and `ReportController`.
                         * Every one of them was counting the tax of an order the platform had
                         * refunded in full.
                         *
                         * THE SHIPPING HALF OF THE SAME RESIDUAL STAYS, by the decision's own
                         * wording, so a fully refunded order's total is its delivery charge minus
                         * its coupon. Widening this to the shipping would be engineering writing a
                         * money rule, which is the boundary J39 exists on;
                         * `RefundSettlementCarriesTheTaxTest::test_the_shipping_half_of_the_residual_is_left_exactly_as_it_was`
                         * asserts it stays rather than leaving it to be noticed.
                         *
                         * SCOPED BY THE CEILING'S OWN PREDICATE. `whole_order_returned` is read
                         * from `$entitlement` -- the same fact the shipping and tax arms of the
                         * ceiling ride on -- so a PARTIAL refund still recomputes WITH the tax,
                         * which is correct: the customer keeps taxed goods.
                         *
                         * THE RECORDED TAX COLUMN IS NOT TOUCHED. P1-INV-15 (C) stopped
                         * `product_return()` zeroing `orders.tax_price`, and the refund ceiling
                         * READS that column as the original recorded amount. Dropping the tax from
                         * the TOTAL must never become zeroing the tax itself.
                         */
                        $taxInTheTotal = ($entitlement['whole_order_returned'] ?? false)
                            ? 0.0
                            : (float) $order->tax_price;

                        $grandTotal = ($lineTotal + (float) $order->delivery_price + $taxInTheTotal)
                            - (float) $order->coupon_price;

                        $order->product_price = $lineTotal;
                        $order->final_price = max(0.0, $grandTotal);
                        /*
                         * `P01-C1` limb 1 -- THE SETTLEMENT WRITER DERIVES ITS TOTAL THROUGH THE SEAM.
                         * =============================================================================
                         *
                         * WARN-ONLY, for the reason the twin call in `CancelRefundStatus()` states:
                         * refusing a settled refund is a material financial change and the cutover is
                         * `P1-ORD-02` criterion 1, the owner's. Nothing here moves a figure.
                         *
                         * `$taxInTheTotal` AND NOT `$order->tax_price`, WHICH IS THE WHOLE CARE IN THIS
                         * CALL. On a whole-order return `J39-c` drops the tax from the recomputation
                         * while `P1-INV-15` (C) deliberately LEAVES `orders.tax_price` at the original
                         * recorded amount, because the refund ceiling reads that column as what was
                         * charged. So the stored row does NOT reconcile against its own tax column
                         * after a full refund, BY DESIGN -- passing `$order->tax_price` here would
                         * report that designed divergence as a mismatch on every full refund, which is
                         * exactly the false disagreement this limb was told not to manufacture. The
                         * four values below are the ones `$grandTotal` was actually built from, so the
                         * question asked is this writer's own arithmetic.
                         *
                         * WHAT IT THEREFORE REPORTS is the `max(0.0, ...)` floor: a FIXED coupon larger
                         * than the lines that remain drives `$grandTotal` negative and the floor writes
                         * 0.00 instead (the measured case in the block above -- coupon 450, lines 500,
                         * every unit refunded, `final_price` -410). That floor is deliberate and
                         * prorating the coupon is a revenue-reporting decision nobody has taken, so the
                         * honest claim is that the persisted total is NOT the sum of its components
                         * there; this call is what says so instead of leaving it silent.
                         *
                         * The site is a literal because this write is inside the transaction's
                         * closure above -- measured on PHP 8.3.6, `__METHOD__` is `{closure}` there.
                         */
                        (new \App\Services\OrderTotalReconciler())->warnIfInconsistent(
                            [
                                'product_price' => $lineTotal,
                                'tax_price' => $taxInTheTotal,
                                'delivery_price' => $order->delivery_price,
                                'coupon_price' => $order->coupon_price,
                            ],
                            $order->final_price,
                            self::class . '::RefundAmonut'
                        );
                        $order->save();
                    } else {
                        // The column is free text and can be unparseable. Refusing to guess is the
                        // only safe move for a money column: the payout is still recorded below, and
                        // the order's totals stay as they are rather than becoming a number derived
                        // from nothing.
                        \Log::warning('Refund settled but the order totals were left unchanged: product_json is unparseable', [
                            'refund_id' => $order_refund->id,
                            'order_id' => $order->id,
                        ]);
                    }
                }

                $order_refund->update([
                    'refund_status' => $targetStatus,
                    'refund_amount' => $amount
                ]);

                /*
                 * P4-F127 -- A COMPLETED REFUND MOVES THE MERCHANT'S ENTITLEMENT. A REQUEST DOES NOT.
                 * =====================================================================================
                 *
                 * MEASURED BEFORE THIS LINE: this controller is 1218 lines and contained ZERO
                 * functional references to `payment_status`, `StoreWallet` or
                 * `OrderFinancialService`. A fully refunded order kept `orders.payment_status =
                 * 'Paid'`, kept its `store_order_financials` row at `paid`, and kept the merchant's
                 * wallet credit. `order_refunds.refund_status` was the only record that money had
                 * come back, and nothing financial read it.
                 *
                 * `store_order_financials.payment_status` has carried 'refunded' in its production
                 * enum the whole time and nothing in the codebase could reach it. Now one thing can.
                 *
                 * THE GATE IS `$targetStatus === STATE_REFUNDED`, AND THAT IS THE WHOLE POLICY.
                 * **THE PARAGRAPH THAT STOOD HERE IS NOW FALSE IN ITS LAST SENTENCE AND IS QUOTED
                 * RATHER THAN DELETED, BECAUSE IT RECORDS WHY THIS GATE WAS SAFE TO HANG A LEDGER
                 * REVERSAL ON.** It said: *"`resolveRefundStatus()` is the only producer of that
                 * value and returns it ONLY for an OFFLINE payment type. Every online gateway
                 * resolves to 'Accept' ... and the Accept -> Refunded edge is unreachable by
                 * construction, because `hasGatewayRefundDriver()` answers `false` for every type
                 * ... No refund request has ever left this server."*
                 *
                 * SINCE `P04-P6-05` (2026-12-06) A REFUND REQUEST CAN LEAVE THIS SERVER, for one
                 * gateway: Stripe. So the Accept -> Refunded edge IS reachable for an online type,
                 * and it is reachable only through the provider's own confirmed answer --
                 * `settlementStatusFor()`'s four conditions, of which condition 1 cannot be met
                 * without `RefundOutcome::settled()`, which cannot be constructed without the
                 * provider's reference. The gate is therefore unchanged in what it MEANS (this
                 * money has gone back) and changed in how it can be reached, which is exactly the
                 * direction the paragraph's own last clause anticipated.
                 *
                 * THE REVERSAL STILL INHERITS THAT TRANSITION'S EVIDENCE, which is the sentence
                 * below and the reason nothing here needed rewriting: a settled Stripe refund has
                 * STRONGER evidence than the offline arm it was written for, because a provider
                 * named it.
                 *
                 * So the owner's "do not call a gateway refund complete without provider confirmation
                 * or independently evidenced manual settlement" holds here for a blunt reason, and
                 * this change does not pretend otherwise: it hangs the reversal on the one transition
                 * that already asserts completion, and inherits that transition's own evidence.
                 *
                 * INSIDE THIS TRANSACTION ON PURPOSE. If the refund row's write rolls back, the
                 * entitlement must roll back with it -- a reversal recorded against a refund that did
                 * not persist is worse than neither.
                 *
                 * IDEMPOTENT, so a duplicate refund notification cannot debit twice: the reversal
                 * re-reads the financial row under `lockForUpdate()` and returns without moving
                 * anything once that row is already `cancelled` or `refunded`. Cancel-then-refund and
                 * refund-then-cancel therefore both net to ONE reversal, and both orders are tested.
                 *
                 * `reverse()` and NOT `reverseOrLog()`: this call is already inside a transaction the
                 * caller rolls back on any throw, and that is the correct direction here. A
                 * cancellation must survive a ledger fault because the goods and the customer depend
                 * on it; a REFUND payout record that cannot move the entitlement should not be
                 * recorded as a completed refund at all.
                 *
                 * PARTIAL REFUNDS ARE NOT TOUCHED. `$amount` can be smaller than the order total, and
                 * the reversal still takes back the whole credited amount -- which is correct ONLY
                 * because `docs/finance/P4-F127-PARTIAL-REFUND-CAPABILITY.md` determines the ledger
                 * cannot represent a partial refund safely and that mutation stays BLOCKED. If that
                 * ever changes, this line is one of the places that has to change with it.
                 */
                if ($targetStatus === self::STATE_REFUNDED) {
                    app(\App\Services\OrderEntitlementReversal::class)->reverse(
                        $order,
                        \App\Services\OrderEntitlementReversal::REASON_REFUNDED,
                        'refund settled'
                    );
                }

                return true;
            }, $order, $order_refund);
        } catch (\Throwable $e) {
            \Log::error('Refund payout record rolled back', [
                'refund_id' => $order_refund->id,
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);

            if ($gatewayActed) {
                \Log::critical('A refund the gateway has paid could not be recorded; the order still shows it as open', [
                    'refund_id' => $order_refund->id,
                    'order_id' => $order->id,
                    'amount' => $amount,
                    'gateway_state' => $gatewayRefund['outcome']->state,
                ]);

                return $this->refundDenied('The payment gateway has returned the money, but it could not be recorded here. Do not refund it again: check the payment gateway and ask support to record it.', 500);
            }

            return $this->refundDenied('The refund could not be recorded. Nothing was changed.', 500);
        } finally {
            $payout->release();
        }

        if (! $recorded) {
            return $this->refundJustMoved();
        }

        /*
         * P4-F087: who paid it out, with the figure.
         *
         * `settled` is the action name whatever `$targetStatus` came back as, and the row carries
         * the status, so an operator reading the log can tell the OFFLINE payout (`Refunded`,
         * money handed back out of band) from the online approval (`Accept`). The parenthesis here
         * used to read *"no gateway driver exists so nothing left this server"*, which `P04-P6-05`
         * made false for the gateways that have a rail: an `Accept` on a rail-bearing gateway now
         * means the provider was asked and did not confirm, and `gateway_refund_state` below is the
         * key that tells the two apart. Recording the figure matters more here than
         * anywhere else in this controller: `$amount` is what the merchant typed, capped
         * server-side against the order total, and `capped` says whether the cap bit.
         */
        $this->recordRefundAction('refund.settled', $order_refund, [
            'refund_amount' => $amount,
            'requested_amount' => $request->refund_amount,
            'capped' => (bool) $capped['capped'],
            /* J39: WHICH ceiling applied, so a capped payout is reconstructible from the audit row
               alone. `limit` without `basis` cannot be told apart from an order total. */
            'cap_basis' => (string) $entitlement['basis'],
            'cap_limit' => (float) $entitlement['limit'],
            /* J39-a: the SERVER moved the figure, so the row has to say by how much -- otherwise a
               payout 20.00 larger than the request cannot be told from a merchant who typed the
               larger number. J39-b: and WHICH bound applied, because `paid_amount` and the
               historical `final_price` fallback are different amounts of evidence that any money
               arrived at all. */
            'tax_added' => (float) ($capped['tax_added'] ?? 0),
            /*
             * `J49-A`, 2026-12-03 -- *"Distinguish the requested payout from the tax-exclusive
             * refund basis."* `requested_amount` above is what the merchant posted and
             * `refund_amount` what was paid; neither says what the tax share was computed
             * AGAINST, and without it a `tax_added` of 4.00 on a 100.00 payout cannot be told
             * from a 4.00 flat fee. Recorded from the figure the service actually used, not
             * re-derived here, so the row and the payout cannot disagree.
             */
            'tax_basis' => (float) ($capped['tax_basis'] ?? 0),
            /*
             * CONDITION 2 OF THE THIRD INDEPENDENT FINANCIAL REVIEW -- `tax_added = 0` MEANT TWO
             * OPPOSITE THINGS AND THE ROW COULD NOT SAY WHICH.
             *
             * A whole-order return whose tax is WITHHELD (`tax_already_inside_the_lines`, or
             * `charge_does_not_decompose`) records `tax_added = 0`. So does an order with no tax
             * at all. From `audit_logs` alone -- the durable financial record -- a deliberate
             * withholding and a zero-rated order were byte-identical, and the only statement of
             * which was an `info`/`warning` line that `F12` establishes the observability census
             * cannot see (`SecurityLogInventoryTest::LEVELS` is `['critical', 'warning']`).
             *
             * One existing key, no behaviour and no figure changed:
             * `RefundIntegrityService::refundEntitlementLimit()` always populates `charge_shape`
             * (`RefundTaxEntitlementTest::test_every_entitlement_says_how_the_tax_was_charged`), so
             * this records a fact already established rather than deriving a new one here. Pinned
             * in BOTH directions, and on the two shapes DISAGREEING, by
             * `RefundSettlementCarriesTheTaxTest::test_the_settled_audit_row_says_how_the_tax_was_charged`
             * -- a constant in this slot would satisfy either half alone.
             */
            'charge_shape' => (string) ($entitlement['charge_shape'] ?? ''),
            'cap_bound' => (string) ($entitlement['bound'] ?? ''),
            'bound_amount' => (float) ($entitlement['bound_amount'] ?? 0),
            /*
             * `GAP-1221` -- THIS RECORDED THE BOX THE MERCHANT TICKED AND CLAIMED TO RECORD THE
             * COLUMN THAT WAS WRITTEN.
             *
             * It read `$request->isTrendingChecked == 'true'`, a one-term re-derivation of the
             * write's conjunction, so the two disagreed whenever the flag was ticked and the
             * write did not fire. MEASURED on a PARTIALLY returned order -- reachable, because
             * `refund_details.blade.php` rendered the box from the store's policy and the plan's
             * shipping method and looked at the return state not at all: settled 300.00,
             * `orders.delivery_price` correctly untouched at 20.00, and `audit_logs.new_values`
             * recording `shipping_zeroed: true` for a column nothing had written. A false
             * statement in a durable financial record is worse than an absent one, because the
             * row is what an operator reconstructs a payout from.
             *
             * It is now the write's OWN expression, computed once above the transaction, so the
             * two cannot drift again. The row exists only when the transaction committed, so a
             * `true` here is a column that really was written.
             */
            'shipping_zeroed' => $theShippingColumnWillBeZeroed,
            /*
             * `P04-P6-05` -- WHAT THE GATEWAY SAID, IN THE DURABLE RECORD AND NOT ONLY IN A LOG.
             *
             * The audit row is *"what an operator reconstructs a payout from"* (the paragraph
             * above), and from 2026-12-06 a payout can involve a provider. Four distinct facts
             * reach this slot and each sends a reader somewhere different: `settled` (the money
             * went back and the provider named it), `pending` (accepted, unconfirmed -- and this
             * platform has no refund webhook, so the dashboard is the only place to finish the
             * story), `rejected` (the provider said no), `unavailable` (**the money may or may not
             * have moved**), and `none` for a gateway with no rail -- which gateways those are is
             * `RefundDriverRegistry::paymentTypes()`'s answer and not a figure written here, this
             * sentence having said "every gateway but one" for the few hours between the first
             * rail and the second. `none` was the only possibility before this change.
             *
             * THE PROVIDER'S REFERENCE IS NOT IN THIS ROW. A settled refund's `re_...` is recorded
             * in `order_gateway_references` under `GatewayRefundExecutor::REFUND_GATEWAY`, bound to
             * the order -- the platform's one durable record of what a gateway said -- and
             * duplicating it here would be a second statement about one fact, which is the defect
             * `GAP-1221` was.
             */
            'gateway_refund_state' => (string) ($gatewayRefund['outcome']->state ?? 'none'),
        ], $currentStatus);

        // The message now reports what was actually stored. Silently storing a
        // capped figure, or reporting a settlement that did not occur, is the
        // defect -- so both are surfaced to the merchant rather than logged and
        // hidden.
        /*
         * `P04-P6-05` -- FOUR SENTENCES, BECAUSE THERE ARE NOW FOUR THINGS THAT CAN HAVE HAPPENED.
         *
         * The second arm used to be the only one: *"Refund approved. No gateway refund was issued,
         * so the money has not been returned yet."* That is still EXACTLY true for every gateway
         * with no rail, which is every one the registry does not name, and it is kept verbatim for
         * them. **THIS SENTENCE SAID "EVERY ONE BUT STRIPE" AND WAS STALE WITHIN THE DAY**, when
         * the Braintree rail landed -- which is why it now cites
         * `RefundDriverRegistry::paymentTypes()` as the authority instead of listing the rails
         * here, the same rule this project applies to duplicated figures. With a rail, three
         * further answers are possible and they are not interchangeable: the provider
         * accepted and has not confirmed, the provider refused, or the provider could not be
         * reached -- and in the last case *"the money may or may not have moved"*, which is
         * `RefundOutcome::UNAVAILABLE`'s whole meaning and the one state a merchant must not read
         * as "nothing happened".
         *
         * THE PROVIDER'S OWN WORDING IS NOT INTERPOLATED, deliberately. `$outcome->reason` is
         * English prose built from what the provider said; putting it in a merchant's flash would be
         * untranslatable as one key, and on a provider exception it can carry request detail. The
         * STATE is what the merchant acts on, each state has its own translated sentence, and the
         * reason is in the log line `GatewayRefundExecutor::settle()` writes -- where an operator
         * reconciles from. This is the `GAP-316` rule (name the cause, not a number) applied to a
         * cause that comes from outside this server.
         */
        $message = $targetStatus === self::STATE_REFUNDED
            ? __('Refund Amount successfully!')
            : match ($gatewayRefund['outcome']?->state) {
                \App\Services\Payments\Refunds\RefundOutcome::PENDING
                    => __('Refund approved, and the payment gateway has accepted it without confirming it yet. It stays approved rather than refunded until the gateway confirms the money has gone back.'),
                \App\Services\Payments\Refunds\RefundOutcome::REJECTED
                    => __('Refund approved, but the payment gateway refused to return the money, so nothing has gone back to the customer yet.'),
                \App\Services\Payments\Refunds\RefundOutcome::UNAVAILABLE
                    => __('Refund approved, but the payment gateway could not be asked to return the money, so it is not recorded as refunded. Check the gateway before trying again.'),
                default
                    => __('Refund approved. No gateway refund was issued, so the money has not been returned yet.'),
            };

        /*
         * J39-a -- A PAYOUT THAT GREW SERVER-SIDE MUST SAY SO.
         *
         * The merchant posted one figure and a larger one left the business. Silently storing a
         * CAPPED figure was the defect J39 fixed; silently storing a COMPLETED one is the same
         * defect with the sign reversed, and this is the merchant's only report of it on this
         * screen besides the breakdown the screen now renders.
         *
         * REWORDED 2026-12-03 FOR `J49-A`, AND THE OLD SENTENCE WOULD HAVE OVER-STATED AN
         * ORDINARY PAYOUT. It said *"the tax recorded on this order was added, so a FULL REFUND
         * returns the tax the customer paid"*, which was true while every whole-order return was
         * completed with the ENTIRE recorded tax. The owner ruled that a partial payout receives
         * only its own share, and `F5`/`F6` of the third independent financial review then
         * established that a partial payout needs no crafted request to arrive -- so the sentence
         * would have claimed a full tax refund beside a payout carrying a fraction of it. The new
         * wording is true of both arms and still says a figure grew server-side, which is the
         * whole purpose of the sentence.
         */
        if (($capped['tax_added'] ?? 0) > 0) {
            $message .= ' ' . __('The tax on the amount refunded was added, so the customer gets back the tax they paid on it.');
        }

        /*
         * J39 -- THE CAP REPORTS WHAT IT WAS REDUCED **TO**.
         *
         * One sentence said "reduced to the order total" whatever the ceiling was. Under the
         * owner's ruling that sentence is false for every refund whose ceiling is the goods, which
         * is now the ordinary case -- and a merchant who is told the wrong ceiling tries a figure
         * that is refused again, which is exactly the GAP-316 failure mode one branch above.
         *
         * TRANSLATION -- AND THIS CLAIM WAS STALE, WHICH IS WHY IT NOW NAMES WHAT HOLDS IT.
         * It said *"all FIVE arms go through `__()` and NONE has an `ar.json` entry -- measured by
         * grep over `resources/lang/ar.json` on 2026-11-30"*, and by then it was FALSE: the tax
         * ruling's own commit had added Arabic for these sentences. Re-measured: all five arms go
         * through `__()`, they produce SIX sentences (the paid-bound arm branches in two), and
         * **every one of the six has an entry in both `ar.json` and `en.json`.** A comment is not
         * a measurement -- the symmetry is held by
         * `TranslationFileIntegrityTest::test_arabic_declares_no_key_english_has_dropped` and
         * `ArabicInventoryRatchetTest`, and the count of ARMS is the one a reader can see below.
         * (This also said "all three" before the tax ruling added two arms. Twice wrong in the
         * same comment is the argument for naming the ratchet instead of the grep.)
         */
        if ($capped['capped']) {
            $message .= ' ' . __(match ($entitlement['basis']) {
                /* The owner's tax ruling of 2026-11-30 adds the first two arms. Both are new
                   FACTS about the ceiling, not decorations on the old sentence: "the returned
                   goods plus the shipping charged" is now false for a whole-order return of a
                   taxed order, and "the order total" is false for one the recorded charge bound. */
                \App\Services\RefundIntegrityService::BASIS_GOODS_SHIPPING_AND_TAX
                    => 'The amount was reduced to the value of the returned goods, the shipping charged and the tax paid.',
                /*
                 * `GAP-1222` -- THE SIXTH BASIS HAD NO ARM, SO THE MERCHANT WAS TOLD THE WRONG
                 * CEILING BY THE `default`.
                 *
                 * `GAP-1100` introduced `BASIS_GOODS_AND_TAX` at `refundEntitlementLimit()`'s
                 * `elseif ($tax > 0)` arm -- a whole-order return in a store whose own disclosed
                 * policy withholds the shipping -- and wrote it at ONE site, read NOWHERE. The
                 * `match` below it grew no arm, so the state fell to *"reduced to the order
                 * total"*. MEASURED: policy OFF, canonical 500/20/20 order, whole order back,
                 * 540.00 posted -> ceiling **520.00**, order total **540.00**, and the sentence
                 * named the 540.00. That is `GAP-316` exactly -- the merchant retries against the
                 * figure the sentence named and is refused identically -- and it is reachable
                 * without a crafted POST, because the figure the screen posts is the shopper's own
                 * `product_refund_price` cell.
                 */
                \App\Services\RefundIntegrityService::BASIS_GOODS_AND_TAX
                    => 'The amount was reduced to the value of the returned goods plus the tax paid.',
                /*
                 * J39-b SPLITS THIS ARM IN TWO, because the bound is no longer always the order's
                 * total: it is `store_order_financials.paid_amount` when a ledger row exists, and
                 * the order's recorded total only for the historical shapes with no such row. One
                 * sentence covering both would be false for whichever the merchant actually hit,
                 * which is the GAP-316 failure mode this `match` exists to avoid. The original
                 * sentence is KEPT for the fallback it is still true for rather than replaced.
                 */
                /*
                 * `GAP-1223` SPLITS IT AGAIN, BECAUSE `GAP-1103` ADDED A FIFTH SOURCE TO THAT
                 * COLUMN AND THIS BRANCH HAD TWO.
                 *
                 * The `else` above was written for the historical shapes with no ledger row
                 * (`BOUND_ORDER_TOTAL` and its three siblings), where *"the total recorded for this
                 * order"* IS the bound. After a prior settled refund the source is
                 * `BOUND_LESS_PRIOR_SETTLEMENTS`, which is neither -- and the sentence was then
                 * false twice over: the amount was reduced to what was paid LESS what has already
                 * gone back, and the order's recorded total is not the bound at all. MEASURED on
                 * the canonical 540.00 order after a 120.00 settlement: ceiling 420.00, merchant
                 * told it had been reduced to a "recorded total" of 540.00.
                 *
                 * THE REMEDY IS WHAT MAKES THIS WORTH A THIRD SENTENCE RATHER THAN A JOIN. For the
                 * other two the merchant can act on the figure named (record the payment, record
                 * the total); here there is nothing to fix and the fact is simply that the rest of
                 * the money has already been returned -- which they can verify against the order's
                 * own refunds. `GAP-316`'s rule is that the sentence names the cause, and
                 * `GAP-1103`'s own refusal branch above already applies it to the NIL case.
                 */
                \App\Services\RefundIntegrityService::BASIS_AMOUNT_PAID
                    => match ((string) ($entitlement['bound'] ?? '')) {
                        \App\Services\RefundIntegrityService::BOUND_PAID_AMOUNT
                            => 'The amount was reduced to what this order records as paid, which is the most that can be refunded.',
                        \App\Services\RefundIntegrityService::BOUND_LESS_PRIOR_SETTLEMENTS
                            => 'The amount was reduced to what this order records as paid, less the refunds already settled against it.',
                        default
                            => 'The amount was reduced to the total recorded for this order, which is the most that can be refunded.',
                    },
                \App\Services\RefundIntegrityService::BASIS_GOODS_AND_SHIPPING
                    => 'The amount was reduced to the value of the returned goods plus the shipping charged.',
                \App\Services\RefundIntegrityService::BASIS_GOODS
                    => 'The amount was reduced to the value of the returned goods.',
                default
                    => 'The amount was reduced to the order total.',
            });
        }

        return response()->json([
            'status' => $targetStatus,
            'amount' => $amount,
            'capped' => $capped['capped'],
            'message' => $message
        ]);
    }
    /**
     * `J334` — RECORD A COMPENSATING CORRECTION AGAINST A REFUND RECORD. Owner ruling, 2026-12-03.
     *
     * THE RULING ASKS FOR TWO THINGS AND THIS IS THE SECOND. Ordinary deletion of a financial
     * refund record is prohibited for merchants, staff and platform operators
     * ({@see \App\Http\Middleware\BulkDeleteTenantGuard::FINANCIAL_RECORDS}); in its place,
     * *"a restricted, audited correction mechanism that annotates or corrects through explicit
     * compensating events rather than deleting evidence"*.
     *
     * WHAT IT CHANGES IN THE WORLD: one row in `audit_logs` and nothing else. The record, its
     * status, its amount, its line breakdown and both its timestamps are left exactly as they
     * were — a rewritten `updated_at` alone would make a settled refund look re-settled — and the
     * record stays visible to every reader of `order_refunds`, which is the owner's explicit
     * constraint: *"do not introduce soft-delete or archive behaviour that removes records from the
     * duplicate-payment check."* {@see \App\Services\RefundRecordCorrection} carries the reasoning
     * and the measurement.
     *
     * IT DOES NOT RESTORE REFUND ELIGIBILITY, deliberately. The storefront's one-row-per-order
     * `exists()` is what makes a second payout on an order unreachable, while
     * `store_order_financials.paid_amount` is preserved by design (`P4-F124`) so the entitlement
     * ceiling would not shrink to stop one. A correction that re-opened the order would be the
     * forbidden behaviour under a different name.
     *
     * ── THREE THINGS IN THE ORDER BELOW, EACH FOR A RECORDED REASON ──────────────────────────────
     *
     * THE PRINCIPAL IS RESOLVED ON THE `web` GUARD EXPLICITLY, AND THE SAME OBJECT IS AUTHORISED
     * AND RECORDED. `auth()->user()` reads the DEFAULT guard, which `CustomAuth` can leave set to
     * `customers` or `deliveryboy`; a door that authorised one reading and attributed another could
     * write a `customers` id into a column that means a `users` row, or authorise a principal it
     * does not name. So the principal is read once, as a `User`, and handed to both
     * `canManageRefunds()` and the audit write. A non-`User` is refused rather than attributed null.
     *
     * AUTHORIZATION IS `canManageRefunds()`, WHICH IS OPERATOR-FIRST. `permissions_as_gates` is
     * false in this application and there is no super-admin bypass, so `isAbleTo()` alone REFUSES
     * the platform operator — and an operator with no correction path at all was one of the three
     * reasons `J334` was escalated rather than landed. That helper is also the one place the six
     * refund doors ask this question; a second copy here would be a second thing to drift.
     *
     * THE TARGET COMES FROM THE ROUTE, NOT FROM THE BODY. `$id` is a METHOD ARGUMENT, so it reads
     * the route parameter and a posted `id` key cannot change it — `Request::__get` resolves
     * `all()` before route parameters, which is the opposite answer and this codebase's recorded
     * trap. `findRefundInCurrentStore()` then parses it with `FILTER_VALIDATE_INT` and applies the
     * tenant predicate, and answers 404 rather than 403 so the refusal does not confirm that an id
     * exists in some other store.
     *
     * THE WRITE FAILING IS A REFUSAL, NOT A SWALLOWED FAULT — and that is the one place this door
     * differs from `recordRefundAction()`. There, the audit insert describes a commit that has
     * already happened, so a throw is caught and the action stands. Here the audit row IS the
     * operation: if it does not land, nothing happened, there is no half-written state, and
     * answering 200 would tell a merchant their correction was recorded when it was not. The log
     * line is `error` rather than `warning` or `critical`, which keeps it out of
     * `docs/security/P01-OBSERVABILITY-INVENTORY.md`'s declared set: it is a recording fault, not
     * a control firing.
     *
     * @param  Request  $request  carrying `reason`, the stated cause
     * @param  mixed  $id  the refund record's id, from the ROUTE
     */
    public function recordCorrection(Request $request, $id)
    {
        $actor = auth('web')->user();

        if (! $actor instanceof \App\Models\User || ! $this->canManageRefunds($actor)) {
            return $this->refundDenied('Permission denied.', 403);
        }

        $refund = $this->findRefundInCurrentStore($id);

        if (! $refund) {
            return $this->refundDenied('Refund request not found.', 404);
        }

        $corrections = new \App\Services\RefundRecordCorrection();

        $reason = $corrections->normaliseReason($request->input('reason'));

        if ($reason === null) {
            return $this->refundDenied('A correction must state its reason.', 422);
        }

        try {
            $event = $corrections->record($refund, $reason, $actor);
        } catch (\Throwable $e) {
            \Log::error('A refund record correction could not be recorded; nothing was changed', [
                'refund_id' => $refund->id ?? null,
                'order_id' => $refund->order_id ?? null,
                'error' => $e->getMessage(),
            ]);

            return $this->refundDenied('The correction could not be recorded.', 500);
        }

        return response()->json([
            'correction_id' => (int) $event->id,
            'refund_status' => $refund->refund_status,
            'message' => __('The correction was recorded. The refund record itself is unchanged.'),
        ]);
    }
}
