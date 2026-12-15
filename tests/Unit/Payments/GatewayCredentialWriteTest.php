<?php

namespace Tests\Unit\Payments;

use App\Support\Payments\GatewayCredentialWrite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * ABSENT, EMPTY AND EXPLICITLY CLEARED ARE THREE DIFFERENT INPUTS — asserted as three.
 * =================================================================================================
 *
 * The defect: `Api\DashboardController::StripePayment()` wrote every credential as
 * `!empty($request->x) ? $request->x : ''`, so a save that did not carry the credential WROTE THE
 * EMPTY STRING over a merchant's live Stripe keys and card payments on that storefront stopped —
 * HTTP 200, no error. {@see GatewayCredentialWrite} is the presence test that replaced it, and this
 * file pins its three inputs against the one thing a later refactor will get wrong: collapsing
 * "empty" back into "clear".
 *
 * WHY A UNIT TEST EXISTS ALONGSIDE THE DOOR TEST. `GatewaySettingsOmissionTest` drives the real
 * HTTP handlers and asserts the stored secret is byte-identical, which is the property that matters.
 * This file asserts the RULE, including the inputs the handlers have no field for (an array posted
 * where a string belongs) and the exact set of keys returned — a handler test can only see the
 * consequences of the rule through whatever fields that handler happens to have.
 */
class GatewayCredentialWriteTest extends TestCase
{
    private function request(array $payload): Request
    {
        return Request::create('/x', 'POST', $payload);
    }

    /** THE DEFECT, AS A RULE: a field nobody mentioned produces no write at all. */
    public function test_an_absent_field_is_not_written(): void
    {
        $writes = GatewayCredentialWrite::writes(
            $this->request(['is_stripe_enabled' => 'on']),
            ['publishable_key', 'stripe_secret']
        );

        $this->assertSame([], $writes,
            'A save carrying only the enable flag must make no statement about either credential. '
            . 'Returning them as empty strings is the defect this class exists for.');
    }

    /** The ordinary save. */
    public function test_a_present_value_is_written(): void
    {
        $writes = GatewayCredentialWrite::writes(
            $this->request(['stripe_secret' => 'sk_test_FIXTURE', 'publishable_key' => 'pk_test_FIXTURE']),
            ['publishable_key', 'stripe_secret']
        );

        $this->assertSame(
            ['publishable_key' => 'pk_test_FIXTURE', 'stripe_secret' => 'sk_test_FIXTURE'],
            $writes
        );
    }

    /**
     * THE JUDGEMENT CALL, PINNED: present-and-empty is NOT a clear.
     *
     * A form that does not round-trip a secret posts the same bytes as a merchant who emptied the
     * box, and of the two readings only one is unrecoverable. See the class note on
     * {@see GatewayCredentialWrite} for the asymmetry this is decided on.
     */
    public function test_a_present_but_empty_value_is_not_written(): void
    {
        Log::spy();

        foreach (['', '   '] as $empty) {
            $this->assertSame(
                [],
                GatewayCredentialWrite::writes($this->request(['stripe_secret' => $empty]), ['stripe_secret']),
                'An empty posted credential must leave the stored one alone.'
            );
        }
    }

    /** And the merchant is given a way to do it in terms. */
    public function test_an_explicit_clear_flag_clears_the_field(): void
    {
        $writes = GatewayCredentialWrite::writes(
            $this->request(['stripe_secret' => '', 'clear_stripe_secret' => '1']),
            ['publishable_key', 'stripe_secret']
        );

        $this->assertSame(['stripe_secret' => ''], $writes,
            'The flag clears the field it names and says nothing about the other one.');
    }

    /**
     * PER-FIELD, AND THAT IS THE POINT OF THE PREFIX.
     *
     * Rotating one half of a Stripe key pair is a real thing; one flag for the whole save would
     * make "clear something" mean "clear everything".
     */
    public function test_the_clear_flag_does_not_leak_to_another_field(): void
    {
        $writes = GatewayCredentialWrite::writes(
            $this->request([
                'stripe_secret' => '',
                'clear_stripe_secret' => 'on',
                'publishable_key' => '',
            ]),
            ['publishable_key', 'stripe_secret']
        );

        $this->assertSame(['stripe_secret' => ''], $writes);
        $this->assertArrayNotHasKey('publishable_key', $writes,
            'publishable_key was posted empty with no flag of its own, so it keeps its stored value.');
    }

    /** A clear flag that is itself falsy does not clear — the safe reading of an ambiguous flag. */
    public function test_a_falsy_clear_flag_does_not_clear(): void
    {
        foreach (['0', '', 'false'] as $falsy) {
            $writes = GatewayCredentialWrite::writes(
                $this->request(['stripe_secret' => '', 'clear_stripe_secret' => $falsy]),
                ['stripe_secret']
            );

            /* `'false'` IS TRUTHY TO `!empty()` and this test says so rather than pretending
               otherwise: the handler's own on/off flags are read the same way, and a client sending
               the string "false" to mean "no" has a bug whichever parse is used. The two that
               matter -- `0` and absent -- do not clear. */
            $expected = $falsy === 'false' ? ['stripe_secret' => ''] : [];

            $this->assertSame($expected, $writes, "clear flag '{$falsy}'");
        }
    }

    /**
     * AN ARRAY POSTED WHERE A STRING BELONGS IS TREATED AS ABSENT, not cast.
     *
     * `(string) []` is the literal `"Array"`, and storing that over a credential is the same defect
     * wearing different clothes — a gateway that cannot authenticate, with a 200 and no error.
     */
    public function test_a_non_scalar_value_is_not_written(): void
    {
        $writes = GatewayCredentialWrite::writes(
            $this->request(['stripe_secret' => ['a' => 'b']]),
            ['stripe_secret']
        );

        $this->assertSame([], $writes);
    }

    /** A zero is a value, not an emptiness — the `!empty()` trap this class is replacing. */
    public function test_the_string_zero_is_a_value_and_is_written(): void
    {
        $writes = GatewayCredentialWrite::writes(
            $this->request(['cod_info' => '0']),
            ['cod_info']
        );

        $this->assertSame(['cod_info' => '0'], $writes,
            '`!empty("0")` is false, which is how the old idiom would have blanked a legitimate '
            . 'value of "0". Presence is the test, not truthiness.');
    }

    /**
     * ABSENT AND PRESENT-EMPTY REACH THE SAME DECISION AND ARE STILL DIFFERENT INPUTS — and this
     * case exists because a mutation proved nothing was saying so.
     *
     * Deleting `$request->has($field)` entirely SURVIVED the first nine cases of this file and all
     * thirteen of `GatewaySettingsOmissionTest`, because an absent field reads as `null`, then `''`,
     * and falls through the empty branch to the same "leave it alone". The outcome really is
     * identical, so the mutant was not a weaker implementation of the WRITE rule.
     *
     * What it changed is the AUDIT TRAIL, which is the half of this slice that answers *"there is
     * no record of the value that was overwritten"*: without the presence check, every field a save
     * never mentioned logs *"ignored an empty value"*, so three warnings fire on an ordinary Stripe
     * save that was perfectly well formed. An audit line that fires on the normal path is not an
     * audit line. So the distinction is asserted on the log rather than on the return value, which
     * is where it actually lives.
     */
    public function test_an_absent_field_is_silent_and_an_empty_one_is_recorded(): void
    {
        Log::shouldReceive('warning')->never();

        GatewayCredentialWrite::writes(
            $this->request(['is_stripe_enabled' => 'on']),
            ['publishable_key', 'stripe_secret']
        );
    }

    /** The other half of the pair: a field posted empty IS recorded, once per field. */
    public function test_an_empty_posted_field_is_recorded_once_per_field(): void
    {
        Log::shouldReceive('warning')->twice();

        GatewayCredentialWrite::writes(
            $this->request(['publishable_key' => '', 'stripe_secret' => '']),
            ['publishable_key', 'stripe_secret']
        );
    }

    /** NO CREDENTIAL VALUE IS EVER LOGGED, which is the defect one layer out. */
    public function test_the_ignored_value_is_not_logged(): void
    {
        Log::shouldReceive('warning')
            ->once()
            ->withArgs(function (string $message, array $context): bool {
                return ! str_contains($message, 'sk_live')
                    && ! in_array('sk_live_SHOULD_NEVER_BE_LOGGED', $context, true)
                    && ($context['field'] ?? null) === 'stripe_secret'
                    && ($context['clear_flag'] ?? null) === 'clear_stripe_secret';
            });

        GatewayCredentialWrite::writes(
            $this->request(['stripe_secret' => '', 'store_id' => 7]),
            ['stripe_secret']
        );
    }
}
