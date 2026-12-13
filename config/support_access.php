<?php

/**
 * `SUPPORT-004` / `SUPPORT-005` — THE NUMBERS THIS MECHANISM REFUSES TO INVENT.
 * =================================================================================================
 *
 * The owner approved that support access shall be temporary, scoped, consented and audited, and
 * that emergency access shall be a separate path with higher permissions and approvals. The owner
 * did NOT state how long "temporary" is, which scopes exist, or how many people approve an
 * emergency. Those are operating policy, and `docs/development/master-plan/` contains no answer to
 * any of them — checked by reading the recovered plan and the decision register, not inferred.
 *
 * So every number below is a PLACEHOLDER with its question written beside it. The MECHANISM
 * enforces that a bound exists, that it is checked, and that it cannot be bypassed; the VALUE of
 * the bound is the owner's.
 * `docs/development/phase-6/PHASE-06-SUPPORT-ACCESS-OWNER-QUESTIONS.md` lists the five questions in
 * the form the owner can answer, and `SupportAccessOwnerQuestionsTest` fails if a key here has no
 * question there — so a future author cannot quietly add a sixth policy number without surfacing
 * it.
 *
 * NOTHING HERE WIDENS ACCESS. Raising `max_duration_minutes` lets a grant be requested for longer;
 * it does not create a grant, and a grant still needs the merchant's consent or two approvals.
 */
return [

    /*
     |----------------------------------------------------------------------------------------------
     | 1. Is the grant mechanism ENFORCED at the impersonation door?
     |----------------------------------------------------------------------------------------------
     |
     | OWNER QUESTION 1: should the platform operator be refused access to a merchant's panel when
     | no consented, unexpired grant exists?
     |
     | THE IMPERSONATION DOOR ONLY, AND THIS HEADING SAID "AND STORE-SWITCH" UNTIL 2026-12-05.
     | `StoreController::LoginWithAdmin()` consults the gate; `StoreController::changeStore()` does
     | NOT — it consults no grant at all, so an operator switching stores is not governed by this
     | flag however it is set.
     |
     | AND THE FIRST CORRECTION OF THIS PARAGRAPH UNDERSTATED THE DOOR, WHICH A SECOND INDEPENDENT
     | REVIEW CAUGHT THE SAME DAY. It said `changeStore()` *"constrains the caller to stores they
     | own (`R4-03`, `P1-SEC-66`)"*. That is true for a MERCHANT and false for the platform
     | operator — the only principal this heading is about: the `where('created_by', $root)` limb
     | sits inside `if ($user->type !== 'super admin')`, so for an operator it is SKIPPED by design
     | and `Store::where('id', $id)` resolves any store on the platform. `POST change-store/{id}`
     | is an ordinary authenticated panel route and needs no impersonation to reach, so for the
     | operator it is an INDEPENDENT way into a merchant's tenant: it writes `users.current_store`,
     | the discriminator every `where('store_id', getCurrentStore())` read uses. It is recorded —
     | `changeStore()` writes an `operator_store_switched` audit row — and it is pre-existing and
     | deliberate, not something this slice changed.
     |
     | Whether that door should be gated too is a real question and it is the owner's: it is
     | recorded in `docs/development/phase-6/PHASE-06-SUPPORT-ACCESS-OWNER-QUESTIONS.md`, not
     | decided here, because gating it changes what an operator can do during an incident. What is
     | fixed here is the DOCUMENTATION — twice, in opposite directions, which is the lesson: a
     | heading that overstates a control's reach is how somebody comes to believe a door is
     | covered, and one that understates the door's reach is how they come to believe it does not
     | matter.
     |
     | `SUPPORT-004` says support access requires merchant consent, so the approved answer is
     | eventually `true`. It ships `false` for one reason, stated plainly rather than hidden: with
     | no grants in the table, `true` refuses EVERY support login on the first deploy, and support
     | staff would be unable to help a merchant who is on the phone.
     |
     | CORRECTED 2026-12-13. The last sentence used to read: *"Turning it on is an operational
     | change that needs the owner to have provisioned a way for merchants to consent, which is the
     | UI half of this requirement."* That UI was BUILT on 2026-11-30 under `J30` — `GET
     | /support-access` — so the prerequisite the sentence named is met, and reading it today
     | suggests the only thing standing in the way has gone. It has not: the owner ANSWERED question
     | 1 on the same day with *"measure first, then enforce"*, which authorised the measurement and
     | the screen and explicitly NOT enforcement. The key stays off in production because that is
     | the decision, not because something is missing.
     |
     | `false` IS NOT "the mechanism does nothing". In that mode every ungranted access still writes
     | an `AuditLog` row with the action `support_access_ungranted`, so the gap is visible in the
     | same trail that will later show grants — the owner can measure how often support reaches
     | merchant data without consent BEFORE deciding to enforce. That number is the best input to
     | this decision and nobody has it today.
     |
     | Both modes are exercised: `SupportAccessEnforcementTest` drives the door with this key true
     | and false and asserts opposite outcomes.
     |
     |----------------------------------------------------------------------------------------------
     | OWNER DELEGATED DECISION, 2026-12-12 — ENFORCE IN DEV, STAY INERT IN PRODUCTION
     |----------------------------------------------------------------------------------------------
     |
     | The default is no longer the flat `false`; it is environment-aware, and the reasoning and the
     | measured consequences for every environment are in
     | `SupportAccessEnforcement::enforcedByDefaultIn()`. In short: the owner's 2026-11-30 "measure
     | first, then enforce" is a PRODUCTION decision and is unchanged — a production host (and any
     | host that does not set `SUPPORT_ACCESS_ENFORCE`) still resolves `false`. The 2026-12-12
     | delegated instruction adds that a built, measured, audited mechanism must not be dormant in
     | development, so enforcement is ON BY DEFAULT in the `local` environment (a developer or a
     | dev/test deployment, where the two support-access tables' migrations run) and OFF everywhere
     | else, the automated `testing` suite included — which keeps the two tests that pin the
     | measure-first decision green and leaves the whole impersonation suite untouched, while
     | `SupportAccessEnforcementTest` still drives the enforced door directly in both modes.
     |
     | An operator may still force either posture with `SUPPORT_ACCESS_ENFORCE` in the host's own
     | environment file; the env var wins, and only its ABSENCE falls to the environment-aware
     | default. The mirror of this idiom ships already in `config/kyc.php`'s `encryption.required`.
     */
    'enforce' => env('SUPPORT_ACCESS_ENFORCE', \App\Support\SupportAccess\SupportAccessEnforcement::enforcedByDefaultIn()),

    /*
     |----------------------------------------------------------------------------------------------
     | 1b. The first-deploy grace window — WHAT MAKES ANSWERING QUESTION 1 WITH `true` SURVIVABLE
     |----------------------------------------------------------------------------------------------
     |
     | OWNER QUESTION 1b: when enforcement is switched on, how long should merchants have to consent
     | and operators to request, before refusals begin?
     |
     | Question 1 above ships `false` for a reason that is true and that, left alone, can never be
     | spent: `true` with an empty grant table refuses every support login, and the day enforcement
     | is switched on is always a day the table is empty. So the safe default would be the
     | permanently-off one, and a built, measured, audited mechanism would never begin.
     |
     | THIS KEY IS THE ANSWER TO THAT. Set it to an instant in the future and switch `enforce` on:
     | the enforcing path goes live immediately, and until that instant an access with no grant is
     | ADMITTED and recorded as `support_access_enforcement_grace` instead of refused. Support keeps
     | working. The grace rows are the count of accesses that would have been refused, which is
     | exactly the figure that says whether it is safe to let the window close — and the window
     | closes by itself, with no second deploy.
     |
     | NULL — the shipped value — MEANS NO WINDOW, so `enforce => true` alone enforces at once. It
     | does NOT mean "enforcement off". A config key whose absence quietly disables a security
     | control is the failure mode this file is written against, and the one `required_approvals`
     | already refuses by treating a zero requirement as a refusal rather than as self-approval.
     |
     | Any instant `Carbon::parse()` accepts; an ISO-8601 string is the intended form. A value that
     | CANNOT be parsed is neither of the above: it makes the mechanism `NOT_READY`, because
     | enforcement whose start cannot be determined cannot be honoured, so a typo keeps support
     | working and says so in the audit trail rather than locking every agent out.
     |
     | `php artisan support:access-arm` resolves this key, prints the mode it produces and the
     | instant it computes, and refuses to recommend the flip while the mechanism is not ready — so
     | a typo is caught before the flip and not after it.
     */
    'enforcement_starts_at' => env('SUPPORT_ACCESS_ENFORCEMENT_STARTS_AT'),

    /*
     |----------------------------------------------------------------------------------------------
     | 2. How long may a grant last?
     |----------------------------------------------------------------------------------------------
     |
     | OWNER QUESTION 2: what is the longest a support grant may run before the merchant must consent
     | again?
     |
     | DECIDED 2026-12-12 under the ops/admin lane's delegated authority for routine business-rule
     | decisions: 1440 minutes — 24 hours. The reasoning, and why it is defensible rather than
     | arbitrary: a CEILING, not a default grant length (a grant may be requested for any span from 1
     | minute up to it, and `SupportAccessGrants::request()` refuses anything longer). 24 hours is
     | short enough to read as obviously temporary — a merchant reviewing it on their consent screen
     | sees "expires tomorrow", not "expires next week" — and long enough to span one support
     | conversation across the time-zone gap between a merchant and an operator, so an agent who
     | consents in the evening does not find the grant dead the next morning. It is bounded below the
     | window after which a consent stops being meaningfully recent, and a merchant may revoke it at
     | any instant, which is the real control over an over-long grant. The emergency ceiling (4b
     | below) is deliberately a quarter of this, because that path skips the merchant entirely.
     |
     | `SupportAccessGrants::request()` REFUSES a longer duration, and `SupportAccessGate::
     | withinKindCeiling()` re-derives this ceiling on EVERY use — the bound is enforced at the only
     | place a grant can be CREATED and again on every door hit, not advertised in a comment.
     |
     | CHANGED 2026-12-05, AND THIS KEY IS NO LONGER CREATION-ONLY. `SupportAccessGate::
     | withinKindCeiling()` re-derives the ceiling on EVERY USE, for ordinary `support` grants as
     | much as for emergency ones. So answering this question DOWNWARDS now kills grants that are
     | already live and already consented, at their next door hit — it does not merely bind the next
     | one. That consequence was documented under the emergency key only, where it reads as a
     | break-glass concern; it applies here too, on the path every ordinary support session takes.
     */
    'max_duration_minutes' => env('SUPPORT_ACCESS_MAX_DURATION_MINUTES', 1440),

    /*
     |----------------------------------------------------------------------------------------------
     | 3. The scope vocabulary
     |----------------------------------------------------------------------------------------------
     |
     | OWNER QUESTION 3: which slices of a merchant's data should support be able to ask for
     | separately?
     |
     | DECIDED 2026-12-12 under the ops/admin lane's delegated authority: the closed five-value list
     | below, `['orders', 'catalogue', 'customers', 'settings', 'full']`. It is defensible rather than
     | invented because each narrow scope is DERIVED from a permission family the panel already has —
     | `Manage Order`, `Manage Product` (catalogue), `Manage Customer`, and the settings screens — so
     | a merchant consenting to a scope is consenting to a slice of their data that already has a name
     | and a boundary in the product, not to a category made up for this feature. It is a CLOSED
     | allowlist on purpose (`SupportAccessScope::isKnown()` refuses anything else, so a typo becomes
     | a refusal rather than a scope that matches nothing and is never noticed), and it is kept
     | deliberately small: a sixth slice is a new consent boundary and therefore a new decision, which
     | is why this is a list and not an open string. Adding one is a change here plus a question in
     | the owner-questions document, by the same rule as a sixth policy number.
     |
     | `full` is listed last and deliberately: it is the only scope that authorises IMPERSONATION,
     | because signing in as the merchant IS full access and pretending otherwise would make `scope`
     | decorative. A grant for `orders` lets support be shown orders; it does not let them become
     | the merchant.
     |
     | This list is the allowlist. `SupportAccessScope::isKnown()` refuses anything else, so a typo
     | in a request becomes a refusal rather than a scope that matches nothing and is never noticed.
     */
    'scopes' => ['orders', 'catalogue', 'customers', 'settings', 'full'],

    /*
     |----------------------------------------------------------------------------------------------
     | 4. Emergency access — how many approvers?
     |----------------------------------------------------------------------------------------------
     |
     | OWNER QUESTION 4: how many people must approve emergency access, and WHO may be one of them?
     |
     | `SUPPORT-005` says "موافقات أعلى" — higher approvals, plural.
     |
     | DECIDED 2026-12-12 under the ops/admin lane's delegated authority: 2. The plural form of the
     | requirement forbids 1 (a single person is not "approvals"), and 2 is the smallest number that
     | honours it: "more than the one person who is asking". Higher than 2 is not wrong, but it trades
     | availability for little extra assurance on a break-glass path that is already fenced by the
     | three NON-numeric properties below — distinct approvers, grantee excluded, one decline fatal —
     | and a break-glass path that cannot assemble its approvers quickly stops being break-glass. 2 is
     | the defensible floor; an operator may raise it with `SUPPORT_ACCESS_EMERGENCY_APPROVALS` where
     | an organisation wants a higher bar. (Only the COUNT is delegated here; question 5 — the approver
     | ROLE — is a different decision and stays the owner's, because no such role exists to name.)
     |
     | THE PART THAT IS NOT A NUMBER AND IS THEREFORE NOT THE OWNER'S TO DECIDE IS ALREADY ENFORCED:
     | the approvers must be DISTINCT people (a UNIQUE index, see the migration), none of them may be
     | the grantee (an operator cannot approve their own emergency access), and a single `declined`
     | row kills the grant however many approvals it has. Those are structural properties of
     | "approval by others" rather than policy settings, so they are not configurable.
     |
     | WHO may approve is question 5 below and is the one genuinely unanswerable here.
     */
    'emergency' => [
        'required_approvals' => env('SUPPORT_ACCESS_EMERGENCY_APPROVALS', 2),

        /*
         | OWNER QUESTION 5: which role approves emergency access?
         |
         | `null` means "any platform operator other than the grantee", which is the widest honest
         | reading and the only one this repository can implement today: there is no "support lead"
         | or "security officer" role in `roles`, and inventing one would be inventing an org chart.
         | Set this to a Laratrust permission name once the owner has said who holds it, and
         | `SupportAccessGate` will additionally require every approver to hold it.
         |
         | NOTE FOR WHOEVER SETS IT: CLAUDE.md records that `isAbleTo()` REFUSES the platform
         | operator, so the check in `SupportAccessGate::approverIsEligible()` tests operator status
         | FIRST and only then the permission. Setting this key does not lock the operator out.
         */
        'approver_permission' => env('SUPPORT_ACCESS_EMERGENCY_APPROVER_PERMISSION'),

        /*
         | OWNER QUESTION 2b: emergency access is meant to be shorter than ordinary support access,
         | because it skips the merchant entirely.
         |
         | DECIDED 2026-12-12 under the ops/admin lane's delegated authority: 240 minutes — 4 hours,
         | a quarter of the ordinary ceiling. Defensible because the two properties that make
         | emergency access "higher" than ordinary support (`SUPPORT-005`'s «أعلى») are that it is
         | authorised by other operators INSTEAD of the merchant, and that it runs out sooner — a
         | shorter life is the price of skipping the consent the ordinary path requires. 4 hours spans
         | one incident-response window and then forces a fresh request rather than lingering on a
         | merchant's data unwatched. `SupportAccessGate::withinKindCeiling()` re-derives it on every
         | use, so lowering it ends an over-long live emergency grant at its next door hit.
         |
         | WHAT ANSWERING IT NOW DOES, CHANGED 2026-12-05. Until then this ceiling was read ONCE,
         | by `SupportAccessGrants::request()`, when it stamped `expires_at` -- so lowering it bound
         | only grants issued AFTERWARDS and every live grant kept its old window, which is the
         | opposite of what tightening a ceiling means. `SupportAccessGate::withinKindCeiling()` now
         | re-derives it on every use, so an answer here takes effect on access that is already
         | live. Raising it only ever admits more; lowering it ends over-long access at the next
         | door hit. That method is also where «بصلاحيات أعلى» of `SUPPORT-005` is enforced: the
         | shorter ceiling is one of the two properties that make emergency access higher than
         | ordinary support access, and it is the one that used to be recorded and never read.
         */
        'max_duration_minutes' => env('SUPPORT_ACCESS_EMERGENCY_MAX_DURATION_MINUTES', 240),
    ],
];
