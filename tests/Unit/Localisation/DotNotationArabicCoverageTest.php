<?php

namespace Tests\Unit\Localisation;

use PHPUnit\Framework\TestCase;

/**
 * GAP-1427. Every dot-notation translation key declared in English has an Arabic row.
 * ==================================================================================
 *
 * THIS IS THE OTHER TRANSLATION MECHANISM, AND THE QUESTION `GAP-642` ASKS CANNOT SEE IT.
 * `FirstPartyKeysAreDeclaredInBothFilesTest` asks which `__()` keys are in NEITHER `en.json` nor
 * `ar.json`. A key that IS declared in `resources/lang/en/<file>.php` and has no row in
 * `resources/lang/ar/<file>.php` answers that question with "declared", so it is invisible there --
 * and invisible to `ArabicUiCoverageTest` and `ArabicInventoryRatchetTest` too, both of which read
 * the JSON corpus. All three read clean over it.
 *
 * WHAT IT COST. Measured 2026-12-17 before the fix: `resources/lang/en/` declared **425** keys and
 * `resources/lang/ar/` **309**. Nine of the ten files were complete -- `auth`, `business_type`,
 * `iam`, `kyc`, `myfatoorah`, `pagination`, `passwords`, `support_team`, `validation` -- and the
 * whole 116-key gap was `installer_messages.php`: 129 English keys against 13 Arabic, so 118 had no
 * Arabic row, and TWO Arabic rows existed that English did not declare (`environment.title`,
 * `environment.save`, from an older release of the installer package). That is why the 116 total
 * and the 118 missing differed by two, and it is the reason this file asserts BOTH directions: a
 * census that only hunts for absence would have reported 118 and left the orphans in place.
 *
 * It is not a one-time setup screen. `XSS::handle()` redirects a `super admin` to
 * `redirect()->route('LaravelUpdater::welcome')` whenever a migration is pending, so the UPDATE
 * wizard is a reachable operator surface. Of the 129 keys, **56** are printed by a first-party view
 * outside a Blade comment and 59 are referenced only inside one -- the commented-out guided-wizard
 * blocks -- which is why this file completes the whole set rather than only the live half: a later
 * uncommenting would otherwise re-introduce English silently.
 *
 * WHY A DECLARED IDENTICAL-VALUE SET IS THE LOAD-BEARING PART. Presence alone is satisfied by
 * copying the English file over the Arabic one, which is the cheapest way to green a coverage gate
 * and the one that leaves the product exactly as broken. So every Arabic value that EQUALS its
 * English value must be named here with a reason, and the set is asserted in both directions: a new
 * identical value fails, and a declared one that has since been translated fails too, so the list
 * cannot outlive its reason. Every member is a literal that a translation would BREAK -- a value
 * written into `.env`, or a brand.
 *
 * @see \Tests\Unit\Localisation\FirstPartyKeysAreDeclaredInBothFilesTest the JSON half (GAP-642)
 */
final class DotNotationArabicCoverageTest extends TestCase
{
    /**
     * Arabic values that are deliberately byte-identical to the English, and why each one is.
     *
     * Each is a literal rather than prose. Translating one would not localise a screen; it would
     * write Arabic into a configuration file or rename a product.
     *
     * @var array<string, string>
     */
    private const IDENTICAL_ON_PURPOSE = [
        'installer_messages.environment.wizard.form.app_debug_label_true' => 'the literal written to APP_DEBUG',
        'installer_messages.environment.wizard.form.app_debug_label_false' => 'the literal written to APP_DEBUG',
        'installer_messages.environment.wizard.form.app_log_level_label_debug' => 'a LOG_LEVEL value',
        'installer_messages.environment.wizard.form.app_log_level_label_info' => 'a LOG_LEVEL value',
        'installer_messages.environment.wizard.form.app_log_level_label_notice' => 'a LOG_LEVEL value',
        'installer_messages.environment.wizard.form.app_log_level_label_warning' => 'a LOG_LEVEL value',
        'installer_messages.environment.wizard.form.app_log_level_label_error' => 'a LOG_LEVEL value',
        'installer_messages.environment.wizard.form.app_log_level_label_critical' => 'a LOG_LEVEL value',
        'installer_messages.environment.wizard.form.app_log_level_label_alert' => 'a LOG_LEVEL value',
        'installer_messages.environment.wizard.form.app_log_level_label_emergency' => 'a LOG_LEVEL value',
        'installer_messages.environment.wizard.form.db_connection_label_mysql' => 'a DB_CONNECTION value',
        'installer_messages.environment.wizard.form.db_connection_label_sqlite' => 'a DB_CONNECTION value',
        'installer_messages.environment.wizard.form.db_connection_label_pgsql' => 'a DB_CONNECTION value',
        'installer_messages.environment.wizard.form.db_connection_label_sqlsrv' => 'a DB_CONNECTION value',
        'installer_messages.environment.wizard.form.app_tabs.pusher_label' => 'a brand name',
    ];

    /** Values whose markup must survive translation, as `key => the fragment that must still be there`. */
    private const MARKUP_THAT_MUST_SURVIVE = [
        'installer_messages.environment.menu.desc' => '<code>.env</code>',
        'installer_messages.environment.wizard.title' => '<code>.env</code>',
        'installer_messages.environment.wizard.form.app_tabs.broadcasting_title' => '&amp;',
        'installer_messages.final.migration' => '&amp;',
    ];

    /* The repository root, computed from this file rather than from `base_path()`: this extends
       PHPUnit's own TestCase, so no application container is booted and the helper would fatal. */
    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /** @return array<string, string> dotted `file.path.to.key` => value */
    private function keys(string $locale): array
    {
        $dir = $this->root() . '/resources/lang/' . $locale;
        $out = [];

        foreach (glob($dir . '/*.php') ?: [] as $path) {
            $file = basename($path, '.php');
            $loaded = require $path;

            if (! is_array($loaded)) {
                continue;
            }

            foreach ($this->flatten($loaded, $file) as $key => $value) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /**
     * @param  array<mixed>  $array
     * @return array<string, string>
     */
    private function flatten(array $array, string $prefix): array
    {
        $out = [];

        foreach ($array as $k => $v) {
            $key = $prefix . '.' . $k;

            if (is_array($v)) {
                $out += $this->flatten($v, $key);

                continue;
            }

            $out[$key] = (string) $v;
        }

        return $out;
    }

    public function test_premise_both_locales_yield_a_substantial_key_set(): void
    {
        $en = $this->keys('en');
        $ar = $this->keys('ar');

        /* THE POPULATION, asserted rather than assumed. With an empty glob or a `require` that
           stopped returning an array, both sets are empty, every comparison below is satisfied by
           two empty arrays, and the file reports perfect coverage of nothing. */
        $this->assertGreaterThan(400, count($en),
            'resources/lang/en yielded almost no keys, so every assertion in this file is vacuous');
        $this->assertGreaterThan(400, count($ar),
            'resources/lang/ar yielded almost no keys, so every assertion in this file is vacuous');

        /* The file this row is about, by name, so a rename moves the census rather than emptying
           it. 129 keys when GAP-1427 closed; a floor, not an equality, because adding an installer
           string is ordinary work and should not edit this test. */
        $installer = array_filter(
            array_keys($en),
            static fn ($k) => str_starts_with($k, 'installer_messages.')
        );
        $this->assertGreaterThanOrEqual(129, count($installer),
            'installer_messages.php has shrunk below the 129 keys GAP-1427 completed; if that is '
            . 'deliberate, re-measure this floor, and if it is not, a translation surface has gone');
    }

    public function test_every_english_dot_key_has_an_arabic_row(): void
    {
        $en = $this->keys('en');
        $ar = $this->keys('ar');

        $missing = array_keys(array_diff_key($en, $ar));
        sort($missing);

        $this->assertSame([], $missing,
            "These keys are declared in resources/lang/en and have NO row in resources/lang/ar:\n  "
            . implode("\n  ", $missing)
            . "\n\nA missing row does not throw and does not log: `trans()` returns the ENGLISH "
            . 'value, so the screen renders in English under an Arabic locale and still answers '
            . 'HTTP 200. Add the Arabic row. Do NOT copy the English value across to satisfy this '
            . 'assertion -- the identical-value case below exists to catch exactly that, and a '
            . 'literal that must not be translated belongs in IDENTICAL_ON_PURPOSE with its reason.');
    }

    public function test_no_arabic_row_exists_that_english_does_not_declare(): void
    {
        $en = $this->keys('en');
        $ar = $this->keys('ar');

        $orphans = array_keys(array_diff_key($ar, $en));
        sort($orphans);

        $this->assertSame([], $orphans,
            "These keys have an Arabic row and are NOT declared in resources/lang/en:\n  "
            . implode("\n  ", $orphans)
            . "\n\nNothing reads them, so they are dead weight that makes the two files look closer "
            . 'in size than they are -- which is how GAP-1427 measured a 116-key gap against 118 '
            . 'genuinely missing keys. Two such rows survived a package upgrade here '
            . '(`environment.title`, `environment.save`). Delete the row, or add the English one if '
            . 'the surface is real.');
    }

    public function test_an_arabic_value_identical_to_its_english_is_declared_with_a_reason(): void
    {
        $en = $this->keys('en');
        $ar = $this->keys('ar');

        $identical = [];

        foreach ($ar as $key => $value) {
            if (isset($en[$key]) && $en[$key] === $value) {
                $identical[] = $key;
            }
        }

        sort($identical);
        $declared = array_keys(self::IDENTICAL_ON_PURPOSE);
        sort($declared);

        /* BOTH DIRECTIONS. An undeclared identical value is a copy-paste wearing a translation's
           costume; a declared one that has since been translated is a licence outliving its reason,
           and leaving it behind is how an exemption list stops meaning anything. */
        $this->assertSame($declared, $identical,
            "The set of Arabic values byte-identical to their English has changed.\n"
            . '  declared: ' . implode(', ', array_diff($declared, $identical)) . " (no longer identical)\n"
            . '  found:    ' . implode(', ', array_diff($identical, $declared)) . " (not declared)\n\n"
            . 'A NEW one is almost always an untranslated string that presence alone cannot catch. '
            . 'If it is genuinely a literal -- a value written into `.env`, a brand, an acronym -- '
            . 'add it to IDENTICAL_ON_PURPOSE with the reason in one phrase. A DECLARED one that is '
            . 'no longer identical means somebody translated a literal: check it did not just break '
            . 'a configuration value, then delete the entry.');

        foreach (self::IDENTICAL_ON_PURPOSE as $key => $reason) {
            $this->assertNotSame('', trim($reason), "{$key} is declared identical with no reason");
        }
    }

    public function test_markup_inside_a_translated_value_survives_translation(): void
    {
        $ar = $this->keys('ar');
        $en = $this->keys('en');

        foreach (self::MARKUP_THAT_MUST_SURVIVE as $key => $fragment) {
            $this->assertArrayHasKey($key, $en, "{$key} is no longer declared in English");
            $this->assertStringContainsString($fragment, $en[$key],
                "{$key} no longer carries {$fragment} in English, so this expectation is stale");

            $this->assertArrayHasKey($key, $ar, "{$key} has no Arabic row");
            $this->assertStringContainsString($fragment, $ar[$key],
                "The Arabic value for {$key} has lost {$fragment}. These values are echoed into a "
                . 'page, so a `<code>` element rewritten as prose loses its formatting and an '
                . '`&amp;` rewritten as a bare `&` either prints as markup or starts an entity that '
                . 'swallows the words after it.');
        }
    }

    /**
     * The dot-notation keys a first-party source really passes to `trans_choice()`.
     *
     * THIS IS A SAFE SET, AND THE FIRST DRAFT OF THIS CASE WAS NOT. It looked for a `|` in the
     * English value, which is a dangerous-spellings match wearing a safe set's costume: FIVE of the
     * six values containing a pipe in this corpus are page titles -- `Step 1 | Server Requirements`
     * and its four siblings -- where the pipe is a visual separator and six plural categories would
     * be nonsense. The test failed on its own fixture, which is how the error was found.
     *
     * A value is a pluralisation when something CHOOSES with it, so the recogniser is the call, not
     * the punctuation. Blade comments are stripped first: `resources/views/` holds commented-out
     * blocks of the guided wizard, and a key named only inside one is not a live call.
     *
     * @return list<string>
     */
    private function pluralisedKeys(): array
    {
        $root = $this->root();
        $keys = [];

        foreach (['app', 'resources/views', 'routes'] as $relative) {
            $dir = $root . '/' . $relative;

            if (! is_dir($dir)) {
                continue;
            }

            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));

            foreach ($it as $file) {
                if (! $file->isFile() || ! in_array($file->getExtension(), ['php'], true)) {
                    continue;
                }

                $src = (string) file_get_contents($file->getPathname());
                $src = (string) preg_replace('~\{\{--.*?--\}\}~s', '', $src);

                if (preg_match_all('~trans_choice\s*\(\s*[\x27"]([A-Za-z0-9_]+\.[A-Za-z0-9_.\-]+)[\x27"]~', $src, $m) === 0) {
                    continue;
                }

                foreach ($m[1] as $key) {
                    $keys[$key] = true;
                }
            }
        }

        return array_values(array_keys($keys));
    }

    public function test_every_pluralised_arabic_value_declares_its_own_ranges(): void
    {
        $ar = $this->keys('ar');
        $en = $this->keys('en');
        $declared = $this->pluralisedKeys();

        /* PREMISE. With a recogniser that stopped matching, the loop below runs zero times and the
           case is green over nothing -- and the key GAP-1427 translated is named so a refactor that
           moves the call says so rather than quietly emptying the census. */
        $this->assertNotSame([], $declared,
            'no first-party source was found calling trans_choice() with a dot-notation key, so '
            . 'this case is measuring nothing');
        $this->assertContains('installer_messages.updater.overview.message', $declared,
            'update/overview.blade.php no longer passes the updater overview message to '
            . 'trans_choice(); if that is deliberate the six-category requirement may not apply to '
            . 'it any more, so read the view before editing this expectation');

        foreach ($declared as $key) {
            if (! isset($en[$key])) {
                continue; // a key from a JSON corpus this file does not own
            }

            $value = $ar[$key] ?? '';

            /* ARABIC HAS SIX PLURAL CATEGORIES AND ENGLISH HAS TWO. Two segments put every count
               above two on `MessageSelector`'s plural-index fallback, so an Arabic value written
               with the English's own shape is wrong for 3, for 11 and for 100 while passing any
               presence check. The repository's convention is the explicit-range form, and
               `ar.json` already carries 25 keys in it. */
            foreach (['{0}', '{1}', '{2}', '[3,10]', '[11,99]', '[100,*]'] as $range) {
                $this->assertStringContainsString($range, $value,
                    "The Arabic value for {$key} does not declare the {$range} range. Arabic has "
                    . 'six plural categories; a two-segment value written from the English falls '
                    . "through to a plural index for every count above two. Follow `ar.json`'s "
                    . 'existing shape: {0} {1} {2} [3,10] [11,99] [100,*].');
            }
        }
    }

    public function test_the_updater_plural_keeps_the_placeholder_the_view_passes(): void
    {
        $ar = $this->keys('ar');
        $key = 'installer_messages.updater.overview.message';

        /* The placeholder the VIEW passes, not the one the English happens to use:
           `update/overview.blade.php` passes `['number' => $numberOfUpdatesPending]`, so a value
           written with `:count` renders the placeholder literally on the page. */
        $view = $this->root() . '/resources/views/vendor/installer/update/overview.blade.php';
        $this->assertFileExists($view);
        $this->assertStringContainsString("'number' =>", (string) file_get_contents($view),
            'the view no longer passes a `number` replacement, so the expectation below is stale');

        $this->assertStringContainsString(':number', $ar[$key] ?? '',
            "The Arabic value for {$key} must keep the `:number` placeholder.");
        $this->assertStringNotContainsString(':count', $ar[$key] ?? '',
            "The Arabic value for {$key} uses `:count`, which this view does not pass.");
    }
}
