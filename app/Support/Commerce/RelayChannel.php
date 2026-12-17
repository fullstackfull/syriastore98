<?php

namespace App\Support\Commerce;

use App\Models\Utility;
use Illuminate\Http\Request;

/**
 * DOES THIS STORE OFFER THIS RELAY CHANNEL, AND IS THE CALLER ON THE CHANNEL IT NAMES? ONE ANSWER.
 * =================================================================================================
 * `GAP-389` / `P04-FIN`. Owner-authorised 2026-11-30.
 *
 * WHAT A "RELAY CHANNEL" IS HERE. Two of the platform's payment methods settle by the merchant and
 * the shopper talking to each other — the order text is pushed to the merchant's WhatsApp number or
 * Telegram bot and the money is arranged off-platform. Both are merchant-enablable from the payment
 * settings screen through a `settings` row (`SettingController`'s own gateway table declares the
 * names: `is_telegram_enabled`, `is_whatsapp_enabled`), and `whatsapp` is in
 * `PaymentVerificationService::OFFLINE_PAYMENT_TYPES`, which means "settles off-platform by
 * arrangement, so record Paid at once" — and recording Paid is what credits the merchant's wallet
 * (`OrderFinancialService::createForOrder()`).
 *
 * SO `payment_type` DECIDES WHETHER MONEY IS RECORDED AS RECEIVED, and two order writers accepted it
 * without ever asking whether the store offers the channel it names:
 *
 *   `PaymentController::whatsapp()`      the anonymous relay writer behind BOTH
 *                                        `POST {storeSlug?}/telegram` and `POST {storeSlug?}/whatsapp`
 *   `Api\ApiController::ordersave()`     `POST api/{slug}/order-save`, whose rule for the field is a
 *                                        bare `required` with no `in:`
 *
 * THE GATE ALREADY EXISTED, ON THE ADJACENT ROUTE IN THE SAME CONTROLLER, AND THAT IS THE WHOLE
 * ARGUMENT FOR THIS CLASS. `PaymentController::getWhatsappUrl()` — the `get-massage` route, which
 * writes no order — does exactly this read and `abort(403)`s. Comment-stripped, `whatsapp()`
 * contained ZERO occurrences of either flag name, so the ORDER WRITER was the one without it. A
 * third copy of the predicate is how a family of writers drifts into disagreement; this project has
 * already measured that happening to the review writers (see `ReviewTargetOwnership`), so the
 * question is asked in one place and the next writer has something obvious to call.
 *
 * ------------------------------------------------------------------------------------------------
 * THE CHANNEL COMES FROM THE MATCHED ROUTE, NEVER FROM THE REQUEST.
 * ------------------------------------------------------------------------------------------------
 * `routes/customer.php` points both relay uris at ONE handler, so the handler cannot tell which
 * channel it is serving from its arguments. The old code could only have asked the body — and a
 * predicate built from caller-supplied input is not a check: it compares the caller's own two
 * values, which is the shape of four separate defects recorded in `CLAUDE.md`. The route NAME is the
 * one authority the caller does not supply, and it is what `getWhatsappUrl()`'s own sibling reads
 * from (`$request->input('data.type')`) — the one thing that handler does take from the caller, and
 * the reason this class does not copy its spelling.
 *
 * FAILS CLOSED ON AN UNNAMED OR UNKNOWN ROUTE. `forRouteName()` answers null for anything that is
 * not one of the two declared names, and the caller refuses on null. A route added or renamed onto
 * this handler therefore stops taking orders rather than silently taking them for the wrong channel;
 * `RelayChannelOrderGateTest::test_premise_exactly_two_named_routes_reach_the_relay_order_writer`
 * asserts the live surface so that outcome is a red test and not a silent outage.
 *
 * ------------------------------------------------------------------------------------------------
 * THE FLAG IS COMPARED TO THE LITERAL `on`, NOT TESTED FOR EMPTINESS.
 * ------------------------------------------------------------------------------------------------
 * `getWhatsappUrl()` tests `!== 'on'` and so does this. The settings writer stores whatever the
 * screen posts and rows predate every rule, so `off`, `1`, `true` and `''` all exist in the wild —
 * three of which `!empty()` would admit. `Utility::GetValueByName()` supplies NO default for either
 * name (`Utility::Setting()`'s default map carries `is_cod_enabled` and `is_bank_transfer_enabled`
 * and not these two), so a store with no row reads as off, which is the default-deny this needs.
 * Both halves are driven rather than read.
 *
 * ------------------------------------------------------------------------------------------------
 * WHAT THIS DELIBERATELY DOES NOT DO.
 * ------------------------------------------------------------------------------------------------
 *  - IT DOES NOT TOUCH `OFFLINE_PAYMENT_TYPES` OR DECISION `I15`. Which spellings settle at once is
 *    the owner's carve-out and is correct; this is the gate UNDERNEATH it. A channel the store
 *    offers behaves exactly as it did.
 *  - IT IS NOT A RATE LIMIT. The relay routes carry no throttle and that is recorded as a separate
 *    owner question (`F95`); the adjacent `get-massage` route carries one.
 *  - IT IS NOT AUTHENTICATION. The relay checkout is anonymous by design — the payment pages post
 *    with no prior session — and requiring a principal there is a product decision, not this one.
 *  - IT IS NOT A GENERAL `payment_type` ALLOWLIST. Only the two relay spellings are judged. Fifty-one
 *    other methods have their own enable rows and their own writers, and refusing one of those here
 *    would stop a live store selling for a reason nobody authorised.
 */
final class RelayChannel
{
    public const TELEGRAM = 'telegram';
    public const WHATSAPP = 'whatsapp';

    /** @var list<string> */
    public const CHANNELS = [self::TELEGRAM, self::WHATSAPP];

    /**
     * The route names that reach the relay order writer, mapped to the channel each serves.
     *
     * Declared here rather than derived from the uri, because a uri is a string the router matches
     * and a name is a declaration. `routes/customer.php` is the source; the premise test re-reads
     * the booted router so a drift in either direction fails.
     *
     * @var array<string, string>
     */
    private const ROUTE_NAMES = [
        'user.telegram' => self::TELEGRAM,
        'user.whatsapp' => self::WHATSAPP,
    ];

    /** @var array<string, string> */
    private const ENABLE_FLAGS = [
        self::TELEGRAM => 'is_telegram_enabled',
        self::WHATSAPP => 'is_whatsapp_enabled',
    ];

    /**
     * The two refusal reasons, as constants, because the tests key on the REASON and not on the
     * status: `ApiResponser::error()` answers HTTP 200 exactly like success, so "it was refused"
     * and "it succeeded" are the same status code and only the message separates them. Keeping the
     * strings here means a reworded message cannot silently make a refusal assertion vacuous.
     */
    public const CHANNEL_REFUSAL = 'This payment method is not the one this page submits.';
    public const DISABLED_REFUSAL = 'This payment method is not available for this store.';

    /**
     * THE VALUE THE RELAY BRIDGE PAGE PRINTS, ALWAYS PRINTABLE.  `GAP-1399`.
     *
     * `resources/views/payment/whatsapp.blade.php` reads `$data['wts_number']` unconditionally and
     * interpolates it into a JavaScript string, so a MISSING key was `Undefined array key` -- HTTP
     * 500 on `POST {slug}/process-order` with `payment_type=whatsapp` -- and a non-string (an
     * `wts_number[]=x` array) was `Array to string conversion` in the same place. This makes both
     * printable and changes nothing else: a present-but-null key, which is what the shopper's EMPTY
     * field becomes under Laravel's global `ConvertEmptyStringsToNull`, already rendered as `''`.
     *
     * **A DEFAULT AND NOT A REFUSAL, AND THE SUITE DECIDED THAT, NOT A JUDGEMENT CALL.** Three
     * drafts of this fix refused instead -- `trim() === ''`, then `is_string()`, then
     * `array_key_exists()`, each narrower than the last, and all three argued about which caller the
     * checkout form produces. The question none of them asked is whether anything ELSE drives the
     * door that way, and `Feature\Commerce\RewardRedemptionCheckoutGateTest` answers it: NINE of its
     * cases post to `process-order` through what its own helper calls *the WhatsApp arm*, with no
     * `wts_number`, and then assert `session('request_data')` is an array. A refusal placed above
     * that session write -- which is where a refusal belongs, so a refused checkout stores no
     * checkout state -- turned all nine into *"Failed asserting that null is of type array"*. So an
     * existing test documents that this door is reached without the key and must still write the
     * state, which answers `GAP-1399`'s *refuse or fall through* with evidence instead of taste.
     *
     * AND NOTHING EVER READS THE VALUE, which is why defaulting costs nothing: the identifier occurs
     * nowhere in `app/` outside this method and its citations,
     * `PaymentController::getWhatsappUrl()` builds `api.whatsapp.com/send?phone=` from the STORE's
     * `whatsapp_number` setting, and the order message it renders carries no shopper telephone
     * number at all. The shopper sends that message from their own WhatsApp account, which is why
     * the field is vestigial. The store's configuration is not the source either -- measured with
     * `is_whatsapp_enabled` on and `whatsapp_number` stored, the page still prints an empty number
     * unless the BODY carried one.
     *
     * NOT A FORMAT RULE: nothing in the journey validates the shape -- the bridge page posts the same
     * key on to the writer door and `PaymentController::whatsapp()` does not read it -- so a rule
     * here would be the only one in the whole journey, refusing a legitimate international spelling
     * at the first door while the door that writes the order accepts anything.
     *
     * NOT AN ESCAPING CONTROL EITHER, and that is measured rather than assumed: the view prints the
     * value through Blade `{{ }}` inside a single-quoted JS string, `ENT_QUOTES` turns an apostrophe
     * into `&#039;`, and a `<script>` body is raw text in which an entity is not decoded -- so the
     * value cannot close the literal. Saying so here stops a later reader reading a sanitiser into
     * this method and relaxing it.
     *
     * @return string the value as the shopper typed it, or '' for anything the view cannot print
     */
    public static function printableRelayNumber($value): string
    {
        return is_string($value) ? $value : '';
    }

    /** The channel a matched route name serves, or null for anything else. */
    public static function forRouteName($routeName): ?string
    {
        if (! is_string($routeName)) {
            return null;
        }

        return self::ROUTE_NAMES[$routeName] ?? null;
    }

    /**
     * The channel a `payment_type` names, or null when it names none.
     *
     * Trimmed and lower-cased to match `PaymentVerificationService::resolveOrderPaymentStatus()`,
     * which compares against `strtolower(trim($paymentType))` — so a spelling this accepts is a
     * spelling that reaches `Paid`, and the two cannot disagree about what `whatsapp` means.
     */
    public static function canonicalise($paymentType): ?string
    {
        if (! is_string($paymentType)) {
            return null;
        }

        $value = strtolower(trim($paymentType));

        return in_array($value, self::CHANNELS, true) ? $value : null;
    }

    /** The `settings` row name a channel is offered through. */
    public static function flagName(string $channel): string
    {
        return self::ENABLE_FLAGS[$channel] ?? '';
    }

    /**
     * Has this store switched the channel on?
     *
     * Read by NAME AND STORE, like every other setting these handlers read, and never through
     * `getAdminAllSetting()` — with no arguments that resolves the user from the `web` guard, which
     * is null for every storefront shopper, and falls through to the lowest-id merchant on the
     * platform. P1-SEC-21 (b) is that exact defect on the neighbouring read in this same family.
     */
    public static function isEnabledFor(string $channel, $storeId): bool
    {
        $flag = self::flagName($channel);

        if ($flag === '' || empty($storeId)) {
            return false;
        }

        return Utility::GetValueByName($flag, $storeId) === 'on';
    }

    /**
     * THE RELAY WRITER'S GATE, BOTH ADDITIONS, IN ONE ANSWER: the reason to refuse, or null.
     *
     * Kept as one call so the order writer gains a handful of lines rather than forty — four
     * inventories in this repository are keyed on `file:line` and `PaymentController.php` is named
     * by two of them, so the explanation lives here and the handler carries the decision.
     *
     * @param  Request  $request       the live request, for its matched route only
     * @param  mixed    $storeId       the store the ROUTE resolved, never the body's
     * @param  mixed    $paymentType   the value about to be written to `orders.payment_type`
     */
    public static function refusalFor(Request $request, $storeId, $paymentType): ?string
    {
        $channel = self::forRouteName($request->route() ? $request->route()->getName() : null);

        if ($channel === null || self::canonicalise($paymentType) !== $channel) {
            return self::CHANNEL_REFUSAL;
        }

        return self::flagRefusalFor($storeId, $paymentType);
    }

    /**
     * THE FLAG LIMB ALONE: the reason to refuse, or null — for a writer that has NO matched channel.
     *
     * WHY A SECOND ENTRY POINT RATHER THAN `refusalFor()`. `PaymentController::getProductStatus()`
     * is the generic storefront gateway return: `store.payment.status` is named 48 times in
     * `app/Services/PaymentService.php` as a `return_url`, `cancel_url` or `callback_url`, and
     * `GuardsGatewayReturn::MULTI_RAIL_RETURN` exists to say so — `stateBelongsToAnotherRail()`
     * returns false outright for it because it cannot be bound to one rail's stamp. So there is no
     * route name to resolve a channel from and no channel limb to ask: the one question that CAN be
     * asked there is whether the store offers the channel the checkout already named.
     *
     * AND THE PAYMENT TYPE COMES FROM THE SERVER-STORED CHECKOUT STATE, which is the only honest
     * source on that door. It is not the route (there is none for a channel) and it must not be the
     * request body: the trait's stored-state reader -- `GuardsGatewayReturn::storedCheckoutState`,
     * named without its parens because `PendingPaymentGatewayCensusTest` searches `app/` for that
     * spelling as RAW TEXT and would otherwise classify THIS file as a stored-state order writer --
     * exists precisely because that handler used to fall back to the whole request bag, and
     * `payment_type` is what decides whether the order is born `Paid`.
     * The state was written by `PaymentService::processWhatsapp()` / `processTelegram()` from the
     * shopper's own initiation, so it is the server's record of what they chose — the same source
     * every other `payment_type` branch in that handler already reads (`'PhonePe'`, `'toyyibpay'`,
     * `'Tap'`, `'benefit'` all test `$requests_data['payment_type']`).
     *
     * A NON-RELAY TYPE PASSES THROUGH UNTOUCHED, AND THAT IS THE LOAD-BEARING HALF. `canonicalise()`
     * answers null for `cod`, `stripe`, `payu` and the other forty-nine spellings, so this returns
     * null before it reads any flag. Refusing those would stop every checkout on the platform,
     * which is worse than the defect this closes — `RelayChannelOrderGateTest::test_the_storefront
     * _return_is_untouched_for_a_non_relay_payment_type` drives three of them and the mutation run
     * refuses one on purpose to prove that case can see it. An ABSENT `payment_type` is likewise
     * null and likewise passes.
     *
     * THE STORE IS THE CALLER'S TO RESOLVE, and it must be the store the ORDER LANDS ON. In that
     * handler the order is written against `getStore($requests_data['slug'])`, re-resolved from the
     * stored state below the claim — not against the `$store` the top of the method holds for the
     * ROUTE's slug. Those differ whenever the return URL names a different store from the checkout
     * (a session cookie is the browser's), and it was measured: a checkout initiated on store A and
     * returned through `{B-slug}/get-payment-status` writes A's order. Reading B's flag there would
     * be a gate that asks one store and credits another.
     *
     * @param  mixed  $storeId      the store the order will be written to
     * @param  mixed  $paymentType  the value the SERVER stored at initiation
     */
    public static function flagRefusalFor($storeId, $paymentType): ?string
    {
        $channel = self::canonicalise($paymentType);

        if ($channel === null) {
            return null;
        }

        return self::isEnabledFor($channel, $storeId) ? null : self::DISABLED_REFUSAL;
    }
}
