<?php

/*
|--------------------------------------------------------------------------
| OPS-003 — the five operational controls. ALL FIVE SHIP UNSET.
|--------------------------------------------------------------------------
|
| `J42`, answered by the owner on 2026-12-02:
|
|   "Implement configurable thresholds, recipients, response targets,
|    merchant visibility and retention controls. Do not invent operational
|    or contractual SLA values. Preserve conservative defaults until
|    configured."
|
| THIS FILE IS THE PLACE EACH ANSWER GOES. It is not the answers.
| `PlatformIncidentPolicy::openDecisions()` names five questions and `J42`
| answered NONE of them — it answered a different question, namely where
| each answer is recorded when it is taken. So the five stay open, the
| register still names them, and every value below is `null`, an empty
| array, or the most conservative member of a closed vocabulary.
|
| FILLING ONE OF THESE IN WOULD LOOK LIKE FINISHING THE WORK AND WOULD IN
| FACT BE TAKING A DECISION THE OWNER EXPLICITLY DECLINED TO TAKE. The
| ruling's second sentence says so in as many words. A threshold is the
| easiest thing in the world to invent — some percentage of a disk, some
| number of jobs, some number of failures an hour — and the moment one is
| here it is quoted back as the platform's rule, including to merchants.
|
| SO THE FILE IS ASSERTED TO CONTAIN NO NUMERIC LITERAL AT ALL, by
| `PlatformOperationsControlsTest::test_the_shipped_configuration_declares_no_operational_value`,
| over the file with its comments stripped. Every NUMBER here would be a
| threshold, a response target or a retention period, so "no digits" admits
| every question and refuses every answer to it. That is the same property
| `IncidentStateMachineTest` asserts of the policy class, moved to where the
| values would now live.
|
| THE ONE NON-NUMERIC ANSWER IS A SEVERITY, and it is still an answer. A
| threshold entry may be written `['value' => n, 'severity' => s]`, which
| says what KIND of incident a breach is; the digit census cannot see a
| missing severity because a severity is a word, so the refusal that matters
| lives in the reader instead — a threshold with no severity beside it opens
| nothing, deliberately. See the thresholds section below.
|
| AND NOTHING READS THESE TO SEND ANYTHING. `D2`: "Keep outbound delivery
| disabled until approved configuration exists." `PlatformIncidentPolicy::isAlertingConfigured()`
| is a hard-coded `false` and stays one — it is a tripwire on the CODE
| change that wires a transport, not a reading of this file, because a
| config-reading version would flip silently in whichever environment set a
| key while three operator screens went on saying nothing alerts anybody.
| `PlatformOperationsControls::deliveryIsWired()` is the same `false` for
| the same reason, and the reader is held to importing nothing that could
| deliver or delete. OPENING AN INCIDENT IS NOT DELIVERY: it is a record on
| a screen an operator already reads, and nothing leaves the host.
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | 1. Thresholds — at what measured value does a figure become an incident?
    |--------------------------------------------------------------------------
    |
    | Keyed by figure, valued in that figure's own unit. EMPTY.
    |
    | The five figures a threshold may be set for are the five the registered
    | question itself names — queue depth, the oldest waiting job, failed jobs
    | per hour, disk used, database connections in use — so naming them invents
    | nothing: each is already measured, already on an operator screen, and
    | already carries its source and its period. What is missing is the line,
    | and the line is the decision.
    |
    | A key for a figure this platform does not measure is REFUSED rather than
    | kept, because a key nobody reads is worse than a missing one: an operator
    | who mistypes a figure name sees the setting accepted and believes a figure
    | is watched that nothing reads.
    |
    | AN ENTRY TAKES ONE OF TWO FORMS, AND THE BARE NUMBER IS THE CONSERVATIVE
    | ONE:
    |
    |   'disk_used_percent' => <n>
    |       Watch the figure and show it. NOTHING IS FILED AND NOTHING IS SENT.
    |
    |   'disk_used_percent' => ['value' => <n>, 'severity' => 'minor']
    |       The same line, plus what KIND of incident a breach of it is. With
    |       both halves present — and only then — the platform opens a
    |       `platform_incidents` row by itself when the figure reaches the line.
    |
    | THE SECOND HALF IS A SECOND DECISION AND IT IS NOT GUESSED. A line with no
    | severity beside it is a half-answered question, and the conservative
    | reading of a half-answered question is silence: `IncidentSeverity` attaches
    | no default to anything on purpose, so filing a record at a severity nobody
    | chose would be inventing the operations policy `J42`'s second sentence
    | declines to invent. `OperationalThresholdWatchTest::test_a_breach_with_no_configured_severity_opens_no_incident`
    | is where that is written down.
    |
    | AND SETTING EITHER FORM STILL SENDS NOTHING. An opened incident appears on
    | `/platform/incidents`, where an operator already looks; no recipient is
    | read, no channel is resolved and nothing leaves the host (`D2`). Setting a
    | line also changes what the operator screens SAY about themselves — see the
    | controls reader — which is `D2`'s truthful indicators applied to the
    | controls themselves.
    |
    | NOTHING RUNS ON A TIMER. `platform:watch-thresholds` is the only thing that
    | compares these with the running system, and it is on no schedule: how often
    | a platform checks itself is an operations decision, and a tick rate decides
    | how many records a flapping figure produces.
    */
    'thresholds' => [],

    /*
    |--------------------------------------------------------------------------
    | 2. Recipients — who is told, and through what channel?
    |--------------------------------------------------------------------------
    |
    | EMPTY, and `delivery_channel` is null.
    |
    | A recipient list is personal data and a channel is a cost. Mailing an
    | address somebody typed is also an exfiltration path — the same reasoning
    | `analytics_report_schedules` records about its own recipient column, where
    | the address is taken from the authenticated user and is not fillable.
    |
    | CONFIGURING THESE IS NOT AUTHORISATION TO SEND, and the two are kept
    | apart deliberately: there is no transport anywhere in this feature, and
    | `PlatformOperationsControlsTest::test_a_configured_recipient_is_read_back_and_delivery_stays_off`
    | asserts that filling both keys in leaves delivery reading as not wired.
    */
    'recipients' => [],

    'delivery_channel' => null,

    /*
    |--------------------------------------------------------------------------
    | 3. Response targets — does a severity carry a commitment?
    |--------------------------------------------------------------------------
    |
    | Keyed by severity, valued in minutes. EMPTY.
    |
    | THIS IS THE ONE THE OWNER NAMED TWICE. A response time is a promise Store
    | Syria would be making to its merchants, and `IncidentSeverity` deliberately
    | attaches none — its descriptions are word-censused so that nobody can add
    | "respond within fifteen minutes" as a helpful hint. This key is the same
    | refusal one layer out: the place a commitment would be recorded, holding
    | none.
    |
    | A target for a severity that does not exist is refused, for the same
    | reason an unknown figure's threshold is.
    */
    'response_targets' => [],

    /*
    |--------------------------------------------------------------------------
    | 4. Merchant visibility — does a merchant ever see a platform incident?
    |--------------------------------------------------------------------------
    |
    | `none`, which is the conservative member of the vocabulary and is what
    | ships today: the incident record is operator-only.
    |
    | THE VOCABULARY IS CLOSED AND AN UNRECOGNISED VALUE FALLS BACK TO `none`,
    | NEVER TO THE WIDEST SETTING. Publishing an incident is the platform telling
    | its customers it is broken, in its own words, permanently — so a typo must
    | not be able to do it. `merchantsMaySee()` is the one place that question is
    | answered, and it is false here.
    |
    | Widening this is not an engineering change: who may write that text, and
    | whether it is published at all, is a business and a reputational decision.
    | NOTHING MERCHANT-FACING IS BUILT, so configuring this gates nothing today;
    | it exists so that when the decision is taken there is exactly one place
    | that records it rather than a condition spread across screens.
    */
    'merchant_visibility' => 'none',

    /*
    |--------------------------------------------------------------------------
    | 5. Retention — how long is an incident and its audit trail kept?
    |--------------------------------------------------------------------------
    |
    | Keyed by subject, valued in days. BOTH NULL, which means FOR EVER — and
    | for ever is exactly what happens today, so this records a decision that
    | was previously being taken by default.
    |
    | A PERIOD HERE DELETES NOTHING. `J42` asked for retention CONTROLS, not a
    | retention job, and the difference is irreversible: the incident audit trail
    | has no update or delete path on purpose, and deleting an operational
    | history cannot be undone. A configured period is read and reportable; the
    | sweep that would act on it is a destructive operation on an audit trail and
    | is a separate authorisation. The controls reader is held to importing
    | nothing that could delete.
    |
    | ZERO IS REFUSED rather than read as "delete the whole history", which is
    | the reading that would be irreversible, and so is a negative or
    | non-numeric value. Null and zero are different instructions and an
    | `empty()` anywhere in the chain collapses them.
    */
    'retention' => [
        'incidents' => null,
        'incident_events' => null,
    ],

];
