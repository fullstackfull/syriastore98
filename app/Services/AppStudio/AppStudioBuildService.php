<?php

namespace App\Services\AppStudio;

use App\Models\AppStudioCheck;
use App\Models\AppStudioExport;
use App\Models\AppStudioTemplateVersion;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Phase 07 App Builder (Amendment 04, AB-03 slice 2c-i) — the build-pipeline persistence: a project's
 * `--check` results now, and the export request/result machine in slice 2c-ii.
 *
 * TENANCY: a check belongs to a project, so every check method authorises the project through
 * {@see AppStudioProjectService::findForStore()} (the explicit 403; the scope is never the only guard)
 * and reaches checks only through the authorised `$project->id`. A check id is never bound from request
 * input. Template versions are a PLATFORM registry (no store), read-only from here.
 */
class AppStudioBuildService
{
    public function __construct(private readonly AppStudioProjectService $projects)
    {
    }

    /**
     * Open a `pending` check for a caller-owned project's draft digest. The worker later finishes it
     * (slice 2c-ii / AB-05). `project_id` and `requested_by` are stamped by the service, never filled.
     */
    public function openCheck(int $projectId, int $callerStoreId, string $draftSha256, ?string $templateVersion = null, ?string $generatorVersion = null, ?int $userId = null): AppStudioCheck
    {
        $project = $this->projects->findForStore($projectId, $callerStoreId);

        $check = new AppStudioCheck();
        $check->project_id = (int) $project->id;
        $check->draft_sha256 = $draftSha256;
        $check->template_version = $templateVersion;
        $check->generator_version = $generatorVersion;
        $check->state = AppStudioCheck::STATE_PENDING;
        $check->requested_by = $userId;
        $check->save();

        return $check;
    }

    /**
     * Finish a caller-owned check with its verdict and issues (code/field/severity only). Refused (403)
     * for a check of another tenant's project, and (404) for a check id that is not this project's.
     * The model's own guard refuses finishing a check twice.
     *
     * @param  array<int,array<string,mixed>>  $issues
     */
    public function finishCheck(int $projectId, int $callerStoreId, int $checkId, string $state, array $issues = []): AppStudioCheck
    {
        $project = $this->projects->findForStore($projectId, $callerStoreId);

        // Constrain the verdict to the known set so an arbitrary string cannot be persisted (and, on
        // MySQL, silently truncated into `state`'s 16 chars — the type-affinity trap SQLite hides).
        abort_unless(
            in_array($state, [AppStudioCheck::STATE_PASSED, AppStudioCheck::STATE_FAILED, AppStudioCheck::STATE_PENDING], true),
            422,
            'Unknown check state.'
        );

        $check = AppStudioCheck::where('project_id', $project->id)->find($checkId);
        abort_if($check === null, 404);

        $check->state = $state;
        $check->issues_json = $this->sanitiseIssues($issues);
        $check->finished_at = now();
        $check->save();

        return $check;
    }

    /** The most recent check of a caller-owned project, or null. */
    public function latestCheckForStore(int $projectId, int $callerStoreId): ?AppStudioCheck
    {
        $project = $this->projects->findForStore($projectId, $callerStoreId);

        return AppStudioCheck::where('project_id', $project->id)->orderByDesc('id')->first();
    }

    /** Every check of a caller-owned project, newest first. */
    public function checksForStore(int $projectId, int $callerStoreId)
    {
        $project = $this->projects->findForStore($projectId, $callerStoreId);

        return AppStudioCheck::where('project_id', $project->id)->orderByDesc('id')->get();
    }

    /**
     * The usable (supported, or deprecated-but-still-buildable) version of a template, newest release
     * first, or null. A PLATFORM read — no tenant is involved; a merchant cannot pick a `draft` or
     * `withdrawn` version.
     */
    public function usableTemplateVersion(string $templateId): ?AppStudioTemplateVersion
    {
        return AppStudioTemplateVersion::where('template_id', $templateId)
            ->whereIn('status', [AppStudioTemplateVersion::STATUS_SUPPORTED, AppStudioTemplateVersion::STATUS_DEPRECATED])
            ->orderByDesc('released_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Request a generation of a caller-owned project's revision against a template version (design
     * §4.1/§4.2 I-3). Both the project AND the revision are authorised (the revision must belong to the
     * caller's project — `revisionForStore` 403s otherwise), so an export can never be minted against
     * another tenant's revision. Idempotent: a live export (`queued`/`claimed`/`running`/`succeeded`)
     * with the same `(revision, template version, generator version)` is returned rather than duplicated;
     * a prior failed/expired one carries a NULL `dedupe_key` and so never blocks a fresh request, and a
     * succeeded one whose archive is gone is expired here. Another revision is refused (409 `busy`) while
     * a build of the project waits or runs.
     */
    public function requestExport(int $projectId, int $callerStoreId, int $revisionId, string $templateVersion, string $generatorVersion, ?int $userId = null): AppStudioExport
    {
        $project = $this->projects->findForStore($projectId, $callerStoreId);
        // Authorise the revision THROUGH the owned project — a foreign/cross-project revision id is refused.
        $revision = $this->projects->revisionForStore((int) $project->id, $callerStoreId, $revisionId);

        $key = AppStudioExport::dedupeKey((int) $revision->id, $templateVersion, $generatorVersion);

        return DB::transaction(function () use ($project, $revision, $templateVersion, $generatorVersion, $userId, $key) {
            $existing = AppStudioExport::where('dedupe_key', $key)->first();
            if ($existing !== null && in_array($existing->state, AppStudioExport::LIVE_STATES, true)) {
                if ($existing->state !== AppStudioExport::STATE_SUCCEEDED || $this->disk()->exists((string) $existing->archive_path)) {
                    return $existing;
                }
                $this->expireExport((int) $existing->id);
            }
            abort_if(AppStudioExport::inFlight((int) $project->id), 409, 'busy');

            $export = new AppStudioExport();
            $export->project_id = (int) $project->id;
            $export->revision_id = (int) $revision->id;
            $export->template_version = $templateVersion;
            $export->generator_version = $generatorVersion;
            $export->state = AppStudioExport::STATE_QUEUED;
            $export->dedupe_key = $key;
            $export->attempts = 0;
            $export->deliver_after = now();
            $export->requested_by = $userId;
            $export->save();

            $this->recordEvent((int) $export->id, null, AppStudioExport::STATE_QUEUED, 'merchant', $userId, 'requested');

            return $export;
        });
    }

    /** One export of a caller-owned project (scoped lookup → a cross-project export id is a 404). */
    public function exportForStore(int $projectId, int $callerStoreId, int $exportId): AppStudioExport
    {
        $project = $this->projects->findForStore($projectId, $callerStoreId);

        $export = AppStudioExport::where('project_id', $project->id)->find($exportId);
        abort_if($export === null, 404);

        return $export;
    }

    /** Every export of a caller-owned project, newest first. */
    public function exportsForStore(int $projectId, int $callerStoreId)
    {
        $project = $this->projects->findForStore($projectId, $callerStoreId);

        return AppStudioExport::where('project_id', $project->id)->orderByDesc('id')->get();
    }

    /**
     * The append-only transition log of a caller-owned export (AB-04 job-progress door), oldest first.
     * The export is authorised THROUGH its owned project first ({@see exportForStore}, 403/404), so a
     * cross-tenant or cross-project export id never reaches the event query. Each row carries only short
     * codes (from/to state, actor type, a `detail` code) — never content or a secret (§4.5/§5.7).
     *
     * @return \Illuminate\Support\Collection<int,object>
     */
    public function exportEventsForStore(int $projectId, int $callerStoreId, int $exportId): \Illuminate\Support\Collection
    {
        $export = $this->exportForStore($projectId, $callerStoreId, $exportId);

        return DB::table('app_studio_export_events')
            ->where('export_id', $export->id)
            ->orderBy('id')
            ->get(['id', 'from_state', 'to_state', 'actor_type', 'detail', 'created_at']);
    }

    /**
     * Record one authorized internal download of a VERIFIED export (AB-04 download door): bump the
     * download counter and append a `downloaded` audit event. NOT a state transition — a succeeded
     * export stays succeeded — so it is written directly rather than through {@see transition()}; the
     * counter is a query-builder increment (it never changes the write-once result hashes the model
     * guards, and `AppStudioExport` is not `Cachable`, so no stale read follows). The CALLER authorises
     * ownership and re-verifies the archive BEFORE calling this; this method mints no access of its own.
     */
    public function recordDownload(int $exportId, ?int $userId = null): void
    {
        DB::transaction(function () use ($exportId, $userId) {
            AppStudioExport::query()->whereKey($exportId)->increment('download_count');
            $this->recordEvent($exportId, AppStudioExport::STATE_SUCCEEDED, AppStudioExport::STATE_SUCCEEDED, 'merchant', $userId, 'downloaded');
        });
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Worker transitions (AB-05). These operate on the platform queue by export id — the worker is
     * trusted infrastructure, not a tenant principal — and are NOT reachable from a merchant door.
     * Each records an append-only event (I-8) and enforces the allowed state machine. On terminal
     * failure/expiry `dedupe_key` is cleared to NULL so a fresh request is not blocked (I-3); on
     * success the result hashes are written once (I-4, the model guard enforces once-only).
     * ---------------------------------------------------------------------------------------------
     */

    private const TRANSITIONS = [
        AppStudioExport::STATE_QUEUED => [AppStudioExport::STATE_CLAIMED, AppStudioExport::STATE_FAILED],
        // RUNNING -> QUEUED is the lease-recovery path (a worker died mid-run); otherwise RUNNING is terminal-bound.
        AppStudioExport::STATE_CLAIMED => [AppStudioExport::STATE_RUNNING, AppStudioExport::STATE_FAILED, AppStudioExport::STATE_QUEUED],
        AppStudioExport::STATE_RUNNING => [AppStudioExport::STATE_SUCCEEDED, AppStudioExport::STATE_FAILED, AppStudioExport::STATE_QUEUED],
        AppStudioExport::STATE_SUCCEEDED => [AppStudioExport::STATE_EXPIRED],
    ];

    /** The default attempt ceiling before an expired lease fails for good (§5.1). */
    public const MAX_ATTEMPTS = 3;

    public function claimExport(int $exportId, int $workerId, int $leaseSeconds = 600): AppStudioExport
    {
        return $this->transition($exportId, AppStudioExport::STATE_CLAIMED, 'worker', $workerId, 'claimed', function (AppStudioExport $e) use ($workerId, $leaseSeconds) {
            $e->claimed_by = $workerId;
            $e->lease_expires_at = now()->addSeconds($leaseSeconds);
            $e->attempts = (int) $e->attempts + 1;
        });
    }

    /**
     * Claim the next runnable export for a worker, or null if none. FAIRNESS (§5.1): the oldest queued
     * export whose `deliver_after` has arrived AND whose project has NO export already claimed/running
     * (one running export per project). The pick-then-claim is wrapped in a transaction; true atomicity
     * against two workers is a MySQL concern (`lockForUpdate` is a no-op on SQLite, CLAUDE.md §1), and
     * the production drain uses an atomic `UPDATE ... WHERE state='queued'` — this method is the portable
     * claim routine both the scheduler and a future queue worker share.
     */
    public function claimNext(int $workerId, int $leaseSeconds = 600): ?AppStudioExport
    {
        return DB::transaction(function () use ($workerId, $leaseSeconds) {
            $busyProjects = AppStudioExport::query()
                ->whereIn('state', [AppStudioExport::STATE_CLAIMED, AppStudioExport::STATE_RUNNING])
                ->pluck('project_id')
                ->all();

            $next = AppStudioExport::query()
                ->where('state', AppStudioExport::STATE_QUEUED)
                ->where(function ($q) {
                    $q->whereNull('deliver_after')->orWhere('deliver_after', '<=', now());
                })
                ->when($busyProjects !== [], fn ($q) => $q->whereNotIn('project_id', $busyProjects))
                ->orderBy('id')
                ->first();

            if ($next === null) {
                return null;
            }

            return $this->claimExport((int) $next->id, $workerId, $leaseSeconds);
        });
    }

    /**
     * Return exports whose lease has expired back to the queue (a worker died), or fail them for good
     * once the attempt ceiling is reached (§5.1). Only `platform_error`-class interruptions are retried;
     * a definite failure is not reached here (the runner fails those directly). Returns the number acted
     * on.
     */
    public function requeueExpiredLeases(int $maxAttempts = self::MAX_ATTEMPTS): int
    {
        $stuck = AppStudioExport::query()
            ->whereIn('state', [AppStudioExport::STATE_CLAIMED, AppStudioExport::STATE_RUNNING])
            ->whereNotNull('lease_expires_at')
            ->where('lease_expires_at', '<', now())
            ->orderBy('id')
            ->get();

        $acted = 0;
        foreach ($stuck as $export) {
            if ((int) $export->attempts >= $maxAttempts) {
                $this->failExport((int) $export->id, 'platform_error', 'lease_exhausted');
            } else {
                $backoff = now()->addSeconds(60 * (int) $export->attempts);
                $this->transition((int) $export->id, AppStudioExport::STATE_QUEUED, 'system', null, 'lease_expired', function (AppStudioExport $e) use ($backoff) {
                    $e->claimed_by = null;
                    $e->lease_expires_at = null;
                    $e->started_at = null;
                    $e->deliver_after = $backoff;
                });
            }
            $acted++;
        }

        return $acted;
    }

    public function startExport(int $exportId): AppStudioExport
    {
        return $this->transition($exportId, AppStudioExport::STATE_RUNNING, 'worker', null, 'running', function (AppStudioExport $e) {
            $e->started_at = now();
        });
    }

    /**
     * @param  array<string,mixed>  $result  manifest_sha256, template_tree_sha256, source_tree_sha256,
     *                                        archive_sha256, archive_size, archive_path, file_count, expires_at
     */
    public function succeedExport(int $exportId, array $result): AppStudioExport
    {
        return $this->transition($exportId, AppStudioExport::STATE_SUCCEEDED, 'worker', null, 'succeeded', function (AppStudioExport $e) use ($result) {
            $e->manifest_sha256 = $result['manifest_sha256'] ?? null;
            $e->template_tree_sha256 = $result['template_tree_sha256'] ?? null;
            $e->source_tree_sha256 = $result['source_tree_sha256'] ?? null;
            $e->archive_sha256 = $result['archive_sha256'] ?? null;
            $e->archive_size = $result['archive_size'] ?? null;
            $e->archive_path = $result['archive_path'] ?? null;
            $e->file_count = $result['file_count'] ?? null;
            $e->finished_at = now();
            $e->expires_at = $result['expires_at'] ?? now()->addDays(30);
            // dedupe_key is KEPT while succeeded (a repeat request returns this export).
        });
    }

    public function failExport(int $exportId, string $failureClass, ?string $lastError = null): AppStudioExport
    {
        return $this->transition($exportId, AppStudioExport::STATE_FAILED, 'worker', null, $failureClass, function (AppStudioExport $e) use ($failureClass, $lastError) {
            $e->failure_class = mb_substr($failureClass, 0, 48);
            $e->last_error = $lastError === null ? null : mb_substr($lastError, 0, 191);
            $e->finished_at = now();
            // I-3: a failed export releases its dedupe_key so a retry is not blocked.
            $e->dedupe_key = null;
        });
    }

    public function expireExport(int $exportId): AppStudioExport
    {
        return $this->transition($exportId, AppStudioExport::STATE_EXPIRED, 'system', null, 'expired', function (AppStudioExport $e) {
            $e->dedupe_key = null;
        });
    }

    /**
     * Retention (§6.2): expire succeeded exports whose archive has passed its `expires_at`, deleting the
     * stored archive bytes — but ALWAYS keep the latest `$keepPerProject` successful exports per project
     * (so a merchant's most recent builds survive even once "old"). The row is kept (`expired`) for its
     * audit/hash history; only the blob directory is removed. Returns the number pruned.
     *
     * A platform/retention operation (scheduled, not merchant-reachable). It never deletes a revision,
     * an asset, or the export row itself — only the large, reproducible archive.
     */
    public function pruneExpiredExports(int $keepPerProject = 2): int
    {
        return AppStudioExport::query()
            ->where('state', AppStudioExport::STATE_SUCCEEDED)
            ->distinct()
            ->pluck('project_id')
            ->sum(fn ($projectId) => $this->pruneProject((int) $projectId, $keepPerProject));
    }

    /**
     * The same for one project, and also those past its newest `app_studio.max_project_archives` however
     * young they are: a merchant can ask for a build every few minutes, and each archive is megabytes.
     */
    public function pruneProject(int $projectId, int $keepPerProject = 2): int
    {
        $most = max($keepPerProject, (int) config('app_studio.max_project_archives'));
        $stale = AppStudioExport::query()
            ->where('project_id', $projectId)
            ->where('state', AppStudioExport::STATE_SUCCEEDED)
            ->orderByDesc('id')
            ->get()
            ->filter(static fn (AppStudioExport $export, int $newer) => $newer >= $most
                || ($newer >= $keepPerProject && $export->expires_at?->isPast()));

        foreach ($stale as $export) {
            $this->deleteArchive($export);
            $this->expireExport((int) $export->id);
        }

        return $stale->count();
    }

    /** Remove an export's stored archive directory from the private disk (idempotent). */
    private function deleteArchive(AppStudioExport $export): void
    {
        $path = (string) $export->archive_path;
        if ($path === '') {
            return;
        }
        $dir = dirname($path);
        if ($this->disk()->exists($dir)) {
            $this->disk()->deleteDirectory($dir);
        }
    }

    private function disk(): Filesystem
    {
        return Storage::disk((string) config('app_studio.disk', 'app_studio'));
    }

    /**
     * Apply a state transition if the state machine allows it (else throw — a worker bug, not a tenant
     * action), mutate the row through the given closure, and record the append-only event.
     */
    private function transition(int $exportId, string $to, string $actorType, ?int $actorId, string $detail, callable $mutate): AppStudioExport
    {
        return DB::transaction(function () use ($exportId, $to, $actorType, $actorId, $detail, $mutate) {
            $export = AppStudioExport::findOrFail($exportId);
            $from = (string) $export->state;

            $allowed = self::TRANSITIONS[$from] ?? [];
            if (! in_array($to, $allowed, true)) {
                throw new RuntimeException("app_studio_exports cannot move {$from} -> {$to}.");
            }

            $mutate($export);
            $export->state = $to;
            $export->save();

            $this->recordEvent($exportId, $from, $to, $actorType, $actorId, $detail);

            return $export;
        });
    }

    /** Append one transition to the export's event log (I-8; detail is a short code, never content). */
    private function recordEvent(int $exportId, ?string $from, string $to, string $actorType, ?int $actorId, ?string $detail): void
    {
        DB::table('app_studio_export_events')->insert([
            'export_id' => $exportId,
            'from_state' => $from,
            'to_state' => $to,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'detail' => $detail === null ? null : mb_substr($detail, 0, 191),
            'created_at' => now(),
        ]);
    }

    /**
     * Keep only code/field/severity on each issue — never any free text that could carry manifest
     * content or a secret (§4.5).
     *
     * @param  array<int,array<string,mixed>>  $issues
     * @return array<int,array<string,string>>
     */
    private function sanitiseIssues(array $issues): array
    {
        $clean = [];
        foreach ($issues as $issue) {
            if (! is_array($issue)) {
                continue;
            }
            $clean[] = [
                'code' => (string) ($issue['code'] ?? ''),
                'field' => (string) ($issue['field'] ?? ''),
                'severity' => (string) ($issue['severity'] ?? ''),
            ];
        }

        return $clean;
    }
}
