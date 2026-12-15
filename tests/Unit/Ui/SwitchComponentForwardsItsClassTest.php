<?php

namespace Tests\Unit\Ui;

use Illuminate\Support\Facades\Blade;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `GAP-526` — `x-ss.switch` SILENTLY DROPPED THE `class` EVERY CALLER PASSED IT, AND TWO OF THE
 * THREE WERE LIVE JAVASCRIPT HOOKS.
 * =================================================================================================
 *
 * The component hardcoded `class="ss-switch__input"` and then rendered `{{ $attributes }}`. A
 * `class` in the attribute bag is therefore emitted as a SECOND `class` attribute on the same tag,
 * and an HTML parser keeps the FIRST — so the caller's class never reached the DOM.
 *
 * MEASURED IN A REAL BROWSER before it was fixed, on `setting/whatsapp_notify_setting`:
 *
 *     <input type="checkbox" class="ss-switch__input" id="whatsapp-notify-2" name="2" value="1"
 *            data-notification-id="2">
 *
 *     document.querySelectorAll('.whatsapp-notification').length  ->  0
 *
 * `data-notification-id` survived, which is what identifies the mechanism: it is not a `class`, so
 * it was not duplicated and not dropped.
 *
 * ------------------------------------------------------------------------------------------------
 * **WHAT IT COST, PER CALLER.** Three views pass a class, and the census below is over all of them
 * rather than over the one that was found:
 *
 *   - `whatsapp_notify_setting` → `.whatsapp-notification`, which
 *     `setting/index.blade.php:556` binds the toggle's `change` handler to. **The switch was
 *     completely inert**: a merchant's click did nothing at all — not a 500, not a refusal,
 *     nothing. That is worse than the 500 the route answers when it IS called, and it is why
 *     `GAP-526` was found by driving the browser rather than the route.
 *   - `pwa_setting` → `.enable_pwa_store`, read by `initializePwaListeners()`
 *     (`setting/index.blade.php:808`) behind a `.length > 0` guard, so the whole block was skipped
 *     and the PWA fields did not reflect the saved state when the panel loaded. The `change`
 *     handler is bound to `#pwa_store` by id, so toggling still worked — a milder defect, and one
 *     nothing would have reported.
 *   - `cookie_setting` → `.cookie_setting`, which nothing selects on, so this one cost nothing.
 *     It is in the census anyway: the component's contract is that a caller's class arrives, and a
 *     caller who relies on that tomorrow should not have to rediscover this.
 *
 * ------------------------------------------------------------------------------------------------
 * **THE CENSUS IS OVER THE CALLERS, NOT OVER A LIST**, because a list of the three that exist today
 * is short by the fourth somebody adds. Every `<x-ss.switch` in `resources/views/` that passes a
 * `class` is rendered and its class checked, so a new caller is covered the moment it is written.
 *
 * A UNIT TEST, with no database: it renders Blade and reads the string.
 */
final class SwitchComponentForwardsItsClassTest extends TestCase
{
    use StripsSourceComments;

    private const COMPONENT = 'resources/views/components/ss/switch.blade.php';

    /** @return list<array{0: string, 1: string}> [view, class] for every caller that passes one */
    private function callersPassingAClass(): array
    {
        $root = dirname(__DIR__, 3);
        $found = [];

        foreach ($this->bladeFiles($root . '/resources/views') as $path) {
            /*
             * COMMENTS STRIPPED LOCALLY, NOT THROUGH `StripsSourceComments`. That helper asserts
             * that stripping did not remove the WHOLE file, which is the right premise for a census
             * of ONE named file and the wrong one for a walk of the tree:
             * `front_end/hooks/cart_sidebar.blade.php` is entirely a comment, so the walk failed on
             * a file that has no switch in it at all. Measured, not guessed.
             */
            $source = (string) preg_replace('/\{\{--.*?--\}\}/s', '', (string) file_get_contents($path));

            if (! str_contains($source, '<x-ss.switch')) {
                continue;
            }

            /* Each call site's own text, so a `class` belonging to a neighbouring element is not
               attributed to the switch. */
            foreach ($this->matchAll('/<x-ss\.switch\b(.*?)\/>/s', $source) as $call) {
                if (preg_match('/\bclass="([^"]+)"/', $call, $m)) {
                    $found[] = [ltrim(str_replace($root, '', $path), '/'), $m[1]];
                }
            }
        }

        return $found;
    }

    /** @return list<string> */
    private function bladeFiles(string $dir): array
    {
        $out = [];

        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir));

        foreach ($it as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.blade.php')) {
                $out[] = $file->getPathname();
            }
        }

        sort($out);

        return $out;
    }

    /** @return list<string> */
    private function matchAll(string $pattern, string $subject): array
    {
        preg_match_all($pattern, $subject, $m);

        return $m[1] ?? [];
    }

    /* --------------------------------------------------------------------------------------- */

    public function test_the_component_merges_the_class_rather_than_emitting_a_second_one(): void
    {
        $rendered = Blade::render(
            '<x-ss.switch name="demo" label="Demo" class="caller-hook" data-x="1" />'
        );

        $this->assertSame(1, preg_match('/<input\b[^>]*>/', $rendered, $tag),
            'the component rendered no input at all');

        $input = $tag[0];

        /* THE DEFECT, stated as the thing a parser does: two `class` attributes on one tag and the
           second is discarded. Counting them is the assertion, because a rendered string that
           CONTAINS the caller's class can still be a tag whose class is only the component's. */
        $this->assertSame(1, preg_match_all('/\bclass="/', $input), sprintf(
            "the input carries more than one `class` attribute, so an HTML parser keeps the FIRST "
            . "and the caller's class never reaches the DOM.\nRendered: %s", $input));

        $this->assertMatchesRegularExpression('/\bclass="[^"]*\bss-switch__input\b[^"]*"/', $input,
            'the component dropped its own class while merging the caller\'s');
        $this->assertMatchesRegularExpression('/\bclass="[^"]*\bcaller-hook\b[^"]*"/', $input,
            'the caller\'s class is not on the rendered input, so a `.caller-hook` selector — which '
            . 'is what callers pass a class FOR — matches nothing');

        /* And the rest of the bag still arrives, which is what it arrived by before. */
        $this->assertStringContainsString('data-x="1"', $input);
    }

    public function test_a_switch_with_no_class_still_carries_the_components_own(): void
    {
        $rendered = Blade::render('<x-ss.switch name="demo" label="Demo" />');

        $this->assertSame(1, preg_match('/<input\b[^>]*>/', $rendered, $tag));
        $this->assertSame(1, preg_match_all('/\bclass="/', $tag[0]));
        $this->assertStringContainsString('ss-switch__input', $tag[0]);
    }

    public function test_every_caller_that_passes_a_class_really_gets_it(): void
    {
        $callers = $this->callersPassingAClass();

        $this->assertNotSame([], $callers,
            'premise: no `<x-ss.switch>` call site passes a class, so this census is vacuous. '
            . 'Either the scan stopped matching or every caller stopped passing one.');

        $missing = [];

        foreach ($callers as [$view, $class]) {
            foreach (preg_split('/\s+/', trim($class)) as $one) {
                if ($one === '') {
                    continue;
                }

                $rendered = Blade::render(
                    '<x-ss.switch name="demo" label="Demo" class="' . $one . '" />'
                );

                /*
                 * THE TAG'S ONE `class` ATTRIBUTE MUST CONTAIN IT -- not "the tag contains the
                 * string somewhere". MEASURED while mutation-checking this file: with the component
                 * reverted to a hardcoded class beside `{{ $attributes }}`, a pattern of
                 * `<input\b[^>]*class="[^"]*caller-hook` still MATCHED, because `[^>]*` walks
                 * straight past the first `class` attribute to the second one the parser discards.
                 * So this case was green against the very defect it exists for. Same question as
                 * `test_the_component_merges_the_class_...`, asked per caller.
                 */
                $ok = preg_match('/<input\b[^>]*>/', $rendered, $tag) === 1
                    && preg_match_all('/\bclass="/', $tag[0]) === 1
                    && preg_match('/\bclass="[^"]*\b' . preg_quote($one, '/') . '\b[^"]*"/', $tag[0]) === 1;

                if (! $ok) {
                    $missing[] = "{$view}: .{$one}"
                        . (isset($tag[0]) ? '  [' . $tag[0] . ']' : '  [no input rendered]');
                }
            }
        }

        $this->assertSame([], $missing, sprintf(
            "these `<x-ss.switch>` callers pass a class that does not reach the rendered input, so "
            . "every selector written against it matches nothing:\n  %s",
            implode("\n  ", $missing)));
    }

    /**
     * AND THE COMPONENT USES THE IDIOM, not a hand-rolled concatenation.
     *
     * `$attributes->merge()` is the one spelling that also keeps working when a caller passes
     * `class` AND the component gains a second default class later. A string built by hand would
     * satisfy the cases above today and break the next time this file is edited.
     */
    public function test_the_component_uses_the_attribute_bags_own_merge(): void
    {
        $source = $this->sourceWithoutComments(self::COMPONENT);

        $this->assertMatchesRegularExpression(
            "~\\\$attributes->merge\(\[\s*'class'\s*=>\s*'ss-switch__input'~",
            $source,
            'the switch component no longer merges its class through the attribute bag. Rendering '
            . '`{{ $attributes }}` beside a hardcoded `class="..."` emits TWO class attributes and '
            . 'the caller\'s is the one a parser discards — measured in a browser: '
            . '`.whatsapp-notification` matched 0 elements and that toggle was inert.');
    }
}
