<?php

namespace App\DataTables;

use Illuminate\Database\Eloquent\Builder as QueryBuilder;
use Workdo\Marketing\DataTables\MarketingContactDataTable;
use Yajra\DataTables\EloquentDataTable;

/**
 * The Marketing module's contact list, with the one cell it declares RAW printed as text. P1-SEC-98.
 *
 * The vendored `MarketingContactDataTable` (not edited) ends `rawColumns(['status', 'action'])` and
 * builds `status` by concatenating the stored string into its own badge:
 *
 *     ->editColumn('status', function (MarketingContact $contactsDetails) {
 *         if ($contactsDetails->status == "pending") {
 *             $html = '<span class="badge ... bg-warning bg-info ...">' . ucFirst($contactsDetails->status) . '</span>';
 *         } else {
 *             $html = '<span class="badge ... bg-primary ...">'  . ucFirst($contactsDetails->status) . '</span>';
 *         }
 *         return $html;
 *     })
 *
 * `Workdo\Marketing\app\Http\Controllers\ContactController::note_store()` writes that column as
 * `$contacts->status = $request->status`, with no validation, behind the `Edit Marketing Contact`
 * permission alone, and the column is `string('status')->default('pending')` -- a varchar, not an
 * enum. So any byte a permitted caller posts is stored and then printed as markup to the merchant and
 * their colleagues, which is the staff-to-owner direction P1-SEC-80 round 3 established as real. The
 * list's own query is `where('created_by', auth()->user()->creatorId())`, i.e. the whole tenant.
 *
 * THE FIRST FORM OF P1-SEC-96 DISPOSITIONED THIS LIST AS CLEAN, because `status` and `action` are
 * "module-built markup". They are -- the module builds markup AROUND an unescaped request-written
 * string, which is a different sentence. That is why this file exists.
 *
 * `dataTable()` IS REBUILT, NOT EXTENDED, for the reason `SafeHelpdeskData` records (P1-SEC-75):
 * Yajra keeps every `editColumn()` and runs them all, and here there is no way to escape the data
 * without re-emitting the markup the vendored closure wraps around it.
 *
 * ONLY THE DATA CHANGES. The column set, the `rawColumns` set, the badge's two class lists, the
 * if/else that chooses between them and the action view are the vendored ones, copied; `e()` is
 * applied to what they interpolate and `(string)` is the one addition (`ucFirst(null)` is deprecated
 * on PHP 8.1+). The branch test stays the vendored LOOSE `==`.
 *
 * `name`, `email`, `phone` and `message` -- the four columns the module's PUBLIC contact form writes
 * -- are deliberately ABSENT from the rebuilt `rawColumns()`, exactly as they are absent from the
 * vendored one, so Yajra escapes them. That is asserted on the RENDERED cell by
 * `MarketingListStatusCellEscapingTest::test_the_contact_lists_public_form_cells_are_still_escaped`,
 * because naming one of them here would open a wider hole than the one this closes.
 *
 * THE VENDORED FILE IS PINNED by sha256 and by the structural facts this rebuild depends on
 * (`MarketingListStatusCellEscapingTest::test_the_vendored_contact_list_is_pinned_...`): a module
 * update fails the build, and the prompt is to re-diff this method against the vendored one.
 *
 * Bound over the vendored name in `AppServiceProvider::register()`. By NAME: `::class` on an imported
 * name is a compile-time string, so nothing is loaded while the module is off.
 */
final class SafeMarketingContactData extends MarketingContactDataTable
{
    public function dataTable(QueryBuilder $query): EloquentDataTable
    {
        return (new EloquentDataTable($query))
            ->addIndexColumn()
            /*
             * The vendored closure, branch for branch and class for class, with the stored status as
             * TEXT. Deliberately inlined rather than delegated to a shared helper: the cell's reason
             * in `DataTableRawColumnsTest` is "markup built here, every stored value through e()",
             * and the test that enforces it reads THIS closure's source for an `e(`.
             */
            ->editColumn('status', function ($contactsDetails) {
                if ($contactsDetails->status == 'pending') {
                    $html = '<span class="badge fix_badge bg-warning bg-info p-2 px-3 rounded">' . e(ucFirst((string) $contactsDetails->status)) . '</span>';
                } else {
                    $html = '<span class="badge fix_badge bg-primary p-2 px-3 rounded">' . e(ucFirst((string) $contactsDetails->status)) . '</span>';
                }

                return $html;
            })
            ->addColumn('action', fn ($contactsDetails) => view('marketing::contacts.action', compact('contactsDetails')))
            ->rawColumns(['status', 'action']);
    }
}
