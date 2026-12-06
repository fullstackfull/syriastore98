<?php

namespace Tests\Feature\Merchant;

use App\Models\DeliveryBoy;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P2.5-F-02` — THE REDESIGNED DRIVER ROSTER RENDERS, IN ALL FOUR COMBINATIONS.
 * =================================================================================================
 *
 * `DeliveryBoyRosterCompositionTest` asserts the composition over source. That is necessary and not
 * sufficient, for the reason this project has now measured twice: a screen whose only coverage is a
 * source census can render BLANK at HTTP 200 while every assertion passes — two Breeze views did
 * exactly that, with perfect chrome and an empty content area, in all four combinations.
 *
 * So this drives the real route with a real driver row and a real permission, in English LTR and
 * Arabic RTL, light and dark, and looks for the composition in the DOM: the driver's name inside
 * the card's heading element, the type as a badge, the two labelled facts the redesign added, and
 * the worded absent case. The second case drives the SAME route with the SAME principal and no
 * drivers, because the empty state is the other half of this screen and it is the half that was
 * once invisible.
 *
 * THE 200 IS A PREMISE, NOT CEREMONY. `DeliveryBoyController::index()` answers
 * `redirect()->back()` with "Permission denied." when `isAbleTo('Manage Deliveryboy')` is false,
 * and a redirect from a missing permission looks exactly like a redirect from a broken fixture —
 * the failure message says which to read.
 *
 * NOT CLAIMED: nobody has looked at this screen, no pixel was measured, and the Arabic strings the
 * redesign added have not been read by a native speaker. The direction and scheme assertions are
 * about the document, not about its appearance.
 */
final class DeliveryBoyRosterRendersTest extends SecurityTestCase
{
    use RefreshDatabase;

    #[Test]
    public function test_the_roster_renders_its_redesigned_card_in_both_directions_and_schemes(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $this->grantPermission($merchant, 'Manage Deliveryboy');
        $this->grantPermission($merchant, 'Edit Deliveryboy');

        $merchant->current_store = $store->id;
        $merchant->save();

        $driver = DeliveryBoy::forceCreate([
            'name' => 'Rami Haddad',
            'email' => 'driver' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'type' => 'deliveryboy',
            'contact' => '0999123456',
            'is_commission_enabled' => 1,
            'commission_percentage' => 7,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);

        /* A second driver with NEITHER optional field, so the worded absent case is really on the
           page rather than merely in the template. */
        DeliveryBoy::forceCreate([
            'name' => 'Lina Nasser',
            'email' => 'driver2' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'type' => 'deliveryboy',
            'contact' => null,
            'is_commission_enabled' => 0,
            'commission_percentage' => null,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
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
                ->get('/deliveryboy');

            $this->assertSame(200, $response->getStatusCode(), sprintf(
                'premise: /deliveryboy answered %d on the %s leg. A 302 with "Permission denied." '
                . 'is the `Manage Deliveryboy` gate; any other 302 is the fixture.',
                $response->getStatusCode(), $leg));

            $html = (string) preg_replace('~<script\b[^>]*>.*?</script>~is', '',
                (string) $response->getContent());

            $this->assertStringContainsString($language === 'ar' ? 'dir="rtl"' : 'dir="ltr"', $html,
                "premise: the {$leg} leg did not render in that direction");

            /* MEASURED, NOT ASSUMED: the layout prints `data-ss-theme="dark"` only in dark; the
               light scheme is the ABSENCE of the attribute, not `="light"`. A first draft asserted
               the symmetric spelling and failed on both light legs against correct behaviour. */
            if ($dark) {
                $this->assertStringContainsString('data-ss-theme="dark"', $html,
                    "premise: the {$leg} leg did not render in the dark scheme");
            } else {
                $this->assertStringNotContainsString('data-ss-theme="dark"', $html,
                    "premise: the {$leg} leg rendered the dark scheme");
            }

            /* 1 — THE NAME IS THE CARD'S HEADING. Asserted on the rendered element, which is the
                   half a source census cannot see: the heading could be present in the template
                   and the loop could be rendering nothing. */
            $this->assertMatchesRegularExpression(
                '~<h2[^>]*class="ss-card__title[^"]*"[^>]*>\s*<bdi>\s*Rami Haddad\s*</bdi>~',
                $html,
                "the {$leg} leg did not render the driver's name as the card heading"
            );

            /* 2 — THE TYPE IS A BADGE, with the dot the status-badge component insists on. */
            $this->assertMatchesRegularExpression(
                '~<span class="ss-badge[^"]*">\s*<span class="ss-badge__dot" aria-hidden="true"></span>Deliveryboy~',
                $html,
                "the {$leg} leg did not render the driver type as a status badge"
            );

            /* 3 — THE TWO FACTS A MERCHANT ASSIGNS ON, and the worded absent case beside them. */
            $this->assertStringContainsString('0999123456', $html,
                "the {$leg} leg did not render the driver's phone number");
            $this->assertStringContainsString('7%', $html,
                "the {$leg} leg did not render the driver's commission");

            $absent = $language === 'ar' ? 'غير متوفر' : 'Not provided';

            $this->assertStringContainsString($absent, $html, sprintf(
                'the %s leg did not word the absent phone number. A blank value makes a merchant '
                . 'guess whether the driver has no phone or the screen failed to load one.',
                $leg
            ));

            /* 4 — THE EMPTY STATE IS NOT ON A POPULATED PAGE. */
            $this->assertStringNotContainsString('No delivery drivers yet', $html,
                "the {$leg} leg rendered the empty state beside two drivers");

            /* 5 — THE SCREEN IS NOT BLANK, which is the failure this file exists for. The driver's
                   e-mail, the labels and the visible Edit control are each separate evidence that
                   the loop ran rather than that the chrome rendered. */
            $this->assertStringContainsString($driver->email, $html,
                "the {$leg} leg rendered no driver e-mail");
            $this->assertStringContainsString('ss-deflist__key', $html,
                "the {$leg} leg rendered no labelled values");
            $this->assertStringContainsString('ss-btn ss-btn--secondary ss-btn--sm', $html,
                "the {$leg} leg rendered no visible Edit control for a merchant who holds the "
                . 'permission');

            /* 6 — AND NO NAME IS PAINTED IN THE MERCHANT'S OWN COLOUR. */
            $this->assertDoesNotMatchRegularExpression('~<h2[^>]*text-primary~', $html,
                "the {$leg} leg painted a driver name in the merchant's configurable colour");
        }
    }

    #[Test]
    public function test_the_same_route_with_no_drivers_still_says_something(): void
    {
        [$merchant, $store] = $this->makeTenant();

        /* MANAGE ONLY, NO CREATE — the principal the empty state exists for: a merchant who cannot
           make the screen non-empty by acting on it. */
        $this->grantPermission($merchant, 'Manage Deliveryboy');

        $merchant->current_store = $store->id;
        $merchant->save();

        $response = $this->actingAs($merchant->fresh(), 'web')->get('/deliveryboy');

        $this->assertSame(200, $response->getStatusCode(),
            'premise: /deliveryboy answered ' . $response->getStatusCode() . ' for a merchant '
            . 'holding only `Manage Deliveryboy`');

        $html = (string) $response->getContent();

        $this->assertStringContainsString('No delivery drivers yet', $html,
            'A store with no drivers renders an empty PAGE again: HTTP 200, the right title, the '
            . 'right breadcrumb and nothing between them. That is this screen\'s recorded defect '
            . 'and the empty state must stay OUTSIDE the create permission.');

        $this->assertStringNotContainsString('Create New DeliveryBoy', $html,
            'The create tile rendered for a merchant without `Create DeliveryBoy`.');

        /* AND NO EMPTY GRID CELL EITHER, which is the residue this redesign removed: the tile was
           gated and its column was not. */
        $this->assertStringNotContainsString('col-12 col-md-6 col-xl-3', $html,
            'An empty quarter-width grid column rendered for a merchant who cannot create a '
            . 'driver. The column must be inside the permission, not just the tile.');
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
