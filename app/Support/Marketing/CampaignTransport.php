<?php

namespace App\Support\Marketing;

/**
 * `P05-09` — THE ONE WAY A CAMPAIGN MESSAGE LEAVES, AND THE ONE PLACE A TEST CAN STAND IN FOR IT.
 *
 * AN INTERFACE SO THAT NOTHING LEAVES A TEST CONTAINER. CLAUDE.md records this container having real
 * outbound egress and a document claiming otherwise having caused a fabricated credential to reach a
 * live payment provider; the lesson taken from it is that a send path must be injectable at a seam a
 * test controls, rather than trusted not to resolve. `tests/.../RecordingCampaignTransport` binds
 * here and the suite's own `MAIL_MAILER=array` is a second, independent stop.
 *
 * THE RETURN IS A BOOLEAN AND IT MEANS "THE TRANSPORT ACCEPTED IT", NOTHING MORE. No transport can
 * promise delivery, and a method that returned "delivered" would be a lie the merchant's screen then
 * repeated. {@see CampaignOutcome::SENT} is worded accordingly, and the failure sentence says in so
 * many words that it is not a consent refusal.
 *
 * IT TAKES AN ADDRESS, NOT A CUSTOMER. The implementation must not be able to look a recipient up
 * and decide for itself who to send to: that decision belongs to {@see CampaignAudience} alone, and
 * a transport that could re-derive a recipient would be a second place the audience is computed.
 */
interface CampaignTransport
{
    /**
     * @param  string  $address  the normalised address {@see CampaignAudience} decided on
     * @return bool true when the transport accepted the message
     */
    public function send(
        int $storeId,
        string $address,
        ?int $customerId,
        string $storeName,
        string $subject,
        string $body,
    ): bool;
}
