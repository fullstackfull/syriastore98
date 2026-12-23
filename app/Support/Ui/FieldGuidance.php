<?php

namespace App\Support\Ui;

/**
 * `P02-D9` / `P02-I2` / `P02-I4` / `P02-I5` — ONE SENTENCE PER FIELD, NOT ONE PER FORM.
 * =================================================================================================
 *
 * The four rows all end in the same next action: *extend contextual field help to the remaining
 * merchant forms*. Measured by `Tests\Support\Ui\MerchantFormCensus` against the booted route
 * table, "the remaining" was **123 of 150** merchant form views. Writing a bespoke sentence for
 * every field of every one of those forms would be three hundred strings in two languages, and
 * CLAUDE.md's own warning about the `xss` strip applies to copy as much as to code: the failure
 * mode of a help sweep is FILLER — a hint that restates the label, which costs a merchant a line
 * of reading and gives nothing back.
 *
 * So the unit of copy here is the FIELD, not the form. `name` appears on **43** of the uncovered
 * views; it gets one sentence, written once, reviewed once, translated once, and reused. A later
 * form that has a `name` field is covered the moment it writes `<x-ss.field-help for="name" />`.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT MAKES A SENTENCE WORTH SHOWING, and it is the rule every entry below is held to
 * -------------------------------------------------------------------------------------------------
 *
 *   1. IT SAYS SOMETHING THE LABEL DOES NOT. "Name — the name" is filler. What a merchant does not
 *      know from the label is WHERE the value shows up, WHO sees it, and whether it can be changed
 *      later. Those are the three things these sentences carry.
 *   2. IT IS TRUE OF EVERY FORM THAT USES IT. A generic entry may not claim something that holds
 *      for one entity and not another — `name` may not say "shoppers see it", because a warehouse
 *      name is internal. Where the generic sentence would be WRONG rather than merely vague, the
 *      form gets an entry in `OVERRIDES` instead, keyed `<view>::<field>`.
 *   3. IT IS ONE SENTENCE, OR TWO SHORT ONES. `I4`'s requirement is "SHORT task-oriented
 *      instructions"; a paragraph in a form is a different defect from no help at all.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE ASSOCIATION IS STILL THE CALLER'S HALF
 * -------------------------------------------------------------------------------------------------
 *
 * This class only supplies TEXT. `components/ss/field-help.blade.php` renders it with the id
 * `<field>-help`, and the control must carry `aria-describedby="<field>-help"` — which is `P02-I5`,
 * the requirement that guidance be reachable by assistive technology rather than merely present.
 * `MerchantFormGuidanceCoverageTest` asserts BOTH directions per view: a hint nothing references
 * is decoration, and an `aria-describedby` pointing at nothing is worse than silence, because a
 * screen reader announces neither while the markup looks complete.
 *
 * TRANSLATION. The keys are the English sentences, so `__()` resolves them through
 * `resources/lang/{ar,en}.json` exactly as every other string in this admin does, and
 * `TranslationFileIntegrityTest` fails on a one-sided key. The sentences are NOT translated here:
 * `for()` returns the raw key and the component calls `__()`, so a census over this file reads the
 * copy rather than a function call.
 */
final class FieldGuidance
{
    /**
     * Field name => the sentence, in English, as the translation key.
     *
     * Ordered as a merchant meets them: identity, then presentation, then placement, then people.
     */
    public const GUIDANCE = [
        // Identity
        'name' => 'The name this appears under in the lists and menus of your admin. You can change it later.',
        'title' => 'The heading a reader sees first. Keep it short enough to read in a list.',
        'slug' => 'The part of the web address after your domain. Use letters, numbers and hyphens. Changing it changes the link, so anyone who saved the old one will not arrive.',
        'code' => 'A short code you choose, used where a full name does not fit. It must be unique.',
        'symbol' => 'The sign shown next to an amount, such as the one before or after the number on a price.',
        'topic' => 'The question as a shopper would ask it. The answer goes in the field below.',
        'page_name' => 'The page title a reader sees, and the name you will find it under in your list of pages.',
        'page_slug' => 'The part of the web address after your domain. Use letters, numbers and hyphens. Changing it changes the link, so anyone who saved the old one will not arrive.',
        'cost' => 'What the shopper pays for this delivery method, in your shop\'s currency. Enter 0 to make it free.',
        'city' => 'The name of the city as shoppers will see it when they choose their address.',
        'state' => 'The name of the state as shoppers will see it when they choose their address.',
        'subject' => 'The first line a reader sees in their inbox, before they open the message.',

        // Presentation
        'description' => 'Shown wherever this record is presented in full. Plain sentences read best.',
        'short_description' => 'The summary shown in lists and previews, where the full text does not fit.',
        'metakeyword' => 'Words a search engine may use to understand the page. Separate them with commas; they are not shown to shoppers.',
        'metadesc' => 'The sentence a search engine shows under your link in its results. It is not shown on the page itself.',
        'metaimage' => 'The picture shown when your link is shared on a social network or a messaging app.',

        // Placement
        'status' => 'Turn this off to keep the record for your own reference without it being used anywhere in your shop. Nothing is deleted.',
        'trending' => 'Turn this on to include this one wherever your shop offers a trending list. It does not change where else it appears.',
        'category_id' => 'Decides where this appears for a shopper browsing by category. You can move it later.',
        'country_id' => 'Pick the country first: the states below are the ones that belong to it.',
        'country' => 'Pick the country first: the states below are the ones that belong to it.',
        'state_id' => 'The states offered here belong to the country chosen above. Leave it empty to cover the whole country.',
        'priority' => 'When more than one rule could apply, the lower number is used first.',

        // People
        'email' => 'Where this person receives messages from your shop, and the address they sign in with. It must not already be in use.',
        'password' => 'Choose one that is long and hard to guess. Give it to the person directly rather than by email, and ask them to change it after they sign in.',
        'first_name' => 'The first name this person gave when they wrote to you. It is how you will find their message in the list.',
        'last_name' => 'Shown with the first name wherever this message is listed.',
    ];

    /**
     * `<context>::<field>` => the sentence, where the generic one above would be WRONG here.
     *
     * An override exists only where the generic sentence makes a CLAIM THAT IS FALSE on this form,
     * never to make one form's copy nicer than another's. Each is listed with the reason.
     *
     * THE CONTEXT IS PASSED BY THE CALLER, NOT INFERRED FROM THE VIEW PATH, and that is a
     * correction made while writing this: inside a Blade component render `$__env->getPath()` is
     * the COMPONENT'S own path, not the caller's, so a path-keyed override would have matched
     * nothing and the generic sentence would have been served everywhere -- silently, because a
     * sentence is still rendered. An explicit `context="currency"` prop has no such failure mode,
     * and `MerchantFormGuidanceCoverageTest` asserts that every context used by a view is one
     * this class defines.
     */
    public const OVERRIDES = [
        'city-form::state_id' => 'The state this city belongs to. The list follows the country chosen above.',
        'city-form::state' => 'The state this city belongs to. The list follows the country chosen above.',
        'state-form::country_id' => 'The country this state belongs to.',
        'state-form::country' => 'The country this state belongs to.',
        'profile::mobile' => 'Include the country code, so you can be reached from anywhere.',
        'profile::email' => 'The address you sign in with, and where messages about your account arrive. It must not already be in use.',
        'contact::subject' => 'What the message is about, as the person wrote it.',
        'contact::email' => 'The address to reply to. Correct it only if the person mistyped it.',
        // A warehouse is internal: no shopper ever sees its name or code.
        'warehouse::name' => 'Only you and your team see this. Use the name your staff would say out loud, such as the branch or the street.',
        'warehouse::code' => 'A short code you choose for this warehouse, such as DAM-1. Leave it empty if your team does not use codes.',

        // A tax rule's priority decides which of several matching rules is applied.
        'tax-rule::priority' => 'When a sale matches more than one tax rule, the lower number is applied first.',

        // A currency code is an ISO code, not a free choice.
        'currency::code' => 'The three-letter ISO code, such as SYP or USD. Payment providers and your reports match on this, so it must be exact.',

        // A language code is a locale, and getting it wrong leaves a merchant with an empty language.
        'language::code' => 'The short locale code, such as ar or en. It names the folder your translations live in, so it cannot be changed afterwards.',


        // A store's own name is shopper-facing, which the generic `name` may not claim.
        'store::name' => 'Shoppers see this on the shop itself, and it is used in your order documents. You can change it later.',

    ];

    /**
     * The sentence for a field, or null when none is registered.
     *
     * The context-specific override wins when a context is given.
     */
    public static function for(string $field, ?string $context = null): ?string
    {
        if ($context !== null && isset(self::OVERRIDES[$context . '::' . $field])) {
            return self::OVERRIDES[$context . '::' . $field];
        }

        return self::GUIDANCE[$field] ?? null;
    }

    /** Every context `OVERRIDES` defines, so a caller's typo is a red build rather than generic copy. */
    public static function contexts(): array
    {
        $contexts = [];

        foreach (array_keys(self::OVERRIDES) as $key) {
            $contexts[] = explode('::', $key, 2)[0];
        }

        return array_values(array_unique($contexts));
    }

    /** Every sentence this class can produce, for the translation ratchet. */
    public static function sentences(): array
    {
        return array_values(array_unique(array_merge(
            array_values(self::GUIDANCE),
            array_values(self::OVERRIDES)
        )));
    }
}
