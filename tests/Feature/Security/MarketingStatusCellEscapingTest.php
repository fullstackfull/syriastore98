<?php

namespace Tests\Feature\Security;

use App\Models\AddOnManager;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P1-SEC-98 -- `status` IS A RAW LIST CELL ON TWO MARKETING LISTS AND IS WRITTEN UNVALIDATED FROM
 * THE REQUEST.
 * =============================================================================================
 *
 * Found by an independent review of P1-SEC-96, whose fix escaped `name` on the appointment list and
 * deliberately left `status` alone. THE SENTENCE THAT LICENSED THAT WAS WRONG, and the queue's own
 * wording for the sibling list was wrong in the same way: it called `MarketingContactDataTable`
 * clean because `status` and `action` are "module-built markup". The module builds markup *around*
 * an unescaped, request-written string.
 *
 * | list | raw cell | writer | column |
 * |---|---|---|---|
 * | `AppointmentDataTable` | `rawColumns(['name', 'status', 'action'])` | `AppointmentController::note_store()`: `$appointment->status = $request->status`, behind `Edit Appointment` alone | `appointment_deatails.status`, `string` |
 * | `MarketingContactDataTable` | `rawColumns(['status', 'action'])` | `Workdo\Marketing\app\Http\Controllers\ContactController::note_store()`: `$contacts->status = $request->status`, behind `Edit Marketing Contact` alone | `marketing_contacts.status`, `string` |
 *
 * Neither writer validates and neither column is an enum, so the stored value is whatever was
 * posted. The reader is the merchant and their colleagues: the staff-to-owner direction P1-SEC-80
 * round 3 established as real.
 *
 * BOTH WRITES GO THROUGH THE MODULE'S OWN ROUTE HERE, not through an insert. "A holder of one edit
 * permission can store this" is half the finding, and an insert would assert it by assuming it.
 *
 * THE FIX IS HOST-SIDE (`packages/workdo/` is not edited) and is the P1-SEC-75 vehicle: both
 * controllers type-hint the module's DataTable, so `AppServiceProvider` binds
 * `App\DataTables\SafeMarketingAppointmentData` and `App\DataTables\SafeMarketingContactData` over
 * them. The badge is REBUILT rather than escaped in place -- the vendored closure returns the
 * `<span>` and the data as one string, so there is nothing to escape without re-emitting the markup
 * -- and `App\DataTables\Concerns\RebuildsMarketingStatusBadge` holds the one copy of it, because
 * the markup is identical in both vendored files and two copies of it is the duplication hazard
 * `ComparesRowOwnership` exists to record.
 *
 * A case per list asserts the badge is STILL rendered as markup, so escaping the data cannot quietly
 * escape the module's own HTML; and a case per list pins the vendored file, because a subclass that
 * calls `parent::dataTable()` declares no `rawColumns()` of its own and is therefore invisible to
 * `DataTableRawColumnsTest`, which keys on files that CALL `rawColumns(`.
 *
 * THE WRITE SIDE IS DELIBERATELY NOT VALIDATED, and the reason is the project's own rule rather than
 * convenience. `CLAUDE.md`'s P1-SEC-80 round 3 entry: validate where it is PRINTED, not only where
 * it is written -- other handlers write the same table and rows exist from before any rule. A write
 * rule would also change what a shipped merchant surface accepts (the module's own form posts
 * `pending` and `completed`, but nothing says those are the only values in a live table), which is
 * not a change to make from here. Escaping at the sink closes it for every row however it was
 * written.
 */
final class MarketingStatusCellEscapingTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** Markup that is inert as text and a script in HTML; the `"` would also break out of the badge's own class attribute. */
    private const PAYLOAD = '<img src=x onerror="alert(1)">Done';

    private function enableMarketing(): void
    {
        AddOnManager::create([
            'module' => 'Marketing', 'name' => 'Marketing',
            'monthly_price' => 0, 'yearly_price' => 0,
            'is_enable' => 1, 'package_name' => 'marketing',
        ]);

        Cache::flush();

        $provider = new \App\Providers\PackageServiceProvider($this->app);
        $loadAddons = new \ReflectionMethod($provider, 'loadAddons');
        $loadAddons->setAccessible(true);
        $loadAddons->invoke($provider, ['Marketing']);

        foreach (glob(base_path('packages/workdo/Marketing/src/database/migrations/*.php')) ?: [] as $file) {
            (require $file)->up();
        }

        $this->assertTrue(Schema::hasTable('appointment_deatails'), 'PREMISE: the appointment table is absent.');
        $this->assertTrue(Schema::hasTable('marketing_contacts'), 'PREMISE: the contact table is absent.');
    }

    private function entitle(User $owner): void
    {
        DB::table('user_active_modules')->insert([
            'user_id' => $owner->id, 'module' => 'Marketing',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->app->forgetInstance('lynomia.activated_modules.owner.' . $owner->id);

        $this->assertContains('Marketing', ActivatedModule($owner->id),
            'PREMISE: without the entitlement PlanModuleCheck refuses every request below.');
    }

    /** @return array{0: User, 1: Store} */
    private function arrange(): array
    {
        $this->enableMarketing();

        [$a, $storeA] = $this->makeTenant();

        foreach (['Manage Appointment', 'Edit Appointment', 'Manage Marketing Contact', 'Edit Marketing Contact'] as $p) {
            $this->grantPermission($a, $p);
        }

        $this->entitle($a);

        $a = User::find($a->id);

        // Both vendored queries scope on `current_store`, so a caller whose current store is not this
        // one would see an empty list and every cell assertion would pass for the wrong reason.
        $this->assertSame((int) $storeA->id, (int) getCurrentStore($a->id),
            'PREMISE: the caller does not resolve to the store the rows below are written into.');

        return [$a, $storeA];
    }

    /**
     * An appointment row, created through the module's own PUBLIC booking route.
     *
     * `AppointmentDataTable::query()` scopes on `created_by = $user->id` (the caller's OWN id, not
     * `creatorId()`), and the public route sets `created_by` from the store, so the premise that the
     * row is in the merchant's list is asserted rather than assumed.
     */
    private function bookAnAppointment(User $a, Store $store): int
    {
        $this->post('appoinments/store/' . $store->slug, [
            'slug' => $store->slug,
            'business_id' => $store->id,
            'name' => 'Visitor',
            'email' => 'visitor@example.test',
            'phone' => '0912345678',
            'date' => now()->toDateString(),
            'time' => '10:00 - 11:00',
        ]);

        $row = DB::table('appointment_deatails')->where('store_id', $store->id)->first(['id', 'created_by', 'status']);

        $this->assertNotNull($row, 'PREMISE: the public booking route stored no appointment row.');
        $this->assertSame((int) $a->id, (int) $row->created_by,
            "PREMISE: the row's created_by is not the caller's id, so AppointmentDataTable::query() "
            . 'would not return it and no cell would be measured.');
        $this->assertSame('pending', (string) $row->status, 'PREMISE: the row did not start at the default status.');

        return (int) $row->id;
    }

    private function createAContact(User $a, Store $store): int
    {
        DB::table('marketing_contacts')->insert([
            'store_id' => $store->id,
            'name' => 'Visitor',
            'email' => 'visitor@example.test',
            'phone' => '0912345678',
            'message' => 'hello',
            'status' => 'pending',
            'created_by' => $a->creatorId(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        if (class_exists(\Workdo\Marketing\app\Models\MarketingContact::class)) {
            (new \Workdo\Marketing\app\Models\MarketingContact)->flushCache();
        }

        $row = DB::table('marketing_contacts')->where('store_id', $store->id)->first(['id', 'created_by']);

        $this->assertNotNull($row, 'PREMISE: no contact row was written.');
        $this->assertSame((int) $a->creatorId(), (int) $row->created_by,
            "PREMISE: the row's created_by is not the caller's creatorId(), so MarketingContactDataTable::query() "
            . 'would not return it.');

        return (int) $row->id;
    }

    /**
     * Write the status through the MODULE'S OWN writer, and assert it really stored what was posted.
     *
     * That assertion is the finding's first half: `note_store()` assigns `$request->status` with no
     * validation into a column that is not an enum.
     */
    private function writeStatusThroughTheProduct(User $a, string $route, int $id, string $table, string $status): void
    {
        $this->actingAs($a)->post($route . '/' . $id, ['status' => $status, 'note' => 'n']);

        $stored = (string) DB::table($table)->where('id', $id)->value('status');

        $this->assertSame($status, $stored,
            "PREMISE AND HALF THE FINDING: the module's own writer did not store the posted status verbatim, "
            . "so the list below is not being asked about request-written text. Stored: {$stored}");
    }

    /** A list's own JSON, which is what the merchant's browser renders. */
    private function listAsTheMerchant(User $a, string $uri): array
    {
        $response = $this->actingAs($a)->get($uri . '?draw=1&start=0&length=100', [
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'application/json',
        ]);

        $this->assertSame(200, $response->status(),
            'PREMISE: the list did not answer 200, so no cell was measured. Body: '
            . substr((string) $response->getContent(), 0, 300));

        $json = json_decode((string) $response->getContent(), true);

        $this->assertIsArray($json['data'] ?? null, 'PREMISE: the list returned no data array.');
        $this->assertNotSame([], $json['data'], 'PREMISE: the list returned no rows, so no cell was measured.');

        return $json['data'];
    }

    /**
     * The properties the cell must have, named one by one so a failure says which half broke.
     *
     * PIN THE PROPERTY, NOT A PHRASE. The appointment suite records the lesson: a case asserting the
     * cell does not contain `onerror` FAILS against the correct answer, because
     * `&lt;img src=x onerror=&quot;...&quot;&gt;` is inert text that still spells the word. What must
     * hold is that the badge's OWN markup is there and the DATA inside it carries no delimiter.
     */
    private function assertTheBadgeIsMarkupAndTheLabelIsText(string $cell, string $list): void
    {
        $this->assertStringContainsString('<span', $cell,
            "{$list}: the badge is no longer rendered as markup. The fix must escape the DATA, not the module's "
            . 'own HTML -- a cell that prints `&lt;span` is a different regression. Cell: ' . $cell);
        $this->assertStringContainsString('badge', $cell, "{$list}: the vendored badge class is gone from the cell.");

        // What is left after the badge's own two tags is the label, and it must carry no delimiter at all.
        $label = (string) preg_replace('#^<span class="[^"]*">|</span>$#', '', $cell);

        $this->assertStringNotContainsString('<', $label,
            "{$list}: the status LABEL still carries a raw tag delimiter, so a holder of one edit permission "
            . 'chose markup their colleagues render. Label: ' . $label);
        $this->assertStringNotContainsString('"', $label,
            "{$list}: the status label still carries a raw quote, which can break out of the badge's own class "
            . 'attribute. Label: ' . $label);

        $this->assertStringContainsString('&lt;img', $label,
            "{$list}: the status was not escaped but removed or replaced -- the two assertions above would pass "
            . 'on an empty label. Label: ' . $label);
        $this->assertStringContainsString('Done', $label, "{$list}: the status text itself is missing from the cell.");
    }

    public function test_the_appointment_list_does_not_print_a_request_written_status_as_markup(): void
    {
        [$a, $storeA] = $this->arrange();

        $id = $this->bookAnAppointment($a, $storeA);
        $this->writeStatusThroughTheProduct($a, 'appointment-note-store', $id, 'appointment_deatails', self::PAYLOAD);

        $rows = $this->listAsTheMerchant($a, 'appoinments');

        $this->assertTheBadgeIsMarkupAndTheLabelIsText((string) ($rows[0]['status'] ?? ''), 'appointment list');
    }

    public function test_the_contact_list_does_not_print_a_request_written_status_as_markup(): void
    {
        [$a, $storeA] = $this->arrange();

        $id = $this->createAContact($a, $storeA);
        $this->writeStatusThroughTheProduct($a, 'contact-note-store', $id, 'marketing_contacts', self::PAYLOAD);

        $rows = $this->listAsTheMerchant($a, 'marketing/contacts');

        $this->assertTheBadgeIsMarkupAndTheLabelIsText((string) ($rows[0]['status'] ?? ''), 'contact list');
    }

    /**
     * THE ORDINARY VALUE STILL RENDERS THE WAY THE MODULE RENDERS IT, in both branches.
     *
     * The badge is REBUILT by the subclass, so the branch and the classes are a copy of the vendored
     * ones and could drift from them. `pending` takes the warning branch and anything else the
     * primary one; both are asserted, because a rebuilt badge that always took one branch would pass
     * every escaping case above.
     */
    public function test_the_rebuilt_badge_keeps_the_vendored_classes_in_both_branches(): void
    {
        [$a, $storeA] = $this->arrange();

        $id = $this->createAContact($a, $storeA);

        $rows = $this->listAsTheMerchant($a, 'marketing/contacts');
        $pending = (string) ($rows[0]['status'] ?? '');

        $this->assertStringContainsString('bg-warning', $pending,
            'The `pending` branch no longer renders the vendored warning badge. Cell: ' . $pending);
        $this->assertStringContainsString('Pending', $pending, 'The label is no longer ucfirst()ed. Cell: ' . $pending);

        $this->writeStatusThroughTheProduct($a, 'contact-note-store', $id, 'marketing_contacts', 'completed');

        $rows = $this->listAsTheMerchant($a, 'marketing/contacts');
        $completed = (string) ($rows[0]['status'] ?? '');

        $this->assertStringContainsString('bg-primary', $completed,
            'The non-pending branch no longer renders the vendored primary badge. Cell: ' . $completed);
        $this->assertStringNotContainsString('bg-warning', $completed,
            'Both branches render the warning badge, so the rebuilt badge is not branching at all.');
        $this->assertStringContainsString('Completed', $completed, 'The label is no longer ucfirst()ed. Cell: ' . $completed);
    }

    /**
     * BOTH VENDORED LISTS ARE PINNED, because each subclass calls `parent::dataTable()` and declares
     * no `rawColumns()` of its own, so `DataTableRawColumnsTest` -- which keys on files that CALL
     * `rawColumns(` -- never sees either of them.
     *
     * A hash alone says only "something changed", so the two STRUCTURAL FACTS each subclass depends
     * on are asserted as well: the vendored list still names `status` in its raw set (so escaping it
     * is still necessary), and it still defines its own closure for `status` (so the appended
     * `editColumn` is still the LAST writer rather than the only one).
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function vendoredLists(): array
    {
        return [
            'appointment' => [
                'packages/workdo/Marketing/src/DataTables/AppointmentDataTable.php',
                'd31303c7ff527b6522ab15d4a9e7ccd0dc93ccd3a45e68c687bcdf735c2da7ed',
            ],
            'contact' => [
                'packages/workdo/Marketing/src/DataTables/MarketingContactDataTable.php',
                '25455644873e6b9081eca8232629596b9cd4fb5e1d1d708d3c69cb490f1930cd',
            ],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('vendoredLists')]
    public function test_the_vendored_list_is_pinned_and_still_has_the_shape_the_subclass_assumes(string $path, string $hash): void
    {
        $full = base_path($path);

        $this->assertFileExists($full);

        $source = str_replace("\r\n", "\n", (string) file_get_contents($full));

        $this->assertSame($hash, hash('sha256', $source),
            "{$path} changed. The bound subclass appends an editColumn() for `status` and assumes two things "
            . 'about this file (below). Re-read it, re-check both, then update this hash -- do not update the '
            . 'hash first.');

        $this->assertMatchesRegularExpression('/\$rowColumn\s*=\s*\[[^\]]*\x27status\x27/', $source,
            "{$path} no longer declares `status` as a raw column, so the premise of the override has changed.");
        $this->assertStringContainsString("editColumn('status'", $source,
            "{$path} no longer defines its own closure for `status`; the subclass assumes it is appending AFTER one.");
        $this->assertStringContainsString("ucFirst(", $source,
            "{$path} no longer interpolates the status through ucFirst(), so the rebuilt badge's label may no "
            . 'longer match what the module would have printed.');
    }

    /**
     * THE BINDINGS ARE REALLY IN PLACE, in both directions.
     *
     * A subclass nothing resolves is the failure mode P1-SEC-75 rule 2 records in another form: the
     * class exists, the suite that drives the ROUTE passes because of it, and a dropped binding would
     * be invisible to a unit test of the subclass itself.
     */
    public function test_the_container_hands_the_controllers_the_escaping_subclasses(): void
    {
        $this->enableMarketing();

        $this->assertInstanceOf(
            \App\DataTables\SafeMarketingAppointmentData::class,
            app(\Workdo\Marketing\DataTables\AppointmentDataTable::class),
            'The appointment list binding is gone, so the controller is handed the vendored class again.'
        );

        $this->assertInstanceOf(
            \App\DataTables\SafeMarketingContactData::class,
            app(\Workdo\Marketing\DataTables\MarketingContactDataTable::class),
            'The contact list binding is gone, so the controller is handed the vendored class again.'
        );
    }
}
