<?php

namespace Tests\Feature\Security;

use App\Models\Product;
use App\Models\Testimonial;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;

/**
 * `P01-E1` — A REVIEW ROW OF ANOTHER STORE CANNOT MOVE THIS PRODUCT'S AVERAGE.
 * =================================================================================================
 *
 * `P01-E1`'s criterion is *"Product and variant ownership is checked on every reachable mutation"*,
 * and its open residual is the per-site classification of the 148 bare-key `Product` /
 * `ProductVariant` resolutions `BareKeyProductResolutionCensusTest` pins. Classified for the
 * MUTATING sites on 2026-12-13: five of the 148 reach a write and four are authorised where they
 * stand (two by `ProductController::update()`'s gate, one by `::store()` creating the row itself,
 * one by `WoocomProductController`'s explicit `store_id` refusal). `Testimonial::AvregeRating()`
 * was the fifth and the only one with no control of its own — it rested entirely on its callers.
 *
 * THE CALLERS ARE GUARDED AND THAT IS NOT THE SAME THING. `GAP-193` / `CUST-005` closed the six
 * `testimonials.product_id` writers with `App\Support\Commerce\ReviewTargetOwnership`, whose own
 * docblock records this method as the reason a mis-scoped row matters — *"a row naming a foreign
 * product is both SERVED on the victim's product page and, through `AvregeRating()`, a cross-tenant
 * WRITE to `products.average_rating`"*, measured at **5 -> 1**. A seventh writer that forgets to
 * call the shared predicate re-opens exactly that, and so does any historical row already in the
 * table.
 *
 * SO THE TEST DRIVES THE METHOD, NOT A WRITER. The forged row is created directly, which is what a
 * seventh writer or a legacy row looks like from here; no door has to be left open to measure it.
 * The two controls are what make it a control and not a mute: a genuine own-store review still moves
 * the average, and a NULL-`store_id` row (the column is nullable and legacy rows carry it) still
 * counts, because excluding those would change a displayed figure on real data.
 */
final class ReviewAverageIsScopedToTheProductsStoreTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** @return array{0: \App\Models\Store, 1: Product} */
    private function storeWithProduct(string $tag): array
    {
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant, ['slug' => $tag . '-' . $this->uniqueFixtureRef()]);

        $product = Product::forceCreate([
            'name' => 'Rated ' . $tag,
            'slug' => $tag . '-rated-' . $this->uniqueFixtureRef(),
            'price' => 50.00, 'product_stock' => 10, 'track_stock' => 1,
            'variant_product' => 0, 'stock_order_status' => 'not_allow',
            'store_id' => $store->id, 'created_by' => $merchant->id,
        ]);

        (new User)->flushCache();
        Cache::forget('admin_details');

        return [$store, $product];
    }

    /** Written through Eloquent, not `DB::table()`: `Testimonial` is `Cachable`, so a raw insert
     *  would leave the model layer serving the pre-insert set and the aggregation would read it.
     *
     *  `category_id` IS SET TO NULL EXPLICITLY. The column DEFAULTS TO 0 and carries a foreign key
     *  to `categories`, so leaving it out makes every insert fail with *"FOREIGN KEY constraint
     *  failed"* — which is how the first run of this file failed all four cases before it had
     *  measured anything. */
    private function review(?int $storeId, int $productId, int $rating): void
    {
        $t = new Testimonial();
        $t->product_id = $productId;
        $t->category_id = null;
        $t->rating_no = $rating;
        $t->title = 'r';
        $t->description = 'r';
        $t->status = 1;
        $t->store_id = $storeId;
        $t->save();
    }

    private function storedAverage(int $productId): ?string
    {
        $row = DB::table('products')->where('id', $productId)->first();

        return $row === null ? null : (string) $row->average_rating;
    }

    #[Test]
    public function test_another_stores_review_row_cannot_move_this_products_average(): void
    {
        [, $victim] = $this->storeWithProduct('e1-victim');
        [$attacker] = $this->storeWithProduct('e1-attacker');

        $this->review($victim->store_id, $victim->id, 5);
        $this->review($victim->store_id, $victim->id, 5);

        Testimonial::AvregeRating($victim->id);

        $this->assertSame('5', $this->storedAverage($victim->id),
            'premise: the own-store average was not written at all, so the forgery below would '
            . 'measure nothing.');

        /* A SEVENTH WRITER, or a historical row: store A's own review naming store B's product. */
        $this->review($attacker->id, $victim->id, 1);

        Testimonial::AvregeRating($victim->id);

        $this->assertSame('5', $this->storedAverage($victim->id),
            'a review row belonging to ANOTHER store moved this product\'s average_rating. That is '
            . 'GAP-193\'s measured 5 -> 1 reached through the aggregation rather than through a '
            . 'writer, and it is the mutation P01-E1\'s criterion names.');
    }

    #[Test]
    public function test_the_stores_own_review_still_moves_the_average(): void
    {
        [, $product] = $this->storeWithProduct('e1-own');

        $this->review($product->store_id, $product->id, 5);
        Testimonial::AvregeRating($product->id);
        $this->assertSame('5', $this->storedAverage($product->id));

        $this->review($product->store_id, $product->id, 1);
        Testimonial::AvregeRating($product->id);

        $this->assertSame('3', $this->storedAverage($product->id),
            'the store\'s OWN second review stopped counting, so the scope was tightened into a '
            . 'regression rather than a control.');
    }

    #[Test]
    public function test_a_legacy_row_with_no_store_id_still_counts(): void
    {
        [, $product] = $this->storeWithProduct('e1-legacy');

        $this->review(null, $product->id, 1);
        $this->review($product->store_id, $product->id, 5);

        Testimonial::AvregeRating($product->id);

        $this->assertSame('3', $this->storedAverage($product->id),
            'a NULL `store_id` row was excluded. The column is nullable and legacy rows carry it, '
            . 'so dropping them changes a displayed average on real data — only a row that '
            . 'provably belongs to another store may be dropped.');
    }

    #[Test]
    public function test_an_absent_product_is_nothing_to_do_rather_than_a_crash(): void
    {
        $missing = (int) (DB::table('products')->max('id') ?? 0) + 5000;

        $this->assertNull($this->storedAverage($missing),
            'premise: the id used for this case resolves to a real product row.');

        /* A REVIEW ROW NAMING A PRODUCT THAT IS NOT THERE IS A STATE THIS SCHEMA REALLY HOLDS:
           `testimonials.product_id` carries NO foreign key (the create migration declares one on
           `category_id` alone), so a deleted product leaves its reviews behind. That is the state
           the old method raised *"Attempt to write property on null"* on — it counted the rows
           first and dereferenced `Product::find()` only once `$user > 0`, so an id with NO reviews
           never reached it and a case seeded without this row passes against the unfixed code. */
        $this->review(null, $missing, 4);

        Testimonial::AvregeRating($missing);

        $this->assertNull($this->storedAverage($missing),
            'a product row appeared for an id that had none.');
    }
}
