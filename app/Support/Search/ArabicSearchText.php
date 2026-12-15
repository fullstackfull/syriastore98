<?php

namespace App\Support\Search;

/**
 * THE ONE ARABIC FOLDER IN THIS REPOSITORY.  `CUST-003`, owner decision `J38`.
 * =================================================================================================
 *
 * Extracted 2026-11-27 from `App\Support\Docs\DocumentationSearch::normalise()`, which had been the
 * only Arabic normaliser here and served only the documentation centre. `GAP-190` sized the
 * storefront half of `CUST-003` — «بحث ذكي ومرادفات وفلاتر ديناميكية» — around that fact, so this
 * class is that half's foundation and the documentation centre now folds through it too.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY ARABIC NEEDS FOLDING AND LATIN MOSTLY DOES NOT
 * -------------------------------------------------------------------------------------------------
 *
 * A shopper types what they hear; the merchant typed what is correct. In Arabic those differ in
 * ways a byte comparison cannot see, and a database collation does not help: MySQL's default
 * `utf8mb4_*_ci` collations are case- and accent-insensitive for Latin and do **nothing** about
 * Arabic orthography.
 *
 *   - `أ إ آ ٱ` are all written for the same alef; a shopper types the bare `ا`.
 *   - `ة` at the end of a word is often typed `ه`  (`شاشة` / `شاشه`).
 *   - `ى` (alef maqsura) is often typed `ي`, and `ئ`/`ؤ` are typed bare.
 *   - Tashkeel (short-vowel marks) and tatweel (`ـ`) are decorative, never typed in a search box,
 *     and DO appear in carefully written product names. **Every** Arabic combining mark is meant
 *     here, not the eight common ones: a range that reached only `U+064B..U+0652` left the three
 *     marks a **decomposed** `أ` is built from (`U+0653..U+0655`) standing, so one name in NFC and
 *     the same name in NFD folded two different ways. See `ARABIC_MARKS`.
 *   - Arabic-Indic digits `٠١٢٣٤٥٦٧٨٩` and ASCII `0123456789` are the same numbers.
 *   - **Invisible formatting characters** — the bidi marks and embeddings, the zero-width set,
 *     `U+FEFF`. A merchant cannot see one in their own product name and a shopper has no key for
 *     one, so a name carrying one was reachable by **no query at all**. See `FORMAT_CONTROLS`.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IS DELIBERATELY NOT HERE
 * -------------------------------------------------------------------------------------------------
 *
 * **No prose typography.** `« » “ ” ’ ‘ — –` are folded by `DocumentationSearch` on top of this,
 * because its corpus is prose. They are NOT folded here, and that is load-bearing rather than an
 * omission: folding an em dash would make a shopper's Latin `Sony - WH-1000` match a product stored
 * `Sony — WH-1000`, which is a row today's search does not return. See
 * `Tests\Unit\Search\ArabicSearchTextTest::the_product_folder_leaves_prose_typography_alone`.
 *
 * **No stemming, no synonym dictionary, no fuzzy matching, no transliteration.** Each is a real
 * improvement and each can be wrong in ways a shopper cannot see. `CUST-003`'s word «مرادفات» can
 * be read as a curated synonym list, and that reading is not engineering's to pick — `J38` already
 * records the unresolved half of this requirement. Orthographic folding is what makes the search
 * usable in Arabic and is all that is claimed.
 *
 * **No extended Arabic-Indic (Persian/Urdu) digits `۰-۹`.** They are a different block from the
 * Arabic-Indic `٠-٩` above. Adding them would change what the documentation centre matches, which
 * is outside this slice; recorded as a lead, not fixed quietly.
 *
 * **No Persian/Urdu LETTER variants, and this one is squarely `J38`'s.** `ک` (`U+06A9` keheh) and
 * `ی` (`U+06CC` farsi yeh) are visually indistinguishable from the Arabic `ك` and `ي` in most
 * fonts, and a supplier's sheet typed on a Persian or Urdu keyboard carries them. Folding them
 * would be a real improvement for a Syrian catalogue — and it is a decision about **which letters
 * of which language count as the same letter**, not about removing a character nobody can type.
 * `J38` asks *"how far should Arabic search normalise"* and this is exactly that question, so it is
 * sized here and left to the owner. The two strips above are not: a mark or a bidi control cannot
 * be typed by anyone, so removing it from both sides of the comparison changes which SPELLINGS
 * match, never which WORDS do.
 *
 * **Length is not preserved.** Measured 2026-11-27: `mb_strtolower("\u{0130}")` (`İ`) returns TWO
 * characters where one went in. Nothing here may therefore assume a folded string is no longer
 * than its input — it is why `products.name_normalised` is a `text` column and not a `varchar(255)`
 * beside `products.name`.
 */
final class ArabicSearchText
{
    /**
     * Single-character substitutions, applied in ONE `strtr` pass after the diacritics are removed.
     *
     * Public because two tests read it: the extraction pin walks its whole key/value alphabet, and
     * the disjointness check proves `DocumentationSearch`'s prose map cannot see its output. A test
     * that hard-codes its own copy of a map is testing its copy.
     *
     * @var array<string, string>
     */
    public const MAP = [
        'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا',
        'ى' => 'ي', 'ئ' => 'ي',
        'ؤ' => 'و',
        'ة' => 'ه',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
    ];

    /**
     * EVERY Arabic-script nonspacing mark, plus tatweel. **A PROPERTY, NOT A RANGE.**
     *
     * This was `/[\x{064B}-\x{0652}\x{0670}\x{0640}]/u` until 2026-12-05 — the eight tashkeel plus
     * shadda, sukun, superscript alef and tatweel. A range that looks complete, and it stopped ONE
     * CODEPOINT SHORT of the three marks that matter most:
     *
     *     U+0653 MADDAH ABOVE · U+0654 HAMZA ABOVE · U+0655 HAMZA BELOW
     *
     * which is exactly how a **decomposed** `أ` is spelled — `ا` + U+0654. So the same product name
     * in NFC and in NFD folded two different ways, and a shopper typing the bare `احمد` reached only
     * one of them. Nothing in this codebase normalises the Unicode form of a product name on the way
     * in, and NFD Arabic is what some PDF and macOS paste paths produce.
     *
     * Expressed as the intersection `(?=\p{Mn})\p{Arabic}` so the next mark Unicode adds is covered
     * without an edit — the safe-set discipline `CLAUDE.md` §3 prescribes, since *"a list of
     * dangerous spellings is always short by the one nobody thought of"* and this range was that
     * list. Measured over the five Arabic blocks on this build's PCRE: **105** marks, against the 10 the range
     * reached. That figure is NOT what the test asserts — a PCRE or Unicode upgrade can move it, and a
     * duplicated figure nothing checks is this project's most repeated defect. The test asserts the
     * PROPERTY (every `\p{Mn}` in those blocks is gone) with a floor as its own premise, so the claim
     * survives the figure changing.
     *
     * **THE SCRIPT RESTRICTION IS LOAD-BEARING.** A bare `\p{Mn}` would also strip Latin combining
     * accents, so a decomposed `Café` would fold to `cafe` and a Latin query's answer would change —
     * which this slice is forbidden to do. `ArabicFoldInvisibleAndCombiningTest` drives a decomposed
     * Latin name as the control.
     *
     * Tatweel (U+0640) keeps its own clause because it is the one Arabic character that is removed
     * on purpose and is **not** a mark: Unicode calls it `Lm`, a modifier letter.
     *
     * **DO NOT CONCLUDE FROM A `SELECT ? = ?` THAT THE ENGINE ALREADY HANDLES THIS.** Measured
     * 2026-12-05 on MariaDB 10.11.14 / `utf8mb4_unicode_ci`, with the decomposed name in a real
     * column: `n = 'اطفال'` returns the row — the operator treats `U+0654` as an ignorable weight —
     * and `n LIKE 'اطفال'`, wildcards or not, returns **nothing**. `LIKE` matching is positional,
     * so a character with no weight still has to be present. Every search door here is `LIKE`, so
     * the strip is necessary and an `=` probe says the opposite. Latin accents are the other case
     * and the two operators agree there. Both in
     * `tests/Support/Security/bin/verify-product-name-fold-on-mysql.php` §4b, asserted.
     */
    private const ARABIC_MARKS = '/(?:(?=\p{Mn})\p{Arabic}|\x{0640})/u';

    /**
     * Invisible formatting characters — bidi controls, the zero-width set and the BOM.
     *
     * `U+200E LRM`, `U+200F RLM`, `U+061C ALM`, the embeddings `U+202A..U+202E`, the isolates
     * `U+2066..U+2069`, `U+200B..U+200D` and `U+FEFF` are all `\p{Cf}`: they occupy no space, a
     * merchant cannot see one in their own product name, and **a shopper has no key for one**.
     *
     * They are not hypothetical in this catalogue's shape. A mixed Arabic/Latin name — `شاشة 32
     * بوصة`, i.e. every screen ever listed — carries them whenever it is copied out of a browser or
     * a supplier's sheet, because that is how the renderer kept the digits the right way round.
     * Measured before this clause existed:
     *
     *     fold("شاشة\u{200F} 32")  ->  "شاشه\u{200F} 32"
     *
     * and `LIKE '%شاشه 32%'` then misses the row on BOTH limbs, so no query whatever can reach it
     * while the merchant looks at a name that reads correctly.
     *
     * Also a property rather than an enumeration, for the same reason as the marks above. It cannot
     * change a Latin answer either: an ordinary name holds no format character, so its fold is
     * byte-identical.
     */
    private const FORMAT_CONTROLS = '/\p{Cf}/u';

    /**
     * Fold away everything a reader will not type.
     *
     * Total: every string has a fold, the empty string folds to itself, and a `preg_replace`
     * failure falls back to the un-stripped text rather than to `null`.
     */
    public static function fold(string $text): string
    {
        $text = mb_strtolower($text, 'UTF-8');

        $text = preg_replace(self::ARABIC_MARKS, '', $text) ?? $text;

        $text = preg_replace(self::FORMAT_CONTROLS, '', $text) ?? $text;

        /*
         * THE ORDER OF THESE THREE PASSES DOES NOT MATTER, AND THAT IS A MEASUREMENT RATHER THAN A
         * GUESS — the first draft of this comment claimed the opposite and was wrong.
         *
         * It read: *"the MAP runs last, and the order is what makes NFC and NFD converge … mapping
         * first would leave the decomposed form's mark stranded on a letter the MAP had already
         * rewritten."* Plausible, and false: a mark stranded by the MAP is removed by the strip in
         * the very next pass either way. Reordering the three passes was run as a mutant and
         * **survived**, which is how the false claim was found.
         *
         * The three commute, for a reason worth keeping because a future `MAP` entry can break it:
         * every `MAP` key is a SINGLE character, no `MAP` key is itself a mark or a format
         * character, and no `MAP` value is either — so no pass can create or destroy another's
         * input. All three facts, and the commutation itself over 200,000 generated strings, are
         * asserted by `ArabicFoldInvisibleAndCombiningTest::the_three_passes_commute`. Add a
         * multi-character key, or one that is a combining mark, and that test says so instead of
         * the order quietly starting to matter.
         *
         * NFC and NFD converge because of the strip, not because of the sequence: decomposed
         * `ا` + U+0654 loses the mark and is already the `ا` that composed `أ` becomes.
         */
        return strtr($text, self::MAP);
    }
}
