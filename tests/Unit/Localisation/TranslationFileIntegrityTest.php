<?php

namespace Tests\Unit\Localisation;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The two shipped translation files are well-formed and carry no duplicate keys.
 * =============================================================================================
 *
 * WHY THIS EXISTS, AND IT IS NOT THE REASON IT LOOKS LIKE. Ledger finding F2 recorded that
 * `resources/lang/ar.json` held **17 duplicated keys** (2,874 raw keys, 2,857 distinct) and was
 * deliberately left alone: `json_decode` keeps the LAST occurrence, so behaviour was
 * well-defined, and de-duplicating rewrites a translation file nobody asked to have rewritten.
 *
 * THEY ARE GONE NOW, AND NOT ON PURPOSE. Several Phase 02 increments added keys to these files
 * by decoding and re-encoding them, and a round-trip through an associative array silently drops
 * a duplicate. That is a file rewrite F2 said should be an owner decision, and it happened as a
 * side effect of adding a string -- so it is stated in the ledger rather than discovered later.
 *
 * MEASURED, because "behaviour-preserving" is a claim and not an argument. Every key duplicated
 * on `main` was compared to the value this branch now resolves for it:
 *
 *     duplicated keys on main : 17
 *     effective values changed: 0
 *     keys present on main and absent now: 0
 *
 * Zero, because a re-encode keeps the same occurrence `json_decode` already kept. So the 17 dead
 * lines went and every effective string is byte-identical to `main`.
 *
 * WHAT THIS TEST IS FOR GOING FORWARD. Not the history above -- the next one. A duplicate
 * reintroduced by a merge or a hand edit is invisible: the file parses, the application works,
 * and the earlier of the two translations is simply never used, which is indistinguishable from
 * a missing translation when somebody later tries to fix the string they can see in the file.
 * This fails instead.
 *
 * A UNIT TEST, with no framework boot: it reads two files and parses them, so it needs neither a
 * database nor the container.
 */
class TranslationFileIntegrityTest extends TestCase
{
    /**
     * ALL SIXTEEN SHIPPED LOCALES, not the two this provider named until 2026-12-02.
     *
     * The three scans it drives -- valid JSON, no duplicate keys, no bare `..` -- are facts about
     * a translation FILE and say nothing about which language it holds, so running them on `ar`
     * and `en` alone left fourteen files unmeasured for no reason. A broken `it.json` throws in
     * Laravel's JSON loader exactly as a broken `ar.json` does, and every string on every Italian
     * screen then falls back to its key.
     *
     * MEASURED BEFORE EXTENDING IT, because "it should pass" is a guess: all sixteen files parse,
     * all sixteen have 0 duplicate keys, and all sixteen have 0 bare double dots. The fourteen
     * new ones carry 2,817 keys each -- `ar` 5,598 and `en` 5,633 -- so the one-key-per-line
     * premise the duplicate scan asserts holds for every one of them.
     *
     * Read from disk rather than listed, so a seventeenth locale is covered the day it lands
     * instead of the day somebody remembers this provider. `language.json` is excluded by name:
     * it is the locale MENU (code => English name), not a locale.
     *
     * @return array<string, array{0: string}>
     */
    public static function languageFileProvider(): array
    {
        $cases = [];

        foreach ((array) glob(dirname(__DIR__, 3) . '/resources/lang/*.json') as $path) {
            $locale = basename((string) $path, '.json');

            if ($locale === 'language') {
                continue;
            }

            $cases[$locale] = ['resources/lang/' . $locale . '.json'];
        }

        ksort($cases);

        return $cases;
    }

    /**
     * The provider really does find all sixteen, so the three scans it drives are not quietly
     * covering two files again after a rename or a move.
     */
    public function test_the_provider_covers_every_shipped_locale(): void
    {
        $this->assertSame(
            ['ar', 'da', 'de', 'en', 'es', 'fr', 'he', 'it', 'ja', 'nl', 'pl', 'pt', 'pt-br',
                'ru', 'tr', 'zh'],
            array_keys(self::languageFileProvider()),
            'The shipped locale set changed. `resources/lang/language.json` lists the locales the '
            . 'language switcher offers; a file here with no entry there is unreachable, and an '
            . 'entry there with no file here renders every string as its key.');
    }

    private function path(string $relative): string
    {
        return dirname(__DIR__, 3) . '/' . $relative;
    }

    #[DataProvider('languageFileProvider')]
    public function test_the_file_is_valid_json(string $relative): void
    {
        $path = $this->path($relative);

        $this->assertFileExists($path);

        $decoded = json_decode((string) file_get_contents($path), true);

        $this->assertSame(JSON_ERROR_NONE, json_last_error(),
            "{$relative} is not valid JSON: " . json_last_error_msg()
            . ' -- Laravel\'s JSON loader throws on this, so EVERY translated string on EVERY '
            . 'screen falls back to its key.');

        $this->assertIsArray($decoded);
        $this->assertNotEmpty($decoded);
    }

    #[DataProvider('languageFileProvider')]
    public function test_the_file_has_no_duplicate_keys(string $relative): void
    {
        $path = $this->path($relative);
        $raw = (string) file_get_contents($path);

        /*
         * Counted from the TEXT, because the parsed array cannot answer this question -- a
         * duplicate is exactly what parsing destroys. The pattern matches a quoted key at the
         * start of a line followed by a colon, allowing backslash escapes inside it (several
         * keys carry `\"` and `\\`).
         *
         * One-key-per-line is a property of these two files, not of JSON in general: both are
         * written with `indent=4` and one entry per line. A reformat to a single line would make
         * this pattern find nothing, which is why the premise below asserts the count instead of
         * trusting it.
         */
        preg_match_all('/^\s*"((?:[^"\\\\]|\\\\.)*)"\s*:/m', $raw, $matches);

        $rawKeys = $matches[1];
        $parsed = json_decode($raw, true);

        $this->assertIsArray($parsed);

        // PREMISE: the scan found as many keys as the parser did, give or take the duplicates it
        // is looking for. A pattern that matched nothing -- after a reformat, say -- would make
        // the assertion below pass for free, and a scan that passes vacuously is the single most
        // common way a census in this project has missed what it claimed to cover.
        $this->assertGreaterThanOrEqual(count($parsed), count($rawKeys),
            "the duplicate scan of {$relative} found FEWER keys than the parser did, so the "
            . 'pattern no longer matches this file\'s formatting and this test is measuring '
            . 'nothing. Fix the pattern rather than the expectation.');

        $duplicates = array_keys(array_filter(
            array_count_values($rawKeys),
            fn (int $count) => $count > 1
        ));

        $this->assertSame([], $duplicates, sprintf(
            "%s declares %d key(s) more than once: %s\n"
            . "PHP's json_decode keeps the LAST occurrence, so the earlier translation is dead "
            . 'text -- which looks exactly like a missing translation to whoever next tries to '
            . 'correct the string they can see in the file. Keep one entry per key.',
            $relative,
            count($duplicates),
            implode(', ', array_slice($duplicates, 0, 20))
        ));
    }

    /**
     * Every key `ar.json` carries, `en.json` carries too.
     *
     * NOT the other way round, deliberately: English is the source language and `__()` falls back
     * to the key itself, so an English string with no `en.json` entry still renders correctly. An
     * Arabic-only key is the asymmetry that matters -- it means a string was translated and then
     * renamed or removed on the English side, and nothing will ever look it up again.
     */
    public function test_arabic_declares_no_key_english_has_dropped(): void
    {
        $ar = json_decode((string) file_get_contents($this->path('resources/lang/ar.json')), true);
        $en = json_decode((string) file_get_contents($this->path('resources/lang/en.json')), true);

        $this->assertIsArray($ar);
        $this->assertIsArray($en);

        $orphans = array_diff(array_keys($ar), array_keys($en));

        /*
         * NOW ZERO, AND THE CLEANUP WAS AN ADDITION RATHER THAN A SWEEP. This read 31 and said
         * those keys were "not this phase's to delete", because asserting zero would have meant
         * "either a sweep nobody authorised or an immediately-skipped test". That reasoning was
         * right about DELETING and wrong about the only other option: en.json's value for these
         * keys is the key itself, so adding the English sibling is non-destructive, changes what
         * `__()` returns for nobody, and discharges the orphan rather than hiding it.
         *
         * 2026-11-26: the count had risen 31 -> 76 when ten workstream branches merged, and all
         * 76 were MEASURED LIVE before any of them was touched -- every one is reached from a
         * view, a config array, a class constant or a metric map. The integrator's first two
         * censuses both said otherwise and both were too narrow: a literal `__('x')` grep called
         * 18 of them dead (they are reached through variables, e.g. `config/operator_approvals.php`
         * and `WalletEntitlementFigure`), and a whole-string grep still called 3 dead (those are
         * LINE-WRAPPED in their Blade and PHP sources). CLAUDE.md's census rule, twice, on one
         * question.
         *
         * So the expectation is 0 and the previous 31 are discharged too, following this file's
         * own standing instruction: "If a legitimate cleanup lowers it, lower the expectation in
         * the commit that does the cleanup." An earlier draft asserted 97 -- a number nobody had
         * counted, which would have passed while 66 orphans accumulated. A ratchet above the real
         * value is not a ratchet, and 0 is now the real value.
         */
        $this->assertLessThanOrEqual(0, count($orphans), sprintf(
            "ar.json now declares %d key(s) that en.json does not (expected 0).\n"
            . "New ones: a string was translated into Arabic without an English entry, or was "
            . 'renamed on the English side and left behind here. First few: %s',
            count($orphans),
            implode(' | ', array_slice($orphans, 0, 10))
        ));
    }

    /**
     * P4-1 — AN ARABIC VALUE MUST CARRY EVERY PLACEHOLDER ITS ENGLISH KEY DECLARES.
     *
     * Laravel substitutes placeholders in the TRANSLATED line, not in the key. So a translation
     * that drops `:product` is not "the same sentence without a name" -- the name is never
     * substituted at all, and whatever the caller passed is lost.
     *
     * MEASURED, not reasoned. Rendering `__(':product added successfully.', ['product' => 'X'])`
     * under each locale gave:
     *
     *     en   X added successfully.
     *     ar   :تم إضافة المنتج بنجاح
     *
     * -- so every Arabic shopper who added anything to a basket was told that "the product" had
     * been added, with a stray leading colon where the name should have been, on the single most
     * frequent confirmation in the storefront. Two pagination strings had the same shape
     * (`Change :page Page Order`, `Go to page :page`, both rendering the word "page" in place of
     * the number). All three are fixed; this test is what stops a fourth.
     *
     * ONE DECLARED EXCEPTION, by name and with its reason -- a count would hide which. The footer
     * key `© 2025, eCommerce Theme Powered by:workdo.io` has no space after `by`, so `:workdo`
     * READS as a placeholder to this scan and to Laravel, but no caller ever passes a `workdo`
     * replacement: English renders the literal text and the Arabic value spells `by: workdo.io`
     * with the space. Both are correct as they stand; it is vendored boilerplate, not a defect.
     */
    public function test_every_arabic_value_carries_the_placeholders_its_key_declares(): void
    {
        $ar = json_decode((string) file_get_contents($this->path('resources/lang/ar.json')), true);

        $this->assertIsArray($ar);

        $allowed = ['© 2025, eCommerce Theme Powered by:workdo.io'];
        $dropped = [];

        foreach ($ar as $key => $value) {
            if (in_array($key, $allowed, true)) {
                continue;
            }

            preg_match_all('/:([a-zA-Z_][a-zA-Z0-9_]*)/', (string) $key, $inKey);

            if ($inKey[1] === []) {
                continue;
            }

            preg_match_all('/:([a-zA-Z_][a-zA-Z0-9_]*)/', (string) $value, $inValue);

            $missing = array_diff(array_unique($inKey[1]), array_unique($inValue[1]));

            if ($missing !== []) {
                $dropped[] = ':' . implode(', :', $missing) . '  in  "' . $key . '"  ->  "' . $value . '"';
            }
        }

        $this->assertSame([], $dropped, sprintf(
            "%d Arabic value(s) drop a placeholder their English key declares, so the value the "
            . "caller passes is never substituted and the Arabic reader loses it:\n%s",
            count($dropped),
            implode("\n", $dropped)
        ));
    }

    /**
     * The scan above must actually be looking at the Arabic file and at placeholders.
     *
     * Its assertion is `assertSame([], ...)`, which an empty read satisfies just as well as a
     * clean file -- the same way the double-dot scan below needed its own premise test.
     */
    public function test_the_placeholder_scan_reads_the_arabic_file(): void
    {
        $ar = json_decode((string) file_get_contents($this->path('resources/lang/ar.json')), true);

        $this->assertIsArray($ar);
        $this->assertGreaterThan(4000, count($ar), 'The Arabic file read far smaller than it is.');

        $withPlaceholders = 0;

        foreach (array_keys($ar) as $key) {
            if (preg_match('/:[a-zA-Z_]/', (string) $key) === 1) {
                $withPlaceholders++;
            }
        }

        $this->assertGreaterThan(50, $withPlaceholders,
            'Almost no key was seen to declare a placeholder, so the scan above had nothing to check.');
    }

    /**
     * P2.5-PKG-J — a translation must not end in a bare `..`.
     *
     * FOUND BY LOOKING AT A SCREENSHOT, not by a test and not by reading the file. The Arabic
     * confirmation dialog offered `نعم ..` and `لا ..` -- "Yes .." and "No .." -- because those
     * two values shipped with a trailing double dot the English keys do not have. `Yes` and `No`
     * are each used at about 60 first-party call sites plus the vendored modules, so that is two
     * stray dots on every confirmation button, every boolean cell and every yes/no radio in the
     * Arabic admin.
     *
     * WHY THIS RULE AND NOT THE GENERAL ONE. The first version of this test asked the general
     * question -- does the Arabic value end in punctuation its English key lacks -- and found 76
     * values, almost all of them correct: Arabic typography routinely wraps a transliterated brand
     * in quotes or parentheses, so `Braintree` => `" برينتري "` is right, not an artefact.
     * Asserting zero there would have demanded a 76-entry sweep nobody authorised, and pinning the
     * count at 76 would have been the "ratchet set above the real value" the test above warns
     * about. A bare `..` is different: it is not punctuation in any language, so the rule can be
     * absolute and still be true.
     *
     * A proper ellipsis is explicitly allowed. Nine values end in `...`, and all nine translate a
     * key that ends in `...` -- "Loading..." must stay "جارٍ التحميل...".
     */
    public function test_no_translated_value_ends_in_a_bare_double_dot(): void
    {
        $offenders = [];

        foreach (self::languageFileProvider() as [$relative]) {
            $decoded = json_decode((string) file_get_contents($this->path($relative)), true);
            $this->assertIsArray($decoded, $relative . ' is not valid JSON.');

            foreach ($decoded as $key => $value) {
                if (! is_string($value)) {
                    continue;
                }

                // a bare `..` -- two dots and not the third, which would be a real ellipsis
                if (preg_match('/(?<!\.)\.\.$/u', rtrim($value)) !== 1) {
                    continue;
                }
                if (is_string($key) && preg_match('/(?<!\.)\.\.$/u', rtrim($key)) === 1) {
                    continue; // the English key really does end in `..`; the translation matches it
                }

                $offenders[] = sprintf('%s: %s => %s', $relative, (string) $key, $value);
            }
        }

        $this->assertSame([], $offenders, sprintf(
            "%d translated value(s) end in a bare `..` their key does not have:\n  %s\n"
            . 'Two dots are not punctuation in any language -- drop them.',
            count($offenders),
            implode("\n  ", array_slice($offenders, 0, 12))
        ));
    }

    /** Without this the rule above passes the day the file stops being read. */
    public function test_the_double_dot_scan_reads_the_arabic_file(): void
    {
        $ar = json_decode((string) file_get_contents($this->path('resources/lang/ar.json')), true);

        $this->assertIsArray($ar);
        $this->assertGreaterThan(1000, count($ar),
            'ar.json has shrunk to ' . count($ar) . ' keys, so the scan above covers almost nothing.');
        $this->assertSame('نعم', $ar['Yes'] ?? null,
            'The Arabic "Yes" is not the repaired value, so the dialog may read "نعم .." again.');
        $this->assertSame('لا', $ar['No'] ?? null,
            'The Arabic "No" is not the repaired value, so the dialog may read "لا .." again.');
    }

    /**
     * P3-I18N-1 — AN ACTION LABEL MUST NOT CARRY THE TRANSLATION OF A DIFFERENT ACTION.
     * =========================================================================================
     *
     * THE DEFECT THIS WAS BUILT FROM. `it.json` translated `Log Out` as `Iscriviti` -- "Sign up"
     * -- and `ar.json` translated `Logout` as `إغلاق`, which is "Close". Both are the label of a
     * DIFFERENT control, so the word on the control told the user to do something other than what
     * the control does. In the three storefront themes that string is the `aria-label` of an
     * icon-only link, so for an Italian screen-reader user the ONLY name of the sign-out control
     * was "Subscribe".
     *
     * HOW THEY ARE RECOGNISED, AND WHY THIS SHAPE RATHER THAN A WORD LIST. Both defects share one
     * mechanical signature: the locale gives two English keys that mean DIFFERENT actions the same
     * translated string. That is checkable without knowing any of the sixteen languages -- the
     * judgement lives entirely in the English key names, which are the keys of these files. A list
     * of known-bad foreign words would be the "dangerous spellings list wearing a safe-set
     * costume" CLAUDE.md warns about: it is always short by the one nobody thought of, and it
     * cannot be written at all for a language the reader does not speak.
     *
     * MEASURED when this was written: eight cross-group collisions across the sixteen files, of
     * which six were real defects (`it` Log Out=Subscribe, `ar` Logout=Close, `ja` Sign In=
     * Subscribe, `tr` Disable=Enable, `tr` Checkout=Logout, `he` Logout=Checkout) and two are the
     * benign pairs declared below. `tr` Disable=Enable is the worst shape in the set: the same
     * word sat on the dropdown item that disables a module and on the badge that says one is
     * disabled, so a Turkish operator clicking "Etkinleştir" on an enabled module disabled it.
     *
     * NOT A STYLE CHECK. A vague label, a noun where an imperative belongs, or a translation that
     * reads awkwardly is none of this test's business -- only a label that is demonstrably the
     * label of some other action.
     */
    public function test_no_action_label_carries_the_translation_of_a_different_action(): void
    {
        /*
         * Each group is one INTENT. Membership is decided by the English key, so this table can be
         * read and corrected by anybody, in any language. Only the groups listed in $acting below
         * are checked, because a collision between two informational words is not what this is for.
         */
        $groups = [
            'auth_out'  => ['logout', 'log out', 'sign out', 'signout'],
            'auth_in'   => ['login', 'log in', 'sign in', 'signin'],
            'auth_join' => ['register', 'sign up', 'signup', 'subscribe'],
            'destroy'   => ['delete', 'remove', 'destroy', 'erase', 'trash'],
            'create'    => ['create', 'add', 'new', 'upload', 'import'],
            'cancel'    => ['cancel', 'abort', 'revert', 'undo'],
            'confirm'   => ['confirm', 'ok', 'yes', 'agree', 'accept', 'approve'],
            'deny'      => ['no', 'reject', 'decline', 'deny', 'refuse'],
            'save'      => ['save', 'update', 'submit', 'apply', 'store'],
            'close'     => ['close', 'dismiss', 'exit', 'hide', 'back'],
            'money_out' => ['refund', 'refunded', 'payout', 'withdraw', 'withdrawal'],
            'money_in'  => ['pay', 'pay now', 'checkout', 'place order', 'purchase', 'buy'],
            'publish'   => ['publish', 'published', 'activate', 'enable', 'active', 'restore'],
            'unpublish' => ['unpublish', 'deactivate', 'disable', 'inactive', 'suspend', 'block'],
            'edit'      => ['edit', 'modify', 'change', 'rename'],
            'view'      => ['view', 'show', 'preview', 'details'],
            'send'      => ['send', 'resend', 'notify', 'share', 'invite'],
            'resolve'   => ['resolve', 'resolved', 'complete', 'completed', 'finish', 'done'],
            'reset'     => ['reset', 'clear', 'empty', 'flush'],
        ];

        // Confusing any two of these makes a user act against their intention. The groups left
        // out (edit, view, send, create, close, ...) are checked only as the OTHER half of a pair.
        $acting = ['auth_out', 'auth_in', 'auth_join', 'destroy', 'cancel', 'confirm', 'deny',
            'money_out', 'money_in', 'publish', 'unpublish', 'save', 'resolve', 'reset'];

        /*
         * DECLARED BENIGN PAIRS, each by name and with its reason -- a count would hide which, and
         * CLAUDE.md's rule is that an exception is named rather than totalled. Both are the same
         * linguistic fact: these languages use one word where English has two.
         */
        $benign = [
            // A form's Submit button IS a send in Arabic (إرسال) and Turkish (Gönder). Neither
            // language has a separate everyday verb for submitting a form.
            'save|send'       => 'Submit and send are one verb in ar (إرسال) and tr (Gönder).',
            // Resolving an incident closes it. ar renders both with the closing root (إغلاق /
            // مُغلَقة) for Close/Closed and Resolve/Resolved alike, consistently and correctly.
            'close|resolve'   => 'Resolving closes, and ar uses the closing root for both.',
        ];

        $collisions = [];

        foreach ($this->locales() as $locale) {
            if ($locale === 'en') {
                continue; // the keys ARE the English, so every group would collide with itself
            }

            $decoded = json_decode((string) file_get_contents($this->langPath($locale)), true);
            $this->assertIsArray($decoded, $locale . '.json is not valid JSON.');

            $byValue = [];

            foreach ($decoded as $key => $value) {
                if (! is_string($key) || ! is_string($value)) {
                    continue;
                }

                $intents = $this->intentsOf($key, $groups);

                if ($intents === []) {
                    continue;
                }

                $byValue[mb_strtolower(trim($value))][$key] = $intents;
            }

            foreach ($byValue as $keys) {
                if (count($keys) < 2) {
                    continue;
                }

                $present = [];

                foreach ($keys as $key => $intents) {
                    foreach ($intents as $intent) {
                        $present[$intent][] = $key;
                    }
                }

                if (count($present) < 2) {
                    continue;
                }
                if (array_intersect(array_keys($present), $acting) === []) {
                    continue;
                }

                $names = array_keys($present);
                sort($names);

                // allowed only when EVERY pair in this collision is declared benign
                $allPairsBenign = true;

                foreach ($names as $a) {
                    foreach ($names as $b) {
                        if ($a < $b && ! isset($benign[$a . '|' . $b])) {
                            $allPairsBenign = false;
                        }
                    }
                }

                if ($allPairsBenign) {
                    continue;
                }

                $shown = [];

                foreach ($present as $intent => $intentKeys) {
                    $shown[] = $intent . '{' . implode(', ', $intentKeys) . '}';
                }

                $collisions[] = sprintf('%s: "%s" labels %s',
                    $locale,
                    $decoded[array_key_first($keys)],
                    implode(' AND ', $shown));
            }
        }

        sort($collisions);

        $this->assertSame([], $collisions, sprintf(
            "%d locale(s) give two DIFFERENT actions the same label, so the word on the control "
            . "names a different control:\n  %s\n"
            . 'Translate the two actions differently, or -- if the language really has one word '
            . 'for both -- declare the pair in $benign above with its reason.',
            count($collisions),
            implode("\n  ", $collisions)
        ));
    }

    /**
     * The collision scan above must be reading the files and recognising action keys.
     *
     * `assertSame([], ...)` is satisfied just as well by reading nothing, which is this project's
     * most productive way of passing for the wrong reason.
     */
    public function test_the_collision_scan_recognises_action_keys_in_every_locale(): void
    {
        $groups = ['auth_out' => ['logout', 'log out'], 'destroy' => ['delete', 'remove']];
        $seen = [];

        foreach ($this->locales() as $locale) {
            $decoded = json_decode((string) file_get_contents($this->langPath($locale)), true);
            $this->assertIsArray($decoded, $locale . '.json is not valid JSON.');
            $this->assertGreaterThan(1000, count($decoded),
                $locale . '.json read as ' . count($decoded) . ' keys, far smaller than it is.');

            $matched = 0;

            foreach (array_keys($decoded) as $key) {
                if (is_string($key) && $this->intentsOf($key, $groups) !== []) {
                    $matched++;
                }
            }

            $seen[$locale] = $matched;
        }

        $this->assertSame(16, count($seen),
            'Expected all sixteen shipped locale files to be scanned; saw ' . count($seen) . '.');

        foreach ($seen as $locale => $matched) {
            $this->assertGreaterThanOrEqual(3, $matched, sprintf(
                'Only %d action key(s) were recognised in %s.json, so the collision scan had '
                . 'almost nothing to compare. Either the keys were renamed or the matcher broke.',
                $matched, $locale));
        }
    }

    /**
     * P3-I18N-2 — THE REPAIRED ACTION LABELS KEEP THEIR CORRECTED VALUES.
     * =========================================================================================
     *
     * The collision test above cannot catch every one of these. Six of the repairs below were
     * found by it; the rest collided with nothing and were found by asking a different mechanical
     * question -- when a locale translates `Logout`, `Log Out` and `Log out` three different ways,
     * at least two of them are wrong. `nl` said `Uitsluiten` ("exclude") on one and `Uitloggen`
     * ("log out") on another; `ru` said `Выход из строя`, which is the fixed idiom for a piece of
     * equipment BREAKING DOWN. Neither collides with anything, so neither would be caught twice.
     *
     * EACH ROW CARRIES WHAT THE OLD VALUE MEANT IN ENGLISH, so the judgement is inspectable by a
     * reader who speaks none of these languages, and so a future bulk edit that reintroduces one
     * fails with the reason rather than a diff.
     *
     * EVERY KEY HERE IS RENDERED ON A CONTROL THAT ACTS -- measured, not assumed:
     *   ` Log Out`  resources/views/partision/header.blade.php         (merchant admin header)
     *   `Log Out`   resources/views/layouts/navigation.blade.php
     *               themes/{techzonix,greentic,stylique}/.../header.blade.php  (aria-label)
     *   `Log out`   resources/views/front_end/pages/account.blade.php   (shopper account)
     *   `Logout`    resources/views/auth/verify-email.blade.php
     *   `Sign In`   resources/views/front_end/Auth/login.blade.php + 3 theme headers (aria-label)
     *   `Login`     resources/views/auth/login.blade.php (page title), checkout_form, forgot-password
     *   `Pay`       resources/views/DPO/pay.blade.php   (<button type="submit">)
     *   `Disable`   resources/views/module/index.blade.php, resources/views/addon/index.blade.php
     *   `Reject`    resources/views/platform/approvals.blade.php, finance/withdrawals.blade.php,
     *               order/show.blade.php, module/review-detail.blade.php
     *   `Approve`   resources/views/finance/withdrawals.blade.php (approve a merchant WITHDRAWAL),
     *               order/grid.blade.php + order/action.blade.php (one return-approval control,
     *               rendered twice), module/review-detail.blade.php (<option value="approved">)
     *   `Approval`  resources/views/order/show.blade.php -- the <a class="btn btn-success"> that
     *               approves an order, directly beside the `Reject` on the next line. The host's
     *               ONLY `__('Approval')` site, which is why the noun was kept rather than made
     *               an imperative: a key this test cannot prove is single-use must stay correct
     *               for a renderer this test has not seen.
     *   `No`        59 first-party confirm dialogs
     *
     * NOT A COMPLETE AUDIT OF SIXTEEN LANGUAGES, and deliberately not presented as one. Values
     * that are merely awkward, vague or ungrammatical were left alone and recorded instead --
     * `es` "Salvar" for Save, `fr` "Je vais annuler ." for Cancel, the subtitle artefacts on Yes
     * and No (`- Ja, det er jeg.`), `ja` "実行する" ("execute") for Enable. A plausible-looking
     * wrong word is worse than a known gap.
     */
    public function test_the_repaired_action_labels_hold_their_corrected_values(): void
    {
        // locale => [ key => [corrected value, what the SHIPPED value meant in English] ]
        $repaired = [
            'ar' => [
                'Logout'   => ['تسجيل الخروج', '"إغلاق" = "Close" -- ar.json\'s own word for Close'],
                'Checkout' => ['إتمام الشراء', '"الخروج" = "the exit / leaving"'],
                'Proceed to Checkout' => ['المتابعة إلى الدفع', '"إذهب إلى الخروج" = "go to the EXIT"'],
                'Complete Order'      => ['إتمام الطلب', '"النظام الكامل" = "the complete SYSTEM"'],
                ' Return Order'       => ['إرجاع الطلب', '"أمر الإرجاع" = "the return DECREE" -- أمر is an order-as-command'],
                'view order'          => ['عرض الطلب', '"ترتيب الرؤية" = "the ARRANGEMENT of VISION"'],
                'Accept Request'      => ['قبول الطلب', '"إرفاق الطلب" = "ATTACH the request"'],
                'Exit Admin Login'    => ['إنهاء تسجيل الدخول كمسؤول', '"إغلاق إدخال المستخدم" = "close the user DATA ENTRY"'],
                // `INV-002`. NOT A CORRECTED VALUE BUT A SPLIT KEY, and it is here because the
                // failure mode is identical: `Release` is rendered in two places with two
                // meanings -- the platform release-notes column (a software VERSION, for which
                // "الإصدار" is right) and the stock screen's button that FREES reserved units,
                // where it read as "the version". Measured: exactly two `__('Release')` sites in
                // the repository. The stock button now renders this key instead, and the admin
                // app prints the same phrase from its own `release_reservation` entry, so the
                // phone and the browser agree in both languages.
                'Release the units'   => ['إلغاء الحجز', '"الإصدار" = "the VERSION / the issue" -- on a button that frees reserved stock'],
            ],
            'da' => [
                'pay'      => ['betal', '"løn" = "wage / salary"'],
                'Cart'     => ['Kurv', '"Købvogn" is not a Danish word; da.json\'s own Add to Cart says "kurv"'],
            ],
            'de' => [
                'Logout'   => ['Abmelden', '"Aussteigen" = "get out / drop out" (of a vehicle)'],
                'Cart'     => ['Warenkorb', '"Warenwagen" = a rail FREIGHT wagon; de.json\'s own Add to Cart says Warenkorb'],
                'Checkout' => ['Zur Kasse', '"Auszahlung" = "payout / disbursement" -- money in the OTHER direction'],
            ],
            'es' => [
                'Sign In'  => ['Inicia sesión', '"Inicia el proceso" = "start the process"'],
                'Cart'     => ['Carrito', '"Carrito de viaje" = a TRAVEL / luggage trolley'],
                'Checkout' => ['Finalizar compra', '"El registro" = "the record / registry"'],
                // GAP-645. The bare infinitive, which is what this file's OWN paired control
                // says: `Reject` => `Rechazar`. The two render side by side on three of the four
                // sites, so an object on one and none on the other is asymmetric as well as wrong.
                'Approve'  => ['Aprobar', '"Aprobar el proyecto" = "approve the PROJECT" -- an object that exists on none of the four controls, one of which approves a merchant WITHDRAWAL'],
                // GAP-645 again, on a DIFFERENT key the row did not name: order/show.blade.php
                // paints its green approve button with `__('Approval')`, not `__('Approve')`. The
                // NOUN is kept -- the key is a noun and this view is not provably its only
                // renderer -- and es.json's own `Return request approve successfully` already
                // says `Aprobación`.
                'Approval' => ['Aprobación', '"Aplicación de las normas" = "application of the RULES / enforcement of the regulations" -- on the green button that approves an ORDER'],
            ],
            'fr' => [
                'Login'    => ['Connexion', '"Nom de l\' utilisateur" = "user name" -- a FIELD label'],
                'Sign In'  => ['Connexion', '"Vous avez le droit de vous connecter." = "you have the right to log in."'],
                'Pay'      => ['Payer', '"Rémunération" = "remuneration / salary"'],
                'No'       => ['Non', '"Je ne sais pas ." = "I don\'t know."'],
                'pay'      => ['payer', '"le salaire" = "the salary"'],
                'Cart'     => ['Panier', '"Voiture" = "car / automobile"'],
            ],
            'he' => [
                ' Log Out' => ['התנתק', '"תצא מהקבוצה" = "leave the group"'],
                'Log Out'  => ['התנתק', '"תצא מהקבוצה" = "leave the group"'],
                'Log out'  => ['התנתק', '"תצא מהקבוצה." = "leave the group."'],
                'Logout'   => ['התנתק', '"סיום" = "end / completion", and it also labelled Checkout'],
                'Reject'   => ['דחה', '"דחוף" = "urgent" (or the imperative "push!")'],
                'Cart'        => ['עגלה', '"עגלת" is the construct form -- "cart OF", dangling'],
                'Add to Cart' => ['הוסף לסל', '"הוסף למסילה" = "add to the RAILWAY TRACK"'],
                'Add To Cart' => ['הוסף לסל', '"הוסף למסילה" = "add to the RAILWAY TRACK"'],
            ],
            'it' => [
                ' Log Out' => ['Esci', '"Iscriviti" = "sign up / subscribe" -- the opposite action'],
                'Log Out'  => ['Esci', '"Iscriviti" = "sign up / subscribe" -- the opposite action'],
                'Log out'  => ['Esci', '"Iscriviti" = "sign up / subscribe" -- the opposite action'],
                'Refund'   => ['Rimborso', '"Rientro" = "return / re-entry" (of a person)'],
                'pay'      => ['pagare', '"pagano" = "they pay" -- third person plural'],
            ],
            'ja' => [
                'Sign In'  => ['ログイン', '"登録する" = "to register / sign up"'],
                'Pay'      => ['支払う', '"給料" = "salary / wages"'],
                'pay'      => ['支払う', '"報酬" = "reward / remuneration"'],
                'Disable'  => ['無効にする', '"消去する" = "to ERASE / delete" -- on the item that DISABLES a module'],
                'Enable'   => ['有効にする', '"実行する" = "to execute / run"'],
                'Cart'     => ['カート', '"カーット" is a misspelling; ja.json\'s own Shopping Cart spells it カート'],
            ],
            'nl' => [
                ' Log Out' => ['Uitloggen', '"Uitsluiten" = "to exclude / bar"'],
                'Log Out'  => ['Uitloggen', '"Uitsluiten" = "to exclude / bar"'],
                'Log out'  => ['Uitloggen', '"Uitsluiting" = "exclusion"'],
                'pay'      => ['betalen', '"loon" = "wage"'],
                'Cart'     => ['Winkelwagen', '"Koets" = a horse-drawn CARRIAGE'],
            ],
            'pl' => [
                ' Log Out' => ['Wyloguj się', '"Wycofać się" = "to withdraw / retreat"'],
                'Log Out'  => ['Wyloguj się', '"Wycofać się" = "to withdraw / retreat"'],
                'Log out'  => ['Wyloguj się', '"Wycofać się" = "to withdraw / retreat"'],
                'Sign In'  => ['Zaloguj się', '"Wpisz się" = "write yourself in / enrol"'],
            ],
            'pt' => [
                ' Log Out' => ['Sair', '"Desligar" = "switch off / hang up"'],
                'Log Out'  => ['Sair', '"Desligar" = "switch off / hang up"'],
                'Log out'  => ['Sair', '"Desligar" = "switch off / hang up"'],
                'pay'      => ['pagar', '"remuneração" = "remuneration"'],
            ],
            'pt-br' => [
                ' Log Out' => ['Sair', '"Desligar" = "switch off / hang up"'],
                'Log Out'  => ['Sair', '"Desligar" = "switch off / hang up"'],
                'Log out'  => ['Sair', '"Desligar" = "switch off / hang up"'],
                'pay'      => ['pagar', '"remuneração" = "remuneration"'],
            ],
            'ru' => [
                'Logout'   => ['Выход из системы', '"Выход из строя" = "breakdown / out of order"'],
                'Pay'      => ['Оплатить', '"Заработная плата" = "wages / salary"'],
                'Checkout' => ['Оформление заказа', '"Выход" = "exit"'],
                'Proceed to Checkout' => ['Перейти к оформлению заказа', '"Продолжайте к проверке" = "continue to the INSPECTION"'],
            ],
            'tr' => [
                'Disable'  => ['Devre dışı bırak', '"Etkinleştir" = "Enable" -- tr.json\'s OWN value for Enable'],
                'Checkout' => ['Ödeme', '"Çıkış" = "exit", and it is tr.json\'s own (correct) word for Log Out'],
                'Cart'        => ['Sepet', '"Araba" = "car / automobile"'],
                'Add to Cart' => ['Sepete Ekle', '"Arabaya Ekle" = "add to the CAR"'],
                'Add To Cart' => ['Sepete Ekle', '"Arabaya Ekle" = "add to the CAR"'],
                'Add to cart' => ['Sepete ekle', '"Arabaya ekle" = "add to the CAR"'],
                'Proceed to Checkout' => ['Ödemeye geçin', '"Çıkışa geçin" = "proceed to the EXIT"'],
            ],
            'zh' => [
                'Log out'  => ['退出登录', '"登录出" is not a word -- "login out" transliterated'],
                'Checkout' => ['结账', '"检查" = "to inspect / examine" -- the "check" of "checkout"'],
                'Update'   => ['更新', '"更新时间" = "update TIME" -- a timestamp COLUMN HEADER, on 42 submit buttons'],
            ],
        ];

        $wrong = [];

        foreach ($repaired as $locale => $rows) {
            $decoded = json_decode((string) file_get_contents($this->langPath($locale)), true);
            $this->assertIsArray($decoded, $locale . '.json is not valid JSON.');

            foreach ($rows as $key => [$expected, $wasMeaning]) {
                $actual = $decoded[$key] ?? null;

                if ($actual === $expected) {
                    continue;
                }

                $wrong[] = sprintf('%s.json["%s"] is %s, expected "%s". The value this replaced '
                    . 'said: %s',
                    $locale,
                    $key,
                    $actual === null ? 'ABSENT' : '"' . $actual . '"',
                    $expected,
                    $wasMeaning);
            }
        }

        $this->assertSame([], $wrong, sprintf(
            "%d repaired action label(s) no longer hold their corrected value:\n  %s\n"
            . 'These are labels on controls that sign a user out, take a payment, reject a '
            . 'withdrawal or disable a module. Each one shipped naming a DIFFERENT action. If a '
            . 'native speaker is improving one, change the expectation here in the same commit.',
            count($wrong),
            implode("\n  ", $wrong)
        ));
    }

    /** @return list<string> the sixteen shipped locales, read from disk rather than listed */
    private function locales(): array
    {
        $found = [];

        foreach ((array) glob(dirname(__DIR__, 3) . '/resources/lang/*.json') as $path) {
            $name = basename((string) $path, '.json');

            if ($name !== 'language') { // the locale MENU, not a locale
                $found[] = $name;
            }
        }

        sort($found);

        return $found;
    }

    private function langPath(string $locale): string
    {
        return $this->path('resources/lang/' . $locale . '.json');
    }

    /**
     * Which intents an English key names. Exact match on the trimmed, space-collapsed key, so
     * `Add Product` is not read as the bare action `add` -- a compound label is a different
     * string from the verb and must not be compared to one.
     *
     * @param  array<string, list<string>>  $groups
     * @return list<string>
     */
    private function intentsOf(string $key, array $groups): array
    {
        $normalised = strtolower((string) preg_replace('/\s+/', ' ', trim($key)));
        $normalised = rtrim($normalised, '.!?');
        $intents = [];

        foreach ($groups as $intent => $words) {
            if (in_array($normalised, $words, true)) {
                $intents[] = $intent;
            }
        }

        return $intents;
    }
}
