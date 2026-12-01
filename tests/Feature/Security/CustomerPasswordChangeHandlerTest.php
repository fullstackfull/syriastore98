<?php

namespace Tests\Feature\Security;

use App\Models\Customer;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Test;

/**
 * P4-F102 — A STOREFRONT PASSWORD CHANGE THAT COULD REWRITE THE MERCHANT'S `users` ROW.
 * =================================================================================================
 *
 * `AccountProfileController::password_change()` is routed inside the storefront's
 * `EnsureCustomerAuthenticated` group, so the principal is always a shopper — and the handler chose
 * its principal from REQUEST INPUT:
 *
 *     if (!empty($request->type) && ($request->type != 'admin' || $request->type != 'superadmin')) {
 *         … auth('customers') … Customer::whereId(…)->update(…)
 *     } else {
 *         … auth() … User::whereId(…)->update(…)      // the `web` guard
 *     }
 *
 * THREE DEFECTS IN FOUR LINES, and they interact, which is why the obvious repair is the wrong one.
 *
 *   1. THE CONDITION IS A TAUTOLOGY. `$x != 'admin' || $x != 'superadmin'` is TRUE for every value
 *      — no string can be both — so the whole test collapses to `!empty($request->type)`.
 *
 *   2. THE `else` ARM IS THE REACHABLE HARM, and it is reached by sending NOTHING. A shopper who
 *      omits `type` — which is what a direct post does, and the endpoint has no first-party caller
 *      to send it — lands in the arm that reads `auth()->user()`, the DEFAULT guard, which is `web`.
 *      For a plain shopper that is null, so the handler reads `->password` off null; for a visitor
 *      who also holds a panel login (registration is open and the two guards are separate sessions,
 *      so one browser holds both) it is the MERCHANT, and the storefront endpoint rewrites
 *      `users.password` while telling the shopper *"Password update succefully."*
 *
 *   3. SO REPAIRING THE `||` TO `&&` WOULD MAKE IT WORSE. That is the fix the tautology invites, and
 *      it would send `type=admin` — a value the caller supplies — into the `users` write that
 *      defect 2 is about. The branch is not a bug in its condition; the branch should not exist.
 *      This is CLAUDE.md's standing rule at a password door: derive the target from the
 *      authenticated principal, never from request input.
 *
 * NOT AN ESCALATION, AND SAYING SO IS PART OF THE FINDING. `Hash::check($request->old_password,
 * auth()->user()->password)` still gates the write on the merchant's OWN current password, so
 * nobody but that merchant can drive it. It is a confused deputy: a person holding both sessions who
 * means to change their shopper password changes their panel password instead, is told it worked,
 * and can no longer sign in to either with what they expect.
 *
 * WHAT THE FIX IS. The principal comes from `auth('customers')` unconditionally, through the same
 * `shopper($store)` predicate the rest of this controller's P1-SEC-12 repair uses — so it is also
 * refused for a shopper whose row belongs to another store, which the old customer arm never asked.
 * The route is left in place rather than deleted: it is routed, and a 500 or a silent cross-guard
 * write is a worse answer than a working password change.
 */
final class CustomerPasswordChangeHandlerTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const SHOPPER_PW = 'old-secret-123';
    private const MERCHANT_PW = 'merchant-pw-1';
    private const NEW_PW = 'new-secret-456';

    private function makeCustomerIn(Store $store, string $password = self::SHOPPER_PW): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Cust',
            'last_name' => 'Omer',
            'email' => 'cust' . uniqid() . '@example.test',
            'password' => bcrypt($password),
            'store_id' => $store->id,
            'status' => 1,
            'billable_id' => $store->created_by,
            'billable_type' => User::class,
        ]);
    }

    /**
     * A SHOPPER SESSION WITH THE DEFAULT GUARD LEFT WHERE THE PRODUCT LEAVES IT — `web`.
     *
     * MEASURED, AND THE FIRST DRAFT OF THIS FILE GOT IT WRONG. `actingAs($customer, 'customers')`
     * makes `customers` the DEFAULT guard for the rest of the request, so the handler's bare
     * `auth()->user()` resolved the SHOPPER and the confused-deputy case passed against the
     * unfixed handler — two of the six cases below read green before a line was changed. CLAUDE.md
     * records this exact trap and names `PlatformUploaderDoorsTest`'s helper as the remedy; this is
     * that helper, and without it this file would have certified the worse half of P4-F102 absent.
     */
    private function asAShopper(Customer $customer): self
    {
        $this->actingAs($customer, 'customers');
        $this->app['auth']->shouldUse('web');

        return $this;
    }

    private function storedCustomerPassword(int $id): string
    {
        /* `Customer` IS one of the eleven models the scope really filters, so a plain `find()`
           answers against whichever tenant happened to resolve rather than against the table. */
        return (string) Customer::withoutGlobalScopes()->findOrFail($id)->password;
    }

    private function storedUserPassword(int $id): string
    {
        return (string) User::withoutGlobalScopes()->findOrFail($id)->password;
    }

    // =============================================================================================
    //  THE REACHABLE CASE — `type` omitted, which is what a direct post sends
    // =============================================================================================

    #[Test]
    public function test_a_signed_in_shopper_changes_their_own_password_without_sending_type(): void
    {
        [, $store] = $this->makeTenant();
        $customer = $this->makeCustomerIn($store);

        $response = $this->asAShopper($customer)
            ->post("/{$store->slug}/customer_password_change", [
                'old_password' => self::SHOPPER_PW,
                'new_password' => self::NEW_PW,
                'new_password_confirmation' => self::NEW_PW,
                /* NO `type` KEY. That omission IS the defect: it is the `else` arm's entry. */
            ]);

        $this->assertTrue(
            Hash::check(self::NEW_PW, $this->storedCustomerPassword($customer->id)),
            "P4-F102: the shopper's own password was not rewritten. With `type` omitted the handler "
            . 'took the `else` arm and read `auth()->user()` — the DEFAULT guard, which is `web` and '
            . "is null for a shopper — so the handler answered off a null read instead of changing "
            . 'the password it was asked to change. Response: ' . $response->status()
        );
    }

    /**
     * THE SAME CASE AS JSON. The symptom differed by content negotiation — a null property read
     * becomes a 500 for one and a redirect for the other — so a test driven only one way can read
     * the defect as merely "an error" and miss that nothing was written.
     */
    #[Test]
    public function test_the_same_post_as_json_also_changes_the_shoppers_own_password(): void
    {
        [, $store] = $this->makeTenant();
        $customer = $this->makeCustomerIn($store);

        $this->asAShopper($customer)
            ->json('POST', "/{$store->slug}/customer_password_change", [
                'old_password' => self::SHOPPER_PW,
                'new_password' => self::NEW_PW,
                'new_password_confirmation' => self::NEW_PW,
            ]);

        $this->assertTrue(
            Hash::check(self::NEW_PW, $this->storedCustomerPassword($customer->id)),
            'the JSON caller got a different answer from the form caller, so the handler is still '
            . 'deciding something by content negotiation rather than by who is signed in.'
        );
    }

    // =============================================================================================
    //  THE CONFUSED DEPUTY — a storefront door must never write a `users` row
    // =============================================================================================

    #[Test]
    public function test_the_storefront_password_change_never_writes_a_users_row(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $merchant->forceFill(['password' => bcrypt(self::MERCHANT_PW)])->save();
        $customer = $this->makeCustomerIn($store);

        $before = $this->storedUserPassword($merchant->id);

        /* ONE BROWSER, BOTH SESSIONS. Registration is open and `web` and `customers` are separate
           session guards, so this is an ordinary visitor state and not a contrived one. */
        $this->actingAs($merchant, 'web');
        $this->asAShopper($customer)
            ->post("/{$store->slug}/customer_password_change", [
                'old_password' => self::MERCHANT_PW,   // the MERCHANT's, not the shopper's
                'new_password' => self::NEW_PW,
                'new_password_confirmation' => self::NEW_PW,
            ]);

        $this->assertSame($before, $this->storedUserPassword($merchant->id),
            'P4-F102: A STOREFRONT ENDPOINT REWROTE THE MERCHANT\'S `users` ROW. The handler read '
            . '`auth()->user()` — the default `web` guard — and `User::whereId(...)->update()` wrote '
            . 'to it, while answering the shopper "Password update succefully." The target must come '
            . 'from `auth(\'customers\')`, never from the default guard and never from a request key.');

        $this->assertFalse(Hash::check(self::NEW_PW, $this->storedCustomerPassword($customer->id)),
            'the shopper\'s password was changed using the MERCHANT\'s old password as proof, which '
            . 'is a worse outcome than the one this case was written for.');
    }

    /**
     * AND THE REPAIR THE TAUTOLOGY INVITES MUST NOT WORK EITHER. `type` is caller-supplied; a fix
     * that corrected `||` to `&&` would route `type=admin` into the `users` write. This case is
     * what refuses that fix.
     */
    #[Test]
    public function test_a_posted_type_cannot_steer_the_handler_at_any_value(): void
    {
        foreach (['admin', 'superadmin', 'super admin', 'customer', '1', ''] as $type) {
            [$merchant, $store] = $this->makeTenant();
            $merchant->forceFill(['password' => bcrypt(self::MERCHANT_PW)])->save();
            $customer = $this->makeCustomerIn($store);

            $before = $this->storedUserPassword($merchant->id);

            $this->actingAs($merchant, 'web');
            $this->asAShopper($customer)
                ->post("/{$store->slug}/customer_password_change", [
                    'type' => $type,
                    'old_password' => self::MERCHANT_PW,
                    'new_password' => self::NEW_PW,
                    'new_password_confirmation' => self::NEW_PW,
                ]);

            $this->assertSame($before, $this->storedUserPassword($merchant->id),
                sprintf('a posted `type` of "%s" reached the `users` write.', $type));
        }
    }

    // =============================================================================================
    //  CONTROLS — the fix must refuse, not merely stop writing
    // =============================================================================================

    #[Test]
    public function test_a_wrong_old_password_is_still_refused(): void
    {
        [, $store] = $this->makeTenant();
        $customer = $this->makeCustomerIn($store);

        $before = $this->storedCustomerPassword($customer->id);

        $response = $this->asAShopper($customer)
            ->post("/{$store->slug}/customer_password_change", [
                'old_password' => 'not-the-old-password',
                'new_password' => self::NEW_PW,
                'new_password_confirmation' => self::NEW_PW,
            ]);

        $this->assertSame($before, $this->storedCustomerPassword($customer->id),
            'the password changed without the current one, so the fix removed the proof-of-knowledge '
            . 'check along with the branch.');
        $this->assertNotSame(500, $response->status(), 'the refusal must be an answer, not a crash.');
    }

    /**
     * A SHOPPER OF ANOTHER STORE IS REFUSED, which the handler's old customer arm never asked. One
     * session cookie is domain-wide here, so a store-A shopper's session arrives on store B's
     * storefront; the shared `shopper($store)` predicate is what refuses it.
     */
    #[Test]
    public function test_a_shopper_of_another_store_is_refused_on_this_storefront(): void
    {
        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();
        $shopperOfA = $this->makeCustomerIn($storeA);

        $before = $this->storedCustomerPassword($shopperOfA->id);

        $this->asAShopper($shopperOfA)
            ->post("/{$storeB->slug}/customer_password_change", [
                'old_password' => self::SHOPPER_PW,
                'new_password' => self::NEW_PW,
                'new_password_confirmation' => self::NEW_PW,
            ]);

        $this->assertSame($before, $this->storedCustomerPassword($shopperOfA->id),
            'a store-A shopper changed their password through store B\'s storefront. The principal '
            . 'must be resolved against the route\'s store, which is what `shopper($store)` does.');
    }
}
