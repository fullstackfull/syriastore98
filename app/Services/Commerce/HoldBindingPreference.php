<?php

namespace App\Services\Commerce;

use App\Models\Setting;
use App\Services\StockHolds;
use App\Support\Commerce\HoldBindingPolicy;

/**
 * `INV-002` / `INV-004` — THE STORE'S CHOICE ABOUT WHETHER ITS RESERVATIONS BIND THE SALE GATE.
 * ==================================================================================================
 *
 * `D-05` makes this a PER-STORE policy, and the reason merchants legitimately differ is concrete: a
 * made-to-order workshop reserving units it has not built wants its holds to be bookkeeping, and a
 * stockist promising units off a shelf wants them to be a guarantee. One answer would be wrong for
 * one of them, and the one it would be wrong for would discover it through a customer complaint.
 *
 * -------------------------------------------------------------------------------------------------
 * WHERE IT LIVES, AND THE THREE REASONS IT IS NOT A MIGRATION, A MODEL OR A `DB::table()`.
 *
 * One JSON document per store under {@see SETTING_NAME}, the shape
 * {@see BackorderPromises} already uses on this surface, for the same three reasons it records: a
 * persistent migration is reserved to the owner (`CLAUDE.md` section 2); a file in `app/Models/`
 * cannot be added without an edit to the caching census, which is asserted against `glob()`; and a
 * `DB::table()` is counted by three raw-query censuses over `app/`. The same cost applies too and
 * is worth naming: no index, so this is read once per request that needs it and never per line.
 *
 * `Setting` is NOT in `config/tenancy.php`'s `scoped_models`, so its global scope adds no predicate
 * for anybody. Every read and write here names `store_id` explicitly, from the store the CALLER
 * resolved — never from request input, which is the distinction that has produced four defects in
 * this codebase.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FALLBACK IS THE HOLDER TYPE'S DEFAULT, NOT A STORED VALUE, AND NOT "DOES NOT BIND".
 *
 * An unreadable store, a missing document, a document that will not decode and a stale word the
 * vocabulary no longer contains all fall through to {@see HoldBindingPolicy::defaultFor()}. So a
 * store that has never opened the screen gets `D-05`'s defaults — its merchant commitments bind —
 * and that is the decision, not an accident of storage. Reading a missing document as *"does not
 * bind"* would have made the ruling opt-in, which is the inversion `INV-004`'s *by default* names.
 *
 * **THIS CHANGES THE BEHAVIOUR OF EVERY EXISTING STORE THAT HOLDS STOCK, which is a thing to say
 * out loud rather than leave in a diff.** It is the ruled behaviour and the ledger is nine days
 * old, so the population is small; a merchant who wants the old behaviour has a screen for it.
 */
final class HoldBindingPreference
{
    /** The `settings.name` the per-store JSON document lives under. */
    public const SETTING_NAME = 'stock_hold_binding';

    public const MALFORMED = 'malformed_hold_binding_choice';

    /**
     * THE STORE'S CHOICE FOR EVERY HOLDER TYPE, with each type's default where it has not chosen.
     *
     * Keyed by holder type and complete: a caller never has to ask whether a key is present, which
     * is what keeps a missing key from being read as a missing decision.
     *
     * @return array<string, string>
     */
    public static function forStore(mixed $storeId): array
    {
        $document = self::document($storeId);
        $out = [];

        foreach (StockHolds::HOLDER_TYPES as $type) {
            $out[$type] = HoldBindingPolicy::recognised($document[$type] ?? null, $type);
        }

        return $out;
    }

    /**
     * THE HOLDER TYPES WHOSE HOLDS THIS STORE'S SALE GATE MUST SUBTRACT.
     *
     * The gate's one question, answered as a list so the predicate is built from a `whereIn` rather
     * than from a second reading of the same document. **AN EMPTY LIST IS A REAL ANSWER** — the
     * store has turned every type off — and the gate must then add no predicate at all rather than
     * a `whereIn` over nothing, which in SQL is a contradiction that would subtract zero but still
     * cost the subquery. The gate checks for empty; this method does not pretend it cannot happen.
     *
     * @return list<string>
     */
    public static function bindingTypesFor(mixed $storeId): array
    {
        return array_values(array_keys(array_filter(
            self::forStore($storeId),
            static fn (string $choice): bool => $choice === HoldBindingPolicy::BINDS
        )));
    }

    /**
     * Store the choices this merchant made. Returns `''` on success, else a reason.
     *
     * A POSTED TYPE OUTSIDE THE VOCABULARY IS REFUSED RATHER THAN IGNORED, because a screen that
     * silently drops a field is a screen a merchant believes they have configured. A posted CHOICE
     * outside the vocabulary is refused for the same reason — `HoldBindingPolicy::recognised()`'s
     * tolerant reading is for a STORED value that may predate a vocabulary change, never for one
     * arriving from a form.
     *
     * @param  array<string, mixed>  $choices  holder type => choice
     */
    public static function remember(mixed $storeId, mixed $choices, mixed $createdBy = null): string
    {
        $store = filter_var($storeId, FILTER_VALIDATE_INT);

        if ($store === false || $store < 1 || ! is_array($choices) || $choices === []) {
            return self::MALFORMED;
        }

        $document = self::document($store);

        foreach ($choices as $type => $choice) {
            if (! is_string($type) || ! in_array($type, StockHolds::HOLDER_TYPES, true)) {
                return self::MALFORMED;
            }

            if (! is_string($choice) || ! in_array($choice, HoldBindingPolicy::CHOICES, true)) {
                return self::MALFORMED;
            }

            $document[$type] = $choice;
        }

        self::write($store, $document, $createdBy);

        return '';
    }

    /** @return array<string, mixed> */
    private static function document(mixed $storeId): array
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
    private static function write(int $storeId, array $document, mixed $createdBy): void
    {
        $setting = Setting::query()
            ->where('store_id', $storeId)
            ->where('name', self::SETTING_NAME)
            ->first() ?? new Setting();

        $setting->name = self::SETTING_NAME;
        $setting->value = (string) json_encode($document);
        $setting->store_id = $storeId;

        $owner = filter_var($createdBy, FILTER_VALIDATE_INT);

        if ($owner === false || $owner < 1) {
            $owner = filter_var(auth()->id(), FILTER_VALIDATE_INT);
        }

        /*
         * `empty()` AHEAD OF THE ASSIGNMENT, so an UPDATE never re-homes a row -- the rule
         * `SettingOwnership` exists to enforce -- and an owner is stamped on a NEW row or the INSERT
         * fails on a NOT NULL column. Copied from `BackorderPromises::write()` deliberately rather
         * than extracted: a shared writer would be a fourth reader of `settings` whose store id
         * comes from somewhere a reader of THIS file cannot see.
         */
        if ($owner !== false && $owner > 0 && empty($setting->created_by)) {
            $setting->created_by = $owner;
        }

        $setting->save();
    }
}
