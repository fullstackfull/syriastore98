<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;

/**
 * `P05-09` / `MKT-008` — ONE CAMPAIGN MESSAGE TO ONE RECIPIENT.
 *
 * ONE RECIPIENT PER MESSAGE, NEVER A LIST. {@see \App\Services\Marketing\StampUnsubscribeLinkOnMail}
 * records why in its own step 5, and it is the whole reason this Mailable carries an unsubscribe
 * URL as a constructor argument rather than a bcc list: *"`List-Unsubscribe` is a message-level
 * header and a token names ONE contact, so a single link given to two recipients would let either
 * of them withdraw the other's consent."* The sender loops; the message does not.
 *
 * IT CARRIES ITS OWN UNSUBSCRIBE LINK, AND THAT IS NOT A DUPLICATE OF THE SEAM. The stamping
 * listener returns at once when the consent gate's mode is `off`, which is the shipped default —
 * so in the state the product ships in, a message that relied on the seam would go out with NO way
 * to leave. The guide article for this feature states the rule the other way round (*"every
 * unsubscribe must work, immediately and without a reply from you"*), so a campaign builds the link
 * itself, in every mode. The seam's own step 4 anticipates exactly this and leaves such a message
 * alone, so there is no second token row.
 *
 * NO QUEUE, for the reason `ScheduledAnalyticsReport` records: no queue worker is guaranteed to be
 * running in this deployment, and a campaign sitting in a queue nobody drains is a send that
 * silently never happens. The sender is synchronous and records the per-recipient outcome, so a
 * failure is visible on the merchant's own campaign screen.
 *
 * THE BODY IS PLAIN TEXT, DECIDED AND NOT DEFERRED. A merchant types paragraphs; the view escapes
 * every character with Blade's `{{ }}` and turns newlines into breaks, so there is no markup path
 * from the composer into a recipient's mail client and {@see \App\Support\Html\RichText} is not
 * needed here. Offering a rich-text campaign body means accepting that sanitiser's content model on
 * a new surface and judging it in a real browser again (the project skill's rule 5 on sanitisers);
 * that is a later, separate decision, and plain text is a complete feature rather than a stub.
 */
class MarketingCampaignMail extends Mailable
{
    public function __construct(
        public readonly string $storeName,
        public readonly string $campaignSubject,
        public readonly string $campaignBody,
        public readonly ?string $unsubscribeUrl,
    ) {}

    public function build(): self
    {
        $mail = $this->subject($this->campaignSubject)
            ->view('emails.marketing-campaign')
            ->with([
                'storeName' => $this->storeName,
                'campaignBody' => $this->campaignBody,
                'unsubscribeUrl' => $this->unsubscribeUrl,
            ]);

        if ($this->unsubscribeUrl !== null) {
            /*
             * RFC 2369 ONLY, AND `List-Unsubscribe-Post` IS DELIBERATELY ABSENT. The reasoning is
             * the stamping listener's and is not repeated: one-click requires the client to POST
             * with no interaction, and this product's POST route is a `web` route behind
             * `VerifyCsrfToken`, so advertising one-click would advertise a 419.
             */
            $mail->withSymfonyMessage(function ($message): void {
                $message->getHeaders()->addTextHeader('List-Unsubscribe', '<'.$this->unsubscribeUrl.'>');
            });
        }

        return $mail;
    }
}
