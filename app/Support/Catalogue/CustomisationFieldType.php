<?php

namespace App\Support\Catalogue;

use App\Support\Html\RichText;

/**
 * `PRD-003` — THE FIRST-PARTY CUSTOMISATION FIELD-TYPE VOCABULARY, WITH THE COLOUR THAT WAS MISSING.
 * =================================================================================================
 *
 * The decision, verbatim from `docs/development/master-plan/DECISION-ID-REGISTER.md`:
 *
 *     PRD-003  متغيرات وخيارات وتخصيصات نصية وملفات وألوان.
 *              Variants, options, and text/file/colour customisations
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A THIRD VOCABULARY, WHEN THE TREE ALREADY HAS TWO
 * -------------------------------------------------------------------------------------------------
 *
 * Because the two it has are both vendored, and neither models what `PRD-003` asks for:
 *
 *   `Workdo\AdditionalFieldInCheckout\app\Models\AdditionalField::$type`
 *       text, password, email, number, select, textarea — collected ONCE PER ORDER and stored in
 *       `checkout_additional_fields(order_id, field_name, value)`. No product column at all.
 *
 *   `Workdo\AdditionalCustomFields` — three hand-copied `$types` arrays in `SettingController`
 *       (`create()`, `edit()` and the `in:` rule of `update()`, which already disagree with each
 *       other: the validator admits four of the seven the form offers). Its values are authored by
 *       the MERCHANT per product and rendered as a read-only *"Product Specifications"* list, so it
 *       is a spec sheet rather than anything a shopper types into.
 *
 * Neither offers a colour, and `packages/workdo/` is not edited here — an in-place edit is reverted
 * by the next upstream update and leaves no patch record (CLAUDE.md §2, enforced by
 * `guard-no-workdo-changes.sh`). So the vocabulary `PRD-003` needs is declared in the host app,
 * once, and the two vendored lists are left untouched.
 *
 * -------------------------------------------------------------------------------------------------
 * ONE CANONICAL SPELLING, `colour`, WITH `color` AS AN INPUT ALIAS
 * -------------------------------------------------------------------------------------------------
 *
 * Both spellings are unavoidable: HTML's control is `<input type="color">` and cannot be renamed,
 * while this repository's product English is British (`App\Support\Branding\StoreColour`, the plan's
 * own *"text/file/colour customisations"*). Two spellings in one column would mean two populations
 * of rows and a `where('type', …)` that silently reads half of them.
 *
 * So `normalise()` maps TOWARDS `colour` and never away from it. Nothing is ever stored as `color`;
 * the HTML attribute is emitted as `color` at the view, which is a rendering detail rather than a
 * stored value. `CustomisationFieldTypeTest` asserts the direction on its own, because a
 * `normalise()` that answered `color` would satisfy every other case in that file.
 *
 * -------------------------------------------------------------------------------------------------
 * THE VALUE RULES DELEGATE; THEY DO NOT RE-IMPLEMENT
 * -------------------------------------------------------------------------------------------------
 *
 * A colour a shopper chose is printed back on the merchant's order screen, so it is a style sink,
 * and this repository already has one answer for *"is this string safe where a colour goes"*:
 * {@see RichText::cssColor()}. A second `#RRGGBB` regex beside it is the duplicated-rule hazard
 * CLAUDE.md records — the second copy is the one that is wrong — so this class calls it.
 *
 * -------------------------------------------------------------------------------------------------
 * WHERE THE CUSTOMISATION **PRICE** WOULD GO — `PRD-004`, DELIBERATELY NOT BUILT HERE
 * -------------------------------------------------------------------------------------------------
 *
 * `PRD-004` (*«حفظ خيارات التخصيص والسعر في سجل الطلب»* — store the customisation choice AND ITS
 * PRICE in the order record) is a separate decision and is being built elsewhere as `PRICE-003`.
 * Nothing in this class, in `product_customisations` or in `product_customisation_values` carries a
 * price, a surcharge or an amount, and no existing price column is touched.
 *
 * The shape is chosen so that it can be added without a rewrite, and the two places are named here
 * so whoever does it does not have to re-derive them:
 *
 *   1. **The offer.** `product_customisations.options` is a JSON list of `{value, label}` objects
 *      (see {@see cleanOptions()}). A per-option surcharge is a third key on the same object, which
 *      is an additive change to a JSON column and no migration at all. A field-level surcharge that
 *      does not vary by option is one nullable decimal column on `product_customisations`.
 *   2. **The record.** `product_customisation_values` is the row that rides a single order line, and
 *      it already SNAPSHOTS `label` and `type` so that renaming a field does not rewrite history.
 *      The charged amount is the third snapshot on that row: one nullable decimal column, written by
 *      the same code that writes the snapshot it sits beside. That is what makes `PRD-004`'s *"in the
 *      order record"* true, and it is why the value row exists per line rather than per order.
 */
final class CustomisationFieldType
{
    /** A single-line engraving, a name, a monogram. */
    public const TEXT = 'text';

    /** A longer message — a gift note, delivery instructions for one item. */
    public const TEXTAREA = 'textarea';

    /** `PRD-003`'s "ألوان". The canonical token; `color` is an accepted input spelling. */
    public const COLOUR = 'colour';

    /** `PRD-003`'s "ملفات" — a shopper's artwork, photograph or proof, attached to ONE product. */
    public const FILE = 'file';

    /** A fixed choice list the merchant authored. */
    public const SELECT = 'select';

    /**
     * Input spellings that mean a canonical token. Only the colour needs one today; the map exists
     * rather than a special case so the next unavoidable second spelling has somewhere to go.
     *
     * @var array<string,string>
     */
    private const ALIASES = [
        'color' => self::COLOUR,
    ];

    /** The order is the order the merchant's `<select>` offers, so it is a product decision. */
    public const ORDER = [
        self::TEXT,
        self::TEXTAREA,
        self::SELECT,
        self::COLOUR,
        self::FILE,
    ];

    /** @return list<string> */
    public static function all(): array
    {
        return self::ORDER;
    }

    /**
     * Translation keys for the merchant's type picker.
     *
     * Keys, not sentences: every one has a row in BOTH `resources/lang/en.json` and
     * `resources/lang/ar.json`, because a missing Arabic key renders English to an Arabic merchant.
     *
     * @return array<string,string>
     */
    public static function labels(): array
    {
        return [
            self::TEXT => 'Short text',
            self::TEXTAREA => 'Long text',
            self::SELECT => 'Choice list',
            self::COLOUR => 'Colour',
            self::FILE => 'File upload',
        ];
    }

    /** The canonical token for whatever was posted, or null when it is not in this vocabulary. */
    public static function normalise(mixed $type): ?string
    {
        if (! is_string($type)) {
            return null;
        }

        $token = strtolower(trim($type));

        $token = self::ALIASES[$token] ?? $token;

        return in_array($token, self::ORDER, true) ? $token : null;
    }

    public static function isKnown(mixed $type): bool
    {
        return self::normalise($type) !== null;
    }

    /**
     * Whether the merchant must supply a choice list for this type.
     *
     * A `select` with no options is an empty dropdown; a `colour` with no swatches is a free-text
     * colour box a shopper can put anything in. Both are refused at the door rather than rendered
     * as nothing — the merchant chooses which colours this product can be made in, exactly as they
     * choose the entries of a choice list.
     */
    public static function needsOptions(mixed $type): bool
    {
        return in_array(self::normalise($type), [self::SELECT, self::COLOUR], true);
    }

    public static function storesAFile(mixed $type): bool
    {
        return self::normalise($type) === self::FILE;
    }

    /**
     * A shopper's answer, cleaned for storage — or null when it is not an answer at all.
     *
     * NULL IS "NO ANSWER" AND NOT "INVALID", and the caller must treat it as a refusal when the
     * field is required. Returning an empty string instead would store a row that looks answered.
     *
     * The FILE type is not judged here: an upload is a path, and the one authority on a stored path
     * in this repository is `App\Services\StoredPathPolicy`. Asking a second class is how a second
     * answer gets written.
     */
    public static function cleanValue(mixed $type, mixed $value): ?string
    {
        $token = self::normalise($type);

        if ($token === null || $token === self::FILE || ! is_string($value)) {
            return null;
        }

        if ($token === self::COLOUR) {
            // The ONE colour rule in this repository. Not re-implemented here — see the header.
            return RichText::cssColor($value);
        }

        // Control characters out (Flysystem refuses `\p{C}` in a path and nothing refuses it in a
        // column), then trim. A `<` or an `&` STAYS: the value prints through Blade's `{{ }}`, and
        // a merchant who engraved `A & B` must read `A & B` back.
        $clean = preg_replace('/[\p{C}]/u', '', $value) ?? '';
        $clean = trim($clean);

        return $clean === '' ? null : $clean;
    }

    /**
     * The merchant's choice list, cleaned — a list of `{value, label}` objects, or `[]`.
     *
     * The VALUE is what rides the order row and the LABEL is what the shopper reads, kept apart so
     * that renaming "Royal blue" to "Navy" does not rewrite what was ordered. For a colour the value
     * is judged by the shared colour rule, so a swatch list cannot carry anything a style sink would
     * not accept.
     *
     * @param  mixed  $options  whatever the form or the column held
     * @return list<array{value: string, label: string}>
     */
    public static function cleanOptions(mixed $type, mixed $options): array
    {
        $token = self::normalise($type);

        if (! self::needsOptions($token) || ! is_array($options)) {
            return [];
        }

        $clean = [];
        $seen = [];

        foreach ($options as $option) {
            if (is_string($option)) {
                $option = ['value' => $option, 'label' => $option];
            }

            if (! is_array($option)) {
                continue;
            }

            $rawValue = $option['value'] ?? null;
            $rawLabel = $option['label'] ?? $rawValue;

            $value = $token === self::COLOUR
                ? RichText::cssColor(is_string($rawValue) ? $rawValue : '')
                : self::cleanValue(self::TEXT, $rawValue);

            if ($value === null) {
                continue;
            }

            $label = self::cleanValue(self::TEXT, $rawLabel) ?? $value;

            // A duplicate value would make two rows in one dropdown answer to the same stored token.
            if (isset($seen[$value])) {
                continue;
            }

            $seen[$value] = true;

            /*
             * `PRICE-003` / `PRD-004` — THE PER-OPTION SURCHARGE, AND IT IS OMITTED WHEN THERE IS
             * NONE. The create migration's own header prescribed this shape: *"a per-OPTION
             * surcharge is a third key inside the existing `options` JSON (`{value, label}` ->
             * `{value, label, surcharge}`): no migration at all"*.
             *
             * OMITTED RATHER THAN WRITTEN AS `'0.00'`, which is the whole reason this is additive:
             * every option list a merchant stored before today re-serialises BYTE-IDENTICALLY, so
             * no stored row changes, no diff appears on a screen nobody edited, and
             * `PrdCustomisationAndCollectionsTest`'s option-shape assertion keeps holding for the
             * options that carry no charge. `CustomisationSurcharge::cleanAmount()` is the single
             * normaliser and answers `null` for absent, blank, non-numeric, negative and
             * zero-after-rounding alike.
             *
             * A NEGATIVE IS REFUSED, NOT CLAMPED. A customisation that REDUCED a price would be a
             * sixth `DiscountStackPolicy` layer wearing a surcharge's name, which is the one shape
             * `CustomisationSurcharge`'s header forbids.
             */
            $surcharge = CustomisationSurcharge::cleanAmount($option[CustomisationSurcharge::KEY] ?? null);

            $entry = ['value' => $value, 'label' => $label];

            if ($surcharge !== null) {
                $entry[CustomisationSurcharge::KEY] = $surcharge;
            }

            $clean[] = $entry;
        }

        return $clean;
    }

    /**
     * Whether a cleaned answer is one of the offered options.
     *
     * ASKED OF THE ROWS AND NOT OF THE SPELLING: the comparison is against the cleaned `value` of
     * each stored option, which for a colour has already been lower-cased by the shared rule, so
     * `#AABBCC` and `#aabbcc` are one option rather than an accepted answer nobody offered.
     *
     * @param  list<array{value: string, label: string}>  $options
     */
    public static function offers(array $options, string $value): bool
    {
        foreach ($options as $option) {
            if (($option['value'] ?? null) === $value) {
                return true;
            }
        }

        return false;
    }
}
