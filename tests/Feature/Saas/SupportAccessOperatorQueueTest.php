<?php

namespace Tests\Feature\Saas;

use App\Http\Controllers\SupportAccessOperatorController;
use App\Models\Customer;
use App\Models\SupportAccessApproval;
use App\Models\SupportAccessGrant;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Support\SupportAccess\AccessKind;
use App\Support\SupportAccess\SupportAccessGate;
use App\Support\SupportAccess\SupportAccessGrants;
use App\Support\SupportAccess\SupportAccessScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * SUPPORT-004 / SUPPORT-005 / P06-03 — THE OPERATOR'S SUPPORT-ACCESS QUEUE.
 * =================================================================================================
 *
 * WHAT WAS MISSING, QUOTED FROM THE TWO ROWS THAT NAME IT. `SUPPORT-004` (b): *"what is still
 * absent is the operator-facing request and approval UI — which is also why the merchant screen has
 * no 'request access' control, since `request()` admits the store's merchant but nothing would
 * answer such a request."* `SUPPORT-005`: *"The operator-facing approval UI is still absent —
 * `SupportAccessGrants::decide()` is callable and nothing calls it from a screen, so the N-approver
 * rule is enforced in code and exercised only by tests."* Both rows put that half on **Phase 06**
 * and not on the owner. This is that half.
 *
 * NOTHING ABOUT ENFORCEMENT IS TOUCHED. `config('support_access.enforce')` stays `false` and no
 * file in this change reads it. `J30` authorised the measurement and the consent surface, not
 * enforcement, and a screen that CREATES and APPROVES grants is the other end of the same
 * mechanism: a grant this screen writes authorises nothing until the merchant consents (support) or
 * two other operators approve (emergency).
 *
 * -------------------------------------------------------------------------------------------------
 *  EVERY REFUSAL IS ASSERTED BY CALLING THE HANDLER, NOT BY DRIVING THE ROUTE
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md / `GAP-307`: *a handler-level check behind an `abort()`ing middleware is INVISIBLE to an
 * HTTP test.* These routes carry `PlatformOperatorOnly`, which answers 403 before the handler runs —
 * so an HTTP probe returns 403 whether or not the handler checks anything, and `PlanController::planDisable`
 * admitted a `Customer` typed `super admin` behind exactly such a green gate. The handler's own
 * clause is therefore asserted by constructing the controller and calling the method, with the
 * principal signed in and no middleware in the way.
 *
 * AND THE REFUSAL IS KEYED ON ITS REASON. A 302 from a missing row and a 302 from a gate are the
 * same status and opposite facts, so the operator-refusal cases assert an `HttpException` of 403
 * and the business refusals assert the flash sentence the handler chose plus the absence of the row
 * the writer would have created.
 *
 * WHICH HANDLERS ARE DRIVEN DIRECTLY, EXACTLY -- AND THIS SENTENCE USED TO OVERCLAIM. The reader
 * (`index`) is driven directly by the merchant case and by both legs of the `Customer` case; the
 * three WRITERS (`store`, `approve`/`decline` via `record`, `revoke`) are driven directly by
 * `test_every_writer_refuses_a_non_operator_with_the_route_gate_removed`, which was added after an
 * independent authorization review found that they were NOT -- every case touching them went over
 * HTTP as an operator. The review found no hole; the gap was that the battery could not see three
 * handler clauses disappear. The claim is now true of all five handlers, and this paragraph says
 * which rather than saying "every".
 */
final class SupportAccessOperatorQueueTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    protected function setUp(): void
    {
        parent::setUp();

        $this->requireTable('support_access_grants');
        $this->requireTable('support_access_approvals');
    }

    /** The handler, called directly, with nothing in front of it. */
    private function controller(): SupportAccessOperatorController
    {
        return new SupportAccessOperatorController();
    }

    /**
     * A store owned by a merchant, whose id is neither 1 nor its owner's.
     *
     * `PlatformUploaderDoorsTest::aStoreWhoseIdIsNobodyElses()`'s reason: when the store under test
     * is store 1 owned by user 1, "the route's store", "store 1" and "its owner's id" are ONE
     * number and four wrong-target mutants survive.
     *
     * @return array{0: User, 1: \App\Models\Store}
     */
    private function merchantWithAStore(): array
    {
        /* A DECOY FIRST, so the store under test is not store 1. `makeStore()` hands out ids from
           1, and on a fresh database "the store under test", "store 1" and "its owner's user id"
           collapse into one number -- the measured reason `PlatformUploaderDoorsTest` has its own
           helper for this. The decoy belongs to a DIFFERENT merchant, so it is also the second
           tenant every cross-tenant assertion needs. */
        $this->makeStore($this->makeMerchant());

        /* AND ONE MORE BARE MERCHANT, which separates the two id SEQUENCES rather than just
           shifting one. With a single decoy pair the subject's user id and store id both landed on
           2 in the case that creates no operator first, and the assertion below caught it. */
        $this->makeMerchant();

        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant);

        $this->assertNotSame(1, (int) $store->id, 'the fixture store is store 1 again');
        $this->assertNotSame((int) $merchant->id, (int) $store->id,
            'the store id equals its owner id, so a wrong-target mutant cannot be seen');

        return [$merchant, $store];
    }

    /**
     * PREMISE: the screen exists, the operator can open it, and it is not the dashboard.
     *
     * `ActivatedModule()` makes every module gate answer `redirect()->route('dashboard')`, which is
     * **HTTP 200 on the dashboard** — a status assertion photographs the wrong screen. So the body
     * is asserted to carry this page's own handle.
     */
    #[Test]
    public function test_premise_the_operator_can_open_the_support_access_queue(): void
    {
        $operator = $this->makePlatformAdmin();

        $response = $this->actingAs($operator)->get('/platform/support-access');

        $response->assertStatus(200);
        $response->assertSee('data-ss-support-access-queue', false);
    }

    /** The queue lists a grant somebody has asked for, across tenants. */
    #[Test]
    public function test_the_queue_lists_a_pending_grant_and_names_its_store_and_reason(): void
    {
        $operator = $this->makePlatformAdmin();
        [, $store] = $this->merchantWithAStore();

        $grant = SupportAccessGrants::request(
            $operator, (int) $store->id, AccessKind::SUPPORT, SupportAccessScope::ORDERS,
            'Refund stuck on order 4182', 60
        );

        $response = $this->actingAs($operator)->get('/platform/support-access');

        $response->assertStatus(200);
        $response->assertSee('data-ss-support-access-grant="' . $grant->id . '"', false);
        $response->assertSee('Refund stuck on order 4182', false);
        $response->assertSee($store->name, false);
    }

    /**
     * A MERCHANT IS REFUSED BY THE HANDLER'S OWN CLAUSE, not by the route's middleware.
     *
     * `GAP-307`: the route answers 403 for a merchant whether or not this clause exists, so the
     * clause is asserted where it lives.
     */
    #[Test]
    public function test_the_handler_itself_refuses_a_merchant(): void
    {
        $merchant = $this->makeMerchant();

        $this->actingAs($merchant);

        try {
            $this->controller()->index(Request::create('/platform/support-access'));
            $this->fail('the handler admitted a merchant with the route gate absent');
        } catch (HttpException $refusal) {
            $this->assertSame(403, $refusal->getStatusCode(),
                'the handler refused a merchant for some reason other than authorization');
        }
    }

    /**
     * A `Customer` ROW TYPED `super admin` IS REFUSED, and this is the measured defect shape rather
     * than a hypothetical: `customers` has a `type` column with `'type'` in `$fillable`, and
     * `UserPolicy::isOperator()` is untyped — so `plan.disable` answered **200** for exactly this
     * principal. `instanceof User` must come FIRST.
     */
    #[Test]
    public function test_the_handler_refuses_a_customer_carrying_the_operators_type(): void
    {
        [, $store] = $this->merchantWithAStore();

        $customer = Customer::create([
            'name' => 'Lookalike',
            'email' => 'lookalike-' . $this->uniqueFixtureRef() . '@example.com',
            'password' => bcrypt('secret-password'),
            'type' => 'super admin',
            'store_id' => (int) $store->id,
            'created_by' => (int) $store->created_by,
        ]);

        /*
         * LEG A -- THE CUSTOMERS GUARD, which is the production shape: `CustomAuth` logs a token's
         * owner into the guard matching its tokenable class, so a `Customer` lands on `customers`
         * and never on `web`.
         */
        $this->actingAs($customer, 'customers');

        try {
            $this->controller()->index(Request::create('/platform/support-access'));
            $this->fail('a Customer row typed "super admin" reached the operator queue');
        } catch (HttpException $refusal) {
            $this->assertSame(403, $refusal->getStatusCode());
        }

        /*
         * AND THE PREMISE THAT SAYS WHICH CLAUSE ANSWERED, because leg A alone does NOT reach the
         * `instanceof`. MEASURED by mutation: deleting `$actor instanceof User` from
         * `SupportAccessQueue::permits()` left leg A GREEN. The handler reads
         * `Auth::guard('web')` EXPLICITLY, so a principal on the `customers` guard is already
         * `null` here and the refusal is about a null rather than about a `Customer` — which is
         * stronger than `PlatformOperatorOnly`, whose `auth()->user()` reads the DEFAULT guard and
         * therefore DOES see that `Customer`. A test that cannot tell the two readings apart is
         * this project's most common failure mode, so both are asserted.
         */
        $this->assertNull(\Illuminate\Support\Facades\Auth::guard('web')->user(),
            'PREMISE FAILED: a Customer on the `customers` guard is visible to '
            . '`Auth::guard(\'web\')`, so leg B below is not the only thing driving the '
            . '`instanceof` clause and this comment is wrong.');

        /*
         * LEG B -- THE SAME `Customer` PUT ON THE `web` GUARD, which is the only input that makes
         * the two readings disagree and so the only one that drives the `instanceof`. This is the
         * measured `plan.disable` defect exactly: `UserPolicy::isOperator()` is untyped and
         * `customers` has a `type` column in `$fillable`, so this principal satisfies
         * `isOperator()` on its own and that route answered **HTTP 200**.
         */
        $this->app['auth']->guard('web')->setUser($customer);

        $this->assertSame(
            $customer->id,
            \Illuminate\Support\Facades\Auth::guard('web')->user()->id,
            'PREMISE FAILED: the Customer is not on the web guard, so the instanceof clause is '
            . 'still not being driven.'
        );
        $this->assertTrue(UserPolicy::isOperator($customer),
            'PREMISE FAILED: this Customer does not satisfy isOperator(), so refusing it says '
            . 'nothing about the instanceof clause.');

        try {
            $this->controller()->index(Request::create('/platform/support-access'));
            $this->fail('a Customer row typed "super admin" on the web guard reached the operator queue');
        } catch (HttpException $refusal) {
            $this->assertSame(403, $refusal->getStatusCode());
        }
    }

    /**
     * THE OPERATOR ASKS FOR ACCESS — AND THE ROW IT WRITES AUTHORISES NOTHING.
     *
     * That second half is the requirement, not a nicety: `SUPPORT-004` is consent, so a screen that
     * let an operator write themselves a live grant would be the self-authorisation the decision
     * exists to end. The gate is asked directly.
     */
    #[Test]
    public function test_the_operator_can_ask_for_access_and_the_grant_it_writes_is_inert(): void
    {
        $operator = $this->makePlatformAdmin();
        [, $store] = $this->merchantWithAStore();

        $response = $this->actingAs($operator)->post('/platform/support-access', [
            'store_id' => (int) $store->id,
            'kind' => AccessKind::SUPPORT,
            'scope' => SupportAccessScope::ORDERS,
            'reason' => 'Shopper reports a missing order confirmation',
            'duration_minutes' => 60,
        ]);

        $response->assertRedirect(route('platform.support_access.index'));

        $row = DB::table('support_access_grants')
            ->where('store_id', (int) $store->id)
            ->first();

        $this->assertNotNull($row, 'no grant was written');
        $this->assertSame((int) $store->created_by, (int) $row->merchant_id,
            'the merchant was not derived from the store');
        $this->assertSame((int) $operator->id, (int) $row->grantee_id);
        $this->assertNull($row->consented_at, 'the operator consented on the merchant\'s behalf');

        $grant = SupportAccessGrant::find($row->id);

        $this->assertFalse(
            SupportAccessGate::grantIsActive($grant, SupportAccessScope::ORDERS),
            'a grant the operator wrote for themselves is already active, which is self-authorisation'
        );
    }

    /**
     * A SCOPE OR KIND THAT IS NOT IN THE DECLARED SET WRITES NOTHING.
     *
     * `SupportAccessGrants::request()` refuses both by throwing, and an uncaught
     * `InvalidArgumentException` is an HTTP 500 — which is a refusal a probe cannot distinguish
     * from a crash. The handler validates first, so the answer is a redirect with the field's own
     * message and an empty table.
     */
    #[Test]
    public function test_an_undeclared_scope_is_refused_and_writes_no_grant(): void
    {
        $operator = $this->makePlatformAdmin();
        [, $store] = $this->merchantWithAStore();

        $response = $this->actingAs($operator)->post('/platform/support-access', [
            'store_id' => (int) $store->id,
            'kind' => AccessKind::SUPPORT,
            'scope' => 'everything-everywhere',
            'reason' => 'Because I said so',
            'duration_minutes' => 60,
        ]);

        $response->assertSessionHasErrors('scope');
        $this->assertSame(0, DB::table('support_access_grants')->count(),
            'an undeclared scope wrote a grant');
    }

    /**
     * A DURATION ABOVE THE CONFIGURED CEILING WRITES NOTHING. The ceiling is the owner's
     * (`J30`'s second value, a placeholder); that it is ENFORCED is not.
     */
    #[Test]
    public function test_a_duration_above_the_configured_ceiling_is_refused(): void
    {
        $operator = $this->makePlatformAdmin();
        [, $store] = $this->merchantWithAStore();

        $ceiling = AccessKind::maxDurationMinutes(AccessKind::SUPPORT);

        $response = $this->actingAs($operator)->post('/platform/support-access', [
            'store_id' => (int) $store->id,
            'kind' => AccessKind::SUPPORT,
            'scope' => SupportAccessScope::ORDERS,
            'reason' => 'A week of access for a five minute question',
            'duration_minutes' => $ceiling + 1,
        ]);

        $response->assertSessionHasErrors('duration_minutes');
        $this->assertSame(0, DB::table('support_access_grants')->count());
    }

    /**
     * A STORE ID NAMING NO ROW IS A REFUSAL, NOT AN HTTP 500.
     *
     * `SAAS-001`'s measured shape, four times over: a door that dereferences a row it did not find
     * answers 500, and a 500 is indistinguishable from a crash to anyone probing it.
     */
    #[Test]
    public function test_a_store_id_naming_no_row_is_refused_rather_than_crashing(): void
    {
        $operator = $this->makePlatformAdmin();

        $response = $this->actingAs($operator)->post('/platform/support-access', [
            'store_id' => 987654321,
            'kind' => AccessKind::SUPPORT,
            'scope' => SupportAccessScope::ORDERS,
            'reason' => 'Looking for a store that does not exist',
            'duration_minutes' => 60,
        ]);

        $this->assertNotSame(500, $response->getStatusCode(),
            'an unknown store id crashed the request');
        $response->assertSessionHasErrors('store_id');
        $this->assertSame(0, DB::table('support_access_grants')->count());
    }

    /**
     * THE GRANTEE MAY NOT APPROVE THEIR OWN EMERGENCY ACCESS, THROUGH THE SCREEN.
     *
     * `SupportAccessGrants::decide()` refuses it and `SupportAccessGate::emergencyIsApproved()`
     * ignores it — two layers already. This asserts the third: the screen does not offer the
     * control, and a forged POST records nothing.
     */
    #[Test]
    public function test_the_grantee_cannot_approve_their_own_emergency_access(): void
    {
        $operator = $this->makePlatformAdmin();
        [, $store] = $this->merchantWithAStore();

        $grant = SupportAccessGrants::request(
            $operator, (int) $store->id, AccessKind::EMERGENCY, SupportAccessScope::FULL,
            'Storefront down, merchant unreachable', 60
        );

        $page = $this->actingAs($operator)->get('/platform/support-access');
        $page->assertDontSee('data-ss-support-access-approve="' . $grant->id . '"', false);

        $response = $this->actingAs($operator)
            ->post('/platform/support-access/' . $grant->id . '/approve');

        $response->assertSessionHas('error');
        $this->assertSame(0, DB::table('support_access_approvals')->count(),
            'the grantee\'s own approval was recorded');
        $this->assertFalse(
            SupportAccessGate::grantIsActive($grant->fresh(), SupportAccessScope::FULL),
            'an operator approved their own emergency access into a live grant'
        );
    }

    /**
     * TWO DISTINCT OPERATORS APPROVING MAKES AN EMERGENCY GRANT LIVE, and one of them is not enough.
     *
     * The count is `config('support_access.emergency.required_approvals')` — read from the config
     * rather than typed here, so the case follows the owner's number if it changes.
     */
    #[Test]
    public function test_two_distinct_operators_approving_makes_an_emergency_grant_live(): void
    {
        config(['support_access.emergency.required_approvals' => 2]);

        $grantee = $this->makePlatformAdmin();
        $first = $this->makePlatformAdmin();
        $second = $this->makePlatformAdmin();
        [, $store] = $this->merchantWithAStore();

        $grant = SupportAccessGrants::request(
            $grantee, (int) $store->id, AccessKind::EMERGENCY, SupportAccessScope::FULL,
            'Payments failing for every shopper on this store', 60
        );

        $this->actingAs($first)->post('/platform/support-access/' . $grant->id . '/approve')
            ->assertSessionHas('success');

        $this->assertFalse(
            SupportAccessGate::grantIsActive($grant->fresh(), SupportAccessScope::FULL),
            'one approval satisfied a two-approver rule'
        );

        $this->actingAs($second)->post('/platform/support-access/' . $grant->id . '/approve')
            ->assertSessionHas('success');

        $this->assertTrue(
            SupportAccessGate::grantIsActive($grant->fresh(), SupportAccessScope::FULL),
            'two distinct approvals did not make the emergency grant live'
        );
    }

    /** ONE DECLINE IS FATAL, however many approvals sit beside it. `SUPPORT-005`. */
    #[Test]
    public function test_one_decline_through_the_screen_is_fatal(): void
    {
        config(['support_access.emergency.required_approvals' => 2]);

        $grantee = $this->makePlatformAdmin();
        $first = $this->makePlatformAdmin();
        $second = $this->makePlatformAdmin();
        $third = $this->makePlatformAdmin();
        [, $store] = $this->merchantWithAStore();

        $grant = SupportAccessGrants::request(
            $grantee, (int) $store->id, AccessKind::EMERGENCY, SupportAccessScope::FULL,
            'Suspected fraud ring operating through this store', 60
        );

        $this->actingAs($first)->post('/platform/support-access/' . $grant->id . '/decline');
        $this->actingAs($second)->post('/platform/support-access/' . $grant->id . '/approve');
        $this->actingAs($third)->post('/platform/support-access/' . $grant->id . '/approve');

        $this->assertSame(1, DB::table('support_access_approvals')
            ->where('decision', SupportAccessApproval::DECLINED)->count());

        $this->assertFalse(
            SupportAccessGate::grantIsActive($grant->fresh(), SupportAccessScope::FULL),
            'two approvals outvoted a decline'
        );
    }

    /** ONE DECISION PER APPROVER: posting twice is refused rather than counted twice. */
    #[Test]
    public function test_an_approver_cannot_decide_twice(): void
    {
        config(['support_access.emergency.required_approvals' => 2]);

        $grantee = $this->makePlatformAdmin();
        $approver = $this->makePlatformAdmin();
        [, $store] = $this->merchantWithAStore();

        $grant = SupportAccessGrants::request(
            $grantee, (int) $store->id, AccessKind::EMERGENCY, SupportAccessScope::FULL,
            'Database rows missing for this merchant', 60
        );

        $this->actingAs($approver)->post('/platform/support-access/' . $grant->id . '/approve');
        $second = $this->actingAs($approver)
            ->post('/platform/support-access/' . $grant->id . '/approve');

        $second->assertSessionHas('error');
        $this->assertSame(1, DB::table('support_access_approvals')->count(),
            'one approver satisfied a two-approver rule by posting twice');
        $this->assertFalse(
            SupportAccessGate::grantIsActive($grant->fresh(), SupportAccessScope::FULL)
        );

        /*
         * AND THE CONTROL IS WITHDRAWN FROM THE SCREEN, which is what the QUEUE's own clause does
         * and the only thing it does. MEASURED by mutation: with the clause deleted from
         * `SupportAccessQueue::isApprovableBy()` the three assertions above stayed GREEN, because
         * `SupportAccessGrants::decide()` refuses a duplicate by throwing and the handler catches
         * it into the same error flash. Two layers by design -- the writer is the door -- but a
         * battery where the screen clause has no test is a battery that cannot see it go.
         */
        $page = $this->actingAs($approver)->get('/platform/support-access');
        $page->assertSee('data-ss-support-access-grant="' . $grant->id . '"', false);
        $page->assertDontSee('data-ss-support-access-approve="' . $grant->id . '"', false);
    }

    /**
     * THE OWNER'S APPROVER PERMISSION, WHEN IT IS SET, IS WHAT MAKES THE ELIGIBILITY CLAUSE BITE.
     *
     * `SUPPORT-005` (a) leaves *who may approve* to the owner and `approver_permission` ships
     * `null`, under which `SupportAccessGate::approverIsEligible()`'s rule is "any platform
     * operator but the grantee" -- the same question `SupportAccessQueue::permits()` asks. SO IN
     * THE SHIPPED CONFIGURATION THE TWO CLAUSES CANNOT DISAGREE, and that is not a reason to drop
     * one: MEASURED by mutation, deleting the eligibility clause left
     * `test_two_distinct_operators_approving_makes_an_emergency_grant_live` GREEN, because both
     * approvers in it are eligible under either reading. CLAUDE.md: *when a mutation survives, do
     * not weaken the mutation; ask what input would make the two behaviours disagree.*
     *
     * This is that input. With a permission name configured, `isAbleTo()` is asked -- and there is
     * no super-admin bypass in this application's Laratrust setup, so `isAbleTo()` REFUSES the
     * platform operator for a name they have not been granted. Every operator becomes ineligible,
     * the control is withheld, and a forged post records nothing.
     *
     * It also documents the owner's choice rather than pre-empting it: this is what setting that
     * value DOES, measured, and the value itself is untouched.
     */
    #[Test]
    public function test_a_configured_approver_permission_withholds_the_control_from_an_operator_without_it(): void
    {
        config([
            'support_access.emergency.required_approvals' => 2,
            'support_access.emergency.approver_permission' => 'Approve Emergency Support Access',
        ]);

        $grantee = $this->makePlatformAdmin();
        $approver = $this->makePlatformAdmin();
        [, $store] = $this->merchantWithAStore();

        $grant = SupportAccessGrants::request(
            $grantee, (int) $store->id, AccessKind::EMERGENCY, SupportAccessScope::FULL,
            'Store unreachable and the merchant is not answering', 60
        );

        /* PREMISE: this operator passes the IDENTITY gate, so a refusal below is the eligibility
           clause and not `permits()` answering first. */
        $this->assertTrue(\App\Support\SupportAccess\SupportAccessQueue::permits($approver),
            'PREMISE FAILED: the approver does not even pass permits(), so this case is not '
            . 'measuring the eligibility clause.');
        $this->assertFalse($approver->isAbleTo('Approve Emergency Support Access'),
            'PREMISE FAILED: the operator somehow holds the configured permission, so the clause '
            . 'cannot refuse them and this case proves nothing.');

        $page = $this->actingAs($approver)->get('/platform/support-access');
        $page->assertSee('data-ss-support-access-grant="' . $grant->id . '"', false);
        $page->assertDontSee('data-ss-support-access-approve="' . $grant->id . '"', false);

        $this->actingAs($approver)
            ->post('/platform/support-access/' . $grant->id . '/approve')
            ->assertSessionHas('error');

        $this->assertSame(0, DB::table('support_access_approvals')->count(),
            'an operator without the configured approver permission recorded an approval');
        $this->assertFalse(
            SupportAccessGate::grantIsActive($grant->fresh(), SupportAccessScope::FULL)
        );
    }

    /** A SUPPORT GRANT IS NOT APPROVED. `SUPPORT-005`'s «منفصل», from the operator's side. */
    #[Test]
    public function test_a_support_grant_offers_no_approval_control_and_a_forged_post_records_nothing(): void
    {
        $grantee = $this->makePlatformAdmin();
        $approver = $this->makePlatformAdmin();
        [, $store] = $this->merchantWithAStore();

        $grant = SupportAccessGrants::request(
            $grantee, (int) $store->id, AccessKind::SUPPORT, SupportAccessScope::ORDERS,
            'Ordinary support question about a refund', 60
        );

        $page = $this->actingAs($approver)->get('/platform/support-access');
        $page->assertSee('data-ss-support-access-grant="' . $grant->id . '"', false);
        $page->assertDontSee('data-ss-support-access-approve="' . $grant->id . '"', false);

        $this->actingAs($approver)
            ->post('/platform/support-access/' . $grant->id . '/approve')
            ->assertSessionHas('error');

        $this->assertSame(0, DB::table('support_access_approvals')->count(),
            'an approval was recorded against an ordinary support grant, collapsing the two paths');
    }

    /** The operator may end a grant early, and it is recorded as theirs. */
    #[Test]
    public function test_the_operator_can_end_a_grant_early(): void
    {
        $operator = $this->makePlatformAdmin();
        [, $store] = $this->merchantWithAStore();

        $grant = SupportAccessGrants::request(
            $operator, (int) $store->id, AccessKind::SUPPORT, SupportAccessScope::ORDERS,
            'Finished looking at the refund', 60
        );

        $this->actingAs($operator)
            ->post('/platform/support-access/' . $grant->id . '/revoke')
            ->assertSessionHas('success');

        $row = DB::table('support_access_grants')->where('id', $grant->id)->first();

        $this->assertNotNull($row->revoked_at, 'the grant was not ended');
        $this->assertSame((int) $operator->id, (int) $row->revoked_by);
    }

    /**
     * EVERY WRITER REFUSES A NON-OPERATOR WITH THE ROUTE GATE OUT OF THE WAY.
     *
     * ADDED AFTER AN INDEPENDENT AUTHORIZATION REVIEW OF THIS SLICE, AND THE FINDING WAS ABOUT
     * EVIDENCE RATHER THAN ACCESS. The handler-level gate was driven directly for the READER only:
     * `store()`, `record()` (behind `approve()`/`decline()`) and `revoke()` each call
     * `refuseAnyoneButTheOperator()`, but every case touching them went over HTTP as an operator,
     * so no test put a merchant or a `web`-guard `Customer` in front of a WRITER with
     * `PlatformOperatorOnly` out of the way. That is `GAP-307`'s shape in the direction this file
     * had not covered -- and this file's own docblock claimed otherwise, which is the part that
     * mattered, because `PlatformOperatorOnlyPrincipalTest` (a required-suite ratchet) repeated the
     * claim and a reader trusts that file most. All three sentences are corrected.
     *
     * NO ESCALATION WAS AVAILABLE EVEN WITH A HANDLER GATE REMOVED -- the review checked each
     * writer's worst case -- because `PlatformOperatorOnly` aborts first and each writer has a
     * SECOND independent refusal inside `SupportAccessGrants`: `request()`'s requester clause,
     * `decide()`'s `approverIsEligible()`, and `revoke()`'s merchant/grantee/operator clause. The
     * cost of the gap was that the battery could not SEE those clauses disappear, which is reason
     * enough: an untested control reads as a finished one.
     *
     * THE PATTERN IS `PlatformIncidentsScreenTest::test_every_action_refuses_a_non_operator_with_the_route_gate_removed`,
     * cited by this controller's own docblock as the precedent and now actually followed.
     *
     * KEYED ON 403 AND ON A REAL GRANT, so the refusal cannot be the not-found branch: the gate is
     * the first statement in each handler, so a 404 here would mean the gate had been skipped. And
     * the tables are counted either side, because a 403 thrown AFTER a write is a half-done state
     * and not a refusal.
     */
    #[Test]
    public function test_every_writer_refuses_a_non_operator_with_the_route_gate_removed(): void
    {
        $operator = $this->makePlatformAdmin();
        [$merchant, $store] = $this->merchantWithAStore();

        $grant = SupportAccessGrants::request(
            $operator, (int) $store->id, AccessKind::EMERGENCY, SupportAccessScope::FULL,
            'A grant for the writers to refuse against', 60
        );

        $customer = Customer::create([
            'name' => 'Writer Lookalike',
            'email' => 'writer-lookalike-' . $this->uniqueFixtureRef() . '@example.com',
            'password' => bcrypt('secret-password'),
            'type' => 'super admin',
            'store_id' => (int) $store->id,
            'created_by' => (int) $store->created_by,
        ]);

        $grantsBefore = DB::table('support_access_grants')->count();
        $approvalsBefore = DB::table('support_access_approvals')->count();

        /* A VALID PAYLOAD for `store()`, so a refusal cannot be the validator answering first.
           The gate is the handler's first statement, so validation is never reached -- which is
           exactly what makes an invalid payload the wrong instrument here. */
        $writers = [
            'store' => fn () => $this->controller()->store(Request::create(
                '/platform/support-access',
                'POST',
                [
                    'store_id' => (int) $store->id,
                    'kind' => AccessKind::SUPPORT,
                    'scope' => SupportAccessScope::ORDERS,
                    'reason' => 'A payload that would otherwise be accepted',
                    'duration_minutes' => 60,
                ]
            )),
            'approve' => fn () => $this->controller()->approve(
                Request::create('/platform/support-access/' . $grant->id . '/approve', 'POST'),
                (string) $grant->id
            ),
            'revoke' => fn () => $this->controller()->revoke(
                Request::create('/platform/support-access/' . $grant->id . '/revoke', 'POST'),
                (string) $grant->id
            ),
        ];

        foreach (['merchant', 'customer-typed-operator'] as $who) {
            if ($who === 'merchant') {
                $this->actingAs($merchant);
            } else {
                /* LEG B'S PRINCIPAL: the `Customer` on the WEB guard, which is the only input that
                   reaches the `instanceof` clause -- the handler reads `Auth::guard('web')`
                   explicitly, so a `customers`-guard principal is already null there. */
                $this->app['auth']->guard('web')->setUser($customer);
                $this->assertTrue(UserPolicy::isOperator($customer),
                    'PREMISE FAILED: this Customer does not satisfy isOperator(), so refusing it '
                    . 'says nothing about the instanceof clause.');
            }

            foreach ($writers as $name => $call) {
                try {
                    $call();
                    $this->fail($name . '() admitted a ' . $who . ' with the route gate absent');
                } catch (HttpException $refusal) {
                    $this->assertSame(403, $refusal->getStatusCode(),
                        $name . '() refused a ' . $who . ' for some reason other than '
                        . 'authorization. A 404 would mean the gate was skipped and the lookup '
                        . 'answered instead.');
                }
            }
        }

        $this->assertSame($grantsBefore, DB::table('support_access_grants')->count(),
            'a writer refused a non-operator AFTER writing a grant, which is a half-done state '
            . 'and not a refusal');
        $this->assertSame($approvalsBefore, DB::table('support_access_approvals')->count(),
            'a writer refused a non-operator AFTER recording an approval');
    }

    /**
     * A NON-STRING `kind` IS A FIELD ERROR, NOT AN HTTP 500.
     *
     * FOUND BY THE SAME INDEPENDENT REVIEW. `store()` reads `kind` BEFORE validating, to pick which
     * configured ceiling to validate the duration against -- and `kind[]=support` made that read an
     * array-to-string conversion, which Laravel rethrows as `ErrorException`: **HTTP 500**, from a
     * method whose own docblock rule is *"NO HTTP 500 FOR A MALFORMED ID OR AN UNKNOWN ROW"*. Only
     * an authenticated operator can reach it and nothing leaks, so it is self-inflicted rather than
     * a hole -- and it misses the standard this file sets for every other input.
     */
    #[Test]
    public function test_an_array_kind_is_a_field_error_rather_than_a_crash(): void
    {
        $operator = $this->makePlatformAdmin();
        [, $store] = $this->merchantWithAStore();

        $response = $this->actingAs($operator)->post('/platform/support-access', [
            'store_id' => (int) $store->id,
            'kind' => [AccessKind::SUPPORT],
            'scope' => SupportAccessScope::ORDERS,
            'reason' => 'An array where a word belongs',
            'duration_minutes' => 60,
        ]);

        $this->assertNotSame(500, $response->getStatusCode(),
            'an array `kind` crashed the request before the validator could answer');
        $response->assertSessionHasErrors('kind');
        $this->assertSame(0, DB::table('support_access_grants')->count(),
            'an array `kind` wrote a grant');
    }

    /**
     * A GRANT SEGMENT THAT IS NOT A RUN OF DIGITS IS A 404, NOT A CRASH AND NOT A MATCH.
     *
     * `whereKey('abc')` on SQLite matches a row whose id is 0, and MySQL coerces a string to an
     * integer in an `id = ?` comparison. `KycVerificationController::numericId()`'s measured reason.
     */
    #[Test]
    public function test_a_non_numeric_grant_segment_is_not_found(): void
    {
        $operator = $this->makePlatformAdmin();

        $response = $this->actingAs($operator)
            ->post('/platform/support-access/not-an-id/approve');

        $this->assertNotSame(500, $response->getStatusCode(),
            'a non-numeric grant segment crashed the request');
        $response->assertStatus(404);
    }

    /**
     * NOTHING IN THIS CHANGE READS `support_access.enforce`.
     *
     * `J30` is *"measure first, then enforce"*, and a screen that quietly started enforcing would
     * answer a question the owner reserved. A census over the comment-stripped source of the three
     * files this slice adds — comment-stripped because a docblock explaining that enforcement is
     * NOT read would otherwise satisfy the search it is explaining (CLAUDE.md §3, hit eight times).
     */
    #[Test]
    public function test_this_slice_does_not_read_the_enforcement_switch(): void
    {
        $files = [
            'app/Http/Controllers/SupportAccessOperatorController.php',
            'app/Support/SupportAccess/SupportAccessQueue.php',
            'resources/views/superadmin/support_access_queue.blade.php',
        ];

        foreach ($files as $file) {
            $this->assertFileExists(base_path($file));

            // Blade comments and PHP comments both, since one of the three is a view.
            $stripped = str_ends_with($file, '.blade.php')
                ? (string) preg_replace(
                    '/\{\{--.*?--\}\}/s',
                    '',
                    (string) file_get_contents(base_path($file))
                )
                : $this->sourceWithoutComments($file);

            $this->assertStringNotContainsString('support_access.enforce', $stripped,
                basename($file) . ' reads the enforcement switch. J30 authorised the measurement '
                . 'and the surfaces, not enforcement.');
            $this->assertStringNotContainsString('SupportAccessGate::isEnforced', $stripped,
                basename($file) . ' reads the enforcement switch through the gate.');
        }
    }
}
