#!/usr/bin/env python3
"""INV-002 mutation roster: each guard in the hold ledger is broken once and must redden a case.

`INV-002` is a MONEY path -- the figure a merchant reorders against and the figure that decides
whether a reservation may be placed past zero -- so a test that passes for a reason other than the
one it states is the failure that actually bites here. CLAUDE.md records four ways that happens in
this codebase; a green first run cannot distinguish any of them from a correct one.

The roster breaks these, one at a time:

  * the tenant predicate on the product a hold names, and on every read of the ledger;
  * the expiry-on-read predicate, which is what makes "no cron" a property of the code;
  * the NULL-expiry direction, which must read as expired rather than as forever;
  * the headroom check, including the clause that excludes this holder's own existing hold;
  * `BackorderPolicy::permitsOversell()`, the one oversell vocabulary (`J74`);
  * the one subtraction, and the clamp inside it;
  * the release that an applied decrement performs, and the one a REFUSED decrement must not;
  * the permission gates and the merchant-only holder vocabulary on the screen;
  * the two cells on the stock screen that explain a lowered available figure;
  * and, since the coordinator's ruling of 2026-12-06, THE BINDING ITSELF: the predicate inside the
    conditional UPDATE, the per-store policy and its strict fallback, the safe set of reasons that
    decides whether a refusal abandons the order, the pre-flight that is the only place a checkout
    is really refused, and the variant's store coming from its PARENT product.

Blade mutations restore the file's mtime and clear the compiled view cache both ways: Blade
recompiles only when the source is NEWER, so a naive copy-back renders the mutant and reverses the
result (CLAUDE.md §1, measured).
"""
import io, os, subprocess, sys, shutil

# `bin` -> `Support` -> `tests` -> the repository root. THIS LINE USED TO BE THE ABSOLUTE
# PATH OF A WORKTREE THAT NO LONGER EXISTS (/home/user/wt/b-entitle), which made this harness
# unrunnable anywhere -- a dead instrument of the class CLAUDE.md section 3 records for the
# MySQL roster, where four harnesses printed a skip against a running server and a reader
# concluded the container had none. Repaired 2026-12-16; no assertion changed.
ROOT = os.path.abspath(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', '..'))

LEDGER = 'tests/Unit/Commerce/StockHoldLedgerTest.php'
BINDS = 'tests/Feature/Commerce/StockHoldBindsTheSaleTest.php'
SCREEN = 'tests/Feature/Commerce/StockHoldScreenTest.php'
CENSUS = 'tests/Unit/Commerce/InventoryQuantitySourceAndWarehouseTest.php'

SERVICE = 'app/Services/StockHolds.php'
QUANTITIES = 'app/Support/Commerce/InventoryQuantities.php'
STOCK = 'app/Services/ProductStockService.php'
CONTROLLER = 'app/Http/Controllers/StockHoldController.php'
PRICING = 'app/Http/Controllers/PaymentController.php'
VIEW = 'resources/views/stock_hold/index.blade.php'
INVENTORY_VIEW = 'resources/views/inventory/index.blade.php'

MUTANTS = [
 # ───────────────────────────────────────────────────────────────────── TENANCY
 ("the tenant predicate on the product a hold names",
  SERVICE,
  "        if ($product->store_id === null || (int) $product->store_id !== $storeId) {\n            return self::FOREIGN_PRODUCT;\n        }",
  "        if (false) {\n            return self::FOREIGN_PRODUCT;\n        }",
  LEDGER, 'another_stores_product_cannot_be_held'),

 ("the store predicate shared by every read of the ledger",
  SERVICE,
  "        return DB::table(self::TABLE)\n            ->where('store_id', $storeId)\n            ->whereNull('released_at')",
  "        return DB::table(self::TABLE)\n            ->whereNull('released_at')",
  LEDGER, 'one_stores_holds_are_invisible_to_another'),

 ("the variant's store coming from its parent product and not from its own nullable column",
  SERVICE,
  "            ->where('product_id', $productId)\n            ->lockForUpdate()\n            ->first(['id', 'product_id', 'stock', 'stock_order_status']);",
  "            ->lockForUpdate()\n            ->first(['id', 'product_id', 'stock', 'stock_order_status']);",
  LEDGER, 'a_variant_of_another_product_cannot_be_held'),

 # ───────────────────────────────────────────────────────────────── EXPIRY ON READ
 ("expiry honoured on read, which is what makes 'no cron' true",
  SERVICE,
  "            ->whereNotNull('expires_at')\n            ->where('expires_at', '>', now());",
  "            ->where('id', '>', 0);",
  LEDGER, 'a_hold_stops_counting_the_moment_it_lapses_with_no_sweep'),

 ("a NULL expiry reading as expired rather than as forever",
  SERVICE,
  "            ->whereNotNull('expires_at')\n            ->where('expires_at', '>', now());",
  "            ->where(function ($q) {\n                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());\n            });",
  LEDGER, 'a_hold_with_no_expiry_counts_as_expired_and_not_as_forever'),

 ("the round-trip comparison that refuses an expiry like 31 February",
  SERVICE,
  "            if ($parsed === false || $parsed->format('Y-m-d') !== $raw) {",
  "            if ($parsed === false) {",
  LEDGER, 'an_expiry_must_be_a_real_future_day_within_the_horizon'),

 # ──────────────────────────────────────────────────────────────────── HEADROOM
 ("the headroom check that stops a second hold claiming held units",
  SERVICE,
  "            if (! BackorderPolicy::permitsOversell($target['row'])\n                && $otherHolds + $quantity > max(0, $target['recorded'])) {\n                return self::NOT_ENOUGH_AVAILABLE;\n            }",
  "            if (false) {\n                return self::NOT_ENOUGH_AVAILABLE;\n            }",
  LEDGER, 'a_second_hold_cannot_claim_what_the_first_already_holds'),

 ("the oversell vocabulary: an unstated choice is not a permission (J74)",
  SERVICE,
  "            if (! BackorderPolicy::permitsOversell($target['row'])",
  "            if ($target['row']->stock_order_status === BackorderPolicy::NOT_ALLOW",
  LEDGER, 'a_legacy_row_with_no_stated_choice_refuses_a_hold_past_its_stock'),

 ("the clause that excludes this holder's own hold from the headroom",
  SERVICE,
  "                ->where(function ($q) use ($holderType, $holderId) {\n                    $q->where('holder_type', '!=', $holderType)->orWhere('holder_id', '!=', $holderId);\n                })",
  "                ->where('id', '>', 0)",
  LEDGER, 'test_re_placing_the_same_hold_replaces_it_rather_than_adding'),

 # ─────────────────────────────────────────────────────────── THE ONE SUBTRACTION
 ("the one subtraction that makes available lower than recorded",
  QUANTITIES,
  "        return max(0, $recorded - max(0, $held));",
  "        return max(0, $recorded);",
  LEDGER, 'a_hold_lowers_what_is_free_without_touching_the_stock_column'),

 ("the inner clamp, so a negative held figure cannot ADD availability",
  QUANTITIES,
  "        return max(0, $recorded - max(0, $held));",
  "        return max(0, $recorded - $held);",
  LEDGER, 'a_negative_held_figure_can_never_add_availability'),

 ("on-hand staying the physical shelf count, with no hold subtracted from it",
  QUANTITIES,
  "            'on_hand' => $recorded + (int) $reserved['reserved'],",
  "            'on_hand' => $recorded + (int) $reserved['reserved'] - $held,",
  LEDGER, 'the_held_units_are_not_counted_as_physically_gone'),

 ("the census that refuses a SECOND subtraction anywhere else",
  QUANTITIES,
  "    public static function availableUnits(int $recorded, int $held = self::NO_HOLDS): int",
  "    public static function availableUnits2(int $recorded, int $held = self::NO_HOLDS): int\n    {\n        return max(0, $recorded - max(0, $held));\n    }\n\n    public static function availableUnits(int $recorded, int $held = self::NO_HOLDS): int",
  CENSUS, 'only_one_method_subtracts_the_held_quantity'),

 # ────────────────────────────────────────────── RELEASE ON THE EVENT THAT ENDS IT
 ("the release an applied decrement performs on the hold it consumed",
  STOCK,
  "        $this->releaseConsumedHolds($evidence, (int) $product->id, StockHolds::NO_VARIANT);",
  "        // mutated: the consumed hold is left in place",
  LEDGER, 'an_applied_decrement_releases_the_hold_it_consumed'),

 ("the released_at stamp, which keeps the record rather than deleting it",
  SERVICE,
  "        return (int) $query->update(['released_at' => now(), 'updated_at' => now()]);",
  "        return (int) $query->delete();",
  LEDGER, 'releasing_a_hold_frees_the_units_and_leaves_the_record'),

 # ───────────────────────────────────────────── THE IMPORTER DISPOSITION, MADE VISIBLE
 ("the over-commitment sentence, so a clamped available figure is not silent",
  QUANTITIES,
  "            'over_committed' => max(0, $held - max(0, $recorded)),",
  "            'over_committed' => 0,",
  SCREEN, 'an_absolute_catalogue_write_keeps_the_promises_and_the_screen_says_so'),

 ("the sentence itself on the reserved screen",
  VIEW,
  "                                            @if ($ssOver > 0)",
  "                                            @if (false)",
  SCREEN, 'an_absolute_catalogue_write_keeps_the_promises_and_the_screen_says_so'),

 # ─────────────────────────────────────────────────────── THE SCREEN AND ITS GATES
 ("the write permission on the reserve door",
  CONTROLLER,
  "    public function store(Request $request): RedirectResponse\n    {\n        [$refusal, $storeId] = $this->gate('Edit Products');",
  "    public function store(Request $request): RedirectResponse\n    {\n        [$refusal, $storeId] = $this->gate('Manage Products');",
  SCREEN, 'reserving_requires_the_write_permission'),

 ("the merchant-only holder vocabulary on the screen",
  CONTROLLER,
  "        if (! in_array($holderType, StockHolds::MERCHANT_HOLDER_TYPES, true)) {",
  "        if (! in_array($holderType, StockHolds::HOLDER_TYPES, true)) {",
  SCREEN, 'a_merchant_cannot_place_a_holder_type_only_a_cart_would_own'),

 ("the store comparison on the row a release names",
  CONTROLLER,
  "        if ((int) $row->store_id !== $storeId) {",
  "        if (false) {",
  SCREEN, 'another_stores_hold_is_neither_listed_nor_releasable'),

 ("the way in to reserved stock from the stock screen",
  INVENTORY_VIEW,
  "            <a class=\"ss-link\" href=\"{{ route('stock-hold.index') }}\">{{ __('Reserved stock') }}</a>",
  "            <span class=\"ss-link\">{{ __('Reserved stock') }}</span>",
  SCREEN, 'the_stock_screen_links_to_the_reserved_screen'),

 ("the sentence that explains a lowered available figure on the stock screen",
  INVENTORY_VIEW,
  "                                                      data-ss-held-figure=\"{{ $product->id }}-0\"",
  "                                                      data-ss-held-nothing=\"{{ $product->id }}-0\"",
  SCREEN, 'the_stock_screen_explains_why_available_is_lower_than_recorded'),

 ("the free-to-reserve figure the merchant acts on",
  VIEW,
  "                                        <td data-ss-free=\"{{ $product->id }}\">",
  "                                        <td data-ss-nothing=\"{{ $product->id }}\">",
  SCREEN, 'a_merchant_reserves_units_and_sees_what_is_left'),
 # ───────────────────────────────── THE BINDING (coordinator's ruling, 2026-12-06)
 #
 # Every guard here was added the day a hold stopped being a note and started refusing a sale, and
 # two of these mutations correspond to defects that were REAL in the first draft of that change:
 # the reason-code safe set (a held refusal took the "carry on" exit and would have placed an order
 # with the units never taken off the shelf) and the pre-flight (binding only the service refused
 # nothing a shopper could notice, because all 36 decrementStockOrFail sites force the decrement).
 # TWO CALL SITES, TWO MUTATIONS. The first version of this entry anchored on
 # `$bound = StockHolds::applyBindingTo(` and the roster reported ANCHOR (2 hits): the product limb
 # and the variant limb are separate statements, and a roster that mutates "the first one" would
 # leave the other unmeasured. Each is keyed on its own column argument, which is the only token
 # that differs.
 ("the binding predicate inside the product limb's conditional UPDATE",
  STOCK,
  "                $query,\n                'product_stock',",
  "                $query->whereRaw('1 = 1'),\n                'not_a_column',",
  LEDGER, 'a_commitment_binds_the_sale_gate_and_the_opt_out_restores_the_old_behaviour'),

 # SECOND GAP THIS ROSTER FOUND: its first run pointed this mutation at
 # `a_variant_hold_lowers_the_variants_own_available_figure`, which measures the FIGURE and not the
 # GATE, and the mutation SURVIVED -- the variant limb of the sale gate was driven by nothing. The
 # case it names now was written for it, and it uses a variant with a NULL `store_id` because that
 # is the row where the limb's store must come from the parent product.
 ("the binding predicate inside the variant limb's conditional UPDATE",
  STOCK,
  "                $query,\n                'stock',",
  "                $query->whereRaw('1 = 1'),\n                'not_a_column',",
  BINDS, 'the_variant_limb_of_the_sale_gate_refuses_a_promised_unit'),

 ("the per-store policy's STRICT fallback, so an unreadable choice does not stop binding",
  SERVICE,
  "            ? $stored\n            : self::BINDS_COMMITMENTS;",
  "            ? $stored\n            : self::BINDS_NOTHING;",
  LEDGER, 'a_commitment_binds_the_sale_gate_and_the_opt_out_restores_the_old_behaviour'),

 ("a speculative basket hold NOT binding unless the store asked for it",
  SERVICE,
  "            self::BINDS_ALL => self::HOLDER_TYPES,",
  "            self::BINDS_ALL => self::HOLDER_TYPES,\n            self::BINDS_COMMITMENTS => self::HOLDER_TYPES,",
  LEDGER, 'a_basket_hold_does_not_bind_unless_the_store_says_every_hold_binds'),

 ("the safe set of reasons, so a hold-bound refusal does not take the 'carry on' exit",
  STOCK,
  "        return ! in_array($reason, [self::APPLIED, self::OVERSOLD, self::SKIPPED], true);",
  "        return $reason === self::INSUFFICIENT;",
  BINDS, 'a_held_refusal_is_not_read_as_nothing_to_decrement'),

 ("the binding figure reaching the PRE-FLIGHT, the only place a checkout is really refused",
  PRICING,
  "            $recorded,\n            max(0, $bindingHeld)\n        );",
  "            $recorded,\n            0\n        );",
  BINDS, 'a_cart_whose_units_are_all_promised_is_refused_before_anything_moves'),

 ("the held sentence, so a promised unit is not reported as an empty shelf",
  PRICING,
  "        if ($recorded >= $quantity && $bindingHeld > 0) {",
  "        if (false) {",
  BINDS, 'the_refusal_sentence_separates_a_promise_from_an_empty_shelf'),

 # THIS MUTATION SURVIVED ON ITS FIRST RUN AND THAT IS HOW THE GAP WAS FOUND: every case in the
 # binding suite drove a PLAIN PRODUCT line, so collapsing a variant line onto the product's hold
 # changed no outcome any test looked at. `StockHoldBindsTheSaleTest::
 # test_a_variant_line_is_judged_against_the_promise_on_the_row_that_holds_its_stock` was written
 # for it and asserts both directions, because a key on the wrong row refuses a free variant AND
 # sells a promised one.
 ("the line key, so a variant line is judged against the row that holds its stock",
  PRICING,
  "                $kind === 'variant' ? (int) $variantId : \\App\\Services\\StockHolds::NO_VARIANT",
  "                \\App\\Services\\StockHolds::NO_VARIANT",
  BINDS, 'a_variant_line_is_judged_against_the_promise_on_the_row_that_holds_its_stock'),

 ("the variant's recorded figure confining through its PARENT product",
  QUANTITIES,
  "        if (StockHolds::storeForProduct($productId) !== $storeId) {",
  "        if (false) {",
  LEDGER, 'a_variant_with_no_store_of_its_own_still_reports_the_stock_it_has'),

 ("the policy door's own write permission",
  CONTROLLER,
  "    public function bindingPolicy(Request $request): RedirectResponse\n    {\n        [$refusal, $storeId] = $this->gate('Edit Products');",
  "    public function bindingPolicy(Request $request): RedirectResponse\n    {\n        [$refusal, $storeId] = $this->gate('Manage Products');",
  SCREEN, 'setting_the_policy_requires_the_write_permission'),

 ("the policy door refusing a word outside the vocabulary",
  SERVICE,
  "        if ($store === null || ! is_string($policy) || ! in_array($policy, self::BINDING_POLICIES, true)) {",
  "        if ($store === null || ! is_string($policy)) {",
  SCREEN, 'an_unknown_policy_is_refused_with_its_own_sentence'),

 ("the screen's three mutually exclusive sentences about one figure of zero",
  VIEW,
  "                                            @elseif ($ssLineBinding > 0)",
  "                                            @elseif (false)",
  SCREEN, 'the_screen_distinguishes_an_empty_shelf_from_an_enforced_promise'),
]


def run(test, filt):
    r = subprocess.run(['php', 'artisan', 'test', test, '--filter=' + filt],
                       cwd=ROOT, capture_output=True, text=True)
    return r.returncode, (r.stdout + r.stderr)[-900:]


fails = []
if __name__ == '__main__':
    for name, path, old, new, test, filt in MUTANTS:
        full = os.path.join(ROOT, path)
        src = io.open(full, encoding='utf-8').read()
        if src.count(old) != 1:
            print('ANCHOR (%d hits) %s' % (src.count(old), name)); fails.append(name); continue
        io.open(full + '.bak', 'w', encoding='utf-8').write(src)
        st = os.stat(full)
        io.open(full, 'w', encoding='utf-8').write(src.replace(old, new))
        os.utime(full, (st.st_atime, st.st_mtime + 2))
        subprocess.run(['php', 'artisan', 'view:clear'], cwd=ROOT, capture_output=True)
        code, out = run(test, filt)
        shutil.move(full + '.bak', full)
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
