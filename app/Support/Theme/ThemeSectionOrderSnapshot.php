<?php

namespace App\Support\Theme;

use App\Models\ThemeCustomizeOrder;

/**
 * SECTION ORDERING INSIDE A THEME VERSION SNAPSHOT.  `P03-B-06`, the snapshot half.
 * =================================================================================================
 *
 * WHAT WAS MISSING, AND IT IS THE HALF THE ROW'S OWN ACTION NAMES SECOND. `P03-B-06`'s next action
 * is *"decide whether to make the three `main_file.blade.php` templates consume
 * `ThemeCustomizeOrder` **(and add ordering to the version snapshot)**"*. The first half shipped on
 * 2026-11-26 -- `StorefrontSectionOrder` plus a `@push`/`@stack` sequence in all three
 * `main_file.blade.php`, so a saved ordering really does change the rendered home page. The second
 * half did not, and `P03-M3-01`'s own next action says so: *"fold ordering into the snapshot if and
 * when `P03-B-06` is closed."*
 *
 * MEASURED BEFORE THIS CLASS EXISTED: `grep` for `ThemeCustomizeOrder`, `theme_customize_orders`
 * and `order` across `app/Services/Theme/` returned NOTHING. So a theme version -- the thing the
 * product calls a published snapshot, carries a `payload_hash` as immutability evidence, and offers
 * a ROLLBACK to -- recorded `theme_customizes` and nothing else. The consequence a merchant meets:
 *
 *     publish version 3  ->  reorder the home page  ->  roll back to version 3
 *     the settings return; the ORDER DOES NOT.
 *
 * The shop then renders a layout that no version describes, and the rollback has silently not
 * restored what was published. That is the same class of defect as the reorder screen itself had --
 * a control that reports success and does not do what it says.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE ORDERING GOES INSIDE `theme_versions.payload` AND NOT IN A NEW COLUMN.
 *
 * A new column cannot be covered by the existing immutability evidence. `ThemeVersion::hashIsIntact()`
 * is `hash('sha256', $this->payload) === $this->payload_hash`, and `apply()` refuses to publish a
 * version whose hash no longer matches, *"because a payload altered outside this service -- by an
 * import, a restore, or a raw UPDATE -- would put unverified content on a live storefront under a
 * version number that claims to vouch for it."* Ordering in a second column would sit entirely
 * outside that sentence. Widening the hash to cover both columns is worse still: EVERY EXISTING ROW
 * WOULD FAIL `hashIsIntact()`, so a merchant could no longer publish a draft they already saved --
 * a regression against live data, to add a feature.
 *
 * Inside the payload, the ordering is hashed with everything else, every existing row keeps its
 * intact hash (no reserved keys, so `split()` finds no orderings and `restore()` writes nothing),
 * and the snapshot is one self-describing object again.
 *
 * THE RESERVED PREFIX CANNOT COLLIDE WITH A THEME FIELD. It contains a colon and a double
 * underscore; `ThemeFieldCatalogReservedKeyTest` asserts that no shipped theme declares a field
 * whose name starts with it, in both directions, so a collision becomes a red test rather than an
 * ordering string silently overwriting a merchant's setting.
 *
 * -------------------------------------------------------------------------------------------------
 * THE EDITOR FORM CANNOT WRITE AN ORDERING THROUGH THIS, AND THAT IS DELIBERATE.
 *
 * `ThemeCustomizeController::updateOrder()` validates a posted ordering against the theme: the page
 * must be one the theme declares AND marks `is_order`, and every token must be in *"what the theme
 * declares in `orders`"* UNION *"the sections that really exist"*. That rule exists because the
 * posted values used to go into the row unexamined.
 *
 * A draft save posts a settings bag, so the question is what happens to a reserved key in it.
 * `ThemeConfigurationService` captures the ordering from the TABLE and never from that bag, so the
 * snapshot records what the merchant really saved through the validated writer.
 *
 * AND THE BOUNDARY THAT ENFORCES IT IS THE VALIDATOR, NOT THE STRIP -- which is the correction a
 * mutation forced on this paragraph. `ThemeSettingValidator::validate()` refuses any name the theme
 * does not declare, so a posted `__section_order__:home` is dropped there; deleting
 * `ThemeConfigurationService`'s `withoutReservedKeys()` call left the hostile case GREEN. The strip
 * is there so that a caller round-tripping a version's own payload is not told its own saved
 * ordering is an unknown field; `ThemeConfigurationService`'s own comment carries the measurement.
 * Stating the strip as the security control would have been a false claim in a write path.
 *
 * `restore()` re-checks the SHAPE anyway -- see its own note -- because a payload is bytes in a
 * column and defence in depth is the rule here.
 *
 * -------------------------------------------------------------------------------------------------
 * TENANCY. `theme_customize_orders` IS in `config/tenancy.php`'s `scoped_models` and
 * `BelongsToStore` registers `StoreScope`, so this model really is globally scoped -- a fact the
 * model's own docblock records getting backwards once. The explicit `store_id` predicate and
 * `withoutGlobalScopes()` stay anyway, for the reason `StorefrontSectionOrder` gives: the scope's
 * correctness here rests on `tenancy.enforcement_enabled`, on `tenancy.storefront_tenant_mode` and
 * on who is signed in -- three things outside this file, two of them operator-tunable -- and
 * CLAUDE.md's rule is that the scope must never be a handler's only tenant check. A publish can be
 * driven by a merchant, by their staff or by an operator who has named a store, and the three
 * resolve different tenants.
 *
 * `$storeId` MUST BE THE GATE-RESOLVED STORE, never request input: a predicate built from the
 * request would compare the caller's own two values rather than check a tenant.
 */
final class ThemeSectionOrderSnapshot
{
    /**
     * The reserved payload-key prefix. A colon and a double underscore, so it cannot be a theme
     * field name -- asserted, not assumed.
     */
    public const KEY_PREFIX = '__section_order__:';

    /** A page slug is one path segment, as `ThemeCustomizeController::orderablePage()` requires. */
    public const MAX_SLUG_LENGTH = 191;

    /** An ordering is a short comma-separated token list; the longest shipped one is 9 tokens. */
    public const MAX_ORDERS_LENGTH = 1024;

    /**
     * ONE STORE'S SECTION ORDERING FOR ONE THEME, as reserved payload keys.
     *
     * The precedence is `ThemeCustomizeOrder::resolveFor()`'s and `StorefrontSectionOrder`'s: a
     * theme-specific row wins, and a legacy `theme_id IS NULL` row is the fallback for a theme with
     * no row of its own. Captured that way because a snapshot has to record WHAT THE SHOP RENDERS,
     * and the legacy row is what it renders when there is no theme-specific one.
     *
     * NEVER THE REASON A PUBLISH OR A DRAFT SAVE FAILS. Same rule as
     * `StorefrontSectionOrder::savedOrdering()`: this read is incidental to the operation around
     * it, so a failure here returns an empty capture -- a snapshot without ordering, which is
     * exactly what every snapshot written before this class was -- rather than taking down the one
     * write the merchant asked for.
     *
     * @return array<string,string> reserved key => ordering string
     */
    public static function capture(?int $storeId, string $themeId): array
    {
        if ($storeId === null || $storeId <= 0 || $themeId === '') {
            return [];
        }

        try {
            $rows = ThemeCustomizeOrder::withoutGlobalScopes()
                ->where('store_id', $storeId)
                ->where(static function ($q) use ($themeId): void {
                    $q->where('theme_id', $themeId)->orWhereNull('theme_id');
                })
                ->get(['page_slug', 'theme_id', 'orders']);
        } catch (\Throwable $e) {
            report($e);

            return [];
        }

        $specific = [];
        $legacy = [];

        foreach ($rows as $row) {
            $slug = trim((string) $row->page_slug);
            $orders = trim((string) $row->orders);

            if (! self::slugIsWellFormed($slug) || ! self::ordersAreWellFormed($orders)) {
                continue;
            }

            if ($row->theme_id === null || (string) $row->theme_id === '') {
                $legacy[$slug] = $orders;
            } else {
                $specific[$slug] = $orders;
            }
        }

        /* `+` and not `array_merge`: the LEFT operand wins for a duplicate key, which is the
         * precedence rule -- theme-specific first, legacy as the fallback. */
        $resolved = $specific + $legacy;

        ksort($resolved, SORT_STRING);

        $out = [];

        foreach ($resolved as $slug => $orders) {
            $out[self::KEY_PREFIX . $slug] = $orders;
        }

        return $out;
    }

    /**
     * Separate a decoded payload into its theme settings and its section ordering.
     *
     * A payload written before this class has no reserved keys, so the second half is empty and
     * every existing version behaves exactly as it did.
     *
     * @param  array<array-key,mixed>  $payload
     * @return array{0: array<string,mixed>, 1: array<string,string>} [settings, pageSlug => orders]
     */
    public static function split(array $payload): array
    {
        $settings = [];
        $orders = [];

        foreach ($payload as $name => $value) {
            $name = (string) $name;

            if (! str_starts_with($name, self::KEY_PREFIX)) {
                $settings[$name] = $value;

                continue;
            }

            $slug = substr($name, strlen(self::KEY_PREFIX));

            if (self::slugIsWellFormed($slug) && self::ordersAreWellFormed((string) $value)) {
                $orders[$slug] = trim((string) $value);
            }
        }

        return [$settings, $orders];
    }

    /** Everything in `$payload` that is NOT a reserved ordering key. */
    public static function withoutReservedKeys(array $payload): array
    {
        return self::split($payload)[0];
    }

    /**
     * WRITE A SNAPSHOT'S ORDERING BACK, so a published or rolled-back version renders the layout it
     * recorded.
     *
     * UPSERT, NEVER REPLACE, and the rule is taken from the method this runs inside rather than
     * invented here: `ThemePublishingService::apply()` says *"What is live now but absent from this
     * snapshot -- reported, not deleted"*, because deleting a merchant's row to make the live state
     * match a snapshot is a destructive write this service did not need to make. A theme-specific
     * ordering for a page the snapshot does not name therefore stays.
     *
     * THEME-SPECIFIC ROWS ONLY. The write keys `(store_id, theme_id, page_slug)`, exactly as
     * `updateOrder()` does, so a legacy `theme_id IS NULL` row is never overwritten and keeps being
     * the fallback for whichever other theme has no row of its own. A legacy ordering captured for
     * THIS theme comes back as this theme's own row, which renders the same sequence -- the point
     * of a snapshot is the rendered result, and `StorefrontSectionOrder` reads both with the same
     * precedence.
     *
     * ELOQUENT AND NOT `DB::table()`. `ThemeCustomizeOrder` is `Cachable`, and CLAUDE.md records
     * three measured false readings from a raw write leaving Eloquent reads -- the storefront's own
     * read included -- serving the pre-write row for the rest of the process. The storefront reads
     * this table on every home-page render, so a raw write here is a published ordering that does
     * not paint.
     *
     * @param  array<string,string>  $orderings  pageSlug => ordering string
     * @return int how many rows were written
     */
    public static function restore(?int $storeId, string $themeId, array $orderings): int
    {
        if ($storeId === null || $storeId <= 0 || $themeId === '' || $orderings === []) {
            return 0;
        }

        $written = 0;

        foreach ($orderings as $slug => $orders) {
            $slug = (string) $slug;
            $orders = trim((string) $orders);

            /*
             * RE-CHECKED HERE EVEN THOUGH `split()` CHECKED. A payload is bytes in a `longtext`
             * column: `hashIsIntact()` proves nobody changed them since the service wrote them, and
             * says nothing about a row that arrived by an import or a restore with a matching hash
             * of its own. The shape check is cheap and this is a write to a table the storefront
             * renders from.
             *
             * The TOKENS are deliberately not validated against the theme's catalogue. That rule
             * lives in `ThemeCustomizeController::acceptableOrdering()`, where the posted value is
             * judged, and duplicating it here would couple this class to the theme JSON and give
             * the project a second copy of a rule that has already been measured as not matching
             * the themes' own shipped data. An unknown token is inert at render:
             * `StorefrontSectionOrder::permute()` drops any token that names no block of the page.
             */
            if (! self::slugIsWellFormed($slug) || ! self::ordersAreWellFormed($orders)) {
                continue;
            }

            /*
             * `withoutGlobalScopes()` ON THE UPSERT, AND IT IS NOT CAUTION -- IT WAS A MEASURED
             * DUPLICATE INSERT IN THE FIRST FORM OF THIS METHOD.
             *
             * A bare `ThemeCustomizeOrder::updateOrCreate()` runs through `StoreScope`, whose
             * admissible set is the CALLER's tenant: `{current_store}` plus the stores the signed-in
             * user created. A publish is for the GATE-RESOLVED store, which is not always one of
             * those -- an operator who has named a merchant's store, staff, or a merchant
             * publishing a store that is not their `current_store`. The scope then narrowed the
             * lookup to nothing, `updateOrCreate` found no row and INSERTED a second one for the
             * same `(store_id, theme_id, page_slug)`.
             *
             * THAT IS WORSE THAN IT LOOKS, for the reason `ThemePublishingService::apply()` records
             * twenty lines from here about `theme_customizes`: there is no unique index on this
             * triple either, the reader takes one row of a duplicate group and the writer takes
             * another, so the publish reports success and the storefront goes on rendering the
             * other row. A published ordering that does not paint -- indistinguishable, to the
             * merchant, from the publish having failed.
             *
             * Measured: `assertSame(1, $this->orderingRowCount($storeA))` read **2** with the
             * scope in the path. The explicit `store_id` predicate is the tenant boundary here and
             * is the only one, exactly as in `StorefrontSectionOrder::savedOrdering()` -- and
             * `$storeId` is the gate-resolved store, never request input.
             *
             * Still ELOQUENT and not `DB::table()`: the save fires the model's events, so the
             * `Cachable` flush happens and the storefront's own read does not go on serving the
             * pre-write row.
             */
            ThemeCustomizeOrder::withoutGlobalScopes()
                ->updateOrCreate(
                    ['store_id' => $storeId, 'theme_id' => $themeId, 'page_slug' => $slug],
                    ['orders' => $orders]
                );

            $written++;
        }

        return $written;
    }

    /** One path segment, non-empty, within the column's width. `basename()` is the same test
     *  `ThemeCustomizeController::orderablePage()` applies to the posted slug. */
    private static function slugIsWellFormed(string $slug): bool
    {
        return $slug !== ''
            && strlen($slug) <= self::MAX_SLUG_LENGTH
            && basename($slug) === $slug
            && preg_match('/\A[A-Za-z0-9_\-]+\z/', $slug) === 1;
    }

    /** A comma-separated list of section tokens, as `acceptableOrdering()` produces. */
    private static function ordersAreWellFormed(string $orders): bool
    {
        if ($orders === '' || strlen($orders) > self::MAX_ORDERS_LENGTH) {
            return false;
        }

        foreach (explode(',', $orders) as $token) {
            if (preg_match('/\A[A-Za-z0-9_\-]+\z/', trim($token)) !== 1) {
                return false;
            }
        }

        return true;
    }
}
