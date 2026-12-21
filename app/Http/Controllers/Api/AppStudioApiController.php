<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Services\AppStudio\AppStudioProjectService;
use App\Support\Api\AdminApiStore;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
    private const OUTCOME_CONFLICT = 'conflict';

    private const REFUSED_NOT_AUTHORISED = 'This app builder is for store accounts.';
    private const REFUSED_NO_STORE = 'Choose a store first.';
    private const REFUSED_CONFLICT = 'The draft changed since you loaded it; reload and try again.';

    public function __construct(private readonly AppStudioProjectService $projects)
    {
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
            throw $e;
        }

        return $this->success($this->projectPayload((int) $project->id, $storeId) + ['outcome' => self::OUTCOME_SAVED], 'app_studio_project');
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

    private function refuse(string $outcome, string $phrase): JsonResponse
    {
        return $this->error(['outcome' => $outcome], $phrase);
    }
}
