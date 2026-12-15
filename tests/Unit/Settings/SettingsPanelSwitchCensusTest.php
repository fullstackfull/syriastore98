<?php

namespace Tests\Unit\Settings;

use App\Support\Settings\PanelSwitchAuthority;
use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * GAP-289 — A SETTINGS PANEL MAY NOT DRAW A CONTROL ON ITS OWN READING OF WHO THE PRINCIPAL IS.
 * =================================================================================================
 *
 * THE ROW ASKED FOR A CENSUS RATHER THAN THREE FIXES, in these words: *"the general shape is a
 * `$request->all()` write loop paired with a conditionally-rendered control -- census it across the
 * settings handlers rather than fixing the three found."*  This is that census, and it is built the
 * way `CLAUDE.md` section 3 says to build one: **the SAFE set is enumerated, not the dangerous one.**
 *
 * SAFE here is one thing only: a form control whose enclosing conditions, as far as they mention the
 * PRINCIPAL at all, mention them only through `App\Support\Settings\PanelSwitchAuthority`. Anything
 * else that asks who the viewer is -- `auth()->user()->type`, `Auth::user()`, `isAbleTo`,
 * `creatorId`, a `$user` variable -- is a second definition of a question the handler also answers,
 * and is a FAILURE by default. A list of dangerous spellings would have been short by exactly one:
 * the two panels this slice repaired were found through the `P02-I4` residual rather than by any
 * census, and `auth()->user()->type == 'admin'` and `== 'super admin'` were two of the spellings.
 *
 * WHAT A DATA CONDITION IS, AND WHY IT IS NOT THIS TEST'S BUSINESS. Four further panels render a
 * control under a condition -- `currency_setting` (the row's own currency code), `email_fields`
 * (the chosen provider's preset), `refund_setting` (whether the policy has been confirmed) and
 * `AppSetting/index` plus `mobile_content` (the plan's domain features, the mobile build flag).
 * None asks who is looking, so none can disagree with a handler about a principal. Two of them are
 * also the pattern worth copying and are asserted as such below: they post a HIDDEN COMPANION
 * (`<input type="hidden" name="x" value="0">`) immediately before the switch, so an unchecked box
 * still posts and the handler needs no default at all. `email_fields` solves it a third way, with
 * `readonly` rather than `disabled`, and says so in its own comment.
 *
 * THE CENSUS RUNS OVER CODE, NOT PROSE. `sourceWithoutComments()` -- this file would otherwise
 * satisfy itself out of the paragraph above, which spells out all three dangerous forms.
 */
class SettingsPanelSwitchCensusTest extends TestCase
{
    use StripsSourceComments;

    /** Every settings panel view, by directory. Asserted non-empty, so a moved folder cannot empty the census. */
    private const PANEL_GLOBS = [
        'resources/views/setting/*.blade.php',
        'resources/views/AppSetting/*.blade.php',
    ];

    /**
     * The spellings that ask who the viewer is. Used only to RECOGNISE a principal condition, never
     * to decide whether one is safe -- that decision is the authority call, below.
     */
    private const ASKS_THE_PRINCIPAL = '/\bauth\s*\(|\bAuth::|isAbleTo|creatorId|\buser\(\)|->type\b|\$user\b|current_store/i';

    /** A condition is safe when the only thing it asks the principal through is this. */
    private const THE_AUTHORITY = '/PanelSwitchAuthority|\$ssShows\s*\(/';

    /** @return list<string> relative paths */
    private function panelViews(): array
    {
        $root = dirname(__DIR__, 3);
        $out = [];

        foreach (self::PANEL_GLOBS as $glob) {
            foreach (glob($root . '/' . $glob) ?: [] as $path) {
                $out[] = ltrim(str_replace($root, '', $path), '/');
            }
        }

        sort($out);

        return $out;
    }

    /**
     * Every form control in the file, with the stack of `@if` / `@unless` conditions enclosing it.
     *
     * @return list<array{name: string, conditions: list<string>, file: string}>
     */
    private function controlsWithConditions(string $relativePath): array
    {
        $src = $this->sourceWithoutComments($relativePath);

        $out = [];
        $stack = [];

        $token = '/@if\s*\(|@unless\s*\(|@endif\b|@endunless\b|<x-ss\.switch\b|<input\b|Form::checkbox\s*\(|Form::radio\s*\(/';

        preg_match_all($token, $src, $matches, PREG_OFFSET_CAPTURE);

        foreach ($matches[0] as [$text, $offset]) {
            if (str_starts_with($text, '@if') || str_starts_with($text, '@unless')) {
                $stack[] = $this->conditionAt($src, $offset + strlen($text) - 1);
                continue;
            }

            if ($text === '@endif' || $text === '@endunless') {
                array_pop($stack);
                continue;
            }

            if ($stack === []) {
                continue;
            }

            $out[] = [
                'name' => $this->controlNameAt($src, $offset),
                'conditions' => $stack,
                'file' => $relativePath,
            ];
        }

        return $out;
    }

    /** The text inside the parentheses that start at $openParen. */
    private function conditionAt(string $src, int $openParen): string
    {
        $depth = 0;
        $length = strlen($src);

        for ($i = $openParen; $i < $length; $i++) {
            if ($src[$i] === '(') {
                $depth++;
            } elseif ($src[$i] === ')') {
                $depth--;
                if ($depth === 0) {
                    return trim(substr($src, $openParen + 1, $i - $openParen - 1));
                }
            }
        }

        return '';
    }

    private function controlNameAt(string $src, int $offset): string
    {
        $window = substr($src, $offset, 400);

        if (preg_match('/name=["\']([^"\']+)["\']/', $window, $m) === 1) {
            return rtrim($m[1], '[]');
        }

        if (preg_match('/Form::(?:checkbox|radio)\s*\(\s*[\'"]([^\'"]+)[\'"]/', $window, $m) === 1) {
            return rtrim($m[1], '[]');
        }

        return '(unnamed)';
    }

    // ------------------------------------------------------------------ premises

    public function test_premise_the_census_reads_a_real_population(): void
    {
        $views = $this->panelViews();

        $this->assertGreaterThanOrEqual(30, count($views), 'the settings panels moved; this census would otherwise be measuring nothing');
        $this->assertContains('resources/views/setting/brand_setting.blade.php', $views);
        $this->assertContains('resources/views/setting/stock_setting.blade.php', $views);
    }

    public function test_premise_the_walk_finds_conditioned_controls_in_the_two_repaired_panels(): void
    {
        foreach (['resources/views/setting/brand_setting.blade.php' => 5, 'resources/views/setting/stock_setting.blade.php' => 3] as $view => $atLeast) {
            $this->assertGreaterThanOrEqual(
                $atLeast,
                count($this->controlsWithConditions($view)),
                $view . ': the condition walk found fewer controls than the panel declares, so a pass here would be vacuous'
            );
        }
    }

    // ------------------------------------------------------------------ the census

    public function test_no_settings_panel_decides_for_itself_who_the_principal_is(): void
    {
        $offenders = [];

        foreach ($this->panelViews() as $view) {
            foreach ($this->controlsWithConditions($view) as $control) {
                foreach ($control['conditions'] as $condition) {
                    if (preg_match(self::ASKS_THE_PRINCIPAL, $condition) !== 1) {
                        continue;
                    }

                    if (preg_match(self::THE_AUTHORITY, $condition) === 1) {
                        continue;
                    }

                    $offenders[] = sprintf('%s: control `%s` under `%s`', $control['file'], $control['name'], $condition);
                }
            }
        }

        $this->assertSame(
            [],
            $offenders,
            "A settings panel draws a form control on its own reading of the principal.\n"
            . "Either the handler writes a name this principal was never shown (GAP-289's defect) or it refuses one they were.\n"
            . "Declare the field in App\\Support\\Settings\\PanelSwitchAuthority and ask it from both sides:\n  "
            . implode("\n  ", $offenders)
        );
    }

    public function test_every_field_the_authority_declares_is_drawn_through_the_authority(): void
    {
        $views = [
            PanelSwitchAuthority::BRAND => 'resources/views/setting/brand_setting.blade.php',
            PanelSwitchAuthority::STOCK => 'resources/views/setting/stock_setting.blade.php',
        ];

        $this->assertSame(
            PanelSwitchAuthority::panels(),
            array_keys($views),
            'the authority speaks for a panel this census cannot find a view for'
        );

        foreach ($views as $panel => $view) {
            $controls = $this->controlsWithConditions($view);
            $source = $this->sourceWithoutComments($view);

            /*
             * A field drawn to EVERY saver needs no condition, so requiring one of all of them would be wrong -- it would push
             * `SITE_RTL` behind a gate it does not have. What is asserted of those three is only that the panel still draws them,
             * and the census above is what keeps them out from behind a principal condition.
             */
            foreach (PanelSwitchAuthority::fields($panel) as $field) {
                $this->assertMatchesRegularExpression(
                    '/name=["\']' . preg_quote($field, '/') . '(?:\[\])?["\']/',
                    $source,
                    $view . ': the authority declares `' . $field . '` and the panel draws no control of that name at all'
                );
            }

            foreach (PanelSwitchAuthority::restrictedFields($panel) as $field) {
                $drawn = array_values(array_filter($controls, fn (array $c): bool => $c['name'] === $field));

                $this->assertNotSame([], $drawn, $view . ': `' . $field . '` is drawn to only part of this panel\'s savers and sits under no condition at all');

                foreach ($drawn as $control) {
                    $asked = false;
                    foreach ($control['conditions'] as $condition) {
                        if (preg_match('/[\'"]' . preg_quote($field, '/') . '[\'"]/', $condition) === 1
                            && preg_match(self::THE_AUTHORITY, $condition) === 1) {
                            $asked = true;
                        }
                    }

                    $this->assertTrue(
                        $asked,
                        $view . ': `' . $field . '` is declared by the authority but is not drawn under an authority condition naming it, '
                        . 'so the view and the handler can disagree about this field again'
                    );
                }
            }

            $this->assertStringContainsString(
                'PanelSwitchAuthority::' . strtoupper(str_replace('_setting', '', $panel)),
                $source,
                $view . ': the panel constant is what ties the view to the handler; a literal panel name would drift'
            );
        }
    }

    public function test_the_handler_no_longer_defaults_a_declared_switch_on_its_own(): void
    {
        $handler = $this->sourceWithoutComments('app/Http/Controllers/SettingController.php');

        foreach (PanelSwitchAuthority::panels() as $panel) {
            foreach (PanelSwitchAuthority::fields($panel) as $field) {
                $this->assertDoesNotMatchRegularExpression(
                    '/\$request->has\(\s*[\'"]' . preg_quote($field, '/') . '[\'"]\s*\)\s*\?/',
                    $handler,
                    'SettingController still carries its own absent-means-default ternary for `' . $field
                    . '`, which is the second definition GAP-289 removed'
                );
            }
        }
    }

    // ------------------------------------------------------- the pattern worth copying, pinned

    /**
     * THE ONE REMAINING CONDITION THIS CENSUS LETS THROUGH, PINNED RATHER THAN LEFT SILENT.
     *
     * `AppSetting/index` draws the store-link radios only when the PLAN carries a domain feature. `$plan` is not the principal, so
     * the census above does not and should not fail on it -- but the hazard is the same shape: a control the screen did not draw and
     * a handler that writes every posted name. It is covered, by a different and older mechanism:
     * `AppSettingController::ThemeSettings()` feeds the request through `StoreSettingsAccess::domainRoutingNeutralised()`, which
     * derives the STORED routing state and refuses a post that tries to change it. A silent pass here would read exactly like a
     * surface nobody had looked at, so this asserts the coverage instead of assuming it.
     */
    public function test_the_plan_conditioned_routing_control_is_covered_by_the_older_mechanism(): void
    {
        $handler = $this->sourceWithoutComments('app/Http/Controllers/AppSettingController.php');

        $this->assertStringContainsString(
            'domainRoutingNeutralised',
            $handler,
            'AppSettingController no longer neutralises the domain-routing names, so a plan-conditioned control it never drew '
            . 'is writable again -- GAP-289\'s shape on a surface App\Support\Settings\PanelSwitchAuthority does not cover'
        );

        $this->assertStringContainsString(
            'enable_domain',
            implode(' ', \App\Services\StoreSettingsAccess::DOMAIN_ROUTING),
            'the five routing names are what that mechanism is keyed on'
        );
    }

    public function test_the_two_panels_that_solve_this_with_a_hidden_companion_still_do(): void
    {
        foreach ([
            'resources/views/setting/refund_setting.blade.php' => 'shipping_policy_confirmed',
            'resources/views/setting/currency_setting.blade.php' => 'is_active',
        ] as $view => $name) {
            $source = $this->sourceWithoutComments($view);

            $this->assertMatchesRegularExpression(
                '/<input\s+type="hidden"\s+name="' . preg_quote($name, '/') . '"/',
                $source,
                $view . ': this panel needs no default because an unchecked switch still posts; losing the hidden companion '
                . 'reintroduces GAP-289\'s shape on a surface the authority does not cover'
            );
        }
    }
}
