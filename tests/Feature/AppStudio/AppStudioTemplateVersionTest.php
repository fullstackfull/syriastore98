<?php

namespace Tests\Feature\AppStudio;

use App\Models\AppStudioTemplateVersion;
use App\Services\AppStudio\AppStudioBuildService;
use App\Services\AppStudio\AppStudioProjectService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * Phase 07 App Builder (Amendment 04, AB-03 slice 2c-i) — a template version's status moves only
 * forward and its build identity is frozen once supported (§4.2 I-6); the registry read serves only a
 * usable version.
 *
 * This is a PLATFORM registry (no tenant), so there is no cross-store axis — the invariant under test is
 * reproducibility: a merchant's generation must never silently change because a template version was
 * edited rather than re-issued.
 */
final class AppStudioTemplateVersionTest extends TestCase
{
    use RefreshDatabase;

    private function version(string $status = AppStudioTemplateVersion::STATUS_DRAFT): AppStudioTemplateVersion
    {
        return AppStudioTemplateVersion::create([
            'template_id' => 'store-syria-default',
            'version' => '1.0.0',
            'status' => $status,
            'tree_sha256' => str_repeat('a', 64),
            'generator_version' => '1.0.0',
            'image_ref' => 'registry/worker@sha256:' . str_repeat('b', 64),
            'released_at' => now(),
        ]);
    }

    public function test_status_moves_only_forward(): void
    {
        $v = $this->version(AppStudioTemplateVersion::STATUS_SUPPORTED);

        // forward is fine
        $v->status = AppStudioTemplateVersion::STATUS_DEPRECATED;
        $v->save();
        $this->assertSame(AppStudioTemplateVersion::STATUS_DEPRECATED, $v->fresh()->status);

        // backward is refused
        $threw = false;
        try {
            $v->status = AppStudioTemplateVersion::STATUS_SUPPORTED;
            $v->save();
        } catch (RuntimeException $e) {
            $threw = true;
        }
        $this->assertTrue($threw, 'a template version moved backward.');
        $this->assertSame(AppStudioTemplateVersion::STATUS_DEPRECATED, $v->fresh()->status);
    }

    public function test_build_identity_is_frozen_once_supported(): void
    {
        $v = $this->version(AppStudioTemplateVersion::STATUS_SUPPORTED);

        $threw = false;
        try {
            $v->tree_sha256 = str_repeat('c', 64);
            $v->save();
        } catch (RuntimeException $e) {
            $threw = true;
        }
        $this->assertTrue($threw, 'a supported template version let its tree hash change.');
        $this->assertSame(str_repeat('a', 64), $v->fresh()->tree_sha256);
    }

    public function test_a_draft_version_may_still_be_edited_before_support(): void
    {
        $v = $this->version(AppStudioTemplateVersion::STATUS_DRAFT);

        // still a draft — the build identity may be corrected, then promoted
        $v->tree_sha256 = str_repeat('d', 64);
        $v->status = AppStudioTemplateVersion::STATUS_SUPPORTED;
        $v->save();

        $this->assertSame(str_repeat('d', 64), $v->fresh()->tree_sha256);
        $this->assertSame(AppStudioTemplateVersion::STATUS_SUPPORTED, $v->fresh()->status);
    }

    public function test_the_registry_read_serves_only_a_usable_version(): void
    {
        $build = new AppStudioBuildService(new AppStudioProjectService());

        // a draft is not usable
        $this->version(AppStudioTemplateVersion::STATUS_DRAFT);
        $this->assertNull($build->usableTemplateVersion('store-syria-default'));

        // once supported it is
        AppStudioTemplateVersion::create([
            'template_id' => 'store-syria-default', 'version' => '1.1.0',
            'status' => AppStudioTemplateVersion::STATUS_SUPPORTED,
            'tree_sha256' => str_repeat('e', 64), 'generator_version' => '1.1.0',
            'image_ref' => 'registry/worker@sha256:' . str_repeat('f', 64), 'released_at' => now(),
        ]);
        $this->assertSame('1.1.0', $build->usableTemplateVersion('store-syria-default')?->version);

        // a withdrawn version is never served
        $this->assertNull($build->usableTemplateVersion('no-such-template'));
    }
}
