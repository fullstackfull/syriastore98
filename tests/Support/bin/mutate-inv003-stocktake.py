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

-------------------------------------------------------------------------------------------------
WHAT THE FIRST RUN FOUND, 2026-12-16 -- recorded because a roster whose findings are deleted once
fixed reads like a formality, and because the most useful ones were defects in THIS SCRIPT
-------------------------------------------------------------------------------------------------

This harness had never run since the worktree it was written in was deleted, so `35 mutations, 23
caught, 12 survived` was the first number anybody had seen -- two of those twelve being
`ANCHOR (0 hits)`, i.e. arms that measured nothing. **Not one of the twelve was a product defect,
and that is the finding rather than a reassurance.**

THE TWELVE, COUNTED HONESTLY -- and the groups OVERLAP, because several arms were wrong in more
than one way at once. Partitioning them into four tidy buckets would have been the neater sentence
and the false one:

  * **2 stale anchors** (`private const WRITE_PERMISSION`, `$this->permits(...)`) -- the mutation
    never applied, so each measured nothing while printing a verdict;
  * **6 arms whose named case could not exercise them**, regardless of whether the anchor resolved;
  * **6 properties guarded in two or three places**, where no single mutation can express the
    property and a surviving arm cannot tell "defended" from "the second copy is dead";
  * **4 genuine holes in the suite**, which are four new cases in `Inv003StocktakeScreenTest`;
  * **1 arm unfaithful to its own name**, which was caught -- for a property two arms down owns.

Arm by arm the overlaps are: the operator limb was BOTH a wrong filter AND three-deep defence in
depth; `mayWrite` was BOTH a stale anchor AND a wrong filter AND a suite hole; the adjustment
predicate was BOTH a wrong filter AND unfaithful AND a suite hole. Twelve arms, nineteen findings.

  * **TWO ANCHORS WERE STALE, BOTH BROKEN BY THE SAME COMMIT.** `cd787c2a1` made
    `StocktakeController::permits()` `public static` and `WRITE_PERMISSION` `public`, so the API
    door could call them rather than hold a copy -- an entirely correct change that silently
    disarmed `private const WRITE_PERMISSION` and `$this->permits(...)`. Re-pointing a TEXT anchor
    at the statement that now exists is not the thing CLAUDE.md forbids; what it forbids is a LINE
    key, which would have rotted again. A string key degrades LOUDLY (`0 hits`, not a wrong hit),
    which is the only reason this was visible in one run.

  * **SIX ARMS NAMED A CASE THAT COULD NOT POSSIBLY EXERCISE THEM**, which is the same class of
    defect as a stale anchor wearing a different costume -- a citation pointing at the wrong thing.
    Five of them: BOTH operator arms named a case driving a MERCHANT; `instanceof User` named a case
    driving `makeStaff()`, which IS a `User`; the agreeing-count premise read named a case whose
    delta is not zero, so the branch it mutates is never entered; and the hidden `shown` field named
    a case that POSTS the field directly and never renders a form. The sixth is the adjustment
    predicate, which has its own entry below. **THIS SCRIPT'S OWN DOCBLOCK HAD ALREADY NAMED ONE OF
    THEM** -- it says `mayWrite` *"cannot be caught by any test that drives a merchant holding a
    Laratrust role"*, and the arm's filter drove exactly that. The prose was right and the filter
    was wrong, and nothing compares the two.

  * **TWO REAL HOLES IN THE SUITE, AND BOTH ARE NOW CASES.** Nothing drove a platform operator who
    HAD chosen a store, so the one principal `isAbleTo()` refuses never reached this screen in any
    test; and nothing drove a count that AGREES with the shown figure against a row a sale had
    moved, which is the only shape where the zero-delta branch's premise read stands between the
    merchant and a green flash over a `9 -> 9` correction row about a row holding 8.

  * **FOUR SURVIVORS WERE DEFENCE IN DEPTH AND ARE NOW DECLARED, WITH A COMBINED ARM EACH.** A
    surviving arm cannot tell *"the property is defended twice"* from *"the second guard is dead
    code"*, and that distinction is the whole question -- one answer means the guard may be deleted
    and the other means it may not. See `DECLARED_SURVIVORS` and the combined arms at the end of the
    roster, which remove every guard of one property at once and must each redden a named case.

  * **ONE ARM WAS UNFAITHFUL TO ITS OWN NAME.** The adjustment-predicate mutation REPLACED the
    overdraw guard instead of adding a predicate beside it, so driven against the whole file it
    reddens the overdraw case and would have printed CAUGHT for a property two arms down already
    owns. It is kept, re-pointed, and a faithful twin added beside it.

  * **AND THE RUNNER LEFT A MUTATION IN `app/`.** The first combined arm makes two edits to one
    file; a loop that backed each edit up separately wrote the second `.bak` from the already-
    mutated source, restored the half-mutant and then raised `FileNotFoundError`, leaving
    `if (false)` in an authorization gate with no `.bak` naming it. Found by RUNNING the roster, not
    by reading it. `plan()` now reads and writes each file once per arm and the restore is in a
    `finally`.

-------------------------------------------------------------------------------------------------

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
# NOT A DOOR OF THIS SCREEN, AND ON THE ROSTER FOR ONE REASON: it holds the THIRD copy of the
# operator limb. `MerchantPermissions::names()` answers `WILDCARD` for a platform operator before it
# reads a single role, so the gate's own operator limb and its tenant-owner limb can BOTH be deleted
# and an operator is still admitted. Only the combined arm at the end of this roster can see that,
# and it has to reach into this file to do it.
PERMISSIONS = 'app/Services/MerchantPermissions.php'
CORRECTIONS = 'app/Services/StockCorrections.php'
OUTCOMES = 'app/Support/Commerce/StocktakeOutcomes.php'
VIEW = 'resources/views/stocktake/index.blade.php'
LINE_VIEW = 'resources/views/stocktake/partials/line.blade.php'
ROUTES = 'routes/web.php'

MUTANTS = [
 # ──────────────────────────────────────────────────────────────── WHO MAY WRITE
 ("the write permission degraded to the read one",
  CONTROLLER,
  "    public const WRITE_PERMISSION = 'Edit Products';",
  "    public const WRITE_PERMISSION = 'Manage Products';",
  'the_read_permission_alone_cannot_count_or_adjust'),

 ("the permission limb itself, so any signed-in staff member writes",
  CONTROLLER,
  "        return MerchantPermissions::allows($user, $permission, $storeId);",
  "        return true;",
  'a_merchant_without_the_read_permission_is_refused'),

 # A DECLARED SURVIVOR since 2026-12-16, and the combined arm at the end of this roster is what
 # proves the property instead. Re-pointed at the operator case that now exists, because the arm's
 # old filter drove a MERCHANT and so could never have exercised an operator limb at all.
 ("the operator limb, which `isAbleTo()` alone refuses",
  CONTROLLER,
  "        if (UserPolicy::isOperator($user)) {\n            return true;\n        }",
  "        if (false) {\n            return true;\n        }",
  'an_operator_who_has_chosen_a_store_is_served_its_lines_and_the_write_forms'),

 ("the operator falling through to no store rather than to the literal store 1",
  CONTROLLER,
  "        if ($storeId <= 0) {\n            return redirect()->route('dashboard')->with('error', __('No store is selected.'));\n        }",
  "        if (false) {\n            return redirect()->route('dashboard')->with('error', __('No store is selected.'));\n        }",
  'an_operator_who_has_chosen_no_store_is_refused_rather_than_served_store_one'),

 # RE-POINTED 2026-12-16. The old filter drove `makeStaff()`, which IS a `User`, so the limb was
 # never exercised and the arm survived against all 55 cases of both files. The shopper case it now
 # names reaches the handler with a signed-in principal and NO `web` user, which is the state this
 # limb exists for -- and the mutant's answer there is an HTTP 500, not a refusal: `permits()` is
 # typed `User $user` and `null` is a TypeError.
 ("the principal being a `User` at all -- a shopper's session is not a Laratrust subject",
  CONTROLLER,
  "        if (! $user instanceof User) {",
  "        if (false) {",
  'a_shoppers_session_is_refused_at_every_door_rather_than_asked_what_it_may_do'),

 # TWO REPAIRS, 2026-12-16, and the second was only visible because of the first. (a) THE ANCHOR WAS
 # STALE: `$this->permits(...)` became `self::permits(...)` in `cd787c2a1`, when the method was made
 # `public static` so the admin-API door could call it instead of holding a copy -- so this arm
 # printed `ANCHOR (0 hits)` and measured nothing. (b) Once it applied it SURVIVED, because its
 # filter drove a merchant holding a real Laratrust role, for whom `isAbleTo()` answers the same
 # `true` that `permits()` does. The operator is the principal the two disagree about.
 ("`mayWrite` answered by `isAbleTo()` alone, i.e. what `@permission` would have done",
  CONTROLLER,
  "            'mayWrite' => self::permits($user, $resolved, self::WRITE_PERMISSION),",
  "            'mayWrite' => $user->isAbleTo(self::WRITE_PERMISSION),",
  'an_operator_who_has_chosen_a_store_is_served_its_lines_and_the_write_forms'),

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

 # RE-POINTED 2026-12-16 AT A CASE THAT DID NOT EXIST. The old filter counted 7 against a shown 9,
 # so the delta was not zero and this branch was never entered; the agreeing case counted 5 against
 # a row still holding 5, where the read answers `true` anyway. Neither could see it, and nor could
 # the other 53 cases. The new case counts 9 against a shown 9 on a row a sale has moved to 8 --
 # the one shape where the premise read is the only thing standing between the merchant and a GREEN
 # flash over a `9 -> 9` correction row about a row holding 8.
 ("the agreeing-count premise read, so `UNCHANGED` is published without checking",
  SERVICE,
  "            $stillThere = $class::query()\n                ->whereKey($model->id)\n                ->where($column, $expectedUnits)\n                ->exists();",
  "            $stillThere = true;",
  'a_count_that_agrees_with_a_figure_that_has_since_moved_is_not_reported_unchanged'),

 # DECLARED SURVIVORS, BOTH HALVES OF A PAIR: this arm and `the door's own \`< 0\` guard` below break
 # the SAME property in two different files, and either one alone leaves the other refusing. The
 # combined arm at the end of the roster removes both at once and must be caught.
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

 # A DECLARED SURVIVOR, and the reason is the optimistic predicate rather than a missing assertion:
 # see DECLARED_SURVIVORS. The combined arm at the end of the roster removes the predicate too.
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
 # RE-POINTED 2026-12-16, AND THE TWO ARMS HERE NAME THE SAME CASE ON PURPOSE.
 #
 # This arm survived against its old filter and it was never going to do anything else: the case it
 # named moves the figure BEFORE the request, and `line()` reloads the product on every request, so
 # by the time the service reads `$model->product_stock` it already holds the post-sale figure and
 # the mutant's predicate matches. It is also UNFAITHFUL to its own name -- it REPLACES the overdraw
 # guard rather than adding a predicate beside it, so when the whole file is driven the first case
 # to redden is `removing_more_units_than_are_recorded`, on the figure being driven to -2. That is
 # `the overdraw guard`'s property, which has its own arm two entries down, so the arm would have
 # printed CAUGHT for a reason that is not the one it states.
 #
 # Both are kept and both name the case that observes the CONDITIONALITY: this one is the edit
 # somebody would really write, and the one below isolates the predicate from the overdraw guard so
 # that a reader can see which of the two is doing the work. An arm that is caught for the wrong
 # reason is this project's "green for the wrong reason" arriving inside a mutation roster.
 ("THE ABSENCE OF AN OPTIMISTIC PREDICATE ON AN ADJUSTMENT -- the 'make them consistent' edit",
  SERVICE,
  "            $affected = $query->where($column, '>=', $units)->decrement($column, $units);",
  "            $affected = $query->where($column, '=', (int) ($model->{$column} ?? -1))->decrement($column, $units);",
  'an_adjustment_applies_against_the_row_even_when_the_loaded_model_is_stale'),

 # THE FAITHFUL FORM OF THE ARM ABOVE: the predicate is ADDED and the overdraw guard is KEPT, so
 # every refusal case still refuses and the ONLY thing that changes is whether a write-off survives
 # a figure that moved under the loaded model. Nothing could observe that over HTTP -- `line()`
 # reloads the product on every request, so by the time the service reads `$model->product_stock` it
 # already holds the post-sale figure and the added predicate would match. The window the absence
 # protects opens INSIDE one request, so the case this names drives the service directly and asserts
 # the staleness as its premise.
 ("THE SAME, FAITHFULLY: the predicate added BESIDE the overdraw guard rather than over it",
  SERVICE,
  "            $affected = $query->where($column, '>=', $units)->decrement($column, $units);",
  "            $affected = $query->where($column, '>=', $units)->where($column, '=', (int) ($model->{$column} ?? -1))->decrement($column, $units);",
  'an_adjustment_applies_against_the_row_even_when_the_loaded_model_is_stale'),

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

 # DECLARED SURVIVORS, THE SECOND PAIR: this arm and `the door's own zero-delta guard` below break
 # the same property in two files and defend each other. Combined arm at the end of the roster.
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

 # RE-POINTED 2026-12-16. The old filter POSTS `shown` directly and never renders a form, so a
 # renamed field in the markup was invisible to it -- the arm survived while the case it named
 # passed on a request the screen could no longer produce. The screen case asserts the markup, and
 # `name="shown_figure"` does not contain `name="shown"`, so the rename reddens it.
 ("the hidden `shown` field, which is what makes the count conditional at all",
  LINE_VIEW,
  "name=\"shown\"",
  "name=\"shown_figure\"",
  'a_permitted_merchant_sees_their_own_lines_and_not_another_stores'),

 # ═══════════════════════════════════════════════════ COMBINED ARMS: IS IT DEFENDED, OR REDUNDANT?
 #
 # ADDED 2026-12-16, after six arms above survived against all 55 cases of this file and its sibling
 # for the same reason: the property each breaks is guarded in TWO OR THREE places, so no single
 # mutation can expose it and the suite is not at fault. A surviving arm cannot tell "defended" from
 # "the second copy is dead code" -- both print SURVIVED -- and that distinction is the whole
 # question, because one of those answers means the guard may be deleted and the other means it may
 # not. These arms answer it: every guard of one property is removed at once, and each must redden a
 # named case. The single arms STAY, declared below with the reason, so that a future change which
 # makes one of them observable on its own shows up as a survivor that is no longer equivalent.
 ("COMBINED: all three operator limbs, so the platform operator holds nothing anywhere",
  [(CONTROLLER,
    "        if (UserPolicy::isOperator($user)) {\n            return true;\n        }",
    "        if (false) {\n            return true;\n        }"),
   (CONTROLLER,
    "        if ((int) $user->creatorId() === (int) $user->id) {\n            return true;\n        }",
    "        if (false) {\n            return true;\n        }"),
   (PERMISSIONS,
    "        if (UserPolicy::isOperator($user)) {\n            return [self::WILDCARD];\n        }",
    "        if (false) {\n            return [self::WILDCARD];\n        }")],
  'an_operator_who_has_chosen_a_store_is_served_its_lines_and_the_write_forms'),

 ("COMBINED: both negative-count guards, the service's and the door's",
  [(SERVICE,
    "        return $units >= 0 ? $units : null;",
    "        return $units;"),
   (CONTROLLER,
    "        if (! is_numeric($counted) || (int) $counted < 0 || ! is_numeric($shown)) {",
    "        if (! is_numeric($counted) || ! is_numeric($shown)) {")],
  'a_count_of_zero_is_accepted_and_a_negative_count_is_refused'),

 ("COMBINED: both zero-delta guards, the service's and the door's",
  [(SERVICE,
    "        if ($model === null || empty($model->id) || $units === 0) {",
    "        if ($model === null || empty($model->id)) {"),
   (CONTROLLER,
    "        if (! is_numeric($delta) || (int) $delta === 0) {",
    "        if (! is_numeric($delta)) {")],
  'an_adjustment_of_zero_is_refused'),

 # THE PAIR HERE IS NOT TWO COPIES OF ONE GUARD: it is a guard and the statement that depends on it.
 # `currentFigure()` reads the row because the row is the authority, and the optimistic predicate is
 # what makes that reading provably equal to the form's `shown` wherever a correction row is
 # written. Remove the predicate and the two readings diverge at once -- which is the state in which
 # taking `before` from the form writes a figure nobody ever held.
 ("COMBINED: the optimistic predicate AND `before` taken from the form",
  [(SERVICE,
    "        $query = $class::query()->whereKey($model->id)->where($column, $expectedUnits);",
    "        $query = $class::query()->whereKey($model->id);"),
   (CONTROLLER,
    "        $before = $this->currentFigure($model);\n\n        $result = app(ProductStockService::class)->applyCountedStock($model, (int) $counted, (int) $shown);",
    "        $before = (int) $shown;\n\n        $result = app(ProductStockService::class)->applyCountedStock($model, (int) $counted, (int) $shown);")],
  'a_count_against_a_figure_that_has_moved_writes_nothing'),
]


# ═════════════════════════════════════════════════════════════════════════════ DECLARED SURVIVORS
#
# Each one MEASURED on 2026-12-16 by driving its mutation against EVERY case in `SCREEN` and
# `RECORD` -- not just its own filter, and not argued from the code -- and each left in the roster so
# that a future change which makes it reachable on its own shows up as a survivor that is no longer
# declared. (That run was 55 cases; this repair then added four to `SCREEN`. The figure is given
# once, here, rather than repeated in the entries below: CLAUDE.md's rule is that a duplicated
# figure is only safe if something checks it, and nothing checks this one.) Keyed on the arm's name;
# an arm whose ANCHOR is missing is reported separately and can never be excused this way, because a
# mutation that never applied has measured nothing at all.
DECLARED_SURVIVORS = {
    'the operator limb, which `isAbleTo()` alone refuses':
        'DEFENCE IN DEPTH, THREE DEEP. A platform operator is admitted by '
        '`UserPolicy::isOperator()` in `StocktakeController::permits()`, AND by that method\'s '
        'tenant-owner limb (`User::creatorId()` returns `$this->id` for type `super admin`, so the '
        'operator is the root of their own tenant), AND by `MerchantPermissions::names()`, which '
        'answers `WILDCARD` for an operator before it reads a role. So no single limb can be '
        'observed. The combined arm removes all three and reddens the operator case. '
        '**AND THE FIRST DRAFT OF THIS ENTRY GOT THE REASON THE LIMB STAYS FIRST WRONG**, which is '
        'worth keeping rather than quietly fixing: it said the limb is "the only one of the three '
        'that does not depend on a column a merchant can change about themselves". All three read '
        '`users.type` -- `creatorId()` tests it directly and `names()` asks `isOperator()`, which '
        'reads it -- so that was false, and false in the reassuring direction, in a note whose '
        'whole job is to say why a guard may not be deleted. THE REAL REASON: it is the only one of '
        'the three that states the rule AT THIS GATE. The other two admit an operator '
        'INCIDENTALLY, one through a method whose job is to name a tenant root and one inside a '
        'different class\'s permission list, and either could be narrowed by a change that has '
        'nothing to do with this door.',

    'a negative count accepted, driving the recorded figure below zero':
        'DEFENCE IN DEPTH. The same property is refused by '
        '`ProductStockService::normaliseCount()` (`$units >= 0 ? $units : null`) and by '
        '`StocktakeController::count()`\'s own `(int) $counted < 0` test, so removing either leaves '
        'the other answering. Both are wanted: the door states the rule where the merchant\'s input '
        'arrives, and the service states it for the API door and any in-process caller that never '
        'passes through the door at all. The combined arm removes both.',

    'the door\'s own `< 0` guard on the posted count':
        'DEFENCE IN DEPTH -- the other half of the pair above, and declared for the same reason. '
        'See `a negative count accepted, driving the recorded figure below zero`.',

    'a zero delta accepted, writing a correction row that states no change and no count':
        'DEFENCE IN DEPTH. `ProductStockService::adjustStock()`\'s `$units === 0` arm and '
        '`StocktakeController::adjust()`\'s `(int) $delta === 0` test refuse the same request, and '
        'the controller maps the service\'s `SKIPPED` onto the SAME sentence the door\'s own guard '
        'produces -- so the two are indistinguishable from outside even in the refusal text. The '
        'combined arm removes both, and `an_adjustment_of_zero_is_refused` now also asserts that no '
        'correction row was written, which is where the harm of a zero delta actually lands.',

    'the door\'s own zero-delta guard':
        'DEFENCE IN DEPTH -- the other half of the pair above. See `a zero delta accepted, writing '
        'a correction row that states no change and no count`.',

    '`before` taken from the FORM rather than the row, so the history states a figure nobody held':
        'EQUIVALENT WHILE THE OPTIMISTIC PREDICATE STANDS, measured rather than reasoned: driven '
        'against every case in both files, nothing red. '
        '`ProductStockService::applyCountedStock()` writes only `where($column, $expectedUnits)`, '
        'and its zero-delta arm publishes `UNCHANGED` only when a read confirms the same equality '
        '-- so at EVERY point where `StocktakeController::record()` runs on the count path, the '
        'column provably still holds `shown`, and the two readings of `before` cannot differ. '
        '`currentFigure()` stays because it is the statement that the ROW is the authority, and it '
        'becomes load-bearing the instant that predicate is relaxed; the combined arm relaxes it '
        'and is caught. THIS IS NOT A CLAIM THAT THE TWO ARE INTERCHANGEABLE: it is a claim about '
        'one door under one predicate, and if `applyCountedStock()` ever writes unconditionally '
        'this entry must go red.',
}


def run(filt):
    r = subprocess.run(['php', 'artisan', 'test', SCREEN, RECORD, '--filter=' + filt],
                       cwd=ROOT, capture_output=True, text=True)
    return r.returncode, (r.stdout + r.stderr)[-900:]


def edits_of(mutant):
    """One arm's edits, as a list, whatever shape it was written in.

    A FIVE-TUPLE IS ONE EDIT AND A THREE-TUPLE IS SEVERAL, and both are kept rather than the roster
    being normalised onto the wider shape: thirty-five arms that already measure something are
    thirty-five chances to mistype an anchor while reformatting them, and an arm whose anchor is
    wrong measures nothing while printing a verdict. The combined arms below -- the ones that prove
    a pair of guards is DEFENDED rather than that one of them is redundant -- are the only reason a
    second shape exists.
    """
    if len(mutant) == 5:
        name, path, old, new, filt = mutant

        return name, [(path, old, new)], filt

    name, edits, filt = mutant

    return name, list(edits), filt


def plan(edits):
    """What each file should hold while this arm runs, or the anchors that do not resolve.

    **GROUPED BY FILE, AND THE FIRST VERSION OF THIS FUNCTION WAS NOT -- WHICH LEFT A MUTATION IN
    THE WORKING TREE.** The combined operator arm makes TWO edits to `StocktakeController.php`, and
    a loop that backed each edit up separately wrote the second `.bak` from the ALREADY-MUTATED
    source and then tried to restore the same path twice: the first restore put the half-mutant
    back, the second raised `FileNotFoundError`, and `app/` was left with `if (false)` in a gate
    with no `.bak` naming it. Found by running the roster, not by reading it. One read and one write
    per file per arm is the only shape that cannot do that.

    Anchors are checked by applying the edits to an in-memory copy IN ORDER, so two edits that
    overlap -- the second's anchor destroyed by the first -- are reported as a bad anchor rather
    than silently applying one of them.

    @return tuple[dict[str, tuple[str, str]], list[tuple[str, int]]]
    """
    by_file = {}

    for path, old, new in edits:
        by_file.setdefault(path, []).append((old, new))

    planned, problems = {}, []

    for path, pairs in by_file.items():
        original = io.open(os.path.join(ROOT, path), encoding='utf-8').read()
        src = original

        for old, new in pairs:
            hits = src.count(old)

            if hits != 1:
                problems.append((path, hits))
                break

            src = src.replace(old, new)
        else:
            planned[path] = (original, src)

    return planned, problems


caught, survived, anchors = [], [], []
if __name__ == '__main__':
    for mutant in MUTANTS:
        name, edits, filt = edits_of(mutant)
        planned, problems = plan(edits)

        if problems:
            print('ANCHOR (%s) %s'
                  % (', '.join('%s: %d hits' % (path, hits) for path, hits in problems), name))
            anchors.append(name)
            continue

        saved = []

        try:
            for path, (original, mutated) in planned.items():
                full = os.path.join(ROOT, path)
                st = os.stat(full)
                # A `.bak` BESIDE THE FILE, so a hard kill mid-run leaves a recoverable copy named
                # after what it is. It is no longer what the restore reads -- see below.
                io.open(full + '.bak', 'w', encoding='utf-8').write(original)
                saved.append((full, st, original))
                io.open(full, 'w', encoding='utf-8').write(mutated)
                # Blade recompiles only when the source is NEWER, and a restore that keeps the old mtime
                # renders the MUTANT (CLAUDE.md section 1, measured). Bump going in, restore and clear coming out.
                os.utime(full, (st.st_atime, st.st_mtime + 2))

            subprocess.run(['php', 'artisan', 'view:clear'], cwd=ROOT, capture_output=True)
            code, out = run(filt)
        finally:
            # IN A `finally`, AND THE ORIGINAL IS WRITTEN BACK RATHER THAN MOVED. `shutil.move` of
            # the `.bak` this script creates carries the UMASK's mode, not the original's -- measured
            # on the INV-002 roster, which silently flipped `routes/api.php` from 755 to 644 on every
            # run and left a `mode change` hunk somebody undid by hand three times. Writing in place
            # keeps the inode and therefore the mode, so that hazard is gone rather than compensated
            # for; the `chmod` below stays as a belt on top of it. An exception anywhere above now
            # restores instead of abandoning a mutated tree.
            for full, st, original in saved:
                io.open(full, 'w', encoding='utf-8').write(original)

                if os.path.exists(full + '.bak'):
                    os.remove(full + '.bak')

                os.chmod(full, st.st_mode & 0o7777)
                os.utime(full, (st.st_atime, st.st_mtime))

            subprocess.run(['php', 'artisan', 'view:clear'], cwd=ROOT, capture_output=True)

        if code == 0:
            print('SURVIVED  %s  -> %s' % (name, filt)); survived.append(name)
            print(out)
        else:
            print('CAUGHT    %s' % name)
            caught.append(name)

    undeclared = [m for m in survived if m not in DECLARED_SURVIVORS]

    print()
    print('roster: %d mutations, %d caught, %d survived' % (len(MUTANTS), len(caught), len(survived)))

    for m in survived:
        if m in DECLARED_SURVIVORS:
            print('  DECLARED SURVIVOR:', m)
            print('      ', DECLARED_SURVIVORS[m])
        else:
            print('  UNDECLARED SURVIVOR (a hole in the suite):', m)

    for m in anchors:
        # NEVER EXCUSABLE, AND DELIBERATELY NOT KEYED THE SAME WAY AS A SURVIVOR. A declared
        # survivor is a measured statement about code that EXISTS; a missing anchor means the
        # mutation never applied, so the arm measured nothing at all and no declaration can make
        # that acceptable. Keying both on the arm's name would let one silence the other.
        print('  DEAD ARM (the mutation never applied, so it measured nothing):', m)

    sys.exit(1 if undeclared or anchors else 0)
