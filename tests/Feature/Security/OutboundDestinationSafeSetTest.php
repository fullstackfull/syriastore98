<?php

namespace Tests\Feature\Security;

use App\Support\Delivery\DeliverySyriaEndpoint;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * `P04-P5-04` — WHERE FIRST-PARTY CODE IS ALLOWED TO SEND DATA, DECLARED AS A SAFE SET.
 * =================================================================================================
 *
 * **THE INSTRUMENT THIS REPLACES WAS A LIST OF ONE DANGEROUS SPELLING.**
 * `GatewayCallbackDestinationTest::test_no_new_third_party_callback_bin_appears_in_first_party_code()`
 * counts occurrences of the literal `webhook.site` and asserts the per-file counts equal a declared
 * map, which is empty. That is a good ratchet for the bin somebody already found, and it is blind to
 * every other destination by construction: a request bin on another domain, a tunnel, a bare IP, a
 * pastebin, an attacker's own host. `CLAUDE.md` §3 states the rule this file follows instead —
 * *"WHEN A CENSUS HUNTS FOR SOMETHING DANGEROUS, ENUMERATE THE SAFE SET INSTEAD"* — and records
 * that a dangerous-spellings list *"is always short by the one nobody thought of"*. That test is
 * KEPT, because a count per file says something this one does not (that a KNOWN bin has not come
 * back, in a file whose host set this census would otherwise merely re-declare); this one is the
 * complement, not its replacement.
 *
 * **IT FOUND ONE ON THE FIRST RUN, which is the argument for the inversion and not a coincidence.**
 * `jingle-name-buddhism.ngrok-free.dev` — a free, re-registrable `ngrok` tunnel subdomain — is the
 * hardcoded destination of two LIVE first-party calls: `PaymentService`'s parcel creation, which
 * POSTs the customer's name, phone, address and order value under the merchant's own bearer token,
 * and `DeliverySyriaController`'s parcel list, which sends that token. Neither is a comment, both
 * run on the shipped path, and the repository's own code names the provider's real host
 * (`deliverysyria.com`) in two other first-party files. It is declared below as
 * `self::EXCEPTION_TUNNEL`, recorded as `GAP-447`, and the seam that makes it configurable is
 * `config('delivery_syria.base_url')`.
 *
 * ────────────────────────────────────────────────────────────────────────────────────────────────
 * **BOTH AXES ARE INVERTED, because inverting only the first is the mistake `CLAUDE.md` §3 records
 * costing a figure in an owner-facing report.** What counts as SAFE is this list; and how a
 * destination is RECOGNISED is *structural* — a URL scheme followed by whatever characters a host
 * may contain — not a list of host spellings. A host nobody thought of still matches the
 * recogniser, which is the whole point; `test_the_recogniser_sees_every_shape_a_destination_can_take`
 * drives five shapes plus three controls through the same code path this census uses.
 *
 * **COMMENTS ARE STRIPPED, and the premise is asserted in BOTH directions.** `webhook.site` appears
 * eleven times in `app/` — every one of them inside a docblock explaining that the bin was removed —
 * and `169.254.169.254`, the cloud metadata endpoint, appears only in prose about SSRF defence. A
 * census that read comments would declare both as live destinations and would be *satisfied by a
 * sentence describing the defect it exists to catch*. `CLAUDE.md` records that trap firing eight
 * times, four of them in one day.
 *
 * **WHAT A CATEGORY IS FOR.** Ninety-three distinct hosts with ninety-three bespoke sentences would
 * not be read. Each host is declared with a CATEGORY, and each category carries one rationale in
 * `CATEGORY_RATIONALE`. The safety property is unchanged — a host absent from the map fails this
 * test, whatever it is — and what a reviewer has to do when that happens is bounded: decide which
 * of the seven kinds of destination it is, and if it is none of them, refuse it.
 */
class OutboundDestinationSafeSetTest extends TestCase
{
    use \Tests\Support\StripsSourceComments;

    /**
     * The one declared EXCEPTION: a destination that is in the code and should not be.
     *
     * Not a category. A category says "this kind of destination is legitimate"; this says "this
     * specific one is a recorded defect", and it is spelled out here so that removing it from the
     * code reddens this test and forces the declaration to be deleted with it.
     */
    private const EXCEPTION_TUNNEL = 'DEFECT, GAP-447: a free re-registrable ngrok tunnel, the live '
        . 'destination of two first-party calls carrying customer PII and the merchant bearer token';

    /** A provider's own documented endpoint, reached outbound with a credential the merchant holds. */
    private const PROVIDER_API = 'provider-api';

    /** A host this platform owns or operates. */
    private const PLATFORM_OWN = 'platform-own';

    /** A third-party script or pixel URL emitted into a PAGE, not called from PHP. */
    private const PAGE_SCRIPT = 'page-script';

    /** A standards URL used as an XML namespace or identifier and never fetched. */
    private const STANDARDS = 'standards-identifier';

    /** A placeholder in sample or documentation data: no request is made to it. */
    private const PLACEHOLDER = 'placeholder';

    /** A vendored SDK's own copy under `app/`, carrying that SDK's endpoints. */
    private const VENDORED_SDK = 'vendored-sdk-copy';

    /** A third-party lookup that sends a visitor's IP address. Privacy-relevant; see the rationale. */
    private const IP_LOOKUP = 'ip-lookup';

    private const CATEGORY_RATIONALE = [
        self::PROVIDER_API => 'A payment, courier or messaging provider this product integrates. The '
            . 'host is the provider\'s own documented endpoint and the data sent is the transaction '
            . 'the merchant chose to send it. Adding one is a product decision, which is exactly why '
            . 'it must appear in a diff of this file.',
        self::PLATFORM_OWN => 'A host this platform owns or operates (Store Syria itself, or '
            . 'the Lynomia services it runs), so the disclosure does not leave the platform. '
            . 'Still declared, because "ours" is a claim about who operates a host and a '
            . 'reader cannot check it from the hostname alone.',
        self::PAGE_SCRIPT => 'A script or pixel URL written into a rendered page. PHP makes no '
            . 'request to it; the visitor\'s browser does, if the merchant enabled that integration. '
            . 'Still a disclosure to a third party, and still a product decision.',
        self::STANDARDS => 'An XML namespace, schema identifier or licence URL. It is an identifier, '
            . 'not an address: nothing fetches it. A namespace that CHANGED would be a correctness '
            . 'bug, not an egress one.',
        self::PLACEHOLDER => 'A placeholder inside sample data, a seeded demo row or an error '
            . 'message. No request is made to it. If one ever is, it stops being this category.',
        self::VENDORED_SDK => 'A vendored SDK copied under `app/` rather than into `vendor/`. Its '
            . 'endpoints are the SDK\'s, and this repository does not edit them; they are declared '
            . 'so that a NEW host appearing in such a copy is still visible here.',
        self::IP_LOOKUP => 'A third-party geolocation lookup that sends a visitor\'s IP address. '
            . 'Declared rather than hidden: it is a disclosure of personal data to a party the '
            . 'visitor did not choose, on a path nobody audits. `SettingController`\'s one also '
            . '`unserialize()`s a plaintext HTTP response, which `P1-SEC-77` records.',
        self::EXCEPTION_TUNNEL => 'NOT A LEGITIMATE DESTINATION. Declared so the census passes while '
            . 'the defect is recorded and fixed, never so it can be forgotten: `GAP-447`.',
    ];

    /**
     * THE SAFE SET. A host that is not here fails this test, whatever it is.
     *
     * Sandbox and staging hosts are declared beside their production siblings on purpose: a
     * sandbox endpoint is a provider endpoint, and omitting them would mean half the map is
     * "unexpected" every time a provider is exercised in test mode.
     */
    private const DECLARED_DESTINATIONS = [
        /* The scheme followed immediately by an expression: the dynamic shape, measured separately
           by test_a_dynamic_destination_is_declared_with_the_file_that_builds_it. */
        '' => self::PLACEHOLDER,
        '%s' => self::PLACEHOLDER,

        'a.quora.com' => self::PAGE_SCRIPT,
        'accounts.google.com' => self::PROVIDER_API,
        'analytics.tiktok.com' => self::PAGE_SCRIPT,
        'api-checkout.cinetpay.com' => self::PROVIDER_API,
        'api-preprod.phonepe.com' => self::PROVIDER_API,
        'api-sandbox.coingate.com' => self::PROVIDER_API,
        'api.coingate.com' => self::PROVIDER_API,
        'api.iyzipay.com' => self::PROVIDER_API,
        'api.mercadopago.com' => self::PROVIDER_API,
        'api.ozow.com' => self::PROVIDER_API,
        'api.paystack.co' => self::PROVIDER_API,
        'api.phonepe.com' => self::PROVIDER_API,
        'api.ravepay.co' => self::PROVIDER_API,
        'api.razorpay.com' => self::PROVIDER_API,
        'api.tap.company' => self::PROVIDER_API,
        'api.telegram.org' => self::PROVIDER_API,
        'api.whatsapp.com' => self::PROVIDER_API,
        'api.xendit.co' => self::VENDORED_SDK,
        'api.zid.sa' => self::PROVIDER_API,
        'apitest.cybersource.com' => self::PROVIDER_API,
        'app.senangpay.my' => self::PROVIDER_API,
        'appleid.apple.com' => self::PROVIDER_API,
        'bat.bing.com' => self::PAGE_SCRIPT,
        'chat.lynomia.com' => self::PLATFORM_OWN,
        'connect.facebook.net' => self::PAGE_SCRIPT,
        'ct.pinterest.com' => self::PAGE_SCRIPT,
        'dashboard.easebuzz.in' => self::VENDORED_SDK,
        'dc.ads.linkedin.com' => self::PAGE_SCRIPT,
        'deliverysyria.com' => self::PROVIDER_API,
        'devpay.easebuzz.in' => self::VENDORED_SDK,
        'ecom-demo.workdo.io' => self::PROVIDER_API,
        'egate-t.paymera.cc' => self::PROVIDER_API,
        'fcm.googleapis.com' => self::PROVIDER_API,
        'graph.facebook.com' => self::PROVIDER_API,
        'ip-api.com' => self::IP_LOOKUP,
        'ipinfo.io' => self::IP_LOOKUP,
        'jingle-name-buddhism.ngrok-free.dev' => self::EXCEPTION_TUNNEL,
        'khalti.com' => self::PROVIDER_API,
        'localhost' => self::VENDORED_SDK,
        'lynomia.com' => self::PLATFORM_OWN,
        'merchant.deliverysyria.com' => self::PROVIDER_API,
        'nepalste.com.np' => self::PROVIDER_API,
        'oauth.zid.sa' => self::PROVIDER_API,
        'otp.lynomia.com' => self::PLATFORM_OWN,
        'pay.easebuzz.in' => self::VENDORED_SDK,
        'q.quora.com' => self::PAGE_SCRIPT,
        's.pinimg.com' => self::PAGE_SCRIPT,
        's3.' => self::PROVIDER_API,
        'sandbox-api.iyzipay.com' => self::PROVIDER_API,
        'sandbox.aamarpay.com' => self::PROVIDER_API,
        'sandbox.payhere.lk' => self::PROVIDER_API,
        'sandbox.senangpay.my' => self::PROVIDER_API,
        'sandbox.sslcommerz.com' => self::PROVIDER_API,
        'sc-static.net' => self::PAGE_SCRIPT,
        'schema.org' => self::STANDARDS,
        'secure-egypt.paytabs.com' => self::PROVIDER_API,
        'secure-global.paytabs.com' => self::PROVIDER_API,
        'secure-jordan.paytabs.com' => self::PROVIDER_API,
        'secure-oman.paytabs.com' => self::PROVIDER_API,
        'secure.3gdirectpay.com' => self::PROVIDER_API,
        'secure.networkmerchants.com' => self::PROVIDER_API,
        'secure.paytabs.com' => self::PROVIDER_API,
        'secure.paytabs.sa' => self::PROVIDER_API,
        'secure.payu.in' => self::PROVIDER_API,
        'securepay.sslcommerz.com' => self::PROVIDER_API,
        'snap.licdn.com' => self::PAGE_SCRIPT,
        'sspay.my' => self::PROVIDER_API,
        'staging.ptranz.com' => self::PROVIDER_API,
        'stagingapi.ozow.com' => self::PROVIDER_API,
        'static.ads-twitter.com' => self::PAGE_SCRIPT,
        'storesyria.com' => self::PLATFORM_OWN,
        'test.payu.in' => self::PROVIDER_API,
        'testdashboard.easebuzz.in' => self::VENDORED_SDK,
        'testpay.easebuzz.in' => self::VENDORED_SDK,
        'toyyibpay.com' => self::PROVIDER_API,
        'twitter.com' => self::PLACEHOLDER,
        'workdo.io' => self::PLACEHOLDER,
        'www.domain.com' => self::PLACEHOLDER,
        'www.facebook.com' => self::PLACEHOLDER,
        'www.google.com' => self::PROVIDER_API,
        'www.googleapis.com' => self::PROVIDER_API,
        'www.googletagmanager.com' => self::PAGE_SCRIPT,
        'www.instagram.com' => self::PLACEHOLDER,
        'www.paiementpro.net' => self::PROVIDER_API,
        'www.payhere.lk' => self::PROVIDER_API,
        'www.paytr.com' => self::PROVIDER_API,
        'www.sitemaps.org' => self::STANDARDS,
        'www.w3.org' => self::STANDARDS,
        'www.youtube.com' => self::PLACEHOLDER,
        'xendit.github.io' => self::VENDORED_SDK,
        'yourdomain.com' => self::PLACEHOLDER,
    ];

    /**
     * Files that build a destination from an expression rather than from a literal host.
     *
     * The dangerous half of the dynamic shape is a host that comes from REQUEST INPUT, and the
     * census cannot tell that from the literal alone -- so the file is declared with where its
     * host comes from, and a NEW file joining this set has to say the same. `SafeRemoteFetch` and
     * `ImportStoreUrl` exist precisely because that question has already bitten here (SSRF).
     */
    private const DECLARED_DYNAMIC_DESTINATIONS = [
        'app/Http/Controllers/AppSettingController.php' => 'the store\'s own configured domain',
        'app/Http/Controllers/Api/DashboardController.php' => 'the store\'s own configured domain',
        'app/Http/Controllers/HomeController.php' => 'the store\'s own configured domain',
        'app/Http/Controllers/OrderController.php' => 'the store\'s own configured domain',
        'app/Http/Controllers/StoreController.php' => 'the store\'s own configured domain',
        'app/Models/Utility.php' => 'the configured storage endpoint and the store domain',
        'app/Services/ImportStoreUrl.php' => 'MERCHANT INPUT, which is the whole subject of that '
            . 'service: it normalises and refuses a hostile store URL (SSRF, P1-SEC-77)',
        'app/Services/PaytmTransactionVerifier.php' => 'the provider host chosen by a settings flag',
        'app/Services/ShopifyAdminApi.php' => 'the merchant\'s own Shopify shop domain',
        'app/Services/WebuzoDomainService.php' => 'the panel host from configuration',
        'app/Services/HostClaims.php' => 'the application\'s own host, for comparison',
        'app/Helper/helper.php' => 'the store domain and the configured asset host',
        'app/Support/Docs/DocumentationVideo.php' => 'NOT a built outbound destination at all: the '
            . 'match is the `str_starts_with(strtolower($value), \'https://\')` SCHEME GUARD in '
            . 'url(), which validates an operator-authored documentation-walkthrough reference and '
            . 'returns it to be rendered as a LINK. Nothing in this class makes a request -- a video '
            . 'is a declared reference, never an embed (see the class docblock, point 2), so there '
            . 'is no host, from configuration, a record or request input, for SSRF to reach',
    ];

    /** Hosts that appear ONLY in prose, asserted so the comment-stripping premise cannot rot. */
    private const COMMENT_ONLY_HOSTS = [
        'webhook.site' => 'the removed public bin: every occurrence is a docblock saying it is gone',
        '169.254.169.254' => 'the cloud metadata endpoint, named in prose about SSRF defence',
    ];

    /**
     * Every `.php` file under `app/`, which is where first-party PHP lives.
     *
     * `packages/workdo/` is deliberately out of scope: it is vendored, this project must not edit
     * it, and `GatewayCallbackDestinationTest` already records the three vendored copies of the
     * removed bin as not-asserted for that reason. The page-script set lives in
     * `app/Helper/helper.php`, which this walk reaches like any other file under `app/` -- a first
     * draft of this method appended a bare `helper.php`, which is not where it is.
     *
     * @return string[] relative paths
     */
    private function firstPartyPhpFiles(): array
    {
        $root = base_path();
        $files = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root . '/app', \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = ltrim(str_replace($root, '', $file->getPathname()), '/');
            }
        }

        sort($files);

        return $files;
    }

    /**
     * THE RECOGNISER. A scheme, then the characters a host may contain — structural, so a host
     * nobody has thought of still matches.
     *
     * @return string[] lower-cased hosts, in order of appearance
     */
    private function destinationsIn(string $code): array
    {
        preg_match_all('~https?://([A-Za-z0-9._%+-]*)~', $code, $matches);

        return array_map('strtolower', $matches[1]);
    }

    public function test_every_absolute_destination_in_first_party_code_is_declared(): void
    {
        $found = [];

        foreach ($this->firstPartyPhpFiles() as $relativePath) {
            foreach ($this->destinationsIn($this->sourceWithoutComments($relativePath)) as $host) {
                $found[$host][$relativePath] = true;
            }
        }

        $measured = array_keys($found);
        sort($measured);

        $declared = array_keys(self::DECLARED_DESTINATIONS);
        sort($declared);

        $undeclared = array_values(array_diff($measured, $declared));

        $this->assertSame([], $undeclared, sprintf(
            "first-party code names %d destination(s) that are not in the declared safe set:\n  %s\n\n"
            . "This test enumerates the SAFE set on purpose (CLAUDE.md §3): a list of dangerous "
            . "spellings is always short by the one nobody thought of, and the instrument this "
            . "complements -- a count of the literal `webhook.site` -- was exactly such a list.\n"
            . "DO NOT add a host here to make this pass. Decide what it is: a provider endpoint the "
            . "product integrates, a host this platform owns, a page script, a standards "
            . "identifier, a placeholder, a vendored SDK's own, or NONE OF THOSE -- in which case "
            . "the destination is the defect and this test has done its job.\n"
            . "Found in: %s",
            count($undeclared),
            implode("\n  ", $undeclared),
            json_encode(array_map(
                static fn (string $host): array => array_keys($found[$host]),
                $undeclared
            ))
        ));

        $vanished = array_values(array_diff($declared, $measured));

        $this->assertSame([], $vanished, sprintf(
            "these destinations are declared and are no longer in the code: %s\n"
            . 'Good news, and it wants this list shortened rather than left to rot -- a declared '
            . 'host that is gone is an entry nobody can check, and an EXCEPTION entry that is gone '
            . 'is a defect that has been FIXED and must stop being declared as present.',
            implode(', ', $vanished)
        ));
    }

    public function test_the_only_destination_declared_as_a_defect_is_the_one_recorded_as_a_gap(): void
    {
        $exceptions = array_keys(array_filter(
            self::DECLARED_DESTINATIONS,
            static fn (string $category): bool => $category === self::EXCEPTION_TUNNEL
        ));

        $this->assertSame(
            ['jingle-name-buddhism.ngrok-free.dev'],
            $exceptions,
            'the set of destinations declared as DEFECTS has changed. A new one needs a register '
            . 'row of its own before it is declared here, and a removed one means the fix landed '
            . 'and the declaration goes with it.'
        );

        /* The seam that makes the fix a configuration change rather than a code change, asserted
           BEHAVIOURALLY and beside the exception so the two cannot drift apart. `url()` only
           builds a string -- nothing here makes an outbound request, which matters in a container
           that has live egress. */
        $this->assertTrue(
            config()->has('delivery_syria.base_url'),
            'config/delivery_syria.php supplies the base URL that replaces the hardcoded tunnel; '
            . 'without the key the two call sites have nowhere to read a destination from. The key '
            . 'exists with a NULL value until an operator sets DELIVERY_SYRIA_BASE_URL -- which is '
            . 'why this asserts the key and not a value.'
        );

        config(['delivery_syria.base_url' => 'https://courier.example/']);

        $this->assertSame(
            'https://courier.example/api/parcel/list-with-security',
            DeliverySyriaEndpoint::url('/api/parcel/list-with-security'),
            'a configured base must win over the fallback, and its trailing slash must not produce '
            . 'a double slash -- otherwise an operator who sets the variable has not actually moved '
            . 'the destination.'
        );

        Log::spy();

        config(['delivery_syria.base_url' => null]);

        $this->assertSame(
            DeliverySyriaEndpoint::TUNNEL_FALLBACK . '/api/parcel/create-with-security',
            DeliverySyriaEndpoint::url('/api/parcel/create-with-security'),
            'with nothing configured the destination is unchanged from what shipped -- deliberately, '
            . 'because repointing it would mean guessing the courier\'s API base for two paths this '
            . 'repository has only ever seen served by the tunnel.'
        );

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(static function (string $message, array $context): bool {
                return $message === 'Delivery Syria parcel request is going to the hardcoded tunnel'
                    && ($context['destination_host'] ?? null) === 'jingle-name-buddhism.ngrok-free.dev'
                    && ($context['gap'] ?? null) === 'GAP-447';
            });
    }

    public function test_every_declared_destination_carries_a_category_with_a_rationale(): void
    {
        foreach (self::DECLARED_DESTINATIONS as $host => $category) {
            $this->assertArrayHasKey(
                $category,
                self::CATEGORY_RATIONALE,
                "the destination [{$host}] is declared with a category that has no rationale. A "
                . 'category without one is a label, and a label is what this test replaced.'
            );
            $this->assertGreaterThan(
                80,
                strlen(self::CATEGORY_RATIONALE[$category]),
                "the rationale for [{$category}] is too short to say why that kind of destination "
                . 'is legitimate.'
            );
        }

        $used = array_unique(array_values(self::DECLARED_DESTINATIONS));
        $unused = array_values(array_diff(array_keys(self::CATEGORY_RATIONALE), $used));

        $this->assertSame([], $unused, 'these categories have a rationale and no members: '
            . implode(', ', $unused) . ' -- a category nothing uses is a category nobody checked.');
    }

    /**
     * THE PREMISE, IN BOTH DIRECTIONS. Eight times in this repository a census has been satisfied
     * -- or broken -- by prose about the thing it measures.
     */
    public function test_the_census_reads_code_and_not_the_prose_about_it(): void
    {
        $measuredHosts = [];
        $rawHosts = [];

        foreach ($this->firstPartyPhpFiles() as $relativePath) {
            foreach ($this->destinationsIn($this->sourceWithoutComments($relativePath)) as $host) {
                $measuredHosts[$host] = true;
            }

            $raw = (string) file_get_contents(base_path($relativePath));

            foreach ($this->destinationsIn($raw) as $host) {
                $rawHosts[$host] = true;
            }
        }

        foreach (self::COMMENT_ONLY_HOSTS as $host => $why) {
            $this->assertArrayHasKey(
                $host,
                $rawHosts,
                "[{$host}] is no longer anywhere in first-party files, so it can no longer show "
                . "that this census ignores comments ({$why}). Replace it with a host that is."
            );
            $this->assertArrayNotHasKey(
                $host,
                $measuredHosts,
                "[{$host}] survived comment-stripping, so it is in CODE. Either the stripper "
                . "stopped working -- in which case every assertion in this file is now reading "
                . "prose -- or a real destination was added: {$why}."
            );
        }
    }

    public function test_a_dynamic_destination_is_declared_with_the_file_that_builds_it(): void
    {
        $dynamic = [];

        foreach ($this->firstPartyPhpFiles() as $relativePath) {
            $code = $this->sourceWithoutComments($relativePath);

            /* A scheme with NO host characters after it: the next thing is an expression --
               an interpolation, a concatenation, a sprintf placeholder or a closing quote. */
            if (preg_match('~https?://(?![A-Za-z0-9._%+-])~', $code) === 1) {
                $dynamic[$relativePath] = true;
            }
        }

        $measured = array_keys($dynamic);
        sort($measured);

        $declared = array_keys(self::DECLARED_DYNAMIC_DESTINATIONS);
        sort($declared);

        $this->assertSame($declared, $measured, sprintf(
            "the set of first-party files that BUILD a destination rather than naming one has "
            . "changed.\nA built destination is the one the host census cannot judge: the host may "
            . "come from configuration, from the store's own record, or from REQUEST INPUT -- and "
            . "only the third is server-side request forgery.\nDeclare the new file with where its "
            . "host comes from, in those words.\nmeasured: %s\ndeclared: %s",
            implode(', ', array_diff($measured, $declared)),
            implode(', ', array_diff($declared, $measured))
        ));

        foreach (self::DECLARED_DYNAMIC_DESTINATIONS as $file => $provenance) {
            $this->assertGreaterThan(
                12,
                strlen($provenance),
                "[{$file}] is declared as building a destination without saying where its host "
                . 'comes from, which is the only thing this declaration is for.'
            );
        }
    }

    /**
     * THE RECOGNISER ITSELF, ON A FIXTURE CARRYING EVERY SHAPE -- including three that must NOT
     * match.
     *
     * `CLAUDE.md` §3 records a concatenation census that reported ONE dynamic raw-SQL site where
     * there were FIFTEEN, because it was keyed on one spelling of the dangerous thing. This case
     * exists so the same cannot be said of this file: the five live shapes are driven through the
     * same method the census uses, not through a second copy of the pattern.
     */
    public function test_the_recogniser_sees_every_shape_a_destination_can_take(): void
    {
        $shapes = [
            'a plain https literal' => ['https://evil.example/collect', 'evil.example'],
            'a plain http literal' => ['http://evil.example/collect', 'evil.example'],
            'an uppercase host' => ['https://EVIL.Example/x', 'evil.example'],
            'a host built by sprintf' => ["sprintf('https://%s/collect', \$host)", '%s'],
            'a host built by concatenation' => ["'https://' . \$host . '/collect'", ''],
        ];

        foreach ($shapes as $what => [$code, $expected]) {
            $this->assertContains(
                $expected,
                $this->destinationsIn($code),
                "the recogniser does not see {$what}, so a destination written that way would be "
                . 'invisible to this whole census.'
            );
        }

        foreach ([
            'a scheme-relative reference' => '//cdn.example/x.js',
            'a bare word' => 'evil.example',
            'a mailto' => 'mailto:nobody@evil.example',
        ] as $what => $code) {
            $this->assertSame(
                [],
                $this->destinationsIn($code),
                "the recogniser matches {$what}, which is not an absolute http destination -- a "
                . 'census that over-matches gets relaxed, and a relaxed census catches nothing.'
            );
        }
    }
}
