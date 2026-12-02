#!/usr/bin/env python3
"""
REVERT-AND-CONFIRM FOR `GAP-143` (a) / `S21.4`'s PREPARED CORRECTION
===================================================================

WHY THIS IS A SCRIPT AND NOT A TEST. The project's rule is stricter than "a failing test first":
after the work, break it and confirm the tests fail again, because a test that passes for the wrong
reason is the one that has actually bitten here. A mutation cannot live in the suite -- it would
have to edit application code while the suite runs -- so the evidence lives here, as `CLAUDE.md` §3
prescribes for evidence that cannot be a test.

WHAT IT PROVES. Eight mutations, one at a time, against
`tests/Unit/Commerce/SingleTaxApplicationTest` and
`tests/Feature/Commerce/TaxBandDoubleApplicationMeasurementTest`:

  M1  the jurisdiction tax taken on the GROSS line -- the shipped defect, reintroduced INSIDE the
      correction, which is the one mutation that matters most
  M2  `pricingIsInclusive` reading only `price_type` instead of the PAIR
  M3  the two readings of the merchant's configuration made identical (the owner's question erased)
  M4  an unexplainable basket answering a figure instead of `self_check => false`
  M5  the inclusive contained share computed exclusively (`r/100` rather than `r/(100+r)`)
  M6  `config('commerce.single_tax_application.enabled')` switched ON
  M7  the out-of-jurisdiction reading switched ON
  M8  a REAL `app/` file calling the prepared derivation -- the inertness census

MEASURED 2026-12-02 on `claude/w8-taxdouble`: **8 caught, 0 survived.**

PRECONDITIONS, stated because this script edits application code:
  * run it from a worktree with a CLEAN tree and NO OTHER `php artisan test` process in it;
  * it restores every file it touches and verifies the restore BY CHECKSUM, aborting with exit 3
    rather than leaving a mutated tree if a restore does not reproduce the original byte for byte;
  * it also aborts with exit 3 when a search string does not occur exactly once, which is the
    harness defect `CLAUDE.md` records as reporting the most dangerous possible result, "survived".

EXIT: 0 when every mutant was caught, 1 when any survived, 3 on a harness failure.
"""
import hashlib, os, pathlib, subprocess, sys

# bin -> Security -> Support -> tests -> the repository root.
ROOT = str(pathlib.Path(__file__).resolve().parents[4])
LOG = os.path.join(ROOT, "storage/logs/single-tax-application-mutations.txt")

SERVICE = "app/Support/Commerce/SingleTaxApplication.php"
CONFIG = "config/commerce.php"
VICTIM = "app/Services/OrderTotalReconciler.php"

MEASURE = "tests/Feature/Commerce/TaxBandDoubleApplicationMeasurementTest.php"
UNIT = "tests/Unit/Commerce/SingleTaxApplicationTest.php"

MUTANTS = [
    ("M1 jurisdiction tax taken on the GROSS line (the shipped defect, inside the correction)",
     SERVICE,
     "$jurisdictionTax += $lineNet * $jurisdictionRate / 100;",
     "$jurisdictionTax += $lineGross * $jurisdictionRate / 100;",
     [UNIT, MEASURE]),

    ("M2 pricingIsInclusive reads only price_type, not the PAIR",
     SERVICE,
     "return ($options['price_type'] ?? null) === 'inclusive'\n            && ($options['shop_price'] ?? null) === 'including';",
     "return ($options['price_type'] ?? null) === 'inclusive';",
     [UNIT, MEASURE]),

    ("M3 the two readings are made identical (the owner's question erased)",
     SERVICE,
     "$conditional = round($netGoods + $jurisdictionTax + $deliveryPrice - $couponPrice, 2);",
     "$conditional = round($grossGoods + $deliveryPrice - $couponPrice, 2);",
     [MEASURE, UNIT]),

    ("M4 an unexplainable basket answers a figure instead of refusing",
     SERVICE,
     "                $selfCheck = false;\n                $notes[] = 'a line named no product or no quantity, so this basket is not explained';",
     "                $notes[] = 'a line named no product or no quantity, so this basket is not explained';",
     [UNIT]),

    ("M5 the inclusive contained share computed exclusively (r/100 instead of r/(100+r))",
     SERVICE,
     "$lineContained = $lineGross * $embeddedRate / (100 + $embeddedRate);",
     "$lineContained = $lineGross * $embeddedRate / 100;",
     [MEASURE, UNIT]),

    ("M6 the corrected charge switched ON in config",
     CONFIG,
     "'enabled' => false,",
     "'enabled' => true,",
     [UNIT]),

    ("M7 the out-of-jurisdiction reading switched ON in config",
     CONFIG,
     "'jurisdiction_conditional_band' => false,",
     "'jurisdiction_conditional_band' => true,",
     [UNIT, MEASURE]),

    ("M8 a REAL app/ file calls the prepared derivation (the inertness census)",
     VICTIM,
     "    public function reconcile(array $components, $claimedTotal): array\n    {",
     "    public function reconcile(array $components, $claimedTotal): array\n    {\n        \\App\\Support\\Commerce\\SingleTaxApplication::isLanded();",
     [UNIT]),
]


def digest(path):
    with open(path, "rb") as fh:
        return hashlib.sha256(fh.read()).hexdigest()


def run(tests):
    cmd = ["php", "artisan", "test"] + tests
    proc = subprocess.run(cmd, cwd=ROOT, capture_output=True, text=True, timeout=1800)
    return proc.returncode, proc.stdout + proc.stderr


def main():
    out = []
    caught = survived = 0

    for name, rel, old, new, tests in MUTANTS:
        path = os.path.join(ROOT, rel)
        before = digest(path)
        src = open(path).read()

        n = src.count(old)
        if n != 1:
            print(f"HARNESS FAILURE: {name}: search string occurs {n} times in {rel}, expected 1")
            sys.exit(3)

        open(path, "w").write(src.replace(old, new, 1))
        after = digest(path)
        if after == before:
            print(f"HARNESS FAILURE: {name}: checksum unchanged, mutation did not apply")
            sys.exit(3)

        try:
            code, output = run(tests)
        finally:
            open(path, "w").write(src)
            if digest(path) != before:
                print(f"HARNESS FAILURE: {name}: restore left a different file")
                sys.exit(3)

        verdict = "CAUGHT" if code != 0 else "SURVIVED"
        if code != 0:
            caught += 1
        else:
            survived += 1

        summary = [l for l in output.splitlines() if l.strip().startswith(("Tests:", "FAILED", "⨯"))]
        out.append(f"{verdict}  {name}\n" + "\n".join("        " + s.strip() for s in summary[:8]))
        print(f"{verdict}  {name}")

    with open(LOG, "w") as fh:
        fh.write("\n\n".join(out) + f"\n\nCAUGHT {caught} / SURVIVED {survived}\n")
    print(f"\nCAUGHT {caught} / SURVIVED {survived}  -> {LOG}")
    sys.exit(1 if survived else 0)


if __name__ == "__main__":
    main()
