<?php

namespace App\Services\Catalogue;

use App\Models\Category;
use App\Models\ProductBrand;
use App\Models\ProductLabel;
use App\Models\Setting;
use App\Models\Shipping;
use App\Models\Tag;
use App\Models\Tax;
use App\Support\Catalogue\BusinessTypeRegistry;
use App\Support\Catalogue\ProductTemplate;
use Illuminate\Support\Str;

/**
 * MASTER PLAN `PRD-002` (`GAP-183`) — WHERE A STORE'S PRODUCT TEMPLATES ARE KEPT, AND THE ONLY
 * PLACE A TEMPLATE'S CATALOGUE REFERENCES ARE CHECKED AGAINST THE STORE THAT OWNS THEM.
 * =================================================================================================
 *
 * {@see ProductTemplate} is the definition, with no I/O. This is the I/O.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A `settings` ROW AND NOT A NEW TABLE. The same three reasons
 * `App\Services\Commerce\ProductBundleDefinitions` records, and they hold identically here.
 * -------------------------------------------------------------------------------------------------
 *
 *   1. **NO MIGRATION.** `CLAUDE.md` §2 reserves persistent migrations to the owner. A template
 *      layer that needs a table is a layer that does not work where it ships.
 *   2. **NO NEW MODEL.** A file in `app/Models/` cannot be added without an edit to CLAUDE.md's
 *      model-caching paragraph, whose totals are asserted against `glob('app/Models/*.php')` by
 *      `ClaudeMdCachableModelClaimTest` — a three-line edit in a file every other lane is also
 *      editing.
 *   3. **NO NEW RAW QUERY.** A table with no model needs `DB::table()`, and three censuses count
 *      those statements in `app/` by directory (`BuilderRawQueryVisibilityTest`,
 *      `RawQueryTenancyInventoryTest`, `ServiceLayerRawQueryInventoryTest`). There is not a single
 *      `DB::` in this file for that reason: the six ownership lookups go through the models.
 *
 * THE COST, STATED: one JSON document per store, so there is no index on a template and no
 * `ORDER BY`. {@see LIMIT} bounds it. A store with a hundred templates is a store that needs a
 * table, and that is the thing to revisit if one ever appears.
 *
 * -------------------------------------------------------------------------------------------------
 * TENANCY — SEVEN PREDICATES, NONE OF THEM FROM THE REQUEST
 * -------------------------------------------------------------------------------------------------
 *
 * The `settings` read and write name `store_id` explicitly: `Setting` is NOT in
 * `config/tenancy.php`'s `scoped_models`, so its global scope adds no predicate for anybody — the
 * inert-scope trap CLAUDE.md names outright.
 *
 * And **every catalogue row a template names must belong to the store it is stored for.** That is
 * six more lookups, and they are written the way the skill's §4 rule says: the lookup runs
 * **WITHOUT a store filter** and the ROWS are judged, so a foreign row is refused as foreign rather
 * than reported as missing. `withoutGlobalScopes()` is explicit on each — `Category` registers
 * `StoreScope` and is NOT in `scoped_models`, so the scope would add nothing anyway, and the other
 * five are not even registered. Writing it out says which question is being asked instead of
 * leaving a reader to check six configuration entries.
 *
 * WHY THAT MATTERS MORE HERE THAN IT LOOKS. A template is APPLIED to a form, and the form posts
 * what it was given. A template that could name another merchant's tax would put that tax on the
 * next product this store created — a cross-tenant reference arriving through a screen that never
 * mentions another store, and one that survives in `products` long after anybody looks at the
 * template again.
 *
 * `$storeId` and `$createdBy` are the caller's own resolved values. No method here reads request
 * input.
 */
final class ProductTemplates
{
    /** The `settings.name` the per-store JSON document lives under. */
    public const SETTING_NAME = 'product_templates';

    /**
     * The most templates one store may hold.
     *
     * A bound rather than no bound, because the document is one `settings.value` and the column is
     * a `longText` the whole screen reads on every render. Fifty is far above what any shop needs
     * to express a catalogue's repeated defaults and far below anything that makes the document
     * expensive; a merchant who reaches it is told so rather than silently losing a template.
     */
    public const LIMIT = 50;

    /** `remember()` refusals. Each is a different fact, and a merchant can act on only one. */
    public const MALFORMED = 'malformed_template';

    public const FOREIGN_ROW = 'default_belongs_to_another_store';

    public const UNKNOWN_ROW = 'default_no_longer_exists';

    public const TOO_MANY = 'too_many_templates';

    /**
     * WHICH TABLE EACH REFERENCE POINTS AT, AND THE MODEL THAT READS IT.
     *
     * Keyed on the table name {@see ProductTemplate::referencedRows()} answers with, so a field
     * added there with no entry here is a KeyError in the test rather than a silent skip of the
     * ownership check. `ProductTemplateTest::test_every_id_field_names_a_table_and_every_table_has_a_reader`
     * asserts the two sets are equal, in both directions.
     *
     * @var array<string, class-string<\Illuminate\Database\Eloquent\Model>>
     */
    private const READERS = [
        'categories' => Category::class,
        'tags' => Tag::class,
        'taxes' => Tax::class,
        'product_brands' => ProductBrand::class,
        'product_labels' => ProductLabel::class,
        'shippings' => Shipping::class,
    ];

    /**
     * Every template a store holds, as `key => ProductTemplate`.
     *
     * A stored entry that no longer parses is DROPPED rather than throwing, for the reason
     * {@see ProductTemplate::fromArray()} records: this is merchant data on a screen the merchant
     * uses, and one stale entry must not take the screen down.
     *
     * @return array<string, ProductTemplate>
     */
    public function forStore(mixed $storeId): array
    {
        $out = [];

        foreach ($this->storedDocument($storeId) as $key => $raw) {
            if (! is_string($key) || preg_match(ProductTemplate::KEY_PATTERN, $key) !== 1) {
                continue;
            }

            $template = ProductTemplate::fromArray($raw);

            if ($template !== null) {
                $out[$key] = $template;
            }
        }

        return $out;
    }

    /** One template, or null. */
    public function forKey(mixed $storeId, mixed $key): ?ProductTemplate
    {
        if (! is_string($key)) {
            return null;
        }

        return $this->forStore($storeId)[$key] ?? null;
    }

    /**
     * Store a template under a key. Returns `''` on success, else a reason.
     *
     * `''` FOR SUCCESS so a caller cannot mistake a refusal for a store — the shape
     * `StoreColour::refusalFor()`, `BusinessTypeRegistry::rememberForStore()` and
     * `ProductBundleDefinitions::remember()` all use.
     *
     * @param  array<string, mixed>  $raw
     */
    public function remember(mixed $storeId, mixed $key, array $raw, mixed $createdBy = null): string
    {
        $store = filter_var($storeId, FILTER_VALIDATE_INT);

        if ($store === false || $store < 1) {
            return self::MALFORMED;
        }

        if (! is_string($key) || preg_match(ProductTemplate::KEY_PATTERN, $key) !== 1) {
            return self::MALFORMED;
        }

        $template = ProductTemplate::fromArray($raw);

        if ($template === null) {
            return self::MALFORMED;
        }

        $document = $this->storedDocument($store);

        /*
         * THE CAP IS CHECKED ONLY FOR A NEW KEY. Editing the fiftieth template must not be refused
         * for being the fifty-first, which is what a bare `count() >= LIMIT` would do — and it
         * would do it on the one action a merchant takes to get back under the cap.
         */
        if (! array_key_exists($key, $document) && count($document) >= self::LIMIT) {
            return self::TOO_MANY;
        }

        $reason = $this->refusalForOwnership($store, $template);

        if ($reason !== '') {
            return $reason;
        }

        $document[$key] = $template->toArray();

        $this->writeDocument($store, $document, $createdBy);

        return '';
    }

    /**
     * Remove one template. Returns `''` always: removing what is not there is fine.
     *
     * AND THE EARLY RETURN IS NOT TIDINESS. `ProductBundleDefinitions::forget()` wrote its document
     * unconditionally, so the first DELETE for a store with no `settings` row was a NOT NULL
     * violation on `settings.created_by` — a `$table->string()` with no `nullable()` and no default,
     * which `SettingOwnership::keep()` cannot rescue for a new row whose writer did not stamp
     * itself. That was a merchant 500ing their own door, found by review and confirmed by execution.
     * Writing nothing when there is nothing to remove makes "nothing changed" a fact rather than a
     * guess, and it also stops a store that only ever deletes from accumulating an empty `{}` row.
     */
    public function forget(mixed $storeId, mixed $key): string
    {
        $store = filter_var($storeId, FILTER_VALIDATE_INT);

        if ($store === false || $store < 1 || ! is_string($key)) {
            return self::MALFORMED;
        }

        $document = $this->storedDocument($store);

        if (! array_key_exists($key, $document)) {
            return '';
        }

        unset($document[$key]);

        $this->writeDocument($store, $document, null);

        return '';
    }

    /**
     * A FREE MACHINE KEY FOR A MERCHANT'S LABEL.
     *
     * The merchant types words; the document is keyed on something that can live in a URL and in an
     * HTML `id`. So the label is slugged and, if that key is taken, numbered — and if the label
     * slugs to nothing at all (Arabic transliterates to an empty string under
     * `Str::slug()`'s default ASCII folding, which is the common case here, not an edge one) a
     * neutral key is used instead.
     *
     * NUMBERED AND NOT OVERWRITTEN: two templates a merchant has chosen to call the same thing are
     * two templates, and silently replacing the first would destroy work on a screen whose whole
     * purpose is to save it. The LIST shows labels, so the duplicate is visible and the merchant can
     * rename or remove it.
     */
    public function freeKeyFor(mixed $storeId, mixed $label): string
    {
        $base = is_string($label) ? Str::slug($label, '_') : '';
        $base = preg_match(ProductTemplate::KEY_PATTERN, $base) === 1 ? $base : 'template';
        $base = mb_substr($base, 0, 56);

        $taken = $this->storedDocument($storeId);

        if (! array_key_exists($base, $taken)) {
            return $base;
        }

        for ($suffix = 2; $suffix <= self::LIMIT + 1; $suffix++) {
            $candidate = $base . '_' . $suffix;

            if (! array_key_exists($candidate, $taken)) {
                return $candidate;
            }
        }

        /*
         * UNREACHABLE WHILE THE CAP HOLDS, and returned rather than thrown anyway: `remember()`
         * refuses a key that is already taken only by overwriting it, so the last resort must be a
         * key the caller can still be refused on rather than an exception on a save button.
         */
        return $base . '_' . self::LIMIT;
    }

    /**
     * THE TEMPLATE NAMES THIS STORE'S BUSINESS TYPE OFFERS — `PRD-002`'s OTHER HALF, ASKED HERE.
     *
     * This is the only caller of {@see BusinessTypeRegistry::templatesFor()} in the application, and
     * it is what makes the owner's `J61` allowlist reachable rather than merely built: when the
     * owner populates `config/business_types.php`, a merchant whose store has chosen a type is
     * offered that type's template names as starting points on the template screen, with no code
     * change here or anywhere else.
     *
     * **IT ANSWERS `[]` TODAY AND THAT IS THE DECISION, NOT A STUB.** `J61`'s words are *"Do not
     * invent an authoritative market taxonomy"*, so the allowlist ships empty; the registry refuses
     * every value and this list is empty with it. The screen renders an honest empty state saying
     * the platform has configured no business types, rather than a taxonomy somebody made up.
     *
     * @return list<string>
     */
    public function suggestedNamesFor(mixed $storeId): array
    {
        return BusinessTypeRegistry::templatesFor(BusinessTypeRegistry::forStore($storeId));
    }

    /**
     * ASK ABOUT THE ROWS, NOT THE VALUES — the skill's §4 rule.
     *
     * Each lookup runs WITHOUT a store filter and refuses if any matched row is foreign. A
     * store-filtered lookup would report a foreign row as simply MISSING, and "that tax does not
     * exist" and "that tax is another merchant's" are different facts: the first sends a merchant
     * looking for a row they can see on their own taxes screen.
     *
     * `store_id === null` IS REFUSED AS FOREIGN. All six tables carry the column and every
     * first-party writer fills it; a row with none belongs to no store, and putting it on a
     * template would be a reference that no store's screen can ever show or correct.
     */
    private function refusalForOwnership(int $storeId, ProductTemplate $template): string
    {
        foreach ($template->referencedRows() as $table => $ids) {
            $model = self::READERS[$table] ?? null;

            if ($model === null || $ids === []) {
                /*
                 * A TABLE WITH NO READER IS A REFUSAL AND NOT A SKIP. `referencedRows()` and
                 * `READERS` are asserted equal in both directions, so this arm is unreachable
                 * today — and it refuses rather than passing, because the one way it becomes
                 * reachable is somebody adding a reference field and forgetting the reader, which
                 * must not be the way an unchecked reference gets stored.
                 */
                return self::MALFORMED;
            }

            $rows = $model::withoutGlobalScopes()
                ->whereIn('id', $ids)
                ->get(['id', 'store_id']);

            if ($rows->count() !== count($ids)) {
                return self::UNKNOWN_ROW;
            }

            foreach ($rows as $row) {
                if ($row->store_id === null || (int) $row->store_id !== $storeId) {
                    return self::FOREIGN_ROW;
                }
            }
        }

        return '';
    }

    /** @return array<string, mixed> */
    private function storedDocument(mixed $storeId): array
    {
        $store = filter_var($storeId, FILTER_VALIDATE_INT);

        if ($store === false || $store < 1) {
            return [];
        }

        $stored = Setting::query()
            ->where('store_id', $store)
            ->where('name', self::SETTING_NAME)
            ->value('value');

        if (! is_string($stored) || $stored === '') {
            return [];
        }

        $decoded = json_decode($stored, true);

        return is_array($decoded) ? $decoded : [];
    }

    /** @param  array<string, mixed>  $document */
    private function writeDocument(int $storeId, array $document, mixed $createdBy): void
    {
        $setting = Setting::query()
            ->where('store_id', $storeId)
            ->where('name', self::SETTING_NAME)
            ->first() ?? new Setting();

        $setting->name = self::SETTING_NAME;
        $setting->value = (string) json_encode($document);
        $setting->store_id = $storeId;

        /*
         * AN OWNER IS STAMPED ON A NEW ROW OR THE INSERT FAILS — see {@see forget()} for the
         * measured chain. `empty()` is kept ahead of the assignment: an UPDATE must never re-home a
         * row, which is the rule `SettingOwnership` exists to enforce.
         */
        $owner = filter_var($createdBy, FILTER_VALIDATE_INT);

        if ($owner === false || $owner < 1) {
            $owner = filter_var(auth()->id(), FILTER_VALIDATE_INT);
        }

        if ($owner !== false && $owner > 0 && empty($setting->created_by)) {
            $setting->created_by = $owner;
        }

        $setting->save();
    }
}
