<?php

namespace Tests\Feature\Merchant;

use App\Models\Product;
use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use App\Services\StoreSettingsAccess;
use App\Support\Commerce\DiscountStackPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\SecurityTestCase;

/**
 * THE MERCHANT CAN REACH THE DISCOUNT RULE. `PRICE-004` / `PRICE-005` / owner ruling `J18`.
 * ==========================================================================================
 *
 * `DiscountStackPolicy` decides whether a second discount applies to a line. Owner ruling `J18`
 * authorises stacking *"**only** where explicitly authorized by merchant configuration"* — so
 * without a panel the rule would be a capability no merchant can exercise, which §5 of this
 * lane's brief does not count as delivered. This drives the real screen and the real writer.
 *
 * FOUR THINGS, in the order they can go wrong:
 *
 *   1. the tab RENDERS, with both options and the consequence stated;
 *   2. the writer STORES one of the two declared values, and refuses anything else;
 *   3. the writer REFUSES a user without `Manage Setting` — `P1-SEC-27`/`P1-SEC-30` were both a
 *      settings tab whose POST target had no check, reachable by URL while the menu hid it;
 *   4. the stored value then CHANGES THE CHARGE, measured through `Product::ProductPrice()`.
 *      Without (4) the other three prove a form, not a rule.
 *
 * @see \App\Http\Controllers\DiscountStackSettingController
 * @see \Tests\Feature\Commerce\DiscountStackRuleTest  the rule's own arithmetic, both modes
 */
final class DiscountStackSettingTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $merchant;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        [$merchant, $store] = $this->makeTenant();
        $this->merchant = $merchant;
        $this->store = $store;

        Cache::flush();
    }

    /*
    |--------------------------------------------------------------------------
    | 1. THE PANEL RENDERS
    |--------------------------------------------------------------------------
    */

    public function test_the_discount_rules_tab_renders_with_both_options(): void
    {
        $content = $this->panel();

        foreach ([
            'name="discount_stacking"',
            'value="' . DiscountStackPolicy::STACK_ALL . '"',
            'value="' . DiscountStackPolicy::HIGHEST_PRIORITY_ONLY . '"',
        ] as $needle) {
            $this->assertStringContainsString($needle, $content, sprintf(
                'the panel does not offer `%s`, so a merchant cannot configure the rule.', $needle
            ));
        }

        /* THE GROUP IS A FIELDSET WITH A LEGEND, not a label naming a pair. */
        $this->assertStringContainsString('<fieldset', $content);
        $this->assertStringContainsString('<legend', $content);

        /* AND THE CONSEQUENCE IS STATED. A merchant must not have to measure it themselves. */
        $this->assertStringContainsString('what shoppers are charged', $content,
            'the panel does not tell the merchant that this changes what shoppers pay. The rule '
            . 'raises the charge for a line carrying two discounts, so saying so is part of the '
            . 'control, not decoration.');
    }

    /** The shipped default is pre-selected for a store that has never saved the setting. */
    public function test_the_default_option_is_preselected_for_a_store_with_no_row(): void
    {
        $content = $this->panel();

        $stackAll = strpos($content, 'value="' . DiscountStackPolicy::STACK_ALL . '"');
        $this->assertNotFalse($stackAll, 'premise: the default option is on the panel.');

        /* `@checked()` renders the bare attribute `checked` inside the input it governs. */
        $input = substr($content, strrpos(substr($content, 0, $stackAll), '<input'),
            strpos($content, '>', $stackAll) - strrpos(substr($content, 0, $stackAll), '<input'));

        $this->assertStringContainsString('checked', $input,
            'the panel rendered with neither radio selected, so a merchant who presses Save '
            . 'without touching anything gets a refusal for a value they never chose.');
    }

    /** An unreadable stored value still renders the default selected rather than nothing. */
    public function test_an_unrecognised_stored_value_renders_the_default_selected(): void
    {
        $this->storeMode('one_discount_only_please');

        $content = $this->panel();

        $this->assertStringContainsString('value="' . DiscountStackPolicy::STACK_ALL . '"', $content);
        $this->assertStringContainsString('checked', $content,
            'a store whose settings row holds an unrecognised value rendered with no option '
            . 'selected. The engine falls back to stacking for that row, so the screen must show '
            . 'the same answer the charge uses.');
    }

    /*
    |--------------------------------------------------------------------------
    | 2. THE WRITER
    |--------------------------------------------------------------------------
    */

    #[DataProvider('modes')]
    public function test_the_writer_stores_either_declared_mode(string $mode): void
    {
        $response = $this->actingAs(User::find($this->merchant->id))
            ->post(route('discount.settings'), ['discount_stacking' => $mode]);

        $response->assertSessionHas('success');

        $this->assertSame($mode, $this->storedMode(),
            'the merchant saved a rule and the store did not keep it.');
        $this->assertSame($mode, DiscountStackPolicy::modeFor($this->store->id),
            'the row was written but the ENGINE still reads the old mode, which is the Cachable '
            . 'stale-read hazard CLAUDE.md records: a merchant would see their own change not '
            . 'take effect.');
    }

    /** @return list<array{0: string}> */
    public static function modes(): array
    {
        return [[DiscountStackPolicy::STACK_ALL], [DiscountStackPolicy::HIGHEST_PRIORITY_ONLY]];
    }

    /**
     * ANYTHING ELSE IS REFUSED, AND THE REFUSAL NAMES THE FIELD.
     *
     * `modeFor()` would fall back to `STACK_ALL` for an unknown value, so accepting one here
     * would store a rule the engine silently ignores — the merchant believes a rule is on when it
     * is off. The refusal is keyed on the REASON, not on the status: a redirect is also what a
     * missing row gives (`CLAUDE.md` §1).
     */
    #[DataProvider('refusedValues')]
    public function test_the_writer_refuses_any_other_value(mixed $value): void
    {
        $payload = $value === null ? [] : ['discount_stacking' => $value];

        $response = $this->actingAs(User::find($this->merchant->id))
            ->post(route('discount.settings'), $payload);

        $response->assertSessionHas('error');
        $response->assertSessionMissing('success');

        $this->assertNull($this->storedMode(),
            'an unrecognised rule was stored. The engine does not act on it, so the panel would '
            . 'be showing the merchant a rule that is not in force.');
    }

    /** @return list<array{0: mixed}> */
    public static function refusedValues(): array
    {
        return [[null], [''], ['   '], ['stack_none'], ['HIGHEST_PRIORITY_ONLY'], ['1'], ['off']];
    }

    /*
    |--------------------------------------------------------------------------
    | 3. THE GATE
    |--------------------------------------------------------------------------
    */

    /**
     * A STAFF MEMBER WITHOUT `Manage Setting` IS REFUSED BY THE HANDLER, NOT BY THE MENU.
     *
     * The tab is hidden from them, and that is not a control: `P1-SEC-27` and `P1-SEC-30` were
     * each a settings POST target with no check at all, reached by URL.
     */
    public function test_a_staff_member_without_the_permission_cannot_set_the_rule(): void
    {
        $staff = $this->makeStaff($this->merchant);

        $response = $this->actingAs(User::find($staff->id))
            ->post(route('discount.settings'), [
                'discount_stacking' => DiscountStackPolicy::HIGHEST_PRIORITY_ONLY,
            ]);

        /*
         * THE REASON, NOT THE FLASH. This asserted `assertSessionHas('error')` alone, which BOTH
         * of the handler's refusal branches satisfy -- the gate, and the "no store resolved" arm
         * below it -- so a mutant that removed the gate entirely would still be refused, for the
         * wrong reason, by whichever branch happened to fire. Naming the message says which rule
         * answered. (`__()` on the expected value and not a literal: `CLAUDE.md` records the
         * NEIGHBOURING key `'Permission denied'`, without the stop, being remapped by
         * `resources/lang/en.json` to a trailing-space variant. This key maps to itself today, so
         * the two forms agree -- which is exactly why a literal would be a comparison against the
         * source rather than against the screen, and would go on passing after the mapping moved.)
         */
        $response->assertSessionHas('error', __('Permission denied.'));
        $response->assertSessionMissing('success');

        $this->assertNull($this->storedMode(),
            'a staff member without `Manage Setting` changed what every shopper of this store is '
            . 'charged.');

        /* AND THE REFUSAL IS NOT A 401: the shipped app force-logs-out on one. */
        $this->assertNotSame(401, $response->getStatusCode());
    }

    /**
     * AND THE SETTING IS NOT WRITABLE THROUGH A DIFFERENT SETTINGS SCREEN. `P1-SEC-27`.
     *
     * The gate above is on `DiscountStackSettingController` alone. Three pre-existing handlers --
     * `AppSettingController::seoSettings`, `::shippingLabelSettings` and `::ThemeSettings` -- end
     * in `foreach ($post as $key => $data) { ...updateOrCreate(['name' => $key, 'store_id' =>
     * getCurrentStore()], ...) }`, so they write EVERY posted name into this store's `settings`
     * behind the WEAKER `Manage Store Setting` permission. The name of a money rule is therefore
     * only as protected as the weakest handler that will write it by name, which is what
     * `App\Services\StoreSettingsAccess`'s restricted list exists to settle -- and
     * `discount_stacking` was missing from it.
     *
     * The door is driven for real, with the form's own fields beside the attack, because
     * `seoSettings` builds a `$validator` and never calls `fails()`: the field list is not an
     * obstacle, so a test that relied on one would prove nothing.
     */
    public function test_the_rule_cannot_be_written_through_the_store_setting_screen(): void
    {
        $staff = $this->makeStaff($this->merchant);
        $this->grantPermission($staff, 'Manage Store Setting');

        $response = $this->actingAs(User::find($staff->id))->post('/seo-setting', [
            'google_analytic' => 'g', 'fbpixel_code' => 'f', 'metakeyword' => 'k', 'metadesc' => 'd',
            DiscountStackPolicy::SETTING => DiscountStackPolicy::HIGHEST_PRIORITY_ONLY,
        ]);

        $response->assertSessionHas('error', __('Permission denied.'));

        $this->assertNull($this->storedMode(),
            'a staff member holding only `Manage Store Setting` wrote the discount rule by name '
            . 'through /seo-setting, so every double-discounted line in this store is now charged '
            . 'MORE and the gate on the rule\'s own screen decided nothing.');

        Cache::flush();

        $this->assertSame(DiscountStackPolicy::STACK_ALL, DiscountStackPolicy::modeFor($this->store->id),
            'the engine reads the rule this post tried to write.');
    }

    /**
     * AND THE REFUSAL DOES NOT MAKE THE SCREEN UNUSABLE. `StoreSettingsAccess::refusesRestrictedPost()`
     * refuses a CHANGE and silently DROPS an unchanged resubmission, so a merchant who has set the
     * rule and then edits an SEO field is not refused -- and the resubmitted value is not written
     * a second time either (those handlers key their rows by the writing user, and a second row
     * owned by the staff member is what every newest-row reader would then prefer).
     */
    public function test_resubmitting_the_stored_rule_unchanged_neither_refuses_the_screen_nor_duplicates_the_row(): void
    {
        $this->storeMode(DiscountStackPolicy::HIGHEST_PRIORITY_ONLY);

        $staff = $this->makeStaff($this->merchant);
        $this->grantPermission($staff, 'Manage Store Setting');

        $response = $this->actingAs(User::find($staff->id))->post('/seo-setting', [
            'google_analytic' => 'g', 'fbpixel_code' => 'f', 'metakeyword' => 'k', 'metadesc' => 'd',
            DiscountStackPolicy::SETTING => DiscountStackPolicy::HIGHEST_PRIORITY_ONLY,
        ]);

        $response->assertSessionMissing('error');

        $this->assertSame('g', (string) DB::table('settings')->where('store_id', $this->store->id)
            ->where('name', 'google_analytic')->value('value'),
            'the screen refused an honest edit because the form also resubmitted the stored rule.');

        $this->assertSame(1, DB::table('settings')->where('store_id', $this->store->id)
            ->where('name', DiscountStackPolicy::SETTING)->count(),
            'the resubmitted rule was written again, inserting a second row for the same name in '
            . 'the same store.');
    }

    /**
     * AND THE SAME STAFF MEMBER WITH THE PERMISSION SUCCEEDS -- the positive control for the
     * refusal above.
     *
     * `CLAUDE.md` records that a flash cannot name which middleware or branch refused; what can
     * is the same principal, route and payload succeeding once the one thing under test changes.
     * Without it, "refused" above is consistent with staff being unable to reach this route at
     * all for some other reason.
     */
    public function test_a_staff_member_holding_manage_setting_can_set_the_rule(): void
    {
        $staff = $this->makeStaff($this->merchant);
        $this->grantPermission($staff, StoreSettingsAccess::PERMISSION);

        $this->actingAs(User::find($staff->id))
            ->post(route('discount.settings'), [
                'discount_stacking' => DiscountStackPolicy::HIGHEST_PRIORITY_ONLY,
            ])
            ->assertSessionHas('success');

        $this->assertSame(DiscountStackPolicy::HIGHEST_PRIORITY_ONLY, $this->storedMode(),
            'a staff member who holds `Manage Setting` could not save the rule, so the refusal '
            . 'above is not the permission deciding anything.');
    }

    /** And a signed-out visitor does not reach it at all. */
    public function test_a_signed_out_visitor_cannot_set_the_rule(): void
    {
        $response = $this->post(route('discount.settings'), [
            'discount_stacking' => DiscountStackPolicy::HIGHEST_PRIORITY_ONLY,
        ]);

        $this->assertNotSame(200, $response->getStatusCode());
        $this->assertNull($this->storedMode());
    }

    /*
    |--------------------------------------------------------------------------
    | 4. AND IT CHANGES THE CHARGE
    |--------------------------------------------------------------------------
    */

    /**
     * THE WHOLE POINT, END TO END: the merchant saves the rule on the real screen and the real
     * engine then charges 90.00 for the basket it charged 72.00 for.
     *
     * Both figures are asserted in one case deliberately. A case that only pinned 90.00 would
     * pass if the engine had always charged it, and a case that only pinned 72.00 would pass if
     * the setting did nothing. The pair is the measurement.
     */
    public function test_saving_the_rule_changes_what_the_engine_charges(): void
    {
        $product = $this->catalogue();
        $this->flashSale($product);

        $this->assertSame(72.00, $this->charged($product),
            'premise: before the merchant changes anything, the two discounts compound. Without '
            . 'this the figure below says nothing.');

        $this->actingAs(User::find($this->merchant->id))
            ->post(route('discount.settings'), [
                'discount_stacking' => DiscountStackPolicy::HIGHEST_PRIORITY_ONLY,
            ])->assertSessionHas('success');

        $this->assertSame(90.00, $this->charged($product),
            'the merchant saved the rule and the engine went on compounding the flash sale onto '
            . 'the sale price, so the panel is a form with nothing behind it.');

        /* AND BACK AGAIN, so the control is reversible and the default is restorable. */
        $this->actingAs(User::find($this->merchant->id))
            ->post(route('discount.settings'), [
                'discount_stacking' => DiscountStackPolicy::STACK_ALL,
            ])->assertSessionHas('success');

        $this->assertSame(72.00, $this->charged($product),
            'the merchant could not get back to the behaviour they started with.');
    }

    /** One merchant's rule does not reach another merchant's charge. */
    public function test_the_rule_is_per_store(): void
    {
        $mine = $this->catalogue();
        $this->flashSale($mine);

        [$otherMerchant, $otherStore] = $this->makeTenant();
        $theirs = $this->catalogue($otherStore, $otherMerchant);
        $this->flashSale($theirs, $otherStore);

        $this->actingAs(User::find($this->merchant->id))
            ->post(route('discount.settings'), [
                'discount_stacking' => DiscountStackPolicy::HIGHEST_PRIORITY_ONLY,
            ])->assertSessionHas('success');

        $this->assertSame(90.00, $this->charged($mine));
        $this->assertSame(
            72.00,
            $this->charged($theirs, $otherStore),
            'one merchant\'s discount rule changed another merchant\'s prices. `Setting` carries '
            . 'no effective global scope (CLAUDE.md §1), so the store predicate is the whole of '
            . 'the isolation here.'
        );
    }

    /**
     * AN ARABIC MERCHANT MUST READ THE REFUSAL IN ARABIC, AND ONE OF THIS HANDLER\'S FOUR DID NOT.
     *
     * `__()` falls back to its own key, so a sentence missing from BOTH language files renders
     * perfectly in English and silently ships raw English to an Arabic merchant. It is invisible
     * to `TranslationFileIntegrityTest`, which compares `ar.json` AGAINST `en.json` and therefore
     * passes on a key absent from both -- the blind spot
     * `Tests\Unit\Localisation\RefusalReasonsAreTranslatedTest` was written for, and which that
     * test only covers for the one class named in its `SOURCES`. Found by an independent review,
     * 2026-12-05; the coordinator hit the identical defect the same day on a different label.
     *
     * THE CONTROL IS WHY THIS CASE PROVES A TRANSLATION AND NOT A LANGUAGE SWITCH. The same
     * handler\'s permission refusal is already in both files, so it is driven first through the
     * same door with the same session language: if the switch were inert, the control would come
     * back English and say so, and the real assertion below could not be read as a missing key.
     */
    public function test_an_arabic_merchant_reads_the_no_store_refusal_in_arabic(): void
    {
        $english = 'No store is selected, so this setting cannot be saved.';
        $payload = ['discount_stacking' => DiscountStackPolicy::HIGHEST_PRIORITY_ONLY];

        /* CONTROL: a refusal from this same handler that IS translated. */
        $staff = $this->makeStaff($this->merchant);
        $control = $this->actingAs(User::find($staff->id))
            ->withSession(['LANGUAGE' => 'ar'])
            ->post(route('discount.settings'), $payload);

        $this->assertMatchesRegularExpression('/\p{Arabic}/u', (string) session('error'), sprintf(
            'premise: the language switch did not reach this handler at all -- the permission '
            . 'refusal, which IS in ar.json, came back as "%s". Until that is fixed the assertion '
            . 'below cannot distinguish a missing key from an inert switch.', (string) session('error')
        ));
        $this->assertNotSame(401, $control->getStatusCode());

        /*
         * THE PRINCIPAL IS STAFF WITH `Manage Setting` AND NO STORE, AND IT IS NOT THE OPERATOR.
         * The operator looks like the obvious fit and is the wrong one: `getCurrentStore()`
         * RETURNS 1 for a `super admin` with no `current_store` -- a hard-coded default store --
         * so they never reach this branch at all. Measured here, 2026-12-05: the first draft of
         * this case drove the operator and failed on its own English premise with a null flash.
         * Staff resolve no store honestly: `current_store` null, `type` not `super admin`, and no
         * `stores` row created by them, so the helper's last arm answers null.
         */
        $homeless = $this->makeStaff($this->merchant, ['current_store' => null]);
        $this->grantPermission($homeless, StoreSettingsAccess::PERMISSION);

        /* PREMISE: in English this is the branch that answers -- so the Arabic run below is the
           same branch in another language, not a different refusal. */
        $this->actingAs(User::find($homeless->id))
            ->withSession(['LANGUAGE' => 'en'])
            ->post(route('discount.settings'), $payload)
            ->assertSessionHas('error', $english);

        $response = $this->actingAs(User::find($homeless->id))
            ->withSession(['LANGUAGE' => 'ar'])
            ->post(route('discount.settings'), $payload);

        $flash = (string) session('error');

        $this->assertNotSame($english, $flash,
            'an Arabic merchant is shown the raw English refusal: the sentence is in neither '
            . 'resources/lang/en.json nor ar.json, so __() fell back to its own key.');
        $this->assertMatchesRegularExpression('/\p{Arabic}/u', $flash, sprintf(
            'the refusal an Arabic merchant reads contains no Arabic at all: "%s"', $flash
        ));
        $this->assertNotSame(401, $response->getStatusCode());
    }

    /*
    |--------------------------------------------------------------------------
    | FIXTURE
    |--------------------------------------------------------------------------
    */

    private function panel(): string
    {
        $response = $this->actingAs(User::find($this->merchant->id))
            ->post('/setting-form', ['tab_type' => 'discount_setting']);

        $this->assertSame(200, $response->getStatusCode(),
            'the discount tab did not render, so every assertion about it is vacuous.');

        $json = json_decode($response->getContent(), true);

        $this->assertTrue((bool) ($json['is_success'] ?? false),
            'the discount panel came back as a refusal: ' . ($json['msg'] ?? ''));

        $content = (string) ($json['data']['content'] ?? '');
        $this->assertNotSame('', $content, 'the discount panel rendered empty.');

        return $content;
    }

    private function charged(Product $product, ?Store $store = null): float
    {
        $store ??= $this->store;

        Cache::flush();

        return round((float) Product::ProductPrice($store->slug, $product->id), 2);
    }

    private function catalogue(?Store $store = null, ?User $owner = null): Product
    {
        $store ??= $this->store;
        $owner ??= $this->merchant;

        $product = new Product();
        $product->forceFill([
            'name' => 'Widget ' . $this->uniqueFixtureRef(),
            'slug' => 'widget-' . strtolower($this->uniqueFixtureRef()),
            'price' => 100.00,
            'sale_price' => 80.00,
            'product_stock' => 50,
            'track_stock' => 0,
            'variant_product' => 0,
            'store_id' => $store->id,
            'created_by' => $owner->id,
        ])->save();

        return $product;
    }

    private function flashSale(Product $product, ?Store $store = null): void
    {
        $store ??= $this->store;

        DB::table('flash_sales')->insert([
            'name' => 'Campaign ' . $this->uniqueFixtureRef(),
            'start_date' => now()->subDay()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'start_time' => '00:00:00',
            'end_time' => '23:59:00',
            'sale_product' => json_encode([$product->id]),
            'discount_type' => 'percentage',
            'discount_amount' => 10,
            'is_active' => 1,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Cache::flush();
    }

    /** The stored value, read past the global scope and past the cache. */
    private function storedMode(): ?string
    {
        $value = DB::table('settings')
            ->where('store_id', $this->store->id)
            ->where('name', DiscountStackPolicy::SETTING)
            ->value('value');

        return $value === null ? null : (string) $value;
    }

    private function storeMode(string $value): void
    {
        $setting = new Setting();
        $setting->forceFill([
            'name' => DiscountStackPolicy::SETTING,
            'value' => $value,
            'store_id' => $this->store->id,
            'created_by' => $this->merchant->id,
        ])->save();

        Cache::flush();
    }
}
