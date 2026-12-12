<?php

namespace Tests\Feature\Catalogue;

use App\Models\Setting;
use App\Models\User;
use App\Support\Catalogue\BusinessTypeRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `PRD-002` (owner decision 2026-12-12) — SELECTING A BUSINESS-TYPE TEMPLATE PRE-FILLS THE PRODUCT
 * FORM WITH ITS SUGGESTED ATTRIBUTE NAMES.
 * =================================================================================================
 *
 * `BusinessTypeTemplateSurfaceTest` proves the region renders (and does not) in both directions and
 * both languages. This file proves the pre-fill the owner authorised on 2026-12-12: choosing one of
 * the type's templates fills the product form's custom-attribute (custom-field) rows with the
 * template's suggested attribute NAMES, client-side and additively, following the merchant-authored
 * template pre-fill precedent (`ProductController::create` → `ProductTemplates::forKey`).
 *
 * The pre-fill is CLIENT-SIDE and writes nothing on its own, so what an HTTP render can assert is
 * that the page carries BOTH halves of the wiring:
 *
 *   1. the SEED DATA — each template option's `data-ss-template-fields`, the attribute names the
 *      script reads; and
 *   2. the SEEDING SCRIPT — the `@push`ed handler that, on change of `#business_type_template`,
 *      writes those names into the custom-field repeater.
 *
 * Both are asserted present with a type configured and chosen, and ABSENT with none — so a revert of
 * either half reddens this. The behavioural proof that the script actually seeds the rows is the
 * browser bite-test `tests/Browser/prd002-business-type-prefill.mjs`, which drives the real extracted
 * script.
 *
 * `strip_tags()` IS NOT USED, for CLAUDE.md's reason (the merchant layout's inline scripts contain
 * bare `<` comparisons that it reads as tags). Assertions are against the raw body with whitespace
 * collapsed, exactly as the surface test does.
 */
class BusinessTypeTemplatePrefillTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** Not a plausible trade: a fixture name in a committed test is a taxonomy proposal. */
    private const FIXTURE = [
        'example_trade' => [
            'templates' => [
                'example_template' => [
                    'fields' => ['example_field_one', 'example_field_two'],
                ],
            ],
        ],
    ];

    protected function tearDown(): void
    {
        BusinessTypeRegistry::forget();

        parent::tearDown();
    }

    private function withOwnerSuppliedTypes(array $types): void
    {
        config(['business_types.types' => $types]);
        BusinessTypeRegistry::forget();
    }

    /** @return array{merchant:User,store:\App\Models\Store} */
    private function merchantWithAProductForm(): array
    {
        $decoy = $this->makeMerchant();
        $this->makeStore($decoy);

        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission(User::find($merchant->id), 'Create Product');
        $this->grantPermission(User::find($merchant->id), 'Edit Products');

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

        return ['merchant' => User::find($merchant->id), 'store' => $store];
    }

    private function chooseType($store, User $merchant, string $type): void
    {
        $setting = new Setting();
        $setting->name = (string) config('business_types.setting_name');
        $setting->value = $type;
        $setting->store_id = $store->id;
        $setting->created_by = $merchant->id;
        $setting->save();

        (new Setting())->flushCache();
    }

    private function productIdFor($store, User $merchant): int
    {
        return (int) DB::table('products')->insertGetId([
            'name' => 'PRD002 Product',
            'slug' => 'prd002-' . uniqid(),
            'description' => 'x',
            'price' => 10,
            'track_stock' => 1,
            'trending' => 0,
            'stock_status' => 'in_stock',
            'product_stock' => 5,
            'status' => 1,
            'variant_product' => 0,
            'stock_order_status' => 'not_allow',
            'store_id' => $store->id,
            'created_by' => $merchant->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function formBody(User $merchant, string $path): string
    {
        $response = $this->actingAs($merchant)->get($path);

        $this->assertNotSame(404, $response->getStatusCode(), $path . ': route missing');
        $this->assertNotSame(500, $response->getStatusCode(), $path . ': the form 500s');
        $this->assertSame(200, $response->getStatusCode(), $path . ': the form did not render');

        return (string) preg_replace('/\s+/', ' ', $response->getContent());
    }

    /**
     * WITH A TYPE CONFIGURED AND CHOSEN, BOTH FORMS CARRY THE SEED DATA AND THE SEEDING SCRIPT.
     */
    public function test_both_forms_carry_the_seed_data_and_the_seeding_script(): void
    {
        $f = $this->merchantWithAProductForm();
        $this->withOwnerSuppliedTypes(self::FIXTURE);
        $this->chooseType($f['store'], $f['merchant'], 'example_trade');

        $productId = $this->productIdFor($f['store'], $f['merchant']);

        foreach (['/product/create', '/product/' . $productId . '/edit'] as $path) {
            $body = $this->formBody($f['merchant'], $path);

            // 1. The seed data: the option carries the suggested attribute names the script reads.
            $this->assertStringContainsString('data-ss-template-fields="Example Field One,Example Field Two"', $body,
                $path . ': the template option does not carry the attribute names to seed, so the '
                . 'pre-fill has nothing to read.');

            // 2. The seeding script is present and wired to the select and the custom-field repeater.
            $this->assertStringContainsString('ss-template-prefill:start', $body,
                $path . ': the pre-fill script is absent, so choosing a template would fill nothing.');
            $this->assertStringContainsString("'#business_type_template'", $body,
                $path . ': the pre-fill script is not bound to the template select.');
            $this->assertStringContainsString('[custom_field]', $body,
                $path . ': the pre-fill script does not target the custom-field inputs it seeds.');
            $this->assertStringContainsString('data-ss-template-fields', $body,
                $path . ': the pre-fill script does not read the option seed data.');
        }
    }

    /**
     * WITH NO TYPE CHOSEN, NEITHER THE SEED DATA NOR THE SCRIPT IS ON EITHER FORM — the region's
     * `@if` is false, so its pushed script never renders.
     */
    public function test_neither_form_carries_the_prefill_while_no_type_is_chosen(): void
    {
        $f = $this->merchantWithAProductForm();

        // A type IS configured, but this store has chosen none — so nothing should seed.
        $this->withOwnerSuppliedTypes(self::FIXTURE);

        $productId = $this->productIdFor($f['store'], $f['merchant']);

        foreach (['/product/create', '/product/' . $productId . '/edit'] as $path) {
            $body = $this->formBody($f['merchant'], $path);

            $this->assertStringNotContainsString('ss-template-prefill:start', $body,
                $path . ': the pre-fill script rendered for a store that has chosen no business type.');
            $this->assertStringNotContainsString('data-ss-template-fields', $body,
                $path . ': template seed data rendered with no business type chosen.');
        }
    }

    /** And with the allowlist empty — the mechanism withheld entirely — there is no pre-fill at all. */
    public function test_an_empty_allowlist_carries_no_prefill(): void
    {
        $f = $this->merchantWithAProductForm();
        $this->withOwnerSuppliedTypes([]);
        $this->chooseType($f['store'], $f['merchant'], 'example_trade');

        $this->assertSame([], BusinessTypeRegistry::types(),
            'premise: the allowlist is not empty, so this case does not measure what it says.');

        $body = $this->formBody($f['merchant'], '/product/create');

        $this->assertStringNotContainsString('ss-template-prefill:start', $body);
        $this->assertStringNotContainsString('data-ss-template-fields', $body);
    }
}
