<?php

namespace App\Support\Catalogue;

use App\Models\ProductCustomisation;
use App\Services\ProductCustomisations;

/**
 * `PRD-003` — ONE SENTENCE PER REFUSAL REASON, NAMING THE FIELD, IN THE SHOPPER'S OWN LANGUAGE.
 * =================================================================================================
 *
 *     PRD-003  متغيرات وخيارات وتخصيصات نصية وملفات وألوان.
 *              Variants, options, and text/file/colour customisations
 *
 * {@see \App\Services\ProductCustomisations::judge()} answers with a REASON per field, for the
 * reason its own docblock gives: *"'nothing was stored' is also what a crash, an earlier rule or a
 * missing fixture produces"*. That is a server-side vocabulary. This file is the only place it
 * becomes something a shopper can act on, and it follows the same three rules
 * {@see \App\Support\Commerce\BundleRefusalMessages} was built on, for the same measured reasons.
 *
 * -------------------------------------------------------------------------------------------------
 * 1. THIS CLASS DECIDES NOTHING.
 * -------------------------------------------------------------------------------------------------
 *
 * Every caller passes a reason it already has from `judge()`. Nothing here re-reads a ceiling, a
 * type or an option list to decide whether a value is acceptable — a second validator drifts from
 * the first and the shopper is then told one thing while the server does another.
 *
 * The field is passed in only so the sentence can NAME it. `max_length` IS read for the
 * `TOO_LONG` sentence, which is the one place a figure appears: it is the merchant's own ceiling
 * off the merchant's own row, reported, not computed — a shopper told merely "too long" cannot
 * tell whether to remove one character or ten.
 *
 * -------------------------------------------------------------------------------------------------
 * 2. EVERY REASON IS NAMED, AND AN UNKNOWN ONE IS NOT SILENTLY SWALLOWED.
 * -------------------------------------------------------------------------------------------------
 *
 * {@see forReason()} has no arm that returns `''`. A reason it does not know produces the
 * last-resort sentence AND is distinguishable from a known one by {@see knows()}, which the test
 * uses to assert — in both directions — that the map covers exactly the service's constant set.
 * An unmapped constant would otherwise reach a shopper as a blank error, which is the generic
 * refusal this rule exists to forbid wearing a different costume.
 *
 * -------------------------------------------------------------------------------------------------
 * 3. THE FIELD NAME IS THE MERCHANT'S OWN TEXT AND IS NOT TRANSLATED.
 * -------------------------------------------------------------------------------------------------
 *
 * `label` is what the merchant typed, in whatever language they typed it, so it is interpolated as
 * a `:field` placeholder rather than passed through `__()`. Running merchant text through the
 * translator would make a label that happens to match a catalogue key come back as something else
 * entirely, in the shopper's language rather than the merchant's — which is the same class of
 * defect as a translated product name.
 *
 * The Arabic sentences are real sentences in `resources/lang/ar.json`, not transliterations of the
 * English word order, and `:field` sits where a noun phrase belongs in each language. Both
 * catalogues are APPENDED to without re-sorting, which `CLAUDE.md` requires.
 */
final class CustomisationRefusalMessages
{
    /** Every reason this class can put a sentence to. @return list<string> */
    public static function reasons(): array
    {
        return [
            ProductCustomisations::REASON_REQUIRED,
            ProductCustomisations::REASON_NOT_OFFERED,
            ProductCustomisations::REASON_TOO_LONG,
            ProductCustomisations::REASON_NOT_AN_OPTION,
            ProductCustomisations::REASON_UNREADABLE,
        ];
    }

    /** Is this a reason with a sentence of its own? */
    public static function knows(string $reason): bool
    {
        return in_array($reason, self::reasons(), true);
    }

    /**
     * The sentence for one refused field.
     *
     * `$field` is optional because `NOT_OFFERED` is the one reason whose field cannot be loaded —
     * it fires precisely when the posted id names nothing this product offers, including another
     * tenant's row, which is never read. The sentence for it therefore names no field, which is
     * also what stops it disclosing that the row exists somewhere.
     */
    public static function forReason(string $reason, ?ProductCustomisation $field = null): string
    {
        $name = trim((string) ($field->label ?? ''));

        if ($reason === ProductCustomisations::REASON_REQUIRED) {
            return $name === ''
                ? __('Please fill in the options this item needs before adding it to your basket.')
                : __('Please fill in ":field" before adding this item to your basket.', ['field' => $name]);
        }

        if ($reason === ProductCustomisations::REASON_NOT_OFFERED) {
            return __('One of the options you sent is not offered on this item. Please reload the page and choose again.');
        }

        if ($reason === ProductCustomisations::REASON_TOO_LONG) {
            $ceiling = (int) ($field->max_length ?? 0);

            if ($name === '' || $ceiling < 1) {
                return __('One of your answers is too long. Please shorten it.');
            }

            return __('":field" takes at most :count characters. Please shorten it.', [
                'field' => $name,
                'count' => $ceiling,
            ]);
        }

        if ($reason === ProductCustomisations::REASON_NOT_AN_OPTION) {
            return $name === ''
                ? __('Please choose one of the options offered.')
                : __('Please choose one of the options offered for ":field".', ['field' => $name]);
        }

        if ($reason === ProductCustomisations::REASON_UNREADABLE) {
            return $name === ''
                ? __('One of your answers could not be read. Please check it and try again.')
                : __('":field" could not be read. Please check it and try again.', ['field' => $name]);
        }

        return __('One of the options on this item needs your attention. Please check your answers and try again.');
    }

    /**
     * ONE SENTENCE FOR A DOOR THAT HAS ROOM FOR ONLY ONE — the basket writer's JSON toast.
     *
     * `CartController::product_cartlist()` answers a single `message`, so it reports the FIRST
     * refusal rather than a joined list: a toast carrying five sentences is read as none. The form
     * door has room for all of them and shows each beside its own field, which is why both
     * presentations exist over one judgement.
     *
     * FIRST IN THE ORDER `judge()` RETURNS THEM, which is a posted key naming nothing this product
     * offers before any field-level refusal, and then the merchant's own field order. Stated rather
     * than left to the reader, because "the first error" sounds like a property of the fields and
     * is a property of {@see \App\Services\ProductCustomisations::judge()}'s two loops.
     *
     * @param  array<int,string>  $errors  reason keyed by field id, as `judge()` returns them
     * @param  \Illuminate\Support\Collection<int, ProductCustomisation>|array<int, ProductCustomisation>  $fields
     */
    public static function first(array $errors, $fields = []): string
    {
        $byId = [];

        foreach ($fields as $field) {
            if ($field instanceof ProductCustomisation) {
                $byId[(int) $field->id] = $field;
            }
        }

        foreach ($errors as $fieldId => $reason) {
            return self::forReason((string) $reason, $byId[(int) $fieldId] ?? null);
        }

        return '';
    }
}
