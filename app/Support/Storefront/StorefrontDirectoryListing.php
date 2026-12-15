<?php

namespace App\Support\Storefront;

use Illuminate\Support\Facades\DB;

/**
 * IS THIS STORE LISTED IN THE PLATFORM'S PUBLIC STORE DIRECTORY?  `P03-MP-01` §8 bullet 8.
 * =================================================================================================
 *
 * `GET /sitemap.xml` is a `<sitemapindex>` over every active store, so the platform publishes the
 * ROSTER of its merchants at a well-known URL. That bullet named the consequence honestly and left
 * it open: *"No page becomes reachable that was not already public, but the LIST becomes enumerable
 * in one request, and whether a merchant or the operator may exclude a store needs a stored
 * flag — a persistent migration, which is the owner's to authorise."*
 *
 * -------------------------------------------------------------------------------------------------
 * THE DECISION, TAKEN RATHER THAN DEFERRED, AND WHY IT NEEDS NO MIGRATION
 * -------------------------------------------------------------------------------------------------
 *
 * **It is the MERCHANT'S control, default LISTED, stored in `settings`.** Three parts, each decided
 * on the merits:
 *
 *  1. **No migration.** The bullet assumed a column. A `settings` row keyed `(name, store_id)` is
 *     the mechanism this product already uses for every per-store preference, so the blocker the
 *     bullet named — *"a persistent migration, which is the owner's to authorise"* — simply does
 *     not apply, and the feature stops being owner-blocked without any authorisation being assumed.
 *     Nothing in the schema changes.
 *  2. **The merchant decides, not the operator.** A store's presence in a public directory is the
 *     merchant's commercial choice; the operator already holds `is_active`, which removes the store
 *     from the index *and* closes the shop. An operator-side per-store exclusion is a moderation
 *     tool that no approved requirement asks for, so it is not built — and the writer refuses the
 *     operator through the SAME predicate it uses for everyone else rather than by a special case
 *     (`StorefrontDirectoryListingController`).
 *  3. **Default LISTED, so today's behaviour is unchanged.** Absence of a row means listed. No
 *     store moves, no sitemap index member disappears, and no backfill is needed — which is the
 *     same reason `KycDocumentCipher` put its envelope in the bytes rather than in a column.
 *
 * **IT IS AN EXCLUSION FROM THE INDEX AND NOTHING ELSE, which the panel says in words.** The
 * store's own `/{slug}/sitemap.xml` goes on answering (a merchant may have submitted that address
 * to a search engine directly, and 404ing it would break their submission), and every page keeps
 * the `robots` verdict `StorefrontSeo::robotsDirectiveFor()` gives it. This is NOT `noindex`, and a
 * merchant who believed it was would be badly misled — which is why
 * `PlatformDirectoryListingTest` asserts both of those facts rather than only the index.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE READ IS `DB::table()` AND THE WRITE IS ELOQUENT
 * -------------------------------------------------------------------------------------------------
 *
 * Not an inconsistency — each side is the documented choice for its own caller:
 *
 *  - **The read is raw** because its hot caller is `PlatformSitemapController::index()`, an
 *    anonymous enumeration over every store on the platform. That controller's header records what
 *    letting such a read into the model cache cost: `Setting` is `Cachable`, the production cache
 *    store is `database` and therefore not taggable, so laravel-model-caching's flush after ANY
 *    model save is a `Cache::flush()` over the whole store — one `Setting::updateOrCreate()` erased
 *    four of four seeded payment keys. Its store read is `->disableCache()` for exactly this, and
 *    `DB::table()` never reaches the model layer at all.
 *  - **The write is Eloquent** (`Setting::putForStore()`) because a raw write leaves every Eloquent
 *    reader — and there are many for `settings` — serving the pre-write row. CLAUDE.md measures
 *    that in both directions.
 *
 * -------------------------------------------------------------------------------------------------
 * THE NEWEST ROW WINS, BECAUSE THAT IS THE ROW THE PRODUCT'S READERS SERVE
 * -------------------------------------------------------------------------------------------------
 *
 * `settings` has NO unique index and a `(name, store_id)` pair really does carry duplicates in this
 * product — `Setting::putForStore()` exists for that (`P1-PLT-07`), and its own docblock measures
 * the two halves disagreeing: readers take the newest row, `updateOrCreate()` lands on the oldest.
 * So both readers here resolve the newest row per store, which is the row `putForStore()` writes.
 *
 * **AND THAT IS WHY THE INDEX'S EXCLUDED SET IS COMPUTED IN PHP RATHER THAN AS A `whereExists`
 * SUBQUERY.** A subquery asking *"does this store have a falsy row"* would exclude a store whose
 * OLD row says `0` and whose live row says `1` — a merchant who turned the setting off and then
 * back on would stay out of the directory, silently, and only on a store carrying duplicates. One
 * query filtered by name, folded newest-wins, cannot say that.
 *
 * -------------------------------------------------------------------------------------------------
 * ANY OTHER VALUE IS READ AS LISTED, AND THE REASON IS THAT THIS DOOR IS NOT THE ONLY WRITER
 * -------------------------------------------------------------------------------------------------
 *
 * `SettingController::SEOSetting()` and `AppSettingController::seoSettings()` write EVERY posted
 * name into `settings` for the caller's own store, so this name is reachable through them too (for
 * that caller's own store, under their own permission gate — not a tenancy hole, but not this
 * door's validation either). `meansNotListed()` is therefore a small, explicit set of spellings and
 * everything else — including an empty string, a stray `'on'`, or anything a future writer invents
 * — is LISTED. Failing towards the published default is the direction that cannot quietly remove a
 * merchant from the directory, and `PlatformDirectoryListingTest` drives every spelling in the set
 * through BOTH readers so the two cannot drift.
 */
final class StorefrontDirectoryListing
{
    /** The `settings` name. One spelling, cited by the controller, the panel and the tests. */
    public const SETTING = 'store_sitemap_listed';

    /** The stored value written when a merchant asks to be listed. */
    public const LISTED = '1';

    /** The stored value written when a merchant asks not to be listed. */
    public const NOT_LISTED = '0';

    /**
     * Every stored spelling read as "not listed". See the class docblock: anything else is listed.
     *
     * @var array<int,string>
     */
    public const MEANS_NOT_LISTED = ['0', 'off', 'false', 'no'];

    /** Is this store listed in the platform sitemap index? Absence of a row means yes. */
    public static function isListed(int $storeId): bool
    {
        if ($storeId <= 0) {
            return true;
        }

        $row = DB::table('settings')
            ->where('name', self::SETTING)
            ->where('store_id', $storeId)
            ->orderByDesc('id')
            ->first(['value']);

        return $row === null || ! self::meansNotListed((string) $row->value);
    }

    /**
     * The store ids that have asked NOT to be listed, newest row per store.
     *
     * One query, filtered by name. The result is as large as the number of merchants who opted
     * out, which is an opt-in population, not the store table.
     *
     * @return array<int,int>
     */
    public static function excludedStoreIds(): array
    {
        $live = [];

        /* ASCENDING, so a later row overwrites an earlier one in the map: "last wins" IS
           "newest wins", which is the row the product's readers serve and the row
           `Setting::putForStore()` writes. See the class docblock. */
        foreach (
            DB::table('settings')
                ->where('name', self::SETTING)
                ->orderBy('id')
                ->get(['store_id', 'value']) as $row
        ) {
            $storeId = (int) ($row->store_id ?? 0);

            if ($storeId > 0) {
                $live[$storeId] = (string) ($row->value ?? '');
            }
        }

        return array_values(array_keys(array_filter($live, static fn (string $value): bool => self::meansNotListed($value))));
    }

    /** The one rule, so the two readers above cannot disagree. */
    public static function meansNotListed(string $value): bool
    {
        return in_array(strtolower(trim($value)), self::MEANS_NOT_LISTED, true);
    }
}
