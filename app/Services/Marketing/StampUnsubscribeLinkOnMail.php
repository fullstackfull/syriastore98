<?php

namespace App\Services\Marketing;

use App\Models\Store;
use App\Support\Marketing\Channel;
use App\Support\Marketing\MailSender;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * PUTS THE UNSUBSCRIBE LINK IN FRONT OF THE RECIPIENT. D8-3c / GAP-381 / MKT-008 / P05-09.
 *
 * `UnsubscribeTokens::issue()` is the ONLY producer of a token and therefore the only way a link can be built, and it had ZERO callers:
 * the page, the route, the rate-limited redemption and the ledger were all real and tested, and nothing a recipient could click reached
 * any of them (GAP-381). That is the `P04-P9-01` shape -- backend code, a working screen, passing tests, no journey in -- and it is
 * recorded at consent weight rather than as a missing link, because an unsubscribe mechanism nobody can reach is what a regulator reads
 * as absent. This class is the journey.
 *
 * IT SITS ON THE SAME SEAM AS THE CONSENT GATE and for the same reason: `MessageSending` is in front of the only `transport->send` in
 * `Illuminate\Mail`, so it sees every email the product sends, whichever of the many senders built it, vendored Mailables included. It is
 * a SEPARATE listener rather than a branch of {@see EnforceMarketingConsentOnMail} because the two answer different questions (may this
 * go? / what must it carry?) and because the ORDER matters: the event is dispatched with `until()`, which halts on the first non-null
 * response, so the enforcer being registered first means a HELD message never reaches this class and never has a token issued for it.
 *
 * IT LIVES IN `app/Services/Marketing/`, NOT `app/Listeners/`. Event discovery is on over `app/Listeners`, so a listener placed there is
 * registered BOTH by discovery and by the explicit entry and runs twice -- which here would issue two tokens and stamp two links. The
 * precedent and the measurement are in `EnforceMarketingConsentOnMail`'s own docblock.
 *
 * WHAT IT DOES, in order. Every step that stops is a decision with a reason, and the ones that are not obvious are logged once.
 *
 *   1. mode `off` (the shipped default) -> return at once. Nothing is classified, nothing is read, nothing is written. THIS IS NOT THE
 *      "honouring an unsubscribe is not an enforcement decision" rule being broken: honouring one is a READ of a token that already
 *      exists, which `UnsubscribeController` does in every mode. ISSUING one is a WRITE to `marketing_unsubscribe_tokens`, and an
 *      environment whose gate is `off` is by definition one the D8 migrations have not been applied to -- production, today. The rollout
 *      applies them (step 4) BEFORE `report` is set (step 5), so `mode !== off` is exactly the precondition an issue needs, and no second
 *      switch is invented to say the same thing. What remains open after this slice is therefore the owner's activation, not engineering's.
 *   2. classify the sender ({@see MailSenderClassifier}). An UNDECIDED sender is left alone and NOT reported here -- the enforcer already
 *      reports the undecided set once per sender per process, and a second line per message would say nothing new. Stamping one would be
 *      worse than silence: an unsubscribe link on a password reset tells the reader they can switch off their own receipts.
 *   3. not marketing -> return. A receipt, a one-time code and a merchant's own notice carry no unsubscribe link, by the same owner
 *      direction that forbids holding them.
 *   4. marketing, and the message already carries a link (its own `List-Unsubscribe`, or the route's `/unsubscribe/` segment anywhere in a
 *      body) -> return. A merchant's template may legitimately carry its own, and a second link would mean a second token row per send.
 *   5. marketing with NO attributable store, or a store with no slug, or MORE THAN ONE recipient -> stamp nothing, and say so once per
 *      sender. The multi-recipient case is a REFUSAL, not an omission: `List-Unsubscribe` is a message-level header and a token names ONE
 *      contact, so a single link given to two recipients would let either of them withdraw the other's consent. No honest link can be
 *      built for that message from this seam.
 *   6. one recipient, one store -> issue a token for that exact address and stamp `List-Unsubscribe: <url>`, an HTML footer and a text
 *      footer.
 *
 * `List-Unsubscribe-Post` IS DELIBERATELY NOT SENT. RFC 8058 one-click requires the mail client to POST to the URI with no interaction,
 * and this product's POST route is a `web` route behind `VerifyCsrfToken` whose token comes from the form on the confirmation page -- so a
 * one-click POST would come back 419 and the advertised capability would be a lie. The link therefore advertises RFC 2369 only: the client
 * offers an "unsubscribe" affordance, it opens the GET confirmation page, and the page's own form does the withdrawal. Adding one-click
 * means a CSRF-exempt endpoint for a state-changing public POST, which is a security decision rather than a stamping detail.
 *
 * THE LABEL IS AN EXISTING TRANSLATED STRING (`Stop marketing messages`), already in `resources/lang/ar.json` and used by the page this
 * link opens. No new key is introduced, so there is no window in which the footer renders an untranslated English string in an Arabic
 * email, and the two surfaces cannot drift apart in wording.
 *
 * IT NEVER THROWS AND NEVER HOLDS. It returns `null` on every path -- returning `false` from this seam would abort the send -- and every
 * log line is guarded, so a broken log channel can neither stop an email nor silence the failure into a stamped one. A failure to issue
 * means the email goes WITHOUT a link: a marketing message that cannot carry an unsubscribe is a problem, but an outage of the mail path
 * is a bigger one, and the log line is how the first is seen.
 *
 * NO ADDRESS EVER REACHES A LOG. The lines here carry the sender's label, the store id and counts. The exception path carries the
 * exception CLASS only, because a QueryException's message is the failing statement with its values substituted -- including the address
 * hash.
 */
final class StampUnsubscribeLinkOnMail
{
    /** @var array<string, true> sender+reason pairs already reported in this process, so a blast writes one line, not ten thousand */
    private static array $reported = [];

    public function __construct(
        private readonly MarketingSendGate $gate,
        private readonly MailSenderClassifier $classifier,
        private readonly UnsubscribeTokens $tokens,
    ) {}

    /** For tests: the once-per-sender memo is process-wide state. */
    public static function forgetReported(): void
    {
        self::$reported = [];
    }

    public function handle(MessageSending $event): ?bool
    {
        try {
            // 1. Inert unless the consent store is active in this environment.
            if ($this->gate->mode(Channel::Email) === MarketingSendGate::MODE_OFF) {
                return null;
            }

            // 2. and 3. Only a sender known to be marketing gets a link.
            $sender = $this->classifier->classify($event);

            if (! $sender->isDecided() || ! $sender->class->needsConsent()) {
                return null;
            }

            $this->stamp($event->message, $sender);
        } catch (Throwable $e) {
            $this->report('exception', 'Unsubscribe link could not be issued', ['exception' => get_class($e)]);
        }

        // Never hold a message: a stamping concern must not decide whether an email is sent.
        return null;
    }

    private function stamp(Email $message, MailSender $sender): void
    {
        // 4. Something already offers a way out. A merchant's own template may; a second link means a second token row.
        if ($this->alreadyCarriesALink($message)) {
            return;
        }

        $recipients = $this->recipients($message);
        $storeId = $sender->storeId;

        // 5. The three cases from which no honest link can be built. One line per sender per reason, with no address in it.
        if (count($recipients) !== 1) {
            $this->refuse($sender, 'recipients', ['recipients' => count($recipients)]);

            return;
        }

        if ($storeId === null) {
            $this->refuse($sender, 'no_store', []);

            return;
        }

        $slug = Store::query()->whereKey($storeId)->value('slug');

        if (! is_string($slug) || trim($slug) === '') {
            $this->refuse($sender, 'no_slug', ['store_id' => $storeId]);

            return;
        }

        // 6. One token, for this one address, at this one store.
        $token = $this->tokens->issue($storeId, Channel::Email, $recipients[0], null, ConsentLedger::PURPOSE_MARKETING);

        $url = route('marketing.unsubscribe.show', ['storeSlug' => $slug, 'token' => $token]);

        // RFC 2369 only; see the class docblock on why RFC 8058's `List-Unsubscribe-Post` is not advertised.
        $message->getHeaders()->addTextHeader('List-Unsubscribe', '<'.$url.'>');

        $this->appendToBodies($message, $url);
    }

    /**
     * The route's own segment in a body, or a header somebody else set. `/unsubscribe/` is the literal the route declares, so a
     * merchant's hand-written link to this product's own page counts, and so does a second run of this listener.
     */
    private function alreadyCarriesALink(Email $message): bool
    {
        if ($message->getHeaders()->has('List-Unsubscribe')) {
            return true;
        }

        foreach ([$message->getHtmlBody(), $message->getTextBody()] as $body) {
            if (is_string($body) && str_contains($body, '/unsubscribe/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The footer, in both parts the message has. A `null` part is left null rather than created: a text-only message must not grow an
     * HTML part (which would change how every client renders it), and an HTML-only one must not grow a text part that is only a link.
     */
    private function appendToBodies(Email $message, string $url): void
    {
        $label = (string) __('Stop marketing messages');
        $html = $message->getHtmlBody();
        $text = $message->getTextBody();

        if (is_string($html)) {
            $footer = '<div style="margin-top:24px;padding-top:12px;border-top:1px solid #e5e7eb;'
                .'font-size:12px;line-height:1.6;text-align:center">'
                .'<a href="'.htmlspecialchars($url, ENT_QUOTES, 'UTF-8').'">'
                .htmlspecialchars($label, ENT_QUOTES, 'UTF-8').'</a></div>';

            // Before `</body>` when there is one, so the footer stays inside the document; appended otherwise.
            $position = strripos($html, '</body>');

            $message->html($position === false
                ? $html.$footer
                : substr($html, 0, $position).$footer.substr($html, $position));
        }

        if (is_string($text)) {
            $message->text(rtrim($text, "\r\n")."\n\n".$label.': '.$url."\n");
        }
    }

    /** @return list<string> every distinct To, Cc and Bcc address, case-insensitively */
    private function recipients(Email $message): array
    {
        $out = [];

        foreach ([$message->getTo(), $message->getCc(), $message->getBcc()] as $list) {
            foreach ($list as $address) {
                $out[strtolower($address->getAddress())] = $address->getAddress();
            }
        }

        return array_values($out);
    }

    /** @param  array<string, mixed>  $context */
    private function refuse(MailSender $sender, string $reason, array $context): void
    {
        $this->report(
            $sender->label().'|'.$reason,
            'Marketing email carries no unsubscribe link',
            ['sender' => $sender->label(), 'reason' => $reason] + $context
        );
    }

    /** @param  array<string, mixed>  $context */
    private function report(string $key, string $message, array $context): void
    {
        if (isset(self::$reported[$key])) {
            return;
        }

        self::$reported[$key] = true;

        try {
            Log::warning($message, $context);
        } catch (Throwable) {
            // A broken log channel must not change what happens to the message.
        }
    }
}
