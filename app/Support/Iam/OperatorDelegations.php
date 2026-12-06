<?php

namespace App\Support\Iam;

use App\Models\AuditLog;
use App\Models\User;
use App\Policies\UserPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * `IAM-001` — THE ONLY WRITER AND THE ONLY READER OF `operator_capability_grants`.
 *
 * Recovered decision text (plan section **06-G**, the IAM table, row 1):
 * *«صلاحيات دقيقة لموظفي Super Admin.»* — fine-grained permissions for Super Admin **staff**.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * THE FIVE RULES, EACH OF WHICH IS A WAY THIS MECHANISM WOULD OTHERWISE BE DECORATIVE
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * 1. **ONLY A FULL OPERATOR MAY WRITE.** `assertActorMayDelegate()` requires the actor to be a
 *    `User`, to be a platform operator, and to hold NO delegation row of their own. A scoped
 *    operator who could write here would widen their own set in one request, so the whole family
 *    rests on this clause — which is why `OperatorCapabilities::PLATFORM_STAFF` is also absent from
 *    `GRANTABLE`: two independent refusals, in the vocabulary and in the writer.
 *
 * 2. **`PLATFORM_STAFF` IS NEVER STORED.** `sanitise()` drops it and `delegate()` refuses a request
 *    that names it, by name and with a reason — not silently, because a silent drop would let an
 *    operator believe they had delegated staff management.
 *
 * 3. **THE TARGET MUST BE AN OPERATOR, AND MUST NOT BE THE ACTOR.** Delegating to a merchant would
 *    store a row `OperatorCapabilityGate` never reads (the gate's first clause is the operator
 *    test), so it would be a row that looks like a grant and is not one. Delegating to yourself is
 *    self-demotion through a screen that exists to delegate; it is refused, and promoting yourself
 *    back would then require another operator, which is a lockout with one operator account.
 *
 * 4. **REVOKING EMPTIES THE SET; IT DOES NOT DELETE THE ROW.** `revoke()` stamps `revoked_at`, and
 *    `OperatorDelegation::effectiveCapabilities()` answers `[]` for a revoked row. If revoking
 *    deleted the row, "no row" would be reached — and "no row" means FULL OPERATOR. Withdrawing a
 *    support assistant's access would have promoted them. The one path that deletes a row is
 *    `promoteToFullOperator()`, which says so in its name and writes its own audit action.
 *
 * 5. **EVERY TRANSITION IS AN `audit_logs` ROW**, which is `IAM-004`'s central half. The SUBJECT is
 *    the staff `User`, so one member's whole history — delegated, narrowed, revoked, promoted —
 *    reads as rows sharing one subject id, and the ACTOR is the operator who made the change.
 *    `AuditLog::record()` resolves the actor through the `web` guard explicitly and
 *    `AuditAttribution::storeFor()` gives an operator `null` rather than the fabricated store `1`.
 *
 * NOTHING HERE IS A `Log::` LINE, checked rather than assumed: this file writes no `Log::` call at
 * all, so `docs/security/P01-OBSERVABILITY-INVENTORY.md` and `SecurityLogInventoryTest` are
 * untouched. `OperatorCapabilityDelegationTest` asserts the absence so a later author who adds one
 * is told to document it.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * THE TABLE MAY NOT EXIST, AND THAT READS AS "NOBODY IS SCOPED"
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * The migration is development-and-test only until the owner authorises it against production, so
 * `for()` must answer on a database that has never run it. It answers `null` — no delegation, so a
 * FULL operator — which is exactly the shipped behaviour and the only safe direction: answering
 * "scoped with nothing" would refuse the platform's own operator every screen on a database where
 * the feature was never installed, which is the `FinancePermission` lockout. `hasTable()` is asked
 * once per process and memoised, because `Schema::hasColumn`-shaped calls in a request path are
 * what `SupportAccessEnforcement` records as the cost of this pattern.
 */
final class OperatorDelegations
{
    public const TABLE = 'operator_capability_grants';

    /** `audit_logs.action` for a delegation created. */
    public const AUDIT_DELEGATED = 'operator_capability_delegated';

    /** `audit_logs.action` for a delegation's capability set changed. */
    public const AUDIT_CHANGED = 'operator_capability_changed';

    /** `audit_logs.action` for a delegation withdrawn — the member keeps the row and holds nothing. */
    public const AUDIT_REVOKED = 'operator_capability_revoked';

    /** `audit_logs.action` for the row being DELETED, which restores a full operator. */
    public const AUDIT_PROMOTED = 'operator_capability_promoted_to_full_operator';

    private static ?bool $tableExists = null;

    /**
     * The delegation for this principal, or `null` for a FULL operator (and for anybody who is not
     * an operator at all).
     *
     * `null` is the shipped answer: `PermissionTableSeeder::run()` creates exactly one
     * `super admin`, this table is empty, and nothing in the product changes until somebody
     * delegates.
     */
    public static function for(mixed $principal): ?OperatorDelegation
    {
        if (! $principal instanceof User || ! UserPolicy::isOperator($principal)) {
            return null;
        }

        return self::forUserId((int) $principal->id);
    }

    public static function forUserId(int $userId): ?OperatorDelegation
    {
        if ($userId <= 0 || ! self::tableExists()) {
            return null;
        }

        $row = DB::table(self::TABLE)->where('user_id', $userId)->first();

        return $row === null ? null : self::hydrate($row);
    }

    /**
     * Every delegation, newest first, for the staff screen.
     *
     * @return list<OperatorDelegation>
     */
    public static function all(): array
    {
        if (! self::tableExists()) {
            return [];
        }

        $rows = DB::table(self::TABLE)->orderByDesc('id')->get();

        return array_map(static fn ($row) => self::hydrate($row), $rows->all());
    }

    /**
     * Whether this principal is a FULL operator: an operator with no delegation row.
     *
     * The one question the gate, the writer and the screen all ask, in one place — a second copy
     * of the "no row means full" reading is the duplicated-figure hazard, and getting it backwards
     * in one copy is a lockout in one direction and an escalation in the other.
     */
    public static function isFullOperator(mixed $principal): bool
    {
        return $principal instanceof User
            && UserPolicy::isOperator($principal)
            && self::for($principal) === null;
    }

    /**
     * Create or replace a staff member's delegation.
     *
     * @param  iterable<mixed>  $capabilities
     *
     * @throws InvalidArgumentException naming the clause that refused
     */
    public static function delegate(mixed $actor, mixed $target, iterable $capabilities, string $note): OperatorDelegation
    {
        self::assertActorMayDelegate($actor);
        self::assertSchema();

        if (! $target instanceof User || ! UserPolicy::isOperator($target)) {
            throw new InvalidArgumentException('A delegation target must be a platform operator.');
        }

        if ((int) $target->id === (int) $actor->id) {
            throw new InvalidArgumentException('An operator cannot delegate to themselves.');
        }

        $requested = [];

        foreach ($capabilities as $capability) {
            if (is_string($capability)) {
                $requested[] = $capability;
            }
        }

        /*
         * REFUSED BY NAME AND NOT DROPPED SILENTLY. `sanitise()` would remove it, and an operator
         * who ticked "manage operator staff" and got a delegation without it would reasonably
         * believe the delegation carries it.
         */
        if (in_array(OperatorCapabilities::PLATFORM_STAFF, $requested, true)) {
            throw new InvalidArgumentException(
                'Managing operator staff cannot be delegated: only a full platform operator may do it.'
            );
        }

        foreach ($requested as $capability) {
            if (! OperatorCapabilities::isGrantable($capability)) {
                throw new InvalidArgumentException('Unknown operator capability: '.$capability);
            }
        }

        $note = trim($note);

        if ($note === '') {
            throw new InvalidArgumentException('A delegation must state why it was given.');
        }

        $kept = OperatorCapabilities::sanitise($requested);
        $existing = self::forUserId((int) $target->id);
        $now = now();

        if ($existing === null) {
            DB::table(self::TABLE)->insert([
                'user_id' => (int) $target->id,
                'capabilities' => json_encode($kept),
                'granted_by' => (int) $actor->id,
                'note' => mb_substr($note, 0, 255),
                'revoked_at' => null,
                'revoked_by' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } else {
            /*
             * RE-DELEGATING UN-REVOKES. An operator correcting a withdrawal must not have to
             * promote the member to a full operator first — which is the only other way the row
             * leaves the revoked state, and it would hand them everything on the way through.
             */
            DB::table(self::TABLE)->where('user_id', (int) $target->id)->update([
                'capabilities' => json_encode($kept),
                'granted_by' => (int) $actor->id,
                'note' => mb_substr($note, 0, 255),
                'revoked_at' => null,
                'revoked_by' => null,
                'updated_at' => $now,
            ]);
        }

        $written = self::forUserId((int) $target->id);

        AuditLog::record(
            $existing === null ? self::AUDIT_DELEGATED : self::AUDIT_CHANGED,
            $target,
            $existing === null ? [] : ['capabilities' => $existing->capabilities, 'revoked' => $existing->isRevoked()],
            ['capabilities' => $kept, 'note' => mb_substr($note, 0, 255)],
            $actor instanceof User ? $actor : null,
        );

        return $written;
    }

    /**
     * Withdraw a delegation. The ROW STAYS and the effective set becomes empty — see rule 4 in the
     * header. The member is refused the whole operator surface and is NOT promoted.
     *
     * @throws InvalidArgumentException naming the clause that refused
     */
    public static function revoke(mixed $actor, mixed $target): OperatorDelegation
    {
        self::assertActorMayDelegate($actor);
        self::assertSchema();

        if (! $target instanceof User) {
            throw new InvalidArgumentException('A delegation target must be a platform operator.');
        }

        $existing = self::forUserId((int) $target->id);

        if ($existing === null) {
            throw new InvalidArgumentException('That operator holds no delegation to withdraw.');
        }

        if ($existing->isRevoked()) {
            return $existing;
        }

        DB::table(self::TABLE)->where('user_id', (int) $target->id)->update([
            'revoked_at' => now(),
            'revoked_by' => (int) $actor->id,
            'updated_at' => now(),
        ]);

        AuditLog::record(
            self::AUDIT_REVOKED,
            $target,
            ['capabilities' => $existing->capabilities],
            ['capabilities' => []],
            $actor instanceof User ? $actor : null,
        );

        return self::forUserId((int) $target->id);
    }

    /**
     * DELETE the row, which restores a FULL operator.
     *
     * The one path that removes a delegation, named for what it does rather than for the row it
     * touches. `revoke()` is the withdrawal; this is the opposite action and it is the dangerous
     * one, because afterwards the member holds every capability implicitly. Separated so that
     * neither can be reached by accident from the other's control, and audited under its own
     * action name so the trail distinguishes "we took their access away" from "we made them a
     * full operator".
     *
     * @throws InvalidArgumentException naming the clause that refused
     */
    public static function promoteToFullOperator(mixed $actor, mixed $target): void
    {
        self::assertActorMayDelegate($actor);
        self::assertSchema();

        if (! $target instanceof User) {
            throw new InvalidArgumentException('A delegation target must be a platform operator.');
        }

        $existing = self::forUserId((int) $target->id);

        if ($existing === null) {
            throw new InvalidArgumentException('That operator is already a full platform operator.');
        }

        DB::table(self::TABLE)->where('user_id', (int) $target->id)->delete();

        AuditLog::record(
            self::AUDIT_PROMOTED,
            $target,
            ['capabilities' => $existing->capabilities, 'revoked' => $existing->isRevoked()],
            ['capabilities' => OperatorCapabilities::GRANTABLE, 'full_operator' => true],
            $actor instanceof User ? $actor : null,
        );
    }

    /**
     * THE CLAUSE THE WHOLE FAMILY RESTS ON.
     *
     * A `User`, a platform operator, and holding no delegation row. The third conjunct is the one
     * that matters: without it a scoped operator granted nothing could write themselves every
     * capability, and the mechanism would be a list rather than a control.
     *
     * `instanceof User` FIRST, because `UserPolicy::isOperator()` is untyped and `customers` has a
     * `type` column with `'type'` in `Customer::$fillable` — a `Customer` row typed `super admin`
     * satisfies `isOperator()` alone, measured at HTTP 200 on `plan.disable`.
     *
     * @throws InvalidArgumentException
     */
    private static function assertActorMayDelegate(mixed $actor): void
    {
        if (! $actor instanceof User || ! UserPolicy::isOperator($actor)) {
            throw new InvalidArgumentException('Only a platform operator may manage operator staff.');
        }

        if (self::forUserId((int) $actor->id) !== null) {
            throw new InvalidArgumentException(
                'An operator whose own access is delegated cannot manage operator staff.'
            );
        }
    }

    /** @throws InvalidArgumentException when the migration has not run here */
    private static function assertSchema(): void
    {
        if (! self::tableExists()) {
            throw new InvalidArgumentException(
                'Operator capability delegation is not installed in this environment.'
            );
        }
    }

    /**
     * Whether the table is installed. Memoised for the process: a schema question in a request path
     * is a round trip, and this one is asked by `for()` on every request a scoped operator makes.
     *
     * `forgetSchemaMemo()` exists for tests, which build and drop the table inside one process.
     */
    public static function tableExists(): bool
    {
        if (self::$tableExists === null) {
            self::$tableExists = Schema::hasTable(self::TABLE);
        }

        return self::$tableExists;
    }

    public static function forgetSchemaMemo(): void
    {
        self::$tableExists = null;
    }

    /**
     * SANITISE ON THE WAY OUT AS WELL AS ON THE WAY IN, and the second pass is the load-bearing
     * one. The first only cleans what this application wrote; this one also answers for a
     * hand-edited row, a capability the vocabulary has since dropped, and a stored
     * `PLATFORM_STAFF` — none of which the writer can have produced and all of which would
     * otherwise be honoured by the gate.
     */
    private static function hydrate(object $row): OperatorDelegation
    {
        $stored = json_decode((string) ($row->capabilities ?? '[]'), true);

        return new OperatorDelegation(
            id: (int) $row->id,
            userId: (int) $row->user_id,
            capabilities: OperatorCapabilities::sanitise(is_array($stored) ? $stored : []),
            grantedBy: (int) $row->granted_by,
            note: (string) ($row->note ?? ''),
            revokedAt: $row->revoked_at === null ? null : (string) $row->revoked_at,
            revokedBy: $row->revoked_by === null ? null : (int) $row->revoked_by,
            createdAt: $row->created_at === null ? null : (string) $row->created_at,
            updatedAt: $row->updated_at === null ? null : (string) $row->updated_at,
        );
    }
}
