#!/usr/bin/env php
<?php
/**
 * `ORD-008` — RENDER THE REAL FULFILMENT CARD, FOR THE CONTRAST MEASUREMENT TO LOAD.
 * ==================================================================================
 *
 * THROUGH THE APPLICATION'S OWN VIEW FACTORY, deliberately, for the reason
 * `render-cart-notice-fragments.php` gives: hand-copied markup in a harness is the commonest way a
 * UI measurement stops measuring the thing it names, because it keeps passing after the real view
 * changes. This boots the framework and renders
 * `resources/views/order/partials/fulfilment-stage.blade.php` with the data
 * `OrderController::order_view()` really passes it.
 *
 * Both locales, because every string on the card is translated server-side and the Arabic strings
 * are what a merchant on an RTL page reads.
 *
 * THE `picked` STATE IS RENDERED, not `not_started`, because it is the one that draws the most:
 * the warning-tone badge, the two stamp rows, the forward PRIMARY button and the backward
 * SECONDARY one. A card with one control would leave half the pairs unmeasured.
 *
 * Writes `fulfilment-en.html` and `fulfilment-ar.html` into the directory given as argv[1].
 * Run by `measure-ord008-fulfilment-contrast.cjs`.
 *
 * IT CREATES ITS OWN THROWAWAY SQLITE FILE AND MIGRATES `settings` INTO IT, because the card
 * prints the pick stamp through `Utility::dateFormat()`, which reads `site_date_format` out of
 * that table -- the merchant's own format in the merchant's own language (`P2.5-PKG-M`: `date()`
 * is not locale-aware at all, so the Arabic order list used to read `Nov 6, 2026` inside a
 * right-to-left line). Rendering the stamp some other way to avoid a database would be measuring
 * markup the product does not serve. With the table empty the formatter falls back, which is what
 * a fresh store gets and is therefore the right thing to measure. The file is deleted on exit; no
 * real database is touched.
 */
$root = dirname(__DIR__, 3);
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$throwaway = tempnam(sys_get_temp_dir(), 'ord008-') . '.sqlite';
touch($throwaway);
register_shutdown_function(static fn () => @unlink($throwaway));

config([
    'database.default' => 'sqlite',
    'database.connections.sqlite.database' => $throwaway,
    'cache.default' => 'array',
]);

Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);

$out = $argv[1] ?? null;
if (! $out || ! is_dir($out)) {
    fwrite(STDERR, "usage: render-ord008-fulfilment-card.php <existing output directory>\n");
    exit(2);
}

use App\Support\Orders\FulfilmentStage;
use App\Support\Orders\FulfilmentStateMachine;

$stage = FulfilmentStage::PICKED;
$status = FulfilmentStateMachine::STATE_CONFIRMED;

foreach (['en', 'ar'] as $locale) {
    app()->setLocale($locale);

    $html = view('order.partials.fulfilment-stage', [
        'order' => ['id' => 4242, 'order_status' => $status],
        'ssFulfilmentAvailable' => true,
        'ssFulfilmentRow' => (object) [
            'stage' => $stage,
            'warehouse_id' => null,
            'picked_at' => '2026-11-29 09:00:00',
            'packed_at' => null,
            'recorded_by' => null,
        ],
        'ssFulfilmentStage' => $stage,
        'ssFulfilmentTargets' => FulfilmentStage::targetsFrom($stage, $status),
        'ssFulfilmentWarehouses' => [],
    ])->render();

    /*
     * THE PREMISE, because a harness measuring an empty fragment reads exactly like a pass. Four
     * things have to be on the card or the measurement below is about nothing: the badge, the
     * explanatory sentence, the forward control and the backward one.
     */
    foreach ([
        'data-ss-fulfilment-current' => 'the stage badge',
        'ss-help' => 'the explanatory sentence',
        'data-ss-fulfilment-stage="packed"' => 'the forward control',
        'data-ss-fulfilment-stage="not_started"' => 'the backward control',
    ] as $needle => $what) {
        if (! str_contains($html, $needle)) {
            fwrite(STDERR, "FAIL premise: the card rendered without {$what} ({$locale}).\n");
            exit(1);
        }
    }

    file_put_contents($out . '/fulfilment-' . $locale . '.html', $html);
    printf("  rendered %s  %d bytes\n", $locale, strlen($html));
}
