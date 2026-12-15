<?php

namespace Tests\Feature\Security;

use Tests\Support\StripsSourceComments;

/**
 * WHAT A PAYMENT PATH MAY WRITE TO A LOG FILE, AND AT WHAT LEVEL.
 * =================================================================================================
 *
 * Two different defects, found by another lane's debug-logging census, in the two files that build
 * the outgoing gateway requests.
 *
 * **(A) A GATEWAY PAYLOAD LOGGED IN FULL.** `PaymentService` built the Paymera request and then
 * wrote the whole array into the log as its context. The sensitive field is `terminalId` — the
 * merchant's Paymera terminal identifier, which together with the username used as the Bearer token
 * IS that merchant's gateway credential. **Measured rather than assumed: there is no cardholder
 * data on this path** — the shopper pays on Paymera's own page and the payload carries only `lang`,
 * `terminalId`, `amount`, two callback URLs and a note — so the finding is a MERCHANT CREDENTIAL AT
 * REST in a file whose retention nobody has reasoned about, not a PAN. That is narrower than the
 * worst case and still the kind of thing that must not be in a log.
 *
 * THIS PROJECT ALREADY KNOWS HOW TO DO IT: the Delivery Syria hand-off in the same file logs
 * `'authorization' => 'Bearer token exists'` and a `token_length`, never the secret. That is the
 * pattern, and it is what the Paymera log now follows.
 *
 * **(B) A GATEWAY EXCEPTION SWALLOWED TO A LEVEL NOBODY READS.** Three `Log::debug($e->getMessage())`
 * sites — two in `PaymentService` (PayHere, SenangPay) and one in `SenangPayController`. `debug` is
 * **below the observability inventory's floor**: `SecurityLogInventoryTest::LEVELS` is literally
 * `['critical', 'warning']`, so a gateway failure logged at `debug` is invisible to the only census
 * that asks "when this fires in production, where does it land and who reads it". A payment that
 * fails silently is the worst shape of all on this path.
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * WHY THESE ARE SOURCE CENSUSES AND NOT BEHAVIOUR TESTS, STATED RATHER THAN HIDDEN
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * All four sites sit inside `private` methods that build a live third-party request: reaching them
 * needs the gateway's credentials and its SDK. One of them — `processPaymera00000()`, which held
 * the payload log — is not reachable at all (see
 * {@see test_premise_the_payload_log_lived_in_an_unreachable_method()}). So what can be asserted
 * here is WHAT THE CODE SAYS, and that is asserted with comments stripped, because a census over
 * source that reads its own justification is the trap CLAUDE.md records nine times.
 *
 * AND THE HUNT IS INVERTED, which is the project's other standing rule about censuses: a list of
 * dangerous spellings is always short by the one nobody thought of, so this ENUMERATES THE SAFE
 * LEVELS and treats anything else as a finding, rather than grepping for `debug`.
 */
class PaymentPathLoggingTest extends SecurityTestCase
{
    use StripsSourceComments;

    /**
     * The two files that build an outgoing gateway request from a shopper's or merchant's checkout.
     *
     * Scoped deliberately. This is not a repository-wide logging policy — `info` is legitimate in
     * plenty of places — it is the rule for the files where a log line sits beside a credential and
     * a payment.
     */
    private const PAYMENT_FILES = [
        'app/Services/PaymentService.php',
        'app/Http/Controllers/SenangPayController.php',
    ];

    /**
     * The levels the observability inventory covers, and therefore the levels a payment failure may
     * be reported at.
     *
     * Copied from `SecurityLogInventoryTest::LEVELS` in substance, and asserted against it by
     * {@see test_premise_the_observability_floor_is_what_this_test_thinks_it_is()} rather than
     * trusted — a duplicated figure is only safe if something checks it.
     */
    private const INVENTORIED_LEVELS = ['critical', 'warning'];

    /**
     * The levels a payment path may use, each with the reason it is on the list.
     *
     * **THIS LIST IS A CORRECTION, AND THE FIRST VERSION OF IT WOULD HAVE DEMANDED A 21-SITE
     * REWRITE OF SOMEBODY ELSE'S CODE.** It began as `INVENTORIED_LEVELS` plus `info`, which made
     * every one of `PaymentService`'s `Log::error` calls a finding. They are not:
     * `SecurityLogInventoryTest`'s own docblock says `error` is left out of the inventory because
     * it *"is almost entirely pre-existing third-party-integration failure reporting"* and
     * *"enumerating them would bury the ones that are signals"* — a deliberate, documented choice,
     * not an oversight. Converting 21 of them to `warning` would do exactly the burying that
     * choice avoids, and it is nobody's remit in a redaction slice.
     *
     *   `critical`, `warning` — inventoried, so a reader can find out where the line lands.
     *   `error`              — NOT inventoried, by that file's documented choice, but read: it is
     *                          this codebase's established level for a third-party failure.
     *   `info`               — a deliberate record of an OUTGOING call (the Delivery Syria and
     *                          Paymera request logs), not a failure report.
     *
     * Everything else is a finding: `debug` and `notice` are below anything anyone reads, and
     * `alert`/`emergency` would be uninventoried at the top end. None of the latter two exist
     * today, and they are named so the rule does not have to be re-derived when one appears —
     * CLAUDE.md's point that a list of dangerous spellings is always short by the one nobody
     * thought of.
     */
    private const PERMITTED_LEVELS = ['critical', 'warning', 'error', 'info'];

    /*
    |--------------------------------------------------------------------------
    | PREMISES
    |--------------------------------------------------------------------------
    */

    /**
     * THE FLOOR THIS TEST ENFORCES IS THE FLOOR THE INVENTORY ACTUALLY HAS.
     *
     * If `SecurityLogInventoryTest` ever widened to `info`, the rule below would be enforcing a
     * stricter policy than the reason given for it, and the docblock above would be wrong. So the
     * claim is read from that file rather than restated here.
     */
    public function test_premise_the_observability_floor_is_what_this_test_thinks_it_is(): void
    {
        $census = (string) file_get_contents(
            base_path('tests/Feature/Security/SecurityLogInventoryTest.php')
        );

        $this->assertStringContainsString(
            "private const LEVELS = ['critical', 'warning'];",
            $census,
            'PREMISE: the observability inventory covers exactly `critical` and `warning`. This '
            . 'test forbids `debug` on a payment path BECAUSE of that floor, so if the floor moved '
            . 'the reason moved with it and both this rule and its docblock need re-reading.'
        );
    }

    /**
     * THE PAYLOAD LOG LIVED IN A METHOD NOTHING CALLS, and the brief said it was a live path.
     *
     * Recorded because it changes the severity, not because it changes what to do.
     * `PaymentService::processPaymera00000()` is `private` and has **no caller**: the gateway switch
     * dispatches to `processPaymera()`, and that method — the live one — does not log its payload at
     * all. So the credential exposure was LATENT rather than live.
     *
     * It is still redacted, for the reason a latent exposure is worth closing: the method is a
     * copy of the live one, kept in the tree, and a copy is exactly what someone revives. Deleting
     * it would be the better end state and is NOT done here, because removing a method from a
     * payment service is a scope call for the integrator rather than a redaction.
     *
     * THE PREMISE IS ASSERTED IN BOTH DIRECTIONS: the dead method exists and has no caller, and the
     * live one exists and is dispatched to. If either changes, the severity statement above is
     * stale and this case says so.
     */
    public function test_premise_the_payload_log_lived_in_an_unreachable_method(): void
    {
        $source = $this->sourceWithoutComments('app/Services/PaymentService.php');

        $this->assertStringContainsString('function processPaymera00000(', $source,
            'PREMISE: the dead copy still exists. If it was deleted, this case and the severity '
            . 'note above should go with it.');
        $this->assertStringContainsString('function processPaymera(', $source,
            'PREMISE: and the live one exists.');

        /* The dispatch goes to the LIVE one. */
        $this->assertStringContainsString('$this->processPaymera($request, $slug, $cartList)', $source,
            'PREMISE: the gateway switch dispatches to processPaymera().');

        /*
         * And nothing calls the dead one. Counted over the WHOLE application, not this file, because
         * a caller elsewhere would make it live and the whole severity statement wrong.
         */
        $callers = [];

        foreach ($this->applicationPhpFiles() as $relative) {
            $body = $this->sourceWithoutComments($relative);

            if (preg_match('/(?:\$this|self|static)\s*(?:->|::)\s*processPaymera00000\s*\(/', $body) === 1) {
                $callers[] = $relative;
            }
        }

        $this->assertSame([], $callers,
            'processPaymera00000() HAS A CALLER NOW, so the payload log was on a LIVE payment path '
            . 'and the severity recorded for it is understated. Re-read it: '
            . implode(', ', $callers));
    }

    /**
     * THE LEVEL SCANNER DOES NOT MATCH A DOMAIN CLASS WHOSE NAME ENDS IN `Log`.
     *
     * **THE DEFECT THIS PINS WAS MINE, AND I HAD BEEN WARNED ABOUT IT.** The brief said the census
     * that found these four sites had two defects of its own, the first being that it *"matched the
     * tail of `AuditLog::record()` and so reported ten domain audit records as debug logging"*. My
     * first pattern was `/\\?Log::(\w+)\s*\(/` and it did the same thing one file over, reporting
     * `ActivityLog::order_entry([...])` as a log level named `order_entry`.
     *
     * A FALSE POSITIVE IN A CENSUS IS NOT COSMETIC, in this repository's own words: it trains a
     * reader to resync the expected list without looking, which is how a REAL finding later slips
     * through. And this one pointed at a domain audit record on a money path — the reader's natural
     * next move is to "fix" it.
     *
     * BOTH DIRECTIONS ON A FIXTURE, because a look-behind that excluded too much would stop seeing
     * the `\Log::` spelling this very file uses, and every rule above would quietly measure
     * nothing.
     */
    public function test_premise_the_level_scanner_does_not_match_a_domain_class(): void
    {
        $pattern = '/(?<![A-Za-z0-9_])\\\\?Log::(\w+)\s*\(/';

        $shouldNotMatch = [
            'a domain class ending in Log' => 'ActivityLog::order_entry([1, 2]);',
            'the audit record the other census tripped on' => 'AuditLog::record($x);',
            'a longer one' => 'MyCustomLog::debug($e);',
        ];

        foreach ($shouldNotMatch as $why => $code) {
            $this->assertSame(0, preg_match_all($pattern, $code, $ignored),
                'THE SCANNER MATCHES A DOMAIN CLASS (' . $why . '), so it reports application '
                . 'records as logging. That is the false positive the brief warned about, and it '
                . 'points a reader at code that is not a finding: ' . $code);
        }

        $shouldMatch = [
            'the leading-backslash spelling this file uses' => ['\Log::warning($m, []);', 'warning'],
            'the imported spelling' => ['Log::info($m, []);', 'info'],
            'the forbidden one' => ['\Log::debug($e->getMessage());', 'debug'],
        ];

        foreach ($shouldMatch as $why => [$code, $expected]) {
            $this->assertSame(1, preg_match($pattern, $code, $m),
                'THE SCANNER STOPPED SEEING A REAL LOG CALL (' . $why . '), so every rule in this '
                . 'file measures nothing: ' . $code);
            $this->assertSame($expected, $m[1], 'and it reads the level: ' . $code);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | THE TWO RULES
    |--------------------------------------------------------------------------
    */

    /**
     * (B) NO PAYMENT PATH REPORTS A FAILURE BELOW THE OBSERVABILITY FLOOR.
     *
     * Three sites wrote `Log::debug($e->getMessage())` in a `catch` and then redirected the payer
     * back with the message. The redirect is the user-visible half and is untouched; what is fixed
     * is that the server's own record of a failed payment sat at a level no census reads and no
     * operator looks at.
     *
     * ENUMERATES THE SAFE LEVELS rather than hunting for `debug`, per CLAUDE.md: a census keyed on
     * the dangerous spelling is short by the one nobody thought of — `notice`, `alert` and
     * `emergency` are all equally outside the inventory, and nobody would have listed them.
     */
    public function test_no_payment_path_logs_a_failure_below_the_observability_floor(): void
    {
        $offenders = [];

        foreach (self::PAYMENT_FILES as $relative) {
            $source = $this->sourceWithoutComments($relative);

            /*
             * `(?<![A-Za-z0-9_])` AND I NEEDED IT, which is the point of writing it down.
             *
             * The pattern was `/\\?Log::(\w+)\s*\(/` and it matched the TAIL of
             * `ActivityLog::order_entry([...])` — reporting a domain activity record as a log
             * level called `order_entry`. That is EXACTLY the defect the brief warned this family
             * of censuses already had elsewhere, where it matched the tail of `AuditLog::record()`
             * and reported ten domain audit records as debug logging. Reproduced here within the
             * hour, by me, having been told about it.
             *
             * The look-behind excludes a preceding letter, digit or underscore while still
             * admitting the leading backslash this file uses (`\Log::`), because a backslash is
             * not in the class. Pinned by
             * {@see test_premise_the_level_scanner_does_not_match_a_domain_class()}.
             */
            preg_match_all('/(?<![A-Za-z0-9_])\\\\?Log::(\w+)\s*\(/', $source, $found);

            foreach ($found[1] as $level) {
                if (in_array($level, self::PERMITTED_LEVELS, true)) {
                    continue;
                }

                $offenders[] = $relative . ' :: Log::' . $level;
            }
        }

        sort($offenders);

        $this->assertSame(
            [],
            $offenders,
            "A PAYMENT PATH REPORTS SOMETHING AT A LEVEL THE OBSERVABILITY INVENTORY CANNOT SEE.\n\n"
            . 'SecurityLogInventoryTest covers `critical` and `warning` only — by that file\'s own '
            . "design — so a gateway failure at `debug`, `notice` or `alert` is invisible to the "
            . "one census that asks where a line lands and who reads it. Three `Log::debug(\$e->"
            . "getMessage())` sites were exactly that: a payment failed, the payer was redirected "
            . "with the message, and the server's own record was unreadable.\n\n"
            . "Report a failure at `warning` (or `critical`), with context, and add its inventory "
            . "row -- which is strictly better than `error`, the level this codebase already uses "
            . "for a third-party failure and which the inventory deliberately does not cover. "
            . "`info` is permitted for a deliberate record of an outgoing call.\n  "
            . implode("\n  ", $offenders)
        );
    }

    /**
     * (A) THE PAYMERA PAYLOAD LOG CARRIES NO CREDENTIAL.
     *
     * The array is still logged — it is the reconciliation trail for an outgoing payment request,
     * and losing it would be a different kind of regression — but `terminalId` is replaced by a
     * presence-and-length statement, which is the Delivery Syria pattern in this same file.
     *
     * KEYED ON THE LOG STATEMENT, not on the file: `$payload` legitimately exists either side of
     * the call, and `terminalId` legitimately appears in the array being BUILT. A whole-file
     * assertion would be measuring the construction of the request, which is not the finding.
     */
    public function test_the_paymera_payload_log_carries_no_credential(): void
    {
        $source = $this->sourceWithoutComments('app/Services/PaymentService.php');

        $at = strpos($source, "'PAYMERA DEBUG - Final Payload:'");

        if ($at === false) {
            $at = strpos($source, 'Paymera outgoing request');
        }

        $this->assertNotFalse($at,
            'PREMISE: the Paymera outgoing-request log must still exist. If it was DELETED rather '
            . 'than redacted that is a defensible choice, but it is a different one and this case '
            . 'has to be rewritten to say so — silently losing the reconciliation trail for an '
            . 'outgoing payment request is not an improvement.');

        $statement = $this->statementAt($source, $at);

        /*
         * THE SHAPE FORBIDDEN IS THE WHOLE ARRAY AS A VALUE, NOT THE WORD `$payload`.
         *
         * The first version of this assertion was `assertStringNotContainsString('$payload', ...)`
         * and it refused the CORRECT fix: the redacted log reads `$payload['lang']`,
         * `$payload['amount']` and the two URLs — named fields, none of them secret — which is
         * exactly what it should do. A census that forbids a variable's NAME cannot tell "logged
         * the credential" from "logged the amount", so it forbids the remedy along with the defect.
         *
         * `, $payload)` is the whole array as the context argument; `=> $payload` is the whole
         * array under a key. A subscript is a named field and is allowed. That is the same
         * whitelist-the-safe-shape rule CLAUDE.md gives for the raw-SQL census, applied to a log
         * context.
         */
        $this->assertDoesNotMatchRegularExpression('/,\s*\$payload\s*[\),]/', $statement,
            'THE WHOLE OUTGOING PAYLOAD IS BEING LOGGED AGAIN, as the context argument. It carries '
            . '`terminalId`, the merchant\'s Paymera terminal identifier, which with the username '
            . 'used as the Bearer token is that merchant\'s gateway credential — at rest, in a '
            . 'file whose retention nobody has reasoned about. Log the fields that are not secrets, '
            . 'and state the credential\'s presence and length as the Delivery Syria hand-off in '
            . 'this same file does. Statement: ' . $statement);
        $this->assertDoesNotMatchRegularExpression('/=>\s*\$payload\s*[\),]/', $statement,
            'and not under a key either — `\'payload\' => $payload` is the same array in the same '
            . 'file with one more step. Statement: ' . $statement);

        /*
         * AND THE SAME LESSON A SECOND TIME, which is why it is written down rather than quietly
         * fixed: `assertStringNotContainsString('$terminal_id', ...)` also refused the correct
         * fix, because the Delivery Syria pattern DERIVES from the secret — `strlen($secret)` —
         * and a derivation necessarily names it. Twice in one case, a census keyed on a NAME
         * refused the remedy it was written to require. The value, not the name, is the thing.
         */
        $this->assertDoesNotMatchRegularExpression('/=>\s*\$terminal_id\s*[\),]/', $statement,
            'THE CREDENTIAL IS LOGGED AS A VALUE. Redacting the array while passing the same '
            . 'terminal id beside it is the same exposure with more steps. A length and a presence '
            . 'flag are derivations and are the point of the pattern; the value is not. '
            . 'Statement: ' . $statement);
        $this->assertDoesNotMatchRegularExpression('/,\s*\$terminal_id\s*[\),]/', $statement,
            'and not as a positional argument either');

        /*
         * THE OTHER DIRECTION, so "no credential" cannot be satisfied by logging nothing: the line
         * must still identify the request. Without this half, deleting every field would pass.
         */
        $this->assertStringContainsString('terminal_id_length', $statement,
            'the credential\'s LENGTH is still recorded, which is what makes a misconfigured '
            . 'terminal id diagnosable without putting it in the file — the Delivery Syria pattern '
            . '(`token_length`) in this same service');
        $this->assertStringContainsString("'amount'", $statement,
            'and the amount, which is the figure a reconciliation actually needs');
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    /**
     * One statement, bounded by its own terminating `;` rather than by a character count.
     *
     * The same instrument, and the same reason, as `RefundSettlementCarriesTheTaxTest::
     * statementAt()`: a fixed window overruns a short statement into the next one and truncates a
     * long one, and this project has measured both directions on a single file.
     */
    private function statementAt(string $source, int $at): string
    {
        $end = strpos($source, ';', $at);

        $this->assertNotFalse($end,
            'the log statement at offset ' . $at . ' has no terminating `;`, so this census cannot '
            . 'bound it. Read the file rather than widening a window.');

        return substr($source, $at, $end - $at + 1);
    }

    /** @return array<int, string> every PHP file under `app/`, relative to the base path. */
    private function applicationPhpFiles(): array
    {
        $found = [];

        $walker = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(base_path('app'), \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($walker as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $found[] = ltrim(str_replace(base_path(), '', $file->getPathname()), '/');
            }
        }

        sort($found);

        return $found;
    }
}
