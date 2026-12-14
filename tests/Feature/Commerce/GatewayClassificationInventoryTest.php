<?php

namespace Tests\Feature\Commerce;

use App\Payments\PaymentTypeLabel;
use App\Payments\RetiredGateways;
use App\Services\PaymentVerificationService;
use RuntimeException;
use Tests\Support\ScansPhpMethods;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `P04-P5-01` / GAP-136 -- THE GATEWAY CLASSIFICATION TABLE, AND THE CODE IT CLAIMS TO DESCRIBE.
 * =================================================================================================
 *
 * The deliverable is `docs/development/phase-4/PHASE-04-P5-01-GATEWAY-CLASSIFICATION.md`: one row
 * per payment type, saying whether its capture is verified, whether the amount is reconciled, what
 * stops a replay, which test drives it, and -- the distinction the requirement actually turns on --
 * whether a missing verification is EXTERNALLY BLOCKED on a provider credential or is simply absent.
 *
 * A TABLE THAT CAN ROT SILENTLY IS WORTH MUCH LESS THAN THE RATCHET, which is why this file exists
 * and why it is TWO-DIRECTIONAL in every assertion it makes. One direction alone always fails the
 * same way: "every row still exists" lets a new gateway be integrated with no row and nobody
 * noticing, and "every gateway has a row" lets the document accumulate rows for providers that were
 * removed. Both are the same failure -- the document and the code disagree -- so both are failures
 * here. The shape is `SecurityLogInventoryTest` and `RawQueryTenancyInventoryTest`.
 *
 * WHAT IS RE-DERIVED RATHER THAN TRUSTED. Nothing in the document is taken as input to its own
 * check. The payment-type population is re-measured from the four first-party registries; the
 * verification paths are re-censused from `recordVerification()` call sites; the retired set, the
 * amount-enforced set, the offline set and the COD set are read from the constants; every cited
 * `file:line` is re-read; and the derivation the table describes is EXECUTED, not read.
 *
 * ===============================================================================================
 *  EVERY CENSUS HERE IS COMMENT-STRIPPED AND LINE-SCOPED, AND THAT IS LOAD-BEARING.
 * ===============================================================================================
 *
 * `CLAUDE.md` section 3: a census that reads comments can be satisfied -- or broken -- by prose
 * ABOUT the thing it measures, and this codebase has been bitten at least five times. These files
 * are the worst case for it:
 *
 *   - `PaymentVerificationService`'s own comments name `nmi`, `khalti`, `pos`, `cod` and
 *     `recordVerification()` repeatedly while explaining why each is or is not enrolled;
 *   - `PaiementProPaymentController::getProductStatus()` contains the literal string
 *     `recordVerification()` inside a 70-line comment explaining that this handler deliberately
 *     does NOT call it, and the comment-stripped body contains no such call at all. A
 *     census that read comments would classify PaiementPro as verified -- and an existing
 *     document in this repository does exactly that, which is recorded in the document's
 *     section 8;
 *   - `AuthorizeNetPaymnetController::getOrderPaymentStatus()` and
 *     `KhaltiPaymnetController::getOrderPaymentStatus()` both name `recordVerification()` in prose
 *     about where the call must NOT be placed;
 *   - `PaymentController::whatsapp()` says "no `claimGatewayReturn`, no `Cache::lock`, no
 *     `Cache::add`" -- a sentence that would satisfy a grep for all three.
 *
 * THOSE FOUR WERE `file:line` UNTIL 2026-12-02 AND THREE OF THEM WERE ALREADY WRONG, which is the
 * argument for this whole change in miniature. Measured: `PaiementProPaymentController.php:315`
 * still landed on its comment, but `AuthorizeNetPaymnetController.php:1183` had drifted onto prose
 * about `getErrors()`/`getMessages()`, `KhaltiPaymnetController.php:1037` onto a different
 * sentence, and `PaymentController.php:5303` onto a BLANK LINE. (Where each sentence really is now
 * is NOT written here: a correction that records the new line number is the shape this file's
 * section 5 docblock records going stale "once by the edit correcting it". The member keys above
 * are where to look.) Nothing asserted them,
 * because they are prose in a docblock -- the silent half of the population the census counted at
 * 147 hard-stale citations across 104 test files. A member key cannot land on a blank line.
 *
 * So: `sourceWithoutComments()` everywhere, and every `file:line` assertion reads THAT ONE LINE
 * rather than the file, because an assertion over a whole 5,500-line controller answers "does this
 * string exist anywhere" and a mutation that moves a call survives it.
 *
 * WHY THIS IS A Feature TEST AND NEEDS THE CONTAINER. Two of its assertions execute rather than
 * read: `PaymentSettingController::getPaymentGateways()` is instantiated, and
 * `resolveOrderPaymentStatus()` is called for a representative of every classification term so the
 * table cannot describe a behaviour the service no longer has. The service writes a log line on
 * every branch, which needs a booted application.
 */
class GatewayClassificationInventoryTest extends TestCase
{
    use ScansPhpMethods;
    use StripsSourceComments;

    private const DOC = 'docs/development/phase-4/PHASE-04-P5-01-GATEWAY-CLASSIFICATION.md';

    /**
     * The six terms the classification column may hold.
     *
     * `GUARDED, UNVERIFIED` has zero members today and is kept deliberately: the next gateway to
     * gain a verification path without a test must land in it VISIBLY rather than be filed as
     * verified. `NO GATEWAY` is the sixth term the document discloses and justifies -- the five the
     * requirement names are exact for a gateway, and calling cash in a courier's hand "a gateway
     * with no verification path" would make the document's most important number wrong by seven.
     */
    private const TERMS = [
        'VERIFIED',
        'GUARDED, UNVERIFIED',
        'EXTERNALLY BLOCKED',
        'RETIRED',
        'NO VERIFICATION PATH',
        'NO GATEWAY',
    ];

    /** The tally section 4 of the document publishes. Asserted, so the prose cannot drift. */
    private const EXPECTED_TALLY = [
        /*
         * 44 / 3 UNTIL 2026-12-14 -- `GAP-483`. `paypal` moved from NO VERIFICATION PATH to
         * VERIFIED: the storefront leg created a PayPal order with `intent: CAPTURE` and never
         * captured it, so nobody was ever charged, and the capture is now taken and recorded when
         * the store's own `paypal_mode` is `sandbox`. The owner's ruling keeps the live half
         * disabled -- *"Complete PayPal capture safely in sandbox; keep unverified production
         * payment functionality disabled"* -- which is why the document states the limit in the
         * blocker column and in its section 4.6 rather than in the term. Driven to a Paid order by
         * `PaypalStorefrontCaptureTest::test_a_captured_order_is_recorded_paid()`, which is
         * section 2.4's definition of VERIFIED.
         */
        'NO VERIFICATION PATH' => 43,
        'NO GATEWAY' => 7,
        'VERIFIED' => 4,
        'RETIRED' => 2,
        'EXTERNALLY BLOCKED' => 1,
        'GUARDED, UNVERIFIED' => 0,
    ];

    /** The three terms that REQUIRE a verification path to exist for that payment type. */
    private const TERMS_REQUIRING_A_PATH = ['VERIFIED', 'GUARDED, UNVERIFIED', 'EXTERNALLY BLOCKED'];

    /**
     * THE ONLY TWO THINGS A GATEWAY'S OWN CODE DOES ON THE RETURN, with the counts section 4.5 of
     * the document publishes. Both halves are asserted against the parsed column in BOTH
     * directions, so a 15th own-check cell, a lost one, or a row re-noted from one class to the
     * other fails here rather than leaving that section's prose wrong.
     *
     * The note was FREE TEXT until 2026-12-02 and nothing read it -- nothing read the file or the
     * line either, which is how four of the twelve distinct citations came to be pointing at
     * comment prose and at an array key in a payload. See the document's section 7.3.
     */
    private const OWN_CHECK_NOTES = [
        /*
         * 7 UNTIL 2026-12-02. `tap`'s storefront block moved out of this class and into the one
         * below when `GAP-1182` made it fail closed, and this ratchet is what required the move to
         * be a deliberate edit of the document's section 4.5 rather than a sentence going stale.
         * The failure message two methods down anticipated exactly this: *"saying 'answer
         * discarded' about a gateway that now verifies is as wrong as one saying the opposite."*
         */
        'provider call, answer discarded' => 6,

        /*
         * THE THIRD NOTE, WITH ONE ROW IN IT, AND IT IS A DIFFERENT CLAIM FROM THE OTHER TWO: the
         * gateway's own code asks the provider AND refuses the return on the answer — but still
         * records nothing, so the row stays `NO VERIFICATION PATH`. Both halves have to be sayable
         * at once or a reader cannot tell "no control" from "a control with no PAID half", which is
         * the whole distinction `GAP-1182` turned on.
         */
        'provider call, answer refuses' => 1,

        'request field only' => 7,
    ];

    /**
     * And the rows with no gateway-owned code on the return at all. 6 + 1 + 7 + 29 = 43, which is
     * the arithmetic section 4.5 states. **30 until 2026-12-14**, when `paypal` left this class for
     * VERIFIED (`GAP-483`): it had no gateway-owned code on the return because the leg took no
     * capture at all, and it now has a recorded one, so it is counted by the constant above
     * instead. That section keeps 7 + 7 + 30 as its own recorded history. Without this third
     * figure the two above could both hold while a row quietly lost its citation and became a
     * dash.
     */
    private const OWN_CHECK_ABSENT = 29;

    /**
     * THE DERIVATION, AND ITS THREE BRANCHES, AS THE DOCUMENT NOW CITES THEM.
     *
     * All three branches live in ONE method, which is precisely why the conversion from line keys
     * could not stop at the method: `PaymentVerificationService.php:265`, `:303` and `:339` became
     * one key, and three rows that say DIFFERENT things -- cash on delivery, an off-gateway
     * arrangement, no verification record at all -- would have collapsed into one indistinguishable
     * cell. That is a reduction in what the document states, not a change of key, and it would have
     * silently emptied the two set comparisons below. So a method key carries an ANCHOR: the
     * branch predicate itself, which is both the discriminator and the thing worth asserting.
     *
     * These four strings are spelled here AND in the document, which is a duplicated figure and
     * therefore only safe because something checks it -- `CLAUDE.md` section 4's rule. The check is
     * two-directional: the anchor must match one of these for the row's classification to be
     * accepted, and it must occur exactly once in the named member for the row to pass at all.
     */
    private const DERIVATION = 'PaymentVerificationService::resolveOrderPaymentStatus()';

    private const BRANCH_COD = 'isCashOnDelivery($type)';

    private const BRANCH_OFFLINE = 'OFFLINE_PAYMENT_TYPES';

    private const BRANCH_NO_RECORD = '$verification === null';

    // ---------------------------------------------------------------------------------------
    // The document side
    // ---------------------------------------------------------------------------------------

    /**
     * The table, parsed. Keyed by the folded payment type.
     *
     * @return array<string, array<string, string>>
     */
    private function rowsFromDocument(): array
    {
        $path = base_path(self::DOC);

        if (! is_file($path)) {
            throw new RuntimeException(
                self::DOC . ' is missing. It IS the deliverable of P04-P5-01 / GAP-136; this test '
                . 'has nothing to ratchet without it.'
            );
        }

        $rows = [];

        foreach (file($path) as $line) {
            // `| 7 | `cod` | ... |` -- a numbered row whose second cell is a backticked type.
            if (! preg_match('/^\|\s*(\d+)\s*\|\s*`([^`]+)`\s*\|(.*)\|\s*$/', rtrim($line), $m)) {
                continue;
            }

            $cells = array_map('trim', explode('|', $m[3]));

            if (count($cells) !== 9) {
                throw new RuntimeException(
                    'Row "' . $m[2] . '" of ' . self::DOC . ' has ' . count($cells)
                    . ' cells after the payment type, not 9. The table\'s column count changed, so '
                    . 'every assertion below is reading the wrong column. Fix the row or fix this '
                    . 'parser -- do not let it fall through.'
                );
            }

            $key = strtolower(trim($m[2]));

            if (isset($rows[$key])) {
                throw new RuntimeException($key . ' appears twice in ' . self::DOC . '.');
            }

            $rows[$key] = [
                'n' => $m[1],
                'kind' => $cells[0],
                'class' => $cells[1],
                'classification' => $cells[2],
                /*
                 * THE TWO CITATION CELLS ARE KEPT RAW, BACKTICKS AND ALL. They used to be
                 * stripped to a bare `path.php:line`; a member citation is `Class::member()`
                 * plus an anchor in its own backticks, so the backticks are part of the grammar
                 * `memberCitations()` parses and reconstructs rather than noise around one token.
                 */
                'decides' => $cells[3],
                'amount' => $cells[4],
                'replay' => $cells[5],
                'own_check' => $cells[6],
                'test' => $cells[7],
                'blocker' => $cells[8],
            ];
        }

        ksort($rows);

        return $rows;
    }

    // ---------------------------------------------------------------------------------------
    // The code side
    // ---------------------------------------------------------------------------------------

    /**
     * Every payment-type identifier the four first-party registries know, folded.
     *
     * Each registry is read COMMENT-STRIPPED and SCOPED TO ITS OWN METHOD BODY, never to the file.
     * `getValidPaymentTypes()` is a bare list of quoted strings, so an unscoped pattern over
     * `PaymentController.php` would collect several thousand unrelated string literals; and the
     * whitespace in `$Setting_array[ 41 ][ 'name' ]` is not cosmetic -- nine of `paymentList()`'s
     * assignments are written that way and a census that missed them already published two wrong
     * numbers in this repository (`PaymentTypeLabel`'s docblock records it).
     *
     * @return array<string, list<string>>  folded type => the spellings found
     */
    private function typesFromRegistries(): array
    {
        $found = [];

        $add = function (array $spellings) use (&$found): void {
            foreach ($spellings as $spelling) {
                $key = strtolower(trim($spelling));
                $found[$key][] = $spelling;
            }
        };

        $add($this->matchesIn(
            $this->memberBody('app/Http/Controllers/PaymentSettingController.php', 'getPaymentGateways'),
            "/'id'\s*=>\s*'([^']+)'/"
        ));

        $add($this->matchesIn(
            $this->memberBody('app/Models/Setting.php', 'paymentList'),
            "/\\\$Setting_array\s*\[\s*\d+\s*\]\s*\[\s*'name'\s*\]\s*=\s*'([^']+)'/"
        ));

        $add($this->matchesIn(
            $this->memberBody('app/Http/Controllers/PaymentController.php', 'getValidPaymentTypes'),
            "/'([^']+)'/"
        ));

        $add($this->matchesIn(
            $this->memberBody('app/Services/PaymentService.php', 'process'),
            "/case\s+'([^']+)'\s*:/"
        ));

        // The two values live code stores and no registry offers. PosController writes 'POS' as a
        // literal; the lottery one is written by a VENDORED module that may not be edited.
        $add(['POS', 'Lottery Product']);

        ksort($found);

        return $found;
    }

    /**
     * ONE METHOD'S LINE SPAN, `[firstLine, lastLine]`, FROM THE SHARED SCANNER.
     *
     * `Tests\Support\ScansPhpMethods::methodSpansIn()` is what the five inventories converted on
     * 2026-12-01 are keyed on, and reusing it is not tidiness -- A SECOND COPY OF A SCANNER THAT
     * MUST AGREE IS THE SAME DRIFT HAZARD AS A SECOND COPY OF A FIGURE, and the first draft of
     * this method proved it by carrying the exact defect that trait had already found and fixed.
     *
     * MEASURED, by that trait's own test: `"a{$x}b"` tokenises as `T_CURLY_OPEN`, an ARRAY token
     * whose text is `{`, and it closes with a PLAIN `}` string token. A brace walk that counts
     * `$token === '{'` therefore sees the closer and not the opener, depth reaches zero inside the
     * string literal, and the method is reported as ending there -- **85 methods truncated and
     * 157,827 characters of `app/` never scanned** when that was measured. Every anchor assertion
     * in this file is scoped to a method body, so a short span would move an anchor out of its own
     * member and the census would still read as a tidy list of symbols with the wrong ones in it.
     * `MethodSpanScannerTest` pins both interpolation shapes; nothing here needs to.
     *
     * The span is asserted UNIQUE: a file declaring the cited name twice makes the citation
     * ambiguous, which is the file-level `Setting.php` rule one level down.
     *
     * @return array{0: int, 1: int}
     */
    private function memberSpan(string $relativePath, string $method): array
    {
        $found = array_values(array_filter(
            $this->methodSpansIn($relativePath),
            static fn (array $span): bool => $span['name'] === $method
        ));

        $this->assertCount(1, $found,
            $relativePath . ' declares ' . $method . '() ' . count($found) . ' times, so a citation '
            . 'naming it resolves to ' . count($found) . ' places. A member that was RENAMED OR '
            . 'REMOVED lands here with zero, and that is this key going red for the right reason: '
            . 'the document names code that no longer exists. Re-point the row at the member that '
            . 'carries the claim now -- there is no line number to recompute.');

        return [$found[0]['from'], $found[0]['to']];
    }

    /**
     * One member's body, comment-stripped, signature or `const` line included.
     *
     * Line numbering survives comment stripping (`StripsSourceComments` replaces each comment with
     * the newlines it contained), so a span measured on the raw source slices the stripped source
     * correctly. That property is load-bearing twice over and is pinned by
     * `StripsSourceCommentsTest`.
     */
    private function memberBody(string $relativePath, string $member): string
    {
        [$start, $end] = $this->memberSpan($relativePath, $member);

        $lines = explode("\n", $this->sourceWithoutComments($relativePath));

        $body = implode("\n", array_slice($lines, $start - 1, $end - $start + 1));

        $this->assertNotSame('', trim($body), $relativePath . '::' . $member . ' read as empty.');

        return $body;
    }

    /** @return list<string> */
    private function matchesIn(string $haystack, string $pattern): array
    {
        preg_match_all($pattern, $haystack, $m);

        $hits = $m[1] ?? [];

        $this->assertNotEmpty($hits,
            'A registry pattern matched nothing: ' . $pattern . '. The pattern, not the codebase, '
            . 'is the likely cause -- and a census that matches nothing makes every set comparison '
            . 'below trivially true.');

        return $hits;
    }

    /**
     * Every `recordVerification()` CALL in `app/`, comment-stripped, with the payment type it names.
     *
     * The declaration itself is excluded by name. The first argument can sit on the following line,
     * so a small window is joined -- bounded at four lines so it cannot run into the next statement.
     *
     * @return array<string, list<string>>  folded type => "RelativePath.php:line"
     */
    private function verificationPathsFromSource(): array
    {
        $found = [];

        foreach ($this->phpFilesUnder('app') as $relative) {
            $lines = explode("\n", $this->sourceWithoutComments($relative));

            foreach ($lines as $i => $line) {
                if (! str_contains($line, 'recordVerification(')) {
                    continue;
                }

                if (str_contains($line, 'function recordVerification')) {
                    continue;
                }

                $window = implode("\n", array_slice($lines, $i, 4));

                if (! preg_match("/recordVerification\(\s*'([^']*)'/s", $window, $m)) {
                    throw new RuntimeException(
                        $relative . ':' . ($i + 1) . ' calls recordVerification() with a payment '
                        . 'type this census cannot read (not a literal string within four lines). '
                        . 'It cannot be classified, so it must not be skipped: either make the '
                        . 'argument a literal or teach this census how to resolve it.'
                    );
                }

                $found[strtolower(trim($m[1]))][] = $relative . ':' . ($i + 1);
            }
        }

        ksort($found);

        return $found;
    }

    /** @return list<string> relative paths */
    private function phpFilesUnder(string $dir): array
    {
        $root = base_path();
        $out = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->getExtension() === 'php') {
                $out[] = ltrim(str_replace($root, '', $file->getPathname()), '/');
            }
        }

        sort($out);

        return $out;
    }

    /**
     * A CITATION CELL, PARSED. One or more member keys, joined by ` + `.
     *
     * THE GRAMMAR, which the reconstruction below makes exact rather than permissive:
     *
     *     `Class::method()` → `anchor`       a method, and the code fragment in it that carries
     *                                        the claim this row makes
     *     `Class::CONSTANT`                  a class constant; its anchor is `const CONSTANT`,
     *                                        derived here so the cell cannot restate it wrongly
     *
     * `Class` is as much of the path under `app/` as resolves to exactly one file. The bare name
     * is normally enough; `Models/Setting` is spelled with its directory because `Setting.php`
     * alone is ambiguous (`app/Models/Setting.php` and `app/Classes/Setting.php`), and an
     * ambiguous citation FAILS rather than silently picking one -- a reader sent to the wrong file
     * is the failure this whole file exists to prevent.
     *
     * `paymera` has TWO verification sites (the callback and the trigger) and both are kept,
     * rather than the cell being narrowed to one so the parser has an easier time: the trigger is
     * the site a machine caller reaches, and a table citing only the browser callback would
     * describe half the path.
     *
     * THE CELL IS RECONSTRUCTED AND COMPARED, so a cell holding anything this grammar does not
     * describe -- a leftover line number, a stray word, a lost backtick -- fails here by name
     * instead of being skipped by a tolerant regex. A census that quietly ignores what it cannot
     * parse reads exactly like one that found nothing wrong.
     *
     * @return list<array{class: string, member: string, kind: string, anchor: string}>
     */
    private function memberCitations(string $cell): array
    {
        preg_match_all(
            '/`([A-Za-z0-9_\/]+)::([A-Za-z0-9_]+)(\(\))?`(?:\s*\x{2192}\s*`([^`]+)`)?/u',
            $cell,
            $sets,
            PREG_SET_ORDER
        );

        $out = [];
        $rebuilt = [];

        foreach ($sets as $set) {
            $isMethod = ($set[3] ?? '') === '()';
            $anchor = $set[4] ?? '';

            if ($isMethod) {
                $this->assertNotSame('', $anchor,
                    'Citation cell "' . $cell . '" names the method ' . $set[1] . '::' . $set[2]
                    . '() with no anchor. A method key alone says WHERE to look and not WHAT is '
                    . 'claimed there -- and a key that cannot fail is worse than one that drifts, '
                    . 'because the method outliving the construct inside it reads as success. '
                    . 'Write it as `Class::method()` → `the fragment that carries the claim`.');
            } else {
                $this->assertSame('', $anchor,
                    'Citation cell "' . $cell . '" names the constant ' . $set[1] . '::' . $set[2]
                    . ' and supplies an anchor as well. A constant IS its own anchor; this test '
                    . 'derives `const ' . $set[2] . '` so the cell cannot restate it wrongly.');

                $anchor = 'const ' . $set[2];
            }

            $out[] = [
                'class' => $set[1],
                'member' => $set[2] . ($isMethod ? '()' : ''),
                'kind' => $isMethod ? 'method' : 'constant',
                'anchor' => $anchor,
            ];

            $rebuilt[] = '`' . $set[1] . '::' . $set[2] . ($isMethod ? '()' : '') . '`'
                . ($isMethod ? ' → `' . $anchor . '`' : '');
        }

        $this->assertNotEmpty($out,
            'Citation cell "' . $cell . '" names no member at all. Every row of ' . self::DOC
            . ' must cite the member that decides it; a blank cell is not a disposition.');

        $this->assertSame(trim($cell), implode(' + ', $rebuilt),
            'Citation cell "' . $cell . '" holds text this grammar does not describe. It is read '
            . 'as: ' . implode(' + ', $rebuilt) . '. The cell is one or more '
            . '`Class::method()` → `anchor` keys (or a bare `Class::CONSTANT`) joined by " + ", '
            . 'and NOTHING ELSE -- a line number left in a cell would otherwise be skipped '
            . 'silently, which is the rot this key shape exists to end.');

        return $out;
    }

    /**
     * Resolve a cited class to exactly one file under `app/`, by unique path suffix.
     */
    private function resolveCitedFile(string $class): string
    {
        $matches = array_values(array_filter(
            $this->phpFilesUnder('app'),
            static fn (string $candidate): bool => str_ends_with($candidate, '/' . $class . '.php')
        ));

        $this->assertCount(1, $matches,
            'Citation "' . $class . '" resolves to ' . count($matches) . ' files under app/: '
            . implode(', ', $matches) . '. Spell more of the path in the document, or -- if the '
            . 'count is zero -- the file was renamed or moved and the row has to be re-pointed.');

        return $matches[0];
    }

    /**
     * WHERE THE ANCHOR SITS INSIDE THE CITED MEMBER, and the assertion that it sits there ONCE.
     *
     * Returns `[relativePath, body, offsetOfTheAnchorLineWithinTheBody, absoluteLineToday]`.
     *
     * WHITESPACE IS NORMALISED ON BOTH SIDES. An anchor is a code fragment, so re-wrapping a call
     * across lines or re-indenting a block must not read as the construct having been removed --
     * that would be a false red on a change that altered nothing, and a ratchet that cries wolf
     * gets re-pointed carelessly, which is how a real drift gets waved through.
     *
     * EXACTLY ONE OCCURRENCE IS ASSERTED, AND IT IS MEASURED, NOT HOPED FOR. All twenty anchors in
     * the table occur exactly once inside their cited member (measured 2026-12-02), and for five
     * of them the member scope is doing the work the line number used to do: `recordVerification(`
     * appears twice in `PaymentController` as a file but once in each of the two Paymera handlers;
     * `Cache::add(` appears four times in that file and once in `processOrder()`; and
     * `OFFLINE_PAYMENT_TYPES` twice in `PaymentVerificationService` but once inside
     * `resolveOrderPaymentStatus()`. So this key is AS PRECISE AS THE LINE NUMBER WAS -- it names
     * one place in the file -- while being immune to every insertion above it.
     *
     * The absolute line is reported in failures and in nothing else. It is COMPUTED on each run,
     * never stored, which is the distinction the census drew between a line that drifts and a line
     * that cannot.
     *
     * @return array{0: string, 1: string, 2: int, 3: int}
     */
    private function anchorInMember(array $citation): array
    {
        $relative = $this->resolveCitedFile($citation['class']);
        $member = rtrim($citation['member'], '()');

        /*
         * A CLASS CONSTANT IS SCOPED TO THE FILE, NOT TO A BODY, because it has none. Its anchor
         * is `const <NAME>`, derived rather than written in the cell, and the file is a tight
         * enough scope for it: measured 2026-12-02, `const PROVIDERS` occurs exactly ONCE in
         * `RetiredGateways.php`. That is the same uniqueness the method scope buys elsewhere, got
         * from the only scope a constant has.
         */
        if ($citation['kind'] === 'constant') {
            $start = 1;
            $body = $this->sourceWithoutComments($relative);
        } else {
            [$start] = $this->memberSpan($relative, $member);
            $body = $this->memberBody($relative, $member);
        }

        $lines = explode("\n", $body);

        $normalise = static fn (string $text): string => (string) preg_replace('/\s+/', ' ', $text);

        $occurrences = substr_count($normalise($body), $normalise($citation['anchor']));

        $this->assertSame(1, $occurrences,
            $citation['class'] . '::' . $citation['member'] . ' holds the anchor '
            . $citation['anchor'] . ' ' . $occurrences . ' times in its '
            . ($citation['kind'] === 'constant' ? 'file' : 'method body')
            . ', not once. ZERO means the '
            . 'construct this row describes is gone from that member -- the row is now a claim '
            . 'about code that does not exist, and re-pointing it is the correct response. MORE '
            . 'THAN ONE means the citation no longer names a single place, so split the anchor '
            . 'until it does. Neither can be caused by lines being inserted above it, which is '
            . 'the entire reason this is not a line number.');

        $offset = 0;
        $absolute = $start;

        foreach ($lines as $i => $line) {
            if (str_contains($normalise($line), $normalise($citation['anchor']))) {
                $offset = $i;
                $absolute = $start + $i;
                break;
            }
        }

        return [$relative, $body, $offset, $absolute];
    }

    /**
     * AN `own check` CELL, PARSED: the member citations, and the NOTE, which is one of exactly two.
     *
     * THE GRAMMAR is `memberCitations()`'s, plus a trailing ` (qualification)`:
     *
     *     `<Class>::<method>()` -> `the fragment that does the asking` (provider call, answer discarded)
     *
     * The note group is lowercase letters, commas and spaces ONLY, which is what lets the greedy
     * split work on an anchor that itself ends in `(` or contains a parenthesised expression --
     * `$gateway->transaction()->sale(` and `if ($request->status_id == 3)` are both live cells.
     * Neither can be mistaken for the note, because neither is spellable in that character set.
     *
     * THE CITATION HALF IS HANDED STRAIGHT TO `memberCitations()`, which rebuilds it and compares,
     * so the total-parse guarantee is inherited rather than re-implemented: a leftover line number
     * or a stray word in the citation half fails there, by name. A second copy of that parser would
     * be the same hazard as a second copy of a figure.
     *
     * @return array{citations: list<array{class: string, member: string, kind: string, anchor: string}>, note: string}
     */
    private function ownCheckCitation(string $type, string $cell): array
    {
        if (preg_match('/^(.+) \(([a-z][a-z, ]*[a-z])\)$/', trim($cell), $m) !== 1) {
            $this->fail(
                $type . "'s own-check cell is \"" . $cell . '", which this grammar does not '
                . 'describe. A cell is `Class::method()` -> `the fragment that does the asking` '
                . 'followed by one of exactly two qualifications in brackets. A BARE `file.php:line` '
                . 'is the shape all 14 of these carried until 2026-12-02, when four of the twelve '
                . 'distinct citations were measured pointing at comment prose or at an array key in '
                . 'a payload -- unnoticed, because nothing in this file read the cell at all.'
            );
        }

        $this->assertArrayHasKey($m[2], self::OWN_CHECK_NOTES,
            $type . "'s own-check note is \"" . $m[2] . '", which is neither of the two things a '
            . "gateway's own code does on the return. The note is part of the claim, not a comment: "
            . 'one of them carries an assertion that the cited member records nothing, and the other '
            . 'that the value judged is the caller\'s own. A third kind is a real finding about this '
            . 'codebase and needs a disposition in section 4.5, not a new string here.');

        return ['citations' => $this->memberCitations($m[1]), 'note' => $m[2]];
    }

    /**
     * A `test` CELL, PARSED TOTALLY. One or more entries joined by ` + `.
     *
     * THE GRAMMAR, and both shapes are live in the table today:
     *
     *     `<Class>::<test_case>()`          the particular case that is this row's evidence
     *     ClassName                         the whole class is the evidence (47 rows)
     *
     * Either may carry one parenthetical qualification -- `AuthorizeNetCredentialFailureTest
     * (refusal only)` -- which is CAPTURED rather than tolerated, so a cell cannot gain or lose one
     * unnoticed.
     *
     * EVERY ENTRY MUST MATCH ONE OF THE TWO SHAPES WHOLE. `preg_match` is anchored at both ends, so
     * there is no text in a cell that this parser passes over: a leftover line number, a stray
     * word or a lost backtick fails HERE, by name, with the entry quoted. That is the guarantee
     * `memberCitations()` gets from rebuilding the cell and comparing it; a full-string match is the
     * same guarantee without the rebuild. A tolerant regex was the previous shape and it is what let
     * seven `Class:line` citations sit unread -- a census that quietly ignores what it cannot parse
     * reads exactly like one that found nothing wrong.
     *
     * THE CLASS NAME MUST END IN `Test`, which is a safe-set narrowing and not a convenience: every
     * evidence class in this repository is a PHPUnit case, so a cell naming something else is a cell
     * naming something that cannot be run, and it has to be admitted here deliberately.
     *
     * @return list<array{class: string, method: ?string, note: string}>
     */
    private function testCitations(string $type, string $cell): array
    {
        $out = [];

        foreach (explode(' + ', trim($cell)) as $entry) {
            if (preg_match('/^`([A-Za-z0-9_]+Test)::(test_[A-Za-z0-9_]+)\(\)`(?: \(([^)]+)\))?$/', $entry, $m) === 1) {
                $out[] = ['class' => $m[1], 'method' => $m[2], 'note' => $m[3] ?? ''];

                continue;
            }

            if (preg_match('/^`?([A-Za-z0-9_]+Test)`?(?: \(([^)]+)\))?$/', $entry, $m) === 1) {
                $out[] = ['class' => $m[1], 'method' => null, 'note' => $m[2] ?? ''];

                continue;
            }

            $this->fail(
                $type . '\'s test cell holds the entry "' . $entry . '", which this grammar does not '
                . 'describe. An entry is `<Class>::<test_case>()` -- the case that is this row\'s '
                . 'evidence -- or a bare ClassName when the whole class is, either one optionally '
                . 'followed by " (a qualification)", and entries are joined by " + " and NOTHING '
                . 'ELSE. A LINE NUMBER left in a cell is the specific rot this key shape exists to '
                . 'end: seven cells carried one until 2026-12-02, the digits were never read by any '
                . 'assertion, and five of them pointed at an assertion rather than a declaration, so '
                . 'a reader had to count braces to learn which case to run. Cite the METHOD.'
            );
        }

        $this->assertNotEmpty($out,
            $type . '\'s test cell is "' . $cell . '" and names no evidence at all. A blank cell is '
            . 'not a disposition; the em dash is, and it is handled by the caller.');

        return $out;
    }

    /**
     * The refusal message `testCitations()` produces for one cell, so the grammar's NEGATIVE
     * direction can be asserted rather than argued for.
     *
     * A refusal is a PHPUnit assertion failure, which is the right shape for the production path --
     * it reports by name inside the verdict -- and has to be caught to be measured. A fixture that
     * does NOT fail returns the empty string and the caller's `assertStringContainsString` then
     * fails naming what was accepted, so this helper cannot turn a missed refusal into a pass.
     */
    private function refusalFor(string $cell): string
    {
        try {
            $this->testCitations('fixture', $cell);
        } catch (\PHPUnit\Framework\AssertionFailedError $e) {
            return $e->getMessage();
        }

        return '';
    }

    /**
     * Every test file under `tests/`, as `basename => list of relative paths`.
     *
     * THE LIST IS THE POINT. The previous census kept `basename => path`, so two files of the same
     * name collapsed into one entry and whichever came last in the walk won -- silently. This
     * repository really has such a pair (`tests/Unit/ExampleTest.php` and
     * `tests/Feature/ExampleTest.php`), so the hazard is measured rather than hypothetical, and a
     * citation resolved to the wrong file is the failure this whole inventory exists to prevent.
     *
     * @return array<string, list<string>>
     */
    private function testFilesByBasename(): array
    {
        $files = [];

        foreach ($this->phpFilesUnder('tests') as $relative) {
            $files[basename($relative, '.php')][] = $relative;
        }

        return $files;
    }

    private function gatewayRows(array $rows): array
    {
        return array_filter($rows, static fn (array $r): bool => $r['kind'] === 'gateway');
    }

    /**
     * WHICH BRANCH OF THE CENTRAL DERIVATION A ROW SAYS DECIDES IT, or null if it cites something
     * else entirely (a gateway's own verification call, the retired list, the off switch).
     *
     * This exists because the branch is now an ANCHOR rather than a line number, and the two set
     * comparisons that use it are the ones that would go VACUOUS if the discriminator were lost:
     * `assertSame($code, $offlineBranch)` is satisfied by two empty arrays, so a filter that
     * matched nothing would read as "the constant and the document agree". It is written to return
     * the anchor only when the member really is the derivation, so a row citing an anchor of the
     * same spelling in some other method cannot join the set.
     */
    private function decidesBranch(array $row): ?string
    {
        foreach ($this->memberCitations($row['decides']) as $citation) {
            if ($citation['class'] . '::' . $citation['member'] === self::DERIVATION) {
                return $citation['anchor'];
            }
        }

        return null;
    }

    // =======================================================================================
    // 0. PREMISE
    // =======================================================================================

    /**
     * THE CENSUSES FOUND SOMETHING, so nothing below is vacuously true.
     *
     * Every set comparison in this file is satisfied by two empty sets. This project has recorded
     * that exact false reading more than once, so the floors are asserted first and separately.
     */
    public function test_the_censuses_are_not_vacuous(): void
    {
        $rows = $this->rowsFromDocument();
        $types = $this->typesFromRegistries();
        $paths = $this->verificationPathsFromSource();

        $this->assertGreaterThan(50, count($rows),
            self::DOC . ' parsed ' . count($rows) . ' rows. The parser, not the document, is the '
            . 'likely cause -- and with no rows every comparison below passes for free.');

        $this->assertGreaterThan(50, count($types),
            'The registry census found only ' . count($types) . ' payment types.');

        $this->assertNotEmpty($paths,
            'No recordVerification() call site was found in app/ at all. Either every verification '
            . 'path was deleted -- which is a far larger event than this test -- or the census is '
            . 'broken. Both must fail here.');
    }

    // =======================================================================================
    // 1. THE ROW SET, BOTH DIRECTIONS, AGAINST TWO INDEPENDENT CODE SOURCES
    // =======================================================================================

    /**
     * THE DOCUMENT LISTS EXACTLY THE PAYMENT TYPES THE CODE KNOWS -- AND SO DOES THE LABEL MAP.
     *
     * Three enumerations, pairwise set-differenced in both directions:
     *
     *   1. the four first-party registries (what the admin screen offers, what the storefront
     *      lists, what the checkout accepts, what the dispatch handles) plus the two stored
     *      literals;
     *   2. `PaymentTypeLabel::known()`, which is maintained SEPARATELY and by hand for F150;
     *   3. this document's table.
     *
     * (2) is not redundant. It is the independent confirmation that the population is complete:
     * two separately-maintained enumerations of the same vocabulary agreeing exactly is much
     * stronger evidence than either alone, and if they ever diverge, the divergence is itself the
     * finding -- a payment type that can be stored but cannot be labelled, or offered but not
     * stored.
     */
    public function test_the_document_lists_exactly_the_payment_types_the_code_knows(): void
    {
        $registries = array_keys($this->typesFromRegistries());
        $labels = array_map(
            static fn ($t) => strtolower(trim((string) $t)),
            PaymentTypeLabel::known()
        );
        $document = array_keys($this->rowsFromDocument());

        sort($registries);
        sort($labels);
        sort($document);

        $this->assertSame([], array_values(array_diff($registries, $labels)),
            'These payment types are in the registries and NOT in PaymentTypeLabel::known(), so '
            . 'they would render a bare dash in the order list: '
            . implode(', ', array_diff($registries, $labels)));

        $this->assertSame([], array_values(array_diff($labels, $registries)),
            'PaymentTypeLabel::known() carries these types and no registry offers them: '
            . implode(', ', array_diff($labels, $registries)));

        $this->assertSame([], array_values(array_diff($registries, $document)),
            "These payment types exist in the code and have NO ROW in " . self::DOC . ". A gateway "
            . "with no row is a gateway whose verification status nobody has stated:\n  "
            . implode("\n  ", array_diff($registries, $document))
            . "\n\nAdd a row. Its classification must be one of: " . implode(' | ', self::TERMS)
            . "\nand the per-term rules this file asserts are in section 2.4 of the document.");

        $this->assertSame([], array_values(array_diff($document, $registries)),
            "These rows are in " . self::DOC . " and name a payment type no registry knows. A "
            . "classification table that lists providers which no longer exist is not a "
            . "classification table:\n  " . implode("\n  ", array_diff($document, $registries)));
    }

    /** THE PUBLISHED COUNTS ARE THE ROWS' COUNTS. */
    public function test_the_published_counts_match_the_rows(): void
    {
        $rows = $this->rowsFromDocument();

        $this->assertCount(57, $rows,
            'The document publishes 57 payment-type identifiers in section 1. It now has '
            . count($rows) . ' rows. Section 1, the section-4 tally and the GAP-136 register row '
            . 'all carry that figure and all three have to move together.');

        $this->assertCount(50, $this->gatewayRows($rows),
            'The document publishes 50 gateway identifiers (48 providers plus the two spelled '
            . 'twice). It now has ' . count($this->gatewayRows($rows)) . '.');
    }

    // =======================================================================================
    // 2. THE TERMS AND THE TALLY
    // =======================================================================================

    public function test_every_classification_is_one_of_the_declared_terms_and_the_tally_matches(): void
    {
        $rows = $this->rowsFromDocument();
        $tally = array_fill_keys(self::TERMS, 0);

        foreach ($rows as $type => $row) {
            $this->assertContains($row['classification'], self::TERMS,
                $type . ' is classified "' . $row['classification'] . '", which is not one of the '
                . 'declared terms: ' . implode(' | ', self::TERMS) . '. A new term needs a '
                . 'definition in section 2.4 and a rule in this file, or it means nothing.');

            $tally[$row['classification']]++;
        }

        $expected = self::EXPECTED_TALLY;

        // Sorted before comparison: assertSame on arrays compares key ORDER, and the order a
        // constant happens to be written in is not part of the claim.
        ksort($expected);
        ksort($tally);

        $this->assertSame($expected, array_intersect_key($tally, $expected),
            "The classification tally has changed. Section 4 of " . self::DOC . " publishes it and "
            . "section 1's '44 of 50 gateways have no verification path' is the register's own "
            . "figure, so the document and the GAP-136 row both have to be updated.\n"
            . 'measured: ' . json_encode($tally));

        /*
         * GUARDED, UNVERIFIED IS ZERO, AND ASSERTED SEPARATELY SO IT CANNOT BE EXPLAINED AWAY.
         *
         * A term with no members looks like dead vocabulary. It is not: it is the bucket the NEXT
         * gateway to gain a verification path without a test must fall into. If this ever becomes
         * non-zero the tally above fails and a reader is forced to look, which is the point.
         */
        $this->assertSame(0, $tally['GUARDED, UNVERIFIED'],
            'A row is now GUARDED, UNVERIFIED: a verification path with no test and no external '
            . 'blocker. That is a test somebody can write today. Write it, move the row to '
            . 'VERIFIED, and update section 2.4.');
    }

    // =======================================================================================
    // 3. THE SETS THAT COME FROM CONSTANTS -- ALL BOTH-WAYS
    // =======================================================================================

    public function test_the_retired_rows_are_exactly_the_retired_gateways(): void
    {
        $documented = array_keys(array_filter(
            $this->rowsFromDocument(),
            static fn (array $r): bool => $r['classification'] === 'RETIRED'
        ));

        $code = array_map('strtolower', RetiredGateways::all());

        sort($documented);
        sort($code);

        $this->assertSame($code, $documented,
            'RetiredGateways::PROVIDERS and the RETIRED rows of ' . self::DOC . ' disagree. '
            . 'Retiring a third provider is one line in that class and one row here; doing the '
            . 'first without the second leaves the table saying a withdrawn provider is live. '
            . 'code: ' . implode(',', $code) . ' / document: ' . implode(',', $documented));
    }

    public function test_the_amount_reconciled_rows_are_exactly_the_enforced_payment_types(): void
    {
        $rows = $this->rowsFromDocument();

        $documented = array_keys(array_filter(
            $rows,
            static fn (array $r): bool => $r['amount'] === 'yes'
        ));

        $code = array_map('strtolower', PaymentVerificationService::ENFORCED_PAYMENT_TYPES);

        sort($documented);
        sort($code);

        $this->assertSame($code, $documented,
            'ENFORCED_PAYMENT_TYPES and the "amount reconciled = yes" rows disagree. The constant '
            . 'is what makes the captured amount comparable against the order total, so a row '
            . 'claiming it without membership is the exact overstatement GAP-136 forbids -- and a '
            . 'member with no row hides a tightening. '
            . 'code: ' . implode(',', $code) . ' / document: ' . implode(',', $documented));

        // And the other cells may only be 'yes' or 'no', so a typo cannot read as 'no'.
        foreach ($rows as $type => $row) {
            $this->assertContains($row['amount'], ['yes', 'no'],
                $type . '\'s amount cell is "' . $row['amount'] . '"; it must be yes or no.');
        }
    }

    public function test_the_offline_and_cod_rows_are_exactly_the_constants(): void
    {
        $rows = $this->rowsFromDocument();

        /*
         * OFFLINE_PAYMENT_TYPES is what resolves to Paid with no gateway involved, so every member
         * must be a NO GATEWAY row and no gateway row may cite the offline branch. This is the
         * assertion that would have caught the telegram/whatsapp asymmetry the document recorded in
         * section 8 -- `whatsapp` was a member and `telegram` was not, although the two are written
         * by the same writer -- and it is what carried the decision that closed it into the
         * document: `telegram` joined the constant on 2026-11-30 (I15), so its row had to move off
         * the no-verification-record branch and onto this one.
         */
        $offlineBranch = array_keys(array_filter(
            $rows,
            fn (array $r): bool => $this->decidesBranch($r) === self::BRANCH_OFFLINE
        ));

        $code = array_map('strtolower', PaymentVerificationService::OFFLINE_PAYMENT_TYPES);

        sort($offlineBranch);
        sort($code);

        $this->assertSame($code, $offlineBranch,
            'OFFLINE_PAYMENT_TYPES and the rows whose classification is decided by the offline '
            . 'branch disagree. A type joining or leaving that constant changes whether its orders '
            . 'are born Paid, which is a business change and must not be invisible. '
            . 'code: ' . implode(',', $code) . ' / document: ' . implode(',', $offlineBranch));

        $codBranch = array_keys(array_filter(
            $rows,
            fn (array $r): bool => $this->decidesBranch($r) === self::BRANCH_COD
        ));

        $this->assertSame(['cod'], $codBranch,
            'Exactly one row -- `cod` -- is decided by the COD branch. COD_PAYMENT_TYPES also '
            . 'holds the aliases cash_on_delivery and cash, which no registry offers as a '
            . 'checkout choice and which therefore get no row. found: ' . implode(',', $codBranch));

        foreach (['cod', 'cash_on_delivery', 'cash'] as $alias) {
            $this->assertContains($alias, PaymentVerificationService::COD_PAYMENT_TYPES,
                'COD_PAYMENT_TYPES no longer holds ' . $alias . '; the row above describes a '
                . 'constant that has changed.');
        }

        foreach ($offlineBranch as $type) {
            $this->assertSame('NO GATEWAY', $rows[$type]['classification'],
                $type . ' settles off-gateway by arrangement but is classified as a gateway.');
        }
    }

    // =======================================================================================
    // 4. THE CLASSIFICATION AGREES WITH THE VERIFICATION-PATH CENSUS, BOTH DIRECTIONS
    // =======================================================================================

    /**
     * A VERIFICATION PATH EXISTS FOR EXACTLY THE ROWS THAT CLAIM ONE.
     *
     * This is the assertion GAP-136 is really about. "None marked verified without evidence" is
     * enforced here: a row may only claim VERIFIED, GUARDED-UNVERIFIED or EXTERNALLY BLOCKED if
     * `app/` really contains a `recordVerification()` call naming its payment type -- and a row
     * claiming NO VERIFICATION PATH fails the moment one appears, so a gateway that gains a
     * verification cannot keep being described as unverified.
     */
    public function test_a_verification_path_exists_for_exactly_the_rows_that_claim_one(): void
    {
        $rows = $this->rowsFromDocument();
        $paths = $this->verificationPathsFromSource();

        $claimed = [];

        foreach ($rows as $type => $row) {
            $hasPath = isset($paths[$type]);
            $claimsPath = in_array($row['classification'], self::TERMS_REQUIRING_A_PATH, true);

            if ($claimsPath) {
                $claimed[] = $type;
            }

            if ($claimsPath && ! $hasPath) {
                $this->fail(
                    $type . ' is classified ' . $row['classification'] . ', which asserts that a '
                    . 'capture-verification path exists -- but no recordVerification() call in '
                    . 'app/ names it. Either the call was removed (and this row is now a false '
                    . 'claim of verification) or the row is wrong. Call sites found: '
                    . implode('; ', array_keys($paths))
                );
            }

            if (! $claimsPath && $hasPath) {
                $this->fail(
                    $type . ' is classified ' . $row['classification'] . ', but app/ now records a '
                    . 'verification for it at ' . implode(', ', $paths[$type]) . '. That is an '
                    . 'IMPROVEMENT and this failure is how the table gets updated to say so: move '
                    . 'the row to VERIFIED if a test drives that path to a Paid order, to '
                    . 'EXTERNALLY BLOCKED if driving it needs a provider credential, or to '
                    . 'GUARDED, UNVERIFIED otherwise.'
                );
            }
        }

        sort($claimed);

        $this->assertSame(array_keys($paths), $claimed,
            'The set of payment types with a recordVerification() call and the set of rows '
            . 'claiming a verification path differ. code: ' . implode(',', array_keys($paths))
            . ' / document: ' . implode(',', $claimed));

        /*
         * The document's section 2.3 publishes the call-site count. SIX sites, FIVE types --
         * Paymera has two. The distinction matters: an existing document in this repository reads
         * the fifth site as a fifth gateway (PaiementPro) and is wrong, which section 8 records.
         *
         * FIVE AND FOUR UNTIL 2026-12-14, when the storefront `paypal` arm took its sandbox-only
         * capture (`GAP-483`) and recorded the verdict. Section 2.3's table, section 4's tally and
         * section 4.6 all moved with it; this figure is the one that fails first.
         */
        $siteCount = array_sum(array_map('count', $paths));

        $this->assertSame(6, $siteCount,
            'Section 2.3 of ' . self::DOC . ' publishes six recordVerification() call sites '
            . 'naming five payment types. There are now ' . $siteCount . '.');
    }

    /**
     * PAIEMENTPRO RECORDS NOTHING, AND THIS IS THE COMMENT-TRAP CONTROL.
     *
     * `PaiementProPaymentController` contains the literal `recordVerification()` inside a long
     * comment explaining that it deliberately does not call it, and an existing document in this
     * repository classifies PaiementPro as one of the five verifying paths on that basis. This
     * assertion is what proves the census above reads CODE: if the stripper ever stops working,
     * PaiementPro appears in the path census, the test above fails, and this one says why.
     */
    public function test_the_verification_census_is_not_satisfied_by_prose_about_it(): void
    {
        $paths = $this->verificationPathsFromSource();

        $this->assertArrayNotHasKey('paiementpro', $paths,
            'The verification census now reports a path for paiementpro. Before changing the '
            . 'table, check whether the handler really calls recordVerification() or whether the '
            . 'comment in PaiementProPaymentController::getProductStatus() -- which names the '
            . 'function while '
            . 'explaining that it is deliberately NOT called -- has started satisfying the census. '
            . 'The handler logs "this gateway is not provider-verified" on every return.');

        $raw = (string) file_get_contents(base_path('app/Http/Controllers/PaiementProPaymentController.php'));

        $this->assertStringContainsString('recordVerification()', $raw,
            'The prose that makes the control above meaningful is gone from '
            . 'PaiementProPaymentController. If the comment was removed, this test no longer '
            . 'proves the stripper works and a different file must be chosen as the control.');

        $this->assertStringNotContainsString(
            'recordVerification(',
            $this->sourceWithoutComments('app/Http/Controllers/PaiementProPaymentController.php'),
            'PaiementPro now calls recordVerification() in code. If that is real, it is a new '
            . 'verification path and the table must be updated; if it is not, the comment stripper '
            . 'has stopped working and every census in this file is unreliable.'
        );
    }

    // =======================================================================================
    // 5. EVERY CITED MEMBER STILL HOLDS WHAT THE ROW SAYS IT HOLDS
    // =======================================================================================

    /**
     * THE `what decides it` CITATIONS ARE RE-READ, ONE MEMBER AT A TIME.
     *
     * THE KEY CHANGED ON 2026-12-02, AND THIS IS NOT A BUG FIX -- IT IS A CHANGE OF KEY. What
     * stood here said that line drift was ACCEPTED, "for the same reason `SecurityLogInventoryTest`
     * accepts it: the thing being ratcheted is a DOCUMENT that has to be regenerated when the code
     * moves, so a drift failing this test is the correct outcome". That argument is sound about a
     * document and wrong about a KEY, and the bill came in: a merged lane added 190 lines to
     * `PaymentController`, every anchor below it moved by a different amount, and a full gate cycle
     * went on re-pointing 43 rows whose every CLAIM was still true. `CLAUDE.md` section 3 records
     * the decisive case -- a `\Log::warning` that moved from `:2014` to `:2096`, same file, same
     * message, same call, reported by its ratchet as UNDOCUMENTED: *"The entry did not rot; the KEY
     * rotted."* -- and states the convention this file now follows: cite the METHOD, not the line.
     *
     * SO THE NEW KEY HAS TO FAIL FOR THE OLD REASONS AND NOT FOR DRIFT. It is a member plus an
     * ANCHOR, the code fragment in that member which carries the row's claim, and it goes red when
     *
     *   - the member is renamed or deleted (`memberSpan()` finds zero, or two);
     *   - the anchor is no longer in that member (`anchorInMember()` counts zero), which is the
     *     construct the row describes having been removed -- the thing worth knowing;
     *   - the anchor appears twice, so the citation no longer names ONE place;
     *   - the classification and the anchor disagree, below;
     *
     * and it does NOT go red when lines are inserted above it, which was the only failure the old
     * key ever actually produced here. A key that cannot fail would be worse than one that drifts,
     * so each of those four is mutation-proved in both directions rather than argued for.
     */
    public function test_every_cited_deciding_member_still_holds_what_the_row_claims(): void
    {
        $rows = $this->rowsFromDocument();
        $checked = 0;

        foreach ($rows as $type => $row) {
            if ($row['decides'] === '—' || $row['decides'] === '') {
                $this->fail($type . ' cites nothing in its "what decides it" column.');
            }

            foreach ($this->memberCitations($row['decides']) as $citation) {
                $key = $citation['class'] . '::' . $citation['member'];
                $anchor = $citation['anchor'];
                $checked++;

                $expectation = match (true) {
                    in_array($row['classification'], self::TERMS_REQUIRING_A_PATH, true)
                        => ['recordVerification(', 'a recordVerification() call'],
                    $row['classification'] === 'RETIRED'
                        => ['const PROVIDERS', "RetiredGateways' own list"],
                    $key === self::DERIVATION && $anchor === self::BRANCH_NO_RECORD
                        => [self::BRANCH_NO_RECORD, 'the central no-verification-record branch'],
                    $key === self::DERIVATION && $anchor === self::BRANCH_OFFLINE
                        => [self::BRANCH_OFFLINE, 'the offline-types branch'],
                    $key === self::DERIVATION && $anchor === self::BRANCH_COD
                        => [self::BRANCH_COD, 'the COD branch'],
                    $key === 'Models/Setting::paymentList()'
                        => ["\$Setting_array[2]['status'] = 'off'", "paymentList()'s hard-coded off status"],
                    default => [null, null],
                };

                $this->assertNotNull($expectation[0],
                    $type . ' cites ' . $key . ' -> ' . $anchor . ', which this test does not know '
                    . 'how to verify. Every citation in the table must be checkable; add a rule '
                    . 'here or cite a member and anchor that are already covered.');

                $this->assertStringContainsString($expectation[0], $anchor,
                    $type . ' is classified ' . $row['classification'] . ', so its "what decides '
                    . 'it" anchor must be ' . $expectation[1] . ' -- it reads "' . $anchor . '". '
                    . 'The CELL is what is wrong here, not the code: the classification and the '
                    . 'anchor describe different things.');

                [$file, $body, $offset, $absolute] = $this->anchorInMember($citation);

                // For the four with a path, the cited call must name THIS payment type, not
                // another's. The window starts at the anchor and is bounded at four lines, because
                // the first argument may sit on a following line.
                if (in_array($row['classification'], self::TERMS_REQUIRING_A_PATH, true)) {
                    $window = implode("\n", array_slice(explode("\n", $body), $offset, 4));

                    $this->assertMatchesRegularExpression(
                        "/recordVerification\(\s*'" . preg_quote($type, '/') . "'/i",
                        $window,
                        $type . ' cites ' . $key . ' as its verification path, but the call there '
                        . '(' . $file . ':' . $absolute . ' today) names a different payment type. '
                        . 'A row pointing at another gateway\'s verification is the exact "marked '
                        . 'verified without evidence" failure GAP-136 names.'
                    );
                }
            }
        }

        $this->assertGreaterThanOrEqual(count($rows), $checked,
            'Only ' . $checked . ' citations were checked across ' . count($rows) . ' rows, so '
            . 'this assertion is partial.');
    }

    /**
     * THE `replay claim` CITATIONS ARE RE-READ TOO, AND ALSO BY MEMBER NOW.
     *
     * Three shapes, and the shape is part of the claim: the seven storefront order writers take a
     * `claimGatewayReturn()` keyed on the checkout nonce; `cod`/`bank_transfer` are claimed on the
     * way OUT of the checkout by `processOrder`'s basket-fingerprint `Cache::add` (the fix for
     * P4-F018) because there is no gateway return to claim; and the relay writer takes a
     * `Cache::lock`. Asserting the shape is what stops "it has a replay guard" being true of a row
     * whose guard is somewhere else entirely.
     *
     * THE SHAPE NOW COMES FROM THE CELL, NOT FROM WHATEVER THE CITED LINE HAPPENED TO SAY, and
     * that is a strengthening rather than a side effect. The old form read the line, then worked
     * out which of the three constructs was on it; so a citation that drifted onto a DIFFERENT
     * claim construct still passed -- it would simply be classified as the other shape. The anchor
     * is written down, so the claim is now checked against what the document SAYS rather than
     * against whatever the key currently lands on. The comment trap the old message warned about
     * is unreachable by construction: a drifted line cannot exist when there is no line, and the
     * prose in `PaymentController::getProductStatus()` saying "no claimGatewayReturn, no
     * Cache::lock, no Cache::add" is stripped before the body is searched either way.
     */
    public function test_every_cited_replay_claim_still_exists_in_that_shape(): void
    {
        $rows = $this->rowsFromDocument();
        $checked = 0;

        foreach ($rows as $type => $row) {
            if ($row['replay'] === '—') {
                $this->assertSame('NO GATEWAY', $row['classification'],
                    $type . ' cites no replay claim but is classified as a gateway. Every gateway '
                    . 'return in this codebase takes one.');

                continue;
            }

            foreach ($this->memberCitations($row['replay']) as $citation) {
                $key = $citation['class'] . '::' . $citation['member'];
                $anchor = $citation['anchor'];
                $checked++;

                $needle = match (true) {
                    str_contains($anchor, 'claimGatewayReturn') => 'claimGatewayReturn',
                    str_contains($anchor, 'Cache::add') => 'Cache::add',
                    str_contains($anchor, 'Cache::lock') => 'Cache::lock',
                    default => null,
                };

                $this->assertNotNull($needle,
                    $type . ' cites ' . $key . ' as its replay claim with the anchor "' . $anchor
                    . '", which is none of the three claim constructs this codebase uses. A row '
                    . 'whose anchor names no claim is a row asserting a guard it cannot point at.');

                // Class A and B share ONE writer, so their claim must be the generic one by label.
                if (in_array($row['class'], ['A', 'B'], true)) {
                    $this->assertStringContainsString("'storefront-return'", $anchor,
                        $type . ' is class ' . $row['class'] . ', so its order is written by the '
                        . 'generic storefront return and its claim is that writer\'s '
                        . "claimGatewayReturn(\$request, 'storefront-return', ...). The cited "
                        . 'anchor is: ' . $anchor);
                }

                // And the anchor really is in that member, exactly once, today.
                $this->anchorInMember($citation);
            }
        }

        $this->assertGreaterThan(45, $checked,
            'Only ' . $checked . ' replay citations were checked; the table has ' . count($rows)
            . ' rows and all but the three non-selectable ones cite a claim.');
    }

    /**
     * THE `own check on the order return` CITATIONS, WHICH NOTHING READ AT ALL UNTIL 2026-12-02.
     *
     * This column held 14 `file.php:line` citations and `rowsFromDocument()` parsed the cell into
     * `own_check` and then NOTHING used it. Not the file, not the line, not the note. They were the
     * least guarded citations in the document, and they had rotted exactly as a line key does --
     * four of the twelve distinct ones measured on 2026-12-02:
     *
     *   - `PaymentController.php:3469` (phonepe) and `:3501` (tap): both DOCBLOCK PROSE inside
     *     `getProductStatus()`, blank once comments are stripped, 64 lines above the real calls.
     *     One of them is itself a line of prose containing a test citation, so a census that read
     *     comments would have been satisfied there.
     *   - `PaymentController.php:3487` (toyyibpay): a live statement, and the wrong one --
     *     `'payment_type' => $requests_data['payment_type'] ?? null,`, an array key in a payload.
     *   - `SenangPayController.php:122` (senagepay, senangpay): docblock prose at FILE SCOPE,
     *     inside no method at all.
     *
     * The other eight pointed at the handler's `public function …(Request $request)` DECLARATION:
     * the right method, one line above its brace, and saying nothing whatever about the provider
     * call inside it. That is the shape this key replaces -- a coordinate where a claim belongs.
     *
     * WHAT THIS ASSERTS, AND WHY THE NOTE IS PART OF IT.
     *
     *   1. The cell parses WHOLE, note included, so a leftover line number fails by name.
     *   2. The anchor occurs EXACTLY ONCE in the cited member -- `anchorInMember()`, the same
     *      check sections 5's two tests make, on the same tokenizer-cut body.
     *   3. The cited member contains NO `recordVerification(` at all. This is the column's whole
     *      claim: *the answer is discarded*. Measured zero in all twelve on 2026-12-02, so the
     *      sentence is a measurement rather than a turn of phrase -- and the day somebody wires one
     *      up, this row goes red instead of the document keeping a stale sentence. It is also the
     *      assertion a bare method key could not have carried.
     *   4. Every own-check row is `NO VERIFICATION PATH`, because a check that recorded anything
     *      would not be an own check.
     *   5. The 7 / 7 / 30 split section 4.5 publishes is compared with the parsed column in BOTH
     *      directions. A set comparison that can be satisfied by two empty arrays is the failure
     *      this file's section 5 docblock records, so the totals are asserted as well as the
     *      membership: a 15th cell, a lost one, or a row re-noted from one class to the other all
     *      fail, and so does the column going empty.
     */
    public function test_every_cited_own_check_is_in_that_member_and_records_nothing(): void
    {
        $rows = $this->rowsFromDocument();

        $tally = [];
        $absent = 0;
        $checked = 0;

        foreach ($rows as $type => $row) {
            if ($row['own_check'] === '—') {
                if ($row['classification'] === 'NO VERIFICATION PATH') {
                    $absent++;
                }

                continue;
            }

            $parsed = $this->ownCheckCitation($type, $row['own_check']);
            $tally[$parsed['note']] = ($tally[$parsed['note']] ?? 0) + 1;

            $this->assertSame('NO VERIFICATION PATH', $row['classification'],
                $type . ' carries an own-check citation and is classified '
                . $row['classification'] . '. The own-check column describes a gateway asking the '
                . 'provider something and THROWING THE ANSWER AWAY; a row that records an answer '
                . 'has a verification path, and belongs in the column that cites one.');

            foreach ($parsed['citations'] as $citation) {
                $checked++;

                $this->assertSame('method', $citation['kind'],
                    $type . ' cites ' . $citation['class'] . '::' . $citation['member'] . ' as its '
                    . 'own check. A constant cannot ask a provider anything; this column names the '
                    . 'method that makes the call and the fragment in it that makes it.');

                [$file, $body] = $this->anchorInMember($citation);

                $this->assertStringNotContainsString('recordVerification(', $body,
                    $type . ' cites ' . $citation['class'] . '::' . $citation['member'] . ' as an '
                    . 'own check noted "' . $parsed['note'] . '", and ' . $file . ' now calls '
                    . 'recordVerification() inside that member. THE ANSWER IS NO LONGER DISCARDED, '
                    . 'which is the good news this row can no longer state: re-classify it and move '
                    . 'the citation to the "what decides it" column. This is the only assertion in '
                    . 'this file that goes red on an IMPROVEMENT, and it is deliberate -- a row '
                    . 'saying "answer discarded" about a gateway that now verifies is as wrong as '
                    . 'one saying the opposite.');
            }
        }

        ksort($tally);
        $expected = self::OWN_CHECK_NOTES;
        ksort($expected);

        $this->assertSame($expected, $tally,
            'The own-check notes in the table are ' . json_encode($tally) . ' against the '
            . json_encode($expected) . ' section 4.5 of ' . self::DOC . ' publishes. One of the '
            . 'two is now wrong, and since that section is the one that says which gateways can be '
            . 'improved WITHOUT a provider credential, the figure is load-bearing: it is the split '
            . 'between first-party work and externally blocked work.');

        $this->assertSame(self::OWN_CHECK_ABSENT, $absent,
            $absent . ' of the NO VERIFICATION PATH rows have no gateway-owned code on the return, '
            . 'against the ' . self::OWN_CHECK_ABSENT . ' section 4.5 publishes as 7 + 7 + 30 = 44. '
            . 'Without this third figure a row could quietly lose its citation and become a dash '
            . 'while the two counts above still held.');

        $this->assertSame(14, $checked,
            'Only ' . $checked . ' own-check citations were read, against the 14 cells measured on '
            . '2026-12-02. This assertion is the one that was absent entirely until then, so a '
            . 'floor that could be satisfied by nothing would be no improvement at all.');
    }

    // =======================================================================================
    // 6. THE NAMED TESTS EXIST, AND SO DOES THE CITED CASE
    // =======================================================================================

    /**
     * EVERY TEST THE TABLE NAMES AS ITS EVIDENCE EXISTS -- AND THE CITED METHOD EXISTS ON IT.
     *
     * "None marked verified without evidence" needs the evidence to be findable. A row naming a
     * test file that was renamed or deleted is a row whose evidence has evaporated, and that reads
     * exactly like a row whose evidence holds.
     *
     * WHAT THIS ASSERTED UNTIL 2026-12-02, AND WHY THAT WAS NOT ENOUGH. It ran
     * `/([A-Za-z0-9_]*Test)\b/` over the cell and checked the CLASS NAME against a basename map.
     * So seven citations carried a line number -- `KhaltiAmountBindingTest:207` -- and the `:207`
     * was simply not read: it could rot to any value, or to none, and this test would stay green.
     * Nobody found out, because nothing looked. Three further holes in the same shape:
     *
     *   - THE BASENAME MAP SILENTLY KEPT THE LAST WINNER. `$files[basename(...)] = $relative`
     *     collapses two test files of the same name into one entry, and this repository really has
     *     a pair: `tests/Unit/ExampleTest.php` and `tests/Feature/ExampleTest.php`. No row cites
     *     `ExampleTest`, so nothing was wrong -- but the resolution was one that CAN be wrong, and
     *     a citation resolved to the wrong file is the failure this whole file exists to prevent.
     *     It is now `assertCount(1, ...)` over every match.
     *   - A TOLERANT REGEX SKIPS WHAT IT CANNOT READ, which reads exactly like finding nothing
     *     wrong. `preg_match_all` over a cell collects the `*Test` names and discards everything
     *     else in it, so a cell could hold a stray word, a lost backtick or a leftover line number
     *     and still pass. The cell is now parsed TOTALLY: it is split on ` + ` and every entry has
     *     to match one of two anchored shapes WHOLE, so anything the grammar cannot read fails by
     *     name. That is `memberCitations()`'s reconstruct-and-compare rule, got from a full-string
     *     match instead of a rebuild.
     *   - IT NEVER ASKED WHICH TEST TO RUN. Five of the seven line citations pointed at an
     *     assertion rather than a declaration, so a reader had to count braces to find the case.
     *
     * NO ANCHOR HERE, AND THAT IS A DELIBERATE DIFFERENCE FROM SECTION 5. An anchor exists there
     * because a production method's NAME says nothing about the row's claim -- `getProductStatus()`
     * outliving the `claimGatewayReturn(` inside it would read as success. A test method's name IS
     * the claim: `test_a_legitimate_nmi_charge_still_writes_its_order` cannot outlive the behaviour
     * it names without being renamed, and a rename is exactly what makes this key go red. An
     * anchor would be a second thing to keep true about one sentence.
     *
     * A CLASS-ONLY CELL IS STILL ACCEPTED, because for 47 rows the evidence really is the whole
     * class: `UnverifiedGatewayStaysPendingTest`'s first case is provider-driven over every
     * unverified gateway. Those rows are not weaker for it -- sections 4 and 5 derive their
     * classification from the code census independently -- and their conversion is a separate
     * slice, not an exemption claimed here.
     *
     * `CitedTestMethodsExistTest` COVERS THIS DOCUMENT AS OF 2026-12-02, and this paragraph said
     * the opposite until then. Its doc corpus was the non-recursive glob naming one level of
     * `docs/development`, which matches no subdirectory, so nothing under the phase folders was in
     * it: measured by driving that gate's own detector over a recursive corpus, 388 further files
     * and 55 findings (60 when re-measured on the integration tip), ZERO of them in this one.
     * Widening was rejected HERE because parking that many foreign findings in its
     * `DECLARED_STALE` is what its own docblock forbids — and it has since been done the other way
     * round: the corpus is all 506 documents and every finding was repaired, with no exemption.
     */
    public function test_every_test_named_in_the_table_exists_and_so_does_the_cited_method(): void
    {
        $rows = $this->rowsFromDocument();
        $files = $this->testFilesByBasename();

        $this->assertGreaterThan(200, count($files), 'The test-file census found almost nothing.');

        $named = 0;
        $methods = 0;

        foreach ($rows as $type => $row) {
            if ($row['test'] === '—') {
                continue;
            }

            foreach ($this->testCitations($type, $row['test']) as $citation) {
                $named++;

                $candidates = $files[$citation['class']] ?? [];

                $this->assertCount(1, $candidates,
                    $type . ' names ' . $citation['class'] . ' as its evidence and ' . count($candidates)
                    . ' files under tests/ carry that name' . ($candidates === [] ? '' : ': '
                    . implode(', ', $candidates)) . '. ZERO means the evidence was renamed, deleted '
                    . 'or moved out of tests/, and a row whose evidence has evaporated reads exactly '
                    . 'like one whose evidence holds. MORE THAN ONE means the citation does not say '
                    . 'which file, so spell more of the path or rename one of them.');

                if ($citation['method'] === null) {
                    continue;
                }

                $methods++;

                $declarations = array_values(array_filter(
                    $this->methodSpansIn($candidates[0]),
                    static fn (array $span): bool => $span['name'] === $citation['method']
                ));

                $this->assertCount(1, $declarations,
                    $type . ' cites ' . $citation['class'] . '::' . $citation['method'] . '() and '
                    . $candidates[0] . ' declares it ' . count($declarations) . ' times. ZERO is a '
                    . 'citation of a case that does not exist -- a reader checks this row by RUNNING '
                    . 'the test it names, and one that names nothing sends them away believing the '
                    . 'row is unproven. Grep for the BEHAVIOUR the row describes rather than for the '
                    . 'old name: a renamed test often means the behaviour changed, so the ROW may be '
                    . 'wrong and not just the citation.');
            }
        }

        $this->assertGreaterThan(55, $named,
            'Only ' . $named . ' test references were checked across ' . count($rows) . ' rows.');

        /*
         * THE METHOD HALF CANNOT GO VACUOUS. Seven cells name a particular case (measured
         * 2026-12-02); without this floor, re-keying every one of them back to a bare class name
         * would leave the loop above checking class names only and reporting success.
         */
        $this->assertGreaterThanOrEqual(7, $methods,
            'Only ' . $methods . ' of the table\'s test citations name a method, against the seven '
            . 'that did on 2026-12-02. A cell that loses its method key loses the only part of this '
            . 'assertion that says WHICH case is the evidence -- and this check would stay green.');
    }

    /**
     * THE GRAMMAR OF A `test` CELL FIRES AND REFUSES, both directions, so the parse cannot be
     * trusted on argument alone.
     *
     * THE NEGATIVE FIXTURES ARE ASSEMBLED FROM FRAGMENTS AT RUN TIME and never written whole.
     * `CitedTestMethodsExistTest` reads every `.php` under `tests/`, including this file, and a
     * literal joining a real test class to an absent `test_` case by a double colon would BE a
     * citation of a test that does not exist -- a finding in that gate, caused by the fixture that
     * proves this one works. THAT IS NOT HYPOTHETICAL: the first draft of this docblock wrote the
     * example out and that gate reported it, along with two placeholders in the grammar above,
     * which is the cheapest possible demonstration that it works. The three are now spelled with
     * angle brackets or taken apart. The POSITIVE fixtures are written whole on purpose, because
     * they name real cases and that gate checking them is a second opinion worth having.
     */
    public function test_the_test_cell_grammar_refuses_a_line_number_and_reads_both_live_shapes(): void
    {
        $classOnly = $this->testCitations('fixture', 'UnverifiedGatewayStaysPendingTest');

        $this->assertSame(
            [['class' => 'UnverifiedGatewayStaysPendingTest', 'method' => null, 'note' => '']],
            $classOnly,
            'a bare class name -- 47 rows of the table -- is no longer read'
        );

        $withNote = $this->testCitations('fixture', 'AuthorizeNetCredentialFailureTest (refusal only)');

        $this->assertSame('refusal only', $withNote[0]['note'],
            'the parenthetical qualification on a cell is dropped rather than carried, so a cell '
            . 'could gain or lose one unnoticed');

        $pair = $this->testCitations(
            'fixture',
            '`PaymentStatusDerivationTest::test_offline_and_unseamed_payment_types_keep_their_behaviour()`'
            . ' + `PaymentStatusDerivationTest::test_the_pos_and_lottery_literals_are_equivalent_to_the_derivation_today()`'
        );

        $this->assertCount(2, $pair, 'a two-entry cell joined by " + " is not being split');
        $this->assertSame('test_offline_and_unseamed_payment_types_keep_their_behaviour', $pair[0]['method']);

        /* THE OLD KEY MUST NOT BE READABLE. This is the shape seven cells carried until 2026-12-02. */
        $lineKey = 'KhaltiAmountBindingTest' . ':' . '207';

        $this->assertStringContainsString('A LINE NUMBER', $this->refusalFor($lineKey),
            'a `Class:line` citation is still accepted by the grammar, so re-pointing a line number '
            . 'rather than converting it would pass this inventory -- which is how it rotted');

        /* And a stray word in a cell is not silently discarded either. */
        $this->assertStringContainsString(
            'grammar',
            $this->refusalFor('UnverifiedGatewayStaysPendingTest and probably others'),
            'text this grammar cannot read is being skipped rather than reported, and a census that '
            . 'quietly ignores what it cannot parse reads exactly like one that found nothing wrong'
        );

        /* A method key naming a case nothing declares reaches the verdict above as a finding. */
        $absent = '`' . 'GatewayClassificationInventoryTest' . '::' . 'test_'
            . 'a_case_this_class_most_certainly_does_not_declare' . '()`';

        $parsed = $this->testCitations('fixture', $absent);

        $this->assertSame('test_a_case_this_class_most_certainly_does_not_declare', $parsed[0]['method'],
            'the grammar did not read a well-formed method key, so the existence check above never '
            . 'runs and every cited case would read as present');

        $declared = array_filter(
            $this->methodSpansIn('tests/Feature/Commerce/GatewayClassificationInventoryTest.php'),
            static fn (array $span): bool => $span['name'] === $parsed[0]['method']
        );

        $this->assertSame([], $declared,
            'this fixture was supposed to name a case that does not exist, and it now does exist'
        );
    }

    // =======================================================================================
    // 7. THE DERIVATION IS EXECUTED, NOT READ
    // =======================================================================================

    /**
     * THE SERVICE REALLY BEHAVES THE WAY THE TABLE DESCRIBES.
     *
     * Everything above compares a document with SOURCE. This compares it with BEHAVIOUR: one
     * representative per classification term is driven through `resolveOrderPaymentStatus()` and
     * the resulting status asserted. Without this the table could describe a derivation the service
     * no longer performs and every structural assertion would still pass.
     *
     * `telegram` IS DELIBERATELY HERE. Section 8 item 1 recorded why: `whatsapp` was in
     * OFFLINE_PAYMENT_TYPES and `telegram` was not, although both are relays with no payment API
     * written by the same writer, so Telegram orders were born Pending and WhatsApp orders Paid.
     * That asymmetry was a business decision for the owner rather than something to fix from a
     * test, and it is now DECIDED -- 2026-11-30, I15, verbatim "Add telegram to the carve-out" --
     * so this expectation reads STATUS_PAID and no longer records a defect. The pair is pinned
     * jointly, on the order row and on the merchant's wallet, by
     * `Tests\Feature\Commerce\TelegramOrderPaymentStatusTest`, which is where a drift between the
     * two relays fails; this case keeps the DOCUMENT honest about the same fact.
     */
    public function test_the_derivation_the_table_describes_is_what_the_service_does(): void
    {
        $verifier = new PaymentVerificationService();

        $expected = [
            // NO VERIFICATION PATH -- the 44. No record, so Pending.
            'stripe' => PaymentVerificationService::STATUS_PENDING,
            'cybersource' => PaymentVerificationService::STATUS_PENDING,
            'payu' => PaymentVerificationService::STATUS_PENDING,
            // RETIRED -- still derives Pending; being refused at the offer is the other control.
            'payhere' => PaymentVerificationService::STATUS_PENDING,
            // EXTERNALLY BLOCKED -- the path exists but nothing recorded here, so Pending.
            'authorizenet' => PaymentVerificationService::STATUS_PENDING,
            // VERIFIED -- the record is what makes these Paid; with none they are Pending too.
            'paymera' => PaymentVerificationService::STATUS_PENDING,
            'nmi' => PaymentVerificationService::STATUS_PENDING,
            'khalti' => PaymentVerificationService::STATUS_PENDING,
            // NO GATEWAY -- the off-gateway arrangements.
            'bank_transfer' => PaymentVerificationService::STATUS_PAID,
            'whatsapp' => PaymentVerificationService::STATUS_PAID,
            'pos' => PaymentVerificationService::STATUS_PAID,
            'lottery product' => PaymentVerificationService::STATUS_PAID,
            // NO GATEWAY -- COD has its own state machine and is Pending until collection.
            'cod' => PaymentVerificationService::STATUS_PENDING,
            // NO GATEWAY -- the asymmetry section 8 item 1 recorded, closed by owner decision I15
            // on 2026-11-30 ("Add telegram to the carve-out"): the two relays now settle alike.
            'telegram' => PaymentVerificationService::STATUS_PAID,
        ];

        foreach ($expected as $type => $status) {
            $this->assertSame($status, $verifier->resolveOrderPaymentStatus(
                $type,
                null,
                '100.00',
                __METHOD__
            ), $type . ' no longer derives ' . $status . ' with no verification record. The table '
                . 'in ' . self::DOC . ' describes the derivation as it was measured; this is a '
                . 'behaviour change and the document has to be re-measured.');
        }

        /*
         * AND THE CONTRAST THAT STOPS THE ABOVE BEING VACUOUS. If the service returned Pending for
         * everything, eleven of the fourteen assertions would pass for the wrong reason. A matching
         * record on an amount-enforced type really does produce Paid.
         */
        $this->assertSame(
            PaymentVerificationService::STATUS_PAID,
            $verifier->resolveOrderPaymentStatus(
                'paymera',
                ['payment_type' => 'paymera', 'expected_amount' => '100.00'],
                '100.00',
                __METHOD__
            ),
            'A matching verification record no longer yields Paid, so the Pending assertions above '
            . 'prove nothing about the derivation.'
        );
    }

    // =======================================================================================
    // 8. THE NON-SELECTABLE ROWS ARE REALLY NOT SELECTABLE
    // =======================================================================================

    /**
     * `other_payment`, `pos` AND `lottery product` CANNOT BE CHOSEN AT A CHECKOUT.
     *
     * The table classifies them NO GATEWAY on that basis, so the basis is asserted rather than
     * stated. `other_payment` is offered in the storefront list with a hard-coded `off` status and
     * is refused by `getValidPaymentTypes()`; the other two are written by code (one of it
     * vendored) and appear in no registry a checkout reads.
     */
    public function test_the_not_selectable_rows_are_really_not_selectable(): void
    {
        $accepted = array_map(
            'strtolower',
            $this->matchesIn(
                $this->memberBody('app/Http/Controllers/PaymentController.php', 'getValidPaymentTypes'),
                "/'([^']+)'/"
            )
        );

        $dispatched = array_map(
            'strtolower',
            $this->matchesIn(
                $this->memberBody('app/Services/PaymentService.php', 'process'),
                "/case\s+'([^']+)'\s*:/"
            )
        );

        $this->assertContains('stripe', $accepted,
            'The accepted-types census does not even contain stripe, so the refusals below are '
            . 'vacuous.');

        foreach (['other_payment', 'pos', 'lottery product'] as $type) {
            $this->assertNotContains($type, $accepted,
                $type . ' is now an accepted checkout payment type. The table classifies it as not '
                . 'selectable, and a shopper being able to choose it changes that.');

            $this->assertNotContains($type, $dispatched,
                $type . ' now has a dispatch arm in PaymentService::process().');
        }

        $rows = $this->rowsFromDocument();

        foreach (['other_payment', 'pos', 'lottery product'] as $type) {
            $this->assertSame('—', $rows[$type]['class'],
                $type . ' has been given a return class; it has no gateway return.');
        }
    }

    /**
     * EVERY SETTINGS ID A BLOCKER NAMES IS A REAL ONE.
     *
     * The blocker column is the half of the table that answers GAP-136's actual instruction --
     * "marking credential-dependent gateways EXTERNALLY BLOCKED rather than untested" -- so where a
     * row says which gateway's credentials would be needed, it must name the `id` the settings
     * screen really uses. Those ids are not the folded payment type: `dpo` is stored under
     * `dpopay`, `senagepay` under `Senangpay`, `paymera` under `Paymera`, `xendit` under `Xendit`.
     * A row naming a non-existent id sends somebody looking for a settings block that is not there.
     */
    public function test_every_settings_id_a_blocker_names_really_exists(): void
    {
        $ids = array_map(
            'strtolower',
            $this->matchesIn(
                $this->memberBody('app/Http/Controllers/PaymentSettingController.php', 'getPaymentGateways'),
                "/'id'\s*=>\s*'([^']+)'/"
            )
        );

        $named = 0;

        foreach ($this->rowsFromDocument() as $type => $row) {
            if (! preg_match('/`([^`]+)` keys/', $row['blocker'], $m)) {
                continue;
            }

            $named++;

            $this->assertContains(strtolower($m[1]), $ids,
                $type . '\'s blocker names `' . $m[1] . '` as its settings id and '
                . 'getPaymentGateways() has no such id. The ids are not the folded payment type -- '
                . 'dpo is stored under dpopay and senagepay under Senangpay -- so this is how a '
                . 'reader gets sent to a settings block that does not exist. Ids: '
                . implode(', ', $ids));
        }

        $this->assertGreaterThan(30, $named,
            'Only ' . $named . ' rows name a settings id; section 5 of ' . self::DOC . ' publishes '
            . '36 rows whose blocker is a provider verify endpoint plus that gateway\'s keys, and '
            . '`paypal`\'s own row (sandbox-only capture, live half disabled) names its keys too.');
    }

    // =======================================================================================
    // 9. THIS FILE CHANGES NOTHING
    // =======================================================================================

    /** The inventory is read-only: no constant here, no app/ edit, no setting written. */
    public function test_this_inventory_writes_nothing(): void
    {
        /*
         * `paypal` JOINED ON 2026-12-14 AND IT WAS A BUSINESS CHANGE, NOT A FIXTURE -- `GAP-483`,
         * under the owner's ruling *"Complete PayPal capture safely in sandbox; keep unverified
         * production payment functionality disabled"*. The enrolment is not optional in that
         * change: `resolveOrderPaymentStatus()`'s *"not enforced -> Paid"* branch would otherwise
         * write the order Paid on a recorded verification WITH NO AMOUNT COMPARISON, which is the
         * trap the `benefit` arm's docblock records. Nothing is taken away by it -- every
         * storefront PayPal order was Pending before, so the comparison can only hold that or
         * improve on it.
         */
        $this->assertSame(
            ['paymera', 'nmi', 'khalti', 'paypal'],
            PaymentVerificationService::ENFORCED_PAYMENT_TYPES,
            'Something in this test run changed ENFORCED_PAYMENT_TYPES. It is a constant, so this '
            . 'can only mean the source changed -- and enrolling a gateway is a business change '
            . '(merchant wallets stop being credited), never a test fixture.'
        );

        $this->assertSame(['payhere', 'yookassa'], RetiredGateways::PROVIDERS);
    }
}
