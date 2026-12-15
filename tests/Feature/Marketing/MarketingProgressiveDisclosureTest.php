<?php

namespace Tests\Feature\Marketing;

use App\Models\Coupon;
use App\Models\User;
use App\Support\Loyalty\LoyaltyProgramme;
use App\Support\Promotions\BogoRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `MKT-002` — SIMPLE BY DEFAULT, ADVANCED WHEN NEEDED, ON THE MARKETING FORMS.
 * =================================================================================================
 *
 * THE REQUIREMENT AND WHAT WAS LEFT OF IT. `MKT-002` was PARTIAL on three counts. The first —
 * progressive disclosure on the five Marketing LIST screens — shipped in 2026-11 as
 * `<x-ss.filter-disclosure>`, at phone width. The second, its own row's named half, was the COUPON
 * FORM: "create and edit are each one flat grid of roughly 30 controls with no advanced section".
 * This slice closes that one and extends the same treatment to the two settings forms built since
 * (loyalty, promotions), where the same shape had arrived.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT A MARKUP ASSERTION CANNOT PROVE, WHICH IS WHY THE MAIN CASES DRIVE THE ROUTE
 * -------------------------------------------------------------------------------------------------
 *
 * COLLAPSING A FIELD CAN SILENTLY CHANGE WHAT IS SAVED, and that is the only real hazard in this
 * work. The coupon form's two switches arrive PRE-SET (`Form::checkbox(..., 1)`), so a merchant who
 * never opens the section still posts them — a closed `<details>` submits its controls. Had the
 * section been built with `disabled`, or by moving the fields out of the form, `sale_items` and
 * `free_shipping_coupon` would have flipped on every coupon created after the change, with nothing
 * on screen to say so and no error anywhere. `AdvancedFieldsDisclosureTest` records that this bit a
 * live browser harness on the product editor for exactly that reason.
 *
 * So {@see self::test_a_coupon_saved_without_opening_the_section_keeps_the_values_the_flat_grid_saved()}
 * posts the form as a merchant who never opened it and reads the STORED ROW, and
 * {@see self::test_the_collapsed_fields_are_still_submitted_and_saved()} posts values INTO the
 * collapsed fields and reads them back. Neither can be satisfied by markup.
 *
 * -------------------------------------------------------------------------------------------------
 * AND THE TWO WAYS THE DISCLOSURE ITSELF CAN BE WRONG
 * -------------------------------------------------------------------------------------------------
 *
 * (1) A `required` CONTROL INSIDE A CLOSED SECTION IS A DEAD SAVE BUTTON. Chrome refuses to submit
 * a form with a `required` control it cannot focus and logs an unfocusable-control error: no
 * message on the page, nothing in the server log. The coupon forms have a NATIVE submit, unlike the
 * product editor, so this is live here rather than a guard —
 * {@see self::test_no_required_control_sits_inside_any_disclosure()} reads the slot of every
 * section this slice added.
 *
 * (2) A VALUE IN FORCE AND OUT OF SIGHT IS THE SILENT-NARROWING FAILURE. A merchant who set a
 * minimum spend, a 20% loyalty ceiling or a variant-only promotion must find it where they left it,
 * so each edit surface renders the section OPEN when its own fields are not the default. Driven in
 * both directions on all three surfaces, because "always open" and "never open" are both wrong and
 * a one-direction test passes for either.
 *
 * NOTHING HERE ASSERTS A STATUS CODE AS A PROXY FOR A SCREEN. CLAUDE.md records that a module gate
 * answers `redirect()->route('dashboard')` and a status assertion photographs the dashboard as the
 * surface, so every case below reads the rendered markup of the form it is about.
 */
final class MarketingProgressiveDisclosureTest extends SecurityTestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        Mail::fake();
    }

    private function merchantOn($store, $merchant): User
    {
        $merchant->current_store = $store->id;
        $merchant->save();

        return User::find($merchant->id);
    }

    /** A merchant who may do everything these three surfaces need. */
    private function entitled(array $permissions): array
    {
        [$merchant, $store] = $this->makeTenant();

        foreach ($permissions as $permission) {
            $this->grantPermission(User::find($merchant->id), $permission);
        }

        return [$this->merchantOn($store, $merchant), $store];
    }

    /**
     * The whole of the rendered `<details>` the component emits.
     *
     * THE CLASS IS NOT MATCHED AS A LITERAL. `$attributes->merge(['class' => 'ss-advanced'])` puts
     * the component's own class and the caller's together, so `class="mt-3"` on two of these four
     * surfaces renders `class="ss-advanced mt-3"` -- a `<details class="ss-advanced"` needle found
     * the coupon forms and missed the other two, which read as "no disclosure at all" on screens
     * that have one. Found on the first run of this file.
     */
    private function disclosureIn(string $html, string $title): string
    {
        $found = null;
        $offset = 0;

        while (($at = strpos($html, '<details', $offset)) !== false) {
            $offset = $at + 1;

            $end = strpos($html, '</details>', $at);
            if ($end === false) { continue; }

            $section = substr($html, $at, $end - $at + strlen('</details>'));
            $head = substr($section, 0, (int) strpos($section, '>'));

            if (! str_contains($head, 'ss-advanced')) { continue; }
            if (! str_contains($section, $title)) { continue; }

            $this->assertNull($found,
                'two advanced-fields disclosures on this screen carry the same title, so this '
                . 'helper cannot say which one a case is about');

            $found = $section;
        }

        $this->assertNotNull($found,
            'no advanced-fields disclosure carrying "' . $title . '" was rendered');

        return (string) $found;
    }

    private function isOpen(string $section): bool
    {
        $head = substr($section, 0, (int) strpos($section, '>'));

        return str_contains($head, ' open');
    }

    private function couponPayload(array $overrides = []): array
    {
        $this->seq++;
        $ref = $this->uniqueFixtureRef() . '-' . $this->seq;

        return array_merge([
            'coupon_name' => 'Coupon ' . $ref,
            'coupon_code' => 'CODE' . strtoupper(substr(md5($ref), 0, 10)),
            'coupon_type' => 'flat',
            'discount_amount' => '5',
            'coupon_limit' => '10',
            'coupon_expiry_date' => '2030-01-01',
            'status' => '1',
        ], $overrides);
    }

    /**
     * WHAT A BROWSER WOULD POST FOR THE TWO SWITCHES IN THE COLLAPSED SECTION, read off the
     * rendered form.
     *
     * Each switch is a `<input type="hidden" name="x" value="0">` followed by a checkbox of the
     * same name: unchecked, only the hidden `0` is posted; checked, the checkbox's `1` wins by
     * document order. A CLOSED `<details>` changes neither -- which is the property the case using
     * this helper exists to prove, and the reason the values are READ rather than assumed.
     *
     * @return array<string, string>
     */
    private function switchesAsTheFormRendersThem(string $html): array
    {
        $out = [];

        foreach (['sale_items', 'free_shipping_coupon'] as $name) {
            $this->assertMatchesRegularExpression(
                '/<input[^>]+type="hidden"[^>]+name="' . $name . '"[^>]+value="0"/',
                $html,
                $name . ': the hidden companion is gone, so an unchecked switch would post nothing '
                . 'at all and the NOT NULL column would refuse the insert'
            );

            $checkbox = [];
            $this->assertSame(1, preg_match(
                '/<input[^>]*name="' . $name . '"[^>]*type="checkbox"[^>]*>/',
                $html,
                $checkbox
            ), $name . ': no checkbox for this switch is rendered at all');

            $out[$name] = str_contains($checkbox[0], 'checked') ? '1' : '0';
        }

        return $out;
    }

    // =============================================================================================
    //  What is saved — the cases a markup assertion cannot answer
    // =============================================================================================

    public function test_a_coupon_saved_without_opening_the_section_keeps_the_values_the_flat_grid_saved(): void
    {
        /*
         * THE MERCHANT WHO NEVER OPENS IT. A closed `<details>` submits its controls, so the
         * payload is the one the browser builds from the form AS RENDERED -- the two switches
         * pre-set to `1` by `Form::checkbox(..., 1)` and their hidden `0` companions -- and the
         * stored row has to be what the flat grid stored.
         *
         * THIS IS THE REGRESSION TEST FOR THE WHOLE SLICE, and it is deliberately the first case
         * in the file: every other way of building this section (disabled controls, fields moved
         * out of the form, a JS show/hide that unmounts) fails exactly here and passes everywhere
         * else.
         */
        [$merchant] = $this->entitled(['Manage Coupon', 'Create Coupon']);

        /*
         * THE PAYLOAD IS BUILT FROM THE RENDERED FORM, NOT TYPED HERE, and the difference is the
         * whole case. A hand-written `'sale_items' => '1'` measures this file's belief about what
         * the form posts; a mutation that unchecks the switch in the view then changes nothing and
         * SURVIVES -- measured, which is why the payload is read off the markup. What a browser
         * posts for a checkbox is its value when CHECKED and nothing when not, with the hidden
         * companion underneath, so that is what is reconstructed.
         */
        $form = $this->actingAs($merchant)->get(route('coupon.create'));
        $form->assertOk();

        $payload = $this->couponPayload($this->switchesAsTheFormRendersThem($form->getContent()));

        $response = $this->actingAs($merchant)->from(route('coupon.index'))
            ->post(route('coupon.store'), $payload);

        $response->assertRedirect(route('coupon.index'));
        $this->assertStringContainsString('successfully created',
            (string) $response->getSession()->get('success'),
            'the coupon was not created, so the row read below would be about nothing');

        $row = DB::table('coupons')->where('coupon_name', $payload['coupon_name'])->first();

        $this->assertNotNull($row);
        $this->assertSame(1, (int) $row->sale_items,
            'a value the form pre-sets was lost by collapsing the field it sits in');
        $this->assertSame(1, (int) $row->free_shipping_coupon,
            'a value the form pre-sets was lost by collapsing the field it sits in');
    }

    public function test_the_collapsed_fields_are_still_submitted_and_saved(): void
    {
        [$merchant] = $this->entitled(['Manage Coupon', 'Create Coupon']);

        $payload = $this->couponPayload([
            'minimum_spend' => '50',
            'maximum_spend' => '400',
            'coupon_limit_user' => '3',
            'sale_items' => '0',
            'free_shipping_coupon' => '0',
        ]);

        $this->actingAs($merchant)->from(route('coupon.index'))
            ->post(route('coupon.store'), $payload)
            ->assertRedirect(route('coupon.index'));

        $row = DB::table('coupons')->where('coupon_name', $payload['coupon_name'])->first();

        $this->assertNotNull($row, 'the coupon was refused; the spend rule is driven elsewhere and '
            . 'these three values are inside its accepted range on purpose');
        $this->assertSame(50.0, (float) $row->minimum_spend);
        $this->assertSame(400.0, (float) $row->maximum_spend);
        $this->assertSame(3, (int) $row->coupon_limit_user);
        $this->assertSame(0, (int) $row->sale_items);
        $this->assertSame(0, (int) $row->free_shipping_coupon);
    }

    // =============================================================================================
    //  The sections exist, and hold the right fields
    // =============================================================================================

    /**
     * @return array<string, array{0: string, 1: list<string>, 2: list<string>}>
     */
    public static function surfaces(): array
    {
        return [
            'coupon create' => ['coupon/create', ['minimum_spend', 'maximum_spend', 'coupon_limit_user', 'sale_items', 'free_shipping_coupon'], ['coupon_name', 'discount_amount', 'coupon_limit', 'coupon_expiry_date', 'coupon_limit_x_item', 'applied_product']],
            'coupon edit' => ['coupon/edit', ['minimum_spend', 'maximum_spend', 'coupon_limit_user', 'sale_items', 'free_shipping_coupon'], ['coupon_name', 'discount_amount', 'coupon_limit', 'coupon_expiry_date', 'coupon_limit_x_item', 'applied_product']],
            'loyalty' => ['marketing/loyalty/index', ['min_redeem_points', 'max_order_share', 'coupon_days'], ['enabled', 'points_per_unit', 'point_value']],
            'promotions' => ['marketing/promotions/index', ['scope', 'max_free_units'], ['enabled', 'buy_qty', 'free_qty']],
        ];
    }

    /**
     * THE SLOT, AND NOT THE OPENING TAG -- which is the premise `AdvancedFieldsDisclosureTest`
     * records getting wrong: the opening tag carries `:fields="[...]"`, so every field name is
     * present in the string whether or not a single control is inside the section, and the
     * assertion below could not fail. Blade comments are stripped for the same reason: this file's
     * own prose about `minimum_spend` must not satisfy a search for it.
     */
    private function slotOf(string $view): string
    {
        $src = file_get_contents(base_path('resources/views/' . $view . '.blade.php'));
        $src = preg_replace('/\{\{--.*?--\}\}/s', '', (string) $src);

        $open = strpos($src, '<x-ss.advanced-fields');
        $close = strpos($src, '</x-ss.advanced-fields>');

        $this->assertNotFalse($open, $view . ': the disclosure is not used at all');
        $this->assertNotFalse($close, $view . ': the disclosure is not closed');

        $tagEnd = strpos($src, '>', $open);
        $this->assertNotFalse($tagEnd);
        $this->assertLessThan($close, $tagEnd, $view . ': the opening tag ends after the closing tag');

        $slot = substr($src, $tagEnd + 1, $close - $tagEnd - 1);

        $this->assertStringNotContainsString(':fields', $slot,
            $view . ': the slot still carries the component\'s own :fields list, so the assertions '
            . 'below could be satisfied by it rather than by any real control');

        return $slot;
    }

    /**
     * WHETHER A FIELD IS DECLARED IN THIS SLOT, IN EITHER OF THE TWO SPELLINGS THESE FOUR VIEWS USE.
     *
     * The two marketing forms write plain HTML (`name="scope"`); the two coupon forms are
     * `laravelcollective/html` throughout (`Form::number('minimum_spend', ...)`), so the attribute
     * never appears in the source at all. A `name="..."` census found nothing on the coupon forms
     * and reported the fields as missing from a section they are in -- i.e. the dangerous-spellings
     * failure CLAUDE.md names, arriving on the second surface. Both spellings are enumerated here,
     * and the quoted form is matched WITH its closing quote so `('coupon_limit'` cannot be
     * satisfied by `('coupon_limit_user'`.
     */
    private function slotHasField(string $slot, string $name): bool
    {
        return str_contains($slot, 'name="' . $name . '"')
            || str_contains($slot, "('" . $name . "'")
            || str_contains($slot, "('" . $name . "[]'");
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('surfaces')]
    public function test_the_advanced_fields_are_inside_the_disclosure_and_the_essential_ones_are_outside(
        string $view,
        array $inside,
        array $outside
    ): void {
        $slot = $this->slotOf($view);

        foreach ($inside as $name) {
            $this->assertTrue($this->slotHasField($slot, $name),
                $view . ': ' . $name . ' is not inside the disclosure');
        }

        foreach ($outside as $name) {
            $this->assertFalse($this->slotHasField($slot, $name),
                $view . ': ' . $name . ' was collapsed, and it is either required, type-conditional '
                . 'or the decision the form exists to make');
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('surfaces')]
    public function test_no_required_control_sits_inside_any_disclosure(string $view): void
    {
        /*
         * THE DEAD-SAVE-BUTTON RULE, AND ON THESE FORMS IT IS NOT A GUARD. A `required` control
         * inside a closed `<details>` is hidden from the browser's constraint UI; Chrome refuses
         * the submit and logs an unfocusable-control error, with nothing on the page. The coupon
         * forms post NATIVELY (`<input type="submit">`), so unlike the product editor -- which has
         * no native submit path at all -- the failure would be live for a merchant.
         */
        $slot = $this->slotOf($view);

        $this->assertStringNotContainsString('required', $slot,
            $view . ': a required control is inside the disclosure, which makes the form\'s own '
            . 'submit button do nothing with no message anywhere');
    }

    // =============================================================================================
    //  Advanced WHEN NEEDED — both directions, on all three edit surfaces
    // =============================================================================================

    private function coupon($store, array $overrides = []): Coupon
    {
        $this->seq++;

        $id = DB::table('coupons')->insertGetId(array_merge([
            'coupon_name' => 'Open ' . $this->uniqueFixtureRef() . '-' . $this->seq,
            'coupon_code' => 'OPEN' . strtoupper(substr(md5((string) $this->seq . $this->uniqueFixtureRef()), 0, 10)),
            'coupon_type' => 'flat',
            'discount_amount' => 5,
            'coupon_limit' => 10,
            'coupon_expiry_date' => '2030-01-01',
            'status' => 1,
            'sale_items' => 0,
            'free_shipping_coupon' => 0,
            'store_id' => $store->id,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));

        return Coupon::withoutGlobalScopes()->findOrFail($id);
    }

    public function test_the_coupon_edit_section_is_closed_for_an_ordinary_coupon_and_open_when_a_spend_limit_is_set(): void
    {
        [$merchant, $store] = $this->entitled(['Manage Coupon', 'Edit Coupon']);

        $plain = $this->coupon($store);
        $limited = $this->coupon($store, ['minimum_spend' => 50]);

        $closed = $this->actingAs($merchant)->get(route('coupon.edit', $plain->id));
        $closed->assertOk();

        $this->assertFalse(
            $this->isOpen($this->disclosureIn($closed->getContent(), __('Who can use it, and limits'))),
            'the section is open for a coupon that uses none of it, so "simple by default" is not '
            . 'what a merchant gets'
        );

        $open = $this->actingAs($merchant)->get(route('coupon.edit', $limited->id));
        $open->assertOk();

        $this->assertTrue(
            $this->isOpen($this->disclosureIn($open->getContent(), __('Who can use it, and limits'))),
            'a minimum spend is in force and the control that sets it is out of sight, which is the '
            . 'silent-narrowing failure rather than a tidy form'
        );
    }

    public function test_the_loyalty_section_is_closed_on_the_defaults_and_open_once_a_rule_is_changed(): void
    {
        [$merchant, $store] = $this->entitled(['Manage Loyalty']);

        $closed = $this->actingAs($merchant)->get('/marketing/loyalty');
        $closed->assertOk();

        $this->assertFalse(
            $this->isOpen($this->disclosureIn($closed->getContent(), __('How points may be spent'))),
            'a merchant who has never touched the spending rules is shown them anyway'
        );

        /* THE MERCHANT'S OWN CEILING, saved through the real route rather than written to the
           settings table, so the open state is keyed on what the product actually stores. */
        $this->actingAs($merchant)->post('/marketing/loyalty', [
            'enabled' => '1',
            'points_per_unit' => (string) LoyaltyProgramme::DEFAULT_POINTS_PER_UNIT,
            'point_value' => (string) LoyaltyProgramme::DEFAULT_POINT_VALUE,
            'min_redeem_points' => (string) LoyaltyProgramme::DEFAULT_MIN_REDEEM,
            'max_order_share' => '20',
            'coupon_days' => (string) LoyaltyProgramme::DEFAULT_COUPON_DAYS,
        ])->assertRedirect();

        $this->assertSame(20, LoyaltyProgramme::forStore((int) $store->id)->maxOrderSharePercent,
            'the ceiling was not saved, so the case below would be measuring the default');

        $open = $this->actingAs($merchant)->get('/marketing/loyalty');
        $open->assertOk();

        $this->assertTrue(
            $this->isOpen($this->disclosureIn($open->getContent(), __('How points may be spent'))),
            'the merchant set a 20% ceiling and has to go looking for it'
        );
    }

    public function test_the_promotion_section_is_closed_on_the_defaults_and_open_once_the_scope_is_narrowed(): void
    {
        [$merchant, $store] = $this->entitled(['Manage Promotions']);

        $closed = $this->actingAs($merchant)->get('/marketing/promotions');
        $closed->assertOk();

        $this->assertFalse(
            $this->isOpen($this->disclosureIn($closed->getContent(), __('How the free items are chosen'))),
            'a merchant making "buy two, get one free" is shown the scope and the basket ceiling '
            . 'before they have asked about either'
        );

        $this->actingAs($merchant)->post('/marketing/promotions', [
            'enabled' => '1',
            'buy_qty' => '2',
            'free_qty' => '1',
            'scope' => BogoRule::SCOPE_VARIANT,
            'max_free_units' => (string) BogoRule::DEFAULT_MAX_FREE_UNITS,
        ])->assertRedirect();

        $this->assertSame(BogoRule::SCOPE_VARIANT, BogoRule::forStore((int) $store->id)->scope,
            'the scope was not saved, so the case below would be measuring the default');

        $open = $this->actingAs($merchant)->get('/marketing/promotions');
        $open->assertOk();

        $this->assertTrue(
            $this->isOpen($this->disclosureIn($open->getContent(), __('How the free items are chosen'))),
            'the promotion counts only matching variants and the control that says so is hidden'
        );
    }

    // =============================================================================================
    //  Keyboard, both languages, and the design system
    // =============================================================================================

    public function test_the_control_is_a_native_summary_so_it_is_keyboard_reachable_without_aria(): void
    {
        /*
         * `<summary>` IS A BUTTON TO THE ACCESSIBILITY TREE ALREADY, with its expanded state
         * exposed and Enter and Space bound, which is why this component is a native `<details>`
         * and not the DS's `[data-ss-disclose]` pair. The assertion that matters is the NEGATIVE
         * one: a `<details>` that ALSO carries `aria-expanded` reports its state twice and the two
         * can disagree, so a slice "improving the accessibility" by adding the attribute is the
         * regression this case names.
         */
        [$merchant] = $this->entitled(['Manage Promotions']);

        $html = $this->actingAs($merchant)->get('/marketing/promotions')->getContent();
        $section = $this->disclosureIn($html, __('How the free items are chosen'));

        $this->assertStringContainsString('<summary class="ss-advanced__summary"', $section);
        $this->assertStringNotContainsString('aria-expanded', $section,
            'a native <details> that also carries aria-expanded states its own state twice');
        $this->assertStringNotContainsString('tabindex', $section,
            'a tabindex on a natively focusable control can only move it out of document order');
    }

    public function test_the_section_reads_in_arabic_and_the_page_is_right_to_left(): void
    {
        /*
         * TWO SEPARATE MECHANISMS, and CLAUDE.md records a test that set one and read the other.
         * `dir` comes from the stored `SITE_RTL` setting; the LOCALE is re-resolved by `SetLocate`
         * from `users.language` on every `web` request, so setting the app locale in this body is
         * overwritten before the view renders.
         */
        [$merchant] = $this->entitled(['Manage Promotions']);

        $merchant->language = 'ar';
        $merchant->save();

        \App\Models\Setting::create([
            'name' => 'SITE_RTL',
            'value' => 'on',
            'created_by' => (int) $merchant->id,
            'store_id' => (int) $merchant->current_store,
        ]);

        $html = $this->actingAs(User::find($merchant->id))->get('/marketing/promotions')->getContent();

        $this->assertStringContainsString('dir="rtl"', $html, 'the page did not render right to left');

        $section = $this->disclosureIn($html, trans('How the free items are chosen', [], 'ar'));

        $this->assertStringContainsString(trans('Which items count as the same thing, and your own ceiling on one basket. The usual answers are already set.', [], 'ar'), $section,
            'the section\'s hint is still English for an Arabic merchant');

        /* THE CONTROL'S TITLE IS NOT THE ENGLISH ONE, which a `assertSee` of the Arabic alone
           cannot tell you: a fallback renders BOTH strings on different surfaces. */
        $this->assertStringNotContainsString('How the free items are chosen', $section,
            'the English title is in the Arabic page, so the key has no translation and is falling back');
    }

    public function test_every_disclosure_uses_the_design_systems_own_component_rather_than_a_hand_rolled_one(): void
    {
        /*
         * A SECOND MECHANISM IS THE REAL RISK IN THIS WORK, not a missing one. The list screens
         * already carry a CSS-only checkbox disclosure, the product editor carries this component,
         * and the DS carries `[data-ss-disclose]`. A fourth spelling on a marketing form would be
         * one more thing for the next fix to miss, so the four surfaces are asserted to use the
         * component by name and not a bare `<details>`.
         */
        foreach (array_keys(self::surfaces()) as $label) {
            [$view] = self::surfaces()[$label];

            $src = (string) file_get_contents(base_path('resources/views/' . $view . '.blade.php'));
            $src = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $src);

            $this->assertStringContainsString('<x-ss.advanced-fields', $src, $label);
            $this->assertStringNotContainsString('<details', $src,
                $label . ': a hand-rolled <details> beside the component is a second mechanism');
            $this->assertStringNotContainsString('data-ss-disclose', $src,
                $label . ': the DS button/target pair drops its controls from a native submit');
        }
    }

    public function test_premise_every_view_this_slice_touched_still_compiles(): void
    {
        /*
         * A FIFTH FORM OF THE BLADE COMMENT TRAP, MEASURED BY THIS SLICE, AND THE CHEAPEST POSSIBLE
         * GUARD FOR IT.
         *
         * CLAUDE.md records four ways a Blade comment produces a 500. This slice found another: a
         * COMPONENT TAG compiles wherever it appears, a JavaScript block comment inside `<script>`
         * included. Naming `ss.advanced-fields` in its tag form, inside a `/* *\/` comment in
         * `coupon/partials/spend-rule-guard.blade.php`, opened a real component in the middle of a
         * function and the compiled file ended mid-`if`: *"unexpected end of file, expecting
         * elseif or else or endif"* -- reported against a partial that contains NO Blade directive
         * at all, which is why the message is no help. The guard's own comment now records it.
         *
         * `compileString()` IS THE INSTRUMENT AND `php -l` IS THE ORACLE, because the failure is a
         * PHP parse error in generated code: a render test would also catch it, but only on a
         * screen somebody drives, and this partial is included by two forms whose own cases sit
         * above. Compiling through the APPLICATION's compiler rather than a standalone one is
         * CLAUDE.md's rule -- a bare compiler lacks this project's directives and misleads.
         */
        $views = [
            'coupon/create',
            'coupon/edit',
            'coupon/partials/spend-rule-guard',
            'marketing/loyalty/index',
            'marketing/promotions/index',
        ];

        foreach ($views as $view) {
            $path = base_path('resources/views/' . $view . '.blade.php');
            $this->assertFileExists($path);

            $compiled = \Illuminate\Support\Facades\Blade::compileString((string) file_get_contents($path));

            $tmp = tempnam(sys_get_temp_dir(), 'ss-blade-') . '.php';
            file_put_contents($tmp, $compiled);

            $output = [];
            $status = 0;
            exec('php -l ' . escapeshellarg($tmp) . ' 2>&1', $output, $status);
            @unlink($tmp);

            $this->assertSame(0, $status,
                $view . ': the compiled Blade does not parse -- ' . implode(' ', $output));
        }
    }
}
