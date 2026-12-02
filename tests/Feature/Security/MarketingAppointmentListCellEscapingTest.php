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
 * P1-SEC-96 -- THE APPOINTMENT LIST PRINTS THE BOOKER'S NAME AS MARKUP, AND AN ANONYMOUS VISITOR
 * WRITES IT.
 *
 * Found by finishing the authenticated-route inventory of the three vendored marketing modules
 * (`P05-09`'s residual): `GET appoinments` is one of the 32 Marketing routes no manifest table
 * covered, and reading what it renders led to its DataTable rather than to an ownership question.
 *
 * `Workdo\Marketing\DataTables\AppointmentDataTable::dataTable()` (vendored, not edited) ends
 *
 *     $rowColumn = ['name', 'status'];  ...  return $dataTable->rawColumns($rowColumn);
 *
 * with `editColumn('name', fn ($row) => ucfirst($row->name))`. A yajra column that IS named in
 * `rawColumns()` is printed unescaped, so `appointment_deatails.name` reaches the merchant's
 * browser as markup -- the P1-SEC-80 class, one module further on.
 *
 * WHO WRITES THAT COLUMN IS WHAT MAKES IT A FINDING RATHER THAN HARDENING. `AppointmentDeatail`'s
 * `name` is written by the PUBLIC booking form: `appoinments/store/{slug}` is classified
 * `storefront` in `ModuleRouteManifest::ANONYMOUS_BY_DESIGN`, `AppointmentController::store()`
 * validates nothing, and `created_by` is taken from the store, so the row lands in exactly the list
 * the merchant opens. The booker is a visitor with no account.
 *
 * The fix is host-side (packages/workdo/ is not edited) and is the P1-SEC-75 vehicle: the
 * controller type-hints the module's DataTable, so `AppServiceProvider` binds
 * `App\DataTables\SafeMarketingAppointmentData` over it. Only the DATA is escaped -- the structure,
 * the column set, `rawColumns` and the status badge's markup stay the vendored ones, and a case
 * below asserts the badge is still rendered as markup so that escaping the data cannot quietly
 * escape the module's own HTML.
 */
final class MarketingAppointmentListCellEscapingTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** Markup that is inert in text and a script in HTML; the `"` would also break out of an attribute. */
    private const PAYLOAD = '<img src=x onerror="alert(1)">Booker';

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

        $this->assertTrue(Schema::hasTable('appointment_deatails'),
            'PREMISE: the module table is absent, so nothing below would be measuring the list.');
    }

    private function entitle(User $owner): void
    {
        DB::table('user_active_modules')->insert([
            'user_id' => $owner->id, 'module' => 'Marketing',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->app->forgetInstance('lynomia.activated_modules.owner.' . $owner->id);

        $this->assertContains('Marketing', ActivatedModule($owner->id),
            'PREMISE: without the entitlement PlanModuleCheck refuses the list request.');
    }

    /** @return array{0: User, 1: Store} */
    private function arrange(): array
    {
        $this->enableMarketing();

        [$a, $storeA] = $this->makeTenant();

        $this->grantPermission($a, 'Manage Appointment');
        $this->entitle($a);

        return [User::find($a->id), $storeA];
    }

    /**
     * The booking an ANONYMOUS visitor makes, through the module's own public route.
     *
     * Not an insert: "a visitor can store this" is half the finding, and an insert would assert it
     * by assuming it.
     */
    private function bookAsAnAnonymousVisitor(Store $store, string $name): void
    {
        $this->post('appoinments/store/' . $store->slug, [
            'slug' => $store->slug,
            'business_id' => $store->id,
            'name' => $name,
            'email' => 'visitor@example.test',
            'phone' => '0912345678',
            'date' => now()->toDateString(),
            'time' => '10:00 - 11:00',
        ]);

        $this->assertSame($name,
            (string) DB::table('appointment_deatails')->where('store_id', $store->id)->value('name'),
            'PREMISE: the public booking route did not store the name as sent, so the list below is '
            . 'not being asked about visitor-written text.');
    }

    /** The list's own JSON, which is what the merchant's browser renders. */
    private function listAsTheMerchant(User $a): array
    {
        $response = $this->actingAs($a)->get('appoinments?draw=1&start=0&length=100', [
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

    public function test_the_appointment_list_does_not_print_a_visitors_name_as_markup(): void
    {
        [$a, $storeA] = $this->arrange();

        $this->bookAsAnAnonymousVisitor($storeA, self::PAYLOAD);

        $rows = $this->listAsTheMerchant($a);
        $name = (string) ($rows[0]['name'] ?? '');

        $this->assertStringNotContainsString('<img', $name,
            "The appointment list printed an ANONYMOUS VISITOR's booking name as MARKUP: "
            . "AppointmentDataTable names `name` in rawColumns() and editColumn('name') returns "
            . 'ucfirst($row->name) unescaped. Cell: ' . $name);
        // PIN THE PROPERTY, NOT A PHRASE (skill §5.8). The first version of this case asserted the
        // cell did not contain `onerror`, which FAILS against the correct answer: `&lt;img src=x
        // onerror=&quot;alert(1)&quot;&gt;` is inert text that still spells the word. The vendored
        // cell is `ucfirst($row->name)` with no markup of its own, so the property that must hold is
        // that the cell carries no tag delimiter and no raw quote at all.
        $this->assertStringNotContainsString('<', $name, 'The cell still carries a raw tag delimiter.');
        $this->assertStringNotContainsString('"', $name, 'The cell still carries a raw quote, which can break out of an attribute.');

        // The text must still be THERE -- a cell emptied by the fix would pass the two assertions above.
        $this->assertStringContainsString('&lt;img', $name,
            'The name was not escaped but removed: the merchant can no longer read who booked.');
        $this->assertStringContainsString('Booker', $name, 'The booker\'s actual name is missing from the cell.');
    }

    /**
     * The module's OWN markup must survive. Escaping the data by escaping the whole cell would
     * break the badge, and this is the assertion that tells the two apart.
     */
    public function test_the_status_badge_is_still_rendered_as_markup(): void
    {
        [$a, $storeA] = $this->arrange();

        $this->bookAsAnAnonymousVisitor($storeA, 'Plain Booker');

        $rows = $this->listAsTheMerchant($a);
        $status = (string) ($rows[0]['status'] ?? '');

        $this->assertStringContainsString('<span', $status,
            'The status badge is no longer markup: the vendored cell has been escaped along with the data.');
        $this->assertStringNotContainsString('&lt;span', $status, 'The badge markup was escaped.');
    }
}
