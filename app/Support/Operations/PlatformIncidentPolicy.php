<?php

namespace App\Support\Operations;

/**
 * OPS-003's OTHER HALF: THE ALERTING POLICY, WHICH NOBODY HAS DECIDED, STATED AS CODE.
 * =================================================================================================
 *
 * "إدارة الحوادث والتنبيهات والتشخيص" — incident, ALERT and diagnostics management. The incident
 * record is built (`PlatformIncidentLog`, `IncidentState`, `/platform/incidents`) and the
 * diagnostics are measured (`SaasPlatformResources`, `SaasPlatformOperations`).
 *
 * THE ALERT LIMB IS NOW PART-BUILT, AND THE PART THAT IS MISSING IS THE PART THIS CLASS IS ABOUT.
 * `App\Support\Operations\OperationalThresholdEvaluation` reads each configured figure and compares
 * it with its line, and `App\Services\OperationalThresholdWatch` opens an incident for a figure past
 * one. Both are inert as shipped, because both inputs they need are answers to the questions below
 * and `config/platform_operations.php` holds none of them.
 *
 * WHAT IS STILL ABSENT IS NOTIFICATION — telling a human — and that is a ruling and not an
 * omission: `D2` keeps outbound delivery disabled until approved configuration exists, and
 * `openDecisions()['recipients']` is the question that would have to be answered first. So this
 * class remains the reason the alert limb is incomplete, written down where an engineer looking for
 * it will find it rather than only in a document that may not be read.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * WHY A CLASS AND NOT A COMMENT
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * Three reasons, and the third is the one that decides it:
 *
 *   1. The operator screens SAY on their face that nothing alerts anyone. That sentence has to stay
 *      true, and the only way to keep a sentence true is to make something fail when it stops being
 *      so. `PlatformIncidentPolicyNoticeTest` asserts in both directions that the notice says no
 *      threshold is applied while none is, and stops saying it the moment one is configured — so the day somebody wires an alert, the test that says
 *      "this platform alerts nobody" goes red and the sentence gets changed with the code.
 *
 *   2. The questions are specific, and a specific unanswered question is worth far more than "needs
 *      a decision". They are below, each with what it would take to answer it and what it would
 *      cost to answer it wrongly.
 *
 *   3. THE DEFAULT THAT WOULD OTHERWISE GET PICKED IS THE REAL RISK. A threshold is the easiest
 *      thing in the world to invent — 85% of a disk, 1,000 jobs, five failures an hour — and the
 *      moment one is in the code it is quoted back as the platform's rule, including to merchants.
 *      `SaasPlatformResources`'s docblock already records this workstream's standing instruction to
 *      refuse to pick one. This class is that refusal in a form that cannot be overlooked.
 *
 * NOTHING HERE SENDS ANYTHING, READS A CHANNEL OR HOLDS A RECIPIENT. It has no state and no
 * configuration key, deliberately: a `config('incidents.thresholds')` that is empty today is an
 * invitation to fill it in without a decision, which is the thing being prevented.
 */
final class PlatformIncidentPolicy
{
    /**
     * The one figure `/platform/resources` measures that a threshold may be set for.
     *
     * A NAME AND NOT A NUMBER, which is why it may live in this file: the figure is already measured
     * and already on that screen, and naming it invents no value. It is here rather than inlined so
     * that the machine notice and the screen cannot come to mean different figures -- the same
     * reason the sentence itself lives here.
     */
    private const MACHINE_FIGURE = 'disk_used_percent';

    /**
     * WHETHER ANYTHING ON THIS PLATFORM ALERTS ANYBODY. Measured, not configured.
     *
     * It answers false because it is false: there is no notification, no channel, no recipient and
     * no scheduled check anywhere in this product that watches an operational figure and tells a
     * human. Two operator screens state that in words, and this is the assertion that keeps those
     * words honest.
     *
     * A HARD-CODED `false` IS THE POINT, not a shortcut. The alternative — reading a config key —
     * would make this method answer "whatever is configured", which is exactly the question nobody
     * has decided. When alerting is built, this method changes along with the sentences on the two
     * screens and the test that pins them, in one deliberate change.
     */
    public static function isAlertingConfigured(): bool
    {
        return false;
    }

    /**
     * THE DECISIONS THIS NEEDS, each one named precisely enough to be answerable in a sentence.
     *
     * Keyed by a short id so a ledger row, a document and a screen can all refer to the same
     * question. Every entry says what the question is, what answering it enables, and what it costs
     * to answer it by default instead of deliberately.
     *
     * @return array<string, array{question: string, enables: string, cost_of_guessing: string}>
     */
    public static function openDecisions(): array
    {
        return [
            'thresholds' => [
                'question' => 'At what measured value does each figure on the operations screens become an incident — queue depth, oldest waiting job, failed jobs per hour, disk used, database connections in use?',
                'enables' => 'An incident opened by the platform itself rather than by an operator noticing. The figures are already measured and already carry their source and period; what is missing is the line.',
                'cost_of_guessing' => 'A threshold in the code is read as the platform\'s rule. Too low and every nightly import is a critical incident, which trains an operator to ignore the log; too high and the first real outage is not in it. Neither is recoverable by changing the number later, because the log already contains the wrong history.',
            ],
            'recipients' => [
                'question' => 'Who is told when an incident is opened, and through what channel — in-product only, email, SMS, or a chat integration?',
                'enables' => 'Notification at all. The incident record and its audit trail are built and are useless to somebody who is not looking at the screen.',
                'cost_of_guessing' => 'A recipient list is personal data and a channel is a cost. Mailing an address somebody typed is also an exfiltration path: the same reasoning `analytics_report_schedules` records about its own recipient column, where the address is taken from the authenticated user and is not fillable.',
            ],
            'response_targets' => [
                'question' => 'Does any severity carry a response commitment, and if so what is it?',
                'enables' => 'A severity that means something operationally rather than descriptively, and a report on whether the platform met it.',
                'cost_of_guessing' => 'A response time is a promise to merchants. `IncidentSeverity` deliberately attaches none, and inventing one would make the product state a commitment the business has not made.',
            ],
            'merchant_visibility' => [
                'question' => 'Does a merchant ever see a platform incident — a status page, a banner, nothing?',
                'enables' => 'Merchants knowing why their store is slow without asking support, which is the commonest reason an incident log exists at all.',
                'cost_of_guessing' => 'Publishing an incident is the platform telling its customers it is broken, in its own words, permanently. Who may write that text, and whether it is published at all, is a business decision and a reputational one. The record built here is OPERATOR-ONLY for exactly that reason, and widening it is not an engineering change.',
            ],
            'retention' => [
                'question' => 'How long is an incident and its audit trail kept?',
                'enables' => 'A retention job. There is none, so the answer today is "for ever", which is a decision by default and is named here as one.',
                'cost_of_guessing' => 'Deleting an operational history is irreversible, and the audit trail has no update or delete path on purpose. A retention rule has to be chosen rather than arrived at.',
            ],
        ];
    }

    /**
     * THE SENTENCE THE OPERATOR SCREENS PRINT, in one place so they cannot drift apart.
     *
     * AND THE DOCBLOCK HERE USED TO BE WRONG, which is worth recording rather than quietly
     * correcting: it said "the sentence BOTH operator screens print", while in fact only
     * `platform_incidents/index` read this method and `platform_operations` printed its own copy of
     * the same words. Two copies of one sentence is exactly the drift the method was written to
     * prevent, and the claim that it had prevented it was false. All three screens now read from
     * here.
     *
     * Not a disclaimer. An operator who reads a page full of real figures and no alerts will
     * reasonably assume something somewhere is watching them, and nothing is.
     *
     * ──────────────────────────────────────────────────────────────────────────────────────────────
     * IT IS A FUNCTION OF THE CONFIGURATION SINCE `J42`, AND IT HAD TO BECOME ONE
     * ──────────────────────────────────────────────────────────────────────────────────────────────
     *
     * It used to be a constant string, and that was SAFE rather than lazy: no threshold could exist
     * anywhere, because this file is asserted to contain no numeric literal at all and there was
     * nowhere else for one to live. `J42` asked for configurable thresholds, so one can now exist in
     * `config/platform_operations.php` — and the moment it does, *"No threshold is applied to any
     * figure here"* is FALSE on three screens, with nothing going red: this file still has no digits
     * and {@see self::isAlertingConfigured()} is still a hard `false`, both correctly.
     *
     * So the sentence became a measurement. `PlatformIncidentPolicyNoticeTest` drives BOTH branches,
     * because a one-branch test cannot tell a function of the state from a constant.
     *
     * NOTE WHICH HALF NEVER CHANGES: *"nothing on this platform sends an alert"*. A configured
     * threshold does not make anything send, a configured RECIPIENT does not either, and `D2` keeps
     * outbound delivery disabled until approved configuration exists. Both branches say it, and the
     * test asserts both do.
     *
     * AND IT BRANCHES ON THE READER'S BOOLEAN, NEVER ON A COUNT. "How many thresholds are set" is
     * the obvious way to word this and would put a digit in this file, which is the one property
     * `J42` must not cost.
     */
    public static function noAlertingNotice(): string
    {
        if (PlatformOperationsControls::isConfigured('thresholds')) {
            return __('A threshold is configured for at least one figure here, and nothing on this platform sends an alert: no recipient or channel has been approved and nothing is built to deliver one, so a figure crossing its threshold is visible on this screen and nobody is told.');
        }

        return __('No threshold is applied to any figure here and nothing on this platform sends an alert: what counts as too deep a queue, too full a disk or too many failures, and who should be told, are decisions that have not been taken.');
    }

    /**
     * HOW A ROW GETS INTO THE INCIDENT LOG — the long form, for the log's own screen.
     *
     * IT USED TO BE A CONSTANT IN THE VIEW AND IT HAD TO STOP BEING ONE, for exactly the reason
     * {@see self::noAlertingNotice()} records of its own sentence: the state behind it became
     * variable. `OperationalThresholdWatch` can open an incident for a figure whose line AND
     * severity the owner has recorded, so *"Nothing opens an incident by itself. There is no
     * threshold anywhere in this product"* is false the moment both are written — and it was sitting
     * in `platform_incidents/index` as a literal, with nothing able to go red.
     *
     * IT BRANCHES ON {@see PlatformOperationsControls::anythingCanOpenAnIncident()} AND NOT ON
     * WHETHER A THRESHOLD IS CONFIGURED. Those are different questions and the difference is a
     * false claim in the dangerous direction: a line with no severity beside it files nothing, so a
     * notice keyed on the threshold alone would tell an operator the platform was watching itself
     * when all it was doing was showing them a number.
     *
     * THE UNCONFIGURED BRANCH IS THE OLD STRING, BYTE FOR BYTE. It is what the shipped product
     * does, the existing screen tests assert those words, and a translation already exists for them.
     *
     * AND BOTH BRANCHES SAY NOTHING IS SENT, which no configuration changes — `D2` keeps outbound
     * delivery disabled until approved configuration exists. `IncidentOpeningNoticeTest` drives
     * both branches and the third state between them, because a one-branch test cannot tell a
     * function of the state from a constant.
     */
    public static function howIncidentsAreOpenedNotice(): string
    {
        if (PlatformOperationsControls::anythingCanOpenAnIncident()) {
            return __('A threshold and a severity are configured for at least one figure, so the platform can open a row here by itself when that figure reaches its line. Everything else here was written by a person who noticed something, and nothing is sent to anybody either way: no recipient or channel has been approved and nothing is built to deliver one.');
        }

        return __('Nothing opens an incident by itself. There is no threshold anywhere in this product and nothing sends an alert, so every row here was written by a person who noticed something.');
    }

    /**
     * THE SAME FACT IN ONE LINE, for the operator dashboard's link to the log.
     *
     * A SECOND METHOD AND NOT A PARAMETER, on the same reasoning as the two no-alerting notices:
     * the two are two sentences a translator has to be given whole, and one of them has to fit
     * under a link.
     */
    public static function howIncidentsAreOpenedSummary(): string
    {
        if (PlatformOperationsControls::anythingCanOpenAnIncident()) {
            return __('What went wrong with the platform, what was done about it, and by whom. Written by hand, and by the platform itself for a figure past its configured threshold — nothing is sent to anybody either way.');
        }

        return __('What went wrong with the platform, what was done about it, and by whom. Written by hand: nothing opens an incident by itself.');
    }

    /**
     * THE SAME STATEMENT, NARROWED TO WHAT THE MACHINE SCREEN ACTUALLY MEASURES.
     *
     * `/platform/resources` reports load, memory and disk and says nothing about queues or
     * failures, so naming them there would invite an operator to go looking on that page for
     * figures it does not have. A separate method and not a parameter, because the two are two
     * sentences a translator has to be given whole.
     *
     * AND IT ASKS A NARROWER QUESTION THAN ITS SIBLING: whether a threshold is set for the DISK,
     * not whether any is set at all. A threshold on the queue changes nothing this page shows, and
     * saying so here would send an operator looking for a figure the page does not have — which is
     * the same reason the two sentences are separate in the first place.
     */
    public static function noAlertingNoticeForTheMachine(): string
    {
        if (PlatformOperationsControls::thresholdFor(self::MACHINE_FIGURE) !== null) {
            return __('A threshold is configured for the disk here, and nothing on this platform sends an alert: no recipient or channel has been approved and nothing is built to deliver one, so a full disk is visible on this screen and nobody is told.');
        }

        return __('No threshold is applied to any figure here and nothing on this platform sends an alert: what counts as too full a disk, and who should be told, are decisions that have not been taken.');
    }
}
