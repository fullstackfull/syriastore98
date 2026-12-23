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
 *
 * P1-SEC-98 THEN CLOSED THE `status` CELL OF THIS SAME LIST, and that changed this file's premise
 * in one way worth reading before editing it. `SafeMarketingAppointmentData` no longer APPENDS an
 * `editColumn` to `parent::dataTable()`: it REBUILDS the method, because the vendored `status`
 * closure emits the badge and the data as one string and there is nothing to escape without
 * re-emitting the markup. The cases here are unchanged and still pass -- `name` is escaped the same
 * way and the badge is still the module's -- but the pin case below now pins a rebuild rather than
 * an append, and `MarketingListStatusCellEscapingTest` holds the `status` evidence.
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
     * THE VENDORED LIST CLASS IS PINNED, because the host now re-emits its markup.
     *
     * The first form of this pin existed for a different reason, and the reason is worth keeping
     * because it is what P1-SEC-98 changed. `SafeMarketingAppointmentData` used to call
     * `parent::dataTable()` and declare no `rawColumns()` of its own, so `DataTableRawColumnsTest`
     * -- which keys on files that CALL `rawColumns(` -- never saw it; an independent review was
     * right that this bought simplicity by losing the ratchet, and this case was the replacement.
     * P1-SEC-98's `status` fix made the rebuild unavoidable (the vendored closure emits the badge
     * and the data as ONE string), so the subclass now declares the raw set and the ratchet holds
     * an entry with a reason for each of its cells again. BOTH pins are kept: that one is a
     * manifest the Unit suite enforces, this one is the drift alarm on the vendored bytes the host
     * copied.
     *
     * The hash alone says only "something changed", so this also pins the two STRUCTURAL FACTS the
     * subclass depends on:
     *
     *   - the vendored list still names `name` in its raw-column set, so escaping that cell is
     *     still necessary;
     *   - it still defines its own closure for `name`, so the rebuild is still a rebuild of
     *     something rather than the sole writer of a cell the module stopped formatting.
     *
     * The `status`-specific facts -- the badge's two class lists and its raw declaration -- are
     * pinned in `MarketingListStatusCellEscapingTest`, next to the code that re-emits them.
     *
     * A module update changes the hash and the build asks somebody to re-read all of it.
     */
    public function test_the_vendored_appointment_list_is_pinned_and_still_has_the_shape_the_subclass_assumes(): void
    {
        $path = base_path('packages/workdo/Marketing/src/DataTables/AppointmentDataTable.php');

        $this->assertFileExists($path);

        $source = str_replace("\r\n", "\n", (string) file_get_contents($path));

        $this->assertSame('d31303c7ff527b6522ab15d4a9e7ccd0dc93ccd3a45e68c687bcdf735c2da7ed', hash('sha256', $source),
            'The vendored AppointmentDataTable changed. App\\DataTables\\SafeMarketingAppointmentData REBUILDS its '
            . 'dataTable() and re-emits its badge markup and action view verbatim, and assumes two things about it '
            . '(below). Re-diff the two methods, re-check both facts, then update this hash -- do not update the hash '
            . 'first.');

        $this->assertMatchesRegularExpression('/\$rowColumn\s*=\s*\[\s*\x27name\x27\s*,/', $source,
            'The vendored list no longer declares `name` as its first raw column, so the premise of the override has changed.');
        $this->assertStringContainsString("editColumn('name'", $source,
            'The vendored list no longer defines its own closure for `name`, so the rebuild is no longer a rebuild of '
            . 'something: re-read what the module now does with that cell before keeping the host copy.');
    }

    /**
     * THE SECOND SINK ON THE SAME SCREEN, and the reason this finding was not closed by the
     * DataTable alone.
     *
     * `AppointmentController::get_appointment_data()` builds each calendar event's `title` as
     * `'(' . $stime . ' - ' . $etime . ') ' . $appointent->name . '-' . $appointent->getStoreName()`
     * and returns it as JSON. `marketing::appointments.index` feeds those events to FullCalendar
     * and, in `eventClick`, writes the title into the shared modal with
     * `$("#commanModel .modal-title").html(e.event.title)`. Every event carries a `url`, so
     * `e.el.href` is always defined and that branch always runs, and `#commanModel` is rendered by
     * the host `layouts/app.blade.php` on every route but `pos.index`. So the same anonymous
     * visitor's markup runs on one merchant click, on the very screen the DataTable fix was
     * written for.
     *
     * Both halves are vendored -- the controller builds the string, the view prints it -- so the
     * seam is the P1-SEC-75 override view, which Laravel's `loadViewsFrom($path, 'marketing')`
     * resolves from `resources/views/vendor/marketing/` BEFORE the module's own copy. The override
     * is a verbatim copy of it; this print, `.html(...)` to `.text(...)`, is the change THIS case
     * exists for, and `test_the_override_view_differs_from_the_vendored_one_only_in_the_named_expressions`
     * pins it alongside the three later design-system changes it names.
     */
    public function test_the_calendar_does_not_write_an_event_title_into_the_dom_as_html(): void
    {
        [$a, $storeA] = $this->arrange();

        $this->bookAsAnAnonymousVisitor($storeA, self::PAYLOAD);

        // PREMISE, and the reason the fix must be at the PRINT: the vendored handler really does
        // hand the browser the raw name inside `title`, and it cannot be edited.
        $json = $this->actingAs($a)->post('get_appointment_data', ['id' => $storeA->id]);

        $this->assertSame(200, $json->status(), 'PREMISE: the calendar feed did not answer 200.');
        $this->assertStringContainsString('<img', (string) $json->getContent(),
            'PREMISE: the calendar feed no longer carries the raw name, so this case is measuring nothing. '
            . 'Body: ' . substr((string) $json->getContent(), 0, 300));

        /*
         * THE FULL-PAGE RENDER LEAVES AN OUTPUT BUFFER OPEN, AND IT IS THE VENDORED RENDER'S, NOT
         * THIS TEST'S. Measured: `ob_get_level()` is 1 before, 1 after the calendar feed and 2
         * after this page request, so PHPUnit reports the case as RISKY -- "test code or tested
         * code did not close its own output buffers" -- for a leak in the module's own screen.
         * The HTTP request is kept because it is the reachability proof (it is what shows the
         * override view is the one the ROUTE renders), and the level is restored here so the case
         * reports on what it measures. Nothing is swallowed: the body is captured first.
         */
        $entryLevel = ob_get_level();
        $page = $this->actingAs($a)->get('appoinments');
        $html = (string) $page->getContent();

        while (ob_get_level() > $entryLevel) {
            ob_end_clean();
        }

        $this->assertSame(200, $page->status(), 'PREMISE: the appointments screen did not render.');

        $this->assertStringNotContainsString('.modal-title").html(e.event.title)', $html,
            "The appointments screen still writes the calendar event TITLE into the modal as HTML, and that "
            . "title carries an anonymous visitor's booking name verbatim. One merchant click runs it.");
        $this->assertStringContainsString('.modal-title").text(e.event.title)', $html,
            'The override view is not the one being rendered: Laravel resolved the module\'s own copy. '
            . 'An override that does not win is worse than none, because it reads as a fix.');
    }

    /**
     * P1-SEC-75 rule 1: an override view is a VERBATIM copy and a test pins it equal to the
     * vendored one except the changed expressions, so a module update FAILS the build instead of
     * silently serving the old markup.
     *
     * THE OVERRIDE NOW CHANGES FOUR EXPRESSIONS, NOT ONE, AND THE PIN NAMES EACH OF THEM.
     * ══════════════════════════════════════════════════════════════════════════════════════════
     * This method's name and its docblock both said "the print", singular, and that was true while
     * the security fix was the only reason the copy existed. It is no longer: the module's screen
     * renders through the HOST `layouts/app.blade.php`, so it inherits the host's
     * `<x-ss.breadcrumb>` and the host's design ratchets, and it was failing two of them.
     *
     *   - `Tests\Unit\Ui\BreadcrumbContractTest` (F151): the screen's `@section('breadcrumb')`
     *     carried Bootstrap's `breadcrumb-item`, whose `::before` injects its own `/` beside the
     *     component's pseudo-element — TWO separators — and whose colour is byte-identical in
     *     `style.css` and `style-dark.css`, measured at 3.35:1 on the dark page token.
     *   - `Tests\Unit\Ui\IconOnlyControlNameTest` (P2.5-DESIGN-J): `#applyfilter` and
     *     `#clearfilter` are icon-only and named themselves with `title` alone. Bootstrap's
     *     Tooltip moves `title` into `data-bs-original-title` and leaves `title` EMPTY, so both
     *     were announced as nothing.
     *
     * WHY THE FIX IS HERE AND NOT AN EXEMPTION. `BreadcrumbContractTest` exempts the two
     * verbatim-pinned Helpdesk views BY NAME, and one of them really does carry `breadcrumb-item`,
     * so exempting this path too was available and is what the convention literally says. It was
     * NOT taken, because it would record a rendered dark-mode contrast failure and two silently
     * unnamed controls as permanently acceptable in the merchant admin. P1-SEC-75 rule 1 pins the
     * copy "except the changed expressions" — plural — so carrying first-party changes is within
     * the rule; what the rule requires is that each one be NAMED here, which is what follows.
     *
     * AND THE PIN IS STRICTLY STRONGER THAN THE ONE IT REPLACES. The old form substituted once and
     * then asserted only that the result DIFFERED from the vendored source — a single `assertNotSame`
     * that one surviving substitution satisfies for all of them. Each expression is now required to
     * occur EXACTLY ONCE in the vendored file before it is substituted, so a module update that
     * moves, duplicates or removes any one of them fails here naming that expression, instead
     * of being absorbed by the others.
     */
    public function test_the_override_view_differs_from_the_vendored_one_only_in_the_named_expressions(): void
    {
        $vendored = base_path('packages/workdo/Marketing/src/resources/views/appointments/index.blade.php');
        $override = base_path('resources/views/vendor/marketing/appointments/index.blade.php');

        $this->assertFileExists($vendored);
        $this->assertFileExists($override);

        /* vendored expression => what the override deliberately says instead, and why. */
        $substitutions = [
            // P1-SEC-75: an anonymous visitor's booking name reaches this title verbatim.
            '$("#commanModel .modal-title").html(e.event.title);'
                => '$("#commanModel .modal-title").text(e.event.title);',
            // F151: the design system's breadcrumb item, so one separator and a per-theme token.
            '<li class="breadcrumb-item active" aria-current="page">{{ __(\'Appointments\') }}</li>'
                => '<li aria-current="page" class="ss-breadcrumb__item">{{ __(\'Appointments\') }}</li>',
            // P2.5-DESIGN-J: a name the Tooltip plugin cannot take away, translated like the title.
            'title="{{ __(\'Apply\') }}" id="applyfilter"'
                => 'title="{{ __(\'Apply\') }}" aria-label="{{ __(\'Apply\') }}" id="applyfilter"',
            'title="{{ __(\'Reset\') }}" id="clearfilter"'
                => 'title="{{ __(\'Reset\') }}" aria-label="{{ __(\'Reset\') }}" id="clearfilter"',
            /*
             * GAP-642 (fb852e105): a translation key with a TRAILING SPACE, which resolves in
             * neither `en.json` nor `ar.json` and so printed the raw English key on both locales.
             * Six of that sweep's 31 keys were trailing-space cases and this is the one in this
             * view. It is a substitution rather than an exemption: the loop below still asserts
             * the vendored side holds it exactly once, so a module update that reworded the line
             * fails here naming it.
             */
            '{{ __(\'This data is only for current month \') }}'
                => '{{ __(\'This data is only for current month\') }}',
            // The two fields' examples were typed past the translator.
            '$_GET[\'start_date\'] : \'\', [\'class\' => \'form-control \', \'placeholder\' => \'Select Date\']'
                => '$_GET[\'start_date\'] : \'\', [\'class\' => \'form-control \', \'placeholder\' => __(\'Select Date\')]',
            '$_GET[\'end_date\'] : \'\', [\'class\' => \'form-control \', \'placeholder\' => \'Select Date\']'
                => '$_GET[\'end_date\'] : \'\', [\'class\' => \'form-control \', \'placeholder\' => __(\'Select Date\')]',
        ];

        $expected = (string) file_get_contents($vendored);

        foreach ($substitutions as $from => $to) {
            $this->assertSame(1, substr_count($expected, $from),
                'The vendored view no longer contains exactly one `' . $from . '`, so that '
                . 'substitution matched nothing (or matched twice) and the comparison below would '
                . 'be vacuous for it. Re-read the module\'s copy and re-apply the change.');

            $expected = str_replace($from, $to, $expected);
        }

        $this->assertSame($expected, (string) file_get_contents($override),
            'The override view is no longer the vendored file with ONLY the named expressions '
            . 'changed. Either the module was updated (re-copy it and re-apply each change above) '
            . 'or the override has drifted.');
    }

    /**
     * The module's OWN markup must survive. Escaping the data by escaping the whole cell would
     * break the badge, and this is the assertion that tells the two apart.
     *
     * KEPT UNCHANGED THROUGH P1-SEC-98, and the review's claim that it would stand in that fix's
     * way is REFUTED BY EXECUTION. It was said to *pin* this cell as markup, so escaping the data
     * inside it would read as a regression. It does not: it asserts the BADGE's own markup is
     * present (`<span`) and not escaped (`&lt;span`), which says nothing about the data inside. The
     * badge is now rebuilt in the host subclass with `e(ucFirst($row->status))` inside it, and this
     * case passes unaltered -- measured, not argued. It is a control on the module's markup, which
     * is what it was written for.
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
