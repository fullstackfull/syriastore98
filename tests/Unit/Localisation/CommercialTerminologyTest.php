<?php

namespace Tests\Unit\Localisation;

use PHPUnit\Framework\TestCase;
use Tests\Support\Localisation\TranslatableLiteralScanner as Scanner;
use Tests\Support\Localisation\TranslationCoverage as Coverage;

/**
 * P03-D-03 — THE OWNER'S WORDING RULINGS, EACH PINNED TO THE STRING IT GOVERNS.
 * ============================================================================
 *
 * Owner Decision 6 of 2026-12-05 (`docs/development/OWNER-DECISIONS-2026-12-05.md` §6) ruled on
 * five wordings that engineering had deliberately left alone, because each was a product choice
 * rather than a defect. This file is the ruling expressed as assertions, so the next lane cannot
 * undo one by accident and the glossary cannot drift away from the files it describes.
 *
 * WHY A TEST AND NOT ONLY A GLOSSARY. `docs/development/phase-3/ARABIC-COMMERCIAL-GLOSSARY.md`
 * states the terms; nothing read it. This repository has already paid for a document that stated a
 * rule the code did not implement (`GAP-305`, and the stale `P03-D-03` traceability row that four
 * corpus files had already refuted). A glossary term that is not asserted is a claim, and the
 * project's own rule is that a claim needs an instrument.
 *
 * WHAT THIS FILE DOES NOT CLAIM. **No native Arabic speaker has read these strings.** The
 * assertions below check CONSISTENCY against the owner's named terms — that `flash sale` reads
 * `عرض خاطف` everywhere rather than four different ways, that `trial` is not the judicial sense,
 * that two different balances stay two. They cannot and do not establish that the Arabic is good
 * Arabic. `docs/development/phase-3/P03-D-03-ARABIC-NATIVE-REVIEW.md` is the artefact a native
 * speaker signs, and it is UNSIGNED.
 *
 * THE SET IS DERIVED, NOT LISTED. Every case below starts from `en.json`'s own keys and asks the
 * question of all of them, so a flash-sale string added tomorrow is governed without anyone
 * remembering to add it here. `CLAUDE.md`'s rule: enumerate the safe set, never the dangerous one.
 */
final class CommercialTerminologyTest extends TestCase
{
    /**
     * The owner's approved rendering of "flash sale", and the four it replaces.
     *
     * Measured in `ar.json` on 2026-12-05, before this change: `بيع فلاش` (transliteration),
     * `بيع فجائي` (the vendored rendering, "sudden sale"), `البيع الفوري` ("immediate sale"),
     * `التخفيض السريع` / `العروض السريعة` ("fast discount/offers") and `صفقة فلاش` — FIVE
     * renderings of one product feature, across 24 strings, so a merchant reading the Arabic
     * admin could not tell they named the same screen. `عرض خاطف` is the owner's ruling.
     */
    private const FLASH_SALE_TERM = 'خاطف';

    /** @var list<string> the renderings the ruling retires; a value may contain none of them */
    private const FLASH_SALE_RETIRED = ['فلاش', 'فجائي', 'الفوري', 'السريع', 'السريعة'];

    /**
     * Keys whose English mentions a flash sale but which are NOT about the product feature.
     *
     * The enumerated SAFE set for the case below. `'in a flash'` is an English idiom meaning
     * "quickly" and its Arabic (`في لحظة`) is a translation of the idiom, not of the feature.
     */
    private const FLASH_IDIOM = [
        'Land new clients in a flash, and get paid just as fast. Create proposal templates and pitch your future clients. Turn your accepted proposals into payable invoices, send reminders, and get paid fast - all in one place!' => 'the English idiom "in a flash", not the flash-sale feature',
    ];

    /** The owner's ruling on trial days, verbatim from Decision 6. */
    private const TRIAL_TERM = 'أيام الفترة التجريبية';

    /** The judicial sense of "trial", which is what three values used. */
    private const TRIAL_COURT = 'محاكمة';

    /** `النقل البحري` — *sea freight*, which is what `Shipping` was translated as. */
    private const SEA_FREIGHT = 'النقل البحري';

    /** The general term for shipping/delivery, which is what every one of those sites means. */
    private const SHIPPING_TERM = 'الشحن';

    private static function decode(string $relative): array
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : [];
    }

    private static function en(): array
    {
        return self::decode('resources/lang/en.json');
    }

    private static function ar(): array
    {
        return self::decode('resources/lang/ar.json');
    }

    /*
    |--------------------------------------------------------------------------
    | premises — a derived census that derives nothing passes vacuously
    |--------------------------------------------------------------------------
    */

    public function test_premise_both_files_parse_and_carry_the_subjects_of_this_ruling(): void
    {
        $en = self::en();
        $ar = self::ar();

        $this->assertGreaterThan(4000, count($en), 'en.json did not parse, or is not the file.');
        $this->assertGreaterThan(4000, count($ar), 'ar.json did not parse, or is not the file.');

        $this->assertGreaterThanOrEqual(20, count($this->flashSaleKeys()),
            'found ' . count($this->flashSaleKeys()) . ' flash-sale keys in en.json; the pattern '
            . 'no longer matches the feature and the case below would pass vacuously.');
        $this->assertGreaterThanOrEqual(10, count($this->trialKeys()),
            'found ' . count($this->trialKeys()) . ' trial keys in en.json; the pattern is stale.');
    }

    /*
    |--------------------------------------------------------------------------
    | the rulings
    |--------------------------------------------------------------------------
    */

    /** Decision 6: *"Use `عرض خاطف` for flash sale where appropriate."* */
    public function test_flash_sale_is_rendered_with_the_approved_term(): void
    {
        $ar = self::ar();
        $offenders = [];

        foreach ($this->flashSaleKeys() as $key) {
            $value = $ar[$key] ?? null;

            if ($value === null) {
                $offenders[] = sprintf('[no Arabic row] %s', $key);

                continue;
            }

            foreach (self::FLASH_SALE_RETIRED as $retired) {
                if (str_contains($value, $retired)) {
                    $offenders[] = sprintf('[%s] %s', $retired, $key);

                    continue 2;
                }
            }

            if (! str_contains($value, self::FLASH_SALE_TERM)) {
                $offenders[] = sprintf('[no %s] %s', self::FLASH_SALE_TERM, $key);
            }
        }

        sort($offenders);

        $this->assertSame([], $offenders, sprintf(
            "%d flash-sale string(s) do not use the owner's approved term %s.\n\nDecision 6 of "
            . "2026-12-05 ruled on this wording; five renderings of one feature were measured in "
            . "ar.json. A key whose English mentions a flash sale but which is not about the "
            . "feature belongs in self::FLASH_IDIOM with its reason, not in a pattern "
            . "exception.\n\n  %s",
            count($offenders), self::FLASH_SALE_TERM, implode("\n  ", $offenders)
        ));
    }

    /** Decision 6: *"Translate trial days as `أيام الفترة التجريبية`, not judicial trial."* */
    public function test_no_arabic_value_renders_a_plan_trial_as_a_court_trial(): void
    {
        $offenders = [];

        foreach (self::ar() as $key => $value) {
            if (is_string($value) && str_contains($value, self::TRIAL_COURT)) {
                $offenders[] = sprintf('%s  =>  %s', $key, $value);
            }
        }

        sort($offenders);

        $this->assertSame([], $offenders, sprintf(
            "%d Arabic value(s) render a SaaS plan trial as %s — the judicial sense, a court "
            . "trial. A merchant reading `أيام المحاكمة` on the plan form is being told about "
            . "litigation. Decision 6 names the correct term: %s.\n\n  %s",
            count($offenders), self::TRIAL_COURT, self::TRIAL_TERM, implode("\n  ", $offenders)
        ));
    }

    /** The two keys Decision 6 names, with the wording it names. */
    public function test_the_two_trial_day_labels_carry_the_approved_wording(): void
    {
        $ar = self::ar();

        $this->assertSame('أدخل ' . self::TRIAL_TERM, $ar['Enter Trial days'] ?? null,
            '`Enter Trial days` is the plan form\'s own field label and Decision 6 names its wording.');
        $this->assertSame(self::TRIAL_TERM, $ar['Trial Days'] ?? null,
            '`Trial Days` is the column header beside it; the two must agree.');
    }

    /**
     * `Shipping` WAS TRANSLATED AS *SEA FREIGHT*, ON EVERY SCREEN THAT NAMES IT.
     *
     * `ar.json` carried `"Shipping": "النقل البحري"` — `النقل البحري` is specifically **maritime**
     * freight. Store Syria's merchants ship by courier and by hand inside Syria; almost none of
     * them ship by sea, and a shopper reading it at checkout is being told their parcel goes on a
     * boat. It is not a nuance: `Shipping` is the sidebar navigation entry and the checkout's own
     * charge row, so the wrong word was on 22 call sites and, per the Phase 2.5 evidence sweep,
     * on the chrome of every merchant screen in the product.
     *
     * The correct term is `الشحن`, the general word for shipping/delivery, which `ar.json` ALREADY
     * used for `Shipping Charge`, `Shipping Method`, `Free Shipping` and the rest — so the defect
     * was one key disagreeing with its own family, which is why no reader caught it.
     *
     * Found by `PRICE-006` while adding the shopper price breakdown's own shipping row: the panel
     * would have printed *sea freight* beside a courier charge.
     *
     * THE CENSUS IS OVER EVERY VALUE, NOT OVER THE ONE KEY. A single-key assertion would pass the
     * day somebody reintroduces the phrase on `Shipping Type` or `Shipping Zone`. Any Arabic value
     * that really is about sea freight would have to be declared here with its reason.
     */
    public function test_shipping_is_not_rendered_as_sea_freight(): void
    {
        $offenders = [];

        foreach (self::ar() as $key => $value) {
            if (is_string($value) && str_contains($value, self::SEA_FREIGHT)) {
                $offenders[] = sprintf('%s  =>  %s', $key, $value);
            }
        }

        sort($offenders);

        $this->assertSame([], $offenders, sprintf(
            "%d Arabic value(s) render shipping as %s — sea freight. Store Syria's merchants ship "
            . "by courier inside Syria; the general term is %s, which this file already uses for "
            . "every other member of the Shipping family.

  %s",
            count($offenders), self::SEA_FREIGHT, self::SHIPPING_TERM, implode("\n  ", $offenders)
        ));

        $this->assertSame(self::SHIPPING_TERM, self::ar()['Shipping'] ?? null,
            '`Shipping` is the navigation entry and the checkout charge row. The absence asserted '
            . 'above is satisfied by deleting the key; this says what it must actually say.');
    }

    /**
     * Decision 6: *"Preserve the distinction between available balance and wallet balance. Do not
     * merge different financial concepts merely to simplify translation."*
     *
     * These two refusals are emitted by ONE controller about TWO different pots of money. A single
     * Arabic sentence for both would tell a merchant their wallet is short when their available
     * balance is, which is a different number and a different remedy.
     */
    public function test_available_balance_and_wallet_balance_are_not_merged(): void
    {
        $ar = self::ar();

        $available = $ar['Insufficient available balance.'] ?? null;
        $wallet = $ar['Insufficient wallet balance.'] ?? null;

        $this->assertNotNull($available, 'the available-balance refusal lost its Arabic row.');
        $this->assertNotNull($wallet, 'the wallet-balance refusal lost its Arabic row.');
        $this->assertNotSame($available, $wallet,
            'the two refusals now read identically in Arabic, so two different balances have been '
            . 'merged into one sentence. Decision 6 refuses exactly that: if the product means one '
            . 'thing by both, the ENGLISH is the bug.');

        $this->assertStringContainsString('المتاح', $available,
            'the available-balance refusal no longer names the available balance.');
        $this->assertStringContainsString('المحفظة', $wallet,
            'the wallet-balance refusal no longer names the wallet.');

        $this->assertSame('الرصيد المتاح', $ar['Available Balance'] ?? null,
            'the label and the refusal must name the same pot.');
        $this->assertSame('الرصيد المتاح:', $ar['Available balance:'] ?? null,
            'the storefront label and the merchant label must name the same pot.');
    }

    /**
     * The same rule, on the pair this change found while applying it.
     *
     * `Deduct Balance` read `سحب رصيد` — *withdraw* balance. Withdrawal is a different financial
     * concept in this product: it has its own table (`store_withdrawals`), its own approval screen
     * and its own refusal (`Withdrawal rejected and balance returned.`). An operator deducting
     * balance is not making a withdrawal, and the sibling control `Deduct Finance Balance` already
     * read `خصم رصيد مالي`, so the two buttons named different operations.
     */
    public function test_deducting_balance_is_not_rendered_as_withdrawing_it(): void
    {
        $ar = self::ar();

        $this->assertSame('خصم رصيد', $ar['Deduct Balance'] ?? null,
            '`Deduct Balance` must read as a deduction, not as a withdrawal (`سحب`), which this '
            . 'product settles through a different table and a different screen.');
        $this->assertStringContainsString('خصم', $ar['Deduct Finance Balance'] ?? null ?: '',
            'the sibling control must agree with it.');
        $this->assertStringContainsString('سحب', $ar['Withdrawal rejected and balance returned.'] ?? null ?: '',
            'withdrawal keeps `سحب`; this case is about not spending that word on a deduction.');
    }

    /**
     * Decision 6: *"Correct the malformed English customer-success sentence."*
     *
     * `'Customer successfully Add.'` is not a sentence. It is also the KEY, and in this project the
     * key is what an English reader is shown, so the malformation shipped to every English
     * merchant who imported a WooCommerce customer. Its Arabic was the word-salad that follows
     * from translating it literally: `العميل بنجاح إضافة.`
     */
    public function test_the_malformed_customer_success_sentence_is_gone(): void
    {
        $keys = Scanner::scanDirectory(dirname(__DIR__, 3) . '/app', dirname(__DIR__, 3) . '/');

        $this->assertArrayNotHasKey('Customer successfully Add.', $keys,
            'app/ still emits the malformed sentence `Customer successfully Add.` — and the key IS '
            . 'the English rendering, so correcting it means correcting the call site, not only '
            . 'the language files.');

        $root = dirname(__DIR__, 3);

        foreach (['en', 'ar'] as $locale) {
            $this->assertTrue(Coverage::isTranslated($root, $locale, 'Customer added successfully.'),
                "the corrected sentence does not resolve in {$locale}.");
        }

        $this->assertSame('تمت إضافة العميل بنجاح.', self::ar()['Customer added successfully.'] ?? null,
            'the corrected sentence must follow the house style already in ar.json '
            . '(`تمت إضافة الرصيد بنجاح.`), not the word-for-word order of the broken English.');
    }

    /*
    |--------------------------------------------------------------------------
    | derivation
    |--------------------------------------------------------------------------
    */

    /** @return list<string> every en.json key about the flash-sale feature */
    private function flashSaleKeys(): array
    {
        $keys = [];

        foreach (array_keys(self::en()) as $key) {
            if (array_key_exists($key, self::FLASH_IDIOM)) {
                continue;
            }

            if (preg_match('/flash\s*(sale|deal)|flashsale/i', (string) $key)) {
                $keys[] = (string) $key;
            }
        }

        return $keys;
    }

    /** @return list<string> every en.json key about a plan trial */
    private function trialKeys(): array
    {
        $keys = [];

        foreach (array_keys(self::en()) as $key) {
            if (preg_match('/\btrial\b/i', (string) $key)) {
                $keys[] = (string) $key;
            }
        }

        return $keys;
    }
}
