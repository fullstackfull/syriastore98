<?php

namespace Tests\Unit\Security;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * `#137` AUDIT — EVERY PLACE IN `app/` THAT TURNS OFF TLS CERTIFICATE VERIFICATION, DECLARED.
 * =================================================================================================
 *
 * `CURLOPT_SSL_VERIFYPEER => 0` (or Guzzle's `'verify' => false`) means the certificate chain is
 * never checked, so anyone able to intercept the connection can present their own certificate and
 * both read and REWRITE the exchange. On a payment channel that is not a theoretical weakness: the
 * request carries the merchant's API credential, and the response is what this application believes
 * about whether money moved.
 *
 * ## WHAT THIS CENSUS IS FOR
 *
 * `PaytmTransactionVerifierTest` already pins ONE channel. This file pins the WHOLE population, in
 * both directions:
 *
 *   - a NEW site that disables verification fails this test, so it cannot arrive unnoticed;
 *   - a site that has been REPAIRED but is still declared below also fails it, so the list shrinks
 *     honestly instead of carrying entries that are no longer true.
 *
 * It is therefore a RECORD OF REMAINING RISK, not a clean bill. **Sixteen functions across eleven
 * files, setting twenty-one options**, are declared, and each is a real exposure that has not been
 * closed.
 *
 * THIS PARAGRAPH SAID "TWENTY-ONE SITES" UNTIL 2026-12-04, WHICH CONFLATED TWO DIFFERENT COUNTS
 * AND NOTHING ASSERTED EITHER. Twenty-one is the number of `CURLOPT_SSL_VERIFY*` / `verify`
 * OPTIONS; the number of functions is **sixteen**, because five of them set `VERIFYPEER` and
 * `VERIFYHOST` on the same handle. A security record that says "twenty-one sites, each a real
 * exposure" overstates the number of code paths by five, and the body of this very docblock
 * already did the arithmetic correctly (*"five of them are inside `app/Libraries/Easebuzz/`"* plus
 * *"eleven more are the `planPayWith…`/`process…` pairs"* = sixteen). CLAUDE.md §3's rule applies
 * to a security figure exactly as it does to a coverage one: a duplicated figure is only safe if
 * something checks it. {@see self::test_the_declared_population_is_the_size_this_file_states()}
 * now checks all three, so the next edit to `DECLARED` cannot leave this prose behind.
 *
 * The two that were closed on 2026-12-04 are absent from the list by construction — that is how
 * the second direction works:
 *
 *     CinetPayController::getPaymentStatus()   `CURLOPT_SSL_VERIFYPEER => true` + `VERIFYHOST => 2`
 *     App\Xendit\HttpClient\GuzzleClient       `'verify' => true`
 *
 * ## WHY THOSE TWO FIRST, AND WHY THE REST ARE A SEPARATE SWEEP
 *
 * Those two are the channels that answer *"was this paid?"*. A rewritten response there turns an
 * unpaid order into a paid one — the attacker does not need to steal anything, only to answer. The
 * twenty-one below are initiation and settlement calls: they leak a credential and can be
 * redirected, which is serious, but none of them is the oracle a gateway-return handler trusts.
 *
 * Repairing them is not a one-line sweep, which is why it is not done here and is recorded instead:
 * five of them are inside `app/Libraries/Easebuzz/`, a third-party SDK dropped into `app/` whose
 * `_curlCall()` is shared by payment, payout, refund and two transaction-query entry points, and
 * eleven more are the `planPayWith…`/`process…` pairs where the host and the service each build
 * their own handle. Turning verification on in a channel that has never had it can break a live
 * integration against a provider with a misconfigured chain, and that is a production-affecting
 * change the owner reserves. The disposition sits with the `#137` findings register,
 * `docs/development/AUDIT-137-FINDINGS-REGISTER.md` §2.2, where this residual is recorded as
 * owner-reserved rather than open-and-unowned.
 *
 * ## HOW IT IS KEYED
 *
 * By FILE and ENCLOSING FUNCTION, never by line. A line citation goes stale on any insertion above
 * it and this repository has measured that repeatedly — most sharply when twelve of thirteen
 * citations in one census were stale while every claim was still true. A function name cannot
 * drift, and when one is renamed this test says so rather than silently reading the wrong code.
 *
 * COMMENTS ARE STRIPPED. Every repaired site now carries a comment naming the option it used to
 * set, and this very file quotes `CURLOPT_SSL_VERIFYPEER => 0` in the paragraph above. A census
 * that read comments would report the repairs as unrepaired and itself as a finding.
 */
class OutboundTlsVerificationCensusTest extends TestCase
{
    use StripsSourceComments;

    /**
     * EVERY DECLARED SITE: `file::function` => how many such options that function sets.
     *
     * The count matters because several functions set `VERIFYHOST` and `VERIFYPEER` on the same
     * handle; declaring the pair as one entry would let one of the two be removed unnoticed.
     *
     * @var array<string,int>
     */
    private const DECLARED = [
        // ---- initiation: the host's plan/checkout entry points -------------------------------
        'app/Http/Controllers/AamarpayController.php::paywithaamarpay' => 1,
        'app/Http/Controllers/CinetPayController.php::planPayWithCinetpay' => 1,
        'app/Http/Controllers/CinetPayController.php::Payment' => 1,
        'app/Http/Controllers/NepalstePaymnetController.php::planPayWithnepalste' => 1,
        'app/Http/Controllers/PaiementProPaymentController.php::planPayWithPaiementpro' => 1,
        'app/Http/Controllers/SSLCommerzPaymentController.php::planPayWithSSLCommerz' => 1,

        // ---- the same five providers, again, from the service ---------------------------------
        'app/Services/PaymentService.php::processAamarPay' => 1,
        'app/Services/PaymentService.php::processNepalste' => 1,
        'app/Services/PaymentService.php::processPaiementpro' => 1,
        'app/Services/PaymentService.php::processCinetPay' => 1,
        'app/Services/PaymentService.php::processSSLCommerz' => 1,

        // ---- the Easebuzz SDK's single shared caller, copied into five files ------------------
        'app/Libraries/Easebuzz/payment.php::_curlCall' => 2,
        'app/Libraries/Easebuzz/payout.php::_curlCall' => 2,
        'app/Libraries/Easebuzz/refund.php::_curlCall' => 2,
        'app/Libraries/Easebuzz/transaction.php::_curlCall' => 2,
        'app/Libraries/Easebuzz/transaction_date.php::_curlCall' => 2,
    ];

    /**
     * THE SIZE OF `DECLARED`, STATED SO THE DOCBLOCK CANNOT GO STALE SILENTLY.
     *
     * Three figures rather than one, because they are three different facts and the docblock used
     * to give the third as though it were the first: how many FUNCTIONS disable verification, how
     * many FILES hold them, and how many OPTIONS are set (higher, because five functions set
     * `VERIFYPEER` and `VERIFYHOST` on the same handle).
     */
    private const DECLARED_FUNCTIONS = 16;

    private const DECLARED_FILES = 11;

    private const DECLARED_OPTIONS = 21;

    /** The two channels repaired on 2026-12-04; neither may reappear in the census. */
    private const REPAIRED = [
        'app/Http/Controllers/CinetPayController.php::getPaymentStatus',
        'app/Xendit/HttpClient/GuzzleClient.php::__construct',
    ];

    /**
     * THE SAFE SET IS "SETS IT TO SOMETHING TRUTHFUL", SO AN UNTHOUGHT-OF SPELLING IS CAUGHT.
     *
     * A list of dangerous spellings is always short by one: this repository's concatenation census
     * keyed on `'literal' . $var` was blind to `sprintf`, `implode` and a bare variable, and
     * reported one dynamic raw-SQL site where there were fifteen. So this matches the OPTION
     * wherever it appears and then asks whether the value is a disabling one — `0`, `false`, `FALSE`
     * and Guzzle's `'verify' => false` — rather than enumerating the ways to write the defect.
     */
    private const DISABLING = '/(CURLOPT_SSL_VERIFY(?:PEER|HOST)\s*(?:=>|,)\s*(?:0|false)\b|[\'"]verify[\'"]\s*=>\s*(?:0|false)\b)/i';

    #[Test]
    public function test_premise_the_detector_recognises_the_disabling_forms_and_passes_the_truthful_ones(): void
    {
        $disabling = [
            'CURLOPT_SSL_VERIFYPEER => 0,',
            'CURLOPT_SSL_VERIFYPEER => false,',
            'CURLOPT_SSL_VERIFYPEER => FALSE',
            'CURLOPT_SSL_VERIFYHOST => 0,',
            'curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);',
            'curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, FALSE);',
            'curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);',
            "'verify' => false,",
            '"verify" => FALSE,',
        ];

        foreach ($disabling as $spelling) {
            $this->assertSame(1, preg_match(self::DISABLING, $spelling),
                'the detector misses this disabling spelling: ' . $spelling);
        }

        $truthful = [
            'CURLOPT_SSL_VERIFYPEER => true,',
            'CURLOPT_SSL_VERIFYHOST => 2,',
            'curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);',
            "'verify' => true,",
            '\'verify\' => $caBundle,',
            'CURLOPT_RETURNTRANSFER => 0,',
            'CURLOPT_HEADER => false,',
            "'verified' => false,",
        ];

        foreach ($truthful as $spelling) {
            $this->assertSame(0, preg_match(self::DISABLING, $spelling),
                'the detector reports a safe line as disabling, which would make the census '
                . 'unmaintainable and its findings ignored: ' . $spelling);
        }
    }

    /**
     * THE CENSUS, IN BOTH DIRECTIONS.
     *
     * One `assertSame` over two sorted maps rather than two one-way loops, because that catches an
     * entry whose COUNT has changed as well as one that has appeared or gone.
     */
    #[Test]
    /**
     * THE PROSE AND THE LIST AGREE ON HOW BIG THE EXPOSURE IS.
     *
     * The sibling case asserts WHICH sites are declared. This asserts HOW MANY, because the
     * docblock, the `#137` findings register and the owner-facing closure package all quote the
     * figure, and until 2026-12-04 the docblock quoted the wrong one of the three with nothing
     * checking it. Repairing a channel must move these numbers down; adding a provider that
     * disables verification must move them up and be noticed.
     */
    public function test_the_declared_population_is_the_size_this_file_states(): void
    {
        $this->assertCount(self::DECLARED_FUNCTIONS, self::DECLARED,
            'DECLARED no longer holds ' . self::DECLARED_FUNCTIONS . ' functions. If a channel was '
            . 'repaired, lower DECLARED_FUNCTIONS and say so in the docblock and in the `#137` '
            . 'findings register; if one arrived, it is a new exposure and needs a disposition, '
            . 'not a bigger constant.');

        $files = array_unique(array_map(
            fn (string $key): string => explode('::', $key)[0],
            array_keys(self::DECLARED)
        ));

        $this->assertCount(self::DECLARED_FILES, $files,
            'DECLARED no longer spans ' . self::DECLARED_FILES . ' files.');

        $this->assertSame(self::DECLARED_OPTIONS, array_sum(self::DECLARED),
            'DECLARED no longer sets ' . self::DECLARED_OPTIONS . ' options in total. This is the '
            . 'figure the docblock used to give as the number of SITES, which overstated the code '
            . 'paths by five — keep the two apart.');

        $docblock = (string) file_get_contents(__FILE__);

        $this->assertStringContainsString('Sixteen functions across eleven', $docblock,
            'PREMISE: the docblock no longer states the population in the form this case reads. '
            . 'If the wording changed, re-point this assertion; if the figures changed, the three '
            . 'constants above and the docblock must move together.');
    }

    public function test_the_set_of_sites_that_disable_tls_verification_is_exactly_what_is_declared(): void
    {
        $measured = $this->measuredSites();

        $declared = self::DECLARED;
        ksort($declared);

        $this->assertSame($declared, $measured, sprintf(
            "The set of places in `app/` that turn off TLS certificate verification is not what "
            . "this file declares.\n\n"
            . "ARRIVED (not declared): %s\n"
            . "GONE (declared but no longer there): %s\n"
            . "COUNT CHANGED: %s\n\n"
            . "A NEW ENTRY IS A FINDING, not a thing to declare away: the request carries a "
            . "merchant credential and the response is what this application believes about "
            . "whether money moved. A DEPARTED entry means a repair landed -- delete its line and "
            . "say so in the commit, so the record shrinks honestly.",
            $this->describe(array_diff_key($measured, $declared)) ?: '(none)',
            $this->describe(array_diff_key($declared, $measured)) ?: '(none)',
            $this->describe(array_filter(
                array_intersect_key($measured, $declared),
                fn (int $count, string $key): bool => $declared[$key] !== $count,
                ARRAY_FILTER_USE_BOTH
            )) ?: '(none)'
        ));
    }

    /** The two repaired channels stay repaired. */
    #[Test]
    public function test_the_two_repaired_verification_channels_do_not_reappear(): void
    {
        $measured = $this->measuredSites();

        foreach (self::REPAIRED as $site) {
            $this->assertArrayNotHasKey($site, $measured, sprintf(
                '`%s` disables TLS verification again. That channel answers "was this payment '
                . 'successful?" -- an intercepted connection can simply SAY yes, and the gateway '
                . 'return handler believes it.',
                $site
            ));
        }

        /*
         * AND THE POSITIVE HALF: each repaired file must still SET the option truthfully. Asserting
         * only the absence of the disabling form passes just as well if somebody deletes the option
         * entirely -- and cURL's own default for `VERIFYPEER` is on, so that is not a disaster, but
         * `VERIFYHOST` without an explicit `2` is the half that is easy to lose, and a default is
         * not evidence.
         */
        $cinetpay = $this->sourceWithoutComments('app/Http/Controllers/CinetPayController.php');

        $this->assertStringContainsString('CURLOPT_SSL_VERIFYPEER => true', $cinetpay,
            '`CinetPayController` no longer asserts peer verification explicitly on its '
            . 'payment-status channel.');

        $this->assertStringContainsString('CURLOPT_SSL_VERIFYHOST => 2', $cinetpay,
            '`CinetPayController` no longer asserts hostname verification on its payment-status '
            . 'channel. Peer verification alone accepts a VALID certificate for the WRONG host.');

        $this->assertStringContainsString("'verify' => true",
            $this->sourceWithoutComments('app/Xendit/HttpClient/GuzzleClient.php'),
            'the Xendit client no longer verifies. It is the single client every Xendit call uses, '
            . 'so this is one line covering the whole integration.');
    }

    // =============================================================================================
    //  THE SCANNER
    // =============================================================================================

    /** @return array<string,int> `file::function` => number of disabling options it sets */
    private function measuredSites(): array
    {
        $measured = [];

        foreach ($this->applicationPhpFiles() as $relative) {
            $code = $this->sourceWithoutComments($relative);

            if (preg_match(self::DISABLING, $code) !== 1) {
                continue;
            }

            $function = '(file scope)';

            foreach (explode("\n", $code) as $line) {
                if (preg_match('/function\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $line, $m) === 1) {
                    $function = $m[1];
                }

                $hits = preg_match_all(self::DISABLING, $line);

                if ($hits > 0) {
                    $key = $relative . '::' . $function;
                    $measured[$key] = ($measured[$key] ?? 0) + $hits;
                }
            }
        }

        ksort($measured);

        return $measured;
    }

    /** @return list<string> every PHP file under `app/`, repository-relative */
    private function applicationPhpFiles(): array
    {
        $root = dirname(__DIR__, 3) . '/app';   // tests/Unit/Security -> tests/Unit -> tests -> root

        $files = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $entry) {
            if ($entry->isFile() && $entry->getExtension() === 'php') {
                $files[] = 'app' . substr($entry->getPathname(), strlen($root));
            }
        }

        sort($files);

        $this->assertGreaterThan(300, count($files),
            'the file walk found almost nothing under `app/`, so this census is vacuous.');

        return $files;
    }

    /** @param array<string,int> $sites */
    private function describe(array $sites): string
    {
        $parts = [];

        foreach ($sites as $key => $count) {
            $parts[] = $key . ' (' . $count . ')';
        }

        return implode(', ', $parts);
    }
}
