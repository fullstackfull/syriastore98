<?php

namespace App\Support\Commerce;

use App\Models\Customer;
use App\Models\Testimonial;
use App\Models\Utility;
use App\Scopes\StoreScope;
use Illuminate\Support\Collection;

/**
 * THE REVIEWS A SHOPPER MAY READ ON ONE PRODUCT PAGE. ONE DEFINITION, ONE PLACE.
 * =================================================================================================
 * `CUST-005` — «التقييمات الموثقة والأسئلة والمفضلة» / *verified reviews, questions and wishlists*
 * (`docs/development/master-plan/DECISION-ID-REGISTER.md`, section 03-B).
 *
 * -------------------------------------------------------------------------------------------------
 * THE GAP THIS CLOSES
 * -------------------------------------------------------------------------------------------------
 *
 * The storefront had **no per-review surface at all**. `front_end/pages/product-detail.blade.php`
 * carried exactly one piece of rating markup — a five-star block printing `products.average_rating`
 * — and that block is commented out. So a shopper was told a product scores 4 and could not read
 * one word of why. Everything the verified badge needs already existed and had no reader:
 * `testimonials.verified_purchase` / `verified_order_id` (`GAP-312`'s migration),
 * {@see \App\Support\Commerce\VerifiedPurchase} (the fact), both storefront writers stamping it,
 * and `App\DataTables\TestimonialDataTable`'s badge for the MERCHANT. The shopper — the person the
 * requirement is about — was the one party who could not see any of it.
 *
 * -------------------------------------------------------------------------------------------------
 * 1. `store_id` IS EXPLICIT AND IS THE WHOLE CONTROL — NOT DEFENCE IN DEPTH
 * -------------------------------------------------------------------------------------------------
 *
 * `Testimonial` carries **no** `StoreScope` and is absent from `config/tenancy.php`'s
 * `scoped_models`; `CLAUDE.md` §1 lists it in the "no scope at all" row. A read keyed on
 * `product_id` alone therefore returns **every tenant's** rows, which is not hypothetical here:
 * `GAP-313` measured a merchant planting a review on another store's product, and `GAP-242` a bare
 * `find($id)` deleting any store's review. The predicate below is the only thing between store B's
 * row and store A's public page.
 *
 * The caller passes the store **from the route** (`HomeController::product_detail()` has already
 * resolved `getStore($storeSlug)`), never from `getCurrentStore()` or `auth()`: those read the
 * DEFAULT `web` guard, which is null for a shopper and — for a shopper who also holds a panel login
 * — answers for *that merchant's* store (`CLAUDE.md` §1; P1-SEC-71 stored ticket edits in a folder
 * no store's id is part of for exactly this reason).
 *
 * -------------------------------------------------------------------------------------------------
 * 2. `status = 1`, WHICH IS THE WEB STOREFRONT'S OWN ESTABLISHED RULE
 * -------------------------------------------------------------------------------------------------
 *
 * Not a new moderation policy. `HomeController::landing_page()` already reads this table as
 * `where('store_id', …)->where('status', 1)`, both storefront writers hard-code `status = 1`, and
 * the merchant panel's form offers the merchant a status — which is the whole point of their having
 * one. (`Api\ApiController::random_review()` deliberately does NOT filter it, and its own comment
 * records that the two surfaces disagree and that reconciling them is a behaviour decision. This
 * class follows the **web storefront**, which is the surface it renders.)
 *
 * -------------------------------------------------------------------------------------------------
 * 3. THE AUTHOR IS **NEVER** RESOLVED THROUGH `users`, AND THAT IS THE SHARP EDGE HERE
 * -------------------------------------------------------------------------------------------------
 *
 * `testimonials.user_id` is written by two writer families that mean two different tables by it:
 *
 *     Api\ApiController::product_rating()   $review->user_id = $customer->id     -> customers.id
 *     Api\ApiController::add_review()       $Testimonial->user_id = $customer->id -> customers.id
 *     TestimonialController::store()        (int) \Auth::id()                      -> users.id
 *
 * (It ASSIGNED NOTHING until `GAP-335-R1`, 2026-12-14, and
 * `2024_03_19_104643_add_user_id_column_in_testimonials_table.php` declares
 * `integer('user_id')->default(1)` -- so every panel review carried user id 1, the PLATFORM
 * OPERATOR, and the admin API published that address as `user_email` with no attack at all.
 * `add_review`'s own comment records the same consequence for the storefront writer it fixed:
 * *"every review written here claimed to be from user id 1"*. The DEFAULT is unchanged; what
 * changed is the writer and the reader.)
 *
 * `Testimonial::UserData()` is `hasOne(User::class, 'id', 'user_id')` — the platform-wide,
 * **unscoped** operators-and-merchants table. `Api\ApiController::product_detail()` serves
 * `UserData->name` off it, and served `UserData->email` too until `GAP-335-R1` narrowed the address
 * to authors of the review's own store (2026-12-14) — the NAME is still unnarrowed, which is that
 * row's named residual. That relation is the cross-tenant PII read primitive `GAP-335` names:
 * printing it on a PUBLIC product page would publish a rival merchant's name to anonymous visitors,
 * selected by nothing but a shared integer.
 *
 * So this class never touches that relation. It resolves the author as:
 *
 *     a) `testimonials.username`, when the merchant typed one (the panel writer's own field); else
 *     b) the `customers` row with that id **in this store** — soft-deletes respected, `StoreScope`
 *        removed explicitly rather than relied on (`null_tenant => 'open'` means the scope adds NO
 *        predicate for an anonymous storefront request, and for a merchant browsing a storefront
 *        while signed into their panel it would add the WRONG one); else
 *     c) null, which the view prints as a neutral translated label.
 *
 * ONLY THE FIRST NAME IS PUBLISHED. A review is public and permanent; a surname and an e-mail are
 * not needed to establish who wrote it, and the admin API's habit of attaching an address to a
 * review is the thing above.
 *
 * **THE ONE RESIDUAL, NAMED RATHER THAN HIDDEN.** A merchant-panel review that carries no
 * `username` holds a `users` id in a column limb (b) reads as a `customers` id, so limb (b) can
 * resolve it to the `customers` row with that id **of the same store** if one exists. That is a
 * within-tenant mis-attribution, never a cross-tenant leak (limb (b)'s store predicate forecloses
 * that), and it cannot be told apart from a genuine storefront review by that customer using
 * anything the row records — the two writer families share one column and mean different tables by
 * it. **The id in question used to be 1 for every such row (the migration default); since
 * `GAP-335-R1` it is the panel principal's own `users.id`, so the residual is unchanged in KIND and
 * its target moved.** Narrowing limb (b) to rows whose
 * `verified_purchase` is non-null would fix it and would simultaneously lose the author of every
 * storefront review written before `GAP-312`'s migration, which is the larger population. Recorded
 * here so that a future writer-level fix (a `source` column, say) has the argument to hand.
 *
 * -------------------------------------------------------------------------------------------------
 * 4. THE PAGE IS BOUNDED
 * -------------------------------------------------------------------------------------------------
 *
 * {@see self::MAX_RENDERED} caps what one page paints. `theme_common_table.blade.php`'s own
 * question list does the same thing with `take(4)` and a "Load More" door. There is no equivalent
 * door for reviews yet, so the cap is generous rather than tight; a product with more reviews than
 * this shows its most recent ones and says how many there are in total. Unbounded would let one
 * product's review history decide the weight of a public page.
 *
 * -------------------------------------------------------------------------------------------------
 * 5. WHAT THIS DELIBERATELY DOES NOT DO
 * -------------------------------------------------------------------------------------------------
 *
 * It does not gate, write, moderate or aggregate. Whether a review *requires* a completed purchase
 * is owner decision `J19` on an engineering-complete phase and
 * `Gap193ReviewPurchaseGateAndTenancyTest` pins its deliberate absence. It does not touch
 * `products.average_rating`, whose five-star block stays commented out, and it adds no
 * `aggregateRating` structured data —
 * {@see \App\Support\Storefront\StorefrontSeo::productStructuredData()} explains why that column is
 * not a thing to claim to a crawler, and nothing here changes that reasoning: the reviews are now
 * visible, the unverified COLUMN they would be summarised by is not.
 *
 * @see \App\Support\Commerce\VerifiedPurchase            the fact the badge reports
 * @see \App\Support\Commerce\ReviewTargetOwnership       the sibling predicate on this table
 * @see \Tests\Feature\Storefront\StorefrontProductReviewsRenderTest
 */
final class ProductReviews
{
    /** The most reviews one product page paints. See §4 of the docblock. */
    public const MAX_RENDERED = 20;

    /**
     * This store's published reviews of this product, newest first, ready to render.
     *
     * Every element carries every key, always, so a Blade read cannot raise an undefined-index
     * warning — which Laravel's handler promotes to an ErrorException, i.e. HTTP 500 on an ordinary
     * product page (the shape `GAP-247` produced on this very view).
     *
     * @param  mixed  $productId  the product being shown, already store-verified by the caller
     * @param  mixed  $storeId    the store, FROM THE ROUTE — never `getCurrentStore()`
     * @return Collection<int, array{
     *     id:int, rating:int, title:string, body:string, author:?string,
     *     date:string, iso:string, verified:bool
     * }>
     */
    public static function forProduct($productId, $storeId): Collection
    {
        $productId = self::positiveInt($productId);
        $storeId = self::positiveInt($storeId);

        if ($productId === null || $storeId === null) {
            return collect();
        }

        $rows = Testimonial::query()
            ->where('store_id', $storeId)
            ->where('product_id', $productId)
            ->where('status', 1)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::MAX_RENDERED)
            ->get(['id', 'user_id', 'username', 'rating_no', 'title', 'description', 'created_at', 'verified_purchase']);

        $names = self::customerFirstNames($rows->pluck('user_id')->all(), $storeId);
        $dateFormat = self::dateFormatFor($storeId);

        return $rows->map(static function ($row) use ($names, $dateFormat): array {
            $typed = trim((string) ($row->username ?? ''));
            $customerId = self::positiveInt($row->user_id);

            return [
                'id' => (int) $row->id,
                /* The column is `integer` and the panel accepts whatever was posted; clamp rather
                   than trust it, so the star loop below cannot be asked for 400 icons. */
                'rating' => max(0, min(5, (int) $row->rating_no)),
                'title' => (string) ($row->title ?? ''),
                'body' => (string) ($row->description ?? ''),
                'author' => $typed !== ''
                    ? $typed
                    : ($customerId === null ? null : ($names[$customerId] ?? null)),
                'date' => $row->created_at === null
                    ? ''
                    : (string) Utility::formatMomentForLocale($row->created_at, $dateFormat),
                /*
                 * The machine-readable half of `<time datetime="…">`. ISO-8601, never translated —
                 * `formatMomentForLocale()` renders Arabic month names and Eastern Arabic digits
                 * for an `ar` locale, which is right for the human half and unparseable as a date.
                 */
                'iso' => $row->created_at === null
                    ? ''
                    : (string) \Illuminate\Support\Carbon::parse($row->created_at)->toDateString(),
                /*
                 * A STRICT BOOLEAN. The column's three states are not three states of the badge:
                 * `1` earns one; `0` (assessed, bought nothing) and NULL (nobody looked — every row
                 * predating the column, and every merchant-panel row) earn none. Same collapse as
                 * `Api\ApiController::product_detail()` applies for the Flutter client, so the two
                 * surfaces cannot disagree about what the badge means.
                 */
                'verified' => ((int) $row->verified_purchase) === 1,
            ];
        })->values();
    }

    /** How many published reviews this product has in total, which may exceed what is painted. */
    public static function countForProduct($productId, $storeId): int
    {
        $productId = self::positiveInt($productId);
        $storeId = self::positiveInt($storeId);

        if ($productId === null || $storeId === null) {
            return 0;
        }

        return Testimonial::query()
            ->where('store_id', $storeId)
            ->where('product_id', $productId)
            ->where('status', 1)
            ->count();
    }

    /**
     * `customers.id` => first name, for the ids given, **in this store only**.
     *
     * One query rather than one per review. `withoutGlobalScope(StoreScope::class)` and then an
     * explicit predicate, because the scope is not a control here: `null_tenant => 'open'` adds
     * nothing for an anonymous visitor, and for a merchant browsing a storefront while signed into
     * their own panel it would add a predicate for the WRONG store and silently blank every author.
     * `SoftDeletingScope` is deliberately LEFT ON — a deleted account stops naming its reviews.
     *
     * @param  array<int, mixed>  $ids
     * @return array<int, string>
     */
    private static function customerFirstNames(array $ids, int $storeId): array
    {
        $clean = [];
        foreach ($ids as $id) {
            $int = self::positiveInt($id);
            if ($int !== null) {
                $clean[$int] = $int;
            }
        }

        if ($clean === []) {
            return [];
        }

        $names = [];

        $customers = Customer::withoutGlobalScope(StoreScope::class)
            ->where('store_id', $storeId)
            ->whereIn('id', array_values($clean))
            ->get(['id', 'first_name']);

        foreach ($customers as $customer) {
            $name = trim((string) $customer->first_name);

            if ($name !== '') {
                $names[(int) $customer->id] = $name;
            }
        }

        return $names;
    }

    /**
     * The store's own date format, read with the store passed EXPLICITLY.
     *
     * `Utility::dateFormat()` would do this, but it calls `GetValueByName()` with no store, which
     * falls back to `getCurrentStore()` first — the `web` guard again. A shopper would get the
     * right answer by accident and a merchant browsing someone else's shop would get their own
     * store's format. The shipped default is `Utility::$settings`' own `'M j, Y'`.
     */
    private static function dateFormatFor(int $storeId): string
    {
        $format = trim((string) Utility::GetValueByName('site_date_format', $storeId));

        /* `formatMomentForLocale('')` answers '' by design, so an unset row must not reach it. */
        return $format !== '' ? $format : 'M j, Y';
    }

    /**
     * A strictly-validated positive integer, or null.
     *
     * `filter_var` rather than `is_numeric` or a cast, for the reason {@see VerifiedPurchase}
     * records: MySQL coerces `'5abc'` to 5 in a `WHERE`, and a cast turns junk into 0 — which is a
     * `store_id` some rows really carry.
     */
    private static function positiveInt($value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (! is_string($value) && ! is_float($value)) {
            return null;
        }

        $int = filter_var(is_float($value) ? (string) $value : trim($value), FILTER_VALIDATE_INT);

        return ($int === false || $int <= 0) ? null : $int;
    }
}
