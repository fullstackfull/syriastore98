<?php

namespace Tests\Feature\Merchant;

use App\Models\Plan;
use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use App\Support\Settings\PanelSwitchAuthority;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * GAP-289 — A SETTINGS PANEL MAY NOT WRITE A SWITCH ITS SAVER WAS NEVER SHOWN.
 * =================================================================================================
 *
 * THE TWO DEFECTS, BOTH DRIVEN THROUGH THE REAL ENDPOINT RATHER THAN READ.
 *
 *  (1) BRAND. `setting/brand_setting.blade.php` draws Enable Taxes only for the tenant owner, and
 *      `SettingController::BusinessSettings()` wrote `taxes = 'off'` whenever the name was absent
 *      from the post -- which an unchecked `<x-ss.switch>` always is, the component having no
 *      hidden companion. A staff member holding `Manage Setting` who opened Brand to change the
 *      footer text and pressed Save SWITCHED TAXES OFF FOR THE WHOLE STORE. The same shape covered
 *      `SIGNUP`, `display_landing`, `email_verification` and `platform_front_door`, drawn only for
 *      the platform operator.
 *
 *  (2) STOCK. `setting/stock_setting.blade.php` hides BOTH owner-only controls from staff while
 *      `StockSettings()` validated `'notification' => 'required'` for everyone, so the panel
 *      answered "The notification field is required." for every staff save and the two threshold
 *      figures were not stored either -- the refusal returns before the write.
 *
 * WHY THE COUNTERWEIGHTS ARE HALF THIS FILE. Deleting the default would also "fix" (1), and would
 * break the thing the default is for: a handler that writes only what it receives can never turn a
 * switch back OFF, so the row keeps its last value and the principal's second decision is silently
 * discarded. Every case below that asserts an OFF is therefore asserting that the fix did not take
 * the feature with it. `platform_front_door` is the sharpest of them: its own comment in that
 * handler records a measured state in which the operator could make the official site the front
 * door and then not undo it through the product.
 *
 * AND THE SILENT HALF IS NOT THE WHOLE DEFECT. Removing the default leaves the DELIBERATE post --
 * `BusinessSettings()` writes `$request->all()`, so `taxes=off` by hand still landed. Two cases
 * drive that by hand. `StoreSettingsAccess::deniesRestrictedWrite()` cannot cover it: it returns
 * early for anyone holding the Settings permission, which is exactly this principal.
 */
class SettingsPanelWithheldSwitchesTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $merchant;

    private Store $store;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $plan = Plan::create([
            'name' => 'GAP-289 plan ' . $this->uniqueFixtureRef(),
            'price' => 0,
            'duration' => 'Lifetime',
            'max_stores' => 1,
            'max_products' => 10,
            'max_users' => 10,
            'storage_limit' => 100,
            'themes' => '',
            'trial' => 0,
            'trial_days' => 0,
            'enable_tax' => 'on',
        ]);

        $this->merchant = $this->makeMerchant(['plan_id' => $plan->id]);
        $this->store = $this->makeStore($this->merchant);
        $this->merchant->current_store = $this->store->id;
        $this->merchant->save();

        $this->staff = $this->makeStaff($this->merchant, ['current_store' => $this->store->id]);
        $this->grantPermission($this->staff, 'Manage Setting');

        PanelSwitchAuthority::forgetPlans();
    }

    /** The raw table, because `Setting` is `Cachable` and an Eloquent read can serve a pre-write row. */
    private function stored(string $name): ?string
    {
        $row = DB::table('settings')->where('store_id', $this->store->id)->where('name', $name)->orderBy('id', 'desc')->first();

        return $row === null ? null : (string) $row->value;
    }

    private function seedSetting(string $name, string $value): void
    {
        Setting::putForStore($name, $value, $this->store->id, $this->merchant->id);
        (new Setting)->flushCache();
    }

    /** The fields the Brand form posts beside the switches, so a save is a real save and not a validation accident. */
    private function brandBody(array $extra = []): array
    {
        return array_merge([
            'title_text' => 'Store Syria',
            'footer_text' => 'All rights reserved',
            'default_language' => 'en',
        ], $extra);
    }

    // -------------------------------------------------------------- BRAND: the defect

    public function test_a_staff_save_of_the_brand_panel_leaves_the_stores_tax_switch_alone(): void
    {
        $this->seedSetting('taxes', 'on');
        $this->assertSame('on', $this->stored('taxes'), 'premise: the store has taxes on');

        $this->actingAs($this->staff)->post(route('business.settings'), $this->brandBody());

        $this->assertSame(
            'on',
            $this->stored('taxes'),
            'a staff member who saved the footer text must not have switched the store\'s taxes off'
        );
    }

    public function test_a_staff_member_cannot_switch_the_tax_setting_off_by_posting_it_either(): void
    {
        $this->seedSetting('taxes', 'on');

        $this->actingAs($this->staff)->post(route('business.settings'), $this->brandBody(['taxes' => 'off']));

        $this->assertSame(
            'on',
            $this->stored('taxes'),
            'the name the panel withholds must not be writable by hand through that panel'
        );
    }

    public function test_a_staff_save_leaves_every_operator_flag_of_the_brand_panel_alone(): void
    {
        foreach (['SIGNUP' => 'on', 'display_landing' => 'on', 'email_verification' => 'on', 'platform_front_door' => 'platform'] as $name => $value) {
            $this->seedSetting($name, $value);
        }

        $this->actingAs($this->staff)->post(route('business.settings'), $this->brandBody());

        $this->assertSame('on', $this->stored('SIGNUP'));
        $this->assertSame('on', $this->stored('display_landing'));
        $this->assertSame('on', $this->stored('email_verification'));
        $this->assertSame('platform', $this->stored('platform_front_door'));
    }

    public function test_a_merchant_save_of_the_brand_panel_writes_no_operator_flag_at_all(): void
    {
        $this->actingAs($this->merchant)->post(route('business.settings'), $this->brandBody());

        foreach (['SIGNUP', 'display_landing', 'email_verification', 'platform_front_door'] as $name) {
            $this->assertNull(
                $this->stored($name),
                $name . ' is a platform flag whose readers read the operator\'s rows; a merchant\'s save must not create a copy'
            );
        }
    }

    // ------------------------------------------- BRAND: the counterweights -- the default still works

    public function test_the_owner_can_still_switch_the_tax_setting_off(): void
    {
        $this->seedSetting('taxes', 'on');

        $this->actingAs($this->merchant)->post(route('business.settings'), $this->brandBody());

        $this->assertSame(
            'off',
            $this->stored('taxes'),
            'the absent-means-off default is what lets a switch be turned back off; it must survive for the principal who is shown it'
        );
    }

    public function test_the_owner_can_still_switch_the_tax_setting_on(): void
    {
        $this->seedSetting('taxes', 'off');

        $this->actingAs($this->merchant)->post(route('business.settings'), $this->brandBody(['taxes' => 'on']));

        $this->assertSame('on', $this->stored('taxes'));
    }

    public function test_the_operator_can_still_take_the_official_site_back_off_the_front_door(): void
    {
        $operator = $this->makePlatformAdmin();
        $operator->current_store = $this->store->id;
        $operator->save();

        $this->seedSetting('platform_front_door', 'platform');

        $this->actingAs($operator)->post(route('business.settings'), $this->brandBody());

        $this->assertSame(
            'landing',
            $this->stored('platform_front_door'),
            'P03-C-02: without the default the operator could make the official site the front door and never undo it'
        );
    }

    public function test_the_operator_can_still_put_the_official_site_on_the_front_door(): void
    {
        $operator = $this->makePlatformAdmin();
        $operator->current_store = $this->store->id;
        $operator->save();

        $this->actingAs($operator)->post(route('business.settings'), $this->brandBody(['platform_front_door' => 'platform']));

        $this->assertSame('platform', $this->stored('platform_front_door'));
    }

    public function test_an_unrecognised_value_for_a_switch_is_normalised_rather_than_stored(): void
    {
        $this->actingAs($this->merchant)->post(route('business.settings'), $this->brandBody(['taxes' => 'banana']));

        $this->assertSame(
            'on',
            $this->stored('taxes'),
            'every reader compares this row with == \'on\'; a posted value that is not the switch\'s own must not become the stored one'
        );
    }

    public function test_the_rtl_switch_is_shown_to_staff_and_therefore_still_saves_for_them(): void
    {
        $this->seedSetting('SITE_RTL', 'on');

        $this->actingAs($this->staff)->post(route('business.settings'), $this->brandBody());
        $this->assertSame('off', $this->stored('SITE_RTL'), 'a control staff ARE shown must keep working for them');

        $this->actingAs($this->staff)->post(route('business.settings'), $this->brandBody(['SITE_RTL' => 'on']));
        $this->assertSame('on', $this->stored('SITE_RTL'));
    }

    public function test_a_plan_without_the_tax_feature_withholds_the_switch_from_the_owner_too(): void
    {
        $this->seedSetting('taxes', 'on');

        $plan = Plan::find($this->merchant->plan_id);
        $plan->enable_tax = 'off';
        $plan->save();
        $plan->flushCache();
        PanelSwitchAuthority::forgetPlans();

        $this->actingAs($this->merchant)->post(route('business.settings'), $this->brandBody());

        $this->assertSame(
            'on',
            $this->stored('taxes'),
            'the control is not drawn when the plan does not carry the feature, so saving the panel must not rewrite the row'
        );
    }

    public function test_the_brand_save_no_longer_files_the_csrf_token_as_a_setting(): void
    {
        $this->actingAs($this->merchant)->post(route('business.settings'), $this->brandBody(['_token' => 'whatever']));

        $this->assertNull(
            $this->stored('_token'),
            'six other handlers in SettingController drop this and BusinessSettings did not, so every Brand save filed a junk row'
        );
        $this->assertSame('Store Syria', $this->stored('title_text'), 'premise: the save really happened');
    }

    // -------------------------------------------------------------- STOCK

    public function test_a_staff_member_can_save_the_stock_thresholds_at_all(): void
    {
        $response = $this->actingAs($this->staff)->post(route('stock.settings'), [
            'low_stock_threshold' => '7',
            'out_of_stock_threshold' => '2',
        ]);

        $response->assertSessionHas('success');
        $this->assertSame('7', $this->stored('low_stock_threshold'));
        $this->assertSame('2', $this->stored('out_of_stock_threshold'));
    }

    public function test_a_staff_save_of_the_stock_panel_leaves_both_owner_only_settings_alone(): void
    {
        $this->seedSetting('stock_management', 'on');
        $this->seedSetting('notification', json_encode(['enable_low_stock']));

        $this->actingAs($this->staff)->post(route('stock.settings'), [
            'low_stock_threshold' => '7',
            'out_of_stock_threshold' => '2',
            'stock_management' => 'off',
            'notification' => ['enable_out_of_stock'],
        ]);

        $this->assertSame('on', $this->stored('stock_management'));
        $this->assertSame(json_encode(['enable_low_stock']), $this->stored('notification'));
    }

    public function test_the_owner_is_still_refused_when_they_clear_every_notification_box(): void
    {
        $response = $this->actingAs($this->merchant)->post(route('stock.settings'), [
            'low_stock_threshold' => '7',
            'out_of_stock_threshold' => '2',
        ]);

        $response->assertSessionHas('error');
        $this->assertNull(
            $this->stored('low_stock_threshold'),
            'GAP-060 WS5 made this panel refuse rather than guess, and the fieldset hint promises exactly that'
        );
    }

    public function test_the_owner_can_still_save_the_whole_stock_panel(): void
    {
        $response = $this->actingAs($this->merchant)->post(route('stock.settings'), [
            'low_stock_threshold' => '7',
            'out_of_stock_threshold' => '2',
            'stock_management' => 'on',
            'notification' => ['enable_low_stock', 'enable_out_of_stock'],
        ]);

        $response->assertSessionHas('success');
        $this->assertSame('on', $this->stored('stock_management'));
        $this->assertSame(json_encode(['enable_low_stock', 'enable_out_of_stock']), $this->stored('notification'));
        $this->assertSame('7', $this->stored('low_stock_threshold'));
    }

    public function test_the_owner_can_still_switch_stock_management_off(): void
    {
        $this->seedSetting('stock_management', 'on');

        $this->actingAs($this->merchant)->post(route('stock.settings'), [
            'low_stock_threshold' => '7',
            'out_of_stock_threshold' => '2',
            'notification' => ['enable_low_stock'],
        ]);

        $this->assertSame('off', $this->stored('stock_management'));
    }

    // -------------------------------------------------------------- the screen says so

    public function test_the_authority_tells_the_screen_to_explain_a_withheld_switch_to_staff_only(): void
    {
        $this->assertTrue(
            PanelSwitchAuthority::withholdsOwnerSwitches(PanelSwitchAuthority::BRAND, $this->staff),
            'staff of the store are the principal who might expect the control'
        );
        $this->assertTrue(PanelSwitchAuthority::withholdsOwnerSwitches(PanelSwitchAuthority::STOCK, $this->staff));

        $this->assertFalse(
            PanelSwitchAuthority::withholdsOwnerSwitches(PanelSwitchAuthority::BRAND, $this->merchant),
            'the owner holds every owner-only switch, so there is nothing to explain'
        );
        $this->assertFalse(
            PanelSwitchAuthority::withholdsOwnerSwitches(PanelSwitchAuthority::BRAND, $this->makePlatformAdmin()),
            'the four platform flags are withheld from every merchant and a note about them would advertise controls nobody will hold'
        );

        $stranger = $this->makeMerchant();
        $this->assertFalse(
            PanelSwitchAuthority::withholdsOwnerSwitches(PanelSwitchAuthority::BRAND, $stranger),
            'fails closed: somebody the panel does not admit is told nothing'
        );
    }

    /**
     * THE SCREEN, NOT THE AUTHORITY. `setting.form` is the real tab loader, so this renders the panel the
     * merchant and the staff member actually get. Both languages, because a note nobody can read is not a
     * note -- and the Arabic leg is asserted to BE Arabic rather than merely to differ, which is the way a
     * missing translation key passes a "the two renders differ" test.
     */
    public function test_the_brand_panel_tells_staff_whose_the_withheld_switches_are_in_both_languages(): void
    {
        $english = __('Some switches on this panel belong to the store owner and are not shown to you. Saving this panel leaves them exactly as they are.');

        $staffView = $this->renderPanel($this->staff, 'brand_setting');
        $this->assertStringContainsString($english, $staffView);
        $this->assertStringNotContainsString('name="taxes"', $staffView, 'premise: the control really is withheld, so the note is not decoration');

        $ownerView = $this->renderPanel($this->merchant, 'brand_setting');
        $this->assertStringNotContainsString($english, $ownerView, 'the owner holds every owner-only switch, so there is nothing to explain');
        $this->assertStringContainsString('name="taxes"', $ownerView, 'premise: the owner really is shown it');

        $arabic = trans('Some switches on this panel belong to the store owner and are not shown to you. Saving this panel leaves them exactly as they are.', [], 'ar');
        $this->assertNotSame($english, $arabic, 'the Arabic key is missing from resources/lang/ar.json');
        $this->assertMatchesRegularExpression('/\p{Arabic}/u', $arabic);
        $this->assertStringContainsString(
            $arabic,
            $this->renderPanel($this->staff, 'brand_setting', 'ar'),
            'a note nobody can read is not a note'
        );
    }

    public function test_the_stock_panel_tells_staff_whose_the_withheld_switches_are(): void
    {
        $english = __('Stock management and the stock notifications belong to the store owner and are not shown to you. Saving this panel leaves them exactly as they are.');

        $staffView = $this->renderPanel($this->staff, 'stock_setting');
        $this->assertStringContainsString($english, $staffView);
        $this->assertStringNotContainsString('name="stock_management"', $staffView);
        $this->assertStringNotContainsString('name="notification[]"', $staffView);
        $this->assertStringContainsString('name="low_stock_threshold"', $staffView, 'premise: staff still get the panel they CAN save');

        $ownerView = $this->renderPanel($this->merchant, 'stock_setting');
        $this->assertStringNotContainsString($english, $ownerView);
        $this->assertStringContainsString('name="stock_management"', $ownerView);
        $this->assertStringContainsString('name="notification[]"', $ownerView);

        $arabic = trans('Stock management and the stock notifications belong to the store owner and are not shown to you. Saving this panel leaves them exactly as they are.', [], 'ar');
        $this->assertNotSame($english, $arabic);
        $this->assertMatchesRegularExpression('/\p{Arabic}/u', $arabic);
        $this->assertStringContainsString($arabic, $this->renderPanel($this->staff, 'stock_setting', 'ar'));
    }

    /**
     * `app()->setLocale()` in the test body does NOT reach the render: `SetLocate` runs on the whole `web` group and resolves the
     * locale again from `Session('LANGUAGE')`, the cookie, then `users.language`. Setting the locale here and asserting on the
     * response was a measured false negative -- the page came back in English. The session key is the product's own first rung.
     */
    private function renderPanel(User $principal, string $tab, string $locale = 'en'): string
    {
        $response = $this->actingAs($principal)
            ->withSession(['LANGUAGE' => $locale])
            ->post(route('setting.form'), ['tab_type' => $tab]);
        $response->assertOk();

        $body = $response->getContent();
        $decoded = json_decode($body, true);

        return is_array($decoded) ? implode(' ', array_map('strval', \Illuminate\Support\Arr::flatten($decoded))) : (string) $body;
    }

    public function test_the_authority_refuses_an_undeclared_field_and_a_missing_principal(): void
    {
        $this->assertFalse(PanelSwitchAuthority::shows(PanelSwitchAuthority::BRAND, 'no_such_switch', $this->merchant));
        $this->assertFalse(PanelSwitchAuthority::shows('no_such_panel', 'taxes', $this->merchant));
        $this->assertFalse(PanelSwitchAuthority::shows(PanelSwitchAuthority::BRAND, 'taxes', null));
    }
}
