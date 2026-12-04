<?php

namespace Tests\Feature\Security;

use App\Models\AddOnManager;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\StripsSourceComments;

/**
 * P1-SEC-98 -- `status` IS A RAW LIST CELL ON TWO MARKETING LISTS AND IS WRITTEN UNVALIDATED FROM
 * THE REQUEST.
 *
 * Found by an independent review of P1-SEC-96, whose fix escaped `name` on the appointment list and
 * deliberately left `status` alone. The sentence that licensed that was wrong. It said the cell is
 * "markup the module builds" -- and so it is, but the module builds markup AROUND an unescaped
 * request-written string:
 *
 *     ->editColumn('status', function (AppointmentDeatail $appointmentDetails) {
 *         if ($appointmentDetails->status == "pending") {
 *             $html = '<span class="badge ... bg-warning bg-info ...">' . ucFirst($appointmentDetails->status) . '</span>';
 *         } else {
 *             $html = '<span class="badge ... bg-primary ...">'  . ucFirst($appointmentDetails->status) . '</span>';
 *         }
 *         return $html;
 *     })
 *
 * with `status` named in `rawColumns()`. `MarketingContactDataTable` has the identical closure and
 * the identical raw declaration. The writers are
 * `Workdo\Marketing\app\Http\Controllers\AppointmentController::note_store()`
 * (`$appointment->status = $request->status`, behind `Edit Appointment` alone) and
 * `Workdo\Marketing\app\Http\Controllers\ContactController::note_store()`
 * (`$contacts->status = $request->status`, behind `Edit Marketing Contact` alone). Both are spelled
 * in FULL because the host has a `ContactController` of its own and a bare citation resolves to
 * THAT class, which has no such method -- `CitedMethodsExistTest` reported exactly that against the
 * first draft of this docblock, which is the citation ratchet doing its job on a real ambiguity.
 * NEITHER
 * VALIDATES, AND NEITHER COLUMN IS AN ENUM -- both migrations declare `string('status')
 * ->default('pending')`, so any byte the request carries is stored and then printed as markup.
 *
 * SEVERITY S3 MEDIUM, within-tenant: it takes an edit permission on the caller's own tenant's row,
 * and the readers are the merchant and their colleagues -- the staff-to-owner direction P1-SEC-80
 * round 3 established as real. The appointment list's own query is
 * `where('created_by', $user->id)`, so the owner reads what their staff wrote; the contact list's is
 * `where('created_by', auth()->user()->creatorId())`, which is the whole tenant.
 *
 * WHY THE FIX IS A REBUILD AND NOT ANOTHER APPENDED `editColumn`. The vendored closure produces the
 * `<span>` and the data in ONE string, so there is nothing to escape without re-emitting the
 * markup. That is the `SafeHelpdeskData` mechanism (P1-SEC-75): `dataTable()` is rebuilt in the
 * bound subclass, the markup stays byte-for-byte the module's, the DATA goes through `e()`, and the
 * subclass declares the vendored `rawColumns` SET so `DataTableRawColumnsTest` -- which keys on
 * files that CALL `rawColumns(` -- holds an entry with a reason for every cell it rebuilds.
 * `packages/workdo/` is not edited.
 *
 * THE ORACLE IS THE CELL'S DOM, NOT A SUBSTRING, and here that is forced rather than stylistic. The
 * `name` case next door can assert "this cell carries no raw `<` and no raw `"`" because the
 * vendored cell is `ucfirst($row->name)` with no markup of its own. THAT PROPERTY IS FALSE AGAINST
 * THE CORRECT ANSWER HERE: the badge the fix keeps carries a raw `<`, a raw `>` and two raw `"` of
 * its own. So each case below reads the cell as a browser does -- the ELEMENTS it builds and the
 * TEXT inside them -- and the refusal is that the cell builds the module's one `span` and nothing
 * else, with the stored bytes present as text.
 *
 * THE STRIP IS ACCOUNTED FOR, NOT ASSUMED AWAY. `XSS::handle()` deletes `&lt;`, `&gt;`, `javascript`
 * and `alert` from every non-credential request value, so a probe that spelled any of them would be
 * eaten and the hole would look closed. Every payload below therefore contains none of those four
 * substrings (`prompt(` carries the demonstration instead), and each planting helper asserts the
 * stored bytes are IDENTICAL to the bytes it meant to store. If that premise ever fails, the cases
 * that follow it are not measuring a stored payload and say so.
 *
 * WHERE THE PAYLOAD COMES FROM, AND WHY IT CHANGED ON 2026-12-04. Until `P1-SEC-101` was closed,
 * every case here planted its payload THROUGH the real note route, because the writer accepted any
 * bytes and `writeStatus()`'s own docblock argued that an insert "would assert it by assuming it".
 * That argument belonged to the WRITER finding. `P1-SEC-101`'s route-level rule
 * (`App\Http\Middleware\ModuleAdministrativeValueGuard`) now refuses a status outside the
 * product's own `pending`/`completed` pair, so the route can no longer plant an out-of-set value --
 * which is the point of that fix and not a regression here. The SINK's property is "a stored value
 * reaches the cell escaped", and the provenance of the stored value is not part of it: a row left
 * polluted by this defect before the rule landed, or by an import, is exactly what `plantStatus()`
 * models. The *reachability* half now lives where it belongs, in
 * {@see test_a_status_no_screen_offers_is_refused_and_the_two_the_screens_offer_are_not}, which
 * asserts the route refuses it. `writeStatus()` is kept and still drives the real route for the two
 * values the screens DO offer, so the positive control is unchanged.
 */
final class MarketingListStatusCellEscapingTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    /**
     * A status that is markup in HTML and inert as text.
     *
     * CHOSEN AGAINST `XSS::STRIPPED_SUBSTRINGS` (`&lt;`, `&gt;`, `javascript`, `alert`): it spells
     * none of them, and `htmlspecialchars_decode()` -- which the middleware runs FIRST -- has
     * nothing to decode in it, so it reaches the column byte-for-byte whether or not a route in the
     * chain carries `xss`. A probe built on `alert(1)` would arrive as `(1)`, the cell would hold no
     * handler, and the hole would read as closed.
     *
     * THAT REASONING NO LONGER BINDS AND THE CHOICE IS KEPT ANYWAY (2026-12-04). `plantStatus()`
     * writes this value with `DB::table()->update()`, so `XSS::handle()` is not in its path at all
     * and the strip cannot eat it whatever it spells. The constraint is retained because it costs
     * nothing and because `writeStatus()` -- which DOES post through the route -- is still used in
     * this file: a payload that only works when planted would quietly stop being usable there.
     */
    private const PAYLOAD = '<img src=x onerror="prompt(1)">Contacted';

    /**
     * THE SAME SHAPE SPELLING ONE OF THE STRIPPED NEEDLES IN ANOTHER CASE.
     *
     * `XSS::handle()` strips with `str_replace()`, which is CASE-SENSITIVE -- recorded as a defect
     * in its own right (`GAP-370`/`J43`). So this probe spells `ALERT`, which the sweep would
     * delete if it were spelled `alert`, and it reaches the column whole. It is a SECOND probe
     * rather than the primary one on purpose: a test whose payload depends on that case-sensitivity
     * would silently stop measuring anything the day `GAP-370` is fixed, which is the "passes for
     * the wrong reason" trap this project keeps hitting. `PAYLOAD` above spells none of the four
     * needles in any case, so it survives whether `GAP-370` is open or closed.
     *
     * **AND THE CASE-SENSITIVITY RATIONALE IS NOW HISTORICAL, SAID SO RATHER THAN LEFT STANDING
     * (2026-12-04).** Since `P1-SEC-101` closed, this value is PLANTED with `DB::table()->update()`
     * and never travels through `XSS::handle()`, so "the sweep would delete it if it were spelled
     * `alert`" is no longer what makes it reach the column -- the direct write is. What the constant
     * still earns its place for is unchanged and is the reason it is kept: a SECOND payload shape
     * through the same sink, so the escaping is not asserted against one string. The paragraph above
     * is left as the record of why this spelling was chosen.
     */
    private const PAYLOAD_IN_ANOTHER_CASE = '<svg onload="ALERT(1)">Contacted';

    /**
     * The module, loaded through the PRODUCTION loader.
     *
     * No WorkDo module loads in any test run unless an `add_on_managers` row exists, and
     * `loadDynamicAddons()` has no `is_enable` predicate, so without this the module's routes do
     * not exist at all and every assertion below would be made about a 404.
     */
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

        foreach (['appointment_deatails', 'marketing_contacts'] as $table) {
            $this->assertTrue(Schema::hasTable($table),
                'PREMISE: `' . $table . '` is absent, so the module did not load and nothing below '
                . 'would be measuring a list.');
        }
    }

    /**
     * THE PLAN ENTITLEMENT. `PlanModuleCheck` refuses every route in the module's group without a
     * `user_active_modules` row for the OWNER, and the lookup is memoised in a container `scoped()`
     * binding, so the row has to exist before the request that reads it.
     */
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

    /** @return array{0: User, 1: Store} a merchant owner who may open and annotate both lists */
    private function arrange(): array
    {
        $this->enableMarketing();

        [$owner, $store] = $this->makeTenant();

        foreach ([
            'Manage Appointment', 'Edit Appointment',
            'Manage Marketing Contact', 'Edit Marketing Contact',
        ] as $permission) {
            $this->grantPermission($owner, $permission);
        }

        $this->entitle($owner);

        return [User::find($owner->id), $store];
    }

    // ------------------------------------------------------------------------------------------
    //  THE ROWS, EACH WRITTEN THROUGH THE ROUTE THAT REALLY WRITES IT
    // ------------------------------------------------------------------------------------------

    /** A booking, through the module's own PUBLIC route -- so `status` is the column's own default. */
    private function bookAppointment(Store $store): int
    {
        $this->post('appoinments/store/' . $store->slug, [
            'slug' => $store->slug,
            'business_id' => $store->id,
            'name' => 'Ordinary Booker',
            'email' => 'visitor@example.test',
            'phone' => '0912345678',
            'date' => now()->toDateString(),
            'time' => '10:00 - 11:00',
        ]);

        $id = (int) DB::table('appointment_deatails')->where('store_id', $store->id)->value('id');

        $this->assertGreaterThan(0, $id, 'PREMISE: the public booking route stored no appointment.');
        $this->assertSame('pending', (string) DB::table('appointment_deatails')->where('id', $id)->value('status'),
            'PREMISE: a fresh booking is not `pending`, so the badge control below is testing the '
            . 'wrong branch of the vendored closure.');

        return $id;
    }

    /** A contact, through the module's own PUBLIC form -- same reason. */
    private function submitContact(Store $store): int
    {
        $this->post('marketing/contacts/store/' . $store->slug, [
            'slug' => $store->slug,
            'business_id' => $store->id,
            'name' => 'Ordinary Caller',
            'email' => 'caller@example.test',
            'phone' => '0912345678',
            'message' => 'an ordinary message',
        ]);

        $id = (int) DB::table('marketing_contacts')->where('store_id', $store->id)->value('id');

        $this->assertGreaterThan(0, $id, 'PREMISE: the public contact form stored no row.');
        $this->assertSame('pending', (string) DB::table('marketing_contacts')->where('id', $id)->value('status'),
            'PREMISE: a fresh contact is not `pending`, so the badge control below is testing the '
            . 'wrong branch of the vendored closure.');

        return $id;
    }

    /**
     * WRITE `status` THROUGH THE REAL ROUTE, and assert the column holds exactly what was posted.
     *
     * Not an insert: "the request chooses this string" is the whole finding, and an insert would
     * assert it by assuming it. The equality assertion is where `XSS::handle()`'s strip is
     * accounted for -- if any middleware on the chain rewrites the value, this premise fails rather
     * than the cases below passing because the probe was eaten.
     */
    private function writeStatus(User $owner, string $uri, string $table, int $id, string $status): void
    {
        $this->actingAs($owner)->post($uri . '/' . $id, ['status' => $status, 'note' => 'a note']);

        $stored = (string) DB::table($table)->where('id', $id)->value('status');

        $this->assertSame($status, $stored,
            'PREMISE: `' . $table . '.status` does not hold the bytes that were posted, so nothing '
            . 'below is measuring a stored payload. The request chain rewrote it -- XSS::handle() '
            . 'deletes `&lt;`, `&gt;`, `javascript` and `alert` from every non-credential value. '
            . 'Posted: ' . $status . ' / Stored: ' . $stored);

        /* `AppointmentDeatail` and `MarketingContact` are both `Cachable`, and the write above went
           through Eloquent, which flushes. The list below reads through Eloquent too; this is belt
           and braces against a cached pre-write row under CACHE_STORE=array. */
        foreach ([
            \Workdo\Marketing\app\Models\AppointmentDeatail::class,
            \Workdo\Marketing\app\Models\MarketingContact::class,
        ] as $model) {
            if (class_exists($model)) {
                (new $model)->flushCache();
            }
        }
    }

    /**
     * PLANT A STATUS THE ROUTE NO LONGER ACCEPTS — the row a polluted column really looks like.
     *
     * `P1-SEC-101`'s route-level rule refuses any status outside `pending`/`completed`, so an
     * out-of-set payload cannot be posted any more. The sink cases still need such a row, because
     * the property they measure is that the LIST CELL escapes whatever the column holds, and rows
     * polluted before the rule landed (or by an import) are precisely the population that makes
     * that property matter. See the class docblock for why the provenance of the value is not part
     * of the sink's property, and which case carries the reachability half instead.
     *
     * A RAW WRITE, SO THE CACHE MUST BE FLUSHED BY HAND. `CLAUDE.md`: a `DB::table()->update()`
     * never reaches the model layer, so every later Eloquent read -- the DataTable's own query
     * included -- would serve the pre-write row for the rest of the test, and the cell would be
     * measured against the OLD status while reading green. Both vendored models are `Cachable`.
     */
    private function plantStatus(string $table, int $id, string $status): void
    {
        DB::table($table)->where('id', $id)->update(['status' => $status]);

        foreach ([
            \Workdo\Marketing\app\Models\AppointmentDeatail::class,
            \Workdo\Marketing\app\Models\MarketingContact::class,
        ] as $model) {
            if (class_exists($model)) {
                (new $model)->flushCache();
            }
        }

        $this->assertSame($status, (string) DB::table($table)->where('id', $id)->value('status'),
            'PREMISE: `' . $table . '.status` does not hold the bytes this helper planted, so '
            . 'nothing below is measuring a stored payload.');
    }

    // ------------------------------------------------------------------------------------------
    //  THE LISTS, AND HOW A CELL IS READ
    // ------------------------------------------------------------------------------------------

    /** One row of the list's own JSON, which is what the merchant's browser parses. */
    private function firstRow(User $owner, string $uri): array
    {
        $response = $this->actingAs($owner)->get($uri . '?draw=1&start=0&length=100', [
            'X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json',
        ]);

        $this->assertSame(200, $response->status(),
            'PREMISE: `' . $uri . '` did not answer 200, so no cell was measured. Body: '
            . substr(strip_tags((string) $response->getContent()), 0, 300));

        $json = json_decode((string) $response->getContent(), true);

        $this->assertIsArray($json['data'] ?? null, 'PREMISE: `' . $uri . '` returned no data array.');
        $this->assertNotSame([], $json['data'],
            'PREMISE: `' . $uri . '` returned no rows, so no cell was measured.');

        return $json['data'][0];
    }

    /**
     * A CELL AS A BROWSER READS IT: the elements it builds, in order, and the text inside them.
     *
     * A substring oracle cannot answer this cell. The badge the fix KEEPS carries a raw `<`, a raw
     * `>` and two raw `"`, so "the cell has no raw tag delimiter" -- the property the `name` case
     * next door pins -- is false against the correct answer. What distinguishes "the data is
     * escaped" from "the data is markup" is whether the cell builds ONE element or two.
     *
     * @return array{elements: list<string>, text: string}
     */
    private function readCell(string $cell): array
    {
        $document = new \DOMDocument();

        $previous = libxml_use_internal_errors(true);
        $document->loadHTML(
            '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body><div>' . $cell . '</div></body></html>',
            LIBXML_NONET
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $container = $document->getElementsByTagName('div')->item(0);

        $this->assertNotNull($container, 'PREMISE: the cell could not be parsed at all: ' . $cell);

        $elements = [];
        foreach (iterator_to_array($container->getElementsByTagName('*')) as $element) {
            $elements[] = strtolower($element->nodeName);
        }

        return ['elements' => $elements, 'text' => $container->textContent];
    }

    // ------------------------------------------------------------------------------------------
    //  THE FINDING
    // ------------------------------------------------------------------------------------------

    public function test_the_appointment_list_does_not_print_a_request_written_status_as_markup(): void
    {
        [$owner, $store] = $this->arrange();

        $id = $this->bookAppointment($store);
        $this->plantStatus('appointment_deatails', $id, self::PAYLOAD);

        $cell = $this->readCell((string) ($this->firstRow($owner, 'appoinments')['status'] ?? ''));

        $this->assertSame(['span'], $cell['elements'],
            'The APPOINTMENT list built the request-written `status` into the page as MARKUP: the '
            . 'vendored closure concatenates `ucFirst($row->status)` into its own badge and names '
            . '`status` in rawColumns(), so one `<img src=x onerror=...>` in `status` is an element '
            . "in the merchant's and their colleagues' browsers. Elements found: "
            . implode(', ', $cell['elements']));

        /* The text must still be THERE -- a cell the fix emptied would pass the assertion above. */
        $this->assertStringContainsString(self::PAYLOAD, $cell['text'],
            'The status was not escaped but removed: the merchant can no longer read the status at all.');
    }

    public function test_the_contact_list_does_not_print_a_request_written_status_as_markup(): void
    {
        [$owner, $store] = $this->arrange();

        $id = $this->submitContact($store);
        $this->plantStatus('marketing_contacts', $id, self::PAYLOAD);

        $cell = $this->readCell((string) ($this->firstRow($owner, 'marketing/contacts')['status'] ?? ''));

        $this->assertSame(['span'], $cell['elements'],
            'The MARKETING CONTACT list built the request-written `status` into the page as MARKUP. '
            . 'This is the list the first form of P1-SEC-96 called clean because `status` and '
            . '`action` are "module-built markup" -- the module builds markup AROUND an unescaped '
            . 'request-written string. Elements found: ' . implode(', ', $cell['elements']));

        $this->assertStringContainsString(self::PAYLOAD, $cell['text'],
            'The status was not escaped but removed: the merchant can no longer read the status at all.');
    }

    /**
     * AND WITH A PAYLOAD THAT NAMES A STRIPPED NEEDLE IN ANOTHER CASE.
     *
     * Two facts in one case, both measured rather than read. `writeStatus()`'s premise asserts the
     * bytes reach the column unchanged, which is the executed form of "`XSS::handle()`'s
     * `str_replace()` is case-sensitive" (`GAP-370`/`J43`) -- `alert` would have been deleted,
     * `ALERT` is not. And the cell is then asked the same question as the two cases above, so the
     * refusal does not depend on the one payload shape.
     */
    public function test_the_lists_refuse_a_payload_that_spells_a_stripped_needle_in_another_case(): void
    {
        [$owner, $store] = $this->arrange();

        $appointment = $this->bookAppointment($store);
        $contact = $this->submitContact($store);

        $this->plantStatus('appointment_deatails', $appointment, self::PAYLOAD_IN_ANOTHER_CASE);
        $this->plantStatus('marketing_contacts', $contact, self::PAYLOAD_IN_ANOTHER_CASE);

        foreach (['appoinments' => 'appointment', 'marketing/contacts' => 'contact'] as $uri => $which) {
            $cell = $this->readCell((string) ($this->firstRow($owner, $uri)['status'] ?? ''));

            $this->assertSame(['span'], $cell['elements'],
                'The ' . $which . ' list built a status spelling `ALERT` into the page as markup. '
                . 'Elements found: ' . implode(', ', $cell['elements']));
            $this->assertStringContainsString(self::PAYLOAD_IN_ANOTHER_CASE, $cell['text'],
                'POSITIVE CONTROL: the ' . $which . ' status is not in the cell at all.');
        }
    }

    // ------------------------------------------------------------------------------------------
    //  THE CONTROLS -- the module's OWN markup, and BOTH branches of its closure, must survive
    // ------------------------------------------------------------------------------------------

    /**
     * Escaping the data by escaping the whole cell would break the badge, and these are the
     * assertions that tell the two apart. They also pin the CLASS LIST of each branch, because the
     * fix re-emits that markup by hand: a rebuild that collapsed the if/else, or mistyped a class,
     * would be a silent formatting regression that `assertSame(['span'], ...)` cannot see.
     */
    public function test_the_appointment_status_badge_is_still_the_modules_own_markup_in_both_branches(): void
    {
        [$owner, $store] = $this->arrange();

        $id = $this->bookAppointment($store);

        $pending = (string) ($this->firstRow($owner, 'appoinments')['status'] ?? '');

        $this->assertStringContainsString('<span class="badge fix_badge bg-warning bg-info p-2 px-3 rounded">', $pending,
            'The `pending` branch of the vendored appointment badge is not what it was.');
        $this->assertStringNotContainsString('&lt;span', $pending, 'The badge markup itself was escaped.');
        $this->assertSame('Pending', trim($this->readCell($pending)['text']),
            'The vendored cell applies ucFirst() to the status, and the rebuild must too.');

        /* `completed` RATHER THAN A MADE-UP WORD, SINCE 2026-12-04. This drove `confirmed` while the
           writer accepted anything; `P1-SEC-101`'s rule now refuses it, and `completed` is the
           value the module's own radio pair actually posts for this branch -- so the case exercises
           the non-pending badge with the only input that can really reach it, still through the
           real route. */
        $this->writeStatus($owner, 'appointment-note-store', 'appointment_deatails', $id, 'completed');

        $other = (string) ($this->firstRow($owner, 'appoinments')['status'] ?? '');

        $this->assertStringContainsString('<span class="badge fix_badge bg-primary p-2 px-3 rounded">', $other,
            'The non-pending branch of the vendored appointment badge is not what it was.');
        $this->assertSame('Completed', trim($this->readCell($other)['text']));
    }

    public function test_the_contact_status_badge_is_still_the_modules_own_markup_in_both_branches(): void
    {
        [$owner, $store] = $this->arrange();

        $id = $this->submitContact($store);

        $pending = (string) ($this->firstRow($owner, 'marketing/contacts')['status'] ?? '');

        $this->assertStringContainsString('<span class="badge fix_badge bg-warning bg-info p-2 px-3 rounded">', $pending,
            'The `pending` branch of the vendored contact badge is not what it was.');
        $this->assertStringNotContainsString('&lt;span', $pending, 'The badge markup itself was escaped.');
        $this->assertSame('Pending', trim($this->readCell($pending)['text']));

        // `completed` rather than `contacted`, for the reason given on the appointment case above.
        $this->writeStatus($owner, 'contact-note-store', 'marketing_contacts', $id, 'completed');

        $other = (string) ($this->firstRow($owner, 'marketing/contacts')['status'] ?? '');

        $this->assertStringContainsString('<span class="badge fix_badge bg-primary p-2 px-3 rounded">', $other,
            'The non-pending branch of the vendored contact badge is not what it was.');
        $this->assertSame('Completed', trim($this->readCell($other)['text']));
    }

    /**
     * THE OTHER CELLS OF THE CONTACT LIST ARE NOT RAW, AND THE REBUILD MUST NOT MAKE THEM SO.
     *
     * `name`, `email`, `phone` and `message` are written by the module's PUBLIC contact form and
     * are absent from the vendored `rawColumns` set, so yajra escapes them. The rebuild re-declares
     * that set by hand; naming one of those four in it would turn four escaped cells into four raw
     * ones and open a wider hole than the one being closed.
     */
    public function test_the_contact_lists_public_form_cells_are_still_escaped(): void
    {
        [$owner, $store] = $this->arrange();

        DB::table('marketing_contacts')->insert([
            'store_id' => $store->id,
            'name' => self::PAYLOAD,
            'email' => 'caller@example.test',
            'phone' => self::PAYLOAD,
            'message' => self::PAYLOAD,
            'status' => 'pending',
            'created_by' => (int) $store->created_by,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        (new \Workdo\Marketing\app\Models\MarketingContact)->flushCache();

        $row = $this->firstRow($owner, 'marketing/contacts');

        foreach (['name', 'phone', 'message'] as $column) {
            $cell = $this->readCell((string) ($row[$column] ?? ''));

            $this->assertSame([], $cell['elements'],
                'The contact list printed `' . $column . '` as markup. That column is written by '
                . 'the module\'s PUBLIC form and is NOT in the vendored raw set, so the rebuilt '
                . 'rawColumns() must not name it. Elements found: ' . implode(', ', $cell['elements']));
            $this->assertStringContainsString(self::PAYLOAD, $cell['text'],
                'POSITIVE CONTROL: `' . $column . '` is not in the cell at all, so the refusal '
                . 'above may only mean the row was not served.');
        }
    }

    // ------------------------------------------------------------------------------------------
    //  THE VENDORED CLASSES ARE PINNED, because the rebuild duplicates their markup
    // ------------------------------------------------------------------------------------------

    /**
     * P1-SEC-75 rule 1, applied to a class instead of a view: the bytes the host re-emits are
     * pinned to the vendored file, so a module update FAILS the build instead of silently serving
     * the host's copy of last year's badge -- or dropping a column the module has since added.
     *
     * The HASH alone says only "something changed", so each entry also pins the STRUCTURAL FACTS
     * the rebuild depends on: that `status` is still declared raw (so escaping it is still
     * necessary), that the closure still exists upstream (so this is still a rebuild of something),
     * and that the vendored badge's two class lists are still the ones the host re-emits.
     *
     * `AppointmentDataTable`'s hash is pinned by
     * `MarketingAppointmentListCellEscapingTest::test_the_vendored_appointment_list_is_pinned_...`
     * and is deliberately NOT duplicated here; this adds the second class and the status-specific
     * facts about both.
     */
    public function test_the_vendored_contact_list_is_pinned_and_still_has_the_shape_the_subclass_rebuilds(): void
    {
        $path = base_path('packages/workdo/Marketing/src/DataTables/MarketingContactDataTable.php');

        $this->assertFileExists($path);

        $source = str_replace("\r\n", "\n", (string) file_get_contents($path));

        $this->assertSame('25455644873e6b9081eca8232629596b9cd4fb5e1d1d708d3c69cb490f1930cd', hash('sha256', $source),
            'The vendored MarketingContactDataTable changed. App\\DataTables\\SafeMarketingContactData '
            . 'REBUILDS its dataTable() and re-emits its badge markup verbatim, so re-diff the two '
            . 'methods, re-check the facts asserted below, and only then update this hash -- do not '
            . 'update the hash first.');

        $this->assertMatchesRegularExpression('/\$rowColumn\s*=\s*\[\s*\x27status\x27\s*\]/', $source,
            'The vendored contact list no longer declares exactly `status` as its raw column set '
            . '(`action` is appended after), so the rebuilt rawColumns() no longer mirrors it.');
        $this->assertStringContainsString("editColumn('status'", $source,
            'The vendored contact list no longer builds `status` itself, so there is nothing to rebuild.');
        $this->assertStringContainsString('badge fix_badge bg-warning bg-info p-2 px-3 rounded', $source,
            'The vendored `pending` badge classes changed; the host re-emits them.');
        $this->assertStringContainsString('badge fix_badge bg-primary p-2 px-3 rounded', $source,
            'The vendored non-pending badge classes changed; the host re-emits them.');
        $this->assertStringContainsString("view('marketing::contacts.action'", $source,
            'The vendored action cell no longer renders that view; the host re-emits the same call.');
    }

    /** The same status-specific facts about the appointment list, whose hash is pinned next door. */
    public function test_the_vendored_appointment_list_still_has_the_status_shape_the_subclass_rebuilds(): void
    {
        $source = str_replace("\r\n", "\n", (string) file_get_contents(
            base_path('packages/workdo/Marketing/src/DataTables/AppointmentDataTable.php')
        ));

        $this->assertMatchesRegularExpression('/\$rowColumn\s*=\s*\[\s*\x27name\x27\s*,\s*\x27status\x27\s*\]/', $source,
            'The vendored appointment list no longer declares exactly `name` and `status` as its raw '
            . 'column set, so the rebuilt rawColumns() no longer mirrors it.');
        $this->assertStringContainsString("editColumn('status'", $source,
            'The vendored appointment list no longer builds `status` itself.');
        $this->assertStringContainsString('badge fix_badge bg-warning bg-info p-2 px-3 rounded', $source,
            'The vendored `pending` badge classes changed; the host re-emits them.');
        $this->assertStringContainsString('badge fix_badge bg-primary p-2 px-3 rounded', $source,
            'The vendored non-pending badge classes changed; the host re-emits them.');
        $this->assertStringContainsString("view('marketing::appointments.action'", $source,
            'The vendored action cell no longer renders that view; the host re-emits the same call.');
    }

    /**
     * THE SUBCLASSES ARE THE CLASSES THE MODULE'S OWN CONTROLLERS ARE HANDED.
     *
     * Both bindings are by NAME in `AppServiceProvider::register()`, so nothing loads while the
     * module is off -- and so nothing in this repository would notice if a binding were dropped.
     * Resolved through the container exactly as the controller's type hint resolves it.
     */
    public function test_the_module_controllers_are_handed_the_host_subclasses(): void
    {
        $this->enableMarketing();

        $this->assertInstanceOf(
            \App\DataTables\SafeMarketingAppointmentData::class,
            $this->app->make(\Workdo\Marketing\DataTables\AppointmentDataTable::class),
            'AppointmentController::index(AppointmentDataTable) is handed the MODULE\'s class, so '
            . 'the host subclass is dead code.'
        );

        $this->assertInstanceOf(
            \App\DataTables\SafeMarketingContactData::class,
            $this->app->make(\Workdo\Marketing\DataTables\MarketingContactDataTable::class),
            'ContactController::index(MarketingContactDataTable) is handed the MODULE\'s class, so '
            . 'the host subclass is dead code.'
        );
    }

    /**
     * ONE BADGE BRANCH CANNOT BE REACHED BY ANY PAYLOAD, SO IT NEEDS A DIFFERENT INSTRUMENT.
     *
     * Each badge has two branches and the vendored predicate is `$row->status == 'pending'`. On PHP
     * 8 a comparison of two strings is a string comparison, so the ONLY value that takes the
     * `pending` branch is the exact string `pending` -- which has nothing in it to escape. No
     * payload can ever be routed through that branch, and a mutation that drops `e(` from it
     * therefore SURVIVES every DOM case in this file: measured, with the appointment `pending`
     * branch unescaped, the eight other cases stay green.
     *
     * That is not a reason to leave it unescaped. The branch is defence in depth against the
     * vendored predicate changing (a `str_contains`, an `in_array`, a trim) in a module update that
     * this file's sha256 pin would report as drift but the rebuild would otherwise follow blindly.
     * So the instrument for it is static: every badge branch in both host subclasses must put the
     * stored value through `e()` on its way into the span.
     *
     * `DataTableRawColumnsTest`'s `E` reason does NOT cover this -- it requires an `e(` SOMEWHERE in
     * the closure, which a closure escaping one of its two branches satisfies.
     */
    public function test_every_badge_branch_in_both_subclasses_escapes_the_stored_status(): void
    {
        $files = [
            'app/DataTables/SafeMarketingAppointmentData.php' => 3,
            'app/DataTables/SafeMarketingContactData.php' => 2,
        ];

        foreach ($files as $relative => $expectedUcfirstCalls) {
            $source = $this->sourceWithoutComments($relative);

            /*
             * Per BRANCH: from each badge's own class-list literal to the `</span>` that closes it,
             * there must be an `e(`. Keyed on the two class lists because that is what tells the
             * branches apart -- a method or line key could not.
             */
            foreach (['bg-warning bg-info p-2 px-3 rounded', 'bg-primary p-2 px-3 rounded'] as $branch) {
                $at = strpos($source, $branch);

                $this->assertNotFalse($at, "{$relative}: the `{$branch}` badge branch is gone, so "
                    . 'this case can no longer tell whether it escapes anything. Re-diff against the '
                    . 'vendored class.');

                $end = strpos($source, '</span>', $at);
                $this->assertNotFalse($end, "{$relative}: the `{$branch}` branch opens a span it never closes.");

                $this->assertStringContainsString('e(', substr($source, $at, $end - $at),
                    "{$relative}: the `{$branch}` badge branch interpolates the stored status "
                    . 'WITHOUT e(). One of the two branches of a rebuilt badge was left as the '
                    . 'vendored interpolation.');
            }

            /*
             * And the second net, which also covers `name`: every ucfirst()-family call in the file
             * is wrapped. `e(` must be the two characters immediately before it.
             */
            $this->assertSame($expectedUcfirstCalls, preg_match_all('/ucfirst\s*\(/i', $source),
                "{$relative}: the number of ucfirst() calls changed, so the per-call check below is "
                . 'measuring a different file than the one this count was taken from.');

            $offset = 0;
            while (($at = stripos($source, 'ucfirst', $offset)) !== false) {
                $this->assertSame('e(', substr($source, $at - 2, 2),
                    "{$relative}: a ucfirst() at offset {$at} is not wrapped in e(). The rebuild's "
                    . 'whole purpose is that every stored value reaches the span escaped.');
                $offset = $at + 7;
            }
        }
    }

    /**
     * `P1-SEC-101` — RE-POINTED AT THE REFUSAL ON 2026-12-04, WHICH IS WHAT THE ROW SAID TO DO.
     *
     * The previous form of this case asserted that both `note_store()` writers STORE a status no
     * screen offers, and it was green on purpose: `J440` makes input validation a limb of its own,
     * and the slice that escaped the two list sinks deliberately did not add a rule. The row said
     * in terms that the day a rule lands this case goes red and should be re-pointed at the
     * refusal rather than treated as a regression. A rule has landed
     * (`App\Http\Middleware\ModuleAdministrativeValueGuard`), so this is that re-pointing, and the
     * old wording is kept in the git history rather than above a case that now asserts the
     * opposite.
     *
     * THE SENTINEL IS STILL DELIBERATELY NOT AN ATTACK STRING. The property is "a value no screen
     * offers is refused", which a harmless value proves exactly as well.
     *
     * WHAT MAKES THIS A REFUSAL ASSERTION RATHER THAN A STATUS-CODE ONE. `CLAUDE.md`: a missing row
     * and a gate both answer the same code, so a refusal must be keyed on the REASON. Here the
     * reason is the EFFECT — the column still holds the value it held before the request — read
     * through `DB::table()` because `AppointmentDeatail` and `MarketingContact` are both `Cachable`
     * and an Eloquent read can serve a pre-write row. The HTTP code is asserted as well, but
     * second: these are modal form posts, so the guard answers 403 JSON for a POST.
     *
     * AND THE POSITIVE CONTROL IS IN THE SAME CASE, because "the column did not change" passes
     * just as well against a guard that refuses EVERYTHING, which would silently break the one
     * screen this column has. Both of the two values the product's own radios can post are driven
     * through the same route afterwards and must land.
     */
    public function test_a_status_no_screen_offers_is_refused_and_the_two_the_screens_offer_are_not(): void
    {
        [$owner, $store] = $this->arrange();

        $appointment = $this->bookAppointment($store);
        $contact = $this->submitContact($store);

        // `bookAppointment()`/`submitContact()` have already asserted both rows are `pending`.
        $sentinel = 'not-a-status-ZZ9';

        /*
         * PREMISE: THE GUARD IS KEYED ON THE ROUTE *NAME*, SO THE NAME MUST BE THE ONE THESE URIS
         * REALLY RESOLVE TO. The module is vendored and a vendor upgrade could rename either route,
         * at which point the guard would silently stop acting while every assertion below still
         * read as a refusal for some other reason. Asserted against the BOOTED router rather than
         * against the route file, because `CLAUDE.md` records that a later declaration replaces an
         * earlier one for the same method+URI and silently drops what it carried.
         */
        foreach ([
            'appointment-note-store/{id?}' => 'appointment.note.store',
            'contact-note-store/{id?}' => 'contact.note.store',
        ] as $uri => $expectedName) {
            $route = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())
                ->first(fn ($r) => $r->uri() === $uri && in_array('POST', $r->methods(), true));

            $this->assertNotNull($route,
                "PREMISE: no POST route is bound at `{$uri}`, so nothing below is driving the "
                . 'writer this guard is for.');
            $this->assertSame($expectedName, $route->getName(),
                "PREMISE: `{$uri}` no longer resolves to the route name "
                . '`App\Http\Middleware\ModuleAdministrativeValueGuard::VALUE_RULES` is keyed on, '
                . 'so the guard is a no-op on it.');
            $this->assertArrayHasKey($expectedName,
                \App\Http\Middleware\ModuleAdministrativeValueGuard::VALUE_RULES,
                'PREMISE: the guard no longer declares a rule for this route.');
        }

        foreach ([
            ['appointment-note-store', 'appointment_deatails', $appointment],
            ['contact-note-store', 'marketing_contacts', $contact],
        ] as [$uri, $table, $id]) {
            $response = $this->actingAs($owner)->post($uri . '/' . $id, [
                'status' => $sentinel, 'note' => 'a note',
            ]);

            $this->assertSame('pending', (string) DB::table($table)->where('id', $id)->value('status'),
                $table . '.status holds a value no screen offers. The route-level rule for '
                . 'P1-SEC-101 is not refusing this write. Read through DB::table() because the '
                . 'model is Cachable.');

            $this->assertSame(403, $response->status(),
                'the write was stopped but not by the value guard — a 403 is what it answers for a '
                . 'POST. Another status means the refusal came from somewhere else and this case '
                . 'would keep passing if the guard were removed.');
        }

        /*
         * THE POSITIVE CONTROL. Both values the product's radios can post must still land, or the
         * refusal above is a lockout rather than a rule. `writeStatus()` asserts the stored value
         * itself and flushes both models' caches.
         */
        foreach (['completed', 'pending'] as $offered) {
            $this->writeStatus($owner, 'appointment-note-store', 'appointment_deatails', $appointment, $offered);
            $this->writeStatus($owner, 'contact-note-store', 'marketing_contacts', $contact, $offered);
        }
    }

    /**
     * THE ONE CASE THE RULE MUST *NOT* REFUSE, AND IT IS THE REASON THE RULE IS NOT `required`.
     *
     * MEASURED, not inferred, and it decided the shape of the fix. Both note screens render the
     * status as a RADIO PAIR whose `checked` attribute is `@if ($row->status == 'pending')` /
     * `== 'completed'` — so for a row whose stored status is OUTSIDE that set (which is exactly the
     * row this defect produces, and the row an import or a fixture produces) NEITHER radio is
     * checked, and a browser posts **no `status` field at all**. A `required` rule would therefore
     * refuse a merchant saving an ordinary note on precisely the rows the defect created, which is
     * the lockout this project has already shipped twice.
     *
     * So the rule judges a value that is PRESENT and leaves absence to the handler, which is what
     * it does today. That is not a hole: absence hands the writer `null`, not a value of the
     * caller's choosing, and "the request chooses this string" is the whole finding.
     */
    public function test_a_note_saved_with_no_status_field_is_not_refused(): void
    {
        [$owner, $store] = $this->arrange();

        $appointment = $this->bookAppointment($store);

        $response = $this->actingAs($owner)->post('appointment-note-store/' . $appointment, [
            'note' => 'a note with no status field, as the screen posts for an out-of-set row',
        ]);

        $this->assertNotSame(403, $response->status(),
            'a note posted with no `status` field was refused. The rule must judge a value that is '
            . 'present, not demand one: the note screen posts no status for a row whose stored '
            . 'value is outside the radio pair, so `required` would lock the merchant out of '
            . 'exactly the rows this defect created.');
    }
}
