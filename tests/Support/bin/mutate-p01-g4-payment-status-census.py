#!/usr/bin/env python3
"""
`P01-G4` -- PROVE THE WIDENED PAYMENT-STATUS CENSUS ACTUALLY BITES ACROSS THE MEASURED POPULATION.

`P01-G4`'s criterion is "checkout and payment status consistency across the ... order writers", and
its `Gap` bullet said payment-status consistency "rests on the Pending default rather than per-writer
verification". The derivation seam and the normalisation mapping were both built since that was
written, but the census asserting NO WRITER ASSERTS `Paid` AS A LITERAL was keyed on two hand-named
files -- `Api/ApiController.php` and `PaymentController.php`, "either file this agent owns" in its
own words -- while `OrderWriteCensus` measures the population at 16 write sites in 16 distinct
methods across 11 files. Fourteen writers were outside the assertion, `PosController::store`
included, which is the one that really does assign the literal the test was named after.

It is now driven off the measured population. That change is worth nothing unless the new census
fails when the thing it describes stops being true, and a census over parsed source is exactly the
shape that reads green for the wrong reason -- so every mutation below is a way a writer could start
asserting its own payment status, or the census could stop being able to see one, while the whole
Commerce suite still passes.

TWO CONTROLS ARE MUTATED AS WELL AS THE SUBJECT, deliberately. A safe-set census can be satisfied by
a population of exemptions, and a both-directions map can be satisfied by a declaration that no
longer names a writer; mutations 4 and 5 are the two halves of that, so the file states the facts
its main case cannot.

WHAT IS NOT IN THE LIST, and why it is not a gap. `Api\\DashboardController::createOrderViaApi` and
`OrderController::store` take `payment_status` from the caller and are controlled by an allowlist
(`required|in:Paid,Unpaid`) plus a refusal of cash-on-delivery marked Paid, not by the derivation
seam -- so there is no assignment at those two sites for a mutation to reach. That is a measurement,
not an omission: the array form `'payment_status' => ...` in this population is a VALIDATION RULE,
and a census that matched it would report three findings where there are none. The two refusals are
driven elsewhere (`CodStateMachineTest`, `AdminApiOrderIdempotencyTest`), and the census's own
docblock records the boundary.

AND ONE MUTATION WAS WITHDRAWN ON A MEASUREMENT, which is itself a finding about this population.
A seventh case was written to flip `PaymentController::getProductStatus`'s own derivation to a
literal -- the one shape the replaced two-file census DID cover, kept so the widening could not be
read as a regression. Its anchor matches TWICE in that file, because `getProductStatus` and
`whatsapp` carry byte-identical order-writing code over a long span (both assignments, both
`checkoutNonceOf()` tails, both `delivery_id` lines), so no single-anchor edit can reach one without
the other and `check()` refuses it as proving nothing. The shape is covered by mutations 1 and 3 on
two other writers instead. The duplication is not a defect -- BOTH sites derive, and `whatsapp` is
separately controlled by its `ss_order_intake` lock -- but a reader should know that a change to one
of those two writers is a change to one of a matched pair, and that the pair includes the
unauthenticated storefront one.
"""
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

TEST = 'tests/Feature/Commerce/PaymentStatusDerivationTest.php'
POS = 'app/Http/Controllers/PosController.php'
PAYMENT = 'app/Http/Controllers/PaymentController.php'
KHALTI = 'app/Http/Controllers/KhaltiPaymnetController.php'

MUTATIONS = [
    Mutation(
        name='1. a GATEWAY RETURN stops deriving and asserts Paid -- the original P01-G4 defect, '
             'on a writer the two-file census could not see',
        path=KHALTI,
        old="$order->payment_status = $this->gatewayReturnPaymentStatus(",
        new="$order->payment_status = 'Paid'; $ssUnused = $this->gatewayReturnPaymentStatus(",
        test_file=TEST,
        filter='test_every_order_writer_derives_payment_status_or_declares_its_literal',
    ),
    Mutation(
        name='2. the POS till sale asserts a status it is NOT declared for, so the declaration '
             'cannot be read as a blanket licence for that method',
        path=POS,
        old="payment_status = 'Paid'",
        new="payment_status = 'Success'",
        test_file=TEST,
        filter='test_every_order_writer_derives_payment_status_or_declares_its_literal',
    ),
    Mutation(
        name='3. the storefront checkout flips its pre-arrival literal to Paid -- the direction '
             'that credits a wallet for money nobody has verified',
        path='app/Http/Controllers/Api/ApiController.php',
        old="$order->payment_status = 'Unpaid';",
        new="$order->payment_status = 'Paid';",
        test_file=TEST,
        filter='test_every_order_writer_derives_payment_status_or_declares_its_literal',
    ),
    Mutation(
        name='4. CONTROL: a declaration outlives the writer it names, which is how a stale '
             'exemption survives a handler being changed',
        path=TEST,
        old="        'PosController.php::store' => ['Paid',",
        new="        'PosController.php::storeWasRenamedAndThisExemptionStayed' => ['Paid',",
        test_file=TEST,
        filter='test_no_literal_is_declared_for_a_method_that_no_longer_writes_an_order',
    ),
    Mutation(
        name='5. CONTROL: the derivation seam is no longer RECOGNISED, so every writer looks like '
             'an undeclared literal -- the census measuring nothing rather than compliance',
        path=TEST,
        old="return str_contains($rhs, 'resolveOrderPaymentStatus(')\n            || str_contains($rhs, 'gatewayReturnPaymentStatus(');",
        new="return false;",
        test_file=TEST,
        filter='test_control_most_of_the_population_derives_rather_than_asserts',
    ),
    Mutation(
        name='6. the scanner stops finding assignments at all -- a green census over an EMPTY '
             'population, which is the failure mode a one-way assertion cannot report',
        path=TEST,
        old="/payment_status\\s*=\\s*([^;]+);/",
        new="/payment_status_no_such_column\\s*=\\s*([^;]+);/",
        test_file=TEST,
        filter='test_every_order_writer_derives_payment_status_or_declares_its_literal',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
