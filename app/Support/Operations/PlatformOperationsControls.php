<?php

namespace App\Support\Operations;

/**
 * `J42` / `OPS-003` — THE FIVE OPERATIONAL CONTROLS, READ. NOT THE FIVE ANSWERS.
 * =================================================================================================
 *
 * The owner's ruling, verbatim:
 *
 *   > "Implement configurable thresholds, recipients, response targets, merchant visibility and
 *   > retention controls. **Do not invent operational or contractual SLA values. Preserve
 *   > conservative defaults until configured.**"
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT `J42` ANSWERED, WHICH IS NOT THE FIVE QUESTIONS
 * -------------------------------------------------------------------------------------------------
 *
 * {@see PlatformIncidentPolicy::openDecisions()} names five questions. `J42` answered **none of
 * them**. It answered a different one: *where does each answer go when it is taken?* So the five
 * stay open, the register still names all five, and `config/platform_operations.php` ships every
 * value `null`, `[]` or the most conservative member of a closed vocabulary.
 *
 * Reading this the other way round would have been the failure mode, and the ruling's own second
 * sentence forecloses it: a shipped threshold or response target would be the opposite of
 * compliance, however much it would look like finished work.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A READER AND NOT `config()` AT EACH CALL SITE
 * -------------------------------------------------------------------------------------------------
 *
 * Because every one of these five has a reading that is wrong in a dangerous direction, and a bare
 * `config()` at a call site takes whichever one the caller happened to write:
 *
 *   - a **threshold** for a figure nobody measures reads as "that figure is watched";
 *   - a **recipient** that is not an address reads as somebody who will be told;
 *   - a **response target** on an undeclared severity reads as a commitment that applies;
 *   - an unrecognised **visibility** value must narrow to `none`, never widen — a typo must not be
 *     able to publish an incident to merchants;
 *   - a **retention** of `0` must not read as "delete the whole history", which is irreversible,
 *     and `null` and `0` are different instructions that an `empty()` collapses.
 *
 * Each of those is refused here, in one place, with a test for each refusal. The conservative
 * direction is the same in all five: an unreadable setting is an UNSET setting.
 *
 * -------------------------------------------------------------------------------------------------
 * IT DOES NOT DELIVER AND IT DOES NOT DELETE
 * -------------------------------------------------------------------------------------------------
 *
 * `D2`: *"Keep outbound delivery disabled until approved configuration exists."* There is no
 * transport in this feature, and {@see self::deliveryIsWired()} is a hard-coded `false` for the same
 * reason {@see PlatformIncidentPolicy::isAlertingConfigured()} is: it is a tripwire on the CODE
 * change that wires a transport. A version reading configuration would flip silently in whichever
 * environment set a key, while three operator screens went on saying nothing alerts anybody.
 *
 * AND `J42` ASKED FOR RETENTION **CONTROLS**, NOT A RETENTION JOB. A configured period is read and
 * reportable; the sweep that would act on it deletes an audit trail that has no delete path on
 * purpose, and that is a separate authorisation. `PlatformOperationsControlsTest::test_the_controls_reader_neither_sends_nor_deletes`
 * enumerates this file's permitted imports as a SAFE set and fails on anything else — a list of
 * dangerous spellings would be evaded by a mailer resolved through the container, a facade alias, a
 * global helper or a model reached by `app(...)`.
 *
 * @see PlatformIncidentPolicy  the five questions, and why guessing each one is expensive
 */
final class PlatformOperationsControls
{
    /**
     * The five `J42` names, in the ruling's own order.
     *
     * The same five keys as {@see PlatformIncidentPolicy::openDecisions()}, and
     * `PlatformOperationsControlsTest::test_every_open_decision_has_a_control_and_a_configuration_key`
     * asserts the two sets are equal — a question with no key cannot be answered, and a key with no
     * question was invented.
     */
    public const CONTROLS = [
        'thresholds',
        'recipients',
        'response_targets',
        'merchant_visibility',
        'retention',
    ];

    /**
     * The figures a threshold MAY be set for.
     *
     * TAKEN FROM THE REGISTERED QUESTION ITSELF, which asks about *"queue depth, oldest waiting
     * job, failed jobs per hour, disk used, database connections in use"*. So naming them invents
     * nothing: each is already measured, already on an operator screen, and already carries its
     * source and its period. A VOCABULARY IS NOT A SET OF VALUES — this list says which questions
     * may be answered, and every answer is absent.
     */
    public const THRESHOLD_FIGURES = [
        'queue_depth',
        'oldest_pending_job',
        'failed_jobs_per_hour',
        'disk_used_percent',
        'database_connections_in_use',
    ];

    /** What a retention period may be set for. The registered question says "an incident and its audit trail". */
    public const RETENTION_SUBJECTS = [
        'incidents',
        'incident_events',
    ];

    /** Operator-only. The conservative member, and what ships. */
    public const VISIBILITY_NONE = 'none';

    /** A banner in the merchant panel while an incident is open. */
    public const VISIBILITY_BANNER = 'banner';

    /** A published status page. The widest, and the one that is permanent and public. */
    public const VISIBILITY_STATUS_PAGE = 'status_page';

    /** Closed, and an unrecognised value narrows to the first member rather than widening. */
    public const VISIBILITIES = [
        self::VISIBILITY_NONE,
        self::VISIBILITY_BANNER,
        self::VISIBILITY_STATUS_PAGE,
    ];

    private function __construct()
    {
    }

    /** Where one control's answer is recorded. One place, so a screen and a document cite the same key. */
    public static function configurationKeyFor(string $control): string
    {
        return 'platform_operations.' . $control;
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * 1. THRESHOLDS
     * ---------------------------------------------------------------------------------------------
     */

    /** @return list<string> */
    public static function thresholdFigures(): array
    {
        return self::THRESHOLD_FIGURES;
    }

    /**
     * The key a paired threshold entry records its line under.
     *
     * TWO FORMS, AND THE BARE NUMBER IS STILL THE CONSERVATIVE ONE. An entry may be a plain number
     * — *watch this figure and show it* — or `['value' => n, 'severity' => s]`, which additionally
     * says what kind of incident a breach is. Both halves of that pair are the owner's answer to
     * one question, which is why they live in one entry rather than in a sixth control: `J42` names
     * five and the register names the same five, and a key with no question was invented.
     */
    public const THRESHOLD_VALUE_KEY = 'value';

    /** The key a paired threshold entry records the severity of its breach under. */
    public const THRESHOLD_SEVERITY_KEY = 'severity';

    /**
     * The threshold for one figure, or null when none is set.
     *
     * NULL FOR AN UNKNOWN FIGURE, not for an unset one only: a caller asking about a figure this
     * platform does not measure is asking a question with no answer, and answering it would let a
     * mistyped key read as a watched figure.
     *
     * A value is a threshold only if it is numeric and not negative. A negative threshold on any of
     * the five figures is unsatisfiable or always satisfied, and either way it is a typo rather than
     * a decision; the conservative reading of a typo is UNSET.
     *
     * AN ENTRY WITH NO LINE IN IT IS NOT A THRESHOLD, which is what keeps `[]` refused in both
     * forms: the empty array carries no {@see self::THRESHOLD_VALUE_KEY}, so it is read exactly as
     * a missing key is.
     */
    public static function thresholdFor(string $figure): ?float
    {
        $value = self::thresholdEntryValue($figure);

        if (! is_int($value) && ! is_float($value)) {
            return null;
        }

        return $value < 0 ? null : (float) $value;
    }

    /**
     * THE SEVERITY A BREACH OF THIS FIGURE OPENS AN INCIDENT AT, or null — which means NO INCIDENT.
     *
     * The second half of the thresholds answer, and the half that decides whether
     * {@see \App\Services\OperationalThresholdWatch} may write anything at all. Null is the shipped
     * answer and the conservative one: `IncidentSeverity` deliberately attaches no default to
     * anything, so choosing one here on an owner's behalf would be inventing the operations policy
     * that `J42`'s second sentence declines to invent.
     *
     * THREE REFUSALS, EACH IN THE DIRECTION THAT REFUSES:
     *
     *   - an undeclared severity is not a severity — a typo must not file incidents under a word no
     *     screen can render — while the LINE it sits beside survives, because refusing to watch a
     *     figure over a typo in a different field would be a wider failure than ignoring the typo;
     *   - a severity on an entry whose line is unusable is refused too, or a figure nothing watches
     *     could still open incidents;
     *   - a severity for a figure this platform does not measure is refused with the figure.
     */
    public static function incidentSeverityFor(string $figure): ?string
    {
        if (self::thresholdFor($figure) === null) {
            return null;
        }

        $entry = self::thresholdEntry($figure);

        if (! is_array($entry) || ! array_key_exists(self::THRESHOLD_SEVERITY_KEY, $entry)) {
            return null;
        }

        $severity = $entry[self::THRESHOLD_SEVERITY_KEY];

        if (! is_string($severity) || ! IncidentSeverity::exists($severity)) {
            return null;
        }

        return $severity;
    }

    /** One figure's configured entry, in whichever of the two forms it was written. */
    private static function thresholdEntry(string $figure): mixed
    {
        if (! in_array($figure, self::THRESHOLD_FIGURES, true)) {
            return null;
        }

        $configured = config('platform_operations.thresholds');

        if (! is_array($configured) || ! array_key_exists($figure, $configured)) {
            return null;
        }

        return $configured[$figure];
    }

    /** The line out of either form, untyped — {@see self::thresholdFor()} decides whether it is one. */
    private static function thresholdEntryValue(string $figure): mixed
    {
        $entry = self::thresholdEntry($figure);

        if (is_array($entry)) {
            return array_key_exists(self::THRESHOLD_VALUE_KEY, $entry)
                ? $entry[self::THRESHOLD_VALUE_KEY]
                : null;
        }

        return $entry;
    }

    /**
     * THE FIGURES THAT CAN REALLY MAKE THE PLATFORM OPEN AN INCIDENT: both halves answered.
     *
     * A SEPARATE QUESTION FROM "IS A THRESHOLD CONFIGURED", AND KEEPING THEM SEPARATE IS THE WHOLE
     * POINT. A line with no severity beside it is watched, compared and shown, and files nothing —
     * so a surface keyed on {@see self::isConfigured()} would start telling an operator that the
     * platform opens its own incidents while it still could not open one. Two operator screens say
     * in words that nothing opens an incident by itself, and this is the one reader both of their
     * sentences branch on.
     *
     * @return list<string>
     */
    public static function figuresThatCanOpenAnIncident(): array
    {
        return array_values(array_filter(
            self::THRESHOLD_FIGURES,
            static fn (string $figure): bool => self::incidentSeverityFor($figure) !== null
        ));
    }

    /** Can anything at all? A BOOLEAN AND NEVER A COUNT — a count in a sentence puts a digit in a notice. */
    public static function anythingCanOpenAnIncident(): bool
    {
        return self::figuresThatCanOpenAnIncident() !== [];
    }

    /**
     * Only the thresholds that are really set, for a figure that is really measured.
     *
     * @return array<string, float>
     */
    public static function configuredThresholds(): array
    {
        $set = [];

        foreach (self::THRESHOLD_FIGURES as $figure) {
            $threshold = self::thresholdFor($figure);

            if ($threshold !== null) {
                $set[$figure] = $threshold;
            }
        }

        return $set;
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * 2. RECIPIENTS
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * Who would be told, if anything delivered. NOTHING DELIVERS — see {@see self::deliveryIsWired()}.
     *
     * A value that is not an e-mail address is dropped rather than kept. A recipient list is read by
     * a human deciding whether delivery is configured, and a line in it that could never receive
     * anything makes that answer wrong.
     *
     * `filter_var` AND NOT A REGEX, and note what it does NOT settle: the project skill records that
     * `"<img src=x onerror=1>"@example.com` passes `email`, `email:rfc` and `email:rfc,dns`. That is
     * an escaping question at the point of PRINT, not a validity question here, and every surface
     * that shows these prints through Blade's `{{ }}`.
     *
     * @return list<string>
     */
    public static function recipients(): array
    {
        $configured = config('platform_operations.recipients');

        if (! is_array($configured)) {
            return [];
        }

        $recipients = [];

        foreach ($configured as $candidate) {
            if (! is_string($candidate)) {
                continue;
            }

            $address = trim($candidate);

            if ($address !== '' && filter_var($address, FILTER_VALIDATE_EMAIL) !== false) {
                $recipients[] = $address;
            }
        }

        return array_values(array_unique($recipients));
    }

    /** Which channel would carry it, or null. A free string: naming a closed set would imply one is built. */
    public static function deliveryChannel(): ?string
    {
        $channel = config('platform_operations.delivery_channel');

        if (! is_string($channel) || trim($channel) === '') {
            return null;
        }

        return trim($channel);
    }

    /**
     * WHETHER ANYTHING ACTUALLY DELIVERS. Hard-coded, and the hard coding is the point.
     *
     * `D2`: *"Keep outbound delivery disabled until approved configuration exists."* Configuring a
     * recipient and a channel is not a transport, and there is no transport: this method answers
     * `false` because it is false, and it changes in the same commit as the sender, alongside
     * {@see PlatformIncidentPolicy::isAlertingConfigured()} and the sentences on three screens.
     *
     * A VERSION READING CONFIGURATION WOULD BE THE DEFECT. It would answer "whatever is configured"
     * — flipping silently in whichever environment set a key — while nothing had been built to send
     * and three operator screens went on saying nothing alerts anybody.
     */
    public static function deliveryIsWired(): bool
    {
        return false;
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * 3. RESPONSE TARGETS
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * The response target for one severity, in minutes, or null.
     *
     * NULL FOR AN UNDECLARED SEVERITY, for the reason an unknown figure's threshold is null: a
     * commitment recorded against a severity nothing can be filed under reads as a commitment that
     * applies.
     *
     * A target must be a positive whole number of minutes. Zero is "immediately", which is not a
     * commitment anybody can keep and is far more likely to be an unset field read through an
     * `empty()`.
     */
    public static function responseTargetFor(string $severity): ?int
    {
        if (! IncidentSeverity::exists($severity)) {
            return null;
        }

        $configured = config('platform_operations.response_targets');

        if (! is_array($configured) || ! array_key_exists($severity, $configured)) {
            return null;
        }

        $minutes = $configured[$severity];

        if (! is_int($minutes) || $minutes < 1) {
            return null;
        }

        return $minutes;
    }

    /** @return array<string, int> */
    public static function configuredResponseTargets(): array
    {
        $set = [];

        foreach (IncidentSeverity::all() as $severity) {
            $target = self::responseTargetFor($severity);

            if ($target !== null) {
                $set[$severity] = $target;
            }
        }

        return $set;
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * 4. MERCHANT VISIBILITY
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * What a merchant may see of a platform incident. `none` unless a declared value says otherwise.
     *
     * AN UNRECOGNISED VALUE NARROWS, NEVER WIDENS, and that direction is the whole of the method.
     * Publishing an incident is the platform telling its customers it is broken, in its own words,
     * permanently; a typo, a stray truthy string or a value from a newer branch must not be able to
     * do it. So the answer is a member of {@see self::VISIBILITIES} or it is `none`.
     */
    public static function merchantVisibility(): string
    {
        $configured = config('platform_operations.merchant_visibility');

        if (! is_string($configured)) {
            return self::VISIBILITY_NONE;
        }

        return in_array($configured, self::VISIBILITIES, true)
            ? $configured
            : self::VISIBILITY_NONE;
    }

    /**
     * Does a merchant see anything at all? The one place that question is answered.
     *
     * NOTHING MERCHANT-FACING IS BUILT, so this gates nothing today. It exists so that the day the
     * decision is taken there is one reader rather than a condition spread across screens — which is
     * the drift `PlatformIncidentPolicy::noAlertingNotice()` was created to stop after the same
     * sentence turned out to exist in two copies.
     */
    public static function merchantsMaySee(): bool
    {
        return self::merchantVisibility() !== self::VISIBILITY_NONE;
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * 5. RETENTION
     * ---------------------------------------------------------------------------------------------
     */

    /** @return list<string> */
    public static function retentionSubjects(): array
    {
        return self::RETENTION_SUBJECTS;
    }

    /**
     * How many days one subject is kept, or null for FOR EVER — which is what ships and what happens.
     *
     * ZERO IS REFUSED AND IS THE READING THAT MATTERS. "Keep for zero days" is "delete the whole
     * history", which is irreversible, and it is far likelier to be an unset form field than a
     * decision. `null` and `0` are different instructions and an `empty()` anywhere in the chain
     * collapses them, so the test is `is_int` and `>= 1`.
     *
     * NOTHING ACTS ON THIS. `J42` asked for retention controls, not a retention job; the sweep that
     * would delete is a destructive operation on an audit trail with no delete path, and is a
     * separate authorisation.
     */
    public static function retentionDays(string $subject): ?int
    {
        if (! in_array($subject, self::RETENTION_SUBJECTS, true)) {
            return null;
        }

        $configured = config('platform_operations.retention');

        if (! is_array($configured) || ! array_key_exists($subject, $configured)) {
            return null;
        }

        $days = $configured[$subject];

        if (! is_int($days) || $days < 1) {
            return null;
        }

        return $days;
    }

    /** True when nothing will ever be removed, which is the shipped answer for every subject. */
    public static function retainsForEver(string $subject): bool
    {
        return self::retentionDays($subject) === null;
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * THE HONEST SUMMARY — what the screens read
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * Has this control been answered? One question per control, and each in the control's own terms.
     *
     * `merchant_visibility` IS THE ODD ONE AND IS WORTH READING. Its shipped value is a real string
     * (`none`) rather than null, so "is it set" cannot be "is it non-empty" — that would report the
     * conservative default as a decision somebody took. It counts as configured only when it names
     * something OTHER than `none`, which is exactly when the answer changes what the product does.
     */
    public static function isConfigured(string $control): bool
    {
        return match ($control) {
            'thresholds' => self::configuredThresholds() !== [],
            'recipients' => self::recipients() !== [],
            'response_targets' => self::configuredResponseTargets() !== [],
            'merchant_visibility' => self::merchantsMaySee(),
            'retention' => array_filter(
                array_map(static fn (string $s): ?int => self::retentionDays($s), self::RETENTION_SUBJECTS),
                static fn (?int $days): bool => $days !== null
            ) !== [],
            default => false,
        };
    }

    /** @return list<string> */
    public static function configuredControls(): array
    {
        return array_values(array_filter(self::CONTROLS, static fn (string $c): bool => self::isConfigured($c)));
    }

    /** @return list<string> */
    public static function unconfiguredControls(): array
    {
        return array_values(array_filter(self::CONTROLS, static fn (string $c): bool => ! self::isConfigured($c)));
    }
}
