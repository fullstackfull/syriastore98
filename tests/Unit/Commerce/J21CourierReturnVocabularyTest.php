<?php

namespace Tests\Unit\Commerce;

use App\Support\Orders\FulfilmentStateMachine as SM;
use Tests\TestCase;

/**
 * `J21` — THE COURIER'S VOCABULARY, AND WHAT THE RULING DOES *NOT* TOUCH.
 * =================================================================================================
 *
 * The owner ruled, 2026-11-30: **"No — the courier may not declare a return."**
 * (`docs/development/OWNER-DECISION-PACKAGE.md`, *DECIDED 2026-11-30 (batch six)*.)
 *
 * This file pins the RULE. `tests/Feature/Security/J21CourierReturnRefusedTest` drives the three
 * doors that ask it, and `tests/Feature/Commerce/OrderFulfilmentStateMachineTest` and
 * `Gap135ShopperStatusVocabularyTest` already pin the order's own matrix and the shopper's rule.
 *
 * TWO HALVES, AND THE SECOND IS THE ONE THAT CAN DECAY SILENTLY.
 *
 *   1. `return` is refused for a driver. One word, strictly compared, every state.
 *   2. NOTHING ELSE MOVES. `PERMITTED[STATE_SHIPPED]` still holds `return` — the MERCHANT keeps it,
 *      and an edit to that row would have taken it from them; `SHOPPER_PERMITTED` is still
 *      `[cancel]`; the driver's four progression words and `cancel` still answer `null`; and the two
 *      module values that share `orders.delivered_status` (7 Partially Paid, 8 Pre Order) are
 *      untouched, because the rule is a REFUSAL LIST of one word and not a default-deny allowlist.
 *
 * WHY A REFUSAL LIST RATHER THAN THE SAFE-SET INVERSION `CLAUDE.md` PREFERS. The inversion exists
 * because a list of dangerous spellings is always short by the one nobody thought of. It does not
 * apply here, and the reason is measurable rather than stylistic: the words are a CLOSED
 * enumeration on this class (`governs()`), the writer's `return` arm is reached by exactly one
 * value — `$order_status == 'return'` after `wordOf()` has already turned every non-string into
 * `''` — and a default-deny allowlist for the driver would additionally refuse `pre_order` and the
 * `PartialPayments` vocabulary, which the owner's decision says nothing about and which
 * `ApiOrderFilterStatusCoverageTest` exists to keep writable.
 * `test_the_only_value_the_writers_return_arm_matches_is_the_one_that_is_refused` closes the gap
 * the inversion would have closed, by driving the arm's own comparison rather than trusting a list.
 */
class J21CourierReturnVocabularyTest extends TestCase
{
    /** Every word this machine governs. */
    private const WORDS = [
        SM::CANCEL, SM::CONFIRMED, SM::PICKED_UP, SM::SHIPPED, SM::DELIVERED, SM::RETURNED,
    ];

    // ---------------------------------------------------------------------------------------------
    //  HALF ONE -- the ruling
    // ---------------------------------------------------------------------------------------------

    public function test_the_forbidden_list_is_exactly_the_one_word_the_owner_named(): void
    {
        $this->assertSame([SM::RETURNED], SM::DRIVER_FORBIDDEN,
            'J21 is "the courier may not declare a return" and nothing else. A longer list takes a '
            . 'capability the owner did not rule on; a shorter one leaves the ruling unimplemented.');
    }

    public function test_a_driver_is_refused_the_return(): void
    {
        $this->assertSame(SM::MESSAGE_DRIVER_NOT_PERMITTED, SM::refusalForDriver(SM::RETURNED),
            'J21: a `DeliveryBoy` asking for `return` must be refused.');
    }

    /**
     * THE REFUSAL IS THE SENTENCE THE THREE DOORS ALREADY ANSWER, in both catalogues.
     *
     * A new string would have gone out untranslated to every Arabic merchant and driver, which
     * `CLAUDE.md` puts in the escalate set. `You do not have permission to perform this action.` is
     * already `resources/lang/en.json` and `ar.json`, put there by the GAP-277 permission gate on
     * these same doors, and it is what `DashboardController::orderPermissionDenied()` and
     * `ApiController::orderStateChangePermissionDenied()` both answer.
     */
    public function test_the_refusal_is_an_already_translated_sentence(): void
    {
        $this->assertSame('You do not have permission to perform this action.',
            SM::MESSAGE_DRIVER_NOT_PERMITTED,
            'The driver refusal is no longer the sentence the three doors already answer for an '
            . 'unpermitted caller, so this ruling now needs an en.json/ar.json entry of its own.');

        foreach (['en', 'ar'] as $locale) {
            $catalogue = json_decode(
                (string) file_get_contents(base_path('resources/lang/' . $locale . '.json')),
                true
            );

            $this->assertIsArray($catalogue, 'resources/lang/' . $locale . '.json is not valid JSON.');
            $this->assertArrayHasKey(SM::MESSAGE_DRIVER_NOT_PERMITTED, $catalogue,
                'The J21 refusal is missing from ' . $locale . '.json, so an Arabic driver would '
                . 'read an English sentence -- a defect this project has already shipped once.');
            $this->assertNotSame('', trim((string) $catalogue[SM::MESSAGE_DRIVER_NOT_PERMITTED]),
                'The ' . $locale . '.json entry for the J21 refusal is empty.');
        }
    }

    /**
     * THE RULE DOES NOT ASK WHICH STATE THE ORDER IS IN, and that is deliberate rather than lazy.
     *
     * The authorising sentence names `STATE_SHIPPED`; the ruling is *"the courier may not declare a
     * return"*. `PERMITTED[STATE_SHIPPED]` holds `delivered` and `PERMITTED[STATE_DELIVERED]` holds
     * `return`, so a from-state-scoped refusal is one extra request from the same row — the
     * composition this codebase has measured twice on the courier webhook (`2 -> 0 -> 1` and
     * `1 -> 0 -> 2`). The Feature file drives both hops.
     */
    public function test_the_refusal_does_not_depend_on_the_from_state(): void
    {
        $this->assertSame(['word'], array_map(
            fn (\ReflectionParameter $p) => $p->getName(),
            (new \ReflectionMethod(SM::class, 'refusalForDriver'))->getParameters()
        ), 'refusalForDriver() takes a from-state, so the rule can be satisfied by one hop through '
            . 'another state. The ruling is about the courier declaring a return, not about one '
            . 'row of the matrix.');
    }

    /**
     * THE ONLY VALUE THE WRITER'S `return` ARM ACTS ON IS THE ONE THAT IS REFUSED.
     *
     * This is the case that makes the one-entry refusal list safe. `Order::order_status_change()`
     * normalises with `wordOf()` and then compares `$order_status == 'return'` — LOOSE — so the
     * question "is the list short by a spelling" is answerable by driving that pair rather than by
     * imagination. Every value that reaches the arm must be refused; every value that is refused
     * must reach the arm, or the rule would be refusing something the product permits.
     */
    public function test_the_only_value_the_writers_return_arm_matches_is_the_one_that_is_refused(): void
    {
        $candidates = [
            'return', 'Return', 'RETURN', ' return', 'return ', 'returned', 'ret', '',
            '0', '1', 'cancel', 'delivered', 'pre_order',
            true, false, null, 0, 1, 1.0, [], ['return'],
            /*
             * THE `Stringable` SHAPE, which `wordOf()`'s own docblock names as the second way the
             * writer's loose `==` and a strict `in_array` diverge: `$obj == 'return'` is TRUE under
             * PHP 8 while `in_array($obj, [...], true)` is FALSE. It cannot arrive from a request
             * body (JSON yields no objects) but the writer is a public static method the whole
             * application and every vendored module can call. `wordOf()` is what makes the two
             * sides agree, and this entry is the case that would notice if it stopped.
             */
            new class {
                public function __toString(): string
                {
                    return 'return';
                }
            },
        ];

        foreach ($candidates as $raw) {
            $normalised = SM::wordOf($raw);
            $reachesTheArm = $normalised == SM::RETURNED;      // the writer's own loose comparison
            $isRefused = SM::refusalForDriver($raw) !== null;

            $this->assertSame($reachesTheArm, $isRefused, sprintf(
                'Value %s: the writer\'s `return` arm %s it, and the J21 rule %s it. The two must '
                . 'agree exactly -- a value the arm acts on and the rule admits is the ruling '
                . 'unimplemented, and a value the rule refuses but the arm ignores is a capability '
                . 'removed that the owner did not rule on.',
                var_export($raw, true),
                $reachesTheArm ? 'MATCHES' : 'does not match',
                $isRefused ? 'REFUSES' : 'admits'
            ));
        }
    }

    // ---------------------------------------------------------------------------------------------
    //  HALF TWO -- what the ruling does not touch
    // ---------------------------------------------------------------------------------------------

    /**
     * THE PERMITTED SET IS WRITTEN OUT AND NOT DERIVED FROM THE CONSTANT UNDER TEST.
     *
     * The first version of this case iterated `array_diff(self::WORDS, SM::DRIVER_FORBIDDEN)`, which
     * reads the very list it is checking: adding `cancel` to `DRIVER_FORBIDDEN` removed it from the
     * iteration and the case passed. Measured -- mutation `J21/4` SURVIVED it -- and it is the
     * shape CLAUDE.md records as a census satisfied by the thing it measures.
     */
    public function test_every_other_governed_word_is_still_the_drivers(): void
    {
        foreach ([SM::CANCEL, SM::CONFIRMED, SM::PICKED_UP, SM::SHIPPED, SM::DELIVERED] as $word) {
            $this->assertNull(SM::refusalForDriver($word),
                'J21 removed `' . $word . '` from the courier\'s vocabulary as well. The decision '
                . 'names `return` alone, and carrying the parcel IS the driver\'s authorization for '
                . 'the progression words -- a gate that takes them takes the driver app offline.');
        }
    }

    /**
     * THE TWO NON-FULFILMENT VALUES THAT SHARE THE COLUMN ARE UNTOUCHED. `pre_order` and the
     * `PartialPayments` words are handled by module arms below the writer's six and write
     * `delivered_status` 8 and 7. The decision says nothing about them, so a default-deny rule
     * would have been a wider change than it authorises.
     */
    public function test_the_ungoverned_module_words_are_untouched(): void
    {
        foreach (['pre_order', 'partial', 'partially_paid', 'pending', ''] as $word) {
            $this->assertNull(SM::refusalForDriver($word),
                'The J21 rule refused `' . $word . '`, which this machine does not govern. It is '
                . 'handled by a module arm of the shared writer or refused there by name; refusing '
                . 'it here is a behaviour change the decision does not authorise.');
        }
    }

    /**
     * THE MERCHANT'S OWN MATRIX IS NOT EDITED, which is the half an implementation could most
     * easily get wrong: the decision's `Where` row points at `PERMITTED[STATE_SHIPPED]`, and
     * deleting `return` from it would have taken the merchant's return out of SHIPPED with it.
     */
    public function test_the_orders_own_matrix_still_permits_a_return_out_of_shipped(): void
    {
        $this->assertContains(SM::RETURNED, SM::matrix()[SM::STATE_SHIPPED],
            'PERMITTED[STATE_SHIPPED] no longer holds `return`. J21 narrows the COURIER, not the '
            . 'order: the merchant, their staff holding `Manage Order` and the platform operator all '
            . 'still declare a return out of SHIPPED, and the decision does not say otherwise.');

        $this->assertTrue(SM::permits(SM::STATE_SHIPPED, SM::RETURNED),
            'The order-level transition `6 -> return` is refused for everybody, which is wider than '
            . 'the ruling.');

        $this->assertContains(SM::RETURNED, SM::matrix()[SM::STATE_DELIVERED],
            'PERMITTED[STATE_DELIVERED] no longer holds `return`, so the ordinary post-delivery '
            . 'return workflow the owner\'s H2 decision preserved has been narrowed.');
    }

    public function test_the_shoppers_own_rule_is_unchanged(): void
    {
        $this->assertSame([SM::CANCEL], SM::SHOPPER_PERMITTED,
            'The shopper\'s GAP-135 rule moved. J21 is a separate ruling about a separate '
            . 'principal, and merging the two would change what a shopper may do.');

        $this->assertSame(SM::MESSAGE_SHOPPER_NOT_PERMITTED, SM::refusalForShopper(SM::RETURNED),
            'The shopper\'s refusal for `return` changed. Each principal keeps its own '
            . 'already-translated sentence.');
    }

    /**
     * AND THE DRIVER RULE AND THE SHOPPER RULE ARE DIFFERENT RULES. If one ever delegated to the
     * other, widening either would silently widen both.
     */
    public function test_the_driver_rule_and_the_shopper_rule_do_not_answer_for_each_other(): void
    {
        $this->assertNull(SM::refusalForDriver(SM::CANCEL),
            'The driver rule refuses `cancel`, which is the SHOPPER\'s only permitted word -- the '
            . 'two lists have been crossed.');

        $this->assertNotNull(SM::refusalForShopper(SM::DELIVERED),
            'The shopper rule now admits `delivered`, which is a DRIVER word. GAP-135 narrowed the '
            . 'shopper to `cancel` and J21 must not have widened it.');
    }
}
