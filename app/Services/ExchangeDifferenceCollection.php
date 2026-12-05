<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Order;
use App\Models\User;
use App\Services\Payments\Collections\ExchangeCollectionOutcome;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * `J330` — THE COLLECTION RAIL FOR AN EXCHANGE DIFFERENCE THE CUSTOMER OWES.
 * =================================================================================================
 *
 * The owner's ruling of 2026-12-05, verbatim:
 *
 *   *"Approve option C as the product completion target. Build the actual collection rail for
 *   legitimate exchanges where the customer owes a difference. Do not indefinitely defer this
 *   original functionality. Use the existing approved payment architecture. Provide an explicit
 *   payment request and customer acceptance flow. Bind the amount, currency, exchange, original
 *   order, merchant and customer. Verify authoritative payment confirmation. Prevent duplicate
 *   collection and cross-tenant payment attribution. Until the difference is genuinely settled,
 *   display an honest pending-payment state. Do not treat an obligation as collected merely because
 *   it was recorded. Do not perform irreversible fulfilment or financial effects that depend on
 *   unpaid settlement. Preserve valid refund-difference workflows when the merchant owes the
 *   customer. Mandatory independent financial and security review."*
 *
 * **WHAT THIS REPLACES.** `OrderExchange`'s class docblock said, in terms, that *"THE COLLECTION
 * DIRECTION HAS NO PLATFORM RAIL AT ALL, AND THIS FILE SAYS SO INSTEAD OF PRETENDING"*, and that
 * *"nothing in this class can ever mark a collection settled"*. Both sentences were true and the
 * second is still true **of that class**: it has no code path to `SETTLEMENT_SETTLED` for the
 * collect direction, and the one door that reaches it is
 * {@see OrderExchange::settleCollectionFrom()}, which refuses anything but a genuine provider
 * confirmation carried by a type that cannot be built without one.
 *
 * The 2026-12-03 ruling on the same id (*"option A, within the existing explicit unsettled-record
 * semantics"*) is superseded and **not relaxed**: every clause of it survives here. An unsettled
 * difference is still never represented as settled, settlement still happens only through an
 * approved rail, and nothing fabricates a collection. What is added is the rail.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 * 1. INERT UNTIL THE MIGRATION RUNS, AND THAT IS THE FIRST THING EVERY DOOR ASKS
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * {@see mechanismIsAvailable()} is `Schema::hasTable('exchange_payment_requests')`, the shape
 * `CodSettlementRule::mechanismIsAvailable()` and `OrderExchange::available()` both use. The
 * migration is development-and-test only — production execution is the owner's decision and is not
 * authorised — so on any installation that has not run it **every door here refuses by name**, no
 * screen offers a control, and an exchange behaves exactly as it did before this file existed. The
 * feature is additive and cannot turn an outstanding migration into a refused merchant action.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 * 2. THE LIFECYCLE, AND WHY EACH TRANSITION IS WHERE IT IS
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 *
 *   `requested`  the MERCHANT asked. Nothing is owed differently than before and nothing is
 *                claimed: the row exists so the shopper can be told what the figure is, by whom,
 *                and against which goods — *"provide an explicit payment request"*.
 *   `accepted`   the CUSTOMER agreed to pay it. **Not payment.** The ruling separates the two
 *                deliberately, and so does the shopper's own screen.
 *   `settled`    a PROVIDER confirmed the money, and named it. The only state that means money
 *                moved, and the only one that moves `order_exchanges.settlement_state`.
 *   `declined`   the customer refused. Releases the exchange for a fresh quote.
 *   `cancelled`  the merchant withdrew it. Same release.
 *
 * `declined` and `cancelled` set `blocking_exchange_id` to NULL and `settled` does **not** — the
 * unique index then means *one live-or-paid request per exchange*, so a difference can be re-quoted
 * after a refusal and can never be collected twice. See the migration's docblock for the index.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 * 3. EVERY IDENTIFIER IS DERIVED, NOT TRUSTED — WHICH IS THIS CODEBASE'S MOST EXPENSIVE LESSON
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `CLAUDE.md` records **four separate defects** from a tenant predicate built out of caller-supplied
 * input, on the grounds that such a predicate *"only compares the caller's own two values"*. So:
 *
 *   * **the store** is the EXCHANGE row's, which is the ORDER's. Never a `$request->store_id`.
 *   * **the customer** is `orders.customer_id`. Never a `customer_id` from a form, and never
 *     `auth('customers')->id()` on the merchant doors.
 *   * **the amount and the currency** are the exchange row's `difference` and `currency_code`.
 *     Never a quoted figure, and never re-derived here — `OrderExchange` owns that arithmetic and a
 *     second answer to one question is the mistake its own §3 records.
 *   * **the exchange** is validated against the ORDER the caller was authorised for: both
 *     `original_order_id` and `store_id` must agree, so an exchange id from another tenant is a
 *     named refusal rather than a predicate.
 *
 * **AND THE CUSTOMER DOORS REFUSE A NON-CUSTOMER PRINCIPAL BY TYPE.** `app/Http/Middleware/CustomAuth.php`
 * logs a Sanctum token's owner into whichever guard matches the TOKENABLE CLASS, so a merchant's or
 * a driver's token passes it while `auth('customers')` stays null — the single most productive
 * defect pattern in this repository (five handlers in S16, twenty-six more in S19). A door that
 * accepted whatever principal it was handed would let a merchant accept their own customer's
 * obligation. {@see accept()} and {@see decline()} require `$principal instanceof Customer` and
 * then require it to be THE customer, and the test drives a merchant principal at them for exactly
 * that reason — a customer-token probe cannot test the trap.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 * 4. AUTHORISATION REUSES `OrderPolicy::updateStatus`, OPERATOR-FIRST, AND INVENTS NO PERMISSION
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The merchant doors ask the same gate `OrderExchange::record()` and `eligibilityFor()` ask. There
 * is no super-admin bypass in this application — operator status is a string comparison on
 * `users.type` and Laratrust's `permissions_as_gates` is false, so **`isAbleTo()` alone refuses the
 * platform operator** — and `OrderPolicy::allow()` tests `isPlatformAdmin` FIRST. A new permission
 * name would be a row no role holds, i.e. a permanent 403 until somebody seeded it, which is the
 * argument `OrderPolicy::recordCashCollection()` records for its own reuse.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 * 5. NO ELOQUENT MODEL, FOR THE THREE REASONS `OrderExchange` AND `ReturnInspection` GIVE
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 *
 *   1. Most models in `app/Models/` are `Cachable` (`CLAUDE.md`), and a money row served from
 *      before a write is worse than no row. This table's rows are read immediately after being
 *      written, on the very next request, by the screen that shows the shopper what they owe.
 *   2. `BelongsToStore` would register a `StoreScope` that adds **no predicate**, because
 *      `StoreScope::isActiveFor()` short-circuits for a model absent from `config/tenancy.php`'s
 *      `scoped_models` — while `getGlobalScopes()` would report one. That is the `Product`/`Category`
 *      trap verbatim, and a reader checking the wrong question would conclude this table was scoped.
 *   3. Joining `scoped_models` is a five-condition audit and a config decision outside this slice.
 *
 * So `store_id` is written out at **every** statement here, which is also why
 * `Feature\Tenancy\ServiceLayerRawQueryInventoryTest` counts them among the scoped statements.
 * **FIVE statements do not, and this said THREE until the census was run** — which is the figure
 * hazard `CLAUDE.md` records, arriving in the paragraph that was claiming the figure. The
 * measurement is `ServiceLayerRawQueryInventoryTest`'s own: **12 scoped, 5 store-less**, and all
 * five are declared by name in that file's `STORE_LESS_BY_DESIGN` with their reasons. They fall
 * into THREE arguments, which is what the wrong number was counting:
 *
 *   * **The two capture-reference checks in {@see confirm()} are table-wide BECAUSE THAT IS THE
 *     GUARD.** The question is *"does this reference belong to somebody else"*, so a `store_id`
 *     predicate would make each one MISS exactly the attack it exists to refuse — the inverted
 *     failure direction `UserDeletionSafety` records for its own store-less counts, where a scoped
 *     count lets a destructive delete through. Each is an `->exists()` on a reference the caller is
 *     presenting, and the only thing either can produce is a refusal.
 *   * **{@see liveRequestFor()} is keyed on the EXCHANGE, which has exactly one store**, and its
 *     caller has already validated that exchange against both the order row's `store_id` and the
 *     order id. It must match the platform-wide UNIQUE key on `blocking_exchange_id` exactly: a
 *     narrower read would answer "free" where the engine answers "taken", turning a refusal into
 *     an HTTP 500.
 *   * **The two reads keyed on the request's PRIMARY KEY resolve the subject before anything
 *     compares a tenant**, which is the shape `OrderExchange` and `GatewayReference` already use. A
 *     `store_id` predicate taken from the caller is not a tenant check — it compares the caller's
 *     own two values, the shape `CLAUDE.md` records four separate defects for. {@see confirm()}
 *     takes the store FROM THE ROW; {@see customerTransition()} carries `customer_id` from the
 *     authenticated `Customer`, which is globally unique and so bounds the row on its own, and
 *     compares `store_id` immediately afterwards. In both the AUTHORITY is the conditional UPDATE
 *     that follows, and it carries `store_id`.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 * 6. WHAT THIS CLASS DELIBERATELY DOES NOT DO
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 *
 *   * **IT DOES NOT CHARGE ANYBODY.** It records a request, an acceptance, and a provider's
 *     confirmation. Taking the money is the gateway's, through whichever checkout or payment
 *     surface a store uses, and {@see confirm()} is the seam a gateway return or webhook calls with
 *     an {@see ExchangeCollectionOutcome} built from a `PaymentVerificationResult`. **No shipped
 *     gateway return calls it yet**, which is a genuine dependency and is stated as one: this
 *     platform has no first-party endpoint that charges a card for an amount owed on an
 *     already-delivered order, and inventing one is a gateway integration with credentials, not a
 *     slice of this rail.
 *   * **IT DOES NOT ACCEPT A MERCHANT'S WORD THAT CASH WAS TAKEN.** Owner decision D-29.4 is that
 *     *"a merchant's statement alone is not payment proof"*, and this ruling's own *"Do not treat an
 *     obligation as collected merely because it was recorded"* points the same way. Whether a
 *     merchant may record counter cash against an exchange difference the way `cod_collection_events`
 *     records courier cash — with evidence, and under a collector-authority rule — is a commercially
 *     undefined sub-choice; the conservative half is implemented, which is that no such door exists
 *     and `settled` needs a provider. It is raised rather than chosen.
 *   * **IT DOES NOT TOUCH `orders`.** Owner ruling `J41`'s *"do not reopen the delivered order"* is
 *     unchanged by this ruling. No statement here reads or writes an `orders` column except the
 *     ones it is handed on an `Order` it never saves.
 *   * **IT MOVES NO STOCK.** See {@see replacementMayBeReleased()} for what it does about the
 *     fulfilment clause, and for the precise statement of what the platform already does.
 *
 * @see \App\Services\Payments\Collections\ExchangeCollectionOutcome  why `settled` needs a provider
 * @see \App\Services\OrderExchange::settleCollectionFrom()           the one door to a settled exchange
 * @see \Tests\Feature\Commerce\J330ExchangeDifferenceCollectionTest
 */
class ExchangeDifferenceCollection
{
    public const TABLE = 'exchange_payment_requests';

    /* ─────────────────────────────────────────────────────────────────── STORED STATES */

    /** The merchant asked. Nothing is claimed collected. */
    public const STATE_REQUESTED = 'requested';

    /** The customer agreed to pay. **Not payment.** */
    public const STATE_ACCEPTED = 'accepted';

    /** A provider confirmed the money and named it. The only state that means money moved. */
    public const STATE_SETTLED = 'settled';

    /** The customer refused. The exchange is released for a fresh quote. */
    public const STATE_DECLINED = 'declined';

    /** The merchant withdrew it. Same release. */
    public const STATE_CANCELLED = 'cancelled';

    /** The states in which a request still blocks another for the same exchange. */
    public const OPEN_STATES = [self::STATE_REQUESTED, self::STATE_ACCEPTED];

    /* ──────────────────────────────────────────────────────────────────────── OUTCOMES */

    public const REQUESTED = 'requested';
    public const ACCEPTED = 'accepted';
    public const DECLINED = 'declined';
    public const CANCELLED = 'cancelled';
    public const SETTLED = 'settled';

    /** The provider accepted the payment and has not confirmed it. **Not settlement.** */
    public const AWAITING_PROVIDER = 'awaiting_provider_confirmation';

    /** The provider was reachable and said no. A definite refusal, so a retry is wrong. */
    public const REFUSED_BY_PROVIDER = 'rejected_by_provider';

    /** Nothing authoritative was learned. The money may or may not have moved. */
    public const REFUSED_NOT_CONFIRMED = 'not_authoritatively_confirmed';

    /** The table is not installed. Development/test only, so an installation may lack it. */
    public const REFUSED_MECHANISM_UNAVAILABLE = 'collection_mechanism_unavailable';

    /** The actor may not change this order's state. Tested FIRST, before anything is read. */
    public const REFUSED_NOT_AUTHORISED = 'not_authorised';

    /** The principal is not a customer at all. See §3 on the class. */
    public const REFUSED_NOT_A_CUSTOMER = 'not_a_customer';

    /** The principal is a customer and is not the one who owes this. */
    public const REFUSED_NOT_THE_CUSTOMER = 'not_the_customer_who_owes_this';

    /** No such exchange, or it is not this order's, or not this store's. */
    public const REFUSED_EXCHANGE_NOT_ON_ORDER = 'exchange_not_on_this_order';

    /** No such request. */
    public const REFUSED_REQUEST_NOT_FOUND = 'request_not_found';

    /** The exchange owes the customer nothing: an even swap, or the merchant owes THEM. */
    public const REFUSED_NOT_A_COLLECTION = 'nothing_is_owed_by_the_customer';

    /** The order names no customer to ask — a guest order. */
    public const REFUSED_NO_CUSTOMER_ON_ORDER = 'the_order_names_no_customer';

    /** A live request already exists for this exchange. */
    public const REFUSED_ALREADY_REQUESTED = 'already_requested';

    /** This difference has already been collected. The duplicate-collection refusal. */
    public const REFUSED_ALREADY_SETTLED = 'already_settled';

    /** The request is closed: declined or cancelled. */
    public const REFUSED_NOT_OPEN = 'request_is_not_open';

    /** The provider settled a different amount than this request is for. */
    public const REFUSED_AMOUNT_DISAGREES = 'settled_amount_disagrees';

    /** The provider settled in a different currency than this request is in. */
    public const REFUSED_CURRENCY_DISAGREES = 'settled_currency_disagrees';

    /** That capture has already paid an exchange difference. Cross-tenant and replay guard. */
    public const REFUSED_REFERENCE_ALREADY_USED = 'capture_already_used';

    /** That capture is recorded against another store. The cross-tenant attribution refusal. */
    public const REFUSED_REFERENCE_FOREIGN = 'capture_belongs_to_another_store';

    public const REFUSED_WRITE_FAILED = 'write_failed';

    /* ─────────────────────────────────────────────────────────────── CLOSURE REASONS */

    public const CLOSED_BY_CUSTOMER = 'declined_by_the_customer';
    public const CLOSED_BY_MERCHANT = 'withdrawn_by_the_store';

    /**
     * Is the schema-dependent half available? Every door keys on this.
     *
     * NOT MEMOISED, deliberately, and `ModulePaymentLedger::available()` records why in full: a
     * per-process memo made four tests believe the table was absent after one of them dropped it,
     * and the service then silently did nothing while the assertions read as the code's own
     * behaviour. `Schema::hasTable()` is one cheap catalogue query and this runs on a merchant
     * action, not in a loop.
     */
    public function mechanismIsAvailable(): bool
    {
        try {
            return Schema::hasTable(self::TABLE);
        } catch (\Throwable $theConnectionCannotAnswer) {
            // A connection that cannot answer is not an invitation to assume yes.
            return false;
        }
    }

    /**
     * THE MERCHANT ASKS THE CUSTOMER FOR THE DIFFERENCE.
     *
     * @param  Order  $original  the DELIVERED order the exchange is against. Read, never written.
     * @param  mixed  $exchangeId  the `order_exchanges` row. Validated against `$original`, never
     *         trusted as a predicate — see §3 on the class.
     * @param  mixed  $actor  the principal. `null` and a non-`User` are refused.
     * @return array{0:string, 1:?object, 2:string}  [outcome, the stored row or null, reason]
     */
    public function request(Order $original, $exchangeId, $actor): array
    {
        /*
         * AUTHORISATION FIRST, before anything is read, so a caller who may not act learns nothing
         * about the order either -- `OrderExchange::record()`'s own ordering and the same gate.
         *
         * THE `instanceof User` CHECK IS NOT REDUNDANT WITH THE GATE. `OrderPolicy::updateStatus()`
         * is typed `User $actor`, so handing it a `Customer` -- which `custom.auth` really can put
         * in front of a handler -- is a PHP TypeError inside the policy rather than a refusal. A
         * typed refusal is the honest answer and it keeps the 500 off a money door.
         */
        if (! $actor instanceof User || ! Gate::forUser($actor)->allows('updateStatus', $original)) {
            return [self::REFUSED_NOT_AUTHORISED, null, 'the actor may not change this order\'s state'];
        }

        if (! $this->mechanismIsAvailable()) {
            return [
                self::REFUSED_MECHANISM_UNAVAILABLE,
                null,
                'the exchange_payment_requests table is not installed on this environment',
            ];
        }

        [$exchange, $failure] = $this->collectableExchangeFor($original, $exchangeId);

        if ($exchange === null) {
            return [$failure, null, 'that exchange cannot be collected through this store'];
        }

        $storeId = (int) $exchange->store_id;
        $customerId = (int) ($original->customer_id ?? 0);

        /*
         * A GUEST ORDER NAMES NOBODY TO ASK, and writing a zero would make the acceptance door
         * compare the signed-in shopper against a customer that does not exist -- i.e. a request
         * nobody on earth could accept, displayed to a shopper as money they owe. Refused by name.
         */
        if ($customerId <= 0 || (int) ($original->is_guest ?? 0) === 1) {
            return [
                self::REFUSED_NO_CUSTOMER_ON_ORDER,
                null,
                'this order has no customer account to send a payment request to',
            ];
        }

        /* THE CHEAP EARLY ANSWER. The authoritative one is the unique index below, which a
           concurrent second call cannot pass. */
        $existing = $this->liveRequestFor((int) $exchange->id);

        if ($existing !== null) {
            return [
                (string) $existing->state === self::STATE_SETTLED
                    ? self::REFUSED_ALREADY_SETTLED
                    : self::REFUSED_ALREADY_REQUESTED,
                null,
                (string) $existing->state === self::STATE_SETTLED
                    ? 'this difference has already been collected'
                    : 'a payment request for this exchange is already open',
            ];
        }

        $amount = round(abs((float) $exchange->difference), 2);

        try {
            $id = DB::table(self::TABLE)->insertGetId([
                'order_exchange_id' => (int) $exchange->id,
                /* THE BLOCKING SLOT. Set to the exchange id so the unique index refuses a second
                   live request at the engine; released to NULL only on decline or cancellation,
                   never on settlement -- see §2 on the class. */
                'blocking_exchange_id' => (int) $exchange->id,
                'store_id' => $storeId,
                'original_order_id' => (int) $original->id,
                'customer_id' => $customerId,
                'amount' => $amount,
                'currency_code' => $exchange->currency_code,
                'state' => self::STATE_REQUESTED,
                'requested_by' => (int) $actor->id,
                'requested_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (\Throwable $theRequestFailed) {
            /*
             * A DUPLICATE IS THE ANSWER RATHER THAN A FAILURE, and it is told apart from a real
             * fault by re-reading rather than by parsing an engine message -- which differs between
             * drivers and, as an independent review of `OrderController::order_exchange()` found,
             * carries the whole INSERT statement and every bound value if it is ever echoed.
             */
            $raced = $this->liveRequestFor((int) $exchange->id);

            if ($raced !== null) {
                return [
                    (string) $raced->state === self::STATE_SETTLED
                        ? self::REFUSED_ALREADY_SETTLED
                        : self::REFUSED_ALREADY_REQUESTED,
                    null,
                    'a payment request for this exchange already exists',
                ];
            }

            Log::warning('An exchange payment request could not be recorded; nothing was asked of the customer', [
                'store_id' => $storeId,
                'order_id' => $original->id ?? null,
                'exchange_id' => (int) $exchange->id,
                'error' => $theRequestFailed->getMessage(),
            ]);

            return [self::REFUSED_WRITE_FAILED, null, 'the payment request could not be recorded'];
        }

        return [self::REQUESTED, $this->rowById($storeId, (int) $id), ''];
    }

    /**
     * THE CUSTOMER AGREES TO PAY IT. *"Provide an explicit payment request and customer acceptance
     * flow."*
     *
     * **ACCEPTANCE IS NOT PAYMENT AND THIS METHOD WRITES NO SETTLEMENT.** It moves one state and
     * stamps one time. The shopper's screen then says they have agreed and the money has not
     * arrived, which is the ruling's *"display an honest pending-payment state"*.
     *
     * @param  mixed  $principal  the signed-in shopper. A non-`Customer` is refused BY TYPE — see
     *         §3 on the class for why that is the whole point rather than belt and braces.
     * @return array{0:string, 1:?object, 2:string}
     */
    public function accept($requestId, $principal): array
    {
        return $this->customerTransition(
            $requestId,
            $principal,
            [self::STATE_REQUESTED],
            [
                'state' => self::STATE_ACCEPTED,
                'accepted_at' => now(),
                'updated_at' => now(),
            ],
            self::ACCEPTED
        );
    }

    /**
     * THE CUSTOMER REFUSES IT.
     *
     * Releases the exchange: `blocking_exchange_id` goes to NULL, so the merchant can quote again.
     * The row itself is kept, because *"who was asked for what, and said no"* is the audit trail a
     * refused charge needs — and because deleting it would let the same figure be asked for
     * repeatedly with no record of the refusals.
     */
    public function decline($requestId, $principal): array
    {
        return $this->customerTransition(
            $requestId,
            $principal,
            [self::STATE_REQUESTED, self::STATE_ACCEPTED],
            [
                'state' => self::STATE_DECLINED,
                'blocking_exchange_id' => null,
                'closed_at' => now(),
                'closed_reason' => self::CLOSED_BY_CUSTOMER,
                'updated_at' => now(),
            ],
            self::DECLINED
        );
    }

    /**
     * THE MERCHANT WITHDRAWS A REQUEST THEY SHOULD NOT HAVE MADE.
     *
     * Without this a mistyped quote is permanent and the shopper is asked for the wrong money for
     * ever. **A SETTLED REQUEST CANNOT BE WITHDRAWN**, because reopening a paid obligation is how
     * one difference would be collected twice — the ruling's own *"prevent duplicate collection"*.
     *
     * @param  Order  $original  the order the request is against, so the gate has something to
     *         authorise against rather than this method re-deriving ownership from the row.
     */
    public function cancel($requestId, Order $original, $actor): array
    {
        if (! $actor instanceof User || ! Gate::forUser($actor)->allows('updateStatus', $original)) {
            return [self::REFUSED_NOT_AUTHORISED, null, 'the actor may not change this order\'s state'];
        }

        if (! $this->mechanismIsAvailable()) {
            return [self::REFUSED_MECHANISM_UNAVAILABLE, null, 'the collection rail is not installed'];
        }

        $storeId = (int) ($original->store_id ?? 0);
        $id = filter_var($requestId, FILTER_VALIDATE_INT);

        if ($storeId <= 0 || $id === false || $id <= 0) {
            return [self::REFUSED_REQUEST_NOT_FOUND, null, 'no usable payment request was named'];
        }

        /*
         * THE ROW IS FETCHED UNDER **BOTH** PREDICATES -- this store AND this order. The store comes
         * from the ORDER the gate authorised, never from the request, so a merchant cannot reach
         * another tenant's row by naming its id: `FILTER_VALIDATE_INT` and not `is_numeric`,
         * because `(int) '5.9'` is 5 and MySQL coerces `'5abc'` to row 5 in a `WHERE id = ?`.
         */
        $row = DB::table(self::TABLE)
            ->where('id', $id)
            ->where('store_id', $storeId)
            ->where('original_order_id', (int) $original->id)
            ->first();

        if ($row === null) {
            return [self::REFUSED_REQUEST_NOT_FOUND, null, 'that payment request is not on this order'];
        }

        if ((string) $row->state === self::STATE_SETTLED) {
            return [
                self::REFUSED_ALREADY_SETTLED,
                $row,
                'this difference has been paid; a settled collection cannot be withdrawn',
            ];
        }

        if (! in_array((string) $row->state, self::OPEN_STATES, true)) {
            return [self::REFUSED_NOT_OPEN, $row, 'that payment request is already closed'];
        }

        $moved = DB::table(self::TABLE)
            ->where('id', $id)
            ->where('store_id', $storeId)
            ->whereIn('state', self::OPEN_STATES)
            ->update([
                'state' => self::STATE_CANCELLED,
                'blocking_exchange_id' => null,
                'closed_at' => now(),
                'closed_reason' => self::CLOSED_BY_MERCHANT,
                'updated_at' => now(),
            ]);

        if ($moved === 0) {
            /* SOMEBODY ELSE MOVED IT BETWEEN THE READ AND THE WRITE. The conditional UPDATE is what
               makes that a refusal rather than an overwrite of whatever they did. */
            return [self::REFUSED_NOT_OPEN, $this->rowById($storeId, $id), 'that payment request has just changed'];
        }

        return [self::CANCELLED, $this->rowById($storeId, $id), ''];
    }

    /**
     * A PROVIDER CONFIRMED — OR DID NOT — THAT THE CUSTOMER PAID.
     *
     * **THE ONLY PATH TO `settled`, AND IT IS UNREACHABLE WITHOUT A PROVIDER REFERENCE BY TYPE.**
     * {@see ExchangeCollectionOutcome} has a private constructor and its `settled()` factory throws
     * on an empty reference, an unnamed provider, a non-positive amount or an unnamed currency, so
     * there is no sequence of calls in this application that produces *"collected, evidence
     * unknown"*. This method asks one predicate — `isGenuineSettlement()` — and everything else is
     * an honest unsettled state.
     *
     * **THE SEAM ONTO THE EXISTING APPROVED PAYMENT ARCHITECTURE** is
     * `ExchangeCollectionOutcome::fromVerification()`, which translates a
     * `PaymentVerificationResult` — what `PaymentVerificationService` establishes — plus the
     * capture's own identifier out of `order_gateway_references`. So a gateway return or webhook
     * that already verifies a capture can confirm a collection with no gateway-specific code here,
     * and nothing re-answers *"was this paid"* a second time.
     *
     * **THE STORE IS NOT A PARAMETER**, and that is deliberate: it is read off the request row, so
     * there is no caller-supplied value for a cross-tenant confirmation to exploit. The checks that
     * ARE cross-tenant are the two reference reads, which must be table-wide to work at all.
     *
     * @param  mixed  $requestId  the request this payment is for
     * @return array{0:string, 1:?object, 2:string}
     */
    public function confirm($requestId, ExchangeCollectionOutcome $outcome): array
    {
        if (! $this->mechanismIsAvailable()) {
            return [self::REFUSED_MECHANISM_UNAVAILABLE, null, 'the collection rail is not installed'];
        }

        $id = filter_var($requestId, FILTER_VALIDATE_INT);

        if ($id === false || $id <= 0) {
            return [self::REFUSED_REQUEST_NOT_FOUND, null, 'no usable payment request was named'];
        }

        $row = DB::table(self::TABLE)->where('id', $id)->first();

        if ($row === null) {
            return [self::REFUSED_REQUEST_NOT_FOUND, null, 'no such payment request'];
        }

        $storeId = (int) $row->store_id;

        if ((string) $row->state === self::STATE_SETTLED) {
            return [self::REFUSED_ALREADY_SETTLED, $row, 'this difference has already been collected'];
        }

        if (! in_array((string) $row->state, self::OPEN_STATES, true)) {
            /*
             * MONEY AGAINST A WITHDRAWN REQUEST IS A HUMAN'S PROBLEM, NOT A STATE TRANSITION.
             *
             * Writing `settled` onto a declined or cancelled row would close an obligation nobody
             * is asking for any more, and refunding it is not this door's to decide. So the
             * request stays closed and the line below is the record somebody reconciles from -- the
             * same posture `GatewayReference::unreconciled()` takes for a capture with no order.
             */
            Log::warning('A payment was confirmed against a closed exchange payment request; nothing was settled', [
                'store_id' => $storeId,
                'request_id' => $id,
                'request_state' => (string) $row->state,
                'outcome' => $outcome->context(),
            ]);

            return [self::REFUSED_NOT_OPEN, $row, 'that payment request is closed'];
        }

        /* ───────────────────────────────── NOT A SETTLEMENT: RECORD THE TRUTH AND STOP */

        if (! $outcome->isGenuineSettlement()) {
            return [
                match ($outcome->state) {
                    ExchangeCollectionOutcome::PENDING => self::AWAITING_PROVIDER,
                    ExchangeCollectionOutcome::REJECTED => self::REFUSED_BY_PROVIDER,
                    default => self::REFUSED_NOT_CONFIRMED,
                },
                $row,
                $outcome->reason,
            ];
        }

        /* ──────────────────────────────────────────── THE AMOUNT AND THE CURRENCY ARE BOUND */

        $owedMinorUnits = (int) round(((float) $row->amount) * 100);

        if ($owedMinorUnits !== (int) $outcome->settledMinorUnits) {
            /*
             * A PAYMENT FOR A DIFFERENT FIGURE DOES NOT CLOSE THIS OBLIGATION, in either direction.
             * Too little is obvious; too much is refused as well, because recording a settlement
             * for more than was owed would mean this platform had taken money it cannot account
             * for, and a partial-payment concept does not exist in this product (the same reasoning
             * `cod_collection_events` records for its one-event-per-order key).
             */
            return [
                self::REFUSED_AMOUNT_DISAGREES,
                $row,
                'the provider settled a different amount than this request is for',
            ];
        }

        $owedCurrency = strtoupper(trim((string) ($row->currency_code ?? '')));
        $paidCurrency = strtoupper(trim((string) $outcome->currencyCode));

        if ($owedCurrency !== '' && $owedCurrency !== $paidCurrency) {
            /*
             * `RefundDriver` rule 3's direction: a currency disagreement is a REFUSAL and never a
             * conversion. `StoreCurrencyConversionService` really does leave two records of one
             * payment in different denominations in this codebase, so converting here would be this
             * door deciding an exchange rate on a settled payment.
             */
            return [
                self::REFUSED_CURRENCY_DISAGREES,
                $row,
                'the provider settled in a different currency than this request is in',
            ];
        }

        /* ────────────────────────── "PREVENT ... CROSS-TENANT PAYMENT ATTRIBUTION" */

        $reference = (string) $outcome->providerReference;

        /*
         * BOTH OF THESE READS ARE DELIBERATELY TABLE-WIDE. See §5 on the class: the question is
         * *"does this capture belong to somebody else"*, and a `store_id` predicate would make each
         * guard MISS exactly the attack it exists to refuse. Each is an `->exists()` keyed on a
         * reference the caller already holds, so neither discloses anything -- the only thing
         * either can produce is a refusal.
         */
        if (DB::table(self::TABLE)->where('provider_reference', $reference)->exists()) {
            return [
                self::REFUSED_REFERENCE_ALREADY_USED,
                null,
                'that payment has already been applied to an exchange difference',
            ];
        }

        /*
         * AND THE CAPTURE'S OWN STORE, out of `order_gateway_references` -- *"the only durable
         * record of what a gateway said"*. This catches the FIRST use of a reference that was never
         * this store's, which the unique index cannot: the index refuses a second USE.
         *
         * MATCHED ON THE REFERENCE ALONE AND NOT ON `(gateway, reference)`, which is the stronger
         * direction and the one a guard wants: a provider identifier names one movement of money in
         * the real world, so a row carrying it under a differently-spelled gateway is still the
         * same capture, and requiring the gateway names to agree would let a caller evade the check
         * by naming its provider differently from whatever recorded the capture.
         */
        $foreign = DB::table(GatewayReference::TABLE)
            ->where('reference', $reference)
            ->where('store_id', '!=', $storeId)
            ->exists();

        if ($foreign) {
            Log::warning('A capture recorded against another store was presented to pay an exchange difference', [
                'store_id' => $storeId,
                'request_id' => $id,
                'provider' => $outcome->provider,
            ]);

            return [
                self::REFUSED_REFERENCE_FOREIGN,
                null,
                'that payment is recorded against another store and cannot pay this difference',
            ];
        }

        /* ─────────────────────────────────────────────────────── THE SETTLEMENT WRITE */

        try {
            $settled = DB::table(self::TABLE)
                ->where('id', $id)
                ->where('store_id', $storeId)
                ->whereIn('state', self::OPEN_STATES)
                ->update([
                    'state' => self::STATE_SETTLED,
                    /* THE BLOCKING SLOT IS KEPT, which is what stops the same difference being
                       asked for again. See §2 on the class. */
                    'blocking_exchange_id' => (int) $row->order_exchange_id,
                    'provider' => $outcome->provider,
                    'provider_reference' => $reference,
                    'settled_at' => now(),
                    'settled_amount' => round(((int) $outcome->settledMinorUnits) / 100, 2),
                    'settled_currency_code' => $paidCurrency,
                    /* A PAYMENT IS THE STRONGEST FORM OF ACCEPTANCE, so a request paid while still
                       `requested` is stamped accepted at the same moment rather than left with a
                       settled row that nobody ever agreed to. It never overwrites a real
                       acceptance: `??` keeps the earlier stamp. */
                    'accepted_at' => $row->accepted_at ?? now(),
                    'updated_at' => now(),
                ]);
        } catch (\Throwable $theSettlementFailed) {
            /*
             * THE UNIQUE INDEX IS THE AUTHORITY ON A REPLAYED CAPTURE. The read above can be passed
             * by two concurrent confirmations on an engine whose row locks are a no-op; the index
             * cannot. Told apart from a real fault by re-reading, never by parsing a driver message.
             */
            if (DB::table(self::TABLE)->where('provider_reference', $reference)->exists()) {
                return [
                    self::REFUSED_REFERENCE_ALREADY_USED,
                    null,
                    'that payment has already been applied to an exchange difference',
                ];
            }

            Log::critical('An exchange difference was paid and could not be recorded as settled', [
                'store_id' => $storeId,
                'request_id' => $id,
                'provider' => $outcome->provider,
                'error' => $theSettlementFailed->getMessage(),
                'remedy' => 'the customer\'s payment is real and this platform has no record of it; '
                    . 'reconcile against the provider before asking them again',
            ]);

            return [self::REFUSED_WRITE_FAILED, null, 'the payment could not be recorded'];
        }

        if ($settled === 0) {
            return [self::REFUSED_NOT_OPEN, $this->rowById($storeId, $id), 'that payment request has just changed'];
        }

        /*
         * AND THE EXCHANGE RECORD FOLLOWS, through the ONE door that can write a settled collection
         * onto it. It is a separate statement on purpose: `order_exchanges` belongs to
         * `OrderExchange`, and that method refuses anything but a genuine settlement and anything
         * but a collect-direction row, so this call cannot be the thing that fabricates one.
         */
        OrderExchange::settleCollectionFrom($storeId, (int) $row->order_exchange_id, $outcome);

        return [self::SETTLED, $this->rowById($storeId, $id), ''];
    }

    /* ══════════════════════════════════════════════════════════════════════════════ READS */

    /**
     * MAY THE REPLACEMENT GOODS BE HANDED OVER?
     *
     * *"Do not perform irreversible fulfilment or financial effects that depend on unpaid
     * settlement."*
     *
     * **WHAT THE PLATFORM ALREADY DOES, STATED PRECISELY, BECAUSE THAT IS THE HONEST HALF OF THIS
     * CLAUSE.** `OrderExchange::record()` decrements the replacement's stock through
     * `ProductStockService` BEFORE it inserts the exchange row, for the reason its own comment
     * gives: *"an exchange row can never exist for goods that could not be shipped"*. That is a
     * **reservation** — a conditional `UPDATE ... WHERE stock >= ?` which an increment reverses —
     * and it is taken whatever the direction, including on an unpaid collect-direction exchange.
     *
     * **IT IS NOT FULFILMENT, AND NOTHING IN THIS APPLICATION FULFILS AN EXCHANGE.** Measured over
     * `app/`: no code path ships, invoices, dispatches, labels or credits anything for an exchange
     * replacement, because `J41` forbids a second order and there is therefore nothing for a
     * fulfilment door to act on. The irreversible act is physical — a human hands the goods over —
     * so what the platform can honestly do is **withhold permission for it and say why**, which is
     * what this predicate and the merchant's own screen are.
     *
     * **IT FAILS CLOSED.** An exchange this store does not own, or one that cannot be read, answers
     * `false`: a `true` there would be both a cross-tenant disclosure and a release of goods. The
     * two directions that owe nothing — an even swap, and a refund to the customer — answer `true`
     * at once, because withholding those would keep goods a customer has already paid for, which is
     * the lockout direction `FinancePermission` is on record for getting wrong.
     *
     * **AND IT IS INERT WITHOUT THE TABLE**, answering `true`, for the same reason: on an
     * installation that has not run the migration there is no rail to pay through, so a gate here
     * would withhold every exchange replacement on the platform with no in-product way to release
     * it — `GAP-1409` reappearing as the result of an outstanding migration.
     */
    public function replacementMayBeReleased($storeId, $exchangeId): bool
    {
        if (! $this->mechanismIsAvailable()) {
            return true;
        }

        $store = filter_var($storeId, FILTER_VALIDATE_INT);
        $exchange = filter_var($exchangeId, FILTER_VALIDATE_INT);

        if ($store === false || $store <= 0 || $exchange === false || $exchange <= 0) {
            return false;
        }

        try {
            $row = DB::table(OrderExchange::TABLE)
                ->where('store_id', $store)
                ->where('id', $exchange)
                ->first(['direction', 'settlement_state']);
        } catch (\Throwable $theReadFailed) {
            Log::warning('Whether an exchange replacement may be released could not be read; it was withheld', [
                'store_id' => $storeId,
                'exchange_id' => $exchangeId,
                'error' => $theReadFailed->getMessage(),
            ]);

            return false;
        }

        if ($row === null) {
            return false;
        }

        if ((string) $row->direction !== OrderExchange::DIRECTION_COLLECT) {
            return true;
        }

        /*
         * THE EXCHANGE ROW IS THE ORACLE AND NOT THE REQUEST ROW, deliberately. `settlement_state`
         * reaches `settled` only through `OrderExchange::settleCollectionFrom()`, which refuses
         * anything but a genuine provider confirmation -- so if that write ever failed while the
         * request said settled, the goods are withheld rather than released on a half-recorded
         * settlement. Fail-closed in the direction that costs a delay instead of the goods.
         */
        return (string) $row->settlement_state === OrderExchange::SETTLEMENT_SETTLED;
    }

    /**
     * The request that currently governs one exchange, for a screen.
     *
     * The LIVE-OR-PAID one, which is the row `blocking_exchange_id` holds — so a screen shows what
     * is actually outstanding rather than the last thing that happened. Declined and cancelled rows
     * are history and are read by {@see requestsForOrder()}.
     */
    public function governingRequestFor($storeId, $exchangeId): ?object
    {
        if (! $this->mechanismIsAvailable()) {
            return null;
        }

        $store = filter_var($storeId, FILTER_VALIDATE_INT);
        $exchange = filter_var($exchangeId, FILTER_VALIDATE_INT);

        if ($store === false || $store <= 0 || $exchange === false || $exchange <= 0) {
            return null;
        }

        try {
            return DB::table(self::TABLE)
                ->where('store_id', $store)
                ->where('blocking_exchange_id', $exchange)
                ->orderByDesc('id')
                ->first();
        } catch (\Throwable $theReadFailed) {
            Log::warning('The payment request governing an exchange could not be read', [
                'store_id' => $storeId,
                'exchange_id' => $exchangeId,
                'error' => $theReadFailed->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Every payment request against one order, keyed by exchange id, for a merchant screen.
     *
     * Keyed by exchange rather than returned flat because that is how both screens read it — one
     * card per exchange — and because a view doing the grouping would be a second place that knows
     * which request governs which exchange.
     *
     * @return array<int, object>
     */
    public function governingRequestsForOrder($storeId, $orderId): array
    {
        if (! $this->mechanismIsAvailable()) {
            return [];
        }

        $store = filter_var($storeId, FILTER_VALIDATE_INT);
        $order = filter_var($orderId, FILTER_VALIDATE_INT);

        if ($store === false || $store <= 0 || $order === false || $order <= 0) {
            return [];
        }

        try {
            $rows = DB::table(self::TABLE)
                ->where('store_id', $store)
                ->where('original_order_id', $order)
                ->whereNotNull('blocking_exchange_id')
                ->orderBy('id')
                ->get();
        } catch (\Throwable $theReadFailed) {
            Log::warning('The payment requests against an order could not be listed', [
                'store_id' => $storeId,
                'order_id' => $orderId,
                'error' => $theReadFailed->getMessage(),
            ]);

            return [];
        }

        $byExchange = [];

        foreach ($rows as $row) {
            $byExchange[(int) $row->order_exchange_id] = $row;
        }

        return $byExchange;
    }

    /**
     * The governing requests for several orders of ONE customer, for the shopper's own screen.
     *
     * **THE CUSTOMER PREDICATE IS NOT OPTIONAL AND IS NOT THE STORE'S.** `P1-ORD-07` is the recorded
     * defect where a storefront list carried the store predicate and no customer predicate, so one
     * shopper read every other shopper's returns. The caller passes the signed-in shopper's own id,
     * derived from `auth('customers')`, and the order ids it has already bounded by that id.
     *
     * @param  array<int, int>  $orderIds  order ids the caller has ALREADY bounded to this customer
     * @return array<int, object>  keyed by exchange id
     */
    public function governingRequestsForCustomer($storeId, $customerId, array $orderIds): array
    {
        if (! $this->mechanismIsAvailable()) {
            return [];
        }

        $store = filter_var($storeId, FILTER_VALIDATE_INT);
        $customer = filter_var($customerId, FILTER_VALIDATE_INT);

        $orders = array_values(array_filter(array_map(
            static fn ($id) => filter_var($id, FILTER_VALIDATE_INT),
            $orderIds
        ), static fn ($id) => is_int($id) && $id > 0));

        if ($store === false || $store <= 0 || $customer === false || $customer <= 0 || $orders === []) {
            return [];
        }

        try {
            $rows = DB::table(self::TABLE)
                ->where('store_id', $store)
                ->where('customer_id', $customer)
                ->whereIn('original_order_id', $orders)
                ->whereNotNull('blocking_exchange_id')
                ->orderBy('id')
                ->get();
        } catch (\Throwable $theReadFailed) {
            Log::warning('The outstanding exchange payment requests of a shopper could not be read', [
                'store_id' => $storeId,
                'customer_id' => $customerId,
                'error' => $theReadFailed->getMessage(),
            ]);

            return [];
        }

        $byExchange = [];

        foreach ($rows as $row) {
            $byExchange[(int) $row->order_exchange_id] = $row;
        }

        return $byExchange;
    }

    /* ═════════════════════════════════════════════════════════════════════════ INTERNALS */

    /**
     * One shared body for {@see accept()} and {@see decline()}, because the two differ only in
     * which states they move FROM and what they write — and the principal check is the half that
     * must not be written twice. A second copy of *"is this the customer who owes this"* is the
     * duplicated-predicate hazard this project keeps re-finding on money paths.
     *
     * @param  list<string>  $from  the states this transition is legal from
     * @param  array<string, mixed>  $write
     * @return array{0:string, 1:?object, 2:string}
     */
    private function customerTransition($requestId, $principal, array $from, array $write, string $success): array
    {
        /*
         * A NON-CUSTOMER PRINCIPAL IS REFUSED BEFORE ANYTHING IS READ. `custom.auth` logs a
         * merchant's or a driver's Sanctum token into the `web`/`deliveryboy` guard, so a handler
         * that accepts whatever principal it is handed is reachable by one -- CLAUDE.md's single
         * most productive defect pattern, thirty-one handlers across two sweeps. Accepting a
         * customer's financial obligation on their behalf is not a merchant action.
         */
        if (! $principal instanceof Customer) {
            return [self::REFUSED_NOT_A_CUSTOMER, null, 'only the customer who owes this can answer it'];
        }

        if (! $this->mechanismIsAvailable()) {
            return [self::REFUSED_MECHANISM_UNAVAILABLE, null, 'the collection rail is not installed'];
        }

        $id = filter_var($requestId, FILTER_VALIDATE_INT);

        if ($id === false || $id <= 0) {
            return [self::REFUSED_REQUEST_NOT_FOUND, null, 'no usable payment request was named'];
        }

        /*
         * THE PREDICATE IS THE SIGNED-IN SHOPPER'S OWN ID AND THEIR OWN STORE, both taken from the
         * principal and neither from request input. The store comparison is defence in depth rather
         * than the control -- `customers.id` is globally unique, so the customer predicate alone
         * already bounds this -- and it costs nothing to state.
         */
        $row = DB::table(self::TABLE)
            ->where('id', $id)
            ->where('customer_id', (int) $principal->id)
            ->first();

        if ($row === null) {
            return [self::REFUSED_NOT_THE_CUSTOMER, null, 'that payment request is not yours'];
        }

        if ((int) $row->store_id !== (int) ($principal->store_id ?? 0)) {
            return [self::REFUSED_NOT_THE_CUSTOMER, null, 'that payment request is not yours'];
        }

        if ((string) $row->state === self::STATE_SETTLED) {
            return [self::REFUSED_ALREADY_SETTLED, $row, 'this difference has already been paid'];
        }

        if (! in_array((string) $row->state, $from, true)) {
            return [self::REFUSED_NOT_OPEN, $row, 'that payment request cannot be answered now'];
        }

        /* THE CONDITIONAL UPDATE IS THE AUTHORITY, not the read above: two clicks, or a click and a
           merchant's withdrawal, must not overwrite each other. */
        $moved = DB::table(self::TABLE)
            ->where('id', $id)
            ->where('store_id', (int) $row->store_id)
            ->where('customer_id', (int) $principal->id)
            ->whereIn('state', $from)
            ->update($write);

        if ($moved === 0) {
            return [
                self::REFUSED_NOT_OPEN,
                $this->rowById((int) $row->store_id, $id),
                'that payment request has just changed',
            ];
        }

        return [$success, $this->rowById((int) $row->store_id, $id), ''];
    }

    /**
     * The exchange this collection would be for, validated against the ORDER and its store.
     *
     * @return array{0:?object, 1:string}  [the row or null, the refusal]
     */
    private function collectableExchangeFor(Order $original, $exchangeId): array
    {
        $storeId = (int) ($original->store_id ?? 0);
        $id = filter_var($exchangeId, FILTER_VALIDATE_INT);

        if ($storeId <= 0 || $id === false || $id <= 0) {
            return [null, self::REFUSED_EXCHANGE_NOT_ON_ORDER];
        }

        /*
         * BOTH PREDICATES, AND THE STORE COMES FROM THE ORDER THE GATE AUTHORISED. An exchange id
         * is caller-supplied, so on its own it proves nothing -- CLAUDE.md's "a tenant predicate
         * built from caller-supplied input is not a tenant check". Requiring the row to name THIS
         * order AND this store is what turns another tenant's id into a refusal.
         */
        $row = DB::table(OrderExchange::TABLE)
            ->where('id', $id)
            ->where('store_id', $storeId)
            ->where('original_order_id', (int) $original->id)
            ->first();

        if ($row === null) {
            return [null, self::REFUSED_EXCHANGE_NOT_ON_ORDER];
        }

        /*
         * ONLY THE COLLECT DIRECTION. *"Preserve valid refund-difference workflows when the merchant
         * owes the customer"* -- and the cheapest way to break that clause would be a collection
         * door that accepts any exchange, which would have the merchant asking the customer to pay
         * money the MERCHANT owes. The sign is checked as well as the direction, so a row whose two
         * columns ever disagreed is refused rather than believed.
         */
        if ((string) $row->direction !== OrderExchange::DIRECTION_COLLECT || (float) $row->difference <= 0) {
            return [null, self::REFUSED_NOT_A_COLLECTION];
        }

        return [$row, ''];
    }

    /** The request that currently blocks this exchange, in any state, or null. */
    private function liveRequestFor(int $exchangeId): ?object
    {
        return DB::table(self::TABLE)
            ->where('blocking_exchange_id', $exchangeId)
            ->orderByDesc('id')
            ->first();
    }

    /** One row, under this store's predicate. */
    private function rowById(int $storeId, int $id): ?object
    {
        return DB::table(self::TABLE)
            ->where('store_id', $storeId)
            ->where('id', $id)
            ->first();
    }
}
