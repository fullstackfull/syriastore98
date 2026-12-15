<?php

namespace App\Support\Iam;

/**
 * `IAM-001` — THE OPERATOR SURFACE, DIVIDED INTO AREAS A STAFF ACCOUNT CAN BE GIVEN OR DENIED.
 * =================================================================================================
 *
 * THE REQUIREMENT, VERBATIM: «صلاحيات دقيقة لموظفي Super Admin.» — *Fine-grained permissions for
 * Super Admin staff* (`docs/development/master-plan/DECISION-ID-REGISTER.md` §2, the IAM table,
 * row 1). Measured before anything was written: operator access in this product is BINARY. Every
 * operator-gated route carries `App\Http\Middleware\PlatformOperatorOnly`, whose whole test is
 * `UserPolicy::isOperator()` — a string comparison on `users.type` — so an account that can read
 * platform revenue can also decommission a Lynomia link, and nothing can express "this person
 * handles verification and nothing else".
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY THE AREA IS THE FIRST PATH SEGMENT AND NOT A PERMISSION NAME
 * -------------------------------------------------------------------------------------------------
 *
 * Laratrust is the permission system here, and `config('laratrust.permissions_as_gates') === false`
 * — so `@can()` and `$user->can()` are ALWAYS false, measured. More decisively, CLAUDE.md records
 * why the operator screens are gated on `users.type` rather than on a permission name in the first
 * place: **a merchant creates their own roles, so a permission is substantially self-assignable
 * while `users.type` is not.** Dividing the operator surface with permission names would reopen
 * exactly that door. The URL's own first segment under `platform/` is already how the surface is
 * organised, it is not writable by any principal, and it can be CENSUSED against the booted router
 * — which is the property that matters: a new operator route in an undeclared area fails a test
 * instead of being silently ungoverned.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE SAFE SET IS THE DECLARED ONE. ANYTHING ELSE IS A RESIDUAL, BY NAME.
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md: *"when a census hunts for something dangerous, enumerate the SAFE set instead"* — a
 * list of dangerous spellings is always short by the one nobody thought of. So `AREAS` below is the
 * safe set, `RESIDUAL_PREFIXES` names the operator routes that are NOT under `platform/` and are
 * therefore NOT governed by an area (measured: the `super-admin/lynomia-integration/*` family and
 * two `zid/*` routes), and `OperatorAreaCensusTest` asserts in BOTH directions against the real
 * router: every operator-gated route resolves to a declared area or a declared residual, and every
 * declared area and residual still has at least one route. A route added to a residual family is a
 * route a restricted staff account still reaches, which is a fact about this control's reach and is
 * stated here rather than discovered later — the second-door lesson `GAP-198` paid for, where the
 * governed-action list was built by reading the operator SURFACE and missed `plan.destroy`.
 */
final class OperatorAreas
{
    /**
     * THE AREA THAT CANNOT BE GRANTED.
     *
     * Managing who may reach what is reserved to an UNRESTRICTED operator. If it were grantable, a
     * restricted staff account holding it could widen itself, and the control would be decorative.
     * `OperatorAreaAccess::permits()` answers false for it whenever a restriction exists, whatever
     * the stored set says, so a hand-written row cannot grant it either.
     */
    public const SELF_GOVERNING = 'operator-access';

    /**
     * Every first path segment under `platform/` that carries `PlatformOperatorOnly`.
     *
     * Measured from the booted router rather than read off the route file, because route-level
     * middleware is attached per declaration and a group's text does not tell you what resolved.
     * Ordered as the operator's navigation reads, not alphabetically.
     *
     * @var list<string>
     */
    public const AREAS = [
        'analytics',
        'revenue',
        'resources',
        'operations',
        'stores',
        'decisions',
        'approvals',
        'verification',
        'support-access',

        /*
         * `support-console`, ADDED 2026-12-13 WITH `SUPPORT-004`'s FOURTH CLAUSE, and the choice
         * between declaring it and folding it into `support-access` is worth the paragraph.
         *
         * `OperatorAreaCensusTest` named `platform/support-console` and
         * `platform/support-console/{grant}/{slice}` as belonging to no area, which means an
         * AREA-RESTRICTED operator passed the area check on them: `forPath()` answers null for an
         * undeclared segment and null means *"this control has nothing to say"*. Declaring the
         * segment therefore SUBTRACTS reach, as the three added on 2026-12-07 did.
         *
         * IT IS A SEPARATE AREA FROM `support-access` ON PURPOSE, and the distinction is a real
         * one rather than an artifact of the path. The `support-access` screens WORK THE GRANTS --
         * request, approve, decline, revoke. The console READS THE MERCHANT'S OWN DATA under a
         * grant: their orders, their catalogue, their customers. Those are different powers, and
         * keeping them separable is what lets an organisation give one staff member the authority
         * to approve support access and another the job of using it -- a maker/checker split that
         * one combined area would make unexpressible. The cost is that a staff account doing both
         * needs both areas named, which is visible on the operator-access screen rather than
         * silent.
         *
         * THE CAPABILITY AXIS IS DELIBERATELY NOT SPLIT THE SAME WAY: both console handlers map to
         * `PLATFORM_SUPPORT_ACCESS` in `OperatorCapabilityMap::OPERATOR_SURFACE`, because a
         * capability that nobody could hold without the queue's would be dead code. Areas answer
         * *which screens*, capabilities answer *which powers*, and this surface is one power over
         * two screen families.
         */
        'support-console',
        'incidents',
        'maintenance',
        'feature-control',
        'release-notes',
        'site-content',
        'documentation',

        /*
         * THREE MORE `platform/` SEGMENTS, ADDED 2026-12-07 AT INTEGRATION. The host-claims operator
         * screen (`P1-SEC-32`(d) / `D4`), the security-event log, and the Super Admin staff screen
         * landed with their routes but were not in this vocabulary, so `OperatorAreaCensusTest` named
         * them. All three are GRANTABLE, and that keeps `operator-access` the ONE reserved area
         * (`grantable()` filters out only `SELF_GOVERNING`).
         *
         * ADDING A SEGMENT HERE CAN ONLY SUBTRACT REACH, NEVER WIDEN IT, which is why grantable is
         * safe. `OperatorAreaAccess::permits()` IS consulted at runtime -- inside
         * `PlatformOperatorOnly::handle()`, on `OperatorAreas::forPath($request->path())` -- but it
         * returns true for an unknown/null area and for an unrestricted operator, so it only ever
         * removes a route from an AREA-RESTRICTED operator's reach. Before this change
         * `forPath('platform/staff')` was null (the segment was undeclared), so EVERY area-restricted
         * operator passed the area check there; after it, one lacking the `staff` area is refused. So
         * declaring these three strictly reduces the reachable population.
         *
         * And the reservation of staff management against a CAPABILITY-scoped operator is the
         * capability gate, not this area: `OperatorCapabilityMap` maps `OperatorStaffController@*`
         * AND `OperatorAccessController@*` to the NOT-GRANTABLE `PLATFORM_STAFF`, and
         * `OperatorCapabilityGate` (global web/api middleware) refuses them before the area is even
         * consulted. A grantable `staff` area therefore cannot open staff management to any scoped
         * operator.
         */
        'host-claims',
        'security-log',
        'staff',

        /*
         * THE TWO AREAS THAT ARE NOT `platform/` SEGMENTS, AND THE CENSUS IS WHY THEY ARE HERE.
         *
         * `OperatorAreaCensusTest` was RED the first time it ran, naming EIGHT operator-gated
         * routes outside `platform/`: `plan-disable`, `plan-coupon` and its four CRUD siblings,
         * `refund/{id}/{user_id}`, and `order_approve/{id}` / `order_reject/{id}`. They are the
         * most consequential routes behind this gate -- withdrawing a plan from sale, a
         * subscription refund, approving a bank transfer -- and declaring them a RESIDUAL would
         * have shipped a control whose most dangerous doors were the open ones.
         *
         * `plan-disable` is also the route CLAUDE.md names as the measured operator-gate defect
         * (`GAP-307`), and `plan.destroy` is the second door `GAP-198` found by the same kind of
         * surface-reading. So the lesson is literal here: the surface is not the `platform/`
         * prefix, and a vocabulary keyed only on that prefix would have been wrong in the
         * direction that matters.
         */
        'plans',
        'payments',

        self::SELF_GOVERNING,
    ];

    /**
     * FIRST PATH SEGMENT -> AREA, for operator routes that are not under `platform/`.
     *
     * Keyed on the first segment and nothing finer, because that is what cannot be influenced by a
     * caller: the router matched it. A map value must be a declared area, asserted by the census.
     *
     * @var array<string, string>
     */
    public const SEGMENT_AREAS = [
        'plan-disable' => 'plans',
        'plan-coupon' => 'plans',
        'refund' => 'payments',
        'order_approve' => 'payments',
        'order_reject' => 'payments',
    ];

    /**
     * THE AREA A **GOVERNED ACTION** BELONGS TO — keyed on the action, not on a path.
     *
     * ADDED 2026-12-06, AND THE REASON IS A MEASUREMENT RATHER THAN SYMMETRY.
     * `RequiresTwoPersonApproval` is `web` GROUP middleware and `PlatformOperatorOnly` is ROUTE
     * middleware on the routes it guards, so when the approval door HOLDS a request the area check
     * never runs. The door therefore has to ask the area question itself, and the question it can
     * ask honestly is about the ACTION it already resolved — not about the request path.
     *
     * WHY NOT `forPath()` THERE. `plan.disable`'s uri is `plan-disable`, whose first segment is in
     * `SEGMENT_AREAS`; `plan.delete`'s uri is `plan/{plan}`, whose first segment is `plan` and is
     * **NOT** — measured, `forPath('plan/5')` is null. So a path-derived area would have left the
     * MORE destructive of the two governed actions ungoverned by any area, which is the
     * open-dangerous-door shape the census refused once already. And adding `'plan'` to
     * `SEGMENT_AREAS` would be worse than this map: it would make `forPath()` report an area for
     * every `Route::resource('plan')` route, none of which carries `PlatformOperatorOnly` at all,
     * so the vocabulary would OVERSTATE the control's reach — the same sin as understating it.
     *
     * `RequiresTwoPersonApproval::GOVERNED` is keyed on the HANDLER for a documented reason: a
     * second declaration of either uri is still governed. Keying the area on the action keeps that
     * property; a path-derived area would silently become null on a uri respelling.
     *
     * The two vocabularies cannot drift where they both speak:
     * `OperatorAreaCensusTest::test_a_governed_actions_area_agrees_with_the_path_vocabulary`
     * asserts agreement for every governed action whose uri first segment is in `SEGMENT_AREAS`,
     * and that every value here is a declared area.
     *
     * @var array<string, string>
     */
    public const ACTION_AREAS = [
        'plan.disable' => 'plans',
        'plan.delete' => 'plans',
        /*
         * `host_claim.release` (`SuperAdminHostClaimsController@release`) is wired to two-person
         * approval and belongs to the `host-claims` area; added 2026-12-07 when that screen landed.
         * Its uri `platform/host-claims/release` has first segment `platform`, which is NOT in
         * `SEGMENT_AREAS`, so the path/action agreement check does not apply to it -- `forAction()`
         * alone resolves it, which is the whole reason the governed-action vocabulary exists.
         */
        'host_claim.release' => 'host-claims',
    ];

    /** The area a governed action belongs to, or null when it is not in the vocabulary. */
    public static function forAction(string $action): ?string
    {
        $area = self::ACTION_AREAS[$action] ?? null;

        return $area !== null && self::isKnown($area) ? $area : null;
    }

    /**
     * Operator-gated routes that are NOT under `platform/` and are therefore ungoverned by an area.
     *
     * NOT a to-do list and not an oversight: these are whole feature families with their own
     * authorisation stories (`super-admin/lynomia-integration/*` is the first-party LynomiaChat
     * integration, `zid/*` the Zid channel), and bringing them under an area would mean asserting
     * which area they belong to — a product judgement. They are declared so that the control's
     * reach is a stated fact. A restricted account REACHES them.
     *
     * @var list<string>
     */
    public const RESIDUAL_PREFIXES = [
        'super-admin/lynomia-integration',
        'zid',
    ];

    private function __construct()
    {
    }

    /** Is this one of the declared areas? */
    public static function isKnown(mixed $area): bool
    {
        return is_string($area) && in_array($area, self::AREAS, true);
    }

    /**
     * The area a request path belongs to, or null when the path is not an area-governed one.
     *
     * Null means "this control has nothing to say", NOT "refuse": a residual route and a route with
     * no operator gate at all both land here, and the middleware's own operator test still applies.
     * Taking the segment from the ROUTE PATH and never from a query value is the point — CLAUDE.md
     * records a predicate built from caller-supplied input as four separate defects.
     */
    public static function forPath(?string $path): ?string
    {
        $trimmed = trim((string) $path, '/');

        if ($trimmed === '') {
            return null;
        }

        $segments = explode('/', $trimmed);
        $first = $segments[0] ?? '';

        if ($first !== 'platform') {
            /* An operator route outside `platform/`. The map is exhaustive by census, so an
               unmapped segment answers null and is NOT refused here -- the middleware's own
               operator test still owns it, and the census is what makes the omission visible. */
            return self::SEGMENT_AREAS[$first] ?? null;
        }

        $candidate = $segments[1] ?? '';

        return self::isKnown($candidate) ? $candidate : null;
    }

    /**
     * The areas a staff account may legitimately be given.
     *
     * Everything except the self-governing one. Expressed here rather than in the screen so the
     * form, the validator and the predicate cannot disagree about what is offerable.
     *
     * @return list<string>
     */
    public static function grantable(): array
    {
        return array_values(array_filter(
            self::AREAS,
            static fn (string $area): bool => $area !== self::SELF_GOVERNING
        ));
    }

    /**
     * Normalise a SUBMITTED set, for the WRITE path: grantable only, de-duplicated, declared order.
     *
     * ORDER IS THE DECLARED ONE AND NOT THE SUBMITTED ONE, so a stored set is comparable byte for
     * byte however the form posted it, and the screen reads in one order for everybody.
     *
     * @param  mixed  $areas
     * @return list<string>
     */
    public static function normalise(mixed $areas): array
    {
        return self::inDeclaredOrder($areas, self::grantable());
    }

    /**
     * Recognise a STORED set, for the READ path: ANY declared area, including the reserved one.
     *
     * WHY THE READ PATH IS DELIBERATELY WIDER THAN THE WRITE PATH, AND A MUTATION RUN IS WHY THIS
     * METHOD EXISTS AT ALL. It used to read through `normalise()`, so a stored set could never
     * contain `operator-access` — which meant `OperatorAreaAccess::permits()`'s reservation of that
     * area was never the thing answering, and deleting that reservation left every test GREEN. The
     * mutation *"the un-grantable area becomes grantable by a stored row"* SURVIVED. That is
     * exactly CLAUDE.md's *two guards that make each other untestable are not twice as safe*,
     * found in this slice's own code by its own roster.
     *
     * So the two paths now answer two different questions and each is independently observable:
     * `normalise()` says what may be STORED, and the reservation in `permits()` says what may be
     * REACHED. With this reader, a hand-written row CAN carry the reserved area, the reservation is
     * the only thing that refuses it, and removing the reservation fails a test.
     *
     * @param  mixed  $areas
     * @return list<string>
     */
    public static function recognise(mixed $areas): array
    {
        return self::inDeclaredOrder($areas, self::AREAS);
    }

    /**
     * ONE copy of the de-duplicate-and-order walk, because two would be two things to get wrong.
     *
     * @param  mixed  $areas
     * @param  list<string>  $permitted
     * @return list<string>
     */
    private static function inDeclaredOrder(mixed $areas, array $permitted): array
    {
        $submitted = is_array($areas) ? $areas : [];
        $wanted = [];

        foreach ($submitted as $candidate) {
            if (is_string($candidate)) {
                $wanted[trim($candidate)] = true;
            }
        }

        return array_values(array_filter(
            $permitted,
            static fn (string $area): bool => isset($wanted[$area])
        ));
    }
}
