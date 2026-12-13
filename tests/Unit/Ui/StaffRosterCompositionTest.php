<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `P2.5-F-02` — THE STAFF ROSTER'S COMPOSITION, AND THE AUTHORISATION IT MUST NOT MOVE.
 * =================================================================================================
 *
 * `/users` is the screen a merchant manages colleagues from, and it was the twin of `/deliveryboy`
 * before that roster was redesigned: the same host `card > card-inner > card-header` shell, the same
 * type-badge-where-the-name-belongs inversion, the same gated tile inside an ungated grid column.
 * The owner's bar is explicit that *"when a layout is weak, redesign its composition instead of
 * applying another minor patch"*, so this screen is now composed the way its sibling is.
 *
 * EACH ASSERTION BELOW IS A STRUCTURAL CLAIM, NOT A MATTER OF TASTE, and two of them are repairs of
 * measured contrast failures rather than preferences:
 *
 *   - the staff member's name was painted in `text-primary`, i.e. the merchant's own
 *     `--theme-color`, so the legibility of the word a merchant scans for depended on a colour they
 *     chose — about 2:1 on a white card for several shipped swatches;
 *   - the role badge was `bg-primary` with the host's default white ink, the pair measured at
 *     2.19:1 / 2.59:1 (the DEFAULT preset) / 3.66:1 / 2.49:1 on four of the ten presets;
 *   - `.text-success` on the sign-in menu item resolves to the host theme's
 *     `--bs-success-rgb: 111, 217, 67` over the dropdown's `--bs-dropdown-bg: #ffffff`, which is
 *     **1.80:1** in the light scheme (7.48:1 in dark). The mirror of the P2.5-WAVE-33 `.text-danger`
 *     finding one item above it, missed because the light scheme is the one nobody re-measured.
 *
 * WHY A SOURCE CENSUS AND A RENDER TEST BOTH EXIST. This file reads the template;
 * `Tests\Feature\Merchant\StaffRosterRendersTest` drives the real route in four combinations. A
 * screen whose only coverage is a source census can render BLANK at HTTP 200 — two Breeze views in
 * this repository did exactly that, with perfect chrome and an empty content area — and a render
 * test alone cannot see a permission gate that is present but never exercised by the fixture.
 *
 * THE GATE SET IS PINNED BECAUSE THIS IS A DESIGN CHANGE. A composition redesign must not be able
 * to move an authorisation quietly: `test_the_authorisation_this_screen_carries_is_unchanged`
 * asserts the exact multiset of `@permission`/`@can` directives the file had before the redesign,
 * so adding a control outside a gate, or widening one, fails here rather than in review.
 */
final class StaffRosterCompositionTest extends TestCase
{
    private const VIEW = 'resources/views/users/index.blade.php';

    private const CONTROLLER = 'app/Http/Controllers/UserController.php';

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * Blade comments stripped. This file's own docblock and the view's quote `bg-primary`,
     * `text-success` and `text-primary` while explaining why each had to go, and a census that
     * reads prose as markup is the trap this project has now hit eight times.
     */
    private function source(string $relative = self::VIEW): string
    {
        $path = $this->root() . '/' . $relative;
        $this->assertFileExists($path);

        return (string) preg_replace('/\{\{--.*?--\}\}/s', '', (string) file_get_contents($path));
    }

    /** The `@foreach ($users as $user)` body, and nothing outside it. */
    private function card(): string
    {
        $this->assertSame(1, preg_match(
            '/@foreach\s*\(\s*\$users\s+as\s+\$user\s*\)(.*?)@endforeach/s',
            $this->source(),
            $m
        ), 'premise: the staff-card loop is gone from ' . self::VIEW . ', so every rule below is '
            . 'vacuous — the view was restructured and this file needs re-measuring');

        return $m[1];
    }

    #[Test]
    public function test_premise_the_screen_is_still_the_one_this_file_describes(): void
    {
        $source = $this->source();

        $this->assertStringContainsString("@section('content')", $source,
            'premise: the view has no content section');
        $this->assertStringContainsString('$users->links(', $source,
            'premise: the roster no longer paginates, so it is not the screen this file measured');
        $this->assertNotSame('', trim($this->card()),
            'premise: the staff-card loop body is empty');
    }

    // ---------------------------------------------------------------------------------------
    // THE COMPOSITION
    // ---------------------------------------------------------------------------------------

    #[Test]
    public function test_the_card_is_a_design_system_card_and_not_the_host_shell(): void
    {
        $card = $this->card();

        $this->assertSame(1, preg_match('/<article class="ss-card[^"]*">/', $card),
            'the staff card is not an `article.ss-card`. The host `card > card-inner > card-header` '
            . 'shell is what the P2.5-F-02 redesign replaced, and a card that is back in it is back '
            . 'to painting its own chrome from the theme rather than from the design system.');

        foreach (['card-inner', 'card-header-right'] as $hostClass) {
            $this->assertSame(0, preg_match('/class="[^"]*\b' . preg_quote($hostClass, '/') . '\b/', $card),
                'the staff card carries the host shell class `' . $hostClass . '` again');
        }

        foreach (['ss-card__header', 'ss-card__body', 'ss-card__footer'] as $part) {
            $this->assertStringContainsString($part, $card,
                'the staff card has no ' . $part . ', so it is not composed as a card: the header '
                . 'carries who, the body carries the facts and the footer carries the actions');
        }
    }

    #[Test]
    public function test_the_name_is_the_card_title_and_is_not_painted_in_the_merchants_colour(): void
    {
        $card = $this->card();

        $this->assertSame(1, preg_match(
            '/<h2 class="ss-card__title[^"]*">\s*<bdi>\{\{ \$user->name \}\}<\/bdi>\s*<\/h2>/',
            $card
        ), 'the staff member\'s name is not the card\'s title element. It is the card\'s subject: '
            . 'the type badge led the card before the redesign, and `type` is `staff` for every '
            . 'colleague a merchant invites.');

        $this->assertSame(0, preg_match('/<h[1-6][^>]*class="[^"]*\btext-primary\b/', $card),
            'a heading on the staff card is painted in `text-primary`, i.e. the merchant\'s own '
            . '--theme-color. The name\'s legibility then depends on a colour chosen in Settings — '
            . 'about 2:1 on a white card for several of the shipped swatches.');

        $this->assertSame(0, preg_match('/class="[^"]*\bbg-primary\b/', $card),
            'the staff card fills an element from the merchant\'s brand colour again. The role '
            . 'badge was `bg-primary` with the host\'s default white ink: 2.19:1, 2.59:1 (the '
            . 'default preset), 3.66:1 and 2.49:1 on four of the ten presets.');
    }

    #[Test]
    public function test_the_sign_in_state_is_a_status_badge_rather_than_an_inference_from_a_verb(): void
    {
        $card = $this->card();

        $this->assertSame(1, preg_match('/<x-ss\.status-badge\s/', $card),
            'the staff card renders no status badge. Whether a colleague can sign in was knowable '
            . 'only by opening the kebab and reading which verb it offered — the state inferred '
            . 'from the action that changes it.');

        foreach (['Sign-in enabled', 'Sign-in disabled'] as $wording) {
            $this->assertStringContainsString($wording, $card,
                'the staff card does not word the "' . $wording . '" state, so one of the two '
                . 'sign-in states renders as nothing');
        }

        $this->assertSame(1, preg_match('/\$ssLoginOn\s*=\s*\(int\) data_get\(\$user, \'is_enable_login\'\) === 1;/', $card),
            'the sign-in state is no longer read from `is_enable_login` through data_get(). It is '
            . 'already on the row and already loaded, so reading it costs no query; reading it '
            . 'defensively keeps the roster rendering on a record whose column is absent.');
    }

    #[Test]
    public function test_the_card_answers_what_a_staff_roster_is_for(): void
    {
        $card = $this->card();

        foreach (['Email', 'Role', 'Account type'] as $factKey) {
            $this->assertSame(1, preg_match(
                '/<dt class="ss-deflist__key">\{\{ __\(\'' . preg_quote($factKey, '/') . '\'\) \}\}<\/dt>/',
                $card
            ), 'the staff card does not label a "' . $factKey . '" fact. The roster showed avatar, '
                . 'name, e-mail and `type`, and `type` is the same word on every card — the ROLE is '
                . 'what decides what a colleague may do and the screen never showed it.');
        }

        $this->assertSame(1, preg_match('/\$ssRoleNames\s*=\s*collect\(data_get\(\$user, \'roles\', \[\]\)\)/', $card),
            'the role names are no longer read from the eager-loaded relation through data_get()');

        $this->assertStringContainsString("__('No role assigned')", $card,
            'a staff member with no role renders a blank value, so a merchant cannot tell "no role" '
            . 'from "the screen failed to load one" — the worded absent case the sibling roster '
            . 'established');
    }

    #[Test]
    public function test_edit_is_a_visible_control_and_the_rest_stay_behind_the_menu(): void
    {
        $card = $this->card();

        $this->assertSame(1, preg_match('/<div class="ss-card__footer[^"]*">\s*@permission\(\'Edit User\'\)/', $card),
            'Edit is not a visible control in the card footer. It is the action a merchant takes '
            . 'most on this screen and it was three interactions away: open the kebab, find the '
            . 'item, click it.');

        $this->assertSame(1, preg_match('/<div class="dropdown-menu dropdown-menu-end">(.*?)<\/div>/s', $card, $menu),
            'premise: the actions menu is gone from the staff card');

        foreach (['Reset Password', 'Delete'] as $kept) {
            $this->assertStringContainsString("__('" . $kept . "')", $menu[1],
                '`' . $kept . '` is no longer in the actions menu. The credential reset and the '
                . 'deletion belong behind a menu, not beside Edit.');
        }

        $this->assertSame(0, preg_match('/class="[^"]*\btext-success\b/', $card),
            'the sign-in menu item is painted with the host\'s `.text-success`, which resolves to '
            . '`--bs-success-rgb: 111, 217, 67` over the dropdown\'s white `--bs-dropdown-bg`: '
            . '1.80:1 in the light scheme, measured. There is no .ss-text-success to swap in and '
            . 'the item\'s own words say what it does, so the class comes off — which takes the '
            . 'label to the dropdown\'s own ink at 12.93:1.');

        $this->assertStringContainsString('ss-text-danger', $card,
            'the disabling item lost its danger tone. That token reads 9.12:1 / 7.48:1 and the '
            . 'item is the one that takes a colleague\'s access away.');
    }

    #[Test]
    public function test_the_create_tile_cannot_leave_an_empty_grid_cell(): void
    {
        $source = $this->source();

        $this->assertSame(1, preg_match(
            "/@permission\('Create User'\)\s*<div class=\"col-12 col-md-6 col-xl-3\">/",
            $source
        ), 'the create tile\'s grid COLUMN is outside its permission gate again. A merchant holding '
            . '`Manage User` but not `Create User` then receives an empty quarter-width cell at the '
            . 'end of the roster — the residue of the empty-PAGE defect, one level down.');

        $this->assertSame(0, preg_match('/col-xxl-3 col-lg-4|col-lg-3 col-sm-6 col-md-6/', $source),
            'the roster is back to two disagreeing grid vocabularies: the cards were '
            . '`col-xxl-3 col-lg-4 col-sm-6 col-md-4` and the create tile `col-lg-3 col-sm-6 '
            . 'col-md-6`, so the tile was a different width from every card beside it at two '
            . 'breakpoints, and a phone showed two cards at about 160px each.');
    }

    #[Test]
    public function test_the_empty_state_is_outside_every_permission_gate(): void
    {
        $source = $this->source();

        $this->assertSame(1, preg_match('/@if \(\$users->isEmpty\(\)\)(.*?)@endif/s', $source, $m),
            'the roster has no empty state. A store with no staff rendered an empty PAGE: HTTP 200, '
            . 'the right title, the right breadcrumb and nothing between them.');

        $this->assertStringContainsString('<x-ss.empty', $m[1],
            'the empty state is not the design system\'s, so it carries no teaching and no icon');

        /*
         * THE HALF THAT MATTERS. The merchant who most needs the explanation is the one who cannot
         * create a user, because they are the one who cannot make the screen non-empty by acting
         * on it. Putting the state inside `@permission('Create User')` is the mistake that made
         * this class of screen blank in the first place.
         */
        $beforeEmpty = substr($source, 0, (int) strpos($source, '@if ($users->isEmpty())'));

        $this->assertSame(
            substr_count($beforeEmpty, '@permission('),
            substr_count($beforeEmpty, '@endpermission'),
            'the empty state is inside an open `@permission` block, so the merchant who cannot '
            . 'create a user sees a blank screen — exactly the principal it exists for'
        );
    }

    // ---------------------------------------------------------------------------------------
    // THE AUTHORISATION, WHICH A DESIGN CHANGE MUST NOT MOVE
    // ---------------------------------------------------------------------------------------

    #[Test]
    public function test_the_authorisation_this_screen_carries_is_unchanged(): void
    {
        $source = $this->source();

        preg_match_all("/@permission\('([^']+)'\)/", $source, $m);
        $gates = $m[1];
        sort($gates);

        /*
         * THE MULTISET THE FILE CARRIED BEFORE THE REDESIGN, sorted: `Create User` twice (the
         * toolbar control and the create tile), then one each for the three card actions. Sorted
         * rather than in document order, because the redesign deliberately MOVED Edit from the
         * menu to the footer and the claim is about which gates exist, not where they sit.
         */
        $this->assertSame(
            ['Create User', 'Create User', 'Delete User', 'Edit User', 'Reset Password'],
            $gates,
            'the set of @permission gates on the staff roster has changed. This screen is the only '
            . 'route to editing a colleague, resetting their credential, deleting them and '
            . 'switching their sign-in; a composition change must not add, remove or rename a gate. '
            . 'If a control genuinely moved, say so in the commit and update this list in the same '
            . 'change.'
        );

        $this->assertSame(
            substr_count($source, '@permission('),
            substr_count($source, '@endpermission'),
            'a @permission block is unbalanced, so some controls are inside a gate the author did '
            . 'not intend'
        );

        $this->assertSame(1, preg_match('/@can\(\'update\', \$user\)/', $source),
            'the sign-in switch no longer mirrors `UserController::userLoginManage`\'s own check. '
            . 'It gates on `can(\'update\', $user)` — a POLICY, not a permission name — and the '
            . 'control was once gated on `Mange User Login`, a name seeded nowhere, so it was '
            . 'hidden from every principal including the tenant owner.');

        $this->assertSame(0, preg_match("/@can\('[A-Z]/", $source),
            'a `@can(\'Some Permission\')` appeared on this screen. `permissions_as_gates` is '
            . 'false, so that directive is ALWAYS false and the control would be hidden from '
            . 'everyone — use @permission for a permission name and @can only for a policy '
            . 'ability.');
    }

    // ---------------------------------------------------------------------------------------
    // WHAT THE DISPLAY COSTS
    // ---------------------------------------------------------------------------------------

    #[Test]
    public function test_the_role_display_costs_one_query_rather_than_one_per_card(): void
    {
        $controller = $this->source(self::CONTROLLER);

        $this->assertSame(1, preg_match('/User::with\(\'roles\'\)->where\(\'created_by\'/', $controller),
            'UserController::index() no longer eager-loads the roles relation, so `$user->roles` in '
            . 'the view lazy-loads once PER CARD — eleven extra queries on a full page. The role is '
            . 'the fact the redesign added; the `with()` is what keeps it free.');

        $this->assertSame(1, preg_match('/->where\(\'current_store\', getCurrentStore\(\)\)/', $controller),
            'the store predicate is gone from the staff roster query. Adding the eager load must '
            . 'not change which users the screen lists.');

        $this->assertStringContainsString("where('created_by','=',\\Auth::user()->creatorId())", $controller,
            'the tenant predicate is gone from the staff roster query');
    }

    #[Test]
    public function test_the_dead_assignment_is_gone(): void
    {
        $this->assertSame(0, preg_match('/\$logo\s*=/', $this->source()),
            'the dead `$logo = asset(Storage::url(\'uploads/profile/\'))` assignment is back. It '
            . 'was never read — the same dead assignment `support/edit` carried, and the kind of '
            . 'line that makes a reader look for a use that does not exist.');
    }
}
