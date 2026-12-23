<?php

namespace Tests\Feature\Api\V1;

use App\Models\Customer;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Security\SecurityTestCase;

/**
 * Phase 07 (Amendment 04) — Stream A, A5: api/v1 wishlist + reviews.
 *
 * Wishlist rows are the authenticated customer's own (customer_id from the
 * principal + store_id), the referenced product must belong to the store, and
 * reviews reuse the central eligibility/verified-purchase controls with
 * server-set user_id/status.
 */
final class WishlistReviewTest extends SecurityTestCase
{
    use RefreshDatabase;

    private string $slugA;
    private string $slugB;
    private int $storeAId;
    private int $ownerA;
    private int $ownerB;
    private int $prodA;
    private int $prodB;
    private Customer $alice;
    private Customer $bob;

    protected function setUp(): void
    {
        parent::setUp();
        [$mA, $storeA] = $this->makeTenant();
        [$mB, $storeB] = $this->makeTenant();
        $this->slugA = $storeA->slug;
        $this->slugB = $storeB->slug;
        $this->storeAId = (int) $storeA->id;
        $this->ownerA = (int) $mA->id;
        $this->ownerB = (int) $mB->id;

        $this->prodA = $this->makeProduct((int) $storeA->id, $this->ownerA, 'Aspirin');
        $this->prodB = $this->makeProduct((int) $storeB->id, $this->ownerB, 'Forbidden');

        $this->alice = Customer::create(['first_name' => 'Alice', 'last_name' => 'A', 'email' => 'alice-w@example.test', 'password' => bcrypt('secret'), 'store_id' => $this->storeAId]);
        $this->bob = Customer::create(['first_name' => 'Bob', 'last_name' => 'B', 'email' => 'bob-w@example.test', 'password' => bcrypt('secret'), 'store_id' => $this->storeAId]);
    }

    private function makeProduct(int $storeId, int $owner, string $name): int
    {
        $p = new Product(['name' => $name, 'slug' => Str::slug($name) . '-' . $storeId, 'price' => 10, 'sale_price' => 0,
            'status' => 1, 'product_type' => null, 'category_id' => null, 'store_id' => $storeId,
            'product_stock' => 50, 'stock_status' => 'in_stock', 'average_rating' => 0, 'track_stock' => 0,
            'variant_product' => 0, 'trending' => 0]);
        $p->created_by = $owner;
        $p->save();
        return (int) $p->id;
    }

    private function bearer(object $o)
    {
        return $this->withHeader('Authorization', 'Bearer ' . $o->createToken('auth_token')->plainTextToken);
    }

    private function url(string $slug, string $path): string
    {
        return '/api/v1/' . $slug . '/' . $path;
    }

    public function test_wishlist_add_list_remove_is_per_customer(): void
    {
        $this->bearer($this->alice)->postJson($this->url($this->slugA, 'wishlist'), ['product_id' => $this->prodA])
            ->assertOk()->assertJsonPath('status', 1)->assertJsonPath('data.count', 1);

        $this->bearer($this->alice)->getJson($this->url($this->slugA, 'wishlist'))
            ->assertOk()->assertJsonCount(1, 'data.wishlist')->assertJsonPath('data.wishlist.0.product_id', $this->prodA);

        // Bob's wishlist is empty — not Alice's.
        $this->bearer($this->bob)->getJson($this->url($this->slugA, 'wishlist'))
            ->assertOk()->assertJsonCount(0, 'data.wishlist');

        $this->bearer($this->alice)->deleteJson($this->url($this->slugA, 'wishlist/' . $this->prodA))
            ->assertOk()->assertJsonPath('data.count', 0);
    }

    public function test_wishlist_cannot_add_another_stores_product(): void
    {
        // Store B's product id via store A's slug → not_found (product not in store A).
        $this->bearer($this->alice)->postJson($this->url($this->slugA, 'wishlist'), ['product_id' => $this->prodB])
            ->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.code', 'not_found');
    }

    public function test_a_merchant_token_cannot_touch_the_wishlist(): void
    {
        $this->bearer(User::find($this->ownerA))->getJson($this->url($this->slugA, 'wishlist'))
            ->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.code', 'forbidden');
    }

    public function test_review_create_then_public_read(): void
    {
        $this->bearer($this->alice)->postJson($this->url($this->slugA, 'products/' . $this->prodA . '/reviews'), [
            'rating_no' => 5, 'title' => 'Great', 'description' => 'Worked well',
        ])->assertOk()->assertJsonPath('status', 1)->assertJsonPath('data.verified_purchase', false);

        // Public read (no token) returns the approved review and the average.
        $r = $this->getJson($this->url($this->slugA, 'products/' . $this->prodA . '/reviews'));
        $r->assertOk()->assertJsonPath('status', 1)->assertJsonCount(1, 'data.reviews')
            ->assertJsonPath('data.reviews.0.title', 'Great')->assertJsonPath('data.reviews.0.rating_no', 5);
        $this->assertEquals(5, $r->json('data.average_rating'));
    }

    public function test_review_validates_rating_range(): void
    {
        $this->bearer($this->alice)->postJson($this->url($this->slugA, 'products/' . $this->prodA . '/reviews'), [
            'rating_no' => 9, 'title' => 'x', 'description' => 'y',
        ])->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.code', 'validation');
    }

    public function test_review_for_another_stores_product_is_not_found(): void
    {
        $this->bearer($this->alice)->postJson($this->url($this->slugA, 'products/' . $this->prodB . '/reviews'), [
            'rating_no' => 4, 'title' => 'x', 'description' => 'y',
        ])->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.code', 'not_found');
    }
}
