<?php

namespace App\Services\Marketing;

use App\Mail\MarketingCampaignMail;
use App\Models\Store;
use App\Support\Marketing\Channel;
use App\Support\Marketing\CampaignTransport;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * `P05-09` — THE SHIPPED CAMPAIGN TRANSPORT: ONE LARAVEL MAILABLE PER RECIPIENT.
 *
 * IT GOES THROUGH `Mail::to()->send()` AND NOT A RAW SENDER, so the two `MessageSending` listeners
 * are in front of it: {@see EnforceMarketingConsentOnMail} (which can only make the result stricter
 * than the audience already did) and {@see StampUnsubscribeLinkOnMail}. Choosing a raw sender would
 * route around both and would also fail
 * `MailSenderRegistryCensusTest::test_no_message_is_sent_without_a_mailable_or_a_notification`,
 * which exists for precisely that reason.
 *
 * THE UNSUBSCRIBE TOKEN IS ISSUED HERE, PER RECIPIENT, BEFORE THE MESSAGE IS BUILT. It is a write,
 * so it can fail — a store with no slug cannot have a link built at all, and the table may be absent
 * in an environment the consent migrations have not reached. A failure means the message goes with
 * NO link, which is worse than ideal and better than an outage, and it is LOGGED with the store id
 * and the exception class only. That is the stamping listener's own rule, applied here because here
 * is where the token is minted.
 *
 * **AND A CAMPAIGN WITH NO LINK IS REFUSED RATHER THAN SENT, WHICH IS WHERE THIS DEPARTS FROM THE
 * SEAM.** The seam stamps opportunistically on behalf of senders it does not own; this class owns
 * its sender, and a bulk promotional message that cannot carry an unsubscribe is the one case the
 * guide article calls out by name. So `send()` answers false and the recipient is recorded as
 * `transport_failed` — visible on the merchant's screen with its reason — instead of a message
 * nobody can leave.
 *
 * NO ADDRESS REACHES A LOG. Every line carries the store, the campaign context and an exception
 * class; `QueryException`'s message would otherwise carry the failing statement's bound values,
 * including the address hash.
 */
final class MailCampaignTransport implements CampaignTransport
{
    public function __construct(private readonly UnsubscribeTokens $tokens)
    {
    }

    public function send(
        int $storeId,
        string $address,
        ?int $customerId,
        string $storeName,
        string $subject,
        string $body,
    ): bool {
        $url = $this->unsubscribeUrl($storeId, $address, $customerId);

        if ($url === null) {
            return false;
        }

        try {
            Mail::to($address)->send(new MarketingCampaignMail($storeName, $subject, $body, $url));
        } catch (Throwable $e) {
            try {
                Log::warning('A campaign message could not be sent', [
                    'store_id' => $storeId,
                    'exception' => get_class($e),
                ]);
            } catch (Throwable) {
                // A broken log must not turn a failed send into an exception out of the loop.
            }

            return false;
        }

        return true;
    }

    /**
     * THE LINK, OR NULL WHEN AN HONEST ONE CANNOT BE BUILT.
     *
     * The slug comes from the STORE ROW, re-read here, and never from a parameter: the route is
     * `{storeSlug}/unsubscribe/{token}` and a slug taken from anywhere else would let a caller point
     * a recipient's unsubscribe link at another tenant's page, where the token does not resolve
     * (`UnsubscribeTokens::find()` takes the expected store id) and the recipient concludes the link
     * is broken.
     */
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
            try {
                Log::warning('A campaign unsubscribe link could not be issued', [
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
