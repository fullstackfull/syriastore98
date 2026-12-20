<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `P06-06` — THE OFF-ORIGIN ASSET SURFACE, CLASSIFIED, AND A NEW HOST CANNOT ARRIVE UNCLASSIFIED.
 * =================================================================================================
 *
 * `PHASE-06-SUPER-ADMIN-UX.md` §17 measured 366–367 off-origin requests per browser pass and
 * concluded the operator admin "is not self-contained". True, and it reads as one actionable
 * repair. It is not: censused from source, the references split into three groups that want three
 * different decisions, and the worklist's §4.9 records them. **This file exists because those group
 * counts are now load-bearing for an owner-level asset-policy decision, and an unratcheted figure
 * that a decision rests on is the exact shape `CLAUDE.md` records as having cost a real
 * disposition.**
 *
 * IT RE-DERIVES RATHER THAN PINS. The counts are computed from the tree on every run and compared
 * against the classification below, so the assertion is not "the number is still 37" — it is "every
 * off-origin host a first-party view references is one somebody has classified". A new CDN added to
 * the shared chrome fails this test, which is the point: the policy question is *which* hosts the
 * admin depends on, and that question cannot be kept current by a number.
 *
 * THE THREE GROUPS, and why the distinction is the finding rather than the total:
 *
 *   * `CANNOT_BE_LOCAL` — the payment SDKs. Serving these from our own origin breaks them (they
 *     tokenise against the provider) and generally breaches the providers' terms. No amount of
 *     asset work removes them, so they are not part of the "self-contained" question at all.
 *   * `POLICY_DECISION` — the library and font CDNs. Vendoring them is a real reliability and
 *     privacy improvement AND an asset-pipeline change to the shared chrome **every merchant**
 *     sees, which is the same scope boundary that reserves `D-25` from a Phase 06 slice. Measured,
 *     not repaired, and handed to the owner.
 *   * `MARKETING` — the vendor's own site and the stock Laravel welcome view's ecosystem links.
 *     Links and a logo, arguably intended.
 *
 * AND THE ONE GENUINELY INDEFENSIBLE INSTANCE IS GONE, so this file asserts its absence as a class
 * rather than as a file: **no first-party view may reference a vendor DEMO host.**
 * `theme_customize/order.blade.php` loaded jquery-ui from `demo.workdo.io` — a third party serving
 * executable JavaScript into an authenticated merchant's admin page on every view of that screen —
 * and Phase 03 M4-9 replaced it with the copy already shipping at `public/js/jquery-ui.min.js`. A
 * host-keyed census would report it live even now, because the comment recording the old behaviour
 * still names the host; comments are stripped here for exactly that reason.
 */
final class OffOriginAssetHostCensusTest extends TestCase
{
    /** Serving these from our own origin breaks them; they are not part of the question. */
    private const CANNOT_BE_LOCAL = [
        'js.stripe.com',
        'checkout.razorpay.com',
        'js.paystack.co',
        'checkout.paystack.com',
        'js.braintreegateway.com',
        'api.ravepay.co',
        'api.paymentwall.com',
        'app.midtrans.com',
        'app.sandbox.midtrans.com',
        'secure.networkmerchants.com',
        'www.paytr.com',
        'khalti.s3.ap-south-1.amazonaws.com',
        's3.ap-southeast-1.wasabisys.com',
        'api.whatsapp.com',
    ];

    /** An owner-level asset-policy decision on chrome every merchant sees. */
    private const POLICY_DECISION = [
        'fonts.googleapis.com',
        'fonts.bunny.net',
        'cdnjs.cloudflare.com',
        'cdn.jsdelivr.net',
        'code.jquery.com',
        'ajax.googleapis.com',
        'unpkg.com',
        'www.googletagmanager.com',
        'www.google.com',
        'maps.google.com',
        'www.youtube.com',
        'www.facebook.com',
        'phppot.com',
    ];

    /** Links and logos. */
    private const MARKETING = [
        'workdo.io',
        'laravel.com',
        'laracasts.com',
        'laravel-news.com',
        'forge.laravel.com',
        'vapor.laravel.com',
        'nova.laravel.com',
        'envoyer.io',
        'github.com',
    ];

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /** @return list<string> */
    private function bladeViews(): array
    {
        $root = $this->root() . '/resources/views';
        $found = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root)) as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.blade.php')) {
                $found[] = $file->getPathname();
            }
        }

        return $found;
    }

    /**
     * host => [references, [files]], over comment-stripped first-party Blade.
     *
     * @return array<string, array{0: int, 1: list<string>}>
     */
    private function census(): array
    {
        $hosts = [];

        foreach ($this->bladeViews() as $path) {
            $source = (string) preg_replace(
                '/\{\{--.*?--\}\}/s', '', (string) file_get_contents($path),
            );

            preg_match_all('~(?:src|href)\s*=\s*["\']https?://([^/"\'?]+)~i', $source, $found);

            foreach ($found[1] as $host) {
                $host = strtolower($host);
                $hosts[$host] ??= [0, []];
                $hosts[$host][0]++;
                $hosts[$host][1][$path] = true;
            }
        }

        foreach ($hosts as $host => [$n, $files]) {
            $hosts[$host] = [$n, array_keys($files)];
        }

        return $hosts;
    }

    #[Test]
    public function test_the_census_sees_a_real_population(): void
    {
        /* A FLOOR on the views and a non-empty host set: an empty glob or a regex that matches
           nothing reports perfect classification. 683 views measured 2026-12-06. */
        $this->assertGreaterThan(600, count($this->bladeViews()),
            'the Blade view census found almost nothing, so the classification below is vacuous');

        $this->assertGreaterThan(20, count($this->census()),
            'the off-origin host census found almost nothing. The admin really does reach '
            . 'off-origin on every page; if this is empty the regex has stopped matching.');
    }

    #[Test]
    public function test_every_off_origin_host_has_been_classified(): void
    {
        $classified = array_merge(self::CANNOT_BE_LOCAL, self::POLICY_DECISION, self::MARKETING);

        $unclassified = array_diff(array_keys($this->census()), $classified);

        $this->assertSame([], array_values($unclassified), sprintf(
            "a first-party Blade view references an off-origin host nobody has classified: %s.\n\n"
            . "This is not a failure of the product. It is the question `PHASE-06-SUPER-ADMIN-UX.md` "
            . "§17 raised — which hosts the admin depends on — arriving as a change rather than as "
            . "an audit. Put the host in one of the three constants with the reason:\n"
            . "  CANNOT_BE_LOCAL  a payment SDK or similar that breaks when self-hosted\n"
            . "  POLICY_DECISION  a library or font CDN; an owner-level decision on shared chrome\n"
            . "  MARKETING        a link or a logo\n"
            . "If it is a vendor DEMO host, do not classify it — replace it with a local asset, as "
            . "Phase 03 M4-9 did for jquery-ui.",
            implode(', ', $unclassified),
        ));
    }

    #[Test]
    public function test_no_view_references_a_vendor_demo_host(): void
    {
        $offenders = [];

        foreach ($this->census() as $host => [$n, $files]) {
            if (str_contains($host, 'demo')) {
                $offenders[$host] = $files;
            }
        }

        $this->assertSame([], $offenders, sprintf(
            'a first-party view references a vendor demo host: %s. A demo site is a third party '
            . 'serving executable JavaScript or styling into an authenticated admin page, and it '
            . 'can change or vanish without notice. Ship the asset locally — '
            . '`theme_customize/order.blade.php` is the worked example.',
            implode(', ', array_keys($offenders)),
        ));
    }

    #[Test]
    public function test_the_group_totals_the_worklist_quotes_are_still_the_measured_ones(): void
    {
        $census = $this->census();

        $total = function (array $group) use ($census): int {
            $n = 0;

            foreach ($group as $host) {
                $n += $census[$host][0] ?? 0;
            }

            return $n;
        };

        /* THE TWO FIGURES AN OWNER DECISION RESTS ON. `PHASE-2.5-REMAINING-AREAS-WORKLIST.md` §4.9
           quotes 37 and 54; this is what makes those safe to quote. They are asserted as FLOORS,
           not equalities, deliberately: a new payment gateway or a new CDN reference raises them and
           that is not a regression — it is caught by the classification case above, which is the
           assertion that actually matters. What a floor catches is the opposite and more dangerous
           reading: that the surface SHRANK and the worklist still claims it is large, which would
           let the policy decision be dismissed as already solved. */
        $this->assertGreaterThanOrEqual(37, $total(self::CANNOT_BE_LOCAL), sprintf(
            'the payment-SDK references have dropped to %d, below the 37 the worklist quotes. If '
            . 'gateways were genuinely removed, re-derive §4.9 rather than lowering this — the '
            . 'figure is load-bearing for an owner decision on asset policy.',
            $total(self::CANNOT_BE_LOCAL),
        ));

        $this->assertGreaterThanOrEqual(54, $total(self::POLICY_DECISION), sprintf(
            'the library- and font-CDN references have dropped to %d, below the 54 the worklist '
            . 'quotes. If some were vendored, say so in §4.9 and re-derive both figures: a '
            . 'partially-vendored chrome is a different decision from an un-vendored one.',
            $total(self::POLICY_DECISION),
        ));
    }

    /**
     * The off-origin executable/style assets in the SHARED CHROME carry Subresource Integrity.
     * =============================================================================================
     *
     * §9 of the final engineering report recorded *"unpinned third-party assets with no SRI in
     * `layouts/app.blade.php` and `partision/footerlink.blade.php`"* as a supply-chain exposure:
     * a CDN that is compromised, or that silently reships a different build at the same URL, serves
     * executable JavaScript or styling into an authenticated admin page. SRI pins the exact bytes —
     * the browser refuses a file whose hash does not match — and `crossorigin` is what makes the
     * integrity check run on a cross-origin fetch at all.
     *
     * THIS IS A BOUNDED GUARD, NOT A CLAIM THAT THE WHOLE CHROME HAS SRI. Vendoring or hashing every
     * off-origin reference across 683 views is the owner-level `POLICY_DECISION` the census above
     * measures and does not repair. What this asserts is only that the three assets that WERE pinned
     * stay pinned: a regression that dropped the `integrity` attribute would reopen the exposure
     * silently, and the leaflet URL in particular was UNVERSIONED (`unpkg.com/leaflet/dist`), so SRI
     * there was impossible until it was pinned to a release.
     *
     * THE HASH ITSELF IS NOT DUPLICATED HERE. The Blade file holds the authoritative
     * `sha384-...` value; a second copy in this test would be the duplicated-figure hazard
     * `CLAUDE.md` records. This asserts the SHAPE — a well-formed `sha384-` base64 integrity plus
     * `crossorigin` — so a dropped or malformed attribute fails while a legitimate version bump
     * (new URL, new hash) stays a one-place edit in the view.
     */
    #[Test]
    public function test_the_pinned_shared_chrome_cdn_assets_carry_sri(): void
    {
        $root = $this->root();

        /* url substring => the file it must appear SRI-protected in. */
        $pinned = [
            'unpkg.com/leaflet@' => '/resources/views/layouts/app.blade.php',
            'cdnjs.cloudflare.com/ajax/libs/pickadate.js/3.5.3/picker.js'
                => '/resources/views/partision/footerlink.blade.php',
            'cdnjs.cloudflare.com/ajax/libs/pickadate.js/3.5.3/picker.date.js'
                => '/resources/views/partision/footerlink.blade.php',
        ];

        foreach ($pinned as $needle => $file) {
            $source = (string) file_get_contents($root . $file);

            /* The single tag (src or href) that loads this asset, up to its closing '>'. */
            $pattern = '~<(?:script|link)\b[^>]*(?:src|href)\s*=\s*["\'][^"\']*'
                . preg_quote($needle, '~') . '[^"\']*["\'][^>]*>~i';

            $this->assertMatchesRegularExpression($pattern, $source, sprintf(
                '%s no longer loads %s — if the asset was removed, drop it from this guard in the '
                . 'same change.', $file, $needle,
            ));

            preg_match($pattern, $source, $tag);
            $tag = $tag[0];

            $this->assertMatchesRegularExpression(
                '~integrity\s*=\s*["\']sha(?:256|384|512)-[A-Za-z0-9+/]{40,}={0,2}["\']~i',
                $tag,
                sprintf(
                    "the %s tag in %s carries no well-formed Subresource Integrity attribute.\n\n"
                    . "A third-party CDN serving executable or style content into an authenticated "
                    . "admin page must be byte-pinned. Compute the hash from the EXACTLY served "
                    . "bytes:\n"
                    . "  curl -fsSL <url> | openssl dgst -sha384 -binary | openssl base64 -A\n"
                    . "and add integrity=\"sha384-<that>\" crossorigin=\"anonymous\". A wrong hash "
                    . "makes the browser refuse the file, so it must match the real bytes.",
                    $needle, $file,
                ),
            );

            $this->assertMatchesRegularExpression(
                '~crossorigin\s*=~i',
                $tag,
                sprintf(
                    'the %s tag in %s has integrity but no crossorigin; the integrity check does '
                    . 'not run on a cross-origin fetch without it.', $needle, $file,
                ),
            );
        }
    }

    /**
     * The leaflet reference stays VERSION-PINNED. An SRI hash is only meaningful against an
     * immutable URL; `unpkg.com/leaflet/dist/leaflet.css` (no `@version`) resolves to whatever is
     * latest, so its bytes — and therefore the correct hash — can change without any edit here. The
     * fix pinned it to `@1.9.4`; a reversion to the bare path would re-break SRI silently.
     */
    #[Test]
    public function test_the_leaflet_reference_is_version_pinned(): void
    {
        $source = (string) file_get_contents(
            $this->root() . '/resources/views/layouts/app.blade.php',
        );

        $this->assertDoesNotMatchRegularExpression(
            '~unpkg\.com/leaflet/~i',
            $source,
            'layouts/app.blade.php references unpkg.com/leaflet without an @version. An SRI hash '
            . 'cannot protect an unversioned URL, whose bytes can change under it. Pin the release '
            . '(e.g. leaflet@1.9.4) and hash that.',
        );
    }
}
