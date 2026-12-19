<?php

namespace Tests\Contract;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `PRICE-006` — THE SHAPE REPO B WILL PARSE FOR THE PRICE-EXPLANATION PREVIEW, FIELD BY FIELD.
 * =================================================================================================
 *
 * `GET api/admin/product-price-explanation` is new, so nothing is installed against it yet — which
 * is exactly when the contract is worth pinning. The admin app reads keys through helpers that do
 * not throw on a missing one, so a server-side rename yields a NULL, a ZERO or an empty list rather
 * than an error, and a merchant is shown a blank breakdown when a real one is waiting. This file
 * holds the envelope so that rename reddens CI instead.
 *
 * WHAT IS PINNED:
 *   1. **THE TOP-LEVEL DATA** — `product`, `explanation`, `notes`.
 *   2. **THE PRODUCT STUB** — `id`, `name`.
 *   3. **THE EXPLANATION** — `engine`, `product_id`, `variant_id`, `qty`, `unit_charged`,
 *      `line_charged`, `components`, `components_total`, `reconciled`, `residual`, `notes`. This is
 *      {@see \App\Services\Commerce\PriceExplanation::forProduct()}'s documented return shape, made
 *      part of the wire contract so a change to it must change this file and be seen.
 *   4. **A COMPONENT** — `code`, `label`, `amount`, `detail`.
 *   5. **A NOTE** — `code`, `text`.
 *   6. **A REFUSAL CARRIES `data.outcome` AND NEVER A 401.**
 *
 * The breakdown legitimately carries money — that is the feature, not a leak — so, unlike the return
 * worklist's contract, this file does NOT forbid money keys; it pins the ones the app reads.
 */
class ProductPriceExplanationApiContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const STORE_A = 11;
    private const MERCHANT_A = 7;
    private const PRODUCT_A = 501;

    private const URI = '/api/admin/product-price-explanation';

    /** The top-level keys under `data`. */
    private const DATA_KEYS = ['product', 'explanation', 'notes'];

    /** The explanation keys repo B reads. A rename of any one reddens this file. */
    private const EXPLANATION_KEYS = [
        'engine', 'product_id', 'variant_id', 'qty', 'unit_charged', 'line_charged',
        'components', 'components_total', 'reconciled', 'residual', 'notes',
    ];

    /** The keys on one component of the breakdown. */
    private const COMPONENT_KEYS = ['code', 'label', 'amount', 'detail'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->seedPrincipals();
        $this->makeProduct();
    }

    public function test_the_envelope_carries_every_key_the_app_reads(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))
            ->getJson(self::URI . '?id=' . self::PRODUCT_A);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $this->assertIsString($response->json('message'));

        foreach (self::DATA_KEYS as $key) {
            $this->assertTrue(array_key_exists($key, $response->json('data')),
                "the envelope is missing `$key`, which the app reads");
        }

        $this->assertIsInt($response->json('data.product.id'));
        $this->assertArrayHasKey('name', $response->json('data.product'));
        $this->assertIsArray($response->json('data.notes'));
    }

    public function test_the_explanation_matches_the_documented_shape(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))
            ->getJson(self::URI . '?id=' . self::PRODUCT_A);
        $response->assertOk();

        $explanation = $response->json('data.explanation');
        $this->assertIsArray($explanation);

        foreach (self::EXPLANATION_KEYS as $key) {
            $this->assertArrayHasKey($key, $explanation, "the explanation is missing `$key`");
        }

        $this->assertIsInt($explanation['product_id']);
        $this->assertIsInt($explanation['qty']);
        $this->assertIsBool($explanation['reconciled']);
        $this->assertIsArray($explanation['components']);
        $this->assertIsArray($explanation['notes']);

        /* The engine charges the figure the preview explains — the sale price overrides the list
           price here, so this is a live, reconciled breakdown and not an empty one. */
        $this->assertSame(150.00, (float) $explanation['unit_charged']);
        $this->assertTrue($explanation['reconciled']);

        $component = $explanation['components'][0];
        $this->assertIsArray($component, 'a reconciled breakdown carries at least one component');
        foreach (self::COMPONENT_KEYS as $key) {
            $this->assertArrayHasKey($key, $component, "a component is missing `$key`");
        }
    }

    public function test_each_note_carries_a_code_and_its_prose(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))
            ->getJson(self::URI . '?id=' . self::PRODUCT_A);
        $response->assertOk();

        $notes = $response->json('data.notes');
        $this->assertNotEmpty($notes, 'a reconciled breakdown carries at least one note');

        foreach ($notes as $note) {
            $this->assertArrayHasKey('code', $note);
            $this->assertArrayHasKey('text', $note);
            $this->assertIsString($note['text']);
        }
    }

    public function test_a_refusal_carries_the_outcome_and_is_never_a_401(): void
    {
        /* A driver's token PASSES `custom.auth` but is not a `User`, so this is a refusal with an
           outcome and no 401 — the shipped app force-clears its session on a 401. */
        $driver = \App\Models\DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver@example.test',
            'password' => bcrypt('secret'), 'store_id' => self::STORE_A, 'created_by' => self::MERCHANT_A,
        ]);

        $response = $this->bearer($driver)->getJson(self::URI . '?id=' . self::PRODUCT_A);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $this->assertSame('not_authorised', $response->json('data.outcome'));
        $this->assertIsString($response->json('message'));
        $this->assertNotSame(401, $response->status());
    }

    // =============================================================================================

    private function bearer(object $owner)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $owner->createToken('auth_token')->plainTextToken
        );
    }

    private function seedPrincipals(): void
    {
        DB::table('users')->insert([
            'id' => self::MERCHANT_A, 'name' => 'Merchant A', 'email' => 'a@example.test',
            'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('roles')->insert([
            'id' => 3, 'name' => 'admin', 'display_name' => 'admin', 'guard_name' => 'web',
            'store_id' => null, 'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('permissions')->insert([
            'id' => 4, 'name' => 'Manage Products', 'display_name' => 'Manage Products',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('permission_role')->insert(['permission_id' => 4, 'role_id' => 3]);
        DB::table('role_user')->insert([
            'role_id' => 3, 'user_id' => self::MERCHANT_A, 'user_type' => User::class,
        ]);
        DB::table('stores')->insert([
            'id' => self::STORE_A, 'name' => 'Store A', 'email' => 'store-a@example.test',
            'theme_id' => '1', 'slug' => 'store-a', 'created_by' => self::MERCHANT_A,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        (new User())->flushCache();
    }

    private function makeProduct(): Product
    {
        return Product::forceCreate([
            'id' => self::PRODUCT_A,
            'name' => 'PX-' . self::PRODUCT_A,
            'slug' => 'px-' . self::PRODUCT_A . '-' . uniqid(),
            'description' => 'x',
            'price' => 200.00,
            'sale_price' => 150.00,
            'track_stock' => 1,
            'trending' => 0,
            'stock_status' => 'in_stock',
            'product_stock' => 5,
            'low_stock_threshold' => 2,
            'status' => 1,
            'variant_product' => 0,
            'store_id' => self::STORE_A,
            'created_by' => self::MERCHANT_A,
        ]);
    }
}
