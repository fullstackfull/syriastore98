#!/usr/bin/env python3
"""
`GAP-143` (a) / `S21.4` -- WHAT THE PREPARED FIX ACTUALLY CHARGES, MEASURED THROUGH THE REAL CHECKOUT
====================================================================================================

WHY THIS IS A SCRIPT AND NOT A TEST. The fix is NOT LANDED: `CLAUDE.md` §2 reserves material changes
to prices to the owner, and the gap register says so for this row in as many words. So the only
honest way to show what it does is to apply it, measure, and put the tree back -- which cannot live
in the suite, because it edits application code while the suite runs.

WHAT IT PROVES. The two-line patch in
`docs/development/phase-4/PHASE-04-GAP-143-TAX-DOUBLE-APPLICATION.md` §6 -- stop adding `$tax_price`
to `$final_total` in `ApiController::cart_list` and in `Cart::cart_list_cookie`, because
`Product::ProductPrice()` has already applied the band -- produces, through
`POST {slug}/process-order` with `payment_type=cod`:

    2 x 100.00 @ 10% + 25.00 carriage    267.00  ->  245.00   (owed 245.00)
    3 x 50.00  @ 20% + 15.00 carriage    231.00  ->  195.00   (owed 195.00)
    inclusive, 2 x 100.00 @ 10% + 25.00  243.18  ->  225.00   (owed 225.00)

AND WHAT IT ALSO DOES, which is why the charge fix cannot land alone: it turns
`Gap143ShippingTaxOrderTotalsTest::test_the_stored_order_totals_reconcile_with_shipping_and_tax_present`
-- `GAP-143`'s OWN acceptance clause -- RED, because the row stops adding up once the tax is inside
`product_price`. MEASURED 2026-12-02: **10 failed, 18 passed**, and every one of the ten is a pin on
a figure this correction moves. The document's §7.2 names them.

PRECONDITIONS, stated because this script edits application code on a money path:
  * run it from a worktree with a CLEAN tree and NO OTHER `php artisan test` process in it;
  * it restores both files and verifies the restore BY CHECKSUM, aborting with exit 3 rather than
    leaving a patched tree if a restore does not reproduce the original byte for byte;
  * it aborts with exit 3 when an anchor does not occur exactly once;
  * NOTHING is committed in the patched state, and this script does not touch git.

EXIT: the suite's own exit code, or 3 on a harness failure. A non-zero suite exit is the EXPECTED
result -- the pins fire -- so read the report, not the code.
"""
import hashlib, os, pathlib, subprocess, sys

# bin -> Security -> Support -> tests -> the repository root.
ROOT = str(pathlib.Path(__file__).resolve().parents[4])
API = os.path.join(ROOT, "app/Http/Controllers/Api/ApiController.php")
CART = os.path.join(ROOT, "app/Models/Cart.php")
OUT = os.path.join(ROOT, "storage/logs/gap143-patch-charges-once.txt")

EDITS = [
    (API,
     "        if ($coupon_price == '') {\n"
     "            $final_total = $cart_final_price + $shipping_price + $tax_price;\n"
     "        } else {\n"
     "\n"
     "            $final_total = $cart_final_price - $coupon_price + $shipping_price + $tax_price;\n"
     "        }",
     "        if ($coupon_price == '') {\n"
     "            $final_total = $cart_final_price + $shipping_price;\n"
     "        } else {\n"
     "\n"
     "            $final_total = $cart_final_price - $coupon_price + $shipping_price;\n"
     "        }"),
    (CART,
     "            $final_total = $cart_final_price - $coupon_price + $shipping_price + ($is_inclusive_tax ? 0 : $tax_price);\n"
     "        } else {\n"
     "            $final_total = ($cart_final_price - $coupon_price) + $shipping_price + ($is_inclusive_tax ? 0 : $tax_price);",
     "            $final_total = $cart_final_price - $coupon_price + $shipping_price;\n"
     "        } else {\n"
     "            $final_total = ($cart_final_price - $coupon_price) + $shipping_price;"),
]

TESTS = [
    "tests/Feature/Commerce/TaxBandDoubleApplicationMeasurementTest.php",
    "tests/Feature/Commerce/Gap143ShippingTaxOrderTotalsTest.php",
]


def digest(path):
    with open(path, "rb") as fh:
        return hashlib.sha256(fh.read()).hexdigest()


originals = {}
for path, old, new in EDITS:
    src = open(path).read()
    if src.count(old) != 1:
        print(f"HARNESS FAILURE: {path}: anchor occurs {src.count(old)} times, expected 1")
        sys.exit(3)
    originals[path] = (src, digest(path))

try:
    for path, old, new in EDITS:
        src, before = originals[path]
        open(path, "w").write(src.replace(old, new, 1))
        if digest(path) == before:
            print(f"HARNESS FAILURE: {path}: checksum unchanged")
            sys.exit(3)
    print("patch applied (verified by checksum)")

    proc = subprocess.run(["php", "artisan", "test"] + TESTS,
                          cwd=ROOT, capture_output=True, text=True, timeout=1800)
    output = proc.stdout + proc.stderr
finally:
    for path, (src, before) in originals.items():
        open(path, "w").write(src)
        if digest(path) != before:
            print(f"HARNESS FAILURE: {path}: restore left a different file")
            sys.exit(3)
    print("patch reverted (verified by checksum)")

with open(OUT, "w") as fh:
    fh.write(output)
print(f"exit={proc.returncode}  -> {OUT}")
