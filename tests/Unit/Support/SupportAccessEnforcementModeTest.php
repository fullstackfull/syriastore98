<?php

namespace Tests\Unit\Support;

use App\Support\SupportAccess\SupportAccessAudit;
use App\Support\SupportAccess\SupportAccessEnforcement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * THE FOUR-STATE ENFORCEMENT DECISION, STATE BY STATE.
 * =================================================================================================
 *
 * `SUPPORT-004` (b). `SupportAccessEnforcementReadinessTest` drives the real door and is the
 * authority on what the door does; this file pins the predicate underneath it, because the door
 * cannot reach every case. Two it cannot reach at all:
 *
 *   • an UNREADABLE `enforcement_starts_at` — a typo in an operator's env file, whose handling is a
 *     judgement (it makes the mechanism not-ready rather than either enforcing at once or standing
 *     enforcement silently down), and a judgement with no test is an accident waiting to be
 *     "tidied";
 *   • `null` meaning ENFORCE NOW rather than "enforcement off", which is the semantic that keeps a
 *     missing config key from being a silent bypass, and which no door test distinguishes from the
 *     ordinary enforcing case.
 *
 * THE SCHEMA IS PRESENT IN EVERY CASE HERE, AND `RefreshDatabase` IS WHY — IT IS NOT DECORATION.
 * Plain `Tests\TestCase` does **not** migrate, so `isReady()` reads FALSE and every mode below
 * reads `NOT_READY`. Measured: without the trait all nine cases failed on the premise assertion in
 * `setUp()`, and the three that expect an admitting mode would otherwise have passed for the
 * opposite reason — a grace window "admitting" because the mechanism was not deployed at all. That
 * premise assertion is the only thing standing between this file and a green run proving nothing,
 * which is CLAUDE.md's rule that a test may pass for the wrong reason, arriving in a test written
 * about exactly that hazard.
 */
class SupportAccessEnforcementModeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('support_access.enforcement_starts_at', null);

        $this->assertTrue(
            SupportAccessEnforcement::isReady(),
            'PREMISE: the support access schema is absent in this test case, so every mode below '
            . 'would read NOT_READY and the file would assert nothing it claims to.'
        );
    }

    public function test_the_shipped_default_is_the_measuring_mode(): void
    {
        config()->set('support_access.enforce', false);

        $this->assertSame(SupportAccessEnforcement::MEASURING, SupportAccessEnforcement::mode());
        $this->assertFalse(
            SupportAccessEnforcement::refuses(),
            'the shipped default refuses support logins. SUPPORT-004 (d) promises this mode admits '
            . 'the access and counts the gap.'
        );
    }

    public function test_enforcement_on_with_no_window_enforces_immediately(): void
    {
        config()->set('support_access.enforce', true);
        config()->set('support_access.enforcement_starts_at', null);

        $this->assertSame(SupportAccessEnforcement::ENFORCING, SupportAccessEnforcement::mode());
        $this->assertTrue(
            SupportAccessEnforcement::refuses(),
            'an UNSET grace window stood enforcement down. null must mean "no window, enforce now" '
            . 'and never "enforcement off": a config key whose absence quietly disables a security '
            . 'control is the failure mode this mechanism is written against, and the one a zero '
            . 'approver requirement already refuses.'
        );
    }

    public function test_a_future_window_admits_and_a_past_one_refuses(): void
    {
        config()->set('support_access.enforce', true);

        config()->set('support_access.enforcement_starts_at', now()->addDay()->toIso8601String());
        $this->assertSame(SupportAccessEnforcement::GRACE, SupportAccessEnforcement::mode());
        $this->assertFalse(SupportAccessEnforcement::refuses());

        config()->set('support_access.enforcement_starts_at', now()->subSecond()->toIso8601String());
        $this->assertSame(
            SupportAccessEnforcement::ENFORCING,
            SupportAccessEnforcement::mode(),
            'the grace window never closes, so enforcement is permanently off by configuration and '
            . 'the window is a way of never enforcing rather than a way of starting to.'
        );
        $this->assertTrue(SupportAccessEnforcement::refuses());
    }

    /** The boundary, pinned: at the instant itself enforcement is live, not still in grace. */
    public function test_the_window_is_closed_at_the_configured_instant(): void
    {
        config()->set('support_access.enforce', true);

        Carbon::setTestNow('2027-03-01T12:00:00+00:00');
        config()->set('support_access.enforcement_starts_at', '2027-03-01T12:00:00+00:00');

        $this->assertSame(
            SupportAccessEnforcement::ENFORCING,
            SupportAccessEnforcement::mode(),
            'the configured instant is the moment enforcement BEGINS, so it must not still be '
            . 'inside the grace window'
        );

        Carbon::setTestNow();
    }

    /**
     * A GRACE WINDOW DOES NOT MATTER WHILE `enforce` IS FALSE, and must not read as enforcement.
     *
     * An owner who sets the date and forgets the flag has not switched enforcement on, and the mode
     * must say `MEASURING` so `support:access-arm` reports the truth rather than a window that
     * governs nothing.
     */
    public function test_a_window_without_the_flag_is_still_only_measuring(): void
    {
        config()->set('support_access.enforce', false);
        config()->set('support_access.enforcement_starts_at', now()->addDay()->toIso8601String());

        $this->assertSame(SupportAccessEnforcement::MEASURING, SupportAccessEnforcement::mode());
    }

    // =============================================================================================
    //  AN UNREADABLE WINDOW — the case no door test can reach
    // =============================================================================================

    /**
     * A TYPO IN THE TIMESTAMP MAKES THE MECHANISM NOT-READY, AND THAT IS A DELIBERATE CHOICE.
     *
     * The two alternatives are both worse. Treating garbage as "no window" enforces at once, so a
     * mistyped date locks every support agent out of every merchant. Treating it as "window
     * forever" stands a security control down with nothing in the trail to say so. Unreadable is
     * the honest third answer: enforcement whose start cannot be determined cannot be honoured, so
     * support keeps working AND the trail records `support_access_enforcement_not_ready`.
     */
    public function test_an_unreadable_window_makes_the_mechanism_not_ready(): void
    {
        config()->set('support_access.enforce', true);
        config()->set('support_access.enforcement_starts_at', 'next tuesday-ish, after lunch');

        $this->assertFalse(SupportAccessEnforcement::isReady());
        $this->assertSame(SupportAccessEnforcement::NOT_READY, SupportAccessEnforcement::mode());
        $this->assertFalse(
            SupportAccessEnforcement::refuses(),
            'a mistyped timestamp refused every support login on the platform'
        );
        $this->assertSame(
            'unreadable_enforcement_starts_at',
            SupportAccessEnforcement::notReadyReason(),
            'the reason did not name the timestamp, so whoever reads the trail is sent to run a '
            . 'migration that has already run'
        );
    }

    /**
     * A RELATIVE WINDOW MEANT ENFORCEMENT NEVER STARTED, AND IT READ AS ARMED THE WHOLE TIME.
     *
     * `Carbon::parse('+14 days')` succeeds and resolves against the moment of the call, so the
     * configured "start" moved forward on every request: `graceEndsAt()` was perpetually in the
     * future, `mode()` answered GRACE for ever, `support:access-arm` printed a plausible ISO
     * instant, and every admitted access was counted by the gap report as a legitimate grace
     * admission. An operator who wrote `+14 days` intending a fortnight's grace would have got a
     * security control that never engaged and nothing anywhere saying so.
     *
     * MEASURED FOR ALL FOUR SPELLINGS, which is why the fix is not a list of words: the
     * discriminator resolves the value from two bases twelve years apart and calls it relative if
     * the answers differ. `now` is in the list deliberately -- it resolved to the present instant,
     * so it gave immediate enforcement, which is a different wrong answer from the same cause.
     *
     * THE CLAIM THAT CANNOT BE FAKED is the last one: no window is EVER open from such a value.
     * Asserting only the mode would pass against a parser that resolved `+14 days` once and froze
     * it, which is a different thing from refusing it.
     *
     * FOR THESE FOUR THE CHANGE IS ADMISSION-NEUTRAL -- GRACE admitted and NOT_READY admits, so
     * only the trail gets honest. THAT IS NOT TRUE OF EVERY VALUE THE DISCRIMINATOR NOW CATCHES,
     * and the claim must not be read that far: an ambiguous ABSOLUTE spelling such as `'09:00:00'`
     * used to have today's date filled in, which after 09:00 is a past instant -- so the mode was
     * ENFORCING and an ungranted access was REFUSED, where it is now NOT_READY and ADMITTED. The
     * reasoning for accepting that one is in `SupportAccessEnforcement::parseConfiguredStart()`'s
     * docblock, and the posture itself is owner question 1d, not a decision taken here.
     */
    public function test_a_relative_window_opens_no_grace_and_is_named_as_such(): void
    {
        foreach (['+14 days', 'tomorrow', 'next monday', 'now'] as $relative) {
            config()->set('support_access.enforce', true);
            config()->set('support_access.enforcement_starts_at', $relative);

            $this->assertNull(SupportAccessEnforcement::graceEndsAt(), sprintf(
                '`%s` opened a grace window. Resolved against the time of the call it moves on '
                . 'every request, so the window never closes and enforcement never begins while '
                . 'the mode reads GRACE and the arm command prints an instant.',
                $relative
            ));

            $this->assertSame(SupportAccessEnforcement::NOT_READY, SupportAccessEnforcement::mode(),
                sprintf('`%s` resolved to a mode other than NOT_READY. A value that means a '
                    . 'different instant on every request cannot be honoured; it must not be read '
                    . 'as "no window" either, because that enforces immediately from a value '
                    . 'written to ask for a delay.', $relative));

            $this->assertFalse(SupportAccessEnforcement::refuses(),
                sprintf('`%s` refused every support login on the platform.', $relative));

            $this->assertTrue(SupportAccessEnforcement::configuredStartIsRelative(),
                sprintf('`%s` was not recognised as relative.', $relative));

            $this->assertSame('relative_enforcement_starts_at', SupportAccessEnforcement::notReadyReason(),
                sprintf('the trail would send whoever reads it looking for a typo in `%s`, which '
                    . 'has none -- the remedy is to write the date it falls on.', $relative));
        }
    }

    /**
     * AND AN ABSOLUTE INSTANT IS UNTOUCHED, WHICH IS THE HALF THAT MAKES THE ONE ABOVE A FIX
     * RATHER THAN A BLANKET REFUSAL.
     *
     * A bare `09:00:00` is in the relative set for the same measured reason: it resolves against
     * whatever base it is given, so it names a different instant depending on when it is read.
     *
     * `12-20` IS NOT, AND THE REASON IS WORTH THE LINE because it was in this list as a relative
     * value until it was measured: `strtotime('12-20', $base)` answers **false from both bases**,
     * so it is not relative -- it is simply unreadable, and the limb that already existed catches
     * it. The discriminator's job is to separate the values that DO resolve; something it cannot
     * read at all is not its question, and the two reasons the trail gives for them differ
     * accordingly.
     */
    public function test_the_discriminator_separates_an_instant_from_an_expression(): void
    {
        $cases = [
            '2026-12-20 09:00:00' => false,
            '2026-12-20T09:00:00+03:00' => false,
            '2026-01-01' => false,
            '09:00:00' => true,
            '+1 hour' => true,
        ];

        foreach ($cases as $value => $isRelative) {
            config()->set('support_access.enforcement_starts_at', $value);

            $this->assertSame($isRelative, SupportAccessEnforcement::configuredStartIsRelative(),
                sprintf('`%s` was classified as %s.', $value, $isRelative ? 'absolute' : 'relative'));

            $this->assertSame($isRelative, SupportAccessEnforcement::parseConfiguredStart() === null,
                sprintf('`%s`: the parse result disagrees with the classification, so one of the '
                    . 'two reads a different value than the other.', $value));
        }

        /*
         * AND THE THIRD CLASS, which is neither: a value `strtotime()` cannot read from either
         * base. It is unreadable rather than relative, and the trail says so -- the remedy really
         * is to look for a typo.
         */
        config()->set('support_access.enforcement_starts_at', '12-20');

        $this->assertFalse(SupportAccessEnforcement::configuredStartIsRelative(),
            '`12-20` was called relative. It resolves from neither base, so it is unreadable, and '
            . 'naming it relative would send whoever reads the trail to write out a date that was '
            . 'never understood in the first place.');

        $this->assertTrue(SupportAccessEnforcement::configuredStartIsUnreadable(),
            '`12-20` was accepted as a configured start.');

        $this->assertSame('unreadable_enforcement_starts_at', SupportAccessEnforcement::notReadyReason());
    }

    /** An EMPTY string is "unset", not "garbage" — a env line with nothing after the `=`. */
    public function test_an_empty_window_value_is_unset_rather_than_unreadable(): void
    {
        config()->set('support_access.enforce', true);
        config()->set('support_access.enforcement_starts_at', '   ');

        $this->assertTrue(SupportAccessEnforcement::isReady());
        $this->assertSame(SupportAccessEnforcement::ENFORCING, SupportAccessEnforcement::mode());
    }

    // =============================================================================================
    //  THE ACTION NAME PER MODE — what the audit trail is told
    // =============================================================================================

    public function test_each_admitting_mode_has_its_own_action_and_the_refusing_one_has_none(): void
    {
        $this->assertSame(
            SupportAccessAudit::UNGRANTED,
            SupportAccessEnforcement::ungrantedAction(SupportAccessEnforcement::MEASURING)
        );
        $this->assertSame(
            SupportAccessAudit::NOT_READY,
            SupportAccessEnforcement::ungrantedAction(SupportAccessEnforcement::NOT_READY),
            'an access taken while the mechanism could not be honoured is recorded as a missing '
            . 'CONSENT. No consent can exist without the schema, so this inflates the one figure '
            . 'the owner reads to decide whether to enforce.'
        );
        $this->assertSame(
            SupportAccessAudit::GRACE,
            SupportAccessEnforcement::ungrantedAction(SupportAccessEnforcement::GRACE)
        );
        $this->assertNull(
            SupportAccessEnforcement::ungrantedAction(SupportAccessEnforcement::ENFORCING),
            'the REFUSING mode returned an "admitted" action name. A row written from it would '
            . 'claim an access that never happened, and a trail that over-reports is worse than '
            . 'one that is silent because it will be believed.'
        );
    }

    /**
     * AN UNKNOWN MODE ADMITS, SO IT MUST STILL BE RECORDED — found by applying the project's own
     * `tenant-authz-reviewer` checklist to this slice, shape 8.
     *
     * `refuses()` is written as an allowlist of the ONE refusing state, deliberately: a fifth state
     * added later should admit and be caught by these tests, rather than silently refuse every
     * support login on the platform. But `ungrantedAction()` first answered `default => null`,
     * which made that same unknown state admit **with no audit row at all** — the one combination
     * this mechanism must never produce, because `enforce` would read as ON while nothing was
     * governed and nothing said so.
     *
     * The two halves have to agree: whatever admits must also be recorded. So `ENFORCING` alone
     * maps to null, and anything unrecognised is recorded as not-ready — which is the honest
     * description of a mode this code cannot characterise.
     */
    public function test_an_unrecognised_mode_still_produces_an_audit_action(): void
    {
        $unknown = 'a_state_a_later_author_added';

        $this->assertFalse(
            SupportAccessEnforcement::refuses($unknown),
            'PREMISE: an unrecognised mode refuses, so this case is about a refusal and not about '
            . 'a silent admission.'
        );
        $this->assertNotNull(
            SupportAccessEnforcement::ungrantedAction($unknown),
            'an unrecognised enforcement mode ADMITS the access (refuses() is an allowlist of the '
            . 'one refusing state) and produces NO audit row, so enforcement would read as ON '
            . 'while nothing was governed and nothing in the trail said so.'
        );
        $this->assertSame(
            SupportAccessAudit::NOT_READY,
            SupportAccessEnforcement::ungrantedAction($unknown)
        );
    }

    /**
     * Every action name this class hands out is declared in the audit vocabulary.
     *
     * NOT A FORMALITY: `SupportAccessGrantStructureTest::test_every_audit_action_name_fits_the_column`
     * iterates `SupportAccessAudit::actions()` and asserts each fits `audit_logs.action`, which the
     * measured production structure has as `varchar(100)`. A name missing from that list is a name
     * that guard never sees, and a truncated action name makes the trail unsearchable on MySQL —
     * where SQLite's type affinity would hide it.
     */
    public function test_the_new_action_names_are_in_the_declared_vocabulary(): void
    {
        $actions = SupportAccessAudit::actions();

        $this->assertContains(SupportAccessAudit::NOT_READY, $actions);
        $this->assertContains(SupportAccessAudit::GRACE, $actions);
    }
}
