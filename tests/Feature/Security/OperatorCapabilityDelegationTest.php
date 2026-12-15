<?php

namespace Tests\Feature\Security;

use App\Http\Controllers\OperatorStaffController;
use App\Http\Middleware\OperatorCapabilityGate;
use App\Models\Customer;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Support\Iam\OperatorCapabilities;
use App\Support\Iam\OperatorCapabilityMap;
use App\Support\Iam\OperatorDelegations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\StripsSourceComments;

/**
 * `IAM-001` — FINE-GRAINED PERMISSIONS FOR SUPER ADMIN STAFF.
 * =================================================================================================
 *
 * WHAT WAS MISSING, QUOTED FROM THE DOCUMENT THAT MEASURED IT.
 * `docs/development/phase-6/PHASE-06-IAM-FAMILY.md` §2 classifies `IAM-001` as **MISSING
 * FUNCTIONALITY (large)** and §3 states both the gap and the shape of the answer:
 *
 *   *"Operator access is all-or-nothing … There is no third state. An operator assistant who should
 *   read the platform revenue screen but must not disable a plan CANNOT BE EXPRESSED TODAY."*
 *
 *   *"What `IAM-001` would need: a capability namespace a tenant cannot reach at all — not a
 *   `permissions` row. Concretely: a first-party list of operator capabilities, a grant table keyed
 *   on `users.id`, and `PlatformOperatorOnly` re-expressed as 'operator AND holds this capability',
 *   with the owner (a full operator) holding every capability implicitly so the control cannot lock
 *   the platform out."*
 *
 * All four of those exist now, and this file is the evidence. §3's three reasons for not building
 * it are each answered rather than waved at, and the answers are asserted:
 *
 *   1. *"It re-gates 57 routes … reversing the operator-first ordering is a lockout rather than a
 *      tightening."* Answered by making the new behaviour reachable ONLY by a principal that does
 *      not exist on a stock install. `test_premise_the_gate_is_inert_for_every_principal_that_
 *      exists_on_a_stock_install` asserts it for a merchant, a shopper, and the platform operator
 *      themselves, in both directions.
 *   2. *"There is no second operator account to grant anything to."* Answered by the provisioning
 *      screen, which is also what `IAM-003` §5.2 was waiting on.
 *   3. *"Which subsets exist is a policy question."* Answered by deriving the vocabulary from the
 *      operator surface the repository already has, and by a two-sided census that makes a new
 *      operator screen a RED TEST rather than a screen a support assistant can open.
 *
 * -------------------------------------------------------------------------------------------------
 *  EVERY REFUSAL IS ASSERTED BY CALLING THE HANDLER OR THE MIDDLEWARE, NOT BY DRIVING THE ROUTE
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md / `GAP-307`: *a handler-level check behind an `abort()`ing middleware is INVISIBLE to an
 * HTTP test.* The five `platform/staff` routes carry `PlatformOperatorOnly`, which answers 403
 * before the handler runs — so an HTTP probe returns 403 whether or not the handler checks
 * anything, and `PlanController::planDisable` admitted a `Customer` typed `super admin` behind
 * exactly such a green gate. So each handler is driven by constructing the controller and calling
 * the method with the principal signed in and no middleware in the way, and the gate itself is
 * driven by constructing the middleware and handing it a `Request` bound to a real route.
 *
 * AND EVERY REFUSAL IS KEYED ON ITS REASON. A 302 from a missing row and a 302 from a gate are the
 * same status and opposite facts; worse, CLAUDE.md records (2026-12-02) that the ownership guards'
 * flash and `PlanModuleCheck`'s translate to the SAME 18 bytes, so no flash alone can say which
 * middleware answered. The gate's refusal therefore NAMES THE MISSING CAPABILITY, which no other
 * refusal in this application emits, and the cases assert that string. The handler refusals assert
 * an `HttpException` of exactly 403 — exactly, because without the `instanceof User` clause a
 * `Customer` reaches the handler and raises a 500, and a 500 is not a refusal.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE PREMISE THAT MAKES EVERY POSITIVE CASE MEAN SOMETHING
 * -------------------------------------------------------------------------------------------------
 *
 * A capability test can pass because the capability was held, or because the gate was never asked.
 * So every "admitted" case has a matching "refused" case on the SAME route and principal shape
 * with one capability removed — CLAUDE.md's positive control, which is the only discriminator that
 * works here for the reason `MarketingStoreScreenOwnershipTest` records: a gate refusal and an
 * entitlement refusal cannot be told apart by their flash, but an entitlement gate *"cannot refuse
 * one request while admitting the other"*.
 */
final class OperatorCapabilityDelegationTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    protected function setUp(): void
    {
        parent::setUp();

        /* The memo is per PROCESS and the table is built per TEST by `RefreshDatabase`, so a value
           cached by an earlier case would answer for a database that no longer exists. */
        OperatorDelegations::forgetSchemaMemo();
    }

    /* ---------------------------------------------------------------------------------------- */
    /*  PREMISES                                                                                 */
    /* ---------------------------------------------------------------------------------------- */

    /**
     * PREMISE: THE MIGRATION RAN HERE.
     *
     * Everything below reads or writes `operator_capability_grants`, and `OperatorDelegations`
     * answers "no delegation" — i.e. FULL OPERATOR — when the table is absent. That is the right
     * production behaviour and it would make every refusal case below pass vacuously, so the table
     * is asserted to exist before anything else.
     */
    #[Test]
    public function test_premise_the_delegation_table_exists_in_this_test_database(): void
    {
        $this->assertTrue(OperatorDelegations::tableExists(),
            'the `operator_capability_grants` migration did not run, so every refusal below would '
            . 'pass by the absent-table branch rather than by the gate.');
    }

    /**
     * PREMISE, AND THE ONE THAT ANSWERS §3's BLAST-RADIUS OBJECTION: THE GATE IS INERT FOR EVERY
     * PRINCIPAL THAT EXISTS ON A STOCK INSTALL.
     *
     * Asserted in BOTH directions on each principal: the gate passes them through on a route that
     * REQUIRES a capability, and the same route refuses a scoped operator who lacks it. Without
     * the second half "the gate passed them" is also what a gate that does nothing at all looks
     * like.
     */
    #[Test]
    public function test_premise_the_gate_is_inert_for_every_principal_that_exists_on_a_stock_install(): void
    {
        $route = $this->operatorRouteRequiring(OperatorCapabilities::PLATFORM_REVENUE);

        /* Nobody signed in. */
        $this->assertTrue($this->gateAdmits($route), 'the gate refused an anonymous request.');

        [$merchant] = $this->makeTenant();
        $this->actingAs($merchant);
        $this->assertTrue($this->gateAdmits($route), 'the gate refused a merchant.');

        /* THE PLATFORM'S OWN OPERATOR, with no delegation row: every capability implicitly. This is
           the clause that stops the control locking the platform out of itself, which `IAM-001`'s
           own requirement names. */
        $operator = $this->makePlatformAdmin();
        $this->actingAs($operator);
        $this->assertSame(0, DB::table(OperatorDelegations::TABLE)->count(),
            'the stock-install premise is broken: a delegation row exists before anything delegated.');
        $this->assertTrue($this->gateAdmits($route), 'the gate refused a FULL platform operator.');

        /* THE OTHER DIRECTION. Without this the three passes above are satisfied by a gate that
           admits everybody. */
        $staff = $this->makePlatformAdmin();
        OperatorDelegations::delegate($operator, $staff, [OperatorCapabilities::PLATFORM_ANALYTICS], 'reads traffic only');

        $this->actingAs(User::find($staff->id));
        $this->assertFalse($this->gateAdmits($route),
            'the gate admitted a scoped operator on a route whose capability they do not hold, so '
            . 'every pass above proves nothing.');
    }

    /* ---------------------------------------------------------------------------------------- */
    /*  THE CENSUSES — two-sided, so a new operator screen is a red test                         */
    /* ---------------------------------------------------------------------------------------- */

    /**
     * EVERY ROUTE CARRYING `PlatformOperatorOnly` RESOLVES A REAL CAPABILITY.
     *
     * Keyed on `$route->getActionName()` — the skill's §7 rule, after four censuses in this
     * repository missed what they claimed to cover by keying on a uri spelling. `DENY` is a
     * failure here rather than an acceptable default: default-deny is the right RUNTIME answer and
     * the wrong state to ship, because a screen nobody classified is a screen nobody decided about.
     */
    #[Test]
    public function test_every_operator_gated_route_resolves_a_capability(): void
    {
        $unresolved = [];
        $seen = 0;

        foreach (Route::getRoutes() as $route) {
            if (! OperatorCapabilityMap::carriesTheOperatorGate($route)) {
                continue;
            }

            $seen++;
            $capability = OperatorCapabilityMap::capabilityFor($route);

            if ($capability === OperatorCapabilityMap::DENY
                || $capability === null
                || $capability === OperatorCapabilityMap::SHARED
                || ! OperatorCapabilities::exists($capability)) {
                $unresolved[] = $route->uri().' -> '.$route->getActionName();
            }
        }

        $this->assertGreaterThan(60, $seen,
            'the census read only '.$seen.' operator-gated routes; `PlatformOperatorOnly` carried '
            . '68 when this was written, so the scan found almost nothing and would pass vacuously.');

        $this->assertSame([], $unresolved,
            "A route behind `PlatformOperatorOnly` resolves no operator capability, so a scoped "
            . "operator is refused it by default-deny and nobody has decided which capability it "
            . "belongs to. Add it to `OperatorCapabilityMap::OPERATOR_SURFACE`:\n  "
            . implode("\n  ", $unresolved));
    }

    /**
     * AND THE OTHER DIRECTION: NO ENTRY NAMES A HANDLER NO OPERATOR-GATED ROUTE USES.
     *
     * A classification about a route that has moved reads as cover for a surface nobody has looked
     * at — `OperatorPlanDeletionApprovalTest` states the same rule for its own dispositions.
     */
    #[Test]
    public function test_no_operator_surface_entry_names_a_handler_no_gated_route_uses(): void
    {
        $live = [];

        foreach (Route::getRoutes() as $route) {
            if (OperatorCapabilityMap::carriesTheOperatorGate($route)) {
                $live[$route->getActionName()] = true;
            }
        }

        $stale = array_values(array_diff(
            array_keys(OperatorCapabilityMap::OPERATOR_SURFACE),
            array_keys($live)
        ));

        $this->assertSame([], $stale,
            "`OperatorCapabilityMap::OPERATOR_SURFACE` classifies handlers that no route behind "
            . "`PlatformOperatorOnly` uses. Either the route moved off the gate or the handler was "
            . "renamed, and either way the entry is now a statement about nothing:\n  "
            . implode("\n  ", $stale));
    }

    /**
     * EVERY DISPOSITION KEY IS CLASSIFIED, IN BOTH DIRECTIONS.
     *
     * `config('operator_approvals.route_dispositions')` is the measured census of
     * operator-reachable handlers — the union of "carries `PlatformOperatorOnly`" and "asks the
     * operator question in the handler, in EITHER spelling", which `IAM-003` §4.2 built after
     * reading one spelling measured 15 where there are 36. Reusing it rather than making a second
     * copy is the same rule as citing a method rather than a line, and it is why the `plan.destroy`
     * shape — a dangerous operator door whose gate is in the handler — cannot hide from this gate.
     */
    #[Test]
    public function test_every_operator_reachable_handler_is_classified_for_delegation(): void
    {
        $dispositions = [];

        foreach ((array) config('operator_approvals.route_dispositions', []) as $bucket) {
            foreach (array_keys((array) $bucket) as $action) {
                $dispositions[$action] = true;
            }
        }

        $this->assertGreaterThan(90, count($dispositions),
            'the dispositions census read '.count($dispositions).' handlers; it held 102 when this '
            . 'was written, so the config did not load and this case would pass vacuously.');

        $classified = OperatorCapabilityMap::OPERATOR_SURFACE
            + OperatorCapabilityMap::SHARED_SURFACE
            + OperatorCapabilityMap::BEYOND_THE_DISPOSITIONS;

        /* `Closure` is resolved by uri prefix and cannot be keyed by action — `IAM-003`'s own
           census states this blind spot and pins the count at two. */
        $unclassified = array_values(array_diff(
            array_keys($dispositions),
            array_keys($classified),
            ['Closure']
        ));

        $this->assertSame([], $unclassified,
            "An operator-reachable handler has no delegation classification, so a scoped operator "
            . "reaches it with whatever they hold. Give it a capability in "
            . "`OperatorCapabilityMap::SHARED_SURFACE`, or `SHARED` with the reason it is not an "
            . "operator capability:\n  " . implode("\n  ", $unclassified));

        $invented = array_values(array_diff(
            array_keys(OperatorCapabilityMap::SHARED_SURFACE),
            array_keys($dispositions)
        ));

        $this->assertSame([], $invented,
            "`SHARED_SURFACE` classifies a handler the dispositions census does not carry. That set "
            . "is defined as 'every disposition key', so an extra entry means either the census "
            . "moved or the entry belongs in `BEYOND_THE_DISPOSITIONS` with its own stated "
            . "reason:\n  " . implode("\n  ", $invented));
    }

    /**
     * THE TWO CLOSURE ROUTES RESOLVE, AND THE PREFIX TABLE IS NOT DEAD.
     *
     * Every closure route in the application answers the single string `Closure`, so a `Closure`
     * key in the action map would require one capability of a scoped operator on EVERY unnamed
     * closure route in the product. Both halves are asserted: the operator-gated closures resolve a
     * real capability, and an ordinary closure route outside the gate resolves nothing at all.
     */
    #[Test]
    public function test_the_operator_gated_closure_routes_resolve_and_ordinary_closures_do_not(): void
    {
        $gatedClosures = 0;
        $ungatedClosure = null;

        foreach (Route::getRoutes() as $route) {
            if ($route->getActionName() !== 'Closure') {
                continue;
            }

            if (OperatorCapabilityMap::carriesTheOperatorGate($route)) {
                $gatedClosures++;
                $this->assertTrue(
                    OperatorCapabilities::exists((string) OperatorCapabilityMap::capabilityFor($route)),
                    'the operator-gated closure at '.$route->uri().' resolves no real capability.'
                );
            } elseif ($ungatedClosure === null) {
                $ungatedClosure = $route;
            }
        }

        $this->assertSame(2, $gatedClosures,
            'the gate carried exactly two closure routes (the `zid` diagnostics) when this was '
            . 'written; it now carries '.$gatedClosures.', so the prefix table needs re-reading.');

        $this->assertNotNull($ungatedClosure,
            'no closure route outside the gate was found, so the second half of this case — that a '
            . 'bare `Closure` action does NOT pick up the integrations capability — was never asked.');

        $this->assertNull(OperatorCapabilityMap::capabilityFor($ungatedClosure),
            'an ordinary closure route at '.$ungatedClosure->uri().' resolves a capability, so '
            . 'every unnamed closure in the product is now gated by one.');
    }

    /* ---------------------------------------------------------------------------------------- */
    /*  THE GATE                                                                                 */
    /* ---------------------------------------------------------------------------------------- */

    /**
     * A SCOPED OPERATOR IS ADMITTED WHERE THEY HOLD THE CAPABILITY AND REFUSED WHERE THEY DO NOT,
     * ON THE SAME SCREEN FAMILY — which is §3's "assistant who may read revenue but must not
     * disable a plan", the example that requirement says cannot be expressed today.
     */
    #[Test]
    public function test_the_example_the_requirement_says_cannot_be_expressed_now_can_be(): void
    {
        $operator = $this->makePlatformAdmin();
        $assistant = $this->makePlatformAdmin();

        OperatorDelegations::delegate(
            $operator,
            $assistant,
            [OperatorCapabilities::PLATFORM_REVENUE],
            'reads the platform revenue screen and nothing else'
        );

        $this->actingAs(User::find($assistant->id));

        $this->assertTrue(
            $this->gateAdmits($this->operatorRouteRequiring(OperatorCapabilities::PLATFORM_REVENUE)),
            'the assistant was refused the revenue screen they were delegated.'
        );

        $this->assertFalse(
            $this->gateAdmits($this->operatorRouteRequiring(OperatorCapabilities::PLATFORM_BILLING)),
            'the assistant reached a plan screen with no billing capability.'
        );
    }

    /** THE REFUSAL NAMES THE MISSING CAPABILITY, which is the only discriminator no other refusal emits. */
    #[Test]
    public function test_the_refusal_names_the_capability_that_was_missing(): void
    {
        $operator = $this->makePlatformAdmin();
        $assistant = $this->makePlatformAdmin();

        OperatorDelegations::delegate($operator, $assistant, [OperatorCapabilities::PLATFORM_ANALYTICS], 'traffic only');
        $this->actingAs(User::find($assistant->id));

        $route = $this->operatorRouteRequiring(OperatorCapabilities::PLATFORM_BILLING);
        $response = $this->runGate($route);

        $this->assertSame(302, $response->getStatusCode());

        $flash = session('error');

        $this->assertIsString($flash, 'the gate refused with no reason in the session at all.');

        $this->assertStringContainsString(
            __(OperatorCapabilities::labelKey(OperatorCapabilities::PLATFORM_BILLING)),
            $flash,
            'the refusal does not name the missing capability, so it is indistinguishable from '
            . "`PlanModuleCheck`'s refusal and from an ownership guard's — CLAUDE.md measured all "
            . 'three translating to the same 18 bytes.'
        );
    }

    /** A JSON caller gets 403 and NEVER 401: the shipped Flutter app forces a logout on any 401. */
    #[Test]
    public function test_a_json_caller_is_refused_with_403_and_not_401(): void
    {
        $operator = $this->makePlatformAdmin();
        $assistant = $this->makePlatformAdmin();

        OperatorDelegations::delegate($operator, $assistant, [OperatorCapabilities::PLATFORM_ANALYTICS], 'traffic only');
        $this->actingAs(User::find($assistant->id));

        $route = $this->operatorRouteRequiring(OperatorCapabilities::PLATFORM_REVENUE);
        $response = $this->runGate($route, json: true);

        $this->assertSame(403, $response->getStatusCode(),
            'a JSON refusal of 401 would force the shipped Flutter app to log the operator out and '
            . 'clear their stored preferences.');
    }

    /**
     * A REVOKED DELEGATION HOLDS NOTHING AND IS NOT PROMOTED.
     *
     * The direction that would be a privilege escalation by deletion: if `revoke()` removed the
     * row, "no row" would be reached — and "no row" means FULL OPERATOR, so withdrawing a support
     * assistant's access would have handed them the platform.
     */
    #[Test]
    public function test_withdrawing_a_delegation_refuses_everything_rather_than_granting_everything(): void
    {
        $operator = $this->makePlatformAdmin();
        $assistant = $this->makePlatformAdmin();

        OperatorDelegations::delegate($operator, $assistant, [OperatorCapabilities::PLATFORM_REVENUE], 'reads revenue');
        OperatorDelegations::revoke($operator, User::find($assistant->id));

        $this->assertSame(1, DB::table(OperatorDelegations::TABLE)->where('user_id', $assistant->id)->count(),
            'revoking DELETED the delegation row, and an absent row means FULL OPERATOR.');

        $this->actingAs(User::find($assistant->id));

        $this->assertFalse(
            $this->gateAdmits($this->operatorRouteRequiring(OperatorCapabilities::PLATFORM_REVENUE)),
            'a withdrawn delegation still admits the capability it used to carry.'
        );

        $this->assertFalse(
            $this->gateAdmits($this->operatorRouteRequiring(OperatorCapabilities::PLATFORM_BILLING)),
            'a withdrawn delegation admits a capability it never carried, which is the promotion '
            . 'this design exists to prevent.'
        );
    }

    /** PROMOTING deletes the row and restores every capability. The opposite action, named apart. */
    #[Test]
    public function test_promoting_deletes_the_row_and_restores_full_access(): void
    {
        $operator = $this->makePlatformAdmin();
        $assistant = $this->makePlatformAdmin();

        OperatorDelegations::delegate($operator, $assistant, [OperatorCapabilities::PLATFORM_REVENUE], 'reads revenue');
        OperatorDelegations::promoteToFullOperator($operator, User::find($assistant->id));

        $this->assertSame(0, DB::table(OperatorDelegations::TABLE)->where('user_id', $assistant->id)->count());

        $this->actingAs(User::find($assistant->id));

        $this->assertTrue(
            $this->gateAdmits($this->operatorRouteRequiring(OperatorCapabilities::PLATFORM_BILLING)),
            'a promoted operator is still refused a capability no delegation now narrows.'
        );
    }

    /**
     * A DOOR DECLARED `SHARED` IS NOT GATED, AND SIGNING OUT IS ONE OF THEM.
     *
     * A staff member who could enter a merchant's tenant but not leave it would be stuck inside
     * somebody else's account, so `StoreController@ExitAdmin` is `SHARED` — and a scoped operator
     * holding NOTHING must still pass it.
     */
    #[Test]
    public function test_a_shared_door_admits_a_scoped_operator_who_holds_nothing(): void
    {
        $operator = $this->makePlatformAdmin();
        $assistant = $this->makePlatformAdmin();

        OperatorDelegations::delegate($operator, $assistant, [OperatorCapabilities::PLATFORM_ANALYTICS], 'traffic only');
        $this->actingAs(User::find($assistant->id));

        $shared = $this->routeForAction('App\Http\Controllers\StoreController@ExitAdmin');

        $this->assertNotNull($shared,
            '`StoreController@ExitAdmin` has no route, so the declared `SHARED` entry classifies '
            . 'nothing and this case asks nothing.');

        $this->assertSame(OperatorCapabilityMap::SHARED, OperatorCapabilityMap::capabilityFor($shared));
        $this->assertTrue($this->gateAdmits($shared),
            'the way out of an impersonated session is gated by a capability somebody can revoke '
            . 'mid-session.');
    }

    /**
     * THE HANDLER-GATED DOOR `IAM-003` §4.1a MEASURED IS CONFINED TOO.
     *
     * `PlanController@destroy` is a dangerous operator action in the ordinary `auth` group with its
     * authorisation in the handler — *"a surface census cannot see it"*. It is the reason this gate
     * is a group middleware rather than a clause inside `PlatformOperatorOnly`, so a case drives it
     * directly rather than leaving the claim in prose.
     */
    #[Test]
    public function test_the_handler_gated_plan_deletion_door_is_confined_by_capability(): void
    {
        $operator = $this->makePlatformAdmin();
        $assistant = $this->makePlatformAdmin();

        OperatorDelegations::delegate($operator, $assistant, [OperatorCapabilities::PLATFORM_ANALYTICS], 'traffic only');
        $this->actingAs(User::find($assistant->id));

        $route = $this->routeForAction('App\Http\Controllers\PlanController@destroy');

        $this->assertNotNull($route, '`PlanController@destroy` has no route, so nothing was asked.');
        $this->assertFalse(OperatorCapabilityMap::carriesTheOperatorGate($route),
            'that route now carries `PlatformOperatorOnly`, so it is no longer the handler-gated '
            . 'shape this case exists to cover — move the entry to `OPERATOR_SURFACE`.');

        $this->assertFalse($this->gateAdmits($route),
            'a scoped operator holding only analytics reached the plan-deletion door, which is the '
            . "exact shape `IAM-003` §4.1a measured and the reason this gate is a group middleware.");
    }

    /* ---------------------------------------------------------------------------------------- */
    /*  THE WRITER                                                                               */
    /* ---------------------------------------------------------------------------------------- */

    /** `PLATFORM_STAFF` CANNOT BE DELEGATED, and the refusal says so rather than dropping it. */
    #[Test]
    public function test_managing_operator_staff_cannot_be_delegated(): void
    {
        $operator = $this->makePlatformAdmin();
        $assistant = $this->makePlatformAdmin();

        $this->assertFalse(OperatorCapabilities::isGrantable(OperatorCapabilities::PLATFORM_STAFF));

        try {
            OperatorDelegations::delegate(
                $operator,
                $assistant,
                [OperatorCapabilities::PLATFORM_ANALYTICS, OperatorCapabilities::PLATFORM_STAFF],
                'tries to delegate staff management'
            );
            $this->fail('a delegation naming `platform.staff` was accepted.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Managing operator staff cannot be delegated', $e->getMessage(),
                'the request was refused for some other reason, so this case does not measure the '
                . 'staff clause.');
        }

        $this->assertSame(0, DB::table(OperatorDelegations::TABLE)->count(),
            'the refused request still wrote a delegation row.');
    }

    /** A SCOPED OPERATOR CANNOT WRITE A DELEGATION, which is the clause the whole family rests on. */
    #[Test]
    public function test_a_scoped_operator_cannot_delegate_anything(): void
    {
        $operator = $this->makePlatformAdmin();
        $assistant = $this->makePlatformAdmin();
        $victim = $this->makePlatformAdmin();

        OperatorDelegations::delegate($operator, $assistant, OperatorCapabilities::GRANTABLE, 'everything grantable');

        /* EVERY GRANTABLE CAPABILITY, deliberately: if the refusal below depended on which
           capabilities the actor holds rather than on holding a delegation at all, this principal
           would pass. */
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('An operator whose own access is delegated cannot manage operator staff.');

        OperatorDelegations::delegate(
            User::find($assistant->id),
            $victim,
            [OperatorCapabilities::PLATFORM_BILLING],
            'self-escalation attempt'
        );
    }

    /** A MERCHANT CANNOT BE DELEGATED TO: the gate's first clause would never read such a row. */
    #[Test]
    public function test_a_merchant_cannot_be_given_platform_capabilities(): void
    {
        $operator = $this->makePlatformAdmin();
        [$merchant] = $this->makeTenant();

        try {
            OperatorDelegations::delegate($operator, $merchant, [OperatorCapabilities::PLATFORM_REVENUE], 'wrong kind of target');
            $this->fail('a merchant was given a platform capability.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('must be a platform operator', $e->getMessage());
        }

        $this->assertSame(0, DB::table(OperatorDelegations::TABLE)->count());
    }

    /** AN OPERATOR CANNOT DELEGATE TO THEMSELVES: with one operator account that is a lockout. */
    #[Test]
    public function test_an_operator_cannot_delegate_to_themselves(): void
    {
        $operator = $this->makePlatformAdmin();

        try {
            OperatorDelegations::delegate($operator, $operator, [OperatorCapabilities::PLATFORM_REVENUE], 'self');
            $this->fail('an operator narrowed their own access.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('cannot delegate to themselves', $e->getMessage());
        }

        $this->assertSame(0, DB::table(OperatorDelegations::TABLE)->count());
    }

    /** A DELEGATION MUST STATE WHY. One nobody wrote a reason for is one nobody can review. */
    #[Test]
    public function test_a_delegation_must_state_a_reason(): void
    {
        $operator = $this->makePlatformAdmin();
        $assistant = $this->makePlatformAdmin();

        try {
            OperatorDelegations::delegate($operator, $assistant, [OperatorCapabilities::PLATFORM_REVENUE], '   ');
            $this->fail('a delegation with a blank reason was accepted.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('must state why', $e->getMessage());
        }

        $this->assertSame(0, DB::table(OperatorDelegations::TABLE)->count());
    }

    /**
     * A STORED CAPABILITY THAT IS NOT GRANTABLE GRANTS NOTHING.
     *
     * The second sanitising pass, on the way OUT, is the load-bearing one: the writer can never
     * have produced this row, so only a hand-edited database, a restored backup or a capability the
     * vocabulary has since dropped produces it — and all three must read as "not held".
     */
    #[Test]
    public function test_a_hand_written_row_naming_the_staff_capability_grants_nothing(): void
    {
        $operator = $this->makePlatformAdmin();
        $assistant = $this->makePlatformAdmin();

        DB::table(OperatorDelegations::TABLE)->insert([
            'user_id' => $assistant->id,
            'capabilities' => json_encode([
                OperatorCapabilities::PLATFORM_STAFF,
                'platform.invented_by_hand',
                OperatorCapabilities::PLATFORM_ANALYTICS,
            ]),
            'granted_by' => $operator->id,
            'note' => 'written straight into the table',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $delegation = OperatorDelegations::forUserId((int) $assistant->id);

        $this->assertNotNull($delegation);
        $this->assertSame([OperatorCapabilities::PLATFORM_ANALYTICS], $delegation->effectiveCapabilities(),
            'a hand-written row carried a non-grantable or unknown capability through to the gate.');

        $this->actingAs(User::find($assistant->id));

        $this->assertFalse(
            $this->gateAdmits($this->routeForAction('App\Http\Controllers\OperatorStaffController@index')),
            'a hand-written `platform.staff` row reached the staff screen.'
        );
    }

    /** EVERY TRANSITION IS AN `audit_logs` ROW, with the actor of that step. `IAM-004`'s central half. */
    #[Test]
    public function test_every_delegation_transition_reaches_the_central_audit_log(): void
    {
        $operator = $this->makePlatformAdmin();
        $second = $this->makePlatformAdmin();
        $assistant = $this->makePlatformAdmin();

        OperatorDelegations::delegate($operator, $assistant, [OperatorCapabilities::PLATFORM_REVENUE], 'first');
        OperatorDelegations::delegate($second, User::find($assistant->id), [OperatorCapabilities::PLATFORM_BILLING], 'second');
        OperatorDelegations::revoke($operator, User::find($assistant->id));
        OperatorDelegations::promoteToFullOperator($second, User::find($assistant->id));

        $rows = DB::table('audit_logs')
            ->where('subject_id', $assistant->id)
            ->where('subject_type', User::class)
            ->orderBy('id')
            ->get();

        $this->assertSame([
            OperatorDelegations::AUDIT_DELEGATED,
            OperatorDelegations::AUDIT_CHANGED,
            OperatorDelegations::AUDIT_REVOKED,
            OperatorDelegations::AUDIT_PROMOTED,
        ], $rows->pluck('action')->all());

        /* THE ACTOR OF EACH STEP, not the first one. An approval or a withdrawal attributed to
           whoever started the sequence could not evidence who did what — `IAM-003` records the
           same requirement for its own transitions. */
        $this->assertSame(
            [$operator->id, $second->id, $operator->id, $second->id],
            $rows->pluck('user_id')->map(fn ($id) => (int) $id)->all()
        );

        /* THE OLD AND NEW SETS, so the trail answers "what changed" and not only "it changed". */
        $changed = $rows->firstWhere('action', OperatorDelegations::AUDIT_CHANGED);
        $this->assertSame(
            [OperatorCapabilities::PLATFORM_REVENUE],
            json_decode((string) $changed->old_values, true)['capabilities'] ?? null
        );
        $this->assertSame(
            [OperatorCapabilities::PLATFORM_BILLING],
            json_decode((string) $changed->new_values, true)['capabilities'] ?? null
        );
    }

    /** NO `Log::` CALL, so the four `file:line` inventories CLAUDE.md §6b names are untouched. */
    #[Test]
    public function test_the_delegation_files_write_no_log_lines(): void
    {
        $files = [
            'app/Support/Iam/OperatorCapabilities.php',
            'app/Support/Iam/OperatorCapabilityMap.php',
            'app/Support/Iam/OperatorDelegation.php',
            'app/Support/Iam/OperatorDelegations.php',
            'app/Http/Middleware/OperatorCapabilityGate.php',
            'app/Http/Controllers/OperatorStaffController.php',
        ];

        foreach ($files as $relative) {
            $source = $this->sourceWithoutComments(base_path($relative));

            /* `Log::` AS A SUBSTRING IS THE WRONG PATTERN AND THIS CASE CAUGHT IT: `AuditLog::`
               ends in those very characters, so a plain `assertStringNotContainsString` reads the
               CENTRAL AUDIT CALL — the thing these files are supposed to make — as a log line. The
               lookbehind rejects a preceding word character, so `AuditLog::record()` passes while
               both real spellings of the facade, `Log::` and `\Log::`, are caught. */
            $this->assertSame(0, preg_match('/(?<![A-Za-z0-9_])Log::/', $source),
                $relative.' now writes a log line, so `docs/security/P01-OBSERVABILITY-INVENTORY.md` '
                . 'and `SecurityLogInventoryTest` need an entry for it.');

            $this->assertStringNotContainsString('Facades\\Log', $source,
                $relative.' imports the `Log` facade, so a log line is one edit away from being '
                . 'written without the inventory moving.');
        }
    }

    /* ---------------------------------------------------------------------------------------- */
    /*  THE HANDLERS, DRIVEN DIRECTLY — GAP-307                                                  */
    /* ---------------------------------------------------------------------------------------- */

    /**
     * EVERY `platform/staff` HANDLER REFUSES A NON-OPERATOR WITH THE ROUTE GATE REMOVED.
     *
     * Mandatory here rather than nice to have: `PlatformOperatorOnly` `abort()`s, so over HTTP all
     * five routes answer 403 whether or not the handlers check anything. Both principals are
     * driven — a merchant and a `web`-guard `Customer` typed `super admin`, which satisfies
     * `UserPolicy::isOperator()` on its own and reached HTTP 200 on `plan.disable`.
     */
    #[Test]
    public function test_every_handler_refuses_a_non_operator_with_the_route_gate_removed(): void
    {
        $operator = $this->makePlatformAdmin();
        $target = $this->makePlatformAdmin();
        OperatorDelegations::delegate($operator, $target, [OperatorCapabilities::PLATFORM_REVENUE], 'a real row to act on');

        [$merchant] = $this->makeTenant();

        /* THE `GAP-307` PRINCIPAL. `'type'` is in `Customer::$fillable`, so this row satisfies
           `UserPolicy::isOperator()` on its own — which is how a `Customer` reached HTTP 200 on
           `plan.disable`. Built by hand because there is no `CustomerFactory`. */
        $customer = Customer::create([
            'name' => 'Imposter',
            'email' => 'iam001-imposter-'.uniqid().'@example.com',
            'password' => bcrypt('fixture-only-'.uniqid()),
            'store_id' => 1,
            'type' => UserPolicy::PLATFORM_ADMIN,
        ]);

        foreach ([['a merchant', $merchant], ['a Customer typed super admin', $customer]] as [$label, $principal]) {
            $this->app['auth']->guard('web')->setUser($principal);

            foreach ($this->handlerProbes($target) as $name => $probe) {
                try {
                    $probe();
                    $this->fail($name.' admitted '.$label.' with the route gate removed.');
                } catch (HttpException $e) {
                    $this->assertSame(403, $e->getStatusCode(),
                        $name.' answered '.$e->getStatusCode().' for '.$label.'; exactly 403 is the '
                        . 'assertion, because without the `instanceof User` clause a Customer '
                        . 'reaches the handler and raises a 500, and a 500 is not a refusal.');
                }
            }

            $this->app['auth']->guard('web')->logout();
        }

        $this->assertSame(
            [OperatorCapabilities::PLATFORM_REVENUE],
            OperatorDelegations::forUserId((int) $target->id)?->effectiveCapabilities(),
            'one of the refused requests still changed the delegation it was aimed at.'
        );
    }

    /**
     * EVERY HANDLER REFUSES A SCOPED OPERATOR, with a POSITIVE CONTROL beside it.
     *
     * This is the clause that is this file's own rather than a copy of a neighbour's, and it is the
     * one that stops the screen being permanent self-escalation. The control is the discriminator:
     * a FULL operator reaching the same handlers on the same fixtures proves the refusal is about
     * the delegation and not about a broken fixture.
     */
    #[Test]
    public function test_every_handler_refuses_a_scoped_operator_and_admits_a_full_one(): void
    {
        $operator = $this->makePlatformAdmin();
        $scoped = $this->makePlatformAdmin();
        $target = $this->makePlatformAdmin();

        OperatorDelegations::delegate($operator, $target, [OperatorCapabilities::PLATFORM_REVENUE], 'a real row to act on');
        OperatorDelegations::delegate($operator, $scoped, OperatorCapabilities::GRANTABLE, 'everything grantable');

        $this->actingAs(User::find($scoped->id));

        foreach ($this->handlerProbes($target) as $name => $probe) {
            try {
                $probe();
                $this->fail($name.' admitted a scoped operator holding every grantable capability.');
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode(), $name.' answered '.$e->getStatusCode().'.');
            }
        }

        /* THE POSITIVE CONTROL. Without it every refusal above is also what a broken fixture, a
           missing row or a crash in the probe produces. */
        $this->actingAs(User::find($operator->id));

        $reader = new OperatorStaffController;
        $response = $reader->index(Request::create('/platform/staff', 'GET'));

        $this->assertSame('superadmin.operator_staff', $response->name(),
            'the FULL operator was not admitted to the screen either, so the refusals above say '
            . 'nothing about the delegation.');
    }

    /**
     * THE SCREEN RENDERS, IN BOTH LANGUAGES AND BOTH DIRECTIONS.
     *
     * IT IS HERE BECAUSE ASSERTING A HANDLER'S RETURNED VIEW NAME DOES NOT RENDER IT, and this
     * slice shipped a screen that answered HTTP 500 while `$response->name()` was perfectly
     * green. The cause was CLAUDE.md's census-reads-comments hazard one level in: a JavaScript
     * comment in the view SPELLED OUT an empty Blade echo while explaining the rule about Blade
     * inside script, Blade compiled the prose, and the page died on *"Too few arguments to
     * function e(), 0 passed"* — a message naming neither Blade nor a comment. It was caught by
     * `OperatorPlatformNavigationTest`, two files away from the change.
     *
     * So the route is driven, the body is read, and the ARABIC arm asserts Arabic TEXT rather than
     * only `dir="rtl"` — the direction comes from the layout, so an Arabic page that printed every
     * label in English still carries it (`OperatorPlatformScreensAreBilingualTest`'s measured
     * reason).
     */
    #[Test]
    public function test_the_staff_screen_renders_for_a_full_operator_in_both_languages(): void
    {
        foreach (['en', 'ar'] as $language) {
            $operator = $this->makePlatformAdmin(['language' => $language]);
            $this->makeStore($operator, ['default_language' => $language]);

            $assistant = $this->makePlatformAdmin(['language' => $language]);
            OperatorDelegations::delegate($operator, $assistant, [OperatorCapabilities::PLATFORM_REVENUE], 'reads revenue');

            $response = $this->actingAs(User::find($operator->id))->get(route('platform.staff.index', [], false));

            $response->assertStatus(200);

            $body = $response->getContent();

            $this->assertStringContainsString('data-ss-operator-staff', $body,
                'the '.$language.' page answered 200 without the staff screen in it, which is what '
                . 'a gate redirect to the dashboard also looks like.');

            $label = __(OperatorCapabilities::labelKey(OperatorCapabilities::PLATFORM_REVENUE), [], $language);

            $this->assertStringContainsString($label, $body,
                'the '.$language.' page does not print the revenue capability\'s own label, so '
                . 'either the catalogue did not resolve or the fieldset did not render.');

            $this->assertStringNotContainsString('iam.capability.', $body,
                'the '.$language.' page prints a raw translation key, which is what a missing line '
                . 'renders as — at HTTP 200, with no error.');

            if ($language === 'ar') {
                $this->assertStringContainsString('lang="ar"', $body);
                $this->assertStringContainsString('dir="rtl"', $body);
            }
        }
    }

    /* ---------------------------------------------------------------------------------------- */
    /*  HELPERS                                                                                  */
    /* ---------------------------------------------------------------------------------------- */

    /**
     * One probe per handler, each a real call with a real target. Shared by the two direct-call
     * cases so that neither can drift to cover fewer handlers than the other.
     *
     * @return array<string, callable>
     */
    private function handlerProbes(User $target): array
    {
        $controller = new OperatorStaffController;

        return [
            'index' => fn () => $controller->index(Request::create('/platform/staff', 'GET')),
            'store' => fn () => $controller->store(Request::create('/platform/staff', 'POST', [
                'name' => 'Probe',
                'email' => 'probe'.$target->id.'@example.test',
                'password' => 'probe-password-1',
                'password_confirmation' => 'probe-password-1',
                'note' => 'a probe',
                'capabilities' => [OperatorCapabilities::PLATFORM_ANALYTICS],
            ])),
            'capabilities' => fn () => $controller->capabilities(
                Request::create('/platform/staff/'.$target->id.'/capabilities', 'POST', [
                    'note' => 'a probe',
                    'capabilities' => [OperatorCapabilities::PLATFORM_BILLING],
                ]),
                (string) $target->id
            ),
            'revoke' => fn () => $controller->revoke(
                Request::create('/platform/staff/'.$target->id.'/revoke', 'POST'),
                (string) $target->id
            ),
            'restore' => fn () => $controller->restore(
                Request::create('/platform/staff/'.$target->id.'/restore', 'POST'),
                (string) $target->id
            ),
        ];
    }

    /** The first route whose resolved capability is exactly this one. */
    private function operatorRouteRequiring(string $capability): \Illuminate\Routing\Route
    {
        foreach (Route::getRoutes() as $route) {
            if (OperatorCapabilityMap::capabilityFor($route) === $capability) {
                return $route;
            }
        }

        $this->fail('no route requires '.$capability.', so the case asked nothing.');
    }

    private function routeForAction(string $action): ?\Illuminate\Routing\Route
    {
        foreach (Route::getRoutes() as $route) {
            if ($route->getActionName() === $action) {
                return $route;
            }
        }

        return null;
    }

    /** Run the middleware against a real route and say whether it called the next handler. */
    private function runGate(\Illuminate\Routing\Route $route, bool $json = false): \Symfony\Component\HttpFoundation\Response
    {
        $uri = '/'.ltrim(preg_replace('/\{[^}]+\}/', '1', $route->uri()), '/');
        $request = Request::create($uri, in_array('GET', $route->methods(), true) ? 'GET' : 'POST');

        if ($json) {
            $request->headers->set('Accept', 'application/json');
        }

        $request->setRouteResolver(fn () => $route);

        return (new OperatorCapabilityGate)->handle(
            $request,
            fn () => new \Illuminate\Http\Response('admitted', 200)
        );
    }

    private function gateAdmits(\Illuminate\Routing\Route $route): bool
    {
        return $this->runGate($route)->getContent() === 'admitted';
    }
}
