<?php

namespace App\Services\Payments\Refunds;

/**
 * THE ONLY CONVERSATION THIS PLATFORM HAS WITH AUTHORIZE.NET ABOUT A REFUND — an interface, so a
 * test can drive every branch of {@see AuthorizeNetRefundDriver} without a packet leaving the
 * container.
 * =================================================================================================
 *
 * THE REASON IS A MEASURED INCIDENT, NOT TIDINESS. CLAUDE.md §3: *"THIS CONTAINER HAS OUTBOUND
 * EGRESS, AND A DOCUMENT SAYING OTHERWISE SENT A FABRICATED BEARER TOKEN TO A LIVE PAYMENT
 * PROVIDER."* `https_proxy` is set and provider hosts are not in `no_proxy`, so a test that builds
 * `net\authorize\api\controller\CreateTransactionController` and executes it really reaches
 * Authorize.Net — with whatever login id the fixture invented, and on a `refundTransaction`. With
 * the conversation behind this interface the only class that names the SDK is
 * {@see AuthorizeNetSdkRefundApi}, it is bound in `AppServiceProvider`, and no test binds it.
 * `AuthorizeNetGatewayRefundTest` asserts that over comment-stripped source.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THREE CREDENTIALS, AND THE ENVIRONMENT IS ONE OF THEM
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `login_id`, `transaction_key` and `mode`, read from the CAPTURE'S OWN STORE — the same three
 * settings the charge uses (`authorizenet_login_id`, `authorizenet_transaction_key`,
 * `authorizenet_mode`, measured in `AuthorizeNetPaymnetController::getOrderPaymentStatus()`).
 *
 * **THE ENVIRONMENT MUST TRAVEL WITH THE KEYS, AND THAT IS NOT TRUE OF THE OTHER FOUR RAILS.**
 * Stripe, Mollie and Xendit encode live-or-test IN the key, and Braintree carries it as an
 * explicit field. Authorize.Net's login id does NOT say which environment it belongs to: the
 * capture chooses between `ANetEnvironment::PRODUCTION` and `::SANDBOX` on a separate
 * `authorizenet_mode` setting. So a refund that read the keys and defaulted the environment would
 * send a sandbox refund for a live capture — accepted by the wrong server, reported as made, and
 * the customer never paid back. The mode is a credential here for exactly that reason, and
 * {@see AuthorizeNetRefundDriver} refuses when it is missing rather than choosing one.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * `transaction()` RATHER THAN `capture()`, BECAUSE IT IS ASKED ABOUT BOTH
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The other four rails name this method `capture()`: they read the payment and nothing else. This
 * one reads ANY transaction by id — the capture before the refund is made, and then the REFUND
 * itself, because `transactionStatus` is the only place on this rail where a settlement can ever be
 * established. Calling it `capture()` would make the second call read as a mistake.
 *
 * EVERY METHOD ANSWERS A FLAT ARRAY and throws only for a transport or API failure. The driver maps
 * the array; `RefundOutcome` holds the four honest answers.
 */
interface AuthorizeNetRefundApi
{
    /**
     * Read the transaction Authorize.Net knows as `$transactionId` — a capture, or a refund.
     *
     * `status` is one of the provider's own `transactionStatusEnum` values, measured from
     * `vendor/authorizenet/authorizenet/AnetApiSchema.xsd`: `authorizedPendingCapture`,
     * `capturedPendingSettlement`, `settledSuccessfully`, `refundPendingSettlement`,
     * `refundSettledSuccessfully`, `voided`, `declined`, `expired`, `chargeback` and the rest. The
     * driver's whole decision rests on it, which is why it is read from
     * `TransactionDetailsType::getTransactionStatus()` and not inferred from an amount.
     *
     * `amount` is the SETTLED figure when Authorize.Net reports one (`getSettleAmount()`) and the
     * authorized figure otherwise (`getAuthAmount()`), as a major-unit decimal string.
     *
     * **`amount_is_settled` SAYS WHICH OF THE TWO IT IS, AND THE DRIVER REFUSES A REFUND WITHOUT
     * IT.** The figures are not interchangeable: an authorization may be captured for less than it
     * was taken for (the schema declares an `allowPartialAuth` transaction setting), so the
     * authorized figure can be LARGER than what settled, and a refund measured against it could be
     * bigger than the money Authorize.Net actually moved. The void path is the exception and
     * {@see AuthorizeNetRefundDriver} says why.
     *
     * **`currency` IS NOT IN THIS ANSWER, AND THE ABSENCE IS MEASURED.**
     * `TransactionDetailsType` declares no currency property at all — `grep -i currency` over the
     * installed class is empty. {@see AuthorizeNetRefundDriver} records what follows for
     * `RefundDriver` rule 3.
     *
     * `card_number` and `card_expiry` are Authorize.Net's own MASKED values, from
     * `TransactionDetailsType::getPayment()->getCreditCard()`, a `CreditCardMaskedType`. They are
     * read because the refund request carries a payment element; see {@see refund()}.
     *
     * @param  array{login_id: string, transaction_key: string, mode: string}  $credentials
     * @return array{found: bool, status: ?string, amount: ?string, amount_is_settled: bool, card_number: ?string, card_expiry: ?string}
     */
    public function transaction(array $credentials, string $transactionId): array;

    /**
     * Refund `$amount` (a major-unit decimal string) of a SETTLED capture.
     *
     * `transactionType` `refundTransaction` with `refTransId` set to the capture's id — both named
     * in the installed schema (`transactionTypeEnum`, and `transactionRequestType.refTransId`).
     *
     * **THE PAYMENT ELEMENT IS SENT FROM AUTHORIZE.NET'S OWN MASKED CARD, AND WHETHER THE PROVIDER
     * ACCEPTS IT IS THE ONE THING THIS RAIL CANNOT ESTABLISH HERE.** `transactionRequestType.payment`
     * is `minOccurs="0"` in the schema, so the schema permits its absence and says nothing about
     * whether a refund needs it; the installed SDK ships no sample code (`grep -rl refundTransaction
     * vendor/authorizenet/` matches the XSD and nothing else). The masked number and expiry the
     * provider itself reported for the capture are therefore sent, which is the only card value
     * this platform has — it stores no card data. If Authorize.Net refuses that form, the driver
     * reports `REJECTED` carrying the provider's own message, no money moves and nothing is
     * recorded as refunded. Named as a residual on `P04-P6-05` rather than guessed at: a sandbox
     * credential would settle it in one call, and this container must not make it.
     *
     * `$reference` is a 20-character marker (the schema's `maxLength` for both `refId` and
     * `order.invoiceNumber`) derived from the executor's idempotency key. **IT IS NOT AN
     * IDEMPOTENCY GUARANTEE** — see {@see AuthorizeNetRefundDriver} on what Authorize.Net offers
     * instead and what guards a duplicate here.
     *
     * No currency is sent. See {@see AuthorizeNetRefundDriver} on rule 3.
     *
     * @param  array{login_id: string, transaction_key: string, mode: string}  $credentials
     * @return array{approved: bool, id: ?string, code: ?string, message: ?string}
     */
    public function refund(
        array $credentials,
        string $captureTransactionId,
        string $amount,
        string $maskedCardNumber,
        string $maskedCardExpiry,
        string $reference
    ): array;

    /**
     * Cancel a capture that has NOT settled — `transactionType` `voidTransaction`, also from the
     * installed `transactionTypeEnum`.
     *
     * THE WHOLE CAPTURE, ALWAYS: a void carries no amount, so there is no partial form of it. The
     * driver refuses a partial request on a pre-settlement capture rather than voiding more than
     * was approved, which is the Braintree rail's rule and the same arithmetic reason.
     *
     * @param  array{login_id: string, transaction_key: string, mode: string}  $credentials
     * @return array{approved: bool, id: ?string, code: ?string, message: ?string}
     */
    public function void(array $credentials, string $captureTransactionId, string $reference): array;
}
