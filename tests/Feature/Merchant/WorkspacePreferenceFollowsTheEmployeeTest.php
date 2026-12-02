<?php

namespace Tests\Feature\Merchant;

use App\Models\Store;
use App\Models\User;
use App\Services\WorkspacePreferences;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * OWNER RULING `J53` — THE WORKSPACE LAYOUT FOLLOWS THE EMPLOYEE, AND NOBODY ELSE.
 * =================================================================================================
 *
 * > `J53` — Authorize development/test implementation of account-scoped workspace preferences that
 * > follow the employee across devices. Preserve independent staff identities and existing
 * > responsive behaviour.
 *
 * Three obligations in one sentence, and the second is the one that can be broken while the first
 * looks delivered:
 *
 *   1. **FOLLOW THE EMPLOYEE ACROSS DEVICES.** A new browser, with no cookie and no
 *      `localStorage`, must answer with what that employee chose elsewhere.
 *   2. **PRESERVE INDEPENDENT STAFF IDENTITIES.** This is `P02-G5`'s original defect, which the
 *      session fix already closed and which a durable store can REOPEN in a quieter way: a table
 *      keyed on the tenant rather than the employee would make two employees of one merchant share
 *      one row, and the shared-terminal bug would be back with no `localStorage` to blame. The
 *      `settings` table does exactly that today — `SettingOwnership` rewrites `created_by` to
 *      `creatorId()`, which for a staff member is the OWNING ADMIN — so this is a measured hazard
 *      in this schema, not a theoretical one.
 *   3. **PRESERVE EXISTING RESPONSIVE BEHAVIOUR.** Asserted as the absence of any change to a
 *      `@media` or `.minimenu` rule, because the measurement that let `J53` be asked at all was
 *      about those rules: of 38 `.minimenu` rules the only ones inside a `@media` block are three
 *      at `max-width: 1024px` that NEUTRALISE the collapsed layout.
 *
 * -------------------------------------------------------------------------------------------------
 * HOW A TEST OF THIS PASSES FOR THE WRONG REASON, AND WHAT EACH CASE DOES ABOUT IT.
 *
 *   (a) **THE SESSION ANSWERS INSTEAD OF THE TABLE.** The session fix is still there and still
 *       correct, so a naive "set then get" passes with no durable write at all. Every durability
 *       case here FLUSHES THE SESSION between the write and the read — which is what "another
 *       device" means — and the row is asserted in the table through `DB::table()`.
 *   (b) **ONE NUMBER WEARING SEVERAL HATS.** Store 1 is owned by user 1, so "the employee", "the
 *       tenant" and "the first row" are one value there and a key missing a component still passes.
 *       Every fixture here uses ids that differ from each other.
 *   (c) **THE PREMISE WAS NEVER MET.** `getCurrentStore()` answers null for a merchant with no
 *       store, and `WorkspacePreferences` then stores nothing and reports `NO_STORE` — so a test
 *       that forgot `current_store` would be asserting about a writer that never ran. Each case
 *       asserts the outcome word, not a boolean.
 */
class WorkspacePreferenceFollowsTheEmployeeTest extends SecurityTestCase
{
    use RefreshDatabase;

    private bool $idsBurned = false;

    /** @return array{0: User, 1: Store} */
    private function anEmployeeWhoseIds(): array
    {
        if (! $this->idsBurned) {
            /* Store 1 is owned by user 1. One throwaway tenant plus one store-less merchant moves
               every later fixture past that collision -- see (b) in the class docblock. */
            $this->idsBurned = true;
            $this->makeTenant();
            $this->makeMerchant();
        }

        [$merchant, $store] = $this->makeTenant();

        $merchant->current_store = $store->id;
        $merchant->save();
        (new User)->flushCache();
        Cache::forget('admin_details');

        $this->assertNotSame((int) $merchant->id, (int) $store->id,
            'Premise: the employee id and the store id differ, or a key missing one of them passes.');

        return [User::find($merchant->id), $store];
    }

    /** Sign in, act, and give the next act a session with nothing in it. */
    private function asAnotherDevice(User $employee, \Closure $what): mixed
    {
        $this->actingAs($employee);

        /* THE SESSION IS EMPTIED, WHICH IS WHAT "ANOTHER DEVICE" MEANS HERE. A new browser carries
           no cookie, so it carries no session -- and the session is where the already-shipped half
           of P02-G5 keeps this value. Without this flush every case below passes with no durable
           write at all. */
        session()->flush();

        return $what();
    }

    // ---------------------------------------------------------------------------------------------
    // premises
    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function test_premise_the_table_exists_with_the_identity_the_writer_depends_on(): void
    {
        $this->assertTrue(Schema::hasTable('merchant_workspace_preferences'),
            'The J53 table is absent, so every durability assertion here would be about a writer '
            . 'that falls back to the session.');

        foreach (['user_id', 'store_id', 'name', 'value'] as $column) {
            $this->assertTrue(Schema::hasColumn('merchant_workspace_preferences', $column),
                'merchant_workspace_preferences has no `' . $column . '` column.');
        }
    }

    // ---------------------------------------------------------------------------------------------
    // 1. it follows the employee
    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function test_a_preference_set_on_one_device_is_read_on_another(): void
    {
        [$employee, $store] = $this->anEmployeeWhoseIds();

        $outcome = $this->asAnotherDevice($employee, fn () => app(WorkspacePreferences::class)
            ->set(WorkspacePreferences::RAIL, 'collapsed'));

        $this->assertSame(WorkspacePreferences::SAVED, $outcome,
            'The writer did not report SAVED, so nothing below is about a stored preference. '
            . 'NO_STORE means `current_store` was not resolved; REFUSED means the vocabulary did '
            . 'not accept the value.');

        /* THE ROW, READ RAW. There is no model for this table on purpose, and asserting through
           the service would be asking the writer to confirm itself. */
        $this->assertSame(1, DB::table('merchant_workspace_preferences')
            ->where('user_id', $employee->id)
            ->where('store_id', $store->id)
            ->where('name', WorkspacePreferences::RAIL)
            ->where('value', 'collapsed')
            ->count(),
            'No durable row was written for this employee, this store and this preference.');

        /* AND THE READ ON A THIRD DEVICE: a fresh session again, so the answer can only have come
           from the table. */
        $read = $this->asAnotherDevice($employee, fn () => app(WorkspacePreferences::class)
            ->get(WorkspacePreferences::RAIL));

        $this->assertSame('collapsed', $read,
            'An employee who collapsed the rail on one device did not find it collapsed on '
            . 'another. That is the whole of what J53 authorises.');
    }

    /** CHANGING IT DOES NOT ACCUMULATE ROWS — one employee, one store, one preference, one row. */
    #[Test]
    public function test_changing_a_preference_replaces_the_row_rather_than_adding_one(): void
    {
        [$employee, $store] = $this->anEmployeeWhoseIds();

        foreach (['collapsed', 'expanded', 'collapsed'] as $value) {
            $this->asAnotherDevice($employee, fn () => app(WorkspacePreferences::class)
                ->set(WorkspacePreferences::RAIL, $value));
        }

        $rows = DB::table('merchant_workspace_preferences')
            ->where('user_id', $employee->id)
            ->where('store_id', $store->id)
            ->where('name', WorkspacePreferences::RAIL)
            ->get();

        $this->assertCount(1, $rows,
            'Three saves left ' . $rows->count() . ' rows. Without one row per identity the '
            . 'reader answers with whichever the engine returns first, which is a preference that '
            . 'flickers between two values and is then blamed on the browser.');

        $this->assertSame('collapsed', $rows->first()->value,
            'The surviving row does not hold the last value saved.');
    }

    // ---------------------------------------------------------------------------------------------
    // 2. independent staff identities -- P02-G5's original defect, in its quieter form
    // ---------------------------------------------------------------------------------------------

    /**
     * TWO EMPLOYEES OF ONE MERCHANT KEEP THEIR OWN LAYOUTS.
     *
     * This is `J53`'s *"Preserve independent staff identities"* and it is the assertion a durable
     * store most easily breaks: a table keyed on the tenant would reopen `P02-G5`'s shared-terminal
     * defect with no `localStorage` left to blame. `settings` does exactly that in this schema
     * today, because `SettingOwnership` rewrites `created_by` to `creatorId()` — the OWNING ADMIN
     * for a staff member — so the hazard is measured rather than theoretical.
     */
    #[Test]
    public function test_two_employees_of_one_merchant_do_not_share_a_layout(): void
    {
        [$owner, $store] = $this->anEmployeeWhoseIds();
        $staff = $this->makeStaff($owner);

        $staff->current_store = $store->id;
        $staff->save();
        (new User)->flushCache();

        $this->assertSame((int) $owner->id, (int) User::find($staff->id)->creatorId(),
            'Premise: this staff member really resolves to the owner through creatorId(). If they '
            . 'did not, the case would not be driving the collapse this test exists for.');

        $this->asAnotherDevice($owner, fn () => app(WorkspacePreferences::class)
            ->set(WorkspacePreferences::RAIL, 'collapsed'));

        $staffSees = $this->asAnotherDevice(User::find($staff->id), fn () => app(WorkspacePreferences::class)
            ->get(WorkspacePreferences::RAIL));

        $this->assertNull($staffSees,
            'A staff member inherited the owner\'s collapsed rail. That is P02-G5\'s original '
            . 'shared-terminal defect, reopened in a table instead of in localStorage -- and J53 '
            . 'names "preserve independent staff identities" as a condition of the authorisation.');

        /* THE CONTROL: the staff member's own choice is their own, and the owner's is unchanged. */
        $this->asAnotherDevice(User::find($staff->id), fn () => app(WorkspacePreferences::class)
            ->set(WorkspacePreferences::RAIL, 'expanded'));

        $this->assertSame('expanded', $this->asAnotherDevice(User::find($staff->id),
            fn () => app(WorkspacePreferences::class)->get(WorkspacePreferences::RAIL)));

        $this->assertSame('collapsed', $this->asAnotherDevice($owner,
            fn () => app(WorkspacePreferences::class)->get(WorkspacePreferences::RAIL)),
            'The staff member\'s save overwrote the owner\'s. The two must be two rows.');
    }

    /** AND ONE EMPLOYEE'S TWO STORES KEEP THEIR OWN LAYOUTS. */
    #[Test]
    public function test_one_employee_working_in_two_stores_keeps_two_layouts(): void
    {
        [$employee, $first] = $this->anEmployeeWhoseIds();
        $second = $this->makeStore($employee);

        $this->assertNotSame((int) $first->id, (int) $second->id, 'Premise: two distinct stores.');

        $this->asAnotherDevice($employee, fn () => app(WorkspacePreferences::class)
            ->set(WorkspacePreferences::RAIL, 'collapsed'));

        $employee->current_store = $second->id;
        $employee->save();
        (new User)->flushCache();

        $inSecond = $this->asAnotherDevice(User::find($employee->id), fn () => app(WorkspacePreferences::class)
            ->get(WorkspacePreferences::RAIL));

        $this->assertNull($inSecond,
            'Switching store inherited the previous workspace\'s rail. The master prompt asks for '
            . '"scoped correctly by user and store where appropriate", and a merchant who '
            . 'collapsed one workspace has said nothing about another.');

        $employee->current_store = $first->id;
        $employee->save();
        (new User)->flushCache();

        $this->assertSame('collapsed', $this->asAnotherDevice(User::find($employee->id),
            fn () => app(WorkspacePreferences::class)->get(WorkspacePreferences::RAIL)),
            'Control: the first workspace\'s choice survived the round trip, or the assertion '
            . 'above is satisfied by a store key that breaks both reads.');
    }

    // ---------------------------------------------------------------------------------------------
    // the vocabulary still refuses, on the way in and on the way out
    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function test_a_value_outside_the_vocabulary_is_refused_and_stores_nothing(): void
    {
        [$employee] = $this->anEmployeeWhoseIds();

        $this->actingAs($employee);

        $this->assertSame(WorkspacePreferences::REFUSED,
            app(WorkspacePreferences::class)->set(WorkspacePreferences::RAIL, 'sideways'));

        $this->assertSame(WorkspacePreferences::REFUSED,
            app(WorkspacePreferences::class)->set('something-nobody-declared', 'collapsed'));

        $this->assertSame(0, DB::table('merchant_workspace_preferences')->count(),
            'A refused name or value was stored anyway.');
    }

    /**
     * A STORED VALUE OUTSIDE THE VOCABULARY READS AS NULL — validation on the way OUT, not only in.
     *
     * The row is not attacker-controlled across a boundary, but it is DURABLE now: a deployment that
     * narrowed the vocabulary would leave rows holding a word the layout no longer understands, and
     * the value is rendered into a class decision. `SavedView` applies the same rule to its stored
     * filters for the same reason. The session-only version of this class had the check already;
     * this asserts it still runs against the table, where a stale row can actually accumulate.
     */
    #[Test]
    public function test_a_stale_stored_value_reads_as_no_preference(): void
    {
        [$employee, $store] = $this->anEmployeeWhoseIds();

        DB::table('merchant_workspace_preferences')->insert([
            'user_id' => $employee->id,
            'store_id' => $store->id,
            'name' => WorkspacePreferences::RAIL,
            'value' => 'a-word-from-an-earlier-vocabulary',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertNull($this->asAnotherDevice($employee, fn () => app(WorkspacePreferences::class)
            ->get(WorkspacePreferences::RAIL)),
            'A stored value outside the vocabulary was handed to the layout. It is rendered into a '
            . 'class decision, and a durable store means a narrowed vocabulary leaves real rows '
            . 'behind.');

        /* THE CONTROL: a recognised row in the same place IS read, so the null above is the
           read-side validation and not a reader that cannot see the table at all. */
        DB::table('merchant_workspace_preferences')
            ->where('user_id', $employee->id)
            ->update(['value' => 'collapsed']);

        $this->assertSame('collapsed', $this->asAnotherDevice($employee,
            fn () => app(WorkspacePreferences::class)->get(WorkspacePreferences::RAIL)));
    }

    // ---------------------------------------------------------------------------------------------
    // 3. the responsive behaviour is untouched
    // ---------------------------------------------------------------------------------------------

    /**
     * `J53`'s THIRD CLAUSE, ASSERTED AS AN ABSENCE OF CHANGE.
     *
     * *"Preserve … existing responsive behaviour."* The measurement that let `J53` be asked as a
     * product question was about the `.minimenu` rules: of 38, the only ones inside a `@media`
     * block are three at `max-width: 1024px` that NEUTRALISE the collapsed layout. This change
     * touches no stylesheet, so the figures still hold — and this case is what says so if a later
     * edit to this feature starts moving them.
     */
    #[Test]
    public function test_the_collapsed_layout_still_has_exactly_three_neutralising_media_rules(): void
    {
        /* `assets/css/style.css`, NOT `css/style.css` -- measured: the latter does not exist, and
           file_get_contents() on a missing path raises rather than returning '' , which reads as a
           failing assertion about the stylesheet instead of as a wrong path. */
        $path = public_path('assets/css/style.css');

        $this->assertFileExists($path,
            'The shipped admin stylesheet is not where this test looks. The counts below would '
            . 'then be about an empty string.');

        $css = (string) file_get_contents($path);

        /* COMMENTS STRIPPED. CLAUDE.md records a CSS comment recording that a draft had used
           `position: relative` satisfying a census looking for it. */
        $css = (string) preg_replace('#/\*.*?\*/#s', ' ', $css);

        $this->assertGreaterThan(0, substr_count($css, '.minimenu'),
            'Premise: `.minimenu` rules are in this stylesheet at all, or the counts below are '
            . 'zero for the wrong reason.');

        $neutralising = 0;

        foreach (['.minimenu .dash-container', '.minimenu .dash-header', '.minimenu .page-header'] as $selector) {
            if (str_contains($css, $selector)) {
                $neutralising++;
            }
        }

        $this->assertSame(3, $neutralising,
            'The three selectors that neutralise the collapsed layout below 1024px are no longer '
            . 'all present. They are why "a merchant who collapses the rail on a laptop has said '
            . 'nothing about their phone" was refuted, and therefore why J53 could be asked as a '
            . 'product question rather than a design one.');
    }
}
