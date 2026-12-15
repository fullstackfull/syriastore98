<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P02-G5 / OWNER RULING `J53` — ONE EMPLOYEE'S WORKSPACE LAYOUT, WHEREVER THEY SIGN IN.
 * =================================================================================================
 *
 * > `J53` — Authorize development/test implementation of account-scoped workspace preferences that
 * > follow the employee across devices. Preserve independent staff identities and existing
 * > responsive behaviour.
 *
 * AUTHORISATION AND ITS LIMIT, and the limit is the important half. `J53` authorises
 * *"development/test implementation"* only, on the footing the decision package asked for: *"a small
 * `merchant_workspace_preferences` table on the same footing as your 2026-10-27
 * `merchant_favourite_pages` decision (isolated dev and test only, no production migration)"*. So
 * this migration is authorised for **ISOLATED DEVELOPMENT AND TEST ENVIRONMENTS ONLY**. It has NOT
 * been run against production, and running it there needs a separate owner decision — it is not
 * implied by the authorisation that allowed it to be written.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT WAS ALREADY FIXED, AND WHAT THIS ADDS. `P02-G5` has two halves with different answers.
 *
 *   (a) **TWO EMPLOYEES SHARING A TERMINAL SHARED THE RAIL STATE.** `localStorage` is a
 *       browser-global slot, so whoever collapsed the rail decided it for the next person to sign
 *       in at that machine. Already fixed, in the session, keyed by employee and store.
 *   (b) **THE PREFERENCE DID NOT FOLLOW AN EMPLOYEE TO ANOTHER DEVICE.** That is what `J53`
 *       authorises and what this table is for. `App\Services\WorkspacePreferences` escalated it
 *       rather than guessing, because the only owner decision in the area covered favourites.
 *
 * THE ARGUMENT FOR LEAVING IT DEVICE-LOCAL WAS REFUTED BY MEASUREMENT, AND THAT IS WHY `J53` COULD
 * BE ASKED AS A PRODUCT QUESTION RATHER THAN A DESIGN ONE. `layouts/app.blade.php` argued that *"a
 * merchant who collapses the rail on a laptop has said nothing about their phone"*. Measured in the
 * shipped stylesheets: of **38** `.minimenu` rules, the only ones inside a `@media` block are three
 * at `max-width: 1024px` that **neutralise** the collapsed layout, plus one at `min-width: 1024px`.
 * Below 1024px the class changes nothing a merchant can see — the sidebar is off-canvas there
 * anyway — so the phone that argument protected is unaffected either way. `J53`'s second sentence,
 * *"Preserve … existing responsive behaviour"*, is satisfied by changing no stylesheet at all:
 * nothing in this change touches a `@media` rule or a `.minimenu` rule.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A NEW TABLE, AND WHY NOT THE ONE THAT LOOKS CLOSEST.
 *
 * `merchant_favourite_pages` is the obvious candidate and the decision package names it as the
 * shortcut that is **deliberately not offered**: *"Its `page` column holds a navigation NAME and is
 * 64 characters wide in order to make that structural, so storing a layout flag there would corrupt
 * the column's meaning."* That is this schema's own argument back at it — the width is a structural
 * statement about what the column holds — and overloading it would make
 * `App\Services\FavouritePages`' refusal rule (a value must be a page in the gated navigation) have
 * to carry an exception for a value that is not a page at all.
 *
 * The rest were measured by the favourites migration against the restored dev schema and the
 * findings still hold: `settings` collapses two employees of one merchant onto one row because
 * `SettingOwnership` rewrites `created_by` to the owning admin; `users` has no preferences column;
 * and every table carrying both `user_id` and `store_id` is domain-specific.
 *
 * -------------------------------------------------------------------------------------------------
 * `(user_id, store_id, name)` IS UNIQUE, AND EACH OF THE THREE EARNS ITS PLACE.
 *
 * **`user_id` IS `J53`'s "preserve independent staff identities"** expressed as a column. It is the
 * SIGNED-IN EMPLOYEE's own id and never `creatorId()` — which for a staff member resolves to the
 * owning admin and is exactly how `settings` comes to collapse two employees onto one row. Two
 * employees of one merchant have two rows here, by construction.
 *
 * **`store_id`** because the master prompt says *"scoped correctly by user and store where
 * appropriate"* and one session can switch store: a merchant who collapses one workspace has said
 * nothing about another, and a single flat key would make a store switch inherit the previous
 * workspace's layout.
 *
 * **`name`** because this is a key/value store for a small closed vocabulary rather than a column
 * per preference. A column per preference means a migration per preference, and this table is
 * authorised for dev and test only — so the next preference would need its own owner decision just
 * to add a boolean. 32 characters: `WorkspacePreferences::VOCABULARY`'s longest key is `rail`.
 *
 * `value` IS 32 CHARACTERS AND IS VALIDATED IN PHP, NOT BY THE COLUMN. The vocabulary's longest
 * value is `expanded`. Production runs non-strict `sql_mode`, where an over-long value is TRUNCATED
 * rather than refused, so the column is not the guard: `WorkspacePreferences` refuses any name or
 * value outside `VOCABULARY` on the way IN **and** on the way OUT, so a stale key from an earlier
 * vocabulary cannot survive a deployment that narrowed it.
 *
 * NO FOREIGN KEY TO `users` OR `stores`, deliberately, and this is `merchant_favourite_pages`'
 * reasoning verbatim: both are written by vendored WorkDo code paths this change does not control,
 * and a cascade added here would make a user deletion in a module's own flow behave differently
 * than it does today. These rows are presentation preferences — an orphan is harmless, is never
 * read back (every query carries the authenticated employee's own id), and nothing joins on them.
 *
 * NOT IN `config/tenancy.php`'s `scoped_models`, on purpose. `null_tenant => 'open'` means the
 * global scope adds **no predicate at all** when no tenant resolves, so a reader relying on it would
 * be unprotected for any principal that does not resolve one. Every query in
 * `WorkspacePreferences` carries its own `where('store_id', …)` **and** its own
 * `where('user_id', …)`, which is CLAUDE.md's rule: never let the scope be your only tenant check.
 *
 * NO MODEL CLASS, ON THE MERITS, WITH THE CENSUS AS A SECOND REASON — the same call
 * `App\Support\Help\MerchantAnnouncements` made and recorded. On the merits: there is no Eloquent
 * surface to want. No relationship, no route-model binding, no model event, no cast beyond two
 * strings, and ONE class is the only door — which removes the raw-write/Eloquent-read divergence
 * CLAUDE.md records as three measured false readings, because there is no model layer to serve a
 * pre-write row. The second reason, stated rather than hidden:
 * `tests/Unit/Tenancy/ClaudeMdCachableModelClaimTest` re-measures `app/Models/`'s file count and
 * `Cachable` exception list against CLAUDE.md's prose on every run, so a file added there needs an
 * edit to that paragraph in the same change. CLAUDE.md names both acceptable responses and this is
 * the second of them; the two it forbids — making a new model `Cachable` to stay off the exception
 * list, or hiding it in a subdirectory — are not what this is.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('merchant_workspace_preferences')) {
            return;
        }

        Schema::create('merchant_workspace_preferences', function (Blueprint $table) {
            $table->id();

            /* The SIGNED-IN EMPLOYEE's own id, never `creatorId()`. This column is `J53`'s
               "preserve independent staff identities". See the class docblock. */
            $table->unsignedBigInteger('user_id');

            /* The tenant. Not a `scoped_models` entry -- see the class docblock. */
            $table->unsignedBigInteger('store_id');

            /* A key from `WorkspacePreferences::VOCABULARY`, whose longest is `rail`. */
            $table->string('name', 32);

            /* A value from that key's own list, whose longest is `expanded`. Validated in PHP on
               the way in AND on the way out; the column is not the guard. */
            $table->string('value', 32);

            $table->timestamps();

            /*
             * ONE ROW PER EMPLOYEE, STORE AND PREFERENCE, ENFORCED BY THE ENGINE.
             *
             * The writer upserts, so without this a retried request or two tabs saving at once
             * would leave two rows and the reader would answer with whichever the engine returned
             * first -- a preference that flickers between two values and is then blamed on the
             * browser. The unique index is also the index the read uses: the lookup is exactly
             * `(user_id, store_id, name)`, so no second index is needed and none is added.
             */
            $table->unique(['user_id', 'store_id', 'name'], 'mwp_identity_unique');
        });
    }

    /**
     * A DOCUMENTED NO-OP, the posture every migration in this family takes.
     *
     * Dropping this loses every employee's workspace layout — which is not data anybody can
     * reconstruct, and which fails in the quiet direction: the rail simply reverts and nobody
     * reports it as a fault. CLAUDE.md records two drafts that dropped a column *because* it
     * existed and a rollback that destroyed 45 `cost_price` values. Removing this table is a
     * deliberate operator action, not a rollback.
     *
     * AND NOTHING BREAKS WHILE IT IS ABSENT, which is what makes the no-op safe rather than
     * convenient: `WorkspacePreferences` falls back to the session when the table is missing, so a
     * database without it behaves exactly as the product did before `J53`.
     */
    public function down(): void
    {
        // Intentionally empty. See the method docblock.
    }
};
