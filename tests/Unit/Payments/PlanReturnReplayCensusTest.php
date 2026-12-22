<?php

namespace Tests\Unit\Payments;

use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\Commerce\OrderWriteCensus;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * THE PLAN-ORDER REPLAY POSTURE, PER WRITER — THE HALF `P01-D2`'s CENSUS EXCLUDES.
 * =================================================================================================
 *
 * WHY THIS FILE EXISTS, AND IT IS A GAP IN AN INSTRUMENT RATHER THAN A GAP IN CODE.
 *
 * `P01-D2`'s criterion is *"Replay of a gateway return cannot produce a second order or a second
 * charge"*, and the matrix row expands it to *"on every writer"*. The instrument that answers it is
 * `Tests\Feature\Commerce\GatewayReplayGuardCensusTest`, which censuses **16 write sites** and
 * classifies each. That census is correct and deliberately scoped: it reads
 * `OrderWriteCensus::customerOrderSites()`, i.e. sites whose resolved class is `App\Models\Order`,
 * and its sibling case `test_plan_purchases_are_counted_separately_and_are_not_order_writers()`
 * pushes the plan population out with the sentence
 *
 *   > "The plan control is the fail-closed plan_activation map in config/payments.php, proven by
 *   > PlanPaymentFailClosedTest — not the gateway-return replay claim."
 *
 * This is `LIMB-D2-PLAN` in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s `P01-D2` row, and the
 * exclusion is BY CONSTRUCTION rather than by oversight: `customerOrderSites()` is
 * `array_filter(self::sites(), fn ($s) => $s['class'] === 'App\Models\Order')`, a class
 * equality test, so no `PlanOrder` site can enter that population however the census is
 * improved. `P01-D2`'s *every writer* criterion therefore needs a SECOND population, which is
 * what this file is — making the first census stricter could never discharge it.
 *
 * **That sentence is true of a MINORITY of the plan-order writing methods and silent about the rest.**
 * The figures are asserted by `test_the_fail_closed_map_is_the_control_for_a_minority_of_the_plan_
 * population()` and are deliberately NOT restated here: this sentence read "24 of the 64" for the
 * first draft of this file against an asserted 23, which is the duplicated-figure hazard CLAUDE.md
 * records for the model-caching census — **a figure duplicated into a second place is only safe if
 * something checks it**, and prose in a docblock is not checked. Read the case.
 *
 * So "every writer" cannot be read off the 16-site census: `plan_orders` is an order
 * table, a subscription activation is a charge, and `assignPlan()` moves an entitlement — a replayed
 * plan return is exactly the thing `P01-D2` forbids, on a population that census does not look at.
 *
 * THIS FILE DOES NOT FIX ANYTHING, AND MUST NOT BE READ AS CLAIMING THE POPULATION IS SAFE.
 * **CORRECTED 2026-12-14, AND THE STALENESS IS ITSELF THE LESSON.** This paragraph said `GAP-326`
 * records one member of the unguarded family and that its fix waits on owner question `B1`. Both
 * halves are now false: `TapPaymnetController::planGetTapStatus` was guarded on 2026-12-01/02 and
 * `B1` was discharged by `J28`, so `GAP-326` is CLOSED — while
 * `test_the_unguarded_replayable_family_is_now_empty` below, in this same file, has recorded
 * `THREE -> ZERO ON 2026-12-02` the whole time. **A green assertion and a docblock in one file
 * disagreed for twelve days, which is why a docblock is not evidence and the case is.** `GAP-440`
 * still widens the question from one rail to the **five** this census measures, and `GAP-1418`
 * records ten further rails counted BY SHAPE rather than driven — a shortlist, not a defect count.
 * Adopting the guards is three calls per rail and is **not** done here.
 *
 * **AND THE FIRST READING SAID SEVEN. THREE RAILS CAME OUT OF THE FAMILY WHEN THEY WERE MEASURED
 * RATHER THAN CLASSIFIED, WHICH IS THE MOST USEFUL THING IN THIS FILE.** Asking "does the method
 * call a `GuardsPlanActivation` control" is the wrong question, because it is not the only control
 * in play. `plan_orders.order_id` is UNIQUE, so a rail that writes a payment-constant value there
 * cannot write a second row for one payment at all — and `Powertranz` writes the provider's own
 * `OrderIdentifier`. That was found by DRIVING it and getting **one** plan order where the
 * classification predicted two, then proving the mechanism: same identifier twice -> 1 row, two
 * different identifiers -> 2 rows. `Paynow` forgets its `pollUrl` on the statement after it reads
 * it, and `MyFatoorah` forgets its session key before any branch. So the real discriminator is
 * **what lands in the unique `order_id` column, and whether the reference is single-use** — and
 * both halves are now asserted rather than described.
 *
 * WHAT IT PINS, AND WHY EACH LIMB EXISTS.
 *
 *   1. THE POPULATION, IN BOTH DIRECTIONS. Every plan-order write method is declared below with a
 *      bucket and a reason. A new rail that lands undeclared reddens; a declared rail that is
 *      removed or renamed reddens too. The order census learned this the hard way — its own
 *      regression case records four rewrites that each produced a wrong number.
 *
 *   2. THE CONTROL, PER METHOD AND COMMENT-STRIPPED. `OrderWriteCensus::methodCalls()` is reused
 *      rather than a second scanner. A file-wide `str_contains()` credits an inert `use` statement
 *      — which is precisely how the previous order census counted `PayUPaymentController` among the
 *      guarded — and an un-stripped body credits a docblock that merely NAMES the control.
 *
 *   3. THE GUARDED AND UNGUARDED SETS ARE ASSERTED AGAINST EACH OTHER. Declaring a rail
 *      `REPLAYABLE_UNGUARDED` is only evidence if nothing in it calls a control, and declaring one
 *      guarded is only evidence if it really does. Both directions, or the declaration is a label.
 *
 * ONE HOP OF INDIRECTION IS WHY THE DECLARATION NAMES THE CALL AND NOT JUST THE TRAIT.
 * `PaystackPaymentController::getPaymentStatus` reaches the replay guard through a private wrapper,
 * `paystackReplayAnswer()`. A census keyed on the four trait method names reads it as
 * **UNGUARDED** — measured, and it was the first thing this census got wrong. The declaration below
 * therefore carries the symbol each rail actually calls, so a wrapper is named rather than guessed
 * at, and `test_every_guarded_rail_really_calls_the_control_it_declares` can check the real one.
 *
 * AND ONE CANDIDATE WAS REFUTED BY READING IT, WHICH IS THE HALF WORTH KEEPING.
 * `MyFatoorahController::paymentCallback` has the family's exact shape — a provider status lookup
 * (`InvoiceStatus == 'Paid'`) followed by `new PlanOrder` and `assignPlan()`, with no trait guard
 * anywhere — and it is **not** in the unguarded bucket, because its plan branch is gated on
 * `$MyFatoorahSession['plan_id']` and the method `forget()`s that session key on its FIRST
 * statement, before any branch. A replay therefore finds no session and falls to the
 * `Oops something went wrong.` arm. It is declared `SINGLE_USE_SESSION` with that reason, and the
 * assertion that it clears the key is what keeps the refutation honest: delete the `forget()` and
 * this file says so rather than the rail silently joining the family.
 *
 * WHAT THIS CENSUS CANNOT DO, STATED SO THE PASS IS NOT OVER-READ. It reads source and the route
 * table. It does not drive a provider. `Tests\Feature\Security\PlanReturnReplayFamilyTest` drives
 * the one member whose verification goes through Laravel's own HTTP client and can therefore be
 * faked; for the rest the outbound call is a raw cURL or a vendor SDK, which is the same reason
 * `GAP-326` is read rather than driven and the reason `PlanActivationReplayGuardTest` records that
 * twelve of its own cases once passed against unguarded code by measuring the network failure.
 */
class PlanReturnReplayCensusTest extends TestCase
{
    use StripsSourceComments;

    /**
     * The activation map in `config/payments.php` refuses the route outright, so there is nothing
     * for a replay to repeat. Proven behaviourally per provider by `PlanPaymentFailClosedTest` and
     * structurally by `PlanPaymentPostureTest`. This is the bucket the order census's one sentence
     * about the plan population describes.
     */
    private const FAIL_CLOSED = 'fail-closed/plan_activation map';

    /** One of `GuardsPlanActivation`'s replay controls is called on this path. */
    private const REPLAY_GUARDED = 'replay-guarded';

    /**
     * Not a browser return at all: the method that OPENS the checkout. It writes a plan order only
     * on a coupon-covers-everything or free-plan shortcut, which no provider arrival reaches, so a
     * gateway-return replay claim is the wrong control for it. Several of these are additionally
     * fail-closed through the same map; where they are, the fail-closed bucket is the stronger
     * statement and is the one declared.
     */
    private const INITIATOR = 'initiator/not-a-provider-return';

    /**
     * A human with a panel session does the activating: the platform operator approving a bank
     * transfer or a plan request, or assigning a plan by hand. No third-party arrival to replay.
     */
    private const AUTHORISED_ACTOR = 'operator-or-merchant-authorised';

    /**
     * The provider call on this path CREATES or CAPTURES the charge rather than reporting on one.
     * Repeating it is a fresh authorisation attempt against the provider — a new charge, or the
     * provider's own duplicate refusal — not a silent second activation off one payment. That is a
     * different risk and a different control; it is not this census's finding, and saying so here
     * keeps the finding's membership honest rather than inflated.
     */
    private const ONE_SHOT_CHARGE = 'one-shot-provider-charge';

    /**
     * The reference lives only in the session and the session key is cleared before it is used, so
     * the path is single-use by construction rather than by a guard.
     */
    private const SINGLE_USE_SESSION = 'single-use-session';

    /**
     * THE ENGINE REFUSES THE SECOND ROW, AND THIS BUCKET IS THE CENSUS'S OWN CORRECTION.
     * =============================================================================================
     *
     * `plan_orders.order_id` is `$table->string('order_id', 100)->unique()`
     * (`2023_12_11_102124_create_plan_orders_table`). A rail that writes a value which is CONSTANT
     * for one payment therefore cannot write a second row for that payment at all: the insert
     * violates the unique key, the handler's own `catch` turns it into a redirect, and nothing is
     * recorded. That is real idempotency, enforced where this repository already says idempotency
     * belongs — `2026_10_30_000100_create_order_gateway_references_table`'s own docblock:
     * *"idempotency → the same unique key, enforced by the engine rather than by a read-then-write"*.
     *
     * **THIS BUCKET EXISTS BECAUSE THE FIRST VERSION OF THIS CENSUS WAS WRONG AND DRIVING IT SAID
     * SO.** The first reading classified seven rails as replayable on the ground that none calls a
     * `GuardsPlanActivation` control — which is true and is not the question. `PlanReturnReplay
     * FamilyTest` drove Powertranz expecting a second activation and measured **one** plan order,
     * and the mechanism was then proved rather than guessed: the same `OrderIdentifier` twice
     * gives **1** row, two different identifiers give **2**. So the discriminator is not "does the
     * rail call a guard" but **"what lands in the unique `order_id` column, and is the reference
     * single-use"**. Three of the seven came out of the family on that measurement.
     *
     * AND THE CONTROL IS INCIDENTAL, WHICH IS WHY IT IS ASSERTED RATHER THAN TRUSTED. Nothing in
     * either rail says "this value is the replay key". Five sibling rails mint their own order id
     * with `uniqid()` or `time()`, so changing one of these two to match them would read as
     * consistency and would silently move it into the family.
     * `test_every_engine_refused_rail_still_writes_a_payment_constant_order_id` is the only thing
     * that would say so.
     *
     * **AND THE REFUTATION IS BOUNDED, WHICH IS STATED HERE RATHER THAN LEFT TO BE NOTICED.** What
     * is established is that THIS REPOSITORY'S migrations build an index that refuses the replay,
     * measured on MariaDB 10.11.14 by `verify-plan-return-replay-key-on-mysql.php` (11 checks, 0
     * failures) — this is `CAVEAT-440-PROD`, named in `GAP-440` so that a promotion citing the
     * three refutations has to confront it rather than meet it as prose. It is NOT established
     * that the LIVE `plan_orders` carries that index: the table
     * dates from 2023, CLAUDE.md's rule is that the migrations are not the schema, and GATE F's
     * promotion is a no-op against production by design. The sibling harness
     * `verify-plan-order-id-uniqueness-on-mysql.php` (GAP-231) already says exactly this, and it
     * is why its own caller uses `EXISTS` rather than a join. So if production's table lacks the
     * unique key, Powertranz is in `GAP-440`'s family THERE and this bucket is a statement about
     * this repository only. `GAP-440` carries that caveat.
     */
    private const ENGINE_REFUSED = 'engine-refused/unique order_id';

    /**
     * THE PAID ACTIVATION IS REFUSED BEFORE ANY OF THIS MATTERS — owner decision `D-33`.
     * =============================================================================================
     *
     * `RefusesDeferredGateway::refuseDeferredGatewayPaidActivation()` runs ABOVE the handler's
     * `if ($plan)` and above its verify call, and `DEFERRED_GATEWAYS` is the hard-coded
     * `['Benefit', 'Flutterwave']`. It refuses whenever the server-decided price is above zero, and
     * for `FlutterwaveController` the price is the PLAN'S OWN: that class uses only
     * `RefusesDeferredGateway`, so the trait's `method_exists($this, 'serverOwnedPlanPrice')` is
     * false and the caller cannot drive the price to zero. **No paid plan can be activated on that
     * rail at all**, so a replay question about it is moot.
     *
     * **THIS BUCKET EXISTS BECAUSE AN INDEPENDENT REVIEW CAUGHT THIS CENSUS ASSERTING A FALSE
     * MEMBERSHIP WHILE GREEN, AND THE REASON IS THE TWO-AXIS TRAP ON THE AXIS THIS FILE'S OWN
     * DOCBLOCK NAMES.** `CONTROLS` enumerated the five `GuardsPlanActivation` symbols only, so
     * `test_every_unguarded_rail_calls_none_of_the_controls()` searched a name set that omitted
     * `refuseDeferredGateway*` entirely. The SAFE SET was inverted — *which rails must be clean* —
     * and the RECOGNISER was left as a known list of controls. So Flutterwave sat in the
     * replayable family, the family read FIVE, and nothing could say otherwise. The name set is now
     * complete AND the recogniser is inverted a second time by
     * `test_no_family_rail_uses_an_undeclared_refusal_trait()`, so a NEW refusal mechanism reddens
     * by default instead of being invisible.
     */
    private const DEFERRED_REFUSED = 'deferred-gateway/paid activation refused (D-33)';

    /**
     * THE PROVIDER'S REFERENCE IS NEVER BOUND TO THE SESSION THAT PRICES THE ORDER.
     * =============================================================================================
     *
     * **RE-OPENED 2026-12-01 BY AN INDEPENDENT REVIEW: THIS CENSUS HAD REFUTED IT, AND THE
     * REFUTATION DESCRIBED THE WRONG PROPERTY.** MyFatoorah's session key IS single-use —
     * `paymentCallback()` reads `MyFatoorahSession` and `forget()`s it on its first statement, so a
     * literal one-step replay reaches the `Oops something went wrong.` arm, and that measurement
     * stands. What it does not establish is that the PAYMENT is single-use, because the two are not
     * tied together:
     *
     *   - `:140`  `$paymentId = request('paymentId')`      — the reference is CALLER-SUPPLIED
     *   - `:143`  `getPaymentStatus($paymentId, …)`         — the provider is asked about THAT id
     *   - `:150`  `Plan::find($MyFatoorahSession['plan_id'])` — the plan comes from the SESSION
     *   - `:160`  `$order->price = $MyFatoorahSession['price']` — so does the price
     *
     * and **nothing compares the response's reference with `$MyFatoorahSession['order_id']`**. The
     * session is written only after `getInvoiceURL()` succeeds (`:91` then `:99`), and creating an
     * invoice costs nothing and is unlimited. So: pay once for the cheapest plan and keep the
     * `paymentId`; start a checkout for the DEAREST plan to mint a fresh session and abandon it at
     * MyFatoorah; return with the OLD paid `paymentId`. The provider confirms a real payment, the
     * row is priced and planned from the NEW session, and the plan is assigned. Repeat
     * indefinitely on one payment.
     *
     * SO THIS IS NOT THE FOUR RAILS' SHAPE AND IS NOT COUNTED WITH THEM. Those replay ONE return
     * against its own state; this substitutes a paid reference across two sessions, and the control
     * it needs is different — **bind the provider's returned reference to the session's `order_id`,
     * or key a replay guard on `paymentId`** — so folding it into the family would misdescribe the
     * remedy. `SINGLE_USE_SESSION` named the key's lifetime and read as though it named the
     * control; that is the correction.
     */
    private const UNBOUND_REFERENCE = 'provider reference not bound to the session';

    /**
     * THE FINDING. A provider STATUS LOOKUP — which answers the same way on every replay for a
     * genuinely paid transaction — followed by `new PlanOrder` and `assignPlan()`, with none of
     * `GuardsPlanActivation`'s four controls anywhere on the path and no fail-closed entry.
     */
    private const REPLAYABLE_UNGUARDED = 'REPLAYABLE-UNGUARDED';

    /**
     * Every plan-order write method, its bucket, the symbol it calls for its control (null where it
     * declares none), and the reason.
     *
     * @var array<string,array{0:string,1:?string,2:string}>
     */
    private const RAILS = [
        'AamarpayController.php::paywithaamarpay' => [self::INITIATOR, null,
            'The checkout opener. Builds the Aamarpay request and publishes pay.aamarpay.success; '
            . 'its plan-order write is the coupon-covers-the-price shortcut, which no provider '
            . 'arrival reaches.'],
        'AamarpayController.php::aamarpaysuccess' => [self::FAIL_CLOSED, 'assertPlanActivationEnabled',
            'config/payments.php `aamarpay`.'],

        'AuthorizeNetPaymnetController.php::planPayWithAuthorizeNetData' => [self::ONE_SHOT_CHARGE, null,
            'The SDK authCapture runs HERE, on a posted card: `getResultCode() == "Ok"` is the '
            . 'result of creating the charge, not a lookup on an existing one. Classified by '
            . 'PlanPaymentVerificationInventoryTest as provider-verified.'],

        'BankTransferController.php::planPayWithbank' => [self::AUTHORISED_ACTOR, null,
            'Bank transfer. PlanPaymentVerificationInventoryTest::test_bank_transfer_activation_is_'
            . 'gated_by_platform_operator_authorization owns this door.'],

        'BenefitPaymentController.php::initiatePayment' => [self::INITIATOR, null,
            'The checkout opener for the Tap/Benefit rail.'],
        'BenefitPaymentController.php::call_back' => [self::REPLAY_GUARDED, 'refusePlanActivationReplay',
            'Closed by PlanActivationReplayGuardTest; `$request->tap_id` is in hand before the '
            . 'outbound charges lookup.'],

        'BraintreeController.php::planGetBraintreeStatus' => [self::ONE_SHOT_CHARGE, null,
            '`$gateway->transaction()->sale(...)` — the sale is created on this request from a '
            . 'posted nonce. A Braintree payment nonce is itself single-use.'],

        'CashfreeController.php::cashfreePayment' => [self::INITIATOR, null, 'The checkout opener.'],
        'CashfreeController.php::cashfreePaymentSuccess' => [self::REPLAY_GUARDED, 'refusePlanActivationReplay',
            'Closed by PlanActivationReplayGuardTest; `$request->order_id` is in hand before the '
            . 'outbound order-status lookup.'],

        'CinetPayController.php::return_url' => [self::REPLAY_GUARDED, 'refusePlanActivationReplay',
            'GUARDED 2026-12-02 AND THIS ROW WENT RED NAMING IT, which is the guarded/unguarded '
            . 'cross-assertion doing its job. route plan.cinetpay.return. '
            . '`$request->transaction_id` goes to CinetPay, the gate is '
            . '`$response_body[\'code\'] == \'00\'`, and `$request->plan_id` names the plan. The '
            . 'in-handler comment licensed it as safe on the ground that "a forged return cannot '
            . 'activate a plan" — which answered FORGERY and was silent on REPLAY; that comment is '
            . 'corrected in place. **WHAT CLOSED IT WAS NOT ONE CHANGE BUT TWO:** the guard runs '
            . 'above the outbound `getPaymentStatus()` curl, AND `$order->txn_id` -- which was '
            . '`time()` overwritten by `\'\'` three lines later -- now records the very transaction '
            . 'id the guard keys on. Without the second the guard is decorative, which is measured '
            . 'on Tap. order_id is STILL a minted `uniqid()`: that did not change and is not what '
            . 'closed this rail -- the four ex-family rails keep their order_id entries in test_every_replayable_rail_writes_an_order_id_the_unique_key_cannot_refuse for exactly that reason. (That sentence cited `EX_FAMILY_MINTED_ORDER_IDS`, a constant this file does not have: the plan changed mid-edit and the prose did not. A method name that was never right is a line number that never pointed anywhere, dressed as a fact -- CitedMethodsExistTest exists for that class and could not see this one, because a bare identifier is not the `Class::method()` shape it matches.) Driven by '
            . 'PlanActivationRailguardTest. STILL OPEN and not claimed here: the transaction is '
            . 'bound to neither the plan nor the amount, so substitution on a FIRST return '
            . 'survives -- F228/J5.'],

        'CoingateController.php::coingatePaymentPrepare' => [self::INITIATOR, null,
            'The checkout opener; its write is the free-plan shortcut that '
            . 'PlanPaymentFailClosedTest drives directly.'],
        'CoingateController.php::coingatePlanGetPayment' => [self::FAIL_CLOSED, 'assertPlanActivationEnabled',
            'config/payments.php `coingate`.'],

        'CyberSourceController.php::planPayWithCyberSourceData' => [self::ONE_SHOT_CHARGE, null,
            'Posts to the CyberSource payments API from this request and requires "AUTHORIZED"; the '
            . 'authorisation is created here.'],

        'DPOPayController.php::planGetDPOPayStatus' => [self::FAIL_CLOSED, 'assertPlanActivationEnabled',
            'config/payments.php `dpopay`.'],

        'ESewaPaymentController.php::success' => [self::FAIL_CLOSED, 'assertPlanActivationEnabled',
            'config/payments.php `esewa`. It was ONE_SHOT_CHARGE until 2026-12-22, because it refuses a '
            . 'wrong amount; but no payment was ever asked about, and the right amount is on the plan page.'],

        'EasebuzzController.php::notify_url' => [self::FAIL_CLOSED, 'assertPlanActivationEnabled',
            'config/payments.php `easebuzz`, the PLAN path only.'],

        'FedPayPaymentController.php::planGetFedPayStatus' => [self::FAIL_CLOSED, 'assertPlanActivationEnabled',
            'config/payments.php `fedpay`.'],

        'FlutterwaveController.php::addpayment' => [self::INITIATOR, null, 'The checkout opener.'],
        'FlutterwaveController.php::getPaymentStatus' => [self::DEFERRED_REFUSED, 'refuseDeferredGatewayPaidActivation',
            'route plan.flaterwave, GET `/plan-flaterwave-payment/{txref}/{plan_id}`. REFUTED as a '
            . 'family member by an independent review, and this census had it WRONG while green. '
            . 'The reference and the plan are both URL segments, so the replay would be a browser '
            . 'back button — but `refuseDeferredGatewayPaidActivation(\'Flutterwave\', ...)` runs '
            . 'ABOVE `if ($plan)` and above the verify POST, and Flutterwave is in the hard-coded '
            . '`DEFERRED_GATEWAYS`, so any price above zero is refused with "This payment method is '
            . 'not available for paid plans." The price cannot be driven to zero either: this class '
            . 'uses only `RefusesDeferredGateway`, so the trait\'s '
            . '`method_exists($this, \'serverOwnedPlanPrice\')` is false and the price is the '
            . 'plan\'s own. Its gate being `$response[\'status\'] == \'success\'` on the verify '
            . 'CALL\'s envelope is why `D-33` deferred it in the first place.'],

        'IyziPayController.php::iyzipayCallback' => [self::FAIL_CLOSED, 'assertPlanActivationEnabled',
            'config/payments.php `iyzipay`.'],

        'KhaltiPaymnetController.php::planPayWithKhalti' => [self::INITIATOR, null,
            'The checkout opener. It writes an order only for a plan that costs nothing.'],
        'KhaltiPaymnetController.php::planGetKhaltiStatus' => [self::REPLAY_GUARDED, 'refusePlanActivationReplay',
            'GUARDED 2026-12-02, AND IT IS THE ONE OF THE THREE WHOSE DEFECT WAS NEVER ESTABLISHED '
            . '-- `CAVEAT-440-KHALTI`, kept verbatim below because the guard does not settle it. '
            . 'The rail is closed on its STRUCTURE (a reference in hand, an unrecorded reference, '
            . 'assignPlan() on the far side) rather than on a measured replay, so this is defence '
            . 'in depth and must not be reported as closing a confirmed live defect. The guard runs '
            . 'above `verifyPayment()` and `$order->txn_id` -- `time()` overwritten by `\'\'` -- now '
            . 'records the token the guard keys on. It is also the ONLY one of the three whose '
            . 'provider can be doubled (`app(Khalti::class)`), so PlanActivationRailguardTest '
            . 'drives a REAL purchase followed by a replay on this rail and reads the recorded '
            . 'reference out of the table. THE ORIGINAL ENTRY, unchanged: '
            . '`verifyPayment($secret, $token, $expectedPaisa)` is a '
            . 'CONFIRMATION call on a token taken from the posted payload — `CAVEAT-440-KHALTI`: '
            . '`App\\Khalti\\Khalti::verifyPayment()` posts to `payment/verify/`, a CONFIRM '
            . 'endpoint, and the same class carries the real status read (`transactionStatus()`, '
            . '`payment/status/`) which this handler does NOT use. A confirm endpoint refusing an '
            . 'already-consumed token is exactly what refuted Powertranz and Paynow, so this '
            . 'member\'s REPLAY limb is **unestablished — provider contract unread**, not '
            . 'confirmed. It stays in this bucket on its STRUCTURE (no control, minted order_id); '
            . 'the blanket "provider status lookup" is an assumption here and nothing in this '
            . 'container can read Khalti\'s contract to settle it. order_id is MINTED (`uniqid()`), '
            . 'so the unique key cannot refuse the second row. The STOREFRONT Khalti path is a '
            . 'separate writer and is guarded by GuardsGatewayReturn; this plan twin is not. '
            . '(That last clause is the one sentence the 2026-12-02 change makes false: the plan '
            . 'twin now takes GuardsPlanActivation, and the storefront handlers in the same class '
            . 'are untouched and keep claimGatewayReturn() as their control.)'],

        'MercadoPaymentController.php::planPayWithMercado' => [self::INITIATOR, null, 'The checkout opener.'],
        'MercadoPaymentController.php::getPaymentStatus' => [self::FAIL_CLOSED, 'assertPlanActivationEnabled',
            'config/payments.php `mercado`.'],

        'MidtransController.php::paywithMidtrans' => [self::INITIATOR, null,
            'The checkout opener; two write sites, both shortcuts.'],

        'MolliePaymentController.php::planPayWithMollie' => [self::INITIATOR, null, 'The checkout opener.'],
        'MolliePaymentController.php::getPaymentStatus' => [self::REPLAY_GUARDED, 'refusePlanActivationReplay',
            'Closed by PlanActivationReplayGuardTest, which also found that this rail\'s own '
            . '`session()->forget(\'mollie_payment_id\')` is UNREACHABLE — every branch above it '
            . 'returns. That is why a session-keyed rail is not credited as single-use unless the '
            . 'clear is asserted; see MyFatoorah below.'],

        'MyFatoorahController.php::paymentCallback' => [self::UNBOUND_REFERENCE, null,
            'RE-OPENED: this census refuted it and the refutation described the wrong property. The '
            . 'plan branch requires `$MyFatoorahSession[\'plan_id\']` and the method forgets that '
            . 'key on its first statement, so a one-step replay reaches the "Oops something went '
            . 'wrong." arm — that holds. But `paymentId` is `request(\'paymentId\')` while the '
            . 'plan and price come from the SESSION, and nothing compares the provider\'s reference '
            . 'with `$MyFatoorahSession[\'order_id\']`. A session is minted by creating a free '
            . 'invoice, so one cheap payment re-presented against a fresh dear-plan session buys '
            . 'the dear plan, repeatably. It also records `txn_id = time()`, so a replay leaves '
            . 'nothing in plan_orders to find. One method serves BOTH myfatoorah.call_back (plan) '
            . 'and store.myfatoorah.call_back.'],

        'NMIPayController.php::planPayWithNMI' => [self::ONE_SHOT_CHARGE, null,
            'The outbound sale is created on this request; `$parsedResponse[\'response\'] == 1` is '
            . 'its result.'],

        'NepalstePaymnetController.php::planGetNepalsteStatus' => [self::FAIL_CLOSED, 'assertPlanActivationEnabled',
            'config/payments.php `nepalste`.'],

        'OzowController.php::planGetOzowStatus' => [self::REPLAY_GUARDED, 'existingPlanOrderForProviderTxn',
            'Fail-closed on the map AND replay-keyed on `$request->TransactionId`. '
            . 'PlanPaymentFailClosedTest::test_ozow_retrying_the_same_transaction_succeeds_without_'
            . 'a_second_purchase drives it; the stronger of the two buckets is declared.'],

        'PaddlePaymentController.php::planGetPaddleStatus' => [self::FAIL_CLOSED, 'assertPlanActivationEnabled',
            'config/payments.php `paddle`.'],

        'PaiementProPaymentController.php::planGetPaiementproStatus' => [self::FAIL_CLOSED, 'assertPlanActivationEnabled',
            'config/payments.php `paiementpro`.'],

        'PayFastController.php::success' => [self::FAIL_CLOSED, 'assertPlanActivationEnabled',
            'config/payments.php `payfast`.'],

        'PayHerePaymnetController.php::planGetPayHereStatus' => [self::FAIL_CLOSED, 'assertPlanActivationEnabled',
            'config/payments.php `payhere` — RETIRED by owner decision, not merely disabled.'],

        'PayUPaymentController.php::planGetPayUStatus' => [self::FAIL_CLOSED, 'assertPlanActivationEnabled',
            'config/payments.php `payu`. The PayU STOREFRONT twin is the writer P01-D2 guarded on '
            . '2026-12-01; this is the plan one and its control is the map.'],

        'PaymentWallPaymentController.php::planPayWithPaymentWall' => [self::FAIL_CLOSED, 'assertPlanActivationEnabled',
            'config/payments.php `paymentwall`.'],

        'PaynowController.php::planGetPaynowStatus' => [self::SINGLE_USE_SESSION, null,
            'route plan.get.Paynow.status. REFUTED as a family member, on two independent grounds, '
            . 'and the first reading of this census had it wrong. (1) `paynowgetstatus()` polls '
            . '`Session::get(\'pollUrl\')` and `Session::forget(\'pollUrl\')`s it on the NEXT '
            . 'statement, so the poll target is single-use per session — the Paynow equivalent of '
            . 'MyFatoorah\'s cleared key, and the opposite of Mollie\'s, whose clear existed and '
            . 'was unreachable. (2) It writes `order_id = $request->order_id`, which is also the '
            . 'value sent to the provider, so a pure replay collides on the unique key AND an '
            . 'evasion that varies it changes what Paynow is asked about.'],

        'PaypalPaymentController.php::planGetPaymentStatus' => [self::ONE_SHOT_CHARGE, null,
            '`capturePaymentOrder()` captures the PayPal order on this request. A second capture of '
            . 'one order is PayPal\'s own duplicate refusal, not a silent second activation.'],

        'PaystackPaymentController.php::planPayWithPaystack' => [self::INITIATOR, null, 'The checkout opener.'],
        'PaystackPaymentController.php::getPaymentStatus' => [self::REPLAY_GUARDED, 'paystackReplayAnswer',
            'D-12/F87, re-pointed under `GAP-442`. THE CONTROL IS REACHED THROUGH A PRIVATE SEAM, '
            . 'which is why this table names the symbol each rail calls: a census keyed on the four '
            . 'trait method names reads this rail as unguarded, measured. AND THE SEAM CHANGED WHAT '
            . 'IT DELEGATES: it was `paystackExistingPlanOrder()`, a LOOKUP, with the decision '
            . 'written out inline in the handler -- an unconditional `assignPlan()` on same '
            . 'buyer + same plan, i.e. the free unbounded renewal `GAP-1180` removed from the four '
            . 'sibling rails and did not remove from this one. It is now '
            . '`refusePlanActivationReplay()`. A census cell that reads REPLAY_GUARDED either way '
            . 'is the reason this row says which: `declaring one guarded is only evidence if it '
            . 'really does` has to mean the control, not a lookup beside it.'],

        'PaytabsController.php::PaytabsPaymentPrepare' => [self::INITIATOR, null,
            'The checkout opener; PlanPaymentFailClosedTest drives its zero-price arm.'],
        'PaytabsController.php::planGetPaymentStatus' => [self::FAIL_CLOSED, 'assertPlanActivationEnabled',
            'config/payments.php `paytabs`.'],

        'PaytmPaymentController.php::planPayWithPaytm' => [self::INITIATOR, null, 'The checkout opener.'],
        'PaytmPaymentController.php::getPaymentStatus' => [self::REPLAY_GUARDED, 'refusePlanActivationReplay',
            'F241. PlanActivationReplayGuardTest::test_paytm_refuses_a_transaction_id_that_already_'
            . 'activated_a_plan drives it.'],

        'PaytrController.php::PlanpayWithPaytr' => [self::INITIATOR, null,
            'The checkout opener. PlanPaymentVerificationInventoryTest records why it LOOKS '
            . 'verified and is not: it assigns `$request[\'payment_status\']` from its own curl '
            . 'result, in a different Request and a different HTTP lifecycle to the callback\'s.'],
        'PaytrController.php::paytrsuccessCallback' => [self::FAIL_CLOSED, 'assertPlanActivationEnabled',
            'config/payments.php `paytr`.'],

        'PhonePePaymentController.php::planGetPhonePeStatus' => [self::FAIL_CLOSED, 'assertPlanActivationEnabled',
            'config/payments.php `phonepe`.'],

        'PlanRequestController.php::acceptRequest' => [self::AUTHORISED_ACTOR, null,
            'The operator accepting a merchant\'s plan request from the panel.'],

        'PowertranzPaymentController.php::planGetPowertranzStatus' => [self::ENGINE_REFUSED, null,
            'route plan.get.Powertranz.status. REFUTED as a family member BY DRIVING IT, which is '
            . 'why this bucket exists: it writes `order_id = $response_data[\'OrderIdentifier\']` '
            . '— the PROVIDER\'s identifier, constant for one payment — so the second insert '
            . 'violates the unique key on plan_orders.order_id and the handler\'s catch turns it '
            . 'into a redirect. MEASURED by PlanReturnReplayFamilyTest: same identifier twice -> 1 '
            . 'row; two different identifiers -> 2 rows. It is the ONE rail of the seven whose '
            . 'provider call goes through Laravel\'s own Http client, so it is the one that could '
            . 'be driven rather than read — and driving it is what corrected the census. It has no '
            . 'GuardsPlanActivation control and records `txn_id = time()` then OVERWRITES it with '
            . 'the empty string, so if the order_id ever became a minted value there would be '
            . 'nothing left to key on; that is the hazard the engine-refused premise case pins.'],

        'RazorpayPaymentController.php::planPayWithRazorpay' => [self::INITIATOR, null, 'The checkout opener.'],
        'RazorpayPaymentController.php::getPaymentStatus' => [self::FAIL_CLOSED, 'assertPlanActivationEnabled',
            'config/payments.php `razorpay`.'],

        'SSLCommerzPaymentController.php::planPayWithSSLCommerz' => [self::INITIATOR, null,
            'The checkout opener. The SSLCommerz RETURN is planGetSSLCommerzStatus, which is '
            . 'fail-closed on the map and writes no plan order of its own.'],

        'SenangPayController.php::paymentCallback' => [self::REPLAY_GUARDED, 'existingPlanOrderForProviderTxn',
            'Fail-closed AND replay-keyed on `$request->transaction_id`; '
            . 'PlanPaymentFailClosedTest::test_senangpay_replaying_the_same_transaction_leaves_one_'
            . 'order drives it. The `slug` branch of this same method is the STOREFRONT path and '
            . 'does not consult the map at all.'],

        'SkrillPaymentController.php::planPayWithSkrill' => [self::INITIATOR, null, 'The checkout opener.'],
        'SkrillPaymentController.php::getPaymentStatus' => [self::FAIL_CLOSED, 'assertPlanActivationEnabled',
            'config/payments.php `skrill`.'],

        'SofortController.php::success' => [self::FAIL_CLOSED, 'assertPlanActivationEnabled',
            'config/payments.php `sofort`; for the same reason as eSewa.'],

        'SspayController.php::SspayPlanGetPayment' => [self::FAIL_CLOSED, 'assertPlanActivationEnabled',
            'config/payments.php `sspay`; three write sites in one method.'],

        'StoreController.php::activePlan' => [self::AUTHORISED_ACTOR, null,
            'A plan assigned from the panel, not a provider arrival.'],

        'StripePaymentController.php::addpayment' => [self::ONE_SHOT_CHARGE, null,
            '`Stripe\Charge::create` runs here against a posted token. A Stripe card token is '
            . 'single-use, and a replay would be a NEW charge rather than a second activation off '
            . 'one payment.'],

        'TapPaymnetController.php::planGetTapStatus' => [self::REPLAY_GUARDED, 'refusePlanActivationReplay',
            'MOVED OUT OF REPLAYABLE-UNGUARDED 2026-12-01, BY THIS CENSUS ASKING FOR IT. `GAP-440` '
            . 'closed the free-activation arm first (the verification sat inside '
            . '`isset($request->tap_id)`, so deleting one query parameter skipped it); the replay '
            . 'half was then closed the same day and this row was red until it moved, which is '
            . 'the guarded/unguarded cross-assertion doing its job. The entry that stood here '
            . 'said "The fix waits on owner question `B1`, not on effort" -- and TWO independent '
            . 'reviews refuted that by reading the trait: `refusePlanActivationReplay()`\'s '
            . 'refusal arms never call `assignPlan()`, and its same-buyer arm calls it only '
            . '`if (! $alreadyHoldsIt)` -- and the clause that followed, "so no arm can reset '
            . 'or extend an expiry", was FALSE about a live free renewal (`GAP-1180`, fixed '
            . '2026-12-02: a lapsed buyer is downgraded off the plan, so that gate opened). `B1` was '
            . 'never implicated. The real blocker was `$order->txn_id = time()` being overwritten '
            . 'by `$order->txn_id = \'\'`, so no reference was recorded for a guard to key on. '
            . 'Closed by PlanActivationReplayGuardTest; `$request->tap_id` is in hand before the '
            . 'outbound charges lookup. STILL OPEN and NOT claimed here: the charge is bound to '
            . 'neither the plan nor the amount, so substitution survives -- `GAP-440` and `J23`.'],

        'ToyyibpayController.php::toyyibpayPlanGetPayment' => [self::FAIL_CLOSED, 'assertPlanActivationEnabled',
            'config/payments.php `toyyibpay`; three write sites in one method.'],

        'XenditPaymentController.php::planGetXenditStatus' => [self::REPLAY_GUARDED, 'refusePlanActivationReplay',
            'GUARDED 2026-12-02, AND ITS EXPOSURE WAS THE LONGEST-LIVED OF THE THREE: the session '
            . 'invoice is never cleared, so one paid invoice stayed spendable for the whole life of '
            . 'the session. The guard runs above BOTH `Xendit::setApiKey()` and '
            . '`Invoice::retrieve()` -- so a replay is refused even on an installation whose key '
            . 'has since been rotated -- and `$order->txn_id`, which was the empty string, now '
            . 'records the invoice id the guard keys on. The reference is read null-safely '
            . '(`is_array($session) ? ($session[\'id\'] ?? null) : null`) so that a request with no '
            . 'session invoice reaches `Invoice::retrieve($session[\'id\'])` and fails exactly as '
            . 'it always did, rather than failing one statement earlier. `order_id` is deliberately '
            . 'left as `$request->orderId`: its provenance is a different axis and changing it '
            . 'would move this rail between buckets for the wrong reason. THE ORIGINAL ENTRY, '
            . 'unchanged: `Invoice::retrieve(Session()->get(\'invoice\')[\'id\'])` and '
            . '`status == \'PAID\'`. SESSION-SCOPED rather than URL-replayable, and still a family '
            . 'member: the key is put at XenditPaymentController::planPayWithXendit and there is NO '
            . '`forget()` anywhere in the file, so one paid invoice stays spendable for the life of '
            . 'the session. That is the identical finding PlanActivationReplayGuardTest recorded '
            . 'against Mollie, whose clear existed and was unreachable. AND THE UNIQUE KEY CANNOT '
            . 'HELP HERE EITHER, FOR A THIRD REASON WORTH NAMING: order_id is `$request->orderId`, '
            . 'CALLER-SUPPLIED and NOT the value verified, so a replay simply varies it while the '
            . 'session invoice still reads PAID. The handler also computes `$orderID = time()` and '
            . 'never uses it, which is how that looks from the outside like a minted id.'],

        'YookassaController.php::paywithyookassa' => [self::FAIL_CLOSED, 'assertPlanActivationEnabled',
            'config/payments.php `yookassa` — RETIRED, and the INITIATOR is gated too so no '
            . 'checkout can be opened at all.'],
        'YookassaController.php::planGetYooKassaStatus' => [self::FAIL_CLOSED, 'assertPlanActivationEnabled',
            'config/payments.php `yookassa` — RETIRED.'],
    ];

    /** The four controls a rail may declare, for the "declares none" direction. */
    private const CONTROLS = [
        'assertPlanActivationEnabled',
        'refusePlanActivationReplay',
        'existingPlanOrderForProviderTxn',
        'existingPlanOrderForProviderReference',
        // Paystack's private seam; `paystackExistingPlanOrder` until `GAP-442` converted it from a
        // lookup wrapper into a delegation to `refusePlanActivationReplay()`.
        'paystackReplayAnswer',
        // `RefusesDeferredGateway`'s, omitted from the first version of this list — which is the
        // whole reason Flutterwave sat in the replayable family while this file was green.
        'refuseDeferredGatewayPaidActivation',
        'refuseDeferredGatewayCheckout',
    ];

    /** @return array<string,array{file:string,method:string}> site key => site */
    private function measured(): array
    {
        $methods = [];

        foreach (OrderWriteCensus::planOrderSites() as $site) {
            $methods[$site['file'] . '::' . $site['method']] = $site;
        }

        return $methods;
    }

    #[Test]
    public function test_every_plan_order_write_method_is_classified(): void
    {
        $undeclared = array_values(array_diff(array_keys($this->measured()), array_keys(self::RAILS)));

        $this->assertSame(
            [],
            $undeclared,
            'A method writes a plan order and this census does not classify it. A new plan rail '
            . 'must be read and declared — including whether a replayed provider return can '
            . 'activate a second subscription — not added silently. P01-D2 depends on this '
            . 'population being enumerated.'
        );
    }

    #[Test]
    public function test_no_classified_rail_has_disappeared(): void
    {
        $gone = array_values(array_diff(array_keys(self::RAILS), array_keys($this->measured())));

        $this->assertSame(
            [],
            $gone,
            'A rail declared here no longer writes a plan order under that name. If it was renamed '
            . 'or removed, re-read it and move its entry; do not delete the entry alone, because '
            . 'the reason it carried is the only record of why that rail was safe or unsafe.'
        );
    }

    /**
     * THE FINDING, PINNED BY NAME. `GAP-440` (widening `GAP-326`).
     *
     * This is deliberately an exact set rather than a count. When a rail is guarded, this case
     * fails and names it, and the fix is to move its entry and amend `GAP-440` — not to edit the
     * expected list until it is green.
     */
    #[Test]
    public function test_the_unguarded_replayable_family_is_now_empty(): void
    {
        /*
         * FOUR -> THREE ON 2026-12-01, THREE -> ZERO ON 2026-12-02, AND THIS CASE IS WHY BOTH
         * TIMES. Tap was guarded on the first date and CinetPay, Khalti and Xendit on the second;
         * each time this assertion went red naming the rail, which is the behaviour its own
         * docblock asks for -- move the entry, amend `GAP-440`, do not edit the list until it is
         * green.
         *
         * **AN EMPTY EXPECTATION IS NOT THE SAME KIND OF ASSERTION AS A POPULATED ONE, SO IT IS
         * SAID HERE RATHER THAN LEFT FOR A READER TO DISCOVER.** `assertSame([], $derived)` is a
         * real assertion in ONE direction -- a rail JOINING the family reddens it. What had to be
         * reshaped are the DEPENDENT cases below, each of which derived its own expectation from
         * this bucket and compared it against another derived array: two empty arrays satisfy such
         * a comparison and state nothing, which is the vacuity CLAUDE.md names. Each of them now
         * asserts the emptiness explicitly AND asserts its property on the rails that LEFT, so
         * nothing in this file stopped measuring when the bucket emptied.
         *
         * **AND THE NAME OF THIS CASE CHANGED, WHICH IS A CITATION CHANGE.** It was
         * `test_the_unguarded_replayable_family_is_exactly_the_three_rails_gap_440_now_names`, and
         * `GAP-440` cites it by that name; the register is amended in the same change. A method
         * name carrying a figure goes stale exactly the way a line number does.
         */
        $this->assertSame(
            [],
            $this->railsIn(self::REPLAYABLE_UNGUARDED),
            'The unguarded plan-return family has changed. `GAP-326` named ONE member (Tap); this '
            . 'census read SEVEN on its first pass, then FIVE, and `GAP-440` records FOUR: driving '
            . 'Powertranz refuted it, Paynow\'s poll URL is single-use, and Flutterwave refuses a '
            . 'paid activation outright under `D-33` — which this file MISSED while green, because '
            . 'its recogniser was a list of control names that omitted `refuseDeferredGateway*`. '
            . 'MyFatoorah was refuted here too and is RE-OPENED: its session key is single-use but '
            . 'the `paymentId` is not bound to it. If a rail has been guarded, move its entry with the symbol it calls '
            . 'and amend GAP-440. If a rail has JOINED, that is a new live money defect and must '
            . 'be raised, not absorbed — and note that a rail can join WITHOUT ANY CODE BEING '
            . 'REMOVED, simply by changing what it writes to plan_orders.order_id.'
        );
    }

    /**
     * WHY EACH FAMILY MEMBER WAS REPLAYABLE, STATED AS A PROPERTY RATHER THAN AS A BUCKET NAME.
     *
     * The unique key on `plan_orders.order_id` refuses a second row for a payment-constant value.
     * Every rail that was in the family writes a value the engine cannot object to — `uniqid()`,
     * `time()`, or a caller-supplied field that is not the one verified — which is the mechanical
     * reason the family was a family.
     *
     * **THE BUCKET EMPTIED ON 2026-12-02 AND THIS CASE DID NOT GO WITH IT, DELIBERATELY.** Its
     * original form compared `array_keys($free)` against `railsIn(REPLAYABLE_UNGUARDED)`, so with
     * the bucket empty and `$free` emptied to match it would have been two empty arrays agreeing —
     * a case that passes while stating nothing, which CLAUDE.md names as a REDUCTION in what the
     * document says rather than a tidy-up. So the four rails that LEFT keep their entries here,
     * because the property is still TRUE of all four and is the standing reason each one needs the
     * guard: nothing in the engine helps them. Remove a guard call and the engine is still no
     * defence, and this case is the record of that.
     *
     * `$request->orderId` (Xendit) counts as MINTED-OR-FREE for this purpose, with the reason in
     * its entry: it is caller-supplied and is NOT the value the verification reads, so the caller
     * chooses it freely while the provider still reports PAID.
     */
    #[Test]
    public function test_every_replayable_rail_writes_an_order_id_the_unique_key_cannot_refuse(): void
    {
        $free = [
            // Tap left the family on 2026-12-01, and CinetPay, Khalti and Xendit on 2026-12-02.
            // Each one's `order_id` is STILL a value the unique key cannot refuse -- that did not
            // change and is not what closed any of them; what closed them is
            // `refusePlanActivationReplay()` plus recording in `txn_id` the reference it keys on.
            'CinetPayController.php::return_url' => '$order->order_id = $orderID',
            'KhaltiPaymnetController.php::planGetKhaltiStatus' => '$order->order_id = $orderID',
            'TapPaymnetController.php::planGetTapStatus' => '$order->order_id = $orderID',
            'XenditPaymentController.php::planGetXenditStatus' => '$order->order_id       = $request->orderId',
        ];

        $this->assertSame(
            [],
            $this->railsIn(self::REPLAYABLE_UNGUARDED),
            'premise: a rail has JOINED the replayable family. Its order_id provenance must be '
            . 'read and declared here, or this case no longer covers the population it claims to.'
        );

        foreach ($free as $key => $spelling) {
            [$file, $method] = explode('::', $key, 2);

            $this->assertSame(
                self::REPLAY_GUARDED,
                self::RAILS[$key][0] ?? null,
                $key . ' is listed here as a rail that LEFT the family, so it must be declared '
                . 'REPLAY_GUARDED. If it has moved to another bucket, read it again: this list is '
                . 'the record of which rails the engine cannot protect.'
            );

            $this->assertTrue(
                OrderWriteCensus::methodCalls($file, $method, $spelling),
                $key . ' no longer writes its order_id as `' . $spelling . '`. Re-read it: if the '
                . 'value is now constant for one payment then the unique key on '
                . 'plan_orders.order_id would refuse a replay by itself, which changes what this '
                . 'rail\'s guard is carrying.'
            );
        }
    }

    /**
     * AND THE OTHER HALF OF THE SAME PROPERTY — THE ONE THAT IS A STANDING HAZARD.
     *
     * Powertranz is outside the family only because it stores the provider's own identifier. Five
     * siblings mint their own, so "make Powertranz consistent with the others" is a change a
     * reasonable person would make, and it would turn a refuted rail into a live money defect with
     * nothing to announce it. This case is that announcement.
     */
    #[Test]
    public function test_every_engine_refused_rail_still_writes_a_payment_constant_order_id(): void
    {
        $constant = [
            'PowertranzPaymentController.php::planGetPowertranzStatus'
                => "\$order->order_id = \$response_data['OrderIdentifier']",
        ];

        $this->assertSame(
            $this->railsIn(self::ENGINE_REFUSED),
            array_keys($constant),
            'premise: this case must cover exactly the ENGINE_REFUSED bucket.'
        );

        foreach ($constant as $key => $spelling) {
            [$file, $method] = explode('::', $key, 2);

            $this->assertTrue(
                OrderWriteCensus::methodCalls($file, $method, $spelling),
                $key . ' no longer writes the PROVIDER\'s identifier into the unique order_id '
                . 'column, which is the only thing keeping it out of GAP-440\'s family. If this '
                . 'was a deliberate change, the rail now needs one of GuardsPlanActivation\'s '
                . 'replay controls before it ships — and note it records `txn_id = \'\'`, so a '
                . 'txn-keyed guard would have nothing to find until the reference is recorded too.'
            );
        }
    }

    /**
     * THE ENGINE CONTROL'S OWN PREMISE. Without the unique key, ENGINE_REFUSED means nothing.
     *
     * Read from the migration rather than from the live schema deliberately: this runs on SQLite
     * (`phpunit.xml`), and CLAUDE.md's rule is that the migrations are not the schema. The
     * behaviour is driven on SQLite by `PlanReturnReplayFamilyTest` and confirmed on a real
     * MariaDB by `tests/Support/Security/bin/verify-plan-return-replay-key-on-mysql.php`, so the
     * three readings are independent and this one is only the declaration.
     */
    #[Test]
    public function test_the_unique_key_the_engine_refused_bucket_rests_on_is_declared(): void
    {
        $migration = file_get_contents(
            base_path('database/migrations/2023_12_11_102124_create_plan_orders_table.php')
        );

        $this->assertStringContainsString(
            "\$table->string('order_id', 100)->unique()",
            (string) $migration,
            'plan_orders.order_id is no longer declared unique, so the ENGINE_REFUSED bucket has '
            . 'no control behind it and every rail in it must be re-read as part of GAP-440\'s '
            . 'family.'
        );
    }

    #[Test]
    public function test_every_guarded_rail_really_calls_the_control_it_declares(): void
    {
        $missing = [];

        foreach (self::RAILS as $key => [$bucket, $control, $why]) {
            if ($control === null) {
                continue;
            }

            [$file, $method] = explode('::', $key, 2);

            if (! OrderWriteCensus::methodCalls($file, $method, '$this->' . $control)) {
                $missing[] = $key . ' declares ' . $control;
            }
        }

        $this->assertSame(
            [],
            $missing,
            'A rail is declared as calling a control that its method does not call. Measured '
            . 'per-method with comments stripped, because a file-wide search credits an inert '
            . '`use` statement — which is exactly how the previous order census counted '
            . 'PayUPaymentController among the guarded.'
        );
    }

    /**
     * AND THE OTHER DIRECTION, WHICH IS THE ONE THAT MAKES THE FINDING EVIDENCE.
     *
     * A rail in the unguarded bucket must call NONE of the controls. Without this the bucket is a
     * label somebody typed, and a rail that acquired a guard would sit in it unnoticed — the same
     * stale-prose failure this project has recorded eight times.
     *
     * **IT IS DORMANT AS OF 2026-12-02, AND IT IS KEPT BECAUSE IT IS THE CASE THAT CLOSED THE LAST
     * THREE RAILS.** The loops below run over an empty bucket, so they assert nothing today. That
     * is not a reason to delete them: when CinetPay, Khalti and Xendit were guarded, THIS case went
     * red naming all three before any of the family assertions did, which is exactly the behaviour
     * the bucket's own docblock asks for. An explicit emptiness premise is asserted first so a
     * reader is not left to infer whether the loops ran.
     */
    #[Test]
    public function test_every_unguarded_rail_calls_none_of_the_controls(): void
    {
        $this->assertSame(
            [],
            $this->railsIn(self::REPLAYABLE_UNGUARDED),
            'premise: the loops below iterate the REPLAYABLE_UNGUARDED bucket, which is empty as '
            . 'of 2026-12-02. If a rail has joined, this case is live again and its message below '
            . 'applies.'
        );

        $found = [];

        foreach ($this->railsIn(self::REPLAYABLE_UNGUARDED) as $key) {
            [$file, $method] = explode('::', $key, 2);

            foreach (self::CONTROLS as $control) {
                if (OrderWriteCensus::methodCalls($file, $method, '$this->' . $control)) {
                    $found[] = $key . ' calls ' . $control;
                }
            }
        }

        $this->assertSame(
            [],
            $found,
            'A rail declared REPLAYABLE-UNGUARDED calls one of GuardsPlanActivation\'s controls. '
            . 'Either it has been guarded — move it and amend GAP-440 — or the declaration was '
            . 'wrong.'
        );

        /*
         * AND THE SAME QUESTION AT FILE LEVEL, BECAUSE A PER-METHOD READ HAS A KNOWN BLIND SPOT AND
         * THIS REPOSITORY HAS ALREADY WALKED INTO IT ONCE.
         *
         * `PaystackPaymentController::getPaymentStatus` reaches its control through a private
         * seam (`paystackReplayAnswer()`), so the per-method loop above reads it as
         * unguarded — measured, and it is why the declaration table names the symbol each rail
         * calls. The same wrapper placed in one of these five files would leave the loop above
         * green while the rail had in fact been guarded, and the family assertion would go on
         * claiming a closed defect is open. That is the recognition axis of the safe-set rule:
         * inverting WHAT COUNTS AS SAFE is not enough if the thing is still RECOGNISED one way.
         *
         * **THAT MEASUREMENT IS NOW HISTORICAL AND SAYING SO MATTERS.** It used to read "all five
         * files contain none of the four control names anywhere", which was the premise that made
         * a whole-file read available and strictly stronger. It is FALSE of CinetPay, Khalti and
         * Xendit since 2026-12-02 — all three now carry the guard — so the whole-file form would
         * refuse those three files outright if they were ever declared unguarded again. That is
         * the correct direction (a file holding the guard cannot be declared unguarded without
         * somebody reading it), and it is written down rather than left as a comment that would
         * read as a measurement of this tree. Comments stripped — these files carry prose about
         * `GuardsPlanActivation` in their own docblocks.
         */
        foreach ($this->railsIn(self::REPLAYABLE_UNGUARDED) as $key) {
            [$file] = explode('::', $key, 2);
            $source = $this->sourceWithoutComments('app/Http/Controllers/' . $file);

            foreach (self::CONTROLS as $control) {
                $this->assertStringNotContainsString(
                    $control,
                    $source,
                    $key . ': ' . $file . ' now mentions ' . $control . ' somewhere, which a '
                    . 'per-method read may not see — a private wrapper over it is how Paystack '
                    . 'reaches its own control. Re-read the rail: if it is guarded now, move its '
                    . 'entry and name the symbol it calls, and amend GAP-440.'
                );
            }
        }
    }

    /**
     * AND THE SESSION-SCOPED FAMILY MEMBER'S PREMISE — THE OTHER HALF OF THE SAME ASYMMETRY.
     * =============================================================================================
     *
     * **ADDED BECAUSE A MUTATION SURVIVED.** The census asserted that MyFatoorah DOES clear its
     * session key (the reason it is out of the family) and asserted nothing about Xendit NOT
     * clearing its invoice key (part of the reason it is in). So giving `planGetXenditStatus` a
     * `Session()->forget('invoice')` left this file green while the rail's declared reason had
     * become false. One direction asserted and the other described is exactly the shape this
     * project records as prose outliving the code.
     *
     * READ OVER THE WHOLE FILE, not the one method, because that is what the entry claims — "there
     * is NO `forget()` anywhere in the file" — and because the key is PUT in a different method
     * (`planPayWithXendit`), so a clear placed beside the put would be just as decisive and a
     * per-method read would miss it. Comments stripped with the project's own helper: a census that
     * reads comments can be satisfied, or broken, by prose about the thing it measures, and this
     * entry's own reason names `forget()` in prose a few lines away.
     *
     * **XENDIT LEFT THE FAMILY ON 2026-12-02 AND THIS CASE STAYS, BECAUSE THE UNCLEARED KEY IS NOW
     * THE REASON THE GUARD IS LOAD-BEARING THERE RATHER THAN THE REASON THE RAIL IS OPEN.** The key
     * is still never cleared, so one paid invoice is still presentable for the whole life of the
     * session; what changed is that `refusePlanActivationReplay()` now refuses the second
     * presentation. The case name keeps the word "family" for citation stability and this paragraph
     * is the correction.
     */
    #[Test]
    public function test_the_session_scoped_family_member_still_never_clears_its_invoice_key(): void
    {
        $source = $this->sourceWithoutComments('app/Http/Controllers/XenditPaymentController.php');

        $this->assertStringContainsString(
            "Session()->put('invoice'",
            $source,
            'premise: the Xendit invoice is no longer kept in the session at all, so the reason '
            . 'this rail is declared session-scoped no longer describes it. Re-read the rail.'
        );

        $this->assertStringNotContainsString(
            "forget('invoice')",
            $source,
            'XenditPaymentController now clears its invoice session key. That is GOOD NEWS and it '
            . 'changes what this rail rests on: a cleared key makes it single-use by construction, '
            . 'like MyFatoorah and Paynow, SO THE REPLAY GUARD WOULD NO LONGER BE THE ONLY THING '
            . 'standing between one paid invoice and a second activation. Record it on the rail\'s '
            . 'entry and amend GAP-440 — but do NOT remove the guard on the strength of it, and '
            . 'check the clear is REACHABLE before crediting it at all: Mollie had one and every '
            . 'branch above it returned, which PlanActivationReplayGuardTest records.'
        );
    }

    /**
     * THE RECOGNISER, INVERTED — SO A REFUSAL MECHANISM THIS FILE HAS NEVER HEARD OF REDDENS.
     * =============================================================================================
     *
     * **THIS CASE EXISTS BECAUSE THE CENSUS ABOVE WAS GREEN WHILE ASSERTING A FALSE MEMBERSHIP.**
     * `CONTROLS` is a list of control NAMES, and Flutterwave's refusal came from a trait whose
     * methods were not on it (`RefusesDeferredGateway`), so `test_every_unguarded_rail_calls_none_
     * of_the_controls()` searched for the wrong words and found nothing — exactly as designed, and
     * exactly wrong. Adding the two missing names fixes today and not tomorrow: the next refusal
     * mechanism will have a third name nobody listed.
     *
     * CLAUDE.md §3 states the rule and this file's own docblock quotes it: a safe-set census has
     * TWO axes — what counts as SAFE, and how the thing is RECOGNISED — and inverting only the
     * first is not enough. The first axis was already inverted here (the family is declared, so an
     * unclassified writer reddens). This inverts the second: instead of asking *does this rail call
     * a control I know about*, it asks *does this rail use any trait I have not declared*. A new
     * refusal arrives as a `use` statement, so the answer is yes by default.
     *
     * The allowed set is per-rail rather than global, so a trait that is harmless on one file
     * cannot be borrowed as cover on another. Read with comments stripped, because these classes
     * discuss `GuardsPlanActivation` in their own docblocks.
     *
     * **DORMANT AS OF 2026-12-02, AND THE DORMANCY IS ASSERTED RATHER THAN IMPLIED.** The last
     * three family files left on that date, so `$declared` is empty and the premise below compares
     * two empty arrays — which states nothing. The emptiness is therefore asserted on its own
     * first, and the SECOND half of this case is new and is live: the four rails that left must
     * still USE `GuardsPlanActivation`, so removing the trait from one of them reddens here as
     * well as at `test_every_guarded_rail_really_calls_the_control_it_declares`. A trait removal
     * and a call removal are different edits and this file now sees both.
     */
    #[Test]
    public function test_no_family_rail_uses_an_undeclared_refusal_trait(): void
    {
        /** @var array<string,string[]> file => the traits that file is known to use */
        $declared = [
            // Tap's entry was removed on 2026-12-01, and CinetPay's, Khalti's and Xendit's on
            // 2026-12-02, each time when the rail was guarded and left this family. The premise
            // assertion below is what required each removal: this map must cover EXACTLY the
            // family's files, so a stale entry is as loud as a missing one.
        ];

        $family = $this->railsIn(self::REPLAYABLE_UNGUARDED);

        $this->assertSame(
            [],
            $family,
            'premise: the trait census below iterates the REPLAYABLE_UNGUARDED bucket, which is '
            . 'empty as of 2026-12-02. A rail that has JOINED must have its traits read and '
            . 'declared in $declared above, which is what this case exists for.'
        );

        /*
         * THE LIVE HALF. The four rails that left the family all rest on `GuardsPlanActivation`,
         * and a `use` statement is a different edit from a call: deleting the trait would make
         * the guard call a fatal rather than a silent no-op, but a REPLACEMENT trait of the same
         * name from somewhere else would not. Asserting the exact import keeps that honest.
         */
        foreach ([
            'CinetPayController.php',
            'KhaltiPaymnetController.php',
            'TapPaymnetController.php',
            'XenditPaymentController.php',
        ] as $guardedFile) {
            $this->assertStringContainsString(
                'Concerns\\GuardsPlanActivation',
                $this->sourceWithoutComments('app/Http/Controllers/' . $guardedFile),
                $guardedFile . ' no longer imports App\\Http\\Controllers\\Concerns\\'
                . 'GuardsPlanActivation. It left GAP-440\'s replayable family by taking that '
                . 'trait\'s replay guard; if the trait is gone the rail is back in the family and '
                . 'GAP-440 must be re-opened, not quietly re-pointed at a same-named trait from '
                . 'somewhere else.'
            );
        }

        $this->assertSame(
            array_keys($declared),
            array_values(array_unique(array_map(
                fn ($key) => explode('::', $key, 2)[0],
                $family
            ))),
            'premise: this case must cover exactly the declared family\'s files, or a new member '
            . 'could arrive with its traits unread — which is the failure this case exists for.'
        );

        foreach ($declared as $file => $allowed) {
            $source = $this->sourceWithoutComments('app/Http/Controllers/' . $file);

            // Trait uses inside the class body: `use X;` / `use \Fully\Qualified\X;`, never the
            // file-header imports, which are `use X;` at top level. Both spellings appear in these
            // files, so the short name is taken from the end of the path either way.
            preg_match_all('/^\s{4}use\s+([^;]+);/m', $source, $matches);

            $used = [];

            foreach ($matches[1] as $list) {
                foreach (explode(',', $list) as $name) {
                    $parts = explode('\\', trim($name));
                    $used[] = end($parts);
                }
            }

            $undeclared = array_values(array_diff(array_unique($used), $allowed));

            $this->assertSame(
                [],
                $undeclared,
                $file . ' uses a trait this census has not read: ' . implode(', ', $undeclared)
                . '. If it refuses or guards anything, this rail may no longer belong in '
                . 'GAP-440\'s family — which is precisely how Flutterwave sat in it while this '
                . 'file was green, because `RefusesDeferredGateway` was not in CONTROLS. Read the '
                . 'trait, declare it here, and if it refuses add its methods to CONTROLS and move '
                . 'the rail to a refused bucket.'
            );

            $this->assertNotEmpty(
                $used,
                $file . ': no class-body trait was found at all, so the regex above has stopped '
                . 'matching and this case is vacuous for every rail.'
            );
        }
    }

    /**
     * MYFATOORAH'S SESSION KEY IS STILL SINGLE-USE — A REAL PROPERTY THAT IS NOT THE CONTROL.
     *
     * **THE FRAMING OF THIS CASE WAS WRONG AND IS CORRECTED RATHER THAN DELETED.** It used to say
     * MyFatoorah is kept OUT of the replayable family *because* it clears its session key. The
     * clearing is real and is why a one-step replay is refused — but the reference the provider is
     * asked about is `request('paymentId')` while the plan and price come from the session, and
     * nothing ties them, so one paid payment can be re-presented against a freshly minted session
     * for a dearer plan. See `UNBOUND_REFERENCE`. The key's lifetime was mistaken for the control.
     *
     * Both halves are asserted here: that the clear is still there (it bounds the defect to a
     * cross-session substitution rather than a bare reload), and that the BINDING is still absent
     * (so adding it is noticed, and MyFatoorah can then be refuted on the property that matters).
     */
    #[Test]
    public function test_the_myfatoorah_key_is_single_use_but_the_reference_is_still_unbound(): void
    {
        $this->assertTrue(
            OrderWriteCensus::methodCalls(
                'MyFatoorahController.php',
                'paymentCallback',
                "session()->forget('MyFatoorahSession')"
            ),
            'MyFatoorahController::paymentCallback no longer forgets its session key, so the reason '
            . 'it is not in the REPLAYABLE-UNGUARDED family no longer holds. Re-read it: its plan '
            . 'branch is gated on $MyFatoorahSession[\'plan_id\'] and nothing else keys the replay.'
        );

        $this->assertTrue(
            OrderWriteCensus::methodCalls(
                'MyFatoorahController.php',
                'paymentCallback',
                "\$MyFatoorahSession['plan_id']"
            ),
            'the plan branch no longer depends on the session value whose single use bounds this '
            . 'rail\'s exposure to a cross-session substitution.'
        );

        /*
         * AND THE BINDING IS STILL ABSENT. This is the half the first version of this case missed:
         * the reference the provider confirms is never checked against the session that prices the
         * order. Asserted as an ABSENCE, which is only safe because the two candidate spellings are
         * enumerated rather than guessed — the session's own key (`order_id`) compared against
         * anything off the provider response (`$data`).
         */
        $body = (string) $this->sourceWithoutComments('app/Http/Controllers/MyFatoorahController.php');

        foreach (["\$MyFatoorahSession['order_id'] ===", "\$MyFatoorahSession['order_id'] =="] as $bound) {
            $this->assertStringNotContainsString(
                $bound,
                $body,
                'MyFatoorahController now compares the session order_id against something. If that '
                . 'is the provider\'s returned reference, the UNBOUND_REFERENCE finding is CLOSED '
                . 'and this rail should be refuted properly — read it, move its entry, and amend '
                . 'GAP-440. If it is a comparison against something else, declare which.'
            );
        }

        $this->assertTrue(
            OrderWriteCensus::methodCalls('MyFatoorahController.php', 'paymentCallback', "request('paymentId')"),
            'the reference is no longer taken from the caller, which would change this finding '
            . 'entirely — re-read the rail.'
        );
    }

    /**
     * EVERY RAIL IN THE FAMILY IS ROUTED, ASSERTED AGAINST THE BOOTED TABLE.
     *
     * `P01-D2`'s PayU half is the precedent for why this is a separate assertion: that writer was
     * guarded while UNREACHABLE, and the two facts were pinned apart so a route appearing would say
     * so. Here the direction is the opposite — every one of these IS reachable, and a reader who
     * assumed otherwise would under-rate the family.
     */
    #[Test]
    public function test_every_rail_in_the_family_is_reachable_on_the_route_table(): void
    {
        $actions = [];

        foreach (Route::getRoutes() as $route) {
            $actions[$route->getActionName()] = true;
        }

        $this->assertSame(
            [],
            $this->railsIn(self::REPLAYABLE_UNGUARDED),
            'premise: the loop below iterates the REPLAYABLE_UNGUARDED bucket, empty as of '
            . '2026-12-02. Asserted explicitly because this case carries an unrelated control '
            . 'assertion at the end, so PHPUnit would NOT report it risky when the loop runs over '
            . 'nothing — the vacuity would be invisible, which is worse than the risky sibling.'
        );

        /*
         * AND THE FOUR RAILS THAT LEFT ARE STILL ROUTED, WHICH IS WHY THEIR GUARDS MATTER. A
         * guarded-but-unreachable handler would be a different (smaller) statement, and `P01-D2`'s
         * PayU half is the precedent for pinning the two facts apart.
         */
        foreach ([
            'App\\Http\\Controllers\\CinetPayController@return_url',
            'App\\Http\\Controllers\\KhaltiPaymnetController@planGetKhaltiStatus',
            'App\\Http\\Controllers\\TapPaymnetController@planGetTapStatus',
            'App\\Http\\Controllers\\XenditPaymentController@planGetXenditStatus',
        ] as $guardedAction) {
            $this->assertArrayHasKey(
                $guardedAction,
                $actions,
                $guardedAction . ' left GAP-440\'s family by being guarded, and it is no longer on '
                . 'the route table. That is good news and must be recorded as such rather than '
                . 'left to read as "the guard is what protects it".'
            );
        }

        foreach ($this->railsIn(self::REPLAYABLE_UNGUARDED) as $key) {
            [$file, $method] = explode('::', $key, 2);
            $class = 'App\\Http\\Controllers\\' . substr($file, 0, -4);

            $this->assertArrayHasKey(
                $class . '@' . $method,
                $actions,
                $key . ' is declared as a live unguarded plan-return rail but no route resolves to '
                . 'it. If it has become unreachable that is good news and the entry must say so — '
                . 'as PayUPaymentController::getProductStatus does on the storefront side — but it '
                . 'must not be claimed as live.'
            );
        }

        // The control: a method NOT on the table reads as absent, so the assertions above are not
        // passing because every lookup succeeds.
        $this->assertArrayNotHasKey(
            'App\\Http\\Controllers\\PayUPaymentController@getProductStatus',
            $actions,
            'premise: the PayU storefront return is the repository\'s known unrouted payment '
            . 'handler (F94). If it is now routed, this control is void — and PayuReturnTakesIts'
            . 'ReplayClaimTest will have said so first.'
        );
    }

    /**
     * AND EVERY RAIL IN THE FAMILY REALLY MOVES AN ENTITLEMENT.
     *
     * A census of writers is not the finding; the finding is that a replay activates a plan. If a
     * rail stopped calling `assignPlan()` it would write an orphan plan_orders row, which is a
     * different and smaller thing.
     */
    #[Test]
    public function test_every_rail_in_the_family_activates_a_plan(): void
    {
        /*
         * THE EMPTINESS PREMISE IS LOAD-BEARING HERE AND NOWHERE MORE SO. With the bucket empty
         * this case executed ZERO assertions and PHPUnit reported it RISKY -- measured, 2026-12-02
         * -- which is the clearest possible demonstration of the "two empty arrays agree" hazard:
         * a case that states nothing at all. Its sibling above was NOT reported risky only because
         * it carries an unrelated control assertion, which is worse, because the vacuity is then
         * invisible. Both now assert the emptiness explicitly.
         */
        $this->assertSame(
            [],
            $this->railsIn(self::REPLAYABLE_UNGUARDED),
            'premise: the loop below iterates the REPLAYABLE_UNGUARDED bucket, empty as of '
            . '2026-12-02. A rail that has joined must call assignPlan() for the finding to be '
            . 'an entitlement defect rather than an orphan-row one.'
        );

        foreach ($this->railsIn(self::REPLAYABLE_UNGUARDED) as $key) {
            [$file, $method] = explode('::', $key, 2);

            $this->assertTrue(
                OrderWriteCensus::methodCalls($file, $method, 'assignPlan'),
                $key . ' no longer calls assignPlan(), so its replay would write a plan order '
                . 'without moving an entitlement. Re-read the rail before leaving it in this '
                . 'bucket.'
            );
        }
    }

    /**
     * THE SENTENCE THIS CENSUS EXISTS BECAUSE OF, MEASURED.
     *
     * `GatewayReplayGuardCensusTest` pushes the plan population out with "the plan control is the
     * fail-closed plan_activation map". That is true of the FAIL_CLOSED bucket and of nothing else,
     * and the numbers are asserted here so the scope of that sentence cannot be over-read again.
     */
    #[Test]
    public function test_the_fail_closed_map_is_the_control_for_a_minority_of_the_plan_population(): void
    {
        $total = count(self::RAILS);
        $failClosed = count($this->railsIn(self::FAIL_CLOSED));

        $this->assertSame(65, $total, 'the plan-order write population');

        $this->assertSame(25, $failClosed, 'the rails whose control really is the activation map');

        /*
         * AND THE FIGURE IS 25 RATHER THAN 27 FOR A REASON THAT MUST NOT BE LOST IN A COUNT.
         *
         * TWENTY-SEVEN methods call `assertPlanActivationEnabled()`. Two of them — Ozow and
         * SenangPay — ALSO key on a provider transaction id, so they are declared under
         * REPLAY_GUARDED, which is the stronger statement: the map's protection evaporates the day
         * the owner sets that provider's env key to true, and the replay key does not. Asserting
         * only the bucket count would hide which two those are, and "the map is their control"
         * would then be the surviving record of rails whose real control is better than that.
         */
        $alsoFailClosed = ['OzowController.php::planGetOzowStatus', 'SenangPayController.php::paymentCallback'];

        foreach ($alsoFailClosed as $key) {
            [$file, $method] = explode('::', $key, 2);

            $this->assertTrue(
                OrderWriteCensus::methodCalls($file, $method, '$this->assertPlanActivationEnabled'),
                $key . ' is declared REPLAY_GUARDED on the understanding that it is fail-closed '
                . 'TOO. It no longer calls the map gate, so it now rests on its replay key alone '
                . 'and this census\'s fail-closed figure means something different.'
            );
        }

        $this->assertSame(
            27,
            $failClosed + count($alsoFailClosed),
            'the rails that consult the activation map at all'
        );

        $this->assertLessThan(
            $total / 2,
            $failClosed,
            'If the map ever did become the control for most of this population, re-read '
            . 'GatewayReplayGuardCensusTest\'s plan sentence and this file\'s premise with it.'
        );
    }

    /** @return string[] sorted site keys in one bucket */
    private function railsIn(string $bucket): array
    {
        $keys = [];

        foreach (self::RAILS as $key => [$declared, $control, $why]) {
            if ($declared === $bucket) {
                $keys[] = $key;
            }
        }

        sort($keys);

        return $keys;
    }
}
