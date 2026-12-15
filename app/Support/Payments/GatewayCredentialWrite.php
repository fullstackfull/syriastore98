<?php

namespace App\Support\Payments;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * ABSENT AND EMPTY ARE DIFFERENT INPUTS TO A SETTINGS SAVE — and conflating them took merchants'
 * live gateway credentials.
 * =================================================================================================
 *
 * THE DEFECT THIS CLASS EXISTS FOR, found by source reading on 2026-12-06.
 * `Api\DashboardController::StripePayment()` wrote each credential as
 *
 *     $post['stripe_secret'] = !empty($request->stripe_secret) ? $request->stripe_secret : '';
 *
 * and then sent every entry of `$post` through one `ON DUPLICATE KEY UPDATE`. So a request that
 * carried `is_stripe_enabled` and NOT the credential was not refused — **it wrote the empty string
 * over the merchant's live keys, and card payments on that storefront stopped.** HTTP 200, no error,
 * no audit trail of the value that was overwritten, and the credential is not recoverable from the
 * row: it has to be fetched again from the provider's dashboard. The first evidence a merchant gets
 * is a shopper failing to pay.
 *
 * IT IS INDISTINGUISHABLE FROM A LEGITIMATE SAVE, which is why a presence test is the fix and
 * validation is not. `required` would refuse the save outright and break every client that posts a
 * partial form; what is needed is for the handler to write only what it was actually given.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE THREE INPUTS, AND THE DECISION FOR EACH (the shape chosen, stated plainly)
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 *  1. **THE KEY IS ABSENT.** Leave the stored value alone. Unambiguous: a client that did not send
 *     a field has expressed nothing about it.
 *
 *  2. **THE KEY IS PRESENT AND NON-EMPTY.** Write it. The ordinary save.
 *
 *  3. **THE KEY IS PRESENT AND EMPTY.** LEAVE IT ALONE unless the request ALSO carries
 *     `clear_<field>`. This is the only judgement call here, and it is made on a stark asymmetry
 *     rather than on taste. A form that does not round-trip a secret posts `''` for it, and that is
 *     the SAME bytes as a merchant who deliberately emptied the box. Of the two readings:
 *       - reading `''` as "clear" costs a live gateway, silently, unrecoverably;
 *       - reading `''` as "leave alone" costs a merchant one extra action to clear a credential —
 *         and they already have two ways to do it (the explicit flag below, or disabling the
 *         gateway, which clears both keys by design).
 *     So the explicit intent is required for the destructive reading. CLAUDE.md's standing rule for
 *     this lane is that financial correctness outranks convenience.
 *
 * `clear_<field>` IS DELIBERATELY PER-FIELD and not one flag for the whole save: clearing the
 * secret while keeping the publishable key is a real thing (rotating one half), and a single flag
 * would make "clear something" mean "clear everything".
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT THIS CLASS IS NOT
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * It is NOT a gate on who may write a setting — `refuseUnlessMayAdministerStoreSettings()` and
 * `StoreSettingsAccess` do that and run first. It decides only WHICH FIELDS a request asked to
 * write. And it is not a validator: a caller that sends a malformed key gets it stored, exactly as
 * before, because this change is about not destroying a value nobody mentioned.
 *
 * NO VALUE IS EVER LOGGED. The warning below names the field and says the value was ignored; a
 * credential in a log file is the defect this class is in the business of preventing, one layer
 * out.
 */
final class GatewayCredentialWrite
{
    /** The request key that turns an empty value into a deliberate clear: `clear_stripe_secret`. */
    public const CLEAR_PREFIX = 'clear_';

    /**
     * The subset of `$fields` this request really asked to write, as `setting name => value`.
     *
     * Fed straight into the `$post` array the settings handlers already build, so the write loop
     * beneath it is unchanged — a field that is not in the returned array simply has no statement
     * made about it, and its row keeps the value it had.
     *
     * TWO SHAPES OF `$fields`, BECAUSE THE SETTING NAME AND THE REQUEST KEY ARE NOT ALWAYS THE SAME
     * WORD. The gateway handlers post `stripe_secret` and store `stripe_secret`, so a plain list
     * says everything. `EmailSetting()` posts `mail_password` and stores `MAIL_PASSWORD`, so it
     * passes `['MAIL_PASSWORD' => 'mail_password']`. The clear flag and the log line always follow
     * the REQUEST key (`clear_mail_password`), because that is the word the caller writes and the
     * one a merchant or an operator would look for.
     *
     * @param  array<string|int, string>  $fields  setting name => request key, or a plain list where they agree
     * @return array<string, string>
     */
    public static function writes(Request $request, array $fields): array
    {
        $writes = [];

        foreach ($fields as $settingName => $field) {
            /* A plain list gives integer keys: the setting name IS the request key. */
            $settingName = is_string($settingName) ? $settingName : $field;

            if (! $request->has($field)) {
                /* INPUT 1 — absent. Nothing was said about this field. */
                continue;
            }

            $value = $request->input($field);

            /* An array or object posted where a string belongs is not a value this write
               understands; treated as absent rather than cast, because `(string) []` is "Array"
               and storing that over a credential is the defect again in a different costume. */
            if (is_array($value) || is_object($value)) {
                continue;
            }

            $value = (string) $value;

            if (trim($value) !== '') {
                /* INPUT 2 — present and non-empty. The ordinary save. */
                $writes[$settingName] = $value;

                continue;
            }

            if (self::asksToClear($request, $field)) {
                /* INPUT 3a — present, empty, and explicitly cleared. */
                $writes[$settingName] = '';

                continue;
            }

            /* INPUT 3b — present, empty, no explicit clear. The stored value survives. */
            Log::warning('Gateway setting save ignored an empty value and kept the stored one', [
                'field' => $field,
                'store_id' => $request->input('store_id'),
                'clear_flag' => self::CLEAR_PREFIX . $field,
                'reason' => 'A save that posts an empty credential it was never given would blank '
                    . 'a merchant\'s live gateway keys with no audit trail and no way to recover '
                    . 'them from the row. Absent and empty both mean "leave it alone"; only '
                    . 'the clear flag above, or disabling the gateway, clears a credential.',
            ]);
        }

        return $writes;
    }

    /**
     * Whether the request asks, in terms, for this field to be emptied.
     *
     * Truthy by the same `!empty()` reading the gateway handlers use for their own `on`/`off`
     * flags, so `clear_stripe_secret=1`, `=on` and `=true` all work and `=0`, `=''` and an absent
     * key do not. Consistency with the surrounding handler matters more here than a stricter
     * parse: a client that sends `clear_stripe_secret=0` meaning "yes" has a bug either way, and
     * the safe reading of an ambiguous clear flag is "do not clear".
     */
    private static function asksToClear(Request $request, string $field): bool
    {
        return ! empty($request->input(self::CLEAR_PREFIX . $field));
    }
}
