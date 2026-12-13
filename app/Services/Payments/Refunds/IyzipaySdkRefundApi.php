<?php

namespace App\Services\Payments\Refunds;

use Iyzipay\Model\CheckoutForm;
use Iyzipay\Model\PaymentItem;
use Iyzipay\Model\Refund;
use Iyzipay\Model\Status;
use Iyzipay\Options;
use Iyzipay\Request\CreateRefundRequest;
use Iyzipay\Request\RetrieveCheckoutFormRequest;

/**
 * THE REAL IYZICO CONVERSATION — the ONE class in this rail that names iyzico's SDK.
 * =================================================================================================
 *
 * Bound to {@see IyzipayRefundApi} in `AppServiceProvider` and never bound in a test.
 * `IyzipayGatewayRefundTest` asserts, over comment-stripped source, that `Iyzipay\` appears in this
 * file and in NO other file of the rail — the same census the first six rails carry, for the reason
 * CLAUDE.md §3 records: a provider call written into the driver would reach
 * `sandbox-api.iyzipay.com` from a test run, and on this rail the call it would reach is a REFUND.
 *
 * **EVERY FIELD BELOW COMES FROM THIS REPOSITORY, NOT FROM MEMORY.** `CheckoutForm::retrieve`,
 * `Refund::create`, `RetrieveCheckoutFormRequest`, `CreateRefundRequest`, `Options` and
 * `Status::SUCCESS` are the installed `iyzico/iyzipay-php`; the three credentials and the two base
 * URLs are `PaymentService::processIyziPay()`'s own, read by the same setting names.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * A FRESH `Options` PER CALL, WHICH IS WHY THERE IS NO STATIC HAZARD HERE
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * Midtrans's rail has to write a static `Config::$serverKey` immediately before each call because
 * its SDK has nowhere else to put a key. iyzico's `Options` is an ordinary object passed into every
 * call, so this class builds one per call from the credentials it is handed and touches nothing
 * global — Xendit's position rather than midtrans's. The binding is not a `singleton` all the same,
 * because nothing should be able to acquire a long-lived object that remembers one store's keys.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE `ip` FIELD: A TRUE VALUE OR NONE, NEVER AN INVENTED ONE
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `CreateRefundRequest` declares an `ip`, and `JsonBuilder::add()` omits a null, so the field is
 * simply absent when this platform has nothing true to put there (measured in the installed
 * library). Whether iyzico REQUIRES it on `/payment/refund` is **not establishable from this
 * repository** — the library is a thin client with no schema — so the choice is made on which error
 * is survivable: an absent `ip` risks a provider refusal, which this rail reports with iyzico's own
 * error code and moves no money, whereas a fabricated one would be invented data sent to a payment
 * provider. The residual is named on `P04-P6-05`.
 *
 * WHEN A TRUE VALUE EXISTS IT IS `SERVER_ADDR` — the address the refund is actually being sent
 * FROM, which is what the field means for a server-initiated refund. **DELIBERATELY NOT
 * `HTTP_CLIENT_IP` OR `HTTP_X_FORWARDED_FOR`**, which `PaymentService` and `PaytrController` do read
 * elsewhere: those are request HEADERS, so they are caller-supplied, and forwarding an
 * attacker-chosen string to a payment provider inside a refund payload is the shape this repository
 * keeps re-finding. It is validated as an IP before it is sent, and omitted otherwise — a merchant's
 * own address is never sent, because a refund is not made by the shopper and the merchant's address
 * is personal data with no business reaching iyzico.
 *
 * NOTHING HERE DECIDES ANYTHING. Every method flattens iyzico's answer and returns; which answers
 * mean what is {@see IyzipayRefundDriver}'s, where it can be tested.
 */
class IyzipaySdkRefundApi implements IyzipayRefundApi
{
    /**
     * The one `reason` this rail sends with a refund.
     *
     * iyzico accepts a free-text `reason`; a merchant refund through `OrderRefundController` is a
     * customer asking for their money back, so this is the true one — and the merchant's own
     * free-text reason on `order_refunds` is deliberately NOT forwarded, because it is
     * merchant-authored text going to a third party. `\Iyzipay\Model\RefundReason` declares a fixed
     * vocabulary (`double_payment`, `buyer_request`, `fraud`, `other`) and is NOT used here: this
     * platform's refund door records no such classification, so choosing one of those words would
     * assert something about the refund that nobody stated.
     */
    public const REASON = 'Customer refund';

    /** @param  array{api_key: string, secret_key: string, base_url: string}  $credentials */
    public function capture(array $credentials, string $checkoutToken): array
    {
        $request = new RetrieveCheckoutFormRequest();
        $request->setToken($checkoutToken);

        $form = CheckoutForm::retrieve($request, $this->options($credentials));

        if (empty($form)) {
            return [
                'found' => false,
                'status' => null,
                'payment_status' => null,
                'error_code' => null,
                'transaction_id' => null,
                'transaction_count' => 0,
                'amount' => null,
                'currency' => null,
            ];
        }

        $items = $form->getPaymentItems();
        $items = is_array($items) ? array_values($items) : [];
        $first = $items[0] ?? null;

        return [
            'found' => true,
            'status' => $this->text($form->getStatus()),
            'payment_status' => $this->text($form->getPaymentStatus()),
            'error_code' => $this->text($form->getErrorCode()),
            'transaction_id' => $first instanceof PaymentItem
                ? $this->text($first->getPaymentTransactionId())
                : null,
            /* REPORTED, NOT HIDDEN. A refund names ONE transaction and the storefront sends one
               basket item, so the driver refuses a payment that holds several rather than picking
               among them — see {@see IyzipayRefundApi::capture()}. */
            'transaction_count' => count($items),
            /* THE TRANSACTION'S OWN PAID PRICE, falling back to the payment's. `paidPrice` is what
               the buyer was charged (it exceeds `price` only with installment commission, and
               `processIyziPay()` sends `setEnabledInstallments(array(1))` — measured), so it is the
               figure a refund must stay inside. */
            'amount' => ($first instanceof PaymentItem ? $this->money($first->getPaidPrice()) : null)
                ?? $this->money($form->getPaidPrice()),
            'currency' => $this->text($form->getCurrency()),
        ];
    }

    /** @param  array{api_key: string, secret_key: string, base_url: string}  $credentials */
    public function refund(
        array $credentials,
        string $paymentTransactionId,
        string $amount,
        string $currencyCode,
        string $idempotencyKey
    ): array {
        $request = new CreateRefundRequest();
        $request->setPaymentTransactionId($paymentTransactionId);
        /* iyzico's own `RequestFormatter::formatPrice()` normalises this decimal string before it is
           signed, so the major-unit figure the driver computed is passed through unchanged. */
        $request->setPrice($amount);
        $request->setCurrency($currencyCode);
        $request->setReason(self::REASON);

        $ip = $this->callerAddress();

        if ($ip !== null) {
            $request->setIp($ip);
        }

        /* NO `conversationId`. See {@see IyzipayRefundApi::refund()}: iyzico documents no uniqueness
           semantics for it, so sending the executor's idempotency key there would look like a replay
           guard in the payload while guaranteeing nothing. The key ties this call to its refund row
           in the log instead. */
        $refund = Refund::create($request, $this->options($credentials));

        if (empty($refund)) {
            return ['accepted' => false, 'refused' => false, 'error_code' => null, 'reference' => null];
        }

        $status = strtolower(trim((string) $refund->getStatus()));

        if ($status !== strtolower(Status::SUCCESS)) {
            /*
             * A DEFINITE PROVIDER NO. iyzico RETURNS its refusals carrying `status: failure` and an
             * `errorCode`; nothing throws (unlike midtrans, whose client raises on any 4xx). So this
             * is the refused shape and the driver reports REJECTED — a retry is wrong. The
             * `errorMessage` is NOT carried out: it is provider prose that reaches a merchant's
             * screen through the outcome's reason, and the code is the part an operator can look up.
             */
            return [
                'accepted' => false,
                'refused' => true,
                'error_code' => $this->text($refund->getErrorCode()),
                'reference' => null,
            ];
        }

        return [
            'accepted' => true,
            'refused' => false,
            'error_code' => null,
            /* THE REFUND'S OWN IDENTITY AT IYZICO — `authCode`, not `paymentTransactionId`, which
               names the CAPTURE and is the same for every partial refund of it;
               `order_gateway_references` is UNIQUE on (store_id, gateway, reference), so recording
               the capture's id would collide on the second partial. */
            'reference' => $this->text($refund->getAuthCode()),
        ];
    }

    /**
     * iyzico's three credentials as one per-call `Options`. See the class note.
     *
     * @param  array{api_key: string, secret_key: string, base_url: string}  $credentials
     */
    private function options(array $credentials): Options
    {
        $options = new Options();
        /* THE NAMES ARE CROSSED AND THAT IS THE CHARGE PATH'S OWN MAPPING: the store setting called
           `iyzipay_private_key` is iyzico's `apiKey`. {@see IyzipayRefundApi} records why a swap
           would be refused for a reason naming neither key. */
        $options->setApiKey((string) ($credentials['api_key'] ?? ''));
        $options->setSecretKey((string) ($credentials['secret_key'] ?? ''));
        $options->setBaseUrl((string) ($credentials['base_url'] ?? ''));

        return $options;
    }

    /**
     * The address this refund is being sent from, or null when there is no true value. See the
     * class note on why it is `SERVER_ADDR` and never a request header.
     */
    private function callerAddress(): ?string
    {
        /* `request()->server()` RATHER THAN `$_SERVER` DIRECTLY, and the `?? null` this
           replaces was not the reason: `ServerAddressGuardTest` forbids the raw spelling
           outright, because the safe accessor reads the same bag and the project has already
           paid for the difference once -- /app-setting answered HTTP 500 with `Undefined
           array key "SERVER_ADDR"` at four sites that each looked locally harmless. This
           rail is reached from a queued job as well as a request, where the key is absent
           under the CLI SAPI, so the accessor is also the correct read here on its merits. */
        $address = request()->server('SERVER_ADDR');

        if (! is_string($address) || filter_var($address, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        return $address;
    }

    /**
     * A scalar from iyzico's typed model as a string, or null — never `''`, so the driver's "named
     * nothing" branches are reachable.
     *
     * @param  mixed  $value
     */
    private function text($value): ?string
    {
        if ($value === null || ! is_scalar($value) || trim((string) $value) === '') {
            return null;
        }

        return (string) $value;
    }

    /**
     * A numeric value as a major-unit decimal string, or null.
     *
     * `number_format` with an explicit `.` and no thousands separator: `"1,070.00"` is not a number
     * to any payment API, and this value is compared and sent.
     *
     * @param  mixed  $value
     */
    private function money($value): ?string
    {
        if ($value === null || ! is_numeric($value)) {
            return null;
        }

        return number_format((float) $value, 2, '.', '');
    }
}
