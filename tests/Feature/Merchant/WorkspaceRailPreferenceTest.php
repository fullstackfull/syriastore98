<?php

namespace Tests\Feature\Merchant;

use App\Services\WorkspacePreferences;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * P02-G5 — THE COLLAPSED RAIL IS THE EMPLOYEE'S CHOICE, NOT THE BROWSER'S.
 * =================================================================================================
 *
 * THE DEFECT, AS THE ROW MEASURED IT. The rail state lived only in `localStorage` under
 * `ss-nav-rail`, which is a browser-GLOBAL slot. Two employees sharing a terminal shared one rail:
 * whoever collapsed it decided for whoever signed in next, and the project's own
 * `TableFilterMemory` docblock had already argued exactly this limitation for a shared terminal.
 *
 * WHAT THIS FILE ASSERTS, AND WHAT IT CANNOT. `localStorage` is a browser fact and no PHP test can
 * see it; what a test CAN see is the half that decides the first paint — the server-rendered
 * bootstrap in `layouts/app.blade.php`, which now reads the employee's own session FIRST and the
 * device only when the employee has expressed nothing. So these cases drive the endpoint and then
 * read the rendered page, which is the whole mechanism for everything except the fallback itself.
 *
 * THE DISCRIMINATING CASE IS THE SECOND EMPLOYEE, and it is the one that fails against the old
 * code: employee A collapses, employee B renders, and B's page must not carry `minimenu`. Under the
 * previous implementation there was nothing server-side to carry at all, so the page never named
 * the class and the case could not be written against the old behaviour — which is why the
 * premise case below asserts that the SERVER is what answers now.
 *
 * `null` IS NOT `'expanded'`. A third state is load-bearing: an employee who has chosen nothing
 * must leave the device's own `localStorage` free to answer, so the bootstrap emits `null` and the
 * script falls through. An employee who deliberately EXPANDS stores `'expanded'`, and the device's
 * older `'collapsed'` is then correctly ignored. Both directions are asserted on the emitted
 * JavaScript, because that is the only place the distinction is observable from PHP.
 */
final class WorkspaceRailPreferenceTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** Named `savePreference`, not `post`: `post()` is the framework's own and must stay public. */
    private function savePreference(array $body)
    {
        return $this->postJson(route('merchant.workspace.preference'), $body);
    }

    /** The one line of the rendered bootstrap that carries the server's answer. */
    private function renderedRail($user): ?string
    {
        $body = (string) $this->actingAs($user)->get(route('dashboard'))->getContent();

        $this->assertStringContainsString('ss-nav-rail', $body,
            'premise: the rendered page no longer contains the rail bootstrap at all, so every '
            . 'assertion about what it decided is vacuous. Did the dashboard stop using '
            . 'layouts/app.blade.php?');

        if (preg_match('/data-ss-rail="([a-z]*)"/', $body, $m) !== 1) {
            $this->fail('`<body>` no longer carries the `data-ss-rail` attribute the inline '
                . 'bootstrap reads, so the server has stopped deciding the first paint. Found no '
                . 'such attribute in the rendered page.');
        }

        /* EMPTY IS NOT 'expanded'. An empty attribute means this employee has expressed no
           preference, which is what lets the device's own localStorage answer instead. */
        return $m[1] === '' ? null : $m[1];
    }

    // =============================================================================================
    //  THE ENDPOINT
    // =============================================================================================

    #[Test]
    public function test_the_employee_can_store_the_rail_state(): void
    {
        [$merchant] = $this->makeTenant();

        $response = $this->actingAs($merchant)->savePreference([
            'name' => WorkspacePreferences::RAIL,
            'value' => 'collapsed',
        ]);

        $response->assertOk();
        $this->assertSame(1, (int) $response->json('status'));
        $this->assertSame('collapsed', app(WorkspacePreferences::class)->get(WorkspacePreferences::RAIL));
    }

    #[Test]
    public function test_a_preference_name_outside_the_vocabulary_is_refused(): void
    {
        [$merchant] = $this->makeTenant();

        $this->actingAs($merchant)->savePreference(['name' => 'theme', 'value' => 'collapsed'])
            ->assertStatus(403);

        $this->assertNull(session()->get('ss.workspace.theme'),
            'a refused name was stored under some key anyway');
    }

    #[Test]
    public function test_a_value_outside_the_vocabulary_is_refused(): void
    {
        [$merchant] = $this->makeTenant();

        foreach (['sideways', '', '1', 'COLLAPSED'] as $value) {
            $this->actingAs($merchant)->savePreference(['name' => WorkspacePreferences::RAIL, 'value' => $value])
                ->assertStatus(403);
        }

        $this->assertNull(app(WorkspacePreferences::class)->get(WorkspacePreferences::RAIL),
            'a value outside the vocabulary was stored. `COLLAPSED` is in this list on purpose: a '
            . 'case-insensitive comparison would store a value the layout never matches, so the '
            . 'preference would silently stop working rather than be refused.');
    }

    /**
     * NO STORE, NO PREFERENCE — and a distinct status, because the merchant can act on this one.
     * `CLAUDE.md`'s note on `getCurrentStore()`: it resolves nothing for a principal whose
     * `current_store` is null, and `PosSaleIdempotencyTest` established that such a principal is
     * real rather than hypothetical.
     */
    #[Test]
    public function test_a_caller_with_no_resolved_store_is_told_so_rather_than_silently_ignored(): void
    {
        [$merchant] = $this->makeTenant();
        $staff = $this->makeStaff($merchant, ['current_store' => null]);

        $this->assertNull(getCurrentStore($staff->id), 'premise: this principal resolves no store.');

        $this->actingAs($staff)->savePreference(['name' => WorkspacePreferences::RAIL, 'value' => 'collapsed'])
            ->assertStatus(409);
    }

    #[Test]
    public function test_a_guest_cannot_store_a_workspace_preference(): void
    {
        $response = $this->savePreference(['name' => WorkspacePreferences::RAIL, 'value' => 'collapsed']);

        $this->assertContains($response->status(), [401, 403, 302],
            'the workspace preference endpoint admitted a guest. It carries no permission check by '
            . 'design, so the `auth` middleware is the whole gate and it has to hold.');
    }

    // =============================================================================================
    //  THE SCOPING — the half the row was actually about
    // =============================================================================================

    #[Test]
    public function test_premise_the_server_is_what_decides_the_first_paint(): void
    {
        [$merchant] = $this->makeTenant();

        $this->assertNull($this->renderedRail($merchant),
            'premise: with nothing stored the server must emit `null`, so the device can answer. '
            . 'If it emits a string here, the two sources are no longer ordered and the fallback '
            . 'is dead.');
    }

    #[Test]
    public function test_the_employees_own_choice_decides_their_next_page(): void
    {
        [$merchant] = $this->makeTenant();

        $this->actingAs($merchant)->savePreference(['name' => WorkspacePreferences::RAIL, 'value' => 'collapsed'])
            ->assertOk();

        $this->assertSame('collapsed', $this->renderedRail($merchant),
            'the stored choice did not reach the rendered page, so the preference is still '
            . 'device-only in practice however it is stored.');
    }

    /**
     * THE CASE THE ROW EXISTS FOR. Employee A collapses the rail; employee B signs in and must get
     * their own answer, not A's.
     */
    #[Test]
    public function test_a_second_employee_does_not_inherit_the_first_employees_rail(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $colleague = $this->makeStaff($merchant, ['current_store' => $store->id]);

        $this->actingAs($merchant)->savePreference(['name' => WorkspacePreferences::RAIL, 'value' => 'collapsed'])
            ->assertOk();

        $this->assertSame('collapsed', $this->renderedRail($merchant),
            'premise: the first employee really did store a collapsed rail.');

        $this->assertNull($this->renderedRail($colleague),
            'A SECOND EMPLOYEE INHERITED THE FIRST ONE\'S RAIL. The preference must be keyed to the '
            . 'principal, not to anything the two of them share. Under the old implementation this '
            . 'was `localStorage`, a browser-global slot, which is the defect P02-G5 recorded for a '
            . 'shared terminal.');
    }

    /**
     * THE PREMISE THE SERVICE'S OWN DOCBLOCK CITES, asserted rather than trusted: this codebase's
     * logout really does clear the session, so a shared terminal is closed by that as well as by
     * the employee id in the key. If `AuthenticatedSessionController::destroy()` ever stops
     * invalidating, the key is what still holds -- and this case is what says the belt went, so
     * nobody removes the braces believing the belt is there.
     */
    #[Test]
    public function test_premise_signing_out_clears_the_stored_preference(): void
    {
        [$merchant] = $this->makeTenant();

        $this->actingAs($merchant)->savePreference([
            'name' => WorkspacePreferences::RAIL,
            'value' => 'collapsed',
        ])->assertOk();

        $this->assertSame('collapsed', app(WorkspacePreferences::class)->get(WorkspacePreferences::RAIL),
            'premise: the choice was stored before the sign-out.');

        $this->post(route('logout'));

        $this->assertNull(session()->get('ss.workspace.' . $merchant->id . '.'
            . $merchant->current_store . '.' . WorkspacePreferences::RAIL),
            'SIGNING OUT NO LONGER CLEARS THE SESSION, so the workspace preference outlives the '
            . 'employee at a shared terminal. `AuthenticatedSessionController::destroy()` calls '
            . '`session()->invalidate()` today; if that changed, the employee id in the session key '
            . 'is now the only thing keeping two employees apart. Do not weaken the key.');
    }

    /**
     * AND IT IS KEYED BY STORE, because the master prompt says "scoped correctly by user and store
     * where appropriate". One session can switch store, and the workspaces are different screens.
     */
    #[Test]
    public function test_the_preference_does_not_follow_the_employee_across_stores(): void
    {
        [$merchant, $storeA] = $this->makeTenant();
        $storeB = $this->makeStore($merchant);

        $this->actingAs($merchant);
        $preferences = app(WorkspacePreferences::class);

        $this->assertSame(WorkspacePreferences::SAVED,
            $preferences->set(WorkspacePreferences::RAIL, 'collapsed'));
        $this->assertSame('collapsed', $preferences->get(WorkspacePreferences::RAIL),
            'premise: the choice was stored for store A.');

        $merchant->current_store = $storeB->id;
        $merchant->save();
        $this->actingAs($merchant->fresh());

        $this->assertNull(app(WorkspacePreferences::class)->get(WorkspacePreferences::RAIL),
            "store A's rail choice followed the merchant into store B. The session key carries the "
            . 'store id for exactly this reason: a flat key would make a store switch inherit the '
            . "previous workspace's layout.");

    }

    /**
     * THE THIRD STATE. An employee who deliberately expands must store `'expanded'` and NOT clear
     * the preference, or the device's older `'collapsed'` would answer and the rail would spring
     * back on the next page.
     */
    #[Test]
    public function test_an_expanded_rail_is_stored_rather_than_treated_as_no_preference(): void
    {
        [$merchant] = $this->makeTenant();

        $this->actingAs($merchant)->savePreference(['name' => WorkspacePreferences::RAIL, 'value' => 'expanded'])
            ->assertOk();

        $this->assertSame('expanded', $this->renderedRail($merchant),
            'an explicit "expanded" was treated as "no preference", so the device\'s older '
            . '"collapsed" would win and the rail would spring back. `null` and `"expanded"` are '
            . 'different answers and the bootstrap depends on the difference.');
    }

    // =============================================================================================
    //  THE CLIENT AND THE LAYOUT, asserted on source because there is no browser here
    // =============================================================================================

    #[Test]
    public function test_the_bootstrap_reads_the_session_before_the_device(): void
    {
        $layout = (string) file_get_contents(base_path('resources/views/layouts/app.blade.php'));

        $server = strpos($layout, "document.body.getAttribute('data-ss-rail')");
        $device = strpos($layout, "localStorage.getItem('ss-nav-rail')");

        $this->assertStringContainsString('WorkspacePreferences::class', $layout,
            'the layout no longer consults the employee\'s session at all.');
        $this->assertNotFalse($server,
            'the inline bootstrap no longer reads `data-ss-rail`, so the attribute the layout '
            . 'renders is decorative and the device is the only source again.');
        $this->assertNotFalse($device,
            'the layout no longer falls back to the device. That fallback is what makes the rail '
            . 'persist for an employee who has not toggled it in this session, so it is not dead '
            . 'code -- see this file\'s class note.');
        $this->assertLessThan($device, $server,
            'the DEVICE is read before the SESSION, so a browser-global value would win over the '
            . "employee's own choice -- which is the defect P02-G5 recorded.");
    }

    #[Test]
    public function test_the_toggle_posts_the_choice_to_the_employees_session(): void
    {
        $script = (string) file_get_contents(base_path('public/js/store-syria-nav.js'));

        $this->assertStringContainsString('data-ss-rail-url', $script,
            'the rail toggle no longer posts the choice anywhere, so it is device-only again.');
        $this->assertStringContainsString('writeRail(state)', $script,
            'the DEVICE copy is no longer written. Both are written together on purpose: the '
            . 'device copy is the only one readable before the request that renders the next page.');

        $sidebar = (string) file_get_contents(base_path('resources/views/partision/sidebar.blade.php'));

        $this->assertStringContainsString("route('merchant.workspace.preference')", $sidebar,
            'the toggle button carries no url, so `persistRail()` returns early and the preference '
            . 'is silently device-only.');
    }
}
