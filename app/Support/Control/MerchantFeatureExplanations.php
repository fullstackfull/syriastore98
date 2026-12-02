<?php

namespace App\Support\Control;

use App\Models\PlatformFeatureFlag;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * PHASE 06 `CTRL-001` / OWNER RULING `J47` — WHAT A MERCHANT IS TOLD ABOUT THEIR OWN FEATURES.
 * =================================================================================================
 *
 * > `J47` — Keep internal pilot membership details private **unless explicitly intended for
 * > merchant disclosure**. Merchants should receive accurate explanations of their available
 * > features without exposing internal operational targeting.
 *
 * Two obligations that pull in opposite directions, and every decision in this class is about
 * holding both at once. The engineering recommendation was to keep the shipped posture — *"nothing
 * merchant-facing was built"* — leaving a merchant who notices their panel differs from a
 * neighbour's with no way to find out why, and *"a support conversation about it has nothing the
 * merchant can read"*. The ruling asks for the explanation and keeps the targeting private.
 *
 * -------------------------------------------------------------------------------------------------
 * 1. DISCLOSURE IS AN ACT THE OPERATOR PERFORMS, NOT A PROPERTY THE PLATFORM INFERS.
 *
 * That is the ruling's own *"unless explicitly intended for merchant disclosure"*, read literally.
 * A flag appears here only when the operator has written MERCHANT-FACING words for it, in at least
 * one language, in the four columns
 * `2026_12_02_000300_add_merchant_facing_copy_to_platform_feature_flags_table` adds.
 *
 * **IT DOES NOT USE `label` OR `description`, AND THAT IS THE FINDING RATHER THAN A PREFERENCE.**
 * Those two columns are internal operator copy — `FeatureControl::define()` takes whatever the
 * operator types and the operator's own screen is the only thing that has ever printed them. A
 * merchant screen built on them would publish an operator's private shorthand: a flag named
 * *"early-access checkout for ring 7"* discloses that rings exist, that there are several, and
 * which one the reader is in. That is internal operational targeting arriving through a label
 * instead of through a membership list, and no amount of care further down would contain it.
 *
 * -------------------------------------------------------------------------------------------------
 * 2. EVERY UNAVAILABLE FEATURE GETS THE SAME SENTENCE. THE VOCABULARY IS CLOSED AND IT IS TWO.
 *
 * `EXPLANATIONS` has exactly two entries, and `MerchantFeatureExplanationTest` asserts the count in
 * both directions. A third would be a leak the moment it distinguished two internal reasons.
 *
 * THE REASONS THIS DELIBERATELY CANNOT TELL APART — `FeatureControl::decide()`'s five steps:
 *
 *     step 2  the flag's kill switch is off for everybody
 *     step 3  a DENY target names this store, its plan, or a pilot group it is in
 *     step 5a no ALLOW target names it
 *     step 5b it fell outside the rollout percentage (its bucket is above the threshold)
 *
 * All four answer *"Not available on your account yet."* If step 3 said *"excluded"* and step 5b
 * said *"not yet in this rollout"*, a merchant could tell a deliberate exclusion from a staged
 * release — and two merchants comparing notes could reconstruct the targeting between them. That
 * reconstruction is the thing `J47` is about, and it does not require the group's NAME.
 *
 * **WHAT THIS CANNOT REMOVE, SAID PLAINLY RATHER THAN LEFT TO BE DISCOVERED.** A merchant who has
 * a feature and whose neighbour does not can still infer that *some* rule separates them. That
 * inference is inherent in per-store availability and no wording removes it; what is removable, and
 * is removed, is learning the AXIS, the GROUP, the BUCKET, the percentage, or whether the exclusion
 * was deliberate. The operator screen says so at the point of writing merchant-facing copy, because
 * the person who should know is the one choosing to disclose.
 *
 * -------------------------------------------------------------------------------------------------
 * 3. `NotControlled` IS EXCLUDED ENTIRELY, WHICH IS NOT THE SAME AS "UNAVAILABLE".
 *
 * `FeatureDecision::NotControlled` means no flag governs the key at all, so the surface behaves
 * exactly as it did before the control plane existed. Listing such a feature as unavailable would
 * be a false statement about a merchant's own account, and listing it as available would be a
 * guess. In practice it cannot arise here — this class reads the flags and asks about each one, so
 * every key it asks about has a row — and the limb exists anyway, because a flag deleted between
 * the read and the decision is exactly the race that would otherwise print the wrong answer.
 *
 * -------------------------------------------------------------------------------------------------
 * 4. THE STORE COMES FROM THE PRINCIPAL. NEVER FROM A REQUEST.
 *
 * `forStore()` takes an id, and its only caller derives that id from `getCurrentStore()` on the
 * `web` guard. CLAUDE.md records that a tenant predicate built from caller input *"is not a tenant
 * check — it only compares the caller's own two values"* and names four defects from it. A merchant
 * who could pass a store id would read another tenant's availability, which is both a tenant breach
 * and the targeting disclosure `J47` forbids, in one request.
 *
 * NO STORE MEANS NO LIST, not a list of unavailable features: a merchant with no store (CLAUDE.md
 * records that as a supported product state) has no account for an availability answer to be about.
 *
 * -------------------------------------------------------------------------------------------------
 * 5. READS FAIL OPEN TO "NOTHING TO SAY".
 *
 * `FeatureControl`'s own asymmetry, for its stated reason: the migrations are approved for
 * development and isolated testing only, so first-party code genuinely runs against databases
 * without these tables, and a merchant screen must not be able to 500 over a feature list. There is
 * no write path in this class at all.
 *
 * NO MODEL ADDED. This reads `PlatformFeatureFlag`, which already exists, and
 * `FeatureControl::decide()`. Nothing new is stored, so nothing new needs mapping.
 */
final class MerchantFeatureExplanations
{
    /** The feature is on for this account. */
    public const AVAILABLE = 'available';

    /** It is not. For ANY internal reason — see the class docblock, point 2. */
    public const NOT_AVAILABLE = 'not_available';

    /**
     * THE WHOLE VOCABULARY, AND IT IS TWO.
     *
     * The keys are stable identifiers; the values are the `__()` keys the screen prints. Both
     * sentences are SINGLE LITERALS and declared in both language files — CLAUDE.md records that a
     * key split across concatenation *"is satisfied by the English fallback while the real key
     * stays untranslated and the Arabic merchant reads English"*.
     *
     * `MerchantFeatureExplanationTest::test_the_explanation_vocabulary_is_exactly_two_entries`
     * asserts the size, so a third sentence cannot be added without somebody reading `J47` first.
     */
    public const EXPLANATIONS = [
        self::AVAILABLE => 'This is available on your account.',
        self::NOT_AVAILABLE => 'Not available on your account yet.',
    ];

    /**
     * The features this store has been TOLD ABOUT, with whether each one is available to it.
     *
     * @param  int|null  $storeId  derived from the principal by the caller; never from a request
     * @param  string|null  $locale  the reader's language; the application's current one if null
     * @return list<array{name: string, description: string, available: bool, explanation: string}>
     */
    public static function forStore(?int $storeId, ?string $locale = null): array
    {
        if ($storeId === null || $storeId <= 0) {
            /* No account for an availability answer to be about. See the class docblock, point 4. */
            return [];
        }

        if (! self::tableExists()) {
            return [];
        }

        $locale = self::normaliseLocale($locale);

        try {
            $flags = PlatformFeatureFlag::query()->orderBy('id')->get();
        } catch (\Throwable $failure) {
            Log::warning('MerchantFeatureExplanations could not read the feature flags.', [
                'store_id' => $storeId,
                'exception' => $failure->getMessage(),
            ]);

            return [];
        }

        $out = [];

        foreach ($flags as $flag) {
            $name = self::textFor($flag, 'merchant_label', $locale);

            if ($name === '') {
                /*
                 * NOT DISCLOSED, SO NOT LISTED. The operator has written no merchant-facing name
                 * for this feature, so it is not "explicitly intended for merchant disclosure" and
                 * the merchant learns nothing about it -- not its internal label, not that it
                 * exists, and not whether they have it.
                 */
                continue;
            }

            $decision = FeatureControl::decide((string) $flag->key, $storeId);

            if (! $decision->isControlled()) {
                /* See the class docblock, point 3. */
                continue;
            }

            $available = $decision->isAllowed();

            /*
             * THE EXPLANATION IS CHOSEN FROM TWO AND CARRIES NOTHING ELSE.
             *
             * No bucket, no percentage, no axis, no group, no target row -- and deliberately the
             * SAME sentence for a kill switch, a deny target, an unmatched allow target and a
             * rollout miss. The class docblock lists the four and says why telling them apart is
             * the leak.
             */
            $out[] = [
                /*
                 * NO `key`, AND ITS ABSENCE IS THE SAME CONTROL AS POINT 1's.
                 *
                 * This row carried `'key' => (string) $flag->key` as its first element. Nothing
                 * rendered it, so it was not a hole -- `features/index.blade.php` prints the name,
                 * the description, the badge and the sentence, with no `@json` and no data
                 * attribute -- but it was the ONE element of this payload that point 1 of the class
                 * docblock forbids: an operator-authored string, validated by
                 * `PlatformFeatureControlController::state()` only as
                 * `max:64|regex:/^[A-Za-z0-9._-]+$/`, so `early-access-checkout-ring-7` is a legal
                 * key and discloses a ring exactly as a `label` would.
                 *
                 * REMOVED RATHER THAN GUARDED AT THE VIEW. A key nobody needs cannot be printed by
                 * mistake, while keeping it and asserting one sink licenses the string to travel
                 * through the next one -- an `@json($features)` for a filter box, or the Flutter
                 * endpoint `GAP-1045` records as missing. The merchant identifies a feature by the
                 * words the operator wrote for them, which is `J47`'s "explicitly intended for
                 * merchant disclosure" read all the way through.
                 *
                 * `MerchantFeatureExplanationTest::test_the_merchant_payload_carries_no_operator_authored_identifier`
                 * asserts the absence over the ENCODED payload, and its sibling over the rendered
                 * list. Re-adding the line below is red at the payload case on its own; printing
                 * the array as well is red at both. Measured -- and the view mutation ALONE
                 * survives both, because an encoded payload with no key has nothing to print,
                 * which is why the element is removed here rather than guarded there.
                 */
                'name' => $name,
                'description' => self::textFor($flag, 'merchant_description', $locale),
                'available' => $available,
                'explanation' => $available ? self::AVAILABLE : self::NOT_AVAILABLE,
            ];
        }

        return $out;
    }

    /**
     * The `__()` key for one outcome.
     *
     * A METHOD RATHER THAN THE CALLER INDEXING THE ARRAY, so that an unknown key cannot print as
     * itself. `__()` returns its argument when nothing is declared, so a typo'd outcome would
     * render the raw identifier `not_available` to a merchant in both languages.
     */
    public static function sentenceFor(string $outcome): string
    {
        return self::EXPLANATIONS[$outcome] ?? self::EXPLANATIONS[self::NOT_AVAILABLE];
    }

    /**
     * The reader's language, or the other one when the reader's half is empty.
     *
     * THE FALLBACK IS THE SAME CHOICE THE ANNOUNCEMENT RESOLVER MAKES and for the same reason: an
     * Arabic merchant told NOTHING about a feature they have is worse than being told in English,
     * and an operator will not always write both halves. The difference that matters is that an
     * empty label in BOTH languages means "not disclosed" rather than "fall back to the internal
     * one" -- `forStore()` skips the flag entirely, which is the opt-in this class rests on.
     *
     * @param  string  $field  `merchant_label` or `merchant_description`
     */
    private static function textFor(PlatformFeatureFlag $flag, string $field, string $locale): string
    {
        $preferred = trim((string) ($flag->getAttribute($field . '_' . $locale) ?? ''));

        if ($preferred !== '') {
            return $preferred;
        }

        $other = $locale === 'ar' ? 'en' : 'ar';

        return trim((string) ($flag->getAttribute($field . '_' . $other) ?? ''));
    }

    /** `ar` or `en`, and nothing else — the two the columns exist for. */
    private static function normaliseLocale(?string $locale): string
    {
        $locale = strtolower(trim((string) ($locale ?? app()->getLocale())));

        return str_starts_with($locale, 'ar') ? 'ar' : 'en';
    }

    private static function tableExists(): bool
    {
        try {
            return Schema::hasTable('platform_feature_flags')
                && Schema::hasColumn('platform_feature_flags', 'merchant_label_en');
        } catch (\Throwable) {
            return false;
        }
    }
}
