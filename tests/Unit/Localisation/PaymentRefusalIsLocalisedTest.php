<?php

namespace Tests\Unit\Localisation;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Tests\Support\Localisation\TranslatableLiteralScanner as Scanner;
use Tests\Support\ScansPhpMethods;
use Tests\TestCase;

/**
 * A PAYMENT REFUSAL MUST BE LOCALISED, AND THE PAYMERA ARM WAS HARDCODED IN THE WRONG LANGUAGE.
 * ============================================================================================
 *
 * `GAP-843` recorded that the generic payment-refusal sentence was in no language file, so an
 * Arabic shopper read English at the moment a payment failed. That half is CLOSED -- the sentence
 * `PaymentFailure::redirectBack()` composes is in both files and resolves (asserted below).
 *
 * MEASURING IT TURNED UP THE SAME DEFECT RUNNING THE OTHER WAY, ON THE SAME GATEWAY, AND IT IS
 * WORSE. `PaymentController::handlePaymeraCallback()` -- the LIVE arm, routed at
 * `GET /store/paymera/callback/{orderId}` -- flashed two payer-facing sentences as **hardcoded
 * Arabic string literals**:
 *
 *     ->with('error', 'انتهت صلاحية جلسة الدفع')   // the pending payment session has expired
 *     ->with('error', 'الطلب قيد المعالجة')         // the lock is held; the order is in flight
 *
 * Neither went through `__()` and neither was a key in any of the sixteen `resources/lang/*.json`
 * files, so:
 *
 *   * an ENGLISH shopper was shown Arabic at the moment their payment failed, and
 *   * no locale could ever change it, because there was no key to translate.
 *
 * `LanguageController`'s own docblock names the first sentence as the one *"a buyer mid-checkout"*
 * meets when `paymera_pending_*` is gone -- i.e. it is shipped, shopper-facing text on a money
 * path, not a developer string.
 *
 * WHY THE ARABIC VALUES ARE VERBATIM. The fix introduces an English key and gives it the EXISTING
 * Arabic as its value, character for character. An Arabic shopper therefore sees exactly what they
 * saw before; only the English shopper's text changes, from Arabic to English. Rewording a refusal
 * is not a localisation change, and two near-identical keys already in `en.json`
 * (`This order is already being processed. Please wait a moment before trying again.`) were
 * deliberately NOT reused for that reason -- reusing one would have silently reworded the Arabic.
 *
 * WHAT THE RATCHET IS KEYED ON, AND WHY IT IS NOT A SHAPE LIST.
 * `RefusalReasonsAreTranslatedTest`'s own docblock records that scoping a census to refusal SHAPES
 * (`with('error', …)`, `withErrors`, `abort`, `throw`) is a dangerous-spellings list -- the sixth
 * shape is the next reader's finding. So the core assertion here is shape-independent: **no
 * Arabic-script string literal anywhere in `PaymentController.php`**. Any hardcoded Arabic
 * sentence reddens it whatever call it is written in, and a key cannot be written in Arabic either
 * (`RefusalReasonsAreTranslatedTest::test_no_translation_key_is_written_in_arabic`).
 *
 * The file-scope is deliberate and is NOT a repo-wide audit: measured 2026-12-14, `app/` holds 159
 * Arabic string literals and nearly all are legitimate -- currency symbols (`ل.س`), Syrian
 * governorate names, the `ArabicSearchText` normalisation table, seeded e-mail templates. This
 * file is at **zero**, which makes zero assertable here and nowhere else.
 */
final class PaymentRefusalIsLocalisedTest extends TestCase
{
    use ScansPhpMethods;

    private const CONTROLLER = 'app/Http/Controllers/PaymentController.php';

    /** key => the Arabic it must carry. The first two are the shipped Arabic, verbatim. */
    private const ADDED = [
        'The payment session has expired.' => 'انتهت صلاحية جلسة الدفع',
        'The order is being processed.' => 'الطلب قيد المعالجة',
        'Payment Failed.' => 'فشلت عملية الدفع.',
        'Something went wrong, Please try again' => 'حدث خطأ ما، يرجى المحاولة مرة أخرى',
        'Failed to initiate Skrill payment. Please try again.'
            => 'تعذر بدء عملية الدفع عبر Skrill. يرجى المحاولة مرة أخرى.',
    ];

    /** @return array<string, string> */
    private function language(string $file): array
    {
        $path = $this->repositoryRoot() . '/resources/lang/' . $file;

        $this->assertFileExists($path);

        $decoded = json_decode((string) file_get_contents($path), true);

        $this->assertIsArray($decoded, "resources/lang/{$file} is not valid JSON: " . json_last_error_msg());

        return $decoded;
    }

    /**
     * Every string literal in a file, comments dropped BY TOKEN TYPE.
     *
     * A regex strip cannot tell a `//` inside a string from a comment, and this file's own prose
     * quotes the two Arabic sentences it exists to forbid -- so a regex census over it would be
     * satisfied, or broken, by the paragraph explaining it. CLAUDE.md §3 records that happening
     * eight times.
     *
     * @return list<array{line: int, text: string}>
     */
    private function stringLiteralsIn(string $relative): array
    {
        $path = $this->repositoryRoot() . '/' . $relative;

        $this->assertFileExists($path);

        $found = [];

        foreach (token_get_all((string) file_get_contents($path)) as $token) {
            if (! is_array($token)) {
                continue;
            }

            if (! in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML], true)) {
                continue;
            }

            $found[] = ['line' => $token[2], 'text' => $token[1]];
        }

        return $found;
    }

    /*
    |--------------------------------------------------------------------------
    | premises — a source census that reads nothing passes vacuously
    |--------------------------------------------------------------------------
    */

    public function test_the_premise_that_the_scan_reads_the_payment_controller(): void
    {
        $literals = $this->stringLiteralsIn(self::CONTROLLER);

        $this->assertGreaterThan(200, count($literals),
            'found only ' . count($literals) . ' string literals in ' . self::CONTROLLER
            . '; the tokeniser is not reading the file, and the Arabic assertion below would '
            . 'pass against anything.');
    }

    public function test_the_premise_that_the_scan_recognises_arabic_script(): void
    {
        $this->assertSame(1, preg_match('/\p{Arabic}/u', 'انتهت صلاحية جلسة الدفع'),
            'the recogniser does not match the very sentence this test exists to forbid.');
        $this->assertSame(0, preg_match('/\p{Arabic}/u', 'The payment session has expired.'),
            'the recogniser matches plain English, so it would forbid the fix as well as the defect.');
    }

    public function test_the_premise_that_the_live_callback_is_the_routed_one(): void
    {
        $route = collect(app('router')->getRoutes())->first(
            static fn ($r): bool => $r->getName() === 'paymera.callback'
        );

        $this->assertNotNull($route, 'the paymera.callback route is gone; this test drives a dead handler.');
        $this->assertStringContainsString('handlePaymeraCallback', $route->getActionName(),
            'paymera.callback no longer points at handlePaymeraCallback(); the two unrouted copies '
            . '(_backup, 00) must not become the subject of this test by accident.');
    }

    /*
    |--------------------------------------------------------------------------
    | the ratchet
    |--------------------------------------------------------------------------
    */

    public function test_the_payment_controller_hardcodes_no_arabic_sentence(): void
    {
        $arabic = array_values(array_filter(
            $this->stringLiteralsIn(self::CONTROLLER),
            static fn (array $l): bool => preg_match('/\p{Arabic}/u', $l['text']) === 1
        ));

        $this->assertSame([], array_map(
            static fn (array $l): string => $l['line'] . ': ' . trim($l['text']),
            $arabic
        ), self::CONTROLLER . ' hardcodes a sentence in Arabic. A payer-facing string written as an '
            . 'Arabic literal shows Arabic to an ENGLISH shopper and can never be translated, '
            . 'because there is no key. Put the sentence in resources/lang/{en,ar}.json under an '
            . 'English key and emit it with __().');
    }

    public function test_the_paymera_callback_refuses_through_the_translator(): void
    {
        $bodies = array_values(array_filter(
            $this->methodsIn(self::CONTROLLER),
            static fn (array $m): bool => $m['name'] === 'handlePaymeraCallback'
        ));

        $this->assertCount(1, $bodies,
            'expected exactly one handlePaymeraCallback() in ' . self::CONTROLLER . '; found '
            . count($bodies) . '. This test is keyed on the METHOD, not a line, so a rename is the '
            . 'thing that breaks it -- and that is the point (CLAUDE.md §3).');

        $literals = Scanner::literalsIn($bodies[0]['body']);

        foreach (['The payment session has expired.', 'The order is being processed.'] as $key) {
            $this->assertContains($key, $literals,
                "handlePaymeraCallback() no longer emits __('{$key}'). Both of its payer-facing "
                . 'refusals must go through the translator: the expired-session branch and the '
                . 'held-lock branch.');
        }
    }

    public function test_the_added_keys_carry_a_real_arabic_translation(): void
    {
        $en = $this->language('en.json');
        $ar = $this->language('ar.json');

        foreach (self::ADDED as $key => $expected) {
            $this->assertArrayHasKey($key, $en, "en.json has no entry for:\n  {$key}");
            $this->assertArrayHasKey($key, $ar,
                "ar.json has no entry for the following, so an Arabic shopper is shown raw "
                . "English at the moment a payment fails:\n  {$key}");

            $this->assertSame($key, $en[$key],
                "en.json must map this key to itself, or an English assertion elsewhere in the "
                . "suite changes meaning:\n  {$key}");

            $this->assertSame($expected, $ar[$key],
                "the Arabic for this key has changed. The first two are the sentences the Paymera "
                . "arm shipped as hardcoded literals and are kept VERBATIM, so an Arabic shopper "
                . "sees exactly what they saw before:\n  {$key}");

            $this->assertSame(1, preg_match('/\p{Arabic}/u', $ar[$key]),
                "the Arabic value for this key carries no Arabic script -- a placeholder or a "
                . "transliteration, not a translation:\n  {$key}");

            $this->assertNotSame($key, $ar[$key],
                "ar.json repeats the English for this key, which renders English to an Arabic "
                . "shopper just as a missing key does:\n  {$key}");
        }
    }

    /**
     * `GAP-843`'s original subject: the sentence the funnel composes for every gateway.
     */
    public function test_the_shared_refusal_sentence_and_its_reference_are_translated(): void
    {
        $ar = $this->language('ar.json');

        foreach ([
            'The payment could not be started. Please try again or choose another payment method.',
            'Reference',
            'Currency Not Supported.Contact To Your Site Admin',
        ] as $key) {
            $this->assertArrayHasKey($key, $ar, "ar.json has no entry for:\n  {$key}");
            $this->assertSame(1, preg_match('/\p{Arabic}/u', $ar[$key]),
                "the Arabic for this key carries no Arabic script:\n  {$key}");
        }
    }

    /*
    |--------------------------------------------------------------------------
    | end to end — and the only arm it is safe to drive
    |--------------------------------------------------------------------------
    */

    /**
     * THE BRANCH IS CHOSEN SO NOTHING LEAVES THE CONTAINER.
     *
     * `handlePaymeraCallback()` reads `paymera_pending_<ref>` as its FIRST statement and returns
     * the refusal when it is absent -- above `pollPaymentStatus()`, which is the outbound call. So
     * an unknown reference is refused before any provider is contacted and needs no credential.
     * CLAUDE.md §3: this container HAS outbound egress, and a lane acting on a document that said
     * otherwise really sent a fabricated bearer token to a live payment provider. The held-lock
     * branch is NOT driven here for exactly that reason -- reaching it means passing
     * `pollPaymentStatus()` -- so it is covered at source by
     * `test_the_paymera_callback_refuses_through_the_translator` instead.
     */
    public function test_the_live_paymera_callback_answers_each_locale_in_its_own_language(): void
    {
        $controller = app(\App\Http\Controllers\PaymentController::class);
        $seen = [];

        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);
            Cache::forget('paymera_pending_UNKNOWN-REFERENCE');

            $response = $controller->handlePaymeraCallback(
                Request::create('/store/paymera/callback/UNKNOWN-REFERENCE'),
                'UNKNOWN-REFERENCE'
            );

            $seen[$locale] = $response->getSession()->get('error');
        }

        $this->assertSame('The payment session has expired.', $seen['en'],
            'an English shopper is not shown English when the Paymera payment session has expired.');

        $this->assertSame('انتهت صلاحية جلسة الدفع', $seen['ar'],
            'an Arabic shopper is no longer shown the sentence this arm has always shipped.');

        $this->assertNotSame($seen['en'], $seen['ar'],
            'both locales get the same sentence, so the refusal is still hardcoded in one language.');
    }
}
