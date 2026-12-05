#!/usr/bin/env php
<?php

/**
 * REGENERATE THE DECLARED UNTRANSLATED-STRING BASELINE.
 * ====================================================
 *
 * `Tests\Unit\Localisation\RefusalReasonsAreTranslatedTest` asserts the baseline in BOTH
 * directions: a key the application can emit that is absent from a language file and NOT declared
 * here fails it, and a key declared here that has SINCE been translated fails it too. So this
 * script is how you move the figure after doing translation work -- never by hand, and never by
 * deleting the assertion.
 *
 * PRECONDITIONS: run from the repository root; `resources/lang/{en,ar}.json` must be valid JSON.
 * It writes one file and prints what moved. It is NOT a test and asserts nothing: the test does.
 *
 *   php tests/Support/Localisation/bin/regenerate-untranslated-baseline.php          # show
 *   php tests/Support/Localisation/bin/regenerate-untranslated-baseline.php --write  # save
 */

$root = dirname(__DIR__, 4);

require $root . '/vendor/autoload.php';

use Tests\Support\Localisation\TranslatableLiteralScanner as Scanner;
use Tests\Support\Localisation\TranslationCoverage as Coverage;

$baselinePath = $root . '/tests/Support/Localisation/untranslated-app-literals.json';

$keys = Scanner::scanDirectory($root . '/app', $root . '/');

$language = static function (string $file) use ($root): array {
    $decoded = json_decode((string) file_get_contents($root . '/resources/lang/' . $file), true);

    if (! is_array($decoded)) {
        fwrite(STDERR, "resources/lang/{$file} is not valid JSON: " . json_last_error_msg() . "\n");
        exit(1);
    }

    return $decoded;
};

$en = $language('en.json');
$ar = $language('ar.json');

$missing = ['ar' => [], 'en' => []];

foreach ($keys as $key => $files) {
    /* Through a group file too, not just the JSON — see TranslationCoverage. */
    if (! Coverage::isTranslated($root, 'ar', $key)) {
        $missing['ar'][$key] = $files[0];
    }

    if (! Coverage::isTranslated($root, 'en', $key)) {
        $missing['en'][$key] = $files[0];
    }
}

ksort($missing['ar']);
ksort($missing['en']);

$previous = file_exists($baselinePath)
    ? (json_decode((string) file_get_contents($baselinePath), true) ?: [])
    : ['missing_from_ar' => [], 'missing_from_en' => []];

$document = [
    '_README' => [
        'what' => 'Translation keys app/ can emit that resources/lang/{ar,en}.json has no entry for. '
            . '__() falls back to its own key, so a missing key renders as correct English and ships '
            . 'raw English to an Arabic merchant: it is invisible to TranslationFileIntegrityTest, '
            . 'which compares the two files against each other.',
        'why_a_baseline' => 'The gate is repo-wide and the debt predates it. Declaring the debt lets '
            . 'the gate bite for NEW strings immediately without reddening in-flight branches for '
            . 'strings they did not write. The baseline is meant to shrink and never to grow.',
        'how_to_change' => 'Translate the string, then rerun '
            . 'tests/Support/Localisation/bin/regenerate-untranslated-baseline.php --write. '
            . 'Editing this file by hand to silence a failure is the one thing it must not be used for, '
            . 'and since Decision 7 neither is regenerating it: see `tightening` below.',
        'not_all_rows_are_defects' => 'Measured 2026-12-05: 34 of the missing_from_ar rows are '
            . 'payment gateway BRAND names (Stripe, Paystack, Mollie, ...) which '
            . 'ArabicInventoryRatchetTest pins as deliberately carrying no Arabic, each with a '
            . 'recorded reason. They are listed here because the fact is true -- ar.json has no row '
            . 'for them -- not because they should be translated. Translating one would be wrong and '
            . 'would redden that ratchet\'s exact count of 35. The list is NOT duplicated here: a '
            . 'duplicated figure is only safe if something checks it, and that one is checked there. '
            . 'So the floor for missing_from_ar is 34, not 0.',
        'deliberate_rows_that_are_not_brand_names' => [
            '#' => 'A row-number column header in ShippingMethodDataTable. The honest Arabic is '
                . '"#", and a value identical to its key would push ArabicInventoryRatchetTest\'s '
                . 'pinned key-identical count from 26 to 27. It wants a disposition, not a '
                . 'translation.',
            'fail' => 'The top-level `message` of ApiResponser::error(), and a machine token: 112 '
                . 'of its 114 sites emit it as a bare PHP string no translator sees, only 2 wrap '
                . 'it in __(), and Gap135ShopperFulfilmentTransitionTest asserts it literally. '
                . 'Translating it would make one response field answer differently by locale and '
                . 'break the Flutter contract. The real defect is the 2 sites that wrap it.',
            'Paymera' => 'A payment gateway brand name, the same class as the 34 below, but it is '
                . 'missing from BOTH files so it is not one of them.',
        ],
        'tightening' => 'DONE -- owner Decision 7 of 2026-12-05 authorised it and it is in force. This list is now a CLOSED SAFE SET: Tests\\Unit\\Localisation\\UntranslatedBaselineIsAClosedSafeSetTest refuses any row that is neither a canonical gateway brand name in PaymentTypeLabel::BRANDS nor one of the dispositioned rows above. So running this script with --write no longer makes a new untranslated PRODUCT string legal: it greens the repo-wide gate and reddens that one. Translate the string instead. Proved in both directions on 2026-12-05 by injecting a sentence, declaring it, and removing both.',
        'generated' => 'Counts are asserted by Tests\\Unit\\Localisation\\RefusalReasonsAreTranslatedTest.',
    ],
    'missing_from_ar' => $missing['ar'],
    'missing_from_en' => $missing['en'],
];

$json = json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";

/*
 * THE FILE IS WRITTEN BEFORE ANYTHING IS PRINTED, AND THAT ORDER IS LOAD-BEARING.
 *
 * Measured 2026-12-05, and it cost a batch: this script was run as
 * `... --write | head -3`, head exited after three lines, and PHP CLI took SIGPIPE on the next
 * printf -- which is the per-key diff, 96 lines for a 48-string batch. The process died BEFORE
 * file_put_contents, so the script reported the new figures and saved nothing. Three earlier
 * batches survived the same pipe only because their diff fitted in the pipe buffer, which is
 * the worst kind of luck: the bug was silent and intermittent.
 *
 * `CLAUDE.md` records the sibling rule for long suites ("do not pipe through tail"); this is the
 * same hazard on a short script, where a truncating pipe looks completely harmless. Writing
 * first makes the pipe unable to lose work, whatever anyone pipes it into.
 */
if (in_array('--write', $argv, true)) {
    file_put_contents($baselinePath, $json);
    echo "written: tests/Support/Localisation/untranslated-app-literals.json\n";
} else {
    echo "(dry run — pass --write to save)\n";
}

printf(
    "scanned %d distinct static keys in app/\n  missing from ar.json: %d (was %d)\n  missing from en.json: %d (was %d)\n",
    count($keys),
    count($missing['ar']),
    count($previous['missing_from_ar'] ?? []),
    count($missing['en']),
    count($previous['missing_from_en'] ?? [])
);

foreach (['ar', 'en'] as $locale) {
    $gone = array_diff_key($previous['missing_from_' . $locale] ?? [], $missing[$locale]);
    $new = array_diff_key($missing[$locale], $previous['missing_from_' . $locale] ?? []);

    /*
     * WHY THE REASON IS COMPUTED AND NOT ASSUMED. A row leaves this file for one of two reasons
     * and they are not interchangeable: the string was TRANSLATED, or the application can no
     * longer EMIT it. The first version printed "TRANSLATED" for both, and it printed it over
     * seven keys that had only ever been a scanner artefact -- which reads as seven translations
     * that never happened.
     */
    foreach ($gone as $key => $file) {
        printf(
            "  [%s] %s  %s\n",
            $locale,
            Coverage::isTranslated($root, $locale, $key) ? 'TRANSLATED ' : 'NOT EMITTED',
            $key
        );
    }

    foreach ($new as $key => $file) {
        printf("  [%s] NEW DEBT    %s  (%s)\n", $locale, $key, $file);
    }
}

