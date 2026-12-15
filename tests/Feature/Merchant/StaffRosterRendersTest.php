<?php

namespace Tests\Feature\Merchant;

use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P2.5-F-02` — THE REDESIGNED STAFF ROSTER RENDERS, IN ALL FOUR COMBINATIONS.
 * =================================================================================================
 *
 * `StaffRosterCompositionTest` asserts the composition over source. That is necessary and not
 * sufficient, for the reason this project has measured twice: a screen whose only coverage is a
 * source census can render BLANK at HTTP 200 while every assertion passes — two Breeze views did
 * exactly that, with perfect chrome and an empty content area, in all four combinations.
 *
 * So this drives the real route with real staff rows and a real permission, in English LTR and
 * Arabic RTL, light and dark, and looks for the composition in the DOM: the colleague's name inside
 * the card's heading element, the sign-in state as a badge, the three labelled facts, the worded
 * absent case for a colleague with no role, and the visible Edit control. The second case drives
 * the SAME route with the SAME principal and no colleagues, because the empty state is the other
 * half of this screen and it is the half that renders blank when it is put inside a gate.
 *
 * THE ROLE LEG IS WHY THIS FILE IS A FEATURE TEST AND NOT ANOTHER CENSUS. The role name comes from
 * a Laratrust MORPH relation that `UserController::index()` eager-loads; a source census can see
 * the `with('roles')` and the `pluck('name')` and still be wrong about whether a role reaches the
 * page, because the pivot carries a `user_type` that must match. One attached role on one of the
 * two fixtures, and the other deliberately without, is what makes both branches real.
 *
 * THE 200 IS A PREMISE, NOT CEREMONY. `UserController::index()` answers `redirect()->back()` with
 * "Permission denied." when `isAbleTo('Manage User')` is false, and a redirect from a missing
 * permission looks exactly like a redirect from a broken fixture — the failure message says which
 * to read.
 *
 * NOT CLAIMED: nobody has looked at this screen, no pixel was measured, and the Arabic strings the
 * redesign added have not been read by a native speaker. The direction and scheme assertions are
 * about the document, not about its appearance.
 */
final class StaffRosterRendersTest extends SecurityTestCase
{
    use RefreshDatabase;

    /**
     * A MERCHANT WHOSE ID IS 1 LISTS ITSELF, AND THE FIRST DRAFT OF THIS FIXTURE DID EXACTLY THAT.
     *
     * `UserController::index()` selects `created_by = creatorId()`, and `User::creatorId()` returns
     * `$this->id` for a type-`admin` row. `makeMerchant()` writes `created_by = 1` — which is what
     * every merchant really carries (CLAUDE.md: "created_by = 1 is NOT a tenant") — so on a fresh
     * `RefreshDatabase` the merchant is id 1 and `created_by = 1` matches its OWN row. The roster
     * then rendered the merchant's factory name as a third card, the empty-state leg was never
     * empty, and "no role assigned" never rendered because the principal carries the granted role.
     *
     * In production id 1 is the platform operator, so a merchant's own row is never matched by
     * their own `creatorId()`. The decoy below restores that: it takes id 1 so the principal is id
     * 2 and lists only the colleagues the test creates. Diagnosed from a dumped page rather than
     * guessed — the symptom was a name no fixture had written.
     *
     * @return array{0: User, 1: \App\Models\Store}
     */
    private function makeTenantThatIsNotItsOwnCreator(): array
    {
        $this->makeMerchant();

        return $this->makeTenant();
    }

    #[Test]
    public function test_the_roster_renders_its_redesigned_card_in_both_directions_and_schemes(): void
    {
        [$merchant, $store] = $this->makeTenantThatIsNotItsOwnCreator();

        $this->grantPermission($merchant, 'Manage User');
        $this->grantPermission($merchant, 'Edit User');

        $merchant->current_store = $store->id;
        $merchant->save();

        /* A ROLE WITH A NAME A MERCHANT WOULD RECOGNISE. `RoleController::store()` writes only
           `name` — the label the merchant types — so `name` is what the card must show. */
        $role = $this->makeRole($merchant, $store, 'Warehouse manager');

        /* A colleague WITH a role, so the role row on the card is real rather than templated. */
        $withRole = $this->makeStaff($merchant, [
            'name' => 'Rami Haddad',
            'email' => 'staff' . $this->uniqueFixtureRef() . '@example.test',
            'is_enable_login' => 1,
        ]);
        $withRole->roles()->attach($role->id, ['user_type' => User::class]);

        /* And one WITHOUT, so the worded absent case is on the page rather than in the template. */
        $this->makeStaff($merchant, [
            'name' => 'Lina Nasser',
            'email' => 'staff2' . $this->uniqueFixtureRef() . '@example.test',
            'is_enable_login' => 0,
        ]);

        foreach ([['en', false], ['en', true], ['ar', false], ['ar', true]] as [$language, $dark]) {
            $leg = $language . '/' . ($dark ? 'dark' : 'light');

            /* Both the column and the session: `SetLocate::handle()` reads the session only inside
               the install-marker branch, so the column is what actually switches the locale here. */
            $merchant->language = $language;
            $merchant->save();

            $this->setDarkLayout($merchant, $dark);

            $response = $this->actingAs($merchant->fresh(), 'web')
                ->withSession(['LANGUAGE' => $language])
                ->get('/users');

            $this->assertSame(200, $response->getStatusCode(), sprintf(
                'premise: /users answered %d on the %s leg. A 302 with "Permission denied." is the '
                . '`Manage User` gate; any other 302 is the fixture.',
                $response->getStatusCode(), $leg));

            $html = (string) preg_replace('~<script\b[^>]*>.*?</script>~is', '',
                (string) $response->getContent());

            $this->assertStringContainsString($language === 'ar' ? 'dir="rtl"' : 'dir="ltr"', $html,
                "premise: the {$leg} leg did not render in that direction");

            /* MEASURED, NOT ASSUMED: the layout prints `data-ss-theme="dark"` only in dark; the
               light scheme is the ABSENCE of the attribute, not `="light"`. */
            if ($dark) {
                $this->assertStringContainsString('data-ss-theme="dark"', $html,
                    "premise: the {$leg} leg did not render in the dark scheme");
            } else {
                $this->assertStringNotContainsString('data-ss-theme="dark"', $html,
                    "premise: the {$leg} leg rendered the dark scheme");
            }

            /* 1 — THE NAME IS THE CARD'S HEADING, asserted on the rendered element: the heading
                   could be present in the template with the loop rendering nothing. */
            $this->assertMatchesRegularExpression(
                '~<h2[^>]*class="ss-card__title[^"]*"[^>]*>\s*<bdi>\s*Rami Haddad\s*</bdi>~',
                $html,
                "the {$leg} leg did not render the colleague's name as the card heading"
            );

            /* 2 — THE SIGN-IN STATE IS A BADGE, with the dot the component insists on, and BOTH
                   states are on the page because the two fixtures differ. */
            $enabled = $language === 'ar' ? 'الدخول مُفعَّل' : 'Sign-in enabled';
            $disabled = $language === 'ar' ? 'الدخول معطَّل' : 'Sign-in disabled';

            foreach ([$enabled, $disabled] as $state) {
                $this->assertMatchesRegularExpression(
                    '~<span class="ss-badge[^"]*">\s*<span class="ss-badge__dot" aria-hidden="true"></span>'
                        . preg_quote($state, '~') . '~u',
                    $html,
                    "the {$leg} leg did not render \"{$state}\" as a status badge. Whether a "
                    . 'colleague can sign in was knowable only from which verb the kebab offered.'
                );
            }

            /* 3 — THE ROLE REACHES THE PAGE, and the colleague without one gets a worded value. */
            $this->assertStringContainsString('Warehouse manager', $html, sprintf(
                'the %s leg rendered no role name. The role comes from a Laratrust morph relation '
                . 'whose pivot carries a user_type, so "the view plucks name" is not evidence that '
                . 'a role reaches the card.', $leg));

            $noRole = $language === 'ar' ? 'لا دور مُسنَد' : 'No role assigned';

            $this->assertStringContainsString($noRole, $html, sprintf(
                'the %s leg did not word the absent role. A blank value makes a merchant guess '
                . 'whether the colleague has no role or the screen failed to load one.', $leg));

            /* 4 — THE THREE FACTS ARE LABELLED, and the account type survived the badge's removal. */
            $this->assertStringContainsString('ss-deflist__key', $html,
                "the {$leg} leg rendered no labelled values");
            $this->assertStringContainsString($withRole->email, $html,
                "the {$leg} leg rendered no colleague e-mail");
            $this->assertStringContainsString('Staff', $html,
                "the {$leg} leg dropped the account type, which the badge used to carry");

            /* 5 — THE EMPTY STATE IS NOT ON A POPULATED PAGE. */
            $this->assertStringNotContainsString('No team members yet', $html,
                "the {$leg} leg rendered the empty state beside two colleagues");

            /* 6 — THE VISIBLE EDIT CONTROL IS THERE for a merchant who holds the permission. */
            $this->assertStringContainsString('ss-btn ss-btn--secondary ss-btn--sm', $html,
                "the {$leg} leg rendered no visible Edit control for a merchant who holds `Edit "
                . 'User`');

            /* 7 — AND NO NAME IS PAINTED IN THE MERCHANT'S OWN COLOUR. */
            $this->assertDoesNotMatchRegularExpression('~<h2[^>]*text-primary~', $html,
                "the {$leg} leg painted a colleague's name in the merchant's configurable colour");
        }
    }

    #[Test]
    public function test_the_same_route_with_no_colleagues_still_says_something(): void
    {
        [$merchant, $store] = $this->makeTenantThatIsNotItsOwnCreator();

        /* MANAGE ONLY, NO CREATE — the principal the empty state exists for: a merchant who cannot
           make the screen non-empty by acting on it. */
        $this->grantPermission($merchant, 'Manage User');

        $merchant->current_store = $store->id;
        $merchant->save();

        $response = $this->actingAs($merchant->fresh(), 'web')->get('/users');

        $this->assertSame(200, $response->getStatusCode(),
            'premise: /users answered ' . $response->getStatusCode() . ' for a merchant holding '
            . 'only `Manage User`');

        $html = (string) $response->getContent();

        $this->assertStringContainsString('No team members yet', $html,
            'A store with no colleagues renders an empty PAGE again: HTTP 200, the right title, the '
            . 'right breadcrumb and nothing between them. The empty state must stay OUTSIDE the '
            . 'create permission, because the merchant who cannot create a user is the one who '
            . 'cannot make the screen non-empty by acting on it.');

        $this->assertStringNotContainsString('Create New User', $html,
            'The create tile rendered for a merchant without `Create User`.');

        /* AND NO EMPTY GRID CELL EITHER, which is the residue this redesign removed: the tile was
           gated and its column was not. */
        $this->assertStringNotContainsString('col-12 col-md-6 col-xl-3', $html,
            'An empty quarter-width grid column rendered for a merchant who cannot create a user. '
            . 'The column must be inside the permission, not just the tile.');
    }

    private function setDarkLayout(User $principal, bool $dark): void
    {
        Setting::query()
            ->where('name', 'cust_darklayout')
            ->where('created_by', $principal->creatorId())
            ->delete();

        if ($dark) {
            Setting::forceCreate([
                'name' => 'cust_darklayout', 'value' => 'on',
                'created_by' => $principal->creatorId(),
                'store_id' => $principal->current_store,
            ]);
        }

        Cache::forget('admin_details');
        (new Setting)->flushCache();
    }
}
