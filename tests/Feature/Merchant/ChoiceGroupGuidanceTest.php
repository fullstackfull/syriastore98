<?php

namespace Tests\Feature\Merchant;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * P2-06-12 / WS I4 + I5 — task-oriented instructions where a merchant must CHOOSE.
 * =================================================================================================
 *
 * THIS IS NOT P2-06-10 AGAIN. That row attached help to a single FIELD via `aria-describedby`, and
 * for one input that is the whole association. A GROUP of choices is a different ARIA problem: the
 * thing being described is the set, not any one radio, and a description hung off one option is
 * announced only when the reader reaches that option.
 *
 * THREE DEFECTS WERE MEASURED ON THE PRODUCT EDITOR, and this row fixes them together:
 *
 *   1. NEITHER CHOICE GROUP IS A GROUP. "Stock Status:" and "Allow BackOrders:" are rendered as
 *      `Form::label('', ...)` -- a label with an EMPTY `for` -- above a bare `<div>` of radios. So
 *      a screen reader announces "In Stock, radio button 1 of 3" with nothing to say what is being
 *      chosen. The group name exists visually and not programmatically.
 *
 *   2. `create.blade.php:224` CARRIES `for="   "` -- three spaces. The "In Stock" label is
 *      therefore associated with no control at all: clicking it selects nothing, and no reader
 *      ties the two. It is the kind of defect that survives review because it looks like an
 *      attribute that is present.
 *
 *   3. THERE IS NO INSTRUCTION ON EITHER GROUP, and "Allow BackOrders" is the most consequential
 *      choice on the screen: it decides whether the store accepts money for stock it does not
 *      have. Three options whose difference is not explained anywhere.
 *
 * SO THE ACCEPTANCE'S TWO HALVES MAP ONTO: a `<fieldset>`/`<legend>` so the group's name reaches
 * the accessibility tree, and an instruction bound to the GROUP with `aria-describedby`. The
 * browser check (`check-choice-guidance-live.cjs`) reads the computed accessibility tree rather
 * than the markup, because markup that looks associated and is not is precisely defect 1.
 */
class ChoiceGroupGuidanceTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** The two groups, by the radio `name` they own. */
    private const GROUPS = ['stock_status', 'stock_order_status'];

    private function enableStockManagement(int $storeId): void
    {
        \App\Models\Setting::updateOrCreate(
            ['name' => 'stock_management', 'created_by' => 1, 'store_id' => $storeId],
            ['value' => 'on']
        );
        Cache::flush();
    }

    private function editorHtml(string $path = '/product/create', ?string $language = null): string
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Create Product');
        $this->grantPermission($merchant, 'Manage Products');
        $this->grantPermission($merchant, 'Edit Products');
        $this->enableStockManagement($store->id);

        if ($path === 'edit') {
            $id = DB::table('products')->insertGetId([
                'name' => 'Guidance Fixture', 'slug' => 'guidance-fixture-' . uniqid(),
                'description' => 'x', 'price' => 10, 'product_stock' => 5,
                'stock_status' => 'in_stock', 'stock_order_status' => 'not_allow',
                'track_stock' => 1, 'trending' => 0, 'status' => 1, 'variant_product' => 0,
                'store_id' => $store->id, 'created_by' => $merchant->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $path = '/product/' . $id . '/edit';
        }

        /*
         * THE LOCALE IS THE PRINCIPAL'S, NOT `app()->setLocale()`, and that distinction cost a
         * wrong reading before this parameter existed. `layouts/app.blade.php` derives BOTH the
         * rendered language and `dir` from `auth()->user()->language`, so a probe that set the app
         * locale and made an HTTP request got `dir="ltr"` and English hints under `ar` and would
         * have reported the Arabic half as working when nothing had been translated.
         */
        if ($language !== null) {
            $merchant->language = $language;
            $merchant->save();
            (new \App\Models\User)->flushCache();
            $merchant = \App\Models\User::find($merchant->id);
        }

        $response = $this->actingAs($merchant)->get($path);

        $this->assertSame(200, $response->getStatusCode(),
            $path . ' must render, or every assertion below is vacuous');

        $html = (string) $response->getContent();

        /* PREMISE. Both groups live inside `@if ($stock_management == 'on')` or its sibling
           block, so without the setting the page simply has no groups and every assertion below
           would be measuring a feature flag -- the lesson P2-06-10's own test file records. */
        foreach (self::GROUPS as $name) {
            $this->assertStringContainsString('name="' . $name . '"', $html,
                'premise: the ' . $name . ' choice group is on the page');
        }

        return $html;
    }

    /**
     * The instruction element's OWN text, scoped to the element.
     *
     * EVERY ASSERTION ABOUT WHAT AN INSTRUCTION SAYS MUST COME THROUGH HERE, and that is a
     * correction with a measurement behind it. `test_the_backorder_choice_explains_its_consequence`
     * used to take `strip_tags(substr($html, strpos($html, 'id="..."'), 400))` -- 400 characters
     * FROM THE ATTRIBUTE -- and both of its assertions were satisfied without a single character of
     * real instruction:
     *
     *   window: 'id="stock_order_status-group-help">1 Do Not Allow'   (49 chars)
     *   - length > 40:            satisfied by the ATTRIBUTE TEXT plus the next radio's label,
     *                             because the window starts AT the attribute and `strip_tags`
     *                             leaves attribute text in.
     *   - matches order|stock|…:  satisfied by THE ID IT WAS LOOKING FOR. The string
     *                             `stock_order_status-group-help` contains both "stock" and
     *                             "order", so the assertion matched its own search anchor.
     *
     * That is CLAUDE.md's "a census satisfied by prose about the thing it measures" in a new
     * syntax: satisfied by its own anchor. The element's own text was `"1"`, measured on the
     * rendered edit screen.
     */
    private function instructionText(string $html, string $group): string
    {
        $pattern = '~<p[^>]*\bid="' . preg_quote($group, '~') . '-group-help"[^>]*>(.*?)</p>~s';

        $this->assertMatchesRegularExpression($pattern, $html,
            $group . ': no `<p id="' . $group . '-group-help">` on the page, so there is no '
            . 'instruction element to read. A hint rendered as something other than a paragraph '
            . 'would also land here, and would need this pattern re-deriving rather than widening.');

        preg_match($pattern, $html, $m);

        return preg_replace('/\s+/', ' ', trim(strip_tags($m[1] ?? '')));
    }

    /** @return array<string, string[]> */
    public static function editorPaths(): array
    {
        return ['create' => ['/product/create'], 'edit' => ['edit']];
    }

    /**
     * EACH GROUP IS A REAL GROUP, with a legend that names it.
     *
     * @dataProvider editorPaths
     */
    public function test_each_choice_group_is_a_fieldset_with_a_legend(string $path): void
    {
        $html = $this->editorHtml($path);

        foreach (self::GROUPS as $name) {
            $this->assertMatchesRegularExpression(
                '~<fieldset[^>]*data-ss-choicegroup="' . preg_quote($name, '~') . '"~',
                $html,
                $name . ' is not a fieldset, so a screen reader announces its radios with no '
                . 'indication of what is being chosen'
            );
        }

        $this->assertStringContainsString('<legend', $html,
            'no legend is rendered, so the group names exist visually and not programmatically');
    }

    /**
     * AND THE INSTRUCTION IS BOUND TO THE GROUP, with no dangling reference either way: every
     * `aria-describedby` must point at an element that exists, and every group help element must
     * be referenced. An orphan hint is decoration; a dangling reference is worse than silence,
     * because a reader announces neither.
     *
     * @dataProvider editorPaths
     */
    public function test_every_group_instruction_is_associated_both_ways(string $path): void
    {
        $html = $this->editorHtml($path);

        foreach (self::GROUPS as $name) {
            $id = $name . '-group-help';

            $this->assertStringContainsString('id="' . $id . '"', $html,
                $name . ' has no instruction element');
            $this->assertStringContainsString('aria-describedby="' . $id . '"', $html,
                $name . '\'s instruction is on the page but nothing references it, so it is '
                . 'decoration rather than guidance');
        }

        // No dangling reference anywhere on the page.
        preg_match_all('~aria-describedby="([^"]+)"~', $html, $refs);
        foreach (array_unique($refs[1] ?? []) as $ref) {
            foreach (preg_split('~\s+~', trim($ref)) as $one) {
                if ($one === '') { continue; }
                $this->assertStringContainsString('id="' . $one . '"', $html,
                    'aria-describedby points at "' . $one . '", which is on no element: a '
                    . 'screen reader announces nothing for it');
            }
        }
    }

    /**
     * EVERY LABEL INSIDE A CHOICE GROUP NAMES A REAL CONTROL — scoped to the groups this row
     * owns, and the scoping is a deliberate decision with a measurement behind it.
     *
     * The first version asserted this over the WHOLE page and failed, which is how a much larger
     * defect surfaced: `Form::label('', ...)` renders `<label for="">`, and the product editor
     * uses that form **17 times on create and 21 on edit**. Every one of those labels is
     * associated with no control, so a screen reader announces those inputs unlabelled. Measured
     * by counting `for=""` in the rendered HTML, not by reading the template.
     *
     * That is NOT this row's scope — it is 38 labels across two large views, each needing an
     * `id` on its input, in an editor with JavaScript keyed on those ids — and fixing it here
     * would be an unrequested widening with real regression risk. It is recorded as its own
     * tracked ledger row instead of being dropped, which is the only honest way to narrow an
     * assertion.
     *
     * What IS asserted strictly: the labels inside the two choice groups, where this row owns the
     * markup, plus the specific `for="   "` bug (three spaces, `create.blade.php:224`) that made
     * the "In Stock" option unclickable by its label.
     *
     * @dataProvider editorPaths
     */
    public function test_no_label_in_a_choice_group_points_at_nothing(string $path): void
    {
        $html = $this->editorHtml($path);

        // The specific bug this row fixes: whitespace, which reads as a present attribute.
        $this->assertDoesNotMatchRegularExpression('~<label[^>]*\sfor="\s+"~', $html,
            'a label carries a whitespace `for`, so clicking it selects no control and no '
            . 'screen reader associates it with one');

        foreach (self::GROUPS as $name) {
            $start = strpos($html, 'data-ss-choicegroup="' . $name . '"');
            $this->assertNotFalse($start, 'premise: the ' . $name . ' group is missing');

            $end = strpos($html, '</fieldset>', $start);
            $this->assertNotFalse($end, 'premise: the ' . $name . ' fieldset is unclosed');

            $group = substr($html, $start, $end - $start);

            preg_match_all('~<label[^>]*\sfor="([^"]*)"~', $group, $labels);
            $this->assertNotEmpty($labels[1] ?? [], $name . ' has no labelled options');

            foreach ($labels[1] as $for) {
                $this->assertNotSame('', trim($for),
                    'an option label inside ' . $name . ' has an empty `for`');
                $this->assertMatchesRegularExpression('~id="' . preg_quote($for, '~') . '"~', $html,
                    'an option label inside ' . $name . ' points at "' . $for . '", which is on '
                    . 'no element');
            }
        }
    }

    /**
     * `instructionText()` IS PINNED DIRECTLY, BECAUSE THE SCREEN CANNOT SEE ITS OWN LOOSENESS.
     *
     * ADDED AFTER A MUTATION SURVIVED. Replacing the element-scoped read with the old
     * 400-character window from the attribute left every case above GREEN -- and correctly so:
     * once the hints are repaired, the real instruction is long and meaningful, so a window
     * reading past it answers the same. The scoping only matters when the CONTENT is wrong, which
     * is a combination no single mutation of the view or the helper can produce.
     *
     * So the property is asserted on synthetic markup instead: an element that says `1` followed
     * by plenty of text that would satisfy both the length floor and the keyword. This is the same
     * correction `OperatorContrastSurfaceCensusTest` needed for its matcher -- supply the input the
     * real page does not happen to provide.
     */
    public function test_the_instruction_reader_is_scoped_to_the_element(): void
    {
        $html = '<fieldset aria-describedby="stock_order_status-group-help">'
            . '<p class="ss-field__hint" id="stock_order_status-group-help">1</p>'
            . '<label>Do Not Allow</label><label>Allow but notify the customer when stock runs out'
            . ' so they can still order and buy it</label></fieldset>';

        $this->assertSame('1', $this->instructionText($html, 'stock_order_status'),
            'the reader is picking up text from AFTER the instruction element. A window from the '
            . 'attribute is satisfied by its own anchor -- `stock_order_status-group-help` '
            . 'contains both "stock" and "order" -- and by the radio labels that follow it, which '
            . 'is how a hint rendering as `1` passed a length floor of 40 and a '
            . '`~order|stock|sell|buy~` match.');

        /* AND THE CONVERSE, so the case above cannot pass by always returning the first character:
           a real instruction comes back whole. */
        $real = '<p class="ss-field__hint" id="stock_status-group-help">'
            . 'This is what customers see on the product page.</p><span>unrelated</span>';

        $this->assertSame('This is what customers see on the product page.',
            $this->instructionText($real, 'stock_status'),
            'the reader truncated or widened a correct instruction.');
    }

    /**
     * AN INSTRUCTION THAT RESOLVES BUT SAYS NOTHING IS THE THIRD STATE NOBODY GUARDED.
     *
     * `x-ss.choice-group`'s docblock names two states and forbids both: an orphan hint nothing
     * references, and an `aria-describedby` pointing at nothing -- *"a dangling reference is worse
     * than silence."* MEASURED on the rendered `/product/{id}/edit` screen, there is a THIRD:
     * a reference that RESOLVES PERFECTLY to an element containing the single character `1`.
     *
     * `product/edit.blade.php` carried `:hint= + HINT1 +` and `:hint= + HINT2 +` -- placeholder
     * text left behind by a paused checkpoint. Blade compiles that attribute to `'hint' => true`
     * (plus a stray `HINT1` attribute in the bag), `@if ($hint)` is satisfied, and
     * `{{ $hint }}` on a boolean prints `1`. No syntax error, so `php -l` passes and the page is
     * HTTP 200 -- which is why nothing caught it.
     *
     * AND THE TWO TESTS POINTED AT THAT SCREEN BOTH PASSED OVER IT. `..._associated_both_ways`
     * asserts the id EXISTS, the reference RESOLVES and nothing DANGLES -- all three true of
     * `<p id="stock_status-group-help">1</p>`. It never asked what the element says. The backorder
     * case asked, and asked a 400-character window that answered with its own anchor (see
     * `instructionText()`). So this is the assertion that was missing, not a duplicate of either.
     *
     * WHAT IT REFUSES: fewer than 25 characters, and anything that is only digits or punctuation.
     * The length floor is deliberately well under the shortest real instruction (the stock-status
     * one is 93 characters) so that rewording copy cannot redden it, while `1` cannot pass.
     *
     * @dataProvider editorPaths
     */
    public function test_each_group_instruction_actually_says_something(string $path): void
    {
        $html = $this->editorHtml($path);

        foreach (self::GROUPS as $name) {
            $text = $this->instructionText($html, $name);

            $this->assertGreaterThanOrEqual(25, mb_strlen($text),
                $path . ' / ' . $name . ': the instruction element renders '
                . json_encode($text) . ', which is too short to be guidance. `aria-describedby` '
                . 'resolves to it, so a screen reader announces exactly that. Check the view for a '
                . 'placeholder hint -- Blade compiles an unquoted attribute to boolean true and '
                . '`{{ $hint }}` prints it as 1.');

            $this->assertDoesNotMatchRegularExpression('~^[\d\s\p{P}]+$~u', $text,
                $path . ' / ' . $name . ': the instruction is ' . json_encode($text) . ' -- only '
                . 'digits or punctuation. That is what a boolean hint renders as.');
        }
    }

    /**
     * THE CONSEQUENTIAL CHOICE IS EXPLAINED. "Allow BackOrders" decides whether the store takes
     * money for stock it does not have, and the three options' difference appeared nowhere.
     *
     * @dataProvider editorPaths
     */
    public function test_the_backorder_choice_explains_its_consequence(string $path): void
    {
        $html = $this->editorHtml($path);

        /* SCOPED TO THE ELEMENT. This read a 400-character window from the attribute and both
           assertions below were satisfied by the anchor itself -- see `instructionText()`. */
        $text = $this->instructionText($html, 'stock_order_status');

        $this->assertGreaterThan(40, mb_strlen(trim($text)),
            'the backorder instruction is too short to explain what the three options do');
        $this->assertMatchesRegularExpression('~order|stock|sell|buy~i', $text,
            'the backorder instruction does not describe what happens when stock runs out');
    }

    /**
     * THE HINTS REALLY RENDER IN ARABIC, ON THE REAL SCREEN, IN THE REAL DIRECTION.
     *
     * `test_the_instructions_are_translated` compares `trans()` for the two locales, which proves
     * the ENTRIES exist. It does not prove the screen uses them: a view could hard-code English, or
     * the layout could render `ltr` for an Arabic merchant, and that comparison would stay green.
     * `ChoiceGuidanceCoverageTest`'s coupon case makes the rendered claim for coupons by rendering
     * the view directly with `app()->setLocale()`; this makes it over HTTP, which is the path that
     * also exercises the layout's direction.
     *
     * AND THE DIRECTION IS ASSERTED, because it is the half `app()->setLocale()` cannot reach: the
     * layout takes `dir` from the PRINCIPAL'S `language` column, so an Arabic merchant must get
     * `dir="rtl"` and an English one must not. A probe that set only the app locale measured
     * `ltr` for both and would have passed this screen as bidirectional when it was not.
     *
     * DARK MODE IS NOT RE-ASSERTED HERE, deliberately. The hint is
     * `<p class="ss-field__hint">`, and that class's dark treatment is already pinned by
     * `ChoiceGuidanceCoverageTest::test_both_mirrored_sheets_put_the_instruction_and_legend_on_the_white_dark_modal`,
     * which fails if `--ss-grey-600` is not the token on the white dark-modal surface. Rendering
     * the editor a third time to re-read a token another ratchet owns would be duplication, and
     * the admin theme is an owner-filtered SETTING rather than a request flag, so a careless dark
     * render here would have measured the LIGHT page -- the trap `serve-dev.sh` records.
     *
     * @dataProvider editorPaths
     */
    public function test_the_group_instructions_render_in_arabic_and_mirror(string $path): void
    {
        $seen = [];

        foreach (['en', 'ar'] as $language) {
            $html = $this->editorHtml($path, $language);

            $expectRtl = $language === 'ar';
            $isRtl = (bool) preg_match('~<html[^>]*dir="rtl"~', $html);

            $this->assertSame($expectRtl, $isRtl,
                $path . ' / ' . $language . ': the document direction is '
                . ($isRtl ? 'rtl' : 'ltr') . '. The layout takes `dir` from the principal\'s '
                . '`language`, so an Arabic merchant reading an LTR editor is the defect -- and a '
                . 'test that sets only the app locale cannot see it.');

            foreach (self::GROUPS as $name) {
                $seen[$language][$name] = $this->instructionText($html, $name);
            }
        }

        foreach (self::GROUPS as $name) {
            $this->assertMatchesRegularExpression('~\p{Arabic}~u', $seen['ar'][$name],
                $path . ' / ' . $name . ': the instruction renders with no Arabic script under '
                . '`ar`, so `__()` fell back to the English key on the screen even though the '
                . 'entry comparison passes.');

            $this->assertNotSame($seen['en'][$name], $seen['ar'][$name],
                $path . ' / ' . $name . ': the instruction renders identically in both locales.');

            /* AND IT IS NOT A STUB. A one-word Arabic entry would satisfy both assertions above. */
            $this->assertGreaterThanOrEqual(25, mb_strlen($seen['ar'][$name]),
                $path . ' / ' . $name . ': the Arabic instruction is '
                . json_encode($seen['ar'][$name]) . ' -- too short to be the guidance the English '
                . 'one gives.');
        }
    }

    /**
     * TRANSLATED, asserted by comparing locales rather than by looking for `__()`: a missing
     * Arabic entry makes `__()` return the English key from a perfectly-written call.
     */
    public function test_the_instructions_are_translated(): void
    {
        $en = trans('Decide what happens when this product runs out of stock.', [], 'en');
        $ar = trans('Decide what happens when this product runs out of stock.', [], 'ar');

        $this->assertNotSame($en, $ar,
            'the Arabic instruction is identical to the English one, so the translation is '
            . 'missing and __() fell back to the key');
        $this->assertMatchesRegularExpression('~\p{Arabic}~u', $ar,
            'the Arabic instruction contains no Arabic script');
    }
}
