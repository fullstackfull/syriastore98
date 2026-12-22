<?php

namespace Tests\Feature\AppStudio;

use App\Models\AppStudioExport;
use App\Services\AppStudio\AppStudioBuildService;
use App\Services\AppStudio\AppStudioProjectService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Security\SecurityTestCase;

/**
 * Phase 07 App Builder (Amendment 04, AB-05b) — export-archive retention (§6.2): a succeeded export past
 * its `expires_at` has its archive bytes deleted, EXCEPT the latest N successful per project, which are
 * always kept. The export row (ids, hashes, history) is never deleted — only the large, reproducible
 * archive. A fresh (not-yet-expired) export is untouched.
 */
final class AppStudioExportPruneTest extends SecurityTestCase
{
    use RefreshDatabase;

    private AppStudioProjectService $projects;
    private AppStudioBuildService $build;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('app_studio');
        $this->projects = new AppStudioProjectService();
        $this->build = new AppStudioBuildService($this->projects);
    }

    /** Drive one revision all the way to a succeeded export with a stored (fake) archive. */
    private function succeededExport(int $projectId, int $storeId, int $revisionId, int $userId): AppStudioExport
    {
        $export = $this->build->requestExport($projectId, $storeId, $revisionId, 'v1', 'g1', $userId);
        $this->build->claimExport((int) $export->id, 1);
        $this->build->startExport((int) $export->id);

        $archive = "app-studio/{$projectId}/exports/{$export->id}/source.zip";
        Storage::disk('app_studio')->put($archive, 'PK-zip-bytes');
        Storage::disk('app_studio')->put(dirname($archive) . '/merchant-export.json', '{}');

        return $this->build->succeedExport((int) $export->id, [
            'manifest_sha256' => str_repeat('2', 64),
            'template_tree_sha256' => str_repeat('1', 64),
            'source_tree_sha256' => str_repeat('a', 64) . $export->id,
            'archive_sha256' => hash('sha256', 'PK-zip-bytes'),
            'archive_size' => 12,
            'archive_path' => $archive,
            'file_count' => 1,
            'expires_at' => now()->addDays(30),
        ]);
    }

    public function test_prune_removes_stale_archives_but_keeps_the_latest_two_and_fresh_ones(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $project = $this->projects->createForStore((int) $store->id, (int) $merchant->id);
        $this->projects->saveDraft((int) $project->id, (int) $store->id, ['app_name' => 'Acme'], null, (int) $merchant->id);

        // Four frozen revisions → four succeeded exports e1..e4 (ascending ids).
        $exports = [];
        for ($i = 0; $i < 4; $i++) {
            $rev = $this->projects->freezeRevisionForStore((int) $project->id, (int) $store->id, (int) $merchant->id);
            $exports[] = $this->succeededExport((int) $project->id, (int) $store->id, (int) $rev->id, (int) $merchant->id);
        }
        [$e1, $e2, $e3, $e4] = $exports;

        // e1 stale (prunable), e2 not yet expired (kept), e3 stale BUT in the latest two (kept), e4 fresh.
        AppStudioExport::where('id', $e1->id)->update(['expires_at' => now()->subDay()]);
        AppStudioExport::where('id', $e2->id)->update(['expires_at' => now()->addDays(10)]);
        AppStudioExport::where('id', $e3->id)->update(['expires_at' => now()->subDay()]);

        $pruned = $this->build->pruneExpiredExports(2);

        $this->assertSame(1, $pruned, 'exactly the one stale, non-latest-two export should prune.');

        // e1 pruned: archive gone, row kept as expired.
        $this->assertFalse(Storage::disk('app_studio')->exists((string) $e1->archive_path));
        $this->assertSame(AppStudioExport::STATE_EXPIRED, $e1->fresh()->state);
        $this->assertNotNull(AppStudioExport::find($e1->id), 'the export row must be kept for its history.');

        // e2 kept (not yet expired), e3 kept (latest two), e4 kept (fresh).
        $this->assertTrue(Storage::disk('app_studio')->exists((string) $e2->archive_path));
        $this->assertSame(AppStudioExport::STATE_SUCCEEDED, $e2->fresh()->state);
        $this->assertTrue(Storage::disk('app_studio')->exists((string) $e3->archive_path));
        $this->assertSame(AppStudioExport::STATE_SUCCEEDED, $e3->fresh()->state);
        $this->assertTrue(Storage::disk('app_studio')->exists((string) $e4->archive_path));
    }

    public function test_prune_keeps_a_projects_only_export_even_when_stale(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $project = $this->projects->createForStore((int) $store->id, (int) $merchant->id);
        $this->projects->saveDraft((int) $project->id, (int) $store->id, ['app_name' => 'Solo'], null, (int) $merchant->id);
        $rev = $this->projects->freezeRevisionForStore((int) $project->id, (int) $store->id, (int) $merchant->id);
        $only = $this->succeededExport((int) $project->id, (int) $store->id, (int) $rev->id, (int) $merchant->id);
        AppStudioExport::where('id', $only->id)->update(['expires_at' => now()->subYear()]);

        $this->assertSame(0, $this->build->pruneExpiredExports(2), 'the latest-two rule keeps a sole export.');
        $this->assertTrue(Storage::disk('app_studio')->exists((string) $only->archive_path));
        $this->assertSame(AppStudioExport::STATE_SUCCEEDED, $only->fresh()->state);
    }
}
