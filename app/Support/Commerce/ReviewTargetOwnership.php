<?php

namespace App\Support\Commerce;

use App\Models\Category;
use App\Models\Product;
use App\Models\Store;
use App\Models\Testimonial;
use App\Models\User;
use App\Policies\UserPolicy;

/**
 * DOES THIS REVIEW NAME A PRODUCT, A CATEGORY AND AN AUTHOR OF THE STORE IT BELONGS TO?
 * =================================================================================================
 * GAP-193 / `CUST-005`, and the F1 finding of its own review; `GAP-335` for the author.
 *
 * **THREE ENTRY POINTS, NOT ONE, AND THE SPLIT IS THE DECISION RATHER THAN AN ACCIDENT OF LAYOUT.**
 * {@see self::refusalFor()} answers the product-and-category question for all six writers of this
 * table. {@see self::authorRefusalFor()} answers the author question for the admin-API writers that
 * take it from request input, because `testimonials.user_id` holds ids from two different tables
 * depending on which writer created the row -- so there is no one answer for all six to share, and
 * folding it in as a third candidate would have committed them to one answer silently.
 * {@see self::authorEmailFor()} is the READER's shape of that same question (`GAP-335-R1`) and
 * **calls `authorRefusalFor()` rather than copying it**: the write primitive and the passive
 * disclosure are one predicate asked by two kinds of caller, and a reader with its own copy would be
 * the drift this whole class exists to prevent. Each method states the callers it serves and why.
 *
 * WHY THIS IS A SHARED CLASS AND NOT A SECOND COPY OF THE PREDICATE — THE FINDING ITSELF IS THE
 * ARGUMENT. `testimonials.product_id` has at least six writers. Five of them scope it; each does so
 * in its own words, inline:
 *
 *     Api\ApiController::add_review          Product::where('id', …)->where('store_id', $store->id)
 *     Api\ApiController::product_rating      the same, spelled again
 *     Api\DashboardController::AddReview     the same, spelled again
 *     TestimonialController::store()         GAP-193's guard
 *     TestimonialController::update()        GAP-193's guard
 *
 * **And `Api\DashboardController::UpdateReview` did not** — so the GAP-193 change, which fixed two
 * of the panel writers and then argued in its own docblock that "restoring the premise makes every
 * existing reader correct at once", was WRONG BY ONE WRITER. A copy is how a family of writers
 * drifts into disagreement, and this family has now demonstrated it. So the panel pair and the admin
 * API door ask ONE question, in one place, and a seventh writer has something obvious to call.
 *
 * WHAT IT PROTECTS, and why a mis-scoped column is worth a class. `Api\ApiController::product_detail()`
 * and `::product_detail_guest()` read a product's reviews by `product_id` ALONE, resting — correctly —
 * on the product having been store-verified. And `Testimonial::AvregeRating()` is
 * `Testimonial::where('product_id', $id)` with no store predicate followed by `Product::find($id)`
 * and `$Product->save()`. So a row naming a foreign product is both SERVED on the victim's product
 * page and, through `AvregeRating()`, a **cross-tenant WRITE to `products.average_rating`**. Measured
 * through `POST api/admin/updatereview` by a merchant acting on their OWN store and their OWN review:
 * store B's `average_rating` went **5 -> 1**, HTTP 200 `{"status":1}`.
 *
 * VALIDATES, DOES NOT DERIVE. The three API writers derive `category_id` from the product; doing that
 * here would change behaviour for the product-less testimonial, which the panel form supports —
 * `product_id` and `category_id` are both commented OUT of both panel validators, so a general store
 * testimonial with neither is an ordinary save. An absent or empty id is left exactly as it was, and
 * only a NON-EMPTY foreign one is refused. That also makes this safe on `UpdateReview`, whose writes
 * are each behind `$request->has(...)` and must stay optional.
 *
 * `filter_var` STRICTLY, never `is_numeric` or a cast: MySQL coerces `'5abc'` to 5 in a `WHERE`
 * comparison, and a cast turns junk into 0 — a store id some rows really carry, and literally
 * `OperatorStoreSelection::NO_STORE`. Same spelling as `DocumentDirection::ownRow()`.
 *
 * `Product` AND `Category` BOTH CARRY `StoreScope` AND ARE BOTH ABSENT FROM `config/tenancy.php`'s
 * `scoped_models`, so the global scope adds NO predicate for any principal and the explicit
 * `where('store_id', …)` below is the WHOLE control — not defence in depth.
 *
 * TWO RESIDUALS ON THE `exists()` READS, recorded because an independent review settled them and the
 * second one is a live hazard for test authors rather than for production:
 *
 *   1. `exists()` IS cached by `laravel-model-caching` (`Buildable.php:32-41`), but the cache key
 *      folds the bound values in (`CacheKey.php:312-342`), so store A's `true` cannot be served for
 *      store B. Verified: there is **no raw write to `products` or `categories` anywhere in
 *      production code** — every `DB::table('products'|'categories')` site in `app/` and `packages/`
 *      is a read. A future raw write to either table re-opens this.
 *   2. **The tests are the real exposure, and the list is ONE fixture, not three.** Under
 *      `CACHE_STORE=array` the store IS taggable, so a fixture that repoints a row with
 *      `DB::table()` and then drives one of these doors can read a stale `true`. The one dangerous
 *      site is `StockAttributionTest.php:740`, which raw-updates `store_id` with no `flushCache()`.
 *      **An earlier version of this note also named `TopSalesReportSuiteReachabilityTest.php:447`
 *      and `:487` and was wrong on both:** they update `category_id`/`brand_id`, not `store_id`, and
 *      each is immediately followed by `(new Product)->flushCache()`, so neither can change the
 *      truth value this guard asks. Corrected because an overstated hazard list is exactly what a
 *      future author trims — and then trims the real entry with it. Write such a fixture through
 *      Eloquent, or `(new Product)->flushCache()` / `(new Category)->flushCache()`: the category arm
 *      has the identical exposure, and only `Product` used to be named here.
 *
 * THE STORE ID MUST BE PRINCIPAL-DERIVED, AND EACH CALLER SAYS SO AT ITS CALL SITE:
 * `TestimonialController` passes `getCurrentStore()` (the session), `UpdateReview` passes
 * `$store->id` from `resolveOwnedStore()` (already ownership-checked). Passing
 * `$request->store_id` straight in would make this a comparison of the caller's own two values,
 * which CLAUDE.md records as not a tenant check at all. On `UpdateReview` a mutation swapping the
 * two SURVIVES -- `resolveOwnedStore()` has already verified the request value, so for any caller
 * that reaches the line they are the same store, and where they could differ (MySQL coercing
 * `'1abc'` to 1 in the lookup while `filter_var` refuses it) the swap is STRICTER, not weaker, and
 * SQLite's affinity cannot show it. Recorded as equivalent rather than chased, because `$store->id`
 * says at a glance that the value is principal-derived.
 *
 * THAT EQUIVALENCE HOLDS ONLY WHILE THE GUARD SITS **BELOW** `resolveOwnedStore()`. Hoisted above
 * it, `$request->store_id` becomes a comparison of the caller's own two values — which CLAUDE.md
 * records as not a tenant check at all — so the call site's ORDER is load-bearing, not incidental.
 *
 * ONE MERCHANT-FACING STRING CHANGED WHEN THIS CLASS WAS EXTRACTED, AND IT IS DISCLOSED HERE
 * BECAUSE NOBODY DISCLOSED IT AT THE TIME. The inline panel version read *"…so a testimonial cannot
 * be saved"*; this one reads *"…so a review cannot be saved"*. Not a regression — neither wording is
 * in `en.json` or `ar.json`, so no Arabic translation was lost, and "review" is arguably righter for
 * a class that serves three doors. But a user-facing wording change arriving as a side effect of a
 * refactor is the class of thing this project watches for, so it is recorded rather than left to be
 * noticed.
 *
 * @see \App\Http\Controllers\TestimonialController::foreignRowRefusal()
 * @see \Api\DashboardController::UpdateReview()
 * @see \Api\DashboardController::AddReview()
 * @see \Tests\Feature\Security\Gap193ReviewPurchaseGateAndTenancyTest
 * @see \Tests\Feature\Security\Gap335ReviewAuthorTenancyTest
 */
final class ReviewTargetOwnership
{
    /**
     * The message to refuse with, or null when every named row belongs to this store.
     *
     * Returns a STRING rather than a bool so that one definition serves both envelopes: the panel
     * flashes it with `->with('error', …)` and the admin API puts it in `$this->error()`. Neither
     * may answer 401 — the shipped Flutter app force-clears its session on any 401.
     *
     * @param  int|string|null  $storeId     the store the review belongs to, derived from the
     *                                       PRINCIPAL or the route, never from request input
     * @param  mixed  $productId             as posted; an absent or empty value is not a refusal
     * @param  mixed  $categoryId            as posted; likewise
     */
    public static function refusalFor($storeId, $productId, $categoryId): ?string
    {
        $storeId = filter_var($storeId, FILTER_VALIDATE_INT);

        if ($storeId === false || $storeId <= 0) {
            return __('No store is selected, so a review cannot be saved. Open the store it belongs to and try again.');
        }

        $candidates = [
            [$productId, Product::class, __('The selected product is not available in this store.')],
            [$categoryId, Category::class, __('The selected category is not available in this store.')],
        ];

        foreach ($candidates as [$posted, $model, $message]) {
            // An absent or empty id is left alone: a review naming no product is an ordinary save,
            // and every caller writes these columns conditionally.
            if (empty($posted)) {
                continue;
            }

            $id = filter_var($posted, FILTER_VALIDATE_INT);

            if ($id === false || $id <= 0
                || ! $model::where('id', $id)->where('store_id', $storeId)->exists()) {
                return $message;
            }
        }

        return null;
    }

    /**
     * DOES THIS REVIEW NAME AN AUTHOR OF THE STORE IT BELONGS TO? The message to refuse with, or
     * null when the named `users` row is inside the store's own tenant.
     * ---------------------------------------------------------------------------------------------
     * `GAP-335` / `CUST-005`. **A SEPARATE ENTRY POINT BESIDE `refusalFor()`, DELIBERATELY, AND THE
     * REASON IS THE WHOLE OF WHY THIS ROW EXISTED FOR THREE WEEKS AS A SENTENCE OF DISPOSITION.**
     * `testimonials.user_id` holds ids from **two different tables** depending on which writer
     * created the row, so a third candidate inside `refusalFor()` would commit all six of that
     * method's callers to one of those two answers silently. The column was therefore censused by
     * WRITER, and the census is bounded (`Gap335ReviewAuthorTenancyTest` pins it, keyed on the
     * table rather than on the word "review"):
     *
     *     Api\ApiController::product_rating()        $review->user_id = $customer->id   -> customers.id
     *     Api\ApiController::add_review()            $Testimonial->user_id = $customer->id -> customers.id
     *     Api\DashboardController::AddReview()       $review->user_id = $request->user_id  -> users.id
     *     Api\DashboardController::UpdateReview()    $review->user_id = $request->user_id  -> users.id
     *     TestimonialController::store()             $Testimonial->user_id = (int) \Auth::id();
     *                                                                                    -> users.id
     *     TestimonialController::update()            never assigned -> the row keeps what it carries
     *
     * The two storefront writers already derive the id from the authenticated principal and need
     * nothing. **`store()` ASSIGNED NOTHING UNTIL `GAP-335-R1` (2026-12-14)**, so the column kept its
     * migration default of 1 -- the PLATFORM OPERATOR -- on every review a merchant published from
     * the panel, and the storefront reader served that address with no attack at all; it now derives
     * the column from the authenticated panel principal, which is an AUTH-derived writer and not an
     * input-derived one. `update()` still assigns nothing on purpose: a legacy row keeps whatever it
     * carries and {@see self::authorEmailFor()} is what contains it. **The two admin-API doors remain
     * the only writers that take it from request input, and for them it is a `users` id** -- `App\DataTables\TestimonialDataTable`'s own badge comment says so, and the
     * sibling `CreateReview()` door exists precisely to hand the form a roster of `users` rows. So
     * this method is the per-writer decision for that one family, and nobody else is committed by it.
     *
     * WHAT IT PROTECTS. `Testimonial::UserData()` is `hasOne(User::class, 'id', 'user_id')` -- the
     * platform-wide, **unscoped** operators-and-merchants table -- and `ApiController::product_detail()`
     * emits it as `user_email`. Measured on `4b448d561` before this guard: a merchant posting
     * `{store_id: own, id: own review, user_id: 1}` and then reading their OWN product's detail with
     * the SAME token got `data.product_Review[].user_email` == the platform operator's `users.email`;
     * with `user_id: <a rival merchant's id>`, that merchant's account address, which `GAP-233`'s own
     * block calls *"directly useful against a panel login whose registration is open"*. Raw row after
     * the write: `"user_id":1` then `"user_id":3`, in `DB::table('testimonials')`.
     *
     * THE TENANT RELATION IS ASKED OF THE **NAMED ROW**, THROUGH THE ONE DEFINITION OF IT.
     * `UserPolicy::merchantTenantRoot()` is `creatorId()` only when that id is a type-`admin` user,
     * so a row rooted at the platform resolves to null and is refused -- which matters because
     * **every merchant has `created_by = 1` and `created_by = 1` is NOT a tenant** (CLAUDE.md §1,
     * where reading it as one was an account takeover). A second copy of that rule is a second thing
     * to get wrong, which is why `UserPolicy`'s is called rather than imitated.
     *
     * THE STORE'S OWN CREATOR IS ADMITTED BY ID, AND THAT LIMB IS NOT REDUNDANT: it is what keeps
     * the platform operator out of a lockout on the platform's OWN store.
     * `PermissionTableSeeder` creates that store with `created_by = 1`, and `merchantTenantRoot()`
     * answers null for the operator by design, so the tenant limb alone would refuse the operator
     * every author on their own store. For a merchant store the two limbs agree.
     *
     * **TWO DISCLOSED NARROWINGS, because this project treats an undisclosed one as a defect in
     * itself.** (a) The platform operator may no longer name THEMSELVES as the author of a review on
     * a MERCHANT's store -- that is the measured attack's exact shape with a different caller, and
     * publishing the operator's address on a merchant's product page is the hazard, not a feature.
     * (b) A staff row the OPERATOR created, carrying `current_store = <this store>`, is refused even
     * though `CreateReview()`'s roster would offer it: it belongs to no merchant tenant, which is
     * P1-SEC-66's rule and the refusing direction.
     *
     * NOT NARROWED TO `current_store`, though the roster door spells it that way. `ownedStoreIds()`
     * records the measured reason: a merchant with two stores legitimately acts on one while
     * `current_store` names the other, and *"scoping those lookups by `$store->id` would have been a
     * tighter predicate that BROKE a real merchant flow -- the failure mode this phase has already
     * hit twice"*. Crossing between a merchant's own stores is not a tenancy violation.
     *
     * THE SHIPPED CLIENT IS VERIFIED, NOT ASSUMED. `AddReviewController.onInit()` sets
     * `userId.value = Prefs.getUserID()` and **nothing else in the app ever assigns it** (`userList`
     * is declared and the fetch that would fill it is commented out), so the admin app posts the
     * signed-in principal's own `users.id` with `store_id` from `Prefs.getStoreID()`, which
     * `ChangeStore()` keeps in step with `users.current_store`. Both limbs admit that pair -- the
     * owner by id, a staff member by root -- so the app cannot trip this guard at all.
     * `Gap335ReviewAuthorTenancyTest` drives the app's own two request bodies as controls.
     *
     * `filter_var` STRICTLY, for the reason `refusalFor()` gives: MySQL coerces `'1abc'` to row 1 in
     * a `WHERE id = ?` comparison and **row 1 is the operator**, so a guard that accepts the string
     * and a lookup that coerces it would disagree about which row was judged. Measured with PHP
     * rather than recalled: `filter_var` refuses `'2abc'`, `'2.0'` and `'2e0'` where `(int)` yields
     * 2 for all three and `is_numeric` agrees with neither. It DOES tolerate surrounding whitespace
     * (`' 2'` -> 2), and that is not a gap of the same kind: the integer it yields is the integer
     * the `integer` column stores and the integer `UserData()` then resolves, so there is no
     * judged-one-row-store-another gap to open. The test case for this is built out of values that
     * cast to the store's OWN owner, because `'1abc'` casting to the operator would be refused by
     * the tenant limb anyway and a cast-based guard would pass such a case by accident.
     *
     * AN ABSENT OR EMPTY AUTHOR IS NOT A REFUSAL, exactly as for `product_id` above: `UpdateReview`
     * writes the column behind `$request->has(...)` and must stay optional, and `AddReview`'s own
     * validator already makes it `required`. **`'0'` IS INSIDE THAT "EMPTY", because `empty('0')` is
     * true in PHP -- so a posted `0` is written as *no author*, and it is left that way on purpose.**
     * Two methods of one class disagreeing about what `'0'` means would be worse than either answer,
     * `product_id = '0'` has always been admitted the same way, and the guard's job is containment:
     * `0` names nobody to contain, `UserData()` resolves no row for it, and the reader hands back an
     * empty `user_email` -- measured, not argued
     * (`Gap335ReviewAuthorTenancyTest::test_a_zero_author_is_no_author_and_discloses_nothing`). It
     * is safer than the column's own migration default of 1, which is the platform operator.
     *
     * THE CALLERS PASS `$request->user_id`, AND `$request->input('user_id')` IS NOT THE SAME READ --
     * both call sites spelled it `input()` until 2026-12-14, which is this codebase's named "which
     * request key does the handler read" defect sitting inside the fix for it. `Request::__get`
     * answers from `all()`, i.e. `array_replace_recursive(input(), allFiles())`; `input()` never sees
     * a file part. Everything else at both doors reads `all()` -- `AddReview`'s duplicate check and
     * its write, `UpdateReview`'s `has()` test and its write -- so a multipart part NAMED `user_id`
     * reached the write having been judged `null` here. Measured on a real `UploadedFile`:
     * `empty()` is false, so this method does not short-circuit; `filter_var(..., VALIDATE_INT)` is
     * `false` with NO throw, so the aligned guard refuses it cleanly; and `(string)` yields PHP's own
     * temp path, which matches no `users.id`. So what the asymmetry let through was a corrupt author
     * column and never a cross-tenant read -- but a guard that judges a different expression from the
     * one the write takes is a bypass whatever it happens to let through. The same measurement cuts
     * once more: `(int) $uploadedFile` is **1, the platform operator**, which is a second reason the
     * integer limb is `filter_var` rather than a cast (roster `M6`).
     *
     * TWO RESIDUALS, RECORDED RATHER THAN DISCOVERED LATER, both the same shape as `refusalFor()`'s.
     *
     *   1. `User` IS `Cachable`, so a fixture that raw-writes `users.type` or `users.created_by`
     *      with `DB::table()` and then drives one of these doors can be judged on the PRE-write row
     *      -- and under `CACHE_STORE=array` that stale read lives for the rest of the test. This is
     *      a hazard for TEST AUTHORS rather than for production: there is no raw write to `users`
     *      in production code. Write such a fixture through Eloquent, or `(new User)->flushCache()`.
     *      `merchantTenantRoot()` performs a second such read for the ROOT row, so both the named
     *      row and its employer are exposed to it.
     *   2. The storefront WEB renderer resolves a review's author against `customers`
     *      ({@see ProductReviews}, limb (b)), while this family's column is a `users` id -- the
     *      conflation that made the per-writer split necessary in the first place, and which
     *      `ProductReviews` already records as a named residual. This guard does not change that in
     *      kind: it only narrows what the column may hold to this tenant, so a within-tenant
     *      mis-attribution stays possible and a CROSS-tenant one no longer is. A hand-crafted
     *      request could previously put a real `customers` id here and have the web renderer print
     *      that shopper's first name; it now cannot, which is a disclosed narrowing of a capability
     *      no shipped surface offers -- `CreateReview()`'s roster is `users` rows and the admin app
     *      posts its own id.
     *
     * @param  Store|null  $store      the store the review belongs to, from `resolveOwnedStore()` --
     *                                 the ROW rather than the id, because the tenant root is read off
     *                                 it and a caller holding only an id has not proved ownership
     * @param  mixed  $postedUserId    as posted
     */
    public static function authorRefusalFor(?Store $store, $postedUserId): ?string
    {
        if (empty($postedUserId)) {
            return null;
        }

        $message = __('The selected reviewer is not a user of this store.');

        $userId = filter_var($postedUserId, FILTER_VALIDATE_INT);

        if ($store === null || $userId === false || $userId <= 0) {
            return $message;
        }

        $tenantRoot = filter_var($store->created_by, FILTER_VALIDATE_INT);

        /* A store whose creator cannot be read roots no tenant, so nobody is inside it. */
        if ($tenantRoot === false || $tenantRoot <= 0) {
            return $message;
        }

        /*
         * `withoutGlobalScopes()` for `UserPolicy::tenantRootIsAMerchant()`'s own stated reason:
         * `User` is absent from `config/tenancy.php`'s `scoped_models` so there is no scope to drop
         * today, but a future one must not be able to turn this read into null and have the caller
         * read that as "yes". A row that cannot be read at all is refused, which is fail-closed.
         */
        $named = User::withoutGlobalScopes()->whereKey($userId)->first();

        if ($named === null) {
            return $message;
        }

        if ((int) $named->id === $tenantRoot) {
            return null;
        }

        return UserPolicy::merchantTenantRoot($named) === $tenantRoot ? null : $message;
    }
    /**
     * WHAT ADDRESS, IF ANY, MAY THIS REVIEW PUBLISH FOR ITS AUTHOR? `''` WHEN THE ANSWER IS NONE.
     * ---------------------------------------------------------------------------------------------
     * `GAP-335-R1` / `CUST-005`. **THE READER HALF OF THE SAME COLUMN, AND IT NEEDED NO ATTACKER.**
     *
     * `GAP-335` closed the two admin-API doors that could WRITE a foreign author. It could not
     * remove the rows already written, and it left a passive exposure that needed no request at all:
     * `2024_03_19_104643_add_user_id_column_in_testimonials_table.php` declares
     * `integer('user_id')->default(1)` and `TestimonialController::store()` assigned nothing, so
     * **every review a merchant published from their own panel carried `user_id = 1` -- the PLATFORM
     * OPERATOR** -- and both storefront product-detail doors served `UserData->email` for it.
     * Measured before this method existed, one ordinary panel write and one ordinary read:
     * `DB::table('testimonials')` -> `{"title":"PANEL ROW", ... ,"user_id":1}`, then
     * `POST api/<slug>/product-detail` and `-guest` -> `"user_email":"<the operator's address>"`.
     *
     * THE DECISION (integrator, delegated product authority, 2026-12-14): **a review's `user_email`
     * is disclosed ONLY when its author resolves to a user of that review's own store; otherwise the
     * field is PRESENT and EMPTY.** Both halves were wanted -- the writer stopped creating the row
     * AND the reader stopped disclosing -- because only the reader covers the legacy population, and
     * a migration over live review rows is not something this row is authorised to write.
     *
     * **IT CALLS `authorRefusalFor()` RATHER THAN HOLDING A SECOND COPY OF THE PREDICATE, AND THAT
     * IS THE WHOLE POINT OF THIS CLASS.** The class exists because six writers of
     * `testimonials.product_id` each spelled the same question inline and the sixth drifted; a READER
     * carrying its own copy of *"is this user a user of this store"* would be that same defect with a
     * different column and a different direction. So the shared one is not WIDENED -- its signature
     * and behaviour are untouched, because it answers for a writer holding a POSTED id and an
     * already-ownership-checked `Store`, while this answers for a STORED row whose own `store_id`
     * must be resolved first and whose question is *"may this be published"*, not *"may this be
     * saved"*. A `null` refusal is read as permission. One consequence is worth having: the reader's
     * cases notice a mutation to any limb of the writer's predicate
     * (`tests/Support/bin/mutate-gap335r1-review-author-disclosure.py`, M3-M7).
     *
     * **THE STORE IS THE REVIEW'S OWN, NOT THE PAGE'S.** `product_detail()` reads reviews by
     * `product_id` alone, resting on the product having been store-verified, so the row it is
     * printing may carry a different `store_id` (the forged population `GAP-193` closed at the
     * writers). Judging the author against the REVIEW's store makes the field a property of the row
     * rather than of who asked for it, so the same row cannot answer two things at two doors. The
     * residual that leaves is named in the test file and is strictly smaller than the one closed.
     *
     * **FAIL-CLOSED ON AN UNREADABLE STORE.** `testimonials.store_id` is NULLABLE and legacy rows
     * carry NULL (`Testimonial::AvregeRating()` includes them deliberately, and its docblock records
     * why). A review that belongs to no readable store roots no tenant, so no author is inside it;
     * `authorRefusalFor()` already refuses a null `Store` for exactly this reason.
     *
     * **`''` AND NEVER `null`, AND THE KEY IS NEVER REMOVED.** Both emitters already answered
     * `!empty($Review->UserData->email) ? $Review->UserData->email : ''`, so an empty STRING is a
     * value every existing client has always been able to receive; a removed key or a `null` where a
     * string was is a breaking change for the storefront API. The shipped admin app was read rather
     * than assumed -- `StoreSyria_app98` contains no reference to `product_Review` or to a review
     * `user_email` at all -- and the web storefront renders reviews through
     * {@see \App\Support\Commerce\ProductReviews}, which never touches this relation.
     *
     * **AN EMPTY AUTHOR IS REFUSED HERE AND IS *NOT* A REFUSAL IN `authorRefusalFor()`**, which is
     * the one place the two deliberately disagree. For the writer, an absent `user_id` means *leave
     * the optional column alone*; for the reader it means *there is nobody to publish*. Relying on
     * `UserData` resolving no row for `0` would get the same answer today by accident, so it is
     * asked explicitly.
     *
     * @param  Testimonial|null  $review  the stored row, never a request value
     * @return string  the author's address, or `''` -- never null
     */
    public static function authorEmailFor(?Testimonial $review): string
    {
        if ($review === null || empty($review->user_id)) {
            return '';
        }

        $storeId = filter_var($review->store_id, FILTER_VALIDATE_INT);

        /*
         * `withoutGlobalScopes()` for the reason the `users` read inside `authorRefusalFor()` gives:
         * `Store` is absent from `config/tenancy.php`'s `scoped_models` so there is no scope to drop
         * today, but a future one must not be able to turn this read into null and have a caller
         * read that as "no tenant to check against". An unreadable store refuses, which is
         * fail-closed -- and `Store` is `Cachable`, so repeating this read down a review loop is a
         * cache hit rather than a query per row.
         */
        $store = ($storeId === false || $storeId <= 0)
            ? null
            : Store::withoutGlobalScopes()->whereKey($storeId)->first();

        if (self::authorRefusalFor($store, $review->user_id) !== null) {
            return '';
        }

        $email = $review->UserData?->email;

        return empty($email) ? '' : (string) $email;
    }
}
