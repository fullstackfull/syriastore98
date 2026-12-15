<?php

namespace App\Support\Localization;

/**
 * A VALUE THE TRANSLATOR WILL ACCEPT, OR THE FALLBACK.  `P03-MP-01` / `GAP-117`.
 * =================================================================================================
 *
 * `App::setLocale()` THROWS on some strings, and until this class existed five unvalidated inputs
 * reached it at four sites on the `web` group:
 *
 *     a route parameter      `change-language-store/{lang}` writes it straight into the session
 *                            and a 1440-minute cookie (`LanguageController::changeLanquageStore`),
 *                            anonymous, GET, no token
 *     the session            `SetLocate` reads `Session('LANGUAGE')` first
 *     the cookie             `SetLocate`, `ThemeLanguage` and the storefront view composer all
 *                            read `Cookie('LANGUAGE')`
 *     `users.language`       `SetLocate` reads the SUPER ADMIN's row for every anonymous visitor
 *     `stores.default_lang…` the merchant's own settings form assigns `$request->default_language`
 *                            to the column with no validation anywhere on that path
 *
 * MEASURED 2026-12-05 through rendered pages, which is how the blast radius was established rather
 * than assumed. One anonymous `GET /change-language-store/a!` then answered **HTTP 500** on
 * `/{slug}/home`, on `/`, on `/login` and on `/{slug}/sitemap.xml` — the storefront, the official
 * site, the login form and, for a signed-in merchant, every page of the panel, until the cookie
 * expired. `PHASE-03-MP-01-MULTILINGUAL-SEO.md` §8.7 had reported the stored-column half of this
 * and added that it "takes down only their own shop"; that last clause was wrong, and the switch
 * route needs no form and no CSRF token.
 *
 * -------------------------------------------------------------------------------------------------
 * THE TWO THROWING SITES, read rather than inferred from the symptom:
 *
 *     Illuminate\Translation\Translator::setLocale()      'Invalid characters present in locale.'
 *                                                         for a value containing `/` or `\`
 *     Symfony\Component\Translation\Translator            ::assertValidLocale() — 'Invalid "…"
 *                                                         locale.' for a value outside its own
 *                                                         accepted byte set
 *
 * So the defect is NOT "a space and a `!`", which is what the report named. Measured at the page:
 * `'en'`, `'english'`, `'fr'`, `'xx-YY-zz'`, `'AR'`, `'ar.en'`, `'ar-en'` and `'ar_en'` all answer
 * 200; `'not a language!!'`, `'a!'`, `'ar en'` and `'ar/../en'` all answer 500.
 *
 * -------------------------------------------------------------------------------------------------
 * A SAFE SET, NOT A LIST OF HOSTILE SPELLINGS. CLAUDE.md §3: a list of dangerous spellings is
 * always short by the one nobody thought of, and the three values the report named are three
 * spellings of one class. So the ACCEPTED bytes are enumerated and everything else is refused by
 * being absent — which is the same form `PublicLocales::fromQuery()` already uses for the locale a
 * URL may name.
 *
 * THIS IS NOT `PublicLocales::isLanguageTag()`, AND CONFUSING THE TWO WOULD BREAK LIVE STORES.
 * That predicate asks "may this be published as an `hreflang` attribute", and it refuses
 * `'english'` and `'xx-YY-zz'` correctly, because neither is a well-formed language tag. This one
 * asks only "will the translator take it", and it must ACCEPT both, because stores serve them
 * today and a guard that changed their language would be the same defect with a quieter symptom.
 *
 * THE EMPTY STRING IS REFUSED THOUGH THE TRANSLATOR ACCEPTS IT. `setLocale('')` does not throw; it
 * rendered `<html lang="">`, an empty attribute value, on every page of a store whose column was
 * never set — which is a real state in the fixture data. Every other consumer of that column
 * already treats empty as "nothing chosen" (`PublicLocales::effectiveDefault()`,
 * `ThemeLanguage` step 4, `DocumentDirection`), so this agrees with them instead of adding a
 * fourth rule.
 *
 * `tests/Unit/Localization/SafeLocaleTest` is the ratchet, and it does not re-derive the pattern
 * from the pattern: it hands every accepted value to the real `App::setLocale()` and asserts
 * nothing throws, and every refused value and asserts it throws. A framework upgrade that tightens
 * Symfony's rule therefore reddens a Unit gate instead of 500-ing every page of the platform.
 */
final class SafeLocale
{
    /**
     * The bytes a locale may be made of.
     *
     * Derived from the two throwing sites above and confirmed by execution in both directions, not
     * copied from either: `-`, `_`, `.` and `@` are each in the accepted set because the translator
     * takes them (`ar-sy`, `ar_en`, `ar.en`, `sr@latin` all resolved at 200), and a value is a
     * directory name under `resources/lang`, so `/`, `\`, the null byte and every other byte are
     * refused by absence.
     */
    private const ACCEPTED = '/^[A-Za-z0-9_@.-]+$/';

    /** The product's own last-resort language, as `SetLocate` and `ThemeLanguage` already spell it. */
    public const FALLBACK = 'en';

    /**
     * Can this value be handed to `App::setLocale()` and be a locale worth serving?
     *
     * Non-string inputs answer false rather than being cast: the session, the cookie and a route
     * parameter can each hold an array, and `(string) []` is a warning and the word "Array".
     */
    public static function isAcceptable(mixed $locale): bool
    {
        if (! is_string($locale) || trim($locale) === '') {
            return false;
        }

        return preg_match(self::ACCEPTED, $locale) === 1;
    }

    /**
     * The candidate when it is acceptable, otherwise the fallback.
     *
     * AN ACCEPTABLE CANDIDATE IS RETURNED UNCHANGED — not normalised, not lowercased. A store whose
     * column holds `AR` serves `AR` today and `<html lang="AR">` is valid (language tags are
     * case-insensitive), so touching it would change a working page for no reason.
     *
     * The fallback is itself checked, so a caller that passes a stored value as the fallback cannot
     * reintroduce the defect one level up.
     */
    public static function orFallback(mixed $candidate, string $fallback = self::FALLBACK): string
    {
        if (self::isAcceptable($candidate)) {
            return (string) $candidate;
        }

        return self::isAcceptable($fallback) ? $fallback : self::FALLBACK;
    }
}
