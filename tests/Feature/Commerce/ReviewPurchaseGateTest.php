<?php

namespace Tests\Feature\Commerce;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Support\Commerce\ReviewEligibility;
use App\Support\Commerce\VerifiedPurchase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\ScansPhpMethods;

/**
 * `CUST-005` / owner question `J19` — THE PURCHASE GATE ON A PRODUCT REVIEW. THE INVERTED CASE.
 * =================================================================================================
 *
 * `Gap193ReviewPurchaseGateAndTenancyTest::test_a_customer_who_has_bought_nothing_can_publish_a_review`
 * carries its own instruction for the day the gate arrives:
 *
 *   > *"a purchase gate now exists on `add-review` -- a shopper with no order was refused. That is
 *   > CUST-005 arriving; it is a PRODUCT rule and a Phase 03 scope change, so confirm it was an
 *   > owner decision, then INVERT this case and update the register."*
 *
 * THIS FILE IS THAT INVERSION, AND IT IS A NEW FILE RATHER THAN AN EDIT TO THAT ONE — which is the
 * whole shape of the decision recorded in {@see ReviewEligibility}. The gate is a **per-store
 * merchant setting that is OFF by default**, so the store that case describes (no setting row) still
 * behaves exactly as it did, and that case stays green and still TRUE. What was previously
 * unassertable is the other store: one that has turned the gate on. Both halves are now pinned, which
 * is strictly more than the single absence was.
 *
 * -------------------------------------------------------------------------------------------------
 * THE SIX WAYS A TEST OF THIS WOULD PASS FOR THE WRONG REASON
 * -------------------------------------------------------------------------------------------------
 *
 * 1. **`ApiResponser::error()` ANSWERS HTTP 200** with `{status: 0}` (`CLAUDE.md` §1), so a status
 *    code cannot tell a refusal from an acceptance. Every case here reads `status` out of the body,
 *    and every refusal case ALSO asserts the refusal MESSAGE — a refusal asserted without its reason
 *    is satisfied by a 500, by `Product not found.`, or by any other branch of the same handler.
 *
 * 2. **A 401 WOULD BE A USER-VISIBLE REGRESSION.** The shipped Flutter app forces a logout on any
 *    401, so {@see self::test_a_refused_review_is_not_a_401} asserts the refusal's HTTP code
 *    explicitly rather than leaving it to the helper.
 *
 * 3. **`Setting` IS `Cachable` AND A RAW `DB::table()` INSERT WOULD BE INVISIBLE TO THE READER.**
 *    `ReviewEligibility::requiresPurchase()` reads through Eloquent, and `CLAUDE.md`'s model-caching
 *    paragraph records three measured false readings from exactly this shape under
 *    `CACHE_STORE=array`. The fixture therefore writes through `Setting::putForStore()` — the
 *    production writer — and {@see self::test_premise_the_fixture_gate_is_visible_to_the_reader}
 *    asserts the reader really sees it before any door case runs.
 *
 * 4. **`Testimonial` HAS NO SCOPE AT ALL** (`CLAUDE.md` §1's last row), so a `Testimonial::find()`
 *    here would answer against whichever tenant happened to resolve. Every row assertion reads
 *    `DB::table('testimonials')`. A raw READ is safe; it is a raw WRITE that goes stale.
 *
 * 5. **A CUSTOMER TOKEN TAKES THE SAFE BRANCH.** These two doors are `custom.auth`, and a merchant's
 *    or driver's token passes it while `auth('customers')` stays null. The gate's inputs come from
 *    `resolveStoreCustomer()` and the already-store-verified product, never from request input, and
 *    {@see self::test_the_gate_cannot_be_turned_off_by_request_input} drives the attacker's shape.
 *
 * 6. **"NO ROW WAS WRITTEN" IS SATISFIED BY A 404.** Each door case asserts the route exists.
 *
 * @see \App\Support\Commerce\ReviewEligibility                           the decision and the gate
 * @see \Tests\Feature\Commerce\VerifiedPurchaseReviewTest                the badge, the other half
 * @see \Tests\Feature\Security\Gap193ReviewPurchaseGateAndTenancyTest    the default, still pinned
 */
final class ReviewPurchaseGateTest extends SecurityTestCase
{
    use RefreshDatabase;
    use ScansPhpMethods;

    private const DOORS = ['product-rating', 'add-review'];

    /*
    |--------------------------------------------------------------------------
    | fixture
    |--------------------------------------------------------------------------
    */

    /** @return array{0: User, 1: \App\Models\Store, 2: Category, 3: Product} */
    private function tenantWithAProduct(string $tag): array
    {
        [$merchant, $store] = $this->makeTenant();

        /* No `created_by`: `categories` has no such column — measured by the sibling GAP-193 test,
           and `CLAUDE.md` §1's "the migrations are not the schema" is why it is not assumed. */
        $category = Category::forceCreate([
            'name' => $tag . '-cat', 'slug' => $tag . '-cat-' . uniqid(),
            'store_id' => $store->id,
        ]);

        $product = Product::forceCreate([
            'name' => $tag . '-product', 'slug' => $tag . '-' . uniqid(),
            'price' => 100.00, 'sale_price' => 100.00,
            'product_stock' => 10, 'track_stock' => 0, 'variant_product' => 0,
            'status' => 1, 'stock_status' => 'in_stock', 'category_id' => $category->id,
            'store_id' => $store->id, 'created_by' => $merchant->id,
        ]);

        return [User::find($merchant->id), $store, $category, $product];
    }

    private function shopper($store, string $tag): Customer
    {
        return Customer::forceCreate([
            'first_name' => $tag, 'last_name' => 'Shopper',
            'email' => $tag . '-' . uniqid() . '@e.test',
            'mobile' => '555' . random_int(100000, 999999), 'password' => bcrypt('x'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);
    }

    /**
     * Turn the gate on for one store, THROUGH THE PRODUCTION WRITER.
     *
     * Trap 3 of the class docblock: `Setting` is `Cachable`, so `DB::table('settings')->insert()`
     * would leave `ReviewEligibility::requiresPurchase()` — an Eloquent read — serving the
     * pre-write state for the rest of the test, and every refusal case below would then be
     * measuring a store whose gate is OFF and reporting the default behaviour as a gate.
     */
    private function gate($store, User $merchant, string $value = ReviewEligibility::ON): void
    {
        Setting::putForStore(ReviewEligibility::SETTING, $value, $store->id, $merchant->id);
    }

    /** A signed-in purchase of one product. `is_guest = 0` is the clause that matters. */
    private function purchase($store, Customer $shopper, array $productIds, array $attributes = [])
    {
        $lines = [];
        foreach ($productIds as $id) {
            $lines[] = ['product_id' => $id, 'qty' => 1, 'price' => 100];
        }

        return $this->makeOrder($store, array_merge([
            'customer_id' => $shopper->id,
            'is_guest' => 0,
            'product_json' => json_encode($lines),
            'product_id' => implode(',', $productIds),
        ], $attributes));
    }

    /** The rows as the TABLE holds them. Never `Testimonial::find()` — trap 4. */
    private function rows(int $productId): array
    {
        return DB::table('testimonials')->where('product_id', $productId)->get()->all();
    }

    private function payload(string $door, Product $product, Customer $shopper, array $extra = []): array
    {
        $base = $door === 'product-rating'
            ? ['id' => $product->id, 'user_id' => $shopper->id, 'rating_no' => 5,
               'title' => 'A review', 'description' => 'Five stars.']
            : ['product_id' => $product->id, 'category_id' => $product->category_id,
               'rating_no' => 5, 'title' => 'A review', 'description' => 'Five stars.', 'status' => 1];

        return array_merge($base, $extra);
    }

    private function door($store, Customer $shopper, string $door, array $payload): \Illuminate\Testing\TestResponse
    {
        $token = $shopper->createToken('gate')->plainTextToken;

        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->postJson('/api/' . $store->slug . '/' . $door, $payload);

        $this->assertNotSame(404, $response->status(), sprintf(
            'premise: api/{slug}/%s exists. Trap 6 -- a "no row was written" assertion is '
            . 'satisfied by a 404 and would report a gate that is not there.', $door
        ));

        return $response;
    }

    /** Assert a response is THIS gate's refusal, by its reason and not only by its shape. */
    private function assertRefusedByTheGate($response, string $door): void
    {
        $this->assertSame(0, (int) $response->json('status'), sprintf(
            '%s ACCEPTED a review from a shopper who bought nothing while this store requires a '
            . 'purchase. Body: %s', $door, $response->getContent()
        ));

        $this->assertSame(ReviewEligibility::refusalMessage(), $response->json('message'), sprintf(
            '%s refused, but for some OTHER reason -- trap 1. `Product not found.`, a validator '
            . 'and a 500 are all `status: 0` too, so a refusal asserted without its reason says '
            . 'nothing about this gate. Body: %s', $door, $response->getContent()
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | 0 — premises
    |--------------------------------------------------------------------------
    */

    /**
     * TRAP 3, AND THE PREMISE FOR EVERY REFUSAL BELOW. Without it a fixture whose write never
     * reached the reader would make the whole file pass as a description of the DEFAULT.
     *
     * Asserted in BOTH directions and from BOTH sides: the raw table and the Eloquent reader agree
     * before the write and after it.
     */
    public function test_premise_the_fixture_gate_is_visible_to_the_reader(): void
    {
        [$merchant, $store] = $this->tenantWithAProduct('pre');

        $this->assertFalse(ReviewEligibility::requiresPurchase($store->id),
            'premise: a store that has never saved the setting has no gate. This is `J19`\'s '
            . 'answer (b): the default is the absent row, which is what lets the gate ship with no '
            . 'migration and no backfill.');

        $this->gate($store, $merchant);

        $this->assertSame(ReviewEligibility::ON, DB::table('settings')
            ->where('store_id', $store->id)->where('name', ReviewEligibility::SETTING)->value('value'),
            'premise: the fixture really wrote the row.');

        $this->assertTrue(ReviewEligibility::requiresPurchase($store->id),
            'the ELOQUENT reader does not see the row the table holds. `Setting` is `Cachable`, so '
            . 'this is the stale-read hazard `CLAUDE.md` records -- write through the model.');

        $this->gate($store, $merchant, ReviewEligibility::OFF);

        $this->assertFalse(ReviewEligibility::requiresPurchase($store->id),
            'turning the gate back OFF must be visible too, or the merchant can only ever switch '
            . 'it on. That is the clause of the save handler that is load-bearing rather than '
            . 'copied from `StockSettings()`.');
    }

    /**
     * The one row-count fact `P1-PLT-07` is about, asserted on this setting's own name: a second
     * save must UPDATE, never add a second row for the same (name, store).
     */
    public function test_a_second_save_updates_the_row_rather_than_adding_one(): void
    {
        [$merchant, $store] = $this->tenantWithAProduct('one-row');

        $this->gate($store, $merchant, ReviewEligibility::ON);
        $this->gate($store, $merchant, ReviewEligibility::OFF);
        $this->gate($store, $merchant, ReviewEligibility::ON);

        $this->assertSame(1, DB::table('settings')
            ->where('store_id', $store->id)->where('name', ReviewEligibility::SETTING)->count(),
            'a second row for the same (name, store) is `P1-PLT-07`: the readers then serve '
            . 'whichever row comes first, so the merchant\'s switch becomes a coin toss.');
    }

    /*
    |--------------------------------------------------------------------------
    | 1 — THE INVERSION: the gate on, both doors
    |--------------------------------------------------------------------------
    */

    /**
     * THE INVERTED CASE GAP-193 ASKED FOR, on BOTH doors.
     *
     * One behaviour, two endpoints. A gate on only one of them is a review surface a shopper reaches
     * by choosing the other spelling — and this writer family's recorded failure mode is exactly
     * that (`ReviewTargetOwnership`'s docblock: five writers, five copies of one predicate, and a
     * sixth with none), so the two doors are driven by the same data set rather than by two cases
     * somebody might keep in step.
     *
     * @dataProvider doors
     */
    public function test_a_shopper_who_bought_nothing_is_refused_when_the_store_requires_a_purchase(string $door): void
    {
        [$merchant, $store, , $product] = $this->tenantWithAProduct('gate-' . substr(md5($door), 0, 6));
        $shopper = $this->shopper($store, 'nobuy');

        $this->gate($store, $merchant);

        $this->assertSame([], $this->rows($product->id), 'premise: no review yet.');

        $response = $this->door($store, $shopper, $door, $this->payload($door, $product, $shopper));

        $this->assertRefusedByTheGate($response, $door);

        $this->assertSame([], $this->rows($product->id), sprintf(
            '%s refused in its body and WROTE THE ROW ANYWAY. A refusal that still publishes is '
            . 'worse than no gate: the merchant believes the rule is in force.', $door
        ));
    }

    /**
     * THE OTHER DIRECTION, WHICH IS WHAT MAKES THE CASE ABOVE A GATE RATHER THAN AN OUTAGE.
     *
     * Without this, `return false` in `ReviewEligibility::allows()` would satisfy every refusal case
     * in this file while closing the review surface of every store that turned the setting on.
     *
     * @dataProvider doors
     */
    public function test_a_shopper_who_did_buy_it_is_admitted_when_the_store_requires_a_purchase(string $door): void
    {
        [$merchant, $store, , $product] = $this->tenantWithAProduct('buy-' . substr(md5($door), 0, 6));
        $shopper = $this->shopper($store, 'didbuy');

        $this->gate($store, $merchant);
        $this->purchase($store, $shopper, [$product->id]);

        $this->assertTrue(VerifiedPurchase::isVerified($shopper->id, $product->id, $store->id),
            'premise: the shared predicate agrees this shopper bought it. Without this the case '
            . 'below could pass because the gate is off rather than because it opened.');

        $response = $this->door($store, $shopper, $door, $this->payload($door, $product, $shopper));

        $this->assertSame(1, (int) $response->json('status'), sprintf(
            '%s refused a shopper who DID buy the product. Body: %s', $door, $response->getContent()
        ));

        $rows = $this->rows($product->id);
        $this->assertCount(1, $rows, 'the admitted review must be published.');
        $this->assertSame(1, (int) $rows[0]->verified_purchase,
            'the gate and the badge ask the same function, so a review this gate admits must also '
            . 'carry the badge. If these two ever disagree, "verified" means two things.');
    }

    /** @return array<string, array{0:string}> */
    public static function doors(): array
    {
        $out = [];
        foreach (self::DOORS as $door) {
            $out[$door] = [$door];
        }

        return $out;
    }

    /**
     * THE DEFAULT IS UNCHANGED, asserted here as well as in the GAP-193 file.
     *
     * Said twice on purpose. That file's case is about the ABSENCE of a gate and would stay green if
     * someone later made the setting default to ON — because its fixture writes no row and a changed
     * default is invisible to it. This case names the default as the behaviour of a store with no
     * row, so a flipped default is a red test here even though nothing else in the product changed.
     *
     * @dataProvider doors
     */
    public function test_a_store_that_has_not_turned_the_gate_on_still_accepts_an_unverified_review(string $door): void
    {
        [, $store, , $product] = $this->tenantWithAProduct('deflt-' . substr(md5($door), 0, 6));
        $shopper = $this->shopper($store, 'default');

        $this->assertNull(DB::table('settings')
            ->where('store_id', $store->id)->where('name', ReviewEligibility::SETTING)->value('value'),
            'premise: this store has no setting row, which is every store that exists today.');

        $response = $this->door($store, $shopper, $door, $this->payload($door, $product, $shopper));

        $this->assertSame(1, (int) $response->json('status'), sprintf(
            'THE GATE DENIED A JOURNEY THAT WORKS TODAY. `J19`\'s answer (a) is that the rule is '
            . 'per-store and OFF by default: a store that sells in person, or whose orders predate '
            . 'any verified-purchase record, would otherwise refuse every genuine buyer. Body: %s',
            $response->getContent()
        ));

        $rows = $this->rows($product->id);
        $this->assertCount(1, $rows);
        $this->assertSame(0, (int) $rows[0]->verified_purchase,
            'and it is recorded as UNVERIFIED, which is the badge half CUST-005 already shipped.');
    }

    /*
    |--------------------------------------------------------------------------
    | 2 — the gate is PER STORE, and the setting is not a platform rule
    |--------------------------------------------------------------------------
    */

    /**
     * ONE STORE'S CHOICE IS NOT ANOTHER'S. `Setting` is read by (name, store), but
     * `requiresPurchase()` is handed a store id, and a predicate that lost it would read the FIRST
     * row of that name in the table — which is the shape `P1-PLT-07` records.
     *
     * Store A turns the gate on; store B's shopper, who has bought nothing, must still be admitted.
     */
    public function test_one_stores_gate_does_not_close_another_stores_review_surface(): void
    {
        [$merchantA, $storeA] = $this->tenantWithAProduct('iso-a');
        [, $storeB, , $productB] = $this->tenantWithAProduct('iso-b');

        $this->gate($storeA, $merchantA);

        $this->assertNotSame((int) $storeA->id, (int) $storeB->id, 'premise: two tenants.');
        $this->assertTrue(ReviewEligibility::requiresPurchase($storeA->id), 'premise: A is gated.');
        $this->assertFalse(ReviewEligibility::requiresPurchase($storeB->id),
            'B never saved the setting, so B must have no gate. If this is true, a store\'s '
            . 'review rule has become the platform\'s.');

        $shopperB = $this->shopper($storeB, 'iso-b');
        $response = $this->door($storeB, $shopperB, 'add-review', $this->payload('add-review', $productB, $shopperB));

        $this->assertSame(1, (int) $response->json('status'),
            'store B\'s shopper was refused by store A\'s setting. Body: ' . $response->getContent());
        $this->assertCount(1, $this->rows($productB->id));
    }

    /*
    |--------------------------------------------------------------------------
    | 3 — WHAT COUNTS AS A PURCHASE is the badge's definition and not a second one
    |--------------------------------------------------------------------------
    */

    /**
     * THREE ORDERS THAT ARE NOT A PURCHASE FOR THIS PURPOSE, each refused.
     *
     * The point is not to re-test `VerifiedPurchase` — `VerifiedPurchaseReviewTest` owns its
     * clauses — it is that the GATE inherits them. A second predicate written here would be the
     * duplicated-walk hazard on a surface whose symptom is a shopper being told they did not buy
     * something they did, so this case is what says the gate asks the shared function.
     *
     * @dataProvider nonPurchases
     */
    public function test_an_order_that_is_not_a_qualifying_purchase_does_not_open_the_gate(
        string $label, array $orderAttributes, bool $sameProduct
    ): void {
        [$merchant, $store, , $product] = $this->tenantWithAProduct('np-' . substr(md5($label), 0, 6));
        $other = Product::forceCreate([
            'name' => 'np-other', 'slug' => 'np-other-' . uniqid(),
            'price' => 50.00, 'sale_price' => 50.00, 'product_stock' => 5,
            'track_stock' => 0, 'variant_product' => 0, 'status' => 1,
            'stock_status' => 'in_stock', 'category_id' => $product->category_id,
            'store_id' => $store->id, 'created_by' => $merchant->id,
        ]);

        $shopper = $this->shopper($store, 'np');
        $this->gate($store, $merchant);

        $this->purchase($store, $shopper, [$sameProduct ? $product->id : $other->id], $orderAttributes);

        $this->assertFalse(VerifiedPurchase::isVerified($shopper->id, $product->id, $store->id),
            "premise: {$label} is not a qualifying purchase of this product.");

        $response = $this->door($store, $shopper, 'add-review', $this->payload('add-review', $product, $shopper));

        $this->assertRefusedByTheGate($response, "add-review ({$label})");
        $this->assertSame([], $this->rows($product->id));
    }

    /** @return array<string, array{0:string,1:array,2:bool}> */
    public static function nonPurchases(): array
    {
        return [
            /* `delivered_status` 2 and 3 are `VerifiedPurchase::WITHDRAWN_FULFILMENT_STATUSES`. */
            'a cancelled order' => ['a cancelled order', ['delivered_status' => 2], true],
            'a returned order' => ['a returned order', ['delivered_status' => 3], true],
            'a guest order' => ['a guest checkout', ['is_guest' => 1], true],
            'an order of another product' => ['an order of a different product', [], false],
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | 4 — the refusal's SHAPE: not a 401, and not driven by request input
    |--------------------------------------------------------------------------
    */

    /**
     * TRAP 2. A 401 HERE WOULD LOG EVERY FLUTTER USER OUT.
     *
     * `CLAUDE.md` §1: `ApiResponser::error()` answers HTTP 200 with `{status: 0}` and a 401 must be
     * passed explicitly — and the shipped app forces a logout on any 401, so a new one on a path a
     * client calls is a user-visible regression. The refusal is a product rule, not an
     * authentication failure, and this asserts the distinction rather than trusting it.
     */
    public function test_a_refused_review_is_not_a_401(): void
    {
        [$merchant, $store, , $product] = $this->tenantWithAProduct('not401');
        $shopper = $this->shopper($store, 'not401');
        $this->gate($store, $merchant);

        $response = $this->door($store, $shopper, 'add-review', $this->payload('add-review', $product, $shopper));

        $this->assertSame(200, $response->status(),
            'the gate answered ' . $response->status() . '. The shipped Flutter app logs the user '
            . 'out on any 401, so this refusal must stay an HTTP 200 with `status: 0`.');
        $this->assertRefusedByTheGate($response, 'add-review');
    }

    /**
     * TRAP 5. THE GATE'S INPUTS COME FROM THE PRINCIPAL, SO REQUEST INPUT CANNOT OPEN IT.
     *
     * `CLAUDE.md` §1 records four separate defects from a predicate built out of request input, and
     * the `custom.auth` family's single most productive pattern is a handler that falls back to
     * `$request->some_id`. The attacker's shapes are all three of this family's spellings at once:
     * a `user_id` naming someone who DID buy the product, a `store_id` naming a store with no gate,
     * and the setting's own name posted as `off`.
     */
    public function test_the_gate_cannot_be_turned_off_by_request_input(): void
    {
        [$merchant, $store, , $product] = $this->tenantWithAProduct('input-a');
        [, $openStore] = $this->tenantWithAProduct('input-b');

        $buyer = $this->shopper($store, 'buyer');
        $attacker = $this->shopper($store, 'attacker');

        $this->gate($store, $merchant);
        $this->purchase($store, $buyer, [$product->id]);

        $this->assertTrue(VerifiedPurchase::isVerified($buyer->id, $product->id, $store->id),
            'premise: the id the attacker borrows really is a verified buyer, so admitting it '
            . 'would be the defect and not a coincidence.');
        $this->assertFalse(ReviewEligibility::requiresPurchase($openStore->id),
            'premise: the store id the attacker borrows really has no gate.');

        $response = $this->door($store, $attacker, 'add-review', $this->payload('add-review', $product, $attacker, [
            'user_id' => $buyer->id,
            'customer_id' => $buyer->id,
            'store_id' => $openStore->id,
            ReviewEligibility::SETTING => 'off',
            'verified_purchase' => 1,
        ]));

        $this->assertRefusedByTheGate($response, 'add-review with borrowed ids');
        $this->assertSame([], $this->rows($product->id),
            'a posted `user_id`, `store_id` or `review_requires_purchase` opened the gate. The '
            . 'gate must read the authenticated principal and the route\'s store, never the body.');
    }

    /*
    |--------------------------------------------------------------------------
    | 5 — `J19` answer (b): reviews already published STAY published
    |--------------------------------------------------------------------------
    */

    /**
     * TURNING THE GATE ON IS NOT RETROSPECTIVE, and that is a decision rather than an omission.
     *
     * Unpublishing merchant content on a settings change is destructive and unrecoverable, and it
     * would also be a lie about the past: those reviews were admitted under the rule in force when
     * they were written. The badge already tells a shopper which reviews are attested.
     *
     * Driven through the REAL panel save, because that is the only moment at which a product could
     * decide to re-check history.
     */
    public function test_turning_the_gate_on_leaves_reviews_that_are_already_published_alone(): void
    {
        [$merchant, $store, , $product] = $this->tenantWithAProduct('retro');
        $shopper = $this->shopper($store, 'retro');

        /* Published while the gate was off, through the door, so the row is the product's own. */
        $before = $this->door($store, $shopper, 'add-review', $this->payload('add-review', $product, $shopper));
        $this->assertSame(1, (int) $before->json('status'), 'premise: it was accepted. Body: ' . $before->getContent());

        $rows = $this->rows($product->id);
        $this->assertCount(1, $rows, 'premise: one published, unverified review exists.');
        $this->assertSame(1, (int) $rows[0]->status, 'premise: and it is live.');
        $this->assertSame(0, (int) $rows[0]->verified_purchase, 'premise: with no badge.');

        $this->actingAs($merchant)->post('/review-settings', [ReviewEligibility::SETTING => 'on'])
            ->assertSessionMissing('error');

        $this->assertTrue(ReviewEligibility::requiresPurchase($store->id), 'premise: the save landed.');

        $after = $this->rows($product->id);
        $this->assertCount(1, $after, 'turning the gate on DELETED a published review.');
        $this->assertSame(1, (int) $after[0]->status,
            'turning the gate on UNPUBLISHED a review that was admitted under the rule in force '
            . 'when it was written. `J19` answer (b): the setting governs admission, never '
            . 'retrospect, and a merchant is told so on the panel.');
        $this->assertSame((int) $rows[0]->id, (int) $after[0]->id, 'it is the same row.');
    }

    /*
    |--------------------------------------------------------------------------
    | 6 — the merchant's own surface
    |--------------------------------------------------------------------------
    */

    /**
     * THE SWITCH IS REACHABLE AND IT SAVES BOTH WAYS.
     *
     * The OFF direction is the half that is easy to omit and impossible to notice: an unchecked
     * checkbox posts NOTHING, so a handler that only writes the key it was sent leaves a store that
     * turned the gate on unable to turn it off again, with a switch that renders unchecked and a
     * gate that is still closed.
     */
    public function test_the_merchant_can_turn_the_gate_on_and_off_from_the_settings_panel(): void
    {
        [$merchant, $store] = $this->tenantWithAProduct('panel');

        $this->actingAs($merchant)->post('/review-settings', [ReviewEligibility::SETTING => 'on'])
            ->assertSessionHas('success');

        $this->assertSame(ReviewEligibility::ON, DB::table('settings')
            ->where('store_id', $store->id)->where('name', ReviewEligibility::SETTING)->value('value'));

        /* The un-check: the key is ABSENT, exactly as a browser posts it. */
        $this->actingAs($merchant)->post('/review-settings', [])
            ->assertSessionHas('success');

        $this->assertSame(ReviewEligibility::OFF, DB::table('settings')
            ->where('store_id', $store->id)->where('name', ReviewEligibility::SETTING)->value('value'),
            'an unchecked switch posts nothing, so the handler must write `off` explicitly. '
            . 'Without that the merchant can turn this gate on exactly once.');

        $this->assertFalse(ReviewEligibility::requiresPurchase($store->id),
            'and the reader must agree, or the screen and the behaviour have parted company.');
    }

    /**
     * THE TAB REALLY SERVES THIS PANEL, AND THE FAILURE MODE IT GUARDS IS NOT AN ERROR.
     *
     * The rail's buttons carry no pane of their own: `.tab-content` is EMPTY in
     * `setting/index.blade.php` and each pane is fetched by `POST /setting-form` with `tab_type`.
     * `settingForm()` dispatches on a map and ends `$views[$tabType] ?? $views['email_setting']`,
     * so a tab whose map entry is missing **does not error** — it serves the EMAIL panel under
     * this tab's name, with a Save button that writes mail credentials. HTTP 200, `is_success`
     * true, a perfectly rendered screen, and the wrong one. Nothing short of reading the returned
     * HTML sees it.
     */
    public function test_the_settings_screen_serves_this_panel_for_its_own_tab(): void
    {
        [$merchant] = $this->tenantWithAProduct('pane');

        $response = $this->actingAs($merchant)
            ->postJson('/setting-form', ['tab_type' => 'review_setting']);

        $response->assertOk();
        $this->assertTrue((bool) $response->json('is_success'),
            'the pane fetch failed outright. Body: ' . $response->getContent());

        $html = (string) $response->json('data.content');

        $this->assertStringContainsString('name="review_requires_purchase"', $html,
            'the Review Settings tab did not serve the review panel.');
        $this->assertStringContainsString(__('Who can review a product'), $html);
        $this->assertStringNotContainsString('mail_username', $html,
            'the tab served the EMAIL panel. That is what a missing `$views` entry does here: '
            . '`?? $views[\'email_setting\']` turns a routing mistake into a different screen '
            . 'rather than an error.');
    }

    /**
     * THE PANEL'S POST TARGET IS GATED, AND THE REFUSAL IS A REDIRECT.
     *
     * `P1-SEC-27` is this family's recorded defect: `settingForm()` refused a user without
     * `Manage Setting` while the POST target it renders had no check at all, so a merchant's staff
     * reached every tab by URL. A staff member inside the tenant is the principal that found it —
     * `creatorId()` is the owner's id, not their own, so `StoreSettingsAccess::permits()` falls
     * through to `isAbleTo('Manage Setting')`.
     */
    public function test_a_tenant_member_without_the_settings_permission_cannot_save_the_gate(): void
    {
        [$merchant, $store] = $this->tenantWithAProduct('perm');
        $staff = $this->makeStaff($merchant);

        $this->assertFalse(\App\Services\StoreSettingsAccess::permits(User::find($staff->id)),
            'premise: this principal is refused by the shared decision, so the case below is '
            . 'about the handler honouring it.');

        $this->actingAs(User::find($staff->id))
            ->post('/review-settings', [ReviewEligibility::SETTING => 'on'])
            ->assertSessionHas('error');

        $this->assertNull(DB::table('settings')
            ->where('store_id', $store->id)->where('name', ReviewEligibility::SETTING)->value('value'),
            'a user without the settings permission changed this store\'s review rule.');
    }

    /**
     * A SAVE WRITES THE CALLER'S OWN STORE AND NOTHING ELSE.
     *
     * The same merchant owns two stores and switches `current_store` between saves, which is the
     * shape `SettingsCreatedByOwnershipTest` uses for the sibling tabs: a handler that lost the
     * store from the match key would move the first store's value instead of adding the second's.
     */
    public function test_a_save_in_one_store_does_not_move_another_stores_row(): void
    {
        [$merchant, $first] = $this->tenantWithAProduct('two-a');
        $second = $this->makeStore($merchant);

        $this->actingAs($merchant)->post('/review-settings', [ReviewEligibility::SETTING => 'on']);

        $merchant->current_store = $second->id;
        $merchant->save();

        $this->actingAs(User::find($merchant->id))->post('/review-settings', []);

        $this->assertSame(ReviewEligibility::ON, DB::table('settings')
            ->where('store_id', $first->id)->where('name', ReviewEligibility::SETTING)->value('value'),
            'the first store\'s gate was changed by a save in the second.');
        $this->assertSame(ReviewEligibility::OFF, DB::table('settings')
            ->where('store_id', $second->id)->where('name', ReviewEligibility::SETTING)->value('value'),
            'the second store got no row of its own.');
    }

    /*
    |--------------------------------------------------------------------------
    | 7 — the gate reads the stored value honestly
    |--------------------------------------------------------------------------
    */

    /**
     * ONLY `on` CLOSES THE GATE, AND IT IS READ TOLERANTLY BUT NOT LOOSELY.
     *
     * `settings.value` is a text column written by several generations of handler, so the reader
     * trims and lower-cases. What it must NOT do is treat every non-empty string as true: `'0'`,
     * `'off'` and `'false'` are all values a settings row can really hold, and any of them reading
     * as "gate on" would close a review surface the merchant never closed.
     *
     * @dataProvider storedValues
     */
    public function test_the_reader_only_closes_the_gate_for_an_explicit_on(string $stored, bool $expected): void
    {
        [$merchant, $store] = $this->tenantWithAProduct('val-' . substr(md5($stored), 0, 6));

        $this->gate($store, $merchant, $stored);

        $this->assertSame($expected, ReviewEligibility::requiresPurchase($store->id),
            "stored value " . var_export($stored, true) . ' read as the wrong gate state.');
    }

    /** @return array<string, array{0:string,1:bool}> */
    public static function storedValues(): array
    {
        return [
            'on' => ['on', true],
            'ON' => ['ON', true],
            'padded on' => ["  on\n", true],
            'off' => ['off', false],
            'zero' => ['0', false],
            'one' => ['1', false],
            'empty' => ['', false],
            'true' => ['true', false],
        ];
    }

    /**
     * IT FAILS OPEN, AND THE DIRECTION IS DELIBERATE.
     *
     * This gate refuses a shopper's content, so its failure mode must be today's behaviour and
     * never "nobody may review" — the opposite of `RefundPolicy::allows()`, which withholds money.
     * A store id that cannot name a store is the reachable shape of that: a slug whose store row
     * has gone, or a zero.
     */
    public function test_an_unresolvable_store_leaves_the_review_surface_open(): void
    {
        foreach ([0, -1, 999999, null, ''] as $storeId) {
            $this->assertFalse(ReviewEligibility::requiresPurchase($storeId), sprintf(
                'store id %s closed the gate. A settings read that cannot resolve a store must '
                . 'answer "no gate": failing closed here would silently shut every shop\'s review '
                . 'surface.', var_export($storeId, true)
            ));
            $this->assertTrue(ReviewEligibility::allows(1, 1, $storeId));
        }
    }

    /*
    |--------------------------------------------------------------------------
    | 8 — bilingual
    |--------------------------------------------------------------------------
    */

    /**
     * THE REFUSAL AND THE PANEL'S OWN STRINGS EXIST IN BOTH LANGUAGES.
     *
     * A refusal a shopper cannot read is a fault in the shop as far as they are concerned, and this
     * project is bilingual by requirement rather than by preference. Asserted through the real
     * translator at both locales, so a key present in `en.json` and missing from `ar.json` fails
     * here rather than rendering the English sentence to an Arabic-speaking shopper.
     */
    public function test_every_string_this_slice_adds_is_translated_in_both_languages(): void
    {
        $keys = [
            'Only customers who have bought this product can review it.',
            'Review Settings',
            'Who can review a product',
            'Only customers who bought the product can review it',
            'Review setting successfully updated.',
        ];

        foreach ($keys as $key) {
            App::setLocale('en');
            $english = __($key);
            App::setLocale('ar');
            $arabic = __($key);

            $this->assertSame($key, $english, "`{$key}` is missing from `resources/lang/en.json`.");
            $this->assertNotSame($key, $arabic, "`{$key}` is missing from `resources/lang/ar.json`, "
                . 'so an Arabic-speaking user is shown the English sentence.');
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $arabic,
                "`{$key}`'s Arabic value contains no Arabic script.");
        }

        App::setLocale('ar');
        $this->assertNotSame(
            'Only customers who have bought this product can review it.',
            ReviewEligibility::refusalMessage(),
            'the refusal the shopper actually receives is built by `refusalMessage()`, so it must '
            . 'go through the translator and not be a literal.'
        );

        App::setLocale('en');
    }

    /**
     * THE PANEL RENDERS IN ARABIC AND THE HINT IS WIRED TO THE CONTROL.
     *
     * Rendered rather than grepped: `__()` inside a Blade that is never compiled proves nothing,
     * and the hint's `aria-describedby` is the only thing that reads the paragraph out to a screen
     * reader. The direction itself (`<html dir>`) is the shared layout's and is unchanged by this
     * slice, which is why this case asserts the panel's own half and says so.
     */
    public function test_the_panel_renders_its_arabic_and_describes_its_switch(): void
    {
        $this->actingAs($this->makeMerchant());
        \Illuminate\Support\Facades\View::share('errors', new \Illuminate\Support\ViewErrorBag());

        foreach (['ar', 'en'] as $locale) {
            App::setLocale($locale);
            $html = view('setting.review_setting', ['setting' => []])->render();

            $this->assertStringContainsString(__('Who can review a product'), $html,
                "the {$locale} legend is not on the panel.");
            $this->assertStringContainsString('aria-describedby="review_requires_purchase-help"', $html,
                'the fieldset must name the hint, or the explanation of what the switch does is '
                . 'invisible to a screen reader.');
            $this->assertStringContainsString('id="review_requires_purchase-help"', $html,
                'the hint must carry the id the fieldset points at. A dangling '
                . '`aria-describedby` is worse than none: it silently resolves to nothing.');
            $this->assertStringContainsString('name="review_requires_purchase"', $html,
                'the switch must post the name the handler reads.');
            $this->assertMatchesRegularExpression('/<form[^>]+method="POST"/i', $html,
                'the panel rendered no real form. `{{ Form::model(...) }}` is an ESCAPED echo and '
                . 'only works because the helper returns an `Htmlable` -- if that ever changes the '
                . 'screen shows the markup as text, which no `__()` assertion would notice.');
            $this->assertStringContainsString('review-settings', $html,
                'and it must post to this slice\'s own route.');
        }

        App::setLocale('en');
    }

    /*
    |--------------------------------------------------------------------------
    | 9 — the census: a THIRD door cannot arrive ungated
    |--------------------------------------------------------------------------
    */

    /**
     * EVERY STOREFRONT REVIEW WRITER IS GATED — recognised by what it DOES, not by a list.
     *
     * `CLAUDE.md` §3: *"when a census hunts for something dangerous, enumerate the SAFE set
     * instead"*, and this writer family is the repository's own worked example of a hand-picked
     * list being the thing that was wrong — the GAP-193 census named four writers where there are
     * six, and the two it missed included a live cross-tenant write.
     *
     * So the population here is derived: every method of `ApiController` whose body CONSTRUCTS a
     * `Testimonial`. A third shopper-facing review door added later lands in the population by
     * construction and must carry the gate, rather than being invisible until someone remembers to
     * add it to a list.
     *
     * Bodies come from the tokeniser, so neither this file's prose nor the handlers' own docblocks
     * — all of which discuss the gate at length — can satisfy it.
     */
    public function test_every_review_writer_on_the_storefront_api_consults_the_gate(): void
    {
        $writers = [];

        foreach ($this->methodsIn('app/Http/Controllers/Api/ApiController.php') as $method) {
            if (str_contains($method['body'], 'new Testimonial(')) {
                $writers[$method['name']] = $method['body'];
            }
        }

        $this->assertSame(['product_rating', 'add_review'], array_keys($writers),
            'the set of storefront review writers changed. A NEW one must either consult '
            . '`ReviewEligibility::allows()` or state why the question is not expressible there, '
            . 'as the merchant-panel writers do (their `user_id` is a `users` id, not a '
            . '`customers` one). Found: ' . implode(', ', array_keys($writers)));

        foreach ($writers as $name => $body) {
            $this->assertStringContainsString('ReviewEligibility::allows(', $body, sprintf(
                '%s writes a review without consulting the purchase gate. One behaviour, two '
                . 'doors: a gate on only one of them is a review surface a shopper reaches by '
                . 'choosing the other endpoint.', $name
            ));
            $this->assertStringContainsString('VerifiedPurchase', $body, sprintf(
                '%s no longer records whether the reviewer bought it, so the badge half of '
                . 'CUST-005 is gone even though the gate remains.', $name
            ));
        }
    }
}
