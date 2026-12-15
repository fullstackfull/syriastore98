<?php

namespace Tests\Unit\Localisation;

use PHPUnit\Framework\TestCase;
use Tests\Support\Localisation\TranslatableLiteralScanner as Scanner;
use Tests\Support\ScansPhpMethods;
use Tests\Support\Localisation\TranslationCoverage as Coverage;

/**
 * P03-D-03 — A TRANSLATION KEY BUILT BY CONCATENATION CAN NEVER RESOLVE, IN EITHER LANGUAGE.
 * ==========================================================================================
 *
 * Owner Decision 6 of 2026-12-05 names this: *"a `UserController` key built by concatenation that
 * can never resolve."* Found and read in this tree:
 *
 *     __('User successfully created.' . (isset($msgs) ? '<br><span class="text-danger">' . $msgs
 *                                                     . '</span>' : ''))
 *
 * `$msgs` is set when the store's `New User` webhook call fails, so on that path the translator is
 * handed `User successfully created.<br><span class="text-danger">Webhook call failed.</span>` —
 * a key no language file holds or ever could. `__()` falls back to its key, so the merchant is
 * shown that string verbatim, in English, with the markup rendered by the Blade flash partial.
 *
 * AND THE SENTENCE WAS NEVER TRANSLATED AT ALL. Measured 2026-12-05: `User successfully created.`
 * was in NEITHER `en.json` nor `ar.json`, and neither was `Webhook call failed.` The sibling
 * `return` two lines down did not even wrap it — `with('success', 'User successfully created.')`,
 * a bare PHP string. So all three paths out of a successful user creation printed English.
 *
 * WHY NO EXISTING GATE COULD SEE IT, which is the reusable part. The repo-wide gate in
 * `RefusalReasonsAreTranslatedTest` scans `app/` for keys and asks the translator whether each
 * resolves — but it collects only WHOLLY static keys, because a run-time key cannot be checked
 * against a language file by reading source. The concatenated call is therefore counted by
 * `dynamicCallCount()` and dropped, and the English sentence inside it is never looked at. A
 * census that correctly declines to answer a question can still leave the answer unasked:
 * `CLAUDE.md`'s rule is that the dropped set needs its own instrument, not a count.
 *
 * SO THIS FILE IS THAT INSTRUMENT, and it is a SAFE SET. Every constant-prefixed dynamic call in
 * `app/` must be declared below with a reason. Six are: a payment gateway's own slug concatenated
 * with an exception message, which is a label and not a sentence. A seventh — a translatable
 * English sentence — is a defect, and a new one fails here.
 */
final class ConstantPrefixedTranslationKeyTest extends TestCase
{
    use ScansPhpMethods;

    /**
     * The enumerated SAFE set: constant-prefixed dynamic translator calls that are not defects.
     *
     * Each is `<relative path>:<line>` => the prefix, and the reason it is allowed. A gateway slug
     * is not a translatable sentence: nothing is lost by it failing to resolve, because there was
     * never anything to show. These SIX are vendored WorkDo exception handling, and in five of
     * them the result is assigned to `$exMessage` and never read — the redirect uses
     * `$ex->getMessage()`. `MyFatoorahController.php:103` is the one that DOES display it, so an
     * Arabic merchant sees `myfatoorah.<raw gateway text>`. That is a gateway-error-passthrough
     * defect rather than a missing translation, it is pre-existing, and it is out of the scope of
     * Decision 6 — recorded here so it is not mistaken for something this ruling closed.
     *
     * -------------------------------------------------------------------------------------------------
     * KEYED BY METHOD, NOT BY LINE — CONVERTED 2026-12-05, AND THE CONVERSION IS THE POINT
     * -------------------------------------------------------------------------------------------------
     * These six rows were `<path>:<line>` until a change elsewhere in `PaymentService` inserted 28
     * lines ABOVE them — a `GAP-1401` writer, nothing to do with translation — and all five
     * PaymentService rows went stale at once: `5582 -> 5610`, `5650 -> 5678`, `5693 -> 5721`,
     * `5751 -> 5779`, `5796 -> 5824`. Every CLAIM was still true and every NUMBER was wrong, which
     * `CLAUDE.md` §3 records as the worse of the two failures: it sends a reader to the wrong place
     * to verify a correct statement. The failure landed in the REQUIRED Unit gate, on a lane whose
     * diff contained neither this file nor a translation.
     *
     * Re-pointing the numbers would have kept the key and bought one more insertion's grace, so
     * they are keyed on the enclosing method through `Tests\Support\ScansPhpMethods` instead — the
     * shared tokeniser-based scanner, not a second brace walk (a second copy of one was wrong AND
     * passing; its docblock has the measurement). A method name cannot drift on an insertion and a
     * grep finds it.
     *
     * AND THE SET'S SIZE IS ASSERTED SEPARATELY, because a bare method key is not free: two hits in
     * one method collapse into one row and a set comparison then passes over a census that has
     * silently shrunk. `test_every_constant_prefixed_translation_key_is_declared()` counts the raw
     * hits as well as comparing the keyed set, so a second hit arriving inside `processPaynow()`
     * fails here rather than disappearing.
     *
     * @var array<string, string>
     */
    private const DECLARED = [
        'app/Http/Controllers/MyFatoorahController.php::planPayWithmyfatoorah()' => 'myfatoorah.',
        'app/Services/PaymentService.php::processBraintree()' => 'braintree.',
        'app/Services/PaymentService.php::processDPO()' => 'DPO.',
        'app/Services/PaymentService.php::processMyfatoorah()' => 'myfatoorah.',
        'app/Services/PaymentService.php::processPaynow()' => 'Paynow.',
        'app/Services/PaymentService.php::processPowerTranz()' => 'Powertranz.',
    ];

    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /*
    |--------------------------------------------------------------------------
    | premises
    |--------------------------------------------------------------------------
    */

    /**
     * THE DETECTOR FINDS THE SHAPE, AND DOES NOT FIND THE TWO IT MUST NOT.
     *
     * A wholly static key joined by dots is NOT this shape — `ThemeVersionController` spells one
     * `trans_choice()` key across two source lines and it resolves perfectly. Neither is a wholly
     * dynamic key, which loses no English because it never had any. Only the hybrid is a defect.
     */
    public function test_premise_the_detector_separates_the_hybrid_from_its_two_neighbours(): void
    {
        $source = <<<'FIXTURE'
        <?php
        $a = __('wholly static');
        $b = __('two constants ' . 'joined by a dot');
        $c = __($whollyDynamic);
        $d = __('a sentence. ' . $runtime);
        $e = trans('another sentence: ' . $runtime . ' and more');
        FIXTURE;

        $found = Scanner::constantPrefixedDynamicKeysIn($source);

        $this->assertSame(['a sentence. ', 'another sentence: '], array_column($found, 'prefix'),
            'the detector no longer separates a constant-prefixed dynamic key from a wholly '
            . 'static one (which resolves) or a wholly dynamic one (which loses no English).');
        $this->assertSame(3, Scanner::dynamicCallCount($source),
            'the hybrid shape is a SUBSET of the dynamic calls, not a fourth category: the wholly '
            . 'dynamic key and the two hybrids are all three unreadable as keys. If this figure '
            . 'moves, the detector has started reclassifying calls rather than labelling them, '
            . 'and the repo-wide gate\'s own premise (which pins this count on its own fixture) '
            . 'is reading a different scanner than it was written against.');
        $this->assertSame(['wholly static', 'two constants joined by a dot'], Scanner::literalsIn($source),
            'a constant-prefixed dynamic key has started being reported as a static key, which is '
            . 'the phantom-baseline defect the scanner docblock records.');
    }

    public function test_premise_the_scan_reads_the_application(): void
    {
        $files = Scanner::phpFilesIn(self::root() . '/app');

        $this->assertGreaterThan(800, count($files),
            'the scan walked ' . count($files) . ' files under app/; it is not reading the application.');
    }

    /*
    |--------------------------------------------------------------------------
    | the gate
    |--------------------------------------------------------------------------
    */

    public function test_every_constant_prefixed_translation_key_is_declared(): void
    {
        $found = [];
        $hits = 0;

        foreach (Scanner::phpFilesIn(self::root() . '/app') as $path) {
            $relative = substr($path, strlen(self::root()) + 1);

            foreach (Scanner::constantPrefixedDynamicKeysIn((string) file_get_contents($path)) as $hit) {
                $hits++;

                /* `?? 'file scope'` rather than a line: a hit outside any method is a real shape
                   (a config array, a closure at file scope) and naming it that way keeps the key
                   stable, which is the whole reason the line numbers went. */
                $method = $this->enclosingMethodAt($relative, (int) $hit['line']) ?? 'file scope';

                $found[$relative . '::' . $method . '()'] = $hit['prefix'];
            }
        }

        $this->assertCount($hits, $found, sprintf(
            'TWO HITS IN ONE METHOD. The census found %d constant-prefixed keys and they collapse '
            . "into %d method keys, so a set comparison would pass over a census that has shrunk.\n"
            . 'Name the second one — give that method its own row with a suffix, or go back to a '
            . 'per-site key for it — rather than letting the shorter set stand.',
            $hits, count($found)
        ));

        ksort($found);
        $expected = self::DECLARED;
        ksort($expected);

        $this->assertSame($expected, $found, sprintf(
            "The set of constant-prefixed dynamic translator keys in app/ is not the declared "
            . "safe set.\n\nA NEW ROW is a defect: the English in front of the dot is handed to "
            . "the translator as part of a key no language file can hold, so __() falls back and "
            . "prints it — in Arabic too. Build the message instead:\n\n"
            . "    \$message = __('Sentence.');\n"
            . "    if (\$extra) { \$message .= '<br>' . __('The extra sentence.'); }\n\n"
            . "A ROW THAT HAS GONE is the good direction and the entry must be deleted. A RENAMED "
            . "OR MOVED METHOD is also a failure, on purpose: the declaration names the method it "
            . "found the call in. These rows were keyed by LINE until 2026-12-05, when an "
            . "unrelated 28-line insertion above them staled all five at once — see the "
            . "declaration's own note.\n\nfound:\n  %s",
            implode("\n  ", array_map(
                static fn (string $k, string $v): string => $k . '  prefix=' . $v,
                array_keys($found),
                $found
            ))
        ));
    }

    /**
     * The sentences the fix introduced as real keys must resolve in BOTH languages.
     *
     * Splitting the concatenation turns one unresolvable key into two resolvable ones — but only
     * if both are in the files. Neither was, so this case would have been red before the fix for
     * `User successfully created.` and is the half that makes the fix worth having.
     */
    public function test_the_two_sentences_the_fix_separated_resolve_in_both_languages(): void
    {
        foreach (['User successfully created.', 'Webhook call failed.'] as $key) {
            foreach (['en', 'ar'] as $locale) {
                $this->assertTrue(Coverage::isTranslated(self::root(), $locale, $key), sprintf(
                    '`%s` does not resolve in %s. It is now a key in its own right, and a key '
                    . 'absent from both files renders as English for an Arabic merchant while '
                    . 'looking perfectly correct in English.',
                    $key, $locale
                ));
            }
        }

        $ar = json_decode((string) file_get_contents(self::root() . '/resources/lang/ar.json'), true);

        $this->assertSame('تم إنشاء المستخدم بنجاح.', $ar['User successfully created.'] ?? null,
            'the Arabic must follow the house style already in ar.json for this family of '
            . 'messages (`تم إنشاء الدور بنجاح`, `تم إنشاء المتجر بنجاح.`).');
    }

    /**
     * THE SIBLING RETURN WAS NOT EVEN WRAPPED, which no gate here could have reported either.
     *
     * `UserController::store()` ended with `with('success', 'User successfully created.')` — a bare
     * PHP string. The repo-wide gate asks whether the keys the code emits are translated; a
     * sentence that never reaches the translator emits no key, so it is not a gap, it is an
     * absence. Asserted at the source because that is the only place it is visible.
     */
    public function test_the_user_creation_message_always_reaches_the_translator(): void
    {
        $path = self::root() . '/app/Http/Controllers/UserController.php';
        $source = (string) file_get_contents($path);

        $stripped = implode('', array_map(
            static fn ($token): string => is_array($token)
                && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : (is_array($token) ? $token[1] : $token),
            token_get_all($source)
        ));

        $this->assertStringNotContainsString("'success', 'User successfully created.'", $stripped,
            'UserController still flashes this sentence as a bare PHP string, so it never reaches '
            . 'the translator and an Arabic merchant reads English however complete ar.json is.');
        $this->assertStringContainsString("__('User successfully created.')", $stripped,
            'the sentence is no longer emitted as a static key at all; if it was rewritten, this '
            . "case is stale and the two above it are testing a string nothing shows.");
    }
}
