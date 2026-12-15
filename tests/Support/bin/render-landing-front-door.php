#!/usr/bin/env php
<?php
/**
 * RENDER THE PLATFORM FRONT DOOR IN ALL FOUR COMBINATIONS, FOR A BROWSER TO MEASURE.
 * =================================================================================================
 *
 * `P03-C-02`'s second branch puts an official-site section on the landing page that `/` serves, by
 * pushing `resources/views/platform/official_site_link.blade.php` into the vendored layout's
 * `@stack('campaignsPage')` from a host-side view composer. `PlatformFrontDoorTest` asserts that it
 * is THERE, that it is translated, and that its stylesheet is scoped and logical. None of those is
 * the question a shopper's eye asks, which is what Chromium actually PAINTS -- and CLAUDE.md
 * records three cases of the token answer and the painted answer disagreeing on this very codebase.
 *
 * THE FOUR COMBINATIONS ARE TWO SETTINGS, NOT A MEDIA QUERY, and that is the whole reason this
 * script exists rather than a `prefers-color-scheme` emulation. Measured in
 * `packages/workdo/LandingPage/src/Resources/views/layouts/landingpage.blade.php`:
 *
 *   - `SITE_RTL == 'on'`          -> `dir="rtl"` on `<html>` and `style-rtl.css` instead of `style.css`
 *   - `cust_darklayout == 'on'`   -> `style-dark.css` AND the `landing-dark` class on `<body>`
 *
 * AND THE CHAIN IS AN `@elseif` LADDER THAT NEEDS BOTH KEYS PRESENT. With `cust_darklayout` unset
 * and `SITE_RTL == 'on'`, none of the first three branches match and the `@else` loads the **LTR**
 * sheet -- so a fixture that merely omits the dark key renders right-to-left markup against a
 * left-to-right stylesheet and is not one of the four combinations at all. Both keys are therefore
 * written explicitly for every capture, `'off'` included.
 *
 * THE LANGUAGE AXIS IS A THIRD SETTING, AND IT IS THE OPERATOR'S `language` COLUMN -- not a
 * session value and not a cookie. Measured in `app/Http/Middleware/SetLocate.php`: for an
 * ANONYMOUS visitor with no `LANGUAGE` session entry and no cookie, the language falls back to
 * `User::where('type','super admin')->first()->language`. So the honest way to capture what an
 * Arabic-speaking visitor is actually served is to set that column, which is what these captures
 * do -- Arabic on the RTL pair, English on the LTR pair, each ASSERTED from the rendered heading
 * rather than assumed from the setting. `SetLocate` reads the operator through
 * `Cache::remember('super_admin_details', 3600, ...)`, so the cache is forgotten after the write
 * or every capture after the first renders the FIRST one's language.
 *
 * WHY `style-dark.css` DECIDES THE HARDER HALF: it sets
 * `h1,h2,h3,h4,h5,h6,p,span { color: var(--bs-white) !important; }` on BARE ELEMENT selectors. A
 * section that declares its own text colour without `!important` is overridden to white, on white,
 * in the dark theme -- which is the 1.00:1 class of finding this project has already had once. The
 * injected section carries `!important` on exactly those two declarations for this reason, and this
 * is the instrument that says whether that is enough.
 *
 * `APP_DEBUG` IS FORCED OFF BEFORE THE FRAMEWORK BOOTS, and asserted off after. That is a
 * measurement control: with it on a contrast harness reads `span.phpdebugbar-badge` at 3.89:1 and
 * reports findings that are not in the product, and the COUNT varies by surface -- four on one,
 * three on another -- so a harness that subtracts a constant is wrong on the next surface. The
 * control is the SETTING. This script prints which one produced the captures.
 *
 * EVERY CAPTURE'S PREMISES ARE ASSERTED BEFORE IT IS WRITTEN -- the landed path, the direction and
 * the appearance -- because this repository found four committed evidence images that were
 * photographs of the dashboard rather than the screen they were captioned with, and because
 * CLAUDE.md's standing rule for this surface is to assert the LANDED PATH and never the status: a
 * principal that resolves no active module is REDIRECTED to a dashboard that answers HTTP 200.
 * A capture that is not the landing page, or carries no injected section, aborts the run.
 *
 * NOTHING UNDER `packages/workdo/` IS WRITTEN OR EDITED. The layout is read as a premise only.
 *
 * usage: render-landing-front-door.php <existing output directory>
 * writes: landing-front-door-<ltr|rtl>-<light|dark>.html, plus manifest.json
 */

$root = dirname(__DIR__, 3);

/* Before the framework boots. `.env` does not exist in this tree by design. */
foreach ([
    'APP_ENV' => 'testing',
    'APP_DEBUG' => 'false',
    'APP_KEY' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
    'APP_URL' => 'http://localhost',
    'DB_CONNECTION' => 'sqlite',
    'DB_DATABASE' => ':memory:',
    'CACHE_STORE' => 'array',
    'CACHE_DRIVER' => 'array',
    'SESSION_DRIVER' => 'array',
    'QUEUE_CONNECTION' => 'sync',
    'MAIL_MAILER' => 'array',
] as $name => $value) {
    putenv($name . '=' . $value);
    $_ENV[$name] = $value;
    $_SERVER[$name] = $value;
}

require $root . '/vendor/autoload.php';

/** @var Illuminate\Foundation\Application $app */
$app = require $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Setting;
use App\Models\User;
use App\View\Composers\LandingPageOfficialSiteLink;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;

$out = $argv[1] ?? null;

if (! $out || ! is_dir($out)) {
    fwrite(STDERR, "usage: render-landing-front-door.php <existing output directory>\n");
    exit(2);
}

function fail(string $why): void
{
    fwrite(STDERR, 'FAIL: ' . $why . "\n");
    exit(1);
}

if (config('app.debug')) {
    fail('APP_DEBUG is on, so the debug bar would be measured as product.');
}

/* `RegisteredUserController::__construct` calls `die()` when `storage/installed` is missing, and
   `tests/bootstrap.php` -- which does not run here -- is what normally creates it. Named rather
   than left as a mystery exit 0. */
if (! is_file($root . '/storage/installed')) {
    @touch($root . '/storage/installed');
}

Artisan::call('migrate', ['--force' => true]);

/* ---------------------------------------------------------------- premises, before any capture */

$layout = $root . '/packages/workdo/LandingPage/src/Resources/views/layouts/landingpage.blade.php';

if (! is_file($layout)) {
    fail('the vendored landing layout is gone; there is no surface to measure.');
}

if (! str_contains((string) file_get_contents($layout), "@stack('" . LandingPageOfficialSiteLink::STACK . "')")) {
    fail('the vendored layout no longer renders the stack the section is pushed into.');
}

foreach (LandingPageOfficialSiteLink::REQUIRED_ROUTES as $name) {
    if (! Route::has($name)) {
        fail('route `' . $name . '` is missing, so the composer refuses by design and there is '
            . 'nothing to measure. That refusal is correct behaviour, not a harness failure.');
    }
}

/* The operator whose settings `getSuperAdminAllSetting()` reads. */
$operator = User::forceCreate([
    'name' => 'Front Door Harness Operator',
    'email' => 'front-door-harness@example.test',
    'password' => bcrypt('x'),
    'type' => 'super admin',
    'created_by' => 1,
    'email_verified_at' => now(),
]);

/* THROUGH ELOQUENT. `Setting` is one of the `Cachable` models, and a raw `DB::table()` write leaves
   Eloquent reads serving the pre-write row for the rest of the process under `CACHE_STORE=array` --
   which here would mean every capture rendering the FIRST combination's stylesheets. */
$setting = function (string $name, string $value) use ($operator): void {
    Setting::updateOrCreate(
        ['name' => $name, 'created_by' => $operator->id, 'store_id' => $operator->current_store],
        ['value' => $value],
    );

    Cache::forget('super_admin_details');
    Cache::forget('admin_details');
};

/* The sixteen rows the vendored layout needs. `favicon` is read with NO `isset()`, so a fixture
   without it answers HTTP 500 instead of rendering -- a vendored-view fixture requirement, not a
   defect of this change. */
foreach ([
    'SIGNUP', 'color', 'favicon', 'footer_text', 'home_banner', 'home_description',
    'home_offer_text', 'home_trusted_by', 'joinus_description', 'joinus_heading',
    'joinus_status', 'plan_description', 'plan_heading', 'site_description', 'site_logo',
    'topbar_notification_msg',
] as $name) {
    $setting($name, 'x');
}

$setting('display_landing', 'on');

/* ------------------------------------------------------------------------------- the captures */

$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$manifest = [];

$EN_HEADING = 'The official Store Syria site';
$AR_HEADING = 'موقع ستور سوريا الرسمي';

foreach ([
    ['dir' => 'ltr', 'rtl' => 'off', 'appearance' => 'light', 'dark' => 'off', 'lang' => 'en', 'heading' => $EN_HEADING, 'absent' => $AR_HEADING],
    ['dir' => 'ltr', 'rtl' => 'off', 'appearance' => 'dark', 'dark' => 'on', 'lang' => 'en', 'heading' => $EN_HEADING, 'absent' => $AR_HEADING],
    ['dir' => 'rtl', 'rtl' => 'on', 'appearance' => 'light', 'dark' => 'off', 'lang' => 'ar', 'heading' => $AR_HEADING, 'absent' => $EN_HEADING],
    ['dir' => 'rtl', 'rtl' => 'on', 'appearance' => 'dark', 'dark' => 'on', 'lang' => 'ar', 'heading' => $AR_HEADING, 'absent' => $EN_HEADING],
] as $combination) {
    /* BOTH KEYS, ALWAYS -- see the docblock on the `@elseif` ladder. */
    $setting('SITE_RTL', $combination['rtl']);
    $setting('cust_darklayout', $combination['dark']);

    /* THE LANGUAGE, through the column `SetLocate` really reads for an anonymous visitor. */
    $operator->language = $combination['lang'];
    $operator->save();
    Cache::forget('super_admin_details');
    Cache::forget('admin_details');

    $request = Request::create('http://localhost/', 'GET');
    $response = $kernel->handle($request);
    $html = $response->getContent();
    $key = 'landing-front-door-' . $combination['dir'] . '-' . $combination['appearance'];

    /* PREMISE 1 -- THE LANDED PATH, NOT THE STATUS. */
    if ($response->getStatusCode() !== 200) {
        fail($key . ': the front door answered HTTP ' . $response->getStatusCode()
            . ', so this capture is not the landing page.');
    }

    if (! str_contains((string) $html, 'content="WorkDo.io"')) {
        fail($key . ': the response carries no landing-page marker, so it is some other screen '
            . 'answering 200 -- CLAUDE.md\'s dashboard-redirect trap.');
    }

    /* PREMISE 2 -- THE SECTION IS REALLY ON IT. Without this the measurement would read a page
       with nothing of this change on it and report a clean pass. */
    if (! str_contains((string) $html, 'class="ss-ofs"')) {
        fail($key . ': the injected official-site section is absent from the rendered page.');
    }

    /* PREMISE 3 -- THE LANGUAGE, read from the rendered heading, in BOTH directions: the expected
       one present AND the other absent. Present-only would pass on a page carrying both, which is
       what an untranslated string looks like. */
    if (! str_contains((string) $html, $combination['heading'])) {
        fail($key . ': the section\'s heading is not in ' . $combination['lang']
            . ', so this capture is not the language it is named after.');
    }

    if (str_contains((string) $html, $combination['absent'])) {
        fail($key . ': the OTHER language\'s heading is also on the page, so a string was left '
            . 'untranslated and the measurement would read both.');
    }

    /* PREMISE 4 -- THE DIRECTION, read from the markup rather than assumed from the setting. */
    $expectedDir = $combination['dir'] === 'rtl' ? 'dir="rtl"' : 'dir=""';

    if (! str_contains((string) $html, $expectedDir)) {
        fail($key . ': the rendered <html> does not carry ' . $expectedDir . '.');
    }

    /* PREMISE 5 -- THE APPEARANCE, read the same way: the body class AND the stylesheet.
       THE NEEDLE IS THE BODY-CLASS SPELLING, AND A BARE `landing-dark` WAS WRONG -- measured, as a
       red run on the FIRST capture. The injected section's own stylesheet contains
       `.landing-dark .ss-ofs { ... }`, which is how it beats `style-dark.css`, so a bare substring
       matches the section's CSS in every capture and the light pair fails against a correct page.
       That is this project's census-reads-its-own-prose hazard arriving inside a premise check:
       the needle has to be a spelling only the thing being detected uses, so it is the `<body>`
       class list from the layout's own `@if`. */
    $hasDarkClass = str_contains((string) $html, 'landing-dark landing-page');
    $hasDarkSheet = str_contains((string) $html, 'css/style-dark.css');

    if ($combination['appearance'] === 'dark' && ! ($hasDarkClass && $hasDarkSheet)) {
        fail($key . ': dark was asked for and the capture has class=' . var_export($hasDarkClass, true)
            . ' sheet=' . var_export($hasDarkSheet, true) . '.');
    }

    if ($combination['appearance'] === 'light' && ($hasDarkClass || $hasDarkSheet)) {
        fail($key . ': light was asked for and the capture carries the dark layer.');
    }

    /* PREMISE 6 -- the RTL stylesheet really followed the direction. This is the `@elseif` ladder's
       failure mode, and it is silent in the markup otherwise. */
    $wantsRtlSheet = $combination['dir'] === 'rtl';

    if (str_contains((string) $html, 'style-rtl.css') !== $wantsRtlSheet) {
        fail($key . ': the direction and the stylesheet disagree -- the `@elseif` ladder fell '
            . 'through, so this capture is not the combination it is named after.');
    }

    /* PREMISE 7 -- the control the whole figure rests on. */
    if (str_contains((string) $html, 'phpdebugbar')) {
        fail($key . ': the debug bar is in the capture, so any finding could be the bar.');
    }

    file_put_contents($out . '/' . $key . '.html', $html);

    $manifest[$key] = [
        'dir' => $combination['dir'],
        'appearance' => $combination['appearance'],
        'lang' => $combination['lang'],
        'SITE_RTL' => $combination['rtl'],
        'cust_darklayout' => $combination['dark'],
        'bytes' => strlen((string) $html),
    ];
}

file_put_contents($out . '/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT) . "\n");

printf("rendered %d captures into %s\n", count($manifest), $out);
printf("  APP_DEBUG=%s  (the control; no constant is subtracted anywhere)\n", var_export(config('app.debug'), true));

foreach ($manifest as $key => $row) {
    printf("  %-38s dir=%-3s appearance=%-5s lang=%-2s SITE_RTL=%-3s cust_darklayout=%-3s %d bytes\n",
        $key, $row['dir'], $row['appearance'], $row['lang'], $row['SITE_RTL'], $row['cust_darklayout'], $row['bytes']);
}

exit(0);
