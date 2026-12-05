<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * `PRD-006` — a manual or smart product collection.
 *
 *     PRD-006  مجموعات منتجات يدوية وذكية وربطها بالثيمات.
 *              Manual and smart product collections, linked to themes
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * NOT `Cachable`, AND IT IS A MEASURED DECISION RATHER THAN A CONVENTION
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * CLAUDE.md's census tells a reader to ASSUME a model in `app/Models/` is cached, so an exception
 * needs a reason that is true. This one has two, and the first is measured:
 *
 *   1. **Membership is written with `sync()`, which is a PIVOT write.** `BelongsToMany::sync()`
 *      reaches the query builder for `product_collection_products` directly; it is not a write on
 *      THIS model and fires none of this model's events.
 *      `tests/Feature/Commerce/ProductCollectionCacheTest` measures what that does to a cached
 *      `->products` relation, in both directions. The same distinction CLAUDE.md records for
 *      `Model::query()->decrement()` versus `DB::table()` applies here, and the answer is not
 *      guessable from either.
 *   2. **A smart collection is a QUERY, not a row.** `ProductCollectionResolver` runs the rules
 *      against `products` on every read, so caching the collection row would cache the question
 *      and not the answer — it buys nothing and makes the stale-membership hazard harder to reason
 *      about.
 *
 * Making it `Cachable` purely to stay off CLAUDE.md's exception list is explicitly not acceptable
 * there, and would reintroduce exactly the stale read `AuditLog` exists to avoid.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * NO `BelongsToStore`, AND NOT ON `config/tenancy.php`'s `scoped_models`
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `StoreScope::isActiveFor()` short-circuits for a model that is not allowlisted, and
 * `null_tenant => 'open'` adds no predicate when no tenant resolves — so the scope would be
 * decoration here. The EXPLICIT `store_id` predicate that
 * {@see \App\Services\ProductCollectionResolver} writes into every statement is the control of
 * record, and the storefront reads these rows with no authenticated principal at all, which is the
 * one case a global scope can never cover. Classified, with this reason, in
 * `tests/Feature/Tenancy/TenantModelClassificationTest::doNotScopeDespiteHavingTheColumn()`.
 *
 * **SO A BARE `ProductCollection::find($id)` REACHES EVERY TENANT'S COLLECTIONS** — exactly as
 * `Product::find($id)` does, which is the S19 stock drain. Read through the resolver, or write the
 * predicate yourself.
 */
class ProductCollection extends Model
{
    use HasFactory;

    protected $fillable = [
        'store_id',
        'name',
        'slug',
        'kind',
        'description',
        'status',
        'rule_match',
        'rules',
        'product_sort',
        'created_by',
    ];

    protected $casts = [
        'rules' => 'array',
        'status' => 'integer',
        'store_id' => 'integer',
        'created_by' => 'integer',
    ];

    /**
     * The manually chosen members, in the merchant's own order.
     *
     * NO STORE PREDICATE HERE, DELIBERATELY. A relation cannot know which store is asking, and a
     * half-safe relation is worse than an obviously unsafe one because it reads as a control. The
     * predicate belongs to {@see \App\Services\ProductCollectionResolver::products()}, which holds
     * the collection row and therefore its store. The pivot's own unique key already makes a
     * second membership row for one product impossible.
     */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(
            Product::class,
            'product_collection_products',
            'collection_id',
            'product_id'
        )->withPivot(['position', 'store_id'])->withTimestamps();
    }

    public function placements(): HasMany
    {
        return $this->hasMany(ProductCollectionPlacement::class, 'collection_id');
    }

    public function isSmart(): bool
    {
        return $this->kind === \App\Support\Catalogue\CollectionKind::SMART;
    }
}
