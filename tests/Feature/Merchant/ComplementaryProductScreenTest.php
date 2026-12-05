<?php

namespace Tests\Feature\Merchant;

use App\Http\Controllers\ProductComplementController;
use App\Models\Product;
use App\Models\User;
use App\Services\ProductComplements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `PRD-005` — THE MERCHANT'S COMPLEMENTARY-PRODUCTS SCREEN, DRIVEN AT THE HANDLER.
 * =================================================================================================
 *
 * EVERY CASE CALLS THE HANDLER DIRECTLY, and that is not a convenience. `routes/web.php` puts
 * these four routes behind `['auth','xss','setlocate',…]`, and `CLAUDE.md` §1 records what that
 * does to a test: a middleware that answers first makes a handler-level check INVISIBLE, so the
 * route returns the same status whether or not the handler checks anything. That is how
 * `PlanController::planDisable` admitted a `Customer` typed `super admin` behind a gate whose HTTP
 * tests were green (`GAP-307`), twice on one day.
 *
 * AND EVERY REFUSAL IS KEYED ON ITS REASON. "Permission denied.", "Product not found." and "That
 * product is not in your store." are three different facts behind one 302, and a gateless
 * handler's own "not found" branch is a 302 as well — so a status assertion here would be
 * satisfied by the defect.
 *
 * -------------------------------------------------------------------------------------------------
 * THE DOOR: `{product}` IN THE PATH
 * -------------------------------------------------------------------------------------------------
 *
 * `Product` is registered with `StoreScope` and is NOT in `config/tenancy.php`'s `scoped_models`,
 * so the scope adds no predicate for any principal: route-model binding, or a bare
 * `Product::find($id)`, hands over any tenant's product. That is the S19 stock drain and
 * `GAP-242`/`GAP-243`. `ProductComplementController::product()` writes `products.store_id` out by
 * hand, and three cases below drive a foreign product id at three handlers.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THERE IS NO OPERATOR CASE
 * -------------------------------------------------------------------------------------------------
 *
 * `CLAUDE.md` §1's operator-first ordering exists because `isAbleTo()` alone REFUSES a platform
 * operator, so a gate that asks it first locks the operator out. This controller has no operator
 * limb on purpose, for the reason `ProductCollectionController` records: `getCurrentStore()`
 * answers a literal `1` for a `super admin` with no `current_store`, and store 1 is a real
 * merchant's store — an operator limb here would be a door INTO one tenant's catalogue rather than
 * a bypass of a permission, and the platform operator has no business curating a merchant's
 * suggestions. {@see self::test_the_platform_operator_is_not_given_a_door_into_store_one} pins
 * that, so the absence is a decision rather than an oversight.
 */
class ComplementaryProductScreenTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** @return array{0: User, 1: int} */
    private function merchant(array $permissions = ['Manage Products', 'Edit Products']): array
    {
        [$user, $store] = $this->makeTenant();

        foreach ($permissions as $permission) {
            $this->grantPermission($user, $permission);
        }

        return [$user->fresh(), (int) $store->id];
    }

    private function product(int $storeId, string $name): int
    {
        return (int) Product::forceCreate([
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name) . '-' . $storeId . '-' . uniqid(),
            'store_id' => $storeId,
            'created_by' => 1,
            'price' => 10,
            'product_stock' => 3,
            'track_stock' => 0,
            'status' => 1,
        ])->id;
    }

    private function request(array $input = []): Request
    {
        $request = Request::create('/product/1/complement', 'POST', $input);
        $request->setLaravelSession(app('session.store'));

        return $request;
    }

    private function flash(): string
    {
        return (string) (session('error') ?? session('success') ?? '');
    }

    /** Every row, read RAW: `product_complements` has no model, but neither has it a scope. */
    private function rows(): array
    {
        return DB::table(ProductComplements::TABLE)->orderBy('id')->get()->all();
    }

    // ---------------------------------------------------------------------------------------------
    // the gate
    // ---------------------------------------------------------------------------------------------

    /**
     * A MERCHANT WITHOUT `Edit Products` CANNOT WRITE, AND THE REFUSAL SAYS WHICH FACT IT IS.
     *
     * The read permission is granted here, so this case cannot pass because the caller was refused
     * at the door — it is specifically the WRITE gate under test, and the control below proves the
     * same caller reaches the screen.
     */
    public function test_a_merchant_without_the_write_permission_is_refused_by_reason(): void
    {
        [$merchant, $storeId] = $this->merchant(['Manage Products']);
        $phone = $this->product($storeId, 'Phone');
        $case = $this->product($storeId, 'Case');

        $this->actingAs($merchant);

        (new ProductComplementController)->store(
            $this->request(['complement_product_id' => (string) $case]),
            (string) $phone
        );

        $this->assertSame(__('Permission denied.'), $this->flash());
        $this->assertSame([], $this->rows());

        // CONTROL: the same caller, the same product, the READ handler — reachable.
        $view = (new ProductComplementController)->index((string) $phone);

        $this->assertInstanceOf(\Illuminate\View\View::class, $view);
        $this->assertSame('product_complement.index', $view->name());
    }

    /** NO PERMISSION AT ALL IS REFUSED AT THE READ HANDLER TOO. */
    public function test_a_merchant_with_no_product_permission_cannot_even_read_the_screen(): void
    {
        [$merchant, $storeId] = $this->merchant([]);
        $phone = $this->product($storeId, 'Phone');

        $this->actingAs($merchant);

        $answer = (new ProductComplementController)->index((string) $phone);

        $this->assertInstanceOf(\Illuminate\Http\RedirectResponse::class, $answer);
        $this->assertSame(__('Permission denied.'), $this->flash());
    }

    /**
     * THE PLATFORM OPERATOR IS NOT GIVEN A DOOR INTO STORE 1 — AND THE PERMISSION LIMB IS NOT THE
     * ONLY THING STOPPING THEM ANY MORE.
     *
     * A `super admin` holds no Laratrust permission — `isAbleTo()` refuses them (`CLAUDE.md` §1) —
     * so the first case below lands on `Permission denied.`.
     *
     * **This docblock used to stop there, and an independent review was right that it claimed more
     * than the test measured.** The refusal rested entirely on a GRANT SET, which is data:
     * `Utility::addNewData()`'s `$superadminNewPermission` grants 29 names and neither
     * `Manage Products` nor `Edit Products` is among them, so nothing in CODE refused an operator
     * who *did* hold one — and `getCurrentStore()` answers a hard-coded `1` for them, where a real
     * merchant's shop lives. Ticking either permission in the role editor would have opened it.
     *
     * So `gate()` gained an explicit limb at integration (2026-12-05) and this test gained the case
     * that measures it: an operator WITH the permission, who is refused for having chosen no store
     * rather than admitted into store 1. The two cases are kept apart because they are two
     * different refusals, and keying on the REASON rather than on "a redirect" is what tells them
     * apart — `CLAUDE.md` §1, a gateless handler's own "not found" branch is also a 302.
     *
     * The premises the review asked for are asserted rather than assumed: that store 1 really is
     * the store `getCurrentStore()` would hand the operator, and that it holds the merchant's
     * products — otherwise an empty `rows()` is also what an empty database gives.
     */
    public function test_the_platform_operator_is_not_given_a_door_into_store_one(): void
    {
        [$merchant, $storeId] = $this->merchant();
        $phone = $this->product($storeId, 'Phone');
        $case = $this->product($storeId, 'Case');

        // PREMISE: the store this fixture built is the one the operator's hard-coded `1` names, so
        // the refusals below are refusals about a store that exists and has data in it.
        $this->assertSame(1, $storeId, 'premise: the fixture store really is store 1');
        $this->assertNotSame([], \App\Models\Product::query()
            ->withoutGlobalScopes()->where('store_id', 1)->pluck('id')->all(),
            'premise: store 1 holds products, so an empty rows() is a refusal and not an empty table');

        $operator = User::forceCreate([
            'name' => 'Operator',
            'email' => 'operator-' . uniqid() . '@example.test',
            'password' => bcrypt('x'),
            'type' => 'super admin',
            'created_by' => 1,
            'email_verified_at' => now(),
        ]);

        // CASE 1 -- no permission. This is the limb that was already here.
        $this->actingAs($operator);

        (new ProductComplementController)->store(
            $this->request(['complement_product_id' => (string) $case]),
            (string) $phone
        );

        $this->assertSame(__('Permission denied.'), $this->flash());
        $this->assertSame([], $this->rows(), 'no row was written into a merchant\'s catalogue');

        // CASE 2 -- WITH the permission, which is the state the grant set happens to withhold today
        // and which no code refused before `gate()` gained its operator limb.
        $this->grantPermission(User::find($operator->id), 'Manage Products');
        $this->grantPermission(User::find($operator->id), 'Edit Products');
        $armed = User::find($operator->id);

        $this->assertTrue($armed->isAbleTo('Manage Products'),
            'premise: this operator really does hold the permission, so the refusal below is the '
            . 'store-selection limb and not the permission limb');
        $this->assertEmpty($armed->current_store,
            'premise: the operator has chosen no store, which is what makes getCurrentStore() '
            . 'answer its hard-coded 1');

        $this->actingAs($armed);

        (new ProductComplementController)->store(
            $this->request(['complement_product_id' => (string) $case]),
            (string) $phone
        );

        $this->assertSame(__('Select a store before editing complementary products.'), $this->flash(),
            'an operator holding the permission must be refused for having chosen no store, NOT '
            . 'handed store 1. A `Permission denied.` here would mean the grant did not take and '
            . 'this case is measuring the wrong limb.');
        $this->assertSame([], $this->rows(),
            'and still nothing written into store 1, which belongs to a real merchant');
    }

    // ---------------------------------------------------------------------------------------------
    // tenancy at the route parameter
    // ---------------------------------------------------------------------------------------------

    /**
     * ANOTHER TENANT'S PRODUCT ID IN THE PATH IS REFUSED AT ALL FOUR HANDLERS.
     *
     * This is the case that reddens if `product()` loses its `products.store_id` predicate or is
     * replaced by route-model binding. Each handler is driven with the SAME foreign id, because a
     * guard present on one handler and absent on another is the shape that has actually shipped
     * here (`GAP-234`, `GAP-242`, `GAP-243`).
     */
    public function test_another_tenants_product_id_is_refused_at_every_handler(): void
    {
        [$merchant] = $this->merchant();
        [$other, $otherStore] = $this->merchant();

        $theirPhone = $this->product((int) $otherStore, 'Their phone');
        $theirCase = $this->product((int) $otherStore, 'Their case');

        // A real row of the OTHER store, so "nothing happened" cannot be read as "nothing to do".
        $this->assertSame(
            ProductComplements::ADDED,
            ProductComplements::add($otherStore, $theirPhone, $theirCase)
        );

        $this->actingAs($merchant);

        $controller = new ProductComplementController;

        $this->assertInstanceOf(
            \Illuminate\Http\RedirectResponse::class,
            $controller->index((string) $theirPhone)
        );
        $this->assertSame(__('Product not found.'), $this->flash());

        $controller->store($this->request(['complement_product_id' => (string) $theirCase]), (string) $theirPhone);
        $this->assertSame(__('Product not found.'), $this->flash());

        $controller->destroy((string) $theirPhone, (string) $theirCase);
        $this->assertSame(__('Product not found.'), $this->flash());

        $controller->reorder($this->request(['positions' => [$theirCase => 9]]), (string) $theirPhone);
        $this->assertSame(__('Product not found.'), $this->flash());

        $rows = $this->rows();

        $this->assertCount(1, $rows, 'the other store\'s row is untouched');
        $this->assertSame(1, (int) $rows[0]->position, 'and it did not move');
    }

    /**
     * A CALLER WHO RESOLVES NO STORE SEES NOTHING, RATHER THAN EVERYTHING.
     *
     * This is `null_tenant => 'open'` arriving at a real screen. `getCurrentStore()` returns null
     * for a user with no `current_store` who created no store — a staff account in exactly that
     * state is built here — and the global scope adds NO predicate when no tenant resolves, so a
     * handler that let a null store reach its query would answer with whatever product the id
     * named, from any tenant. `product()` refuses on the null before the query is built.
     *
     * **AND THE ORPHAN PRODUCT IS WHY THE GUARD IS NOT MERELY TIDY — MEASURED.** `products.store_id`
     * is `nullable()` (`…_create_products_table`, 70 vendored modules write the table), and
     * Laravel's `where($column, null)` is NOT a comparison that matches nothing: `Builder::where()`
     * rewrites a null value to `whereNull()`, so `->where('products.store_id', $storeId)` with a
     * null store compiles to `where "products"."store_id" is null` and SELECTS every orphan row.
     * This case therefore plants an orphan product and asserts it is refused too; without it the
     * mutation that drops `|| $storeId === null` SURVIVES, which is how the hole was found.
     */
    public function test_a_caller_who_resolves_no_store_is_refused_rather_than_served(): void
    {
        [$owner, $storeId] = $this->merchant();
        $phone = $this->product($storeId, 'Phone');

        // The row the null predicate would select. `store_id` is nullable on `products` and this
        // is the shape a vendored module's half-written product takes.
        $orphan = (int) Product::forceCreate([
            'name' => 'Orphan product',
            'slug' => 'orphan-product-' . uniqid(),
            'store_id' => null,
            'created_by' => 1,
            'price' => 10,
            'product_stock' => 1,
            'track_stock' => 0,
            'status' => 1,
        ])->id;

        // A staff account of this tenant with no `current_store` and no store of its own, so
        // `getCurrentStore()` answers null: `Store::where('created_by', $staff->id)` finds none.
        $staff = User::forceCreate([
            'name' => 'Staff',
            'email' => 'staff-' . uniqid() . '@example.test',
            'password' => bcrypt('x'),
            'type' => 'staff',
            'created_by' => $owner->id,
            'current_store' => null,
            'email_verified_at' => now(),
        ]);

        $this->grantPermission($staff, 'Manage Products');
        $this->grantPermission($staff, 'Edit Products');

        $this->actingAs($staff->fresh());

        $this->assertNull(getCurrentStore(), 'premise: this caller really resolves no store');

        $controller = new ProductComplementController;

        $this->assertInstanceOf(
            \Illuminate\Http\RedirectResponse::class,
            $controller->index((string) $phone)
        );
        $this->assertSame(__('Product not found.'), $this->flash());

        $controller->store($this->request(['complement_product_id' => (string) $phone]), (string) $phone);
        $this->assertSame(__('Product not found.'), $this->flash());

        // The orphan, which a null store predicate would have resolved.
        $this->assertInstanceOf(
            \Illuminate\Http\RedirectResponse::class,
            $controller->index((string) $orphan)
        );
        $this->assertSame(__('Product not found.'), $this->flash());

        $controller->store($this->request(['complement_product_id' => (string) $orphan]), (string) $orphan);
        $this->assertSame(__('Product not found.'), $this->flash());

        $this->assertSame([], $this->rows());
    }

    /**
     * A POSTED `complement_product_id` NAMING ANOTHER TENANT'S PRODUCT IS REFUSED WITH ITS OWN
     * REASON — the `<select>` is a suggestion to the browser, not a constraint on the post.
     *
     * The distinct reason matters beyond politeness: "that product is not in your store" and
     * "please choose a product" are opposite facts, and a single message would make a cross-tenant
     * attempt indistinguishable from a merchant's typo in the log and on the screen.
     */
    public function test_a_posted_complement_from_another_store_is_refused_by_its_own_reason(): void
    {
        [$merchant, $storeId] = $this->merchant();
        [, $otherStore] = $this->merchant();

        $mine = $this->product($storeId, 'My phone');
        $theirs = $this->product((int) $otherStore, 'Their case');

        $this->actingAs($merchant);

        (new ProductComplementController)->store(
            $this->request(['complement_product_id' => (string) $theirs]),
            (string) $mine
        );

        $this->assertSame(__('That product is not in your store.'), $this->flash());
        $this->assertSame([], $this->rows());
    }

    /**
     * THE HANDLER READS THE ROUTE PARAMETER, NOT A BODY KEY OF THE SAME NAME.
     *
     * `Request::__get` reads `all()` BEFORE route parameters, so a handler shaped
     * `$request->product` would authorise one row and mutate another. Every id here is a METHOD
     * ARGUMENT, and this case proves it by POSTING a `product` key naming a product of ANOTHER
     * store while the route parameter names the caller's own: the write must land on the caller's
     * product and the foreign one must be untouched.
     */
    public function test_a_posted_product_key_cannot_displace_the_route_parameter(): void
    {
        [$merchant, $storeId] = $this->merchant();
        [, $otherStore] = $this->merchant();

        $mine = $this->product($storeId, 'My phone');
        $myCase = $this->product($storeId, 'My case');
        $theirs = $this->product((int) $otherStore, 'Their phone');

        $this->actingAs($merchant);

        (new ProductComplementController)->store(
            $this->request([
                'product' => (string) $theirs,
                'productId' => (string) $theirs,
                'complement_product_id' => (string) $myCase,
            ]),
            (string) $mine
        );

        $this->assertSame(__('Complementary product added.'), $this->flash());

        $rows = $this->rows();

        $this->assertCount(1, $rows);
        $this->assertSame($mine, (int) $rows[0]->product_id, 'the ROUTE parameter is the parent');
        $this->assertSame($storeId, (int) $rows[0]->store_id);
    }

    // ---------------------------------------------------------------------------------------------
    // what the merchant can actually do
    // ---------------------------------------------------------------------------------------------

    /** THE WHOLE JOURNEY: add two, reorder them, remove one, and the screen shows each state. */
    public function test_a_merchant_can_add_reorder_and_remove_a_suggestion(): void
    {
        [$merchant, $storeId] = $this->merchant();

        $phone = $this->product($storeId, 'Phone');
        $case = $this->product($storeId, 'Case');
        $charger = $this->product($storeId, 'Charger');

        $this->actingAs($merchant);

        $controller = new ProductComplementController;

        $controller->store($this->request(['complement_product_id' => (string) $case]), (string) $phone);
        $this->assertSame(__('Complementary product added.'), $this->flash());

        $controller->store($this->request(['complement_product_id' => (string) $charger]), (string) $phone);
        $this->assertSame(__('Complementary product added.'), $this->flash());

        $view = $controller->index((string) $phone);
        $this->assertSame(
            [$case, $charger],
            array_map(static fn (array $r): int => $r['product_id'], $view->getData()['chosen'])
        );

        $controller->reorder(
            $this->request(['positions' => [$charger => 1, $case => 2]]),
            (string) $phone
        );
        $this->assertSame(__('Complementary product order saved.'), $this->flash());

        $view = $controller->index((string) $phone);
        $this->assertSame(
            [$charger, $case],
            array_map(static fn (array $r): int => $r['product_id'], $view->getData()['chosen'])
        );

        $controller->destroy((string) $phone, (string) $case);
        $this->assertSame(__('Complementary product removed.'), $this->flash());

        $view = $controller->index((string) $phone);
        $this->assertSame(
            [$charger],
            array_map(static fn (array $r): int => $r['product_id'], $view->getData()['chosen'])
        );
    }

    /** THE SCREEN HANDS THE VIEW THE CEILING, so the help text cannot drift from the enforcement. */
    public function test_the_screen_states_the_same_ceiling_the_service_enforces(): void
    {
        [$merchant, $storeId] = $this->merchant();
        $phone = $this->product($storeId, 'Phone');

        $this->actingAs($merchant);

        $view = (new ProductComplementController)->index((string) $phone);

        $this->assertSame(ProductComplements::MAX_PER_PRODUCT, $view->getData()['maximum']);
    }

    // ---------------------------------------------------------------------------------------------
    // the rendered screen
    // ---------------------------------------------------------------------------------------------

    /**
     * The screen as a merchant's browser receives it.
     *
     * OVER HTTP, AND THAT IS FORCED RATHER THAN CHOSEN. `layouts/app.blade.php` evaluates
     * `\Request::route()->getName()`, which is NULL for a hand-made `Request`, so a handler-level
     * call cannot render this screen at all — `render()` throws *"Call to a member function
     * getName() on null"* before a byte of markup exists. The gate and tenancy cases above stay
     * at the handler for the reason in the class docblock; only the RENDER needs a real route.
     *
     * `satisfyUpdaterGate()` is required because `XSS::handle()` sends a caller to
     * `LaravelUpdater::welcome` when migrations look pending, and under `RefreshDatabase` they
     * always do. And the LANDED PATH is asserted rather than the status, because a module gate
     * answers `redirect()->route('dashboard')` — HTTP 200 on the dashboard, which a status
     * assertion photographs as the screen (`CLAUDE.md` §1).
     */
    private function screenHtml(User $merchant, int $productId): string
    {
        $this->satisfyUpdaterGate();

        $response = $this->actingAs($merchant)->get('/product/' . $productId . '/complement');

        $this->assertSame(200, $response->getStatusCode(), 'premise: the screen is reachable');

        $html = (string) $response->getContent();

        $this->assertStringContainsString(
            'product-complement.reorder" ',
            str_replace(
                route('product-complement.reorder', $productId),
                'product-complement.reorder" ',
                $html
            ),
            'premise: this is really the complementary-products screen and not the dashboard a '
            . 'module gate would have redirected to'
        );

        return $html;
    }

    /**
     * THE TWO FORMS SIT SIDE BY SIDE, NOT ONE INSIDE THE OTHER — asserted on the PARSED DOM.
     *
     * The screen carries two actions: save the order, and remove a row. A `<form>` cannot be
     * nested inside another — the HTML parser closes the outer one at the inner tag, so every
     * control after that point leaves the reorder submission and the merchant's reordering
     * silently stops working for all but the first rows. The remove forms therefore sit OUTSIDE
     * and each button reaches its own by `form="…"`. Only a parsed DOM can tell that from the
     * source's indentation.
     *
     * RENDERING IT IS ALSO THE ONLY WAY TO SEE THE BLADE COMPILER. `CLAUDE.md` §1 records three
     * 500s from `storeUncompiledBlocks()` running BEFORE `compileComments()`, none of whose
     * messages mentioned a comment — and this view is heavily commented. A handler test that only
     * inspects the returned `View` object never compiles it.
     */
    public function test_the_rendered_screen_keeps_the_remove_forms_outside_the_reorder_form(): void
    {
        [$merchant, $storeId] = $this->merchant();
        [, $otherStore] = $this->merchant();

        $phone = $this->product($storeId, 'Parent product');
        $resolvable = $this->product($storeId, 'Resolvable product');
        $foreign = $this->product((int) $otherStore, 'Foreign product');

        ProductComplements::add($storeId, $phone, $resolvable);

        // A historical row whose target does not resolve for this store, planted raw.
        DB::table(ProductComplements::TABLE)->insert([
            'store_id' => $storeId, 'product_id' => $phone,
            'complement_product_id' => $foreign, 'position' => 2,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $html = $this->screenHtml($merchant, $phone);

        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $xpath = new \DOMXPath($document);

        $reorder = $xpath->query('//form[contains(@action, "/complement/order")]');

        $this->assertSame(1, $reorder->length, 'there is exactly one reorder form');

        /*
         * THE ASSERTION IS "THE CONTROLS ARE INSIDE IT", NOT "NO FORM IS NESTED" — and the
         * difference was measured. Nesting the remove forms in the SOURCE and re-running this case
         * SURVIVES, because `DOMDocument` auto-closes the outer form at the inner `<form>` exactly
         * as a browser does: a `.//form` count inside the reorder form can NEVER be anything but
         * zero, so that assertion could not fail and proved nothing. What a browser really loses
         * is every control that falls after the inner tag, so that is what is asserted: both
         * position inputs and the submit button must be inside the reorder form.
         */
        $this->assertSame(
            2,
            $xpath->query('.//input[@type="number"]', $reorder->item(0))->length,
            'both position inputs are inside the reorder form'
        );
        $this->assertSame(
            1,
            $xpath->query('.//button[@type="submit"][not(@form)]', $reorder->item(0))->length,
            'and so is the button that submits it — a control after a nested <form> leaves the '
            . 'submission, which is the whole reason the remove forms are placed where they are'
        );

        $removes = $xpath->query('//form[.//input[@name="_method"][@value="DELETE"]]');

        $this->assertSame(2, $removes->length, 'one remove form per row, and both are DELETE');

        $buttons = $xpath->query('//button[@form]');

        $this->assertSame(2, $buttons->length);

        foreach ($buttons as $button) {
            $id = $button->getAttribute('form');

            $this->assertSame(
                1,
                $xpath->query('//form[@id="' . $id . '"]')->length,
                "the button's form=\"{$id}\" names exactly one form"
            );
            $this->assertNotSame(
                '',
                trim($button->getAttribute('aria-label')),
                'an icon button with no accessible name is an unlabelled control'
            );
        }

        // THE UNRESOLVABLE ROW IS SHOWN AND ITS NAME IS NEVER GUESSED.
        $this->assertStringContainsString(__('This product is no longer available'), $html);
        $this->assertStringContainsString('Resolvable product', $html);
        $this->assertStringNotContainsString(
            'Foreign product',
            $html,
            'the foreign target is listed as unavailable rather than named'
        );

        /*
         * EVERY POSITION INPUT IS LABELLED, AND THE `for` MUST RESOLVE.
         *
         * Counting the labels is not the same assertion: a `for` pointing at no element is an
         * unlabelled input that still has a label in the markup, and renaming the input's `id`
         * SURVIVED a draft of this case that only counted.
         */
        $labels = $xpath->query('//label[starts-with(@for, "position-")]');

        $this->assertSame(2, $labels->length);

        foreach ($labels as $label) {
            $for = $label->getAttribute('for');

            $this->assertSame(
                1,
                $xpath->query('//input[@id="' . $for . '"]')->length,
                "the label's for=\"{$for}\" resolves to exactly one input"
            );
            $this->assertNotSame('', trim($label->textContent));
        }

        $this->assertSame(
            1,
            $xpath->query('//table/caption')->length,
            'the table is captioned, so a screen reader announces what the rows are'
        );
    }

    /**
     * THE SCREEN RENDERS IN ARABIC TOO, and the heading is translated rather than echoed.
     *
     * `__()` falls back to its KEY, so an undeclared string makes the English screen right by
     * accident and answers the Arabic one in English. `ComplementaryProductsSurfaceTest` checks
     * the FILES; this checks the rendered page, which is the thing a merchant reads.
     */
    public function test_the_screen_renders_in_arabic(): void
    {
        [$merchant, $storeId] = $this->merchant();
        $phone = $this->product($storeId, 'Parent product');
        $case = $this->product($storeId, 'Case');

        ProductComplements::add($storeId, $phone, $case);

        /*
         * THE LOCALE IS SET THE WAY THE PRODUCT SETS IT, NOT BY `app()->setLocale()`.
         * `SetLocate` runs on the whole `web` group and resolves the language from the session,
         * then the cookie, then `users.language` — so a locale set in the test body is overwritten
         * before the view renders, and the first draft of this case read `lang="en"` against a
         * correct Arabic screen. A merchant whose account language is Arabic is the real path.
         */
        $merchant->language = 'ar';
        $merchant->save();

        $html = $this->screenHtml($merchant->fresh(), $phone);

        $arabic = json_decode((string) file_get_contents(base_path('resources/lang/ar.json')), true);

        foreach (['Complementary products', 'Save order', 'Remove', 'Product', 'Status', 'Order'] as $key) {
            $this->assertArrayHasKey($key, $arabic, $key);
            $this->assertStringContainsString(
                $arabic[$key],
                $html,
                "the Arabic screen prints the Arabic value for \"{$key}\""
            );
        }

        $this->assertStringNotContainsString(
            'Save order',
            $html,
            'and does not print the English string beside it'
        );
    }

    /** AN EMPTY POST IS A SENTENCE, NOT A STACK TRACE. */
    public function test_an_empty_post_asks_the_merchant_to_choose_a_product(): void
    {
        [$merchant, $storeId] = $this->merchant();
        $phone = $this->product($storeId, 'Phone');

        $this->actingAs($merchant);

        (new ProductComplementController)->store($this->request([]), (string) $phone);

        $this->assertSame(__('Please choose a product.'), $this->flash());
        $this->assertSame([], $this->rows());
    }
}
