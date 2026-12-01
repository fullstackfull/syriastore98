<?php

namespace Tests\Unit\Commerce;

use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * P4-F081 — NO DEBUG LOGGING SURVIVES ON A COMMERCE PATH.
 * =================================================================================================
 *
 * THE FINDING, AND IT WAS LIVE AT HEAD. `P4-F081` — *"Debug logging left on the shipping-quote
 * path"* — is one of the 43 confirmed Phase 04 findings that
 * `PHASE-04-FINDINGS-DISPOSITIONS.md` measured as **named nowhere but the findings register**: no
 * test, no matrix row, no gap row. Driven 2026-12-01 and it reproduced exactly:
 *
 *     \Log::info("DEBUG SHIPPING: Weight=$totalWeight, Cost={$shippingMethods->cost}");
 *
 * sat in `CartController`'s shipping-quote arm and ran on **every** quote.
 *
 * WHY IT IS WORTH A TEST RATHER THAN A QUIET DELETION. Three reasons, and the first is the one that
 * makes it more than tidiness.
 *
 *   1. **IT IS A LOG-CONTENT QUESTION, NOT A NOISE ONE.** `CLAUDE.md` records that
 *      `storage/logs/api-*.log` is known to contain plaintext credentials and that the reviewer is
 *      told not to read it. A line that writes commerce figures into the same log on every quote
 *      adds to the pile a human is forbidden to open.
 *   2. **IT RUNS ON A HOT PATH.** The shipping quote is requested from the cart and the checkout,
 *      including on every address change; this wrote a line each time.
 *   3. **A DELETION WITHOUT A RATCHET COMES BACK.** The statement was left behind by a debugging
 *      session, which is the one kind of line that is re-added by the next debugging session. The
 *      census below is what makes the removal stick.
 *
 * THE CENSUS ENUMERATES THE SAFE SET, which is `CLAUDE.md` §3's rule and not a stylistic choice. A
 * list of dangerous spellings is always short by the one nobody thought of — a concatenation census
 * keyed on `'literal' . $var` missed `sprintf`, `implode` and a bare variable, and reported one
 * dynamic raw-SQL site where there are fifteen. So this does not hunt for the word `DEBUG`: it
 * requires every `Log::` call on these files to be one of the levels this codebase uses
 * deliberately — `warning`, `error`, `critical` — and treats `info`, `debug` and `notice` as
 * **debug logging by default**, whatever the message says.
 *
 * AND IT STRIPS COMMENTS FIRST. This very docblock quotes the removed statement, so an unstripped
 * census would be satisfied by the prose describing the thing it measures: `CLAUDE.md` records that
 * trap eight times in three syntaxes, and it has already fired twice on censuses written by this
 * workstream today.
 */
final class NoDebugLoggingOnCommercePathsTest extends TestCase
{
    use StripsSourceComments;

    /**
     * The commerce request paths. Deliberately a short, named list rather than all of `app/`: this
     * asserts a property of the files a shopper's money goes through, and a repository-wide ban on
     * `Log::info` would be a different and much larger decision.
     */
    private const COMMERCE_PATHS = [
        'app/Http/Controllers/CartController.php',
        'app/Http/Controllers/OrderController.php',
        'app/Services/PaymentService.php',
        'app/Services/PaymentVerificationService.php',
    ];

    /** The levels this codebase uses on purpose. Anything else is debug logging by default. */
    private const DELIBERATE_LEVELS = ['warning', 'error', 'critical', 'alert', 'emergency'];

    /**
     * THE DECLARED SET: every `info`/`debug` call on these paths that is NOT the defect, with its
     * reason. Keyed on the MESSAGE, never on a line number — `GAP-304` measured four of five
     * `place_order:<n>` citations stale, and these files move constantly.
     *
     * TWO KINDS, AND THE DISTINCTION IS THE POINT OF DECLARING THEM RATHER THAN RAISING THE
     * ALLOWED LEVELS. A deliberate diagnostic says something a reader of the log can act on; a
     * reported sibling is a finding this workstream is not authorised to fix and must not silently
     * absorb. Both pass the gate; only the first is approved.
     */
    private const KNOWN = [
        /* Deliberate diagnostics. */
        'Delivery Syria outgoing request'
            => 'deliberate: the courier hand-off, and it is REDACTED on purpose -- it logs the '
            . "literal 'Bearer token exists' and a token LENGTH, never the secret",
        'Delivery Syria parcel created successfully'
            => 'deliberate: the courier hand-off succeeded, the other half of the pair above',
        'COD order recorded as pending collection'
            => 'deliberate: the owner-approved COD safe default leaving a trace of itself',
        'Order recorded as Paid, backed by a recorded gateway verification'
            => 'deliberate: the one condition under which an order may be recorded Paid, logged '
            . 'where it happens',

        /*
         * THE THREE REPORTED SIBLINGS ARE FIXED, AND THE ESCALATION IS WHY -- SO THE EXEMPTIONS
         * THEY NEEDED ARE GONE RATHER THAN LEFT BEHIND.
         * =========================================================================================
         *
         * This census found three more sites while closing `P4-F081` and did NOT touch them,
         * because `app/Services/PaymentService.php` is the money lane's file and a gateway payload
         * is not something to edit on the way past. They were reported with evidence instead, and
         * the lane that owns the file fixed all three:
         *
         *   `\Log::info('PAYMERA DEBUG - Final Payload:', $payload)` logged the WHOLE payload,
         *   `terminalId` included -- the merchant's gateway credential beside the username used as
         *   the Bearer token on the next statement. It is now the redacted record below. The two
         *   `\Log::debug($e->getMessage())` sites that swallowed a gateway exception to the level
         *   nobody reads are now `Log::error`.
         *
         * THE EXEMPTION KEYS WERE REMOVED WITH THEM, deliberately. A KNOWN key that matches
         * nothing is not harmless: it is a standing permission for that exact message to come back,
         * and this gate is the only thing that would otherwise have noticed. If
         * `PAYMERA DEBUG - Final Payload:` ever reappears, it fails here, which is the point.
         *
         * AND THE GATE CAUGHT THE FIX ITSELF, which is worth recording: the replacement is
         * `Log::info`, so this census went red on the merge that brought it in. That is not a false
         * positive -- it is the one question this file exists to force somebody to answer about
         * every new `info` on a commerce path -- and the answer here is the entry below, read from
         * the code rather than assumed from the commit message.
         */
        'Paymera outgoing request'
            => 'deliberate: the reconciliation trail for an outgoing payment request, and it is '
            . 'REDACTED on purpose -- it logs `terminal_id_present` and `terminal_id_length`, never '
            . "the terminal id, which is the same shape as the Delivery Syria entry above. Pinned "
            . 'by `PaymentPathLoggingTest::test_the_paymera_payload_log_carries_no_credential`. It '
            . 'replaced the `PAYMERA DEBUG - Final Payload:` site this census reported'
            . '. `GAP-402` carries the residual that remains: an unredacted gateway ERROR '
            . 'message, which also reaches the payer'
            . ' -- AND MEASURED, BECAUSE IT DECIDES WHICH GATE YOU RELY ON: `KNOWN` membership '
            . 'exempts a message at ANY level, so dropping this call back to `Log::debug` is NOT '
            . 'caught here. It is caught by '
            . '`PaymentPathLoggingTest::test_no_payment_path_logs_a_failure_below_the_observability_floor`, '
            . 'which bounds the LEVEL rather than allow-listing the message. The two censuses are '
            . 'complementary and neither is sufficient alone: this one catches an UNDECLARED call, '
            . 'that one catches a DECLARED call at the wrong level. Both directions mutation-proved.',
    ];

    /**
     * @return list<array{file:string,line:int,level:string,snippet:string}>
     */
    private function logCalls(): array
    {
        $calls = [];

        foreach (self::COMMERCE_PATHS as $file) {
            $code = $this->sourceWithoutComments($file);

            /*
             * THE WORD BOUNDARY IS LOAD-BEARING. Without the lookbehind this pattern matched the
             * TAIL of `\App\Models\AuditLog::record()` and `ActivityLog::order_entry()` -- this
             * codebase's own audit facades -- and reported ten of them as debug logging. A census
             * that reports a domain audit record as a debug statement is one nobody will act on.
             */
            if (! preg_match_all('/(?<![A-Za-z_\\\\])\\\\?Log::(\w+)\s*\(/', $code, $m, PREG_OFFSET_CAPTURE)) {
                continue;
            }

            foreach ($m[1] as $i => [$level, $offset]) {
                $snippet = preg_replace('/\s+/', ' ', substr($code, $m[0][$i][1], 160));

                /* The first argument, which is the stable key: a message literal or an expression. */
                preg_match('/Log::\w+\s*\(\s*(?:\'([^\']*)\'|"([^"]*)"|(\$[^,)]+))/', $snippet, $arg);

                $calls[] = [
                    'file' => $file,
                    'line' => substr_count(substr($code, 0, $offset), "\n") + 1,
                    'level' => strtolower($level),
                    'message' => trim(($arg[1] ?? '') . ($arg[2] ?? '') . ($arg[3] ?? '')),
                    'snippet' => $snippet,
                ];
            }
        }

        return $calls;
    }

    /**
     * THE PREMISE. A census that finds no `Log::` calls at all passes every assertion built on it,
     * and this project's most common failure is a test that is green because it measured nothing.
     */
    public function test_the_premise_the_census_finds_the_logging_that_is_there(): void
    {
        $calls = $this->logCalls();

        $this->assertGreaterThan(3, count($calls),
            'PREMISE: fewer than four `Log::` calls were found across the commerce paths. These '
            . 'files do log deliberately — abandoned-cart nudges, refused quantities, a product '
            . 'from another store — so a near-empty census means the scan is broken, not that the '
            . 'logging is gone.');

        $levels = array_unique(array_column($calls, 'level'));

        $this->assertContains('warning', $levels,
            'PREMISE: no `Log::warning` was found. Those are the deliberate ones this census is '
            . 'built to allow, so their absence means it is measuring the wrong thing.');
    }

    public function test_the_comment_stripping_is_load_bearing(): void
    {
        $raw = (string) file_get_contents(base_path('tests/Unit/Commerce/NoDebugLoggingOnCommercePathsTest.php'));

        $this->assertStringContainsString('DEBUG SHIPPING', $raw,
            'premise: this file quotes the removed statement in its docblock, which is what makes '
            . 'the stripping below load-bearing. If the quotation went, pick another premise — do '
            . 'not drop this case.');

        $this->assertStringNotContainsString('DEBUG SHIPPING',
            $this->sourceWithoutComments('app/Http/Controllers/CartController.php'),
            'the removed debug statement is back in CartController.');
    }

    public function test_no_commerce_path_carries_debug_level_logging(): void
    {
        $debug = [];

        foreach ($this->logCalls() as $call) {
            if (in_array($call['level'], self::DELIBERATE_LEVELS, true)) {
                continue;
            }

            if (array_key_exists($call['message'], self::KNOWN)) {
                continue;
            }

            $debug[] = sprintf('%s:%d  Log::%s  %s',
                $call['file'], $call['line'], $call['level'], $call['snippet']);
        }

        $this->assertSame([], $debug, sprintf(
            "%d debug-level log call(s) on a commerce path:\n  %s\n\n"
            . "`P4-F081` was exactly this: `\\Log::info(\"DEBUG SHIPPING: Weight=…, Cost=…\")` in "
            . "CartController's shipping-quote arm, running on EVERY quote. It is not only noise — "
            . "`CLAUDE.md` records that `storage/logs/api-*.log` is known to hold plaintext "
            . "credentials and that a reviewer is told not to read it, so commerce figures written "
            . "beside them add to a pile a human may not open.\n\n"
            . 'If a line here is genuinely deliberate, use `Log::warning` and say in a comment what '
            . 'a reader of the log is meant to DO about it — which is the distinction between a '
            . 'diagnostic and a debug statement.',
            count($debug),
            implode("\n  ", $debug)
        ));
    }
}
