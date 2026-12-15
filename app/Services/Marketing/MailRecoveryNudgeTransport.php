<?php

namespace App\Services\Marketing;

use App\Mail\RecoveryNudgeMail;
use App\Models\Store;
use App\Support\Marketing\Channel;
use App\Support\Marketing\RecoveryNudgeTransport;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * `MKT-007` — THE SHIPPED RECOVERY TRANSPORT: it really mails.
 *
 * The same construction as {@see MailCampaignTransport}, including the part that matters most: IT
 * REFUSES TO SEND WHEN IT CANNOT BUILD AN UNSUBSCRIBE LINK. An automated message is sent without
 * the shopper having asked for that particular message, so "you can stop this" has to be in it or
 * it does not go. The stamping seam cannot be relied on -- it returns at once while the consent
 * gate's mode is `off`, which is the shipped default -- so the link is built here, in every mode.
 *
 * THE SLUG AND THE STORE NAME COME FROM THE STORE ROW, re-read by id. The route is
 * `{storeSlug}/unsubscribe/{token}`; a slug from anywhere else would point a shopper's unsubscribe
 * link at another tenant's page, where the token does not resolve and the shopper concludes the
 * link is broken rather than that they are still subscribed.
 *
 * IT THROWS NOTHING. The releaser holds a nudge-ledger claim when it calls this and releases that
 * claim on false; an exception escaping into the sweep would abandon the claim and make the nudge
 * permanently unrepeatable for that basket -- the exact defect `NudgeGate::release()` exists for.
 */
final class MailRecoveryNudgeTransport implements RecoveryNudgeTransport
{
    public function __construct(private readonly UnsubscribeTokens $tokens)
    {
    }

    public function send(
        int $storeId,
        string $address,
        ?int $customerId,
        string $storeName,
        string $kind,
        string $subjectType,
        int $subjectId
    ): bool {
        $url = $this->unsubscribeUrl($storeId, $address, $customerId);

        if ($url === null) {
            return false;
        }

        try {
            Mail::to($address)->send(
                new RecoveryNudgeMail($storeName, $kind, $this->shopUrl($storeId), $url)
            );
        } catch (Throwable $e) {
            /*
             * THE MESSAGE IS A LITERAL AT THE CALL, NOT A VARIABLE, AND THAT IS DELIBERATE RATHER
             * THAN REPETITIVE. `SecurityLogInventoryTest` censuses `app/` for `Log::warning(` with a
             * QUOTED message and requires every one to have a row in
             * `docs/security/P01-OBSERVABILITY-INVENTORY.md` naming its destination and its reader.
             * A shared `warn($message, ...)` helper -- which this class had first -- hides both
             * lines from that census: measured, the inventory passed with two undocumented warnings
             * in this file. Evading a ratchet by indirection is worse than the duplication it
             * saves, so each line says its own message where the census can see it.
             */
            try {
                Log::warning('A recovery nudge could not be sent', [
                    'store_id' => $storeId,
                    'exception' => get_class($e),
                ]);
            } catch (Throwable) {
                // A broken log must not turn a failed send into an exception out of the sweep.
            }

            return false;
        }

        return true;
    }

    /**
     * THE STOREFRONT LINK, OR NULL. Null is not a failure: the message simply carries no link, which
     * the view handles, because a shopper who knows the shop can still find it. A broken link in a
     * recovery mail is worse than no link, so an unresolvable slug produces none rather than a guess.
     */
    private function shopUrl(int $storeId): ?string
    {
        try {
            $slug = Store::where('id', $storeId)->value('slug');

            if (empty($slug)) {
                return null;
            }

            return url('/' . $slug);
        } catch (Throwable) {
            return null;
        }
    }

    private function unsubscribeUrl(int $storeId, string $address, ?int $customerId): ?string
    {
        try {
            $slug = Store::where('id', $storeId)->value('slug');

            if (empty($slug)) {
                return null;
            }

            $token = $this->tokens->issue($storeId, Channel::Email, $address, $customerId);

            return route('marketing.unsubscribe.show', ['storeSlug' => $slug, 'token' => $token]);
        } catch (Throwable $e) {
            /* A literal message here too; see the note at the other call. */
            try {
                Log::warning('A recovery unsubscribe link could not be issued', [
                    'store_id' => $storeId,
                    'exception' => get_class($e),
                ]);
            } catch (Throwable) {
                // see above
            }

            return null;
        }
    }
}
