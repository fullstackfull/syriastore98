<?php

namespace App\DataTables;

use Illuminate\Database\Eloquent\Builder as QueryBuilder;
use Workdo\Marketing\DataTables\AppointmentDataTable;
use Yajra\DataTables\EloquentDataTable;

/**
 * The Marketing module's appointment list, with every cell it declares RAW printed as text.
 * P1-SEC-96 (`name`) and P1-SEC-98 (`status`).
 *
 * The vendored `AppointmentDataTable` (not edited) declares `rawColumns(['name', 'status', 'action'])`
 * and fills the first two with stored strings nobody validates:
 *
 *   `name`   -- `editColumn('name', fn ($row) => ucfirst($row->name))`, and that column is written by
 *               the module's PUBLIC booking form (`appoinments/store/{slug}`, classified `storefront`
 *               in `ModuleRouteManifest::ANONYMOUS_BY_DESIGN`, whose handler validates nothing), so a
 *               visitor with NO ACCOUNT chose the markup the merchant's own screen rendered.
 *   `status` -- concatenated into the module's own badge by the closure rebuilt below, and written by
 *               `AppointmentController::note_store()` as `$appointment->status = $request->status`
 *               behind the `Edit Appointment` permission alone. The column is
 *               `string('status')->default('pending')` -- a varchar, not an enum -- so any byte the
 *               request carries is stored and then printed as markup to the merchant and their
 *               colleagues.
 *
 * `dataTable()` IS REBUILT, NOT EXTENDED, and for `status` that is forced rather than stylistic: the
 * vendored closure produces the `<span>` and the data in ONE string, so there is nothing to escape
 * without re-emitting the markup. This is the `SafeHelpdeskData` mechanism (P1-SEC-75) and the reasons
 * it records apply here too -- Yajra keeps every `editColumn()` and runs them all in order, so a
 * subclass that called `parent::dataTable()` would still run each vendored closure first.
 *
 * P1-SEC-96's first form DID append one `editColumn('name', ...)` to `parent::dataTable()`, relying on
 * the appended closure being the last writer. That worked, and it bought simplicity by giving up the
 * ratchet: `DataTableRawColumnsTest` keys on files that CALL `rawColumns(`, so a subclass that
 * declared none was invisible to it. The rebuild below declares the vendored raw SET verbatim, so
 * every cell this file prints now carries a reason in that manifest.
 *
 * ONLY THE DATA CHANGES. The column set, the `rawColumns` set, the badge's two class lists, the
 * if/else that chooses between them and the action view are all the vendored ones, copied; `e()` is
 * applied to what they interpolate, and the `(string)` cast is the one addition (`ucFirst(null)` is
 * deprecated on PHP 8.1+). The branch test stays the vendored LOOSE `==` so the two cannot disagree
 * about which badge a value gets.
 *
 * THE VENDORED FILE IS PINNED, by sha256 and by the structural facts this rebuild depends on, in
 * `MarketingAppointmentListCellEscapingTest` and `MarketingListStatusCellEscapingTest`. When the
 * module is updated those fail, and the prompt is to re-diff this method against the vendored one --
 * a column added upstream would otherwise come out of this list without its formatting, and one that
 * stops being raw would be raw here.
 *
 * Bound over the vendored name in `AppServiceProvider::register()`. By NAME: `::class` on an imported
 * name is a compile-time string, so nothing is loaded while the module is off.
 */
final class SafeMarketingAppointmentData extends AppointmentDataTable
{
    public function dataTable(QueryBuilder $query): EloquentDataTable
    {
        return (new EloquentDataTable($query))
            ->addIndexColumn()
            ->editColumn('name', fn ($row) => e(ucfirst((string) $row->name)))
            /*
             * The vendored closure, branch for branch and class for class, with the stored status as
             * TEXT. Deliberately inlined rather than delegated to a shared helper: the cell's reason
             * in `DataTableRawColumnsTest` is "markup built here, every stored value through e()",
             * and the test that enforces it reads THIS closure's source for an `e(`.
             */
            ->editColumn('status', function ($appointmentDetails) {
                if ($appointmentDetails->status == 'pending') {
                    $html = '<span class="badge fix_badge bg-warning bg-info p-2 px-3 rounded">' . e(ucFirst((string) $appointmentDetails->status)) . '</span>';
                } else {
                    $html = '<span class="badge fix_badge bg-primary p-2 px-3 rounded">' . e(ucFirst((string) $appointmentDetails->status)) . '</span>';
                }

                return $html;
            })
            ->addColumn('action', fn ($appointmentDetails) => view('marketing::appointments.action', compact('appointmentDetails')))
            ->rawColumns(['name', 'status', 'action']);
    }
}
