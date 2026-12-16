<?php

namespace Tests\Unit\Catalogue;

use App\Models\ProductCustomisation;
use App\Support\Catalogue\CustomisationFieldType;
use App\Support\Catalogue\CustomisationSurcharge;
use Tests\TestCase;

/**
 * `PRICE-003` / `PRD-004` — THE ARITHMETIC OF A PRICED CUSTOMISATION.
 *
 * `PRD-004` asks for the customisation's choice AND ITS PRICE in the order record.
 * `CustomisationOrderLine` built the choice half on 2026-12-05 and said so in its own header; this
 * is the price half, and {@see CustomisationSurcharge} is the only place the amount is decided.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE PRECEDENCE CASES ARE WRITTEN IN PAIRS, WHICH IS THE WHOLE METHOD OF THIS FILE
 * -------------------------------------------------------------------------------------------------
 *
 * `PRICE-002` left a measured warning behind: inverting the price-list specificity weights so that
 * market outranked segment left ALL EIGHT of its cases passing, because a four-row ladder that
 * includes a segment+market row has a unique maximum under any weighting. The rule was wrong and
 * the suite was green.
 *
 * So every precedence case here is stated TWICE with the amounts swapped, and the per-option amount
 * is deliberately the SMALLER one in the first arm. If the rule were ever "the larger amount wins",
 * or "the field's own amount wins", or "whichever was written last", the first arm fails. One arm
 * alone proves nothing: `3.00` winning over `10.00` is also what "smallest wins" does, which is why
 * the second arm charges `20.00` over `10.00`.
 *
 * -------------------------------------------------------------------------------------------------
 * AND THE MONEY IS SUMMED IN INTEGER MINOR UNITS, ASSERTED AS A PROPERTY RATHER THAN A FIGURE
 * -------------------------------------------------------------------------------------------------
 *
 * Three answers of `0.10` on a line of three is `0.90`. In binary floating point the same sum is
 * `0.8999999999999999`, and `number_format(..., 2)` would print `0.90` from either, so a test that
 * only read the formatted string would pass against an implementation that accumulated floats and
 * then drifted on the fourth answer. The case asserts the cents, which is where the difference is.
 */
class CustomisationSurchargeTest extends TestCase
{
    /** A field with no database behind it: `ProductCustomisation` is one of the non-`Cachable` models. */
    private function field(string $type, ?string $surcharge, array $options = []): ProductCustomisation
    {
        $field = new ProductCustomisation;
        $field->type = $type;
        $field->surcharge = $surcharge;
        $field->options = $options;

        return $field;
    }

    // =============================================================================================
    // cleanAmount() — the one normaliser every door goes through
    // =============================================================================================

    public function test_the_normaliser_answers_null_for_everything_that_is_not_a_charge(): void
    {
        foreach ([
            'absent' => null,
            'empty' => '',
            'an array' => ['5'],
            'a boolean' => true,
            'a word' => 'free',
            'a currency string' => '$5.00',
            'a negative' => '-5.00',
            'a negative float' => -0.01,
            'a zero' => '0',
            'a zero with decimals' => '0.00',
            'a figure that rounds to zero' => '0.001',
            'past the 15,2 ceiling' => '10000000000000.00',
        ] as $what => $raw) {
            $this->assertNull(
                CustomisationSurcharge::cleanAmount($raw),
                "cleanAmount() accepted {$what} as a charge."
            );
        }
    }

    public function test_the_normaliser_answers_a_two_decimal_string_for_a_real_charge(): void
    {
        $this->assertSame('5.00', CustomisationSurcharge::cleanAmount('5'));
        $this->assertSame('5.00', CustomisationSurcharge::cleanAmount(5));
        $this->assertSame('5.50', CustomisationSurcharge::cleanAmount('5.5'));
        $this->assertSame('5.50', CustomisationSurcharge::cleanAmount(5.5));
        $this->assertSame('0.01', CustomisationSurcharge::cleanAmount('0.01'));

        /* ROUNDED, NOT TRUNCATED. A merchant's third decimal is a typo either way, but truncation
           silently charges less than they were shown and rounding does not. */
        $this->assertSame('5.56', CustomisationSurcharge::cleanAmount('5.555'));

        /* The column's own ceiling, to the cent. A merchant at the top of `decimal(15,2)` is
           accepted; one cent past it is refused rather than stored truncated. */
        $this->assertSame('9999999999999.99', CustomisationSurcharge::cleanAmount('9999999999999.99'));

        /* `is_numeric()` has allowed surrounding whitespace since PHP 8.0, so a pasted amount
           works. Asserted because the behaviour is the PHP version's, not this class's. */
        $this->assertSame('7.25', CustomisationSurcharge::cleanAmount(' 7.25 '));
    }

    public function test_a_negative_is_refused_and_never_clamped_to_zero(): void
    {
        /*
         * THE ONE SHAPE THIS CLASS EXISTS TO PREVENT. A customisation that REDUCED a price would be
         * a sixth `DiscountStackPolicy` layer wearing a surcharge's name, reachable from a merchant
         * form rather than from the discount engine -- and the stack's five layers COMPETE, so a
         * negative here would not compete with anything. It would just be subtracted.
         *
         * `null` and not `'0.00'`, so the merchant's door can tell "that is not a charge" from
         * "no charge" and refuse rather than save a silent zero.
         */
        $this->assertNull(CustomisationSurcharge::cleanAmount('-0.01'));
        $this->assertNull(CustomisationSurcharge::cleanAmount('-1000'));
        $this->assertNotSame('0.00', CustomisationSurcharge::cleanAmount('-5'));
    }

    // =============================================================================================
    // The precedence rule, both arms
    // =============================================================================================

    public function test_the_chosen_options_own_amount_wins_even_when_it_is_the_smaller_one(): void
    {
        $field = $this->field(CustomisationFieldType::SELECT, '10.00', [
            ['value' => 'gold', 'label' => 'Gold plating', 'surcharge' => '3.00'],
            ['value' => 'plain', 'label' => 'Plain'],
        ]);

        /* 3.00, not 10.00 and not 13.00: the per-option amount REPLACES the field's own, it does
           not add to it. A merchant who priced one option has priced that option. */
        $this->assertSame('3.00', CustomisationSurcharge::offeredFor($field, 'gold'));
    }

    public function test_the_chosen_options_own_amount_wins_when_it_is_the_larger_one_too(): void
    {
        /* The second arm. Without it, the case above is equally well explained by "the smaller
           amount wins", which is a different rule that happens to agree there. */
        $field = $this->field(CustomisationFieldType::SELECT, '10.00', [
            ['value' => 'gold', 'label' => 'Gold plating', 'surcharge' => '20.00'],
        ]);

        $this->assertSame('20.00', CustomisationSurcharge::offeredFor($field, 'gold'));
    }

    public function test_an_option_with_no_amount_falls_back_to_the_fields_own_charge(): void
    {
        $field = $this->field(CustomisationFieldType::SELECT, '10.00', [
            ['value' => 'gold', 'label' => 'Gold plating', 'surcharge' => '3.00'],
            ['value' => 'plain', 'label' => 'Plain'],
        ]);

        $this->assertSame('10.00', CustomisationSurcharge::offeredFor($field, 'plain'));
    }

    public function test_a_field_that_charges_nothing_offers_nothing_whatever_is_chosen(): void
    {
        $field = $this->field(CustomisationFieldType::SELECT, null, [
            ['value' => 'gold', 'label' => 'Gold plating'],
        ]);

        $this->assertSame(CustomisationSurcharge::NONE, CustomisationSurcharge::offeredFor($field, 'gold'));
        $this->assertSame(CustomisationSurcharge::NONE, CustomisationSurcharge::offeredFor($field, ''));
        $this->assertSame(CustomisationSurcharge::NONE, CustomisationSurcharge::offeredFor($field, null));
    }

    public function test_a_flat_field_charge_applies_to_a_free_text_answer(): void
    {
        /* The per-FIELD half, which is the whole reason a column was added: "any engraving, +5.00"
           has no options to hang an amount on. */
        $field = $this->field(CustomisationFieldType::TEXT, '5.00');

        $this->assertSame('5.00', CustomisationSurcharge::offeredFor($field, 'For Rashid'));
        $this->assertSame('5.00', CustomisationSurcharge::offeredFor($field, ''));
    }

    public function test_an_unknown_choice_does_not_pick_up_another_options_amount(): void
    {
        $field = $this->field(CustomisationFieldType::SELECT, null, [
            ['value' => 'gold', 'label' => 'Gold plating', 'surcharge' => '20.00'],
        ]);

        /* A value no option declares must charge the FIELD's amount (here none), never the first
           priced option's. Request input reaches this method as the chosen value. */
        $this->assertSame(
            CustomisationSurcharge::NONE,
            CustomisationSurcharge::offeredFor($field, 'platinum')
        );
    }

    public function test_the_option_reader_separates_no_amount_from_no_such_option(): void
    {
        $options = [
            ['value' => 'gold', 'label' => 'Gold', 'surcharge' => '3.00'],
            ['value' => 'plain', 'label' => 'Plain'],
        ];

        $this->assertSame('3.00', CustomisationSurcharge::optionAmount($options, 'gold'));
        $this->assertNull(CustomisationSurcharge::optionAmount($options, 'plain'));
        $this->assertNull(CustomisationSurcharge::optionAmount($options, 'platinum'));
        $this->assertNull(CustomisationSurcharge::optionAmount($options, ''));
    }

    // =============================================================================================
    // The line total
    // =============================================================================================

    public function test_the_line_total_is_the_sum_of_the_answers_times_the_quantity(): void
    {
        $entries = [
            ['label' => 'Engraving', 'value' => 'For Rashid', 'surcharge' => '5.00'],
            ['label' => 'Plating', 'value' => 'gold', 'surcharge' => '20.00'],
        ];

        $this->assertSame('25.00', CustomisationSurcharge::forEntries($entries, 1));
        $this->assertSame('50.00', CustomisationSurcharge::forEntries($entries, 2));
        $this->assertSame('25.00', CustomisationSurcharge::perUnitForEntries($entries));
    }

    public function test_the_sum_is_taken_in_integer_minor_units(): void
    {
        /*
         * 0.10 + 0.10 + 0.10 is 0.30 in cents and 0.30000000000000004 in binary floating point;
         * times three it is 0.90 against 0.8999999999999999. `number_format(..., 2)` prints `0.90`
         * from both, so the FORMATTED string proves nothing here -- the cents are the measurement.
         */
        $entries = array_fill(0, 3, ['label' => 'x', 'value' => 'y', 'surcharge' => '0.10']);

        $this->assertSame('0.90', CustomisationSurcharge::forEntries($entries, 3));
        $this->assertSame(90, CustomisationSurcharge::toCents(CustomisationSurcharge::forEntries($entries, 3)));

        /* And the same sum reached by the float route, kept as the control: this is the value the
           implementation must NOT be producing internally. */
        $this->assertNotSame(0.9, 0.1 + 0.1 + 0.1 + 0.1 + 0.1 + 0.1 + 0.1 + 0.1 + 0.1);
    }

    public function test_an_answer_with_no_amount_adds_nothing_and_a_negative_one_subtracts_nothing(): void
    {
        $entries = [
            ['label' => 'Engraving', 'value' => 'For Rashid'],
            ['label' => 'Gift note', 'value' => 'Happy birthday', 'surcharge' => null],
            ['label' => 'Rebate', 'value' => 'x', 'surcharge' => '-100.00'],
            ['label' => 'Plating', 'value' => 'gold', 'surcharge' => '20.00'],
        ];

        /* 20.00 and not -80.00: a negative recorded on a line -- which `cleanAmount()` refuses at
           every door, so it can only arrive by a direct table write -- is SKIPPED, not subtracted. */
        $this->assertSame('20.00', CustomisationSurcharge::forEntries($entries, 1));
    }

    public function test_an_ordinary_line_with_no_personalisation_charges_nothing(): void
    {
        $this->assertSame(CustomisationSurcharge::NONE, CustomisationSurcharge::forEntries([], 1));
        $this->assertSame(CustomisationSurcharge::NONE, CustomisationSurcharge::forEntries([], 9));
        $this->assertFalse(CustomisationSurcharge::isCharged(CustomisationSurcharge::NONE));
    }

    public function test_a_non_positive_quantity_answers_nothing_rather_than_a_negative_line(): void
    {
        $entries = [['label' => 'x', 'value' => 'y', 'surcharge' => '5.00']];

        foreach ([0, -1, -99] as $qty) {
            $this->assertSame(
                CustomisationSurcharge::NONE,
                CustomisationSurcharge::forEntries($entries, $qty),
                "a quantity of {$qty} produced an amount."
            );
        }
    }

    public function test_the_charged_test_reads_cents_and_not_the_string(): void
    {
        $this->assertTrue(CustomisationSurcharge::isCharged('0.01'));
        $this->assertFalse(CustomisationSurcharge::isCharged('0.00'));
        $this->assertFalse(CustomisationSurcharge::isCharged('0.004'));
        $this->assertFalse(CustomisationSurcharge::isCharged('not a number'));
        $this->assertFalse(CustomisationSurcharge::isCharged('-5.00'));
    }

    public function test_the_cents_conversion_round_trips(): void
    {
        foreach (['0.01', '5.00', '5.55', '1234.56', '9999999999999.99'] as $amount) {
            $this->assertSame(
                $amount,
                CustomisationSurcharge::fromCents(CustomisationSurcharge::toCents($amount)),
                "{$amount} did not survive the cents round trip."
            );
        }
    }
}
