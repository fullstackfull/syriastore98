#!/usr/bin/env python3
"""
`B2` AND `FINDING 4` OF THE FOURTH INDEPENDENT FINANCIAL REVIEW — MUTATIONS.

Each mutation is one change, applied alone, run, and reverted byte-for-byte by
`tests/Support/bin/mutate.py` (which also restores mtime, because three earlier runs in this
repository lied for want of that).

TWENTY-EIGHT MUTATIONS, ALL CAUGHT -- but the FIRST RUN HAD SIX SURVIVORS AND FIVE OF THEM WERE GAPS
IN MY OWN TESTS, not safe mutations. The corrections are the useful part:

  - `Q1`, `Q2` and `Q3` (the whole finding-4 group) survived because the orphan case replayed with
    the SAME `cpm_trans_id`. The gateway reference is the FIRST identity claimed, so the replay was
    caught on identity zero and nothing had been inserted yet -- the case could not produce the
    defect it was written for. It now replays the SAME checkout with a FRESH invented reference, so
    the collision is on identity ONE and a row for the invented value would already be written.
    That is also the attacker's cheapest shape.
  - `U2` survived because it was POINTED AT THE WRONG CASE. An absent field is `null`, caught one
    branch earlier by the non-scalar guard, so the mutant only moves the present-but-empty answer
    and the absent-field case could not see it. A mutation pointed at the wrong test measures
    nothing and reads as a safe mutation.
  - `C4` survived because the census guarding the figure reads `sourceWithoutComments()`, and the
    thing that went stale IS a comment. The rule this project records: strip comments when prose
    would satisfy a census about CODE, read raw when the prose IS the subject.
  - `N5` survived for want of a malformed-UTF-8 case. Adding one then broke the runner itself: a
    failing `assertNull` prints the actual value, and raw `\xFF` bytes in the child process's
    output break `mutate.py`'s UTF-8 decode. The case uses `assertTrue` so the bytes never reach
    the output.

WHAT EACH GROUP ATTACKS.

  THE NORMALISATION (N1-N13). The review predicted a form feed on `cpm_trans_id` would key the
      claim on a different value. END TO END IT WAS ALREADY REFUSED -- Laravel's `TrimStrings` is
      GLOBAL middleware and `Str::trim()` strips a class built from THREE pieces (`\\s` under `/u`,
      `Str::INVISIBLE_CHARACTERS`, and a literal `" \\n\\r\\t\\v\\0"` through which U+0000 and nothing
      else arrives) from both ends, recursing into arrays. So the end-to-end cases pass for a reason OUTSIDE the control,
      and these mutants are pointed at the UNIT file, which drives the guard's own reader on a
      `Request` built in memory. (N1) reverts the normaliser to PHP's `trim()` default, which is
      the state the review described. (N2) trims one end only. (N3) strips interior characters too,
      which would make the key name a DIFFERENT payment from the value the merchant is shown.
      (N4) removes the C0/`\\x7F` block the guard adds beyond Laravel's list. (N5) makes malformed
      UTF-8 fall back to a byte trim instead of refusing -- the shape that reaches a `utf8mb4`
      insert and fails OPEN as `CLAIM_UNPROTECTED_STORE_FAULT`.

      (N6-N7) remove the four code points `Str::trim()` strips and NEITHER of the guard's two
      source lists names -- U+0085, U+1680, U+2028, U+2029 -- which is the state an independent
      review found by counting the class code point by code point. N6 is caught by the Unicode
      sweep, N7 by the named cases, because a 1.1M-code-point loop whose failure message is a list
      is not the same instrument as four cases with names.

      (N8-N9) attack the SWEEP ITSELF. N8 blinds its own pinned set (the deliberate 27 the guard
      strips and `Str::trim()` does not drops DEL); N9 replaces the reflected pattern with one that
      strips nothing, which is the census-with-no-fixture failure -- a sweep satisfied by its own
      blindness reads green for ever.

      (N10-N11) pin the RAIL POPULATION the guard's docblocks quote. N10 stops one rail
      (`processMercado`, which names the shared route exactly once) returning to
      `store.payment.status`, so 28 becomes 27; N11 does the same for `processTap`, so the set that
      DOES supply a `tap_id` is no longer exactly Tap and benefit. The figure needed a mutation
      because "twenty-odd" survived three docblocks and two corrections on nothing but prose.

      (N12-N13) ARE TWO DIFFERENT DEFECTS IN ONE EDIT, and separating them was the useful part.
      N12 writes the C0 range BACKWARDS, which PCRE refuses: `preg_replace` returns null for every
      input, `normalisedGatewayIdentity()` maps that to the empty string -- the branch written for
      MALFORMED UTF-8 -- and every gateway return on all three rails reads its reference as ABSENT,
      so the payment half of the key is silently gone while the padding cases still "strip
      correctly", to nothing. N13 adds a stray `]` instead, which still COMPILES and merely matches
      something else. **The first draft filed the stray `]` AS the compile failure and it SURVIVED
      the compile-safety case**, which is how the two were found to be different; a roster that kept
      them as one mutation would have reported the compile hazard as covered when it was not.
      Raised by the authorization self-review of this change against
      `.claude/agents/tenant-authz-reviewer.md` shape 6, because this change edits that constant
      and nothing asserted that it still compiles.

  THE THREE-VALUED ANSWER (U1-U5). (U1) collapses `unusable` back to "no identity" for a
      non-scalar, which is the review's `cpm_trans_id[]=x` bypass and the ONE shape this fix
      refuses. (U2) goes the OTHER way and refuses a BLANK field -- the first version of this fix
      did that, and `BenefitChargeClaimTest` reddened on it. The REASON used to be written here as
      a quotation from that file ("twenty-odd rails reach this handler without a `tap_id`") and it
      is in no test at all; it is now measured at 26 of 28 rails by
      `GatewayIdentityNormalisationTest::test_the_shared_return_label_serves_many_rails_and_most_send_no_reference`.
      A blank is what those rails send. (U2) is pointed at the UNIT file and NOT
      at that behaviour test, and the reason is a finding: through the full middleware stack the
      `$normalised === ''` branch is UNREACHABLE for a blank, because `TrimStrings` reduces
      `'   '` to `''` and `ConvertEmptyStringsToNull` then makes it `null`, which returns one
      check earlier. A U2 variant pointed at `BenefitChargeClaimTest` SURVIVED for exactly that
      reason and was deleted rather than kept as a declared survivor -- the branch it mutates is
      reached end to end only by malformed UTF-8, and `U2b`/`U2c` cover the null path that a
      blank really takes. (U2b) refuses a NULL field. (U2c) removes the null check so absent
      collapses into the non-scalar branch -- the shape that behaviour test does redden on.
      (U6) admits khalti's malformed `payload` wrapper. (U3) makes a gateway that sends NO reference
      report unusable, which would refuse every payment on five of the eight guarded returns.
      (U4) removes the refusal from `claimGatewayReturn()` so the signal is computed and ignored
      (the inert-import shape). (U5) refuses with the REPLAY wording, which tells a shopper whose
      payment was never confirmed that they already have an order.

  FINDING 4 (Q1-Q3). (Q1) removes the read-only pre-pass, which is the state the B2 fix shipped
      in: a refused replay leaves one unbindable row per attempt in a queue with no `settle()`.
      (Q2) keeps the pre-pass but ignores its answer. (Q3) makes `GatewayReference::recorded()`
      answer false always, which is the same hole inside the service.

  THE CENSUSES (C1-C4). (C1) hands `$request->all()` to the claim -- three arguments, arity census
      green, both identities attacker-chosen. (C2) hands it `[]`. (C3) claims under another
      handler's rail label. (C4) restates the stale "other three" figure.
"""

from __future__ import annotations

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

TRAIT = 'app/Http/Controllers/Concerns/GuardsGatewayReturn.php'
SERVICE = 'app/Services/GatewayReference.php'
CINETPAY = 'app/Http/Controllers/CinetPayController.php'

UNIT = 'tests/Unit/Commerce/GatewayIdentityNormalisationTest.php'
# NOT `SERVICE` -- that is `GatewayReference.php` fourteen lines up, and naming this one `SERVICE`
# SHADOWED it: `Q3`'s anchor then looked for GatewayReference code in PaymentService, matched 0
# times, and the harness reported it as a SURVIVOR rather than as a result. That is the FIRST way
# a mutation run lies, arriving in this very file, caught by the guard mutate.py has for it.
PAYMENTS = 'app/Services/PaymentService.php'
BEHAVIOUR = 'tests/Feature/Commerce/GatewayReturnDurableClaimTest.php'
CENSUS = 'tests/Feature/Commerce/GatewayReplayGuardCensusTest.php'

PADDING = 'test_padding_on_either_end_names_the_same_payment'
INTERIOR = 'test_an_interior_character_is_not_padding'
LARAVEL = 'test_the_padding_class_still_covers_everything_str_trim_strips'
FOUR = 'test_the_four_code_points_the_old_oracle_could_not_see'
RAILS = 'test_the_shared_return_label_serves_many_rails_and_most_send_no_reference'
COMPILE = 'test_the_padding_class_compiles_so_a_mistyped_edit_cannot_blank_every_reference'
PRESENT_UNUSABLE = 'test_a_present_but_unusable_field_is_unusable_and_not_absent'
ABSENT = 'test_an_absent_field_is_not_unusable_because_one_rail_serves_many_payment_types'
BLANK = 'test_a_blank_field_is_treated_as_absent_and_not_as_a_refusal'
NO_REFERENCE = 'test_a_gateway_that_sends_no_reference_is_not_refused_for_lacking_one'

RESPELLING = 'test_a_fresh_checkout_cannot_escape_the_payment_identity_by_respelling_it'
ORPHAN = 'test_a_refused_replay_leaves_no_unbindable_row_in_the_review_queue'
MIXED = 'test_a_replay_that_changes_which_identity_it_carries_is_still_refused'

STATE_CENSUS = 'test_the_state_the_claim_is_keyed_on_is_the_stored_checkout_state'
RAIL_CENSUS = 'test_each_guarded_return_claims_under_its_own_rail_label'
FIGURE = 'test_the_gateways_that_supply_a_transaction_reference_are_the_three_named_here'

NORMALISER_BODY = """        $pattern = '/^[' . self::IDENTITY_PADDING . ']+|[' . self::IDENTITY_PADDING . ']+$/u';"""

MALFORMED = """        return is_string($trimmed) ? $trimmed : '';"""

NON_SCALAR = """        if (! is_string($raw) && ! is_int($raw)) {
            return $unusable;
        }"""

NORMALISED_EMPTY = """        return $normalised === ''
            ? $absent
            : ['reference' => $normalised, 'unusable' => false];"""

NO_REFERENCE_BRANCH = """            /* This rail sends no transaction identifier at all -- a recorded finding about those
               gateways, not a missing field. Nothing is expected, so nothing is unusable. */
            return $absent;
        }"""

UNUSABLE_REFUSAL_HEAD = """        if ($identity['unusable']) {"""

UNUSABLE_WORDING = """        if ($this->gatewayReturnRefusalReason === self::REFUSED_IDENTITY_UNUSABLE) {"""

PRE_PASS = """        foreach ($identities['all'] as $reference) {
            if (! \\App\\Services\\GatewayReference::recorded((int) $storeId, $gateway, $reference)) {
                continue;
            }"""

RECORDED_BODY = """        return DB::table(self::TABLE)
            ->where('store_id', (int) $storeId)
            ->where('gateway', $gateway)
            ->where('reference', $reference)
            ->exists();"""

CINETPAY_CLAIM = """            if (! $this->claimGatewayReturn($request, 'cinetpay', $requests_data)) {"""

STALE_FIGURE = """     * THE REST SUPPLY NOTHING, and that is a finding rather than a gap in this census. THE FIGURE"""

MUTATIONS = [
    # ---- THE NORMALISATION -------------------------------------------------------------------
    Mutation(
        "N1  the normaliser goes back to PHP's trim() default, which misses the form feed",
        TRAIT, NORMALISER_BODY,
        """        $pattern = '/^[ \\t\\n\\r\\x{0000}\\x{000B}]+|[ \\t\\n\\r\\x{0000}\\x{000B}]+$/u';""",
        UNIT, PADDING,
    ),
    Mutation(
        'N2  only the TRAILING end is normalised, and the attacker chooses the side',
        TRAIT, NORMALISER_BODY,
        """        $pattern = '/[' . self::IDENTITY_PADDING . ']+$/u';""",
        UNIT, PADDING,
    ),
    Mutation(
        'N3  INTERIOR characters are stripped too, so the key names a different payment '
        'from the value the merchant is shown',
        TRAIT, NORMALISER_BODY,
        """        $pattern = '/[' . self::IDENTITY_PADDING . ']+/u';""",
        UNIT, INTERIOR,
    ),
    Mutation(
        "N4  the C0 controls the guard adds beyond Laravel's list are dropped",
        TRAIT, "    private const IDENTITY_PADDING = '\\x{0000}-\\x{0020}\\x{007F}'",
        "    private const IDENTITY_PADDING = ''",
        UNIT, LARAVEL,
    ),
    Mutation(
        'N5  malformed UTF-8 falls back to a byte trim instead of refusing, which reaches the '
        'utf8mb4 insert and fails OPEN as a store fault',
        TRAIT, MALFORMED,
        """        return is_string($trimmed) ? $trimmed : trim($raw);""",
        UNIT, 'test_a_malformed_utf8_reference_is_unusable',
    ),

    Mutation(
        'N6  the four code points `Str::trim()` strips and neither source list names are removed '
        'again (U+0085, U+1680, U+2028, U+2029) -- the state an independent review found, latent '
        'on exactly the TrimStrings dependency this normaliser exists to remove',
        TRAIT, "        . '\\x{0085}\\x{1680}\\x{2028}\\x{2029}'\n",
        "",
        UNIT, LARAVEL,
    ),
    Mutation(
        'N7  the same, caught by the named case rather than by the 12,000-code-point loop',
        TRAIT, "        . '\\x{0085}\\x{1680}\\x{2028}\\x{2029}'\n",
        "",
        UNIT, FOUR,
    ),
    Mutation(
        'N8  THE RATCHET\'S OWN PINNED SET IS BLINDED: the deliberate extra width drops DEL, so the '
        'set the sweep measures and the set the test expects disagree. Proves the exact-set '
        'assertion bites -- a pin nothing can break is decoration.',
        UNIT, "            [0x007F]                // DEL",
        "            []                      // DEL",
        UNIT, LARAVEL,
    ),
    Mutation(
        'N9  THE SWEEP\'S READER IS BLINDED -- the reflected pattern is replaced by one that strips '
        'nothing. This is the census-with-no-fixture failure CLAUDE.md records: a sweep satisfied '
        'by its own blindness reads green for ever. It must be caught by the premise floor (0 code '
        'points stripped by both, against 65) and by the property itself (all 65 become '
        '`Str::trim()`-only).',
        UNIT, "        return '/^[' . $padding . ']+|[' . $padding . ']+$/u';",
        "        return '/^(?!)/u';",
        UNIT, LARAVEL,
    ),

    Mutation(
        'N10  ONE RAIL STOPS RETURNING TO THE SHARED ROUTE (`processMercado`, which names it '
        'exactly once), so the population the guard\'s docblocks quote drops from 28 to 27. This '
        'is the mutation the figure needs: "twenty-odd" survived three docblocks and two '
        'corrections because NOTHING CHECKED IT, and a figure nothing checks is prose.',
        PAYMENTS, "        $success_url = route('store.payment.status', ['flag' => 'success', $slug,]);",
        "        $success_url = route('store.payment.cancel', ['flag' => 'success', $slug,]);",
        UNIT, RAILS,
    ),
    Mutation(
        'N11  `processTap` stops returning to the shared route, so the set of rails that DO supply '
        'a `tap_id` is no longer exactly Tap and benefit -- the other half of the 26-of-28 figure',
        PAYMENTS, "                'url' => route('store.payment.status', $slug)",
        "                'url' => route('store.payment.cancel', $slug)",
        UNIT, RAILS,
    ),

    Mutation(
        'N12  THE PADDING CLASS NO LONGER COMPILES -- the C0 range is written BACKWARDS, which PCRE '
        'refuses ("range out of order in character class"). `preg_replace` then returns null for '
        'EVERY input and `normalisedGatewayIdentity()` maps that to the empty string -- the branch '
        'written for MALFORMED UTF-8 -- so every gateway return on all three rails reads its '
        'reference as ABSENT and the claim falls back to the checkout nonce alone. The payment half '
        'of the key is silently gone while the padding cases still "strip correctly", to nothing. '
        'Raised by the authorization self-review of this change, shape 6.',
        TRAIT, "    private const IDENTITY_PADDING = '\\x{0000}-\\x{0020}\\x{007F}'",
        "    private const IDENTITY_PADDING = '\\x{0020}-\\x{0000}\\x{007F}'",
        UNIT, COMPILE,
    ),
    Mutation(
        'N13  THE CLASS CLOSES EARLY -- one stray `]` after the C0 range. MEASURED while writing '
        'N12 and it is a DIFFERENT defect, which is why it is its own case: the pattern still '
        'COMPILES (`preg_last_error()` is clean) and simply matches something else, so the '
        'compile-safety case above passes and only the padding cases redden. A roster that filed '
        'these two as one mutation would have reported the compile case as covered when it is not.',
        TRAIT, "    private const IDENTITY_PADDING = '\\x{0000}-\\x{0020}\\x{007F}'",
        "    private const IDENTITY_PADDING = '\\x{0000}-\\x{0020}]\\x{007F}'",
        UNIT, PADDING,
    ),

    # ---- THE THREE-VALUED ANSWER -------------------------------------------------------------
    Mutation(
        "U1  a non-scalar field reports \"no identity\" again (the `cpm_trans_id[]=x` bypass)",
        TRAIT, NON_SCALAR,
        """        if (! is_string($raw) && ! is_int($raw)) {
            return $absent;
        }""",
        UNIT, PRESENT_UNUSABLE,
    ),
    Mutation(
        'U2  a BLANK normalised field REFUSES the return, which refuses the 26 of 28 rails that '
        'reach the shared return without a reference',
        TRAIT, NORMALISED_EMPTY,
        """        return $normalised === ''
            ? $unusable
            : ['reference' => $normalised, 'unusable' => false];""",
        # This mutation is the first version of the fix, which `BenefitChargeClaimTest` reddened.
        # It is kept pointed at the UNIT case so the roster explains the boundary; the behaviour
        # case is `U2d` below, which is the test that actually found it.
        UNIT, BLANK,
    ),
    Mutation(
        'U2b a NULL (absent, or blanked by ConvertEmptyStringsToNull) field is reported UNUSABLE, '
        'which refuses the 26 of 28 rails that reach the shared return without a reference',
        TRAIT, """        if ($raw === null) {
            return $absent;
        }""",
        """        if ($raw === null) {
            return $unusable;
        }""",
        UNIT, ABSENT,
    ),
    Mutation(
        'U2c the null check is removed, so absent collapses into the non-scalar branch and is '
        'refused -- the shape BenefitChargeClaimTest reddened on',
        TRAIT, """        if ($raw === null) {
            return $absent;
        }""",
        """        if (false) {
            return $absent;
        }""",
        'tests/Feature/Commerce/BenefitChargeClaimTest.php',
        'test_a_blank_charge_id_is_treated_as_absent',
    ),
    Mutation(
        'U3  a gateway that sends NO reference is reported unusable, which refuses every '
        'payment on five of the eight guarded returns',
        TRAIT, NO_REFERENCE_BRANCH,
        """            /* This rail sends no transaction identifier at all -- a recorded finding about those
               gateways, not a missing field. Nothing is expected, so nothing is unusable. */
            return $unusable;
        }""",
        UNIT, NO_REFERENCE,
    ),
    Mutation(
        'U4  the signal is computed and IGNORED (the inert-trait-import shape)',
        TRAIT, UNUSABLE_REFUSAL_HEAD,
        """        if (false && $identity['unusable']) {""",
        BEHAVIOUR, RESPELLING,
    ),
    Mutation(
        'U5  the unusable refusal uses the REPLAY wording, telling a shopper whose payment was '
        'never confirmed that they already have an order',
        TRAIT, UNUSABLE_WORDING,
        """        if (false) {""",
        BEHAVIOUR, RESPELLING,
    ),

    Mutation(
        "U6  khalti's malformed `payload` WRAPPER is admitted again (payload=<scalar>), so the "
        'nested token can be switched off without touching the token itself',
        TRAIT, """            if ($payload !== null && ! is_array($payload)) {
                return $unusable;
            }""",
        """            if (false) {
                return $unusable;
            }""",
        UNIT, 'test_a_khalti_payload_that_is_not_an_array_carries_no_token',
    ),

    # ---- FINDING 4 ---------------------------------------------------------------------------
    Mutation(
        'Q1  the read-only pre-pass is gone: a refused replay leaves one unbindable row per '
        'attempt (the state the B2 fix shipped in)',
        TRAIT, PRE_PASS,
        """        foreach ([] as $reference) {
            if (! \\App\\Services\\GatewayReference::recorded((int) $storeId, $gateway, $reference)) {
                continue;
            }""",
        BEHAVIOUR, ORPHAN,
    ),
    Mutation(
        'Q2  the pre-pass runs and its answer is ignored',
        TRAIT, PRE_PASS,
        """        foreach ($identities['all'] as $reference) {
            if (\\App\\Services\\GatewayReference::recorded((int) $storeId, $gateway, $reference) || true) {
                continue;
            }""",
        BEHAVIOUR, ORPHAN,
    ),
    Mutation(
        'Q3  GatewayReference::recorded() always answers false',
        SERVICE, RECORDED_BODY,
        """        return false;""",
        BEHAVIOUR, ORPHAN,
    ),

    # ---- THE CENSUSES ------------------------------------------------------------------------
    Mutation(
        'C1  the claim is handed $request->all(): three arguments, and both identities are '
        'attacker-chosen',
        CINETPAY, CINETPAY_CLAIM,
        """            if (! $this->claimGatewayReturn($request, 'cinetpay', $request->all())) {""",
        CENSUS, STATE_CENSUS,
    ),
    Mutation(
        'C2  the claim is handed []: three arguments, and it silently downgrades to half a '
        'control',
        CINETPAY, CINETPAY_CLAIM,
        """            if (! $this->claimGatewayReturn($request, 'cinetpay', [])) {""",
        CENSUS, STATE_CENSUS,
    ),
    Mutation(
        "C3  cinetpay claims under another handler's rail label",
        CINETPAY, CINETPAY_CLAIM,
        """            if (! $this->claimGatewayReturn($request, 'khalti', $requests_data)) {""",
        CENSUS, RAIL_CENSUS,
    ),
    Mutation(
        'C4  the stale "other three" figure is restated',
        TRAIT, STALE_FIGURE,
        """     * THE OTHER THREE SUPPLY NOTHING, and that is a finding rather than a gap. THE FIGURE""",
        CENSUS, FIGURE,
    ),
]

if __name__ == '__main__':
    print(__doc__)
    sys.exit(run(MUTATIONS))
