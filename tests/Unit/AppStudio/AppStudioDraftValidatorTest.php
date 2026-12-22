<?php

namespace Tests\Unit\AppStudio;

use App\Models\AppStudioAsset;
use App\Services\AppStudio\AppStudioDraftValidator;
use PHPUnit\Framework\TestCase;

/**
 * Phase 07 App Builder (Amendment 04, AB-04) — the SIMULATED draft validator (design §4.1). Generic
 * configuration-completeness only: a required field present, a colour is a hex, a consistent platform
 * set. `error` blocks the simulated pass; `warning`/`info` do not. It is NOT the generator `--check` and
 * carries no business rule.
 */
final class AppStudioDraftValidatorTest extends TestCase
{
    private function validate(array $form, array $kinds = []): array
    {
        return (new AppStudioDraftValidator())->validate($form, $kinds);
    }

    /** @return array<int,string> the issue codes */
    private function codes(array $result): array
    {
        return array_map(fn ($i) => $i['code'], $result['issues']);
    }

    public function test_a_complete_config_with_an_icon_passes(): void
    {
        $result = $this->validate(
            ['app_name' => 'Acme', 'primary_color' => '#0A7CFF', 'short_description' => 'A fine shop'],
            [AppStudioAsset::KIND_IMAGE],
        );

        $this->assertTrue($result['ok']);
        $this->assertSame([], $result['issues']);
    }

    public function test_a_missing_app_name_is_a_blocking_error(): void
    {
        $result = $this->validate(['app_name' => '   '], [AppStudioAsset::KIND_IMAGE]);

        $this->assertFalse($result['ok']);
        $this->assertContains('app_name_required', $this->codes($result));
    }

    public function test_an_invalid_hex_colour_is_a_blocking_error(): void
    {
        $result = $this->validate(['app_name' => 'Acme', 'primary_color' => 'blue'], [AppStudioAsset::KIND_IMAGE]);

        $this->assertFalse($result['ok']);
        $this->assertContains('primary_color_invalid', $this->codes($result));
    }

    public function test_a_valid_hex_with_or_without_hash_passes(): void
    {
        $this->assertTrue($this->validate(['app_name' => 'A', 'primary_color' => '0A7CFF'], [AppStudioAsset::KIND_IMAGE])['ok']);
        $this->assertTrue($this->validate(['app_name' => 'A', 'primary_color' => '#0a7cff'], [AppStudioAsset::KIND_IMAGE])['ok']);
    }

    public function test_no_icon_is_a_non_blocking_warning(): void
    {
        $result = $this->validate(['app_name' => 'Acme'], []);

        $this->assertTrue($result['ok'], 'a missing icon warns but does not block the simulated pass.');
        $this->assertContains('no_app_icon', $this->codes($result));
        $this->assertSame('warning', $result['issues'][array_search('no_app_icon', $this->codes($result), true)]['severity']);
    }

    public function test_one_firebase_platform_is_an_info_heads_up(): void
    {
        $result = $this->validate(['app_name' => 'Acme'], [AppStudioAsset::KIND_IMAGE, AppStudioAsset::KIND_FIREBASE_ANDROID]);

        $this->assertTrue($result['ok']);
        $this->assertContains('firebase_one_platform', $this->codes($result));

        // Both platforms present → no heads-up.
        $both = $this->validate(['app_name' => 'Acme'], [AppStudioAsset::KIND_IMAGE, AppStudioAsset::KIND_FIREBASE_ANDROID, AppStudioAsset::KIND_FIREBASE_IOS]);
        $this->assertNotContains('firebase_one_platform', $this->codes($both));
    }

    public function test_a_long_short_description_warns_without_blocking(): void
    {
        $result = $this->validate(['app_name' => 'Acme', 'short_description' => str_repeat('x', 121)], [AppStudioAsset::KIND_IMAGE]);

        $this->assertTrue($result['ok']);
        $this->assertContains('short_description_long', $this->codes($result));
    }

    public function test_issues_carry_only_code_field_severity(): void
    {
        $result = $this->validate(['app_name' => ''], []);
        foreach ($result['issues'] as $issue) {
            $this->assertSame(['code', 'field', 'severity'], array_keys($issue));
        }
    }
}
