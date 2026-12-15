<?php

namespace Tests\Unit\Commerce;

use App\Models\Customer;
use App\Models\Store;
use App\Models\User;
use App\Support\Channels\MerchantChannelAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P04-CH-01` / `CHAN-001`…`CHAN-004` — THE DOOR TO THE MERCHANT'S OWN CHANNEL SCREENS.
 * =================================================================================================
 *
 * Every obligation of §04-G is built as an ENGINE that takes `int $storeId` as its first argument
 * and predicates every statement on it. `ChannelCatalogue::setRule()` refuses a foreign channel and
 * a foreign product; `ExternalOrderImport::importsForStore()` names the tenant in its WHERE clause.
 * So the engines are safe for any store id they are GIVEN, and the whole tenancy question for a
 * merchant-facing surface collapses into one: **where does that integer come from.**
 *
 * This is the test of that one question, because CLAUDE.md records the wrong answer costing four
 * separate defects: *"A tenant predicate built from CALLER-SUPPLIED INPUT (`$request->store_id`, a
 * query-string `store_id`) is not a tenant check — it only compares the caller's own two values."*
 *
 * -------------------------------------------------------------------------------------------------
 * AND `getCurrentStore()` IS NOT THE ANSWER EITHER, WHICH IS THE CASE THIS FILE EXISTS FOR.
 *
 * `app/Models/Concerns/BelongsToStore.php` calls `users.current_store` the *"MUTABLE,
 * ATTACKER-WRITABLE switch pointer"*, and `StoreScope`'s own docblock says the same: *"including it
 * keeps the scope keyed partly on attacker-controlled state … Fixing `current_store` integrity is
 * the authorization workstream's, not this scope's."* A merchant can reach their own user row
 * through the product. So a screen that took `getCurrentStore()` as its tenant would hand a
 * merchant who wrote another store's id into that column the OTHER merchant's channel pricing —
 * and `ChannelCatalogue` would co-operate, because it was given the integer and its job is to
 * trust it.
 *
 * `test_a_merchant_whose_switch_pointer_names_a_foreign_store_gets_their_own` is that case, and it
 * is the reason this resolver exists rather than a one-line call in the controller.
 *
 * -------------------------------------------------------------------------------------------------
 * THE REFUSALS ARE ASSERTED BY REASON, NEVER BY NULLITY. CLAUDE.md: *"key a refusal assertion on
 * the REASON"* — three different facts (not a panel principal, no permission, no store) would
 * otherwise be one `null`, and a resolver that refused everything would pass a test that only
 * asked whether it refused.
 */
final class MerchantChannelAccessTest extends SecurityTestCase
{
    use RefreshDatabase;

    private function access(): MerchantChannelAccess
    {
        return new MerchantChannelAccess();
    }

    /** @return array{0: User, 1: Store} */
    private function merchantWithStore(): array
    {
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant);

        $merchant->current_store = $store->id;
        $merchant->save();

        return [User::find($merchant->id), $store];
    }

    // ---- THE ADMITTED PRINCIPALS ----------------------------------------------------------- //

    public function test_a_merchant_holding_the_permission_resolves_their_own_store(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $this->grantPermission($merchant, MerchantChannelAccess::PERMISSION);

        $merchant = User::find($merchant->id);

        $this->assertNull(
            $this->access()->refusalFor($merchant),
            'a merchant holding the permission, with a store of their own, was refused'
        );
        $this->assertSame($store->id, $this->access()->storeIdFor($merchant));
    }

    public function test_a_staff_member_resolves_their_employers_store(): void
    {
        [$owner, $store] = $this->merchantWithStore();
        $staff = $this->makeStaff($owner);
        $this->grantPermission($staff, MerchantChannelAccess::PERMISSION);

        $staff = User::find($staff->id);

        $this->assertNull($this->access()->refusalFor($staff));
        $this->assertSame(
            $store->id,
            $this->access()->storeIdFor($staff),
            '`creatorId()` resolves staff to their employer, so a staff member manages the '
            . 'employer\'s channels. Using `created_by` directly would lock every staff member out.'
        );
    }

    /**
     * CLAUDE.md: *"`isAbleTo()` alone REFUSES the platform operator"*, so the operator limb is
     * FIRST. Reversing the two is a lockout, not a tightening.
     *
     * The operator gets NO new capability from this: `ProductController` already admits them on
     * the same operator-first clause and serves their `current_store`, so an operator who can edit
     * every store's products can set those stores' channel rules. What this asserts is only that
     * they are not refused by a permission no operator row holds.
     */
    public function test_the_platform_operator_is_admitted_without_the_permission(): void
    {
        $operator = User::factory()->create([
            'type' => 'super admin',
            'created_by' => 1,
            'is_active' => 1,
            'email_verified_at' => now(),
        ]);

        $store = Store::create([
            'name' => 'Operator store',
            'email' => 'op' . $operator->id . '@example.test',
            'theme_id' => 'stylique',
            'slug' => 'op-store-' . $operator->id,
            'created_by' => $operator->id,
            'is_active' => 1,
        ]);

        $operator->current_store = $store->id;
        $operator->save();
        $operator = User::find($operator->id);

        $this->assertFalse(
            $operator->isAbleTo(MerchantChannelAccess::PERMISSION),
            'premise: the operator holds no such permission row, which is why the operator limb '
            . 'has to come first.'
        );
        $this->assertNull($this->access()->refusalFor($operator));
        $this->assertSame($store->id, $this->access()->storeIdFor($operator));
    }

    // ---- THE TENANCY CASE THIS FILE EXISTS FOR --------------------------------------------- //

    /**
     * THE DEFECT A `getCurrentStore()` SCREEN WOULD HAVE SHIPPED.
     *
     * `current_store` is attacker-writable, so it is used only to CHOOSE BETWEEN stores the
     * principal genuinely owns — exactly `Api\DashboardController::resolveOwnedStore()`'s
     * discipline, which `StoreScope` records as filtering *"BY OWNERSHIP, and deliberately NOT by
     * `current_store`"*. A pointer at a store outside the owned set is not an error to shout
     * about; it resolves to the merchant's own store, so the screen works and the foreign store is
     * unreachable.
     */
    public function test_a_merchant_whose_switch_pointer_names_a_foreign_store_gets_their_own(): void
    {
        [$victim, $victimStore] = $this->merchantWithStore();
        [$attacker, $attackerStore] = $this->merchantWithStore();
        $this->grantPermission($attacker, MerchantChannelAccess::PERMISSION);

        // The write a merchant can make through the product.
        DB::table('users')->where('id', $attacker->id)->update(['current_store' => $victimStore->id]);
        (new User)->flushCache();
        $attacker = User::find($attacker->id);

        $this->assertSame(
            $victimStore->id,
            (int) $attacker->current_store,
            'premise: the switch pointer really does name the other merchant\'s store.'
        );
        $this->assertSame(
            $attackerStore->id,
            $this->access()->storeIdFor($attacker),
            'A merchant pointed their `current_store` at another merchant\'s store and the '
            . 'resolver handed it over. Every channel engine predicates on the integer it is '
            . 'given, so this is a cross-tenant write to the other store\'s channel pricing.'
        );
        $this->assertNotSame($victimStore->id, $this->access()->storeIdFor($attacker));
    }

    /**
     * P1-SEC-67b, applied to a new door. CLAUDE.md: *"a merchant can demote their own `type`
     * through the product … which drops `creatorId()` to 1"* — the OPERATOR — *"and used to make
     * `sameTenant()` true against every merchant."* A tenant is rooted at a type-`admin` row, so a
     * demoted principal owns nothing here and is refused rather than handed the operator's store.
     */
    public function test_a_principal_whose_tenant_root_is_not_a_merchant_owns_no_store(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $this->grantPermission($merchant, MerchantChannelAccess::PERMISSION);

        // The self-demotion the product allows: type is no longer `admin`, so `creatorId()`
        // becomes `created_by` = 1, the operator.
        DB::table('users')->where('id', $merchant->id)->update(['type' => 'demoted']);
        (new User)->flushCache();
        $demoted = User::find($merchant->id);

        $this->assertSame(
            1,
            (int) $demoted->creatorId(),
            'premise: the demotion really does root this principal at the operator.'
        );
        $this->assertSame(
            MerchantChannelAccess::REFUSED_NO_STORE,
            $this->access()->refusalFor($demoted),
            'A demoted merchant resolved a store through a root that is not a type-`admin` row. '
            . 'That root is the operator and its stores are not a merchant\'s to manage.'
        );
        $this->assertNull($this->access()->storeIdFor($demoted));

        // And the store still exists: the refusal is about the ROOT, not about a missing row.
        $this->assertNotNull(Store::find($store->id));
    }

    // ---- THE REFUSALS, EACH BY ITS OWN REASON ---------------------------------------------- //

    public function test_a_shopper_is_refused_as_not_a_panel_principal(): void
    {
        $customer = Customer::create([
            'name' => 'Shopper',
            'email' => 'shopper-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('secret'),
            'store_id' => 1,
            'type' => 'customer',
        ]);

        $this->assertSame(
            MerchantChannelAccess::REFUSED_NOT_A_PANEL_PRINCIPAL,
            $this->access()->refusalFor($customer)
        );
        $this->assertNull($this->access()->storeIdFor($customer));
    }

    public function test_nobody_at_all_is_refused_as_not_a_panel_principal(): void
    {
        $this->assertSame(
            MerchantChannelAccess::REFUSED_NOT_A_PANEL_PRINCIPAL,
            $this->access()->refusalFor(null)
        );
        $this->assertNull($this->access()->storeIdFor(null));
    }

    public function test_a_merchant_without_the_permission_is_refused_for_that_reason(): void
    {
        [$merchant] = $this->merchantWithStore();

        $this->assertSame(
            MerchantChannelAccess::REFUSED_NO_PERMISSION,
            $this->access()->refusalFor($merchant),
            'A merchant with a store but no `' . MerchantChannelAccess::PERMISSION . '` grant was '
            . 'admitted. Per-channel pricing is a product-management capability and a merchant '
            . 'builds their own roles through the product.'
        );
    }

    public function test_a_merchant_with_no_store_at_all_is_refused_for_that_reason(): void
    {
        $merchant = $this->makeMerchant();
        $this->grantPermission($merchant, MerchantChannelAccess::PERMISSION);
        $merchant = User::find($merchant->id);

        $this->assertSame(
            MerchantChannelAccess::REFUSED_NO_STORE,
            $this->access()->refusalFor($merchant)
        );
    }

    /**
     * THE ORDER OF THE QUESTIONS IS ITSELF A CLAIM, and a resolver that asked them in any order
     * would pass every test above. A shopper must never be asked for a Laratrust permission —
     * `Customer` has no `isAbleTo()` and the call would be a TypeError rather than a refusal.
     */
    public function test_a_shopper_is_refused_before_any_permission_is_asked_for(): void
    {
        $customer = Customer::create([
            'name' => 'Shopper',
            'email' => 'shopper-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('secret'),
            'store_id' => 1,
            'type' => 'customer',
        ]);

        // No permission row exists at all, so a resolver that asked the permission question first
        // would either throw or answer the wrong reason.
        $this->assertSame(
            MerchantChannelAccess::REFUSED_NOT_A_PANEL_PRINCIPAL,
            $this->access()->refusalFor($customer)
        );
    }

    /**
     * And the permission is asked BEFORE the store, so a merchant with neither is told the thing
     * they can do something about. The reverse order would tell a staff member with no grant that
     * their employer has no store, which is false.
     */
    public function test_the_permission_question_comes_before_the_store_question(): void
    {
        $merchant = $this->makeMerchant();   // no permission, no store

        $this->assertSame(
            MerchantChannelAccess::REFUSED_NO_PERMISSION,
            $this->access()->refusalFor($merchant)
        );
    }
}
