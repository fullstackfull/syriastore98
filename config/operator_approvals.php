<?php

/**
 * `IAM-003` — TWO-PERSON APPROVAL FOR DANGEROUS OPERATOR ACTIONS.
 *
 * Recovered decision text (`docs/development/master-plan/DECISION-ID-REGISTER.md:239`):
 * *"موافقات ثنائية للإجراءات الخطرة."*
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *  `enforced` IS FALSE BY DEFAULT, AND THAT IS A REFUSAL TO INVENT A BUSINESS RULE RATHER THAN
 *  AN UNFINISHED SWITCH. THE REASON IS MEASURED.
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `database/seeders/PermissionTableSeeder::run()` creates **exactly one** `super admin` row, and
 * no path in the application writes `users.type = 'super admin'` — `PlatformOperatorOnly`'s own
 * docblock establishes that, and `RolePolicy::RESERVED_NAMES` is what stops a tenant minting one.
 * So on a stock install there is ONE operator account.
 *
 * Two-person approval with one operator account is a **lockout, not a tightening**. CLAUDE.md
 * names that failure by name — `App\Http\Middleware\FinancePermission` records it happening once
 * already — and a control that makes every governed action impossible would be turned off by the
 * first person who met it, which is worse than not shipping it.
 *
 * Enforcing it therefore needs three things that are the OWNER's to decide and not this
 * repository's to guess:
 *
 *   1. **At least two operator accounts provisioned.** There is no self-service path to a second
 *      one; see the `IAM-001` finding (operator status is binary and is not grantable through the
 *      product).
 *   2. **The action list** below, confirmed or changed. `actions` holds what is WIRED;
 *      `proposed_actions` holds what this workstream proposes and has NOT wired, each with the
 *      measured reason it belongs there.
 *   3. **The quorum.** `quorum` is 2 — the requester plus one different approver. A higher
 *      quorum is a schema and UI change, not a config change, so it is named here rather than
 *      pretended to be supported.
 *
 * The mechanism is complete and tested in BOTH modes. With `enforced` false the gate records
 * nothing and changes nothing — the premise test `…_the_shipped_default_governs_nothing` pins
 * that, so this file cannot quietly start refusing operator actions on an upgrade.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *  2026-12-13 — THE DEFAULT WAS REVIEWED AND KEPT, AND THE SWITCH IS DELIBERATELY NOT ON A SCREEN.
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * Taken under the Phase 06 delegated product authority, which covers a default. Two decisions:
 *
 *   **Off by default stays.** Every measurement above still holds — one `super admin` row on a
 *   stock install, no path that writes a second — so shipping this on would ship a lockout. The
 *   delegation covers choosing a default; it does not cover choosing one that makes the product
 *   unusable on first boot.
 *
 *   **There is no UI toggle, and that is the decision rather than an omission.** A button on
 *   `/platform/approvals` would let ONE operator switch off a control whose entire purpose is to
 *   require two — a bypass wearing the shape of a convenience, reachable by exactly the principal
 *   the control exists to constrain. So the switch stays a deployment setting.
 *
 * What was missing was neither of those: the screen never NAMED the setting, so its own advice to
 * *"switch this control off until you have"* — the escape from the enforced-but-unsatisfiable
 * lockout — pointed at nothing a reader could act on, and `.env.example`, the file a fresh install
 * copies, did not mention it either. Both now say it, in Arabic and English, in both enforcement
 * states, pinned by `tests/Feature/Security/OperatorApprovalSwitchIsNamedTest`.
 */

return [
    /*
     * Master switch. FALSE on a stock install — see the header. `OPERATOR_APPROVALS_ENFORCED=true`
     * turns the control on for every action in `actions` below.
     */
    'enforced' => env('OPERATOR_APPROVALS_ENFORCED', false),

    /*
     * Distinct operators required for an effect to exist: the requester, plus this many minus one
     * approvers. Only 2 is implemented — `operator_action_approvals` carries a single
     * `approved_by` column, so a 3 here would be a claim the schema cannot keep. Asserted by
     * `OperatorTwoPersonApprovalTest::test_premise_the_only_implemented_quorum_is_two`.
     */
    'quorum' => 2,

    /*
     * THE WIRED SET. One entry per governed action: the key is the action name the gate is called
     * with, `executor` is the first-party class that performs the effect AT APPROVAL TIME, and
     * `label` is what the approvals queue shows a person.
     *
     * `plan.disable` IS THE FIRST AND ONLY WIRED ACTION, chosen rather than invented:
     *
     *   - it is already treated as dangerous by the repository — `routes/web.php` puts it behind
     *     `PlatformOperatorOnly`, and `PlanController::planDisable` repeats the operator test in
     *     the handler after `GAP-307` found a `Customer` typed `super admin` disabling a plan;
     *   - disabling a plan withdraws a product every merchant on the platform buys, so the blast
     *     radius is the whole tenant base rather than one store;
     *   - its effect is a single column on a single row, so it can be executed at APPROVAL time
     *     from a recorded payload. An action whose effect needs the requester's live session —
     *     impersonation is the example — cannot be, which is why it is in `proposed_actions` with
     *     that stated rather than wired to a mechanism that does not fit it.
     *
     * `plan.delete` IS THE SECOND, AND IT IS COVERAGE OF `plan.disable` RATHER THAN A NEW POLICY.
     * MEASURED with `enforced` on: the operator was held at `POST /plan-disable` — the flag stayed
     * `1`, one pending row — and the SAME operator then reached `DELETE /plan/{plan}`, got "Plan
     * deleted successfully", and the row was gone with the approvals table still holding only the
     * one pending ask. So one operator achieved alone the withdrawal this list exists to require
     * two people for. Deletion is the SAME effect: the merchant plan list is
     * `Plan::where('is_disable', 1)->get()` (`PlanController::index()`), so a deleted plan is
     * absent from it exactly as a disabled one is — and a deleted row cannot be put back by
     * flipping a column. The repository already treats the two as one danger in its own code:
     * `PlanController::destroy()` and `::planDisable()` carry the same subscriber refusal and
     * repeat the same `instanceof User` + `UserPolicy::isOperator()` test.
     *
     * It was missed by the census that produced `proposed_actions` below, which read the operator
     * SURFACE (what `PlatformOperatorOnly` gates) and not the EFFECT — and `plan.destroy` is in
     * the ordinary `auth` group with its authorisation in the handler, so a surface census cannot
     * see it. `OperatorPlanDeletionApprovalTest::test_the_only_plan_deleter_in_the_application_is_the_governed_handler`
     * is the ratchet that now reads the effect.
     */
    'actions' => [
        'plan.disable' => [
            'label' => 'Disable or re-enable a subscription plan',
            'executor' => \App\Support\Iam\Executors\DisablePlanExecutor::class,
        ],
        'plan.delete' => [
            'label' => 'Delete a subscription plan',
            'executor' => \App\Support\Iam\Executors\DeletePlanExecutor::class,
        ],
        'host_claim.release' => [
            'label' => 'Release or transfer a store\'s host claim',
            'executor' => \App\Support\Iam\Executors\ReleaseHostClaimExecutor::class,
        ],
    ],

    /*
     * ══════════════════════════════════════════════════════════════════════════════════════════
     *  PROPOSED AND NOT WIRED — THE OWNER'S LIST TO CONFIRM.
     * ══════════════════════════════════════════════════════════════════════════════════════════
     *
     * Each is an operator action this repository ALREADY guards as dangerous, with the measured
     * citation and the reason it is not wired here. This is data for the owner decision, not
     * configuration: nothing reads this key except the test that pins it is non-empty and the
     * documentation that renders it.
     */
    'proposed_actions' => [
        'plan.order.refund' => [
            'label' => 'Refund a plan order and downgrade the merchant to the free plan',
            'evidence' => 'PlanController::refund(), behind PlatformOperatorOnly. '
                . 'PlatformOperatorOnly\'s docblock records that it marks any plan order refunded '
                . 'and then calls assignPlan(1) on a caller-supplied user_id, so it downgrades an '
                . 'ARBITRARY merchant — sabotage of a third party rather than a self-serve action.',
            'not_wired_because' => 'It moves money and changes a merchant\'s entitlement. '
                . 'CLAUDE.md requires an owner escalation for material changes to payments, so the '
                . 'action set is proposed rather than enforced.',
        ],
        'plan.bank_transfer.approve' => [
            'label' => 'Approve a bank-transfer plan payment',
            'evidence' => 'BankTransferController::orderapprove(), behind PlatformOperatorOnly. '
                . 'It sets payment_status = Approved and calls assignPlan(), so it grants a paid '
                . 'plan on the strength of an uploaded receipt one person looked at.',
            'not_wired_because' => 'Same reason as the refund above: it is a payment decision.',
        ],
        'user.delete' => [
            'label' => 'Delete a user, including a merchant tenant root',
            'evidence' => 'UserController::destroy() via UserPolicy::delete. '
                . 'docs/security/P0-USER-DELETION-CASCADE.md is the whole analysis; the handler '
                . 'already refuses fail-closed on 15 cascade and several orphan dependencies.',
            'not_wired_because' => 'The door is shared with MERCHANTS deleting their own staff, '
                . 'which must not need a platform operator. Governing it needs the narrower action '
                . '"the operator deletes a type-admin row", and which deletions count is the '
                . 'owner\'s to say.',
        ],
        'store.delete' => [
            'label' => 'Delete a store',
            'evidence' => 'StoreController::destroy(). Destroys a tenant\'s storefront.',
            'not_wired_because' => 'Same shared-door problem as user.delete: a merchant deletes '
                . 'their own store through it.',
        ],
        'operator.impersonate' => [
            'label' => 'Sign in as a merchant (impersonation)',
            'evidence' => 'StoreController::LoginWithAdmin() via UserPolicy::impersonate, '
                . 'audit-logged by App\\Support\\Audit\\RecordImpersonation. '
                . 'App\\Services\\OperatorCatalogueWrite\'s docblock records that impersonation is '
                . 'the one delegation mechanism that exists and that it is not a sound one.',
            'not_wired_because' => 'THE MECHANISM HERE DOES NOT FIT IT, and that is a design '
                . 'question rather than a policy one. Approval-time execution replays a recorded '
                . 'payload; impersonation\'s effect is a change to the REQUESTER\'S OWN live '
                . 'session, which cannot be replayed by the approver. It needs a second mode — an '
                . 'approval that GRANTS the requester the right to act, consumed on their next '
                . 'attempt — which is deliberately not built on speculation.',
        ],
        'module.disable' => [
            'label' => 'Disable a platform module for every tenant',
            'evidence' => 'ModuleController, gated by the Manage Module / Module remove names in '
                . 'config/superadminaccess.php — the 13 names a merchant may not grant themselves.',
            'not_wired_because' => 'CTRL-002 ("gradual rollout and safe disable") owns the '
                . 'semantics of disabling a feature, and CTRL-004 forbids destroying a feature\'s '
                . 'data when it is switched off. Wiring a gate here before that family is settled '
                . 'would fix the wrong half.',
        ],
    ],
    /*
     * ══════════════════════════════════════════════════════════════════════════════════════════
     *  THE CENSUS, INVERTED: THE SAFE SET IS WHAT IS ENUMERATED.
     * ══════════════════════════════════════════════════════════════════════════════════════════
     *
     * `actions` and `proposed_actions` above are both lists of DANGEROUS things, and CLAUDE.md
     * records what that shape is always worth here: a list of dangerous spellings is short by the
     * one nobody thought of. It was three times, and not one of the three is an argument -- all
     * were measured:
     *
     *   - `plan.delete` (section 4.1a of `docs/development/phase-6/PHASE-06-IAM-FAMILY.md`) was
     *     missed because `proposed_actions` was built by reading the operator SURFACE -- the
     *     routes `PlatformOperatorOnly` gates -- and `PlanController::destroy()` sits in the
     *     ordinary `auth` group with its authorisation in the handler;
     *   - `StoreController::changeStore()` is missed by `proposed_actions` to this day, although
     *     its own docblock calls it *"THE SECOND WAY INTO A MERCHANT'S TENANT"* while
     *     `operator.impersonate` cites only `StoreController::LoginWithAdmin()`;
     *   - and `StoreFinanceController::addBalanceApi()`/`::deductBalanceApi()` -- two `api/admin`
     *     routes that CREDIT and DEBIT a merchant's wallet -- are in no dangerous list at all.
     *
     * THE THIRD MISS WAS THIS CENSUS MISSING IT, which is the part worth keeping. Its first draft
     * read only the helper name `isOperator`, measured 15 handlers, and the shape it could not
     * see was the OTHER SPELLING of the same test: CLAUDE.md's own
     * `strtolower(trim((string) $user->type)) === 'super admin'`. Reading both spellings measures
     * **36**, and the 21 it had been blind to include the two wallet doors above and
     * `ModuleController::enable()` -- which is the real handler behind `proposed_actions`'
     * `module.disable`, an entry that until now cited a controller and no method.
     *
     * So the question each entry below answers is not *"is this dangerous"* but *"may ONE
     * operator do this alone, and why"*. A handler with no disposition is a FAILURE rather than
     * an omission, and that is what stops a new operator-destructive route landing here silently.
     *
     * THE MEASURED INPUT IS THE UNION OF TWO CENSUSES, because either alone has the blind spot
     * that produced a finding. Both are computed from the booted route table by
     * `OperatorPlanDeletionApprovalTest::test_every_operator_reachable_handler_carries_a_disposition`:
     *
     *   1. every route carrying `PlatformOperatorOnly`, ALL of them and not only the write verbs.
     *      Filtering on the verb is the same mistake one layer down: `PlanController::refund()` is
     *      a **GET** that marks a plan order refunded and downgrades an arbitrary merchant.
     *   2. every non-gated WRITE route whose handler asks the operator question itself, in EITHER
     *      spelling. Comments are stripped with the tokenizer, so a docblock that merely discusses
     *      the helper is not a match.
     *
     * **NEITHER SIZE IS QUOTED HERE AND THAT IS DELIBERATE** (2026-12-02). This docblock carried
     * *"56 handlers"* and *"36 handlers"* against a measured 62 and 37: the second had moved four
     * days earlier and the moving change updated the test's own assertion and not this prose, so
     * the config described a smaller surface than the census it names. A duplicated figure is only
     * safe if something checks it, and nothing checks a comment -- the test's two `assertSame`
     * calls are the one statement of these numbers, re-measured by running them.
     *
     * **ITS BLIND SPOT, STATED.** A handler-gated operator route with a READ verb that is
     * nevertheless destructive is in neither census. No spelling census can close that; what
     * closes it for the one effect this family governs is the EFFECT-side ratchet
     * `…::test_the_only_plan_deleter_in_the_application_is_the_governed_handler`, and the honest
     * statement is that no such ratchet exists for every other model.
     *
     * NOTHING READS THIS KEY EXCEPT THOSE TESTS. It changes no behaviour: it is the
     * classification a reader and the owner need, held where it cannot drift away from the routes
     * it describes. `governed` is deliberately NOT repeated here -- it is computed from
     * `RequiresTwoPersonApproval::GOVERNED`, so there is one statement of it and not two.
     */
    'route_dispositions' => [
        /*
         * DANGEROUS, NAMED IN `proposed_actions` ABOVE, AND AWAITING THE OWNER. The value is that
         * list's key, and the test asserts it resolves -- so a proposal cannot be renamed out
         * from under the route it was written about.
         */
        'proposed' => [
            'App\\Http\\Controllers\\BankTransferController@orderapprove' => 'plan.bank_transfer.approve',
            'App\\Http\\Controllers\\ModuleController@enable' => 'module.disable',
            'App\\Http\\Controllers\\PlanController@refund' => 'plan.order.refund',
            'App\\Http\\Controllers\\StoreController@destroy' => 'store.delete',
        ],

        /*
         * DANGEROUS, UNGOVERNED, AND NOT THIS FAMILY'S QUESTION TO ANSWER. Each reason names
         * whose it is. These are deliberately NOT added to `proposed_actions`: that list is this
         * workstream's own proposal, and extending it would be this slice deciding what the owner
         * is asked, which section 5 of the family document exists to avoid. They are classified
         * rather than silent, which is the whole point of enumerating the safe set.
         */
        'owner_decision' => [
            /*
             * `GAP-460` / `J120`. THIS WAS CLASSIFIED `safe` AND THE CLASSIFICATION WAS WITHDRAWN,
             * which is worth recording because the narrow argument for `safe` is a good one.
             *
             * It arrived with `9384492ca` (`P4-F031`) and moved this census 36 -> 37. The handler's
             * `isOperator` test is a RESTRAINT on the operator rather than a capability of one: it
             * asks `UserPolicy::isOperator($ssCaller) && empty($ssCaller->current_store)` in order
             * to REFUSE, because `getCurrentStore()` answers the literal `1` for a `super admin`
             * who has chosen no merchant, and this method writes the order, the `order_notes` row,
             * the stock decrement and (when `payment_status` is `Paid`) the financial rows against
             * that id. The admitting limb is elsewhere and already operator-first
             * (`mayUseOrderScreen()`). Against the two criteria `plan.disable` and `plan.delete`
             * were chosen on it withdraws nothing a merchant buys and is reversible by the
             * merchant's own cancel and refund paths -- so `safe` fits those two criteria.
             *
             * BUT THE QUESTION IS WIDER THAN THOSE TWO CRITERIA, and it is a MONEY question: may
             * the platform operator create an order, with a stock decrement and financial rows,
             * inside a merchant's store on their own authority? CLAUDE.md reserves material changes
             * to prices, payments, stock and business rules to the owner, so answering it here to
             * make a census green would be this lane deciding what the owner is asked. `J120`
             * states the measurement and the three options.
             *
             * THIS BUCKET IS THE HONEST PLACE FOR IT, not a dodge: it exists for *"a real danger
             * whose governance is another family's or the owner's question, with the reason naming
             * whose"*, and it is the only classification of the three that keeps the census honest
             * in both directions without asserting that one operator may do this alone. It adds no
             * approval requirement, so nothing about the manual order screen changes today.
             */
            'App\\Http\\Controllers\\OrderController@store' =>
                'CREATES AN ORDER INSIDE A MERCHANT\'S STORE -- with a stock decrement and, when the '
                . 'merchant asserts payment, financial rows. Its own `isOperator` test is a RESTRAINT '
                . '(it refuses an operator who has selected no store, so nothing lands in fallback '
                . 'store 1), and by `plan.disable`\'s two criteria it is neither a withdrawal nor '
                . 'irreversible. Whether an operator may nevertheless do it alone is a MONEY '
                . 'decision and therefore the owner\'s: see `OWNER-DECISION-PACKAGE.md` `J120`, '
                . 'which carries the measurement and the three options. Deliberately NOT `safe`: '
                . 'this lane wrote that classification and withdrew it rather than settle a '
                . 'business rule to make a census green.',
            'App\\Http\\Controllers\\PaymentController@handlePaymeraTrigger' =>
                'The operator branch completes a pending payment WITHOUT the ownership predicate a '
                . 'merchant is held to. That handler\'s own docblock records the payment-completion '
                . 'endpoint as already ESCALATED (the F185 ledger row), so the disposition is the owner\'s '
                . 'and not this family\'s.',
            'App\\Http\\Controllers\\PlatformFeatureControlController@state' =>
                'Disabling a feature for every tenant IS the withdrawal `plan.disable` is governed for. '
                . 'PHASE-06-IAM-FAMILY.md section 7 records that `module.disable`\'s deferral to '
                . 'CTRL-002/CTRL-004 has been overtaken by that family landing -- but whether an '
                . 'emergency kill switch should need two people is the owner\'s question, because '
                . 'requiring a colleague to switch a broken feature off can make an incident worse.',
            'App\\Http\\Controllers\\PlatformFeatureControlController@target' =>
                'Narrowing a feature\'s audience withdraws it from every tenant outside the new target, '
                . 'so it reaches @state\'s effect by another argument. The same owner question, and it '
                . 'must be answered with @state or the governed half is reachable through the ungoverned '
                . 'one.',
            'App\\Http\\Controllers\\StoreController@changeStore' =>
                'THE SECOND WAY INTO A MERCHANT\'S TENANT, named by this handler\'s own docblock under '
                . 'SUPPORT-004. `proposed_actions`\' `operator.impersonate` cites only '
                . '`StoreController::LoginWithAdmin()`; this is a second door to the same delegation, and '
                . 'the reason stated there -- that approval-time replay cannot produce an effect on the '
                . 'REQUESTER\'S own live session -- applies to it unchanged. Found by this census, not by '
                . 'the surface one.',
            'App\\Http\\Controllers\\StoreFinanceController@addBalanceApi' =>
                'CREDITS a merchant\'s wallet, and it is an `api/admin` route the shipped Flutter app '
                . 'reaches. It moves money, which is the reason `plan.order.refund` is proposed and not '
                . 'wired: CLAUDE.md requires an owner escalation for a material change to payments.',
            'App\\Http\\Controllers\\StoreFinanceController@deductBalanceApi' =>
                'DEBITS a merchant\'s wallet -- it takes value away, so it is the dangerous direction of '
                . 'the entry above. Same owner question, and it must be answered with it.',
        ],

        /*
         * ONE OPERATOR MAY DO THIS ALONE, AND THE REASON SAYS WHY IT IS NOT THE EFFECT THIS
         * MECHANISM GOVERNS. The two criteria `plan.disable` and `plan.delete` were chosen on,
         * from `actions` above: it WITHDRAWS A PRODUCT EVERY MERCHANT BUYS, and it is
         * IRREVERSIBLE. So a reason of "reversible by <method>" is a real argument and not a
         * shrug -- and if that reversing method is ever removed, this entry has become wrong.
         */
        'safe' => [
            /*
             * `P01-LEDGER-SEC-32` / `P01-F7`, ARRIVED 2026-12-06 AND MOVED THIS CENSUS 62 -> 65.
             * Three handlers on two new operator screens. The two reads are here; the third,
             * `SuperAdminHostClaimsController@release`, is WIRED as `host_claim.release` above and
             * therefore carries no disposition, because `governed` is computed from the door map
             * and this file's own well-formedness test forbids stating it twice.
             */
            'App\\Http\\Controllers\\SuperAdminHostClaimsController@index' =>
                'Lists the host claims and the last fifty release/transfer audit rows. A read: it '
                . 'withdraws nothing and changes no record, so one operator may do it alone.',
            'App\\Http\\Controllers\\SuperAdminSecurityLogController@index' =>
                'Reads the operator security log. A read, and the log is the instrument that makes '
                . 'the other actions reviewable -- gating it behind a second operator would make '
                . 'the audit trail harder to read than the actions it records.',
            'App\\Http\\Controllers\\Api\\DashboardController@createStoreApi' =>
                'Creates a store; withdraws nothing.',
            'App\\Http\\Controllers\\Api\\DashboardController@login' =>
                'Authentication, not an effect on any record.',
            'App\\Http\\Controllers\\AppSettingController@image_delete' =>
                'Deletes an uploaded settings image; re-uploadable, and the door is a merchant\'s own.',
            'App\\Http\\Controllers\\Auth\\AuthenticatedSessionController@store' =>
                'Authentication. The operator branch chooses where to land after sign-in and writes no '
                . 'record a merchant depends on.',
            'App\\Http\\Controllers\\Auth\\RegisteredUserController@store' =>
                'Public self-registration: it creates the registrant\'s own tenant and withdraws '
                . 'nothing.',
            'App\\Http\\Controllers\\BankTransferController@orderreject' =>
                'Refuses a payment rather than granting one; the merchant can resubmit the transfer.',
            'App\\Http\\Controllers\\CityController@destroy' => 'As CountryController@destroy.',
            'App\\Http\\Controllers\\CountryController@destroy' =>
                'Deletes a platform geography row. Re-creatable from the seed data under `country/`, '
                . 'and it withdraws no plan, feature or service a merchant bought.',
            'App\\Http\\Controllers\\CountryController@store' => 'Adds a platform geography row.',
            'App\\Http\\Controllers\\CountryController@update' => 'Edits a platform geography row.',
            'App\\Http\\Controllers\\CustomerController@customerStatus' =>
                'Toggles one customer\'s active flag. Reversible, and the door is a merchant\'s own.',
            'App\\Http\\Controllers\\CustomerController@store' =>
                'A merchant\'s own customer door; the operator branch selects the tenant, it withdraws '
                . 'nothing.',
            /*
             * `I10`/`I19`, 2026-12-02. `@index` AND `@preview` LEFT THIS MAP, AND IT IS A REMOVAL
             * RATHER THAN A RECLASSIFICATION.
             *
             * Their two routes swapped `PlatformOperatorOnly` for
             * `DocumentationEditorialAccessOnly` so that a delegated reviewer -- the half of the
             * owner's ruling that an `abort()`ing operator gate would have made dead code -- can
             * reach the handler at all. They are therefore no longer on the surface this map
             * classifies, and the census's `$stale` limb is what said so: *"a classification about
             * a route that has moved is worse than none, because it reads as cover for a surface
             * nobody has looked at."* The gate they carry now is asserted, in both directions and
             * with the rule named, by `AnalyticsRouteAuthorizationCensusTest`'s `platform/`
             * partition, and the refusals are driven by `EditorialWorkflowGateTest` and
             * `DocumentationDelegationTest`.
             *
             * `@review` is on that same middleware and was never here: it is a POST whose own code
             * names no operator test, so neither census input reaches it. Stated rather than left
             * to be found -- see this key's docblock on the blind spot.
             */
            'App\\Http\\Controllers\\DocumentationEditorialController@delegate' =>
                'Grants or revokes the right to READ unreleased platform documentation, which the '
                . 'owner\'s `I10`/`I19` ruling put in the operator\'s hands alone ("only the '
                . 'platform operator may decide who reads unreleased content, and a delegate must '
                . 'not be able to delegate onward"). Against the two criteria `plan.disable` and '
                . '`plan.delete` were chosen on it is neither: it withdraws no product any '
                . 'merchant buys, and it is reversible in one action by the same screen -- '
                . '`DocumentationEditorialAccess::revoke()` KEEPS the row and stamps `revoked_at` '
                . 'and `revoked_by`, so who could read what, and between which dates, survives the '
                . 'revocation (`CTRL-004`\'s shape). It writes nothing a merchant can see and '
                . 'touches no money, no stock and no tenant data.',
            'App\\Http\\Controllers\\EmailTemplateController@updateEmailNotificationStatus' =>
                'Toggles one template\'s notification flag; reversible by the same door.',
            'App\\Http\\Controllers\\FlashSaleController@updateStatus' =>
                'This handler REFUSES the operator outright, so there is no operator action here to '
                . 'govern.',
            /*
             * `J31`, 2026-12-06. `@queue`, `@decideDocument` AND `@decideRecord` LEFT THIS MAP, AND
             * IT IS A REMOVAL RATHER THAN A RECLASSIFICATION -- `I10`/`I19`'s precedent above,
             * followed deliberately rather than reinvented.
             *
             * Their three routes swapped `PlatformOperatorOnly` for `KycReviewerOnly` so that a
             * delegated reviewer -- the approver half of `J31`, which an `abort()`ing operator gate
             * would have made dead code every HTTP test agreed with -- can reach the handler at
             * all. They are therefore no longer on the surface this map classifies, and the
             * census's `$stale` limb is what says so.
             *
             * THEY ARE STILL OPERATOR-REACHABLE, which is the one thing a reader must not conclude
             * from the removal: the operator passes `KycReviewerOnly` through its operator limb,
             * which is `PlatformOperatorOnly`'s own `UserPolicy::isOperator()` call behind the same
             * `instanceof User` check in the same order. What changed is the SURFACE THIS CENSUS
             * MEASURES, not who may act. The two decision writers' own refusals are driven by
             * `KycDoorsTest` and by `KycReviewerDelegationTest`, which asserts the middleware swap
             * in both directions and drives each half of the delegation conjunction alone.
             */
            'App\\Http\\Controllers\\KycVerificationController@delegateReviewer' =>
                'Appoints a reviewer of other tenants\' identity papers, which `J31` put in the '
                . 'operator\'s hands alone (a delegate must not delegate onward, or revoking one '
                . 'row leaves a row it created standing). Against the two criteria `plan.disable` '
                . 'and `plan.delete` were chosen on it is neither: it withdraws no product any '
                . 'merchant buys, and it is reversible in one action by the same screen. It also '
                . 'grants nothing on its own -- the appointee must hold `Review Store Verification` '
                . 'as well, and `KycReviewers::authoritiesFor()` refuses on the permission before '
                . 'it reads the table -- so a mistaken appointment is inert unless the person '
                . 'already holds a permission only this platform\'s own roles carry. It writes '
                . 'nothing a merchant can see and touches no money, no stock and no tenant data.',
            'App\\Http\\Controllers\\KycVerificationController@revokeReviewer' =>
                'Ends a delegation. It is the REVERSAL of @delegateReviewer, so governing it would '
                . 'put a second operator between the platform and the withdrawal of an access it '
                . 'has decided is wrong -- the opposite of what this mechanism is for. Nothing is '
                . 'destroyed: `KycReviewers::revoke()` keeps the row and stamps `revoked_at` and '
                . '`revoked_by`, so who could read whose papers, and between which dates, survives '
                . 'the revocation (`CTRL-004`\'s shape).',
            'App\\Http\\Controllers\\LanguageController@disableLang' =>
                'Toggles a language\'s availability. Reversible by the same door and it destroys no '
                . 'translation, so it is not the irreversible withdrawal this mechanism governs.',
            'App\\Http\\Controllers\\MenuController@deleteItem' =>
                'Deletes a platform menu item; re-creatable and withdraws no service.',
            'App\\Http\\Controllers\\MenuItemsController@deleteCustomLink' =>
                'Deletes a custom link; re-creatable.',
            'App\\Http\\Controllers\\MerchantNotificationController@markAllRead' =>
                'Marks notifications read.',
            'App\\Http\\Controllers\\MerchantNotificationController@markRead' =>
                'Marks one notification read.',
            'App\\Http\\Controllers\\OperatorApprovalController@approve' =>
                'This IS the second operator\'s decision. Governing it would need a third, and the '
                . 'quorum is 2.',
            'App\\Http\\Controllers\\OperatorApprovalController@index' =>
                'Reads only: this mechanism\'s own queue.',
            'App\\Http\\Controllers\\OperatorApprovalController@reject' =>
                'Refuses an effect rather than producing one.',
            /*
             * `IAM-001`, 2026-12-06. THE THREE OPERATOR-ACCESS ROUTES, AND `@restrict` IS THE ONE
             * WITH A REAL ARGUMENT ON BOTH SIDES, SO IT IS WRITTEN OUT RATHER THAN ASSERTED.
             *
             * THE CASE FOR GOVERNING IT: one unrestricted operator could restrict every OTHER
             * operator and become the only unrestricted one, which is a concentration of privilege
             * and is recoverable by that attacker alone.
             *
             * THE CASE FOR `safe`, WHICH IS WHY IT IS HERE: the principal who can do this ALREADY
             * HOLDS EVERY OPERATOR CAPABILITY ON THE PLATFORM -- deleting users and stores
             * included -- because only an UNRESTRICTED operator may call it. So it grants its
             * caller nothing they did not already have; it only DENIES peers. By the two criteria
             * this bucket is chosen on, it withdraws no product any merchant buys, and it is
             * reversible by `@lift` (if that method is ever removed, this entry has become wrong,
             * which is this bucket's own standing warning). It is attributable -- the row records
             * `created_by` -- and visible, because every remaining unrestricted operator reads the
             * whole list on the screen.
             *
             * THE RESIDUAL, STATED: if the caller is the LAST unrestricted operator, recovery is at
             * the database. `OperatorAreaAccess` refuses self-restriction precisely so that the
             * actor always remains unrestricted and that state cannot be reached by accident.
             */
            'App\\Http\\Controllers\\OperatorAccessController@index' =>
                'Reads only: the list of operator accounts and the areas each may reach.',
            'App\\Http\\Controllers\\OperatorAccessController@lift' =>
                'Returns one operator account to the shipped default, which is the access every '
                . 'operator has today. It can only widen, and only back to that default.',
            'App\\Http\\Controllers\\OperatorAccessController@restrict' =>
                'Limits one OTHER operator account to named areas. See the note above: it grants '
                . 'its caller nothing, withdraws no merchant product, is reversible by @lift, and '
                . 'records its author.',
            'App\\Http\\Controllers\\PlanCouponController@create' => 'Reads only: the create form.',
            'App\\Http\\Controllers\\PlanCouponController@destroy' =>
                'Removes a discount. Re-creatable, and no merchant loses a plan they are paying for.',
            'App\\Http\\Controllers\\PlanCouponController@edit' => 'Reads only: the edit form.',
            'App\\Http\\Controllers\\PlanCouponController@index' => 'Reads only.',
            'App\\Http\\Controllers\\PlanCouponController@show' => 'Reads only.',
            'App\\Http\\Controllers\\PlanCouponController@store' =>
                'Creates a discount on the platform\'s own plans; withdraws nothing.',
            'App\\Http\\Controllers\\PlanCouponController@update' =>
                'Edits a discount; withdraws no service a merchant bought.',
            'App\\Http\\Controllers\\PlatformAnalyticsController@export' =>
                'Reads only: a CSV of figures already on the screen.',
            'App\\Http\\Controllers\\PlatformAnalyticsController@index' => 'Reads only.',
            'App\\Http\\Controllers\\PlatformContentController@edit' => 'Reads only: the edit form.',
            'App\\Http\\Controllers\\PlatformContentController@index' => 'Reads only.',
            'App\\Http\\Controllers\\PlatformContentController@update' =>
                'Public marketing copy; re-editable and withdraws no service from any merchant.',
            'App\\Http\\Controllers\\PlatformFeatureControlController@index' => 'Reads only.',
            'App\\Http\\Controllers\\PlatformFeatureControlController@pilot' =>
                'Adds a pilot cohort, so it widens availability rather than withdrawing it.',
            'App\\Http\\Controllers\\PlatformMaintenanceController@apply' =>
                'A maintenance window is reversible in one action and destroys no data (CTRL-004), and '
                . 'an incident needs one person able to act now.',
            'App\\Http\\Controllers\\PlatformMaintenanceController@index' => 'Reads only.',
            'App\\Http\\Controllers\\PlatformReleaseNotesController@apply' =>
                'Saves, publishes or withdraws a platform release note -- the platform\'s own prose '
                . 'about a release, reaching every merchant as a READ. All three arms are '
                . 'reversible by the same screen and none deletes a row: `withdraw` keeps the '
                . 'wording and the date "so it can be published again", and every arm writes a '
                . '`PlatformChangeLog` row naming the actor. It withdraws no product any merchant '
                . 'buys and touches no money, no stock, no plan and no tenant data, so against the '
                . 'two criteria `plan.disable` and `plan.delete` were chosen on it is neither. A '
                . 'note that is wrong is corrected by the same operator in one action, which is '
                . 'the `PlatformMaintenanceController@apply` argument above.',
            'App\\Http\\Controllers\\PlatformReleaseNotesController@index' => 'Reads only.',
            'App\\Http\\Controllers\\OperatorDecisionQueueController@index' =>
                'Reads only, and the read-only-ness is enforced rather than asserted: `J35`\'s '
                . 'operator decision queue lists what is awaiting an operator decision and routes '
                . 'to the existing screen that owns each one, so it holds no writer at all. '
                . '`OperatorDecisionQueueTest::test_the_queue_declares_no_state_changing_route_of_its_own` '
                . 'asserts against the booted route table that no non-GET route exists under '
                . '`platform/decisions`, with an anti-vacuity check, so this disposition cannot '
                . 'quietly become wrong: a decide door added here reddens that test before it '
                . 'reaches this map. It withdraws nothing, deletes nothing and touches no money, '
                . 'no stock, no plan and no tenant data.',
            'App\\Http\\Controllers\\ProductLabelController@changeStatus' =>
                'Toggles a product label. Reversible, and the door is a merchant\'s own.',
            'App\\Http\\Controllers\\SettingController@BusinessSettings' =>
                'Settings write; reversible by the same screen.',
            'App\\Http\\Controllers\\SettingController@ChatgptSettings' =>
                'Settings write; reversible by the same screen.',
            'App\\Http\\Controllers\\SettingController@RecaptchaSetting' =>
                'Settings write; reversible by the same screen.',
            'App\\Http\\Controllers\\SettingController@SystemSettings' =>
                'Settings write; reversible by the same screen.',
            'App\\Http\\Controllers\\SettingController@getEmailSettingFields' =>
                'Returns the fields for a mail driver.',
            'App\\Http\\Controllers\\SettingController@settingForm' =>
                'Settings write; reversible by the same screen.',
            'App\\Http\\Controllers\\SubscriptionController@cancel' =>
                'A MERCHANT ENDS THEIR OWN SUBSCRIPTION AT TERM, and this handler\'s `isOperator` '
                . 'test is a RESTRAINT rather than a capability -- the same shape as '
                . '`OrderController@store`\'s: it REFUSES a platform operator outright («A platform '
                . 'operator cannot cancel a subscription from this screen. It belongs to the '
                . 'merchant\'s own account.»), so there is no operator-alone action here to govern. '
                . 'By `plan.disable`\'s two criteria it is neither the withdrawal of a product every '
                . 'merchant buys nor irreversible: nothing is deleted, the plan runs to the end of '
                . 'the paid period, and `@resume` undoes it from the same screen. ARRIVED '
                . 'UNCLASSIFIED on 2026-12-06 with the subscription screens and was named by this '
                . 'census, not by its own slice -- the census moved 37 -> 39 and found both.',
            'App\\Http\\Controllers\\SubscriptionController@resume' =>
                'The undo of `@cancel`, and the reason that one is reversible. Same `isOperator` '
                . 'RESTRAINT, same refusal sentence, and it restores a state the merchant chose to '
                . 'leave rather than granting anything new.',
            'App\\Http\\Controllers\\StateController@destroy' => 'As CountryController@destroy.',
            'App\\Http\\Controllers\\StoreController@store' => 'Creates a store; withdraws nothing.',
            /*
             * `SUPPORT-004` / `SUPPORT-005`, the operator's support-access queue. Five handlers,
             * and the one worth reading is `@approve`.
             *
             * ADDED LATE AND THAT IS THE POINT: these five arrived behind `PlatformOperatorOnly`
             * with the queue itself, and were NOT classified here. The census that requires it
             * (`OperatorPlanDeletionApprovalTest::test_every_operator_reachable_handler_carries_a_disposition`)
             * lives in `tests/Feature/Security`, which was not run on that change -- so the
             * omission sat undetected until the breadth run this slice owed. The lesson is the
             * census's own: a gated handler must be classified rather than silent.
             */
            'App\\Http\\Controllers\\SupportAccessOperatorController@approve' =>
                'GRANTS, and is deliberately `safe` rather than `owner_decision` because it is '
                . 'GOVERNED rather than ungoverned -- which is that bucket\'s stated criterion. '
                . '`SUPPORT-005` already holds this path to a STRICTER rule than the generic '
                . 'two-person one: N distinct approvers with `UNIQUE (grant_id, approver_id)`, the '
                . 'grantee\'s own approval never counting, one recorded decline fatal however many '
                . 'approvals sit beside it, and a zero requirement refusing rather than '
                . 'self-approving. A second generic approval layer on top would be redundant. The '
                . 'approver COUNT and who may approve are `J30`/`SUPPORT-005` (a) and are already '
                . 'lodged with the owner, so the number here is not this disposition\'s to choose.',
            'App\\Http\\Controllers\\SupportAccessOperatorController@decline' =>
                'Refuses access rather than granting it, and one decline is terminal -- narrowing '
                . 'only.',
            'App\\Http\\Controllers\\SupportAccessOperatorController@index' =>
                'Reads only: the support-access queue.',
            'App\\Http\\Controllers\\SupportAccessOperatorController@revoke' =>
                'Ends a grant now; narrowing only, and the merchant can do the same from their own '
                . 'consent screen.',
            'App\\Http\\Controllers\\SupportAccessOperatorController@store' =>
                'Writes a REQUEST, which authorises nothing: a `support` grant has no '
                . '`consented_at` and an `emergency` grant has no approvals, and '
                . '`SupportAccessGate::grantIsActive()` refuses both. Withdraws nothing from any '
                . 'merchant, and the test asserts the inertness by asking the gate rather than by '
                . 'reading the column.',
            'App\\Http\\Controllers\\SupportAccessConsoleController@index' =>
                'Reads only: the grants issued TO the caller, newest first. `SUPPORT-004`\'s '
                . 'fourth clause, added 2026-12-13.',
            'App\\Http\\Controllers\\SupportTicketController@ticket_status_change' =>
                'A RESTRAINT, not an operator capability, and `safe` for `SubscriptionController'
                . '@cancel`\'s reason: the handler tests `isOperator` in order to REFUSE the '
                . 'operator -- «Support tickets belong to a store. Open a merchant through '
                . 'support access to work theirs.» -- so there is no operator-alone action here '
                . 'to govern. It moves a ticket\'s own status within one tenant, withdraws '
                . 'nothing from any merchant and is reversible from the same screen. ARRIVED '
                . 'UNCLASSIFIED with `SUPPORT-001 (d)` / `D-P6-14` and was named by this census '
                . 'rather than by its own slice; classified 2026-12-13 by READING the handler.',
            'App\\Http\\Controllers\\SupportAccessConsoleController@show' =>
                'Reads only: one slice of one consented grant. It writes one audit row per '
                . 'slice opened -- the merchant\'s own trail, which is the opposite of a '
                . 'withdrawal -- and nothing else. No edit path exists on this surface at all: '
                . 'a support grant is consent to LOOK.',
            /*
             * `IAM-001` — THE OPERATOR STAFF AND CAPABILITY-DELEGATION SCREEN.
             *
             * `safe` AND THE REASONING IS NOT THE USUAL ONE, so it is written out. These five
             * routes are the only ones on the operator surface whose subject is the operator
             * surface itself, and the obvious worry is that delegating platform access is exactly
             * the kind of thing two people should agree to. **It is already held to a stricter rule
             * than the generic two-person one, in the direction that matters:** only a FULL operator
             * (one holding NO delegation row) may open any of them —
             * `OperatorStaffController::refuseAnyoneButAFullOperator()` — and
             * `OperatorCapabilities::PLATFORM_STAFF` is absent from `GRANTABLE`, so the capability
             * cannot be delegated to anybody. A second approval layer would therefore govern an
             * action only the platform's own operator can take, on a platform that
             * `PermissionTableSeeder` seeds with exactly ONE such account — which is the lockout
             * `config('operator_approvals.enforced')`'s own default exists to avoid.
             *
             * WHAT EACH ONE WITHDRAWS, which is this bucket's criterion. `@capabilities` and
             * `@revoke` NARROW somebody's access and nothing else; a narrowing is reversible by the
             * same screen and takes nothing from a merchant. `@store` creates an account and
             * `@restore` widens one, and a widening is not what this mechanism governs. `@index`
             * reads. **The dangerous direction here is `@restore`**, which deletes a delegation row
             * and so hands the member every capability implicitly; it is `safe` by this bucket's
             * criterion (it withdraws nothing) and it is the one control on the screen that asks
             * for confirmation and carries its own audit action name, `operator_capability_promoted
             * _to_full_operator`, so the trail distinguishes it from a withdrawal.
             */
            'App\\Http\\Controllers\\OperatorStaffController@index' =>
                'Reads only: who holds which platform capabilities.',
            'App\\Http\\Controllers\\OperatorStaffController@store' =>
                'Creates an operator staff account and its delegation in one request; withdraws '
                . 'nothing from any merchant. Only a FULL operator reaches it.',
            'App\\Http\\Controllers\\OperatorStaffController@capabilities' =>
                'Replaces one staff member\'s capability set. A narrowing is reversible by the same '
                . 'screen, and neither direction touches a merchant.',
            'App\\Http\\Controllers\\OperatorStaffController@revoke' =>
                'Withdraws a staff member\'s platform access entirely; narrowing only, and the row '
                . 'stays so that the member is refused rather than promoted.',
            'App\\Http\\Controllers\\OperatorStaffController@restore' =>
                'Deletes a delegation, making the member a full operator. A WIDENING, which is not '
                . 'what this mechanism governs; it is confirmed on the screen and audited under its '
                . 'own action name.',
            'App\\Http\\Controllers\\StoreThreeSixtyController@index' => 'Reads only: Store 360.',
            'App\\Http\\Controllers\\StoreThreeSixtyController@show' => 'Reads only: one store.',
            'App\\Http\\Controllers\\SuperAdminIncidentsController@index' => 'Reads only.',
            'App\\Http\\Controllers\\SuperAdminIncidentsController@note' =>
                'Appends a note to an incident.',
            'App\\Http\\Controllers\\SuperAdminIncidentsController@show' => 'Reads only: one incident.',
            'App\\Http\\Controllers\\SuperAdminIncidentsController@store' =>
                'Appends to the platform\'s own incident history; withdraws nothing from any merchant.',
            'App\\Http\\Controllers\\SuperAdminIncidentsController@transition' =>
                'Moves an incident\'s own status; no merchant effect.',
            'App\\Http\\Controllers\\SuperAdminOperationsController@index' => 'Reads only.',
            'App\\Http\\Controllers\\SuperAdminResourcesController@index' => 'Reads only.',
            'App\\Http\\Controllers\\SuperAdminRevenueController@index' => 'Reads only.',
            'App\\Http\\Controllers\\UserController@store' => 'Creates a user; withdraws nothing.',
            'App\\Http\\Controllers\\UserController@userUnable' =>
                'Toggles one user\'s login flag; reversible by the same door.',
            'Closure' => 'Reads only: the two zid diagnostic closures, which write nothing.',
            'Workdo\\LynomiaChat\\app\\Http\\Controllers\\SuperAdmin\\IntegrationController@approve' =>
                'Grants a chat link; widens rather than withdraws.',
            'Workdo\\LynomiaChat\\app\\Http\\Controllers\\SuperAdmin\\IntegrationController@decommission' =>
                'Reversible by @restore, so not the irreversible withdrawal this mechanism governs.',
            'Workdo\\LynomiaChat\\app\\Http\\Controllers\\SuperAdmin\\IntegrationController@grantAddon' =>
                'Grants an allowance; widens rather than withdraws.',
            'Workdo\\LynomiaChat\\app\\Http\\Controllers\\SuperAdmin\\IntegrationController@issueCommerceCredential' =>
                'Issues a credential; @revokeCommerceCredential reverses it.',
            'Workdo\\LynomiaChat\\app\\Http\\Controllers\\SuperAdmin\\IntegrationController@reauthenticate' =>
                'Refreshes a link\'s credentials; grants nothing new.',
            'Workdo\\LynomiaChat\\app\\Http\\Controllers\\SuperAdmin\\IntegrationController@remoteHealth' =>
                'Reads only: a health probe against the chat service.',
            'Workdo\\LynomiaChat\\app\\Http\\Controllers\\SuperAdmin\\IntegrationController@restore' =>
                'Restores service.',
            'Workdo\\LynomiaChat\\app\\Http\\Controllers\\SuperAdmin\\IntegrationController@resume' =>
                'Restores service.',
            'Workdo\\LynomiaChat\\app\\Http\\Controllers\\SuperAdmin\\IntegrationController@revoke' =>
                'Reversible by @restore.',
            'Workdo\\LynomiaChat\\app\\Http\\Controllers\\SuperAdmin\\IntegrationController@revokeCommerceCredential' =>
                'Reversible by @issueCommerceCredential.',
            'Workdo\\LynomiaChat\\app\\Http\\Controllers\\SuperAdmin\\IntegrationController@show' =>
                'Reads only.',
            'Workdo\\LynomiaChat\\app\\Http\\Controllers\\SuperAdmin\\IntegrationController@storeAddon' =>
                'Defines a marketing add-on; grants nothing by itself.',
            'Workdo\\LynomiaChat\\app\\Http\\Controllers\\SuperAdmin\\IntegrationController@suspend' =>
                'Reversible by @resume.',
            'Workdo\\LynomiaChat\\app\\Http\\Controllers\\SuperAdmin\\IntegrationController@updateMarketingAllowance' =>
                'Sets an allowance. Reversible, and no plan a merchant bought is withdrawn.',
            'Workdo\\LynomiaChat\\app\\Http\\Controllers\\SuperAdmin\\IntegrationController@updateSeats' =>
                'Sets a seat count; reversible by the same door.',
        ],
    ],
];
