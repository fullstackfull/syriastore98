<?php

namespace App\Services\AppStudio;

use App\Models\AppStudioAsset;
use App\Models\AppStudioDraft;
use App\Models\AppStudioExport;
use App\Models\AppStudioProject;
use App\Models\AppStudioRevision;
use App\Support\AppStudio\CanonicalManifest;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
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
    /** The binding slot of an UPLOAD a revision was made from; the generated files have their own slots. */
    private const SOURCE_SLOT = 'source/';

    /** A saved form is one page of short fields. Not a rule about them: it stops one request storing megabytes. */
    private const MAX_FORM_BYTES = 64 * 1024;

    public function __construct(
        private readonly AppStudioManifestCompiler $compiler = new AppStudioManifestCompiler(),
        private readonly AppStudioArtworkBuilder $artwork = new AppStudioArtworkBuilder(),
        private readonly AppStudioAssetBlobs $blobs = new AppStudioAssetBlobs(),
    ) {
    }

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
            try {
                $project->save();
            } catch (UniqueConstraintViolationException) {
                // Two first requests at once: the other one created it. A locking read, because a plain one
                // would still see the time before that.
                return AppStudioProject::withoutGlobalScopes()->where('store_id', $storeId)->sharedLock()->firstOrFail();
            }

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
     * never bound by a draft id from request input. A form that is too large, or that cannot be written
     * as JSON, is refused (422) and the saved draft stays as it was.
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
        $json = json_encode($form, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        abort_if($json === false || strlen($json) > self::MAX_FORM_BYTES, 422, 'form_too_long');

        return DB::transaction(function () use ($project, $json, $expectedRowVersion, $userId) {
            // One save at a time: two at once would both find the version they expect.
            AppStudioProject::withoutGlobalScopes()->whereKey($project->id)->lockForUpdate()->value('id');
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

            $draft->form_json = $json;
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
     * What stands between the caller-owned project's saved form and a build: the compiler's and the
     * artwork builder's findings. An empty list, or one without an `error`, can be generated.
     *
     * @param  array<int,mixed>  $capabilityMenu  the template version's operator-declared menu
     * @return array<int,array{code:string,field:string,severity:string}>
     */
    public function configurationIssues(int $projectId, int $callerStoreId, array $capabilityMenu = []): array
    {
        $project = $this->findForStore($projectId, $callerStoreId);
        $compiled = $this->compile($project, 1, $capabilityMenu);

        return array_merge($compiled['issues'], $this->artwork->inspect($compiled['sources']));
    }

    /**
     * Freeze the caller-owned project's current draft into a NEW immutable revision (design §4.1/§4.2).
     *
     * The project is authorised first (403 on cross-tenant); the draft and the uploads are reached
     * through the relationship, never by id from request input. The form is COMPILED into the schema-1
     * manifest the generator reads ({@see AppStudioManifestCompiler}) and serialised into the platform
     * canonical text ({@see CanonicalManifest}, I-7) whose SHA-256 becomes the revision's content
     * identity. Every file the generator needs is produced now and bound to the revision
     * ({@see AppStudioArtworkBuilder}), so a build made later reads exactly what was frozen (I-2).
     * `revision_no` is allocated per project inside the transaction; `parent_revision_id` points at the
     * project's previous latest revision (I-1: a correction is a new revision, never a mutation). The
     * draft's `base_revision_id` is then advanced by explicit assignment on the SAME owned project's
     * draft (never mass assigned from input).
     *
     * An empty draft aborts 422; a form the generator would refuse throws
     * {@see AppStudioConfigurationIncomplete} (also 422) with every reason.
     *
     * @param  array<int,mixed>  $capabilityMenu  the template version's operator-declared menu
     */
    public function freezeRevisionForStore(int $projectId, int $callerStoreId, ?int $userId = null, ?string $note = null, array $capabilityMenu = []): AppStudioRevision
    {
        $project = $this->findForStore($projectId, $callerStoreId);
        abort_if($this->form($project) === [], 422, 'Configure the app before freezing a revision.');

        $compiled = $this->compile($project, 1, $capabilityMenu);
        $issues = array_merge($compiled['issues'], $this->artwork->inspect($compiled['sources']));
        if ($this->blocks($issues)) {
            throw new AppStudioConfigurationIncomplete($issues);
        }

        // The slow part, before the transaction: it depends on the uploads and the launch colour only.
        $files = $this->artwork->build($compiled['sources'], $compiled['manifest']['branding']['launch_background']);
        $this->blobs->assertRoomFor((int) $project->id, array_column($files, 'bytes'));

        return DB::transaction(function () use ($project, $userId, $note, $capabilityMenu, $compiled, $files) {
            // Allocate the next per-project revision number and find the current latest as the parent.
            $latest = $this->latestRevision($project);
            $revisionNo = $latest === null ? 1 : ((int) $latest->revision_no + 1);

            $manifest = $this->compile($project, $revisionNo, $capabilityMenu);
            abort_if(
                $manifest['issues'] !== $compiled['issues']
                    || $this->sourceIds($manifest['sources']) !== $this->sourceIds($compiled['sources'])
                    || $manifest['manifest']['branding'] !== $compiled['manifest']['branding'],
                409,
                'The draft changed while it was being prepared.'
            );
            $canonical = CanonicalManifest::encode($manifest['manifest']);

            $bindings = [];
            foreach ($manifest['sources'] as $slot => $asset) {
                $bindings[] = ['slot' => self::SOURCE_SLOT . $slot, 'asset' => $asset, 'bundle_path' => null];
            }
            foreach ($files as $file) {
                $bindings[] = [
                    'slot' => $file['slot'],
                    'asset' => $manifest['sources'][$file['slot']] ?? null,
                    'bundle_path' => $file['path'],
                ];
                $last = array_key_last($bindings);
                if ($bindings[$last]['asset'] === null || $bindings[$last]['asset']->sha256 !== hash('sha256', $file['bytes'])) {
                    $bindings[$last]['asset'] = $this->blobs->put((int) $project->id, AppStudioAsset::KIND_DERIVED, $file['bytes'], [
                        'media_type' => $file['media_type'],
                        'width' => $file['width'],
                        'height' => $file['height'],
                        'created_by' => $userId,
                    ]);
                }
            }

            $revision = new AppStudioRevision();
            $revision->project_id = (int) $project->id;
            $revision->revision_no = $revisionNo;
            $revision->parent_revision_id = $latest?->id;
            $revision->manifest_schema_version = (int) $manifest['manifest']['schema_version'];
            $revision->manifest_json = $canonical;
            $revision->manifest_sha256 = hash('sha256', $canonical);
            $revision->asset_set_sha256 = $this->assetSetSha256($bindings);
            $revision->created_by = $userId;
            $revision->note = $note === null ? null : mb_substr($note, 0, 191);
            $revision->created_at = now();
            try {
                $revision->save();
            } catch (UniqueConstraintViolationException) {
                // Two requests at once took the same number; the other one won.
                abort(409, 'The draft changed while it was being prepared.');
            }

            DB::table('app_studio_revision_assets')->insert(array_map(static fn (array $binding) => [
                'revision_id' => (int) $revision->id,
                'slot' => $binding['slot'],
                'asset_id' => (int) $binding['asset']->id,
                'bundle_path' => $binding['bundle_path'],
            ], $bindings));

            $draft = AppStudioDraft::where('project_id', $project->id)->first();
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
     * IDEMPOTENT ACROSS REPEATED GENERATE PRESSES: if compiling the CURRENT draft again under the latest
     * revision's own number gives that revision's exact manifest, from the same uploads, that revision is
     * reused; otherwise the draft is frozen into a NEW immutable revision (I-1). Reusing the identical
     * revision is what lets a double-press of "generate" fold into one export through the downstream
     * dedupe key (which is keyed on the revision). A revision that lost one of its files is not reused:
     * freezing again is what makes the lost picture again. A changed form is refused (409 `busy`) while an
     * earlier build waits or runs. The project is authorised first (403 on cross-tenant); nothing is
     * reached by an id from request input. An empty or incomplete draft is refused 422.
     *
     * @param  array<int,mixed>  $capabilityMenu  the template version's operator-declared menu
     */
    public function ensureRevisionForStore(int $projectId, int $callerStoreId, ?int $userId = null, ?string $note = null, array $capabilityMenu = []): AppStudioRevision
    {
        $project = $this->findForStore($projectId, $callerStoreId);
        abort_if($this->form($project) === [], 422, 'Configure the app before generating.');

        $latest = $this->latestRevision($project);
        if ($latest !== null) {
            $compiled = $this->compile($project, (int) $latest->revision_no, $capabilityMenu);
            $files = $this->boundFiles($latest);
            // Nothing frozen can match a form that may not be frozen; freezing below names what is wrong.
            if (! $this->blocks($compiled['issues'])
                && hash_equals((string) $latest->manifest_sha256, CanonicalManifest::sha256($compiled['manifest']))
                && $this->sourceIds($compiled['sources']) === $this->boundSourceIds($files)
                && $files->every(fn (object $file) => $this->blobs->read((string) $file->storage_path, (string) $file->sha256) !== null)) {
                return $latest;
            }
        }
        abort_if(AppStudioExport::inFlight((int) $project->id), 409, 'busy');

        return $this->freezeRevisionForStore($projectId, $callerStoreId, $userId, $note, $capabilityMenu);
    }

    /** @return array{manifest:array<string,mixed>, sources:array<string,AppStudioAsset>, issues:array<int,array{code:string,field:string,severity:string}>} */
    private function compile(AppStudioProject $project, int $revisionNo, array $capabilityMenu): array
    {
        $uploads = AppStudioAsset::where('project_id', $project->id)
            ->where('kind', '!=', AppStudioAsset::KIND_DERIVED)
            ->orderBy('id')
            ->get();

        return $this->compiler->compile($this->form($project), $project, $uploads, $revisionNo, $capabilityMenu);
    }

    /** @param array<int,array{code:string,field:string,severity:string}> $issues */
    private function blocks(array $issues): bool
    {
        return in_array('error', array_column($issues, 'severity'), true);
    }

    /** @return array<string,mixed> the owned project's saved form, or [] */
    private function form(AppStudioProject $project): array
    {
        return $this->decodeForm(AppStudioDraft::where('project_id', $project->id)->first()?->form_json);
    }

    private function latestRevision(AppStudioProject $project): ?AppStudioRevision
    {
        return AppStudioRevision::where('project_id', $project->id)->orderByDesc('revision_no')->first();
    }

    /**
     * @param  array<string,AppStudioAsset>  $sources
     * @return array<string,int> slot => asset id, sorted
     */
    private function sourceIds(array $sources): array
    {
        $ids = array_map(static fn (AppStudioAsset $asset) => (int) $asset->id, $sources);
        ksort($ids);

        return $ids;
    }

    /** Every file an authorised project's own revision was frozen with. */
    private function boundFiles(AppStudioRevision $revision): Collection
    {
        return DB::table('app_studio_revision_assets')
            ->join('app_studio_assets', 'app_studio_revision_assets.asset_id', '=', 'app_studio_assets.id')
            ->where('app_studio_revision_assets.revision_id', $revision->id)
            ->get(['slot', 'asset_id', 'bundle_path', 'storage_path', 'sha256']);
    }

    /** @return array<string,int> the same map, as the revision recorded it */
    private function boundSourceIds(Collection $files): array
    {
        $ids = [];
        foreach ($files->whereNull('bundle_path') as $row) {
            $ids[substr((string) $row->slot, strlen(self::SOURCE_SLOT))] = (int) $row->asset_id;
        }
        ksort($ids);

        return $ids;
    }

    /** One digest over every binding: slot, content and place (§4.2 I-2). */
    private function assetSetSha256(array $bindings): string
    {
        $lines = array_map(
            static fn (array $b) => $b['slot'] . "\t" . $b['asset']->sha256 . "\t" . ($b['bundle_path'] ?? '') . "\n",
            $bindings
        );
        sort($lines, SORT_STRING);

        return hash('sha256', implode('', $lines));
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
