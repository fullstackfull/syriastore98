<?php

namespace Tests\Feature\Security;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/**
 * D-32 — the Flutter dashboard API handed a merchant's LIVE Stripe secret key to any holder of a
 * settings-authorised Sanctum token, with one GET.
 * =================================================================================================
 *
 * `Api\DashboardController::GetStripePayment()` returned `stripe_secret` in plaintext. Tenancy and
 * the P1-SEC-18 F5 permission gate are correct — a foreign tenant and an unpermissioned staff
 * member are already refused — but those tokens NEVER EXPIRE and have no refresh path, so the key
 * was retrievable by the device, forever, by a caller the gate admits. The engineering answer is on
 * the server and leaves the web settings screen untouched: the read is MASKED and reports only
 * whether a secret is stored; the writer twin (`StripePayment`) keeps the stored value when the
 * masked field posts empty, so masking does not blank the key on the next save. Both halves share
 * `App\Support\SecretSetting`, the same primitive the web payment screen uses.
 *
 * This file is the READ half, which is fully exercisable on SQLite (a GET persists nothing). The
 * WRITER half cannot persist on SQLite — the handler writes with `insert ... ON DUPLICATE KEY
 * UPDATE`, MySQL-only, which throws after the gate — so its proof is a real-engine harness,
 * `tests/Support/Security/bin/verify-d32-stripe-writer-on-mysql.php`.
 *
 * REVERT-PROOF: restore the one line `$stripedata['stripe_secret'] = ... $settings['stripe_secret']`
 * and `test_the_stripe_secret_value_never_appears_in_the_read_response` goes red — the fixture's
 * invented key reappears in the body.
 *
 * NO REAL CREDENTIAL APPEARS. Every fixture value is an obvious invention and no assertion message
 * interpolates a stored value, so a failure cannot print one into CI output.
 */
class D32StripeSecretApiMaskTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const STRIPE_SECRET = 'sk_live_D32_INVENTED_not_a_real_key';
    private const PUBLISHABLE = 'pk_live_D32_INVENTED_publishable';

    private User $owner;
    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->owner, $this->store] = $this->makeTenant();

        $this->store($this->store, [
            'CURRENCY' => '$', 'CURRENCY_NAME' => 'USD', 'is_stripe_enabled' => 'on',
            'publishable_key' => self::PUBLISHABLE, 'stripe_secret' => self::STRIPE_SECRET,
            'stripe_unfo' => 'Pay by card',
        ]);
    }

    private function store(Store $store, array $rows): void
    {
        foreach ($rows as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value, 'created_by' => $store->created_by,
                'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function readStripe(User $as, ?Store $store = null)
    {
        return $this->getJson(
            '/api/admin/get-stripe-payment?store_id=' . ($store ?? $this->store)->id,
            ['Authorization' => 'Bearer ' . $as->createToken('t')->plainTextToken, 'Accept' => 'application/json'],
        );
    }

    // -------------------------------------------------------------------------------------
    // The leak, closed
    // -------------------------------------------------------------------------------------

    public function test_the_stripe_secret_value_never_appears_in_the_read_response(): void
    {
        $response = $this->readStripe($this->owner);

        $response->assertOk();

        // The value, nowhere in the body, by any key or nesting.
        $this->assertStringNotContainsString(self::STRIPE_SECRET, (string) $response->getContent(),
            'the live Stripe secret key is still returned by get-stripe-payment');

        // The field is present but masked to '' — the shape is kept so a typed client does not
        // null-deref, and the mask is never the value, its length, or a prefix.
        $response->assertJsonPath('data.stripe_secret', '');
    }

    public function test_the_response_reports_that_a_secret_is_stored_without_revealing_it(): void
    {
        $this->readStripe($this->owner)
            ->assertOk()
            ->assertJsonPath('data.stripe_secret_set', true);
    }

    public function test_when_no_secret_is_stored_the_flag_is_false(): void
    {
        [$owner, $store] = $this->makeTenant();
        $this->store($store, [
            'CURRENCY' => '$', 'CURRENCY_NAME' => 'USD', 'is_stripe_enabled' => 'off',
            'publishable_key' => 'pk_live_D32_other',
        ]);

        $this->readStripe($owner, $store)
            ->assertOk()
            ->assertJsonPath('data.stripe_secret', '')
            ->assertJsonPath('data.stripe_secret_set', false);
    }

    // -------------------------------------------------------------------------------------
    // The public payload is untouched — masking must not swallow what the screen legitimately needs
    // -------------------------------------------------------------------------------------

    public function test_the_public_fields_are_still_returned(): void
    {
        $this->readStripe($this->owner)
            ->assertOk()
            ->assertJsonPath('data.publishable_key', self::PUBLISHABLE)
            ->assertJsonPath('data.is_stripe_enabled', 'on')
            ->assertJsonPath('data.stripe_unfo', 'Pay by card')
            ->assertJsonPath('data.CURRENCY', '$')
            ->assertJsonPath('data.CURRENCY_NAME', 'USD');
    }
}
