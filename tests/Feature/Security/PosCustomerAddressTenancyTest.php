<?php

namespace Tests\Feature\Security;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;

/**
 * THE TILL RESOLVES A CUSTOMER AND THEIR ADDRESS FROM REQUEST INPUT, ON THREE DOORS.
 * =================================================================================================
 *
 * WHERE THIS CAME FROM. The `P4-F021`/`P4-F073` fix scoped every `DeliveryAddress` read on the
 * checkout and quote path and left `tests/Unit/Security/DeliveryAddressReadsArePredicatedTest`
 * behind so the statement could not come back. That ratchet's declared scope is **two files** —
 * `CartController` and `Api\ApiController` — and the sweep after that fix found three more sites
 * OUTSIDE it, all in `PosController`:
 *
 *     PosController::create()      GET  pos/create      (Route::resource('pos')->only([...]))
 *     PosController::store()       POST pos/data/store
 *     PosController::printView()   GET  printview/pos
 *
 * Each reads, byte for byte the same in all three:
 *
 *     $customer_detail = Customer::where('first_name', $request->vc_name)
 *                                ->where('store_id', $request->store_id)->first();
 *     $customer        = DeliveryAddress::where('id', '=', $customer_detail->id)
 *                                ->where('store_id', $request->store_id)->first();
 *
 * THREE PROBLEMS WERE REPORTED. DRIVING THEM SPLIT THE ANSWER THREE WAYS, and the split is the
 * finding — one limb is refuted for the principal it was reported against, one is live for a
 * principal nobody thought about, and one is live for everybody.
 *
 *   (1) A CROSS-TENANT ADDRESS READ BY AN ORDINARY MERCHANT — **REFUTED, and the mechanism that
 *       refutes it is the defect in (3).** `$request->store_id` appears in BOTH statements, so a
 *       merchant of store A who posts `store_id = B` to aim the second statement at store B has
 *       also aimed the FIRST one there: `Customer` is scoped AND carries that same explicit
 *       predicate, so it matches nothing, `$customer_detail` is null, and `$customer_detail->id`
 *       raises before the address is ever queried. Measured: `ErrorException: Attempt to read
 *       property "id" on null` in `PosController::create()`, **HTTP 500**, with no address row
 *       read at all. The two statements cannot be steered apart, because they read the same key.
 *
 *   (2) THE ADDRESS IS MATCHED ON `id` AGAINST A **CUSTOMER'S** PRIMARY KEY — **CONFIRMED, and it
 *       is a functional defect before it is a security one.** `delivery_addresses` carries a
 *       `customer_id` column with a foreign key on it, and the handler ignores it. Measured: a
 *       customer who HAS an address in this store gets a till panel whose "Shipped To" reads `-`
 *       and whose `$details['customer']` is empty, because the address's own id is not the
 *       customer's id. The row it does return, when two sequences happen to agree, is an arbitrary
 *       address that merely shares a number. `store()` then writes
 *       `purchased_products.customer_id = $cust_details->id` — an ADDRESS id into a CUSTOMER id
 *       column — so the confusion is persisted and not only rendered.
 *
 *   (3) `$customer_detail->id` IS DEREFERENCED WITH NO NULL CHECK — **CONFIRMED LIVE AND REACHABLE
 *       BY ONE KEYSTROKE.** Any `vc_name` that matches no customer of this store is an HTTP 500
 *       instead of a walk-in sale: measured on `pos/create` and on `printview/pos`.
 *
 *   (4) AND THE LIMB NOBODY REPORTED, WHICH IS THE ONLY LIVE CROSS-TENANT PATH: a principal with
 *       **no resolved store**. `CLAUDE.md`: `null_tenant => 'open'`, so when no tenant resolves the
 *       global scope **adds no predicate at all**. For a `Create Pos` holder whose `current_store`
 *       is null the `Customer` lookup is then held by NOTHING BUT `$request->store_id` — a value
 *       they chose — so both statements aim cleanly at another store and the address comes back.
 *       That is the shape `CLAUDE.md` warns about in as many words, and it is why "the scope holds
 *       it" was the wrong reading of limb (1).
 *
 * ASSERTED ON THE PANEL MARKUP, NEVER ON THE RESPONSE BODY, and that is load-bearing. The first
 * version of this file asserted `assertStringNotContainsString(FOREIGN_STREET, $response)` and
 * **reported a leak that is not there**: with `APP_DEBUG` on, the 500 page embeds the debug bar's
 * SQL log, which contains the fixture's own `insert into "delivery_addresses" … 'ZZ-FOREIGN-
 * STREET…'`. The single occurrence in 664 KB of HTML was inside that `<pre>`. So every assertion
 * here reads `panelMarkup()` — the `html` field of the handler's own JSON for `create()`, the
 * rendered receipt for `printView()` — which a query log cannot reach. `CLAUDE.md` §6: measure with
 * the debug bar excluded, and a quick probe is not the instrument.
 */
final class PosCustomerAddressTenancyTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** Distinctive enough that a match cannot be a coincidence. */
    private const FOREIGN_STREET = 'ZZ-FOREIGN-STREET-DO-NOT-LEAK';
    private const FOREIGN_POSTCODE = 99887;
    private const OWN_STREET = 'AA-OWN-STREET-IS-CORRECT';
    private const OWN_POSTCODE = 11223;

    /** The id store A's customer and store B's address are made to share. */
    private const COLLIDING_ID = 4242;

    /** Store A's own address row, deliberately NOT on the colliding id. */
    private const OWN_ADDRESS_ID = 8484;

    private function productIn($store, int $stock = 50): Product
    {
        // The shape `PosSaleIdempotencyTest` already proved against this schema: `track_stock` and
        // `stock_status` are NOT NULL, and the model's events are skipped because its `creating`
        // hook writes columns no migration declares.
        return Product::withoutEvents(fn () => Product::forceCreate([
            'name' => 'Till Widget',
            'slug' => 'till-' . $this->uniqueFixtureRef(),
            'price' => 10.00,
            'sale_price' => 10.00,
            'product_stock' => $stock,
            'track_stock' => 1,
            'variant_product' => 0,
            'status' => 1,
            'trending' => 0,
            'stock_status' => 'in_stock',
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]));
    }

    private function posLine(Product $product): array
    {
        return [
            'product_id' => $product->id,
            'id' => $product->id,
            'name' => $product->name,
            'image' => '',
            'quantity' => 1,
            'originalquantity' => (int) $product->product_stock,
            'orignal_price' => 10.00,
            'per_product_discount_price' => 0,
            'discount_price' => 0,
            'final_price' => 10.00,
            'tax' => 0,
            'total_orignal_price' => 10.00,
        ];
    }

    /** A `customers` row written raw, so its id is ours to choose and no scope answers for it. */
    private function customerIn($store, string $firstName, int $id): int
    {
        DB::table('customers')->insert([
            'id' => $id,
            'first_name' => $firstName,
            'last_name' => 'Till',
            'email' => 'till-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('secret'),
            'store_id' => $store->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function addressIn($store, int $id, int $customerId, string $address, int $postcode): int
    {
        DB::table('delivery_addresses')->insert([
            'id' => $id,
            'customer_id' => $customerId,
            'full_name' => 'Till Shopper',
            'phone' => '0100000000',
            'title' => 'Home',
            'address' => $address,
            'postcode' => $postcode,
            'store_id' => $store->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    /**
     * THE MARKUP THE MERCHANT SEES, and nothing else.
     *
     * `create()` answers JSON carrying a rendered `html` panel; `printView()` answers the receipt
     * view directly. Either way this returns only what the handler COMPOSED — never the debug bar's
     * query log, which is what made the first version of this file report a false leak.
     */
    private function panelMarkup(TestResponse $response): string
    {
        $body = (string) $response->getContent();
        $decoded = json_decode($body, true);

        if (is_array($decoded)) {
            return (string) ($decoded['html'] ?? '');
        }

        // Not JSON: a rendered view, or an error page. An error page composed no panel, so answer
        // with nothing rather than letting its SQL log answer a "does it contain" question.
        if ($response->status() >= 500 || str_contains($body, 'Internal Server Error')) {
            return '';
        }

        return $body;
    }

    /**
     * Store A's till, store B's shopper, and exactly one number shared between the two.
     *
     * @return array{0:User,1:mixed,2:mixed,3:string,4:string,5:int,6:array}
     */
    private function tillAndAForeignShopper(): array
    {
        [$merchantA, $storeA] = $this->makeTenant();
        $this->grantPermission($merchantA, 'Create Pos');
        [, $storeB] = $this->makeTenant();

        $ownName = 'Zahra' . $this->uniqueFixtureRef();
        $foreignName = 'Bilal' . $this->uniqueFixtureRef();

        // Store A's customer. Its primary key is the number limb (2) carries.
        $ownCustomerId = $this->customerIn($storeA, $ownName, self::COLLIDING_ID);

        // Store A's own address for that customer, on a DIFFERENT id -- so a handler matching on
        // `customer_id` finds it and a handler matching on `id` cannot. This is limb (2).
        $this->addressIn($storeA, self::OWN_ADDRESS_ID, $ownCustomerId, self::OWN_STREET, self::OWN_POSTCODE);

        // Store B's shopper and their address. `delivery_addresses.customer_id` carries a FOREIGN
        // KEY to `customers`, which is itself worth noting: the column the handler SHOULD match on
        // is the one the schema constrains.
        $foreignCustomerId = $this->customerIn($storeB, $foreignName, 777);
        $this->addressIn($storeB, self::COLLIDING_ID, $foreignCustomerId, self::FOREIGN_STREET, self::FOREIGN_POSTCODE);

        $product = $this->productIn($storeA);

        return [
            $merchantA, $storeA, $storeB, $ownName, $foreignName, $ownCustomerId,
            [$product->id => $this->posLine($product)],
        ];
    }

    // =============================================================================================
    //  PREMISES. Every case below is vacuous without these.
    // =============================================================================================

    #[Test]
    public function test_premise_the_fixture_shares_one_number_across_the_boundary(): void
    {
        [, $storeA, $storeB, , , $ownCustomerId] = $this->tillAndAForeignShopper();

        $foreign = DB::table('delivery_addresses')->where('id', self::COLLIDING_ID)->first();

        $this->assertNotNull($foreign, 'premise: the colliding address row was not written.');
        $this->assertSame((int) $storeB->id, (int) $foreign->store_id,
            'premise: the colliding address must belong to the OTHER store.');
        $this->assertSame(self::COLLIDING_ID, $ownCustomerId,
            "premise: store A's customer must hold the colliding number as its own id.");

        $own = DB::table('delivery_addresses')
            ->where('customer_id', $ownCustomerId)->where('store_id', $storeA->id)->first();

        $this->assertNotNull($own, "premise: the caller's own address row was not written.");
        $this->assertNotSame(self::COLLIDING_ID, (int) $own->id,
            'premise: the own-store address must NOT share the colliding id, or a handler matching '
            . 'on `id` would find the right row by luck and limb (2) would be untestable.');
    }

    /**
     * WHICH HALF OF THE DEFENCE IS WHICH, measured against the booted container rather than read
     * off the config file, because this is what makes limb (1) narrow and limb (4) possible.
     */
    #[Test]
    public function test_premise_the_customer_model_filters_and_the_address_model_does_not(): void
    {
        $this->assertContains('App\Models\Customer', config('tenancy.scoped_models'),
            'premise: Customer is no longer tenant-scoped. Limb (1) would then be live for an '
            . 'ordinary merchant too, and this file must be re-read end to end.');

        $this->assertNotContains('App\Models\DeliveryAddress', config('tenancy.scoped_models'),
            'premise: DeliveryAddress is now scoped, which would close these sites by another '
            . 'route. Re-read this whole file before trusting it.');

        $this->assertSame('open', config('tenancy.null_tenant'),
            'premise: `null_tenant` is no longer `open`, so a principal with no resolved store '
            . 'would no longer get an unpredicated query and limb (4) must be re-measured.');
    }

    // =============================================================================================
    //  (1) THE REPORTED CROSS-TENANT READ BY AN ORDINARY MERCHANT — REFUTED, WITH ITS MECHANISM
    // =============================================================================================

    /**
     * The refutation, asserted so it cannot be quietly re-reported. A merchant of store A pointing
     * `store_id` at store B reaches NO address: the shared request key steers both statements, and
     * the first one's miss is what stops the second.
     */
    #[Test]
    public function test_an_ordinary_merchant_cannot_steer_the_two_statements_at_different_stores(): void
    {
        [$merchantA, $storeA, $storeB, $ownName, $foreignName, , $cart] = $this->tillAndAForeignShopper();

        foreach ([$ownName, $foreignName] as $name) {
            $response = $this->actingAs($merchantA)
                ->withSession(['pos_' . $storeA->id => $cart])
                ->get(route('pos.create', ['vc_name' => $name, 'store_id' => $storeB->id]));

            $this->assertStringNotContainsString(self::FOREIGN_STREET, $this->panelMarkup($response),
                sprintf(
                    "A merchant of store %d composed store %d's shopper address into their own till "
                    . 'panel by posting `store_id=%d` with `vc_name=%s`. Both statements read the '
                    . 'SAME request key, so if this is now reachable the handler has been changed to '
                    . 'read them from different places — a worse defect than the one this file was '
                    . 'written for.',
                    $storeA->id, $storeB->id, $storeB->id, $name
                ));
        }
    }

    // =============================================================================================
    //  (4) THE LIVE CROSS-TENANT PATH: A PRINCIPAL WITH NO RESOLVED STORE
    // =============================================================================================

    /**
     * THE OPERATOR IS THE PRINCIPAL THE SCOPE DOES NOT NARROW, AND THEREFORE THE ONE THAT PROVES
     * THE FIX. `StoreScope::resolveTenant()` answers `MODE_SUPER_ADMIN` for a platform operator and
     * `apply()` then `return`s without adding any predicate -- a deliberate, named bypass. An
     * operator also HAS a resolved `current_store`, so unlike the null-store principal below they
     * reach the end of the handler. So for them, and only for them, `$request->store_id` was the
     * sole thing deciding which store's shopper the till composed.
     *
     * WHAT THIS IS AND IS NOT. It is **not** a privilege escalation: an operator administering the
     * platform is allowed to read store B's shopper. It is a **misattribution** of a real sale --
     * store A's till panel and receipt naming store B's shopper, with store B's street address, on
     * store A's order -- which is a data-integrity defect on a money path. Recorded at that strength
     * and no higher.
     *
     * This is the case that kills mutation `POSADDR/M1`. The null-store cases below cannot, because
     * that principal never reaches the panel.
     */
    #[Test]
    public function test_the_operator_till_composes_this_stores_shopper_not_another_stores(): void
    {
        [, $storeA, $storeB, $ownName, $foreignName, , $cart] = $this->tillAndAForeignShopper();

        $operator = $this->makePlatformAdmin(['current_store' => $storeA->id]);

        /*
         * THE PERMISSION HAS TO BE GRANTED EXPLICITLY, and that is `CLAUDE.md`'s operator rule
         * showing up as a fixture requirement rather than as an authorization question: there is no
         * super-admin bypass, `isAbleTo()` alone REFUSES the operator, and `create()`'s gate is a
         * bare `auth()->user()->isAbleTo('Create Pos')`. Without this line the operator is answered
         * "Permission denied." with `html => null`, and every assertion below would be measuring a
         * refusal rather than a panel -- measured, HTTP 200 with an empty panel, which is exactly
         * the shape a status assertion photographs as success.
         */
        $this->grantPermission($operator, 'Create Pos');

        $this->actingAs($operator, 'web');
        $this->assertSame((int) $storeA->id, (int) getCurrentStore(),
            'premise: the operator must be working IN store A, or the handler 500s on a null store '
            . 'and this case measures an error page instead of a panel.');

        $response = $this->actingAs($operator, 'web')
            ->withSession(['pos_' . $storeA->id => $cart])
            ->get(route('pos.create', ['vc_name' => $foreignName, 'store_id' => $storeB->id]));

        $markup = $this->panelMarkup($response);

        $this->assertNotSame('', $markup,
            'premise: the operator panel did not render at all, so the assertion below would be '
            . 'vacuous. Status: ' . $response->status());
        $this->assertStringContainsString('Till Widget', $markup,
            'premise: this is the till panel and it rendered the basket.');

        $this->assertStringNotContainsString(self::FOREIGN_STREET, $markup, sprintf(
            "STORE %d'S TILL PANEL COMPOSED STORE %d'S SHOPPER ADDRESS for the platform operator. "
            . 'The operator is exempt from `StoreScope` by design (`MODE_SUPER_ADMIN` returns with '
            . 'no predicate), so the `store_id` predicate built from `$request->store_id` was the '
            . 'only thing '
            . 'choosing the store -- and the request chose it. Derive the store from '
            . '`getCurrentStore()`, which the same method already uses for its session key, its '
            . 'store lookup and its tax options. This is misattribution of a sale, not a '
            . 'disclosure: the operator may read store %d, but not onto store %d\'s receipt.',
            $storeA->id, $storeB->id, $storeB->id, $storeA->id
        ));

        $this->assertStringNotContainsString((string) self::FOREIGN_POSTCODE, $markup,
            "the operator's till panel composed another store's shopper postcode.");
    }

    /**
     * AND THE NULL-STORE PRINCIPAL IS REFUTED TWICE OVER, which is worth asserting rather than
     * assuming, because `null_tenant => 'open'` makes it the obvious candidate.
     *
     * A `Create Pos` holder whose `current_store` is null resolves no tenant, so the `Customer`
     * scope adds nothing and `$request->store_id` would be the only predicate left. Two independent
     * things stop it. (a) `tillCustomerAndAddress()` returns `[null, null]` when no store resolves,
     * so there is no query to steer. (b) Even with (a) removed, the handler cannot finish for this
     * principal: `$store = getStoreById(null)` is null, `$store['city'] = ...` silently converts
     * that null into an ARRAY, and `$store->address` one expression later raises `Attempt to read
     * property "address" on array` -- measured, `PosController::create()`, HTTP 500.
     *
     * SO THIS CASE IS A REFUTATION PIN AND ITS OWN PREMISE IS THE 500. It is asserted that way,
     * explicitly, because a "does not contain another store's address" assertion over an error page
     * passes for the wrong reason -- and a candidate guard on the store name was WITHDRAWN on
     * exactly that measurement (see `tests/Support/bin/mutate-pos-customer-address.py`). The
     * 500 is a pre-existing robustness defect of its own (`PosSaleIdempotencyTest` drives the same
     * null-store principal at `store()`); it is named here, not repaired here, because repairing it
     * belongs with that family and nothing about it changes the verdict above.
     */
    #[Test]
    public function test_a_caller_with_no_resolved_store_reaches_no_customer_at_all(): void
    {
        [$merchantA, , $storeB, , $foreignName, , $cart] = $this->tillAndAForeignShopper();

        $staff = $this->makeStaff($merchantA, ['current_store' => null]);
        $this->grantPermission(User::find($staff->id), 'Create Pos');

        $this->assertNull(getCurrentStore($staff->id),
            'premise: this principal must resolve NO store, or the request predicate is not the '
            . 'only thing holding the query and this case measures something else.');

        $response = $this->actingAs($staff)
            ->withSession(['pos_' => $cart])
            ->get(route('pos.create', ['vc_name' => $foreignName, 'store_id' => $storeB->id]));

        $this->assertSame('', $this->panelMarkup($response), sprintf(
            'THE NULL-STORE TILL NOW COMPOSES A PANEL. That is not necessarily a defect -- the '
            . 'pre-existing 500 at the store-city write may have been repaired -- but this case was '
            . 'written as a refutation pin whose premise is that no panel is composed, so it can no '
            . 'longer answer the question. Re-read it, and assert on the panel contents instead: '
            . 'store %d\'s shopper must not appear. Status: %d',
            $storeB->id, $response->status()
        ));
    }

    // =============================================================================================
    //  (2) THE TYPE CONFUSION — a functional defect first, and it is why the panel is always blank
    // =============================================================================================

    #[Test]
    public function test_the_till_panel_shows_the_address_the_customer_actually_has(): void
    {
        [$merchantA, $storeA, , $ownName, , , $cart] = $this->tillAndAForeignShopper();

        $response = $this->actingAs($merchantA)
            ->withSession(['pos_' . $storeA->id => $cart])
            ->get(route('pos.create', ['vc_name' => $ownName, 'store_id' => $storeA->id]));

        $markup = $this->panelMarkup($response);

        $this->assertNotSame('', $markup,
            'premise: the till panel did not render at all (basket empty, permission refused, or a '
            . 'server error), so every assertion about its contents would be vacuous. Status: '
            . $response->status());
        $this->assertStringContainsString('Till Widget', $markup,
            'premise: this is the till panel and it rendered the basket.');

        $this->assertStringContainsString(self::OWN_STREET, $markup,
            "THE TILL PANEL DOES NOT SHOW THE SHOPPER'S OWN ADDRESS, although this customer has one "
            . "in this store. `DeliveryAddress::where('id', \$customer_detail->id)` matches the "
            . "ADDRESS's primary key against the CUSTOMER's, and `delivery_addresses` carries a "
            . '`customer_id` column with a foreign key on it. So the panel finds the right row only '
            . 'when two autoincrement sequences happen to agree, and prints "Shipped To: -" the rest '
            . 'of the time. Match on `customer_id`.');
    }

    /**
     * THE WRITE DOOR. `store()`'s copy feeds `purchased_products.customer_id = $cust_details->id`,
     * so limb (2) is persisted here rather than only rendered. Asserted on the stored row.
     */
    #[Test]
    public function test_a_till_sale_does_not_record_an_address_id_as_its_customer(): void
    {
        [$merchantA, $storeA, , $ownName, , $ownCustomerId, $cart] = $this->tillAndAForeignShopper();

        $response = $this->actingAs($merchantA)
            ->withSession([
                'pos_' . $storeA->id => $cart,
                'new_pos_id_' . $storeA->id => 'POS-' . $this->uniqueFixtureRef(),
            ])
            ->post(route('pos.data.store'), [
                'store_id' => $storeA->id,
                'vc_name' => $ownName,
                'customer_id' => 0,
                'price' => '10.00',
                'discount' => 0,
                'payment_type' => 'cash',
            ]);

        $this->assertNotSame(500, $response->status(),
            'premise: the till sale itself must complete, or the stored row below says nothing. '
            . 'Body: ' . mb_substr((string) $response->getContent(), 0, 200));

        $recorded = DB::table('purchased_products')->pluck('customer_id')
            ->map(fn ($value) => (int) $value)->all();

        $this->assertNotEmpty($recorded, 'premise: the sale wrote no purchased_products row.');

        foreach ($recorded as $value) {
            $this->assertNotSame(self::OWN_ADDRESS_ID, $value, sprintf(
                'A TILL SALE RECORDED `purchased_products.customer_id = %d`, which is the id of the '
                . 'ADDRESS row, not of a customer. The column names a customer and the caller\'s own '
                . 'customer is %d. `$cust_details->id` is an address id.',
                self::OWN_ADDRESS_ID, $ownCustomerId
            ));
        }
    }

    // =============================================================================================
    //  A FOURTH FINDING, FOUND WHILE DRIVING THE OTHER THREE: `printView()` HAS NO PERMISSION GATE
    // =============================================================================================

    /**
     * PINNED, NOT FIXED, AND THE PIN IS THE WRONG WAY ROUND ON PURPOSE -- INVERT IT WHEN THE GATE
     * IS ADDED, DO NOT DELETE IT.
     *
     * `PosController` has three permission checks: `index()` on `Manage Pos`, `create()` and
     * `store()` on `Create Pos`. **`printView()` has none.** Measured on one fixture, four requests:
     *
     *             route                      store owner, no role   staff of the store, no role
     *   `pos/create`      (gated)            "Permission denied."   "Permission denied."
     *   `printview/pos`   (UNGATED)          200 + the address      200 + the address
     *
     * So a member of the store holding **no permission at all** prints a POS receipt carrying the
     * customer's name, phone, street address and postcode -- on a door whose two siblings refuse
     * them. That is the same shape as the admin-API rows `P4-F106` and `P4-F110` (one resource,
     * gated on one door and not another), and it is a PII surface rather than a money one.
     *
     * NOT ANONYMOUS, measured rather than assumed: the route sits in `routes/web.php`'s
     * `Route::middleware(['web'])` group with no `auth` of its own, which looks open -- and an
     * anonymous GET answers **302 to `/login`**, so something in the `web` stack authenticates it.
     * The finding is therefore bounded to authenticated panel users of the store, which is what
     * makes it a permission-parity gap and not an exposure.
     *
     * WHY THIS FILE PINS IT INSTEAD OF FIXING IT. Adding a gate changes who can open a live screen,
     * and this project has already produced that exact regression once -- the `P4-F107` family
     * shipped a gate that refused the store's own owner, and the known-outcome gate caught it. The
     * fix is one `if` with the operator limb first (`CLAUDE.md`: `isAbleTo()` alone refuses the
     * platform operator), but which permission it should name -- `Create Pos`, `Manage Pos`, or
     * either -- decides whether a merchant who can print today stops being able to. Raised as
     * `GAP-397` with this measurement attached.
     */
    #[Test]
    public function test_pinned_the_receipt_door_carries_no_permission_check_while_its_siblings_do(): void
    {
        [$merchantA, $storeA, , $ownName, , , $cart] = $this->tillAndAForeignShopper();

        $staff = $this->makeStaff($merchantA, ['current_store' => $storeA->id]);

        /* PREMISE: the gated sibling really does refuse this principal. */
        $refused = $this->actingAs($staff)
            ->withSession(['pos_' . $storeA->id => $cart])
            ->get(route('pos.create', ['vc_name' => $ownName, 'store_id' => $storeA->id]));

        $this->assertStringContainsString('Permission denied', (string) $refused->getContent(),
            'premise: `pos/create` no longer refuses a staff member holding no role. If it was '
            . 'deliberately opened, this whole case is measuring something else -- re-read it.');

        $printed = $this->actingAs($staff)
            ->withSession(['pos_' . $storeA->id => $cart])
            ->get(route('pos.printview', ['vc_name' => $ownName, 'store_id' => $storeA->id]));

        $this->assertSame(200, $printed->status(),
            'premise: the receipt door answered. A non-200 here means the gap may be closed -- see '
            . 'the assertion below.');

        $this->assertStringContainsString(self::OWN_STREET, $this->panelMarkup($printed),
            'THE RECEIPT DOOR IS NOW GATED, WHICH IS THE FIX THIS CASE ASKS FOR -- so INVERT this '
            . 'case rather than deleting it: assert that a staff member holding no role is refused, '
            . 'and that the platform operator and a `Create Pos` holder are still admitted. '
            . '`GAP-397` carries the measurement this pin was built from. Do not simply remove the '
            . 'case: an inverted pin is what stops the gate being reverted silently.');
    }

    // =============================================================================================
    //  (3) THE NULL DEREFERENCE — one keystroke, both read doors
    // =============================================================================================

    #[Test]
    public function test_a_name_that_matches_no_customer_is_not_a_server_error(): void
    {
        [$merchantA, $storeA, , , , , $cart] = $this->tillAndAForeignShopper();

        $response = $this->actingAs($merchantA)
            ->withSession(['pos_' . $storeA->id => $cart])
            ->get(route('pos.create', [
                'vc_name' => 'NobodyCalledThis' . $this->uniqueFixtureRef(),
                'store_id' => $storeA->id,
            ]));

        $this->assertNotSame(500, $response->status(),
            'GET pos/create answered HTTP 500 for a `vc_name` matching no customer of this store. '
            . '`$customer_detail->id` is dereferenced with no null check, so the till breaks on a '
            . 'mistyped name instead of selling to a walk-in — and this is also the mechanism that '
            . 'refutes limb (1), so fixing it must not open that limb.');
    }

    #[Test]
    public function test_a_printed_receipt_for_an_unknown_name_is_not_a_server_error(): void
    {
        [$merchantA, $storeA, , , , , $cart] = $this->tillAndAForeignShopper();

        $response = $this->actingAs($merchantA)
            ->withSession(['pos_' . $storeA->id => $cart])
            ->get(route('pos.printview', [
                'vc_name' => 'NobodyCalledThis' . $this->uniqueFixtureRef(),
                'store_id' => $storeA->id,
            ]));

        $this->assertNotSame(500, $response->status(),
            'GET printview/pos answered HTTP 500 for a `vc_name` matching no customer of this store.');
    }

    /**
     * THE SAME 500, REACHED THE OTHER WAY, and it is the case that proves (1) and (3) are one
     * statement seen from two sides: a mismatched `store_id` makes the customer lookup miss exactly
     * as a mistyped name does. After the fix this must be a rendered panel with no foreign address,
     * not an error — and the limb (1) case asserts the "no foreign address" half separately.
     */
    #[Test]
    public function test_a_mismatched_store_id_is_not_a_server_error_either(): void
    {
        [$merchantA, $storeA, $storeB, $ownName, , , $cart] = $this->tillAndAForeignShopper();

        $response = $this->actingAs($merchantA)
            ->withSession(['pos_' . $storeA->id => $cart])
            ->get(route('pos.create', ['vc_name' => $ownName, 'store_id' => $storeB->id]));

        $this->assertNotSame(500, $response->status(),
            'GET pos/create answered HTTP 500 for a `store_id` that is not the caller\'s. Once the '
            . 'store is derived from `getCurrentStore()` the request value cannot make the lookup '
            . 'miss at all, and the null guard covers the mistyped-name case.');
    }
}
