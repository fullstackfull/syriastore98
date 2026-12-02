<?php

namespace Tests\Unit\Operations;

use App\Support\Operations\IncidentSeverity;
use App\Support\Operations\PlatformIncidentPolicy;
use App\Support\Operations\PlatformOperationsControls;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `J42` / `OPS-003` — THE FIVE OPERATIONAL CONTROLS, CONFIGURABLE AND SHIPPED UNSET.
 * =================================================================================================
 *
 * The owner's ruling, verbatim:
 *
 *   > "Implement configurable thresholds, recipients, response targets, merchant visibility and
 *   > retention controls. **Do not invent operational or contractual SLA values. Preserve
 *   > conservative defaults until configured.**"
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT WAS ANSWERED, AND WHAT WAS NOT — THE DISTINCTION THIS WHOLE FILE RESTS ON
 * -------------------------------------------------------------------------------------------------
 *
 * `PlatformIncidentPolicy::openDecisions()` names five questions. `J42` answered **none of them**.
 * It answered a different question: *where does each answer go when it is taken?* So the five
 * questions stay open — `IncidentStateMachineTest` still asserts all five are in the register — and
 * what is new is that each now has a configuration key, shipped at a conservative value, and a
 * reader that says truthfully whether it has been answered.
 *
 * TREATING `J42` AS AN ANSWER TO THE FIVE WOULD HAVE BEEN THE FAILURE MODE. The ruling's own second
 * sentence forbids it — *"Do not invent operational or contractual SLA values"* — so a shipped
 * `queue_depth => 1000` or a `sev1 => 15 minutes` would be the opposite of compliance, however much
 * it would look like finished work. Every default here is `null`, `[]` or the most conservative
 * member of a closed vocabulary, and each is asserted.
 *
 * -------------------------------------------------------------------------------------------------
 * `isAlertingConfigured()` IS UNTOUCHED, AND THAT IS DELIBERATE
 * -------------------------------------------------------------------------------------------------
 *
 * It still returns a hard-coded `false`, and `IncidentStateMachineTest` still asserts it does. The
 * temptation is to make it read configuration now that configuration exists; that would destroy the
 * property it was built for. A hard `false` is a tripwire on a CODE change: whoever wires a
 * transport must edit that method, which reddens the test that says three screens tell the truth.
 * A config-reading version would flip silently in whichever environment set a key, and the screens
 * would start lying with nothing going red anywhere.
 *
 * SO THERE ARE TWO TRIPWIRES AND THEY GUARD DIFFERENT THINGS: that one guards the code, and
 * {@see PlatformIncidentPolicyNoticeTest} guards the sentence — the notice is now a function of the
 * measured control state, so configuring a threshold changes what the screens SAY rather than making
 * what they say false.
 *
 * -------------------------------------------------------------------------------------------------
 * AND NOTHING DELIVERS ANYTHING
 * -------------------------------------------------------------------------------------------------
 *
 * `D2`: *"Keep outbound delivery disabled until approved configuration exists."* A recipient list
 * that is read and never written to is the whole of what is built here, and the absence is ratcheted
 * by a safe-set import census rather than stated in prose.
 */
final class PlatformOperationsControlsTest extends TestCase
{
    use StripsSourceComments;

    /*
     * =============================================================================================
     * THE SHIPPED STATE — conservative, and asserted control by control
     * =============================================================================================
     */

    /** THE PREMISE FOR EVERYTHING BELOW: all five controls exist and none is configured. */
    public function test_all_five_controls_exist_and_none_is_configured(): void
    {
        $this->assertSame(
            ['thresholds', 'recipients', 'response_targets', 'merchant_visibility', 'retention'],
            PlatformOperationsControls::CONTROLS,
            '`J42` names exactly five controls. A sixth, or a missing one, is a different ruling.'
        );

        $this->assertSame(
            [],
            PlatformOperationsControls::configuredControls(),
            'a control is configured in the shipped configuration. `J42` says "preserve conservative '
            . 'defaults until configured", and configuring one is the operator\'s act, not a default.'
        );

        $this->assertSame(
            PlatformOperationsControls::CONTROLS,
            PlatformOperationsControls::unconfiguredControls(),
            'the two lists disagree, so one of them is not reading the configuration'
        );
    }

    /** THE FIVE REGISTERED QUESTIONS AND THE FIVE CONTROLS ARE THE SAME FIVE. */
    public function test_every_open_decision_has_a_control_and_a_configuration_key(): void
    {
        $decisions = array_keys(PlatformIncidentPolicy::openDecisions());

        sort($decisions);
        $controls = PlatformOperationsControls::CONTROLS;
        sort($controls);

        $this->assertSame(
            $decisions,
            $controls,
            'the register of open decisions and the set of configuration controls have drifted '
            . 'apart. A question with no key cannot be answered and a key with no question was '
            . 'invented.'
        );

        foreach (PlatformOperationsControls::CONTROLS as $control) {
            $key = PlatformOperationsControls::configurationKeyFor($control);

            $this->assertStringStartsWith(
                'platform_operations.',
                $key,
                "the [{$control}] control's key does not live in the operations configuration"
            );

            $this->assertFalse(
                PlatformOperationsControls::isConfigured($control),
                "the [{$control}] control reads as configured in the shipped configuration"
            );
        }
    }

    /*
     * ---- 1. THRESHOLDS ---------------------------------------------------------------------- */

    /**
     * NO FIGURE CARRIES A THRESHOLD, and the vocabulary of figures that COULD is not a set of values.
     *
     * The distinction matters: naming `queue_depth` as a figure a threshold may be set for invents
     * nothing, because the figures are already measured and already on the screens. Naming a NUMBER
     * for it would be the platform's rule.
     */
    public function test_no_figure_has_a_threshold(): void
    {
        $figures = PlatformOperationsControls::thresholdFigures();

        $this->assertNotSame([], $figures, 'premise: no figure can carry a threshold at all, so the loop below is empty');

        foreach ($figures as $figure) {
            $this->assertNull(
                PlatformOperationsControls::thresholdFor($figure),
                "the [{$figure}] figure ships with a threshold. `J42`: do not invent operational values."
            );
        }

        $this->assertSame([], PlatformOperationsControls::configuredThresholds());
    }

    /** A CONFIGURED THRESHOLD IS READ BACK. Otherwise "unset" above is indistinguishable from "ignored". */
    public function test_a_configured_threshold_is_read_back(): void
    {
        $figure = PlatformOperationsControls::thresholdFigures()[0];

        config(['platform_operations.thresholds' => [$figure => 42.5]]);

        $this->assertSame(42.5, PlatformOperationsControls::thresholdFor($figure));
        $this->assertSame([$figure => 42.5], PlatformOperationsControls::configuredThresholds());
        $this->assertTrue(PlatformOperationsControls::isConfigured('thresholds'));
        $this->assertSame(['thresholds'], PlatformOperationsControls::configuredControls());
    }

    /**
     * A THRESHOLD FOR A FIGURE THIS PLATFORM DOES NOT MEASURE IS REFUSED, not silently kept.
     *
     * A key nobody reads is worse than a missing one: an operator sets `disk_percent` where the
     * figure is `disk_used_percent`, sees it accepted, and believes a figure is watched that is not.
     */
    public function test_a_threshold_for_an_unknown_figure_is_refused(): void
    {
        config(['platform_operations.thresholds' => ['a_figure_nobody_measures' => 90]]);

        $this->assertSame(
            [],
            PlatformOperationsControls::configuredThresholds(),
            'a threshold was accepted for a figure this platform does not measure, so an operator '
            . 'would believe something is watched that nothing reads'
        );

        $this->assertNull(PlatformOperationsControls::thresholdFor('a_figure_nobody_measures'));
        $this->assertFalse(PlatformOperationsControls::isConfigured('thresholds'));
    }

    /** AND A NON-NUMERIC OR NEGATIVE THRESHOLD IS REFUSED, in the direction that refuses. */
    public function test_a_nonsense_threshold_is_refused(): void
    {
        $figure = PlatformOperationsControls::thresholdFigures()[0];

        foreach ([null, '', 'ninety', [], -1, false] as $nonsense) {
            config(['platform_operations.thresholds' => [$figure => $nonsense]]);

            $this->assertNull(
                PlatformOperationsControls::thresholdFor($figure),
                'a nonsense threshold value was accepted: ' . var_export($nonsense, true)
            );
        }
    }

    /*
     * ---- 2. RECIPIENTS ---------------------------------------------------------------------- */

    /** NOBODY IS TOLD, AND NO CHANNEL IS CHOSEN. */
    public function test_no_recipient_and_no_channel_are_configured(): void
    {
        $this->assertSame([], PlatformOperationsControls::recipients());
        $this->assertNull(PlatformOperationsControls::deliveryChannel());
        $this->assertFalse(PlatformOperationsControls::isConfigured('recipients'));
    }

    /**
     * A CONFIGURED RECIPIENT IS READ BACK AND STILL NOTHING DELIVERS.
     *
     * The second half is the owner's `D2`: *"Keep outbound delivery disabled until approved
     * configuration exists."* Configuring a recipient is not approval to send, and this is the
     * assertion that keeps the two apart.
     */
    public function test_a_configured_recipient_is_read_back_and_delivery_stays_off(): void
    {
        config([
            'platform_operations.recipients' => ['ops@example.com'],
            'platform_operations.delivery_channel' => 'email',
        ]);

        $this->assertSame(['ops@example.com'], PlatformOperationsControls::recipients());
        $this->assertSame('email', PlatformOperationsControls::deliveryChannel());
        $this->assertTrue(PlatformOperationsControls::isConfigured('recipients'));

        $this->assertFalse(
            PlatformOperationsControls::deliveryIsWired(),
            'configuring a recipient and a channel made delivery read as WIRED. `D2` keeps outbound '
            . 'delivery disabled until approved configuration exists, and no transport is built: a '
            . 'reader that says otherwise would have three operator screens claim an alert is sent.'
        );

        $this->assertFalse(
            PlatformIncidentPolicy::isAlertingConfigured(),
            'configuration flipped `isAlertingConfigured()`. It is a hard-coded false ON PURPOSE -- a '
            . 'tripwire on the CODE change that wires a transport. A config-reading version flips '
            . 'silently in whichever environment sets a key, and the screens start lying with '
            . 'nothing going red.'
        );
    }

    /** A recipient that is not an address is refused rather than stored for a sender to find. */
    public function test_a_recipient_that_is_not_an_address_is_refused(): void
    {
        config(['platform_operations.recipients' => ['ops@example.com', 'not-an-address', '', 42]]);

        $this->assertSame(
            ['ops@example.com'],
            PlatformOperationsControls::recipients(),
            'a value that is not an e-mail address was kept in the recipient list'
        );
    }

    /*
     * ---- 3. RESPONSE TARGETS ---------------------------------------------------------------- */

    /**
     * NO SEVERITY CARRIES A RESPONSE COMMITMENT — the one the owner named twice.
     *
     * *"Do not invent operational or contractual SLA values."* A response time is a promise to
     * merchants, and `IncidentSeverity`'s own descriptions are already word-censused for one. This
     * is the same refusal at the configuration layer.
     */
    public function test_no_severity_has_a_response_target(): void
    {
        $severities = IncidentSeverity::all();

        $this->assertNotSame([], $severities, 'premise: there are no severities, so the loop is empty');

        foreach ($severities as $severity) {
            $this->assertNull(
                PlatformOperationsControls::responseTargetFor($severity),
                "the [{$severity}] severity ships with a response target. That is a commitment to "
                . 'merchants and `J42` forbids inventing one.'
            );
        }

        $this->assertSame([], PlatformOperationsControls::configuredResponseTargets());
        $this->assertFalse(PlatformOperationsControls::isConfigured('response_targets'));
    }

    /** A configured target is read back, in minutes, and only for a declared severity. */
    public function test_a_configured_response_target_is_read_back(): void
    {
        $severity = IncidentSeverity::all()[0];

        config(['platform_operations.response_targets' => [
            $severity => 30,
            'sev_nobody_declared' => 5,
        ]]);

        $this->assertSame(30, PlatformOperationsControls::responseTargetFor($severity));
        $this->assertSame([$severity => 30], PlatformOperationsControls::configuredResponseTargets());

        $this->assertNull(
            PlatformOperationsControls::responseTargetFor('sev_nobody_declared'),
            'a response target was accepted for a severity that does not exist, so an operator '
            . 'would believe a commitment applies to incidents nothing can be filed under'
        );
    }

    /**
     * AND A NONSENSE TARGET IS REFUSED — including ZERO, which is the one that matters.
     *
     * ADDED BECAUSE A MUTATION SURVIVED: dropping `$minutes < 1` passed every case in this file,
     * because none of them configured a target of `0` for a DECLARED severity. Zero reads as
     * "respond immediately", which is not a commitment anybody can keep and is far likelier to be
     * an unset form field that an `empty()` turned into a number — and a commitment arrived at that
     * way is exactly what `J42`'s *"do not invent operational or contractual SLA values"* forbids.
     */
    public function test_a_nonsense_response_target_is_refused(): void
    {
        $severity = IncidentSeverity::all()[0];

        foreach ([0, -1, '30', 30.5, null, '', [], false, true] as $nonsense) {
            config(['platform_operations.response_targets' => [$severity => $nonsense]]);

            $this->assertNull(
                PlatformOperationsControls::responseTargetFor($severity),
                'a nonsense response target was accepted: ' . var_export($nonsense, true)
            );

            $this->assertSame([], PlatformOperationsControls::configuredResponseTargets());
            $this->assertFalse(PlatformOperationsControls::isConfigured('response_targets'));
        }
    }

    /*
     * ---- 4. MERCHANT VISIBILITY ------------------------------------------------------------- */

    /** OPERATOR-ONLY, WHICH IS THE CONSERVATIVE MEMBER OF THE VOCABULARY. */
    public function test_merchant_visibility_ships_at_none(): void
    {
        $this->assertSame(
            PlatformOperationsControls::VISIBILITY_NONE,
            PlatformOperationsControls::merchantVisibility(),
            'platform incidents ship visible to merchants. Publishing an incident is the platform '
            . "telling its customers it is broken, in its own words, permanently -- `J42` preserves "
            . 'the conservative default until that is configured.'
        );

        $this->assertFalse(PlatformOperationsControls::merchantsMaySee());
        $this->assertFalse(PlatformOperationsControls::isConfigured('merchant_visibility'));
    }

    /** AND AN UNRECOGNISED VALUE FALLS BACK TO `none`, NOT TO THE WIDEST SETTING. */
    public function test_an_unrecognised_visibility_falls_back_to_none(): void
    {
        foreach (['everyone', 'public', 'yes', 'true', '1', 'BANNER ', []] as $unrecognised) {
            config(['platform_operations.merchant_visibility' => $unrecognised]);

            $this->assertSame(
                PlatformOperationsControls::VISIBILITY_NONE,
                PlatformOperationsControls::merchantVisibility(),
                'an unrecognised visibility value widened what merchants see: '
                . var_export($unrecognised, true) . '. A typo must never publish an incident.'
            );

            $this->assertFalse(PlatformOperationsControls::merchantsMaySee());
        }
    }

    /** A declared value IS honoured, so the fallback above is not "always none". */
    public function test_a_declared_visibility_is_honoured(): void
    {
        config(['platform_operations.merchant_visibility' => PlatformOperationsControls::VISIBILITY_BANNER]);

        $this->assertSame(
            PlatformOperationsControls::VISIBILITY_BANNER,
            PlatformOperationsControls::merchantVisibility()
        );

        $this->assertTrue(PlatformOperationsControls::merchantsMaySee());
        $this->assertTrue(PlatformOperationsControls::isConfigured('merchant_visibility'));
    }

    /*
     * ---- 5. RETENTION ----------------------------------------------------------------------- */

    /** KEPT FOR EVER, WHICH IS TODAY'S BEHAVIOUR AND THE CONSERVATIVE ONE. */
    public function test_retention_ships_as_for_ever(): void
    {
        $subjects = PlatformOperationsControls::retentionSubjects();

        $this->assertNotSame([], $subjects, 'premise: nothing has a retention setting, so the loop is empty');

        foreach ($subjects as $subject) {
            $this->assertNull(
                PlatformOperationsControls::retentionDays($subject),
                "[{$subject}] ships with a retention period. Deleting an operational history is "
                . 'irreversible and `J42` preserves the conservative default until configured.'
            );

            $this->assertTrue(PlatformOperationsControls::retainsForEver($subject));
        }

        $this->assertFalse(PlatformOperationsControls::isConfigured('retention'));
    }

    /** A configured period is read back, and zero or negative is refused rather than read as "delete everything". */
    public function test_a_configured_retention_period_is_read_back_and_nonsense_is_refused(): void
    {
        $subject = PlatformOperationsControls::retentionSubjects()[0];

        config(['platform_operations.retention' => [$subject => 365]]);

        $this->assertSame(365, PlatformOperationsControls::retentionDays($subject));
        $this->assertFalse(PlatformOperationsControls::retainsForEver($subject));
        $this->assertTrue(PlatformOperationsControls::isConfigured('retention'));

        foreach ([0, -1, 'forever', '', [], false] as $nonsense) {
            config(['platform_operations.retention' => [$subject => $nonsense]]);

            $this->assertNull(
                PlatformOperationsControls::retentionDays($subject),
                'a nonsense retention period was accepted: ' . var_export($nonsense, true)
                . '. Zero days in particular would read as "delete the whole history", which is '
                . 'irreversible.'
            );

            $this->assertTrue(PlatformOperationsControls::retainsForEver($subject));
        }
    }

    /**
     * A RETENTION PERIOD FOR A SUBJECT NOTHING STORES IS REFUSED.
     *
     * ADDED BECAUSE A MUTATION SURVIVED: deleting the subject gate passed every case, because none
     * of them asked about an unknown subject. It is the same hazard as an unknown figure's
     * threshold, one step more dangerous: an operator who sets `audit_logs` where the subject is
     * `incident_events` would read the setting as accepted and believe a retention policy applies
     * to a history that nothing is reading a period for.
     */
    public function test_a_retention_period_for_an_unknown_subject_is_refused(): void
    {
        config(['platform_operations.retention' => ['a_table_nothing_stores' => 30]]);

        $this->assertNull(
            PlatformOperationsControls::retentionDays('a_table_nothing_stores'),
            'a retention period was accepted for a subject this platform does not keep'
        );

        $this->assertTrue(PlatformOperationsControls::retainsForEver('a_table_nothing_stores'));

        $this->assertFalse(
            PlatformOperationsControls::isConfigured('retention'),
            'the retention control reads as configured on the strength of a subject nothing stores'
        );
    }

    /*
     * =============================================================================================
     * THE ABSENCES, RATCHETED
     * =============================================================================================
     */

    /**
     * NOTHING HERE DELETES AND NOTHING HERE SENDS.
     *
     * `J42` asked for *retention controls*, not a retention job, and the difference is irreversible:
     * the incident audit trail has no update or delete path on purpose. A configured period is read
     * and reportable; the deletion itself is a destructive operation on an audit trail and is a
     * separate authorisation.
     *
     * Keyed on the SAFE SET — this file's permitted imports — rather than on a list of dangerous
     * spellings, which the project skill records as always short by the one nobody thought of: a
     * mailer resolved through the container, a facade alias and a global helper all evade such a
     * list, and so does a model reached by `app(...)`.
     */
    public function test_the_controls_reader_neither_sends_nor_deletes(): void
    {
        $source = $this->sourceWithoutComments('app/Support/Operations/PlatformOperationsControls.php');

        $permitted = [
            'App\Support\Operations\IncidentSeverity',
        ];

        preg_match_all('/^use\s+([^;\s]+)\s*;/m', $source, $matches);

        $imported = $matches[1] ?? [];

        $this->assertSame(
            [],
            array_values(array_diff($imported, $permitted)),
            '`PlatformOperationsControls` imports something outside its declared set. It READS five '
            . 'controls and must neither deliver nor delete: `D2` keeps outbound delivery disabled '
            . 'until approved configuration exists, and `J42` asked for retention controls rather '
            . 'than a retention job -- deleting an audit trail is irreversible and is a separate '
            . 'authorisation. If a new import is genuinely needed, add it here and say why.'
        );
    }

    /**
     * AND THE SHIPPED CONFIGURATION FILE CONTAINS NO OPERATIONAL VALUE.
     *
     * The same property `IncidentStateMachineTest` asserts of the policy file, moved to where the
     * values would now live. A digit in this file's code is, by construction, either a threshold, a
     * response target or a retention period — there is nothing else in it — so "no digits" admits
     * every question and refuses every answer to it.
     *
     * COMMENT-STRIPPED AND LOAD-BEARING: that file discusses the values at length precisely because
     * it has none, and `CLAUDE.md` records eight occasions on which a census was satisfied or broken
     * by prose about the thing it measures.
     */
    public function test_the_shipped_configuration_declares_no_operational_value(): void
    {
        $code = $this->sourceWithoutComments('config/platform_operations.php');

        $this->assertStringContainsString(
            'thresholds',
            $code,
            'the configuration no longer has a place to record a threshold at all'
        );

        $digits = [];

        foreach (explode("\n", $code) as $number => $line) {
            if (preg_match('/\d/', $line) === 1) {
                $digits[] = ($number + 1) . ': ' . trim($line);
            }
        }

        $this->assertSame([], $digits, sprintf(
            "config/platform_operations.php contains a numeric literal:\n  %s\nEvery value in this "
            . 'file is a threshold, a response target or a retention period, and `J42` forbids '
            . 'inventing any of them. If one has now been chosen, it was chosen by the owner and '
            . 'this assertion is the place that records it.',
            implode("\n  ", $digits)
        ));
    }
}
