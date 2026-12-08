<?php

namespace Tests\Feature\Support;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `SUPPORT-001` — THE TICKET LIST'S ORDER LINK POINTED AT THE WRONG ORDER, AND SHOWED THE RIGHT
 *  NUMBER WHILE DOING IT.
 * =================================================================================================
 *
 * `SupportTicketDataTable::dataTable()`'s `order_id` column read
 * `Crypt::encrypt($ticket->id)` — the TICKET's own id — while printing
 * `$ticket->orderData->product_order_id`, which `SupportTicket::orderData()` resolves through
 * `order_id`. So the label named the shopper's order and the href addressed whatever order happens
 * to carry the ticket's id.
 *
 * WHY IT SURVIVED. The two values agree whenever a merchant's ticket ids and order ids happen to
 * line up, and they disagree silently: the link opens, and what a merchant then sees depends on
 * `OrderDocumentAccessGuard`, which owns row ownership for that URI. For an order outside their
 * store they get a refusal from a link that looked fine; for the collision case — an order of
 * theirs whose id equals the ticket's — they get the WRONG ORDER rendered as the right one, and a
 * support reply written against another shopper's order is the cost.
 *
 * THIS IS NOT CLAIMED AS A TENANCY FIX. The guard already decides who may open an order and is
 * untouched; the column now addresses the order the row is about. The two assertions below are
 * therefore about the HREF and not about an HTTP status: a status would be the guard's answer, which
 * is the same before and after.
 *
 * `Crypt::encrypt()` IS AN ENCODING AND NOT A CONTROL here — `APP_KEY` is in git history and
 * unrotated, so an encrypted id in a URL is forgeable (CLAUDE.md). The test decrypts rather than
 * comparing ciphertext because the cipher is randomised per call: two encryptions of the same id do
 * not match as strings, so a string comparison would fail against a correct page.
 */
class TicketListOrderLinkTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $merchant;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        [$merchant, $store] = $this->makeTenant();
        $this->store = $store;

        $this->grantPermission(User::find($merchant->id), 'Manage Support Ticket');
        $this->grantPermission(User::find($merchant->id), 'Replay Support Ticket');
        $this->merchant = User::find($merchant->id);

        (new User)->flushCache();
    }

    /** @param array<string, mixed> $attributes */
    private function ticket(array $attributes = []): int
    {
        return (int) DB::table('support_tickets')->insertGetId(array_merge([
            'store_id' => (int) $this->store->id,
            'ticket_id' => 'T-' . $this->uniqueFixtureRef(),
            'title' => 'PRINTER WILL NOT FEED',
            'description' => 'The label printer jams on every third label.',
            'status' => 'open',
            'created_by' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ], $attributes));
    }

    private function rows(): array
    {
        $response = $this->actingAs($this->merchant)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
            ->get('/support_ticket?draw=1&start=0&length=10');

        $response->assertStatus(200);

        return $response->json('data') ?? [];
    }

    /** The order id a rendered `order_id` cell links to, or null when it is not a link. */
    private function linkedOrderId(string $cell): ?int
    {
        if (! preg_match('~href="([^"]+)"~', $cell, $match)) {
            return null;
        }

        $segments = explode('/', rtrim(html_entity_decode($match[1], ENT_QUOTES), '/'));

        return (int) Crypt::decrypt(urldecode(end($segments)));
    }

    public function test_the_order_column_links_to_the_orders_own_row(): void
    {
        $order = $this->makeOrder($this->store, ['product_order_id' => 'ORDER-ON-THE-TICKET']);

        /*
         * THE IDS ARE FORCED APART. With `support_tickets.id` and `orders.id` both at 1 — which is
         * what a fresh fixture gives — the wrong link and the right one are the same URL and this
         * case passes against the defect. The padding tickets push the ticket id past the order id.
         */
        $this->ticket();
        $this->ticket();
        $ticket = $this->ticket(['order_id' => (int) $order->id]);

        $this->assertNotSame((int) $order->id, $ticket, 'premise: the two ids must differ, or the case proves nothing');

        $rows = $this->rows();
        $cell = null;

        foreach ($rows as $row) {
            if (str_contains((string) ($row['ticket_id'] ?? ''), (string) DB::table('support_tickets')->where('id', $ticket)->value('ticket_id'))) {
                $cell = (string) $row['order_id'];
            }
        }

        $this->assertNotNull($cell, 'premise: the ticket must be on the merchant\'s own list');
        $this->assertStringContainsString('ORDER-ON-THE-TICKET', $cell, 'the cell must name the order');

        $this->assertSame(
            (int) $order->id,
            $this->linkedOrderId($cell),
            'the link must address the order the row names. It addressed the TICKET\'s id, so the '
            . 'label and the href described different orders.'
        );
    }

    public function test_a_ticket_with_no_order_offers_no_order_link_at_all(): void
    {
        $this->ticket();

        $rows = $this->rows();

        $this->assertNotSame([], $rows, 'premise: the merchant must see their own ticket');

        foreach ($rows as $row) {
            $this->assertSame('-', (string) $row['order_id'],
                'a ticket raised with no order must print a dash. The old shape rendered a clickable '
                . '`#-` pointing at the ticket\'s own encrypted id — an invitation to open somebody '
                . 'else\'s order from a row that names none.'
            );
        }
    }
}
