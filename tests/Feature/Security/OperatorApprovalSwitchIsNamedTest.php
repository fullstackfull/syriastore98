<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;

/**
 * `IAM-003` / `GAP-198` — THE APPROVALS SCREEN NAMES ITS OWN SWITCH, IN BOTH STATES.
 * =================================================================================================
 *
 * `platform/approvals` already told an operator whether two-person approval was ON or OFF, listed
 * the wired and proposed actions, and — since 2026-12-06 — measured how many accounts could approve
 * a request they did not make. What it never said was **what the switch is**, and that left two of
 * its own sentences unactionable:
 *
 *   OFF, ready:        *"This control can be switched on."*                      — by doing what?
 *   ON, unsatisfiable: *"…switch this control off until you have."*              — by doing what?
 *
 * The second is the one that matters, because it is the lockout branch: enforcement on with fewer
 * eligible approvers than the quorum makes every governed action impossible, and the screen's own
 * advice for escaping that state pointed at nothing on the page.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE ANSWER IS A SENTENCE AND NOT A BUTTON — the decision this test pins
 * -------------------------------------------------------------------------------------------------
 *
 * A toggle on this screen would let ONE operator switch off a control whose entire purpose is to
 * require two, which is a bypass wearing the shape of a convenience. So the screen names the
 * deployment setting and says why the control is not on the page. That reasoning is printed, not
 * only commented, because an operator who cannot find a button needs to know it is absent on
 * purpose rather than missing.
 *
 * -------------------------------------------------------------------------------------------------
 * BOTH BRANCHES ARE DRIVEN, BECAUSE THEY ARE DIFFERENT CODE
 * -------------------------------------------------------------------------------------------------
 *
 * `approvals.blade.php` renders an `<x-ss.attention>` when enforcement is on and an `<x-ss.card>`
 * when it is off; the sentence lives in both and a single case would leave one half unasserted.
 * The ON case additionally has to be driven with the config really flipped, which is why
 * `config([...])` is set before the request rather than the state being inferred.
 *
 * AND THE ARABIC IS ASSERTED FROM THE RENDERED BODY, not from `ar.json`. A key present in the
 * translation file and a key reaching the screen are different claims: `__()` returns the English
 * literal when the lookup misses, so an assertion against the file passes while the operator reads
 * English. `OperatorPlatformScreensAreBilingualTest` makes that distinction for this screen's other
 * strings and this follows it.
 */
final class OperatorApprovalSwitchIsNamedTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** The sentence, verbatim from the view, in each language. */
    private const EN = 'deliberately not a control on this screen';

    private const AR = 'ليس عنصر تحكم في هذه الشاشة';

    /** The setting itself. Not translated — it is a literal an operator copies. */
    private const SETTING = 'OPERATOR_APPROVALS_ENFORCED';

    private function operator(string $language): User
    {
        $operator = $this->makePlatformAdmin(['language' => $language]);
        $this->makeStore($operator, ['default_language' => $language]);
        (new User)->flushCache();
        Cache::forget('admin_details');

        return User::find($operator->id);
    }

    private function body(User $principal): string
    {
        config(['app.debug' => false]);

        $response = $this->actingAs($principal)->get('/platform/approvals');

        $this->assertSame(200, $response->getStatusCode(),
            '/platform/approvals did not render for the platform operator (HTTP '
            . $response->getStatusCode() . ').');

        return (string) preg_replace('/\s+/u', ' ', (string) $response->getContent());
    }

    #[Test]
    public function test_premise_the_shipped_default_is_off(): void
    {
        /*
         * If this ever flips, the OFF case below is measuring the ON branch and would pass for the
         * wrong reason -- and a default of `true` would be a lockout on every stock install, which
         * `config/operator_approvals.php`'s header argues at length.
         */
        $this->assertFalse((bool) config('operator_approvals.enforced'),
            'two-person approval now ships ENFORCED. That locks a stock install out of every '
            . 'governed action, because a stock install has one operator account and nobody can '
            . 'approve their own request.');
    }

    #[Test]
    public function test_the_off_branch_names_the_switch_in_english(): void
    {
        $body = $this->body($this->operator('en'));

        $this->assertStringContainsString('Two-person approval is OFF', $body,
            'premise: this is the OFF branch of the screen');
        $this->assertStringContainsString(self::EN, $body,
            'the screen says the control can be switched on and never says what the switch is');
        $this->assertStringContainsString(self::SETTING, $body);
    }

    #[Test]
    public function test_the_off_branch_names_the_switch_in_arabic(): void
    {
        $body = $this->body($this->operator('ar'));

        $this->assertStringContainsString(self::AR, $body,
            'the sentence is printed in English to an Arabic operator, which means the `__()` '
            . 'lookup missed rather than that the string is absent');
        $this->assertStringContainsString(self::SETTING, $body,
            'the setting name is a literal an operator copies and must not be translated away');
    }

    #[Test]
    public function test_the_on_branch_names_the_switch_in_both_languages(): void
    {
        config(['operator_approvals.enforced' => true]);

        $english = $this->body($this->operator('en'));

        $this->assertStringContainsString('Two-person approval is ON', $english,
            'premise: flipping the config really reached the other branch of the view');
        $this->assertStringContainsString(self::EN, $english);
        $this->assertStringContainsString(self::SETTING, $english);

        config(['operator_approvals.enforced' => true]);

        $arabic = $this->body($this->operator('ar'));

        $this->assertStringContainsString(self::AR, $arabic);
        $this->assertStringContainsString(self::SETTING, $arabic);
    }

    #[Test]
    public function test_the_deployment_file_a_fresh_install_copies_documents_the_setting(): void
    {
        /*
         * NAMING THE SETTING ON THE SCREEN SENDS THE READER SOMEWHERE, AND THE SOMEWHERE HAS TO
         * HOLD THE ANSWER. `.env.example` is the only environment file in the repository and is
         * what a fresh install copies, which is why `MerchantFooterBrandTest` treats a defect in
         * it as a shipped defect. It did not mention this setting at all, so the screen's referent
         * resolved to nothing a deployer could find.
         *
         * The entry is COMMENTED OUT on purpose, following `SAAS_GRACE_PERIOD_DAYS` in the same
         * file: an uncommented `false` would read as a value somebody chose for this installation
         * rather than as the shipped default, and a deployer grepping for the name would find it
         * either way.
         */
        $example = file_get_contents(base_path('.env.example'));

        $this->assertStringContainsString(self::SETTING, $example,
            'the approvals screen tells an operator the switch is a deployment setting and names '
            . 'it; the file a deployment is copied from never mentions it.');

        $this->assertMatchesRegularExpression('/^#\s*' . self::SETTING . '=/m', $example,
            'the setting is named in prose but has no commented-out line, so a deployer who finds '
            . 'the name still has to guess the spelling of the assignment.');

        $this->assertStringNotContainsString("\n" . self::SETTING . '=', "\n" . $example,
            'the setting is set LIVE in .env.example. A fresh install would then carry a value '
            . 'somebody picked for another installation rather than the shipped default.');

        /*
         * The prerequisite the file sends the reader to check. If the screen stops measuring
         * eligibility this instruction becomes a dead end, so the two are asserted together.
         */
        $this->assertStringContainsString('/platform/approvals', $example,
            'the guidance must send the deployer to the screen that measures whether enforcement '
            . 'is satisfiable, because flipping this blind is the lockout');
    }

    #[Test]
    public function test_the_lockout_branch_still_says_what_to_do_about_it(): void
    {
        /*
         * ENFORCEMENT ON WITH NOBODY ELSE TO ASK. A stock install is exactly this: one operator
         * account, so `ApprovalEligibility::count()` answers 1 against a quorum of 2 --
         * `isSatisfiable()` is false and every governed action is impossible, because the one
         * account that could approve is the one that asked and self-approval is refused by
         * integer comparison. This is the branch whose advice -- "switch this control off" -- was
         * the unactionable one, so it is driven on its own rather than folded into the case above.
         */
        config(['operator_approvals.enforced' => true]);

        $operator = $this->operator('en');

        /* The prose above is a claim about numbers, so it is measured rather than asserted here. */
        $this->assertSame(1, \App\Support\Iam\ApprovalEligibility::count(),
            'premise: this fixture really is the one-operator install');
        $this->assertFalse(\App\Support\Iam\ApprovalEligibility::isSatisfiable(),
            'premise: one account against a quorum of two is unsatisfiable');

        $body = $this->body($operator);

        $this->assertStringContainsString('switch this control off until you have', $body,
            'premise: this is the unsatisfiable branch, the one whose advice had no referent');
        $this->assertStringContainsString(self::SETTING, $body,
            'the advice to switch the control off is on the screen and the switch is not');
    }
}
