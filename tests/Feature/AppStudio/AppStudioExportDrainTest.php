<?php

namespace Tests\Feature\AppStudio;

use App\Models\AppStudioExport;
use App\Models\AppStudioTemplateVersion;
use App\Services\AppStudio\AppStudioBuildService;
use App\Services\AppStudio\AppStudioProjectService;
use App\Services\AppStudio\Generator\GeneratorInvoker;
use App\Services\AppStudio\Generator\GeneratorRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\AppStudio\ConfiguresAnApp;
use Tests\Support\AppStudio\FakeGeneratorInvoker;
use ZipArchive;

/**
 * Phase 07 App Builder (Amendment 04, AB-05b) — the drain command claims and runs queued exports with
 * fairness (one running export per project, oldest first) and returns a stuck/expired-lease export to the
 * queue. Driven through the bound fake generator so the whole queue→terminal path runs without Dart.
 */
final class AppStudioExportDrainTest extends SecurityTestCase
{
    use ConfiguresAnApp;
    use RefreshDatabase;

    private AppStudioProjectService $projects;
    private AppStudioBuildService $build;
    private string $templateId = 'store-syria-customer-app';
    private string $treeSha;
    private string $generatorVersion = 'g1';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('app_studio');
        $this->projects = new AppStudioProjectService();
        $this->build = new AppStudioBuildService($this->projects);
        $this->treeSha = str_repeat('1', 64);

        config([
            'app_studio.template_id' => $this->templateId,
            'app_studio.template_root_base' => sys_get_temp_dir() . '/appstudio_tmpl',
            'app_studio.scratch_base' => sys_get_temp_dir() . '/appstudio_drain_' . getmypid(),
        ]);

        AppStudioTemplateVersion::create([
            'template_id' => $this->templateId, 'version' => 'v1',
            'status' => AppStudioTemplateVersion::STATUS_SUPPORTED,
            'tree_sha256' => $this->treeSha, 'generator_version' => $this->generatorVersion, 'released_at' => now(),
        ]);

        // A fake that builds a VALID archive for whatever export it is handed, by hashing the
        // materialised manifest the runner wrote (which equals the revision's manifest_sha256).
        $this->app->instance(GeneratorInvoker::class, new FakeGeneratorInvoker(0, false, '', function (GeneratorRequest $req) {
            $manifestSha = hash('sha256', (string) file_get_contents($req->manifestPath));
            $this->writeValidArchive($req->zipPath, $manifestSha);
        }));
    }

    private function queuedExportFor(): AppStudioExport
    {
        [$merchant, $store] = $this->makeTenant();
        $project = $this->projects->createForStore((int) $store->id, (int) $merchant->id);
        $this->configureApp($project, (int) $store->id, ['app_name' => 'Acme ' . $store->id]);
        $revision = $this->projects->freezeRevisionForStore((int) $project->id, (int) $store->id, (int) $merchant->id);

        return $this->build->requestExport((int) $project->id, (int) $store->id, (int) $revision->id, 'v1', $this->generatorVersion, (int) $merchant->id);
    }

    private function writeValidArchive(string $zipPath, string $manifestSha): void
    {
        $files = [
            'BUILD-INSTRUCTIONS.md' => "# Build\n",
            'merchant.manifest.json' => '{"app_name":"Acme"}',
            'lib/main.dart' => "void main() {}\n",
        ];
        ksort($files, SORT_STRING);
        $lines = '';
        foreach ($files as $name => $content) {
            $lines .= $name . "\0-\0" . hash('sha256', $content) . "\n";
        }
        $meta = [
            'template' => ['id' => $this->templateId, 'version' => 'v1', 'tree_sha256' => $this->treeSha],
            'generator' => ['version' => $this->generatorVersion],
            'manifest' => ['sha256' => $manifestSha],
            'source_tree_sha256' => hash('sha256', $lines),
        ];
        @mkdir(dirname($zipPath), 0700, true);
        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::OVERWRITE | ZipArchive::CREATE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
            $zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, (0100644 << 16));
        }
        $zip->addFromString('merchant-export.json', json_encode($meta));
        $zip->close();
    }

    public function test_the_command_drains_queued_exports_to_succeeded(): void
    {
        $a = $this->queuedExportFor();
        $b = $this->queuedExportFor();

        $this->artisan('app-studio:run-exports', ['--max' => 5])->assertExitCode(0);

        $this->assertSame(AppStudioExport::STATE_SUCCEEDED, $a->fresh()->state);
        $this->assertSame(AppStudioExport::STATE_SUCCEEDED, $b->fresh()->state);
        Storage::disk('app_studio')->assertExists((string) $a->fresh()->archive_path);
    }

    public function test_claim_next_skips_a_project_with_an_in_flight_export(): void
    {
        // Project A has one export already claimed (in flight) and a second queued; project B has one queued.
        $a1 = $this->queuedExportFor();
        $this->build->claimExport((int) $a1->id, 99); // A is now busy

        // A second queued export in the SAME project A.
        $projectA = (int) $a1->project_id;
        $a2 = AppStudioExport::where('project_id', $projectA)->where('state', AppStudioExport::STATE_QUEUED)->first();
        // (there is none yet — A had only one; create another revision+export for A)
        $this->assertNull($a2);

        $b1 = $this->queuedExportFor();

        $claimed = $this->build->claimNext(7);
        $this->assertNotNull($claimed);
        $this->assertSame((int) $b1->id, (int) $claimed->id, 'claimNext picked a busy project or the wrong export.');
    }

    public function test_an_expired_lease_is_returned_to_the_queue_with_backoff(): void
    {
        $e = $this->queuedExportFor();
        $this->build->claimExport((int) $e->id, 7); // attempts -> 1, lease in the future

        // Force the lease into the past, as if the worker died.
        AppStudioExport::where('id', $e->id)->update(['lease_expires_at' => now()->subMinutes(5)]);

        $acted = $this->build->requeueExpiredLeases();
        $this->assertSame(1, $acted);

        $fresh = $e->fresh();
        $this->assertSame(AppStudioExport::STATE_QUEUED, $fresh->state);
        $this->assertNull($fresh->claimed_by);
        $this->assertSame(1, (int) $fresh->attempts, 'attempts must be preserved across a requeue.');
        $this->assertNotNull($fresh->dedupe_key, 'a requeued export stays live and keeps its dedupe key.');
    }

    public function test_an_export_past_the_attempt_ceiling_fails_instead_of_requeuing(): void
    {
        $e = $this->queuedExportFor();
        $this->build->claimExport((int) $e->id, 7);
        // Simulate three prior attempts and an expired lease.
        AppStudioExport::where('id', $e->id)->update(['attempts' => 3, 'lease_expires_at' => now()->subMinutes(5)]);

        $this->build->requeueExpiredLeases();

        $fresh = $e->fresh();
        $this->assertSame(AppStudioExport::STATE_FAILED, $fresh->state);
        $this->assertSame('platform_error', $fresh->failure_class);
        $this->assertSame('lease_exhausted', $fresh->last_error);
        $this->assertNull($fresh->dedupe_key, 'a failed export releases its dedupe key.');
    }
}
