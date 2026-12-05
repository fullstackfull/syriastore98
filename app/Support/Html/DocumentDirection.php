<?php

namespace App\Support\Html;

/**
 * The `lang` and `dir` attributes of a standalone document. `J197` / `GAP-662`.
 *
 * THE OWNER'S RULING, VERBATIM (`J197`): "Correct document direction and standards-mode HTML.
 * Verify payment layout changes using focused captures and regression tests. Do not defer known
 * invalid markup indefinitely."
 *
 * WHY THIS IS ONE CLASS AND NOT NINE TERNARIES. The nine payment hand-off documents are standalone
 * pages: each carries its own `<head>` and extends nothing, so there is no layout to inherit a
 * direction from and the attribute has to be written in each. The repository already holds SEVEN
 * different spellings of "is this right to left" — `$currantLang == 'ar' || $currantLang == 'he'`
 * in the three theme layouts, `$setting['SITE_RTL'] == 'on'` in `layouts/app`, `$SITE_RTL === 'on'`
 * in `layouts/guest`, `$locale === 'ar'` in two platform views, `App::isLocale('ar')` in the
 * myfatoorah views, and `$documentRtl ?? false` in the shipping label. A tenth copy would be the
 * duplicated-figure hazard `CLAUDE.md` records, in markup: nine places to get wrong and nothing
 * comparing them. `DocumentDirectionTest` pins this one.
 *
 * THE SET IS EXACTLY `ar` AND `he`, AND THAT IS MEASURED RATHER THAN CHOSEN. `resources/lang/
 * language.json` ships sixteen languages and those two are the only right-to-left ones in it; every
 * existing site in this repository that decides direction from a language code tests exactly those
 * two. `fa` and `ur` are right-to-left scripts and are deliberately ABSENT: the product does not
 * ship them, so adding them would be an unmeasured widening — a language the application cannot
 * select cannot be the one a page renders in, and a reader of this list would then not know whether
 * it describes the product or an aspiration. When a right-to-left language is added to
 * `language.json`, this constant is where it goes, and the premise case in `DocumentDirectionTest`
 * fails until it does.
 *
 * `lang` IS NOT THE SAME QUESTION AND THE FIVE VIEWS THAT HAD ONE GOT IT WRONG. `payment/
 * authorizenet`, `plans/request`, `plans/cybersourcerequest`, `plans/Braintreepayment` and
 * `DPO/pay` all hardcoded `lang="en"`, so an Arabic page announced itself as English to every
 * screen reader and to every `:lang()` rule. The tag is built the way the theme layouts build it
 * (`str_replace('_', '-', ...)`), which turns a locale such as `pt_BR` into the `pt-BR` an HTML
 * `lang` attribute wants; `pt-br` is already shipped in that spelling and passes through unchanged.
 */
final class DocumentDirection
{
    /**
     * The right-to-left language codes the product ships. See the class docblock: this is the
     * measured set, not the set of right-to-left scripts in the world.
     */
    public const RTL_LANGUAGES = ['ar', 'he'];

    /**
     * THE ONE RESOLVER BOTH ATTRIBUTES USE, and it exists because the first version of this class
     * DID NOT HAVE IT AND THE CAPTURES CAUGHT IT.
     *
     * `lang()` fell back to `app()->getLocale()` for a null argument and `dir()` did not, so the
     * five documents that have no language variable in scope (`payment/authorizenet`,
     * `plans/request`, `plans/cybersourcerequest`, `plans/Braintreepayment`, `DPO/pay`, all called
     * with `null`) came out as `lang="ar" dir="ltr"`: a page announcing itself Arabic and laying
     * its text out left to right, which is the defect `J197` is about, reintroduced in a new
     * spelling by the fix for it. Measured in
     * `tests/Support/bin/measure-payment-document-mode.cjs`: 5 of the 9 Arabic captures computed
     * `direction: ltr` with `htmlLang: ar`. That is the whole argument for the captures being the
     * deliverable rather than an afterthought -- no source assertion about the attributes being
     * present would have seen it.
     */
    private static function resolve(?string $language): string
    {
        $code = trim((string) $language);

        return $code !== '' ? $code : (string) app()->getLocale();
    }

    /**
     * Is this language code right to left?
     *
     * A null or empty code resolves to the application locale (see `resolve()`); an unknown code is
     * left-to-right, which is the same answer every existing site gives and the safe one: a page
     * whose language is unknown is laid out the way the browser would lay it out anyway.
     */
    public static function isRtl(?string $language = null): bool
    {
        $code = strtolower(self::resolve($language));

        /* `ar_SA`, `ar-SA` and `ar` are the same language for this question. The region subtag is
           dropped before the comparison rather than matched, so a region nobody has thought of
           cannot make an Arabic page render left to right. */
        $code = preg_split('/[_-]/', $code)[0] ?? '';

        return in_array($code, self::RTL_LANGUAGES, true);
    }

    /** The `dir` attribute value for a language code. Always one of the two legal values. */
    public static function dir(?string $language = null): string
    {
        return self::isRtl($language) ? 'rtl' : 'ltr';
    }

    /**
     * The `lang` attribute value for a language code, falling back to the application locale.
     *
     * Built the way the three theme layouts build theirs, so a document and the storefront around
     * it cannot disagree: underscores become hyphens, and an empty answer becomes `en` rather than
     * an empty attribute (`lang=""` means "unknown language", which is a different and worse
     * statement than naming the default).
     */
    public static function lang(?string $language = null): string
    {
        $code = self::resolve($language);

        if ($code === '') {
            return 'en';
        }

        return str_replace('_', '-', $code);
    }

    /**
     * The `dir` value for a view that was handed the panel's appearance bag rather than a language
     * code — `plans/Powertranz-planpayment` is the one, and it picks its STYLESHEET from the same
     * bag, so taking its direction from anywhere else would let the two disagree.
     *
     * `App\Support\Appearance\PanelAppearance::forHandoffPage()` already forces `SITE_RTL => 'on'`
     * for an `ar` or `he` principal, so reading the flag here is reading the principal's language
     * too; `currantLang` is consulted as well so a bag assembled by something else still answers.
     *
     * @param  array<string, mixed>|null  $setting
     */
    public static function dirFromSetting(?array $setting): string
    {
        if (is_array($setting) && (string) ($setting['SITE_RTL'] ?? '') === 'on') {
            return 'rtl';
        }

        return self::dir(is_array($setting) ? ($setting['currantLang'] ?? null) : null);
    }

    /**
     * The `lang` value for such a view.
     *
     * @param  array<string, mixed>|null  $setting
     */
    public static function langFromSetting(?array $setting): string
    {
        return self::lang(is_array($setting) ? ($setting['currantLang'] ?? null) : null);
    }
}
