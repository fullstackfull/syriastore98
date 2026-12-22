<?php

namespace Tests\Unit\Localisation;

use PHPUnit\Framework\TestCase;

/**
 * `resources/lang/en.json` HAD NO VALUE RATCHET AT ALL, AND THAT IS HOW THREE USER-VISIBLE
 * ENGLISH LABELS WERE SILENTLY REGRESSED WITH EVERY GATE GREEN OVER IT.
 * =================================================================================================
 *
 * Measured 2026-12-03 while integrating the `J180`/`J181` coupon lane. A helper of that lane
 * rewrote English values to equal their keys. It regressed exactly the three entries pinned below
 * -- `"cod": "Cash on delivery"` became `"cod"`, `"pending": "Pending"` became `"pending"`, and
 * `"Attribute Terms": "Terms"` became `"Attribute Terms"` -- plus a run of trailing-space flips.
 * The full Unit, Contract, tenancy and security suites were all green over it. It was caught only
 * because that lane read its own diff, and it reported the missing ratchet rather than leaving it.
 *
 * `ar.json` HAS a ratchet (`ArabicInventoryRatchetTest`); `en.json` had none.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY THE OBVIOUS RULE IS THE WRONG RULE, AND WOULD HAVE BEEN WORSE THAN NOTHING
 * -------------------------------------------------------------------------------------------------
 *
 * The reflex is "a value must not equal its key". **That is backwards for this file.** `en.json` is
 * keyed by English text, so a value equal to its key is the NORMAL and correct case: measured
 * 5,795 of 5,816 entries. A rule forbidding it would fail on 99.6% of the file, and the only way to
 * make it pass would be to delete it.
 *
 * What actually distinguishes the fragile entries is that their value carries information the key
 * does not. There are **three**, and they are a short lowercase code or an abbreviation whose
 * English rendering lives only in the value. Those three are the entire population a
 * key-collapsing edit can destroy, which is why they are pinned literally rather than counted.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE WHITESPACE VARIANTS ARE COUNTED, NOT PINNED, AND THEY ARE NOT NOISE
 * -------------------------------------------------------------------------------------------------
 *
 * Eighteen further entries differ from their key by leading or trailing whitespace ALONE. They look
 * like dirt and they are load-bearing: `CLAUDE.md` records that `__('Permission denied')` renders
 * as `'Permission denied '` -- 18 bytes with a trailing space -- *because the key itself carries
 * it*, which is why a refusal-flash assertion can key on that string. Two entries are a
 * both-directions pair (`'Plan Name' => 'Plan Name '` AND `'Plan Name ' => 'Plan Name'`), so
 * "normalise the file" is not a safe tidy-up either. They are bounded by count because their exact
 * spelling is churn, while their disappearance would be a behaviour change.
 *
 * Both assertions are two-directional: a NEW content-bearing entry fails this test and has to be
 * declared here, which is the same discipline the rest of this repository's censuses use.
 *
 * -------------------------------------------------------------------------------------------------
 *  EVERY KEY COMPARISON CASTS, BECAUSE ONE `en.json` KEY IS NOT A STRING
 * -------------------------------------------------------------------------------------------------
 *
 * `json_decode($json, true)` builds a PHP **array**, and PHP arrays cast a decimal-integer-like
 * string key to an `int`. `en.json` carries exactly one: the phone number `"18761234567"`, whose
 * value is the *string* `'18761234567'`. So `$k !== $v` is strictly TRUE for an entry that is
 * semantically identical, and this census counted 19 whitespace-only variants where there are 18.
 * Caught by cross-checking the figures against an independent reading of the same file in another
 * language; a single implementation would simply have recorded 19 and been wrong for ever, with the
 * phone number silently classified as a trailing-space variant.
 */
final class EnglishValueInventoryRatchetTest extends TestCase
{
    /**
     * The only `en.json` entries whose value carries information its key does not.
     * Adding one is a deliberate act and belongs here; losing one is the measured regression.
     */
    private const CONTENT_BEARING = [
        'Attribute Terms' => 'Terms',
        'cod' => 'Cash on delivery',
        'pending' => 'Pending',

        /*
         * ADDED 2026-12-05, DELIBERATELY, which is what this const's docblock asks for.
         *
         * All three are keys that are NOT English prose, so the usual key-to-key entry would
         * ship the key itself to an English reader -- a merchant configuring Paymera saw
         * `PAYMERA_TERMINAL_ID` as the form label beside its input, and an unrecognised order
         * status rendered as `status_unrecognised`. They are exactly the shape this const
         * describes: a short code or an identifier whose English rendering can only live in the
         * value. Found while closing the repo-wide translation gaps, because the Arabic cannot be
         * written without deciding what the English says first.
         */
        'PAYMERA_TERMINAL_ID' => 'Paymera terminal ID',
        'PAYMERA_USERNAME' => 'Paymera username',
        'status_unrecognised' => 'Unrecognised status',
    ];

    /** Entries differing from their key by leading/trailing whitespace only. "Last Name" left it on 2026-12-22 (R06). */
    private const WHITESPACE_ONLY_COUNT = 17;

    /** @return array<string,string> */
    private function english(): array
    {
        $path = dirname(__DIR__, 3) . '/resources/lang/en.json';

        $this->assertFileExists($path, 'resources/lang/en.json is missing');

        $decoded = json_decode((string) file_get_contents($path), true);

        $this->assertIsArray(
            $decoded,
            'resources/lang/en.json did not decode as JSON, so every assertion below would be '
            . 'vacuous: ' . json_last_error_msg()
        );

        return $decoded;
    }

    public function test_the_premise_a_value_equal_to_its_key_is_the_normal_case_in_this_file(): void
    {
        $english = $this->english();
        $identical = array_filter($english, static fn ($v, $k): bool => (string) $k === $v, ARRAY_FILTER_USE_BOTH);

        $this->assertGreaterThan(
            count($english) * 0.9,
            count($identical),
            'PREMISE GONE. This file is keyed by English text, so the overwhelming majority of '
            . 'values equal their key. If that is no longer true, en.json has been restructured '
            . 'and the reasoning in this docblock -- in particular WHY "a value must not equal '
            . 'its key" is the wrong rule here -- must be re-read before trusting either '
            . 'assertion below.'
        );
    }

    public function test_every_entry_whose_value_carries_more_than_its_key_is_declared(): void
    {
        $english = $this->english();

        $contentBearing = array_filter(
            $english,
            static fn ($v, $k): bool => is_string($v) && trim((string) $k) !== trim($v),
            ARRAY_FILTER_USE_BOTH
        );

        ksort($contentBearing);
        $expected = self::CONTENT_BEARING;
        ksort($expected);

        $this->assertSame(
            $expected,
            $contentBearing,
            'The set of en.json entries whose value says something its key does not has CHANGED. '
            . 'If one is MISSING, a user-visible English label has been collapsed to its key and '
            . 'the product now prints a bare code where it used to print prose -- the measured '
            . '2026-12-03 regression this file exists to catch, which every other gate passed '
            . 'over. If one is NEW, declare it in self::CONTENT_BEARING.'
        );
    }

    public function test_the_whitespace_only_variants_are_still_there(): void
    {
        $english = $this->english();

        $whitespaceOnly = array_filter(
            $english,
            static fn ($v, $k): bool => is_string($v) && (string) $k !== $v && trim((string) $k) === trim($v),
            ARRAY_FILTER_USE_BOTH
        );

        $this->assertCount(
            self::WHITESPACE_ONLY_COUNT,
            $whitespaceOnly,
            'The number of en.json values differing from their key by whitespace alone has moved. '
            . 'These are not dirt: a trailing space in the KEY is why __(\'Permission denied\') '
            . 'renders as 18 bytes ending in a space, which refusal assertions key on, and one '
            . 'pair differs in BOTH directions so normalising the file is not a safe tidy-up. '
            . 'Re-measure and update this count deliberately; do not strip them.'
        );
    }
}
