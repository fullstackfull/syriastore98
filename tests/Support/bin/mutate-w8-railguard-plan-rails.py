#!/usr/bin/env python3
"""Mutation run for the three plan rails guarded on 2026-12-02 — `GAP-440`'s last members.

This is the project's stricter TDD rule mechanised: after the fix, put the defect back and confirm
the test fails again. A test that passes against the fix proves only that the fix is compatible
with it; a test that fails against the defect proves it measures the defect.

TWO MUTATIONS PER RAIL, AND BOTH ARE NEEDED, WHICH IS THE WHOLE POINT OF THIS FILE:

  1. **The guard is gone.** `if ($planActivationReplay !== null)` becomes `if (false)`, so the
     refusal is computed and discarded -- the pre-fix behaviour.

  2. **The guard stays and the REFERENCE is discarded.** `$order->txn_id` goes back to `''`, which
     is what all three handlers shipped. A guard keyed on a value the handler never records
     protects nothing, and this is NOT a hypothetical: measured on Tap on 2026-12-01, the whole
     replay suite stayed green at 23 passed with the guard in place and `txn_id` back at `''`,
     because the census that answers "the guard is keyed on something real" enumerated four
     hard-coded handler paths and the new rail was not one of them. That census now DERIVES its
     set from every file calling the guard, and mutation 2 is what proves the derivation works.

  3. **The guard refuses TOO MUCH.** Every case in the first group asserts that something did not
     happen, and all of them are satisfied by a handler that refuses everything — so one mutation
     per rail makes the guard fire on a reference it has never seen. On a payment return that means
     a merchant who paid gets nothing, which is not a lesser defect than admitting a replay.

  4. **The trait is gone from a guarded rail.** `PlanReturnReplayCensusTest` gained a live half when
     its family emptied: a rail that left by taking `GuardsPlanActivation` must still import it.
     Without that assertion the file's trait census became two empty arrays agreeing.

Run from the repository root. Every mutation is applied to a COPY, the test is run, and the file is
restored from the copy afterwards — never from git, so an unrelated working-tree change cannot be
destroyed by this script.

  python3 tests/Support/bin/mutate-w8-railguard-plan-rails.py
"""

import os
import shutil
import subprocess
import sys
import tempfile

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..', '..'))

RAILGUARD = 'tests/Feature/Security/PlanActivationRailguardTest.php'
REFERENCE = 'tests/Feature/Security/PlanActivationReplayGuardTest.php'
CENSUS = 'tests/Unit/Payments/PlanReturnReplayCensusTest.php'

CINETPAY = 'app/Http/Controllers/CinetPayController.php'
KHALTI = 'app/Http/Controllers/KhaltiPaymnetController.php'
XENDIT = 'app/Http/Controllers/XenditPaymentController.php'

# (label, target file, old, new, test path that must redden)
MUTATIONS = [
    # ---- 1. the guard is gone -----------------------------------------------------------------
    (
        'CinetPay: the replay refusal is computed and discarded (the pre-fix behaviour)',
        CINETPAY,
        'if ($planActivationReplay !== null) {',
        'if (false) {',
        RAILGUARD,
    ),
    (
        'Khalti: the replay refusal is computed and discarded (the pre-fix behaviour)',
        KHALTI,
        'if ($planActivationReplay !== null) {',
        'if (false) {',
        RAILGUARD,
    ),
    (
        'Xendit: the replay refusal is computed and discarded (the pre-fix behaviour)',
        XENDIT,
        'if ($planActivationReplay !== null) {',
        'if (false) {',
        RAILGUARD,
    ),

    # ---- 2. the guard stays and the reference is discarded ------------------------------------
    (
        'CinetPay: txn_id goes back to the empty string, so the guard looks up nothing',
        CINETPAY,
        '$order->txn_id = (string) $cinetpayReference;',
        "$order->txn_id = '';",
        REFERENCE,
    ),
    (
        'Khalti: txn_id goes back to the empty string, so the guard looks up nothing',
        KHALTI,
        '$order->txn_id = (string) $token;',
        "$order->txn_id = '';",
        REFERENCE,
    ),
    (
        'Xendit: txn_id goes back to the empty string, so the guard looks up nothing',
        XENDIT,
        '$order->txn_id         = (string) $xenditReference;',
        "$order->txn_id         = '';",
        REFERENCE,
    ),
    (
        # The same mutation against the BEHAVIOURAL instrument rather than the structural one.
        # Khalti is the only one of the three whose provider can be doubled, so it is the only
        # rail on which "the recorded reference is the one the guard finds" can be driven end to
        # end rather than read off the source.
        'Khalti: txn_id discarded — and the END-TO-END case must see it too, not just the census',
        KHALTI,
        '$order->txn_id = (string) $token;',
        "$order->txn_id = '';",
        RAILGUARD,
    ),

    # ---- 3. the OPPOSITE direction: the guard refuses too much --------------------------------
    #
    # ON A PAYMENT RETURN, REFUSING A MERCHANT WHO PAID IS AS MUCH A DEFECT AS ADMITTING A REPLAY,
    # and every case above would be satisfied by a handler that refuses everything. These three
    # make the first-arrival control do work: each one answers EVERY arrival with the
    # already-activated success, which is exactly what a guard firing on a reference it has never
    # seen looks like from the outside.
    (
        'CinetPay: the guard fires on every arrival, first ones included',
        CINETPAY,
        'if ($planActivationReplay !== null) {',
        "if (true) { return redirect()->route('plan.index')"
        "->with('success', __('Plan activated Successfully.')); }\n"
        '            if ($planActivationReplay !== null) {',
        RAILGUARD,
    ),
    (
        'Khalti: the guard fires on every arrival, first ones included',
        KHALTI,
        'if ($planActivationReplay !== null) {',
        "if (true) { return redirect()->route('plan.index')"
        "->with('success', __('Plan activated Successfully.')); }\n"
        '        if ($planActivationReplay !== null) {',
        RAILGUARD,
    ),
    (
        'Xendit: the guard fires on every arrival, first ones included',
        XENDIT,
        'if ($planActivationReplay !== null) {',
        "if (true) { return redirect()->route('plan.index')"
        "->with('success', __('Plan activated Successfully.')); }\n"
        '        if ($planActivationReplay !== null) {',
        RAILGUARD,
    ),

    # ---- 4. the trait is gone ------------------------------------------------------------------
    (
        'Khalti loses the GuardsPlanActivation import, which is a different edit from losing the call',
        KHALTI,
        'use \\App\\Http\\Controllers\\Concerns\\GuardsPlanActivation;',
        '// mutated: the trait import is gone',
        CENSUS,
    ),
]


def run(test_path):
    result = subprocess.run(
        ['php', 'artisan', 'test', test_path],
        cwd=ROOT, capture_output=True, text=True,
    )
    return result.returncode, result.stdout + result.stderr


def main():
    print('=' * 92)
    print('w8-railguard — CinetPay / Khalti / Xendit plan-return replay guards, MUTATION RUN')
    print('=' * 92)

    # The instruments must be GREEN on the shipped tree, or a "caught" below means nothing.
    for path in (RAILGUARD, REFERENCE, CENSUS):
        code, out = run(path)
        if code != 0:
            print('BASELINE RED: ' + path)
            print(out[-3000:])
            return 1
        print('  baseline green: ' + path)

    caught = 0
    survived = []

    for label, target, old, new, test_path in MUTATIONS:
        absolute = os.path.join(ROOT, target)

        with open(absolute) as handle:
            source = handle.read()

        if source.count(old) != 1:
            print('\nCANNOT APPLY: ' + label)
            print('  `' + old[:70] + '` occurs ' + str(source.count(old)) + ' times in ' + target)
            print('  The mutation must be unambiguous; re-read the file and re-anchor it.')
            survived.append(label + ' (not applicable)')
            continue

        backup = tempfile.mktemp(suffix='.php')
        shutil.copy2(absolute, backup)

        try:
            with open(absolute, 'w') as handle:
                handle.write(source.replace(old, new, 1))

            code, out = run(test_path)

            if code != 0:
                caught += 1
                print('\n  CAUGHT    ' + label)
                print('            by ' + test_path)
            else:
                survived.append(label)
                print('\n  SURVIVED  ' + label)
                print('            ' + test_path + ' stayed green')
        finally:
            shutil.copy2(backup, absolute)
            os.unlink(backup)

    print('\n' + '=' * 92)
    print('mutations: ' + str(len(MUTATIONS)) + '   caught: ' + str(caught)
          + '   survived: ' + str(len(survived)))

    for label in survived:
        print('  SURVIVED  ' + label)

    return 1 if survived else 0


if __name__ == '__main__':
    sys.exit(main())
