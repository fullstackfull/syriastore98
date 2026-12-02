<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * P2.5-WAVE-21 — the merchant shell does not ask the browser to disable pinch-zoom.
 * ================================================================================================
 *
 * FOUND BY MEASURING SOMETHING ELSE. A phone-width pass over the merchant list screens read the
 * document's own `<meta name="viewport">` off the rendered page and it carried:
 *
 *     width=device-width, initial-scale=1.0, user-scalable=0, minimal-ui
 *
 * `user-scalable=0` asks the browser to prevent the user from zooming. Where it is honoured --
 * Chrome on Android honours it unless the person has turned on "Force enable zoom" -- a merchant
 * who needs to magnify cannot, which is WCAG 2.1 SC 1.4.4 Resize Text (AA). The ui-ux-pro-max
 * rule this project vendors names it directly: "viewport-meta -- width=device-width
 * initial-scale=1 (never disable zoom)".
 *
 * STATED HONESTLY: Safari on iOS has ignored `user-scalable=no` since iOS 10, so this is not a
 * failure on every device. It is a declaration asking for a failure, it is honoured somewhere,
 * and removing it cannot regress anything -- zoom becoming available is never a loss.
 *
 * `minimal-ui` goes with it. It was an iOS 7.1-only token, removed in iOS 8 in 2014, and has done
 * nothing in any browser for a decade.
 *
 * SCOPE. This covers the two layouts that ARE the Phase 2.5 Merchant Experience: layouts/app
 * (every merchant screen) and layouts/guest (sign-in).
 *
 * TWELVE MORE VIEWS CARRIED THE SAME TOKEN, and the lists below are MEASURED rather than grepped
 * by hand -- a hand search found six of the fourteen and this test found the rest on its first run.
 *
 * NINE OF THE TWELVE WERE PAYMENT SURFACES AND ARE NOW FIXED AND ASSERTED (see PAYMENT_VIEWS).
 * They were recorded as out of phase, on the stated ground that "the owner's standing restrictions
 * put payment flows outside an incidental accessibility sweep" -- an exemption that named its own
 * debt: "It is a real WCAG 1.4.4 failure and it is still owed." It was discharged as its own slice,
 * which is what that sentence was asking for. The entries MOVED from exempt to asserted rather
 * than being deleted: a view that falls out of this file is a view nothing proves anything about.
 *
 * TWO REMAIN OUT OF PHASE, neither a payment surface: Phase 06 owns marketplace/marketplace, and
 * partision/head.blade.php is DEAD -- it is reached only from layouts/main.blade.php and MEASURED:
 * zero views extend layouts.main.
 *
 * EIGHT VENDORED PAYMENT VIEWS carry it and CANNOT be edited here (CLAUDE.md §2). They are
 * reported, in both directions, by VENDORED_PAYMENT_VIEWS_THAT_DISABLE_ZOOM.
 *
 * THE RECOGNISER IS A SAFE SET, not a list of the spellings that were found. `zoomFindings()`
 * allowlists the keys a viewport may carry and the values each may take; a bare token, an unknown
 * key, `maximum-scale` below 2 and a `minimum-scale` that is not below `maximum-scale` are all
 * findings without anybody having thought of them. CLAUDE.md §3 is explicit about why: "A list of
 * dangerous spellings is always short by the one nobody thought of."
 */
class ViewportAllowsZoomTest extends TestCase
{
    /** The two layouts this phase owns. */
    private const MERCHANT_LAYOUTS = [
        'resources/views/layouts/app.blade.php',
        'resources/views/layouts/guest.blade.php',
    ];

    /**
     * THE PAYMENT SURFACES, DISCHARGED. They were in OUT_OF_PHASE below and are now ASSERTED.
     * =============================================================================================
     *
     * The exemption this list replaces was recorded, not forgotten: "it is a payment gateway's own
     * page, and the owner's standing restrictions put payment flows outside an incidental
     * accessibility sweep. It is a real WCAG 1.4.4 failure and it is still owed." It is now owed no
     * longer, and the entries are MOVED rather than deleted -- a view that drops out of this file
     * entirely is a view nothing proves anything about, which is the shape the exemption was in.
     *
     * NINE VIEWS, not the one that was named. The named instance was
     * `front_end/payment/nmi-payment.blade.php`; a safe-set census over `resources/views` found
     * eight more carrying the same failure in TWO spellings -- `user-scalable=0` and the stricter
     * `maximum-scale=1`, which caps zoom at 100% whatever `user-scalable` says. Each is rendered by
     * a live first-party handler, named here so a reader can reach the surface:
     *
     *   front_end/payment/nmi-payment     PaymentService::...          storefront order, NMI
     *   payment/nmi-payment               NMIPayController             SaaS plan purchase, NMI
     *   payment/authorizenet              PaymentService::...          storefront order, Authorize.net
     *   plans/request                     AuthorizeNetPaymnetController SaaS plan purchase, Authorize.net
     *   plans/cybersourcerequest          CyberSourceController        SaaS plan purchase, Cybersource
     *   plans/Braintreepayment            BraintreeController          SaaS plan purchase, Braintree
     *   plans/Powertranz-payment          PowertranzPaymentController  storefront order, PowerTranz
     *   plans/Powertranz-planpayment      PowertranzPaymentController  SaaS plan purchase, PowerTranz
     *   DPO/pay                           DPOPayController             DPO Pay hand-off
     *
     * NOTHING A HANDLER READS WAS TOUCHED. Each change is the `content` attribute of one `<meta>`
     * tag; no `name`, `value`, route, price or gateway parameter moved. A payment view is a money
     * surface and the viewport is the only thing in it that is not.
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
     * VENDORED, SO REPORTED RATHER THAN EDITED -- and asserted in both directions so the report
     * cannot rot into prose.
     * =============================================================================================
     *
     * `CLAUDE.md` §2: "Do not edit vendored `packages/workdo/` (except first-party `LynomiaChat`)
     * as a shortcut." These eight carry the identical failure in the identical two spellings, and
     * none of them `@extends` anything -- each is a standalone document with its own `<head>` -- so
     * there is no first-party layout where the fix could land instead.
     *
     * A FIX IS AVAILABLE AND IS AN OWNER DECISION, not an oversight: these are module views
     * addressed as `<namespace>::payment.<gateway>`, so `resources/views/vendor/<namespace>/...`
     * overrides them, and THREE SUCH OVERRIDES ALREADY EXIST in this repository
     * (`vendor/campaigns/payment/midtrans.blade.php` and its Donation and LotteryPrizes siblings,
     * all three with a zoom-permitting viewport). Taking that route forks eight vendored documents
     * into first-party maintenance to change one attribute in each, which is a cost the owner
     * should accept rather than a lane. Raised as J196.
     *
     * REACHABILITY IS A SEPARATE QUESTION AND IS NOT ASSUMED HERE. `CLAUDE.md` §1: most WorkDo
     * modules load only if an `add_on_managers` row exists, and `Campaigns`, `Donation` and
     * `LotteryPrizes` are not in `PackageServiceProvider`'s `$staticAddons`. So these pages are
     * reachable only on a store that has activated the module. That lowers the exposure; it does
     * not change the markup, which is what this list is about.
     */
    private const VENDORED_PAYMENT_VIEWS_THAT_DISABLE_ZOOM = [
        'packages/workdo/Campaigns/src/resources/views/payment/Braintree.blade.php',
        'packages/workdo/Campaigns/src/resources/views/payment/Powertranz.blade.php',
        'packages/workdo/Campaigns/src/resources/views/payment/authorizenet.blade.php',
        'packages/workdo/Campaigns/src/resources/views/payment/cybersource.blade.php',
        'packages/workdo/Campaigns/src/resources/views/payment/dpo_pay.blade.php',
        'packages/workdo/Campaigns/src/resources/views/payment/nmi.blade.php',
        'packages/workdo/Donation/src/resources/views/payment/authorizenet.blade.php',
        'packages/workdo/LotteryPrizes/src/resources/views/payment/authorizenet.blade.php',
    ];

    /**
     * Out of this phase's scope, asserted so the list cannot quietly grow and so the next phase
     * inherits a measured fact. Each entry is a view that still disables zoom.
     *
     * THIS LIST WAS ELEVEN AND IS NOW TWO. The nine payment views that were here are discharged
     * and asserted in PAYMENT_VIEWS above; the two that remain are not payment surfaces.
     */
    private const OUT_OF_PHASE = [
        // Phase 06 — the marketplace. Carries `maximum-scale=1` as well as `user-scalable=0`.
        'marketplace/marketplace.blade.php',

        // DEAD, and kept in the list rather than fixed because fixing it would change nothing.
        // partision/head.blade.php is reached only from layouts/main.blade.php, and MEASURED:
        // ZERO views extend layouts.main. Deleting dead code is a different slice.
        'partision/head.blade.php',
    ];

    /**
     * P3-M2-E. The theme copies are the ones a shopper actually loads.
     *
     * `stores.theme_id` drives `Theme::set()`, which `prependLocation()`s the theme's own view
     * directory, so `front_end/layouts/app.blade.php` resolves to the THEME's copy and the one in
     * `resources/views` is only the fallback for a store whose theme is empty. All four existed
     * with `maximum-scale=1`. The scan below covers `resources/views` only, so without this the
     * three theme copies could be re-broken and nothing would notice.
     */
    private const STOREFRONT_LAYOUTS = [
        'themes/stylique/views/front_end/layouts/app.blade.php',
        'themes/techzonix/views/front_end/layouts/app.blade.php',
        'themes/greentic/views/front_end/layouts/app.blade.php',
        'resources/views/front_end/layouts/app.blade.php',
    ];

    public function test_premise_every_storefront_layout_declares_a_viewport(): void
    {
        foreach (self::STOREFRONT_LAYOUTS as $layout) {
            $this->assertMatchesRegularExpression(
                '/<meta\s+name="viewport"/i', $this->read($layout),
                $layout . ' no longer declares a viewport at all, so the assertions below are '
                . 'vacuous.');
        }
    }

    public function test_no_storefront_layout_disables_zoom(): void
    {
        foreach (self::STOREFRONT_LAYOUTS as $layout) {
            $tag = $this->viewportTag($layout);

            $this->assertDoesNotMatchRegularExpression('/user-scalable\s*=\s*(0|no)/i', $tag,
                $layout . ': the storefront viewport asks the browser to disable zoom. Tag: ' . $tag);

            $this->assertDoesNotMatchRegularExpression('/maximum-scale\s*=\s*1(\.0)?\b/i', $tag,
                $layout . ': `maximum-scale=1` caps zoom at 100%. This is what axe reported as '
                . 'meta-viewport (critical) on every storefront page. Tag: ' . $tag);
        }
    }

    public function test_every_storefront_layout_keeps_a_responsive_viewport(): void
    {
        foreach (self::STOREFRONT_LAYOUTS as $layout) {
            $tag = $this->viewportTag($layout);

            $this->assertMatchesRegularExpression('/width\s*=\s*device-width/i', $tag,
                $layout . ': the viewport no longer sets width=device-width.');
            $this->assertMatchesRegularExpression('/initial-scale\s*=\s*1/i', $tag,
                $layout . ': the viewport no longer sets initial-scale=1.');
        }
    }

    /** No theme view may reintroduce the token the merchant shell and the storefront shed. */
    public function test_no_theme_view_disables_zoom(): void
    {
        $root  = dirname(__DIR__, 3) . '/themes';
        $found = [];

        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));

        foreach ($it as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }

            $source = preg_replace('/\{\{--.*?--\}\}/s', '', (string) file_get_contents($file->getPathname()));

            if ($this->zoomFindingsIn($source) !== []) {
                $found[] = str_replace($root . '/', '', $file->getPathname());
            }
        }

        sort($found);

        $this->assertSame([], $found,
            "A theme view disables pinch-zoom. The three storefront layouts were fixed in M2-E; "
            . "this is a regression or a new theme that copied the old line.\n  found: "
            . implode(', ', $found));
    }

    public function test_premise_both_merchant_layouts_declare_a_viewport(): void
    {
        foreach (self::MERCHANT_LAYOUTS as $layout) {
            $this->assertMatchesRegularExpression(
                '/<meta\s+name="viewport"/i', $this->read($layout),
                $layout . ' no longer declares a viewport at all, so the assertions below are '
                . 'vacuous. A responsive admin needs one.');
        }
    }

    public function test_neither_merchant_layout_disables_zoom(): void
    {
        foreach (self::MERCHANT_LAYOUTS as $layout) {
            $tag = $this->viewportTag($layout);

            $this->assertDoesNotMatchRegularExpression('/user-scalable\s*=\s*(0|no)/i', $tag,
                $layout . ': the viewport asks the browser to disable zoom, which fails WCAG 2.1 '
                . 'SC 1.4.4 wherever it is honoured. Tag: ' . $tag);

            $this->assertDoesNotMatchRegularExpression('/maximum-scale\s*=\s*1(\.0)?\b/i', $tag,
                $layout . ': `maximum-scale=1` caps zoom at 100%, which is the same failure by '
                . 'another route. Tag: ' . $tag);
        }
    }

    /** It still has to BE a responsive viewport — removing the wrong token is not the whole job. */
    public function test_both_merchant_layouts_keep_a_responsive_viewport(): void
    {
        foreach (self::MERCHANT_LAYOUTS as $layout) {
            $tag = $this->viewportTag($layout);

            $this->assertMatchesRegularExpression('/width\s*=\s*device-width/i', $tag,
                $layout . ': the viewport no longer sets width=device-width.');
            $this->assertMatchesRegularExpression('/initial-scale\s*=\s*1/i', $tag,
                $layout . ': the viewport no longer sets initial-scale=1.');
        }
    }

    /** A decade-dead iOS 7.1 token. Asserted gone so it is not re-pasted from a vendored view. */
    public function test_the_dead_minimal_ui_token_is_gone_from_the_merchant_layouts(): void
    {
        foreach (self::MERCHANT_LAYOUTS as $layout) {
            $this->assertStringNotContainsString('minimal-ui', $this->viewportTag($layout),
                $layout . ': `minimal-ui` was removed in iOS 8 in 2014 and does nothing anywhere.');
        }
    }

    /**
     * The out-of-phase list is asserted in BOTH directions: a NEW view that disables zoom fails
     * here, and so does one of these being fixed without its entry being deleted.
     */
    public function test_the_out_of_phase_list_is_exactly_the_views_that_still_disable_zoom(): void
    {
        $root = dirname(__DIR__, 3) . '/resources/views';
        $found = [];

        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));

        foreach ($it as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }

            $source = preg_replace('/\{\{--.*?--\}\}/s', '', (string) file_get_contents($file->getPathname()));

            if ($this->zoomFindingsIn($source) !== []) {
                $found[] = str_replace($root . '/', '', $file->getPathname());
            }
        }

        sort($found);
        $expected = self::OUT_OF_PHASE;
        sort($expected);

        $this->assertSame($expected, $found,
            "The set of views that disable zoom has moved. If one was FIXED, delete its entry "
            . "here; if a NEW one appeared, it is a regression.\n  expected: "
            . implode(', ', $expected) . "\n  found:    " . implode(', ', $found));
    }

    /* ========================================================= the payment surfaces ========== */

    /** Premise: each discharged payment view still exists and still declares a viewport. */
    public function test_premise_every_payment_view_declares_a_viewport(): void
    {
        foreach (self::PAYMENT_VIEWS as $view) {
            $this->assertMatchesRegularExpression(
                '/<meta\s+name="viewport"/i', $this->read($view),
                $view . ' no longer declares a viewport at all, so the assertions below are '
                . 'vacuous. These are standalone gateway documents with no layout to inherit one '
                . 'from, so a missing viewport is its own mobile defect.');
        }
    }

    /**
     * THE DISCHARGE. Every payment view must permit a shopper to zoom.
     *
     * Asserted through the SAFE-SET parser rather than against the two spellings that were found,
     * so `maximum-scale=1.5`, `user-scalable=false` and `minimum-scale=2, maximum-scale=2` fail
     * here too without anybody having thought of them. `CLAUDE.md` §3: "WHEN A CENSUS HUNTS FOR
     * SOMETHING DANGEROUS, ENUMERATE THE SAFE SET INSTEAD."
     */
    public function test_every_payment_view_permits_zoom(): void
    {
        foreach (self::PAYMENT_VIEWS as $view) {
            $findings = $this->zoomFindingsIn($this->read($view));

            $this->assertSame([], $findings,
                $view . ": this payment view asks the browser to restrict zoom, which fails WCAG "
                . "2.1 SC 1.4.4 (Resize Text, AA) wherever it is honoured. A merchant or shopper "
                . "who needs to magnify a card-number field cannot.\n  tag:      "
                . $this->viewportTag($view) . "\n  findings: " . implode('; ', $findings));
        }
    }

    /** It still has to BE a responsive viewport — removing the wrong token is not the whole job. */
    public function test_every_payment_view_keeps_a_responsive_viewport(): void
    {
        foreach (self::PAYMENT_VIEWS as $view) {
            $tag = $this->viewportTag($view);

            $this->assertMatchesRegularExpression('/width\s*=\s*device-width/i', $tag,
                $view . ': the viewport no longer sets width=device-width. Tag: ' . $tag);
            $this->assertMatchesRegularExpression('/initial-scale\s*=\s*1/i', $tag,
                $view . ': the viewport no longer sets initial-scale=1. Tag: ' . $tag);
        }
    }

    /** A decade-dead iOS 7.1 token. Five of the nine carried it; asserted gone so it is not re-pasted. */
    public function test_the_dead_minimal_ui_token_is_gone_from_the_payment_views(): void
    {
        foreach (self::PAYMENT_VIEWS as $view) {
            $this->assertStringNotContainsString('minimal-ui', $this->viewportTag($view),
                $view . ': `minimal-ui` was removed in iOS 8 in 2014 and does nothing anywhere.');
        }
    }

    /**
     * THE ASSERTED LIST CANNOT QUIETLY SHRINK, which is the decay path the old exemption took.
     * =============================================================================================
     *
     * MEASURED, and it is why this test exists: dropping one entry from PAYMENT_VIEWS and running
     * the suite is GREEN on every other method in this file. Nothing else notices, because every
     * other assertion about these views iterates the list — so the list is the premise, and a
     * premise that can be edited away is the shape the exemption was in. `CLAUDE.md` §4.1: "Never
     * silently reduce the approved scope."
     *
     * THE NARROWER TRUTH, STATED SO THE COUNT IS NOT MISTAKEN FOR THE WHOLE GUARD: a dropped entry
     * cannot let the DEFECT back in by itself. `test_the_out_of_phase_list_is_exactly_the_views_...`
     * scans the whole of `resources/views` and would report the view as an undeclared regression
     * whether or not PAYMENT_VIEWS still names it; `mutate-gap660-payment-viewport.py` drops the
     * entry AND reintroduces the token in one mutation to show that. What a dropped entry loses is
     * the POSITIVE proof — the file would stop proving the view is zoomable and would only prove it
     * is not currently broken, which is a weaker claim and the one the exemption already made.
     *
     * THE FIGURE LIVES BESIDE THE LIST IT COUNTS, which is the only safe place for one. `CLAUDE.md`
     * §4: "a duplicated figure is only safe if something checks it." Nine is not restated anywhere
     * a reader would have to trust it — not in the class docblock, which says "nine" in prose next
     * to the named views, and not in any gap row.
     */
    public function test_the_payment_view_list_still_names_every_discharged_view(): void
    {
        $this->assertCount(9, self::PAYMENT_VIEWS,
            'PAYMENT_VIEWS no longer holds the nine views this lane discharged. If a payment view '
            . 'was legitimately added or removed from the product, change this figure in the same '
            . 'commit and say so; if an entry was deleted to quiet a failure, that is the decay '
            . 'this assertion exists to stop.');

        $this->assertSame(array_values(array_unique(self::PAYMENT_VIEWS)), self::PAYMENT_VIEWS,
            'PAYMENT_VIEWS holds a duplicate, so the count above can be satisfied by nine entries '
            . 'naming fewer than nine views.');

        /* Each must still be a STANDALONE document carrying its own viewport. A payment view that
           became a `@extends` child would inherit the layout's viewport instead, and asserting
           its own tag would then be asserting a tag nothing renders. */
        foreach (self::PAYMENT_VIEWS as $view) {
            $source = $this->read($view);

            $this->assertDoesNotMatchRegularExpression('/^\s*@extends\(/m', $source,
                $view . ' now extends a layout, so the viewport it declares is no longer '
                . 'necessarily the one the browser reads. Assert the layout instead.');
        }
    }

    /**
     * THE VENDORED RESIDUE, asserted in BOTH directions: a NEW vendored payment view that disables
     * zoom fails here, and so does one of these being fixed without its entry being deleted.
     *
     * The scan is scoped to `payment` directories under `packages/workdo/`, which is the subject
     * of this lane. Other vendored views disable zoom too — the LandingPage layouts and fourteen
     * Marketing card themes — and they are deliberately NOT in scope here: a list that grew to
     * cover them would stop saying anything about payment.
     */
    public function test_the_vendored_payment_residue_is_exactly_what_is_reported(): void
    {
        $root  = dirname(__DIR__, 3);
        $found = [];

        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root . '/packages/workdo',
                \FilesystemIterator::SKIP_DOTS));

        foreach ($it as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }

            $relative = str_replace($root . '/', '', $file->getPathname());

            /* `/payment/` and `/payments/`, either case, anywhere in the module's view tree. */
            if (! preg_match('#/payments?/#i', $relative)) {
                continue;
            }

            if ($this->zoomFindingsIn((string) file_get_contents($file->getPathname())) !== []) {
                $found[] = $relative;
            }
        }

        sort($found);
        $expected = self::VENDORED_PAYMENT_VIEWS_THAT_DISABLE_ZOOM;
        sort($expected);

        $this->assertSame($expected, $found,
            "The set of VENDORED payment views that disable zoom has moved. These are reported "
            . "rather than edited (CLAUDE.md §2 forbids editing packages/workdo/); if one was "
            . "fixed upstream, delete its entry, and if a new one appeared, the vendored report "
            . "owes it.\n  expected: " . implode(', ', $expected)
            . "\n  found:    " . implode(', ', $found));
    }

    /** Premise: the vendored report is about files that exist, so it cannot pass on a typo. */
    public function test_premise_every_reported_vendored_payment_view_exists(): void
    {
        foreach (self::VENDORED_PAYMENT_VIEWS_THAT_DISABLE_ZOOM as $view) {
            $this->assertFileExists(dirname(__DIR__, 3) . '/' . $view);
        }
    }

    /* ========================================================== the safe-set parser =========== */

    /**
     * EVERY KEY A VIEWPORT MAY CARRY. Anything else is a finding, which is the whole point: the
     * failure that started this lane was spelled `user-scalable=0` and the eight that came with it
     * were spelled two ways, so a list of the spellings found would have been short by the next
     * one. `minimal-ui` is not here and is caught as a bare token.
     */
    private const ALLOWED_VIEWPORT_KEYS = [
        'width', 'height', 'initial-scale', 'minimum-scale', 'maximum-scale', 'user-scalable',
        'viewport-fit', 'interactive-widget', 'shrink-to-fit',
    ];

    /**
     * Every reason this SOURCE restricts zoom, across EVERY viewport tag it declares.
     *
     * Blade comments are stripped first. `CLAUDE.md` §3: a census that reads comments can be
     * satisfied — or broken — by prose about the thing it measures, and this file's own docblocks
     * quote `user-scalable=0` repeatedly.
     *
     * ALL TAGS, not the first. The predecessor used `preg_match`, so a document declaring a safe
     * viewport and then a zoom-blocking one read clean. Measured: no file in the tree does that
     * today, so this is a strengthening with no change of verdict.
     *
     * @return list<string>
     */
    private function zoomFindingsIn(string $source): array
    {
        $source = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source);

        if (! preg_match_all('/<meta[^>]*name=["\']viewport["\'][^>]*>/i', $source, $matches)) {
            return [];
        }

        $findings = [];

        foreach ($matches[0] as $tag) {
            foreach ($this->zoomFindings($tag) as $finding) {
                $findings[] = $finding;
            }
        }

        return $findings;
    }

    /**
     * Every reason ONE viewport tag restricts zoom below WCAG 2.1 SC 1.4.4's 200%.
     *
     * The thresholds, stated rather than left to a regex:
     *   - `user-scalable` must be `yes` or `1`; `0`, `no` and anything else restricts;
     *   - `maximum-scale` must be at least 2, i.e. 200%. This is axe-core's `meta-viewport`
     *     threshold for the AA rule, not the stricter 5 of its best-practice rule;
     *   - `minimum-scale` equal to or above `maximum-scale` pins the scale however large both are;
     *   - any key outside ALLOWED_VIEWPORT_KEYS, and any bare token, is reported for a human to
     *     read rather than quietly allowed.
     *
     * @return list<string>
     */
    private function zoomFindings(string $tag): array
    {
        if (! preg_match('/content\s*=\s*(["\'])(.*?)\1/is', $tag, $matches)) {
            return ['the viewport tag carries no readable `content` attribute'];
        }

        $findings = [];
        $pairs    = [];

        foreach (preg_split('/\s*,\s*/', trim($matches[2])) as $token) {
            $token = trim((string) $token);

            if ($token === '') {
                continue;
            }

            if (! str_contains($token, '=')) {
                $findings[] = sprintf('bare token `%s` is not a viewport directive', $token);
                continue;
            }

            [$key, $value] = array_map('trim', explode('=', $token, 2));
            $key = strtolower($key);

            if (! in_array($key, self::ALLOWED_VIEWPORT_KEYS, true)) {
                $findings[] = sprintf('unknown key `%s`', $key);
                continue;
            }

            $pairs[$key] = strtolower($value);
        }

        if (isset($pairs['user-scalable'])
            && ! in_array($pairs['user-scalable'], ['yes', '1', '1.0'], true)) {
            $findings[] = sprintf('user-scalable=%s prevents pinch-zoom', $pairs['user-scalable']);
        }

        if (isset($pairs['maximum-scale']) && (float) $pairs['maximum-scale'] < 2.0) {
            $findings[] = sprintf('maximum-scale=%s caps zoom below 200%%', $pairs['maximum-scale']);
        }

        if (isset($pairs['minimum-scale'], $pairs['maximum-scale'])
            && (float) $pairs['minimum-scale'] >= (float) $pairs['maximum-scale']) {
            $findings[] = sprintf('minimum-scale=%s is not below maximum-scale=%s, which pins the '
                . 'scale', $pairs['minimum-scale'], $pairs['maximum-scale']);
        }

        return $findings;
    }

    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    private function viewportTag(string $layout): string
    {
        $this->assertTrue(
            (bool) preg_match('/<meta[^>]*name="viewport"[^>]*>/i', $this->read($layout), $m),
            $layout . ' has no viewport meta tag.');

        return $m[0];
    }
}
