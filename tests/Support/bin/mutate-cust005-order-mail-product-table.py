#!/usr/bin/env python3
"""`CUST-005` -- the mutation roster for the order mail's product table.

`Utility::replaceVariables()`'s `{cart_table}` block, which is LIVE on every order mail -- unlike
the favourites block beside it. One unscoped read (the assigned item) and three defects found while
taking it, each restored here in its original spelling.
"""
import os
import sys

sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__))))

from mutate import Mutation, run, check  # noqa: E402

UTILITY = 'app/Models/Utility.php'
TEST = 'tests/Feature/Security/OrderMailProductTableTest.php'

MUTATIONS = [
    Mutation(
        name='1. the product read loses its store predicate',
        path=UTILITY,
        # ANCHORED WITH ITS OWN NEXT STATEMENT. The favourites block two paragraphs below now
        # carries a byte-identical product read -- both were fixed the same way -- so the bare
        # statement occurs TWICE in this file and `check()` refused it as a dead anchor. That is
        # the harness catching the thing it exists for: an ambiguous anchor is applied nowhere.
        old="""                $product = Product::where('id', $item->product_id)
                    ->where('store_id', $store->id)
                    ->first();

                $lineName = isset($item->name) ? trim((string) $item->name) : '';""",
        new="""                $product = Product::where('id', $item->product_id)->first();

                $lineName = isset($item->name) ? trim((string) $item->name) : '';""",
        test_file=TEST,
        filter='test_another_stores_product_id_names_nothing_in_this_stores_mail',
    ),
    Mutation(
        name="2. the quantity cell reads the key no writer stores (the original `qty`)",
        path=UTILITY,
        old="""                $lineQuantity = $item->quantity ?? $item->qty ?? '';""",
        new="""                $lineQuantity = $item->qty ?? '';""",
        test_file=TEST,
        filter='test_the_quantity_column_carries_the_quantity',
    ),
    Mutation(
        name='3. the price fallback goes back to the precedence bug',
        path=UTILITY,
        old="""                $linePrice = $item->final_price ?? $item->price ?? '';""",
        new="""                $linePrice = $item->final_price ?? '';""",
        test_file=TEST,
        filter='test_a_row_with_only_a_unit_price_still_prices_the_line',
    ),
    Mutation(
        name="4. the line is named from the catalogue instead of from the order's own record",
        path=UTILITY,
        old="""                $lineName = isset($item->name) ? trim((string) $item->name) : '';

                if ($lineName === '') {
                    $lineName = trim((string) ($product->name ?? ''));
                }""",
        new="""                $lineName = trim((string) ($product->name ?? ''));""",
        test_file=TEST,
        filter='test_a_deleted_product_is_still_named_from_the_orders_own_record',
    ),
    Mutation(
        name='5. the stray closing cell tag comes back',
        path=UTILITY,
        old="""                $listItems .= '<td>' . $linePrice . '</td>';
                $listItems .= '</tr>';""",
        new="""                $listItems .= '<td>' . $linePrice . '</td>';
                $listItems .= '</td>';
                $listItems .= '</tr>';""",
        test_file=TEST,
        filter='test_each_row_has_exactly_four_cells',
    ),
]

if __name__ == '__main__':
    # `sys.exit`: the registered-roster gate reads this status, and a bare `check(...)`
    # threw it away -- a dead anchor printed "proves NOTHING" into a gate that read 0.
    if '--check' in sys.argv:
        sys.exit(check(MUTATIONS))

    sys.exit(run(MUTATIONS, command=['vendor/bin/phpunit']))
