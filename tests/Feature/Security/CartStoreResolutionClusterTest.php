<?php

namespace Tests\Feature\Security;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Store;
use App\Models\Wishlist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\StripsSourceComments;

/**
 * `P4-F003` / `P4-F008` / `P4-F013` — THE CART STORE-RESOLUTION CLUSTER, driven.
 * =================================================================================================
 *
 * Three findings in the Phase 04 register, grouped because they are one shape: a cart-adjacent
 * handler that resolves a store or a product without binding it to the principal acting.
 *
 *   `P4-F003`  `CartController::product_cartlist` never compares the session customer's
 *              `store_id` to the slug store's id, so a shopper signed in at store B can POST
 *              store A's slug and persist a `carts` row in store A carrying store B's
 *              `customer_id`.
 *   `P4-F008`  the abandoned-basket delete dereferences a null store. **HALF STALE — see below.**
 *   `P4-F013`  `CartController::get_tax_data` resolves a caller-supplied `product_id` with no
 *              store predicate, and dereferences `$store` without guarding it.
 *
 * -------------------------------------------------------------------------------------------------
 * ONE OF THE THREE IS HALF STALE, AND THAT HALF IS RECORDED AS A REFUTATION
 * -------------------------------------------------------------------------------------------------
 *
 * `P4-F008` says `abandon_carts_destroy` dereferences a null store. **It does not, any more.**
 * Read at this head, it carries BOTH guards its sibling `abandon_carts_show()` has — an
 * `empty($storeId)` refusal and a `! $store` refusal, each returning `redirect()->back()` with
 * `Data not found.` So that half was closed between the finding being written and now, and this
 * file pins it rather than asserting it: `test_the_cart_half_of_f008_is_already_guarded` fails if
 * either guard is removed again.
 *
 * **The reviewer's extension (a) is the LIVE half.** `WishlistController::destroy()` is
 * `Store::find(getCurrentStore())` immediately followed by `$store->id`, with no guard of any
 * kind — and the register already records that a pair fixed on one side stays half-closed. Both
 * halves are covered here in one change, which is what that note asked for.
 *
 * -------------------------------------------------------------------------------------------------
 * WHICH PRINCIPALS REACH THE NULL STORE, measured from `getCurrentStore()` rather than assumed
 * -------------------------------------------------------------------------------------------------
 *
 * `getCurrentStore()` returns `$user->current_store` when set; otherwise **`1` for a
 * `super admin`** — whether or not a store with id 1 exists — and otherwise the id of a store
 * `created_by` the user, or **`null`**. So two principals reach `Store::find(null|1)` → null:
 *
 *   1. a merchant or staff user with an empty `current_store` and no store of their own;
 *   2. a platform operator with an empty `current_store`, on an installation where no store
 *      carries id 1.
 *
 * This file drives (1), because it needs no assumption about which ids exist, and asserts the
 * premise — `getCurrentStore()` really answers null — rather than trusting the fixture.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THE CLUSTER'S TESTS HAVE TO BE CAREFUL OF, from this project's own record
 * -------------------------------------------------------------------------------------------------
 *
 * **`Cart` IS one of the eleven scoped models that really filter.** So a bare `Cart::find()` here
 * would answer against whichever tenant happens to be resolved rather than against the table, and
 * an "it is gone" assertion would pass whether or not a fix works — which cost a real false
 * reading once, a cart test reporting a store-B row deleted while the raw table still held it.
 * **Every cart and wishlist read below goes through `withoutGlobalScopes()` or `DB::table()`.**
 *
 * **`Product` is NOT scoped**, although `getGlobalScopes()` answers `[StoreScope]` for it — so
 * checking that would ask the wrong question, and `Product::find($id)` reaches every tenant's
 * catalogue. That is precisely `P4-F013`'s mechanism.
 *
 * **`null_tenant => 'open'`** means the scope adds no predicate when no tenant resolves, and a
 * shopper on the `customers` guard resolves none — so the scope can never be the only check.
 *
 * **A predicate built from caller input is not a tenant check.** The slug IS caller input; what
 * makes `product_cartlist` safe is comparing it to the PRINCIPAL, which is what it never did.
 */
class CartStoreResolutionClusterTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    /**
     * Sign a shopper in and PUT THE DEFAULT GUARD BACK.
     *
     * `actingAs($customer, 'customers')` also calls `shouldUse('customers')`, which makes
     * `auth()->user()` — the default guard, which `getCurrentStore()` and `StoreScope`'s tenant
     * resolver both read — answer the CUSTOMER. A storefront test run that way is tighter than
     * production, where the default guard is `web` with nobody in it, and the global scope then
     * silently substitutes for the handler's own predicate. Copied from
     * `PlatformUploaderDoorsTest::asAShopper()`, which exists for exactly this.
     */
    private function asAShopper(Customer $customer): self
    {
        $this->actingAs($customer, 'customers');
        $this->app['auth']->shouldUse('web');

        return $this;
    }

    /** A store with a product, plus its merchant. */
    /**
     * A PLAN ON THE STORE OWNER, because `get_tax_data()` DEREFERENCES IT UNGUARDED.
     *
     * `$plan = Plan::find($user->plan_id)` is followed by `$plan->shipping_method` in three
     * branches, the guest one included, with no null test — so a store whose owner has no plan
     * answers HTTP 500 on this route. `makeTenant()` sets no `plan_id`, and the first form of
     * the two HTTP cases below met exactly that: BOTH of them 500ed, the cross-store case and
     * the store's-own-product control alike.
     *
     * THE CONTROL IS WHAT CAUGHT IT, and that is the whole argument for having one. A
     * cross-tenant case that 500s satisfies "the foreign tax id did not come back" perfectly —
     * the register's own test spec warned that a null `$plan` would make this pass for the wrong
     * reason, and it was right. The control 500ed in the same run and said so.
     *
     * THE UNGUARDED `$plan` READ IS LIVE, NOT LATENT, AND MY FIRST INVESTIGATION OF IT WAS WRONG.
     *
     * I reported that I could not find a product path to a store owner with no resolvable plan. I
     * had checked plan DELETION (`PlanController::destroy()` refuses on any subscriber) and
     * `Crypt::decrypt`'s `$planId = 1` fallback, and concluded registration always sets one. It
     * does not: `RegisteredUserController` computes `$planId` and **never writes it onto the
     * user** -- zero assignments to `plan_id` in that file, measured with comments stripped, in
     * both self-registration branches -- and the file concedes it with its own `if ($plan)` guard.
     * So a self-registered merchant's `plan_id` is NULL, `Plan::find(null)` returns null, and
     * `$plan->shipping_method` is an anonymous HTTP 500 on a VALID slug. The crash is already
     * recorded in this repository as `Attempt to read property "shipping_method" on null`.
     *
     * The error was mine and it was reasoning, not instrumentation: the grep output in front of me
     * showed `plan_id` appearing once in that file, at the decrypt, and I read "computed" as
     * "persisted". Found by independent review.
     *
     * IT IS STILL NOT FIXED HERE, AND THE REASON IS AN OWNER RULING WITH A NARROWED CONDITION.
     * `docs/development/phase-2/PHASE-02-DECISION-REGISTER.md`, the section headed
     * *"D-18 - D-13: inventory security on the four named paths (owner, 2026-10-26)"*, states
     * **"The `$plan` fix stays suspended"** and then narrows what would lift it: E13's **full
     * replacement path is NOT a prerequisite** -- only the stock-security dependency must close
     * first -- after which *"`$plan` may then land as its own reviewed commit, with tests proving
     * no illegitimate decrement path was opened."* That is a materially lower bar than "finish
     * E13", and it is the bar to aim at when this is picked up.
     *
     * CITE THE DOCUMENT AND THE RULING TEXT, NOT A BARE `D-` ID, and this comment is why. An
     * earlier version named `D-13`/`D-18` alone. They are not two rulings: `D-18` is that
     * register's own SECTION number and `D-13` is the owner's decision id, double-labelled in one
     * heading. Searching for them as two ids finds neither -- and a bare `D-13` is ambiguous
     * across registers, because this branch also carries an unrelated `D-13` block in
     * `KhaltiPaymnetController` about gateway returns. Same failure as a bare line number, and the
     * same remedy as citing a METHOD: name the document and quote the sentence.
     *
     * THE DEFECT IS **LIVE, AVAILABILITY-ONLY** -- it crashes a quote, discloses nothing and
     * crosses no tenant boundary. Labelled that way so the next reader neither dismisses it as
     * latent nor helpfully repairs something an owner has held.
     */
    private function planForOwner($merchant): void
    {
        $planId = DB::table('plans')->insertGetId([
            'name' => 'cluster-plan-' . $this->uniqueFixtureRef(),
            'price' => 0, 'themes' => '[]', 'storage_limit' => '100',
            'shipping_method' => 'off',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $merchant->plan_id = $planId;
        $merchant->save();
    }

    private function storeWithProduct(string $label): array
    {
        [$merchant, $store] = $this->makeTenant();
        $this->planForOwner($merchant);

        $product = Product::forceCreate([
            'name' => 'cluster-' . $label . '-' . $this->uniqueFixtureRef(),
            'slug' => 'cluster-' . $label . '-' . $this->uniqueFixtureRef(),
            'product_stock' => 25, 'track_stock' => 1, 'variant_product' => 0,
            /* NO `final_price`: `products` has no such column -- measured, the first form of this
               fixture died on it. The cart writer computes `$product->final_price` from an
               accessor, not from a column. */
            'price' => 100, 'sale_price' => 100,
            'stock_status' => 'in_stock', 'status' => 1,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);

        return [$merchant, $store, $product];
    }

    private function shopperIn($store, string $label): Customer
    {
        $id = DB::table('customers')->insertGetId([
            'first_name' => $label, 'last_name' => 'Shopper',
            'email' => strtolower($label) . '-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('secret'),
            'store_id' => $store->id,
            'created_by' => $store->created_by,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return Customer::withoutGlobalScopes()->findOrFail($id);
    }

    /** Cart rows for a customer, read WITHOUT the global scope — see the class docblock. */
    private function cartRowsFor(int $customerId): array
    {
        return DB::table('carts')->where('customer_id', $customerId)
            ->get(['store_id', 'product_id'])->map(fn ($r) => (array) $r)->all();
    }

    /*
    |--------------------------------------------------------------------------
    | P4-F003 — the web cart writer never binds the customer to the slug store
    |--------------------------------------------------------------------------
    */

    /**
     * THE DEFECT, DRIVEN AS THE FINDING DESCRIBES IT: a shopper of store B posts store A's slug.
     *
     * The register's own coverage note is why this did not exist: the sibling authorization test
     * drives only the `callApi(...)` paths, and the API twins gate on
     * `ApiController::resolveStoreCustomer()`, so the WEB writer was the one surface nobody posted
     * as a customer of a different store.
     */
    #[Test]
    public function test_a_shopper_of_another_store_cannot_write_a_cart_row_into_this_one(): void
    {
        [, $storeA, $productA] = $this->storeWithProduct('a');
        [, $storeB] = $this->storeWithProduct('b');

        $shopperB = $this->shopperIn($storeB, 'Bee');

        $this->assertNotSame((int) $storeA->id, (int) $shopperB->store_id,
            'premise: the shopper belongs to a DIFFERENT store from the slug being posted.');

        $response = $this->asAShopper($shopperB)
            ->post('/' . $storeA->slug . '/product_cart', [
                'product_id' => $productA->id,
                'qty' => 1,
                'variant_id' => 0,
            ]);

        $this->assertNotSame(500, $response->getStatusCode(),
            'premise: the handler did not throw. A 500 would satisfy the row assertion below '
            . 'just as well as a refusal does.');

        $rows = $this->cartRowsFor((int) $shopperB->id);

        $this->assertSame([], $rows, sprintf(
            "P4-F003: a shopper of store %d wrote a `carts` row into store %d by posting its slug.\n"
            . "  rows: %s\n\n"
            . 'The handler takes its tenant from the URL slug and its principal from the '
            . '`customers` session guard and never compares the two, so the row carries this '
            . "store's `store_id` and the other store's `customer_id`. "
            . '`PaymentController::processOrder()` then carries that foreign customer id onto an '
            . 'order in this store. The sibling `WishlistController::product_wishlist()` already '
            . 'makes the comparison, and so do all four API twins through '
            . '`ApiController::resolveStoreCustomer()`.',
            $shopperB->store_id,
            $storeA->id,
            json_encode($rows)
        ));
    }

    /**
     * THE LEGITIMATE CASE MUST STILL WORK — the half that stops the fix being "refuse everything",
     * and the one a one-sided test would have passed.
     */
    #[Test]
    public function test_a_shopper_of_this_store_can_still_fill_their_basket(): void
    {
        [, $store, $product] = $this->storeWithProduct('own');
        $shopper = $this->shopperIn($store, 'Own');

        $response = $this->asAShopper($shopper)
            ->post('/' . $store->slug . '/product_cart', [
                'product_id' => $product->id,
                'qty' => 1,
                'variant_id' => 0,
            ]);

        $this->assertNotSame(500, $response->getStatusCode(), 'the legitimate add threw');

        $rows = $this->cartRowsFor((int) $shopper->id);

        $this->assertCount(1, $rows, sprintf(
            'A shopper adding their OWN store\'s product to their OWN basket was refused. '
            . 'Status %d, body: %s',
            $response->getStatusCode(),
            substr((string) $response->getContent(), 0, 200)
        ));

        $this->assertSame((int) $store->id, (int) $rows[0]['store_id']);
    }

    /**
     * AND A CUSTOMER ROW WITH A NULL `store_id` IS STILL TOLERATED, deliberately and not by
     * accident: `ApiController::resolveStoreCustomer()`'s own docblock records the legacy-row count
     * as a measurement still owed rather than a closed question, and the wishlist sibling tolerates
     * it for that reason. Narrowing it here would be a different decision taken quietly.
     */
    #[Test]
    public function test_a_legacy_customer_with_no_store_is_not_refused(): void
    {
        [, $store, $product] = $this->storeWithProduct('legacy');
        $shopper = $this->shopperIn($store, 'Legacy');

        DB::table('customers')->where('id', $shopper->id)->update(['store_id' => null]);
        (new Customer)->flushCache();
        $reloaded = Customer::withoutGlobalScopes()->findOrFail($shopper->id);

        $this->assertNull($reloaded->store_id, 'premise: the cached row would hide this.');

        $this->asAShopper($reloaded)
            ->post('/' . $store->slug . '/product_cart', [
                'product_id' => $product->id, 'qty' => 1, 'variant_id' => 0,
            ]);

        $this->assertCount(1, $this->cartRowsFor((int) $reloaded->id),
            'P4-F003: a customer row with a NULL `store_id` was refused. That narrows a tolerance the API '
            . 'helper and the wishlist sibling both keep on purpose.');
    }

    /*
    |--------------------------------------------------------------------------
    | P4-F008 — the null store, and the half that is already closed
    |--------------------------------------------------------------------------
    */

    /**
     * THE REFUTATION, PINNED RATHER THAN ASSERTED. `P4-F008`'s headline names
     * `abandon_carts_destroy`, and that handler already carries both of its sibling's guards. This
     * case fails if either is removed, so the register's refutation cannot decay into a false
     * "still open".
     */
    #[Test]
    public function test_the_cart_half_of_f008_is_already_guarded(): void
    {
        $source = $this->sourceWithoutComments(base_path('app/Http/Controllers/CartController.php'));

        $start = strpos($source, 'function abandon_carts_destroy');
        $this->assertNotFalse($start, 'the handler P4-F008 names is gone');

        $next = strpos($source, 'public function', $start + 10);
        $body = $next === false ? substr($source, $start) : substr($source, $start, $next - $start);

        $this->assertStringContainsString('empty($storeId)', $body,
            '`abandon_carts_destroy` has lost the `empty($storeId)` refusal that made P4-F008\'s '
            . 'cart half stale. If that guard is going, the finding is live again.');

        $this->assertStringContainsString('! $store', $body,
            '`abandon_carts_destroy` has lost its null-store refusal.');
    }

    /**
     * THE LIVE HALF: the wishlist twin, which has neither guard.
     *
     * Driven with a principal that resolves NO store, and the premise is asserted rather than
     * assumed — `makeStaff()` copies the owner's `current_store`, so a fixture that forgot to
     * override it would resolve a store and the dereference would never fire.
     */
    #[Test]
    public function test_a_storeless_caller_deleting_a_wishlist_is_refused_rather_than_500ed(): void
    {
        [, $store, $product] = $this->storeWithProduct('wish');
        $shopper = $this->shopperIn($store, 'Wish');

        /* A REAL product id: `wishlists.product_id` carries a foreign key, which the first form of
           this fixture tripped by passing a literal 1. */
        $wishlist = Wishlist::forceCreate([
            'customer_id' => $shopper->id,
            'product_id' => $product->id,
            'store_id' => $store->id,
        ]);

        $storeless = $this->makeMerchant(['current_store' => null]);
        $this->grantPermission($storeless, 'Delete Wishlist');

        $this->actingAs($storeless);

        /*
         * THE PERMISSION IS A PREMISE, AND WITHOUT IT THIS CASE CAN PASS AGAINST THE VULNERABLE
         * CODE. `destroy()`'s own `else` branch returns `redirect()->back()->with('error',
         * 'Permission denied.')` -- a 302, no 500, row intact -- which satisfies all three
         * assertions below with the fix reverted, if `isAbleTo('Delete Wishlist')` is false here.
         * It is not obviously true: `grantPermission()` builds the role with
         * `store_id = $user->current_store`, and this fixture's `current_store` is deliberately
         * NULL. The mutation run shows the premise holds TODAY -- reverting the guards fails this
         * case, which could not happen if the `else` branch were taken -- but nothing asserted it,
         * so a change to `grantPermission()` or to Laratrust's role lookup would turn this case
         * into a tautology silently. Raised by independent review.
         */
        $this->assertTrue($storeless->isAbleTo('Delete Wishlist'),
            'premise: the caller must HOLD `Delete Wishlist`, or `destroy()` answers from its '
            . 'permission `else` branch and this case stops measuring the store guard at all. '
            . 'Note `isAbleTo`, not `can` -- Laratrust runs with `permissions_as_gates => false`, '
            . 'so `$user->can()` is always false here.');

        $this->assertNull(getCurrentStore(),
            'premise: this caller must resolve NO store, or the dereference never fires and this '
            . 'test passes for the wrong reason. `getCurrentStore()` falls back to a store '
            . '`created_by` the user, so the merchant must own none.');

        $response = $this->actingAs($storeless)
            ->from('/wishlist')
            ->delete('/wishlist/' . $shopper->id);

        $this->assertNotSame(500, $response->getStatusCode(), sprintf(
            '`WishlistController::destroy()` met a 500 for a caller with no resolvable store. It '
            . 'is `Store::find(getCurrentStore())` followed immediately by `$store->id`, with no '
            . 'guard — while its own neighbour `abandon_wish_emailsend()` carries an explicit '
            . '`empty($storeId)` refusal and the cart twin carries two. The screen submits a real '
            . 'DELETE form rather than AJAX, so the merchant meets a full error page. Status: %d',
            $response->getStatusCode()
        ));

        $this->assertSame(302, $response->getStatusCode(),
            'the refusal should be the redirect-with-error its siblings return');

        /*
         * AND THE REFUSAL IS KEYED ON ITS REASON, not its status. `Data not found.` is the store
         * guard speaking; `Permission denied.` is the permission branch. Both are 302s with the
         * row intact, so the status alone cannot tell "refused for the right reason" from
         * "never reached the code under test" -- which is CLAUDE.md's rule verbatim and the
         * second half of the same review finding.
         */
        $response->assertSessionHas('error', __('Data not found.'));

        $this->assertNotNull(
            Wishlist::withoutGlobalScopes()->find($wishlist->id),
            'the refusal deleted the row anyway. Read WITHOUT the global scope: `Wishlist` reads '
            . 'would otherwise answer against whichever tenant resolved.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | P4-F013 — the unscoped product, and the unguarded store
    |--------------------------------------------------------------------------
    */

    /**
     * THE MECHANISM, DRIVEN: a caller-supplied `product_id` belonging to another store resolves.
     *
     * **WHAT THIS DOES NOT CLAIM.** The finding's `sale_price` disclosure is **structurally
     * blocked** on data this application writes, and the reviewer's correction is confirmed here by
     * measurement: `TaxMethod` has exactly **one** writer in the whole tree
     * (`TaxMethodController::store()`), and it forces every `tax_methods.tax_id` to a `taxes` row
     * of the same store — so an attacker cannot make a victim's product carry their own store's tax
     * id. This case therefore asserts the PREDICATE, not a disclosure: the handler must not resolve
     * a product outside the slug store at all, whatever it would then do with it.
     */
    #[Test]
    public function test_the_tax_handler_does_not_resolve_another_stores_product(): void
    {
        [, $storeA] = $this->storeWithProduct('tax-a');
        [, , $productB] = $this->storeWithProduct('tax-b');

        $this->assertNotSame((int) $storeA->id, (int) $productB->store_id,
            'premise: the product belongs to a different store from the slug.');

        $resolved = \App\Http\Controllers\CartController::productForTaxLookup(
            $productB->id,
            (int) $storeA->id
        );

        $this->assertNull($resolved, sprintf(
            'P4-F013: `get_tax_data` resolved store %d\'s product while answering for store %d. `Product` '
            . 'is absent from `config/tenancy.php`\'s `scoped_models`, so no global scope adds a '
            . 'predicate for ANY principal, and no middleware, validator or policy on '
            . '`{storeSlug?}/get-tax-data` constrains it.',
            $productB->store_id,
            $storeA->id
        ));
    }

    /** AND THE SLUG STORE'S OWN PRODUCT STILL RESOLVES — otherwise the fix breaks every quote. */
    #[Test]
    public function test_the_tax_handler_still_resolves_this_stores_own_product(): void
    {
        [, $store, $product] = $this->storeWithProduct('tax-own');

        $resolved = \App\Http\Controllers\CartController::productForTaxLookup(
            $product->id,
            (int) $store->id
        );

        $this->assertNotNull($resolved,
            'P4-F013 positive control: the slug store\'s own product no longer resolves, so every tax quote on '
            . 'this surface would fall through to the no-product branch');

        $this->assertSame((int) $product->id, (int) $resolved->id);
    }

    /**
     * THE SECOND HALF OF F013: an unknown slug is a null `$store`, and the handler dereferences
     * `$store->created_by` on the very next line.
     *
     * Reachable without signing in — the route's stack is `[web, ActiveTheme, themelanguage]`.
     */
    #[Test]
    public function test_an_unknown_slug_does_not_crash_the_tax_handler(): void
    {
        $slug = 'no-such-store-' . $this->uniqueFixtureRef();

        $this->assertNull(Store::where('slug', $slug)->first(),
            'premise: no store carries this slug, so `getStore()` returns null.');

        $response = $this->post('/' . $slug . '/get-tax-data', ['product_id' => 1]);

        $this->assertNotSame(500, $response->getStatusCode(), sprintf(
            'P4-F013: `get_tax_data` met a 500 for an unknown slug: it does `$store = getStore($slug)` and '
            . 'then `$store->created_by` on the next line with no guard. Status: %d',
            $response->getStatusCode()
        ));
    }

    /**
     * THE CENSUS, AND IT FOUND TWO MORE MEMBERS THAN THE FINDING NAMED.
     * =============================================================================================
     *
     * `P4-F013`'s second half is "an unknown slug is a null `$store` and the next line
     * dereferences it". That is not a property of `get_tax_data`; it is a property of EVERY
     * handler in the file that takes a `$slug` and resolves a store from it. Enumerated rather
     * than grepped for, the file holds FOUR, and when this census was first run TWO were
     * unguarded: `get_tax_data` (the finding's own) and `get_shipping_data`, plus
     * `get_shipping_method`, which reaches `$store->id` inside a branch after an initial
     * `$store->id ?? 0`. All three sit in the same `routes/customer.php` group as the handler
     * `CartHandlersOnAnUnknownSlugTest` already covers, on the same `[web, ActiveTheme,
     * themelanguage]` stack, so they were reachable by the same unauthenticated POST.
     *
     * ENUMERATES THE SAFE SET, which is this project's rule and the reason the census is worth
     * more than the two fixes. A census keyed on dangerous spellings is always short by the one
     * nobody thought of — a concatenation census keyed on `'literal' . $var` reported ONE dynamic
     * raw-SQL site where there were FIFTEEN. So the whitelist here is the GUARD shape: a handler
     * is safe only if its body carries an `if` on `empty($store)`, `! $store`, `$store == null`
     * or `is_null($store)`. Anything else is unguarded BY DEFAULT, including a spelling nobody
     * has written yet, and a fifth handler added without a guard fails this test rather than
     * joining the family silently.
     *
     * COMMENTS ARE STRIPPED. This file's own fix notes quote the handler names and the condition
     * they guard, and a census that reads comments can be satisfied by prose about the thing it
     * measures — eight times in this repository, four of them in one day.
     *
     * The POPULATION is asserted too, in both directions. A census that silently finds zero
     * handlers passes, and that is the shape that makes a ratchet worthless.
     */
    #[Test]
    public function test_every_slug_resolving_cart_handler_guards_its_store(): void
    {
        $source = $this->sourceWithoutComments(base_path('app/Http/Controllers/CartController.php'));

        /* Split on method declarations so each body is weighed on its own. A census over the
           whole 3,000-line file would answer "does a guard exist anywhere", which is how a
           mutation dropping one component's rule survived behind another component's copy. */
        /* The modifier group matches `static` and `final` too. It did not at first, and the
           consequence is the kind of quiet wrongness a census is supposed to prevent: a
           `public static function` is then not seen as a boundary, so its body folds into the
           PRECEDING method's segment and could lend that method a guard it does not have. The
           seam this very change added is static. */
        $parts = preg_split(
            '/\n    (?:(?:public|protected|private|static|final|abstract)\s+)*function\s+(\w+)\s*\(([^)]*)\)/',
            $source,
            -1,
            PREG_SPLIT_DELIM_CAPTURE
        );

        $guarded = [];
        $unguarded = [];

        for ($i = 1; $i + 2 <= count($parts); $i += 3) {
            [$name, $params, $body] = [$parts[$i], $parts[$i + 1], $parts[$i + 2] ?? ''];

            /*
             * KEYED ON `getStore(`, NOT ON THE PARAMETER SPELLING, and the first version of this
             * census got that wrong in exactly the way this file lectures about. It filtered on
             * `str_contains($params, '$slug')`, so it could never see `cart_list_sidebar(...,
             * $storeSlug)` or `change_cart(..., $storeSlug)` -- `"$storeSlug"` does not contain
             * `"$slug"` -- nor `cart_remove()`, which takes no slug parameter at all and reads
             * `$request->route('storeSlug')`. Three handlers in THIS VERY FILE were outside a
             * population whose whole purpose was to be exhaustive, and a new handler written in
             * either spelling already present here would have joined the family silently.
             * The rule this breaks is the one this project states as "enumerate the safe set":
             * a filter keyed on one spelling of the thing you are looking for is short by every
             * other spelling. Raised by independent review.
             */
            if (! preg_match('/getStore\s*\(/', $body)) {
                continue;
            }

            $hasGuard = (bool) preg_match(
                '/if\s*\(\s*(empty\(\s*\$store\s*\)|!\s*\$store\b|\$store\s*==\s*null|is_null\(\s*\$store\s*\))/',
                $body
            );

            /*
             * NEVER DEREFERENCING IS ALSO SAFE, and saying otherwise would make this ratchet cry
             * wolf. `change_cart()` resolves a store and never reads a property off it, so it
             * cannot meet the null dereference this census is about; demanding a guard there
             * would be a false alarm, and a ratchet that fires on a non-defect gets disabled.
             *
             * THE LIMIT, STATED RATHER THAN HIDDEN: this is a source census, so it sees
             * `$store->x` in the handler's own body. A handler that passes a bare `$store` to a
             * callee which dereferences it would read as safe here. No handler in the population
             * does that today; a transitive version of this question needs a different
             * instrument than a regex over one file.
             */
            /* `->` AND `[`: `$store['id']` is a read on null exactly as `$store->id` is, and
               keying only on the arrow would file such a handler under "never dereferences" and
               exempt it while it still answers 500. One character class, and it is the same
               spelling-blindness this file has now been bitten by four times. */
            $dereferences = (bool) preg_match('/\$store\s*(->|\[)/', $body);

            ($hasGuard || ! $dereferences) ? $guarded[] = $name : $unguarded[] = $name;
        }

        $population = count($guarded) + count($unguarded);

        /*
         * SEVEN, re-measured after the spelling filter was removed: `cart_list_sidebar`,
         * `cart_remove`, `change_cart`, `product_cartlist`, `get_shipping_method`,
         * `get_shipping_data`, `get_tax_data`. The first version of this census asserted FOUR.
         *
         * A RAW RE-COUNT SAID EIGHT AND WAS WRONG, AND THE REASON I FIRST GAVE FOR IT WAS ALSO
         * WRONG -- corrected here by independent review, because a false measurement in a
         * docblock about measurement discipline is the same class of error as a stale citation.
         *
         * I reported that the eighth was `cartClear()`, matched by a `getStore(` inside a comment.
         * Re-measured at this head: **`cartClear()` contains no `getStore` token at all**, in code
         * or in comment, and every comment occurrence in the file falls inside one of the seven --
         * so even a comment-reading scan finds seven. The real fault was in the quick `awk` I used
         * to attribute lines to methods: it carried the last-seen `function` line forward and
         * mis-attributed a match to the wrong declaration.
         *
         * THE DISTINCTION IS THE POINT, not a quibble. Mis-attribution and comment-reading fail
         * differently: stripping comments does nothing about the first, and I drew the wrong lesson
         * from my own error by filing it under the trap I had just been thinking about. The
         * defensible claim is the narrow one -- **the quick scan was wrong and the parsed census
         * was right** -- which is an argument for the instrument, not for a particular bug in it.
         */
        $this->assertSame(7, $population, sprintf(
            'the census found %d store-resolving handlers in `CartController`, not the 7 measured '
            . 'when this was last re-keyed. If a handler was added, guard it and raise this '
            . 'figure; if one was removed or renamed, lower it. A census that finds nothing also '
            . 'passes, which is why this is asserted rather than left implicit. Found: %s',
            $population,
            $population === 0 ? '(none)' : implode(', ', array_merge($guarded, $unguarded))
        ));

        $this->assertSame([], $unguarded, sprintf(
            'P4-F013 census: these handlers resolve a store from a caller-supplied slug and dereference it with '
            . 'no guard: %s. `getStore($slug)` is `Store::where(\'slug\', ...)->first()` and '
            . 'returns null for a slug no store carries, so each is an unauthenticated HTTP 500 '
            . 'on a POST. Refuse in the shape the file already uses — a `status: 0` JSON envelope '
            . 'the storefront script reads — never an exception.',
            implode(', ', $unguarded)
        ));
    }

    /**
     * AND THE TWO THE CENSUS FOUND ARE DRIVEN, not left to the source assertion.
     *
     * A census proves the guard is written; only a request proves it is reached. Both of these
     * were measured at HTTP 500 before the guard and are the reason the census exists.
     */
    #[Test]
    public function test_the_shipping_handlers_do_not_crash_on_an_unknown_slug(): void
    {
        $slug = 'no-such-store-' . $this->uniqueFixtureRef();

        $this->assertNull(Store::where('slug', $slug)->first(),
            'premise: no store carries this slug, so `getStore()` returns null.');

        foreach (['get-shipping-data', 'shipping-method'] as $path) {
            $response = $this->post('/' . $slug . '/' . $path, ['product_id' => 1]);

            $this->assertNotSame(500, $response->getStatusCode(), sprintf(
                '`%s` met a 500 for an unknown slug. Same shape as `get_tax_data`: '
                . '`getStore($slug)` then a dereference. Status: %d',
                $path,
                $response->getStatusCode()
            ));
        }
    }

    /**
     * THE HTTP JAW OF F013(a), AND IT IS A DIFFERENT QUESTION FROM THE SEAM TEST.
     * =============================================================================================
     *
     * `test_the_tax_handler_does_not_resolve_another_stores_product` calls
     * `CartController::productForTaxLookup()` directly, which proves the PREDICATE is right. It
     * does not prove the HANDLER uses it — a seam nobody calls passes that test forever. The
     * census proves the call site is written; only a request proves what comes back.
     *
     * This drives the branch that was unconditionally live: the GUEST path, no sign-in needed,
     * which echoes `$Product->tax_id` as `tax_id_value`. Before the fix, posting store B's
     * `product_id` to store A's slug returned STORE B's tax id — a cross-tenant read of one
     * column, and an existence oracle over any store's catalogue, for an anonymous caller.
     *
     * NOT A `sale_price` DISCLOSURE, and the register's reviewer was right to refute that half.
     * Re-measured for this change: the multiplying branch needs `count($taxs) > 0` where `$taxs`
     * is keyed on the foreign product's `tax_id` AND `store_id = <the slug store>`, and
     * `TaxMethodController::store()` — the only `TaxMethod` writer in the tree, with `update()`
     * never touching `tax_id` — resolves the group through
     * `Tax::where('store_id', getCurrentStore())`. So the collision needs legacy or imported
     * data, not anything the product can write. This case asserts the live read; it does not
     * claim the price one.
     */
    #[Test]
    public function test_the_tax_handler_does_not_echo_another_stores_tax_id(): void
    {
        [, $storeA] = $this->storeWithProduct('echo-a');
        [, , $productB] = $this->storeWithProduct('echo-b');

        /* A tax id store A can never own. The value need not name a real `taxes` row for this
           assertion: what is being measured is whether the handler reads the FOREIGN product at
           all, and `tax_id_value` is echoed from `$Product->tax_id` with no join. */
        DB::table('products')->where('id', $productB->id)->update(['tax_id' => 4242]);
        (new Product)->flushCache();

        $this->assertSame(4242, (int) Product::withoutGlobalScopes()->findOrFail($productB->id)->tax_id,
            'premise: the raw write must be visible to Eloquent, or this measures the cached row. '
            . '`Product` is `Cachable`.');

        $response = $this->post('/' . $storeA->slug . '/get-tax-data', [
            'product_id' => $productB->id,
            'tax_id_value' => 0,
        ]);

        $this->assertNotSame(500, $response->getStatusCode(),
            'the handler crashed, so this case cannot speak to the disclosure');

        $body = (array) $response->json();

        $this->assertNotSame(4242, (int) ($body['tax_id_value'] ?? 0), sprintf(
            'P4-F013: store %d\'s tax id came back from store %d\'s tax endpoint, so the handler still '
            . 'resolves a caller-supplied `product_id` across tenants. Body: %s',
            $productB->store_id,
            $storeA->id,
            json_encode($body)
        ));
    }

    /** POSITIVE CONTROL AT THE SAME LEVEL — the store's own product must still be read. */
    #[Test]
    public function test_the_tax_handler_still_echoes_this_stores_own_tax_id(): void
    {
        [, $store, $product] = $this->storeWithProduct('echo-own');

        DB::table('products')->where('id', $product->id)->update(['tax_id' => 4343]);
        (new Product)->flushCache();

        $response = $this->post('/' . $store->slug . '/get-tax-data', [
            'product_id' => $product->id,
            'tax_id_value' => 0,
        ]);

        $this->assertNotSame(500, $response->getStatusCode(),
            'the handler crashed on a legitimate quote for the store\'s own product');

        $body = (array) $response->json();

        $this->assertSame(4343, (int) ($body['tax_id_value'] ?? 0), sprintf(
            'P4-F013 positive control: the store\'s OWN product no longer resolves through the handler, so every legitimate '
            . 'quote falls through to the caller-supplied `tax_id_value` branch. Without this '
            . 'control, a fix that refuses every product satisfies the case above. Body: %s',
            json_encode($body)
        ));
    }

    /**
     * THE REFUSAL MUST BE LEGIBLE TO THE SHOPPER, AND THE FIRST VERSION OF THIS FIX WAS NOT.
     * =============================================================================================
     *
     * This case exists because the fix above shipped a live, user-visible regression that every
     * other assertion in this file was blind to. The guard returned
     * `response()->json(['status' => 0, 'message' => ...])`, which is a correct refusal and a
     * broken one: `public/assets/js/front-theme.js` reads `response.data.count` on the FIRST line
     * of the add-to-cart success handler, BEFORE it tests `status`, so an envelope with no `data`
     * key threw a TypeError and aborted the handler. The shopper got no toast, no count update
     * and a dead button with no explanation.
     *
     * THE VICTIM IS AN ORDINARY PERSON. The `customers` cookie is per-host and storefronts are
     * path-prefixed, so somebody holding an account at one store who browses another is signed in
     * on that guard -- correctly refused by the fix, and entitled to be told why.
     *
     * SO THE ASSERTION IS ON `data.message`, THE KEY THE CLIENT PARSES, not on the status. Every
     * other refusal in the handler returns `Utility::error(['message' => ...])`, which renders
     * `{status, message, data: {message}}`; `BilingualCartCheckoutHarnessTest` already pins
     * `data.message` for those. A status-only assertion is exactly what let this through: the
     * refusal WAS a 200 with `status: 0`, and the row WAS absent, and the feature was broken.
     */
    #[Test]
    public function test_the_cross_store_refusal_is_readable_by_the_storefront_client(): void
    {
        [, $storeA, $productA] = $this->storeWithProduct('envelope-a');
        [, $storeB] = $this->storeWithProduct('envelope-b');
        $shopperB = $this->shopperIn($storeB, 'Envelope');

        $response = $this->asAShopper($shopperB)
            ->post('/' . $storeA->slug . '/product_cart', [
                'product_id' => $productA->id, 'qty' => 1, 'variant_id' => 0,
            ]);

        $body = (array) $response->json();

        $this->assertSame(0, (int) ($body['status'] ?? -1),
            'the refusal must still be `status: 0` — HTTP 200 with a status flag is what this '
            . 'route and the Flutter client both expect; a 401 here would force a logout in the '
            . 'shipped app.');

        $this->assertArrayHasKey('data', $body, sprintf(
            'the refusal carries no `data` key, so `front-theme.js` throws on `response.data.count` '
            . 'BEFORE it reads `status` and the shopper sees nothing at all — no toast, dead '
            . 'button. Body: %s',
            json_encode($body)
        ));

        $this->assertIsString($body['data']['message'] ?? null, sprintf(
            'the refusal carries no `data.message`, which is the key the add-to-cart success '
            . 'handler renders into the error toast. Use `Utility::error([\'message\' => ...])`, '
            . 'as every other refusal in this handler does. Body: %s',
            json_encode($body)
        ));

        $this->assertNotSame('', trim((string) $body['data']['message']),
            'the message is empty, so the toast would render blank');
    }

    /**
     * THE SAME ENVELOPE FOR THE UNKNOWN-SLUG GUARD IN THE SAME HANDLER (`P4-F007`, inherited).
     *
     * It had the identical mismatch and the identical consumer, and it is fixed in the same
     * change — a refusal shape is a property of the endpoint, not of the finding that happened
     * to add one guard.
     */
    #[Test]
    public function test_the_unknown_slug_refusal_is_readable_by_the_same_client(): void
    {
        $slug = 'no-such-store-' . $this->uniqueFixtureRef();

        $this->assertNull(Store::where('slug', $slug)->first(), 'premise: no store owns this slug.');

        $body = (array) $this->post('/' . $slug . '/product_cart', [
            'product_id' => 1, 'qty' => 1, 'variant_id' => 0,
        ])->json();

        $this->assertIsString($body['data']['message'] ?? null, sprintf(
            '`product_cartlist`\'s unknown-slug refusal carries no `data.message`, so the same '
            . 'TypeError aborts the client handler. Body: %s',
            json_encode($body)
        ));
    }
}
