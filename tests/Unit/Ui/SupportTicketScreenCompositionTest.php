<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;
use Tests\Support\Ui\LoadedAdminStylesheets;

/**
 * `P2.5-F-02` — THE SUPPORT TICKET DESK IS COMPOSED OF DESIGN-SYSTEM PARTS.
 * =================================================================================================
 *
 * The SOURCE half of the coverage. `SupportTicketScreenRendersTest` drives the real route in all
 * four language/scheme combinations and looks for the same composition in the DOM, because this
 * project has measured twice that a source census alone photographs a screen that renders nothing:
 * two Breeze views returned HTTP 200 with perfect chrome and an empty content area while every
 * assertion about their markup passed.
 *
 * WHY EACH ASSERTION BELOW EXISTS, rather than "the view uses the design system":
 *
 *   * The three HOST classes this screen was built from must be gone from its containers, because
 *     a `.card` keeps the host's `--bs-card-bg` and a `.card-header` the host's border — which is
 *     the whole reason the DS card exists.
 *   * The FIVE `badge bg-*` spellings must be gone, because each of them pairs the host's ink with
 *     the host's fill and three of those pairs measured below AA (the view's own docblock carries
 *     the figures and the cascade they were resolved against).
 *   * The BOOTSTRAP 3/4 class names must be gone, and this is the assertion that cannot be made by
 *     reading a stylesheet: `text-left`, `text-right` and `ml-2` have ZERO declarations in
 *     `public/assets/css/style.css`, so they were never doing anything and nothing would have said
 *     so.
 *   * The `@permission` set must be EMPTY and stay empty, in both directions. This screen is gated
 *     by `['auth','xss','setlocate','verified']` plus the controller's own ownership check, and a
 *     redesign that quietly added or dropped a directive would change who can read a ticket.
 *   * Every DS class the view names must be a class the design system actually declares. A
 *     plausible-looking class that does not exist is invisible: the page still renders, just with
 *     none of the styling the markup claims. `.ss-card--interactive` was exactly that, found on
 *     the driver roster.
 */
final class SupportTicketScreenCompositionTest extends TestCase
{
    use LoadedAdminStylesheets;
    use StripsSourceComments;

    private const VIEW = 'resources/views/support/edit.blade.php';

    private const DS_SHEET = 'public/css/store-syria-ds.css';


    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * COMMENTS STRIPPED, because this view's own docblock quotes every class it replaced — the
     * census-reads-comments trap arriving inside the test that was written to avoid it. The
     * shared stripper is used rather than a private regex for the reason CLAUDE.md gives about
     * second copies of a scanner.
     */
    private function source(): string
    {
        return $this->sourceWithoutComments(self::VIEW);
    }

    private function raw(string $rel): string
    {
        return (string) file_get_contents(self::root() . '/' . $rel);
    }

    #[Test]
    public function test_premise_the_view_is_there_and_the_stripper_left_its_markup(): void
    {
        $src = $this->source();

        $this->assertStringContainsString("@extends('layouts.app')", $src,
            'premise: the view was not read, or the stripper removed its markup, so every '
            . 'assertion below would pass against an empty string.');
        $this->assertStringNotContainsString('MEASURED', $src,
            'premise: the docblock survived the strip, so the assertions below can be satisfied '
            . 'by prose about the classes they forbid.');
    }

    #[Test]
    public function test_the_containers_are_design_system_cards_and_not_host_cards(): void
    {
        $src = $this->source();

        foreach (['class="card', 'class="card-header', 'class="card-body'] as $host) {
            $this->assertStringNotContainsString($host, $src,
                "the host container `{$host}\"` is back; it carries the host's own background and "
                . 'border, which is what the DS card replaces');
        }

        foreach (['ss-card__header', 'ss-card__title', 'ss-card__body', 'ss-card__footer'] as $part) {
            $this->assertStringContainsString($part, $src, "the DS card has no {$part}");
        }

        /* FOUR cards: the ticket, the assignment panel, the reply loop's card and the reply form.
           A floor rather than an equality, because the reply loop renders one per reply. */
        $this->assertGreaterThanOrEqual(4, substr_count($src, 'ss-card'),
            'the screen has fewer card vehicles than it has sections');
    }

    #[Test]
    public function test_no_status_is_painted_by_a_host_badge_or_by_the_merchants_own_fill(): void
    {
        $src = $this->source();

        foreach (['bg-secondary', 'bg-info', 'bg-warning', 'bg-danger', 'bg-success', 'bg-primary'] as $cls) {
            $this->assertStringNotContainsString($cls, $src,
                "`{$cls}` is back on this screen. Each of these pairs the host's ink with the "
                . "host's fill: `bg-danger` measured 1.03:1 on the dark card, `bg-warning` 1.68:1 "
                . 'on the light one, and `bg-success`/`bg-primary` put white on the merchant\'s own '
                . 'brand, which 4 of the 10 shipped presets fail.');
        }

        $this->assertStringContainsString('<x-ss.status-badge', $src,
            'no status badge component is used, so the statuses are painted by something else');

        /* The SLA hook survives the change of vehicle. `TicketAssignmentAndSlaTest` asserts
           `ss-ticket-sla--breached` on the rendered page, and a test keyed on a label would pass
           in English and fail in Arabic — which is why the hook exists. */
        $this->assertStringContainsString('ss-ticket-sla ss-ticket-sla--{{ $ssSlaState }}', $src,
            'the SLA state hook is gone; the only remaining signal would be a translated label');

        /* And the tone map is one-for-one with the classes that were there, so no status changed
           meaning. Asserted as a set so a later edit cannot drop a state silently. */
        foreach (['unassigned', 'no_target', 'pending', 'breached', 'met', 'missed'] as $state) {
            $this->assertStringContainsString("'{$state}' => [", $src,
                "the SLA state `{$state}` is no longer mapped to a label and a tone");
        }
    }

    #[Test]
    public function test_the_dead_bootstrap_3_and_4_class_names_are_gone_and_really_were_dead(): void
    {
        $src = $this->source();

        /* THE PREMISE WAS NARROWER THAN THE CLAIM IT SUPPORTED, measured on this branch: asked of
           `public/assets/css/style.css` alone, `text-right` answers "zero declarations" — true,
           but the claim in the view's docblock is that the class is dead in the SHIPPED ADMIN, and
           asked of every sheet the layout links, `text-right` answers ONE declaration, in
           `public/assets/css/app.css`. That file is linked by no view, so the claim survives; the
           point is that the narrow question and the real question looked identical in the report.
           `LoadedAdminStylesheets` now answers it once for this test and for the POS till. */
        $sheets = $this->loadedAdminStylesheets();

        $this->assertNotEmpty($sheets, 'the stylesheet census found no sheets, so a "dead" verdict '
            . 'below would be an artefact of a bad path rather than a measurement');
        $this->assertContains('public/assets/css/style.css', array_map(
            static fn (string $p): string => str_replace(dirname(__DIR__, 3) . '/', '', $p),
            $sheets,
        ), 'the census is not reading the main admin stylesheet');

        foreach (['text-left', 'text-right', 'ml-2', 'font-weight-bold'] as $dead) {
            /* THE PREMISE IS THE INTERESTING HALF: these are asserted DEAD across every stylesheet
               the admin layout loads, not merely unfashionable. If one of them ever gains a
               declaration in a LOADED sheet this case fails and the claim in the view's docblock
               has to be rewritten. */
            $this->assertSame([], $this->loadedSheetsDeclaring($dead), sprintf(
                '`.%s` now has a declaration in a stylesheet the admin layout loads, so calling it '
                . 'dead in the view\'s docblock is no longer true',
                $dead,
            ));

            $this->assertStringNotContainsString($dead, $src,
                "`{$dead}` is back on this screen and matches nothing this admin ships");
        }

        /* `pull-right` IS NOT IN THAT LIST, AND THE REASON IS THE WHOLE VALUE OF WIDENING THE
           PREMISE. This case asserted it dead against `style.css` alone and passed; asked of the
           loaded set it has exactly ONE declaration, in summernote's stylesheet — which this
           layout links and which this very screen needs, because the reply box is a summernote
           editor. The class is still inert where a view puts it, because that declaration is
           scoped to summernote's own status bar, so the verdict survives — but "zero declarations"
           was false, and the narrow question could never have said so. Both halves are asserted
           here so the distinction cannot quietly decay back into "dead". */
        $this->assertSame(
            ['public/assets/css/summernote/summernote-bs4.css'],
            $this->loadedSheetsDeclaring('pull-right'),
            'the set of loaded stylesheets declaring `.pull-right` has changed, so the scoping '
            . 'argument in the view docblock needs re-measuring',
        );

        $summernote = (string) preg_replace(
            '~/\*.*?\*/~s',
            '',
            $this->raw('public/assets/css/summernote/summernote-bs4.css'),
        );

        preg_match_all('/[^\s,{]*\.pull-right(?=[\s,:{]|$)/m', $summernote, $occurrences);

        $this->assertNotEmpty($occurrences[0], 'the scoping probe matched no selector at all, so '
            . 'the assertion below would pass vacuously');

        foreach ($occurrences[0] as $selector) {
            $this->assertSame('.pull-right', $selector, sprintf(
                'summernote now declares `.pull-right` as part of the compound selector `%s`. The '
                . 'argument that the class is inert on a view\'s own element rests on every '
                . 'declaration being a DESCENDANT of `.note-status-output`, so this needs reading.',
                $selector,
            ));
        }

        /* The two declaring selectors are `.note-editor.note-airframe .note-status-output
           .pull-right` and the `.note-frame` twin. Asserted by substring rather than by line,
           because a line citation in a vendored stylesheet goes stale on any upstream bump. */
        foreach (['.note-airframe .note-status-output .pull-right',
                  '.note-frame .note-status-output .pull-right'] as $scoped) {
            $this->assertStringContainsString($scoped, $summernote,
                "summernote no longer scopes `.pull-right` under `{$scoped}`");
        }
    }

    #[Test]
    public function test_the_redesign_moved_no_authorisation(): void
    {
        $src = $this->source();

        preg_match_all('/@permission\(\s*[\'"]([^\'"]+)[\'"]\s*\)/', $src, $m);

        $this->assertSame([], $m[1],
            'this screen carried NO `@permission` directive before the redesign and must carry '
            . 'none after: it is gated by the route group `[auth,xss,setlocate,verified]` and by '
            . "`SupportTicketController`'s own ownership check. A directive added here would "
            . 'change who can read a ticket, and a directive removed here would widen it.');

        /* BOTH DIRECTIONS. The assertion above is satisfied by a file with no directives at all,
           including an empty one, so the premise says the detector works. */
        preg_match_all(
            '/@permission\(\s*[\'"]([^\'"]+)[\'"]\s*\)/',
            "@permission('Manage Order')\n@endpermission",
            $probe
        );
        $this->assertSame(['Manage Order'], $probe[1],
            'premise: the directive detector finds nothing at all, so the empty set above proves '
            . 'nothing');
    }

    #[Test]
    public function test_every_design_system_class_the_screen_uses_is_one_that_exists(): void
    {
        $src = $this->source();
        $sheet = (string) preg_replace('~/\*.*?\*/~s', '', $this->raw(self::DS_SHEET));

        /* THE ECHOES ARE BLANKED BEFORE ANY TOKEN IS READ, which is this project's standing rule
           for a census over Blade and the reason the first draft of this case reported a class
           that does not exist. A token regex anchored on `ss-[a-z0-9_]+` stops at the first
           hyphen, so `ss-ticket-sla` was read as `ss-ticket`; and an unblanked
           `class="ss-badge--{{ $ssSlaTone }}"` leaves the fragment `ss-badge--` behind. So:
           blank the echoes, read whole tokens out of `class` attributes only, and drop any token
           still carrying a trailing fragment marker. */
        $blanked = (string) preg_replace(['~\{\{.*?\}\}~s', '~\{!!.*?!!\}~s'], ' ', $src);

        preg_match_all('/class="([^"]*)"/', $blanked, $attrs);

        $used = [];
        foreach ($attrs[1] as $attr) {
            foreach (preg_split('/\s+/', trim($attr)) as $token) {
                if ($token === '' || ! str_starts_with($token, 'ss-') || str_ends_with($token, '-')) {
                    continue;
                }
                $used[$token] = true;
            }
        }
        $used = array_keys($used);

        $this->assertGreaterThan(8, count($used),
            'premise: almost no `ss-` class was found, so this case is guarding nothing');

        /* The variables and the hooks are not stylesheet classes: `ss-ticket-*` are deliberate
           STABLE HOOKS with no styling, and `$ssSla…`-style names are PHP. Enumerated as a safe
           set rather than pattern-matched away, so an unthought-of spelling is caught by default
           — CLAUDE.md's rule about whitelisting the safe set. */
        $notStylesheetClasses = [
            'ss-ticket-assignment', 'ss-ticket-assignment__assignee',
            'ss-ticket-sla',
        ];

        $missing = [];
        foreach ($used as $cls) {
            if (in_array($cls, $notStylesheetClasses, true)) {
                continue;
            }
            if (str_starts_with($cls, 'ss-ticket-sla--')) {
                continue;
            }
            if (! str_contains($sheet, '.' . $cls)) {
                $missing[] = $cls;
            }
        }

        $this->assertSame([], $missing,
            'these classes are named by the view and declared by no stylesheet rule, so the page '
            . 'renders with none of the styling the markup claims — the `.ss-card--interactive` '
            . 'failure, which is invisible to a status-code assertion');
    }

    #[Test]
    public function test_the_raw_print_sites_are_unchanged_in_number_and_shape(): void
    {
        $src = $this->source();

        /* `UnescapedOutputCensusTest` asserts the repository-wide raw-print site count to the
           unit, in four places. A redesign that turned a `{!! Form::label !!}` into a plain
           `<label>` would redden a REQUIRED gate for a reason that has nothing to do with this
           screen — which is why the two `Form::` calls were kept and only their class arrays
           changed. This case says so locally, so the coupling is visible from here. */
        $this->assertSame(4, substr_count($src, '{!!'),
            'the number of raw-print sites in this view changed. If that is intended, the four '
            . 'figures in UnescapedOutputCensusTest and the J43 census document must move with it.');

        $this->assertSame(2, substr_count($src, 'RichText::clean('),
            'a ticket body or a reply body is no longer cleaned before being printed raw');
        $this->assertSame(2, substr_count($src, '{!! Form::'),
            'a `Form::` call left the view, which changes the census figure for safe-by-shape '
            . 'prints as well as the site total');
    }

    #[Test]
    public function test_the_heading_outline_has_a_level_between_the_page_and_its_parts(): void
    {
        $src = $this->source();

        $this->assertSame(0, substr_count($src, '<h6'),
            'an `<h6>` is back as a section title. The layout prints the page\'s only '
            . '`<h1 class="h3">`, so an h6 section title makes the outline h1 -> h6 and leaves a '
            . 'support thread with no level between the page and its parts.');

        $this->assertGreaterThanOrEqual(4, substr_count($src, '<h2'),
            'the sections of this screen are not h2: the ticket, the assignment panel, each reply '
            . 'and the reply form are its parts');
        $this->assertGreaterThanOrEqual(2, substr_count($src, '<h3'),
            'the attachment lists sit inside a section, so their headings are h3');
    }

    #[Test]
    public function test_free_text_a_person_supplied_is_isolated_for_direction(): void
    {
        $src = $this->source();

        /* `<bdi>` ON THE FIVE PLACES A PERSON'S OWN TEXT LANDS: the ticket title, the customer
           name, the assignee, each reply's sender and each uploaded filename. A Latin run inside
           an Arabic page (or the reverse) otherwise has its trailing punctuation and extension
           reordered by the bidi algorithm. CLAIMING NO LINGUISTIC ACCEPTANCE: nobody who reads
           Arabic has looked at this screen. */
        foreach ([
            '<bdi>{{ $ticket->title }}</bdi>',
            '<bdi>{{ $ticket->UserData->name ?? __(\'Unknown\') }}</bdi>',
            '<bdi class="ss-ticket-assignment__assignee">',
            '<bdi>{{ $conversion->replyBy()?->name ?? __(\'Unknown\') }}</bdi>',
            '<bdi>{{ $attachment }}</bdi>',
        ] as $needle) {
            $this->assertStringContainsString($needle, $src,
                "person-supplied text is not direction-isolated: {$needle}");
        }
    }

    #[Test]
    public function test_the_hint_is_bound_to_the_control_it_describes(): void
    {
        $src = $this->source();

        $this->assertStringContainsString('<x-ss.field-help for="file">', $src,
            'the multiple-files hint is no longer the DS field-help component');
        $this->assertStringContainsString('aria-describedby="file-help"', $src,
            'the hint is an orphan: `x-ss.field-help` emits `id="file-help"` and the control must '
            . 'reference it, which is the half ContextualFieldHelpTest checks');

        $this->assertStringNotContainsString('class="require form-label"', $src,
            'the second, dangling label on the file field is back: it had no `for`, wrapped no '
            . 'control, and `require` is not a class this admin declares');
    }
}
