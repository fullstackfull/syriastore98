<?php

namespace Tests\Unit\Catalogue;

use App\Support\Catalogue\CollectionKind;
use App\Support\Catalogue\CollectionRule;
use App\Support\Catalogue\CollectionSort;
use PHPUnit\Framework\TestCase;

/**
 * `PRD-006` — THE SMART-COLLECTION RULE VOCABULARY, AND WHAT IT REFUSES.
 * =================================================================================================
 *
 *     PRD-006  مجموعات منتجات يدوية وذكية وربطها بالثيمات.
 *              Manual and smart product collections, linked to themes
 *
 * "ذكية" is the smart half. The only rule-based product selector that existed is
 * `flash_sale_conditions`, and it is bound to `flashsale_id` — its rules can select products for a
 * flash SALE and nothing else. Re-pointing that column would change what every live flash sale
 * selects, so this is a separate vocabulary and `flash_sale_conditions` is untouched.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS FILE ASSERTS AND WHAT IT DOES NOT
 * -------------------------------------------------------------------------------------------------
 *
 * This is the PURE half: which fields and operators exist, how a posted rule set is normalised, and
 * what is thrown away. It boots no application and touches no database, so it stays in the fast
 * blocking suite.
 *
 * The half that matters most — that a rule NEVER selects another tenant's product, whatever it says
 * — cannot be asserted here, because it is a property of the emitted SQL and of the store predicate
 * the resolver writes beside it. That lives in
 * `tests/Feature/Commerce/ProductCollectionResolverTest`, with two merchants and two catalogues.
 *
 * -------------------------------------------------------------------------------------------------
 * NORMALISATION IS A SAFE-SET FILTER, WHICH IS THE WHOLE DESIGN
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md: *when a census hunts for something dangerous, enumerate the SAFE set instead* — a list
 * of dangerous spellings is always short by the one nobody thought of. `CollectionRule::clean()`
 * therefore keeps only `(field, operator)` pairs that are **declared** and drops everything else,
 * so an unthought-of field name is refused by default rather than reaching a query builder. The
 * cases below drive that with field names that would be interesting if they got through —
 * `store_id` above all, which is the one column a merchant must never be able to put in a rule.
 */
class CollectionRuleTest extends TestCase
{
    public function test_the_two_kinds_are_manual_and_smart(): void
    {
        $this->assertSame(['manual', 'smart'], CollectionKind::all());
        $this->assertSame('manual', CollectionKind::MANUAL);
        $this->assertSame('smart', CollectionKind::SMART);

        $this->assertSame('manual', CollectionKind::normalise(' Manual '));
        $this->assertNull(
            CollectionKind::normalise('automatic'),
            'an unknown kind must not be coerced into a default: a collection silently becoming '
            . 'manual would show no products and look like a bug in the rules'
        );
    }

    public function test_every_declared_field_declares_the_operators_it_accepts(): void
    {
        $this->assertNotEmpty(CollectionRule::fields());

        foreach (CollectionRule::fields() as $field => $operators) {
            $this->assertNotEmpty($operators, "field `{$field}` accepts no operator, so it is dead");

            foreach ($operators as $operator) {
                $this->assertArrayHasKey(
                    $operator,
                    CollectionRule::operators(),
                    "field `{$field}` names operator `{$operator}`, which is not declared"
                );
            }
        }
    }

    /** A rule set a merchant could really write, kept intact. */
    public function test_a_well_formed_rule_set_survives(): void
    {
        $clean = CollectionRule::clean([
            ['field' => 'category_id', 'operator' => 'equals', 'value' => '7'],
            ['field' => 'price', 'operator' => 'less_than', 'value' => '50'],
            ['field' => 'name', 'operator' => 'contains', 'value' => 'summer'],
        ]);

        $this->assertCount(3, $clean);
        $this->assertSame(
            ['field' => 'category_id', 'operator' => 'equals', 'value' => '7'],
            $clean[0]
        );
        $this->assertSame('less_than', $clean[1]['operator']);
        $this->assertSame('summer', $clean[2]['value']);
    }

    /**
     * THE ONE THAT MATTERS MOST: `store_id` is not a field a merchant may rule on.
     *
     * If it were, a merchant could write `store_id equals <someone else's>` and the resolver's own
     * predicate would be the only thing between that rule and another tenant's catalogue. Keeping
     * it out of the declared set means the question never arises — which is the safe-set design
     * rather than a second guard.
     */
    public function test_the_tenancy_column_is_not_a_rule_field(): void
    {
        foreach (['store_id', 'created_by', 'id'] as $forbidden) {
            $this->assertArrayNotHasKey(
                $forbidden,
                CollectionRule::fields(),
                "`{$forbidden}` must never be a rule field: a merchant-authored predicate on it "
                . 'would be a tenancy decision taken from merchant input.'
            );

            $this->assertSame(
                [],
                CollectionRule::clean([['field' => $forbidden, 'operator' => 'equals', 'value' => '1']]),
                "a rule naming `{$forbidden}` must be dropped entirely, not merely ignored later"
            );
        }
    }

    public function test_an_undeclared_operator_for_a_declared_field_is_dropped(): void
    {
        // `name` takes text operators; `greater_than` is not one of them.
        $this->assertSame(
            [],
            CollectionRule::clean([['field' => 'name', 'operator' => 'greater_than', 'value' => 'a']]),
            'an operator that is declared but not for THIS field must be dropped — a numeric '
            . 'comparison against a varchar is a silently wrong answer rather than an error.'
        );

        // and the pairing really is per field: the same operator on a numeric field survives.
        $this->assertCount(
            1,
            CollectionRule::clean([['field' => 'price', 'operator' => 'greater_than', 'value' => '1']]),
            'PREMISE: `greater_than` is a real operator, so the case above tested the PAIRING.'
        );
    }

    public function test_rubbish_is_dropped_rather_than_half_kept(): void
    {
        $this->assertSame([], CollectionRule::clean('not an array'));
        $this->assertSame([], CollectionRule::clean([null, 7, 'x']));
        $this->assertSame([], CollectionRule::clean([['operator' => 'equals', 'value' => '1']]));
        $this->assertSame([], CollectionRule::clean([['field' => 'price', 'value' => '1']]));
        $this->assertSame(
            [],
            CollectionRule::clean([['field' => 'price', 'operator' => 'equals', 'value' => '']]),
            'an empty value is not a rule: `price equals nothing` matches whatever the engine '
            . 'happens to coerce, which differs between MySQL and SQLite.'
        );
    }

    /**
     * An id-shaped field takes an INTEGER, judged with `FILTER_VALIDATE_INT`.
     *
     * `is_numeric` is not enough — CLAUDE.md records it: it accepts `'5.9'` and rejects `'5abc'`,
     * while MySQL coerces `'5abc'` to row 5 in a `WHERE id = ?`. So `5abc` must be refused HERE,
     * where the rule is stored, rather than reaching a comparison that will quietly agree with it.
     */
    public function test_an_id_field_takes_an_integer_and_judges_it_strictly(): void
    {
        $this->assertCount(1, CollectionRule::clean(
            [['field' => 'brand_id', 'operator' => 'equals', 'value' => '12']]
        ));

        foreach (['5abc', '5.9', '', ' ', 'abc', '-0.0', '1e3'] as $bad) {
            $this->assertSame(
                [],
                CollectionRule::clean([['field' => 'brand_id', 'operator' => 'equals', 'value' => $bad]]),
                "`{$bad}` is not an id. MySQL would coerce some of these to a real row."
            );
        }
    }

    public function test_a_numeric_field_takes_a_decimal_but_still_refuses_rubbish(): void
    {
        $this->assertCount(1, CollectionRule::clean(
            [['field' => 'price', 'operator' => 'greater_than', 'value' => '19.99']]
        ));

        foreach (['19.99.5', 'abc', '', '10abc'] as $bad) {
            $this->assertSame(
                [],
                CollectionRule::clean([['field' => 'price', 'operator' => 'greater_than', 'value' => $bad]]),
                "`{$bad}` is not a number"
            );
        }
    }

    /** A text value keeps its own characters but loses control characters and surrounding space. */
    public function test_a_text_value_is_trimmed_and_stripped_of_control_characters(): void
    {
        $clean = CollectionRule::clean(
            [['field' => 'name', 'operator' => 'contains', 'value' => "  sum\x00mer  "]]
        );

        $this->assertSame('summer', $clean[0]['value']);
    }

    /**
     * A LIKE wildcard in a merchant's own search term is kept as a LITERAL.
     *
     * `contains` means "contains these characters". A merchant typing `50%` must get products whose
     * name contains `50%`, not every product — and the escaping has to happen where the pattern is
     * BUILT rather than where it is stored, because the stored value is also what the merchant
     * reads back in their own form. So the value is stored verbatim and
     * `CollectionRule::likePattern()` is the one place that escapes.
     */
    public function test_a_like_wildcard_is_stored_verbatim_and_escaped_only_in_the_pattern(): void
    {
        $clean = CollectionRule::clean([['field' => 'name', 'operator' => 'contains', 'value' => '50%']]);

        $this->assertSame('50%', $clean[0]['value'], 'the merchant must read back what they typed');

        $this->assertSame('%50!%%', CollectionRule::likePattern('contains', '50%'));
        $this->assertSame('%a!_b%', CollectionRule::likePattern('contains', 'a_b'));
        $this->assertSame('summer%', CollectionRule::likePattern('starts_with', 'summer'));
        $this->assertSame('%summer', CollectionRule::likePattern('ends_with', 'summer'));
    }

    /**
     * THE ESCAPE CHARACTER IS `!` AND NOT `\`, pinned because the first draft used the backslash
     * and it failed in BOTH directions — the two measurements are in
     * {@see CollectionRule::LIKE_ESCAPE}'s docblock. SQLite has no default escape at all, and the
     * two engines need DIFFERENT LITERAL TEXT for a backslash inside the `ESCAPE` clause, so one
     * clause cannot be correct on both. `!` is ordinary in a string literal on MySQL, MariaDB,
     * SQLite and PostgreSQL.
     */
    public function test_the_escape_character_is_not_the_backslash(): void
    {
        $this->assertSame('!', CollectionRule::LIKE_ESCAPE);

        $this->assertSame(
            '%a\b%',
            CollectionRule::likePattern('contains', 'a\\b'),
            'a backslash in a merchant\'s search term is now an ORDINARY character and must pass '
            . 'through untouched; doubling it would make the term no longer what they typed'
        );
    }

    /** The escape character escapes ITSELF, or a merchant searching for `!` matches too much. */
    public function test_the_escape_character_escapes_itself(): void
    {
        $this->assertSame('%a!!b%', CollectionRule::likePattern('contains', 'a!b'));

        /*
         * `!%` is TWO literal characters, so the pattern is `!!` (a literal `!`) followed by `!%`
         * (a literal `%`), wrapped in the two real wildcards: `%` `!!` `!%` `%`.
         *
         * The first draft of this case expected `%!!%%` and was WRONG — my arithmetic, not the
         * code's. It is kept, corrected, because it is the case that proves the ORDER: escaping
         * `%` first would give `!` + `!%` = `!!%`, in which the leading `!` escapes the `!` of the
         * pair instead of standing for itself, and the engine would then see a bare `%` wildcard.
         */
        $this->assertSame('%!!!%%', CollectionRule::likePattern('contains', '!%'));
    }

    public function test_the_two_match_modes_are_all_and_any(): void
    {
        $this->assertSame('all', CollectionRule::normaliseMatch('ALL'));
        $this->assertSame('any', CollectionRule::normaliseMatch(' any '));

        $this->assertSame(
            'all',
            CollectionRule::normaliseMatch('neither'),
            'an unknown match mode falls back to the STRICTER of the two: `any` on an unreadable '
            . 'value would widen what a collection selects, and widening is the direction that '
            . 'shows a shopper something the merchant did not choose.'
        );
    }

    /** The id-shaped fields are named, because the resolver has to validate each against the store. */
    public function test_the_fields_that_name_another_row_are_identified_as_such(): void
    {
        $this->assertSame(
            ['brand_id', 'category_id', 'label_id', 'tag_id'],
            CollectionRule::fieldsNamingAnotherRow(),
            'every one of these names a row that belongs to a store, so the writer must check it '
            . "belongs to THIS store. A field added here without that check is how a merchant's "
            . "rule comes to mention another tenant's category."
        );

        foreach (CollectionRule::fieldsNamingAnotherRow() as $field) {
            $this->assertArrayHasKey($field, CollectionRule::fields(), $field);
        }
    }

    /**
     * THE TWO HALVES OF THE REFERENCE MAP AGREE, IN BOTH DIRECTIONS.
     *
     * `fieldsNamingAnotherRow()` says WHICH fields hold somebody's row id; `tableFor()` says WHERE
     * that row lives. A field in the first list with no table silently skips the ownership check
     * in `ProductCollectionResolver::rulesNamingOwnRows()` — the rule is then kept whoever owns the
     * row — and a table for a field NOT in the list is a check nobody asked for, pointing at a
     * table that may not be the one the column references.
     *
     * AND THE TABLE NAMES ARE ASSERTED LITERALLY, because a convention derives three of the four
     * WRONG: `brand_id` is not `brands` but `product_brands`, `label_id` is `product_labels`, and
     * `category_id` pluralises to `categories` rather than `categorys`. A wrong table name here is
     * either a query against something that does not exist, or — worse — against something that
     * does and holds different rows.
     */
    public function test_every_field_naming_another_row_has_a_table_and_no_other_field_does(): void
    {
        $this->assertSame(
            [
                'brand_id' => 'product_brands',
                'category_id' => 'categories',
                'label_id' => 'product_labels',
                'tag_id' => 'tags',
            ],
            CollectionRule::tables(),
            'the table each reference field names, spelled out rather than derived'
        );

        $this->assertSame(
            CollectionRule::fieldsNamingAnotherRow(),
            array_keys(CollectionRule::tables()),
            'the two lists must hold the same fields: one without a table skips its ownership '
            . 'check, and one with a spurious table gets a check against the wrong rows'
        );

        foreach (array_keys(CollectionRule::fields()) as $field) {
            if (in_array($field, CollectionRule::fieldsNamingAnotherRow(), true)) {
                $this->assertNotNull(CollectionRule::tableFor($field), $field . ' needs a table');
            } else {
                $this->assertNull(
                    CollectionRule::tableFor($field),
                    $field . ' names no row, so it must have no table'
                );
            }
        }
    }

    public function test_the_sort_vocabulary_is_closed(): void
    {
        $this->assertContains('manual', CollectionSort::all());
        $this->assertContains('newest', CollectionSort::all());

        $this->assertSame('manual', CollectionSort::normalise('MANUAL'));
        $this->assertSame(
            CollectionSort::NEWEST,
            CollectionSort::normalise('order by (select 1)'),
            'an unreadable sort must fall back to a declared one rather than reaching a builder: '
            . 'a sort column is the one part of a query that is spelled rather than bound.'
        );
    }
}
