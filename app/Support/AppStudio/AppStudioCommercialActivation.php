<?php

namespace App\Support\AppStudio;

use App\Support\Control\FeatureControl;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Phase 07 App Builder (Amendment 04, AB-06) — THE SERVER-SIDE COMMERCIAL-ACTIVATION GATE.
 *
 * Amendment 04 §5 boundary: *"Commercial activation, source redistribution … stay OFF/deferred."* and
 * AB-REQ-06's acceptance: *"commercial activation gate defaults OFF"*. This class is the single,
 * technically-enforceable point that blocks any commercial-activation-dependent action unless an
 * operator-set entitlement flag is ON — and it DEFAULTS OFF. It is NOT a disabled button in a UI: the
 * refusal is decided on the server, so a hand-crafted request is refused exactly as the screen is.
 *
 * NO PRICING, QUOTA OR LICENSING SEMANTICS ARE INVENTED HERE. The gate is a boolean wired to the
 * EXISTING platform feature-control / SaaS-entitlement mechanism ({@see FeatureControl}). The operator
 * turns the entitlement on through that mechanism (an owner/SaaS decision outside App Builder); this
 * class only READS it and enforces the OFF-by-default refusal. Shipped code sets no target for the flag,
 * so it resolves OFF everywhere (`FeatureControl` answers `NotControlled` for an undeclared flag and the
 * caller-supplied default `false` then applies — fail-closed).
 */
class AppStudioCommercialActivation
{
    /**
     * The entitlement flag key, in the `FeatureControl` namespace. A feature a merchant never sees —
     * it governs a platform-wide operator capability, not a tenant's — so it carries no merchant-facing
     * copy and is targeted (if ever) only by an operator through the control plane.
     */
    public const FLAG = 'app_builder.commercial_activation';

    /** A stable machine code the door surfaces when the gate refuses; never a sentence to translate. */
    public const REFUSED_CODE = 'commercial_activation_disabled';

    /**
     * Is commercial activation enabled right now? DEFAULT FALSE.
     *
     * Platform-wide (no store subject): the entitlement governs the App Builder service, not one tenant.
     * `FeatureControl::enabled(..., default: false)` returns false both when no flag is declared
     * (`NotControlled`) and when the flag is `off` — the two fail-closed paths this gate depends on.
     */
    public function isActivated(): bool
    {
        return FeatureControl::enabled(self::FLAG, null, false);
    }

    /**
     * Enforce the gate: throw a 403 `HttpException` carrying the stable refusal code when commercial
     * activation is OFF. A controller maps this to a 200 `status:0` refusal (never a 4xx/401 to the
     * Flutter client). Call this at the top of any handler that performs a commercial-activation action.
     */
    public function assertActivated(): void
    {
        if (! $this->isActivated()) {
            throw new HttpException(403, self::REFUSED_CODE);
        }
    }

    /**
     * The gate's current state, secret-free, for the operator's read door.
     *
     * @return array{activated: bool, flag_key: string, resolved_state: string, default: string, server_enforced: bool}
     */
    public function status(): array
    {
        return [
            'activated' => $this->isActivated(),
            'flag_key' => self::FLAG,
            'resolved_state' => FeatureControl::decide(self::FLAG, null)->value,
            'default' => 'off',
            'server_enforced' => true,
        ];
    }
}
