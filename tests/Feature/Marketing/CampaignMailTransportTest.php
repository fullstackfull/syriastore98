<?php

namespace Tests\Feature\Marketing;

use App\Mail\MarketingCampaignMail;
use App\Models\MarketingUnsubscribeToken;
use App\Services\Marketing\MailCampaignTransport;
use App\Support\Marketing\CampaignTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P05-09` / `MKT-008` — THE SHIPPED TRANSPORT: ONE RECIPIENT, ONE TOKEN, AND NO LINK MEANS NO SEND.
 *
 * `Mail::fake()` IS THE SEAM HERE, so nothing leaves the container; `MAIL_MAILER=array` in
 * `phpunit.xml` is the second, independent stop. This file drives the REAL transport rather than the
 * recording fake, because the properties under test are the Mailable it builds and the token it
 * mints -- neither of which a fake can tell you anything about.
 *
 * THE DECISIVE CASE IS THE REFUSAL. The stamping listener returns at once when the consent gate's
 * mode is `off`, which is the shipped default, so a campaign that relied on it would go out with no
 * way to leave. This transport builds the link itself and REFUSES to send when it cannot -- which is
 * where it departs from the seam, and which the test drives by taking the store's slug away.
 */
final class CampaignMailTransportTest extends SecurityTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        $this->requireTable('marketing_unsubscribe_tokens');

        Mail::fake();
    }

    private function transport(): MailCampaignTransport
    {
        $transport = app(CampaignTransport::class);

        $this->assertInstanceOf(MailCampaignTransport::class, $transport,
            'the container no longer resolves the shipped transport, so this file tests a stand-in');

        return $transport;
    }

    public function test_premise_the_container_binds_the_shipped_transport(): void
    {
        $this->transport();
    }

    public function test_one_message_is_built_per_recipient_and_it_carries_an_unsubscribe_link(): void
    {
        [, $store] = $this->makeTenant();

        $accepted = $this->transport()->send(
            (int) $store->id,
            'reader@example.test',
            null,
            (string) $store->name,
            'Our spring offer',
            "Hello.\n\nTen per cent off.",
        );

        $this->assertTrue($accepted, 'the shipped transport refused a perfectly ordinary send');

        $this->assertSame(1, MarketingUnsubscribeToken::where('store_id', $store->id)->count(),
            'one recipient did not get exactly one unsubscribe token');

        Mail::assertSent(MarketingCampaignMail::class, function (MarketingCampaignMail $mail) use ($store): bool {
            $this->assertSame((string) $store->name, $mail->storeName);
            $this->assertSame('Our spring offer', $mail->campaignSubject);
            $this->assertNotNull($mail->unsubscribeUrl, 'the message carries no unsubscribe link');
            $this->assertStringContainsString('/unsubscribe/', (string) $mail->unsubscribeUrl);
            $this->assertStringContainsString((string) $store->slug, (string) $mail->unsubscribeUrl,
                'the unsubscribe link does not name this store, so the token will not resolve for the recipient');

            return $mail->hasTo('reader@example.test');
        });
    }

    public function test_a_store_with_no_slug_is_refused_rather_than_sent_without_a_way_to_leave(): void
    {
        [, $store] = $this->makeTenant();

        $store->slug = '';
        $store->save();

        $accepted = $this->transport()->send(
            (int) $store->id,
            'reader@example.test',
            null,
            (string) $store->name,
            'S',
            'B',
        );

        $this->assertFalse($accepted,
            'a campaign message went out with no way for the recipient to unsubscribe');

        Mail::assertNothingSent();
        $this->assertSame(0, MarketingUnsubscribeToken::where('store_id', $store->id)->count(),
            'a token was minted for a message that was never sent');
    }

    /**
     * THE BODY IS ESCAPED, AND THE ASSERTION DRIVES THE RENDERED VIEW RATHER THAN THE MAILABLE.
     *
     * A merchant types the campaign body, so it is untrusted text on its way into a recipient's mail
     * client. The view escapes with `e()` and only then applies `nl2br`, written as one expression so
     * the order cannot be edited apart -- the reverse order is a real sink. The positive half matters
     * as much as the negative: a test that only asserted the absence of `<script` would pass against
     * a view that rendered nothing at all (the project skill's trap 6, in the shape it takes here).
     */
    public function test_the_rendered_message_escapes_the_merchants_text_and_keeps_its_paragraphs(): void
    {
        $html = view('emails.marketing-campaign', [
            'storeName' => 'A Shop',
            'campaignSubject' => 'S',
            'campaignBody' => "First line.\nSecond line.\n\n<script>alert(1)</script> & \"quoted\"",
            'unsubscribeUrl' => 'https://example.test/shop/unsubscribe/token',
        ])->render();

        // THE POSITIVE CONTROL: the view really rendered the text and really broke the lines.
        $this->assertStringContainsString('First line.', $html);
        $this->assertStringContainsString('Second line.', $html);
        $this->assertStringContainsString('<br', $html, 'the newlines were not turned into breaks');
        $this->assertStringContainsString('A Shop', $html);

        // THE NEGATIVE: no live tag and no bare ampersand from the merchant's own text.
        $this->assertStringNotContainsString('<script', $html, 'the campaign body reached the recipient as live markup');
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringContainsString('&amp;', $html);
        $this->assertStringContainsString('&quot;', $html);

        // AND THE WAY OUT IS ON THE PAGE.
        $this->assertStringContainsString('https://example.test/shop/unsubscribe/token', $html);
        $this->assertStringContainsString(__('Stop marketing messages'), $html);
    }

    public function test_a_message_with_no_link_renders_no_dead_footer(): void
    {
        $html = view('emails.marketing-campaign', [
            'storeName' => 'A Shop',
            'campaignSubject' => 'S',
            'campaignBody' => 'Body',
            'unsubscribeUrl' => null,
        ])->render();

        $this->assertStringContainsString('Body', $html, 'the view rendered nothing, so the absence below proves nothing');
        $this->assertStringNotContainsString(__('Stop marketing messages'), $html,
            'a footer offering an unsubscribe link was rendered with no link in it');
    }
}
