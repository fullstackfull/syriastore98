<?php

namespace App\Mail;

use App\Support\Marketing\RecoveryCandidates;
use Illuminate\Mail\Mailable;

/**
 * `MKT-007` — ONE AUTOMATED RECOVERY MESSAGE TO ONE SHOPPER.
 *
 * TWO CONVERSATIONS, NOT ONE, AND THE DISTINCTION IS THE PRODUCT. `RecoveryCandidates`'s own
 * docblock refuses to treat a partly-paid order as an incomplete payment *because* "money HAS
 * arrived for a partially-paid order, so chasing it is a different conversation with a different
 * message". The same argument separates the two kinds it does detect: "you left something in your
 * basket" and "your order is waiting for payment" are not interchangeable sentences, and a single
 * generic body would be the thing that argument rejects. {@see self::subjectFor()} and the view
 * carry one of each.
 *
 * EVERYTHING ELSE IS {@see MarketingCampaignMail}'S REASONING AND IS NOT RESTATED: one recipient
 * per message, its own unsubscribe link built in every mode rather than relying on the stamping
 * seam (which returns at once while the consent gate's mode is `off`, the shipped default), no
 * queue, and a plain-text body escaped by Blade.
 *
 * THE SHOPPER IS NOT TOLD WHAT IS IN THE BASKET. A recovery mail that lists products needs the
 * cart's lines, their current prices and their current stock, and every one of those can have moved
 * since detection -- a message quoting a price that is no longer the price is worse than no message.
 * So this says that something is waiting and links the shop; the deep link to the specific basket is
 * a follow-up with its own decisions (whether a link may restore another device's cart) and is not
 * smuggled in here.
 */
class RecoveryNudgeMail extends Mailable
{
    public function __construct(
        public readonly string $storeName,
        public readonly string $kind,
        public readonly ?string $shopUrl,
        public readonly ?string $unsubscribeUrl,
    ) {}

    /** The subject line for a kind. Bilingual through `__()` like every merchant-facing string. */
    public static function subjectFor(string $kind, string $storeName): string
    {
        return $kind === RecoveryCandidates::KIND_PAYMENT
            ? __('Your order at :store is waiting for payment', ['store' => $storeName])
            : __('You left something in your basket at :store', ['store' => $storeName]);
    }

    public function build(): self
    {
        $mail = $this->subject(self::subjectFor($this->kind, $this->storeName))
            ->view('emails.recovery-nudge')
            ->with([
                'storeName' => $this->storeName,
                'kind' => $this->kind,
                'shopUrl' => $this->shopUrl,
                'unsubscribeUrl' => $this->unsubscribeUrl,
            ]);

        if ($this->unsubscribeUrl !== null) {
            /* RFC 2369 only; `List-Unsubscribe-Post` is absent for the reason the campaign mail records. */
            $mail->withSymfonyMessage(function ($message): void {
                $message->getHeaders()->addTextHeader('List-Unsubscribe', '<' . $this->unsubscribeUrl . '>');
            });
        }

        return $mail;
    }
}
