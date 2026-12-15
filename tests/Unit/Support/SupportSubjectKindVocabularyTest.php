<?php

namespace Tests\Unit\Support;

use App\Support\SupportDesk\SupportSubjectKinds;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `SUPPORT-001` — THE SUPPORT-TEAM QUEUE VOCABULARY AND THE ROUTING RULE, WITHOUT A DATABASE.
 * =================================================================================================
 *
 * `SupportTeamRoutingTest` drives the screen, the doors, the tenancy and the stored routing. None
 * of that notices a queue with no Arabic name, a fallback key that leaked into the tickable list,
 * or the routing rule's two tests in the wrong ORDER — each of which is a product defect that
 * renders at HTTP 200 and routes real work to the wrong desk.
 *
 * THE QUIETEST OF THEM. `__()` RETURNS THE KEY when a line is missing, so a queue with no entry in
 * `resources/lang/ar/support_team.php` renders the literal `support_team.kind.order` on the team
 * screen, in the merchant's own language, with no error and no log line — on the screen where they
 * decide what work a colleague sees tomorrow morning.
 *
 * THE ONE WITH TEETH IS THE PRECEDENCE. `forTicket()` tests `order_id` BEFORE `customer_id`, which
 * is the decision that a shopper's ticket ABOUT an order belongs with the orders desk rather than
 * with account questions. Reversing them routes every identified shopper's refund request to the
 * wrong team and NOTHING ABOUT THE ROW LOOKS WRONG — the rule reads two columns and both are
 * populated. So the precedence is asserted on a ticket carrying both, which is the only fixture
 * that can tell the two orderings apart.
 */
final class SupportSubjectKindVocabularyTest extends TestCase
{
    /* ---------------------------------------------------------------------------------------- */
    /*  THE SET                                                                                  */
    /* ---------------------------------------------------------------------------------------- */

    /**
     * THE FALLBACK IS ROUTABLE AND IS NOT A SUBJECT KIND.
     *
     * Both halves, because they fail in opposite directions. If `*` were in `ALL` it would appear
     * as a fourth queue in the screen's explanatory list and in `forTicket()`'s possible answers —
     * a merchant would read "anything not claimed above" as a kind of ticket. If it were NOT in
     * `ROUTABLE`, the routing table could never carry it and a merchant could never set a default
     * team at all, which is the whole fallback mechanism gone silently.
     */
    #[Test]
    public function test_the_fallback_is_routable_but_is_not_a_subject_kind(): void
    {
        $this->assertFalse(SupportSubjectKinds::exists(SupportSubjectKinds::FALLBACK));
        $this->assertTrue(SupportSubjectKinds::isRoutable(SupportSubjectKinds::FALLBACK));

        $this->assertNotContains(SupportSubjectKinds::FALLBACK, SupportSubjectKinds::ALL,
            'the fallback key is in the subject-kind list, so the screen offers it as a kind of '
            . 'ticket and `forTicket()` could return it.');

        /* AND THE SETS DIFFER BY EXACTLY THAT ONE. Without this, a `ROUTABLE` that had quietly lost
           a real kind would also satisfy the assertions above. */
        $this->assertSame(
            [SupportSubjectKinds::FALLBACK],
            array_values(array_diff(SupportSubjectKinds::ROUTABLE, SupportSubjectKinds::ALL)),
            'the routable set and the kind set differ by something other than the fallback.'
        );

        $this->assertSame([], array_values(array_diff(SupportSubjectKinds::ALL, SupportSubjectKinds::ROUTABLE)),
            'a real subject kind cannot be routed, so a merchant can never claim that queue.');
    }

    /** Every kind is unique, and nothing is a stray. */
    #[Test]
    public function test_every_kind_is_unique(): void
    {
        $this->assertSame(
            SupportSubjectKinds::ROUTABLE,
            array_values(array_unique(SupportSubjectKinds::ROUTABLE)),
            'a routable key is listed twice, so the screen would render a duplicate checkbox.'
        );

        $this->assertSame(3, count(SupportSubjectKinds::ALL),
            'there are no longer three subject kinds. That is allowed, but the migration, the lang '
            . 'files in BOTH locales and the screen\'s explanatory list all move with it — and '
            . '`SupportSubjectKinds`\' own header argues why three is what the columns can express.');
    }

    /* ---------------------------------------------------------------------------------------- */
    /*  THE RULE                                                                                 */
    /* ---------------------------------------------------------------------------------------- */

    /**
     * THE PRECEDENCE: AN ORDER TICKET FROM AN IDENTIFIED SHOPPER IS AN ORDER TICKET.
     *
     * The fixture carries BOTH columns, which is the only shape that can tell the two orderings
     * apart — see this class's docblock.
     */
    #[Test]
    public function test_an_order_ticket_raised_by_a_shopper_routes_to_the_orders_queue(): void
    {
        $this->assertSame(
            SupportSubjectKinds::ORDER,
            SupportSubjectKinds::forTicket((object) ['order_id' => 'ORD-4120', 'customer_id' => 77]),
            'a shopper asking about an order was routed to the shopper queue, so a refund request '
            . 'lands with whoever answers password questions.'
        );
    }

    #[Test]
    public function test_a_shopper_ticket_with_no_order_routes_to_the_shopper_queue(): void
    {
        $this->assertSame(
            SupportSubjectKinds::SHOPPER,
            SupportSubjectKinds::forTicket((object) ['order_id' => null, 'customer_id' => 77])
        );
    }

    #[Test]
    public function test_a_ticket_with_neither_routes_to_general(): void
    {
        $this->assertSame(
            SupportSubjectKinds::GENERAL,
            SupportSubjectKinds::forTicket((object) ['order_id' => null, 'customer_id' => null])
        );

        /* A ROW WITH NEITHER PROPERTY AT ALL, and a null row. Both reach this method: a partially
           hydrated row from a projection, and the "no ticket" path a caller takes when a lookup
           found nothing. Neither may raise, because the caller is a screen. */
        $this->assertSame(SupportSubjectKinds::GENERAL, SupportSubjectKinds::forTicket((object) []));
        $this->assertSame(SupportSubjectKinds::GENERAL, SupportSubjectKinds::forTicket(null));
    }

    /**
     * AN EMPTY-STRING `order_id` NAMES NO ORDER.
     *
     * `support_tickets.order_id` is `$table->string('order_id')->nullable()`, so a legacy row can
     * carry `''` or `' '` — and `!== null` would read those as the orders queue. That would route
     * the OLDEST tickets in every real install to the orders desk, which is the population a
     * merchant is most likely to be triaging when they first build a team.
     */
    #[Test]
    public function test_a_blank_order_reference_is_not_an_order_ticket(): void
    {
        foreach (['', ' ', "\t", '   '] as $blank) {
            $this->assertSame(
                SupportSubjectKinds::GENERAL,
                SupportSubjectKinds::forTicket((object) ['order_id' => $blank, 'customer_id' => null]),
                'an `order_id` of '.var_export($blank, true).' was read as naming an order.'
            );
        }

        /* AND A REAL REFERENCE STILL IS ONE — without this, a `trim()` that ate everything would
           pass the four cases above. */
        $this->assertSame(
            SupportSubjectKinds::ORDER,
            SupportSubjectKinds::forTicket((object) ['order_id' => ' ORD-1 ', 'customer_id' => null])
        );
    }

    /** A zero or negative `customer_id` identifies nobody. */
    #[Test]
    public function test_a_zero_customer_id_is_not_a_shopper(): void
    {
        foreach ([0, '0', -1] as $nobody) {
            $this->assertSame(
                SupportSubjectKinds::GENERAL,
                SupportSubjectKinds::forTicket((object) ['order_id' => null, 'customer_id' => $nobody]),
                'a `customer_id` of '.var_export($nobody, true).' was read as a shopper.'
            );
        }
    }

    /* ---------------------------------------------------------------------------------------- */
    /*  THE WORDS                                                                                */
    /* ---------------------------------------------------------------------------------------- */

    /**
     * EVERY ROUTABLE KEY HAS A REAL NAME AND A REAL DESCRIPTION IN BOTH LOCALES.
     *
     * Resolved through `__()` with an explicit locale, which is the only check that sees Laravel's
     * dot-splitting: `support_team.kind.order` reads `['kind']['order']` out of the file, so a flat
     * `'kind.order' => '…'` entry is present in the file, absent to the translator, and invisible
     * to any test that reads the array instead of resolving the key.
     */
    #[Test]
    public function test_every_queue_reads_in_both_languages(): void
    {
        foreach (['en', 'ar'] as $locale) {
            foreach (SupportSubjectKinds::ROUTABLE as $kind) {
                foreach ([
                    'name' => SupportSubjectKinds::labelKey($kind),
                    'description' => SupportSubjectKinds::descriptionKey($kind),
                ] as $what => $key) {
                    $text = __($key, [], $locale);

                    $this->assertIsString($text,
                        $locale.' '.$what.' for '.$kind.' resolved to an array, so the key names a '
                        . 'group rather than a line.');

                    $this->assertNotSame($key, $text,
                        'the '.$locale.' '.$what.' for the '.$kind.' queue is MISSING, so the team '
                        . 'screen renders the literal `'.$key.'` at HTTP 200 with no error. Add it '
                        . 'to `resources/lang/'.$locale.'/support_team.php`.');

                    $this->assertNotSame('', trim($text),
                        'the '.$locale.' '.$what.' for '.$kind.' is blank.');
                }
            }
        }
    }

    /**
     * THE TWO CATALOGUES CARRY EXACTLY THE SAME KEYS.
     *
     * The case above catches a missing line in either file; this one catches the opposite — a line
     * in one file and not the other once a kind is RENAMED, which leaves orphaned Arabic text that
     * reads as coverage.
     */
    #[Test]
    public function test_the_two_queue_catalogues_carry_the_same_keys(): void
    {
        $flatten = function (array $tree, string $prefix = '') use (&$flatten): array {
            $flat = [];

            foreach ($tree as $key => $value) {
                $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;

                if (is_array($value)) {
                    $flat = array_merge($flat, $flatten($value, $path));

                    continue;
                }

                $flat[] = $path;
            }

            sort($flat);

            return $flat;
        };

        $en = $flatten(require base_path('resources/lang/en/support_team.php'));
        $ar = $flatten(require base_path('resources/lang/ar/support_team.php'));

        $this->assertNotSame([], $en, 'the English queue catalogue is empty.');

        $this->assertSame($en, $ar,
            "`resources/lang/en/support_team.php` and `resources/lang/ar/support_team.php` do not "
            . "carry the same keys:\n  only in en: " . implode(', ', array_diff($en, $ar))
            . "\n  only in ar: " . implode(', ', array_diff($ar, $en)));
    }

    /** The fallback's keys are NOT inside the `kind.` group, which is what makes them findable. */
    #[Test]
    public function test_the_fallback_keys_sit_outside_the_kind_group(): void
    {
        $this->assertSame('support_team.kind_fallback', SupportSubjectKinds::labelKey(SupportSubjectKinds::FALLBACK));
        $this->assertSame('support_team.kind_fallback_description', SupportSubjectKinds::descriptionKey(SupportSubjectKinds::FALLBACK));

        /*
         * WHY THIS MATTERS AND IS NOT A STYLE ASSERTION: the fallback's machine name is `*`, and
         * `support_team.kind.*` would be read by Laravel as the item `*` inside the `kind` group —
         * a key no PHP array literal can carry readably, and one `Arr::get()` would resolve with a
         * wildcard's worth of ambiguity. The keys are deliberately flat for that reason.
         */
        $this->assertStringNotContainsString('*', SupportSubjectKinds::labelKey(SupportSubjectKinds::FALLBACK));
    }
}
