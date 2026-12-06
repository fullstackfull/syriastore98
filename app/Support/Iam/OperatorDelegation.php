<?php

namespace App\Support\Iam;

/**
 * `IAM-001` — ONE OPERATOR STAFF MEMBER'S DELEGATION, read-only.
 *
 * A value object over one `operator_capability_grants` row, built by `OperatorDelegations` and by
 * nothing else. **Deliberately not an Eloquent model**, for three reasons in this order:
 *
 *  1. `OperatorDelegations` is the only writer and the only reader, which is the property that makes
 *     "a delegation is written only by a FULL operator" checkable by reading one file. A model would
 *     put `::create()` and `->update()` within reach of every future caller.
 *  2. `CLAUDE.md`'s model-caching census asserts `app/Models/` against a paragraph in that file, so
 *     no workstream may add a file there without an edit that collides with every other lane. Its
 *     own words: a raw `DB::table()` service is the correct answer, and `OrderShipments` and
 *     `SupportTicketAssignments` already chose it.
 *  3. This row is written and read back in the SAME request — the delegation form posts and the
 *     screen re-renders — which is the hazard `AuditLog`, `Permission` and `OperatorActionApproval`
 *     are `Cachable` exceptions for. A plain builder read cannot be stale.
 *
 * `capabilities` is already sanitised: `OperatorDelegations` runs every value through
 * `OperatorCapabilities::sanitise()` on the way in AND on the way out, so a name that was grantable
 * when it was stored and is not now (a capability the vocabulary dropped, or `PLATFORM_STAFF`
 * arriving by a hand-edited row) grants nothing. The second pass is the load-bearing one: the first
 * only cleans what this application wrote.
 */
final class OperatorDelegation
{
    /**
     * @param  list<string>  $capabilities  already sanitised; the EFFECTIVE set
     */
    public function __construct(
        public readonly int $id,
        public readonly int $userId,
        public readonly array $capabilities,
        public readonly int $grantedBy,
        public readonly string $note,
        public readonly ?string $revokedAt,
        public readonly ?int $revokedBy,
        public readonly ?string $createdAt,
        public readonly ?string $updatedAt,
    ) {
    }

    /**
     * Whether this delegation has been withdrawn.
     *
     * A revoked delegation is a member with an EMPTY effective set, never an absent row — see the
     * migration's header. So `permits()` answers false for everything and the member is refused on
     * the whole operator surface, rather than falling back to the "no row" reading, which is a FULL
     * operator.
     */
    public function isRevoked(): bool
    {
        return $this->revokedAt !== null;
    }

    /** The capabilities that are in force right now: none at all once revoked. */
    public function effectiveCapabilities(): array
    {
        return $this->isRevoked() ? [] : $this->capabilities;
    }

    public function permits(string $capability): bool
    {
        return in_array($capability, $this->effectiveCapabilities(), true);
    }
}
