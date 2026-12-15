<?php

namespace Tests\Unit\Commerce;

use App\Http\Controllers\Concerns\GuardsGatewayReturn;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `B2` OF THE FOURTH INDEPENDENT FINANCIAL REVIEW — THE PAYMENT IDENTITY IS NORMALISED BY THE
 * GUARD, NOT BY A MIDDLEWARE THE GUARD DOES NOT OWN.
 * =================================================================================================
 *
 * WHY THIS FILE EXISTS AND WHY IT IS A UNIT TEST. The review predicted that a form feed on
 * `cpm_trans_id` would key the durable claim on a different value and let a fresh checkout replay
 * an old payment. **MEASURED, the prediction was refuted end to end:** all five padded respellings
 * (leading and trailing form feed, trailing NBSP, trailing ZWSP, leading BOM) were already refused
 * through the real cinetpay route.
 *
 * THE REASON IS NOT THE GUARD. Laravel's `TrimStrings` is GLOBAL middleware — index 5 of the
 * kernel's global stack, measured — and `Str::trim()` strips, from both ends, a class built from
 * THREE pieces and not two: `\s` (Unicode, because `/u` sets `PCRE2_UCP`), then
 * `Str::INVISIBLE_CHARACTERS`, then a literal `" \n\r\t\v\0"` through which U+0000 and nothing
 * else arrives. `TransformsRequest::clean()` covers the query bag, the JSON bag and the POST bag
 * and recurses into arrays, so khalti's nested `payload.token` is normalised too.
 * So the end-to-end cases passed for a reason OUTSIDE the control under test, which is one of the
 * four ways this project records a test passing for the wrong reason.
 *
 * That is not a safe place to leave a money control. `TrimStrings` can be removed from
 * `bootstrap/app.php`, skipped wholesale with `TrimStrings::skipWhen()`, or exempted per attribute
 * with `TrimStrings::except()` — the last of which already carries three names. Any of those would
 * silently reopen the bypass, and every test that covered it drove the full middleware stack, so
 * none of them would have said so.
 *
 * SO THE GUARD NORMALISES THE IDENTITY ITSELF, and this file drives
 * `GuardsGatewayReturn::gatewayTransactionIdentity()` on a `Request` built in memory — no kernel,
 * no middleware — so what is measured is the guard's own answer.
 */
class GatewayIdentityNormalisationTest extends TestCase
{
    use StripsSourceComments;

    /** The trait, with its two private readers exposed. Nothing else is touched. */
    private function guard(): object
    {
        return new class
        {
            use GuardsGatewayReturn;

            /** @return array{reference: string|null, unusable: bool} */
            public function identity(Request $request, string $gateway): array
            {
                return $this->gatewayTransactionIdentity($request, $gateway);
            }

            public function reference(Request $request, string $gateway): ?string
            {
                return $this->gatewayTransactionReference($request, $gateway);
            }

            /** A trait constant cannot be read as `Trait::CONST` (PHP 8.2), only through a user. */
            public function multiRailLabel(): string
            {
                return self::MULTI_RAIL_RETURN;
            }
        };
    }

    /** A request carrying exactly these inputs, with NO middleware anywhere near it. */
    private function request(array $input): Request
    {
        return Request::create('/x', 'POST', $input);
    }

    // ---------------------------------------------------------------------------------------------
    // the padding
    // ---------------------------------------------------------------------------------------------

    /**
     * @return array<string, array{0: string}>
     */
    public static function padding(): array
    {
        return [
            'a space' => [' '],
            'a tab' => ["\t"],
            'a newline' => ["\n"],
            'a carriage return' => ["\r"],
            'a NUL' => ["\0"],
            'a vertical tab' => ["\x0B"],
            'a FORM FEED — the one PHP\'s trim() default misses' => ["\x0C"],
            'a non-breaking space' => ["\u{00A0}"],
            'a soft hyphen' => ["\u{00AD}"],
            'a zero-width space' => ["\u{200B}"],
            'a zero-width non-joiner' => ["\u{200C}"],
            'a left-to-right mark' => ["\u{200E}"],
            'a narrow no-break space' => ["\u{202F}"],
            'a word joiner' => ["\u{2060}"],
            'an ideographic space' => ["\u{3000}"],
            'a byte-order mark' => ["\u{FEFF}"],
        ];
    }

    /**
     * Leading, trailing and both — because a one-sided pattern reads clean against a trailing-only
     * fixture, and the attacker chooses the side.
     */
    #[DataProvider('padding')]
    public function test_padding_on_either_end_names_the_same_payment(string $pad): void
    {
        $guard = $this->guard();

        foreach ([
            'trailing' => 'cinetpay-txn-fixed' . $pad,
            'leading' => $pad . 'cinetpay-txn-fixed',
            'both ends' => $pad . 'cinetpay-txn-fixed' . $pad,
            'doubled' => 'cinetpay-txn-fixed' . $pad . $pad,
        ] as $where => $value) {
            $identity = $guard->identity($this->request(['cpm_trans_id' => $value]), 'cinetpay');

            $this->assertSame('cinetpay-txn-fixed', $identity['reference'],
                "{$where} padding changed which payment the identity names, so the durable unique "
                . 'key and the cache key both key on an attacker-chosen respelling and a replay of '
                . 'this capture meets nothing.');
            $this->assertFalse($identity['unusable']);
        }
    }

    /** Interior characters are part of the value: stripping one would name a DIFFERENT payment. */
    public function test_an_interior_character_is_not_padding(): void
    {
        $identity = $this->guard()->identity(
            $this->request(['cpm_trans_id' => "cinetpay\u{200B}txn"]),
            'cinetpay'
        );

        $this->assertSame("cinetpay\u{200B}txn", $identity['reference'],
            'an interior character was stripped. The stored value is SHOWN to the merchant on the '
            . 'reconciliation screen and must stay what the gateway sent minus padding, or the '
            . 'screen cannot be reconciled against the gateway\'s own dashboard.');
    }

    /**
     * THE RATCHET, AND ITS ORACLE IS `Str::trim()` ITSELF -- NOT `Str::INVISIBLE_CHARACTERS`.
     *
     * **THE FIRST VERSION OF THIS CASE ASKED THE WRONG QUESTION AND READ GREEN AGAINST A CLASS
     * FOUR CODE POINTS SHORT.** It compared the guard against `Str::INVISIBLE_CHARACTERS`, which is
     * one of the THREE lists `Str::trim()` is built from, and a SUBSET of the thing being replaced
     * cannot tell you whether you have replaced it. Found by an independent review counting the
     * class code point by code point.
     *
     * READ THE METHOD, NOT ITS REPUTATION. `Str::trim()` with no charlist builds its class from
     * THREE pieces, and a draft of this file said TWO:
     *
     *     '~^[\s' . self::INVISIBLE_CHARACTERS . " \n\r\t\v\0" . ']+|...~u'
     *
     * `\s` under `/u` (which sets `PCRE2_UCP`, so `\s` is Unicode whitespace), then the constant,
     * then a literal `" \n\r\t\v\0"`. The third piece is not decoration: **U+0000 is reachable
     * through it and through nothing else** -- `\s` does not match NUL and the constant does not
     * name it -- so a two-piece description of this class is wrong about the one character a
     * payment reference is most likely to be padded with by a C string.
     *
     * MEASURED EXHAUSTIVELY, 2026-12-01, over **every code point from U+0000 to U+10FFFF** except
     * the surrogate range (not valid UTF-8, so `mb_chr` cannot build one and no request can carry
     * one). THE WHOLE OF UNICODE IS THE DOMAIN, because a stated-but-partial domain is the same
     * mistake in a smaller font, and the full sweep costs about a second:
     *
     *     stripped by BOTH                       65
     *     stripped by `Str::trim()`, NOT by this guard   0   <- the property, asserted below
     *     stripped by this guard, NOT by `Str::trim()`  27   <- deliberate, pinned by name below
     *
     * Of the 65, exactly FIVE are reachable only through `\s` -- U+000C FORM FEED, U+0085 NEL,
     * U+1680 OGHAM SPACE MARK, U+2028 LINE SEPARATOR, U+2029 PARAGRAPH SEPARATOR -- and U+000C was
     * the one that started this file, already covered by the guard's own `\x{0000}-\x{0020}` range.
     * The other four were the gap.
     *
     * DOES THE DIFFERENCE MATTER AT THE DOOR? MEASURED BEFORE IT WAS CHANGED, AND THE HONEST ANSWER
     * IS: NOT TODAY, AND THE GUARD IS STILL WRONG TO BE NARROWER. All three sources
     * `gatewayTransactionIdentity()` reads are `$request->input()`, and `TransformsRequest::clean()`
     * covers the query bag, the JSON bag and the POST bag, recursing into arrays -- so khalti's
     * nested `payload.token` included, a trailing U+2028 is removed by `TrimStrings` before the
     * handler runs, and `normalisedGatewayIdentity()` has exactly one call site. So the four were
     * LATENT, not live. They are widened anyway because the premise of this whole file is that the
     * guard does not depend on `TrimStrings` -- which `except()` (three names already),
     * `skipWhen()`, or an edit to `bootstrap/app.php` each undo -- and because every test that can
     * reach this line drives the method DIRECTLY, so a narrower guard would mean the direct-drive
     * tests assert a weaker property than the docblock claims. "Harmless through today's stack" is
     * not the same statement as "correct", and only one of the two is worth writing down.
     *
     * ONE DIRECTION IS A HARD ASSERTION, THE OTHER IS A PINNED SET. The guard must strip everything
     * `Str::trim()` strips (`$trimOnly` must be empty) and MAY be wider. It is wider, by 27 C0
     * controls and DEL, which are not whitespace in any list -- so that set is pinned BY NAME
     * rather than tolerated by a looser assertion. Only an edit to `IDENTITY_PADDING` can move it;
     * a framework change moves `$trimOnly` instead, and reddens.
     *
     * AND THE REFLECTED PATTERN IS CONFIRMED AGAINST THE REAL CALL. The sweep reads
     * `IDENTITY_PADDING` by reflection, which is cheap enough for 1.1M code points but is NOT the
     * method under test. So every code point the sweep classified as stripped -- all 92 of them --
     * is then driven through `identity()` itself, and a stated sample of ordinary characters is
     * driven through it too. The residual that leaves is narrow and stated: a live pattern stripping
     * some character `Str::trim()` also leaves alone, outside the sample, would not be seen here.
     * `test_an_interior_character_is_not_padding` is the case that covers over-stripping.
     */
    public function test_the_padding_class_still_covers_everything_str_trim_strips(): void
    {
        $this->assertTrue(method_exists(Str::class, 'trim'),
            'Str::trim() is gone, so this ratchet has no oracle. Re-derive the guard\'s padding '
            . 'class from whatever the framework normalises with now, before deleting this case.');

        $pattern = $this->reflectedPaddingPattern();
        $guard = $this->guard();

        $both = [];
        $trimOnly = [];
        $guardOnly = [];

        for ($codePoint = 0x0000; $codePoint <= 0x10FFFF; $codePoint++) {
            if ($codePoint >= 0xD800 && $codePoint <= 0xDFFF) {
                continue; // a lone surrogate is not valid UTF-8; no request can carry one.
            }

            $character = mb_chr($codePoint, 'UTF-8');

            if ($character === false) {
                continue;
            }

            $byTrim = Str::trim('ref' . $character) === 'ref';
            $byGuard = preg_replace($pattern, '', 'ref' . $character) === 'ref';

            if ($byTrim && $byGuard) {
                $both[] = $codePoint;
            } elseif ($byTrim) {
                $trimOnly[] = $codePoint;
            } elseif ($byGuard) {
                $guardOnly[] = $codePoint;
            }
        }

        /*
         * THE PREMISE, AND IT IS NOT DECORATION: a sweep that found nothing -- a `mb_chr` that
         * answers false, a `Str::trim()` that strips nothing, a pattern that matches nothing --
         * would satisfy the emptiness assertion below by comparing against an empty world.
         */
        $this->assertGreaterThanOrEqual(60, count($both),
            'PREMISE: only ' . count($both) . ' code points in the whole of Unicode are stripped by '
            . 'BOTH Str::trim() and this guard, against 65 measured on 2026-12-01. The sweep is '
            . 'reading almost nothing, so the assertions below are about almost nothing.');

        $this->assertSame([], array_map($this->asCodePointLabel(), $trimOnly),
            'Str::trim() strips these and GuardsGatewayReturn::IDENTITY_PADDING does not, so a '
            . 'leading or trailing one of them keys the durable unique index and the cache key on a '
            . 'different value than the same payment spelled without it -- the B2 bypass, through a '
            . 'character nobody enumerated. The guard must not depend on TrimStrings being in the '
            . 'stack; that dependency is the whole reason this file exists.');

        /*
         * THE DELIBERATE EXTRA WIDTH, PINNED BY NAME. These are the C0 controls that are not
         * whitespace, plus DEL. A control byte cannot be part of a gateway's identifier and can pad
         * one, so the guard strips them and `Str::trim()` does not. A framework change cannot move
         * this set -- only an edit to IDENTITY_PADDING can -- so it is asserted exactly.
         */
        $expectedGuardOnly = array_merge(
            range(0x0001, 0x0008),  // SOH..BS       (U+0009 TAB is whitespace and is in `both`)
            range(0x000E, 0x001F),  // SO..US        (U+000A..U+000D are whitespace)
            [0x007F]                // DEL
        );

        $this->assertSame(
            array_map($this->asCodePointLabel(), $expectedGuardOnly),
            array_map($this->asCodePointLabel(), $guardOnly),
            'the set this guard strips and Str::trim() does not has changed. That is information, '
            . 'not automatically a defect: the guard is ALLOWED to be wider. But it is wider by a '
            . 'deliberate 27 code points (the non-whitespace C0 controls and DEL) and nothing else, '
            . 'so a change here means either IDENTITY_PADDING was edited or the framework stopped '
            . 'stripping something it used to. Read which before editing this list.'
        );

        /*
         * AND THE REFLECTED PATTERN IS NOT THE METHOD UNDER TEST. Every code point the sweep
         * classified as padding is driven through `identity()` itself, so a pattern read by
         * reflection that is not the one the guard uses fails here rather than passing above.
         */
        $disagreed = [];

        foreach (array_merge($both, $guardOnly) as $codePoint) {
            $character = mb_chr($codePoint, 'UTF-8');

            foreach (['ref' . $character, $character . 'ref'] as $value) {
                if ($guard->identity($this->request(['cpm_trans_id' => $value]), 'cinetpay')['reference'] !== 'ref') {
                    $disagreed[] = sprintf('U+%04X', $codePoint);
                }
            }
        }

        $this->assertSame([], array_values(array_unique($disagreed)),
            'the sweep read IDENTITY_PADDING by reflection and classified these as padding, but '
            . 'gatewayTransactionIdentity() does not strip them. The reflected pattern is therefore '
            . 'NOT the one the guard applies, and the sweep above measured a constant nobody uses.');

        /*
         * THE OTHER HALF OF THAT CONFIRMATION: ordinary characters must survive. A stated sample,
         * because 1.1M calls through a Request object is not a test, it is a build step.
         */
        foreach (['A', 'z', '0', '-', '_', "\u{00E9}", "\u{0640}", "\u{3131}", "\u{1F600}"] as $ordinary) {
            $this->assertSame('ref' . $ordinary . 'ref',
                $guard->identity($this->request(['cpm_trans_id' => 'ref' . $ordinary . 'ref']), 'cinetpay')['reference'],
                'an ordinary character was treated as padding, so the guard strips more than the '
                . 'framework and the stored reference no longer matches the gateway\'s own.');
        }
    }

    /**
     * THE SENTENCE THREE DOCBLOCKS QUOTED IS IN NO TEST, SO IT IS MEASURED HERE INSTEAD.
     * ============================================================================================
     *
     * "Twenty-odd rails reach this handler without a `tap_id`" was written in quotation marks in
     * three places and attributed to `BenefitChargeClaimTest` -- first to
     * `test_a_blank_charge_id_is_treated_as_absent`, then, when a review caught that, to its
     * neighbour `test_a_return_with_no_charge_id_mints_no_claim`. **The string is in NEITHER, nor
     * anywhere else in that file.** Both attributions were fabricated; the second was the
     * CORRECTION of the first and was wrong in the same way. A quotation whose source is misnamed
     * is worse than no citation, because a reader who greps for it finds the quoting sites and
     * concludes the quote is real.
     *
     * THE CLAIM ITSELF WAS SOUND AND IS NOW A NUMBER. `PaymentController::getProductStatus()`
     * claims under the single label `storefront-return`, and `gatewayTransactionIdentity()` reads
     * `tap_id` for that label. Measured by parsing `PaymentService` and attributing every
     * `store.payment.status` route reference to its enclosing method: **28 distinct `process*`
     * methods return the shopper there**, and only `processTap` and `processBenefit` supply a
     * `tap_id`, so **26 reach the handler without one**. Refusing an absent or blank reference on
     * that label would therefore refuse 26 live rails -- which is what the suite said when it was
     * tried, and the reason the three-valued answer exists.
     *
     * WHY IT IS PINNED RATHER THAN LEFT IN PROSE: it is a round number in a docblock that argues
     * for a payment behaviour, and this project has had eleven of those go stale. A figure that
     * something checks can be quoted; one that nothing checks is how "twenty-odd" survived.
     *
     * READ WITH COMMENTS STRIPPED, because this very docblock names the route and the methods.
     */
    public function test_the_shared_return_label_serves_many_rails_and_most_send_no_reference(): void
    {
        $source = $this->sourceWithoutComments('app/Services/PaymentService.php');

        $returners = [];
        $method = null;

        foreach (explode("\n", $source) as $line) {
            if (preg_match('/function\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $line, $m)) {
                $method = $m[1];
            }

            if ($method !== null && (str_contains($line, "'store.payment.status'") || str_contains($line, '"store.payment.status"'))) {
                $returners[$method] = true;
            }
        }

        $returners = array_keys($returners);
        sort($returners);

        /* THE PREMISE: a parse that found no method at all would satisfy any count below. */
        $this->assertGreaterThan(20, count($returners),
            'PREMISE: only ' . count($returners) . ' methods in PaymentService were found returning '
            . 'to store.payment.status, against 28 measured on 2026-12-01. Either the route name '
            . 'changed or the method parse stopped working, and the figures below mean nothing.');

        $this->assertCount(28, $returners,
            'the number of PaymentService methods returning the shopper to store.payment.status has '
            . 'changed. That is the population the shared `storefront-return` claim serves, and the '
            . "docblocks of GuardsGatewayReturn quote it. Re-read and re-quote.\n  "
            . implode("\n  ", $returners));

        /*
         * AND THE TWO THAT SUPPLY A REFERENCE. `tap_id` is the field
         * `gatewayTransactionIdentity()` reads for this label, so these are the only rails for
         * which a reference is expected; every other one of the 28 arrives without it.
         */
        $withReference = array_values(array_filter(
            $returners,
            static fn (string $m): bool => in_array($m, ['processTap', 'processBenefit'], true)
        ));

        $this->assertSame(['processBenefit', 'processTap'], $withReference,
            'the rails that supply a tap_id are no longer exactly processTap and processBenefit, so '
            . 'the count of rails arriving WITHOUT a reference is no longer 26 and the three-valued '
            . 'answer\'s justification needs re-reading.');

        $this->assertSame(26, count($returners) - count($withReference),
            'the figure the guard\'s docblocks quote -- 26 of 28 rails reach the shared return '
            . 'without a reference -- no longer holds.');

        /* THE LABEL IS WHAT THE GUARD READS `tap_id` FOR, so the two halves are about one thing. */
        $guard = $this->guard();

        $this->assertSame('ref',
            $guard->identity($this->request(['tap_id' => 'ref']), $guard->multiRailLabel())['reference'],
            'the multi-rail label no longer reads tap_id, so the population above is not the '
            . 'population this case is about.');
        $this->assertSame(
            ['reference' => null, 'unusable' => false],
            $guard->identity($this->request([]), $guard->multiRailLabel()),
            'a multi-rail return with no tap_id is no longer ABSENT, which is the answer 26 of the '
            . '28 rails depend on.');
    }

    /**
     * THE PADDING CLASS COMPILES, AND THAT IS NOT A PEDANTIC CASE -- IT IS THE ONE WAY AN EDIT TO
     * `IDENTITY_PADDING` CAN DOWNGRADE EVERY PAYMENT KEY WITHOUT FAILING ANYTHING.
     * ============================================================================================
     *
     * Raised by the authorization self-review of this change against
     * `.claude/agents/tenant-authz-reviewer.md` shape 6 (order, payment and account ownership),
     * because this change EDITS that constant and nothing asserted that it still compiles.
     *
     * `normalisedGatewayIdentity()` reads:
     *
     *     $trimmed = preg_replace($pattern, '', $raw);
     *     return is_string($trimmed) ? $trimmed : '';
     *
     * The `null` branch exists for MALFORMED UTF-8, which is correct and is pinned elsewhere. But
     * `preg_replace` also returns `null` when the PATTERN DOES NOT COMPILE -- an unbalanced brace,
     * a stray `]`, a `\x{...}` above U+10FFFF, a mistyped range -- and that failure is
     * INDISTINGUISHABLE from the malformed-input one at the call site. The consequence is not a
     * crash: every reference, however well-formed, would normalise to `''`, read as ABSENT, and
     * the claim would quietly fall back to the checkout nonce alone for EVERY gateway return. The
     * payment half of the key would be gone and no test that only drives padded values would
     * notice, because they would all still "strip correctly" -- to nothing.
     *
     * So the compile is asserted directly, on a reference carrying no padding at all, and
     * `preg_last_error()` is read rather than inferred.
     */
    public function test_the_padding_class_compiles_so_a_mistyped_edit_cannot_blank_every_reference(): void
    {
        $guard = $this->guard();

        $identity = $guard->identity($this->request(['cpm_trans_id' => 'CINETPAY-TXN-0001']), 'cinetpay');

        $this->assertSame('CINETPAY-TXN-0001', $identity['reference'],
            'a reference with NO padding did not survive normalisation. If IDENTITY_PADDING no '
            . 'longer compiles, preg_replace returns null for every input and the guard reads every '
            . 'reference as ABSENT -- so every gateway return would key on the checkout nonce '
            . 'alone and the payment half of the claim would be silently gone.');

        $this->assertSame(PREG_NO_ERROR, preg_last_error(),
            'the last PCRE call left an error (' . preg_last_error_msg() . '). The padding class is '
            . 'built by concatenation across eleven source lines, so a mistyped edit is a compile '
            . 'failure that degrades every payment key rather than failing loudly.');

        /* AND THE SAME FOR THE OTHER TWO RAILS, since each reads a different field. */
        $this->assertSame('tap_live_0001',
            $guard->identity($this->request(['tap_id' => 'tap_live_0001']), $guard->multiRailLabel())['reference']);
        $this->assertSame('khalti-token-0001',
            $guard->identity($this->request(['payload' => ['token' => 'khalti-token-0001']]), 'khalti')['reference']);
        $this->assertSame(PREG_NO_ERROR, preg_last_error());
    }

    /** `U+XXXX`, so a failure message names code points and not raw invisible bytes. */
    private function asCodePointLabel(): callable
    {
        return static fn (int $codePoint): string => sprintf('U+%04X', $codePoint);
    }

    /**
     * The guard's padding pattern, built from the trait constant by reflection.
     *
     * Read from the TRAIT and not retyped: a copy here would be a second list to keep in step, and
     * the whole defect this file records is two lists drifting apart.
     */
    private function reflectedPaddingPattern(): string
    {
        $padding = (new \ReflectionClass(GuardsGatewayReturn::class))->getConstant('IDENTITY_PADDING');

        $this->assertIsString($padding,
            'GuardsGatewayReturn::IDENTITY_PADDING could not be read, so this ratchet has nothing '
            . 'to compare. It was renamed or removed; find what normalises the identity now.');

        return '/^[' . $padding . ']+|[' . $padding . ']+$/u';
    }

    /**
     * And the four that were missing, by name, so the regression has a case of its own rather than
     * living only inside a 12,000-code-point loop whose failure message is a list.
     *
     * @return array<string, array{0: int, 1: string}>
     */
    public static function theFourThatWereMissing(): array
    {
        return [
            'U+0085 NEL' => [0x0085, 'NEL'],
            'U+1680 OGHAM SPACE MARK' => [0x1680, 'OGHAM SPACE MARK'],
            'U+2028 LINE SEPARATOR' => [0x2028, 'LINE SEPARATOR'],
            'U+2029 PARAGRAPH SEPARATOR' => [0x2029, 'PARAGRAPH SEPARATOR'],
        ];
    }

    #[DataProvider('theFourThatWereMissing')]
    public function test_the_four_code_points_the_old_oracle_could_not_see(int $codePoint, string $name): void
    {
        $character = mb_chr($codePoint, 'UTF-8');
        $guard = $this->guard();

        // PREMISE: the dependency really does strip it, or this is not the class of defect found.
        $this->assertSame('ref', Str::trim('ref' . $character),
            $name . ': Str::trim() no longer strips it, so the guard is no longer narrower than '
            . 'the dependency by this character and this case is about nothing.');

        foreach (['trailing' => 'ref' . $character, 'leading' => $character . 'ref'] as $where => $value) {
            $this->assertSame('ref', $guard->identity($this->request(['cpm_trans_id' => $value]), 'cinetpay')['reference'],
                $name . ' as ' . $where . ' padding changed which payment the identity names.');
        }
    }

    // ---------------------------------------------------------------------------------------------
    // the three-valued answer
    // ---------------------------------------------------------------------------------------------

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function unusableValues(): array
    {
        return [
            'an array' => [['cinetpay-txn-fixed']],
            'a nested array' => [[['x']]],
            'a bool' => [true],
            /*
             * AN EMPTY STRING AND A PADDING-ONLY VALUE ARE NOT HERE. Refusing them was measured
             * WRONG by `BenefitChargeClaimTest::test_a_blank_charge_id_is_treated_as_absent`. The
             * REASON is not a quotation from that file -- "twenty-odd rails" was attributed to it
             * twice and is in neither case; see
             * `test_the_shared_return_label_serves_many_rails_and_most_send_no_reference`, which
             * measures it at 26 of 28. A blank is what those rails send. They are ABSENT, asserted
             * below.
             */
        ];
    }

    /**
     * A FIELD THAT IS PRESENT AND UNUSABLE IS NOT "NO IDENTITY". Reading it as "no identity" let
     * the claim fall back to the checkout nonce, which a FRESH checkout supplies afresh — so
     * `cpm_trans_id[]=x` turned the payment key off for the attacker's own replay.
     *
     * @param  mixed  $value
     */
    #[DataProvider('unusableValues')]
    public function test_a_present_but_unusable_field_is_unusable_and_not_absent($value): void
    {
        $identity = $this->guard()->identity($this->request(['cpm_trans_id' => $value]), 'cinetpay');

        $this->assertNull($identity['reference']);
        $this->assertTrue($identity['unusable'],
            'a present but unusable payment identity reported as "no identity", which is the '
            . 'answer that lets the claim rest on a fresh checkout nonce alone.');
    }

    /**
     * MALFORMED UTF-8 IS UNUSABLE TOO. Found by `N5` of
     * `tests/Support/bin/mutate-b2-identity-and-finding4.py`, which made the normaliser fall back
     * to a byte `trim()` on a subject `preg_replace` refuses and SURVIVED: such a value cannot be
     * stored in the `utf8mb4` column the key lives in, so on MariaDB (production) the insert
     * raises a `QueryException` that `GatewayReference::claimState()` classifies as
     * `CLAIM_UNPROTECTED_STORE_FAULT` and FAILS OPEN -- the same hole by another door, reachable
     * by a caller who chooses the bytes.
     *
     * NOT A DATA SET, deliberately: PHPUnit prints a failing case's argument, and raw `\xFF` bytes
     * in that output break the mutation runner's own UTF-8 decode of the child process. The bytes
     * are built here and never interpolated into a message.
     */
    public function test_a_malformed_utf8_reference_is_unusable(): void
    {
        $identity = $this->guard()->identity(
            $this->request(['cpm_trans_id' => "ref\xFF\xFEerence"]),
            'cinetpay'
        );

        /* assertTrue, not assertNull: a failing assertNull PRINTS the actual value, and raw \xFF
           bytes in PHPUnit's output break the mutation runner's UTF-8 decode of the child
           process. The bytes never leave this method. */
        $this->assertTrue($identity['reference'] === null,
            'a reference carrying bytes that are not valid UTF-8 was keyed on. It cannot round-trip '
            . 'through the utf8mb4 column the durable key lives in, and on MariaDB the insert '
            . 'fails open as CLAIM_UNPROTECTED_STORE_FAULT.');
        $this->assertTrue($identity['unusable'] === false,
            'malformed UTF-8 REFUSED the return. Degrading to "no reference" already closes the '
            . 'store-fault door -- no key is taken, so the bytes never reach the insert -- and '
            . 'refusing would refuse a delivery on a rail that legitimately sends no reference.');
    }

    /**
     * AN ABSENT FIELD IS *NOT* UNUSABLE, AND THAT IS A DISPOSITION WITH A MEASUREMENT BEHIND IT.
     *
     * The review's root cause reads "the field is absent or oddly typed", and refusing on absence
     * was implemented first. It was withdrawn for a reason the suite found:
     * `self::MULTI_RAIL_RETURN` is a RAIL, not a gateway -- `PaymentController::getProductStatus()`
     * claims under the one label `storefront-return` and serves PhonePe, toyyibpay, Tap and
     * benefit, and only the last two carry `tap_id`. Refusing on absence would have refused
     * **every PhonePe and toyyibpay payment in production**.
     *
     * So absence keeps today's answer -- no reference, claim on the nonce -- and the bypass that
     * leaves open is PINNED, not hidden, by
     * `GatewayReturnDurableClaimTest::test_pin_a_fresh_checkout_that_omits_the_payment_identity_is_still_admitted`.
     *
     * THE LINE IS PRESENCE, NOT EMPTINESS: a field that is THERE must be usable, because
     * `cpm_trans_id=` and `cpm_trans_id[]=x` are deliveries a gateway does not make.
     */
    public function test_an_absent_field_is_not_unusable_because_one_rail_serves_many_payment_types(): void
    {
        $guard = $this->guard();

        foreach (['cinetpay', 'khalti', $guard->multiRailLabel()] as $gateway) {
            $identity = $guard->identity($this->request([]), $gateway);

            $this->assertNull($identity['reference'], $gateway . ': an absent field produced a reference.');
            $this->assertFalse($identity['unusable'],
                $gateway . ': an ABSENT reference field was reported unusable, which refuses the '
                . 'return. On the shared `storefront-return` rail that refuses every PhonePe and '
                . 'toyyibpay payment, because only Tap and benefit carry `tap_id`.');
        }
    }

    /**
     * A BLANK FIELD IS ABSENT TOO, AND A REFUSAL HERE WAS MEASURED WRONG.
     *
     * The first version of this fix refused a present-but-empty reference on the argument that
     * `cpm_trans_id=` is the omission bypass under another spelling. It is -- and refusing it
     * reddened `BenefitChargeClaimTest::test_a_blank_charge_id_is_treated_as_absent`.
     *
     * **AND THE SENTENCE GIVING THE REASON WAS A FABRICATED QUOTATION, TWICE.** "Twenty-odd rails
     * reach this handler without a `tap_id`" was written in quotation marks and attributed first
     * to that failing case's own docblock and then -- as the CORRECTION of that -- to its
     * neighbour `test_a_return_with_no_charge_id_mints_no_claim`. It is in NEITHER, and nowhere
     * else in `BenefitChargeClaimTest`. A quotation whose source is misnamed is worse than no
     * citation: a reader greps it, finds only the quoting sites, and takes the quote for real. The
     * figure is now MEASURED by
     * `test_the_shared_return_label_serves_many_rails_and_most_send_no_reference` -- **26 of 28
     * rails** returning to `store.payment.status` carry no `tap_id`. A blank is what those rails
     * send on the shared `storefront-return` label, so refusing it refuses live PhonePe and
     * toyyibpay payments.
     *
     * A blank mints NO KEY either, which that test had already pinned for the absent case: an
     * empty reference shared by every rail would make the platform refuse its own second order.
     *
     * The omission bypass -- in either spelling -- is therefore left open and PINNED, not closed.
     */
    public function test_a_blank_field_is_treated_as_absent_and_not_as_a_refusal(): void
    {
        $guard = $this->guard();

        foreach (['', '   ', "\x0C\u{200B} "] as $blank) {
            foreach (['cinetpay', $guard->multiRailLabel()] as $gateway) {
                $identity = $guard->identity($this->request(['cpm_trans_id' => $blank, 'tap_id' => $blank]), $gateway);

                $this->assertNull($identity['reference'],
                    $gateway . ': a blank reference minted a key. Every rail on the shared return '
                    . 'that carries no reference would then share one key and the platform would '
                    . 'refuse its own second order.');
                $this->assertFalse($identity['unusable'],
                    $gateway . ': a BLANK reference field refused the return. Twenty-odd rails '
                    . 'reach the shared return without one; a blank is what they send.');
            }
        }
    }

    /**
     * THE OTHER DIRECTION, and it is the one that would break live payments if it were wrong: a
     * gateway that sends NO transaction identifier expects none, so nothing about its return is
     * unusable and it keys on the checkout nonce exactly as it always has.
     *
     * The list is the five of the eight guarded returns that supply nothing — four that the
     * durable claim covers plus `nmi`, which it does not.
     *
     * @return array<string, array{0: string}>
     */
    public static function gatewaysThatSendNoReference(): array
    {
        return [
            'authorizenet' => ['authorizenet'],
            'easebuzz' => ['easebuzz'],
            'paiementpro' => ['paiementpro'],
            'payu' => ['payu'],
            'nmi' => ['nmi'],
        ];
    }

    #[DataProvider('gatewaysThatSendNoReference')]
    public function test_a_gateway_that_sends_no_reference_is_not_refused_for_lacking_one(string $gateway): void
    {
        $identity = $this->guard()->identity($this->request([]), $gateway);

        $this->assertNull($identity['reference']);
        $this->assertFalse($identity['unusable'],
            "{$gateway} reads no transaction identifier from its return at all, so a delivery "
            . 'without one must NOT be refused — that would refuse every payment on this gateway. '
            . 'The refusal is only for the three that do send one.');
    }

    /** Khalti's is nested, which is the half a non-recursing normaliser would miss. */
    public function test_khaltis_nested_token_is_normalised_too(): void
    {
        $identity = $this->guard()->identity(
            $this->request(['payload' => ['token' => "khalti-token-fixed\x0C"]]),
            'khalti'
        );

        $this->assertSame('khalti-token-fixed', $identity['reference']);
        $this->assertFalse($identity['unusable']);
    }

    /** A non-array payload carries no token, which is the pre-existing reading and is preserved. */
    public function test_a_khalti_payload_that_is_not_an_array_carries_no_token(): void
    {
        $identity = $this->guard()->identity(
            $this->request(['payload' => 'khalti-token-fixed']),
            'khalti'
        );

        $this->assertNull($identity['reference']);
        $this->assertTrue($identity['unusable'],
            'khalti sends its token inside `payload`, so a scalar `payload` is a delivery whose '
            . 'identity cannot be read — unusable, not absent.');
    }

    /** An integer reference is a legitimate shape and must survive. */
    public function test_an_integer_reference_is_usable(): void
    {
        $identity = $this->guard()->identity($this->request(['cpm_trans_id' => 1234567]), 'cinetpay');

        $this->assertSame('1234567', $identity['reference']);
        $this->assertFalse($identity['unusable']);
    }

    /**
     * The accessor the censuses and three docblocks name still answers the reference and nothing
     * else, so the three-valued read did not change what any existing caller sees.
     */
    public function test_the_accessor_still_answers_only_the_reference(): void
    {
        $guard = $this->guard();

        $this->assertSame('cinetpay-txn-fixed',
            $guard->reference($this->request(['cpm_trans_id' => "  cinetpay-txn-fixed\x0C"]), 'cinetpay'));
        $this->assertNull($guard->reference($this->request(['cpm_trans_id' => ['x']]), 'cinetpay'));
        $this->assertNull($guard->reference($this->request([]), 'paiementpro'));
    }
}
