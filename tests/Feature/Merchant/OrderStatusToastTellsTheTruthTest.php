<?php

namespace Tests\Feature\Merchant;

use App\Models\Order;
use App\Models\Store;
use App\Models\User;
use App\Support\Orders\FulfilmentStateMachine as FSM;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * P4-F040 — TWO THIRDS REFUTED, ONE THIRD LIVE, AND THE LIVE THIRD IS THE SAME LIE AS P4-F038.
 * =================================================================================================
 *
 * THE FINDING, as written: *"Merchant order detail offers 'Cancel Order' at four statuses the
 * writer always refuses, with an untranslated message asserting the order was delivered"*, plus the
 * reviewer's addition — *"the refusal is accompanied by a contradictory unconditional success toast,
 * `'Order status changed.'`, fired from the `complete:` callback … The merchant is told the order
 * was delivered and that the status changed, in two toasts, about an order that is neither."*
 *
 * -------------------------------------------------------------------------------------------------
 * REFUTED: THE OFFER SET. It was fixed after the finding was written, under `P4-F033`.
 * -------------------------------------------------------------------------------------------------
 *
 * `resources/views/order/view.blade.php` no longer carries five hand-written lists of
 * `delivered_status` integers. It builds the menu by intersecting this screen's own `from` lists
 * with `FulfilmentStateMachine::permits()`, asked once in a loop — and the machine permits `cancel`
 * out of PENDING ALONE. So the four offered-and-always-refused controls the finding names are gone,
 * and they cannot come back by hand-editing a list, because the machine has the last word.
 *
 * THAT REFUTATION IS PINNED HERE AND NOT MERELY STATED. A refutation that rests on reading is worth
 * little — this is the class of staleness this lane has now found five times, a finding or a claim
 * that a later change had already settled. The cases below render the real page at `delivered_status`
 * 4 and 5 and assert the control is absent, and at 0 assert it is present, so the refutation fails
 * loudly if the intersection is ever loosened. (`7` and `8` are module-gated per the reviewer's own
 * correction and are not driven: a core installation cannot reach them.)
 *
 * -------------------------------------------------------------------------------------------------
 * LIVE: THE SUCCESS TOAST FIRES ON EVERY OUTCOME, INCLUDING THE REFUSAL.
 * -------------------------------------------------------------------------------------------------
 *
 * jQuery's `complete:` runs after `success:` AND after `error:`, unconditionally. The handler's
 * `success:` arm already branches correctly — `if (data.status == false) { show_toastr('Error',
 * data.message, 'error') }` — and then `complete:` fired a success toast anyway. So a merchant whose
 * move the state machine refused saw the refusal and *"Order status changed."* side by side, and a
 * merchant whose request failed at the network saw an error and a success. The literal was also not
 * put through `__()`, so it reached an Arabic merchant in English on an otherwise Arabic screen.
 *
 * THIS IS `P4-F038`'S DEFECT ON THE OTHER SIDE OF THE WIRE, found the same day: there, a refused
 * status change was wrapped in a success ENVELOPE by the admin API; here, a correctly refused status
 * change is announced as a success by the merchant's own page. The server was right and the screen
 * overrode it.
 *
 * WHY THE SUCCESS TOAST MOVES RATHER THAN DISAPPEARS. A merchant who changes a status and sees
 * nothing cannot tell a success from a dropped click, so the control case below asserts the toast
 * IS still shown on the success path. The fix is a move, not a deletion.
 */
final class OrderStatusToastTellsTheTruthTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const TEMPLATE = 'resources/views/order/view.blade.php';

    /** @return array{0: User, 1: Store} */
    private function merchant(): array
    {
        [$owner, $store] = $this->makeTenant();
        $this->grantPermission($owner, 'Show Order');
        $this->grantPermission($owner, 'Manage Order');

        Cache::forget('admin_details');

        return [$owner->fresh(), $store];
    }

    private function orderAt(Store $store, int $deliveredStatus): Order
    {
        return $this->makeOrder($store, [
            'delivered_status' => $deliveredStatus,
            'product_json' => json_encode([[
                'product_id' => 1, 'name' => 'A thing', 'qty' => 1,
                'price' => 10.0, 'total_orignal_price' => 10.0, 'final_price' => 10.0,
            ]]),
            'product_price' => 10.0,
        ]);
    }

    /** The page, with the premise checks that stop an "it is absent" assertion passing on a redirect. */
    private function pageFor(User $owner, Order $order): string
    {
        $response = $this->actingAs($owner)->get('/order-view/' . Crypt::encrypt($order->id));

        $this->assertSame(200, $response->getStatusCode(), sprintf(
            'PREMISE: the merchant was not shown the order page (HTTP %d), so every assertion about '
            . 'what is and is not on it would pass against the wrong body. CLAUDE.md: assert the '
            . 'landed path, not the status.',
            $response->getStatusCode()
        ));

        $html = (string) $response->getContent();

        $this->assertStringContainsString((string) $order->product_order_id, $html,
            'PREMISE: the page rendered does not name this order, so it is not the order detail page.');

        return $html;
    }

    /**
     * THE `.order_status` CLICK HANDLER, cut out of the page. Scoped on purpose: the page carries
     * several `$.ajax` blocks (the payment-status select, cancel-and-replace, the notes form) and an
     * assertion over the whole document answers "does this string exist anywhere", which CLAUDE.md
     * records as a measured failure mode.
     */
    private function statusClickHandler(string $html): string
    {
        $this->assertSame(
            1,
            preg_match("#\\\$\\(document\\)\\.on\\('click', '\\.order_status'.*?\\n        \\}\\);#s", $html, $m),
            'PREMISE: the `.order_status` click handler is not in the rendered page, so the toast '
            . 'assertions below would be reading some other block — or nothing.'
        );

        return $m[0];
    }

    /** C-style block comments removed, so a census over this template cannot read its own prose. */
    private function withoutBlockComments(string $source): string
    {
        return (string) preg_replace('#/\*.*?\*/#s', '', $source);
    }

    private function cancelControls(string $html): int
    {
        return preg_match_all(
            '#<a[^>]*class="[^"]*order_status[^"]*"[^>]*data-value="' . preg_quote(FSM::CANCEL, '#') . '"#',
            $html
        );
    }

    // =============================================================================================
    //  THE REFUTED TWO THIRDS, PINNED SO THEY CANNOT COME BACK
    // =============================================================================================

    #[Test]
    public function test_premise_the_machine_permits_cancel_out_of_pending_alone(): void
    {
        $this->assertTrue(FSM::permits(FSM::PENDING, FSM::CANCEL),
            'PREMISE: the machine no longer permits a cancel from Pending, so the screen case below '
            . 'is asserting the wrong thing.');

        foreach ([FSM::STATE_CONFIRMED, FSM::STATE_PICKED_UP, FSM::STATE_PARTIALLY_PAID, FSM::STATE_PRE_ORDER] as $from) {
            $this->assertFalse(FSM::permits($from, FSM::CANCEL), sprintf(
                'PREMISE: the machine now permits a cancel out of %d. P4-F040 is about the screen '
                . 'offering a control the WRITER refuses; if the writer has changed, this whole file '
                . 'is measuring a rule that no longer exists.',
                $from
            ));
        }
    }

    #[Test]
    public function test_the_cancel_control_is_offered_on_a_pending_order(): void
    {
        [$owner, $store] = $this->merchant();

        $html = $this->pageFor($owner, $this->orderAt($store, FSM::PENDING));

        $this->assertSame(1, $this->cancelControls($html),
            'the merchant cannot cancel a PENDING order, which the writer permits. A fix to P4-F040 '
            . 'that removed the control everywhere would satisfy the two cases below and break the '
            . 'product; this is the case that refuses it.');
    }

    #[Test]
    public function test_the_cancel_control_is_not_offered_where_the_writer_refuses_it(): void
    {
        [$owner, $store] = $this->merchant();

        foreach ([FSM::STATE_CONFIRMED, FSM::STATE_PICKED_UP] as $state) {
            $html = $this->pageFor($owner, $this->orderAt($store, $state));

            $this->assertSame(0, $this->cancelControls($html), sprintf(
                'P4-F040: "Cancel Order" is offered at delivered_status %d, where '
                . '`Order::order_status_change()` can only ever answer "The order has been '
                . 'delivered. So you cannot cancel the order." This half of the finding was closed '
                . 'by P4-F033 — the menu intersects this screen\'s own `from` lists with '
                . '`FulfilmentStateMachine::permits()` — so a failure here means that intersection '
                . 'has been loosened and the offered-and-refused control is back.',
                $state
            ));
        }
    }

    // =============================================================================================
    //  THE LIVE THIRD
    // =============================================================================================

    #[Test]
    public function test_a_refused_status_change_is_not_also_announced_as_a_success(): void
    {
        [$owner, $store] = $this->merchant();

        $handler = $this->statusClickHandler($this->pageFor($owner, $this->orderAt($store, FSM::PENDING)));

        $this->assertSame(
            1,
            preg_match('#complete:\s*function\s*\([^)]*\)\s*\{(.*?)\}#s', $handler, $m),
            'PREMISE: the handler has no `complete:` callback any more. If the whole callback was '
            . 'removed rather than the toast moved out of it, say so in the fix — this case was '
            . 'written about what is inside it.'
        );

        $this->assertStringNotContainsString('show_toastr', $m[1],
            "P4-F040: THE SUCCESS TOAST FIRES ON EVERY OUTCOME.\n\n"
            . "jQuery's `complete:` runs after `success:` AND after `error:`, unconditionally, and it "
            . "fired `show_toastr('Success', 'Order status changed.', 'success')`. The `success:` arm "
            . "directly above already branches correctly on `data.status == false`, so a merchant "
            . "whose move the state machine REFUSED saw the refusal and \"Order status changed.\" side "
            . "by side. This is P4-F038's defect on the other side of the wire: there the API wrapped "
            . "a refusal in a success envelope; here the page announces one the server refused.\n\n"
            . 'The toast belongs in the non-error branch of `success:`, not here.'
        );
    }

    #[Test]
    public function test_a_real_status_change_is_still_announced(): void
    {
        [$owner, $store] = $this->merchant();

        $handler = $this->statusClickHandler($this->pageFor($owner, $this->orderAt($store, FSM::PENDING)));

        $this->assertSame(
            1,
            preg_match('#if \(data\.status == false\) \{.*?\} else \{(.*?)\n                \}#s', $handler, $m),
            'PREMISE: the `data.status == false` branch is not in the shape this case reads. The '
            . 'handler may have been rewritten; re-read it before changing this expectation.'
        );

        $this->assertStringContainsString('show_toastr', $m[1],
            'the merchant is told NOTHING when a status change succeeds, so the fix deleted the '
            . 'toast instead of moving it. A merchant who sees no answer cannot tell a success from '
            . 'a dropped click.');

        $this->assertStringContainsString('data.message', $handler,
            'the refusal message from the server is no longer shown at all, which is a worse '
            . 'outcome than the contradictory pair this case is about.');
    }

    /**
     * AND THE TOAST MUST BE TRANSLATABLE. The literal was a bare English string in a page the
     * product renders in Arabic (RTL) as well, so an Arabic merchant read one English sentence
     * among Arabic ones. Asserted on the TEMPLATE, because `__()` has already run by the time the
     * page is a string.
     */
    #[Test]
    public function test_the_toast_string_goes_through_the_translator(): void
    {
        /*
         * COMMENTS STRIPPED FIRST, AND THIS CENSUS MEASURED ITS OWN PROSE BEFORE THEY WERE.
         * The fix's own comment in the template quotes the defective line verbatim —
         * `show_toastr('Success', 'Order status changed.', 'success')` — so the sentence occurred
         * twice and only one of them went through `__()`, and the case failed against the CORRECT
         * fix. CLAUDE.md records eight instances of a census satisfied or broken by prose about the
         * thing it measures; this is one more, in a ninth syntax: a C-style block comment inside a
         * `<script>` block, which neither the PHP tokenizer helper nor a Blade `{{-- --}}` strip
         * would have caught.
         */
        $template = $this->withoutBlockComments((string) file_get_contents(base_path(self::TEMPLATE)));

        $occurrences = preg_match_all("#'Order status changed\.'#", $template, $all);
        $translated = preg_match_all("#__\('Order status changed\.'\)#", $template, $wrapped);

        $this->assertGreaterThan(0, $occurrences,
            'PREMISE: the toast string is not in this template at all, so this case is measuring '
            . 'nothing. If the sentence was reworded, reword it here too.');

        $this->assertSame($occurrences, $translated, sprintf(
            'the toast sentence appears %d time(s) and only %d of them go through `__()`. This page '
            . 'renders in Arabic (RTL) as well as English, and a bare literal reaches an Arabic '
            . 'merchant in English.',
            $occurrences,
            $translated
        ));
    }

    #[Test]
    public function test_the_toast_sentence_has_an_arabic_translation(): void
    {
        $ar = json_decode((string) file_get_contents(base_path('resources/lang/ar.json')), true);

        $this->assertIsArray($ar, 'PREMISE: resources/lang/ar.json did not parse as JSON.');

        $this->assertArrayHasKey('Order status changed.', $ar,
            'the toast now goes through `__()` and there is no Arabic entry for it, so wrapping it '
            . 'changed nothing an Arabic merchant sees.');
        $this->assertNotSame('', trim((string) $ar['Order status changed.']),
            'the Arabic entry is empty, which renders as an empty toast rather than as English.');
    }
}
