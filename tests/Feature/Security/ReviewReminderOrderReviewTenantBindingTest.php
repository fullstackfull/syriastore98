<?php

namespace Tests\Feature\Security;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Security\EnablesWorkdoModules;

/**
 * `P01-B1` / `P01-B2` -- `POST order-review-store/{slug}/{order?}` TOOK ITS TENANT FROM THE BODY.
 * =================================================================================================
 *
 * FOUND BY FOLLOWING `ModuleStorefrontInputGuard`'s OWN CENSUS INTO THE MODULE IT DID NOT COVER.
 * That guard records this exact defect for `product_review.store` (ProductReview): *"an anonymous
 * visitor planted a review into ANY store (store_id from the body)"*. Its census covered
 * SpamPrevent and ProductReview. `ReviewReminder` declares the same shape and was never looked at:
 *
 *     Route::middleware(['web'])->group(function () {
 *         Route::post('order-review-store/{slug}/{order?}', [...,'orderReviewStore'])->name('orderreview.store');
 *     });
 *
 * and `ReviewReminderController::orderReviewStore()` writes
 *
 *     $orderReview->store_id = $request->store_id ?? 0;      // the BODY's tenant
 *     $orderId = Crypt::decrypt($order_id); $order = Order::find($orderId);   // no predicate
 *
 * `Order` is not in `config/tenancy.php`'s `scoped_models`, and `APP_KEY` is in this repository's
 * git history, so the ciphertext is forgeable -- neither limb narrows anything. The row then lands
 * on the named merchant's screen: `ReviewOrdersDataTable::query()` reads
 * `where('store_id', getCurrentStore())`.
 *
 * `ModuleRouteManifest` classifies this route `storefront`, and that table's own header says such
 * entries *"still write rows for an anonymous shopper, **bound to the slug's tenant**"*. It was not
 * bound to the slug's tenant. The classification's premise was false for this one route.
 *
 * WHAT THIS IS **NOT**, STATED SO THE FINDING IS NOT OVER-CLAIMED. `product_review.store`'s fix
 * also had to encode `description`, because `ProductReviewDataTable` prints it through
 * `rawColumns`. `ReviewOrdersDataTable` ALSO lists `description` in `rawColumns(...)` -- so the
 * analogy predicts stored script in the merchant origin -- and it is **wrong here**: the module
 * wraps the value in `e($description)` before building that cell, measured by reading the
 * `editColumn('description', ...)` closure. So there is no XSS limb on this route and none is
 * added; the defect is the cross-tenant WRITE alone.
 *
 * THE RESIDUAL, ALSO STATED: after this fix an anonymous caller holding a forged ciphertext can
 * still review an order *of the slug's own store* without owning it -- fake reviews inside one
 * tenant. That is precisely where `product_review.store` stands too (it requires no ownership
 * either), and matching the established precedent is deliberate: what closes here is the tenant
 * boundary, which is what `P01-B2` is about.
 *
 * NEVER A 401: the Flutter app force-logs-out on one. Every refusal is a 403 or a redirect.
 */
class ReviewReminderOrderReviewTenantBindingTest extends SecurityTestCase
{
    use EnablesWorkdoModules;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $failed = $this->enableWorkdoModules(['ReviewReminder']);

        $this->assertTrue(
            Route::has('orderreview.store'),
            'Premise: orderreview.store is not loaded, so this test reaches nothing. Failed migrations: ' . implode('; ', $failed)
        );
        $this->assertTrue(Schema::hasTable('order_reviews'), 'Premise: order_reviews was not migrated.');
    }

    /** @return array{0: User, 1: Store} */
    private function tenant(): array
    {
        $owner = $this->makeMerchant();

        return [$owner, $this->makeStore($owner)];
    }

    private function rowsFor(int $storeId): int
    {
        return (int) DB::table('order_reviews')->where('store_id', $storeId)->count();
    }

    private function postReview(string $slug, int $orderId, array $body = []): \Illuminate\Testing\TestResponse
    {
        return $this->post(
            '/order-review-store/' . $slug . '/' . Crypt::encrypt($orderId),
            array_merge([
                'name' => 'A Reviewer',
                'email_id' => 'reviewer@example.test',
                'rating' => '5',
                'description' => 'An ordinary review.',
            ], $body)
        );
    }

    public function test_the_body_cannot_name_another_stores_tenant_for_the_review_row(): void
    {
        [, $storeA] = $this->tenant();
        [, $storeB] = $this->tenant();

        $orderA = $this->makeOrder($storeA);

        // The attacker drives store A's own slug and order, and simply NAMES store B as the tenant.
        $response = $this->postReview($storeA->slug, (int) $orderA->id, ['store_id' => (string) $storeB->id]);

        $this->assertNotSame(401, $response->getStatusCode(), 'A 401 force-logs-out the Flutter app.');
        $this->assertSame(
            0,
            $this->rowsFor((int) $storeB->id),
            'A review row was written into store B, whose slug was never driven: the tenant came from the body.'
        );
    }

    public function test_an_order_belonging_to_another_store_is_refused_rather_than_reviewed_under_this_slug(): void
    {
        [, $storeA] = $this->tenant();
        [, $storeB] = $this->tenant();

        $orderB = $this->makeOrder($storeB);

        /*
         * `store_id` IS SENT, AND THAT IS WHAT MAKES THIS CASE MUTATION-SENSITIVE. Without it the
         * handler's own `?? 0` default put the row in store 0, so both assertions below read 0 and
         * the case passed with the guard REMOVED -- measured, with the route taken out of
         * ROUTE_NAMES. Sending the slug store's id is also what the module's own form posts, so
         * this is the real request shape rather than a contrivance.
         */
        $response = $this->postReview($storeA->slug, (int) $orderB->id, ['store_id' => (string) $storeA->id]);

        $this->assertNotSame(401, $response->getStatusCode(), 'A 401 force-logs-out the Flutter app.');
        $this->assertSame(0, $this->rowsFor((int) $storeA->id), "Store B's order was reviewed under store A's slug.");
        $this->assertSame(0, $this->rowsFor((int) $storeB->id), "Store B's order was reviewed through another store's slug.");
    }

    /**
     * THE POSITIVE TWIN, without which every assertion above passes on a route that refuses
     * everyone -- the failure mode CLAUDE.md names for one-sided tests.
     */
    public function test_the_emailed_review_link_still_works_for_an_anonymous_guest_of_the_slugs_store(): void
    {
        [, $store] = $this->tenant();
        $order = $this->makeOrder($store);

        $response = $this->postReview($store->slug, (int) $order->id);

        $this->assertNotSame(401, $response->getStatusCode(), 'A 401 force-logs-out the Flutter app.');
        $this->assertSame(
            1,
            $this->rowsFor((int) $store->id),
            'The legitimate anonymous review link no longer stores a review: the guard refuses the case it must admit.'
        );

        $row = DB::table('order_reviews')->where('store_id', $store->id)->first();
        $this->assertSame((int) $order->id, (int) $row->order_id, 'The stored review names another order.');
    }

    /**
     * AND THE TENANT IS DERIVED, NOT MERELY COMPARED. A guard that only refused a MISMATCHED
     * `store_id` would leave the column at the module's `?? 0` default when the body sends none,
     * so the row would land in no tenant at all and be invisible to every merchant screen.
     */
    public function test_a_review_posted_with_no_store_id_at_all_is_still_bound_to_the_slugs_store(): void
    {
        [, $store] = $this->tenant();
        $order = $this->makeOrder($store);

        $this->postReview($store->slug, (int) $order->id);

        $this->assertSame(0, (int) DB::table('order_reviews')->where('store_id', 0)->count(), 'The review was stored with store_id 0.');
        $this->assertSame(1, $this->rowsFor((int) $store->id), 'The review was not bound to the slug store.');
    }

    public function test_an_unknown_slug_stores_nothing(): void
    {
        [, $store] = $this->tenant();
        $order = $this->makeOrder($store);

        $response = $this->postReview('no-such-store-' . uniqid(), (int) $order->id);

        $this->assertNotSame(401, $response->getStatusCode(), 'A 401 force-logs-out the Flutter app.');
        $this->assertSame(0, (int) DB::table('order_reviews')->count(), 'A review was stored for a slug that names no store.');
    }
}
