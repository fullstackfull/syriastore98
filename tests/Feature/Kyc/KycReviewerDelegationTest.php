<?php

namespace Tests\Feature\Kyc;

use App\Http\Controllers\KycVerificationController;
use App\Models\KycVerification;
use App\Models\User;
use App\Services\Kyc\KycAccess;
use App\Services\Kyc\KycAuthority;
use App\Services\Kyc\KycRefusal;
use App\Services\Kyc\KycReview;
use App\Services\Kyc\KycReviewers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Kyc\MakesKycFixtures;

/**
 * `J31`'s APPROVER LIMB — WHO MAY REVIEW A VERIFICATION, AND WHY IT TAKES TWO FACTS.
 * =================================================================================================
 *
 * THE DECISION UNDER TEST. The approver set is the platform operator PLUS a delegated reviewer: a
 * user holding `Review Store Verification` **and** an unrevoked `kyc_reviewers` row that only an
 * operator can write, scoped to one kind of verification or to all three. No quorum. And nobody may
 * decide a record belonging to a store they own, whatever they hold.
 *
 * WHY THE CONJUNCTION IS THE CONTROL, AND WHY A TEST THAT DRIVES ONLY THE PAIR PROVES NOTHING.
 * A merchant mints their own roles — `UserController`'s role path lets them create a role carrying
 * any permission name — so a permission-only gate on this surface would hand every merchant on the
 * platform the right to read every other merchant's identity papers. The delegation row is the half
 * they cannot write. So the first two cases here drive each half ALONE and assert it grants nothing;
 * without them a green "both together work" is equally consistent with either half being ignored,
 * which is this project's own *passes for the wrong reason* shape.
 *
 * THE ROUTE GATE IS REMOVED FOR THE WRITERS, deliberately and for a measured reason. CLAUDE.md:
 * *"A HANDLER-LEVEL CHECK BEHIND AN `abort()`ING MIDDLEWARE IS INVISIBLE TO AN HTTP TEST"* — the
 * middleware answers 403 and the handler never runs, so the route refuses whether or not the
 * handler checks anything (`GAP-307`, measured twice). `delegateReviewer()` and `revokeReviewer()`
 * each repeat the operator test, and `test_a_delegate_may_not_delegate_onward` calls them with
 * nothing in front of them.
 *
 * AND THE MIDDLEWARE SWAP ITSELF IS ASSERTED, in both directions. The three review routes had to
 * LEAVE `PlatformOperatorOnly` — it cannot un-abort, so a delegate would have been refused before
 * any handler ran and the whole approver limb would have been dead code every HTTP test agreed
 * with. The two delegation writers had to STAY on it, because a delegate who could delegate onward
 * would make the operator's revocation unreliable: revoke one row and a row it created still
 * stands. A test that only checked the first half would pass on a route table that let delegates
 * appoint each other.
 */
class KycReviewerDelegationTest extends SecurityTestCase
{
    use MakesKycFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->requireTable('kyc_reviewers');
    }

    /** The handler, called directly, with nothing in front of it. */
    private function controller(): KycVerificationController
    {
        return new KycVerificationController();
    }

    /**
     * A candidate reviewer: somebody's staff, so the fixture is a real principal of this platform
     * and not a second operator wearing a different hat.
     *
     * NOT A BARE `User` WITH NO TENANT. A reviewer in practice is platform staff or a trusted
     * merchant's employee, and a fixture with no `created_by` would make the self-tenant clause
     * untestable — `UserPolicy::merchantTenantRoot()` answers null for them, so the conflict-of-
     * interest limb would refuse nothing and the case asserting it would pass vacuously.
     */
    private function candidate(): User
    {
        [$merchant, $store] = $this->kycMerchantWithStore();

        return $this->kycStaff($merchant, $store);
    }

    /** A reviewer holding BOTH halves for one authority. */
    private function delegatedReviewer(string $authority = KycAuthority::STORE_SYRIA): User
    {
        $reviewer = $this->candidate();

        $this->grantKycPermission($reviewer, KycReviewers::PERMISSION, (int) $reviewer->current_store);
        KycReviewers::delegate((int) $reviewer->id, $authority, $this->kycOperator());

        return $reviewer->fresh();
    }

    #[Test]
    public function test_premise_the_review_routes_admit_a_delegate_and_the_delegation_writers_do_not(): void
    {
        $middleware = static function (string $name): array {
            $route = Route::getRoutes()->getByName($name);
            self::assertNotNull($route, $name . ' is not a declared route');

            return $route->gatherMiddleware();
        };

        foreach (['kyc.queue', 'kyc.documents.decide', 'kyc.records.decide'] as $name) {
            $carried = $middleware($name);

            $this->assertContains(
                \App\Http\Middleware\KycReviewerOnly::class,
                $carried,
                $name . ' must carry the delegate-aware gate, or the approver limb is dead code'
            );
            $this->assertNotContains(
                \App\Http\Middleware\PlatformOperatorOnly::class,
                $carried,
                $name . ' must NOT carry the operator-only gate: it aborts a delegate before any handler runs'
            );
        }

        foreach (['kyc.reviewers.delegate', 'kyc.reviewers.revoke'] as $name) {
            $carried = $middleware($name);

            $this->assertContains(
                \App\Http\Middleware\PlatformOperatorOnly::class,
                $carried,
                $name . ' must stay operator-only: a delegate must not delegate onward'
            );
            $this->assertNotContains(
                \App\Http\Middleware\KycReviewerOnly::class,
                $carried,
                $name . ' must not admit a delegate'
            );
        }
    }

    #[Test]
    public function test_the_permission_alone_grants_nothing(): void
    {
        $reviewer = $this->candidate();
        $this->grantKycPermission($reviewer, KycReviewers::PERMISSION, (int) $reviewer->current_store);
        $reviewer = $reviewer->fresh();

        $this->assertTrue($reviewer->isAbleTo(KycReviewers::PERMISSION), 'premise: the permission really is held');
        $this->assertFalse(KycAccess::permitsReview($reviewer), 'a self-assignable permission must not be enough');
        $this->assertSame([], KycAccess::reviewableAuthorities($reviewer));

        $this->actingAs($reviewer)->get(route('kyc.queue'))->assertForbidden();
    }

    #[Test]
    public function test_the_delegation_row_alone_grants_nothing(): void
    {
        $reviewer = $this->candidate();
        $id = KycReviewers::delegate((int) $reviewer->id, KycReviewers::AUTHORITY_ANY, $this->kycOperator());

        $this->assertNotNull($id, 'premise: the row really was written');
        $this->assertSame(1, DB::table('kyc_reviewers')->whereNull('revoked_at')->count());

        $this->assertFalse(KycAccess::permitsReview($reviewer->fresh()), 'a row without the permission grants nothing');
        $this->actingAs($reviewer->fresh())->get(route('kyc.queue'))->assertForbidden();
    }

    #[Test]
    public function test_both_halves_together_admit_the_reviewer(): void
    {
        $reviewer = $this->delegatedReviewer();

        $this->assertTrue(KycAccess::permitsReview($reviewer));
        $this->assertSame([KycAuthority::STORE_SYRIA], KycAccess::reviewableAuthorities($reviewer));

        $this->actingAs($reviewer)
            ->get(route('kyc.queue'))
            ->assertOk()
            ->assertSee('Verification queue');
    }

    /**
     * `KYC-003`'s separation, at the door where it matters most.
     *
     * Each row in the queue carries a link to somebody's passport, so a `store_syria` delegate
     * reading payment-provider rows on the way past is the leak the requirement exists to prevent.
     * Keyed on the OTHER store's name being absent rather than on a count, because a count of zero
     * is also what an empty queue looks like.
     */
    #[Test]
    public function test_the_queue_shows_only_the_authorities_the_delegation_names(): void
    {
        $reviewer = $this->delegatedReviewer(KycAuthority::STORE_SYRIA);

        [, $mine] = $this->kycMerchantWithStore();
        [, $theirs] = $this->kycMerchantWithStore();

        $submit = function (KycVerification $record): void {
            $record->status = KycVerification::SUBMITTED;
            $record->submitted_at = now();
            $record->save();
        };

        $submit($this->kycRecord($mine, KycAuthority::STORE_SYRIA));
        $submit($this->kycRecord($theirs, KycAuthority::PAYMENT_PROVIDER));

        $response = $this->actingAs($reviewer)->get(route('kyc.queue'))->assertOk();

        $response->assertSee($mine->name, false);
        $response->assertDontSee($theirs->name, false);

        /* AND THE OPERATOR SEES BOTH, which is what makes the line above a scoping assertion
           rather than a record that one fixture failed to save. */
        $operatorView = $this->actingAs($this->kycOperator())->get(route('kyc.queue'))->assertOk();
        $operatorView->assertSee($mine->name, false);
        $operatorView->assertSee($theirs->name, false);
    }

    #[Test]
    public function test_a_delegate_may_not_reach_a_document_of_another_authority(): void
    {
        $reviewer = $this->delegatedReviewer(KycAuthority::STORE_SYRIA);
        [, $store] = $this->kycMerchantWithStore();

        $this->assertTrue(
            KycAccess::permitsReviewOf($reviewer, (int) $store->id, KycAuthority::STORE_SYRIA),
            'premise: this reviewer may review the authority they were given'
        );
        $this->assertFalse(
            KycAccess::permitsReviewOf($reviewer, (int) $store->id, KycAuthority::PAYMENT_PROVIDER),
            'a one-authority delegation must not reach another authority\'s papers'
        );
        $this->assertFalse(
            KycAccess::permitsReviewOf($reviewer, (int) $store->id, KycAuthority::GOVERNMENT_LICENCE)
        );
    }

    /**
     * THE CONFLICT OF INTEREST, CHECKED AT DECISION TIME AND NOT AT DELEGATION TIME.
     *
     * The operator cannot know when they delegate which stores a person will later own — a reviewer
     * can open a store the next day — so a check written into `delegate()` would be correct on the
     * day and wrong afterwards. It lives in `KycAccess::permitsReviewOf()`, which every decision
     * door asks with the store taken from the ROW.
     */
    #[Test]
    public function test_a_reviewer_may_not_decide_a_record_of_their_own_tenant(): void
    {
        [$merchant, $ownStore] = $this->kycMerchantWithStore();
        $reviewer = $this->kycStaff($merchant, $ownStore);

        $this->grantKycPermission($reviewer, KycReviewers::PERMISSION, (int) $ownStore->id);
        KycReviewers::delegate((int) $reviewer->id, KycReviewers::AUTHORITY_ANY, $this->kycOperator());
        $reviewer = $reviewer->fresh();

        $this->assertTrue(KycAccess::permitsReview($reviewer), 'premise: they really are a reviewer');
        $this->assertFalse(
            KycAccess::permitsReviewOf($reviewer, (int) $ownStore->id, KycAuthority::STORE_SYRIA),
            'their own tenant is the one store they may not review'
        );

        $record = $this->kycRecord($ownStore, KycAuthority::STORE_SYRIA);
        $record->status = KycVerification::SUBMITTED;
        $record->save();

        $this->configureKycKinds((string) $record->subject_type, KycAuthority::STORE_SYRIA, []);

        try {
            KycReview::decideVerification($record, $reviewer, KycReview::APPROVE);
            $this->fail('a reviewer approved their own tenant\'s verification');
        } catch (KycRefusal $refusal) {
            $this->assertSame('not_a_reviewer', $refusal->reason);
        }

        $this->assertSame(
            KycVerification::SUBMITTED,
            $record->fresh()->status,
            'the refusal must leave the record untouched, not refuse after writing'
        );

        /* AND THE SAME RECORD IS DECIDABLE BY SOMEBODY ELSE, so the refusal above is about WHOSE
           record it is and not about the record being undecidable. */
        $this->assertTrue(
            KycAccess::permitsReviewOf($this->delegatedReviewer(), (int) $ownStore->id, KycAuthority::STORE_SYRIA)
        );
    }

    /**
     * The platform-wide roster is the operator's alone — and the delegate's screen must still
     * RENDER, which is the half that would have failed loudly.
     *
     * `$roster` is null for a delegate, so every one of a dozen reads on that screen would have
     * been a fatal "Trying to access array offset on null" on the reviewer's only surface. A status
     * assertion alone would not show it either way; this case asserts 200 AND the absence of the
     * roster's own anchor, AND its presence for the operator.
     */
    #[Test]
    public function test_the_platform_wide_roster_and_the_delegation_section_are_the_operators_alone(): void
    {
        $delegate = $this->actingAs($this->delegatedReviewer())->get(route('kyc.queue'))->assertOk();
        $delegate->assertDontSee('id="kyc-roster"', false);
        $delegate->assertDontSee('id="kyc-reviewers"', false);
        $delegate->assertDontSee('Who may review verifications');

        $operator = $this->actingAs($this->kycOperator())->get(route('kyc.queue'))->assertOk();
        $operator->assertSee('id="kyc-roster"', false);
        $operator->assertSee('id="kyc-reviewers"', false);
        $operator->assertSee('Who may review verifications');
    }

    #[Test]
    public function test_revoking_ends_the_access_and_keeps_the_history(): void
    {
        $reviewer = $this->delegatedReviewer();
        $operator = $this->kycOperator();

        $this->actingAs($reviewer)->get(route('kyc.queue'))->assertOk();

        $row = DB::table('kyc_reviewers')->where('reviewer_id', $reviewer->id)->first();
        $this->assertNotNull($row);

        $this->assertTrue(KycReviewers::revoke((int) $row->id, $operator));

        $this->assertFalse(KycAccess::permitsReview($reviewer->fresh()));
        $this->actingAs($reviewer->fresh())->get(route('kyc.queue'))->assertForbidden();

        $after = DB::table('kyc_reviewers')->where('id', $row->id)->first();
        $this->assertNotNull($after, 'a revocation must not delete the row: it is the only account of the access');
        $this->assertNotNull($after->revoked_at);
        $this->assertSame((int) $operator->id, (int) $after->revoked_by);

        /* REVOKING TWICE IS NOT A SECOND REVOCATION, so the first revoker and the first time
           stand. A `false` here is the no-op, not a failure. */
        $this->assertFalse(KycReviewers::revoke((int) $row->id, $this->kycOperator()));
        $this->assertSame(
            (int) $operator->id,
            (int) DB::table('kyc_reviewers')->where('id', $row->id)->value('revoked_by')
        );
    }

    /**
     * ONE LIVE ROW PER REVIEWER AND AUTHORITY. A second live row would make revocation a thing you
     * had to do the right number of times — the operator ends the delegation, the screen shows it
     * ended, and the access carries on through a duplicate nobody can see.
     */
    #[Test]
    public function test_delegating_twice_refreshes_one_row_so_revoking_once_really_ends_it(): void
    {
        $reviewer = $this->delegatedReviewer();
        $operator = $this->kycOperator();

        $first = (int) DB::table('kyc_reviewers')->where('reviewer_id', $reviewer->id)->value('id');
        $again = KycReviewers::delegate((int) $reviewer->id, KycAuthority::STORE_SYRIA, $operator, 'A fresh note');

        $this->assertSame($first, $again, 'a second delegation must refresh the live row, not add one');
        $this->assertSame(1, DB::table('kyc_reviewers')->whereNull('revoked_at')->count());
        $this->assertSame('A fresh note', DB::table('kyc_reviewers')->where('id', $first)->value('note'));

        $this->assertTrue(KycReviewers::revoke($first, $operator));
        $this->assertFalse(KycAccess::permitsReview($reviewer->fresh()), 'one revocation must really end it');
    }

    #[Test]
    public function test_a_delegation_for_every_authority_expands_rather_than_matching_nothing(): void
    {
        $reviewer = $this->delegatedReviewer(KycReviewers::AUTHORITY_ANY);

        $this->assertSame(KycAuthority::ALL, KycReviewers::authoritiesFor($reviewer));
        $this->assertNotContains(
            KycReviewers::AUTHORITY_ANY,
            KycReviewers::authoritiesFor($reviewer),
            'a `*` left in the list would match no row in a whereIn and empty the queue for the principal given the most access'
        );

        foreach (KycAuthority::ALL as $authority) {
            $this->assertTrue(KycReviewers::isDelegate($reviewer, $authority), $authority);
        }
    }

    #[Test]
    public function test_the_platform_operator_cannot_be_delegated_to(): void
    {
        $operator = $this->kycOperator();

        $this->assertNull(
            KycReviewers::delegate((int) $operator->id, KycReviewers::AUTHORITY_ANY, $this->kycOperator()),
            'the operator already reviews everything; a revocable-looking row would misreport that'
        );
        $this->assertSame(0, DB::table('kyc_reviewers')->count());
    }

    /**
     * THE ROUTE GATE REMOVED. `GAP-307`'s measured reason: the middleware answers 403 and the
     * handler never runs, so over HTTP this case would pass against a handler that checks nothing.
     */
    #[Test]
    public function test_a_delegate_may_not_delegate_onward_with_the_route_gate_removed(): void
    {
        $reviewer = $this->delegatedReviewer(KycReviewers::AUTHORITY_ANY);
        $target = $this->candidate();

        $row = (int) DB::table('kyc_reviewers')->where('reviewer_id', $reviewer->id)->value('id');
        $before = DB::table('kyc_reviewers')->count();

        /* A VALID PAYLOAD, so a refusal cannot be the validator answering first: the gate is the
           handler's first statement and validation is never reached. */
        $writers = [
            'delegate' => fn () => $this->controller()->delegateReviewer(Request::create(
                '/platform/verification/reviewers',
                'POST',
                [
                    'email' => $target->email,
                    'authority' => KycAuthority::STORE_SYRIA,
                    'note' => 'A payload that would otherwise be accepted',
                ]
            )),
            'revoke' => fn () => $this->controller()->revokeReviewer(
                Request::create('/platform/verification/reviewers/' . $row . '/revoke', 'POST'),
                (string) $row
            ),
        ];

        $this->actingAs($reviewer);

        foreach ($writers as $name => $call) {
            try {
                $call();
                $this->fail($name . ' admitted a delegated reviewer; only the operator may delegate');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $this->assertSame(403, $e->getStatusCode(), $name);
            }
        }

        $this->assertSame($before, DB::table('kyc_reviewers')->count(), 'nothing may be written by a refused call');
        $this->assertNull(
            DB::table('kyc_reviewers')->where('id', $row)->value('revoked_at'),
            'the refused revocation must not have landed'
        );
    }

    /**
     * A SCOPED OPERATOR MAY REVIEW AND MAY NOT APPOINT. THE ROUTE GATE REMOVED.
     *
     * `platform.verification` is in `OperatorCapabilities::GRANTABLE`, so a full operator can scope
     * somebody to the verification surface alone — and that person reads every tenant's identity
     * papers. If they could also APPOINT reviewers, the set of people reading those papers would
     * grow without the full operator who scoped them ever deciding so: the
     * delegation-escalating-itself axis `PLATFORM_STAFF`'s non-grantability closes one surface over.
     *
     * THE CAPABILITY MAP CANNOT SHOW THIS AND NEITHER CAN AN HTTP REQUEST. The map classifies both
     * writers as `platform.verification`, which is what admits a scoped holder — so the refusal is
     * the HANDLER's `isFullOperator()` clause, and with the middleware in place a 403 would arrive
     * whether or not that clause exists (`GAP-307`). Driven directly, with the capability really
     * held, so the two limbs are asserted apart instead of covering for each other.
     */
    #[Test]
    public function test_a_scoped_operator_may_review_but_may_not_appoint_a_reviewer(): void
    {
        $this->requireTable(\App\Support\Iam\OperatorDelegations::TABLE);
        \App\Support\Iam\OperatorDelegations::forgetSchemaMemo();

        $full = $this->kycOperator();
        $scoped = $this->kycOperator();

        \App\Support\Iam\OperatorDelegations::delegate(
            $full,
            $scoped,
            [\App\Support\Iam\OperatorCapabilities::PLATFORM_VERIFICATION],
            'reviews verifications and nothing else'
        );

        $scoped = User::find($scoped->id);

        /* PREMISE, both halves. Without the first this case is satisfied by a principal who was
           never on the verification surface at all; without the second the refusal below could be
           the operator test rather than the full-operator one. */
        $this->assertTrue(
            KycAccess::permitsReview($scoped),
            'premise: a scoped verification operator really may review'
        );
        $this->assertFalse(
            \App\Support\Iam\OperatorDelegations::isFullOperator($scoped),
            'premise: they really are scoped'
        );

        $target = $this->candidate();
        $before = DB::table('kyc_reviewers')->count();

        $this->actingAs($scoped);

        $writers = [
            'delegate' => fn () => $this->controller()->delegateReviewer(Request::create(
                '/platform/verification/reviewers',
                'POST',
                ['email' => $target->email, 'authority' => KycAuthority::STORE_SYRIA]
            )),
            'revoke' => fn () => $this->controller()->revokeReviewer(
                Request::create('/platform/verification/reviewers/1/revoke', 'POST'),
                '1'
            ),
        ];

        foreach ($writers as $name => $call) {
            try {
                $call();
                $this->fail($name . ' admitted a scoped operator; appointing a reviewer is not delegable');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $this->assertSame(403, $e->getStatusCode(), $name);
            }
        }

        $this->assertSame($before, DB::table('kyc_reviewers')->count());

        /* AND THE FULL OPERATOR IS STILL ADMITTED THROUGH THE SAME CALL, so the clause above
           refuses on being SCOPED and not on something both principals share. */
        $this->actingAs($full);
        $this->controller()->delegateReviewer(Request::create(
            '/platform/verification/reviewers',
            'POST',
            ['email' => $target->email, 'authority' => KycAuthority::STORE_SYRIA]
        ));

        $this->assertSame($before + 1, DB::table('kyc_reviewers')->count());
    }

    #[Test]
    public function test_the_operator_delegates_and_revokes_over_http(): void
    {
        $operator = $this->kycOperator();
        $target = $this->candidate();

        $this->actingAs($operator)
            ->post(route('kyc.reviewers.delegate'), [
                'email' => $target->email,
                'authority' => KycAuthority::GOVERNMENT_LICENCE,
                'note' => 'Reviews licences',
            ])
            ->assertRedirect(route('kyc.queue'))
            ->assertSessionHas('success');

        $row = DB::table('kyc_reviewers')->where('reviewer_id', $target->id)->first();
        $this->assertNotNull($row);
        $this->assertSame(KycAuthority::GOVERNMENT_LICENCE, (string) $row->authority);
        $this->assertSame((int) $operator->id, (int) $row->granted_by);

        $this->actingAs($operator)
            ->post(route('kyc.reviewers.revoke', $row->id))
            ->assertRedirect(route('kyc.queue'))
            ->assertSessionHas('success');

        $this->assertNotNull(DB::table('kyc_reviewers')->where('id', $row->id)->value('revoked_at'));
    }

    /**
     * AN ADDRESS THAT BELONGS TO NOBODY DELEGATES NOBODY — and the refusal is keyed on the FLASH
     * rather than on the redirect, because the success path redirects to the same place. A 302 from
     * a refusal and a 302 from a success are the same status and opposite facts.
     */
    #[Test]
    public function test_an_unknown_address_delegates_nobody_and_says_so(): void
    {
        $this->actingAs($this->kycOperator())
            ->post(route('kyc.reviewers.delegate'), [
                'email' => 'nobody-' . $this->uniqueFixtureRef() . '@example.test',
                'authority' => KycReviewers::AUTHORITY_ANY,
            ])
            ->assertRedirect(route('kyc.queue'))
            ->assertSessionHas('error');

        $this->assertSame(0, DB::table('kyc_reviewers')->count());
    }

    /**
     * THE SCREEN SHOWS THE CONJUNCTION, not just the row.
     *
     * A delegation whose reviewer does not hold the permission grants nothing, and an operator
     * reading a live-looking row beside a person who cannot review would conclude the feature is
     * broken rather than that one half is missing. Both states are driven, because a screen that
     * said "waiting for the permission" unconditionally would pass a one-sided assertion.
     */
    #[Test]
    public function test_the_screen_says_when_a_delegation_grants_nothing_yet(): void
    {
        $half = $this->candidate();
        KycReviewers::delegate((int) $half->id, KycReviewers::AUTHORITY_ANY, $this->kycOperator());

        $response = $this->actingAs($this->kycOperator())->get(route('kyc.queue'))->assertOk();
        $response->assertSee('Waiting for the permission');
        $response->assertSee($half->name, false);
        $response->assertDontSee('Reviewing');

        $this->grantKycPermission($half, KycReviewers::PERMISSION, (int) $half->current_store);

        $after = $this->actingAs($this->kycOperator())->get(route('kyc.queue'))->assertOk();
        $after->assertSee('Reviewing');
        $after->assertDontSee('Waiting for the permission');
    }

    #[Test]
    public function test_an_unknown_kind_of_verification_delegates_nothing(): void
    {
        $target = $this->candidate();

        $this->assertNull(KycReviewers::delegate((int) $target->id, 'not_an_authority', $this->kycOperator()));

        $this->actingAs($this->kycOperator())
            ->post(route('kyc.reviewers.delegate'), [
                'email' => $target->email,
                'authority' => 'not_an_authority',
            ])
            ->assertSessionHas('error');

        $this->assertSame(0, DB::table('kyc_reviewers')->count());
    }
    /* ---------------------------------------------------------------------------------------- */
    /*  THE TWO REGRESSIONS OF 2026-12-06 — found by an independent review of the `J31` merge     */
    /* ---------------------------------------------------------------------------------------- */

    /**
     * A SCOPED OPERATOR WHO WAS NOT DELEGATED VERIFICATION MUST NOT READ IDENTITY PAPERS — AND
     * NEITHER MUST ONE WHOSE DELEGATION WAS WITHDRAWN.
     *
     * **THE DEFECT THIS CASE EXISTS FOR, measured on the merge before it was committed.** When this
     * ruling moved the three review routes from `PlatformOperatorOnly` to `KycReviewerOnly`, the
     * three handlers left `OperatorCapabilityMap::OPERATOR_SURFACE` in the same change, and
     * `OperatorCapabilityMap::carriesTheOperatorGate()` recognised exactly one middleware spelling.
     * So `capabilityFor()` answered **`null`** for these routes, `OperatorCapabilityGate::handle()`
     * reads `null` as *"the handler's own authorization applies, unchanged"* and calls
     * `$next($request)` — and `KycReviewerOnly` admits any operator, scoped or not, because
     * `KycAccess::permitsReview()` tests `UserPolicy::isOperator()` and nothing narrower. A staff
     * member delegated the platform's **documentation** could therefore read every merchant's
     * passports and commercial registers, and so could one whose delegation had been revoked that
     * morning. Default-deny did not save it: `capabilityFor()`'s default-deny is scoped to the
     * routes `carriesTheOperatorGate()` RECOGNISES, so an unrecognised gate is not denied, it is
     * waved through.
     *
     * WHY THIS IS AN HTTP CASE WHERE THE REST OF THIS FILE CALLS THE HANDLER DIRECTLY. The reverse
     * of `GAP-307`: the control under test IS a middleware, and a group one
     * (`bootstrap/app.php` appends `OperatorCapabilityGate` to `web` and `api` precisely so it can
     * reach handler-gated doors). Called directly the handler would answer 200 with the queue and
     * this case would assert nothing. With the recogniser reverted to one spelling, the three
     * requests below render the queue and the two decide doors, which is what makes this a
     * regression test rather than a restatement.
     *
     * AND THE REFUSAL IS KEYED ON THE FLASH, NOT ON THE 302. `CLAUDE.md`: a gateless handler's own
     * "not found" branch is also a 302, and the two decide routes below are driven with ids that
     * have no row, deliberately — reaching the handler at all is the defect, so the input must not
     * be able to produce a refusal of its own that looks the same. The gate's message names the
     * missing capability, which no other refusal in this application emits.
     */
    #[Test]
    public function test_a_scoped_operator_without_the_verification_capability_may_not_read_identity_papers(): void
    {
        $this->requireTable(\App\Support\Iam\OperatorDelegations::TABLE);
        \App\Support\Iam\OperatorDelegations::forgetSchemaMemo();

        $full = $this->kycOperator();

        $doors = [
            'kyc.queue' => fn () => $this->get(route('kyc.queue')),
            'kyc.documents.decide' => fn () => $this->post(route('kyc.documents.decide', 4242), ['decision' => 'approve']),
            'kyc.records.decide' => fn () => $this->post(route('kyc.records.decide', 4242), ['decision' => 'approve']),
        ];

        $verificationLabel = __(\App\Support\Iam\OperatorCapabilities::labelKey(
            \App\Support\Iam\OperatorCapabilities::PLATFORM_VERIFICATION
        ));

        /* (a) SCOPED TO SOMETHING ELSE. `platform.content` is a real grantable capability and the
           one the defect was found through: the documentation editorial surface sits beside this
           one in the same map. */
        $contentOnly = $this->kycOperator();
        \App\Support\Iam\OperatorDelegations::delegate(
            $full,
            $contentOnly,
            [\App\Support\Iam\OperatorCapabilities::PLATFORM_CONTENT],
            'reviews the published documentation and nothing else'
        );

        /* PREMISE, and it is the whole reason the gate has to be the control here: the ROUTE gate
           admits this principal. Without this assertion a refusal below could be `KycReviewerOnly`
           doing the work, and the map entries this case defends could be deleted with it green. */
        $this->assertTrue(
            KycAccess::permitsReview(User::find($contentOnly->id)),
            'premise: `KycReviewerOnly` admits any operator, so the capability gate is the only '
            . 'control that can refuse a scoped one here'
        );

        foreach ($doors as $name => $call) {
            $this->actingAs(User::find($contentOnly->id));
            $response = $call();

            $response->assertRedirect(route('dashboard'));

            $flash = session('error');
            $this->assertIsString($flash, $name . ' refused with no reason in the session at all');
            $this->assertStringContainsString(
                $verificationLabel,
                $flash,
                $name . ' refused for some reason other than the missing capability, so this case '
                . 'does not measure the gate'
            );

            $this->flushSession();
        }

        /* (b) REVOKED. `OperatorDelegations::revoke()` leaves the row in place and empties
           `effectiveCapabilities()`, so `for()` still answers a delegation and the gate still
           confines them — the opposite of deleting the row, which restores a FULL operator. A
           withdrawal that silently granted everything is the failure mode
           `test_withdrawing_a_delegation_refuses_everything_rather_than_granting_everything`
           names one surface over; this asserts it on the papers themselves. */
        $withdrawn = $this->kycOperator();
        \App\Support\Iam\OperatorDelegations::delegate(
            $full,
            $withdrawn,
            [\App\Support\Iam\OperatorCapabilities::PLATFORM_VERIFICATION],
            'reviewed verifications until this morning'
        );

        /* PREMISE, the other direction, and it is what stops every refusal above being satisfied by
           a gate that refuses every scoped operator on every door. */
        $this->actingAs(User::find($withdrawn->id));
        $this->get(route('kyc.queue'))->assertOk();
        $this->flushSession();

        \App\Support\Iam\OperatorDelegations::revoke($full, $withdrawn);

        $revoked = \App\Support\Iam\OperatorDelegations::for(User::find($withdrawn->id));
        $this->assertNotNull($revoked, 'premise: revocation must keep the row, not delete it');
        $this->assertTrue($revoked->isRevoked());

        foreach ($doors as $name => $call) {
            $this->actingAs(User::find($withdrawn->id));
            $response = $call();

            $response->assertRedirect(route('dashboard'));
            $this->assertStringContainsString(
                $verificationLabel,
                (string) session('error'),
                $name . ' admitted an operator whose verification delegation had been withdrawn'
            );

            $this->flushSession();
        }
    }

    /**
     * A DELEGATED REVIEWER WHO OWNS THE STORE IS REFUSED ITS RECORD EVEN WHEN THEY HAVE NO TENANT
     * ROOT — the fail-open half of the same review.
     *
     * **THE DEFECT.** `permitsReviewOf()` asked `UserPolicy::merchantTenantRoot()` and read null as
     * *"platform-side reviewer: no tenant, so no conflict"*, returning **true**. `CLAUDE.md` §1
     * records as measured that a merchant can demote their own `type` through the product
     * (`PUT /users/{self}` with a role they created), which drops `creatorId()` to 1 — not a
     * type-`admin` tenant root — so `merchantTenantRoot()` answers null for a user who still owns
     * stores, because `stores.created_by` is untouched by the demotion. A delegated reviewer who did
     * that could approve their own store's verification: self-verification, the single thing this
     * feature exists to prevent, and through `KycWithdrawalRestriction` a self-service lift of a
     * money gate.
     *
     * THE FIXTURE IS THE PRODUCT'S OWN PATH, not an invented row: a type-`admin` merchant who owns
     * a store, demoted to a non-admin type exactly as that request would leave them. Both premises
     * are asserted, because this case is vacuous if either is false — if `merchantTenantRoot()`
     * answered the merchant's id the OLD code would have refused too, and if the store were not
     * theirs there would be no conflict to refuse.
     *
     * AND THE CONTROL IS ANOTHER TENANT'S RECORD, driven by the same principal in the same state.
     * Without it the refusal below is equally consistent with a reviewer who may decide nothing at
     * all, which would make the whole approver limb dead and this case green.
     */
    #[Test]
    public function test_a_reviewer_who_owns_the_store_is_refused_it_even_with_no_tenant_root(): void
    {
        [$merchant, $ownStore] = $this->kycMerchantWithStore();

        /* THE DEMOTION, as the product leaves it: the type changes, the stores do not. */
        $merchant->type = 'user';
        $merchant->save();
        $merchant = User::find($merchant->id);

        $this->grantKycPermission($merchant, KycReviewers::PERMISSION, (int) $ownStore->id);
        KycReviewers::delegate((int) $merchant->id, KycAuthority::STORE_SYRIA, $this->kycOperator());

        $merchant = User::find($merchant->id);

        /* PREMISE 1: they really are a delegate, so the refusal below is the conflict clause and
           not the authority clause. */
        $this->assertTrue(
            KycAccess::permitsReview($merchant, KycAuthority::STORE_SYRIA),
            'premise: the demoted merchant really holds both halves of the delegation'
        );

        /* PREMISE 2: they really have no tenant root, which is the branch that failed open. If this
           answered their own id, the superseded code refused them too and this case would be green
           against the defect. */
        $this->assertNull(
            \App\Policies\UserPolicy::merchantTenantRoot($merchant),
            'premise: `merchantTenantRoot()` must answer null here, or the fail-open branch this '
            . 'case defends is never reached'
        );

        /* PREMISE 3: they still own the store. */
        $this->assertSame(
            (int) $merchant->id,
            (int) \App\Models\Store::withoutGlobalScopes()->whereKey($ownStore->id)->value('created_by'),
            'premise: the demotion must not have moved the store'
        );

        $this->assertFalse(
            KycAccess::permitsReviewOf($merchant, (int) $ownStore->id, KycAuthority::STORE_SYRIA),
            'a delegated reviewer approved a verification of a store they own: self-verification, '
            . 'which is the one thing the conflict-of-interest clause exists to prevent'
        );

        /* THE CONTROL: somebody else's store, same principal, same state. */
        [, $otherStore] = $this->kycMerchantWithStore();

        $this->assertTrue(
            KycAccess::permitsReviewOf($merchant, (int) $otherStore->id, KycAuthority::STORE_SYRIA),
            'the reviewer was refused a store they do not own either, so the refusal above is not '
            . 'about the conflict of interest and the approver limb is dead'
        );

        /* AND THE OPERATOR IS STILL EXEMPT, because `merchantTenantRoot()` answers null for them
           too — the one null this fix must not have turned into a refusal. */
        $this->assertTrue(
            KycAccess::permitsReviewOf($this->kycOperator(), (int) $ownStore->id, KycAuthority::STORE_SYRIA),
            'the fix refused the platform operator, which is a lockout rather than a tightening'
        );
    }
}
