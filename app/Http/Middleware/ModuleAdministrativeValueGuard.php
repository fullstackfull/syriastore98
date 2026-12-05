<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * P1-SEC-101 — A ROUTE-LEVEL RULE FOR AN ENUMERATED VALUE THAT A VENDORED ADMINISTRATIVE WRITER
 * PUTS ON A COLUMN WITH NO RULE, NO CAST AND NO ENUM.
 * =================================================================================================
 *
 * THE DEFECT. Two `Workdo\Marketing` handlers assign a request value straight onto a `varchar`:
 *
 *     Workdo\Marketing\app\Http\Controllers\AppointmentController::note_store()
 *         $appointment->status = $request->status;
 *     Workdo\Marketing\app\Http\Controllers\ContactController::note_store()
 *         $contacts->status    = $request->status;
 *
 * THE NAMESPACES ARE WRITTEN IN FULL ON PURPOSE AND MUST NOT BE SHORTENED. `CitedMethodsExistTest`
 * resolves a bare `Class::method()` citation against the classes declared under `app/`, `tests/`
 * and `database/`, and **no `packages/workdo/` class autoloads in the test environment** -- a hole
 * that gate records in its own docblock. `App\Http\Controllers\ContactController` exists and has
 * no `note_store()`, so the short form made a CORRECT citation of the vendored writer resolve to
 * the wrong class and report as a finding (measured 2026-12-04, one finding, on this line). The
 * full namespace matches no first-party class and no suffix of one, so the gate correctly declines
 * to speak for it, and a reader greps the real file.
 *
 * Neither has a `validate()` call, a FormRequest, a cast or an enum, and neither column is
 * constrained, so the column holds whatever was posted — measured through the real route, a value
 * no screen offers round-trips in verbatim. The two HTML readers of those columns are escaped
 * (`P1-SEC-98`), so what is left is a data-integrity defect and a feed for any future raw reader.
 * It is carried as a limb of its own because the owner's `J440` requires input validation,
 * context-specific output escaping AND equivalent protection at every affected sink to be
 * established BEFORE the global substring strip is retired — so this is a precondition of that
 * retirement whatever its own severity.
 *
 * WHY A HOST MIDDLEWARE. Both writers are in `packages/workdo/`, which is not edited here, so the
 * control is host-side. `P1-SEC-101` named the vehicles and ruled out the one that looks easiest:
 * a model `saving` observer would also judge every LATER save of a row whose value was already put
 * outside the set — by this very defect, by an import, or by a fixture — and would start refusing
 * unrelated updates to that row. A route-level rule judges only the value being posted.
 *
 * WHY THE SET IS NOT INVENTED. Each column has exactly two writers in the whole module: these
 * handlers, and the migration's own `->default('pending')`. Both note screens
 * (`marketing::appointments.add_note`, `marketing::contacts.add_note`) offer the status as a pair
 * of RADIO inputs — `pending` and `completed` — and there is no third screen, no bulk action and no
 * API writer. So {@see VALUE_RULES} is an enumeration of the shipped product, not a vocabulary
 * anyone here chose. It is also consistent with the list badge, whose vendored branch test is
 * `== 'pending'`.
 *
 * WHY IT IS NOT `required`, AND THIS IS MEASURED RATHER THAN INFERRED. Both note screens render the
 * radios with `checked` only when the stored value matches (`@if ($row->status == 'pending')`), so
 * for a row whose status is OUTSIDE the set — which is exactly the row this defect produces —
 * NEITHER radio is checked and a browser posts **no `status` field at all**. Demanding one would
 * refuse a merchant saving an ordinary note on precisely the rows the defect created, which is the
 * lockout this project has already shipped twice. So a value that is PRESENT is judged and absence
 * is left exactly as it behaves today: it hands the writer `null`, not a value of the caller's
 * choosing, and "the request chooses this string" is the whole finding.
 * `MarketingListStatusCellEscapingTest::test_a_note_saved_with_no_status_field_is_not_refused`
 * holds that half, so the distinction cannot be tidied away.
 *
 * THE OPERATOR IS NOT EXEMPT, deliberately, and for the reason `P1-SEC-68` established on
 * `ModuleAdministrativeRouteGuard`: this is a SHAPE question, not a WHOSE question. An out-of-set
 * value is a data-integrity defect whoever posts it, and the ownership guard that decides *whose*
 * row this is already runs separately (`ModuleRouteManifest`'s `store-row:` rules for both of these
 * uris). Nothing here duplicates or weakens that.
 *
 * REFUSAL SHAPE. A 403 for a POST / JSON / AJAX caller and a redirect back with an error flash
 * otherwise — never a 401, which the shipped Flutter app treats as a forced logout, and never
 * `ApiResponser::error()`, which answers HTTP 200. These are web modal posts, so the 403 arm is the
 * live one.
 *
 * THIS GUARD DOES NOTHING ON ANY OTHER ROUTE. It is keyed on the route NAME and returns `$next()`
 * for every name absent from {@see VALUE_RULES}.
 */
class ModuleAdministrativeValueGuard
{
    /**
     * Route name => field => the complete set of values the shipped screens can post.
     *
     * A SAFE SET, not a list of dangerous spellings — `CLAUDE.md` §3: a dangerous-spellings list is
     * always short by the one nobody thought of, so anything not in this array is refused by
     * default. The value must also be a STRING: a caller can post `status[]=...`, and an array
     * compared against a string set with a loose comparison is exactly the unthought-of spelling.
     *
     * @var array<string, array<string, list<string>>>
     */
    public const VALUE_RULES = [
        // POST appointment-note-store/{id?}  (Workdo\Marketing AppointmentController::note_store)
        'appointment.note.store' => ['status' => ['pending', 'completed']],
        // POST contact-note-store/{id?}      (Workdo\Marketing ContactController::note_store)
        'contact.note.store' => ['status' => ['pending', 'completed']],
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $name = $request->route()?->getName();

        if ($name === null || ! array_key_exists($name, self::VALUE_RULES)) {
            return $next($request);
        }

        foreach (self::VALUE_RULES[$name] as $field => $allowed) {
            // `exists()` rather than `has()`/`filled()`: presence is the question, and an empty
            // string posted for an enumerated column is itself a value no screen offers.
            if (! $request->exists($field)) {
                continue;
            }

            $value = $request->input($field);

            if (! is_string($value) || ! in_array($value, $allowed, true)) {
                return $this->deny($request);
            }
        }

        return $next($request);
    }

    private function deny(Request $request): Response
    {
        $message = __('Permission denied');

        return $request->expectsJson() || $request->isMethod('post') || $request->ajax()
            ? response()->json(['status' => false, 'message' => $message], 403)
            : redirect()->back()->with('error', $message);
    }
}
