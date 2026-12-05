<?php

namespace Tests\Unit\Catalogue;

use App\Support\Catalogue\CustomisationFieldType;
use PHPUnit\Framework\TestCase;

/**
 * `PRD-003` — THE FIELD-TYPE VOCABULARY THAT FINALLY OFFERS A COLOUR.
 * =================================================================================================
 *
 * The decision, verbatim from `docs/development/master-plan/DECISION-ID-REGISTER.md`:
 *
 *     PRD-003  متغيرات وخيارات وتخصيصات نصية وملفات وألوان.
 *              Variants, options, and text/file/colour customisations
 *
 * `tests/Unit/Commerce/PrdCustomisationAndCollectionsTest` measured the gap: **neither** of the two
 * field-type vocabularies in the tree offers a colour input. Both of those vocabularies live under
 * `packages/workdo/`, which this project does not edit — `AdditionalFieldInCheckout`'s
 * `AdditionalField::$type` (text/password/email/number/select/textarea) and
 * `AdditionalCustomFields`'s three hand-copied `$types` arrays
 * (text/textarea/date/radio/select/checkbox/time). So the colour type could not be added where the
 * gap was found; it is added here, in a first-party vocabulary the host app owns, and the two
 * vendored lists stay exactly as they are.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE STORED TOKEN IS `colour` AND `color` IS ONLY AN INPUT ALIAS
 * -------------------------------------------------------------------------------------------------
 *
 * Two spellings are unavoidable here and pretending otherwise would produce rows in both. HTML's
 * input is `<input type="color">` — that is the spec and cannot be renamed — while this
 * repository's own English is British everywhere the product speaks: `App\Support\Branding\StoreColour`,
 * `RichText::cssColor()`'s callers, and the plan's own gloss *"text/file/colour customisations"*.
 *
 * So: ONE canonical stored token, `colour`, and `normalise()` accepts `color` (and any casing, and
 * surrounding space) as the same thing. A form, an importer or a future API client that posts the
 * HTML spelling therefore stores the canonical one rather than a second value that every later
 * `where('type', 'colour')` would miss. The direction matters — `normalise()` maps TOWARDS the
 * canonical token and never away from it, so nothing in the database is ever spelled `color`.
 *
 * -------------------------------------------------------------------------------------------------
 * THE COLOUR VALIDATOR IS `RichText::cssColor()` AND NOT A SECOND COPY
 * -------------------------------------------------------------------------------------------------
 *
 * A colour a shopper picked is printed back — in the merchant's order screen and in the cart — so
 * it is a style sink, and this repository already has exactly one answer for "is this string safe
 * to put where a colour goes": `App\Support\Html\RichText::cssColor()`, which returns the lowercased
 * value or `null`. CLAUDE.md's standing rule is that a second copy of a rule is the same hazard as a
 * second copy of a figure, and `StoreColour` was written for that reason. So this vocabulary
 * DELEGATES. The tests below drive the delegation with a hostile value rather than trusting it.
 */
class CustomisationFieldTypeTest extends TestCase
{
    public function test_colour_is_in_the_vocabulary(): void
    {
        $this->assertContains(
            CustomisationFieldType::COLOUR,
            CustomisationFieldType::all(),
            'PRD-003 names colour customisations. This vocabulary exists because neither vendored '
            . 'list offers one and neither may be edited.'
        );

        $this->assertSame('colour', CustomisationFieldType::COLOUR);
    }

    /** The text and file halves of `PRD-003` need types too, or the per-product tables model nothing. */
    public function test_text_textarea_and_file_are_in_the_vocabulary(): void
    {
        foreach ([
            CustomisationFieldType::TEXT,
            CustomisationFieldType::TEXTAREA,
            CustomisationFieldType::FILE,
            CustomisationFieldType::SELECT,
        ] as $type) {
            $this->assertContains($type, CustomisationFieldType::all(), $type);
        }
    }

    public function test_the_american_spelling_normalises_to_the_canonical_token(): void
    {
        foreach (['color', 'COLOR', ' Color ', 'Colour', 'COLOUR'] as $spelling) {
            $this->assertSame(
                CustomisationFieldType::COLOUR,
                CustomisationFieldType::normalise($spelling),
                "`{$spelling}` must store as the one canonical token, or a later "
                . "where('type', 'colour') misses the row."
            );
        }
    }

    /**
     * THE DIRECTION OF THE ALIAS, asserted on its own because getting it backwards is silent: a
     * `normalise()` that answered `color` would pass every test above and write the spelling no
     * reader looks for.
     */
    public function test_nothing_normalises_to_the_american_spelling(): void
    {
        foreach (CustomisationFieldType::all() as $type) {
            $this->assertNotSame('color', $type, 'the canonical vocabulary must not contain `color`');
            $this->assertSame($type, CustomisationFieldType::normalise($type), "`{$type}` is not stable");
        }
    }

    public function test_an_unknown_type_normalises_to_null_rather_than_to_a_default(): void
    {
        foreach (['', '   ', 'password', 'date', 'radio', 'checkbox', 'time', 'number', 'colourise'] as $unknown) {
            $this->assertNull(
                CustomisationFieldType::normalise($unknown),
                "`{$unknown}` is not in this vocabulary and must not be silently coerced into one: "
                . 'a default would store a field of a type the merchant did not choose.'
            );

            $this->assertFalse(CustomisationFieldType::isKnown($unknown));
        }
    }

    /**
     * The colour validator is `RichText::cssColor()`, driven here with values that separate a real
     * delegation from a hand-rolled `#RRGGBB` regex.
     */
    public function test_a_colour_value_is_judged_by_the_shared_css_colour_rule(): void
    {
        foreach (['#fff', '#A1B2C3', 'rebeccapurple', 'rgb(1, 2, 3)', 'rgba(1,2,3,0.5)'] as $good) {
            $this->assertNotNull(
                CustomisationFieldType::cleanValue(CustomisationFieldType::COLOUR, $good),
                "`{$good}` is accepted by RichText::cssColor() and must be accepted here."
            );
        }

        foreach ([
            'red; background: url(javascript:alert(1))',
            '#fff"onload=alert(1)',
            'expression(alert(1))',
            '',
            '#123456789',      // nine digits: past `#RRGGBBAA`
        ] as $hostile) {
            $this->assertNull(
                CustomisationFieldType::cleanValue(CustomisationFieldType::COLOUR, $hostile),
                "`{$hostile}` must be refused — a stored colour is printed into a style sink."
            );
        }
    }

    /**
     * WHAT THE SHARED RULE ACCEPTS THAT A HAND-ROLLED `#RRGGBB` CHECK WOULD NOT, pinned because the
     * first draft of the case above asserted the opposite and was WRONG — my assumption, not a
     * measurement.
     *
     * `RichText::COLOR` is `#[0-9a-f]{3,8}`, so `#12345` passes: five hex digits is not a CSS
     * colour any browser renders, but it is inert in a style sink and refusing it here would mean a
     * SECOND, stricter colour rule beside the one this repository already has — which is the
     * duplicated-rule hazard the header says this class exists to avoid. The delegation is the
     * decision; this case records its edge rather than quietly tightening it.
     */
    public function test_the_shared_rule_is_the_rule_even_where_it_is_loose(): void
    {
        $this->assertSame(
            '#12345',
            CustomisationFieldType::cleanValue(CustomisationFieldType::COLOUR, '#12345'),
            'if this now returns null, RichText::cssColor() has been tightened. That is fine — but '
            . 'it is a change to the SHARED colour rule and every other caller of it moved too, so '
            . 'read them rather than re-pointing this case.'
        );
    }

    /** `cleanValue()` lower-cases through the shared rule, so two spellings of one colour are one row. */
    public function test_a_colour_is_stored_in_one_casing(): void
    {
        $this->assertSame(
            CustomisationFieldType::cleanValue(CustomisationFieldType::COLOUR, '#AABBCC'),
            CustomisationFieldType::cleanValue(CustomisationFieldType::COLOUR, '#aabbcc')
        );
    }

    /**
     * Which types need the merchant to supply a choice list. A `select` with no options is an empty
     * dropdown and a `colour` with no swatches is a free-text colour box, so both are refused at the
     * door rather than rendered as nothing.
     */
    public function test_the_types_that_need_an_option_list_say_so(): void
    {
        $this->assertTrue(CustomisationFieldType::needsOptions(CustomisationFieldType::SELECT));
        $this->assertTrue(CustomisationFieldType::needsOptions(CustomisationFieldType::COLOUR));

        $this->assertFalse(CustomisationFieldType::needsOptions(CustomisationFieldType::TEXT));
        $this->assertFalse(CustomisationFieldType::needsOptions(CustomisationFieldType::TEXTAREA));
        $this->assertFalse(CustomisationFieldType::needsOptions(CustomisationFieldType::FILE));
    }

    public function test_only_the_file_type_stores_an_upload(): void
    {
        $this->assertTrue(CustomisationFieldType::storesAFile(CustomisationFieldType::FILE));

        foreach ([
            CustomisationFieldType::TEXT,
            CustomisationFieldType::TEXTAREA,
            CustomisationFieldType::COLOUR,
            CustomisationFieldType::SELECT,
        ] as $type) {
            $this->assertFalse(CustomisationFieldType::storesAFile($type), $type);
        }
    }

    /**
     * Every type has a label KEY, and the keys are what the merchant screen translates. Asserted
     * because a type added without one renders as an empty `<option>` — the F237 shape this
     * repository keeps re-finding.
     */
    public function test_every_type_has_a_label(): void
    {
        $labels = CustomisationFieldType::labels();

        $this->assertSame(
            CustomisationFieldType::all(),
            array_keys($labels),
            'every type needs a label and no label may name a type that does not exist'
        );

        foreach ($labels as $type => $label) {
            $this->assertNotSame('', trim($label), "the `{$type}` label is empty");
        }
    }

    /**
     * A text answer is cleaned too, and the cleaning is `trim` plus the control characters out —
     * NOT markup stripping, because the value is printed through Blade's `{{ }}` and a merchant who
     * engraves `A & B` must get `A & B` back rather than `A &amp; B` or `A  B`.
     */
    public function test_a_text_answer_keeps_its_own_characters(): void
    {
        $this->assertSame(
            'A & B <3',
            CustomisationFieldType::cleanValue(CustomisationFieldType::TEXT, '  A & B <3  ')
        );

        $this->assertNull(
            CustomisationFieldType::cleanValue(CustomisationFieldType::TEXT, "   \t  "),
            'an answer that is only whitespace is no answer'
        );
    }

    /** A NUL or a right-to-left override in a stored string is refused by Flysystem and by nothing else. */
    public function test_a_text_answer_drops_control_characters(): void
    {
        $this->assertSame(
            'AB',
            CustomisationFieldType::cleanValue(CustomisationFieldType::TEXT, "A\x00B"),
            'a NUL in a stored value is refused downstream by Flysystem and by nothing in between'
        );
    }
}
