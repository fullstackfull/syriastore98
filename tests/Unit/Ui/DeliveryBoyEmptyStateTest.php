<?php

namespace Tests\Unit\Ui;

use Illuminate\Support\Facades\Blade;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `/deliveryboy` RENDERED PERFECT CHROME AROUND AN EMPTY CONTENT AREA, AT HTTP 200.
 * =================================================================================================
 *
 * FOUND BY MEASUREMENT, 2026-11-30, on the first real run of the `P2.5-B-02` capture assertion
 * over the 60 merchant-admin page surfaces `measure-merchant-admin-sweep.cjs --discover` finds:
 *
 *     /deliveryboy   HTTP 200   title "Store Syria - DeliveryBoy"   landmark #ss-main found
 *                    contentInnerTextLen = 0
 *
 * It is the same shape as the two Breeze `<x-*-layout>` views CLAUDE.md records -- correct chrome,
 * HTTP 200, nothing in the content area -- and it is reached the ordinary way: `CompanyMenuListener`
 * puts `deliveryboy` in the merchant sidebar behind `Manage Deliveryboy` alone.
 *
 * THE CONDITION, and both halves are ordinary rather than exotic:
 *
 *   1. the store has no delivery boys -- true of every store on its first day; and
 *   2. the merchant holds `Manage Deliveryboy` but not `Create DeliveryBoy`.
 *
 * `deliveryboy/index.blade.php`'s content section is a `@foreach` over the collection plus ONE
 * further column, and that column is wholly inside `@permission('Create DeliveryBoy')`. With an
 * empty collection the loop emits nothing; without the create permission the column emits nothing.
 * MEASURED on the committed view before the fix: the content block rendered **190 characters of
 * markup and ZERO characters of visible text** -- four nested empty `<div>`s.
 *
 * WHY THE ASSERTION IS A RENDER AND NOT A SOURCE GREP. CLAUDE.md records eight occasions where a
 * census that reads comments was satisfied by prose about the thing it measures, one of them a CSS
 * comment recording that a draft had used `position: relative`. So this extracts the view's OWN
 * `@section('content')` block and compiles it with the real Blade compiler -- `@permission`
 * included, which resolves to FALSE here because no principal is signed in, and that is exactly
 * the arm the defect lives in. The verdict is taken on the STRIPPED TEXT of the result, which no
 * comment can contribute to.
 *
 * THE SCOPE IS THE BLOCK, not the file: CLAUDE.md records a mutation that dropped one component's
 * 44px target and survived because another component in the same 7,000-line sheet had the rule.
 */
class DeliveryBoyEmptyStateTest extends TestCase
{
    use StripsSourceComments;

    private const VIEW = 'resources/views/deliveryboy/index.blade.php';

    /** The view's own `@section('content')` body, and nothing else in the file. */
    private function contentBlock(): string
    {
        $source = file_get_contents(base_path(self::VIEW));
        $this->assertNotFalse($source, self::VIEW . ' is not readable, so nothing below measures it');

        $this->assertSame(
            1,
            preg_match("/@section\('content'\)(.*?)@endsection/s", $source, $m),
            self::VIEW . " has no @section('content') block to measure -- the premise of every "
            . 'assertion in this file'
        );

        return $m[1];
    }

    /** What a sighted merchant actually reads in the content area, with every tag removed. */
    private function visibleText(array $data): string
    {
        $html = Blade::render($this->contentBlock(), $data);

        return trim(preg_replace('/\s+/', ' ', strip_tags($html)));
    }

    /**
     * THE DEFECT. A first-day merchant who may manage drivers but not create them.
     *
     * `@permission` reads `Auth::user()`, which is null in this test, so every create arm is OFF --
     * the same answer the directive gives a signed-in merchant without `Create DeliveryBoy`, which
     * is how the fixture merchant reached it (`Manage Deliveryboy` yes, `Create DeliveryBoy` no,
     * 0 rows in `delivery_boys` for store 1 -- all three measured).
     */
    public function test_an_empty_driver_list_without_create_permission_still_says_something(): void
    {
        $text = $this->visibleText(['deliveryboys' => collect()]);

        $this->assertNotSame(
            '',
            $text,
            'the content area rendered no text at all. A merchant with no drivers and no create '
            . 'permission sees perfect chrome around an empty page at HTTP 200, which is the '
            . 'failure the P2.5-B-02 capture assertion exists to catch.'
        );
    }

    /** The empty state is the design system's, not a hand-rolled paragraph. */
    public function test_the_empty_state_is_the_design_system_component(): void
    {
        $html = Blade::render($this->contentBlock(), ['deliveryboys' => collect()]);

        $this->assertStringContainsString(
            'ss-empty',
            $html,
            'an empty screen is when a merchant most needs the teaching, and `x-ss.empty` is where '
            . 'this design system keeps it'
        );
    }

    /**
     * THE ARM MUST NOT BE INSIDE `@permission`, which is the mistake that created the defect.
     * Measured on the stripped source, so a comment explaining the rule cannot satisfy it.
     */
    public function test_the_empty_state_is_not_itself_gated_on_the_create_permission(): void
    {
        /* The trait reads a FILE; the subject here is one block of one. Strip the whole file with
           the shared stripper -- so the Blade-first ordering and its five recorded bites apply --
           and then take the block out of the stripped text. */
        $stripped = $this->sourceWithoutComments(self::VIEW);
        $this->assertSame(
            1,
            preg_match("/@section\('content'\)(.*?)@endsection/s", $stripped, $m),
            'the stripped source has no content block, so this assertion measures nothing'
        );
        $block = $m[1];

        $emptyAt = strpos($block, 'x-ss.empty');
        $this->assertNotFalse($emptyAt, 'no empty state in the content block');

        /* Every `@permission(...)`/`@endpermission` span in the block, and the empty state must
           sit outside all of them. */
        preg_match_all('/@permission\s*\(/', $block, $opens, PREG_OFFSET_CAPTURE);
        preg_match_all('/@endpermission/', $block, $closes, PREG_OFFSET_CAPTURE);
        $this->assertSameSize(
            $opens[0],
            $closes[0],
            'the content block has unbalanced @permission/@endpermission, so a span test is '
            . 'meaningless until that is fixed'
        );

        foreach ($opens[0] as $i => [$openText, $openAt]) {
            $closeAt = $closes[0][$i][1];
            $this->assertFalse(
                $emptyAt > $openAt && $emptyAt < $closeAt,
                'the empty state sits inside a @permission span, so the merchant who cannot create '
                . 'a driver is still shown nothing -- which is the whole defect'
            );
        }
    }

    /** With a driver present the grid is the content, and the empty state must not appear. */
    public function test_a_populated_list_shows_no_empty_state(): void
    {
        $driver = (object) [
            'id' => 7, 'type' => 'deliveryboy', 'name' => 'Omar Khalil',
            'email' => 'omar@example.test', 'profile_image' => null,
        ];

        $html = Blade::render($this->contentBlock(), ['deliveryboys' => collect([$driver])]);

        $this->assertStringContainsString('Omar Khalil', $html, 'the grid did not render its row');
        $this->assertStringNotContainsString(
            'ss-empty',
            $html,
            'an empty state beside real rows tells the merchant their populated screen is empty'
        );
    }

    /**
     * BOTH NEW STRINGS EXIST IN BOTH CATALOGUES. A ratchet asserts ar/en symmetry repo-wide; this
     * asserts the two strings THIS change introduces, by name, so a symmetric pair of absences
     * cannot satisfy it.
     */
    public function test_the_empty_state_strings_are_translated_in_both_catalogues(): void
    {
        $ar = json_decode(file_get_contents(base_path('resources/lang/ar.json')), true);
        $en = json_decode(file_get_contents(base_path('resources/lang/en.json')), true);

        foreach (['No delivery drivers yet', 'Drivers you add appear here, ready to be assigned to orders.'] as $key) {
            $this->assertArrayHasKey($key, $ar, "ar.json has no entry for \"$key\"");
            $this->assertArrayHasKey($key, $en, "en.json has no entry for \"$key\"");
            $this->assertNotSame('', trim((string) $ar[$key]), "ar.json's \"$key\" is empty");
        }
    }
}
