#!/usr/bin/env python3
"""
MUTATIONS FOR OWNER DECISION `J61` (`PRD-002`, `GAP-183`) — the business-type allowlist and the
product-template architecture.

The ruling: *"Authorize a configurable business-type allowlist and associated product-template
architecture. Do not invent an authoritative market taxonomy. Preserve extensibility and explicit
owner configuration."*

This project's TDD rule is stricter than the vendored skill's: after the fix, revert it and confirm
the test fails again. The skill's rule catches a test that never ran; ours catches a test that
passes for the wrong reason — which is the entire risk of a decision whose correct state is
"nothing happens". Nine of the twenty-one cases assert an ABSENCE, and an absence is also what a
mechanism that does nothing at all produces.

So the first mutation is the one that matters most: FILL the allowlist. If that is not caught, the
emptiness is an observation rather than a decision.

Run from the repository root:
    python3 tests/Support/bin/mutate-j61-business-type-allowlist.py
"""
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

UNIT = "tests/Unit/Catalogue/BusinessTypeAllowlistDecisionTest.php"
SURFACE = "tests/Feature/Catalogue/BusinessTypeTemplateSurfaceTest.php"
REGISTRY = "app/Support/Catalogue/BusinessTypeRegistry.php"
PARTIAL = "resources/views/product/partials/business-type-template.blade.php"

MUTATIONS = [
    # -----------------------------------------------------------------------------------------
    #  "Do not invent an authoritative market taxonomy" — the decision itself
    # -----------------------------------------------------------------------------------------
    Mutation(
        name="J61: invent a taxonomy, which is exactly what the ruling forbids",
        path="config/business_types.php",
        old="""    'types' => [
        // `J61`: "Do not invent an authoritative market taxonomy."
        //""",
        new="""    'types' => [
        'general_trade' => ['templates' => []],
        // `J61`: "Do not invent an authoritative market taxonomy."
        //""",
        test_file=UNIT,
        filter="test_the_allowlist_is_present_and_empty",
    ),
    Mutation(
        name="J61: a filled allowlist reaches the merchant's product form",
        path="config/business_types.php",
        old="""    'types' => [
        // `J61`: "Do not invent an authoritative market taxonomy."
        //""",
        new="""    'types' => [
        'general_trade' => ['templates' => ['basic' => ['fields' => ['size']]]],
        // `J61`: "Do not invent an authoritative market taxonomy."
        //""",
        test_file=SURFACE,
        filter="test_the_shipped_allowlist_is_empty",
    ),
    Mutation(
        name="J61: drop the clause from the config file, so the next reader has nothing stopping them",
        path="config/business_types.php",
        old="|    taxonomy. Preserve extensibility and explicit owner configuration.\"",
        new="|    (redacted). Preserve extensibility and explicit owner configuration.\"",
        test_file=UNIT,
        filter="test_the_config_file_records_the_owner_ruling_that_keeps_it_empty",
    ),

    # -----------------------------------------------------------------------------------------
    #  The allowlist is an allowlist — re-validated, name-checked, and refusing with a reason
    # -----------------------------------------------------------------------------------------
    Mutation(
        name="J61: trust the stored value instead of re-validating it, so a type the owner "
             "removed keeps being served",
        path=REGISTRY,
        old="        return self::isKnown($stored) ? (string) $stored : null;",
        new="        return is_string($stored) && $stored !== '' ? (string) $stored : null;",
        test_file=SURFACE,
        filter="test_a_type_removed_from_the_allowlist_stops_being_offered",
    ),
    Mutation(
        name="J61: drop the store predicate on the stored-type read",
        path=REGISTRY,
        old="""        $stored = Setting::query()
            ->where('store_id', (int) $storeId)
            ->where('name', (string) config('business_types.setting_name', 'business_type'))
            ->value('value');""",
        new="""        $stored = Setting::query()
            ->where('name', (string) config('business_types.setting_name', 'business_type'))
            ->value('value');""",
        test_file=SURFACE,
        filter="test_another_stores_chosen_type_does_not_reach_this_form",
    ),
    Mutation(
        name="J61: stop validating the configured type NAME, so it reaches a translation key, "
             "a form value and a stored setting",
        path=REGISTRY,
        old="            if (! is_string($type) || preg_match(self::NAME_PATTERN, $type) !== 1) {\n                continue;\n            }",
        new="            if (! is_string($type)) {\n                continue;\n            }",
        test_file=UNIT,
        filter="test_a_malformed_type_name_is_dropped",
    ),
    Mutation(
        name="J61: one refusal reason for two opposite facts",
        path=REGISTRY,
        old="""        if (self::resolved() === []) {
            return self::NONE_CONFIGURED;
        }

        return self::isKnown($type) ? '' : self::NOT_ON_THE_LIST;""",
        new="""        return self::isKnown($type) ? '' : self::NOT_ON_THE_LIST;""",
        test_file=UNIT,
        filter="test_the_refusal_distinguishes_an_empty_list_from_an_unknown_type",
    ),

    # -----------------------------------------------------------------------------------------
    #  The writer — built, gated, and closed while the list is empty
    # -----------------------------------------------------------------------------------------
    Mutation(
        name="J61: the writer stores whatever it is handed",
        path=REGISTRY,
        old="""        $reason = self::refusalFor($type);

        if ($reason !== '') {
            return $reason;
        }

        $name = (string) config('business_types.setting_name', 'business_type');""",
        new="""        $name = (string) config('business_types.setting_name', 'business_type');""",
        test_file=SURFACE,
        filter="test_the_writer_refuses_every_value_while_the_allowlist_is_empty",
    ),
    Mutation(
        name="J61: a refused write still overwrites the stored value",
        path=REGISTRY,
        old="""        $reason = self::refusalFor($type);

        if ($reason !== '') {
            return $reason;
        }

        $name = (string) config('business_types.setting_name', 'business_type');""",
        new="""        $reason = self::refusalFor($type);

        $name = (string) config('business_types.setting_name', 'business_type');""",
        test_file=SURFACE,
        filter="test_the_writer_stores_an_owner_configured_type",
    ),

    # -----------------------------------------------------------------------------------------
    #  The labels — a dotted key on a merchant's own screen
    # -----------------------------------------------------------------------------------------
    Mutation(
        name="J61: print the translation key when there is no translation",
        path=REGISTRY,
        old="""        if (app('translator')->has($key, null, false)) {
            return (string) __($key);
        }

        return ucwords(str_replace('_', ' ', $machineName));""",
        new="""        return (string) __($key);""",
        test_file=UNIT,
        filter="test_an_untranslated_type_renders_as_words_and_never_as_a_key",
    ),
    Mutation(
        name="J61: label a type that is not on the allowlist, so a refused value looks legitimate",
        path=REGISTRY,
        old="""        if (! self::isKnown($type)) {
            return '';
        }

        return self::humanisedOrTranslated('business_type.' . $type, (string) $type);""",
        new="""        return self::humanisedOrTranslated('business_type.' . $type, (string) $type);""",
        test_file=UNIT,
        filter="test_an_untranslated_type_renders_as_words_and_never_as_a_key",
    ),

    # -----------------------------------------------------------------------------------------
    #  The surface — renders nothing while empty, and really renders when filled
    # -----------------------------------------------------------------------------------------
    Mutation(
        name="J61: the template region renders unconditionally, giving a merchant an empty select",
        path=PARTIAL,
        old="@if ($ssBusinessType !== null && $ssTemplates !== [])",
        new="@if (true)",
        test_file=SURFACE,
        filter="test_neither_product_form_offers_a_template_while_the_allowlist_is_empty",
    ),
    Mutation(
        name="J61: the region appears for a store that has chosen no business type",
        path=PARTIAL,
        old="@if ($ssBusinessType !== null && $ssTemplates !== [])",
        new="@if ($ssBusinessType !== null || \\App\\Support\\Catalogue\\BusinessTypeRegistry::types() !== [])",
        test_file=SURFACE,
        filter="test_a_store_that_has_chosen_no_type_gets_no_region",
    ),
    Mutation(
        name="J61: the product create form drops the region entirely",
        path="resources/views/product/create.blade.php",
        old="                      @include('product.partials.business-type-template')\n",
        new="",
        test_file=SURFACE,
        filter="test_both_forms_offer_the_owners_template_once_one_is_configured",
    ),
    Mutation(
        name="J61: the product edit form drops the region entirely",
        path="resources/views/product/edit.blade.php",
        old="                        @include('product.partials.business-type-template')\n",
        new="",
        test_file=SURFACE,
        filter="test_both_forms_offer_the_owners_template_once_one_is_configured",
    ),
    Mutation(
        name="J61: the control's instruction is no longer associated with it",
        path=PARTIAL,
        old="'aria-describedby' => 'business_type_template-help'",
        new="'data-unused' => 'business_type_template-help'",
        test_file=SURFACE,
        filter="test_both_forms_offer_the_owners_template_once_one_is_configured",
    ),
    Mutation(
        name="J61: the Arabic form renders the English label",
        path=PARTIAL,
        old="__('Product template')",
        new="'Product template'",
        test_file=SURFACE,
        filter="test_the_arabic_form_carries_the_arabic_strings",
    ),

    # -----------------------------------------------------------------------------------------
    #  Extensibility — the half that makes every absence above an assertion
    # -----------------------------------------------------------------------------------------
    Mutation(
        name="J61: the registry serves nothing even when the owner HAS configured a type",
        path=REGISTRY,
        old="        return array_keys(self::resolved());",
        new="        return [];",
        test_file=UNIT,
        filter="test_an_owner_supplied_type_is_served_with_its_templates",
    ),
    Mutation(
        name="J61: a template carries no fields, so \"product template\" names nothing",
        path=REGISTRY,
        old="        return self::resolved()[$type][$template] ?? [];",
        new="        return [];",
        test_file=UNIT,
        filter="test_an_owner_supplied_type_is_served_with_its_templates",
    ),
    Mutation(
        name="J61: a malformed template body drops the TYPE as well, not just its templates",
        path=REGISTRY,
        old="            $out[$type] = self::templatesIn($body);",
        new="""            if (! is_array($body)) {
                continue;
            }

            $out[$type] = self::templatesIn($body);""",
        test_file=UNIT,
        filter="test_a_type_with_a_malformed_body_still_answers",
    ),
]

if __name__ == "__main__":
    sys.exit(run(MUTATIONS))
