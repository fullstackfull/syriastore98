<?php

namespace Tests\Feature\Merchant;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `GAP-521` — THE READ-ONLY PRODUCT SCREEN'S TWO STOCK CHOICES HAD NO NAME AND NO DESCRIPTION,
 * AND ONE OF THEM HAD NO ACCESSIBLE NAME AT ALL.
 * =================================================================================================
 *
 * `resources/views/product/show.blade.php` carries the editor's two choice sets — `stock_status`
 * (3 radios) and `stock_order_status` (3 radios). `product/create` and `product/edit` carry both on
 * `x-ss.choice-group`, with translated legends and hints, pinned by `ChoiceGuidanceCoverageTest`.
 * The third screen had **three** defects where they should have been one:
 *
 *   1. **NO GROUP OF ANY KIND.** No `<fieldset>`, no `<legend>`, nothing an assistive technology
 *      could announce as "Stock Status, 1 of 3".
 *   2. **AND WHAT LOOKED LIKE A GROUP NAME WAS AN ORPHAN.** Each block opened with
 *      `Form::label('', __('Stock Status:'))`, which renders `<label for="">` — a label associated
 *      with nothing, which is the exact shape `CLAUDE.md` records for the category forms. It drew
 *      a heading in every screenshot and named no control.
 *   3. **`for="   "` — A `for` OF THREE SPACES** on the first option's label, so "In Stock" was
 *      associated with no control and the radio had no accessible name from any source, while its
 *      two siblings (`for="out_of_stock"`, `for="on_backorder"`) were correct. The screen announced
 *      two of three options and left the first unnamed. WCAG 2.2 SC 1.3.1 / 4.1.2.
 *
 * ------------------------------------------------------------------------------------------------
 * **THE QUESTION THE ROW LEFT OPEN IS ANSWERED BY MEASUREMENT, NOT BY POLICY.** `GAP-521` asked
 * *"whether `product/show` should carry the editor's two instructions or should present the stock
 * state as READ-ONLY output"*. It is already read-only, and the screen says so itself: its
 * `ssLockProductShow()` disables every radio (`.prop('disabled', true)`), and its own comment
 * records *"nothing here is ever submitted: this view has no form at all"* — pinned by
 * `ProductShowReadOnlyLockTest`. So:
 *
 *   - the group needs a **NAME**, because a reader must know what the three options are about;
 *   - and a sentence that says what the value **MEANS**, not one that tells the merchant to pick.
 *
 * That distinction decides the copy, and it is why **the two hints are not the editor's two**. The
 * editor's `stock_status` hint is already purely descriptive — *"This is what customers see on the
 * product page. It does not change the quantity you hold."* — so it transfers verbatim. Its
 * `stock_order_status` hint is two sentences and the FIRST is an instruction: *"Decide what happens
 * when this product runs out of stock."* On a screen with no form and disabled controls that is a
 * false affordance, so only the second, descriptive sentence is used — *"Allowing backorders means
 * customers can still order and pay for it."*
 *
 * **NO NEW COPY WAS WRITTEN AND NONE WAS NEEDED.** All four strings are existing keys in both
 * `en.json` and `ar.json`, because the editor already uses them; the case below asserts that rather
 * than trusting it, since a sentence assembled here that happened to be absent from `ar.json` would
 * render in English on an Arabic screen with nothing red anywhere.
 */
final class ProductShowStockGroupNamingTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const VIEW = 'resources/views/product/show.blade.php';

    private User $merchant;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Products');

        $categoryId = (int) \DB::table('categories')->insertGetId([
            'name' => 'Textiles',
            'slug' => 'textiles-' . $this->uniqueFixtureRef(),
            'trending' => 0,
            'status' => 1,
            'store_id' => $store->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->product = Product::forceCreate([
            'name' => 'Scarf',
            'slug' => 'scarf-' . $this->uniqueFixtureRef(),
            'description' => 'x',
            'price' => 10,
            'track_stock' => 1,
            'trending' => 0,
            'stock_status' => 'in_stock',
            'stock_order_status' => 'not_allow',
            'product_stock' => 7,
            'category_id' => $categoryId,
            'status' => 1,
            'store_id' => $store->id,
            'created_by' => $merchant->id,
        ]);

        /*
         * `stock_management = on`, BECAUSE `stock_order_status` LIVES INSIDE
         * `@if ($stock_management == 'on')` AND IS OTHERWISE NOT ON THE PAGE AT ALL. Measured: with
         * the setting unset -- which is how it ships -- the backorder group does not render, and a
         * test written without this would have reported "no group" for a block that was absent, not
         * unnamed. `docs/development/phase-2/tools/set-stock-management.php` exists for exactly
         * this reason on the preview instance; here it is one row.
         *
         * Through `Setting` (Eloquent, so the model cache flushes) with `created_by` AND `store_id`
         * together, which is how `Utility::GetValueByName()` reads it back.
         */
        \App\Models\Setting::updateOrCreate(
            ['name' => 'stock_management', 'created_by' => $merchant->id, 'store_id' => (int) $store->id],
            ['value' => 'on']
        );
        \Illuminate\Support\Facades\Cache::flush();

        $this->merchant = User::find($merchant->id);
    }

    private function rendered(string $language = 'en'): string
    {
        $merchant = User::find($this->merchant->id);
        $merchant->language = $language;
        $merchant->save();

        $response = $this->actingAs(User::find($merchant->id))
            ->get(route('product.show', $this->product->id));

        $response->assertOk();

        $html = (string) $response->getContent();

        /* THE PREMISE. A refusal page is long and well-formed and contains none of what is
           asserted below, so without this every absence would look like a passing assertion. */
        $this->assertStringContainsString('id="ss-product-show"', $html,
            'the response is not the product show screen');
        $this->assertStringContainsString('name="stock_status"', $html,
            'the show screen rendered without its stock choices, so there is nothing to measure');
        $this->assertStringContainsString('name="stock_order_status"', $html,
            'the backorder block is not on the page -- it sits behind `stock_management == on`, so '
            . 'the fixture setting is not taking effect and a "no group" verdict below would be '
            . 'about an ABSENT block rather than an unnamed one');

        return $html;
    }

    /** The markup of one choice group only, so an attribute elsewhere on a 867-line screen cannot satisfy a case. */
    private function groupMarkup(string $html, string $name): string
    {
        $start = strpos($html, 'data-ss-choicegroup="' . $name . '"');

        $this->assertNotFalse($start,
            "there is no `data-ss-choicegroup=\"{$name}\"` on the screen, so the {$name} radios are "
            . 'still a bare block with no group an assistive technology can announce');

        $end = strpos($html, '</fieldset>', $start);
        $this->assertNotFalse($end, "the {$name} group is not closed by a </fieldset>");

        return substr($html, $start, $end - $start);
    }

    // =============================================================================================
    //  1. THE PREMISE THAT DECIDES THE COPY — the screen really is read-only
    // =============================================================================================

    public function test_the_screen_really_is_read_only_which_is_what_the_copy_rests_on(): void
    {
        $source = $this->sourceWithoutComments(self::VIEW);

        $this->assertStringContainsString("input[type=radio]", $source,
            'the lock no longer names radios, so these controls may be live and the descriptive '
            . 'rather than instructional copy below would be the wrong choice');
        $this->assertStringContainsString(".prop('disabled', true)", $source,
            'the read-only lock is gone from this screen');
        $this->assertStringNotContainsString('Form::open', $source,
            'this screen has acquired a form, so it is no longer read-only output and GAP-521\'s '
            . 'open question has to be asked again rather than answered by measurement');
    }

    // =============================================================================================
    //  2. THE THREE DEFECTS
    // =============================================================================================

    public function test_the_three_space_for_attribute_is_gone_and_in_stock_names_its_radio(): void
    {
        $html = $this->rendered();

        $this->assertStringNotContainsString('for="   "', $html,
            'the label whose `for` is three spaces is still on the screen, so "In Stock" is '
            . 'associated with no control and that radio has no accessible name from any source');

        $group = $this->groupMarkup($html, 'stock_status');

        $this->assertMatchesRegularExpression('/<label[^>]*\bfor="in_stock"/', $group,
            'no label points at `in_stock`, so the first option is still unnamed');

        /* AND THE OTHER TWO ARE UNCHANGED, so a fix that moved the defect instead of removing it
           is not scored as a pass. */
        foreach (['out_of_stock', 'on_backorder'] as $option) {
            $this->assertMatchesRegularExpression('/<label[^>]*\bfor="' . $option . '"/', $group,
                "`{$option}` lost its label association");
        }
    }

    public function test_both_stock_choices_are_a_named_group(): void
    {
        $html = $this->rendered();

        foreach (['stock_status' => 'Stock Status:', 'stock_order_status' => 'Allow BackOrders:'] as $name => $legend) {
            $group = $this->groupMarkup($html, $name);

            $this->assertStringContainsString('<legend', $group,
                "the {$name} group has no legend, so it is a fieldset with no name -- which "
                . 'announces worse than no fieldset at all');
            $this->assertStringContainsString($legend, $group,
                "the {$name} group's legend does not carry its name");

            /* The radios must be INSIDE the group, which is the association. A fieldset beside
               them would satisfy every assertion above and name nothing. */
            $this->assertSame(3, substr_count($group, 'name="' . $name . '"'),
                "the three {$name} radios are not inside their own group");
        }
    }

    public function test_the_orphan_group_labels_are_gone(): void
    {
        /* COMMENTS STRIPPED, AND HERE THAT IS LOAD-BEARING RATHER THAN DEFENSIVE: the Blade
           comment this fix added QUOTES `Form::label('', __('Stock Status:'))` verbatim while
           explaining why it was wrong, so without stripping this case would be red against a fully
           fixed screen and the obvious "fix" would be to delete the explanation. CLAUDE.md's
           eight-instance trap, pointing straight at the prose that documents the defect. */
        $source = $this->sourceWithoutComments(self::VIEW);

        foreach (['Stock Status:', 'Allow BackOrders:'] as $text) {
            $this->assertStringNotContainsString(
                "Form::label('', __('" . $text . "')",
                $source,
                "`{$text}` is still a `Form::label('', ...)`, which renders `<label for=\"\">`: it "
                . 'draws a heading and names no control, and it now duplicates the legend beside it');
        }
    }

    public function test_each_group_is_described_and_the_description_is_bound_to_it(): void
    {
        $html = $this->rendered();

        foreach (['stock_status', 'stock_order_status'] as $name) {
            $group = $this->groupMarkup($html, $name);

            $this->assertMatchesRegularExpression(
                '/aria-describedby="[^"]*' . preg_quote($name . '-group-help', '/') . '/',
                $group,
                "the {$name} group does not reference `{$name}-group-help` from its own tag, so a "
                . 'screen reader announces the group with no description');

            $this->assertStringContainsString('id="' . $name . '-group-help"', $group,
                "nothing on the screen has the id `{$name}-group-help`, so the reference dangles "
                . 'and the accessible description is EMPTY while the markup looks complete');
        }
    }

    // =============================================================================================
    //  3. THE COPY SAYS WHAT THE VALUE MEANS, NOT WHAT TO DECIDE
    // =============================================================================================

    public function test_the_descriptions_describe_rather_than_instruct(): void
    {
        $html = $this->rendered();

        $this->assertStringContainsString(
            'This is what customers see on the product page. It does not change the quantity you hold.',
            $this->groupMarkup($html, 'stock_status'),
            'the stock-status group does not carry the editor\'s own descriptive sentence');

        $backorders = $this->groupMarkup($html, 'stock_order_status');

        $this->assertStringContainsString(
            'Allowing backorders means customers can still order and pay for it.',
            $backorders,
            'the backorder group does not say what the value means');

        /* THE HALF THAT IS THE DECISION. The editor's hint opens "Decide what happens when this
           product runs out of stock." -- an instruction, on a screen with no form and disabled
           radios. Copying the editor's string wholesale is the obvious thing to do here and is
           what this case exists to refuse. */
        $this->assertStringNotContainsString('Decide what happens when this product runs out of stock.',
            $html,
            'the read-only screen tells the merchant to DECIDE something it gives them no control '
            . 'over -- the editor\'s instruction was copied wholesale instead of its description');
    }

    public function test_every_sentence_this_screen_adds_is_declared_in_both_languages(): void
    {
        $root = dirname(__DIR__, 3);
        $en = json_decode((string) file_get_contents($root . '/resources/lang/en.json'), true);
        $ar = json_decode((string) file_get_contents($root . '/resources/lang/ar.json'), true);

        foreach ([
            'Stock Status:',
            'Allow BackOrders:',
            'This is what customers see on the product page. It does not change the quantity you hold.',
            'Allowing backorders means customers can still order and pay for it.',
        ] as $key) {
            $this->assertArrayHasKey($key, $en, 'en.json is missing: ' . $key);
            $this->assertArrayHasKey($key, $ar, 'ar.json is missing: ' . $key);
            $this->assertMatchesRegularExpression('/[\x{0600}-\x{06FF}]/u', (string) $ar[$key],
                'the ar.json entry is not in Arabic, which reads as translated and is not: ' . $key);
        }
    }

    public function test_the_arabic_screen_really_renders_the_arabic_group_names(): void
    {
        /* THROUGH THE PRINCIPAL'S OWN `language`, never `app()->setLocale()` -- `SetLocate`
           re-resolves the locale inside the request, so a test that sets the locale directly
           measures a locale the request then discards. */
        $html = $this->rendered('ar');

        foreach (['stock_status', 'stock_order_status'] as $name) {
            $group = $this->groupMarkup($html, $name);

            $this->assertMatchesRegularExpression('/[\x{0600}-\x{06FF}]/u', $group,
                "the {$name} group renders no Arabic at all for an Arabic merchant");
        }
    }
}
