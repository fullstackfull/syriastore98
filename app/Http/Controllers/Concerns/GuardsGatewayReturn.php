<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;

/**
 * THE CHECKOUT STATE A GATEWAY-RETURN HANDLER MAY TRUST.
 * =============================================================================================
 *
 * WHAT THIS GOVERNS. One question, asked by the six storefront gateway-return handlers before
 * they write an order: *where may the money come from?* The answer is the state this server
 * stored at payment initiation, and nothing else.
 *
 * THE DEFECT IT CLOSES, measured rather than argued. Five of the six opened with
 *
 *     $requests_data = Session::get('request_data');
 *     if ($requests_data == null) {
 *         $requests_data = $request->all();          // <-- the browser becomes authoritative
 *     }
 *     $slug = !empty($requests_data['slug']) ? $requests_data['slug'] : '';
 *     $store = getStore($slug);                      // <-- ... for the STORE
 *     $customer_id = $requests_data['customer_id'] ?? '';   // <-- ... and the CUSTOMER
 *
 * An attacker simply does not send the session cookie. The fallback then hands them every field
 * the handler goes on to trust: the prices, the shipping, the coupon, the cart contents, the
 * store the order is written to, and the customer it is written for. It is not only an amount
 * defect -- it is a cross-store and cross-customer order writer with no ownership predicate
 * anywhere on the path.
 *
 * EASEBUZZ WAS THE INVERSE, and worse: it read the state from a REQUEST parameter FIRST and used
 * the session only as a fallback --
 *
 *     $requests_data = json_decode(urldecode($request->input('request_data')), true);
 *     if (empty($requests_data)) { $requests_data = Session::get('easebuzz_request_data'); }
 *
 * so no expired session was even required; a JSON blob in the query string was authoritative by
 * design.
 *
 * WHY READING THE SESSION IS ENOUGH, AND WHY THAT IS THE WHOLE POINT. The stored state is not
 * "the request at initiation". It is the request as it stood AFTER
 * PaymentController::processOrder had finished with it:
 *
 *     getCartData()              (:1180)  -- the cart priced server-side
 *     processShipping()          (:1245)  -- the SERVER's delivery price
 *     prepareFinalRequestData()  (:1250)  -- merges shipping_final_price, tax_price,
 *                                            cartlist_final_price and cartlist back in
 *     processPayment()           (:1253)  -- PaymentService stores $request->except(...)
 *
 * and processOrder now also zeroes a posted `shipping_final_price` before the cart read
 * (P01-SEC-14 H) and refuses a basket holding a non-positive quantity. So a handler that reads
 * ONLY the stored state inherits every one of those protections for free, instead of
 * re-implementing them six times and drifting. That is why this trait does not re-validate
 * amounts: the figures it returns were computed by the guarded path.
 *
 * WHY REFUSE RATHER THAN FALL BACK. The two candidates for an absent state are "trust the
 * browser" and "refuse". Trusting the browser is the defect. Refusing can, in principle, strand
 * a genuine shopper whose session died between initiation and return -- so the refusal logs
 * everything needed to reconstruct the order by hand, and `config/session.php` sets a 120-minute
 * lifetime against a gateway round trip measured in minutes.
 *
 * WHAT THIS DELIBERATELY DOES NOT DO. It does not decide whether a payment SUCCEEDED. No method
 * here looks at a status code, a signature or a gateway response. That question belongs to
 * App\Services\PaymentVerificationService, which already owns it, and for these six gateways it
 * is blocked on credentials this environment does not have -- see
 * docs/security/P01-SECURITY-WORK-QUEUE.md. Conflating "the state is trustworthy" with "the money
 * arrived" is exactly the mistake these handlers already make, and this trait must not repeat it.
 *
 * The shape is deliberately the same as the sibling GuardsPlanActivation: a Concern trait, a
 * refusal that logs with enough context to act on, and a posture asserted by tests.
 */
trait GuardsGatewayReturn
{
    /**
     * The session key the storefront checkout stores its state under.
     *
     * Written by App\Services\PaymentService at eight sites, all as
     * `Session::put('request_data', $requestData)`.
     */
    public const CHECKOUT_STATE_KEY = 'request_data';

    /**
     * The key inside the stored state holding this checkout's one-time identifier.
     *
     * Stamped ONCE, by App\Services\PaymentService::process(), which is the web checkout's single
     * entry point to the gateways (`PaymentController::processPayment()` is its only caller --
     * cited as `PaymentController:1778` until 2026-12-01, where line 1778 is Paymera cache code).
     * Stamping there
     * rather than at the 46 `Session::put('request_data', ...)` sites means every branch inherits
     * it from `$request->except('attachment','payment_receipt')` without 46 edits to keep in step.
     */
    public const CHECKOUT_NONCE_KEY = 'checkout_nonce';

    /**
     * How long a consumed return stays claimed.
     *
     * Longer than any gateway's retry window, so a claim cannot lapse while the gateway is still
     * resending. It is not a security parameter in the other direction: a claim that expires
     * after two days leaves a replay facing a session that was forgotten two days earlier.
     */
    private const GATEWAY_RETURN_CLAIM_TTL = 172800;

    /**
     * The largest single cart-line quantity that can be a real order.
     *
     * See basketHasUnusableQuantity() for the measurement that produced it, and for why this is a
     * sanity bound rather than a business rule.
     */
    public const MAX_SANE_LINE_QUANTITY = 1000000;

    /**
     * The checkout state this server stored at payment initiation, or NULL.
     *
     * NULL means "do not write an order from this request" -- never "fall back to the request".
     * The caller must return a refusal; see gatewayReturnRefusal().
     *
     * @param  string  $gateway  for the log line only, so a refusal names the arm it came from
     * @param  string|null  $sessionKey  Easebuzz stores under its own key
     * @return array<string, mixed>|null
     */
    protected function storedCheckoutState(Request $request, string $gateway, ?string $sessionKey = null): ?array
    {
        $state = Session::get($sessionKey ?? self::CHECKOUT_STATE_KEY);

        if (! is_array($state) || $state === []) {
            /*
             * The log carries what a human needs to reconcile a real payment that landed here
             * without its state, and what a reviewer needs to tell that apart from an attempt.
             * `money_fields_posted` is the tell: a genuine shopper's return carries the gateway's
             * own parameters, not a cart.
             */
            Log::warning('Gateway return refused: no server-stored checkout state.', [
                'gateway' => $gateway,
                'path' => $request->path(),
                'method' => $request->method(),
                'ip' => $request->ip(),
                'authenticated_customer' => optional(auth('customers')->user())->id,
                'money_fields_posted' => array_values(array_intersect(
                    ['shipping_final_price', 'tax_price', 'cartlist_final_price', 'cartlist',
                     'coupon_info', 'coupon_code', 'final_price', 'price', 'amount',
                     'customer_id', 'store_id', 'slug', 'request_data'],
                    array_keys($request->all())
                )),
            ]);

            return null;
        }

        return $this->stateBelongsToAnotherRail($request, $gateway, $state) ? null : $state; // GAP-284
    }

    /**
     * Make the stored checkout state the request, for the whole handler.
     *
     * WHY THIS IS A SECOND GUARD AND NOT A TIDY-UP. storedCheckoutState() decides WHICH array the
     * handler reads. It does not stop the handler reading `$request->x` instead, and five of these
     * handlers do -- on one branch only. Each splits on
     *
     *     if (! auth('customers')->user()) { ...guest... }
     *     elseif (! empty($customer_id))  { ...$request->merge($requests_data); ... }
     *
     * so the merge that reconciles the two runs for an AUTHENTICATED shopper and never for a
     * guest. On the guest arm every later `$request->customer_id` is the POSTED value: it becomes
     * `$order->customer_id`, the `product_order_id`, the UserCoupon owner, and the subject of
     * `Cart::where('customer_id', $request->customer_id)->delete()`.
     *
     * The stored-state guard cannot close that, because the attacker is a real guest with real
     * stored state -- they add one field to the return they were already making. Measured, before
     * this method existed: a guest return posting `customer_id=<victim>` wrote an order OWNED BY
     * THE VICTIM on cinetpay and easebuzz, and emptied the victim's basket on cinetpay,
     * easebuzz and khalti.
     *
     * WHY IT PINS TWO FIELDS SEPARATELY. `Request::merge()` can only overwrite a key the stored
     * state actually carries, so a field the state OMITS keeps whatever the caller posted -- and
     * both of the fields that matter are routinely omitted.
     *
     *   customer_id: a guest state carries none, because there was no customer to record. Merging
     *   alone would leave the posted id standing in exactly the case that matters. Pinned to
     *   `?? ''`, which every one of these handlers already reads as "a guest"
     *   (`!empty($request->customer_id) ? ... : 0`).
     *
     *   method_id: a checkout where the shopper chose no shipping method carries none, and the
     *   handlers then take the POSTED one -- `if (!empty($request->method_id))` ->
     *   `CartController::get_shipping_method()` -> `ShippingMethod::find($request->method_id)`
     *   -- which has no store predicate and whose model is NOT in
     *   config/tenancy.php's scoped_models. So the browser chose the shipping price, from any
     *   tenant's methods. MEASURED: a store-B 'Local pickup' method with cost '-500' posted on a
     *   store-A return put `-500.00SYP` into `orders.delivery_price` -- another tenant's figure,
     *   negative, and not even numeric, in a money column. The payable itself was unaffected
     *   (`$order->final_price` is built from the stored state's `cartlist_final_price` and the
     *   server's cart figures, never from `$delivery_price`), which is why this is recorded as a
     *   shipping-price and data-integrity defect and not as a payable manipulation. The brief
     *   names shipping price as the browser's to lose either way. Pinned to `?? ''`, which the
     *   handlers' own `if (!empty($requests_data['method_id']))` already treats as "no method".
     *
     * WHAT IT DOES NOT TOUCH. merge() only replaces keys the state holds. The gateway's own return
     * fields -- token, status, responsecode, transaction ids -- are not in the state, because the
     * state was captured at initiation, before the gateway answered; nor are the card fields
     * AuthorizeNet's form collects. All of those survive untouched, which is why this is safe to
     * apply unconditionally on a live checkout.
     */
    protected function adoptStoredCheckoutState(Request $request, array $state): void
    {
        $request->merge($state);
        $request->merge([
            'customer_id' => $state['customer_id'] ?? '',
            'method_id' => $state['method_id'] ?? '',
        ]);
    }

    /**
     * The key the storefront checkout stores its reward-redemption claim under.
     *
     * Written by the client's `clubPointApply` partial and, since D6 stage 1, OVERRIDDEN by
     * `PaymentController::processRewardPoints()` with the server's own decision.
     */
    public const REDEMPTION_FLAG_KEY = 'club_point_is_active';

    /**
     * WITHDRAW A REWARD REDEMPTION WHOSE PRICING CUSTOMER IS NOT THE CUSTOMER THE ORDER IS FOR.
     * `GAP-214`, and the open half of `GAP-203`.  Owner option (a), D6 stage 2.
     * =========================================================================================
     *
     * THE DEFECT, measured end to end by `Tests\Feature\Commerce\RewardRedemptionGatewayReturnGateTest`
     * on four rails. {@see self::adoptStoredCheckoutState()} pins `customer_id` to the value stored
     * at initiation, and every gateway return prices its reward discount from
     * `Customer::find($requests_data['customer_id'])` -- the STORED customer. But the order itself is
     * written for
     *
     *     $orderCustomerId = ! empty($request->customer_id) ? $request->customer_id : 0;
     *     if (auth('customers')->check()) { $orderCustomerId = auth('customers')->id(); }
     *
     * -- byte for byte, in all eight writers -- and the vendored `AddRewardClubPointLis` debits
     * `Customer::find($order['customer_id'])`, i.e. the ORDER's customer. So a shopper who starts a
     * checkout as **A** (eligible balance, flag stored `'on'`) and completes the return signed in as
     * **B** gets a discount priced from A's balance while B is debited. MEASURED on the parent
     * commit, a 100.00 basket with A holding 500 points and B holding 40:
     *
     *     orders.final_price  50.00     (50.00 off, priced from A's 500 points)
     *     orders.customer_id  B
     *     A  balance 500 -> 500, ledger rows 0      <- never spent, redeemable again
     *     B  balance  40 ->  10, used_points 40     <- B's whole balance taken for A's discount
     *
     * THE GUARD IS THEREFORE A COMPARISON AND NOT A THRESHOLD. `RewardPointDiscount::isRedeemable()`
     * cannot repair this: both customers may be perfectly eligible. What is wrong is that the figure
     * is priced from one balance and taken out of another.
     *
     * WHAT "REFUSED" MEANS, AND WHY IT IS A REMOVAL. The flag is deleted from the state array the
     * handler reads and the event is built from, so the handler's own
     * `isset(...) && == 'on'` test fails and the vendored listener takes its ACCRUAL branch. It is
     * NOT enough to skip the discount: `AddRewardClubPointLis:38` reads
     *
     *     $requests_data['club_point_is_active'] ?? '' == 'on' && ...
     *
     * which `??`'s precedence turns into `$flag ?? false` -- TRUTHY for `'off'` as well as `'on'`.
     * Leaving a refused flag standing would replace the order customer's whole balance and give
     * nothing for it, which is the mirror image of the defect and points at the customer. D6 stage 1
     * relies on `App\Listeners\NormaliseRewardRedemptionFlag` to strip `'off'` at dispatch; this
     * removal does not, so the refusal holds even if that listener is ever unregistered.
     * `final_amount_point` goes with it for the same reason the normaliser takes it: a future
     * upstream precedence fix must not read a stale posted total.
     *
     * AND THE REQUEST IS MERGED, NOT ONLY THE ARRAY. `Request::input()` is body + query, so a
     * `?club_point_is_active=on` copy survives a removal; the request therefore gets an explicit
     * `'off'` -- the same merge-not-removal shape the quote uses -- for anything downstream that
     * reads the bag (`event(new AddAdditionalFields($order, $request->all(), $store))` does).
     *
     * WHAT IT DOES NOT DO, deliberately:
     *
     *   - IT DOES NOT REFUSE THE RETURN. This application's rule is "refuse the DISCOUNT, not the
     *     ORDER" (`WebCheckoutCouponRedemptionTest` states it in its own premise and went red
     *     against a refusal), and at a gateway return the shopper has already paid: no order is the
     *     worst available outcome.
     *   - IT DOES NOT MOVE AN AMOUNT ON THE PATH THAT WORKS. That is the whole reason option (a) was
     *     chosen over option (b) of `docs/development/phase-5/PHASE-05-D6-WIRING-MEASUREMENT.md` §6,
     *     and `test_a_matching_customers_amounts_are_byte_for_byte_what_they_were` pins every money
     *     column and the vendored ledger row against figures measured before this guard existed.
     *   - IT DOES NOT CLOSE THE CHARGE / TOTAL DISAGREEMENT. On the refused path the gateway was
     *     asked for the discounted figure at initiation and the order now records the full one, so
     *     the order under-collects by the discount. That is §6 item 2's pre-existing divergence
     *     (quote and write disagree at every gateway return, in both directions) arriving in the
     *     open; it is visible to the merchant, where the silent point theft above was not. Option
     *     (b) -- re-price from the signed-in customer at the return -- is the alternative the owner
     *     did not take.
     *
     * WHERE IT IS CALLED FROM: immediately below `adoptStoredCheckoutState()`, in every return
     * writer, and the caller must take the array BACK -- `$requests_data = $this->withdraw...(...)`.
     * That placement is above every write, above the reward block and above the event, and it is the
     * first point at which the request's `customer_id` is the stored one.
     *
     * @param  string  $gateway  for the log line only, so a withdrawal names the arm it came from
     * @param  array<string, mixed>  $state  the server-stored checkout state
     * @return array<string, mixed>  the same state, with any untrustworthy redemption removed
     */
    protected function withdrawRedemptionFromASwitchedPrincipal(Request $request, string $gateway, array $state): array
    {
        /*
         * NOTHING CLAIMED, NOTHING TO WITHDRAW -- and nothing to log. Most returns carry no flag at
         * all, and a guard that warns on every one of them is a guard nobody reads.
         */
        if (! array_key_exists(self::REDEMPTION_FLAG_KEY, $state)) {
            return $state;
        }

        if ($this->returnWritesForTheStoredCustomer($request, $state)) {
            return $state;
        }

        /*
         * NEITHER CUSTOMER ID IS LOGGED AS A VALUE JUDGEMENT AND THE FLAG'S OWN VALUE IS NOT LOGGED
         * AT ALL: the ids are what a human needs to reconcile a real payment, the flag is the
         * caller's own string. `get_debug_type` says what arrived where a scalar was expected, which
         * is what tells a file part apart from a second account.
         */
        Log::warning('Gateway return: the reward redemption was withdrawn, the customer is not the one who initiated.', [
            'gateway' => $gateway,
            'path' => $request->path(),
            'method' => $request->method(),
            'ip' => $request->ip(),
            'stored_customer' => is_scalar($state['customer_id'] ?? null) ? (string) $state['customer_id'] : null,
            'stored_customer_type' => get_debug_type($state['customer_id'] ?? null),
            'authenticated_customer' => optional(auth('customers')->user())->id,
            'bag_customer_type' => get_debug_type($request->all()['customer_id'] ?? null),
            'store_id' => $state['store_id'] ?? null,
        ]);

        unset($state[self::REDEMPTION_FLAG_KEY], $state['final_amount_point']);

        $request->merge([self::REDEMPTION_FLAG_KEY => 'off']);

        return $state;
    }

    /**
     * Will this return's order be written for the very customer the discount is priced from?
     *
     * THE EXPRESSION IS THE WRITE'S OWN, not a paraphrase of it. All eight writers decide the
     * order's customer with `auth('customers')->id()` when a shopper holds that guard, and with
     * `! empty($request->customer_id) ? $request->customer_id : 0` when nobody does. A guard that
     * judged `$request->input('customer_id')` instead would be judging a different value from the
     * one the write reads -- which is exactly how D6 stage 1's first COD writer leaked.
     *
     * `auth('customers')` AND NOT `auth()`. The default guard is `web`: it is null for a shopper,
     * and for a visitor who also holds a panel login it answers for THAT MERCHANT. A merchant signed
     * into the panel must not turn a legitimate stored redemption into a refusal, and a merchant's
     * session must not be mistaken for the shopper's.
     *
     * THE FILE BAG IS CHECKED FIRST AND SEPARATELY, as `PaymentController::customerIdTheIntakeCannotTrust()`
     * does. `Request::all()` is `input()` merged with `allFiles()`, so a multipart part named
     * `customer_id` can stand in for the field the merge pinned. On Laravel 12
     * `mergeFilesWithInput()` only lets a file win where the input value is BLANK -- so a pinned
     * non-empty id hides the file from `all()` while a GUEST state's `''` does not, and the version
     * that is installed decides which. The file bag is the one place `Request::merge()` never
     * reaches, so reading it is version-independent. `allFiles()` also carries an ERRORED upload,
     * whose temporary name is `''` -- the id of a guest with no customer -- which `hasFile()` would
     * drop. No cast is reached for any of these, so a `customer_id[]` array cannot turn this guard
     * itself into the "Array to string conversion" 500 that stage 1's first version produced.
     *
     * A legitimate gateway return has no reason to upload a part called `customer_id`, so this
     * refuses the redemption even where the two ids would otherwise agree. It is the narrow reading
     * of §3 item 6's recorded known limit -- *"the gateway returns pin `customer_id` with a merge
     * too and are exposed to the same trick"* -- which was reasoned there and is executed here.
     *
     * A POSITIVE INTEGER, VALIDATED AND NOT CAST, AND IT IS ONE STATEMENT ON PURPOSE. `Customer::find(0)`
     * is null and the vendored listener dereferences it, so `'0' === '0'` is two ways of saying "a
     * guest" rather than an agreement about a customer -- and it is the ONLY "nobody agrees with
     * nobody" this code can reach, because `$writes` falls back to the literal `0` and never to `''`.
     * `filter_var(..., FILTER_VALIDATE_INT)` rather than `(int)` for the reason `GAP-335` measured on
     * the same question: `(int) '5abc'` is 5, so a cast ADMITS a junk id that happens to lead with a
     * real one. Both sides go through it, so a stored `5` and a bag `'5'` are the same customer while
     * `'5abc'` and `5` are not.
     *
     * AN EARLIER VERSION SPLIT THIS INTO `$stored === '' || $stored === '0'` AND MUTATION PROVED THE
     * FIRST HALF DEAD: with the empty half removed, a guest state's `''` is still refused by the
     * identity comparison below, because `$writes` is `0` there and the two never agree. Two
     * mutually-covering tests, one removable invisibly, is what `RewardPointDiscount::for()`'s own
     * docblock calls a trap rather than depth. One statement, pinned by one case (a stored id of
     * ZERO, which the comparison alone WOULD admit). `! is_int()` rather than `=== false` because
     * `false < 1` is already TRUE in PHP -- comparing a bool with an int converts the int -- so the
     * two operands of this one `if` are a single question and the roster says so (M15) instead of
     * letting the second read as an independent control.
     *
     * @param  array<string, mixed>  $state
     */
    private function returnWritesForTheStoredCustomer(Request $request, array $state): bool
    {
        if (array_key_exists('customer_id', $request->allFiles())) {
            return false;
        }

        $stored = $state['customer_id'] ?? '';
        $writes = auth('customers')->check()
            ? auth('customers')->id()
            : (! empty($request->customer_id) ? $request->customer_id : 0);

        if (! is_scalar($stored) || ! is_scalar($writes)) {
            return false;
        }

        $storedId = filter_var(trim((string) $stored), FILTER_VALIDATE_INT);
        $writesId = filter_var(trim((string) $writes), FILTER_VALIDATE_INT);

        // LOAD-BEARING, AND THE ONLY THING THE COMPARISON BELOW CANNOT DO: `0 === 0` is an agreement
        // between two guests, and the listener debits `Customer::find(0)`, which is null.
        if (! is_int($storedId) || $storedId < 1) {
            return false;
        }

        return $storedId === $writesId;
    }

    /**
     * Claim this return, so one checkout and one payment can produce at most one order.
     *
     * P1-PAY-02. WHAT THE SESSION ALREADY DOES, AND WHERE IT STOPS. Each of these handlers calls
     * `Session::forget()` immediately after reading the state, so a SEQUENTIAL replay from the
     * same browser finds nothing and is refused. GatewayReturnTrustBoundaryTest::
     * test_replaying_a_return_cannot_multiply_orders pins exactly that, and its own docblock says
     * what it does not pin: "It does NOT claim the handlers have an idempotency key. They do not:
     * the only thing stopping a replay is that the session entry is gone."
     *
     * THE SESSION CANNOT STOP TWO RETURNS THAT OVERLAP, and that is the gap. Laravel does not
     * hold a session lock for the life of a request unless a route asks for one, and none of
     * these does. Two returns for the same payment -- a shopper's double submit, a browser
     * retry, a gateway that pokes the return URL while the browser is also on it -- both READ the
     * state before either WRITES the forget, so both proceed. That is the same read-check-use
     * straddle already fixed on the Paymera path (see PaymentController::freshPaymeraPendingOrNull),
     * where it was measured to produce a second order, a second stock decrement and a second
     * wallet credit. The six handlers here were never given the equivalent.
     *
     * SO THE CLAIM LIVES OUTSIDE THE SESSION. `Cache::add()` is insert-if-absent: on the database
     * store this project runs in production (CACHE_STORE=database) it is an INSERT that the
     * primary key rejects on the second caller, decided by the engine rather than by PHP. Exactly
     * one of two overlapping returns can take a given key.
     *
     * TWO KEYS, BECAUSE THEY ANSWER DIFFERENT QUESTIONS.
     *
     *   checkout -- the nonce PaymentService::process() stamped at initiation. "One checkout
     *   produces at most one order." Present on every gateway.
     *
     *   payment -- the gateway's own transaction reference. "One payment produces at most one
     *   order." This is the one the nonce cannot answer: a shopper who completes checkout A, then
     *   starts checkout B and replays A's return, arrives with a FRESH nonce, and only the
     *   payment reference ties the two returns together.
     *
     * THE PAYMENT KEY COVERS THREE OF THE EIGHT, AND THE OTHER FIVE ARE A FINDING, NOT AN
     * OMISSION. (It read "two of the six" until 2026-12-01 -- written when six returns were
     * guarded and before `GAP-285` taught the reader the multi-rail `tap_id`, so BOTH terms had
     * moved. The figure is asserted now, in
     * `GatewayReplayGuardCensusTest::test_the_gateways_that_supply_a_transaction_reference_are_the_three_named_here`,
     * because this is the third place the same arithmetic went stale.)
     *
     * See {@see gatewayTransactionIdentity()}: khalti, cinetpay and the multi-rail return read a
     * transaction reference from their own return. The remaining five decide on a request field or
     * on nothing, which is the unverified-payment exposure already recorded as an owner blocker --
     * for those, a replayed return is not the first problem.
     *
     * FAIL-CLOSED ON A PARTIAL CLAIM, deliberately. If the checkout key is taken and the payment
     * key is already held, the checkout key is NOT released: this checkout is spent either way,
     * and un-refusing it to keep two cache entries tidy would be the wrong direction for a money
     * control.
     *
     * WHERE THIS MAY BE CALLED FROM, and it is a rule the first version of this change broke on
     * two handlers. A claim is CONSUMED, so it may only be taken on a path that is about to take
     * money or write an order. Two handlers deliberately let a shopper come back to the same
     * stored state -- NMIPayController puts the state back when a card is DECLINED, and
     * PaymentController::getProductStatus returns early, state intact, when PhonePe or toyyibpay
     * report a payment that is still PENDING. Claiming above those exits burned the claim on a
     * visit that took no money, and the shopper's genuine retry was then refused as a replay. An
     * independent review of this change caught both. So: take the claim as late as possible while
     * still above every write, and where a handler restores the state for a retry, release the
     * claim with releaseGatewayReturnClaim() in the same breath.
     *
     * FAIL-OPEN WHEN THERE IS NOTHING TO CLAIM, also deliberately, and bounded. A checkout
     * initiated before this code shipped carries no nonce, and on a gateway with no reference
     * there is then no key at all. Refusing those would turn a deploy into a wave of failed
     * returns on real payments; they fall back to the session control that has always been there,
     * and the fallback is logged so the window is measurable rather than invisible.
     *
     * `$durable = false` IS FOR ONE CALLER AND ONE REASON, AND IT IS A REAL RESIDUAL, NOT A
     * SWITCH. `P01-D2`'s durable claim has NO RELEASE: owner decision **D-29.4** forbids releasing
     * a replay claim unsafely, `GatewayReference` has no `release()` method, and
     * `UnreconciledCaptureReviewTest::test_the_service_still_offers_no_way_to_settle_a_capture`
     * asserts that absence by name. But `releaseGatewayReturnClaim()` has exactly ONE call site in
     * all of `app/` — `NMIPayController`'s DECLINED-CARD branch, which puts the stored state back
     * so a mistyped CVV does not kill the checkout. NMI takes its claim BEFORE the charge, so a
     * durable row there would survive the release and refuse the shopper's genuine retry.
     * MEASURED: `UnguardedOrderWriterTrustBoundaryTest::test_a_declined_card_leaves_the_checkout_retryable`
     * went red on exactly that, which is how this parameter came to exist. So NMI keeps the cache
     * claim alone — its status quo, no regression — and is named as the one guarded return the
     * durable claim does not cover.
     *
     * @param  array<string, mixed>  $state  the server-stored checkout state
     * @param  bool  $durable  false ONLY on a path that may release its claim; see above
     * @return bool  true if this return may proceed; false if it is a replay
     */
    protected function claimGatewayReturn(Request $request, string $gateway, array $state, bool $durable = true): bool
    {
        $this->gatewayReturnRefusalReason = self::REFUSED_REPLAY;

        $identity = $this->gatewayTransactionIdentity($request, $gateway);

        if ($identity['unusable']) {
            /*
             * `B2` OF THE FOURTH REVIEW. This gateway SENDS a transaction reference and this
             * delivery did not carry a usable one -- absent, the wrong type, or nothing but
             * padding. Read as "no identity" that fell back to the checkout nonce alone, which a
             * FRESH checkout supplies afresh, so replaying an old payment with the field dropped
             * or sent as `cpm_trans_id[]=x` wrote a second order. Refused BEFORE any claim is
             * taken, so neither layer records anything for a return that is not going to proceed.
             */
            $this->gatewayReturnRefusalReason = self::REFUSED_IDENTITY_UNUSABLE;

            Log::warning('Gateway return refused: the payment identity is absent or unusable.', [
                'gateway' => $gateway,
                'path' => $request->path(),
                'ip' => $request->ip(),
                'reason' => 'P01-D2 / B2. This gateway sends a transaction reference and this '
                    . 'delivery carried none that can be used as a key, so the claim would have '
                    . 'rested on the checkout nonce alone -- which a fresh checkout replaying an '
                    . 'old payment supplies afresh. Refusing is the detectable direction; failing '
                    . 'open here produces a second order and a second stock decrement.',
            ]);

            return false;
        }

        $keys = $this->gatewayReturnClaimKeys($request, $gateway, $state);

        if ($keys === []) {
            Log::warning('Gateway return carries no claimable identity; falling back to the session control alone.', [
                'gateway' => $gateway,
                'path' => $request->path(),
                'reason' => 'the stored state carries no checkout nonce and this gateway supplies no transaction reference',
            ]);

            return true;
        }

        foreach ($keys as $kind => $key) {
            if (Cache::add($key, $gateway, self::GATEWAY_RETURN_CLAIM_TTL)) {
                continue;
            }

            Log::warning('Gateway return refused: already claimed.', [
                'gateway' => $gateway,
                'claim' => $kind,
                'path' => $request->path(),
                'ip' => $request->ip(),
                'authenticated_customer' => optional(auth('customers')->user())->id,
            ]);

            return false;
        }

        return $durable
            ? $this->claimGatewayReturnDurably($request, $gateway, $state)
            : true;
    }

    /**
     * `P01-D2` — THE SAME CLAIM, IN THE DATABASE, BECAUSE A CACHE CLAIM HAS A LIFETIME.
     * =============================================================================================
     *
     * The cache claim above is a real control and is deliberately left exactly where it is: FIRST,
     * unchanged, and still the thing that answers most replays. What it cannot do is outlive its
     * own TTL. `GATEWAY_RETURN_CLAIM_TTL` is 48 hours, in a store `CACHE_STORE` can flush, evict
     * or lose to a redeploy — and once the key is gone the replay met NOTHING.
     *
     * MEASURED, not argued. `GatewayReturnDurableClaimTest` drives the four gateway returns whose
     * writer is reachable in this environment: a genuine return, then `Cache::flush()`, then the
     * same return with its state supplied again — the shape a gateway's own webhook re-delivery or
     * an operator re-driving a stuck return takes. Before this method existed **all four wrote a
     * SECOND ORDER.** That is `P01-D2`'s criterion — *"replay of a gateway return cannot produce a
     * second order or a second charge"* — and `GAP-009`'s own next action was to name which writers
     * the claim actually covers.
     *
     * THE IDENTITY IS THE ONE THE CACHE CLAIM ALREADY USES, which is the whole argument for this
     * being the approved requirement rather than a new rule: `App\Services\GatewayReference` is
     * what `P01-D2` names as its implementation, and this makes the EXISTING control durable rather
     * than inventing a second one. Preference order, and it matters:
     *
     *   1. the gateway's own transaction reference, where the gateway sends one — khalti, cinetpay
     *      and the multi-rail return. This is what `order_gateway_references` is FOR: it binds a
     *      gateway capture to an order, and the capture's own id is the honest key.
     *   2. otherwise the server's `checkout_nonce`, stamped once per checkout by
     *      `PaymentService::process()` and inherited by every branch — written as
     *      `checkout:<uuid>` so a row keyed on OUR identifier can never be mistaken for a row
     *      keyed on a gateway's. The prefix is the whole reason a reader can tell them apart.
     *
     * ONE ROW PER IDENTITY, NOT ONE PER RETURN -- AND THIS PARAGRAPH SAID THE OPPOSITE UNTIL
     * `B2` OF THE THIRD REVIEW. It said "one row per return, not one per key", on the argument that
     * two rows would make `GatewayReference::unreconciled()` double-count one capture. The argument
     * is sound about the queue and wrong about the control: keying one row on a PREFERENCE made the
     * durable layer refuse strictly fewer replays than the cache claim it backs up. Every identity
     * is claimed; the queue cost is paid and stated at the call site.
     *
     * FAIL-OPEN ON EVERYTHING EXCEPT A REPLAY, and the three shapes are not the same. The table
     * absent (the production state by owner decision, the migration being a no-op there), an
     * unusable store or reference, and a store fault all answer *proceed* — `claimState()` logs the
     * first and third itself. Only `CLAIM_REPLAY` refuses, and only `CLAIM_RECORDED` registers a
     * binding, because the other three wrote no row for the observer to bind.
     *
     * NOTHING HERE MOVES MONEY OR STOCK. `capture_state` stays `UNKNOWN`: this method knows a
     * return ARRIVED, not that a capture succeeded, and owner decision **D-29.4** — *"a merchant's
     * statement alone is not payment proof"* — reserves that judgement to the verification path.
     * No `payment_status`, no stock, no claim release, no refund.
     *
     * @param  array<string, mixed>  $state  the server-stored checkout state
     * @return bool  true if this return may proceed; false if the database recognises it as a replay
     */
    private function claimGatewayReturnDurably(Request $request, string $gateway, array $state): bool
    {
        $storeId = $state['store_id'] ?? null;

        if (! is_numeric($storeId) || (int) $storeId <= 0) {
            /*
             * No store in the stored state. `GatewayReference::usable()` would refuse this anyway
             * and answer CLAIM_UNPROTECTED_UNUSABLE_INPUT, so the outcome is identical -- but
             * returning here keeps the reason readable instead of relying on a service's internal
             * guard to express it.
             */
            return true;
        }

        $identities = $this->durableGatewayIdentities($request, $gateway, $state);

        /*
         * `B2` OF THE THIRD INDEPENDENT FINANCIAL REVIEW — CLAIM *EVERY* IDENTITY, NOT A PREFERRED
         * ONE.
         *
         * The first version keyed ONE row on a PREFERENCE: the gateway's reference if the delivery
         * carried one, else the checkout nonce. Two deliveries of the same return differing only in
         * that field therefore keyed on DIFFERENT values and neither recognised the other.
         * MEASURED through the real cinetpay route with the cache flushed: WITH `cpm_trans_id` then
         * WITHOUT wrote a SECOND ORDER, and the reverse likewise.
         *
         * That made the durable layer STRICTLY WEAKER than the control it backs up -- the cache
         * claim takes both identities as separate keys and refuses the thinner delivery -- so the
         * backstop failed in exactly the window it exists for.
         *
         * AND A SECOND ATTEMPT AT A ONE-ROW FIX WAS MEASURED AND REJECTED, which is worth
         * recording because it looks sufficient. Reading the OTHER identity before claiming closes
         * the "nonce then reference" direction and NOT "reference then nonce": a thinner delivery
         * carries no alternate to ask about, so there is nothing to check. Choosing the nonce as
         * the always-present primary closes both of those and reopens the one this trait's own
         * docblock calls the payment key's whole purpose -- a shopper who completes checkout A,
         * starts checkout B and replays A's return arrives with a FRESH nonce, and only the
         * gateway reference ties the two together. No single row covers all three.
         *
         * SO EVERY IDENTITY IS CLAIMED, and ANY of them being a replay refuses the return. The
         * unique key is `(store_id, gateway, reference)`, so the identities cannot collide with
         * each other; `order_id` carries only a plain index, so two rows may point at one order,
         * which is why `bindPendingGatewayClaim()` binds all of them.
         *
         * THE QUEUE COST IS STATED RATHER THAN HIDDEN: a capture that produces NO order leaves one
         * `unreconciled()` row per identity instead of one. That is a cosmetic duplicate of the
         * same capture, not a wrong figure, and it only appears in the case the queue exists to
         * surface. A successful checkout binds every row, so the queue stays empty --
         * `test_a_successful_return_leaves_nothing_in_the_operator_review_queue` drives that.
         */
        if ($identities['all'] === []) {
            /*
             * UNREACHABLE BY CONSTRUCTION TODAY, and kept for the reason its own pin records:
             * `claimGatewayReturn()` returns early when `gatewayReturnClaimKeys()` yields nothing,
             * and that helper reads the same sources this one does. See
             * `GatewayReplayGuardCensusTest::test_premise_both_claims_key_on_the_same_two_sources`.
             */
            return true;
        }

        /*
         * FINDING 4 OF THE FOURTH REVIEW -- READ EVERY IDENTITY BEFORE INSERTING ANY.
         * ---------------------------------------------------------------------------------------
         * INTRODUCED BY THE B2 FIX, which is why it is recorded here rather than quietly removed.
         * Claiming every identity in one pass meant the loop INSERTED rows for the identities
         * before the replay it then refused on -- and `$recorded` is discarded on that return, so
         * `remember()` never ran, `bindPendingGatewayClaim()` had nothing to bind, and the row sat
         * in `GatewayReference::unreconciled()` FOR EVER. There is no `settle()` by owner decision
         * D-29.4, so nothing could clear it. Any shopper who can complete one checkout could
         * create unbounded orphan rows, one per attempt, each DISPLAYING an attacker-chosen string
         * on the merchant's reconciliation screen.
         *
         * THIS IS B3'S SHAPE AND NOT B3'S CAUSE. B3 (owner decision `J67`) arises from one
         * legitimate partial-payment branch and is bounded by it; this was shopper-driven and
         * unbounded.
         *
         * A READ-ONLY PASS, NOT A TRANSACTION. Cheaper, and it needs no savepoint on a path that
         * may already be inside one. IT IS NOT A SUBSTITUTE FOR CLAIMING EVERY IDENTITY -- the
         * shape this trait's call-site docblock records measuring and rejecting -- it is only an
         * ordering change: the claims below are unchanged and the insert's own unique violation
         * remains the authority on what is a replay.
         *
         * THE RESIDUAL, since a read then an insert is not atomic: two returns racing on the same
         * reference can both read clean, and the loser then meets `CLAIM_REPLAY` at the insert
         * below and leaves the rows it had already written. That is at most one orphan per genuine
         * concurrent race, against one per attacker attempt before this pass existed, and it is
         * the same window the cache claim has always had.
         */
        foreach ($identities['all'] as $reference) {
            if (! \App\Services\GatewayReference::recorded((int) $storeId, $gateway, $reference)) {
                continue;
            }

            Log::warning('Gateway return refused: a durable reference for this capture is already recorded.', [
                'gateway' => $gateway,
                'store_id' => (int) $storeId,
                'path' => $request->path(),
                'ip' => $request->ip(),
                'reason' => 'P01-D2 / finding 4. Every identity is READ before any is written, so '
                    . 'a refused replay writes nothing and leaves no unbindable row in the '
                    . 'operator review queue.',
            ]);

            return false;
        }

        $recorded = [];

        foreach ($identities['all'] as $reference) {
            $outcome = \App\Services\GatewayReference::claimState(
                (int) $storeId,
                $gateway,
                $reference,
                $this->durableGatewayAmount($state),
                \App\Services\GatewayReference::UNKNOWN
            );

            if (\App\Services\GatewayReference::isReplay($outcome)) {
                Log::warning('Gateway return refused: the durable reference is already recorded.', [
                    'gateway' => $gateway,
                    'store_id' => (int) $storeId,
                    'path' => $request->path(),
                    'ip' => $request->ip(),
                    'reason' => 'P01-D2 / B2. order_gateway_references already holds this capture '
                        . 'under one of its identities, so this return has been seen before even '
                        . 'though the cache claim had lapsed. EVERY identity is claimed, so a '
                        . 'delivery that omits one cannot key on the other and escape.',
                ]);

                return false;
            }

            if (\App\Services\GatewayReference::isProtected($outcome)) {
                $recorded[] = $reference;
            }
        }

        if ($recorded !== []) {
            /* Rows exist, so there is something for `OrderObserver::created()` to bind. The three
               UNPROTECTED_* outcomes wrote nothing and are not registered. */
            app(\App\Support\Commerce\PendingGatewayClaim::class)
                ->remember((int) $storeId, $gateway, $recorded);
        }

        return true;
    }

    /**
     * The identity the durable row is keyed on: the gateway's reference, else our own nonce.
     *
     * THE PREFIX ON THE NONCE IS NOT COSMETIC. `order_gateway_references.reference` means "the
     * gateway's reference for this capture" wherever a gateway supplies one, and four of the seven
     * guarded returns supply none (see {@see gatewayTransactionReference()} -- that is a recorded
     * finding about those gateways, not an omission here). Writing a bare UUID into the same column
     * would leave a reader unable to tell a Khalti token from a Store Syria checkout id, in a table
     * an operator reads to chase unreconciled money. `checkout:` says which it is, in the value, so
     * no schema change and no second column is needed to keep the two honest.
     *
     * @param  array<string, mixed>  $state
     */
    private function durableGatewayReference(Request $request, string $gateway, array $state): ?string
    {
        return $this->durableGatewayIdentities($request, $gateway, $state)['primary'];
    }

    /**
     * EVERY identity this return can be known by — the one it is claimed under, and the others.
     *
     * `B2`: the cache claim keys on BOTH the checkout nonce and the gateway's transaction
     * reference, as separate entries, because this trait's own docblock says they answer different
     * questions. THE DURABLE CLAIM NOW DOES THE SAME -- a row per identity, every one of them
     * claimed. (This paragraph used to end "so it claims under the PRIMARY identity and READS the
     * alternates", which is the one-row design `B2` measured and refuted; it is corrected rather
     * than deleted because the superseded reasoning is what a reader will otherwise re-invent.)
     *
     * PRIMARY IS THE GATEWAY'S OWN REFERENCE WHERE IT SENDS ONE. That is what
     * `order_gateway_references` is for, and it is the identity that survives a shopper starting a
     * second checkout — the nonce does not. The nonce is the fallback, written as
     * `checkout:<uuid>` so a row keyed on OUR identifier can never be read as a gateway's.
     *
     * `all` IS EVERY IDENTITY, and every one of them is CLAIMED -- see the call site for why no
     * single row covers the three replay shapes. It is a LIST rather than a pair so that adding a
     * third source -- the shape `F4` of the same review warns about -- extends the claim instead of
     * silently bypassing it. `primary` is kept only for `durableGatewayReference()`, which the
     * census and the row-shape assertions read.
     *
     * @param  array<string, mixed>  $state
     * @return array{primary: string|null, all: array<int, string>}
     */
    private function durableGatewayIdentities(Request $request, string $gateway, array $state): array
    {
        $candidates = [];

        $reference = $this->gatewayTransactionReference($request, $gateway);

        if ($reference !== null) {
            $candidates[] = $this->boundedDurableReference($reference);
        }

        /*
         * `P04-PAY-01` — THE THIRD SOURCE THIS METHOD'S OWN DOCBLOCK INVITES, and it is here rather
         * than in `gatewayTransactionIdentity()` because it is NOT read from this request.
         *
         * Two rails parse the provider's reference in an EARLIER request and used to drop it:
         * `PowertranzPaymentController::storeGetPowertranzStatus()` reads `$request->SpiToken`,
         * POSTs it to Powertranz and then redirects to `store.payment.status`; and
         * `SenangPayController::paymentCallback()` reads `$request->transaction_id`, stores it in
         * `plan_orders.txn_id` on its PLAN branch and drops it on the storefront branch. Both now
         * leave it in the checkout state, which the server owns -- see
         * `App\Support\Commerce\ProviderCaptureReference` for why the state and not a row.
         *
         * IT IS NOT A NEW REFUSAL. `gatewayTransactionIdentity()` refuses a reference that is
         * PRESENT and not a scalar, because such a delivery is an attacker switching the payment key
         * off. This value never comes from a request, so there is no such delivery to refuse: it is
         * either a usable string the server parsed or it is absent, and `fromCheckoutState()`
         * answers null for anything else. A rail that leaves none behaves exactly as before.
         *
         * RANKED BELOW THE RETURN-BORNE REFERENCE AND ABOVE THE NONCE. `primary` is what
         * `order_gateway_references.reference` carries for the row an operator reads, and this IS
         * the gateway's own reference, so it outranks our `checkout:` fallback for the reason the
         * docblock above gives -- it survives a shopper starting a second checkout and the nonce
         * does not. It stays below a reference read from the return itself, which is the later and
         * therefore more authoritative statement about the same payment.
         */
        $carried = \App\Support\Commerce\ProviderCaptureReference::fromCheckoutState($state);

        if ($carried !== null) {
            $candidates[] = $this->boundedDurableReference($carried);
        }

        $nonce = $state[self::CHECKOUT_NONCE_KEY] ?? null;

        if (is_string($nonce) && trim($nonce) !== '') {
            $candidates[] = $this->boundedDurableReference('checkout:' . trim($nonce));
        }

        return [
            'primary' => $candidates[0] ?? null,
            'all' => array_values(array_unique($candidates)),
        ];
    }
    /**
     * `F9` — A REQUEST-DERIVED REFERENCE THAT CANNOT OVERFLOW `varchar(191)`.
     *
     * `order_gateway_references.reference` is `varchar(191)` and these values come from the
     * REQUEST (`cpm_trans_id`, `payload.token`, `tap_id`). Unbounded, an over-length value behaves
     * differently on each connection and both are bad:
     *
     *   - `mysql` (`strict => false`): it TRUNCATES, so two distinct references sharing their first
     *     191 characters collide on the unique key and a LEGITIMATE payment is refused as a replay.
     *   - `mariadb` (`strict => true`, **and production is MariaDB**): the insert raises a
     *     `QueryException` whose SQLSTATE is not `23000`, which `GatewayReference::claimState()`
     *     classifies as `CLAIM_UNPROTECTED_STORE_FAULT` and **fails open** -- so a shopper could
     *     switch the durable claim off for their own return by sending a long reference.
     *
     * The cache claim has neither property because it `sha1()`s its input, so without this the
     * durable layer was weaker than the control it backs up, at the CALLER's choosing.
     *
     * NOT A BLANKET HASH, AND THAT IS THE DESIGN DECISION. `StoreFinanceController` SHOWS this
     * column to the merchant so they can reconcile a capture against the gateway's own dashboard;
     * hashing every reference would close this hole and take that away. A reference that fits is
     * therefore stored VERBATIM, and only one that does not is replaced by a `sha1:`-prefixed
     * digest -- deterministic, so a replay of the same long reference still collides correctly, and
     * collision-resistant, so two different long references do not. The prefix means an operator
     * sees a digest rather than wondering why a value looks cut.
     *
     * BOUNDED IN BYTES, NOT CHARACTERS. `varchar(191)` counts CHARACTERS under utf8mb4 while
     * `strlen()` counts BYTES, and bytes are always >= characters -- so a byte-length within the
     * limit guarantees the value fits whatever the column's charset turns out to be. It may digest
     * an exotic multi-byte reference that would have fitted, which costs readability for a value no
     * gateway sends and never truncates or throws.
     *
     * WHAT IS NOT COVERED, stated rather than implied: `GatewayReference::claim()` itself is still
     * unbounded for any other caller. Today every production caller is this trait, so the gateway
     * return path is bounded; bounding the service would widen the change beyond this slice and is
     * recorded as the next step.
     */
    private function boundedDurableReference(string $reference): string
    {
        /* 191 is the column, and this project's established ceiling for an indexed string. */
        if (strlen($reference) <= 191) {
            return $reference;
        }

        Log::warning('Gateway reference exceeded the column and was recorded as a digest.', [
            'bytes' => strlen($reference),
            'reason' => 'F9. reference is varchar(191) and this value is request-derived. '
                . 'Truncating would collide two distinct references and refuse a legitimate '
                . 'payment; throwing would be classified as a store fault and fail the claim '
                . 'OPEN. A deterministic digest does neither.',
        ]);

        return 'sha1:' . sha1($reference);
    }

    /**
     * `P04-PAY-01` — RECORD A PROVIDER REFERENCE THAT THIS REQUEST PARSED *AFTER* TAKING ITS CLAIM.
     *
     * ONE RAIL NEEDS THIS AND THE REASON IS STRUCTURAL, NOT STYLISTIC.
     * `AuthorizeNetPaymnetController::getOrderPaymentStatus()` is not a return that reads a
     * gateway's answer out of the request: it BUILDS the authCaptureTransaction and sends it, so
     * Authorize.Net's own transaction id arrives in `$tresponse` about a thousand lines BELOW the
     * `claimGatewayReturn()` at the top of the handler. The state-carried route
     * (`App\Support\Commerce\ProviderCaptureReference`) cannot serve it, because that value has to
     * be in the state before the claim is taken, and the claim is taken before the capture.
     *
     * AND THE FIELD WAS ALREADY BEING PARSED, INTO PROSE. That handler already calls
     * `$tresponse->getTransId()` -- the value went into the free text of a
     * `PaymentVerificationResult` message and nowhere else, so the provider's reference for a real
     * capture was readable in a log sentence and absent from every column an operator can query.
     * That is lane D's `plan_orders.txn_id` defect on the storefront side of the house: a reference
     * that is parsed and then not stored.
     *
     * IT RECORDS; IT NEVER REFUSES. Every other use of `GatewayReference` in this trait is a GATE,
     * and a gate here would be wrong in the one direction that costs real money: this runs after an
     * approved capture, so refusing would leave the shopper's money taken and no order written --
     * strictly worse than the duplicate it would prevent, and the duplicate is already refused by
     * the nonce claim taken at the top of the same handler. A replay outcome is therefore LOGGED
     * and the handler carries on.
     *
     * THE STORE COMES FROM THE STORED STATE, never from the request. `$state['store_id']` was
     * written by the server at checkout; a `store_id` read from the caller is not a tenant check,
     * it only compares the caller's own two values.
     *
     * @param  array<string, mixed>  $state  the stored checkout state the claim was taken from
     */
    protected function recordProviderCaptureReference(string $gateway, array $state, $reference): void
    {
        if (! is_string($reference) && ! is_int($reference)) {
            return;
        }

        $reference = $this->normalisedGatewayIdentity((string) $reference);

        if ($reference === '') {
            return;
        }

        /*
         * NO STORE-ID GUARD HERE, AND ITS ABSENCE IS THE DELIBERATE PART.
         *
         * The first cut of this method opened with
         * `if (! is_numeric($storeId) || (int) $storeId <= 0) { return; }`, which is
         * `GatewayReference::usable()`'s predicate character for character. A mutation that
         * deleted it SURVIVED the regression suite -- correctly, because the service refuses the
         * same inputs one call later -- and that is this project's standing rule arriving in
         * practice: two guards that make each other untestable are not twice as safe. Deleting the
         * copy and asserting the one that remains is the correction.
         *
         * IT ALSO IMPROVED THE OBSERVABILITY, which is why the duplicate was worse than redundant
         * rather than merely redundant: the copy returned SILENTLY, while `claimState()` logs the
         * same case at `warning` with its reason and calls it what it is -- a programming error in
         * the caller. The raw value is passed rather than `(int)` cast, so that log names what the
         * state actually held instead of the `0` a cast would make of it.
         * `ProviderCaptureReferencePersistedTest` keys that case on the service's own message.
         */
        $storeId = $state['store_id'] ?? null;

        /* The single home of the `varchar(191)` rule -- see `boundedDurableReference()` (`F9`). */
        $reference = $this->boundedDurableReference($reference);

        $outcome = \App\Services\GatewayReference::claimState(
            $storeId,
            $gateway,
            $reference,
            $this->durableGatewayAmount($state),
            \App\Services\GatewayReference::CONFIRMED
        );

        if (\App\Services\GatewayReference::isReplay($outcome)) {
            Log::warning('Provider capture reference already recorded for this store and gateway.', [
                'gateway' => $gateway,
                'store_id' => (int) $storeId,
                'reason' => 'P04-PAY-01. Recorded, not refused: this runs after an approved '
                    . 'capture, so refusing would leave money taken and no order. The replay '
                    . 'itself is already refused by the claim at the top of this handler.',
            ]);

            return;
        }

        if (! \App\Services\GatewayReference::isProtected($outcome)) {
            /* No row was written (the three UNPROTECTED_* outcomes, each already logged by the
               service with its own reason), so there is nothing for the observer to bind. */
            return;
        }

        app(\App\Support\Commerce\PendingGatewayClaim::class)
            ->alsoRemember((int) $storeId, $gateway, [$reference]);
    }

    /**
     * What the SERVER believes this checkout was worth, for the review queue's row.
     *
     * `cartlist_final_price` from the stored state -- never a posted amount, which is the defect
     * this whole trait exists to close. It is recorded so an operator chasing an unreconciled
     * capture has a figure to chase it with; nothing reads it as a total, and `GatewayReference`
     * has no method that could.
     *
     * @param  array<string, mixed>  $state
     */
    private function durableGatewayAmount(array $state): ?string
    {
        $amount = $state['cartlist_final_price'] ?? null;

        return is_numeric($amount) ? (string) $amount : null;
    }

    /**
     * Give the claim back, because this return did not take money after all.
     *
     * THE ONE LEGITIMATE REASON TO CALL THIS: the handler is putting the stored checkout state
     * BACK so the shopper can try again. A declined card is the case that forced it to exist --
     * NMIPayController consumes the state before the charge so a replay cannot reach the gateway
     * twice, and restores it when `chargeSale` returns a decline, because nothing was captured
     * and a mistyped CVV must not kill the checkout. Without a matching release the claim stayed
     * taken and the retry met "This payment has already been recorded against an order" for an
     * order that was never written.
     *
     * IT IS NOT A GENERAL UNDO. Calling it after an order row, a stock movement or a capture
     * would re-open exactly the replay this control closes. Call it only where the state itself
     * is being restored, and only on a branch where no money moved.
     *
     * @param  array<string, mixed>  $state  the same state the claim was taken from
     */
    protected function releaseGatewayReturnClaim(Request $request, string $gateway, array $state): void
    {
        foreach ($this->gatewayReturnClaimKeys($request, $gateway, $state) as $key) {
            Cache::forget($key);
        }
    }

    /**
     * The keys this return must hold before it may write anything.
     *
     * Hashed rather than stored raw: a gateway transaction reference is payment metadata, and a
     * cache row is read by anyone who can read the cache table.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, string>  kind => key, empty when nothing identifies this return
     */
    private function gatewayReturnClaimKeys(Request $request, string $gateway, array $state): array
    {
        $keys = [];

        $nonce = $state[self::CHECKOUT_NONCE_KEY] ?? null;
        if (is_string($nonce) && trim($nonce) !== '') {
            $keys['checkout'] = 'gateway-return-claim:checkout:' . sha1(trim($nonce));
        }

        $reference = $this->gatewayTransactionReference($request, $gateway);
        if ($reference !== null) {
            /*
             * SCOPED BY STORE, although no live collision was found. A review traced both
             * references and neither can collide across tenants today -- cpm_trans_id is minted
             * by this platform per payment (`PaymentService::processCinetPay()`) and khalti's
             * token is the gateway's own per-payment value -- so this closes a CLASS rather than a
             * hole: a
             * gateway added later whose reference is a per-merchant sequence ("order 1001") would
             * otherwise let one tenant's payment deny another's. The store comes from the stored
             * state, which the server wrote; it is never the caller's.
             */
            $storeId = $state['store_id'] ?? '';
            $storeId = is_scalar($storeId) ? trim((string) $storeId) : '';

            $keys['payment'] = 'gateway-return-claim:payment:' . $gateway . ':'
                . ($storeId === '' ? 'no-store' : $storeId) . ':' . sha1($reference);
        }

        /*
         * `P04-PAY-01` — THE SAME THIRD SOURCE, HERE TOO, AND THE SYMMETRY IS A TESTED PREMISE
         * RATHER THAN A PREFERENCE. `GatewayReplayGuardCensusTest::`
         * `test_premise_both_claims_key_on_the_same_two_sources` asserts that the cache claim and
         * the durable claim read the SAME sources, because `B2` of the third financial review
         * measured what happens when they diverge: the durable layer became strictly weaker than
         * the control it backs up, and the backstop failed in exactly the window it exists for.
         * Adding a source to one and not the other rebuilds that.
         *
         * STORE-SCOPED like the payment key beside it, and for the same reason: a gateway whose
         * reference is a per-merchant sequence would otherwise let one tenant's payment deny
         * another's. The store id comes from the stored state, which the server wrote.
         */
        $carried = \App\Support\Commerce\ProviderCaptureReference::fromCheckoutState($state);

        if ($carried !== null) {
            $carriedStore = $state['store_id'] ?? '';
            $carriedStore = is_scalar($carriedStore) ? trim((string) $carriedStore) : '';

            $keys['carried'] = 'gateway-return-claim:carried:' . $gateway . ':'
                . ($carriedStore === '' ? 'no-store' : $carriedStore) . ':' . sha1($carried);
        }

        return $keys;
    }

    /**
     * This gateway's own identifier for the payment, read from its return, or NULL.
     *
     * EVERY ENTRY IS TAKEN FROM THIS REPOSITORY'S OWN CODE, not from a gateway's documentation and
     * not from a guess. The project rule is to claim only what was executed, and nothing here can
     * call a live gateway.
     *
     *   khalti    `payload.token` -- KhaltiPaymnetController::getOrderPaymentStatus reads exactly
     *             this and hands it to Khalti's own verifyPayment() (:652-655), so it is the
     *             reference that gateway settles against.
     *
     *   cinetpay  `cpm_trans_id` -- CinetPayController::notify_url, the server-to-server half of
     *             the same payment, reads `$request->cpm_trans_id` and sends it back as
     *             `transaction_id` (:214, :228). The value is minted BY THIS PLATFORM, not by
     *             CinetPay, by `PaymentService::processCinetPay()` --
     *             `strtoupper(str_replace('.', '', uniqid('', true)))`, sent as `transaction_id`
     *             on the storefront initiation -- so it is unique to one payment and not a
     *             constant the merchant reuses, which is what would make keying on it refuse
     *             legitimate second purchases. (TWO EARLIER DRAFTS OF THIS CITATION WERE WRONG IN
     *             TWO DIFFERENT WAYS, which is why it now names a METHOD. The first cited
     *             CinetPayController:93 and :153 -- the wrong flow entirely, :93 being the SaaS
     *             PLAN purchase and :153 an unrouted demo using env('APIKEY'). The second cited
     *             PaymentService:4092 and :4099, which was the right flow when written and is now
     *             PayHere config and hash code; the mint had moved to :4574. A line citation
     *             cannot survive an insertion above it and only the ones a TEST covers ever say
     *             so, so a method name is the only durable form -- and a grep finds it.)
     *
     *   storefront  `tap_id` -- GAP-285; getProductStatus() hands exactly this to Tap's getCharge().
     *
     * THE REST SUPPLY NOTHING, and that is a finding rather than a gap in this census. THE FIGURE
     * IS MEANINGLESS WITHOUT ITS DENOMINATOR, which is how the previous wording -- "the other
     * three" -- went stale: it was written when six returns were guarded and the census now
     * asserts EIGHT. Measured against that census, and asserted by
     * `GatewayReplayGuardCensusTest::test_the_gateways_that_supply_a_transaction_reference_are_the_three_named_here`
     * so it cannot drift again:
     *
     *   FOUR of the SEVEN returns the durable claim covers supply nothing -- authorizenet,
     *   easebuzz, paiementpro and payu -- and so does `nmi`, the eighth guarded return the durable
     *   claim deliberately does not cover. FIVE of the EIGHT in all.
     *
     * `P04-PAY-01` -- "SUPPLIES NOTHING" MEANS NOTHING *ON THE RETURN REQUEST*, and for one of
     * those five that is now a narrower statement than it reads. `authorizenet` still sends this
     * method no reference, because it is not a return at all: it BUILDS the authCaptureTransaction,
     * so Authorize.Net's transaction id arrives in the SDK response about a thousand lines below
     * the claim. `recordProviderCaptureReference()` persists it there. Two further rails leave one
     * in the stored checkout state from an EARLIER request (powertranz, senangpay), which
     * `durableGatewayIdentities()` reads. None of that changes the set this census asserts, which
     * is about what a return request carries; it changes what is true about the money.
     *
     * paiementpro branches on `responsecode`, which says only "the browser claims this succeeded",
     * the unverified-payment exposure already recorded as an owner blocker.
     *
     * For those five nothing is expected, so nothing is unusable: they key on the checkout nonce
     * exactly as before. For the three that DO send one, a field that is absent, the wrong type or
     * empty once padded is `unusable` and REFUSES the return -- see
     * {@see gatewayTransactionIdentity()} for why that posture changed and what it costs.
     */
    private function gatewayTransactionReference(Request $request, string $gateway): ?string
    {
        return $this->gatewayTransactionIdentity($request, $gateway)['reference'];
    }

    /**
     * `B2` OF THE FOURTH INDEPENDENT FINANCIAL REVIEW — THE SAME READ, BUT IT CAN NOW SAY *"THAT
     * FIELD IS NOT AN IDENTITY"* INSTEAD OF *"THERE IS NO IDENTITY"*.
     * =============================================================================================
     *
     * The accessor above is kept, unchanged in meaning, because the census and three docblocks name
     * it. This method is the single read it delegates to, so the field is read in ONE place --
     * `F4` of the third review is the shape where a second reader drifts from the first.
     *
     * TWO THINGS THE OLD READ GOT WRONG, and they fail for different reasons.
     *
     * A RESPELLING. It trimmed `" \t\n\r\0\x0B"` -- PHP's `trim()` default -- and the value was
     * then used VERBATIM as the durable unique key and hashed for the cache key. A FORM FEED is not
     * in that set; neither is a non-breaking space, a zero-width space or a byte-order mark. So on
     * the one replay shape the nonce cannot answer -- a fresh checkout replaying an old payment --
     * a padded respelling of the same reference keyed on a different value and met nothing.
     *
     *   MEASURED, and the review's prediction was REFUTED for this half: all five respellings
     *   (leading and trailing form feed, trailing NBSP, trailing ZWSP, leading BOM) were ALREADY
     *   refused, because Laravel's `TrimStrings` is GLOBAL middleware (index 5 of the stack) and
     *   `Str::trim()` strips `\s` plus `Str::INVISIBLE_CHARACTERS` from both ends -- recursing into
     *   arrays, so khalti's nested `payload.token` is normalised too.
     *
     *   IT IS NORMALISED HERE ANYWAY, and that is the point of doing it: the guard must not depend
     *   on a middleware it does not own. `TrimStrings` can be removed from `bootstrap/app.php`,
     *   skipped with `TrimStrings::skipWhen()`, or exempted per-attribute with `TrimStrings::except()`
     *   -- any of which would silently reopen this, because the only tests that covered it drove the
     *   full middleware stack. `GatewayIdentityNormalisationTest` drives THIS method directly, with
     *   no middleware, so the guard's own normalisation is what is measured.
     *
     * A TYPE, AND IT IS THE ONLY THING THIS FIX REFUSES. `is_string`/`is_int` are both false for
     * an array, and the method answered `null` --
     * *"this return carries no payment identity"* -- so the claim fell back to the checkout nonce,
     * which a FRESH checkout supplies afresh. An attacker therefore switched the payment identity
     * off for their own replay by sending `cpm_trans_id[]=x`. **That is what is fixed:** a field
     * that is PRESENT and not a usable scalar is `unusable: true`, and `claimGatewayReturn()`
     * refuses the return.
     *
     * ---------------------------------------------------------------------------------------------
     * AN ABSENT FIELD IS *NOT* UNUSABLE, AND THE FIRST VERSION OF THIS FIX MADE IT SO. THAT WOULD
     * HAVE REFUSED LIVE PAYMENTS.
     *
     * The review's root cause reads "the field is absent or oddly typed", and treating absence as
     * a refusal does close one more bypass -- omit `cpm_trans_id` on a fresh checkout and the claim
     * rests on the fresh nonce alone. It was implemented, and then MEASURED against the suite,
     * which is what found this:
     *
     *   `self::MULTI_RAIL_RETURN` IS A RAIL, NOT A GATEWAY. `PaymentController::getProductStatus()`
     *   claims under the single label `storefront-return`. It carries an explicit branch for four
     *   payment types -- `$requests_data['payment_type']` equal to **PhonePe, toyyibpay, Tap and
     *   benefit** -- and **28 distinct `PaymentService::process*` methods return to its route**,
     *   `store.payment.status` (measured; the branchless ones fall through to the shared write).
     *   `tap_id` is present only on the Tap and benefit
     *   deliveries. So "this rail sends a reference, therefore a delivery without one is not its
     *   own" is FALSE for that label, and refusing on absence would have refused **every PhonePe
     *   and toyyibpay payment in production**.
     *
     *   That distinction was already recorded, by the handler whose docblock warned against
     *   "teaching `gatewayTransactionReference()` about `tap_id`" because the method "is keyed on
     *   the GATEWAY (`storefront-return`), not the payment type" (`PaymentController` around the
     *   Tap branch). The warning was right and this fix nearly walked into it.
     *
     *   AND FOR cinetpay -- the one label where absence IS anomalous, since the field is minted by
     *   this platform per payment (`PaymentService::process()`'s cinetpay branch, `transaction_id`)
     *   and echoed back -- refusing buys nothing an attacker does not already have:
     *   `CinetPayController::getProductStatus()` asks no gateway whether money moved, so the same
     *   caller can mint an order on a fresh checkout without replaying anything. That is the
     *   UNVERIFIED-PAYMENT exposure already carried as an owner blocker, and it subsumes the
     *   omission bypass today.
     *
     * SO THE OMISSION BYPASS IS LEFT OPEN AND RECORDED, which is the honest disposition rather than
     * the comfortable one: a FRESH checkout that replays an old payment with the reference field
     * OMITTED is still admitted, keyed on its fresh nonce.
     * `GatewayReturnDurableClaimTest::test_pin_a_fresh_checkout_that_omits_the_payment_identity_is_still_admitted`
     * PINS it -- a pin records what IS -- and its failure message says to invert it rather than
     * resync it. The closure that works is not a key at all: store the reference this platform
     * mints at initiation in the checkout state, and compare it on return. That binds a return to
     * its own checkout, costs nothing on a rail that sends no reference, and is a change to the
     * INITIATION path, so it is named as the next action and not smuggled in here.
     *
     * KHALTI AND Tap ARE UNAFFECTED EITHER WAY, which is worth knowing before weighing the above:
     * both handlers hand the reference to the gateway's own verification (`verifyPayment()`,
     * `getCharge()`), so a delivery without it already failed and wrote no order.
     *
     * A BLANK VALUE AND MALFORMED UTF-8 ARE *ABSENT*, NOT UNUSABLE, and the first of those was
     * measured wrong before it was measured right: refusing a blank `tap_id` reddened
     * `BenefitChargeClaimTest::test_a_blank_charge_id_is_treated_as_absent`. **THE REASON WAS
     * ATTRIBUTED TO THAT TEST AS A QUOTATION TWICE, AND IT IS IN NO TEST AT ALL.** "Twenty-odd
     * rails reach this handler without a `tap_id`" was presented first as that case's own docblock
     * and then, on correction, as its neighbour `test_a_return_with_no_charge_id_mints_no_claim`'s.
     * The string appears in NEITHER -- nor anywhere else in `BenefitChargeClaimTest` -- so both
     * attributions were fabricated and the second was the correction of the first. It was the
     * quoting author's own summary wearing quotation marks, which is the one shape a reader cannot
     * check by grepping.
     *
     * SO IT IS MEASURED INSTEAD, and the summary was right about the magnitude:
     * **28 distinct `PaymentService::process*` methods send the shopper back to
     * `store.payment.status`**, i.e. to `PaymentController::getProductStatus()`, which claims under
     * the single label `storefront-return`; `gatewayTransactionIdentity()` reads `tap_id` for that
     * label and only the Tap and benefit rails supply one, so **26 reach it without one**. Pinned by
     * `GatewayIdentityNormalisationTest::test_the_shared_return_label_serves_many_rails_and_most_send_no_reference`,
     * so the figure cannot decay into another round number. A blank is what those rails send. Malformed UTF-8 takes the same answer, and safely: `preg_replace` with `/u`
     * reduces it to `''`, no key is taken, and the bytes never reach the `utf8mb4` insert that
     * MariaDB (production, `strict => true`) would refuse as a `QueryException` --
     * `CLAIM_UNPROTECTED_STORE_FAULT`, which FAILS OPEN. Degrading to "no reference" closes that
     * door without refusing anything.
     *
     * SO THE WHOLE BEHAVIOURAL FOOTPRINT OF THIS FIX IS TWO THINGS: the key is NORMALISED (no
     * change for any well-formed value), and a reference field that is PRESENT and NOT A SCALAR is
     * refused -- a delivery no gateway makes and the one the review demonstrated. Everything else
     * answers exactly as it did.
     *
     * @return array{reference: string|null, unusable: bool}
     */
    private function gatewayTransactionIdentity(Request $request, string $gateway): array
    {
        $absent = ['reference' => null, 'unusable' => false];
        $unusable = ['reference' => null, 'unusable' => true];

        if ($gateway === 'khalti') {
            $payload = $request->input('payload');

            /*
             * Khalti's token is NESTED, so the wrapper has its own malformed shape: a `payload`
             * that is present and is not an array is a delivery khalti does not make, and it is
             * refused for the same reason `cpm_trans_id[]=x` is. A payload that IS an array but
             * carries no token falls through to the null check below and is ABSENT -- khalti's own
             * handler hands the token to `verifyPayment()`, so such a delivery already wrote no
             * order, and refusing it here would add nothing.
             */
            if ($payload !== null && ! is_array($payload)) {
                return $unusable;
            }

            $raw = is_array($payload) ? ($payload['token'] ?? null) : null;
        } elseif ($gateway === 'cinetpay') {
            $raw = $request->input('cpm_trans_id');
        } elseif ($gateway === self::MULTI_RAIL_RETURN) { // GAP-285; see BenefitChargeClaimTest
            $raw = $request->input('tap_id');
        } else {
            /* This rail sends no transaction identifier at all -- a recorded finding about those
               gateways, not a missing field. Nothing is expected, so nothing is unusable. */
            return $absent;
        }

        /*
         * NULL IS ABSENT, AND "ABSENT" INCLUDES "BLANK", BECAUSE TWO GLOBAL MIDDLEWARES SAY SO.
         * `TrimStrings` reduces `'   '` to `''` and `ConvertEmptyStringsToNull` then makes it
         * `null` -- both are in the kernel's GLOBAL stack (indexes 5 and 6, measured) -- so a
         * blank field arrives here as a PRESENT key with a NULL value. An earlier version of this
         * guard tested `$request->has($field)` to tell absent from blank and refused the blank
         * one; `BenefitChargeClaimTest::test_a_blank_charge_id_is_treated_as_absent` reddened on
         * it, because `has()` is true for a null value. Testing the VALUE rather than the key is
         * both simpler and the thing that is actually true.
         *
         * See the docblock: refusing a blank or absent reference would refuse the 26 of 28 rails
         * that reach the shared `storefront-return` handler without one -- measured, not quoted.
         */
        if ($raw === null) {
            return $absent;
        }

        if (! is_string($raw) && ! is_int($raw)) {
            return $unusable;
        }

        $normalised = $this->normalisedGatewayIdentity((string) $raw);

        /*
         * BLANK IS ABSENT, NOT UNUSABLE -- and a refusal here was MEASURED WRONG by
         * `BenefitChargeClaimTest::test_a_blank_charge_id_is_treated_as_absent`. The reason is NOT
         * a quotation from that file -- see `gatewayTransactionReference()`'s docblock, where the
         * fabricated attribution is recorded -- it is a measurement: 26 of the 28 rails returning
         * to this handler send no `tap_id`. A blank is what those rails send, so refusing it
         * refuses them. It mints no key either, which is
         * the half that test already pinned: an empty reference shared by every rail would make
         * the platform refuse its own second order.
         *
         * The same answer covers malformed UTF-8, which `normalisedGatewayIdentity()` reduces to
         * `''`: no key is taken, so the bytes never reach the `utf8mb4` insert that would classify
         * as `CLAIM_UNPROTECTED_STORE_FAULT` and fail open. Degrading to "no reference" is the
         * safe direction for both.
         *
         * AND THROUGH THE FULL MIDDLEWARE STACK, MALFORMED UTF-8 IS THE *ONLY* WAY TO REACH THIS
         * LINE WITH AN EMPTY VALUE -- `TrimStrings` strips the padding and
         * `ConvertEmptyStringsToNull` turns what is left into `null`, which returned above. A
         * mutation that makes this branch refuse therefore cannot be caught by any test that goes
         * through the kernel, which is why `GatewayIdentityNormalisationTest` drives the method
         * directly and the roster's blank-refusal mutant is pointed there.
         */
        return $normalised === ''
            ? $absent
            : ['reference' => $normalised, 'unusable' => false];
    }

    /**
     * The padding that may surround an identity without changing which payment it names.
     *
     * ENUMERATES THE SAFE-TO-STRIP SET rather than hunting for dangerous spellings, which is this
     * project's rule for exactly this reason: a list of hostile spellings is always short by the
     * one nobody thought of -- `\x0C` was the one that started this, and FOUR MORE were short
     * here until an independent review counted the class code point by code point (see below).
     *
     * WHAT COVERS WHAT. `\x{0000}-\x{0020}` is the whole C0 block plus space, so every ASCII
     * whitespace character -- the form feed and the vertical tab included -- and every control
     * byte, which cannot be part of a gateway's identifier but can pad one. `\x{007F}` is DEL.
     * The rest is Laravel's own `Str::INVISIBLE_CHARACTERS`, copied rather than referenced so that
     * a framework rename is a RED TEST and not a fatal on a payment path.
     *
     * (THIS DOCBLOCK USED TO SAY "`\s` under `/u` covers the ASCII whitespace". There is no `\s`
     * in the constant and none in the pattern that uses it -- it described an implementation that
     * does not exist, which is worse than saying nothing, because the next reader checks the
     * sentence rather than the range.)
     *
     * FOUR CODE POINTS WERE MISSING AND THE RATCHET COULD NOT SEE THEM. `\x{0085}` (NEL),
     * `\x{1680}` (OGHAM SPACE MARK), `\x{2028}` (LINE SEPARATOR) and `\x{2029}` (PARAGRAPH
     * SEPARATOR) are stripped by `Str::trim()` and were in NEITHER list this class was built from.
     *
     * `Str::trim()`'S CLASS HAS THREE PIECES, AND A DRAFT OF THIS DOCBLOCK SAID TWO. Read the
     * method: `'~^[\s' . INVISIBLE_CHARACTERS . " \n\r\t\v\0" . ']+|...~u'`. `\s` under `/u`
     * (which sets `PCRE2_UCP`, so `\s` is Unicode whitespace), then the constant, then a LITERAL
     * `" \n\r\t\v\0"`. The third piece is the only route to `\x{0000}` -- `\s` does not match
     * NUL and the constant does not name it -- so "two halves" was wrong about the one character a
     * reference is most likely to be padded with by a C string. The range `\x{0000}-\x{0020}`
     * below covers it either way; the description was the defect, not the code.
     *
     * MEASURED EXHAUSTIVELY over EVERY code point from U+0000 to U+10FFFF except the surrogates
     * (not valid UTF-8, so no request can carry one), 2026-12-01, both directions:
     * **65 stripped by both, 0 stripped by `Str::trim()` and not here, 27 stripped here and not by
     * `Str::trim()`** (the non-whitespace C0 controls and DEL -- deliberate, and pinned by name in
     * the ratchet). Of the 65, exactly FIVE are reachable only through `\s`: `\x{000C}` FORM FEED
     * -- the one that started this file, already inside the range -- and the four above.
     *
     * AND THE DIFFERENCE WAS LATENT, NOT LIVE, WHICH IS WHY IT IS WORTH WRITING DOWN RATHER THAN
     * SMOOTHING. All three sources `gatewayTransactionIdentity()` reads are `$request->input()`,
     * and `TransformsRequest::clean()` covers the query bag, the JSON bag and the POST bag,
     * recursing into arrays -- so `TrimStrings` removes a trailing `\x{2028}` before this guard
     * ever sees it, and `normalisedGatewayIdentity()` has exactly one call site. They are widened
     * anyway: the entire argument for normalising HERE is that `TrimStrings` can be dropped from
     * `bootstrap/app.php`, `skipWhen()`-ed or `except()`-ed, in which world a trailing `\x{2028}`
     * keys the durable index and the cache key on a different value and the
     * fresh-checkout-replays-an-old-payment shape succeeds -- and every test that can reach this
     * line drives the method DIRECTLY, so a narrower guard would mean those tests assert a weaker
     * property than this docblock claims. "Harmless through today's stack" and "correct" are
     * different statements.
     *
     * SO THE RATCHET'S ORACLE IS NOW `Str::trim()` ITSELF and not `INVISIBLE_CHARACTERS`:
     * `GatewayIdentityNormalisationTest::test_the_padding_class_still_covers_everything_str_trim_strips`
     * sweeps the whole of Unicode and asks "if `Str::trim()` strips it, does this guard?". The old
     * oracle was a SUBSET of the dependency being removed, which is why it read green against a
     * class four code points short.
     */
    private const IDENTITY_PADDING = '\x{0000}-\x{0020}\x{007F}'
        /* The four `Str::trim()` strips that are in neither of this class's source lists. */
        . '\x{0085}\x{1680}\x{2028}\x{2029}'
        . '\x{00A0}\x{00AD}\x{034F}\x{061C}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180E}'
        . '\x{2000}\x{2001}\x{2002}\x{2003}\x{2004}\x{2005}\x{2006}\x{2007}\x{2008}\x{2009}\x{200A}'
        . '\x{200B}\x{200C}\x{200D}\x{200E}\x{200F}\x{202F}\x{205F}'
        . '\x{2060}\x{2061}\x{2062}\x{2063}\x{2064}\x{2065}'
        . '\x{206A}\x{206B}\x{206C}\x{206D}\x{206E}\x{206F}'
        . '\x{3000}\x{2800}\x{3164}\x{FEFF}\x{FFA0}'
        . '\x{1D159}\x{1D173}\x{1D174}\x{1D175}\x{1D176}\x{1D177}\x{1D178}\x{1D179}\x{1D17A}'
        . '\x{E0020}';

    /**
     * The identity with its padding removed, or `''` when nothing usable is left.
     *
     * ONLY THE EDGES. An interior character is part of the value: stripping one would change which
     * payment the identity names, and the stored value is SHOWN to the merchant on the
     * reconciliation screen (`StoreFinanceController`), so it stays what the gateway sent minus
     * padding. The key and the displayed value are therefore the same string, which is what makes
     * the screen reconcilable against the gateway's own dashboard.
     */
    private function normalisedGatewayIdentity(string $raw): string
    {
        $pattern = '/^[' . self::IDENTITY_PADDING . ']+|[' . self::IDENTITY_PADDING . ']+$/u';

        /* null on malformed UTF-8; see the posture note above -- that is "unusable", not "trim it the
           other way", because such bytes cannot be stored in the column the key lives in. */
        $trimmed = preg_replace($pattern, '', $raw);

        return is_string($trimmed) ? $trimmed : '';
    }

    /**
     * What a handler returns when this return has already been claimed.
     *
     * Its own text, separate from the state, quantity and foreign-product refusals, so a log line
     * or a support conversation can tell which guard fired -- and so a regression test can assert
     * it rather than inferring it from an order that was not written.
     *
     * IT DOES NOT SAY "your payment failed", because it did not: the shopper's money moved and an
     * order exists. A replay is the one refusal here that is usually the shopper's own browser
     * rather than an attacker, so the text points them at the order they already have.
     */
    protected function gatewayReturnReplayRefusal()
    {
        if ($this->gatewayReturnRefusalReason === self::REFUSED_IDENTITY_UNUSABLE) {
            return redirect()->back()->with(
                'error',
                __('We could not confirm this payment with the payment provider, so no order was created. Please contact the store before paying again — do not retry the payment.')
            );
        }

        return redirect()->back()->with(
            'error',
            __('This payment has already been recorded against an order. No second order was created — please check your order history before paying again.')
        );
    }

    private const REFUSED_REPLAY = 'replay';

    private const REFUSED_IDENTITY_UNUSABLE = 'identity_unusable';

    /**
     * WHY the last `claimGatewayReturn()` on this request refused, so that the ONE shopper-facing
     * refusal every handler already calls can say the true thing.
     *
     * NOT A HANDLER CHANGE, DELIBERATELY. All nine call sites are the same two lines --
     * `if (! $this->claimGatewayReturn(...)) { return $this->gatewayReturnReplayRefusal(); }` --
     * and widening the bool contract would mean editing nine payment handlers, four of which are
     * out of this slice's scope. The field is set immediately before the handler reads it, within
     * one request, and `gatewayReturnReplayRefusal()` has no caller that is not preceded by a
     * refused claim (measured: nine sites, all of that shape).
     *
     * IT DEFAULTS TO THE REPLAY WORDING, so a future caller that refuses for some third reason
     * gets today's message rather than a wrong one.
     *
     * @var string
     */
    private $gatewayReturnRefusalReason = self::REFUSED_REPLAY;

    /** @var \App\Services\PaymentVerificationService|null */
    private $gatewayReturnVerifier;

    /**
     * The platform's existing answer to "may this order be recorded as Paid?".
     *
     * NOT A NEW SEAM. App\Services\PaymentVerificationService already owns this question and is
     * already called by PaymentController (:2436, :3546) and PaymentService (:2594). These six
     * handlers were simply never wired to it -- they wrote the literal `'Paid'`, with nothing
     * between the shopper's browser and that assignment having asked a gateway whether money
     * moved.
     *
     * THESE TWO PARAGRAPHS USED TO SAY THE OPPOSITE OF WHAT THE CODE DOES. They said wiring the
     * service "changes no behaviour today" because none of these payment types is in
     * ENFORCED_PAYMENT_TYPES "so resolveOrderPaymentStatus() returns exactly the 'Paid' the literal
     * did", and that flipping the posture was still the owner's to choose.
     *
     * Both were true when written and are now false. The owner CHOSE it -- the Phase 01 final
     * execution directive, "any unverified gateway payment must remain Pending, never Paid" -- and
     * `resolveOrderPaymentStatus()` now returns STATUS_PENDING on its `$verification === null`
     * branch. That service's own docblock quotes the superseded sentence and says so.
     *
     * WHAT THE WIRING BUYS, CORRECTLY STATED: every handler using this trait that has no
     * verification producer writes its orders **Pending**, not Paid. The order still exists with
     * its lines, total and billing record -- the reconciliation path the directive asks for -- and
     * no merchant wallet is credited, because `OrderObserver::created()` credits only an order
     * already Paid at creation. A merchant confirms the capture with the provider and marks it Paid
     * through the existing status workflow.
     *
     * This is load-bearing for the E14 review: it is the single bound that makes the unverified
     * stock decrements on four of these handlers (F90) inventory damage rather than free paid
     * goods. Pinned by tests/Feature/Commerce/PaymentStatusDerivationTest.php and
     * tests/Feature/Commerce/UnverifiedGatewayStaysPendingTest.php.
     */
    protected function gatewayReturnVerifier(): \App\Services\PaymentVerificationService
    {
        return $this->gatewayReturnVerifier ??= new \App\Services\PaymentVerificationService();
    }

    /**
     * The payment status to record for an order written by a gateway-return handler.
     *
     * @param  mixed  $expectedTotal  the order's own final_price, for the log line
     */
    protected function gatewayReturnPaymentStatus(
        ?string $paymentType,
        $expectedTotal,
        string $site,
        ?string $checkoutNonce = null
    ): string {
        return $this->gatewayReturnVerifier()->resolveOrderPaymentStatus(
            $paymentType,
            $this->gatewayReturnVerifier()->consumeVerification(),
            $expectedTotal,
            $site,
            $checkoutNonce
        );
    }

    /**
     * The checkout nonce the stored state carries, for binding a verification to its checkout.
     *
     * Same value claimGatewayReturn() keys its replay claim on. Null when the state has none,
     * and PaymentVerificationService then applies no binding -- see recordVerification().
     *
     * @param  array<string, mixed>  $state
     */
    protected function checkoutNonceOf(array $state): ?string
    {
        $nonce = $state[self::CHECKOUT_NONCE_KEY] ?? null;

        return (is_string($nonce) && $nonce !== '') ? $nonce : null;
    }

    /**
     * The amount this server says is payable, from the state it stored at initiation.
     *
     * WHY THIS EXISTS. AuthorizeNetPaymnetController::getOrderPaymentStatus is not a gateway
     * RETURN at all -- it is the charge. It takes the card number, expiry and CVV from the request
     * and builds an Authorize.Net `authCaptureTransaction`, and it set the captured amount from
     *
     *     $input  = $request->all();
     *     $data   = json_decode($input['data'], true);
     *     $amount = (int) $data['get_amount'];
     *
     * so the shopper chose how much their own card was charged. That is the one item the brief
     * names that is worse than an order-total defect: not what the ledger records, but what the
     * gateway captures.
     *
     * WHERE THE RIGHT NUMBER COMES FROM. `cartlist_final_price` in the stored state is the FULL
     * payable, not the basket subtotal: PaymentController::prepareFinalRequestData() writes it as
     * `$cartlist_final_price + $delivery_price + $tax_price`, with the delivery price from
     * processShipping() and the tax from OrderTaxResolver. So it is products plus server shipping
     * plus server tax, computed by the guarded path, which is exactly the figure a capture should
     * use.
     *
     * ROUNDED, NOT TRUNCATED. The old line was `(int) $data['get_amount']`, so a 10.99 basket
     * captured 10 -- the merchant lost the pence on every non-integer total. This returns a
     * 2-decimal value. That is a change in what is charged, in the merchant's favour and towards
     * the order's own recorded figure, and it is called out in the commit rather than slipped in.
     *
     * Returns null when the state carries no total, so the caller can refuse rather than charge a
     * guess.
     *
     * @param  array<string, mixed>  $state
     */
    protected function serverPayableAmount(array $state): ?float
    {
        $total = $state['cartlist_final_price'] ?? null;

        if ($total === null || $total === '' || ! is_numeric($total)) {
            return null;
        }

        $amount = round((float) $total, 2);

        // A capture of zero or less is not a capture. The initiation path already refuses an empty
        // or non-positive basket, so reaching here with one means the state is not usable.
        return $amount > 0 ? $amount : null;
    }

    /**
     * The SERVER-PRICED BASKET held inside the stored checkout state.
     *
     * WHY A HANDLER NEEDS THIS AND NOT THE ONE IT WAS POSTED. PaymentService::getNMIProductview()
     * does two things with the same array: it stores the priced cart in the session as part of
     * `request_data`, AND it prints it into the payment form as
     *
     *     <input type="hidden" name="response_data" value="{{ json_encode($response) }}">
     *
     * (the `response_data` hidden field in
     * resources/views/front_end/payment/nmi-payment.blade.php). The handler on the way back
     * then read the HIDDEN FIELD -- `json_decode($request->input('response_data'), true)` -- for
     * the product list, the line quantities, `total_final_price` and `total_sub_price`. So the
     * server computed the basket, handed it to the browser, and believed it back: the whole cart
     * and every total in it were the caller's to rewrite, on the SUCCESS path, with a valid
     * session. That is not the "no session cookie" defect storedCheckoutState() closes; the
     * stored state was present and correct the entire time and simply was not the thing being
     * read.
     *
     * The two arrays are the same array at initiation, so reading this one changes nothing for a
     * genuine shopper and removes the round trip for everyone else.
     *
     * NORMALISED TO NESTED ARRAYS. The session may hold stdClass (it is serialised through
     * json_decode(json_encode(...)) at several initiation sites), while the handlers index their
     * cart lines as arrays -- `$product['product_id']`. One json round trip makes the shape
     * predictable instead of leaving each caller to guess, and it is what getCartData() already
     * does -- `PaymentController::getCartData()`, cited as `PaymentController.php:1528` until
     * 2026-12-01, where that line is a docblock sentence and the method is 1,100 lines further on.
     *
     * Returns an empty array when the state carries no cartlist, so the caller can refuse rather
     * than price a guess.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    protected function storedCheckoutCartList(array $state): array
    {
        $cartlist = $state['cartlist'] ?? null;

        if (empty($cartlist)) {
            return [];
        }

        $normalised = json_decode(json_encode($cartlist), true);

        return is_array($normalised) ? $normalised : [];
    }

    /**
     * Does this basket hold a line whose quantity is not a positive integer?
     *
     * WHY A GATEWAY RETURN NEEDS ITS OWN CHECK, when PaymentController::processOrder already
     * refuses such a basket at initiation: the cart is still mutable between the two. The shopper
     * is redirected to the gateway, and the cart rows are only deleted once the order is written
     * on the way back -- so a row added in between is read here for the first time. And two
     * writers that can add one are in vendored module code this project must not edit:
     *
     *     packages/workdo/BoostSales/.../`BoostSalesController::product_cartlist()`
     *     packages/workdo/FrequentlyProduct/.../`FrequentlyProductController::product_cartlist()`
     *
     * both `$qty = $request->qty` written straight to `carts.qty` with no validation, on routes
     * under plain `web`. See S30 in docs/security/P01-SECURITY-WORK-QUEUE.md.
     *
     * WHAT A NEGATIVE LINE DOES IF IT REACHES THE LOOP. Every one of these handlers decrements
     * with `$remain_stock = $Product->product_stock - $qtyy`, and subtracting a negative ADDS
     * stock -- measured on the API and web order writers at 20 -> 25 for a qty of -5 -- while the
     * same line reduces every total it is summed into. So it is an inventory defect and an amount
     * defect in one row.
     *
     * The caller must refuse the whole basket rather than skip the line: skipping prices an order
     * the shopper did not ask for, and this is the last point before any row is written.
     *
     * @param  iterable<mixed>|null  $products  the cart list's product_list, objects or arrays
     */
    protected function basketHasUnusableQuantity($products): bool
    {
        if (empty($products)) {
            return false;
        }

        foreach ($products as $line) {
            $qty = is_array($line)
                ? ($line['qty'] ?? null)
                : (is_object($line) ? ($line->qty ?? null) : null);

            // A null or absent qty is NOT treated as an offence: the handlers themselves read it
            // as `!empty($product->qty) ? $product->qty : 0` and a 0 there decrements nothing.
            // What must be refused is a value that is present and not a positive integer.
            if ($qty === null || $qty === '') {
                continue;
            }

            if (! is_numeric($qty) || (int) $qty < 1 || (float) $qty != (int) $qty) {
                return true;
            }

            /*
             * AND A CEILING. The guard originally had none, and that was a hole rather than a
             * simplification. MEASURED: a cart line of qty 2147483647 on an otherwise legitimate
             * PaiementPro return took a product seeded at 50 units to product_stock
             * -2147483597, and wrote the order. The quantity is not negative, so the test above
             * waves it through; the RESULT is as negative as stock gets.
             *
             * It needs no payment and no account. `carts.qty` is written straight from the request
             * with no validation by two vendored module routes under plain `web`
             * (`BoostSalesController::product_cartlist()` and
             * `FrequentlyProductController::product_cartlist()`, both vendored), and three
             * of these gateways verify nothing, so the stock moves whether or not money did. One
             * anonymous request corrupts any merchant's inventory.
             *
             * THIS IS A SANITY BOUND, NOT A BUSINESS RULE, and the distinction matters because the
             * guard REFUSES the return. The business rule is the merchant's own
             * `products.maximum_quantity`, which CartQuantityControl enforces where that module is
             * active (PaymentController::checkCartQuantityControl) -- and which is checked at
             * INITIATION only, never here. This bound exists solely so that a quantity which
             * cannot be a real order line, and is the signature of an unvalidated write rather
             * than of a shopper, cannot move stock. It sits deliberately far above any genuine
             * single line: a merchant whose one cart line legitimately exceeds a million units has
             * a wholesale problem this platform is not solving. If one ever does, RAISE the
             * constant -- do not remove the check.
             */
            if ((int) $qty > self::MAX_SANE_LINE_QUANTITY) {
                return true;
            }
        }

        return false;
    }

    /**
     * Does this basket name a product, or a variant, that provably belongs somewhere else?
     *
     * Two questions, because closing one without the other closes nothing: the product must
     * belong to THIS store, and the variant must belong to THAT product. See the second half of
     * the loop for why the variant half is not a `store_id` predicate.
     *
     * WHY THIS IS A PRE-FLIGHT AND NOT A CHECK INSIDE THE STOCK LOOP. The loop is the wrong
     * place for two reasons that only became visible once the loop could refuse at all:
     *
     *   1. ON A CARD CHARGE THE MONEY IS ALREADY GONE BY THEN.
     *      NMIPayController::getNMIProductStatus posts the sale itself, so a refusal from inside
     *      its stock loop leaves a shopper charged, with no order row, reading "Product not
     *      found". The guard that was added one leg deeper created exactly the outcome this
     *      trait's own quantity guard is positioned to avoid -- and an adversarial review of
     *      that change said so. Refusing before the capture is the only placement that is
     *      honest about which failures cost money.
     *
     *   2. THE LOOP HAS TWO BRANCHES AND A PER-BRANCH CHECK COVERED ONE.
     *      A store-scoped `Product` lookup returns NULL for a foreign product, and the handler's
     *      variant branch resolves its row through
     *      `ProductVariant::where('id', $variant_id)->where('product_id', $product_id)` instead
     *      -- a predicate built entirely from the caller's own two values. `ProductVariant`
     *      carries no StoreScope and is NOT in config/tenancy.php's `scoped_models`, so for a
     *      line naming another merchant's product AND their matching variant, that merchant's
     *      `product_variants.stock` moved anyway. The product-level check here covers both
     *      branches at once, because the variant predicate requires the variant to belong to
     *      the product this method has already judged.
     *
     * A NULL `store_id` IS ACCEPTED, and only a PROVABLE mismatch is refused -- the same rule
     * and the same reasoning as 0ad3f7e0 applied to ShippingMethod. The column is nullable,
     * legacy rows may not carry it, and refusing those would hide a merchant's own product,
     * which is a broken storefront rather than a fix. A product id that resolves to NO row is
     * also left to the loop, which already has a "Product not found" path for it.
     *
     * `withoutGlobalScopes()` because `Product` adds no predicate for anybody anyway (that is
     * the defect) and because an assertion about another tenant's row must not be answered by
     * whichever tenant happens to be resolved -- the false-reading trap CLAUDE.md records.
     *
     * @param  iterable<mixed>|null  $products  the cart list's product_list, objects or arrays
     * @param  mixed  $store  the store this checkout belongs to
     */
    protected function basketHasForeignProduct($products, $store): bool
    {
        return $this->foreignBasketLines($products, $store) !== [];
    }

    /**
     * WHICH lines the guard above objects to, and why — GAP-280 (B).
     *
     * `basketHasForeignProduct()` answered only yes/no, so all three API refusals could say no more
     * than "your cart contains an item this store does not sell", and two of them said the actively
     * misleading "Product not found ." about a product that exists. A shopper was shown a total
     * they could never pay with no way to find the line at fault — the dead end GAP-280's
     * measurement recorded. This returns the offending lines so the refusal can name them.
     *
     * THE RULE IS NOT RESTATED HERE: this method IS the rule now, and the boolean guard above
     * delegates to it, so there is one definition rather than two that can drift. Behaviour is
     * byte-identical — `!== []` is exactly the old `return true` — and
     * `ForeignProductCartReadFeedsTheGateTest::test_the_checkout_gate_holds_the_three_outcome_rule`
     * drives the four-case matrix (own, foreign, NULL `store_id`, no row) across the change.
     *
     * THE ONE REAL DIFFERENCE IS THAT IT NO LONGER SHORT-CIRCUITS. The original returned on the
     * first offending line; this one looks at every line, because naming only the first would send
     * a shopper round the loop once per bad line. For a basket of n lines that is at most n extra
     * key lookups on an already-refused request, and the seven checkout callers that only want the
     * boolean are unaffected in behaviour.
     *
     * BOTH QUESTIONS ARE PRESERVED, and they are different findings: a line can be objectionable
     * because its PRODUCT is provably another store's, or because its VARIANT provably belongs to
     * another PRODUCT — the second being the half that scoping the product cannot catch, which is
     * why the guard grew it. The `reason` distinguishes them for a client; the shopper-facing
     * message does not, because `item this store does not sell` is matched as a substring by eight
     * assertions in `ForeignProductCartChainTest`, including on the gateway arm.
     *
     * @return array<int, array{cart_id: int, product_id: int, variant_id: int, name: string, reason: string}>
     */
    protected function foreignBasketLines($products, $store): array
    {
        if (empty($store) || empty($store->id)) {
            return [];
        }

        /*
         * GAP-280 (A). AN EMPTY PRICED BASKET IS NOT THE SAME AS AN EMPTY BASKET, AND READING IT
         * THAT WAY WOULD HAVE WRITTEN AN ORDER WITH NO LINES IN IT.
         * =========================================================================================
         *
         * THE PROBLEM THIS SOLVES WAS CREATED BY GAP-280's OWN FIX, which is why it is here rather
         * than in the readers. Both cart readers now EXCLUDE a line whose product provably belongs
         * to another store -- that is the decision, and it is what makes the shopper's total
         * payable. But the readers' output IS this guard's input (`$cartlist['product_list']`), so
         * for a basket whose EVERY line is foreign the priced basket comes back EMPTY and this
         * method would find nothing to object to. Two consequences, and the second is the serious
         * one:
         *
         *   1. The refusal would stop saying what is true. The shopper has a basket they can see a
         *      line in, and the handlers' fallback sentence is "Cart is empty." -- the GAP-303 class
         *      of defect (a refusal that tells the shopper something false) arriving by the hand of
         *      the change that was meant to close GAP-280's dead end.
         *
         *   2. THE GATEWAY RETURNS WOULD WRITE AN EMPTY ORDER. `PaiementProPaymentController` and
         *      its siblings wrap only their STOCK LOOP in `if (!empty($products))`; `new Order()`
         *      sits OUTSIDE it. So an empty priced basket skips the loop and still reaches the order
         *      write -- a captured payment recorded against an order with no lines. Refusing above
         *      the loop, as this guard already does, is the placement that prevents it.
         *
         * SO THE QUESTION IS ASKED OF THE `carts` ROWS DIRECTLY WHEN THERE IS NOTHING PRICED, which
         * is the SAME shape and the same justification as `basketHasMissingProductRow()` next door:
         * that guard exists because the readers DROP a line whose row is gone, and this one exists
         * because they now also drop a line that is somebody else's. The principal is DERIVED here
         * and never passed in, for the reason recorded at length on that method -- `forCustomer()`
         * accepting an id is one careless call site away from being handed `$request->customer_id`,
         * and `CartScopesTest` refuses it.
         *
         * ONLY WHEN THE PRICED BASKET IS EMPTY, AND THAT BOUND IS THE DECISION ITSELF rather than a
         * convenience. A MIXED basket -- one own line, one foreign -- must COMPLETE for its own
         * line: that is GAP-280's ruling, "the total must then be payable". With `$products`
         * non-empty this method behaves exactly as it did, so a mixed basket is not refused and the
         * seven checkout writers see no change for it. What is restored is only the refusal for a
         * basket that has nothing payable left, and the accurate sentence that goes with it.
         *
         * THE COST IS ONE QUERY ON AN ALREADY-FAILING CHECKOUT. A basket with something to charge
         * never reaches this branch.
         */
        if (empty($products)) {
            return $this->foreignCartRowsOf($store);
        }

        $offending = [];

        /* The line as the cart reader published it, so a name can be echoed back without a query. */
        $field = static function ($line, string $key) {
            if (is_array($line)) {
                return $line[$key] ?? null;
            }

            return is_object($line) ? ($line->$key ?? null) : null;
        };

        foreach ($products as $line) {
            $productId = $field($line, 'product_id');

            if (empty($productId) || ! is_numeric($productId)) {
                continue;
            }

            /* Echoed from the caller's own payload -- no extra query, and no new disclosure. */
            $describe = static function (string $reason) use ($field, $line, $productId): array {
                return [
                    'cart_id' => (int) ($field($line, 'cart_id') ?? 0),
                    'product_id' => (int) $productId,
                    'variant_id' => (int) ($field($line, 'variant_id') ?? 0),
                    'name' => trim((string) ($field($line, 'name') ?? '')),
                    'reason' => $reason,
                ];
            };

            $owner = \App\Models\Product::withoutGlobalScopes()
                ->whereKey($productId)
                ->value('store_id');

            // No row, or a legacy row with no store: not a provable mismatch.
            if ($owner === null) {
                continue;
            }

            if ((int) $owner !== (int) $store->id) {
                $offending[] = $describe('not_sold_by_this_store');

                continue;
            }

            /*
             * AND THE VARIANT MUST BELONG TO THAT SAME PRODUCT. P01-COMMERCE-SEC-03.
             *
             * SCOPING THE PRODUCT DOES NOT SCOPE THE VARIANT, which is the defect this half
             * closes. Every stock loop on the platform resolves its variant as
             *
             *     ProductVariant::where('id', $variant_id)->where('product_id', $product_id)
             *
             * -- a predicate built entirely from the caller's own two values, consulting neither
             * the store nor the product the handler just resolved. `ProductVariant` carries no
             * StoreScope and is not in config/tenancy.php's `scoped_models`, so it adds no
             * predicate for anybody. A line pairing THIS store's product id with ANOTHER
             * product's variant id therefore reached a variant row this store does not own, and
             * the decrement landed on it.
             *
             * The check is `product_id`, not `store_id`: `product_variants.store_id` is NULLABLE
             * (`$table->unsignedBigInteger('store_id')->nullable()->index()` in
             * create_product_variants_table), so a hard store predicate would drop
             * legitimate legacy variant rows. Requiring the variant to belong to a product this
             * store owns reaches the same conclusion without that cost -- the product half above
             * has already established ownership.
             *
             * A variant id that resolves to NO row is left alone, for the same reason a missing
             * product is: it is not a provable mismatch, and every one of these loops already has
             * a "Product not found" path for it.
             */
            $variantId = $field($line, 'variant_id');

            if (empty($variantId) || ! is_numeric($variantId) || (int) $variantId === 0) {
                continue;
            }

            $variantProductId = \App\Models\ProductVariant::withoutGlobalScopes()
                ->whereKey($variantId)
                ->value('product_id');

            if ($variantProductId === null) {
                continue;
            }

            if ((int) $variantProductId !== (int) $productId) {
                $offending[] = $describe('variant_belongs_to_another_product');
            }
        }

        return $offending;
    }

    /**
     * The shopper's own `carts` rows that name a product belonging to another store — GAP-280 (A).
     *
     * ASKED OF THE TABLE, NOT OF A BASKET ARRAY, and only from {@see foreignBasketLines()} when the
     * priced basket is empty; the reasoning for both is in that method's own comment. The shape is
     * copied from `basketHasMissingProductRow()` deliberately rather than invented: same principal
     * derivation, same `withoutGlobalScopes()` on a store predicate built from the resolved store,
     * same fail-closed scopes.
     *
     * THE RETURNED LINES CARRY NO NAME, AND THAT IS NOT AN OVERSIGHT. `carts` holds no product name,
     * and reading one from the foreign `products` row would put another store's catalogue text in a
     * refusal shown to this store's shopper — the disclosure gate GAP-241 installed in both readers
     * and which this change must not route around. `cart_id` IS carried, because the decision
     * requires the shopper to be able to REMOVE the line and `cart_qty`'s remove branch keys on the
     * identifiers published here.
     *
     * IT ASKS THE PRODUCT HALF AND NOT THE VARIANT HALF, and the omission is reasoned rather than
     * forgotten. {@see foreignBasketLines()} asks both, because a line can offend by its product or
     * by a variant belonging to another product. This method is reached ONLY when the priced basket
     * is empty, i.e. only for lines the readers EXCLUDED, and they exclude exactly three shapes: a
     * provably foreign product (this method's question), a product row that is gone, and a variant
     * row that is gone. The last two are `basketHasMissingProductRow()`'s question and it already
     * consults the same table for them. A line whose variant exists but belongs to another product
     * is PRICED by the readers, so `$products` is non-empty and the normal path above runs its
     * variant half as before. There is no fourth shape, so there is no gap -- and if a reader ever
     * learns to exclude one, it belongs in this list and in a case beside the others.
     *
     * `withoutGlobalScopes()` on `Cart` because `Cart` IS in `config/tenancy.php`'s `scoped_models`
     * and DOES filter: left to the scope, this query would answer against whichever tenant happens
     * to be resolved rather than against the store the checkout is for. The explicit
     * `where('store_id', $store->id)` is the whole control, and `$store` came from the route.
     *
     * @return array<int, array{cart_id: int, product_id: int, variant_id: int, name: string, reason: string}>
     */
    protected function foreignCartRowsOf($store): array
    {
        if (empty($store) || empty($store->id)) {
            return [];
        }

        $customerId = auth('customers')->id();
        $guestCookie = \Cookie::get('cart');

        $query = \App\Models\Cart::withoutGlobalScopes()->where('store_id', $store->id);

        $query = $customerId
            ? $query->forCustomer(auth('customers')->id())
            : $query->forGuestCookie(is_string($guestCookie) ? $guestCookie : '');

        $offending = [];

        foreach ($query->get(['id', 'product_id', 'variant_id']) as $row) {
            if (empty($row->product_id) || ! is_numeric($row->product_id)) {
                continue;
            }

            $owner = \App\Models\Product::withoutGlobalScopes()
                ->whereKey($row->product_id)
                ->value('store_id');

            if (! \App\Support\Commerce\CartLineProduct::provablyForeign($owner, $store->id)) {
                continue;
            }

            $offending[] = [
                'cart_id' => (int) $row->id,
                'product_id' => (int) $row->product_id,
                'variant_id' => (int) ($row->variant_id ?? 0),
                'name' => '',
                'reason' => 'not_sold_by_this_store',
            ];
        }

        return $offending;
    }

    /**
     * WHY A BASKET IS EMPTY, WHEN IT IS EMPTY BECAUSE THIS STORE SELLS NONE OF IT — GAP-280 (A).
     *
     * EVERY CHECKOUT ENTRY POINT REFUSES AN EMPTY BASKET BEFORE IT ASKS ANYTHING ELSE, and until
     * GAP-280 that order of questions was free: a basket naming another store's product came back
     * from the cart reader WITH that line in it, so `empty($cartlist['product_list'])` was false and
     * the ownership gate below got its turn. The ruling changes the premise -- the readers now
     * EXCLUDE such a line -- so for a basket whose EVERY line is foreign the reader answers with an
     * empty `product_list` and the handler refuses with "Cart is empty." about a basket the shopper
     * is looking at a line in.
     *
     * THAT SENTENCE IS FALSE, AND A FALSE REFUSAL IS THE DEFECT GAP-280 IS FILED UNDER. The whole
     * finding is a user-visible dead end: a total the shopper could not pay, refused with "Product
     * not found ." about a product that exists, naming no line. Replacing one false sentence with
     * another would close the arithmetic and leave the dead end exactly where it was -- the shopper
     * is now told their cart is empty while they can see what is in it, which is, if anything,
     * harder to act on. GAP-303 is the register's name for that class.
     *
     * SO THE EMPTY-BASKET REFUSAL ASKS THE `carts` ROWS WHY. Returns null when the basket really is
     * empty, so the caller keeps its own wording; otherwise the accurate refusal and the lines to
     * put in `unavailable_products`, which is what lets the shopper find and remove them. The log
     * line is written here so the five call sites cannot drift in what they record, which is the
     * same reason {@see foreignBasketRefusal()} exists.
     *
     * @return array{message: string, lines: array<int, array<string, mixed>>}|null
     */
    protected function emptyBasketForeignRefusal($store, string $where): ?array
    {
        $lines = $this->foreignCartRowsOf($store);

        if ($lines === []) {
            return null;
        }

        /*
         * THE MESSAGE IS A CONSTANT AND `$where` IS CONTEXT, which is not a style choice.
         * `SecurityLogInventoryTest`'s census matches a quote immediately after the opening
         * parenthesis, so `$where . ' refused: ...'` is a `warning` the ratchet structurally
         * CANNOT see -- a log line with no row in `docs/security/P01-OBSERVABILITY-INVENTORY.md`
         * and therefore, in that document's own words, no stated destination. The same test
         * records 23 call sites that were invisible for the neighbouring reason (the message sat
         * on the next line) and treats that as the defect rather than the formatting. So the
         * sentence is static and the caller's label rides in the context, where a reader filtering
         * the log can still get it.
         */
        \Illuminate\Support\Facades\Log::warning(
            'checkout refused: every line in the basket names a product this store does not sell',
            [
                'where' => $where,
                'store_id' => $store->id ?? null,
                'customer_id' => auth('customers')->id(),
                'lines' => count($lines),
            ]
        );

        return ['message' => $this->foreignBasketRefusal($lines), 'lines' => $lines];
    }

    /**
     * The shopper-facing refusal for a basket the guard objects to — GAP-280 (B).
     *
     * ONE WORDING FOR ALL THREE API REFUSALS, which they did not have: `payment_sheet` said
     * "Your cart contains an item this store does not sell." while `place_order` and `ordersave`
     * said "Product not found ." — the message this codebase uses when a product does NOT EXIST, so
     * a shopper and a merchant reading a support ticket were both sent looking for a deletion that
     * never happened. Unified here so the three cannot drift again, and placed on the trait rather
     * than in the controller so the gateway arm can adopt it without a second copy.
     *
     * `item this store does not sell` IS PRESERVED VERBATIM as a substring: eight assertions in
     * `ForeignProductCartChainTest` match on it, including on the gateway arm this workstream must
     * not edit. The names are APPENDED rather than replacing it.
     *
     * A line with no usable name falls back to the nameless wording rather than printing an id:
     * `carts` carries no name column, so a basket assembled by a writer that did not set one would
     * otherwise print "item #412" at a shopper.
     *
     * @param  array<int, array{name: string}>  $lines
     */
    protected function foreignBasketRefusal(array $lines): string
    {
        $named = array_values(array_filter(array_map(
            static fn ($line) => trim((string) ($line['name'] ?? '')),
            $lines
        ), static fn ($name) => $name !== ''));

        if ($named === []) {
            return __('Your cart contains an item this store does not sell.');
        }

        return __('Your cart contains an item this store does not sell: :products', [
            'products' => implode(', ', array_unique($named)),
        ]);
    }

    /**
     * What a handler returns when the basket names another merchant's product.
     *
     * Its own text, separate from the quantity and state refusals, so a log line or a support
     * conversation can tell which of the three fired -- and so the regression tests can assert
     * it rather than inferring it from an absent order.
     */
    /**
     * D-22 / F121. DOES THE BASKET NAME A ROW THAT NO LONGER EXISTS?
     *
     * Asked of the `carts` rows DIRECTLY, and asked BEFORE the cart read, because the cart read is
     * where the crash is. `Cart::cart_list_cookie()` and `Api\ApiController::cart_list()` both do
     *
     *     $cart_product_data = Product::find($value->product_id);
     *     ... $cart_product_data->id ... $cart_product_data->product_type ...
     *     $ProductVariant = ProductVariant::find($value->variant_id);
     *     $variant_name = $ProductVariant->variant;
     *
     * with no null test, at about a dozen sites between them. A line whose product or variant row
     * has been deleted since it was added therefore makes the gateway return answer with an
     * unhandled `ErrorException`, on both the guest and the authenticated arm.
     *
     * MEASURED on a driven Khalti return before this guard existed: `Attempt to read property "id"
     * on null` for a deleted product, `Attempt to read property "discount_price" on null` for a
     * deleted variant, zero orders written, and -- the one piece of good news -- no decrement,
     * because the cart read precedes the stock loop. That ordering is also why D-13's restoration
     * test could never reach the in-loop exits it was written for (F121).
     *
     * WHY NOT GUARD THE DEREFS THEMSELVES. `Cart::cart_list_cookie()` and `cart_list()` are read by
     * the storefront cart page, the sidebar, the API and nine checkout writers. Making a dangling
     * line SKIP would silently drop it from a basket the shopper has already paid for, and making
     * it yield nulls changes an array shape all of those read. The gateway return is the surface
     * where a dangling line is dangerous, so the guard lives here, additive, and nothing else
     * changes behaviour.
     *
     * NOT the same question as `basketHasForeignProduct()`, which deliberately `continue`s on a
     * missing row ("not a provable mismatch") -- precisely the line this one catches.
     */
    protected function basketHasMissingProductRow($store): bool
    {
        if (empty($store) || empty($store->id)) {
            return false;
        }

        /*
         * THE PRINCIPAL IS DERIVED HERE, NOT PASSED IN -- and that is the THIRD version of these
         * lines, each correction coming from something the project already knew.
         *
         * The first read `->where('cookie_session_id', $guestCookie)`. Laravel turns a null value
         * into `whereNull()`, and `carts.cookie_session_id` is nullable with no default, so EVERY
         * registered customer's row in the store carries NULL there: the predicate silently became
         * "this store's customer baskets", and one deleted catalogue product would have refused
         * every cookie-less guest's return. The reviewer found that, and then
         * `NullCookieCartTest::test_no_host_query_names_cookie_session_id_outside_the_scope`
         * failed on the same line -- a census that exists precisely because the mistake has been
         * made here before.
         *
         * The second took `$customerId` and `$guestCookie` as ARGUMENTS, and
         * `CartScopesTest::test_every_for_customer_call_names_the_authenticated_principal` refused
         * it: that census allows `forCustomer()` to be handed the authenticated principal and
         * nothing else. It is right, and not merely about spelling. CLAUDE.md's most productive
         * rule in this codebase is "derive the target from the authenticated principal; never from
         * request input", and a guard that ACCEPTS an id is one careless call site away from being
         * handed `$request->customer_id`. There is nothing for a caller to supply, so it supplies
         * nothing.
         *
         * Both scopes fail CLOSED on their predicate and therefore OPEN on this guard's answer:
         * `forGuestCookie()` is `whereRaw('1 = 0')` for anything that is not a non-empty string,
         * `forCustomer()` the same for anything that is not a positive integer. That is correct
         * rather than convenient -- this guard exists to pre-empt a crash in the cart read, and a
         * principal with no identifiable basket has no basket for that read to crash on.
         */
        $customerId = auth('customers')->id();
        $guestCookie = \Cookie::get('cart');

        $query = \App\Models\Cart::withoutGlobalScopes()->where('store_id', $store->id);

        $query = $customerId
            ? $query->forCustomer(auth('customers')->id())
            : $query->forGuestCookie(is_string($guestCookie) ? $guestCookie : '');

        $rows = $query->get(['product_id', 'variant_id']);

        foreach ($rows as $row) {
            if (empty($row->product_id) || ! is_numeric($row->product_id)) {
                continue;
            }

            if (! \App\Models\Product::withoutGlobalScopes()->whereKey($row->product_id)->exists()) {
                return true;
            }

            if (! empty($row->variant_id) && is_numeric($row->variant_id) && (int) $row->variant_id !== 0) {
                if (! \App\Models\ProductVariant::withoutGlobalScopes()->whereKey($row->variant_id)->exists()) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * D-22 / F121. The refusal for a basket naming a deleted row.
     *
     * TWO THINGS ABOUT THIS REFUSAL ARE DELIBERATE AND NEITHER IS COSMETIC.
     *
     * It is logged at `critical` WITH the verification outcome, because the caller is expected to
     * have verified the capture before reaching here. When the money WAS collected this is the only
     * durable record that a paid customer has no order, and a merchant needs the amount to settle
     * it. When it was not, the same line reads as an ordinary refusal.
     *
     * And it does NOT claim the payment was applied. The foreign-product refusal next door says
     * "your payment has not been applied to an order", which is the right sentence there and the
     * wrong one here: on this path the payment may well have been taken. The shopper is told the
     * item is unavailable and to contact the store, which is true either way.
     */
    /**
     * D-13 FOLLOW-UP. A HANDLER THAT GIVES UP *AFTER* THE CAPTURE WAS CLASSIFIED MUST SAY SO.
     *
     * Hoisting the verification above the cart read bought the thing D-13 needed -- no stock moves
     * before the payment is known -- and opened something the project's reviewer named: there are
     * now ~450 lines between "Khalti confirmed this capture" and the order write, and several of
     * the exits in that window returned `{status: 0}` with NO LOG AT ALL. Before the hoist those
     * exits ran before the verify call, so "verify was called" implied either an order or a
     * rejection; now it does not.
     *
     * This does NOT write the order -- the register records that as the owner's open half of D-22,
     * because an order line for a product that no longer exists is a shape the merchant UI, the
     * invoices and the Flutter app all read. What it does is make a collected capture with no order
     * RECOVERABLE instead of silent, which is the minimum the instruction "do not lose a paid
     * order" can mean while the decision is outstanding.
     *
     * `capture_was_confirmed` is the field to search on: true means money moved and this shopper
     * has no order.
     */
    protected function logGatewayExitAfterCapture(string $gateway, string $why, $verification = null, $amount = null): void
    {
        $confirmed = $verification !== null && $verification->isVerified();

        Log::critical('Gateway return gave up after the capture was classified: ' . $why, [
            'gateway' => $gateway,
            'reason' => $why,
            'verification_outcome' => $verification->outcome ?? null,
            'capture_was_confirmed' => $confirmed,
            'expected_total' => $amount === null ? null : (string) $amount,
            'authenticated_customer' => optional(auth('customers')->user())->id,
        ]);
    }

    /**
     * Tell the merchant a capture may have happened with no order, WITHOUT deciding the response.
     *
     * EXTRACTED FROM `gatewayReturnMissingProductRefusal()` SO A SECOND HANDLER COULD REUSE IT, and
     * the reason is worth stating. That method ends in `redirect()->back()`, which is the right
     * answer for the four gateway handlers that call it — they are web handlers reached by a browser
     * and their siblings all redirect. `PaymentController::getProductStatus()` is NOT: every refusal
     * in that method answers with `$this->error([...])` (`ApiResponser`: HTTP 200 with `status: 0`).
     * Returning a redirect from there would make one refusal in that handler a different shape from
     * every other, on the path that `app/Services/PaymentService.php` names 48 times as a return,
     * cancel or callback URL. So the notification is shared and the response is each handler's own.
     *
     * The capture state is the honest one of three and the reasoning is unchanged — see the caller's
     * docblock, including why collapsing `unverifiable` into `rejected` was wrong.
     */
    protected function noteCaptureWithoutOrder(string $gateway, $verification = null, $amount = null, $store = null): void
    {
        if ($verification === null) {
            $captureState = 'unknown';
        } elseif ($verification->isVerified()) {
            $captureState = 'confirmed';
        } elseif ($verification->outcome === \App\Services\PaymentVerificationResult::REJECTED) {
            $captureState = 'rejected';
        } else {
            $captureState = 'unknown';
        }

        if ($captureState !== 'rejected' && $store !== null && ! empty($store->id)) {
            app(\App\Services\StoreNotificationService::class)->captureWithoutOrder(
                (int) $store->id,
                $gateway,
                $amount === null ? null : (string) $amount,
                $captureState,
                'missing_product_row'
            );
        }
    }

    protected function gatewayReturnMissingProductRefusal(Request $request, string $gateway, $verification = null, $amount = null, $store = null)
    {
        Log::critical('Gateway return refused: the basket names a product or variant row that no longer exists.', [
            'gateway' => $gateway,
            'path' => $request->path(),
            'ip' => $request->ip(),
            'authenticated_customer' => optional(auth('customers')->user())->id,
            'verification_outcome' => $verification->outcome ?? null,
            'capture_was_confirmed' => $verification !== null ? $verification->isVerified() : null,
            'expected_total' => $amount === null ? null : (string) $amount,
        ]);

        /*
         * D-22's OPEN HALF, CLOSED AS FAR AS IT CAN BE CLOSED HERE.
         *
         * A `critical` log is not a merchant-visible record. This writes the capture to
         * `store_notifications`, which the web bell and the shipped app both already read, so a
         * merchant can settle or refund it deliberately instead of meeting it in a support
         * ticket. It creates no order, moves no stock and changes no money -- writing the ORDER
         * is option (A) in the register and stays BLOCKED, because its safety is a claim about
         * how a second repository renders a line whose product is gone.
         *
         * THE CAPTURE STATE IS THE HONEST ONE OF THREE, not a guess:
         *
         *   confirmed - a verifier positively said so. Only Khalti has one on this path.
         *   unknown   - either the gateway has NO verifier at all, or its verifier answered
         *               UNVERIFIABLE. `PaymentVerificationService` holds three provider verifiers
         *               and Easebuzz, PaiementPro and CinetPay are none of them, so every return
         *               there is unproven by construction; and `UNVERIFIABLE` is defined on
         *               `PaymentVerificationResult` as "verification could not be performed at
         *               all -- a missing field name, a missing shared secret, an unreachable
         *               gateway", with the explicit note that it is NOT success. In both cases the
         *               money may already have been taken.
         *   rejected  - the gateway was reachable and said NO. No notification: nothing was
         *               captured, so there is nothing to settle, and a bell that rings for failed
         *               payments is a bell nobody reads.
         *
         * THE FIRST VERSION OF THESE THREE LINES COLLAPSED `unverifiable` INTO `rejected`, with
         * `$verification->isVerified() ? 'confirmed' : 'rejected'` -- so an unreachable gateway or
         * a missing shared secret would have told the merchant nothing while the customer's card
         * may well have been charged. A sibling test's khalti data set failed on it, which is the
         * only reason it is not in this file today.
         */
        $this->noteCaptureWithoutOrder($gateway, $verification, $amount, $store);

        return redirect()->back()->with(
            'error',
            __('An item in your cart is no longer available. Please contact the store before paying again.')
        );
    }

    protected function gatewayReturnForeignProductRefusal(Request $request, string $gateway)
    {
        Log::warning('Gateway return refused: basket names a product from another store.', [
            'gateway' => $gateway,
            'path' => $request->path(),
            'ip' => $request->ip(),
            'authenticated_customer' => optional(auth('customers')->user())->id,
        ]);

        return redirect()->back()->with(
            'error',
            __('Your cart contains an item this store does not sell. Your payment has not been applied to an order — please contact the store.')
        );
    }

    /**
     * What a handler returns when a basket cannot be priced.
     *
     * Separate text from the state refusal so a log or a support conversation can tell the two
     * apart, and so the regression tests can assert which guard fired.
     */
    /**
     * THE STORE'S GATEWAY COULD NOT BE CONFIGURED -- a DIFFERENT refusal from every other one here,
     * and it needs its own message for a reason that a test caught rather than a reviewer.
     *
     * The first cut of the AuthorizeNet setup fix reused `gatewayReturnRefusal()`, which is the
     * NO-STORED-STATE refusal. `GatewayReturnTrustBoundaryTest::
     * test_the_guard_refuses_only_when_the_stored_state_is_absent` then failed on the authorizenet
     * data set: with state present the handler still produced that exact message, so a test whose
     * whole job is to prove the state guard does not over-refuse could no longer tell the two causes
     * apart. Two different failures must not share one flash string.
     *
     * It is also the honest message. "We could not confirm your checkout details" tells a shopper to
     * check their own basket; the truth is that the STORE has not finished configuring its payment
     * gateway, and only the merchant can act on that.
     */
    protected function gatewayReturnConfigurationRefusal(Request $request, string $gateway, ?string $reason = null)
    {
        Log::warning('Gateway return refused: the gateway request could not be built.', [
            'gateway' => $gateway,
            'path' => $request->path(),
            'authenticated_customer' => optional(auth('customers')->user())->id,
            // The MESSAGE only, never the trace: the block this comes from holds the card number,
            // the expiry and the CVV, and a trace would carry its arguments.
            'reason' => $reason,
        ]);

        return redirect()->back()->with(
            'error',
            __('This store\'s payment gateway is not configured. Your payment has not been applied to an order — please contact the store.')
        );
    }

    protected function gatewayReturnQuantityRefusal(Request $request, string $gateway)
    {
        Log::warning('Gateway return refused: basket holds a non-positive quantity.', [
            'gateway' => $gateway,
            'path' => $request->path(),
            'ip' => $request->ip(),
            'authenticated_customer' => optional(auth('customers')->user())->id,
        ]);

        return redirect()->back()->with(
            'error',
            __('Your cart contains an invalid quantity. Your payment has not been applied to an order — please contact the store.')
        );
    }

    /**
     * What a handler returns when there is no stored state.
     *
     * A redirect rather than `abort(403)`: the caller may be a shopper whose session expired on
     * a real payment, and a bare 403 page tells them nothing. The sibling GuardsPlanActivation
     * uses 403 because its caller is an authenticated merchant on an admin screen. Neither uses
     * 401 -- repo B's lib/network/network.dart turns any 401 into a forced logout.
     */
    protected function gatewayReturnRefusal()
    {
        return redirect()->back()->with(
            'error',
            __('We could not confirm your checkout details. Your payment has not been applied to an order — please contact the store before trying again.')
        );
    }

    /**
     * The key inside the stored state naming the RAIL the checkout was initiated for (GAP-284).
     *
     * DECLARED DOWN HERE, WITH THE PREDICATE THAT USES IT, AND THAT IS NOT STYLE. Inserting these
     * near the other constants shifted every line below them, and MEASURED: 454 `file:line`
     * citations to this trait and to PaymentService went stale across 86 files, 355 of them
     * pointing at a line whose content had meaning. Appending instead leaves every existing
     * citation where it was. The reasoning that would otherwise sit here is in
     * `CrossRailCheckoutAdoptionTest` and `BenefitChargeClaimTest`, which is where it is
     * falsifiable anyway.
     */
    public const CHECKOUT_GATEWAY_KEY = 'checkout_gateway';

    /**
     * The `$gateway` label of the ONE return handler that legitimately serves many rails.
     *
     * `PaymentController::getProductStatus` is the storefront return for roughly forty rails, so
     * it cannot be bound to a single stamp; its own control is the `payment_type` switch inside it.
     */
    public const MULTI_RAIL_RETURN = 'storefront-return';

    /**
     * Is this stored checkout another rail's? GAP-284.
     *
     * `storedCheckoutState()` used `$gateway` for its log line and nothing else, so any of these
     * handlers could consume any other's checkout -- which is how the `GAP-138` capture check was
     * reachable around. MEASURED on the real routes: a `Tap` checkout was written by
     * `/get-payment-paiementpro`, stock decremented and basket emptied.
     *
     * THREE PROPERTIES, each asserted in `CrossRailCheckoutAdoptionTest` because each would
     * otherwise be a worse defect than the one closed:
     *
     *   - CASE-INSENSITIVE. `process()` spells its cases `Paiementpro`, `CinetPay`,
     *     `AuthorizeNet`, `NMI`; the handlers pass the lowercase forms. A case-sensitive test
     *     would refuse every legitimate return on four of six rails.
     *   - AN ABSENT STAMP PASSES. A session stored before this shipped carries none, and refusing
     *     those strands in-flight checkouts: shopper charged, no order.
     *   - CALLED ABOVE `claimGatewayReturn()`, in every caller. The checkout claim is keyed on the
     *     nonce alone, so claiming before refusing would deny the legitimate return of the very
     *     checkout this could not write.
     *
     * The `responsecode` gate the row also names is deliberately untouched; `BenefitChargeClaimTest`
     * and `PaiementProPaymentController`'s own docblock record the owner decision behind that.
     *
     * @param  array<string, mixed>  $state
     */
    private function stateBelongsToAnotherRail(Request $request, string $gateway, array $state): bool
    {
        if ($gateway === self::MULTI_RAIL_RETURN) {
            return false;
        }

        $stamped = $state[self::CHECKOUT_GATEWAY_KEY] ?? null;
        $stamped = is_scalar($stamped) ? strtolower(trim((string) $stamped)) : '';

        if ($stamped === '' || $stamped === strtolower(trim($gateway))) {
            return false;
        }

        Log::warning('Gateway return refused: the stored checkout belongs to another rail.', [
            'handler_gateway' => $gateway,
            'checkout_gateway' => $state[self::CHECKOUT_GATEWAY_KEY] ?? null,
            'path' => $request->path(),
            'method' => $request->method(),
            'ip' => $request->ip(),
            'authenticated_customer' => optional(auth('customers')->user())->id,
            'store_id' => $state['store_id'] ?? null,
        ]);

        return true;
    }
}
