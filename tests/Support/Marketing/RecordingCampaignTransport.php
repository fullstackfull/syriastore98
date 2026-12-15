<?php

namespace Tests\Support\Marketing;

use App\Support\Marketing\CampaignTransport;

/**
 * `P05-09` — THE TRANSPORT A TEST BINDS, SO THAT NOTHING LEAVES THIS CONTAINER.
 *
 * CLAUDE.md records that this container HAS outbound egress and that a document claiming otherwise
 * led to a fabricated bearer token reaching a live payment provider. The protection here is
 * structural rather than a belief about the network: the only way a campaign message leaves is
 * through {@see CampaignTransport}, a test rebinds it to this class, and the suite's own
 * `MAIL_MAILER=array` is a second, independent stop that would catch a path this one missed.
 *
 * IT RECORDS THE ADDRESS, WHICH IS THE WHOLE POINT. The requirement is that an unsubscribed contact
 * be EXCLUDED and that the exclusion be provable — and the only proof that carries is "the transport
 * was never handed this address". A count on a screen can be right for the wrong reason; a transport
 * that saw nothing cannot.
 *
 * `$failFor` MAKES A FAILURE REPRODUCIBLE WITHOUT AN OUTAGE. A transport failure must land as
 * `failed` with `transport_failed` and must NOT look like a consent refusal, and the only way to
 * test that distinction is to be able to cause one.
 */
final class RecordingCampaignTransport implements CampaignTransport
{
    /** @var list<array{store_id: int, address: string, customer_id: ?int, store_name: string, subject: string, body: string}> */
    public array $sent = [];

    /** @var list<string> addresses this transport refuses, so a failure is reproducible */
    public array $failFor = [];

    /** When true, `send()` throws rather than returning false, so the sender's own catch is driven. */
    public bool $throw = false;

    public function send(
        int $storeId,
        string $address,
        ?int $customerId,
        string $storeName,
        string $subject,
        string $body,
    ): bool {
        if ($this->throw) {
            throw new \RuntimeException('the transport threw');
        }

        if (in_array($address, $this->failFor, true)) {
            /*
             * RECORDED EVEN THOUGH IT FAILED. A test asking "was this address ever handed over"
             * must get the truth: the transport DID see it, and refused. Omitting it here would make
             * the recording lie in the one direction that matters.
             */
            $this->sent[] = $this->entry($storeId, $address, $customerId, $storeName, $subject, $body, false);

            return false;
        }

        $this->sent[] = $this->entry($storeId, $address, $customerId, $storeName, $subject, $body, true);

        return true;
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

    /**
     * @return array{store_id: int, address: string, customer_id: ?int, store_name: string, subject: string, body: string, accepted: bool}
     */
    private function entry(int $storeId, string $address, ?int $customerId, string $storeName, string $subject, string $body, bool $accepted): array
    {
        return [
            'store_id' => $storeId,
            'address' => $address,
            'customer_id' => $customerId,
            'store_name' => $storeName,
            'subject' => $subject,
            'body' => $body,
            'accepted' => $accepted,
        ];
    }
}
