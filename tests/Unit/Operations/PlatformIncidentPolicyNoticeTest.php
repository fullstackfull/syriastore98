<?php

namespace Tests\Unit\Operations;

use App\Support\Operations\PlatformIncidentPolicy;
use App\Support\Operations\PlatformOperationsControls;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `J42` — THE SENTENCE ON THREE OPERATOR SCREENS CANNOT BE MADE FALSE BY CONFIGURING A THRESHOLD.
 * =================================================================================================
 *
 * THIS FILE EXISTS BECAUSE `J42` CREATED A WAY FOR AN EXISTING SENTENCE TO START LYING, and the
 * existing tripwire could not see it.
 *
 * Before `J42`, `noAlertingNotice()` was a constant string — *"No threshold is applied to any figure
 * here and nothing on this platform sends an alert"* — and that was safe because no threshold could
 * exist: `PlatformIncidentPolicy` was asserted to contain no numeric literal at all, so there was
 * nowhere for one to be. `IncidentStateMachineTest::test_the_product_still_alerts_nobody_and_says_so`
 * guarded the other half by pinning `isAlertingConfigured()` to a hard-coded `false`, which reddens
 * when somebody wires a transport.
 *
 * `J42` asked for configurable thresholds, so a threshold can now exist — in
 * `config/platform_operations.php`, which that census does not and should not scan. And the moment
 * one is set, *"No threshold is applied to any figure here"* is **false**, on three screens, with
 * nothing going red anywhere: the policy file still has no digits and
 * `isAlertingConfigured()` is still a hard `false`, both correctly.
 *
 * SO THERE ARE NOW TWO TRIPWIRES GUARDING TWO DIFFERENT THINGS, and keeping them apart is the
 * design:
 *
 *   - the OLD one guards the **code**. `isAlertingConfigured()` is hard-coded, so whoever builds a
 *     transport must edit it, and editing it reddens that assertion. It must NOT start reading
 *     configuration: a config-reading version flips silently in whichever environment sets a key.
 *   - THIS one guards the **sentence**. The notice is now a function of the measured control state,
 *     so configuring a threshold changes what the screens SAY instead of making what they say
 *     false — and both branches are driven here, because a one-branch test cannot tell a function
 *     of the state from a constant.
 *
 * `D2` is the reason it is worded as a state rather than removed: *"Build configurable
 * infrastructure and truthful indicators."* A surface that says what it does and does not know is
 * the truthful one.
 */
final class PlatformIncidentPolicyNoticeTest extends TestCase
{
    use StripsSourceComments;

    /**
     * THE SHIPPED BRANCH: nothing is configured, and the sentence is the one it has always been.
     *
     * The exact phrase `IncidentStateMachineTest` pins is asserted here too, deliberately: this file
     * changes that method, and if the phrase moved, that neighbouring test would go red for a reason
     * its own message could not explain.
     */
    public function test_with_nothing_configured_the_notice_says_no_threshold_is_applied(): void
    {
        $this->assertSame(
            [],
            PlatformOperationsControls::configuredControls(),
            'premise: a control is configured, so this is not the shipped branch'
        );

        $notice = PlatformIncidentPolicy::noAlertingNotice();

        $this->assertStringContainsString('No threshold is applied to any figure here', $notice);
        $this->assertStringContainsString('sends an alert', $notice);
    }

    /**
     * THE OTHER BRANCH: a threshold IS configured, so the notice must not claim none is applied.
     *
     * This is the assertion `J42` made necessary. It fails against the pre-`J42` constant string,
     * which is the proof that the sentence was about to become a lie.
     */
    public function test_with_a_threshold_configured_the_notice_stops_claiming_none_is_applied(): void
    {
        config(['platform_operations.thresholds' => [
            PlatformOperationsControls::thresholdFigures()[0] => 90.0,
        ]]);

        $this->assertSame(
            ['thresholds'],
            PlatformOperationsControls::configuredControls(),
            'premise: the threshold was not accepted, so the branch below is the shipped one'
        );

        $notice = PlatformIncidentPolicy::noAlertingNotice();

        $this->assertStringNotContainsString(
            'No threshold is applied to any figure here',
            $notice,
            'a threshold IS applied and three operator screens still say none is. That sentence was '
            . 'safe while no threshold could exist; `J42` made one possible, so the sentence has to '
            . 'be a function of the configuration rather than a constant.'
        );

        $this->assertStringContainsString(
            'sends an alert',
            $notice,
            'the notice stopped saying that nothing sends an alert. Nothing does -- `D2` keeps '
            . 'outbound delivery disabled until approved configuration exists -- and a threshold '
            . 'being configured does not change it. That is the half a merchant-visible or '
            . 'operator-visible surface must keep saying.'
        );
    }

    /** AND THE MACHINE VARIANT MOVES WITH IT, because it makes the same claim about the disk. */
    public function test_the_machine_notice_also_stops_claiming_no_threshold_is_applied(): void
    {
        $this->assertStringContainsString(
            'No threshold is applied to any figure here',
            PlatformIncidentPolicy::noAlertingNoticeForTheMachine(),
            'premise: the shipped machine notice does not make the claim, so the case below is vacuous'
        );

        config(['platform_operations.thresholds' => ['disk_used_percent' => 90.0]]);

        $machine = PlatformIncidentPolicy::noAlertingNoticeForTheMachine();

        $this->assertStringNotContainsString(
            'No threshold is applied to any figure here',
            $machine,
            'the disk screen says no threshold is applied while one is configured for the disk'
        );

        $this->assertStringContainsString('sends an alert', $machine);
    }

    /**
     * CONFIGURING A RECIPIENT DOES NOT MAKE THE NOTICE CLAIM SOMETHING IS SENT.
     *
     * The dangerous direction. `D2` keeps delivery disabled, and a notice that softened on a
     * configured recipient would tell an operator somebody is being told when nobody is.
     */
    public function test_configuring_a_recipient_does_not_make_the_notice_claim_anything_is_sent(): void
    {
        config([
            'platform_operations.recipients' => ['ops@example.com'],
            'platform_operations.delivery_channel' => 'email',
        ]);

        $this->assertStringContainsString(
            'sends an alert',
            PlatformIncidentPolicy::noAlertingNotice(),
            'a configured recipient softened the notice. Nothing delivers: there is no transport, '
            . '`deliveryIsWired()` is false and `isAlertingConfigured()` is false. A recipient list '
            . 'is a place to record an answer, not a sender.'
        );
    }

    /**
     * AND THE POLICY FILE STILL CONTAINS NO NUMERIC LITERAL — the property `J42` must not cost.
     *
     * `IncidentStateMachineTest` asserts this too, and it is asserted again here because THIS file's
     * change is the one that could break it: a notice that branched on "how many thresholds" would
     * be the obvious way to write it and would put a digit in the file. It branches on a boolean
     * from the reader instead.
     */
    public function test_the_policy_file_still_declares_no_number(): void
    {
        $code = $this->sourceWithoutComments('app/Support/Operations/PlatformIncidentPolicy.php');

        $digits = [];

        foreach (explode("\n", $code) as $number => $line) {
            if (preg_match('/\d/', $line) === 1) {
                $digits[] = ($number + 1) . ': ' . trim($line);
            }
        }

        $this->assertSame([], $digits, sprintf(
            "the policy file gained a numeric literal:\n  %s\nThe notice must branch on the "
            . "CONTROLS READER's boolean, never on a count or a threshold of its own.",
            implode("\n  ", $digits)
        ));
    }
}
