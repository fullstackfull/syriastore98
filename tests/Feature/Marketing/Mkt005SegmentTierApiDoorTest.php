<?php

namespace Tests\Feature\Marketing;

use App\Http\Controllers\Api\CustomerSegmentTierApiController;
use App\Models\CustomerSegment;
use App\Models\CustomerSegmentMember;
use App\Models\DeliveryBoy;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `MKT-005` / `GAP-191` — THE ADMIN API'S READ DOOR ONTO A SEGMENT'S MEMBERSHIP TIER.
 * =================================================================================================
 *
 * The gap, measured before the door was written: `customer-segments` and `tier_public_name` occurred
 * ZERO times in `routes/api.php` and in `Api\DashboardController`, so the tier — the one segment
 * field that reaches a SHOPPER — was publishable from a browser and unreadable from the phone.
 *
 * -------------------------------------------------------------------------------------------------
 * EVERY REFUSAL IS KEYED ON ITS REASON, NEVER ON ITS STATUS
 * -------------------------------------------------------------------------------------------------
 *
 * `ApiResponser::error()` answers HTTP **200** with `status: 0` by default, so *every* refusal this
 * door makes has the same status as every other AND the same status as a success. A status
 * assertion here would be satisfied by all four refusals and prove none. Each case below reads the
 * `message`.
 *
 * -------------------------------------------------------------------------------------------------
 * THE HANDLER IS DRIVEN DIRECTLY AS WELL AS OVER HTTP
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md: *"A HANDLER-LEVEL CHECK BEHIND AN `abort()`ING MIDDLEWARE IS INVISIBLE TO AN HTTP
 * TEST"* — `PlanController::planDisable` admitted a `Customer` typed `super admin` behind a gate
 * whose HTTP tests were green. `custom.auth` answers 401 for a missing token before this handler
 * runs, so the HTTP cases below cannot see the handler's own principal test at all. The direct-call
 * cases do.
 *
 * -------------------------------------------------------------------------------------------------
 * THREE TOKEN KINDS, BECAUSE A CUSTOMER-TOKEN PROBE CANNOT TEST THE TRAP
 * -------------------------------------------------------------------------------------------------
 *
 * `custom.auth` logs a token's owner into the guard matching the TOKENABLE CLASS, so a `Customer`'s
 * and a `DeliveryBoy`'s token both PASS it on an `api/admin` route while `auth('web')` stays null. A
 * `Customer` token takes the SAFE branch of the shape that produced thirty-one measured defects
 * here, so a merchant, a customer AND a driver token are all driven.
 *
 * -------------------------------------------------------------------------------------------------
 * THE SEGMENT ROWS ARE READ BACK RAW
 * -------------------------------------------------------------------------------------------------
 *
 * `CustomerSegment` is in neither `scoped_models` nor the `Cachable` set, so an Eloquent read in a
 * test body carries no tenant predicate at all — which is why the cross-tenant case asserts the
 * response and not a model lookup.
 *
 * @see \App\Http\Controllers\Api\CustomerSegmentTierApiController
 * @see \App\Http\Controllers\CustomerSegmentController::show()  the web twin
 */
class Mkt005SegmentTierApiDoorTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const CONTROLLER = 'app/Http/Controllers/Api/CustomerSegmentTierApiController.php';

    private const RESOLVER = 'app/Support/Api/AdminApiStore.php';


    /*
     * ============================================================================================
     * THE WRITE DOOR. `POST api/admin/customer-segments/{id}/tier`.
     *
     * The read half of this door shipped and the write half did not, so the Flutter admin could print
     * a tier label and not change it while the web could. These cases are its AUTHORIZATION, keyed on
     * the refusal REASON rather than the status -- a gateless handler's own "not found" branch answers
     * with the same envelope as a gate, so a status assertion photographs both as one fact.
     * ============================================================================================
     */

    public function test_the_write_route_is_declared_once_inside_the_admin_group_with_the_family_middleware(): void
    {
        $routes = collect(\Route::getRoutes()->getRoutes())
            ->filter(static fn ($r): bool => $r->uri() === 'api/admin/customer-segments/{id}/tier')
            ->values();

        /*
         * TWO ROUTES ON ONE URI IS THE CORRECT ANSWER HERE, and asserting it is the point: the read is
         * a GET and the write is a POST, so neither shadows the other. A single route on this URI
         * would mean the write was never registered; three would mean a duplicate declaration, which
         * silently drops the earlier middleware.
         */
        $this->assertCount(2, $routes, 'the read and the write must both be declared on this URI, once each');

        $write = $routes->first(static fn ($r): bool => in_array('POST', $r->methods(), true));

        $this->assertNotNull($write, 'no POST is declared on the tier URI, so the app cannot write a tier');
        $this->assertSame(
            CustomerSegmentTierApiController::class . '@update',
            $write->getActionName()
        );

        foreach (['custom.auth', 'AdminApiLog'] as $required) {
            $this->assertContains(
                $required,
                $write->gatherMiddleware(),
                "the write door lost the {$required} middleware the rest of this family carries"
            );
        }
    }

    /**
     * EACH LIMB OF THE THREE-LIMB GATE, PINNED BY THE PRINCIPAL THAT ONLY THAT LIMB ADMITS.
     *
     * The list door's own case records why: on the sibling `index()`, nine mutants were run and two
     * survived every one of 31 green cases, both in this gate, because the fixtures each satisfied a
     * second limb. A three-limb gate needs a principal per limb or two of the three are unasserted
     * while the suite reads green. The same fixtures are used here, for the same reason.
     */
    public function test_the_write_admits_each_principal_by_the_limb_that_alone_admits_them(): void
    {
        // ---- LIMB 2 ALONE: the tenant owner, holding no permission.
        $f = $this->tenant(permitted: false);
        $segment = $this->segment($f['store'], ['tier_public_name' => 'Gold members']);

        $this->assertFalse(
            (bool) $f['merchant']->isAbleTo(CustomerSegmentTierApiController::PERMISSION),
            'the owner fixture holds the permission, so limb 3 would admit it and limb 2 would again be untested'
        );

        $owned = $this->bearer($f['merchant'])
            ->postJson($this->path((int) $segment->id), ['tier_benefit' => 'Owner wrote this.']);

        $this->assertSame(1, $owned->json('status'));
        $this->assertSame('Owner wrote this.', $owned->json('data.tier.benefit'));

        // ---- LIMB 1 ALONE: the `'Super Admin'` spelling. `isOperator()` folds case so this IS the
        // operator; `creatorId()` compares `type` with a case-SENSITIVE `==` so it is NOT its own
        // tenant root; and it holds no role at all. Neither limb 2 nor limb 3 can admit it.
        $operator = User::find($this->makeMerchant(['type' => 'Super Admin'])->id);
        Cache::forget('admin_details');

        $this->assertTrue(\App\Policies\UserPolicy::isOperator($operator));
        $this->assertNotSame(
            (int) $operator->id,
            (int) $operator->creatorId(),
            'this spelling is its own tenant root, so limb 2 would admit it and limb 1 would again be untested'
        );
        $this->assertFalse((bool) $operator->isAbleTo(CustomerSegmentTierApiController::PERMISSION));

        $byOperator = $this->bearer($operator)->postJson(
            $this->path((int) $segment->id, '?store_id=' . $f['store']->id),
            ['tier_benefit' => 'Operator wrote this.']
        );

        $this->assertSame(1, $byOperator->json('status'));
        $this->assertSame('Operator wrote this.', $byOperator->json('data.tier.benefit'));

        // ---- LIMB 3 ALONE: permitted staff. `created_by` is their employer, so `creatorId()` is not
        // their own id and limb 2 cannot admit them; they are not an operator either.
        $staff = $this->staffOf($f['merchant'], $f['store'], permitted: true);
        Cache::forget('admin_details');

        $this->assertFalse(\App\Policies\UserPolicy::isOperator($staff));
        $this->assertNotSame(
            (int) $staff->id,
            (int) $staff->creatorId(),
            'the staff fixture is its own tenant root, so limb 2 would admit it and limb 3 would again be untested'
        );

        $byStaff = $this->bearer($staff)
            ->postJson($this->path((int) $segment->id), ['tier_benefit' => 'Staff wrote this.']);

        $this->assertSame(1, $byStaff->json('status'));
        $this->assertSame('Staff wrote this.', $byStaff->json('data.tier.benefit'));
    }

    public function test_a_merchant_without_the_permission_cannot_write_and_is_refused_by_reason(): void
    {
        $f = $this->tenant(permitted: false);
        $segment = $this->segment($f['store'], ['tier_benefit' => 'Untouched.']);

        /*
         * NOT THE TENANT OWNER, so limb 2 cannot admit them either -- a staff member of the tenant
         * holding no permission is the only principal all three limbs refuse.
         */
        $staff = $this->staffOf($f['merchant'], $f['store'], permitted: false);
        Cache::forget('admin_details');

        $response = $this->bearer($staff)
            ->postJson($this->path((int) $segment->id), ['tier_benefit' => 'Should not land.']);

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame(
            CustomerSegmentTierApiController::REFUSED_NOT_AUTHORISED,
            $response->json('message'),
            'the refusal must name the REASON: a "not found" here would be the gateless branch'
        );

        $this->assertSame(
            'Untouched.',
            (string) CustomerSegment::withoutGlobalScopes()->findOrFail($segment->id)->tier_benefit,
            'a refused caller still wrote'
        );
    }

    public function test_another_tenants_segment_cannot_be_written_and_is_not_found_rather_than_served(): void
    {
        $victim = $this->tenant();
        $foreign = $this->segment($victim['store'], [
            'tier_published' => true,
            'tier_public_name' => 'Victim gold',
            'tier_benefit' => 'Victim benefit.',
            'tier_rank' => 11,
        ]);

        /* A fully permitted merchant of a DIFFERENT tenant: the permission limb admits them to the
           handler, so only the store predicate stands between them and another store's row. */
        $attacker = $this->tenant();

        $response = $this->bearer($attacker['merchant'])->postJson(
            $this->path((int) $foreign->id),
            ['tier_published' => false, 'tier_public_name' => 'Taken over', 'tier_rank' => 99]
        );

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame(
            CustomerSegmentTierApiController::REFUSED_NOT_FOUND,
            $response->json('message')
        );

        /*
         * THE ROW ITSELF, READ PAST EVERY SCOPE. `CustomerSegment` IS in `scoped_models`, so a plain
         * `find()` here answers against whichever tenant happens to be resolved and would report the
         * row unchanged whether or not the predicate works -- the assertion that passes for the wrong
         * reason this codebase records.
         */
        $stored = CustomerSegment::withoutGlobalScopes()->findOrFail($foreign->id);
        $this->assertSame(1, (int) $stored->tier_published, 'another tenant unpublished this tier');
        $this->assertSame('Victim gold', (string) $stored->tier_public_name);
        $this->assertSame('Victim benefit.', (string) $stored->tier_benefit);
        $this->assertSame(11, (int) $stored->tier_rank);
    }

    public function test_an_operator_who_names_no_store_cannot_write_into_store_one(): void
    {
        /*
         * `getCurrentStore()` answers a literal `1` for a `super admin` who has chosen nothing, so an
         * operator naming no store must be REFUSED rather than silently writing into whichever tenant
         * happens to hold store id 1. The decoy in `tenant()` burns that id for exactly this.
         */
        $f = $this->tenant();
        $segment = $this->segment($f['store'], ['tier_benefit' => 'Untouched.']);

        $operator = User::find($this->makeMerchant(['type' => 'super admin', 'current_store' => 1])->id);
        Cache::forget('admin_details');

        $response = $this->bearer($operator)
            ->postJson($this->path((int) $segment->id), ['tier_benefit' => 'Should not land.']);

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertContains(
            $response->json('message'),
            [CustomerSegmentTierApiController::REFUSED_NO_STORE, CustomerSegmentTierApiController::REFUSED_NOT_FOUND],
            'an operator naming no store was neither refused for want of a store nor told the row is absent'
        );

        $this->assertSame(
            'Untouched.',
            (string) CustomerSegment::withoutGlobalScopes()->findOrFail($segment->id)->tier_benefit
        );
    }

    public function test_a_customer_token_and_a_driver_token_cannot_write(): void
    {
        /*
         * BOTH PASS `custom.auth` ON THIS ROUTE AND BOTH LEAVE `auth('web')` EMPTY. A customer-token
         * probe alone proves nothing -- it takes the safe branch -- so the driver is driven too. This
         * is the single most productive defect pattern in this codebase.
         */
        $f = $this->tenant();
        $segment = $this->segment($f['store'], ['tier_benefit' => 'Untouched.']);

        foreach ([$this->customerIn($f['store']), $this->driverIn($f['store'])] as $principal) {
            $response = $this->bearer($principal)
                ->postJson($this->path((int) $segment->id), ['tier_benefit' => 'Should not land.']);

            $response->assertStatus(200);
            $this->assertSame(0, $response->json('status'));
            $this->assertSame(
                CustomerSegmentTierApiController::REFUSED_NOT_AUTHORISED,
                $response->json('message'),
                $principal::class . ' was not refused by reason'
            );
        }

        $this->assertSame(
            'Untouched.',
            (string) CustomerSegment::withoutGlobalScopes()->findOrFail($segment->id)->tier_benefit
        );
    }

    public function test_the_write_handler_never_answers_401(): void
    {
        /*
         * THE SHIPPED FLUTTER APP FORCE-CLEARS ITS SESSION ON ANY 401, so a 401 from a refusal is a
         * user-visible logout. Every refusal in this family is a 200 carrying `status: 0`.
         */
        $f = $this->tenant(permitted: false);
        $segment = $this->segment($f['store']);
        $staff = $this->staffOf($f['merchant'], $f['store'], permitted: false);
        Cache::forget('admin_details');

        foreach ([
            [$staff, (int) $segment->id],
            [$staff, 0],
            [$f['merchant'], 999999],
        ] as [$principal, $id]) {
            $this->bearer($principal)
                ->postJson($this->path($id), ['tier_benefit' => 'x'])
                ->assertStatus(200);
        }
    }

    /*
     * ============================================================================================
     * `MKT-004` — THE CREATE AND DELETE DOORS. `POST api/admin/customer-segments` (`store`, the web
     * UPSERT) and `DELETE api/admin/customer-segments/{id}` (`destroy`).
     *
     * The list, the tier read and the tier WRITE shipped; a merchant could not CREATE a segment or
     * REMOVE one from the phone. Both handlers share this class's gate (`permits`), store resolver
     * (`AdminApiStore::forPrincipal`) and refusal set, so these cases carry the create/delete
     * BEHAVIOUR plus the full cross-tenant / token-kind / never-401 coverage for the new verbs, and
     * the one invariant the tier door cannot reach: re-saving a segment's RULE must not silently take
     * its published tier down.
     * ============================================================================================
     */

    public function test_the_write_routes_are_declared_once_with_the_family_middleware(): void
    {
        $post = $this->routeFor('POST', 'api/admin/customer-segments');
        $delete = $this->routeFor('DELETE', 'api/admin/customer-segments/{id}');

        $this->assertSame(CustomerSegmentTierApiController::class . '@store', $post['action']);
        $this->assertSame(CustomerSegmentTierApiController::class . '@destroy', $delete['action']);

        foreach (['POST create' => $post, 'DELETE' => $delete] as $label => $route) {
            foreach (['custom.auth', 'AdminApiLog'] as $expected) {
                $this->assertContains($expected, $route['middleware'], "the {$label} door lost {$expected}");
            }
        }
    }

    public function test_the_owner_creates_a_static_segment_in_their_own_store(): void
    {
        $f = $this->tenant();

        /* A FOREIGN store_id in the body must not place the segment there: the store comes from the
           principal, and `?store_id` can only SELECT among the caller's own stores. */
        $other = $this->tenant();

        $response = $this->bearer($f['merchant'])->postJson('api/admin/customer-segments', [
            'name' => 'Loyal locals',
            'kind' => CustomerSegment::KIND_STATIC,
            'store_id' => $other['store']->id,
        ]);

        $response->assertStatus(200);
        $this->assertSame(1, $response->json('status'));
        $this->assertTrue($response->json('data.created'));
        $this->assertSame('Loyal locals', $response->json('data.segment.name'));
        $this->assertSame('Segment created.', $response->json('data.message'));

        $stored = CustomerSegment::withoutGlobalScopes()->findOrFail($response->json('data.segment.id'));
        $this->assertSame((int) $f['store']->id, (int) $stored->store_id, 'a body store_id placed the segment in another tenant');
        $this->assertSame((int) $f['merchant']->id, (int) $stored->created_by);
    }

    public function test_re_posting_a_name_updates_the_rule_but_leaves_the_published_tier_alone(): void
    {
        $f = $this->tenant();

        $seg = $this->segment($f['store'], [
            'name' => 'Regulars',
            'tier_published' => true,
            'tier_public_name' => 'Gold members',
            'tier_benefit' => 'Free delivery.',
            'tier_rank' => 7,
        ]);

        /* RE-POST THE NAME, turning it dynamic with a rule AND sending tier fields that WOULD
           unpublish — the exact shape the web `store()` guards against. The rule/kind must update
           and the tier must be untouched. */
        $response = $this->bearer($f['merchant'])->postJson('api/admin/customer-segments', [
            'name' => 'Regulars',
            'kind' => CustomerSegment::KIND_DYNAMIC,
            'rules' => ['min_orders' => 2],
            'tier_published' => false,
            'tier_public_name' => '',
        ]);

        $response->assertStatus(200);
        $this->assertSame(1, $response->json('status'));
        $this->assertFalse($response->json('data.created'), 'the upsert created a second row instead of updating');
        $this->assertSame('Segment updated.', $response->json('data.message'));

        $stored = CustomerSegment::withoutGlobalScopes()->findOrFail($seg->id);
        $this->assertSame(CustomerSegment::KIND_DYNAMIC, $stored->kind, 'the kind/rule update did not land');
        $this->assertSame(1, (int) $stored->tier_published, 're-saving a rule silently unpublished the tier');
        $this->assertSame('Gold members', (string) $stored->tier_public_name);
        $this->assertSame('Free delivery.', (string) $stored->tier_benefit);
        $this->assertSame(7, (int) $stored->tier_rank);
    }

    public function test_a_dynamic_segment_with_no_rule_is_refused_by_reason(): void
    {
        $f = $this->tenant();

        $response = $this->bearer($f['merchant'])->postJson('api/admin/customer-segments', [
            'name' => 'Empty rule',
            'kind' => CustomerSegment::KIND_DYNAMIC,
        ]);

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame(CustomerSegmentTierApiController::REFUSED_DYNAMIC_NEEDS_RULE, $response->json('message'));
        $this->assertSame(0, CustomerSegment::withoutGlobalScopes()->where('name', 'Empty rule')->count());
    }

    public function test_creating_a_published_tier_with_no_public_name_is_refused_by_reason(): void
    {
        $f = $this->tenant();

        $response = $this->bearer($f['merchant'])->postJson('api/admin/customer-segments', [
            'name' => 'No label',
            'kind' => CustomerSegment::KIND_STATIC,
            'tier_published' => true,
        ]);

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame(CustomerSegmentTierApiController::REFUSED_PUBLISHED_WITHOUT_NAME, $response->json('message'));
        $this->assertSame(0, CustomerSegment::withoutGlobalScopes()->where('name', 'No label')->count());
    }

    public function test_the_owner_deletes_their_segment_and_its_memberships(): void
    {
        $f = $this->tenant();
        $seg = $this->segment($f['store']);
        $this->member($seg, $this->customerIn($f['store']));

        $response = $this->bearer($f['merchant'])->deleteJson('api/admin/customer-segments/' . $seg->id);

        $response->assertStatus(200);
        $this->assertSame(1, $response->json('status'));
        $this->assertSame((int) $seg->id, $response->json('data.deleted'));

        $this->assertSame(0, CustomerSegment::withoutGlobalScopes()->where('id', $seg->id)->count());
        $this->assertSame(
            0,
            CustomerSegmentMember::where('segment_id', $seg->id)->count(),
            'the memberships were orphaned rather than deleted with the segment'
        );
    }

    public function test_another_tenants_segment_cannot_be_deleted_and_is_not_found(): void
    {
        $victim = $this->tenant();
        $foreign = $this->segment($victim['store']);
        $this->member($foreign, $this->customerIn($victim['store']));

        $attacker = $this->tenant();

        $response = $this->bearer($attacker['merchant'])
            ->deleteJson('api/admin/customer-segments/' . $foreign->id);

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame(CustomerSegmentTierApiController::REFUSED_NOT_FOUND, $response->json('message'));

        $this->assertSame(
            1,
            CustomerSegment::withoutGlobalScopes()->where('id', $foreign->id)->count(),
            'another tenant deleted this segment'
        );
        $this->assertSame(1, CustomerSegmentMember::where('segment_id', $foreign->id)->count());
    }

    public function test_a_customer_token_and_a_driver_token_cannot_create_or_delete(): void
    {
        $f = $this->tenant();
        $seg = $this->segment($f['store']);

        foreach ([$this->customerIn($f['store']), $this->driverIn($f['store'])] as $principal) {
            $create = $this->bearer($principal)->postJson('api/admin/customer-segments', [
                'name' => 'Should not exist',
                'kind' => CustomerSegment::KIND_STATIC,
            ]);
            $create->assertStatus(200);
            $this->assertSame(0, $create->json('status'));
            $this->assertSame(CustomerSegmentTierApiController::REFUSED_NOT_AUTHORISED, $create->json('message'));

            $delete = $this->bearer($principal)->deleteJson('api/admin/customer-segments/' . $seg->id);
            $delete->assertStatus(200);
            $this->assertSame(0, $delete->json('status'));
            $this->assertSame(CustomerSegmentTierApiController::REFUSED_NOT_AUTHORISED, $delete->json('message'));
        }

        $this->assertSame(0, CustomerSegment::withoutGlobalScopes()->where('name', 'Should not exist')->count());
        $this->assertSame(1, CustomerSegment::withoutGlobalScopes()->where('id', $seg->id)->count());
    }

    public function test_staff_without_the_permission_cannot_create_or_delete_and_is_refused_by_reason(): void
    {
        $f = $this->tenant(permitted: false);
        $seg = $this->segment($f['store']);
        $staff = $this->staffOf($f['merchant'], $f['store'], permitted: false);
        Cache::forget('admin_details');

        $create = $this->bearer($staff)->postJson('api/admin/customer-segments', [
            'name' => 'Should not exist',
            'kind' => CustomerSegment::KIND_STATIC,
        ]);
        $create->assertStatus(200);
        $this->assertSame(0, $create->json('status'));
        $this->assertSame(CustomerSegmentTierApiController::REFUSED_NOT_AUTHORISED, $create->json('message'));

        $delete = $this->bearer($staff)->deleteJson('api/admin/customer-segments/' . $seg->id);
        $delete->assertStatus(200);
        $this->assertSame(0, $delete->json('status'));
        $this->assertSame(CustomerSegmentTierApiController::REFUSED_NOT_AUTHORISED, $delete->json('message'));

        $this->assertSame(1, CustomerSegment::withoutGlobalScopes()->where('id', $seg->id)->count(), 'refused staff still deleted');
    }

    public function test_the_create_and_delete_handlers_never_answer_401(): void
    {
        $f = $this->tenant(permitted: false);
        $seg = $this->segment($f['store']);
        $staff = $this->staffOf($f['merchant'], $f['store'], permitted: false);
        Cache::forget('admin_details');

        $this->bearer($staff)->postJson('api/admin/customer-segments', ['name' => 'x', 'kind' => CustomerSegment::KIND_STATIC])->assertStatus(200);
        $this->bearer($staff)->deleteJson('api/admin/customer-segments/' . $seg->id)->assertStatus(200);
        $this->bearer($f['merchant'])->deleteJson('api/admin/customer-segments/999999')->assertStatus(200);
    }

    /*
     * ============================================================================================
     * `MKT-004` — STATIC-SEGMENT MEMBER MANAGEMENT. `GET`/`POST customer-segments/{id}/members` and
     * `DELETE customer-segments/{id}/members/{customer}` (`members`/`addMember`/`removeMember`).
     *
     * The whole point of a static segment is a curated membership; these cases are its authorization
     * and its isolation — a customer resolved inside the store, a dynamic segment refused, a foreign
     * tenant's segment not found — plus the add/list/remove behaviour.
     * ============================================================================================
     */

    public function test_the_member_routes_are_declared_with_the_family_middleware(): void
    {
        $list = $this->routeFor('GET', 'api/admin/customer-segments/{id}/members');
        $add = $this->routeFor('POST', 'api/admin/customer-segments/{id}/members');
        $remove = $this->routeFor('DELETE', 'api/admin/customer-segments/{id}/members/{customer}');

        $this->assertSame(CustomerSegmentTierApiController::class . '@members', $list['action']);
        $this->assertSame(CustomerSegmentTierApiController::class . '@addMember', $add['action']);
        $this->assertSame(CustomerSegmentTierApiController::class . '@removeMember', $remove['action']);

        foreach (['GET members' => $list, 'POST members' => $add, 'DELETE member' => $remove] as $label => $route) {
            foreach (['custom.auth', 'AdminApiLog'] as $expected) {
                $this->assertContains($expected, $route['middleware'], "the {$label} door lost {$expected}");
            }
        }
    }

    public function test_the_owner_adds_lists_and_removes_a_member(): void
    {
        $f = $this->tenant();
        $seg = $this->segment($f['store']);
        $customer = $this->customerIn($f['store']);

        // ADD
        $add = $this->bearer($f['merchant'])->postJson(
            'api/admin/customer-segments/' . $seg->id . '/members',
            ['customer_id' => $customer->id]
        );
        $add->assertStatus(200);
        $this->assertSame(1, $add->json('status'));
        $this->assertFalse($add->json('data.already_member'));
        $this->assertSame(
            1,
            CustomerSegmentMember::where('segment_id', $seg->id)->where('customer_id', $customer->id)->count()
        );

        // LIST shows them, by name, and no e-mail travels.
        $list = $this->bearer($f['merchant'])->getJson('api/admin/customer-segments/' . $seg->id . '/members');
        $list->assertStatus(200);
        $this->assertSame(1, $list->json('status'));
        $this->assertSame((int) $customer->id, $list->json('data.members.0.id'));
        $this->assertIsString($list->json('data.members.0.name'));
        $this->assertArrayNotHasKey('email', (array) $list->json('data.members.0'), 'the members list must not carry e-mail');

        // REMOVE
        $remove = $this->bearer($f['merchant'])->deleteJson(
            'api/admin/customer-segments/' . $seg->id . '/members/' . $customer->id
        );
        $remove->assertStatus(200);
        $this->assertSame(1, $remove->json('status'));
        $this->assertSame(
            0,
            CustomerSegmentMember::where('segment_id', $seg->id)->where('customer_id', $customer->id)->count()
        );
    }

    public function test_adding_the_same_customer_twice_is_idempotent(): void
    {
        $f = $this->tenant();
        $seg = $this->segment($f['store']);
        $customer = $this->customerIn($f['store']);

        $this->bearer($f['merchant'])->postJson('api/admin/customer-segments/' . $seg->id . '/members', ['customer_id' => $customer->id])->assertStatus(200);
        $second = $this->bearer($f['merchant'])->postJson('api/admin/customer-segments/' . $seg->id . '/members', ['customer_id' => $customer->id]);

        $second->assertStatus(200);
        $this->assertSame(1, $second->json('status'));
        $this->assertTrue($second->json('data.already_member'), 'the second add must report the row already existed');
        $this->assertSame(1, CustomerSegmentMember::where('segment_id', $seg->id)->where('customer_id', $customer->id)->count(), 'a duplicate row was created');
    }

    public function test_a_dynamic_segment_refuses_hand_added_members(): void
    {
        $f = $this->tenant();
        $seg = $this->segment($f['store'], ['kind' => CustomerSegment::KIND_DYNAMIC, 'definition' => '{"min_orders":1}']);
        $customer = $this->customerIn($f['store']);

        $response = $this->bearer($f['merchant'])->postJson(
            'api/admin/customer-segments/' . $seg->id . '/members',
            ['customer_id' => $customer->id]
        );

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame(CustomerSegmentTierApiController::REFUSED_DYNAMIC_MEMBERS, $response->json('message'));
        $this->assertSame(0, CustomerSegmentMember::where('segment_id', $seg->id)->count());
    }

    public function test_a_customer_of_another_store_cannot_be_added(): void
    {
        $f = $this->tenant();
        $seg = $this->segment($f['store']);

        // A customer belonging to a DIFFERENT tenant.
        $other = $this->tenant();
        $foreignCustomer = $this->customerIn($other['store']);

        $response = $this->bearer($f['merchant'])->postJson(
            'api/admin/customer-segments/' . $seg->id . '/members',
            ['customer_id' => $foreignCustomer->id]
        );

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame(CustomerSegmentTierApiController::REFUSED_CUSTOMER_NOT_FOUND, $response->json('message'));
        $this->assertSame(0, CustomerSegmentMember::where('segment_id', $seg->id)->count(), 'a foreign customer was added');
    }

    public function test_another_tenants_segment_members_are_not_found_for_list_add_or_remove(): void
    {
        $victim = $this->tenant();
        $foreign = $this->segment($victim['store']);
        $victimCustomer = $this->customerIn($victim['store']);
        $this->member($foreign, $victimCustomer);

        $attacker = $this->tenant();

        foreach ([
            fn () => $this->bearer($attacker['merchant'])->getJson('api/admin/customer-segments/' . $foreign->id . '/members'),
            fn () => $this->bearer($attacker['merchant'])->postJson('api/admin/customer-segments/' . $foreign->id . '/members', ['customer_id' => $victimCustomer->id]),
            fn () => $this->bearer($attacker['merchant'])->deleteJson('api/admin/customer-segments/' . $foreign->id . '/members/' . $victimCustomer->id),
        ] as $call) {
            $response = $call();
            $response->assertStatus(200);
            $this->assertSame(0, $response->json('status'));
            $this->assertSame(CustomerSegmentTierApiController::REFUSED_NOT_FOUND, $response->json('message'));
        }

        // The victim's membership survived every attempt.
        $this->assertSame(1, CustomerSegmentMember::where('segment_id', $foreign->id)->count());
    }

    public function test_a_customer_token_and_a_driver_token_cannot_manage_members(): void
    {
        $f = $this->tenant();
        $seg = $this->segment($f['store']);
        $target = $this->customerIn($f['store']);

        foreach ([$this->customerIn($f['store']), $this->driverIn($f['store'])] as $principal) {
            $add = $this->bearer($principal)->postJson('api/admin/customer-segments/' . $seg->id . '/members', ['customer_id' => $target->id]);
            $add->assertStatus(200);
            $this->assertSame(0, $add->json('status'));
            $this->assertSame(CustomerSegmentTierApiController::REFUSED_NOT_AUTHORISED, $add->json('message'));
        }

        $this->assertSame(0, CustomerSegmentMember::where('segment_id', $seg->id)->count());
    }

    /**
     * @return array{action: string, middleware: array<int, string>}
     */
    private function routeFor(string $method, string $uri): array
    {
        foreach (Route::getRoutes() as $route) {
            if ($route->uri() === $uri && in_array($method, $route->methods(), true)) {
                return ['action' => $route->getActionName(), 'middleware' => $route->gatherMiddleware()];
            }
        }

        $this->fail("no {$method} route is declared on {$uri}");
    }

    private function path(int $segmentId, string $query = ''): string
    {
        return 'api/admin/customer-segments/' . $segmentId . '/tier' . $query;
    }

    /**
     * @return array{merchant: User, store: Store}
     */
    private function tenant(bool $permitted = true): array
    {
        /* A DECOY TENANT EXISTS IN EVERY CASE, and it burns store id 1. With one store on the
           platform a handler that lost its predicate entirely would still answer correctly, which is
           how a tenancy test passes for the wrong reason; and `getCurrentStore()` answers the literal
           1 for an operator who has chosen nothing, so a store under test that IS store 1 would
           collapse two distinct numbers. */
        $decoy = $this->makeMerchant();
        $this->makeStore($decoy);

        [$merchant, $store] = $this->makeTenant();

        if ($permitted) {
            $this->grantPermission(User::find($merchant->id), CustomerSegmentTierApiController::PERMISSION);
        }

        Cache::forget('admin_details');

        return ['merchant' => User::find($merchant->id), 'store' => $store];
    }

    /** A STAFF member of the tenant: `creatorId()` resolves to their employer, so limb 2 is skipped. */
    private function staffOf(User $owner, Store $store, bool $permitted): User
    {
        $staff = $this->makeStaff($owner, ['current_store' => $store->id]);

        if ($permitted) {
            $this->grantPermission(User::find($staff->id), CustomerSegmentTierApiController::PERMISSION);
        }

        Cache::forget('admin_details');

        return User::find($staff->id);
    }

    private function segment(Store $store, array $overrides = []): CustomerSegment
    {
        $segment = new CustomerSegment();
        $segment->name = $overrides['name'] ?? ('Whales ' . $this->uniqueFixtureRef());
        $segment->kind = $overrides['kind'] ?? CustomerSegment::KIND_STATIC;
        $segment->definition = $overrides['definition'] ?? null;
        $segment->tier_published = $overrides['tier_published'] ?? false;
        $segment->tier_public_name = $overrides['tier_public_name'] ?? null;
        $segment->tier_benefit = $overrides['tier_benefit'] ?? null;
        $segment->tier_rank = $overrides['tier_rank'] ?? 0;
        $segment->store_id = $store->id;
        $segment->created_by = (int) $store->created_by;
        $segment->save();

        return $segment;
    }

    private function customerIn(Store $store): \App\Models\Customer
    {
        return \App\Models\Customer::forceCreate([
            'first_name' => 'Tier',
            'last_name' => 'Probe',
            'email' => 'tierprobe' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'store_id' => $store->id,
        ]);
    }

    private function driverIn(Store $store): DeliveryBoy
    {
        return DeliveryBoy::forceCreate([
            'name' => 'Driver ' . $this->uniqueFixtureRef(),
            'email' => 'tierdriver' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'contact' => '0100000000',
            'created_by' => $store->created_by,
            'store_id' => $store->id,
        ]);
    }

    private function member(CustomerSegment $segment, \App\Models\Customer $customer): void
    {
        $row = new CustomerSegmentMember();
        $row->segment_id = $segment->id;
        $row->store_id = (int) $segment->store_id;
        $row->customer_id = (int) $customer->id;
        $row->added_by = 1;
        $row->save();
    }

    private function bearer(object $owner)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $owner->createToken('auth_token')->plainTextToken
        );
    }

    // ───────────────────────────────────────────────────────────── THE ROUTE, BEFORE ANYTHING ELSE

    /**
     * THE PREMISE: every other case here drives a URL, so a route that moved would make them all
     * measure a 404 or a different handler.
     *
     * KEYED ON `getActionName()` AND NOT ON A LINE, because a later declaration for the same
     * method+URI REPLACES the earlier one and silently drops its middleware — so the thing worth
     * asserting is which action answers, and with what.
     */
    public function test_the_route_is_declared_once_inside_the_admin_group_with_the_family_middleware(): void
    {
        $seen = [];

        foreach (Route::getRoutes() as $route) {
            if ($route->uri() !== 'api/admin/customer-segments/{id}/tier') {
                continue;
            }

            foreach ($route->methods() as $method) {
                if ($method === 'HEAD') {
                    continue;
                }

                $seen[$method] = [
                    'action' => $route->getActionName(),
                    'middleware' => $route->gatherMiddleware(),
                ];
            }
        }

        /*
         * THIS READ `['GET']` UNTIL THE WRITE DOOR WAS BUILT, and the change is deliberate rather than
         * a relaxation. The URI now answers a GET (`show`) and a POST (`update`); asserting the SET
         * exactly still fails on a third method, on a missing one, and on a duplicate declaration
         * replacing either action -- which is everything the single-GET form caught, plus the write.
         */
        $this->assertSame(['GET', 'POST'], array_keys($seen), 'the tier door is not exactly a GET and a POST');

        $this->assertSame(
            CustomerSegmentTierApiController::class . '@show',
            $seen['GET']['action']
        );

        $this->assertSame(
            CustomerSegmentTierApiController::class . '@update',
            $seen['POST']['action']
        );

        foreach (['GET', 'POST'] as $method) {
            foreach (['custom.auth', 'AdminApiLog'] as $expected) {
                $this->assertContains(
                    $expected,
                    $seen[$method]['middleware'],
                    "the tier door's {$method} lost the middleware pair every sibling in this group carries"
                );
            }
        }
    }

    // ──────────────────────────────────────────────────────────────────── THE DATA IT IS ASKED FOR

    public function test_the_owning_merchant_is_served_the_tier_the_web_screen_shows(): void
    {
        $f = $this->tenant();
        $segment = $this->segment($f['store'], [
            'name' => 'Whales',
            'tier_published' => true,
            'tier_public_name' => 'Gold members',
            'tier_benefit' => 'Free delivery on every order.',
            'tier_rank' => 30,
        ]);
        $this->member($segment, $this->customerIn($f['store']));

        $response = $this->bearer($f['merchant'])->getJson($this->path((int) $segment->id));

        $response->assertStatus(200);
        $this->assertSame(1, $response->json('status'));

        $payload = $response->json('data');

        $this->assertSame((int) $f['store']->id, $payload['store_id']);
        $this->assertSame((int) $segment->id, $payload['segment']['id']);
        $this->assertSame('Whales', $payload['segment']['name']);
        $this->assertSame(CustomerSegment::KIND_STATIC, $payload['segment']['kind']);
        $this->assertFalse($payload['segment']['is_dynamic']);
        $this->assertSame(1, $payload['segment']['customers_count']);

        $this->assertTrue($payload['tier']['published']);
        $this->assertSame('Gold members', $payload['tier']['public_name']);
        $this->assertSame('Free delivery on every order.', $payload['tier']['benefit']);
        $this->assertSame(30, $payload['tier']['rank']);
        $this->assertTrue($payload['tier']['shown_to_shoppers']);
    }

    /**
     * A SEGMENT WITH NO TIER STILL CARRIES THE KEYS, with falsey values rather than no keys at all.
     *
     * The admin app reads keys through helpers that do not throw on a missing one, so an absent key
     * is indistinguishable from "not published" on the client — and a screen that cannot tell those
     * apart cannot report the one thing a merchant came to it for.
     */
    public function test_a_segment_with_no_tier_carries_every_key_with_a_falsey_value(): void
    {
        $f = $this->tenant();
        $segment = $this->segment($f['store']);

        $payload = $this->bearer($f['merchant'])
            ->getJson($this->path((int) $segment->id))
            ->json('data');

        $this->assertSame(
            ['published', 'public_name', 'benefit', 'rank', 'shown_to_shoppers'],
            array_keys($payload['tier'])
        );
        $this->assertFalse($payload['tier']['published']);
        $this->assertNull($payload['tier']['public_name']);
        $this->assertNull($payload['tier']['benefit']);
        $this->assertSame(0, $payload['tier']['rank']);
        $this->assertFalse($payload['tier']['shown_to_shoppers']);
        $this->assertSame(0, $payload['segment']['customers_count']);
    }

    /**
     * **THE CASE THIS ENDPOINT EXISTS FOR.** A row can be `published` with a BLANK public name —
     * the create form made that reachable before `updateTier()` existed — and `ProgrammeTier` treats
     * it as unpublished, because falling back to the merchant's internal name is the one thing it
     * may not do. So `published` and `shown_to_shoppers` DISAGREE here, and an app given `published`
     * alone would tell a merchant a label is live on their storefront when no shopper can see it.
     *
     * Driven in both directions in one case, so neither half can be satisfied by the other.
     */
    public function test_published_and_shown_to_shoppers_disagree_when_the_public_name_is_blank(): void
    {
        $f = $this->tenant();

        $blank = $this->segment($f['store'], [
            'tier_published' => true,
            'tier_public_name' => '',
            'tier_rank' => 5,
        ]);
        $named = $this->segment($f['store'], [
            'tier_published' => true,
            'tier_public_name' => 'Silver members',
            'tier_rank' => 5,
        ]);

        $blankPayload = $this->bearer($f['merchant'])
            ->getJson($this->path((int) $blank->id))
            ->json('data.tier');

        $this->assertTrue($blankPayload['published'], 'the stored column is what it is');
        $this->assertFalse(
            $blankPayload['shown_to_shoppers'],
            'a published tier with no shopper-facing name was reported as live on the storefront'
        );

        /* THE OTHER DIRECTION, so the assertion above cannot be satisfied by a handler that answers
           false for everything. */
        $this->assertTrue(
            $this->bearer(User::find($f['merchant']->id))
                ->getJson($this->path((int) $named->id))
                ->json('data.tier.shown_to_shoppers')
        );
    }

    /** A DYNAMIC segment answers through the same door, and its count is its rule evaluated now. */
    public function test_a_dynamic_segment_is_served_and_says_so(): void
    {
        $f = $this->tenant();
        $segment = $this->segment($f['store'], [
            'kind' => CustomerSegment::KIND_DYNAMIC,
            'definition' => '{"min_orders":1}',
            'tier_published' => true,
            'tier_public_name' => 'Regulars',
        ]);

        $payload = $this->bearer($f['merchant'])
            ->getJson($this->path((int) $segment->id))
            ->json('data');

        $this->assertSame(CustomerSegment::KIND_DYNAMIC, $payload['segment']['kind']);
        $this->assertTrue($payload['segment']['is_dynamic']);
        $this->assertIsInt($payload['segment']['customers_count']);
    }

    // ───────────────────────────────────────────────────── AUTHORIZATION, EACH KEYED ON ITS REASON

    public function test_a_merchant_without_the_permission_is_refused_by_reason(): void
    {
        $f = $this->tenant(permitted: true);
        $segment = $this->segment($f['store'], ['tier_published' => true, 'tier_public_name' => 'Gold']);

        /* THE TENANT OWNER IS ADMITTED BY LIMB 2 WHATEVER THEIR ROLE, which is the web handler's
           own rule — so the principal who can be refused on the permission is STAFF. */
        $staff = $this->staffOf($f['merchant'], $f['store'], permitted: false);

        $response = $this->bearer($staff)->getJson($this->path((int) $segment->id));

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame(
            CustomerSegmentTierApiController::REFUSED_NOT_AUTHORISED,
            $response->json('message')
        );
        $this->assertSame([], $response->json('data'));
    }

    public function test_a_permitted_staff_member_reads_their_employers_segment(): void
    {
        $f = $this->tenant(permitted: false);
        $segment = $this->segment($f['store'], [
            'tier_published' => true,
            'tier_public_name' => 'Gold members',
        ]);

        $staff = $this->staffOf($f['merchant'], $f['store'], permitted: true);

        $payload = $this->bearer($staff)->getJson($this->path((int) $segment->id))->json('data');

        $this->assertSame((int) $segment->id, $payload['segment']['id']);
        $this->assertTrue($payload['tier']['shown_to_shoppers']);
    }

    /**
     * THE TENANT OWNER IS ADMITTED WITHOUT THE PERMISSION — limb 2, verbatim from the web handler,
     * so a merchant created before the name existed is not locked out of their own customers.
     */
    public function test_the_tenant_owner_is_admitted_without_the_permission(): void
    {
        $f = $this->tenant(permitted: false);
        $segment = $this->segment($f['store'], ['tier_public_name' => 'Gold', 'tier_published' => true]);

        $payload = $this->bearer($f['merchant'])->getJson($this->path((int) $segment->id))->json('data');

        $this->assertSame((int) $segment->id, $payload['segment']['id']);
    }

    /**
     * THE PLATFORM OPERATOR READS A STORE THEY NAME, AND `isAbleTo()` IS NOT WHAT LETS THEM IN.
     *
     * There is no super-admin bypass on this platform: `isAbleTo()` alone REFUSES the operator, so a
     * gate that asked it first and stopped would lock them out of their own platform. Neither
     * operator below holds a role at all.
     *
     * **THE SPELLING IS LOAD-BEARING, AND THE OBVIOUS FIXTURE PROVES NOTHING — MEASURED.** A first
     * draft used `type => 'super admin'` only, and a mutation that DELETED the operator limb
     * outright left this case GREEN: `User::creatorId()` is
     * `$this->type == 'admin' || $this->type == 'super admin'`, so for the canonical spelling it
     * answers the user's OWN id and limb 2 — the tenant-owner limb — admits the operator all by
     * itself. What the canonical spelling tests is therefore limb 2, not limb 1.
     *
     * `'Super Admin'` is the principal only limb 1 admits, and it is a REAL one rather than a
     * contrivance: `users.type` is a varchar under `utf8mb4_unicode_ci`, which folds case, so
     * `User::where('type', 'super admin')` RETURNS that row — the operator to every SQL query —
     * while `creatorId()`'s PHP `==` against the literal does not match and drops them to
     * `created_by`. `UserPolicy::isOperator()` normalises, which is the whole reason it exists.
     * Both spellings are driven, so neither limb can be deleted silently.
     */
    public function test_the_platform_operator_reads_a_store_they_name(): void
    {
        $f = $this->tenant(permitted: false);
        $segment = $this->segment($f['store'], [
            'tier_published' => true,
            'tier_public_name' => 'Gold members',
        ]);

        foreach (['Super Admin', 'super admin'] as $spelling) {
            $operator = $this->makeMerchant(['type' => $spelling]);
            $fresh = User::find($operator->id);

            /* THE PREMISE OF THE FIRST SPELLING, asserted rather than assumed: it IS the operator to
               `isOperator()` and it is NOT its own tenant root, so limb 2 cannot admit it. */
            $this->assertTrue(\App\Policies\UserPolicy::isOperator($fresh), $spelling);

            if ($spelling === 'Super Admin') {
                $this->assertNotSame(
                    (int) $fresh->id,
                    (int) $fresh->creatorId(),
                    'this spelling is its own tenant root, so limb 2 would admit it and limb 1 '
                    . 'would again be untested'
                );
            }

            $payload = $this->bearer($fresh)
                ->getJson($this->path((int) $segment->id, '?store_id=' . $f['store']->id))
                ->json('data');

            $this->assertSame((int) $f['store']->id, $payload['store_id'], $spelling);
            $this->assertSame('Gold members', $payload['tier']['public_name'], $spelling);
        }
    }

    /**
     * AND AN OPERATOR WHO NAMES NO STORE IS REFUSED RATHER THAN SERVED STORE 1.
     *
     * `getCurrentStore()` answers a literal `1` for a `super admin` who has chosen nothing, and store
     * 1 is a real merchant's store — so a silent default here would be a door into one tenant's
     * segments rather than a convenience. The decoy tenant in `tenant()` owns store 1.
     */
    public function test_an_operator_who_names_no_store_is_refused_rather_than_served_store_one(): void
    {
        $f = $this->tenant();
        $segment = $this->segment($f['store'], ['tier_published' => true, 'tier_public_name' => 'Gold']);

        $operator = $this->makeMerchant(['type' => 'super admin', 'current_store' => 1]);

        $response = $this->bearer(User::find($operator->id))->getJson($this->path((int) $segment->id));

        $this->assertSame(0, $response->json('status'));
        $this->assertSame(
            CustomerSegmentTierApiController::REFUSED_NO_STORE,
            $response->json('message')
        );
        $this->assertSame([], $response->json('data'));
    }

    /**
     * ANOTHER STORE'S SEGMENT IS "NOT FOUND", AND THE SENTENCE IS A DIFFERENT ONE FROM THE GATE'S.
     *
     * `customer_segments` is in no `scoped_models` list, so `CustomerSegment::forStore()` is the
     * whole of the isolation. The refusal is keyed on the message because a `status: 0` from the
     * gate and a `status: 0` from a foreign id are the same envelope and opposite facts.
     */
    public function test_another_tenants_segment_is_not_found_rather_than_served(): void
    {
        $f = $this->tenant();

        [$other, $otherStore] = $this->makeTenant();
        $foreign = $this->segment($otherStore, [
            'name' => 'Their whales',
            'tier_published' => true,
            'tier_public_name' => 'Their gold',
            'tier_benefit' => 'Their benefit sentence.',
        ]);

        $response = $this->bearer($f['merchant'])->getJson($this->path((int) $foreign->id));

        $this->assertSame(0, $response->json('status'));
        $this->assertSame(
            CustomerSegmentTierApiController::REFUSED_NOT_FOUND,
            $response->json('message')
        );
        $this->assertSame([], $response->json('data'));

        /* AND NOTHING OF THEIRS LEAKED THROUGH THE ENVELOPE. Read raw, because `CustomerSegment` is
           outside `scoped_models` AND outside the `Cachable` set, so an Eloquent read here would
           answer against whichever tenant happens to be resolved rather than against the table. */
        $body = $response->getContent();
        $this->assertStringNotContainsString('Their gold', $body);
        $this->assertStringNotContainsString('Their whales', $body);
        $this->assertStringNotContainsString('Their benefit sentence.', $body);

        $this->assertSame(
            (int) $otherStore->id,
            (int) DB::table('customer_segments')->where('id', $foreign->id)->value('store_id')
        );
    }

    /** A `store_id` NAMING ANOTHER TENANT'S STORE RESOLVES NOTHING — it can only select among their own. */
    public function test_a_store_id_naming_another_tenant_resolves_nothing(): void
    {
        $f = $this->tenant();

        [$other, $otherStore] = $this->makeTenant();
        $foreign = $this->segment($otherStore, ['tier_published' => true, 'tier_public_name' => 'Their gold']);

        $response = $this->bearer($f['merchant'])
            ->getJson($this->path((int) $foreign->id, '?store_id=' . $otherStore->id));

        $this->assertSame(0, $response->json('status'));
        $this->assertSame(
            CustomerSegmentTierApiController::REFUSED_NO_STORE,
            $response->json('message'),
            'a foreign store_id resolved a store instead of nothing'
        );
    }

    // ───────────────────────────────────────── THE TOKEN KINDS `custom.auth` ADMITS BUT DOES NOT GATE

    public function test_a_customer_token_passes_custom_auth_and_is_still_refused(): void
    {
        $f = $this->tenant();
        $segment = $this->segment($f['store'], ['tier_published' => true, 'tier_public_name' => 'Gold']);
        $customer = $this->customerIn($f['store']);

        $response = $this->bearer($customer)
            ->getJson($this->path((int) $segment->id, '?store_id=' . $f['store']->id));

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame(
            CustomerSegmentTierApiController::REFUSED_NOT_AUTHORISED,
            $response->json('message')
        );
        $this->assertSame([], $response->json('data'));
    }

    /**
     * AND A DRIVER'S. `custom.auth` logs a `DeliveryBoy` token into the `deliveryboy` guard, so
     * `auth('web')` is null and a handler that fell back to request input would serve them.
     */
    public function test_a_driver_token_passes_custom_auth_and_is_still_refused(): void
    {
        $f = $this->tenant();
        $segment = $this->segment($f['store'], ['tier_published' => true, 'tier_public_name' => 'Gold']);
        $driver = $this->driverIn($f['store']);

        $response = $this->bearer($driver)
            ->getJson($this->path((int) $segment->id, '?store_id=' . $f['store']->id));

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame([], $response->json('data'), 'a driver token read a store\'s published tier');
    }

    // ───────────────────────────────── THE HANDLER DRIVEN DIRECTLY, PAST THE MIDDLEWARE'S OWN 401

    /**
     * THE PRINCIPAL TEST IS THE HANDLER'S OWN, AND AN HTTP CASE CANNOT SEE IT.
     *
     * `custom.auth` answers 401 for a missing token before `show()` runs, so every HTTP case above
     * reaches the handler with SOMEBODY logged in. This one calls the handler with nobody logged
     * into `web` at all — exactly the reachability a middleware-shadowed gate hides.
     */
    public function test_the_handler_itself_refuses_a_caller_with_no_web_principal(): void
    {
        $f = $this->tenant();
        $segment = $this->segment($f['store'], ['tier_published' => true, 'tier_public_name' => 'Gold']);

        $this->assertNull(auth('web')->user(), 'the premise: nobody is signed in');

        $response = (new CustomerSegmentTierApiController())
            ->show(Request::create('/', 'GET'), (int) $segment->id);

        $this->assertSame(200, $response->getStatusCode());
        $body = $response->getData(true);
        $this->assertSame(0, $body['status']);
        $this->assertSame(
            CustomerSegmentTierApiController::REFUSED_NOT_AUTHORISED,
            $body['message']
        );
    }

    /**
     * A `Customer` TYPED `super admin` IS STILL NOT A `User`, DRIVEN AT THE HANDLER IN BOTH GUARDS.
     *
     * This is `GAP-307`'s shape: `PlanController::planDisable` admitted a `Customer` typed
     * `super admin` behind a gate whose HTTP tests were green, because the middleware answered before
     * the handler ever ran.
     *
     * **THE SECOND HALF IS THE ONE THAT PINS `instanceof`, AND THE FIRST ALONE DOES NOT — MEASURED.**
     * A mutation replacing `! $principal instanceof User` with `$principal === null` left the
     * customers-guard case GREEN, because a `Customer` resolved into the `customers` guard leaves
     * `auth('web')->user()` null and a null test catches it. So that case proves the handler reads
     * the `web` guard; it proves nothing about the TYPE.
     *
     * `Customer` extends `Illuminate\Foundation\Auth\User`, so it IS `Authenticatable` and can be put
     * into the `web` guard — and `UserPolicy::isOperator()` reads `->type` off ANY object, so a
     * `Customer` row typed `super admin` sitting in that guard would be admitted as the platform
     * operator by everything except the `instanceof`. That is the exposure, and the second half
     * drives it.
     */
    public function test_a_customer_typed_super_admin_is_refused_at_the_handler(): void
    {
        $f = $this->tenant();
        $segment = $this->segment($f['store'], ['tier_published' => true, 'tier_public_name' => 'Gold']);

        $customer = $this->customerIn($f['store']);
        DB::table('customers')->where('id', $customer->id)->update(['type' => 'super admin']);
        $impostor = \App\Models\Customer::withoutGlobalScopes()->find($customer->id);

        /* THE PREMISE: everything except the type test would admit this row as the operator. */
        $this->assertTrue(\App\Policies\UserPolicy::isOperator($impostor));

        // (a) IN THE `customers` GUARD, which is where `custom.auth` really puts a shopper's token.
        auth('customers')->setUser($impostor);

        $body = (new CustomerSegmentTierApiController())
            ->show(Request::create('/', 'GET', ['store_id' => $f['store']->id]), (int) $segment->id)
            ->getData(true);

        $this->assertSame(0, $body['status']);
        $this->assertSame(CustomerSegmentTierApiController::REFUSED_NOT_AUTHORISED, $body['message']);

        // (b) IN THE `web` GUARD ITSELF. Only `instanceof User` refuses this one.
        auth('web')->setUser($impostor);
        $this->assertNotNull(auth('web')->user(), 'the premise: a non-User is in the web guard');

        $body = (new CustomerSegmentTierApiController())
            ->show(Request::create('/', 'GET', ['store_id' => $f['store']->id]), (int) $segment->id)
            ->getData(true);

        $this->assertSame(0, $body['status'], 'a Customer in the web guard was served');
        $this->assertSame(CustomerSegmentTierApiController::REFUSED_NOT_AUTHORISED, $body['message']);
    }

    // ──────────────────────────────────────────────────────────────────────── THE 401 AND THE WRITE

    /**
     * THE ONLY 401 ON THIS PATH IS `custom.auth`'s, FOR A MISSING TOKEN, AND NO HANDLER PATH CAN
     * PRODUCE ONE. The shipped app force-clears its session on any 401, so a refusal that answered
     * 401 would log a merchant out of the whole app because a driver's token touched this endpoint.
     */
    public function test_the_handler_never_answers_401(): void
    {
        $f = $this->tenant();
        $segment = $this->segment($f['store']);

        $this->getJson($this->path((int) $segment->id))->assertStatus(401);

        $this->assertStringNotContainsString('401', $this->sourceWithoutComments(self::CONTROLLER));
        $this->assertStringNotContainsString('401', $this->sourceWithoutComments(self::RESOLVER));
    }

    /** READING THE DOOR WRITES NOTHING. Read back raw, for the reason the class docblock gives. */
    public function test_reading_the_door_writes_nothing(): void
    {
        $f = $this->tenant();
        $segment = $this->segment($f['store'], [
            'tier_published' => true,
            'tier_public_name' => 'Gold members',
            'tier_benefit' => 'Free delivery.',
            'tier_rank' => 7,
        ]);

        $before = (array) DB::table('customer_segments')->where('id', $segment->id)->first();
        $members = DB::table('customer_segment_members')->count();

        $this->bearer($f['merchant'])->getJson($this->path((int) $segment->id))->assertStatus(200);

        $this->assertEquals(
            $before,
            (array) DB::table('customer_segments')->where('id', $segment->id)->first()
        );
        $this->assertSame($members, DB::table('customer_segment_members')->count());
    }

    /**
     * HOSTILE PARAMETER SHAPES NEVER CRASH AND NEVER REACH ANOTHER TENANT.
     *
     * `?store_id[]=1` makes `query()` an ARRAY, and `(string)` on an array is a TypeError — an HTTP
     * 500 where an answer belongs. **AND THE OBVIOUS ASSERTION HERE IS THE WRONG ONE, which is why
     * this docblock says so:** the first draft of this case asserted that every malformed shape is
     * REFUSED, and it went red against correct behaviour. An unparseable `store_id` is treated as
     * *"nothing was sent"*, so the resolver falls through to the principal's own
     * `users.current_store` and serves THEIR OWN store — which is right, and is the same answer the
     * merchant gets with no parameter at all.
     *
     * So the property is the one that matters: whatever is sent, the store answered for is the
     * principal's own and never the id in the parameter. Each shape below carries a FOREIGN store's
     * id, so a resolver that coerced it would be caught rather than merely not crashing.
     */
    public function test_hostile_parameter_shapes_never_crash_and_never_reach_another_tenant(): void
    {
        $f = $this->tenant();
        $segment = $this->segment($f['store']);

        [$other, $otherStore] = $this->makeTenant();
        $foreign = (int) $otherStore->id;

        $shapes = [
            '?store_id[]=' . $foreign,
            '?store_id=' . $foreign . 'abc',
            '?store_id=-' . $foreign,
            '?store_id=0',
            '?store_id=' . $foreign . '.0',
        ];

        foreach ($shapes as $query) {
            $response = $this->bearer(User::find($f['merchant']->id))
                ->getJson($this->path((int) $segment->id, $query));

            $response->assertStatus(200, $query . ' crashed rather than answering');

            $this->assertNotSame(
                $foreign,
                $response->json('data.store_id'),
                $query . ' resolved another tenant\'s store'
            );

            /* EITHER a refusal, OR the principal's OWN store. Both are correct; a third answer is
               not, and this is what makes the case fail on a resolver that coerced the value. */
            if ($response->json('status') === 1) {
                $this->assertSame(
                    (int) $f['store']->id,
                    $response->json('data.store_id'),
                    $query . ' resolved a store that is not the principal\'s own'
                );
            }
        }

        /* AND A WELL-FORMED FOREIGN ID IS REFUSED OUTRIGHT, so the loop above cannot pass merely
           because every shape fell through to limb 2. */
        $this->assertSame(
            0,
            $this->bearer(User::find($f['merchant']->id))
                ->getJson($this->path((int) $segment->id, '?store_id=' . $foreign))
                ->json('status')
        );

        /* A NON-NUMERIC ID. Driven at the handler, because the route's `{id}` would still reach it. */
        auth('web')->setUser(User::find($f['merchant']->id));

        $body = (new CustomerSegmentTierApiController())
            ->show(Request::create('/', 'GET'), 'not-an-id')
            ->getData(true);

        $this->assertSame(0, $body['status']);
        $this->assertSame(
            CustomerSegmentTierApiController::REFUSED_NOT_FOUND,
            $body['message']
        );
    }

    /**
     * THE HANDLER DOES NOT RE-SPELL THE DISCLOSURE RULE: it asks `ProgrammeTier`.
     *
     * A third copy of *"published AND the public name is not blank"* is how a phone comes to say
     * "live" about a tier no shopper can see — and the two existing copies (the query and the Blade)
     * already have to agree. Asserted over source because a runtime test passes while the copies
     * happen to agree, which is the whole hazard.
     */
    public function test_the_handler_asks_programme_tier_rather_than_re_spelling_the_rule(): void
    {
        $source = $this->sourceWithoutComments(self::CONTROLLER);

        $this->assertStringContainsString('ProgrammeTier::publishedFor(', $source);
        $this->assertStringNotContainsString('tier_published\', true', $source);
        $this->assertStringNotContainsString('whereNotNull', $source);
    }

    // ═══════════════════════════════════════════════════════ THE LIST DOOR THE TIER DOOR NEEDS
    //
    // `GET api/admin/customer-segments`. It exists because `show()` above answers for ONE segment
    // and NOTHING IN THE SHIPPED CLIENT CARRIES A SEGMENT ID -- measured before it was written: the
    // string `segment` occurs in three files of the app's `lib/` and in none of them as an
    // identifier. A tier endpoint with no list is a screen a merchant cannot reach.
    //
    // THE GATE, THE STORE RESOLVER AND THE THREE REFUSAL SENTENCES ARE THE SAME OBJECT'S, which is
    // the reason both live in one controller -- so these cases drive the LIST'S OWN behaviour (what
    // it selects, what it computes per row, what it refuses to enumerate) and do not re-prove the
    // gate. The shared limbs are driven once each below all the same, because a mutation that drops
    // a limb from `index()` alone would otherwise survive every case in this file.

    /**
     * THE PREMISE, for the same reason the tier route has one: every case below drives a URL.
     *
     * AND IT ASSERTS THE TWO ROUTES ARE DISTINCT. `customer-segments` is one segment deep and
     * `customer-segments/{id}/tier` is three, so neither can shadow the other -- but a later
     * declaration of the SAME method+URI replaces the earlier one and silently drops its middleware,
     * which is what makes `getActionName()` the thing worth asserting rather than a count.
     */
    public function test_the_list_route_is_declared_once_inside_the_admin_group_with_the_family_middleware(): void
    {
        $seen = [];

        foreach (Route::getRoutes() as $route) {
            if ($route->uri() !== 'api/admin/customer-segments') {
                continue;
            }

            foreach ($route->methods() as $method) {
                if ($method === 'HEAD') {
                    continue;
                }

                $seen[$method] = [
                    'action' => $route->getActionName(),
                    'middleware' => $route->gatherMiddleware(),
                ];
            }
        }

        /*
         * THIS READ `['GET']` UNTIL `MKT-004`'s CREATE DOOR WAS BUILT, and the change is deliberate
         * rather than a relaxation -- the same shape the tier route's own test took when its write
         * arrived. The URI now answers a GET (`index`) and a POST (`store`, the upsert); asserting the
         * SET exactly still fails on a third method, a missing one, or a duplicate declaration
         * replacing either action. The DELETE lives on `customer-segments/{id}`, a different URI, and
         * is asserted by {@see self::test_the_write_routes_are_declared_once_with_the_family_middleware()}.
         */
        $this->assertSame(['GET', 'POST'], array_keys($seen), 'the segment list URI is not exactly a GET and a POST');

        $this->assertSame(
            CustomerSegmentTierApiController::class . '@index',
            $seen['GET']['action']
        );

        $this->assertSame(
            CustomerSegmentTierApiController::class . '@store',
            $seen['POST']['action']
        );

        foreach (['GET', 'POST'] as $method) {
            foreach (['custom.auth', 'AdminApiLog'] as $expected) {
                $this->assertContains(
                    $expected,
                    $seen[$method]['middleware'],
                    "the segment list door's {$method} lost the middleware pair every sibling in this group carries"
                );
            }
        }
    }

    /**
     * THE OWNING MERCHANT IS SERVED THEIR OWN SEGMENTS, WITH THE TIER SUMMARY ON EACH ROW.
     *
     * AND THE FOREIGN ROW IS THE POINT. `customer_segments` is in no `scoped_models` list, so
     * `forStore()` is the whole of the isolation and a list handler that lost it would enumerate
     * every tenant's segment names -- which is worse than the detail door losing it, because an
     * attacker there has to guess an id and here they are handed the set.
     */
    public function test_the_list_is_this_stores_segments_and_carries_each_tier_summary(): void
    {
        $f = $this->tenant();

        $published = $this->segment($f['store'], [
            'name' => 'Whales',
            'tier_published' => true,
            'tier_public_name' => 'Gold members',
            'tier_benefit' => 'Free delivery on every order.',
            'tier_rank' => 30,
        ]);

        $unpublished = $this->segment($f['store'], ['name' => 'Aardvarks']);

        [$other, $otherStore] = $this->makeTenant();
        $foreign = $this->segment($otherStore, ['name' => 'Their whales']);

        $payload = $this->bearer($f['merchant'])
            ->getJson('api/admin/customer-segments')
            ->json('data');

        $this->assertSame((int) $f['store']->id, $payload['store_id']);

        $ids = array_map(static fn (array $row): int => $row['id'], $payload['segments']);

        $this->assertContains((int) $published->id, $ids);
        $this->assertContains((int) $unpublished->id, $ids);
        $this->assertNotContains(
            (int) $foreign->id,
            $ids,
            'the list enumerated another tenant\'s segments'
        );

        $names = array_map(static fn (array $row): string => $row['name'], $payload['segments']);
        $this->assertNotContains('Their whales', $names);

        /* ORDERED BY NAME, which is the web screen's own ordering -- so the two surfaces list one
           store's segments in one order rather than nearly. */
        $this->assertSame(['Aardvarks', 'Whales'], $names);

        $row = null;

        foreach ($payload['segments'] as $candidate) {
            if ((int) $candidate['id'] === (int) $published->id) {
                $row = $candidate;
            }
        }

        $this->assertNotNull($row);
        $this->assertSame('Whales', $row['name']);
        $this->assertSame(CustomerSegment::KIND_STATIC, $row['kind']);
        $this->assertFalse($row['is_dynamic']);
        $this->assertFalse($row['rule_missing']);
        $this->assertSame(0, $row['customers_count']);
        $this->assertTrue($row['tier']['published']);
        $this->assertSame('Gold members', $row['tier']['public_name']);
        $this->assertSame(30, $row['tier']['rank']);
        $this->assertTrue($row['tier']['shown_to_shoppers']);

        /* THE BENEFIT PARAGRAPH IS NOT IN THE LIST, BY DECISION. It belongs on the detail screen;
           sending it per row would make the list payload the largest thing the app downloads for the
           smallest thing it shows. Asserted so the decision cannot be reversed silently. */
        $this->assertArrayNotHasKey('benefit', $row['tier']);
    }

    /**
     * `shown_to_shoppers` AND `published` DISAGREE ON THE LIST TOO, AND THAT IS THE WHOLE REASON THE
     * LIST CARRIES BOTH.
     *
     * A row can be `tier_published` with a BLANK public name -- the create form made that reachable
     * before `updateTier()` existed -- and `ProgrammeTier` treats it as unpublished, because falling
     * back to the internal segment name on a shopper surface is the one thing the owner's disclosure
     * ruling forbids. A list that showed `published` alone would badge such a row "live" and a
     * merchant would believe a label is on their storefront that no shopper can see.
     */
    public function test_a_published_row_with_a_blank_public_name_is_not_shown_to_shoppers(): void
    {
        $f = $this->tenant();

        $blank = $this->segment($f['store'], [
            'name' => 'Blank tier',
            'tier_published' => true,
            'tier_public_name' => '',
        ]);

        $payload = $this->bearer($f['merchant'])
            ->getJson('api/admin/customer-segments')
            ->json('data');

        $row = null;

        foreach ($payload['segments'] as $candidate) {
            if ((int) $candidate['id'] === (int) $blank->id) {
                $row = $candidate;
            }
        }

        $this->assertNotNull($row);
        $this->assertTrue($row['tier']['published'], 'the stored column really is true');
        $this->assertFalse(
            $row['tier']['shown_to_shoppers'],
            'a published row with no shopper-facing name is not a tier, and the list must not badge '
            . 'it as live'
        );
    }

    /**
     * A DYNAMIC SEGMENT WHOSE STORED RULE NO LONGER PARSES SAYS SO, RATHER THAN READING AS "0".
     *
     * `SegmentDefinition` DROPS a rule it does not recognise, because the row outlives the code. So
     * an empty definition on a dynamic segment means either "never configured" or "configured with
     * something this version dropped" -- and in both cases the membership count is honestly zero,
     * which a client cannot tell apart from a segment that simply matches nobody today. The web
     * screen prints the distinction; `rule_missing` is how the app can.
     */
    public function test_a_dynamic_segment_with_no_parsable_rule_is_flagged_rather_than_counted_as_empty(): void
    {
        $f = $this->tenant();

        $stale = $this->segment($f['store'], [
            'name' => 'Stale rule',
            'kind' => CustomerSegment::KIND_DYNAMIC,
            'definition' => json_encode(['a_rule_this_version_does_not_know' => 3]),
        ]);

        $payload = $this->bearer($f['merchant'])
            ->getJson('api/admin/customer-segments')
            ->json('data');

        $row = null;

        foreach ($payload['segments'] as $candidate) {
            if ((int) $candidate['id'] === (int) $stale->id) {
                $row = $candidate;
            }
        }

        $this->assertNotNull($row);
        $this->assertTrue($row['is_dynamic']);
        $this->assertTrue(
            $row['rule_missing'],
            'a dynamic segment with nothing left in its definition reads as "no rule", not as '
            . '"0 customers"'
        );
        $this->assertSame(0, $row['customers_count']);
    }

    /**
     * THE COUNT IS COMPUTED, and a static segment's members are really counted.
     *
     * The web's own docblock records why it is not stored: a dynamic segment's membership IS its
     * rule evaluated now, and a cached `member_count` column would be the thing that drifts.
     */
    public function test_the_member_count_on_a_list_row_is_the_real_one(): void
    {
        $f = $this->tenant();

        $segment = $this->segment($f['store'], ['name' => 'Counted']);
        $this->member($segment, $this->customerIn($f['store']));
        $this->member($segment, $this->customerIn($f['store']));

        $payload = $this->bearer($f['merchant'])
            ->getJson('api/admin/customer-segments')
            ->json('data');

        $row = null;

        foreach ($payload['segments'] as $candidate) {
            if ((int) $candidate['id'] === (int) $segment->id) {
                $row = $candidate;
            }
        }

        $this->assertNotNull($row);
        $this->assertSame(2, $row['customers_count']);
    }

    /**
     * THE PAGINATION KEYS ARE `Api\DashboardController::CustomerList()`'s, KEY FOR KEY.
     *
     * A third pagination spelling inside one API is a client branch nobody asked for, and the app
     * already reads this one (`API.pageUrl`, `customer_repository.dart`). The page SIZE is the web
     * screen's 25, which the web chose because the per-row count subquery is uncached.
     */
    public function test_the_pagination_block_is_the_shape_this_api_already_publishes(): void
    {
        $f = $this->tenant();
        $this->segment($f['store'], ['name' => 'Only one']);

        $payload = $this->bearer($f['merchant'])
            ->getJson('api/admin/customer-segments')
            ->json('data');

        $this->assertSame(
            ['total', 'per_page', 'current_page', 'last_page', 'has_more'],
            array_keys($payload['pagination'])
        );

        $this->assertSame(1, $payload['pagination']['total']);
        $this->assertSame(CustomerSegmentTierApiController::PER_PAGE, $payload['pagination']['per_page']);
        $this->assertSame(1, $payload['pagination']['current_page']);
        $this->assertSame(1, $payload['pagination']['last_page']);
        $this->assertFalse($payload['pagination']['has_more']);
    }

    /**
     * A PAGE PAST THE END IS AN EMPTY LIST, NOT A FAULT, AND A HOSTILE PAGE SHAPE IS NEITHER A CRASH
     * NOR ANOTHER TENANT'S DATA.
     *
     * `?page[]=1` makes `query('page')` an ARRAY and `(int)` on an array is a TypeError -- an HTTP
     * 500 on a merchant's list screen. The shared coercion answers null for every shape that is not
     * a positive integer, and the handler then reads page 1.
     */
    public function test_hostile_and_out_of_range_page_values_never_crash_the_list(): void
    {
        $f = $this->tenant();
        $this->segment($f['store'], ['name' => 'Only one']);

        [$other, $otherStore] = $this->makeTenant();
        $this->segment($otherStore, ['name' => 'Their only one']);

        $shapes = [
            '?page[]=1' => 'an array',
            '?page=0' => 'zero',
            '?page=-3' => 'negative',
            '?page=abc' => 'not a number',
            '?page=9.9' => 'a decimal',
            '?page=99999' => 'past the end',
            '?page=' => 'empty',
        ];

        foreach ($shapes as $query => $what) {
            $response = $this->bearer($f['merchant'])->getJson('api/admin/customer-segments' . $query);

            $this->assertSame(200, $response->getStatusCode(), $what . ' crashed the list');

            $payload = $response->json('data');

            $this->assertSame(
                (int) $f['store']->id,
                $payload['store_id'],
                $what . ' moved the list off the principal\'s own store'
            );

            $names = array_map(static fn (array $row): string => $row['name'], $payload['segments']);

            $this->assertNotContains(
                'Their only one',
                $names,
                $what . ' reached another tenant\'s segments'
            );
        }
    }

    /**
     * THE THREE SHARED LIMBS, DRIVEN AGAINST `index()` ITSELF.
     *
     * WITHOUT THIS CASE A MUTATION THAT DELETES A LIMB FROM `index()` ALONE SURVIVES EVERY OTHER TEST
     * IN THIS FILE, because every other case drives `show()`. The limbs are identical by design and
     * the test has to say so by exercising both methods, not by reading that they look alike.
     */
    public function test_the_list_refuses_the_same_three_principals_as_the_detail_door(): void
    {
        // (a) A MERCHANT WITHOUT THE PERMISSION. The tenant OWNER is admitted by limb 2, so the
        //     principal here has to be staff: `creatorId()` resolves to their employer.
        $f = $this->tenant();
        $this->segment($f['store'], ['name' => 'Hidden']);

        $staff = $this->staffOf($f['merchant'], $f['store'], permitted: false);

        $response = $this->bearer($staff)->getJson('api/admin/customer-segments');

        $this->assertSame(0, $response->json('status'));
        $this->assertSame(
            CustomerSegmentTierApiController::REFUSED_NOT_AUTHORISED,
            $response->json('message')
        );

        // (b) AN OPERATOR WHO NAMES NO STORE. `getCurrentStore()` answers the literal 1 for such a
        //     principal and store 1 is the decoy tenant's, so a silent default would be a door.
        $operator = $this->makeMerchant(['type' => 'super admin', 'current_store' => 1]);

        $response = $this->bearer(User::find($operator->id))->getJson('api/admin/customer-segments');

        $this->assertSame(0, $response->json('status'));
        $this->assertSame(
            CustomerSegmentTierApiController::REFUSED_NO_STORE,
            $response->json('message')
        );

        // (c) A `store_id` NAMING ANOTHER TENANT RESOLVES NOTHING -- it can only SELECT among the
        //     principal's own stores, never widen the set.
        [$them, $theirStore] = $this->makeTenant();
        $this->segment($theirStore, ['name' => 'Theirs']);

        $response = $this->bearer($f['merchant'])
            ->getJson('api/admin/customer-segments?store_id=' . $theirStore->id);

        $payload = $response->json('data');

        if ((int) $response->json('status') === 1) {
            $this->assertSame(
                (int) $f['store']->id,
                $payload['store_id'],
                'a foreign store_id selected a store the principal does not own'
            );
        }

        $names = $payload === [] || ! isset($payload['segments'])
            ? []
            : array_map(static fn (array $row): string => $row['name'], $payload['segments']);

        $this->assertNotContains('Theirs', $names);
    }

    /**
     * AND IT ADMITS THE SAME TWO PRINCIPALS — A SEPARATE CASE, BECAUSE TWO LIMBS MASK EACH OTHER.
     *
     * **MEASURED, NOT ASSUMED.** The refusal case above drives the list's gate in one direction
     * only, and that is not enough: two mutants that narrowed `index()`'s gate ALONE — leaving
     * `show()`'s untouched — both SURVIVED every one of the 31 cases in this file.
     *
     *   - Dropping **limb 1** (operator) left it green, because the only operator the refusal case
     *     drives is spelled `super admin`, and `User::creatorId()` answers that row's OWN id for
     *     that spelling, so **limb 2 admits the operator instead** and the reason-keyed
     *     `REFUSED_NO_STORE` assertion reads identically either way.
     *   - Dropping **limb 2** (tenant owner) left it green, because every merchant the list cases
     *     admit happens to hold `Manage Customer`, so **limb 3 admits them instead**.
     *
     * So each limb is pinned here by the principal that ONLY that limb admits: a `'Super Admin'`-
     * spelled operator, whose `creatorId()` is NOT its own id (`creatorId()` compares `type` with a
     * case-SENSITIVE `==` while `isOperator()` folds case — the split the detail door's docblock
     * sets out), and a tenant owner holding no permission at all. Both premises are asserted rather
     * than assumed, because a fixture that quietly satisfies a second limb is exactly what let those
     * two mutants live.
     */
    public function test_the_list_admits_each_principal_by_the_limb_that_alone_admits_them(): void
    {
        // LIMB 2 ALONE — the tenant owner, holding no permission.
        $f = $this->tenant(permitted: false);
        $this->segment($f['store'], ['name' => 'Owner can see this']);

        $this->assertFalse(
            (bool) $f['merchant']->isAbleTo(CustomerSegmentTierApiController::PERMISSION),
            'the owner fixture holds the permission, so limb 3 would admit it and limb 2 would '
            . 'again be untested'
        );

        $payload = $this->bearer($f['merchant'])->getJson('api/admin/customer-segments')->json('data');

        $this->assertSame((int) $f['store']->id, $payload['store_id']);
        $this->assertSame(
            ['Owner can see this'],
            array_map(static fn (array $row): string => $row['name'], $payload['segments'])
        );

        // LIMB 1 ALONE — the `'Super Admin'` spelling: the operator to `isOperator()`, not its own
        // tenant root, and holding no role at all, so neither limb 2 nor limb 3 can admit it.
        $operator = $this->makeMerchant(['type' => 'Super Admin']);
        $fresh = User::find($operator->id);
        Cache::forget('admin_details');

        $this->assertTrue(\App\Policies\UserPolicy::isOperator($fresh));
        $this->assertNotSame(
            (int) $fresh->id,
            (int) $fresh->creatorId(),
            'this spelling is its own tenant root, so limb 2 would admit it and limb 1 would again '
            . 'be untested'
        );
        $this->assertFalse((bool) $fresh->isAbleTo(CustomerSegmentTierApiController::PERMISSION));

        $payload = $this->bearer($fresh)
            ->getJson('api/admin/customer-segments?store_id=' . $f['store']->id)
            ->json('data');

        $this->assertSame((int) $f['store']->id, $payload['store_id']);
        $this->assertSame(
            ['Owner can see this'],
            array_map(static fn (array $row): string => $row['name'], $payload['segments'])
        );
    }

    /**
     * A SHOPPER'S AND A DRIVER'S TOKEN BOTH PASS `custom.auth` ON THIS ROUTE AND ARE STILL REFUSED.
     *
     * `custom.auth` logs a token's owner into the guard matching the TOKENABLE CLASS, so neither
     * leaves `auth('web')` holding anything -- and a handler shaped around "if nobody is signed in,
     * read an id from the request" is reachable by exactly these two principals. This is the
     * single most productive defect pattern in this codebase; a customer-token probe ALONE cannot
     * test it, so both are driven.
     */
    public function test_a_customer_and_a_driver_token_are_refused_by_the_list(): void
    {
        $f = $this->tenant();
        $this->segment($f['store'], ['name' => 'Not for them']);

        foreach ([
            'customer' => $this->customerIn($f['store']),
            'driver' => $this->driverIn($f['store']),
        ] as $what => $principal) {
            $response = $this->bearer($principal)
                ->getJson('api/admin/customer-segments?store_id=' . $f['store']->id);

            $this->assertNotSame(401, $response->getStatusCode(), $what . ' was answered a 401');

            $this->assertSame(0, $response->json('status'), $what . ' was served the list');
            $this->assertSame(
                CustomerSegmentTierApiController::REFUSED_NOT_AUTHORISED,
                $response->json('message'),
                $what
            );

            $this->assertStringNotContainsString(
                'Not for them',
                (string) $response->getContent(),
                $what . ' was handed a segment name'
            );
        }
    }

    /**
     * AND THE TYPE TEST, DRIVEN AT `index()` IN BOTH GUARDS -- `GAP-307`'s shape again.
     *
     * The `customers`-guard half proves the handler reads the `web` guard and NOTHING about the
     * type; only the `web`-guard half pins `instanceof User`, because `UserPolicy::isOperator()`
     * reads `->type` off any object and a `Customer` row typed `super admin` would otherwise be
     * admitted as the platform operator.
     */
    public function test_a_customer_typed_super_admin_is_refused_by_the_list_handler(): void
    {
        $f = $this->tenant();
        $this->segment($f['store'], ['name' => 'Not for them']);

        $customer = $this->customerIn($f['store']);
        DB::table('customers')->where('id', $customer->id)->update(['type' => 'super admin']);
        $impostor = \App\Models\Customer::withoutGlobalScopes()->find($customer->id);

        $this->assertTrue(\App\Policies\UserPolicy::isOperator($impostor), 'the premise');

        foreach (['customers', 'web'] as $guard) {
            auth($guard)->setUser($impostor);

            $body = (new CustomerSegmentTierApiController())
                ->index(Request::create('/', 'GET', ['store_id' => $f['store']->id]))
                ->getData(true);

            $this->assertSame(0, $body['status'], 'a Customer in the ' . $guard . ' guard was served');
            $this->assertSame(
                CustomerSegmentTierApiController::REFUSED_NOT_AUTHORISED,
                $body['message'],
                $guard
            );
        }
    }

    /** READING THE LIST WRITES NOTHING -- not a row, not a timestamp. */
    public function test_reading_the_list_writes_nothing(): void
    {
        $f = $this->tenant();
        $segment = $this->segment($f['store'], ['name' => 'Untouched']);

        $before = (array) DB::table('customer_segments')->where('id', $segment->id)->first();

        $this->bearer($f['merchant'])->getJson('api/admin/customer-segments')->json('data');

        $after = (array) DB::table('customer_segments')->where('id', $segment->id)->first();

        $this->assertSame($before, $after);
    }
}
