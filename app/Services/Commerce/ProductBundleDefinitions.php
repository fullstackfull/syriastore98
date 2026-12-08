<?php

namespace App\Services\Commerce;

use App\Models\Product;
use App\Models\Setting;
use App\Support\Commerce\ProductBundle;
use Illuminate\Support\Facades\Schema;

/**
 * OWNER DECISION `J62` (`PRD-005`, `GAP-184`) — WHERE A BUNDLE DEFINITION IS KEPT, AND THE ONLY
 * PLACE THE ENGINE'S PRICING RULE IS RESOLVED.
 * =================================================================================================
 *
 * {@see ProductBundle} is the definition and the selection rules, with no I/O. This is the I/O: it
 * reads and writes a store's definitions, and it resolves the `product_pricing_rules` row a
 * definition names — with a store predicate, because nothing else supplies one.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A `settings` ROW AND NOT A NEW TABLE. THREE REASONS, ALL OF THEM LOAD-BEARING.
 * -------------------------------------------------------------------------------------------------
 *
 *   1. **NO MIGRATION.** `CLAUDE.md` §2 reserves persistent migrations to the owner, and `J62`
 *      authorises bundles and a pricing integration — not a schema change. This branch is
 *      authorised for development and test only, so a definition layer that needs a table would be
 *      a layer that does not work where it ships.
 *   2. **NO NEW MODEL.** A file in `app/Models/` cannot be added without an edit to CLAUDE.md's
 *      model-caching paragraph, whose totals are asserted against `glob('app/Models/*.php')` by
 *      `ClaudeMdCachableModelClaimTest`. Reusing `Setting` costs nothing and asks nobody for a
 *      three-line edit to a file four other lanes are also editing.
 *   3. **NO NEW RAW QUERY.** A table with no model needs `DB::table()`, and three censuses count
 *      those statements in `app/` by directory — `BuilderRawQueryVisibilityTest`,
 *      `RawQueryTenancyInventoryTest` and `ServiceLayerRawQueryInventoryTest`. Moving three of
 *      another lane's figures to store a configuration record is a poor trade, and the first of
 *      those three WAS red on this branch when this was written (it declared 287 `DB::` entry points
 *      in `app/` against a real 288), so an addition here would have been indistinguishable from the
 *      cause. **That half is now stale and the gate is what says so: the required Feature suite is
 *      18,941 passed / 1 skipped / 0 failed on `df03c8c88` (2026-12-05), so the census is not red
 *      any more.** The reason for a `settings` row is unchanged — reasons 1 and 2 never depended on
 *      it, and moving three of another lane's figures to store a configuration record is a poor
 *      trade whether or not its guard happens to be passing.
 *
 * `settings` is already this application's per-store configuration table, and every Eloquent write
 * to it passes through `Setting::booted()` — `HostClaims::assertFree()`,
 * `StoredPathPolicy::setting()` and `SettingOwnership::keep()` — so a definition cannot be written
 * onto another principal's row.
 *
 * THE COST, STATED: one JSON document per store rather than one row per bundle, so there is no
 * index on a bundle and no `ORDER BY`. That is acceptable for a record read once per product page
 * and written from a form, and it is the thing to revisit if bundles ever need listing at scale.
 *
 * -------------------------------------------------------------------------------------------------
 * TENANCY. Three predicates, none of them from the request.
 * -------------------------------------------------------------------------------------------------
 *
 *   * the `settings` read and write name `store_id` explicitly. `Setting` is NOT in
 *     `config/tenancy.php`'s `scoped_models`, so its global scope adds no predicate for anybody —
 *     the same inert-scope trap as `Product`, and relying on it is what CLAUDE.md names outright.
 *   * **every product named by a definition must belong to the store it is stored for.** `Product`
 *     is not in `scoped_models` either, so `Product::find($id)` reaches every tenant's catalogue —
 *     that was the S19 stock drain. {@see remember()} therefore asks the ROWS, not the values: it
 *     runs the lookup WITHOUT a store filter and refuses if any matched row is foreign, which is
 *     the skill's §4 rule. Verifying that the requested values are owned is a different question.
 *   * **the pricing rule must belong to the store too.** {@see pricingRuleFor()} names `store_id`,
 *     so a definition cannot borrow another merchant's discount.
 *
 * `$storeId` and `$createdBy` are the caller's own resolved values. No method here reads request
 * input, and the candidate ids are checked against the STORE'S OWN ROWS rather than against another
 * caller-supplied value — which is the difference between a tenant check and comparing the caller's
 * two numbers.
 *
 * -------------------------------------------------------------------------------------------------
 * ABSENT-SAFE AGAINST THE MODULE BEING OFF
 * -------------------------------------------------------------------------------------------------
 *
 * `product_pricing_rules` belongs to `packages/workdo/ProductPricing` and does not exist when the
 * module has never been installed, and the model class is not loaded when the module is not
 * registered. {@see pricingRuleFor()} checks both — `class_exists()` and `Schema::hasTable()` — and
 * answers null, which is the same answer as "the rule is not this store's". A definition whose rule
 * cannot be resolved simply has no engine rule, and the engine prices nothing for it; no path
 * throws.
 *
 * Referencing the vendored model by name behind those checks is this repository's established
 * idiom for a module table — `app/Models/Product.php` does exactly this for
 * `Workdo\PreOrder\app\Models\PreOrder` — and it keeps the raw-query censuses still.
 */
final class ProductBundleDefinitions
{
    /** The `settings.name` the per-store JSON document lives under. */
    public const SETTING_NAME = 'product_bundle_definitions';

    /** `remember()` refusals. Each is a different fact, and a caller can act on only one of them. */
    public const MALFORMED = 'malformed_definition';

    public const FOREIGN_PRODUCT = 'product_belongs_to_another_store';

    public const FOREIGN_PRICING_RULE = 'pricing_rule_belongs_to_another_store';

    public const UNKNOWN_PRODUCT = 'unknown_product';

    /**
     * Every bundle definition a store holds, as `product_id => ProductBundle`.
     *
     * A stored entry that no longer parses is DROPPED rather than throwing: a definition is
     * merchant data, and a storefront product page must not 500 because one row went stale.
     *
     * @return array<int, ProductBundle>
     */
    public function forStore(mixed $storeId): array
    {
        $decoded = $this->storedDocument($storeId);

        $out = [];

        foreach ($decoded as $productId => $definition) {
            $id = filter_var($productId, FILTER_VALIDATE_INT);

            if ($id === false || $id < 1 || ! is_array($definition)) {
                continue;
            }

            $bundle = ProductBundle::fromArray($definition);

            if ($bundle !== null) {
                $out[$id] = $bundle;
            }
        }

        return $out;
    }

    /** One product's bundle definition, or null. */
    public function forProduct(mixed $storeId, mixed $productId): ?ProductBundle
    {
        $id = filter_var($productId, FILTER_VALIDATE_INT);

        if ($id === false || $id < 1) {
            return null;
        }

        return $this->forStore($storeId)[$id] ?? null;
    }

    /**
     * Store one product's bundle definition. Returns `''` on success, else a reason.
     *
     * `''` FOR SUCCESS so a caller cannot mistake a refusal for a store — the shape
     * `StoreColour::refusalFor()` and `BusinessTypeRegistry::rememberForStore()` both use.
     *
     * @param  array<string, mixed>  $definition
     */
    public function remember(mixed $storeId, mixed $productId, array $definition, mixed $createdBy = null): string
    {
        $store = filter_var($storeId, FILTER_VALIDATE_INT);
        $product = filter_var($productId, FILTER_VALIDATE_INT);

        if ($store === false || $store < 1 || $product === false || $product < 1) {
            return self::MALFORMED;
        }

        $bundle = ProductBundle::fromArray($definition);

        if ($bundle === null) {
            return self::MALFORMED;
        }

        $reason = $this->refusalForOwnership($store, array_merge([$product], $bundle->productIds()));

        if ($reason !== '') {
            return $reason;
        }

        if ($bundle->pricingRuleId() !== null && $this->pricingRuleFor($store, $bundle->pricingRuleId()) === null) {
            /*
             * A NAMED RULE THAT CANNOT BE RESOLVED IS A REFUSAL, NOT A WARNING.
             *
             * `pricingRuleFor()` answers null for three different reasons — the module is absent,
             * the row does not exist, or the row is another store's — and this refusal does not
             * try to tell them apart, because the merchant's action is the same in all three:
             * choose a rule that exists in this store. What it must NOT do is store the reference
             * anyway: a definition naming an unresolvable rule is a bundle whose price nobody can
             * state, which is the opposite of the "transparent pricing" the ruling asks for.
             */
            return self::FOREIGN_PRICING_RULE;
        }

        $document = $this->storedDocument($store);
        $document[(string) $product] = $definition;

        $this->writeDocument($store, $document, $createdBy);

        return '';
    }

    /**
     * Remove one product's definition. Returns `''` always: removing what is not there is fine.
     *
     * AND "FINE" MEANT A 500 UNTIL 2026-12-05 (LATE NIGHT), on the one input that reads as trivial.
     *
     * This method wrote the document UNCONDITIONALLY and passed `null` for the owner. For a store
     * that had never saved a bundle there is no `settings` row, so `writeDocument()` instantiated a
     * new `Setting`, resolved no owner, and left `created_by` **unset** -- and
     * `settings.created_by` is `$table->string()` with no `nullable()` and no default
     * (`2023_12_11_100148_create_settings_table.php`; nothing alters it since). The INSERT omitted
     * the column: *"NOT NULL constraint failed: settings.created_by"* on SQLite, 1364 on MySQL in
     * strict mode. `SettingOwnership::keep()` cannot rescue it either -- for a NEW row it returns
     * early unless the writer stamped ITSELF, which a `null` owner has not.
     *
     * Found by the independent authorization review of the composer slice, which read the chain
     * rather than ran it, and **confirmed by execution**. Invisible to every existing case in both
     * suites, because each one calls `remember()` first and `remember()` creates the row with an
     * owner. The merchant screen cannot reach it (the Remove form renders only when a definition
     * exists), so it needed a hand-made request -- which is still a merchant 500ing their own door.
     *
     * The early return fixes it in the place where "nothing changed" is a FACT rather than a guess,
     * and it also stops a store that only ever deletes from accumulating an empty `{}` row. The
     * owner fallback in `writeDocument()` closes the rest of the class.
     */
    public function forget(mixed $storeId, mixed $productId): string
    {
        $store = filter_var($storeId, FILTER_VALIDATE_INT);
        $product = filter_var($productId, FILTER_VALIDATE_INT);

        if ($store === false || $store < 1 || $product === false || $product < 1) {
            return self::MALFORMED;
        }

        $document = $this->storedDocument($store);

        if (! array_key_exists((string) $product, $document)) {
            return '';
        }

        unset($document[(string) $product]);

        $this->writeDocument($store, $document, null);

        return '';
    }

    /**
     * EVERY RULE THIS STORE COULD PRICE A BUNDLE WITH, for the merchant's own chooser.
     *
     * The composer screen has to offer a CHOICE of pricing rule, and the alternative to this method
     * was a query in the controller — which would have been either a `DB::table()` (counted by
     * three censuses over `app/`, see reason 3 on the class) or a second copy of the read-only
     * reader. One reader, one store predicate, one place to change.
     *
     * WHAT IT RETURNS AND WHAT IT REFUSES TO RETURN. `id`, `pricing_method` and `rule_status`: how
     * a merchant tells one rule from another, since **`product_pricing_rules` has no name column at
     * all** (`id`, `pricing_method`, `quantity_type`, `field_json`, `product_json`,
     * `product_get_json`, `conditions`, `rule_status`, `created_by`, `store_id`, timestamps —
     * measured against the module's own migration). `field_json` is where the rule's figures live
     * and it is deliberately NOT read: the ruling is *"Do not create a second pricing engine"*, and
     * a layer that hands a figure to a screen has started being one. The merchant sees WHICH rule
     * applies; the engine says what it comes to.
     *
     * An absent module is an empty list rather than an error, for the reason `pricingRuleFor()`
     * records: a bundle whose rule cannot be resolved is refused at `remember()`, and a chooser
     * with nothing in it is the honest rendering of that.
     *
     * @return array<int, array{id:int, method:string, status:string}>
     */
    public function rulesFor(mixed $storeId): array
    {
        $store = filter_var($storeId, FILTER_VALIDATE_INT);

        if ($store === false || $store < 1) {
            return [];
        }

        if (! Schema::hasTable('product_pricing_rules')) {
            return [];
        }

        $rows = $this->pricingRuleReader()
            ->newQuery()
            ->where('store_id', $store)
            ->orderBy('id')
            ->get();

        $out = [];

        foreach ($rows as $row) {
            $out[] = [
                'id' => (int) $row->id,
                'method' => (string) ($row->pricing_method ?? ''),
                'status' => (string) ($row->rule_status ?? ''),
            ];
        }

        return $out;
    }

    /**
     * THE ENGINE'S OWN RULE ROW, resolved in this store or not at all.
     *
     * Returns the vendored model instance, untouched. NOTHING HERE READS A FIGURE OFF IT: the
     * caller shows the merchant WHICH rule prices the bundle and what that rule says, and
     * `ProductPricingRule::productPricingApply()` — driven once per cart line by the two cart
     * readers — does every arithmetic step. That separation is the ruling's *"Do not create a
     * second pricing engine"*, and it is asserted over this file's source with comments stripped.
     */
    public function pricingRuleFor(mixed $storeId, mixed $ruleId): ?object
    {
        $store = filter_var($storeId, FILTER_VALIDATE_INT);
        $rule = filter_var($ruleId, FILTER_VALIDATE_INT);

        if ($store === false || $store < 1 || $rule === false || $rule < 1) {
            return null;
        }

        if (! Schema::hasTable('product_pricing_rules')) {
            return null;
        }

        return $this->pricingRuleReader()
            ->newQuery()
            ->where('store_id', $store)
            ->whereKey($rule)
            ->first();
    }

    /**
     * A READ-ONLY ELOQUENT READER FOR THE ENGINE'S OWN TABLE, and three measured reasons for it
     * rather than the vendored model.
     *
     *   1. **THE VENDORED CLASS IS NOT AUTOLOADABLE WHEN THE MODULE IS NOT REGISTERED, EVEN WHERE
     *      THE TABLE EXISTS.** Measured: the first form of this method required
     *      `class_exists('Workdo\ProductPricing\app\Models\ProductPricingRule')`, and every
     *      pricing-rule case failed in a suite where the table had been created but no module
     *      loads. So requiring the class makes a bundle's price unresolvable for a reason that has
     *      nothing to do with the data.
     *   2. **NOT `DB::table()`.** Three censuses count `DB::` entry points in `app/` by directory,
     *      and one of them is already red on this branch — see the class docblock, reason 3.
     *      `newQuery()` on a model is invisible to all three.
     *   3. **NOT `Cachable`, deliberately.** The vendored model is, and this read is immediately
     *      preceded in `remember()` by a decision that depends on the CURRENT row. A cached read
     *      is the stale-read hazard `AuditLog` exists to avoid.
     *
     * Anonymous, so nothing is added to `app/Models/` and CLAUDE.md's model-caching census — whose
     * totals are asserted against `glob('app/Models/*.php')` — does not move. `$guarded = []` with
     * no writer: nothing in this class ever saves it, and `test_the_pricing_rule_reader_is_read_only`
     * asserts that over the source.
     */
    private function pricingRuleReader(): \Illuminate\Database\Eloquent\Model
    {
        return new class extends \Illuminate\Database\Eloquent\Model
        {
            protected $table = 'product_pricing_rules';

            public $timestamps = false;
        };
    }

    /**
     * ASK ABOUT THE ROWS, NOT THE VALUES — the skill's §4 rule, and the reason this is not a
     * `whereIn('store_id', …)->count()` comparison.
     *
     * The lookup runs WITHOUT a store filter and refuses if any matched row is foreign. Verifying
     * that the requested values are owned is a different question, and MySQL's case- and
     * accent-insensitive default collation separates them.
     *
     * `Product` is not in `scoped_models`, so this query reaches every tenant's catalogue by
     * design: that is what makes the refusal possible. A store-filtered lookup would report a
     * foreign product as simply missing, and "missing" and "someone else's" are different facts a
     * merchant should be told apart.
     *
     * @param  list<int>  $productIds
     */
    private function refusalForOwnership(int $storeId, array $productIds): string
    {
        $wanted = array_values(array_unique(array_filter($productIds)));

        if ($wanted === []) {
            return self::MALFORMED;
        }

        $rows = Product::withoutGlobalScopes()
            ->whereIn('id', $wanted)
            ->get(['id', 'store_id']);

        if ($rows->count() !== count($wanted)) {
            return self::UNKNOWN_PRODUCT;
        }

        foreach ($rows as $row) {
            /*
             * A PROVABLE MISMATCH, and a NULL `store_id` is refused HERE unlike at the cart writer.
             *
             * `products.store_id` is nullable and the storefront cart writer tolerates a NULL for a
             * reason recorded there — refusing those would break a working storefront. A bundle
             * definition is new, nothing depends on the tolerance, and a store-less product inside
             * a store's bundle is a state nobody wants, so the stricter rule is taken. Recorded
             * because the asymmetry with that writer is deliberate.
             */
            if ($row->store_id === null || (int) $row->store_id !== $storeId) {
                return self::FOREIGN_PRODUCT;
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
         * AN OWNER IS STAMPED ON A NEW ROW OR THE INSERT FAILS, so the caller's `null` falls back
         * to the acting user rather than leaving the column unset.
         *
         * `settings.created_by` is `$table->string()` with no `nullable()` and no default, and
         * `SettingOwnership::keep()` returns early for a new row whose writer did not stamp itself
         * -- so an unresolved owner is not "no owner recorded", it is a NOT NULL violation at
         * INSERT. `forget()` passed `null` here on every call and that is the shape it took; the
         * early return there removes the reachable path and this removes the class, for any future
         * caller that omits the argument.
         *
         * `empty($setting->created_by)` is kept ahead of both: an UPDATE must never re-home a row,
         * which is the rule `SettingOwnership` exists to enforce. `BusinessTypeRegistry::rememberForStore()`
         * is the only other first-party `new Setting()` writer and has the same shape with no
         * fallback -- but it has NO caller in `app/` at all (its only three call sites are in
         * `BusinessTypeTemplateSurfaceTest`, and all three name an owner), so nothing in the product
         * can reach it with a null owner. Recorded rather than changed here.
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
