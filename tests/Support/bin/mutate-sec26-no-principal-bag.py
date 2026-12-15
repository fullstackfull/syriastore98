#!/usr/bin/env python3
r"""
P01-LEDGER-SEC-26 CRITERION 1 — MUTATIONS FOR THE PIN, THE CENSUS AND THE REACHABILITY CLAIM.

`Sec26NoPrincipalSettingsBagTest` pins a DEFECT as it is rather than asserting it is absent, which
is the one shape where "the test passes" means least. So each of its three limbs is falsified.

  1. the helper's last branch is made to fail CLOSED -> the pin must fail. This is the mutation
     that matters most, because failing closed is the OBVIOUS repair and the row says in terms why
     it is the owner's: `defaultSetting()` seeds `storage_setting` for the super admin only, so
     "guessing it either breaks every image-existence check on a deployment where the lowest-id
     merchant held the row, or leaves the defect." The pin exists so that repair cannot land
     silently; this proves the pin notices.
  2. a `store_id` predicate added to the same read -> the "no store predicate at all" assertion
     must fail. That assertion is about the SHAPE of the defect (every store that merchant ever
     wrote, not one), and a test that could not tell the two apart would overstate it.
  3. the route `guest.module.selection` DEFINED -> the latency claim must fail. The pricing-page
     instance is latent only because the page is a 500; the day that route exists the disclosure
     is live on a public page, and the test has to say so rather than stay green.
  4. the pricing view's call to that undefined route removed -> the other half of the same claim
     must fail. Two halves, asserted separately, so neither failure reads as the other.
  5. a no-argument call site added -> the census must fail and name the file. THE FIRST VERSION OF
     THIS MUTATION PLANTED THE CALL INSIDE A `/* */` COMMENT AND SURVIVED, which is the census
     working: it strips comments, because two of this helper's call "sites" are comments explaining
     that a view calls `getSuperAdminAllSetting()` instead. The mutation was wrong, not the gate --
     it now adds a real method.
  6. `GET /pricing` given `auth` -> the premise must fail, because the route would no longer reach
     the helper with no principal and the case would be measuring something else.

Run from the repository root:
  python3 tests/Support/bin/mutate-sec26-no-principal-bag.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

HELPER = 'app/Helper/helper.php'
VIEW = 'resources/views/marketplace/pricing.blade.php'
ROUTES = 'routes/web.php'
TEST = 'tests/Feature/Security/Sec26NoPrincipalSettingsBagTest.php'

PIN = 'test_the_helper_with_no_principal_and_no_route_store_serves_the_lowest_id_merchant'
REACH = 'test_the_one_public_route_that_reaches_that_branch_is_a_500_for_everybody'
CENSUS = 'test_every_no_argument_caller_is_accounted_for'

LAST_BRANCH = """        } else {
            $settings = [];
            $user = User::where('type', 'admin')->first();
            $settings = Setting::where('created_by', $user->id)->pluck('value', 'name')->toArray();
            return withoutPageExposedCredentials($settings);
        }"""

MUTATIONS = [
    Mutation(
        name='1. the last branch fails CLOSED, which is the obvious repair the row says is the '
             "owner's -- the pin must notice",
        path=HELPER,
        old=LAST_BRANCH,
        new="""        } else {
            return [];
        }""",
        test_file=TEST,
        filter=PIN,
    ),
    Mutation(
        name='2. a store_id predicate is added to the same read, so the defect stops being '
             'platform-wide across that merchant\'s stores',
        path=HELPER,
        old="            $settings = Setting::where('created_by', $user->id)->pluck('value', 'name')->toArray();\n            return withoutPageExposedCredentials($settings);\n        }",
        new="            $settings = Setting::where('created_by', $user->id)->where('store_id', $user->current_store)->pluck('value', 'name')->toArray();\n            return withoutPageExposedCredentials($settings);\n        }",
        test_file=TEST,
        filter=PIN,
    ),
    Mutation(
        name='3. `guest.module.selection` is DEFINED, so the pricing page may render and the '
             'disclosure stops being latent',
        path=ROUTES,
        old="  Route::get('pricing', [HomeController::class, 'Pricing'])->name('apps.pricing');",
        new="  Route::get('pricing', [HomeController::class, 'Pricing'])->name('apps.pricing');\n  Route::get('ss-mutation-guest-module-selection', fn () => '')->name('guest.module.selection');",
        test_file=TEST,
        filter=REACH,
    ),
    Mutation(
        name="4. the pricing view stops calling the undefined route -- the claim's other half",
        path=VIEW,
        old="route('guest.module.selection')",
        new="route('apps.pricing')",
        test_file=TEST,
        filter=REACH,
    ),
    Mutation(
        name='5. a no-argument call site is added, so the census must fail and name the file',
        path='app/Http/Controllers/TaxController.php',
        old='class TaxController extends Controller\n{',
        new="class TaxController extends Controller\n{\n    private function ssMutationExtraCaller(): array { return getAdminAllSetting(); }\n",
        test_file=TEST,
        filter=CENSUS,
    ),
    Mutation(
        name='6. `GET /pricing` is given `auth`, so it no longer reaches the helper with no '
             'principal and the premise must refuse the case',
        path=ROUTES,
        old="  Route::get('pricing', [HomeController::class, 'Pricing'])->name('apps.pricing');",
        new="  Route::get('pricing', [HomeController::class, 'Pricing'])->middleware('auth')->name('apps.pricing');",
        test_file=TEST,
        filter=REACH,
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
