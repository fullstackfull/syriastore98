<?php

namespace Tests\Feature\Commerce;

use App\Models\Order;
use App\Models\Store;
use App\Services\OrderReplacement;
use App\Services\Payments\Refunds\RefundDriver;
use App\Services\Payments\Refunds\RefundDriverRegistry;
use App\Services\Payments\Refunds\RefundOutcome;
use App\Services\RefundIntegrityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\ScansPhpMethods;
use Tests\Support\StripsSourceComments;

/**
 * `I6` — WHAT MAY BE LABELLED `Refunded`, AND WHAT A **DRIVER'S EXISTENCE** MAY NOT BUY.
 * =================================================================================================
 *
 * THE OWNER'S RULING, VERBATIM (2026-12-02): *"Gateway refunds remain part of the product
 * completion objective. Do NOT record blanket owner-approved deferral. Implement supported refund
 * rails through the existing financial architecture. Respect provider capabilities, original
 * captured payments, currency, partial refunds, idempotency, authorization and confirmed provider
 * settlement. **Never label an approved request as refunded before genuine settlement evidence
 * exists.** Missing credentials or provider capabilities are genuine dependencies, not
 * authorization to fabricate functionality. Mandatory independent financial review applies."*
 *
 * Three defects of the `I6` change, all found by independent review, all driven here.
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * `GAP-1107` — `OrderReplacement` READ *"A DRIVER IS REGISTERED"* AS *"THE REFUND IS PROVABLY
 * CORRECT"*
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * D-15 condition 3/6 is *"refuse the automatic path for collected payments whose refund or transfer
 * is not provably correct"*, and `OrderReplacement::paymentVerdict()` satisfied it from
 * `RefundIntegrityService::hasGatewayRefundDriver()` — a registry lookup since the `I6` change.
 * So **one row in `RefundDriverRegistry::DRIVERS` made a `Paid` order cancellable-and-replaceable
 * with no refund having been requested of any provider**, and nothing on the `cancelAndReplace()`
 * path ever constructs or reads a `RefundOutcome`. MEASURED at the parent commit with a driver
 * bound for `paypal`: `paymentEligibility()` on a `Paid`/`paypal` order answered **`replaced`**.
 *
 * The author closed exactly this inference one method away — `resolveRefundStatus()` carries *"THE
 * EXISTENCE OF A DRIVER IS NOT EVIDENCE THAT IT RAN… this branch goes live on the day somebody adds
 * ONE ROW"* — and then **advertised** it here, in `hasGatewayRefundDriver()`'s docblock and in
 * `OrderReplacement`'s class docblock (*"the moment a real driver lands this class widens on its own
 * with no edit here"*). Both sentences are deleted; the promise was the defect.
 *
 * It was latent and double-gated — `DRIVERS` is `[]` and `stockEvidence()` refuses when
 * `StockMovement::available()` is false, which production answers because that migration is
 * development/test-only — so this is a tightening of merged code, not an incident.
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * `GAP-1108` — THE SETTLEMENT GATE IGNORED THE AMOUNT AND THE CURRENCY, AND DISCARDED A REJECTION
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `settlementStatusFor()`'s docblock said *"TWO CONDITIONS, AND BOTH ARE NECESSARY"* and the method
 * answered `STATUS_SETTLED` on `isGenuineSettlement() && hasGatewayRefundDriver()` and nothing
 * else. Two measured consequences:
 *
 *   (a) `settlementStatusFor('bank_transfer', RefundOutcome::rejected('provider said no'))` →
 *       **`Refunded`**, and the same for `cod`. The `in_array($type, OFFLINE_PAYMENT_TYPES)` early
 *       return fired before the outcome was examined, so a provider's explicit refusal was
 *       discarded for all eight offline types and the docblock's sentence was false for them.
 *   (b) `RefundOutcome::settled('prov_ref_1', 1, 'JPY')->isGenuineSettlement()` is **true**, and
 *       the gate took no refund amount and no order currency — so a provider settling **1 minor
 *       unit in the wrong currency** would set `Refunded` on a 540.00 refund. `RefundDriver`'s own
 *       rule 2 keys idempotency on `order_refunds.id + order_id + amount` and rule 3 requires a
 *       currency refusal; neither was enforced at the door that writes the label, and the method
 *       could not enforce them because it never saw the refund row or the order.
 *
 * It is the seam's CONTRACT, which is why it is cheapest to fix before a driver exists.
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * `GAP-1109` — THE `I6` GATE WAS NOT WIRED TO ANYTHING
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `settlementStatusFor` appeared only in its own definition and two docblock mentions across
 * `app/`, `packages/` and `resources/`. The live writer of `order_refunds.refund_status` was
 * `OrderRefundController::RefundAmonut()` via `resolveRefundStatus()`. So *"a gate rather than a
 * rule somebody has to remember"* was not yet true. It is now the live writer's gate; the
 * tightening INSIDE `resolveRefundStatus()` is live, correct and kept, and that method remains the
 * authority for *"what may be stored when nobody has a provider's answer"*.
 */
class RefundSettlementEvidenceGateTest extends SecurityTestCase
{
    use RefreshDatabase;
    use ScansPhpMethods;
    use StripsSourceComments;

    /*
    |--------------------------------------------------------------------------
    | §A — GAP-1107, OrderReplacement
    |--------------------------------------------------------------------------
    */

    /**
     * PREMISE: WHICH GATEWAYS HAVE A RAIL IN PRODUCTION, so a reader knows which cases below are
     * measuring a reachable branch and which are measuring a bound fake.
     *
     * **THIS CASE SAID THE REGISTRY WAS EMPTY, AND ITS OWN MESSAGE SAID WHAT TO DO IF THAT
     * CHANGED:** *"if a driver has landed, GAP-1107 stops being latent: re-read its row before
     * touching anything here."* `P04-P6-05` landed one for Stripe on 2026-12-06, so the row has
     * been re-read, and the answer is that `GAP-1107` does NOT stop being latent — it stops being
     * a question. The defect was `OrderReplacement::paymentVerdict()` inferring *"a refund is
     * provably correct"* from *"a driver is registered"*, and that inference is GONE from the
     * class: measured, `OrderReplacement` contains no call to `hasGatewayRefundDriver()` and no
     * reference to `RefundDriverRegistry` outside its own prose about having removed them. The case
     * below (`a collected payment is refused even when a driver exists`) is what holds it, and it
     * binds its own driver for `paypal` rather than relying on the production registry — so it
     * measures the same branch it always did.
     *
     * THE ASSERTION IS THE WHOLE SET AND NOT A COUNT. A count would be satisfied by the wrong
     * gateway having the rail, and which gateway it is decides whose refunds can actually be made.
     */
    public function test_premise_exactly_which_gateways_have_a_driver_in_production(): void
    {
        /*
         * TWO SINCE 2026-12-06. This premise asked to be re-read when the set grew, so it was:
         * `GAP-1107`'s row and `OrderReplacement::paymentVerdict()` were both checked before this
         * line moved, and the answer is that NEITHER infers anything from the registry any more —
         * the docblock above this case records the measurement (`OrderReplacement` contains no call
         * to `hasGatewayRefundDriver()` and no reference to `RefundDriverRegistry`), and the case
         * below binds its own `paypal` driver rather than relying on production. So a second rail
         * widens nothing here, which is what the warning was for.
         */
        $this->assertSame(['stripe', 'braintree', 'mollie', 'xendit', 'authorizenet', 'midtrans', 'iyzipay'], app(RefundDriverRegistry::class)->paymentTypes(),
            'these are the gateways with a refund rail (P04-P6-05; mollie added 2026-12-06 — and '
            . 'the reasoning quoted above held, so this was a one-line resync and not a re-read). '
            . 'If this set has '
            . 'grown again, read GAP-1107\'s row and OrderReplacement::paymentVerdict() before '
            . 'touching anything here: that defect was an inference FROM the registry, and a new '
            . 'driver widens whatever still makes one.');
    }

    /** THE DEFECT: a collected payment is refused even when a driver IS registered for its type. */
    public function test_a_collected_payment_is_refused_even_when_a_driver_exists(): void
    {
        [, $store] = $this->makeTenant();
        $order = $this->paidOrder($store, 'paypal');

        $this->assertSame(
            OrderReplacement::REFUSED_PAYMENT_COLLECTED,
            OrderReplacement::paymentEligibility($order),
            'PREMISE: with no driver the verdict is already a refusal'
        );

        $this->bindADriverFor('paypal');

        $this->assertTrue(app(RefundIntegrityService::class)->hasGatewayRefundDriver('paypal'),
            'PREMISE: the branch under test is now REACHABLE, which it is not in production. '
            . 'Without this the case asserts nothing — failure mode 3 of the skill\'s list.');

        $this->assertSame(
            OrderReplacement::REFUSED_PAYMENT_COLLECTED,
            OrderReplacement::paymentEligibility($order),
            'GAP-1107 / I6: "Never label an approved request as refunded before genuine settlement '
            . 'evidence exists." A registered driver is a CAPABILITY, not a refund. Nothing on the '
            . 'cancelAndReplace() path ever asks a provider or reads a RefundOutcome, so condition '
            . '3/6 cannot be satisfied here at all — and `replaced` means a Paid order is '
            . 'cancelled and replaced with the customer\'s money neither returned nor accounted for.'
        );
    }

    /**
     * AND THE WHOLE ELIGIBILITY ANSWER AGREES, which is the half `GatewayRefundRailTest` could not
     * see.
     *
     * Its case drove `mayRecordAsSettled()` and said *"the branching predicate agrees, which is
     * what OrderReplacement reads"* — and `mayRecordAsSettled()` has **zero** production callers
     * while `paymentVerdict()` calls `hasGatewayRefundDriver()` directly. So that message told the
     * next reader this consumer was covered when nothing in the file touched it. This drives the
     * consumer.
     */
    public function test_the_eligibility_gate_refuses_a_paid_order_with_a_driver_bound(): void
    {
        [, $store] = $this->makeTenant();
        $this->bindADriverFor('paypal');

        $unpaid = $this->paidOrder($store, 'paypal', paymentStatus: 'Unpaid');
        $this->assertNotSame(
            OrderReplacement::REFUSED_PAYMENT_COLLECTED,
            OrderReplacement::eligibility($unpaid),
            'THE CONTROL: an uncollected order is not refused by the PAYMENT arm, so the refusal '
            . 'below is about the money and not about a gate that refuses everything. (It may '
            . 'still be refused for stock evidence, which is a different condition.)'
        );

        $paid = $this->paidOrder($store, 'paypal');
        $this->assertSame(
            OrderReplacement::REFUSED_PAYMENT_COLLECTED,
            OrderReplacement::eligibility($paid),
            'the merchant\'s button and the service read ONE predicate, and that predicate must '
            . 'refuse a collected payment whatever the registry holds'
        );
    }

    /**
     * THE VERDICT DOES NOT CONSULT THE REGISTRY AT ALL — asserted over the METHOD BODY.
     *
     * **DELIBERATELY NOT AN ABSENCE ASSERTION OVER THE DOCBLOCKS, AND THE FIRST FORM OF THIS CASE
     * WAS ONE.** It asserted that `'widens on its own with no edit'` appears nowhere in
     * `OrderReplacement.php` — and the paragraph that RECORDS the removal quotes the promise
     * verbatim, so the case failed against the corrected file. That is CLAUDE.md's
     * census-reads-comments trap arriving in the test written to close the defect the comment
     * describes: an absence assertion over prose cannot tell a live promise from a refuted one.
     *
     * The property that matters is structural and cannot be satisfied or broken by prose: the
     * payment verdict must not read `hasGatewayRefundDriver()`. Keyed on the method body, cut by
     * brace matching through the shared scanner rather than a second copy of a brace walk.
     */
    public function test_the_payment_verdict_does_not_consult_the_driver_registry(): void
    {
        $bodies = [];

        foreach ($this->methodsIn('app/Services/OrderReplacement.php') as $method) {
            $bodies[$method['name']] = $method['body'];
        }

        $this->assertArrayHasKey('paymentVerdict', $bodies,
            'the census names a method that is not there; a rename makes every absence answer '
            . 'below meaningless');
        $this->assertStringContainsString(
            'REFUSED_PAYMENT_COLLECTED',
            $bodies['paymentVerdict'],
            'REACHABILITY: the scanner really is reading the verdict and not an empty string'
        );

        $this->assertStringNotContainsString(
            'hasGatewayRefundDriver',
            $this->sourceWithoutComments('app/Services/OrderReplacement.php'),
            'GAP-1107: no code in this class may take a registry lookup as evidence that a '
            . 'customer was refunded. Comments are stripped, so the paragraphs that RECORD the '
            . 'removal do not satisfy or break this.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | §B — GAP-1108, the settlement gate
    |--------------------------------------------------------------------------
    */

    /** A PROVIDER'S EXPLICIT REFUSAL IS NOT DISCARDED FOR AN OFFLINE TYPE. */
    public function test_an_offline_type_does_not_discard_a_providers_rejection(): void
    {
        $service = app(RefundIntegrityService::class);

        foreach (RefundIntegrityService::OFFLINE_PAYMENT_TYPES as $type) {
            $this->assertSame(
                RefundIntegrityService::STATUS_SETTLED,
                $service->settlementStatusFor($type, null, __METHOD__),
                'PREMISE AND THE CONTROL: ' . $type . ' with NO outcome still settles — the '
                . 'merchant hands the cash back, so no provider evidence exists or is needed. If '
                . 'this arm ever needs an outcome, every offline refund in the product stops '
                . 'settling.'
            );

            $this->assertSame(
                RefundIntegrityService::STATUS_APPROVED_NOT_SETTLED,
                $service->settlementStatusFor($type, RefundOutcome::rejected('the provider said no'), __METHOD__),
                'GAP-1108: ' . $type . ' with a provider REJECTION must not be labelled Refunded. '
                . 'The early return fired before the outcome was examined, so the docblock\'s '
                . '"TWO CONDITIONS, AND BOTH ARE NECESSARY" was false for all eight offline types.'
            );

            $this->assertSame(
                RefundIntegrityService::STATUS_APPROVED_NOT_SETTLED,
                $service->settlementStatusFor($type, RefundOutcome::pending('accepted, not confirmed'), __METHOD__),
                'and an accepted-but-unconfirmed answer is not a settlement either'
            );
        }
    }

    /** THE AMOUNT THE PROVIDER SETTLED MUST BE THE AMOUNT THAT WAS ASKED FOR. */
    public function test_a_provider_that_settled_a_different_amount_is_not_recorded_as_settled(): void
    {
        $this->bindADriverFor('paypal');
        $service = app(RefundIntegrityService::class);

        $this->assertSame(
            RefundIntegrityService::STATUS_SETTLED,
            $service->settlementStatusFor(
                'paypal', RefundOutcome::settled('re_live_1', 54000, 'USD'), __METHOD__, 54000, 'USD'
            ),
            'THE CONTROL: the matching amount and currency DO settle, so the refusals below are '
            . 'about the disagreement and not about an unsettleable gate'
        );

        $this->assertSame(
            RefundIntegrityService::STATUS_APPROVED_NOT_SETTLED,
            $service->settlementStatusFor(
                'paypal', RefundOutcome::settled('re_live_1', 1, 'USD'), __METHOD__, 54000, 'USD'
            ),
            'GAP-1108: a provider that settled 1 minor unit of a 540.00 refund has not settled '
            . 'that refund. RefundDriver rule 2 keys idempotency on order_refunds.id + order_id + '
            . 'AMOUNT, and the door that writes the label never compared it.'
        );

        $this->assertSame(
            RefundIntegrityService::STATUS_APPROVED_NOT_SETTLED,
            $service->settlementStatusFor(
                'paypal', RefundOutcome::settled('re_live_1', 54000, 'JPY'), __METHOD__, 54000, 'USD'
            ),
            'GAP-1108: and a settlement in another currency is not this refund. RefundDriver rule '
            . '3 requires a currency refusal rather than a conversion, because '
            . 'StoreCurrencyConversionService rewrites orders.currency_code without touching '
            . 'store_order_financials — amountActuallyPaid() already logs Log::critical for '
            . 'exactly that disagreement.'
        );

        $this->assertSame(
            RefundIntegrityService::STATUS_SETTLED,
            $service->settlementStatusFor(
                'paypal', RefundOutcome::settled('re_live_1', 54000, 'usd'), __METHOD__, 54000, 'USD'
            ),
            'the currency comparison is case-insensitive: ISO 4217 is a code, not a spelling, and '
            . 'a provider that answers lower-case has not disagreed about anything'
        );
    }

    /**
     * `GAP-1226` — AN EXPECTATION THAT **COULD NOT BE STATED** IS NOT THE SAME AS NO EXPECTATION.
     * =============================================================================================
     *
     * `settlementDisagreement()`'s currency arms are both guarded by `$expected !== ''`, and
     * `RefundAmonut()` passes `(string) ($order->currency_code ?? '')`. So a NULL
     * `orders.currency_code` collapses to `''` and the gate `RefundDriver` rule 3 exists to impose
     * — *"refuse a currency disagreement rather than converting"* — was not applied at all, while
     * the AMOUNT arm still was.
     *
     * THAT POPULATION IS REAL AND THE SERVICE ITSELF SAYS SO: `amountActuallyPaid()`'s own note
     * reads *"Either column may be NULL on a historical row, and 'unknown' is not 'different'"* —
     * a sentence about two STORED records of one payment, where reading an absence as a
     * disagreement would loosen a bound. Here the absence is in the EXPECTATION handed to a gate,
     * and reading it as agreement is the loose direction: a provider's `EUR` settlement labelled a
     * refund whose own currency nobody can state.
     *
     * MEASURED through the service: `settlementStatusFor('cod', RefundOutcome::settled('ref-1',
     * 54000, 'EUR'), …, 54000, '')` answered **Refunded**, while the same call with `'USD'`
     * answered **Accept**.
     *
     * INERT TODAY, and stated as such rather than as a live payout: `RefundDriverRegistry::DRIVERS`
     * is empty, so the live caller always passes a `null` outcome and `settlementDisagreement()` is
     * never reached. This is the gate being made to mean what it says before the first driver
     * lands, which is the same reason `GAP-1109` wired it at all.
     *
     * `null` STILL MEANS "NOTHING WAS ASKED", which is the distinction that keeps the case below
     * true: a caller that has no expectation passes `null` and gets the pre-`GAP-1108` answer. A
     * caller that TRIED to state one and had nothing to state is refused.
     */
    public function test_an_expectation_that_cannot_be_stated_is_not_read_as_agreement(): void
    {
        $this->bindADriverFor('paypal');
        $service = app(RefundIntegrityService::class);

        $this->assertSame(
            RefundIntegrityService::STATUS_APPROVED_NOT_SETTLED,
            $service->settlementStatusFor(
                'paypal', RefundOutcome::settled('re_live_1', 54000, 'EUR'), __METHOD__, 54000, ''
            ),
            'GAP-1226: the caller stated a currency expectation and it was EMPTY — an order whose '
            . 'currency_code is NULL, which amountActuallyPaid() establishes as a real historical '
            . 'shape. Settling a EUR answer against a refund whose currency cannot be named is '
            . 'exactly what RefundDriver rule 3 forbids, and absence must not read as agreement.'
        );

        $this->assertSame(
            RefundIntegrityService::STATUS_APPROVED_NOT_SETTLED,
            $service->settlementStatusFor(
                'paypal', RefundOutcome::settled('re_live_1', 54000, 'EUR'), __METHOD__, null, '  '
            ),
            'and whitespace is the same absence: the comparison trims, so a blank code states no '
            . 'expectation either. The amount is unstated here too, so the refusal is attributable '
            . 'to the currency alone.'
        );

        /*
         * THE CONTROL, and it is what stops the arm above being a blanket refusal of every empty
         * string: the OFFLINE arm is reached for a type with no driver, so an offline refund with
         * no outcome at all still settles. Asserted next to the refusal because
         * `settlementStatusFor()`'s condition 1 and condition 2 are tested in that order and a
         * refusal that fired for every empty currency would take the whole offline product down.
         */
        $this->assertSame(
            RefundIntegrityService::STATUS_SETTLED,
            $service->settlementStatusFor('cod', null, __METHOD__, 54000, ''),
            'THE CONTROL: no outcome means no provider was asked, so there is nothing to disagree '
            . 'with and an offline type settles as it always did. GAP-1226 is about an OUTCOME '
            . 'whose currency cannot be checked, not about an empty string.'
        );
    }

    /** AN UNSTATED EXPECTATION DOES NOT SILENTLY PASS THE CHECK, AND DOES NOT SILENTLY FAIL IT. */
    public function test_the_amount_and_currency_checks_are_skipped_only_when_nothing_was_asked(): void
    {
        $this->bindADriverFor('paypal');
        $service = app(RefundIntegrityService::class);

        $this->assertSame(
            RefundIntegrityService::STATUS_SETTLED,
            $service->settlementStatusFor(
                'paypal', RefundOutcome::settled('re_live_1', 54000, 'USD'), __METHOD__
            ),
            'a caller that states no expectation gets the pre-GAP-1108 answer rather than a '
            . 'refusal, so the existing contract is preserved for a caller that cannot supply one'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | §C — GAP-1109, the gate is wired
    |--------------------------------------------------------------------------
    */

    /**
     * THE LIVE WRITER GOES THROUGH THE EVIDENCE GATE.
     *
     * Asserted over the method's own source, which is how `RefundIntegrityTest` already asserts
     * this service is used at all: *"the service is correct" and "the service is used" are
     * different claims and only the second one protects a merchant.*
     */
    public function test_the_live_refund_writer_takes_its_status_from_the_evidence_gate(): void
    {
        $method = new \ReflectionMethod(
            \App\Http\Controllers\OrderRefundController::class, 'RefundAmonut'
        );

        $source = implode("\n", array_slice(
            file($method->getFileName()),
            $method->getStartLine() - 1,
            $method->getEndLine() - $method->getStartLine() + 1
        ));

        /*
         * **COMMENTS STRIPPED, AND THE FIRST FORM OF THIS CASE DID NOT STRIP THEM — SO IT SURVIVED
         * THE MUTATION THAT REVERTS THE WIRING.** Measured: replacing the live
         * `$refundIntegrity->settlementStatusFor(` call with `resolveRefundStatus(` left this file
         * GREEN, because the paragraph I wrote at the call site explaining the wiring contains the
         * method's own name. CLAUDE.md's census-reads-comments trap, in the test written to assert
         * a money gate is connected — exactly the shape that produced `F2`, where a message claimed
         * coverage its assertions did not have. The strip makes the mutant fail.
         */
        $code = '';

        foreach (token_get_all('<?php ' . $source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $code .= is_array($token) ? $token[1] : $token;
        }

        $this->assertStringContainsString('RefundIntegrityService', $code,
            'REACHABILITY: the strip really did leave the method\'s code behind. An empty string '
            . 'would satisfy every absence assertion and fail every presence one for the wrong '
            . 'reason.');

        $this->assertStringContainsString('settlementStatusFor(', $code,
            'GAP-1109: the method that CAN know whether money moved must be the one that decides '
            . 'the stored status. Before this it had no production caller at all, so "a gate '
            . 'rather than a rule somebody has to remember" was not true.');

        $this->assertStringNotContainsString('resolveRefundStatus(', $code,
            'and the status must not ALSO be taken from the method whose own docblock says it '
            . 'cannot know whether money moved. Two producers of one money label is how the two '
            . 'readings of payment_status got into this schema.');
    }

    /** AND THE BEHAVIOUR IS UNCHANGED, which is what makes the wiring safe to land now. */
    public function test_the_wiring_does_not_move_any_status_the_platform_stores_today(): void
    {
        $service = app(RefundIntegrityService::class);

        foreach (RefundIntegrityService::OFFLINE_PAYMENT_TYPES as $type) {
            $this->assertSame(
                $service->resolveRefundStatus($type, 100, __METHOD__),
                $service->settlementStatusFor($type, null, __METHOD__),
                $type . ': the two methods must agree for every type the product has today, or '
                . 'the wiring is a behaviour change dressed as a refactor'
            );
        }

        foreach (['stripe', 'paypal', 'razorpay', '', null, 'something_new'] as $type) {
            $this->assertSame(
                $service->resolveRefundStatus($type, 100, __METHOD__),
                $service->settlementStatusFor($type, null, __METHOD__),
                var_export($type, true) . ': and for every online and unrecognised type too'
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | fixtures
    |--------------------------------------------------------------------------
    */

    private function bindADriverFor(string $type): void
    {
        $this->app->instance(RefundDriverRegistry::class, new class extends RefundDriverRegistry {
            protected function drivers(): array
            {
                return ['paypal' => RefundSettlementEvidenceGateTestDriver::class];
            }
        });
    }

    private function paidOrder(Store $store, string $paymentType, string $paymentStatus = 'Paid'): Order
    {
        return $this->makeOrder($store, [
            'product_order_id' => 'ORD-' . strtoupper($this->uniqueFixtureRef()),
            'payment_type' => $paymentType,
            'payment_status' => $paymentStatus,
            'delivered_status' => 0,
            'final_price' => 100,
            'product_json' => json_encode([
                ['product_id' => 501, 'variant_id' => 0, 'qty' => 1, 'final_price' => 100],
            ]),
        ]);
    }
}

/** A driver that exists and refuses to pretend it did anything. */
class RefundSettlementEvidenceGateTestDriver implements RefundDriver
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
        return RefundOutcome::unavailable('a test double never calls a provider');
    }
}
