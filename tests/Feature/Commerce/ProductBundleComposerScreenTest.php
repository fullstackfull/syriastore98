<?php

namespace Tests\Feature\Commerce;

use App\Models\Product;
use App\Services\Commerce\ProductBundleDefinitions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;

/**
 * OWNER DECISION `J62` (`PRD-005`, `GAP-184`) — THE MERCHANT'S OWN SCREEN FOR COMPOSING A BUNDLE.
 * ==================================================================================================
 *
 * WHY THIS SLICE EXISTS, STATED AS THE GAP IT CLOSES RATHER THAN AS A FEATURE. `J62` landed the
 * definition layer, the selection limits and the pricing integration, all mutation-proved — and
 * **left a merchant with no way to reach any of it.** Its own disposition table says so: *"a
 * merchant UI for composing a bundle — not built. The vendored module owns the bundle screens and
 * must not be edited; a first-party editor is its own slice."* This is that slice.
 *
 * **AND IT IS A SHAPE NO CENSUS IN THIS REPOSITORY COULD HAVE FOUND.**
 * `DeliveredScreenReachabilityTest` finds a delivered feature whose routes name only each other —
 * that is how `PRD-002`'s product-collections screens were found on 2026-12-05 (`5a8b01fee`),
 * reachable only by typing a uri. A service layer with **no routes at all** is invisible to it,
 * because there is no route for the census to ask about. So this file carries the entry-point
 * assertion itself (`test_the_screen_is_reachable_from_the_product_row`), which is the only
 * instrument that will say so if the link is ever dropped.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IS DELIBERATELY NOT ASSERTED HERE
 * -------------------------------------------------------------------------------------------------
 *
 * Not the definition vocabulary, the selection arithmetic or the engine's condition shape —
 * {@see \Tests\Unit\Commerce\FlexibleBundleThroughTheExistingEngineTest} owns those, and not the
 * per-tenant storage or the two ownership questions, which are
 * {@see ProductBundleDefinitionTenancyTest}'s. This file is about the DOOR: who may open it, whose
 * product it acts on, and whether what the form posts arrives at the service unchanged.
 *
 * **NO PRICE IS ASSERTED, BECAUSE NO PRICE IS RENDERED.** The ruling's *"Do not create a second
 * pricing engine"* is enforced on the layer below by a census over its own source; the screen's
 * share of that is to name WHICH rule prices the bundle and never what the price comes to, which is
 * why the rule select shows `pricing_method` and `rule_status` and not `field_json`.
 *
 * -------------------------------------------------------------------------------------------------
 * THE TRAP THIS FILE WAS WRITTEN AROUND
 * -------------------------------------------------------------------------------------------------
 *
 * `ProductBundle::fromArray()` returns **null** for a definition with an implicit bound, on purpose
 * — *"the ruling's word is explicit and a default would make 'choose three' mean whatever the
 * default happened to be."* A controller that helpfully filled in a missing `min` would destroy
 * that guarantee while every test below still passed, because the stored definition would be
 * *valid*. `test_a_flexible_bundle_with_an_implicit_bound_is_refused_rather_than_defaulted` is the
 * assertion that would notice, and it asserts the ABSENCE of a stored definition rather than a
 * message, because a controller could both default the bound AND flash a warning.
 */
class ProductBundleComposerScreenTest extends SecurityTestCase
{
    use RefreshDatabase;

    private function definitions(): ProductBundleDefinitions
    {
        return new ProductBundleDefinitions();
    }

    private function productIn($store, string $name): Product
    {
        return Product::forceCreate([
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name) . '-' . uniqid(),
            'description' => 'x',
            'price' => 100.00,
            'track_stock' => 1,
            'trending' => 0,
            'stock_status' => 'in_stock',
            'product_stock' => 20,
            'status' => 1,
            'variant_product' => 0,
            'stock_order_status' => 'not_allow',
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);
    }

    /** `product_pricing_rules` belongs to a module whose migration does not run in this suite. */
    private function makePricingRulesTable(): void
    {
        if (Schema::hasTable('product_pricing_rules')) {
            return;
        }

        Schema::create('product_pricing_rules', function ($table) {
            $table->id();
            $table->string('pricing_method')->nullable();
            $table->string('quantity_type')->nullable();
            $table->text('field_json')->nullable();
            $table->text('product_json')->nullable();
            $table->text('product_get_json')->nullable();
            $table->text('conditions')->nullable();
            $table->string('rule_status')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('store_id')->nullable()->index();
            $table->timestamps();
        });
    }

    private function makeRuleFor($store): int
    {
        $this->makePricingRulesTable();

        return (int) DB::table('product_pricing_rules')->insertGetId([
            'pricing_method' => 'simple_pricing',
            'quantity_type' => 'product',
            'field_json' => json_encode([['discount_type' => 'percentage_discount', 'discount_value' => 10]]),
            'product_json' => json_encode([]),
            'conditions' => json_encode([]),
            'rule_status' => 'apply_with_other_rules',
            'created_by' => $store->created_by,
            'store_id' => $store->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** A merchant who may both read and write their own catalogue. */
    private function merchantWhoMayEdit(): array
    {
        [$merchant, $store] = $this->makeTenant();

        $this->grantPermission($merchant, 'Manage Products');
        $this->grantPermission($merchant, 'Edit Products');

        return [$merchant->fresh(), $store];
    }

    // ═════════════════════════════════════════════════════════════════════════════ THE DOOR OPENS

    /**
     * THE POSITIVE CONTROL FIRST, so nothing below can be satisfied by a screen that refuses
     * everything — the discipline `UnguardedOrderWriterTrustBoundaryTest` records paying for twice.
     */
    public function test_a_merchant_can_open_the_composer_for_their_own_product(): void
    {
        [$merchant, $store] = $this->merchantWhoMayEdit();
        $parent = $this->productIn($store, 'Parent');
        $member = $this->productIn($store, 'Member');

        $response = $this->actingAs($merchant)
            ->get(route('product-bundle.index', $parent->id));

        $response->assertOk();
        $response->assertSee($parent->name, false);
        $response->assertSee($member->name, false);
    }

    /**
     * AND A FLEXIBLE DEFINITION WITH EXPLICIT LIMITS REACHES STORAGE, read back through the
     * service's own reader rather than out of the `settings` row — because what matters is that the
     * posted form produces a definition `ProductBundle::fromArray()` accepts, not that some JSON
     * was written.
     */
    public function test_a_flexible_definition_with_explicit_limits_is_stored(): void
    {
        [$merchant, $store] = $this->merchantWhoMayEdit();
        $parent = $this->productIn($store, 'Parent');
        $a = $this->productIn($store, 'Choice A');
        $b = $this->productIn($store, 'Choice B');

        $this->actingAs($merchant)
            ->post(route('product-bundle.store', $parent->id), [
                'kind' => 'flexible',
                'select_min' => 1,
                'select_max' => 2,
                'eligible' => [
                    ['product_id' => $a->id, 'min' => 0, 'max' => 1],
                    ['product_id' => $b->id, 'min' => 0, 'max' => 2],
                ],
            ]);

        $bundle = $this->definitions()->forProduct($store->id, $parent->id);

        $this->assertNotNull($bundle,
            'the composer posted a well-formed flexible definition and nothing was stored, so this '
            . 'screen is not wired to `ProductBundleDefinitions::remember()`');

        $this->assertTrue($bundle->isFlexible(), 'the stored definition is not the kind that was posted');
        $this->assertSame([$a->id, $b->id], $bundle->productIds());
        $this->assertSame(1, $bundle->selectMinimum());
        $this->assertSame(2, $bundle->selectMaximum());
    }

    /**
     * AND A FIXED ONE, because the two kinds take different form fields and a screen that handled
     * only the flexible half would satisfy every other case here.
     */
    public function test_a_fixed_definition_carries_its_per_member_quantities(): void
    {
        [$merchant, $store] = $this->merchantWhoMayEdit();
        $parent = $this->productIn($store, 'Parent');
        $a = $this->productIn($store, 'Two of these');
        $b = $this->productIn($store, 'One of those');

        $this->actingAs($merchant)
            ->post(route('product-bundle.store', $parent->id), [
                'kind' => 'fixed',
                'members' => [
                    ['product_id' => $a->id, 'quantity' => 2],
                    ['product_id' => $b->id, 'quantity' => 1],
                ],
            ]);

        $bundle = $this->definitions()->forProduct($store->id, $parent->id);

        $this->assertNotNull($bundle, 'a fixed definition was posted and nothing was stored');
        $this->assertTrue($bundle->isFixed());
        $this->assertSame(2, $bundle->requiredQuantityOf($a->id),
            '"two of this and one of that" is the thing the vendored `bundle_products` table could '
            . 'not express, and it is the reason this definition layer exists');
        $this->assertSame(1, $bundle->requiredQuantityOf($b->id));
    }

    /** And it can be removed again, or the screen is a one-way door. */
    public function test_a_definition_can_be_removed(): void
    {
        [$merchant, $store] = $this->merchantWhoMayEdit();
        $parent = $this->productIn($store, 'Parent');
        $a = $this->productIn($store, 'Choice A');

        $this->definitions()->remember($store->id, $parent->id, [
            'kind' => 'fixed',
            'members' => [['product_id' => $a->id, 'quantity' => 1]],
        ], $merchant->id);

        $this->assertNotNull($this->definitions()->forProduct($store->id, $parent->id),
            'premise: there must be a definition to remove');

        $this->actingAs($merchant)->delete(route('product-bundle.destroy', $parent->id));

        $this->assertNull($this->definitions()->forProduct($store->id, $parent->id));
    }

    /**
     * AND THE SCREEN RENDERS BACK WHAT IS STORED, or it is a CREATE screen wearing an EDIT screen's
     * name — a merchant who cannot see the limits they set cannot correct them, and would compose
     * the bundle again from scratch each time.
     *
     * Asserted on the FLEXIBLE kind because it is the one with per-member bounds, and those bounds
     * are the half `requiredQuantityOf()` cannot express: it answers the minimum alone, which is the
     * whole truth for a fixed member (`min === max`) and half of it for an eligible one. A screen
     * that rendered the minimum into both boxes would look right on every fixed bundle.
     */
    public function test_the_screen_renders_back_the_definition_already_stored(): void
    {
        [$merchant, $store] = $this->merchantWhoMayEdit();
        $parent = $this->productIn($store, 'Parent');
        $a = $this->productIn($store, 'Choice A');

        $this->definitions()->remember($store->id, $parent->id, [
            'kind' => 'flexible',
            'select_min' => 1,
            'select_max' => 1,
            'eligible' => [['product_id' => $a->id, 'min' => 2, 'max' => 7]],
        ], $merchant->id);

        /*
         * WHITESPACE IS COLLAPSED BEFORE THE ASSERTION, AND THE FIRST DRAFT WITHOUT THIS FAILED
         * AGAINST CORRECT MARKUP. The view puts each attribute of a long `<input>` on its own line,
         * so `name="..." value="..."` arrives with a newline and nine spaces between the two. A
         * test that pins indentation is a test of the formatter, and the next person to re-wrap the
         * element gets a red run that says nothing about the feature.
         */
        $markup = preg_replace('/\s+/', ' ', (string) $this->actingAs($merchant)
            ->get(route('product-bundle.index', $parent->id))
            ->assertOk()
            ->getContent());

        $this->assertStringContainsString(
            'name="eligible[' . $a->id . '][min]" value="2"',
            $markup,
            'the stored minimum is not rendered into its own box');

        $this->assertStringContainsString(
            'name="eligible[' . $a->id . '][max]" value="7"',
            $markup,
            'the stored MAXIMUM is not rendered into its own box. A screen that put the minimum in '
            . 'both would read correctly on every fixed bundle, because a fixed member\'s min and '
            . 'max are the same number.');
    }

    // ══════════════════════════════════════════════════════════════════ WHAT THE DOOR MUST REFUSE

    /**
     * A PRODUCT IS NOT A MEMBER OF ITS OWN BUNDLE, and nothing below `remember()` refuses it.
     *
     * `refusalForOwnership()` asks only whether every named product belongs to this store, and the
     * parent does — so a definition naming the parent as its own member is perfectly storable and
     * would price a product against itself. This is the one refusal the controller owns outright,
     * which is why it is asserted here rather than in the definition layer's own suite.
     */
    public function test_a_product_cannot_be_a_member_of_its_own_bundle(): void
    {
        [$merchant, $store] = $this->merchantWhoMayEdit();
        $parent = $this->productIn($store, 'Parent');

        $this->actingAs($merchant)
            ->post(route('product-bundle.store', $parent->id), [
                'kind' => 'fixed',
                'members' => [['product_id' => $parent->id, 'quantity' => 1]],
            ])
            ->assertSessionHas('error');

        $this->assertNull($this->definitions()->forProduct($store->id, $parent->id),
            'a product was stored as a member of its own bundle. `remember()` cannot refuse this -- '
            . 'the parent passes every ownership predicate it applies -- so the handler must.');
    }


    /**
     * THE EXPLICITNESS GUARANTEE, AND IT IS THE ONE A HELPFUL CONTROLLER WOULD DESTROY.
     *
     * Asserted as the ABSENCE of a stored definition, not as a message: a controller that defaulted
     * the missing bound AND flashed a warning would pass a message assertion while having stored a
     * bundle whose limits the merchant never stated.
     */
    public function test_a_flexible_bundle_with_an_implicit_bound_is_refused_rather_than_defaulted(): void
    {
        [$merchant, $store] = $this->merchantWhoMayEdit();
        $parent = $this->productIn($store, 'Parent');
        $a = $this->productIn($store, 'Choice A');

        $this->actingAs($merchant)
            ->post(route('product-bundle.store', $parent->id), [
                'kind' => 'flexible',
                'select_min' => 1,
                // select_max omitted — the merchant did not say how many may be chosen
                'eligible' => [['product_id' => $a->id, 'min' => 0, 'max' => 1]],
            ]);

        $this->assertNull($this->definitions()->forProduct($store->id, $parent->id),
            'a flexible bundle with no stated maximum was stored. `ProductBundle::fromArray()` '
            . 'returns null for exactly this input because the ruling\'s word is EXPLICIT -- so a '
            . 'controller that fills the bound in before calling it defeats the guarantee while '
            . 'every other test here still passes.');
    }

    /** A member in another merchant's catalogue is refused, and nothing is stored. */
    public function test_an_eligible_product_from_another_store_is_refused(): void
    {
        [$merchant, $store] = $this->merchantWhoMayEdit();
        [, $other] = $this->makeTenant();

        $parent = $this->productIn($store, 'Parent');
        $theirs = $this->productIn($other, 'Not mine');

        $this->actingAs($merchant)
            ->post(route('product-bundle.store', $parent->id), [
                'kind' => 'fixed',
                'members' => [['product_id' => $theirs->id, 'quantity' => 1]],
            ]);

        $this->assertNull($this->definitions()->forProduct($store->id, $parent->id),
            'a bundle naming another merchant\'s product was stored. `Product` is outside '
            . '`config/tenancy.php`\'s `scoped_models`, so no global scope refuses this and the '
            . 'service\'s explicit predicate is the only thing that does.');
    }

    /** As is a pricing rule belonging to another merchant. */
    public function test_a_pricing_rule_from_another_store_is_refused(): void
    {
        [$merchant, $store] = $this->merchantWhoMayEdit();
        [, $other] = $this->makeTenant();

        $parent = $this->productIn($store, 'Parent');
        $mine = $this->productIn($store, 'Mine');
        $theirRule = $this->makeRuleFor($other);

        $this->actingAs($merchant)
            ->post(route('product-bundle.store', $parent->id), [
                'kind' => 'fixed',
                'members' => [['product_id' => $mine->id, 'quantity' => 1]],
                'pricing_rule_id' => $theirRule,
            ]);

        $this->assertNull($this->definitions()->forProduct($store->id, $parent->id),
            'a bundle priced by another merchant\'s rule was stored');
    }

    /**
     * REMOVING A BUNDLE FROM A PRODUCT THAT HAS NONE IS NOT AN ERROR — AND IT WAS A 500.
     *
     * Found by the independent authorization review of this slice, which read it rather than ran
     * it, and it is a defect **none of the other cases could observe**: every one of them calls
     * `remember()` first, which creates the store's `settings` row WITH a `created_by`. Driven
     * against a store that has never saved a bundle, `forget()` wrote the document unconditionally
     * and passed `null` for the owner — and `settings.created_by` is `$table->string()` with **no
     * `nullable()` and no default** (`2023_12_11_100148_create_settings_table.php`), so the
     * attribute was never set on the new model and the INSERT omitted the column: *"NOT NULL
     * constraint failed"* on SQLite, 1364 on MySQL in strict mode.
     *
     * Not a tenancy or permission hole — a merchant 500ing their own request — and not reachable
     * from the screen, because the Remove form renders only inside the `@if ($bundle === null) …
     * @else` arm. Reachable by hand, and by any second client.
     *
     * TWO ASSERTIONS, because the fix could be wrong in two directions: the request must succeed,
     * AND no `settings` row may be created — a `forget()` that wrote `{}` for every store that only
     * ever deletes would pass the first assertion alone.
     */
    public function test_removing_a_bundle_from_a_product_that_has_none_is_not_an_error(): void
    {
        [$merchant, $store] = $this->merchantWhoMayEdit();
        $parent = $this->productIn($store, 'Parent');

        $this->assertSame(0, (int) DB::table('settings')
            ->where('store_id', $store->id)
            ->where('name', ProductBundleDefinitions::SETTING_NAME)
            ->count(), 'premise: this store has never saved a bundle');

        $response = $this->actingAs($merchant)
            ->delete(route('product-bundle.destroy', $parent->id));

        $response->assertRedirect();
        $response->assertSessionMissing('errors');

        $this->assertSame(0, (int) DB::table('settings')
            ->where('store_id', $store->id)
            ->where('name', ProductBundleDefinitions::SETTING_NAME)
            ->count(),
            'removing a bundle that does not exist created an empty definitions row. Nothing was '
            . 'removed, so nothing should have been written -- and the write is what hit the NOT '
            . 'NULL column.');
    }

    /**
     * AND THE REMOVE DOOR NEEDS `Edit Products` TOO, which nothing asserted.
     *
     * The same review found that the mutation roster drove the permission string on `store()` only,
     * so changing `destroy()`'s to `Manage Products` left all fifteen cases green: a WRITE reachable
     * with the READ permission, with no instrument. `destroy()` is intrinsically safe against a
     * weakened store predicate — `forget()` can only unset a key in the caller's own document — so
     * the permission is the whole of what this door has to get right.
     */
    public function test_a_merchant_without_the_write_permission_cannot_remove_one(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Products');

        $parent = $this->productIn($store, 'Parent');
        $a = $this->productIn($store, 'Choice A');

        $this->definitions()->remember($store->id, $parent->id, [
            'kind' => 'fixed',
            'members' => [['product_id' => $a->id, 'quantity' => 1]],
        ], $merchant->id);

        $this->actingAs($merchant->fresh())
            ->delete(route('product-bundle.destroy', $parent->id));

        $this->assertNotNull($this->definitions()->forProduct($store->id, $parent->id),
            'a merchant holding only the READ permission removed a bundle');
    }

    /**
     * THE PRICING-RULE CHOOSER LISTS THIS STORE'S RULES AND NOT ANOTHER'S — and until the same
     * review said so, **nothing rendered this partial at all**.
     *
     * `rulesFor()`'s `store_id` predicate is a read defended ONCE: `product_pricing_rules` is read
     * through an anonymous model with no global scope and no tenancy trait, so the explicit `where`
     * is the whole control. Drop it — the obvious way to write "list the rules" — and every
     * merchant's composer lists every tenant's rule ids, methods and statuses. The write stays safe
     * either way, because `pricingRuleFor()` carries its own predicate and `remember()` refuses an
     * unresolvable rule, which is exactly the two-guards-one-instrument asymmetry this file already
     * records for the parent product.
     *
     * AND IT MAKES THE PARTIAL REACHABLE. `rulesFor()` answers `[]` unless
     * `product_pricing_rules` exists, and the table was created only by the POST case that needed
     * it — so `@if ($rules !== [])` was false in both rendering cases and
     * `product_bundle/pricing_rule.blade.php` was dead in the suite, including its own rule that no
     * figure out of `field_json` may ever be printed.
     */
    public function test_the_pricing_rule_chooser_lists_only_this_stores_rules(): void
    {
        [$merchant, $store] = $this->merchantWhoMayEdit();
        [, $other] = $this->makeTenant();

        $parent = $this->productIn($store, 'Parent');
        $this->productIn($store, 'Choice A');

        $mine = $this->makeRuleFor($store);
        $theirs = $this->makeRuleFor($other);

        $this->assertNotSame($mine, $theirs, 'premise: two distinct rules');

        $markup = (string) $this->actingAs($merchant)
            ->get(route('product-bundle.index', $parent->id))
            ->assertOk()
            ->getContent();

        /*
         * KEYED ON THE OPTION'S TEXT AND NOT ON `value="<id>"`, AND THE FIRST DRAFT FAILED FOR
         * EXACTLY THAT REASON. A bare `value="2"` occurs all over this page -- every member
         * checkbox carries its product id that way -- so the "not contains" half reported the
         * other store's rule as leaked when what it had found was a product id. The rendered label
         * `Rule #<id> —` is unique to the chooser, and the trailing separator keeps `#2` from
         * matching `#21`.
         */
        $this->assertStringContainsString('Rule #' . $mine . ' —', $markup,
            'this store\'s own pricing rule is not offered, so the chooser renders nothing and '
            . 'this case would pass vacuously for the wrong reason');

        $this->assertStringNotContainsString('Rule #' . $theirs . ' —', $markup,
            'another merchant\'s pricing rule is listed in this merchant\'s chooser. '
            . '`product_pricing_rules` is read through an anonymous model with no global scope, so '
            . '`rulesFor()`\'s explicit `store_id` predicate is the only thing that refuses it.');

        $this->assertStringNotContainsString('percentage_discount', $markup,
            'the chooser printed a figure out of `field_json`. The ruling is "Do not create a '
            . 'second pricing engine": this screen names WHICH rule applies and never what it '
            . 'comes to.');
    }

    /**
     * ANOTHER STORE'S PRODUCT CANNOT EVEN BE OPENED, AND THIS CASE EXISTS BECAUSE A MUTATION RUN
     * SAID THE WRITE CASE BELOW COULD NOT SEE THE DEFECT.
     *
     * Measured by `tests/Support/bin/mutate-j62-bundle-composer.py`: replacing the handler's
     * explicit `products.store_id` predicate with a bare `Product::find()` — the S19 stock drain's
     * exact shape, and the obvious way to write the line — left
     * `test_another_stores_product_cannot_be_given_a_bundle` GREEN, because
     * `ProductBundleDefinitions::remember()` re-checks the PARENT's ownership too and refuses with
     * `FOREIGN_PRODUCT`. The write is defended twice, so the write test cannot tell which guard did
     * it.
     *
     * **THE READ IS DEFENDED ONCE.** There is no service call on this path to re-ask the question:
     * a bare `find()` here renders the composer for another merchant's product, printing its NAME
     * and whether it has a bundle. So this is the assertion that keys on the predicate itself, and
     * the status code is the instrument — without it the screen answers 200 instead of refusing.
     */
    public function test_another_stores_product_cannot_even_be_opened(): void
    {
        [$merchant, $store] = $this->merchantWhoMayEdit();
        [, $other] = $this->makeTenant();

        $this->productIn($store, 'Mine');
        $theirParent = $this->productIn($other, 'Their parent');

        $response = $this->actingAs($merchant)
            ->get(route('product-bundle.index', $theirParent->id));

        $response->assertRedirect();
        $response->assertSessionHas('error');
        $response->assertDontSee($theirParent->name, false);
    }

    /** The parent product itself must be this store's. */
    public function test_another_stores_product_cannot_be_given_a_bundle(): void
    {
        [$merchant, $store] = $this->merchantWhoMayEdit();
        [, $other] = $this->makeTenant();

        $theirParent = $this->productIn($other, 'Their parent');
        $mine = $this->productIn($store, 'Mine');

        $this->actingAs($merchant)
            ->post(route('product-bundle.store', $theirParent->id), [
                'kind' => 'fixed',
                'members' => [['product_id' => $mine->id, 'quantity' => 1]],
            ]);

        $this->assertNull($this->definitions()->forProduct($other->id, $theirParent->id),
            'a merchant composed a bundle on ANOTHER store\'s product. The id is a route parameter '
            . 'and the handler must resolve it with an explicit `products.store_id` predicate -- '
            . 'route-model binding would hand over any tenant\'s product.');

        $this->assertNull($this->definitions()->forProduct($store->id, $theirParent->id),
            'and it was not written under the acting merchant\'s store either, which would be the '
            . 'same defect wearing a different key');
    }

    /**
     * THE WRITE NEEDS `Edit Products` AND THE READ NEEDS `Manage Products` — existing seeded names.
     *
     * `.claude/skills/store-syria-laravel-tenancy`: Laratrust runs with
     * `permissions_as_gates => false`, so `@can()` and `$user->can()` are ALWAYS false here and the
     * check must be `isAbleTo()`. A gate written the framework-default way would refuse this
     * merchant too, and the positive control above is what distinguishes the two.
     */
    public function test_a_merchant_without_the_write_permission_cannot_compose_one(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Products');

        $parent = $this->productIn($store, 'Parent');
        $a = $this->productIn($store, 'Choice A');

        $this->actingAs($merchant->fresh())
            ->post(route('product-bundle.store', $parent->id), [
                'kind' => 'fixed',
                'members' => [['product_id' => $a->id, 'quantity' => 1]],
            ]);

        $this->assertNull($this->definitions()->forProduct($store->id, $parent->id),
            'a merchant holding only the READ permission composed a bundle');
    }

    public function test_a_merchant_without_the_read_permission_cannot_open_the_screen(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $parent = $this->productIn($store, 'Parent');

        $response = $this->actingAs($merchant->fresh())
            ->get(route('product-bundle.index', $parent->id));

        $response->assertRedirect();
        $response->assertSessionHas('error');
    }

    /**
     * THE PLATFORM OPERATOR WHO HAS CHOSEN NO STORE IS REFUSED, NOT GIVEN STORE 1.
     *
     * `getCurrentStore()` returns a HARD-CODED `1` for `users.type == 'super admin'`, and store 1 is
     * a real merchant's shop — so an operator limb here would be a door into one tenant's catalogue
     * rather than a bypass of a permission. `ProductComplementController` records the same refusal
     * and the reason a WRITE door refuses rather than narrowing: `OperatorStoreSelection::NO_STORE`
     * is right for a report, which reads zero rows, but here it would write a definition keyed on a
     * store that does not exist.
     */
    public function test_an_operator_who_has_chosen_no_store_is_refused(): void
    {
        [$merchant, $store] = $this->merchantWhoMayEdit();
        $parent = $this->productIn($store, 'Parent');
        $a = $this->productIn($store, 'Choice A');

        $operator = \App\Models\User::forceCreate([
            'name' => 'Operator',
            'email' => 'op-' . uniqid() . '@example.test',
            'password' => bcrypt('x'),
            'type' => 'super admin',
            'created_by' => 1,
            'email_verified_at' => now(),
        ]);

        $this->grantPermission($operator, 'Manage Products');
        $this->grantPermission($operator, 'Edit Products');

        $this->actingAs($operator->fresh())
            ->post(route('product-bundle.store', $parent->id), [
                'kind' => 'fixed',
                'members' => [['product_id' => $a->id, 'quantity' => 1]],
            ]);

        $this->assertNull($this->definitions()->forProduct($store->id, $parent->id),
            'an operator with no chosen store composed a bundle, which `getCurrentStore()`\'s '
            . 'hard-coded 1 would have written into store 1 -- a real merchant\'s catalogue');

        $this->assertNull($this->definitions()->forProduct(1, $parent->id),
            'and nothing was written under store 1 either, which is the shape the refusal exists '
            . 'to prevent');
    }

    // ══════════════════════════════════════════════════════════════════ BOTH LANGUAGES

    /**
     * THE SCREEN RENDERS IN ARABIC WITH NO ENGLISH LABEL LEFT ON IT.
     *
     * `CLAUDE.md`: any UI change is checked in BOTH directions. `__()` falls back to the KEY, so a
     * missing Arabic entry does not fail — it renders the English key, which in English reads
     * correctly **by accident**, because the key is English. Only an Arabic reader would ever find
     * it, and this slice added 52 keys.
     *
     * TWO ASSERTIONS PER LABEL AND THE FIRST IS THE ONE THAT MATTERS: that the Arabic differs from
     * the key at all. Without it, a label with no entry would satisfy "the page contains `__($k)`"
     * trivially, since `__($k)` IS `$k`. That is the shape `ActionPartialContractTest` records nine
     * keys shipping in.
     *
     * The labels chosen are the ones a merchant must read to use the screen rather than a sample:
     * both kinds, both selection bounds, and the two column headings that say what a number means.
     */
    public function test_the_composer_renders_in_arabic_with_no_untranslated_label(): void
    {
        [$merchant, $store] = $this->merchantWhoMayEdit();
        $parent = $this->productIn($store, 'Parent');
        $this->productIn($store, 'Choice A');

        /*
         * THE SESSION KEY AND NOT ONLY `setLocale()`, AND THE FIRST DRAFT FAILED FOR THAT REASON.
         * `SetLocate` runs on the whole `web` group and re-reads the language on every request --
         * `Session('LANGUAGE')`, then the cookie, then `users.language`, then the super admin's own
         * row -- so an `App::setLocale()` in the test body is overwritten by the middleware before
         * the view renders, and restored to `en` for the assertions that follow. Set the session
         * key for the REQUEST, and set the locale again for the ASSERTIONS, which read `__()` in
         * this process after the request has finished.
         */
        $markup = (string) $this->actingAs($merchant)
            ->withSession(['LANGUAGE' => 'ar'])
            ->get(route('product-bundle.index', $parent->id))
            ->assertOk()
            ->getContent();

        $this->app->setLocale('ar');

        foreach ([
            'Fixed bundle',
            'Flexible bundle',
            'Fewest that may be chosen',
            'Most that may be chosen',
            'In the bundle',
            'Eligible',
            'How many',
            'No bundle yet',
        ] as $english) {
            $this->assertNotSame($english, __($english),
                "`{$english}` has no Arabic entry, so the Arabic composer shows an English label. "
                . '`__()` falls back to the key, which is why this is an assertion and not a '
                . 'rendering failure.');

            $this->assertStringContainsString(__($english), $markup,
                "the Arabic label for `{$english}` is not on the rendered screen");
        }

        /*
         * NO `dir="rtl"` ASSERTION HERE, AND THE REASON IS WORTH STATING RATHER THAN OMITTING.
         * The first draft asserted it and failed against a correct screen: `layouts/app.blade.php`
         * takes the document direction from the `SITE_RTL` SETTING, not from the locale --
         * `dir="{{ isset($setting['SITE_RTL']) && $setting['SITE_RTL'] == 'on' ? 'rtl' : 'ltr' }}"`
         * -- so an Arabic page with the setting off is `ltr` by design and that is the layout's
         * behaviour, not this screen's. What IS this screen's is below: no physical direction in
         * its own markup, which is the thing that actually breaks when the document flips.
         */
    }

    /**
     * AND THE SCREEN'S OWN MARKUP CARRIES NO PHYSICAL DIRECTION AND NO UNTRANSLATABLE STRING.
     *
     * The document direction is the layout's (`SITE_RTL`), but a `text-left` or `ml-2` written
     * HERE does not flip with it, which is how a screen passes an Arabic label check and still
     * reads wrongly. Measured over the comment-stripped source, because `CLAUDE.md` records a
     * census being satisfied — or broken — by prose about the thing it measures eight times, and a
     * Blade comment explaining why `text-left` is wrong would be one.
     *
     * The bare-literal half is keyed on the Blade echo rather than on a list of words: a
     * `{{ 'Save' }}` would be invisible to the Arabic case above, which can only check labels it
     * names.
     */
    public function test_the_composer_markup_carries_no_physical_direction_and_no_bare_literal(): void
    {
        foreach ([
            'resources/views/product_bundle/index.blade.php',
            'resources/views/product_bundle/pricing_rule.blade.php',
        ] as $relative) {
            $source = (string) preg_replace(
                '/\{\{--.*?--\}\}/s',
                '',
                (string) file_get_contents(base_path($relative))
            );

            foreach (['text-left', 'text-right', 'ml-', 'mr-', 'pl-', 'pr-', 'float-left', 'float-right'] as $physical) {
                $this->assertStringNotContainsString($physical, $source,
                    $relative . ' uses the physical direction `' . $physical . '`, which does not '
                    . 'flip for Arabic. Use the logical pair (`text-start`/`text-end`, `ms-`/`me-`, '
                    . '`ps-`/`pe-`).');
            }

            $this->assertDoesNotMatchRegularExpression(
                '/\{\{\s*[\'"][A-Za-z][^\'"]*[\'"]\s*\}\}/',
                $source,
                $relative . ' echoes a bare quoted string without `__()`, so it cannot be '
                . 'translated and the Arabic case above could never see it');
        }
    }

    // ═══════════════════════════════════════════════════════════════════════════ THE WAY IN

    /**
     * THE ENTRY POINT, AND IT IS THE ASSERTION THIS WHOLE SLICE EXISTS BECAUSE NOTHING MADE.
     *
     * A delivered feature a merchant cannot reach is the `PRD-002` defect closed on 2026-12-05, and
     * `DeliveredScreenReachabilityTest` is the instrument that found it — but it can only see a
     * feature whose ROUTES name only each other. `J62` shipped a service layer with no routes, so
     * that census had nothing to look at and this screen must carry its own guard.
     *
     * Asserted over the rendered product-row markup rather than over the Blade source, so a link
     * behind a condition that is false for a real merchant is not counted as an entry point.
     */
    public function test_the_screen_is_reachable_from_the_product_row(): void
    {
        [$merchant, $store] = $this->merchantWhoMayEdit();
        $parent = $this->productIn($store, 'Parent');

        $markup = view('product.action', ['product' => $parent])->render();

        $this->assertStringContainsString(
            route('product-bundle.index', $parent->id),
            $markup,
            'the composer has no entry point from the product row, so a merchant can reach it only '
            . 'by typing its uri -- the `PRD-002` shape, and invisible to every census in this '
            . 'repository because a service layer with no routes is not something '
            . '`DeliveredScreenReachabilityTest` can ask about.'
        );
    }
}
