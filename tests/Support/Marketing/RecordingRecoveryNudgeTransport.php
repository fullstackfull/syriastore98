<?php

namespace Tests\Support\Marketing;

use App\Support\Marketing\RecoveryNudgeTransport;

/**
 * `MKT-007` — THE RECOVERY TRANSPORT A TEST BINDS, SO THAT NOTHING LEAVES THIS CONTAINER.
 *
 * {@see RecordingCampaignTransport}'s reasoning, for the other sender: this container HAS outbound
 * egress, so the protection is structural rather than a belief about the network. The only way a
 * recovery nudge leaves is through {@see RecoveryNudgeTransport}; a test rebinds it to this, and
 * `MAIL_MAILER=array` is a second independent stop.
 *
 * IT RECORDS WHAT IT WAS HANDED EVEN WHEN IT REFUSES, because the assertions that carry weight are
 * of the form "this address was never handed over" -- a hold count can be right for the wrong
 * reason, a transport that saw nothing cannot.
 */
final class RecordingRecoveryNudgeTransport implements RecoveryNudgeTransport
{
    /** @var list<array{store_id: int, address: string, customer_id: ?int, store_name: string, kind: string, subject_type: string, subject_id: int, accepted: bool}> */
    public array $sent = [];

    /** @var list<string> addresses this transport refuses, so a failure is reproducible */
    public array $failFor = [];

    /** When true, `send()` throws rather than returning false, so the releaser's own catch is driven. */
    public bool $throw = false;

    public function send(
        int $storeId,
        string $address,
        ?int $customerId,
        string $storeName,
        string $kind,
        string $subjectType,
        int $subjectId
    ): bool {
        if ($this->throw) {
            throw new \RuntimeException('the transport threw');
        }

        $accepted = ! in_array($address, $this->failFor, true);

        $this->sent[] = [
            'store_id' => $storeId,
            'address' => $address,
            'customer_id' => $customerId,
            'store_name' => $storeName,
            'kind' => $kind,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'accepted' => $accepted,
        ];

        return $accepted;
    }

    /** @return list<string> every address this transport was handed, accepted or refused */
    public function addresses(): array
    {
        return array_values(array_map(static fn (array $e): string => $e['address'], $this->sent));
    }

    /** @return list<string> only the addresses it accepted */
    public function acceptedAddresses(): array
    {
        return array_values(array_map(
            static fn (array $e): string => $e['address'],
            array_filter($this->sent, static fn (array $e): bool => $e['accepted'] === true)
        ));
    }
}
