#!/usr/bin/env python3
"""
P05-19 — THE MUTATION BATTERY FOR THE TWO REPORT-SURFACE PREDICATE REPAIRS.
==================================================================================================

WHY THIS IS A SCRIPT AND NOT A PARAGRAPH. CLAUDE.md's discipline is stricter than ordinary TDD:
after the fix, revert it and confirm the test reddens again. A sentence saying "the mutants were
killed" is the claim this project has been burned by most often — `tests/Support/bin/mutate.py`'s
own docblock records a harness that reported six mutations as SURVIVING when the search string had
never matched, which is the most dangerous possible result.

So every mutation here is applied by CHECKSUM-VERIFIED replacement and the harness FAILS LOUDLY
when a search string does not occur exactly once. It also fails when a mutant SURVIVES, and when a
mutant declared as a diagnostic is unexpectedly caught — both directions, because a declaration
that has stopped being true is worth as much as a failing assertion.

USAGE
    python3 tests/Support/bin/mutate-p05-19-report-predicates.py

ONE `php artisan test` PROCESS PER WORKTREE. This script runs them one at a time; do not run it
while another suite is running in the same worktree (CLAUDE.md §3 — a `Storage::fake()` disk is
shared by every PHPUnit process in a tree).

Exit 0 = every mutant behaved as declared. Exit 1 = one did not. Exit 2 = a mutation could not be
applied, so nothing was measured.
"""

import hashlib
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[3]

DATATABLE = ROOT / "app/DataTables/SalesDownloadableProductDataTable.php"
CONTROLLER = ROOT / "app/Http/Controllers/ThemeAnalyticController.php"

DOWNLOADABLE_TEST = "tests/Feature/Security/DownloadableReportTenantScopeTest.php"
THEME_TEST = "tests/Feature/Security/ThemeAnalyticVisitPredicateTest.php"

SAFE = "\\App\\Support\\Tenancy\\OperatorStoreSelection::reportStoreId()"

# (id, file, test file, search, replacement, must_be_caught, what it measures)
MUTANTS = [
    (
        "D1",
        DATATABLE,
        DOWNLOADABLE_TEST,
        "        ->where('orders.store_id', $storeId)",
        "        ->where('orders.store_id', getCurrentStore())",
        True,
        "the EXACT pre-repair predicate. Kills the storeless-operator case (literal 1 -> store 1) "
        "AND the no-store case (uncast null -> `store_id IS NULL` -> the orphaned orders).",
    ),
    (
        "D2",
        DATATABLE,
        DOWNLOADABLE_TEST,
        "        return $this->reportStoreId ??= " + SAFE + ";",
        "        return $this->reportStoreId ??= (int) getCurrentStore();",
        True,
        "the helper kept but its SOURCE reverted, with the cast retained. Declared to kill the "
        "storeless-operator case ONLY: the cast alone closes the null limb, so this separates "
        "which half of the repair does which job.",
    ),
    (
        "D3",
        DATATABLE,
        DOWNLOADABLE_TEST,
        "        ->where('orders.store_id', $storeId)",
        "",
        True,
        "the row-set predicate DELETED outright. `Order` is in no `scoped_models` entry and "
        "registers no scope, so nothing else confines the report at all.",
    ),
    (
        "D4",
        DATATABLE,
        DOWNLOADABLE_TEST,
        "        return Product::where('id', $id)\n"
        "            ->where('store_id', $this->reportStoreId())\n"
        "            ->first();",
        "        return Product::where('id', $id)->first();",
        True,
        "the product resolver's store predicate deleted — the `product_json` id reaching every "
        "tenant's catalogue, which is what printed a foreign product's name.",
    ),
    (
        "D5",
        DATATABLE,
        DOWNLOADABLE_TEST,
        "        if ($product === null || $id === false || $id <= 0) {\n"
        "            return null;\n"
        "        }\n"
        "\n"
        "        return ProductVariant::where('id', $id)\n"
        "            ->where('product_id', $product->id)\n"
        "            ->first();",
        "        if ($id === false || $id <= 0) {\n"
        "            return null;\n"
        "        }\n"
        "\n"
        "        return ProductVariant::where('id', $id)->first();",
        True,
        "the variant's binding to the product deleted. Killed on the DOWNLOADABLE FILE PATH rather "
        "than on the name: the `attachment` column prints the variant's file independently.",
    ),
    (
        "D6",
        DATATABLE,
        DOWNLOADABLE_TEST,
        "        ->leftJoin('products', function ($join) use ($storeId) {\n"
        "            $join->on('orders.product_id', '=', 'products.id')\n"
        "                ->where('products.store_id', '=', $storeId);\n"
        "        })",
        "        ->leftJoin('products', 'orders.product_id', '=', 'products.id')",
        True,
        "the join's store predicate deleted. The joined `products.name` is the table's SORT key and "
        "never reaches the response, so this is killed by a statement-level assertion — and it "
        "SURVIVED the first six cases, which is why that case exists.",
    ),
    (
        "D7",
        DATATABLE,
        DOWNLOADABLE_TEST,
        "        ->leftJoin('products', function ($join) use ($storeId) {\n"
        "            $join->on('orders.product_id', '=', 'products.id')\n"
        "                ->where('products.store_id', '=', $storeId);\n"
        "        })",
        "        ->leftJoin('products', 'orders.product_id', '=', 'products.id')\n"
        "        ->where('products.store_id', '=', $storeId)",
        True,
        "THE TRAP, not a simplification: the same condition moved from the `ON` clause to a "
        "`WHERE`. False for every unmatched row, so the left join becomes an inner one and every "
        "multi-line order disappears from the merchant's OWN report.",
    ),
    (
        "T1",
        CONTROLLER,
        THEME_TEST,
        "            $analyticsStoreId = " + SAFE + ";",
        "            $analyticsStoreId = $user->current_store;",
        True,
        "the EXACT pre-repair expression: the store read off the principal's own column, which "
        "compiles to `store_id IS NULL` when that column is empty.",
    ),
    (
        "T2",
        CONTROLLER,
        THEME_TEST,
        "$data['visitor'] = \\DB::table('shetabit_visits')->select(\\DB::raw('count(*) as total'))"
        "->where('store_id', $storeId)->first();",
        "$data['visitor'] = \\DB::table('shetabit_visits')->select(\\DB::raw('count(*) as total'))"
        "->first();",
        True,
        "the chart's visitor-count predicate deleted, so the direct-call case is not vacuous.",
    ),
    (
        "T3",
        CONTROLLER,
        THEME_TEST,
        "$uniq            = \\DB::table('shetabit_visits')->select('ip')->distinct()"
        "->where('store_id',$storeId)->get();",
        "$uniq            = \\DB::table('shetabit_visits')->select('ip')->distinct()->get();",
        True,
        "the chart's unique-IP predicate deleted. Killed by the case that requires the two figures "
        "to AGREE, which is why that assertion is there and not just a count.",
    ),
]


def digest(path: Path) -> str:
    return hashlib.sha256(path.read_bytes()).hexdigest()


def run(test_file: str) -> bool:
    """True when the suite is GREEN."""
    result = subprocess.run(
        ["php", "artisan", "test", test_file],
        cwd=ROOT,
        capture_output=True,
        text=True,
    )
    tail = (result.stdout or "") + (result.stderr or "")
    if "Tests:" not in tail:
        print("    the run produced no summary line at all — treating as INCONCLUSIVE")
        print("    " + tail[-800:].replace("\n", "\n    "))
        sys.exit(2)
    for line in tail.splitlines():
        if line.strip().startswith("Tests:"):
            print("    " + line.strip())
    return result.returncode == 0


def main() -> int:
    originals = {p: p.read_text() for p in {DATATABLE, CONTROLLER}}
    baselines = {p: digest(p) for p in originals}

    print("Baseline — every case must be GREEN before a mutant means anything")
    print("=" * 83)
    for test_file in (DOWNLOADABLE_TEST, THEME_TEST):
        print(f">>> {test_file}")
        if not run(test_file):
            print("    BASELINE IS RED. Nothing below would mean anything; stopping.")
            return 2

    failures = []

    for ident, path, test_file, search, replacement, must_be_caught, what in MUTANTS:
        print()
        print("=" * 83)
        print(f"{ident}  {path.relative_to(ROOT)}")
        print(f"    {what}")

        source = originals[path]
        occurrences = source.count(search)
        if occurrences != 1:
            print(f"    MUTATION NOT APPLICABLE: the search string occurs {occurrences} times, not once.")
            print("    The code has moved. A mutation that never reached the file reports as "
                  "SURVIVED, which is the most dangerous possible result — so this is an error, "
                  "not a skip.")
            return 2

        path.write_text(source.replace(search, replacement))
        after = digest(path)
        if after == baselines[path]:
            print("    MUTATION DID NOT CHANGE THE FILE (checksum unmoved). Refusing to measure.")
            path.write_text(source)
            return 2

        caught = not run(test_file)
        path.write_text(source)
        assert digest(path) == baselines[path], "failed to restore " + str(path)

        verdict = "CAUGHT" if caught else "SURVIVED"
        print(f"    {verdict}")

        if caught != must_be_caught:
            failures.append(
                f"{ident}: declared {'CAUGHT' if must_be_caught else 'SURVIVED'}, measured {verdict}"
            )

    print()
    print("=" * 83)
    if failures:
        print(f"{len(failures)} mutant(s) did not behave as declared:")
        for line in failures:
            print("  " + line)
        print()
        print("A SURVIVOR means the repair is not covered. An unexpected CATCH means the "
              "declaration is the stale thing — fix the declaration, not the test.")
        return 1

    print(f"all {len(MUTANTS)} mutants behaved as declared, and every file was restored")
    return 0


if __name__ == "__main__":
    sys.exit(main())
