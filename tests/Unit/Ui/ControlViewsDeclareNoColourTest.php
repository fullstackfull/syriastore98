<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `CTRL-001` — THE PREMISE UNDER THE CONTRAST MEASUREMENT, SO THE MEASUREMENT CANNOT GO STALE QUIETLY.
 * =====================================================================================================
 *
 * The three control views were measured on 2026-12-01 with `tests/Support/bin/measure-control-views-live.cjs`:
 * four combinations (light/dark x en/ar), 12 of 12 cells, **240 measurements, 0 contrast findings**,
 * tightest text margin 5.049:1 against a 4.5 floor. Evidence in
 * `evidence/control-views-contrast-2026-12-01/`.
 *
 * THAT IS A READING TAKEN AT A MOMENT, and nothing re-takes it. A browser harness cannot run in
 * this suite, so what keeps the reading true between runs is the property that MADE it true: these
 * three views declare **no colour of their own**. Every colour on them comes from a
 * `store-syria-ds.css` token through a `.ss-*` class, so the pair that was measured is the token
 * pair, and re-theming the admin moves both halves together. The day a view hard-codes a colour,
 * the measurement describes a page that no longer exists — and would say nothing about it.
 *
 * So this is the premise, asserted. It is NOT a second contrast measurement: it cannot tell you a
 * ratio, and it is not evidence that any pair passes. It tells you that the measured run is still
 * ABOUT these files.
 *
 * ---
 *
 * THE SAFE SET IS ENUMERATED, NOT THE DANGEROUS ONE. CLAUDE.md: *"a list of dangerous spellings is
 * always short by the one nobody thought of"* — a census keyed on hex, `rgb()` and `hsl()` is blind
 * to `color: red`, to `color: var(--bs-danger)`, to `oklch()` and to `color-mix()`, and the project
 * has already paid for exactly that shape once (a concatenation census that reported one dynamic
 * SQL site where there were fifteen). So the assertion is inverted: a view may carry **no `style`
 * attribute and no `<style>` block at all**, which makes every unthought-of colour function
 * unreachable by construction rather than by enumeration, and its classes must come from an
 * enumerated SAFE set of prefixes rather than avoid an enumerated unsafe one.
 *
 * COMMENTS ARE STRIPPED FIRST, AND HERE THAT IS NOT A PRECAUTION — IT IS LOAD-BEARING.
 * `feature_control.blade.php`'s own docblock contains the literal `#e83e8c` and the words
 * `.btn btn-primary`, because it RECORDS the host colour it had to stop using and the measurement
 * that condemned it. A census over the raw bytes fails on the prose that explains why the file is
 * clean. That is the ninth instance of this trap in the project and the second where the comment
 * describing the fix is what breaks the test for it.
 *
 * THE FILE LIST IS DERIVED FROM THE SIBLING CENSUS, not restated. `FeatureControlMessagesAreDeclaredTest`
 * already declares the control surface; its three `.blade.php` entries are these three views. Copying
 * the list would create a second figure nobody checks, which is the failure mode CLAUDE.md names for
 * the model-caching census — so the list is READ from that file and asserted to still hold three views.
 */
final class ControlViewsDeclareNoColourTest extends TestCase
{
    use StripsSourceComments;

    /**
     * Class prefixes a control view may use, and why each is safe.
     *
     *   `ss-`        the design system's own classes; every colour in them is a token
     *   layout/space Bootstrap utilities that set no colour: margins, padding, flex, display,
     *                sizing, position, text ALIGNMENT and weight, gaps, borders' WIDTH
     *   semantic     `table`, `form-label`, `form-check`, `collapse`, `accordion-*`, `visually-hidden`
     *
     * A class outside this set is reported with its file and must be dispositioned by a human:
     * either it sets no colour and belongs here, or it does and the view has stopped being
     * token-only, in which case the contrast run owes a repeat.
     */
    private const SAFE_CLASS_PREFIXES = [
        'ss-',
        'row', 'col-', 'col', 'container', 'container-fluid',
        'd-', 'flex-', 'align-', 'justify-', 'gap-', 'order-',
        'm-', 'mt-', 'mb-', 'ms-', 'me-', 'mx-', 'my-',
        'p-', 'pt-', 'pb-', 'ps-', 'pe-', 'px-', 'py-',
        'w-', 'h-', 'mw-', 'mh-', 'position-', 'top-', 'start-', 'end-', 'bottom-',
        'text-start', 'text-end', 'text-center', 'text-nowrap', 'text-truncate', 'text-wrap',
        'text-break', 'text-uppercase', 'text-lowercase', 'text-capitalize', 'text-decoration-none',
        'fw-', 'fs-', 'lh-', 'small',
        'table', 'table-responsive', 'form-label', 'form-check', 'form-check-input',
        'form-check-label', 'input-group', 'visually-hidden', 'collapse', 'accordion',
        'nav', 'tab-content', 'tab-pane', 'fade', 'show', 'active',
        'rounded', 'rounded-', 'border-0', 'overflow-', 'float-', 'list-unstyled',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
    ];

    /** @return list<string> */
    private function views(): array
    {
        $census = $this->sourceWithoutComments('tests/Unit/Control/FeatureControlMessagesAreDeclaredTest.php');

        preg_match_all("/'(resources\/views\/[^']+\.blade\.php)'/", $census, $matches);

        $views = array_values(array_unique($matches[1]));
        sort($views);

        return $views;
    }

    /**
     * THE PREMISE OF THE PREMISE. Every assertion below is `assertSame([], $offenders)`, which a
     * scan that read nothing satisfies perfectly — and this one reads a list out of ANOTHER test
     * file with a regular expression, so a rename there would empty it silently.
     */
    #[Test]
    public function test_the_three_control_views_are_the_ones_this_file_measures(): void
    {
        $this->assertSame([
            'resources/views/components/ss/maintenance-notice.blade.php',
            'resources/views/platform/feature_control.blade.php',
            'resources/views/platform/maintenance.blade.php',
        ], $this->views(),
            'The control surface\'s Blade views are no longer the three that '
            . 'evidence/control-views-contrast-2026-12-01/ measured. Either a view was added to '
            . 'FeatureControlMessagesAreDeclaredTest::SURFACES -- in which case it is unmeasured and '
            . 'the contrast run owes a repeat over it -- or one was renamed and the list here is '
            . 'reading nothing.');
    }

    /**
     * NO INLINE COLOUR, BY CONSTRUCTION: no `style` attribute and no `<style>` block, so no colour
     * FUNCTION can appear at all -- including the ones nobody thought to enumerate.
     */
    #[Test]
    public function test_no_control_view_carries_a_style_attribute_or_a_style_block(): void
    {
        $offenders = [];

        foreach ($this->views() as $view) {
            $source = $this->sourceWithoutComments($view);

            if (preg_match_all('/\sstyle\s*=/i', $source, $m)) {
                $offenders[] = $view . ': ' . count($m[0]) . ' style attribute(s)';
            }

            if (preg_match_all('/<style\b/i', $source, $m)) {
                $offenders[] = $view . ': ' . count($m[0]) . ' <style> block(s)';
            }
        }

        $this->assertSame([], $offenders, implode("\n", array_merge(
            ['A control view now sets a colour inline, so it no longer re-themes with the admin and '
                . 'evidence/control-views-contrast-2026-12-01/ no longer describes it:'],
            $offenders
        )));
    }

    /**
     * AND NO COLOUR NAMED ANYWHERE ELSE EITHER. The style-attribute ban closes the inline door; this
     * closes a Blade expression that builds one, an `@push('css')` block, or a bare property in
     * attribute soup. Still an enumeration, and still therefore short by the next spelling -- which
     * is why it is the SECOND line of defence and not the first.
     */
    #[Test]
    public function test_no_control_view_names_a_colour_value(): void
    {
        $offenders = [];

        foreach ($this->views() as $view) {
            $source = $this->sourceWithoutComments($view);

            foreach ([
                '/#[0-9a-f]{3}(?:[0-9a-f]{3}(?:[0-9a-f]{2})?)?\b/i' => 'a hex colour',
                '/\b(?:rgba?|hsla?|hwb|lab|lch|oklab|oklch|color-mix|color)\s*\(/i' => 'a colour function',
                '/(?<![-\w])(?:color|background|background-color|border-color|fill|stroke)\s*:/i' => 'a colour property',
                '/@push\s*\(\s*[\'"]css[\'"]/i' => "an @push('css') block",
            ] as $pattern => $what) {
                if (preg_match_all($pattern, $source, $m)) {
                    $offenders[] = $view . ': ' . $what . ' -- ' . implode(', ', array_slice($m[0], 0, 4));
                }
            }
        }

        $this->assertSame([], $offenders, implode("\n", array_merge(
            ['A control view now names a colour, so the measured token pair is no longer the pair '
                . 'the page paints:'],
            $offenders
        )));
    }

    /**
     * THE CLASSES COME FROM THE SAFE SET. This is the arm that catches `class="text-danger"` --
     * a colour the view never spells, applied by a host utility whose value lives in the vendored
     * Bootstrap build and does NOT re-theme with the admin. It is how the same screen's
     * `.btn btn-primary` came to sit at 3.65:1 before it was replaced by `.ss-btn`.
     */
    #[Test]
    public function test_every_class_a_control_view_uses_comes_from_the_safe_set(): void
    {
        $unknown = [];

        foreach ($this->views() as $view) {
            $source = $this->sourceWithoutComments($view);

            preg_match_all('/class\s*=\s*"([^"]*)"/i', $source, $matches);

            foreach ($matches[1] as $attribute) {
                /* Blade expressions inside the attribute are not literal classes; blank them so a
                   `{{ $x ? 'a' : 'b' }}` is not read as the word `$x`. The STRINGS inside such an
                   expression are still classes, so they are kept and checked. */
                $literal = preg_replace('/\{\{.*?\}\}|\{!!.*?!!\}|@[a-z]+\s*\([^)]*\)/s', ' ', $attribute);
                $quoted = [];
                preg_match_all("/'([a-z0-9 _-]+)'/i", (string) $attribute, $inner);
                foreach ($inner[1] as $fromExpression) {
                    $quoted[] = $fromExpression;
                }

                foreach (preg_split('/\s+/', trim($literal . ' ' . implode(' ', $quoted))) ?: [] as $class) {
                    if ($class === '' || str_contains($class, '$') || str_contains($class, '(')) {
                        continue;
                    }

                    foreach (self::SAFE_CLASS_PREFIXES as $safe) {
                        if ($class === $safe || (str_ends_with($safe, '-') && str_starts_with($class, $safe))) {
                            continue 2;
                        }
                    }

                    $unknown[] = $view . ': ' . $class;
                }
            }
        }

        $unknown = array_values(array_unique($unknown));

        $this->assertSame([], $unknown, implode("\n", array_merge(
            ['A control view uses a class outside the safe set. If it sets no colour, add its prefix '
                . 'to SAFE_CLASS_PREFIXES with the reason. If it DOES set a colour -- every '
                . '`text-*`, `bg-*`, `btn-*`, `badge-*`, `alert-*` and `link-*` host utility does -- '
                . 'the view has stopped being token-only and the contrast run in '
                . 'evidence/control-views-contrast-2026-12-01/ owes a repeat:'],
            $unknown
        )));
    }

    /**
     * THE SCAN REACHES THE MARKUP IT CLAIMS TO, AND A FLOOR PER FILE IS WHAT SAYS SO.
     *
     * The first draft of this arm asserted that SOME `class="...ss-..."` survived the stripper, per
     * file. A mutant rewriting the notice's own `<section class="ss-maintenance-notice">` to
     * `class="alert alert-info"` SURVIVED it, because two other elements in the same file still
     * carried an `ss-` class — CLAUDE.md's *"scope every assertion to the block"*, met again: an
     * assertion over a whole file answers *"does this string exist anywhere"*.
     *
     * A measured floor per file does not have that hole. The counts were taken on 2026-12-01, in
     * the same tree as the contrast run, and they are FLOORS rather than equalities because adding
     * a field to an operator screen is ordinary work that should not fail a contrast ratchet.
     */
    private const CLASS_ATTRIBUTE_FLOOR = [
        'resources/views/platform/feature_control.blade.php' => 87,
        'resources/views/platform/maintenance.blade.php' => 77,
        'resources/views/components/ss/maintenance-notice.blade.php' => 4,
    ];

    #[Test]
    public function test_the_scan_reads_real_markup_from_each_view(): void
    {
        foreach ($this->views() as $view) {
            $source = $this->sourceWithoutComments($view);
            $found = preg_match_all('/class\s*=\s*"[^"]*"/i', $source);

            $this->assertArrayHasKey($view, self::CLASS_ATTRIBUTE_FLOOR,
                "{$view} has no measured floor, so the scan over it proves nothing. Count its class "
                . 'attributes after comment stripping and declare the number.');

            $this->assertGreaterThanOrEqual(self::CLASS_ATTRIBUTE_FLOOR[$view], $found, sprintf(
                'Only %d class attributes survived comment stripping in %s; %d were measured on '
                . '2026-12-01. Either the markup has been removed or the stripper has eaten it, and '
                . 'in the second case every assertion in this file is vacuous.',
                $found,
                $view,
                self::CLASS_ATTRIBUTE_FLOOR[$view]
            ));

            $this->assertMatchesRegularExpression('/class\s*=\s*"[^"]*ss-/', $source,
                "No `.ss-*` class survived comment stripping in {$view}, so the file is no longer "
                . 'built from design-system classes.');
        }
    }

    /**
     * ONE THING THIS FILE DOES NOT COVER, SAID OUT LOUD RATHER THAN LEFT TO BE DISCOVERED.
     *
     * The notice's severity colour is not in the notice's own markup: it comes from
     * `<x-ss.status-badge :tone="...">`, a separate design-system component, so a census over these
     * three views says nothing about the two tones the contrast run measured at 8.28:1 and 8.25:1.
     * That component's colour pair has its own ratchet, and this assertion records the dependency
     * so that deleting it cannot quietly widen the hole here.
     */
    #[Test]
    public function test_the_notice_takes_its_severity_colour_from_the_design_system_component(): void
    {
        $notice = $this->sourceWithoutComments(
            'resources/views/components/ss/maintenance-notice.blade.php'
        );

        $this->assertStringContainsString('<x-ss.status-badge', $notice,
            'The notice no longer renders its severity through `x-ss.status-badge`. If it now spells '
            . 'the tone itself, the two badge readings in '
            . 'evidence/control-views-contrast-2026-12-01/ no longer describe it.');

        $this->assertFileExists(
            dirname(__DIR__, 3) . '/resources/views/components/ss/status-badge.blade.php',
            'The badge component the notice depends on is gone, so nothing declares the tone that '
            . 'was measured.'
        );
    }
}
