<?php

namespace Tests\Unit\Commerce;

use App\Http\Controllers\Api\ApiController;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Support\Commerce\CartLineProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * TWO COPIES OF ONE DECISION, PINNED EQUAL.
 * =================================================================================================
 *
 * `P4-F077` gave the WEB shipping quote the store predicate it never had, as
 * `App\Support\Commerce\CartLineProduct::ofStore()`. The API quote of the same basket
 * (`Api\ApiController::delivery_charge`) had taken the same decision earlier, in its own private
 * `productOfCartLineStore()`, which is keyed on a cart ROW rather than on an id and a store.
 *
 * CONVERGING THEM IN ONE EDIT WAS NOT DONE, AND THE REASON IS RECORDED RATHER THAN LEFT IMPLICIT:
 * `Api\ApiController` is anchored by `file:line` in `docs/security/P01-OBSERVABILITY-INVENTORY.md`
 * at twelve rows, so replacing that method's body re-points every row beneath it in the repository's
 * busiest file — a merge cost paid for no behavioural gain. What the drift hazard actually needs is
 * for the two to be *provably* the same decision, which is what this file asserts: the same remedy
 * this project uses for a script pasted into several views, where an equality test between the
 * copies is what stops them diverging.
 *
 * SO IF A LATER CHANGE WIDENS OR NARROWS EITHER COPY, THIS FAILS. Do not delete a case to make it
 * pass: converge the two instead, which is the outcome this file exists to force.
 *
 * The three inputs are the three the predicate distinguishes, and they are the ones that have
 * produced real defects here: this store's own product (accepted), another store's (refused — the
 * `P4-F077` finding), and a product whose `store_id` is NULL (accepted, because the column is
 * nullable, legacy rows may not carry it, and this project has measured it drifting on a save).
 */
class CartLineProductAgreesWithTheApiQuoteTest extends TestCase
{
    use RefreshDatabase;

    private Store $storeA;

    private Store $storeB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->storeA = $this->aStore('agree-store-a');
        $this->storeB = $this->aStore('agree-store-b');
    }

    private function aStore(string $slug): Store
    {
        $merchant = User::forceCreate([
            'name' => 'Agree ' . $slug,
            'email' => $slug . '@example.test',
            'password' => bcrypt('x'),
            'type' => 'admin',
            'created_by' => 1,
            'email_verified_at' => now(),
        ]);

        return Store::create([
            'name' => 'Agree ' . $slug,
            'email' => $slug . '-store@example.test',
            'slug' => $slug,
            'theme_id' => 'stylique',
            'created_by' => $merchant->id,
            'is_active' => 1,
            'default_language' => 'en',
        ]);
    }

    private function aProduct(?int $storeId): Product
    {
        $product = Product::forceCreate([
            'name' => 'Agree product ' . uniqid(),
            'slug' => 'agree-product-' . uniqid(),
            'price' => 10.00,
            'product_stock' => 1,
            'track_stock' => 1,
            'variant_product' => 0,
            'store_id' => $storeId,
            'created_by' => 1,
        ]);
        (new Product)->flushCache();

        return $product;
    }

    /** The API's private twin, asked the same question through a cart-row stand-in. */
    private function apiAnswer($productId, $storeId): ?Product
    {
        $method = new \ReflectionMethod(ApiController::class, 'productOfCartLineStore');
        $method->setAccessible(true);

        return $method->invoke(new ApiController(), (object) [
            'product_id' => $productId,
            'store_id' => $storeId,
        ]);
    }

    private function assertBothAnswer(?int $expectedId, $productId, $storeId, string $what): void
    {
        $web = CartLineProduct::ofStore($productId, $storeId);
        $api = $this->apiAnswer($productId, $storeId);

        $this->assertSame($expectedId, $web?->id,
            "the WEB quote's predicate disagreed with the recorded decision for {$what}");
        $this->assertSame($expectedId, $api?->id,
            "the API quote's predicate disagreed with the recorded decision for {$what}");
        $this->assertSame($web?->id, $api?->id,
            "the web and API shipping quotes now answer DIFFERENTLY for {$what}: one basket, two "
            . 'prices. Converge them rather than relaxing this case.');
    }

    #[Test]
    public function test_both_quotes_accept_this_stores_own_product(): void
    {
        $own = $this->aProduct((int) $this->storeA->id);

        $this->assertBothAnswer((int) $own->id, $own->id, (int) $this->storeA->id,
            "the basket's own store");
    }

    #[Test]
    public function test_both_quotes_refuse_another_stores_product(): void
    {
        $foreign = $this->aProduct((int) $this->storeB->id);

        $this->assertBothAnswer(null, $foreign->id, (int) $this->storeA->id,
            'a product belonging to another store');
    }

    #[Test]
    public function test_both_quotes_accept_a_product_whose_store_is_null(): void
    {
        $legacy = $this->aProduct(null);

        $this->assertBothAnswer((int) $legacy->id, $legacy->id, (int) $this->storeA->id,
            'a legacy product carrying no store_id');
    }

    #[Test]
    public function test_both_quotes_answer_null_for_a_product_that_is_gone(): void
    {
        $this->assertBothAnswer(null, 987654321, (int) $this->storeA->id,
            'a basket line whose product no longer exists');
    }

    #[Test]
    public function test_both_quotes_answer_null_for_a_line_naming_no_product(): void
    {
        $this->assertBothAnswer(null, null, (int) $this->storeA->id,
            'a basket line naming no product at all');
    }
}
