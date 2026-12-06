<?php

namespace App\Support\Iam;

use App\Models\User;
use App\Policies\UserPolicy;
use Illuminate\Support\Collection;

/**
 * `IAM-003` — CAN TWO-PERSON APPROVAL ACTUALLY WORK ON THIS INSTALLATION? THE ONE PREREQUISITE THE
 * OPERATOR CAN ACT ON, MEASURED INSTEAD OF ASSERTED.
 * =================================================================================================
 *
 * WHAT WAS ALREADY TRUE, measured 2026-12-06 before writing this, because three of the four things
 * worth building on this screen were already there: `platform/approvals` says plainly whether
 * enforcement is ON or OFF (`approvals.blade.php`'s own header records WHY — a queue that is
 * permanently empty because the control is off looks identical to one that is empty because nobody
 * has asked for anything), it lists the wired actions and the proposed ones separately, and it
 * shows pending and decided requests. What it did NOT do was answer the sentence it prints itself:
 *
 *     *"Switching it on needs a decision the application cannot make for you: at least two platform
 *      operator accounts must exist…"*
 *
 * **AN OPERATOR READING THAT COULD NOT TELL WHETHER THEIR OWN PLATFORM SATISFIED IT.** The screen
 * stated a prerequisite and left the reader to go and count — on a different screen, against a
 * predicate written in a middleware. That is the one of the three remaining prerequisites that is
 * NOT an owner decision: the action list and the quorum are the owner's (`config/operator_approvals`
 * names them), but *how many people could approve a request today* is a fact about the database.
 *
 * AND THE FACT MATTERS IN THE DIRECTION THAT BITES. With fewer eligible approvers than the quorum,
 * switching enforcement on does not tighten anything — **it makes every governed action impossible**,
 * because `TwoPersonApproval::approve()` refuses the requester's own approval by integer comparison
 * and there is nobody else to ask. The mechanism would be working exactly as designed and the
 * platform would be locked out of its own plan screens, which `config/operator_approvals.php`'s
 * header predicts in prose (*"a lockout, not a tightening"*) and nothing measured.
 *
 * **`IAM-001` IS WHY THIS IS NOW WORTH MEASURING RATHER THAN RESTATING.** Until operator staff
 * existed there was exactly one `super admin` row and the answer was always "one"; a count would
 * have been a constant. Now there can be several operator accounts — and they are **not
 * interchangeable**, which is the subtlety this class exists for: a scoped operator holding
 * `platform.stores` and nothing else is an operator account that **cannot approve anything**. So
 * "two operator accounts exist" is no longer the same question as "two people can approve".
 *
 * ------------------------------------------------------------------------------------------------
 *  THE PREDICATE IS THE DOOR'S OWN, REUSED AND NOT RESTATED
 * ------------------------------------------------------------------------------------------------
 *
 * `permits()` asks the same three questions `OperatorCapabilityGate::handle()` asks for this
 * route, in the same order and through the same functions: `instanceof User`, then
 * `UserPolicy::isOperator()`, then — for a delegated member — `OperatorDelegation::permits()` with
 * `OperatorCapabilities::PLATFORM_APPROVALS`, the capability
 * `OperatorCapabilityMap` maps all three `OperatorApprovalController` handlers to. A **full**
 * operator (no delegation row) holds every capability implicitly, which is `IAM-001`'s own clause
 * for not locking the platform out of itself.
 *
 * **A SECOND EXPRESSION OF AN AUTHORIZATION RULE IS A HAZARD, SO THE AGREEMENT IS DRIVEN RATHER
 * THAN ARGUED.** `OperatorApprovalEligibilityIsMeasuredTest` takes each principal this class counts
 * and drives the real `POST platform/approvals/{id}/approve` door with it, and each principal it
 * excludes likewise — so a figure that claimed somebody could approve when the door refuses them,
 * or the reverse, fails. This repository has the measured precedent both ways: a screen built on a
 * stored status rather than the gate's own arithmetic (`KycRoster`'s own docblock), and
 * `config/operator_approvals.php`'s two prose copies of handler counts that drifted with nothing
 * watching.
 *
 * ------------------------------------------------------------------------------------------------
 *  TENANCY, STATED
 * ------------------------------------------------------------------------------------------------
 *
 * **NO `store_id` PREDICATE, DELIBERATELY, AND NO REQUEST INPUT REACHES ANY QUERY HERE.** An
 * operator account belongs to no tenant: `UserPolicy::isOperator()` is a string comparison on
 * `users.type`, and `User` carries no `StoreScope` and is not in `config/tenancy.php`'s
 * `scoped_models` — so there is no scope to lean on and none is leaned on, which with
 * `null_tenant => 'open'` would in any case add no predicate for this principal. The only caller is
 * the operator-only approvals screen, and every method here takes either nothing or a principal
 * object; there is no id parameter for a caller to put a request value into.
 *
 * `getCurrentStore()` is never called, for `OperatorApprovalController`'s stated reason: it returns
 * the hardcoded literal `1` for a `super admin`, which is a fabricated tenant.
 */
final class ApprovalEligibility
{
    private function __construct()
    {
    }

    /**
     * MAY THIS PRINCIPAL APPROVE SOMEBODY ELSE'S REQUEST?
     *
     * The requester is not considered here: self-approval is refused by `TwoPersonApproval` on the
     * row itself (an integer comparison against `requested_by`), which is a question about one
     * request rather than about a person. `satisfiableFor()` is where the two meet.
     */
    public static function permits(mixed $user): bool
    {
        if (! $user instanceof User || ! UserPolicy::isOperator($user)) {
            return false;
        }

        $delegation = OperatorDelegations::for($user);

        if ($delegation === null) {
            return true;
        }

        return $delegation->permits(OperatorCapabilities::PLATFORM_APPROVALS);
    }

    /**
     * EVERY ACCOUNT THAT COULD APPROVE, as rows.
     *
     * THE SQL IS A PRE-FILTER AND THE PHP IS THE DECISION, which is the only safe way round. A
     * `where('type', 'super admin')` would be a SECOND, narrower reading of
     * `UserPolicy::isOperator()` — that method lowercases and right-trims SPACES ONLY, matching
     * MySQL's PAD SPACE collation, so `'Super Admin '` IS an operator and `' super admin'` is NOT.
     * `LOWER(type) LIKE 'super admin%'` is deliberately WIDER than the predicate in every
     * direction that matters (it admits `super administrator`, which `isOperator()` then rejects)
     * and narrower in none, so no account the gate would admit can be missing from the count.
     *
     * @return Collection<int, User>
     */
    public static function approvers(): Collection
    {
        return User::query()
            ->whereRaw('LOWER(type) LIKE ?', ['super admin%'])
            ->orderBy('id')
            ->get()
            ->filter(static fn (User $user): bool => self::permits($user))
            ->values();
    }

    public static function count(): int
    {
        return self::approvers()->count();
    }

    /** The owner-configured quorum. Only 2 is implemented; `config/operator_approvals.php` says why. */
    public static function quorum(): int
    {
        return max(2, (int) config('operator_approvals.quorum', 2));
    }

    /**
     * COULD A GOVERNED ACTION EVER COMPLETE ON THIS INSTALLATION?
     *
     * `quorum` distinct operators are needed and the requester is one of them, so the question is
     * whether that many accounts can approve AT ALL. False means enforcement — on, or switched on
     * today — makes every wired action impossible rather than harder.
     */
    public static function isSatisfiable(): bool
    {
        return self::count() >= self::quorum();
    }

    /**
     * COULD A GOVERNED ACTION REQUESTED BY THIS PERSON COMPLETE?
     *
     * The requester cannot be their own approver, so they are subtracted. This is the figure that
     * answers a real operator's real question — *"if I ask for this, can anybody say yes?"* — and
     * it is NOT the same as `isSatisfiable()` when the requester is one of only two eligible
     * accounts and the other has been revoked since.
     */
    public static function satisfiableFor(mixed $requester): bool
    {
        $others = self::approvers()
            ->reject(static fn (User $user): bool => $requester instanceof User
                && (int) $user->id === (int) $requester->id)
            ->count();

        return $others >= self::quorum() - 1;
    }
}
