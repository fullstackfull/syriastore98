<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Services\AppStudio\AppStudioOperatorService;
use App\Support\AppStudio\AppStudioCommercialActivation;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Phase 07 App Builder (Amendment 04, AB-06) — the SUPER ADMIN App Builder operations doors.
 *
 * OPERATOR-ONLY, PLATFORM-WIDE. Every action gates on `UserPolicy::isOperator()` FIRST (CLAUDE.md §1:
 * `isAbleTo()` alone refuses the platform operator, and operator status is a string comparison on
 * `users.type`). A merchant, customer or driver token passes `custom.auth` into its own guard, so
 * `auth('web')->user()` is null (customer/driver) or a non-operator `User` (merchant) — all three are
 * refused with HTTP 200 `status:0` `not_authorised`, NEVER 401 (a 401 force-logs-out the Flutter app).
 * No new commercial permission is invented: the gate is the existing super-admin role, exactly as the
 * AB-06 ops-overview door uses it.
 *
 * SECRET-FREE: the service returns ids, versions, public digests, states, failure classes, counts and
 * timestamps only — never manifest content, a Firebase value, a signing secret, or an archive blob.
 *
 * COMMERCIAL ACTIVATION: the gate is OFF by default and ENFORCED ON THE SERVER ({@see
 * AppStudioCommercialActivation}). The read door reports the state; the activation door refuses while the
 * operator-set entitlement flag is off and performs no pricing/licensing/redistribution when it is on.
 */
class AppStudioOperatorController extends Controller
{
    use ApiResponser;

    private const OUTCOME_NOT_AUTHORISED = 'not_authorised';
    private const REFUSED_NOT_AUTHORISED = 'This App Builder operations surface is for platform operators.';

    public function __construct(
        private readonly AppStudioOperatorService $ops,
        private readonly AppStudioCommercialActivation $commercial,
    ) {
    }

    /** GET api/admin/app-studio/operator/template-versions — the template version registry + status. */
    public function templateVersions(Request $request): JsonResponse
    {
        if (($refusal = $this->guard()) !== null) {
            return $refusal;
        }

        return $this->success(['versions' => $this->ops->templateVersions()], 'app_studio_template_versions');
    }

    /**
     * POST api/admin/app-studio/operator/template-versions/{templateVersion} — mark a version
     * supported/deprecated/withdrawn (forward-only; the model guard refuses a backward move). The id is a
     * route parameter (a PLATFORM resource; the operator owns all template versions, so there is no
     * tenant to confuse it with) and the status rides the body.
     */
    public function setTemplateVersionStatus(Request $request, int $templateVersion): JsonResponse
    {
        $operator = $this->operator();
        if ($operator === null) {
            return $this->refuse(self::OUTCOME_NOT_AUTHORISED, self::REFUSED_NOT_AUTHORISED);
        }

        $status = (string) $request->input('status');

        try {
            $version = $this->ops->setTemplateVersionStatus($templateVersion, $status, $operator);
        } catch (HttpException $e) {
            $outcome = $e->getStatusCode() === 404 ? 'not_found' : 'rejected';

            return $this->refuse($outcome, (string) $e->getMessage());
        }

        return $this->success([
            'outcome' => 'updated',
            'version' => [
                'id' => (int) $version->id,
                'template_id' => (string) $version->template_id,
                'version' => (string) $version->version,
                'status' => (string) $version->status,
                'usable' => $version->isUsable(),
            ],
        ], 'app_studio_template_versions');
    }

    /** GET api/admin/app-studio/operator/health — generator health + queue/worker monitoring. */
    public function health(Request $request): JsonResponse
    {
        if (($refusal = $this->guard()) !== null) {
            return $refusal;
        }

        return $this->success($this->ops->queueHealth(), 'app_studio_health');
    }

    /** GET api/admin/app-studio/operator/jobs — recent export jobs + failure diagnostics. */
    public function jobs(Request $request): JsonResponse
    {
        if (($refusal = $this->guard()) !== null) {
            return $refusal;
        }

        return $this->success(['jobs' => $this->ops->jobHistory()], 'app_studio_jobs');
    }

    /** GET api/admin/app-studio/operator/artifacts — artifact retention / prune status. */
    public function artifacts(Request $request): JsonResponse
    {
        if (($refusal = $this->guard()) !== null) {
            return $refusal;
        }

        return $this->success($this->ops->artifactLifecycle(), 'app_studio_artifacts');
    }

    /** GET api/admin/app-studio/operator/audit — App Builder operator audit history. */
    public function audit(Request $request): JsonResponse
    {
        $operator = $this->operator();
        if ($operator === null) {
            return $this->refuse(self::OUTCOME_NOT_AUTHORISED, self::REFUSED_NOT_AUTHORISED);
        }

        return $this->success(['entries' => $this->ops->auditHistory($operator)], 'app_studio_audit');
    }

    /** GET api/admin/app-studio/operator/commercial-activation — the gate state (activated=false default). */
    public function commercialStatus(Request $request): JsonResponse
    {
        if (($refusal = $this->guard()) !== null) {
            return $refusal;
        }

        return $this->success($this->commercial->status(), 'app_studio_commercial_activation');
    }

    /**
     * POST api/admin/app-studio/operator/commercial-activation — attempt a commercial activation action.
     *
     * The SERVER-SIDE enforcement point: it is refused unless the operator-set entitlement flag is ON
     * (default OFF), so a hand-crafted request is refused exactly as a disabled screen would be. No
     * pricing, quota, licence or redistribution is performed when permitted — the action records the
     * operator's intent in the audit log and returns the gate state. Shipped code never sets the flag on.
     */
    public function commercialActivate(Request $request): JsonResponse
    {
        $operator = $this->operator();
        if ($operator === null) {
            return $this->refuse(self::OUTCOME_NOT_AUTHORISED, self::REFUSED_NOT_AUTHORISED);
        }

        try {
            $this->commercial->assertActivated();
        } catch (HttpException $e) {
            // OFF by default -> refused on the server (200 status:0, never a 4xx/401).
            return $this->error([
                'outcome' => AppStudioCommercialActivation::REFUSED_CODE,
                'activated' => false,
            ], AppStudioCommercialActivation::REFUSED_CODE);
        }

        // Entitled: record the operator's commercial-activation acknowledgement. No financial semantics.
        AuditLog::record(
            'app_studio.commercial_activation.permitted',
            null,
            [],
            ['flag_key' => AppStudioCommercialActivation::FLAG],
            $operator
        );

        return $this->success([
            'outcome' => 'activation_permitted',
            'activated' => true,
        ], 'app_studio_commercial_activation');
    }

    /** The authenticated operator (`web` guard, operator-first), or null for any other principal. */
    private function operator(): ?User
    {
        $principal = auth('web')->user();

        if (! $principal instanceof User || ! UserPolicy::isOperator($principal)) {
            return null;
        }

        return $principal;
    }

    /** The shared refusal for a non-operator principal, or null when the operator is authorised. */
    private function guard(): ?JsonResponse
    {
        return $this->operator() === null
            ? $this->refuse(self::OUTCOME_NOT_AUTHORISED, self::REFUSED_NOT_AUTHORISED)
            : null;
    }

    private function refuse(string $outcome, string $phrase): JsonResponse
    {
        return $this->error(['outcome' => $outcome], $phrase);
    }
}
