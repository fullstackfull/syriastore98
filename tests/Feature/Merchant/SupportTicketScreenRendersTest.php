<?php

namespace Tests\Feature\Merchant;

use App\Models\Setting;
use App\Models\Store;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P2.5-F-02` — THE REDESIGNED SUPPORT TICKET DESK RENDERS, IN ALL FOUR COMBINATIONS.
 * =================================================================================================
 *
 * `SupportTicketScreenCompositionTest` asserts the composition over source. That is necessary and
 * not sufficient: two Breeze views in this repository returned HTTP 200 with perfect chrome and an
 * EMPTY content area while every source assertion about them passed, because a layout that
 * `@yield`s never prints a `$slot`. So this drives the real route — a ticket, a reply, two
 * attachments — in English LTR and Arabic RTL, light and dark, and looks for the composition in the
 * DOM.
 *
 * THE 200 IS A PREMISE, NOT CEREMONY. `SupportTicketController::edit()` answers a redirect when
 * `Replay Support Ticket` is absent, and a redirect from a missing permission is indistinguishable
 * from a redirect from a broken fixture — so the failure message says which to read.
 *
 * WHAT THIS DOES NOT ESTABLISH, stated rather than implied: no capture was taken, no pixel was
 * measured, no focus state was driven in a browser, and nobody who reads Arabic has looked at this
 * screen. The direction and scheme assertions are about the DOCUMENT — that the page really
 * rendered in that direction and that scheme — not about how it looks. Every string on the screen
 * was already in both catalogues before this change; no key was added, so there is no new
 * translation to accept.
 */
final class SupportTicketScreenRendersTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $actor;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $owner = $this->makeMerchant();
        $this->store = $this->makeStore($owner, ['default_language' => 'en']);
        $owner->current_store = $this->store->id;
        $owner->save();
        (new User)->flushCache();

        $this->grantPermission(User::find($owner->id), 'Replay Support Ticket');
        $this->actor = User::find($owner->id);

        $this->assertTrue($this->actor->isAbleTo('Replay Support Ticket'),
            'premise: the actor cannot open the reply screen, so every case here is vacuous.');
    }

    private function makeTicket(string $status): SupportTicket
    {
        $ticket = SupportTicket::forceCreate([
            'ticket_id' => 'T-' . bin2hex(random_bytes(4)),
            'title' => 'Damascus delivery delay',
            'description' => '<p>The parcel has not arrived.</p>',
            'status' => $status,
            /* Two uploads, so the attachment list is really on the page rather than only in the
               template — and one of them carries a Latin extension, which is the run `<bdi>` is
               there for inside an Arabic page. */
            'attachment' => json_encode(['support/receipt-1842.pdf', 'support/photo.jpg']),
            'store_id' => $this->store->id,
            'created_by' => (int) $this->actor->id,
        ]);

        DB::table('support_conversions')->insert([
            'ticket_id' => $ticket->id,
            'description' => '<p>We are sending a replacement.</p>',
            'attachments' => json_encode(['support/label.pdf']),
            'sender' => (string) $this->actor->id,
            'store_id' => $this->store->id,
            'created_at' => now()->subHour(),
            'updated_at' => now()->subHour(),
        ]);

        return $ticket;
    }

    private function setDarkLayout(User $principal, bool $dark): void
    {
        Setting::query()
            ->where('name', 'cust_darklayout')
            ->where('created_by', $principal->creatorId())
            ->delete();

        if ($dark) {
            Setting::forceCreate([
                'name' => 'cust_darklayout', 'value' => 'on',
                'created_by' => $principal->creatorId(),
                'store_id' => $principal->current_store,
            ]);
        }

        Cache::forget('admin_details');
        (new Setting)->flushCache();
    }

    #[Test]
    public function test_the_desk_renders_its_redesigned_cards_in_both_directions_and_schemes(): void
    {
        $ticket = $this->makeTicket('On Hold');

        foreach ([['en', false], ['en', true], ['ar', false], ['ar', true]] as [$language, $dark]) {
            $leg = $language . '/' . ($dark ? 'dark' : 'light');

            /* Both the column and the session: `SetLocate::handle()` reads the session only inside
               the install-marker branch, so the column is what actually switches the locale. */
            $principal = User::find($this->actor->id);
            $principal->language = $language;
            $principal->save();
            (new User)->flushCache();

            $this->setDarkLayout($principal, $dark);

            $response = $this->actingAs(User::find($this->actor->id), 'web')
                ->withSession(['LANGUAGE' => $language])
                ->get(route('support_ticket.edit', $ticket->id));

            $this->assertSame(200, $response->getStatusCode(), sprintf(
                'premise: the reply screen answered %d on the %s leg. A 302 is either the '
                . '`Replay Support Ticket` gate or the controller\'s ownership check; any other '
                . 'status is the fixture.', $response->getStatusCode(), $leg));

            $html = (string) preg_replace('~<script\b[^>]*>.*?</script>~is', '',
                (string) $response->getContent());

            $this->assertStringContainsString($language === 'ar' ? 'dir="rtl"' : 'dir="ltr"', $html,
                "premise: the {$leg} leg did not render in that direction");

            /* MEASURED, NOT ASSUMED: the layout prints `data-ss-theme="dark"` only in dark; the
               light scheme is the ABSENCE of the attribute, not `="light"`. */
            if ($dark) {
                $this->assertStringContainsString('data-ss-theme="dark"', $html,
                    "premise: the {$leg} leg did not render in the dark scheme");
            } else {
                $this->assertStringNotContainsString('data-ss-theme="dark"', $html,
                    "premise: the {$leg} leg rendered the dark scheme");
            }

            /* 1 — THE TICKET'S SUBJECT IS THE CARD'S HEADING, direction-isolated. Asserted on the
                   rendered element: the heading could be in the template with the card rendering
                   nothing around it. */
            $this->assertMatchesRegularExpression(
                '~<h2[^>]*class="ss-card__title"[^>]*>\s*<bdi>\s*Damascus delivery delay\s*</bdi>~',
                $html,
                "the ticket subject is not the card's heading on the {$leg} leg");

            /* 2 — THE STATUS IS A DS BADGE WITH ITS OWN INK AND FILL, not a host `badge bg-*`.
                   `On Hold` maps to `warning`, which was `bg-warning` — 1.68:1 on the light card. */
            $this->assertMatchesRegularExpression(
                '~<span[^>]*class="ss-badge ss-badge--warning"[^>]*>~',
                $html,
                "the ticket status is not on the DS badge on the {$leg} leg");
            $this->assertStringNotContainsString('badge rounded p-2', $html,
                "a host badge is still painting a status on the {$leg} leg");

            /* 3 — THE FACTS ARE A DEFINITION LIST, and the customer name is inside it. */
            $this->assertStringContainsString('class="ss-deflist mb-0"', $html,
                "the ticket facts are not on the DS definition list on the {$leg} leg");
            $this->assertStringContainsString('class="ss-deflist__key"', $html,
                "the definition list has no keys on the {$leg} leg");

            /* 4 — THE ATTACHMENT FILENAME IS THE LINK TEXT. Before this, the anchor was an icon
                   named `title="Download"`, once per file, with the name as inert text beside it. */
            $this->assertMatchesRegularExpression(
                '~<a download="" href="[^"]*support/receipt-1842\.pdf"><bdi>support/receipt-1842\.pdf</bdi>~',
                $html,
                "the attachment filename is not the download link's own text on the {$leg} leg");

            /* 5 — THE REPLY IS ITS OWN CARD WITH AN h2 SENDER, and the reply form's footer is the
                   DS footer rather than a `modal-footer` on a page form. */
            $this->assertGreaterThanOrEqual(3, substr_count($html, 'ss-card__body'),
                "the ticket, the reply and the reply form are not three cards on the {$leg} leg");
            $this->assertStringContainsString('ss-card__footer ss-card__footer--end', $html,
                "the reply form has no DS footer on the {$leg} leg");

            /* 6 — THE HOST CONTAINERS ARE GONE FROM THE CONTENT COLUMN. Scoped to the content
                   column, because the shared chrome uses `.card` elsewhere on every page and a
                   whole-page assertion would be answering a different question. */
            $at = strpos($html, 'id="printableArea"');
            $this->assertNotFalse($at, "the printable region is gone on the {$leg} leg");
            $end = strpos($html, 'ss-card__footer ss-card__footer--end', $at);
            $this->assertNotFalse($end, "the content column did not render to its end on the {$leg} leg");
            $column = substr($html, $at, $end - $at);

            $this->assertStringNotContainsString('class="card-header', $column,
                "a host card header is still rendering inside the content column on the {$leg} leg");
            $this->assertStringNotContainsString('class="card-body', $column,
                "a host card body is still rendering inside the content column on the {$leg} leg");

            /* 7 — NO h6 ANYWHERE IN THE CONTENT COLUMN. The layout's own `<h1 class="h3">` is
                   above it, so this is the half of the outline this screen owns. */
            $this->assertStringNotContainsString('<h6', $column,
                "an h6 section title is back inside the content column on the {$leg} leg");

            /* 8 — THE HINT IS BOUND TO ITS CONTROL in the rendered DOM, which is the half the
                   source census cannot see: `x-ss.field-help` could render with a different id. */
            $this->assertStringContainsString('id="file-help"', $html,
                "the multiple-files hint has no id on the {$leg} leg");
            $this->assertStringContainsString('aria-describedby="file-help"', $html,
                "the file control does not reference its hint on the {$leg} leg");
        }
    }

    /**
     * THE OTHER HALF OF THE STATUS MAP, driven rather than reasoned about: `Closed` was
     * `bg-primary` — white on the merchant's own brand fill, which 4 of the 10 shipped presets
     * fail — and it is now the DS brand pair. A closed ticket ALSO hides the reply form, so this
     * case proves the card that disappears is the right one.
     */
    #[Test]
    public function test_a_closed_ticket_uses_the_brand_pair_and_offers_no_reply_form(): void
    {
        $ticket = $this->makeTicket('Closed');

        $response = $this->actingAs(User::find($this->actor->id), 'web')
            ->get(route('support_ticket.edit', $ticket->id));

        $this->assertSame(200, $response->getStatusCode(),
            'premise: the closed-ticket screen did not render');

        $html = (string) preg_replace('~<script\b[^>]*>.*?</script>~is', '',
            (string) $response->getContent());

        $this->assertMatchesRegularExpression(
            '~<span[^>]*class="ss-badge ss-badge--brand"[^>]*>~',
            $html,
            'a closed ticket no longer takes the DS brand pair, so its status is painted by '
            . 'something else');

        $this->assertStringNotContainsString('ss-card__footer--end', $html,
            'a closed ticket still offers the reply form');
        $this->assertStringNotContainsString('aria-describedby="file-help"', $html,
            'a closed ticket still offers the attachment control');
    }

    /**
     * A TICKET WITH NO ATTACHMENTS AND NO REPLIES. The empty case is the other half of this screen
     * and it is the half a fixture that always has content never reaches: the attachment heading
     * must be ABSENT rather than present and empty, in both directions.
     */
    #[Test]
    public function test_a_bare_ticket_renders_without_an_empty_attachment_section(): void
    {
        $ticket = SupportTicket::forceCreate([
            'ticket_id' => 'T-' . bin2hex(random_bytes(4)),
            'title' => 'Question about sizing',
            'description' => '<p>Which size is this?</p>',
            'status' => 'open',
            'attachment' => json_encode([]),
            'store_id' => $this->store->id,
            'created_by' => (int) $this->actor->id,
        ]);

        foreach (['en', 'ar'] as $language) {
            $principal = User::find($this->actor->id);
            $principal->language = $language;
            $principal->save();
            (new User)->flushCache();

            $response = $this->actingAs(User::find($this->actor->id), 'web')
                ->withSession(['LANGUAGE' => $language])
                ->get(route('support_ticket.edit', $ticket->id));

            $this->assertSame(200, $response->getStatusCode(),
                "premise: a ticket with no attachments did not render on the {$language} leg");

            $html = (string) $response->getContent();

            $at = strpos($html, 'id="printableArea"');
            $this->assertNotFalse($at, "the printable region is gone on the {$language} leg");
            $column = substr($html, $at, (strpos($html, 'ss-card__footer', $at) ?: strlen($html)) - $at);

            $this->assertStringNotContainsString('<h3 class="ss-label">', $column,
                "an empty attachment heading is rendered on the {$language} leg: the section is "
                . 'gated on the decoded list, so a ticket with no uploads must have no heading');
            $this->assertStringNotContainsString('<a download=""', $column,
                "a download link is rendered for a ticket with no attachments on the {$language} leg");

            /* And the ticket itself still rendered, so the assertions above are about an absent
               section rather than an absent page. */
            $this->assertStringContainsString('Question about sizing', $column,
                "premise: the ticket did not render at all on the {$language} leg");
        }
    }
}
