<?php

namespace App\Services\Reports;

use App\Models\Setting;
use App\Support\Reports\CustomReportDefinition;

/**
 * `ANA-003`(b) — WHERE A STORE'S CUSTOM REPORT DEFINITIONS LIVE.
 * =================================================================================================
 *
 * {@see CustomReportDefinition} is the definition with no I/O. This is the I/O: one JSON document
 * per store in the `settings` table, keyed by the report's own name.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A `settings` ROW RATHER THAN A TABLE AND A MODEL. THE SAME THREE REASONS AS
 * `ProductBundleDefinitions`, WHICH IS THE PATTERN THIS COPIES DELIBERATELY.
 * -------------------------------------------------------------------------------------------------
 *
 *   1. **NO PERSISTENT MIGRATION.** `CLAUDE.md` §2 reserves those to the owner. A definition layer
 *      that needs a table is a layer that does not work where it ships.
 *   2. **NO NEW MODEL.** A file in `app/Models/` cannot be added without an edit to CLAUDE.md's
 *      model-caching paragraph, whose totals are asserted against `glob('app/Models/*.php')`.
 *   3. **NO NEW RAW QUERY.** A table with no model needs `DB::table()`, and three censuses count
 *      those entry points in `app/` by directory. Reusing `Setting` moves none of their figures.
 *
 * `settings` is already this application's per-store configuration table and every Eloquent write
 * to it passes through `Setting::booted()`, so a definition cannot be written onto another
 * principal's row.
 *
 * THE COST, STATED: one document per store rather than one row per report, so there is no index on
 * a report and no `ORDER BY` in SQL. A merchant has a handful of saved reports and the list is read
 * once per screen, so the ordering is done in PHP; that is the thing to revisit if this ever needs
 * to be paginated.
 *
 * -------------------------------------------------------------------------------------------------
 * A DEFINITION BELONGS TO THE STORE, NOT TO THE EMPLOYEE — AND THAT IS A PRODUCT DECISION.
 * -------------------------------------------------------------------------------------------------
 *
 * `SavedView` and `AnalyticsReportSchedule` are per `(store_id, created_by)`: a saved filter is one
 * person's working state and a schedule is one person's inbox, so sharing either would be wrong.
 * A report DEFINITION is a different kind of thing — it is the shop's agreed way of measuring
 * something, like a bundle definition or a tax rule — and a shop where the owner and the bookkeeper
 * each keep a private copy of "weekly sales" is a shop whose two copies will drift and disagree.
 * So these are STORE-level and every employee who may read reports sees the same list. The
 * consequence is stated rather than hidden: a colleague can edit or delete a shared definition, and
 * the screen says so beside the delete control.
 *
 * -------------------------------------------------------------------------------------------------
 * TENANCY
 * -------------------------------------------------------------------------------------------------
 *
 * `Setting` is NOT in `config/tenancy.php`'s `scoped_models`, so its global scope adds no predicate
 * for anybody — the same inert-scope trap as `Product`. Every read and write here names `store_id`
 * explicitly, and `$storeId` is the caller's own resolved value from `getCurrentStore()`; no method
 * in this class reads request input.
 */
final class CustomReportDefinitions
{
    /** The `settings.name` the per-store JSON document lives under. */
    public const SETTING_NAME = 'custom_report_definitions';

    /** As many as a merchant can hold in their head. Beyond this the list is the problem. */
    public const MAX_REPORTS = 20;

    /** `remember()` refusals. Each is a different fact and a caller can act on only one. */
    public const MALFORMED = 'malformed_definition';

    public const TOO_MANY = 'too_many_reports';

    /**
     * Every definition this store holds, by name, ordered by name.
     *
     * A STORED ENTRY THAT NO LONGER PARSES IS DROPPED RATHER THAN THROWING, which is
     * `ProductBundleDefinitions`'s rule for the same storage: a definition is merchant data and a
     * report list must not 500 because one entry was written by an older version of the vocabulary.
     * The entry is simply not offered, and saving the report again replaces it.
     *
     * @return array<string, CustomReportDefinition>
     */
    public function forStore(mixed $storeId): array
    {
        $out = [];

        foreach ($this->storedDocument($storeId) as $name => $entry) {
            if (! is_array($entry)) {
                continue;
            }

            /*
             * THE KEY IS AUTHORITATIVE OVER THE STORED `name`. They are written together and can
             * only differ if the document was edited by hand — and if they do, the key is what the
             * screen's links and the lookup below use, so trusting the body would give a report
             * that cannot be opened by the name it is listed under.
             */
            $entry['name'] = $name;

            $definition = CustomReportDefinition::fromArray($entry);

            if ($definition !== null) {
                $out[$definition->name()] = $definition;
            }
        }

        ksort($out);

        return $out;
    }

    /** One definition by name, or null. Resolved through {@see self::forStore()} and never by key. */
    public function find(mixed $storeId, mixed $name): ?CustomReportDefinition
    {
        $clean = CustomReportDefinition::cleanName($name);

        if ($clean === '') {
            return null;
        }

        return $this->forStore($storeId)[$clean] ?? null;
    }

    /**
     * Store one definition. Returns `''` on success, else a reason.
     *
     * `''` FOR SUCCESS so a caller cannot mistake a refusal for a store — the shape
     * `ProductBundleDefinitions::remember()` and `StoreColour::refusalFor()` both use.
     *
     * RE-SAVING A NAME UPDATES, which is the contract `SavedView` and `AnalyticsReportSchedule`
     * already have on this screen: the merchant's intent is "this is what that report means now".
     * So the cap is checked only for a name the store does not already hold — otherwise a store at
     * the cap could not correct a typo in a report it already has.
     */
    public function remember(mixed $storeId, CustomReportDefinition $definition, mixed $createdBy = null): string
    {
        $store = filter_var($storeId, FILTER_VALIDATE_INT);

        if ($store === false || $store < 1) {
            return self::MALFORMED;
        }

        $document = $this->storedDocument($store);

        if (! array_key_exists($definition->name(), $document) && count($document) >= self::MAX_REPORTS) {
            return self::TOO_MANY;
        }

        $document[$definition->name()] = $definition->toArray();

        $this->writeDocument($store, $document, $createdBy);

        return '';
    }

    /**
     * Remove one definition. Returns `''` always: removing what is not there is fine.
     *
     * THE EARLY RETURN IS NOT TIDINESS — it is `ProductBundleDefinitions::forget()`'s measured
     * 500. Writing unconditionally means that for a store with no `settings` row yet,
     * `writeDocument()` instantiates a new `Setting` for a document that changed nothing, and
     * `settings.created_by` is `$table->string()` with no `nullable()` and no default: the INSERT
     * omits the column and the engine refuses it. Not writing when nothing changed removes the
     * reachable path, and the owner fallback in `writeDocument()` closes the rest.
     */
    public function forget(mixed $storeId, mixed $name, mixed $createdBy = null): string
    {
        $store = filter_var($storeId, FILTER_VALIDATE_INT);
        $clean = CustomReportDefinition::cleanName($name);

        if ($store === false || $store < 1 || $clean === '') {
            return self::MALFORMED;
        }

        $document = $this->storedDocument($store);

        if (! array_key_exists($clean, $document)) {
            return '';
        }

        unset($document[$clean]);

        $this->writeDocument($store, $document, $createdBy);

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

    /**
     * @param  array<string, mixed>  $document
     *
     * AN OWNER IS STAMPED ON A NEW ROW OR THE INSERT FAILS — see {@see self::forget()}. The
     * caller's null falls back to the acting user, and `empty($setting->created_by)` stays ahead of
     * both so that an UPDATE never re-homes an existing row, which is the rule
     * `SettingOwnership::keep()` exists to enforce.
     *
     * `JSON_UNESCAPED_UNICODE` so an Arabic report name is stored as the letters a merchant typed
     * rather than as `\u` escapes. The document is read back by `json_decode` either way; the
     * difference is whether a human looking at the row can tell what it holds.
     */
    private function writeDocument(int $storeId, array $document, mixed $createdBy): void
    {
        $setting = Setting::query()
            ->where('store_id', $storeId)
            ->where('name', self::SETTING_NAME)
            ->first() ?? new Setting();

        $setting->name = self::SETTING_NAME;
        $setting->value = (string) json_encode($document, JSON_UNESCAPED_UNICODE);
        $setting->store_id = $storeId;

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
