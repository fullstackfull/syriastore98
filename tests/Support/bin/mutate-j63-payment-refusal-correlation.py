#!/usr/bin/env python3
"""
MUTATION PROOF FOR OWNER DECISION `J63` — a generic payer-facing refusal plus a correlation
reference, with the gateway's own words kept in a redacted operator log.

Every assertion in `PaymentRefusalCorrelationTest` is mutated at the thing it claims to measure,
because this file has four claims that can each hold for the wrong reason:

  * the payer gets the GENERIC sentence  -> mutate the flash back to the gateway's message;
  * the payer gets a REFERENCE           -> mutate the reference out of the flash;
  * the reference is the SAME one logged -> mutate the log to mint its own;
  * the credential is REDACTED           -> mutate the order of redact/truncate, and the
                                            empty-secret guard.

The redact/truncate ORDER mutation is the one worth reading: it is the implementation anybody would
write first, it ships a sixteen-character prefix of a merchant's gateway credential, and the test
case that catches it only works because its padding is computed rather than rounded. The first form
of that case used 290 characters of padding, put the credential wholly beyond the cut, and PASSED
against unredacted code by measuring the truncation.
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, run  # noqa: E402

TEST = 'tests/Feature/Security/PaymentRefusalCorrelationTest.php'
FUNNEL = 'app/Services/PaymentFailure.php'
REFERENCE = 'app/Support/Payments/PaymentCorrelation.php'
SERVICE = 'app/Services/PaymentService.php'

MUTATIONS = [
    # ---- the payer's half -----------------------------------------------------------------------
    Mutation(
        name='the flash carries the gateway message again',
        path=FUNNEL,
        old="            . ' ' . __('Reference') . ': ' . $reference",
        new="            . ' ' . $e->getMessage()",
        test_file=TEST,
        filter='test_the_payer_is_given_the_generic_refusal_and_a_reference',
    ),
    Mutation(
        name='the reference is dropped from the flash',
        path=FUNNEL,
        old="            . ' ' . __('Reference') . ': ' . $reference",
        new="",
        test_file=TEST,
        filter='test_the_payer_is_given_the_generic_refusal_and_a_reference',
    ),
    Mutation(
        name='the logged reference is minted separately from the shown one',
        path=FUNNEL,
        old="            'reference' => $reference,",
        new="            'reference' => PaymentCorrelation::reference(),",
        test_file=TEST,
        filter='test_the_reference_shown_to_the_payer_is_the_one_written_to_the_log',
    ),
    Mutation(
        name='the reference alphabet readmits the glyphs a human cannot dictate',
        path=REFERENCE,
        old="public const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';",
        new="public const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';",
        test_file=TEST,
        filter='test_a_reference_is_random_and_encodes_nothing',
    ),
    Mutation(
        name='the reference becomes a counter, so it is guessable and encodes the order of failures',
        path=REFERENCE,
        old="            $reference .= $symbols[random_int(0, $last)];",
        new="            $reference .= $symbols[$i % ($last + 1)];",
        test_file=TEST,
        filter='test_a_reference_is_random_and_encodes_nothing',
    ),

    # ---- the operator's half --------------------------------------------------------------------
    Mutation(
        name='the diagnostic is deleted instead of moved',
        path=FUNNEL,
        old="            'message' => self::diagnostic($e->getMessage(), $redact),",
        new="            'message' => '',",
        test_file=TEST,
        filter='test_the_gateways_own_words_still_reach_the_operator_log',
    ),
    Mutation(
        name='the credential is not redacted at all',
        path=FUNNEL,
        old="            $message = str_replace($secret, '[redacted]', $message);",
        new="            $message = $message;",
        test_file=TEST,
        filter='test_a_credential_the_handler_holds_is_redacted_from_the_log',
    ),
    Mutation(
        name='TRUNCATE BEFORE REDACT -- the implementation anybody writes first',
        path=FUNNEL,
        old="""        foreach ($secrets as $secret) {
            $message = str_replace($secret, '[redacted]', $message);
        }

        return substr($message, 0, self::MESSAGE_LIMIT);""",
        new="""        $message = substr($message, 0, self::MESSAGE_LIMIT);

        foreach ($secrets as $secret) {
            $message = str_replace($secret, '[redacted]', $message);
        }

        return $message;""",
        test_file=TEST,
        filter='test_a_credential_is_redacted_even_when_the_message_is_longer_than_the_log_truncation',
    ),
    Mutation(
        name='an empty secret is treated as a secret, blanking the diagnostic',
        path=FUNNEL,
        old="            if (trim($secret) === '') {\n                continue;\n            }",
        new="            if (false) {\n                continue;\n            }\n\n            $secret = $secret === '' ? ' ' : $secret;",
        test_file=TEST,
        filter='test_an_unconfigured_credential_does_not_blank_the_diagnostic',
    ),

    # ---- the wiring -----------------------------------------------------------------------------
    Mutation(
        name='the LIVE Paymera arm flashes the gateway message again',
        path=SERVICE,
        old="             */\n            return \\App\\Services\\PaymentFailure::redirectBack($e, 'paymera', [$terminal_id, $username]);\n        }\n    }\n\n    return redirect()->route('checkout', $slug)->with('error', __('Invalid amount.'));\n}",
        new="             */\n            return redirect()->back()->with('error', 'Paymera Error: ' . $e->getMessage());\n        }\n    }\n\n    return redirect()->route('checkout', $slug)->with('error', __('Invalid amount.'));\n}",
        test_file=TEST,
        filter='test_no_paymera_arm_flashes_the_gateways_own_message',
    ),
    Mutation(
        name='one of the two arms keeps the unsanitized error log beside the funnel',
        path=SERVICE,
        old="             */\n            return \\App\\Services\\PaymentFailure::redirectBack($e, 'paymera', [$terminal_id, $username]);\n        }\n    }\n\n    return redirect()->route('checkout', $slug)->with('error', __('Invalid amount.'));\n}",
        new="             */\n            \\Log::error('PAYMERA DEBUG - Final Error: ' . $e->getMessage());\n            return \\App\\Services\\PaymentFailure::redirectBack($e, 'paymera', [$terminal_id, $username]);\n        }\n    }\n\n    return redirect()->route('checkout', $slug)->with('error', __('Invalid amount.'));\n}",
        test_file=TEST,
        filter='test_both_paymera_arms_answer_through_the_redacting_funnel',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
