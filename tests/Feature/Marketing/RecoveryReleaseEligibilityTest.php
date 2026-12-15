<?php

namespace Tests\Feature\Marketing;

use App\Models\MarketingRecoveryCandidate;
use App\Services\Marketing\ConsentLedger;
use App\Services\Marketing\MarketingSendGate;
use App\Services\Marketing\NudgeThrottle;
use App\Services\Marketing\NudgeLedger;
use App\Support\Marketing\Channel;
use App\Support\Marketing\MessageClass;
use App\Support\Marketing\RecoveryCandidates;
use App\Support\Marketing\RecoveryRelease;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `D1` / `GAP-226` — MAY THIS QUEUED CANDIDATE EVER BE MESSAGED? THE ACTIVATION POINT.
 * =================================================================================================
 *
 * The owner's ruling, verbatim:
 *
 *   > "Classify abandoned-cart recovery nudges as **promotional by default**. Respect explicit
 *   > consent, opt-out and applicable legal requirements. **Release only eligible candidates
 *   > detected after the approved activation point. No retrospective bulk sending.**"
 *
 * Three claims, and each is a group of cases below.
 *
 * -------------------------------------------------------------------------------------------------
 * 1. PROMOTIONAL BY DEFAULT, WHICH IS AN INVERSION AND NOT A LIST
 * -------------------------------------------------------------------------------------------------
 *
 * `MessageClass`'s own docblock says *"THERE IS NO DEFAULT"* — and it is right, for the general mail
 * seam, where a wrong guess either stops receipts or leaks promotions. `D1` makes the opposite
 * ruling for THIS FAMILY, and the two are consistent: inside the recovery pipeline every message is
 * a win-back by construction, so the safe answer is known in advance.
 *
 * THE INVERSION IS THE POINT, and it is the project skill's safe-set lesson applied here: a list of
 * *which recovery kinds are promotional* is always short by the one nobody thought of, and a kind
 * added later would default to not-promotional — consent-free by omission. So the class answers
 * `Marketing` for **every** kind, including a kind that does not exist, and the case below drives a
 * spelling no `KINDS` entry carries.
 *
 * -------------------------------------------------------------------------------------------------
 * 2. THE ACTIVATION POINT, AND WHY IT IS A SEPARATE GATE FROM CONSENT
 * -------------------------------------------------------------------------------------------------
 *
 * *"No retrospective bulk sending."* The queue already stores `detected_at` for exactly this reason
 * — `DetectRecoveryCandidates`' docblock says a pipeline with no memory *"would discover every
 * abandoned basket in the store's history and message all of them at once"*. What was missing was
 * the LINE: a point in time before which a candidate is never eligible, however the other gates are
 * later configured.
 *
 * IT IS PERMANENT, AND THAT IS THE CASE WORTH READING. A candidate detected before the activation
 * point is not *waiting*; it can never become eligible. The test drives that by configuring
 * everything else perfectly — enforcement `enforce`, a cadence, an explicit grant for that very
 * address — and asserting the verdict does not move.
 *
 * AND IT SHIPS UNSET, so today nothing is eligible at all. That is asserted first, because every
 * case after it would read the same way against a class that answered "ineligible" for some other
 * reason.
 *
 * -------------------------------------------------------------------------------------------------
 * 3. CONSENT AND OPT-OUT ARE NOT RE-IMPLEMENTED HERE
 * -------------------------------------------------------------------------------------------------
 *
 * The per-address question goes to `MarketingSendGate::decide()` with `MessageClass::Marketing`,
 * which is the seam `MKT-008` already owns and which `MarketingSendGateTest` already drives in
 * depth. A second copy of the consent rule is the drift this codebase keeps finding; what is
 * asserted here is that the recovery verdict really does move when the LEDGER moves — granted,
 * withdrawn and suppressed give three different answers — so the delegation is wired rather than
 * decorative.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS FILE DOES NOT CLAIM
 * -------------------------------------------------------------------------------------------------
 *
 * Nothing sends. `RecoveryRelease` is a decision and has no transport; `D1`'s release step is not
 * built and is not authorised, and the eligible verdict exists so that the day it is built the
 * ineligible rows are already named and already permanent. `test_nothing_in_this_pipeline_sends`
 * pins the absence.
 */
class RecoveryReleaseEligibilityTest extends TestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const STORE = 4121;

    private const EMAIL = 'left-a-basket@example.com';

    /** An instant with nothing special about it, so no case can pass on a boundary coincidence. */
    private const ACTIVATION = '2026-06-15 11:22:33';

    private function release(): RecoveryRelease
    {
        return new RecoveryRelease(
            new MarketingSendGate(new ConsentLedger()),
            new NudgeThrottle(new NudgeLedger()),
            new ConsentLedger(),
        );
    }

    /**
     * Configure every gate OTHER than the activation point so that a send would be allowed.
     *
     * This is what makes the pre-activation case load-bearing: without it, "ineligible" would be
     * over-determined and a mutation removing the activation check would survive, because some
     * other gate would still refuse. Failure mode 9 in the project skill's list — the test cannot
     * tell the two readings apart.
     */
    private function everythingElseAllows(): void
    {
        config([
            'marketing_consent.enforcement' => MarketingSendGate::MODE_ENFORCE,
            'marketing.nudge_min_interval_seconds' => 3600,
        ]);

        (new ConsentLedger())->grant(self::STORE, Channel::Email, self::EMAIL, 'test fixture');
    }

    private function candidate(string $detectedAt, string $kind = RecoveryCandidates::KIND_BASKET): MarketingRecoveryCandidate
    {
        $row = new MarketingRecoveryCandidate();
        $row->store_id = self::STORE;
        $row->kind = $kind;
        $row->subject_type = 'cart';
        $row->subject_id = random_int(1000, 99999);
        $row->customer_id = null;
        $row->detected_at = CarbonImmutable::parse($detectedAt);
        $row->send_state = MarketingRecoveryCandidate::STATE_HELD;
        $row->held_reason = MarketingRecoveryCandidate::HELD_CONSENT_OFF;
        $row->save();

        return $row;
    }

    private function candidateInStore(int $storeId, string $detectedAt): MarketingRecoveryCandidate
    {
        $row = new MarketingRecoveryCandidate();
        $row->store_id = $storeId;
        $row->kind = RecoveryCandidates::KIND_BASKET;
        $row->subject_type = 'cart';
        $row->subject_id = random_int(1000, 99999);
        $row->customer_id = null;
        $row->detected_at = CarbonImmutable::parse($detectedAt);
        $row->send_state = MarketingRecoveryCandidate::STATE_HELD;
        $row->held_reason = MarketingRecoveryCandidate::HELD_CONSENT_OFF;
        $row->save();

        return $row;
    }

    // =============================================================================================
    // 1. PROMOTIONAL BY DEFAULT
    // =============================================================================================

    /**
     * EVERY KIND IS PROMOTIONAL, including one that does not exist.
     *
     * The unknown spelling is the case. A `match` over `KINDS` with no default arm would throw, and
     * a lookup with a `?? MessageClass::Transactional` fallback would be the exact defect `D1`
     * forecloses — a recovery kind added later and consent-free by omission.
     */
    public function test_every_recovery_kind_is_promotional_including_an_unknown_one(): void
    {
        foreach (array_keys(RecoveryCandidates::KINDS) as $kind) {
            $this->assertSame(
                MessageClass::Marketing,
                RecoveryRelease::messageClassFor($kind),
                "recovery kind [{$kind}] is not classified promotional, against `D1`"
            );
        }

        $this->assertSame(
            MessageClass::Marketing,
            RecoveryRelease::messageClassFor('a_kind_nobody_has_written_yet'),
            '`D1` says recovery nudges are promotional BY DEFAULT. A kind this class has never heard '
            . 'of must still be promotional, or a kind added later is consent-free by omission.'
        );
    }

    /** And promotional means consent is required — the property the classification exists for. */
    public function test_the_promotional_classification_requires_consent(): void
    {
        $this->assertTrue(
            RecoveryRelease::messageClassFor(RecoveryCandidates::KIND_BASKET)->needsConsent(),
            'the classification is promotional but does not require consent, so classifying it '
            . 'achieves nothing'
        );
    }

    // =============================================================================================
    // 2. THE ACTIVATION POINT
    // =============================================================================================

    /** THE PREMISE: it ships unset, so every case below is measuring a configured value. */
    public function test_the_activation_point_ships_unset(): void
    {
        $this->assertNull(
            config('marketing_consent.recovery_activation_at'),
            'an activation point is configured in the shipped configuration. `D1` releases only '
            . 'candidates detected AFTER an APPROVED activation point, and approving one is the '
            . "owner's act, not a default."
        );

        $this->assertNull(
            RecoveryRelease::activationPoint(),
            'the reader disagrees with the configuration it reads'
        );
    }

    /**
     * EVERY ACCEPTED SPELLING READS BACK AS ITSELF — the other half of the safe set.
     *
     * Without this the refusal case above could be satisfied by a reader that refuses EVERYTHING,
     * which is failure mode 1 in the project skill's list. Each of the five declared formats is
     * driven, so narrowing the set is visible rather than silent, and each is asserted to resolve
     * to the exact instant it names rather than merely to something non-null.
     */
    public function test_each_accepted_activation_spelling_reads_back_as_itself(): void
    {
        foreach ([
            '2026-06-15 11:22:33' => '2026-06-15 11:22:33',
            '2026-06-15 11:22' => '2026-06-15 11:22:00',
            '2026-06-15' => '2026-06-15 00:00:00',
            '2026-06-15T11:22:33+00:00' => '2026-06-15 11:22:33',
            '2026-06-15T11:22:33Z' => '2026-06-15 11:22:33',
        ] as $written => $expected) {
            config(['marketing_consent.recovery_activation_at' => $written]);

            $point = RecoveryRelease::activationPoint();

            $this->assertNotNull($point, "[{$written}] is a declared accepted spelling and was refused");

            $this->assertSame(
                $expected,
                $point->format('Y-m-d H:i:s'),
                "[{$written}] did not read back as the instant it names. An activation point that "
                . 'resolves to some other instant releases the wrong rows in one direction or the '
                . 'other.'
            );
        }
    }

    /**
     * AN UNPARSEABLE ACTIVATION POINT IS UNSET, AND UNSET REFUSES EVERYTHING.
     *
     * The direction matters and is the reason for the case: a mistyped date must not become a
     * release authority somewhere convenient. `CarbonImmutable::parse('whenever')` throws, and a
     * reader that let the exception escape, or that fell back to `now()`, would either take the
     * whole screen down or silently approve every row older than this instant.
     */
    public function test_an_unparseable_activation_point_is_read_as_unset(): void
    {
        $this->everythingElseAllows();

        foreach (['not a date', 'whenever', '???', '0000-00-00 00:00:00'] as $garbage) {
            config(['marketing_consent.recovery_activation_at' => $garbage]);

            $this->assertNull(
                RecoveryRelease::activationPoint(),
                "[{$garbage}] was read as an approved activation point"
            );

            $this->assertSame(
                RecoveryRelease::VERDICT_NO_ACTIVATION_POINT,
                $this->release()->verdictFor($this->candidate('2026-11-30 09:00:00'), self::EMAIL),
                "a candidate was judged against an unparseable activation point [{$garbage}]"
            );
        }
    }

    /** With no activation point, nothing is eligible — whatever else is configured. */
    public function test_with_no_activation_point_nothing_is_eligible(): void
    {
        $this->everythingElseAllows();

        $candidate = $this->candidate('2026-11-30 09:00:00');

        $this->assertSame(
            RecoveryRelease::VERDICT_NO_ACTIVATION_POINT,
            $this->release()->verdictFor($candidate, self::EMAIL),
            'with no approved activation point a candidate was eligible for release'
        );

        $this->assertFalse($this->release()->mayRelease($candidate, self::EMAIL));
    }

    /**
     * A CANDIDATE DETECTED BEFORE THE ACTIVATION POINT IS PERMANENTLY INELIGIBLE.
     *
     * `D1`'s central sentence, and the one that needs the hostile fixture: every other gate is
     * configured to allow, and the address holds an explicit grant, so the only thing refusing is
     * the activation point.
     */
    public function test_a_candidate_detected_before_the_activation_point_is_ineligible(): void
    {
        $this->everythingElseAllows();
        config(['marketing_consent.recovery_activation_at' => self::ACTIVATION]);

        $before = $this->candidate('2026-06-15 11:22:32');

        $this->assertSame(
            RecoveryRelease::VERDICT_BEFORE_ACTIVATION,
            $this->release()->verdictFor($before, self::EMAIL),
            'a candidate detected one second before the approved activation point was releasable. '
            . 'That is the retrospective bulk send `D1` forbids.'
        );

        $this->assertTrue(
            RecoveryRelease::isPermanent(RecoveryRelease::VERDICT_BEFORE_ACTIVATION),
            'the pre-activation verdict reads as temporary, so a screen would describe a permanently '
            . 'ineligible row as waiting'
        );
    }

    /**
     * AND THE PREMISE THAT MAKES IT MEAN SOMETHING: one second the other side is eligible.
     *
     * Without this the case above passes against a class that refuses everything, which is failure
     * mode 1 in the project skill's list. The two candidates differ by ONE SECOND, so nothing but
     * the comparison can separate them.
     */
    public function test_a_candidate_detected_after_the_activation_point_is_eligible(): void
    {
        $this->everythingElseAllows();
        config(['marketing_consent.recovery_activation_at' => self::ACTIVATION]);

        $after = $this->candidate('2026-06-15 11:22:34');

        $this->assertSame(
            RecoveryRelease::VERDICT_ELIGIBLE,
            $this->release()->verdictFor($after, self::EMAIL),
            'a candidate detected after the activation point, with consent enforced, a cadence set '
            . 'and an explicit grant on file, was still refused -- so the eligible branch is dead '
            . 'code and every other case here is over-determined'
        );

        $this->assertTrue($this->release()->mayRelease($after, self::EMAIL));
    }

    /**
     * A ROW WITH NO DETECTION TIME IS PRE-ACTIVATION, not post.
     *
     * ADDED BECAUSE A MUTATION SURVIVED. Flipping `$detected === null ||` to `$detected !== null &&`
     * — so a null detection time falls through to the consent checks instead of being refused —
     * passed every case in this file, because none of them had a null `detected_at`. The column is
     * written by the one command that owns the table and is never null today, which is exactly why
     * the branch was untested and exactly why it must not be: "never null today" is a premise a
     * later writer, a backfill or a partial migration could break, and the direction it breaks in
     * decides whether an undated row is released or refused.
     *
     * THE COLUMN IS SET THROUGH THE RAW TABLE. `detected_at` is not fillable (`$guarded = ['*']`),
     * and the model is deliberately not `Cachable`, so a raw write here cannot leave an Eloquent
     * read serving a pre-write row — the hazard CLAUDE.md records for raw writes does not apply,
     * and the row is re-read with `fresh()` regardless.
     */
    public function test_a_candidate_with_no_detection_time_is_ineligible(): void
    {
        $this->everythingElseAllows();
        config(['marketing_consent.recovery_activation_at' => self::ACTIVATION]);

        $candidate = $this->candidate('2026-11-30 09:00:00');

        DB::table('marketing_recovery_candidates')
            ->where('id', $candidate->id)
            ->update(['detected_at' => null]);

        $undated = MarketingRecoveryCandidate::query()->findOrFail($candidate->id);

        $this->assertNull($undated->detected_at, 'premise: the row still carries a detection time');

        $this->assertSame(
            RecoveryRelease::VERDICT_BEFORE_ACTIVATION,
            $this->release()->verdictFor($undated, self::EMAIL),
            'a candidate with NO detection time was judged releasable. It cannot be shown to have '
            . "been detected after the approved activation point, and `D1` releases only what can."
        );
    }

    /** THE INSTANT ITSELF IS NOT AFTER ITSELF. A boundary stated rather than left to a reader. */
    public function test_a_candidate_detected_at_the_activation_instant_is_ineligible(): void
    {
        $this->everythingElseAllows();
        config(['marketing_consent.recovery_activation_at' => self::ACTIVATION]);

        $this->assertSame(
            RecoveryRelease::VERDICT_BEFORE_ACTIVATION,
            $this->release()->verdictFor($this->candidate(self::ACTIVATION), self::EMAIL),
            '`D1` says "detected AFTER the approved activation point". The instant is not after '
            . 'itself, and a candidate detected in the same second as the approval was detected by '
            . 'the sweep that ran before it.'
        );
    }

    /**
     * NO CONFIGURATION MAKES A PRE-ACTIVATION CANDIDATE ELIGIBLE — the permanence, driven.
     *
     * Moving the activation point EARLIER would of course re-admit it; that is approving a different
     * activation point and is the owner's act. What is asserted is that none of the other three
     * gates can, so a lane loosening consent or cadence cannot release the backlog by accident.
     */
    public function test_no_other_gate_can_release_a_pre_activation_candidate(): void
    {
        config(['marketing_consent.recovery_activation_at' => self::ACTIVATION]);

        $before = $this->candidate('2026-01-01 00:00:00');

        foreach ([
            'nothing configured' => [],
            'consent reporting' => ['marketing_consent.enforcement' => MarketingSendGate::MODE_REPORT],
            'consent enforced' => ['marketing_consent.enforcement' => MarketingSendGate::MODE_ENFORCE],
            'cadence only' => ['marketing.nudge_min_interval_seconds' => 1],
            'both' => [
                'marketing_consent.enforcement' => MarketingSendGate::MODE_ENFORCE,
                'marketing.nudge_min_interval_seconds' => 1,
            ],
        ] as $label => $overrides) {
            config(array_merge([
                'marketing_consent.enforcement' => MarketingSendGate::MODE_OFF,
                'marketing.nudge_min_interval_seconds' => null,
                'marketing_consent.recovery_activation_at' => self::ACTIVATION,
            ], $overrides));

            $this->assertSame(
                RecoveryRelease::VERDICT_BEFORE_ACTIVATION,
                $this->release()->verdictFor($before, self::EMAIL),
                "with [{$label}] a candidate detected before the activation point stopped being "
                . 'refused by the activation point. The activation check must be asked FIRST and '
                . 'must be unconditional.'
            );
        }
    }

    // =============================================================================================
    // 3. CONSENT, OPT-OUT AND THE DELEGATION
    // =============================================================================================

    /** Consent enforcement off: the candidate is post-activation and still not releasable. */
    public function test_consent_enforcement_off_holds_a_post_activation_candidate(): void
    {
        config([
            'marketing_consent.recovery_activation_at' => self::ACTIVATION,
            'marketing_consent.enforcement' => MarketingSendGate::MODE_OFF,
            'marketing.nudge_min_interval_seconds' => 3600,
        ]);

        $this->assertSame(
            MarketingRecoveryCandidate::HELD_CONSENT_OFF,
            $this->release()->verdictFor($this->candidate('2026-11-30 09:00:00'), self::EMAIL),
            'a post-activation candidate was releasable with consent enforcement off'
        );
    }

    /** No approved cadence: likewise. */
    public function test_no_cadence_holds_a_post_activation_candidate(): void
    {
        config([
            'marketing_consent.recovery_activation_at' => self::ACTIVATION,
            'marketing_consent.enforcement' => MarketingSendGate::MODE_ENFORCE,
            'marketing.nudge_min_interval_seconds' => null,
        ]);

        $this->assertSame(
            MarketingRecoveryCandidate::HELD_NO_CADENCE,
            $this->release()->verdictFor($this->candidate('2026-11-30 09:00:00'), self::EMAIL),
            'a post-activation candidate was releasable with no approved cadence'
        );
    }

    /**
     * THE LEDGER IS WHAT DECIDES, and the three states give three answers.
     *
     * This is the case that proves the delegation is wired. If `verdictFor()` answered from
     * configuration alone, all three would read the same and a missing consent call would be
     * invisible.
     */
    public function test_the_verdict_follows_the_consent_ledger(): void
    {
        config([
            'marketing_consent.recovery_activation_at' => self::ACTIVATION,
            'marketing_consent.enforcement' => MarketingSendGate::MODE_ENFORCE,
            'marketing.nudge_min_interval_seconds' => 3600,
        ]);

        $candidate = $this->candidate('2026-11-30 09:00:00');
        $ledger = new ConsentLedger();

        $this->assertSame(
            RecoveryRelease::VERDICT_NO_CONSENT,
            $this->release()->verdictFor($candidate, self::EMAIL),
            'premise: an address with nothing on file was releasable'
        );

        $ledger->grant(self::STORE, Channel::Email, self::EMAIL, 'test');

        $this->assertSame(
            RecoveryRelease::VERDICT_ELIGIBLE,
            $this->release()->verdictFor($candidate, self::EMAIL),
            'premise: an explicit grant did not make the candidate eligible, so the three readings '
            . 'below cannot differ'
        );

        $ledger->withdraw(self::STORE, Channel::Email, self::EMAIL, 'test');

        $this->assertSame(
            RecoveryRelease::VERDICT_NO_CONSENT,
            $this->release()->verdictFor($candidate, self::EMAIL),
            'a WITHDRAWN permission did not stop the release. `D1`: "Respect explicit consent, '
            . 'opt-out and applicable legal requirements."'
        );

        $ledger->grant(self::STORE, Channel::Email, self::EMAIL, 'test');
        $ledger->suppress(self::STORE, Channel::Email, self::EMAIL, 'test');

        $this->assertSame(
            RecoveryRelease::VERDICT_NO_CONSENT,
            $this->release()->verdictFor($candidate, self::EMAIL),
            'a SUPPRESSED address did not stop the release'
        );
    }

    /** A candidate with no address to message is not releasable, and says so in its own words. */
    public function test_a_candidate_with_no_address_is_not_releasable(): void
    {
        $this->everythingElseAllows();
        config(['marketing_consent.recovery_activation_at' => self::ACTIVATION]);

        $candidate = $this->candidate('2026-11-30 09:00:00');

        foreach ([null, '', '   '] as $address) {
            $this->assertSame(
                RecoveryRelease::VERDICT_NO_ADDRESS,
                $this->release()->verdictFor($candidate, $address),
                'a candidate with no contact address was releasable, which would send a promotional '
                . 'message to nobody and consume the nudge key for it'
            );
        }
    }

    /** Another store's grant is not this store's. Asserted here because the queue is per-store. */
    public function test_another_stores_grant_does_not_release_this_stores_candidate(): void
    {
        config([
            'marketing_consent.recovery_activation_at' => self::ACTIVATION,
            'marketing_consent.enforcement' => MarketingSendGate::MODE_ENFORCE,
            'marketing.nudge_min_interval_seconds' => 3600,
        ]);

        (new ConsentLedger())->grant(self::STORE + 1, Channel::Email, self::EMAIL, 'other store');

        $this->assertSame(
            RecoveryRelease::VERDICT_NO_CONSENT,
            $this->release()->verdictFor($this->candidate('2026-11-30 09:00:00'), self::EMAIL),
            "another store's permission released this store's candidate"
        );
    }

    // =============================================================================================
    // THE COUNTS THE SCREEN SHOWS, AND THE ABSENCE OF A SENDER
    // =============================================================================================

    /**
     * THE TRUTHFUL INDICATOR: how many queued rows can never be released.
     *
     * Read through `DB::table()` rather than Eloquent: `MarketingRecoveryCandidate` is deliberately
     * not `Cachable`, and the raw read cannot be wrong about that premise either way.
     */
    public function test_the_permanently_ineligible_count_is_measured_not_guessed(): void
    {
        config(['marketing_consent.recovery_activation_at' => self::ACTIVATION]);

        $this->candidate('2026-01-01 00:00:00');
        $this->candidate('2026-06-15 11:22:32');
        $this->candidate('2026-11-30 09:00:00');

        /*
         * ANOTHER STORE'S ROWS, AND BOTH OF THEM PRE-ACTIVATION. Without them the store predicate
         * is untested: one store's queue cannot tell a predicate from its absence, and this model
         * is NOT in `config/tenancy.php`'s `scoped_models`, so no global scope would supply one.
         * Two rather than one, so a count that reads the whole table answers 4 and not 3 -- a
         * figure that cannot be mistaken for the correct answer by arithmetic coincidence.
         */
        $this->candidateInStore(self::STORE + 77, '2026-02-02 00:00:00');
        $this->candidateInStore(self::STORE + 77, '2026-03-03 00:00:00');

        $this->assertSame(
            3,
            (int) DB::table('marketing_recovery_candidates')->where('store_id', self::STORE)->count(),
            'premise: the fixture did not write three rows for the store under test'
        );

        $this->assertSame(
            5,
            (int) DB::table('marketing_recovery_candidates')->count(),
            'premise: the other store\'s rows are missing, so the predicate below is untested'
        );

        $this->assertSame(
            2,
            RecoveryRelease::permanentlyIneligibleCount(self::STORE),
            'the count of rows that can never be released disagrees with the fixture'
        );

        $this->assertSame(
            2,
            RecoveryRelease::permanentlyIneligibleCount(self::STORE + 77),
            "the other store's count is wrong, so the predicate is filtering on the wrong thing "
            . 'rather than not filtering'
        );
    }

    /** And with no activation point the honest answer is zero, not "all of them". */
    public function test_with_no_activation_point_nothing_is_permanently_ineligible(): void
    {
        $this->candidate('2026-01-01 00:00:00');
        $this->candidate('2026-11-30 09:00:00');

        $this->assertSame(
            0,
            RecoveryRelease::permanentlyIneligibleCount(self::STORE),
            'with no approved activation point no row is PERMANENTLY ineligible -- every row is '
            . 'held for want of an approval, which is a different and reversible fact. Reporting '
            . 'them as permanent would tell a merchant their queue is dead when it is unapproved.'
        );
    }

    /**
     * NOTHING IN THIS PIPELINE SENDS, and the absence is ratcheted rather than asserted in prose.
     *
     * `D1` authorises a classification and an eligibility rule. It does not authorise a release
     * step, and `GAP-226` stays open on one. A lane that adds a transport here would make the
     * recovery screen's first card false, so this fails instead.
     *
     * Keyed on the SAFE SET — the symbols this file is allowed to contain — rather than on a list of
     * dangerous spellings, which the project skill records as always short by one. Comments are
     * stripped first, because this file's own prose discusses the thing it measures.
     */
    public function test_nothing_in_this_pipeline_sends(): void
    {
        $source = $this->sourceWithoutComments('app/Support/Marketing/RecoveryRelease.php');

        $permitted = [
            'App\\Models\\MarketingRecoveryCandidate',
            'App\\Services\\Marketing\\ConsentLedger',
            'App\\Services\\Marketing\\MarketingSendGate',
            'App\\Services\\Marketing\\NudgeThrottle',
            'App\\Support\\Marketing\\Channel',
            'App\\Support\\Marketing\\MessageClass',
            'Carbon\\CarbonImmutable',
        ];

        preg_match_all('/^use\s+([^;\s]+)\s*;/m', $source, $matches);

        $imported = $matches[1] ?? [];

        $this->assertNotSame([], $imported, 'premise: no import was read at all, so the set below is empty');

        $this->assertSame(
            [],
            array_values(array_diff($imported, $permitted)),
            '`RecoveryRelease` imports something outside its declared set. It is a DECISION and must '
            . 'have no transport: the recovery screen says in words that nothing is sent, and `D1` '
            . 'authorised a classification and an eligibility rule, not a sender. The set is '
            . 'enumerated as SAFE rather than as a list of dangerous spellings, which the project '
            . 'skill records as always short by the one nobody thought of -- a mailer reached '
            . 'through the container, a facade alias or a global helper would all evade such a '
            . 'list. If a new import is genuinely needed, add it here and say why.'
        );
    }
}
