#!/usr/bin/env php
<?php

/**
 * WHICH RESPONSE KEYS THE SHIPPED FLUTTER ADMIN APP READS AND RENDERS.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * THE HOLE THIS CLOSES, AND WHY NEITHER REPOSITORY COULD CLOSE IT ALONE
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The endpoint manifest beside this one protects PATHS. This protects the FIELDS on a path, and the
 * difference is a live example rather than a hypothetical:
 *
 *   `Api\DashboardController::OrderList` paginates whole `Order` models with no `select()`, so
 *   `order_source` reaches the client only as a side effect of that. Its SIBLING `Top_orders`, in
 *   the same controller and serving the same kind of list, HAS an explicit `select()` — and that
 *   select omits `order_source`. So the exact change that would blank a shipped merchant's
 *   order-source chip has already been written once, next door, by somebody with no reason to know
 *   an installed app reads the column.
 *
 * IF IT HAPPENED, EVERY TEST IN BOTH REPOSITORIES WOULD STAY GREEN. The Flutter app's tests stub
 * the response, so they never see the server stop sending the key; the server's tests do not know
 * the app reads it. The failure would land on an installed phone, which cannot be told the server
 * changed its mind.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * THE KEYS ARE READ, NEVER RESTATED
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The Flutter repository PUBLISHES them, in `test/contract/client-endpoints.json` under
 * `response_keys_read`, verified on its side by `test/contract/response_keys_read_test.dart`. This
 * script copies that block verbatim. **It does not contain a list of keys**, and neither does the
 * test that consumes the artifact.
 *
 * That is deliberate and it is the whole method. A second hand-written list of the same keys is the
 * duplicated-figure hazard this project has hit repeatedly — eleven docblocks carrying a stale
 * model-caching figure, a per-phase table stale by 22 requirements — and it would be WORSE here
 * than in those cases, because the authority lives in a DIFFERENT REPOSITORY and no ratchet in this
 * one could ever notice it drifting. So the only honest shape is: read the published file, record
 * where and when it was read, and tell the reader how to read it again.
 *
 *     php tests/Support/ApiContract/bin/generate-flutter-response-keys-read.php /path/to/StoreSyria_app98
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * WHICH DIRECTION A STALE ARTIFACT FAILS IN — stated, because it is not the safe one here
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `flutter-order-status-handling.json`'s staleness is safe: it records what the client can handle,
 * so an out-of-date copy makes the server's test merely stricter. **This one is the opposite.** It
 * records what the client READS, so if the app has since started reading an eighth key, a stale
 * artifact leaves that key unprotected and nothing says so. The sibling endpoint manifest went
 * stale by three endpoints exactly this way.
 *
 * Nothing in this repository can detect that, so it is not claimed to. What this script does is
 * record the source commit and the date, so the consuming test can print them and a reader can see
 * how old the claim is.
 */

$repo = $argv[1] ?? '/home/user/StoreSyria_app98';
$source = $repo . '/test/contract/client-endpoints.json';

if (! is_file($source)) {
    fwrite(STDERR, "No such file: {$source}\n");
    fwrite(STDERR, "Usage: {$argv[0]} /path/to/StoreSyria_app98\n");
    exit(1);
}

$published = json_decode((string) file_get_contents($source), true);

if (! is_array($published)) {
    fwrite(STDERR, "{$source} is not readable JSON.\n");
    exit(1);
}

if (! array_key_exists('response_keys_read', $published)) {
    fwrite(STDERR, "{$source} carries no `response_keys_read` block.\n");
    fwrite(STDERR, "That block is what this artifact exists to copy. If the Flutter side has\n");
    fwrite(STDERR, "renamed or removed it, DO NOT invent the keys here -- find out what replaced\n");
    fwrite(STDERR, "it, because a hand-written list in this repository could never be checked\n");
    fwrite(STDERR, "against the app that actually reads them.\n");
    exit(1);
}

$keys = $published['response_keys_read'];

if (! is_array($keys) || $keys === []) {
    fwrite(STDERR, "`response_keys_read` is empty or is not an object.\n");
    exit(1);
}

/* Every value must be a non-empty list of non-empty strings, or the consuming test would assert
   nothing for that endpoint and say it had. Refused here rather than written out. */
foreach ($keys as $endpoint => $fields) {
    if (! is_string($endpoint) || trim($endpoint) === '') {
        fwrite(STDERR, "`response_keys_read` has an endpoint whose name is not a string.\n");
        exit(1);
    }

    if (! is_array($fields) || $fields === []) {
        fwrite(STDERR, "`response_keys_read[{$endpoint}]` lists no keys.\n");
        exit(1);
    }

    foreach ($fields as $field) {
        if (! is_string($field) || trim($field) === '') {
            fwrite(STDERR, "`response_keys_read[{$endpoint}]` holds a key that is not a string.\n");
            exit(1);
        }
    }
}

$commit = trim((string) @shell_exec('cd ' . escapeshellarg($repo) . ' && git rev-parse HEAD 2>/dev/null'));

$artifact = [
    '_comment' => 'GENERATED by tests/Support/ApiContract/bin/generate-flutter-response-keys-read.php. '
        . 'A VERBATIM copy of the `response_keys_read` block the Flutter repository publishes: the '
        . 'response keys a shipped client reads and renders, so dropping one blanks a tile on an '
        . 'installed phone with every test in both repositories green. Do not hand-edit and do not '
        . 'add a key here -- regenerate against a real StoreSyria_app98 checkout. A key written '
        . 'here by hand would be a claim about an app this repository cannot read.',
    '_source' => 'StoreSyria_app98/test/contract/client-endpoints.json (response_keys_read)',
    '_source_commit' => $commit === '' ? null : $commit,
    '_source_verified_by' => $published['_verified_by'] ?? null,
    '_published_comment' => $published['_response_keys_comment'] ?? null,
    '_base_path' => $published['base_path'] ?? null,
    '_generated_at' => gmdate('c'),
    '_staleness_direction' => 'UNSAFE. This records what the client READS, so an out-of-date copy '
        . 'leaves a newly-read key unprotected and nothing in this repository can detect that. The '
        . 'sibling endpoint manifest went stale by three endpoints exactly this way. The source '
        . 'commit and date above are how a reader judges the age of the claim.',
    'response_keys_read' => $keys,
];

$out = dirname(__DIR__) . '/manifests/flutter-response-keys-read.json';

file_put_contents($out, json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

$total = 0;

foreach ($keys as $fields) {
    $total += count($fields);
}

fwrite(STDOUT, "Wrote {$out}\n");
fwrite(STDOUT, '  endpoints: ' . count($keys) . "\n");
fwrite(STDOUT, "  keys:      {$total}\n");
fwrite(STDOUT, '  commit:    ' . ($commit === '' ? '(not a git checkout)' : $commit) . "\n");

foreach ($keys as $endpoint => $fields) {
    fwrite(STDOUT, '    ' . str_pad($endpoint, 20) . implode(', ', $fields) . "\n");
}
