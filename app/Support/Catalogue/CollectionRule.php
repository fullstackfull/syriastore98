<?php

namespace App\Support\Catalogue;

/**
 * `PRD-006` — "ذكية": THE SMART-COLLECTION RULE VOCABULARY.
 * =================================================================================================
 *
 * A rule is `{field, operator, value}`. A collection carries a list of them plus a match mode
 * (`all` or `any`), and {@see \App\Services\ProductCollectionResolver} turns them into predicates
 * on `products` — beside a `store_id` predicate it writes itself, which is the control of record.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY NOT `flash_sale_conditions`, THE RULE ENGINE THAT ALREADY EXISTS
 * -------------------------------------------------------------------------------------------------
 *
 * It is a genuine rule-based product selector — its `condition` column documents Shop / Product /
 * Category / Product price — and it is bound to `flashsale_id`. Its rules can only select products
 * for a flash SALE. Re-pointing that column would change what every live flash sale selects, which
 * is a change to merchants' running discounts, so this is a separate vocabulary and
 * `flash_sale_conditions` is not touched.
 *
 * -------------------------------------------------------------------------------------------------
 * THE DESIGN IS A SAFE SET, AND THAT IS THE WHOLE SECURITY ARGUMENT
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md: *when a census hunts for something dangerous, enumerate the SAFE set instead* — a list
 * of dangerous spellings is always short by the one nobody thought of (a concatenation census keyed
 * on `'literal' . $var` reported ONE dynamic raw-SQL site where there are FIFTEEN). So:
 *
 *   - {@see FIELDS} is a closed map of `column => the operators that column accepts`. A rule whose
 *     pair is not in it is DROPPED, not ignored downstream.
 *   - **`store_id` is not in it, and neither is `id` or `created_by`.** A merchant-authored
 *     predicate on the tenancy column would be a tenancy decision taken from merchant input, which
 *     is the shape that has produced four separate defects here. Keeping it out of the vocabulary
 *     means the question never arises, rather than being answered by a second guard somewhere.
 *   - The field name a builder sees is a KEY OF THIS MAP and never the posted string, so no column
 *     name is ever interpolated from input.
 *   - Every VALUE is bound, and an id value is judged with `FILTER_VALIDATE_INT` rather than
 *     `is_numeric` — CLAUDE.md records why: `is_numeric` accepts `'5.9'` and rejects `'5abc'`,
 *     while MySQL coerces `'5abc'` to row 5 in a `WHERE id = ?`.
 *
 * `fieldsNamingAnotherRow()` is the second half of the tenancy question and is NOT answered here:
 * a rule may legitimately say `category_id equals 7`, and whether category 7 belongs to THIS store
 * is a question about rows, which only the writer (with a store and a database) can ask. The
 * controller does, before saving.
 */
final class CollectionRule
{
    /** How the clauses combine. `all` is an AND, `any` an OR. */
    public const MATCH_ALL = 'all';

    public const MATCH_ANY = 'any';

    /** A value that is an integer row id. */
    private const KIND_ID = 'id';

    /** A value that is a number — a price, a stock level. */
    private const KIND_NUMBER = 'number';

    /** A value that is free text. */
    private const KIND_TEXT = 'text';

    /** A value that is 0 or 1. */
    private const KIND_FLAG = 'flag';

    /**
     * THE SAFE SET: `products` column => the operators it accepts.
     *
     * Adding a row here is the whole of adding a rule field, and it is a REVIEWED act: the column
     * must be one a merchant may select on, and if it names another store's row it must also be
     * added to {@see fieldsNamingAnotherRow()} or the writer will not check its ownership.
     */
    private const FIELDS = [
        'category_id' => ['equals', 'not_equals'],
        'brand_id' => ['equals', 'not_equals'],
        'label_id' => ['equals', 'not_equals'],
        'tag_id' => ['has_tag', 'not_has_tag'],
        'name' => ['contains', 'not_contains', 'starts_with', 'ends_with'],
        'price' => ['equals', 'greater_than', 'less_than', 'at_least', 'at_most'],
        'sale_price' => ['equals', 'greater_than', 'less_than', 'at_least', 'at_most'],
        'product_stock' => ['equals', 'greater_than', 'less_than', 'at_least', 'at_most'],
        'trending' => ['equals'],
    ];

    /** operator => the kind of value it takes. */
    private const OPERATORS = [
        'equals' => null,            // the field's own kind
        'not_equals' => null,
        'greater_than' => self::KIND_NUMBER,
        'less_than' => self::KIND_NUMBER,
        'at_least' => self::KIND_NUMBER,
        'at_most' => self::KIND_NUMBER,
        'contains' => self::KIND_TEXT,
        'not_contains' => self::KIND_TEXT,
        'starts_with' => self::KIND_TEXT,
        'ends_with' => self::KIND_TEXT,
        'has_tag' => self::KIND_ID,
        'not_has_tag' => self::KIND_ID,
    ];

    /** field => the kind of value it holds, when the operator does not decide. */
    private const FIELD_KINDS = [
        'category_id' => self::KIND_ID,
        'brand_id' => self::KIND_ID,
        'label_id' => self::KIND_ID,
        'tag_id' => self::KIND_ID,
        'name' => self::KIND_TEXT,
        'price' => self::KIND_NUMBER,
        'sale_price' => self::KIND_NUMBER,
        'product_stock' => self::KIND_NUMBER,
        'trending' => self::KIND_FLAG,
    ];

    /** @return array<string,list<string>> */
    public static function fields(): array
    {
        return self::FIELDS;
    }

    /** @return array<string,string|null> */
    public static function operators(): array
    {
        return self::OPERATORS;
    }

    /** @return array<string,string> field => translation key for the merchant's form */
    public static function fieldLabels(): array
    {
        return [
            'category_id' => 'Category',
            'brand_id' => 'Brand',
            'label_id' => 'Label',
            'tag_id' => 'Tag',
            'name' => 'Product name',
            'price' => 'Price',
            'sale_price' => 'Sale price',
            'product_stock' => 'Stock',
            'trending' => 'Trending',
        ];
    }

    /** @return array<string,string> operator => translation key */
    public static function operatorLabels(): array
    {
        return [
            'equals' => 'is',
            'not_equals' => 'is not',
            'greater_than' => 'is more than',
            'less_than' => 'is less than',
            'at_least' => 'is at least',
            'at_most' => 'is at most',
            'contains' => 'contains',
            'not_contains' => 'does not contain',
            'starts_with' => 'starts with',
            'ends_with' => 'ends with',
            'has_tag' => 'is tagged',
            'not_has_tag' => 'is not tagged',
        ];
    }

    /**
     * The fields whose value is the id of a row that BELONGS TO A STORE.
     *
     * The writer must check each against the current store before saving — "ask about the rows, not
     * the values". `Category` is not in `config/tenancy.php`'s `scoped_models`, so nothing else
     * will: `Category::find($id)` reaches every tenant's taxonomy, which is `GAP-234`.
     *
     * @return list<string>
     */
    public static function fieldsNamingAnotherRow(): array
    {
        return ['brand_id', 'category_id', 'label_id', 'tag_id'];
    }

    /**
     * The table each of those fields names, so a writer can ask whether the row is the caller's.
     *
     * A MAP AND NOT A CONVENTION. Deriving `brand_id` -> `brands` by chopping `_id` and pluralising
     * gives the WRONG table for three of the four here: the tables are `product_brands`,
     * `categories` (not `categorys`) and `product_labels`. A convention that is wrong three times
     * in four is a lookup table with extra steps, and the failure mode of getting it wrong is a
     * query against a table that does not exist — or, worse, one that does and holds something else.
     *
     * `tableFor()` returns null for every field that names no row, so a caller may ask about any
     * field without first consulting `fieldsNamingAnotherRow()`; the two are kept consistent by
     * `CollectionRuleTest::test_every_field_naming_another_row_has_a_table_and_no_other_field_does`.
     *
     * @return array<string, string>
     */
    public static function tables(): array
    {
        return [
            'brand_id' => 'product_brands',
            'category_id' => 'categories',
            'label_id' => 'product_labels',
            'tag_id' => 'tags',
        ];
    }

    /** The table the field's value is an id in, or null when the field names no row at all. */
    public static function tableFor(string $field): ?string
    {
        return self::tables()[$field] ?? null;
    }

    /**
     * Keep only the rules that are entirely well formed; drop every other one.
     *
     * DROPPING RATHER THAN THROWING is deliberate for the STORED value: a collection whose rule set
     * has decayed (a category deleted, a column retired) must still resolve to the rules that are
     * still good, rather than failing the merchant's whole shop front. The merchant's FORM refuses
     * instead — `ProductCollectionController` compares the posted count with the cleaned count and
     * names what it dropped, so a typo is reported rather than silently swallowed.
     *
     * @return list<array{field: string, operator: string, value: string}>
     */
    public static function clean(mixed $rules): array
    {
        if (! is_array($rules)) {
            return [];
        }

        $clean = [];

        foreach ($rules as $rule) {
            $one = self::cleanOne($rule);

            if ($one !== null) {
                $clean[] = $one;
            }
        }

        return $clean;
    }

    /** @return array{field: string, operator: string, value: string}|null */
    public static function cleanOne(mixed $rule): ?array
    {
        if (! is_array($rule)) {
            return null;
        }

        $field = is_string($rule['field'] ?? null) ? strtolower(trim($rule['field'])) : '';
        $operator = is_string($rule['operator'] ?? null) ? strtolower(trim($rule['operator'])) : '';

        // THE SAFE-SET GATE. An undeclared field, or an operator this field does not accept, is
        // dropped here — before anything downstream can be asked to interpret it.
        if (! isset(self::FIELDS[$field]) || ! in_array($operator, self::FIELDS[$field], true)) {
            return null;
        }

        $value = self::cleanValue(
            self::OPERATORS[$operator] ?? self::FIELD_KINDS[$field],
            $rule['value'] ?? null
        );

        if ($value === null) {
            return null;
        }

        return ['field' => $field, 'operator' => $operator, 'value' => $value];
    }

    /** The cleaned value for a kind, or null when it is not one. */
    private static function cleanValue(string $kind, mixed $value): ?string
    {
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }

        if (! is_string($value)) {
            return null;
        }

        // Control characters out before anything is judged: a NUL inside a value is refused by
        // Flysystem downstream and by nothing in between.
        $value = trim(preg_replace('/[\p{C}]/u', '', $value) ?? '');

        if ($value === '') {
            return null;
        }

        return match ($kind) {
            // FILTER_VALIDATE_INT, not is_numeric: `is_numeric` accepts '5.9' and rejects '5abc',
            // while MySQL coerces '5abc' to row 5 in a `WHERE id = ?`.
            self::KIND_ID => filter_var($value, FILTER_VALIDATE_INT) === false ? null : $value,

            self::KIND_NUMBER => preg_match('/^-?\d+(\.\d+)?$/', $value) === 1 ? $value : null,

            self::KIND_FLAG => in_array($value, ['0', '1'], true) ? $value : null,

            default => $value,
        };
    }

    /**
     * `all` or `any`, falling back to `all`.
     *
     * THE FALLBACK IS THE STRICTER OF THE TWO, on purpose. `any` on an unreadable value would
     * WIDEN what a collection selects, and widening is the direction that shows a shopper a
     * product the merchant did not choose.
     */
    public static function normaliseMatch(mixed $match): string
    {
        $token = is_string($match) ? strtolower(trim($match)) : '';

        return $token === self::MATCH_ANY ? self::MATCH_ANY : self::MATCH_ALL;
    }

    /**
     * The character that escapes a `LIKE` wildcard in a pattern this class builds.
     *
     * **NOT THE BACKSLASH, AND THAT IS A MEASURED DECISION RATHER THAN A STYLE ONE.** The first
     * draft used `\`, which is MySQL's own default, and it broke in both directions:
     *
     *   - SQLite has **no** default escape character at all, so `LIKE '%50\%%'` matched NOTHING
     *     there while matching correctly on MySQL (measured 2026-12-05). A pattern that behaves
     *     differently in the suite and in production is the P01-SEC-13 shape running backwards.
     *   - Emitting an explicit `ESCAPE` clause does not rescue the backslash either, because the
     *     two engines need DIFFERENT LITERAL TEXT for the same character: `ESCAPE '\'` is what
     *     SQLite wants and is an unterminated string on MySQL, where the backslash escapes the
     *     closing quote; MySQL wants `ESCAPE '\\'`, which SQLite rejects with *"ESCAPE expression
     *     must be a single character"*. Measured, both ways.
     *
     * `!` is an ordinary character inside a string literal on MySQL, MariaDB, SQLite and
     * PostgreSQL, so ONE clause is correct everywhere and the suite measures what production does.
     */
    public const LIKE_ESCAPE = '!';

    /**
     * THE ONE PLACE A TEXT RULE BECOMES A `LIKE` PATTERN, AND THE ONE PLACE WILDCARDS ARE ESCAPED.
     *
     * A merchant searching for `50%` means the characters `50%`, not "anything". The STORED value
     * stays verbatim — it is what they read back in their own form — so the escaping lives here,
     * where the pattern is built, and nowhere else.
     *
     * The escape character is escaped FIRST. Doing `%` first would turn `!` into part of an
     * already-escaped pair and the second pass would escape the wrong character.
     */
    public static function likePattern(string $operator, string $value): string
    {
        $e = self::LIKE_ESCAPE;

        $escaped = str_replace([$e, '%', '_'], [$e . $e, $e . '%', $e . '_'], $value);

        return match ($operator) {
            'starts_with' => $escaped . '%',
            'ends_with' => '%' . $escaped,
            default => '%' . $escaped . '%',
        };
    }
}
