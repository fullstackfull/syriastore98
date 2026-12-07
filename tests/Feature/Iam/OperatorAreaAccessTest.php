<?php

namespace Tests\Feature\Iam;

use App\Models\Setting;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Support\Iam\OperatorAreaAccess;
use App\Support\Iam\OperatorAreas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `IAM-001` — FINE-GRAINED AREAS FOR SUPER ADMIN STAFF, DRIVEN IN BOTH DIRECTIONS.
 * =================================================================================================
 *
 * THE REQUIREMENT, VERBATIM: «صلاحيات دقيقة لموظفي Super Admin.» Measured before a line was
 * written: operator access was BINARY. Every operator-gated route's only test is
 * `UserPolicy::isOperator()` — a string comparison on `users.type` — so an account that could read
 * platform revenue could also decommission a Lynomia link, and nothing could express "this person
 * handles verification and nothing else".
 *
 * WHAT THIS FILE IS MOSTLY ABOUT IS THE DEFAULT, NOT THE FEATURE. A control that defaults to
 * "deny unless granted" would have locked the platform's own operator out of their product the day
 * it merged, and `GAP-460` records this project paying for that shape once already. So the first
 * two cases assert that an unrestricted operator — every operator today — still reaches everything,
 * and they would fail if a later change inverted the default.
 *
 * THE REFUSALS ARE KEYED ON THE REASON. CLAUDE.md: a missing row and a gate both answer 302, so a
 * status code cannot tell them apart. `OperatorAreaAccess::restrict()` returns one of three
 * reason strings, and each case below names the one it expects.
 *
 * AND THE HANDLER IS CALLED BOTH WAYS. CLAUDE.md: *"A HANDLER-LEVEL CHECK BEHIND AN `abort()`ING
 * MIDDLEWARE IS INVISIBLE TO AN HTTP TEST"* — `PlanController::planDisable` admitted a `Customer`
 * typed `super admin` behind a gate whose HTTP tests were green. `OperatorAccessDoorsTest` drives
 * the HTTP route; this file drives the predicate and the writer directly.
 */
class OperatorAreaAccessTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** THE DEFAULT, AND THE MOST IMPORTANT CASE IN THE FILE: nothing changed for an operator. */
    public function test_an_unrestricted_operator_reaches_every_declared_area(): void
    {
        $operator = $this->makePlatformAdmin();

        $this->assertNull(OperatorAreaAccess::restrictionFor($operator), 'the fixture is not unrestricted');

        foreach (OperatorAreas::AREAS as $area) {
            $this->assertTrue(
                OperatorAreaAccess::permits($operator, $area),
                'an unrestricted operator was refused ' . $area
            );
        }
    }

    /** And a path this control does not govern is permitted rather than refused. */
    public function test_a_path_with_no_area_is_not_refused(): void
    {
        $operator = $this->makePlatformAdmin();

        $this->assertTrue(OperatorAreaAccess::permits($operator, null));
        $this->assertTrue(OperatorAreaAccess::permits($operator, 'not-an-area'));
    }

    /** A non-operator is refused here too, so the predicate is honest read on its own. */
    public function test_a_non_operator_is_refused_every_area(): void
    {
        $merchant = User::factory()->create(['type' => 'admin', 'created_by' => null]);

        foreach (OperatorAreas::AREAS as $area) {
            $this->assertFalse(OperatorAreaAccess::permits($merchant, $area), $area);
        }

        $this->assertFalse(OperatorAreaAccess::permits(null, 'analytics'));
        $this->assertFalse(OperatorAreaAccess::permits('super admin', 'analytics'));
    }

    /** THE FEATURE: a scoped account reaches its areas and nothing else. */
    public function test_a_restricted_operator_reaches_only_its_areas(): void
    {
        $actor = $this->makePlatformAdmin();
        $staff = $this->makePlatformAdmin();

        $this->assertNull(OperatorAreaAccess::restrict($actor, $staff, ['verification', 'incidents']));

        $fresh = $staff->fresh();

        $this->assertSame(['verification', 'incidents'], OperatorAreaAccess::restrictionFor($fresh));

        $this->assertTrue(OperatorAreaAccess::permits($fresh, 'verification'));
        $this->assertTrue(OperatorAreaAccess::permits($fresh, 'incidents'));

        foreach (['analytics', 'revenue', 'stores', 'approvals', 'feature-control'] as $denied) {
            $this->assertFalse(OperatorAreaAccess::permits($fresh, $denied), $denied);
        }
    }

    /**
     * THE AREA THAT CANNOT BE GRANTED, DRIVEN AGAINST A STORED SET THAT NAMES IT.
     *
     * Two independent things refuse it — `OperatorAreas::normalise()` drops it on the way in, and
     * `permits()` refuses it whatever the row says. They are NOT two guards covering for each
     * other, which is the shape CLAUDE.md warns about, because this case writes the row RAW, past
     * the normaliser, so the second guard is the only one that can be answering.
     */
    public function test_the_self_governing_area_cannot_be_granted_even_by_a_hand_written_row(): void
    {
        $staff = $this->makePlatformAdmin();

        Setting::create([
            'name' => 'operator_areas.' . $staff->id,
            'value' => json_encode(['analytics', OperatorAreas::SELF_GOVERNING]),
            'store_id' => null,
            'created_by' => '1',
        ]);

        $fresh = $staff->fresh();

        $this->assertTrue(OperatorAreaAccess::permits($fresh, 'analytics'), 'the row did not take effect');
        $this->assertFalse(
            OperatorAreaAccess::permits($fresh, OperatorAreas::SELF_GOVERNING),
            'a hand-written row granted the un-grantable area'
        );
    }

    /**
     * THE READ PATH KEEPS A DECLARED-BUT-RESERVED AREA, SO THE RESERVATION IS WHAT REFUSES IT.
     *
     * This case exists because of a MUTATION SURVIVOR. While `storedFor()` read the row through
     * `OperatorAreas::normalise()`, a stored set could never contain `operator-access`, so
     * `permits()`'s reservation of that area was never the thing answering and deleting it left
     * every test green -- two guards covering for each other in this slice's own code. The read
     * path is now `recognise()`, which keeps any DECLARED area, and this assertion is what makes
     * collapsing it back a RED SUITE rather than a surviving mutant nobody runs.
     */
    public function test_the_read_path_preserves_a_reserved_area_so_the_reservation_is_observable(): void
    {
        $staff = $this->makePlatformAdmin();

        Setting::create([
            'name' => 'operator_areas.' . $staff->id,
            'value' => json_encode([OperatorAreas::SELF_GOVERNING, 'analytics']),
            'store_id' => null,
            'created_by' => '1',
        ]);

        $this->assertSame(
            ['analytics', OperatorAreas::SELF_GOVERNING],
            OperatorAreaAccess::restrictionFor($staff->fresh()),
            'the reader dropped the reserved area, which makes the reservation in permits() untestable'
        );
    }

    /** And the normaliser drops it on the way in, which is the other half. */
    public function test_the_writer_refuses_to_store_the_self_governing_area(): void
    {
        $actor = $this->makePlatformAdmin();
        $staff = $this->makePlatformAdmin();

        OperatorAreaAccess::restrict($actor, $staff, ['analytics', OperatorAreas::SELF_GOVERNING]);

        $this->assertSame(['analytics'], OperatorAreaAccess::restrictionFor($staff->fresh()));
    }

    /** A RESTRICTED operator may not change anybody's areas, including their own. */
    public function test_a_restricted_operator_cannot_write_at_all(): void
    {
        $actor = $this->makePlatformAdmin();
        $restricted = $this->makePlatformAdmin();
        $victim = $this->makePlatformAdmin();

        OperatorAreaAccess::restrict($actor, $restricted, ['analytics']);

        $this->assertSame(
            OperatorAreaAccess::REASON_NOT_UNRESTRICTED,
            OperatorAreaAccess::restrict($restricted->fresh(), $victim, ['revenue'])
        );

        $this->assertSame(
            OperatorAreaAccess::REASON_NOT_UNRESTRICTED,
            OperatorAreaAccess::restrict($restricted->fresh(), $restricted->fresh(), OperatorAreas::grantable())
        );

        $this->assertSame(
            OperatorAreaAccess::REASON_NOT_UNRESTRICTED,
            OperatorAreaAccess::lift($restricted->fresh(), $restricted->fresh())
        );

        // And nothing was written: the victim is still a full operator.
        $this->assertNull(OperatorAreaAccess::restrictionFor($victim->fresh()));
        $this->assertSame(['analytics'], OperatorAreaAccess::restrictionFor($restricted->fresh()));
    }

    /** Nobody restricts themselves, which is what keeps one unrestricted operator alive. */
    public function test_an_operator_cannot_restrict_itself(): void
    {
        $actor = $this->makePlatformAdmin();

        $this->assertSame(
            OperatorAreaAccess::REASON_SELF,
            OperatorAreaAccess::restrict($actor, $actor, ['analytics'])
        );

        $this->assertNull(OperatorAreaAccess::restrictionFor($actor->fresh()));
    }

    /** Scoping a non-operator would store a row no gate reads and read as protection. */
    public function test_a_non_operator_cannot_be_restricted(): void
    {
        $actor = $this->makePlatformAdmin();
        $merchant = User::factory()->create(['type' => 'admin', 'created_by' => null]);

        $this->assertSame(
            OperatorAreaAccess::REASON_NOT_AN_OPERATOR,
            OperatorAreaAccess::restrict($actor, $merchant, ['analytics'])
        );

        $this->assertSame(
            0,
            Setting::withoutGlobalScopes()->where('name', 'operator_areas.' . $merchant->id)->count(),
            'a row was written about a non-operator'
        );
    }

    /** Lifting restores the default, and the row is gone rather than emptied. */
    public function test_lifting_restores_full_access_and_removes_the_row(): void
    {
        $actor = $this->makePlatformAdmin();
        $staff = $this->makePlatformAdmin();

        OperatorAreaAccess::restrict($actor, $staff, ['analytics']);
        $this->assertNotNull(OperatorAreaAccess::restrictionFor($staff->fresh()));

        $this->assertNull(OperatorAreaAccess::lift($actor, $staff->fresh()));

        $this->assertNull(OperatorAreaAccess::restrictionFor($staff->fresh()));
        $this->assertSame(
            0,
            Setting::withoutGlobalScopes()->where('name', 'operator_areas.' . $staff->id)->count()
        );
    }

    /**
     * AN EMPTY SET AND NO SET ARE DIFFERENT ANSWERS, AND THE DIFFERENCE IS A PRODUCT FEATURE.
     *
     * `[]` suspends a staff account without deleting it; null is an ordinary full operator. A
     * reader that conflated them would silently promote every suspended account.
     */
    public function test_an_empty_set_is_a_suspension_and_not_an_absence(): void
    {
        $actor = $this->makePlatformAdmin();
        $staff = $this->makePlatformAdmin();

        $this->assertNull(OperatorAreaAccess::restrict($actor, $staff, []));

        $this->assertSame([], OperatorAreaAccess::restrictionFor($staff->fresh()));

        foreach (OperatorAreas::AREAS as $area) {
            $this->assertFalse(OperatorAreaAccess::permits($staff->fresh(), $area), $area);
        }
    }

    /**
     * A CORRUPT ROW RESTRICTS TO NOTHING. It must never WIDEN an account.
     *
     * The opposite reading is the one somebody writes by reflex — treat an unreadable value as
     * "no restriction" — and it would make a damaged row hand a scoped account the whole platform.
     */
    public function test_a_row_that_does_not_decode_restricts_rather_than_widens(): void
    {
        $staff = $this->makePlatformAdmin();

        Setting::create([
            'name' => 'operator_areas.' . $staff->id,
            'value' => 'not json at all',
            'store_id' => null,
            'created_by' => '1',
        ]);

        $this->assertSame([], OperatorAreaAccess::restrictionFor($staff->fresh()));
        $this->assertFalse(OperatorAreaAccess::permits($staff->fresh(), 'analytics'));
    }

    /** A restriction is honoured whoever wrote it — it can only ever subtract. */
    public function test_a_restriction_survives_its_author_being_demoted(): void
    {
        $author = $this->makePlatformAdmin();
        $staff = $this->makePlatformAdmin();

        OperatorAreaAccess::restrict($author, $staff, ['analytics']);

        $author->type = 'admin';
        $author->save();

        $this->assertSame(
            ['analytics'],
            OperatorAreaAccess::restrictionFor($staff->fresh()),
            'the restriction lifted when its author stopped being an operator'
        );
    }

    /** The stored set is in the DECLARED order, not the submitted one, so two rows are comparable. */
    public function test_the_stored_set_is_in_the_declared_order(): void
    {
        $actor = $this->makePlatformAdmin();
        $staff = $this->makePlatformAdmin();

        OperatorAreaAccess::restrict($actor, $staff, ['stores', 'analytics', 'incidents', 'analytics']);

        $stored = OperatorAreaAccess::restrictionFor($staff->fresh());

        $declared = array_values(array_filter(
            OperatorAreas::AREAS,
            static fn (string $area): bool => in_array($area, ['stores', 'analytics', 'incidents'], true)
        ));

        $this->assertSame($declared, $stored);
    }

    /** Unknown names are dropped rather than stored, so a stored set is always meaningful. */
    public function test_an_unknown_area_is_not_stored(): void
    {
        $actor = $this->makePlatformAdmin();
        $staff = $this->makePlatformAdmin();

        OperatorAreaAccess::restrict($actor, $staff, ['analytics', 'wp-admin', '../revenue', '']);

        $this->assertSame(['analytics'], OperatorAreaAccess::restrictionFor($staff->fresh()));
    }

    /** `isUnrestrictedOperator()` is the writer's gate and must refuse a merchant outright. */
    public function test_only_an_operator_is_ever_unrestricted(): void
    {
        $merchant = User::factory()->create(['type' => 'admin', 'created_by' => null]);

        $this->assertFalse(OperatorAreaAccess::isUnrestrictedOperator($merchant));
        $this->assertFalse(OperatorAreaAccess::isUnrestrictedOperator(null));
        $this->assertTrue(OperatorAreaAccess::isUnrestrictedOperator($this->makePlatformAdmin()));
    }

    /** The restriction row is NOT a tenant's: it carries a null `store_id`. */
    public function test_the_restriction_row_belongs_to_no_store(): void
    {
        $actor = $this->makePlatformAdmin();
        $staff = $this->makePlatformAdmin();

        OperatorAreaAccess::restrict($actor, $staff, ['analytics']);

        $row = Setting::withoutGlobalScopes()
            ->where('name', 'operator_areas.' . $staff->id)
            ->first();

        $this->assertNotNull($row);
        $this->assertNull($row->store_id, 'the restriction was filed under a store');
        $this->assertSame((string) $actor->id, (string) $row->created_by, 'the author is not recorded');
    }

    /** The operator constant the whole control rests on is the one the policy uses. */
    public function test_premise_the_operator_literal_is_the_policys_own(): void
    {
        $this->assertSame('super admin', UserPolicy::PLATFORM_ADMIN);
        $this->assertTrue(UserPolicy::isOperator($this->makePlatformAdmin()));
    }
}
