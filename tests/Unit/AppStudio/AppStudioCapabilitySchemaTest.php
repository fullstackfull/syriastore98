<?php

namespace Tests\Unit\AppStudio;

use App\Services\AppStudio\AppStudioCapabilitySchema;
use PHPUnit\Framework\TestCase;

/**
 * Phase 07 App Builder (AB-04 v5) — the pure capability-menu composer.
 *
 * It takes the operator-declared template menu and the merchant's saved choices and returns one entry
 * per declared capability, with `selected` resolved. It invents no capability, pins a locked one to its
 * default, and tolerates a malformed registry entry.
 */
class AppStudioCapabilitySchemaTest extends TestCase
{
    private function menu(): array
    {
        return [
            ['key' => 'push_notifications', 'default' => true, 'locked' => false, 'label_en' => 'Push', 'label_ar' => 'الإشعارات'],
            ['key' => 'wishlist', 'default' => false, 'locked' => false, 'label_en' => 'Wishlist', 'label_ar' => 'المفضلة'],
            ['key' => 'catalogue', 'default' => true, 'locked' => true, 'label_en' => 'Catalogue', 'label_ar' => 'الكتالوج'],
        ];
    }

    public function test_an_empty_menu_yields_no_capabilities(): void
    {
        $this->assertSame([], (new AppStudioCapabilitySchema())->compose([], ['wishlist' => true]));
    }

    public function test_with_no_choices_each_capability_takes_its_default(): void
    {
        $out = (new AppStudioCapabilitySchema())->compose($this->menu(), []);

        $this->assertCount(3, $out);
        $byKey = collect($out)->keyBy('key');
        $this->assertTrue($byKey['push_notifications']['selected']);
        $this->assertFalse($byKey['wishlist']['selected']);
        $this->assertTrue($byKey['catalogue']['selected']);
    }

    public function test_a_merchant_choice_overrides_the_default_for_an_unlocked_capability(): void
    {
        $out = (new AppStudioCapabilitySchema())->compose($this->menu(), [
            'push_notifications' => false,
            'wishlist' => true,
        ]);
        $byKey = collect($out)->keyBy('key');

        $this->assertFalse($byKey['push_notifications']['selected'], 'merchant turned it off');
        $this->assertTrue($byKey['wishlist']['selected'], 'merchant turned it on');
    }

    public function test_a_locked_capability_ignores_the_merchant_choice_and_stays_at_its_default(): void
    {
        $out = (new AppStudioCapabilitySchema())->compose($this->menu(), ['catalogue' => false]);
        $byKey = collect($out)->keyBy('key');

        $this->assertTrue($byKey['catalogue']['locked']);
        $this->assertTrue($byKey['catalogue']['selected'], 'a locked capability stays at its default');
    }

    public function test_a_non_boolean_choice_falls_back_to_the_default(): void
    {
        $out = (new AppStudioCapabilitySchema())->compose($this->menu(), ['wishlist' => 'yes']);
        $byKey = collect($out)->keyBy('key');

        $this->assertFalse($byKey['wishlist']['selected'], 'a non-boolean choice is ignored');
    }

    public function test_a_malformed_menu_entry_is_skipped(): void
    {
        $out = (new AppStudioCapabilitySchema())->compose([
            'not-an-array',
            ['no_key' => true],
            ['key' => '', 'default' => true],
            ['key' => 'ok', 'default' => true],
        ], []);

        $this->assertCount(1, $out);
        $this->assertSame('ok', $out[0]['key']);
    }

    public function test_labels_fall_back_to_the_key_when_absent(): void
    {
        $out = (new AppStudioCapabilitySchema())->compose([['key' => 'reviews', 'default' => true]], []);

        $this->assertSame('reviews', $out[0]['label_en']);
        $this->assertSame('reviews', $out[0]['label_ar']);
    }

    public function test_an_entry_carries_only_key_labels_default_locked_selected(): void
    {
        $out = (new AppStudioCapabilitySchema())->compose($this->menu(), []);

        $this->assertSame(
            ['key', 'label_en', 'label_ar', 'default', 'locked', 'selected'],
            array_keys($out[0]),
        );
    }
}
