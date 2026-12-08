<?php

namespace Tests\Feature\Security;

use App\Models\Customer;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;

/**
 * F3 — THE SAME DEFAULT-GUARD CONFUSION, ON A ROUTE THAT IS UNGATED ON PURPOSE.
 * =================================================================================================
 *
 * Raised by the independent authorization review of the `P4-F102` fix, as the same mechanism one
 * handler along. `AccountProfileController::add_newsletter()` read:
 *
 *     if (auth()->user()) {
 *         $newsletter->user_id = auth('customers')->user()->id;
 *     } else {
 *         $newsletter->user_id = '0';
 *     }
 *
 * `auth()` is the DEFAULT guard, which is `web`. So the question asked is *"is a MERCHANT signed
 * in?"* and the answer used is *"the SHOPPER's id"*. A visitor holding only a panel session — which
 * one browser legitimately holds, because registration is open and the two guards are separate
 * sessions — takes the true branch and dereferences null. **HTTP 500 on a route that carries no
 * gate at all**, so it is reachable by anyone.
 *
 * It is the mirror image of `P4-F102`'s `else` arm: there the default guard produced the WRONG
 * principal and wrote to it; here it produces NO principal and the handler crashes on it. Same
 * cause, same fix shape — derive from `auth('customers')` and nothing else.
 *
 * -------------------------------------------------------------------------------------------------
 * AND THE TEST COULD NOT HAVE BEEN WRITTEN WITHOUT MEASURING THE SCHEMA FIRST
 * -------------------------------------------------------------------------------------------------
 *
 * `newsletters.user_id` — the column this handler writes — **is declared by no migration.** It is
 * one of the two GATE F schema skips, named as such in
 * `2026_11_02_001400_create_zid_orders_table.php`: it exists in the production database and is
 * deliberately not under version control. The declared columns are `id`, `customer_id`, `email`,
 * `store_id`, `created_at`, `updated_at` — measured, not read off the migration.
 *
 * SO IN ANY FRESH ENVIRONMENT THIS HANDLER 500s FOR EVERY CALLER, guard bug or not, because the
 * insert names a column that is not there. A Feature test that simply drove the route would have
 * gone green-for-the-wrong-reason in the opposite direction: the 500 it saw would have been the
 * missing column, not the null dereference, and "fixing" the guard would not have changed it. The
 * premise below asserts the column's ABSENCE first and then adds it, so each case measures the
 * guard and the finding is recorded where somebody will read it.
 *
 * -------------------------------------------------------------------------------------------------
 * `P01-LEDGER-MIG-04`, 2026-12-06 — THE WRITE IS NOW `customer_id`, AND THIS FILE'S OWN REASON FOR
 * LEAVING IT ALONE TURNED OUT TO BE WRONG.
 * -------------------------------------------------------------------------------------------------
 *
 * This paragraph used to read: *"THE COLUMN IS NOT CHANGED TO `customer_id` BY THIS FIX, and that
 * is deliberate: production has `user_id` populated, so re-pointing the write is a schema and data
 * decision, not a lane's."* The premise is true and the conclusion did not follow — re-pointing the
 * write requires no schema change and no data operation at all:
 *
 *   - `newsletters` ALREADY DECLARES `customer_id`, and the docblock above says `user_id` *"names a
 *     CUSTOMER"*, so the declared column is for exactly this value;
 *   - `NewsletterController::store()` — the endpoint the storefront themes actually post to —
 *     already writes `customer_id` and `store_id`;
 *   - `NewsletterDataTable` and `NewsletterExport`, the only readers, read `customer_id` and
 *     `store_id`;
 *   - and NOTHING anywhere read `user_id`. Measured across `app/`, `packages/workdo/` and
 *     `resources/`: the handler's own line was its only occurrence on this table.
 *
 * So production's populated `user_id` values are untouched — no backfill, no destructive operation
 * — and no reader loses anything, because there was no reader. **THE CASES BELOW ARE UNCHANGED IN
 * SUBSTANCE**: each still asserts WHICH PRINCIPAL is recorded, which is what F3 was about; only the
 * column they read moves, and each has gained a `store_id` assertion because that half is fixed
 * too. The column-adding helper is gone, because the handler no longer writes an undeclared column
 * — that prop existed only to keep these cases from measuring a missing column, and removing it
 * means they now drive the route exactly as production does.
 */
final class NewsletterSubscribeGuardTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** @return array{0: Store, 1: User} */
    private function tenant(): array
    {
        [$merchant, $store] = $this->makeTenant();

        return [$store, $merchant->fresh()];
    }

    private function shopperIn(Store $store): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Shopper',
            'last_name' => 'One',
            'email' => 'shopper' . uniqid() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'store_id' => $store->id,
            'status' => 1,
            'billable_id' => $store->created_by,
            'billable_type' => User::class,
        ]);
    }

    private function subscribe(string $email)
    {
        return $this->postJson('/add-newsletter', ['email' => $email]);
    }

    private function rowFor(string $email): ?object
    {
        return DB::table('newsletters')->where('email', $email)->first();
    }

    /** The default guard left where the product leaves it — `web` — with a shopper session beside it. */
    private function asAShopper(Customer $customer): self
    {
        $this->actingAs($customer, 'customers');
        $this->app['auth']->shouldUse('web');

        return $this;
    }

    // =============================================================================================
    //  PREMISES
    // =============================================================================================

    /**
     * THE PREMISE THE WHOLE FIX RESTS ON, IN BOTH DIRECTIONS, AND ITS NAME IS NOW ACCURATE.
     *
     * It used to be `test_premise_the_column_this_handler_writes_is_declared_by_no_migration`, and
     * after `P01-LEDGER-MIG-04` that name states the opposite of what it checks: the column the
     * handler writes IS declared now, and the UNDECLARED one is the one it stopped writing. The
     * claim is unchanged; the name was rotting the way a line citation rots.
     *
     * `user_id` must stay undeclared — if a migration ever declares it, somebody has guessed a type
     * GATE F forbids guessing, and this case says so. `customer_id` must stay declared, because the
     * handler now writes it and a fresh environment would otherwise 500 exactly as it used to.
     */
    #[Test]
    public function test_premise_the_handler_writes_a_declared_column_and_the_undeclared_one_stays_undeclared(): void
    {
        $this->assertFalse(Schema::hasColumn('newsletters', 'user_id'),
            '`newsletters.user_id` is now declared by a migration. It is a GATE F skip whose type was '
            . 'never measured, so declaring it is the guess GATE F exists to forbid — and the handler '
            . 'no longer needs it: it writes `customer_id`, which this table has always declared.');

        $this->assertTrue(Schema::hasColumn('newsletters', 'customer_id'),
            '`newsletters.customer_id` is gone, so the handler writes an undeclared column again and '
            . 'every fresh environment 500s on newsletter signup.');

        $this->assertSame(
            ['id', 'customer_id', 'email', 'store_id', 'created_at', 'updated_at'],
            Schema::getColumnListing('newsletters'),
            'the declared shape of `newsletters` has changed. Re-read it before trusting this file: '
            . 'the handler writes `customer_id` and `store_id`, and the cases below assert both.'
        );
    }

    /** The route really is ungated, which is what makes a 500 on it reachable by anyone. */
    #[Test]
    public function test_premise_the_route_is_reachable_without_signing_in(): void
    {

        $response = $this->subscribe('anonymous-' . uniqid() . '@example.test');

        $this->assertNotSame(401, $response->getStatusCode(), 'PREMISE: the route is now gated.');
        $this->assertNotSame(403, $response->getStatusCode(), 'PREMISE: the route is now gated.');
        $this->assertNotSame(302, $response->getStatusCode(),
            'PREMISE: the route now redirects a guest, so it is gated and F3 is not reachable '
            . 'anonymously any more.');
    }

    // =============================================================================================
    //  F3
    // =============================================================================================

    #[Test]
    public function test_a_panel_only_session_does_not_crash_the_newsletter_form(): void
    {
        [, $merchant] = $this->tenant();
        $email = 'panel-only-' . uniqid() . '@example.test';

        /* `actingAs()` with no guard IS the default guard, which is `web`. That is the whole bug. */
        $response = $this->actingAs($merchant)->postJson('/add-newsletter', ['email' => $email]);

        $this->assertNotSame(500, $response->getStatusCode(), sprintf(
            "F3: a browser holding only a PANEL session crashed the newsletter form.\n\n"
            . '`if (auth()->user())` asks about the DEFAULT guard, which is `web`, and the true '
            . "branch then reads `auth('customers')->user()->id` — null for a merchant. The route "
            . 'carries no gate, so this 500 is reachable by anyone who has ever signed into the '
            . "panel in the same browser.\n\nStatus: %d",
            $response->getStatusCode()
        ));

        $row = $this->rowFor($email);

        $this->assertNotNull($row, 'the subscription was not recorded at all.');
        $this->assertSame('0', (string) $row->customer_id,
            'a merchant\'s panel session was recorded as the newsletter\'s owner. `customer_id` names a '
            . 'CUSTOMER; a merchant is not one, and the `users` and `customers` id spaces are '
            . 'different tables — so a merchant id here silently names some other shopper.');
        $this->assertNull($row->store_id,
            'a merchant\'s panel session supplied the STORE. `add-newsletter` declares no slug, so the '
            . 'only sources are request input or the mutable default guard, and both are wrong: the '
            . 'subscriber here is not a customer of that merchant\'s store, or of any store.');
    }

    #[Test]
    public function test_a_guest_is_still_recorded_with_no_owner(): void
    {
        $email = 'guest-' . uniqid() . '@example.test';

        $this->subscribe($email);

        $row = $this->rowFor($email);

        $this->assertNotNull($row, 'a guest subscription was not recorded.');
        $this->assertSame('0', (string) $row->customer_id, 'a guest must be recorded with no owner.');
        $this->assertNull($row->store_id, 'a guest subscription must not be attributed to a store nothing could derive.');
    }

    /** THE CONTROL: a signed-in shopper must still be attributed. The fix must not blank everyone. */
    #[Test]
    public function test_a_signed_in_shopper_is_still_recorded_as_the_owner(): void
    {
        [$store] = $this->tenant();
        $shopper = $this->shopperIn($store);
        $email = 'shopper-' . uniqid() . '@example.test';

        $this->asAShopper($shopper)->postJson('/add-newsletter', ['email' => $email]);

        $row = $this->rowFor($email);

        $this->assertNotNull($row, 'a shopper subscription was not recorded.');
        $this->assertSame((string) $shopper->id, (string) $row->customer_id,
            'the shopper is no longer attributed, so the fix traded a crash for a lost attribution. '
            . 'The principal must come from `auth(\'customers\')`, which is exactly what the broken '
            . 'branch was already reading — only the QUESTION was asked of the wrong guard.');
        $this->assertSame((int) $store->id, (int) $row->store_id,
            'the subscription was not attributed to the SHOPPER\'S OWN store. That store comes from the '
            . 'authenticated principal, never from the request, and before `P01-LEDGER-MIG-04` it was '
            . 'never written at all — so every row was invisible to the merchant\'s own list.');
    }

    /**
     * THE DUAL SESSION, which is the shape that distinguishes a real fix from a lucky one: both
     * guards hold somebody, and the answer must be the SHOPPER.
     */
    #[Test]
    public function test_in_a_dual_session_the_shopper_is_the_owner_and_not_the_merchant(): void
    {
        [$store, $merchant] = $this->tenant();
        $shopper = $this->shopperIn($store);
        $email = 'dual-' . uniqid() . '@example.test';

        $this->actingAs($merchant, 'web');
        $this->asAShopper($shopper)->postJson('/add-newsletter', ['email' => $email]);

        $row = $this->rowFor($email);

        $this->assertNotNull($row, 'the dual-session subscription was not recorded.');
        $this->assertSame((string) $shopper->id, (string) $row->customer_id,
            'in a dual session the owner recorded was not the shopper. This is the case a fix that '
            . 'merely swapped `auth()` for `auth()->guard(...)` by accident would get wrong.');
        $this->assertSame((int) $store->id, (int) $row->store_id,
            'in a dual session the STORE recorded was not the shopper\'s. The merchant\'s own selected '
            . 'store is what `getCurrentStore()` would have answered here, which is why it is not used.');
    }
}
