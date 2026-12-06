<?php

namespace Tests\Feature\Marketing;

use App\Mail\CommonEmailTemplate;
use App\Models\EmailTemplate;
use App\Models\EmailTemplateLang;
use App\Models\MarketingUnsubscribeToken;
use App\Models\Store;
use App\Models\User;
use App\Services\Marketing\ConsentLedger;
use App\Services\Marketing\EnforceMarketingConsentOnMail;
use App\Services\Marketing\StampUnsubscribeLinkOnMail;
use App\Support\Marketing\Channel;
use App\Support\Marketing\ConsentState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;
use Tests\Feature\Security\SecurityTestCase;

/**
 * THE UNSUBSCRIBE LINK REACHES A RECIPIENT. D8-3c / GAP-381 / MKT-008 / P05-09.
 *
 * `UnsubscribeTokens::issue()` is the only producer of a token and therefore the only way a link can be
 * built; until this slice it had ZERO callers, so the page, the route and the rate-limited redemption
 * were complete at every layer except the one that puts a link in front of a recipient (GAP-381). An
 * unsubscribe mechanism nobody can reach is the shape a regulator reads as absent.
 *
 * These cases drive the REAL surface -- a real Mailable, the real mailer, the array transport, the real
 * listener, the real token service and the real storefront route -- and each is a question a recipient
 * or a regulator would ask:
 *
 *   * does a marketing email actually carry a link, in the body and in the `List-Unsubscribe` header;
 *   * does that link, FOLLOWED, open the real page and withdraw the real consent;
 *   * is a receipt, a one-time code or an unclassified sender left alone;
 *   * is a message with more than one recipient left alone -- because one token names ONE contact, and a
 *     message-level header given to two recipients would let either unsubscribe the other;
 *   * can the stamper stop an email by failing, or write an address to a log (it must not);
 *   * is the shipped default still inert, byte for byte.
 */
final class UnsubscribeLinkInMailTest extends SecurityTestCase
{
    use RefreshDatabase;

    private Store $store;

    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        StampUnsubscribeLinkOnMail::forgetReported();
        $this->logged = [];

        Event::listen(MessageLogged::class, function (MessageLogged $e) {
            $this->logged[] = ['level' => $e->level, 'message' => $e->message, 'context' => $e->context];
        });

        [, $this->store] = $this->makeTenant();
    }

    private function mode(string $mode): void
    {
        config(['marketing_consent.enforcement' => $mode]);
    }

    /** A real `CommonEmailTemplate`, built the way `Utility::sendEmailTemplate` builds it. */
    private function carrier(
        string $templateName,
        ?int $storeId = null,
        string $body = '<html><body><p>Body</p></body></html>',
    ): CommonEmailTemplate {
        $storeId ??= (int) $this->store->id;
        $creator = User::query()->first() ?? $this->makeMerchant();
        $parent = EmailTemplate::forceCreate([
            'name' => $templateName,
            'from' => 'shop@example.test',
            'created_by' => $creator->id,
        ]);

        $lang = new EmailTemplateLang();
        $lang->parent_id = $parent->id;
        $lang->subject = 'A message';
        $lang->content = $body;
        $lang->from = 'shop@example.test';

        $store = $storeId === 0 ? ['name' => 'Shop'] : ['id' => $storeId, 'name' => 'Shop'];

        return new CommonEmailTemplate($lang, ['MAIL_FROM_ADDRESS' => 'shop@example.test'], $store);
    }

    private function sent(): ?Email
    {
        $messages = Mail::mailer()->getSymfonyTransport()->messages();

        return $messages->isEmpty() ? null : $messages->last()->getOriginalMessage();
    }

    /** @return list<string> */
    private function messages(string $level = 'warning'): array
    {
        return array_values(array_map(
            fn ($l) => $l['message'],
            array_filter($this->logged, fn ($l) => $l['level'] === $level)
        ));
    }

    private function headerValue(Email $message, string $name): ?string
    {
        $header = $message->getHeaders()->get($name);

        return $header === null ? null : $header->getBodyAsString();
    }

    /** The link the stamper put in the HTML body, or null. */
    private function linkIn(?Email $message): ?string
    {
        $html = is_string($message?->getHtmlBody()) ? $message->getHtmlBody() : '';

        return preg_match('~href="(https?://[^"]*?/unsubscribe/[^"]+)"~', $html, $m) === 1
            ? html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')
            : null;
    }

    private function stateOf(string $address): ConsentState
    {
        return app(ConsentLedger::class)->stateOf((int) $this->store->id, Channel::Email, $address);
    }

    // ------------------------------------------------------------------ premises

    /**
     * THE WHOLE REGISTRATION, IN ORDER, EACH CLASS EXACTLY ONCE. Both facts are load-bearing and neither
     * is visible at the call site. A REPEATED registration means a listener was moved into
     * `app/Listeners/`, which this application auto-discovers ON TOP of the explicit mapping -- it would
     * then run twice, issuing two token rows and stamping two links per marketing email. And the
     * enforcer must come FIRST: the event is dispatched with `until()`, which halts on the first
     * non-null response, so a message the enforcer HOLDS must never reach a stamper and have a token
     * issued for a send that is not happening.
     *
     * -------------------------------------------------------------------------------------------------
     * `P01-LEDGER-ORD-09`, 2026-12-06 -- A THIRD LISTENER IS NOW REGISTERED, AND THE COUNT MOVED 2 -> 3.
     * -------------------------------------------------------------------------------------------------
     *
     * This case was named `..._the_two_mail_listeners_...` and asserted `assertCount(2, ...)`; the name
     * and the number were a KEY, and a key rots. Both of its CLAIMS are unchanged and neither is
     * weakened: the `assertSame` below still compares the WHOLE sequence, so a duplicate registration
     * of any of the three still fails it, and the enforcer is still pinned first.
     *
     * The third is `StampOrderDocumentCredentialOnMail`, which puts the order-document credential on an
     * emailed order link -- the host-side rewrite of the vendored modules' links that
     * `P01-LEDGER-ORD-09` left open, since `packages/workdo/` cannot be edited to mint one. It sits
     * AFTER the enforcer for this case's own reason (a held message must not have a credential minted
     * for it) and it returns `null` unconditionally, so it cannot halt the chain and stop this file's
     * stamper from running. `OrderDocumentMailLinkTest` asserts the same three properties from its own
     * side; this case stays the one that owns the SEQUENCE.
     */
    public function test_premise_the_mail_listeners_are_registered_once_each_and_in_order(): void
    {
        $listeners = Event::getListeners(\Illuminate\Mail\Events\MessageSending::class);

        $this->assertCount(3, $listeners, 'MessageSending has '.count($listeners).' listeners, not 3');

        $owners = array_map(function ($listener) {
            $reflection = new \ReflectionFunction($listener);

            return (string) ($reflection->getStaticVariables()['listener'] ?? '');
        }, array_values($listeners));

        $this->assertSame([
            EnforceMarketingConsentOnMail::class,
            StampUnsubscribeLinkOnMail::class,
            \App\Services\Orders\StampOrderDocumentCredentialOnMail::class,
        ], $owners,
            'the enforcer must be registered before either stamper: until() halts on the first non-null '
            .'response, so a held message must not reach a stamper. A name appearing twice here is the '
            .'auto-discovery double registration this case exists to catch.');
    }

    /** The stamper is NOT in the auto-discovered directory, stated as a property and not a habit. */
    public function test_premise_the_stamper_does_not_live_in_the_auto_discovered_listener_directory(): void
    {
        $file = (new \ReflectionClass(StampUnsubscribeLinkOnMail::class))->getFileName();

        $this->assertIsString($file);
        $this->assertStringNotContainsString(
            DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'Listeners'.DIRECTORY_SEPARATOR,
            (string) $file,
            'moving the stamper into app/Listeners/ registers it twice and stamps two links per email'
        );
    }

    // ------------------------------------------------------------------ the link is really there

    public function test_a_marketing_email_carries_an_unsubscribe_link_in_its_body_and_its_header(): void
    {
        $this->mode('report');

        Mail::to('buyer@example.test')->send($this->carrier('Abandon Cart'));

        $message = $this->sent();
        $this->assertNotNull($message, 'the marketing email was not delivered at all');

        $link = $this->linkIn($message);
        $this->assertNotNull($link, 'a marketing email carries no unsubscribe link in its body');
        $this->assertStringContainsString('/'.$this->store->slug.'/unsubscribe/', $link);
        $this->assertSame('<'.$link.'>', $this->headerValue($message, 'List-Unsubscribe'),
            'the List-Unsubscribe header does not carry the same link');

        $this->assertSame(1, MarketingUnsubscribeToken::query()->count(), 'one row per issued link');
        $row = MarketingUnsubscribeToken::query()->first();
        $this->assertSame((int) $this->store->id, (int) $row->store_id);
        $this->assertSame('b***@example.test', (string) $row->address_hint,
            'the row must hold a masked hint, never the address');
    }

    public function test_the_link_opens_the_real_page_and_withdraws_the_real_consent(): void
    {
        $this->mode('report');
        app(ConsentLedger::class)->grant((int) $this->store->id, Channel::Email, 'buyer@example.test', 'checkout_checkbox');

        Mail::to('buyer@example.test')->send($this->carrier('Abandon Cart'));
        $link = $this->linkIn($this->sent());
        $this->assertNotNull($link, 'nothing to follow');

        $path = parse_url($link, PHP_URL_PATH);
        $this->get($path)->assertOk()->assertSee('b***@example.test');

        $this->assertSame(ConsentState::Granted, $this->stateOf('buyer@example.test'),
            'the GET must not withdraw: a link prefetcher follows it');

        $this->post($path)->assertOk();

        $this->assertSame(ConsentState::Withdrawn, $this->stateOf('buyer@example.test'),
            'following the stamped link did not withdraw the consent it names');
    }

    public function test_the_text_body_carries_the_link_too(): void
    {
        $this->mode('report');

        Mail::to('buyer@example.test')->send($this->carrier('Abandon Cart'));

        $text = $this->sent()->getTextBody();
        $this->assertIsString($text, 'the message has no text part at all');
        $this->assertStringContainsString('/unsubscribe/', $text,
            'a text-only reader is left with no way to unsubscribe');
    }

    /**
     * BOTH LANGUAGES. The footer is recipient-facing text, so CLAUDE.md's rule applies: it is checked in
     * Arabic and in English. The label is deliberately an EXISTING key -- the one the page this link opens
     * already uses -- so there is no window in which an Arabic email carries an untranslated English
     * footer, and the two surfaces cannot drift apart in wording. The body is asserted to be well-formed
     * UTF-8 as well, because the footer is spliced into a string the mailer has already rendered.
     */
    public function test_the_footer_is_written_in_the_active_locale(): void
    {
        $this->mode('report');

        foreach (['en' => 'Stop marketing messages', 'ar' => 'إيقاف الرسائل التسويقية'] as $locale => $expected) {
            app()->setLocale($locale);
            StampUnsubscribeLinkOnMail::forgetReported();

            Mail::to('buyer-'.$locale.'@example.test')->send($this->carrier('Abandon Cart'));

            $html = (string) $this->sent()->getHtmlBody();
            $this->assertStringContainsString($expected, $html, 'the footer is not in the '.$locale.' locale');
            $this->assertStringContainsString($expected, (string) $this->sent()->getTextBody());
            $this->assertTrue(mb_check_encoding($html, 'UTF-8'), 'splicing the footer broke the body encoding');
        }
    }

    // ------------------------------------------------------------------ what it must leave alone

    public function test_a_transactional_email_carries_no_unsubscribe_link(): void
    {
        $this->mode('report');

        Mail::to('buyer@example.test')->send($this->carrier('Order Created'));

        $this->assertNull($this->linkIn($this->sent()), 'a receipt was given an unsubscribe link');
        $this->assertNull($this->headerValue($this->sent(), 'List-Unsubscribe'));
        $this->assertSame(0, MarketingUnsubscribeToken::query()->count());
    }

    public function test_an_unclassified_sender_carries_no_unsubscribe_link(): void
    {
        $this->mode('report');

        Mail::raw('hello', fn ($m) => $m->to('raw@example.test')->subject('raw'));

        $this->assertNull($this->headerValue($this->sent(), 'List-Unsubscribe'),
            'a sender nobody has classified was stamped as marketing');
        $this->assertSame(0, MarketingUnsubscribeToken::query()->count());
    }

    public function test_a_marketing_email_with_two_recipients_is_left_alone(): void
    {
        $this->mode('report');

        Mail::to(['one@example.test', 'two@example.test'])->send($this->carrier('Abandon Cart'));

        $this->assertNull($this->linkIn($this->sent()),
            'two recipients were given one token: either could unsubscribe the other');
        $this->assertSame(0, MarketingUnsubscribeToken::query()->count());
        $this->assertContains('Marketing email carries no unsubscribe link', $this->messages(),
            'the omission was silent');
    }

    public function test_a_marketing_email_with_no_store_is_left_alone_and_reported(): void
    {
        $this->mode('report');

        Mail::to('buyer@example.test')->send($this->carrier('Abandon Cart', 0));

        $this->assertNull($this->linkIn($this->sent()));
        $this->assertSame(0, MarketingUnsubscribeToken::query()->count());
        $this->assertContains('Marketing email carries no unsubscribe link', $this->messages());
    }

    public function test_a_body_that_already_carries_a_link_is_not_stamped_twice(): void
    {
        $this->mode('report');

        $body = '<html><body><p>Body</p>'
            .'<a href="https://shop.test/'.$this->store->slug.'/unsubscribe/already">out</a></body></html>';
        Mail::to('buyer@example.test')->send($this->carrier('Abandon Cart', null, $body));

        $this->assertSame(0, MarketingUnsubscribeToken::query()->count(),
            'a template that already carries a link had a second one issued');
    }

    /**
     * THE ORDERING, AS BEHAVIOUR RATHER THAN AS A REGISTRATION. `enforce` with no recorded consent holds
     * the message; a held message is not sent, so no token may be minted for it. One row per issued link
     * is the documented cost of this feature, and a row for a send that never happened is a row nobody
     * can ever redeem, in a table D8 forbids pruning.
     */
    public function test_a_message_the_enforcer_holds_has_no_token_issued_for_it(): void
    {
        $this->mode('enforce');

        $result = Mail::to('buyer@example.test')->send($this->carrier('Abandon Cart'));

        $this->assertNull($result, 'the premise failed: the enforcer did not hold this message');
        $this->assertNull($this->sent(), 'a marketing email with no consent was delivered');
        $this->assertSame(0, MarketingUnsubscribeToken::query()->count(),
            'a token was minted for a message that was never sent');
    }

    // ------------------------------------------------------------------ inert by default, never fatal

    public function test_off_issues_no_token_and_reads_nothing(): void
    {
        $this->mode('off');
        $mail = $this->carrier('Abandon Cart');
        $queries = [];
        DB::listen(function ($q) use (&$queries) {
            if (str_contains($q->sql, 'marketing_') || str_contains($q->sql, 'stores')) {
                $queries[] = $q->sql;
            }
        });

        Mail::to('buyer@example.test')->send($mail);

        $this->assertNull($this->linkIn($this->sent()));
        $this->assertSame([], $queries,
            'the shipped default wrote to or read a table this environment may not have');
        $this->assertSame([], $this->messages());
    }

    public function test_a_failing_token_store_cannot_stop_an_email(): void
    {
        $this->mode('report');
        $mail = $this->carrier('Abandon Cart');

        DB::statement('DROP TABLE marketing_unsubscribe_tokens');

        Mail::to('buyer@example.test')->send($mail);

        $message = $this->sent();
        $this->assertNotNull($message, 'a broken token store stopped a marketing email');
        $this->assertNull($this->linkIn($message));
        $this->assertContains('Unsubscribe link could not be issued', $this->messages());

        foreach ($this->logged as $line) {
            $this->assertStringNotContainsStringIgnoringCase(
                'buyer@example.test',
                $line['message'].json_encode($line['context']),
                'an address reached the log'
            );
        }
    }
}
