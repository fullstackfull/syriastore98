<?php

namespace Tests\Unit\Localisation;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\Support\ExtractsTranslationKeys;

/**
 * GAP-642. No first-party translation key is absent from BOTH `en.json` and `ar.json`.
 * ===================================================================================
 *
 * `__()` RETURNS ITS OWN KEY when no translation exists, so a key in neither file renders as
 * correct English on an English page and as English on an ARABIC page. Nothing warns, nothing
 * logs, and the page still answers HTTP 200 -- which is why a status-code assertion photographs
 * the defect as a working screen. The only instrument is comparing the call sites to the files.
 *
 * WHY A WHOLE-POPULATION CENSUS AND NOT A WIDER GLOB. Three censuses already ask a translation
 * question and each is scoped on purpose:
 *
 *   - `Tests\Unit\Merchant\ArabicUiCoverageTest` asks "absent from `ar.json`" over a GLOB LIST of
 *     Phase 02 surfaces. Its own docblock records the glob list being the thing at fault FIVE
 *     times -- `product/partials`, `customer/`, `platform/content/`, `delivery-syria/`,
 *     `theme_customize/` -- each time a real screen rendering English because no pattern matched
 *     its directory. That list cannot simply be widened to the whole tree: `plans/stripe.blade.php`
 *     names 27 payment-gateway BRANDS which `ar.json` deliberately has no row for, so a tree-wide
 *     `ar`-presence check fails on strings that must not be translated, and the only way to green
 *     it would be an exemption in a file whose exemption list is asserted EMPTY.
 *   - `RefusalReasonsAreTranslatedTest` asks the same of `app/` alone, against a declared baseline.
 *   - `TranslationFileIntegrityTest` compares the two FILES to each other, so a key absent from
 *     both is invisible to it: both files agree, and both are wrong.
 *
 * This file asks the one question none of them does -- *is this key declared ANYWHERE* -- of every
 * first-party file, and that question is immune to the brand-name problem because a brand has a
 * row in `en.json`. So the glob-list failure mode is closed without weakening anything: a new
 * directory is covered the day a file lands in it, with no list to remember.
 *
 * MEASURED WHEN IT WAS WRITTEN (2026-12-16), which is the whole reason the GAP row needed
 * re-measuring. The row recorded **251** keys in neither file on 2026-12-02 -- 40 from a Blade
 * view and 211 from `app/`. Re-censused on this branch before a character was changed: **34**,
 * of which 3 are `app/`'s declared dispositions and 31 were live gaps. The `app/` population had
 * been closed to its floor by the lanes that merged in between; the VIEW population had grown the
 * other way, 40 to 31 after repair. A figure nothing asserts drifts in both directions at once.
 *
 * AND FIVE OF THE 31 WERE NOT MISSING TRANSLATIONS AT ALL, which is the finding worth carrying:
 * `__('Back to ')`, `__('workspace ')`, `__('Users ')` and two marketplace headings asked for a
 * key ONE TRAILING SPACE longer than the key both files already carry, and `__('Attacbhments')`
 * asked for a misspelling of `Attachments`, which is translated. The Arabic existed; the call site
 * could not reach it. Those six were fixed at the CALL SITE rather than by adding a second
 * translation of the same sentence under a whitespace-variant key -- a duplicated translation is
 * the same hazard as a duplicated figure, and it is the one a census cannot see, because both
 * entries read as present.
 *
 * SCOPE IS `ar` AND `en`, the two approved product languages. The other fourteen shipped locales
 * carry real quality defects (`GAP-640`, `-641`, `-643`, `-644`, `-647`, `-648`, `-761`, `-902`)
 * and are deliberately not measured here.
 *
 * A UNIT TEST with no framework boot: it reads files and parses them.
 */
final class FirstPartyKeysAreDeclaredInBothFilesTest extends TestCase
{
    use ExtractsTranslationKeys;

    /**
     * The first-party tree. `packages/workdo/` is vendored and excluded; its one first-party
     * module, `LynomiaChat`, ships its own `en.json`/`ar.json` and is ratcheted both ways by
     * `LynomiaTranslationCoverageTest`, so measuring it here would be the second copy.
     *
     * `resources/views/vendor/` IS included. Those are published vendor views, but they live in
     * this repository, this project has edited them, and a key they print resolves against the
     * same two files as any other -- which is how seven untranslated helpdesk and appointment
     * strings were found.
     */
    private const ROOTS = ['app', 'resources/views', 'themes'];

    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /** @return list<string> absolute paths */
    private function population(): array
    {
        $files = [];

        foreach (self::ROOTS as $relative) {
            $directory = self::root() . '/' . $relative;

            if (! is_dir($directory)) {
                continue;
            }

            /** @var iterable<\SplFileInfo> $walk */
            $walk = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)
            );

            foreach ($walk as $file) {
                if ($file->isFile() && str_ends_with($file->getPathname(), '.php')) {
                    $files[] = $file->getPathname();
                }
            }
        }

        sort($files);

        return $files;
    }

    /**
     * A file the comment stripper empties is not a file this census failed to read.
     *
     * Eight views under `front_end/hooks/` and `front_end/sections/` are EMPTY or contain nothing
     * but a `{{-- --}}` note -- deliberate no-op slots a vendored module includes by bare name,
     * recorded by `StorefrontIncludedViewsResolveTest`. The shared stripper throws on them rather
     * than return an empty string, because for its usual callers an emptied file would turn every
     * `assertStringNotContains` into a free pass. Here the file genuinely has no code, so the
     * throw is caught, COUNTED, and asserted against below -- a census reports what it could not
     * read as a number, not as silence.
     *
     * @return array{keys: array<string,string>, unresolvable: int, unreadable: list<string>}
     */
    private function census(): array
    {
        $keys = [];
        $unresolvable = 0;
        $unreadable = [];

        foreach ($this->population() as $file) {
            $relative = str_replace(self::root() . '/', '', $file);

            try {
                $found = $this->everyTranslatableCallIn($file);
            } catch (\Throwable) {
                $unreadable[] = $relative;

                continue;
            }

            foreach (array_keys($found['keys']) as $key) {
                $keys[(string) $key] ??= $relative;
            }

            $unresolvable += count($found['unresolvable']);
        }

        return ['keys' => $keys, 'unresolvable' => $unresolvable, 'unreadable' => $unreadable];
    }

    /**
     * Every key either language file declares, JSON and PHP alike.
     *
     * THE PHP HALF IS NOT OPTIONAL. `resources/lang/{locale}/*.php` answers dot-notation keys, and
     * `resources/views/vendor/installer/` prints 49 of them. Reading only the JSON would report
     * those as absent from both files, which they are not -- they are a DIFFERENT defect (English
     * present, Arabic absent) outside this census's question, and conflating the two would have put
     * 49 fictitious gaps in this gate's failure message.
     *
     * @return array<string,true>
     */
    private static function declared(string $locale): array
    {
        $declared = [];

        $json = self::root() . '/resources/lang/' . $locale . '.json';
        self::assertFileExists($json);

        /** @var array<array-key,mixed> $decoded */
        $decoded = json_decode((string) file_get_contents($json), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        foreach (array_keys($decoded) as $key) {
            // json_decode coerces a numeric key to an int -- cast on the way OUT, every read.
            $declared[(string) $key] = true;
        }

        foreach (glob(self::root() . '/resources/lang/' . $locale . '/*.php') ?: [] as $path) {
            $group = basename((string) $path, '.php');
            $data = include $path;

            if (! is_array($data)) {
                continue;
            }

            foreach (self::flatten($data, $group) as $key) {
                $declared[$key] = true;
            }
        }

        return $declared;
    }

    /**
     * @param  array<array-key,mixed>  $data
     * @return list<string>
     */
    private static function flatten(array $data, string $prefix): array
    {
        $flat = [];

        foreach ($data as $key => $value) {
            $path = $prefix . '.' . $key;

            if (is_array($value)) {
                $flat = array_merge($flat, self::flatten($value, $path));

                continue;
            }

            $flat[] = $path;
        }

        return $flat;
    }

    /**
     * The safe set, READ from the declaration that already governs it rather than restated here.
     *
     * `tests/Support/Localisation/untranslated-app-literals.json`'s `missing_from_en` bucket is
     * the repository's existing declaration of keys absent from both files, and
     * `UntranslatedBaselineIsAClosedSafeSetTest` already refuses any row in it that is neither a
     * canonical gateway brand nor a written disposition. Re-typing the three rows here would be a
     * second copy of a figure, which CLAUDE.md records as this project's most-repeated hazard; it
     * would also let this gate and that one disagree. So this reads that file, and the premise
     * below asserts the read is not empty.
     *
     * @return array<string,true>
     */
    private static function declaredAbsentFromBoth(): array
    {
        $path = self::root() . '/tests/Support/Localisation/untranslated-app-literals.json';
        self::assertFileExists($path);

        /** @var array<string,mixed> $baseline */
        $baseline = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($baseline);
        self::assertArrayHasKey('missing_from_en', $baseline);
        self::assertIsArray($baseline['missing_from_en']);

        $safe = [];

        foreach (array_keys($baseline['missing_from_en']) as $key) {
            $safe[(string) $key] = true;
        }

        return $safe;
    }

    /**
     * PREMISE: the scan really reads the application.
     *
     * `assertSame([], $missing)` is satisfied just as well by a census that read nothing, and this
     * project's most frequent failure is an instrument that stopped looking. The floors are well
     * under the measured values (1,168 `app/` files, 741 views, 50 theme files, 5,074 distinct
     * keys) so ordinary growth does not touch them, while an extractor that silently stops
     * matching -- a changed regex, a moved directory, a stripper that eats everything -- does.
     */
    public function test_premise_the_census_reads_the_first_party_tree(): void
    {
        $files = $this->population();

        $this->assertGreaterThan(1500, count($files),
            'The population read as ' . count($files) . ' files. Every assertion below then '
            . 'covers almost nothing while still passing.');

        foreach (self::ROOTS as $relative) {
            $inRoot = array_filter($files,
                static fn (string $f): bool => str_contains($f, '/' . $relative . '/'));

            $this->assertNotEmpty($inRoot,
                "premise: `{$relative}` contributed no files, so nothing in it is checked.");
        }

        $census = $this->census();

        $this->assertGreaterThan(3000, count($census['keys']),
            'The census found ' . count($census['keys']) . ' distinct translatable keys, far fewer '
            . 'than this tree contains, so the extraction has stopped matching.');
    }

    /**
     * PREMISE: the dynamic call sites are SEEN and reported, not silently dropped.
     *
     * `__($metricSpec['label'])` cannot be resolved statically, and there are hundreds. If this
     * ever reads zero, the extractor has either stopped finding calls at all or started treating
     * a variable as a literal -- the second of which would fill the failure message below with
     * invented keys. Measured on this branch: 456 unresolvable sites.
     */
    public function test_premise_dynamic_call_sites_are_counted_rather_than_ignored(): void
    {
        $census = $this->census();

        $this->assertGreaterThan(100, $census['unresolvable'],
            'The census reports ' . $census['unresolvable'] . ' dynamic `__()` sites. This tree '
            . 'has hundreds, so the extractor is no longer distinguishing a literal argument from '
            . 'a variable one -- and a census that cannot tell them apart either understates '
            . 'itself or invents keys.');
    }

    /**
     * PREMISE: the comment stripper is still stripping, so prose about a translation key is not
     * read AS a translation key -- CLAUDE.md's eight-times-over trap, in the instrument.
     */
    public function test_premise_a_key_written_only_in_a_comment_is_not_counted(): void
    {
        $fixture = tempnam(sys_get_temp_dir(), 'gap642') . '.blade.php';

        file_put_contents($fixture, <<<'BLADE'
            {{-- a Blade note that writes __('A Key No View Prints') while explaining it --}}
            <p>{{ __('A Key A View Really Prints') }}</p>
            BLADE);

        try {
            $found = $this->everyTranslatableCallIn($fixture);

            $this->assertArrayHasKey('A Key A View Really Prints', $found['keys'],
                'The stripper removed live code, so this census under-reports silently.');
            $this->assertArrayNotHasKey('A Key No View Prints', $found['keys'],
                'A key named in a Blade comment was counted as printed, so this gate can be '
                . 'reddened -- or satisfied -- by prose about translation keys.');
        } finally {
            @unlink($fixture);
        }
    }

    /** PREMISE: the safe set is read from the baseline and is not empty. */
    public function test_premise_the_safe_set_is_read_from_the_existing_declaration(): void
    {
        $safe = self::declaredAbsentFromBoth();

        $this->assertNotEmpty($safe,
            'The declared safe set read as empty, so this gate would demand a translation for '
            . 'rows `UntranslatedBaselineIsAClosedSafeSetTest` has already dispositioned.');

        foreach (array_keys($safe) as $key) {
            $this->assertArrayNotHasKey($key, self::declared('en'),
                "`{$key}` is declared in English now, so its baseline row is stale: delete it "
                . 'there rather than carrying a disposition for a string that has a translation.');
        }
    }

    /** PREMISE: both language files were read and are the size they should be. */
    public function test_premise_both_language_files_were_read(): void
    {
        foreach (['en', 'ar'] as $locale) {
            $declared = self::declared($locale);

            $this->assertGreaterThan(4000, count($declared),
                "`{$locale}` read as " . count($declared) . ' declared keys, so the comparison '
                . 'below would report almost every key in the tree as a gap.');
        }
    }

    /**
     * THE GATE. A key no language file declares renders English on the Arabic page.
     */
    public function test_no_first_party_key_is_absent_from_both_language_files(): void
    {
        $census = $this->census();
        $en = self::declared('en');
        $ar = self::declared('ar');
        $safe = self::declaredAbsentFromBoth();

        $missing = [];

        foreach ($census['keys'] as $key => $file) {
            if (isset($en[$key]) || isset($ar[$key]) || isset($safe[$key])) {
                continue;
            }

            $missing[] = sprintf('%s  [%s]', $this->oneLine($key), $file);
        }

        sort($missing);

        $this->assertSame([], $missing, sprintf(
            "%d first-party key(s) are declared in NEITHER resources/lang/en.json NOR ar.json, so "
            . "`__()` returns the key itself and the Arabic page renders English. No status code "
            . "says so -- the page is still 200.\n  %s\n\n"
            . "Add each to BOTH files (`en`'s value is the key verbatim -- the normal case for "
            . "8,425 of its entries -- and `ar`'s is real Arabic). FIRST check for a key that "
            . "differs only by whitespace or a typo: five of GAP-642's own rows were a trailing "
            . "space and one a misspelling, and the translation already existed. Fix those at the "
            . 'call site; a second translation under a variant key is invisible to this census.',
            count($missing),
            implode("\n  ", $missing)
        ));
    }

    /**
     * What is typed straight into a form, past `__()`: the census above cannot see it, because there is
     * no key. 212 places were like that, the checkout among them ("John", "address", "post code").
     */
    private const NOT_WORDS = '/^(UA-|console\.log|https?:|shop@|acme\.com$|(MM|YYYY|mm\/yy|MM\/YY)$)/';

    /** @return list<string> */
    private static function typedPastTheTranslator(string $blade): array
    {
        $blade = (string) preg_replace('/\{\{--.*?--\}\}|<script\b.*?<\/script>/s', '', $blade);
        preg_match_all('/[\'"]placeholder[\'"]\s*=>\s*([\'"])([A-Za-z][^\'"]*)\1/', $blade, $attributes);
        preg_match_all('/(?<![\w-])(?:placeholder|aria-label|title)="([A-Za-z][^"{}@$]*)"/', $blade, $html);
        preg_match_all('/<option[^>]*>\s*([A-Za-z][^<{}@]*?)\s*<\/option>/', $blade, $options);
        preg_match_all('/Form::select\(\s*[\'"][^\'"]+[\'"]\s*,\s*\[[^\]]*?=>\s*\'([A-Z][^\']*)\'/', $blade, $lists);

        return array_values(preg_grep(self::NOT_WORDS, [...$attributes[2], ...$html[1], ...$options[1], ...$lists[1]], PREG_GREP_INVERT));
    }

    public function test_no_form_shows_words_that_were_typed_past_the_translator(): void
    {
        $this->assertSame(['a', 'b', 'c', 'D'], self::typedPastTheTranslator(
            "{{-- placeholder=\"no\" --}} {{ Form::text('x', null, ['placeholder' => 'a']) }} <input placeholder=\"b\"> <option value=\"1\">c</option>"
            . " {{ Form::select('y', ['1' => 'D']) }} <input placeholder=\"{{ __('fine') }}\"> <input placeholder=\"MM\">"
        ), 'premise: each of the four ways is recognised');

        $found = [];
        foreach ($this->population() as $file) {
            // Copies of the modules' payment pages: `PaymentDocumentModeTest` keeps them word for word like the original.
            if (preg_match('#resources/views/vendor/[^/]+/payment/#', $file)) {
                continue;
            }
            foreach (str_ends_with($file, '.blade.php') ? self::typedPastTheTranslator((string) file_get_contents($file)) : [] as $words) {
                $found[] = str_replace(self::root() . '/', '', $file) . ': ' . $words;
            }
        }

        $this->assertSame([], $found, "These words stay English on the Arabic page. Put them in `__()`:\n  " . implode("\n  ", $found));
    }

    /**
     * The eight files the stripper empties are exactly the eight known no-op slots.
     *
     * Both directions matter. A NINTH would mean a real view had become unreadable to this census
     * and its strings silently stopped being checked; one FEWER means a slot gained content and
     * should be read normally again.
     */
    public function test_the_only_unreadable_files_are_the_known_empty_slots(): void
    {
        $this->assertSame([
            'resources/views/front_end/hooks/cart_sidebar.blade.php',
            'resources/views/front_end/hooks/header_button.blade.php',
            'resources/views/front_end/hooks/header_nav_link.blade.php',
            'resources/views/front_end/hooks/product_rating.blade.php',
            'resources/views/front_end/sections/homepage/blog_section.blade.php',
            'resources/views/front_end/sections/homepage/product_category_section.blade.php',
            'resources/views/front_end/sections/homepage/review_section.blade.php',
            'resources/views/front_end/sections/partision/footer_section.blade.php',
        ], $this->census()['unreadable'],
            'The set of files this census cannot read changed. Each of the eight declared ones is '
            . 'empty or holds nothing but a Blade comment -- a deliberate no-op slot a vendored '
            . 'module includes by bare name (StorefrontIncludedViewsResolveTest). A NEW entry is a '
            . 'real view whose strings have silently stopped being checked.');
    }

    private function oneLine(string $value): string
    {
        $flat = trim((string) preg_replace('/\s+/', ' ', $value));

        return mb_strlen($flat) > 110 ? (mb_substr($flat, 0, 110) . '...') : $flat;
    }
}
