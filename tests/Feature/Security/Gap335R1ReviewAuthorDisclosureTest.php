<?php

namespace Tests\Feature\Security;

use App\Models\Category;
use App\Models\Product;
use App\Models\Store;
use App\Models\Testimonial;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\ScansPhpMethods;
use Tests\Support\StripsSourceComments;

/**
 * GAP-335-R1 / `CUST-005` — THE PASSIVE HALF OF THE REVIEW-AUTHOR DISCLOSURE. NO ATTACKER.
 * =================================================================================================
 *
 * `GAP-335` closed the cross-tenant *write* primitive at the two admin-API doors and pinned this
 * residual as known-bad rather than fixing it
 * ({@see Gap335ReviewAuthorTenancyTest::test_a_panel_written_review_no_longer_discloses_the_platform_operator()},
 * which was that pin and is now this contract's own case in that file).
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT WAS MEASURED BEFORE THE FIX, WITH NO ATTACKER REQUEST AT ALL
 * -------------------------------------------------------------------------------------------------
 *
 * `2024_03_19_104643_add_user_id_column_in_testimonials_table.php` declares
 * `integer('user_id')->default(1)` and `TestimonialController::store()` never assigned the column,
 * so **every review a merchant published from their own panel carried `user_id = 1`** — the
 * PLATFORM OPERATOR's `users.id`. `Testimonial::UserData()` is `hasOne(User::class, 'id',
 * 'user_id')` over the platform-wide, unscoped operators-and-merchants table, and both storefront
 * product-detail doors emitted `UserData->email` as `data.product_Review[].user_email`.
 *
 * Measured on this tree before the change (one panel write, one ordinary read, nothing forged):
 *
 *     POST /testimonial  {title: 'PANEL ROW', username: 'A shopper', ...}
 *       -> DB::table('testimonials'): {"id":1,"title":"PANEL ROW", ... ,"user_id":1, ...}
 *     POST /api/<slug>/product-detail        {id: <product>}
 *     POST /api/<slug>/product-detail-guest  {id: <product>}
 *       -> both: {"title":"PANEL ROW","user_email":"g335r1-OPERATOR@example.test", ...}
 *
 * and for a row carrying a RIVAL MERCHANT's id (the legacy population `GAP-335` could no longer
 * create but could not remove either): `"user_email":"g335r1-RIVAL@example.test"`.
 *
 * -------------------------------------------------------------------------------------------------
 * THE DECISION THIS PINS (integrator, delegated product authority, 2026-12-14)
 * -------------------------------------------------------------------------------------------------
 *
 * **A review's `user_email` is disclosed ONLY when its author resolves to a user of that review's
 * own store. Otherwise the field is present and empty.** Both halves were wanted:
 *
 *   1. THE READER STOPS DISCLOSING — which is what covers the legacy rows that already carry
 *      `user_id = 1`, and is why no migration is needed or wanted here.
 *   2. THE PANEL WRITER STOPS CREATING THE BAD ROW — `TestimonialController::store()` assigns the
 *      column from the authenticated panel principal, never from request input.
 *
 * -------------------------------------------------------------------------------------------------
 * THE KEY STAYS, AND THE EMPTY VALUE IS `''` BECAUSE THAT IS WHAT THE FIELD ALREADY ANSWERED
 * -------------------------------------------------------------------------------------------------
 *
 * Both emitters already read `!empty($Review->UserData->email) ? $Review->UserData->email : ''`, so
 * an empty STRING is a value every existing client has always been able to receive — a removed key
 * or a `null` where a string was is a breaking change and neither is acceptable
 * ({@see self::test_the_key_is_present_and_a_string_for_every_review_at_both_doors()}).
 *
 * THE SHIPPED CLIENTS WERE READ, NOT ASSUMED. `StoreSyria_app98` (the admin Flutter app) contains
 * **no reference to `product_Review` or to a review `user_email` at all** — its only `user_email`
 * is `auth_controller.dart`'s own sign-in payload — so the admin app cannot regress on this field.
 * The web storefront's own review surface is `App\Support\Commerce\ProductReviews`, whose docblock
 * records that it NEVER resolves the author through `Testimonial::UserData()` for this very reason
 * (`front_end/common/product/reviews.blade.php` says the same), so the Blade side is untouched too.
 * The field's only consumer is therefore an unknown third-party client of the storefront API, which
 * is exactly the population a key-and-type-preserving empty value protects.
 *
 * -------------------------------------------------------------------------------------------------
 * ONE PREDICATE, CALLED — NOT A SECOND COPY
 * -------------------------------------------------------------------------------------------------
 *
 * `ReviewTargetOwnership::authorEmailFor()` is a SIBLING of the writer's `authorRefusalFor()` in the
 * same class and **calls it**, reading its `null` as permission to disclose. That is deliberate: the
 * class exists because six writers of `testimonials.product_id` each spelled the same predicate
 * inline and one of them drifted, so a reader with its own copy of *"is this user a user of this
 * store"* would be that defect again with a different column. The reader's mutation roster mutates
 * the WRITER's limbs and the reader's cases notice, which is only possible because there is one
 * copy ({@see tests/Support/bin/mutate-gap335r1-review-author-disclosure.py}, M3-M7).
 *
 * @see \App\Support\Commerce\ReviewTargetOwnership::authorEmailFor()
 * @see \Tests\Feature\Security\Gap335ReviewAuthorTenancyTest  the write primitive, closed first
 */
final class Gap335R1ReviewAuthorDisclosureTest extends SecurityTestCase
{
    use RefreshDatabase;
    use ScansPhpMethods;
    use StripsSourceComments;

    /** @return array{0: User, 1: Store, 2: Category, 3: Product} */
    private function tenantWithAProduct(string $tag): array
    {
        [$merchant, $store] = $this->makeTenant();

        $category = Category::forceCreate([
            'name' => $tag . '-cat', 'slug' => $tag . '-cat-' . uniqid(),
            'store_id' => $store->id,
        ]);

        $product = Product::forceCreate([
            'name' => $tag . '-product', 'slug' => $tag . '-' . uniqid(),
            'price' => 100.00, 'sale_price' => 100.00,
            'product_stock' => 10, 'track_stock' => 0, 'variant_product' => 0,
            'status' => 1, 'stock_status' => 'in_stock', 'category_id' => $category->id,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);

        return [User::find($merchant->id), $store, $category, $product];
    }

    /**
     * A review row written straight to the table, the way the legacy population exists.
     *
     * `forceCreate()` because `store_id` is not fillable, and `flushCache()` because `Testimonial`
     * is `Cachable` — CLAUDE.md §1.
     */
    private function review(?Store $store, Category $category, Product $product, array $extra = []): Testimonial
    {
        $row = Testimonial::forceCreate(array_merge([
            'category_id' => $category->id,
            'product_id' => $product->id,
            'rating_no' => 5,
            'title' => 'G335R1',
            'description' => 'G335R1 body',
            'status' => 1,
            'store_id' => $store?->id,
        ], $extra));

        (new Testimonial)->flushCache();

        return $row;
    }

    /** THE RAW ROW. `Testimonial` adds no tenant predicate and IS `Cachable` (CLAUDE.md §1). */
    private function rawRow(int $reviewId): string
    {
        return json_encode(DB::table('testimonials')->where('id', $reviewId)->first());
    }

    private function rawAuthor(int $reviewId): ?int
    {
        $row = DB::table('testimonials')->where('id', $reviewId)->first();

        return $row === null ? null : (int) $row->user_id;
    }

    /**
     * THE REAL RESPONSE, from BOTH doors, keyed by review title.
     *
     * Both are driven every time: they are two copies of the same loop in one file, which is the
     * drift this project has measured in this very family (`UpdateReview` was the sixth writer
     * that did not scope `product_id`). A fix applied to one and not the other reads as green.
     *
     * @return array<string, array<string, array<string, mixed>>>  door => title => review
     */
    private function reviewsFromBothDoors(User $actor, Store $store, Product $product): array
    {
        $token = $actor->createToken('g335r1-' . uniqid())->plainTextToken;
        $out = [];

        foreach (['product-detail', 'product-detail-guest'] as $door) {
            $read = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
                ->postJson('/api/' . $store->slug . '/' . $door, ['id' => $product->id]);

            $this->assertSame(200, $read->status(), $door . ': premise — the reader answered.');

            $rows = (array) data_get($read->json(), 'data.product_Review', []);

            $this->assertNotSame([], $rows, sprintf(
                '%s: premise — the reader returned at least one review. Body: %s',
                $door, $read->getContent()
            ));

            foreach ($rows as $row) {
                $out[$door][(string) ($row['title'] ?? '')] = (array) $row;
            }
        }

        return $out;
    }

    /*
    |--------------------------------------------------------------------------
    | 1 — the reader: an author outside the review's own store discloses nothing
    |--------------------------------------------------------------------------
    */

    /**
     * THE MEASURED DEFECT, INVERTED: a row carrying the column's own migration default of 1 — the
     * platform operator — discloses no address at either door.
     *
     * This is the legacy population, and it is the reason the READER is fixed and not only the
     * writer: every review every merchant has already published from the panel carries this value,
     * and no migration this row is allowed to write would change what the API serves for them.
     */
    public function test_a_review_carrying_the_operators_id_discloses_no_address(): void
    {
        $operator = $this->makePlatformAdmin(['email' => 'g335r1-operator@example.test']);
        $this->assertSame(1, (int) $operator->id, 'premise: the operator is user id 1.');

        [$merchant, $store, $category, $product] = $this->tenantWithAProduct('g335r1-default');

        $review = $this->review($store, $category, $product, [
            'title' => 'DEFAULT ONE', 'user_id' => 1,
        ]);

        $this->assertSame(1, $this->rawAuthor((int) $review->id),
            'premise: the row really carries the migration default. Raw: ' . $this->rawRow((int) $review->id));

        foreach ($this->reviewsFromBothDoors($merchant, $store, $product) as $door => $byTitle) {
            $this->assertSame('', $byTitle['DEFAULT ONE']['user_email'], sprintf(
                '%s: the platform operator is not a user of this merchant store, so the field must '
                . 'be present and EMPTY. Got: %s',
                $door, json_encode($byTitle['DEFAULT ONE'])
            ));
        }
    }

    /**
     * THE CROSS-TENANT HALF: a row naming a RIVAL MERCHANT discloses nothing either.
     *
     * `GAP-335` closed the door that could create this row; it could not remove the rows already
     * written, and `Testimonial` carries no tenant predicate, so the reader is what contains them.
     */
    public function test_a_review_naming_a_rival_merchant_discloses_no_address(): void
    {
        $this->makePlatformAdmin();

        [$merchant, $store, $category, $product] = $this->tenantWithAProduct('g335r1-cross');
        [$rival] = $this->tenantWithAProduct('g335r1-rival');

        $rival->email = 'g335r1-rival-account@example.test';
        $rival->save();
        $rival->flushCache();

        $review = $this->review($store, $category, $product, [
            'title' => 'RIVAL', 'user_id' => $rival->id,
        ]);

        $this->assertSame((int) $rival->id, $this->rawAuthor((int) $review->id),
            'premise: the row names the rival. Raw: ' . $this->rawRow((int) $review->id));

        foreach ($this->reviewsFromBothDoors($merchant, $store, $product) as $door => $byTitle) {
            $this->assertSame('', $byTitle['RIVAL']['user_email'], sprintf(
                '%s: a rival merchant\'s account address must not be served off this store\'s '
                . 'product page. Got: %s',
                $door, json_encode($byTitle['RIVAL'])
            ));
        }
    }

    /**
     * A ROW WHOSE AUTHOR NAMES NO `users` ROW AT ALL, and a row whose author is `0`.
     *
     * Both must be empty rather than a 500: `UserData` resolves nothing for either, so this case
     * also pins that the guard does not turn a missing relation into an error. `0` matters on its
     * own because `authorRefusalFor()` deliberately treats an empty author as *no refusal* for the
     * WRITER (an optional column), so the reader must refuse it on its own terms.
     */
    public function test_an_author_that_names_nobody_discloses_no_address(): void
    {
        $this->makePlatformAdmin();

        [$merchant, $store, $category, $product] = $this->tenantWithAProduct('g335r1-nobody');

        $this->review($store, $category, $product, ['title' => 'UNKNOWN', 'user_id' => 999999]);
        $this->review($store, $category, $product, ['title' => 'ZERO', 'user_id' => 0]);

        foreach ($this->reviewsFromBothDoors($merchant, $store, $product) as $door => $byTitle) {
            foreach (['UNKNOWN', 'ZERO'] as $title) {
                $this->assertSame('', $byTitle[$title]['user_email'], sprintf(
                    '%s / %s: an author that resolves to no user discloses nothing. Got: %s',
                    $door, $title, json_encode($byTitle[$title])
                ));
            }
        }
    }

    /**
     * A REVIEW WHOSE OWN STORE CANNOT BE READ DISCLOSES NOTHING — fail-closed.
     *
     * `testimonials.store_id` is NULLABLE and legacy rows carry NULL (`Testimonial::AvregeRating()`
     * records that measurement and includes them deliberately). A review that belongs to no
     * readable store roots no tenant, so no author can be inside it, and the author of such a row
     * is judged by nothing at all if the store is allowed to be absent.
     */
    public function test_a_review_whose_store_cannot_be_read_discloses_no_address(): void
    {
        $operator = $this->makePlatformAdmin(['email' => 'g335r1-operator-null@example.test']);

        [$merchant, $store, $category, $product] = $this->tenantWithAProduct('g335r1-nullstore');

        $this->review(null, $category, $product, ['title' => 'NO STORE', 'user_id' => $merchant->id]);
        $this->review(null, $category, $product, ['title' => 'NO STORE OPERATOR', 'user_id' => (int) $operator->id]);
        $this->review($store, $category, $product, ['title' => 'GONE STORE', 'user_id' => $merchant->id, 'store_id' => 987654]);

        foreach ($this->reviewsFromBothDoors($merchant, $store, $product) as $door => $byTitle) {
            foreach (['NO STORE', 'NO STORE OPERATOR', 'GONE STORE'] as $title) {
                $this->assertSame('', $byTitle[$title]['user_email'], sprintf(
                    '%s / %s: a review with no readable store discloses no address. Got: %s',
                    $door, $title, json_encode($byTitle[$title])
                ));
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | 2 — the controls: this is a NARROWING, not a removal
    |--------------------------------------------------------------------------
    */

    /**
     * THE CONTROL THAT KEEPS THIS HONEST. A review whose author IS a user of the review's own store
     * still discloses that address, at both doors — the store's own owner and their own staff.
     *
     * Without this case, blanking the field unconditionally would pass every case above, and the
     * decision is *"disclosed ONLY when the author resolves to a user of that review's own store"*,
     * not *"never disclosed"*.
     *
     * The staff limb is the one that exercises `UserPolicy::merchantTenantRoot()` rather than the
     * store-creator comparison: a staff row's `creatorId()` is the owning merchant, and
     * **`created_by = 1` is NOT a tenant** (CLAUDE.md §1), which is why the shared predicate asks
     * the policy rather than comparing `created_by` itself.
     */
    public function test_the_control_an_author_inside_the_reviews_own_store_is_still_disclosed(): void
    {
        $this->makePlatformAdmin();

        [$merchant, $store, $category, $product] = $this->tenantWithAProduct('g335r1-own');

        $merchant->email = 'g335r1-owner@example.test';
        $merchant->save();
        $merchant->flushCache();

        $staff = $this->makeStaff($merchant, ['email' => 'g335r1-staff@example.test']);

        $this->review($store, $category, $product, ['title' => 'OWNER', 'user_id' => $merchant->id]);
        $this->review($store, $category, $product, ['title' => 'STAFF', 'user_id' => $staff->id]);

        foreach ($this->reviewsFromBothDoors($merchant, $store, $product) as $door => $byTitle) {
            $this->assertSame('g335r1-owner@example.test', $byTitle['OWNER']['user_email'],
                $door . ': the store\'s own owner is a user of this store. Got: ' . json_encode($byTitle['OWNER']));

            $this->assertSame('g335r1-staff@example.test', $byTitle['STAFF']['user_email'],
                $door . ': the store\'s own staff member is a user of this store. Got: ' . json_encode($byTitle['STAFF']));
        }
    }

    /**
     * THE SECOND CONTROL, AND IT IS A LOCKOUT CONTROL RATHER THAN A DISCLOSURE ONE: **the platform
     * operator is not withheld from the reviews of the platform's OWN store.**
     *
     * `PermissionTableSeeder` creates that store with `created_by = 1`, and
     * `UserPolicy::merchantTenantRoot()` answers null for an operator BY DESIGN (an operator roots
     * no merchant tenant, which is CLAUDE.md §1's rule that `created_by = 1` is not a tenant). So
     * the shared predicate's tenant limb alone refuses the operator every author on their own
     * store, and the store-creator limb is what prevents that. For a MERCHANT store the two limbs
     * agree, which is why no merchant case can tell them apart.
     *
     * **ADDED BECAUSE THE MUTATION ROSTER SAID SO, NOT BECAUSE IT WAS DESIGNED IN** (`R7`,
     * 2026-12-14): dropping the store-creator limb left every reader case green — the owner of a
     * merchant store is admitted by the tenant limb too (`creatorId()` is their own id for a
     * type-`admin` row). The reader had no case on the one store where the limbs disagree, and
     * without this that limb could be deleted silently.
     */
    public function test_the_control_the_operator_is_not_withheld_on_the_platforms_own_store(): void
    {
        $operator = $this->makePlatformAdmin(['email' => 'g335r1-operator-own-store@example.test']);

        /* The platform's OWN store: `created_by` is the operator, as the real seeder creates it. */
        $store = $this->makeStore($operator);

        $category = Category::forceCreate([
            'name' => 'g335r1-platform-cat', 'slug' => 'g335r1-platform-cat-' . uniqid(),
            'store_id' => $store->id,
        ]);

        $product = Product::forceCreate([
            'name' => 'g335r1-platform-product', 'slug' => 'g335r1-platform-' . uniqid(),
            'price' => 100.00, 'sale_price' => 100.00,
            'product_stock' => 10, 'track_stock' => 0, 'variant_product' => 0,
            'status' => 1, 'stock_status' => 'in_stock', 'category_id' => $category->id,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);

        $this->assertNull(\App\Policies\UserPolicy::merchantTenantRoot(User::find($operator->id)),
            'premise: the operator roots no MERCHANT tenant, so the tenant limb cannot admit them '
            . 'and this case really measures the store-creator limb.');

        $this->review($store, $category, $product, [
            'title' => 'PLATFORM OWN', 'user_id' => (int) $operator->id,
        ]);

        foreach ($this->reviewsFromBothDoors($operator, $store, $product) as $door => $byTitle) {
            $this->assertSame('g335r1-operator-own-store@example.test', $byTitle['PLATFORM OWN']['user_email'],
                $door . ': the operator IS the creator of this store, so withholding their address '
                . 'here would be a lockout and not a narrowing. Got: '
                . json_encode($byTitle['PLATFORM OWN']));
        }
    }

    /**
     * LEGACY API COMPATIBILITY, ASSERTED AS ITS OWN CASE RATHER THAN INFERRED.
     *
     * The key must be PRESENT on every review and its type must still be `string`. A removed key or
     * a `null` where a string was is a breaking change for any client of the storefront API, and
     * `ApiResponser` gives no schema a client could have validated against instead.
     */
    public function test_the_key_is_present_and_a_string_for_every_review_at_both_doors(): void
    {
        $operator = $this->makePlatformAdmin(['email' => 'g335r1-operator-shape@example.test']);

        [$merchant, $store, $category, $product] = $this->tenantWithAProduct('g335r1-shape');

        $this->review($store, $category, $product, ['title' => 'REFUSED', 'user_id' => (int) $operator->id]);
        $this->review($store, $category, $product, ['title' => 'ADMITTED', 'user_id' => $merchant->id]);

        foreach ($this->reviewsFromBothDoors($merchant, $store, $product) as $door => $byTitle) {
            foreach (['REFUSED', 'ADMITTED'] as $title) {
                $this->assertArrayHasKey('user_email', $byTitle[$title], sprintf(
                    '%s / %s: the key must still be there — a removed key is a breaking change. Got: %s',
                    $door, $title, json_encode($byTitle[$title])
                ));

                $this->assertIsString($byTitle[$title]['user_email'], sprintf(
                    '%s / %s: the type must still be string, never null. Got: %s',
                    $door, $title, json_encode($byTitle[$title])
                ));
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | 3 — the writer: the panel stops creating the bad row
    |--------------------------------------------------------------------------
    */

    /**
     * THE PANEL WRITER ASSIGNS THE AUTHENTICATED PRINCIPAL, AND THE RAW ROW SAYS SO.
     *
     * Measured through the real route, not through the model: `POST /testimonial` as a merchant
     * with `Create Testimonial`, then `DB::table('testimonials')`.
     */
    public function test_the_panel_writer_assigns_the_authenticated_principal(): void
    {
        $operator = $this->makePlatformAdmin(['email' => 'g335r1-operator-writer@example.test']);
        $this->assertSame(1, (int) $operator->id, 'premise: the operator is user id 1.');

        [$merchant, $store, $category, $product] = $this->tenantWithAProduct('g335r1-writer');
        $this->grantPermission($merchant, 'Create Testimonial');
        $merchant->flushCache();

        $this->actingAs($merchant)->post('/testimonial', [
            'category_id' => $category->id,
            'product_id' => $product->id,
            'rating_no' => 5,
            'title' => 'PANEL PRINCIPAL',
            'description' => 'Written from the merchant panel.',
            'username' => 'A shopper',
            'status' => 1,
        ]);

        $written = DB::table('testimonials')->where('title', 'PANEL PRINCIPAL')->first();

        $this->assertNotNull($written, sprintf(
            'premise: the panel write landed. Flashed: %s', var_export(session('error'), true)
        ));

        $this->assertSame((int) $merchant->id, (int) $written->user_id, sprintf(
            'the panel writer must assign the column from the authenticated principal rather than '
            . 'letting the migration default of 1 — the PLATFORM OPERATOR — stand. Raw: %s',
            json_encode($written)
        ));

        $this->assertNotSame(1, (int) $written->user_id,
            'and 1 in particular is the value the whole of GAP-335-R1 is about.');
    }

    /**
     * THE COLUMN IS NEVER TAKEN FROM REQUEST INPUT, which is the rule this project states for every
     * id a handler writes — and the reason the two admin-API doors needed a guard at all.
     *
     * A `user_id` posted in the panel form body names a RIVAL MERCHANT here, so a writer that read
     * input would both store a foreign id AND (the reader being fixed) hide the fact by blanking
     * the address. The raw row is what settles it.
     */
    public function test_the_panel_writer_ignores_a_user_id_in_request_input(): void
    {
        $this->makePlatformAdmin();

        [$merchant, $store, $category, $product] = $this->tenantWithAProduct('g335r1-input');
        [$rival] = $this->tenantWithAProduct('g335r1-input-rival');

        $this->grantPermission($merchant, 'Create Testimonial');
        $merchant->flushCache();

        $this->actingAs($merchant)->post('/testimonial', [
            'category_id' => $category->id,
            'product_id' => $product->id,
            'rating_no' => 5,
            'title' => 'POSTED AUTHOR',
            'description' => 'Written from the merchant panel.',
            'status' => 1,
            'user_id' => $rival->id,
        ]);

        $written = DB::table('testimonials')->where('title', 'POSTED AUTHOR')->first();

        $this->assertNotNull($written, sprintf(
            'premise: the panel write landed. Flashed: %s', var_export(session('error'), true)
        ));

        $this->assertSame((int) $merchant->id, (int) $written->user_id, sprintf(
            'the posted `user_id` must be ignored entirely: the column is derived from the '
            . 'authenticated principal. Posted %d, raw row: %s',
            (int) $rival->id, json_encode($written)
        ));
    }

    /**
     * A STAFF MEMBER'S OWN PANEL WRITE RECORDS THE STAFF MEMBER, and the reader still discloses it:
     * they are a user of that store through `UserPolicy::merchantTenantRoot()`.
     *
     * This is the case that says the writer stores `Auth::id()` and not the tenant root — the two
     * are the same value for an owner and differ for staff, so an owner-only case cannot tell them
     * apart.
     */
    public function test_a_staff_members_panel_write_records_that_staff_member(): void
    {
        $this->makePlatformAdmin();

        [$merchant, $store, $category, $product] = $this->tenantWithAProduct('g335r1-staffwrite');

        $staff = $this->makeStaff($merchant, ['email' => 'g335r1-staff-writer@example.test']);
        $this->grantPermission($staff, 'Create Testimonial');
        $staff->flushCache();

        $this->actingAs($staff)->post('/testimonial', [
            'category_id' => $category->id,
            'product_id' => $product->id,
            'rating_no' => 5,
            'title' => 'STAFF WRITE',
            'description' => 'Written from the merchant panel by staff.',
            'status' => 1,
        ]);

        $written = DB::table('testimonials')->where('title', 'STAFF WRITE')->first();

        $this->assertNotNull($written, sprintf(
            'premise: the staff write landed. Flashed: %s', var_export(session('error'), true)
        ));

        $this->assertSame((int) $staff->id, (int) $written->user_id, sprintf(
            'the row records the principal who wrote it, not the tenant root. Raw: %s',
            json_encode($written)
        ));

        foreach ($this->reviewsFromBothDoors($merchant, $store, $product) as $door => $byTitle) {
            $this->assertSame('g335r1-staff-writer@example.test', $byTitle['STAFF WRITE']['user_email'],
                $door . ': and the staff member IS a user of this store. Got: '
                . json_encode($byTitle['STAFF WRITE']));
        }
    }

    /*
    |--------------------------------------------------------------------------
    | 4 — the census that bounds the reader half
    |--------------------------------------------------------------------------
    */

    /**
     * EVERY SITE THAT CAN PUT A REVIEW AUTHOR'S `users` ROW INTO A RESPONSE, BY SAFE SET.
     * ---------------------------------------------------------------------------------------------
     * CLAUDE.md §3: *"when a census hunts for something dangerous, enumerate the SAFE set"* — a list
     * of dangerous spellings is always short by the one nobody thought of, and this subject has
     * three spellings, not one:
     *
     *     $review->UserData->email          a property read
     *     ->with('UserData:id,name')         an eager load with an explicit column list
     *     ->with('UserData')                 a BARE eager load, which carries every users column —
     *                                        including `email` and `password` — into anything that
     *                                        serialises the row, and which no `->email` grep sees
     *
     * So the safe set is every first-party file that names the `Testimonial` model or the
     * `testimonials` table at all (the same safe set `Gap335ReviewAuthorTenancyTest`'s writer census
     * uses, and for the same reason: this column is read in a file called `DashboardController`),
     * comments stripped with the tokenizer, and the census then collects ALL THREE shapes from it.
     * Anything not in the declared map fails — a new spelling is caught by default.
     *
     * THE CLAIM: no first-party site reads an address off the review-author relation. The only
     * address a review can disclose comes through `ReviewTargetOwnership::authorEmailFor()`.
     */
    public function test_no_first_party_site_reads_an_address_off_the_review_author_relation(): void
    {
        $found = [];

        foreach ($this->filesNamingTheReviewTable() as $relative => $code) {
            $hits = [];

            if (preg_match_all('/->\s*UserData\s*(?:\?)?->\s*(\w+)/', $code, $m)) {
                foreach ($m[1] as $property) {
                    $hits[] = 'property:' . $property;
                }
            }

            if (preg_match_all('/[\'"]UserData:([^\'"]*)[\'"]/', $code, $m)) {
                foreach ($m[1] as $columns) {
                    $hits[] = 'eager:' . $columns;
                }
            }

            if (preg_match_all('/[\'"]UserData[\'"]/', $code, $m)) {
                foreach ($m[0] as $bare) {
                    $hits[] = 'eager:*';
                }
            }

            if ($hits !== []) {
                $hits = array_values(array_unique($hits));
                sort($hits);
                $found[$relative] = $hits;
            }
        }

        ksort($found);

        /* Declared in `ksort()` order, so a disagreement reads as a value diff and not as a reorder. */
        $this->assertSame([
            /*
             * The two storefront emitters keep the author's NAME and IMAGE (the named residual) and
             * `landingpage()`'s eager load names its columns, so none of these three can carry an
             * address. `user_email` itself is no longer a relation read at all — it is the guard
             * call, which `test_both_product_detail_doors_route_the_address_through_the_shared_predicate()`
             * pins per method.
             */
            'app/Http/Controllers/Api/ApiController.php' => [
                'eager:id,profile_image,name',
                'property:name',
                'property:profile_image',
            ],
            /*
             * THE ONE ADDRESS READ IN THE WHOLE OF THE FIRST PARTY, and it is inside the guard:
             * `authorEmailFor()` reaches the relation only after the shared predicate has admitted
             * the author. Declaring it here rather than excluding the guard's own file is the point
             * — if the read ever moves out of the guard, this census says so.
             */
            'app/Support/Commerce/ReviewTargetOwnership.php' => [
                'property:email',
            ],
        ], $found, <<<'WHY'
            A SITE THAT CAN PUT THE REVIEW AUTHOR'S `users` ROW INTO A RESPONSE HAS APPEARED OR MOVED.

            `Testimonial::UserData()` is `hasOne(User::class, 'id', 'user_id')` over the
            platform-wide, UNSCOPED operators-and-merchants table, and `testimonials.user_id` holds
            ids from two different tables depending on which writer created the row, so a read off
            that relation is not an author — it is whichever `users` row shares an integer with one.

            If this is a new EMAIL read, route it through
            `App\Support\Commerce\ReviewTargetOwnership::authorEmailFor()` instead; it answers `''`
            for an author outside the review's own store and the address otherwise.

            If this is a new BARE eager load (`eager:*`), it carries every `users` column into
            anything that serialises the row. Name the columns.

            If it is a new name or image read, it is the RESIDUAL this row did not close — see
            `test_the_authors_name_is_still_disclosed_and_that_is_the_named_residual()` — and it
            needs the owner decision that case records, not a silent addition.
            WHY);
    }

    /**
     * AND THE TWO EMITTERS REALLY CALL THE PREDICATE, asked per METHOD rather than per file.
     *
     * A file-level count cannot tell *"both emitters ask"* from *"one emitter asks twice"*, and
     * these two methods are two copies of one loop — the exact shape in which `UpdateReview` became
     * the sixth writer of `product_id` that did not scope it. Keyed on the method name, never on a
     * line (CLAUDE.md §3).
     */
    public function test_both_product_detail_doors_route_the_address_through_the_shared_predicate(): void
    {
        $emitters = [];

        foreach ($this->methodsIn('app/Http/Controllers/Api/ApiController.php') as $method) {
            if (! str_contains($method['body'], "'user_email'")) {
                continue;
            }

            $emitters[$method['name']] = [
                'user_email keys' => substr_count($method['body'], "'user_email'"),
                'authorEmailFor calls' => substr_count($method['body'], 'ReviewTargetOwnership::authorEmailFor('),
            ];
        }

        ksort($emitters);

        $this->assertSame([
            'product_detail' => ['user_email keys' => 1, 'authorEmailFor calls' => 1],
            'product_detail_guest' => ['user_email keys' => 1, 'authorEmailFor calls' => 1],
        ], $emitters,
            'every `user_email` a review surface emits must come from '
            . '`ReviewTargetOwnership::authorEmailFor()`, and both doors must still ask. A door '
            . 'that stops asking is invisible to every behavioural case that drives the other one.');
    }

    /**
     * THE PANEL WRITER'S OWN SHAPE, asked of the method rather than of the row it happened to write.
     *
     * A behavioural case cannot tell *"derived from the principal"* from *"read from input that
     * happened to equal the principal"*, and the shipped panel form posts no `user_id` at all, so
     * the input case above is only as strong as the fixture that posts one. This is the structural
     * half: inside `store()`, the column is assigned exactly once and `$request` is nowhere near it.
     */
    public function test_the_panel_writer_derives_the_column_from_auth_and_never_from_the_request(): void
    {
        $bodies = [];

        foreach ($this->methodsIn('app/Http/Controllers/TestimonialController.php') as $method) {
            if (str_contains($method['body'], '->user_id')) {
                $bodies[$method['name']] = $method['body'];
            }
        }

        $this->assertSame(['store'], array_keys($bodies),
            'the panel writers that assign `testimonials.user_id`. `update()` deliberately does not '
            . '— a legacy row keeps whatever it carries and the READER contains it, which is why '
            . 'half 1 of this decision exists. If `update()` starts assigning it, it needs its own '
            . 'case here.');

        $this->assertSame(1, substr_count($bodies['store'], '->user_id'),
            'assigned exactly once in `store()`.');

        $this->assertMatchesRegularExpression(
            '/\$Testimonial->user_id\s*=\s*\(int\)\s*(\\\\?Auth::id\(\)|auth\(\)->id\(\))/',
            $bodies['store'],
            'the column must be derived from the authenticated panel principal. Body: ' . $bodies['store']
        );

        foreach (['$request->user_id', "input('user_id')", "'user_id'"] as $fromInput) {
            $this->assertStringNotContainsString($fromInput, $bodies['store'], sprintf(
                '`store()` must not read `user_id` from request input at all (%s). CLAUDE.md §1: a '
                . 'predicate built from caller-supplied input is not a check.',
                $fromInput
            ));
        }
    }

    /*
    |--------------------------------------------------------------------------
    | 5 — what this row does NOT close, pinned so it cannot go stale
    |--------------------------------------------------------------------------
    */

    /**
     * **THE NAMED RESIDUAL: the author's NAME and PROFILE IMAGE are still served off the same
     * relation, and this row narrowed the ADDRESS only.**
     *
     * The decision this implements names `user_email`, so `user_name` and `user_image` are left
     * exactly as they were and the fact is pinned rather than left to be noticed. Measured here:
     * a review carrying the operator's id still answers the operator's `users.name`.
     *
     * It is a strictly smaller disclosure than the one that was closed — an account address is what
     * `GAP-233`'s own block calls *"directly useful against a panel login whose registration is
     * open"*, and a display name is not — but it is the same relation and the same rows, so it is
     * one line of code away whenever the owner decides. **Do not relax this case: invert it.**
     *
     * `landingpage()` is the third surface and is already narrower than both: it eager-loads
     * `UserData:id,profile_image,name`, so it cannot carry an address at all, and the census above
     * pins that column list.
     */
    public function test_the_authors_name_is_still_disclosed_and_that_is_the_named_residual(): void
    {
        $operator = $this->makePlatformAdmin([
            'email' => 'g335r1-operator-residual@example.test',
            'name' => 'G335R1 Platform Operator',
        ]);

        [$merchant, $store, $category, $product] = $this->tenantWithAProduct('g335r1-residual');

        $this->review($store, $category, $product, ['title' => 'RESIDUAL', 'user_id' => (int) $operator->id]);

        foreach ($this->reviewsFromBothDoors($merchant, $store, $product) as $door => $byTitle) {
            $this->assertSame('', $byTitle['RESIDUAL']['user_email'],
                $door . ': the address is closed.');

            $this->assertSame('G335R1 Platform Operator', $byTitle['RESIDUAL']['user_name'], sprintf(
                '%s: STILL OPEN BY DESIGN — the decision implemented here names `user_email`, so the '
                . 'author NAME off the same unscoped relation is unchanged and is reported rather '
                . 'than fixed. If an owner decision narrows it, INVERT this case; do not relax it. '
                . 'Got: %s',
                $door, json_encode($byTitle['RESIDUAL'])
            ));
        }
    }

    /**
     * THE SAFE SET ITSELF, SANITY-CHECKED. A census whose walk collapses reads exactly like one
     * that looked and found nothing (CLAUDE.md §3), so the file set is asserted to contain the
     * files this row actually read.
     *
     * @return array<string, string>  repository-relative path => comment-stripped source
     */
    private function filesNamingTheReviewTable(): array
    {
        $root = dirname(__DIR__, 3);
        $set = [];

        foreach (['app', 'packages', 'routes', 'resources/views'] as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir));

            foreach ($it as $file) {
                if (! $file->isFile()) {
                    continue;
                }

                $path = $file->getPathname();

                if (! str_ends_with($path, '.php')) {
                    continue;
                }

                /*
                 * A RAW PRE-FILTER, SAFE IN ONLY ONE DIRECTION — which is why it is a pre-filter
                 * and not the census. Reading the raw bytes can only ADD a candidate (a file that
                 * names the model in a comment); it cannot drop one that really reads the relation,
                 * because a read is code. The stripped read below is what the claim rests on.
                 *
                 * It is also what keeps the walk alive: `sourceWithoutComments()` refuses a file it
                 * strips to nothing (a stripper that eats the file makes every absence assertion a
                 * free pass), and `packages/workdo/LandingPage/.../packagedetails/create.blade.php`
                 * is exactly that — measured here, as a red run, before this filter was added.
                 */
                $raw = (string) file_get_contents($path);

                if (! preg_match('/\bTestimonial\b|[\'"]testimonials[\'"]/', $raw)) {
                    continue;
                }

                $relative = ltrim(str_replace($root, '', $path), '/');
                $code = $this->sourceWithoutComments($relative);

                if (! preg_match('/\bTestimonial\b|[\'"]testimonials[\'"]/', $code)) {
                    continue;
                }

                $set[$relative] = $code;
            }
        }

        ksort($set);

        $this->assertNotSame([], $set, 'the census walk collapsed.');

        foreach ([
            'app/Models/Testimonial.php',
            'app/Http/Controllers/Api/ApiController.php',
            'app/Http/Controllers/Api/DashboardController.php',
            'app/Http/Controllers/TestimonialController.php',
            'app/Support/Commerce/ProductReviews.php',
            'app/Support/Commerce/ReviewTargetOwnership.php',
        ] as $known) {
            $this->assertArrayHasKey($known, $set,
                'the safe set must contain the files this row read: ' . $known);
        }

        return $set;
    }
}
