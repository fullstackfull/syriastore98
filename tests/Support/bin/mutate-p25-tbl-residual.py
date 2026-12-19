#!/usr/bin/env python3
"""
`P2.5-TBL-RESIDUAL` — PROVE `MerchantResidualTablesUseDesignSystemTest` CATCHES WHAT IT CLAIMS.

The slice brings eighteen merchant tables into one of the admin's two table systems. Every one of
its claims has a way of being satisfied for the wrong reason, and these are those ways:

  1. THE CLASS IS IN THE FILE BUT NOT ON AN ANCESTOR. This is the failure mode this repository has
     already shipped once (a submit button textually inside a form and not its descendant in the
     parsed tree). Moving `ss-dt-card-body` off the wrapper and onto a SIBLING leaves the grep
     green and the selector matching nothing, so the parsed-tree limb must be the one that bites.

  2. THE CENSUS IS SATISFIED BY PROSE ABOUT ITSELF. CLAUDE.md records this eight times over: a
     comment naming the thing a census measures. The census strips `{{-- --}}` before reading, so
     putting `ss-table ss-table--stack` in a comment beside an unwrapped table must NOT satisfy it.

  3. THE SAFE SET IS REALLY INVERTED. A new merchant view with a bare `<table>` must be a finding
     BY DEFAULT rather than needing to be added to a list of known-bad files. The mutation adds
     one, the way a later lane would.

  4. A DECLARED EXCEPTION IS NOT A BLANK CHEQUE. The exception list must rot loudly: an entry
     naming a file that no longer renders a table is excusing nothing.

  5. HALF A VEHICLE IS WORSE THAN NONE. `ss-table--stack` without the `ss-table` base leaves the
     stacked CSS inert while `observeStackedTables()` still matches the table -- so the roles and
     labels are applied to a table that is NOT display:block. Caught by its own case.

  6. THE PHYSICAL-DIRECTION LITERAL. Restoring `text-right` on the dashboard's price heading is
     the one defect here that no colour or contrast harness can see, and it is invisible in the
     English capture.

  7. THE COLUMN IS COHERENT IN BOTH BRANCHES. Dropping `ss-dt-num` from the `In Variant` branch
     alone leaves a column whose alignment depends on whether a product happens to have variants
     -- which is exactly the kind of thing that photographs fine on a seeded fixture.

    python3 tests/Support/bin/mutate-p25-tbl-residual.py
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main   # noqa: E402

TEST = 'tests/Unit/Ui/MerchantResidualTablesUseDesignSystemTest.php'
RENDER_TEST = 'tests/Feature/Merchant/MerchantResidualTablesRenderTest.php'

MUTATIONS = [
    Mutation(
        name='1. the DataTable class is in the file but NOT an ancestor of the table',
        path='resources/views/email_templates/index.blade.php',
        old='<div class="card-body table-border-style ss-dt-card-body">',
        new='<div class="card-body table-border-style"><span class="ss-dt-card-body"></span>',
        test_file=TEST,
        filter='test_a_library_initialised_table_is_inside_the_datatable_scope',
    ),
    Mutation(
        name='2. the census is offered a COMMENT naming the classes instead of the markup',
        path='resources/views/kyc/access-log.blade.php',
        old='<table class="table ss-table ss-table--stack">',
        new='{{-- ss-table ss-table--stack --}}<table class="table">',
        test_file=TEST,
        filter='test_every_merchant_table_is_in_one_of_the_two_systems_or_declared',
    ),
    Mutation(
        name='3. a NEW merchant table arrives in neither system (the safe set is inverted)',
        path='resources/views/theme_analytic.blade.php',
        old='<table class="table ss-table ss-table--stack">',
        new='<table class="table ss-table ss-table--stack">\n<!-- --></table><table class="table">',
        test_file=TEST,
        filter='test_every_merchant_table_is_in_one_of_the_two_systems_or_declared',
    ),
    # RETARGETED 2026-12-06 (`P05-17`, lane K). This pointed at `resources/views/order/show.blade.php`
    # and its anchor `<table class="table datatable">`. That view is no longer a declared exception
    # and no longer holds a table at all: it is a `<dl class="ss-deflist">` now, which is the
    # remediation the exception entry itself had prescribed. The anchor was dead, so `--check` would
    # have reported a survivor on a green test -- the mutation moves to another entry that is still
    # in the list and still renders one -- and the FIRST retarget, at `country/index.blade.php`,
    # SURVIVED: that file holds three tables, so turning one into a `<div>` left two and the
    # "renders no table any more" assertion was still satisfied. The replacement holds exactly one.
    # A mutation aimed at a file rather than at the only instance in it is a mutation that proves
    # nothing, which is the same error in miniature as a whole-file assertion.
    Mutation(
        name='4. a declared exception stops rendering a table and the list goes on excusing it',
        path='resources/views/country/filter.blade.php',
        old='<table class="table mb-0  dataTable">',
        new='<div class="table mb-0  dataTable">',
        test_file=TEST,
        filter='test_the_exception_list_does_not_rot',
    ),
    Mutation(
        name='5. `--stack` without the `ss-table` base: stacked CSS inert, labeller still matching',
        path='resources/views/delivery-syria/index.blade.php',
        old='<table class="table ss-table ss-table--stack align-middle">',
        new='<table class="table ss-table--stack align-middle">',
        test_file=TEST,
        filter='test_no_target_joins_the_stacked_css_without_joining_the_labeller',
    ),
    Mutation(
        name='6. the dashboard price heading goes back to a physical `text-right`',
        path='resources/views/dashboard.blade.php',
        old='<th scope="col" class="sort ss-dt-num" data-sort="completion">',
        new='<th scope="col" class="sort text-right" data-sort="completion">',
        test_file=TEST,
        filter='test_the_dashboards_price_column_mirrors',
    ),
    Mutation(
        name='7. only ONE of the two price branches keeps its end alignment',
        path='resources/views/dashboard.blade.php',
        old='''<td class="ss-dt-num">
                                                        <span class="text-muted">{{ __('In Variant') }}</span>''',
        new='''<td>
                                                        <span class="text-muted">{{ __('In Variant') }}</span>''',
        test_file=TEST,
        filter='test_the_dashboards_price_column_mirrors',
    ),

    # ---------------------------------------------------------------------------------------------
    # 8 AND 9 DRIVE THE RENDER TEST, NOT THE SOURCE ONE, and that is the point of having both.
    # A source parse of one Blade file cannot see what Blade, its `@include`s and the layout do to
    # the ancestry; these two revert the real change and let the rendered-tree assertion rule.
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='8. the dashboard wrapper loses the class (the RENDERED ancestry limb)',
        path='resources/views/dashboard.blade.php',
        old='<div class="table-responsive ss-dt-card-body">',
        new='<div class="table-responsive">',
        test_file=RENDER_TEST,
        filter='test_the_dashboard_grid_is_in_the_datatable_system',
    ),
    Mutation(
        # Re-pointed 2026-12-16: `premium-cards` wrapped this screen's content in
        # `.ss-card__body`, which indented the block by four spaces. The mutated PROPERTY is
        # unchanged; only the anchor's whitespace moved. Caught by
        # `MutationHarnessAnchorsResolveTest` at integration, on its first merge.
        name='9. the analytics scrollers lose `.ss-table-wrap` (the GAP-378 positioning context)',
        path='resources/views/analytics/index.blade.php',
        old='<div class="table-responsive ss-table-wrap">\n                        <table class="table ss-table ss-table--stack">\n                            <caption class="ss-visually-hidden">{{ __(\'Scheduled exports\') }}</caption>',
        new='<div class="table-responsive">\n                        <table class="table ss-table ss-table--stack">\n                            <caption class="ss-visually-hidden">{{ __(\'Scheduled exports\') }}</caption>',
        test_file=RENDER_TEST,
        filter='test_the_analytics_tables_are_in_the_design_systems_own_system',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
