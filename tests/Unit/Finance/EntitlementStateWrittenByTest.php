<?php

namespace Tests\Unit\Finance;

use App\Support\Finance\EntitlementStateLabel;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * `P05-01` / `D-N43` -- EVERY STATE A MERCHANT MAY NOT TYPE SAYS WHERE IT IS WRITTEN.
 * =================================================================================================
 *
 * WHAT `D-N43` ASKED AND WHY THE ANSWER IS NOT A WIDER `SELECTABLE`. The open decision was whether
 * a merchant may declare `cancelled` or `refunded` by hand. `EntitlementStateLabel`'s own docblock
 * had already answered no on the merits -- typing either would fabricate a reversal, and
 * `P5-FIN-3`'s request-is-not-completion ruling says the same thing from the other direction -- and
 * both engine paths that DO write them are present and reachable, measured on this revision:
 * `Order::order_status_change()` and two API controllers ask
 * `OrderEntitlementReversal::reverseOrLog()` with `REASON_CANCELLED`, and `OrderRefundController`
 * asks `reverse()` with `REASON_REFUNDED`. So nothing is owed to the merchant in the way of a
 * hand-declaration.
 *
 * WHAT WAS GENUINELY MISSING WAS THE OTHER HALF OF THAT ANSWER. The screen rendered the state as a
 * `selected disabled` option and stopped. The merchant read "Refunded", could not change it, and
 * was told neither why nor where it is changed -- a dead end that the same view's own comment about
 * its hidden withdrawal button argues against in terms ("a disabled control a merchant cannot
 * explain"). `writtenBy()` is that half.
 *
 * THIS FILE IS A RATCHET, NOT A REPRODUCTION, and the thing it ratchets is a SET rather than a
 * string. The failure it exists to prevent is a seventh state arriving in the production enum,
 * being added to `STATES` so the badge and the disabled option render correctly, and reaching the
 * merchant as an unexplained dead control -- which is exactly how `pending` and `partially_paid`
 * got there in the first place, two states past a branch written for two. Keyed on
 * `states()` minus `selectable()`, so it cannot be satisfied by a list this file also writes out.
 *
 * IT DOES NOT PASTE AN ARABIC OR AN ENGLISH SENTENCE. A pasted literal pins today's wording and
 * turns red on an approved rewording; worse, pasting the English one makes the case vacuous the
 * moment the translation goes missing, which is the failure the sibling bilingual screen test
 * exists to catch. Every expectation here is computed.
 */
class EntitlementStateWrittenByTest extends TestCase
{
    /** @return array<string, array{0: string}> */
    public static function engineWrittenStates(): array
    {
        return [
            'cancelled' => ['cancelled'],
            'refunded' => ['refunded'],
            'pending' => ['pending'],
            'partially_paid' => ['partially_paid'],
        ];
    }

    /** @return array<string, array{0: string}> */
    public static function selectableStates(): array
    {
        return [
            'paid' => ['paid'],
            'unpaid' => ['unpaid'],
        ];
    }

    /**
     * THE RATCHET. Not "the four I expect" -- the complement of the selectable pair, computed from
     * the class, so adding a state to the enum without explaining it fails here.
     */
    public function test_exactly_the_states_a_merchant_may_not_choose_carry_a_written_by_sentence(): void
    {
        $owed = array_values(array_diff(
            EntitlementStateLabel::states(),
            EntitlementStateLabel::selectable()
        ));

        $explained = EntitlementStateLabel::engineWritten();

        sort($owed);
        sort($explained);

        $this->assertSame($owed, $explained,
            'Every state a merchant may NOT choose must say where it IS written, or the screen '
            . 'shows a disabled control with no explanation and no way out. States owed a sentence: '
            . implode(', ', array_diff($owed, $explained)) . '. Sentences for states that do not '
            . 'need one: ' . implode(', ', array_diff($explained, $owed)) . '.');
    }

    #[DataProvider('engineWrittenStates')]
    public function test_an_engine_written_state_names_a_real_route_out(string $state): void
    {
        $sentence = EntitlementStateLabel::writtenBy($state);

        $this->assertIsString($sentence, "`{$state}` cannot be chosen and explains nothing.");
        $this->assertNotSame('', trim($sentence));

        /*
         * It has to SAY something about where the state comes from, or it is decoration. The two
         * reversal states point the merchant at an action; the two gateway states tell them no
         * action of theirs applies. Asserted as "mentions a route or refuses one", not as a pasted
         * sentence, because the wording is the product's to change and the obligation is not.
         */
        $this->assertMatchesRegularExpression(
            '/(order|refund|gateway)/i',
            $sentence,
            "`{$state}`'s sentence names neither the order, the refund request nor the gateway, so "
            . 'it tells the merchant nothing they can act on.'
        );
    }

    /**
     * The negative half, and it is not symmetry for its own sake: a sentence on a selectable state
     * would be printed beside a control the merchant CAN use, and the view wires
     * `aria-describedby` off the same call -- so a non-null answer here becomes a description
     * contradicting an enabled control.
     */
    #[DataProvider('selectableStates')]
    public function test_a_state_a_merchant_may_choose_explains_nothing(string $state): void
    {
        $this->assertTrue(EntitlementStateLabel::isSelectable($state), "PREMISE: `{$state}` is not selectable.");
        $this->assertNull(EntitlementStateLabel::writtenBy($state));
    }

    /**
     * An unrecognised value gets no sentence for the same reason `tone()` gives it `neutral` and
     * `label()` shows it as itself: naming a writer for a value nothing in this application wrote
     * would be a guess presented to a merchant as a fact about their money.
     */
    public function test_a_state_this_application_does_not_recognise_is_not_given_a_writer(): void
    {
        $this->assertFalse(EntitlementStateLabel::isKnown('settled_offline'));
        $this->assertNull(EntitlementStateLabel::writtenBy('settled_offline'));
        $this->assertNull(EntitlementStateLabel::writtenBy(''));
        $this->assertNull(EntitlementStateLabel::writtenBy(null));
    }

    /** Surrounding whitespace must not turn a known state into an unexplained one. */
    public function test_surrounding_whitespace_does_not_hide_the_sentence(): void
    {
        $this->assertSame(
            EntitlementStateLabel::writtenBy('refunded'),
            EntitlementStateLabel::writtenBy("  refunded\n")
        );
    }
}
