#!/usr/bin/env python3
"""
`P03-MP-01` §8 BULLET 8 — WOULD THE SUITE NOTICE IF THE DIRECTORY CHOICE STOPPED BEING HONOURED,
OR STOPPED BEING THE MERCHANT'S?

Two directions, and the second is the one that hurts a merchant rather than the platform. A
control that LOOKS like a choice and changes nothing is worse than no control: the merchant
believes they have left the public directory and they have not, and nothing fails.

  D1  the index stops honouring the excluded set -- the control renders, saves, reports itself in
      the panel, and the store is listed anyway.
  D2  the excluded set is read OLDEST-row-wins, the duplicate-row defect: a merchant who turned the
      setting off and back on stays out of the directory, on any store carrying duplicate
      `settings` rows, which this product really has (`Setting::putForStore()` / `P1-PLT-07`).
  D3  the panel's reader is inverted -- the merchant is shown the opposite of their own choice.
  D4  absence of a row reads as NOT LISTED, i.e. the default flips and every existing store leaves
      the directory on deploy. The quiet, catastrophic direction.
  D5  the falsy set shrinks to `'0'`, so a value a blanket settings writer could leave in the
      column stops being honoured by one reader and the two disagree.
  D6  the two readers are made to disagree the other way: `isListed()` keeps the full set while the
      index's fold accepts only `'0'`.
  D7  the ownership predicate goes from the door, so `getCurrentStore()`'s hardcoded literal `1`
      lets the platform operator unlist a real merchant's shop as that merchant's own setting.
  D8  the permission gate goes, so any signed-in user of the store can change it.
  D9  the value written becomes the caller's own bytes instead of a declared constant.
  D10 the store's OWN sitemap is made to 404 when it is excluded -- the misunderstanding the panel's
      wording exists to prevent, implemented.
  D11 the excluded store's pages are made `noindex`, the same misunderstanding at the other limb:
      "not in the directory" quietly becoming "not in search results".
  D12 the hidden `0` is deleted from the form, so an unchecked box posts nothing and a merchant can
      never leave the directory. The line a later tidy-up is most likely to remove.
  D13 the switch is hard-coded `checked`, so the tab shows every merchant as listed whatever they
      chose.

FOUR OF THE THIRTEEN SURVIVED THE FIRST RUN, and all four were findings rather than noise:

  D5  SURVIVED because the case read its expectations from `MEANS_NOT_LISTED` -- the constant under
      test. A test that takes its expectations from the thing it is testing cannot see the thing
      shrink. The spellings are now named literally AND the constant is asserted to hold exactly
      them, so both the rule and the set are pinned.
  D7  SURVIVED because it was pointed at the operator case, and the ternary's `$root !== null` limb
      already refuses a `super admin` -- so the mutant still refused the operator. What the
      ownership predicate actually defends is a merchant whose `current_store` names a store they
      do not own, which no case covered: `getCurrentStore()` reads that column and asks nothing
      about ownership. `test_a_current_store_naming_another_tenants_store_cannot_unlist_it` is the
      case that was missing, and D7 is pointed at it.
  D9  SURVIVES STILL, and it is an EQUIVALENT MUTANT rather than a gap: `boolean` admits only
      `true`, `false`, `1`, `0`, `'1'`, `'0'`, each of which arrives as the string `'1'` or `'0'`,
      which is exactly what `LISTED` and `NOT_LISTED` are. It is kept on the roster with the two
      constants' literal values now pinned in the test, so the equivalence breaks loudly if either
      is ever given a different value. Left as a permanent control, not deleted: CLAUDE.md's rule
      for two guards that make each other untestable is to assert each limb where it lives, and the
      validator is the limb that is really doing the work here.
  D11 SURVIVED on a SUBSTRING: `assertStringContainsString('index, follow', ...)` is satisfied by
      `noindex, follow`. The case now parses `<meta name="robots">` and compares it whole. This is
      the one that mattered most -- the mutant implemented exactly the misunderstanding the panel's
      wording exists to prevent, and the test read green.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

SERVICE = 'app/Support/Storefront/StorefrontDirectoryListing.php'
SITEMAP = 'app/Http/Controllers/Seo/PlatformSitemapController.php'
STORE_SITEMAP = 'app/Http/Controllers/Storefront/SitemapController.php'
VISIBILITY = 'app/Support/Storefront/StorefrontVisibility.php'
DOOR = 'app/Http/Controllers/Storefront/StorefrontDirectoryListingController.php'
PANEL = 'resources/views/setting/partials/storefront_visibility.blade.php'
SEO = 'app/Support/Storefront/StorefrontSeo.php'

TEST = 'tests/Feature/Seo/PlatformDirectoryListingTest.php'
PANEL_TEST = 'tests/Feature/Settings/DirectoryListingPanelTest.php'

MUTATIONS = [
    Mutation(
        name='D1 the index stops honouring the excluded set',
        path=SITEMAP,
        old="            ->when($excluded !== [], static fn ($query) => $query->whereNotIn('id', $excluded))\n",
        new="",
        test_file=TEST,
        filter='test_a_store_that_asked_not_to_be_listed_is_absent_from_the_index',
    ),
    Mutation(
        name='D2 the excluded set is read oldest-row-wins',
        path=SERVICE,
        old="                ->orderBy('id')\n                ->get(['store_id', 'value']) as $row",
        new="                ->orderByDesc('id')\n                ->get(['store_id', 'value']) as $row",
        test_file=TEST,
        filter='test_the_newest_row_wins_on_a_store_with_duplicates',
    ),
    Mutation(
        name='D3 the panel reader is inverted',
        path=VISIBILITY,
        old="        return StorefrontDirectoryListing::isListed((int) $this->store->id);",
        new="        return ! StorefrontDirectoryListing::isListed((int) $this->store->id);",
        test_file=TEST,
        filter='test_the_panels_reader_is_the_same_reader',
    ),
    Mutation(
        name='D4 absence of a row reads as not listed',
        path=SERVICE,
        old="        return $row === null || ! self::meansNotListed((string) $row->value);",
        new="        return $row !== null && ! self::meansNotListed((string) $row->value);",
        test_file=TEST,
        filter='test_premise_every_active_store_is_listed_when_nobody_has_asked',
    ),
    Mutation(
        name='D5 the falsy set shrinks to a single spelling',
        path=SERVICE,
        old="    public const MEANS_NOT_LISTED = ['0', 'off', 'false', 'no'];",
        new="    public const MEANS_NOT_LISTED = ['0'];",
        test_file=TEST,
        filter='test_the_two_readers_agree_about_every_stored_spelling',
    ),
    Mutation(
        name='D6 the two readers are made to disagree',
        path=SERVICE,
        old="        return array_values(array_keys(array_filter($live, static fn (string $value): bool => self::meansNotListed($value))));",
        new="        return array_values(array_keys(array_filter($live, static fn (string $value): bool => trim($value) === '0')));",
        test_file=TEST,
        filter='test_the_two_readers_agree_about_every_stored_spelling',
    ),
    Mutation(
        name='D7 the ownership predicate goes from the door',
        path=DOOR,
        old="            ? Store::withoutGlobalScopes()->whereKey($storeId)->where('created_by', $root)->first()",
        new="            ? Store::withoutGlobalScopes()->whereKey($storeId)->first()",
        test_file=TEST,
        filter='test_a_current_store_naming_another_tenants_store_cannot_unlist_it',
    ),
    Mutation(
        name='D8 the permission gate goes',
        path=DOOR,
        old="        if (! StoreSettingsAccess::permitsStoreScreen($user)) {",
        new="        if (false) {",
        test_file=TEST,
        filter='test_a_staff_member_without_the_settings_permission_is_refused',
    ),
    Mutation(
        name='D9 the stored value becomes the callers own bytes',
        path=DOOR,
        old="            $listed ? StorefrontDirectoryListing::LISTED : StorefrontDirectoryListing::NOT_LISTED,",
        new="            (string) $request->input('store_sitemap_listed'),",
        test_file=TEST,
        filter='test_the_stored_value_is_the_declared_constant_and_not_the_callers_bytes',
    ),
    Mutation(
        name='D10 the excluded stores own sitemap is made to 404',
        path=STORE_SITEMAP,
        old="        return response($this->toXml(StorefrontSitemapContents::entriesFor($store), $store), 200)",
        new="        abort_if(! \\App\\Support\\Storefront\\StorefrontDirectoryListing::isListed((int) $store->id), 404);\n\n        return response($this->toXml(StorefrontSitemapContents::entriesFor($store), $store), 200)",
        test_file=TEST,
        filter='test_the_excluded_stores_own_sitemap_still_answers',
    ),
    Mutation(
        name='D11 the excluded stores pages are made noindex',
        path=SEO,
        old="        $storeIsActive = (int) $this->store->is_active === 1;",
        new="        $storeIsActive = (int) $this->store->is_active === 1\n            && \\App\\Support\\Storefront\\StorefrontDirectoryListing::isListed((int) $this->store->id);",
        test_file=TEST,
        filter='test_the_excluded_stores_pages_are_still_indexable',
    ),
    Mutation(
        name='D12 the hidden zero is deleted from the form',
        path=PANEL,
        old='            <input type="hidden" name="store_sitemap_listed" value="0">\n',
        new="",
        test_file=PANEL_TEST,
        filter='test_the_hidden_zero_comes_before_the_checkbox_so_unlisting_is_expressible',
    ),
    Mutation(
        name='D13 the switch is hard-coded checked',
        path=PANEL,
        old='                :checked="$ssVisibility->isListedInPlatformDirectory()" />',
        new='                :checked="true" />',
        test_file=PANEL_TEST,
        filter='test_an_unlisted_store_is_shown_as_not_listed_with_the_switch_off',
    ),
]

if __name__ == '__main__':
    main(MUTATIONS)
