<?php

namespace Tests\Unit\Localization;

use App\Support\Localization\SafeLocale;
use Illuminate\Support\Facades\App;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * THE PREDICATE AGREES WITH THE TRANSLATOR, IN BOTH DIRECTIONS.
 * =================================================================================================
 *
 * `P03-MP-01` / `GAP-117`. `App::setLocale()` THROWS on some strings, and a stored or
 * visitor-supplied value reaches it at four sites on the `web` group. The measurement that
 * produced `SafeLocale` is in that class's docblock; this file is the ratchet that stops the
 * predicate drifting away from the framework it is guarding.
 *
 * THE SECOND TEST IS THE WHOLE POINT, AND IT IS NOT A RESTATEMENT OF THE REGEX. It hands every
 * accepted value to the REAL `App::setLocale()` and asserts nothing throws, and hands every
 * rejected value to the same call and asserts that it either throws or is empty. So if a framework
 * upgrade tightens `Translator::assertValidLocale()` — Symfony's own rule, not ours — this file
 * goes red instead of a 500 appearing on every page of the platform. A test that only re-derived
 * the pattern from the pattern could not say that.
 *
 * WHY A SAFE SET AND NOT A LIST OF HOSTILE SPELLINGS: CLAUDE.md §3. The first cut of this guard
 * refused `!` and the space, which were the two characters the defect report happened to name;
 * `'ar en'`, `'a!'` and `'ar/../en'` are three spellings of one class and the fourth is always the
 * one nobody thought of. The accepted set is enumerated instead, so an unthought-of byte is
 * refused by being absent rather than by being recognised.
 */
class SafeLocaleTest extends TestCase
{
    /**
     * Values a store, a user row, a session, a cookie or a route parameter really holds today,
     * every one of which the translator accepts. `'english'` and `'xx-YY-zz'` are in here because
     * they are NOT language tags and must still be served: the question this class asks is "will
     * the translator take it", never "is it well formed". `PublicLocales::isLanguageTag()` asks the
     * other question, for the other purpose, and the two must not be confused.
     *
     * @return array<string,array{0:string}>
     */
    public static function acceptedProvider(): array
    {
        return [
            'the product default' => ['en'],
            'Arabic' => ['ar'],
            'another shipped directory' => ['fr'],
            'a language NAME, which is not a tag but works' => ['english'],
            'a region-shaped value' => ['ar-sy'],
            'upper case' => ['AR'],
            'the three-part value measured at 200' => ['xx-YY-zz'],
            'a dot, which the translator permits' => ['ar.en'],
            'an underscore, which the translator permits' => ['ar_en'],
            'an at sign, which the translator permits' => ['sr@latin'],
        ];
    }

    /**
     * Every one of these was measured answering HTTP 500 through a rendered page, or is the empty
     * state the resolvers already treat as "nothing chosen".
     *
     * @return array<string,array{0:null|string}>
     */
    public static function refusedProvider(): array
    {
        return [
            'the value the defect report named' => ['not a language!!'],
            'one disallowed byte' => ['a!'],
            'a traversal, refused by Laravel rather than Symfony' => ['ar/../en'],
            'a backslash' => ['ar\\en'],
            'a space' => ['ar en'],
            'empty' => [''],
            'whitespace only' => ['   '],
            'null' => [null],
        ];
    }

    #[Test]
    #[DataProvider('acceptedProvider')]
    public function test_a_value_the_translator_takes_is_accepted(string $value): void
    {
        $this->assertTrue(
            SafeLocale::isAcceptable($value),
            var_export($value, true) . ' is served today and must not be refused'
        );

        $this->assertSame(
            $value,
            SafeLocale::orFallback($value, 'en'),
            'an acceptable value must be passed through unchanged, or some store changes language'
        );
    }

    #[Test]
    #[DataProvider('refusedProvider')]
    public function test_a_value_the_translator_rejects_is_refused_and_falls_back(?string $value): void
    {
        $this->assertFalse(SafeLocale::isAcceptable($value));

        $this->assertSame('en', SafeLocale::orFallback($value, 'en'));
    }

    /**
     * THE PREDICATE IS CHECKED AGAINST THE REAL CALL, not against itself.
     *
     * The oracle is `App::setLocale()`'s own behaviour: an accepted value must not throw, and a
     * refused value must either throw or be the empty state. The empty state is carved out
     * explicitly rather than quietly, because `''` does NOT throw — it renders `<html lang="">`,
     * which is why the resolvers' existing "nothing chosen" ladder treats it as absent and why
     * this class refuses it too.
     */
    #[Test]
    public function test_the_predicate_matches_what_the_translator_actually_does(): void
    {
        $original = App::getLocale();

        try {
            foreach (self::acceptedProvider() as $label => [$value]) {
                App::setLocale($value);

                $this->assertSame(
                    $value,
                    App::getLocale(),
                    'setLocale did not take an accepted value (' . $label . ')'
                );
            }

            foreach (self::refusedProvider() as $label => [$value]) {
                if ($value === null || trim($value) === '') {
                    continue;
                }

                try {
                    App::setLocale($value);

                    $this->fail(
                        'SafeLocale refuses ' . var_export($value, true) . ' (' . $label
                        . ') but setLocale accepted it, so the predicate is now stricter than the'
                        . ' framework and some store has silently lost its language'
                    );
                } catch (\Throwable $e) {
                    $this->assertNotInstanceOf(
                        \PHPUnit\Framework\AssertionFailedError::class,
                        $e,
                        'the fail() above was swallowed'
                    );
                }
            }
        } finally {
            App::setLocale($original);
        }
    }
}
