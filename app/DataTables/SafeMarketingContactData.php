<?php

namespace App\DataTables;

use App\DataTables\Concerns\RebuildsMarketingStatusBadge;
use Illuminate\Database\Eloquent\Builder as QueryBuilder;
use Workdo\Marketing\DataTables\MarketingContactDataTable;
use Yajra\DataTables\EloquentDataTable;

/**
 * The Marketing module's contact list, with the status badge's label printed as text.  P1-SEC-98.
 *
 * The vendored `MarketingContactDataTable` (not edited) declares `rawColumns(['status', 'action'])`
 * and fills the first with its own badge markup wrapped around `ucFirst($contactsDetails->status)`.
 * A yajra column named in `rawColumns()` is printed unescaped, and
 * `Workdo\Marketing\app\Http\Controllers\ContactController::note_store()` writes
 * `$contacts->status = $request->status` -- unvalidated, into `marketing_contacts.status`, a
 * `varchar` that is not an enum -- behind the `Edit Marketing Contact` permission alone. So a staff
 * member holding that one permission chose the markup every colleague's and the owner's contact
 * list renders.
 *
 * THE QUEUE'S OWN WORDING FOR THIS LIST WAS WRONG AND IS WORTH RECORDING, because it is the shape a
 * reassuring clause takes: it said `MarketingContactDataTable` was clean on the grounds that
 * `status` and `action` are "module-built markup". The module builds markup *around* a
 * request-written string. (`name`, `email`, `phone` and `message` on this list really are safe --
 * they are not named in the raw set, so yajra escapes them.)
 *
 * ONLY THE DATA CHANGES. `parent::dataTable()` is called, the structure, the column set, the
 * `rawColumns` set, the badge's own classes and branch and the action view all stay the vendored
 * ones, and the appended `editColumn` is the LAST writer for `status` so what it returns is what
 * prints. The vendored closure still RUNS first -- yajra keeps every closure, the rule
 * `SafeHelpdeskData` records after a null-safe `?->` in a subclass turned out to be dead code -- and
 * running it is harmless: it is string concatenation on an attribute and cannot fail.
 *
 * The badge is rebuilt rather than escaped in place because the vendored closure returns the
 * `<span>` and the data as one string; `App\DataTables\Concerns\RebuildsMarketingStatusBadge` holds
 * the single copy of that markup, shared with the appointment list, which declares the same cell in
 * the same shape.
 *
 * Bound over the vendored name in `AppServiceProvider::register()`. By NAME: `::class` on an
 * imported name is a compile-time string, so nothing is loaded while the module is off.
 */
final class SafeMarketingContactData extends MarketingContactDataTable
{
    use RebuildsMarketingStatusBadge;

    public function dataTable(QueryBuilder $query): EloquentDataTable
    {
        return parent::dataTable($query)
            ->editColumn('status', fn ($row) => $this->marketingStatusBadge($row->status));
    }
}
