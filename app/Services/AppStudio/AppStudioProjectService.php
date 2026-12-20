<?php

namespace App\Services\AppStudio;

use App\Models\AppStudioDraft;
use App\Models\AppStudioProject;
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
}
