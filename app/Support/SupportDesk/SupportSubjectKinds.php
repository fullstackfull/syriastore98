<?php

namespace App\Support\SupportDesk;

/**
 * `SUPPORT-001` — THE SUBJECT KINDS A SUPPORT TEAM CAN BE ROUTED, AND WHY THERE ARE ONLY THREE.
 * =================================================================================================
 *
 * `SUPPORT-001`'s gap (a) names three things: *"support teams, assignees and SLA"*. The assignee
 * and SLA halves were built on 2026-12-05 (`support_ticket_assignments`), and that migration's
 * header states exactly why it stopped short of the first:
 *
 *     *"**A SUPPORT TEAM** is a grouping — a name, a membership, and a routing rule that decides
 *      which team a ticket lands in. None of that vocabulary has been ruled on, and a team table
 *      invented here would have to be migrated again once it is."*
 *
 * THE VOCABULARY IS NOW RULED ON, by this lane under its autonomous-decision authority, and the
 * decision is recorded here because this file IS the decision. The rule is one sentence: **a
 * routing rule may only read a column `support_tickets` already has.**
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY THAT RULE, AND WHY IT PRODUCES EXACTLY THREE KINDS
 * -------------------------------------------------------------------------------------------------
 *
 * `support_tickets` is, measured against its own migration and the two that alter it:
 * `id`, `ticket_id`, `order_id`, `customer_id`, `title`, `description`, `attachment`, `status`,
 * `store_id`, `created_by`, timestamps. **THERE IS NO CATEGORY, DEPARTMENT, TOPIC OR PRIORITY
 * COLUMN**, which is the first thing a "routing rule" reaches for, and the second thing it reaches
 * for — the ticket's text — is not a rule at all: a keyword list over `title` would route in a
 * language it was written for and silently stop routing in the other one, on a product whose whole
 * support desk is bilingual.
 *
 * So the kinds are derived from the two columns that carry a FACT rather than prose:
 *
 *   - `order`   — the ticket names an order (`order_id` is a non-empty string). This is the desk's
 *                 money-adjacent queue: a refund, a late delivery, a wrong item.
 *   - `shopper` — raised by a shopper (`customer_id` is not null) about no particular order. An
 *                 account, a password, a question before buying.
 *   - `general` — neither. Raised by the merchant's own staff, or by a shopper the desk cannot
 *                 identify, which is the oldest rows in every real install.
 *
 * `order` is tested FIRST and the order of the two tests is the decision, not an accident: a
 * shopper's ticket ABOUT an order belongs with the orders desk, not with account questions. A
 * reader reversing them would route every identified shopper's refund request to the wrong team,
 * and nothing about the row would look wrong — `SupportTeamRoutingTest` pins the precedence.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE FALLBACK IS A ROUTE KEY AND NOT A BOOLEAN, which is the one structural decision here
 * -------------------------------------------------------------------------------------------------
 *
 * A merchant's default team — the one that takes whatever no other team claimed — is stored as a
 * team holding the reserved route key {@see FALLBACK}, not as an `is_default` column.
 *
 * That is deliberate and it buys a GUARANTEE rather than a check. `support_team_routes` carries
 * `unique (owner_id, subject_kind)`, so "which team takes an order ticket" and "which team takes
 * everything else" are both questions the ENGINE can only answer once. An `is_default` boolean
 * would need a partial unique index, which is not portable, so the one-default rule would live in
 * a service — and the `support_ticket_assignments` header makes the argument this file is reusing:
 * two requests can both read "no default yet" and both write one, after which the desk shows
 * whichever row the engine returns first and the merchant has no way to tell there were two.
 *
 * `FALLBACK` is therefore NOT a subject kind: {@see ALL} excludes it, {@see forTicket()} never
 * returns it, and it is only ever a key in the routing table. Both halves are asserted, because a
 * fallback that leaked into the kind list would appear as a tickable option on the screen and a
 * merchant would be choosing "route the default to this team" twice in two different ways.
 */
final class SupportSubjectKinds
{
    /** A ticket that names an order. Tested first — see this class's docblock. */
    public const ORDER = 'order';

    /** A ticket raised by an identified shopper, about no particular order. */
    public const SHOPPER = 'shopper';

    /** Everything else: the merchant's own staff, or a shopper the row cannot identify. */
    public const GENERAL = 'general';

    /**
     * THE RESERVED ROUTE KEY FOR A MERCHANT'S DEFAULT TEAM. Not a subject kind: absent from
     * {@see ALL}, never returned by {@see forTicket()}, and a team may hold it alongside real
     * kinds. The asterisk cannot collide with a kind because {@see ALL} is a closed list of
     * lowercase words and nothing reads a kind from request input without checking it against
     * {@see exists()}.
     */
    public const FALLBACK = '*';

    /**
     * Every subject kind, in the order a merchant reads them: the money-adjacent queue, then the
     * shopper queue, then the remainder.
     *
     * @var list<string>
     */
    public const ALL = [
        self::ORDER,
        self::SHOPPER,
        self::GENERAL,
    ];

    /** Every key the routing table accepts: the kinds, plus the fallback. */
    public const ROUTABLE = [
        self::ORDER,
        self::SHOPPER,
        self::GENERAL,
        self::FALLBACK,
    ];

    /** @return bool whether this is a real subject kind (the fallback is NOT one) */
    public static function exists(string $kind): bool
    {
        return in_array($kind, self::ALL, true);
    }

    /** @return bool whether the routing table may carry this key */
    public static function isRoutable(string $kind): bool
    {
        return in_array($kind, self::ROUTABLE, true);
    }

    /**
     * THE RULE ITSELF. Reads two columns of the row it is handed and nothing else.
     *
     * Takes the ROW rather than an id, deliberately: a lookup here would need a tenant predicate
     * it has no principal to build one from, and `SupportTicket` is in `config/tenancy.php`'s
     * `scoped_models` (CLAUDE.md's table), so a `find()` inside this method would answer against
     * whichever tenant happened to be resolved. The caller already holds a ticket it confined.
     *
     * `trim()` on `order_id` because it is a nullable STRING: a legacy row carrying `''` or `' '`
     * names no order, and `!== null` would read it as the orders queue. Measured on the column's
     * own migration — `$table->string('order_id')->nullable()`.
     */
    public static function forTicket(?object $ticket): string
    {
        if ($ticket === null) {
            return self::GENERAL;
        }

        $order = $ticket->order_id ?? null;

        if (is_string($order) || is_int($order)) {
            if (trim((string) $order) !== '') {
                return self::ORDER;
            }
        }

        $customer = $ticket->customer_id ?? null;

        if ($customer !== null && (int) $customer > 0) {
            return self::SHOPPER;
        }

        return self::GENERAL;
    }

    /** The translation key for a kind's name. `support_team.kind.<kind>`. */
    public static function labelKey(string $kind): string
    {
        return $kind === self::FALLBACK
            ? 'support_team.kind_fallback'
            : 'support_team.kind.'.$kind;
    }

    /** The translation key for the sentence that says which tickets a kind covers. */
    public static function descriptionKey(string $kind): string
    {
        return $kind === self::FALLBACK
            ? 'support_team.kind_fallback_description'
            : 'support_team.kind_description.'.$kind;
    }
}
