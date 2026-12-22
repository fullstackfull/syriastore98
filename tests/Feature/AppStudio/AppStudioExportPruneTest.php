<?php

namespace Tests\Feature\AppStudio;

use App\Models\AppStudioAsset;
use App\Models\AppStudioExport;
use App\Services\AppStudio\AppStudioBuildService;
use App\Services\AppStudio\AppStudioProjectService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\AppStudio\ConfiguresAnApp;

/**
 * Phase 07 App Builder (Amendment 04, AB-05b) — export-archive retention (§6.2): a succeeded export past
 * its `expires_at` has its archive bytes deleted, EXCEPT the latest N successful per project, which are
 * always kept. The export row (ids, hashes, history) is never deleted — only the large, reproducible
 * archive. A fresh (not-yet-expired) export is untouched.
 */
final class AppStudioExportPruneTest extends SecurityTestCase
{
    use ConfiguresAnApp;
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
        $this->configureApp($project, (int) $store->id, ['app_name' => 'Acme']);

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

    /** @return array{0: int, 1: int, 2: int} project, store, merchant */
    private function anApp(): array
    {
        [$merchant, $store] = $this->makeTenant();
        $project = $this->projects->createForStore((int) $store->id, (int) $merchant->id);
        $this->configureApp($project, (int) $store->id);

        return [(int) $project->id, (int) $store->id, (int) $merchant->id];
    }

    private function refusal(callable $asked): string
    {
        try {
            $asked();
        } catch (HttpException $e) {
            return $e->getStatusCode() . ' ' . $e->getMessage();
        }

        return 'accepted';
    }

    /** Every archive is megabytes and a build can be asked for every few minutes. */
    public function test_a_project_keeps_no_more_archives_than_the_limit_however_young(): void
    {
        config(['app_studio.max_project_archives' => 3]);
        [$project, $store, $merchant] = $this->anApp();
        [$other, $otherStore, $otherMerchant] = $this->anApp();
        $kept = $this->succeededExport($other, $otherStore, (int) $this->projects->freezeRevisionForStore($other, $otherStore)->id, $otherMerchant);
        $exports = [];
        for ($i = 0; $i < 5; $i++) {
            $exports[] = $this->succeededExport($project, $store, (int) $this->projects->freezeRevisionForStore($project, $store)->id, $merchant);
        }

        $this->assertSame(2, $this->build->pruneProject($project));

        $on = array_map(fn ($export) => Storage::disk('app_studio')->exists((string) $export->archive_path), [...$exports, $kept]);
        $this->assertSame([false, false, true, true, true, true], $on);
    }

    /** One build at a time per app: a second form is not queued behind it, however often it is asked for. */
    public function test_a_changed_form_waits_until_the_running_build_is_done(): void
    {
        [$project, $store, $merchant] = $this->anApp();
        $first = $this->projects->ensureRevisionForStore($project, $store);
        $running = $this->build->requestExport($project, $store, (int) $first->id, 'v1', 'g1', $merchant);
        $again = fn () => $this->projects->ensureRevisionForStore($project, $store);

        $this->assertSame((int) $first->id, (int) $again()->id, 'the same form is the same revision');
        $form = json_decode($this->projects->draftForStore($project, $store)->form_json, true);
        $this->projects->saveDraft($project, $store, ['app_name' => 'Another name'] + $form);
        $this->assertSame('409 busy', $this->refusal($again));
        $second = $this->projects->freezeRevisionForStore($project, $store);
        $this->assertSame('409 busy', $this->refusal(fn () => $this->build->requestExport($project, $store, (int) $second->id, 'v1', 'g1', $merchant)));

        $this->build->failExport((int) $running->id, 'platform_error');
        $this->assertSame('accepted', $this->refusal(fn () => $this->build->requestExport($project, $store, (int) $second->id, 'v1', 'g1', $merchant)));
    }

    /** "Ready" with nothing to download was the answer for as long as the row lived. */
    public function test_a_finished_build_that_lost_its_archive_is_made_again(): void
    {
        [$project, $store, $merchant] = $this->anApp();
        $revision = (int) $this->projects->freezeRevisionForStore($project, $store)->id;
        $done = $this->succeededExport($project, $store, $revision, $merchant);
        $request = fn () => $this->build->requestExport($project, $store, $revision, 'v1', 'g1', $merchant);

        $this->assertSame((int) $done->id, (int) $request()->id);
        Storage::disk('app_studio')->delete((string) $done->archive_path);
        $new = $request();
        $this->assertNotSame((int) $done->id, (int) $new->id);
        $this->assertSame(AppStudioExport::STATE_QUEUED, $new->state);
        $this->assertSame(AppStudioExport::STATE_EXPIRED, $done->fresh()->state);
    }

    /** The build reads the files its revision was frozen with. One is lost: the same revision can never be built. */
    public function test_a_revision_that_lost_a_picture_is_frozen_again(): void
    {
        [$project, $store] = $this->anApp();
        $first = $this->projects->ensureRevisionForStore($project, $store);
        $made = DB::table('app_studio_assets')->where('project_id', $project)->where('kind', AppStudioAsset::KIND_DERIVED)->value('storage_path');
        $this->assertTrue(Storage::disk('app_studio')->delete($made), 'premise');

        $second = $this->projects->ensureRevisionForStore($project, $store);

        $this->assertNotSame((int) $first->id, (int) $second->id);
        $this->assertTrue(Storage::disk('app_studio')->exists($made));
        $this->assertSame((int) $second->id, (int) $this->projects->ensureRevisionForStore($project, $store)->id);
    }

    public function test_the_working_folders_of_killed_runs_are_removed_after_a_day(): void
    {
        $base = sys_get_temp_dir() . '/appstudio_sweep_' . getmypid();
        config(['app_studio.scratch_base' => $base]);
        File::makeDirectory("{$base}/killed/app", recursive: true);
        File::makeDirectory("{$base}/running", recursive: true);
        touch("{$base}/killed", time() - 2 * 86400);

        try {
            $this->artisan('app-studio:prune-exports')->assertSuccessful();
            $this->assertSame(["{$base}/running"], File::directories($base));
        } finally {
            File::deleteDirectory($base);
        }
    }

    public function test_prune_keeps_a_projects_only_export_even_when_stale(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $project = $this->projects->createForStore((int) $store->id, (int) $merchant->id);
        $this->configureApp($project, (int) $store->id, ['app_name' => 'Solo']);
        $rev = $this->projects->freezeRevisionForStore((int) $project->id, (int) $store->id, (int) $merchant->id);
        $only = $this->succeededExport((int) $project->id, (int) $store->id, (int) $rev->id, (int) $merchant->id);
        AppStudioExport::where('id', $only->id)->update(['expires_at' => now()->subYear()]);

        $this->assertSame(0, $this->build->pruneExpiredExports(2), 'the latest-two rule keeps a sole export.');
        $this->assertTrue(Storage::disk('app_studio')->exists((string) $only->archive_path));
        $this->assertSame(AppStudioExport::STATE_SUCCEEDED, $only->fresh()->state);
    }
}
