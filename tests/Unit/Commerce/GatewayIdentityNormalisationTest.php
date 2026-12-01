<?php

namespace Tests\Unit\Commerce;

use App\Http\Controllers\Concerns\GuardsGatewayReturn;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * `B2` OF THE FOURTH INDEPENDENT FINANCIAL REVIEW — THE PAYMENT IDENTITY IS NORMALISED BY THE
 * GUARD, NOT BY A MIDDLEWARE THE GUARD DOES NOT OWN.
 * =================================================================================================
 *
 * WHY THIS FILE EXISTS AND WHY IT IS A UNIT TEST. The review predicted that a form feed on
 * `cpm_trans_id` would key the durable claim on a different value and let a fresh checkout replay
 * an old payment. **MEASURED, the prediction was refuted end to end:** all five padded respellings
 * (leading and trailing form feed, trailing NBSP, trailing ZWSP, leading BOM) were already refused
 * through the real cinetpay route.
 *
 * THE REASON IS NOT THE GUARD. Laravel's `TrimStrings` is GLOBAL middleware — index 5 of the
 * kernel's global stack, measured — and `Str::trim()` strips `\s` plus `Str::INVISIBLE_CHARACTERS`
 * from both ends, recursing into arrays so that khalti's nested `payload.token` is normalised too.
 * So the end-to-end cases passed for a reason OUTSIDE the control under test, which is one of the
 * four ways this project records a test passing for the wrong reason.
 *
 * That is not a safe place to leave a money control. `TrimStrings` can be removed from
 * `bootstrap/app.php`, skipped wholesale with `TrimStrings::skipWhen()`, or exempted per attribute
 * with `TrimStrings::except()` — the last of which already carries three names. Any of those would
 * silently reopen the bypass, and every test that covered it drove the full middleware stack, so
 * none of them would have said so.
 *
 * SO THE GUARD NORMALISES THE IDENTITY ITSELF, and this file drives
 * `GuardsGatewayReturn::gatewayTransactionIdentity()` on a `Request` built in memory — no kernel,
 * no middleware — so what is measured is the guard's own answer.
 */
class GatewayIdentityNormalisationTest extends TestCase
{
    /** The trait, with its two private readers exposed. Nothing else is touched. */
    private function guard(): object
    {
        return new class
        {
            use GuardsGatewayReturn;

            /** @return array{reference: string|null, unusable: bool} */
            public function identity(Request $request, string $gateway): array
            {
                return $this->gatewayTransactionIdentity($request, $gateway);
            }

            public function reference(Request $request, string $gateway): ?string
            {
                return $this->gatewayTransactionReference($request, $gateway);
            }

            /** A trait constant cannot be read as `Trait::CONST` (PHP 8.2), only through a user. */
            public function multiRailLabel(): string
            {
                return self::MULTI_RAIL_RETURN;
            }
        };
    }

    /** A request carrying exactly these inputs, with NO middleware anywhere near it. */
    private function request(array $input): Request
    {
        return Request::create('/x', 'POST', $input);
    }

    // ---------------------------------------------------------------------------------------------
    // the padding
    // ---------------------------------------------------------------------------------------------

    /**
     * @return array<string, array{0: string}>
     */
    public static function padding(): array
    {
        return [
            'a space' => [' '],
            'a tab' => ["\t"],
            'a newline' => ["\n"],
            'a carriage return' => ["\r"],
            'a NUL' => ["\0"],
            'a vertical tab' => ["\x0B"],
            'a FORM FEED — the one PHP\'s trim() default misses' => ["\x0C"],
            'a non-breaking space' => ["\u{00A0}"],
            'a soft hyphen' => ["\u{00AD}"],
            'a zero-width space' => ["\u{200B}"],
            'a zero-width non-joiner' => ["\u{200C}"],
            'a left-to-right mark' => ["\u{200E}"],
            'a narrow no-break space' => ["\u{202F}"],
            'a word joiner' => ["\u{2060}"],
            'an ideographic space' => ["\u{3000}"],
            'a byte-order mark' => ["\u{FEFF}"],
        ];
    }

    /**
     * Leading, trailing and both — because a one-sided pattern reads clean against a trailing-only
     * fixture, and the attacker chooses the side.
     */
    #[DataProvider('padding')]
    public function test_padding_on_either_end_names_the_same_payment(string $pad): void
    {
        $guard = $this->guard();

        foreach ([
            'trailing' => 'cinetpay-txn-fixed' . $pad,
            'leading' => $pad . 'cinetpay-txn-fixed',
            'both ends' => $pad . 'cinetpay-txn-fixed' . $pad,
            'doubled' => 'cinetpay-txn-fixed' . $pad . $pad,
        ] as $where => $value) {
            $identity = $guard->identity($this->request(['cpm_trans_id' => $value]), 'cinetpay');

            $this->assertSame('cinetpay-txn-fixed', $identity['reference'],
                "{$where} padding changed which payment the identity names, so the durable unique "
                . 'key and the cache key both key on an attacker-chosen respelling and a replay of '
                . 'this capture meets nothing.');
            $this->assertFalse($identity['unusable']);
        }
    }

    /** Interior characters are part of the value: stripping one would name a DIFFERENT payment. */
    public function test_an_interior_character_is_not_padding(): void
    {
        $identity = $this->guard()->identity(
            $this->request(['cpm_trans_id' => "cinetpay\u{200B}txn"]),
            'cinetpay'
        );

        $this->assertSame("cinetpay\u{200B}txn", $identity['reference'],
            'an interior character was stripped. The stored value is SHOWN to the merchant on the '
            . 'reconciliation screen and must stay what the gateway sent minus padding, or the '
            . 'screen cannot be reconciled against the gateway\'s own dashboard.');
    }

    /**
     * THE PADDING CLASS IS A COPY OF LARAVEL'S, SO THIS IS THE RATCHET THAT SAYS WHEN THE COPY
     * DRIFTS. It is copied rather than referenced because `Str::INVISIBLE_CHARACTERS` is not part
     * of the framework's documented API, and a rename would then be a FATAL on a payment path
     * instead of a red test. Both directions: every character Laravel calls invisible must be
     * stripped, and the guard may be wider (it adds the C0 controls and `\x7F`) but never narrower.
     */
    public function test_the_padding_class_still_covers_laravels_own(): void
    {
        $this->assertTrue(defined(Str::class . '::INVISIBLE_CHARACTERS'),
            'Laravel no longer exposes Str::INVISIBLE_CHARACTERS, so this ratchet cannot compare '
            . 'against it. Read TrimStrings/Str::trim and re-derive the guard\'s own class before '
            . 'deleting this assertion.');

        $guard = $this->guard();

        preg_match_all('/\\\\x\{([0-9A-Fa-f]+)\}/', Str::INVISIBLE_CHARACTERS, $matches);

        $this->assertNotEmpty($matches[1], 'the framework constant could not be parsed, so nothing is compared.');

        foreach ($matches[1] as $hex) {
            $character = mb_chr((int) hexdec($hex), 'UTF-8');

            $identity = $guard->identity(
                $this->request(['cpm_trans_id' => 'ref' . $character]),
                'cinetpay'
            );

            $this->assertSame('ref', $identity['reference'],
                'U+' . strtoupper($hex) . ' is in Str::INVISIBLE_CHARACTERS and the guard does not '
                . 'strip it, so the framework has learned an invisible character the payment '
                . 'identity has not. Add it to GuardsGatewayReturn::IDENTITY_PADDING.');
        }
    }

    // ---------------------------------------------------------------------------------------------
    // the three-valued answer
    // ---------------------------------------------------------------------------------------------

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function unusableValues(): array
    {
        return [
            'an array' => [['cinetpay-txn-fixed']],
            'a nested array' => [[['x']]],
            'a bool' => [true],
            /*
             * AN EMPTY STRING AND A PADDING-ONLY VALUE ARE NOT HERE. Refusing them was measured
             * WRONG by `BenefitChargeClaimTest::test_a_blank_charge_id_is_treated_as_absent` --
             * "twenty-odd rails reach this handler without a `tap_id`", and a blank is what they
             * send. They are ABSENT, asserted below.
             */
        ];
    }

    /**
     * A FIELD THAT IS PRESENT AND UNUSABLE IS NOT "NO IDENTITY". Reading it as "no identity" let
     * the claim fall back to the checkout nonce, which a FRESH checkout supplies afresh — so
     * `cpm_trans_id[]=x` turned the payment key off for the attacker's own replay.
     *
     * @param  mixed  $value
     */
    #[DataProvider('unusableValues')]
    public function test_a_present_but_unusable_field_is_unusable_and_not_absent($value): void
    {
        $identity = $this->guard()->identity($this->request(['cpm_trans_id' => $value]), 'cinetpay');

        $this->assertNull($identity['reference']);
        $this->assertTrue($identity['unusable'],
            'a present but unusable payment identity reported as "no identity", which is the '
            . 'answer that lets the claim rest on a fresh checkout nonce alone.');
    }

    /**
     * MALFORMED UTF-8 IS UNUSABLE TOO. Found by `N5` of
     * `tests/Support/bin/mutate-b2-identity-and-finding4.py`, which made the normaliser fall back
     * to a byte `trim()` on a subject `preg_replace` refuses and SURVIVED: such a value cannot be
     * stored in the `utf8mb4` column the key lives in, so on MariaDB (production) the insert
     * raises a `QueryException` that `GatewayReference::claimState()` classifies as
     * `CLAIM_UNPROTECTED_STORE_FAULT` and FAILS OPEN -- the same hole by another door, reachable
     * by a caller who chooses the bytes.
     *
     * NOT A DATA SET, deliberately: PHPUnit prints a failing case's argument, and raw `\xFF` bytes
     * in that output break the mutation runner's own UTF-8 decode of the child process. The bytes
     * are built here and never interpolated into a message.
     */
    public function test_a_malformed_utf8_reference_is_unusable(): void
    {
        $identity = $this->guard()->identity(
            $this->request(['cpm_trans_id' => "ref\xFF\xFEerence"]),
            'cinetpay'
        );

        /* assertTrue, not assertNull: a failing assertNull PRINTS the actual value, and raw \xFF
           bytes in PHPUnit's output break the mutation runner's UTF-8 decode of the child
           process. The bytes never leave this method. */
        $this->assertTrue($identity['reference'] === null,
            'a reference carrying bytes that are not valid UTF-8 was keyed on. It cannot round-trip '
            . 'through the utf8mb4 column the durable key lives in, and on MariaDB the insert '
            . 'fails open as CLAIM_UNPROTECTED_STORE_FAULT.');
        $this->assertTrue($identity['unusable'] === false,
            'malformed UTF-8 REFUSED the return. Degrading to "no reference" already closes the '
            . 'store-fault door -- no key is taken, so the bytes never reach the insert -- and '
            . 'refusing would refuse a delivery on a rail that legitimately sends no reference.');
    }

    /**
     * AN ABSENT FIELD IS *NOT* UNUSABLE, AND THAT IS A DISPOSITION WITH A MEASUREMENT BEHIND IT.
     *
     * The review's root cause reads "the field is absent or oddly typed", and refusing on absence
     * was implemented first. It was withdrawn for a reason the suite found:
     * `self::MULTI_RAIL_RETURN` is a RAIL, not a gateway -- `PaymentController::getProductStatus()`
     * claims under the one label `storefront-return` and serves PhonePe, toyyibpay, Tap and
     * benefit, and only the last two carry `tap_id`. Refusing on absence would have refused
     * **every PhonePe and toyyibpay payment in production**.
     *
     * So absence keeps today's answer -- no reference, claim on the nonce -- and the bypass that
     * leaves open is PINNED, not hidden, by
     * `GatewayReturnDurableClaimTest::test_pin_a_fresh_checkout_that_omits_the_payment_identity_is_still_admitted`.
     *
     * THE LINE IS PRESENCE, NOT EMPTINESS: a field that is THERE must be usable, because
     * `cpm_trans_id=` and `cpm_trans_id[]=x` are deliveries a gateway does not make.
     */
    public function test_an_absent_field_is_not_unusable_because_one_rail_serves_many_payment_types(): void
    {
        $guard = $this->guard();

        foreach (['cinetpay', 'khalti', $guard->multiRailLabel()] as $gateway) {
            $identity = $guard->identity($this->request([]), $gateway);

            $this->assertNull($identity['reference'], $gateway . ': an absent field produced a reference.');
            $this->assertFalse($identity['unusable'],
                $gateway . ': an ABSENT reference field was reported unusable, which refuses the '
                . 'return. On the shared `storefront-return` rail that refuses every PhonePe and '
                . 'toyyibpay payment, because only Tap and benefit carry `tap_id`.');
        }
    }

    /**
     * A BLANK FIELD IS ABSENT TOO, AND A REFUSAL HERE WAS MEASURED WRONG.
     *
     * The first version of this fix refused a present-but-empty reference on the argument that
     * `cpm_trans_id=` is the omission bypass under another spelling. It is -- and refusing it
     * reddened `BenefitChargeClaimTest::test_a_blank_charge_id_is_treated_as_absent`, whose own
     * docblock says "twenty-odd rails reach this handler without a `tap_id`". A blank is what
     * those rails send on the shared `storefront-return` label, so refusing it refuses live
     * PhonePe and toyyibpay payments.
     *
     * A blank mints NO KEY either, which that test had already pinned for the absent case: an
     * empty reference shared by every rail would make the platform refuse its own second order.
     *
     * The omission bypass -- in either spelling -- is therefore left open and PINNED, not closed.
     */
    public function test_a_blank_field_is_treated_as_absent_and_not_as_a_refusal(): void
    {
        $guard = $this->guard();

        foreach (['', '   ', "\x0C\u{200B} "] as $blank) {
            foreach (['cinetpay', $guard->multiRailLabel()] as $gateway) {
                $identity = $guard->identity($this->request(['cpm_trans_id' => $blank, 'tap_id' => $blank]), $gateway);

                $this->assertNull($identity['reference'],
                    $gateway . ': a blank reference minted a key. Every rail on the shared return '
                    . 'that carries no reference would then share one key and the platform would '
                    . 'refuse its own second order.');
                $this->assertFalse($identity['unusable'],
                    $gateway . ': a BLANK reference field refused the return. Twenty-odd rails '
                    . 'reach the shared return without one; a blank is what they send.');
            }
        }
    }

    /**
     * THE OTHER DIRECTION, and it is the one that would break live payments if it were wrong: a
     * gateway that sends NO transaction identifier expects none, so nothing about its return is
     * unusable and it keys on the checkout nonce exactly as it always has.
     *
     * The list is the five of the eight guarded returns that supply nothing — four that the
     * durable claim covers plus `nmi`, which it does not.
     *
     * @return array<string, array{0: string}>
     */
    public static function gatewaysThatSendNoReference(): array
    {
        return [
            'authorizenet' => ['authorizenet'],
            'easebuzz' => ['easebuzz'],
            'paiementpro' => ['paiementpro'],
            'payu' => ['payu'],
            'nmi' => ['nmi'],
        ];
    }

    #[DataProvider('gatewaysThatSendNoReference')]
    public function test_a_gateway_that_sends_no_reference_is_not_refused_for_lacking_one(string $gateway): void
    {
        $identity = $this->guard()->identity($this->request([]), $gateway);

        $this->assertNull($identity['reference']);
        $this->assertFalse($identity['unusable'],
            "{$gateway} reads no transaction identifier from its return at all, so a delivery "
            . 'without one must NOT be refused — that would refuse every payment on this gateway. '
            . 'The refusal is only for the three that do send one.');
    }

    /** Khalti's is nested, which is the half a non-recursing normaliser would miss. */
    public function test_khaltis_nested_token_is_normalised_too(): void
    {
        $identity = $this->guard()->identity(
            $this->request(['payload' => ['token' => "khalti-token-fixed\x0C"]]),
            'khalti'
        );

        $this->assertSame('khalti-token-fixed', $identity['reference']);
        $this->assertFalse($identity['unusable']);
    }

    /** A non-array payload carries no token, which is the pre-existing reading and is preserved. */
    public function test_a_khalti_payload_that_is_not_an_array_carries_no_token(): void
    {
        $identity = $this->guard()->identity(
            $this->request(['payload' => 'khalti-token-fixed']),
            'khalti'
        );

        $this->assertNull($identity['reference']);
        $this->assertTrue($identity['unusable'],
            'khalti sends its token inside `payload`, so a scalar `payload` is a delivery whose '
            . 'identity cannot be read — unusable, not absent.');
    }

    /** An integer reference is a legitimate shape and must survive. */
    public function test_an_integer_reference_is_usable(): void
    {
        $identity = $this->guard()->identity($this->request(['cpm_trans_id' => 1234567]), 'cinetpay');

        $this->assertSame('1234567', $identity['reference']);
        $this->assertFalse($identity['unusable']);
    }

    /**
     * The accessor the censuses and three docblocks name still answers the reference and nothing
     * else, so the three-valued read did not change what any existing caller sees.
     */
    public function test_the_accessor_still_answers_only_the_reference(): void
    {
        $guard = $this->guard();

        $this->assertSame('cinetpay-txn-fixed',
            $guard->reference($this->request(['cpm_trans_id' => "  cinetpay-txn-fixed\x0C"]), 'cinetpay'));
        $this->assertNull($guard->reference($this->request(['cpm_trans_id' => ['x']]), 'cinetpay'));
        $this->assertNull($guard->reference($this->request([]), 'paiementpro'));
    }
}
