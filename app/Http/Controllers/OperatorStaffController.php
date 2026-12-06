<?php

namespace App\Http\Controllers;

use App\Models\Role;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Support\Iam\OperatorCapabilities;
use App\Support\Iam\OperatorDelegations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * `IAM-001` — OPERATOR STAFF AND THEIR DELEGATED CAPABILITIES. The provisioning surface.
 *
 * Recovered decision text (plan section **06-G**, the IAM table, row 1):
 * *«صلاحيات دقيقة لموظفي Super Admin.»* — fine-grained permissions for Super Admin **staff**.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * THIS SCREEN IS THE OTHER HALF OF A DEPENDENCY `IAM-003` HAS BEEN WAITING ON
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `docs/development/phase-6/PHASE-06-IAM-FAMILY.md` §5.2: *"`PermissionTableSeeder::run()` creates
 * exactly one `super admin` row, and no path in the application writes that type. Two-person
 * approval with one operator account is a lockout, not a tightening"* — and the first of the three
 * things enforcement needs is *"at least two operator accounts provisioned (there is no
 * self-service path — that is `IAM-001`)"*. This is that path. It does not flip
 * `operator_approvals.enforced`, which stays `false` and is read nowhere in this change; it removes
 * the reason the owner could not flip it.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * ONLY A FULL OPERATOR GETS HERE, AND BY TWO INDEPENDENT MECHANISMS
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * 1. The routes carry `PlatformOperatorOnly`, and every handler repeats the test — `GAP-307`, in
 *    full: that middleware `abort()`s, so the route answers 403 whether or not the handler checks
 *    anything, which is how `PlanController::planDisable` admitted a `Customer` typed `super admin`
 *    behind green HTTP tests. `OperatorCapabilityDelegationTest` calls each handler directly.
 * 2. `OperatorCapabilityMap` requires `PLATFORM_STAFF` here, and that capability is **not in
 *    `OperatorCapabilities::GRANTABLE`** — so no delegation can carry it, and
 *    `OperatorCapabilityGate` refuses every scoped operator on these five routes. A third,
 *    independent refusal sits in the writer: `OperatorDelegations::delegate()` refuses an actor who
 *    holds a delegation row at all.
 *
 * Three refusals for one rule is not belt-and-braces padding here: this is the one screen whose
 * compromise would make the whole family decorative, because reaching it once is enough to grant
 * yourself everything else permanently.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * WHAT CREATING A STAFF MEMBER DOES, AND THE TWO THINGS IT DELIBERATELY DOES NOT DO
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * It writes a `users` row typed `super admin` with the `super admin` ROLE attached, and a
 * delegation row in the same request. The role matters and is not decoration:
 * `Utility::addNewData()` grants that role 29 permission names and runs from
 * `AuthenticatedSessionController::store()` on every successful login, so a handler asking
 * `isAbleTo('Edit User')` answers true for a seeded operator —
 * `SecurityTestCase::grantOperatorGlobalRole()` records the measurement. A staff member without the role would be refused by those handlers for a
 * reason that has nothing to do with their delegation, which is a confusing failure to debug.
 *
 * **NO STORE IS CREATED.** `PermissionTableSeeder` makes one for the seeded operator; this does
 * not, because a store per staff member is a junk tenant in `stores` that appears in every
 * platform count. `getCurrentStore()` answers the hardcoded literal `1` for any `super admin`
 * regardless, which is the fabrication `AuditAttribution::storeFor()` exists to undo, so a store of
 * their own would not change what the operator surface reads anyway.
 *
 * **NO `type` IS EVER CHANGED ON AN EXISTING ROW.** `store()` creates; it does not promote a
 * merchant. Promoting a merchant to `super admin` would make `creatorId()` return their own id and
 * orphan their tenant's rows — `User::creatorId()` returns `$this->id` for type `admin`/`super
 * admin` — and `docs/security/P0-USER-DELETION-CASCADE.md` §7 is the analysis of what reading
 * `created_by` as a tenant costs. A staff member is a new account.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * THE PASSWORD IS SHOWN ONCE AND NEVER STORED IN PLAINTEXT
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * The operator types it, so nothing is generated and nothing is mailed. It is flashed back only as
 * the confirmation sentence "the account is created", never as the value — `FlashedCredential-
 * Scrubber` is appended to the `web` group precisely because a flashed credential has been a defect
 * in this codebase, and this handler gives it nothing to scrub.
 *
 * NO HTTP 500 FOR A MALFORMED ID OR AN UNKNOWN ROW, which is `SAAS-001`'s measured shape four times
 * over on the plan doors: a segment that is not a run of digits is `0`, and `0` is never a key.
 */
class OperatorStaffController extends Controller
{
    /**
     * THE STAFF LIST. Full operators first, then scoped members, then withdrawn ones.
     *
     * Ordered that way because the question an operator opens this screen with is "who can do
     * what", and a withdrawn delegation is history rather than work.
     */
    public function index(Request $request)
    {
        $this->refuseAnyoneButAFullOperator();

        $delegations = [];

        foreach (OperatorDelegations::all() as $delegation) {
            $delegations[$delegation->userId] = $delegation;
        }

        /*
         * `withoutGlobalScopes()` IS NOT NEEDED AND THE REASON IS WORTH STATING RATHER THAN
         * ASSUMING: `User` carries no `StoreScope` and is absent from `config/tenancy.php`'s
         * `scoped_models` — CLAUDE.md's table says so in both columns — so this read is already
         * global. Writing the call anyway would imply this model filters, which is the opposite of
         * the fact a reader needs here.
         */
        $operators = User::where('type', UserPolicy::PLATFORM_ADMIN)->orderBy('id')->get();

        $rows = [];

        foreach ($operators as $operator) {
            $delegation = $delegations[(int) $operator->id] ?? null;

            $rows[] = [
                'user' => $operator,
                'delegation' => $delegation,
                'is_full' => $delegation === null,
                'capabilities' => $delegation === null
                    ? OperatorCapabilities::GRANTABLE
                    : $delegation->effectiveCapabilities(),
            ];
        }

        usort($rows, static function (array $a, array $b): int {
            $rank = static function (array $row): int {
                if ($row['is_full']) {
                    return 0;
                }

                return $row['delegation']->isRevoked() ? 2 : 1;
            };

            return $rank($a) <=> $rank($b) ?: ((int) $a['user']->id <=> (int) $b['user']->id);
        });

        return view('superadmin.operator_staff', [
            'rows' => $rows,
            'grantable' => OperatorCapabilities::GRANTABLE,
            'templates' => OperatorCapabilities::TEMPLATES,
            'installed' => OperatorDelegations::tableExists(),
            'actor' => Auth::guard('web')->user(),
        ]);
    }

    /** Provision a new operator staff account and its delegation, in one request. */
    public function store(Request $request)
    {
        $this->refuseAnyoneButAFullOperator();

        $request->validate([
            'name' => 'required|string|max:120',
            'email' => ['required', 'email', 'max:191', Rule::unique('users', 'email')],
            'password' => 'required|string|min:8|max:191|confirmed',
            'note' => 'required|string|max:255',
            'capabilities' => 'required|array|min:1',
            'capabilities.*' => ['string', Rule::in(OperatorCapabilities::GRANTABLE)],
        ]);

        $actor = Auth::guard('web')->user();

        if (! OperatorDelegations::tableExists()) {
            return redirect()->route('platform.staff.index')
                ->with('error', __('Operator capability delegation is not installed in this environment.'));
        }

        $staff = new User;
        $staff->name = $request->input('name');
        $staff->email = $request->input('email');
        $staff->password = Hash::make((string) $request->input('password'));
        $staff->type = UserPolicy::PLATFORM_ADMIN;
        $staff->profile_image = 'uploads/profile/avatar.png';
        $staff->default_language = $actor->default_language ?? 'en';
        $staff->language = $actor->language ?? 'en';
        $staff->email_verified_at = now();
        $staff->is_active = 1;
        $staff->is_enable_login = 1;
        /* NULL, never the delegating operator's id: `User::creatorId()` returns `$this->id` for a
           `super admin`, so `created_by` is not a tenant pointer for this row and filling it with
           somebody's id invites a later reader to treat it as one — the misreading
           `P0-USER-DELETION-CASCADE.md` §7 records as an account takeover. */
        $staff->created_by = null;
        $staff->save();

        /* The `super admin` role, so `isAbleTo()` answers for them as it does for the seeded
           operator. If the role row does not exist (a database the seeder never ran against) the
           account is still created and still gated by its delegation — the role governs the
           PERMISSION vocabulary, not the capability one. */
        $role = Role::where('name', UserPolicy::PLATFORM_ADMIN)->first();

        if ($role !== null) {
            $staff->addRole($role);
        }

        (new User)->flushCache();

        try {
            OperatorDelegations::delegate(
                $actor,
                User::find($staff->id),
                (array) $request->input('capabilities', []),
                (string) $request->input('note', '')
            );
        } catch (InvalidArgumentException $e) {
            /*
             * THE ACCOUNT IS DELETED AGAIN RATHER THAN LEFT AS A FULL OPERATOR, and that is the
             * whole reason this `catch` exists. "No delegation row" means FULL OPERATOR, so an
             * account created without one is the most privileged thing on the platform — a
             * half-written state that is an escalation, not a loose end. CLAUDE.md: a failure after
             * a partial write is a half-written state and not a refusal.
             */
            $staff->delete();
            (new User)->flushCache();

            return redirect()->route('platform.staff.index')->with('error', $e->getMessage());
        }

        return redirect()->route('platform.staff.index')
            ->with('success', __('The operator staff account was created with the capabilities you chose.'));
    }

    /** Replace a staff member's capability set. */
    public function capabilities(Request $request, string $user)
    {
        $this->refuseAnyoneButAFullOperator();

        $request->validate([
            'note' => 'required|string|max:255',
            'capabilities' => 'array',
            'capabilities.*' => ['string', Rule::in(OperatorCapabilities::GRANTABLE)],
        ]);

        $target = $this->operatorFor($user);

        if ($target === null) {
            return redirect()->route('platform.staff.index')
                ->with('error', __('That platform operator could not be found.'));
        }

        try {
            OperatorDelegations::delegate(
                Auth::guard('web')->user(),
                $target,
                (array) $request->input('capabilities', []),
                (string) $request->input('note', '')
            );
        } catch (InvalidArgumentException $e) {
            return redirect()->route('platform.staff.index')->with('error', $e->getMessage());
        }

        return redirect()->route('platform.staff.index')
            ->with('success', __('The delegated capabilities were updated.'));
    }

    /**
     * Withdraw a delegation. The member keeps the row and holds nothing — they are NOT promoted.
     * See `OperatorDelegations`' rule 4.
     */
    public function revoke(Request $request, string $user)
    {
        $this->refuseAnyoneButAFullOperator();

        $target = $this->operatorFor($user);

        if ($target === null) {
            return redirect()->route('platform.staff.index')
                ->with('error', __('That platform operator could not be found.'));
        }

        try {
            OperatorDelegations::revoke(Auth::guard('web')->user(), $target);
        } catch (InvalidArgumentException $e) {
            return redirect()->route('platform.staff.index')->with('error', $e->getMessage());
        }

        return redirect()->route('platform.staff.index')
            ->with('success', __('That operator staff member now holds no platform access.'));
    }

    /**
     * DELETE the delegation row, making the member a FULL operator.
     *
     * Named `restore` on the route and `promoteToFullOperator` in the service, because the route is
     * what an operator reads and the service is what a reviewer reads. The screen's control says
     * what it does in words and asks for confirmation: this is the one action here that WIDENS
     * somebody's access rather than narrowing it.
     */
    public function restore(Request $request, string $user)
    {
        $this->refuseAnyoneButAFullOperator();

        $target = $this->operatorFor($user);

        if ($target === null) {
            return redirect()->route('platform.staff.index')
                ->with('error', __('That platform operator could not be found.'));
        }

        try {
            OperatorDelegations::promoteToFullOperator(Auth::guard('web')->user(), $target);
        } catch (InvalidArgumentException $e) {
            return redirect()->route('platform.staff.index')->with('error', $e->getMessage());
        }

        return redirect()->route('platform.staff.index')
            ->with('success', __('That operator now holds full platform access.'));
    }

    /**
     * DEFENCE IN DEPTH AND NOT A SECOND SPELLING OF THE ROUTE GATE —
     * `PlatformContentController::refuseAnyoneButTheOperator()`'s reasoning, with one clause added.
     *
     * (THE CITATION ABOVE IS ON ONE LINE DELIBERATELY. It was written with the class name
     * HYPHEN-WRAPPED across two lines, and `CitedMethodsExistTest` read only the tail — a bare
     * `Controller` — and reported a citation naming a class with no such method. A wrapped symbol
     * is a stale citation in a different costume: a grep for the real name does not find it
     * either. And the first attempt to explain that SPELLED the bogus symbol out here, which the
     * census read as a second bad citation: CLAUDE.md's census-reads-comments hazard, twice in one
     * docblock, so this sentence names the shape instead of quoting it.)
     *
     * `instanceof User` FIRST and the ORDER is the control: `UserPolicy::isOperator()` takes an
     * untyped `$actor` and reads `$actor->type`, and `customers` HAS a `type` column with `'type'`
     * in `Customer::$fillable`, so a `Customer` row typed `super admin` satisfies `isOperator()`
     * alone — measured at HTTP 200 on `plan.disable`. `instanceof` short-circuits, so the helper
     * never reads `->type` off a non-`User`.
     *
     * THE ADDED CLAUSE IS `isFullOperator()`, and it is this file's own rule rather than a copy:
     * a SCOPED operator must not manage staff even if they somehow hold `PLATFORM_STAFF`, because
     * one request here is permanent self-escalation. `OperatorCapabilityMap` and
     * `OperatorCapabilities::GRANTABLE` already make that unreachable; this makes it refused even
     * if either is edited.
     *
     * EXACTLY 403 rather than a redirect, so the direct-call test can tell this refusal from the
     * handlers' own "not found" branch — CLAUDE.md: a 302 from a missing row and a 302 from a gate
     * are the same status and opposite facts.
     */
    private function refuseAnyoneButAFullOperator(): void
    {
        $user = Auth::guard('web')->user();

        if (! $user instanceof User || ! UserPolicy::isOperator($user)) {
            abort(403, __('Permission denied.'));
        }

        if (! OperatorDelegations::isFullOperator($user)) {
            abort(403, __('Permission denied.'));
        }
    }

    /**
     * The platform operator this segment names, or null.
     *
     * A segment that is not a run of digits is `0` and `0` is never a key, so a malformed id is a
     * refusal rather than an HTTP 500 — `SAAS-001`'s measured shape. The `type` predicate is part
     * of the lookup rather than a check after it, so this method cannot hand back a merchant for a
     * caller to then delegate to.
     */
    private function operatorFor(string $segment): ?User
    {
        $id = filter_var($segment, FILTER_VALIDATE_INT);

        if ($id === false || $id <= 0) {
            return null;
        }

        return User::where('id', $id)->where('type', UserPolicy::PLATFORM_ADMIN)->first();
    }
}
