<?php

namespace Tests\Feature\Security;

use App\Models\Customer;
use App\Models\Store;
use App\Models\User;
use App\Rules\UsablePhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\StripsSourceComments;

/**
 * F1 — A SUCCESSFUL PASSWORD CHANGE REVOKED NOTHING, SO THE ONE REASON TO CHANGE IT DID NOT WORK.
 * =================================================================================================
 *
 * Raised by the independent authorization review of the `P4-F102` fix, and it is the larger finding
 * behind it. Both AUTHENTICATED change paths wrote the new hash and stopped there:
 *
 *     AccountProfileController::password_change()     the storefront web form's door
 *     Api\ApiController::change_password()            the storefront API's door
 *
 * `Customer` carries `HasApiTokens`, customer tokens are minted at three sites in
 * `Api\AuthController`, and **this project configures no Sanctum expiry at all** — there is no
 * `config/sanctum.php` and `config('sanctum.expiration')` is `null`, asserted below. A bearer token
 * therefore lives for ever unless something deletes the row. `remember_token` is the second
 * credential: the storefront login calls `auth('customers')->login($customer, true)` when "remember
 * me" is ticked, and Laravel's remember cookie defaults to five years.
 *
 * SO AN ATTACKER WHO HAD CAPTURED EITHER ONE KEPT FULL ACCESS INDEFINITELY AFTER THE VICTIM CHANGED
 * THEIR PASSWORD FOR PRECISELY THAT REASON — and the product answered *"Password update
 * succefully."*
 *
 * THE PROJECT ALREADY KNOWS THE ANSWER, WHICH IS WHY THIS MIRRORS RATHER THAN INVENTS. Both RESET
 * paths revoke both halves: `Customer\Auth\CustomerLoginController::resetPasswordWithOtp()`
 * rotates `remember_token` and then calls `$customer->tokens()->delete()`, and
 * `Api\AuthController::forgot_password_save()` deletes every token except the one the caller is
 * holding and rotates `remember_token`. A premise case below asserts both are still there, so
 * "mirroring the reset paths" is measured rather than claimed.
 *
 * -------------------------------------------------------------------------------------------------
 * THE TWO PATHS ARE NOT SYMMETRICAL, AND THAT ASYMMETRY IS THE WHOLE DIFFICULTY
 * -------------------------------------------------------------------------------------------------
 *
 * WEB: every token goes. There is no in-flight API session to preserve — the caller is a browser on
 * a session cookie — and a shopper who changes their password in a browser SHOULD be signed out of
 * the mobile app. That is the intended security behaviour, not a regression. The browser's own
 * session survives, which is asserted, because no `AuthenticateSession` middleware is registered
 * anywhere in this application (grepped: zero occurrences in `app/`, `config/`, `routes/`,
 * `bootstrap/`), so neither rotating `remember_token` nor changing the password hash evicts the
 * session the shopper is using.
 *
 * API: every token EXCEPT the one presented. Delete that one and the caller is logged out by their
 * own successful request — and `ApiResponser::error()` answers HTTP 200 while a 401 makes the
 * shipped Flutter app force a logout, so this is the kind of mistake that ships as "the app signs
 * me out when I change my password". An existing test is the canary for it:
 * `CustomerPasswordResetAdversarialTest` drives `change-password` twice with the same bearer and
 * asserts `status: 1` both times.
 *
 * AND `currentAccessToken()` CANNOT BE USED TO FIND THAT TOKEN HERE. MEASURED: `CustomAuth`
 * authenticates the bearer with `PersonalAccessToken::findToken()` and then calls
 * `auth('customers')->login($tokenable)` — a SESSION-guard login. It never calls
 * `withAccessToken()`, so `HasApiTokens::$accessToken` is null and `currentAccessToken()` returns
 * null inside every one of the 189 routes that middleware guards. A keep-id derived from it would
 * be `null`, which would delete every token including the caller's — the precise bug this
 * asymmetry exists to avoid. Nothing anywhere in `app/` or `packages/workdo/` calls
 * `currentAccessToken()`, `tokenCan()` or `withAccessToken()`, so the handler re-finds the token
 * from the request instead of the middleware being widened, which would hand 189 routes a
 * capability no code reads.
 */
final class PasswordChangeRevokesOtherSessionsTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const OLD_PW = 'old-secret-123';
    private const NEW_PW = 'new-secret-456';

    /**
     * THE POSTED TELEPHONE NUMBER, WHICH IS A PREMISE OF EVERY CASE BELOW THAT DRIVES THE ACCOUNT
     * FORM — and which rotted silently on 2026-12-13, four commits after this file was written.
     *
     * It read `'0000000'`, chosen as an obviously-fake placeholder when `customers.mobile` had no
     * validation rule of any kind. `GAP-215` (i) then gave it one (`App\Rules\UsablePhoneNumber`),
     * and that rule delegates to `ContactAddress::normalise()`, which **strips a leading
     * international `00` before counting digits** — so seven zeros reduce to five, below the floor
     * below which no number is dialable, and the rule refuses them. Measured, both directions:
     * `0000000` normalises to null; `9123456`, the same seven digits without the `00`, does not.
     *
     * THE SHAPE OF WHAT THAT COST, because it is the more useful half. `store()` validates the
     * whole submission before it writes anything, so an invalid `mobile` refused the password and
     * the e-mail as well, and the two credential cases failed with *"the account form did not
     * change the password"* — a message that names neither validation nor the telephone number.
     * It reached the integrator as two red tests in the required Feature gate, 22,030 test cases
     * in, and read as a revocation regression on a security path. It was neither: the revocation
     * code was never reached. `test_premise_the_posted_number_is_one_the_product_accepts()` now
     * asks the rule directly, so the next tightening of it says so in its own words.
     */
    private const MOBILE = '0912345678';

    /** @return array{0: Store, 1: Customer} */
    private function world(): array
    {
        DB::table('countries')->insert(['id' => 1, 'name' => 'Land', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('states')->insert(['id' => 1, 'name' => 'State', 'country_id' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('cities')->insert(['id' => 1, 'name' => 'City', 'country_id' => 1, 'state_id' => 1, 'created_at' => now(), 'updated_at' => now()]);

        [, $store] = $this->makeTenant();

        $customer = Customer::forceCreate([
            'first_name' => 'Mallory',
            'last_name' => 'Shopper',
            'email' => 'mallory' . uniqid() . '@example.test',
            'password' => bcrypt(self::OLD_PW),
            'remember_token' => 'the-original-remember-token-value',
            'store_id' => $store->id,
            'status' => 1,
            'billable_id' => $store->created_by,
            'billable_type' => User::class,
        ]);

        return [$store, $customer];
    }

    /** Three live sessions on the account, as the three mint sites in `Api\AuthController` make them. */
    private function threeTokens(Customer $customer): array
    {
        return [
            $customer->createToken('auth_token', ['storefront'])->plainTextToken,
            $customer->createToken('auth_token', ['storefront'])->plainTextToken,
            $customer->createToken('auth_token', ['storefront'])->plainTextToken,
        ];
    }

    private function tokenIds(Customer $customer): array
    {
        return DB::table('personal_access_tokens')
            ->where('tokenable_type', Customer::class)
            ->where('tokenable_id', $customer->id)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function idOf(string $plainText): int
    {
        return (int) explode('|', $plainText)[0];
    }

    private function rememberToken(int $id): ?string
    {
        return DB::table('customers')->where('id', $id)->value('remember_token');
    }

    private function storedPassword(int $id): string
    {
        return (string) DB::table('customers')->where('id', $id)->value('password');
    }

    /**
     * A shopper session with the default guard left where the product leaves it — `web`.
     * `actingAs($c, 'customers')` makes `customers` the default guard, which hid the worse half of
     * `P4-F102` from its own first test.
     */
    private function asAShopper(Customer $customer): self
    {
        $this->actingAs($customer, 'customers');
        $this->app['auth']->shouldUse('web');

        return $this;
    }

    // =============================================================================================
    //  PREMISES
    // =============================================================================================

    /** Without this, "the token lives for ever" is an assumption and the finding has no teeth. */
    #[Test]
    public function test_premise_this_project_configures_no_sanctum_expiry(): void
    {
        $this->assertNull(config('sanctum.expiration'),
            'PREMISE: a Sanctum expiry is now configured, so a captured token lapses on its own and '
            . 'the severity of F1 is lower than this file states. Re-read it before trusting the '
            . 'wording above.');
    }

    /**
     * THE RESET PATHS REVOKE, WHICH IS WHAT "MIRRORING" MEANS. A source premise on purpose: driving
     * the OTP recovery flow end to end is `CustomerPasswordResetAdversarialTest`'s 50-case job, and
     * repeating it here would measure that flow rather than this one.
     */
    #[Test]
    public function test_premise_both_reset_paths_still_revoke_both_credentials(): void
    {
        /*
         * COMMENTS STRIPPED, after the independent review of this change pointed out that these
         * two greps read raw source. They are honest today and would become green-for-the-wrong-
         * reason the moment a docblock quotes one of these literals — which is not hypothetical:
         * both files are heavily commented, both comment the revocation they perform, and the
         * paragraph in `AuthController` that explains the keep-token rule all but quotes the
         * expression below. CLAUDE.md records eight instances of a census satisfied by prose about
         * the thing it measures; this closes a ninth before it fires.
         */
        $web = $this->sourceWithoutComments(
            app_path('Http/Controllers/Customer/Auth/CustomerLoginController.php')
        );
        $api = $this->sourceWithoutComments(app_path('Http/Controllers/Api/AuthController.php'));

        $this->assertStringContainsString('$customer->tokens()->delete();', $web,
            'PREMISE: the WEB reset path no longer deletes tokens, so the pattern this fix mirrors '
            . 'is gone. Find out why before changing this file.');
        $this->assertStringContainsString("'remember_token' => Str::random(60)", $web,
            'PREMISE: the WEB reset path no longer rotates remember_token.');
        $this->assertStringContainsString('$has_email->tokens()', $api,
            'PREMISE: the API reset path no longer revokes tokens.');
        $this->assertStringContainsString("forceFill(['remember_token' =>", $api,
            'PREMISE: the API reset path no longer rotates remember_token.');
    }

    /**
     * EVERY CASE BELOW THAT DRIVES THE ACCOUNT FORM RESTS ON THIS, so it is asked once, out loud,
     * against the rule the handler actually runs rather than against a regex copied from it.
     *
     * `store()` validates the whole submission before writing anything, so a `mobile` the product
     * refuses refuses the password and the e-mail with it — and the failure then surfaces as
     * *"the account form did not change the password"*, which sends the reader to the revocation
     * code that was never reached. That is what happened on 2026-12-13; see `self::MOBILE`. A
     * future tightening of the telephone rule now fails HERE, naming the number and the rule.
     */
    #[Test]
    public function test_premise_the_posted_number_is_one_the_product_accepts(): void
    {
        $refusal = null;
        (new UsablePhoneNumber)->validate(
            'mobile',
            self::MOBILE,
            function (string $message) use (&$refusal): void { $refusal = $message; }
        );

        $this->assertNull($refusal,
            'PREMISE: `App\Rules\UsablePhoneNumber` now refuses this file\'s posted telephone '
            . 'number (' . self::MOBILE . '), so `AccountProfileController::store()` refuses every '
            . 'submission below at validation and writes neither credential. The revocation cases '
            . 'would then fail on their own premises and name the password, not the number. '
            . 'Choose a number the rule accepts rather than relaxing the rule: refused with '
            . '"' . (string) $refusal . '".');
    }

    /**
     * The real shopper-facing account form's payload. `resources/views/front_end/pages/account.blade.php`
     * posts first_name, last_name, email, mobile, a hidden `customer_id` and the three password
     * boxes; `store()` ignores the posted id and takes the principal from the session.
     */
    private function accountForm(Customer $customer, array $overrides = []): array
    {
        return array_merge([
            'customer_id' => $customer->id,
            'first_name' => $customer->first_name,
            'last_name' => $customer->last_name,
            'email' => $customer->email,
            'mobile' => self::MOBILE,
        ], $overrides);
    }

    // =============================================================================================
    //  THE DOOR A REAL SHOPPER USES — `my-account.store`
    // =============================================================================================
    //
    //  THE FIRST ROUND OF THIS FIX CLOSED A DOOR NOTHING CALLS, and the independent review caught
    //  it. `password_change()` has no first-party caller — this file's own docblock said so and the
    //  conclusion drawn from it was the wrong one. The shipped account page posts to
    //  `AccountProfileController::store()` (`account.blade.php`, `route('my-account.store', …)`,
    //  with `old_password`, `new_password` and `new_password_confirmation`), and a repo-wide search
    //  for `customer_password_change` across `resources/views` and all four themes returns zero
    //  hits: no theme carries a password form at all.
    //
    //  So the finding was still live one method along, on the only door a shopper can reach — and
    //  worse there, because `store()` also writes `email`, which every recovery flow trusts.
    //
    //  `store()` IS CREDENTIAL-CHANGE AWARE, NOT PASSWORD-AWARE, and that is the whole shape of the
    //  fix: the same form saves a phone number, a display name, an e-mail and a password, and only
    //  the last two are credentials. Revoking on every submission would sign a shopper out of their
    //  phone for editing their own surname; revoking on the password alone would leave an attacker
    //  who has just moved the recovery address holding every session. `resetPasswordWithOtp()`
    //  revokes on any credential change, which is the precedent followed here.

    #[Test]
    public function test_the_account_form_revokes_every_session_when_the_password_changes(): void
    {
        [$store, $customer] = $this->world();
        $this->threeTokens($customer);
        $before = $this->rememberToken($customer->id);

        $this->asAShopper($customer)->post("/{$store->slug}/my-account", $this->accountForm($customer, [
            'old_password' => self::OLD_PW,
            'new_password' => self::NEW_PW,
            'new_password_confirmation' => self::NEW_PW,
        ]));

        $this->assertTrue(Hash::check(self::NEW_PW, $this->storedPassword($customer->id)),
            'premise: the account form did not change the password, so nothing below is about '
            . 'revocation. This is the door the shipped product actually posts to.');

        $this->assertSame([], $this->tokenIds($customer),
            'F1, ON THE DOOR THAT IS ACTUALLY CALLED: the shopper changed their password through '
            . 'the account page and every API session survived. The first round of this fix closed '
            . '`password_change()`, which no view posts to.');
        $this->assertNotSame($before, $this->rememberToken($customer->id),
            'the remember-me cookie still works after a password change on the real door.');
    }

    /**
     * THE E-MAIL IS A CREDENTIAL ON THIS DOOR, which the other one does not even write. A shopper
     * whose recovery address has just been moved — or whose attacker has just moved it — must not
     * leave live sessions behind.
     */
    #[Test]
    public function test_the_account_form_revokes_every_session_when_the_email_changes(): void
    {
        [$store, $customer] = $this->world();
        $this->threeTokens($customer);
        $before = $this->rememberToken($customer->id);

        $this->asAShopper($customer)->post("/{$store->slug}/my-account", $this->accountForm($customer, [
            'email' => 'moved-' . uniqid() . '@example.test',
        ]));

        $this->assertSame([], $this->tokenIds($customer),
            'an E-MAIL change left every session alive. `store()` writes the address every recovery '
            . 'flow trusts, and `resetPasswordWithOtp()` revokes on any credential change — so a '
            . 'password-only trigger here leaves whoever moved the address holding their sessions.');
        $this->assertNotSame($before, $this->rememberToken($customer->id),
            'an e-mail change left the remember-me cookie alive.');
    }

    /**
     * THE CONTROL THAT STOPS THIS BEING A FEATURE NOBODY WANTS. The same form saves a phone number
     * and a surname. Revoking on every submission would sign a shopper out of their phone for
     * editing their own name — which is the fix a password-shaped reading of this door produces.
     */
    #[Test]
    public function test_a_profile_only_save_revokes_nothing(): void
    {
        [$store, $customer] = $this->world();
        $this->threeTokens($customer);
        $before = $this->rememberToken($customer->id);

        $this->asAShopper($customer)->post("/{$store->slug}/my-account", $this->accountForm($customer, [
            'first_name' => 'Renamed',
            'mobile' => '1111111',
            /* same e-mail, no password fields — the common case */
        ]));

        $this->assertSame('Renamed', (string) Customer::withoutGlobalScopes()->findOrFail($customer->id)->first_name,
            'premise: the profile save did not happen, so this control proves nothing.');

        $this->assertCount(3, $this->tokenIds($customer),
            'a PROFILE-ONLY save revoked the shopper\'s sessions. Editing a surname must not sign '
            . 'anybody out of their phone; revocation belongs to a credential change.');
        $this->assertSame($before, $this->rememberToken($customer->id),
            'a profile-only save rotated the remember token.');
    }

    #[Test]
    public function test_a_refused_account_form_change_revokes_nothing(): void
    {
        [$store, $customer] = $this->world();
        $this->threeTokens($customer);
        $before = $this->rememberToken($customer->id);

        $response = $this->asAShopper($customer)->post("/{$store->slug}/my-account", $this->accountForm($customer, [
            'old_password' => 'not-the-old-password',
            'new_password' => self::NEW_PW,
            'new_password_confirmation' => self::NEW_PW,
        ]));

        $this->assertFalse(Hash::check(self::NEW_PW, $this->storedPassword($customer->id)),
            'premise: the wrong old password was accepted, which is a worse finding than this case.');

        /*
         * KEYED ON WHICH REFUSAL, because this case passed for the wrong reason until 2026-12-13.
         * `store()` refuses a bad `mobile` BEFORE it compares the old password, and both refusals
         * are a 302 back with a flash — so while `self::MOBILE` was invalid this case was really
         * measuring "a submission the validator rejected revokes nothing", which is true and is
         * not the control the docblock promises. The assertion above cannot tell them apart: no
         * password change happens on either path. The flash message can.
         */
        $response->assertSessionHas('error', __('Old Password Does not match!'));
        $this->assertCount(3, $this->tokenIds($customer),
            'a REFUSED change on the account form revoked the sessions anyway, so anyone who can '
            . 'reach the page signs a shopper out of every device by guessing.');
        $this->assertSame($before, $this->rememberToken($customer->id),
            'a refused change rotated the remember token.');
    }

    // =============================================================================================
    //  THE WEB DOOR — everything goes
    // =============================================================================================

    #[Test]
    public function test_the_web_change_revokes_every_token_on_the_account(): void
    {
        [$store, $customer] = $this->world();
        $this->threeTokens($customer);

        $this->assertCount(3, $this->tokenIds($customer), 'premise: three live sessions.');

        $this->asAShopper($customer)->post("/{$store->slug}/customer_password_change", [
            'old_password' => self::OLD_PW,
            'new_password' => self::NEW_PW,
            'new_password_confirmation' => self::NEW_PW,
        ]);

        $this->assertTrue(Hash::check(self::NEW_PW, $this->storedPassword($customer->id)),
            'premise: the password change itself did not happen, so nothing below is about revocation.');

        $this->assertSame([], $this->tokenIds($customer),
            'F1: the shopper changed their password and every API session on the account stayed '
            . 'alive. There is no Sanctum expiry in this project, so a captured bearer token keeps '
            . 'full storefront-API access for ever — after the one action a victim takes to stop it.');
    }

    #[Test]
    public function test_the_web_change_rotates_the_remember_token(): void
    {
        [$store, $customer] = $this->world();
        $before = $this->rememberToken($customer->id);

        $this->assertSame('the-original-remember-token-value', $before, 'premise: a remember token exists.');

        $this->asAShopper($customer)->post("/{$store->slug}/customer_password_change", [
            'old_password' => self::OLD_PW,
            'new_password' => self::NEW_PW,
            'new_password_confirmation' => self::NEW_PW,
        ]);

        $this->assertNotSame($before, $this->rememberToken($customer->id),
            'F1: the remember-me cookie still works. Laravel compares the cookie against this '
            . 'column and the cookie defaults to five years, so whoever had the account walks '
            . 'straight back in with it.');
        $this->assertNotEmpty($this->rememberToken($customer->id),
            'the column was emptied rather than rotated; an empty value is not a credential this '
            . 'account can use again, but it is also not what the reset paths do.');
    }

    /**
     * AND THE SHOPPER IS NOT SIGNED OUT OF THE BROWSER THEY ARE USING. This is the half a
     * revocation fix breaks: the point is to end OTHER sessions.
     *
     * WHAT THIS CASE CAN AND CANNOT CATCH, because its first version could catch NOTHING. It
     * asserted `200` on `GET /{slug}/address` — a route declared OUTSIDE the storefront's
     * `EnsureCustomerAuthenticated` group, which renders for an anonymous visitor with
     * `$addresses = collect()`. So the assertion held whether or not the shopper was still signed
     * in. Found by the independent review of this change; it is the "a 302 from a missing row and a
     * 302 from a gate are opposite facts" trap in its 200-shaped form.
     *
     * It now asserts the GUARD, not a status code. And the honest bound: under `actingAs` the
     * principal is held in memory, so a follow-up request is authenticated without a provider read
     * either way. **This case can therefore only ever catch an explicit `logout()` or guard
     * invalidation inside the handler** — which is exactly the mistake a revocation fix makes, and
     * is why it is kept. It is NOT evidence that a real cookie session survives; that would need a
     * driven login, and this suite has no storefront-login harness.
     */
    #[Test]
    public function test_the_shoppers_own_browser_session_survives_the_change(): void
    {
        [$store, $customer] = $this->world();

        $this->asAShopper($customer)->post("/{$store->slug}/customer_password_change", [
            'old_password' => self::OLD_PW,
            'new_password' => self::NEW_PW,
            'new_password_confirmation' => self::NEW_PW,
        ]);

        $this->assertTrue(auth('customers')->check(),
            'the handler signed the shopper out of their own session. The revocation must end OTHER '
            . 'sessions: no `AuthenticateSession` middleware is registered in this application, so '
            . 'nothing about a rotated remember_token or a new hash should evict this one — only an '
            . 'explicit logout can, and that is what this asserts.');

        $this->assertSame((int) $customer->id, (int) auth('customers')->id(),
            'the session is authenticated as somebody else after the change.');

        /* A route INSIDE the authenticated group: it must not land on the login screen. */
        $inside = $this->get("/{$store->slug}/my-account");

        $this->assertNotSame(
            route('customer.login', $store->slug),
            $inside->headers->get('Location'),
            'the shopper was redirected to the storefront login after changing their own password.'
        );
    }

    // =============================================================================================
    //  THE API DOOR — everything except the token in the caller's hand
    // =============================================================================================

    #[Test]
    public function test_the_api_change_revokes_the_other_sessions_and_keeps_the_callers_own(): void
    {
        [$store, $customer] = $this->world();
        [$first, $second, $third] = $this->threeTokens($customer);

        $response = $this->withHeader('Authorization', 'Bearer ' . $second)
            ->postJson("/api/{$store->slug}/change-password", ['password' => self::NEW_PW]);

        $this->assertSame(1, $response->json('status'), 'premise: the change itself was refused: '
            . (string) $response->getContent());

        $this->assertSame([$this->idOf($second)], $this->tokenIds($customer), sprintf(
            "F1: the API change path left %d session(s) on the account.\n\n"
            . 'Every token but the presented one must go, and the presented one must stay — delete '
            . 'it and the caller is logged out by their own successful request.',
            count($this->tokenIds($customer))
        ));

        $this->assertNotSame($this->idOf($first), $this->idOf($second), 'fixture sanity.');
        $this->assertNotSame($this->idOf($third), $this->idOf($second), 'fixture sanity.');
    }

    /**
     * THE SAME BEARER STILL WORKS AFTERWARDS, driven rather than inferred from a row count. A
     * surviving row is not the same claim as a working credential, and the failure mode this
     * guards is a 401 on a path a client calls.
     */
    #[Test]
    public function test_the_caller_is_not_logged_out_by_their_own_successful_change(): void
    {
        [$store, $customer] = $this->world();
        [, $second] = $this->threeTokens($customer);

        $this->withHeader('Authorization', 'Bearer ' . $second)
            ->postJson("/api/{$store->slug}/change-password", ['password' => self::NEW_PW])
            ->assertJsonPath('status', 1);

        $again = $this->withHeader('Authorization', 'Bearer ' . $second)
            ->postJson("/api/{$store->slug}/change-password", ['password' => 'a-third-value-789']);

        $this->assertNotSame(401, $again->getStatusCode(),
            'the caller\'s own token stopped authenticating after their own successful password '
            . 'change. The shipped Flutter app forces a logout on ANY 401, so this ships as "the '
            . 'app signs me out when I change my password".');
        $this->assertSame(1, $again->json('status'),
            'the second change was refused, so the surviving token is no longer usable even though '
            . 'its row is still there.');
    }

    #[Test]
    public function test_the_api_change_also_rotates_the_remember_token(): void
    {
        [$store, $customer] = $this->world();
        [$first] = $this->threeTokens($customer);
        $before = $this->rememberToken($customer->id);

        $this->withHeader('Authorization', 'Bearer ' . $first)
            ->postJson("/api/{$store->slug}/change-password", ['password' => self::NEW_PW])
            ->assertJsonPath('status', 1);

        $this->assertNotSame($before, $this->rememberToken($customer->id),
            'the API path left the remember-me cookie alive. The API RESET path rotates it for the '
            . 'same reason, and a password change in the app must not leave a browser cookie that '
            . 'the old password minted.');
    }

    /**
     * THE RESPONSE BODY DOES NOT MOVE. The storefront API's shape is what a client parses, and this
     * change must be invisible to it.
     */
    #[Test]
    public function test_the_api_response_shape_is_unchanged(): void
    {
        [$store, $customer] = $this->world();
        [$first] = $this->threeTokens($customer);

        $response = $this->withHeader('Authorization', 'Bearer ' . $first)
            ->postJson("/api/{$store->slug}/change-password", ['password' => self::NEW_PW]);

        $this->assertSame(200, $response->getStatusCode(), 'the HTTP status moved.');
        $this->assertSame(1, $response->json('status'));
        $this->assertSame('Password updated.', $response->json('message'));
        $this->assertSame('Password updated.', $response->json('data.message'));
    }

    // =============================================================================================
    //  CONTROLS — a refusal must revoke nothing
    // =============================================================================================

    #[Test]
    public function test_a_refused_web_change_revokes_nothing(): void
    {
        [$store, $customer] = $this->world();
        $this->threeTokens($customer);
        $before = $this->rememberToken($customer->id);

        $this->asAShopper($customer)->post("/{$store->slug}/customer_password_change", [
            'old_password' => 'not-the-old-password',
            'new_password' => self::NEW_PW,
            'new_password_confirmation' => self::NEW_PW,
        ]);

        $this->assertCount(3, $this->tokenIds($customer),
            'a WRONG old password revoked the account\'s sessions. Revocation belongs after the '
            . 'write, not beside the attempt — otherwise anyone who can reach the form can sign a '
            . 'shopper out of every device by guessing.');
        $this->assertSame($before, $this->rememberToken($customer->id),
            'a wrong old password rotated the remember token.');
    }

    #[Test]
    public function test_a_refused_api_change_revokes_nothing(): void
    {
        [$store, $customer] = $this->world();
        [$first] = $this->threeTokens($customer);
        $before = $this->rememberToken($customer->id);

        /* `password` is `required|string|min:8`, so a short one is refused by the validator. */
        $this->withHeader('Authorization', 'Bearer ' . $first)
            ->postJson("/api/{$store->slug}/change-password", ['password' => 'short']);

        $this->assertCount(3, $this->tokenIds($customer),
            'a REFUSED API change revoked the account\'s sessions, so an unauthenticated-shaped '
            . 'request can log a shopper out of every device.');
        $this->assertSame($before, $this->rememberToken($customer->id),
            'a refused API change rotated the remember token.');
    }

    /** A shopper's change must not touch anybody else's sessions. */
    #[Test]
    public function test_another_shoppers_sessions_are_untouched(): void
    {
        [$store, $customer] = $this->world();
        $this->threeTokens($customer);

        $sibling = Customer::forceCreate([
            'first_name' => 'Sibling', 'last_name' => 'Shopper',
            'email' => 'sibling' . uniqid() . '@example.test',
            'password' => bcrypt(self::OLD_PW), 'remember_token' => 'sibling-remember-token',
            'store_id' => $store->id, 'status' => 1,
            'billable_id' => $store->created_by, 'billable_type' => User::class,
        ]);
        $this->threeTokens($sibling);

        $this->asAShopper($customer)->post("/{$store->slug}/customer_password_change", [
            'old_password' => self::OLD_PW,
            'new_password' => self::NEW_PW,
            'new_password_confirmation' => self::NEW_PW,
        ]);

        $this->assertCount(3, $this->tokenIds($sibling),
            'one shopper\'s password change revoked ANOTHER shopper\'s sessions — the revocation is '
            . 'not predicated on the account it belongs to.');
        $this->assertSame('sibling-remember-token', $this->rememberToken($sibling->id),
            'one shopper\'s password change rotated another shopper\'s remember token.');
    }
}
