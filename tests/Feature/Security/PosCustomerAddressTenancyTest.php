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
    //  A FOURTH FINDING, FOUND WHILE DRIVING THE OTHER THREE: `printView()`'s PERMISSION GATE
    // =============================================================================================

    /**
     * THE PIN, INVERTED -- `GAP-397` IS CLOSED AND THIS IS WHAT STOPS THE GATE BEING REVERTED
     * SILENTLY. The previous single case asserted the DEFECT behind a premise, and its own failure
     * message said to INVERT it rather than delete it when the gate landed. This is that inversion:
     * three refusal cases (over HTTP, by direct call, and for a principal that is not a `User`) and
     * three admission controls (the store's own owner, a permitted staff member, the platform
     * operator), replacing it.
     *
     * THREE MUTANTS, THREE KILLS, EACH BY THE CASE WRITTEN FOR IT -- run against this file before
     * committing, because a group of six cases can look thorough while measuring one thing:
     *
     *   gate neutralised (`if (false)`)      -> the 3 refusal cases red, the 3 controls green
     *   operator limb dropped                -> ONLY the operator control red
     *   `instanceof` dropped                 -> ONLY the non-`User` case red
     *
     * The second and third are the ones that matter: without them, a gate that locks the platform
     * operator out or fatals on a non-`User` principal passes everything else here.
     *
     * WHAT WAS MEASURED, BEFORE AND AFTER, on this fixture:
     *
     *             route                    staff of the store, no role     after the gate
     *   `pos/create`      (gated)          "Permission denied."            unchanged
     *   `printview/pos`   (WAS UNGATED)    200 + the customer's street     "Permission denied."
     *
     * So a member of the store holding no permission at all printed a POS receipt carrying that
     * customer's name, phone, street address and postcode -- on a door whose two siblings refused
     * them. `GAP-397` carries the original four-request measurement.
     *
     * WHICH PERMISSION THE GATE NAMES, AND WHY THAT IS EVIDENCE RATHER THAN A PREFERENCE.
     * `Create Pos`, because every legitimate caller of this route already holds it, by two
     * independent constructions: the only first-party link to `printview/pos` is the
     * `.payment-done-btn` in `resources/views/pos/create.blade.php`, a view `create()` renders ONLY
     * to a `Create Pos` holder; and the button that opens that view is itself inside
     * `@permission('Create Pos')` in `pos/index.blade.php`. Both existing tests that print a
     * receipt grant exactly that name (`PosSaleIdempotencyTest::tillReady()`,
     * `PanelListStoredXssTest`). `Manage Pos` would have admitted a principal who cannot obtain the
     * button and whom `pos/create` refuses the very same address -- this row's parity gap,
     * re-opened one permission narrower.
     *
     * THE OPERATOR LIMB IS FIRST AND THE OPERATOR CONTROL IS WHAT PINS THAT ORDER (named, not
     * numbered: an ordinal goes stale the moment a case is added). `CLAUDE.md`: there is
     * no super-admin bypass, so `isAbleTo()` alone REFUSES the platform operator and a
     * permission-first gate is a lockout rather than a tightening. Reverse the two limbs and
     * `test_the_receipt_door_still_prints_for_the_platform_operator_who_holds_no_permission` goes
     * red; nothing else in this file would.
     *
     * A DELIBERATE, NAMED ASYMMETRY WITH THE SIBLINGS, so nobody reads it as an oversight:
     * `index()`, `create()` and `store()` have NO operator limb, so a platform operator holding no
     * permission is refused by all three -- which is why
     * `test_the_operator_till_composes_this_stores_shopper_not_another_stores` above has to grant
     * the operator `Create Pos` explicitly. That is a pre-existing latent lockout of the same
     * family as this row and is NOT repaired here: `store()` is a sale door, and widening it is not
     * what `GAP-397` authorises.
     *
     * THE REFUSAL IS ASSERTED ON ITS REASON AND NEVER ON A STATUS, which is load-bearing twice
     * over: this handler answers HTTP 200 for every outcome it has (`{html, success, message}`),
     * and its "Cart is empty!" branch answers `success => false` as well -- so `success` alone
     * cannot tell a gate refusal from an empty basket, which is exactly the "refusal asserted
     * without its reason" trap. Every refusal case below names `Permission denied.`, and every
     * admission case asserts that the receipt really rendered.
     */
    #[Test]
    public function test_the_receipt_door_refuses_a_store_member_holding_no_permission(): void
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

        $this->assertSame(__('Permission denied.'), (string) $printed->json('message'), sprintf(
            'THE RECEIPT DOOR ADMITTED A MEMBER OF THE STORE HOLDING NO PERMISSION AT ALL, on a '
            . 'door whose two siblings refuse them (`GAP-397`). Keyed on the reason and not on the '
            . 'status because this handler answers 200 for every outcome, and on the reason rather '
            . 'than on `success` because its "Cart is empty!" branch is also `success => false`. '
            . 'Saw status %d and message "%s".',
            $printed->status(), (string) $printed->json('message')
        ));

        $this->assertStringNotContainsString(self::OWN_STREET, $this->panelMarkup($printed),
            "the refusal still composed the customer's street into the receipt markup, which is "
            . 'the field this gate exists to withhold.');

        $this->assertStringNotContainsString((string) self::OWN_POSTCODE, $this->panelMarkup($printed),
            "the refusal still composed the customer's postcode into the receipt markup.");
    }

    /**
     * THE FIRST ADMISSION CONTROL, AND IT IS THE REGRESSION THIS PROJECT HAS ALREADY SHIPPED ONCE.
     * The `P4-F107` family gated a route in a way that refused the store's OWN OWNER, and the
     * known-outcome gate caught it. `$merchantA` is that owner -- `type = 'admin'`, the root of
     * their own tenant -- holding `Create Pos` through a real Laratrust role.
     *
     * THE FINDING ID STAYS IN THIS DOCBLOCK AND OUT OF THE ASSERTION MESSAGE BELOW, deliberately,
     * and the reason is measured: `docs/development/phase-4/tools/render-findings-dispositions.php`
     * derives each finding's disposition from where its id is NAMED, reading test sources with
     * comments stripped -- so an id in a comment is prose and an id in a string literal is counted
     * as "driven by a test". Writing `P4-F107` into the message flipped that finding's disposition
     * from `matrix` to `test` and turned `Phase04FindingDispositionsAreGeneratedTest` red, which
     * would have credited this file with covering a finding it only takes the SHAPE of. The
     * census-reads-prose trap with the polarity reversed: here the live string is the hazard.
     */
    #[Test]
    public function test_the_receipt_door_still_prints_for_the_stores_own_owner_holding_create_pos(): void
    {
        [$merchantA, $storeA, , $ownName, , , $cart] = $this->tillAndAForeignShopper();

        $owner = User::find($merchantA->id);
        $this->assertSame('admin', (string) $owner->type,
            'premise: this principal is meant to be the tenant root, not staff.');
        $this->assertTrue($owner->isAbleTo('Create Pos'),
            'premise: the fixture no longer grants `Create Pos`, so an admission assertion below '
            . 'would be measuring the gate it is supposed to be exempt from.');

        $printed = $this->actingAs($owner)
            ->withSession(['pos_' . $storeA->id => $cart])
            ->get(route('pos.printview', ['vc_name' => $ownName, 'store_id' => $storeA->id]));

        $this->assertNotSame(__('Permission denied.'), (string) $printed->json('message'), sprintf(
            "THE GATE REFUSED THE STORE'S OWN OWNER HOLDING `Create Pos`, which is a lockout and "
            . 'not a tightening -- the shape this case\'s docblock names. Saw status %d.',
            $printed->status()
        ));
        $this->assertTrue((bool) $printed->json('success'),
            'the receipt did not render for a permitted owner, so this control cannot tell an '
            . 'admission from a refusal. Message: ' . (string) $printed->json('message'));
        $this->assertStringContainsString(self::OWN_STREET, $this->panelMarkup($printed),
            'premise: the admitted owner really does get the receipt this gate withholds from '
            . 'everybody else -- without this the refusal case could pass against a door that is '
            . 'broken for all principals.');
    }

    /**
     * THE THIRD ADMISSION CONTROL: A PERMITTED STAFF MEMBER, which `GAP-397`'s own remedy asks for
     * by name ("drive the owner, the operator and a permitted staff member before committing").
     *
     * It is a different principal from the owner in every way the gate could accidentally key on:
     * `type = 'staff'`, `created_by` the owner, `creatorId()` resolving to the owner rather than to
     * itself. The same staff row with no role is the refusal case above, so this pair isolates the
     * PERMISSION as the thing that decides -- not the type, not the tenant root, not the session.
     */
    #[Test]
    public function test_the_receipt_door_still_prints_for_a_staff_member_holding_create_pos(): void
    {
        [$merchantA, $storeA, , $ownName, , , $cart] = $this->tillAndAForeignShopper();

        $staff = $this->makeStaff($merchantA, ['current_store' => $storeA->id]);
        $this->grantPermission($staff, 'Create Pos');

        $staff = User::find($staff->id);
        $this->assertSame('staff', (string) $staff->type,
            'premise: this principal is meant to be staff, not the tenant root.');
        $this->assertTrue($staff->isAbleTo('Create Pos'),
            'premise: the grant did not take, so an admission assertion below would be measuring '
            . 'the gate rather than the exemption from it.');

        $printed = $this->actingAs($staff)
            ->withSession(['pos_' . $storeA->id => $cart])
            ->get(route('pos.printview', ['vc_name' => $ownName, 'store_id' => $storeA->id]));

        $this->assertNotSame(__('Permission denied.'), (string) $printed->json('message'), sprintf(
            'THE GATE REFUSED A STAFF MEMBER HOLDING `Create Pos` -- the principal the till is for. '
            . 'Saw status %d.', $printed->status()
        ));
        $this->assertTrue((bool) $printed->json('success'),
            'the receipt did not render for permitted staff. Message: '
            . (string) $printed->json('message'));
        $this->assertStringContainsString(self::OWN_STREET, $this->panelMarkup($printed),
            'premise: the admitted staff member really does get the receipt.');
    }
    /**
     * THE SECOND ADMISSION CONTROL, AND THE ONE THAT PINS THE LIMB ORDER.
     *
     * A platform operator with NO role and therefore NO permission -- `makePlatformAdmin()` alone,
     * which `SecurityTestCase` documents as the honest fixture for a database with no `super admin`
     * role row. `isAbleTo('Create Pos')` is false for them, asserted as a premise, so a
     * permission-first gate refuses them and this case is red. That is the whole content of
     * `CLAUDE.md`'s operator rule, expressed as a test rather than as a sentence.
     */
    #[Test]
    public function test_the_receipt_door_still_prints_for_the_platform_operator_who_holds_no_permission(): void
    {
        [, $storeA, , $ownName, , , $cart] = $this->tillAndAForeignShopper();

        $operator = $this->makePlatformAdmin(['current_store' => $storeA->id]);

        $this->assertFalse($operator->isAbleTo('Create Pos'), sprintf(
            'premise: this operator fixture now HOLDS `Create Pos`, so it can no longer tell a '
            . 'gate whose operator limb comes first from one whose does not -- which is the only '
            . 'thing this case measures. See `SecurityTestCase::grantOperatorGlobalRole()` for the '
            . 'fixture that grants, and do not use it here.'
        ));

        $this->actingAs($operator, 'web');
        $this->assertSame((int) $storeA->id, (int) getCurrentStore(),
            'premise: the operator must be working IN store A, or the handler answers for another '
            . 'store and this case measures something else.');

        $printed = $this->actingAs($operator, 'web')
            ->withSession(['pos_' . $storeA->id => $cart])
            ->get(route('pos.printview', ['vc_name' => $ownName, 'store_id' => $storeA->id]));

        $this->assertNotSame(__('Permission denied.'), (string) $printed->json('message'), sprintf(
            'THE GATE REFUSED THE PLATFORM OPERATOR. There is no super-admin bypass in this '
            . 'codebase: `isAbleTo()` alone refuses them, so the operator limb '
            . '(`strtolower(trim((string) $user->type)) === "super admin"`) must be tested FIRST. '
            . 'A permission-first gate here is a lockout, not a tightening. Saw status %d.',
            $printed->status()
        ));
        $this->assertTrue((bool) $printed->json('success'),
            'the receipt did not render for the operator. Message: '
            . (string) $printed->json('message'));
        $this->assertStringContainsString(self::OWN_STREET, $this->panelMarkup($printed),
            'premise: the admitted operator really does get the receipt.');
    }

    /**
     * AND THE HALF AN HTTP TEST CANNOT SEE.
     *
     * `CLAUDE.md`: a handler-level check behind an `abort()`ing middleware is invisible to an HTTP
     * test -- the middleware answers and the handler is never reached, so the route refuses whether
     * or not the handler checks anything. `GAP-307` is that defect twice over. The three cases
     * above are HTTP requests and the premise assertion in the first one shows the stack DOES
     * reach this handler today (`pos/create` answers with the handler's own flash), but "today" is
     * the operative word: this route sits in a `web` group with no `auth` of its own, and a later
     * re-declaration of the same method+URI silently replaces its middleware.
     *
     * So the handler is called DIRECTLY, with nothing in the path, and must refuse on its own.
     * Keyed on the reason for the reason the file header gives: the empty-basket branch answers
     * `success => false` too, so the basket is put in the session first and asserted present --
     * an ungated handler would render the receipt, not say "Cart is empty!".
     */
    #[Test]
    public function test_the_receipt_handler_refuses_on_its_own_with_no_middleware_in_the_path(): void
    {
        [$merchantA, $storeA, , $ownName, , , $cart] = $this->tillAndAForeignShopper();

        $staff = $this->makeStaff($merchantA, ['current_store' => $storeA->id]);

        $this->actingAs($staff, 'web');
        $this->assertSame((int) $storeA->id, (int) getCurrentStore(),
            'premise: the handler reads its session key and its store from `getCurrentStore()`, so '
            . 'this principal must resolve store A or the call measures a null store.');

        session()->put('pos_' . $storeA->id, $cart);
        $this->assertNotEmpty(session('pos_' . $storeA->id),
            'premise: the basket must be in the session, or the handler answers "Cart is empty!" '
            . 'and the refusal below is not the gate\'s.');

        $response = (new \App\Http\Controllers\PosController())->printView(
            \Illuminate\Http\Request::create('/printview/pos', 'GET', ['vc_name' => $ownName])
        );

        $payload = json_decode((string) $response->getContent(), true);

        $this->assertSame(__('Permission denied.'), (string) ($payload['message'] ?? ''), sprintf(
            'the receipt handler admitted a member of the store holding no permission when called '
            . 'with no middleware in the path, so its gate is either absent or supplied by the '
            . 'stack. Saw: %s', substr((string) $response->getContent(), 0, 300)
        ));

        $this->assertStringNotContainsString(self::OWN_STREET, (string) ($payload['html'] ?? ''),
            "the direct refusal still composed the customer's street.");

        $this->assertNotEmpty(session('pos_' . $storeA->id),
            'the refusal consumed the basket, so the gate is running AFTER the session is read and '
            . 'forgotten rather than before it. The check belongs at the top of the handler.');
    }

    /**
     * DEFAULT-DENY ON THE PRINCIPAL'S CLASS, which is the one thing this gate does that its
     * siblings do not.
     *
     * `Customer` does not use Laratrust (`App\Models\Customer` implements
     * `CanResetPasswordContract` and nothing else of the kind), so `$principal->isAbleTo(...)` --
     * the siblings' first statement -- is `Call to undefined method` for such a principal rather
     * than a refusal. `GAP-307` measured handlers admitting a non-`User` principal once the
     * middleware was out of the path, and a route re-declaration for the same method+URI drops
     * middleware silently.
     *
     * HONEST ABOUT WHAT THIS IS AND IS NOT. It is not a claim that a `Customer` can reach this
     * route in production: `CustomAuth` logs a token's owner into the guard that matches its
     * tokenable class, so a `Customer` goes to `customers` and never to `web`. And the check closes
     * no disclosure -- it turns a crash into a refusal. MEASURED, by removing only the two
     * `instanceof` tokens from the gate and running this case: `BadMethodCallException: Call to
     * undefined method App\Models\Customer::isAbleTo()`. With no gate at all the crash is the
     * null-store one the case above pins (`getCurrentStore()` is null for a `Customer`, and
     * `$store->address` on the null store raises) -- a different 500, which is why the mechanism is
     * quoted from the run rather than reasoned about. It is asserted because the gate's docblock
     * claims it, and a claim in a comment that nothing measures is this project's costliest habit.
     */
    #[Test]
    public function test_the_receipt_handler_refuses_a_principal_that_is_not_a_user(): void
    {
        [, $storeA, , $ownName, , $ownCustomerId, $cart] = $this->tillAndAForeignShopper();

        $impostor = \App\Models\Customer::withoutGlobalScopes()->find($ownCustomerId);
        $this->assertNotNull($impostor, 'premise: the fixture shopper row was not readable.');
        $this->assertFalse(method_exists($impostor, 'isAbleTo'),
            'premise: `Customer` has acquired Laratrust, so `isAbleTo()` would no longer be a '
            . 'fatal error for this principal and this case is measuring something else.');

        /* The DEFAULT guard, which is what the handler reads -- the `GAP-307` impostor shape. */
        $this->actingAs($impostor);

        session()->put('pos_' . $storeA->id, $cart);

        $response = (new \App\Http\Controllers\PosController())->printView(
            \Illuminate\Http\Request::create('/printview/pos', 'GET', ['vc_name' => $ownName])
        );

        $payload = json_decode((string) $response->getContent(), true);

        $this->assertSame(__('Permission denied.'), (string) ($payload['message'] ?? ''), sprintf(
            'the receipt handler did not refuse a principal that is not an `App\\Models\\User` on '
            . 'its own. Saw: %s', substr((string) $response->getContent(), 0, 200)
        ));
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
