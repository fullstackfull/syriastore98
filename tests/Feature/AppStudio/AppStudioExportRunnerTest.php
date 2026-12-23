<?php

namespace Tests\Feature\AppStudio;

use App\Models\AppStudioExport;
use App\Models\AppStudioTemplateVersion;
use App\Services\AppStudio\AppStudioBuildService;
use App\Services\AppStudio\AppStudioExportRunner;
use App\Services\AppStudio\AppStudioProjectService;
use App\Services\AppStudio\ExportVerifier;
use App\Services\AppStudio\Generator\GeneratorRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\AppStudio\ConfiguresAnApp;
use Tests\Support\AppStudio\FakeGeneratorInvoker;
use ZipArchive;

/**
 * Phase 07 App Builder (Amendment 04, AB-05b) — the export runner drives a claimed export through
 * generate → verify → store → succeed, and maps every generator/verification failure to the right
 * failure class, WITHOUT the Dart toolchain (a fake invoker crafts the archive). It proves the keystone
 * promise: an export becomes `succeeded` only after the verifier passes on a stored archive.
 */
final class AppStudioExportRunnerTest extends SecurityTestCase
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
            'app_studio.scratch_base' => sys_get_temp_dir() . '/appstudio_scratch_' . getmypid(),
        ]);
    }

    /** A claimed export for a fresh tenant, with a matching supported template version. */
    private function claimedExport(?string $templateVersion = 'v1'): array
    {
        [$merchant, $store] = $this->makeTenant();
        $project = $this->projects->createForStore((int) $store->id, (int) $merchant->id);
        $this->configureApp($project, (int) $store->id, ['app_name' => 'Acme']);
        $revision = $this->projects->freezeRevisionForStore((int) $project->id, (int) $store->id, (int) $merchant->id);

        if ($templateVersion !== null) {
            AppStudioTemplateVersion::create([
                'template_id' => $this->templateId,
                'version' => $templateVersion,
                'status' => AppStudioTemplateVersion::STATUS_SUPPORTED,
                'tree_sha256' => $this->treeSha,
                'generator_version' => $this->generatorVersion,
                'released_at' => now(),
            ]);
        }

        $export = $this->build->requestExport((int) $project->id, (int) $store->id, (int) $revision->id, (string) $templateVersion, $this->generatorVersion, (int) $merchant->id);
        $this->build->claimExport((int) $export->id, 7);

        return [$export->fresh(), $revision];
    }

    private function runner(FakeGeneratorInvoker $fake): AppStudioExportRunner
    {
        return new AppStudioExportRunner($this->build, $fake, new ExportVerifier());
    }

    /** Write a valid generated archive to $zipPath whose identity matches the given revision/template. */
    private function writeValidArchive(string $zipPath, string $manifestSha, bool $corruptTree = false, string $templateVersion = 'v1'): void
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
        $treeHash = $corruptTree ? str_repeat('0', 64) : hash('sha256', $lines);

        $meta = [
            'template' => ['id' => $this->templateId, 'version' => $templateVersion, 'tree_sha256' => $this->treeSha],
            'generator' => ['version' => $this->generatorVersion],
            'manifest' => ['sha256' => $manifestSha],
            'source_tree_sha256' => $treeHash,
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

    public function test_the_config_file_resolves_under_the_underscore_key(): void
    {
        // Premise: the committed config file must be keyed `app_studio` (underscore) — the name the disk,
        // the model namespace and every config() read use. These two keys are NOT overridden in setUp, so
        // they come from the file alone; a null here means the file is mis-named and the whole slice is
        // inert in production (the orchestration test would still pass because it sets the keys in-process).
        $this->assertSame('app_studio', config('app_studio.disk'));
        $this->assertSame(30, config('app_studio.export_retention_days'));
    }

    public function test_a_lost_or_altered_file_is_a_platform_fault_and_the_generator_never_runs(): void
    {
        foreach (['delete', 'alter'] as $how) {
            [$export, $revision] = $this->claimedExport($how === 'delete' ? 'v1' : 'v2');
            $path = (string) DB::table('app_studio_revision_assets')
                ->join('app_studio_assets', 'app_studio_assets.id', '=', 'app_studio_revision_assets.asset_id')
                ->where('revision_id', $revision->id)->whereNotNull('bundle_path')->value('storage_path');
            $how === 'delete' ? Storage::disk('app_studio')->delete($path) : Storage::disk('app_studio')->put($path, 'other');

            $ran = false;
            $done = $this->runner(new FakeGeneratorInvoker(0, false, '', function () use (&$ran) {
                $ran = true;
            }))->run((int) $export->id);

            $this->assertSame(AppStudioExport::STATE_FAILED, $done->state, $how);
            $this->assertSame('platform_error', $done->failure_class, $how);
            $this->assertSame('asset_unavailable', $done->last_error, $how);
            $this->assertFalse($ran, $how);
        }
    }

    public function test_a_verified_generation_succeeds_and_stores_the_archive_privately(): void
    {
        [$export, $revision] = $this->claimedExport();
        $manifestSha = (string) $revision->manifest_sha256;

        $fake = new FakeGeneratorInvoker(0, false, '', function (GeneratorRequest $req) use ($manifestSha) {
            $this->writeValidArchive($req->zipPath, $manifestSha);
        });

        $done = $this->runner($fake)->run((int) $export->id);

        $this->assertSame(AppStudioExport::STATE_SUCCEEDED, $done->state);
        $this->assertSame(64, strlen((string) $done->source_tree_sha256));
        $this->assertSame((string) $revision->manifest_sha256, $done->manifest_sha256);
        $this->assertNotNull($done->archive_path);
        Storage::disk('app_studio')->assertExists($done->archive_path);
        Storage::disk('app_studio')->assertExists(dirname($done->archive_path) . '/merchant-export.json');
        $this->assertGreaterThan(0, (int) $done->file_count);
    }

    public function test_an_archive_the_disk_did_not_take_is_not_called_ready(): void
    {
        // The folder cannot be made; the file cannot be written.
        foreach (['v1' => 'exports', 'v2' => 'exports/%d/source.zip/taken'] as $version => $obstacle) {
            [$export, $revision] = $this->claimedExport($version);
            Storage::disk('app_studio')->put(sprintf("app-studio/{$export->project_id}/{$obstacle}", $export->id), 'in the way');
            $fake = new FakeGeneratorInvoker(0, false, '', function (GeneratorRequest $req) use ($revision, $version) {
                $this->writeValidArchive($req->zipPath, (string) $revision->manifest_sha256, templateVersion: $version);
            });

            $done = $this->runner($fake)->run((int) $export->id);
            $this->assertSame(AppStudioExport::STATE_FAILED, $done->state, $version);
            $this->assertSame('platform_error', $done->failure_class, $version);
            $this->assertSame('archive_not_stored', $done->last_error, $version);
            $this->assertNull($done->archive_path, $version);
        }
    }

    public function test_a_generator_input_error_fails_input_invalid(): void
    {
        [$export] = $this->claimedExport();
        $fake = new FakeGeneratorInvoker(1, false, 'icon_too_small');

        $done = $this->runner($fake)->run((int) $export->id);
        $this->assertSame(AppStudioExport::STATE_FAILED, $done->state);
        $this->assertSame('input_invalid', $done->failure_class);
        $this->assertNull($done->dedupe_key, 'a failed export must release its dedupe key.');
    }

    public function test_a_timeout_fails_platform_error(): void
    {
        [$export] = $this->claimedExport();
        $fake = new FakeGeneratorInvoker(2, true, 'timeout');

        $done = $this->runner($fake)->run((int) $export->id);
        $this->assertSame(AppStudioExport::STATE_FAILED, $done->state);
        $this->assertSame('platform_error', $done->failure_class);
    }

    public function test_a_missing_output_fails_platform_error(): void
    {
        [$export] = $this->claimedExport();
        // exit 0 but the fake writes NO archive.
        $fake = new FakeGeneratorInvoker(0, false, '');

        $done = $this->runner($fake)->run((int) $export->id);
        $this->assertSame(AppStudioExport::STATE_FAILED, $done->state);
        $this->assertSame('platform_error', $done->failure_class);
        $this->assertSame('missing_output', $done->last_error);
    }

    public function test_an_archive_that_fails_verification_is_integrity_mismatch(): void
    {
        [$export, $revision] = $this->claimedExport();
        $manifestSha = (string) $revision->manifest_sha256;

        // exit 0, but the archive's claimed tree hash is wrong.
        $fake = new FakeGeneratorInvoker(0, false, '', function (GeneratorRequest $req) use ($manifestSha) {
            $this->writeValidArchive($req->zipPath, $manifestSha, corruptTree: true);
        });

        $done = $this->runner($fake)->run((int) $export->id);
        $this->assertSame(AppStudioExport::STATE_FAILED, $done->state);
        $this->assertSame('integrity_mismatch', $done->failure_class);
        // Nothing was stored for a failed verification.
        $this->assertNull($done->archive_path);
    }

    public function test_a_missing_template_version_fails_platform_error(): void
    {
        // No template version row created.
        [$export] = $this->claimedExport(templateVersion: null);
        $fake = new FakeGeneratorInvoker(0, false, '');

        $done = $this->runner($fake)->run((int) $export->id);
        $this->assertSame(AppStudioExport::STATE_FAILED, $done->state);
        $this->assertSame('platform_error', $done->failure_class);
        $this->assertSame('template_unavailable', $done->last_error);
    }
}
