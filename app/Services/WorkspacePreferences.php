<?php

namespace App\Services;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * P02-G5 — one employee's workspace UI choices, scoped to the employee and the store.
 * =================================================================================================
 *
 * WHAT THIS CLOSES, AND WHAT IT DELIBERATELY DOES NOT. `P02-G5`'s complaint has two halves and they
 * have different answers:
 *
 *   (a) **TWO EMPLOYEES SHARING A TERMINAL SHARED THE RAIL STATE.** `localStorage` is a
 *       browser-global slot, so whoever collapsed the rail decided it for the next person to sign
 *       in at the same machine. That is a real defect and it is what this class fixes.
 *   (b) **THE PREFERENCE DOES NOT FOLLOW AN EMPLOYEE TO ANOTHER DEVICE.** That one is NOT fixed
 *       here, because fixing it needs a durable per-employee store and the only owner decision in
 *       this area (2026-10-27, quoted in `merchant_favourite_pages`'s migration) authorises a small
 *       migration *for favourites* in isolated dev and test environments. Extending it to a second
 *       table is the owner's call, not engineering's. Escalated with the measurement below.
 *
 * **(b) WAS ANSWERED ON 2026-12-02 AND IS NOW BUILT. The paragraph above is kept unedited because
 * it was right to escalate rather than guess, and a reader should see the ruling arrive.**
 *
 * > `J53` — Authorize development/test implementation of account-scoped workspace preferences that
 * > follow the employee across devices. Preserve independent staff identities and existing
 * > responsive behaviour.
 *
 * `merchant_workspace_preferences` is that store, authorised on the footing the decision package
 * asked for: isolated dev and test only, **no production migration**. Its own docblock carries the
 * schema reasoning, including why `merchant_favourite_pages` is deliberately NOT reused — its
 * `page` column holds a navigation NAME and is 64 characters wide to make that structural.
 *
 * THE THREE CLAUSES OF THE RULING MAP ONTO THREE THINGS IN THIS FILE:
 *
 *   - *"follow the employee across devices"* -> `get()` falls back to the table when the session
 *     holds nothing, and `set()` writes both.
 *   - *"preserve independent staff identities"* -> the row is keyed on `userId()`, the SIGNED-IN
 *     employee, never `creatorId()`. That is the same key the session already used, and it is what
 *     stops this table doing what `settings` does: `SettingOwnership` rewrites `created_by` to
 *     `creatorId()`, which for a staff member is the OWNING ADMIN, so two employees of one merchant
 *     collapse onto one row there. Asserted in both directions.
 *   - *"preserve existing responsive behaviour"* -> **no stylesheet is touched by this change at
 *     all**, so the 38 `.minimenu` rules and the three neutralising `max-width: 1024px` ones below
 *     are exactly as they were. A test re-counts them rather than trusting this sentence.
 *
 * WHY THE SESSION, WHICH IS THE SAME QUESTION `saved_views` ANSWERED THE OTHER WAY. That migration's
 * docblock rules the session out for a saved view because *"a saved view must outlive the working
 * day, which is the whole feature"*. For a collapsed rail the opposite is true: **dying at logout is
 * the correct behaviour**, because surviving logout is exactly what produced defect (a). The session
 * is already per-login and therefore per-employee, needs no table, no model and no migration, and a
 * value in it is never rendered into the DOM — which is the objection that ruled `localStorage` out
 * for anything per-employee (`P2-06-4`'s disclosure argument, quoted in the same docblock).
 *
 * AND IT IS KEYED BY THE EMPLOYEE **AND** THE STORE, because the master prompt says *"scoped
 * correctly by user and store where appropriate"* and both halves earn their place. One session can
 * switch store, so the rail is read back per store and a merchant who collapses one workspace has
 * said nothing about another. The employee id is in the key as well, which looks redundant beside a
 * per-login session and is not: see `key()` for the measurement.
 *
 * THE PER-DEVICE JUSTIFICATION IN THE LAYOUT WAS REFUTED BY MEASUREMENT, which is why (b) is
 * escalated rather than closed as "device-local by design". `layouts/app.blade.php` argued
 * *"a merchant who collapses the rail on a laptop has said nothing about their phone"*. Measured in
 * the shipped stylesheets: of 38 `.minimenu` rules in `style.css` (37 dark, 38 RTL), the only ones
 * inside a `@media` block are three at `max-width: 1024px` that NEUTRALISE the collapsed layout
 * (`.minimenu .dash-container { margin-left: 0 }`, `.minimenu .dash-header { left: 0 }`,
 * `.minimenu .page-header { left: 0 }`) plus one at `min-width: 1024px`. So below 1024px the class
 * changes nothing a merchant can see — the sidebar is off-canvas there anyway — and the phone the
 * argument was protecting is not affected by the choice at all. The argument does not hold, so the
 * remaining question is a product one about durability, not a design one about devices.
 *
 * NO MODEL, ON THE MERITS AND NOT TO DODGE A RATCHET, AND THE SENTENCE THIS REPLACES PREDICTED THE
 * WRONG HALF. It read: *"This class stores nothing durable, so there is nothing for a model to map;
 * if and when (b) is authorised, the row it needs is a table on the `merchant_favourite_pages`
 * pattern and the census edit comes with it."* The table arrived; the MODEL did not, and the reason
 * is the merits rather than the ratchet.
 *
 * There is no Eloquent surface to want here: no relationship is traversed, no route-model binding
 * exists, no model event is needed, no cast beyond two short strings, and THIS CLASS IS THE ONLY
 * DOOR to the table — which removes the raw-write/Eloquent-read divergence CLAUDE.md records as
 * three measured false readings, because there is no model layer to serve a pre-write row.
 *
 * The census is the SECOND reason and is stated rather than hidden:
 * `tests/Unit/Tenancy/ClaudeMdCachableModelClaimTest` re-measures `app/Models/`'s file count and
 * `Cachable` exception list against CLAUDE.md's prose on every run, so a file added there needs an
 * edit to that paragraph in the same change. CLAUDE.md names both acceptable responses — ask the
 * integrator for the edit, or choose a `DB::table()` service on the merits AND record the census as
 * the second reason — and this is the second. `App\Support\Help\MerchantAnnouncements` made the
 * same call and recorded it the same way.
 */
class WorkspacePreferences
{
    /** `J53`'s durable store. Authorised for isolated development and test environments ONLY. */
    private const TABLE = 'merchant_workspace_preferences';

    /** Whether that table is present, memoised for this instance only — see `stored()`. */
    private ?bool $tablePresent = null;

    /** The collapsed navigation rail. */
    public const RAIL = 'rail';

    /** Every preference this class will store, and the values each one accepts. */
    public const VOCABULARY = [
        self::RAIL => ['collapsed', 'expanded'],
    ];

    /** No store resolved, so there is nothing to scope the preference to. */
    public const NO_STORE = 'no-store';

    /** The name or the value is not one this class knows. */
    public const REFUSED = 'refused';

    public const SAVED = 'saved';

    /**
     * THE SESSION KEY: THE EMPLOYEE, THE STORE, AND THE PREFERENCE — all three, never fewer.
     *
     * THE STORE, because a single flat key would make a store switch inherit the previous
     * workspace's rail, which is the same class of bug as (a) one level down.
     *
     * AND THE EMPLOYEE, WHICH IS BELT AND BRACES AND WAS ADDED AFTER MEASURING THE BRACE. A session
     * is already per-login, and this codebase's logout really does clear it —
     * `AuthenticatedSessionController::destroy()` calls `session()->invalidate()` and then
     * `regenerateToken()`, verified rather than assumed — so the shared terminal is closed by that
     * alone. But "closed by the logout handler" is a property of a DIFFERENT file: a future change
     * to `destroy()`, or any path that swaps the authenticated principal without clearing the
     * session, would silently reopen the very defect this class exists to close. With the id in the
     * key the property holds BY CONSTRUCTION, and the test that asserts it stops being a test of
     * the logout handler.
     */
    private function key(string $name, int $userId, int $storeId): string
    {
        return 'ss.workspace.' . $userId . '.' . $storeId . '.' . $name;
    }

    /**
     * THE SIGNED-IN EMPLOYEE, READ FROM THE `web` GUARD BY NAME AND TESTED FOR BEING A `User`.
     *
     * **BOTH HALVES OF THE KEY COME FROM THIS ONE ANSWER, WHICH IS A CORRECTION.** `userId()` read
     * `Auth::id()` and `storeId()` read `Auth::check()` plus a bare `getCurrentStore()` — all three
     * the DEFAULT guard, which `CustomAuth` sets from a token's TOKENABLE CLASS. `getCurrentStore()`
     * handed a `Customer` finds no `current_store` column, reads `type` as not `super admin`, and
     * answers `Store::where('created_by', $user->id)`; CLAUDE.md records exactly that confusion
     * storing a shopper's uploads in a folder no store's id is part of. So the identity this class
     * keys on was whoever the default guard happened to hold.
     *
     * **`getCurrentStore(Auth::id())` WOULD BE THE WRONG FIX, AND THE DIFFERENCE MATTERS:** that
     * passes the id of a principal that may not be a `User`, and the helper runs `User::find($id)`
     * on it — resolving ANOTHER PERSON who holds that number rather than nobody. Measured against
     * the unfixed code, with a shopper whose primary key is another employee's:
     * `WorkspacePreferenceFollowsTheEmployeeTest::test_the_preference_belongs_to_the_web_principal_and_not_the_default_guards`
     * read that employee's stored rail and the write overwrote their row.
     *
     * AND THE TWO HALVES MOVE TOGETHER BECAUSE `key()` IS `(employee, store, preference)`. Naming
     * the guard for the store alone would mix two principals in one key — an id from one and a
     * store from the other — which is a new inconsistency rather than an old one removed. On every
     * production path the default guard IS `web` (`CustomAuth`'s tokenable branch calls no
     * `shouldUse()`), so this changes nothing there; it stays correct when they differ.
     */
    private function employee(): ?\App\Models\User
    {
        $user = Auth::guard('web')->user();

        return $user instanceof \App\Models\User ? $user : null;
    }

    /** The signed-in employee's own id, never `creatorId()` — see the class note on `SavedView`. */
    private function userId(): ?int
    {
        $id = $this->employee()?->getKey();

        return empty($id) ? null : (int) $id;
    }

    /**
     * The store this employee is working in, or null.
     *
     * The id is PASSED, so `getCurrentStore()` reads no guard at all — it is `User::find($id)` and
     * then that user's own `current_store`. It is never taken from the request: `CLAUDE.md` records
     * a tenant predicate built from caller input as the cause of four separate defects.
     */
    private function storeId(): ?int
    {
        $employee = $this->employee();

        if ($employee === null) {
            return null;
        }

        /* One cached model lookup per panel render, for the reason
           `AnnouncementAudience::readerContext()` states beside the same call -- and TWO is the
           per-render total, because the merchant layout runs both this and that reader on every
           page. See the note there; neither docblock can state the sum alone. */
        $storeId = getCurrentStore($employee->getKey());

        return empty($storeId) ? null : (int) $storeId;
    }

    /**
     * The stored value for this employee, in this store, or null when there is none.
     *
     * Null is meaningful and is NOT the same as `'expanded'`: it means this employee has expressed
     * no preference in this session, which is what lets the device's own `localStorage` answer
     * instead. The layout depends on that distinction.
     */
    public function get(string $name): ?string
    {
        $storeId = $this->storeId();

        if ($storeId === null || ! array_key_exists($name, self::VOCABULARY)) {
            return null;
        }

        $userId = $this->userId();

        if ($userId === null) {
            return null;
        }

        $value = session()->get($this->key($name, $userId, $storeId));

        if (! in_array($value, self::VOCABULARY[$name], true)) {
            /*
             * `J53`. THE SESSION FIRST, THE TABLE SECOND, AND THE ORDER IS DELIBERATE.
             *
             * The session is written by every `set()`, so on the device the employee is using it is
             * never staler than the table; falling through to the table is what makes "another
             * device" work, because a new browser carries no cookie and therefore no session. The
             * reverse order would mean a read on every render even for the employee who just
             * clicked, and it would let another device's later choice change the layout under
             * somebody mid-task.
             */
            $value = $this->stored($name, $userId, $storeId);
        }

        /*
         * READ-SIDE VALIDATION, not only write-side. A session payload is the user's own and is not
         * attacker-controlled across a boundary, but this value is rendered into a class decision
         * and a stale key from an earlier vocabulary must not survive a deployment that narrowed it.
         * Same rule `SavedView` applies to its stored filters, and for the same reason.
         *
         * AND IT NOW GUARDS A DURABLE ROW AS WELL, which is where it earns its place: a session
         * dies at logout, so a narrowed vocabulary cleared itself within a day. A TABLE keeps the
         * old word for ever, and `WorkspacePreferenceFollowsTheEmployeeTest` drives exactly that
         * row.
         */
        return in_array($value, self::VOCABULARY[$name], true) ? (string) $value : null;
    }

    /**
     * The durable row for this employee, this store and this preference, or null.
     *
     * ANSWERS NULL WHEN THE TABLE IS ABSENT, AND THAT IS THE WHOLE FALLBACK STORY. The migration is
     * authorised for isolated development and test environments only, so first-party code genuinely
     * runs against databases without it — and on such a database this class must behave exactly as
     * it did before `J53`: session-scoped, which already closes the shared-terminal defect. A
     * merchant panel that 500s over a collapsed sidebar is a worse outcome than one that forgets it.
     *
     * THE PRESENCE CHECK IS MEMOISED PER INSTANCE, not per process. `Schema::hasTable()` is a query,
     * this is called on every panel render, and a `static` would outlive a test's `RefreshDatabase`
     * — which is the memoisation hazard CLAUDE.md's debugging skill names as a real source of
     * pollution here. The service is resolved fresh from the container per use, so an instance
     * property is exactly one request's worth of memo.
     */
    private function stored(string $name, int $userId, int $storeId): ?string
    {
        if (! $this->tableExists()) {
            return null;
        }

        try {
            $value = DB::table(self::TABLE)
                ->where('user_id', $userId)
                ->where('store_id', $storeId)
                ->where('name', $name)
                ->value('value');
        } catch (\Throwable $failure) {
            /* LOGGED RATHER THAN SWALLOWED, then answered as "no preference". */
            Log::warning('WorkspacePreferences could not read a stored preference.', [
                'name' => $name,
                'exception' => $failure->getMessage(),
            ]);

            return null;
        }

        return $value === null ? null : (string) $value;
    }

    private function tableExists(): bool
    {
        if ($this->tablePresent === null) {
            try {
                $this->tablePresent = Schema::hasTable(self::TABLE);
            } catch (\Throwable) {
                $this->tablePresent = false;
            }
        }

        return $this->tablePresent;
    }

    /**
     * Store one preference for this employee in this store.
     *
     * Returns `SAVED`, `NO_STORE` or `REFUSED` — a named outcome rather than a boolean, because
     * `MerchantPageShortcutController` recorded that mapping three different outcomes onto one
     * `false` told the merchant the wrong thing in two of the three cases.
     */
    public function set(string $name, ?string $value): string
    {
        if (! array_key_exists($name, self::VOCABULARY)
            || ! in_array($value, self::VOCABULARY[$name], true)
        ) {
            return self::REFUSED;
        }

        $storeId = $this->storeId();
        $userId = $this->userId();

        if ($storeId === null || $userId === null) {
            return self::NO_STORE;
        }

        session()->put($this->key($name, $userId, $storeId), $value);

        /*
         * `J53`. THE DURABLE HALF, AND IT DOES NOT CHANGE THE OUTCOME WORD.
         *
         * The session write above is what the employee's current device reads back, and it has
         * already happened. So a database that cannot take the row -- the table absent, because the
         * migration is dev-and-test only -- still reports `SAVED`, because from the employee's
         * point of view the preference WAS saved: the product behaves exactly as it did before
         * `J53`, session-scoped. Reporting a failure here would put an error toast on a correctly
         * working panel.
         *
         * ONE ROW PER IDENTITY, ENFORCED BY `mwp_identity_unique` AS WELL AS BY THIS UPSERT. Two
         * tabs saving at once, or a retried request, would otherwise leave two rows and the reader
         * would answer with whichever the engine returned first -- a preference that flickers and
         * is then blamed on the browser.
         */
        $this->remember($name, $userId, $storeId, $value);

        return self::SAVED;
    }

    /**
     * Upsert the durable row. Silent on a database that cannot hold one — see `set()`.
     */
    private function remember(string $name, int $userId, int $storeId, string $value): void
    {
        if (! $this->tableExists()) {
            return;
        }

        try {
            /*
             * `upsert()`, NOT `updateOrInsert()`, AND THE DIFFERENCE IS `created_at`.
             *
             * `updateOrInsert($where, $values)` applies the WHOLE of `$values` on an update, so
             * `created_at` was rewritten on every save and every row's `created_at` equalled its
             * `updated_at`. Nothing reads the column today, which is exactly why it would have
             * stayed wrong: a column that is silently meaningless is worse than an absent one,
             * because the first reader to want "when did this employee first set a preference"
             * gets a confident wrong answer. Found by reviewing my own diff.
             *
             * `upsert()` names the update columns explicitly, so `created_at` is insert-only. It
             * needs a unique index over the conflict columns and `mwp_identity_unique` is exactly
             * `(user_id, store_id, name)` -- the same triple -- so the engine has what it needs on
             * both MySQL (`ON DUPLICATE KEY UPDATE`) and SQLite (`ON CONFLICT DO UPDATE`).
             */
            DB::table(self::TABLE)->upsert(
                [[
                    'user_id' => $userId,
                    'store_id' => $storeId,
                    'name' => $name,
                    'value' => $value,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]],
                ['user_id', 'store_id', 'name'],
                ['value', 'updated_at']
            );
        } catch (\Throwable $failure) {
            Log::warning('WorkspacePreferences could not store a preference durably.', [
                'name' => $name,
                'exception' => $failure->getMessage(),
            ]);
        }
    }
}
