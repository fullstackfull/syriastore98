<?php

namespace App\Services\Dns;

/**
 * The one question the DNS-control challenge asks of the outside world.
 *
 * AN INTERFACE AND NOT A STATIC CALL, for a reason this codebase has already paid for once: a
 * static `dns_get_record()` inside the proof service would make the control UNTESTABLE except
 * against real DNS, and `CLAUDE.md` records what an untestable limb costs -- the order-document
 * token's expiry limb answered HTTP 200 against a token aged two days because the clock it read
 * could not be moved from a test. A test binds a fake into the container; nothing reaches the
 * resolver at all.
 *
 * IT IS ALSO THE EGRESS BOUNDARY. A DNS lookup is the only outbound call this feature makes, and
 * naming it in one place is what lets a reader see that -- `CLAUDE.md` records a lane sending a
 * fabricated bearer token to a live payment provider because a document claimed the container made
 * no outbound call. This one is a TXT lookup of a name the merchant supplied, carries no
 * credential and no personal data, and is the whole of it.
 */
interface TxtRecordResolver
{
    /**
     * Every TXT value published at `$name`, or an empty array when the name does not resolve.
     *
     * A resolver MUST NOT throw: a name that does not exist, a server that times out and a zone
     * that answers SERVFAIL are all "not proven", which is the same answer as "no record", and an
     * exception escaping into a settings save would be a lockout rather than a refusal.
     *
     * @return list<string>
     */
    public function txt(string $name): array;
}
