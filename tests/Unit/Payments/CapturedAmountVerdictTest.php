<?php

namespace Tests\Unit\Payments;

use App\Services\PlanPurchaseIntent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * WHAT A CAPTURED AMOUNT IS, MEASURED AGAINST THE SERVER-OWNED PAYABLE — owner decision `J23`.
 * =================================================================================================
 *
 * THE OWNER'S WORDS, verbatim, because every branch below is one clause of them:
 *
 *   > *"Bind provider-confirmed payments to the intended plan, merchant, currency and server-owned
 *   > payable amount. **Underpayments must never activate a higher entitlement. Unexpected
 *   > overpayments must be recorded and reconciled rather than silently activating an unmatched
 *   > entitlement.** Use provider-correct currency precision. **Do not invent an arbitrary
 *   > tolerance.**"*
 *
 * THE RULING OVERRULED A TOLERANCE, SO THERE IS NO EPSILON HERE AND THERE IS NO `round()`. The
 * comparison is `PlanPurchaseIntent`'s existing exact scaled-integer one — strings, scale 4, no
 * float and no `bcmath` (which is not installed here, not declared in `composer.json` and absent
 * from CI's extension list, so a `bccomp` would fatal rather than compare). A value carrying
 * non-zero precision beyond the scale is REFUSED rather than truncated, which is already that
 * comparator's rule and is what makes "no tolerance" implementable at all.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * WHY THE DIRECTION MATTERS, AND WHY A BOOLEAN COULD NOT CARRY THIS RULING
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * The owner asked for **two different handlings of a mismatch**, so "equal or not" is not enough:
 *
 * | the charge | the owner's instruction | what the caller does with this verdict |
 * |---|---|---|
 * | below the payable | *"must never activate a higher entitlement"* | refuse, TERMINALLY — the cause cannot change |
 * | above the payable | *"recorded and reconciled rather than silently activating"* | refuse, RECOVERABLY — a person settles it |
 * | equal | activate | proceed |
 *
 * The terminal/recoverable split is not invented here either: `PlanPurchaseIntent::REFUSED_RECOVERABLE`
 * already records the rule — terminal *"is right for a refusal whose cause cannot change -- a
 * cheaper amount, a stranger's reference -- and wrong for one whose cause is a platform setting,
 * because it destroys a payment the provider has already captured instead of parking it for a
 * human."* An underpayment is the first; an overpayment is nearer the second.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * AND THE FOURTH VERDICT IS WHERE `J5` STOPS THIS, STATED AS A VALUE RATHER THAN GUESSED PAST
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * > `J5`: *"Obtain the required schema and amount-unit facts through an authorized operator. **Do
 * > not guess BHD precision or stored amount units.** Continue unrelated implementation."*
 *
 * A provider that reports a captured amount in **minor units** reports `payable × 10^exponent`, and
 * the exponent is a per-currency fact this repository cannot establish for this provider — BHD, KWD,
 * OMR and JOD carry **three** decimals and are all on the platform's own supported list for this
 * rail, while most carry two. So a reported figure that is exactly 100 or 1000 times the payable is
 * **not** classified as an overpayment and is **not** accepted as a match: it is
 * `AMOUNT_SCALE_UNRESOLVED`, which activates nothing and records WHICH fact is missing.
 *
 * Guessing either way moves money. Treating it as a match would accept a figure nobody has verified
 * is the same money; treating it as an overpayment would file a unit-reporting question as a
 * payment anomaly and bury it. Both are refusals that activate nothing, so the behavioural cost of
 * the distinction is zero and the whole value of it is in the RECORD a person reads.
 *
 * **THE AMBIGUITY IS REAL AND IS NAMED RATHER THAN HIDDEN:** a genuine overpayment of exactly 100×
 * is indistinguishable from a minor-unit report of the correct amount. Both answer
 * `AMOUNT_SCALE_UNRESOLVED` and both are refused recoverably, so no entitlement turns on which it
 * is; the reason text names both readings so the person reconciling it is not told a guess.
 */
class CapturedAmountVerdictTest extends TestCase
{
    /**
     * `[payable, reported, verdict]`.
     */
    public static function captures(): array
    {
        return [
            // ---- equal, including across trailing zeros and the comparator's own scale ----------
            'exactly equal'                       => ['499.0000', '499', PlanPurchaseIntent::AMOUNT_MATCHES],
            'equal with trailing zeros'           => ['499.00', '499.0000', PlanPurchaseIntent::AMOUNT_MATCHES],
            'equal at two decimals'               => ['10.50', '10.50', PlanPurchaseIntent::AMOUNT_MATCHES],
            'equal at THREE decimals -- BHD'      => ['10.123', '10.123', PlanPurchaseIntent::AMOUNT_MATCHES],
            'equal at four decimals'              => ['10.1234', '10.1234', PlanPurchaseIntent::AMOUNT_MATCHES],
            'both zero'                           => ['0', '0.0000', PlanPurchaseIntent::AMOUNT_MATCHES],

            // ---- the substitution attack: paid for the cheap plan, named the dear one -----------
            'paid 10 for a 499 plan'              => ['499.00', '10.00', PlanPurchaseIntent::AMOUNT_UNDERPAID],
            'one minor unit short'                => ['10.50', '10.49', PlanPurchaseIntent::AMOUNT_UNDERPAID],
            'one THOUSANDTH short -- BHD'         => ['10.123', '10.122', PlanPurchaseIntent::AMOUNT_UNDERPAID],
            'a tenth of a minor unit short'       => ['10.5000', '10.4999', PlanPurchaseIntent::AMOUNT_UNDERPAID],
            'nothing at all paid'                 => ['499.00', '0', PlanPurchaseIntent::AMOUNT_UNDERPAID],
            'a negative captured amount'          => ['499.00', '-499.00', PlanPurchaseIntent::AMOUNT_UNDERPAID],

            // ---- more money than was asked for -------------------------------------------------
            'one minor unit over'                 => ['10.50', '10.51', PlanPurchaseIntent::AMOUNT_OVERPAID],
            'one THOUSANDTH over -- BHD'          => ['10.123', '10.124', PlanPurchaseIntent::AMOUNT_OVERPAID],
            'twice the payable'                   => ['10.00', '20.00', PlanPurchaseIntent::AMOUNT_OVERPAID],
            'ten times the payable'               => ['10.00', '100.00', PlanPurchaseIntent::AMOUNT_OVERPAID],
            'paid for the dear plan, named cheap' => ['10.00', '499.00', PlanPurchaseIntent::AMOUNT_OVERPAID],

            // ---- J5: the exponent this repository cannot establish ------------------------------
            'a two-decimal minor-unit report'     => ['10.50', '1050', PlanPurchaseIntent::AMOUNT_SCALE_UNRESOLVED],
            'a three-decimal minor-unit report'   => ['10.123', '10123', PlanPurchaseIntent::AMOUNT_SCALE_UNRESOLVED],
            'minor units of a whole amount'       => ['499.00', '49900', PlanPurchaseIntent::AMOUNT_SCALE_UNRESOLVED],
            'minor units at three decimals'       => ['499.00', '499000', PlanPurchaseIntent::AMOUNT_SCALE_UNRESOLVED],

            // ---- nothing can be concluded ------------------------------------------------------
            'the provider sent a word'            => ['499.00', 'CAPTURED', PlanPurchaseIntent::AMOUNT_UNREADABLE],
            'the provider sent nothing'           => ['499.00', '', PlanPurchaseIntent::AMOUNT_UNREADABLE],
            'the provider sent a formatted sum'   => ['499.00', '1,050.00', PlanPurchaseIntent::AMOUNT_UNREADABLE],
            'beyond the comparison scale'         => ['499.00', '499.00001', PlanPurchaseIntent::AMOUNT_UNREADABLE],
            'the payable itself is unreadable'    => ['', '499.00', PlanPurchaseIntent::AMOUNT_UNREADABLE],
        ];
    }

    #[DataProvider('captures')]
    #[Test]
    public function test_a_captured_amount_is_classified_against_the_server_owned_payable(
        string $payable,
        string $reported,
        string $expected
    ): void {
        [$verdict, $reason] = PlanPurchaseIntent::amountVerdict($payable, $reported);

        $this->assertSame(
            $expected,
            $verdict,
            'payable ' . $payable . ' against reported ' . $reported . ': got ' . $verdict
            . ' (' . $reason . ')'
        );
    }

    /**
     * EVERY VERDICT BUT A MATCH CARRIES A REASON, AND A MATCH CARRIES NONE.
     *
     * The reason is what reaches `plan_purchase_intents.failure_reason` and therefore what the
     * person reconciling a captured payment that activated nothing actually reads. A refusal with
     * an empty reason is the shape `PlanPurchaseIntent::REFUSED_RECOVERABLE`'s own docblock records
     * as a regression — *"the row was surfaced by nothing, carried no reason, and was
     * byte-indistinguishable from an abandoned checkout that never paid."*
     *
     * @dataProvider captures
     */
    #[DataProvider('captures')]
    #[Test]
    public function test_every_refusing_verdict_says_why(
        string $payable,
        string $reported,
        string $expected
    ): void {
        [$verdict, $reason] = PlanPurchaseIntent::amountVerdict($payable, $reported);

        if ($verdict === PlanPurchaseIntent::AMOUNT_MATCHES) {
            $this->assertSame('', $reason, 'a match invented a reason');

            return;
        }

        $this->assertNotSame('', $reason, 'a refusing verdict gave no reason to reconcile by');
    }

    /**
     * THE `J5` VERDICT NAMES THE MISSING FACT, which is the whole point of having it.
     *
     * A reason that said only "amount mismatch" would send an operator looking for a fraudulent
     * payment where the real answer is a currency-exponent fact nobody has read yet.
     */
    #[Test]
    public function test_the_unresolved_scale_verdict_names_the_missing_fact(): void
    {
        [$verdict, $reason] = PlanPurchaseIntent::amountVerdict('10.123', '10123');

        $this->assertSame(PlanPurchaseIntent::AMOUNT_SCALE_UNRESOLVED, $verdict);
        $this->assertStringContainsString('J5', $reason,
            'the reason does not name the owner question that blocks it, so a reader cannot tell '
            . 'this refusal from a payment anomaly');
        $this->assertStringContainsString('minor unit', $reason,
            'the reason does not say what is suspected, so it cannot be acted on');
    }

    /**
     * NO TOLERANCE EXISTS, DRIVEN AT THE SMALLEST DIFFERENCE THE COMPARISON CAN SEE.
     *
     * The owner's ruling says *"do not invent an arbitrary tolerance"*, and my own earlier
     * recommendation had proposed a currency-aware one. This is the case that fails if anybody
     * reintroduces it: one ten-thousandth below the payable is an underpayment, not a rounding
     * artefact.
     */
    #[Test]
    public function test_there_is_no_tolerance_at_all(): void
    {
        [$verdict] = PlanPurchaseIntent::amountVerdict('10.0000', '9.9999');
        $this->assertSame(PlanPurchaseIntent::AMOUNT_UNDERPAID, $verdict,
            'a tolerance has been reintroduced; the owner refused one');

        [$verdict] = PlanPurchaseIntent::amountVerdict('10.0000', '10.0001');
        $this->assertSame(PlanPurchaseIntent::AMOUNT_OVERPAID, $verdict,
            'a tolerance has been reintroduced; the owner refused one');
    }

    /**
     * THE VERDICT AGREES WITH THE COMPARATOR THE REST OF THE RAIL USES.
     *
     * `PlanPurchaseIntent::compare()` is what `verifyAndConsume()` decides by, and this verdict only
     * ever runs to CLASSIFY a refusal that comparator has already produced. If the two could
     * disagree about whether two amounts are equal, a purchase could be refused by one and called a
     * match by the other -- so the agreement is asserted rather than assumed, in both directions.
     */
    #[Test]
    public function test_the_verdict_and_the_rails_own_comparator_agree_about_equality(): void
    {
        foreach (self::captures() as $name => [$payable, $reported, $expected]) {
            if ($payable === '') {
                continue; /* `compare()` is given an intent, which always has an amount. */
            }

            $intent = (object) ['currency' => 'USD', 'expected_amount' => $payable];
            [$state] = PlanPurchaseIntent::compare($intent, $reported, 'USD');

            $this->assertSame(
                $expected === PlanPurchaseIntent::AMOUNT_MATCHES,
                $state === PlanPurchaseIntent::VERIFIED,
                $name . ': the verdict and compare() disagree about whether these amounts are equal'
            );
        }
    }
}
