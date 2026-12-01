<?php

/**
 * GAP-460 -- CAN THE PLATFORM OPERATOR ACTUALLY USE THE SURFACES THAT EXIST FOR THEM?
 * =================================================================================================
 *
 * THE QUESTION THIS ANSWERS, and it is a breadth question rather than a bug report.
 * `StorePolicy::administerIdentity()` requires `isAbleTo('Edit User')` with the operator test
 * SECOND. CLAUDE.md's most emphatic authorization rule is that `isAbleTo()` alone REFUSES the
 * platform operator -- there is no super-admin bypass and operator status is a string comparison on
 * `users.type`. So how many operator-facing gates are shaped that way, and for how many of them is
 * the required permission one the operator is never granted?
 *
 * THE DECISIVE FACT, measured by `verify-operator-edit-user-grant-on-mysql.php` and NOT assumed
 * here: `Utility::addNewData()` -- which runs on every successful login and from
 * `PermissionTableSeeder` itself -- grants the role named `super admin` exactly the names in its
 * own `$superadminNewPermission` array, and nothing else. So an `isAbleTo('X')` gate with no
 * operator limb admits the operator if and only if `X` is in that array. Everything else is a
 * permanent refusal of the one principal the surface exists for -- the shape
 * `App\Http\Middleware\FinancePermission` records happening once already for six unseeded finance
 * names.
 *
 * THE SAFE SET IS ENUMERATED, NOT THE DANGEROUS ONE. CLAUDE.md: a list of dangerous spellings is
 * always short by the one nobody thought of, and this project has paid for that repeatedly (a
 * concatenation census keyed on `'literal' . $var` reported one dynamic SQL site where there were
 * fifteen). So a gate is SAFE here only if it falls into one of three enumerated classes, and
 * anything else is SUSPECT **by default**:
 *
 *   S1  AN OPERATOR LIMB IS PRESENT ANYWHERE ON THE DECIDING PATH -- the method's own body plus
 *       the bodies of the same class's methods it calls, transitively, to a bounded depth
 *       (`decidingPath()`). Both spellings of the test are read -- the `isOperator` helper and
 *       CLAUDE.md's `strtolower(trim($u->type)) === 'super admin'` -- because reading only the
 *       helper name is the blind spot that made the sibling census measure 15 where there are 36.
 *       **AND THE PATH IS WALKED STRUCTURALLY RATHER THAN BY A LONGER SPELLING LIST**, which is the
 *       correction a first draft needed: `OrderPolicy::allow()` asks the question through
 *       `$this->isPlatformAdmin($actor)` and a spelling-only reading reported FIVE operator-first
 *       abilities as having no limb at all. Widening the list would have made the SAFE set as
 *       unreliable as a dangerous-spelling list; reading the helper's own body does not.
 *   S2  THE PERMISSION IS GRANTED to the role named `super admin` by `addNewData()`, so the
 *       operator passes the gate without a limb.
 *   S3  THE GATE IS NOT ON AN OPERATOR SURFACE -- no route carrying `PlatformOperatorOnly`
 *       reaches it and the operator's own menu does not list it.
 *
 * HOW OPERATOR REACHABILITY IS KEYED. On `$route->getActionName()` from the BOOTED route table,
 * never on uri words, verbs or a prefix -- CLAUDE.md §7 records four completeness claims that
 * missed what they claimed because they were keyed on spelling. The operator surface is the union
 * of (a) every route carrying `PlatformOperatorOnly` and (b) every route named by
 * `SuperAdminMenuListener`, which is the product's own statement of what the operator may click.
 *
 * WHAT IT CANNOT SEE, STATED RATHER THAN IMPLIED:
 *   - a gate inside a Blade view (`@permission`) hides a control without refusing the request;
 *     counted separately and not folded into the figure;
 *   - a permission a vendored module seeds from its own `PermissionTableSeeder` -- modules are off
 *     here, and `addNewData()` is the HOST mechanism, not the only one;
 *   - a gate reached through a helper more than ONE call deep from the deciding method;
 *   - a route the operator reaches through the ordinary `auth` group with no identity middleware
 *     and no menu entry. That is the complement of (a) and (b) and is genuinely unbounded, which
 *     is why the figure below is about the ENUMERATED operator surface and says so.
 *
 * Exit 0 always: this is a census, not a gate. The figure is the output.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\Route;

$root = dirname(__DIR__, 4);

/* ---------------------------------------------------------------- the grant set, parsed from source */

$utility = file_get_contents($root . '/app/Models/Utility.php');

$start = strpos($utility, '$superadminNewPermission = [');
if ($start === false) {
    fwrite(STDERR, "PRECONDITION NOT MET: `\$superadminNewPermission = [` is not in Utility.php.\n");
    exit(2);
}
$end = strpos($utility, '];', $start);
$literal = substr($utility, $start, $end - $start);

preg_match_all('/[\'"]([^\'"]+)[\'"]/', $literal, $m);
$grantedToOperator = array_values(array_unique($m[1]));

if (count($grantedToOperator) < 10) {
    fwrite(STDERR, "PRECONDITION NOT MET: parsed only " . count($grantedToOperator) . " granted names.\n");
    exit(2);
}

/* ---------------------------------------------------------------- source helpers */

/** Comments out, with the LEXER. A regex over `//.*$` with the `s` modifier eats the whole file. */
function withoutComments(string $php): string
{
    $out = '';
    foreach (token_get_all($php) as $token) {
        if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        $out .= is_array($token) ? $token[1] : $token;
    }

    return $out;
}

/** The body of one method, by brace matching over the comment-stripped source. */
function methodBody(string $source, string $method): ?string
{
    if (! preg_match('/function\s+' . preg_quote($method, '/') . '\s*\(/', $source, $mm, PREG_OFFSET_CAPTURE)) {
        return null;
    }

    $i = $mm[0][1];
    $open = strpos($source, '{', $i);
    if ($open === false) { return null; }

    $depth = 0;
    for ($k = $open, $n = strlen($source); $k < $n; $k++) {
        if ($source[$k] === '{') { $depth++; }
        elseif ($source[$k] === '}') {
            $depth--;
            if ($depth === 0) { return substr($source, $i, $k - $i + 1); }
        }
    }

    return null;
}

/** BOTH spellings of the operator test, because reading only the helper is the measured blind spot. */
function hasOperatorLimb(string $code): bool
{
    return str_contains($code, 'isOperator')
        || str_contains($code, "'super admin'")
        || str_contains($code, '"super admin"')
        || str_contains($code, 'PLATFORM_ADMIN');
}

/**
 * THE DECIDING PATH of a method: its own body plus the bodies of the same class's methods it
 * calls, transitively, to a bounded depth.
 *
 * WHY TRANSITIVE AND NOT ONE LEVEL. `OrderPolicy::updatePaymentStatus()` is
 * `return $this->allow($actor, $order, 'Manage Order');`, `allow()` asks the operator question
 * through `$this->isPlatformAdmin($actor)`, and the operator spelling is therefore TWO calls away.
 * A one-level reading reported four `OrderPolicy` abilities as having no operator limb when every
 * one of them is operator-FIRST, which is the safe-set direction of the spelling mistake: the
 * census would have accused correct code and said nothing about where the real risk is.
 *
 * THE DEPTH IS BOUNDED AND THE BOUND IS REPORTED. Three levels covers every path in `app/Policies`
 * measured here; a gate reached more deeply than that is listed as `@depth` rather than assumed
 * safe, because "I did not look" and "it is fine" are the two answers this project keeps
 * conflating.
 *
 * @return array{code: string, operator_at: int|null, truncated: bool}
 *         `operator_at` is the offset IN THE TOP METHOD at which the operator question is first
 *         asked -- a direct spelling, or the call to a helper that asks it -- so limb ORDER is
 *         measured where a reader sees it.
 */
function decidingPath(string $source, string $method, int $depth = 3): array
{
    $top = methodBody($source, $method);

    if ($top === null) {
        return ['code' => '', 'operator_at' => null, 'truncated' => false];
    }

    $code = $top;
    $operatorAt = null;
    $truncated = false;

    if (hasOperatorLimb($top)) {
        foreach (['isOperator', "'super admin'", '"super admin"', 'PLATFORM_ADMIN'] as $needle) {
            $at = strpos($top, $needle);
            if ($at !== false && ($operatorAt === null || $at < $operatorAt)) { $operatorAt = $at; }
        }
    }

    /* Each direct call in the TOP body, with the offset a reader would see it at. */
    preg_match_all('/\$this->([A-Za-z_][A-Za-z0-9_]*)\(/', $top, $hm, PREG_OFFSET_CAPTURE);

    foreach ($hm[1] as $index => $hit) {
        $callAt = $hm[0][$index][1];

        /* Walk this one branch to the bound, accumulating bodies. */
        $seen = [$method => true];
        $frontier = [$hit[0]];
        $branch = '';

        for ($level = 0; $level < $depth && $frontier !== []; $level++) {
            $next = [];
            foreach ($frontier as $name) {
                if (isset($seen[$name])) { continue; }
                $seen[$name] = true;

                $body = methodBody($source, $name);
                if ($body === null) { continue; }
                $branch .= "\n" . $body;

                preg_match_all('/\$this->([A-Za-z_][A-Za-z0-9_]*)\(/', $body, $inner);
                foreach (array_unique($inner[1]) as $callee) { $next[] = $callee; }
            }
            $frontier = $next;
        }

        if ($frontier !== []) { $truncated = true; }

        $code .= $branch;

        if (hasOperatorLimb($branch) && ($operatorAt === null || $callAt < $operatorAt)) {
            $operatorAt = $callAt;
        }
    }

    return ['code' => $code, 'operator_at' => $operatorAt, 'truncated' => $truncated];
}

/**
 * Every permission name this code asks `isAbleTo` / `hasPermission` for.
 *
 * A LITERAL-ONLY REGEX DROPPED THE FINDING THIS CENSUS WAS WRITTEN ABOUT. The first form of this
 * function matched `isAbleTo('...')` with a quoted argument and nothing else, so
 * `StorePolicy::administerIdentity()` -- whose argument is `self::PERMISSION` -- produced an EMPTY
 * set, fell through the `$asked === []` arm and was reported as having no gate at all. The one
 * policy the task exists to measure was invisible to the instrument. That is CLAUDE.md's rule
 * exactly: a list of spellings is always short by the one nobody thought of, so the resolvable
 * forms are enumerated and EVERYTHING ELSE is returned as the marker `@dynamic`, which the caller
 * must treat as suspect rather than as absent.
 *
 * @param  class-string|null  $context  the class the code lives in, so `self::` can be resolved
 * @return list<string> permission names, plus `@dynamic` once for each call this cannot resolve
 */
function permissionsAsked(string $code, ?string $context = null): array
{
    $names = [];

    /* Every call, whatever its argument -- then decide what the argument was. */
    preg_match_all(
        '/(?:isAbleTo|hasPermission|ableTo)\(\s*([^,)]*)/',
        $code,
        $m
    );

    foreach ($m[1] as $argument) {
        $argument = trim($argument);

        if ($argument === '') { $names[] = '@dynamic'; continue; }

        /* 1. a quoted literal */
        if (preg_match('/^[\'"]([^\'"]+)[\'"]$/', $argument, $lm)) {
            $names[] = $lm[1];
            continue;
        }

        /* 2. a class constant -- `self::PERMISSION`, `static::X`, `Foo\Bar::X` */
        /* NO BACKSLASH INSIDE THE CHARACTER CLASS. The first form wrote `[A-Za-z_\\\\]` in a
           single-quoted PHP string, which is ONE backslash in the pattern, so `\\]` escaped the
           closing bracket and the class swallowed the rest -- the pattern then failed to compile and
           every constant fell through to `@dynamic`, including the one this census was written for.
           The class separator is normalised away instead, so the pattern has no escape in it. */
        $flattened = str_replace('\\', '|', $argument);

        if (preg_match('/^(self|static|[A-Za-z_|][A-Za-z0-9_|]*)::([A-Z_][A-Z0-9_]*)$/', $flattened, $cm)) {
            $cm[1] = str_replace('|', '\\', $cm[1]);
            $owner = in_array($cm[1], ['self', 'static'], true) ? $context : ltrim($cm[1], '\\');

            if ($owner !== null) {
                try {
                    $reflected = new ReflectionClass($owner);
                    if ($reflected->hasConstant($cm[2])) {
                        $value = $reflected->getConstant($cm[2]);
                        if (is_string($value)) { $names[] = $value; continue; }
                    }
                } catch (\Throwable $e) {
                    /* fall through to @dynamic: unresolved is suspect, never absent */
                }
            }

            $names[] = '@dynamic';
            continue;
        }

        /* 3. anything else -- a variable, a concatenation, a function call */
        $names[] = '@dynamic';
    }

    return array_values(array_unique($names));
}

$fileCache = [];
function strippedFile(string $path): string
{
    global $fileCache;

    return $fileCache[$path] ??= withoutComments(file_get_contents($path));
}

/* ---------------------------------------------------------------- the operator surface */

$routes = Route::getRoutes();

$operatorSurface = [];   // action name => list of reasons
$identityGated = 0;

foreach ($routes as $route) {
    /* `middleware()`, NOT `gatherMiddleware()`, and the difference is not style.
       `gatherMiddleware()` asks the route for its CONTROLLER middleware, which RESOLVES the
       controller out of the container -- `SspayController::__construct()` then reads `users` and
       this script died on a missing sqlite file before counting anything. `middleware()` reads the
       route's own and its groups', which is where every `PlatformOperatorOnly` is applied, and it
       is also the exact spelling `OperatorPlanDeletionApprovalTest::carriesTheOperatorGate()`
       measures its pinned figures with -- so this census and that one cannot disagree. */
    $isIdentityGated = false;
    foreach (array_filter($route->middleware(), 'is_string') as $mw) {
        if (str_contains($mw, 'PlatformOperatorOnly')) { $isIdentityGated = true; }
    }

    if (! $isIdentityGated) { continue; }

    $identityGated++;
    $action = ltrim((string) $route->getActionName(), '\\');
    $operatorSurface[$action]['identity'] = true;
}

/* The operator's own menu: the product's statement of what the operator may click. */
$menuSource = withoutComments(file_get_contents($root . '/app/Listeners/SuperAdminMenuListener.php'));
preg_match_all("/'route'\s*=>\s*'([^']+)'/", $menuSource, $mm);
$menuRouteNames = array_values(array_filter(array_unique($mm[1])));

$menuPermissions = [];
preg_match_all("/'permission'\s*=>\s*'([^']*)'/", $menuSource, $pm);
foreach ($pm[1] as $p) {
    if ($p !== '') { $menuPermissions[] = $p; }
}
$menuPermissions = array_values(array_unique($menuPermissions));

foreach ($menuRouteNames as $name) {
    $route = Route::getRoutes()->getByName($name);
    if (! $route) { continue; }
    $operatorSurface[ltrim((string) $route->getActionName(), '\\')]['menu'] = true;
}

/* ---------------------------------------------------------------- classify each surface handler */

$safeS1 = [];       // an operator limb is present
$safeS2 = [];       // every permission it asks for is granted to the operator
$safeNoGate = [];   // the handler asks for no permission at all
$suspect = [];      // SUSPECT BY DEFAULT

$unreadable = [];

foreach (array_keys($operatorSurface) as $action) {
    if (! str_contains($action, '@')) {
        $unreadable[] = $action . ' (closure or invokable)';
        continue;
    }

    [$class, $method] = explode('@', $action, 2);

    try {
        $reflection = new ReflectionClass($class);
        $path = $reflection->getFileName();
    } catch (\Throwable $e) {
        $unreadable[] = $action . ' (not reflectable)';
        continue;
    }

    if (! $path || ! is_file($path)) {
        $unreadable[] = $action . ' (no file)';
        continue;
    }

    $source = strippedFile($path);
    $body = methodBody($source, $method);

    if ($body === null) {
        $unreadable[] = $action . ' (method body not found)';
        continue;
    }

    /* The deciding method usually delegates -- `$this->mayUseOrderScreen(...)` is the real gate for
       `OrderController`, and reading only `store()` would call it ungated. */
    $path = decidingPath($source, $method);
    $decision = $path['code'];

    $asked = permissionsAsked($decision, $class);

    if ($path['operator_at'] !== null) {
        $safeS1[$action] = $asked;
        continue;
    }

    if ($asked === []) {
        $safeNoGate[$action] = true;
        continue;
    }

    $ungranted = array_values(array_diff($asked, $grantedToOperator));

    if ($ungranted === []) {
        $safeS2[$action] = $asked;
        continue;
    }

    $suspect[$action] = $ungranted;
}

/* ---------------------------------------------------------------- policies: where limb ORDER lives */

$policyFindings = [];

foreach (glob($root . '/app/Policies/*.php') as $policyPath) {
    $source = strippedFile($policyPath);
    $class = 'App\\Policies\\' . basename($policyPath, '.php');

    preg_match_all('/function\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $source, $fm);

    foreach (array_unique($fm[1]) as $method) {
        $body = methodBody($source, $method);
        if ($body === null) { continue; }

        $path = decidingPath($source, $method);
        $decision = $path['code'];

        $asked = permissionsAsked($decision, $class);
        if ($asked === []) { continue; }

        $limb = $path['operator_at'] !== null;

        /* Which comes FIRST in the text -- the permission question or the operator question?
           That is the whole of the StorePolicy finding, so it is measured rather than described. */
        $permAt = null;
        if (preg_match('/(?:isAbleTo|hasPermission)\(/', $body, $x, PREG_OFFSET_CAPTURE)) {
            $permAt = $x[0][1];
        }
        $opAt = $path['operator_at'];

        $ungranted = array_values(array_diff($asked, $grantedToOperator));

        $policyFindings[] = [
            'ability' => $class . '::' . $method,
            'asked' => $asked,
            'ungranted' => $ungranted,
            'operator_limb' => $limb,
            'permission_first' => $limb && $permAt !== null && $opAt !== null && $permAt < $opAt,
            'truncated' => $path['truncated'],
        ];
    }
}

/* ---------------------------------------------------------------- Blade: visibility, not refusal */

$bladeGates = 0;
$bladeFiles = [];
foreach (['resources/views'] as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir));
    foreach ($it as $f) {
        if (! $f->isFile() || ! str_ends_with($f->getFilename(), '.blade.php')) { continue; }
        $raw = file_get_contents($f->getPathname());
        $noBladeComments = preg_replace('/\{\{--.*?--\}\}/s', '', $raw);
        $n = preg_match_all('/(?:isAbleTo|@permission)\(/', $noBladeComments);
        if ($n > 0) { $bladeGates += $n; $bladeFiles[] = str_replace($root . '/', '', $f->getPathname()); }
    }
}

/* ---------------------------------------------------------------- report */

echo "GAP-460 -- OPERATOR PERMISSION LOCKOUT CENSUS\n";
echo "=============================================\n\n";

echo "THE GRANT SET -- what `Utility::addNewData()` gives the role named `super admin`\n";
echo "-------------------------------------------------------------------------------\n";
echo "  names granted: " . count($grantedToOperator) . "\n";
echo "  " . implode("\n  ", $grantedToOperator) . "\n\n";

echo "THE OPERATOR SURFACE -- keyed on getActionName() off the booted route table\n";
echo "---------------------------------------------------------------------------\n";
echo "  routes carrying PlatformOperatorOnly : {$identityGated}\n";
echo "  menu route names resolved            : " . count($menuRouteNames) . "\n";
echo "  distinct handlers on the surface     : " . count($operatorSurface) . "\n";
echo "  not readable by this census          : " . count($unreadable) . "\n";
foreach ($unreadable as $u) { echo "      {$u}\n"; }
echo "\n";

echo "THE SAFE SET, ENUMERATED\n";
echo "------------------------\n";
echo "  S1  an operator limb is present            : " . count($safeS1) . "\n";
echo "  S2  every permission asked is granted      : " . count($safeS2) . "\n";
echo "  --  the handler asks for no permission     : " . count($safeNoGate) . "\n";
echo "  SUSPECT (anything else, by default)        : " . count($suspect) . "\n\n";

if ($suspect !== []) {
    echo "  SUSPECT HANDLERS -- the operator passes the identity gate and is then refused by\n";
    echo "  their own handler, because the permission it requires is never granted to them:\n\n";
    foreach ($suspect as $action => $ungranted) {
        echo "      {$action}\n          needs, and is not granted: " . implode(', ', $ungranted) . "\n";
    }
    echo "\n";
}

echo "  S2 DETAIL -- gates with no limb that the operator nevertheless passes:\n";
foreach ($safeS2 as $action => $asked) {
    echo "      {$action}  <- " . implode(', ', $asked) . "\n";
}
echo "\n";

echo "THE OPERATOR'S MENU -- permissions it gates visibility on\n";
echo "---------------------------------------------------------\n";
$menuUngranted = array_values(array_diff($menuPermissions, $grantedToOperator));
echo "  entries carrying a permission : " . count($menuPermissions) . "\n";
echo "  of those, NOT granted         : " . count($menuUngranted) . "\n";
foreach ($menuPermissions as $p) {
    $mark = in_array($p, $grantedToOperator, true) ? 'granted    ' : 'NOT GRANTED';
    echo "      [{$mark}] {$p}\n";
}
echo "\n";

echo "POLICIES -- where limb ORDER is the question\n";
echo "--------------------------------------------\n";
printf("  %-56s %-18s %-9s %-11s%s\n", 'ability', 'permission', 'op limb', 'perm first', 'depth');
foreach ($policyFindings as $f) {
    printf(
        "  %-56s %-18s %-9s %-11s%s%s\n",
        $f['ability'],
        implode(',', $f['asked']),
        $f['operator_limb'] ? 'yes' : 'NO',
        $f['permission_first'] ? 'YES' : 'no',
        $f['truncated'] ? ' @depth' : '',
        $f['ungranted'] !== [] ? '   <- UNGRANTED: ' . implode(',', $f['ungranted']) : ''
    );
}
echo "\n";

echo "BLADE GATES -- visibility only; a hidden control is not a refused request\n";
echo "------------------------------------------------------------------------\n";
echo "  gate expressions in views : {$bladeGates} across " . count($bladeFiles) . " files\n";
echo "  (counted and NOT folded into the figure above: hiding a link does not refuse the route)\n\n";

echo "=============================================\n";
echo "FIGURE: " . count($suspect) . " of " . count($operatorSurface)
    . " handlers on the enumerated operator surface are suspect.\n";

exit(0);
