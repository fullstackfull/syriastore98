#!/usr/bin/env python3
"""
MUTATION PROOF for the six merchant-admin controls the browser computed no accessible name for,
and for the `.btn-danger` that read black-on-pink at 3.82:1 in dark mode.

WHY EACH SITE IS MUTATED SEPARATELY. The two copies of the order-create product row are the point:
one is Blade, one is a JavaScript template literal that `#add-product` appends, and a repair to one
is invisible in the other. A mutation list that reverted only the Blade copy would prove the test
notices the first order line and say nothing about the second -- which is the shape of the defect,
not of the fix. Likewise `stock_report.blade.php` holds THREE `language.paginate` blocks and
`country/index.blade.php` three more: one mutation per direction is not enough, so the test counts
blocks per file and the mutations revert one block out of three.

Run from the repository root:  python3 tests/Support/bin/mutate-p25-admin-accessible-names.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

TEST = 'tests/Unit/Ui/MerchantAdminAccessibleNamesTest.php'
APP_SETTING = 'resources/views/AppSetting/index.blade.php'
CREATE_ORDER = 'resources/views/order/createOrder.blade.php'
STOCK = 'resources/views/reports/stock_report.blade.php'
WOO = 'resources/views/woocommerce/product.blade.php'
DS = 'public/css/store-syria-ds.css'

LOGO = 'test_the_app_setting_logo_links_name_themselves'
PAGINATE = 'test_every_icon_only_datatables_pagination_control_carries_a_hidden_label'
ROWS = 'test_both_copies_of_the_order_product_row_label_their_controls'
STRING = 'test_the_new_string_is_translated_in_both_catalogues'
PREMISE = 'test_premise_the_screen_reader_only_class_exists'

MUTATIONS = [
    # ---- /app-setting: the two full-size image links --------------------------------------------
    Mutation(
        name='the invoice-logo image loses its alt (link name goes empty)',
        path=APP_SETTING,
        old="""alt="{{ __('Invoice Logo') }}">""",
        new='>',
        test_file=TEST,
        filter=LOGO,
    ),
    Mutation(
        name='the store-image alt becomes an untranslated literal',
        path=APP_SETTING,
        old="""alt="{{ __('Store Image') }}">""",
        new='alt="Store Image">',
        test_file=TEST,
        filter=LOGO,
    ),

    # ---- the DataTables pagination arrows --------------------------------------------------------
    # ONE OF THREE BLOCKS in stock_report. The first draft of the test asked only whether the FILE
    # mentioned `ss-visually-hidden`, and a mutation of one block survived it -- CLAUDE.md's
    # recorded 44px failure. The test now walks each block, so this bites.
    Mutation(
        name='ONE of stock_report\'s three `next` arrows loses its hidden label',
        path=STOCK,
        old="""next: '<i class="ti ti-chevron-right" aria-hidden="true"></i><span class="ss-visually-hidden">@lang('Next')</span>',
                        previous: '<i class="ti ti-chevron-left" aria-hidden="true"></i><span class="ss-visually-hidden">@lang('Previous')</span>'
                    },
                    info: "@lang('Showing') _START_ @lang('to') _END_ @lang('of') _TOTAL_ @lang('entries')", // Localize pagination info
                    emptyTable: "@lang('No data available in table')",
                },
                drawCallback: function(settings) {
                    removeSortingOrderFromHeader();
                    // Apply classes to the button container after DataTable initialization""",
        new="""next: '<i class="ti ti-chevron-right" aria-hidden="true"></i>',
                        previous: '<i class="ti ti-chevron-left" aria-hidden="true"></i><span class="ss-visually-hidden">@lang('Previous')</span>'
                    },
                    info: "@lang('Showing') _START_ @lang('to') _END_ @lang('of') _TOTAL_ @lang('entries')", // Localize pagination info
                    emptyTable: "@lang('No data available in table')",
                },
                drawCallback: function(settings) {
                    removeSortingOrderFromHeader();
                    // Apply classes to the button container after DataTable initialization""",
        test_file=TEST,
        filter=PAGINATE,
    ),
    Mutation(
        name='the woocommerce glyph stops being hidden from the accessibility tree',
        path=WOO,
        old="""<i class="ti ti-chevron-right" aria-hidden="true"></i>""",
        new="""<i class="ti ti-chevron-right"></i>""",
        test_file=TEST,
        filter=PAGINATE,
    ),
    Mutation(
        name='a view declares three paginate blocks and keeps two',
        path=TEST,
        old="""        'resources/views/reports/stock_report.blade.php' => 3,""",
        new="""        'resources/views/reports/stock_report.blade.php' => 2,""",
        test_file=TEST,
        filter=PAGINATE,
    ),

    # ---- both copies of the order-create product row --------------------------------------------
    Mutation(
        name='the BLADE copy\'s price label loses its `for`',
        path=CREATE_ORDER,
        old="""<label class="form-label" for="ss-order-price-0">""",
        new="""<label class="form-label">""",
        test_file=TEST,
        filter=ROWS,
    ),
    Mutation(
        name='the JAVASCRIPT copy\'s price label loses its `for` (the invisible half)',
        path=CREATE_ORDER,
        old="""<label class="form-label" for="ss-order-price-${productIndex}">""",
        new="""<label class="form-label">""",
        test_file=TEST,
        filter=ROWS,
    ),
    Mutation(
        name='a label points at an id no control in the row carries',
        path=CREATE_ORDER,
        old="""for="ss-order-subtotal-0">{{ __('Subtotal') }}""",
        new="""for="ss-order-subtotal-nowhere">{{ __('Subtotal') }}""",
        test_file=TEST,
        filter=ROWS,
    ),
    Mutation(
        name='the JAVASCRIPT copy\'s remove button loses its accessible name',
        path=CREATE_ORDER,
        old="""<button type="button" class="btn btn-danger btn-sm remove-product"
                            aria-label="{{ __('Remove this product from the order') }}">""",
        new="""<button type="button" class="btn btn-danger btn-sm remove-product">""",
        test_file=TEST,
        filter=ROWS,
    ),

    # ---- the string, and the premise -------------------------------------------------------------
    Mutation(
        name='the Arabic translation of the remove label goes blank',
        path='resources/lang/ar.json',
        old='"Remove this product from the order": "إزالة هذا المنتج من الطلب"',
        new='"Remove this product from the order": ""',
        test_file=TEST,
        filter=STRING,
    ),
    Mutation(
        name='the design system stops defining `.ss-visually-hidden` (labels become visible text)',
        path=DS,
        old='.ss-visually-hidden {\n    position: absolute !important;',
        new='.ss-visually-hidden-legacy {\n    position: absolute !important;',
        test_file=TEST,
        filter=PREMISE,
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
