#!/usr/bin/env python3
"""
`P05-17` — PROVE THE DASHBOARD STACKING SLICE BITES, IN BOTH INSTRUMENTS.

Two tests hold this slice and they ask different questions. The source census
(`EveryTableIsOnATableVehicleTest`) walks the WHOLE view tree, so a new screen with a bare table
fails without anybody remembering it exists. The DOM case
(`DashboardTablesCannotOverflowThePageTest::test_every_figure_table_on_both_dashboards_stacks_at_phone_width`)
renders both dashboards in four combinations and reads the real response. Each mutation names
which one must refuse it.

  1. A DASHBOARD TABLE LOSES `--stack`. Wrapped, so the page is still safe, and back to a
     sideways scroll inside its box -- the state all twenty were in. The DOM case must fail.

  2. THE SAME TABLE LOSES THE VEHICLE ENTIRELY. The source census's gate must fail, because that
     is the one instrument that sees a screen nobody listed.

  3. THE TWO HALVES OF THE SHAPE RULE, one per instrument. (3a) A label/value table on `store_360`
     GAINS `--stack`: `labelTableCells()` reads `thead tr`, that table has none, so every stacked
     cell becomes an unlabelled value -- "add --stack everywhere" is the obvious wrong fix. Only
     the source census can see it, because the DOM case renders `/analytics` and
     `/platform/analytics` and not that screen; targeting the DOM case at `store_360` is a mutation
     that proves nothing, which is how this roster first read. (3b) The same rule from the other
     side, on a screen the DOM case DOES render: a stacked table loses its `<thead>` entirely.

  4. AN EXEMPTION IS DELETED while the file it covers still holds bare tables. The declared set has
     to be load-bearing rather than decorative.

  5. THE TREE WALK BREAKS. A derived population that stops deriving finds nothing and passes for
     every screen; the premise case, not the gate, must be what says so.

  6. THE EXPLICIT `<tr>` IS REMOVED from `theme_analytic`'s `<thead>`. The browser's parser inserts
     one, so the DOM case cannot see this -- and that is exactly why the source census additionally
     requires it to be written: a stacked table whose column headings depend on parser error
     recovery is a contract nobody can verify from the markup.

  7. THE POSITIONING CONTEXT IS DROPPED from a wrapper. The claim is written into eight views, so
     something has to hold it.

    python3 tests/Support/bin/mutate-p05-17-dashboard-table-stacking.py [--check]
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main   # noqa: E402

CENSUS = 'tests/Unit/Ui/EveryTableIsOnATableVehicleTest.php'
DOM = 'tests/Feature/Analytics/DashboardTablesCannotOverflowThePageTest.php'

ANALYTICS = 'resources/views/platform/analytics.blade.php'
STORE360 = 'resources/views/superadmin/store_360.blade.php'
REVENUE = 'resources/views/superadmin/platform_revenue.blade.php'
THEME = 'resources/views/theme_analytic.blade.php'

STACKS = 'test_every_figure_table_on_both_dashboards_stacks_at_phone_width'
GATE = 'every_table_is_on_a_vehicle_or_declared'
SHAPE = 'a_column_table_stacks_and_a_definition_table_does_not'
POPULATION = 'the_population_is_the_whole_view_tree'

MUTATIONS = [
    Mutation(
        name='1. a dashboard table loses --stack and is a sideways scroll again',
        path=ANALYTICS,
        old="""<table class="table ss-table ss-table--stack">
                    <caption class="ss-visually-hidden">
                        {{ __('Payments collected across all stores, one row per currency. The rows are not added together.') }}""",
        new="""<table class="table ss-table">
                    <caption class="ss-visually-hidden">
                        {{ __('Payments collected across all stores, one row per currency. The rows are not added together.') }}""",
        test_file=DOM,
        filter=STACKS,
    ),
    Mutation(
        name='2. the same table loses the vehicle entirely',
        path=ANALYTICS,
        old="""<table class="table ss-table ss-table--stack">
                    <caption class="ss-visually-hidden">
                        {{ __('Payments collected across all stores, one row per currency. The rows are not added together.') }}""",
        new="""<table class="table">
                    <caption class="ss-visually-hidden">
                        {{ __('Payments collected across all stores, one row per currency. The rows are not added together.') }}""",
        test_file=CENSUS,
        filter=GATE,
    ),
    Mutation(
        name='3a. a label/value table gains --stack (the source census must refuse it)',
        path=STORE360,
        old='<table class="table ss-table">',
        new='<table class="table ss-table ss-table--stack">',
        test_file=CENSUS,
        filter=SHAPE,
    ),
    Mutation(
        name='3b. a STACKED table loses its column headings, so every card cell is unlabelled',
        path=ANALYTICS,
        old="""                    <thead>
                        <tr>
                            <th scope="col">{{ __('Currency') }}</th>
                            <th scope="col">{{ __('Collected') }}</th>
                        </tr>
                    </thead>
""",
        new='',
        test_file=DOM,
        filter=STACKS,
    ),
    Mutation(
        name='4. an exemption is deleted while its file still holds bare tables',
        path=CENSUS,
        old="        'resources/views/pos/create.blade.php' => 'live POS cart; fixed two-pane touch layout',",
        new='',
        test_file=CENSUS,
        filter=GATE,
    ),
    Mutation(
        name='5. the tree walk breaks, so the census finds nothing and passes for every screen',
        path=CENSUS,
        old="            if ($file->isFile() && str_ends_with($file->getFilename(), '.blade.php')) {",
        new="            if ($file->isFile() && str_ends_with($file->getFilename(), '.blade.phpXX')) {",
        test_file=CENSUS,
        filter=POPULATION,
    ),
    Mutation(
        name='6. the explicit <tr> goes, leaving the headings to parser error recovery',
        path=THEME,
        old="""                                <tr>
                                <th>{{ __('Page URL') }}</th>""",
        new="""                                <th>{{ __('Page URL') }}</th>""",
        test_file=CENSUS,
        filter=SHAPE,
    ),
    Mutation(
        name='7. the positioning context is dropped from a wrapper',
        path=ANALYTICS,
        old="""<div class="table-responsive ss-table-wrap">
                <table class="table ss-table ss-table--stack">
                    <caption class="ss-visually-hidden">
                        {{ __('Payments collected across all stores, one row per currency. The rows are not added together.') }}""",
        new="""<div class="table-responsive">
                <table class="table ss-table ss-table--stack">
                    <caption class="ss-visually-hidden">
                        {{ __('Payments collected across all stores, one row per currency. The rows are not added together.') }}""",
        test_file=DOM,
        filter=STACKS,
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
