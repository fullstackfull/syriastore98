#!/usr/bin/env php
<?php
/**
 * RENDER THE NINE PAYMENT HAND-OFF PAGES, ENGLISH AND ARABIC, FOR A BROWSER TO MEASURE.
 * =================================================================================================
 *
 * `GAP-660` fixed a zoom-blocking viewport on nine payment views and `GAP-661` gave their 47 form
 * controls programmatic names. Both are SOURCE-level ratchets, and both say so. This is the server
 * half of the rendered-DOM measurement they cannot make: what name does Chromium actually COMPUTE
 * for each control, and what contrast does it actually PAINT.
 *
 * WHY THESE PAGES NEED A RENDER SCRIPT RATHER THAN AN HTTP REQUEST. Every one is a gateway
 * hand-off: `PaymentService`, `DPOPayController`, `CyberSourceController` and the rest reach them
 * only after a live gateway has answered, so there is no request a test can make that lands on one.
 * They are rendered through the view factory with the variables their own handlers pass -- taken
 * from the `compact()` call in each handler, named below beside each view, not guessed.
 *
 * `APP_DEBUG` IS FORCED OFF, and that is a measurement control, not tidiness. `CLAUDE.md`: with it
 * on a contrast harness reads `span.phpdebugbar-badge` at 3.89:1 and reports findings that are not
 * in the product, and the NUMBER of badges varies by surface -- four on one, three on another -- so
 * a harness that subtracts a constant is wrong on the next surface. The control is the SETTING, and
 * this script prints which one produced the capture so the figures say what they are made of.
 *
 * FOUR OF THE NINE HAVE NO `<html>` AND NO DOCTYPE -- they begin at `<meta charset>`. That is not a
 * defect of this script: it is what the handler returns, and it is recorded as `GAP-662`. The
 * capture is written VERBATIM so the browser half measures quirks mode if that is what a shopper
 * gets. Nothing is wrapped, added or tidied.
 *
 * usage: render-payment-surfaces.php <existing output directory>
 * writes: <key>-<lang>.html  for each view and each of en, ar; plus manifest.json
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

use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;

$out = $argv[1] ?? null;

if (! $out || ! is_dir($out)) {
    fwrite(STDERR, "usage: render-payment-surfaces.php <existing output directory>\n");
    exit(2);
}

if (config('app.debug')) {
    fwrite(STDERR, "FAIL premise: APP_DEBUG is on, so the debug bar would be measured as product.\n");
    exit(1);
}

/* `RegisteredUserController::__construct` calls `die()` when `storage/installed` is missing, and
   `tests/bootstrap.php` -- which does not run here -- is what normally creates it. Named rather
   than left as a mystery exit 0, which is CLAUDE.md's trap. */
if (! is_file($root . '/storage/installed')) {
    @touch($root . '/storage/installed');
}

Artisan::call('migrate', ['--force' => true]);

$merchant = User::forceCreate([
    'name' => 'Payment Harness Merchant',
    'email' => 'payment-harness@example.test',
    'password' => bcrypt('x'),
    'type' => 'admin',
    'created_by' => 1,
    'email_verified_at' => now(),
]);

$planId = (int) DB::table('plans')->insertGetId([
    'name' => 'Payment Harness Plan',
    'price' => 1234.50,
    'themes' => '[]',
    'storage_limit' => '100',
    'shipping_method' => 'on',
    'created_at' => now(),
    'updated_at' => now(),
]);

$merchant->plan_id = $planId;
$merchant->save();

$store = Store::create([
    'name' => 'Payment Harness Store',
    'email' => 'payment-harness-store@example.test',
    'slug' => 'payment-harness',
    'theme_id' => 'stylique',
    'created_by' => $merchant->id,
    'is_active' => 1,
    'default_language' => 'en',
]);

$merchant->current_store = $store->id;
$merchant->save();

Cache::forget('admin_details');

/* `plans/request` reads `Auth::user()->name`, and `plans/Braintreepayment` is handed `$user`. */
Auth::login($merchant);

$plan = DB::table('plans')->where('id', $planId)->first();
$plan = (object) array_merge((array) $plan, ['id' => $planId]);

/* The amount every page shows, so one wrong figure is visible across the set rather than hidden. */
const AMOUNT = '1234.50';

$gatewaySettings = ['CURRENCY_NAME' => 'USD', 'is_enabled' => 'on'];

/*
 * ONE ENTRY PER VIEW, each variable list taken from that handler's own `compact()`. The handler is
 * named so a reader can check the list rather than trust it.
 */
$surfaces = [
    // PaymentService -> view('front_end.payment.nmi-payment', compact('request','slug','response',
    //                        'currentTheme','currantLang'))
    'storefront-nmi' => ['front_end.payment.nmi-payment', fn (string $lang) => [
        'request' => request(),
        'slug' => 'payment-harness',
        'response' => ['transactionid' => 'harness-txn', 'amount' => AMOUNT],
        'currentTheme' => 'stylique',
        'currantLang' => $lang,
    ]],

    // NMIPayController -> view('payment.nmi-payment', compact('plan','couponCode','currentTheme',
    //                          'currantLang'))
    'plan-nmi' => ['payment.nmi-payment', fn (string $lang) => [
        'plan' => $plan,
        'couponCode' => '',
        'currentTheme' => 'stylique',
        'currantLang' => $lang,
    ]],

    // PaymentService -> view('payment.authorizenet', compact('req_data','admin_payment_setting',
    //                        'slug','data','get_amount'))  + $other_info, read by the view
    'storefront-authorizenet' => ['payment.authorizenet', fn (string $lang) => [
        'req_data' => ['billing_info' => ['firstname' => 'Harness', 'lastname' => 'Shopper']],
        'admin_payment_setting' => $gatewaySettings,
        'slug' => 'payment-harness',
        'data' => 'harness-opaque-payload',
        'get_amount' => AMOUNT,
        'other_info' => ['firstname' => 'Harness', 'lastname' => 'Shopper'],
    ]],

    // AuthorizeNetPaymnetController -> view('plans.request', compact('plan','price','data',
    //                                       'payment_setting'))
    'plan-authorizenet' => ['plans.request', fn (string $lang) => [
        'plan' => $plan,
        'price' => AMOUNT,
        'data' => 'harness-opaque-payload',
        'payment_setting' => $gatewaySettings,
    ]],

    // CyberSourceController -> view('plans.cybersourcerequest', compact('callback_url','price',
    //                               'data','name'))
    'plan-cybersource' => ['plans.cybersourcerequest', fn (string $lang) => [
        /* A route NAME, not a URL: the view calls `route($callback_url)`. Taken from
           `CyberSourceController`'s own assignment, which is why the first run failed with
           "Route [http://localhost/...] not defined" -- a useful reminder that a stub guessed
           from a variable's NAME is a stub of a different contract. */
        'callback_url' => 'plan.get.cybersource.status',
        'price' => AMOUNT,
        'data' => 'harness-opaque-payload',
        'name' => 'Payment Harness Merchant',
    ]],

    // BraintreeController -> view('plans.Braintreepayment', compact('clientToken','orderID',
    //                             'action','return_url','user','amount'))
    'plan-braintree' => ['plans.Braintreepayment', fn (string $lang) => [
        'clientToken' => 'harness-client-token',
        'orderID' => 'HARNESS-ORDER-1',
        'action' => 'http://localhost/plan/braintree/status',
        'return_url' => 'http://localhost/plan',
        'user' => $merchant,
        'amount' => AMOUNT,
    ]],

    // PowertranzPaymentController -> view('plans.Powertranz-payment', compact('response',
    //                                     'currentTheme','slug','currantLang'))
    'storefront-powertranz' => ['plans.Powertranz-payment', fn (string $lang) => [
        'response' => ['SpiToken' => 'harness-spi-token', 'amount' => AMOUNT],
        'currentTheme' => 'stylique',
        'slug' => 'payment-harness',
        'currantLang' => $lang,
    ]],

    // PowertranzPaymentController -> view('plans.Powertranz-planpayment',
    //                                      compact('response', 'setting'))
    //
    // `$setting` IS PASSED NOW, and this entry changed when GAP-663 closed. It used to say that
    // the handler passed only `$response` while the view read `$setting['cust_darklayout']` and
    // `$setting['SITE_RTL']` -- every read `isset`-guarded, so the light/LTR branch rendered for
    // every merchant on every render. The handler now hands the view the panel layout's own
    // derivation, so the capture calls the SAME resolver rather than inventing a bag: a capture
    // that stopped reproducing the handler would be measuring a page no merchant gets.
    //
    // AND THE MERCHANT'S `language` IS SET TO THE CAPTURED LANGUAGE, which is what makes the `ar`
    // capture an ARABIC MERCHANT rather than an English one reading Arabic strings. The resolver
    // forces right-to-left for `ar` and `he` off the merchant's own column -- not off
    // `app()->getLocale()` -- so without this the Arabic capture would take the LTR branch and the
    // browser half would report the fix as absent.
    'plan-powertranz' => ['plans.Powertranz-planpayment', function (string $lang) use ($merchant) {
        $merchant->language = $lang;
        $merchant->save();
        Auth::login($merchant);

        return [
            'response' => ['SpiToken' => 'harness-spi-token', 'amount' => AMOUNT],
            'setting' => \App\Support\Appearance\PanelAppearance::forHandoffPage(),
        ];
    }],

    // DPOPayController -> view('DPO.pay', compact('data','admin_payment_setting','action'))
    'dpo' => ['DPO.pay', fn (string $lang) => [
        'data' => ['total_price' => AMOUNT, 'plan_id' => $planId, 'order_id' => 'HARNESS-1'],
        'admin_payment_setting' => $gatewaySettings,
        'action' => 'http://localhost/dpo/pay/status',
    ]],
];

/** Absolute server asset paths become paths the capture server can serve. */
function rewriteAssets(string $html): string
{
    /* `public/...` written WITHOUT a leading slash -- three of these views do it -- is relative to
       the capture file and would 404. Anchor it at the server root. */
    $html = preg_replace('#(href|src)="public/#', '$1="/', $html);

    return (string) preg_replace(
        '#(href|src)="' . preg_quote(config('app.url'), '#') . '/#', '$1="/', (string) $html);
}

$failures = [];
$manifest = [];

foreach (['en', 'ar'] as $lang) {
    app()->setLocale($lang);

    foreach ($surfaces as $key => [$view, $data]) {
        try {
            $html = View::make($view, $data($lang))->render();
        } catch (Throwable $e) {
            $failures[] = sprintf('%s/%s: %s: %s', $key, $lang, get_class($e), $e->getMessage());
            continue;
        }

        /*
         * PREMISE, not decoration. A view that rendered to a stub, an error page or almost nothing
         * would give the browser half a clean run over no subject -- CLAUDE.md's vacuous-capture
         * trap, which has cost this project real dispositions. 400 bytes is below every one of
         * these nine pages and above anything a failure produces.
         */
        if (strlen($html) < 400) {
            $failures[] = sprintf('%s/%s rendered only %d bytes', $key, $lang, strlen($html));
            continue;
        }

        $file = $key . '-' . $lang . '.html';
        file_put_contents($out . '/' . $file, rewriteAssets($html));

        $manifest[] = [
            'file' => $file,
            'key' => $key,
            'view' => $view,
            'lang' => $lang,
            'hasHtmlElement' => (bool) preg_match('/<html\b/i', $html),
            'hasDoctype' => (bool) preg_match('/<!DOCTYPE/i', $html),
            'declaredDir' => preg_match('/<html[^>]*\bdir="([^"]*)"/i', $html, $m) ? $m[1] : null,
            'declaredLang' => preg_match('/<html[^>]*\blang="([^"]*)"/i', $html, $m) ? $m[1] : null,
        ];

        printf("  rendered %-26s %s %7d bytes\n", $key, $lang, strlen($html));
    }
}

file_put_contents($out . '/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT));

if ($failures !== []) {
    fwrite(STDERR, "FAIL: the server half did not produce a measurable capture:\n");

    foreach ($failures as $failure) {
        fwrite(STDERR, '  - ' . $failure . "\n");
    }

    exit(1);
}

printf("  APP_DEBUG=%s  captures=%d\n", var_export(config('app.debug'), true), count($manifest));
exit(0);
