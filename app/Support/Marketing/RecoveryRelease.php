<?php

namespace App\Support\Marketing;

use App\Models\MarketingRecoveryCandidate;
use App\Services\Marketing\ConsentLedger;
use App\Services\Marketing\MarketingSendGate;
use App\Services\Marketing\NudgeThrottle;
use Carbon\CarbonImmutable;

/**
 * `D1` / `GAP-226` — MAY A QUEUED RECOVERY CANDIDATE EVER BE MESSAGED? THE ACTIVATION POINT.
 * =================================================================================================
 *
 * The owner's ruling, verbatim:
 *
 *   > "Classify abandoned-cart recovery nudges as **promotional by default**. Respect explicit
 *   > consent, opt-out and applicable legal requirements. **Release only eligible candidates
 *   > detected after the approved activation point. No retrospective bulk sending.**"
 *
 * `MKT-007`'s sweep already queues what is worth recovering and already records that nothing was
 * sent. What it could not answer is the question this class exists for: *on the day sending is
 * approved, which of these rows may go out?* Without a line in time the answer is "all of them",
 * which is the retrospective bulk send the ruling forbids — and `DetectRecoveryCandidates`'
 * docblock had already named that hazard in advance: a pipeline with no memory *"would discover
 * every abandoned basket in the store's history and message all of them at once"*.
 *
 * -------------------------------------------------------------------------------------------------
 * THIS IS A DECISION AND HAS NO TRANSPORT
 * -------------------------------------------------------------------------------------------------
 *
 * Nothing here sends, enqueues or addresses anything, and `D1` authorises no sender: the release
 * step itself is not built and `GAP-226` stays open on one. The eligible verdict exists so that the
 * day a release step IS authorised, the rows it must never touch are already named and already
 * permanent. `RecoveryReleaseEligibilityTest::test_nothing_in_this_pipeline_sends` enumerates this
 * file's permitted imports as a SAFE set and fails on anything else — a dangerous-spellings list
 * would be evaded by a mailer resolved through the container, a facade alias or a global helper.
 *
 * -------------------------------------------------------------------------------------------------
 * PROMOTIONAL BY DEFAULT IS AN INVERSION, NOT A LIST
 * -------------------------------------------------------------------------------------------------
 *
 * `MessageClass`'s docblock says *"THERE IS NO DEFAULT"*, and it is right about the general mail
 * seam, where guessing either stops receipts or leaks promotions. `D1` rules the other way for THIS
 * family and the two are consistent: inside the recovery pipeline every message is a win-back by
 * construction, so the safe answer is known in advance.
 *
 * {@see self::messageClassFor()} therefore answers `Marketing` for **every** kind, including a kind
 * that does not exist. A `match` over `RecoveryCandidates::KINDS` with a transactional fallback
 * would make a kind added later consent-free by omission, which is exactly the shape the project
 * skill records as "a list of dangerous spellings is always short by the one nobody thought of".
 *
 * -------------------------------------------------------------------------------------------------
 * THE ACTIVATION POINT IS ASKED FIRST AND IS UNCONDITIONAL
 * -------------------------------------------------------------------------------------------------
 *
 * The order of {@see self::verdictFor()}'s questions is load-bearing and is asserted:
 *
 *   1. is an activation point approved at all? — unset in the shipped configuration, so today
 *      NOTHING is eligible, by configuration rather than by a hard-coded refusal;
 *   2. was this candidate detected strictly AFTER it? — if not, it can never be released;
 *   3. is consent enforcement actually on?
 *   4. is a cadence approved?
 *   5. is there an address to write to?
 *   6. does the consent ledger permit a marketing message to that address, in this store?
 *
 * Asking (2) before (3) and (4) is what makes the refusal PERMANENT rather than pending: a lane that
 * later loosens consent or sets a cadence cannot release the backlog, because the backlog was
 * refused before either was consulted.
 * `RecoveryReleaseEligibilityTest::test_no_other_gate_can_release_a_pre_activation_candidate` drives
 * five configuration combinations to assert it.
 *
 * -------------------------------------------------------------------------------------------------
 * CONSENT IS NOT RE-IMPLEMENTED HERE
 * -------------------------------------------------------------------------------------------------
 *
 * Step (6) is `ConsentLedger::stateOf()` and `ConsentState::permitsMarketing()`, which the consent
 * census names as the sanctioned READ path: a file that reads consent that way names no consent
 * model and needs no exemption. `permitsMarketing()` is true only of an explicit, current grant —
 * a withdrawal, a suppression and silence all answer false, another store's grant is not this
 * store's, another channel's is not this one's, and a suppression outranks a later opt-in until it
 * is explicitly lifted. A second copy of those rules is the drift this codebase keeps finding.
 *
 * AND DELIBERATELY **NOT** `MarketingSendGate::decide()`, WHICH THE FIRST FORM OF THIS CLASS USED
 * AND WHICH `ConsentLedgerCensusTest` CORRECTLY FLAGGED. Two reasons, and the second is the one
 * that decides it. (a) Architecturally, `->decide()` belongs to a *wired send-boundary seam* with
 * its own sender census, and this class is not one: it has no transport. (b) Substantively,
 * `decide()` answers **allow** in `report` mode — that is the whole point of report mode, and it is
 * right for a live pipeline that must not be stopped by a control under observation. As a release
 * authority it is precisely wrong: it would read as "consent verified" when consent is merely being
 * observed. `stateOf()` answers what is on file and nothing else.
 *
 * AND A PHONE CHANNEL CANNOT REACH THE ELIGIBLE VERDICT AT ALL, asked before the ledger rather than
 * after it. `0912345678` and `963912345678` are one handset and two keys while
 * `marketing_consent.phone_identity_canonical` is false, so on those channels a withdrawal recorded
 * under one spelling does not BIND a send addressed under the other — which means the ledger's
 * answer is not evidence in either direction and must not be read as one.
 * {@see self::VERDICT_CHANNEL_NOT_VERIFIABLE} says so instead of guessing, and it is asked first so
 * that the verdict names the real cause: step (3) already refuses a phone channel with the
 * consent-off reason, which is true and names the wrong thing.
 *
 * -------------------------------------------------------------------------------------------------
 * NO TENANT PREDICATE IS IMPLIED BY A CANDIDATE ROW
 * -------------------------------------------------------------------------------------------------
 *
 * `MarketingRecoveryCandidate` is absent from `config/tenancy.php`'s `scoped_models`, so the global
 * scope adds no predicate for any principal, and `null_tenant => 'open'` means a console caller
 * resolves no tenant at all. The store is therefore read from the CANDIDATE ROW — the row the caller
 * is asking about — and never from the request or from `getCurrentStore()`, and
 * {@see self::permanentlyIneligibleCount()} states its store explicitly.
 *
 * @see \App\Console\Commands\DetectRecoveryCandidates  what queues the rows
 * @see \App\Services\Marketing\MarketingSendGate       the consent seam this delegates to
 */
final class RecoveryRelease
{
    /** Every gate is satisfied. NOTE: no sender exists; this is a statement, not an instruction. */
    public const VERDICT_ELIGIBLE = 'eligible';

    /** No activation point is approved, so nothing may be released. The shipped state. */
    public const VERDICT_NO_ACTIVATION_POINT = 'no_approved_activation_point';

    /** Detected at or before the approved activation point. PERMANENT — `D1`'s central refusal. */
    public const VERDICT_BEFORE_ACTIVATION = 'detected_before_activation';

    /** No current, explicit permission for this address in this store — or an opt-out on file. */
    public const VERDICT_NO_CONSENT = 'no_recorded_consent';

    /** There is nobody to write to. */
    public const VERDICT_NO_ADDRESS = 'no_contact_address';

    /** A channel whose identity cannot be keyed, so consent cannot be verified. See the docblock. */
    public const VERDICT_CHANNEL_NOT_VERIFIABLE = 'channel_identity_not_verifiable';

    /**
     * MKT-007 RELEASE — THIS STORE HAS NOT SWITCHED THIS KIND OF RECOVERY ON.
     *
     * Only reachable when an `AutomationPolicy` is supplied, i.e. on the automated release path.
     * The one-click merchant path does not consult it, because a merchant pressing a button on a
     * single basket IS the decision this verdict is about.
     */
    public const VERDICT_KIND_NOT_ENABLED = 'kind_not_enabled';

    public function __construct(
        private readonly MarketingSendGate $gate,
        private readonly NudgeThrottle $throttle,
        private readonly ConsentLedger $ledger = new ConsentLedger(),
    ) {}

    /**
     * THE SPELLINGS AN ACTIVATION POINT MAY BE WRITTEN IN. A SAFE SET, not a rejection list.
     *
     * Each is matched with `!` (so unstated fields are zeroed rather than taken from "now") and
     * under PHP's strict error and warning reporting, so the value must read back as exactly what
     * it says. Anything else is refused and therefore releases nothing — see
     * {@see self::activationPoint()} for the measurement that forced this shape.
     */
    private const ACCEPTED_FORMATS = [
        'Y-m-d H:i:s',
        'Y-m-d H:i',
        'Y-m-d',
        'Y-m-d\TH:i:sP',
        'Y-m-d\TH:i:s\Z',
    ];

    /**
     * THE APPROVED ACTIVATION POINT, or null when none is approved.
     *
     * UNPARSEABLE IS NULL, AND NULL REFUSES EVERYTHING. A typo in this key must not become an
     * activation point somewhere convenient: the safest reading of "I cannot tell what this says"
     * is "nothing is approved", and that is the direction this fails in.
     *
     * -------------------------------------------------------------------------------------------
     * AND `CarbonImmutable::parse()` IS NOT SAFE HERE. MEASURED, AND IT WAS A REAL DEFECT IN THE
     * FIRST FORM OF THIS METHOD, FOUND BY ITS OWN TEST.
     * -------------------------------------------------------------------------------------------
     *
     * `parse('0000-00-00 00:00:00')` does **not** throw. It answers `-0001-11-30 00:00:00` — year
     * minus one. So a `try { parse() } catch { null }` reader accepted MySQL's zero-date as an
     * approved activation point in the year −1, which is before every row in the table, which made
     * **every queued candidate post-activation and therefore eligible**. That is precisely the
     * retrospective bulk send `D1` forbids, arriving through a parse quirk rather than through a
     * decision — and a zero-date is not exotic: MySQL writes one itself outside strict mode.
     *
     * Hence the inversion, which is the project skill's rule applied to a value rather than to a
     * census: enumerate the spellings that are SAFE and refuse everything else by default. A list
     * of bad spellings would have been short by this one, and by `2026-13-45 99:99:99`, which
     * `parse()` also answers for. Measured against all five accepted formats plus four hostile
     * values; `RecoveryReleaseEligibilityTest::test_an_unparseable_activation_point_is_read_as_unset`
     * drives the hostile ones and the round-trip case drives the good one.
     *
     * A WELL-FORMED BUT VERY EARLY VALUE IS STILL ACCEPTED, and deliberately: `1990-01-01` read
     * back is exactly what it says, so it is an approval of an early activation point and that is
     * the owner's to make. No floor is imposed here, because imposing one would be a number nobody
     * decided and no measured defect calls for it — the defect was the values that do NOT read back
     * as themselves.
     */
    public static function activationPoint(): ?CarbonImmutable
    {
        $raw = config('marketing_consent.recovery_activation_at');

        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        $value = trim($raw);

        foreach (self::ACCEPTED_FORMATS as $format) {
            $parsed = \DateTimeImmutable::createFromFormat('!' . $format, $value);
            $errors = \DateTimeImmutable::getLastErrors();

            $exact = $errors === false
                || (($errors['warning_count'] ?? 0) === 0 && ($errors['error_count'] ?? 0) === 0);

            if ($parsed !== false && $exact) {
                return CarbonImmutable::instance($parsed);
            }
        }

        return null;
    }

    /**
     * `D1`: a recovery nudge is promotional. For every kind, named or not.
     *
     * No `match`, no lookup and no fallback arm — a single answer, so that there is no branch for a
     * later kind to fall down. See the class docblock on why the inversion is the whole point.
     */
    public static function messageClassFor(string $kind): MessageClass
    {
        return MessageClass::Marketing;
    }

    /** True only of a verdict that no configuration change can lift. Today: one. */
    public static function isPermanent(string $verdict): bool
    {
        return $verdict === self::VERDICT_BEFORE_ACTIVATION;
    }

    /**
     * Why this candidate may not be released, or {@see self::VERDICT_ELIGIBLE}.
     *
     * The channel is a PARAMETER with a default rather than a column, because the queue does not
     * record one: `MKT-007` detects subjects, and which channel a merchant would use is the release
     * step's choice. `Channel::Email` is the default because it is the only channel on which the
     * consent gate honours `enforce` — see the class docblock.
     *
     * @param  ?string  $address  the shopper's address, from the principal's own data and never
     *                            from request input
     */
    /*
     * -------------------------------------------------------------------------------------------
     * MKT-007 RELEASE — `$policy` IS THE PARAMETER THAT LETS A MERCHANT TURN THIS ON, AND WITH IT
     * NULL EVERY BRANCH BELOW IS BYTE-FOR-BYTE WHAT IT WAS. That is deliberate and is the reason
     * this is one method and not two.
     * -------------------------------------------------------------------------------------------
     *
     * Three limbs of this chain were global `config()` values -- activation point, send-gate mode,
     * cadence -- all unset or `off` in the shipped state, so no store could ever release anything.
     * `AutomationPolicy`'s docblock records why that is the wrong owner for the decision rather
     * than the wrong decision. When a policy is supplied, those three limbs are answered from the
     * store's own rows, and in each case the global value is kept as a FLOOR THAT CAN ONLY NARROW:
     * the activation point is the LATER of the two, the cadence the LONGER.
     *
     * THE SEND-GATE LIMB IS THE ONE THAT IS REPLACED RATHER THAN NARROWED, so it is stated here in
     * full. `$gate->mode()` ships `off`, which ALLOWS, and the limb below demands `enforce` -- i.e.
     * on this path the gate's default is read as a refusal, which is the opposite of what it means
     * everywhere else. That inversion was right while there was no sender and no per-store opt-in:
     * it made the absent decision visible. With a policy supplied it would make the merchant's own
     * decision unactionable, so the automated path instead requires what `enforce` requires and
     * more: an explicit, current `granted` event for this exact address in this store, read from
     * `ConsentLedger::stateOf()` further down and never skipped. That is the same reasoning the
     * campaign composer records -- the `off` default exists to protect dozens of pre-existing
     * senders, and a surface that is new has no such legacy to protect -- and the gate still
     * applies independently at the `MessageSending` seam, where it can only narrow the result.
     */
    public function verdictFor(
        MarketingRecoveryCandidate $candidate,
        ?string $address,
        Channel $channel = Channel::Email,
        ?AutomationPolicy $policy = null,
    ): string {
        if ($policy !== null && ! $policy->isEnabledFor((string) $candidate->kind)) {
            return self::VERDICT_KIND_NOT_ENABLED;
        }

        $activation = $policy === null
            ? self::activationPoint()
            : $policy->activationFloorFor(self::activationPoint());

        if ($activation === null) {
            return self::VERDICT_NO_ACTIVATION_POINT;
        }

        $detected = $candidate->detected_at;

        /*
         * A ROW WITH NO DETECTION TIME IS PRE-ACTIVATION. It cannot be shown to be after the line,
         * and `D1` releases only what is. The column is written by the one command that owns this
         * table and is never null today; the branch is here because "never null today" is a premise
         * a later change could break, and the safe reading of a missing date is the refusing one.
         */
        if ($detected === null || CarbonImmutable::parse($detected)->lessThanOrEqualTo($activation)) {
            return self::VERDICT_BEFORE_ACTIVATION;
        }

        if ($policy === null && $this->gate->mode($channel) !== MarketingSendGate::MODE_ENFORCE) {
            return MarketingRecoveryCandidate::HELD_CONSENT_OFF;
        }

        if ($policy === null && $this->throttle->minIntervalSeconds() === null) {
            return MarketingRecoveryCandidate::HELD_NO_CADENCE;
        }

        if ($address === null || trim($address) === '') {
            return self::VERDICT_NO_ADDRESS;
        }

        /*
         * THE PHONE DOWNGRADE, ASKED BEFORE THE LEDGER AND NOT AFTER IT. See the class docblock:
         * on a channel whose addresses are not canonically keyed, a recorded permission or
         * withdrawal does not reliably BIND the address a send would go to, so the ledger's answer
         * is not evidence either way and must not be read as one.
         */
        if ($channel->isPhoneNumber() && config('marketing_consent.phone_identity_canonical') !== true) {
            return self::VERDICT_CHANNEL_NOT_VERIFIABLE;
        }

        $storeId = (int) $candidate->store_id;

        if ($storeId <= 0) {
            return self::VERDICT_NO_CONSENT;
        }

        /*
         * THE LEDGER'S PROJECTION, AND NOT THE SEND GATE'S `decide()`. The distinction is
         * architectural and `ConsentLedgerCensusTest` enforces it: `->decide()` belongs to a WIRED
         * SEND-BOUNDARY SEAM with its own sender census, and this class is not one -- it has no
         * transport at all. That census flagged the first form of this method for exactly that, and
         * it was right to: `decide()` also answers "allow" in `report` mode, which is correct for a
         * live pipeline under observation and precisely wrong as a release authority, because it
         * would read as "consent verified" when consent is merely being observed.
         *
         * `stateOf()` answers the question `D1` actually asks -- what is ON FILE for this address,
         * in this store, for marketing -- and `permitsMarketing()` is true only of an explicit,
         * current grant: a withdrawal, a suppression and silence all answer false, and a
         * suppression outranks a later opt-in until it is explicitly lifted. The census's own
         * docblock names this as the sanctioned read path, and a reader of it names no consent
         * model and needs no exemption.
         */
        $state = $this->ledger->stateOf($storeId, $channel, $address);

        if (! $state->permitsMarketing()) {
            return self::VERDICT_NO_CONSENT;
        }

        return self::VERDICT_ELIGIBLE;
    }

    /** Convenience over {@see self::verdictFor()}. One reading, so the two cannot disagree. */
    public function mayRelease(
        MarketingRecoveryCandidate $candidate,
        ?string $address,
        Channel $channel = Channel::Email,
        ?AutomationPolicy $policy = null,
    ): bool {
        return $this->verdictFor($candidate, $address, $channel, $policy) === self::VERDICT_ELIGIBLE;
    }

    /**
     * MKT-007 RELEASE — THE EFFECTIVE CADENCE IN SECONDS for a store running automation.
     *
     * One reading of "the longer of the store's rule and the platform floor", so the releaser and
     * any screen reporting it cannot disagree. {@see AutomationPolicy::effectiveCadenceSeconds()}
     * holds the rule; this is where the platform floor is fetched, because this class is already
     * the one that owns reading `NudgeThrottle`.
     */
    public function effectiveCadenceSecondsFor(AutomationPolicy $policy): int
    {
        return $policy->effectiveCadenceSeconds($this->throttle->minIntervalSeconds());
    }

    /**
     * HOW MANY QUEUED ROWS CAN NEVER BE RELEASED — the truthful indicator for the merchant screen.
     *
     * ZERO WHEN NO ACTIVATION POINT IS APPROVED, and that is the honest answer rather than a
     * degenerate one. With nothing approved every row is held for want of an approval, which is a
     * different and reversible fact; reporting the whole queue as *permanently* ineligible would
     * tell a merchant their queue is dead when it is merely unapproved.
     *
     * THE STORE IS STATED. This model is not in `scoped_models`, so no global scope supplies a
     * predicate for any principal, and the caller must derive the id from the principal.
     */
    public static function permanentlyIneligibleCount(int $storeId, ?AutomationPolicy $policy = null): int
    {
        /*
         * MKT-007 RELEASE — WITH A POLICY THE ACTIVATION POINT IS THE STORE'S OWN, which is what
         * makes this count non-zero and therefore worth showing: a store that switched automation
         * on today has a queue of baskets that can never be chased automatically, and the whole
         * purpose of this figure is to say so before the merchant assumes otherwise. With no policy
         * the behaviour is exactly what it was.
         */
        $activation = $policy === null
            ? self::activationPoint()
            : $policy->activationFloorFor(self::activationPoint());

        if ($activation === null || $storeId <= 0) {
            return 0;
        }

        return (int) MarketingRecoveryCandidate::forStore($storeId)
            ->where(static function ($query) use ($activation): void {
                $query->whereNull('detected_at')
                    ->orWhere('detected_at', '<=', $activation->toDateTimeString());
            })
            ->count();
    }
}
