<?php

namespace Tests\Feature\AppStudio;

use App\Models\AppStudioExport;
use App\Services\AppStudio\AppStudioBuildService;
use App\Services\AppStudio\AppStudioProjectService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\AppStudio\ConfiguresAnApp;

/**
 * Phase 07 App Builder (Amendment 04, AB-03 slice 2c-ii) — the export request/result machine isolates
 * tenants, is idempotent (I-3), writes result hashes once (I-4), and logs transitions append-only.
 *
 * The enforcement under test: the service authorises the project AND the revision before minting an
 * export; `dedupe_key` makes a repeat request return the same live export and a failed one releases the
 * key for a retry; the model guard refuses changing identity or a written result hash; transitions move
 * only along the allowed state machine and each writes an event row.
 */
final class AppStudioExportTenancyTest extends SecurityTestCase
{
    use ConfiguresAnApp;
    use RefreshDatabase;

    private AppStudioBuildService $build;
    private AppStudioProjectService $projects;

    protected function setUp(): void
    {
        parent::setUp();
        $this->projects = new AppStudioProjectService();
        $this->build = new AppStudioBuildService($this->projects);
    }

    private function statusOf(callable $fn): int
    {
        try {
            $fn();
        } catch (HttpException $e) {
            return $e->getStatusCode();
        }

        return 0;
    }

    /** A project with one frozen revision, for the caller's store. */
    private function projectWithRevision(object $merchant, object $store): array
    {
        $project = $this->projects->createForStore((int) $store->id, (int) $merchant->id);
        $this->configureApp($project, (int) $store->id, ['app_name' => 'Acme']);
        $revision = $this->projects->freezeRevisionForStore((int) $project->id, (int) $store->id, (int) $merchant->id);

        return [$project, $revision];
    }

    public function test_requesting_an_export_is_idempotent_while_live(): void
    {
        [$merchant, $store] = $this->makeTenant();
        [$project, $revision] = $this->projectWithRevision($merchant, $store);

        $first = $this->build->requestExport((int) $project->id, (int) $store->id, (int) $revision->id, 'v1', 'g1', (int) $merchant->id);
        $this->assertSame(AppStudioExport::STATE_QUEUED, $first->state);
        $this->assertNotNull($first->dedupe_key);

        // Same revision/template/generator while still live → the SAME export, not a duplicate.
        $again = $this->build->requestExport((int) $project->id, (int) $store->id, (int) $revision->id, 'v1', 'g1', (int) $merchant->id);
        $this->assertSame($first->id, $again->id);
        $this->assertSame(1, AppStudioExport::where('project_id', $project->id)->count());

        // The queued→... event was logged.
        $this->assertSame(1, DB::table('app_studio_export_events')->where('export_id', $first->id)->count());
    }

    public function test_a_failed_export_releases_its_dedupe_key_so_a_retry_is_a_fresh_row(): void
    {
        [$merchant, $store] = $this->makeTenant();
        [$project, $revision] = $this->projectWithRevision($merchant, $store);

        $first = $this->build->requestExport((int) $project->id, (int) $store->id, (int) $revision->id, 'v1', 'g1', (int) $merchant->id);
        $this->build->claimExport((int) $first->id, 7);
        $this->build->failExport((int) $first->id, 'toolchain_error', 'exit 1');

        $this->assertNull(AppStudioExport::find($first->id)->dedupe_key, 'a failed export kept its dedupe key (I-3).');

        // A retry is now a NEW export, not the failed one.
        $retry = $this->build->requestExport((int) $project->id, (int) $store->id, (int) $revision->id, 'v1', 'g1', (int) $merchant->id);
        $this->assertNotSame($first->id, $retry->id);
        $this->assertSame(AppStudioExport::STATE_QUEUED, $retry->state);
    }

    public function test_result_hashes_are_written_once(): void
    {
        [$merchant, $store] = $this->makeTenant();
        [$project, $revision] = $this->projectWithRevision($merchant, $store);
        $export = $this->build->requestExport((int) $project->id, (int) $store->id, (int) $revision->id, 'v1', 'g1', (int) $merchant->id);

        $this->build->claimExport((int) $export->id, 7);
        $this->build->startExport((int) $export->id);
        $done = $this->build->succeedExport((int) $export->id, [
            'manifest_sha256' => str_repeat('a', 64),
            'source_tree_sha256' => str_repeat('b', 64),
            'archive_sha256' => str_repeat('c', 64),
            'archive_size' => 1024,
            'file_count' => 42,
        ]);
        $this->assertSame(AppStudioExport::STATE_SUCCEEDED, $done->state);
        $this->assertSame(str_repeat('b', 64), $done->source_tree_sha256);

        // A direct attempt to rewrite a written result hash is refused (I-4).
        $threw = false;
        try {
            $reloaded = AppStudioExport::find($export->id);
            $reloaded->source_tree_sha256 = str_repeat('d', 64);
            $reloaded->save();
        } catch (RuntimeException $e) {
            $threw = true;
        }
        $this->assertTrue($threw, 'a result hash was rewritten (I-4 violated).');
        $this->assertSame(str_repeat('b', 64), AppStudioExport::find($export->id)->source_tree_sha256);
    }

    public function test_identity_cannot_change_after_insert(): void
    {
        [$merchant, $store] = $this->makeTenant();
        [$project, $revision] = $this->projectWithRevision($merchant, $store);
        $export = $this->build->requestExport((int) $project->id, (int) $store->id, (int) $revision->id, 'v1', 'g1', (int) $merchant->id);

        $threw = false;
        try {
            $reloaded = AppStudioExport::find($export->id);
            $reloaded->revision_id = (int) $revision->id + 999;
            $reloaded->save();
        } catch (RuntimeException $e) {
            $threw = true;
        }
        $this->assertTrue($threw, 'an export changed its revision_id (I-3 violated).');
    }

    public function test_an_invalid_state_transition_is_refused(): void
    {
        [$merchant, $store] = $this->makeTenant();
        [$project, $revision] = $this->projectWithRevision($merchant, $store);
        $export = $this->build->requestExport((int) $project->id, (int) $store->id, (int) $revision->id, 'v1', 'g1', (int) $merchant->id);

        // queued cannot jump straight to succeeded.
        $threw = false;
        try {
            $this->build->succeedExport((int) $export->id, ['source_tree_sha256' => str_repeat('a', 64)]);
        } catch (RuntimeException $e) {
            $threw = true;
        }
        $this->assertTrue($threw, 'an export skipped the state machine.');
        $this->assertSame(AppStudioExport::STATE_QUEUED, AppStudioExport::find($export->id)->state);
    }

    public function test_a_store_cannot_request_read_or_list_exports_in_another_stores_project(): void
    {
        [$merchantA, $storeA] = $this->makeTenant();
        [$merchantB, $storeB] = $this->makeTenant();
        [$projectA, $revisionA] = $this->projectWithRevision($merchantA, $storeA);
        $exportA = $this->build->requestExport((int) $projectA->id, (int) $storeA->id, (int) $revisionA->id, 'v1', 'g1', (int) $merchantA->id);

        // Store B cannot request against A's project, nor read/list A's exports.
        $this->assertSame(403, $this->statusOf(fn () => $this->build->requestExport((int) $projectA->id, (int) $storeB->id, (int) $revisionA->id, 'v1', 'g1')));
        $this->assertSame(403, $this->statusOf(fn () => $this->build->exportForStore((int) $projectA->id, (int) $storeB->id, (int) $exportA->id)));
        $this->assertSame(403, $this->statusOf(fn () => $this->build->exportsForStore((int) $projectA->id, (int) $storeB->id)));

        // And store B cannot mint an export against store A's REVISION by naming it under B's own project.
        [$projectB] = $this->projectWithRevision($merchantB, $storeB);
        $this->assertSame(404, $this->statusOf(fn () => $this->build->requestExport((int) $projectB->id, (int) $storeB->id, (int) $revisionA->id, 'v1', 'g1')));

        // Owner reads exactly its own one export.
        $this->assertCount(1, $this->build->exportsForStore((int) $projectA->id, (int) $storeA->id));
    }

    public function test_a_cross_project_export_id_is_a_404(): void
    {
        [$merchantA, $storeA] = $this->makeTenant();
        [$merchantB, $storeB] = $this->makeTenant();
        [$projectA, $revisionA] = $this->projectWithRevision($merchantA, $storeA);
        $exportA = $this->build->requestExport((int) $projectA->id, (int) $storeA->id, (int) $revisionA->id, 'v1', 'g1', (int) $merchantA->id);
        [$projectB] = $this->projectWithRevision($merchantB, $storeB);

        $this->assertSame(404, $this->statusOf(fn () => $this->build->exportForStore((int) $projectB->id, (int) $storeB->id, (int) $exportA->id)));
    }
}
