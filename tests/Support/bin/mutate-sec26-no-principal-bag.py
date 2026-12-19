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
  3. the `Route::has('guest.module.selection')` guard in the pricing view made unconditional ->
     the page is a 500 again and the replacement case must fail. THIS ARM WAS REWRITTEN, NOT
     RE-POINTED -- see the note below.
  4. the pricing VIEW reverts to `getAdminAllSetting()` -> the merchant's own currency marker
     renders on a public page and the no-disclosure half must fail.
  5. a no-argument call site added -> the census must fail and name the file. THE FIRST VERSION OF
     THIS MUTATION PLANTED THE CALL INSIDE A `/* */` COMMENT AND SURVIVED, which is the census
     working: it strips comments, because two of this helper's call "sites" are comments explaining
     that a view calls `getSuperAdminAllSetting()` instead. The mutation was wrong, not the gate --
     it now adds a real method.
  6. `GET /pricing` given `auth` -> the premise must fail, because the route would no longer reach
     the helper with no principal and the case would be measuring something else.
  7. the pricing CONTROLLER reverts to `getAdminAllSetting()`. DECLARED `survives`, and the note
     beside it is a finding: the controller's bag reaches nothing an anonymous visitor can observe,
     so the replacement case's captcha assertion cannot fail in either direction and arm 4 carries
     the whole claim on its own.

THREE ARMS NAMED A CASE THAT NO LONGER EXISTS, AND TWO OF THEM NAMED A CLAIM THAT NO LONGER EXISTS.
=================================================================================================
Until 2026-12-17 arms 3, 4 and 6 drove
`test_the_one_public_route_that_reaches_that_branch_is_a_500_for_everybody`. `GAP-480` CLOSED that
defect: the pricing page is no longer a 500, so the case was REPLACED -- not renamed -- by
`test_the_public_pricing_page_renders_without_disclosing_a_merchants_settings`, which asserts the
opposite status (200) plus the thing that matters (no merchant bag reaches a public page). The
shared driver's clean-source baseline turned that into a refusal rather than three silent survivors
(`mutate.py`, way 6), and the three were then NOT treated alike, because they were not alike:

  * ARM 6 IS A TRUE RE-POINT. Its subject is the premise *"`GET /pricing` carries no `auth`"*, and
    the replacement case asserts exactly that, in terms:
    `assertNotContains('auth', ...gatherMiddleware(), 'premise: `GET /pricing` gained `auth`...')`.
    Same claim, new home; only the filter moved.
  * ARMS 3 AND 4 WERE REWRITTEN. Their subject was the LATENCY claim -- *the page is a 500, so the
    disclosure cannot be read* -- and that claim is gone, correctly, because the page was fixed.
    Re-pointing them would have aimed a mutation written for one claim at another, which is
    `GAP-307`'s shape and the thing `CLAUDE.md` warns reads as verified. They now falsify the two
    regressions the replacement case's OWN failure messages name -- the Blade guard and the
    `getSuperAdminAllSetting()` swap -- so the roster measures the claim the file now makes. Arm 7
    was added in the same change because the swap has two halves (controller and view) and the
    replacement case asserts them with different assertions: the captcha config is controller-side,
    the `alphaCUR` marker is view-side, and one arm cannot tell which half regressed.

The global `getAdminAllSetting()` no-principal branch is still owner-gated and still pinned by arms
1 and 2; nothing here re-opens that.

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
# GAP-480 replaced the `500 for everybody` case with this one. See the docstring: arm 6 was
# re-pointed here and arms 3, 4 and 7 were written for what this case actually asserts.
PAGE = 'test_the_public_pricing_page_renders_without_disclosing_a_merchants_settings'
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
        name="3. the view's `Route::has('guest.module.selection')` guard is made unconditional, so "
             'the dead-route block renders and the public page is a 500 again',
        path=VIEW,
        old="@if(\\Illuminate\\Support\\Facades\\Route::has('guest.module.selection'))",
        new='@if(true)',
        test_file=TEST,
        filter=PAGE,
    ),
    Mutation(
        name='4. the pricing VIEW reverts to the merchant-shaped helper, so a public page prints '
             "a merchant's own currency -- the claim's view half",
        path=VIEW,
        old='    $admin_settings = getSuperAdminAllSetting();',
        new='    $admin_settings = getAdminAllSetting();',
        test_file=TEST,
        filter=PAGE,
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
        filter=PAGE,
    ),
    Mutation(
        name='7. the pricing CONTROLLER reverts to the merchant-shaped helper, so the captcha would '
             "be configured from a merchant's bag again -- the claim's controller half",
        path='app/Http/Controllers/HomeController.php',
        old='        $admin_settings = getSuperAdminAllSetting();',
        new='        $admin_settings = getAdminAllSetting();',
        test_file=TEST,
        filter=PAGE,
        # DECLARED SURVIVOR, MEASURED 2026-12-17, AND THE REASON IS A FINDING RATHER THAN AN
        # EQUIVALENCE. The controller's `$admin_settings` feeds exactly one thing -- the
        # `config(['captcha.secret' => ...])` block -- and that block is behind
        # `module_is_active('GoogleCaptcha')`, which on `GET /pricing` takes the no-slug, no-principal
        # path: no `storeSlug`/`slug` route parameter, `Auth::check()` false, `$user_id` null, so
        # `$user` stays empty and it returns FALSE. Not a weak fixture -- false for EVERY anonymous
        # visitor, in production too, so the branch is unreachable for the caller this case is about.
        # The test's own comment says the same thing about the secret ("only reaches output when the
        # GoogleCaptcha module is active, which it is not for an anonymous /pricing visitor"), which
        # is why the currency marker is what makes the view half testable.
        #
        # SO THE REPLACEMENT CASE'S CAPTCHA ASSERTION CANNOT FAIL IN EITHER DIRECTION, and this arm
        # is how that is now written down: `assertNotSame('alpha-RECAPTCHA-SECRET',
        # config('captcha.secret'))` is vacuous for an anonymous visitor. The GAP-480 swap's
        # controller half is therefore UNMEASURED, and the view half (arm 4) carries the whole
        # claim. Kept rather than deleted because `mutate.py`'s way (4) asserts a declared survivor
        # in both directions: the day something makes that branch reachable -- an active module, a
        # route-store on the page, the bag reaching output another way -- this arm goes CAUGHT and
        # the roster fails, which is the signal to re-read this note rather than to re-point it.
        expected='survives',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
