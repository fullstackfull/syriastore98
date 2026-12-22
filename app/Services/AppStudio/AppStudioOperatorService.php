<?php

namespace App\Services\AppStudio;

use App\Models\AppStudioExport;
use App\Models\AppStudioProject;
use App\Models\AppStudioTemplateVersion;
use App\Models\AuditLog;
use App\Models\User;
use App\Policies\UserPolicy;
use Illuminate\Support\Carbon;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Phase 07 App Builder (Amendment 04, AB-06) — PLATFORM-WIDE, OPERATOR-ONLY App Builder operations.
 *
 * Every read here is DELIBERATELY cross-tenant: the caller is the platform operator, whose role already
 * spans tenants (AB-06 "operator visibility within existing RBAC/tenant boundaries"). The controller
 * MUST gate every entry on `UserPolicy::isOperator()` (operator-first) and refuse every
 * merchant/customer/driver principal BEFORE calling this service — no method here re-reads a tenant.
 *
 * SECRET-FREE (Amendment 04 §5): ids, versions, public tree/image digests, states, failure CLASSES,
 * bounded short error codes, counts and timestamps only — never manifest content, a Firebase value, a
 * signing secret, or an archive path/blob.
 *
 * NO RAW SQL: aggregates are computed with Eloquent collections, so this service adds nothing to the
 * raw-query / literal-table tenancy inventories (CLAUDE.md §3 census discipline).
 *
 * The template-version registry is PLATFORM-level (no `store_id`); it is read and status-managed here,
 * which is the one place a template version is written outside a migration/seeder.
 */
class AppStudioOperatorService
{
    /** The statuses this operator door may MOVE a version to (I-6 is forward-only; the model enforces it). */
    private const SETTABLE_STATUSES = [
        AppStudioTemplateVersion::STATUS_SUPPORTED,
        AppStudioTemplateVersion::STATUS_DEPRECATED,
        AppStudioTemplateVersion::STATUS_WITHDRAWN,
    ];

    /** The AuditLog action for an operator template-version status change (queried by the audit door). */
    public const AUDIT_TEMPLATE_STATUS = 'app_studio.template_version.status';

    /**
     * Every template version, newest release first, as secret-free summaries.
     *
     * @return array<int,array<string,mixed>>
     */
    public function templateVersions(int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));

        return AppStudioTemplateVersion::query()
            ->orderByDesc('released_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (AppStudioTemplateVersion $v) => $this->versionSummary($v))
            ->all();
    }

    /**
     * Set a template version's status (operator action). The version id is a PLATFORM resource and the
     * caller is the operator, so it is taken from the route — there is no tenant to confuse it with.
     *
     * Only the three forward statuses are accepted; `draft` is reached only by creating a version, never
     * by moving back to it. A backward move or a frozen-field change is refused by the model's `booted`
     * guard (I-6); this surfaces it as a 422 rather than a 500. The change is recorded in the AuditLog.
     *
     * @throws HttpException 404 (no such version), 422 (invalid/rejected status)
     */
    public function setTemplateVersionStatus(int $versionId, string $status, ?User $actor = null): AppStudioTemplateVersion
    {
        $version = AppStudioTemplateVersion::find($versionId);
        if ($version === null) {
            throw new HttpException(404, 'not_found');
        }

        if (! in_array($status, self::SETTABLE_STATUSES, true)) {
            throw new HttpException(422, 'invalid_status');
        }

        $from = (string) $version->status;
        if ($from === $status) {
            return $version; // idempotent; nothing to record.
        }

        try {
            $version->status = $status;
            $version->save();
        } catch (RuntimeException $e) {
            // The model's forward-only / frozen-field guard (I-6) refuses backward or illegal moves.
            throw new HttpException(422, 'forward_only');
        }

        AuditLog::record(
            self::AUDIT_TEMPLATE_STATUS,
            $version,
            ['status' => $from],
            ['status' => $status, 'template_id' => (string) $version->template_id, 'version' => (string) $version->version],
            $actor
        );

        return $version;
    }

    /**
     * Generator health + export queue / worker monitoring.
     *
     * @return array<string,mixed>
     */
    public function queueHealth(): array
    {
        $now = Carbon::now();

        $byState = $this->exportsByState();

        // Depth: queued exports whose deliver_after has arrived (runnable now) vs all queued.
        $queuedReady = AppStudioExport::query()
            ->where('state', AppStudioExport::STATE_QUEUED)
            ->where(function ($q) use ($now) {
                $q->whereNull('deliver_after')->orWhere('deliver_after', '<=', $now);
            })
            ->count();
        $queuedTotal = (int) ($byState[AppStudioExport::STATE_QUEUED] ?? 0);

        // In-flight: claimed or running, with lease detail (an expired lease is a stuck worker).
        $inFlight = AppStudioExport::query()
            ->whereIn('state', [AppStudioExport::STATE_CLAIMED, AppStudioExport::STATE_RUNNING])
            ->orderBy('id')
            ->get();

        $inFlightDetail = [];
        $stuck = 0;
        foreach ($inFlight as $export) {
            $lease = $export->lease_expires_at;
            $expired = $lease !== null && $lease->isPast();
            if ($expired) {
                $stuck++;
            }
            $inFlightDetail[] = [
                'export_id' => (int) $export->id,
                'project_id' => (int) $export->project_id,
                'state' => (string) $export->state,
                'attempts' => (int) $export->attempts,
                'claimed_by' => $export->claimed_by === null ? null : (int) $export->claimed_by,
                'lease_expires_at' => optional($lease)->toIso8601String(),
                'lease_expired' => $expired,
                'started_at' => optional($export->started_at)->toIso8601String(),
            ];
        }

        // Last drain: the most recent export to reach a terminal state (succeeded/failed), as a signal.
        $lastFinished = AppStudioExport::query()
            ->whereNotNull('finished_at')
            ->orderByDesc('finished_at')
            ->orderByDesc('id')
            ->first();

        return [
            'generator_configured' => config('app_studio.generator_command') !== null,
            // This host has the source of the version merchants would build now.
            'template_root_configured' => $this->templateIsHere(),
            'queue' => [
                'depth' => $queuedReady,
                'queued_total' => $queuedTotal,
                'in_flight' => (int) $inFlight->count(),
                'stuck_leases' => $stuck,
            ],
            'exports_by_state' => $byState,
            'in_flight_detail' => $inFlightDetail,
            'last_drain' => $lastFinished === null ? null : [
                'export_id' => (int) $lastFinished->id,
                'state' => (string) $lastFinished->state,
                'finished_at' => optional($lastFinished->finished_at)->toIso8601String(),
            ],
            'max_attempts' => \App\Services\AppStudio\AppStudioBuildService::MAX_ATTEMPTS,
        ];
    }

    private function templateIsHere(): bool
    {
        $version = AppStudioTemplateVersion::where('template_id', (string) config('app_studio.template_id'))
            ->whereIn('status', [AppStudioTemplateVersion::STATUS_SUPPORTED, AppStudioTemplateVersion::STATUS_DEPRECATED])
            ->orderByDesc('released_at')->orderByDesc('id')->first();
        $root = $version === null ? null : (new WhiteLabelTemplate())->rootFor((string) $version->template_id, (string) $version->version);

        return $root !== null && is_dir($root);
    }

    /**
     * Recent export jobs with their state and failure diagnostics. NO stack trace or secret leaves here:
     * `failure_class` is a short classification and `last_error` is a bounded short code (the column is
     * `varchar(191)` and the runner writes only short codes), never the generator's raw output. No
     * archive path, dedupe key or hash of secret material.
     *
     * @return array<int,array<string,mixed>>
     */
    public function jobHistory(int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));

        return AppStudioExport::query()
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (AppStudioExport $e) => [
                'export_id' => (int) $e->id,
                'project_id' => (int) $e->project_id,
                'revision_id' => (int) $e->revision_id,
                'template_version' => (string) $e->template_version,
                'generator_version' => (string) $e->generator_version,
                'state' => (string) $e->state,
                'attempts' => (int) $e->attempts,
                'failure_class' => $e->failure_class,
                // Bounded short diagnostic code only; the column is varchar(191) and holds no secret.
                'last_error' => $e->last_error === null ? null : mb_substr((string) $e->last_error, 0, 191),
                'file_count' => $e->file_count === null ? null : (int) $e->file_count,
                'archive_size' => $e->archive_size === null ? null : (int) $e->archive_size,
                'has_archive' => $e->archive_path !== null && $e->archive_path !== '',
                'archive_sha256' => $e->archive_sha256,
                'created_at' => optional($e->created_at)->toIso8601String(),
                'started_at' => optional($e->started_at)->toIso8601String(),
                'finished_at' => optional($e->finished_at)->toIso8601String(),
                'expires_at' => optional($e->expires_at)->toIso8601String(),
            ])
            ->all();
    }

    /**
     * Artifact retention / prune status (§6.2). Counts only — never a path or blob.
     *
     * @return array<string,mixed>
     */
    public function artifactLifecycle(): array
    {
        $now = Carbon::now();

        $succeeded = AppStudioExport::query()->where('state', AppStudioExport::STATE_SUCCEEDED)->count();

        $withArchive = AppStudioExport::query()
            ->where('state', AppStudioExport::STATE_SUCCEEDED)
            ->whereNotNull('archive_path')
            ->where('archive_path', '!=', '')
            ->count();

        $expired = AppStudioExport::query()->where('state', AppStudioExport::STATE_EXPIRED)->count();

        // Succeeded artifacts past their retention window: candidates the prune command would act on
        // (it always keeps the most recent per project, so this is an upper bound, not the exact count).
        $pastRetention = AppStudioExport::query()
            ->where('state', AppStudioExport::STATE_SUCCEEDED)
            ->whereNotNull('archive_path')
            ->where('archive_path', '!=', '')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', $now)
            ->count();

        $totalDownloads = (int) AppStudioExport::query()->sum('download_count');

        return [
            'retention_days' => (int) config('app_studio.export_retention_days'),
            'succeeded' => (int) $succeeded,
            'with_archive' => (int) $withArchive,
            'expired' => (int) $expired,
            'past_retention' => (int) $pastRetention,
            'total_downloads' => $totalDownloads,
        ];
    }

    /**
     * The App Builder audit history: AuditLog rows for App Builder operator actions, newest first.
     * Secret-free: the recorded diffs carry only statuses, ids and versions.
     *
     * @return array<int,array<string,mixed>>
     */
    public function auditHistory(User $operator, int $limit = 50): array
    {
        // Operator-first (CLAUDE.md §1): this AuditLog read is DELIBERATELY platform-wide — the
        // caller is the platform operator, whose role already spans tenants (AB-06). Its control
        // is therefore the PRINCIPAL, not a store predicate, so it is gated here as well as in the
        // calling controller: a non-operator cannot reach this cross-tenant read even if a future
        // caller forgets the guard. `isAbleTo()` alone would refuse the operator, so the operator
        // test comes first exactly as every other operator door in this service does.
        abort_unless(UserPolicy::isOperator($operator), 403);

        $limit = max(1, min(200, $limit));

        return AuditLog::query()
            ->where('action', 'like', 'app_studio%')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (AuditLog $a) => [
                'id' => (int) $a->id,
                'action' => (string) $a->action,
                'user_id' => $a->user_id === null ? null : (int) $a->user_id,
                'subject_type' => $a->subject_type,
                'subject_id' => $a->subject_id === null ? null : (int) $a->subject_id,
                'old_values' => $a->old_values,
                'new_values' => $a->new_values,
                'created_at' => optional($a->created_at)->toIso8601String(),
            ])
            ->all();
    }

    /**
     * Export counts by state, computed in PHP (no raw SQL). One lightweight column pluck then countBy.
     *
     * @return array<string,int>
     */
    private function exportsByState(): array
    {
        return AppStudioExport::query()
            ->pluck('state')
            ->countBy()
            ->map(fn ($c) => (int) $c)
            ->all();
    }

    /** @return array<string,mixed> */
    private function versionSummary(AppStudioTemplateVersion $v): array
    {
        return [
            'id' => (int) $v->id,
            'template_id' => (string) $v->template_id,
            'version' => (string) $v->version,
            'status' => (string) $v->status,
            'usable' => $v->isUsable(),
            'tree_sha256' => $v->tree_sha256,
            'generator_version' => $v->generator_version,
            'image_ref' => $v->image_ref,
            'released_at' => optional($v->released_at)->toIso8601String(),
            'notes' => $v->notes,
            'created_at' => optional($v->created_at)->toIso8601String(),
        ];
    }
}
