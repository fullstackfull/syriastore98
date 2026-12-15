<?php

namespace Tests\Feature\Support;

use App\Models\Store;
use App\Models\SupportAccessApproval;
use App\Models\SupportAccessGrant;
use App\Models\User;
use App\Support\SupportAccess\AccessKind;
use App\Support\SupportAccess\SupportAccessGate;
use App\Support\SupportAccess\SupportAccessGrants;
use App\Support\SupportAccess\SupportAccessScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `SUPPORT-005` — «بصلاحيات أعلى»: THE SHORTER EMERGENCY CEILING, ENFORCED AT THE POINT OF USE.
 * =================================================================================================
 *
 * WHAT THIS FILE IS ABOUT, AND WHY IT IS NOT THE QUESTION `SupportAccessElevationCeilingTest`
 * ESCALATED. That file measured that «أعلى» cannot mean a HIGHER CAPABILITY here — there is nothing
 * above `full` and no platform support permission to bind an elevation to — and left the owner the
 * reading it cannot express. It also recorded the one reading this platform CAN express and calls
 * delivered: *"higher than ORDINARY support access ... its ceiling is 240 minutes against 1440"*.
 *
 * THAT READING WAS RECORDED AT CREATION AND NEVER CHECKED AGAIN, WHICH IS THE FAILURE
 * `SUPPORT-005`'s OWN ROW DESCRIBES ONE CLAUSE EARLIER: a grant that stores something nothing
 * reads. Measured before this file was written: `AccessKind::maxDurationMinutes()` had exactly
 * three readers — `SupportAccessGrants::request()`, which stamps `expires_at` once, and two
 * display/validation reads in `SupportAccessOperatorController`. `SupportAccessGate::grantIsActive()`
 * — the predicate every door asks — asked `hasExpired()` and never asked *which ceiling this kind
 * of grant is entitled to*. So the elevation's own shorter bound was a number in a column, and two
 * consequences followed, one latent and one that arrives the day the owner answers:
 *
 *  1. **THE KIND FLIP.** `kind` and `expires_at` are both in `$fillable` (the model names the seven
 *     columns it deliberately withholds and these are not among them). A grant requested as
 *     `support` carries a 1440-minute window; flip its `kind` to `emergency` and the gate honoured a
 *     break-glass grant for SIX TIMES the emergency ceiling. Neither half of the flip grants access
 *     on its own — a flipped grant still needs its N approvals, and that disjointness is already
 *     asserted in `SupportAccessGrantMechanismTest` — so the window was the whole of what the flip
 *     bought, and it bought all of it. Latent today (no route updates a grant) and closed here for
 *     the reason `SupportAccessGrants::request()` gives for closing its own latent hole: *"the
 *     caller will check" is how shape 2 produced four separate defects*.
 *
 *  2. **THE OWNER'S OWN TIGHTENING WAS RETROACTIVELY A NO-OP.** `emergency.max_duration_minutes` is
 *     a PLACEHOLDER awaiting owner question 2b. Answering it downwards changed nothing for any
 *     grant already issued, because the only reader ran at creation. `config/support_access.php`'s
 *     own sentence is *"a configured ceiling that nothing checks is a comment"* — it was checked, at
 *     the wrong time. This half is not latent at all: it is live the moment the owner answers.
 *
 * SO WHAT IS BUILT IS ENFORCEMENT, NOT POLICY. No number is chosen here, no scope is added, no role
 * is invented, and `enforce` is not read by anything in this change. The bound that is enforced is
 * the one the owner's own config already declares; what changes is that it is now a property of
 * every USE rather than of the moment of issue.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE DISCRIMINATING CASE, WITHOUT WHICH THIS FILE WOULD PASS FOR THE WRONG REASON
 * -------------------------------------------------------------------------------------------------
 *
 * "The gate refuses an over-long emergency grant" is also satisfied by a gate that refuses
 * EVERYTHING. So every refusal below is paired with an ADMITTED control on the same fixture
 * differing only in the thing being measured — the same 1440-minute window admitted as `support`
 * and refused as `emergency`. A one-sided file here would be CLAUDE.md's fixture that cannot tell
 * two readings apart.
 *
 * AND THE REFUSALS ARE KEYED ON THEIR REASON. The HTTP door's enforced refusal is
 * `redirect()->back()` and so is `take()`'s own failure branch and so is a policy refusal: three
 * opposite facts, one status. The cases that drive the door assert the session message and whether
 * the `web` guard actually holds the merchant.
 */
class SupportAccessElevationIsEnforcedAtUseTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $operator;

    private User $secondOperator;

    private User $thirdOperator;

    private User $merchant;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->operator = $this->makePlatformAdmin();
        $this->secondOperator = $this->makePlatformAdmin();
        $this->thirdOperator = $this->makePlatformAdmin();
        $this->merchant = $this->makeMerchant();
        $this->store = $this->makeStore($this->merchant, ['default_language' => 'en']);
        (new User)->flushCache();

        config()->set('support_access.max_duration_minutes', 1440);
        config()->set('support_access.emergency.max_duration_minutes', 240);
        config()->set('support_access.emergency.required_approvals', 2);

        $this->requireTable('support_access_grants');
        $this->requireTable('support_access_approvals');
    }

    /**
     * An emergency grant with its approvals in place, and a window of `$minutes` whatever the
     * configured ceiling says.
     *
     * THE WINDOW IS PLANTED PAST `request()`, DELIBERATELY. `request()` refuses a duration above the
     * ceiling — that bound is already asserted elsewhere and is not what this file measures. What is
     * measured is the gate's behaviour when a row nonetheless presents an over-long window, which is
     * the state a kind flip, a raw write, an older migration or a tightened config all produce.
     * Planting it is the only way to reach that state, and `SupportAccessGrantMechanismTest` plants
     * crossed states the same way for the same reason.
     *
     * MEASURED FROM `requested_at`, NOT FROM `now`, AND THE FIRST DRAFT DID THE OTHER THING AND WAS
     * FLAKY. "A grant running for N minutes" IS `expires_at = requested_at + N` — that is what the
     * issued span means. Planting `now + N` instead makes the span `N` plus however many
     * microseconds elapsed between `request()` and the plant, so a fixture at exactly the ceiling
     * sat marginally OVER it and the gate refused it on some runs and not others. Caught by the
     * issued-span limb the moment it was added, which is the same moving-clock hazard
     * `::test_the_inclusive_boundary_admits_a_grant_at_exactly_its_ceiling` freezes the clock for.
     */
    private function approvedEmergencyGrantRunningFor(int $minutes): SupportAccessGrant
    {
        $grant = SupportAccessGrants::request(
            $this->operator,
            (int) $this->store->id,
            AccessKind::EMERGENCY,
            SupportAccessScope::FULL,
            'Checkout is down for this store and the merchant is unreachable.',
            60
        );

        SupportAccessGrants::decide($grant, $this->secondOperator, SupportAccessApproval::APPROVED);
        SupportAccessGrants::decide($grant, $this->thirdOperator, SupportAccessApproval::APPROVED);

        $grant->forceFill([
            'expires_at' => $grant->requested_at->copy()->addMinutes($minutes),
        ])->save();

        return $grant->fresh();
    }

    private function consentedSupportGrantRunningFor(int $minutes): SupportAccessGrant
    {
        $grant = SupportAccessGrants::request(
            $this->operator,
            (int) $this->store->id,
            AccessKind::SUPPORT,
            SupportAccessScope::FULL,
            'The merchant asked us to look at a failed payout.',
            60
        );

        SupportAccessGrants::consent($grant, $this->merchant);

        $grant->forceFill([
            'expires_at' => $grant->requested_at->copy()->addMinutes($minutes),
        ])->save();

        return $grant->fresh();
    }

    private function allows(): bool
    {
        return SupportAccessGate::allows(
            $this->operator,
            (int) $this->store->id,
            SupportAccessScope::FULL
        );
    }

    // =============================================================================================
    //  THE PREMISE — the fixtures are otherwise live, so a refusal below is the ceiling and
    //  nothing else
    // =============================================================================================

    /**
     * Both fixtures, inside their own kind's ceiling, ARE live.
     *
     * Without this the whole file could be measuring a broken fixture: a planted `expires_at`, a
     * missing approval or an unconsented grant would refuse for a reason that has nothing to do
     * with the bound being added, and every case below would pass while asserting nothing.
     */
    public function test_premise_both_kinds_are_live_inside_their_own_ceiling(): void
    {
        $this->approvedEmergencyGrantRunningFor(240);

        $this->assertTrue(
            $this->allows(),
            'PREMISE: an approved emergency grant at exactly its 240-minute ceiling is not live, so '
            . 'every refusal in this file would be measuring a broken fixture.'
        );

        SupportAccessGrant::query()->delete();

        $this->consentedSupportGrantRunningFor(1440);

        $this->assertTrue(
            $this->allows(),
            'PREMISE: a consented support grant at exactly its 1440-minute ceiling is not live.'
        );
    }

    /**
     * And the grant a real request produces is untouched by the new bound — the bound is monotone.
     *
     * `request()` stamps `expires_at = requested_at + duration` with `duration <= ceiling`, so at
     * every later instant `expires_at <= now + ceiling` still holds. If this case ever reddens, the
     * bound has started refusing grants the mechanism itself issued, which would take support
     * access away rather than confine it.
     */
    public function test_a_grant_issued_through_the_front_door_at_its_ceiling_stays_live(): void
    {
        $grant = SupportAccessGrants::request(
            $this->operator,
            (int) $this->store->id,
            AccessKind::EMERGENCY,
            SupportAccessScope::FULL,
            'Break-glass: the store is down.',
            AccessKind::maxDurationMinutes(AccessKind::EMERGENCY)
        );

        SupportAccessGrants::decide($grant, $this->secondOperator, SupportAccessApproval::APPROVED);
        SupportAccessGrants::decide($grant, $this->thirdOperator, SupportAccessApproval::APPROVED);

        $this->assertTrue(
            $this->allows(),
            'a grant requested for exactly the configured emergency ceiling was refused at the '
            . 'gate, so the bound is off by one and the mechanism now refuses its own grants.'
        );
    }

    // =============================================================================================
    //  1. THE KIND FLIP — an emergency grant may not run on the ordinary ceiling
    // =============================================================================================

    /**
     * THE CASE THIS FILE EXISTS FOR.
     *
     * A 1440-minute window, two valid approvals, nothing revoked and nothing expired. As `emergency`
     * it must be refused, because 1440 is the ORDINARY ceiling and this grant is not ordinary.
     */
    public function test_the_gate_refuses_an_emergency_grant_running_on_the_ordinary_ceiling(): void
    {
        $grant = $this->approvedEmergencyGrantRunningFor(1440);

        // PREMISE: the row really is in the state the case claims -- approved, unexpired, unrevoked.
        $this->assertTrue($grant->isEmergency());
        $this->assertFalse($grant->hasExpired(), 'PREMISE: the planted window is in the future');
        $this->assertFalse($grant->isRevoked());
        $this->assertTrue(
            SupportAccessGate::emergencyIsApproved($grant),
            'PREMISE: the two approvals do not satisfy the approval rule, so a refusal below would '
            . 'be the approvals and not the ceiling.'
        );

        $this->assertFalse(
            $this->allows(),
            'AN EMERGENCY GRANT RAN FOR SIX TIMES ITS CEILING. 1440 minutes is the ORDINARY '
            . 'ceiling; emergency access skips the merchant entirely and `config/support_access` '
            . 'gives it 240. The shorter ceiling is one of the two properties that make emergency '
            . 'access "higher" in the only sense this platform can express, and it was stamped at '
            . 'creation and never read again.'
        );
    }

    /**
     * THE DISCRIMINATING CONTROL: the SAME window, admitted as `support`.
     *
     * This is what separates "the ceiling is enforced per kind" from "the gate refuses a planted
     * window", and a mutation that bounds both kinds by the shorter number is caught here and
     * nowhere else.
     */
    public function test_the_same_window_is_admitted_for_an_ordinary_support_grant(): void
    {
        $this->consentedSupportGrantRunningFor(1440);

        $this->assertTrue(
            $this->allows(),
            'a consented SUPPORT grant with a 1440-minute window was refused. 1440 is exactly the '
            . 'ordinary ceiling, so the new bound is being applied with the emergency number to '
            . 'both kinds -- which takes ordinary support access away instead of confining the '
            . 'break-glass path.'
        );
    }

    /**
     * And the flip itself, performed the way `$fillable` permits, rather than asserted about.
     *
     * `kind` is mass-assignable, so this is the shape a future update route would produce. The
     * grant keeps its consent AND gains nothing from it: as `emergency` it is judged on approvals,
     * which it has, and on the emergency ceiling, which it exceeds.
     */
    public function test_a_support_grant_flipped_to_emergency_does_not_keep_the_longer_window(): void
    {
        $grant = $this->consentedSupportGrantRunningFor(1440);

        $this->assertTrue($this->allows(), 'PREMISE: the support grant is live before the flip');

        $grant->update(['kind' => AccessKind::EMERGENCY]);

        foreach ([$this->secondOperator, $this->thirdOperator] as $approver) {
            SupportAccessApproval::create([
                'grant_id' => (int) $grant->id,
                'approver_id' => (int) $approver->id,
                'decision' => SupportAccessApproval::APPROVED,
                'decided_at' => Carbon::now(),
            ]);
        }

        $this->assertTrue(
            SupportAccessGate::emergencyIsApproved($grant->fresh()),
            'PREMISE: the flipped grant carries its two approvals, so the refusal below is the '
            . 'ceiling rather than the approval rule.'
        );

        $this->assertFalse(
            $this->allows(),
            'A GRANT REQUESTED AS ORDINARY SUPPORT AND FLIPPED TO EMERGENCY KEPT ITS 24-HOUR '
            . 'WINDOW. That is the whole of what the flip buys -- the approval rule still applies '
            . 'to it -- so the window is the thing that had to be re-derived from the kind at the '
            . 'point of use.'
        );
    }

    // =============================================================================================
    //  2. THE OWNER'S TIGHTENING — answering question 2b downwards must bind live grants
    // =============================================================================================

    /**
     * The owner lowers the emergency ceiling. Every grant already issued must feel it.
     *
     * This half is NOT latent: `emergency.max_duration_minutes` ships as a placeholder and the
     * owner answering it is the expected course of events. With the only reader at creation time, a
     * tightening applied to nothing that existed — which is the opposite of what tightening a
     * ceiling means.
     */
    public function test_lowering_the_emergency_ceiling_binds_a_grant_that_was_already_issued(): void
    {
        $this->approvedEmergencyGrantRunningFor(240);

        $this->assertTrue($this->allows(), 'PREMISE: the grant is live under the 240-minute ceiling');

        config()->set('support_access.emergency.max_duration_minutes', 60);

        $this->assertFalse(
            $this->allows(),
            'THE OWNER LOWERED THE EMERGENCY CEILING AND A LIVE GRANT KEPT ITS OLD WINDOW. '
            . '`emergency.max_duration_minutes` is a placeholder awaiting owner question 2b; if '
            . 'answering it only binds grants issued afterwards, the answer does not apply to the '
            . 'access that is live when it is given.'
        );
    }

    /** The same tightening must not touch the ordinary path, whose own ceiling did not move. */
    public function test_lowering_the_emergency_ceiling_leaves_ordinary_support_access_alone(): void
    {
        $this->consentedSupportGrantRunningFor(1440);

        config()->set('support_access.emergency.max_duration_minutes', 60);

        $this->assertTrue(
            $this->allows(),
            'tightening the EMERGENCY ceiling refused an ordinary support grant, so the two '
            . 'ceilings are not being read per kind.'
        );
    }

    /**
     * AN UNUSABLE CEILING REFUSES RATHER THAN MEANING "NO LIMIT".
     *
     * `AccessKind::maxDurationMinutes()` floors at 0 precisely so a deleted key cannot read as
     * unbounded, and `request()` refuses below 1. The point of use must agree: a config file that
     * failed to load must not turn every live emergency grant into a permanent one.
     */
    public function test_an_unusable_emergency_ceiling_refuses_at_the_point_of_use(): void
    {
        $this->approvedEmergencyGrantRunningFor(240);

        $this->assertTrue($this->allows(), 'PREMISE: live before the key is removed');

        config()->set('support_access.emergency.max_duration_minutes', null);

        $this->assertFalse(
            $this->allows(),
            'A DELETED EMERGENCY CEILING ADMITTED A LIVE GRANT. `(int) null` is 0 and a 0-minute '
            . 'entitlement must refuse; the alternative reading turns a missing config key into '
            . 'permanent break-glass access, which is the failure mode the whole file is written '
            . 'against.'
        );
    }

    // =============================================================================================
    //  2b. THE TWO BRANCHES A MOVING CLOCK AND A PRIVATE CALLER HID — both added after a
    //      SURVIVING MUTATION
    // =============================================================================================

    /**
     * THE BOUND IS INCLUSIVE, AND ONLY A FROZEN CLOCK CAN SAY SO.
     *
     * ADDED AFTER A SURVIVING MUTATION. Changing `lessThanOrEqualTo()` to `lessThan()` in
     * `SupportAccessGate::withinKindCeiling()` passed all ten cases of this file. The reason is that
     * a grant issued for exactly the ceiling has `expires_at == now + ceiling` only at the instant
     * it is issued, and a running test takes microseconds to reach the gate -- by which point `now +
     * ceiling` is strictly later and both operators agree. So the off-by-one that would make the
     * mechanism refuse a grant requested for precisely the configured maximum was unpinned, and the
     * "front door at its ceiling" case above cannot pin it either, for the same reason.
     *
     * `Carbon::setTestNow()` makes the equality reachable, which is the whole point of this case.
     * It is the boundary a support engineer actually hits: the operator screen offers the ceiling as
     * the maximum, so "ask for the longest allowed" is the common request, not an edge case.
     */
    public function test_the_inclusive_boundary_admits_a_grant_at_exactly_its_ceiling(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-05 10:00:00'));

        try {
            $grant = SupportAccessGrants::request(
                $this->operator,
                (int) $this->store->id,
                AccessKind::EMERGENCY,
                SupportAccessScope::FULL,
                'Break-glass at exactly the ceiling.',
                AccessKind::maxDurationMinutes(AccessKind::EMERGENCY)
            );

            SupportAccessGrants::decide($grant, $this->secondOperator, SupportAccessApproval::APPROVED);
            SupportAccessGrants::decide($grant, $this->thirdOperator, SupportAccessApproval::APPROVED);

            // PREMISE: the clock really is frozen, so `expires_at` is EXACTLY the boundary and this
            // case is measuring the comparison rather than a few elapsed microseconds.
            $this->assertTrue(
                $grant->fresh()->expires_at->equalTo(
                    Carbon::now()->addMinutes(AccessKind::maxDurationMinutes(AccessKind::EMERGENCY))
                ),
                'PREMISE: the clock is not frozen, so the boundary is not exact and a strict '
                . 'comparison would pass this case as well -- which is the gap it was written for.'
            );

            $this->assertTrue(
                $this->allows(),
                'A GRANT REQUESTED FOR EXACTLY THE CONFIGURED EMERGENCY CEILING WAS REFUSED. The '
                . 'operator screen offers the ceiling as the maximum, so this is the ordinary '
                . 'request and not an edge case: a strict bound here makes the mechanism refuse its '
                . 'own grants.'
            );

            // And one minute past the boundary is refused, so the case above is not satisfied by a
            // bound that admits everything.
            $grant->forceFill([
                'expires_at' => Carbon::now()->addMinutes(
                    AccessKind::maxDurationMinutes(AccessKind::EMERGENCY) + 1
                ),
            ])->save();

            $this->assertFalse(
                $this->allows(),
                'one minute beyond the ceiling was admitted, so the bound is not being applied at '
                . 'all and the inclusive assertion above proves nothing.'
            );
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * `withinKindCeiling()` IS PUBLIC, SO ITS OWN NULL BRANCH NEEDS ITS OWN CASE.
     *
     * ADDED AFTER A SURVIVING MUTATION. Deleting the `expires_at === null` guard passed every case,
     * because `grantIsActive()` asks `hasExpired()` first and that already treats null as expired --
     * so inside the gate the branch is unreachable. It is not unreachable for a CALLER: the method
     * is public, and a future door asking "is this grant still entitled to its window" directly
     * would, without the guard, dereference null and raise an Error rather than refuse.
     *
     * A null `expires_at` must mean EXPIRED and never "no ceiling applies" -- the model's own
     * `hasExpired()` makes the same choice for the same reason, and names the hand-edited and
     * older-migration rows that can present it despite the NOT NULL column.
     */
    public function test_the_ceiling_predicate_refuses_a_grant_with_no_expiry_when_asked_directly(): void
    {
        $grant = $this->approvedEmergencyGrantRunningFor(60);

        $this->assertTrue(
            SupportAccessGate::withinKindCeiling($grant),
            'PREMISE: the predicate admits this grant before the expiry is cleared.'
        );

        /*
         * IN MEMORY, NOT PERSISTED -- AND THE ATTEMPT TO PERSIST IT IS ITSELF A MEASUREMENT.
         * `->save()` here fails with *"NOT NULL constraint failed:
         * support_access_grants.expires_at"*, so the schema really does hold the column the model
         * claims it does. The state this case is about is therefore the one `hasExpired()`'s own
         * docblock names -- a row from an older migration, or a hand-edited one, PRESENTING null to
         * PHP -- and the predicate reads the attribute, so setting it is exactly that state and
         * nothing is claimed about the table that is not true.
         */
        $grant->setAttribute('expires_at', null);

        $this->assertFalse(
            SupportAccessGate::withinKindCeiling($grant),
            'A GRANT WITH NO EXPIRY SATISFIED THE CEILING PREDICATE WHEN ASKED DIRECTLY. Null must '
            . 'read as expired, never as "no ceiling applies": the opposite reading turns a '
            . 'hand-edited or older-migration row into permanent break-glass access.'
        );

        /*
         * AND THE SAME FOR `requested_at`, WHICH THE ISSUED-SPAN LIMB READS. Added after the
         * mutation that deleted this guard survived: no other case reaches the state, because the
         * column is NOT NULL and `request()` always stamps it. Without the guard the limb
         * dereferences null and raises an Error instead of refusing -- and since that limb is the
         * one bounding the TOTAL window, a row presenting null would otherwise carry the whole
         * escalation back.
         */
        $spanless = $this->approvedEmergencyGrantRunningFor(60);
        $spanless->setAttribute('requested_at', null);

        $this->assertFalse(
            SupportAccessGate::withinKindCeiling($spanless),
            'A GRANT WITH NO REQUEST TIME SATISFIED THE CEILING PREDICATE. `requested_at` is what '
            . 'the issued-span limb measures against, so a null there must refuse rather than skip '
            . 'the limb that bounds the total window.'
        );

        // And an unknown kind has no ceiling to be inside of.
        $this->assertFalse(
            SupportAccessGate::withinKindCeiling(
                $this->approvedEmergencyGrantRunningFor(60)->forceFill(['kind' => 'escalated'])
            ),
            'an unknown kind satisfied the ceiling predicate; the ceiling is a property OF the '
            . 'kind, so a kind the vocabulary does not contain cannot have one.'
        );

        $this->assertFalse(
            SupportAccessGate::withinKindCeiling(null),
            'a null grant satisfied the ceiling predicate.'
        );
    }

    // =============================================================================================
    //  2c. THE SLIDING WINDOW — found by applying the `tenant-authz-reviewer` checklist TO THE FIX
    // =============================================================================================

    /**
     * A CEILING ON THE REMAINING LIFE IS NOT A CEILING ON THE ACCESS. Found adversarially against
     * the first version of `withinKindCeiling()`, which bounded `expires_at` against `now` alone.
     *
     * THE PATH. Whoever can write `expires_at` — it is `$fillable`, which is what made the kind
     * flip reachable in the first place — can keep an emergency grant alive indefinitely WITHOUT
     * ever breaching a "no more than 240 minutes left" rule: slide the expiry forward in steps, and
     * at every instant the remaining life is inside the ceiling while the TOTAL window grows
     * without bound. The first version of the fix turned a one-write escalation (set 1440) into a
     * repeated-write escalation and called the ceiling enforced, which is the half-fix this
     * project's review step exists to catch — two of the last four defects here were IN THE FIX.
     *
     * So the bound has two limbs and they answer different questions: *was the window this grant
     * carries one the kind could have been issued?* (`expires_at <= requested_at + ceiling`) and
     * *does it still have no more than the ceiling left?* (`expires_at <= now + ceiling`). The
     * slide satisfies the second and breaches the first; a forged far-future `expires_at` on a fresh
     * row breaches both; and a row whose `requested_at` was ALSO slid forward to cover the span
     * breaches the second, which is why neither limb is redundant.
     */
    public function test_sliding_the_expiry_forward_cannot_outlast_the_emergency_ceiling(): void
    {
        $ceiling = AccessKind::maxDurationMinutes(AccessKind::EMERGENCY);
        $issued = Carbon::parse('2026-12-05 09:00:00');

        Carbon::setTestNow($issued);

        try {
            $grant = SupportAccessGrants::request(
                $this->operator,
                (int) $this->store->id,
                AccessKind::EMERGENCY,
                SupportAccessScope::FULL,
                'Break-glass: the store is down.',
                $ceiling
            );

            SupportAccessGrants::decide($grant, $this->secondOperator, SupportAccessApproval::APPROVED);
            SupportAccessGrants::decide($grant, $this->thirdOperator, SupportAccessApproval::APPROVED);

            $this->assertTrue($this->allows(), 'PREMISE: the grant is live when issued');

            // Most of the window has run. The grant is STILL LIVE -- this is the control that makes
            // the refusal below about the slide and not about the clock having moved.
            Carbon::setTestNow($issued->copy()->addMinutes($ceiling - 40));

            $this->assertTrue(
                $this->allows(),
                'CONTROL: the untouched grant stopped being live 40 minutes before its expiry, so '
                . 'the refusal below would be the clock rather than the slide.'
            );

            // THE SLIDE. Remaining life is put back to exactly the ceiling, which the
            // remaining-life limb alone permits -- and can be repeated for ever.
            $grant->update(['expires_at' => Carbon::now()->addMinutes($ceiling)]);

            $this->assertTrue(
                $grant->fresh()->expires_at->lessThanOrEqualTo(Carbon::now()->addMinutes($ceiling)),
                'PREMISE: the slid grant satisfies the remaining-life limb, so this case measures '
                . 'the issued-span limb and would pass for the wrong reason otherwise.'
            );

            $this->assertFalse(
                $this->allows(),
                'AN EMERGENCY GRANT WAS KEPT ALIVE PAST ITS CEILING BY SLIDING ITS EXPIRY. A bound '
                . 'on the REMAINING life is not a bound on the access: each slide is individually '
                . 'legal and the total window grows without limit, so a 240-minute break-glass '
                . 'grant runs for days. The issued span -- `expires_at` against `requested_at` -- '
                . 'is the limb that closes it.'
            );
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * The other direction, so neither limb is redundant: sliding `requested_at` forward too — which
     * makes the SPAN legal again — is still refused, by the remaining-life limb.
     */
    public function test_sliding_the_request_time_forward_as_well_is_still_refused(): void
    {
        $ceiling = AccessKind::maxDurationMinutes(AccessKind::EMERGENCY);

        $grant = $this->approvedEmergencyGrantRunningFor(60);

        // A span of exactly the ceiling -- legal on its own -- but ending far in the future.
        $grant->update([
            'requested_at' => Carbon::now()->addDays(2),
            'expires_at' => Carbon::now()->addDays(2)->addMinutes($ceiling),
        ]);

        $this->assertTrue(
            $grant->fresh()->expires_at->diffInMinutes($grant->fresh()->requested_at, true) <= $ceiling,
            'PREMISE: the issued span is inside the ceiling, so this case measures the '
            . 'remaining-life limb.'
        );

        $this->assertFalse(
            $this->allows(),
            'A GRANT WHOSE WHOLE WINDOW WAS MOVED TWO DAYS INTO THE FUTURE WAS ADMITTED. Its span '
            . 'is legal, so the issued-span limb permits it; the remaining-life limb is what refuses '
            . 'a grant that still has two days and four hours to run.'
        );
    }

    // =============================================================================================
    //  3. THE LIVE DOOR — the elevation is enforced where access is actually taken
    // =============================================================================================

    /**
     * ENFORCED AT THE DOOR, NOT ONLY IN THE PREDICATE.
     *
     * CLAUDE.md: a check that no door consults is the thing this requirement's own row complains
     * about. So the over-long emergency grant is driven through `GET store/{id}/login-with-admin`
     * with enforcement ON, and the assertions are the session MESSAGE and whether the `web` guard
     * ended up holding the merchant — never the status, because the enforced refusal, `take()`'s
     * own failure and a policy refusal are all `redirect()->back()`.
     */
    public function test_the_impersonation_door_refuses_an_emergency_grant_beyond_its_ceiling(): void
    {
        config()->set('support_access.enforce', true);

        $this->approvedEmergencyGrantRunningFor(1440);

        $response = $this->actingAs($this->operator)
            ->get(route('login.with.admin', Crypt::encrypt($this->merchant->id)));

        $response->assertSessionHas('error');

        $this->assertStringContainsString(
            'consent',
            (string) session('error'),
            'the door refused for some other reason than the support-access gate; a 302 from a '
            . 'missing row and a 302 from the gate are the same status and opposite facts.'
        );

        $this->assertSame(
            (int) $this->operator->id,
            (int) auth()->id(),
            'THE DOOR ADMITTED AN EMERGENCY GRANT RUNNING SIX TIMES ITS CEILING -- the `web` guard '
            . 'now holds the MERCHANT. The predicate refusing while the door admits is exactly the '
            . 'failure CLAUDE.md records: a handler-level check nothing consults.'
        );
    }

    /** The control: inside the emergency ceiling, the same door admits — so the refusal is the bound. */
    public function test_the_impersonation_door_admits_an_emergency_grant_inside_its_ceiling(): void
    {
        config()->set('support_access.enforce', true);

        $this->approvedEmergencyGrantRunningFor(240);

        $response = $this->actingAs($this->operator)
            ->get(route('login.with.admin', Crypt::encrypt($this->merchant->id)));

        $response->assertRedirect('dashboard');

        $this->assertSame(
            (int) $this->merchant->id,
            (int) auth()->id(),
            'CONTROL: an approved emergency grant inside its own ceiling was refused at the door, '
            . 'so the case above proves nothing -- the door refuses every emergency grant.'
        );
    }
}
