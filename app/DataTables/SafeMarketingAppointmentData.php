<?php

namespace App\DataTables;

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
 * `status` is deliberately left alone. Its cell is markup the MODULE builds from
 * `$appointmentDetails->status`, and `MarketingAppointmentListCellEscapingTest` asserts it is still
 * rendered as markup, so escaping the data cannot quietly escape the module's own HTML.
 *
 * Bound over the vendored name in `AppServiceProvider::register()`. By NAME: `::class` on an
 * imported name is a compile-time string, so nothing is loaded while the module is off.
 */
final class SafeMarketingAppointmentData extends AppointmentDataTable
{
    public function dataTable(QueryBuilder $query): EloquentDataTable
    {
        return parent::dataTable($query)
            ->editColumn('name', fn ($row) => e(ucfirst((string) $row->name)));
    }
}
