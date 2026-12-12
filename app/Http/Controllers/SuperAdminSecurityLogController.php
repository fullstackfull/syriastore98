<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Policies\UserPolicy;
use App\Services\Observability\SecurityLogReader;
use Illuminate\Http\Request;

/**
 * THE OPERATOR'S SECURITY LOG — `P01-F7`'s reader half.
 * =================================================================================================
 *
 * `P01-F7` asks that the security-relevant log lines reach a channel an operator READS.
 * `SecurityLogReader` holds the whole argument for why this exists, what it is careful about, and
 * why it is a reader and not an alert; this class is the surface.
 *
 * WHY THE GATE IS IDENTITY AND NOT A PERMISSION. The reasoning is `SuperAdminHostClaimsController`'s
 * verbatim, and it is stronger here than anywhere: a merchant creates their own roles through the
 * product, so "holds permission X" is substantially self-assignable, while `users.type` is not —
 * and there is no super-admin bypass in Laratrust here, so `isAbleTo()` alone would REFUSE the
 * platform operator. A permission gate would be wrong in both directions at once. What this screen
 * shows is one file covering every tenant: store ids, gateway references, order ids, refusal
 * reasons. There is no honest per-tenant view of it, so there is no merchant-visible version.
 *
 * THE CHECK IS REPEATED IN THE ACTION even though the route carries `PlatformOperatorOnly`, for the
 * reason `CLAUDE.md` records: `RouteCollection::addToCollections()` keys on method+domain+uri, so a
 * later declaration of the same verb and URI REPLACES the earlier one and silently drops its
 * middleware — and `GAP-268` found a real duplicate in `routes/web.php`. `CLAUDE.md` also records
 * the converse trap, which is why `SecurityLogScreenDoorTest` drives this method DIRECTLY as well as over
 * HTTP: a handler-level check behind an `abort()`ing middleware is INVISIBLE to an HTTP test,
 * because the route answers 403 whether or not the handler checks anything.
 *
 * `instanceof User` FIRST, AND THE MUTATION TEST CORRECTED WHAT THIS PARAGRAPH SAID.
 * `UserPolicy::isOperator()` reads `->type` off an untyped actor with no class check of its own, and
 * `customers` has a `type` column with `'type'` in `Customer::$fillable`, so a `Customer` row typed
 * `super admin` satisfies it — which is the `GAP-307` shape. The first draft of this docblock said
 * the class clause is what refuses such a principal here. **It is not**: the guard is named
 * explicitly, so `auth('web')->user()` is NULL for a `customers` session however that session is
 * typed, and the refusal is the null. Removing the class clause left the typed-`Customer` cases
 * GREEN — a check passing for the wrong reason, which is the fourth way `CLAUDE.md` records tests
 * passing here. Both are kept and both are now driven: the named guard refuses a `customers`
 * session, and the class clause refuses a non-`User` IN the `web` guard, which is the state a later
 * change to a bare `auth()->user()` would create. `SecurityLogScreenDoorTest` drives that state
 * directly, so neither can decay into decoration.
 *
 * THE REFUSAL IS **403, NEVER 401**, because repo B's `lib/network/network.dart` maps any 401 to a
 * forced logout.
 *
 * WHAT IS READ FROM THE REQUEST, and it is the whole of it: a FILE BASENAME compared against the
 * names the reader itself found, a LEVEL compared against `SecurityLogReader::LEVELS`, and a free
 * text search used only as a substring. No path, no directory, no glob, no channel name. A log
 * viewer is the worst possible place to take a path from a caller, because the answer is file
 * contents — so the reader's contract is that a basename is a SELECTOR: a value matching nothing
 * simply selects nothing, which is why traversal needs no special case to refuse.
 */
class SuperAdminSecurityLogController extends Controller
{
    public function index(Request $request, SecurityLogReader $reader)
    {
        $this->refuseAnyoneButTheOperator();

        $files = $reader->files();
        $names = array_column($files, 'name');

        // A selector, never a path: an unknown value falls back to "every file", which is what the
        // screen shows with no filter at all. Nothing is concatenated into a filesystem path.
        $file = $request->input('file');
        $file = is_string($file) && in_array($file, $names, true) ? $file : null;

        $level = $request->input('level');
        $level = is_string($level) && in_array(strtolower($level), SecurityLogReader::LEVELS, true)
            ? strtolower($level)
            : null;

        $search = $request->input('q');
        $search = is_string($search) ? mb_substr(trim($search), 0, 120) : null;

        $result = $reader->records($file, $level, $search);

        return view('superadmin.security_log', [
            'files' => $files,
            'records' => $result['records'],
            'scanned' => $result['scanned'],
            'truncated' => $result['truncated'],
            'selectedFile' => $file,
            'selectedLevel' => $level,
            'search' => $search,
            'channel' => $reader->destinationChannel(),
            'retentionDays' => $reader->retentionDays(),
            'admitsTheInventory' => $reader->destinationAdmitsTheInventory(),
            'maxRecords' => SecurityLogReader::MAX_RECORDS,
        ]);
    }

    /** 403, NEVER 401 — the shipped Flutter app force-logs-out on any 401. */
    private function refuseAnyoneButTheOperator(): void
    {
        $user = auth('web')->user();

        if (! $user instanceof User || ! UserPolicy::isOperator($user)) {
            abort(403);
        }
    }
}
