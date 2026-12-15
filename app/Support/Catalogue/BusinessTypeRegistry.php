<?php

namespace App\Support\Catalogue;

use App\Models\Setting;

/**
 * OWNER DECISION `J61` (`PRD-002`, `GAP-183`) — THE BUSINESS-TYPE ALLOWLIST AND THE PRODUCT-TEMPLATE
 * ARCHITECTURE, AND THE ONLY PLACE EITHER IS DECIDED.
 * =================================================================================================
 *
 * The ruling, verbatim: *"Authorize a configurable business-type allowlist and associated
 * product-template architecture. **Do not invent an authoritative market taxonomy.** Preserve
 * extensibility and explicit owner configuration."*
 *
 * The taxonomy lives in `config/business_types.php` and is **EMPTY**, which is the decision rather
 * than unfinished work — that file's header carries the reasoning and
 * `BusinessTypeAllowlistDecisionTest` asserts it in both directions.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS CLASS IS FOR: EVERY QUESTION ABOUT A BUSINESS TYPE IS ASKED HERE, ONCE.
 *
 * The alternative — each caller reading `config('business_types.types')` itself — is how an
 * allowlist stops being one. A caller that reads the config directly can iterate it without
 * validating the names, can serve a type the config dropped, and will not refuse a stored value
 * the owner has since removed from the list. All three are closed here instead:
 *
 *   {@see types()}          the valid names, in the owner's order
 *   {@see isKnown()}        whether one value is on the list
 *   {@see refusalFor()}     WHY it is not, distinguishing "none configured" from "not that one"
 *   {@see templatesFor()}   the templates a type offers
 *   {@see templateFields()} one template's field names
 *   {@see labelFor()}       what to call a type on screen, never a dotted key
 *   {@see forStore()}       a store's chosen type, re-validated on every read
 *   {@see rememberForStore()} the writer, which refuses anything not on the list
 *
 * -------------------------------------------------------------------------------------------------
 * AN EMPTY LIST REFUSES CLEANLY AND NOTHING THROWS. That is a separate requirement from "it is
 * empty", and it is the one a mechanism developed against a populated fixture always gets wrong.
 * Every reader here answers against the empty list — `[]`, `false`, `''`, `null`, a reason — and
 * `BusinessTypeAllowlistDecisionTest::test_the_empty_list_refuses_cleanly_rather_than_crashing`
 * drives each of them with five hostile values to prove it.
 *
 * -------------------------------------------------------------------------------------------------
 * A STORED TYPE IS RE-VALIDATED ON EVERY READ, WHICH IS THE POINT OF AN ALLOWLIST.
 *
 * {@see forStore()} returns null unless the stored value is on the list TODAY. So if the owner
 * later removes a type, the stores that had chosen it stop reporting it and stop being offered its
 * templates, with no data migration and no sweep. A read that trusted the stored value would turn
 * the allowlist into a one-time validation, which is the shape that leaves dangling references
 * behind every configuration change.
 *
 * -------------------------------------------------------------------------------------------------
 * TENANCY. `Setting` IS NOT in `config/tenancy.php`'s `scoped_models`, so its global scope adds no
 * predicate for anybody — the same inert-scope trap as `Product`. Both the read and the write here
 * therefore name `store_id` explicitly, from the store id the CALLER resolved, and the write also
 * goes through `Setting::booted()`'s `SettingOwnership::keep()`. There is no request input anywhere
 * in this file: a caller hands over a store id and a candidate value, and the candidate is checked
 * against the owner's list rather than against another caller-supplied value.
 *
 * -------------------------------------------------------------------------------------------------
 * NO NEW MODEL AND NO MIGRATION. The chosen type is a row in the existing per-store `settings`
 * table (`config('business_types.setting_name')`), for the three reasons that config file records.
 * So nothing in `app/Models/` moves and CLAUDE.md's model-caching census — whose totals are
 * asserted against `glob('app/Models/*.php')` — is untouched.
 */
final class BusinessTypeRegistry
{
    /** A business type, template or field machine name. */
    public const NAME_PATTERN = '/^[a-z0-9_]{1,64}$/';

    /** `refusalFor()` when the owner has configured no types at all. */
    public const NONE_CONFIGURED = 'no_business_types_configured';

    /** `refusalFor()` when the value is simply not on the configured list. */
    public const NOT_ON_THE_LIST = 'not_a_configured_business_type';

    /** @var array<string, array<string, list<string>>>|null */
    private static ?array $resolved = null;

    /** Drop the memoised config read. For tests that change `config()` mid-process. */
    public static function forget(): void
    {
        self::$resolved = null;
    }

    /**
     * The configured business types, in the owner's order.
     *
     * @return list<string>
     */
    public static function types(): array
    {
        return array_keys(self::resolved());
    }

    public static function isKnown(mixed $type): bool
    {
        return is_string($type) && array_key_exists($type, self::resolved());
    }

    /**
     * WHY a value is not acceptable — `''` when it IS.
     *
     * Two reasons and not one, because they are opposite facts and a merchant can act on only one
     * of them: {@see NONE_CONFIGURED} is the owner's withheld decision, and {@see NOT_ON_THE_LIST}
     * is a bad value. A single message would tell a merchant to fix something they cannot fix.
     *
     * A machine reason rather than a sentence: the caller decides what to SAY, in the reader's own
     * language, and the two reasons have their own translated strings. A reason string built here
     * would reach an Arabic screen in English.
     */
    public static function refusalFor(mixed $type): string
    {
        if (self::resolved() === []) {
            return self::NONE_CONFIGURED;
        }

        return self::isKnown($type) ? '' : self::NOT_ON_THE_LIST;
    }

    /**
     * The templates a business type offers, in the owner's order.
     *
     * @return list<string>
     */
    public static function templatesFor(mixed $type): array
    {
        if (! self::isKnown($type)) {
            return [];
        }

        return array_keys(self::resolved()[$type]);
    }

    /**
     * One template's field names.
     *
     * @return list<string>
     */
    public static function templateFields(mixed $type, mixed $template): array
    {
        if (! self::isKnown($type) || ! is_string($template)) {
            return [];
        }

        return self::resolved()[$type][$template] ?? [];
    }

    /**
     * WHAT TO CALL A BUSINESS TYPE ON SCREEN, with a readable fallback — and `''` for a type that
     * is not on the list.
     *
     * THE LIST IS OWNER-DECIDED, SO ITS TRANSLATIONS CANNOT BE SHIPPED IN ADVANCE, and
     * `__('business_type.example_trade')` with no entry returns **the key itself** — Laravel's
     * documented behaviour, and the measured reason `KycAuthority::kindLabel()` exists. A merchant
     * would read `business_type.example_trade` on their own product form.
     *
     * So the key is used when one exists and otherwise the machine name is humanised. The fallback
     * is never pretty prose; it is readable, and it never leaks a dotted key.
     *
     * `''` FOR AN UNKNOWN TYPE, deliberately: humanising an unknown value would make it look
     * legitimate on a screen, which is how a value the allowlist refuses ends up being displayed
     * as though it had been accepted.
     */
    public static function labelFor(mixed $type): string
    {
        if (! self::isKnown($type)) {
            return '';
        }

        return self::humanisedOrTranslated('business_type.' . $type, (string) $type);
    }

    /**
     * The same for a template field name. No allowlist check: a field name is only ever reached
     * through {@see templateFields()}, which has already done it.
     */
    public static function fieldLabel(mixed $name): string
    {
        if (! is_string($name) || preg_match(self::NAME_PATTERN, $name) !== 1) {
            return '';
        }

        return self::humanisedOrTranslated('business_type.field.' . $name, $name);
    }

    /**
     * A store's chosen business type, or null.
     *
     * RE-VALIDATED AGAINST THE LIST ON EVERY READ — see the class docblock. A stored value the
     * owner has since removed answers null rather than a dangling type.
     */
    public static function forStore(mixed $storeId): ?string
    {
        if (! is_numeric($storeId) || (int) $storeId <= 0) {
            return null;
        }

        if (self::resolved() === []) {
            /*
             * Short-circuited BEFORE the query, not after. With no types configured no stored value
             * can be valid, so the read is pointless — and this is the state the application ships
             * in, on a path the product form takes on every render.
             */
            return null;
        }

        $stored = Setting::query()
            ->where('store_id', (int) $storeId)
            ->where('name', (string) config('business_types.setting_name', 'business_type'))
            ->value('value');

        return self::isKnown($stored) ? (string) $stored : null;
    }

    /**
     * Store a store's business type, or refuse.
     *
     * Returns `''` on success and a reason from {@see refusalFor()} otherwise, so a caller cannot
     * mistake "refused" for "stored" — the shape `StoreColour::refusalFor()` uses for the same
     * reason. With the allowlist empty this refuses EVERY value, which is `J61`'s whole posture:
     * the door is built, gated and closed.
     *
     * `$storeId` and `$createdBy` are the caller's own resolved values, never request input. The
     * write goes through `Setting::booted()`, so `SettingOwnership::keep()` applies.
     */
    public static function rememberForStore(mixed $storeId, mixed $type, mixed $createdBy): string
    {
        if (! is_numeric($storeId) || (int) $storeId <= 0) {
            return self::NOT_ON_THE_LIST;
        }

        $reason = self::refusalFor($type);

        if ($reason !== '') {
            return $reason;
        }

        $name = (string) config('business_types.setting_name', 'business_type');

        $setting = Setting::query()
            ->where('store_id', (int) $storeId)
            ->where('name', $name)
            ->first() ?? new Setting();

        $setting->name = $name;
        $setting->value = (string) $type;
        $setting->store_id = (int) $storeId;

        /*
         * AN OWNER IS STAMPED ON A NEW ROW OR THE INSERT FAILS, AND THIS FALLBACK CLOSED A LATENT
         * 500 AT THE MOMENT THIS METHOD GOT ITS FIRST CALLER (PRD-002, 2026-12-06).
         *
         * `settings.created_by` is `$table->string()` with no `nullable()` and no default
         * (`create_settings_table`; nothing alters it since), and `SettingOwnership::keep()` returns
         * early for a NEW row whose writer did not stamp itself — so an unresolved owner is not "no
         * owner recorded", it is a NOT NULL violation at INSERT: *"NOT NULL constraint failed:
         * settings.created_by"* on SQLite, 1364 on MySQL in strict mode.
         *
         * This was recorded as LATENT rather than fixed when `ProductBundleDefinitions::forget()`
         * was found to have the identical shape — `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s
         * `PRD-005` row says so in those words, and the argument was that this method *"has NO
         * caller in `app/` at all"*, its only three call sites naming an owner inside its own test.
         * `ProductTemplateController::businessType()` is now that caller. It passes `auth()->id()`,
         * so the reachable path is covered either way; the fallback is here because the NEXT caller
         * is the one that would not, and the defect's whole history is that nobody noticed a `null`
         * owner until a door existed.
         */
        $owner = filter_var($createdBy, FILTER_VALIDATE_INT);

        if ($owner === false || $owner < 1) {
            $owner = filter_var(auth()->id(), FILTER_VALIDATE_INT);
        }

        if ($owner !== false && $owner > 0 && empty($setting->created_by)) {
            $setting->created_by = $owner;
        }

        $setting->save();

        return '';
    }

    /**
     * A translated label, or the machine name turned into words.
     *
     * `Lang::has()` is asked with `$fallback = false`, which IS the check: its third parameter
     * defaults to TRUE, so with the Arabic entry deleted it still answers true through the English
     * fallback. That exact trap made the first version of `KycDocumentKindsDecisionTest`'s label
     * census useless, measured by a mutation that survived it.
     */
    private static function humanisedOrTranslated(string $key, string $machineName): string
    {
        if (app('translator')->has($key, null, false)) {
            return (string) __($key);
        }

        return ucwords(str_replace('_', ' ', $machineName));
    }

    /**
     * The config, validated once per process.
     *
     * A malformed TYPE NAME is dropped, because the name reaches a translation key, a form value
     * and a stored setting. A malformed BODY is not a reason to drop the type — the name is the
     * allowlist entry, and a broken template list degrades to no templates rather than to no type.
     * That asymmetry is deliberate and is asserted in both directions.
     *
     * @return array<string, array<string, list<string>>>
     */
    private static function resolved(): array
    {
        if (self::$resolved !== null) {
            return self::$resolved;
        }

        $configured = config('business_types.types', []);

        if (! is_array($configured)) {
            return self::$resolved = [];
        }

        $out = [];

        foreach ($configured as $type => $body) {
            if (! is_string($type) || preg_match(self::NAME_PATTERN, $type) !== 1) {
                continue;
            }

            $out[$type] = self::templatesIn($body);
        }

        return self::$resolved = $out;
    }

    /** @return array<string, list<string>> */
    private static function templatesIn(mixed $body): array
    {
        if (! is_array($body) || ! isset($body['templates']) || ! is_array($body['templates'])) {
            return [];
        }

        $templates = [];

        foreach ($body['templates'] as $name => $definition) {
            if (! is_string($name) || preg_match(self::NAME_PATTERN, $name) !== 1) {
                continue;
            }

            $templates[$name] = self::fieldsIn($definition);
        }

        return $templates;
    }

    /** @return list<string> */
    private static function fieldsIn(mixed $definition): array
    {
        if (! is_array($definition) || ! isset($definition['fields']) || ! is_array($definition['fields'])) {
            return [];
        }

        return array_values(array_filter(
            $definition['fields'],
            static fn ($field): bool => is_string($field)
                && preg_match(self::NAME_PATTERN, $field) === 1
        ));
    }
}
