<?php

namespace Tests\Feature\Commerce;

use App\Services\Payments\Refunds\RefundDriver;
use App\Services\Payments\Refunds\RefundDriverRegistry;
use App\Services\Payments\Refunds\RefundOutcome;
use App\Services\RefundIntegrityService;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `I6` — THE GATEWAY REFUND RAIL: implemented, empty, and honest about why.
 * =================================================================================================
 *
 * THE OWNER'S RULING, VERBATIM (2026-12-02), which **refused** the recommended deferral:
 *
 *   *"Gateway refunds remain part of the product completion objective. **Do NOT record blanket
 *   owner-approved deferral.** Implement supported refund rails through the existing financial
 *   architecture. Respect provider capabilities, original captured payments, currency, partial
 *   refunds, idempotency, authorization and confirmed provider settlement. **Never label an
 *   approved request as refunded before genuine settlement evidence exists.** Missing credentials
 *   or provider capabilities are genuine dependencies, not authorization to fabricate
 *   functionality. Mandatory independent financial review applies."*
 *
 * SO THIS FILE ASSERTS TWO THINGS THAT PULL IN OPPOSITE DIRECTIONS AND ARE BOTH THE RULING.
 *
 *   **THE RAIL IS REAL.** `RefundDriver`, `RefundOutcome` and `RefundDriverRegistry` exist;
 *   `hasGatewayRefundDriver()` is a lookup rather than a literal; a driver lands by adding one row;
 *   and a settled status is **unexpressible** without the provider's own reference.
 *
 *   **NO RAIL IS SUPPORTED, AND THE REASON IS MEASURED PER GATEWAY.** The refund contracts that
 *   exist in this repository and the captures that are identifiable here do not intersect — so a
 *   driver written today would have nothing to name as the original captured payment. That is the
 *   ruling's *"genuine dependency"*, and these cases make it a fact rather than a claim.
 */
class GatewayRefundRailTest extends TestCase
{
    use StripsSourceComments;

    /*
    |--------------------------------------------------------------------------
    | §A — the settlement-evidence gate: the ruling's sharpest sentence
    |--------------------------------------------------------------------------
    */

    /**
     * A SETTLED OUTCOME CANNOT BE CONSTRUCTED WITHOUT THE PROVIDER'S REFERENCE.
     *
     * The owner: *"Never label an approved request as refunded before genuine settlement evidence
     * exists."* A `bool $succeeded` would have had a sequence of calls producing
     * "refunded, evidence unknown"; this type does not. Asserted as a THROW rather than as a
     * degraded outcome, because a caller that gets here without a reference has a bug and a
     * plausible state would hide it.
     */
    public function test_a_settled_outcome_without_a_provider_reference_cannot_be_built(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/genuine settlement evidence/');

        RefundOutcome::settled('   ', 1000, 'USD');
    }

    /** And a settlement of nothing is not evidence of a settlement either. */
    public function test_a_settled_outcome_of_zero_cannot_be_built(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        RefundOutcome::settled('re_abc123', 0, 'USD');
    }

    /**
     * `GAP-1110` — AND A SETTLEMENT THAT NAMES NO CURRENCY IS NOT ONE EITHER.
     *
     * `settled('re_1', 100, '')` used to construct, so an outcome could assert a settlement while
     * naming no denomination at all — and `RefundIntegrityService::settlementDisagreement()` would
     * then have to choose between reading that absence as AGREEMENT (the dangerous direction:
     * `RefundDriver` rule 3 requires a currency refusal rather than a conversion, precisely because
     * `StoreCurrencyConversionService` really does leave two records of one payment in different
     * denominations) and refusing every driver that forgets it.
     *
     * NOT A FORMAT CHECK, which is the half worth asserting: a provider answering something that is
     * not ISO 4217 is a DISAGREEMENT for the gate to name, not an exception here. What is refused is
     * the absence.
     */
    public function test_a_settled_outcome_that_names_no_currency_cannot_be_built(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/must name the currency/');

        RefundOutcome::settled('re_abc123', 1000, '   ');
    }

    /** THE CONTROL: a currency that is not ISO 4217 still BUILDS — the gate judges it, not this. */
    public function test_a_settled_outcome_with_an_unrecognised_currency_still_builds(): void
    {
        $outcome = RefundOutcome::settled('re_abc123', 1000, 'not-a-code');

        $this->assertSame('not-a-code', $outcome->currencyCode,
            'the constructor refuses an ABSENT currency and nothing else; a wrong one is a '
            . 'disagreement for settlementStatusFor() to name, with the amount and the order in '
            . 'hand, which is where GAP-1108 put that question');
        $this->assertTrue($outcome->isGenuineSettlement());
    }

    /** The three non-settled states are all reachable, and none of them claims settlement. */
    public function test_no_other_state_claims_a_settlement(): void
    {
        $outcomes = [
            'pending' => RefundOutcome::pending('accepted, awaiting the provider webhook', 'rf_1'),
            'rejected' => RefundOutcome::rejected('the provider refused the amount'),
            'unavailable' => RefundOutcome::unavailable('no credential is configured'),
        ];

        foreach ($outcomes as $state => $outcome) {
            $this->assertSame($state, $outcome->state);
            $this->assertFalse($outcome->isGenuineSettlement(),
                $state . ' must not read as a genuine settlement. PENDING is the one that bites: a '
                . 'provider that ACCEPTS a refund asynchronously has not settled it, and there is '
                . 'no refund webhook route in this application to hear the confirmation.');
        }

        $settled = RefundOutcome::settled('re_abc123', 54000, 'SYP', 'confirmed');

        $this->assertTrue($settled->isGenuineSettlement());
        $this->assertSame('re_abc123', $settled->providerReference);
        $this->assertSame(54000, $settled->settledMinorUnits);
        $this->assertSame('SYP', $settled->currencyCode);
    }

    /**
     * THE PREDICATE IS A GUARD IN ITS OWN RIGHT, NOT A RESTATEMENT OF THE CONSTRUCTOR — and this
     * case exists because the mutation that removes the reference check from
     * `isGenuineSettlement()` **SURVIVED** the rest of this file.
     *
     * It survived for a reason worth stating rather than papering over: `settled()` is the only
     * path to `state === SETTLED` and it already refuses a blank reference, so through the public
     * API the two readings can never disagree. The skill's rule is *"when a mutation survives, do
     * not weaken the mutation; ask what input would make the two behaviours disagree"* — and the
     * answer is a SETTLED outcome carrying no reference, which only reflection can build.
     *
     * SO THE INPUT IS BUILT. This is defence in depth on the owner's sharpest sentence, and the
     * two guards cover different futures: the constructor covers today's callers, the predicate
     * covers a second factory, a deserialised instance, or a `readonly` that stops being one. A
     * guard nothing can fail is indistinguishable from an absent one — which is this repository's
     * own standing complaint about dead defence on a money path.
     */
    public function test_a_settled_state_carrying_no_reference_is_still_not_a_settlement(): void
    {
        $outcome = RefundOutcome::settled('re_abc123', 54000, 'USD');

        $this->assertTrue($outcome->isGenuineSettlement(), 'PREMISE: the control reads as settled');

        /* The state the constructor forbids, built so the predicate can be asked about it. */
        $forged = (new \ReflectionClass(RefundOutcome::class))->newInstanceWithoutConstructor();

        foreach (['state' => RefundOutcome::SETTLED, 'providerReference' => '  ', 'reason' => ''] as $name => $value) {
            $property = new \ReflectionProperty(RefundOutcome::class, $name);
            $property->setValue($forged, $value);
        }

        $this->assertSame(RefundOutcome::SETTLED, $forged->state,
            'PREMISE: the forged instance really is in the settled STATE, so the predicate is '
            . 'being asked the question that matters');
        $this->assertFalse($forged->isGenuineSettlement(),
            'I6: a settled state with no provider reference is not genuine settlement evidence, '
            . 'and the predicate the settlement door reads must say so on its own account.');

        $nulled = (new \ReflectionClass(RefundOutcome::class))->newInstanceWithoutConstructor();

        foreach (['state' => RefundOutcome::SETTLED, 'providerReference' => null, 'reason' => ''] as $name => $value) {
            (new \ReflectionProperty(RefundOutcome::class, $name))->setValue($nulled, $value);
        }

        $this->assertNull($nulled->providerReference, 'PREMISE: and this one has none at all');
        $this->assertFalse($nulled->isGenuineSettlement(),
            'a null reference is refused by the same predicate');
    }

    /**
     * THE GATE ITSELF: even a genuine settlement is refused when the type has no driver.
     *
     * Not redundant with the type's own guard. A driver removed between the provider call and the
     * status write would otherwise let an outcome from a rail that no longer exists set `Refunded`,
     * and `RefundIntegrityService::resolveRefundStatus()`'s own branch for a driver is reached by
     * the payment TYPE rather than by the outcome.
     */
    public function test_a_genuine_settlement_on_a_type_with_no_driver_is_still_not_settled(): void
    {
        $service = app(RefundIntegrityService::class);

        /*
         * THE EXAMPLE MOVED FROM `stripe` TO `paypal` ON 2026-12-06 AND THE CLAIM DID NOT.
         * `P04-P6-05` gave stripe a driver, so stripe is no longer an example of "a type with no
         * driver" -- it is the one type that HAS one. Re-pointing the example at a gateway that
         * genuinely has none keeps this case measuring the thing it was written for; asserting the
         * old answer would have been asserting that the rail does not work.
         */
        $this->assertSame(
            RefundIntegrityService::STATUS_APPROVED_NOT_SETTLED,
            $service->settlementStatusFor(
                'paypal',
                RefundOutcome::settled('re_abc123', 54000, 'USD'),
                __METHOD__
            ),
            'paypal has no driver, so nothing may be labelled refunded on it however good the '
            . 'evidence looks. The evidence is necessary and not sufficient.'
        );

        /*
         * AND THE CASE THE CLAUSE WAS REALLY ABOUT, WHICH ONLY A REGISTERED GATEWAY CAN SHOW: a
         * driver that exists when the provider is asked and is GONE when the status is written.
         * Condition 4 asks the registry at the moment of the write, so an outcome from a rail that
         * no longer exists must not settle -- and with stripe registered in production that is now
         * drivable rather than hypothetical.
         */
        $this->app->instance(RefundDriverRegistry::class, new class extends RefundDriverRegistry {
            protected function drivers(): array
            {
                return [];
            }
        });

        $this->assertSame(
            RefundIntegrityService::STATUS_APPROVED_NOT_SETTLED,
            app(RefundIntegrityService::class)->settlementStatusFor(
                'stripe',
                RefundOutcome::settled('re_abc123', 54000, 'USD'),
                __METHOD__
            ),
            'a settlement for a gateway whose driver has been withdrawn is still not a settlement '
            . 'this platform may label: the rail it came from is not there to stand behind it.'
        );
    }

    /** A missing outcome is a refusal, not an absence of opinion. */
    public function test_a_missing_outcome_records_approved_not_settled(): void
    {
        $this->assertSame(
            RefundIntegrityService::STATUS_APPROVED_NOT_SETTLED,
            app(RefundIntegrityService::class)->settlementStatusFor('stripe', null, __METHOD__),
            'a caller that passes no outcome must get the true statement -- approved, not settled '
            . '-- and never the convenient one'
        );
    }

    /**
     * **THE EXISTENCE OF A DRIVER IS NOT EVIDENCE THAT IT RAN** — a latent trap in
     * `resolveRefundStatus()` that my own change made cheaper to reach, found by reviewing the diff
     * against the `tenant-authz-reviewer` checklist rather than by a test.
     *
     * That branch read *"Unreachable today. Left here so that adding a driver does not also require
     * finding this branch"* and returned `STATUS_SETTLED`: the moment ANY driver existed for a type,
     * every refund on that type would be labelled `Refunded` **before a call was placed**. Making
     * `hasGatewayRefundDriver()` a registry lookup means that branch goes live on the day somebody
     * adds one row — exactly the convenience the comment promised, with a consequence it did not
     * state, and exactly the owner's prohibition.
     *
     * It now refuses. DRIVEN with a registry that really does report a driver, because with the
     * production registry empty the branch is unreachable and a test of it would be measuring
     * nothing — failure mode 3 of the skill's list.
     */
    public function test_a_type_that_has_a_driver_is_still_not_settled_without_an_outcome(): void
    {
        $withADriver = new class extends RefundDriverRegistry {
            protected function drivers(): array
            {
                return ['paypal' => GatewayRefundRailTestPaypalDriver::class];
            }
        };

        $this->app->instance(RefundDriverRegistry::class, $withADriver);

        $service = app(RefundIntegrityService::class);

        $this->assertTrue($service->hasGatewayRefundDriver('paypal'),
            'PREMISE: the branch under test is REACHABLE in this test, which it is not in '
            . 'production. Without this the case would assert nothing.');

        $this->assertSame(
            RefundIntegrityService::STATUS_APPROVED_NOT_SETTLED,
            $service->resolveRefundStatus('paypal', 100, __METHOD__),
            'a driver exists and was not asked, so nothing may claim the money moved. '
            . 'resolveRefundStatus() is never handed a provider answer — it takes a payment type '
            . 'and an amount — so it cannot know, and settlementStatusFor() is where the question '
            . 'belongs.'
        );

        /*
         * `F2` OF THE SECOND AUTHORIZATION REVIEW -- THIS ASSERTION'S MESSAGE WAS A FALSE CLAIM
         * ABOUT WHAT IS COVERED, AND IT IS THE REASON `GAP-1107` READ AS TESTED.
         *
         * It said *"and the branching predicate agrees, which is what OrderReplacement reads"*.
         * `mayRecordAsSettled()` has **zero production callers** -- tree-wide, its own declaration
         * plus this case and two in `RefundIntegrityTest` -- while
         * `OrderReplacement::paymentVerdict()` called `hasGatewayRefundDriver()` DIRECTLY. So the
         * only case in this file that bound a registry WITH a driver proved the tightening for
         * `resolveRefundStatus()` alone, while its message told the next reader the other consumer
         * was covered. Reverting `OrderReplacement`'s own refusal changed nothing this file could
         * see.
         *
         * The predicate is still worth asserting -- it is a public method and it must not
         * contradict the method it wraps -- so the assertion stays and the CLAIM is corrected.
         * `RefundSettlementEvidenceGateTest` drives `OrderReplacement`'s own eligibility with a
         * driver bound, which is the stronger repair the review asked for.
         */
        $this->assertFalse($service->mayRecordAsSettled('paypal'),
            'and the wrapper agrees with the method it wraps. It is NOT what OrderReplacement '
            . 'reads -- that class calls hasGatewayRefundDriver() directly, and since GAP-1107 it '
            . 'calls nothing at all; RefundSettlementEvidenceGateTest covers that consumer.'
        );

        /* THE CONTROL: with a real outcome, the same type settles. Otherwise the assertion above
           is satisfied by a service that can never settle anything. */
        $this->assertSame(
            RefundIntegrityService::STATUS_SETTLED,
            $service->settlementStatusFor(
                'paypal',
                RefundOutcome::settled('re_live_1', 10000, 'USD'),
                __METHOD__
            ),
            'the evidence-carrying path DOES settle for a type with a driver, so the refusal above '
            . 'is about the missing evidence and not about an unsettleable service'
        );
    }

    /** The offline arm is untouched: the merchant hands the cash back, so `Refunded` is true. */
    public function test_the_offline_arm_is_unchanged_by_the_evidence_gate(): void
    {
        $service = app(RefundIntegrityService::class);

        foreach (RefundIntegrityService::OFFLINE_PAYMENT_TYPES as $type) {
            $this->assertSame(
                RefundIntegrityService::STATUS_SETTLED,
                $service->settlementStatusFor($type, null, __METHOD__),
                $type . ' is settled off-platform, so no provider evidence exists OR is needed. '
                . 'If this arm ever needs an outcome, every offline refund in the product stops '
                . 'settling.'
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | §B — the registry, and the measurement that makes it empty
    |--------------------------------------------------------------------------
    */

    /**
     * THE BEHAVIOURAL CONTRACT ITS CALLERS DEPEND ON IS UNCHANGED.
     *
     * `hasGatewayRefundDriver()` is now a lookup rather than `return false`. This asserts the
     * ANSWER did not move.
     *
     * **"THE FOUR CALLERS ... `OrderReplacement` (twice), this service and
     * `App\Support\Metrics\CompletedRefunds`" WAS WRONG IN BOTH HALVES** (`F6`(a) of the second
     * authorization review). `CompletedRefunds` **does not call it**: it MENTIONS it in prose while
     * explaining that it deliberately reads `store_wallet_transactions.type = 'order_refunded'`
     * instead of `order_refunds.refund_status`, which is the opposite of depending on it. And
     * `OrderReplacement` called it ONCE in source, from `paymentVerdict()`, whose two INVOCATION
     * PATHS -- the gate and the locked re-check -- are what "twice" was reaching for. Since
     * `GAP-1107` that class does not call it at all, so the live callers are
     * `settlementStatusFor()` and `resolveRefundStatus()`, both in this service, and the case
     * below enumerates them rather than quoting a remembered number.
     */
    public function test_the_lookup_answers_false_for_every_payment_type_without_a_rail(): void
    {
        $service = app(RefundIntegrityService::class);

        /*
         * THIS CASE WAS `test_the_lookup_answers_false_for_every_payment_type_in_the_product` AND
         * ITS OWN CLOSING MESSAGE SAID WHAT TO DO WHEN THE REGISTRY STOPPED BEING EMPTY: *"every
         * case in this file that asserts 'no rail' is stating something else and must be re-read
         * rather than resynced."* `P04-P6-05` registered a Stripe driver on 2026-12-06, so this
         * has been re-read rather than resynced: the claim is no longer "nothing has a rail", it is
         * **"exactly one thing has a rail and the rest still do not"**, which is the fact a reader
         * needs and the one a merchant's refusal depends on.
         *
         * THE CASE IS RENAMED RATHER THAN EDITED IN PLACE, because a name that says "every payment
         * type" over a body that exempts one is the stale-citation failure this project keeps
         * finding, one layer up: the name is read far more often than the body.
         *
         * RENAMED A SECOND TIME ON 2026-12-06, from `..._but_the_one_with_a_rail`, when the
         * Braintree rail landed in the same session. Note what did NOT have to change: the `$types`
         * loop below reads `unsupportedMatrix()`, so a gateway that gains a rail leaves that loop on
         * its own. That is `OrderReplacement`'s docblock promise -- *"it widens on its own with no
         * edit"* -- paid out, and it is why only the explicit set needed a human.
         *
         * AND RENAMED A THIRD TIME HOURS LATER, FOR THE MOLLIE RAIL -- AT WHICH POINT THE NAME WAS
         * THE DEFECT RATHER THAN THE CLAIM.
         * ------------------------------------------------------------------------------------
         * `..._but_the_two_with_a_rail` was cited by name from THREE places in `app/`
         * (`RefundDriverRegistry` twice, `RefundIntegrityService` once), so each rail rotted four
         * keys at once -- the *"the KEY rotted"* failure CLAUDE.md §3 records, arriving through a
         * method citation rather than a line citation because the method name itself carried a
         * FIGURE. A method name cannot drift; a COUNT inside one drifts exactly as a line number
         * does.
         *
         * So the count left the name and stayed in the body, where an assertion holds it. The name
         * now states the invariant -- *every payment type without a rail answers false* -- which is
         * true of one rail, three rails, or a fourth landing next week, and the three citations in
         * `app/` do not move again. This is the same conversion as a line key becoming a method
         * key, one level further in, and it is why the explicit set at the foot of this body is
         * written as the SET and not as a count.
         */
        $types = array_merge(
            RefundIntegrityService::OFFLINE_PAYMENT_TYPES,
            array_keys(app(RefundDriverRegistry::class)->unsupportedMatrix()),
            [null, '', '  ', 'paymera', 'not-a-gateway']
        );

        foreach ($types as $type) {
            $this->assertFalse($service->hasGatewayRefundDriver($type),
                'adding a driver must be deliberate: ' . var_export($type, true));
        }

        /* AND THE ONE THAT DOES, IN EVERY CAPITALISATION THE COLUMN CAN HOLD. The lookup
           normalises, so a `case` label's spelling cannot hide a rail that exists. */
        foreach (['stripe', 'STRIPE', 'Stripe', ' stripe '] as $spelling) {
            $this->assertTrue($service->hasGatewayRefundDriver($spelling),
                var_export($spelling, true) . ': stripe has a refund rail since P04-P6-05, and a '
                . 'lookup that missed it on capitalisation would refuse a refund the platform can '
                . 'actually make.');
        }

        /*
         * AND BRAINTREE, WHOSE CAPITALISATION IS NOT A HYPOTHETICAL. `PaymentService::process()`'s
         * own `case` label is `Braintree`, so `orders.payment_type` really does hold the capital
         * form on every Braintree order -- which makes `'Braintree'` the spelling the lookup is
         * asked in production, and a driver keyed `braintree` reachable ONLY through the
         * normalisation. If that normalisation were lost, every Braintree refund would silently
         * take the no-rail path while the registry looked correct.
         */
        foreach (['braintree', 'BRAINTREE', 'Braintree', ' Braintree '] as $spelling) {
            $this->assertTrue($service->hasGatewayRefundDriver($spelling),
                var_export($spelling, true) . ': braintree has a refund rail since P04-P6-05, and '
                . 'the capital form is the one orders.payment_type actually stores.');
        }

        /* AND MOLLIE, whose own rail landed third. Lower case throughout: `PaymentService`'s
           `case` label is `mollie`, so unlike Braintree there is no capitalisation hazard here --
           asserted anyway, because the lookup's normalisation is what makes that safe to rely on. */
        foreach (['mollie', 'MOLLIE', 'Mollie', ' mollie '] as $spelling) {
            $this->assertTrue($service->hasGatewayRefundDriver($spelling),
                var_export($spelling, true) . ': mollie has a refund rail since P04-P6-05.');
        }

        /* AND MIDTRANS, the sixth rail (2026-12-12). Lower case like mollie -- `PaymentService`'s
           `case` label is `midtrans` -- so `orders.payment_type` holds no capital here; asserted in
           every spelling anyway, because the lookup's normalisation is what makes a rail unable to
           hide behind a `case` label's casing. */
        foreach (['midtrans', 'MIDTRANS', 'Midtrans', ' midtrans '] as $spelling) {
            $this->assertTrue($service->hasGatewayRefundDriver($spelling),
                var_export($spelling, true) . ': midtrans has a refund rail since P04-P6-05 '
                . '(2026-12-12). It refunds by the order id this server mints, so a false negative '
                . 'here is that rail silently taking the no-rail path.');
        }

        /* AND IYZIPAY, the seventh rail (2026-12-13). Lower case -- `PaymentService`'s `case` label
           is `iyzipay` -- asserted in every spelling anyway, for the same reason as the five above:
           the lookup's normalisation is what makes a `case` label's casing unable to hide a rail,
           and a false negative here is a merchant's refund silently taking the no-rail path. */
        foreach (['iyzipay', 'IYZIPAY', 'Iyzipay', ' iyzipay '] as $spelling) {
            $this->assertTrue($service->hasGatewayRefundDriver($spelling),
                var_export($spelling, true) . ': iyzipay has a refund rail since P04-P6-05 '
                . '(2026-12-13). It refunds by resolving the checkout-form token this server kept '
                . 'at initiation into the payment transaction iyzico refunds against.');
        }

        $this->assertSame(['stripe', 'braintree', 'mollie', 'xendit', 'authorizenet', 'midtrans', 'iyzipay'], app(RefundDriverRegistry::class)->paymentTypes(),
            'the registry holds exactly these drivers, in this order. When THIS stops being '
            . 'true, every case in this file that asserts "no rail" for a particular gateway is '
            . 'stating something else and must be re-read rather than resynced -- which is what '
            . 'happened to this case three times.');
    }

    /*
    |--------------------------------------------------------------------------
    | THE MEASUREMENTS THE SIXTH CAUSE RESTS ON — 2026-12-06, `P04-P6-05`
    |--------------------------------------------------------------------------
    |
    | `REFERENCE_REACHABLE_BUT_UNRECORDED` and coingate's reclassification are CLAIMS ABOUT SOURCE
    | THIS REPOSITORY CONTAINS: three places that hold a usable reference and drop it, and one
    | installed SDK that has no refund method at all. Written only in a docblock, each would be
    | prose that decays the first time a vendor package is upgraded or a controller is edited —
    | and the decay is silent, because a WRONG cause still renders a plausible sentence on a
    | merchant's screen. CLAUDE.md's rule for exactly this: a duplicated figure is only safe if
    | something checks it. These are the checks.
    |
    | They read `vendor/` deliberately, which no other case in this file does. The classification
    | is a statement about what is installed, so a premise that did not read what is installed
    | would be measuring something else. No provider is contacted: these are file reads.
    */

    /**
     * AuthorizeNet's own transaction id is in hand at the capture — AND IS NOW RECORDED.
     *
     * **THIS CASE WAS INVERTED ON 2026-12-06 AND THAT IS THE INSTRUCTION IT CARRIED WORKING.** It
     * used to assert `recordBoundCapture` was ABSENT from this controller, with its own message
     * saying *"when a rail lands here this assertion is what tells you to move AuthorizeNet out of
     * REFERENCE_IS_REACHABLE — it must not be left behind stating a solved problem."* The rail
     * landed, the assertion went red, and the constant moved. The premise kept is the half that is
     * still a premise: the provider's id is in hand. The half that changed is now asserted in the
     * new direction rather than deleted, because a reader comparing this file with the classification
     * needs to see WHY AuthorizeNet is no longer in that list.
     */
    public function test_premise_authorizenet_holds_its_transaction_id_and_now_records_it(): void
    {
        $capture = $this->sourceWithoutComments(
            base_path('app/Http/Controllers/AuthorizeNetPaymnetController.php')
        );

        $this->assertStringContainsString('$tresponse->getTransId()', $capture,
            'PREMISE: Authorize.Net\'s own id for money it has just taken is in this server\'s '
            . 'hands. If this has gone, the rail has lost its capture reference and every refund '
            . 'on the gateway will answer "this platform holds no record of that capture".');

        $this->assertStringContainsString('AuthorizeNetCaptureHandoff::class', $capture,
            'AND IT IS NOW BOUND TO THE ORDER. The handoff is the single writer of '
            . 'order_gateway_references for all five rails; a controller that recorded the '
            . 'reference itself would be a second writer of the one table this rail\'s safety '
            . 'rests on.');

        $this->assertStringContainsString('->bindToOrder($order', $capture,
            'and the bind is the call that applies the payment-type and store agreements. '
            . 'remember() alone writes a session record nothing ever spends.');

        $this->assertStringContainsString('refundTransaction',
            file_get_contents(base_path('vendor/authorizenet/authorizenet/AnetApiSchema.xsd')),
            'and the refund contract really is present: `refundTransaction` is a transactionType '
            . 'on the same request this controller already builds to capture.');
    }

    /** Xendit's invoice is already persisted at initiation and merely unread. */
    public function test_premise_xendits_invoice_is_already_persisted_and_unread(): void
    {
        $initiation = $this->sourceWithoutComments(base_path('app/Services/PaymentService.php'));

        $this->assertStringContainsString("Session()->put('invoice', \$invoice)", $initiation,
            'PREMISE: Xendit\'s own invoice — whose `id` its refund contract takes — is put in the '
            . 'server session at initiation. Mollie\'s shape exactly, and the reason Xendit carries '
            . 'the sixth cause rather than the fifth.');

        $this->assertFileExists(
            base_path('vendor/xendit/xendit-php/lib/Refund/CreateRefund.php'),
            'and the refund contract is installed.'
        );

        $this->assertStringContainsString("'invoice_id' => 'string'",
            file_get_contents(base_path('vendor/xendit/xendit-php/lib/Refund/CreateRefund.php')),
            'taking the invoice id specifically, which is the identifier this server already has.'
        );
    }

    /** Midtrans accepts the order id THIS SERVER mints, so nothing must be caught at all. */
    public function test_premise_midtrans_refunds_by_an_order_id_this_server_mints(): void
    {
        $sdk = file_get_contents(base_path('vendor/midtrans/midtrans-php/Midtrans/Transaction.php'));

        $this->assertStringContainsString('@param string $id Order ID or transaction ID', $sdk,
            'PREMISE, AND IT IS THE FOURTH SHAPE: Midtrans documents its refund id as the '
            . 'MERCHANT\'s order id or its own transaction id, so the usable reference is a value '
            . 'this server generates. Nothing has to be caught from the provider — the value only '
            . 'has to be persisted. If this SDK changes to require the provider\'s id, midtrans '
            . 'becomes an ordinary two-leg question again.');
        $this->assertStringContainsString('public static function refund($id, $params)', $sdk);

        $initiation = $this->sourceWithoutComments(base_path('app/Services/PaymentService.php'));

        $this->assertStringContainsString("'order_id' => \$orderID", $initiation,
            'and that minted id is what this server sends Midtrans at initiation.');
    }

    /**
     * COINGATE HAS NO REFUND METHOD AT ALL, which is why it is no longer named as a gateway whose
     * contract is here.
     *
     * Asserted over the WHOLE installed library rather than over one class, because the claim is an
     * absence and an absence measured in one file is not an absence. If a future version of the SDK
     * adds one, this fails and coingate's cause is re-read — which is the point: the gateway's
     * classification currently rests on a provider not offering the capability.
     */
    public function test_premise_the_installed_coingate_sdk_offers_no_refund(): void
    {
        $library = base_path('vendor/coingate/coingate-php/lib');

        $this->assertDirectoryExists($library, 'PREMISE: the coingate SDK is installed at all.');

        $mentions = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($library)) as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            foreach (preg_split('/\R/', (string) file_get_contents($file->getPathname())) as $line) {
                if (stripos($line, 'refund') !== false) {
                    $mentions[] = basename((string) $file->getPathname()) . ': ' . trim($line);
                }
            }
        }

        $this->assertSame(
            ['Order.php: * @property bool $is_refundable'],
            $mentions,
            'the ONLY occurrence of the word in the whole installed library is a property on an '
            . 'order resource. There is no refund method, so a coingate rail is not a reading task '
            . 'like the other five -- it is an HTTP client written against documentation this '
            . 'repository does not contain, which is the fabrication I6 forbids. If this list has '
            . 'grown, the SDK was upgraded and coingate\'s cause must be re-measured.'
        );
    }

    /**
     * EVERY GATEWAY'S REFUSAL NAMES ITS OWN CAUSE, and the three causes are genuinely different
     * facts about different gateways.
     *
     * This is `I6`'s *"Respect provider capabilities"*: a merchant on Stripe is blocked by one
     * thing and a merchant on Tap by another, and one sentence for both would be false for both.
     */
    public function test_each_gateway_is_refused_for_its_own_measured_reason(): void
    {
        $registry = app(RefundDriverRegistry::class);

        /*
         * `stripe` LEFT THIS LIST ON 2026-12-06 (`P04-P6-05`): it records the provider's own
         * capture identifier now and has a driver, so it has no refusal to name at all -- which the
         * assertion below this loop states positively rather than by its absence here.
         *
         * `Braintree` LEFT IT LATER THE SAME DAY, AND THE REASON IS WORTH MORE THAN THE EDIT. Its
         * refusal here was `NO_CAPTURE_REFERENCE` -- *"the contract is in the repository and the
         * capture it would name is not"* -- and that was measured on the INITIATION leg, where
         * Braintree really does mint nothing but a browser `clientToken`. The capture for this
         * gateway is taken on the RETURN leg, by this server, and
         * `BraintreeController::storeGetBraintreeStatus()` had the provider's transaction id in
         * hand and dropped it. So the refusal was true of the leg that was measured and false of
         * the gateway. The ones that remain have NOT been re-measured on their return legs, and
         * this loop therefore asserts what is still established about them rather than a belief
         * about what they could do.
         *
         * `mollie` LEFT IT THIRD, AND IT IS THE THIRD DISTINCT WAY THIS CAUSE CAN READ TRUE.
         * Stripe's reference had to be KEPT; Braintree's had to be CAUGHT on the other leg;
         * Mollie's was being persisted all along -- `PaymentService::processMollie()` has always
         * ended `session()->put('mollie_payment_id', $payment->id)` -- and simply had no reader on
         * the storefront return leg. So the cause was true as a statement about this platform's
         * RECORDS while the identifier sat in the session the whole time. An identifier written and
         * never read is indistinguishable from one never minted, from inside
         * `order_gateway_references`, which is the measurement this cause is made from. The
         * remaining members of this loop have not been checked for that third shape either.
         *
         * `iyzipay` LEFT IT ON 2026-12-13 AS THE SEVENTH RAIL, AND IT IS A FOURTH WAY THIS CAUSE
         * CAN READ TRUE — the one the three shapes above do not cover. Its reference WAS reachable
         * at initiation (`CheckoutFormInitialize::getToken()`, dropped in favour of
         * `getpaymentPageUrl()`), so it was Stripe's shape on that axis; but it is the wrong KIND
         * of identifier, because iyzico refunds a `paymentTransactionId` that exists only inside
         * the payment. So the cause read true of `order_gateway_references` AND the obvious remedy
         * — record what you were handed — would have recorded something the provider's own refund
         * contract cannot accept. The rail keeps the token and resolves it with one provider call
         * at refund time; {@see \App\Services\Payments\Refunds\IyzipayCaptureHandoff} carries the
         * measurement, and the positive statement that iyzipay is now SUPPORTED is below.
         *
         * ONE MEMBER REMAINS AND IT IS NOT A GAP, which is why the loop is kept rather than
         * replaced by a bare assertion: `yookassa`'s cause is still the measured one, and a
         * single-member loop that later gains a member needs no re-shaping.
         */
        foreach (['yookassa'] as $type) {
            $this->assertSame(
                RefundDriverRegistry::NO_CAPTURE_REFERENCE,
                $registry->unsupportedReason($type),
                $type . ': the provider SDK is a composer dependency, so a driver could be written '
                . 'against the provider\'s own contract -- and it would have nothing to pass as the '
                . 'original captured payment. yookassa is retired by the owner '
                . '(App\\Payments\\RetiredGateways) and must not be given a rail, so this is a '
                . 'finding about the list rather than a gap in it.'
            );
        }

        /*
         * `paypal` LEFT THAT LOOP ON 2026-12-13, AND IT IS THE ONLY GATEWAY SO FAR WHOSE RE-MEASURE
         * MADE ITS POSITION WORSE RATHER THAN BETTER — the seventh cause.
         *
         * The three-shape question presupposes a capture. On the storefront leg paypal has none:
         * `createOrder(intent: CAPTURE)` only CREATES the order, and `capturePaymentOrder(` — the
         * call that takes the money and the only thing that mints the `capture_id` the installed
         * SDK's refund contract is keyed on — occurs once in the whole of `app/`, on the SaaS plan
         * path. So the old cause was true of `order_gateway_references` and told a reader the
         * remedy was to record something, when there is nothing to record.
         */
        $this->assertSame(
            RefundDriverRegistry::NO_CAPTURE_IS_TAKEN,
            $registry->unsupportedReason('paypal'),
            'paypal must name the cause that is true of it: the storefront leg takes no capture, so '
            . 'no reference can exist and recording the order id would record an identifier '
            . 'PaymentCaptures::refundCapturedPayment() cannot accept.'
        );

        /* AND IT IS STILL IN THE MATRIX. Moving a gateway to a new cause and forgetting the merge
           in `unsupportedMatrix()` reads to every caller as "this gateway is fine", which is the
           worst available reading of a payment type that charges nobody. */
        $matrix = $registry->unsupportedMatrix();

        $this->assertArrayHasKey('paypal', $matrix,
            'the matrix is what `RefundIntegrityService::gatewayRequirements()` publishes, so a '
            . 'gateway missing from it is a gateway an owner reads as supported.');
        $this->assertSame(RefundDriverRegistry::NO_CAPTURE_IS_TAKEN, $matrix['paypal']);

        /*
         * THE SIXTH CAUSE, AND THE THREE GATEWAYS THE FIFTH WAS MEASURABLY WRONG ABOUT (2026-12-06).
         *
         * `NO_CAPTURE_REFERENCE` is a statement about `order_gateway_references`, and for these
         * three it is true of the table and MISLEADING about the gateway: the reference is in this
         * server's own hands and is dropped. A merchant reading the old cause concludes the
         * provider gave this platform nothing; the truth is that this platform threw it away,
         * which has a different owner and no provider dependency. Measured per gateway in
         * `RefundDriverRegistry::REFERENCE_REACHABLE_BUT_UNRECORDED`'s docblock — AuthorizeNet's
         * `getTransId()` interpolated into a message string, Xendit's invoice already in the
         * session, and midtrans accepting the order id THIS SERVER mints.
         *
         * `Xendit` LEFT THIS LOOP LATER THE SAME DAY, AND IT IS THE FIRST GATEWAY TO LEAVE A CAUSE
         * BECAUSE A RAIL WAS BUILT RATHER THAN BECAUSE THE CAUSE WAS WRONG. `AuthorizeNet` LEFT IT
         * THE SAME WAY, next. `midtrans` LEFT IT LAST, ON 2026-12-12 (the sixth rail), which
         * emptied the cause: it now names NO gateway. All three are asserted as SUPPORTED below. The
         * reading task this cause described was real and took one slice each; there is no member
         * left, so instead of a vacuous empty foreach this names the THREE gateways that ever
         * carried this cause and asserts each is now SUPPORTED (null reason) rather than merely
         * re-caused -- the positive statement that the cause was fully discharged by rails, not by a
         * relabel.
         */
        foreach (['AuthorizeNet', 'Xendit', 'midtrans'] as $onceReachableButUnrecorded) {
            $this->assertNull(
                $registry->unsupportedReason($onceReachableButUnrecorded),
                $onceReachableButUnrecorded . ' carried REFERENCE_REACHABLE_BUT_UNRECORDED and left '
                . 'it when its rail was built. It must now be SUPPORTED (no cause), not carrying a '
                . 'different refusal -- a non-null answer means its rail regressed or the gateway was '
                . 'moved to another unsupported cause instead of getting a driver.'
            );
        }

        /*
         * AND `coingate`, WHICH THIS LOOP HAD WRONG ON BOTH AXES UNTIL 2026-12-06. It was filed as
         * *"contract here, reference missing"*; measured, the installed `coingate/coingate-php` has
         * NO refund method anywhere (`OrderService` is create/checkout/get/list, and the only
         * occurrence of the word in the library is `@property bool $is_refundable`), while its
         * order `id` IS in hand at initiation. So it is the mirror image of its filing, and with
         * neither axis satisfied it correctly takes the DEFAULT cause — which is the safe-set
         * inversion working: the gateway is not named anywhere and the default is true of it.
         */
        $this->assertSame(
            RefundDriverRegistry::NO_CONTRACT_AND_NO_REFERENCE,
            $registry->unsupportedReason('coingate'),
            'coingate has no refund contract in this repository at all, so a rail for it is not a '
            . 'reading task — it is an HTTP client written against documentation this repository '
            . 'does not contain, which is the fabrication I6 forbids.'
        );

        /* THE GATEWAY WITH A RAIL HAS NO REFUSAL, and a reason printed for it would produce a
           screen saying "unsupported" over a refund that worked -- which is why
           `unsupportedReason()` answers null for a supported type and why `unsupportedMatrix()`
           leaves it out. */
        foreach (['stripe', 'Braintree', 'mollie', 'Xendit', 'AuthorizeNet', 'midtrans', 'iyzipay'] as $supported) {
            $this->assertNull($registry->unsupportedReason($supported),
                $supported . ' is supported since P04-P6-05, so there is no cause to name.');
            $this->assertArrayNotHasKey($supported, $registry->unsupportedMatrix(),
                $supported . ' is not in the UNSUPPORTED matrix. An empty-string cause there reads '
                . 'as "no reason was recorded" rather than as "this one works".');
        }

        /* The capture reference IS recorded; no refund contract exists here. */
        foreach (['khalti', 'cinetpay', 'Tap', 'benefit'] as $type) {
            $this->assertSame(
                RefundDriverRegistry::NO_REFUND_CONTRACT,
                $registry->unsupportedReason($type),
                $type . ': GuardsGatewayReturn reads a provider reference for this rail, so the '
                . 'capture IS nameable -- and there is no documented refund contract in this '
                . 'repository to name it to. Writing one from memory is the fabrication I6 forbids.'
            );
        }

        /* Offline: nothing to call. */
        foreach (RefundIntegrityService::OFFLINE_PAYMENT_TYPES as $type) {
            $this->assertSame(
                RefundDriverRegistry::NO_GATEWAY_NEEDED,
                $registry->unsupportedReason($type),
                $type . ' is settled by hand'
            );
        }

        /* And the DEFAULT is the safe one, for a spelling nobody thought of. */
        $this->assertSame(
            RefundDriverRegistry::NO_CONTRACT_AND_NO_REFERENCE,
            $registry->unsupportedReason('some-gateway-added-next-year'),
            'PaymentService::process() has 57 arms and a list of names is always short by the one '
            . 'nobody thought of, so the default must be the refusing answer rather than a '
            . 'missing key'
        );
    }

    /**
     * THE MEASUREMENT BEHIND THE SEVENTH CAUSE, FROM SOURCE — because the cause is a claim about
     * code that is nowhere near the registry, and a constant can say anything.
     *
     * `CLAUDE.md` §3: a census that reads comments can be satisfied by prose about the thing it
     * measures, and this file's own registry now contains several paragraphs naming
     * `capturePaymentOrder`. Every read here is comment-stripped.
     */
    public function test_the_storefront_paypal_leg_captures_only_where_the_owner_authorised_it(): void
    {
        $initiation = $this->sourceWithoutComments(base_path('app/Services/PaymentService.php'));

        $this->assertStringContainsString('createOrder(', $initiation,
            'PREMISE: the storefront paypal leg really does create a PayPal order. If this has '
            . 'gone, the measurement below is about a leg that no longer exists.');
        $this->assertStringContainsString('"intent" => "CAPTURE"', $initiation,
            'PREMISE: and it declares the order is FOR a capture, which is what makes the capture '
            . 'call the completion of the leg rather than an addition to it.');
        $this->assertStringNotContainsString('capturePaymentOrder(', $initiation,
            'the INITIATION must not capture: `processPayPal()` runs before the shopper has '
            . 'approved anything at PayPal, so a capture there would be addressed to an '
            . 'unapproved order. The capture belongs on the RETURN, which is asserted below.');

        $door = $this->sourceWithoutComments(
            base_path('app/Http/Controllers/PaymentController.php')
        );

        /*
         * THIS ASSERTION WAS INVERTED ON 2026-12-14 AND THE INVERSION IS THE POINT — `GAP-483`.
         * =========================================================================================
         *
         * It used to read `assertStringNotContainsString`, pinning the ABSENCE of the capture so
         * that *"the day it lands is a deliberate one"*. That day is this one, and this is the
         * deliberate half: the storefront leg now takes its capture, in
         * `PaymentController::capturePaypalOrder()`, called from `getProductStatus()`'s `paypal`
         * arm. The defect was revenue loss — `intent: CAPTURE` creates an order and
         * `POST /v2/checkout/orders/{id}/capture` is the only call that moves the money, so the
         * shopper completed a checkout and **was never charged**.
         *
         * THE OWNER'S RULING, verbatim, and the whole reason this case still exists rather than
         * being deleted: *"Complete PayPal capture safely in sandbox; keep unverified production
         * payment functionality disabled."* So what is pinned now is not the capture's absence but
         * its EXTENT — the arm reads the store's own `paypal_mode` setting and captures only for
         * `sandbox`. `PaypalStorefrontCaptureTest` drives that gate in both directions through the
         * real route; this case guards the source-level invariants a behavioural test cannot see,
         * because the transport is doubled in every one of them.
         */
        $this->assertStringContainsString('capturePaymentOrder(', $door,
            'THE FIX IS GONE: the storefront return no longer captures the PayPal order it sent the '
            . 'shopper to approve, so nobody is charged for a completed PayPal checkout. That is '
            . 'GAP-483 and it is a revenue-loss defect, not a safety.');

        $this->assertStringContainsString('PayPalOrderCapture::refusalForMode(', $door,
            'THE GATE IS GONE: the arm no longer asks whether the store is configured for sandbox '
            . 'before capturing. The owner authorised the capture IN SANDBOX and withheld '
            . 'production; without this call the leg charges real shoppers on a live store.');

        /* THE WHOLE OF `app/`, SO THE READS ABOVE CANNOT BE SATISFIED BY THE CALL HAVING MOVED ONE
           FILE SIDEWAYS. Exactly two sites: the SaaS plan path, and the storefront seam. A THIRD is
           a capture outside the sandbox gate, which is the defect's mirror image. */
        $callers = $this->filesNamingPaypalCapture();

        $this->assertSame(
            [
                'app/Http/Controllers/PaymentController.php',
                'app/Http/Controllers/PaypalPaymentController.php',
            ],
            $callers,
            'the capture call exists in this repository exactly twice: the plan-purchase path and '
            . 'the storefront seam. A third file means a capture has appeared somewhere the sandbox '
            . 'gate does not cover; one means a leg has lost its capture and the shoppers on it are '
            . 'not being charged.'
        );
    }

    /**
     * AND THE REFUND CAUSE DID NOT MOVE WITH IT, WHICH IS THE CLAIM THAT WOULD BE EASIEST TO GET
     * WRONG — `GAP-483`.
     *
     * The obvious reading of *"the leg now captures"* is that `NO_CAPTURE_IS_TAKEN` has stopped
     * being true and `paypal` should be re-caused. It has not, for two independent reasons, and
     * getting this wrong would publish *"refundable"* over a gateway that is not:
     *
     *   1. **THE CAPTURE IS SANDBOX-ONLY.** A merchant taking real money is in `live`, and in
     *      `live` this platform still takes no capture at all — so the cause is literally true of
     *      every store a refund could ever matter for.
     *   2. **NO CAPTURE REFERENCE IS RECORDED.** `PaymentCaptures::refundCapturedPayment(string
     *      $capture_id, …)` is keyed on the capture id, and the arm logs it rather than persisting
     *      it (the recorder, `GuardsGatewayReturn::recordProviderCaptureReference()`, runs after
     *      `claimGatewayReturn()` and the arm sits above it). So there is still nothing to pass.
     *
     * Asserted rather than written down, because the registry's cause is what
     * `RefundIntegrityService::gatewayRequirements()` publishes to an owner.
     */
    public function test_the_paypal_refund_cause_is_unchanged_by_the_sandbox_capture(): void
    {
        $registry = app(RefundDriverRegistry::class);

        $this->assertSame(
            RefundDriverRegistry::NO_CAPTURE_IS_TAKEN,
            $registry->unsupportedReason('paypal'),
            'the sandbox capture does not discharge this cause. In live mode no capture is taken at '
            . 'all, and in sandbox the capture id is logged rather than persisted, so neither '
            . 'refund call in the installed SDK has anything to be keyed on. Re-causing paypal '
            . 'needs the capture id PERSISTED first.'
        );

        $this->assertArrayHasKey('paypal', $registry->unsupportedMatrix(),
            'paypal left the UNSUPPORTED matrix, which every caller reads as "this gateway refunds".'
        );
    }

    /**
     * AND THE REFUND CONTRACT IS KEYED ON A CAPTURE ID — read out of the installed SDK, because
     * that is what makes "no capture" and "no refundable payment" the same statement.
     */
    public function test_the_installed_paypal_refund_contract_needs_a_capture_id(): void
    {
        $sdk = base_path('vendor/srmklive/paypal/src/Traits/PayPalAPI/PaymentCaptures.php');

        $this->assertFileExists($sdk,
            'PREMISE: the paypal SDK really is installed, which is what put this gateway in the '
            . '"contract is here" half of the matrix in the first place.');

        $source = $this->sourceWithoutComments($sdk);

        foreach (
            [
                'public function refundCapturedPayment(string $capture_id',
                'public function refundCapturedPaymentInFull(string $capture_id',
            ] as $signature
        ) {
            $this->assertStringContainsString($signature, $source,
                'both of the installed refund calls name a CAPTURE id. A capture id is minted by '
                . 'the capture call and by nothing else, so a storefront leg that never captures '
                . 'has no refundable payment — which is the seventh cause, measured rather than '
                . 'inferred from the absence of a reference.');
        }
    }

    /**
     * Every first-party PHP file that CALLS PayPal's capture, comment-stripped.
     *
     * WHAT THIS READS AND WHAT IT DOES NOT, because a completeness claim keyed on a spelling is
     * this project's most-repeated census failure. It reads every `*.php` under `app/`, with
     * comments stripped, and matches the CALL form `capturePaymentOrder(` — the open paren
     * included, so that a SENTENCE naming the method (there are several, in the registry's own
     * cause note and in `RefundIntegrityService::gatewayRequirements()`) does not enter the census.
     * A PHP STRING IS NOT A COMMENT, so stripping comments is not enough on its own, and that is
     * exactly how this census first turned red against prose this slice had just written.
     *
     * NOT READ: `packages/workdo/` (not first-party and not editable here), `routes/`, Blade, and
     * a call made through a variable method name (`$provider->$m(...)`). This is a TRIPWIRE for a
     * storefront capture arriving in ordinary code, not a proof that none can exist — the two
     * file-level assertions above it name the two files a storefront capture would actually land in.
     *
     * @return list<string>
     */
    private function filesNamingPaypalCapture(): array
    {
        $found = [];

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(base_path('app'))
        );

        foreach ($files as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            if (str_contains($this->sourceWithoutComments($file->getPathname()), 'capturePaymentOrder(')) {
                $found[] = str_replace(base_path() . '/', '', $file->getPathname());
            }
        }

        sort($found);

        return $found;
    }

    /**
     * THE TWO AXES REALLY DO NOT INTERSECT — asserted as a SET relation rather than restated.
     *
     * This is the whole argument for the registry being empty. If the two lists ever overlap, a
     * driver is writable for that gateway and this case says so by failing.
     */
    public function test_the_refund_contracts_and_the_identifiable_captures_do_not_intersect(): void
    {
        $registry = app(RefundDriverRegistry::class);
        $matrix = $registry->unsupportedMatrix();

        $withContract = array_keys(array_filter(
            $matrix,
            fn ($cause) => $cause === RefundDriverRegistry::NO_CAPTURE_REFERENCE
        ));
        $withCapture = array_keys(array_filter(
            $matrix,
            fn ($cause) => $cause === RefundDriverRegistry::NO_REFUND_CONTRACT
        ));

        $this->assertNotEmpty($withContract, 'PREMISE: some gateways do have a contract here');
        $this->assertNotEmpty($withCapture, 'PREMISE: some gateways do record a capture reference');

        $this->assertSame(
            [],
            array_intersect(
                array_map('strtolower', $withContract),
                array_map('strtolower', $withCapture)
            ),
            'A ∩ B must be empty, because a gateway in BOTH sets has a writable driver and the '
            . 'registry would then be empty for no reason. This is the measurement I6 is answered '
            . 'with, so it is asserted rather than asserted-about.'
        );
    }

    /**
     * PREMISE FOR AXIS A: the provider SDKs really are installed.
     *
     * The claim *"the contract is available in this repository"* rests on it. A composer entry that
     * is not installed is a claim about a lockfile, not about a contract a driver could be written
     * against — and this is the half that would rot silently if a dependency were dropped.
     */
    public function test_premise_the_provider_refund_sdks_are_really_installed(): void
    {
        $classes = [
            'stripe' => \Stripe\Refund::class,
            'Braintree' => \Braintree\Gateway::class,
            'midtrans' => \Midtrans\Transaction::class,
            'AuthorizeNet' => \net\authorize\api\contract\v1\CreateTransactionRequest::class,
            'iyzipay' => \Iyzipay\Model\Refund::class,
        ];

        foreach ($classes as $gateway => $class) {
            $this->assertTrue(class_exists($class),
                $gateway . ': ' . $class . ' is not loadable, so the claim that this provider\'s '
                . 'refund contract is available in this repository is false and its row in the '
                . 'matrix must move to NO_CONTRACT_AND_NO_REFERENCE.');
        }
    }

    /**
     * PREMISE FOR AXIS B, AND IT IS THE DECIDING MEASUREMENT: the gateway return reads a provider
     * reference for THREE rails and no more.
     *
     * Read out of the source rather than restated, with comments stripped so prose about the three
     * cannot satisfy it — the census trap this repository records eight instances of. If a fourth
     * rail starts supplying one, this fails and the matrix needs a new row.
     */
    public function test_premise_only_three_rails_record_a_provider_capture_reference(): void
    {
        $source = $this->sourceWithoutComments(
            base_path('app/Http/Controllers/Concerns/GuardsGatewayReturn.php')
        );

        $start = strpos($source, 'private function gatewayTransactionIdentity');
        $this->assertNotFalse($start, 'the producer of the reference has been renamed');

        $end = strpos($source, 'private function normalisedGatewayIdentity', (int) $start);
        $this->assertNotFalse($end, 'the method after it has been renamed');

        $body = substr($source, (int) $start, (int) $end - (int) $start);

        foreach (["'khalti'", "'cinetpay'", 'MULTI_RAIL_RETURN'] as $rail) {
            $this->assertStringContainsString($rail, $body,
                $rail . ' no longer appears in the only producer of '
                . 'order_gateway_references.reference, so axis B of the matrix has moved');
        }

        /* The default arm -- the one 26 of 28 rails take -- must still be "no reference". */
        $this->assertStringContainsString('return $absent;', $body,
            'the else branch that answers "this rail sends no transaction identifier at all" is '
            . 'what makes axis B three rails wide rather than all of them');

        /*
         * COUNTED ON THE **COMPARISON**, NOT ON `if`/`elseif`. The first form of this assertion
         * added `substr_count('if ($gateway ===')` to `substr_count('elseif ($gateway ===')` and
         * read **5** for three rails, because `elseif ($gateway ===` CONTAINS `if ($gateway ===`.
         * A census keyed on a spelling, in the file whose own header warns about them. The
         * comparison is the fact: one per rail, whatever keyword introduces it.
         */
        $this->assertSame(
            3,
            substr_count($body, '$gateway ==='),
            'exactly three rails are named. A fourth means a gateway has become identifiable and '
            . 'RefundDriverRegistry::CAPTURE_REFERENCE_WITHOUT_A_CONTRACT needs it -- which may '
            . 'make a driver writable, so read it rather than resync this number. Body: '
            . substr($body, 0, 400)
        );
    }

    /**
     * A DRIVER REGISTERED UNDER THE WRONG KEY IS NO DRIVER — DRIVEN, in both directions.
     *
     * The mistake this guard exists for sends a refund for one provider to another's API, which
     * moves money to the wrong place and cannot be undone from here. `CaptureVerifierRegistry` has
     * the same guard with nothing driving it, which is why the registry exposes a seam.
     */
    public function test_a_driver_whose_name_disagrees_with_its_key_is_refused(): void
    {
        $misregistered = new class extends RefundDriverRegistry {
            protected function drivers(): array
            {
                /* Registered under `stripe`; the driver says it refunds paypal. */
                return ['stripe' => GatewayRefundRailTestPaypalDriver::class];
            }
        };

        $this->assertNull($misregistered->for('stripe'),
            'the key says stripe and the driver says paypal, so this must read as NO DRIVER. '
            . 'Trusting it would send a stripe order\'s refund to paypal\'s API.');
        $this->assertFalse($misregistered->supports('stripe'));
        $this->assertSame(
            RefundDriverRegistry::NO_USABLE_DRIVER,
            $misregistered->unsupportedReason('stripe'),
            /*
             * THE EXPECTED CAUSE CHANGED ON 2026-12-06 AND THE CHANGE IS THE POINT OF THE FIFTH
             * CONSTANT. It was `NO_CAPTURE_REFERENCE` -- true then, because stripe recorded no
             * capture identifier. `P04-P6-05` gave it one, so with the gateway removed from
             * `CONTRACT_WITHOUT_A_CAPTURE_REFERENCE` this fell through to *"neither a refund
             * contract nor a capture reference"*: false twice over, and it sends a reader looking
             * for an SDK that is installed. `NO_USABLE_DRIVER` is the honest cause for a gateway
             * whose two axes are satisfied and whose driver did not resolve.
             */
            'a misregistered driver on a gateway that HAS both a contract and a capture reference '
            . 'is a platform fault, and the cause must say so rather than blaming the gateway'
        );
    }

    /**
     * THE CONTROL FOR THE CASE ABOVE: a correctly registered driver IS reached, and the
     * capitalisation a `case` label happens to use does not hide it.
     *
     * Without this, the guard test passes for an empty registry and proves nothing —
     * failure mode 1 of the skill's list, where the mechanism under test was never live.
     */
    public function test_a_correctly_registered_driver_is_reached_whatever_the_capitalisation(): void
    {
        $registered = new class extends RefundDriverRegistry {
            protected function drivers(): array
            {
                return ['paypal' => GatewayRefundRailTestPaypalDriver::class];
            }
        };

        foreach (['paypal', 'PayPal', 'PAYPAL', '  paypal  '] as $spelling) {
            $this->assertInstanceOf(RefundDriver::class, $registered->for($spelling),
                var_export($spelling, true) . ' must reach the driver: PaymentService::process() '
                . 'spells seven of its arms with a capital, and resolveRefundStatus() lower-cases '
                . 'before comparing, so a registry that did not would disagree with it about one '
                . 'order');
            $this->assertTrue($registered->supports($spelling));
            $this->assertNull($registered->unsupportedReason($spelling),
                'a supported rail must not also carry a refusal reason -- that is the shape that '
                . 'prints "unsupported" over a refund that worked');
        }

        $this->assertSame(['paypal'], $registered->paymentTypes());
    }
}

/**
 * A driver that names `paypal`, used by the two registry cases above.
 *
 * A named class rather than an anonymous one because the registry resolves its map through the
 * container by CLASS NAME, which an anonymous class has no usable spelling for.
 */
class GatewayRefundRailTestPaypalDriver implements RefundDriver
{
    public function paymentType(): string
    {
        return 'paypal';
    }

    public function supportsPartialRefund(): bool
    {
        return true;
    }

    public function refund(
        string $captureReference,
        int $amountInMinorUnits,
        string $currencyCode,
        string $idempotencyKey
    ): RefundOutcome {
        throw new \LogicException(
            'This test double must never place a call. If this throws, something is driving a '
            . 'refund through a fixture rather than through a provider.'
        );
    }
}
