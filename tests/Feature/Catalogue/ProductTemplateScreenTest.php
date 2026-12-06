<?php

namespace Tests\Feature\Catalogue;

use App\Models\Category;
use App\Models\ProductBrand;
use App\Models\Setting;
use App\Models\Tax;
use App\Models\User;
use App\Services\Catalogue\ProductTemplates;
use App\Support\Catalogue\BusinessTypeRegistry;
use App\Support\Catalogue\ProductTemplate;
use App\Support\Help\ContextualHelp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * PRD-002 (`GAP-183`) — THE COMPLETE MERCHANT JOURNEY FOR A REUSABLE PRODUCT TEMPLATE: A SCREEN, A
 * WAY IN, A WRITE, AN APPLICATION AND A REMOVAL.
 * =================================================================================================
 *
 * The traceability row's gap on this requirement was never "the architecture is missing" — the
 * owner's `J61` authorised it and `App\Support\Catalogue\BusinessTypeRegistry` delivered the whole
 * allowlist, with the row itself recording that the class had **no caller in `app/` at all**. The
 * gap was a merchant.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT EACH ASSERTION IS GUARDING, BECAUSE A SCREEN TEST CAN PASS FOR AT LEAST FOUR REASONS
 * -------------------------------------------------------------------------------------------------
 *
 *   * **404.** Every render case asserts `assertNotSame(404, …)` before anything else: a "the row
 *     did not change" assertion is satisfied by a route that does not exist.
 *   * **500.** A handler that 500s leaves every absence assertion true. The render cases require a
 *     literal 200 and the write cases read the table.
 *   * **THE PREMISE.** `ProductController::create()` refuses with no resolvable store and
 *     `store()` 500s with no plan, so the fixture builds both and asserts them.
 *   * **THE SCOPE.** `Product`, `Category` and `Setting` are all OUTSIDE
 *     `config/tenancy.php`'s `scoped_models`, so no global scope filters any of them and every
 *     "it is gone" / "it is theirs" assertion here reads the raw table through `DB::table()`
 *     rather than a model — which is the arrangement CLAUDE.md records a cart test getting wrong,
 *     reporting a row deleted while the table still held it.
 *
 * AND THE REFUSALS ARE KEYED ON THE REASON AND NOT ON THE STATUS. Every door here answers 302:
 * the permission gate, the unchosen-operator limb, "no store is selected", and each of the four
 * save refusals. A 302 from a gate and a 302 from a missing row are the same status and opposite
 * facts, so each case asserts the flashed sentence that only its own branch produces.
 */
class ProductTemplateScreenTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** Not a plausible trade: a fixture name in a committed test is a taxonomy proposal. */
    private const FIXTURE_TYPES = [
        'example_trade' => [
            'templates' => ['example_template' => ['fields' => ['example_field_one']]],
        ],
    ];

    protected function tearDown(): void
    {
        BusinessTypeRegistry::forget();

        parent::tearDown();
    }

    /**
     * A merchant who can reach the template screen AND the product form, with a store that is
     * neither store 1 nor their own user id.
     *
     * @return array{merchant:User,store:\App\Models\Store,category:Category,tax:Tax,brand:ProductBrand}
     */
    private function merchant(): array
    {
        $decoy = $this->makeMerchant();
        $this->makeStore($decoy);

        [$merchant, $store] = $this->makeTenant();

        foreach (['Manage Products', 'Edit Products', 'Create Product'] as $permission) {
            $this->grantPermission(User::find($merchant->id), $permission);
        }

        $merchant = User::find($merchant->id);
        $merchant->plan_id = DB::table('plans')->insertGetId([
            'name' => 'prd002-plan-' . uniqid(),
            'price' => 0,
            'themes' => '[]',
            'max_products' => 1000,
            'storage_limit' => '100',
            'shipping_method' => 'off',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $merchant->current_store = $store->id;
        $merchant->save();

        Cache::forget('admin_details');

        return [
            'merchant' => User::find($merchant->id),
            'store' => $store,
            'category' => $this->category($store->id, 'Shoes'),
            'tax' => $this->tax($store->id, 'VAT'),
            'brand' => $this->brand($store->id, 'Acme'),
        ];
    }

    private function category(int $storeId, string $name): Category
    {
        return Category::withoutGlobalScopes()->create([
            'name' => $name . '-' . uniqid(),
            'slug' => 'c-' . uniqid(),
            'store_id' => $storeId,
            'created_by' => 1,
        ]);
    }

    private function tax(int $storeId, string $name): Tax
    {
        return Tax::withoutGlobalScopes()->create([
            'name' => $name . '-' . uniqid(),
            'rate' => 5,
            'store_id' => $storeId,
            'created_by' => 1,
        ]);
    }

    private function brand(int $storeId, string $name): ProductBrand
    {
        return ProductBrand::withoutGlobalScopes()->create([
            'name' => $name . '-' . uniqid(),
            'slug' => 'b-' . uniqid(),
            'status' => 1,
            'store_id' => $storeId,
            'created_by' => 1,
        ]);
    }

    /** The per-store document, read from the raw table. Never through a model — see the class note. */
    private function storedDocument(int $storeId): array
    {
        $raw = DB::table('settings')
            ->where('store_id', $storeId)
            ->where('name', ProductTemplates::SETTING_NAME)
            ->value('value');

        return is_string($raw) ? (json_decode($raw, true) ?: []) : [];
    }

    private function body($response): string
    {
        return (string) preg_replace('/\s+/', ' ', $response->getContent());
    }

    // ───────────────────────────────────────────────────────────────── THE SCREEN AND THE WAY IN

    public function test_the_screen_renders_for_a_merchant_who_can_read_the_catalogue(): void
    {
        $f = $this->merchant();

        $response = $this->actingAs($f['merchant'])->get(route('product-template.index'));

        $this->assertNotSame(404, $response->getStatusCode(),
            'the route does not exist, so every other case here measures a 404');
        $this->assertNotSame(500, $response->getStatusCode(), 'the screen 500s');
        $this->assertSame(200, $response->getStatusCode(),
            'the screen did not render for a merchant holding Manage Products, so this run '
            . 'measures a redirect and not a page');

        $body = $this->body($response);

        $this->assertStringContainsString('Your templates', $body);
        $this->assertStringContainsString('No templates yet', $body,
            'the empty state is missing, so a merchant with no templates reads a blank card');
        $this->assertStringContainsString('Save a template', $body,
            'the editor is missing, so the screen is a list with no way to add to it');
    }

    public function test_the_product_list_links_to_the_template_screen(): void
    {
        $f = $this->merchant();

        $body = $this->body($this->actingAs($f['merchant'])->get(route('product.index')));

        $this->assertStringContainsString(
            route('product-template.index'),
            $body,
            'the product list no longer links to the template screen, so the feature is reachable '
            . 'only by typing a URL — the delivered-engine-with-no-door shape that J62\'s bundle '
            . 'layer and BusinessTypeRegistry were both in, and that no census here can ask about'
        );
    }

    public function test_the_screen_has_a_contextual_help_surface(): void
    {
        $this->assertSame(
            'products',
            ContextualHelp::surfaceForRoute('product-template.index'),
            'the template screen resolves no help surface, so ContextualHelpPanelCoverageTest '
            . 'counts it as an unanswered merchant screen'
        );
    }

    public function test_a_merchant_without_the_read_permission_is_refused_by_the_gate(): void
    {
        $f = $this->merchant();

        $stranger = $this->makeMerchant();
        $this->makeStore($stranger);
        $stranger = User::find($stranger->id);
        $stranger->current_store = $f['store']->id;
        $stranger->save();

        $response = $this->actingAs($stranger)->get(route('product-template.index'));

        $this->assertNotSame(200, $response->getStatusCode(),
            'a principal holding no product permission rendered the screen');

        $this->assertSame(
            'Permission denied.',
            session('error'),
            'the refusal did not come from the permission gate. A 302 is also what "no store is '
            . 'selected" and the whole web middleware stack answer, so the status alone cannot '
            . 'tell this case from its opposite'
        );
    }

    // ────────────────────────────────────────────────────────────────────────────── SAVING ONE

    public function test_a_merchant_saves_a_template_and_it_is_in_their_own_document(): void
    {
        $f = $this->merchant();

        $response = $this->actingAs($f['merchant'])->post(route('product-template.store'), [
            'label' => 'Everyday shoes',
            'category_id' => (string) $f['category']->id,
            'brand_id' => (string) $f['brand']->id,
            'tax_ids' => [(string) $f['tax']->id],
            'tax_status' => 'taxable',
            'status' => '0',
        ]);

        $this->assertNotSame(404, $response->getStatusCode());
        $this->assertSame('Product template saved.', session('success'),
            'the save was refused: ' . (string) session('error'));

        $document = $this->storedDocument($f['store']->id);

        $this->assertCount(1, $document, 'nothing reached the store\'s own settings document');

        $template = ProductTemplate::fromArray(reset($document));

        $this->assertNotNull($template, 'what was stored does not parse back');
        $this->assertSame('Everyday shoes', $template->label());
        $this->assertSame($f['category']->id, $template->value('category_id'));
        $this->assertSame([$f['tax']->id], $template->value('tax_ids'));
        $this->assertSame('taxable', $template->value('tax_status'));

        $this->assertTrue($template->has('status'), 'the stated draft decision was dropped');
        $this->assertFalse($template->value('status'));

        $this->assertFalse($template->has('shipping_id'),
            'a default the merchant never chose was filled in, which is exactly what a helpful '
            . 'controller does and what every other assertion here would have missed');
    }

    public function test_a_template_with_no_name_is_refused_with_a_sentence_about_the_name(): void
    {
        $f = $this->merchant();

        $this->actingAs($f['merchant'])->post(route('product-template.store'), ['label' => '']);

        $this->assertSame(
            'Give the template a name, and choose only defaults from your own catalogue.',
            session('error')
        );
        $this->assertSame([], $this->storedDocument($f['store']->id));
    }

    public function test_the_first_save_for_a_store_does_not_violate_the_owner_column(): void
    {
        $f = $this->merchant();

        $this->actingAs($f['merchant'])->post(route('product-template.store'), ['label' => 'First']);

        $this->assertSame('Product template saved.', session('success'),
            'the FIRST write for a store with no settings row failed. settings.created_by is a '
            . 'string column with no nullable() and no default, and SettingOwnership::keep() '
            . 'returns early for a new row whose writer did not stamp itself — the measured shape '
            . 'of the 500 found in ProductBundleDefinitions::forget()');

        $this->assertSame(
            (string) $f['merchant']->id,
            (string) DB::table('settings')->where('store_id', $f['store']->id)
                ->where('name', ProductTemplates::SETTING_NAME)->value('created_by')
        );
    }

    // ──────────────────────────────────────────────────────────────────────── TENANT ISOLATION

    public function test_another_stores_category_cannot_be_put_on_a_template(): void
    {
        $f = $this->merchant();

        $other = $this->makeMerchant();
        $otherStore = $this->makeStore($other);
        $foreign = $this->category($otherStore->id, 'Theirs');

        $this->assertNotSame($f['store']->id, $otherStore->id, 'premise: one store, two names');

        $this->actingAs($f['merchant'])->post(route('product-template.store'), [
            'label' => 'Borrowed',
            'category_id' => (string) $foreign->id,
        ]);

        $this->assertSame(
            'One of those defaults is not in your store.',
            session('error'),
            'a foreign category was accepted, or it was reported as MISSING rather than as '
            . 'another store\'s — two different facts, and the second sends a merchant looking '
            . 'for a row they can see on their own categories screen'
        );

        $this->assertSame([], $this->storedDocument($f['store']->id));
    }

    public function test_a_default_that_no_longer_exists_is_refused_as_gone_and_not_as_foreign(): void
    {
        $f = $this->merchant();

        $this->actingAs($f['merchant'])->post(route('product-template.store'), [
            'label' => 'Dangling',
            'category_id' => '99999999',
        ]);

        $this->assertSame('One of those defaults no longer exists.', session('error'));
    }

    public function test_one_stores_templates_are_invisible_and_unremovable_to_another(): void
    {
        $f = $this->merchant();

        $this->actingAs($f['merchant'])->post(route('product-template.store'), ['label' => 'Mine only']);
        $key = array_key_first($this->storedDocument($f['store']->id));

        $this->assertNotNull($key, 'premise: nothing was stored, so this case is about nothing');

        $other = $this->makeMerchant();
        $otherStore = $this->makeStore($other);
        foreach (['Manage Products', 'Edit Products'] as $permission) {
            $this->grantPermission(User::find($other->id), $permission);
        }
        $other = User::find($other->id);
        $other->current_store = $otherStore->id;
        $other->save();

        $body = $this->body($this->actingAs($other)->get(route('product-template.index')));

        $this->assertStringNotContainsString('Mine only', $body,
            'another merchant\'s template name is rendered on this store\'s screen');

        $this->actingAs($other)->delete(route('product-template.destroy', ['key' => $key]));

        $this->assertArrayHasKey(
            $key,
            $this->storedDocument($f['store']->id),
            'a merchant of another store removed this store\'s template. The document is keyed per '
            . 'store, and the key is NOT a row id, so this is the shape that would have had to be '
            . 'opened deliberately — it is asserted because nothing else here would say so'
        );
    }

    // ───────────────────────────────────────────────────────────────────── APPLYING A TEMPLATE

    public function test_the_create_form_opens_filled_in_from_the_template(): void
    {
        $f = $this->merchant();

        $this->actingAs($f['merchant'])->post(route('product-template.store'), [
            'label' => 'Everyday shoes',
            'category_id' => (string) $f['category']->id,
            'tax_ids' => [(string) $f['tax']->id],
        ]);

        $key = array_key_first($this->storedDocument($f['store']->id));
        $this->assertNotNull($key, 'premise: no template was saved');

        $response = $this->actingAs($f['merchant'])->get(route('product.create', ['template' => $key]));

        $this->assertNotSame(404, $response->getStatusCode());
        $this->assertSame(200, $response->getStatusCode(),
            'the create form did not render, so a "it is prefilled" assertion measures a redirect');

        $body = $this->body($response);

        $this->assertStringContainsString('Everyday shoes', $body,
            'the form does not say which template filled it in, so a merchant cannot tell a '
            . 'template from a bug');

        $this->assertMatchesRegularExpression(
            '/<option value="' . $f['category']->id . '"\s*selected[^>]*>/',
            $body,
            'the template\'s category is not selected on the form, so applying a template does '
            . 'nothing a merchant can see'
        );

        $this->assertMatchesRegularExpression(
            '/<option value=' . $f['tax']->id . '\s*selected/',
            $body,
            'the template\'s tax is not selected'
        );
    }

    public function test_an_unfilled_create_form_is_unchanged_and_says_nothing_about_a_template(): void
    {
        $f = $this->merchant();

        $body = $this->body($this->actingAs($f['merchant'])->get(route('product.create')));

        $this->assertStringNotContainsString('Filled in from your template', $body,
            'the ordinary create form now claims a template filled it in');

        $this->assertDoesNotMatchRegularExpression(
            '/<option value="' . $f['category']->id . '"\s*selected/',
            $body,
            'a field is pre-selected with no template, so the form\'s own defaults have moved'
        );
    }

    public function test_another_stores_template_key_prefills_nothing(): void
    {
        $f = $this->merchant();

        $other = $this->makeMerchant();
        $otherStore = $this->makeStore($other);
        foreach (['Manage Products', 'Edit Products'] as $permission) {
            $this->grantPermission(User::find($other->id), $permission);
        }
        $other = User::find($other->id);
        $other->current_store = $otherStore->id;
        $other->save();

        $foreignCategory = $this->category($otherStore->id, 'Theirs');

        $this->actingAs($other)->post(route('product-template.store'), [
            'label' => 'Their template',
            'category_id' => (string) $foreignCategory->id,
        ]);

        $key = array_key_first($this->storedDocument($otherStore->id));
        $this->assertNotNull($key, 'premise: the other store saved no template');

        $body = $this->body($this->actingAs($f['merchant'])->get(route('product.create', ['template' => $key])));

        $this->assertStringNotContainsString('Their template', $body,
            'another store\'s template name reached this merchant\'s product form. The template '
            . 'store is keyed per store and is not a shared namespace, which is what makes a '
            . 'caller-supplied key safe here — and it is asserted rather than argued');

        $this->assertStringNotContainsString('Filled in from your template', $body);
    }

    // ─────────────────────────────────────────────────────────────────────────────── REMOVING

    public function test_a_merchant_removes_their_own_template(): void
    {
        $f = $this->merchant();

        $this->actingAs($f['merchant'])->post(route('product-template.store'), ['label' => 'Going']);
        $key = array_key_first($this->storedDocument($f['store']->id));

        $this->actingAs($f['merchant'])->delete(route('product-template.destroy', ['key' => $key]));

        $this->assertSame('Product template removed.', session('success'));
        $this->assertSame([], $this->storedDocument($f['store']->id));
    }

    public function test_removing_a_template_that_is_not_there_is_not_an_error(): void
    {
        $f = $this->merchant();

        $response = $this->actingAs($f['merchant'])
            ->delete(route('product-template.destroy', ['key' => 'never_existed']));

        $this->assertNotSame(500, $response->getStatusCode(),
            'the first DELETE for a store with no settings row is a 500. That is the defect found '
            . 'in ProductBundleDefinitions::forget() by review and confirmed by execution: an '
            . 'unconditional write with a null owner against a NOT NULL column');

        $this->assertSame('Product template removed.', session('success'));

        $this->assertNull(
            DB::table('settings')->where('store_id', $f['store']->id)
                ->where('name', ProductTemplates::SETTING_NAME)->value('value'),
            'a store that only ever deletes now carries an empty document row'
        );
    }

    public function test_removing_a_template_requires_the_write_permission(): void
    {
        $f = $this->merchant();

        $this->actingAs($f['merchant'])->post(route('product-template.store'), ['label' => 'Staying']);
        $key = array_key_first($this->storedDocument($f['store']->id));

        $reader = $this->makeMerchant();
        $this->makeStore($reader);
        $this->grantPermission(User::find($reader->id), 'Manage Products');
        $reader = User::find($reader->id);
        $reader->current_store = $f['store']->id;
        $reader->save();

        $this->actingAs($reader)->delete(route('product-template.destroy', ['key' => $key]));

        $this->assertSame('Permission denied.', session('error'),
            'a principal holding only the READ permission reached the remove door. The bundle '
            . 'composer\'s review found exactly this: the roster drove the permission string on '
            . 'the save handler only, so gating the remove door on the read permission left every '
            . 'case green');

        $this->assertArrayHasKey($key, $this->storedDocument($f['store']->id));
    }

    public function test_a_product_already_created_from_a_template_survives_its_removal(): void
    {
        $f = $this->merchant();

        /*
         * A RAW INSERT, because `created_by` and `track_stock` are not on `Product`'s fillable set
         * and both columns are NOT NULL -- an Eloquent `create()` silently drops them and the
         * INSERT fails. Measured here, not assumed. The assertion below reads the raw table too,
         * which is the arrangement CLAUDE.md requires anyway for a model whose global scope filters
         * nothing.
         */
        $productId = DB::table('products')->insertGetId([
            'name' => 'Spawned ' . uniqid(),
            'slug' => 'p-' . uniqid(),
            'category_id' => $f['category']->id,
            'price' => 10,
            'track_stock' => 0,
            'store_id' => $f['store']->id,
            'created_by' => $f['merchant']->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($f['merchant'])->post(route('product-template.store'), ['label' => 'Going']);
        $key = array_key_first($this->storedDocument($f['store']->id));

        $this->actingAs($f['merchant'])->delete(route('product-template.destroy', ['key' => $key]));

        $this->assertSame(
            $f['category']->id,
            (int) DB::table('products')->where('id', $productId)->value('category_id'),
            'removing a template changed a product created from it. A template is a starting '
            . 'point, not a link — which is what the removal confirmation tells the merchant'
        );
    }

    // ───────────────────────────────────────────────────────── THE OWNER'S HALF: BUSINESS TYPES

    /**
     * THE EMPTY-LIST BRANCH IS NOW STAGED, not shipped (2026-12-06).
     *
     * This case read the shipped config and asserted it was empty. The list was populated that day
     * under delegated authority — see `config/business_types.php`'s header — so the emptiness is
     * staged here. **The branch is NOT dead code**: a deployer who empties the config, and an owner
     * who replaces the list with their own, both land in it, and the sentence it shows a merchant is
     * the platform owner's withheld decision rather than a value the merchant can fix.
     * {@see test_a_shipped_type_is_offered_and_can_be_chosen} is the shipped posture.
     */
    public function test_with_no_configured_types_the_screen_says_so_and_every_value_is_refused(): void
    {
        $f = $this->merchant();

        config(['business_types.types' => []]);
        BusinessTypeRegistry::forget();

        $this->assertSame([], BusinessTypeRegistry::types(),
            'premise: the empty list did not reach the registry, so this case is not measuring the '
            . 'no-configured-types branch at all');

        $body = $this->body($this->actingAs($f['merchant'])->get(route('product-template.index')));

        $this->assertStringContainsString('No business types yet', $body);

        $this->actingAs($f['merchant'])->post(route('product-template.business-type'), [
            'business_type' => 'anything_at_all',
        ]);

        $this->assertSame(
            'No business types are configured on this platform yet.',
            session('error'),
            'the refusal does not distinguish the platform owner\'s withheld decision from a bad '
            . 'value. A merchant can act on the second and not on the first, so one message for '
            . 'both tells them to fix something they cannot'
        );

        $this->assertNull(
            DB::table('settings')->where('store_id', $f['store']->id)
                ->where('name', config('business_types.setting_name'))->value('value')
        );
    }

    /**
     * THE SHIPPED POSTURE: the real list reaches this screen and a merchant can choose from it.
     *
     * Added 2026-12-06 with the taxonomy. Without it, the only cases covering this door drove a
     * one-entry FIXTURE, so the screen could have worked perfectly against a fixture and shown a
     * merchant nothing at all.
     */
    public function test_a_shipped_type_is_offered_and_can_be_chosen(): void
    {
        $f = $this->merchant();

        $this->assertNotSame([], BusinessTypeRegistry::types(),
            'premise: this platform ships with NO business types, so the screen offers nothing');

        $body = $this->body($this->actingAs($f['merchant'])->get(route('product-template.index')));

        $this->assertStringNotContainsString('No business types yet', $body,
            'the screen reports no business types while the config carries sixteen');

        $this->assertStringContainsString('Groceries and foodstuffs', $body,
            'a shipped business type is not offered by its own name');

        $this->assertStringNotContainsString('business_type.', $body,
            'a dotted translation key reached the screen');

        $this->actingAs($f['merchant'])->post(route('product-template.business-type'), [
            'business_type' => 'groceries',
        ]);

        $this->assertSame('Business type saved.', session('success'),
            'a shipped business type was refused: ' . (string) session('error'));

        $this->assertSame(
            'groceries',
            DB::table('settings')->where('store_id', $f['store']->id)
                ->where('name', config('business_types.setting_name'))->value('value')
        );
    }

    public function test_with_types_configured_the_door_works_and_an_unknown_value_is_still_refused(): void
    {
        $f = $this->merchant();

        config(['business_types.types' => self::FIXTURE_TYPES]);
        BusinessTypeRegistry::forget();

        $this->assertSame(['example_trade'], BusinessTypeRegistry::types(),
            'premise: the fixture did not reach the registry, so the positive half of this case '
            . 'would hold against a mechanism that does nothing');

        $this->actingAs($f['merchant'])->post(route('product-template.business-type'), [
            'business_type' => 'example_trade',
        ]);

        $this->assertSame('Business type saved.', session('success'),
            'the write was refused: ' . (string) session('error'));

        (new Setting())->flushCache();

        $this->assertSame(
            'example_trade',
            DB::table('settings')->where('store_id', $f['store']->id)
                ->where('name', config('business_types.setting_name'))->value('value')
        );

        $this->actingAs($f['merchant'])->post(route('product-template.business-type'), [
            'business_type' => 'not_on_the_list',
        ]);

        $this->assertSame('That is not one of the configured business types.', session('error'));
    }

    public function test_a_configured_types_template_names_are_offered_on_the_screen(): void
    {
        $f = $this->merchant();

        config(['business_types.types' => self::FIXTURE_TYPES]);
        BusinessTypeRegistry::forget();

        $this->actingAs($f['merchant'])->post(route('product-template.business-type'), [
            'business_type' => 'example_trade',
        ]);

        (new Setting())->flushCache();

        $this->assertSame(
            ['example_template'],
            (new ProductTemplates())->suggestedNamesFor($f['store']->id),
            'the registry\'s template names are not reachable from the application, which is the '
            . 'half of PRD-002 that was built and had no caller'
        );

        $body = $this->body($this->actingAs($f['merchant'])->get(route('product-template.index')));

        $this->assertStringContainsString('example_template', $body,
            'the suggested names do not reach the screen');
    }

    // ──────────────────────────────────────────────────────────────────────────── BOTH LANGUAGES

    public function test_the_screen_renders_in_arabic(): void
    {
        $f = $this->merchant();

        $response = $this->actingAs($f['merchant'])
            ->withSession(['LANGUAGE' => 'ar'])
            ->get(route('product-template.index'));

        $this->assertSame(200, $response->getStatusCode());

        $body = $this->body($response);

        /*
         * THE LOCALE GOES THROUGH THE SESSION AND NOT `app()->setLocale()`. `SetLocate` runs on the
         * whole `web` group and re-reads the language every request, so a locale set in a test body
         * is overwritten before the view renders — and an ABSENCE assertion then holds against an
         * English page, which is the trap BusinessTypeTemplateSurfaceTest records measuring.
         *
         * So the premise is asserted POSITIVELY first: a string that exists only in `ar.json`.
         */
        $this->assertStringContainsString('قوالبك', $body,
            'the page did not arrive in Arabic, so every Arabic assertion below is about an '
            . 'English page');

        $this->assertStringContainsString('لا قوالب بعد', $body);
        $this->assertStringContainsString('حفظ قالب', $body);

        $this->assertStringNotContainsString('Your templates', $body,
            'an English string survives on the Arabic page, so a key is missing from ar.json — '
            . 'which renders at HTTP 200 in the right direction with English words in it');
    }
}
