<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `IAM-001` — FINE-GRAINED PERMISSIONS FOR SUPER ADMIN STAFF. One row per operator staff member,
 * carrying the capabilities that member holds.
 *
 * Recovered decision text (`docs/development/master-plan/DECISION-ID-REGISTER.md`, plan section
 * **06-G**, the IAM table, row 1): *«صلاحيات دقيقة لموظفي Super Admin.»* — fine-grained permissions
 * for Super Admin **staff**.
 *
 * **DEVELOPMENT AND TEST ONLY**, exactly as `operator_action_approvals` is and for the reason that
 * file's header gives: the restriction is on who may run a migration against production, which is
 * the owner's decision and not a property of this file. Nothing here has been run against
 * production and nothing may be without that decision.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * WHY NOT A `permissions` ROW, which is the obvious answer and is wrong in both directions at once
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `docs/development/phase-6/PHASE-06-IAM-FAMILY.md` §3 measured it and `routes/web.php` states it
 * beside the `platform/*` block: *"A merchant creates their own roles through the product, so a
 * permission is substantially self-assignable."* `RoleController::store()` is reachable with the
 * `Create Role` permission the seeded global `admin` role carries for every self-registered
 * merchant, and the `permissions` table is SHARED with every tenant's own role editor. So a
 * permission name would be (a) grantable by the very people it is meant to exclude and (b) useless
 * to the operator anyway, because `config/laratrust.php` has `permissions_as_gates => false` and
 * `isAbleTo()` REFUSES the platform operator for any name they were not granted.
 *
 * A capability here is therefore a **first-party name in a namespace no tenant can reach**: it is
 * spelled in `App\Support\Iam\OperatorCapabilities`, stored in this table, and written only by
 * `App\Support\Iam\OperatorDelegations` — which refuses any writer that is not a FULL operator.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * ONE ROW PER MEMBER, AND THE ROW'S EXISTENCE IS THE LOAD-BEARING FACT
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 *   **no row**  → the user is a FULL operator and nothing in this family touches them. That is
 *                 what a stock install is: `PermissionTableSeeder::run()` creates exactly one
 *                 `super admin` and this table is empty, so every existing operator keeps every
 *                 screen and no behaviour changes until somebody delegates.
 *   **a row**   → the user is a SCOPED operator and holds EXACTLY the capabilities in
 *                 `capabilities`. The empty set holds nothing.
 *
 * **WHY ONE ROW CARRYING A SET AND NOT ONE ROW PER (user, capability).** The normalised shape has a
 * failure mode this one does not: revoking a scoped operator's last capability would delete their
 * last row, and "no row" has to mean something. Whatever it meant, one of the two directions would
 * be a privilege escalation by deletion — either the last `DELETE` promotes a support assistant to
 * a full operator, or a full operator with no rows is refused everything, which is the lockout
 * `CLAUDE.md` names by name (`FinancePermission`, six unseeded finance names). With a set in one
 * row, revoking everything leaves the row present and the set empty: the member is refused, and
 * promoting them back to a full operator is a separate, named, audited action that deletes the row
 * on purpose.
 *
 * `revoked_at` is the same argument one step further: a revoked delegation is a row with an EMPTY
 * effective set, never an absent row, so withdrawing somebody's access cannot hand them
 * everything. `OperatorDelegation::effectiveCapabilities()` is the one place that reads it.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * NO FOREIGN KEYS, for `operator_action_approvals`' reason verbatim: a delegation record must
 * outlive the user it names. A cascade would destroy the evidence of who delegated what precisely
 * when that evidence matters, and a restrict would block the deletion. `user_id` and `granted_by`
 * are plain indexed integers, and `user_id` is UNIQUE because a member holds one delegation.
 *
 * NO `store_id`. Every capability here is a PLATFORM capability. `AuditAttribution` records that
 * `getCurrentStore()` answers the hardcoded literal `1` for a `super admin`, so a `store_id` on
 * this table would file every delegation under store 1 — the fabrication that helper exists to
 * undo.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('operator_capability_grants')) {
            return;
        }

        Schema::create('operator_capability_grants', function (Blueprint $table) {
            $table->bigIncrements('id');

            /* The operator staff member. UNIQUE: a member holds one delegation, and the uniqueness
               is what makes "the row exists" a decidable question rather than a count. */
            $table->unsignedBigInteger('user_id')->unique('ocg_user_unique');

            /*
             * The capability names this member holds, as a JSON array of the strings
             * `OperatorCapabilities` spells. `text` rather than `json` because this table is
             * additive on a MySQL whose minimum version nothing in this repository pins, and
             * `operator_action_approvals.payload` already stores a serialised bag as `text` on the
             * same reasoning. The service casts; nothing else reads the column.
             */
            $table->text('capabilities');

            /* The FULL operator who delegated. Never the member themselves — `delegate()` refuses
               a writer who holds a delegation row at all, which is what stops a scoped operator
               widening their own set. */
            $table->unsignedBigInteger('granted_by');

            /* Why this person holds this set, in the delegating operator's own words. A delegation
               with no stated reason is a delegation nobody can review later, so the service
               requires it. */
            $table->string('note', 255);

            /* Set when the delegation is withdrawn. A revoked row is a member with an EMPTY
               effective set, NOT an absent row — see the header. */
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedBigInteger('revoked_by')->nullable();

            $table->timestamps();

            $table->index('granted_by', 'ocg_granted_by_index');
            $table->index('revoked_at', 'ocg_revoked_at_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operator_capability_grants');
    }
};
