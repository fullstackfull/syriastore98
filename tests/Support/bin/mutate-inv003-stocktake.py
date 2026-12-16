#!/usr/bin/env python3
"""INV-003 stocktake and adjustment screen: each rule is broken once and must redden a named case.

WHY THIS DOOR NEEDS A ROSTER AND A GREEN SUITE IS NOT ENOUGH. Every write here lands in a column
the screen then prints, so a mutant that writes the WRONG number still produces a screen with a
number on it and a success flash. Three of the properties below are invisible to any status-code
assertion and two are invisible to any single-request test at all:

  * the optimistic predicate on a COUNT -- delete it and every test that counts a settled figure
    still passes, because the predicate only matters when the figure has MOVED;
  * the absence of that predicate on an ADJUSTMENT -- add one and every test that adjusts a
    settled figure still passes, because it only matters when a sale moved the figure meanwhile.
    These two are opposite mutations of the same line and the roster drives BOTH, because "make
    them consistent" is the single most likely future edit to this file and it is wrong either way;
  * the five reasons being narrower than the record's whole vocabulary -- widen it and a merchant
    can file their own edit as `product_update`, which makes it look like the product form's and is
    only observable by reading the stored row's `event`;
  * the `store_id` comparison on the product, whose deletion leaves a 302 with a flash exactly like
    the refusal it replaces -- which is why every tenancy case here asserts the SENTENCE and the
    raw table, never the status;
  * `mayWrite` being asked by `permits()` rather than by Laratrust's `@permission`, which cannot be
    caught by any test that drives a merchant holding a Laratrust role.

WHAT IS DELIBERATELY NOT MUTATED, each with its reason, because an arm that cannot fail is worse
than no arm:

  * `normaliseCount()`'s `>= 0` is mutated, but its `is_numeric` is not: `TrimStrings` and
    `ConvertEmptyStringsToNull` are items 5 and 6 of the GLOBAL middleware stack (measured by
    reflection on the HTTP kernel), so an empty count arrives as NULL and `is_numeric(null)` is
    false either way. The INV-002 roster withdrew an arm for exactly this reason and recorded the
    measurement rather than keeping a green-for-the-wrong-reason arm.
  * The two `Log::warning` calls. A log line is evidence for a human, and no case here asserts one;
    an arm whose only witness is a file nobody reads would print CAUGHT or SURVIVED at random.
"""

import io
import os
import shutil
import subprocess
import sys

# `bin` -> `Support` -> `tests` -> the repository root. THIS LINE USED TO BE THE ABSOLUTE
# PATH OF A WORKTREE THAT NO LONGER EXISTS (/home/user/wt/b-inv003), which made this harness
# unrunnable anywhere -- a dead instrument of the class CLAUDE.md section 3 records for the
# MySQL roster, where four harnesses printed a skip against a running server and a reader
# concluded the container had none. Repaired 2026-12-16; no assertion changed.
ROOT = os.path.abspath(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', '..'))

SCREEN = 'tests/Feature/Commerce/Inv003StocktakeScreenTest.php'

# THE CORRECTION RECORD'S OWN CASES ARE DRIVEN TOO, for the reason the INV-002 roster records: a
# mutation to the shared vocabulary must be caught wherever it is relied on, and a `--filter` that
# matches NOTHING makes PHPUnit exit non-zero, which this runner would read as CAUGHT. Every filter
# below names a method that exists in exactly one of the two files.
RECORD = 'tests/Feature/Commerce/Inv003StockCorrectionRecordTest.php'

CONTROLLER = 'app/Http/Controllers/StocktakeController.php'
SERVICE = 'app/Services/ProductStockService.php'
CORRECTIONS = 'app/Services/StockCorrections.php'
OUTCOMES = 'app/Support/Commerce/StocktakeOutcomes.php'
VIEW = 'resources/views/stocktake/index.blade.php'
LINE_VIEW = 'resources/views/stocktake/partials/line.blade.php'
ROUTES = 'routes/web.php'

MUTANTS = [
 # ──────────────────────────────────────────────────────────────── WHO MAY WRITE
 ("the write permission degraded to the read one",
  CONTROLLER,
  "    private const WRITE_PERMISSION = 'Edit Products';",
  "    private const WRITE_PERMISSION = 'Manage Products';",
  'the_read_permission_alone_cannot_count_or_adjust'),

 ("the permission limb itself, so any signed-in staff member writes",
  CONTROLLER,
  "        return MerchantPermissions::allows($user, $permission, $storeId);",
  "        return true;",
  'a_merchant_without_the_read_permission_is_refused'),

 ("the operator limb, which `isAbleTo()` alone refuses",
  CONTROLLER,
  "        if (UserPolicy::isOperator($user)) {\n            return true;\n        }",
  "        if (false) {\n            return true;\n        }",
  'a_permitted_merchant_sees_their_own_lines_and_not_another_stores'),

 ("the operator falling through to no store rather than to the literal store 1",
  CONTROLLER,
  "        if ($storeId <= 0) {\n            return redirect()->route('dashboard')->with('error', __('No store is selected.'));\n        }",
  "        if (false) {\n            return redirect()->route('dashboard')->with('error', __('No store is selected.'));\n        }",
  'an_operator_who_has_chosen_no_store_is_refused_rather_than_served_store_one'),

 ("the principal being a `User` at all -- a shopper's session is not a Laratrust subject",
  CONTROLLER,
  "        if (! $user instanceof User) {",
  "        if (false) {",
  'a_merchant_without_the_read_permission_is_refused'),

 ("`mayWrite` answered by `isAbleTo()` alone, i.e. what `@permission` would have done",
  CONTROLLER,
  "            'mayWrite' => $this->permits($user, $resolved, self::WRITE_PERMISSION),",
  "            'mayWrite' => $user->isAbleTo(self::WRITE_PERMISSION),",
  'a_permitted_merchant_sees_their_own_lines_and_not_another_stores'),

 ("the view's own gate, so a read-only merchant is shown forms they cannot submit",
  LINE_VIEW,
  "        @if ($mayWrite)\n            <form method=\"POST\" action=\"{{ route('stocktake.count') }}\">",
  "        @if (true)\n            <form method=\"POST\" action=\"{{ route('stocktake.count') }}\">",
  'a_read_only_merchant_sees_the_figures_and_no_forms'),

 # ─────────────────────────────────────────────────────── WHICH LINE MAY BE WRITTEN
 ("the product's store comparison -- a 302 with a flash either way",
  CONTROLLER,
  "        if ((int) $product->store_id !== $storeId) {\n            return [StocktakeOutcomes::FOREIGN_PRODUCT, null];\n        }",
  "        if (false) {\n            return [StocktakeOutcomes::FOREIGN_PRODUCT, null];\n        }",
  'a_foreign_product_and_a_missing_product_are_different_sentences'),

 ("the same comparison on the ADJUSTMENT door, which shares `line()` and is asserted separately",
  CONTROLLER,
  "        $product = Product::query()->whereKey((int) $productId)->first();",
  "        $product = Product::query()->whereKey((int) $productId)->where('store_id', $storeId)->first();",
  'a_foreign_product_and_a_missing_product_are_different_sentences'),

 ("the variant's `product_id` predicate, without which another product's variant is writable",
  CONTROLLER,
  "        $variant = ProductVariant::query()\n            ->whereKey((int) $variantId)\n            ->where('product_id', (int) $product->id)\n            ->first();",
  "        $variant = ProductVariant::query()\n            ->whereKey((int) $variantId)\n            ->first();",
  'a_variant_of_another_product_is_refused'),

 ("THE OTHER DIRECTION: a `store_id` predicate ADDED back to the variant list read",
  CONTROLLER,
  "        $variants = DB::table('product_variants')\n            ->where('product_id', $productId)",
  "        $variants = DB::table('product_variants')\n            ->where('store_id', $storeId)\n            ->where('product_id', $productId)",
  'a_legacy_variant_with_no_store_id_is_still_countable'),

 ("THE OTHER DIRECTION on the WRITE path: a `store_id` predicate added to the variant lookup",
  CONTROLLER,
  "            ->whereKey((int) $variantId)\n            ->where('product_id', (int) $product->id)\n            ->first();",
  "            ->whereKey((int) $variantId)\n            ->where('store_id', $storeId)\n            ->where('product_id', (int) $product->id)\n            ->first();",
  'a_legacy_variant_with_no_store_id_is_still_countable'),

 # ──────────────────────────────────────────────────── THE ARITHMETIC OF A COUNT
 ("THE OPTIMISTIC PREDICATE, which only matters once the figure has moved",
  SERVICE,
  "        $query = $class::query()->whereKey($model->id)->where($column, $expectedUnits);",
  "        $query = $class::query()->whereKey($model->id);",
  'a_count_against_a_figure_that_has_moved_writes_nothing'),

 ("the agreeing-count premise read, so `UNCHANGED` is published without checking",
  SERVICE,
  "            $stillThere = $class::query()\n                ->whereKey($model->id)\n                ->where($column, $expectedUnits)\n                ->exists();",
  "            $stillThere = true;",
  'a_count_against_a_figure_that_has_moved_writes_nothing'),

 ("a negative count accepted, driving the recorded figure below zero",
  SERVICE,
  "        return $units >= 0 ? $units : null;",
  "        return $units;",
  'a_count_of_zero_is_accepted_and_a_negative_count_is_refused'),

 ("a count of ZERO refused -- the easy off-by-one, and an empty shelf is a legal count",
  SERVICE,
  "        return $units >= 0 ? $units : null;",
  "        return $units > 0 ? $units : null;",
  'a_count_of_zero_is_accepted_and_a_negative_count_is_refused'),

 ("the door's own `< 0` guard on the posted count",
  CONTROLLER,
  "        if (! is_numeric($counted) || (int) $counted < 0 || ! is_numeric($shown)) {",
  "        if (! is_numeric($counted) || ! is_numeric($shown)) {",
  'a_count_of_zero_is_accepted_and_a_negative_count_is_refused'),

 ("`before` taken from the FORM rather than the row, so the history states a figure nobody held",
  CONTROLLER,
  "        $before = $this->currentFigure($model);\n\n        $result = app(ProductStockService::class)->applyCountedStock($model, (int) $counted, (int) $shown);",
  "        $before = (int) $shown;\n\n        $result = app(ProductStockService::class)->applyCountedStock($model, (int) $counted, (int) $shown);",
  'a_count_sets_the_recorded_figure_to_what_was_counted'),

 ("the agreeing count's record, so a shelf counted weekly reads as never counted",
  CONTROLLER,
  "            $this->record($resolved, $model, $before, $before, StockCorrections::EVENT_STOCKTAKE_COUNT, $request);\n\n            return $this->answer(StocktakeOutcomes::UNCHANGED);",
  "            return $this->answer(StocktakeOutcomes::UNCHANGED);",
  'a_count_that_agrees_is_a_success_and_is_recorded_as_one'),

 # ─────────────────────────────────────────────── THE ARITHMETIC OF AN ADJUSTMENT
 ("THE ABSENCE OF AN OPTIMISTIC PREDICATE ON AN ADJUSTMENT -- the 'make them consistent' edit",
  SERVICE,
  "            $affected = $query->where($column, '>=', $units)->decrement($column, $units);",
  "            $affected = $query->where($column, '=', (int) ($model->{$column} ?? -1))->decrement($column, $units);",
  'an_adjustment_still_applies_when_a_sale_moved_the_figure'),

 ("the overdraw guard, so a write-off of more units than exist drives the column negative",
  SERVICE,
  "            $affected = $query->where($column, '>=', $units)->decrement($column, $units);",
  "            $affected = $query->decrement($column, $units);",
  'removing_more_units_than_are_recorded_is_refused_and_writes_nothing'),

 ("the sign, so 'four were damaged' ADDS four units",
  SERVICE,
  "        if ($signed < 0) {",
  "        if ($signed > 0) {",
  'an_adjustment_removes_units_and_records_the_reason_the_merchant_chose'),

 ("a zero delta accepted, writing a correction row that states no change and no count",
  SERVICE,
  "        if ($model === null || empty($model->id) || $units === 0) {",
  "        if ($model === null || empty($model->id)) {",
  'an_adjustment_of_zero_is_refused'),

 ("the door's own zero-delta guard",
  CONTROLLER,
  "        if (! is_numeric($delta) || (int) $delta === 0) {",
  "        if (! is_numeric($delta)) {",
  'an_adjustment_of_zero_is_refused'),

 # ──────────────────────────────────────────────── THE REASON, AND ITS VOCABULARY
 ("the five reasons widened to the record's WHOLE vocabulary",
  CONTROLLER,
  "        if (! is_string($reason) || ! in_array($reason, StockCorrections::ADJUSTMENT_EVENTS, true)) {",
  "        if (! is_string($reason) || ! in_array($reason, StockCorrections::EVENTS, true)) {",
  'an_event_outside_the_doors_own_five_is_refused'),

 ("the reason check removed entirely, so a merchant names their own event",
  CONTROLLER,
  "        if (! is_string($reason) || ! in_array($reason, StockCorrections::ADJUSTMENT_EVENTS, true)) {\n            return $this->answer(StocktakeOutcomes::NO_REASON);\n        }",
  "        if (! is_string($reason)) {\n            return $this->answer(StocktakeOutcomes::NO_REASON);\n        }",
  'an_event_outside_the_doors_own_five_is_refused'),

 ("the correction's SOURCE, so a merchant's edit files itself as the product form's",
  CONTROLLER,
  "            'source' => StockCorrections::SOURCE_STOCKTAKE,",
  "            'source' => StockCorrections::SOURCE_MERCHANT_FORM,",
  'the_history_screen_shows_the_count_and_the_reason'),

 ("`ADJUSTMENT_EVENTS` widened at its own declaration, which is the narrowing's one home",
  CORRECTIONS,
  "    public const ADJUSTMENT_EVENTS = [",
  "    public const ADJUSTMENT_EVENTS = self::EVENTS;\n\n    public const UNUSED_ADJUSTMENT_EVENTS = [",
  'an_event_outside_the_doors_own_five_is_refused'),

 # ──────────────────────────────────────────────────────── ONE SENTENCE PER FACT
 ("TWO OPPOSITE FACTS COLLAPSED ONTO ONE SENTENCE, which a 302 cannot distinguish",
  OUTCOMES,
  "            self::FOREIGN_PRODUCT => 'That product is not in your store.',",
  "            self::FOREIGN_PRODUCT => 'That product no longer exists.',",
  'a_foreign_product_and_a_missing_product_are_different_sentences'),

 ("`FIGURE_MOVED` reported as a SUCCESS, so a refused count flashes green",
  OUTCOMES,
  "        return in_array($outcome, [self::COUNTED, self::ADJUSTED, self::UNCHANGED], true);",
  "        return in_array($outcome, [self::COUNTED, self::ADJUSTED, self::UNCHANGED, self::FIGURE_MOVED], true);",
  'a_count_against_a_figure_that_has_moved_writes_nothing'),

 ("the refusal flash key, so every refusal is announced as a success",
  CONTROLLER,
  "        return StocktakeOutcomes::isSuccess($outcome)\n            ? redirect()->back()->with('success', $sentence)\n            : redirect()->back()->with('error', $sentence);",
  "        return redirect()->back()->with('success', $sentence);",
  'removing_more_units_than_are_recorded_is_refused_and_writes_nothing'),

 # ──────────────────────────────────────────────────────── THE ROUTES THEMSELVES
 ("the count VERB: `Route::any` on this URI, which REPLACES nothing but accepts a GET write",
  ROUTES,
  "    Route::post('stocktake/count', [StocktakeController::class, 'count'])",
  "    Route::any('stocktake/count', [StocktakeController::class, 'count'])",
  'the_three_routes_are_declared_once_with_the_writes_as_posts'),

 ("the adjust VERB",
  ROUTES,
  "    Route::post('stocktake/adjust', [StocktakeController::class, 'adjust'])",
  "    Route::any('stocktake/adjust', [StocktakeController::class, 'adjust'])",
  'the_three_routes_are_declared_once_with_the_writes_as_posts'),

 # ─────────────────────────────────────────── THE SCREEN, AND THE WAY ONTO IT
 ("the way in from the stock-levels screen, without which the journey has no entrance",
  'resources/views/inventory/index.blade.php',
  "route('stocktake.index')",
  "route('inventory.index')",
  'the_stock_levels_screen_links_to_the_stocktake_screen'),

 ("the hidden `shown` field, which is what makes the count conditional at all",
  LINE_VIEW,
  "name=\"shown\"",
  "name=\"shown_figure\"",
  'a_count_against_a_figure_that_has_moved_writes_nothing'),
]


def run(filt):
    r = subprocess.run(['php', 'artisan', 'test', SCREEN, RECORD, '--filter=' + filt],
                       cwd=ROOT, capture_output=True, text=True)
    return r.returncode, (r.stdout + r.stderr)[-900:]


fails = []
if __name__ == '__main__':
    for name, path, old, new, filt in MUTANTS:
        full = os.path.join(ROOT, path)
        src = io.open(full, encoding='utf-8').read()
        if src.count(old) != 1:
            print('ANCHOR (%d hits) %s' % (src.count(old), name)); fails.append(name); continue
        io.open(full + '.bak', 'w', encoding='utf-8').write(src)
        st = os.stat(full)
        io.open(full, 'w', encoding='utf-8').write(src.replace(old, new))
        # Blade recompiles only when the source is NEWER, and a restore that keeps the old mtime
        # renders the MUTANT (CLAUDE.md section 1, measured). Bump going in, restore and clear coming out.
        os.utime(full, (st.st_atime, st.st_mtime + 2))
        subprocess.run(['php', 'artisan', 'view:clear'], cwd=ROOT, capture_output=True)
        code, out = run(filt)
        shutil.move(full + '.bak', full)
        # `shutil.move` of a file THIS SCRIPT created carries the umask's mode, not the original's --
        # measured on the INV-002 roster, which silently flipped `routes/api.php` from 755 to 644 on
        # every run and left a `mode change` hunk somebody undid by hand three times.
        os.chmod(full, st.st_mode & 0o7777)
        os.utime(full, (st.st_atime, st.st_mtime))
        subprocess.run(['php', 'artisan', 'view:clear'], cwd=ROOT, capture_output=True)
        if code == 0:
            print('SURVIVED  %s  -> %s' % (name, filt)); fails.append(name)
            print(out)
        else:
            print('CAUGHT    %s' % name)

    print()
    print('roster: %d mutations, %d caught, %d survived' % (len(MUTANTS), len(MUTANTS) - len(fails), len(fails)))
    sys.exit(1 if fails else 0)
