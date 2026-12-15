<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * J197 / J196 / J198 — STANDARDS MODE, DOCUMENT DIRECTION, THE EIGHT OVERRIDES, AND THE ACCENT.
 * =================================================================================================
 *
 * THREE OWNER RULINGS, VERBATIM:
 *
 *   `J196` "Authorize the eight necessary payment-view host overrides under
 *          `resources/views/vendor` where required. Preserve the approved WorkDo vendor boundary.
 *          Support accessible pinch-zoom without changing financial behaviour."
 *   `J197` "Correct document direction and standards-mode HTML. Verify payment layout changes
 *          using focused captures and regression tests. Do not defer known invalid markup
 *          indefinitely."
 *   `J198` "Preserve the accessible contrast correction and brand identity. Do not reduce
 *          accessibility merely to match an original decorative fill."
 *
 * WHAT `J197` OVERRULED, because it is why the shape of this file matters. The recommendation was
 * *"add `dir` now, add the doctype when a capture round is scheduled"*. The owner refused the
 * indefinite half: correct BOTH, and verify with focused captures and regression tests. This file
 * is the regression half; the captures are
 * `tests/Support/bin/measure-payment-document-mode.cjs` (run against a directory
 * `render-payment-surfaces.php` has written, at 1280 and 375, in `en` and `ar`) and the
 * no-financial-change proof is `tests/Support/bin/normalise-j197-payment-views.py`.
 *
 * THE CAPTURE'S MEASUREMENT, which is what this file guards and which no source assertion could
 * have produced (36 rows = 9 documents x 2 languages x 2 widths):
 *
 *                              before   after
 *   quirks mode (BackCompat)       16       0
 *   no `dir` attribute             36       0
 *   Arabic not computed `rtl`      18       0
 *   Arabic not declared `ar`       18       0
 *   no stylesheet RULES at all      4       4   (plan-braintree: pre-existing, not this change)
 *   horizontal overflow at 375px    2       2   (plan-braintree: pre-existing, not this change)
 *
 * AND THE CAPTURES FOUND A DEFECT IN THE FIX ITSELF, which is the argument for them being the
 * deliverable: the first version of `DocumentDirection` fell back to the application locale in
 * `lang()` and NOT in `dir()`, so the five documents with no language variable in scope came out
 * `lang="ar" dir="ltr"` — a page announcing itself Arabic and laying out left to right, which is
 * exactly the defect `J197` is about. 5 of 9 Arabic captures computed `direction: ltr`. Fixed by
 * one resolver both attributes use; `DocumentDirectionTest` pins it.
 *
 * WHY THESE ASSERTIONS ARE OVER SOURCE RATHER THAN A RENDER. These nine documents are gateway
 * HAND-OFFS: `PaymentService`, `DPOPayController`, `CyberSourceController` and the rest reach them
 * only after a live gateway has answered, so there is no request a test can make that lands on one
 * (which is why the capture harness renders them through the view factory). What CI can hold is the
 * source-level property, and it is held by SHAPE rather than by a list of spellings.
 */
class PaymentDocumentModeTest extends TestCase
{
    /**
     * The nine first-party payment documents. Deliberately the same nine
     * `ViewportAllowsZoomTest::PAYMENT_VIEWS` names and `render-payment-surfaces.php` renders —
     * `test_premise_this_file_covers_the_same_nine_documents_as_the_viewport_ratchet` asserts the
     * two lists cannot drift, because a document missing from one of them is a document nothing
     * measures.
     */
    private const PAYMENT_VIEWS = [
        'resources/views/front_end/payment/nmi-payment.blade.php',
        'resources/views/payment/nmi-payment.blade.php',
        'resources/views/payment/authorizenet.blade.php',
        'resources/views/plans/request.blade.php',
        'resources/views/plans/cybersourcerequest.blade.php',
        'resources/views/plans/Braintreepayment.blade.php',
        'resources/views/plans/Powertranz-payment.blade.php',
        'resources/views/plans/Powertranz-planpayment.blade.php',
        'resources/views/DPO/pay.blade.php',
    ];

    /**
     * The eight vendored payment views `J196` authorised host overrides for, and where each
     * override lives. A module view is addressed `<namespace>::payment.<gateway>`, and Laravel
     * resolves `resources/views/vendor/<namespace>/...` BEFORE the module's own directory.
     */
    private const J196_OVERRIDES = [
        'packages/workdo/Campaigns/src/resources/views/payment/Braintree.blade.php'
            => 'resources/views/vendor/campaigns/payment/Braintree.blade.php',
        'packages/workdo/Campaigns/src/resources/views/payment/Powertranz.blade.php'
            => 'resources/views/vendor/campaigns/payment/Powertranz.blade.php',
        'packages/workdo/Campaigns/src/resources/views/payment/authorizenet.blade.php'
            => 'resources/views/vendor/campaigns/payment/authorizenet.blade.php',
        'packages/workdo/Campaigns/src/resources/views/payment/cybersource.blade.php'
            => 'resources/views/vendor/campaigns/payment/cybersource.blade.php',
        'packages/workdo/Campaigns/src/resources/views/payment/dpo_pay.blade.php'
            => 'resources/views/vendor/campaigns/payment/dpo_pay.blade.php',
        'packages/workdo/Campaigns/src/resources/views/payment/nmi.blade.php'
            => 'resources/views/vendor/campaigns/payment/nmi.blade.php',
        'packages/workdo/Donation/src/resources/views/payment/authorizenet.blade.php'
            => 'resources/views/vendor/donation/payment/authorizenet.blade.php',
        'packages/workdo/LotteryPrizes/src/resources/views/payment/authorizenet.blade.php'
            => 'resources/views/vendor/lottery-prizes/payment/authorizenet.blade.php',
    ];

    /** Every setting a document may legally carry on `<html dir=...>`. */
    private const LEGAL_DIRECTIONS = ['rtl', 'ltr', 'auto'];

    /* ================================================ J197: standards mode =================== */

    /** PREMISE: the two lists name the same nine documents, so neither can drift away from it. */
    public function test_premise_this_file_covers_the_same_nine_documents_as_the_viewport_ratchet(): void
    {
        $other = $this->read('tests/Unit/Ui/ViewportAllowsZoomTest.php');

        foreach (self::PAYMENT_VIEWS as $view) {
            $this->assertStringContainsString("'" . $view . "'", $other,
                $view . ' is in this file\'s list and not in ViewportAllowsZoomTest\'s, so the two '
                . 'ratchets disagree about which documents the payment surfaces are.');
        }

        $this->assertCount(9, self::PAYMENT_VIEWS,
            'the nine payment documents are no longer nine. If one was added or removed from the '
            . 'product, change this figure in the same commit and say so.');
    }

    /**
     * EVERY PAYMENT DOCUMENT DECLARES A DOCTYPE.
     *
     * Four of the nine had none and no `<html>` either — they began at `<meta charset>` — so
     * Chromium parsed them `BackCompat`: the QUIRKS box model, on a card-entry form. Measured
     * before and after, and the before figure is in the class docblock beside its own table.
     */
    #[DataProvider('paymentViews')]
    public function test_every_payment_document_declares_a_doctype(string $view): void
    {
        $source = $this->withoutBladeComments($view);

        $this->assertMatchesRegularExpression('/\A\s*<!DOCTYPE\s+html\s*>/i', $source, sprintf(
            '%s does not OPEN with `<!DOCTYPE html>`. Without it Chromium parses the document in '
            . 'quirks mode (`document.compatMode == "BackCompat"`), which changes the box model on '
            . 'a money surface. It must be the first thing in the document: a doctype after any '
            . 'content is ignored. First 60 characters: %s',
            $view, var_export(mb_substr(trim($source), 0, 60), true)
        ));
    }

    /**
     * EVERY PAYMENT DOCUMENT HAS EXACTLY ONE `<html>` ELEMENT, AND IT CARRIES BOTH ATTRIBUTES.
     *
     * The `[^>]*` TRAP IS AVOIDED HERE AND IT COST A FALSE READING IN THE NORMALISER FIRST: a
     * `<html lang="{{ ... app()->getLocale() ... }}">` tag contains a `>` INSIDE the Blade echo, so
     * a lazy negated class stops at `app()-` and reports a tag with no `dir`. A Blade echo is
     * consumed whole.
     */
    #[DataProvider('paymentViews')]
    public function test_every_payment_document_declares_a_language_and_a_direction(string $view): void
    {
        $source = $this->withoutBladeComments($view);

        $this->assertSame(1, preg_match_all('/<html\b/i', $source),
            $view . ' does not hold exactly one `<html>` element.');

        $tag = $this->htmlOpenTag($view);

        $this->assertMatchesRegularExpression('/\blang\s*=\s*"/i', $tag,
            $view . ': the `<html>` element declares no `lang`. Tag: ' . $tag);
        $this->assertMatchesRegularExpression('/\bdir\s*=\s*"/i', $tag,
            $view . ': the `<html>` element declares no `dir`, so an Arabic page lays its text out '
            . 'left to right whatever stylesheet it loads. Tag: ' . $tag);
    }

    /**
     * NEITHER ATTRIBUTE IS A LITERAL.
     *
     * The five documents that already had an `<html>` element hardcoded `lang="en"`, so an Arabic
     * page announced itself English to every screen reader and to every `:lang()` rule. A hardcoded
     * `dir` would be the same defect in the attribute this ruling added, so both are asserted: each
     * must be a Blade EXPRESSION, and it must be the one shared resolver rather than a tenth copy
     * of the `ar`/`he` ternary (`CLAUDE.md` §3 — the repository already held seven spellings).
     */
    #[DataProvider('paymentViews')]
    public function test_neither_attribute_is_hardcoded(string $view): void
    {
        $tag = $this->htmlOpenTag($view);

        foreach (['lang', 'dir'] as $attribute) {
            $this->assertTrue(
                (bool) preg_match('/\b' . $attribute . '\s*=\s*"([^"]*)"/i', $tag, $m),
                $view . ': no quoted `' . $attribute . '` to read.');

            $this->assertStringContainsString('{{', $m[1], sprintf(
                '%s: `%s="%s"` is a literal. A page rendered in Arabic would declare it anyway, '
                . 'which is the defect J197 names (five of the nine hardcoded `lang="en"`).',
                $view, $attribute, $m[1]
            ));

            $this->assertStringContainsString('DocumentDirection::', $m[1], sprintf(
                '%s: `%s` is computed by something other than App\\Support\\Html\\DocumentDirection. '
                . 'That class exists so the question is answered once; the repository already held '
                . 'seven different spellings of "is this right to left" before it.',
                $view, $attribute
            ));
        }
    }

    /** And a literal `dir` anywhere in the document would override the one on `<html>`. */
    #[DataProvider('paymentViews')]
    public function test_no_payment_document_hardcodes_a_document_direction(string $view): void
    {
        $source = $this->withoutBladeComments($view);
        $findings = [];

        if (preg_match_all('/\bdir\s*=\s*"([a-z]+)"/i', $source, $m, PREG_SET_ORDER)) {
            foreach ($m as $hit) {
                /* A literal `dir` on an inner element is legitimate -- a clock or an account number
                   is read left to right in both languages -- so this is scoped to the values that
                   would fight the document: a literal `rtl` or `auto`. A literal `ltr` on an inner
                   element is the deliberate numeric case. */
                if (in_array(strtolower($hit[1]), ['rtl', 'auto'], true)) {
                    $findings[] = $hit[0];
                }
            }
        }

        $this->assertSame([], $findings, sprintf(
            '%s hardcodes a document direction: %s. The direction belongs on `<html>` and comes '
            . 'from the principal\'s language; a literal `rtl` inside the page mirrors a region for '
            . 'an English shopper too.', $view, implode(', ', $findings)
        ));
    }

    /**
     * `GAP-760`: NO PAYMENT DOCUMENT OR STOREFRONT LAYOUT LINKS A STYLESHEET THAT EXISTS IN NO
     * THEME.
     * =============================================================================================
     *
     * Measured: `find themes public -name rtl-main-style.css` returns NOTHING, and the only RTL
     * stylesheet anywhere is `themes/stylique/assets/css/rtl.css`. Four sites linked the missing
     * file for `ar` and `he`, so an Arabic shopper on three storefront-reachable payment pages
     * loaded NO theme stylesheet at all — `storefront-powertranz/ar` computed a body background of
     * `rgba(0,0,0,0)` with 7 stylesheet RULES against `/en`'s white with 124.
     *
     * THAT IS WHY THIS IS ASSERTED HERE AND NOT SEPARATELY: giving those documents `dir` without
     * resolving the stylesheet MIRRORS AN UNSTYLED PAGE, which looks like a new defect rather than
     * the old one. After: `rgb(255,255,255)` and 124 rules in both languages.
     *
     * THE ANSWER WAS NOT CHOSEN, IT WAS COPIED. All three theme copies of
     * `front_end/layouts/app.blade.php` — the ones a shopper really loads, since `Theme::set()` →
     * `prependLocation()` makes the theme's own win — link `main-style.css` UNCONDITIONALLY and
     * carry `dir` on `<html>`: one stylesheet for both directions, with `dir` doing the mirroring.
     * The premise case below asserts that, so this is not a preference that can rot into one.
     */
    public function test_no_view_links_the_rtl_stylesheet_that_exists_in_no_theme(): void
    {
        $root = dirname(__DIR__, 3);

        $this->assertSame([], glob($root . '/themes/*/assets/css/rtl-main-style.css') ?: [],
            'a theme now SHIPS rtl-main-style.css, so the links removed under GAP-760 could be '
            . 'restored. Decide that deliberately rather than by this assertion flipping.');

        $findings = [];

        foreach ($this->bladeFilesUnder('resources/views') as $relative => $source) {
            if (str_contains($this->stripBladeComments($source), 'rtl-main-style')) {
                $findings[] = $relative;
            }
        }

        sort($findings);

        $this->assertSame([], $findings, sprintf(
            "%d view(s) link `rtl-main-style.css`, which exists in no theme, so for `ar` and `he` "
            . "they load no theme stylesheet at all:\n  %s",
            count($findings), implode("\n  ", $findings)
        ));
    }

    /** PREMISE for the answer above: the three theme layouts really do link it unconditionally. */
    public function test_premise_every_theme_layout_links_one_stylesheet_for_both_directions(): void
    {
        $layouts = glob(dirname(__DIR__, 3) . '/themes/*/views/front_end/layouts/app.blade.php') ?: [];

        $this->assertCount(3, $layouts,
            'there are no longer exactly three theme copies of the storefront layout, so "what the '
            . 'themes do" is a claim about a different population.');

        foreach ($layouts as $path) {
            $source = $this->stripBladeComments((string) file_get_contents($path));
            $name = basename(dirname($path, 4));

            $this->assertMatchesRegularExpression(
                "#<link rel=\"stylesheet\" href=\"\\{\\{ asset\\('themes/' \\. \\\$currentTheme \\. '/assets/css/main-style\\.css'\\) \\}\\}\">#",
                $source,
                $name . ' no longer links main-style.css unconditionally, so GAP-760\'s answer is '
                . 'no longer the product\'s own answer and should be re-derived rather than kept.');

            /* `[^>]*` AGAIN, AND IT CAUGHT THIS FILE'S OWN AUTHOR: the theme layouts' `lang`
               attribute is `{{ str_replace('_', '-', app()->getLocale()) ?? 'en' }}`, whose `>`
               inside `app()->` ends a negated class before `dir` is reached. Three layouts that DO
               carry `dir` were reported as not carrying it. Blade echoes are consumed whole. */
            $this->assertMatchesRegularExpression('/<html\b(?:\{\{.*?\}\}|[^>])*\bdir=/is', $source,
                $name . "'s layout no longer carries `dir` on `<html>`, which is the other half of "
                . 'the pattern the payment documents copied.');
        }
    }

    /* ================================================ J196: the eight overrides =============== */

    /** PREMISE: each vendored view and each override exists, so nothing below passes on a typo. */
    public function test_premise_every_j196_pair_exists(): void
    {
        $this->assertCount(8, self::J196_OVERRIDES,
            'J196 authorised eight payment-view host overrides and this list no longer holds eight.');

        foreach (self::J196_OVERRIDES as $vendored => $override) {
            $this->assertFileExists(dirname(__DIR__, 3) . '/' . $vendored);
            $this->assertFileExists(dirname(__DIR__, 3) . '/' . $override,
                $override . ' is missing, so the vendored view with the zoom-blocking viewport is '
                . 'what the browser gets.');
        }
    }

    /**
     * EACH OVERRIDE IS ITS MODULE'S VIEW WITH **ONLY** THE VIEWPORT CHANGED.
     *
     * The first rule of an override in this repository (the tenancy skill, §5): it is a verbatim
     * copy and a test pins it equal to the vendored one except the changed expressions, so a module
     * update FAILS THE BUILD instead of silently serving the old markup. An override that freezes
     * the module's page is a maintenance trap.
     *
     * AND IT IS THE PROOF THAT NO FINANCIAL BEHAVIOUR MOVED — by normalisation rather than by
     * assertion. Strip this file's banner, mask the one viewport content string, and the bytes must
     * be identical: every `name=`, every `value=`, every `route(`, every amount expression.
     */
    #[DataProvider('j196Pairs')]
    public function test_each_vendored_payment_override_is_its_module_view_with_only_the_viewport_changed(
        string $vendored,
        string $override
    ): void {
        $module = $this->maskViewport($this->read($vendored));

        $forked = $this->read($override);

        $this->assertStringStartsWith('{{--', $forked,
            $override . ' does not open with the override banner, so the normalisation below '
            . 'cannot find where the copied bytes begin.');

        $at = strpos($forked, "--}}\n");
        $this->assertNotFalse($at, $override . ': the override banner is not closed.');

        $copied = $this->maskViewport(substr($forked, $at + strlen("--}}\n")));

        $this->assertSame($module, $copied, sprintf(
            "%s is no longer its module view with only the viewport changed.\n"
            . "If the module was UPDATED upstream, re-derive this override from the new file in "
            . "the same commit — that is what this assertion is for. If the override was edited, "
            . "it has stopped being a one-attribute fork and the financial-behaviour claim in its "
            . "banner is no longer true.", $override
        ));
    }

    /** And each override's own viewport permits zoom, which the vendored one does not. */
    #[DataProvider('j196Pairs')]
    public function test_each_override_permits_zoom_where_its_module_view_does_not(
        string $vendored,
        string $override
    ): void {
        $this->assertSame([], $this->zoomFindings($this->read($override)), sprintf(
            '%s still restricts zoom, so the override changes nothing. Tag: %s',
            $override, $this->viewportTag($override)
        ));

        /* THE NEGATIVE CONTROL. If the vendored view were fixed upstream the override would be
           unnecessary, and this is where that is noticed rather than the override quietly becoming
           a frozen copy for no reason. */
        $this->assertNotSame([], $this->zoomFindings($this->read($vendored)), sprintf(
            '%s no longer restricts zoom, so %s exists for nothing: delete the override and its '
            . 'entry rather than carrying a fork of a vendored file that needs no fixing.',
            $vendored, $override
        ));
    }

    /** The override must still be a RESPONSIVE viewport — removing the wrong token is not the job. */
    #[DataProvider('j196Pairs')]
    public function test_each_override_keeps_a_responsive_viewport(string $vendored, string $override): void
    {
        $tag = $this->viewportTag($override);

        $this->assertMatchesRegularExpression('/width\s*=\s*device-width/i', $tag,
            $override . ': the viewport no longer sets width=device-width. Tag: ' . $tag);
        $this->assertMatchesRegularExpression('/initial-scale\s*=\s*1/i', $tag,
            $override . ': the viewport no longer sets initial-scale=1. Tag: ' . $tag);
        $this->assertStringNotContainsString('minimal-ui', $tag,
            $override . ': `minimal-ui` was removed in iOS 8 in 2014 and does nothing anywhere.');
    }

    /** The vendor boundary J196 said to preserve: not one byte of `packages/workdo/` is edited. */
    public function test_the_vendored_files_themselves_are_untouched_by_this_change(): void
    {
        foreach (array_keys(self::J196_OVERRIDES) as $vendored) {
            $source = $this->read($vendored);

            $this->assertStringNotContainsString('J196', $source, sprintf(
                '%s carries this change\'s own marker, so the vendored file was EDITED. J196: '
                . '"Preserve the approved WorkDo vendor boundary." The override is the mechanism; '
                . 'CLAUDE.md §2 forbids the edit.', $vendored
            ));
        }
    }

    /* ================================================ J198: the accent stays ================== */

    /**
     * `J198` — THE DARKENED ACCENT STAYS, AND THE BRAND MARK KEEPS THE EXACT TEAL.
     * =============================================================================================
     *
     * THE OWNER'S RULING: *"Preserve the accessible contrast correction and brand identity. Do not
     * reduce accessibility merely to match an original decorative fill."* It was raised as a
     * DISCLOSURE rather than a question — the accent was darkened on engineering's own authority
     * because it is a third party's brand colour on a page carrying their name — and the owner
     * confirmed it. So there is nothing to build here; what there is to do is make the ruling
     * un-revertable, which is what this case is.
     *
     * BOTH HALVES, because either alone can be satisfied by the wrong thing: the interactive fill
     * must be the DARKENED `#287B78` (5.01:1 on white at rest and on hover), and the LOGO must keep
     * DPO's exact `#54C7C3` (2.03:1 on white, and exempt from 1.4.3 and 1.4.11 as a logotype). A
     * revert "to match the brand" would show up as the first failing; a well-meaning sweep that
     * darkened the logo too would show up as the second.
     *
     * The ratios themselves are asserted by `PaymentSurfaceContrastTest`, which owns the contrast
     * arithmetic and its agreement with the browser harness. This case asserts the DECISION: that
     * the two colours have not swapped back.
     */
    public function test_the_darkened_payment_accent_is_not_reverted_to_the_brand_fill(): void
    {
        $source = $this->read('resources/views/DPO/pay.blade.php');

        $this->assertMatchesRegularExpression(
            '/\.payment-form\s+\.btn\s*\{[^}]*background-color:\s*#287B78/i', $source,
            'the DPO pay button\'s fill is no longer the darkened #287B78. J198: "Do not reduce '
            . 'accessibility merely to match an original decorative fill." White on #54C7C3 '
            . 'measures 2.03:1 against a 4.5:1 floor, on the button that takes a card payment.');

        $this->assertMatchesRegularExpression(
            '/\.payment-logo\s+svg\s+path\s*\{\s*fill:\s*#54C7C3/i', $source,
            'the DPO LOGO no longer carries the brand teal #54C7C3. J198 preserves brand identity '
            . 'as well as the correction: a logotype is exempt from 1.4.3 and 1.4.11, so darkening '
            . 'it buys no accessibility and changes a third party\'s mark on a page carrying their '
            . 'name.');
    }

    /* ================================================================ providers ================ */

    /** @return array<string, array{0: string}> */
    public static function paymentViews(): array
    {
        $cases = [];

        foreach (self::PAYMENT_VIEWS as $view) {
            $cases[basename($view, '.blade.php') . ' (' . dirname($view) . ')'] = [$view];
        }

        return $cases;
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function j196Pairs(): array
    {
        $cases = [];

        foreach (self::J196_OVERRIDES as $vendored => $override) {
            $cases[str_replace('resources/views/vendor/', '', $override)] = [$vendored, $override];
        }

        return $cases;
    }

    /* ================================================================= helpers ================= */

    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;

        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    private function stripBladeComments(string $source): string
    {
        return (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source);
    }

    private function withoutBladeComments(string $relative): string
    {
        return $this->stripBladeComments($this->read($relative));
    }

    /**
     * The `<html ...>` open tag, with Blade echoes consumed WHOLE.
     *
     * `<html\b[^>]*>` is wrong and it produced a false reading in the sibling normaliser first: a
     * `lang="{{ ... app()->getLocale() ... }}"` attribute contains a `>` inside the echo, so the
     * negated class stops at `app()-` and the tag appears to carry no `dir`.
     */
    private function htmlOpenTag(string $relative): string
    {
        $source = $this->withoutBladeComments($relative);

        $this->assertSame(1, preg_match('/<html\b(?:\{\{.*?\}\}|[^>])*>/is', $source, $m),
            $relative . ' has no `<html>` open tag this expression can read.');

        return $m[0];
    }

    /** The viewport content string replaced by a placeholder, so the rest can be compared. */
    private function maskViewport(string $source): string
    {
        return (string) preg_replace_callback(
            '/(<meta[^>]*name="viewport"[^>]*content=")([^"]*)(")/',
            static fn (array $m): string => $m[1] . '@VIEWPORT@' . $m[3],
            $source
        );
    }

    /**
     * The document's own viewport tag.
     *
     * BLADE COMMENTS ARE STRIPPED FIRST, AND THAT IS NOT TIDINESS: each override's banner quotes
     * the string `<meta name="viewport">` while explaining what it changed, so without the strip
     * this method returned the BANNER'S PROSE and all eight responsive-viewport cases failed
     * against correct files. `CLAUDE.md` §3 — a census that reads comments can be satisfied, or
     * broken, by prose about the thing it measures — arriving inside the test written to measure
     * the thing the prose is about.
     */
    private function viewportTag(string $relative): string
    {
        $source = $this->stripBladeComments($this->read($relative));

        $this->assertSame(1, preg_match('/<meta[^>]*name=["\']viewport["\'][^>]*>/i', $source, $m),
            $relative . ' has no viewport meta tag outside its comments.');

        return $m[0];
    }

    /**
     * Every reason a source restricts zoom. THE SAFE SET, not a list of spellings — the same
     * parser `ViewportAllowsZoomTest` uses, and for the same reason: the failure was spelled two
     * ways across these eight files, so a list of the ones found would be short by the next.
     *
     * @return list<string>
     */
    private function zoomFindings(string $source): array
    {
        $findings = [];

        preg_match_all('/<meta[^>]*name=["\']viewport["\'][^>]*>/i',
            $this->stripBladeComments($source), $tags);

        foreach ($tags[0] as $tag) {
            if (! preg_match('/content\s*=\s*"([^"]*)"/i', $tag, $m)) {
                continue;
            }

            $pairs = [];
            foreach (explode(',', $m[1]) as $part) {
                $part = trim($part);

                if ($part === '') {
                    continue;
                }

                if (! str_contains($part, '=')) {
                    $findings[] = 'bare token `' . $part . '`';
                    continue;
                }

                [$key, $value] = array_map('trim', explode('=', $part, 2));
                $pairs[strtolower($key)] = strtolower($value);
            }

            if (isset($pairs['user-scalable'])
                && ! in_array($pairs['user-scalable'], ['yes', '1', '1.0'], true)) {
                $findings[] = 'user-scalable=' . $pairs['user-scalable'];
            }

            if (isset($pairs['maximum-scale']) && (float) $pairs['maximum-scale'] < 2.0) {
                $findings[] = 'maximum-scale=' . $pairs['maximum-scale'];
            }

            if (isset($pairs['minimum-scale'], $pairs['maximum-scale'])
                && (float) $pairs['minimum-scale'] >= (float) $pairs['maximum-scale']) {
                $findings[] = 'minimum-scale pins the scale';
            }
        }

        return $findings;
    }

    /**
     * Every blade file under a directory, keyed by repository-relative path.
     *
     * @return array<string, string>
     */
    private function bladeFilesUnder(string $directory): array
    {
        $root = dirname(__DIR__, 3);
        $out = [];

        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root . '/' . $directory,
                \FilesystemIterator::SKIP_DOTS));

        foreach ($it as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }

            $out[str_replace($root . '/', '', $file->getPathname())]
                = (string) file_get_contents($file->getPathname());
        }

        ksort($out);

        /* A directory walk that found nothing passes every assertion over it. */
        $this->assertGreaterThan(300, count($out),
            'the view walk found only ' . count($out) . ' blade files under ' . $directory
            . ', which is fewer than the tree holds, so the census is close to vacuous.');

        return $out;
    }
}
