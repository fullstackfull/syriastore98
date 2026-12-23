<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AppStudioAsset;
use App\Models\AppStudioExport;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Services\AppStudio\AppStudioAssetService;
use App\Services\AppStudio\AppStudioBuildService;
use App\Services\AppStudio\AppStudioCapabilitySchema;
use App\Services\AppStudio\AppStudioConfigurationIncomplete;
use App\Services\AppStudio\AppStudioDraftValidator;
use App\Services\AppStudio\AppStudioProjectService;
use App\Services\AppStudio\ExportVerifier;
use App\Support\Api\AdminApiStore;
use App\Traits\ApiResponser;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Phase 07 App Builder (Amendment 04, AB-04) — the admin-API read/create/save doors for a merchant's
 * App Studio project, the Flutter-parity surface over the AB-03 persistence.
 *
 * TENANCY (the forward-dependency the AB-03 tenant-authz review flagged): the store is resolved from
 * the AUTHENTICATED principal via `AdminApiStore::forPrincipal($request, $principal)` — never from
 * `$request->store_id` or any request value (the guard-class trap CLAUDE.md §1 records as this
 * codebase's most productive defect). A non-`User` principal (a customer or driver Sanctum token,
 * which still passes `custom.auth`) is refused with `ApiResponser::error()` — HTTP **200** `status:0`,
 * NEVER 401 (a 401 force-logs-out the shipped Flutter app). The service then makes its own explicit
 * 403 ownership decision, so the scope is never the only check.
 *
 * AUTHORIZATION: App Studio has no approved fine-grained permission, and inventing one is an
 * unauthorised commercial permission decision (Wave 10). The door therefore gates on "an authenticated
 * `User` principal that resolves its OWN store" (operators pass via `isOperator`); a store always sees
 * only its own single project. Staff-permission granularity is deferred to an owner decision.
 *
 * No secret ever leaves these doors: the payload carries ids, the opaque `store_key`, state, versions
 * and timestamps — never Firebase keys, never raw manifest bytes.
 */
class AppStudioApiController extends Controller
{
    use ApiResponser;

    private const OUTCOME_NOT_AUTHORISED = 'not_authorised';
    private const OUTCOME_NO_STORE = 'no_store';
    private const OUTCOME_SAVED = 'saved';
    private const OUTCOME_SAVE_REJECTED = 'save_rejected';
    private const OUTCOME_CONFLICT = 'conflict';
    private const OUTCOME_UPLOAD_REJECTED = 'upload_rejected';
    private const OUTCOME_QUEUED = 'queued';
    private const OUTCOME_GENERATE_REJECTED = 'generate_rejected';
    private const OUTCOME_NOT_FOUND = 'not_found';
    private const OUTCOME_DOWNLOAD_DISABLED = 'download_disabled';
    private const OUTCOME_DOWNLOAD_UNAVAILABLE = 'download_unavailable';

    private const REFUSED_NOT_AUTHORISED = 'This app builder is for store accounts.';
    private const REFUSED_NO_STORE = 'Choose a store first.';
    private const REFUSED_CONFLICT = 'The draft changed since you loaded it; reload and try again.';
    private const REFUSED_BUSY = 'This app is already being prepared. Wait a moment and look at your builds.';
    private const REFUSED_NO_TEMPLATE = 'No app template is published yet; generation is unavailable.';
    private const REFUSED_EMPTY_DRAFT = 'Configure the app before requesting a build.';
    private const REFUSED_INCOMPLETE = 'Some app details are missing or not valid yet. Complete them, then request the build again.';
    private const REFUSED_NOT_FOUND = 'That build was not found.';
    private const REFUSED_DOWNLOAD_DISABLED = 'Internal downloads are turned off for this environment.';
    private const REFUSED_NOT_VERIFIED = 'This build is not a verified artifact ready to download.';

    /**
     * Why a file or a form was not stored, by code. The code travels beside the sentence, so the app can
     * say it in the merchant's own language.
     */
    private const REFUSED_STORING = [
        'form_too_long' => 'These app details are too long to be saved.',
        'unknown_kind' => 'Choose what kind of file this is.',
        'no_file' => 'Choose a file to upload.',
        'file_empty' => 'The file is empty.',
        'image_file_too_big' => 'The image is larger than 2 MiB.',
        'image_type_unsupported' => 'Only PNG or WebP images are accepted.',
        'firebase_file_too_big' => 'The Firebase file is larger than 256 KiB.',
        'firebase_file_unreadable' => 'This file could not be read. Upload google-services.json for Android or GoogleService-Info.plist for iOS, as Firebase gave it to you.',
        'firebase_admin_credentials_present' => 'This file holds a private server key, which must never be inside an app. Upload the file Firebase gives you for the Android or iOS app.',
        'firebase_app_already_registered' => 'This Firebase app already belongs to another store. Add a separate app for this store in Firebase.',
        'storage_full' => 'The storage for this app is full. Contact support.',
        'storage_unavailable' => 'The file could not be stored. Try again in a moment.',
    ];

    /** The asset kinds a merchant may upload through this door. */
    private const UPLOAD_KINDS = [
        AppStudioAsset::KIND_IMAGE,
        AppStudioAsset::KIND_FIREBASE_ANDROID,
        AppStudioAsset::KIND_FIREBASE_IOS,
    ];

    public function __construct(
        private readonly AppStudioProjectService $projects,
        private readonly AppStudioAssetService $assets,
        private readonly AppStudioBuildService $builds,
        private readonly ExportVerifier $verifier,
    ) {
    }

    /** GET api/admin/app-studio — the merchant's project + draft summary, or a not-created state. */
    public function show(Request $request): JsonResponse
    {
        [$refusal, , $storeId] = $this->resolve($request);
        if ($refusal !== null) {
            return $refusal;
        }

        $project = \App\Models\AppStudioProject::withoutGlobalScopes()->where('store_id', $storeId)->first();
        if ($project === null) {
            return $this->success(['state' => 'not_created'], 'app_studio_project');
        }

        return $this->success($this->projectPayload((int) $project->id, $storeId), 'app_studio_project');
    }

    /** POST api/admin/app-studio/project — idempotently create the store's one project. */
    public function storeProject(Request $request): JsonResponse
    {
        [$refusal, $principal, $storeId] = $this->resolve($request);
        if ($refusal !== null) {
            return $refusal;
        }

        $project = $this->projects->createForStore($storeId, (int) $principal->id);

        return $this->success($this->projectPayload((int) $project->id, $storeId), 'app_studio_project');
    }

    /** POST api/admin/app-studio/draft — save the working draft (optimistic-locked). */
    public function saveDraft(Request $request): JsonResponse
    {
        [$refusal, $principal, $storeId] = $this->resolve($request);
        if ($refusal !== null) {
            return $refusal;
        }

        $project = $this->projects->createForStore($storeId, (int) $principal->id); // idempotent; ensures one exists

        $form = $request->input('form');
        if (! is_array($form)) {
            $form = [];
        }
        $expected = AdminApiStore::integer($request->input('row_version'));

        try {
            $this->projects->saveDraft((int) $project->id, $storeId, $form, $expected, (int) $principal->id);
        } catch (HttpException $e) {
            if ($e->getStatusCode() === 409) {
                return $this->refuse(self::OUTCOME_CONFLICT, self::REFUSED_CONFLICT);
            }
            if ($e->getStatusCode() === 422) {
                return $this->refuseStoring(self::OUTCOME_SAVE_REJECTED, $e->getMessage());
            }
            throw $e;
        }

        return $this->success($this->projectPayload((int) $project->id, $storeId) + ['outcome' => self::OUTCOME_SAVED], 'app_studio_project');
    }

    /** GET api/admin/app-studio/assets — the store's uploaded assets (secret-free summaries). */
    public function assets(Request $request): JsonResponse
    {
        [$refusal, , $storeId] = $this->resolve($request);
        if ($refusal !== null) {
            return $refusal;
        }

        $project = \App\Models\AppStudioProject::withoutGlobalScopes()->where('store_id', $storeId)->first();
        if ($project === null) {
            return $this->success(['assets' => []], 'app_studio_assets');
        }

        return $this->success(['assets' => $this->assetList((int) $project->id, $storeId)], 'app_studio_assets');
    }

    /**
     * POST api/admin/app-studio/assets — upload one asset (an app image, or a Firebase CLIENT file).
     *
     * The store is resolved from the principal and the project ensured (idempotent); the file is read
     * from the multipart body (never a path or URL from input). `kind` selects the service path: an
     * image is byte-sniffed (PNG/WebP) and a Firebase file is REFUSED if it carries server-credential
     * material (the bytes are discarded) and summarised without its API key. Every service refusal
     * (bad type/size, `firebase_admin_credentials_present`, the D-019 cross-store collision, no room or
     * no disk to store it on) is mapped to an HTTP 200 `status:0` refusal with the service's own code, so
     * the Flutter app never sees a 4xx/401 here. No source or export travels on this door.
     */
    public function uploadAsset(Request $request): JsonResponse
    {
        [$refusal, $principal, $storeId] = $this->resolve($request);
        if ($refusal !== null) {
            return $refusal;
        }

        $kind = $request->input('kind');
        if (! in_array($kind, self::UPLOAD_KINDS, true)) {
            return $this->refuseStoring(self::OUTCOME_UPLOAD_REJECTED, 'unknown_kind');
        }

        $file = $request->file('file');
        if (! $file instanceof UploadedFile || ! $file->isValid()) {
            // Above PHP's own upload limit the file never arrives; "choose a file" would be the wrong answer.
            $tooBig = $file instanceof UploadedFile && $file->getError() === UPLOAD_ERR_INI_SIZE;

            return $this->refuseStoring(self::OUTCOME_UPLOAD_REJECTED, match (true) {
                ! $tooBig => 'no_file',
                $kind === AppStudioAsset::KIND_IMAGE => 'image_file_too_big',
                default => 'firebase_file_too_big',
            });
        }

        $bytes = (string) file_get_contents($file->getRealPath());
        $originalName = $file->getClientOriginalName();

        $project = $this->projects->createForStore($storeId, (int) $principal->id);

        try {
            if ($kind === AppStudioAsset::KIND_IMAGE) {
                $asset = $this->assets->recordImageAsset((int) $project->id, $storeId, $bytes, $originalName, (int) $principal->id);
            } else {
                $asset = $this->assets->recordFirebaseAsset((int) $project->id, $storeId, $kind, $bytes, $originalName, (int) $principal->id);
            }
        } catch (HttpException $e) {
            // 403 (cross-tenant) is not reachable for a merchant's own project; the others carry the
            // reason's code as their message. Surface it as a 200 `status:0` refusal, never a 4xx/401.
            if (in_array($e->getStatusCode(), [409, 422, 503, 507], true)) {
                return $this->refuseStoring(self::OUTCOME_UPLOAD_REJECTED, $e->getMessage());
            }
            throw $e;
        }

        return $this->success([
            'asset' => $this->assetSummary($asset),
            'assets' => $this->assetList((int) $project->id, $storeId),
            'outcome' => self::OUTCOME_SAVED,
        ], 'app_studio_assets');
    }

    /**
     * GET api/admin/app-studio/validate — a SIMULATED validation of the saved draft config, for the
     * workspace preview. NOT the authoritative generator `--check` (§5.3): it runs no generator and
     * persists nothing, and the response is labelled `simulated: true`. A `pass` here does not promise
     * the real build will accept the configuration. Reads only the caller's own store's draft + asset
     * kinds (store resolved from the principal); issues carry code/field/severity only. It opens every
     * chosen picture, so it takes turns with a build being prepared (`conflict`/`busy`).
     */
    public function validateDraft(Request $request): JsonResponse
    {
        [$refusal, , $storeId] = $this->resolve($request);
        if ($refusal !== null) {
            return $refusal;
        }

        $project = \App\Models\AppStudioProject::withoutGlobalScopes()->where('store_id', $storeId)->first();
        if ($project === null) {
            return $this->success([
                'simulated' => true,
                'ok' => false,
                'issues' => [['code' => 'not_created', 'field' => 'project', 'severity' => 'error']],
            ], 'app_studio_validation');
        }

        $draft = $this->projects->draftForStore((int) $project->id, $storeId);
        $form = $draft === null ? [] : $this->draftForm($draft);
        $kinds = $this->assets->assetsForStore((int) $project->id, $storeId)->pluck('kind')->all();

        // The quick sweep, then what the build itself would refuse; the worse verdict wins on a repeat.
        $menu = (array) $this->builds->usableTemplateVersion((string) config('app_studio.template_id'))?->capabilities;
        $lock = $this->turn((int) $project->id);
        if (! $lock->get()) {
            return $this->error(['outcome' => self::OUTCOME_CONFLICT, 'code' => 'busy'], self::REFUSED_BUSY);
        }
        try {
            $found = $this->projects->configurationIssues((int) $project->id, $storeId, $menu);
        } finally {
            $lock->release();
        }
        $issues = [];
        foreach (array_merge((new AppStudioDraftValidator())->validate($form, $kinds)['issues'], $found) as $issue) {
            $key = $issue['code'] . '|' . $issue['field'];
            if (! isset($issues[$key]) || $issue['severity'] === 'error') {
                $issues[$key] = $issue;
            }
        }

        return $this->success([
            'simulated' => true,
            'ok' => ! in_array('error', array_column($issues, 'severity'), true),
            'issues' => array_values($issues),
        ], 'app_studio_validation');
    }

    /**
     * GET api/admin/app-studio/capabilities — the merchant's CAPABILITY MENU: the optional features the
     * active template version declares (operator-defined, §4.1), each merged with the merchant's own
     * saved on/off choice from their draft (`form.capabilities`). Store resolved from the principal.
     *
     * The menu is operator/template-defined, never invented here. When no usable template version is
     * published (the inert default), the menu is empty — there is nothing to toggle yet. The merchant's
     * CHOICES are saved through the existing draft-save door (this is read-only): they ride in
     * `form.capabilities`. Secret-free: keys, non-secret bilingual labels and booleans only.
     */
    public function capabilities(Request $request): JsonResponse
    {
        [$refusal, , $storeId] = $this->resolve($request);
        if ($refusal !== null) {
            return $refusal;
        }

        $templateId = (string) config('app_studio.template_id');
        $version = $this->builds->usableTemplateVersion($templateId);
        $menu = ($version !== null && is_array($version->capabilities)) ? $version->capabilities : [];

        $project = \App\Models\AppStudioProject::withoutGlobalScopes()->where('store_id', $storeId)->first();
        $chosen = [];
        if ($project !== null) {
            $draft = $this->projects->draftForStore((int) $project->id, $storeId);
            $form = $draft === null ? [] : $this->draftForm($draft);
            if (isset($form['capabilities']) && is_array($form['capabilities'])) {
                $chosen = $form['capabilities'];
            }
        }

        $capabilities = (new AppStudioCapabilitySchema())->compose($menu, $chosen);

        return $this->success([
            'template_version' => $version?->version,
            'capabilities' => $capabilities,
        ], 'app_studio_capabilities');
    }

    /**
     * POST api/admin/app-studio/generate — ENQUEUE a generation of the merchant's current project.
     *
     * The store is resolved from the principal (never request input). The project is ensured (idempotent),
     * the usable template version is read from the PLATFORM registry (a merchant never picks a version),
     * and the current draft is frozen into — or reuses — one immutable revision ({@see
     * AppStudioProjectService::ensureRevisionForStore}, I-1). The export is then enqueued through the
     * existing state machine ({@see AppStudioBuildService::requestExport}), whose dedupe key folds a
     * double-press into ONE queued/live export (I-3). It does NOT run the generator — a worker claims and
     * runs it later (§5.1/§5.3) — so the door returns the export in its `queued`/live state with no
     * secret, no archive and no source. A non-`User` token is refused `not_authorised` (HTTP 200
     * `status:0`, never 401); an empty draft is refused `generate_rejected`/`empty_draft`; a form the
     * generator would refuse is `generate_rejected`/`configuration_incomplete` with its issues; no published
     * template is refused `generate_rejected`/`no_template`; files that cannot be stored are
     * `generate_rejected` with `storage_unavailable` or `storage_full`. One request per project at a time
     * (`conflict`/`busy`): preparing the artwork is seconds of work, not to be done twice at once. The
     * same answer while an earlier build of the project, made from other details, waits or runs.
     */
    public function generate(Request $request): JsonResponse
    {
        [$refusal, $principal, $storeId] = $this->resolve($request);
        if ($refusal !== null) {
            return $refusal;
        }

        $templateId = (string) config('app_studio.template_id');
        $version = $this->builds->usableTemplateVersion($templateId);
        if ($version === null) {
            return $this->error(['outcome' => self::OUTCOME_GENERATE_REJECTED, 'code' => 'no_template'], self::REFUSED_NO_TEMPLATE);
        }

        $project = $this->projects->createForStore($storeId, (int) $principal->id); // idempotent
        $lock = $this->turn((int) $project->id);
        if (! $lock->get()) {
            return $this->error(['outcome' => self::OUTCOME_CONFLICT, 'code' => 'busy'], self::REFUSED_BUSY);
        }

        try {
            $revision = $this->projects->ensureRevisionForStore((int) $project->id, $storeId, (int) $principal->id, null, (array) $version->capabilities);
            $export = $this->builds->requestExport(
                (int) $project->id,
                $storeId,
                (int) $revision->id,
                (string) $version->version,
                (string) ($version->generator_version ?? ''),
                (int) $principal->id,
            );
        } catch (AppStudioConfigurationIncomplete $e) {
            return $this->error([
                'outcome' => self::OUTCOME_GENERATE_REJECTED,
                'code' => 'configuration_incomplete',
                'issues' => $e->issues,
            ], self::REFUSED_INCOMPLETE);
        } catch (HttpException $e) {
            if ($e->getStatusCode() === 409) {
                return $e->getMessage() === 'busy'
                    ? $this->error(['outcome' => self::OUTCOME_CONFLICT, 'code' => 'busy'], self::REFUSED_BUSY)
                    : $this->refuse(self::OUTCOME_CONFLICT, self::REFUSED_CONFLICT);
            }
            if ($e->getStatusCode() === 422) {
                return $this->error(['outcome' => self::OUTCOME_GENERATE_REJECTED, 'code' => 'empty_draft'], self::REFUSED_EMPTY_DRAFT);
            }
            if (in_array($e->getStatusCode(), [503, 507], true)) {
                return $this->refuseStoring(self::OUTCOME_GENERATE_REJECTED, $e->getMessage());
            }
            throw $e;
        } finally {
            $lock->release();
        }

        return $this->success(
            $this->exportSummary($export) + ['outcome' => self::OUTCOME_QUEUED],
            'app_studio_export'
        );
    }

    /** GET api/admin/app-studio/exports — the merchant's build history (secret-free summaries, newest first). */
    public function exports(Request $request): JsonResponse
    {
        [$refusal, , $storeId] = $this->resolve($request);
        if ($refusal !== null) {
            return $refusal;
        }

        $project = \App\Models\AppStudioProject::withoutGlobalScopes()->where('store_id', $storeId)->first();
        if ($project === null) {
            return $this->success(['exports' => []], 'app_studio_exports');
        }

        $exports = $this->builds->exportsForStore((int) $project->id, $storeId)
            ->map(fn (AppStudioExport $e) => $this->exportSummary($e))
            ->all();

        return $this->success(['exports' => $exports], 'app_studio_exports');
    }

    /**
     * GET api/admin/app-studio/exports/{export} — JOB PROGRESS + verified-artifact DETAIL + CHECKSUMS for
     * ONE of the merchant's own exports: its state, the append-only transition events, the result digests
     * and whether it is a verified artifact. The export id is a ROUTE parameter, authorised THROUGH the
     * caller's own resolved project ({@see AppStudioBuildService::exportForStore}) — a cross-tenant or
     * cross-project id collapses to a single `not_found` refusal (HTTP 200 `status:0`, never a 403/404
     * that leaks existence, and never 401). Secret-free: hashes, sizes, states, short event codes only —
     * never the archive path, the manifest bytes or any server credential.
     */
    public function exportShow(Request $request, int $export): JsonResponse
    {
        [$refusal, , $storeId] = $this->resolve($request);
        if ($refusal !== null) {
            return $refusal;
        }

        $project = \App\Models\AppStudioProject::withoutGlobalScopes()->where('store_id', $storeId)->first();
        if ($project === null) {
            return $this->error(['outcome' => self::OUTCOME_NOT_FOUND], self::REFUSED_NOT_FOUND);
        }

        try {
            $row = $this->builds->exportForStore((int) $project->id, $storeId, $export);
            $events = $this->builds->exportEventsForStore((int) $project->id, $storeId, $export);
        } catch (HttpException $e) {
            if (in_array($e->getStatusCode(), [403, 404], true)) {
                return $this->error(['outcome' => self::OUTCOME_NOT_FOUND], self::REFUSED_NOT_FOUND);
            }
            throw $e;
        }

        return $this->success($this->exportDetail($row, $events), 'app_studio_export');
    }

    /**
     * GET api/admin/app-studio/exports/{export}/download — INTERNAL authorized download of a VERIFIED
     * artifact (AB-05 "short-lived authorized download; no success before artifact verification").
     *
     * GATED BY A FEATURE FLAG THAT DEFAULTS OFF (`app_studio.internal_download_enabled`): source
     * redistribution / commercial activation stay disabled until the owner establishes rights (Amendment
     * 04 §5). When off, the door refuses `download_disabled` and streams nothing. When explicitly enabled
     * for an internal/pilot host, the door still:
     *   - resolves the store from the PRINCIPAL and the export THROUGH the caller's own project (a foreign
     *     id is a single `not_found`, never 401);
     *   - requires the export to be `succeeded` with an archive still present (not expired);
     *   - RE-VERIFIES the stored archive with {@see ExportVerifier} against the export's own recorded
     *     identity before streaming a single byte — no success before verification — refusing
     *     `download_unavailable` if verification fails;
     *   - records the download (counter + audit event) and streams the archive from the PRIVATE disk as a
     *     per-request, authenticated, short-lived response. This is never a public or redistributable URL.
     */
    public function download(Request $request, int $export): Response
    {
        [$refusal, $principal, $storeId] = $this->resolve($request);
        if ($refusal !== null) {
            return $refusal;
        }

        // The disabled default is the FIRST gate: with internal downloads off, nothing about an export is
        // even looked up, let alone streamed.
        if (! (bool) config('app_studio.internal_download_enabled', false)) {
            return $this->error(['outcome' => self::OUTCOME_DOWNLOAD_DISABLED], self::REFUSED_DOWNLOAD_DISABLED);
        }

        $project = \App\Models\AppStudioProject::withoutGlobalScopes()->where('store_id', $storeId)->first();
        if ($project === null) {
            return $this->error(['outcome' => self::OUTCOME_NOT_FOUND], self::REFUSED_NOT_FOUND);
        }

        try {
            $row = $this->builds->exportForStore((int) $project->id, $storeId, $export);
        } catch (HttpException $e) {
            if (in_array($e->getStatusCode(), [403, 404], true)) {
                return $this->error(['outcome' => self::OUTCOME_NOT_FOUND], self::REFUSED_NOT_FOUND);
            }
            throw $e;
        }

        if ((string) $row->state !== AppStudioExport::STATE_SUCCEEDED) {
            return $this->error(['outcome' => self::OUTCOME_DOWNLOAD_UNAVAILABLE, 'code' => 'not_verified'], self::REFUSED_NOT_VERIFIED);
        }

        $archivePath = (string) $row->archive_path;
        $disk = Storage::disk((string) config('app_studio.disk', 'app_studio'));
        if ($archivePath === '' || ! $disk->exists($archivePath)) {
            return $this->error(['outcome' => self::OUTCOME_DOWNLOAD_UNAVAILABLE, 'code' => 'artifact_expired'], self::REFUSED_NOT_VERIFIED);
        }

        // NO SUCCESS BEFORE VERIFICATION: re-derive the archive's identity from its bytes and refuse if it
        // no longer matches what this export recorded. The expected identity comes from the export's own
        // write-once result fields, so no registry lookup is trusted here.
        $verification = $this->verifier->verify($disk->path($archivePath), [
            'template_id' => (string) config('app_studio.template_id'),
            'template_version' => (string) $row->template_version,
            'template_tree_sha256' => (string) $row->template_tree_sha256,
            'manifest_sha256' => (string) $row->manifest_sha256,
            'generator_version' => (string) $row->generator_version,
            'expected_source_tree_sha256' => $row->source_tree_sha256,
        ]);

        if (! $verification->ok) {
            return $this->error(['outcome' => self::OUTCOME_DOWNLOAD_UNAVAILABLE, 'code' => (string) $verification->code], self::REFUSED_NOT_VERIFIED);
        }

        $this->builds->recordDownload((int) $row->id, (int) $principal->id);

        return $disk->download($archivePath, 'app-studio-export-' . (int) $row->id . '.zip', [
            'Content-Type' => 'application/zip',
        ]);
    }

    /**
     * ONE export as a secret-free summary for a history list: identity, lifecycle state, whether it is a
     * verified artifact, the result digests and counts, timestamps. NEVER the archive path, the manifest
     * bytes or a server credential.
     *
     * @return array<string,mixed>
     */
    private function exportSummary(AppStudioExport $export): array
    {
        return [
            'id' => (int) $export->id,
            'state' => (string) $export->state,
            'verified' => (string) $export->state === AppStudioExport::STATE_SUCCEEDED,
            'template_version' => (string) $export->template_version,
            'generator_version' => (string) $export->generator_version,
            'attempts' => (int) $export->attempts,
            'failure_class' => $export->failure_class,
            'checksums' => $this->checksums($export),
            'archive_size' => $export->archive_size === null ? null : (int) $export->archive_size,
            'file_count' => $export->file_count === null ? null : (int) $export->file_count,
            'download_count' => (int) $export->download_count,
            'created_at' => optional($export->created_at)->toIso8601String(),
            'finished_at' => optional($export->finished_at)->toIso8601String(),
            'expires_at' => optional($export->expires_at)->toIso8601String(),
        ];
    }

    /**
     * ONE export's full DETAIL: the summary plus its append-only transition events (short codes only) and
     * the failure code when it failed. The append-only log is the "job progress" timeline.
     *
     * @param  \Illuminate\Support\Collection<int,object>  $events
     * @return array<string,mixed>
     */
    private function exportDetail(AppStudioExport $export, \Illuminate\Support\Collection $events): array
    {
        return $this->exportSummary($export) + [
            'failure_code' => $export->last_error,
            'events' => $events->map(fn (object $e) => [
                'from_state' => $e->from_state,
                'to_state' => (string) $e->to_state,
                'actor_type' => $e->actor_type,
                'detail' => $e->detail,
                'at' => $e->created_at,
            ])->all(),
        ];
    }

    /**
     * The result digests of an export (I-7), null until it succeeds. Hashes only — a digest reveals
     * nothing about content and is the whole point of the verified-artifact contract.
     *
     * @return array<string,string|null>
     */
    private function checksums(AppStudioExport $export): array
    {
        return [
            'manifest_sha256' => $export->manifest_sha256,
            'template_tree_sha256' => $export->template_tree_sha256,
            'source_tree_sha256' => $export->source_tree_sha256,
            'archive_sha256' => $export->archive_sha256,
        ];
    }

    /**
     * The store's assets as secret-free summaries, newest first.
     *
     * @return array<int,array<string,mixed>>
     */
    private function assetList(int $projectId, int $storeId): array
    {
        return $this->assets->assetsForStore($projectId, $storeId)
            ->map(fn (AppStudioAsset $a) => $this->assetSummary($a))
            ->all();
    }

    /**
     * ONE asset, secret-free: id, kind, media type, size, dimensions, the sanitised display name, the
     * public Firebase app id and the parsed NON-SECRET summary — never the storage path, never a key.
     *
     * @return array<string,mixed>
     */
    private function assetSummary(AppStudioAsset $asset): array
    {
        return [
            'id' => (int) $asset->id,
            'kind' => (string) $asset->kind,
            'media_type' => $asset->media_type,
            'size_bytes' => (int) $asset->size_bytes,
            'width' => $asset->width,
            'height' => $asset->height,
            'original_name' => $asset->original_name,
            'client_app_id' => $asset->client_app_id,
            'meta' => $asset->meta,
            'created_at' => optional($asset->created_at)->toIso8601String(),
        ];
    }

    /**
     * GET api/admin/app-studio/operator/overview — OPERATOR-ONLY platform-wide ops visibility (AB-06).
     * A merchant/customer/driver principal is refused `not_authorised` (200 `status:0`, never 401). The
     * payload is secret-free (ids, store_key, states, counts). No new commercial permission is invented:
     * the gate is the existing operator role (`UserPolicy::isOperator`, operator-first).
     */
    public function operatorOverview(Request $request): JsonResponse
    {
        $principal = auth('web')->user();
        if (! $principal instanceof User || ! UserPolicy::isOperator($principal)) {
            return $this->refuse(self::OUTCOME_NOT_AUTHORISED, self::REFUSED_NOT_AUTHORISED);
        }

        return $this->success($this->projects->operatorOverview(), 'app_studio_operator_overview');
    }

    /**
     * The door guard, reused by every action. Returns [refusal|null, principal|null, storeId|null].
     * The store comes from the authenticated principal, never from request input.
     *
     * @return array{0: JsonResponse|null, 1: User|null, 2: int|null}
     */
    private function resolve(Request $request): array
    {
        $principal = auth('web')->user();
        if (! $principal instanceof User) {
            return [$this->refuse(self::OUTCOME_NOT_AUTHORISED, self::REFUSED_NOT_AUTHORISED), null, null];
        }

        $storeId = AdminApiStore::forPrincipal($request, $principal);
        if ($storeId === null) {
            return [$this->refuse(self::OUTCOME_NO_STORE, self::REFUSED_NO_STORE), null, null];
        }

        return [null, $principal, $storeId];
    }

    /** Secret-free summary of a project and its draft. */
    private function projectPayload(int $projectId, int $storeId): array
    {
        $project = $this->projects->findForStore($projectId, $storeId);
        $draft = $this->projects->draftForStore($projectId, $storeId);

        return [
            'state' => (string) $project->state,
            'store_key' => (string) $project->store_key,
            'template_pin' => $project->template_pin,
            'draft' => $draft === null ? null : [
                'form_schema_version' => (int) $draft->form_schema_version,
                'row_version' => (int) $draft->row_version,
                'has_configuration' => $draft->form_json !== null && $draft->form_json !== '',
                // The saved dashboard model, decoded, so the merchant workspace can PREFILL its editor
                // with what was last saved. It is the SAME secret-free config the merchant posted (app
                // name, colours, capability toggles); Firebase files and any secret live in separate
                // assets, never in `form_json`, so nothing secret is returned. An empty/invalid draft
                // yields an empty object, never null-vs-missing ambiguity.
                'form' => $this->draftForm($draft),
                'updated_at' => optional($draft->updated_at)->toIso8601String(),
            ],
        ];
    }

    /**
     * The draft's saved dashboard model as an array, or an empty object. Tolerant of a null/invalid
     * `form_json` (it decodes to `[]`), so the client always receives an object for the `form` key.
     *
     * @return array<string,mixed>
     */
    private function draftForm(\App\Models\AppStudioDraft $draft): array
    {
        if ($draft->form_json === null || $draft->form_json === '') {
            return [];
        }
        $decoded = json_decode((string) $draft->form_json, true);

        return is_array($decoded) ? $decoded : [];
    }

    /** The one place in the queue for work on a project's pictures. */
    private function turn(int $projectId): Lock
    {
        return Cache::lock('app-studio:generate:' . $projectId, 120);
    }

    private function refuse(string $outcome, string $phrase): JsonResponse
    {
        return $this->error(['outcome' => $outcome], $phrase);
    }

    private function refuseStoring(string $outcome, string $code): JsonResponse
    {
        return $this->error(['outcome' => $outcome, 'code' => $code], self::REFUSED_STORING[$code] ?? $code);
    }
}
