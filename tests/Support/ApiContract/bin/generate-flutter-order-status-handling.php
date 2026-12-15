#!/usr/bin/env php
<?php

/**
 * `ORD-008` — WHICH `delivered_status` VALUES THE SHIPPED FLUTTER ADMIN APP REALLY HANDLES.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * WHY THIS ARTIFACT EXISTS
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The owner's `ORD-008` decision of 2026-11-29 says, in as many words:
 *
 *     Prove compatibility with existing Flutter clients. Do not assume unknown values are safely
 *     ignored.
 *
 * They are not safely ignored. `lib/view/new_widgets/order_status_badge.dart` has a `default:` on
 * every one of its four status switches, so an unknown integer does NOT crash the app and does NOT
 * log anyone out — it renders a label, and that label is `'status_unrecognised'.tr`. A merchant
 * whose order sat in such a state would read "status unrecognised" on their own order, in both
 * languages, where they previously read a real status.
 *
 * So "the client degrades gracefully" and "the client degrades usefully" are different claims, and
 * only the first is true. This script records which integers the client really handles, as a
 * COMMITTED artifact, so that `Tests\Unit\ApiContract\FlutterOrderStatusHandlingTest` can fail CI
 * if the server's own vocabulary (`App\Support\Api\OrderStatusContract::KEYS`) ever grows past it.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * COMMITTED, FOR `FlutterEndpointManifestTest`'s REASON — AND WITH ITS WARNING
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * CI has no Flutter checkout, which is the whole point of committing the snapshot and also its
 * weakness: `flutter-endpoints.json` was stale by three endpoints, and all three were order
 * endpoints that had just moved. The same hazard applies here, so the artifact records its source
 * file and the commit it was taken from, and this generator is re-runnable against a real checkout:
 *
 *     php tests/Support/ApiContract/bin/generate-flutter-order-status-handling.php /path/to/StoreSyria_app98
 *
 * A STALE ARTIFACT FAILS IN THE SAFE DIRECTION. It records which values the client handles; if the
 * client has since LEARNED more, the test is merely stricter than it needs to be. If the client has
 * since forgotten some, nothing here notices — which is stated rather than papered over, and is why
 * the test's message names this file and tells the reader to regenerate it.
 */

$repo = $argv[1] ?? '/home/user/StoreSyria_app98';
$source = $repo . '/lib/view/new_widgets/order_status_badge.dart';

if (! is_file($source)) {
    fwrite(STDERR, "No such file: {$source}\n");
    fwrite(STDERR, "Usage: {$argv[0]} /path/to/StoreSyria_app98\n");
    exit(1);
}

$dart = (string) file_get_contents($source);

/**
 * The `case N:` integers inside one named static method's own body.
 *
 * Sliced to the method rather than searched over the whole file: the file holds four status
 * switches plus a payment one, and a census over all of them would answer a different question
 * from "which values does THIS switch handle" — the keyed-on-spelling failure the skill records.
 */
$casesIn = static function (string $method) use ($dart, $source): array {
    $start = strpos($dart, 'static ' . $method);

    if ($start === false) {
        $start = strpos($dart, $method . '(');
    }

    if ($start === false) {
        fwrite(STDERR, "Could not find {$method} in {$source}\n");
        exit(1);
    }

    /* To the end of the switch: the first `default:` after the method's opening, plus its return. */
    $defaultAt = strpos($dart, 'default:', $start);

    if ($defaultAt === false) {
        fwrite(STDERR, "Could not find a default: branch in {$method}\n");
        exit(1);
    }

    $body = substr($dart, $start, $defaultAt - $start);

    preg_match_all('/\bcase\s+(\d+)\s*:/', $body, $matches);

    $cases = array_map('intval', $matches[1]);
    sort($cases);

    return array_values(array_unique($cases));
};

/** The literal the `default:` after a named method returns, so the artifact says what a miss shows. */
$defaultReturnIn = static function (string $method) use ($dart): ?string {
    /* `static <ReturnType> <method>(` -- the return type sits between the two words, so a search
       for `static <method>` finds nothing. Measured: the first draft of this script emitted `null`
       for all three, which would have put an artifact in the tree claiming the client shows
       NOTHING for an unknown value -- the opposite of the fact this file exists to record. */
    $start = strpos($dart, $method . '(');

    if ($start === false) {
        return null;
    }

    $defaultAt = strpos($dart, 'default:', $start);

    if ($defaultAt === false) {
        return null;
    }

    $tail = substr($dart, $defaultAt, 400);

    if (preg_match('/return\s+(.+?);/s', $tail, $m) === 1) {
        return trim(preg_replace('/\s+/', ' ', $m[1]));
    }

    return null;
};

$commit = trim((string) @shell_exec('cd ' . escapeshellarg($repo) . ' && git rev-parse HEAD 2>/dev/null'));

$artifact = [
    '_comment' => 'GENERATED by tests/Support/ApiContract/bin/generate-flutter-order-status-handling.php. '
        . 'Which orders.delivered_status integers the shipped Flutter admin app renders a real status '
        . 'for, and what it shows for one it does not know. Do not hand-edit; regenerate against a '
        . 'real StoreSyria_app98 checkout.',
    '_source' => 'StoreSyria_app98/lib/view/new_widgets/order_status_badge.dart',
    '_source_commit' => $commit === '' ? null : $commit,
    '_generated_for' => 'ORD-008 (the owner decision of 2026-11-29: "Do not assume unknown values are safely ignored")',
    'handled' => [
        'getOrderLabel' => $casesIn('getOrderLabel'),
        'getOrderName' => $casesIn('getOrderName'),
        'getOrderDescription' => $casesIn('getOrderDescription'),
        'getOrderConfig' => $casesIn('getOrderConfig'),
    ],
    'what_an_unknown_value_shows' => [
        'getOrderLabel' => $defaultReturnIn('getOrderLabel'),
        'getOrderName' => $defaultReturnIn('getOrderName'),
        'getOrderDescription' => $defaultReturnIn('getOrderDescription'),
    ],
    'status_picker' => [
        '_comment' => 'The integers the merchant can CHOOSE in the app, from payment_status_bottom_sheet.dart.',
        'ids' => (function () use ($repo): array {
            $sheet = $repo . '/lib/view/new_widgets/payment_status_bottom_sheet.dart';

            if (! is_file($sheet)) {
                return [];
            }

            if (preg_match('/statusIds\s*=\s*\[([0-9,\s]+)\]/', (string) file_get_contents($sheet), $m) !== 1) {
                return [];
            }

            return array_values(array_map('intval', array_filter(array_map('trim', explode(',', $m[1])), 'strlen')));
        })(),
    ],
    'reads_order_status_key' => (function () use ($repo): bool {
        $hits = trim((string) @shell_exec(
            'grep -rl ' . escapeshellarg('order_status_key') . ' ' . escapeshellarg($repo . '/lib') . ' 2>/dev/null'
        ));

        return $hits !== '';
    })(),
];

$out = dirname(__DIR__) . '/manifests/flutter-order-status-handling.json';

file_put_contents($out, json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

echo "Wrote {$out}\n";
echo json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
