#!/usr/bin/env python3
"""
WHAT A PAYMENT PATH MAY WRITE TO A LOG FILE — MUTATIONS FOR THE REDACTION AND THE THREE RAISED
LEVELS.

NINE one-change mutations, 9 CAUGHT, each applied alone, run, and reverted byte-for-byte by
`tests/Support/bin/mutate.py`.

TWO DEFECTS, FOUND BY ANOTHER LANE'S DEBUG-LOGGING CENSUS.

  (A) THE REDACTION (1-3). `PaymentService` logged the whole outgoing Paymera payload, whose
      `terminalId` is the merchant's terminal identifier — with the username used as the Bearer
      token on the next statement, that is the merchant's gateway credential, at rest. (L1) is the
      revert. (L2) logs the credential BESIDE the redaction, which is the same exposure with one
      more step and is what a careless "fix" produces. (L3) DELETES the log instead of redacting
      it, which loses the reconciliation trail for an outgoing payment request — a different gap,
      not an improvement, so the case asserts the record is still there.

  (B) THE LEVELS (4-7). Three `Log::debug($e->getMessage())` sites in a `catch`, below the
      observability inventory's floor (`SecurityLogInventoryTest::LEVELS` is
      `['critical', 'warning']`), so a failed payment left no record anything reads while the payer
      was redirected with the gateway's message. (L4-L6) drop each back to `debug`. (L7) is the one
      that matters most for the census's SHAPE: it reports at `notice` — a level nobody would have
      thought to forbid — which is why the rule enumerates the PERMITTED levels instead of hunting
      for `debug`.

  THE CENSUS'S OWN TWO DEFECTS (8-9), and the first was MINE.
      (L8) removes the look-behind from the level scanner, and `ActivityLog::order_entry([...])`
      matches again as a level called `order_entry`. **That is exactly the defect the brief warned
      this family of censuses already had** — it matched the tail of `AuditLog::record()` and
      reported ten domain audit records as debug logging — and I reproduced it within the hour,
      having been told. A false positive here points a reader at a domain audit record on a money
      path, and the natural next move is to "fix" it.
      (L9) gives `processPaymera00000()` a caller. That method held the payload log and is
      reachable from nowhere, so the exposure was LATENT rather than live; if it ever becomes live,
      the recorded severity is understated and the premise case says so.

Run it from the repository root: `python3 -I tests/Support/bin/mutate-payment-path-logging.py`.
"""

from __future__ import annotations

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

SVC = 'app/Services/PaymentService.php'
SP = 'app/Http/Controllers/SenangPayController.php'
T = 'tests/Feature/Security/PaymentPathLoggingTest.php'
LEVEL = 'test_no_payment_path_logs_a_failure_below_the_observability_floor'
CRED = 'test_the_paymera_payload_log_carries_no_credential'
SCAN = 'test_premise_the_level_scanner_does_not_match_a_domain_class'
DEAD = 'test_premise_the_payload_log_lived_in_an_unreachable_method'

REDACTED_HEAD = """            \\Log::info('Paymera outgoing request', [
                'order_id' => $orderId,
                'store_id' => $store->id ?? null,
                'terminal_id_present' => $terminal_id !== null && $terminal_id !== '',
                'terminal_id_length' => strlen((string) $terminal_id),"""

MUTATIONS = [
    # ---- the revert: the payload goes back in whole ----
    Mutation('L1  the whole payload is logged again (the pre-fix state)',
             SVC, REDACTED_HEAD,
             """            \\Log::info('PAYMERA DEBUG - Final Payload:', $payload);
            $ssUnusedRedaction = [
                'order_id' => $orderId,
                'store_id' => $store->id ?? null,
                'terminal_id_present' => $terminal_id !== null && $terminal_id !== '',
                'terminal_id_length' => strlen((string) $terminal_id),""",
             T, CRED),

    Mutation('L2  the credential is logged beside the redaction (same exposure, more steps)',
             SVC, "                'terminal_id_length' => strlen((string) $terminal_id),",
             "                'terminal_id_length' => strlen((string) $terminal_id),\n                'terminal_id' => $terminal_id,",
             T, CRED),

    Mutation('L3  the log is DELETED rather than redacted, losing the reconciliation trail',
             SVC, REDACTED_HEAD,
             """            $ssDeletedLog = [
                'order_id' => $orderId,
                'store_id' => $store->id ?? null,
                'terminal_id_present' => $terminal_id !== null && $terminal_id !== '',
                'terminal_id_length' => strlen((string) $terminal_id),""",
             T, CRED),

    # ---- the three raised levels ----
    Mutation('L4  the PayHere failure drops back to debug',
             SVC, "            \\Log::warning('PayHere checkout could not be started;",
             "            \\Log::debug('PayHere checkout could not be started;", T, LEVEL),

    Mutation('L5  the SenangPay storefront failure drops back to debug',
             SVC, "            \\Log::warning('SenangPay checkout could not be started;",
             "            \\Log::debug('SenangPay checkout could not be started;", T, LEVEL),

    Mutation('L6  the SenangPay PLAN failure drops back to debug',
             SP, "                    \\Log::warning('SenangPay plan checkout could not be started;",
             "                    \\Log::debug('SenangPay plan checkout could not be started;", T, LEVEL),

    Mutation('L7  a failure is reported at `notice`, the level nobody thought to forbid',
             SVC, "            \\Log::warning('PayHere checkout could not be started;",
             "            \\Log::notice('PayHere checkout could not be started;", T, LEVEL),

    # ---- the scanner's own defect ----
    Mutation('L8  the level scanner loses its look-behind (ActivityLog:: matches again)',
             'tests/Feature/Security/PaymentPathLoggingTest.php',
             "$pattern = '/(?<![A-Za-z0-9_])\\\\\\\\?Log::(\\w+)\\s*\\(/';",
             "$pattern = '/\\\\\\\\?Log::(\\w+)\\s*\\(/';",
             T, SCAN),

    # ---- the dead-method premise ----
    Mutation('L9  the dead method gains a caller, so the severity statement is understated',
             SVC, "                return $this->processPaymera($request, $slug, $cartList); ",
             "                return $this->processPaymera00000($request, $slug); ",
             T, DEAD),
]

if __name__ == '__main__':
    print(__doc__)
    sys.exit(run(MUTATIONS))
