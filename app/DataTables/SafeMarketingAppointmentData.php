<?php

namespace App\DataTables;

use App\DataTables\Concerns\RebuildsMarketingStatusBadge;
use Illuminate\Database\Eloquent\Builder as QueryBuilder;
use Workdo\Marketing\DataTables\AppointmentDataTable;
use Yajra\DataTables\EloquentDataTable;

/**
 * The Marketing module's appointment list, with the booker's name printed as text.  P1-SEC-96.
 *
 * The vendored `AppointmentDataTable` (not edited) declares `rawColumns(['name', 'status', 'action'])`
 * and fills the first with `editColumn('name', fn ($row) => ucfirst($row->name))`. A yajra column
 * that IS named in `rawColumns()` is printed unescaped, and `appointment_deatails.name` is written
 * by the module's PUBLIC booking form -- `appoinments/store/{slug}`, classified `storefront` in
 * `ModuleRouteManifest::ANONYMOUS_BY_DESIGN`, whose handler validates nothing -- so a visitor with
 * no account chose the markup the merchant's own appointment screen rendered.
 *
 * ONLY THE DATA CHANGES. The structure, the column set, the `rawColumns` set, the status badge and
 * the action view all stay the vendored ones; `parent::dataTable()` is called and this appends one
 * `editColumn`, which is the last writer for that column and so replaces its output. The vendored
 * closure for `name` still RUNS first (yajra keeps every closure -- the rule
 * `SafeHelpdeskData` records after a null-safe `?->` in a subclass turned out to be dead code), and
 * running it is harmless here: it is `ucfirst()` on an attribute and cannot fail.
 *
 * `status` IS NOW REBUILT TOO (P1-SEC-98), and the sentence that used to stand here was wrong in the
 * way a reassuring clause is wrong: it said the cell was "markup the MODULE builds from
 * `$appointmentDetails->status`", which is true and is not a reason to leave it. The module builds
 * markup AROUND an unescaped string that `AppointmentController::note_store()` writes from
 * `$request->status` with no validation, into a `varchar` column that is not an enum. The badge is
 * therefore re-emitted with the vendored classes and branch and the LABEL through `e()` -- see
 * App\DataTables\Concerns\RebuildsMarketingStatusBadge, which holds the one copy of it.
 *
 * `MarketingAppointmentListCellEscapingTest::test_the_status_badge_is_still_rendered_as_markup` is
 * unaffected and was MEASURED against this fix before it was written: it asserts the badge's own
 * `<span` is present and not escaped, which says nothing about the data inside it.
 *
 * Bound over the vendored name in `AppServiceProvider::register()`. By NAME: `::class` on an
 * imported name is a compile-time string, so nothing is loaded while the module is off.
 */
final class SafeMarketingAppointmentData extends AppointmentDataTable
{
    use RebuildsMarketingStatusBadge;

    public function dataTable(QueryBuilder $query): EloquentDataTable
    {
        return parent::dataTable($query)
            ->editColumn('name', fn ($row) => e(ucfirst((string) $row->name)))
            ->editColumn('status', fn ($row) => $this->marketingStatusBadge($row->status));
    }
}
