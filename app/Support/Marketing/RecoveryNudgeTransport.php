<?php

namespace App\Support\Marketing;

/**
 * MKT-007 — THE SEAM THE AUTOMATED RECOVERY MESSAGE LEAVES THROUGH, so a test can hold it shut.
 *
 * The same shape and the same reason as {@see CampaignTransport}: the shipped binding really mails,
 * and every test binds a recording double instead, so no suite can reach a mail server by accident
 * and a leak is a failing assertion rather than a surprise in somebody's inbox. CLAUDE.md records
 * that THIS CONTAINER HAS OUTBOUND EGRESS and that a document claiming otherwise once sent a
 * fabricated credential to a live payment provider -- an injectable transport is how that stays
 * impossible here rather than unlikely.
 *
 * IT RETURNS A BOOLEAN AND THROWS NOTHING FOR AN ORDINARY FAILURE. The releaser has a claim in the
 * nudge ledger by the time it calls this and must release that claim if the message did not go --
 * otherwise the first failure makes the nudge permanently unrepeatable, which is the defect
 * `NudgeGate::release()` exists to prevent. A boolean makes that branch unmissable.
 *
 * @see \App\Services\Marketing\MailRecoveryNudgeTransport  the shipped binding
 * @see \App\Services\Marketing\RecoveryNudgeReleaser       the only caller
 */
interface RecoveryNudgeTransport
{
    /**
     * @param  string  $kind         `RecoveryCandidates::KIND_*` -- which conversation this is
     * @param  string  $subjectType  `cart` | `order`
     * @return bool  true when the message was handed to the mailer
     */
    public function send(
        int $storeId,
        string $address,
        ?int $customerId,
        string $storeName,
        string $kind,
        string $subjectType,
        int $subjectId
    ): bool;
}
