<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `SUPPORT-001` — SUPPORT TEAMS: THE LAST THIRD OF GAP (a).
 * =================================================================================================
 *
 * `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s `SUPPORT-001` row, measured per limb:
 *
 *     *"**Tickets**: two desks exist and **neither carries a team, an assignee or an SLA column**
 *      […]. *Teams* and *SLA*: absent."*
 *
 * The assignee and SLA halves landed on 2026-12-05 (`support_ticket_assignments`). That migration
 * stopped short of teams and said exactly why: *"A SUPPORT TEAM is a grouping — a name, a
 * membership, and a routing rule that decides which team a ticket lands in. None of that vocabulary
 * has been ruled on."* It is ruled on now, in
 * {@see \App\Support\SupportDesk\SupportSubjectKinds}, which carries the decision and the
 * reasoning; this migration carries the three tables it implies.
 *
 * **VIDEOS AND THE KNOWLEDGE BASE ARE STILL NOT HERE**, and that boundary is still the owner's.
 * Gap (c) records that they *"overlap Phase 03's separately scoped bilingual Documentation
 * Center, so ask which phase owns them before building either"*, and building either here would
 * answer an owner question by a side effect. Unchanged by this slice.
 *
 * **PRODUCTION EXECUTION IS NOT AUTHORISED AND HAS NOT HAPPENED.** CLAUDE.md §2 lists persistent
 * migrations among the owner escalations. Run against SQLite `:memory:` and against nothing else,
 * which is the standing position of every migration this branch adds.
 *
 * -------------------------------------------------------------------------------------------------
 *  THREE TABLES, AND THE THIRD IS THE ONE THAT CARRIES THE GUARANTEE
 * -------------------------------------------------------------------------------------------------
 *
 * `support_teams`         — the grouping: an owner and a name.
 * `support_team_members`  — the membership: a team and a panel user.
 * `support_team_routes`   — the routing rule: an owner, a subject kind, and the team that takes it.
 *
 * THE ROUTING RULE IS A TABLE RATHER THAN A COLUMN ON THE TEAM, and that is the one structural
 * decision worth reading. A `subject_kinds` JSON column on `support_teams` would store the same
 * facts and could not be uniquely indexed, so *"which team takes an order ticket"* would be a
 * question with two answers whenever two requests claimed the same kind — the exact argument
 * `support_ticket_assignments`' header makes for its own unique key, and the reason the INDEX and
 * not the service is the control:
 *
 *     `support_team_routes_owner_kind_unique (owner_id, subject_kind)`
 *
 * With it, routing is a single-row lookup that cannot be ambiguous, and the merchant's DEFAULT team
 * is simply the holder of the reserved key `*` — so "at most one default per merchant" is the same
 * guarantee rather than a second mechanism needing a partial index MySQL and SQLite spell
 * differently.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE TENANT KEY IS `owner_id`, THE TENANT ROOT, AND **NOT** `store_id`
 * -------------------------------------------------------------------------------------------------
 *
 * This is the decision most likely to look wrong to a reader who knows CLAUDE.md's `store_id`
 * discriminator, so it is argued rather than asserted. **`support_tickets.store_id` IS NULLABLE AND
 * NULL-STORE ROWS DEMONSTRABLY EXIST** — `AccountProfileController::ownedTicket()` reads
 * `->orWhereNull('store_id')`, and `support_tickets`' own unique-index migration records the same
 * fact in detail. A team keyed on `store_id` would therefore be **unreachable for exactly the
 * oldest tickets**, which is the population a merchant most wants triaged.
 *
 * `owner_id` is `users.id` of the tenant ROOT — the type-`admin` row
 * `SupportTicketController::actingTenantRoot()` resolves. That is the same key the assignee list is
 * already derived from, so a team can only hold people the desk would already let a merchant
 * assign, and the two cannot disagree. It is also the P1-SEC-67b-safe reading: that helper requires
 * the root to be a type-`admin` row, because every merchant carries `created_by = 1` and without
 * that condition a merchant who demoted their own `type` would resolve the OPERATOR as their root.
 *
 * **A MERCHANT'S TEAM IS THEREFORE NOT A TENANT-SCOPED MODEL AND MUST NEVER BE READ WITHOUT AN
 * `owner_id` PREDICATE.** There is no `StoreScope` to lean on here — and leaning on one would be
 * wrong anyway: `null_tenant => 'open'` means the scope adds NO predicate when no tenant resolves,
 * so a handler trusting it is unprotected for exactly the principals that do not resolve one.
 * {@see \App\Services\SupportTeams} takes `$ownerId` as the first argument of every method for that
 * reason, and `SupportTeamRoutingTest` drives a two-tenant fixture through every door.
 *
 * -------------------------------------------------------------------------------------------------
 *  NO FOREIGN KEYS, for `support_ticket_assignments`' and `operator_action_approvals`' reason
 * -------------------------------------------------------------------------------------------------
 *
 * `owner_id`, `user_id` and `support_team_id` carry no FK. A cascade from `users` would silently
 * delete a team's membership when a colleague leaves, which is a change to who has work rather than
 * a tidy-up, and a restrict would block a deletion the product already offers. `SupportTeams`
 * filters members against the live assignable set on READ, so a departed colleague's row stops
 * being offered without anything having to delete it. **`support_team_id` is the one place a
 * dangling row would be visible** — deleting a team therefore deletes its members and its routes in
 * the same transaction, in the service, and `SupportTeamRoutingTest` asserts the absence of both
 * afterwards rather than trusting the call order.
 */
return new class extends Migration
{
    private const TEAMS = 'support_teams';

    private const MEMBERS = 'support_team_members';

    private const ROUTES = 'support_team_routes';

    public function up(): void
    {
        /*
         * ADDITIVE AND PER-TABLE. Each `hasTable()` is checked on its own rather than one guard for
         * all three: MySQL DDL is not transactional, so an interrupted `migrate` can leave the
         * first table created and the other two absent — and a single guard keyed on the first
         * would then report this migration as Ran with two tables missing, which is
         * `GateFSchemaGuard`'s opening paragraph and `ThemeSchemaGuard`'s measured defect on
         * MariaDB 10.11.14.
         *
         * NO `assertCompatible()` HELPER, and the difference from `support_ticket_assignments` is
         * worth one sentence: that table's guarantee is a unique key whose ABSENCE is invisible and
         * dangerous (one ticket, two assignees), so it needed a measured-DDL guard. Here the
         * dangerous absence is the same shape, so it is checked directly below — a 120-line DDL
         * fixture for three tables nothing has ever deployed would be a second copy of the schema
         * with nothing to reconcile it against.
         */
        if (! Schema::hasTable(self::TEAMS)) {
            Schema::create(self::TEAMS, function (Blueprint $table) {
                $table->id();

                /** `users.id` of the tenant ROOT — see this migration's header, not `store_id`. */
                $table->unsignedBigInteger('owner_id');

                /** The merchant's own words. 120 is the form's `max`, so the column cannot truncate. */
                $table->string('name', 120);

                /** Who created it. Nullable: nothing gates on it; the trail is `AuditLog`. */
                $table->unsignedBigInteger('created_by')->nullable();

                $table->timestamps();

                /*
                 * ONE NAME PER MERCHANT. Two teams called "Orders" are indistinguishable on every
                 * screen that shows a team by name, which is all of them — so this is a usability
                 * guarantee as much as a data one. Scoped to the owner, so two merchants may both
                 * have an "Orders" team.
                 */
                $table->unique(['owner_id', 'name'], 'support_teams_owner_name_unique');
                $table->index('owner_id', 'support_teams_owner_index');
            });
        }

        if (! Schema::hasTable(self::MEMBERS)) {
            Schema::create(self::MEMBERS, function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('support_team_id');

                /** `users.id` of a panel user. Checked against the assignable set before writing. */
                $table->unsignedBigInteger('user_id');

                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();

                /*
                 * A PERSON IS IN A TEAM ONCE. Without this, "add" twice puts a colleague in the
                 * member list twice and removing them once leaves them there — a state the screen
                 * can render and the merchant cannot fix.
                 */
                $table->unique(['support_team_id', 'user_id'], 'support_team_members_unique');
                $table->index('user_id', 'support_team_members_user_index');
            });
        }

        if (! Schema::hasTable(self::ROUTES)) {
            Schema::create(self::ROUTES, function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('owner_id');

                /*
                 * A key of `SupportSubjectKinds::ROUTABLE` — `order`, `shopper`, `general`, or the
                 * reserved `*` for the merchant's default team. A STRING rather than an enum: SQLite
                 * has no enum type, so an enum column here would be a `varchar` in the test engine
                 * and a real enum in production, which is the type-affinity divergence CLAUDE.md
                 * records hiding P01-SEC-13. The closed list lives in PHP, where both engines read
                 * the same one.
                 */
                $table->string('subject_kind', 16);

                $table->unsignedBigInteger('support_team_id');
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();

                /*
                 * THE GUARANTEE THIS WHOLE TABLE EXISTS FOR. One team per kind per merchant, so
                 * routing is a single-row answer the engine cannot make ambiguous, and the default
                 * team — the holder of `*` — is unique by the same key rather than by a partial
                 * index. See the header.
                 */
                $table->unique(['owner_id', 'subject_kind'], 'support_team_routes_owner_kind_unique');
                $table->index('support_team_id', 'support_team_routes_team_index');
            });
        }

        /*
         * THE DANGEROUS ABSENCE, CHECKED RATHER THAN ASSUMED. If an interrupted `migrate` created
         * `support_team_routes` and lost its unique key, routing would silently become
         * "whichever row the engine returns first" and nothing would ever say so. `hasTable()`
         * cannot see that, which is why this runs on every invocation including the early-return
         * path above.
         */
        $this->assertRoutingIsUnambiguous();
    }

    /**
     * Fail loudly, naming the key, if the routing table exists without its unique index.
     *
     * Reads the engine's own index list rather than trusting the `Schema::create()` above, because
     * the whole point is the case where that create did not finish. SQLite and MySQL answer
     * different catalogues, so both are asked through Laravel's own abstraction.
     */
    private function assertRoutingIsUnambiguous(): void
    {
        if (! Schema::hasTable(self::ROUTES)) {
            return;
        }

        $names = array_map(
            static fn (array $index): string => (string) ($index['name'] ?? ''),
            Schema::getIndexes(self::ROUTES)
        );

        if (! in_array('support_team_routes_owner_kind_unique', $names, true)) {
            throw new RuntimeException(
                'support_team_routes exists without support_team_routes_owner_kind_unique. Ticket '
                . 'routing would have more than one answer per subject kind and nothing would '
                . 'report it. Add the unique index by hand before using the support team screen; '
                . 'this migration will not create a table it did not create.'
            );
        }
    }

    public function down(): void
    {
        /*
         * A DOCUMENTED NO-OP, this repository's convention for a table holding a record nothing
         * else reconstructs — and the convention exists because two GATE F drafts had a `down()`
         * that dropped a column BECAUSE it existed, and a rollback against a copy of production
         * destroyed all 45 `products.cost_price` values.
         *
         * THESE THREE TABLES ARE THE SAME CASE. Dropping them destroys every team a merchant
         * built, who is in it, and which queue it takes — and nothing derives any of that:
         * `support_tickets` has no team column, which is the whole of `SUPPORT-001`'s gap (a). It
         * would also re-close the gate, so `SupportTeams::available()` would answer false and the
         * desk would report the capability as not installed while the merchant's teams were simply
         * gone.
         *
         * A `count() === 0` guard is better than an unconditional drop and still wrong in the
         * direction that matters: it makes the same command a no-op on one install and a data loss
         * on the next. Drop these by hand, on purpose, with a backup, or not at all.
         */
    }
};
