<?php

namespace App\Services\Payments\Refunds;

/**
 * WHICH PAYMENT TYPES HAVE A REFUND RAIL — one list, and it is EMPTY, with the measurement that
 * made it empty rather than a shrug.
 * =================================================================================================
 *
 * The owner's `I6` ruling refused a blanket deferral and asked for *"supported refund rails ...
 * Respect provider capabilities ... Missing credentials or provider capabilities are genuine
 * dependencies, not authorization to fabricate functionality."* So this file answers the two
 * questions a rail actually needs answered, for every gateway in the platform, and a gateway is
 * either implemented or **explicitly unsupported with the provider reason**. Nothing is half.
 *
 * A payment type joins `DRIVERS` only when a {@see RefundDriver} meets that interface's whole
 * contract WITH EVIDENCE — the same rule, in the same words, that
 * `App\Services\Payments\Reconciliation\CaptureVerifierRegistry` states for the other direction of
 * the same money.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE TWO AXES, AND THE MEASUREMENT: **THEIR INTERSECTION IS EMPTY**
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * **AXIS A — is the provider's refund contract available IN THIS REPOSITORY?** For ten gateways it
 * is, because the provider's own SDK is a composer dependency and installed: `stripe/stripe-php`,
 * `mollie/laravel-mollie`, `braintree/braintree_php`, `midtrans/midtrans-php`, `xendit/xendit-php`,
 * `iyzico/iyzipay-php`, `authorizenet/authorizenet`, `yoomoney/yookassa-sdk-php`,
 * `srmklive/paypal`, `coingate/coingate-php`. An SDK shipped by the provider IS the provider's own
 * documented contract, so writing a driver against one invents nothing. For every other arm of
 * `PaymentService::process()` there is no contract here at all, and `gatewayRequirements()` says so
 * gateway by gateway.
 *
 * **AXIS B — is the ORIGINAL CAPTURED PAYMENT identifiable?** This is the axis that decides, and it
 * is the one nobody had measured. A refund names the capture in the PROVIDER's identifier, and the
 * platform's only durable record of a capture is `order_gateway_references`. Measured by reading
 * `GuardsGatewayReturn::gatewayTransactionIdentity()`, which is the single producer of that
 * column's value: it reads a provider reference for **exactly three** labels —
 *
 *     khalti              `payload.token`
 *     cinetpay            `cpm_trans_id`
 *     storefront-return   `tap_id`   (supplied by the Tap and benefit rails only)
 *
 * — and every other label takes the method's `return $absent` branch. There are **eight** claim
 * labels in the whole application (`authorizenet`, `cinetpay`, `easebuzz`, `khalti`, `nmi`,
 * `paiementpro`, `payu`, `storefront-return`), and `storefront-return` is shared by **28 distinct
 * `PaymentService::process*` methods** of which **26 send no reference** — a figure that file pins
 * itself. What those rails record instead is `checkout:<nonce>`: **the platform's own nonce**,
 * minted by this server, which names no payment at any provider. `orders` carries no gateway
 * reference of any kind either — not `payment_id`, not `transaction_id`, not `txn_id`, measured and
 * recorded in `2026_10_30_000100_create_order_gateway_references_table.php`.
 *
 * **SO: A ∩ B = ∅.** Not one of the ten gateways whose refund contract is in this repository
 * records the provider's own capture identifier, and not one of the three that records an
 * identifier has a refund contract here. A driver for Stripe could be written today and would have
 * **nothing to pass as `payment_intent` or `charge`**; a driver for Tap has a capture id and no
 * contract to use it with. That is the *"original captured payments"* clause of `I6` as a
 * measurement, and it is a **genuine dependency** in the ruling's own words — not a licence to
 * fabricate, and not a reason to defer the rail, which is why the rail exists and is empty.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT THIS CHANGES TODAY: NOTHING, AND THAT IS DELIBERATE AND ASSERTED
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `RefundIntegrityService::hasGatewayRefundDriver()` was a hardcoded `return false` and is now a
 * lookup here. With `DRIVERS` empty it answers `false` for every type, so every caller that
 * depends on that falseness being honest — the service itself, `OrderReplacement` (twice) and
 * `App\Support\Metrics\CompletedRefunds` — behaves exactly as before, and
 * `RefundIntegrityTest::test_no_gateway_refund_driver_exists` stays green on its own terms.
 * What has changed is that the answer is now DERIVED and the extension point is real: a driver
 * lands by adding one row here, and `OrderReplacement`'s docblock already promises it *"widens on
 * its own with no edit"*.
 *
 * **CLOSING THE GAP IS ONE DECISION AND IT IS NOT ENGINEERING'S.** It needs the provider's capture
 * identifier persisted at the return — which means either the owner confirming which gateways are
 * contractually in use (so a reference field can be read for those rails), or a schema decision.
 * `J261` asks it. Until then this file states the truth plainly instead of leaving callers to
 * assume, which is the reason `hasGatewayRefundDriver()` was a method and not a constant.
 */
/*
 * NOT `final`, AND THE REASON IS A GUARD THAT WOULD OTHERWISE BE UNTESTABLE. The key/name
 * agreement check in `for()` is the one thing here that stands between a mis-registered driver and
 * a refund sent to the WRONG PROVIDER'S API -- money moved to the wrong place, unrecoverable from
 * this server. With the map a private constant and the class sealed, no test can register a driver
 * to drive it, and `CaptureVerifierRegistry` has exactly the same guard with exactly nothing
 * driving it. {@see drivers()} is the seam, and `GatewayRefundRailTest` uses it in both directions.
 */
class RefundDriverRegistry
{
    /** @var array<string, class-string<RefundDriver>> payment type => driver. Empty; see above. */
    private const DRIVERS = [];

    /**
     * The map, as one overridable read.
     *
     * Production never overrides it. A test does, to drive the agreement guard below; see the note
     * on the class.
     *
     * @return array<string, class-string<RefundDriver>>
     */
    protected function drivers(): array
    {
        return self::DRIVERS;
    }

    /*
     * ══════════════════════════════════════════════════════════════════════════════════════════════
     * WHY EACH GATEWAY IS UNSUPPORTED — the reason a MERCHANT is given, per gateway.
     * ══════════════════════════════════════════════════════════════════════════════════════════════
     *
     * KEYED ON THE CAUSE RATHER THAN ON A LIST OF GATEWAY NAMES, which is this repository's own
     * census rule: a list of names is always short by the one nobody thought of, and
     * `PaymentService::process()` has 57 arms. So the DEFAULT is `NO_CONTRACT` and a gateway is
     * named only when its cause is something MORE SPECIFIC than that — which is the safe-set
     * inversion, with "no refund contract is available here" as the safe default answer for an
     * unthought-of spelling.
     */

    /** The provider's refund contract is in this repository; the capture it would name is not. */
    public const NO_CAPTURE_REFERENCE = 'no_provider_capture_reference_is_recorded';

    /** A capture reference exists; no refund contract for this provider exists here. */
    public const NO_REFUND_CONTRACT = 'no_provider_refund_contract_is_available_here';

    /** Neither. The ordinary case. */
    public const NO_CONTRACT_AND_NO_REFERENCE = 'neither_a_refund_contract_nor_a_capture_reference';

    /** The merchant hands the money back themselves; there is nothing to call. */
    public const NO_GATEWAY_NEEDED = 'the_merchant_returns_the_money_by_hand';

    /**
     * Payment types whose refund CONTRACT is available here (the provider's own SDK is installed)
     * and whose capture reference is not recorded. Spelled as `orders.payment_type` stores them —
     * including the capitalisation `PaymentService::process()`'s own `case` labels use, because
     * that is what reaches the column.
     *
     * @var list<string>
     */
    private const CONTRACT_WITHOUT_A_CAPTURE_REFERENCE = [
        'stripe', 'mollie', 'Braintree', 'midtrans', 'Xendit', 'iyzipay',
        'AuthorizeNet', 'yookassa', 'paypal', 'coingate',
    ];

    /**
     * Payment types that DO record the provider's own capture reference at the gateway return, and
     * for which no refund contract exists in this repository.
     *
     * Measured from `GuardsGatewayReturn::gatewayTransactionIdentity()`: khalti's nested
     * `payload.token`, cinetpay's `cpm_trans_id`, and `tap_id`, which only the Tap and benefit
     * rails supply.
     *
     * @var list<string>
     */
    private const CAPTURE_REFERENCE_WITHOUT_A_CONTRACT = ['khalti', 'cinetpay', 'Tap', 'benefit'];

    /**
     * MEMOISED PER INSTANCE, because `supports()` is asked up to three times in one
     * `RefundIntegrityService::settlementStatusFor()` call (the gate, the log's `has_driver`, and
     * `unsupportedReason()`) and each one used to construct a driver through the container.
     *
     * Keyed on the NORMALISED type, and `false` is a distinct cached value from "not yet asked", so
     * a type with no driver is not re-resolved either. The registry is resolved fresh per request,
     * so nothing here outlives one.
     *
     * @var array<string, RefundDriver|false>
     */
    private array $resolved = [];

    public function for(?string $paymentType): ?RefundDriver
    {
        $type = $this->normalise($paymentType);

        if ($type === '') {
            return null;
        }

        if (array_key_exists($type, $this->resolved)) {
            return $this->resolved[$type] === false ? null : $this->resolved[$type];
        }

        $class = $this->drivers()[$type] ?? null;

        if ($class === null) {
            $this->resolved[$type] = false;

            return null;
        }

        /*
         * A DRIVER THAT CANNOT BE BUILT IS "NO DRIVER", NOT AN HTTP 500 OVER A REFUND.
         *
         * `app($class)` had no catch, so a driver whose constructor threw -- a missing credential
         * read eagerly, a container binding that is not there -- turned a merchant's refund into a
         * 500 instead of the refusal this whole file exists to produce. `I6`'s own sentence is
         * *"Missing credentials or provider capabilities are genuine dependencies, not authorization
         * to fabricate functionality"*, and the fail-closed direction for a dependency that is
         * absent is the refusal, not a crash: `settlementStatusFor()` then records "approved, not
         * settled", which is the true statement.
         *
         * `critical` RATHER THAN `warning`: a registered driver that cannot be constructed means a
         * rail the platform believes it has is not there, and every refund on that type is silently
         * taking the no-driver path. That is a reconciliation fact somebody has to see.
         */
        try {
            $driver = app($class);
        } catch (\Throwable $theDriverCouldNotBeBuilt) {
            \Illuminate\Support\Facades\Log::critical('A registered refund driver could not be constructed; the payment type is treated as having none', [
                'payment_type' => $type,
                'driver' => $class,
                'reason' => $theDriverCouldNotBeBuilt->getMessage(),
                'effect' => 'Refunds on this type record "approved, not settled" rather than '
                    . 'claiming a settlement, and the merchant is shown the no-rail refusal. I6: '
                    . 'a missing capability is a dependency, not a licence to fabricate one.',
            ]);

            $this->resolved[$type] = false;

            return null;
        }

        /*
         * THE KEY AND THE DRIVER'S OWN NAME MUST AGREE, or a refund for one provider could be sent
         * to another's API — a mistake that moves money to the wrong place and is unrecoverable
         * from here. A mismatch is a programming error and is treated as "no driver" rather than
         * trusted. The same guard, verbatim in substance, as `CaptureVerifierRegistry::for()`.
         */
        $agrees = $driver instanceof RefundDriver
            && $this->normalise($driver->paymentType()) === $type;

        $this->resolved[$type] = $agrees ? $driver : false;

        return $agrees ? $driver : null;
    }

    public function supports(?string $paymentType): bool
    {
        return $this->for($paymentType) !== null;
    }

    /** @return list<string> */
    public function paymentTypes(): array
    {
        return array_keys($this->drivers());
    }

    /**
     * WHY this payment type has no rail, as one of the four causes above.
     *
     * `null` when a driver DOES exist, so a caller cannot print a refusal reason for a supported
     * rail — the shape that produces a screen saying "unsupported" over a refund that worked.
     */
    public function unsupportedReason(?string $paymentType): ?string
    {
        if ($this->supports($paymentType)) {
            return null;
        }

        $type = $this->normalise($paymentType);

        if (in_array($type, $this->normaliseAll(
            \App\Services\RefundIntegrityService::OFFLINE_PAYMENT_TYPES
        ), true)) {
            return self::NO_GATEWAY_NEEDED;
        }

        if (in_array($type, $this->normaliseAll(self::CONTRACT_WITHOUT_A_CAPTURE_REFERENCE), true)) {
            return self::NO_CAPTURE_REFERENCE;
        }

        if (in_array($type, $this->normaliseAll(self::CAPTURE_REFERENCE_WITHOUT_A_CONTRACT), true)) {
            return self::NO_REFUND_CONTRACT;
        }

        return self::NO_CONTRACT_AND_NO_REFERENCE;
    }

    /**
     * The whole matrix, for a reviewer and for `gatewayRequirements()`.
     *
     * @return array<string, string> payment type => cause
     */
    public function unsupportedMatrix(): array
    {
        $matrix = [];

        foreach (array_merge(
            self::CONTRACT_WITHOUT_A_CAPTURE_REFERENCE,
            self::CAPTURE_REFERENCE_WITHOUT_A_CONTRACT,
            \App\Services\RefundIntegrityService::OFFLINE_PAYMENT_TYPES
        ) as $type) {
            $matrix[$type] = (string) $this->unsupportedReason($type);
        }

        return $matrix;
    }

    /**
     * Lower-cased and trimmed, so a driver cannot be missed by the capitalisation a `case` label
     * happens to use — `PaymentService::process()` spells seven of its arms with a capital
     * (`Razorpay`, `Sspay`, `Paytabs`, `Xendit`, `Tap`, `PhonePe`, `AuthorizeNet` among them) and
     * `RefundIntegrityService::resolveRefundStatus()` already lower-cases before comparing.
     * Matching it exactly is what keeps the two from disagreeing about one order.
     */
    private function normalise(?string $paymentType): string
    {
        return strtolower(trim((string) $paymentType));
    }

    /**
     * @param  list<string>  $types
     * @return list<string>
     */
    private function normaliseAll(array $types): array
    {
        return array_map(fn ($type) => $this->normalise($type), $types);
    }
}
