#!/usr/bin/env php
<?php

/**
 * `CTRL-003` — RENDER `<x-ss.maintenance-notice />`'S REAL MARKUP, AGAINST A THROWAWAY DATABASE.
 * =================================================================================================
 *
 * `CTRL-001`'s next action asks for the compositing contrast harness over **three** control views.
 * Two are routes and the harness measures them. The third is this COMPONENT, and it cannot be
 * measured the same way for a reason that is correct behaviour rather than a gap: its own docblock
 * says it *"RENDERS ABSOLUTELY NOTHING WHEN THERE IS NOTHING LIVE, and that is the first
 * requirement rather than a nicety"*, because `layouts/app.blade.php` includes it on all 334
 * merchant screens and an empty wrapper would be a layout change to every one of them.
 *
 * The dev fixture holds **zero** rows in `platform_maintenance_announcements`, so on every screen
 * in every combination the component contributes no element at all. A contrast run over it would
 * report "0 findings" having measured nothing — the exact shape this project keeps recording.
 *
 * AND SEEDING THE FIXTURE IS NOT AVAILABLE. `database/p2dev.sqlite` in this worktree is a real
 * file, and `prem-before`'s is a SYMLINK TO IT — measured 2026-12-01, same inode 3506218. A
 * published announcement would therefore put a banner on all 334 merchant screens in BOTH of this
 * lane's trees, the read-only historical checkout included, and that checkout is the before/after
 * baseline: the one thing that must not move.
 *
 * THE HAZARD IS NARROWER THAN THE FIRST DRAFT OF THIS COMMENT CLAIMED, and the correction belongs
 * here rather than only in a report. That draft said the file was shared with "every other lane's
 * harness". Measured: `comm`, `store` and `supp` each hold an INDEPENDENT copy (different inodes
 * and sizes) and nine other worktrees hold none. The reason not to seed it stands without the
 * overstatement, and the guard below is unaffected either way — it refuses ONE path, the one this
 * script could actually damage.
 *
 * SO THIS WRITES TO A COPY AND PRINTS THE MARKUP. The copy is made by the caller, named on the
 * command line, and discarded afterwards; nothing shared is touched. The markup it prints is the
 * component's OWN output — the real Blade component, the real `MaintenanceAnnouncements::live()`
 * read, the real `x-ss.status-badge` inside it — and is then injected into a real admin page by
 * `measure-maintenance-notice-live.cjs`, which is the same instrument used for the `a.alert-link`
 * cascade: real page, real stylesheets, real load order, real ancestor chain, only the element
 * under test placed there.
 *
 * BOTH SEVERITIES ARE SEEDED, because the component's docblock states that the urgent and the quiet
 * announcement "differ by a word as well as by a hue" — so measuring one tells you nothing about
 * the other, and the tones come from different design-system tokens.
 *
 * usage:  php render-maintenance-notice-markup.php <throwaway.sqlite> [en|ar]
 */

[$self, $database, $locale] = array_pad($argv, 3, null);

if (! $database || ! is_file($database)) {
    fwrite(STDERR, "usage: render-maintenance-notice-markup.php <throwaway.sqlite> [en|ar]\n");
    fwrite(STDERR, "The database must be a COPY. This script writes to it.\n");
    exit(2);
}

$real = realpath(dirname(__DIR__, 3) . '/database/p2dev.sqlite');

if ($real !== false && realpath($database) === $real) {
    fwrite(STDERR, "REFUSED: that is the lane's fixture, not a copy. `prem-before`'s copy is a\n");
    fwrite(STDERR, "symlink to it, so seeding it would put a banner on all 334 merchant screens in\n");
    fwrite(STDERR, "both trees and move the read-only historical before/after baseline.\n");
    exit(2);
}

$locale = in_array($locale, ['en', 'ar'], true) ? $locale : 'en';

putenv('DB_CONNECTION=sqlite');
putenv('DB_DATABASE=' . $database);
putenv('CACHE_STORE=array');
putenv('APP_ENV=local');
putenv('APP_DEBUG=false');

require dirname(__DIR__, 3) . '/vendor/autoload.php';
$app = require_once dirname(__DIR__, 3) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\PlatformMaintenanceAnnouncement;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Blade;

App::setLocale($locale);

/* A clean slate in the COPY, so a re-run cannot accumulate rows and change the markup. */
PlatformMaintenanceAnnouncement::query()->delete();

foreach ([
    ['severity' => 'notice', 'title_en' => 'Scheduled maintenance on Sunday',
     'title_ar' => 'صيانة مجدولة يوم الأحد',
     'body_en' => 'The storefront stays open. Order exports will be unavailable between 02:00 and 04:00.',
     'body_ar' => 'تبقى الواجهة مفتوحة. لن تتوفر عمليات تصدير الطلبات بين الساعة 02:00 و04:00.'],
    ['severity' => 'urgent', 'title_en' => 'Payments are degraded',
     'title_ar' => 'خدمة المدفوعات متعطلة جزئياً',
     'body_en' => 'Card payments are failing intermittently. Cash on delivery is unaffected.',
     'body_ar' => 'تفشل مدفوعات البطاقات بشكل متقطع. الدفع عند الاستلام غير متأثر.'],
] as $row) {
    $announcement = new PlatformMaintenanceAnnouncement();
    foreach ($row as $column => $value) {
        $announcement->{$column} = $value;
    }
    $announcement->is_published = true;
    $announcement->starts_at = null;
    $announcement->ends_at = null;
    $announcement->created_by = 1;
    $announcement->save();
}

$live = \App\Support\Control\MaintenanceAnnouncements::live($locale);

if (count($live) !== 2) {
    fwrite(STDERR, 'PREMISE FAILED: MaintenanceAnnouncements::live() returned ' . count($live)
        . " announcements, not the 2 just seeded. The markup below would not be the component's\n"
        . "output for a live announcement, so it is not printed.\n");
    exit(2);
}

/* The component itself, through the real Blade compiler. */
echo Blade::render('<x-ss.maintenance-notice />');
echo "\n";

exit(0);
