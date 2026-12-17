<?php

namespace Tests\Feature\Commerce;

use App\Models\Store;
use App\Models\User;
use App\Services\RefundPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `GAP-1112` / `GAP-1009` -- A PER-STORE REFUND SETTING WAS WRITTEN PER USER.
 * =================================================================================================
 *
 * ONE DEFECT SHAPE, TWO REGISTER ROWS. Every reader of `order_refund_settings` keys on
 * **(store_id, name) at the HIGHEST id**:
 *
 *   App\Services\RefundPolicy::allows()                      raw, `orderBy('id')->pluck()->last()`
 *   App\Services\RefundPolicy::shippingRefundDisclosure()    raw, the same
 *   OrderRefundController::show()                            Eloquent, `orderBy('id')->pluck(.., 'name')`
 *   AccountProfileController::order_refund()                 Eloquent, the same
 *   resources/views/setting/refund_setting.blade.php          Eloquent, the same
 *
 * (The three Eloquent reads `pluck('is_active', 'name')` over an ordered set, so the key written
 * LAST -- the highest id -- is the value the array holds. Same row as the gate's `last()`.)
 *
 * `OrderRefundController::updateStatus()` resolved its row on **(store_id, user_id, name)**. Two
 * staff of one store therefore produced two rows per name, and the readers took whichever had the
 * higher id -- i.e. whoever had saved the tab FIRST owned the store's policy for good.
 *
 * WHAT THAT COSTS, and it is the reason `GAP-1009` was raised separately by the independent
 * tenancy/authorization review of `GAP-1000`: `require_inspection` WITHHOLDS INVENTORY. The owner
 * saves the tab, a staff member saves it afterwards, and from then on the owner's own row is the
 * lower id and is read by nothing. The switch is **stuck** at the staff member's value, in both
 * directions, with only `ReturnInspection`'s refusal note to show for it.
 *
 * WHAT IS ASSERTED HERE IS THE OUTCOME, NOT A STATUS CODE. A 302 with a success flash is what this
 * handler answers whatever it wrote, and CLAUDE.md records that a status assertion photographs the
 * screen rather than the fact. So every case reads the value a READER returns and the number of
 * rows that exist, through `DB::table()` and through the services themselves.
 *
 * ROW ORDER IS THE MEASUREMENT, SO THE FIXTURE PINS IT. `order_refund_settings.id` is what every
 * reader orders by, and the id a save receives depends only on the order the saves happen in -- NOT
 * on the users' own ids. Each case therefore states which principal saves first, and a premise
 * assertion checks that the ids really landed that way before the outcome is read: a reproduction
 * that depends on an unasserted ordering is a reproduction that can stop reproducing silently.
 *
 * CACHING. `OrderRefundSetting` is one of the `Cachable` models (CLAUDE.md's census is the
 * authority on which are). The handler writes through Eloquent, which flushes, so the screen's own
 * Eloquent read is exercised here exactly as the view does it -- a `DB::table()` oracle would
 * answer the same question as the gate and would never see a stale screen. The raw reads below are
 * for counting rows, where the cache must not be consulted at all.
 *
 * NO MONEY MOVES BY ITSELF. Nothing here changes a stored value, an amount, or what a setting
 * MEANS; the only thing that changes is WHICH ROW A MERCHANT'S OWN SAVE LANDS ON, and it changes
 * only when a merchant saves. See the class note on `updateStatus()`.
 */
class RefundSettingIsPerStoreTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** Every name the Refund tab posts into `order_refund_settings`. */
    private const PANEL = [
        RefundPolicy::MANAGE_STOCK,
        RefundPolicy::ATTACHMENT,
        RefundPolicy::SHIPPING_DEDUCT,
        RefundPolicy::SHIPPING_POLICY_CONFIRMED,
        RefundPolicy::REQUIRE_INSPECTION,
    ];

    private User $merchant;
    private Store $store;
    /** a member of this store's staff who holds `Manage Setting`, so the tab is theirs to save */
    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->merchant, $this->store] = $this->makeTenant();
        $this->staff = $this->makeStaff($this->merchant);
        $this->grantPermission($this->staff, 'Manage Setting');
    }

    // =============================================================================================
    //  Doors and oracles
    // =============================================================================================

    /** Save the whole Refund tab as this principal, through the route the screen posts to. */
    private function saveTab(User $as, array $values): void
    {
        $response = $this->actingAs($as)->post('/refund-settings', $values);

        $response->assertSessionMissing('error');
        $this->assertNotSame(
            404,
            $response->getStatusCode(),
            'PREMISE: `/refund-settings` must exist, or every row assertion below is satisfied by a 404.'
        );
    }

    /** The same door, for a principal whose save must be refused. Returns the refusal's own flash. */
    private function saveTabRefused(User $as, array $values): ?string
    {
        $response = $this->actingAs($as)->post('/refund-settings', $values);

        $this->assertNotSame(404, $response->getStatusCode(), 'PREMISE: the route must exist.');

        return session('error');
    }

    /** How many rows this store holds for one setting name. Raw: the question is about the table. */
    private function rows(string $name): int
    {
        return (int) DB::table('order_refund_settings')
            ->where('store_id', $this->store->id)
            ->where('name', $name)
            ->count();
    }

    /** `(id => is_active)` for one name, in the order every reader reads them. */
    private function values(string $name): array
    {
        return DB::table('order_refund_settings')
            ->where('store_id', $this->store->id)
            ->where('name', $name)
            ->orderBy('id')
            ->pluck('is_active', 'id')
            ->map(fn ($v) => (int) $v)
            ->all();
    }

    /**
     * What the Settings screen's own switch shows -- the read in `refund_setting.blade.php`,
     * copied rather than cited so that it exercises the model cache the way the view does.
     */
    private function screen(string $name): ?int
    {
        $row = \App\Models\OrderRefundSetting::where('store_id', $this->store->id)
            ->orderBy('id')
            ->pluck('is_active', 'name')
            ->toArray();

        return array_key_exists($name, $row) ? (int) $row[$name] : null;
    }

    /** The whole panel switched to one value, as the screen posts it (hidden 0 / checkbox 1). */
    private static function allSetTo(string $value): array
    {
        return array_fill_keys(self::PANEL, $value);
    }

    // =============================================================================================
    //  A. The row count: one store, one row per setting name
    // =============================================================================================

    public function test_two_staff_of_one_store_do_not_make_two_rows_for_one_setting_name(): void
    {
        $this->saveTab($this->merchant, self::allSetTo('1'));
        $this->saveTab($this->staff, self::allSetTo('1'));

        foreach (self::PANEL as $name) {
            $this->assertSame(
                1,
                $this->rows($name),
                "`{$name}`: one store holds more than one row for one setting name, so which of two "
                . "merchants' choices IS the store's is decided by `orderBy('id')`."
            );
        }
    }

    /**
     * CONTROL for the case above: one principal saving twice must still land on ONE row.
     *
     * Without it, "one row per name" is also satisfied by a writer that stopped writing at all.
     */
    public function test_one_principal_saving_the_tab_twice_updates_the_same_row(): void
    {
        $this->saveTab($this->merchant, self::allSetTo('1'));
        $this->assertSame([RefundPolicy::MANAGE_STOCK => 1], [RefundPolicy::MANAGE_STOCK => $this->screen(RefundPolicy::MANAGE_STOCK)]);

        $this->saveTab($this->merchant, self::allSetTo('0'));

        foreach (self::PANEL as $name) {
            $this->assertSame(1, $this->rows($name), "`{$name}`: a second save by the same principal made a second row.");
            $this->assertSame(0, $this->screen($name), "`{$name}`: the second save did not reach the screen's own read.");
        }
    }

    // =============================================================================================
    //  B. The stuck switch -- `GAP-1009`, the half that withholds inventory
    // =============================================================================================

    /**
     * THE OWNER SAVES FIRST, STAFF SECOND, AND THE OWNER CAN NEVER TURN THE POLICY OFF AGAIN.
     *
     * `require_inspection` on means no returned unit goes back on sale until somebody records a
     * verdict, at all three restock doors. A merchant who cannot switch it off has their own goods
     * withheld indefinitely.
     */
    public function test_the_owner_can_switch_the_inspection_policy_back_off_after_staff_have_saved_the_tab(): void
    {
        $this->saveTab($this->merchant, self::allSetTo('1'));
        $this->saveTab($this->staff, self::allSetTo('1'));

        $this->assertTrue(
            RefundPolicy::allows(RefundPolicy::REQUIRE_INSPECTION, $this->store->id),
            'PREMISE: the policy must be ON before the owner can be shown unable to switch it off.'
        );

        // The owner now switches it off, on the screen, as themselves.
        $this->saveTab($this->merchant, self::allSetTo('0'));

        $this->assertFalse(
            RefundPolicy::allows(RefundPolicy::REQUIRE_INSPECTION, $this->store->id),
            'GAP-1009: the owner saved `require_inspection` OFF and the gate still answers ON, so '
            . 'every returned unit stays off sale. Rows now: ' . json_encode($this->values(RefundPolicy::REQUIRE_INSPECTION))
        );
        $this->assertSame(
            0,
            $this->screen(RefundPolicy::REQUIRE_INSPECTION),
            'The Settings screen shows the switch the owner did not set.'
        );
    }

    /**
     * THE OTHER DIRECTION, which costs the merchant a feature rather than their stock: a policy a
     * staff member switched OFF cannot be switched back ON by the owner.
     */
    public function test_the_owner_can_switch_a_policy_back_on_after_staff_have_saved_the_tab_off(): void
    {
        $this->saveTab($this->merchant, self::allSetTo('1'));
        $this->saveTab($this->staff, self::allSetTo('0'));

        $this->assertFalse(
            RefundPolicy::allows(RefundPolicy::MANAGE_STOCK, $this->store->id),
            'PREMISE: the policy must be OFF before the owner can be shown unable to switch it on.'
        );

        $this->saveTab($this->merchant, self::allSetTo('1'));

        $this->assertTrue(
            RefundPolicy::allows(RefundPolicy::MANAGE_STOCK, $this->store->id),
            'GAP-1112: the owner saved `manage_stock` ON and the gate still answers OFF. Rows now: '
            . json_encode($this->values(RefundPolicy::MANAGE_STOCK))
        );
        $this->assertSame(1, $this->screen(RefundPolicy::MANAGE_STOCK));
    }

    /**
     * `J371`'s confirmation marker has the same shape and the same consequence: a merchant who has
     * withdrawn their confirmation must not read back as having confirmed.
     */
    public function test_the_shipping_policy_confirmation_follows_the_last_save_of_the_store(): void
    {
        $this->saveTab($this->merchant, self::allSetTo('1'));
        $this->saveTab($this->staff, self::allSetTo('1'));

        $this->assertSame(
            RefundPolicy::DISCLOSURE_CONFIRMED,
            RefundPolicy::shippingRefundDisclosure($this->store->id),
            'PREMISE: the confirmation must be on record before its withdrawal can be measured.'
        );

        $this->saveTab($this->merchant, self::allSetTo('0'));

        $this->assertSame(
            RefundPolicy::DISCLOSURE_AWAITING_CONFIRMATION,
            RefundPolicy::shippingRefundDisclosure($this->store->id),
            'The owner withdrew the confirmation and `J371` still reads it as a deliberate disclosure.'
        );
    }

    // =============================================================================================
    //  C. The screen and the gate are one answer, whoever saved last
    // =============================================================================================

    /**
     * THE THIRD SAVE IS WHAT MAKES THIS A CASE, and the second save alone is why an earlier form of
     * it passed against the defect.
     *
     * With an empty table, two principals saving once each land their rows in save order, so the
     * second saver already owns the highest id and the readers already answer with them. Nothing
     * disagrees. The defect appears when the FIRST principal saves AGAIN: their row is the lower
     * id, their own save updates it, and every reader goes on answering with the other one. So this
     * drives first -> second -> first, in both orderings, over every name the panel posts.
     */
    public function test_the_last_save_of_the_store_is_the_one_every_reader_answers_with(): void
    {
        foreach ([[$this->merchant, $this->staff], [$this->staff, $this->merchant]] as [$first, $second]) {
            DB::table('order_refund_settings')->where('store_id', $this->store->id)->delete();
            (new \App\Models\OrderRefundSetting)->flushCache();

            $this->saveTab($first, self::allSetTo('1'));
            $this->saveTab($second, self::allSetTo('0'));

            foreach (self::PANEL as $name) {
                $this->assertFalse(
                    RefundPolicy::allows($name, $this->store->id),
                    "`{$name}`: the last principal to save the tab set it to 0 and the gate reads 1."
                );
                $this->assertSame(0, $this->screen($name), "`{$name}`: the screen does not show the last save either.");
            }

            // ... and now the FIRST principal switches the whole panel back on.
            $this->saveTab($first, self::allSetTo('1'));

            foreach (self::PANEL as $name) {
                $this->assertTrue(
                    RefundPolicy::allows($name, $this->store->id),
                    "`{$name}`: the principal who saved the tab FIRST can no longer change it -- the "
                    . 'gate answers with a row their own save does not reach. Rows now: '
                    . json_encode($this->values($name))
                );
                $this->assertSame(
                    1,
                    $this->screen($name),
                    "`{$name}`: the Settings screen shows a switch nobody has just set."
                );
            }
        }
    }

    // =============================================================================================
    //  C2. A STORE THAT ALREADY HOLDS DUPLICATE ROWS -- the only scenario in which "keyed on
    //      (store_id, name)" and "the row the readers read" are different answers
    // =============================================================================================

    /**
     * THIS CASE EXISTS BECAUSE A MUTANT SURVIVED EVERY CASE ABOVE.
     *
     * Keying the writer on `(store_id, name)` and taking `first()` -- the LOWEST id -- passes all of
     * A, B and C, because with that key in place no save ever creates a second row, so the lowest
     * and the highest id are the same row and the two readings cannot disagree. They disagree on
     * exactly one population: a store that ALREADY holds duplicates, written by the per-user writer
     * before this fix. That is the population `GAP-1112`'s own note says blocks the naive fix --
     * *"keying the writer on (store_id, name) alone would leave existing duplicate rows behind, so
     * the gate could still read a row no current screen wrote"* -- so it is the case the design
     * rests on and it was missing.
     *
     * The rows are seeded RAW on purpose: they represent data this handler can no longer produce, so
     * producing them through the handler is not available. `OrderRefundSetting` is `Cachable`, and
     * CLAUDE.md records three measured false readings from a raw write leaving Eloquent serving the
     * pre-write row under `CACHE_STORE=array` -- so the cache is flushed explicitly before anything
     * reads, and the screen oracle below goes through Eloquent precisely so that a stale read would
     * show up rather than be assumed away.
     */
    public function test_a_merchants_save_reaches_the_gate_on_a_store_that_already_holds_duplicate_rows(): void
    {
        $name = RefundPolicy::REQUIRE_INSPECTION;

        // As the per-user writer left them: the owner's row first (lower id), a staff member's second.
        $ownersRow = $this->seedLegacyRow($this->merchant, $name, 0);
        $staffsRow = $this->seedLegacyRow($this->staff, $name, 1);

        $this->assertLessThan($staffsRow, $ownersRow, 'PREMISE: the owner\'s row must be the LOWER id.');
        $this->assertSame([$ownersRow => 0, $staffsRow => 1], $this->values($name), 'PREMISE: two conflicting rows.');
        $this->assertTrue(
            RefundPolicy::allows($name, $this->store->id),
            'PREMISE: the gate must read the higher row, or there is nothing here to be stuck on.'
        );
        $this->assertSame(1, $this->screen($name), 'PREMISE: and the screen must show the same row.');

        // The owner opens the tab and switches the policy off -- one ordinary save.
        $this->saveTab($this->merchant, self::allSetTo('0'));

        $this->assertFalse(
            RefundPolicy::allows($name, $this->store->id),
            'A merchant saved the tab on a store that already held two rows and the gate still '
            . 'answers with a row their save did not reach. Rows now: ' . json_encode($this->values($name))
        );
        $this->assertSame(0, $this->screen($name), 'The Settings screen still shows the row nobody just saved.');

        /* NO DESTRUCTIVE BACKFILL. Both rows are still there: deduplicating live data is an owner
           action, recorded in `GAP-1112` with the statement a human would run, and a writer that
           starts deleting rows must fail this rather than pass quietly. */
        $this->assertSame(2, $this->rows($name), 'The fix deleted a pre-existing row. That is the owner\'s decision, not this handler\'s.');
        $this->assertNotNull(
            DB::table('order_refund_settings')->where('id', $ownersRow)->first(),
            'The lower-id row was removed rather than left inert.'
        );

        /* `user_id` NOW NAMES WHO SAVED THE STORE'S SETTING. Its only reader is
           `UserDeletionSafety::CASCADE_DEPENDENCIES`, which refuses to hard-delete a user named on
           one of these rows -- so a row carrying a staff member who has since been replaced points
           that guard at the wrong person. The owner's save took the row over; the guard follows. */
        $this->assertSame(
            (int) $this->merchant->id,
            (int) DB::table('order_refund_settings')->where('id', $staffsRow)->value('user_id'),
            'The row the readers answer with still names the previous saver, so '
            . '`UserDeletionSafety` guards a user who no longer decides this setting.'
        );
    }

    /**
     * A row exactly as the per-user writer left it, inserted raw because the fixed writer cannot
     * produce a duplicate any more. Returns its id. The model cache is flushed, or the Eloquent
     * screen read below would answer from before the insert.
     */
    private function seedLegacyRow(User $as, string $name, int $active): int
    {
        $id = (int) DB::table('order_refund_settings')->insertGetId([
            'name' => $name,
            'user_id' => $as->id,
            'is_active' => $active,
            'store_id' => $this->store->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        (new \App\Models\OrderRefundSetting)->flushCache();

        return $id;
    }

    // =============================================================================================
    //  D. Tenancy: one store's save never reaches another store's policy
    //
    //  A STANDING CONTROL, NOT EVIDENCE OF THIS FIX: it passed against the per-user writer too, and
    //  saying so is the difference between a report and an overclaim. It is still load-bearing --
    //  arms `S2` (the store predicate dropped from the lookup) and `S3` (the created row written
    //  with a null store_id) of the roster are both killed here and nowhere else.
    // =============================================================================================

    /**
     * A PRINCIPAL FOR WHOM NO STORE RESOLVES WROTE A ROW WITH A NULL `store_id`, AND THAT ROW IS
     * EVERY SUCH PRINCIPAL'S.
     *
     * `getCurrentStore()` answers null for a type-`admin` user who owns no store and has no
     * `current_store`, and `StoreSettingsAccess::permits()` admits them on `creatorId() === id`, so
     * this is reachable rather than theoretical. The row they wrote was read by no gate --
     * `RefundPolicy` refuses an empty store outright -- while all three Eloquent reads compile
     * `where('store_id', null)` to `store_id IS NULL`, so it showed on the Settings screen of every
     * other principal in the same state. A success flash over a write nothing of theirs can read.
     *
     * Refused rather than defaulted, which is the rule `ReturnPolicySettingController::update()` --
     * the other writer in this same panel -- already states for the same reason, with the same flash,
     * deliberately: *"One gate, two writers, no drift."*
     *
     * **THE FLASH CANNOT NAME WHICH CHECK ANSWERED, SO THE PREMISE IS THE DISCRIMINATOR.** Both the
     * permission check and this one write `__('Permission denied.')`, and CLAUDE.md records that a
     * refusal asserted without its reason is satisfied by any earlier rule, a crash or a 404. The
     * positive control is `StoreSettingsAccess::permits($storeless)` being asserted TRUE before the
     * request: the permission limb ADMITS this principal, so a refusal can only come from the store
     * limb. A mutant that broke `permits()` instead would turn the premise red rather than pass here.
     */
    public function test_a_principal_with_no_resolvable_store_cannot_write_a_store_less_policy_row(): void
    {
        $storeless = $this->makeMerchant(['current_store' => null]);

        $this->assertNull(
            getCurrentStore($storeless->id),
            'PREMISE: this fixture must be a principal for whom no store resolves.'
        );
        $this->assertTrue(
            \App\Services\StoreSettingsAccess::permits($storeless),
            'PREMISE: and one the settings gate admits, or the refusal below is the permission check talking.'
        );

        $flash = $this->saveTabRefused($storeless, self::allSetTo('1'));

        $this->assertSame(
            __('Permission denied.'),
            $flash,
            'The store-less save was not refused by this handler.'
        );
        $this->assertSame(
            0,
            (int) DB::table('order_refund_settings')->count(),
            'A refund policy row was written with no store to attach it to.'
        );
    }

    public function test_a_save_by_one_store_does_not_move_another_stores_policy(): void
    {
        [$otherMerchant, $otherStore] = $this->makeTenant();

        $this->saveTab($otherMerchant, self::allSetTo('1'));
        $this->saveTab($this->merchant, self::allSetTo('0'));

        $this->assertTrue(
            RefundPolicy::allows(RefundPolicy::REQUIRE_INSPECTION, $otherStore->id),
            'A second store\'s save switched off the first store\'s policy.'
        );
        $this->assertFalse(RefundPolicy::allows(RefundPolicy::REQUIRE_INSPECTION, $this->store->id));

        $this->assertSame(
            0,
            (int) DB::table('order_refund_settings')->whereNull('store_id')->count(),
            'A refund policy row was written with no `store_id`: `RefundPolicy` refuses an empty '
            . 'store, but every Eloquent reader compiles `where(store_id, null)` to `IS NULL`, so '
            . 'such a row is one store\'s setting shown on every store with no resolvable store.'
        );
    }
}
