<?php

namespace Tests\Feature\Iam;

use App\Http\Controllers\OperatorAccessController;
use App\Models\User;
use App\Support\Iam\OperatorAreaAccess;
use App\Support\Iam\OperatorAreas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `IAM-001` — THE DOORS, DRIVEN OVER HTTP **AND** BY CALLING THE HANDLER DIRECTLY.
 * =================================================================================================
 *
 * WHY BOTH, AND IT IS NOT BELT AND BRACES FOR ITS OWN SAKE. CLAUDE.md: *"A HANDLER-LEVEL CHECK
 * BEHIND AN `abort()`ING MIDDLEWARE IS INVISIBLE TO AN HTTP TEST. The middleware answers 403 and
 * the handler is never reached, so the route returns 403 whether or not the handler checks
 * anything"* — `PlanController::planDisable` ADMITTED a `Customer` typed `super admin` behind a
 * gate whose HTTP tests were green. Two independent instances in this codebase.
 *
 * So the HTTP cases here prove the route is gated, and the DIRECT cases prove the handler would
 * refuse on its own if a later duplicate declaration dropped the middleware (CLAUDE.md: a later
 * declaration for the same method+URI replaces the earlier one and silently drops it).
 *
 * THE OPERATOR SURFACE IS THE THING BEING SCOPED, SO THE CASES DRIVE A REAL OPERATOR SCREEN. A
 * restricted account is pointed at `platform/analytics` and `platform/verification` and the two
 * answers must differ — that is the whole feature, and a test that only asked the predicate would
 * not prove the middleware consults it.
 */
class OperatorAccessDoorsTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** THE FEATURE OVER HTTP: one area opens, another is refused, for the same account. */
    public function test_a_restricted_operator_opens_its_area_and_is_refused_another(): void
    {
        $actor = $this->makePlatformAdmin();
        $staff = $this->makePlatformAdmin();

        $this->assertNull(OperatorAreaAccess::restrict($actor, $staff, ['verification']));

        $this->actingAs($staff->fresh())->get('/platform/verification')->assertStatus(200);
        $this->actingAs($staff->fresh())->get('/platform/analytics')->assertStatus(403);
    }

    /** THE DEFAULT OVER HTTP: an unrestricted operator still reaches both. */
    public function test_an_unrestricted_operator_still_reaches_both(): void
    {
        $operator = $this->makePlatformAdmin();

        $this->actingAs($operator)->get('/platform/verification')->assertStatus(200);
        $this->actingAs($operator)->get('/platform/analytics')->assertStatus(200);
    }

    /**
     * THE CONSEQUENTIAL ROUTE OUTSIDE `platform/`, WHICH THE CENSUS FOUND.
     *
     * `plan-disable` is the route CLAUDE.md names as the measured operator-gate defect, and it is
     * not under `platform/`, so a vocabulary keyed on that prefix alone would have left it open to
     * every restricted account. A staff member scoped to verification must not withdraw a plan from
     * sale.
     */
    public function test_a_restricted_operator_cannot_reach_the_plan_withdrawal_route(): void
    {
        $actor = $this->makePlatformAdmin();
        $staff = $this->makePlatformAdmin();

        OperatorAreaAccess::restrict($actor, $staff, ['verification']);

        $this->actingAs($staff->fresh())->post('/plan-disable', ['id' => 1])->assertStatus(403);

        /*
         * AND GRANTING THE AREA IS WHAT OPENS IT, so the refusal above is the SCOPE and not the
         * route being broken. What the handler then does with a plan id that has no row is
         * `PlanController`'s business and is not driven here -- only that the gate stopped
         * answering. It is **200**, not a redirect: CLAUDE.md records that this handler answers 200
         * carrying its own business-logic JSON, which is also why its gate was invisible to a
         * status-code assertion for so long. I asserted 302 first and the test said otherwise.
         */
        OperatorAreaAccess::restrict($actor, $staff->fresh(), ['verification', 'plans']);

        $response = $this->actingAs($staff->fresh())->post('/plan-disable', ['id' => 1]);

        $this->assertNotSame(403, $response->getStatusCode(), 'the granted area did not open the route');
        $response->assertStatus(200);
    }

    /** The IAM screen itself: an unrestricted operator reads it. */
    public function test_an_unrestricted_operator_reads_the_screen(): void
    {
        $operator = $this->makePlatformAdmin();
        $staff = $this->makePlatformAdmin(['name' => 'Scoped Staff']);

        $html = $this->actingAs($operator)
            ->get('/platform/operator-access')
            ->assertStatus(200)
            ->getContent();

        $this->assertStringContainsString('Scoped Staff', $html, 'the operator list is empty');
        $this->assertStringContainsString('name="areas[]"', $html, 'the form is absent');
        $this->assertStringContainsString('Full access', $html);
    }

    /**
     * A RESTRICTED OPERATOR CANNOT READ IT, AND THE REASON IS THE UN-GRANTABLE AREA.
     *
     * Driven with the area EXPLICITLY granted in the stored set, so the refusal cannot be "they
     * were not given it" — it is the reservation itself answering.
     */
    public function test_a_restricted_operator_cannot_read_the_screen_even_when_granted_the_area(): void
    {
        $actor = $this->makePlatformAdmin();
        $staff = $this->makePlatformAdmin();

        OperatorAreaAccess::restrict($actor, $staff, OperatorAreas::grantable());

        $this->actingAs($staff->fresh())->get('/platform/operator-access')->assertStatus(403);
    }

    /**
     * THE HANDLER REFUSES ON ITS OWN, WITH NO MIDDLEWARE IN THE WAY.
     *
     * This is the case the HTTP ones above cannot be: it calls `index()` directly, so a route whose
     * middleware was dropped would still refuse.
     */
    public function test_the_handler_itself_refuses_a_restricted_operator(): void
    {
        $actor = $this->makePlatformAdmin();
        $staff = $this->makePlatformAdmin();

        OperatorAreaAccess::restrict($actor, $staff, ['analytics']);

        $this->actingAs($staff->fresh());

        $thrown = null;

        try {
            (new OperatorAccessController())->index(Request::create('/platform/operator-access'));
        } catch (HttpException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'the handler admitted a restricted operator');
        $this->assertSame(403, $thrown->getStatusCode());
    }

    /** And a merchant, called directly, is refused for the same reason rather than by luck. */
    public function test_the_handler_itself_refuses_a_merchant(): void
    {
        $merchant = User::factory()->create(['type' => 'admin', 'created_by' => null]);

        $this->actingAs($merchant);

        $thrown = null;

        try {
            (new OperatorAccessController())->index(Request::create('/platform/operator-access'));
        } catch (HttpException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'the handler admitted a merchant');
        $this->assertSame(403, $thrown->getStatusCode());
    }

    /** The writer over HTTP, and the refusal names its reason rather than a status. */
    public function test_restricting_over_http_stores_the_set_and_the_self_case_names_itself(): void
    {
        $actor = $this->makePlatformAdmin();
        $staff = $this->makePlatformAdmin();

        $this->actingAs($actor)
            ->post('/platform/operator-access/' . $staff->id . '/restrict', ['areas' => ['incidents']])
            ->assertRedirect(route('platform.operator-access.index'))
            ->assertSessionHas('success');

        $this->assertSame(['incidents'], OperatorAreaAccess::restrictionFor($staff->fresh()));

        $response = $this->actingAs($actor)
            ->post('/platform/operator-access/' . $actor->id . '/restrict', ['areas' => ['incidents']]);

        $response->assertRedirect(route('platform.operator-access.index'));

        $this->assertSame(
            __('You cannot limit your own access.'),
            session('error'),
            'the self refusal did not name itself'
        );

        $this->assertNull(OperatorAreaAccess::restrictionFor($actor->fresh()));
    }

    /** Lifting over HTTP restores the default. */
    public function test_lifting_over_http_restores_full_access(): void
    {
        $actor = $this->makePlatformAdmin();
        $staff = $this->makePlatformAdmin();

        OperatorAreaAccess::restrict($actor, $staff, ['incidents']);

        $this->actingAs($actor)
            ->post('/platform/operator-access/' . $staff->id . '/lift')
            ->assertRedirect(route('platform.operator-access.index'))
            ->assertSessionHas('success');

        $this->assertNull(OperatorAreaAccess::restrictionFor($staff->fresh()));
    }

    /** A subject id with no row is 404 and not one of the three flashed refusals. */
    public function test_an_unknown_subject_is_not_found(): void
    {
        $actor = $this->makePlatformAdmin();

        $this->actingAs($actor)
            ->post('/platform/operator-access/99999/restrict', ['areas' => ['incidents']])
            ->assertStatus(404);
    }

    /** A merchant cannot reach any of the three routes. */
    public function test_a_merchant_is_refused_every_route(): void
    {
        $merchant = User::factory()->create(['type' => 'admin', 'created_by' => null]);
        $staff = $this->makePlatformAdmin();

        $this->actingAs($merchant)->get('/platform/operator-access')->assertStatus(403);
        $this->actingAs($merchant)
            ->post('/platform/operator-access/' . $staff->id . '/restrict', ['areas' => ['incidents']])
            ->assertStatus(403);
        $this->actingAs($merchant)
            ->post('/platform/operator-access/' . $staff->id . '/lift')
            ->assertStatus(403);

        $this->assertNull(OperatorAreaAccess::restrictionFor($staff->fresh()));
    }

    /** The Arabic screen renders RTL and states the default in Arabic. */
    public function test_the_screen_renders_in_arabic_and_rtl(): void
    {
        $operator = $this->makePlatformAdmin(['language' => 'ar']);
        $this->makePlatformAdmin(['name' => 'Scoped Staff']);

        $html = $this->actingAs($operator->fresh())
            ->get('/platform/operator-access')
            ->assertStatus(200)
            ->getContent();

        $arabic = json_decode((string) file_get_contents(base_path('resources/lang/ar.json')), true);

        $this->assertMatchesRegularExpression('/<html[^>]*dir="rtl"/', $html, 'Arabic must render RTL');
        $this->assertStringContainsString($arabic['Full access'], $html);
        $this->assertStringContainsString($arabic['Areas this account may open'], $html);
        $this->assertStringNotContainsString('Full access', $html, 'an English label reached the Arabic screen');
    }

    /**
     * THE CHECKBOX GROUP IS A NAMED FIELDSET WITH AN INSTRUCTION, AND ITS NAME IS PER OPERATOR.
     *
     * WHY THIS VIEW IS NOT IN `ChoiceGuidanceCoverageTest::GROUPED`, stated rather than skipped:
     * that ratchet's locator looks for a LITERAL `name="<group>"` in the Blade source, and this
     * screen's group name must be dynamic — there is one form per operator account on the page, so
     * a literal name would emit the same `data-ss-choicegroup` and the same
     * `<name>-group-help` id for every account, which is a duplicate-`id` accessibility defect and
     * a hint that describes the wrong fieldset. So the group's own guarantees are asserted HERE, on
     * the rendered DOM, which is stricter than the source census in the way that matters: the
     * legend and the instruction have to actually reach the page, and two listed operators have to
     * get two different group names.
     */
    public function test_each_operators_choice_group_is_named_described_and_unique(): void
    {
        $operator = $this->makePlatformAdmin();
        $first = $this->makePlatformAdmin(['name' => 'First Staff']);
        $second = $this->makePlatformAdmin(['name' => 'Second Staff']);

        $html = $this->actingAs($operator)
            ->get('/platform/operator-access')
            ->assertStatus(200)
            ->getContent();

        foreach ([$first, $second] as $staff) {
            $this->assertStringContainsString(
                'data-ss-choicegroup="areas-' . $staff->id . '"',
                $html,
                'the group for operator ' . $staff->id . ' is not a named fieldset'
            );

            $this->assertStringContainsString(
                'id="areas-' . $staff->id . '-group-help"',
                $html,
                'the group for operator ' . $staff->id . ' has no instruction of its own'
            );

            $this->assertStringContainsString(
                'aria-describedby="areas-' . $staff->id . '-group-help"',
                $html,
                'the fieldset for operator ' . $staff->id . ' does not point at its instruction'
            );
        }

        $this->assertStringContainsString('<legend', $html, 'the group has no legend');

        // The actor's own card offers no form at all, so there is no fourth group to collide.
        $this->assertStringNotContainsString(
            'data-ss-choicegroup="areas-' . $operator->id . '"',
            $html,
            'the screen offered a form to limit the actor themselves'
        );
    }

    /** Every area label on the screen is translated in both files. */
    public function test_every_area_has_a_label_in_both_languages(): void
    {
        $en = json_decode((string) file_get_contents(base_path('resources/lang/en.json')), true);
        $ar = json_decode((string) file_get_contents(base_path('resources/lang/ar.json')), true);

        $blade = (string) file_get_contents(base_path('resources/views/iam/operator-access.blade.php'));

        foreach (OperatorAreas::AREAS as $area) {
            $this->assertMatchesRegularExpression(
                "/'" . preg_quote($area, '/') . "' => __\(|\\\$selfGoverning => __\(/",
                $blade,
                'the area ' . $area . ' has no label on the screen'
            );
        }

        foreach (['Plans and plan coupons', 'Subscription payments and refunds', 'Operator access'] as $label) {
            $this->assertArrayHasKey($label, $en, $label . ' missing from en.json');
            $this->assertArrayHasKey($label, $ar, $label . ' missing from ar.json');
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', (string) $ar[$label], $label . ' is not Arabic');
        }
    }
}
