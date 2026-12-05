<?php

namespace Tests\Unit\Support;

use App\Support\SupportAccess\SupportAccessScope;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `SUPPORT-005` — «بصلاحيات أعلى»: THE MEASUREMENT THAT MAKES THIS LIMB THE OWNER'S.
 * =================================================================================================
 *
 * THE QUESTION, verbatim from `SUPPORT-005`'s next action: *"Decide whether «بصلاحيات أعلى»
 * requires an elevated permission set distinct from the five existing scopes — today it does not
 * have one, and that is the half of this requirement nothing implements."*
 *
 * THE ANSWER IS THAT IT CANNOT BE BUILT HERE, AND THAT IS A MEASUREMENT RATHER THAN A PREFERENCE.
 * Two facts, each asserted below, close off both ways engineering could have invented it:
 *
 * **1. THERE IS NOTHING ABOVE `full`, SO A SIXTH SCOPE CANNOT BE HIGHER.** `SupportAccessScope`'s
 * `covers()` makes `full` satisfy every request, and `coversImpersonation()` admits `full` alone —
 * because `StoreController::LoginWithAdmin` reaches `Impersonate::take()`, which signs the operator
 * in **as** the merchant through the `web` guard. From that moment the session holds every
 * permission the merchant holds and `getCurrentStore()` answers for the merchant's store
 * everywhere. No filter in that path could confine it. So within a merchant's tenant `full` is the
 * **maximum of the lattice**: a scope that authorised more would have to authorise more than the
 * merchant themselves can do, which is not a support capability at all.
 *
 * **2. THERE IS NO ROLE OR PERMISSION TO BIND AN ELEVATION TO.** The permission vocabulary contains
 * exactly two support names — `Manage Support Ticket` and `Delete Support Ticket` — and both are
 * **merchant-tenant** permissions on the merchant's own helpdesk, granted to the `admin` role every
 * merchant holds. There is no platform support permission of any kind, and `config/support_access`'s
 * own `approver_permission` ships `null` with the reason stated in the file: *"there is no 'support
 * lead' or 'security officer' role in `roles`, and inventing one would be inventing an org chart."*
 *
 * SO WHAT IS LEFT FOR «أعلى» TO MEAN, and why only the owner can say. Three readings, and the
 * platform can express exactly one of them:
 *
 *   (a) **higher than ORDINARY support access** — which emergency access already is, structurally:
 *       it is authorised by N distinct approvals **instead of** merchant consent, its ceiling is
 *       240 minutes against 1440, the grantee's own approval never counts, and one decline is
 *       fatal. This reading is **delivered**, and the second assertion below pins the two
 *       properties that make it so.
 *   (b) **a larger slice of the merchant's data** — impossible, by fact 1: `full` already is
 *       everything the merchant is.
 *   (c) **platform-level capabilities an emergency responder holds and ordinary support does not**
 *       — e.g. reading another tenant's audit trail, suspending a store, forcing a password reset.
 *       That is an org chart and a commercial decision about what a support organisation this
 *       platform does not yet have is allowed to do. Engineering may not write it: the standing
 *       rule at the top of `OWNER-DECISION-PACKAGE.md` forbids inventing authorization policy, and
 *       `SUPPORT-005`'s own row already assigns *"whether «بصلاحيات أعلى» means an elevated
 *       permission set"* to the owner.
 *
 * NOTHING IS BUILT UNDER THIS FILE. It exists so that the measurement cannot decay: the day a
 * capability above `full` exists, or a platform support role appears, these cases redden and
 * whoever added it has to decide whether it is the elevation `SUPPORT-005` asks for.
 *
 * -------------------------------------------------------------------------------------------------
 *  2026-12-05 — READING (a) IS NOW ENFORCED AT THE POINT OF USE, AND (b) AND (c) ARE UNCHANGED
 * -------------------------------------------------------------------------------------------------
 *
 * This file called reading (a) *delivered* and pinned its two properties — N distinct approvals
 * instead of consent, and a 240-minute ceiling against 1440. ONE OF THE TWO WAS ONLY RECORDED. The
 * approval half was re-evaluated on every door hit (`SupportAccessGate::emergencyIsApproved()`, so a
 * later decline ends live access); the CEILING half was stamped once by
 * `SupportAccessGrants::request()` into `expires_at` and read again by nothing — measured, three
 * callers of `AccessKind::maxDurationMinutes()` and not one of them at a point of use. So the
 * shorter ceiling was a number in a column, which is the failure `SUPPORT-005`'s own row names one
 * clause earlier, and two states reached a longer window than the kind allows: a `kind` flip
 * (`$fillable`) carrying the ordinary 1440-minute window onto the break-glass path, and the owner
 * answering question 2b downwards, which bound nothing already issued.
 *
 * `SupportAccessGate::withinKindCeiling()` now re-derives the kind's ceiling on every use, in two
 * limbs — the issued span and the remaining life — and
 * `tests/Feature/Support/SupportAccessElevationIsEnforcedAtUseTest` drives it.
 *
 * THAT CHANGES NOTHING THIS FILE MEASURES, which is why these cases stand unedited. No scope was
 * added, no config key, no role, no capability: reading (b) is still impossible by fact 1 and
 * reading (c) is still the OWNER'S. What changed is that the only reading this platform can express
 * is now a property of every USE rather than of the moment of issue — enforcement of a bound the
 * owner's own config already declares, not a choice about what that bound should be.
 *
 * `J30` IS NOT THIS. Its 2026-11-30 answer — *"Measure first, then enforce."* — settled whether
 * ordinary support access is enforced at the door, and `SUPPORT-005`'s row says so explicitly:
 * *"Do not read the 2026-11-30 `J30` answer as covering either."* Emergency access is the path that
 * does not ask the merchant, so neither the consent screen nor the enforcement question touches it.
 */
final class SupportAccessElevationCeilingTest extends TestCase
{
    use StripsSourceComments;

    /**
     * FACT 1 — `full` is the maximum of the lattice, so no sixth scope can be *higher*.
     */
    #[Test]
    public function test_full_covers_every_scope_so_nothing_can_sit_above_it(): void
    {
        $scopes = SupportAccessScope::all();

        $this->assertNotSame([], $scopes, 'premise: the vocabulary is non-empty');
        $this->assertContains(SupportAccessScope::FULL, $scopes, 'premise: `full` is in the vocabulary');

        foreach ($scopes as $scope) {
            $this->assertTrue(
                SupportAccessScope::covers(SupportAccessScope::FULL, $scope),
                "`full` does not cover `{$scope}`, so the lattice now has something ABOVE full and "
                . 'the measurement behind escalating «بصلاحيات أعلى» -- that no scope can be '
                . 'higher than being the merchant -- no longer holds. Decide whether this new '
                . 'scope IS the elevation SUPPORT-005 asks for.'
            );
        }
    }

    /**
     * And the converse: no scope covers `full` except `full`, so `full` is a strict maximum rather
     * than one of several mutually-covering names.
     *
     * CLAUDE.md's ninth way a test passes for the wrong reason is a fixture that cannot tell two
     * readings apart. "Everything covers everything" would satisfy the case above and mean the
     * scope column is decorative; this case is what separates the two.
     */
    #[Test]
    public function test_no_narrow_scope_covers_full(): void
    {
        foreach (SupportAccessScope::all() as $scope) {
            if ($scope === SupportAccessScope::FULL) {
                continue;
            }

            $this->assertFalse(
                SupportAccessScope::covers($scope, SupportAccessScope::FULL),
                "`{$scope}` now satisfies a request for `full`, which makes the scope column "
                . 'decorative: a merchant consenting to one slice would be consenting to '
                . 'everything.'
            );

            $this->assertFalse(
                SupportAccessScope::coversImpersonation($scope),
                "`{$scope}` now admits impersonation. Impersonate::take() signs the operator in AS "
                . 'the merchant, so a narrow scope that admitted it would appear in the consent '
                . 'prompt as a narrow request and deliver a total one.'
            );
        }
    }

    /**
     * FACT 2 — no elevated permission set exists for the grantee to hold.
     *
     * Asked of the configuration rather than of prose: `config/support_access.php` describes
     * emergency access with an approval count, an approver permission (for the APPROVERS, not the
     * grantee) and a shorter ceiling. A key granting the grantee anything extra would be the
     * elevation, and there is none.
     */
    #[Test]
    public function test_the_emergency_block_grants_the_grantee_no_extra_capability(): void
    {
        $emergency = config('support_access.emergency');

        $this->assertIsArray($emergency, 'premise: the emergency block exists');

        $keys = array_keys($emergency);
        sort($keys);

        $this->assertSame(
            ['approver_permission', 'max_duration_minutes', 'required_approvals'],
            $keys,
            'THE EMERGENCY BLOCK HAS GAINED A KEY. The measurement behind escalating '
            . '«بصلاحيات أعلى» is that an emergency grant differs from an ordinary one ONLY by its '
            . 'approval route and its shorter ceiling -- `required_approvals` and '
            . '`approver_permission` are both about who APPROVES, not about what the grantee may '
            . 'do. A new key may be the elevation this requirement asks for, in which case the '
            . 'owner decision has been taken and this file should say by whom. Found: '
            . json_encode($keys)
        );

        $this->assertNull(
            $emergency['approver_permission'],
            'A PERMISSION NAME HAS BEEN SET FOR EMERGENCY APPROVERS. config/support_access.php '
            . 'ships null with its reason stated -- there is no support-lead role in `roles` to '
            . 'name. Setting it answers owner question 5, which SUPPORT-005 records as open.'
        );

        $this->assertIsNumeric($emergency['max_duration_minutes']);
        $this->assertIsNumeric(config('support_access.max_duration_minutes'));

        $this->assertLessThan(
            (float) config('support_access.max_duration_minutes'),
            (float) $emergency['max_duration_minutes'],
            'THE EMERGENCY CEILING IS NO LONGER SHORTER THAN THE ORDINARY ONE. That is one of the '
            . 'two properties that make emergency access "higher" in the only sense this platform '
            . 'can express -- a path that skips the merchant and lasts less long.'
        );
    }

    /**
     * There is no elevated SCOPE either — the emergency block declares no vocabulary of its own, so
     * an emergency grant draws from the same five names as an ordinary one.
     */
    #[Test]
    public function test_emergency_access_draws_from_the_same_five_scopes(): void
    {
        $this->assertNull(
            config('support_access.emergency.scopes'),
            'AN EMERGENCY-ONLY SCOPE VOCABULARY HAS APPEARED. That is exactly the elevated '
            . 'permission set SUPPORT-005 asks about, and it is an owner decision -- it says what '
            . 'a support organisation this platform does not yet have is allowed to do.'
        );

        $this->assertCount(
            5,
            SupportAccessScope::all(),
            'the five scopes are now a different number. SUPPORT-005 asks whether an elevated set '
            . 'is needed "distinct from the five existing scopes"; a sixth is either that set or a '
            . 'widening of the ordinary one, and which it is cannot be read off the count.'
        );
    }

    /**
     * THE SECOND HALF OF FACT 2, over the source: the only support permission names in the
     * application are the merchant's own helpdesk ones.
     *
     * COMMENTS ARE STRIPPED. CLAUDE.md §3 records eight occasions where a census was satisfied or
     * broken by prose about the thing it measures, and this file's own docblock spells both names
     * out.
     */
    #[Test]
    public function test_there_is_no_platform_level_support_permission_to_elevate_to(): void
    {
        $vocabulary = $this->sourceWithoutComments('app/Models/Utility.php');

        preg_match_all(
            '/[\'"]((?:Manage|Create|Edit|Delete|View)[^\'"]*Support[^\'"]*)[\'"]/i',
            $vocabulary,
            $matches
        );

        $names = array_values(array_unique($matches[1]));
        sort($names);

        /*
         * TWO NAMES, NOT ONE -- MEASURED, AND THE FIRST DRAFT GUESSED. `Delete Support Ticket`
         * sits beside `Manage Support Ticket` in the same vocabulary, and both are the MERCHANT's
         * own helpdesk. A guess that happens to be short by one is still a census that disagrees
         * with the table it claims to cover, which is why this list came out of the file rather
         * than out of the sentence above it.
         */
        $this->assertSame(
            ['Delete Support Ticket', 'Manage Support Ticket'],
            $names,
            'THE SUPPORT PERMISSION VOCABULARY HAS CHANGED. Both declared names are the '
            . 'MERCHANT\'s own helpdesk permissions, granted to the `admin` role every merchant '
            . 'holds -- neither is a platform support capability, which is why there is nothing for '
            . '«بصلاحيات أعلى» to be higher THAN. A new name here may be the elevation, and '
            . 'whether it is is the owner\'s to say. Found: ' . json_encode($names)
        );
    }
}
