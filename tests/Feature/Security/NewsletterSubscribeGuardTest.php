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
 * THE COLUMN IS NOT CHANGED TO `customer_id` BY THIS FIX, and that is deliberate: production has
 * `user_id` populated, so re-pointing the write is a schema and data decision, not a lane's. It is
 * reported instead, together with `store_id` — a declared column this handler never writes, so a
 * newsletter subscription is attributed to no store.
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

    /**
     * THE COLUMN THE HANDLER WRITES, ADDED FOR THE RUN. See the class docblock: it is a GATE F skip
     * with no migration, so without this every case below would measure a missing column instead of
     * the guard. The pattern is `CredentialBoundaryTest`'s — add it, then assert it is there.
     */
    private function giveTheTableTheProductionColumn(): void
    {
        if (! Schema::hasColumn('newsletters', 'user_id')) {
            Schema::table('newsletters', function ($table) {
                $table->string('user_id')->nullable();
            });
        }

        $this->assertTrue(Schema::hasColumn('newsletters', 'user_id'),
            'the column could not be added, so no case in this file is measuring the guard.');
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
     * THE FINDING INSIDE THE PREMISE. If a migration ever declares `user_id`, this case fails and
     * the person reading it learns that the GATE F skip has been closed — at which point the
     * column-adding helper above becomes dead and should go.
     */
    #[Test]
    public function test_premise_the_column_this_handler_writes_is_declared_by_no_migration(): void
    {
        $this->assertFalse(Schema::hasColumn('newsletters', 'user_id'),
            '`newsletters.user_id` is now declared by a migration. That is a change for the better '
            . '— it was a GATE F skip, so in every fresh environment this handler 500s on an '
            . 'undeclared column — but the helper in this file that adds it is now dead code and '
            . 'the class docblock is stale.');

        $this->assertSame(
            ['id', 'customer_id', 'email', 'store_id', 'created_at', 'updated_at'],
            Schema::getColumnListing('newsletters'),
            'the declared shape of `newsletters` has changed. Re-read it before trusting this file: '
            . 'the handler writes `user_id` and never writes `store_id`, and both halves of that are '
            . 'reported rather than fixed here.'
        );
    }

    /** The route really is ungated, which is what makes a 500 on it reachable by anyone. */
    #[Test]
    public function test_premise_the_route_is_reachable_without_signing_in(): void
    {
        $this->giveTheTableTheProductionColumn();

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
        $this->giveTheTableTheProductionColumn();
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
        $this->assertSame('0', (string) $row->user_id,
            'a merchant\'s panel session was recorded as the newsletter\'s owner. `user_id` names a '
            . 'CUSTOMER; a merchant is not one, and the `users` and `customers` id spaces are '
            . 'different tables — so a merchant id here silently names some other shopper.');
    }

    #[Test]
    public function test_a_guest_is_still_recorded_with_no_owner(): void
    {
        $this->giveTheTableTheProductionColumn();
        $email = 'guest-' . uniqid() . '@example.test';

        $this->subscribe($email);

        $row = $this->rowFor($email);

        $this->assertNotNull($row, 'a guest subscription was not recorded.');
        $this->assertSame('0', (string) $row->user_id, 'a guest must be recorded with no owner.');
    }

    /** THE CONTROL: a signed-in shopper must still be attributed. The fix must not blank everyone. */
    #[Test]
    public function test_a_signed_in_shopper_is_still_recorded_as_the_owner(): void
    {
        $this->giveTheTableTheProductionColumn();
        [$store] = $this->tenant();
        $shopper = $this->shopperIn($store);
        $email = 'shopper-' . uniqid() . '@example.test';

        $this->asAShopper($shopper)->postJson('/add-newsletter', ['email' => $email]);

        $row = $this->rowFor($email);

        $this->assertNotNull($row, 'a shopper subscription was not recorded.');
        $this->assertSame((string) $shopper->id, (string) $row->user_id,
            'the shopper is no longer attributed, so the fix traded a crash for a lost attribution. '
            . 'The principal must come from `auth(\'customers\')`, which is exactly what the broken '
            . 'branch was already reading — only the QUESTION was asked of the wrong guard.');
    }

    /**
     * THE DUAL SESSION, which is the shape that distinguishes a real fix from a lucky one: both
     * guards hold somebody, and the answer must be the SHOPPER.
     */
    #[Test]
    public function test_in_a_dual_session_the_shopper_is_the_owner_and_not_the_merchant(): void
    {
        $this->giveTheTableTheProductionColumn();
        [$store, $merchant] = $this->tenant();
        $shopper = $this->shopperIn($store);
        $email = 'dual-' . uniqid() . '@example.test';

        $this->actingAs($merchant, 'web');
        $this->asAShopper($shopper)->postJson('/add-newsletter', ['email' => $email]);

        $row = $this->rowFor($email);

        $this->assertNotNull($row, 'the dual-session subscription was not recorded.');
        $this->assertSame((string) $shopper->id, (string) $row->user_id,
            'in a dual session the owner recorded was not the shopper. This is the case a fix that '
            . 'merely swapped `auth()` for `auth()->guard(...)` by accident would get wrong.');
    }
}
