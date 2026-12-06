<?php

namespace Tests\Feature\Security;

use App\Models\OperatorActionApproval;
use App\Models\Plan;
use App\Models\User;
use App\Support\Iam\ApprovalEligibility;
use App\Support\Iam\OperatorCapabilities;
use App\Support\Iam\OperatorDelegations;
use App\Support\Iam\TwoPersonApproval;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * `IAM-003` — "CAN TWO-PERSON APPROVAL ACTUALLY WORK HERE?" IS A FACT, AND THE SCREEN NOW MEASURES
 * IT INSTEAD OF STATING THE PREREQUISITE AND LEAVING THE READER TO COUNT.
 * =================================================================================================
 *
 * WHAT THIS IS FOR. `platform/approvals` already said whether enforcement was ON or OFF, and in the
 * OFF arm it printed: *"Switching it on needs a decision the application cannot make for you: at
 * least two platform operator accounts must exist…"*. An operator reading that could not tell
 * whether their own platform satisfied it. The action list and the quorum are genuinely the owner's;
 * **how many people could approve a request today is a fact about the database**, and it is the one
 * of the three prerequisites an operator can act on.
 *
 * AND IT MATTERS IN THE DIRECTION THAT BITES: with fewer eligible approvers than the quorum,
 * switching enforcement on does not tighten anything — every governed action becomes IMPOSSIBLE,
 * because self-approval is refused and there is nobody else to ask. `config/operator_approvals.php`
 * predicts exactly that in prose (*"a lockout, not a tightening"*) and nothing measured it.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE CENTRAL PROPERTY IS AN AGREEMENT WITH THE DOOR, DRIVEN IN BOTH DIRECTIONS
 * -------------------------------------------------------------------------------------------------
 *
 * `ApprovalEligibility` is a SECOND expression of an authorization rule, which is a hazard: a
 * figure claiming somebody can approve when the door refuses them is worse than no figure, because
 * it is the figure an operator would act on. So every case below that counts somebody also DRIVES
 * `POST platform/approvals/{id}/approve` with them and reads the outcome, and every case that
 * excludes somebody drives the same door and asserts the refusal.
 *
 * **`IAM-001` IS WHY THE DISTINCTION IS REAL RATHER THAN THEORETICAL.** Before operator staff
 * existed, "two operator accounts" and "two approvers" were the same question. Now a scoped
 * operator holding `platform.stores` and nothing else is a genuine operator account that **cannot
 * approve anything** — so a count of `users.type = 'super admin'` rows would be the wrong figure
 * while looking entirely reasonable. Cases 3 and 4 are that pair, and neither is sufficient alone:
 * without case 4 the figure could exclude every delegated member and still pass case 3.
 *
 * THE STRING EDGE IS ASSERTED TOO, because the enumeration is a SQL pre-filter and the decision is
 * `UserPolicy::isOperator()`: that method lowercases and right-trims SPACES ONLY, matching MySQL's
 * PAD SPACE collation, so `'Super Admin '` IS an operator and `' super admin'` is NOT. A
 * `where('type', 'super admin')` would be a narrower second reading and would MISS an account the
 * door admits, which is the dangerous direction — the figure would say "nobody can approve" while
 * somebody can.
 */
final class OperatorApprovalEligibilityIsMeasuredTest extends SecurityTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        /* The memo is per PROCESS and the table is per TEST under `RefreshDatabase`, so a value
           cached by an earlier case would answer for a database that no longer exists. */
        OperatorDelegations::forgetSchemaMemo();
    }

    // =============================================================================================
    // 1. the premise: a stock platform has one operator, and that is NOT enough
    // =============================================================================================

    #[Test]
    public function test_premise_one_operator_account_cannot_satisfy_the_quorum(): void
    {
        $operator = $this->makePlatformAdmin();

        $this->assertSame(1, ApprovalEligibility::count());
        $this->assertSame(2, ApprovalEligibility::quorum());
        $this->assertFalse(
            ApprovalEligibility::isSatisfiable(),
            'one operator cannot make a quorum of two. If this ever reads true the lockout the '
            . 'shipped default exists to avoid has become invisible.'
        );
        $this->assertFalse(ApprovalEligibility::satisfiableFor($operator));
    }

    /**
     * THE QUORUM FLOOR, which only bites on a misconfigured install and is therefore invisible to
     * every other case here.
     *
     * `config/operator_approvals.php` states that **only 2 is implemented** — the row carries a
     * single `approved_by` column, so a 3 would be a claim the schema cannot keep. A **1** is the
     * dangerous direction and the one a reader might try: it would make a one-operator platform
     * read as ready, and then two-person approval would be satisfied by the requester alone, which
     * is the control switched on and doing nothing. The floor refuses that, and this case is why a
     * mutation removing it is not equivalent under the shipped config.
     */
    #[Test]
    public function test_a_configured_quorum_below_two_is_floored_rather_than_obeyed(): void
    {
        config(['operator_approvals.quorum' => 1]);

        $operator = $this->makePlatformAdmin();

        $this->assertSame(
            2,
            ApprovalEligibility::quorum(),
            'a configured quorum of 1 must not be obeyed: it would make the control vacuous while '
            . 'the screen reported it as satisfied'
        );

        $this->assertFalse(
            ApprovalEligibility::isSatisfiable(),
            'one operator with a configured quorum of 1 still cannot approve their own request'
        );
        $this->assertFalse(ApprovalEligibility::satisfiableFor($operator));
    }

    // =============================================================================================
    // 2. the agreement: everybody the figure counts can really approve
    // =============================================================================================

    #[Test]
    public function test_every_account_the_figure_counts_can_really_approve_at_the_door(): void
    {
        $this->enforce();

        $requester = $this->makePlatformAdmin();
        $full = $this->makePlatformAdmin();
        $scoped = $this->makePlatformAdmin();

        OperatorDelegations::delegate(
            $requester,
            $scoped,
            [OperatorCapabilities::PLATFORM_APPROVALS],
            'may approve dangerous actions and nothing else'
        );

        $counted = ApprovalEligibility::approvers()->pluck('id')->map(fn ($id) => (int) $id)->all();

        sort($counted);
        $expected = [(int) $requester->id, (int) $full->id, (int) $scoped->id];
        sort($expected);

        $this->assertSame($expected, $counted, 'the premise for the drive below');
        $this->assertTrue(ApprovalEligibility::isSatisfiable());
        $this->assertTrue(ApprovalEligibility::satisfiableFor($requester));

        /*
         * EACH ONE DRIVEN AT THE REAL DOOR. A fresh request per approver, because a request can be
         * approved once — and the requester is excluded from the drive for the same reason case 1
         * subtracts them: self-approval is refused on the ROW, which is a different control.
         */
        foreach ([$full, $scoped] as $approver) {
            $approval = $this->requestWithdrawal($requester);

            $response = $this->actingAs(User::find($approver->id))
                ->from('/platform/approvals')
                ->post('/platform/approvals/' . $approval->id . '/approve');

            $this->assertSame(
                302,
                $response->status(),
                'the figure counted an account the approvals door refuses. A screen telling an '
                . 'operator that somebody can approve when the door says otherwise is worse than '
                . 'no figure, because it is the figure they would act on.'
            );

            $this->assertSame(
                OperatorActionApproval::STATE_EXECUTED,
                (string) $approval->fresh()->state,
                'the door admitted them but the approval did not complete'
            );
        }
    }

    // =============================================================================================
    // 3 and 4. an operator account is NOT automatically an approver — both directions
    // =============================================================================================

    #[Test]
    public function test_a_scoped_operator_without_the_approvals_capability_is_neither_counted_nor_admitted(): void
    {
        $this->enforce();

        $requester = $this->makePlatformAdmin();
        $stores = $this->makePlatformAdmin();

        OperatorDelegations::delegate(
            $requester,
            $stores,
            [OperatorCapabilities::PLATFORM_STORES],
            'reads the stores screen only'
        );

        $this->assertSame(
            [(int) $requester->id],
            ApprovalEligibility::approvers()->pluck('id')->map(fn ($id) => (int) $id)->all(),
            'a scoped operator whose delegation does not carry the approvals capability is an '
            . 'operator ACCOUNT that cannot approve anything, so counting operator rows would be '
            . 'the wrong figure while looking entirely reasonable'
        );

        $this->assertFalse(ApprovalEligibility::permits($stores));
        $this->assertFalse(
            ApprovalEligibility::isSatisfiable(),
            'two operator accounts exist and the control still cannot work. That is the whole '
            . 'reason this is measured rather than restated.'
        );

        $approval = $this->requestWithdrawal($requester);

        $this->assertCapabilityGateRefuses($stores, $approval);
    }

    #[Test]
    public function test_a_revoked_delegation_stops_counting_and_stops_admitting(): void
    {
        $this->enforce();

        $requester = $this->makePlatformAdmin();
        $assistant = $this->makePlatformAdmin();

        OperatorDelegations::delegate(
            $requester,
            $assistant,
            [OperatorCapabilities::PLATFORM_APPROVALS],
            'may approve dangerous actions'
        );

        $this->assertTrue(ApprovalEligibility::permits(User::find($assistant->id)));
        $this->assertTrue(ApprovalEligibility::isSatisfiable(), 'the premise: it worked before the revocation');

        OperatorDelegations::revoke($requester, User::find($assistant->id));

        $this->assertFalse(
            ApprovalEligibility::permits(User::find($assistant->id)),
            'a revoked delegation holds no capability, so the account is no longer an approver'
        );
        $this->assertFalse(ApprovalEligibility::isSatisfiable());

        $approval = $this->requestWithdrawal($requester);

        $this->assertCapabilityGateRefuses($assistant, $approval);
    }

    /**
     * THE REFUSAL, KEYED ON ITS REASON AND NOT ON ITS STATUS CODE.
     *
     * `OperatorCapabilityGate::refuse()` answers an HTML request with **302 to the dashboard and an
     * error flash**, and 403 only when the caller `expectsJson()`. The first draft of these two
     * cases asserted 403 and failed against a working gate — which is CLAUDE.md's rule arriving in
     * practice: a bare 302 is also what `['auth','xss','setlocate','verified']` gives, so a status
     * assertion cannot tell a capability refusal from a missing login, a missing row, or a
     * successful redirect back. The flash naming the capability is the signature this gate alone
     * emits, and the pending row is the FACT that nothing happened.
     */
    private function assertCapabilityGateRefuses(User $member, OperatorActionApproval $approval): void
    {
        $response = $this->actingAs(User::find($member->id))
            ->from('/platform/approvals')
            ->post('/platform/approvals/' . $approval->id . '/approve');

        $response->assertRedirect(route('dashboard'));

        $response->assertSessionHas(
            'error',
            __('Your delegated platform access does not include :capability.', [
                'capability' => __(OperatorCapabilities::labelKey(OperatorCapabilities::PLATFORM_APPROVALS)),
            ])
        );

        $this->assertSame(
            OperatorActionApproval::STATE_PENDING,
            (string) $approval->fresh()->state,
            'the refusal must leave the row pending: a refusal that consumed the request would be '
            . 'a denial of service on the one control that governs dangerous actions'
        );
    }

    // =============================================================================================
    // 5. the string edge — the enumeration must not be a narrower second reading of isOperator()
    // =============================================================================================

    #[Test]
    public function test_the_enumeration_matches_is_operator_on_the_padded_type_string(): void
    {
        $padded = $this->makePlatformAdmin(['type' => 'Super Admin ']);
        $leading = $this->makePlatformAdmin(['type' => ' super admin']);

        $counted = ApprovalEligibility::approvers()->pluck('id')->map(fn ($id) => (int) $id)->all();

        $this->assertContains(
            (int) $padded->id,
            $counted,
            'UserPolicy::isOperator() lowercases and right-trims SPACES, so `Super Admin ` IS an '
            . 'operator and the door admits them. A `where(type, "super admin")` enumeration would '
            . 'miss this account and the screen would say nobody can approve while somebody can — '
            . 'the dangerous direction of a wrong figure.'
        );

        $this->assertNotContains(
            (int) $leading->id,
            $counted,
            'a LEADING space is not trimmed by that predicate, so this account is not an operator '
            . 'and must not be counted as an approver'
        );
    }

    // =============================================================================================
    // 6 and 7. the screen says it, in both languages, in both states
    // =============================================================================================

    #[DataProvider('locales')]
    #[Test]
    public function test_the_screen_warns_that_enforcement_is_on_with_nobody_able_to_approve(string $locale): void
    {
        $this->enforce();

        $operator = $this->makePlatformAdmin(['language' => $locale]);

        $html = $this->actingAs($operator)->get('/platform/approvals')->getContent();

        $this->assertStringContainsString('ss-attention--danger', $html, 'the deadlock is not marked as one');

        $needle = $locale === 'ar'
            ? 'وهذا أقل من النصاب'
            : 'That is fewer than the quorum';

        $this->assertStringContainsString(
            $needle,
            $html,
            'with enforcement ON and one eligible approver, every governed action is impossible and '
            . 'the screen must say so in the reader\'s language. A control that is working exactly '
            . 'as designed and has locked the platform out of its own plan screens is the one state '
            . 'nobody would guess from an empty queue.'
        );
    }

    #[Test]
    public function test_the_screen_says_a_governed_action_can_complete_once_two_can_approve(): void
    {
        $this->enforce();

        $operator = $this->makePlatformAdmin();
        $this->makePlatformAdmin();

        $html = $this->actingAs($operator)->get('/platform/approvals')->getContent();

        $this->assertStringNotContainsString(
            'ss-attention--danger',
            $html,
            'the positive control: without this, the warning case above would pass against a screen '
            . 'that always shows the danger'
        );
        $this->assertStringContainsString('so a governed action can complete', $html);
    }

    #[DataProvider('locales')]
    #[Test]
    public function test_the_off_arm_says_whether_the_prerequisite_it_states_is_met(string $locale): void
    {
        config(['operator_approvals.enforced' => false]);

        $operator = $this->makePlatformAdmin(['language' => $locale]);

        $notReady = $this->actingAs($operator)->get('/platform/approvals')->getContent();

        $needle = $locale === 'ar' ? 'غير جاهز' : 'Not ready';

        /*
         * THE WHOLE SENTENCE, WITH THE FIGURE IN IT, and not just the phrase that opens it. A
         * mutation handing the view a fabricated count SURVIVED the first draft of this case,
         * because "Not ready" is drawn from `approvalIsSatisfiable` while the number comes from
         * `eligibleApprovers` — two values, one assertion, and the one that is actually a
         * measurement was unasserted.
         */
        $this->assertStringContainsString(
            htmlspecialchars(__(
                'Not ready: :count account(s) can approve a request they did not make, and a quorum of :quorum is needed. Switching this on today would make every governed action impossible rather than safer.',
                ['count' => 1, 'quorum' => 2],
                $locale
            ), ENT_QUOTES, 'UTF-8'),
            $notReady,
            'the rendered sentence must carry the MEASURED figure'
        );

        $this->assertStringContainsString(
            $needle,
            $notReady,
            'the OFF arm prints the prerequisite as a sentence; it must also answer it, because an '
            . 'operator cannot evaluate "at least two accounts must exist" against a predicate '
            . 'written in a middleware'
        );

        /* The other direction, same arm: once a second account can approve, the screen says so. */
        $second = $this->makePlatformAdmin();
        OperatorDelegations::delegate($operator, $second, [OperatorCapabilities::PLATFORM_APPROVALS], 'approver');

        $ready = $this->actingAs(User::find($operator->id))->get('/platform/approvals')->getContent();

        $this->assertStringNotContainsString($needle, $ready);
        $this->assertStringContainsString(
            $locale === 'ar' ? 'يمكن تشغيل هذا الضابط' : 'This control can be switched on',
            $ready
        );
    }

    /** @return array<string, array{0: string}> */
    public static function locales(): array
    {
        return ['english' => ['en'], 'arabic' => ['ar']];
    }

    // =============================================================================================
    // helpers
    // =============================================================================================

    private function enforce(): void
    {
        config(['operator_approvals.enforced' => true]);

        $this->assertTrue(TwoPersonApproval::governs('plan.disable'), 'premise: the gate is on.');
    }

    /**
     * One pending `plan.disable` request, made by `$operator`.
     *
     * The padding plan is `OperatorTwoPersonApprovalTest`'s measured fixture reason: under
     * `RefreshDatabase` the first insert takes id 1, and `planDisable`'s subscriber rule exempts
     * plan 1 — so a fixture that happened to be plan 1 would be refused by a different rule than
     * the one under test.
     */
    private function requestWithdrawal(User $operator): OperatorActionApproval
    {
        if (Plan::count() === 0) {
            Plan::create([
                'name' => 'IAM003-eligibility-padding-' . uniqid(),
                'price' => 0,
                'duration' => 'Month',
                'max_users' => 1,
                'max_stores' => 1,
                // NOT NULL with no default, read from the schema: plans.themes, plans.storage_limit.
                'themes' => '',
                'storage_limit' => '0',
                'description' => 'reserves id 1 so the fixture below is not plan 1',
            ]);
        }

        $plan = Plan::create([
            'name' => 'IAM003-eligibility-' . uniqid(),
            'price' => 100,
            'duration' => 'Month',
            'max_users' => 10,
            'max_stores' => 2,
            'themes' => '',
            'storage_limit' => '0',
            'description' => 'approval eligibility fixture',
        ]);

        /* `is_disable` is NOT fillable: `Plan::create(['is_disable' => …])` silently drops it. */
        $plan->is_disable = 1;
        $plan->save();

        $this->assertNotSame(
            1,
            (int) $plan->id,
            'premise: plan 1 is exempt from the subscriber rule, so the fixture must not be it.'
        );

        $decision = TwoPersonApproval::gate(
            'plan.disable',
            ['plan_id' => (int) $plan->id, 'is_disable' => 0],
            $operator
        );

        $this->assertTrue(
            $decision->isAwaitingApproval(),
            'the gate did not record the ask: ' . $decision->reason
        );

        return $decision->approval;
    }
}
