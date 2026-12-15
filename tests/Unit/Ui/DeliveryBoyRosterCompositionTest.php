<?php

namespace Tests\Unit\Ui;

use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `P2.5-F-02` — THE DRIVER ROSTER'S COMPOSITION, ASSERTED AS STRUCTURE RATHER THAN APPEARANCE.
 * =================================================================================================
 *
 * The owner's premium bar is explicit that "premium is not a contrast ratio" and that layout,
 * information hierarchy, iconography, spacing and responsiveness are the work — "when a layout is
 * weak, redesign its composition instead of applying another minor patch". `/deliveryboy` is one of
 * the thinnest surfaces in the aiming list (2 page controls), and a thin screen is where
 * composition has most to change.
 *
 * SIX COMPOSITION FACTS ARE ASSERTED HERE, each one a structural claim with a before:
 *
 *   1. The card's HEADING is the driver's NAME. Before, the first element was an `<h6>` wrapping a
 *      `<div class="badge">` of `type` and the name arrived later as `<h4>`, so a twelve-driver
 *      roster read h6,h4,h6,h4 ... — level skips, and the identity below a label that is the same
 *      on nearly every card.
 *   2. The roster REPORTS WHAT A ROSTER IS FOR: phone and commission state, which were on the
 *      record and already loaded, so the screen answers "who can I assign, and what do they cost"
 *      without a new query. The absent case is worded, not blank.
 *   3. The action a merchant takes most is VISIBLE; credentials and deletion stay behind the menu.
 *   4. The create tile's COLUMN is inside the permission, so a merchant without
 *      `Create DeliveryBoy` no longer receives an empty grid cell.
 *   5. No name is painted in the merchant's own configurable colour.
 *   6. The avatar is decoration, not an unnamed link to an upload.
 *
 * AND THE GATES ARE UNCHANGED, which is asserted too: each action sits inside the same
 * `@permission` it did before, and the set of permissions the file names is exactly the set it
 * named before the redesign. A composition change that moved an authorisation would be a security
 * change wearing a design change's clothes.
 *
 * WHY STRUCTURE AND NOT PIXELS. Captures are held for the consolidated stage. Everything below is
 * readable from the source or from the rendered DOM; nobody has looked at this screen, no capture
 * was taken, and the Arabic strings added for it have not had a native reader. Those are stated in
 * the view's own header too, so the next reader meets them there.
 */
final class DeliveryBoyRosterCompositionTest extends TestCase
{
    private const VIEW = 'resources/views/deliveryboy/index.blade.php';

    private function source(): string
    {
        $path = base_path(self::VIEW);

        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /** The view with its Blade comments removed: prose about a class is not a use of it. */
    private function markup(): string
    {
        return (string) preg_replace('/\{\{--.*?--\}\}/s', '', $this->source());
    }

    #[Test]
    public function test_the_card_heading_is_the_driver_name_and_the_type_is_a_badge(): void
    {
        $markup = $this->markup();

        $this->assertMatchesRegularExpression(
            '/<h2[^>]*class="ss-card__title[^"]*"[^>]*>\s*<bdi>\{\{ \$deliveryboy->name \}\}<\/bdi>/',
            $markup,
            'The driver\'s name is no longer the card\'s heading. That inversion — the TYPE as the '
            . 'heading and the name below it — is the composition defect P2.5-F-02 was aimed at '
            . 'here, and it is invisible to every contrast and status-code check.'
        );

        $this->assertStringContainsString('<x-ss.status-badge', $markup,
            'The driver type is no longer rendered as a status badge.');

        /* The inverted shape, named so it cannot come back unnoticed. */
        $this->assertDoesNotMatchRegularExpression('/<h6[^>]*>\s*<div class="badge/', $markup,
            'A heading wrapping a badge is back: that is the h6-as-type-label shape this redesign '
            . 'replaced.');

        $this->assertDoesNotMatchRegularExpression('/<h4[^>]*>\{\{ \$deliveryboy->name \}\}/', $markup,
            'The name is an <h4> again, below the card\'s first heading, which is the outline '
            . 'defect (h6 then h4, repeated per card).');
    }

    #[Test]
    public function test_the_roster_reports_the_two_facts_a_merchant_assigns_on(): void
    {
        $markup = $this->markup();

        foreach (['Phone', 'Commission'] as $label) {
            $this->assertStringContainsString("{{ __('" . $label . "') }}", $markup,
                "The roster no longer labels {$label}, so it has stopped answering the question it "
                . 'was redesigned to answer: who can be assigned, and what do they cost.');
        }

        /* Read through data_get, so a missing column is "not enabled" and not HTTP 500. */
        foreach (['contact', 'is_commission_enabled', 'commission_percentage'] as $field) {
            $this->assertStringContainsString("data_get(\$deliveryboy, '" . $field . "')", $markup, sprintf(
                'The optional field %s is read directly again. GATE F exists because a column can '
                . 'be absent on an environment that has not run every migration, and these two '
                . 'commission columns are the pair this project once recorded as missing before a '
                . 'dump refuted it. A roster that answers 500 for a missing column is worse than '
                . 'one that says "not enabled".',
                $field
            ));
        }

        /* The absent case is WORDED. A blank value makes a merchant guess whether the driver has no
           phone or the screen failed to load one. */
        foreach (["__('Not provided')", "__('Not enabled')"] as $wording) {
            $this->assertStringContainsString($wording, $markup,
                'An empty optional field renders blank again instead of saying so.');
        }

        /* And no new query was introduced: the controller still loads the collection plainly. */
        $controller = (string) file_get_contents(base_path('app/Http/Controllers/DeliveryBoyController.php'));

        $this->assertStringNotContainsString('withCount', $controller,
            'The roster redesign must not add a query. If a count is wanted on this screen it has '
            . 'to be costed: the collection is unpaginated.');
    }

    #[Test]
    public function test_the_primary_action_is_visible_and_the_destructive_ones_are_not(): void
    {
        $markup = $this->markup();

        $this->assertMatchesRegularExpression(
            '/class="ss-btn ss-btn--secondary ss-btn--sm"[^>]*\n?[^>]*deliveryboy\.edit/',
            $markup,
            'Edit is no longer a visible control in the card. Before the redesign every action on '
            . 'a driver was behind a dots menu, which is three interactions to reach the one a '
            . 'merchant performs most.'
        );

        foreach (['deliveryboy.reset', 'deliveryboy.destroy'] as $route) {
            $position = strpos($markup, $route);

            $this->assertNotFalse($position, "{$route} is gone from the roster.");

            $menu = strrpos(substr($markup, 0, $position), 'dropdown-menu');

            $this->assertNotFalse($menu,
                "{$route} is no longer inside the dropdown menu. A credential reset and a deletion "
                . 'belong behind a deliberate opening, not beside Edit.');
        }
    }

    #[Test]
    public function test_a_merchant_without_the_create_permission_gets_no_empty_grid_cell(): void
    {
        $markup = $this->markup();

        $this->assertMatchesRegularExpression(
            '/@permission\(\'Create DeliveryBoy\'\)\s*<div class="col-12 col-md-6 col-xl-3">/',
            $markup,
            'The create tile\'s COLUMN is outside its permission again, so a merchant holding only '
            . '`Manage Deliveryboy` receives an empty quarter-width grid cell at the end of the '
            . 'roster. That is the residue of the empty-PAGE defect this file\'s own note records, '
            . 'in the tail of the same file.'
        );
    }

    #[Test]
    public function test_no_driver_name_is_painted_in_the_merchant_s_own_colour(): void
    {
        $markup = $this->markup();

        $this->assertStringNotContainsString('text-primary', $markup,
            '`text-primary` resolves to `--theme-color`, which the merchant chooses, so the '
            . 'legibility of every name on the roster would depend on that choice — measured on the '
            . 'host\'s own swatches it reaches about 2:1 on a white card. Names take the design '
            . 'system\'s ink.');
    }

    #[Test]
    public function test_the_avatar_is_decoration_and_not_an_unnamed_link_to_an_upload(): void
    {
        $markup = $this->markup();

        $this->assertMatchesRegularExpression(
            '/<span class="ss-avatar ss-avatar--lg" aria-hidden="true">/',
            $markup,
            'The avatar is no longer the design system\'s decorative avatar.'
        );

        $this->assertDoesNotMatchRegularExpression('/<a [^>]*target="_blank"[^>]*>\s*<img/', $markup,
            'The avatar is a link to the raw upload again. Every card then holds a link whose '
            . 'accessible name is an `alt` that was not there.');

        /*
         * Any <img> in this view carries an explicit alt, empty or otherwise.
         *
         * BLADE EXPRESSIONS ARE BLANKED FIRST, AND THE REASON IS A DETECTOR BUG THIS CASE ALREADY
         * REPORTED AS A FINDING. `<img\b[^>]*>` ends at the first `>` -- which inside
         * `{{ asset($deliveryboy->profile_image) }}` is the ARROW. The "tag" it returned was
         * `<img src="{{ asset($deliveryboy->` and it failed an `alt=` assertion against markup
         * that carries `alt=""` three characters later. A census over Blade must blank `{{ }}`
         * before it treats `>` as a tag boundary.
         */
        $tags = (string) preg_replace('/\{\{.*?\}\}/s', 'BLADE', $markup);

        preg_match_all('/<img\b[^>]*>/', $tags, $images);

        $this->assertNotEmpty($images[0], 'No <img> at all, so this case is asserting nothing.');

        foreach ($images[0] as $image) {
            $this->assertStringContainsString('alt=', $image, "An <img> without alt: {$image}");
        }
    }

    #[Test]
    public function test_the_redesign_moved_no_authorisation(): void
    {
        preg_match_all("/@permission\('([^']+)'\)/", $this->markup(), $found);

        $named = array_values(array_unique($found[1]));
        sort($named);

        $this->assertSame(
            ['Create DeliveryBoy', 'Delete Deliveryboy', 'Edit Deliveryboy', 'Reset password Deliveryboy'],
            $named,
            'The set of permissions this screen names has changed. A composition redesign must not '
            . 'move an authorisation — that would be a security change wearing a design change\'s '
            . 'clothes. Note the inconsistent casing is the PRODUCT\'s ("Create DeliveryBoy" but '
            . '"Edit Deliveryboy"): these are Laratrust permission names, matched as strings, so '
            . 'tidying the casing here would silently revoke them.'
        );
    }

    #[Test]
    public function test_every_class_the_card_uses_is_a_class_that_exists(): void
    {
        $sheet = (string) preg_replace(
            '#/\*.*?\*/#s',
            '',
            (string) file_get_contents(base_path('public/css/store-syria-ds.css'))
        );

        /* The design-system classes this redesign leans on. A token that matches no selector is
           not a vehicle: `class="table datatable"` with a lower-case `t` is the recorded case, and
           `.ss-card--interactive` was in the first draft of this very view and does not exist. */
        foreach (['ss-card', 'ss-card__header', 'ss-card__body', 'ss-card__footer',
                  'ss-card__footer--between', 'ss-card__title', 'ss-avatar', 'ss-avatar--lg',
                  'ss-deflist', 'ss-deflist__key', 'ss-deflist__val', 'ss-muted', 'ss-grow',
                  'ss-btn', 'ss-btn--secondary', 'ss-btn--sm'] as $class) {
            $this->assertMatchesRegularExpression('/\.' . preg_quote($class, '/') . '\b/', $sheet,
                "The roster uses `.{$class}` and the design system declares no such selector.");

            $this->assertStringContainsString($class, $this->markup(),
                "`.{$class}` is listed here but the roster no longer uses it.");
        }

        $this->assertStringNotContainsString('ss-card--interactive', $this->markup(),
            'The first draft of this view used `.ss-card--interactive`, which the design system '
            . 'does not declare. It is named here so the dead class cannot come back quietly.');
    }

    #[Test]
    public function test_the_phone_width_layout_is_one_card_per_row(): void
    {
        $markup = $this->markup();

        $this->assertStringContainsString('col-12 col-md-6 col-xl-3', $markup,
            'The roster grid is not the redesigned one. Before, it was `col-lg-3 col-sm-6 col-md-6`, '
            . 'which put an avatar, a name, a badge and three labelled values into about 160px at '
            . '576px wide.');

        $this->assertStringNotContainsString('col-lg-3 col-sm-6 col-md-6', $markup,
            'The old grid is back, so two cards share a phone-width row again.');
    }

    #[Test]
    public function test_premise_the_view_still_compiles_and_the_strings_are_in_both_catalogues(): void
    {
        /* A composition assertion over source proves nothing if the file no longer renders, and
           this project has measured a Blade comment opening a raw-PHP block three times. */
        $compiled = Blade::compileString($this->source());

        $this->assertNotSame('', trim($compiled));

        $check = tempnam(sys_get_temp_dir(), 'ss-roster') . '.php';
        file_put_contents($check, $compiled);

        exec('php -l ' . escapeshellarg($check) . ' 2>&1', $output, $status);
        @unlink($check);

        $this->assertSame(0, $status, 'The compiled roster is not valid PHP: ' . implode("\n", $output));

        foreach (['en', 'ar'] as $locale) {
            $catalogue = json_decode(
                (string) file_get_contents(base_path("resources/lang/{$locale}.json")),
                true
            );

            $this->assertIsArray($catalogue);

            foreach (['Phone', 'Commission', 'Email', 'Not provided', 'Not enabled'] as $key) {
                $this->assertArrayHasKey($key, $catalogue,
                    "`{$key}` is missing from {$locale}.json, so the roster renders English there.");
                $this->assertNotSame('', trim((string) $catalogue[$key]));
            }
        }

        /* The two Arabic strings added for this screen have NOT been read by a native speaker.
           Recorded, not claimed: `ar.json` holds "غير متوفر" and "غير مُفعَّل". */
        $arabic = json_decode((string) file_get_contents(base_path('resources/lang/ar.json')), true);

        $this->assertNotSame('Not provided', $arabic['Not provided'],
            'The Arabic catalogue holds the English string, so the Arabic roster shows English.');
        $this->assertNotSame('Not enabled', $arabic['Not enabled'],
            'The Arabic catalogue holds the English string, so the Arabic roster shows English.');
    }
}
