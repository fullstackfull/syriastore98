<?php

/**
 * THE NAMESPACED `curl_exec()` / `curl_error()` SHIMS. Required from `tests/bootstrap.php`.
 * =================================================================================================
 *
 * PHP resolves an UNQUALIFIED function call against the CURRENT namespace first and only then
 * against the global one. So a `curl_exec()` declared here inside `App\Http\Controllers` shadows
 * the real one for every `curl_exec(...)` written without a leading backslash in a file that
 * declares that namespace — which is every raw curl site in `app/` outside the global namespace.
 *
 * It is loaded ONLY by the PHPUnit bootstrap, so production resolves the real functions and nothing
 * in `app/` changes. See {@see \Tests\Support\Security\StrayOutboundCall} for the measurement that
 * made this necessary, for why the shim answers `false` rather than throwing, and for the complete
 * list of what it cannot see.
 *
 * ## THE NAMESPACE LIST IS A DECLARATION, AND IT IS ASSERTED IN BOTH DIRECTIONS
 *
 * {@see \Tests\Unit\Security\NoTestReachesALivePaymentHostTest} walks `app/` for raw curl sites and
 * compares the namespaces it finds against the ones declared here. A new namespace that opens a
 * curl handle fails that census, so it cannot arrive unshimmed; a namespace declared here that no
 * longer holds one also fails it, so the list shrinks honestly.
 *
 * A NEW FILE in an already-declared namespace needs nothing — `App\Http\Controllers` covers every
 * controller that will ever be written. That is why the declaration is per NAMESPACE and not per
 * file: the coarser key is the one that cannot go stale.
 *
 * ## WHY NOT GENERATE THESE FROM THE SCAN
 *
 * It would need `eval()` in the test bootstrap — the one file in this repository whose whole job is
 * to be auditable before anything else runs (`tests/bootstrap.php` is Layer 0 of the database
 * isolation). A six-line static list that a census checks is strictly better than a generated one
 * nobody can read.
 */

namespace App\Http\Controllers {
    function curl_exec($handle) { return \Tests\Support\Security\StrayOutboundCall::intercept(__NAMESPACE__, $handle); }
    function curl_error($handle) { return \Tests\Support\Security\StrayOutboundCall::errorFor($handle); }
}

namespace App\Services {
    function curl_exec($handle) { return \Tests\Support\Security\StrayOutboundCall::intercept(__NAMESPACE__, $handle); }
    function curl_error($handle) { return \Tests\Support\Security\StrayOutboundCall::errorFor($handle); }
}

namespace App\Models {
    function curl_exec($handle) { return \Tests\Support\Security\StrayOutboundCall::intercept(__NAMESPACE__, $handle); }
    function curl_error($handle) { return \Tests\Support\Security\StrayOutboundCall::errorFor($handle); }
}

namespace App\Khalti {
    function curl_exec($handle) { return \Tests\Support\Security\StrayOutboundCall::intercept(__NAMESPACE__, $handle); }
    function curl_error($handle) { return \Tests\Support\Security\StrayOutboundCall::errorFor($handle); }
}

namespace App\Coingate {
    function curl_exec($handle) { return \Tests\Support\Security\StrayOutboundCall::intercept(__NAMESPACE__, $handle); }
    function curl_error($handle) { return \Tests\Support\Security\StrayOutboundCall::errorFor($handle); }
}

namespace App\Package {
    function curl_exec($handle) { return \Tests\Support\Security\StrayOutboundCall::intercept(__NAMESPACE__, $handle); }
    function curl_error($handle) { return \Tests\Support\Security\StrayOutboundCall::errorFor($handle); }
}
