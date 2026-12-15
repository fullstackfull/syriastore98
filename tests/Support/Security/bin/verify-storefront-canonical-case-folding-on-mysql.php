<?php

/**
 * P03-MP-01 §8 RESIDUAL 5 -- PROVE THE CASE-FOLDING DUPLICATE-URL CASE ON A REAL MariaDB/MySQL.
 *
 * WHY A SCRIPT AND NOT A TEST, stated as the residual itself stated it: `Store::where('slug', …)`
 * -- every storefront store resolver, `StorefrontSeo::forRequest()` included -- runs under the
 * COLUMN'S COLLATION. The suite runs on SQLite `:memory:`, where `=` over a `varchar` is
 * case-SENSITIVE, so `/SEO-STORE-A/home` answers 404 there and the duplicate address this residual
 * is about DOES NOT EXIST in any Feature test. A test written against the suite's engine would
 * therefore pass for the wrong reason -- it would assert that an address nobody can reach
 * canonicalises correctly. On this server the same URL resolves the store, so the duplicate is
 * real and the normalisation is doing work.
 *
 * A conditionally-skipped test could not cover it either: it would break the declared outcome set
 * in `.github/known-test-outcomes.json`, which requires every skip to be named.
 *
 * WHAT IS UNDER TEST. `StorefrontSeo::urlWithoutLocale()` rebuilds the page's address with
 * `$parameters['storeSlug'] = $this->store->slug;` -- the STORED value, overwriting whatever the
 * route matched. Every published head value derives from it: `canonicalUrl()`, `alternateUrls()`
 * (the `hreflang` set) and, through `StorefrontPageMeta::pageUrl()`, the `og:url` and
 * `twitter:url` that `metaKeywordSetting()` prints. So one case-folded request is collapsed to one
 * address in all four places, or in none of them.
 *
 * THE MECHANISM CONTROL IS THE CHECK THAT EARNS THIS SCRIPT (D3 below). "The canonical is the
 * STORED slug" and "the canonical is `strtolower()` of the requested slug" are indistinguishable
 * on real data, because the THREE HOST writers of `stores.slug` emit lower case: `User::slugs()`
 * lower-cases on the mint path, `Api\DashboardController`'s store-settings endpoint runs
 * `Str::slug()`, and `AppSettingController::ThemeSettings()` validates `regex:/^[a-z0-9-]+$/`. (The
 * FOURTH writer, measured 2026-12-13, constrains no characters at all -- see the note below.) A row
 * whose slug carries upper case is therefore inserted DIRECTLY here, at the row level, as a probe,
 * and it is the only way to tell the two implementations apart on host-written data.
 *
 * **AND THE PREMISE OF THAT PROBE CHANGED ON 2026-12-13: A MERCHANT CAN NOW BE SHOWN TO MAKE SUCH A
 * ROW.** The `P1-SEC-99` writer census measured a FOURTH writer of `stores.slug` -- the vendored
 * Marketing business-card save -- which assigns `$request->slug` with no character rule at all, so an
 * upper-case slug is reachable through a merchant screen and not only by a direct insert. The
 * host-side rule added for that finding refuses a reserved slug, a non-single-path-segment and an
 * absent one, and DELIBERATELY NOT a character grammar (that decides the storefront's public identity
 * space and is P1-SEC-99's open, owner-facing limb). So D3 is stronger than this docblock claimed: the
 * two implementations diverge on data the product CAN write. The writer set is listed on
 * `Store::RESERVED_SLUGS`' docblock.
 *
 * MUTATION-PROVED, BOTH WAYS, ON THIS SERVER. Removing
 * `$parameters['storeSlug'] = $this->store->slug;` fails **10 of the 21** checks -- B2, B3, B4, B5,
 * C1, C2, C3, C4, C5 and D3 -- so the body of this script is not passing because the question is
 * trivially satisfiable. Replacing that line with `strtolower()` of the REQUESTED slug fails
 * **exactly one**, D3: every other check reads clean, because on data the product can write the
 * two implementations are identical. That is the measurement the mechanism control exists for, and
 * it is why D3 is not decoration.
 *
 * WHAT IT NEVER DOES. It never touches a database it did not create: the name carries a
 * `canonical_case_verify` prefix plus the process id, is created at the start and dropped at the
 * end, and the script refuses any name that does not say it is throwaway. It makes no outbound
 * request, reads no production data and writes nothing outside that database.
 *
 * PRECONDITIONS, checked rather than assumed:
 *   - a reachable MariaDB/MySQL server and an account that may CREATE and DROP DATABASE;
 *   - this repository's `vendor/` installed.
 *
 * In a container with no server: `apt-get update && apt-get install -y mariadb-server`, then
 * `service mariadb start`. MariaDB's `root` authenticates by unix socket, so PDO over `127.0.0.1`
 * answers "Access denied" while the CLI works -- pass the socket.
 *
 * Usage:
 *   php tests/Support/Security/bin/verify-storefront-canonical-case-folding-on-mysql.php
 *   CANONICAL_MYSQL_SOCKET=/run/mysqld/mysqld.sock php tests/Support/Security/bin/verify-storefront-canonical-case-folding-on-mysql.php
 *
 * Exit status: 0 = every check passed · 1 = a check failed · 2 = a precondition was not met.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Store;
use App\Support\Seo\PublicLocales;
use App\Support\Storefront\StorefrontSeo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

$database = getenv('CANONICAL_MYSQL_DATABASE') ?: ('canonical_case_verify_' . getmypid());

if (! preg_match('/verify/i', $database)) {
    fwrite(STDERR, "Refusing a database whose name does not say it is throwaway: {$database}\n");
    exit(2);
}

/*
 * AUTO-DISCOVERY IS SKIPPED WHEN THE CALLER NAMED A HOST. Laravel's `MySqlConnector::hasSocket()`
 * is `isset && ! empty`, and `getDsn()` then ignores `host` and `port` ENTIRELY -- so without this
 * guard, `CANONICAL_MYSQL_HOST=other-server` on a box with a local socket would connect LOCALLY and
 * report a measurement of the wrong server. The same guard is in every sibling script in this
 * directory; see `verify-metric-layer-on-mysql.php` for where it came from.
 */
$socket = getenv('CANONICAL_MYSQL_SOCKET');
$hostWasNamed = getenv('CANONICAL_MYSQL_HOST') !== false && getenv('CANONICAL_MYSQL_HOST') !== '';
if ($socket === false && ! $hostWasNamed) {
    foreach (['/run/mysqld/mysqld.sock', '/var/run/mysqld/mysqld.sock', '/tmp/mysql.sock'] as $c) {
        if (file_exists($c)) { $socket = $c; break; }
    }
}

$connection = [
    'driver' => 'mysql',
    'host' => getenv('CANONICAL_MYSQL_HOST') ?: '127.0.0.1',
    'port' => getenv('CANONICAL_MYSQL_PORT') ?: '3306',
    'unix_socket' => $socket ?: '',
    'database' => $database,
    'username' => getenv('CANONICAL_MYSQL_USERNAME') ?: 'root',
    'password' => getenv('CANONICAL_MYSQL_PASSWORD') ?: '',
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    'strict' => true,
    'modes' => [
        'ONLY_FULL_GROUP_BY',
        'STRICT_TRANS_TABLES',
        'NO_ZERO_IN_DATE',
        'NO_ZERO_DATE',
        'ERROR_FOR_DIVISION_BY_ZERO',
        'NO_ENGINE_SUBSTITUTION',
    ],
];

$bootstrapConnection = $connection;
$bootstrapConnection['database'] = null;

config(['database.connections.canonical_bootstrap' => $bootstrapConnection]);
config(['database.connections.canonical_fresh' => $connection]);

/*
 * THE CACHE IS FORCED TO `array`. `Store` is one of the `Cachable` models (CLAUDE.md §"Model
 * caching"), and this script seeds rows with raw `DB::table()` inserts, which never reach the model
 * layer. An `array` store cannot carry a reading from a previous run of this script into this one.
 */
config(['cache.default' => 'array']);

$checks = 0; $failures = 0;

function check(string $what, bool $ok, string $detail = ''): void
{
    global $checks, $failures;
    $checks++;
    if ($ok) { echo "  ok    {$what}\n"; return; }
    $failures++;
    echo "  FAIL  {$what}" . ($detail !== '' ? " -- {$detail}" : '') . "\n";
}

/**
 * The SEO facts for a storefront URL, resolved exactly as a real request resolves them: the router
 * matches the URL and binds the parameters, and `forRequest()` reads `storeSlug` off the MATCHED
 * ROUTE. Nothing here supplies the slug by hand -- which matters, because a probe that handed
 * `forRequest()` its own parameter could not witness what the router matched, and the router is
 * half of the duplicate-address question.
 */
function seoFor(string $url): ?StorefrontSeo
{
    $request = Request::create($url, 'GET');

    try {
        $route = Route::getRoutes()->match($request);
    } catch (\Throwable $e) {
        return null;
    }

    $request->setRouteResolver(static fn () => $route);
    app()->instance('request', $request);

    return StorefrontSeo::forRequest($request);
}

function matchedRoute(string $url): ?\Illuminate\Routing\Route
{
    try {
        return Route::getRoutes()->match(Request::create($url, 'GET'));
    } catch (\Throwable) {
        return null;
    }
}

// ------------------------------------------------------------------ preconditions

try {
    DB::connection('canonical_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
    DB::connection('canonical_bootstrap')->statement(
        "CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
    );
} catch (\Throwable $e) {
    fwrite(STDERR, "PRECONDITION NOT MET: cannot create a throwaway database -- {$e->getMessage()}\n");
    exit(2);
}

$exit = 0;

try {
    config(['database.default' => 'canonical_fresh']);
    DB::purge('canonical_fresh');

    echo "Server: " . DB::connection('canonical_fresh')->selectOne('SELECT VERSION() v')->v . "\n";
    echo "Database: {$database}\n\n";

    echo "Running migrations...\n";
    Artisan::call('migrate', ['--database' => 'canonical_fresh', '--force' => true]);
    echo "  done\n\n";

    foreach (['users', 'stores'] as $table) {
        if (! DB::getSchemaBuilder()->hasTable($table)) {
            fwrite(STDERR, "PRECONDITION NOT MET: migrations did not create `{$table}`.\n");
            exit(2);
        }
    }

    // -------------------------------------------------------------- fixture

    $now = now();

    /*
     * THE OWNER EMAIL IS KEYED ON A COUNTER, NOT ON THE SLUG, and that is this server's doing:
     * `users.email` carries a unique index under the same case-insensitive collation, so
     * `dupcase-store` and `DUPCASE-STORE` -- the two rows D4 needs -- collided on
     * `users_email_unique` when the email was derived from the slug. On SQLite they would not have.
     */
    $storeSeq = 0;

    $makeStore = function (string $slug, string $name) use ($now, &$storeSeq): int {
        $storeSeq++;
        $email = 'canonical-owner-' . $storeSeq . '@example.test';

        $ownerId = DB::table('users')->insertGetId([
            'name' => $name . ' owner', 'email' => $email,
            'password' => bcrypt('x'), 'type' => 'admin',
            'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) DB::table('stores')->insertGetId([
            'name' => $name, 'slug' => $slug, 'email' => $email,
            'theme_id' => 'stylique', 'default_language' => 'en', 'is_active' => 1,
            'created_by' => $ownerId, 'created_at' => $now, 'updated_at' => $now,
        ]);
    };

    $storeA = $makeStore('seo-store-a', 'SEO Store A');
    $storeB = $makeStore('seo-store-b', 'SEO Store B');
    // The mechanism probe. See the header: no writer of `stores.slug` can produce this.
    $storeC = $makeStore('SEO-Store-C', 'SEO Store C');

    echo "Stores: A={$storeA} (seo-store-a)  B={$storeB} (seo-store-b)  C={$storeC} (SEO-Store-C)\n\n";

    // ===================================================== A. THE ENGINE PREMISE (SQLite CANNOT SHOW THIS)

    $collation = DB::selectOne(
        'SELECT collation_name c FROM information_schema.columns
          WHERE table_schema = ? AND table_name = ? AND column_name = ?',
        [$database, 'stores', 'slug']
    );

    check('A1 `stores.slug` is stored under a CASE-INSENSITIVE collation on a freshly migrated server',
        $collation !== null && str_ends_with((string) $collation->c, '_ci'),
        'collation_name = ' . var_export($collation->c ?? null, true));

    check('A2 PREMISE: `Store::where(slug, "SEO-STORE-A")` resolves the row stored as `seo-store-a`',
        (int) (Store::where('slug', 'SEO-STORE-A')->first()->id ?? 0) === $storeA);

    check('A3 PREMISE: the mixed-case spelling resolves it too',
        (int) (Store::where('slug', 'Seo-Store-A')->first()->id ?? 0) === $storeA);

    check('A4 CONTROL: a slug with no row resolves NOTHING -- A2 is case folding, not "anything matches"',
        Store::where('slug', 'seo-store-zz')->first() === null);

    check('A5 CONTROL: the upper-case spelling of A does not resolve B',
        (int) (Store::where('slug', 'SEO-STORE-A')->first()->id ?? 0) !== $storeB);

    $route = matchedRoute('http://localhost/SEO-STORE-A/home');

    check('A6 PREMISE: the ROUTER matches `GET /SEO-STORE-A/home` as `landing_page` -- the duplicate address is reachable, not a 404',
        $route !== null && $route->getName() === 'landing_page',
        'route = ' . var_export($route?->getName(), true));

    check('A7 PREMISE: and it binds `storeSlug` to the bytes the visitor typed, upper case and all',
        $route?->parameter('storeSlug') === 'SEO-STORE-A',
        var_export($route?->parameter('storeSlug'), true));

    // ===================================================== B. THE NORMALISATION COLLAPSES THE DUPLICATE

    $lower = seoFor('http://localhost/seo-store-a/home');
    $upper = seoFor('http://localhost/SEO-STORE-A/home');
    $mixed = seoFor('http://localhost/Seo-Store-A/home');

    check('B1 the duplicate address resolves the SEO facts at all (it is a storefront request)',
        $upper instanceof StorefrontSeo);

    check('B2 THE FIX: the duplicate address publishes the SAME canonical as the real address, byte for byte',
        $upper?->canonicalUrl() !== null && $upper->canonicalUrl() === $lower?->canonicalUrl(),
        var_export([$upper?->canonicalUrl(), $lower?->canonicalUrl()], true));

    check('B3 THE FIX: and that canonical carries the STORED lower-case slug, with no trace of the requested spelling',
        is_string($c = $upper?->canonicalUrl())
            && str_contains($c, '/seo-store-a/home')
            && ! str_contains($c, 'SEO-STORE-A'),
        var_export($upper?->canonicalUrl(), true));

    check('B4 the mixed-case spelling collapses to the same one address',
        $mixed?->canonicalUrl() === $lower?->canonicalUrl(),
        var_export([$mixed?->canonicalUrl(), $lower?->canonicalUrl()], true));

    $upperB = seoFor('http://localhost/SEO-STORE-B/home');

    check('B5 CONTROL: the canonical is not a constant -- store B\'s duplicate address canonicalises to B\'s own URL',
        is_string($cb = $upperB?->canonicalUrl())
            && str_contains($cb, '/seo-store-b/home')
            && $cb !== $lower?->canonicalUrl(),
        var_export($upperB?->canonicalUrl(), true));

    // ===================================================== C. EVERY PUBLISHED ADDRESS, NOT JUST THE CANONICAL

    check('C1 the `hreflang` set from the duplicate address is identical to the real address\'s set',
        $upper?->alternateUrls() === $lower?->alternateUrls(),
        var_export([$upper?->alternateUrls(), $lower?->alternateUrls()], true));

    $alternates = $upper?->alternateUrls() ?? [];

    check('C2 every alternate href carries the stored slug -- one annotation announcing the duplicate would re-publish it',
        $alternates !== [] && array_reduce(
            array_values($alternates),
            static fn (bool $carry, string $href): bool => $carry
                && str_contains($href, '/seo-store-a/home')
                && ! str_contains($href, 'SEO-STORE-A'),
            true
        ),
        var_export($alternates, true));

    $upperArabic = seoFor('http://localhost/SEO-STORE-A/home?lang=ar');
    $lowerArabic = seoFor('http://localhost/seo-store-a/home?lang=ar');

    check('C3 the Arabic address of the duplicate canonicalises to the Arabic address of the real one, locale kept',
        is_string($ca = $upperArabic?->canonicalUrl())
            && $ca === $lowerArabic?->canonicalUrl()
            && str_contains($ca, 'lang=ar')
            && str_contains($ca, '/seo-store-a/home'),
        var_export([$upperArabic?->canonicalUrl(), $lowerArabic?->canonicalUrl()], true));

    $upperPaged = seoFor('http://localhost/SEO-STORE-A/product-list?page=2');
    $lowerPaged = seoFor('http://localhost/seo-store-a/product-list?page=2');

    check('C4 a PAGINATED duplicate address keeps its page and still collapses to the stored slug',
        is_string($cp = $upperPaged?->canonicalUrl())
            && $cp === $lowerPaged?->canonicalUrl()
            && str_contains($cp, 'page=2')
            && str_contains($cp, '/seo-store-a/product-list'),
        var_export([$upperPaged?->canonicalUrl(), $lowerPaged?->canonicalUrl()], true));

    // `og:url` and `twitter:url` come from `StorefrontPageMeta::pageUrl()`, which IS
    // `canonicalUrl()`. Driven through the real helper so the agreement is measured in the markup a
    // storefront `<head>` actually prints, not in the two methods separately.
    seoFor('http://localhost/SEO-STORE-A/home');
    $head = metaKeywordSetting(null, null, null, 'SEO-STORE-A');
    $canonical = $upper?->canonicalUrl();

    check('C5 the `og:url` printed in the head on the duplicate address is the canonical, not the address requested',
        is_string($canonical)
            && str_contains($head, 'property=\'og:url\' content=\'' . e($canonical) . '\'')
            && ! str_contains($head, 'SEO-STORE-A'),
        substr($head, 0, 400));

    // ===================================================== D. CONTROLS AND MEASURED BOUNDS

    check('D1 CONTROL: a slug with no row publishes NO canonical -- nothing is invented for a store that does not exist',
        seoFor('http://localhost/seo-store-zz/home') === null);

    check('D2 CONTROL: the duplicate address is still an indexable page, so the canonical is the only thing collapsing it',
        $upper?->robotsDirective() === 'index, follow',
        var_export($upper?->robotsDirective(), true));

    /*
     * D3 IS THE CHECK THAT EARNS THIS SCRIPT. It tells "the canonical is the STORED slug" apart
     * from "the canonical is `strtolower()` of the requested slug" -- two implementations that
     * agree on every row the HOST writers of `stores.slug` can write, because those three emit lower
     * case. Store C's slug was inserted directly at the row level as a probe -- and since 2026-12-13
     * the divergence is known to be reachable through a merchant screen as well, because the fourth
     * writer (vendored Marketing card save) constrains no characters: P1-SEC-99.
     */
    $storedUpper = seoFor('http://localhost/seo-store-c/home');

    check('D3 MECHANISM: the canonical is the STORED bytes, not a lower-casing of the request',
        is_string($cc = $storedUpper?->canonicalUrl())
            && str_contains($cc, '/SEO-Store-C/home')
            && ! str_contains($cc, '/seo-store-c/home'),
        var_export($storedUpper?->canonicalUrl(), true));

    /*
     * D4 MEASURES A BOUND THIS SCRIPT DOES NOT CLOSE, and records it rather than hiding it.
     * `stores.slug` has no unique index (`create_stores_table` is a bare `$table->string('slug')`),
     * so two rows whose slugs differ only in case are both legal -- and under this collation BOTH
     * satisfy one `where('slug', …)`, which the resolvers answer with `->first()`: lowest id wins.
     * On SQLite they would be two distinct, independently reachable stores, so this is a hazard the
     * suite cannot see at all. Normalising the canonical does not help here: the two stores are
     * genuinely different rows. The remedy is uniqueness, which needs an audit of live data before
     * an index can be added -- already recorded at `Api\DashboardController`'s store-settings
     * writer, and carried into §8 of the multilingual-SEO document by this run.
     */
    $dupA = $makeStore('dupcase-store', 'Dup A');
    $dupB = $makeStore('DUPCASE-STORE', 'Dup B');

    check('D4 BOUND: two stores whose slugs differ only in case BOTH satisfy one lookup, and `first()` serves the lower id',
        Store::where('slug', 'dupcase-store')->count() === 2
            && (int) (Store::where('slug', 'DUPCASE-STORE')->first()->id ?? 0) === min($dupA, $dupB),
        var_export([Store::where('slug', 'dupcase-store')->count(), $dupA, $dupB], true));

    echo "\n{$checks} checks, {$failures} failed\n";
    $exit = $failures > 0 ? 1 : 0;
} catch (\Throwable $e) {
    fwrite(STDERR, "\nUNEXPECTED: " . get_class($e) . ': ' . $e->getMessage() . "\n");
    fwrite(STDERR, $e->getTraceAsString() . "\n");
    $exit = 1;
} finally {
    try {
        DB::purge('canonical_fresh');
        DB::connection('canonical_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
        echo "Dropped {$database}\n";
    } catch (\Throwable $e) {
        fwrite(STDERR, "WARNING: could not drop {$database} -- {$e->getMessage()}\n");
    }
}

exit($exit);
