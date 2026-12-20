#!/usr/bin/env python3
"""INV-003 mutation roster: each rule in the stock record is broken once and must redden a case.

`INV-003` is an AUDIT TRAIL, and that makes the failure mode different from `INV-002`'s and worse
in one specific way. A reservation ledger that is wrong refuses a sale, and somebody notices. A
history that is wrong is BELIEVED: the merchant reads it, concludes that an import did or did not
overwrite their count, and acts on that. The lane coordinator's standing lesson for this slice says
it exactly -- *a movement row that records the right number for the wrong reason will read correct
forever* -- and a green first run cannot distinguish that from a correct one.

So the roster breaks the rules whose failure is SILENT:

  * the store comparison that is the whole tenancy control on the history handler;
  * the `store_id` predicate on each of the four reads behind the screen;
  * the variant limb of `StockMovement::forProductLines()` -- the measured asymmetry that would
    otherwise show an EMPTY history for every variant product;
  * the variant's store coming from its PARENT product and not from its own nullable column;
  * `quantity_before` staying NULL on a creation instead of claiming a prior figure of 0;
  * the no-change guard, which is what keeps the history readable;
  * the default-denial on the source/event vocabulary;
  * which CHANNEL a correction names, i.e. the one fact the merchant needs to know what to do;
  * the two kinds staying distinguishable in the assembler;
  * the permission gate and the way in from the stock screen.

Blade mutations restore the file's mtime and clear the compiled view cache both ways: Blade
recompiles only when the source is NEWER, so a naive copy-back renders the mutant and reverses the
result (CLAUDE.md §1, measured).

WHAT THIS ROSTER ALREADY FOUND, on its first run, 2026-12-06 -- recorded because a roster whose
findings are deleted once fixed reads like a formality:

  * **the store predicate on the MOVEMENT read SURVIVED.** The cross-tenant screen case seeded a
    foreign CORRECTION only, so deleting `->where('store_id', …)` from
    `StockMovement::forProductLines()` changed nothing it looked at: another tenant's movements
    really would have printed on a colliding product id, with the case green. Two records behind
    one screen need two seeded rows.
  * **the SHOPIFY CHANNEL CONSTANT survived every test in the slice**, because the figure recorded
    is still right and only the attribution is wrong. That is the worst of the sixteen: the
    merchant reads *"you typed this"* where an import overwrote their count. Now asserted per
    writer and in both directions by
    `Inv003StockCorrectionRecordTest::test_each_absolute_writer_names_its_own_channel_and_no_other`.

Both arms are KEPT. A mutation that has been fixed once is the arm most worth keeping, because it
is the one a future change is most likely to reintroduce.

WHAT IS DELIBERATELY NOT HERE. The `note` column's UTF-8 truncation cannot be mutated into a red
test, because SQLite has no character set and no column length: `substr()` and `mb_substr()` are
indistinguishable to this suite. That one is a permanent control in
`tests/Support/Security/bin/verify-inv003-stock-corrections-on-mysql.php` §F instead, which is the
honest place for it.
"""
import io, os, subprocess, sys, shutil

# `bin` -> `Support` -> `tests` -> the repository root. THIS LINE USED TO BE THE ABSOLUTE
# PATH OF A WORKTREE THAT NO LONGER EXISTS (/home/user/wt/b-inv003), which made this harness
# unrunnable anywhere -- a dead instrument of the class CLAUDE.md section 3 records for the
# MySQL roster, where four harnesses printed a skip against a running server and a reader
# concluded the container had none. Repaired 2026-12-16; no assertion changed.
ROOT = os.path.abspath(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', '..'))

RECORD = 'tests/Feature/Commerce/Inv003StockCorrectionRecordTest.php'
SCREEN = 'tests/Feature/Commerce/Inv003StockHistoryScreenTest.php'

SERVICE = 'app/Services/StockCorrections.php'
MOVEMENT = 'app/Services/StockMovement.php'
HISTORY = 'app/Support/Commerce/StockHistory.php'
CONTROLLER = 'app/Http/Controllers/InventoryController.php'
PRODUCTS = 'app/Http/Controllers/ProductController.php'
SHOPIFY = 'app/Http/Controllers/ShopifyProductController.php'
INDEX_VIEW = 'resources/views/inventory/index.blade.php'
HISTORY_VIEW = 'resources/views/inventory/history.blade.php'

MUTANTS = [
 # ───────────────────────────────────────────────────────────────────── TENANCY
 ("the store comparison that is the whole tenancy control on the history handler",
  CONTROLLER,
  "        if ((int) $row->store_id !== $resolved) {",
  "        if (false) {",
  SCREEN, 'another_stores_product_is_refused_for_the_right_reason'),

 ("the store predicate on the correction read behind the screen",
  SERVICE,
  "        return DB::table(self::TABLE)\n            ->where('store_id', (int) $storeId)\n            ->where('product_id', (int) $productId)\n            ->orderByDesc('id')",
  "        return DB::table(self::TABLE)\n            ->where('product_id', (int) $productId)\n            ->orderByDesc('id')",
  SCREEN, 'another_stores_rows_are_not_on_this_stores_screen'),

 ("the store predicate on the movement read behind the screen",
  MOVEMENT,
  "        return DB::table(self::TABLE)\n            ->where('store_id', (int) $storeId)\n            ->where(function ($line) use ($productId, $ids) {",
  "        return DB::table(self::TABLE)\n            ->where(function ($line) use ($productId, $ids) {",
  SCREEN, 'another_stores_rows_are_not_on_this_stores_screen'),

 ("the store predicate on the per-line correction read",
  SERVICE,
  "        $query = DB::table(self::TABLE)\n            ->where('store_id', (int) $storeId)\n            ->where('product_id', (int) $productId);",
  "        $query = DB::table(self::TABLE)\n            ->where('product_id', (int) $productId);",
  RECORD, 'one_stores_corrections_are_invisible_to_another'),

 ("a correction with no store being refused rather than written untenanted",
  SERVICE,
  "        if (! is_numeric($storeId) || (int) $storeId <= 0) {",
  "        if (false) {",
  RECORD, 'a_correction_without_a_store_a_product_or_a_figure_is_refused'),

 # ────────────────────────────────────────────────── THE VARIANT ASYMMETRY
 ("the variant limb, without which a variant product's history is EMPTY",
  MOVEMENT,
  "                if ($ids !== []) {\n                    $line->orWhereIn('variant_id', $ids);\n                }",
  "                if (false) {\n                    $line->orWhereIn('variant_id', $ids);\n                }",
  SCREEN, 'a_variants_movement_is_on_the_screen'),

 ("the variant ids being READ and passed rather than left to default",
  CONTROLLER,
  "        $variants = DB::table('product_variants')\n            ->where('product_id', (int) $row->id)",
  "        $variants = DB::table('product_variants')\n            ->whereRaw('1 = 0')\n            ->where('product_id', (int) $row->id)",
  SCREEN, 'a_variants_movement_is_on_the_screen'),

 ("the variant's store coming from its PARENT product, not its own nullable column",
  SERVICE,
  "        self::record([\n            'store_id' => $product->store_id ?? null,\n            'product_id' => $product->id ?? null,\n            'variant_id' => $variant->id ?? null,",
  "        self::record([\n            'store_id' => $variant->store_id ?? null,\n            'product_id' => $product->id ?? null,\n            'variant_id' => $variant->id ?? null,",
  RECORD, 'a_variant_with_no_store_of_its_own_is_recorded_under_the_parent_products_store'),

 # ──────────────────────────────────────────────── WHAT THE ROW CLAIMS
 ("NULL staying NULL: a creation must not claim a prior figure of 0",
  SERVICE,
  "                'quantity_before' => isset($correction['quantity_before']) && is_numeric($correction['quantity_before'])\n                    ? (int) $correction['quantity_before']\n                    : null,",
  "                'quantity_before' => (int) ($correction['quantity_before'] ?? 0),",
  SCREEN, 'a_creation_does_not_claim_a_prior_figure_of_zero'),

 ("the no-change guard, which is what keeps the history readable",
  PRODUCTS,
  "            if (is_numeric($ssStockBefore) && (int) $ssStockBefore !== (int) ($product->product_stock ?? 0)) {",
  "            if (is_numeric($ssStockBefore)) {",
  RECORD, 'a_save_that_did_not_move_the_figure_records_nothing'),

 ("default denial on the vocabulary: an unknown word is refused, not coerced",
  SERVICE,
  "        if (! in_array($source, self::SOURCES, true) || ! in_array($event, self::EVENTS, true)) {",
  "        if (false) {",
  RECORD, 'an_unknown_source_or_event_is_refused_rather_than_coerced'),

 # THE SURVIVOR THAT MATTERED MOST, AND WHAT IT COST.
 #
 # This mutation -- the Shopify importer filing its corrections under the MERCHANT FORM's name --
 # survived every behaviour test in the slice, because the FIGURE it records is still right. The
 # merchant then reads "you typed this" where a channel import overwrote their count, and goes to
 # fix their own habits instead of their channel settings. It is the standing lesson of this slice
 # arriving in the slice's own code: a row that records the right number for the wrong reason reads
 # correct for ever. It could not be paired with a behaviour case -- the importers' HTTP doors are
 # not driven (egress) and the screen cases write their own corrections -- so the claim is now
 # asserted per writer, in BOTH directions, by the case named below, and this arm is what keeps
 # that assertion honest.
 ("WHICH CHANNEL overwrote the figure -- the one fact that tells a merchant what to do",
  SHOPIFY,
  "                                    \\App\\Services\\StockCorrections::SOURCE_SHOPIFY_IMPORT,\n                                    \\App\\Services\\StockCorrections::EVENT_PRODUCT_UPDATE,\n                                    (int) $ssShopifyStockBefore,",
  "                                    \\App\\Services\\StockCorrections::SOURCE_MERCHANT_FORM,\n                                    \\App\\Services\\StockCorrections::EVENT_PRODUCT_UPDATE,\n                                    (int) $ssShopifyStockBefore,",
  RECORD, 'each_absolute_writer_names_its_own_channel_and_no_other'),

 # ────────────────────────────────────────── THE TWO KINDS STAY APART
 ("the two kinds staying distinguishable in the assembler",
  HISTORY,
  "        foreach (StockCorrections::forProduct($storeId, $productId, $limit) as $correction) {\n            $rows[] = [\n                'kind' => self::KIND_CORRECTION,",
  "        foreach (StockCorrections::forProduct($storeId, $productId, $limit) as $correction) {\n            $rows[] = [\n                'kind' => self::KIND_MOVEMENT,",
  SCREEN, 'an_import_overwrite_names_the_channel_that_did_it'),

 # ─────────────────────────────────────────────── THE DOOR AND THE WAY IN
 ("the permission gate on the history screen",
  CONTROLLER,
  "        return MerchantPermissions::allows($user, self::PERMISSION, $storeId);",
  "        return true;",
  SCREEN, 'a_staff_member_without_the_permission_is_refused'),

 ("the way in to the history from the stock screen",
  INDEX_VIEW,
  "                                            <a class=\"ss-link\"\n                                               data-ss-history-link=\"{{ $product->id }}\"",
  "                                            <span class=\"ss-link\"\n                                               data-ss-history-nothing=\"{{ $product->id }}\"",
  SCREEN, 'the_stock_levels_screen_links_to_the_history'),

 ("the authoritative figure printed once at the top of the history, and its test seam",
  HISTORY_VIEW,
  "        <p class=\"ss-stat__hint\" data-ss-history-recorded=\"{{ $product->id }}\">",
  "        <p class=\"ss-stat__hint\" data-ss-history-nothing=\"{{ $product->id }}\">",
  SCREEN, 'the_products_own_figure_is_named_as_the_authoritative_one'),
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
