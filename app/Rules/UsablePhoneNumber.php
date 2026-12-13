<?php

namespace App\Rules;

use App\Support\Marketing\Channel;
use App\Support\Marketing\ContactAddress;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * `GAP-215` (i) — "IS THIS A TELEPHONE NUMBER AT ALL?", ASKED BY THE ONE THING THAT HAS TO AGREE.
 *
 * The finding: `customers.mobile` was written by three handlers with no validation rule of any kind, so
 * `$customer->mobile = $request->mobile` stored an arbitrary string. The register separates this limb
 * from the owner's consent question and calls it *"a plain defect worth fixing either way"*.
 *
 * WHY IT DELEGATES TO `ContactAddress` INSTEAD OF CARRYING ITS OWN PATTERN. Marketing consent is keyed on
 * `ContactAddress::hash(store, channel, normalised)`, and `normalise()` answers **null** for a string that
 * cannot be a number on that channel. A stored value the normaliser rejects therefore has no consent key:
 * the preference centre offers that shopper **no** WhatsApp or SMS row at all, so they can neither grant
 * nor withdraw for the number their merchant holds. A second, independently-written regex here would be a
 * second answer to the same question, and the two drifting apart is precisely how a stored key stops
 * matching a sending key. One normaliser, asked by both.
 *
 * WHAT IT THEREFORE ACCEPTS, because `ContactAddress::phone()` defines it and not this class:
 *   * any punctuation and spacing a person types -- `+963 912-345 678`, `(963) 912 345 678`;
 *   * a leading international `00`, which is stripped before counting;
 *   * **Arabic-Indic, Extended Arabic-Indic (Persian/Urdu) and full-width digits**, which are digits. An
 *     Arabic-speaking shopper typing on an Arabic keyboard is this product's normal case, so a rule that
 *     refused them would be a bilingual defect rather than a tightening;
 *   * 7 to 15 digits once reduced -- the E.164 ceiling, and a floor below which no number is dialable.
 *
 * THE COLUMN KEEPS THE VALUE AS TYPED. This rule judges the input; it does not rewrite it. Normalisation
 * is the consent **key**, not the stored contact: a merchant looking at a customer record should see the
 * number the shopper gave them, in the form they gave it.
 *
 * AN EMPTY VALUE IS NOT THIS RULE'S BUSINESS. Laravel skips an optional rule for a null or empty string,
 * and the caller pairs this with `nullable` deliberately: the account form posts `mobile` on every
 * submission, so refusing a blank would stop every shopper who has not given a number from saving their
 * own name. Emptiness is a separate decision from well-formedness and is made at the call site.
 */
final class UsablePhoneNumber implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // Not a scalar string: a request value can be an array (`mobile[]=x`). That is not a number, and
        // a type error here would be a 500 on an ordinary profile form.
        if (! is_string($value)) {
            $fail(__('Enter a mobile number using 7 to 15 digits.'));

            return;
        }

        if (ContactAddress::normalise(Channel::Sms, $value) === null) {
            $fail(__('Enter a mobile number using 7 to 15 digits.'));
        }
    }
}
