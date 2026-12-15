<?php

namespace Tests\Feature\Audit;

use App\Models\AuditLog;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Support\Audit\CatalogueAudit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Tests\Feature\Security\SecurityTestCase;

/**
 * PHASE 06 `IAM-004` — «سجل تدقيق مركزي واستجابة للحوادث.» *A central audit log and incident
 * response.* `DECISION-ID-REGISTER.md` §06-G.
 * =================================================================================================
 *
 * THE GAP THIS CLOSES WAS WRITTEN DOWN IN THIS REPOSITORY TWICE AND NEVER FIXED.
 *
 *   `App\Services\OperatorCatalogueWrite`'s class docblock: *"no catalogue write is audit-logged
 *   anywhere in this application. `AuditLog::record` is called only for plan orders, users and
 *   password resets."*
 *
 *   `docs/development/phase-6/PHASE-06-IAM-FAMILY.md` §6: *"It is **not** called for a product, a
 *   price, a stock level or a variant. … the remaining work is to add the audit call on the
 *   catalogue write … It is the remaining `IAM-004` gap."*
 *
 * Measured on this tree before the change: `grep -rln 'AuditLog::record' app/` returned 23 files
 * and `ProductController` was not one of them, so a merchant could create, re-price, re-stock and
 * delete a product and the central trail held nothing at all.
 *
 * WHY THIS IS NOT MERELY "AN EVENT NOBODY LOGGED". The owner's `F206` decision (2026-10-30) is
 * *"the platform operator can read merchant catalogues and diagnose their problems, but cannot edit
 * merchants' products, their prices, their stock or their variants … except by explicit and
 * specific delegation"*. `OperatorCatalogueWrite` blocks the operator's DIRECT writes; the one
 * delegation mechanism that exists is impersonation, after which `auth('web')` IS the merchant.
 * So §6 of the IAM document records the consequence: the delegation the owner asks for was blocked
 * on attribution, and attribution was blocked on two things — a marker (built 2026-12-04,
 * `AuditLog::IMPERSONATED_BY`) and **a call site on the catalogue write**, which is this file.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IS DRIVEN, AND WHY IT IS THE REAL DOORS RATHER THAN THE SEAM.
 *
 * Six doors write a merchant's catalogue and all six are already governed by
 * `OperatorCatalogueWrite::refuses()`, which is the enumeration this file reuses rather than
 * re-deriving: the web editor's `store`, `update` and `destroy`, and the Admin API's `AddProduct`,
 * `UpdateProduct` and `DeleteProduct` — the three the shipped Flutter app calls. A test that drove
 * `CatalogueAudit` directly would prove the seam works and say nothing about whether any door calls
 * it, which is exactly the gap that existed.
 *
 * `ProductController::store()` has TWO product variables — `$Product` in the `variant_product == 0`
 * branch (saved at the `$Product->save()` inside it) and `$product` in the variant branch — and
 * they share one success tail. The non-variant branch is what these cases drive, and
 * {@see test_the_variant_branch_of_the_create_door_is_audited_too} drives the other, because an
 * insertion keyed on one name silently records nothing for the other half of the same door.
 *
 * THE REFUSAL CASE IS NOT DECORATION. A trail that records refused attempts as changes is worse
 * than one that records nothing: it asserts that a merchant's price moved when it did not. So the
 * operator's own refused save must leave no row, and that is asserted beside the merchant's.
 */
final class CatalogueWriteIsAuditedTest extends SecurityTestCase
{
    use RefreshDatabase;
    use \Tests\Support\StripsSourceComments;

    private int $categoryId = 0;

    protected function setUp(): void
    {
        parent::setUp();

        /* `currency_rates` is a GATE F table with no migration of its own in some trees, and
           EVERY Admin API catalogue read answers HTTP 500 without it — for the merchant exactly
           as for the operator. `OperatorCatalogueWriteTest` asserts the same premise for the same
           reason, and the reason it is an assertion rather than a `Schema::create()` is that a
           table built in a test is not a discoverable migration. */
        $this->assertTrue(
            \Illuminate\Support\Facades\Schema::hasTable('currency_rates'),
            'PREMISE: `currency_rates` is missing, so every Admin API catalogue door answers '
            . 'HTTP 500 and the API cases below would compare two crashes.'
        );

        $this->assertTrue(
            \Illuminate\Support\Facades\Schema::hasTable('audit_logs'),
            'PREMISE: `audit_logs` is missing, so nothing below can measure the central trail.'
        );

        /* An enforced support-access grant refuses the impersonation before any write happens;
           `SupportAccessEnforcementTest` owns that half. */
        config()->set('support_access.enforce', false);
    }

    // =============================================================================================
    // fixtures — the merchant, a plan, a category, and a product
    // =============================================================================================

    /** @return array{0: User, 1: Store} */
    private function merchantWithStore(): array
    {
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant, ['default_language' => 'en']);
        $merchant->current_store = $store->id;

        /* A PLAN, or `store()` and `AddProduct` answer the limit refusal / HTTP 500 for every
           principal — `SAAS-001`'s own fix in `ProductController::store()` records that a null
           plan now returns `Your Product limit is over`. Without this the create cases would
           measure the limit branch and never reach the write. */
        $merchant->plan_id = \DB::table('plans')->insertGetId([
            'name' => 'iam004-plan-' . uniqid(),
            'price' => 0,
            'themes' => '[]',
            'max_products' => 1000,
            'storage_limit' => '100',
            'shipping_method' => 'off',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $merchant->save();
        (new User)->flushCache();
        $merchant = User::find($merchant->id);

        foreach (['Create Product', 'Edit Products', 'Manage Products', 'Delete Products'] as $p) {
            $this->grantPermission($merchant, $p);
        }

        $this->categoryId = (int) \DB::table('categories')->insertGetId([
            'name' => 'Textiles',
            'slug' => 'textiles-' . uniqid(),
            'trending' => 0,
            'status' => 1,
            'store_id' => $store->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$merchant, $store];
    }

    private function product(Store $store, User $merchant, array $overrides = []): Product
    {
        return Product::forceCreate(array_merge([
            'name' => 'IAM-004 Scarf',
            'slug' => 'iam004-' . uniqid(),
            'description' => 'x',
            'price' => 100,
            'cost_price' => 40,
            'sale_price' => 0,
            'track_stock' => 1,
            'trending' => 0,
            'stock_status' => 'in_stock',
            'product_stock' => 25,
            'status' => 1,
            'variant_product' => 0,
            'category_id' => $this->categoryId,
            'store_id' => $store->id,
            'created_by' => $merchant->id,
        ], $overrides))->fresh();
    }

    /** @return array<string, mixed> */
    private function savePayload(string $name, int $price = 150, int $stock = 25): array
    {
        return [
            'name' => $name,
            'category_id' => $this->categoryId,
            'status' => 1,
            'variant_product' => 0,
            'price' => $price,
            'sale_price' => '',
            'cost_price' => min(40, $price),
            'product_weight' => '',
            'product_stock' => $stock,
            'track_stock' => 1,
            'stock_status' => 'in_stock',
            'trending' => 0,
            'description' => 'x',
        ];
    }

    /** @return array<int, AuditLog> */
    private function rows(string $action): array
    {
        return AuditLog::query()->withoutGlobalScopes()->where('action', $action)->get()->all();
    }

    private function row(string $action): ?AuditLog
    {
        return AuditLog::query()->withoutGlobalScopes()->where('action', $action)->first();
    }

    private function tokenFor(User $user): string
    {
        return $user->createToken('auth_token')->plainTextToken;
    }

    // =============================================================================================
    // the web editor — create, update, delete
    // =============================================================================================

    /** A product created through the web editor reaches the central trail. */
    public function test_creating_a_product_through_the_web_editor_is_audited(): void
    {
        [$merchant, $store] = $this->merchantWithStore();

        $response = $this->actingAs($merchant)->call('POST', route('product.store'),
            $this->savePayload('IAM-004 Created', 120, 7), [], [
                'cover_image' => UploadedFile::fake()->image('cover.png'),
                'product_image' => [UploadedFile::fake()->image('g1.png')],
            ]);

        $this->assertStringContainsString('"flag":"success"', (string) $response->getContent(),
            'PREMISE: the create door did not succeed, so nothing below measures the audit call. '
            . 'Body: ' . substr((string) $response->getContent(), 0, 300));

        $row = $this->row(CatalogueAudit::ACTION_CREATED);

        $this->assertNotNull($row,
            'A merchant created a product and the central audit log holds nothing. This is the '
            . '`IAM-004` gap `PHASE-06-IAM-FAMILY.md` §6 records: `AuditLog::record` is not called '
            . 'for a product, a price, a stock level or a variant.');

        $this->assertSame(Product::class, (string) $row->subject_type);
        $this->assertSame((int) $merchant->id, (int) $row->user_id,
            'the row does not name the merchant who created the product');
        $this->assertSame((int) $store->id, (int) $row->store_id,
            'the row is not attributed to the store the product was created in');
        $this->assertSame('IAM-004 Created', $row->new_values['name'] ?? null,
            'the row does not record the name the product was created with');
        $this->assertSame('120', (string) ($row->new_values['price'] ?? ''),
            'the row does not record the price the product was created with');
    }

    /**
     * THE PRICE AND THE STOCK LEVEL ARE RECORDED AS BEFORE AND AFTER, which is the sentence
     * `OperatorCatalogueWrite` names: *"a price edited while impersonating"*. A row that holds only
     * the new value cannot answer "what was it before", which is the whole question an incident
     * response asks.
     */
    public function test_a_price_and_stock_change_records_what_it_was_and_what_it_became(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $product = $this->product($store, $merchant);

        $response = $this->actingAs($merchant)->put(
            route('product.update', $product->id),
            $this->savePayload('IAM-004 Scarf', 55, 3)
        );

        $this->assertStringContainsString('"flag":"success"', (string) $response->getContent(),
            'PREMISE: the save door did not succeed. Body: '
            . substr((string) $response->getContent(), 0, 300));

        $row = $this->row(CatalogueAudit::ACTION_UPDATED);

        $this->assertNotNull($row, 'a merchant re-priced and re-stocked a product and nothing was recorded');

        $this->assertSame('100', (string) ($row->old_values['price'] ?? ''),
            'the row does not say what the price was before the save');
        $this->assertSame('55', (string) ($row->new_values['price'] ?? ''),
            'the row does not say what the price became');
        $this->assertSame('25', (string) ($row->old_values['product_stock'] ?? ''),
            'the row does not say what the stock level was before the save');
        $this->assertSame('3', (string) ($row->new_values['product_stock'] ?? ''),
            'the row does not say what the stock level became');
    }

    /** Deleting a product is recorded, and the row keeps what was destroyed. */
    public function test_deleting_a_product_through_the_web_editor_is_audited(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $product = $this->product($store, $merchant);

        $this->actingAs($merchant)->delete(route('product.destroy', $product->id));

        $this->assertNull(Product::withoutGlobalScopes()->find($product->id),
            'PREMISE: the product was not deleted, so this case is not measuring the delete door.');

        $row = $this->row(CatalogueAudit::ACTION_DELETED);

        $this->assertNotNull($row, 'a product was destroyed and the central audit log holds nothing');
        $this->assertSame('IAM-004 Scarf', $row->old_values['name'] ?? null,
            'the row does not keep the name of the product that was destroyed — which is the only '
            . 'place it still exists once the row is gone');
        $this->assertSame((int) $product->id, (int) $row->subject_id);
    }

    /**
     * THE VARIANT BRANCH OF THE CREATE DOOR, because `store()` has two product variables sharing
     * one success tail and an insertion keyed on one name records nothing for the other.
     */
    public function test_the_variant_branch_of_the_create_door_is_audited_too(): void
    {
        [$merchant, $store] = $this->merchantWithStore();

        $attributeId = (int) \DB::table('product_attributes')->insertGetId([
            'name' => 'Size',
            'slug' => 'size-' . uniqid(),
            'store_id' => $store->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $payload = [
            'name' => 'IAM-004 Variant Parent',
            'category_id' => $this->categoryId,
            'status' => 1,
            'variant_product' => 1,
            'description' => 'x',
            'trending' => 0,
            'attribute_no' => [$attributeId],
            'visible_attribute_' . $attributeId => 1,
            'for_variation_' . $attributeId => 1,
            'attribute_options_' . $attributeId => ['S'],
        ];

        $response = $this->actingAs($merchant)->call('POST', route('product.store'), $payload, [], [
            'cover_image' => UploadedFile::fake()->image('cover.png'),
            'product_image' => [UploadedFile::fake()->image('g1.png')],
        ]);

        $this->assertStringContainsString('"flag":"success"', (string) $response->getContent(),
            'PREMISE: the variant create branch did not succeed, so this case measures nothing. '
            . 'Body: ' . substr((string) $response->getContent(), 0, 400));

        /*
         * PREMISE: the row really came out of the VARIANT branch. Without this the case can pass
         * against the other branch entirely — measured by mutation: an audit call reading only
         * `$Product` (the non-variant name) SURVIVED this case until this assertion was added,
         * because `store()` falls back to `$product->variant_product = 0` when the posted attribute
         * set does not produce a usable combination, so the payload reached the variant branch and
         * the row it created was not a variant product at all.
         */
        $created = Product::withoutGlobalScopes()->where('name', 'IAM-004 Variant Parent')->first();
        $this->assertNotNull($created, 'PREMISE: no product by that name exists.');
        $this->assertSame(1, (int) $created->variant_product,
            'PREMISE: the created product is not a variant product, so this case is measuring the '
            . 'same branch as the plain create above and the two-name trap is unguarded.');

        $row = $this->row(CatalogueAudit::ACTION_CREATED);

        $this->assertNotNull($row,
            'a variant product was created and nothing was recorded. `store()` sets `$Product` in '
            . 'the non-variant branch and `$product` in the variant branch, and both return through '
            . 'the same success tail — so an audit call that reads only one of the two names is '
            . 'silent for half of its own door.');

        /*
         * THE ROW MUST NAME THE PRODUCT, not merely exist. `assertNotNull` alone let the two-name
         * mutant SURVIVE: reading the wrong variable handed `CatalogueAudit` a null, and
         * `AuditLog::record()` accepts a null subject by design, so a subject-less row appeared and
         * looked like coverage. The seam now refuses a subject-less catalogue row and this asserts
         * the half that made the difference.
         */
        $this->assertSame((int) $created->id, (int) $row->subject_id,
            'the audit row does not name the variant product that was created — it exists but says '
            . 'nothing, which is what a null subject looks like from a count assertion');
        $this->assertSame('IAM-004 Variant Parent', $row->new_values['name'] ?? null);
    }

    // =============================================================================================
    // the Admin API — the three doors the shipped Flutter app calls
    // =============================================================================================

    public function test_the_admin_api_price_and_stock_write_is_audited(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $product = $this->product($store, $merchant);

        $response = $this->withHeader('Authorization', 'Bearer ' . $this->tokenFor($merchant))
            ->postJson('/api/admin/updateproduct', [
                'store_id' => $store->id,
                'product_id' => $product->id,
                'name' => 'IAM-004 API Renamed',
                'category_id' => $this->categoryId,
                'description' => 'x',
                'price' => 9,
                'product_stock' => 2,
                'trending' => 0,
                'variant_product' => 0,
                'status' => 1,
            ]);

        $this->assertSame(1, (int) $response->json('status'),
            'PREMISE: the API save was refused, so this case measures a refusal rather than the '
            . 'audit call. Body: ' . substr((string) $response->getContent(), 0, 300));

        $row = $this->row(CatalogueAudit::ACTION_UPDATED);

        $this->assertNotNull($row,
            'a price and a stock level were rewritten through the door the shipped Flutter app '
            . 'calls, and the central audit log holds nothing');
        $this->assertSame('100', (string) ($row->old_values['price'] ?? ''));
        $this->assertSame('9', (string) ($row->new_values['price'] ?? ''));
    }

    public function test_the_admin_api_delete_door_is_audited(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $product = $this->product($store, $merchant);

        $response = $this->withHeader('Authorization', 'Bearer ' . $this->tokenFor($merchant))
            ->deleteJson('/api/admin/deleteproduct', [
                'store_id' => $store->id,
                'product_id' => $product->id,
            ]);

        $this->assertSame(1, (int) $response->json('status'),
            'PREMISE: the API delete was refused. Body: '
            . substr((string) $response->getContent(), 0, 300));

        $this->assertNotNull($this->row(CatalogueAudit::ACTION_DELETED),
            'a product was destroyed through the Admin API and nothing was recorded');
    }

    public function test_the_admin_api_create_door_is_audited(): void
    {
        [$merchant, $store] = $this->merchantWithStore();

        /* The token goes in the SERVER array: `call()` builds its request from `serverVariables`
           merged with `$server` and never reads `defaultHeaders`, which is what `withHeader()`
           writes — so a bearer passed that way is silently dropped and the door answers 401.
           Recorded in `OperatorCatalogueWriteTest` after it cost a reading there. */
        $response = $this->call('POST', '/api/admin/addproduct', [
            'store_id' => $store->id,
            'name' => 'IAM-004 API Created',
            'category_id' => $this->categoryId,
            'description' => 'x',
            'price' => 5,
            'product_stock' => 1,
            'trending' => 0,
            'variant_product' => 0,
            'status' => 1,
        ], [], [
            'cover_image' => UploadedFile::fake()->image('cover.png'),
            'product_image' => [UploadedFile::fake()->image('g1.png')],
        ], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->tokenFor($merchant),
            'HTTP_ACCEPT' => 'application/json',
        ]);

        $this->assertSame(1, (int) $response->json('status'),
            'PREMISE: the API create was refused. Body: '
            . substr((string) $response->getContent(), 0, 300));

        $this->assertNotNull($this->row(CatalogueAudit::ACTION_CREATED),
            'a product was created through the Admin API and nothing was recorded');
    }

    // =============================================================================================
    // the reason the gap mattered — attribution under impersonation
    // =============================================================================================

    /**
     * THE WHOLE POINT OF `IAM-004` ON THIS DOOR. With the marker built and no call site, an
     * operator could re-price a merchant's product through impersonation and the trail held
     * nothing at all. With the call site, the row names the operator who was driving.
     */
    public function test_a_price_changed_while_impersonating_names_the_operator(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $product = $this->product($store, $merchant);
        $operator = $this->makePlatformAdmin();

        $this->assertTrue($operator->canImpersonate(), 'PREMISE: the operator cannot impersonate.');
        $this->assertTrue($merchant->canBeImpersonated(), 'PREMISE: the merchant is not impersonable.');

        $this->actingAs($operator)->get(route('login.with.admin', Crypt::encrypt($merchant->id)));

        $this->put(route('product.update', $product->id), $this->savePayload('IAM-004 Scarf', 1, 0));

        $row = $this->row(CatalogueAudit::ACTION_UPDATED);

        $this->assertNotNull($row, 'the impersonated save recorded nothing');
        $this->assertSame((int) $operator->id, $row->new_values[AuditLog::IMPERSONATED_BY] ?? null,
            'the row does not name the operator who was driving. `OperatorCatalogueWrite`\'s '
            . 'docblock: "a price edited while impersonating is indistinguishable in the record '
            . 'from one the merchant made themselves" — half of which the marker fixed and half of '
            . 'which needed this call site.');
    }

    /**
     * A REFUSED WRITE RECORDS NOTHING. A trail that logs attempts as changes asserts that a price
     * moved when it did not, which is worse than silence — it is the false-attribution failure the
     * marker exists to stop, arriving from the other direction.
     */
    public function test_a_write_the_operator_is_refused_records_no_change(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $product = $this->product($store, $merchant);

        $this->actingAs($this->makePlatformAdmin())->put(
            route('product.update', $product->id),
            $this->savePayload('OPERATOR RENAMED THIS', 1, 0)
        );

        $this->assertSame(100, (int) Product::withoutGlobalScopes()->find($product->id)->price,
            'PREMISE: `OperatorCatalogueWrite` did not refuse, so this is not measuring a refusal.');

        $this->assertSame([], $this->rows(CatalogueAudit::ACTION_UPDATED),
            'a refused catalogue write produced an audit row, so the trail now asserts a change '
            . 'that never happened');
    }

    /**
     * A SAVE THAT MOVED NO RECORDED FIELD WRITES NO ROW, and this is behaviour rather than an
     * optimisation.
     *
     * The editor's Save posts the whole form, so a merchant who opens a product, edits its
     * description and saves would otherwise get a row claiming a change whose before and after are
     * identical. A trail whose rows mostly say "nothing moved" is one nobody reads, and the rows
     * that matter are then invisible among them. Driven with the SAME price and stock the product
     * already has, and a different description — so the save really happens and the diff is empty.
     */
    public function test_a_save_that_changed_no_recorded_field_writes_no_row(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $product = $this->product($store, $merchant);

        $payload = $this->savePayload('IAM-004 Scarf', 100, 25);
        $payload['cost_price'] = 40;
        $payload['description'] = 'a different description entirely';

        $response = $this->actingAs($merchant)->put(route('product.update', $product->id), $payload);

        $this->assertStringContainsString('"flag":"success"', (string) $response->getContent(),
            'PREMISE: the save did not succeed, so an empty trail here proves nothing. Body: '
            . substr((string) $response->getContent(), 0, 300));

        $this->assertSame(
            'a different description entirely',
            (string) Product::withoutGlobalScopes()->find($product->id)->description,
            'PREMISE: the save wrote nothing at all, so this case is not measuring the diff.'
        );

        $this->assertSame([], $this->rows(CatalogueAudit::ACTION_UPDATED),
            'a save that moved no price, stock, name or status produced an audit row saying it did');
    }

    /**
     * EVERY DOOR THAT IS GOVERNED IS ALSO RECORDED, asserted as a SET in both directions.
     *
     * `OperatorCatalogueWrite`'s docblock makes the governed doors greppable on purpose —
     * *"`grep -rn 'OperatorCatalogueWrite::' app/` lists every door that is governed, and a new
     * catalogue writer that forgets to call it is visible as an absence"*. The audit call needs the
     * same property, so the declared set is compared with the real call sites rather than trusted:
     * a new product writer that records nothing, and a recorded door that leaves the declaration
     * behind, both fail this.
     *
     * Comment-stripped with `Tests\Support\StripsSourceComments`, because this file's own prose
     * about `CatalogueAudit::` would otherwise satisfy the census it is describing — the trap
     * `CLAUDE.md` §3 records eight instances of.
     */
    public function test_the_audited_doors_are_the_declared_set(): void
    {
        $declared = [
            'app/Http/Controllers/ProductController.php',
            'app/Http/Controllers/Api/DashboardController.php',
        ];

        $found = [];

        foreach ($this->phpFilesUnder(base_path('app')) as $path) {
            $relative = str_replace(base_path() . '/', '', $path);

            if (str_contains($this->sourceWithoutComments($relative), 'CatalogueAudit::')) {
                $found[] = $relative;
            }
        }

        sort($declared);
        sort($found);

        $this->assertSame($declared, $found,
            'The files that record a catalogue write are not the declared set. A new product, '
            . 'price, stock or variant writer that does not record is an `IAM-004` regression and '
            . 'is invisible without this; a file that left the declaration behind is a stale '
            . 'census. Add the call or amend the list, deliberately.');
    }

    /** @return array<int, string> */
    private function phpFilesUnder(string $dir): array
    {
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));

        foreach ($it as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $out[] = $file->getPathname();
            }
        }

        return $out;
    }
}
