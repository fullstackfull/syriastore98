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
 * It is therefore **a record of exactly ONE declared site, asserted in both directions** -- which
 * is a different claim from "clean", because what it says is that one conditional site under `app/`
 * can set a disabling value, that it is named below with its disposition, and that a second one
 * cannot arrive unnoticed.
 *
 * ## THE WHOLE FIRST-PARTY POPULATION WAS REPAIRED ON 2026-12-04, AND HOW IT GOT HERE MATTERS
 *
 * This docblock said *"**Sixteen functions across eleven files, setting twenty-one options**, are
 * declared, and each is a real exposure that has not been closed"*, and gave this reason for not
 * closing them:
 *
 *     "Turning verification on in a channel that has never had it can break a live integration
 *      against a provider with a misconfigured chain, and that is a production-affecting change the
 *      owner reserves."
 *
 * **THE OWNER UNRESERVED IT, on 2026-12-04:** *"Require valid certificate verification for payment
 * and settlement channels. Do not disable certificate validation as a compatibility workaround. Use
 * provider-supported trust configuration. Where credentials or provider certificates are
 * unavailable, identify the precise dependency."* So all sixteen are repaired: `VERIFYPEER` true
 * and `VERIFYHOST` 2 passed EXPLICITLY at every curl site, `'verify' => true` at both Guzzle ones,
 * and no `CURLOPT_CAINFO` anywhere -- the trust anchor is the operating system's store, which is
 * the provider-supported configuration and the one thing a deployment can manage without a code
 * change.
 *
 * `DECLARED` holds exactly one site and the three figures are one. **A SMALL DECLARATION IS NOT A
 * WEAKER TEST THAN A FULL ONE HERE**: `test_the_set_of_sites_that_disable_tls_verification_is_exactly_what_is_declared()`
 * compares the measured set against it, so any new site fails the build, and
 * `test_the_repaired_verification_channels_do_not_reappear()` asserts both halves at each repaired
 * file -- the disabling form absent AND a truthful form present, because asserting only the absence
 * passes equally well if somebody deletes the option altogether.
 *
 * ## WHAT IS NOT REPAIRED, AND IS NOT THIS CENSUS'S TO REPAIR
 *
 * **Twelve sites in three VENDORED modules**, which this project may not edit
 * (`packages/workdo/`, CLAUDE.md §2):
 *
 *     packages/workdo/Campaigns/src/app/Services/CampaignsPaymentService.php     :1074 :1383 :1658 :1757
 *     packages/workdo/Donation/src/app/Services/DonationPaymentService.php       :1098 :1408 :1663 :1762
 *     packages/workdo/LotteryPrizes/src/app/Services/LotteryPaymentService.php   :1099 :1410 :1666 :1764
 *
 * They are the same four providers again (Aamarpay, Nepalste, Paiementpro, CinetPay), each module
 * carrying its own copy of `PaymentService`'s initiation calls for its own product. Line numbers
 * are given because a vendored file is cited for a human to read, not keyed for a ratchet -- this
 * census scans `app/` only, deliberately, so that it cannot be reddened by a vendor update nobody
 * here controls. The disposition is in `docs/development/AUDIT-137-FINDINGS-REGISTER.md`.
 *
 * ## WHAT WAS AND WAS NOT VERIFIED, SAID PLAINLY
 *
 * **No outbound call was made to any provider to test these changes, deliberately.** This container
 * has egress and `https_proxy` set, and a lane acting on a document that claimed otherwise sent a
 * fabricated bearer token to a live payment provider (CLAUDE.md §3). What is verified is the SOURCE:
 * every site passes a truthful value, and nothing pins a certificate or overrides the trust store.
 * **The precise remaining dependency**, which the ruling asks to be named: whether each provider's
 * live endpoint presents a chain the OS store accepts is a property of that provider on the day,
 * observable only from a deployment that holds that provider's sandbox credential. Three of the
 * eleven hosts are reachable only with a merchant account (Easebuzz, Aamarpay, Paiementpro). If one
 * of them does present a broken chain, the provider-supported remedy is a `CURLOPT_CAINFO` bundle
 * supplied by that provider, never a return to `=> 0`.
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
        /*
         * ONE SITE SINCE 2026-12-05, AND IT ARRIVED BY THE DETECTOR GETTING BETTER RATHER THAN BY
         * THE CODE GETTING WORSE. `DECLARED` was empty from 2026-12-04, and that emptiness was
         * partly an artefact: the detector could not see `->withoutVerifying()` at all, nor the
         * quoted-array-key spelling that two live CoinGate paths used. Widening it surfaced three
         * sites; two were repaired (see REPAIRED) and this one is DECLARED, because it is not the
         * same kind of thing.
         *
         * WHY THIS ONE IS A DISPOSITION AND NOT A REPAIR, measured rather than argued:
         *   - it is CONDITIONAL. `withoutVerifying()` runs only inside `if (! $this->verifySsl)`,
         *     and `$verifySsl` is `(bool) config('services.webuzo.verify_ssl', true)` over
         *     `config/services.php:124`'s `env('WEBUZO_VERIFY_SSL', true)`. Verification is ON
         *     unless a deployment explicitly turns it off -- the default is safe at both levels.
         *   - it is NOT A PAYMENT OR SETTLEMENT CHANNEL. It provisions a parked domain on a Webuzo
         *     control panel, so the owner's 2026-12-04 ruling, which is scoped to payment and
         *     settlement channels, does not reach it. Turning the config into a no-op would be a
         *     product decision about deployments with self-signed panel certificates, which is the
         *     exact class of change the owner reserved before unreserving it for PAYMENTS only.
         *
         * THE RESIDUAL, NAMED BECAUSE IT IS REAL AND NOBODY HAD WRITTEN IT DOWN: the request body
         * carries `apiuser` and `apikey` -- the panel's own API credential (`::request()` builds
         * the payload directly above the call). So a deployment that sets `WEBUZO_VERIFY_SSL=false`
         * hands that credential to anyone on the path, and a Webuzo API key can park domains. The
         * inline comment at the call site says to disable it only for an invalid or self-signed
         * certificate; it does not say what is being traded away. Worth an owner decision, which
         * this entry records rather than takes.
         *
         * The count is 1 because the detector matches one CALL, and that understates it: Guzzle's
         * `withoutVerifying()` turns off BOTH peer and host verification in one expression, so the
         * `DECLARED_OPTIONS` figure is a floor for this entry rather than an exact count.
         */
        'app/Services/WebuzoDomainService.php::request' => 1,
    ];

    /**
     * THE SIZE OF `DECLARED`, STATED SO THE DOCBLOCK CANNOT GO STALE SILENTLY.
     *
     * Three figures rather than one, because they are three different facts and the docblock used
     * to give the third as though it were the first: how many FUNCTIONS disable verification, how
     * many FILES hold them, and how many OPTIONS are set (higher, because five functions set
     * `VERIFYPEER` and `VERIFYHOST` on the same handle).
     */
    private const DECLARED_FUNCTIONS = 1;   // 0 -> 1 [2026-12-05]: the declared Webuzo site above

    private const DECLARED_FILES = 1;       // 0 -> 1 [2026-12-05]

    private const DECLARED_OPTIONS = 1;     // 0 -> 1 [2026-12-05]; a floor, see the entry's note

    /**
     * EVERY CHANNEL REPAIRED ON 2026-12-04; none may reappear in the census.
     *
     * The first two are the gateway-status oracles repaired earlier that day. The rest are the
     * sixteen initiation and settlement calls `DECLARED` used to hold, repaired once the owner
     * unreserved them -- see the docblock.
     */
    private const REPAIRED = [
        /*
         * THE TWO CHANNELS THAT ANSWER "WAS THIS PAID?".
         *
         * CINETPAY'S MOVED ON 2026-12-05 AND THE MOVE WOULD HAVE TAKEN IT OUT OF THIS CENSUS'S
         * VIEW, WHICH IS WORTH RECORDING BECAUSE NOTHING WOULD HAVE SAID SO. The transport left
         * `CinetPayController::getPaymentStatus()` for `App\Services\CinetPayTransactionVerifier`
         * (it had to become doubleable -- the method was making a live call to CinetPay on every
         * run of the required Feature gate). `REPAIRED` kept passing, because its assertion is
         * `assertArrayNotHasKey` and a method with no curl in it trivially satisfies that; and
         * `REPAIRED_EVIDENCE` kept passing too, because it is keyed by FILE and the controller's
         * two INITIATION arms still spell both options. So the verification channel's positive
         * half was covered by nothing at all.
         *
         * MEASURED, not inferred: with `CURLOPT_SSL_VERIFYHOST => 2` deleted from the new file,
         * this census was GREEN. Both entries below exist so that it is not.
         *
         * The controller entry is KEPT rather than replaced. The method is still the only route to
         * that endpoint and a future hand could re-inline a handle there with verification off --
         * `measuredSites()` would catch it as an undeclared ARRIVAL either way, but this row is
         * what says the channel was once a finding and where it used to live.
         */
        'app/Http/Controllers/CinetPayController.php::getPaymentStatus',
        'app/Services/CinetPayTransactionVerifier.php::check',
        'app/Xendit/HttpClient/GuzzleClient.php::__construct',

        // initiation: the host's plan/checkout entry points
        'app/Http/Controllers/AamarpayController.php::paywithaamarpay',
        'app/Http/Controllers/CinetPayController.php::planPayWithCinetpay',
        'app/Http/Controllers/CinetPayController.php::Payment',
        'app/Http/Controllers/NepalstePaymnetController.php::planPayWithnepalste',
        'app/Http/Controllers/PaiementProPaymentController.php::planPayWithPaiementpro',
        'app/Http/Controllers/SSLCommerzPaymentController.php::planPayWithSSLCommerz',

        /*
         * CoinGate, 2026-12-05. NOT part of the 2026-12-04 sweep and the reason this census's
         * "population empty" claim was false for a day: both sites spell the option as a QUOTED
         * ARRAY KEY, which the detector could not match. Found by an independent review of the
         * sweep itself, not by this census.
         */
        'app/Http/Controllers/CoingateController.php::coingatePaymentPrepare',
        'app/Services/PaymentService.php::processCoingate',

        // the same five providers, again, from the service
        'app/Services/PaymentService.php::processAamarPay',
        'app/Services/PaymentService.php::processNepalste',
        'app/Services/PaymentService.php::processPaiementpro',
        'app/Services/PaymentService.php::processCinetPay',
        'app/Services/PaymentService.php::processSSLCommerz',

        // the Easebuzz SDK's single shared caller, copied into five files
        'app/Libraries/Easebuzz/payment.php::_curlCall',
        'app/Libraries/Easebuzz/payout.php::_curlCall',
        'app/Libraries/Easebuzz/refund.php::_curlCall',
        'app/Libraries/Easebuzz/transaction.php::_curlCall',
        'app/Libraries/Easebuzz/transaction_date.php::_curlCall',
    ];

    /**
     * THE POSITIVE HALF, PER FILE: what each repaired file must still be seen to SET.
     *
     * Asserting only that the disabling form is gone passes just as well if somebody deletes the
     * option entirely. cURL's own default for `VERIFYPEER` is on, so that is not a disaster, but
     * `VERIFYHOST` without an explicit `2` is the half that is easy to lose -- and a default is not
     * evidence, which is this census's whole premise.
     *
     * Keyed by FILE rather than by function because the spelling is what is asserted and several
     * files hold more than one repaired function; a per-function key would need the brace walk this
     * census does not do.
     *
     * @var array<string, list<string>>
     */
    private const REPAIRED_EVIDENCE = [
        'app/Http/Controllers/AamarpayController.php' => [
            'CURLOPT_SSL_VERIFYPEER, true', 'CURLOPT_SSL_VERIFYHOST, 2',
        ],
        'app/Http/Controllers/CinetPayController.php' => [
            'CURLOPT_SSL_VERIFYPEER => true', 'CURLOPT_SSL_VERIFYHOST => 2',
        ],
        /*
         * CoinGate is the one channel whose two halves live in different files: the call sites
         * choose the PEER value and the shared transport asserts VERIFYHOST, because
         * `app/Coingate/Coingate.php` is the single curl site all five callers reach -- the two
         * first-party ones here and the three vendored modules that import the class. Asserting
         * VERIFYHOST at the call sites would be asserting something they do not do.
         */
        'app/Http/Controllers/CoingateController.php' => [
            "'curlopt_ssl_verifypeer' => true",
        ],
        'app/Coingate/Coingate.php' => [
            'CURLOPT_SSL_VERIFYHOST, 2',
        ],
        'app/Http/Controllers/NepalstePaymnetController.php' => [
            'CURLOPT_SSL_VERIFYPEER, true', 'CURLOPT_SSL_VERIFYHOST, 2',
        ],
        /*
         * THE CINETPAY *VERIFICATION* CHANNEL, WHICH LEFT THE CONTROLLER ON 2026-12-05. Its own
         * row is required because this map is keyed by FILE: the controller's row above is
         * satisfied by its two INITIATION arms, so after the move nothing asserted the positive
         * half for the one call that decides whether a plan activates. Measured green with
         * `VERIFYHOST` deleted before this row existed.
         */
        'app/Services/CinetPayTransactionVerifier.php' => [
            'CURLOPT_SSL_VERIFYPEER => true', 'CURLOPT_SSL_VERIFYHOST => 2',
        ],
        'app/Http/Controllers/PaiementProPaymentController.php' => [
            'CURLOPT_SSL_VERIFYPEER, true', 'CURLOPT_SSL_VERIFYHOST, 2',
        ],
        'app/Http/Controllers/SSLCommerzPaymentController.php' => [
            "'verify' => true",
        ],
        'app/Services/PaymentService.php' => [
            'CURLOPT_SSL_VERIFYPEER, true', 'CURLOPT_SSL_VERIFYHOST, 2',
            'CURLOPT_SSL_VERIFYPEER => true', 'CURLOPT_SSL_VERIFYHOST => 2',
            "'verify' => true",
            "'curlopt_ssl_verifypeer' => true",
        ],
        'app/Libraries/Easebuzz/payment.php' => [
            'CURLOPT_SSL_VERIFYPEER => true', 'CURLOPT_SSL_VERIFYHOST => 2',
        ],
        'app/Libraries/Easebuzz/payout.php' => [
            'CURLOPT_SSL_VERIFYPEER => true', 'CURLOPT_SSL_VERIFYHOST => 2',
        ],
        'app/Libraries/Easebuzz/refund.php' => [
            'CURLOPT_SSL_VERIFYPEER => true', 'CURLOPT_SSL_VERIFYHOST => 2',
        ],
        'app/Libraries/Easebuzz/transaction.php' => [
            'CURLOPT_SSL_VERIFYPEER => true', 'CURLOPT_SSL_VERIFYHOST => 2',
        ],
        'app/Libraries/Easebuzz/transaction_date.php' => [
            'CURLOPT_SSL_VERIFYPEER => true', 'CURLOPT_SSL_VERIFYHOST => 2',
        ],
        'app/Xendit/HttpClient/GuzzleClient.php' => [
            "'verify' => true",
        ],
    ];

    /** No `CURLOPT_CAINFO`, so the trust anchor is the OS store rather than a pinned bundle. */
    private const NO_PINNED_BUNDLE = 'CURLOPT_CAINFO';

    /**
     * THE SAFE SET IS "SETS IT TO SOMETHING TRUTHFUL", SO AN UNTHOUGHT-OF SPELLING IS CAUGHT.
     *
     * A list of dangerous spellings is always short by one: this repository's concatenation census
     * keyed on `'literal' . $var` was blind to `sprintf`, `implode` and a bare variable, and
     * reported one dynamic raw-SQL site where there were fifteen. So this matches the OPTION
     * wherever it appears and then asks whether the value is a disabling one — `0`, `false`, `FALSE`
     * and Guzzle's `'verify' => false` — rather than enumerating the ways to write the defect.

     * AND IT WAS STILL SHORT BY TWO SPELLINGS, WHICH IS THE LESSON ONE STEP FURTHER OUT THAN THE
     * PARAGRAPH ABOVE IT. The inversion was done on the VALUE axis -- any value that is not
     * truthful -- and NOT on the RECOGNITION axis: the option name was matched by one spelling
     * only, a bare PHP constant. Found by an independent review of the very sweep that declared
     * this population empty, on 2026-12-05:
     *
     *   - `'curlopt_ssl_verifypeer' => FALSE` -- the name as a QUOTED ARRAY KEY, so the character
     *     after it is a closing quote and `\s*(?:=>|,)` could not reach the `=>`. TWO LIVE
     *     first-party CoinGate payment-initiation paths used it, in `CoingateController` and in
     *     `PaymentService` -- a file this sweep edited at five other sites.
     *   - `->withoutVerifying()` -- Guzzle's other spelling, which names no option and no value at
     *     all, so no value-axis test could ever have seen it.
     *
     * So the option name now carries an optional quote pair and the method call is its own
     * alternative. The TRUTHFUL half of the premise below is where the care is: the library's own
     * `public static $curlopt_ssl_verifypeer = true;` declaration, the `isset()` read and the
     * transport line that forwards the VARIABLE must all stay unmatched, because none of them is
     * where the decision is taken.
     */
    private const DISABLING = '/([\'"]?CURLOPT_SSL_VERIFY(?:PEER|HOST)[\'"]?\s*(?:=>|,)\s*(?:0|false)\b|[\'"]verify[\'"]\s*=>\s*(?:0|false)\b|->\s*withoutVerifying\s*\()/i';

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
            /* THE SPELLING THIS DETECTOR MISSED, found by an independent review of the sweep that
               declared the population empty. The option name is a QUOTED ARRAY KEY, so the
               character after it is a closing quote and `\s*(?:=>|,)` cannot reach the `=>`.
               Two live first-party CoinGate payment paths used it. */
            "'curlopt_ssl_verifypeer' => FALSE",
            "'curlopt_ssl_verifypeer' => false,",
            '"curlopt_ssl_verifyhost" => 0,',
            /* AND GUZZLE'S OTHER SPELLING, which names no option and no value. */
            '$http = $http->withoutVerifying();',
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
            /* THE LIBRARY'S OWN SAFE DEFAULT must not read as a disabling site: `app/Coingate`
               declares `true` and the application overrides it at the call site, which is where
               the decision is and where the census must look. */
            'public static $curlopt_ssl_verifypeer   = true;',
            "'curlopt_ssl_verifypeer' => true,",
            /* NOR MAY A READ OR A FORWARD OF THE VALUE. The transport line passes a VARIABLE, so
               flagging it would be a permanent false positive on a file that is not where the
               value is chosen -- and CLAUDE.md's rule is that loudly condemning a correct subject
               is the acceptable failure direction only when the subject is really the decision. */
            'if (isset($authentication[\'curlopt_ssl_verifypeer\'])) {',
            '$curlopt_ssl_verifypeer = self::$curlopt_ssl_verifypeer;',
            'curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, $curlopt_ssl_verifypeer);',
        ];

        foreach ($truthful as $spelling) {
            $this->assertSame(0, preg_match(self::DISABLING, $spelling),
                'the detector reports a safe line as disabling, which would make the census '
                . 'unmaintainable and its findings ignored: ' . $spelling);
        }
    }

    /**
     * THE PROSE AND THE LIST AGREE ON HOW BIG THE EXPOSURE IS.
     *
     * The sibling case asserts WHICH sites are declared. This asserts HOW MANY, because the
     * docblock, the `#137` findings register and the owner-facing closure package all quote the
     * figure, and until 2026-12-04 the docblock quoted the wrong one of the three with nothing
     * checking it. Repairing a channel must move these numbers down; adding a provider that
     * disables verification must move them up and be noticed.
     */
    #[Test]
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

        /*
         * SCOPED TO THE CLASS DOCBLOCK, not the whole file, and that is not tidiness -- it is the
         * only way the negative assertion below can be true. `file_get_contents(__FILE__)` reads
         * this method too, so a case that asserts a sentence is ABSENT fails on its own failure
         * message: measured 2026-12-05, red on the line that wrote it. Same shape as CLAUDE.md
         * §3's census-reads-comments trap, one turn after reading the paragraph about it. The
         * class docblock is everything above the declaration, so `strpos` of the declaration is
         * the boundary.
         */
        $file = (string) file_get_contents(__FILE__);
        $classAt = strpos($file, "\nclass ");
        $this->assertNotFalse($classAt, 'PREMISE: cannot find the class declaration, so the '
            . 'docblock cannot be isolated from the assertions that quote it.');
        $docblock = substr($file, 0, (int) $classAt);

        $this->assertStringContainsString('`DECLARED` holds exactly one site and the three figures are one', $docblock,
            'PREMISE: the docblock no longer states the population in the form this case reads. '
            . 'If the wording changed, re-point this assertion; if the figures changed, the three '
            . 'constants above and the docblock must move together.');

        /*
         * AND THE DOCBLOCK MUST NOT GO BACK TO CLAIMING EMPTINESS, which is the specific way this
         * file was wrong for a day: the three figures were zero, the prose said "empty", and the
         * detector could not see the spelling two live payment paths used. A census whose own
         * docblock asserts a population it cannot measure is worse than one with no docblock.
         */
        $this->assertStringNotContainsString('`DECLARED` is therefore empty', $docblock,
            'the docblock has gone back to claiming an empty population. If the Webuzo site was '
            . 'genuinely repaired, remove its DECLARED entry and lower the three constants, and '
            . 'say in the history WHY -- do not restore a sentence that was false once.');

        /*
         * AND THE DOCBLOCK MUST STILL CARRY THE HISTORY, because an empty census reads like a
         * codebase that never had the exposure. The sentence it quotes is the one this file used to
         * assert, so losing it loses the record of twenty-one real exposures.
         */
        $this->assertStringContainsString('Sixteen functions across eleven', $docblock,
            'the docblock no longer records what the population WAS. An empty census with no '
            . 'history reads as "this never happened", and the twenty-one repaired options are the '
            . 'evidence the `#137` audit found something.');
    }

    /**
     * THE CENSUS, IN BOTH DIRECTIONS.
     *
     * One `assertSame` over two sorted maps rather than two one-way loops, because that catches an
     * entry whose COUNT has changed as well as one that has appeared or gone.
     *
     * THIS DOCBLOCK AND THE ATTRIBUTE ABOVE BELONGED TO THIS CASE AND WERE SEPARATED FROM IT until
     * 2026-12-05. The size case above was inserted BETWEEN the `#[Test]` attribute and this
     * declaration, so the attribute bound to the newcomer and this case -- the primary one, the
     * one the whole file exists for -- had none. It still ran, because PHPUnit also recognises the
     * `test` name prefix, so nothing was red and no count moved: a silent reading. The lesson is
     * narrower than "attributes are fragile" and worth carrying: an attribute and its docblock are
     * a SUFFIX of the thing below them, so inserting a method above a declaration steals both, and
     * only a case whose own docblock names what it does makes that visible on a read.
     */
    #[Test]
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

    /** Every repaired channel stays repaired -- the disabling form absent, a truthful one present. */
    #[Test]
    public function test_the_repaired_verification_channels_do_not_reappear(): void
    {
        $measured = $this->measuredSites();

        foreach (self::REPAIRED as $site) {
            $this->assertArrayNotHasKey($site, $measured, sprintf(
                '`%s` disables TLS verification again. The request carries the merchant\'s API '
                . 'credential and the response is what this application believes about whether '
                . 'money moved -- an intercepted connection can read the first and rewrite the '
                . 'second.',
                $site
            ));
        }

        /*
         * THE POSITIVE HALF. See REPAIRED_EVIDENCE for why the absence alone is not enough: an
         * option deleted outright leaves `VERIFYHOST` to a default, and this census exists to say
         * that a default is not evidence.
         */
        foreach (self::REPAIRED_EVIDENCE as $file => $spellings) {
            $code = $this->sourceWithoutComments($file);

            foreach ($spellings as $spelling) {
                $this->assertStringContainsString($spelling, $code, sprintf(
                    '`%s` no longer asserts `%s` explicitly. Peer verification alone accepts a '
                    . 'VALID certificate for the WRONG host, and an option that is merely absent '
                    . 'is a default rather than a decision.',
                    $file, $spelling
                ));
            }

            $this->assertStringNotContainsString(self::NO_PINNED_BUNDLE, $code, sprintf(
                '`%s` now pins its own CA bundle. That may be the provider-supported remedy for a '
                . 'provider with a broken chain, but it is a trust decision with an expiry date '
                . 'and it must be taken deliberately, with the provider named -- not arrive as '
                . 'part of a sweep.',
                $file
            ));
        }
    }

    /**
     * THE TWO DEFAULTS A CALL SITE CAN FALL BACK TO, AND NEITHER WAS IN ANY INSTRUMENT'S VIEW.
     * =============================================================================================
     *
     * Everything above asserts a VALUE WRITTEN AT A CALL SITE. These two channels do not take their
     * value at the call site at all -- they fall back to a default declared somewhere else -- so
     * flipping either default turns verification off on a credential-bearing channel while every
     * case above stays green. Found 2026-12-05 while completing the outbound-TLS requirement on the
     * recovered `#137` work; measured in both directions below rather than argued.
     *
     * **1. `app/Coingate/Coingate.php`'s own `public static $curlopt_ssl_verifypeer = true`.**
     * It is the PEER value for the single curl site all five CoinGate callers reach, used whenever
     * `config()` is given no `curlopt_ssl_verifypeer` key -- and `self::DISABLING` cannot see a
     * change to it, BY DESIGN: `test_premise_...` lists that very declaration among the spellings
     * the detector must NOT match, because flagging a library's safe default as a finding would be
     * a permanent false positive. So the whitelist that keeps the detector usable is also the hole,
     * which is one turn further out than CLAUDE.md §3's safe-set rule: inverting the VALUE axis at
     * the decision site leaves the FALLBACK unmeasured. The two first-party callers do pass `true`
     * (`REPAIRED_EVIDENCE` asserts that), but `coingatePayment()` is reachable from the three
     * vendored modules that import this class, and the property is a PROCESS-GLOBAL `static`: one
     * caller passing a falsy value changes it for every later call in the same process.
     *
     * **2. `config/services.php`'s `env('WEBUZO_VERIFY_SSL', true)`.**
     * The one `DECLARED` site's whole disposition is *"Verification is ON unless a deployment
     * explicitly turns it off -- the default is safe at both levels"*, and that sentence rests on
     * this line. Nothing read it: `measuredSites()` walks `app/` only, deliberately, so the census
     * that records the disposition cannot see the fact the disposition depends on. The residual
     * named in that entry is real -- the request body carries the panel's `apiuser` and `apikey` --
     * so a default flipped here hands that credential to anyone on the path with no code change
     * anywhere this census looks.
     *
     * KEYED ON A PATTERN OVER COMMENT-STRIPPED SOURCE, not on an exact string, because both lines
     * are column-aligned with runs of spaces that a reformat would change; and comments are
     * stripped because this very docblock spells both defaults out.
     */
    #[Test]
    public function test_the_defaults_these_channels_fall_back_to_are_truthful(): void
    {
        $coingate = $this->sourceWithoutComments('app/Coingate/Coingate.php');

        $this->assertSame(1, preg_match('/public\s+static\s+\$curlopt_ssl_verifypeer\s*=\s*true\s*;/i', $coingate),
            '`app/Coingate/Coingate.php` no longer declares its peer-verification default as '
            . '`true`. That property is the value the ONE curl site all five CoinGate callers '
            . 'reach uses whenever `config()` is given no `curlopt_ssl_verifypeer` key, and '
            . '`self::DISABLING` cannot see a change to it -- the premise case whitelists this very '
            . 'declaration so that a safe library default is not reported as a finding. If the '
            . 'default is genuinely meant to change, it is a new DECLARED site with a disposition, '
            . 'not an edit to this line.');

        /*
         * AND THE FALLBACK MUST STAY THE FALLBACK. `config()` assigning anything but the caller's
         * own key would mean the default above is not what an unconfigured caller gets, so the
         * assertion above would be about a line nothing reads.
         */
        $this->assertSame(
            1,
            preg_match_all('/self::\$curlopt_ssl_verifypeer\s*=/', $coingate),
            '`self::$curlopt_ssl_verifypeer` is now assigned somewhere other than the single '
            . '`config()` branch that copies the caller\'s own key. The property is a '
            . 'process-global static on a payment transport: a second writer means one request can '
            . 'turn peer verification off for every later call in the same process.'
        );

        $services = $this->sourceWithoutComments('config/services.php');

        $this->assertSame(1, preg_match("/'verify_ssl'\s*=>\s*env\(\s*'WEBUZO_VERIFY_SSL'\s*,\s*true\s*\)/i", $services),
            "`config/services.php` no longer defaults `WEBUZO_VERIFY_SSL` to `true`. The one site "
            . 'this census DECLARES rather than repairs -- `WebuzoDomainService::request()`\'s '
            . '`withoutVerifying()` -- is declared only because it is conditional on this default, '
            . 'and the request body carries the Webuzo panel\'s `apiuser` and `apikey`. The census '
            . 'scans `app/` only, so without this assertion the disposition could stop being true '
            . 'with nothing anywhere going red.');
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
