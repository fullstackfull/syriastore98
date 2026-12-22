<?php

namespace App\Services\AppStudio;

use App\Models\AppStudioExport;
use App\Models\AppStudioRevision;
use App\Models\AppStudioTemplateVersion;
use App\Services\AppStudio\Generator\GeneratorInvoker;
use App\Services\AppStudio\Generator\GeneratorRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemException;
use Illuminate\Support\Str;
use Throwable;
use ZipArchive;

/**
 * Phase 07 App Builder (Amendment 04, AB-05b) — runs ONE claimed export end to end (design §5.3/§5.5):
 * materialise the revision's inputs in a fresh scratch directory, invoke the generator through the
 * {@see GeneratorInvoker} boundary, map the outcome, VERIFY the archive with {@see ExportVerifier}
 * before accepting anything, store the archive on the private disk, and transition the export — then
 * clean up the scratch directory whatever happened.
 *
 * THIS IS A PLATFORM/WORKER OPERATION, not a merchant door. It is driven by the drain command / queue
 * worker on an export the claim routine has already secured; it takes an export id, never request input,
 * and makes no tenant decision of its own — the export was authorised to its owner at `requestExport`
 * time and its identity (project, revision, template) is immutable (I-3). No secret is read or written
 * (§5.7): only hashes, sizes, a private path and state.
 *
 * "No success before artifact verification" (§5.5): an export becomes `succeeded` ONLY after the
 * verifier passes on a stored archive; every other path is a typed failure class.
 */
class AppStudioExportRunner
{
    public function __construct(
        private readonly AppStudioBuildService $build,
        private readonly GeneratorInvoker $invoker,
        private readonly ExportVerifier $verifier,
        private readonly AppStudioAssetBlobs $blobs = new AppStudioAssetBlobs(),
        private readonly WhiteLabelTemplate $templates = new WhiteLabelTemplate(),
    ) {
    }

    /** Run a claimed export. Returns the export in its terminal state (succeeded or failed). */
    public function run(int $exportId): AppStudioExport
    {
        $export = AppStudioExport::findOrFail($exportId);

        // claimed -> running (the drain claimed it; if it is not claimable the state machine throws).
        $this->build->startExport($exportId);
        $export->refresh();

        $scratch = $this->scratchBase() . '/' . $exportId . '-' . Str::random(8);

        try {
            $tv = AppStudioTemplateVersion::where('template_id', (string) config('app_studio.template_id'))
                ->where('version', (string) $export->template_version)
                ->first();
            $templateRoot = $tv === null ? null : $this->templates->rootFor((string) $tv->template_id, (string) $tv->version);

            if ($tv === null || ! $tv->isUsable() || $templateRoot === null) {
                return $this->fail($exportId, AppStudioExport::STATE_FAILED, 'platform_error', 'template_unavailable');
            }

            $revision = AppStudioRevision::findOrFail((int) $export->revision_id);

            // Materialise a fresh in/ and out/.
            $inDir = $scratch . '/in';
            $bundleDir = $inDir . '/bundle';
            $outDir = $scratch . '/out';
            File::ensureDirectoryExists($bundleDir, 0700);
            File::ensureDirectoryExists($outDir, 0700);

            File::put($inDir . '/merchant.manifest.json', (string) $revision->manifest_json);
            if (! $this->materialiseBundle((int) $revision->id, $bundleDir)) {
                return $this->fail($exportId, AppStudioExport::STATE_FAILED, 'platform_error', 'asset_unavailable');
            }

            $zipPath = $outDir . '/source.zip';
            $request = new GeneratorRequest(
                templateRoot: $templateRoot,
                manifestPath: $inDir . '/merchant.manifest.json',
                bundleDir: $bundleDir,
                outTreeDir: $outDir . '/tree',
                zipPath: $zipPath,
                timeoutSeconds: (int) config('app_studio.generation_timeout_seconds', 180),
            );

            $result = $this->invoker->generate($request);

            // Outcome mapping (§5.3).
            if ($result->timedOut) {
                return $this->fail($exportId, AppStudioExport::STATE_FAILED, 'platform_error', 'timeout');
            }
            if ($result->exitCode === 1) {
                // exit 1 = merchant-input issues (the common case). Template-defect disambiguation needs
                // the generator's --report-json (requested follow-up); until then input_invalid.
                return $this->fail($exportId, AppStudioExport::STATE_FAILED, 'input_invalid', $result->codeDigest ?: 'input_invalid');
            }
            if ($result->exitCode !== 0) {
                return $this->fail($exportId, AppStudioExport::STATE_FAILED, 'platform_error', $result->codeDigest ?: 'generator_error');
            }
            if (! is_file($zipPath)) {
                return $this->fail($exportId, AppStudioExport::STATE_FAILED, 'platform_error', 'missing_output');
            }

            // Verify BEFORE accepting anything (§5.5).
            $verification = $this->verifier->verify($zipPath, [
                'template_id' => (string) $tv->template_id,
                'template_version' => (string) $tv->version,
                'template_tree_sha256' => (string) $tv->tree_sha256,
                'manifest_sha256' => (string) $revision->manifest_sha256,
                'generator_version' => (string) $tv->generator_version,
                'expected_source_tree_sha256' => $export->source_tree_sha256,
            ]);

            if (! $verification->ok) {
                return $this->fail($exportId, AppStudioExport::STATE_FAILED, (string) $verification->failureClass, (string) $verification->code);
            }

            // Store the archive and its metadata on the PRIVATE disk only after verification passed.
            $archiveRel = "app-studio/{$export->project_id}/exports/{$exportId}/source.zip";
            if (! $this->storeArchive($zipPath, $archiveRel)) {
                return $this->fail($exportId, AppStudioExport::STATE_FAILED, 'platform_error', 'archive_not_stored');
            }

            return $this->build->succeedExport($exportId, [
                'manifest_sha256' => (string) $revision->manifest_sha256,
                'template_tree_sha256' => (string) $tv->tree_sha256,
                'source_tree_sha256' => $verification->sourceTreeSha256,
                'archive_sha256' => hash_file('sha256', $zipPath),
                'archive_size' => filesize($zipPath) ?: 0,
                'archive_path' => $archiveRel,
                'file_count' => $this->countEntries($zipPath),
                'expires_at' => now()->addDays((int) config('app_studio.export_retention_days', 30)),
            ]);
        } catch (Throwable) {
            // Never leak an exception message into the row (§5.7).
            return $this->fail($exportId, AppStudioExport::STATE_FAILED, 'platform_error', 'runner_exception');
        } finally {
            if (is_dir($scratch)) {
                File::deleteDirectory($scratch);
            }
        }
    }

    /**
     * Copy the revision's files into the bundle at their safe bundle paths. A binding without a path
     * records an upload the files were made from and is not itself a file of the bundle. False when a
     * blob is missing or is no longer the bytes that were frozen: that is a platform fault, and skipping
     * the file would blame the merchant for it.
     */
    private function materialiseBundle(int $revisionId, string $bundleDir): bool
    {
        $rows = DB::table('app_studio_revision_assets')
            ->join('app_studio_assets', 'app_studio_revision_assets.asset_id', '=', 'app_studio_assets.id')
            ->where('app_studio_revision_assets.revision_id', $revisionId)
            ->whereNotNull('app_studio_revision_assets.bundle_path')
            ->get(['app_studio_revision_assets.bundle_path', 'app_studio_assets.storage_path', 'app_studio_assets.sha256']);

        foreach ($rows as $row) {
            $relative = (string) $row->bundle_path;
            // Defence in depth: never let a stored bundle_path escape the bundle directory.
            $bytes = $this->isSafeRelative($relative)
                ? $this->blobs->read((string) $row->storage_path, (string) $row->sha256)
                : null;
            if ($bytes === null) {
                return false;
            }
            $target = $bundleDir . '/' . $relative;
            File::ensureDirectoryExists(dirname($target), 0700);
            File::put($target, $bytes);
        }

        return true;
    }

    /** False when the disk did not take the archive: a build must not be called ready without its file. */
    private function storeArchive(string $zipPath, string $archiveRel): bool
    {
        $stream = fopen($zipPath, 'r');
        try {
            $stored = Storage::disk('app_studio')->writeStream($archiveRel, $stream);
        } catch (FilesystemException) {
            $stored = false;
        }
        if (is_resource($stream)) {
            fclose($stream);
        }
        if (! $stored) {
            Storage::disk('app_studio')->deleteDirectory(dirname($archiveRel)); // whatever part of it was written

            return false;
        }

        // A copy of merchant-export.json alongside the archive (§6.1), for offline verification.
        $zip = new ZipArchive();
        if ($zip->open($zipPath) === true) {
            $meta = $zip->getFromName('merchant-export.json');
            $zip->close();
            if ($meta !== false) {
                Storage::disk('app_studio')->put(dirname($archiveRel) . '/merchant-export.json', $meta);
            }
        }

        return true;
    }

    private function countEntries(string $zipPath): int
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            return 0;
        }
        $n = $zip->numFiles;
        $zip->close();

        return $n;
    }

    private function fail(int $exportId, string $_terminal, string $failureClass, string $code): AppStudioExport
    {
        return $this->build->failExport($exportId, $failureClass, $code);
    }

    /** Remove the working folders of runs that were killed: each holds a whole app. Returns how many. */
    public function sweepScratch(): int
    {
        $base = $this->scratchBase();
        $left = array_filter(
            is_dir($base) ? File::directories($base) : [],
            static fn (string $folder) => filemtime($folder) < now()->subDay()->getTimestamp()
        );

        return count(array_filter($left, File::deleteDirectory(...)));
    }

    private function scratchBase(): string
    {
        return (string) (config('app_studio.scratch_base') ?: storage_path('app/private/app-studio-scratch'));
    }

    private function isSafeRelative(string $path): bool
    {
        if ($path === '' || str_contains($path, '\\') || str_starts_with($path, '/')) {
            return false;
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }
}
