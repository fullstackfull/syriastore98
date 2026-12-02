<?php

namespace Tests\Unit\Payments;

use App\Support\Payments\TapChargeCapture;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * EVERY RAIL THAT ASKS TAP WHETHER A CHARGE SETTLED GOES THROUGH ONE PREDICATE — `J4`, `GAP-1182`.
 * =================================================================================================
 *
 * **THE DEFECT THIS EXISTS FOR IS A COMPLETENESS CLAIM.** `TapChargeCapture`'s docblock titles
 * itself *"THE ONE CAPTURE PREDICATE FOR EVERY TAP-BACKED RAIL"* and then enumerated **three**
 * rails. There were four: the storefront **Tap** arm of `PaymentController::getProductStatus()`
 * reads the same `GET api.tap.company/v2/charges/{id}` endpoint and was absent from the table —
 * and it still carried the `GAP-440` shape, an `isset($request->tap_id)` that skipped the
 * verification entirely when the shopper deleted one query parameter. Found by an independent
 * review of the change that wrote the claim; **no instrument could see it**, because the only ones
 * reading that file were reading the `benefit` arm four lines below.
 *
 * `CLAUDE.md` records this failure mode eight times and names its two axes: *what counts as safe*
 * and *how the thing is recognised*. So:
 *
 *   * THE SAFE SET IS ENUMERATED, not the dangerous spellings. Every `app/` file is scanned for a
 *     Tap charge lookup; any file that performs one must be declared below, and a file declared as
 *     a rail must route its decision through this class. A fifth rail arrives as a failure naming
 *     its own path.
 *   * THE RECOGNISER IS THE LOOKUP, not the predicate. Keying on `'CAPTURED'` would find only the
 *     rails that already spell it — which is the mistake that produced the three.
 *
 * **AND THE FIRST RECOGNISER HERE WAS WRONG IN EXACTLY THE WAY THE SECOND AXIS PREDICTS, which is
 * worth more than the census.** It keyed on `->getCharge(`, this application's own wrapper for the
 * request — and `BenefitPaymentController::call_back()` does not use it. That rail builds a raw
 * `GuzzleHttp\Client` and asks for `'https://api.tap.company/v2/charges/' . $post['tap_id']`
 * directly, so the census reported THREE rails where there are four, having just been written to
 * correct a claim of three where there are four. *"A list of dangerous spellings is always short by
 * the one nobody thought of"* — including when the list has one entry and the author believes it is
 * a safe-set key.
 *
 * So the recogniser is the UNION of every way this codebase has of asking, and each is here because
 * a real site uses it:
 *
 *   1. `->getCharge(` — `App\Package\Payment`'s wrapper (the two storefront rails, via their
 *      seams, and the Tap plan rail);
 *   2. `v2/charges/` **with the trailing slash** — a raw client asking about one charge
 *      (`BenefitPaymentController`). The slash is load-bearing: `v2/charges` without it is the
 *      CREATE endpoint, which `PaymentService::processTap()` and `processBenefit()` POST to, and
 *      creating a charge is not asking whether one settled;
 *   3. `TAP_CHARGES_ENDPOINT` — `App\Support\Modules\ModuleBenefitCallback`'s constant, which
 *      exists precisely so the host and three vendored modules spell the host once. A rail
 *      assembling its URL from it would carry neither of the first two spellings.
 *
 * What would still be missed is named rather than left to be discovered: a rail that assembles the
 * path from fragments, or reaches Tap through a client this repository does not yet have. The
 * cheap sanity check `CLAUDE.md` recommends is the one that caught the first version — a census
 * that credits none of a known rail's coverage should be suspected on that alone.
 *
 * **COMMENTS ARE STRIPPED FIRST.** This file's subject matter is the literal `'CAPTURED'` and the
 * call `getCharge(`, both of which appear in prose in several of the files it scans — including in
 * the docblock being corrected. A census satisfiable by its own documentation is the trap
 * `CLAUDE.md` records arriving inside the paragraph that warns about it.
 *
 * **WHAT THIS DOES NOT CLAIM.** It does not say the four rails are trustworthy, that money moved,
 * or that Tap's contract has been read — `TapChargeCapture`'s own docblock is careful about that
 * and this is narrower still. It says only that there is ONE predicate and that every rail that
 * asks the question uses it.
 */
final class TapCapturePredicateCensusTest extends TestCase
{
    use StripsSourceComments;

    /**
     * Every `app/` file that asks Tap about a charge, and the rails inside it.
     *
     * `PaymentController` holds TWO rails in ONE method, which is why this is keyed on files and
     * states the rails in prose: a method key would collapse them, and that is the same reduction
     * that turned four citations into one cell elsewhere in this repository.
     */
    private const RAILS = [
        'app/Http/Controllers/BenefitPaymentController.php' => [1,
            'call_back() — the Benefit SaaS plan rail. Read $data->gateway->response->code == \'00\' '
            . 'before J4, which is an ACQUIRER APPROVAL and not a capture.'],
        'app/Http/Controllers/PaymentController.php' => [2,
            'getProductStatus() — TWO rails in one method: the `benefit` arm (GAP-138) and the `Tap` '
            . 'arm (GAP-1182, the one the three-rail table omitted).'],
        'app/Http/Controllers/TapPaymnetController.php' => [1,
            'planGetTapStatus() via tapChargeStatus() — the Tap SaaS plan rail.'],
    ];

    /**
     * Every way a rail in this codebase has of asking Tap about ONE charge. See the class docblock
     * for why each is here and what the trailing slash in the second one is doing.
     *
     * @var list<string>
     */
    private const LOOKUP_SPELLINGS = [
        '/->\s*getCharge\s*\(/',
        '#v2/charges/#',
        '/TAP_CHARGES_ENDPOINT/',
    ];

    /**
     * Files that implement or wrap the lookup rather than deciding on it. Not rails.
     *
     * `App\Package\Payment` is the vendored-in HTTP client that owns `getCharge()` itself;
     * `PaymentVerificationService` is named here because a future reader will look for it, and its
     * absence from the rail list is asserted below rather than assumed.
     */
    private const NOT_A_RAIL = [
        'app/Package/Payment.php' =>
            'declares getCharge() and holds the request URL; it performs the request and decides nothing',
        'app/Support/Modules/ModuleBenefitCallback.php' =>
            'holds TAP_CHARGES_ENDPOINT so four sites spell the host once; it makes no request at all',
        'app/Services/Modules/Concerns/SendsBenefitCharge.php' =>
            'POSTs TAP_CHARGES_ENDPOINT to CREATE a charge (GAP-138\'s shared transport for the three '
            . 'module overrides) and asks about none. The constant cannot tell create from read, so a '
            . 'creation site matches the third spelling and is declared here rather than narrowing the '
            . 'recogniser — the wider net plus an explicit exclusion is the direction that fails safe.',
    ];

    private function codeOf(string $relative): string
    {
        return $this->sourceWithoutComments($relative);
    }

    /** @return list<string> */
    private function appFiles(): array
    {
        $root = dirname(__DIR__, 3);
        $found = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/app')) as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $found[] = ltrim(str_replace($root, '', $file->getPathname()), '/');
            }
        }

        sort($found);

        return $found;
    }

    public function test_every_file_that_asks_tap_about_a_charge_is_declared_as_a_rail(): void
    {
        $files = $this->appFiles();

        $this->assertGreaterThan(
            500,
            count($files),
            'premise broken: app/ was barely walked, so "no undeclared rail" would be free'
        );

        $asking = [];

        foreach ($files as $relative) {
            if (isset(self::NOT_A_RAIL[$relative])) {
                continue;
            }

            $code = $this->codeOf($relative);

            foreach (self::LOOKUP_SPELLINGS as $spelling) {
                if (preg_match($spelling, $code) === 1) {
                    $asking[] = $relative;
                    break;
                }
            }
        }

        sort($asking);
        $declared = array_keys(self::RAILS);
        sort($declared);

        $this->assertSame(
            $declared,
            $asking,
            'The set of rails asking Tap whether a charge settled has changed. TapChargeCapture '
            . 'calls itself "the one capture predicate for EVERY tap-backed rail", so a rail that is '
            . 'not declared here is a completeness claim going stale — which is exactly how the '
            . 'storefront Tap arm (GAP-1182) stayed out of that class\'s own table while skipping '
            . 'its verification whenever tap_id was absent.'
        );
    }

    /**
     * THE SANITY CHECK THAT CAUGHT THE FIRST RECOGNISER. Each spelling must match at least one real
     * site, or it is a dead pattern giving a false sense of coverage — and the Benefit rail, which
     * uses NEITHER of the first two obvious spellings, must be matched by the census above.
     */
    public function test_each_lookup_spelling_matches_a_real_site(): void
    {
        $files = $this->appFiles();

        foreach (self::LOOKUP_SPELLINGS as $spelling) {
            $matched = [];

            foreach ($files as $relative) {
                if (preg_match($spelling, $this->codeOf($relative)) === 1) {
                    $matched[] = $relative;
                }
            }

            $this->assertNotEmpty(
                $matched,
                $spelling . ' matches nothing in app/. A dead pattern in a completeness census is '
                . 'worse than no pattern: it reads as coverage.'
            );
        }

        $this->assertSame(
            1,
            preg_match('#v2/charges/#', $this->codeOf('app/Http/Controllers/BenefitPaymentController.php')),
            'BenefitPaymentController no longer asks for a single charge by URL, so the spelling '
            . 'that was added to catch it is now carrying nothing — re-derive the set.'
        );
    }

    /**
     * EVERY DECLARED RAIL, NOT EVERY DECLARED FILE — and the difference is one file wide.
     *
     * ---------------------------------------------------------------------------------------------
     * THIS ASSERTED `preg_match(...) === 1` PER FILE, WHICH ONE MATCH SATISFIES. 2026-12-02.
     * ---------------------------------------------------------------------------------------------
     *
     * The table is keyed on FILES, for the reason it states — `PaymentController::getProductStatus()`
     * holds TWO rails and a method key would collapse them. But `preg_match()` stops at the first
     * hit and answers 1, so **deleting one of those two rails' `TapChargeCapture` call left this
     * case green**: the other arm's match satisfied the file. The class docblock's claim is *"every
     * rail that asks the question uses it"*, and for the two-rail file the census was answering a
     * narrower question than the sentence it was written to defend.
     *
     * So the declaration now carries a COUNT per file and this asserts it with `preg_match_all`.
     * The counts are measured, not inferred: 1, 2, 1, comment-stripped. The neighbours caught the
     * omission behaviourally (`TapStorefrontCaptureVerificationTest` drives the storefront arm and
     * `GAP-1182` is why it exists), so there was no hole in the product — what was missing was the
     * COMPLETENESS claim this file exists to make, which is the thing a census is for. Raised by an
     * independent review, found by reading the assertion rather than by anything going red. `GAP-445`.
     */
    public function test_every_declared_rail_decides_through_the_shared_predicate(): void
    {
        foreach (self::RAILS as $relative => [$expected, $why]) {
            $code = $this->codeOf($relative);

            $this->assertSame(
                $expected,
                preg_match_all('/TapChargeCapture::(isCaptured|isCapturedStatus)\s*\(/', $code),
                $relative . ' decides through TapChargeCapture ' . $expected . ' time(s) in the '
                . 'declaration and a different number in the source. A rail that asks Tap about a '
                . 'charge and does NOT decide through the shared predicate is the defect; a count '
                . 'that has GROWN is a new rail nobody declared. ' . $why
            );
        }
    }

    /**
     * AND NO RAIL SPELLS THE STATE ITSELF, which is the half that lets the one predicate drift back
     * into four. The literal belongs in one place.
     */
    public function test_no_rail_carries_its_own_copy_of_the_captured_literal(): void
    {
        foreach (array_keys(self::RAILS) as $relative) {
            $code = $this->codeOf($relative);

            $this->assertSame(
                0,
                preg_match_all('/[\'"]' . TapChargeCapture::CAPTURED . '[\'"]/', $code),
                $relative . ' spells the capture state itself. TapChargeCapture::CAPTURED is the '
                . 'one literal; a second copy is how the three rails came to disagree.'
            );
        }
    }

    /**
     * THE PREDICATE IS DEFAULT-DENY, asserted rather than read. A rail that hands it anything other
     * than a captured charge object must get `false`.
     *
     * @dataProvider refusedShapes
     */
    public function test_the_predicate_refuses_everything_that_is_not_a_captured_charge(string $label, $charge): void
    {
        $this->assertFalse(TapChargeCapture::isCaptured($charge), $label . ' was read as a capture');
    }

    /** @return array<string, array{0: string, 1: mixed}> */
    public static function refusedShapes(): array
    {
        return [
            'false' => ['false (getCharge()\'s answer for a null id)', false],
            'null' => ['null', null],
            'a string' => ['a bare string', 'CAPTURED'],
            'no status' => ['an object with no status', (object) ['id' => 'chg']],
            'a null status' => ['a null status', (object) ['status' => null]],
            'a true status' => ['a boolean status', (object) ['status' => true]],
            'lower case' => ['a lower-case status', (object) ['status' => 'captured']],
            'padded' => ['a padded status', (object) ['status' => ' CAPTURED ']],
            'authorised' => ['an authorised-not-captured status', (object) ['status' => 'AUTHORIZED']],
        ];
    }

    /** …and it accepts the one state that means the money was taken. */
    public function test_the_predicate_accepts_a_captured_charge(): void
    {
        $this->assertTrue(
            TapChargeCapture::isCaptured((object) ['status' => TapChargeCapture::CAPTURED]),
            'the predicate refuses a captured charge, so every case above passes vacuously'
        );
    }
}
