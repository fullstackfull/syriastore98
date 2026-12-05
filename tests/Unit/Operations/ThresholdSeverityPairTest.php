<?php

namespace Tests\Unit\Operations;

use App\Support\Operations\IncidentSeverity;
use App\Support\Operations\PlatformOperationsControls;
use Tests\TestCase;

/**
 * `OPS-003` / `J42` — A THRESHOLD MAY NOW CARRY THE SEVERITY ITS BREACH OPENS AN INCIDENT AT.
 * =================================================================================================
 *
 * WHY THE SEVERITY SITS INSIDE THE THRESHOLD ENTRY AND NOT IN A SIXTH CONTROL. `J42` names five
 * controls and the configuration file's own prose says there are five; a sixth key would make the
 * register, the reader's `CONTROLS` constant and that prose disagree, and
 * `PlatformOperationsControlsTest::test_every_open_decision_has_a_control_and_a_configuration_key`
 * asserts the first two are equal. More importantly the two are ONE answer to ONE question — the
 * registered question is *"at what measured value does each figure become an incident"*, and what
 * kind of incident it becomes is the rest of that sentence. Keeping them together means an owner
 * cannot answer half of it in one place and forget the other half somewhere else.
 *
 * THE BARE NUMBER STILL MEANS WHAT IT MEANT: watch this figure, show it, open nothing. That is not
 * a degraded mode, it is the conservative one — `IncidentSeverity` attaches no default severity to
 * anything, deliberately, so a line with no severity beside it is a half-answered question and the
 * conservative reading of a half-answered question is to do nothing. Both forms are asserted here
 * because a reader who guessed either way would be wrong about what their configuration does.
 */
final class ThresholdSeverityPairTest extends TestCase
{
    private function figure(): string
    {
        return PlatformOperationsControls::thresholdFigures()[0];
    }

    /** The shipped file answers neither, for any figure. */
    public function test_nothing_is_configured_in_either_half(): void
    {
        foreach (PlatformOperationsControls::thresholdFigures() as $figure) {
            $this->assertNull(PlatformOperationsControls::thresholdFor($figure));
            $this->assertNull(PlatformOperationsControls::incidentSeverityFor($figure));
        }
    }

    /** A bare number is a line and nothing more: no severity, so no incident. */
    public function test_a_bare_number_sets_a_line_and_no_severity(): void
    {
        config(['platform_operations.thresholds' => [$this->figure() => 90]]);

        $this->assertSame(90.0, PlatformOperationsControls::thresholdFor($this->figure()));
        $this->assertNull(PlatformOperationsControls::incidentSeverityFor($this->figure()),
            'a bare threshold produced a severity nobody chose');
    }

    /** The paired form answers both, and the line is read the same way it always was. */
    public function test_the_paired_form_answers_both(): void
    {
        config(['platform_operations.thresholds' => [
            $this->figure() => ['value' => 85, 'severity' => IncidentSeverity::MINOR],
        ]]);

        $this->assertSame(85.0, PlatformOperationsControls::thresholdFor($this->figure()));
        $this->assertSame([$this->figure() => 85.0], PlatformOperationsControls::configuredThresholds());
        $this->assertSame(IncidentSeverity::MINOR, PlatformOperationsControls::incidentSeverityFor($this->figure()));
        $this->assertTrue(PlatformOperationsControls::isConfigured('thresholds'));
    }

    /**
     * A SEVERITY OUTSIDE THE VOCABULARY IS NOT A SEVERITY, and the threshold half still stands.
     *
     * The direction matters: refusing the whole entry would silently stop WATCHING a figure because
     * of a typo in a different field, and refusing nothing would file incidents under a severity no
     * screen can render. So the line survives and the severity does not.
     */
    public function test_an_undeclared_severity_is_refused_and_the_line_survives(): void
    {
        config(['platform_operations.thresholds' => [
            $this->figure() => ['value' => 85, 'severity' => 'catastrophic'],
        ]]);

        $this->assertSame(85.0, PlatformOperationsControls::thresholdFor($this->figure()));
        $this->assertNull(PlatformOperationsControls::incidentSeverityFor($this->figure()));
    }

    /** A paired entry with no usable line is no line at all, whatever severity it carries. */
    public function test_a_pair_with_a_nonsense_line_is_refused_entirely(): void
    {
        foreach ([null, '', 'ninety', -1, false, []] as $nonsense) {
            config(['platform_operations.thresholds' => [
                $this->figure() => ['value' => $nonsense, 'severity' => IncidentSeverity::CRITICAL],
            ]]);

            $this->assertNull(PlatformOperationsControls::thresholdFor($this->figure()),
                'a nonsense line was accepted inside a paired entry: ' . var_export($nonsense, true));
            $this->assertNull(PlatformOperationsControls::incidentSeverityFor($this->figure()),
                'a severity was read from an entry whose line is unusable, so a figure nothing '
                . 'watches could still open incidents');
        }
    }

    /** An entry with no `value` key at all is not a threshold, which keeps the empty array refused. */
    public function test_an_entry_with_no_line_key_is_refused(): void
    {
        config(['platform_operations.thresholds' => [
            $this->figure() => ['severity' => IncidentSeverity::CRITICAL],
        ]]);

        $this->assertNull(PlatformOperationsControls::thresholdFor($this->figure()));
        $this->assertNull(PlatformOperationsControls::incidentSeverityFor($this->figure()));
    }

    /** A severity on a figure this platform does not measure is refused with the figure. */
    public function test_a_severity_for_an_unknown_figure_is_refused(): void
    {
        config(['platform_operations.thresholds' => [
            'a_figure_nobody_measures' => ['value' => 1, 'severity' => IncidentSeverity::CRITICAL],
        ]]);

        $this->assertNull(PlatformOperationsControls::incidentSeverityFor('a_figure_nobody_measures'));
        $this->assertSame([], PlatformOperationsControls::configuredThresholds());
    }
}
