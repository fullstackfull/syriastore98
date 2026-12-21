<?php

namespace App\Services\AppStudio;

use App\Models\AppStudioCheck;
use App\Models\AppStudioTemplateVersion;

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
