<?php

namespace Tests\Unit\Payments;

use App\Support\Payments\TapChargeCapture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * ONE CAPTURE PREDICATE FOR EVERY TAP-BACKED RAIL — owner decision `J4` (`P5-FIN-6`, `GAP-138`).
 * =================================================================================================
 *
 * THE OWNER'S WORDS, which are the authority here:
 *
 *   > *"Adopt the provider's documented captured-payment state as the shared capture predicate. Use
 *   > CAPTURED where confirmed by the provider contract and regression evidence. Preserve legitimate
 *   > payments."*
 *
 * WHAT WAS MEASURED BEFORE THIS LANDED. Two predicates asked the same question of the **same
 * provider object** and disagreed:
 *
 *   * `BenefitPaymentController::call_back()` (the SaaS plan rail) gated on
 *     `$data->gateway->response->code == '00'` — the ACQUIRER's response code.
 *   * `PaymentController`'s storefront benefit branch and `TapPaymnetController::planGetTapStatus()`
 *     gated on `status === 'CAPTURED'` — Tap's own charge status.
 *
 * Both read `GET api.tap.company/v2/charges/{id}`, so the divergence was not two contracts; it was
 * two readings of one body. `PaymentController`'s own docblock recorded it and refused to resolve
 * it: *"deciding which of the two predicates every Benefit rail should share is a money-path
 * question for the owner, not a side effect of adding a missing check."* `J4` is the owner
 * answering it.
 *
 * WHY `CAPTURED` AND NOT `'00'`, and this is a dominance rather than a trade-off. `'00'` is an
 * acquirer approval — it is also what an AUTHORISED-but-not-captured charge carries, so it admits a
 * charge from which no money has moved. `CAPTURED` is Tap's own statement that it did. Every charge
 * that is `CAPTURED` was also approved, so moving to `CAPTURED` can only tighten: it cannot exclude
 * a payment `'00'` would have accepted *and* that really settled. That is why the ruling's third
 * sentence — *"preserve legitimate payments"* — is satisfied by the tighter predicate rather than
 * threatened by it.
 *
 * WHAT THIS FILE PINS, IN BOTH DIRECTIONS.
 *
 *   1. **The predicate itself**, driven over every charge shape this repository can receive from
 *      `App\Package\Payment::getCharge()` and from `call_back()`'s own `json_decode()` — including
 *      the three that used to raise rather than refuse.
 *   2. **The adoption**, as a comment-stripped census over the three rails. A shared predicate that
 *      one rail does not call is not shared, and `GAP-138`'s whole history is of a rule stated in a
 *      docblock and implemented in one place.
 *   3. **The absence of the predicate it replaced** on the plan rail, so a revert says so.
 *
 * WHY THE ADOPTION HALF IS A SOURCE CENSUS AND NOT A DRIVEN REQUEST, said plainly so the pass is
 * not over-read. `BenefitPaymentController::call_back()` builds `new Client()` INSIDE the method and
 * `App\Package\Payment::getCharge()` is a raw `curl_init()`, so neither `Http::fake()` nor a
 * container binding can intercept them — the same seam gap `GatewayCallbackDestinationTest` and
 * `PlanActivationReplayGuardTest` both record, the latter after twelve of its own cases passed
 * against unguarded code by measuring the network failure. A case that drove the Benefit return here
 * would be measuring an outbound cURL that cannot leave this container. The behaviour therefore
 * lives in the predicate, which IS driven, and the wiring is asserted structurally.
 */
class SharedCapturePredicateTest extends TestCase
{
    use StripsSourceComments;

    /** A Tap charge body, as `json_decode()` hands it to both rails. */
    private function charge(array $fields): object
    {
        return json_decode((string) json_encode($fields));
    }

    /**
     * THE ONE STATE THAT MEANS MONEY MOVED.
     */
    #[Test]
    public function test_a_captured_charge_is_the_only_shape_that_passes(): void
    {
        $this->assertTrue(
            TapChargeCapture::isCaptured($this->charge(['id' => 'chg_1', 'status' => 'CAPTURED'])),
            'a charge Tap reports as CAPTURED must pass the shared predicate, or no legitimate '
            . 'payment can settle on any rail'
        );
    }

    /**
     * EVERY OTHER SHAPE REFUSES, AND THE THREE THAT USED TO RAISE ARE THE POINT.
     *
     * `false` is `getCharge()`'s own answer for a null id; a body with no `status` is what Tap
     * answers when it reports `errors[]`; and `gateway->response->code` was read off a body with no
     * `gateway` key at all, which raises inside the handler's `try` and reaches the shopper as the
     * handler's catch-all rather than as a refusal. A predicate that answers `false` for all three
     * is the fail-closed direction.
     */
    public static function refusedShapes(): array
    {
        /*
         * `$decode` SAYS WHETHER THE VALUE IS A CHARGE BODY OR THE RAW THING ITSELF, AND THE FIRST
         * VERSION OF THIS PROVIDER HAD NO SUCH FLAG — WHICH COST A REAL FALSE READING.
         *
         * It decoded every array into an object, so the case written to prove that an ARRAY is
         * refused was handed an OBJECT with `status => CAPTURED` and asserted that a capture
         * refuses. It failed, correctly, against a correct predicate: the harness had converted the
         * input out from under the case. That is CLAUDE.md's "the test cannot tell the two readings
         * apart" in its purest form — the fixture made the two shapes one shape.
         */
        return [
            'getCharge() answered false for a null id' => [false, false],
            'no charge at all'                         => [null, false],
            'a string where an object was expected'    => ['CAPTURED', false],
            'an array, not an object'                  => [['status' => 'CAPTURED'], false],
            'a body carrying no status'                 => [['id' => 'chg_1'], true],
            'authorised but not captured'               => [['status' => 'AUTHORIZED'], true],
            'initiated'                                 => [['status' => 'INITIATED'], true],
            'declined'                                  => [['status' => 'DECLINED'], true],
            'failed'                                    => [['status' => 'FAILED'], true],
            'voided after capture'                      => [['status' => 'VOID'], true],
            'the acquirer approval, which is NOT a capture' => [['gateway' => ['response' => ['code' => '00']]], true],
            'lower case is a different string'          => [['status' => 'captured'], true],
            'padded is a different string'              => [['status' => ' CAPTURED'], true],
            'a null status'                             => [['status' => null], true],
            'a true status'                             => [['status' => true], true],
        ];
    }

    #[DataProvider('refusedShapes')]
    #[Test]
    public function test_everything_that_is_not_a_capture_refuses($shape, bool $decode): void
    {
        $charge = $decode ? $this->charge($shape) : $shape;

        $this->assertFalse(
            TapChargeCapture::isCaptured($charge),
            'the shared predicate admitted a charge that is not CAPTURED'
        );
    }

    /**
     * THE STATUS IS READABLE FOR THE LOG WITHOUT BEING READABLE AS A DECISION.
     *
     * `J63`'s sibling rule: an operator needs to know WHICH state refused, and reading it must not
     * raise on a shape that carries none.
     */
    #[Test]
    public function test_the_status_can_be_read_for_an_operator_log_without_raising(): void
    {
        $this->assertSame('AUTHORIZED', TapChargeCapture::statusOf($this->charge(['status' => 'AUTHORIZED'])));
        $this->assertNull(TapChargeCapture::statusOf($this->charge(['id' => 'chg_1'])));
        $this->assertNull(TapChargeCapture::statusOf(false));
        $this->assertNull(TapChargeCapture::statusOf(null));
    }

    /**
     * THE RAILS THAT MUST SHARE IT, with the method whose gate is being asserted.
     *
     * Keyed on the METHOD and not on a line, which is this project's standing convention: a
     * docblock in `PaymentController` cited four lines and went stale ten times, once by the edit
     * that corrected it.
     */
    public static function railsThatShareThePredicate(): array
    {
        return [
            'Benefit, SaaS plan rail'      => ['app/Http/Controllers/BenefitPaymentController.php', 'call_back'],
            'Tap, SaaS plan rail'          => ['app/Http/Controllers/TapPaymnetController.php', 'planGetTapStatus'],
            'Benefit, storefront rail'     => ['app/Http/Controllers/PaymentController.php', 'getProductStatus'],
        ];
    }

    #[DataProvider('railsThatShareThePredicate')]
    #[Test]
    public function test_every_tap_backed_rail_resolves_its_capture_through_the_shared_predicate(
        string $file,
        string $method
    ): void {
        $code = $this->sourceWithoutComments($file);

        $this->assertStringContainsString(
            $method . '(',
            $code,
            $file . ': ' . $method . '() is gone or renamed -- re-read this test rather than deleting it'
        );

        $this->assertStringContainsString(
            'TapChargeCapture::',
            $code,
            $file . ': this rail decides a Tap capture without the shared predicate, so `J4`\'s '
            . '"one shared predicate" is a label rather than a fact'
        );
    }

    /**
     * AND THE PREDICATE IT REPLACED IS GONE FROM THE PLAN RAIL.
     *
     * This is the assertion a revert fails. Without it the census above passes on a rail that calls
     * the shared predicate *and* keeps the acquirer code as a second, looser gate -- which is two
     * predicates again, with the looser one still able to admit an uncaptured charge.
     */
    #[Test]
    public function test_the_acquirer_response_code_no_longer_decides_a_benefit_plan_activation(): void
    {
        $code = $this->sourceWithoutComments('app/Http/Controllers/BenefitPaymentController.php');

        $this->assertStringNotContainsString(
            'gateway->response->code',
            $code,
            'the Benefit plan rail still reads the ACQUIRER response code. `J4` adopts Tap\'s own '
            . 'CAPTURED state as the shared predicate; an approval code is not a capture.'
        );

        $this->assertStringNotContainsString(
            "== '00'",
            $code,
            'the Benefit plan rail still gates on the acquirer approval code'
        );
    }
}
