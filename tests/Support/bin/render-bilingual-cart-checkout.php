#!/usr/bin/env php
<?php
/**
 * RENDER THE REAL CART AND CHECKOUT PAGES, IN BOTH LANGUAGES, FOR A BROWSER TO MEASURE.
 * =================================================================================================
 *
 * `P04-P1-02`'s acceptance clause is satisfied at the response level by
 * `tests/Feature/Commerce/BilingualCartCheckoutHarnessTest` (47 cases). `GAP-128` names what that
 * file cannot do, in its own words: *"no rendered-browser capture, so **visual** RTL correctness is
 * not measured — only `dir`, `lang` and string content."* That matters here more than it would
 * elsewhere, because every storefront layout loads the **runtime** Tailwind JIT (`CLAUDE.md`: 270–294
 * rules injected inline at load), so a utility class beats the theme stylesheet on source order and
 * what a shopper sees is decided after the server has finished.
 *
 * THIS SCRIPT IS THE SERVER HALF. It boots the application, builds a real two-tenant fixture, and
 * drives the shopper's own requests through the HTTP kernel, writing to the directory given as
 * argv[1]:
 *
 *     cart-<lang>.html        GET  {slug}/cart         the page, chrome only (see below)
 *     checkout-<lang>.html    ANY  {slug}/checkout     the page, with the summary container
 *     sidebar-<lang>.json     POST {slug}/cart-list-sidebar   the three basket fragments
 *
 * THE CART PAGE'S BODY IS EMPTY SERVER-SIDE, which is the single most important fact for a visual
 * harness and the reason the JSON is captured beside the pages. `front_end/pages/cart.blade.php`'s
 * `cart-page-section` is a bare `<section>`; `public/assets/js/front-theme.js` fills it from that
 * POST. So the browser half REPLAYS this JSON to the page's own JavaScript rather than injecting
 * markup itself — the measurement is then of what the page's own code builds, not of a copy of it.
 *
 * `APP_DEBUG` IS FORCED OFF, and that is a measurement control rather than tidiness. With it on, a
 * contrast harness reads `span.phpdebugbar-badge` at 3.89:1 and reports findings that are not in the
 * product; `CLAUDE.md` records that the count of those badges varies by surface, so the control is
 * the setting and never a subtracted constant.
 *
 * ASSET URLS ARE REWRITTEN TO `file://` PATHS. The pages reference `/css/...`, `/assets/...` and
 * `/themes/...` as absolute server paths, which a `file://` document cannot resolve — and the
 * sibling harness records what that silently produces: both stylesheets failing to load and every
 * reading coming back as plain black on white at 21.00:1, which reads exactly like a comfortable
 * pass. The rewrite is checked by the browser half, which fails if the design-system stylesheet did
 * not actually load. Nothing else about the markup is altered.
 *
 * NO NETWORK IS NEEDED: the Tailwind runtime is a committed file under `themes/<theme>/assets/js/`,
 * not a CDN URL, so the rewrite reaches it like any other asset.
 */

$root = dirname(__DIR__, 3);

/* Before the framework boots. `.env` does not exist in this tree by design, so these are the only
   values anything reads; Dotenv would not overwrite them in any case. */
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

$out = $argv[1] ?? null;
if (! $out || ! is_dir($out)) {
    fwrite(STDERR, "usage: render-bilingual-cart-checkout.php <existing output directory>\n");
    exit(2);
}

if (config('app.debug')) {
    fwrite(STDERR, "FAIL premise: APP_DEBUG is on, so the debug bar would be measured as product.\n");
    exit(1);
}

/*
 * `RegisteredUserController::__construct` calls `die()` when `storage/installed` is missing, and
 * `tests/bootstrap.php` -- which does not run here -- is what normally creates it. Named rather
 * than left as a mystery exit 0, which is `CLAUDE.md`'s trap 17.
 */
if (! is_file($root . '/storage/installed')) {
    @touch($root . '/storage/installed');
}

Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);

use App\Models\Cart;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

const COOKIE = 'bilingual-browser-harness';
const PRICE = 1234.50;

/**
 * One tenant per language, which is how the product decides a storefront's language: the store's
 * own `default_language`, resolved by `ThemeLanguage` (P04-P1-01). Mutating one store between
 * requests would measure a cache as much as a locale.
 */
function aStore(string $language, string $slug): array
{
    $merchant = User::forceCreate([
        'name' => 'Harness ' . $slug,
        'email' => $slug . '@example.test',
        'password' => bcrypt('x'),
        'type' => 'admin',
        'created_by' => 1,
        'email_verified_at' => now(),
    ]);

    $planId = (int) DB::table('plans')->insertGetId([
        'name' => 'harness-' . $slug,
        'price' => 0,
        'themes' => '[]',
        'storage_limit' => '100',
        'shipping_method' => 'on',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $merchant->plan_id = $planId;
    $merchant->save();

    $store = Store::create([
        'name' => 'Harness ' . $slug,
        'email' => $slug . '-store@example.test',
        'slug' => $slug,
        /* `stylique` is `config('theme.active')`, so it is both the configured default and what a
           store with an empty `theme_id` renders. The other two themes' layouts are covered at
           the response level by the Feature harness. */
        'theme_id' => 'stylique',
        'created_by' => $merchant->id,
        'is_active' => 1,
        'default_language' => $language,
    ]);

    $merchant->current_store = $store->id;
    $merchant->save();

    $product = Product::forceCreate([
        'name' => $language === 'ar' ? 'صابون الغار الحلبي' : 'Aleppo Laurel Soap',
        'slug' => 'harness-product-' . $slug,
        'price' => PRICE,
        'sale_price' => PRICE,
        'product_stock' => 50,
        'track_stock' => 1,
        'product_type' => 'simple',
        'variant_product' => 0,
        'store_id' => $store->id,
        'created_by' => $merchant->id,
    ]);

    Cart::forceCreate([
        'cookie_session_id' => COOKIE,
        'customer_id' => 0,
        'product_id' => $product->id,
        'variant_id' => 0,
        'qty' => 2,
        'price' => PRICE,
        'store_id' => $store->id,
    ]);

    foreach (['stock_management' => 'on', 'out_of_stock_threshold' => '0'] as $name => $value) {
        DB::table('settings')->insert([
            'name' => $name, 'value' => $value, 'created_by' => $merchant->id,
            'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    Cache::forget('admin_details');

    return [$store, $product];
}

/** Absolute server asset paths become `file://` paths this document can resolve. */
function rewriteAssets(string $html, string $root): string
{
    $patterns = [
        '#(href|src)="/(css|js|assets|themes|storage|uploads)/#' => '$1="file://' . $root . '/public/$2/',
        '#(href|src)="' . preg_quote(config('app.url'), '#') . '/(css|js|assets|themes|storage|uploads)/#'
            => '$1="file://' . $root . '/public/$2/',
    ];

    $html = preg_replace(array_keys($patterns), array_values($patterns), $html);

    /*
     * `themes/` is served from the REPOSITORY ROOT, not from `public/`: the three theme
     * directories sit beside `app/`. Measured with `ls`, not assumed.
     */
    return str_replace(
        'file://' . $root . '/public/themes/',
        'file://' . $root . '/themes/',
        (string) $html
    );
}

/**
 * THE `cart` COOKIE MUST BE ENCRYPTED **AND PREFIXED**, AND GETTING THAT WRONG IS EXACTLY HOW
 * `GAP-345` SPENT THREE REFUTED HYPOTHESES.
 *
 * `cart` is not in `EncryptCookies`' exception list, so a plain value is DISCARDED by that
 * middleware before any handler sees it -- and so is a merely encrypted one, because
 * `EncryptCookies` validates a `CookieValuePrefix` that a hand-rolled `encrypt()` does not write.
 * Either way the basket reads EMPTY, which is indistinguishable from a broken guest cart.
 * `Illuminate\Foundation\Testing\Concerns\MakesHttpRequests::prepareCookiesForRequest()` is what
 * does this for a Feature test; this is the same two steps, outside the test harness.
 *
 * Measured here before the prefix was added: `cart-list-sidebar` answered `status: 1` with
 * `cart_total_product: 0` and a fragment reading "You have no items in your shopping cart." -- a
 * SUCCESSFUL response carrying an empty basket, which is why the server half now asserts the
 * basket's CONTENT rather than the response's status.
 */
function render(string $method, string $uri, array $parameters = []): Symfony\Component\HttpFoundation\Response
{
    $kernel = app()->make(Illuminate\Contracts\Http\Kernel::class);

    $encrypter = app('encrypter');
    $value = Illuminate\Cookie\CookieValuePrefix::create('cart', $encrypter->getKey()) . COOKIE;

    $request = Illuminate\Http\Request::create($uri, $method, $parameters);
    $request->cookies->set('cart', $encrypter->encrypt($value, false));

    return $kernel->handle($request);
}

$failures = [];

foreach (['en' => 'harness-en', 'ar' => 'harness-ar'] as $language => $slug) {
    [$store] = aStore($language, $slug);

    foreach (['cart', 'checkout'] as $page) {
        $response = render($page === 'cart' ? 'GET' : 'POST', '/' . $store->slug . '/' . $page);

        if ($response->getStatusCode() !== 200) {
            $failures[] = sprintf('%s/%s answered HTTP %d', $language, $page, $response->getStatusCode());
            continue;
        }

        $html = rewriteAssets((string) $response->getContent(), $root);

        /* PREMISE, not decoration: the direction is printed by the THEME's layout, and
           `resources/views/front_end/layouts/app.blade.php` -- the fallback -- prints no `dir` at
           all. A capture with no direction would make every geometry reading below meaningless. */
        if (! preg_match('/<html[^>]*\bdir="(rtl|ltr)"/', $html)) {
            $failures[] = sprintf('%s/%s carries no dir on <html>', $language, $page);
        }

        file_put_contents($out . '/' . $page . '-' . $language . '.html', $html);
        printf("  rendered %-9s %-9s %7d bytes\n", $page, $language, strlen($html));
    }

    /* The basket fragments the page's own JavaScript asks for. */
    $sidebar = render('POST', '/' . $store->slug . '/cart-list-sidebar');

    if ($sidebar->getStatusCode() !== 200) {
        $failures[] = sprintf('%s cart-list-sidebar answered HTTP %d', $language, $sidebar->getStatusCode());
        continue;
    }

    $payload = json_decode((string) $sidebar->getContent(), true);

    /*
     * THE PREMISE IS THE BASKET'S CONTENT, NOT THE RESPONSE'S STATUS. Measured: with the cookie
     * mis-encoded this endpoint answered `status: 1` and `cart_total_product: 0`, and every
     * fragment was non-empty because the empty-state row IS markup. A fragment-length check
     * therefore passes on an empty basket, and the browser half would then measure the words
     * "You have no items in your shopping cart." and report a clean run.
     */
    if ((int) ($payload['cart_total_product'] ?? 0) < 1) {
        $failures[] = sprintf(
            '%s cart-list-sidebar answered status %s with cart_total_product %s -- the basket is '
            . 'EMPTY, so the capture would measure the empty-state row as if it were a basket',
            $language,
            var_export($payload['status'] ?? null, true),
            var_export($payload['cart_total_product'] ?? null, true)
        );
    }

    foreach (['html', 'checkout_html', 'checkout_html_2'] as $fragment) {
        if (empty($payload[$fragment])) {
            $failures[] = sprintf('%s cart-list-sidebar returned an empty `%s`', $language, $fragment);
            continue;
        }

        if (str_contains((string) $payload[$fragment], 'no items in your shopping cart')) {
            $failures[] = sprintf('%s `%s` rendered the empty-state row', $language, $fragment);
        }

        $payload[$fragment] = rewriteAssets((string) $payload[$fragment], $root);
    }

    file_put_contents($out . '/sidebar-' . $language . '.json', json_encode($payload));
    printf("  rendered %-9s %-9s %7d bytes\n", 'sidebar', $language, strlen((string) json_encode($payload)));

    /*
     * THE TWO OTHER ENDPOINTS THE CHECKOUT PAGE CALLS ON LOAD, and capturing them is a
     * MEASUREMENT CONTROL rather than completeness.
     *
     * Measured: with only `cart-list-sidebar` served, `POST {slug}/checkout/address/form` and
     * `GET {slug}/additionalnote` were refused, the page's own handlers called
     * `show_toastr('Error', 'Something went wrong', 'error')`, and the browser half then measured
     * that TOAST at 2.85:1 -- a real reading of a real component, in a state no shopper on a
     * healthy page is in. Serving them removes the harness's own error state instead of excluding
     * the consequence, so what is measured is the page a shopper sees. The toast's own contrast is
     * a separate question about a library's colours and is reported as a lead, not asserted here.
     */
    foreach ([
        'address-form' => ['POST', '/checkout/address/form'],
        'additionalnote' => ['GET', '/additionalnote'],
    ] as $name => [$method, $path]) {
        $extra = render($method, '/' . $store->slug . $path);

        if ($extra->getStatusCode() !== 200) {
            $failures[] = sprintf('%s %s answered HTTP %d', $language, $path, $extra->getStatusCode());
            continue;
        }

        file_put_contents(
            $out . '/' . $name . '-' . $language . '.txt',
            rewriteAssets((string) $extra->getContent(), $root)
        );
        printf("  rendered %-9s %-9s %7d bytes\n", $name, $language, strlen((string) $extra->getContent()));
    }
}

if ($failures !== []) {
    fwrite(STDERR, "FAIL: the server half did not produce a measurable capture:\n");
    foreach ($failures as $failure) {
        fwrite(STDERR, '  - ' . $failure . "\n");
    }
    exit(1);
}

printf("  APP_DEBUG=%s  theme=%s\n", var_export(config('app.debug'), true), config('theme.active'));
exit(0);
