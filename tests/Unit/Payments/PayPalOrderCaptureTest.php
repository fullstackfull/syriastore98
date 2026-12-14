<?php

namespace Tests\Unit\Payments;

use App\Services\PaymentVerificationResult;
use App\Support\Payments\PayPalOrderCapture;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * THE PAYPAL CAPTURE PREDICATE — `GAP-483`, and it is tested WITHOUT A PAYPAL.
 * =================================================================================================
 *
 * **THE DEFECT.** `PaymentService::processPayPal()` creates a PayPal order with
 * `intent: CAPTURE` and returns the provider's `approve` link, and nothing on the storefront ever
 * called `POST /v2/checkout/orders/{id}/capture` — the only thing that moves the money. A shopper
 * completed a checkout, PayPal held an approved order that expired, and **the shopper was never
 * charged**. Revenue loss, not over-charge, and invisible to every control on the path: no false
 * `Paid` row was written, so no test failed.
 *
 * **WHY THIS CLASS EXISTS AT ALL, rather than the arm doing the work inline.** The container has
 * live outbound egress (`CLAUDE.md` §3: a lane has already sent a fabricated bearer token to
 * `api.paystack.co` from here), and the installed `srmklive/paypal` talks through **Guzzle**,
 * which calls `\curl_exec($easy->handle)` **fully qualified** — so
 * `tests/Support/Security/outbound-curl-shims.php` cannot shadow it and
 * `NoTestReachesALivePaymentHostTest`'s own docblock names that as *"the single biggest gap
 * here"*. A test that drove the real client would really reach PayPal. So the DECISION and the
 * READING of the answer live here, as pure functions over an array, and the TRANSPORT lives behind
 * one overridable method on the controller. Everything this file asserts is driven with no
 * network of any kind.
 *
 * **THE OWNER'S RULING, verbatim, because it is the authority for the mode gate:** *"Complete
 * PayPal capture safely in sandbox; keep unverified production payment functionality disabled."*
 * So the capture runs when, and only when, the store's own `paypal_mode` setting is `sandbox`;
 * every other value — `live` included, and an absent one — refuses. The refusal is NOT a silence:
 * it names its cause.
 *
 * **THE SAFE SET IS ENUMERATED, NOT THE DANGEROUS ONE.** `CLAUDE.md` §3 records that a census
 * hunting for dangerous spellings is always short by the one nobody thought of, and a mode gate is
 * exactly that shape. Writing `$mode === 'live'` would admit `'production'`, `'LIVE'`, `'prod'`,
 * `''` and every future spelling into the capture. The gate therefore asks whether the mode IS
 * `sandbox` and treats everything else as production **by default**, which is the direction in
 * which being wrong costs nobody money.
 */
class PayPalOrderCaptureTest extends TestCase
{
    // =============================================================================================
    //  THE MODE GATE — BOTH DIRECTIONS, BECAUSE ONE DIRECTION IS HALF A GATE
    // =============================================================================================

    /**
     * ONLY `sandbox` PERMITS THE CAPTURE, and whitespace or case in the stored setting does not
     * change the answer: `Utility::GetValueByName()` hands back whatever is in the `settings` row.
     */
    #[DataProvider('modesThatPermitTheCapture')]
    public function test_a_sandbox_mode_permits_the_capture(string $mode): void
    {
        $this->assertTrue(
            PayPalOrderCapture::modePermitsCapture($mode),
            sprintf(
                'the stored mode %s is sandbox and the capture was refused anyway, so the owner\'s '
                . '"complete PayPal capture safely in sandbox" is not implemented and a sandbox '
                . 'merchant still cannot be charged.',
                var_export($mode, true)
            )
        );

        $this->assertNull(
            PayPalOrderCapture::refusalForMode($mode),
            'a permitted mode must carry no refusal cause, or the arm logs a refusal for a capture '
            . 'it went on to take.'
        );
    }

    /** @return array<string, array{0: string}> */
    public static function modesThatPermitTheCapture(): array
    {
        return [
            'the stored spelling' => ['sandbox'],
            'upper case' => ['SANDBOX'],
            'mixed case' => ['Sandbox'],
            'padded, as a settings row edited by hand can be' => ['  sandbox  '],
        ];
    }

    /**
     * EVERYTHING ELSE REFUSES. The two that matter commercially are `live` and the ABSENT value:
     * `processPayPal()`'s own branch is `if ($paypal_mode == 'live') { live } else { sandbox }`, so
     * an unset mode initiates against the SANDBOX credentials while being no declaration at all.
     * Refusing it keeps today's behaviour for a mis-configured store, which is the one direction
     * that cannot cost a shopper anything.
     */
    #[DataProvider('modesThatRefuseTheCapture')]
    public function test_every_other_mode_refuses_the_capture(mixed $mode): void
    {
        $this->assertFalse(
            PayPalOrderCapture::modePermitsCapture($mode),
            sprintf(
                'the stored mode %s was admitted to the capture. The owner reserved production '
                . 'PayPal to themselves: a capture here charges a real shopper real money.',
                var_export($mode, true)
            )
        );

        $this->assertSame(
            PayPalOrderCapture::CAPTURE_DISABLED_OUTSIDE_SANDBOX,
            PayPalOrderCapture::refusalForMode($mode),
            'a refused mode must name THIS cause. A refusal that does not say which rule refused '
            . 'it is indistinguishable in a log from the four other 302s this handler produces '
            . '(CLAUDE.md §1: key a refusal assertion on the REASON, never on the status).'
        );
    }

    /** @return array<string, array{0: mixed}> */
    public static function modesThatRefuseTheCapture(): array
    {
        return [
            'live, the owner-reserved one' => ['live'],
            'live in upper case' => ['LIVE'],
            'the word a reader would reach for instead' => ['production'],
            'an abbreviation nobody declared' => ['prod'],
            'a setting that exists and is empty' => [''],
            'whitespace alone' => ['   '],
            'no setting row at all' => [null],
            /* `GetValueByName()` returns whatever the column holds; `settings.value` is a text
               column, but a caller of this predicate could hand it anything. */
            'a non-string the column could never hold, refused rather than coerced' => [['sandbox']],
            'a sandbox-shaped word that is not the mode' => ['sandbox-live'],
            'the mode with the word inside it' => ['not-sandbox'],
        ];
    }

    // =============================================================================================
    //  READING PAYPAL'S ANSWER — SUCCESS, FAILURE, AND ALREADY-CAPTURED
    // =============================================================================================

    /**
     * THE SUCCESS SHAPE, and BOTH statuses are required.
     *
     * Orders v2 answers a capture with the ORDER's status and, inside it, the CAPTURE's own. They
     * are not the same fact: an order can read `COMPLETED` while its capture reads `PENDING` (PayPal
     * returns that for a payment held for review), and money has not settled in that case. This is
     * `TapChargeCapture`'s acquirer-approval-versus-capture distinction on a second provider — the
     * one that had the SaaS plan rail activating subscriptions on approvals from which nothing had
     * moved — so both are checked.
     */
    public function test_a_completed_capture_for_the_order_total_is_verified(): void
    {
        $result = PayPalOrderCapture::interpret($this->capturedBody('COMPLETED', 'COMPLETED', '100.00'), '100.00');

        $this->assertSame(PaymentVerificationResult::VERIFIED, $result->outcome,
            'a COMPLETED capture of exactly the order total is the one case in which the money '
            . 'really moved, and it was not accepted. Nothing would ever be captured.');
        $this->assertSame('100.00', $result->capturedAmount);
        $this->assertSame('100.00', $result->expectedAmount);

        $this->assertSame('CAP-FIXTURE-1', PayPalOrderCapture::captureIdOf(
            $this->capturedBody('COMPLETED', 'COMPLETED', '100.00')
        ), 'the capture id is what `PaymentCaptures::refundCapturedPayment(string $capture_id, …)` '
            . 'is keyed on, so a leg that cannot read it back can never grow a refund rail.');
    }

    /** The amounts are compared at this repository's own scale, not by string equality. */
    public function test_a_capture_the_provider_scaled_differently_still_matches(): void
    {
        $result = PayPalOrderCapture::interpret($this->capturedBody('COMPLETED', 'COMPLETED', '100.0'), 100.00);

        $this->assertSame(PaymentVerificationResult::VERIFIED, $result->outcome,
            '`100.0` and `100.00` are the same amount. `OrderTotalReconciler::amountsMatch()` is '
            . 'this repository\'s comparator for exactly this reason; a `===` over the strings '
            . 'would refuse a genuine capture on a formatting difference.');
    }

    /**
     * A CAPTURE FOR THE WRONG AMOUNT IS REJECTED, which is the half that makes enrolling `paypal`
     * in `ENFORCED_PAYMENT_TYPES` meaningful rather than decorative.
     */
    public function test_a_capture_for_another_amount_is_rejected(): void
    {
        $result = PayPalOrderCapture::interpret($this->capturedBody('COMPLETED', 'COMPLETED', '1.00'), '100.00');

        $this->assertSame(PaymentVerificationResult::REJECTED, $result->outcome,
            'a capture of 1.00 was accepted against an order for 100.00.');
        $this->assertSame(PayPalOrderCapture::CAPTURED_AMOUNT_DOES_NOT_MATCH, $result->reason);
        $this->assertSame('1.00', $result->capturedAmount);
    }

    /**
     * ALREADY CAPTURED. PayPal answers a second capture of one order with HTTP 422 and
     * `ORDER_ALREADY_CAPTURED`; `srmklive`'s `doPayPalRequest()` hands a non-2xx back as
     * `['error' => <decoded body>]` (its `throwOnError` is off), and some callers see the body at
     * the top level, so BOTH shapes are read.
     *
     * REJECTED, NOT VERIFIED, AND THAT DIRECTION IS DELIBERATE: this says the money for this PayPal
     * order was taken by an EARLIER return, which already wrote (or was refused for) its own order.
     * Treating it as a fresh success is how one capture pays for two orders.
     */
    #[DataProvider('alreadyCapturedBodies')]
    public function test_an_already_captured_order_is_rejected_and_says_so(array $body): void
    {
        $result = PayPalOrderCapture::interpret($body, '100.00');

        $this->assertSame(PaymentVerificationResult::REJECTED, $result->outcome,
            'an order PayPal says was already captured must refuse: the money for it was taken by '
            . 'an earlier return and must not pay for a second order.');
        $this->assertSame(PayPalOrderCapture::ORDER_ALREADY_CAPTURED, $result->reason,
            'and it must be distinguishable from every other refusal, because this one means the '
            . 'shopper HAS paid — the operator needs to find the first order, not retry.');
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function alreadyCapturedBodies(): array
    {
        $body = [
            'name' => 'UNPROCESSABLE_ENTITY',
            'details' => [['issue' => 'ORDER_ALREADY_CAPTURED', 'description' => 'Order already captured.']],
        ];

        return [
            'as srmklive wraps a non-2xx' => [['error' => $body]],
            'as the raw body' => [$body],
        ];
    }

    /** Anything that is not a readable answer refuses, and the three shapes are kept apart. */
    #[DataProvider('unusableAnswers')]
    public function test_an_unusable_answer_refuses(string $expectedOutcome, string $expectedReason, mixed $answer): void
    {
        $result = PayPalOrderCapture::interpret($answer, '100.00');

        $this->assertSame($expectedOutcome, $result->outcome,
            'default-deny: an answer this code cannot read must never be treated as a capture.');
        $this->assertSame($expectedReason, $result->reason);
        $this->assertFalse($result->isVerified());
    }

    /** @return array<string, array{0: string, 1: string, 2: mixed}> */
    public static function unusableAnswers(): array
    {
        return [
            'a string, which srmklive returns for a non-JSON error body' => [
                PaymentVerificationResult::UNVERIFIABLE,
                PayPalOrderCapture::RESPONSE_IS_NOT_READABLE,
                'Error : something went wrong',
            ],
            'false, the shape a refused transport produces' => [
                PaymentVerificationResult::UNVERIFIABLE,
                PayPalOrderCapture::RESPONSE_IS_NOT_READABLE,
                false,
            ],
            'null' => [
                PaymentVerificationResult::UNVERIFIABLE,
                PayPalOrderCapture::RESPONSE_IS_NOT_READABLE,
                null,
            ],
            'an empty body, which 204 decodes to' => [
                PaymentVerificationResult::UNVERIFIABLE,
                PayPalOrderCapture::RESPONSE_CARRIES_NO_STATUS,
                [],
            ],
            'an error envelope that is not already-captured' => [
                PaymentVerificationResult::UNVERIFIABLE,
                PayPalOrderCapture::PROVIDER_REFUSED_THE_CAPTURE,
                ['error' => ['name' => 'INTERNAL_SERVER_ERROR']],
            ],
            'a status that is not a string' => [
                PaymentVerificationResult::UNVERIFIABLE,
                PayPalOrderCapture::RESPONSE_CARRIES_NO_STATUS,
                ['status' => ['COMPLETED']],
            ],
            'an order that is not completed' => [
                PaymentVerificationResult::REJECTED,
                PayPalOrderCapture::ORDER_IS_NOT_COMPLETED,
                ['id' => 'x', 'status' => 'VOIDED'],
            ],
            'an order PayPal is still deciding about' => [
                PaymentVerificationResult::REJECTED,
                PayPalOrderCapture::ORDER_IS_NOT_COMPLETED,
                ['id' => 'x', 'status' => 'PAYER_ACTION_REQUIRED'],
            ],
            'a completed order with no capture inside it' => [
                PaymentVerificationResult::UNVERIFIABLE,
                PayPalOrderCapture::CAPTURE_AMOUNT_NOT_FOUND,
                ['id' => 'x', 'status' => 'COMPLETED'],
            ],
            'a completed order whose capture is still pending review' => [
                PaymentVerificationResult::REJECTED,
                PayPalOrderCapture::CAPTURE_IS_NOT_COMPLETED,
                [
                    'id' => 'x',
                    'status' => 'COMPLETED',
                    'purchase_units' => [[
                        'payments' => ['captures' => [[
                            'id' => 'CAP-PENDING',
                            'status' => 'PENDING',
                            'amount' => ['currency_code' => 'USD', 'value' => '100.00'],
                        ]]],
                    ]],
                ],
            ],
            'a completed capture with an unreadable amount' => [
                PaymentVerificationResult::UNVERIFIABLE,
                PayPalOrderCapture::CAPTURE_AMOUNT_NOT_FOUND,
                [
                    'id' => 'x',
                    'status' => 'COMPLETED',
                    'purchase_units' => [[
                        'payments' => ['captures' => [[
                            'id' => 'CAP-NO-AMOUNT',
                            'status' => 'COMPLETED',
                            'amount' => ['currency_code' => 'USD'],
                        ]]],
                    ]],
                ],
            ],
        ];
    }

    /**
     * A ZERO OR ABSENT EXPECTED TOTAL IS NOT SOMETHING TO VERIFY AGAINST.
     *
     * `GuardsGatewayReturn::serverPayableAmount()` already answers null for a non-positive stored
     * total, and a comparison against nothing would be satisfied by a capture of nothing.
     */
    #[DataProvider('unusableExpectedTotals')]
    public function test_there_is_nothing_to_verify_against_without_a_server_total(mixed $expected): void
    {
        $result = PayPalOrderCapture::interpret(
            $this->capturedBody('COMPLETED', 'COMPLETED', '100.00'),
            $expected
        );

        $this->assertSame(PaymentVerificationResult::UNVERIFIABLE, $result->outcome,
            'with no server-priced total there is nothing for the captured amount to be checked '
            . 'against, and "it matched" would be a statement about two unknowns.');
        $this->assertSame(PayPalOrderCapture::NO_SERVER_TOTAL_TO_VERIFY, $result->reason);
    }

    /** @return array<string, array{0: mixed}> */
    public static function unusableExpectedTotals(): array
    {
        return [
            'null' => [null],
            'empty' => [''],
            'zero' => [0],
            'negative' => [-10.00],
            'not a number' => ['one hundred'],
        ];
    }

    /**
     * THE CURRENCY IS DELIBERATELY NOT COMPARED, and this records the reason so the omission is not
     * read as an oversight the next time somebody audits this file.
     *
     * `processPayPal()` sends the store's `CURRENCY_NAME` SETTING as the order's `currency_code`. A
     * merchant who edits that setting between a shopper leaving for PayPal and coming back would
     * have a GENUINE capture refused by an equality on it — the same reasoning the `benefit` arm
     * records for the same field. The amount is what a tampered return would have to change, and
     * the amount IS compared.
     */
    public function test_a_capture_in_another_currency_is_still_judged_on_its_amount(): void
    {
        $result = PayPalOrderCapture::interpret(
            $this->capturedBody('COMPLETED', 'COMPLETED', '100.00', 'EUR'),
            '100.00'
        );

        $this->assertSame(PaymentVerificationResult::VERIFIED, $result->outcome,
            'if this has gone red somebody has added a currency comparison. That is a defensible '
            . 'change, but it refuses real payments for a store that renamed its currency setting '
            . 'mid-checkout, so it belongs with a measurement rather than as a side effect.');
    }

    /**
     * A capture body as Orders v2 returns one.
     *
     * @return array<string, mixed>
     */
    private function capturedBody(
        string $orderStatus,
        string $captureStatus,
        string $value,
        string $currency = 'USD'
    ): array {
        return [
            'id' => 'ORDER-FIXTURE-1',
            'status' => $orderStatus,
            'purchase_units' => [[
                'payments' => [
                    'captures' => [[
                        'id' => 'CAP-FIXTURE-1',
                        'status' => $captureStatus,
                        'amount' => ['currency_code' => $currency, 'value' => $value],
                    ]],
                ],
            ]],
        ];
    }
}
