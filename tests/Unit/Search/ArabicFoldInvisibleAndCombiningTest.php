<?php

namespace Tests\Unit\Search;

use App\Support\Search\ArabicSearchText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `CUST-003` — THE FOLD'S OWN CONTRACT, MEASURED AGAINST UNICODE RATHER THAN AGAINST A LIST.
 * =================================================================================================
 *
 * `ArabicSearchText::fold()` states its contract in one line: *"Fold away everything a reader will
 * not type."* This file measures whether it does, and the first draft of it did not — in two
 * classes of character, both of which a merchant cannot see in their own product name:
 *
 *   **1. Combining marks outside `U+064B..U+0652`.** The original range covers the eight tashkeel
 *   plus shadda and sukun, and `U+0670`. It stops one codepoint short of `U+0653 MADDAH ABOVE`,
 *   `U+0654 HAMZA ABOVE` and `U+0655 HAMZA BELOW` — which is exactly how a **decomposed** `أ` is
 *   written: `ا` + `U+0654`. Measured before the fix:
 *
 *       fold("\u{0623}حمد")            -> "احمد"        composed, folded by MAP
 *       fold("\u{0627}\u{0654}حمد")    -> "ا\u{0654}حمد" decomposed, the mark SURVIVES
 *
 *   so the same name in the two normal forms folds two ways and a shopper typing `احمد` reaches
 *   only one of them. NFD Arabic is not exotic: it is what a paste out of some PDF viewers and some
 *   macOS input paths produces, and nothing in this codebase normalises a product name's Unicode
 *   form on the way in (`ProductController` and the vendored writers assign `$request->name`).
 *
 *   **2. Invisible formatting characters — `\p{Cf}`.** Bidi controls (`U+200E LRM`, `U+200F RLM`,
 *   `U+061C ALM`, the embeddings `U+202A..U+202E` and the isolates `U+2066..U+2069`), the
 *   zero-width set (`U+200B..U+200D`) and `U+FEFF`. Mixed Arabic/Latin text — `شاشة 32 بوصة`, a
 *   product name shaped like every screen in a catalogue — routinely carries these when it is
 *   copied out of a browser or a supplier's sheet, because that is how the renderer kept the digits
 *   the right way round. Measured before the fix:
 *
 *       fold("شاشة\u{200F} 32")  ->  "شاشه\u{200F} 32"   the RLM SURVIVES
 *
 *   and `name LIKE '%شاشه 32%'` then misses it on both limbs. **A shopper cannot type an RLM**, so
 *   no query can ever reach that row — the merchant sees a correct name and an empty result set.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS IS THE DECIDED FLOOR AND NOT A NEW DECISION — AND THE OWNER'S HALF IS UNTOUCHED
 * -------------------------------------------------------------------------------------------------
 *
 * Owner decision `J38` is OPEN, and one of the two things it asks is *"how far should Arabic search
 * normalise"*. Nothing here answers that. `ArabicSearchText`'s docblock lists what the slice
 * deliberately does **not** do — prose typography, stemming, a synonym dictionary, fuzzy matching,
 * transliteration — and every one of those is still absent. Removing a character **that cannot be
 * typed** from both sides of the comparison is the floor the class already claimed to implement;
 * this file is the instrument that holds it to the claim. Anything that changes which *words* match
 * which other *words* remains the owner's.
 *
 * -------------------------------------------------------------------------------------------------
 * THE SAFE SET IS ENUMERATED, NOT THE DANGEROUS ONE  (`CLAUDE.md` §3)
 * -------------------------------------------------------------------------------------------------
 *
 * A list of marks to strip is always short by the one nobody thought of — which is precisely how
 * `U+0653..U+0655` were missed by a range that looked complete. So
 * {@see self::every_arabic_nonspacing_mark_is_folded_away} walks **every codepoint of the five
 * Arabic blocks** and asserts the PROPERTY: if Unicode calls it a nonspacing mark, the fold must
 * remove it. A mark added to Unicode, or a block this file did not think of, is covered by the
 * property rather than by an enumeration. {@see self::every_arabic_letter_survives_the_fold} is the
 * other half, and it is what stops an over-stripping mutant passing: a fold that returned `''`, or
 * one that stripped `\p{Arabic}` wholesale, satisfies the first assertion completely.
 *
 * And the Latin invariant the whole slice rests on is asserted here at character level
 * ({@see self::a_latin_name_folds_byte_identically_apart_from_case}) as well as at the three doors
 * in `Tests\Feature\Storefront\ArabicProductSearchTest`: neither strip may touch a name that
 * carries no Arabic mark and no format character, or a Latin-script query's answer changes and this
 * slice is forbidden to do that.
 */
final class ArabicFoldInvisibleAndCombiningTest extends TestCase
{
    /** The five Unicode blocks that carry Arabic-script characters. */
    private const ARABIC_BLOCKS = [
        [0x0600, 0x06FF],   // Arabic
        [0x0750, 0x077F],   // Arabic Supplement
        [0x08A0, 0x08FF],   // Arabic Extended-A
        [0xFB50, 0xFDFF],   // Arabic Presentation Forms-A
        [0xFE70, 0xFEFF],   // Arabic Presentation Forms-B
    ];

    /**
     * "What is in the table" and "what the shopper types", where the only difference is a character
     * the shopper has no key for.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function invisibleDifferencePairs(): array
    {
        return [
            /* ---- combining marks the original U+064B..U+0652 range stopped short of ---- */
            'decomposed hamza above (U+0654)'  => ["\u{0627}\u{0654}حمد", 'احمد'],
            'decomposed hamza below (U+0655)'  => ["\u{0627}\u{0655}ضاءة", 'اضاءه'],
            'decomposed maddah above (U+0653)' => ["\u{0627}\u{0653}لة", 'اله'],
            'small high marks (U+0610)'        => ["شا\u{0610}شة ذكية", 'شاشه ذكيه'],
            'quranic mark mid-word (U+06DF)'   => ["حا\u{06DF}سوب", 'حاسوب'],

            /* ---- invisible formatting, the shape a copied catalogue name really has ---- */
            'RLM after an arabic word'   => ["شاشة\u{200F} 32 بوصة", 'شاشه 32 بوصه'],
            'LRM bracketing the digits'  => ["شاشة \u{200E}32\u{200E} بوصة", 'شاشه 32 بوصه'],
            'ALM (U+061C)'               => ["شاشة\u{061C} ذكية", 'شاشه ذكيه'],
            'ZWNJ mid-word'              => ["شاشة\u{200C}ذكية", 'شاشهذكيه'],
            'ZWJ mid-word'               => ["شاشة\u{200D}ذكية", 'شاشهذكيه'],
            'zero width space mid-word'  => ["شاشة\u{200B}ذكية", 'شاشهذكيه'],
            'BOM mid-string'             => ["شاشة\u{FEFF} ذكية", 'شاشه ذكيه'],
            'bidi embedding (U+202B)'    => ["\u{202B}شاشة ذكية\u{202C}", 'شاشه ذكيه'],
            'bidi isolate (U+2066)'      => ["شاشة \u{2066}32\u{2069}", 'شاشه 32'],
        ];
    }

    #[Test]
    #[DataProvider('invisibleDifferencePairs')]
    public function a_character_the_shopper_cannot_type_does_not_change_the_fold(string $stored, string $typed): void
    {
        $this->assertSame(
            ArabicSearchText::fold($typed),
            ArabicSearchText::fold($stored),
            'A merchant cannot see this character in their own product name and a shopper has no '
            . 'key for it, so it must not decide whether the product is findable.'
        );
    }

    /**
     * THE PROPERTY, OVER EVERY CODEPOINT OF THE ARABIC BLOCKS.
     *
     * Not "these 105 marks are stripped" — an enumeration goes stale the moment Unicode adds one,
     * and a range that looked complete is what missed `U+0653..U+0655` in the first place.
     */
    #[Test]
    public function every_arabic_nonspacing_mark_is_folded_away(): void
    {
        $survived = [];
        $examined = 0;

        foreach (self::ARABIC_BLOCKS as [$low, $high]) {
            for ($cp = $low; $cp <= $high; $cp++) {
                $char = mb_chr($cp, 'UTF-8');

                if ($char === false || ! preg_match('/^\p{Mn}$/u', $char)) {
                    continue;
                }

                $examined++;

                /* Between two letters, so a fold that merely trims the ends cannot pass. */
                if (str_contains(ArabicSearchText::fold('ش' . $char . 'ب'), $char)) {
                    $survived[] = sprintf('U+%04X', $cp);
                }
            }
        }

        /* PREMISE: the walk really found marks. A broken `mb_chr` would otherwise read green. */
        $this->assertGreaterThan(90, $examined,
            'premise: the Arabic blocks carry many nonspacing marks and the walk must see them.');

        $this->assertSame([], $survived,
            'These Arabic nonspacing marks survive the fold, so a name carrying one is not '
            . 'reachable by a shopper typing the same word without it: ' . implode(' ', $survived));
    }

    /**
     * THE OVER-STRIP CONTROL. Without this, a fold that deleted every Arabic character — or
     * returned the empty string — passes the census above with nothing to report.
     */
    #[Test]
    public function every_arabic_letter_survives_the_fold(): void
    {
        $lost = [];
        $examined = 0;

        foreach (self::ARABIC_BLOCKS as [$low, $high]) {
            for ($cp = $low; $cp <= $high; $cp++) {
                $char = mb_chr($cp, 'UTF-8');

                /* Letters only: marks are meant to go, and digits/punctuation are mapped. */
                if ($char === false || ! preg_match('/^\p{L}$/u', $char)) {
                    continue;
                }

                /* The MAP deliberately rewrites these letters; that is the feature, not a loss. */
                if (array_key_exists($char, ArabicSearchText::MAP)) {
                    continue;
                }

                /*
                 * `U+0640 TATWEEL` is the one Arabic character that is a LETTER by Unicode category
                 * (`Lm`, a modifier letter) and yet carries no sound and is removed on purpose — it
                 * is the kashida a typesetter stretches a word with. The original fold already
                 * stripped it and `ArabicSearchTextTest`'s `tatweel` pair asserts that it must.
                 * Excluded here so this control measures real letters; the first draft of this file
                 * did not exclude it and reported it as an erased letter, which it is not.
                 */
                if ($char === "\u{0640}") {
                    continue;
                }

                $examined++;

                if (ArabicSearchText::fold($char) === '') {
                    $lost[] = sprintf('U+%04X', $cp);
                }
            }
        }

        $this->assertGreaterThan(500, $examined,
            'premise: the Arabic blocks carry many letters and the walk must see them.');

        $this->assertSame([], $lost,
            'The fold erased Arabic letters, which would make unrelated products match each '
            . 'other: ' . implode(' ', $lost));
    }

    /**
     * THE LATIN INVARIANT, AT CHARACTER LEVEL.
     *
     * The slice may not change what a Latin-script query returns. Both new strips are restricted —
     * one to Arabic-script nonspacing marks, the other to format characters — so an ordinary Latin
     * name must come out of the fold as nothing but its own lower case. A `\p{Mn}` strip without
     * the script restriction would fold a decomposed `Café` to `Cafe` and break this.
     */
    #[Test]
    public function a_latin_name_folds_byte_identically_apart_from_case(): void
    {
        $names = [
            'Sony — WH-1000XM5 (Blue) 2024',
            "Caf\u{00E9} Grinder, 32\" Pro",
            "Caf\u{0065}\u{0301} Grinder",      // decomposed Latin: the accent must SURVIVE
            'A-B_C.D/E+F 100%',
        ];

        foreach ($names as $name) {
            $this->assertSame(
                mb_strtolower($name, 'UTF-8'),
                ArabicSearchText::fold($name),
                'A Latin name must fold to its own lower case and nothing else.'
            );
        }
    }

    /**
     * THE THREE PASSES COMMUTE — AND THIS TEST EXISTS BECAUSE A MUTANT SURVIVED.
     *
     * `fold()` is "lower-case, strip the Arabic marks, strip the format characters, apply the MAP".
     * The first draft of its closing comment claimed the MAP had to run LAST or NFC and NFD would
     * not converge. Reordering the passes was run as a mutation and **passed every test**, because
     * the claim was false: a mark the MAP strands is removed by the strip in the next pass anyway.
     *
     * So rather than drop the mutant as uninteresting, the real property is asserted here. The
     * three passes commute because of three facts about `MAP`, each of which a future entry could
     * break — a multi-character key, a key that is itself a combining mark, or a value that is one.
     * Any of those makes the pass order start to matter silently; this turns red instead.
     *
     * The commutation itself is then measured over generated strings drawn from the whole alphabet
     * in play, not argued from the three facts.
     */
    #[Test]
    public function the_three_passes_commute(): void
    {
        $marks = '/(?:(?=\p{Mn})\p{Arabic}|\x{0640})/u';
        $formats = '/\p{Cf}/u';
        $map = ArabicSearchText::MAP;

        foreach (array_keys($map) as $key) {
            $this->assertSame(1, mb_strlen($key, 'UTF-8'), sprintf(
                'MAP key %s is more than one character. `strtr` is a longest-match pass, so a '
                . 'multi-character key can straddle a mark the strip would have removed and the '
                . 'order of the passes stops being free.', bin2hex($key)));

            $this->assertSame(0, preg_match($marks, $key) + preg_match($formats, $key), sprintf(
                'MAP key %s is itself stripped, so mapping first and stripping first differ.',
                bin2hex($key)));
        }

        foreach (array_values($map) as $value) {
            $this->assertSame(0, preg_match($marks, $value) + preg_match($formats, $value), sprintf(
                'MAP value %s would be removed by a strip, so the order of the passes matters.',
                bin2hex($value)));
        }

        /* Every character this fold can meet, including the ones it is meant to delete. */
        $alphabet = array_merge(
            array_keys($map),
            array_values($map),
            ["\u{0653}", "\u{0654}", "\u{0655}", "\u{064B}", "\u{0651}", "\u{0670}",
             "\u{0640}", "\u{06DF}", "\u{0610}",
             "\u{200B}", "\u{200C}", "\u{200E}", "\u{200F}", "\u{FEFF}", "\u{061C}", "\u{202B}"],
            ['\u{0634}', '\u{0628}', 'a', 'Z', '7', ' ', '-']
        );

        mt_srand(7);
        $disagreements = 0;

        for ($i = 0; $i < 20000; $i++) {
            $sample = '';

            for ($j = 0, $length = mt_rand(1, 8); $j < $length; $j++) {
                $sample .= $alphabet[mt_rand(0, count($alphabet) - 1)];
            }

            $lowered = mb_strtolower($sample, 'UTF-8');

            $shipped = strtr(
                (string) preg_replace($formats, '', (string) preg_replace($marks, '', $lowered)),
                $map
            );

            $reordered = (string) preg_replace(
                $formats, '', (string) preg_replace($marks, '', strtr($lowered, $map))
            );

            if ($shipped !== $reordered) {
                $disagreements++;
            }

            /* And the shipped composition really is what `fold()` does. */
            if ($i < 200) {
                $this->assertSame($shipped, ArabicSearchText::fold($sample),
                    'premise: fold() is lower-case, strip marks, strip formats, apply MAP.');
            }
        }

        $this->assertSame(0, $disagreements,
            'Mapping before stripping and stripping before mapping gave different answers, so '
            . "fold()'s pass order is load-bearing and its comment must say which order and why.");
    }

    /**
     * Folding stays total and idempotent once the strips are in: a fold of a fold is the fold.
     * A non-idempotent fold would mean the stored column and a re-folded query could disagree.
     */
    #[Test]
    public function the_fold_is_idempotent_over_every_pair(): void
    {
        foreach (self::invisibleDifferencePairs() as $label => [$stored, $typed]) {
            $once = ArabicSearchText::fold($stored);

            $this->assertSame($once, ArabicSearchText::fold($once), "not idempotent: {$label}");
            $this->assertNotSame('', $once, "folded to nothing: {$label}");
            $this->assertNotSame('', ArabicSearchText::fold($typed), "folded to nothing: {$label}");
        }
    }
}
