<?php

namespace Tests\Support\Marketing;

use App\Services\Payments\Refunds\RefundDriver;
use App\Services\Payments\Refunds\RefundOutcome;

/**
 * A LOCAL REFUND DRIVER, SO A SETTLEMENT IS REAL WITHOUT A PROVIDER.
 *
 * `RefundDriver`'s own contract, answering from a static: there is no HTTP client here, no host and
 * no credential. `RefundOutcome::settled()` is handed a provider reference because it throws
 * without one, which is what makes a fabricated settlement impossible in production and is why the
 * fake has to supply one here.
 */
final class FakeExchangeRefundDriver implements RefundDriver
{
    public static string $answer = 'settled';

    /** @var array<string, mixed> */
    public static array $seen = [];

    public function paymentType(): string
    {
        return 'stripe';
    }

    public function supportsPartialRefund(): bool
    {
        return true;
    }

    public function refund(
        string $captureReference,
        int $amountInMinorUnits,
        string $currencyCode,
        string $idempotencyKey
    ): RefundOutcome {
        self::$seen = [
            'capture' => $captureReference,
            'minor' => $amountInMinorUnits,
            'currency' => $currencyCode,
            'idempotency' => $idempotencyKey,
        ];

        return self::$answer === 'settled'
            ? RefundOutcome::settled('re_FAKE_' . $amountInMinorUnits, $amountInMinorUnits, $currencyCode)
            : RefundOutcome::pending('accepted, not confirmed');
    }
}
