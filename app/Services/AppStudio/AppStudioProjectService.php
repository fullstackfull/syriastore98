<?php

namespace App\Services\AppStudio;

use App\Models\AppStudioDraft;
use App\Models\AppStudioProject;
use App\Models\AppStudioRevision;
use App\Support\AppStudio\CanonicalManifest;
use Illuminate\Support\Facades\DB;

/**
 * Phase 07 App Builder (Amendment 04, AB-03) — tenant-scoped persistence for an app project and its
 * one working draft.
 *
 * TENANCY DISCIPLINE (CLAUDE.md §1, design §4.6): the `scoped_models` scope on `AppStudioProject` is
 * defence in depth, never the only check. Every method that resolves a project by id ALSO asserts the
 * caller's store owns it and refuses with a 403 on mismatch — because `null_tenant => 'open'` adds no
 * predicate when no tenant resolves, and a handler reachable by a non-customer principal must never
 * take a target from request input. The caller passes its OWN authorised `store_id`; this service never
 * reads a store id from request input.
 *
 * `store_key` is minted once and never updated. The draft is reached only through its owned project.
 */
class AppStudioProjectService
{
    /**
     * Create the single project for a store (one per store). Idempotent: returns the existing project
     * if the store already has one. `store_key`, `store_id` and `owner_user_id` are assigned
     * explicitly, never mass assigned.
     */
    public function createForStore(int $storeId, int $ownerUserId): AppStudioProject
    {
        return DB::transaction(function () use ($storeId, $ownerUserId) {
            $existing = AppStudioProject::withoutGlobalScopes()
                ->where('store_id', $storeId)
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $project = new AppStudioProject();
            $project->store_id = $storeId;
            $project->owner_user_id = $ownerUserId;
            $project->store_key = AppStudioProject::newStoreKey();
            $project->state = AppStudioProject::STATE_ACTIVE;
            $project->save();

            return $project;
        });
    }

    /**
     * Resolve a project by id FOR a caller's store, refusing (403) if it belongs to another tenant.
     * Reads through `withoutGlobalScopes()` so the ownership decision is made HERE, explicitly, rather
     * than depending on whichever store the scope happened to resolve.
     */
    public function findForStore(int $projectId, int $callerStoreId): AppStudioProject
    {
        $project = AppStudioProject::withoutGlobalScopes()->find($projectId);

        abort_if($project === null, 404);
        abort_unless((int) $project->store_id === (int) $callerStoreId, 403);

        return $project;
    }

    /**
     * Upsert the one draft of a caller-owned project with an optimistic-concurrency check. The project
     * is authorised first (403 on cross-tenant), then its draft is reached through the relationship —
     * never bound by a draft id from request input.
     *
     * @param  array<string,mixed>  $form  the secret-free dashboard model
     */
    public function saveDraft(
        int $projectId,
        int $callerStoreId,
        array $form,
        ?int $expectedRowVersion = null,
        ?int $userId = null
    ): AppStudioDraft {
        $project = $this->findForStore($projectId, $callerStoreId);

        return DB::transaction(function () use ($project, $form, $expectedRowVersion, $userId) {
            $draft = AppStudioDraft::where('project_id', $project->id)->first();

            if ($draft === null) {
                $draft = new AppStudioDraft();
                $draft->project_id = $project->id;
                $draft->row_version = 1;
            } else {
                // Optimistic lock: a save carrying a stale version is refused (409) so two tabs do
                // not silently overwrite each other.
                abort_if(
                    $expectedRowVersion !== null && (int) $draft->row_version !== (int) $expectedRowVersion,
                    409,
                    'The draft changed since you loaded it.'
                );
                $draft->row_version = (int) $draft->row_version + 1;
            }

            $draft->form_json = json_encode($form, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $draft->form_schema_version = 1;
            $draft->updated_by = $userId;
            $draft->save();

            return $draft;
        });
    }

    /** The caller-owned project's draft, or null — authorised through the project. */
    public function draftForStore(int $projectId, int $callerStoreId): ?AppStudioDraft
    {
        $project = $this->findForStore($projectId, $callerStoreId);

        return AppStudioDraft::where('project_id', $project->id)->first();
    }

    /**
     * Freeze the caller-owned project's current draft into a NEW immutable revision (design §4.1/§4.2).
     *
     * The project is authorised first (403 on cross-tenant); the draft is reached through the
     * relationship, never by id from request input. The draft's `form_json` is decoded and re-serialised
     * into the platform canonical text ({@see CanonicalManifest}, I-7) whose SHA-256 becomes the
     * revision's content identity. `revision_no` is allocated per project inside the transaction;
     * `parent_revision_id` points at the project's previous latest revision (I-1: a correction is a new
     * revision, never a mutation). The draft's `base_revision_id` is then advanced to the new revision —
     * set by explicit property assignment on the SAME owned project's draft, which is the ownership-safe
     * way the slice-1 tenant-authz review required (it is never mass assigned from input).
     *
     * A revision cannot be frozen from an empty draft: there is nothing to build, and an empty manifest
     * would mint a meaningless identity.
     */
    public function freezeRevisionForStore(int $projectId, int $callerStoreId, ?int $userId = null, ?string $note = null): AppStudioRevision
    {
        $project = $this->findForStore($projectId, $callerStoreId);

        return DB::transaction(function () use ($project, $userId, $note) {
            $draft = AppStudioDraft::where('project_id', $project->id)->first();

            $manifest = $this->decodeForm($draft?->form_json);
            abort_if($manifest === [], 422, 'Configure the app before freezing a revision.');

            $canonical = CanonicalManifest::encode($manifest);
            $manifestSha = hash('sha256', $canonical);

            // Allocate the next per-project revision number and find the current latest as the parent.
            $latest = AppStudioRevision::where('project_id', $project->id)
                ->orderByDesc('revision_no')
                ->first();
            $revisionNo = $latest === null ? 1 : ((int) $latest->revision_no + 1);

            $revision = new AppStudioRevision();
            $revision->project_id = (int) $project->id;
            $revision->revision_no = $revisionNo;
            $revision->parent_revision_id = $latest?->id;
            $revision->manifest_schema_version = (int) ($draft->form_schema_version ?? 1);
            $revision->manifest_json = $canonical;
            $revision->manifest_sha256 = $manifestSha;
            // The empty asset-set digest until the asset slice binds blobs to this revision (§4.2 I-2).
            $revision->asset_set_sha256 = hash('sha256', '');
            $revision->created_by = $userId;
            $revision->note = $note === null ? null : mb_substr($note, 0, 191);
            $revision->created_at = now();
            $revision->save();

            if ($draft !== null) {
                $draft->base_revision_id = (int) $revision->id;
                $draft->save();
            }

            return $revision;
        });
    }

    /**
     * The revision a generation request should build, for a caller-owned project (AB-04 generate door).
     *
     * IDEMPOTENT ACROSS REPEATED GENERATE PRESSES: if the project's latest revision already carries the
     * canonical identity of the CURRENT draft, that revision is reused; otherwise the draft is frozen
     * into a NEW immutable revision (I-1). Reusing the identical revision is what lets a double-press of
     * "generate" fold into one export through the downstream dedupe key (which is keyed on the revision),
     * rather than minting a fresh revision — and a fresh export — on every press. The project is
     * authorised first (403 on cross-tenant); the draft is reached through the relationship, never by a
     * revision id from request input. An empty draft aborts 422 (there is nothing to build).
     */
    public function ensureRevisionForStore(int $projectId, int $callerStoreId, ?int $userId = null, ?string $note = null): AppStudioRevision
    {
        $project = $this->findForStore($projectId, $callerStoreId);

        $draft = AppStudioDraft::where('project_id', $project->id)->first();
        $manifest = $this->decodeForm($draft?->form_json);
        abort_if($manifest === [], 422, 'Configure the app before generating.');

        $sha = CanonicalManifest::sha256($manifest);

        $latest = AppStudioRevision::where('project_id', $project->id)
            ->orderByDesc('revision_no')
            ->first();

        if ($latest !== null && (string) $latest->manifest_sha256 === $sha) {
            return $latest;
        }

        return $this->freezeRevisionForStore($projectId, $callerStoreId, $userId, $note);
    }

    /**
     * Resolve one revision of a caller-owned project, refusing (403) a revision of another tenant's
     * project and (404) one that does not belong to this project at all. Reached through the authorised
     * project — a revision id from request input is never bound directly (§4.6).
     */
    public function revisionForStore(int $projectId, int $callerStoreId, int $revisionId): AppStudioRevision
    {
        $project = $this->findForStore($projectId, $callerStoreId);

        // Scope the lookup to the authorised project so a revision of ANOTHER project — whether it
        // exists or not — is a single 404. Splitting it into 404-absent / 403-foreign would leak
        // whether a sequential revision id exists platform-wide to any authenticated project owner
        // (the id-existence oracle the tenant-authz review flagged LOW); no content is ever exposed
        // either way, but one outcome removes the oracle entirely.
        $revision = AppStudioRevision::where('project_id', $project->id)->find($revisionId);

        abort_if($revision === null, 404);

        return $revision;
    }

    /** Every revision of a caller-owned project, newest first — authorised through the project. */
    public function revisionsForStore(int $projectId, int $callerStoreId)
    {
        $project = $this->findForStore($projectId, $callerStoreId);

        return AppStudioRevision::where('project_id', $project->id)
            ->orderByDesc('revision_no')
            ->get();
    }

    /**
     * A platform-wide, read-only overview of App Studio for the OPERATOR (design AB-06 ops visibility).
     *
     * This is DELIBERATELY cross-tenant: it reads every store's projects through `withoutGlobalScopes()`
     * because the caller is the platform operator, whose role already spans tenants. It is the ONLY
     * cross-tenant read in this service and the controller MUST gate it on `UserPolicy::isOperator()`
     * (operator-first — `isAbleTo()` alone refuses the operator) and refuse every merchant/customer/driver
     * principal. It is secret-free: ids, the opaque `store_key`, states, failure classes and counts only —
     * never manifest content, a Firebase value, or an archive path.
     *
     * @return array{totals:array{projects:int,exports_by_state:array<string,int>},recent_projects:array<int,array<string,mixed>>}
     */
    public function operatorOverview(int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));

        $projects = AppStudioProject::withoutGlobalScopes()->orderByDesc('id')->limit($limit)->get();

        $rows = [];
        foreach ($projects as $project) {
            $latest = \App\Models\AppStudioExport::where('project_id', $project->id)->orderByDesc('id')->first();
            $rows[] = [
                'project_id' => (int) $project->id,
                'store_id' => (int) $project->store_id,
                'store_key' => (string) $project->store_key,
                'state' => (string) $project->state,
                'latest_export' => $latest === null ? null : [
                    'state' => (string) $latest->state,
                    'failure_class' => $latest->failure_class,
                    'created_at' => optional($latest->created_at)->toIso8601String(),
                ],
            ];
        }

        $exportsByState = \App\Models\AppStudioExport::query()
            ->selectRaw('state, count(*) as c')
            ->groupBy('state')
            ->pluck('c', 'state')
            ->map(fn ($c) => (int) $c)
            ->all();

        return [
            'totals' => [
                'projects' => (int) AppStudioProject::withoutGlobalScopes()->count(),
                'exports_by_state' => $exportsByState,
            ],
            'recent_projects' => $rows,
        ];
    }

    /** Decode a draft's stored `form_json` into an array, tolerating null/invalid as an empty manifest. */
    private function decodeForm(?string $formJson): array
    {
        if ($formJson === null || $formJson === '') {
            return [];
        }

        $decoded = json_decode($formJson, true);

        return is_array($decoded) ? $decoded : [];
    }
}
