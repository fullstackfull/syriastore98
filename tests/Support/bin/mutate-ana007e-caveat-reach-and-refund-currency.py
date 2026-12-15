#!/usr/bin/env python3
"""
`ANA-007`(e) / `D-L-CAV-1` / `D-L-CAV-2` -- DOES THE SUITE NOTICE?

Two claims are mutated here and they fail for different reasons, which is why one roster covers
both: the REFUND LABEL is a behaviour a merchant reads, and the VOCABULARY REACH is an instrument.
An instrument that cannot fail is the thing clause (e) was stuck on for nine days, so the entries
below spend most of their effort on the census rather than on the one-line fix.

THE ENTRY THAT MATTERS MOST IS 7. It stops stripping comments, and the census then counts
`OrderRefundController`'s own docblock -- which NAMES the unattached constant while explaining why
it is unattached -- as an attachment. That is the census-reads-comments trap arriving as a
*satisfied* assertion rather than a broken one: the exception would be declared and the census
would agree, on the strength of the prose documenting the exception.

Each mutation removes exactly one thing the slice decided.
"""
import sys, pathlib
sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

REFUND = 'app/Http/Controllers/OrderRefundController.php'
CENSUS = 'tests/Unit/Metrics/MetricCaveatVocabularyReachTest.php'
REFUND_TEST = 'tests/Feature/Commerce/RefundAmountCarriesTheOrdersCurrencyTest.php'

MUTATIONS = [
    Mutation(
        name='1. the refund amount goes back to the STORE currency (the defect)',
        path=REFUND,
        old="'refund_amount' => order_currency_format_with_sym(($refundAmount ?? 0), $order->id)",
        new="'refund_amount' => currency_format_with_sym(($refundAmount ?? 0), getCurrentStore())",
        test_file=REFUND_TEST,
        filter='test_a_refund_is_labelled_in_the_currency_of_its_own_order',
    ),
    Mutation(
        name='2. the plausible wrong fix: the STORE id handed to the ORDER formatter',
        path=REFUND,
        old="order_currency_format_with_sym(($refundAmount ?? 0), $order->id)",
        new="order_currency_format_with_sym(($refundAmount ?? 0), $order->store_id)",
        test_file=REFUND_TEST,
        filter='test_a_refund_is_labelled_in_the_currency_of_its_own_order',
    ),
    Mutation(
        name='3. an order with no currency snapshot stops falling back to its store',
        path=REFUND,
        old="order_currency_format_with_sym(($refundAmount ?? 0), $order->id) ?? SetNumberFormat($refundAmount)",
        new="(string) ($refundAmount ?? 0)",
        test_file=REFUND_TEST,
        filter='test_an_order_with_no_currency_snapshot_falls_back_to_the_store',
    ),
    Mutation(
        name='4. the census excludes the whole Metrics directory -- the trap that made the clause stale',
        path=CENSUS,
        old="                if ($relative === 'app/Support/Metrics/MetricCaveat.php') {\n                    continue;\n                }",
        new="                if (str_starts_with($relative, 'app/Support/Metrics/')) {\n                    continue;\n                }",
        test_file=CENSUS,
        filter='test_the_premise_that_the_census_reads_the_tree_and_finds_attachments',
    ),
    Mutation(
        name='5. the declared exception is dropped, so an unattached sentence passes unremarked',
        path=CENSUS,
        old="        MetricCaveat::REFUND_AMOUNT_UNCONVERTED =>",
        new="        'a_key_no_caveat_holds' =>",
        test_file=CENSUS,
        filter='test_each_declared_exception_carries_a_measured_reason',
    ),
    Mutation(
        name='6. the skip predicate swallows the tree, so the census scans almost nothing',
        path=CENSUS,
        old="        return trim((string) preg_replace('/\\{\\{--.*?--\\}\\}/s', '', $raw)) === '';",
        new="        return $raw !== null;",
        test_file=CENSUS,
        filter='test_the_premise_that_the_census_reads_the_tree_and_finds_attachments',
    ),
    Mutation(
        name="7. the census stops stripping comments, so prose ABOUT the exception satisfies it",
        path=CENSUS,
        old="            if (str_contains($this->sourceWithoutComments($relative), $needle)) {",
        new="            if (str_contains((string) file_get_contents(base_path($relative)), $needle)) {",
        test_file=CENSUS,
        filter='test_every_caveat_is_attached_to_a_figure_or_declared_as_having_no_subject',
    ),
    Mutation(
        name='8. the second direction is dropped: attachment is accepted as evidence of reach',
        path=CENSUS,
        old="        $tests = $this->testFiles();",
        new="        $tests = $this->sourceFiles();",
        test_file=CENSUS,
        filter='test_every_caveat_is_named_by_a_test_or_declared',
    ),
    Mutation(
        name='9. the refusal is removed and the formatter runs for anyone',
        path=REFUND,
        old="""    public function updateFinalPrice(Request $request, $id)
    {
        if (!$this->canManageRefunds()) {
            return $this->refundDenied('Permission denied.', 403);
        }""",
        new="""    public function updateFinalPrice(Request $request, $id)
    {""",
        test_file=REFUND_TEST,
        filter='test_the_handler_still_refuses_a_principal_who_may_not_manage_refunds',
    ),
    Mutation(
        name="10. the constant name is derived by uppercasing instead of read -- DECLARED SURVIVOR",
        path=CENSUS,
        old="""        foreach ((new \\ReflectionClass(MetricCaveat::class))->getConstants() as $name => $value) {
            if ($value === $key) {
                return $name;
            }
        }""",
        new="""        if ($key !== '') {
            return strtoupper($key);
        }""",
        test_file=CENSUS,
        filter='test_every_caveat_is_attached_to_a_figure_or_declared_as_having_no_subject',
        expected='survives',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
