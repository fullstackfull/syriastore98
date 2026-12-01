#!/usr/bin/env python3
"""Mutation run for GAP-440's two instruments and GAP-441's two.

A census that cannot fail is a list somebody typed, and a refutation that cannot fail is a hope.
Both of this slice's instruments make claims about source and about engine behaviour, so each claim
is mutated and the run reports whether the instrument noticed.

WHAT EACH MUTATION IS FOR, AND THE TWO THAT MATTER MOST:

  1. Powertranz stores a MINTED order_id instead of the provider's.
     This is the single change that would move a REFUTED rail back into the live family, and it is
     the change a reasonable person would make for consistency, because five siblings do exactly
     that. If nothing catches it, the refutation is worthless.

  2. A family rail acquires a replay guard.
     The opposite direction. When GAP-440 is eventually fixed, the census must redden and NAME the
     rail rather than quietly agreeing.

  3. Xendit starts clearing its session key (the MyFatoorah shape).
  4. MyFatoorah stops clearing its session key — so the refutation of ITS membership decays loudly.
  5. A new plan-order writer appears, undeclared.
  6. A declared rail's method is renamed away.

Run from the repository root. Every mutation is applied to a COPY, the test is run, and the file is
restored from the copy afterwards — never from git, so an unrelated working-tree change cannot be
destroyed by this script.

  python3 tests/Support/bin/mutate-gap440-plan-replay.py
"""

import os
import shutil
import subprocess
import sys
import tempfile

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..', '..'))

CENSUS = 'tests/Unit/Payments/PlanReturnReplayCensusTest.php'
DRIVE = 'tests/Feature/Security/PlanReturnReplayFamilyTest.php'
VOCAB = 'tests/Unit/Saas/PlanDurationEntitlementVocabularyTest.php'
LEGACY = 'tests/Feature/Saas/LegacyPlanDurationLosesTheEntitlementTest.php'
TAP = 'tests/Feature/Security/TapPlanReturnWithNoChargeIdTest.php'

# (label, target file, old, new, test path that must redden)
MUTATIONS = [
    (
        'Powertranz mints its own order_id, like its five siblings do',
        'app/Http/Controllers/PowertranzPaymentController.php',
        "$order->order_id = $response_data['OrderIdentifier'];",
        "$order->order_id = strtoupper(str_replace('.', '', uniqid('', true)));",
        CENSUS,
    ),
    (
        'Powertranz mints its own order_id — and the DRIVEN proof must see it too',
        'app/Http/Controllers/PowertranzPaymentController.php',
        "$order->order_id = $response_data['OrderIdentifier'];",
        "$order->order_id = strtoupper(str_replace('.', '', uniqid('', true)));",
        DRIVE,
    ),
    (
        'Tap acquires the replay guard (the GAP-440 fix landing)',
        'app/Http/Controllers/TapPaymnetController.php',
        # Anchored on the LINE AFTER the minted id, because the mint itself appears twice in this
        # file -- once in the initiator and once in the return. The mutation run reported
        # "CANNOT APPLY" rather than silently mutating the wrong one, which is the behaviour a
        # mutation script needs: an ambiguous anchor is a bug in the script, not a survivor.
        '$plan = Plan::find($request->plan);',
        '$this->refusePlanActivationReplay(\'Tap\', $request->tap_id);'
        '\n            $plan = Plan::find($request->plan);',
        CENSUS,
    ),
    (
        'MyFatoorah stops clearing its session key, so it joins the family',
        'app/Http/Controllers/MyFatoorahController.php',
        "$request->session()->forget('MyFatoorahSession');",
        "// mutated: the clear is gone",
        CENSUS,
    ),
    (
        'Xendit starts clearing its invoice session key',
        'app/Http/Controllers/XenditPaymentController.php',
        "$session = Session()->get('invoice');",
        "$session = Session()->get('invoice'); Session()->forget('invoice');",
        CENSUS,
    ),
    (
        'a new, undeclared plan-order writer appears',
        'app/Http/Controllers/PaystackPaymentController.php',
        '    public function paymentConfig()',
        '    public function aBrandNewPlanWriter()\n'
        '    {\n'
        '        $order = new PlanOrder();\n'
        '        $order->save();\n'
        '    }\n'
        '\n'
        '    public function paymentConfig()',
        CENSUS,
    ),
    # ---- GAP-440, the recogniser axis ---------------------------------------------------------
    (
        'GAP-440: a family rail gains an undeclared trait (the axis that was blind)',
        'app/Http/Controllers/TapPaymnetController.php',
        'class TapPaymnetController extends Controller\n{\n    use GuardsPlanActivation;',
        'class TapPaymnetController extends Controller\n{\n    use GuardsPlanActivation;\n'
        '    use \\App\\Http\\Controllers\\Concerns\\RefusesDeferredGateway;',
        CENSUS,
    ),
    (
        'GAP-440: Flutterwave loses its D-33 refusal, so the refutation stops holding',
        'app/Http/Controllers/FlutterwaveController.php',
        "$flutterwaveDeferred = $this->refuseDeferredGatewayPaidActivation('Flutterwave', $plan, $request->coupon, $pay_id);",
        '$flutterwaveDeferred = null;',
        CENSUS,
    ),

    # ---- GAP-440, the Tap free activation -----------------------------------------------------
    (
        # THE FIRST FORM OF THIS MUTATION SURVIVED, AND IT WAS THE MUTATION THAT WAS WRONG, NOT THE
        # TEST. It swapped the condition back to `isset(...)` and left `if (! $verified)` in place —
        # so with no `tap_id` the flag stayed false and the handler still refused. The pre-fix state
        # was the old condition AND the absence of a refusal; only the pair reproduces the defect,
        # which is why the refusal-removal mutation below is the load-bearing one. Recorded rather
        # than quietly re-anchored: a mutation that does not restore the defect it names would
        # otherwise read as coverage.
        'GAP-440 Tap: the pre-fix PAIR restored — old condition AND no refusal (the real defect)',
        'app/Http/Controllers/TapPaymnetController.php',
        '''            if (! $verified) {
                return redirect()->route('plan.index')->with('error', __(self::UNVERIFIABLE_TAP_RETURN));
            }''',
        '''            if (is_string($tapChargeId) && $tapChargeId !== '' && $tapSecretKey) {
                // mutated: the pre-fix shape, where an absent charge id skipped verification
            }''',
        TAP,
    ),
    (
        'GAP-440 Tap: the refusal is dropped, so an unverified return falls through to the write',
        'app/Http/Controllers/TapPaymnetController.php',
        '            if (! $verified) {',
        '            if (false) {',
        TAP,
    ),
    # DELIBERATELY NOT MUTATED: the `is_string($tapChargeId) && $tapChargeId !== ''` guard.
    #
    # Measured, and it SURVIVES alone — which is information rather than a gap, and the same
    # disposition `mutate-market004-survivors.py` records for its two `BuyMoreTheme()` guards.
    # Weakening it lets a null or an array past the first operand, and then `$tapSecretKey` is empty
    # (unconfigured) or `getCharge()` receives a non-string and raises "Array to string conversion",
    # which `HandleExceptions` turns into an `ErrorException` the method's own `catch` converts to
    # the same refusal. Every input refuses either way, so NO assertion about the outcome can tell
    # the two versions apart. The guard is KEPT because `GuardsPlanActivation::
    # existingPlanOrderForProviderTxn()` carries the identical non-scalar check with the identical
    # recorded reason (`?tap_id[]=x`), and because depending on a warning-to-exception conversion
    # for a money-path decision is worse than one cheap predicate — not because it changes an answer.

    (
        'GAP-440 Tap: the refusal stops naming itself, so a test could only see a 302',
        'app/Http/Controllers/TapPaymnetController.php',
        "with('error', __(self::UNVERIFIABLE_TAP_RETURN))",
        "with('error', 'something went wrong')",
        TAP,
    ),

    # ---- GAP-441 ------------------------------------------------------------------------------
    (
        'GAP-441: a fourth approved duration lands with no assignPlan() branch (the silent one)',
        'app/Models/Plan.php',
        "'Year' => 'Per Year',",
        "'Year' => 'Per Year',\n        'Week' => 'Per Week',",
        VOCAB,
    ),
    (
        'GAP-441: assignPlan() learns a word that is NOT approved',
        'app/Models/User.php',
        "if($plan->duration == 'Month')",
        "if($plan->duration == 'Monthly') { $this->plan_expire_date = "
        "Carbon::now()->addMonths(1)->isoFormat('YYYY-MM-DD'); }\n            "
        "elseif($plan->duration == 'Month')",
        VOCAB,
    ),
    (
        'GAP-441: assignPlan() starts honouring a legacy word — the DRIVEN half must see it',
        'app/Models/User.php',
        "if($plan->duration == 'Month')",
        "if($plan->duration == 'Monthly') { $this->plan_expire_date = "
        "Carbon::now()->addMonths(1)->isoFormat('YYYY-MM-DD'); }\n            "
        "elseif($plan->duration == 'Month')",
        LEGACY,
    ),
    (
        'GAP-441: the login predicate stops downgrading an empty expiry',
        'app/Support/Saas/SubscriptionLifecycle.php',
        'public static function recurringSubscriptionNeedsDowngrade(?User $user, ?CarbonImmutable $now = null): bool\n    {',
        'public static function recurringSubscriptionNeedsDowngrade(?User $user, ?CarbonImmutable $now = null): bool\n    {\n        if ($user instanceof User && (string) $user->plan_expire_date === \'\') { return false; }',
        LEGACY,
    ),
    (
        'a declared rail is renamed away',
        'app/Http/Controllers/CinetPayController.php',
        '    public function return_url(Request $request)',
        '    public function return_url_renamed(Request $request)',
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
    print('GAP-440 (replay family + Tap free activation) and GAP-441 — MUTATION RUN')
    print('=' * 92)

    # The instruments must be GREEN on the shipped tree, or a "caught" below means nothing.
    for path in (CENSUS, DRIVE, VOCAB, LEGACY, TAP):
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
            # Restore from the copy, preserving mtime: PHP has no compiled-template cache here, but
            # the project's own mutation tooling restores mtime for Blade and doing it uniformly
            # means this script is safe to extend to a view.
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
