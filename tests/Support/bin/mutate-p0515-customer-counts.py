#!/usr/bin/env python3
"""
`P05-15`(a) / `D-N38` -- MUTATIONS OVER THE SIXTH EXPORT'S COUNT QUALIFIERS.

Nine mutations over the customer report's download, each of which must redden
`tests/Feature/Reports/CustomerExportCarriesItsCountQualifiersTest.php`. The slice is small; what
it claims is not, and three of its claims are the kind a happy-path test cannot see.

WHY THESE NINE.

  - THE CELL EXISTS AT ALL (M1). This export answered JSON with no `figureNote` key for the whole
    of Phase 05 and every test of it was green, because nothing asked. M1 puts the code back the
    way it was, which is the honest definition of a falsification for a slice whose whole content
    is "carry the sentences".

  - THE COMPOSITION IS THE SCREEN'S, NOT A SUBSET OF IT (M2, M3). Dropping one sentence from the
    composition leaves a plausible, well-formed disclosure in the file -- which is exactly what the
    product file did for weeks while carrying its money sentence and dropping its count's. The set
    equality is what notices, so each dropped sentence is mutated separately rather than trusting
    one case to cover all three.

  - THE CONDITION ON THE OMISSION LINE, IN BOTH DIRECTIONS (M4, M5). The screen states "rows
    excluded: n" only when n is above zero, because an "excluded: 0" on a clean store reads as a
    defect report about nothing. M4 states it always (so a clean store is told rows are missing);
    M5 never states it (so the one sentence saying the figure is incomplete is dropped). Both
    directions are mutated because a test that only checks the sentence is PRESENT passes M4, and a
    test that only checks it is absent passes M5.

  - THE NUMBER COMES FROM THE SCREEN'S OWN REQUEST (M6). The count is carried in the session the
    chart handler writes. M6 stores a zero instead, which is the shape of the defect that matters:
    the file and the screen then disagree about how many rows are left out, and nothing about the
    file looks wrong.

  - THE BROWSER REALLY WRITES IT, AND WRITES IT SAFELY (M7, M8). The CSV is built in JavaScript
    from the payload, so a disclosure the handler sends and the builder ignores is a green API test
    and a bare download. M7 drops the per-row cell. M8 keeps the cell and drops its QUOTING, which
    is not cosmetic: `encodeURI` does not escape a comma and these sentences carry them in both
    language files, so the mutant misaligns every row after the cell -- a worse outcome than no
    column at all, and the one a reader of the file would blame on their spreadsheet. It is caught
    by `ReportCsvHeaderLocalisationTest`'s exemplar case rather than by this slice's own file,
    which is deliberate: that case owns the claim that this view is the suite's one unquoted
    header, and it is the case that refused the comma-bearing first wording of the new label.

  - THE ABSENCE OF A MONEY CAVEAT IS A CLAIM (M9). Not one of the five columns is money, so
    attaching a precision caveat would state a limitation that does not apply. An absence nothing
    asserts is an absence that drifts back.
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

NOTE = 'app/Support/Reports/ReportFigureNote.php'
CONTROLLER = 'app/Http/Controllers/ReportController.php'
VIEW = 'resources/views/reports/index.blade.php'
TEST = 'tests/Feature/Reports/CustomerExportCarriesItsCountQualifiersTest.php'

MUTATIONS = [
    Mutation(
        name='M1 the export carries no disclosure at all, as before this slice',
        path=CONTROLLER,
        old="""        $return['figureNote'] = ReportFigureNote::customerRowHint(
            (int) ($requests_data['undatedCustomerTotal'] ?? 0)
        );""",
        new="""        // the cell this slice added, removed""",
        test_file=TEST,
        filter='test_the_disclosure_is_the_single_sources_own_composition',
    ),
    Mutation(
        name='M2 the guest/registered split qualifier is dropped from the composition',
        path=NOTE,
        old="""        $meaning = [self::ordersPlaced(), self::guestFlagSplit(), self::signUpsCounted()];""",
        new="""        $meaning = [self::ordersPlaced(), self::signUpsCounted()];""",
        test_file=TEST,
        filter='test_the_file_states_exactly_the_sentences_the_screen_states',
    ),
    Mutation(
        name='M3 what the sign-ups figure counts is dropped from the composition',
        path=NOTE,
        old="""        $meaning = [self::ordersPlaced(), self::guestFlagSplit(), self::signUpsCounted()];""",
        new="""        $meaning = [self::ordersPlaced(), self::guestFlagSplit()];""",
        test_file=TEST,
        filter='test_the_file_states_exactly_the_sentences_the_screen_states',
    ),
    Mutation(
        name='M4 the omission line is stated even when nothing is omitted',
        path=NOTE,
        old="""        if ($undatedCustomerTotal > 0) {
            $meaning[] = self::undatedCustomersExcluded($undatedCustomerTotal);""",
        new="""        if ($undatedCustomerTotal >= 0) {
            $meaning[] = self::undatedCustomersExcluded($undatedCustomerTotal);""",
        test_file=TEST,
        filter='test_the_omission_line_is_in_the_file_exactly_when_it_is_on_the_screen',
    ),
    Mutation(
        name='M5 the omission line is never stated',
        path=NOTE,
        old="""        if ($undatedCustomerTotal > 0) {
            $meaning[] = self::undatedCustomersExcluded($undatedCustomerTotal);""",
        new="""        if ($undatedCustomerTotal > PHP_INT_MAX) {
            $meaning[] = self::undatedCustomersExcluded($undatedCustomerTotal);""",
        test_file=TEST,
        filter='test_the_omission_line_is_in_the_file_exactly_when_it_is_on_the_screen',
    ),
    Mutation(
        name='M6 the count the screen measured never reaches the session',
        path=CONTROLLER,
        old="""        $return['undatedCustomerTotal'] = $undatedCustomerTotal;""",
        new="""        $return['undatedCustomerTotal'] = 0;""",
        test_file=TEST,
        filter='test_the_omission_line_is_in_the_file_exactly_when_it_is_on_the_screen',
    ),
    Mutation(
        name='M7 the disclosure is not written into each row of the file',
        path=VIEW,
        old="""${data.registerTotal[i]},${data.newguestTotal[i]},${csvField(note)}\\n`;""",
        new="""${data.registerTotal[i]},${data.newguestTotal[i]}\\n`;""",
        test_file=TEST,
        filter='test_the_screen_builds_the_csv_with_the_disclosure_column',
    ),
    Mutation(
        name='M8 the prose cell is written unquoted, so its commas split every row',
        path=VIEW,
        old="""${data.registerTotal[i]},${data.newguestTotal[i]},${csvField(note)}\\n`;""",
        new="""${data.registerTotal[i]},${data.newguestTotal[i]},${note}\\n`;""",
        test_file='tests/Unit/Reports/ReportCsvHeaderLocalisationTest.php',
        filter='test_the_exemplar_reports_hub_is_left_alone',
    ),
    Mutation(
        name='M9 a money precision caveat is attached to five count columns',
        path=NOTE,
        old="""        return CaveatedFigure::forFigures('', [], $meaning);""",
        new="""        return CaveatedFigure::forFigures('', [MetricCaveat::MONEY_FLOAT_PRECISION], $meaning);""",
        test_file=TEST,
        filter='test_the_file_carries_no_money_precision_statement',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
