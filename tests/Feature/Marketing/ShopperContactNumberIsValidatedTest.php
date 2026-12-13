<?php

namespace Tests\Feature\Marketing;

use App\Models\Customer;
use App\Models\Store;
use App\Support\Marketing\Channel;
use App\Support\Marketing\ContactAddress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `GAP-215` (i) — THE SHOPPER'S TELEPHONE NUMBER IS VALIDATED WHERE THE SHOPPER WRITES IT.
 *
 * The finding, quoted from the register: *"`mobile` has no validation rule of any kind in either
 * `store()` ... or the contact handler ... the rule arrays carry only `first_name` and `email` — so
 * `$customer->mobile = $request->mobile` writes an arbitrary string, with no format check"*. The
 * register's own disposition separates this limb from the owner's: *"Independent of the choice, (i) is
 * a plain defect worth fixing either way: the mobile field should be validated."*
 *
 * WHY THIS IS A CONSENT DEFECT AND NOT ONLY A TIDINESS ONE. `marketing_consent_events` is keyed on
 * `ContactAddress::hash(store, channel, normalised)`, and `ContactAddress::normalise()` answers NULL for
 * a string that cannot be a telephone number at all. So a stored `"ask my sister"`:
 *
 *   * offers the shopper NO WhatsApp or SMS row in the preference centre -- the page skips a channel
 *     whose address does not normalise -- so the shopper cannot record a decision about the number
 *     their merchant actually holds, and cannot withdraw one either; and
 *   * is still what a merchant's own screens read and what a human would dial.
 *
 * The refusal therefore asks exactly the question the consent store asks, through the same normaliser,
 * so a number the product accepts is always a number consent can be keyed on. That equality is asserted
 * below rather than described, because two independent spellings of "is this a phone number" drifting
 * apart is how the stored key and the sending key stopped matching in the first place.
 *
 * THREE WRITERS, ALL DRIVEN HERE. `AccountProfileController::store()` (the account form),
 * `::profile_update()` (the contact form) and `Api\ApiController::profile_update()` (the storefront API,
 * which writes `telephone`). A rule on two of the three would leave the third as the way in.
 *
 * AN EMPTY VALUE IS NOT A BAD VALUE. A shopper who has no mobile must still be able to save their name
 * and address, and the account form posts the field on every submission, so `nullable` is load-bearing:
 * refusing a blank would make the whole profile form unusable for anyone who has not given a number.
 */
final class ShopperContactNumberIsValidatedTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** @return array{0: Store, 1: Customer} */
    private function storeWithShopper(?string $mobile = '963900000001'): array
    {
        [, $store] = $this->makeTenant();

        $customer = Customer::forceCreate([
            'first_name' => 'Nour',
            'last_name' => 'Saleh',
            'email' => 'shopper-'.$this->uniqueFixtureRef().'@example.test',
            'password' => bcrypt('x'),
            'store_id' => $store->id,
            'mobile' => $mobile,
            'status' => 1,
            'register_type' => 'email',
        ]);

        return [$store, $customer->fresh()];
    }

    /** The body the account form posts (account.blade.php), with the mobile under test. */
    private function postAccountForm(Store $store, Customer $shopper, ?string $mobile)
    {
        return $this->actingAs($shopper, 'customers')->post('/'.$store->slug.'/my-account', [
            'customer_id' => $shopper->id,
            'first_name' => 'Nour',
            'last_name' => 'Saleh',
            'email' => $shopper->email,
            'mobile' => $mobile,
        ]);
    }

    private function postContactForm(Store $store, Customer $shopper, ?string $mobile)
    {
        return $this->actingAs($shopper, 'customers')->post('/'.$store->slug.'/profile-update', [
            'first_name' => 'Nour',
            'last_name' => 'Saleh',
            'email' => $shopper->email,
            'mobile' => $mobile,
        ]);
    }

    private function postApi(Store $store, Customer $shopper, ?string $telephone)
    {
        return $this->withHeaders([
            'Authorization' => 'Bearer '.$shopper->createToken('gap215-'.$this->uniqueFixtureRef())->plainTextToken,
            'Accept' => 'application/json',
        ])->postJson('/api/'.$store->slug.'/profile-update', [
            'customer_id' => $shopper->id,
            'telephone' => $telephone,
        ]);
    }

    // =================================================================================
    // THE REFUSALS
    // =================================================================================

    public function test_the_account_form_refuses_a_mobile_that_is_not_a_number(): void
    {
        [$store, $shopper] = $this->storeWithShopper('963900000001');

        $response = $this->postAccountForm($store, $shopper, 'ask my sister');

        $response->assertSessionHas('error');
        $this->assertSame('963900000001', (string) $shopper->fresh()->mobile,
            'The stored number must survive a refused submission.');
    }

    public function test_the_contact_form_refuses_a_mobile_that_is_not_a_number(): void
    {
        [$store, $shopper] = $this->storeWithShopper('963900000001');

        $response = $this->postContactForm($store, $shopper, '+++');

        $response->assertSessionHas('error');
        $this->assertSame('963900000001', (string) $shopper->fresh()->mobile);
    }

    public function test_the_storefront_api_refuses_a_mobile_that_is_not_a_number(): void
    {
        [$store, $shopper] = $this->storeWithShopper('963900000001');

        $response = $this->postApi($store, $shopper, 'n/a');

        // `ApiResponser::error()` answers HTTP 200 with `status: 0` by default and the shipped app
        // forces a logout on a 401, so the refusal must NOT be a 401 (CLAUDE.md, Authentication).
        $response->assertStatus(200);
        $this->assertSame(0, (int) $response->json('status'),
            'A malformed telephone number must be refused, not saved.');
        $this->assertSame('963900000001', (string) $shopper->fresh()->mobile);
    }

    /**
     * TOO SHORT AND TOO LONG ARE BOTH REFUSED, because the consent key is computed from the digits:
     * `ContactAddress::phone()` answers null outside 7..15 digits, so anything outside that range
     * cannot be keyed and would silently offer the shopper no phone row at all.
     */
    public function test_a_digit_string_outside_the_storable_range_is_refused(): void
    {
        [$store, $shopper] = $this->storeWithShopper('963900000001');

        $this->postAccountForm($store, $shopper, '12345')->assertSessionHas('error');
        $this->assertSame('963900000001', (string) $shopper->fresh()->mobile);

        $this->postAccountForm($store, $shopper, '12345678901234567890')->assertSessionHas('error');
        $this->assertSame('963900000001', (string) $shopper->fresh()->mobile);
    }

    // =================================================================================
    // WHAT MUST STILL BE ACCEPTED -- the half that proves the rule is not refusing everything
    // =================================================================================

    public function test_an_ordinary_number_is_still_saved_by_every_writer(): void
    {
        [$store, $shopper] = $this->storeWithShopper(null);

        $this->postAccountForm($store, $shopper, '+963 912-345 678')->assertSessionHas('success');
        $this->assertSame('+963 912-345 678', (string) $shopper->fresh()->mobile,
            'The value is stored AS TYPED; normalisation is the consent key, not the column.');

        $this->postContactForm($store, $shopper, '0912 345 678')->assertSessionHas('success');
        $this->assertSame('0912 345 678', (string) $shopper->fresh()->mobile);

        $response = $this->postApi($store, $shopper, '963912345679');
        $this->assertSame(1, (int) $response->json('status'));
        $this->assertSame('963912345679', (string) $shopper->fresh()->mobile);
    }

    /**
     * ARABIC-INDIC DIGITS ARE DIGITS. `ContactAddress::asciiDigits()` maps U+0660.., U+06F0.. and the
     * full-width block before counting, and an Arabic-speaking shopper typing on an Arabic keyboard is
     * this product's normal case -- a rule that refused them would be a bilingual defect, not a
     * tightening.
     */
    public function test_arabic_indic_digits_are_accepted(): void
    {
        [$store, $shopper] = $this->storeWithShopper(null);

        $arabic = '٠٩١٢٣٤٥٦٧٨';

        $this->postAccountForm($store, $shopper, $arabic)->assertSessionHas('success');
        $this->assertSame($arabic, (string) $shopper->fresh()->mobile);
    }

    public function test_an_empty_mobile_is_accepted_so_the_profile_form_still_saves(): void
    {
        [$store, $shopper] = $this->storeWithShopper('963900000001');

        $this->postAccountForm($store, $shopper, '')->assertSessionHas('success');
        $this->assertSame('', (string) $shopper->fresh()->mobile,
            'A shopper must be able to remove the number they gave.');
    }

    // =================================================================================
    // THE PROPERTY THE RULE EXISTS FOR
    // =================================================================================

    /**
     * EVERY NUMBER THE PRODUCT ACCEPTS CAN BE KEYED BY THE CONSENT STORE. This is the assertion that
     * makes the rule worth having: it is the equality between what the profile form stores and what
     * `ConsentLedger` can ask about, and it fails if either side is changed alone.
     */
    public function test_an_accepted_number_is_always_one_the_consent_store_can_key(): void
    {
        [$store, $shopper] = $this->storeWithShopper(null);

        foreach (['+963 912-345 678', '00963912345678', '٠٩١٢٣٤٥٦٧٨', '9129999'] as $typed) {
            $this->postAccountForm($store, $shopper, $typed)->assertSessionHas('success');

            $stored = (string) $shopper->fresh()->mobile;

            $this->assertSame($typed, $stored);

            foreach ([Channel::Sms, Channel::Whatsapp] as $channel) {
                $this->assertNotNull(ContactAddress::normalise($channel, $stored),
                    "The product accepted \"{$typed}\" but the consent store cannot key it, so the shopper "
                    .'would be offered no row for this channel and could neither grant nor withdraw.');
            }
        }
    }
}
