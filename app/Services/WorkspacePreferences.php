<?php

namespace App\Services;

use Illuminate\Support\Facades\Auth;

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
 * NO MODEL AND NO TABLE, ON THE MERITS AND NOT TO DODGE A RATCHET. `CLAUDE.md` records that adding a
 * file to `app/Models/` requires an edit to its model-caching census, and records equally that
 * dodging that census by other means is not acceptable. This class stores nothing durable, so there
 * is nothing for a model to map; if and when (b) is authorised, the row it needs is a table on the
 * `merchant_favourite_pages` pattern and the census edit comes with it.
 */
class WorkspacePreferences
{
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

    /** The signed-in employee's own id, never `creatorId()` — see the class note on `SavedView`. */
    private function userId(): ?int
    {
        $id = Auth::id();

        return empty($id) ? null : (int) $id;
    }

    /**
     * The store this principal is working in, or null.
     *
     * `getCurrentStore()` reads the `web` guard, which is correct here: this is a panel-only
     * preference and the route carries `auth`. It is never taken from the request — `CLAUDE.md`
     * records a tenant predicate built from caller input as the cause of four separate defects.
     */
    private function storeId(): ?int
    {
        if (! Auth::check()) {
            return null;
        }

        $storeId = getCurrentStore();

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

        /*
         * READ-SIDE VALIDATION, not only write-side. A session payload is the user's own and is not
         * attacker-controlled across a boundary, but this value is rendered into a class decision
         * and a stale key from an earlier vocabulary must not survive a deployment that narrowed it.
         * Same rule `SavedView` applies to its stored filters, and for the same reason.
         */
        return in_array($value, self::VOCABULARY[$name], true) ? (string) $value : null;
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

        return self::SAVED;
    }
}
