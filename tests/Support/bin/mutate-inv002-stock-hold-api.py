#!/usr/bin/env python3
"""INV-002 admin-API read door: each rule is broken once and must redden a named case.

The failure mode this door has is specific, and it is the reason a green first run says little.
`available` CLAMPS at zero, so the figure that explains a clamped reading -- `over_committed` --
is the one whose absence is invisible: a payload missing it still looks like a correct payload of
eight figures, and a client renders "0 free" exactly as it would for a store with nothing promised.
Every other rule here is a tenancy predicate whose removal leaves the response SHAPE untouched.

So the roster breaks:

  * the permission, and the operator limb that has to come before it;
  * the ownership query the store id is checked against -- the whole of property 3;
  * `merchantTenantRoot()` degraded to `creatorId()`, which is `P1-SEC-66`;
  * the product's store comparison, and the two refusals being different sentences;
  * `over_committed` and its sentence, i.e. property 1 in both directions;
  * `available` quietly replaced by `recorded`, which is the shape a door grows when somebody
    "fixes" a figure a merchant complained about;
  * the per-line de-duplication, without which the two aggregates double-count;
  * the engine call that carries the two agreement checks;
  * the one holder vocabulary, on both sides of it;
  * the locale precedence, in both directions;
  * the scalar guard that keeps a hostile parameter shape from being a 500;
  * the route's own middleware.

WHAT THIS ROSTER FOUND ON ITS FIRST RUN, 2026-12-06 -- recorded because a roster whose findings
are deleted once fixed reads like a formality, and because three of these six were defects in the
INSTRUMENTS rather than in the code:

  * **TWO TENANCY MUTANTS SURVIVED BECAUSE THE FIXTURE WAS WRONG, NOT BECAUSE THE CODE WAS RIGHT.**
    `a_principal_rooted_at_the_platform_resolves_no_store` gave its rootless user `created_by => 1`,
    which under `RefreshDatabase` is the DECOY MERCHANT -- a type-`admin` row -- so
    `merchantTenantRoot()` resolved normally and the case passed by naming a store that tenant did
    not own. Degrading `merchantTenantRoot()` to `creatorId()` survived, and so did deleting the
    fail-closed `whereRaw('1 = 0')` limb. The fixture now roots the user at a NON-ADMIN owner of a
    real store and asserts both predicates disagree before it drives the door.
  * **`reserved_agrees` / `held_agrees` DEFAULTED TO `true`.** Bypassing
    `InventoryFigures::forLine()` for a direct engine call -- the obvious "optimisation", since the
    engine returns the nine figures without the two checks -- published `true` for both having
    checked nothing. A check that reports success when it did not run is worse than no check. The
    default is `false` now: "we did not verify" is not "they agree".
  * **THE LOCALE FALLBACK WAS A SECOND READER OF `users.language`.** Removing the merchant's own
    language from the candidate loop survived, because `OrderStatusContract::localeForRequest()` at
    the end of the method read the same column. The fallback is `app()->getLocale()` now, so the
    principal's language has one source.
  * **TWO MUTANTS WERE EQUIVALENT** -- the de-duplication guard (the collection is keyed, so the
    guard saves a call and nothing else) and the locale regex (`is_file()` refuses the traversal
    regardless). Both are re-pointed at the property that IS observable, with the reasoning kept.

THE PLACE DOOR'S OWN RUN (2026-12-06) FOUND FIVE THINGS, AND THREE OF THEM WERE IN THIS SCRIPT:

  * **FOUR RELEASE-DOOR ANCHORS WERE STALE AND THE ROSTER SAID SO.** They quoted
    `__('That reservation is not in your store.')`, a sentence REMOVED when the release door was
    made to read the one refusal vocabulary. So a commit that fixed a real duplicate silently
    disarmed four arms -- the removal half of CLAUDE.md's line-keyed hazard, arriving at a STRING
    key rather than a line key, which is the form nobody expects. They are re-pointed at
    `StockHolds::refusalPhrase(...)`. A string key degrades more loudly than a line key (0 hits,
    not a wrong hit), which is the only reason this was caught in one run.
  * **ONE ANCHOR BECAME AMBIGUOUS RATHER THAN ABSENT (2 hits).** The place door's figure block is
    character-identical to the release door's, so one arm would have mutated whichever came first.
    Anchored on the preceding comment, which differs. A roster that counted hits only as "found"
    would have mutated the wrong door and still printed CAUGHT.
  * **THIS SCRIPT WAS FLIPPING A FILE'S MODE ON EVERY RUN.** `shutil.move` of the `.bak` this
    script creates carries the UMASK's 644, so `routes/api.php` (755 in the index) came back as a
    `mode change` hunk in the working tree -- three times by hand before anyone looked at why. The
    mtime was already restored for the Blade compiler's sake; the mode was not. Now both are.

  * **TWO MUTANTS SURVIVED FOR A REASON WORTH KEEPING: A FRAMEWORK DEFAULT AND A DUPLICATED GUARD.**
    (a) The handler's `trim()` on `holder_id` is unreachable over HTTP --
    `Illuminate\\Foundation\\Http\\Middleware\\TrimStrings` is item 5 of the GLOBAL stack, measured --
    so the case that claimed to test it was passing for the wrong reason and now states that as its
    premise. The arm is withdrawn, the code kept (`liveHold()` does not trim, so an in-process
    caller still needs it), and the test asserts the framework default it depends on, so a
    `trimStrings(except: ...)` for this path turns the case red instead of silent.
    (b) The door's `is_string` on `note` was an exact copy of `StockHolds::note()`'s first line, so
    neither copy could be observed alone. The duplicate is removed and the arm re-pointed at the
    one owner. **A duplicated guard cannot announce itself any other way: both copies must be wrong
    before a test can fail, which is precisely what a surviving mutant reports.**
  * A third survivor was a REAL GAP, not an equivalence: the `is_scalar` guard on `expires_at`
    changes which SENTENCE a merchant gets (*"say when the reservation ends"* rather than the
    malformed catch-all) and nothing asserted the sentence. It does now.

Every arm is KEPT. A mutation that has been fixed once is the arm most worth keeping, because it is
the one a future change is most likely to reintroduce.

WHAT IS DELIBERATELY NOT HERE, because it cannot be mutated into a red test in this suite and
saying so is better than a roster that looks complete:

  * `names()`'s `store_id` predicate. The ids it resolves come from this store's own hold rows, so
    removing the predicate selects the same rows: it is defence in depth and no observable
    behaviour changes. It stays because the next caller may pass ids from elsewhere.
  * `StockHolds::available()` behind `ledger_installed`. The migration runs in this suite, so the
    answer is always true here; the honest instrument for the other half is the absent-table state,
    which `StockHoldLedgerTest` covers at the service.
  * the variant read's `store_id`. The parent product's store comparison refuses before it runs,
    which is the "stronger parent confinement" shape this lane has flagged before -- a predicate
    kept for the next caller, not for this path.
"""
import io, os, subprocess, sys, shutil

# `bin` -> `Support` -> `tests` -> the repository root. THIS LINE USED TO BE THE ABSOLUTE
# PATH OF A WORKTREE THAT NO LONGER EXISTS (/home/user/wt/b-inv003), which made this harness
# unrunnable anywhere -- a dead instrument of the class CLAUDE.md section 3 records for the
# MySQL roster, where four harnesses printed a skip against a running server and a reader
# concluded the container had none. Repaired 2026-12-16; no assertion changed.
ROOT = os.path.abspath(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', '..'))

DOOR = 'tests/Feature/Commerce/Inv002StockHoldApiDoorTest.php'

# THE WRITE DOOR'S CASES LIVE IN A SECOND FILE AND BOTH ARE DRIVEN FOR EVERY MUTANT.
# A per-mutant target file was the obvious alternative and was rejected: it would have meant
# re-pointing all 27 existing tuples, and a filter that matches nothing makes PHPUnit exit
# NON-ZERO, which this runner reads as CAUGHT -- a mutant that silently proves nothing.
# Running both files with one filter cannot do that: every filter below names a method that
# exists in exactly one of them.
RELEASE = 'tests/Feature/Commerce/Inv002StockHoldReleaseDoorTest.php'

# THE PLACE DOOR IS A THIRD FILE AND ALL THREE ARE DRIVEN FOR EVERY MUTANT.
# The note above still holds, with one thing added to it: three of the place door's method names
# are deliberately the SAME as the read door's (`a_driver_token_passes_custom_auth...`,
# `a_merchant_without_the_permission_is_refused_without_a_401`,
# `a_foreign_product_and_a_missing_product_are_different_sentences`), because they state the same
# property of a different door. A filter naming one of those now runs BOTH, which is what we want:
# a shared helper mutated on behalf of one door must be caught wherever it is relied on, and a
# filter that matched nothing would exit non-zero and be misread as CAUGHT.
PLACE = 'tests/Feature/Commerce/Inv002StockHoldPlaceDoorTest.php'

CONTROLLER = 'app/Http/Controllers/Api/StockHoldApiController.php'

# THE LOCALE BODY LIVES SOMEWHERE ELSE NOW, AND THIS HARNESS REPORTED IT RATHER THAN HIDING IT.
#
# `StockHoldApiController::locale()` delegated its body to `AdminApiStore::locale()` on 2026-12-15,
# when the warehouse WRITE doors became its second consumer -- a move, deliberately not a copy. The
# four locale mutations below still named CONTROLLER, so on 2026-12-16 the first run of this
# harness after its root was repaired printed `ANCHOR (0 hits)` four times and scored them as
# SURVIVED. That is the instrument working: a mutation whose anchor is gone measures nothing, and
# calling it a survivor is the honest reading. The behaviour itself never went away -- the body in
# `AdminApiStore` is byte-identical to what these anchors expect.
#
# Re-pointing a TEXT anchor at the file that now holds the text is not the thing CLAUDE.md section 3
# forbids. What it forbids is re-pointing a LINE NUMBER, which keeps a key that will rot again; a
# text anchor naming a method's own statement is the stable form, and it is why the staleness here
# was a one-line fix rather than a hunt.
LOCALE_HOST = 'app/Support/Api/AdminApiStore.php'
PAYLOAD = 'app/Support/Api/StockHoldPayload.php'
HOLDS = 'app/Services/StockHolds.php'
VIEW = 'resources/views/stock_hold/index.blade.php'
ROUTES = 'routes/api.php'

MUTANTS = [
 # ───────────────────────────────────────────────────────────── WHO MAY OPEN IT
 ("the permission itself",
  CONTROLLER,
  "        return (bool) $merchant->isAbleTo('Manage Products');",
  "        return true;",
  'a_merchant_without_the_permission_is_refused_without_a_401'),

 ("the operator limb, which `isAbleTo()` alone refuses",
  CONTROLLER,
  "    private function mayRead(User $merchant): bool\n    {\n        if (strtolower(trim((string) $merchant->type)) === 'super admin') {\n            return true;\n        }",
  "    private function mayRead(User $merchant): bool\n    {\n        if (false) {\n            return true;\n        }",
  'the_platform_operator_reads_a_store_they_name'),

 ("the principal being a `User` at all -- a driver's token passes `custom.auth`",
  CONTROLLER,
  "        $user = auth('web')->user();\n\n        return $user instanceof User ? $user : null;",
  "        $user = auth('web')->user() ?: auth('deliveryboy')->user();\n\n        return $user instanceof User ? $user : auth('deliveryboy')->user();",
  'a_driver_token_passes_custom_auth_and_is_still_refused'),

 # ──────────────────────────────── PROPERTY 3: THE STORE COMES FROM THE PRINCIPAL
 ("the ownership query the `store_id` is checked against -- the whole of property 3",
  CONTROLLER,
  "            $row = $owned()->where('id', $asked)->first(['id']);\n\n            return $row === null ? null : (int) $row->id;",
  "            $row = DB::table('stores')->where('id', $asked)->first(['id']);\n\n            return $row === null ? null : (int) $row->id;",
  'another_tenants_store_id_resolves_nothing'),

 ("`merchantTenantRoot()` degraded to `creatorId()` -- `P1-SEC-66`",
  CONTROLLER,
  "        $root = $operator ? null : UserPolicy::merchantTenantRoot($merchant);",
  "        $root = $operator ? null : $merchant->creatorId();",
  'a_principal_rooted_at_the_platform_resolves_no_store'),

 ("the fail-closed limb for a principal with no merchant tenant root",
  CONTROLLER,
  "                return $query->whereRaw('1 = 0');",
  "                return $query;",
  'a_principal_rooted_at_the_platform_resolves_no_store'),

 ("the `created_by` predicate itself -- the closure's whole tenancy control",
  CONTROLLER,
  "            return $query->where('created_by', $root);",
  "            return $query;",
  'another_tenants_store_id_resolves_nothing'),

 ("the operator falling through to no store rather than to `current_store`",
  CONTROLLER,
  "        if ($operator) {\n            return null;\n        }",
  "        if (false) {\n            return null;\n        }",
  'an_operator_who_names_no_store_is_refused_rather_than_served_store_one'),

 ("the product's store comparison",
  CONTROLLER,
  "            if ((int) $row->store_id !== $storeId) {",
  "            if (false) {",
  'a_foreign_product_and_a_missing_product_are_different_sentences'),

 ("the two product refusals being DIFFERENT sentences, which is what a 200 cannot say",
  CONTROLLER,
  "                return $this->error([], __('That product belongs to another store.'));",
  "                return $this->error([], __('Product not found.'));",
  'a_foreign_product_and_a_missing_product_are_different_sentences'),

 ("the variant read's `product_id`, without which another product's figures print here",
  CONTROLLER,
  "        $variants = DB::table('product_variants')\n            ->where('store_id', $storeId)\n            ->where('product_id', $productId)",
  "        $variants = DB::table('product_variants')\n            ->where('store_id', $storeId)",
  'a_named_products_variants_each_get_their_own_line'),

 # ─────────────────────── PROPERTY 1: THE CLAMP IS SILENT, SO THE MAGNITUDE SHIPS
 ("`over_committed` leaving the payload -- the figure whose absence is invisible",
  PAYLOAD,
  "            'over_committed' => $over,",
  "            'over_committed_internal' => $over,",
  'a_clamped_available_still_reports_how_far_past_the_shelf_the_promises_go'),

 ("the sentence the clamp cannot say",
  PAYLOAD,
  "            'over_committed_sentence' => $over > 0",
  "            'over_committed_sentence' => $over > 99",
  'a_clamped_available_still_reports_how_far_past_the_shelf_the_promises_go'),

 ("the NULL sentence on a line that is not over-committed",
  PAYLOAD,
  "                : null,\n        ];\n    }\n\n    /**\n     * ONE LIVE HOLD",
  "                : '',\n        ];\n    }\n\n    /**\n     * ONE LIVE HOLD",
  'a_line_that_is_not_over_committed_still_carries_the_keys'),

 ("`available` quietly replaced by `recorded` -- the shape a door grows when somebody 'fixes' it",
  PAYLOAD,
  "            'available' => (int) ($figures['available'] ?? 0),",
  "            'available' => (int) ($figures['recorded'] ?? 0),",
  'a_clamped_available_still_reports_how_far_past_the_shelf_the_promises_go'),

 # THE FIRST SPELLING OF THIS MUTANT WAS EQUIVALENT AND IS WORTH RECORDING. Removing
 # `isset($lines[$key])` from the guard changes nothing at all, because the collection is an
 # associative array keyed by the line key and the assignment below OVERWRITES. The guard is a
 # readability saving, not the property. The property is that the collection is keyed, and this is
 # the mutation that breaks it.
 ("the lines being KEYED by the line, without which the aggregates double-count",
  CONTROLLER,
  "            $lines[$key] = StockHoldPayload::line(",
  "            $lines[] = StockHoldPayload::line(",
  'a_line_appears_once_however_many_holds_share_it'),

 ("the engine call that carries the two agreement checks",
  CONTROLLER,
  "            $lines[$key] = StockHoldPayload::line(\n                $productId,\n                $variantId,\n                (string) ($names[$productId] ?? $key),\n                InventoryFigures::forLine($storeId, $productId, $variantId, $reserved, $held),",
  "            $lines[$key] = StockHoldPayload::line(\n                $productId,\n                $variantId,\n                (string) ($names[$productId] ?? $key),\n                InventoryQuantities::forProduct($storeId, $productId, $variantId, $held),",
  'the_agreement_checks_are_published'),

 # ────────────────────────────────────────────────────── THE ONE VOCABULARY
 ("the vocabulary's honest default -- an unknown type described as an unpaid order",
  HOLDS,
  "            self::HOLDER_UNPAID_ORDER => 'An order awaiting payment',\n            default => 'Another commitment',",
  "            default => 'An order awaiting payment',",
  'the_holder_vocabulary_has_one_source'),

 ("the screen reading the one vocabulary instead of spelling its own",
  VIEW,
  "                                            {{ __(\\App\\Services\\StockHolds::holderPhrase($hold->holder_type)) }}",
  "                                            {{ __('A basket') }}",
  'the_holder_vocabulary_has_one_source'),

 ("the hold's stable `holder_type`, which a release call must send back",
  PAYLOAD,
  "            'holder_type' => $type,",
  "            'holder_type' => self::phrase(StockHolds::holderPhrase($type), $locale),",
  'the_live_holds_are_listed_with_both_the_type_and_its_label'),

 # ───────────────────────────────────────────────── LOCALE, IN BOTH DIRECTIONS
 ("the device's `lang` being honoured at all",
  LOCALE_HOST,
  "        foreach ([$request->query('lang'), $merchant->language ?? ''] as $candidate) {",
  "        foreach ([$merchant->language ?? ''] as $candidate) {",
  'the_labels_and_the_sentence_are_served_in_the_merchants_language'),

 ("the PRECEDENCE: the device's choice beats the stored setting",
  LOCALE_HOST,
  "        foreach ([$request->query('lang'), $merchant->language ?? ''] as $candidate) {",
  "        foreach ([$merchant->language ?? '', $request->query('lang')] as $candidate) {",
  'the_labels_and_the_sentence_are_served_in_the_merchants_language'),

 ("the merchant's own language as the default, with no parameter at all",
  LOCALE_HOST,
  "        foreach ([$request->query('lang'), $merchant->language ?? ''] as $candidate) {",
  "        foreach ([$request->query('lang')] as $candidate) {",
  'an_arabic_merchant_needs_no_lang_parameter'),

 # ───────────────────────────────────── A HOSTILE SHAPE IS A REFUSAL, NOT A 500
 ("the scalar guard that keeps `?store_id[]=1` from being a TypeError",
  CONTROLLER,
  "        if (! is_scalar($value)) {\n            return null;\n        }",
  "        if (false) {\n            return null;\n        }",
  'hostile_parameter_shapes_are_refused_rather_than_crashing'),

 # THE REGEX IS NOT THE MUTANT, AND THE REASON IS THE HONEST PART. Replacing
 # `preg_match('/^[a-z]{2}$/', ...)` with an emptiness test SURVIVED, because `is_file()` below it
 # refuses the traversal anyway and no reachable `.json` exists outside `resources/lang/`. The
 # regex is what makes the whole class of input unrepresentable rather than a guard with an
 # observable behaviour, so it has no red test in this suite and this note is its record. What IS
 # observable is the file check: an accepted but unshipped locale makes every label fall back to its
 # own key, and the merchant reads the English source string where a phrase belongs.
 ("the file check, without which an unshipped locale is adopted and every label degrades",
  LOCALE_HOST,
  "            if (is_file(lang_path($asked . '.json'))) {",
  "            if ($asked !== '') {",
  'hostile_parameter_shapes_are_refused_rather_than_crashing'),

 # ───────────────────────────────────────────────────────── THE ROUTE ITSELF
 ("`custom.auth` on the route",
  ROUTES,
  "    Route::get('stock-holds', [\\App\\Http\\Controllers\\Api\\StockHoldApiController::class, 'index'])\n        ->middleware(['custom.auth', 'AdminApiLog']);",
  "    Route::get('stock-holds', [\\App\\Http\\Controllers\\Api\\StockHoldApiController::class, 'index'])\n        ->middleware(['AdminApiLog']);",
  'the_route_is_declared_once_inside_the_admin_group_with_the_family_middleware'),

 ("the verb: a read door declared as `any` would accept writes",
  ROUTES,
  "    Route::get('stock-holds', [\\App\\Http\\Controllers\\Api\\StockHoldApiController::class, 'index'])",
  "    Route::any('stock-holds', [\\App\\Http\\Controllers\\Api\\StockHoldApiController::class, 'index'])",
  'the_route_is_declared_once_inside_the_admin_group_with_the_family_middleware'),

 # ══════════════════════════════════════════════════ THE WRITE DOOR: ENDING ONE HOLD
 # Added 2026-12-06 with `POST admin/stock-holds/{hold}/release`. The read door's arms above
 # already cover `merchant()`, `store()`, `locale()` and `integer()`, which BOTH doors run --
 # one authorization frame, so one set of arms for it.

 ("the WRITE permission, which is not the read one",
  CONTROLLER,
  "        return (bool) $merchant->isAbleTo('Edit Products');",
  "        return true;",
  'the_read_permission_alone_does_not_open_the_write_door'),

 ("the write door's own operator limb -- `isAbleTo()` alone refuses the operator",
  CONTROLLER,
  "    private function mayWrite(User $merchant): bool\n    {\n        if (strtolower(trim((string) $merchant->type)) === 'super admin') {",
  "    private function mayWrite(User $merchant): bool\n    {\n        if (false) {",
  'the_two_permission_limbs_admit_the_operator_alike'),

 ("the hold's store comparison -- the whole tenancy control on the route's id",
  CONTROLLER,
  "        if ((int) $row->store_id !== $storeId) {\n            return $this->error([], StockHoldPayload::phraseFor(\n                StockHolds::refusalPhrase(StockHolds::FOREIGN_HOLD),\n                $locale\n            ));\n        }",
  "        if (false) {\n            return $this->error([], StockHoldPayload::phraseFor(\n                StockHolds::refusalPhrase(StockHolds::FOREIGN_HOLD),\n                $locale\n            ));\n        }",
  'another_stores_hold_and_a_missing_hold_are_different_sentences'),

 ("the two hold refusals being DIFFERENT sentences, which a 200 cannot say",
  CONTROLLER,
  "            return $this->error([], StockHoldPayload::phraseFor(\n                StockHolds::refusalPhrase(StockHolds::NOTHING_TO_RELEASE),\n                $locale\n            ));",
  "            return $this->error([], StockHoldPayload::phraseFor(\n                StockHolds::refusalPhrase(StockHolds::FOREIGN_HOLD),\n                $locale\n            ));",
  'another_stores_hold_and_a_missing_hold_are_different_sentences'),

 ("the hold id coming from the ROUTE and not from the body -- `Request::__get` reads `all()` first",
  CONTROLLER,
  "        $row = StockHolds::rowById($holdId);",
  "        $row = StockHolds::rowById($request->input('hold', $holdId));",
  'a_posted_hold_key_cannot_redirect_the_release'),

 ("`released` being read FROM the conditional write rather than assumed",
  CONTROLLER,
  "            'released' => $ended > 0,",
  "            'released' => true,",
  'a_second_release_of_the_same_hold_succeeds_and_changes_nothing'),

 ("`already_released` likewise -- the two must stay complements",
  CONTROLLER,
  "            'already_released' => $ended === 0,",
  "            'already_released' => true,",
  'released_and_already_released_are_never_both_true'),

 ("a retry being a SUCCESS rather than a refusal -- the double-tap is the ordinary case",
  CONTROLLER,
  "        $ended = StockHolds::release($storeId, $row->holder_type, $row->holder_id, $row->line_key);",
  "        if ($row->released_at !== null) {\n            return $this->error([], __('That reservation no longer exists.'));\n        }\n\n        $ended = StockHolds::release($storeId, $row->holder_type, $row->holder_id, $row->line_key);",
  'a_second_release_of_the_same_hold_succeeds_and_changes_nothing'),

 ("the `released_at IS NULL` predicate -- without it a retry RE-STAMPS and 'when did it end' dies",
  HOLDS,
  "            ->where('holder_id', (string) $holderId)\n            ->whereNull('released_at');",
  "            ->where('holder_id', (string) $holderId);",
  'a_second_release_of_the_same_hold_succeeds_and_changes_nothing'),

 ("the re-read AFTER the write, which is where `released_at` comes from",
  CONTROLLER,
  "        $settled = StockHolds::rowById($holdId);",
  "        $settled = $row;",
  'a_permitted_merchant_ends_the_hold'),

 ("NOTHING WRITTEN BEFORE THE DECISION: a release hoisted above the tenancy refusal",
  CONTROLLER,
  "        if ((int) $row->store_id !== $storeId) {\n            return $this->error([], StockHoldPayload::phraseFor(\n                StockHolds::refusalPhrase(StockHolds::FOREIGN_HOLD),\n                $locale\n            ));\n        }",
  "        StockHolds::release((int) $row->store_id, $row->holder_type, $row->holder_id, $row->line_key);\n\n        if ((int) $row->store_id !== $storeId) {\n            return $this->error([], StockHoldPayload::phraseFor(\n                StockHolds::refusalPhrase(StockHolds::FOREIGN_HOLD),\n                $locale\n            ));\n        }",
  'a_refused_release_writes_nothing'),

 ("the retry's own sentence -- both outcomes succeed, so only the words carry the difference",
  PAYLOAD,
  "            : self::phrase('That reservation had already ended.', $locale);",
  "            : self::phrase('Stock released.', $locale);",
  'the_retry_says_the_reservation_had_already_ended'),

 ("the refreshed figures being the line's, not another line's",
  CONTROLLER,
  "expects; this is ONE line, so the bound the read door needs does not arise.\n         */\n        $figures = InventoryFigures::forLine(\n            $storeId,\n            $productId,\n            $variantId,",
  "expects; this is ONE line, so the bound the read door needs does not arise.\n         */\n        $figures = InventoryFigures::forLine(\n            $storeId,\n            $productId,\n            $variantId + 1,",
  'the_response_carries_the_refreshed_figures_for_that_line'),

 ("the release VERB: a write door declared as a GET is a state-changing GET",
  ROUTES,
  "    Route::post('stock-holds/{hold}/release', [\\App\\Http\\Controllers\\Api\\StockHoldApiController::class, 'release'])",
  "    Route::any('stock-holds/{hold}/release', [\\App\\Http\\Controllers\\Api\\StockHoldApiController::class, 'release'])",
  'the_release_route_is_declared_once_as_a_post_inside_the_admin_group'),

 ("`custom.auth` on the release route",
  ROUTES,
  "    Route::post('stock-holds/{hold}/release', [\\App\\Http\\Controllers\\Api\\StockHoldApiController::class, 'release'])\n        ->middleware(['custom.auth', 'AdminApiLog']);",
  "    Route::post('stock-holds/{hold}/release', [\\App\\Http\\Controllers\\Api\\StockHoldApiController::class, 'release'])\n        ->middleware(['AdminApiLog']);",
  'the_release_route_is_declared_once_as_a_post_inside_the_admin_group'),

 # ═══════════════════════════════════════════════════════════════ THE PLACE DOOR
 ("the place door reading the WRITE permission rather than the read one",
  CONTROLLER,
  "    public function place(Request $request): JsonResponse\n    {\n        $merchant = $this->merchant();\n\n        if (! $merchant instanceof User) {\n            return $this->refusal();\n        }\n\n        if (! $this->mayWrite($merchant)) {",
  "    public function place(Request $request): JsonResponse\n    {\n        $merchant = $this->merchant();\n\n        if (! $merchant instanceof User) {\n            return $this->refusal();\n        }\n\n        if (! $this->mayRead($merchant)) {",
  'the_read_permission_alone_does_not_open_the_place_door'),

 ("the holder-type NARROWING -- the service accepts all four, this door two",
  CONTROLLER,
  "        if (! in_array($holderType, StockHolds::MERCHANT_HOLDER_TYPES, true)) {",
  "        if (! in_array($holderType, StockHolds::HOLDER_TYPES, true)) {",
  'nine_refusal_reasons_each_get_their_own_sentence'),

 ("`held_by` taken from the body instead of from the authenticated principal",
  CONTROLLER,
  "            'held_by' => $merchant->id,",
  "            'held_by' => $request->input('held_by') ?: $merchant->id,",
  'the_owner_is_the_authenticated_principal_and_never_the_body'),

 ("the STORE taken from the body -- property 3 at the write door",
  CONTROLLER,
  "            /* THE STORE IS THE RESOLVED INTEGER, never `$request->input('store_id')`. */\n            'store_id' => $storeId,",
  "            'store_id' => $request->input('store_id') ?: $storeId,",
  'a_store_id_in_the_body_cannot_select_a_store'),

 ("the read-back through the service -- a response describing the ROW, not the request",
  CONTROLLER,
  "        $row = StockHolds::liveHold($storeId, $holderType, $holderId);",
  "        $row = StockHolds::liveHold($storeId, $holderType, $holderId . '-x');",
  'a_permitted_merchant_places_a_hold'),

 ("the `is_scalar` guard on the expiry, where an array is a 500 and not a refusal",
  CONTROLLER,
  "            'expires_at' => is_scalar($request->input('expires_at'))\n                ? $request->input('expires_at')\n                : null,",
  "            'expires_at' => $request->input('expires_at'),",
  'hostile_body_shapes_are_refused_rather_than_crashing'),

 ("the NOTE's one normaliser -- an array note is dropped here or it is a 500 at `trim()`",
  HOLDS,
  "    private static function note(mixed $raw): ?string\n    {\n        if (! is_string($raw)) {\n            return null;\n        }",
  "    private static function note(mixed $raw): ?string\n    {\n        if (false) {\n            return null;\n        }",
  'hostile_body_shapes_are_refused_rather_than_crashing'),

 ("the refusal being spoken in the MERCHANT'S language rather than the server's",
  CONTROLLER,
  "        if ($outcome !== '') {\n            return $this->error([], StockHoldPayload::phraseFor(\n                StockHolds::refusalPhrase($outcome),\n                $locale\n            ));\n        }",
  "        if ($outcome !== '') {\n            return $this->error([], StockHoldPayload::phraseFor(\n                StockHolds::refusalPhrase($outcome),\n                'en'\n            ));\n        }",
  'the_refusal_and_the_label_are_served_in_the_merchants_language'),

 ("TWO REASONS COLLAPSED ONTO ONE SENTENCE in the single vocabulary, which a 200 cannot distinguish",
  HOLDS,
  "            self::NOT_ENOUGH_AVAILABLE => 'You do not have that many units free to reserve.',",
  "            self::NOT_ENOUGH_AVAILABLE => 'That product no longer exists.',",
  'nine_refusal_reasons_each_get_their_own_sentence'),

 ("THE NO-TRANSACTION PROPERTY: an outer transaction around `StockHolds::place()`",
  CONTROLLER,
  "        $outcome = StockHolds::place([",
  "        DB::beginTransaction();\n\n        $outcome = StockHolds::place([",
  'the_handler_opens_no_transaction_of_its_own'),

 ("THE NO-LOCK-HERE PROPERTY: the controller taking a row lock of its own",
  CONTROLLER,
  "        $names = $this->names($storeId, [$productId]);\n\n        return $this->success([\n            'ledger_installed' => true,\n            'store_id' => $storeId,\n            'locale' => $locale,\n            /* THE SAME `hold` AND `line` SHAPES ALL THREE DOORS PUBLISH. */",
  "        $names = $this->names($storeId, [$productId]);\n        DB::table('products')->where('id', $productId)->lockForUpdate()->first();\n\n        return $this->success([\n            'ledger_installed' => true,\n            'store_id' => $storeId,\n            'locale' => $locale,\n            /* THE SAME `hold` AND `line` SHAPES ALL THREE DOORS PUBLISH. */",
  'the_handler_opens_no_transaction_of_its_own'),

 ("the place VERB: `Route::any` on this URI REPLACES the read door's GET",
  ROUTES,
  "    Route::post('stock-holds', [\\App\\Http\\Controllers\\Api\\StockHoldApiController::class, 'place'])",
  "    Route::any('stock-holds', [\\App\\Http\\Controllers\\Api\\StockHoldApiController::class, 'place'])",
  'both_doors_on_this_uri_survive_with_their_own_actions_and_middleware'),

 ("`custom.auth` on the place route",
  ROUTES,
  "    Route::post('stock-holds', [\\App\\Http\\Controllers\\Api\\StockHoldApiController::class, 'place'])\n        ->middleware(['custom.auth', 'AdminApiLog']);",
  "    Route::post('stock-holds', [\\App\\Http\\Controllers\\Api\\StockHoldApiController::class, 'place'])\n        ->middleware(['AdminApiLog']);",
  'both_doors_on_this_uri_survive_with_their_own_actions_and_middleware'),
]


def run(filt):
    r = subprocess.run(['php', 'artisan', 'test', DOOR, RELEASE, PLACE, '--filter=' + filt],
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
        # THE RESTORE IS A `shutil.move` OF A FILE THIS SCRIPT CREATED, so it carries the UMASK's mode
        # and not the original's. Measured 2026-12-06: every run of this roster silently flipped
        # `routes/api.php` from 755 to 644 and left it in the working tree as a `mode change` hunk --
        # a diff the lane then has to notice and undo by hand. The mtime was already being restored
        # for the Blade compiler's sake (below); the MODE needs the same treatment and did not have it.
        io.open(full, 'w', encoding='utf-8').write(src.replace(old, new))
        # Blade recompiles only when the source is NEWER, and a restore that keeps the old mtime
        # renders the MUTANT (CLAUDE.md §1, measured). Bump going in, restore and clear coming out.
        os.utime(full, (st.st_atime, st.st_mtime + 2))
        subprocess.run(['php', 'artisan', 'view:clear'], cwd=ROOT, capture_output=True)
        code, out = run(filt)
        shutil.move(full + '.bak', full)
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
