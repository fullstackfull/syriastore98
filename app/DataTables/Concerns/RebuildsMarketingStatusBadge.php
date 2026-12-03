<?php

namespace App\DataTables\Concerns;

/**
 * The Marketing module's status badge, rebuilt with the stored value escaped.  P1-SEC-98.
 *
 * TWO VENDORED LISTS DECLARE `status` RAW AND BUILD THEIR OWN BADGE AROUND IT.
 * `Workdo\Marketing\DataTables\AppointmentDataTable` (`rawColumns(['name', 'status', 'action'])`) and
 * `Workdo\Marketing\DataTables\MarketingContactDataTable` (`rawColumns(['status', 'action'])`) each
 * end their status closure with
 *
 *     '<span class="badge fix_badge bg-... p-2 px-3 rounded">' . ucFirst($row->status) . '</span>'
 *
 * so the column is printed unescaped and the module builds markup AROUND an unescaped string. Both
 * writers take that string straight from the request and validate nothing --
 * `AppointmentController::note_store()` and `Workdo\Marketing\app\Http\Controllers\ContactController::note_store()` do
 * `$row->status = $request->status` behind `Edit Appointment` / `Edit Marketing Contact` alone --
 * and neither column is an enum (both are `varchar`). So a staff member holding one edit permission
 * chose the markup their colleagues' and their owner's list renders: the staff-to-owner direction
 * P1-SEC-80 round 3 established as real.
 *
 * WHY THE BADGE IS REBUILT RATHER THAN ESCAPED IN PLACE. The vendored closure returns the `<span>`
 * and the data as ONE string, so there is nothing to escape without re-emitting the markup --
 * `P1-SEC-96`'s fix appended an `editColumn` for `name`, whose vendored closure is `ucfirst()` on an
 * attribute with no markup of its own, and that trick does not work here. This is the
 * `SafeHelpdeskData` work (P1-SEC-75 rule 2): the appended `editColumn` is the LAST writer for the
 * column, so what it returns is what prints, and the vendored closure still runs first and is
 * harmless (string concatenation on an attribute).
 *
 * ONE COPY, TWO SUBCLASSES. The markup is identical in both vendored files, and two copies of it
 * would be the hazard `ComparesRowOwnership` records for a duplicated predicate: a later correction
 * lands on whichever copy the author was looking at. The classes, the spacing and the branch stay
 * the vendored ones byte for byte -- a case in each suite asserts the badge is still rendered AS
 * markup, so escaping the data cannot quietly escape the module's own HTML -- and only the label
 * goes through `e()`.
 *
 * THE BRANCH IS THE VENDORED LOOSE COMPARISON, deliberately. Both modules write
 * `$row->status == "pending"`; a `===` on a cast string would agree on every value a `varchar`
 * column can hold under PHP 8's string-wise loose comparison, but "would agree" is not the same
 * claim as "is the same test", and the only thing this method may change is the escaping.
 */
trait RebuildsMarketingStatusBadge
{
    /**
     * The vendored badge with its label escaped.
     *
     * @param  mixed  $status  the row's own `status` attribute, as stored
     */
    protected function marketingStatusBadge($status): string
    {
        $class = $status == 'pending'                                   // phpcs:ignore -- the vendored comparison
            ? 'badge fix_badge bg-warning bg-info p-2 px-3 rounded'
            : 'badge fix_badge bg-primary p-2 px-3 rounded';

        return '<span class="' . $class . '">' . e(ucfirst((string) $status)) . '</span>';
    }
}
