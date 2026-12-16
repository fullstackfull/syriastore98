#!/usr/bin/env python3
"""
`PRD-003` / `PRD-006` — THE MUTATION ROSTER FOR PER-PRODUCT CUSTOMISATIONS AND PRODUCT COLLECTIONS.

Every behaviour this slice added, reverted one at a time, to prove the test that covers it notices.
This project's TDD rule is stricter than the vendored skill's: the skill's rule catches a test that
never ran, ours catches a test that passes for the wrong reason — and this slice produced one of
those on its first run, recorded in `ProductCollectionCacheTest`, where the collision repro did not
collide because one query carried an `orderBy` and the other did not.

READ `mutate.py`'s docstring before adding to this list: it records the five ways a mutation run
lies, all five measured in this repository. The two that bite here are an anchor that no longer
matches (changes nothing, reads as "survived") and a `--filter` that names a Pest DISPLAY name
rather than a method (PHPUnit exits 0 selecting nothing, which is indistinguishable from a pass).

HOW TO RUN:  python3 tests/Support/bin/mutate-prd003-prd006-catalogue.py

ONE DECLARED SURVIVOR, at the end, with its equivalence argument beside it.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

RESOLVER = 'app/Services/ProductCollectionResolver.php'
CUSTOMISATIONS = 'app/Services/ProductCustomisations.php'
COLLECTION_CTRL = 'app/Http/Controllers/ProductCollectionController.php'
CUSTOMISATION_CTRL = 'app/Http/Controllers/ProductCustomisationController.php'
FIELD_TYPE = 'app/Support/Catalogue/CustomisationFieldType.php'
RULE = 'app/Support/Catalogue/CollectionRule.php'
SLOT = 'app/Support/Catalogue/CollectionSlot.php'

RESOLVER_TEST = 'tests/Feature/Commerce/ProductCollectionResolverTest.php'
ANSWER_TEST = 'tests/Feature/Commerce/ProductCustomisationAnswerTest.php'
CACHE_TEST = 'tests/Feature/Commerce/ProductCollectionCacheTest.php'
COLLECTION_SCREEN = 'tests/Feature/Merchant/ProductCollectionScreenTest.php'
CUSTOMISATION_SCREEN = 'tests/Feature/Merchant/ProductCustomisationScreenTest.php'
RULE_TEST = 'tests/Unit/Catalogue/CollectionRuleTest.php'
TYPE_TEST = 'tests/Unit/Catalogue/CustomisationFieldTypeTest.php'
DISPOSITION = 'tests/Unit/Commerce/PrdCustomisationAndCollectionsTest.php'
LANG_TEST = 'tests/Unit/Catalogue/CatalogueStringsAreTranslatedTest.php'
PERM_TEST = 'tests/Unit/Catalogue/CataloguePermissionNamesExistTest.php'
COLLECTION_LIST_VIEW = 'resources/views/product_collection/index.blade.php'

MUTATIONS = [
    # =============================================================================================
    # PRD-006 — TENANCY. `Product` is registered with `StoreScope` and is NOT in
    # `config/tenancy.php`'s `scoped_models`, so NOTHING is protecting these reads but the
    # predicates written out by hand. Each mutation below removes one of them.
    # =============================================================================================

    Mutation(
        name='PRD-006 the manual picker stops asking whose product it is',
        path=RESOLVER,
        old="        $owned = self::uncachedProducts()\n            ->where('products.store_id', (int) $storeId)",
        new="        $owned = self::uncachedProducts()",
        test_file=COLLECTION_SCREEN,
        filter='test_another_stores_product_cannot_be_put_in_a_collection',
    ),
    Mutation(
        name='PRD-006 the membership join drops its own store predicate',
        path=RESOLVER,
        old="                ->where('pcp.store_id', '=', $storeId);",
        new='                ;',
        test_file=RESOLVER_TEST,
        # THE FILTER MOVED, AND THE REASON IS A FINDING. Against
        # `test_a_planted_membership_row_cannot_pull_in_another_tenants_product` this mutation
        # SURVIVED: that case plants another tenant's PRODUCT, which the outer query's
        # `products.store_id` predicate already refuses, so the pivot's own column had no test.
        # The case below was written to give it one — a row whose three columns disagree.
        filter='test_a_membership_row_whose_own_store_id_disagrees_is_not_served',
    ),
    Mutation(
        name='PRD-006 a smart rule set is no longer wrapped in its own group',
        path=RESOLVER,
        old='            $query->where(function (Builder $group) use ($rules, $any) {\n                foreach ($rules as $rule) {',
        new='            $query->where(function (Builder $group) use ($rules, $any) {});\n            {\n                foreach ($rules as $rule) {',
        test_file=RESOLVER_TEST,
        filter='test_a_ruleless_smart_collection_still_cannot_leave_its_store',
        # DECLARED CAUGHT, and if it ever survives the grouping has stopped mattering, which would
        # mean an `orWhere` can escape the store predicate -- a cross-tenant read on a public page.
    ),
    Mutation(
        name='PRD-006 an unresolvable store opens the collection list instead of closing it',
        path=RESOLVER,
        old="        if (! self::isResolvableStore($storeId)) {\n            // Zero rows, not every row. An explicit call that cannot name its tenant must deny.\n            return $query->whereRaw('1 = 0');\n        }",
        new='',
        test_file=RESOLVER_TEST,
        filter='test_a_null_or_unparseable_store_resolves_nothing_rather_than_everything',
    ),
    Mutation(
        name='PRD-006 find() stops comparing the store',
        path=RESOLVER,
        old="        return ProductCollection::query()\n            ->where('product_collections.store_id', (int) $storeId)\n            ->where('product_collections.id', $key)",
        new="        return ProductCollection::query()\n            ->where('product_collections.id', $key)",
        test_file=RESOLVER_TEST,
        filter='test_find_refuses_another_stores_collection_by_id',
    ),
    Mutation(
        name='PRD-006 the writer takes the store from the FORM instead of the principal',
        path=COLLECTION_CTRL,
        old="        $collection = ProductCollection::create([\n            'store_id' => $storeId,",
        new="        $collection = ProductCollection::create([\n            'store_id' => (int) $request->input('store_id', $storeId),",
        test_file=COLLECTION_SCREEN,
        filter='test_a_posted_store_id_does_not_choose_the_store',
    ),
    Mutation(
        name='PRD-006 a rule may name another tenant row, so the edit form prints its name',
        path=RESOLVER,
        old="            $exists = DB::table($table)\n                ->where('id', $key)\n                ->where('store_id', (int) $storeId)\n                ->exists();",
        new="            $exists = DB::table($table)\n                ->where('id', $key)\n                ->exists();",
        test_file=COLLECTION_SCREEN,
        filter='test_a_rule_naming_another_stores_category_is_dropped',
    ),

    # =============================================================================================
    # PRD-006 — CORRECTNESS OF THE SELECTOR ITSELF
    # =============================================================================================

    Mutation(
        name="PRD-006 the LIKE loses its ESCAPE clause, so a merchant's `%` becomes a wildcard",
        path=RESOLVER,
        old='? $query->whereRaw($column . " LIKE ? ESCAPE \'" . CollectionRule::LIKE_ESCAPE . "\'", [$pattern])',
        new='? $query->whereRaw($column . " LIKE ?", [$pattern])',
        test_file=RESOLVER_TEST,
        filter='test_a_like_wildcard_in_a_rule_is_a_literal',
    ),
    Mutation(
        name='PRD-006 the escape character goes back to the backslash',
        path=RULE,
        old="    public const LIKE_ESCAPE = '!';",
        new="    public const LIKE_ESCAPE = '\\\\';",
        test_file=RULE_TEST,
        filter='test_the_escape_character_is_not_the_backslash',
    ),
    Mutation(
        name='PRD-006 a tag rule matches on a substring instead of a comma boundary',
        path=RESOLVER,
        old="            $group->where($column, $id)\n                ->orWhere($column, 'like', $id . ',%')",
        new="            $group->where($column, 'like', '%' . $id . '%')\n                ->orWhere($column, 'like', $id . ',%')",
        test_file=RESOLVER_TEST,
        filter='test_a_tag_rule_matches_on_a_comma_boundary_and_not_a_substring',
    ),
    Mutation(
        name='PRD-006 an unknown rule field reaches the SQL instead of being refused',
        path=RESOLVER,
        old="        if (! array_key_exists($field, CollectionRule::fields())) {\n            return $query->whereRaw('1 = 0');\n        }",
        new='',
        test_file=RULE_TEST,
        filter='test_every_declared_field_declares_the_operators_it_accepts',
        expected='survives',
        # DECLARED SURVIVOR, AND THE REASON IS THE POINT OF A DEFENCE IN DEPTH. This guard is the
        # SECOND of two: `CollectionRule::cleanOne()` already drops a rule whose field is not in
        # the vocabulary, at the point the merchant's form is read, so a stored rule set cannot
        # contain one and the unit test above stays green with this limb gone. The guard exists for
        # the OTHER caller -- a rule set written before a field was retired, or by a future API --
        # and for the raw-SQL census, which asks that a dynamic column name have a default denial
        # in front of it. If this is ever CAUGHT, a second path to `whereLike()` has appeared that
        # does not go through `clean()`, and that is worth reading rather than celebrating.
    ),

    # =============================================================================================
    # PRD-006 — THE THEME LINK
    # =============================================================================================

    Mutation(
        name='PRD-006 any slot string may be stored, not just a declared one',
        path=SLOT,
        old='        return in_array($token, self::all(), true) ? $token : null;',
        new='        return $token === \'\' ? null : $token;',
        test_file=COLLECTION_SCREEN,
        filter='test_an_unknown_slot_is_not_written',
    ),
    Mutation(
        name='PRD-006 a placement is read without checking the COLLECTION is still active',
        path=RESOLVER,
        old="                    ->where('product_collections.store_id', (int) $storeId)\n                    ->where('product_collections.status', 1);",
        new="                    ->where('product_collections.store_id', (int) $storeId);",
        test_file=RESOLVER_TEST,
        filter='test_a_placement_of_an_unpublished_collection_is_not_rendered',
    ),

    # =============================================================================================
    # PRD-006 — THE MODEL CACHE. Not a performance line: without the opt-out, two of a merchant's
    # collections show each other's products on a public page, because the caching package writes a
    # nested group's TYPE into the cache key and not its BOOLEAN.
    # =============================================================================================

    Mutation(
        name="PRD-006 the cache opt-out is removed, so an AND group and an OR group collide",
        path=RESOLVER,
        old="        return method_exists($query, 'disableModelCaching')\n            ? $query->disableModelCaching()\n            : $query;",
        new='        return $query;',
        test_file=CACHE_TEST,
        filter='test_the_resolver_answers_each_collection_with_its_own_products',
    ),

    # =============================================================================================
    # PRD-003 — THE COLOUR HALF, which was absent from BOTH existing vocabularies.
    # =============================================================================================

    Mutation(
        name='PRD-003 colour leaves the vocabulary again',
        path=FIELD_TYPE,
        old="    public const COLOUR = 'colour';",
        new="    public const COLOUR = 'textarea';",
        test_file=TYPE_TEST,
        filter='test_colour_is_in_the_vocabulary',
    ),
    Mutation(
        name='PRD-003 the American spelling stops being aliased',
        path=FIELD_TYPE,
        old="        'color' => self::COLOUR,",
        new='',
        test_file=TYPE_TEST,
        filter='test_the_american_spelling_normalises_to_the_canonical_token',
    ),
    Mutation(
        name='PRD-003 an unknown type defaults to text instead of being refused',
        path=FIELD_TYPE,
        old="        return in_array($token, self::ORDER, true) ? $token : null;",
        new="        return in_array($token, self::ORDER, true) ? $token : self::TEXT;",
        test_file=CUSTOMISATION_SCREEN,
        filter='test_an_unknown_type_is_refused_rather_than_defaulted',
    ),
    # TWO MUTATIONS, BECAUSE THERE ARE TWO CALL SITES AND THE FIRST DRAFT CONFLATED THEM.
    # `RichText::cssColor()` is called once on the ANSWER path (`cleanValue()`) and once on the
    # OPTIONS path (`cleanOptions()`). The first draft mutated the answer path and filtered on an
    # OPTIONS test, which SURVIVED -- a mutation pointed at the wrong test proves nothing, and the
    # roster said so. Each path now has its own mutation and its own test.
    Mutation(
        name='PRD-003 an ANSWER colour is judged by a rule of its own instead of the shared one',
        path=FIELD_TYPE,
        old='            return RichText::cssColor($value);',
        new='            return $value;',
        test_file=ANSWER_TEST,
        filter='test_a_colour_answer_is_stored_in_one_casing',
    ),
    Mutation(
        name='PRD-003 an OPTION colour is judged by a rule of its own instead of the shared one',
        path=FIELD_TYPE,
        old='                ? RichText::cssColor(is_string($rawValue) ? $rawValue : \'\')',
        new='                ? (is_string($rawValue) ? $rawValue : null)',
        test_file=CUSTOMISATION_SCREEN,
        filter='test_a_colour_with_no_options_is_refused_by_reason',
    ),

    # =============================================================================================
    # PRD-003 — PRODUCT-LEVEL RATHER THAN ORDER-LEVEL, which is the other half of the requirement.
    # =============================================================================================

    Mutation(
        name='PRD-003 an answer is keyed on the field alone, so two basket lines share one',
        path=CUSTOMISATIONS,
        old="            [\n                'cart_id' => (int) $cartId,\n                'customisation_id' => (int) $field->id,\n            ],",
        new="            [\n                'customisation_id' => (int) $field->id,\n            ],",
        test_file=ANSWER_TEST,
        filter='test_two_products_in_one_basket_each_carry_their_own_answers',
    ),
    Mutation(
        name='PRD-003 the answer stops snapshotting its label, so a rename rewrites history',
        path=CUSTOMISATIONS,
        old="                'label_snapshot' => (string) $field->label,",
        new="                'label_snapshot' => null,",
        test_file=ANSWER_TEST,
        filter='test_renaming_a_field_does_not_rewrite_a_past_answer',
    ),
    Mutation(
        name='PRD-003 the length ceiling counts bytes, so Arabic is refused at half the length',
        path=CUSTOMISATIONS,
        old='mb_strlen($clean)',
        new='strlen($clean)',
        test_file=ANSWER_TEST,
        filter='test_the_length_ceiling_counts_characters_and_not_bytes',
    ),
    Mutation(
        name='PRD-003 deleting a field erases the answers past orders gave',
        path=CUSTOMISATION_CTRL,
        old="        $field->values()->whereNull('order_id')->whereNotNull('cart_id')->delete();",
        new='        $field->values()->delete();',
        test_file=CUSTOMISATION_SCREEN,
        filter='test_deleting_a_field_keeps_the_answers_already_on_orders',
    ),

    # =============================================================================================
    # PRD-003 — TENANCY, at the `{product}` door and at the field door behind it.
    # =============================================================================================

    Mutation(
        name="PRD-003 the product is resolved without asking whose it is",
        path=CUSTOMISATION_CTRL,
        old="        return Product::query()\n            ->where('products.store_id', $storeId)\n            ->where('products.id', $key)",
        new="        return Product::query()\n            ->where('products.id', $key)",
        test_file=CUSTOMISATION_SCREEN,
        filter='test_a_field_cannot_be_added_to_another_stores_product',
    ),
    Mutation(
        name='PRD-003 the field is resolved by id alone, behind a product that IS the callers',
        path=CUSTOMISATION_CTRL,
        old="        return ProductCustomisation::query()\n            ->where('product_customisations.store_id', (int) $product->store_id)\n            ->where('product_customisations.product_id', (int) $product->id)\n            ->where('product_customisations.id', $key)",
        new="        return ProductCustomisation::query()\n            ->where('product_customisations.id', $key)",
        test_file=CUSTOMISATION_SCREEN,
        filter='test_another_stores_field_cannot_be_edited_even_with_the_right_product',
    ),
    Mutation(
        name='PRD-003 the cart-to-order sweep stops filtering by store',
        path=CUSTOMISATIONS,
        old="        foreach (ProductCustomisationValue::query()\n            ->where('store_id', (int) $storeId)",
        new="        foreach (ProductCustomisationValue::query()",
        test_file=ANSWER_TEST,
        filter='test_another_tenants_basket_lines_are_not_swept_into_this_order',
    ),

    # =============================================================================================
    # THE GATES, THE PRD-004 EXCLUSION AND THE BILINGUAL RATCHET
    # =============================================================================================

    Mutation(
        name='the permission gate is removed from the collections list',
        path=COLLECTION_CTRL,
        old="        if (! $user || ! $user->isAbleTo($permission)) {",
        new='        if (false) {',
        test_file=COLLECTION_SCREEN,
        filter='test_the_platform_operator_is_refused_and_the_reason_says_permission',
    ),
    Mutation(
        name='the customisation screen gains an operator limb, which writes into store 1',
        path=CUSTOMISATION_CTRL,
        old="        if (! $user || ! $user->isAbleTo($permission)) {",
        new="        if (! $user || (strtolower(trim((string) $user->type)) !== 'super admin' && ! $user->isAbleTo($permission))) {",
        test_file=CUSTOMISATION_SCREEN,
        filter='test_the_platform_operator_is_refused_and_the_reason_says_permission',
    ),
    Mutation(
        # STILL A LIVE MUTATION AFTER `PRICE-003`, AND THAT IS THE INTERESTING PART. The census
        # it drives used to assert that NO customisation table could hold a price; it now asserts
        # that exactly TWO columns do, named exactly `surcharge`. So this mutation -- which adds a
        # THIRD, called `price` -- is caught by the inverted assertion just as it was by the
        # original one, and the only thing that had to change is the method's name. A roster entry
        # that had been deleted along with the old claim would have taken the proof with it.
        name='PRD-004 a THIRD price column appears on a customisation table',
        path='database/migrations/2026_12_05_000200_create_product_customisation_tables.php',
        old="            $table->unsignedInteger('max_length')->nullable();",
        new="            $table->unsignedInteger('max_length')->nullable();\n            $table->decimal('price', 10, 2)->nullable();",
        test_file=DISPOSITION,
        filter='test_only_the_two_prd003_tables_carry_the_price_prd004_asked_for',
    ),
    Mutation(
        name='a user-visible string loses its Arabic entry, so the Arabic page renders English',
        path='resources/lang/ar.json',
        old='"Add Collection": "إضافة مجموعة",',
        new='',
        test_file=LANG_TEST,
        filter='test_every_string_these_screens_show_has_an_entry_in_both_language_files',
    ),

    # =============================================================================================
    # THREE FOUND BY REVIEW RATHER THAN BY A TEST, which is why each has a mutation of its own:
    # none of them was caught by anything in this roster's first run.
    # =============================================================================================

    # THE ONE THAT MADE BOTH SCREENS UNREACHABLE. `index` gated on 'Manage Product'; the product's
    # permission vocabulary (Utility::addNewData()'s two arrays) has 'Manage Products' and no
    # singular, so isAbleTo() answered false for every merchant alive. The screen tests could not
    # see it: SecurityTestCase::grantPermission() does Permission::firstOrCreate(['name' => $p]),
    # so it CREATES whatever name it is handed and the gate passes against a misspelling in both
    # directions. Only a census against the vocabulary can refuse it.
    Mutation(
        name='a gate names a permission that does not exist, so the screen refuses every merchant',
        path=COLLECTION_CTRL,
        old="        if ($refusal = $this->refuseUnless('Manage Products')) {",
        new="        if ($refusal = $this->refuseUnless('Manage Product')) {",
        test_file=PERM_TEST,
        filter='test_every_gate_these_screens_use_names_a_permission_that_exists',
    ),

    # THE DESTINATION OF THE CART -> ORDER MOVE. The row predicate stops another store's answers
    # being swept up; it says nothing about the order they are swept ONTO. `Order` has no scope and
    # no allowlist entry, so without this limb store A's answers could carry store B's order id.
    Mutation(
        name="the cart -> order move stops checking that the order is this store's",
        path=CUSTOMISATIONS,
        old="        if (! $ownsOrder) {",
        new='        if (false) {',
        test_file=ANSWER_TEST,
        filter='test_an_order_belonging_to_another_store_is_refused',
    ),

    # AND THE TABLE MAP THAT PREDICATE IS BUILT FROM. `rulesNamingOwnRows()` writes
    # `DB::table($table)->where('store_id', ...)`, so a map entry naming a table without that
    # column is both an SQL error on save and a row with no tenant column to filter on. `migrations`
    # is the control because it certainly has no `store_id` -- `product_variants` was tried first
    # and the mutation SURVIVED, because that table does carry one.
    Mutation(
        name='a rule references a table with no store_id, so the ownership check cannot be written',
        path=RULE,
        old="            'tag_id' => 'tags',",
        new="            'tag_id' => 'tags',\n            'mutant_field' => 'migrations',",
        test_file=RESOLVER_TEST,
        filter='test_every_table_a_rule_can_reference_carries_a_store_id_column',
    ),

    # AND THE SAME DEFECT IN A VIEW, WHICH IS QUIETER THAN IN A HANDLER. `@permission` is
    # Laratrust's directive and resolves through isAbleTo() exactly as the gate does, so a name the
    # product does not define hides the control forever, for every merchant, with no error and no
    # log line -- and a render test asserting HTTP 200 photographs a valid page with one button
    # missing. `'Create Product'` is the singular here and it IS correct ('Create Product' is in
    # the vocabulary while 'Manage Product' is not, which is exactly why a reader cannot guess).
    Mutation(
        name='a view gates a button on a permission that does not exist, so it never renders',
        path=COLLECTION_LIST_VIEW,
        old="    @permission('Create Product')",
        new="    @permission('Create Products')",
        test_file=PERM_TEST,
        filter='test_every_gate_these_screens_use_names_a_permission_that_exists',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
