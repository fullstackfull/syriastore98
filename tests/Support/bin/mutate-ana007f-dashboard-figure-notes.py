#!/usr/bin/env python3
"""
`ANA-007`(f) -- DOES THE SUITE NOTICE?

The clause is a CONTRACT change, so the roster is weighted towards the four boundaries the
coordinator's ruling of 2026-12-06 named as the places where it WOULD become an owner escalation,
rather than towards the note text.

**1 IS THE ONE THAT MATTERS.** It folds a note into the figure it describes -- `"sales": {...}` where
the shipped Flutter app declares `int? sales;` and assigns it with no type check. That is a Dart
`TypeError` at parse time and the merchant's dashboard stops rendering, and the app cannot be
redeployed alongside this server. It is also the single most plausible future "tidy-up" of this
payload, which is why the boundary is asserted and not only commented.

**2 is the undeclared-key direction**, which no subset ratchet can see: `ShippedClientResponseKeysContractTest`
compares with `array_diff($published, $present)`, so a key nobody announced passes it silently.

**6 and 7 drive the two fields the shipped payload does not currently populate.** Every figure here
carries `caveats: []`, truthfully -- so without those cases the first real caveat to arrive would be
the first time either field had ever held a value.
"""
import sys, pathlib
sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

NOTES = 'app/Support/Api/DashboardFigureNotes.php'
CONTROLLER = 'app/Http/Controllers/Api/DashboardController.php'
SENTENCES = 'app/Support/Reports/ReportFigureNote.php'
TEST = 'tests/Contract/DashboardFigureNotesContractTest.php'
CENSUS = 'tests/Unit/Reports/ReportFigureNoteIsTheOnlySourceTest.php'

MUTATIONS = [
    Mutation(
        name='1. THE BOUNDARY: a note is folded into the figure it describes, which crashes the shipped app',
        path=CONTROLLER,
        old="        $DashboardData[\\App\\Support\\Api\\DashboardFigureNotes::KEY] =\n            \\App\\Support\\Api\\DashboardFigureNotes::forServedFigures($DashboardData);",
        new="        foreach (\\App\\Support\\Api\\DashboardFigureNotes::forServedFigures($DashboardData) as $k => $n) {\n            $DashboardData[$k] = ['value' => $DashboardData[$k]] + $n;\n        }",
        test_file=TEST,
        filter='test_the_figures_beside_the_notes_are_still_scalars',
    ),
    Mutation(
        name='2. an undeclared key joins the payload, which no subset ratchet can see',
        path=CONTROLLER,
        old="        return $this->success($DashboardData);\n    }\n\n    public function CategoryList(Request $request)",
        new="        $DashboardData['an_undeclared_addition'] = 1;\n\n        return $this->success($DashboardData);\n    }\n\n    public function CategoryList(Request $request)",
        test_file=TEST,
        filter='test_the_payload_gains_exactly_one_key_and_loses_none',
    ),
    Mutation(
        name='3. a published key is dropped -- the escalation direction',
        path=CONTROLLER,
        old="            $DashboardData['sales'] = Order::where('store_id', $store->id)->where('delivered_status', 1)->count();",
        new="            // dropped by mutation",
        test_file=TEST,
        filter='test_the_payload_gains_exactly_one_key_and_loses_none',
    ),
    Mutation(
        name='4. the notes describe figures the caller was refused',
        path=NOTES,
        old="            if (! array_key_exists($key, $payload)) {\n                continue;\n            }",
        new="            if (false) {\n                continue;\n            }",
        test_file=TEST,
        filter='test_a_withheld_figure_gets_no_note',
    ),
    Mutation(
        name='5. the period field goes empty -- a count with no window',
        path=NOTES,
        old="            'period' => $period,",
        new="            'period' => '',",
        test_file=TEST,
        filter='test_the_notes_describe_every_served_figure_with_all_four_fields',
    ),
    Mutation(
        name='6. a caveat reaches the client as its KEY rather than its sentence',
        path=NOTES,
        old="            $messages[] = MetricCaveat::message($caveat);",
        new="            $messages[] = $caveat;",
        test_file=TEST,
        filter='test_a_qualifying_caveat_is_a_sentence_and_a_blocking_one_withdraws_authority',
    ),
    Mutation(
        name='7. a QUALIFYING caveat withdraws authority, which would blank a correct figure',
        path=NOTES,
        old="            if (MetricCaveat::isBlocking($caveat)) {\n                $blocking = true;\n            }",
        new="            if (true) {\n                $blocking = true;\n            }",
        test_file=TEST,
        filter='test_a_qualifying_caveat_is_a_sentence_and_a_blocking_one_withdraws_authority',
    ),
    Mutation(
        name='8. an unknown caveat key is printed instead of dropped',
        path=NOTES,
        old="            if (! MetricCaveat::exists($caveat)) {",
        new="            if (false) {",
        test_file=TEST,
        filter='test_a_qualifying_caveat_is_a_sentence_and_a_blocking_one_withdraws_authority',
    ),
    Mutation(
        name='9. a dashboard sentence is copied out of its single source',
        path=NOTES,
        old="                ReportFigureNote::deliveredOrdersCounted(),",
        new="                __('Orders marked delivered, counted whatever their payment status. It is a count of orders and not a money figure.'),",
        test_file=CENSUS,
        filter='test_each_sentence_lives_in_exactly_one_first_party_file',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
