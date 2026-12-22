<?php

namespace Tests\Feature\AppStudio;

use App\Models\AppStudioExport;
use App\Models\AppStudioTemplateVersion;
use App\Services\AppStudio\AppStudioAssetService;
use App\Services\AppStudio\AppStudioBuildService;
use App\Services\AppStudio\AppStudioExportRunner;
use App\Services\AppStudio\AppStudioProjectService;
use App\Services\AppStudio\ExportVerifier;
use App\Services\AppStudio\Generator\GeneratorRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\AppStudio\FakeGeneratorInvoker;
use ZipArchive;

/**
 * Phase 07 App Builder (Amendment 04, AB-07) — the consolidated two-merchant end-to-end proof: two
 * synthetic merchants each run the FULL generation pipeline (project → draft → freeze → request → drain →
 * succeeded) through the real services and a fake generator, and NEITHER can read the other's revision,
 * assets, exports, archive or events. Plus idempotency (I-3) and retry across a platform failure.
 *
 * This is the AB-REQ-07 isolation guarantee exercised in one place, over the whole stack rather than one
 * slice. The generator process is faked (no Dart), but every Laravel tenancy boundary is real: the
 * services authorise through the owning project (explicit 403), the archives land under per-project
 * private directories, and the tree hashes differ because the manifests differ.
 */
final class AppStudioTwoMerchantE2ETest extends SecurityTestCase
{
    use RefreshDatabase;

    private AppStudioProjectService $projects;
    private AppStudioBuildService $build;
    private AppStudioAssetService $assets;
    private AppStudioExportRunner $runner;
    private string $templateId = 'store-syria-customer-app';
    private string $treeSha;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('app_studio');
        $this->projects = new AppStudioProjectService();
        $this->build = new AppStudioBuildService($this->projects);
        $this->assets = new AppStudioAssetService($this->projects);
        $this->treeSha = str_repeat('1', 64);

        config([
            'app_studio.template_id' => $this->templateId,
            'app_studio.template_root_base' => sys_get_temp_dir() . '/appstudio_tmpl',
            'app_studio.scratch_base' => sys_get_temp_dir() . '/appstudio_e2e_' . getmypid(),
        ]);

        AppStudioTemplateVersion::create([
            'template_id' => $this->templateId, 'version' => 'v1',
            'status' => AppStudioTemplateVersion::STATUS_SUPPORTED,
            'tree_sha256' => $this->treeSha, 'generator_version' => 'g1', 'released_at' => now(),
        ]);

        $fake = new FakeGeneratorInvoker(0, false, '', function (GeneratorRequest $req) {
            // A valid archive whose manifest hash is that of the materialised manifest for THIS export,
            // so two merchants with different manifests produce different tree hashes.
            $manifest = (string) file_get_contents($req->manifestPath);
            $this->writeValidArchive($req->zipPath, hash('sha256', $manifest), $manifest);
        });
        $this->runner = new AppStudioExportRunner($this->build, $fake, new ExportVerifier());
    }

    private function writeValidArchive(string $zipPath, string $manifestSha, string $manifestBody): void
    {
        // The source tree embeds the merchant's manifest body, so two merchants' trees differ.
        $files = [
            'BUILD-INSTRUCTIONS.md' => "# Build\n",
            'merchant.manifest.json' => $manifestBody,
            'lib/main.dart' => "void main() {}\n",
        ];
        ksort($files, SORT_STRING);
        $lines = '';
        foreach ($files as $name => $content) {
            $lines .= $name . "\0-\0" . hash('sha256', $content) . "\n";
        }
        $meta = [
            'template' => ['id' => $this->templateId, 'version' => 'v1', 'tree_sha256' => $this->treeSha],
            'generator' => ['version' => 'g1'],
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

    /** Run a merchant's whole pipeline to a succeeded export. Returns [merchant, store, project, revision, export]. */
    private function pipeline(string $appName): array
    {
        [$merchant, $store] = $this->makeTenant();
        $project = $this->projects->createForStore((int) $store->id, (int) $merchant->id);
        // A distinct image asset and a distinct manifest per merchant.
        $this->assets->recordImageAsset((int) $project->id, (int) $store->id, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAAC0lEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='), 'icon.png', (int) $merchant->id);
        $this->projects->saveDraft((int) $project->id, (int) $store->id, ['app_name' => $appName], null, (int) $merchant->id);
        $revision = $this->projects->freezeRevisionForStore((int) $project->id, (int) $store->id, (int) $merchant->id);
        $export = $this->build->requestExport((int) $project->id, (int) $store->id, (int) $revision->id, 'v1', 'g1', (int) $merchant->id);
        $this->build->claimExport((int) $export->id, 1);
        $done = $this->runner->run((int) $export->id);

        return [$merchant, $store, $project, $revision, $done];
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

    public function test_two_merchants_generate_independently_and_in_isolation(): void
    {
        [, $storeA, $projectA, $revisionA, $exportA] = $this->pipeline('Acme');
        [, $storeB, $projectB, $revisionB, $exportB] = $this->pipeline('Beta');

        // Both succeeded, independently.
        $this->assertSame(AppStudioExport::STATE_SUCCEEDED, $exportA->state);
        $this->assertSame(AppStudioExport::STATE_SUCCEEDED, $exportB->state);

        // Different manifests -> different source tree hashes (independent generation).
        $this->assertNotSame($exportA->source_tree_sha256, $exportB->source_tree_sha256);

        // Archives are under distinct per-project private directories.
        $this->assertStringContainsString("app-studio/{$projectA->id}/", (string) $exportA->archive_path);
        $this->assertStringContainsString("app-studio/{$projectB->id}/", (string) $exportB->archive_path);
        Storage::disk('app_studio')->assertExists((string) $exportA->archive_path);
        Storage::disk('app_studio')->assertExists((string) $exportB->archive_path);
        $this->assertNotSame($exportA->archive_path, $exportB->archive_path);

        // B cannot read A's export (403 at the project boundary) nor via B's own project (404 cross-project).
        $this->assertSame(403, $this->statusOf(fn () => $this->build->exportForStore((int) $projectA->id, (int) $storeB->id, (int) $exportA->id)));
        $this->assertSame(404, $this->statusOf(fn () => $this->build->exportForStore((int) $projectB->id, (int) $storeB->id, (int) $exportA->id)));

        // B cannot read A's revision or assets.
        $this->assertSame(403, $this->statusOf(fn () => $this->projects->revisionForStore((int) $projectA->id, (int) $storeB->id, (int) $revisionA->id)));
        $this->assertSame(403, $this->statusOf(fn () => $this->assets->assetsForStore((int) $projectA->id, (int) $storeB->id)));

        // Each sees exactly its own one export, with its own event log; the two exports are disjoint.
        $this->assertCount(1, $this->build->exportsForStore((int) $projectA->id, (int) $storeA->id));
        $this->assertCount(1, $this->build->exportsForStore((int) $projectB->id, (int) $storeB->id));
        $this->assertGreaterThan(0, DB::table('app_studio_export_events')->where('export_id', $exportA->id)->count());
        $this->assertNotSame((int) $exportA->id, (int) $exportB->id);
    }

    public function test_requesting_the_same_revision_again_is_idempotent(): void
    {
        [, $storeA, $projectA, $revisionA, $exportA] = $this->pipeline('Acme');

        // A succeeded export is a LIVE state, so a repeat request returns the SAME export (I-3).
        $again = $this->build->requestExport((int) $projectA->id, (int) $storeA->id, (int) $revisionA->id, 'v1', 'g1');
        $this->assertSame((int) $exportA->id, (int) $again->id);
        $this->assertSame(1, AppStudioExport::where('project_id', $projectA->id)->count());
    }

    public function test_a_platform_failure_can_be_retried_as_a_fresh_export(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $project = $this->projects->createForStore((int) $store->id, (int) $merchant->id);
        $this->projects->saveDraft((int) $project->id, (int) $store->id, ['app_name' => 'Retry'], null, (int) $merchant->id);
        $revision = $this->projects->freezeRevisionForStore((int) $project->id, (int) $store->id, (int) $merchant->id);

        // First attempt: a generator that times out (platform_error).
        $failing = new AppStudioExportRunner($this->build, new FakeGeneratorInvoker(2, true, 'timeout'), new ExportVerifier());
        $first = $this->build->requestExport((int) $project->id, (int) $store->id, (int) $revision->id, 'v1', 'g1', (int) $merchant->id);
        $this->build->claimExport((int) $first->id, 1);
        $failed = $failing->run((int) $first->id);
        $this->assertSame(AppStudioExport::STATE_FAILED, $failed->state);
        $this->assertSame('platform_error', $failed->failure_class);

        // The failed export released its dedupe key, so a retry is a NEW export that can now succeed.
        $retry = $this->build->requestExport((int) $project->id, (int) $store->id, (int) $revision->id, 'v1', 'g1', (int) $merchant->id);
        $this->assertNotSame((int) $first->id, (int) $retry->id);
        $this->build->claimExport((int) $retry->id, 1);
        $done = $this->runner->run((int) $retry->id);
        $this->assertSame(AppStudioExport::STATE_SUCCEEDED, $done->state);
    }
}
