<?php

namespace App\Support\Payments;

/**
 * THE REFERENCE A PAYER QUOTES TO SUPPORT — owner decision `J63` (`GAP-402`).
 * =================================================================================================
 *
 * THE OWNER'S WORDS, verbatim:
 *
 *   > *"Use generic safe shopper-facing payment refusals with a correlation reference. Keep
 *   > necessary sanitized diagnostic information in authorized operator logs. Never expose
 *   > credentials, sensitive provider payloads or customer payment data."*
 *
 * WHY THE REFERENCE IS LOAD-BEARING AND NOT A COURTESY. The ruling's own cost, in the owner's
 * decision package: *"the payer loses whatever genuine diagnostic the gateway's words carried, so a
 * shopper whose card was refused for a reason they could have acted on now sees a message that
 * tells them nothing, and some will retry a payment that cannot succeed; support contact rises, and
 * **each contact is only useful if the reference is a value the merchant can actually find in the
 * log**."* A generic sentence with no reference is therefore strictly worse for the payer than the
 * leak it replaces — it takes the diagnostic away and gives nothing back. This class is the half
 * that gives something back.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * WHAT A REFERENCE MUST NOT BE, and each of these is a disclosure wearing an identifier's costume
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * It is **printed in a browser** and **read aloud to support**, so it is derived from
 * `random_bytes` and from nothing else. Not from the order id, the user id, the store, the amount,
 * the gateway's own reference or the time: a reference that encodes what it refers to publishes
 * that thing, and a reference that encodes a timestamp lets anyone holding two of them measure the
 * platform's payment-failure rate.
 *
 * `random_int()` rather than `mt_rand()` or `Str::random()`'s default alphabet. `random_int()` is
 * the CSPRNG, which matters because this value is the key an operator searches the log by: a
 * guessable one would let somebody ask support about a refusal that is not theirs.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * THE ALPHABET IS A USABILITY DECISION WITH A SECURITY FLOOR
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * Upper case only, digits included, and `I`, `L`, `O`, `0` and `1` left OUT — the five glyphs a
 * human cannot dictate or re-type unambiguously. This value's whole purpose is to survive a phone
 * call and a support form, and a reference that a merchant transcribes wrongly is a reference that
 * finds nothing, which puts the payer back where the ruling found them.
 *
 * That leaves 31 symbols. At the declared length that is above 2^50, which is far more than is
 * needed to make guessing one pointless while staying short enough to read out in one breath. The
 * constants are public so the test asserts the shape this docblock claims rather than a copy of it.
 *
 * NOTHING HERE TOUCHES MONEY, A TENANT OR A PERMISSION. It is a random string generator with a
 * stated alphabet; `PaymentFailure` decides where the string goes.
 */
final class PaymentCorrelation
{
    /**
     * The prefix, so an operator can find every one of these in a log with one search and a
     * merchant can tell it apart from an order number when reading it out.
     */
    public const PREFIX = 'PAY-';

    /** How many random symbols follow the prefix. */
    public const LENGTH = 10;

    /**
     * 31 symbols: A–Z and 2–9, less `I`, `L`, `O`, `0` and `1`.
     *
     * Written out rather than computed from a range so that the exclusions are visible to a reader
     * and cannot be lost by an edit to a `range()` call.
     */
    public const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    /**
     * A fresh reference. One per refusal event — never cached, never reused.
     *
     * A reference shared between two refusals would make the log ambiguous for the one case it
     * exists to serve, so there is deliberately no memoisation and no "reference for this request".
     */
    public static function reference(): string
    {
        $symbols = self::ALPHABET;
        $last = strlen($symbols) - 1;
        $reference = '';

        for ($i = 0; $i < self::LENGTH; $i++) {
            $reference .= $symbols[random_int(0, $last)];
        }

        return self::PREFIX . $reference;
    }
}
