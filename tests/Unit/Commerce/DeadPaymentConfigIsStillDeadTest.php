<?php

namespace Tests\Unit\Commerce;

use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * P4-F054 — `PaymentService::paymentConfig()` IS DEAD, AND IT IS PINNED DEAD RATHER THAN DELETED.
 * =================================================================================================
 *
 * THE FINDING, RE-DRIVEN AT HEAD AND STILL TRUE. *"`PaymentService::paymentConfig()` is dead code
 * with an uninitialised variable and a dangling PayPal setting name"* — one of the 43 confirmed
 * Phase 04 findings `PHASE-04-FINDINGS-DISPOSITIONS.md` measured as named nowhere but the register.
 * Measured 2026-12-01, all three clauses hold:
 *
 *   - **DEAD.** No call site anywhere in `app/`. The four greps that look like callers are docblock
 *     prose in `PaytmTransactionVerifier` and `PaytmPlatformCredentials` about a DIFFERENT method,
 *     `PaytmPaymentController::paymentConfig()` — which is why this census strips comments before
 *     counting, and why it names the class rather than the bare method.
 *   - **UNINITIALISED.** `$payment_setting` is assigned only inside
 *     `if (auth()->guard('customers')->check())`, and read unconditionally on the next line. For
 *     any caller that is not a signed-in shopper the method reads an undefined variable.
 *   - **DANGLING.** It writes `paypal.live.*` / `paypal.sandbox.*` config keys from settings this
 *     application no longer reads through this path.
 *
 * WHY PINNED AND NOT DELETED, which is a decision and not timidity. `GAP-299` settled the same
 * question on the same kind of code and its answer is recorded: deleting two dead methods *"is the
 * better answer"* in the abstract and was DECLINED on a figure — removing them shifts every line
 * below them, and this repository carries hundreds of `File.php:<n>` citations that no test covers.
 * `PaymentService` is one of the two files `GAP-327` names as carrying *"roughly 460 absolute line
 * citations between them and NO TEST COVERS ANY OF THEM"*. So a deletion here buys tidiness and
 * spends a day of other people's citations.
 *
 * WHAT THE PIN BUYS INSTEAD, and it is the half that matters: **the day this method gains a caller,
 * this test fails.** That is the real risk — not that dead code exists, but that somebody wires it
 * up and gets the uninitialised variable. The pin states the hazard where a caller's author will
 * meet it.
 */
final class DeadPaymentConfigIsStillDeadTest extends TestCase
{
    use StripsSourceComments;

    private const SERVICE = 'app/Services/PaymentService.php';

    /** Every first-party PHP file, with comments stripped. @return array<string,string> */
    private function application(): array
    {
        static $files = null;

        if ($files !== null) {
            return $files;
        }

        $files = [];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(base_path('app'), \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($it as $entry) {
            if ($entry->isFile() && str_ends_with($entry->getFilename(), '.php')) {
                $path = ltrim(str_replace(base_path(), '', $entry->getPathname()), '/');
                $files[$path] = $this->sourceWithoutComments($path);
            }
        }

        return $files;
    }

    public function test_the_premise_the_method_is_still_there_to_be_measured(): void
    {
        $code = $this->sourceWithoutComments(self::SERVICE);

        $this->assertStringContainsString('public function paymentConfig()', $code,
            'PREMISE: `PaymentService::paymentConfig()` is gone. If it was deleted deliberately, '
            . 'delete this file with it and record the deletion against `P4-F054` — but read '
            . '`GAP-299` and `GAP-327` first, because a deletion in this file shifts roughly 460 '
            . 'absolute line citations that no test covers.');
    }

    /**
     * THE CENSUS STRIPS COMMENTS, and this case proves the stripping is doing work rather than
     * returning everything. Two other files discuss a method of the SAME NAME on a different class,
     * so an unstripped search reports callers that do not exist — the exact reading the original
     * finding had to correct for.
     */
    public function test_the_comment_stripping_is_load_bearing(): void
    {
        $raw = (string) file_get_contents(base_path('app/Services/PaytmTransactionVerifier.php'));

        $this->assertStringContainsString('paymentConfig()', $raw,
            'premise: that file still mentions a method of this name in prose. If it stopped, pick '
            . 'another premise rather than dropping this case.');

        $this->assertStringNotContainsString('paymentConfig(',
            $this->sourceWithoutComments('app/Services/PaytmTransactionVerifier.php'),
            'the stripping is not removing that prose, so the call-site census below is counting '
            . 'sentences about the method as uses of it.');
    }

    public function test_nothing_calls_it(): void
    {
        $callers = [];

        foreach ($this->application() as $path => $code) {
            if ($path === self::SERVICE) {
                continue;
            }

            if (! preg_match('/paymentConfig\s*\(/', $code)) {
                continue;
            }

            /*
             * A FILE THAT DEFINES ITS OWN `paymentConfig()` IS CALLING ITS OWN, and this
             * distinction is the whole census. The first version flagged any file mentioning the
             * name and reported MercadoPayment, Skrill, Cashfree, Mollie, PayFast, Paddle,
             * Paystack, Paytabs, Paytm, Razorpay and Flutterwave as callers -- **eleven
             * controllers, every one of them calling `$this->paymentConfig()`, its own method**.
             * That census would have REFUTED a true finding, which is the expensive direction: the
             * dead method would have been recorded as live and nobody would look at it again.
             */
            if (preg_match('/function\s+paymentConfig\s*\(/', $code)) {
                continue;
            }

            $callers[] = $path;
        }

        $this->assertSame([], $callers, sprintf(
            "`PaymentService::paymentConfig()` now has a caller: %s.\n\n"
            . "IT IS NOT SAFE TO CALL. `\$payment_setting` is assigned only inside "
            . "`if (auth()->guard('customers')->check())` and read on the next line unconditionally, "
            . "so any caller that is not a signed-in shopper reads an UNDEFINED VARIABLE. It also "
            . "writes `paypal.live.*` / `paypal.sandbox.*` config from settings this path no longer "
            . "feeds.\n\n"
            . 'Fix the method before wiring it up, or call something else. This pin exists because '
            . 'the hazard is not that the code is dead — it is that somebody revives it.',
            implode(', ', $callers)
        ));
    }

    public function test_the_uninitialised_read_is_still_there_so_a_reviver_is_warned(): void
    {
        $code = $this->sourceWithoutComments(self::SERVICE);
        $start = strpos($code, 'public function paymentConfig()');

        $this->assertNotFalse($start, 'premise: the method was located.');

        $body = substr($code, $start, 900);

        $this->assertStringContainsString("auth()->guard('customers')->check()", $body,
            'the guarded assignment is gone. If `$payment_setting` is now assigned '
            . 'unconditionally the method may be safe to call, and this case and the one above '
            . 'should be re-read together rather than relaxed separately.');

        $this->assertMatchesRegularExpression('/\$payment_setting\[.paypal_mode.\]/', $body,
            'the unconditional read of `$payment_setting` is gone, which is the defect this pin '
            . 'describes. Re-read `P4-F054` before changing this case.');
    }
}
