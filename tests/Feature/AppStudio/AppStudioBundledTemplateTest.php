<?php

namespace Tests\Feature\AppStudio;

use App\Models\AppStudioTemplateVersion;
use App\Services\AppStudio\AppStudioBuildService;
use App\Services\AppStudio\AppStudioOperatorService;
use App\Services\AppStudio\AppStudioProjectService;
use App\Services\AppStudio\WhiteLabelTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R07: App Builder generates from the template this repository carries. */
final class AppStudioBundledTemplateTest extends TestCase
{
    use RefreshDatabase;

    private const ID = 'store-syria-customer-app';

    public function test_the_recorded_identity_is_the_templates_own(): void
    {
        $template = new WhiteLabelTemplate();
        $identity = $template->bundled();
        $descriptor = json_decode((string) file_get_contents($template->bundledRoot() . '/tool/merchant_generator/template.json'), true);

        $this->assertSame($descriptor['template_id'], $identity['template_id']);
        $this->assertSame($descriptor['template_version'], $identity['template_version']);
        $this->assertSame(config('app_studio.template_id'), $identity['template_id']);
        $this->assertStringContainsString(
            "generatorVersion = '{$identity['generator_version']}'",
            (string) file_get_contents($template->bundledRoot() . '/tool/merchant_generator/generator.dart')
        );
    }

    public function test_only_the_version_this_repository_carries_resolves_to_it(): void
    {
        $template = new WhiteLabelTemplate();
        $version = $template->bundled()['template_version'];

        config(['app_studio.template_root_base' => null]);
        $this->assertSame(base_path('mobile/white-label'), $template->rootFor(self::ID, $version));
        $this->assertNull($template->rootFor(self::ID, '99.0.0'));
        $this->assertNull($template->rootFor('another-template', $version));

        config(['app_studio.template_root_base' => '/srv/templates/']);
        $this->assertSame('/srv/templates/99.0.0', $template->rootFor(self::ID, '99.0.0'));
    }

    public function test_registering_makes_a_draft_that_nobody_can_build_yet(): void
    {
        $this->artisan('app-studio:register-template')->assertSuccessful();
        $this->artisan('app-studio:register-template')->assertSuccessful();

        $version = AppStudioTemplateVersion::query()->sole();
        $this->assertSame(AppStudioTemplateVersion::STATUS_DRAFT, $version->status);
        $this->assertSame((new WhiteLabelTemplate())->bundled()['tree_sha256'], $version->tree_sha256);
        $this->assertNull((new AppStudioBuildService(new AppStudioProjectService()))->usableTemplateVersion(self::ID));
        $this->assertFalse(app(AppStudioOperatorService::class)->queueHealth()['template_root_configured']);

        $version->update(['status' => AppStudioTemplateVersion::STATUS_SUPPORTED, 'released_at' => now()]);
        $this->assertTrue(app(AppStudioOperatorService::class)->queueHealth()['template_root_configured']);
    }

    public function test_a_published_version_with_another_tree_is_left_alone(): void
    {
        $identity = (new WhiteLabelTemplate())->bundled();
        $published = AppStudioTemplateVersion::create([
            'template_id' => self::ID,
            'version' => $identity['template_version'],
            'status' => AppStudioTemplateVersion::STATUS_SUPPORTED,
            'tree_sha256' => str_repeat('0', 64),
            'generator_version' => $identity['generator_version'],
            'released_at' => now(),
        ]);

        $this->artisan('app-studio:register-template')->assertFailed();
        $this->assertSame(str_repeat('0', 64), $published->fresh()->tree_sha256);
    }
}
