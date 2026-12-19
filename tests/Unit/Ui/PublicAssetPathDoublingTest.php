<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;

/**
 * P2.5-WAVE-33 — THE `/public/assets` PATH DOUBLING, FOR THE THIRD TIME.
 * ================================================================================================
 *
 * In Laravel `public/` IS the document root, so a url built as `asset('public/x')` — or written by
 * hand as `site_url + '/public/x'` — resolves to `/public/x` and 404s, while `/x` answers 200 for
 * the very same file on disk. This project has now met that one mistake three times:
 *
 *   P2-A-01  `asset('public/assets/css/rtl-style-dark.css')`     the layout stylesheet. An Arabic
 *            (resources/views/layouts/app.blade.php:168-180)     merchant in dark mode loaded NO
 *                                                                stylesheet at all.
 *   F16      three `asset('public/...')` script tags             `Dropzone is not defined` and
 *            (resources/views/partision/footerlink.blade.php)    `.select2 is not a function` on
 *                                                                EVERY admin page.
 *   WAVE-33  the toast icons, 8 string literals in 3 files       every success and every error
 *                                                                toast painted a BROKEN 48x48 img.
 *
 * The third one was found by watching the network while rendering 46 merchant pages that the
 * coverage matrix had never had rendered: `/public/assets/images/notification/high_priority-48.png`
 * answered 404 on `/dashboard` and `/profile`, and the file is on disk at
 * `public/assets/images/notification/high_priority-48.png`.
 *
 * IT IS VISIBLE, which is why this is a defect and not a wasted request. Read from the plugin's
 * own source rather than assumed: `public/assets/js/plugins/notifier.js:34-42` creates
 * `<img class="img" src=icon>` and appends it when `icon.length > 0`, and
 * `public/assets/css/plugins/notifier.css` sizes `.img` at 48x48 inside a floated `.notifier-img`.
 * Nothing hides it. A merchant whose save failed saw a broken-image glyph beside the reason.
 *
 * WHY A COMMENT STRIP IS NOT OPTIONAL. Two of the files in the tree carry this exact string
 * INSIDE `{{-- --}}` blocks, because that is where the first two repairs recorded their
 * measurements. A `str_contains` over the raw bytes therefore reports the documentation as the
 * defect — the same way a mutation of this phase's ARIA-role assertion once passed because the
 * string it looked for was present in a `//` comment. So comments are stripped before the scan,
 * and the strip is asserted to work by test_the_comment_strip_removes_the_documented_occurrences.
 */
class PublicAssetPathDoublingTest extends TestCase
{
    /** Repository root. */
    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /** Every first-party file that can build a url. Vendored trees are excluded by construction. */
    private static function sources(): array
    {
        $root = self::root();
        $files = [];

        foreach ([
            $root . '/resources/views',
            $root . '/app',
        ] as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->isFile() && preg_match('/\.(blade\.php|php|js)$/', $f->getFilename())) {
                    $files[] = $f->getPathname();
                }
            }
        }

        // `public/js/*.js` TOP LEVEL ONLY. `public/assets/js/plugins/` is the host's and is pinned
        // by hash elsewhere; scanning it would ratchet code this project must not edit.
        foreach (glob($root . '/public/js/*.js') as $f) {
            $files[] = $f;
        }

        return $files;
    }

    /** Blade and block comments removed; what is left is code that really runs. */
    private static function strip(string $src): string
    {
        $src = preg_replace('/\{\{--.*?--\}\}/s', '', $src) ?? $src;
        $src = preg_replace('#/\*.*?\*/#s', '', $src) ?? $src;

        // A line-comment strip cannot be a blind `//`-to-end-of-line: that would eat the rest of
        // any line containing `http://`. Only a line whose first non-space characters open a
        // comment is dropped, which is what the real cases look like.
        $out = [];
        foreach (explode("\n", $src) as $line) {
            $t = ltrim($line);
            if (str_starts_with($t, '//') || str_starts_with($t, '*') || str_starts_with($t, '#')) {
                continue;
            }
            $out[] = $line;
        }

        return implode("\n", $out);
    }

    /**
     * SURFACES PHASE 2.5 DOES NOT AUTHORISE, AND WHY THE COUNT IS PINNED RATHER THAN FIXED.
     *
     * The same mistake sits 80 more times in 17 files (81 in 18 until `GAP-663` fixed the one in
     * `plans/Powertranz-planpayment.blade.php`), and every one of them is on a surface this
     * phase must not touch: the storefront theme layout and `front_end/` (Phase 03), `marketplace/`
     * (Phase 06), and `payment/` + `plans/` + `DPO/`, which are the payment gateway and
     * subscription hand-off documents. CLAUDE.md puts payments among the changes that need an owner
     * decision, so they are DECLARED here, with their counts, instead of being quietly fixed or
     * quietly allowed. A new occurrence anywhere -- in scope or out -- reddens CI.
     */
    private const OUT_OF_SCOPE_PREFIXES = [
        'resources/views/front_end/',
        'resources/views/marketplace/',
        'resources/views/payment/',
        'resources/views/plans/',
        'resources/views/DPO/',
        'resources/views/layouts/theme_layout.blade.php',
        /* ADDED 2026-12-02 BY `J196`, AND THE REASON IS STRONGER THAN "PAYMENTS ARE OUT OF SCOPE".
           These three directories hold the eight authorized HOST OVERRIDES of vendored payment
           documents. An override in this repository is a VERBATIM copy with exactly the changed
           expressions, and a test pins it equal to its module view so that an upstream update
           fails the build instead of silently serving the old markup
           (`PaymentDocumentModeTest::test_each_vendored_payment_override_is_its_module_view_with_
           only_the_viewport_changed`). Sweeping the doubled `public/` segment INSIDE one of them
           would break that equality and turn a one-attribute fork into a divergent copy -- so the
           occurrences are the MODULE's, they arrived with the fork rather than being written here,
           and the right place to fix them is `GAP-762`'s sweep of the first-party originals, which
           is a different change with a different blast radius. Declared with their count rather
           than quietly allowed, exactly as the six prefixes above are. */
        'resources/views/vendor/campaigns/payment/',
        'resources/views/vendor/donation/payment/',
        'resources/views/vendor/lottery-prizes/payment/',
    ];

    /**
     * Measured 2026-11-06, not inferred: 81 occurrences in 18 files. RE-MEASURED 2026-12-02 and
     * one lower in both: 80 in 17.
     *
     * `resources/views/plans/Powertranz-planpayment.blade.php` held exactly ONE, and it was the
     * same `rtl-style-dark.css` stylesheet as P2-A-01 above — the fourth repair of that one
     * mistake, and the first on a payment hand-off document. It was fixed under `GAP-663` rather
     * than left declared here, because closing that row MADE the branch reachable: the view read
     * `$setting['cust_darklayout']` and `$setting['SITE_RTL']` that its controller never passed,
     * so until then no merchant could take the branch and the 404 was latent. Passing the
     * settings without fixing the path would have shipped a payment form with no layout CSS to
     * the one principal the branch exists for.
     *
     * THE DECLARED SET IS STILL THE RIGHT SHAPE and the remaining 80 are still out of scope for
     * the same stated reason. The count went DOWN, which this test's own message says to record
     * here; nothing new was introduced.
     */
    /**
     * **RE-MEASURED 2026-12-02 AFTER `J196`: 109 occurrences in 23 files, and every one of the 29
     * new occurrences and 6 new files is a COPY rather than a new mistake.**
     *
     * `J196` forked eight vendored payment documents into `resources/views/vendor/` to change one
     * viewport attribute in each; six of the eight carry the module's own doubled `public/`
     * segments, which the fork brought with them:
     *
     *   vendor/campaigns/payment/authorizenet       7   (the module's copy of the same file as
     *   vendor/donation/payment/authorizenet        7    `payment/authorizenet`, which carries 7)
     *   vendor/lottery-prizes/payment/authorizenet  7
     *   vendor/campaigns/payment/Braintree          5
     *   vendor/campaigns/payment/dpo_pay            2
     *   vendor/campaigns/payment/Powertranz         1
     *                                              --
     *                                              29   in 6 files;  80 + 29 = 109, 17 + 6 = 23
     *
     * `vendor/campaigns/payment/cybersource` and `vendor/campaigns/payment/nmi` carry none, which
     * is why it is 6 new files and not 8.
     *
     * THEY ARE NOT SWEPT HERE, and the reason is the override contract rather than scope: an
     * override is a verbatim copy whose equality with its module view is ASSERTED, so that an
     * upstream update reddens the build instead of silently serving the old markup. Editing a path
     * inside one breaks that equality and turns a one-attribute fork into a divergent copy. The
     * fix belongs with `GAP-762`'s sweep of the first-party originals.
     */
    /**
     * **RE-MEASURED 2026-12-19 AFTER `GAP-762`: 78 occurrences in 13 files.** GAP-762 swept the
     * doubled `public/` segment out of the FIRST-PARTY payment hand-off originals this comment had
     * been routing here all along — `plans/Braintreepayment` (5) and `plans/request` (7), the seven
     * `payment/*` gateway documents (17), and `DPO/pay` (2): 31 occurrences across 10 files, each
     * `asset('public/...')` → `asset('...')`, and every corrected path verified to resolve to a real
     * file under `public/` (the whole point — the docroot IS `public/`, so the doubled form 404s).
     * `109 - 31 = 78`, `23 - 10 = 13`. The count went DOWN, so the surplus is deleted from the two
     * constants here exactly as this test's own message directs.
     *
     * What REMAINS declared, and why it is not GAP-762's to sweep: the 29 in the eight
     * `vendor/.../payment/` HOST OVERRIDES (they are verbatim copies whose equality with their
     * module view is asserted by `PaymentDocumentModeTest`, so editing a path inside one turns a
     * one-attribute fork into a divergent copy — the occurrences are the module's), and the
     * storefront surfaces `front_end/` (5), `marketplace/` (25) and `layouts/theme_layout` (19),
     * which are Phase 03 and a different change. The prefixes stay in OUT_OF_SCOPE_PREFIXES so the
     * now-zero payment originals and the still-declared surfaces remain accounted for, and the
     * aggregate count below reddens CI if any of them grows.
     */
    private const OUT_OF_SCOPE_OCCURRENCES = 78;
    private const OUT_OF_SCOPE_FILES = 13;

    private static function isOutOfScope(string $rel): bool
    {
        foreach (self::OUT_OF_SCOPE_PREFIXES as $prefix) {
            if (str_starts_with($rel, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** @return array{0: array<string>, 1: array<string, int>} in-scope offenders, out-of-scope counts */
    private static function scan(): array
    {
        $offenders = [];
        $outOfScope = [];

        foreach (self::sources() as $file) {
            $rel = str_replace(self::root() . '/', '', $file);
            $code = self::strip((string) file_get_contents($file));

            foreach (explode("\n", $code) as $n => $line) {
                if (! preg_match("#(/public/assets/|asset\\(\\s*['\"]public/)#", $line)) {
                    continue;
                }
                if (self::isOutOfScope($rel)) {
                    $outOfScope[$rel] = ($outOfScope[$rel] ?? 0) + 1;
                    continue;
                }
                $offenders[] = $rel . ':' . ($n + 1) . '  ' . trim(substr($line, 0, 110));
            }
        }

        return [$offenders, $outOfScope];
    }

    public function test_no_merchant_admin_source_doubles_the_public_segment_in_an_asset_url(): void
    {
        [$offenders] = self::scan();

        $this->assertSame([], $offenders, "A url that doubles the `public/` segment 404s; the docroot already IS public/.\n"
            . implode("\n", $offenders));
    }

    public function test_the_out_of_scope_occurrences_are_declared_and_do_not_grow(): void
    {
        [, $outOfScope] = self::scan();

        $total = array_sum($outOfScope);
        $report = '';
        arsort($outOfScope);
        foreach ($outOfScope as $rel => $n) {
            $report .= sprintf("\n  %3d  %s", $n, $rel);
        }

        $this->assertSame(self::OUT_OF_SCOPE_FILES, count($outOfScope), 'files carrying the defect changed:' . $report);
        $this->assertSame(self::OUT_OF_SCOPE_OCCURRENCES, $total,
            'The declared out-of-scope count moved. If it went DOWN, delete the surplus from the two'
            . ' constants above. If it went UP, a new 404 was introduced.' . $report);
    }

    /**
     * ANTI-VACUITY. The assertion above also passes if somebody deletes the icon argument, or
     * renames the files out from under it. These two pin the thing the repair must keep working.
     */
    public function test_the_toast_icons_exist_at_the_corrected_path(): void
    {
        foreach (['ok-48.png', 'high_priority-48.png'] as $icon) {
            $this->assertFileExists(
                self::root() . '/public/assets/images/notification/' . $icon,
                'The toast still asks for this file, so it has to be here.'
            );
        }
    }

    public function test_the_admin_toast_still_passes_an_icon_url(): void
    {
        $js = (string) file_get_contents(self::root() . '/public/js/custom.js');
        $js = self::strip($js);

        $this->assertStringContainsString("site_url + '/assets/images/notification/ok-48.png'", $js);
        $this->assertStringContainsString("site_url + '/assets/images/notification/high_priority-48.png'", $js);
    }

    public function test_the_comment_strip_removes_the_documented_occurrences(): void
    {
        // Both files really do carry the string, inside `{{-- --}}`, as the record of the first two
        // repairs. If the strip ever stops working these turn into false offenders.
        foreach ([
            'resources/views/layouts/app.blade.php',
            'resources/views/partision/footerlink.blade.php',
        ] as $rel) {
            $raw = (string) file_get_contents(self::root() . '/' . $rel);
            $this->assertStringContainsString('/public/assets/', $raw, "$rel should still document the defect");
            $this->assertStringNotContainsString('/public/assets/', self::strip($raw), "the strip should remove $rel's comment");
        }
    }
}
