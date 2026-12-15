<?php

namespace App\Services\Payments\Refunds;

use net\authorize\api\constants\ANetEnvironment;
use net\authorize\api\contract\v1 as AnetAPI;
use net\authorize\api\controller as AnetController;

/**
 * THE REAL AUTHORIZE.NET CONVERSATION — the ONE class in this rail that names Authorize.Net's SDK.
 * =================================================================================================
 *
 * Bound to {@see AuthorizeNetRefundApi} in `AppServiceProvider` and never bound in a test.
 * `AuthorizeNetGatewayRefundTest` asserts, over comment-stripped source, that `net\authorize`
 * appears in this file and in NO other file of the rail — the same census the first four rails
 * carry, for the reason CLAUDE.md §3 records: a provider call written into the driver would reach
 * Authorize.Net from a test run, and on this rail the call it would reach is a `refundTransaction`.
 *
 * **EVERY FIELD NAME BELOW COMES FROM THIS REPOSITORY, NOT FROM MEMORY.** The transaction types are
 * `AnetApiSchema.xsd`'s `transactionTypeEnum`; `refTransId`, `refId`, `order.invoiceNumber`,
 * `amount` and `payment` are that schema's `transactionRequestType` and `orderType` elements, with
 * their `maxLength`s; the masked-card accessors are `CreditCardMaskedType`'s; the approval rule is
 * the one `AuthorizeNetPaymnetController::getOrderPaymentStatus()` already applies to its own
 * capture, with that handler's own comment as the authority for what it means.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * NO PROCESS-GLOBAL STATE AT ALL, WHICH IS UNUSUAL AMONG THE FIVE
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * Xendit's `Configuration::getDefaultConfiguration()` and midtrans's `Config::$serverKey` are
 * static, so their rails have to work to keep one tenant's key out of another's call. Authorize.Net
 * takes its credential as a `MerchantAuthenticationType` object ON THE REQUEST, and the
 * environment as an argument to `executeWithApiResponse()` — both per call, neither static. So the
 * tenancy control on this rail is simply that both come from the same `$credentials` array the
 * driver read from the capture's own store, and there is no singleton to avoid.
 *
 * NOTHING HERE DECIDES ANYTHING. Every method flattens the provider's answer and returns; which
 * answers mean what is {@see AuthorizeNetRefundDriver}'s, where it can be tested.
 */
class AuthorizeNetSdkRefundApi implements AuthorizeNetRefundApi
{
    /** `transactionTypeEnum`, from the installed `AnetApiSchema.xsd`. */
    public const TYPE_REFUND = 'refundTransaction';
    public const TYPE_VOID = 'voidTransaction';

    /**
     * The value of `authorizenet_mode` that means the live endpoint.
     *
     * The SAME comparison the capture makes — `$admin_payment_setting['authorizenet_mode'] == 'live'`
     * in `AuthorizeNetPaymnetController::getOrderPaymentStatus()`. It is a constant here so that
     * the refund can never disagree with the capture about which server took the money.
     */
    public const LIVE_MODE = 'live';

    /** @param  array{login_id: string, transaction_key: string, mode: string}  $credentials */
    public function transaction(array $credentials, string $transactionId): array
    {
        $request = new AnetAPI\GetTransactionDetailsRequest();
        $request->setMerchantAuthentication($this->authentication($credentials));
        $request->setTransId($transactionId);

        $controller = new AnetController\GetTransactionDetailsController($request);
        $response = $controller->executeWithApiResponse($this->endpoint($credentials));

        $details = $this->resultCodeOf($response) === 'Ok' && method_exists($response, 'getTransaction')
            ? $response->getTransaction()
            : null;

        if (empty($details)) {
            return [
                'found' => false,
                'status' => null,
                'amount' => null,
                'amount_is_settled' => false,
                'card_number' => null,
                'card_expiry' => null,
            ];
        }

        /* THE SETTLED FIGURE WHEN THERE IS ONE, AND THE AUTHORIZED FIGURE OTHERWISE -- and which of
           the two is reported, because they are not the same claim. A capture that has not settled
           has no settle amount, and the driver may only void such a capture in FULL, so it needs to
           know whether the figure it is comparing against is the final one. */
        $settled = $this->money($details, 'getSettleAmount');
        $authorized = $this->money($details, 'getAuthAmount');

        $card = $this->maskedCard($details);

        return [
            'found' => true,
            'status' => $this->text($details, 'getTransactionStatus'),
            'amount' => $settled ?? $authorized,
            'amount_is_settled' => $settled !== null,
            'card_number' => $card['number'],
            'card_expiry' => $card['expiry'],
        ];
    }

    /** @param  array{login_id: string, transaction_key: string, mode: string}  $credentials */
    public function refund(
        array $credentials,
        string $captureTransactionId,
        string $amount,
        string $maskedCardNumber,
        string $maskedCardExpiry,
        string $reference
    ): array {
        /* THE PROVIDER'S OWN MASKED VALUES GO BACK AS THE PAYMENT ELEMENT. This platform stores no
           card data -- `AuthorizeNetPaymnetController` reads `$input['cardNumber']` from the
           request and never persists it -- so these came from Authorize.Net's own answer about this
           very transaction one call ago. No CVV is sent: there is none to send, and
           `cardCode` is optional in the schema. */
        $card = new AnetAPI\CreditCardType();
        $card->setCardNumber($maskedCardNumber);
        $card->setExpirationDate($maskedCardExpiry);

        $payment = new AnetAPI\PaymentType();
        $payment->setCreditCard($card);

        $transaction = new AnetAPI\TransactionRequestType();
        $transaction->setTransactionType(self::TYPE_REFUND);
        $transaction->setAmount($amount);
        $transaction->setPayment($payment);
        $transaction->setRefTransId($captureTransactionId);
        /* NO `setCurrencyCode()`. See `AuthorizeNetRefundDriver` on rule 3: the capture sends none
           either, so both resolve to the merchant account's own currency and the two cannot
           disagree. Sending one here would be the only way to make them. */
        $transaction->setOrder($this->marker($reference));

        return $this->send($credentials, $transaction, $reference);
    }

    /** @param  array{login_id: string, transaction_key: string, mode: string}  $credentials */
    public function void(array $credentials, string $captureTransactionId, string $reference): array
    {
        $transaction = new AnetAPI\TransactionRequestType();
        $transaction->setTransactionType(self::TYPE_VOID);
        $transaction->setRefTransId($captureTransactionId);
        /* NO AMOUNT AND NO PAYMENT ELEMENT. A void cancels the whole capture; the schema leaves
           both optional and there is nothing partial to express. */
        $transaction->setOrder($this->marker($reference));

        return $this->send($credentials, $transaction, $reference);
    }

    /**
     * Execute a `createTransaction` and flatten its answer.
     *
     * **THE APPROVAL RULE IS NOT INVENTED HERE.** It is the one the capture in
     * `AuthorizeNetPaymnetController::getOrderPaymentStatus()` applies, and that handler's own
     * comment is the authority for why both halves are needed: *"the gate above — getResultCode()
     * == "Ok" AND a non-null $tresponse->getMessages() — is Authorize.Net's own approved/declined
     * distinction, not merely 'the API call worked': a declined transaction populates getErrors()
     * and leaves getMessages() null."* A refund rail that read only the result code would report a
     * declined refund as made.
     *
     * @param  array{login_id: string, transaction_key: string, mode: string}  $credentials
     * @return array{approved: bool, id: ?string, code: ?string, message: ?string}
     */
    private function send(array $credentials, AnetAPI\TransactionRequestType $transaction, string $reference): array
    {
        $request = new AnetAPI\CreateTransactionRequest();
        $request->setMerchantAuthentication($this->authentication($credentials));
        $request->setRefId($reference);
        $request->setTransactionRequest($transaction);

        $controller = new AnetController\CreateTransactionController($request);
        $response = $controller->executeWithApiResponse($this->endpoint($credentials));

        $resultCode = $this->resultCodeOf($response);
        $result = $resultCode === 'Ok' && method_exists($response, 'getTransactionResponse')
            ? $response->getTransactionResponse()
            : null;

        $approved = ! empty($result)
            && method_exists($result, 'getMessages')
            && ! empty($result->getMessages());

        [$code, $message] = $approved
            ? $this->firstTransactionMessage($result)
            : $this->refusal($response, $result, $resultCode);

        return [
            'approved' => $approved,
            /* THE TRANSACTION ID WHETHER OR NOT IT WAS APPROVED. A declined refund still has one,
               and `RefundOutcome::rejected()` takes a provider reference for exactly that reason:
               an operator reconciling a refusal needs the transaction Authorize.Net refused. */
            'id' => $this->text($result, 'getTransId'),
            'code' => $code,
            'message' => $message,
        ];
    }

    /**
     * WHY AUTHORIZE.NET SAID NO, in its own words — the transaction's errors first, then the
     * request-level messages.
     *
     * BOTH, BECAUSE THEY FAIL IN DIFFERENT PLACES. A declined refund populates
     * `TransactionResponseType::getErrors()` while the request-level `resultCode` can still be
     * `Ok`; a rejected REQUEST (bad credentials, a field the provider will not take) populates the
     * request-level `messages` and returns no transaction response at all. Reading only one of the
     * two would hand the merchant *"Authorize.Net did not make this refund."* with no reason in
     * half the cases, which is the refusal-nobody-can-read trap this rail's own refusals exist to
     * avoid.
     *
     * @param  mixed  $response
     * @param  mixed  $result
     * @return array{0: ?string, 1: ?string}
     */
    private function refusal($response, $result, ?string $resultCode): array
    {
        if (! empty($result) && method_exists($result, 'getErrors')) {
            $errors = $result->getErrors();

            if (is_array($errors) && $errors !== []) {
                $first = $errors[0];

                return [$this->text($first, 'getErrorCode'), $this->text($first, 'getErrorText')];
            }
        }

        if (! empty($response) && method_exists($response, 'getMessages')) {
            $messages = $response->getMessages();

            if (! empty($messages) && method_exists($messages, 'getMessage')) {
                $list = $messages->getMessage();

                if (is_array($list) && $list !== []) {
                    return [$this->text($list[0], 'getCode'), $this->text($list[0], 'getText')];
                }
            }
        }

        /* NOTHING AT ALL -- not even a result code. Reported as such rather than as an empty
           string, so the driver's refusal says "Authorize.Net gave no reason" instead of trailing
           off. */
        return [$resultCode, null];
    }

    /**
     * The transaction's own first message, for an APPROVED answer.
     *
     * @param  mixed  $result
     * @return array{0: ?string, 1: ?string}
     */
    private function firstTransactionMessage($result): array
    {
        $messages = method_exists($result, 'getMessages') ? $result->getMessages() : null;

        if (is_array($messages) && $messages !== []) {
            return [$this->text($messages[0], 'getCode'), $this->text($messages[0], 'getDescription')];
        }

        return [null, null];
    }

    /**
     * The 20-character marker, on the request-level `refId` and on the transaction's
     * `order.invoiceNumber`.
     *
     * TWO FIELDS FOR ONE VALUE, DELIBERATELY. `refId` comes back on the response and is the natural
     * request reference; `order.invoiceNumber` is the one Authorize.Net returns in its own
     * transaction LISTS (`TransactionSummaryType::getInvoiceNumber()`), which is what makes a
     * duplicate findable by an operator in the merchant interface. Both are `maxLength 20` in the
     * schema and the driver has already cut the marker to that length.
     */
    private function marker(string $reference): AnetAPI\OrderType
    {
        $order = new AnetAPI\OrderType();
        $order->setInvoiceNumber($reference);

        return $order;
    }

    /** @param  array{login_id: string, transaction_key: string, mode: string}  $credentials */
    private function authentication(array $credentials): AnetAPI\MerchantAuthenticationType
    {
        $authentication = new AnetAPI\MerchantAuthenticationType();
        $authentication->setName((string) ($credentials['login_id'] ?? ''));
        $authentication->setTransactionKey((string) ($credentials['transaction_key'] ?? ''));

        return $authentication;
    }

    /**
     * Live or sandbox, from the capture's own store's `authorizenet_mode`.
     *
     * NO DEFAULT TO PRODUCTION AND NO DEFAULT TO SANDBOX: the driver refuses before it gets here
     * when the mode is not set, because either default is a refund sent to the server that did not
     * take the money. See {@see AuthorizeNetRefundApi} on why the mode is a credential.
     *
     * @param  array{login_id: string, transaction_key: string, mode: string}  $credentials
     */
    private function endpoint(array $credentials): string
    {
        return strtolower(trim((string) ($credentials['mode'] ?? ''))) === self::LIVE_MODE
            ? ANetEnvironment::PRODUCTION
            : ANetEnvironment::SANDBOX;
    }

    /**
     * The masked card Authorize.Net reported for this transaction.
     *
     * @param  mixed  $details
     * @return array{number: ?string, expiry: ?string}
     */
    private function maskedCard($details): array
    {
        $payment = method_exists($details, 'getPayment') ? $details->getPayment() : null;
        $card = ! empty($payment) && method_exists($payment, 'getCreditCard')
            ? $payment->getCreditCard()
            : null;

        if (empty($card)) {
            /* NOT A CARD, OR AUTHORIZE.NET DID NOT SAY. A bank account or a token capture lands
               here (`PaymentMaskedType` declares `bankAccount` and `tokenInformation` too), and the
               driver refuses rather than sending a refund with no payment element. */
            return ['number' => null, 'expiry' => null];
        }

        return [
            'number' => $this->text($card, 'getCardNumber'),
            'expiry' => $this->text($card, 'getExpirationDate'),
        ];
    }

    /**
     * The request-level result code (`Ok` / `Error`), or null.
     *
     * @param  mixed  $response
     */
    private function resultCodeOf($response): ?string
    {
        if (empty($response) || ! method_exists($response, 'getMessages')) {
            return null;
        }

        $messages = $response->getMessages();

        if (empty($messages) || ! method_exists($messages, 'getResultCode')) {
            return null;
        }

        return $this->text($messages, 'getResultCode');
    }

    /**
     * A string property of an SDK model, or null — never `''`, so the driver's "named nothing"
     * branches are reachable.
     *
     * `method_exists()` rather than a blind call, for the reason the other four rails' seams give:
     * this is the boundary between a generated client and this platform, and a model that loses an
     * accessor must produce a null the driver refuses on, not a fatal error inside a refund.
     *
     * @param  mixed  $model
     */
    private function text($model, string $accessor): ?string
    {
        if (empty($model) || ! is_object($model) || ! method_exists($model, $accessor)) {
            return null;
        }

        $value = $model->{$accessor}();

        if ($value === null || ! is_scalar($value) || trim((string) $value) === '') {
            return null;
        }

        return (string) $value;
    }

    /**
     * A numeric property as a major-unit decimal string, or null.
     *
     * `number_format` with an explicit `.` and no thousands separator: `"1,070.00"` is not a number
     * to any payment API, and this value is compared and sent.
     *
     * @param  mixed  $model
     */
    private function money($model, string $accessor): ?string
    {
        if (empty($model) || ! is_object($model) || ! method_exists($model, $accessor)) {
            return null;
        }

        $value = $model->{$accessor}();

        if ($value === null || ! is_numeric($value)) {
            return null;
        }

        return number_format((float) $value, 2, '.', '');
    }
}
