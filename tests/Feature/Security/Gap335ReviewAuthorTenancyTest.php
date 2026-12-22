<?php

namespace Tests\Feature\Security;

use App\Models\Category;
use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\Product;
use App\Models\Store;
use App\Models\Testimonial;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Support\StripsSourceComments;

/**
 * GAP-335 / `CUST-005` — `testimonials.user_id` WAS AN UNSCOPED CROSS-TENANT PII READ PRIMITIVE.
 * =================================================================================================
 *
 * Raised by the independent review of the `GAP-313` shared-predicate fix, and pinned as a
 * known-bad by `Gap193ReviewPurchaseGateAndTenancyTest` with the instruction *"INVERT this case
 * when that decision lands; do not relax it."* This is that decision, and that case is inverted.
 *
 * -------------------------------------------------------------------------------------------------
 * THE PRIMITIVE, MEASURED ON THIS TREE BEFORE THE FIX
 * -------------------------------------------------------------------------------------------------
 *
 * One principal, two ordinary requests, entirely inside the attacker's own tenant:
 *
 *     POST api/admin/updatereview  {store_id: <own>, id: <own review>, user_id: <any users.id>}
 *     POST api/<own slug>/product-detail {id: <own product>}
 *       -> data.product_Review[].user_email == that user's `users.email`
 *
 * Nothing was in the way and nothing was missing by oversight: tenancy admits the caller (own
 * store, own row), `callerMayActInStore(['Edit Testimonial'])` admits the store owner outright,
 * `ReviewTargetOwnership::refusalFor()` closed `product_id` and `category_id` and does not look at
 * `user_id`, and no validator gave the column an `exists:` rule. `Testimonial::UserData()` is
 * `hasOne(User::class, 'id', 'user_id')` — the platform-wide, **unscoped** operators-and-merchants
 * table — and `Api\ApiController::product_detail()` emits it as `user_email`.
 *
 * Measured both ways here: the operator's address (`user_id: 1`, which is also the column's own
 * migration default) and a RIVAL MERCHANT's address, which is the cross-tenant half.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE PREDICATE IS A DECISION AND NOT A COPY, AND WHAT THE DECISION IS
 * -------------------------------------------------------------------------------------------------
 *
 * `ReviewTargetOwnership`'s own docblock, `AddReview`'s block and the gap row all say the same
 * thing: the column holds ids from **two different tables** depending on which writer created the
 * row, so `refusalFor()` was deliberately NOT widened to it — a `users` predicate would be wrong
 * for half the rows and a `customers` predicate wrong for the other half.
 *
 * So the column was censused by WRITER rather than by name (see the first case below), and the
 * census is bounded: of the four writers of `testimonials.user_id`, **two take it from request
 * input and both are admin-API doors**, where it is a `users` id; the two storefront writers assign
 * `$customer->id` from the authenticated principal; and the two merchant-panel writers never assign
 * it at all (they write `username`, and the column keeps its migration default). The decision is
 * therefore scoped to the one writer family that has one to make, which is what
 * `ReviewTargetOwnership::authorRefusalFor()` is and why it is a SEPARATE entry point beside
 * `refusalFor()` rather than a third candidate inside it.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT WAS **NOT** CLOSED HERE, MEASURED AND REPORTED RATHER THAN LEFT TO BE NOTICED — AND CLOSED SINCE
 * -------------------------------------------------------------------------------------------------
 *
 * **CLOSED 2026-12-14 BY `GAP-335-R1`, AND THE HEADING ABOVE IS KEPT BECAUSE THE RESIDUAL WAS
 * REAL FOR THREE WEEKS.** `2024_03_19_104643_add_user_id_column_in_testimonials_table.php` declares
 * `integer('user_id')->default(1)` and `TestimonialController::store()` assigned nothing, so
 * **every merchant-panel review carried `user_id = 1`** and `product_detail()` served the platform
 * operator's address for it with no attack at all — a passive exposure of the same read primitive,
 * which this row reported rather than fixed because it needed a product decision. That decision
 * landed: a review's `user_email` is disclosed only when its author resolves to a user of that
 * review's own store, the panel writer derives the column from the authenticated principal, and NO
 * migration was written — the reader is what covers the rows already carrying 1.
 * {@see self::test_a_panel_written_review_no_longer_discloses_the_platform_operator()} is the
 * inverted pin and {@see \Tests\Feature\Security\Gap335R1ReviewAuthorDisclosureTest} the contract.
 *
 * WHAT IS STILL OPEN, in the same spirit: the author's NAME and PROFILE IMAGE come off the same
 * unscoped relation and the decision named `user_email` only. Pinned, not hidden —
 * `Gap335R1ReviewAuthorDisclosureTest::test_the_authors_name_is_still_disclosed_and_that_is_the_named_residual()`.
 *
 * @see \App\Support\Commerce\ReviewTargetOwnership::authorRefusalFor()
 * @see \Tests\Feature\Security\Gap193ReviewPurchaseGateAndTenancyTest  the case this inverts
 */
final class Gap335ReviewAuthorTenancyTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    /** The one refusal this guard gives. Keyed on by every negative case, per CLAUDE.md §1. */
    private function refusal(): string
    {
        return __('The selected reviewer is not a user of this store.');
    }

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

    private function review(Store $store, ?Category $category, ?Product $product, array $extra = []): Testimonial
    {
        $row = Testimonial::forceCreate(array_merge([
            'category_id' => $category?->id,
            'product_id' => $product?->id,
            'rating_no' => 5,
            'title' => 'G335',
            'description' => 'G335 body',
            'status' => 1,
            'store_id' => $store->id,
            'user_id' => 999999,
        ], $extra));

        (new Testimonial)->flushCache();

        return $row;
    }

    private function permit(User $user, array $names): void
    {
        foreach ($names as $name) {
            $this->grantPermission($user, $name);
        }
        $user->flushCache();
    }

    private function asMerchant(User $merchant, string $path, array $body)
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $merchant->createToken('g335')->plainTextToken])
            ->postJson($path, $body);
    }

    /**
     * THE RAW ROW. `Testimonial` is `Cachable` and the fixtures here raw-write nothing, but an
     * Eloquent read can still serve a mutated in-memory instance, which has produced a false
     * reproduction in this project before (CLAUDE.md §1, "Assert through `DB::table()`").
     */
    private function rawAuthor(int $reviewId): ?int
    {
        $row = DB::table('testimonials')->where('id', $reviewId)->first();

        return $row === null ? null : (int) $row->user_id;
    }

    private function rawRow(int $reviewId): string
    {
        return json_encode(DB::table('testimonials')->where('id', $reviewId)->first());
    }

    /** Every `user_email` the storefront reader hands back for this product. */
    private function emailsOnProductDetail(User $actor, Store $store, Product $product): array
    {
        $read = $this->withHeaders(['Authorization' => 'Bearer ' . $actor->createToken('g335-read')->plainTextToken])
            ->postJson('/api/' . $store->slug . '/product-detail', ['id' => $product->id]);

        $this->assertSame(200, $read->status(), 'premise: the storefront reader answered.');

        return array_values(array_filter(array_column(
            (array) data_get($read->json(), 'data.product_Review', []), 'user_email'
        )));
    }

    /*
    |--------------------------------------------------------------------------
    | 0 — the census that bounds the decision
    |--------------------------------------------------------------------------
    */

    /**
     * THE WRITER CENSUS, KEYED ON THE TABLE AND NOT ON THE WORD "REVIEW".
     *
     * A list of files whose names contain "review" is a dangerous-spellings list wearing a
     * safe-set costume (CLAUDE.md §3), and this very column is written in a file called
     * `DashboardController`. So the safe set here is *"a first-party PHP file that names the
     * `Testimonial` model or the `testimonials` table at all"*, comments stripped with the
     * tokenizer, and every `user_id` assignment inside that set is then read.
     *
     * The claim this pins is the one the fix rests on: **exactly two writers take the column from
     * request input, and both are the admin-API doors guarded below.** If a seventh writer appears,
     * this fails and somebody reads it.
     */
    public function test_exactly_two_writers_take_the_author_column_from_request_input(): void
    {
        $assignments = [];

        foreach ([base_path('app'), base_path('packages')] as $root) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));

            foreach ($it as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                /*
                 * A RAW PRE-FILTER, and it is safe in only one direction — which is why it is a
                 * pre-filter and not the census. Reading the raw bytes can only ADD a candidate
                 * (a file that names the model in a comment); it cannot drop one that really
                 * assigns the column, because an assignment is code. The stripped read below is
                 * what the claim rests on.
                 */
                $raw = (string) file_get_contents($file->getPathname());

                if (! preg_match('/\bTestimonial\b|[\'"]testimonials[\'"]/', $raw)) {
                    continue;
                }

                $source = $this->sourceWithoutComments($file->getPathname());

                /* The safe set: files that touch this table at all, comments stripped. */
                if (! preg_match('/\bTestimonial\b|[\'"]testimonials[\'"]/', $source)) {
                    continue;
                }

                foreach (explode("\n", $source) as $line) {
                    if (preg_match('/->\s*user_id\s*=\s*(.+);/', $line, $m)) {
                        $assignments[] = trim($m[1]);
                    }
                }
            }
        }

        sort($assignments);

        $this->assertSame(
            [
                '$c->id',                 // Api\V1\WishlistReviewController::addReview() -> customers.id, AUTH (Phase 07)
                '$customer->id',          // Api\ApiController::product_rating()  -> customers.id
                '$customer->id',          // Api\ApiController::add_review()      -> customers.id
                '$request->user_id',      // Api\DashboardController::AddReview()    -> users.id, GUARDED
                '$request->user_id',      // Api\DashboardController::UpdateReview() -> users.id, GUARDED
                '(int) \\Auth::id()',      // TestimonialController::store()       -> users.id, GAP-335-R1
            ],
            $assignments,
            'the writer census that bounds GAP-335 has moved. TWO writers still take the author '
            . 'from REQUEST INPUT and both are the admin-API doors guarded below — that is the '
            . 'claim this case exists for and it is unchanged. The fifth entry arrived with '
            . '`GAP-335-R1`: the merchant-panel writer used to assign NOTHING and the column kept '
            . 'its migration default of 1, the PLATFORM OPERATOR, which the storefront reader then '
            . 'published as `user_email` with no attack at all. It now derives the column from the '
            . 'authenticated panel principal, so it is a writer that takes it from AUTH and the '
            . 'input count is still two. The sixth entry (`$c->id`) arrived with Phase 07 '
            . '(Amendment 04, Stream A): the api/v1 White-Label review writer, '
            . 'Api\\V1\\WishlistReviewController::addReview(), takes its author from the '
            . '`v1.customer`-resolved Customer principal (`$c = $this->customer($request)`), NEVER from '
            . 'request input, so the REQUEST-INPUT count is still exactly two. A new spelling here '
            . 'is a writer whose per-writer decision nobody has taken. Seen: ' . json_encode($assignments)
        );
    }

    /**
     * REACHABILITY, so the census above cannot pass vacuously on a rename (skill §7).
     */
    public function test_the_guard_is_called_by_both_admin_api_writers(): void
    {
        $source = $this->sourceWithoutComments(
            base_path('app/Http/Controllers/Api/DashboardController.php')
        );

        $this->assertSame(2, substr_count($source, 'authorRefusalFor('), sprintf(
            'both admin-API review writers must ask the shared author predicate; found %d call(s).',
            substr_count($source, 'authorRefusalFor(')
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | 1 — the measured primitive, both halves
    |--------------------------------------------------------------------------
    */

    /**
     * THE MEASURED CHAIN: a merchant re-points their OWN review at the platform operator.
     *
     * `user_id: 1` is both the operator's id and the column's own migration default, so this is
     * the cheapest form of the attack. The refusal is keyed on the REASON, because this door's
     * "review not found" branch and its tenancy branch are the same HTTP 200 `{status: 0}` shape
     * and a status assertion cannot tell them apart.
     */
    public function test_a_merchant_cannot_re_point_their_own_review_at_the_platform_operator(): void
    {
        $operator = $this->makePlatformAdmin(['email' => 'g335-THE-OPERATOR@example.test']);

        $this->assertSame(1, (int) $operator->id,
            'premise: the operator is user id 1, which is the value posted below and the column default.');

        [$merchant, $store, $category, $product] = $this->tenantWithAProduct('g335-op');
        $this->permit($merchant, ['Edit Testimonial']);
        $own = $this->review($store, $category, $product);

        $write = $this->asMerchant($merchant, '/api/admin/updatereview', [
            'store_id' => $store->id,
            'id' => $own->id,
            'user_id' => 1,
        ]);

        $this->assertSame(200, $write->status(),
            'the shipped Flutter app force-clears its session on any 401, so this refusal must '
            . 'stay inside the HTTP 200 `{status: 0}` envelope its siblings use.');

        $this->assertSame(0, (int) $write->json('status'), sprintf(
            'the write must be REFUSED. Body: %s', $write->getContent()
        ));

        $this->assertSame($this->refusal(), (string) $write->json('data.message'), sprintf(
            'refused for the WRONG reason, so this case is measuring something other than the '
            . 'author guard. Body: %s', $write->getContent()
        ));

        $this->assertSame(999999, $this->rawAuthor((int) $own->id), sprintf(
            'and the column is untouched in the RAW table. Row: %s', $this->rawRow((int) $own->id)
        ));

        $this->assertNotContains('g335-THE-OPERATOR@example.test',
            $this->emailsOnProductDetail($merchant, $store, $product),
            'and the storefront reader no longer hands the operator\'s account address back.'
        );
    }

    /**
     * THE CROSS-TENANT HALF: a rival MERCHANT's account address, which is the one
     * `GAP-233`'s own block calls *"directly useful against a panel login whose registration is
     * open"*.
     */
    public function test_a_merchant_cannot_re_point_their_own_review_at_a_rival_merchant(): void
    {
        $this->makePlatformAdmin();

        [$attacker, $store, $category, $product] = $this->tenantWithAProduct('g335-a');
        $this->permit($attacker, ['Edit Testimonial']);

        [$rival] = $this->tenantWithAProduct('g335-b');
        $rival->email = 'g335-THE-RIVAL@example.test';
        $rival->save();
        $rival->flushCache();

        $own = $this->review($store, $category, $product);

        $write = $this->asMerchant($attacker, '/api/admin/updatereview', [
            'store_id' => $store->id,
            'id' => $own->id,
            'user_id' => $rival->id,
        ]);

        $this->assertSame($this->refusal(), (string) $write->json('data.message'), sprintf(
            'a rival tenant\'s `users` row must not be nameable as the author of this store\'s '
            . 'review. Body: %s', $write->getContent()
        ));

        $this->assertSame(999999, $this->rawAuthor((int) $own->id), sprintf(
            'and the raw column is untouched. Row: %s', $this->rawRow((int) $own->id)
        ));

        $this->assertNotContains('g335-THE-RIVAL@example.test',
            $this->emailsOnProductDetail($attacker, $store, $product),
            'and the rival merchant\'s address is not served on the attacker\'s own product page.'
        );
    }

    /**
     * THE SIBLING DOOR. `AddReview` carries the identical primitive and its own block NAMES it;
     * closing only `UpdateReview` would leave the same leak one request away, because a merchant
     * reviewing their OWN product needs no reviewable pair either.
     */
    public function test_a_merchant_cannot_attribute_a_new_review_to_the_platform_operator(): void
    {
        $operator = $this->makePlatformAdmin(['email' => 'g335-ADD-OPERATOR@example.test']);
        $this->assertSame(1, (int) $operator->id, 'premise: the operator is user id 1.');

        [$merchant, $store, , $product] = $this->tenantWithAProduct('g335-add');
        $this->permit($merchant, ['Create Testimonial']);

        $write = $this->asMerchant($merchant, '/api/admin/addreview', [
            'store_id' => $store->id,
            'product_id' => $product->id,
            'user_id' => 1,
            'rating' => 5,
            'title' => 'G335 add',
            'description' => 'G335 add body',
            'status' => 1,
        ]);

        $this->assertSame(200, $write->status(), 'no new 401 on a path the shipped app calls.');

        $this->assertSame($this->refusal(), (string) $write->json('data.message'), sprintf(
            'the create door must refuse the same author it is now refusing on the edit door. '
            . 'Body: %s', $write->getContent()
        ));

        $this->assertSame(0, DB::table('testimonials')->where('title', 'G335 add')->count(),
            'and nothing was written at all.');
    }

    /**
     * A RIVAL'S STAFF, not only a rival owner — the tenant relation is asked of the named row, so
     * a staff member of another merchant must be refused for the same reason their employer is.
     */
    public function test_a_merchant_cannot_attribute_a_new_review_to_a_rival_merchants_staff(): void
    {
        $this->makePlatformAdmin();

        [$merchant, $store, , $product] = $this->tenantWithAProduct('g335-staff-x');
        $this->permit($merchant, ['Create Testimonial']);

        [$rival] = $this->tenantWithAProduct('g335-staff-y');
        $rivalStaff = $this->makeStaff($rival);

        $write = $this->asMerchant($merchant, '/api/admin/addreview', [
            'store_id' => $store->id,
            'product_id' => $product->id,
            'user_id' => $rivalStaff->id,
            'rating' => 4,
            'title' => 'G335 rival staff',
            'description' => 'body',
            'status' => 1,
        ]);

        $this->assertSame($this->refusal(), (string) $write->json('data.message'), sprintf(
            'a rival tenant\'s staff row must be refused. Body: %s', $write->getContent()
        ));

        $this->assertSame(0, DB::table('testimonials')->where('title', 'G335 rival staff')->count(),
            'and nothing was written.');
    }

    /**
     * STRICT PARSING, AND THE CASES ARE CHOSEN SO THAT A LAX ONE IS OBSERVABLE — which the first
     * version of this case was not, and the mutation roster is what showed it.
     *
     * `(int) '1abc'` is 1 and `(int) '1.9'` is 1, but **row 1 is the operator and the tenant limb
     * refuses the operator anyway**, so a cast-based guard passes a test built only out of those:
     * the refusal arrives for the right reason by accident. The values below therefore coerce to
     * the MERCHANT'S OWN id — the one id this store may legitimately name — so only strict parsing
     * can refuse them, and `mutate-gap335-review-author-tenancy.py`'s cast mutation is CAUGHT
     * instead of surviving.
     *
     * Measured with PHP rather than recalled: `filter_var('2abc'|'2.0'|'2e0', FILTER_VALIDATE_INT)`
     * is `false` while `(int)` yields 2 for all three, and `is_numeric` disagrees with both (true
     * for `'2.0'` and `'2e0'`, false for `'2abc'`).
     *
     * The tenant-reason refusals are driven separately below, so that a case named for strictness
     * cannot be satisfied by the tenant limb.
     */
    public function test_an_author_id_that_is_not_strictly_an_integer_is_refused(): void
    {
        $this->makePlatformAdmin();

        [$merchant, $store, $category, $product] = $this->tenantWithAProduct('g335-coerce');
        $this->permit($merchant, ['Edit Testimonial']);
        $own = $this->review($store, $category, $product);

        /* Each of these casts to the merchant's OWN id, which this store may legitimately name. */
        foreach ([$merchant->id . 'abc', $merchant->id . '.0', $merchant->id . 'e0'] as $posted) {
            $write = $this->asMerchant($merchant, '/api/admin/updatereview', [
                'store_id' => $store->id,
                'id' => $own->id,
                'user_id' => $posted,
            ]);

            $this->assertSame($this->refusal(), (string) $write->json('data.message'), sprintf(
                'author id %s casts to this store\'s own owner, so ONLY strict parsing refuses it. '
                . 'Body: %s', var_export($posted, true), $write->getContent()
            ));
        }

        $this->assertSame(999999, $this->rawAuthor((int) $own->id), sprintf(
            'and none of them landed. Row: %s', $this->rawRow((int) $own->id)
        ));
    }

    /**
     * THE TENANT LIMB'S OWN CASES, kept apart from the strictness ones above so that neither can
     * stand in for the other: a non-positive id, and an id with no `users` row at all (fail-closed
     * — a row that cannot be read is not a member of any tenant).
     */
    /**
     * THE GUARD MUST JUDGE THE EXPRESSION THE WRITE READS, AND THIS IS THE CASE THAT MEASURES IT.
     *
     * Both call sites passed `$request->input('user_id')` until 2026-12-14 while every write at both
     * doors reads `all()`, which `input()` is not: `Request::__get` answers from
     * `array_replace_recursive(input(), allFiles())`. A multipart part NAMED `user_id` is therefore
     * invisible to `input()` and present to the write, so the guard judged `null`, returned no
     * refusal, and `UpdateReview`'s `has('user_id')` test -- also `all()` -- assigned the
     * `UploadedFile` to the column. What that wrote was never a cross-tenant author: `(string)` on
     * an uploaded file is PHP's own temp path, which matches no `users.id`, so the bypass corrupted
     * the column rather than disclosing anyone. It is pinned all the same, because a guard that
     * reads a different request key from the write is the defect class this whole file exists to
     * close, and roster `M10` reverts exactly this argument.
     */
    public function test_an_author_posted_as_a_file_part_is_refused_rather_than_written(): void
    {
        /*
         * THE PREMISE, ASSERTED RATHER THAN ASSUMED. If a future framework release ever merged file
         * parts into `input()`, the behavioural half below would pass for the wrong reason -- the
         * two reads would agree and nothing would be being tested. This says so instead.
         */
        $probe = Request::create('/g335-probe', 'POST', [], [], [
            'user_id' => UploadedFile::fake()->create('user_id.txt', 1),
        ]);
        $this->assertNull(
            $probe->input('user_id'),
            'premise: `input()` does not see a file part.'
        );
        $this->assertInstanceOf(
            UploadedFile::class,
            $probe->user_id,
            'premise: `__get` reads `all()`, which does.'
        );

        [$merchant, $store, $category, $product] = $this->tenantWithAProduct('g335-filepart');
        $this->permit($merchant, ['Edit Testimonial']);
        $own = $this->review($store, $category, $product);

        $write = $this->withHeaders([
            'Authorization' => 'Bearer ' . $merchant->createToken('g335')->plainTextToken,
        ])->post('/api/admin/updatereview', [
            'store_id' => $store->id,
            'id' => $own->id,
            'user_id' => UploadedFile::fake()->create('user_id.txt', 1),
        ]);

        $this->assertSame($this->refusal(), (string) $write->json('data.message'), sprintf(
            'an author posted as a file part must be refused by the same predicate, not written. '
            . 'Body: %s', $write->getContent()
        ));

        $this->assertSame(999999, $this->rawAuthor((int) $own->id), sprintf(
            'and the column must be untouched. Row: %s', $this->rawRow((int) $own->id)
        ));
    }

    public function test_a_non_positive_or_unknown_author_id_is_refused(): void
    {
        $operator = $this->makePlatformAdmin(['email' => 'g335-UNKNOWN@example.test']);
        $this->assertSame(1, (int) $operator->id, 'premise: the operator is user id 1.');

        [$merchant, $store, $category, $product] = $this->tenantWithAProduct('g335-unknown');
        $this->permit($merchant, ['Edit Testimonial']);
        $own = $this->review($store, $category, $product);

        foreach (['-1', '999999'] as $posted) {
            $write = $this->asMerchant($merchant, '/api/admin/updatereview', [
                'store_id' => $store->id,
                'id' => $own->id,
                'user_id' => $posted,
            ]);

            $this->assertSame($this->refusal(), (string) $write->json('data.message'), sprintf(
                'author id %s must be refused. Body: %s', var_export($posted, true), $write->getContent()
            ));
        }

        $this->assertSame(999999, $this->rawAuthor((int) $own->id), sprintf(
            'and neither landed. Row: %s', $this->rawRow((int) $own->id)
        ));
    }

    /**
     * **`0` IS TREATED AS *NO AUTHOR*, NOT AS A FOREIGN ONE, AND THAT IS A DELIBERATE AGREEMENT
     * WITH THE SIBLING PREDICATE RATHER THAN A HOLE `empty()` LEFT BEHIND.** Found by this file's
     * own strictness case, which listed `'0'` among the refusals and failed.
     *
     * `refusalFor()` states the convention for its two columns -- *"An absent or empty id is left
     * alone"* -- and `empty('0')` is true in PHP, so `product_id = '0'` has always been admitted the
     * same way. Two methods of one class disagreeing about what `'0'` means is worse than either
     * answer, so the author arm follows the product arm.
     *
     * AND IT IS NOT THE HAZARD THIS ROW IS ABOUT, which is why the agreement is affordable: the
     * guard's job is containment, and `0` names nobody to contain. Asserted rather than argued --
     * the row really carries 0 and the storefront reader hands back an EMPTY `user_email`, because
     * `Testimonial::UserData()` resolves no `users` row for it. It is in fact safer than the
     * column's own migration default of 1, which is the platform operator.
     */
    public function test_a_zero_author_is_no_author_and_discloses_nothing(): void
    {
        $operator = $this->makePlatformAdmin(['email' => 'g335-ZERO@example.test']);
        $this->assertSame(1, (int) $operator->id, 'premise: the operator is user id 1.');

        [$merchant, $store, $category, $product] = $this->tenantWithAProduct('g335-zero');
        $this->permit($merchant, ['Edit Testimonial']);
        $own = $this->review($store, $category, $product);

        $write = $this->asMerchant($merchant, '/api/admin/updatereview', [
            'store_id' => $store->id,
            'id' => $own->id,
            'user_id' => '0',
        ]);

        $this->assertSame(1, (int) $write->json('status'), sprintf(
            'control: `0` is the sibling predicate\'s own "empty" answer and must stay an ordinary '
            . 'save. Body: %s', $write->getContent()
        ));

        $this->assertSame(0, $this->rawAuthor((int) $own->id), sprintf(
            'the row really carries 0 -- this case would be vacuous if the write had not landed. '
            . 'Row: %s', $this->rawRow((int) $own->id)
        ));

        $this->assertSame([], $this->emailsOnProductDetail($merchant, $store, $product),
            'and the storefront reader discloses no address at all for it: `UserData()` resolves no '
            . '`users` row for id 0, so the leak this row is about cannot be reached through it.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 2 — the controls: every legitimate author must still land
    |--------------------------------------------------------------------------
    */

    /**
     * **THE SHIPPED CLIENT'S OWN REQUEST SHAPE.** Measured from the app rather than assumed:
     * `AddReviewController.onInit()` sets `userId.value = Prefs.getUserID()` and nothing else ever
     * assigns it (`userList` is declared and the fetch that filled it is commented out), so the
     * admin app posts the SIGNED-IN MERCHANT'S OWN `users.id` with `store_id` from
     * `Prefs.getStoreID()` — which `/changestore` keeps in step with `users.current_store`. If this
     * case fails, the fix is a user-visible regression on the merchant's review sheet.
     */
    public function test_the_control_the_shipped_apps_own_request_shape_still_lands(): void
    {
        $this->makePlatformAdmin();

        [$merchant, $store, $category, $product] = $this->tenantWithAProduct('g335-ctl-self');
        $this->permit($merchant, ['Create Testimonial', 'Edit Testimonial']);

        /* create, exactly as `review_repository.addReviewData(isUpdate: false)` posts it */
        $add = $this->asMerchant($merchant, '/api/admin/addreview', [
            'store_id' => $store->id,
            'user_id' => $merchant->id,
            'title' => 'Shipped shape',
            'description' => 'From the app.',
            'category_id' => $category->id,
            'product_id' => $product->id,
            'rating' => '5',
            'status' => '1',
        ]);

        $this->assertSame(1, (int) $add->json('status'), sprintf(
            'control: the admin app\'s own create request must still be accepted. Body: %s',
            $add->getContent()
        ));

        $created = DB::table('testimonials')->where('title', 'Shipped shape')->first();
        $this->assertNotNull($created, 'control: and the row exists.');
        $this->assertSame((int) $merchant->id, (int) $created->user_id,
            'control: naming oneself as the author is the app\'s own behaviour and must survive.');

        /* edit, exactly as `addReviewData(isUpdate: true)` posts it */
        $update = $this->asMerchant($merchant, '/api/admin/updatereview', [
            'store_id' => $store->id,
            'user_id' => $merchant->id,
            'id' => $created->id,
            'title' => 'Shipped shape edited',
            'description' => 'From the app, edited.',
            'category_id' => $category->id,
            'product_id' => $product->id,
            'rating' => '4',
            'status' => '1',
        ]);

        $this->assertSame(1, (int) $update->json('status'), sprintf(
            'control: and the app\'s own edit request. Body: %s', $update->getContent()
        ));

        $this->assertSame('Shipped shape edited',
            (string) DB::table('testimonials')->where('id', $created->id)->value('title'),
            'control: the edit really landed.');
    }

    /**
     * A STAFF MEMBER OF THE SAME TENANT. `creatorId()` resolves a staff row to their employer, so
     * the merchant's own staff are inside the store's tenant and nameable — including when the
     * caller is that staff member, which is how the app behaves for an employee.
     */
    public function test_the_control_a_merchants_own_staff_may_be_named_as_the_author(): void
    {
        $this->makePlatformAdmin();

        [$merchant, $store, $category, $product] = $this->tenantWithAProduct('g335-ctl-staff');
        $staff = $this->makeStaff($merchant, ['current_store' => $store->id]);
        $this->permit($staff, ['Edit Testimonial']);
        $staff = User::find($staff->id);

        $own = $this->review($store, $category, $product);

        $write = $this->asMerchant($staff, '/api/admin/updatereview', [
            'store_id' => $store->id,
            'id' => $own->id,
            'user_id' => $staff->id,
        ]);

        $this->assertSame(1, (int) $write->json('status'), sprintf(
            'control: a staff member of this store\'s own tenant is a legitimate author. Body: %s',
            $write->getContent()
        ));

        $this->assertSame((int) $staff->id, $this->rawAuthor((int) $own->id), sprintf(
            'control: and the id landed. Row: %s', $this->rawRow((int) $own->id)
        ));
    }

    /**
     * AN ABSENT AUTHOR IS NOT A REFUSAL. Every `UpdateReview` write is behind `$request->has(...)`
     * and must stay optional — the same rule `refusalFor()` follows for an absent `product_id`.
     */
    public function test_the_control_an_absent_author_leaves_the_column_alone(): void
    {
        $this->makePlatformAdmin();

        [$merchant, $store, $category, $product] = $this->tenantWithAProduct('g335-ctl-absent');
        $this->permit($merchant, ['Edit Testimonial']);
        $own = $this->review($store, $category, $product);

        $write = $this->asMerchant($merchant, '/api/admin/updatereview', [
            'store_id' => $store->id,
            'id' => $own->id,
            'title' => 'No author posted',
        ]);

        $this->assertSame(1, (int) $write->json('status'), sprintf(
            'control: an edit that posts no author must still be an ordinary save. Body: %s',
            $write->getContent()
        ));

        $this->assertSame('No author posted',
            (string) DB::table('testimonials')->where('id', $own->id)->value('title'),
            'control: the edit landed.');

        $this->assertSame(999999, $this->rawAuthor((int) $own->id),
            'control: and the author column was left exactly as it was.');
    }

    /**
     * THE OPERATOR IS NOT LOCKED OUT OF THEIR OWN STORE. `PermissionTableSeeder` creates the
     * platform's own store with `created_by = 1`, and `created_by = 1` is NOT a tenant
     * (CLAUDE.md §1), so the tenant limb alone would refuse the operator on the operator's own
     * store. The store's own creator is admitted by id for exactly that reason.
     */
    public function test_the_control_the_operator_may_name_themselves_on_their_own_store(): void
    {
        $operator = $this->makePlatformAdmin(['email' => 'g335-OWN-STORE@example.test']);
        $this->assertSame(1, (int) $operator->id, 'premise: the operator is user id 1.');

        $store = $this->makeStore($operator);
        $operator->current_store = $store->id;
        $operator->save();
        $operator->flushCache();

        $category = Category::forceCreate([
            'name' => 'g335-op-cat', 'slug' => 'g335-op-cat-' . uniqid(), 'store_id' => $store->id,
        ]);

        $product = Product::forceCreate([
            'name' => 'g335-op-product', 'slug' => 'g335-op-' . uniqid(),
            'price' => 10.00, 'sale_price' => 10.00, 'product_stock' => 1, 'track_stock' => 0,
            'variant_product' => 0, 'status' => 1, 'stock_status' => 'in_stock',
            'category_id' => $category->id, 'store_id' => $store->id, 'created_by' => $operator->id,
        ]);

        $own = $this->review($store, $category, $product);

        $write = $this->asMerchant(User::find($operator->id), '/api/admin/updatereview', [
            'store_id' => $store->id,
            'id' => $own->id,
            'user_id' => $operator->id,
        ]);

        $this->assertSame(1, (int) $write->json('status'), sprintf(
            'control: refusing the operator on the operator\'s own store is a lockout, not a '
            . 'tightening. Body: %s', $write->getContent()
        ));

        $this->assertSame((int) $operator->id, $this->rawAuthor((int) $own->id), sprintf(
            'control: and the id landed. Row: %s', $this->rawRow((int) $own->id)
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | 3 — the `custom.auth` trap: a customer-token probe cannot test this door
    |--------------------------------------------------------------------------
    */

    /**
     * A SHOPPER'S AND A DRIVER'S TOKEN BOTH PASS `custom.auth`, and both must be refused — by the
     * tenancy limb above the guard, not by the guard. `CustomAuth` logs a token's owner into the
     * guard matching the TOKENABLE CLASS, so for either of them `\Auth::user()` (the `web` guard,
     * which `resolveOwnedStore()` reads) is null and the door answers `Store not found!`.
     *
     * The two refusals are asserted APART, because this door now has three HTTP 200 `{status: 0}`
     * answers and a test that reads only the status cannot say which arm produced one.
     */
    public function test_a_shopper_token_and_a_driver_token_are_refused_above_the_author_guard(): void
    {
        $this->makePlatformAdmin();

        [$merchant, $store, $category, $product] = $this->tenantWithAProduct('g335-trap');
        $own = $this->review($store, $category, $product);

        $shopper = Customer::forceCreate([
            'first_name' => 'G335', 'last_name' => 'Shopper',
            'email' => 'g335-shopper-' . uniqid() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999), 'password' => bcrypt('x'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);

        $driver = DeliveryBoy::forceCreate([
            'name' => 'G335 Driver', 'email' => 'g335-driver-' . uniqid() . '@example.test',
            'password' => bcrypt('x'), 'contact' => '0100000000',
            'type' => 'deliveryboy', 'store_id' => $store->id, 'created_by' => $merchant->id,
        ]);

        /*
         * THE PREMISE THAT MAKES THIS CASE MEAN ANYTHING, AND IT IS A MEASURED HAZARD RATHER THAN
         * A FORMALITY. `custom.auth` calls `Auth::login()` on the guard matching the token's
         * tokenable class, and in an HTTP test the auth manager is NOT rebuilt between requests in
         * one test method -- so a MERCHANT request earlier in the same method leaves `\Auth::user()`
         * holding that merchant, and a later request with a SHOPPER'S token is then served as the
         * merchant. Measured on `4b448d561` while building this file's evidence: a shopper token
         * alone answered `Store not found!`, and the same token after one merchant request answered
         * `Product Review Updated successfully!` with `auth()->id()` still the merchant's. That was
         * a defect in the harness, not in the product, and it reads exactly like a finding.
         *
         * So this case makes no `User` request before the loop, and says so by assertion.
         */
        $this->assertNull(auth('web')->user(),
            'premise: nobody is logged into the `web` guard, so what follows measures the door and '
            . 'not a principal left behind by an earlier request in this test.');

        foreach (['shopper' => $shopper, 'driver' => $driver] as $label => $principal) {
            $response = $this->withHeaders([
                'Authorization' => 'Bearer ' . $principal->createToken('g335-' . $label)->plainTextToken,
            ])->postJson('/api/admin/updatereview', [
                'store_id' => $store->id,
                'id' => $own->id,
                'user_id' => 1,
            ]);

            $this->assertSame(200, $response->status(), $label . ': never a 401 — the shipped app '
                . 'force-clears its session on one, and this principal IS authenticated.');

            $this->assertSame(__('Store not found!'), (string) $response->json('data.message'), sprintf(
                '%s: must be refused by the TENANCY limb above the author guard, not by the guard '
                . '— a probe that cannot tell the two apart proves nothing about either. Body: %s',
                $label, $response->getContent()
            ));
        }

        $this->assertSame(999999, $this->rawAuthor((int) $own->id),
            'and neither token moved the column.');
    }

    /*
    |--------------------------------------------------------------------------
    | 4 — what this row did NOT close, pinned so it could not go stale, and closed since
    |--------------------------------------------------------------------------
    */

    /**
     * **THIS WAS THE KNOWN-BAD, AND IT IS CLOSED. `GAP-335-R1`, 2026-12-14.**
     * ---------------------------------------------------------------------------------------------
     * WHAT IT RECORDED, and why it was reported rather than fixed at the time: a merchant-panel
     * review carried `user_id = 1` and the storefront reader served the PLATFORM OPERATOR's address
     * for it, with no attack at all.
     * `2024_03_19_104643_add_user_id_column_in_testimonials_table.php` declares
     * `integer('user_id')->default(1)` and `TestimonialController::store()` assigned nothing — it
     * wrote `username` instead — so that was the ordinary state of every review a merchant
     * publishes from the panel. `GAP-335` closed the cross-tenant WRITE primitive at the two
     * admin-API doors and could not close this, because it needed *"either a migration on the
     * column default or a decision about what `user_email` should say for a panel row"* — an
     * escalation rather than engineering. This case said: **INVERT when that decision lands.**
     *
     * THE DECISION LANDED (integrator, delegated product authority, 2026-12-14): **a review's
     * `user_email` is disclosed ONLY when its author resolves to a user of that review's own store;
     * otherwise the field is present and empty.** NEITHER of the two dispositions this case
     * anticipated was taken, and that is the part worth reading: no migration was written, because
     * the READER is what covers the rows already carrying 1, and the panel WRITER now assigns the
     * authenticated principal so no new row carries it either. Both halves, measured below.
     *
     * The full contract — the legacy rows, the rival-merchant row, the two controls that keep this
     * a NARROWING rather than a removal, the key-and-type compatibility pin, the emitter census and
     * the residual that is still open — is
     * {@see \Tests\Feature\Security\Gap335R1ReviewAuthorDisclosureTest}. This case stays here
     * because this is where the claim was pinned, and it asserts the two facts that were its own
     * premise, inverted. **Do not relax it: it is now a regression test for the fix.**
     */
    public function test_a_panel_written_review_no_longer_discloses_the_platform_operator(): void
    {
        $operator = $this->makePlatformAdmin(['email' => 'g335-DEFAULT-ONE@example.test']);
        $this->assertSame(1, (int) $operator->id, 'premise: the operator is user id 1.');

        [$merchant, $store, $category, $product] = $this->tenantWithAProduct('g335-default');
        $this->permit($merchant, ['Create Testimonial']);

        $this->actingAs($merchant)->post('/testimonial', [
            'category_id' => $category->id,
            'product_id' => $product->id,
            'rating_no' => 5,
            'title' => 'Panel written',
            'description' => 'Written from the merchant panel.',
            'username' => 'A shopper',
            'status' => 1,
        ]);

        $written = DB::table('testimonials')->where('title', 'Panel written')->first();

        $this->assertNotNull($written, sprintf(
            'premise: the panel write landed. Flashed: %s', var_export(session('error'), true)
        ));

        $this->assertSame((int) $merchant->id, (int) $written->user_id, sprintf(
            'HALF 2 OF THE FIX — the panel writer assigns the authenticated principal, so the '
            . 'column no longer keeps its migration default of 1, the platform operator. This '
            . 'assertion read `assertSame(1, ...)` while the defect was open. Raw: %s',
            json_encode($written)
        ));

        /*
         * AND A ROW THAT STILL CARRIES 1, WHICH IS WHAT MAKES THE ASSERTION BELOW MEASURE THE
         * READER AT ALL. **FOUND BY THE MUTATION ROSTER, NOT BY READING IT** (`R2c`, 2026-12-14):
         * with only the panel row above, reverting the reader's call site to the raw relation read
         * left this case GREEN -- because the writer half had already moved that row off id 1, so
         * the operator's address could not come back for it whatever the reader did. The case
         * claimed to measure both halves and measured one.
         *
         * The legacy population is the half that needed the reader, so it is seeded here as it
         * exists: `forceCreate()` for `store_id`, and `flushCache()` because `Testimonial` is
         * `Cachable`.
         */
        $legacy = Testimonial::forceCreate([
            'category_id' => $category->id,
            'product_id' => $product->id,
            'rating_no' => 4,
            'title' => 'Written before the fix',
            'description' => 'A row that already carried the migration default.',
            'status' => 1,
            'store_id' => $store->id,
            'user_id' => 1,
        ]);

        (new Testimonial)->flushCache();

        $this->assertSame(1, $this->rawAuthor((int) $legacy->id), sprintf(
            'premise: the legacy row really carries 1, the platform operator. No migration was '
            . 'written for this column and none was wanted -- which is exactly why the READER had '
            . 'to be fixed. Raw: %s', $this->rawRow((int) $legacy->id)
        ));

        $this->assertNotContains('g335-DEFAULT-ONE@example.test',
            $this->emailsOnProductDetail($merchant, $store, $product),
            'HALF 1 OF THE FIX — the storefront reader no longer serves the platform operator\'s '
            . 'account address for a merchant-panel review, NEW OR LEGACY. This assertion read '
            . '`assertContains(...)` while the defect was open, which is what made it the pin. '
            . 'It is not redundant with the writer half above: the row seeded immediately before '
            . 'it still carries 1 and always will, so only the reader can withhold its address.'
        );
    }
}
