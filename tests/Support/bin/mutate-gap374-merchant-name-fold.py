#!/usr/bin/env python3
"""
GAP-374 -- per-site removal check for the merchant-side Arabic name fold.
=================================================================================================

Five declaration sites across four surfaces were moved onto
`App\\Support\\Search\\ProductNameIndex::applyNameFilter()`. A test that passes once the whole
change is in place does not establish that each site is measured: four of the five could be
unreachable from the suite and the fifth would carry every case. So each site is reverted to the
bare `name LIKE` predicate it used to carry, ON ITS OWN, and the test must go red.

-------------------------------------------------------------------------------------------------
 A CLEAN-SOURCE BASELINE RUNS FIRST, AND THAT IS NOT CEREMONY
-------------------------------------------------------------------------------------------------

`tests/Support/bin/mutate.py`'s shared `run()` applies a mutation, runs the filtered case and reads
RED as CAUGHT. It never runs the unmutated source, so "every mutation caught" from that runner is
also what you get from a test that can NEVER pass -- a broken regex, a premise that fires, a
fixture that does not build. Lane `premium-storefront` measured exactly that on 2026-12-16: a
character-class `}` inside a brace-delimited pattern made `preg_match()` return false, the
assertion was red on correct source, and all 13 mutations read as CAUGHT. This harness refuses to
mutate unless the baseline is GREEN, and says so.

Blade is not involved here, so no `view:clear` is needed; the compiled-template hazard CLAUDE.md
§1 records does not apply. Every file is restored from its own pre-run bytes, in a `finally`, so an
interrupted run leaves the tree as it found it.

    php artisan test is run ONE PROCESS AT A TIME in this worktree, per CLAUDE.md §3.

Usage:  python3 tests/Support/bin/mutate-gap374-merchant-name-fold.py
Exit 0 only when the baseline is green and every mutation is caught.
"""

import io
import os
import subprocess
import sys

#  `bin` -> `Support` -> `tests` -> the repository root: FOUR levels, and the first draft of this
#  line used three. It resolved to `tests/`, `php artisan test` answered *Could not open input file:
#  artisan*, and the baseline guard below reported RED and refused to mutate -- which is the guard
#  doing its job on its own author, and the reason it is worth having.
ROOT = os.path.abspath(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', '..'))
TEST = 'tests/Feature/Merchant/MerchantArabicProductSearchTest.php'

API = 'app/Http/Controllers/Api/DashboardController.php'
TILL = 'app/Http/Controllers/ProductController.php'
PALETTE = 'app/Http/Controllers/MerchantSearchController.php'
LIST_ = 'app/DataTables/ProductDataTable.php'

# Each mutation: (label, file, find, replace). `find` must occur exactly once.
#
# A mutation needing TWO edits is written as (label, file, [(find, replace), ...]) -- the group
# mutation below needs both ends of a closure, and splitting it into two mutations would leave the
# source un-parseable in each half.
MUTATIONS = [
    (
        'admin API (the shipped Flutter door) loses the fold',
        API,
        """    $products = \\App\\Support\\Search\\ProductNameIndex::applyNameFilter(
        Product::where('store_id', $store->id),
        $request->name
    )
        ->with(['ProductData', 'brand', 'label'])
        ->paginate(15);""",
        """    $products = Product::where('store_id', $store->id)
        ->where('name', 'LIKE', '%' . $request->name . '%')
        ->with(['ProductData', 'brand', 'label'])
        ->paginate(15);""",
    ),
    (
        'the till: all-categories branch loses the fold',
        TILL,
        """                if ($request->cat_id == '0') {
                    $products = \\App\\Support\\Search\\ProductNameIndex::applyNameFilter(
                        Product::where('store_id', getCurrentStore()),
                        $request->search
                    )->get();""",
        """                if ($request->cat_id == '0') {
                    $products = Product::where('name', 'LIKE', "%{$request->search}%")->where('store_id', getCurrentStore())->get();""",
    ),
    (
        'the till: per-category branch loses the fold',
        TILL,
        """                } else {
                    $products = \\App\\Support\\Search\\ProductNameIndex::applyNameFilter(
                        Product::where('store_id', getCurrentStore()),
                        $request->search
                    )->Where('category_id', $request->cat_id)->get();""",
        """                } else {
                    $products = Product::where('name', 'LIKE', "%{$request->search}%")->where('store_id', getCurrentStore())->Where('category_id', $request->cat_id)->get();""",
    ),
    (
        'the global search palette loses the fold',
        PALETTE,
        """        $query = \\App\\Support\\Search\\ProductNameIndex::applyNameFilter(
            Product::query()->whereNull('product_type'),
            $this->strip($term)
        );""",
        """        $query = Product::query()
            ->whereNull('product_type')
            ->where('name', 'LIKE', $this->like($term));""",
    ),
    (
        'the product list loses its name filterColumn',
        LIST_,
        """            ->filterColumn('name', function ($query, $keyword) {
                \\App\\Support\\Search\\ProductNameIndex::applyNameFilter($query, $keyword);
            })
""",
        '',
    ),
    (
        # THE MUTATION AN INDEPENDENT REVIEW SAID WAS MISSING, AND IT IS THE MOST IMPORTANT ONE.
        # The five site mutations above revert to a bare `name LIKE` that KEEPS the store
        # predicate, so each measures "does the fold reach this door" and none measures "does the
        # parenthesised group hold". This one takes the group away and leaves the fold: every limb
        # attaches to `$query` directly, so the folded `orWhere` escapes the caller's `store_id`
        # -- the `GAP-341` shape -- and a foreign store's identically-named product comes back on
        # every door that has no other nesting. `Product` is in no `scoped_models` list, so nothing
        # else would catch it.
        'ProductNameIndex loses the parenthesised group (the GAP-341 shape)',
        'app/Support/Search/ProductNameIndex.php',
        [
            (
                """        $query->where(function ($inner) use ($raw, $folded, $stored, $synonyms) {
            $inner->where('name', 'LIKE', $raw);""",
                """        $inner = $query;
        {
            $inner->where('name', 'LIKE', $raw);""",
            ),
            (
                """        });

        return $query;""",
                """        }

        return $query;""",
            ),
        ],
    ),
    (
        'the palette stops stripping before its length gate (the wildcard dump returns)',
        PALETTE,
        '        $term = $this->strip($raw);\n',
        '        $term = $raw;\n',
    ),
]

# -------------------------------------------------------------------------------------------------
#  ONE MUTATION WAS WITHDRAWN, AND THE REASON IS WORTH MORE THAN THE SCORE IT WOULD HAVE ADDED.
#
#  The sixth mutation first read: hand `products()` the RAW term instead of `$this->strip($term)`.
#  It SURVIVED, and the survivor was CORRECT -- `search()` already strips at `:111`, BEFORE its
#  length gate, so by the time `products()` is reached there is no `%` left to strip and the inner
#  call is defensive, not load-bearing. `%%` never reaches `products()` at all: stripped to the
#  empty string it fails `mb_strlen($term) < MIN_LENGTH` and the handler returns empty sections.
#
#  So the surviving mutation was measuring a no-op, and "fixing" the test to catch it would have
#  asserted a property the code does not have. The mutation is re-aimed at the strip that IS the
#  control -- the one above the length gate -- where removing it lets a two-character wildcard term
#  through and `applyNameFilter('')` returns the query with no name predicate at all, i.e. the
#  merchant's whole catalogue from a search box. That one is caught.
# -------------------------------------------------------------------------------------------------


def run_test():
    """The whole test file. Returns (ok, tail) -- ok is True when PHPUnit exits 0."""
    proc = subprocess.run(
        ['php', 'artisan', 'test', TEST],
        cwd=ROOT, capture_output=True, text=True,
    )
    tail = (proc.stdout + proc.stderr).strip().splitlines()
    return proc.returncode == 0, '\n'.join(tail[-6:])


def main():
    os.chdir(ROOT)

    print('BASELINE: the test on unmutated source must be GREEN, or every mutation below')
    print('          reads as CAUGHT while measuring nothing.')
    ok, tail = run_test()

    if not ok:
        print('\nBASELINE IS RED. Nothing was mutated. Fix the test first.\n')
        print(tail)
        return 1

    print('  baseline green.\n')

    caught = 0
    survived = []

    for entry in MUTATIONS:
        label, relative = entry[0], entry[1]
        edits = entry[2] if isinstance(entry[2], list) else [(entry[2], entry[3])]

        original = io.open(relative, encoding='utf-8').read()
        mutated = original
        unique = True

        for find, replace in edits:
            if mutated.count(find) != 1:
                print('MUTATION SKIPPED -- the anchor is not unique in %s (%d matches): %s'
                      % (relative, mutated.count(find), label))
                survived.append(label + ' [anchor not found]')
                unique = False
                break

            mutated = mutated.replace(find, replace)

        if not unique:
            continue

        try:
            io.open(relative, 'w', encoding='utf-8').write(mutated)
            ok, tail = run_test()
        finally:
            io.open(relative, 'w', encoding='utf-8').write(original)

        if ok:
            print('SURVIVED  %s' % label)
            print('          %s' % tail.replace('\n', '\n          '))
            survived.append(label)
        else:
            print('caught    %s' % label)
            caught += 1

    print('\n%d mutations, %d caught, %d survived.' % (len(MUTATIONS), caught, len(survived)))

    if survived:
        print('\nSURVIVORS -- each is a site the test does not measure:')
        for label in survived:
            print('  * %s' % label)
        return 1

    return 0


if __name__ == '__main__':
    sys.exit(main())
