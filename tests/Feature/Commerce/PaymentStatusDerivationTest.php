<?php

namespace Tests\Feature\Commerce;

use App\Services\PaymentVerificationResult;
use App\Services\PaymentVerificationService;
use Tests\Support\Commerce\OrderWriteCensus;
use Tests\Support\ScansPhpMethods;
use Tests\TestCase;

/**
 * An order's payment_status is DERIVED from a verification result.
 *
 * The defect these cover: three order writers set
 * `$order->payment_status = 'Paid'` as a literal, with nothing between the
 * customer's browser and that assignment having asked a gateway whether any
 * money moved — and the storefront payment-return path is directly reachable.
 *
 * No database is needed; the session and config are enough.
 *
 * @see \App\Services\PaymentVerificationService
 */
class PaymentStatusDerivationTest extends TestCase
{
    use ScansPhpMethods;

    /**
     * THE LITERALS THIS POPULATION IS ALLOWED TO ASSIGN, each with the reason it is not a defect.
     *
     * A SAFE SET, not a list of dangerous spellings — `CLAUDE.md` §3's rule, and the reason the
     * census below enumerates what is PERMITTED and treats everything else as a finding by default.
     * The map is keyed `File.php::method`, the key `OrderWriteCensus::key()` builds, so it cannot
     * drift the way a line citation does.
     *
     * @var array<string, array{0: string, 1: string}>  method => [literal, why it is legitimate]
     */
    private const DECLARED_LITERAL_ASSIGNMENTS = [
        'Api/ApiController.php::place_order' => ['Unpaid',
            'the storefront checkout records the order BEFORE any gateway arrival, so Unpaid is '
            . 'the only honest value and it is the safe direction: no wallet is credited and '
            . 'OrderFinancialService leaves the whole total outstanding until a return derives Paid.'],

        'PosController.php::store' => ['Paid',
            'an over-the-counter till sale is settled off-gateway in cash before the row exists. '
            . 'This literal is NOT taken on trust: '
            . 'test_the_pos_and_lottery_literals_are_equivalent_to_the_derivation_today asserts '
            . 'that the service derives Paid for the POS type too, and goes red the day POS joins '
            . 'ENFORCED_PAYMENT_TYPES and the two stop agreeing.'],
    ];

    private PaymentVerificationService $verifier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->verifier = new PaymentVerificationService();
    }

    /**
     * An enforced gateway with NO verification record is not paid. This is the
     * forged-return-URL case.
     */
    public function test_enforced_gateway_without_a_verification_is_not_paid(): void
    {
        $this->assertSame(
            PaymentVerificationService::STATUS_PENDING,
            $this->verifier->resolveOrderPaymentStatus('paymera', null, '1250.50', self::class)
        );
    }

    /** A verification taken for a different gateway does not transfer. */
    public function test_a_verification_for_another_gateway_does_not_count(): void
    {
        $this->assertSame(
            PaymentVerificationService::STATUS_PENDING,
            $this->verifier->resolveOrderPaymentStatus(
                'paymera',
                ['payment_type' => 'cod', 'expected_amount' => '1250.50'],
                '1250.50',
                self::class
            )
        );
    }

    /**
     * A verification taken for one amount does not authorise an order for a
     * different amount. This is the reconciliation limb of the status check.
     */
    public function test_a_verification_for_another_amount_does_not_count(): void
    {
        $this->assertSame(
            PaymentVerificationService::STATUS_PENDING,
            $this->verifier->resolveOrderPaymentStatus(
                'paymera',
                ['payment_type' => 'paymera', 'expected_amount' => '1250.50'],
                '9999.00',
                self::class
            )
        );
    }

    /** A matching verification does authorise Paid. */
    public function test_a_matching_verification_yields_paid(): void
    {
        $this->assertSame(
            PaymentVerificationService::STATUS_PAID,
            $this->verifier->resolveOrderPaymentStatus(
                'paymera',
                ['payment_type' => 'paymera', 'expected_amount' => '1250.50'],
                '1250.50',
                self::class
            )
        );
    }

    /**
     * The amount comparison is exact. A float artefact for the order total does
     * not match a verified amount.
     */
    public function test_the_amount_comparison_is_exact(): void
    {
        $this->assertSame(
            PaymentVerificationService::STATUS_PENDING,
            $this->verifier->resolveOrderPaymentStatus(
                'paymera',
                ['payment_type' => 'paymera', 'expected_amount' => '12341.00'],
                '12341.0000000000018',
                self::class
            )
        );
    }

    /**
     * IDEMPOTENCY. One verified payment authorises exactly ONE order, so a
     * replayed payment-return cannot mint a second paid order.
     */
    public function test_a_verification_record_is_single_use(): void
    {
        $this->verifier->recordVerification(
            'paymera',
            PaymentVerificationResult::verified('ok', '1250.50', '1250.50'),
            '1250.50'
        );

        $first = $this->verifier->consumeVerification();

        $this->assertIsArray($first);
        $this->assertSame('paymera', $first['payment_type']);
        $this->assertNull($this->verifier->consumeVerification(), 'the record must not be replayable');
    }

    /** Only a VERIFIED result is ever recorded. */
    public function test_rejected_and_unverifiable_results_record_nothing(): void
    {
        $this->verifier->recordVerification(
            'paymera',
            PaymentVerificationResult::rejected('amount_mismatch'),
            '1250.50'
        );
        $this->assertNull($this->verifier->consumeVerification());

        $this->verifier->recordVerification(
            'paymera',
            PaymentVerificationResult::unverifiable('not_configured'),
            '1250.50'
        );
        $this->assertNull($this->verifier->consumeVerification());
    }

    /**
     * The record lives in the SESSION, not in the request, so a client cannot
     * post itself a verification.
     */
    public function test_the_verification_record_is_server_side(): void
    {
        $this->verifier->recordVerification(
            'paymera',
            PaymentVerificationResult::verified('ok', '1', '1'),
            '1'
        );

        $this->assertTrue(session()->has(PaymentVerificationService::SESSION_KEY));
    }

    /**
     * BEHAVIOUR PRESERVED, DELIBERATELY. Off-platform settlement and the
     * gateways with no verification seam keep their current status, because
     * recording them all Pending would stop merchant wallets being credited
     * across live payment methods. Both are reported as owner actions; this test
     * pins the current behaviour so the change is never made by accident.
     */
    public function test_offline_and_unseamed_payment_types_keep_their_behaviour(): void
    {
        // COD IS DELIBERATELY NOT IN THIS LIST ANY MORE (owner decision D-06): it has its own state
        // machine and is Pending until collection, so it is not an "offline settles-immediately" type.
        // This assertion is what caught the constant still listing it -- the COD branch runs first in
        // resolveOrderPaymentStatus(), so the stale entry changed no behaviour and only misled readers.
        $this->assertNotContains('cod', PaymentVerificationService::OFFLINE_PAYMENT_TYPES,
            'COD must not be listed as an offline type that records Paid at once');

        foreach (PaymentVerificationService::OFFLINE_PAYMENT_TYPES as $type) {
            $this->assertSame(
                PaymentVerificationService::STATUS_PAID,
                $this->verifier->resolveOrderPaymentStatus($type, null, '1250.50', self::class),
                $type . ' settles off-platform and must not change status here'
            );
        }

        /*
         * REVERSED BY OWNER DECISION, Phase 01 final execution directive: "Any unverified gateway
         * payment must remain Pending, never Paid."
         *
         * This assertion used to read STATUS_PAID, and the docblock above still records why: an
         * unseamed gateway kept its Paid status because recording 51 live methods Pending would
         * stop merchant wallets being credited, which is a business change and not an engineering
         * one. The owner has now made that change, so the expectation inverts. The rest of this
         * test is unchanged, and the off-platform loop above is what keeps the decision from
         * over-reaching into types no gateway ever confirms.
         */
        $this->assertSame(
            PaymentVerificationService::STATUS_PENDING,
            $this->verifier->resolveOrderPaymentStatus('stripe', null, '1250.50', self::class),
            'stripe with no verification record must be PENDING. An unverified gateway payment is '
            . 'never recorded Paid.'
        );
    }

    /**
     * The amount-enforced types, and the list is explicit.
     *
     * 'nmi' JOINED paymera under the same decision: its arm makes the capture itself and records
     * the provider's own `response == 1` through recordVerification(), so its captured amount can
     * be reconciled against the order total rather than merely existing. Lowercase because
     * resolveOrderPaymentStatus() compares against `strtolower(trim($paymentType))` with a strict
     * in_array -- an entry spelled 'NMI' would be silently inert.
     */
    public function test_the_amount_enforced_gateways_are_explicit(): void
    {
        // 'khalti' joined 2026-10-24 (P1-PAY-03). Unlike the other two it was enrolled to CORRECT
        // a gap rather than to tighten a working path: Khalti verifies the stored
        // cartlist_final_price while the handler writes an order priced from a fresh cart read,
        // and the basket is mutable across the round trip. EnforcedPaymentTypesIntegrityTest
        // carries the full reasoning; this is the second pin on the same list.
        //
        // 'paypal' joined 2026-12-14 (GAP-483), and for the SAME reason khalti did -- to correct a
        // gap rather than to tighten a working path, though a different gap: the storefront leg
        // created a PayPal order with `intent: CAPTURE` and never captured it, so the shopper was
        // never charged. The capture is now taken when, and only when, the store's `paypal_mode`
        // is `sandbox` (the owner's ruling keeps the live half disabled), and the verdict is
        // recorded -- which is exactly what makes the enrolment compulsory in the same change: a
        // recorded verification for a type ABSENT from this constant reaches the "not enforced ->
        // Paid" branch WITH NO AMOUNT COMPARISON. See PaypalStorefrontCaptureTest and section 4.6
        // of PHASE-04-P5-01-GATEWAY-CLASSIFICATION.md.
        $this->assertSame(['paymera', 'nmi', 'khalti', 'paypal'], PaymentVerificationService::ENFORCED_PAYMENT_TYPES);
    }

    /**
     * THE POS AND LOTTERY DECISION, which the brief called for explicitly.
     *
     * Two of the nine remaining literal `payment_status = 'Paid'` writes are
     * NOT gateway returns, and were carried forward as needing a decision
     * rather than a fix:
     *
     *   - `app/Http/Controllers/PosController.php:244`, whose line above it
     *     sets `payment_type = __('POS')` (:243). A point-of-sale sale is cash
     *     taken across a counter before the sale is rung up. No gateway is
     *     involved, so there is no capture to verify and no
     *     PaymentVerificationResult that could exist.
     *
     *   - `packages/workdo/LotteryPrizes/src/app/Http/Controllers/
     *     LotteryResultController.php:136`, inside an order whose
     *     `payment_type` is `'Lottery Product'` (:134) and whose
     *     `product_order_status` is `'lottery_order'` (:137). That order is a
     *     PRIZE AWARD created by the draw, not a purchase -- the ticket was
     *     paid for earlier, through a different flow. Nothing is outstanding.
     *
     * THE DECISION: neither is wired, and this test is the evidence for why
     * rather than an assertion that it is fine.
     *
     *   1. SUBSTANTIVELY, wiring them changes nothing. Measured below: for both
     *      payment types the service already returns exactly 'Paid', because
     *      neither is in ENFORCED_PAYMENT_TYPES. Wiring would add a log line
     *      and no behaviour.
     *   2. STRUCTURALLY, neither file may be edited from here. PosController is
     *      not in this agent's ownership, and LotteryResultController is under
     *      `packages/workdo/`, which `.github/scripts/guard-no-workdo-changes.sh`
     *      fails the build for touching -- vendored commercial module code that
     *      the owner's preserve-first instruction puts off limits.
     *
     * WHAT THIS TEST IS FOR: it makes the decision falsifiable. The equivalence
     * holds only while these two types stay unenforced. The moment either is
     * added to ENFORCED_PAYMENT_TYPES, these assertions go red and name the two
     * sites that then genuinely diverge -- which is the point at which the
     * wiring stops being a no-op and becomes an owner decision about editing a
     * vendored module.
     */
    public function test_the_pos_and_lottery_literals_are_equivalent_to_the_derivation_today(): void
    {
        foreach (['POS', 'Lottery Product'] as $type) {
            $this->assertNotContains(
                strtolower($type),
                PaymentVerificationService::ENFORCED_PAYMENT_TYPES,
                $type . ' has become an enforced type, so its literal Paid write is no '
                    . 'longer equivalent to the derivation. Read this test\'s docblock: the '
                    . 'two sites it names now need wiring, and one of them is vendored '
                    . 'module code, so that is an owner decision.'
            );

            $this->assertSame(
                PaymentVerificationService::STATUS_PAID,
                $this->verifier->resolveOrderPaymentStatus($type, null, '1250.50', self::class),
                $type . ' is settled off-gateway, so the derivation must agree with the '
                    . 'literal the unwired site writes'
            );
        }
    }

    /**
     * The contrast that stops the test above being vacuous.
     *
     * If the service returned 'Paid' for everything, the equivalence proved
     * above would be worthless. It does not: an ENFORCED type with no
     * verification record derives to 'Pending', so the agreement measured above
     * is a property of the unenforced set and not of the service.
     */
    public function test_the_derivation_does_diverge_for_an_enforced_type(): void
    {
        $this->assertNotSame(
            PaymentVerificationService::STATUS_PAID,
            $this->verifier->resolveOrderPaymentStatus('paymera', null, '1250.50', self::class),
            'an enforced gateway with no verification record must not derive to Paid, '
                . 'or every equivalence measured in this file is vacuous'
        );
    }

    // -----------------------------------------------------------------
    // THE FOUR ORDER WRITERS. The literal must be gone from all of them.
    // -----------------------------------------------------------------

    /**
     * ApiController's order-save path derives the status too.
     *
     * POST /api/{slug}/order-save still carried
     * `$order->payment_status = 'Paid'` at ApiController:7133 after the first
     * round reported the payment-verification finding FIXED, which is why that
     * claim was too broad. It is an order-creating path, so the literal is gone
     * and the seam is used instead.
     *
     * Asserted by INSTANTIATING the controller and driving the accessor the
     * order writer calls, not by linting: a private accessor that does not
     * resolve would pass php -l and fatal on every order.
     */
    public function test_the_api_order_save_path_has_a_working_verifier_seam(): void
    {
        $controller = new \App\Http\Controllers\Api\ApiController();

        $accessor = new \ReflectionMethod(
            \App\Http\Controllers\Api\ApiController::class,
            'paymentVerifier'
        );

        $verifier = $accessor->invoke($controller);

        $this->assertInstanceOf(PaymentVerificationService::class, $verifier);

        // The same instance each call, so consumeVerification() is single-use
        // across one request rather than being reset by a second accessor call.
        $this->assertSame($verifier, $accessor->invoke($controller));

        // And it behaves: an enforced gateway with no verification is Pending.
        $this->assertSame(
            PaymentVerificationService::STATUS_PENDING,
            $verifier->resolveOrderPaymentStatus('paymera', null, '1250.50', __METHOD__)
        );
    }

    /**
     * EVERY customer-order writer assigns `payment_status` through a derivation seam, or assigns a
     * literal this file has declared with a reason. The POPULATION IS MEASURED, not listed.
     *
     * ---------------------------------------------------------------------------------------------
     *  WHY THIS REPLACED A TWO-FILE CENSUS (2026-12-13, `P01-G4`)
     * ---------------------------------------------------------------------------------------------
     *
     * This method used to be `test_no_order_writer_in_these_files_asserts_paid_as_a_literal`, and
     * the clause "in these files" was the whole problem: the population was two hand-written paths,
     * `Api/ApiController.php` and `PaymentController.php`, described in its own docblock as "either
     * file this agent owns". `P01-G4`'s criterion is payment-status consistency across the order
     * writers, and `OrderWriteCensus` measures that population at **16 write sites in 16 distinct
     * methods across 11 files** — so fourteen writers were outside the assertion, including
     * `PosController::store`, which really does assign the literal this test was named after.
     * A census keyed on the files somebody remembered is the same defect as a census keyed on the
     * spellings somebody thought of (`CLAUDE.md` §3), and it reads green either way.
     *
     * It is ALSO the direction that matters for this criterion. Derivation is the control, and a
     * writer outside the census is a writer nothing says anything about: `PayUPaymentController`
     * was counted as replay-guarded for a whole round because a file-scoped `str_contains()`
     * credited an import, and this is the same shortcut one axis over.
     *
     * BOTH DIRECTIONS, because a one-way census rots silently. A writer that assigns an undeclared
     * literal fails; a declaration naming a method that is no longer a writer fails too, so a
     * handler that is deleted or stops writing takes its exemption with it rather than leaving a
     * standing licence behind.
     *
     * COMMENT-STRIPPED, via `ScansPhpMethods::methodsIn()`, for the reason this project has now
     * recorded eight times: the prose explaining that a literal was REMOVED contains the literal.
     * The replaced version stripped comments by hand with its own `token_get_all()` walk; the
     * shared scanner is used instead because a second copy of a brace walk is the hazard
     * `CLAUDE.md` §3 names, and the second copy was the one that was wrong.
     */
    public function test_every_order_writer_derives_payment_status_or_declares_its_literal(): void
    {
        $assignments = $this->paymentStatusAssignments();

        $this->assertNotSame([], $assignments, 'the scanner found no payment_status assignment at '
            . 'all, which means the census is measuring nothing rather than measuring compliance');

        $undeclared = [];

        foreach ($assignments as $key => $expressions) {
            foreach ($expressions as $rhs) {
                if ($this->isADerivationCall($rhs)) {
                    continue;
                }

                $declared = self::DECLARED_LITERAL_ASSIGNMENTS[$key] ?? null;

                if ($declared !== null && str_contains($rhs, "'" . $declared[0] . "'")) {
                    continue;
                }

                $undeclared[$key . '  (' . $rhs . ')'] = $rhs;
            }
        }

        $this->assertSame([], $undeclared, "an order writer assigns payment_status neither through "
            . "a derivation seam nor as a literal this file declares:\n  "
            . implode("\n  ", array_map(
                static fn ($k, $v) => $k . '  =>  ' . $v,
                array_keys($undeclared),
                $undeclared
            ))
            . "\n\nIf the literal is legitimate -- settled off-gateway before the row exists, as a "
            . "till sale is -- add it to DECLARED_LITERAL_ASSIGNMENTS with the reason AND with "
            . "something that asserts the derivation agrees, the way the POS entry does. Do not "
            . "declare it on the strength of the handler looking safe.");
    }

    /** The declarations describe real writers: an exemption cannot outlive the handler it names. */
    public function test_no_literal_is_declared_for_a_method_that_no_longer_writes_an_order(): void
    {
        $assignments = $this->paymentStatusAssignments();

        foreach (array_keys(self::DECLARED_LITERAL_ASSIGNMENTS) as $key) {
            $this->assertArrayHasKey(
                $key,
                $assignments,
                $key . ' is declared as a legitimate payment_status literal, but it is no longer a '
                . 'customer-order writer that assigns the column. Delete the declaration rather '
                . 'than leaving a standing exemption for a handler that is gone or changed.'
            );
        }
    }

    /**
     * The control that stops the census above being satisfiable by a population of literals.
     *
     * Without this, a tree in which EVERY writer assigned a declared literal would pass the main
     * case — so the thing it is really meant to measure (that derivation is the normal control and
     * the literals are the exception) has to be asserted separately.
     */
    public function test_control_most_of_the_population_derives_rather_than_asserts(): void
    {
        $assignments = $this->paymentStatusAssignments();

        $derived = array_filter(
            $assignments,
            fn (array $expressions) => array_filter($expressions, fn ($rhs) => $this->isADerivationCall($rhs)) !== []
        );

        $this->assertGreaterThan(
            count(self::DECLARED_LITERAL_ASSIGNMENTS),
            count($derived),
            'more writers assign a declared literal than derive the status, which would make the '
            . 'census a record of exemptions rather than of a control'
        );
    }

    /**
     * Every `payment_status` ASSIGNMENT in the measured customer-order writer methods.
     *
     * THE ARRAY FORM IS DELIBERATELY NOT MATCHED, and the reason is a measurement rather than a
     * simplification: in this population `'payment_status' => ...` is a VALIDATION RULE, not a
     * persisted value. `Api\DashboardController::createOrderViaApi` carries
     * `'payment_status' => 'required|in:Paid,Unpaid'` and an error message naming `Paid`, and
     * `OrderController::store` carries a rules array — so a census matching the array form would
     * report three findings where there are none, and the two it flagged would be the allowlist
     * that makes those two writers safe. Both of those handlers refuse cash-on-delivery marked
     * Paid, which is the per-writer control for a caller-supplied value.
     *
     * EVERY assignment in the method, not the first. `preg_match` was wrong here and the direction
     * it was wrong in is the one that matters: a method that derived the status and then asserted a
     * literal three statements later would have been read off its FIRST assignment and reported as
     * compliant. Mutation 1 of the roster happens to insert its literal ahead of the derivation and
     * so would have been caught either way, which is exactly how a one-match scanner survives its
     * own falsification. `preg_match_all`, and every expression is classified.
     *
     * @return array<string, list<string>>  `File.php::method` => every assigned expression
     */
    private function paymentStatusAssignments(): array
    {
        $found = [];

        foreach (OrderWriteCensus::customerOrderSites() as $site) {
            $key = OrderWriteCensus::key($site);

            if (isset($found[$key])) {
                continue;
            }

            foreach ($this->methodsIn('app/Http/Controllers/' . $site['file']) as $method) {
                if ($method['name'] !== $site['method']) {
                    continue;
                }

                if (preg_match_all('/payment_status\s*=\s*([^;]+);/', $method['body'], $m) > 0) {
                    $found[$key] = array_map(
                        static fn ($rhs) => trim(preg_replace('/\s+/', ' ', $rhs)),
                        $m[1]
                    );
                }
            }
        }

        return $found;
    }

    /** Is this assigned expression a call into a verification seam rather than a literal? */
    private function isADerivationCall(string $rhs): bool
    {
        return str_contains($rhs, 'resolveOrderPaymentStatus(')
            || str_contains($rhs, 'gatewayReturnPaymentStatus(');
    }
}
