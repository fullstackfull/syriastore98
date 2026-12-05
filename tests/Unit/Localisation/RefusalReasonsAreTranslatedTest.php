<?php

namespace Tests\Unit\Localisation;

use PHPUnit\Framework\TestCase;
use Tests\Support\Localisation\TranslatableLiteralScanner as Scanner;
use Tests\Support\Localisation\TranslationCoverage as Coverage;
use Tests\Support\ScansPhpMethods;

/**
 * A SENTENCE THE APPLICATION CAN SHOW A MERCHANT MUST EXIST IN BOTH LANGUAGE FILES.
 * ================================================================================
 *
 * `__()` falls back to its own key. A sentence missing from BOTH `resources/lang/en.json` and
 * `ar.json` therefore renders perfectly in English and ships raw English to an Arabic merchant,
 * and `TranslationFileIntegrityTest` cannot see it: that test compares `ar.json` AGAINST
 * `en.json`, so a key absent from both is symmetric and passes. The blind spot is only visible
 * from the SOURCE side -- you have to start from the strings the code can emit.
 *
 * WHAT THIS USED TO BE, AND WHY IT WAS REPLACED (2026-12-05). It checked ONE file, named in a
 * `SOURCES` const, and its own docblock argued that going repo-wide "would fail massively and for
 * a legitimate reason". Three things were wrong with that, each measured:
 *
 *   1. A HAND-MAINTAINED LIST OF SOURCES IS AN UNSAFE DEFAULT. A file nobody added is invisible,
 *      so the next untranslated refusal slips past -- which is exactly what happened: the
 *      discount-stacking no-store refusal shipped untranslated while this test was green, and a
 *      second lane hit the identical defect on a different label the same day. `CLAUDE.md`'s rule
 *      is to enumerate the SAFE set instead, so the scan is now every `.php` under `app/` and a
 *      key is unsafe BY DEFAULT.
 *   2. "WOULD FAIL MASSIVELY" WAS OVERSTATED. Measured: **2,067** distinct static keys in `app/`,
 *      of which 258 were absent from `ar.json` and 224 from `en.json` -- 12% and 11%, not a wall.
 *      That is a product defect worth fixing, not a reason to look away from it.
 *   3. SHAPE-SCOPING IT WOULD HAVE BEEN A DANGEROUS-SPELLINGS LIST. A recogniser built from
 *      refusal shapes (`with('error', …)`, `withErrors`, `abort`, `throw`) found 51 strings with
 *      one shape and 57 with five. The sixth shape is the next reader's finding, so there is no
 *      safe shape list and the scan does not use one.
 *
 * WHY THE BASELINE, AND WHAT IT IS NOT. The debt predates the gate. Declaring it lets the gate
 * bite for NEW strings at once without reddening eight in-flight branches for strings they did not
 * write. It is asserted in BOTH directions, the way `.github/known-test-outcomes.json` is: an
 * undeclared missing key fails, AND a declared key that has since been translated fails and must
 * be deleted from the file. So the baseline can only shrink, and it cannot be used to silence a
 * new defect without the edit showing up in a diff. **Its remaining size is not evidence that the
 * strings are acceptable** -- tightening it to zero is an owner decision, taken after the lanes
 * merge, not a workstream one.
 *
 * THE NAME IS KEPT ON PURPOSE. Refusal reasons are the class that made this necessary and they
 * are still the load-bearing case -- a refusal is the one sentence a merchant cannot ignore and
 * cannot work around. The gate is now wider than the name, which is an understatement rather than
 * a false claim, and `test_the_named_methods_refusal_sentences_are_translated` keeps the original
 * subject as a case of its own.
 */
final class RefusalReasonsAreTranslatedTest extends TestCase
{
    use ScansPhpMethods;

    /**
     * The method whose returns are merchant-facing refusal reasons — AND IT IS NOW READ.
     *
     * The previous version of this const carried the same comment and the value was never used:
     * `strings()` took the file path only and scanned the WHOLE FILE, with the method name
     * appearing solely inside a failure message. It was right by a coincidence of layout -- all
     * five of this file's literals happen to sit inside `blockedReason()` (73–120; the next method
     * starts at 130) -- so a `__()` added to `handOver()` would have been silently enrolled, and
     * anyone adding a file to the list would have got every string in it. A const whose comment
     * describes an intent the code does not implement is the same class of defect as a stale line
     * citation, so `test_the_named_methods_refusal_sentences_are_translated` now scans THE METHOD,
     * through the shared `ScansPhpMethods` brace walk.
     */
    private const REFUSAL_METHODS = [
        'app/Services/AbandonedMessageDispatch.php' => 'blockedReason',
    ];

    private const BASELINE = 'tests/Support/Localisation/untranslated-app-literals.json';

    /** @var array<string, list<string>>|null */
    private static ?array $keys = null;

    /** Every static key `app/` can emit => the files that emit it. Scanned once for the file. */
    private function applicationKeys(): array
    {
        if (self::$keys === null) {
            self::$keys = Scanner::scanDirectory(
                $this->repositoryRoot() . '/app',
                $this->repositoryRoot() . '/'
            );
        }

        return self::$keys;
    }

    /** @return array<string, string> */
    private function language(string $file): array
    {
        $path = $this->repositoryRoot() . '/resources/lang/' . $file;

        $this->assertFileExists($path);

        $decoded = json_decode((string) file_get_contents($path), true);

        $this->assertIsArray($decoded, "resources/lang/{$file} is not valid JSON: " . json_last_error_msg());

        return $decoded;
    }

    /** @return array{missing_from_ar: array<string, string>, missing_from_en: array<string, string>} */
    private function baseline(): array
    {
        $path = $this->repositoryRoot() . '/' . self::BASELINE;

        $this->assertFileExists($path, self::BASELINE . ' is missing; regenerate it with '
            . 'tests/Support/Localisation/bin/regenerate-untranslated-baseline.php --write');

        $decoded = json_decode((string) file_get_contents($path), true);

        $this->assertIsArray($decoded, self::BASELINE . ' is not valid JSON: ' . json_last_error_msg());
        $this->assertArrayHasKey('missing_from_ar', $decoded);
        $this->assertArrayHasKey('missing_from_en', $decoded);

        return $decoded;
    }

    /*
    |--------------------------------------------------------------------------
    | premises — a source-scanning census that scans nothing passes vacuously
    |--------------------------------------------------------------------------
    */

    public function test_the_premise_that_the_scan_reads_the_application(): void
    {
        $files = Scanner::phpFilesIn($this->repositoryRoot() . '/app');

        $this->assertGreaterThan(800, count($files),
            'the scan walked ' . count($files) . ' files under app/; it is not reading the application.');

        $calls = 0;

        foreach ($files as $path) {
            $calls += Scanner::callCount((string) file_get_contents($path));
        }

        $this->assertGreaterThan(4000, $calls,
            "found {$calls} translator calls in app/; the scan is broken, not the application.");
        $this->assertGreaterThan(1500, count($this->applicationKeys()),
            'found ' . count($this->applicationKeys()) . ' distinct keys; the scan is broken.');
    }

    /**
     * THE SCAN DOES NOT READ COMMENTS, AND THE REASON IS NOT THE ONE THIS TEST FIRST CLAIMED.
     *
     * `CLAUDE.md` records eight censuses satisfied or broken by prose about the thing they
     * measure, so this premise was written first and the scanner was given a comment-stripping
     * pass to satisfy it. **Then the mutation refuted the explanation**: removing the strip left
     * this premise GREEN. `token_get_all()` emits an entire comment as ONE `T_COMMENT` or
     * `T_DOC_COMMENT` token and never lexes its contents, so `__` inside prose is not a
     * `T_STRING` and cannot be found however the walk is written. The immunity is STRUCTURAL --
     * it is the reason to read tokens rather than bytes, and it is not something this file's code
     * provides.
     *
     * So the premise now asserts the thing that is actually at risk: that this scan and a regex
     * over the same bytes DISAGREE, and by how much. A future "simplification" to a regex -- the
     * shape every previous census in this repository used -- turns the 1 into 5 and fails here.
     * The strip itself is load-bearing for a different reason, pinned by the case below it.
     */
    public function test_the_premise_that_a_literal_only_a_comment_contains_is_not_scanned(): void
    {
        $source = <<<'FIXTURE'
        <?php
        /** A docblock that says __('key only in a docblock') and nothing else. */
        // A line comment mentioning __('key only in a line comment').
        $a = __('key in real code');
        # A hash comment with __('key only in a hash comment').
        /* A block comment with __('key only in a block comment'). */
        FIXTURE;

        $this->assertSame(['key in real code'], Scanner::literalsIn($source),
            'the scanner read a key out of a comment, so every census built on it can be '
            . 'satisfied by prose describing the defect it ratchets.');

        preg_match_all("/__\(\s*'((?:[^'\\\\]|\\\\.)*)'/", $source, $naive);

        $this->assertCount(5, $naive[1],
            'the fixture no longer contains four comment-borne call sites, so the contrast below '
            . 'proves nothing and this premise has gone vacuous.');
        $this->assertSame(4, count($naive[1]) - count(Scanner::literalsIn($source)),
            'a regex over these bytes reports four keys that do not exist. That gap is the whole '
            . 'reason this scanner reads tokens, and it is what a rewrite to a regex would lose.');
    }

    /**
     * EVERY ENTRY POINT, BOTH QUOTE STYLES, AND NOT A METHOD THAT MERELY SHARES THE SPELLING.
     *
     * The last fixture line is why comments are dropped from the token stream. With them left in,
     * the token before `__` in `$obj-> /* noise *\/ __(…)` is the COMMENT rather than the
     * `T_OBJECT_OPERATOR`, so the guard that excludes a method of the same name does not fire and
     * a method call is counted as a translation key. Measured 2026-12-05: that is the one thing
     * the strip actually buys, and without this line the strip was unasserted.
     */
    public function test_the_premise_that_both_quote_styles_and_every_entry_point_are_read(): void
    {
        $source = <<<'FIXTURE'
        <?php
        $a = __('single quoted');
        $b = __("double quoted");
        $c = trans('through trans');
        $d = trans_choice('through trans_choice', 2);
        $e = $this->__('a method of the same name');
        $f = Helper::__('a static of the same name');
        $g = $obj-> /* noise */ __('a method behind a comment');
        $h = __($runtime);
        $i = __('a prefix and then ' . $runtime);
        $j = __('two constants ' . 'joined by a dot');
        FIXTURE;

        $this->assertSame(
            [
                'single quoted', 'double quoted', 'through trans', 'through trans_choice',
                'two constants joined by a dot',
            ],
            Scanner::literalsIn($source),
            'a regex written for one quote style misses the other: app/ has 165 double-quoted '
            . 'call sites, and the first census of this work under-counted by exactly those.'
        );
        $this->assertSame(2, Scanner::dynamicCallCount($source),
            'a key assembled at run time cannot be checked by reading source and must be counted '
            . 'separately, not silently dropped.');
    }

    public function test_the_premise_that_no_literal_needs_an_escape_this_scanner_cannot_read(): void
    {
        $offenders = [];

        /*
         * SCOPED TO THE TRANSLATOR'S OWN ARGUMENTS, and that scoping is the whole case. The first
         * draft read every double-quoted literal in each FILE and failed against 50 of them --
         * `"\0"` sentinels in the import controllers, GIF magic bytes in `ImageVariants`, the
         * `\u{2066}`/`\u{2069}` RTL isolates in the money formatters -- not one of which is a
         * translation key. An assertion over a whole file answers "does this exist anywhere",
         * which `CLAUDE.md` records costing a mutation that survived because another component
         * carried the same rule.
         */
        foreach (Scanner::phpFilesIn($this->repositoryRoot() . '/app') as $path) {
            foreach (Scanner::rawKeyTokensIn((string) file_get_contents($path)) as $token) {
                if ($token[0] === '"' && preg_match('/\\\\(x[0-9A-Fa-f]|[0-7]|u\{)/', $token)) {
                    $offenders[] = substr($path, strlen($this->repositoryRoot()) + 1) . ': ' . $token;
                }
            }
        }

        $this->assertSame([], $offenders,
            'TranslatableLiteralScanner::decode() keeps hex, octal and unicode escapes verbatim '
            . 'instead of decoding them, which is safe only while none exist. One now does, so the '
            . 'key this scanner reports differs from the key the translator is handed: '
            . implode('; ', $offenders));
    }

    /**
     * A GROUP KEY IS TRANSLATED BY A PHP FILE, AND READING ONLY THE JSON CALLS IT MISSING.
     *
     * Laravel resolves a key naming a group through `resources/lang/<locale>/<group>.php` and
     * falls back to `<locale>.json` only for keys that name no group. The first version of this
     * gate read the JSON alone and reported `auth.failed`, `auth.throttle`, `validation.file` and
     * `validation.mimes` as untranslated — four of 83. Measured on the booted application the
     * same day: under `ar`, `__('auth.failed')` returns
     * `بيانات الدخول هذه غير مطابقة لسجلاتنا.` It was never missing.
     *
     * A false positive is the worse direction here: it would have put `auth.failed` into
     * `en.json`, where nothing reads it, and recorded four translations that did not happen. And
     * a dot alone does not make a group key — `'No store is selected.'` ends in one — so the last
     * two cases pin the discrimination rather than just the lookup.
     */
    public function test_the_premise_that_a_key_translated_in_a_php_lang_file_counts_as_translated(): void
    {
        $root = $this->repositoryRoot();

        foreach (['auth.failed', 'auth.throttle', 'validation.file', 'validation.mimes'] as $key) {
            $this->assertArrayHasKey($key, $this->applicationKeys(),
                "this premise names {$key} as a key app/ emits and it no longer does; the case is "
                . 'stale and proves nothing.');
            $this->assertFalse(array_key_exists($key, Coverage::json($root, 'ar')),
                "{$key} is in ar.json now, so this case no longer demonstrates the group-file "
                . 'mechanism it was written for.');
            $this->assertTrue(Coverage::isTranslated($root, 'ar', $key),
                "{$key} resolves from resources/lang/ar/ and the resolver says it does not.");
        }

        $this->assertFalse(Coverage::isTranslated($root, 'ar', 'nosuchgroup.nosuchkey'),
            'the resolver accepted a group file that does not exist.');
        $this->assertTrue(Coverage::isTranslated($root, 'ar', 'No store is selected.'),
            'a sentence ENDING in a dot is not a group key; it is an ordinary JSON key and this '
            . 'one is translated.');
    }

    /*
    |--------------------------------------------------------------------------
    | the gate — unsafe by default, in both directions
    |--------------------------------------------------------------------------
    */

    public function test_every_arabic_gap_is_either_fixed_or_declared(): void
    {
        $this->assertGapsAreDeclared('ar.json', 'missing_from_ar');
    }

    public function test_every_english_gap_is_either_fixed_or_declared(): void
    {
        $this->assertGapsAreDeclared('en.json', 'missing_from_en');
    }

    public function test_no_declared_arabic_gap_has_since_been_translated(): void
    {
        $this->assertDeclaredGapsStillExist('ar.json', 'missing_from_ar');
    }

    public function test_no_declared_english_gap_has_since_been_translated(): void
    {
        $this->assertDeclaredGapsStillExist('en.json', 'missing_from_en');
    }

    /**
     * A TRANSLATION KEY MUST BE WRITTEN IN ENGLISH, BECAUSE THE KEY IS WHAT ENGLISH RENDERS AS.
     *
     * `en.json` in this project is keyed by its own English text and `__()` falls back to the
     * key, so the key IS the English rendering. A key written in Arabic therefore inverts the
     * defect this whole file is about: the Arabic reader is served correctly by the fallback and
     * the ENGLISH reader is shown Arabic.
     *
     * Three existed, measured 2026-12-05 — `__('طلب جديد')` in two notification services and the
     * two order-notification messages beside it. A merchant or driver working in English was
     * pushed an Arabic notification title, and no gate could see it: `TranslationFileIntegrityTest`
     * compares the two files, and the repo-wide gate above asks whether a key RESOLVES, which an
     * Arabic key with an Arabic value does perfectly.
     *
     * The fix is at the source, not in the language files: the keys are now English and both
     * files carry a row. Adding `'طلب جديد' => 'طلب جديد'` to `ar.json` would have made the gate
     * green while leaving the English reader exactly as badly served, and would have pushed
     * `ArabicInventoryRatchetTest`'s pinned key-identical count from 26 to 29 for nothing.
     */
    public function test_no_translation_key_is_written_in_arabic(): void
    {
        $arabicKeys = [];

        foreach ($this->applicationKeys() as $key => $files) {
            if (preg_match('/\p{Arabic}/u', $key)) {
                $arabicKeys[] = sprintf('%s  [%s]', $key, $files[0]);
            }
        }

        sort($arabicKeys);

        $this->assertSame([], $arabicKeys, sprintf(
            "%d translation key(s) in app/ are written in Arabic. __() falls back to its key, so "
            . "these render as Arabic for an ENGLISH reader however complete the language files "
            . "are — the mirror image of the defect this file exists to catch, and invisible to "
            . "every other gate because an Arabic key with an Arabic value resolves perfectly. "
            . "Make the key English and put the Arabic in ar.json.\n\n  %s",
            count($arabicKeys), implode("\n  ", $arabicKeys)
        ));
    }

    /**
     * A DECLARED ROW MUST STILL NAME A STRING THE APPLICATION CAN EMIT.
     *
     * The two directions above keep the baseline honest about the LANGUAGE FILES. This one keeps
     * it honest about the CODE, and it is not hypothetical: the first version of the scanner read
     * `__('Paynow.' . $ex->getMessage())` as the key `Paynow.`, so five phantom keys entered the
     * baseline and were one batch away from being given Arabic translations. Fixing the scanner
     * did not remove them -- nothing above can see a row that no longer corresponds to anything,
     * because both of those assertions start from the scan and a phantom is absent from it.
     *
     * A baseline row that names nothing is the same defect as a stale line citation: it sends a
     * reader somewhere to verify a claim that is not there, and it pads the figure an owner reads
     * when deciding whether to tighten. So a declared row must be re-found by the scan.
     */
    public function test_no_declared_gap_names_a_string_the_application_can_no_longer_emit(): void
    {
        $keys = $this->applicationKeys();
        $baseline = $this->baseline();
        $phantoms = [];

        foreach (['missing_from_ar', 'missing_from_en'] as $bucket) {
            foreach ($baseline[$bucket] as $key => $origin) {
                if (! array_key_exists($key, $keys)) {
                    $phantoms[] = sprintf('[%s] %s  (declared from %s)', $bucket, $key, $origin);
                }
            }
        }

        sort($phantoms);

        $this->assertSame([], $phantoms, sprintf(
            "%d declared row(s) name a string app/ can no longer emit. Either the string was "
            . "removed -- in which case the row must go, with "
            . "tests/Support/Localisation/bin/regenerate-untranslated-baseline.php --write -- or "
            . "the scanner has stopped recognising a call site it used to see, which is the more "
            . "interesting possibility and worth checking before regenerating.\n\n  %s",
            count($phantoms), implode("\n  ", $phantoms)
        ));
    }

    /**
     * THE ORIGINAL SUBJECT, AND NOW THE METHOD IS ACTUALLY READ.
     *
     * `blockedReason()` returns the sentence a merchant is shown when the abandoned-basket
     * WhatsApp nudge is not sent. Four of its five sentences were translated; the fifth, added by
     * `D8-2b`, was in neither file. This case is kept as its own because the repo-wide gate above
     * carries a baseline and this claim does not: these sentences must be translated outright, and
     * no baseline entry may excuse one.
     */
    public function test_the_named_methods_refusal_sentences_are_translated(): void
    {
        $en = $this->language('en.json');
        $ar = $this->language('ar.json');

        foreach (self::REFUSAL_METHODS as $relative => $method) {
            $bodies = array_values(array_filter(
                $this->methodsIn($relative),
                static fn (array $found): bool => $found['name'] === $method
            ));

            $this->assertCount(1, $bodies,
                "{$relative} has " . count($bodies) . " methods named {$method}(); this test's "
                . 'premise is stale. The const named it and the previous version of this test '
                . 'never read it.');

            $sentences = array_values(array_unique(Scanner::literalsIn($bodies[0]['body'])));

            $this->assertGreaterThanOrEqual(5, count($sentences),
                'found ' . count($sentences) . " refusal sentences in {$relative}::{$method}(); "
                . 'the scan is stale, and an empty scan would pass the two assertions below.');

            foreach ($sentences as $sentence) {
                $this->assertArrayHasKey($sentence, $en,
                    "{$relative}::{$method}() can show this sentence and en.json has no entry for "
                    . "it:\n  " . $sentence);
                $this->assertArrayHasKey($sentence, $ar,
                    "{$relative}::{$method}() can show this sentence and ar.json has no entry for "
                    . "it, so an Arabic merchant is shown the raw English:\n  " . $sentence);
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | shared assertions
    |--------------------------------------------------------------------------
    */

    private function assertGapsAreDeclared(string $file, string $bucket): void
    {
        $locale = basename($file, '.json');
        $declared = $this->baseline()[$bucket];
        $undeclared = [];

        foreach ($this->applicationKeys() as $key => $files) {
            if (! Coverage::isTranslated($this->repositoryRoot(), $locale, $key)
                && ! array_key_exists($key, $declared)) {
                $undeclared[] = sprintf('%s  [%s]', $key, $files[0]);
            }
        }

        $this->assertSame([], $undeclared, sprintf(
            "%d string(s) that app/ can emit are missing from resources/lang/%s and are not "
            . "declared in %s.\n\nAdd the translation — or, if it is pre-existing debt, regenerate "
            . "the baseline with tests/Support/Localisation/bin/regenerate-untranslated-baseline.php "
            . "--write and say in the commit message why it is not being fixed now. __() falls back "
            . "to its key, so in English this looks correct and an Arabic merchant reads the "
            . "English.\n\n  %s",
            count($undeclared), $file, self::BASELINE, implode("\n  ", $undeclared)
        ));
    }

    private function assertDeclaredGapsStillExist(string $file, string $bucket): void
    {
        $locale = basename($file, '.json');
        $resolved = [];

        foreach ($this->baseline()[$bucket] as $key => $origin) {
            if (Coverage::isTranslated($this->repositoryRoot(), $locale, $key)) {
                $resolved[] = $key;
            }
        }

        $this->assertSame([], $resolved, sprintf(
            "%d string(s) declared as untranslated debt in %s are now RESOLVABLE in %s — through "
            . "resources/lang/%s or through a resources/lang/%s/<group>.php file.\n\nThat is the "
            . "good direction, and the entry must be deleted: a baseline that keeps resolved rows "
            . "stops being a statement about what is broken and starts hiding the next real one. "
            . "Regenerate it with "
            . "tests/Support/Localisation/bin/regenerate-untranslated-baseline.php --write.\n\n  %s",
            count($resolved), self::BASELINE, $locale, $file, $locale, implode("\n  ", $resolved)
        ));
    }
}
