<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * ANA-006(c) — THE COST FIELD WAS HIDDEN FROM EXACTLY THE MERCHANTS WHOSE COST IT RECORDS.
 * =============================================================================================
 *
 * The write path is covered by `Tests\Feature\Commerce\ProductCostPriceUpdateTest`, which drives
 * the real routes. THIS file covers the half PHPUnit cannot drive: variant mode is a jQuery
 * `.hide()` on a class, so no request-level assertion can see whether a merchant editing a variant
 * product can reach the field at all.
 *
 * WHAT WAS MEASURED. `cost_price` sat in a `.product-weight` column in both product templates, and
 * the variant toggle runs `$('.product-weight').hide()` in three places in `edit.blade.php` and
 * one in `create.blade.php`. Hiding that class is RIGHT for price and sale price — a variant
 * product's money lives per variant, and the parent row's `price` is 0 by construction — and was
 * WRONG for cost, which lives once on the parent row and is what the variant leg of
 * `App\Support\Metrics\StoreInventoryValuation` reads as the unit cost of every variant. So the
 * one money field a variant product really does carry on its parent row was the one the form hid.
 *
 * THE COMMENTS ARE STRIPPED BEFORE ANYTHING IS COUNTED, and that is not boilerplate here: the
 * Blade comment this change added to both templates CONTAINS the literal `product-weight`, while
 * explaining that the column is no longer one. A census that reads its own prose about the thing
 * it measures is a defect this repository has hit eight times; `assertStringNotContainsString`
 * over the raw file would have failed against correct markup, and the obvious "fix" — narrowing
 * the search — would have been tuning the instrument to the subject.
 *
 * BOTH DIRECTIONS OF THE TOGGLE ARE ASSERTED. The `required` attribute and the asterisk must come
 * OFF in variant mode, because the server rule on that branch is `nullable` and an asterisk would
 * promise a refusal the server does not make; and they must go back ON when the switch is turned
 * off, because the simple branch's rule really is `required`. A test that only checked the first
 * half would pass against a template that strips the marker and never restores it.
 */
class VariantCostFieldStaysVisibleTest extends TestCase
{
    use StripsSourceComments;

    public static function productViews(): array
    {
        return [
            'create' => ['resources/views/product/create.blade.php'],
            'edit' => ['resources/views/product/edit.blade.php'],
        ];
    }

    /** The class attribute of the column the cost control actually sits in. */
    private function costColumnClasses(string $view): string
    {
        $source = $this->sourceWithoutComments($view);

        $matched = preg_match(
            '/<div class="([^"]*)">\s*\{!! Form::label\(\'cost_price\'/',
            $source,
            $m
        );

        $this->assertSame(1, $matched,
            $view . ': the cost control is no longer a Form::label/Form::number pair in its own '
            . 'column, so this file is measuring a template that no longer exists. Re-read the '
            . 'markup rather than relaxing the pattern.');

        return $m[1];
    }

    #[DataProvider('productViews')]
    public function test_the_cost_column_is_not_hidden_with_the_weight_column(string $view): void
    {
        $classes = $this->costColumnClasses($view);

        $this->assertStringContainsString('product-cost', $classes,
            $view . ': the cost column must carry its own class so the variant toggle can leave it '
            . 'alone.');
        $this->assertStringNotContainsString('product-weight', $classes,
            $view . ': the cost field is back in the column variant mode hides. A variant '
            . 'product\'s cost lives on the parent row -- StoreInventoryValuation reads it as the '
            . 'unit cost of every variant -- so hiding it hides the only money field that row '
            . 'really carries.');
    }

    /**
     * THE PREMISE: the weight column IS still hidden in variant mode. Without this, the case above
     * passes just as well against a template that stopped hiding anything at all, which would be a
     * different defect (price and sale price exposed on a product whose money is per variant).
     *
     */
    #[DataProvider('productViews')]
    public function test_premise_variant_mode_still_hides_the_weight_column(string $view): void
    {
        $source = $this->sourceWithoutComments($view);

        $this->assertStringContainsString("\$('.product-weight').hide();", $source,
            $view . ': variant mode no longer hides the weight column at all. The price and '
            . 'sale-price controls belong to the simple branch and must stay hidden.');
    }

    #[DataProvider('productViews')]
    public function test_variant_mode_drops_the_required_marker_and_the_required_attribute(string $view): void
    {
        $source = $this->sourceWithoutComments($view);

        $this->assertStringContainsString("\$('.cost-price-required').hide();", $source,
            $view . ': variant mode leaves the required asterisk on a field whose server rule is '
            . '`nullable` on that branch.');
        $this->assertStringContainsString("\$('#cost_price').removeAttr('required');", $source,
            $view . ': variant mode leaves the `required` attribute on the cost control. The '
            . 'variant rule set validates it `nullable`, so the markup would be promising a '
            . 'refusal the server does not make.');

        $this->assertMatchesRegularExpression(
            '/<span class="[^"]*cost-price-required[^"]*">\*<\/span>/',
            $source,
            $view . ': the asterisk the toggle hides is not in the markup under that class, so the '
            . 'selector above matches nothing and both halves pass for the wrong reason.'
        );
    }

    #[DataProvider('productViews')]
    public function test_turning_the_switch_off_puts_both_back(string $view): void
    {
        $source = $this->sourceWithoutComments($view);

        $this->assertStringContainsString("\$('.cost-price-required').show();", $source,
            $view . ': nothing restores the required asterisk when the merchant turns variant mode '
            . 'off, so a simple product would be left with a required field and no marker.');
        $this->assertStringContainsString("\$('#cost_price').attr('required', 'required');", $source,
            $view . ': nothing restores the `required` attribute when variant mode is turned off.');
    }

    /**
     * EDIT ONLY, AND IT IS THE CASE THAT MATTERS MOST. An existing variant product opens with the
     * switch ALREADY on, so the `change` handler never fires and the on-load block is the only
     * thing that runs. A fix applied to the change handler alone would leave every merchant who
     * opens an existing variant product looking at a required-marked field.
     */
    public function test_the_edit_screen_handles_a_product_that_is_already_a_variant_product(): void
    {
        $source = $this->sourceWithoutComments('resources/views/product/edit.blade.php');

        $onLoad = strstr($source, "if (\$('#enable_product_variant').prop('checked') == true) {");

        $this->assertIsString($onLoad,
            'edit.blade.php: the on-load variant block is gone, so an existing variant product '
            . 'now opens with price and stock visible. That is a different defect, not this one.');

        $block = substr($onLoad, 0, 600);

        $this->assertStringContainsString("\$('.cost-price-required').hide();", $block,
            'edit.blade.php: the on-load block hides the weight column but leaves the cost field\'s '
            . 'required marker, so an existing variant product opens with an asterisk on a field '
            . 'the server validates `nullable`.');
        $this->assertStringContainsString("\$('#cost_price').removeAttr('required');", $block,
            'edit.blade.php: the on-load block leaves the `required` attribute in place.');
    }

    /**
     * THE ROSTER THAT PROVES THESE CASES NOTICE, AND THE STATIC HALF OF KEEPING IT ALIVE.
     *
     * `tests/Support/bin/mutate-ana006c-variant-cost.py` reverts each half of this change and runs
     * the case that should go red. Nine of nine are CAUGHT, and ONE OF THEM WAS NOT at first: with
     * the write's presence guard replaced by an unconditional assignment, the absent-cost case
     * survived, because the unconditional write puts NULL into a NOT NULL column, the request
     * answers 500, and nothing is written — so the cost it asserts is unchanged for the opposite
     * reason. That case now asserts the save succeeded first.
     *
     * `mutate.py`'s own docstring records the fifth way a run lies: an anchor killed by a later
     * edit prints "proves nothing" and no gate says so. `check()` asks that statically — every
     * anchor exactly once, every filter a real method — in seconds rather than the roster's
     * minutes, which is why it belongs in the suite and `run()` does not.
     */
    public function test_every_anchor_and_filter_in_the_variant_cost_roster_is_live(): void
    {
        $root = dirname(__DIR__, 3);
        $roster = 'tests/Support/bin/mutate-ana006c-variant-cost.py';

        $this->assertFileExists($root . '/' . $roster,
            'the ANA-006(c) mutation roster has moved or been deleted. If it was deleted, say in the '
            . 'commit which behaviours stopped being mutation-proved.');

        /* Loaded by path, as a human running it would: the roster's name has hyphens, so it cannot
           be imported. `-I` is deliberately NOT used — the script imports `mutate` from its own
           directory, which is the point. */
        $program = <<<'PY'
import importlib.util, sys
sys.path.insert(0, 'tests/Support/bin')
spec = importlib.util.spec_from_file_location('roster', sys.argv[1])
roster = importlib.util.module_from_spec(spec)
spec.loader.exec_module(roster)
from mutate import check
sys.exit(check(roster.MUTATIONS))
PY;

        exec('cd ' . escapeshellarg($root) . ' && python3 -c ' . escapeshellarg($program)
            . ' ' . escapeshellarg($root . '/' . $roster) . ' 2>&1', $lines, $status);

        $output = implode("\n", $lines);

        /* THE SIZE LINE IS THE PREMISE: a checker handed an empty list prints `roster=0` and exits
           0, which is a green run over nothing. */
        if (! preg_match('/roster=(\d+)\b/', $output, $size)) {
            $this->fail("the checker did not report a roster size, so its exit status says nothing "
                . "about this slice's mutations. Output:\n" . $output);
        }

        $this->assertGreaterThanOrEqual(9, (int) $size[1],
            'the ANA-006(c) roster has shrunk to ' . $size[1] . ' mutations. It covered nine: four '
            . 'on the write path (the `numeric` rule, the presence guard, the create coalesce, and '
            . '`lte:price` being put back) and five on the templates (each of the two columns, the '
            . "edit screen's on-load block, the restore limb, and the help text).\n" . $output);

        $this->assertSame(0, $status,
            'A mutation in ' . $roster . " no longer measures anything. This is NOT a product "
            . "failure: an anchor that occurs zero times changes nothing when applied, so its test "
            . "passes and the mutation reads as 'survived'.\n\n" . $output);
    }

    /**
     * THE HELP TEXT MUST BE TRUE IN BOTH MODES. It used to say "Required, cannot exceed the price",
     * and both clauses are false for a variant product: the rule is `nullable` there and there is
     * no `lte:price`. `ContextualFieldHelpTest` pins the string itself and its Arabic entry; this
     * asserts the two claims that went stale, so a future edit that puts them back is reported
     * here rather than passing because the string merely exists.
     *
     */
    #[DataProvider('productViews')]
    public function test_the_help_text_does_not_promise_the_simple_branch_rules(string $view): void
    {
        $source = $this->sourceWithoutComments($view);

        $matched = preg_match('/<x-ss\.field-help for="cost_price">\{\{ __\(\'([^\']*)\'\) \}\}/', $source, $m);
        $this->assertSame(1, $matched, $view . ': the cost field no longer carries contextual help.');

        $help = $m[1];

        $this->assertStringContainsString('never shown to customers', $help,
            $view . ': the one clause that is true on every branch -- PRICE-006, a merchant cost is '
            . 'never disclosed -- has been dropped from the help.');
        $this->assertStringNotContainsString('cannot exceed the price', $help,
            $view . ': the help promises a rule the variant branch does not apply. A variant '
            . 'product\'s parent price is 0, so `lte:price` would refuse every real cost and is '
            . 'deliberately absent there.');
    }
}
