#!/usr/bin/env php
<?php

/**
 * `P04-P4-03` — THE SHIPPED APP'S TRANSCRIPTION OF THE SERVER'S TRANSITION RULES.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * WHY THIS ARTIFACT EXISTS: FIVE TABLES ARE DUPLICATED ACROSS TWO REPOSITORIES AND NOTHING IN
 * THIS ONE COMPARED THEM
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The order payloads carry `delivered_status` and nothing about adjacency, and adding a
 * `permitted_targets` key to a shipped `api/admin` payload is a public API contract change that
 * `CLAUDE.md` §2 puts in the escalate set. So the shipped Flutter admin app does not ask the
 * server which moves it may offer — it TRANSCRIBES the rules, in
 * `lib/core/model/order_status_transitions.dart`, which names the five server tables it copies:
 *
 *     OrderStatusTransitions._permitted        <- FulfilmentStateMachine::PERMITTED
 *     OrderStatusTransitions.terminal          <- FulfilmentStateMachine::TERMINAL
 *     OrderStatusTransitions.forwardOnly       <- FulfilmentStateMachine::FORWARD_ONLY
 *     OrderStatusTransitions.unwritableTargets <- FulfilmentStateMachine::UNWRITABLE_TARGETS
 *     OrderStatusTransitions._wordForStatus    <- DashboardController::FULFILMENT_WORD_FOR_STATUS
 *
 * The app side has its own test over the transcription. **It does not read the server's code**: it
 * carries a SECOND hand-written copy of the matrix in its own `_ServerRules` class, so a drift that
 * the author of the drift transcribed into both places passes there. And `CLAUDE.md`'s rule is
 * flat: *a duplicated figure is only safe if something checks it.* Five tables, two repositories,
 * and the place they CHANGE is this one.
 *
 * THE DIRECTION THAT MATTERS IS SERVER-FIRST, which is why the ratchet belongs here. A change to
 * `PERMITTED` is made in this repository, in a pull request this CI runs. If the app offers a move
 * the server has stopped permitting, a merchant taps it, waits on a round trip and gets a refusal
 * toast; if the server starts permitting one the app does not offer, a legitimate workflow is
 * simply missing from the phone, which is how a merchant loses a workflow with nobody noticing —
 * the standard the web surfaces are held to in terms: *"0 permitted controls lost or added"*.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * COMMITTED, FOR `FlutterEndpointManifestTest`'s REASON — AND WITH ITS WARNING
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * CI has no Flutter checkout, which is why the snapshot is committed and also its weakness:
 * `flutter-endpoints.json` was once stale by three endpoints, all three of them order endpoints
 * that had just moved. So the artifact records its source file and the commit it was taken from,
 * and this generator is re-runnable:
 *
 *     php tests/Support/ApiContract/bin/generate-flutter-order-transitions.php /path/to/StoreSyria_app98
 *
 * A STALE ARTIFACT STILL FAILS USEFULLY HERE, and in the direction this ratchet is for: it holds
 * the rules the shipped client is believed to carry, so a server-side change that moves away from
 * them goes red whether or not the snapshot is current. What it cannot see is the app changing
 * first. That is stated rather than papered over, and the test's message names this script.
 *
 * It is NOT parsed with a Dart toolchain on purpose — the extraction is over `static const`
 * literals, and requiring a Flutter install to regenerate a 40-line JSON file would make the
 * artifact harder to refresh than to let rot.
 */

$repo = $argv[1] ?? '/home/user/StoreSyria_app98';
$source = $repo . '/lib/core/model/order_status_transitions.dart';

if (! is_file($source)) {
    fwrite(STDERR, "No such file: {$source}\n");
    fwrite(STDERR, "Usage: {$argv[0]} /path/to/StoreSyria_app98\n");
    exit(1);
}

$dart = (string) file_get_contents($source);

/*
 * COMMENTS ARE STRIPPED FIRST, and this is not hygiene — it is the census-reads-comments trap
 * `CLAUDE.md` records being hit eight times. This very file's docblocks quote the server's table
 * rows ("Delivered: forward into the return workflow, or re-stamped") and name the constants, so a
 * regex over the raw bytes would read prose about a rule as the rule.
 */
$stripped = preg_replace('~^\s*///.*$~m', '', $dart);
$stripped = preg_replace('~/\*.*?\*/~s', '', (string) $stripped);
$stripped = preg_replace('~^\s*//.*$~m', '', (string) $stripped);
$stripped = (string) $stripped;

/** `static const int pending = 0;` => ['pending' => 0]. The names every table below is written in. */
$ints = [];
preg_match_all('/static\s+const\s+int\s+(\w+)\s*=\s*(\d+)\s*;/', $stripped, $m, PREG_SET_ORDER);

foreach ($m as $match) {
    $ints[$match[1]] = (int) $match[2];
}

if ($ints === []) {
    fwrite(STDERR, "Found no `static const int` state names in {$source}\n");
    exit(1);
}

/** An identifier or a literal, resolved to the integer it names. */
$intOf = static function (string $token) use ($ints, $source) {
    $token = trim($token);

    if ($token === '') {
        return null;
    }

    if (preg_match('/^\d+$/', $token) === 1) {
        return (int) $token;
    }

    if (! array_key_exists($token, $ints)) {
        fwrite(STDERR, "Unknown state name `{$token}` in {$source}\n");
        exit(1);
    }

    return $ints[$token];
};

/** `static const List<int> name = <int>[a, b];` => the integers, sorted. */
$intList = static function (string $name) use ($stripped, $intOf, $source): array {
    if (preg_match('/static\s+const\s+List<int>\s+' . preg_quote($name, '/') . '\s*=\s*<int>\[(.*?)\]\s*;/s', $stripped, $m) !== 1) {
        fwrite(STDERR, "Could not find List<int> {$name} in {$source}\n");
        exit(1);
    }

    $values = array_filter(array_map('trim', explode(',', $m[1])), static fn ($t) => $t !== '');
    $values = array_map($intOf, $values);
    sort($values);

    return array_values($values);
};

/** `static const Map<int, String> name = <int, String>{ a: 'x', };` => [int => string]. */
$wordMap = static function (string $name) use ($stripped, $intOf, $source): array {
    if (preg_match('/static\s+const\s+Map<int,\s*String>\s+' . preg_quote($name, '/') . '\s*=\s*<int,\s*String>\{(.*?)\}\s*;/s', $stripped, $m) !== 1) {
        fwrite(STDERR, "Could not find Map<int, String> {$name} in {$source}\n");
        exit(1);
    }

    $out = [];
    preg_match_all("/(\w+)\s*:\s*'([^']*)'/", $m[1], $entries, PREG_SET_ORDER);

    foreach ($entries as $entry) {
        $out[(string) $intOf($entry[1])] = $entry[2];
    }

    ksort($out, SORT_NUMERIC);

    return $out;
};

/** `static const Map<int, List<String>> name = <int, List<String>>{ a: <String>['x'], };` */
$matrix = static function (string $name) use ($stripped, $intOf, $source): array {
    if (preg_match('/static\s+const\s+Map<int,\s*List<String>>\s+' . preg_quote($name, '/') . '\s*=\s*<int,\s*List<String>>\{(.*)\n\s*\}\s*;/s', $stripped, $m) !== 1) {
        fwrite(STDERR, "Could not find Map<int, List<String>> {$name} in {$source}\n");
        exit(1);
    }

    $out = [];
    preg_match_all('/(\w+)\s*:\s*<String>\[(.*?)\]/s', $m[1], $rows, PREG_SET_ORDER);

    foreach ($rows as $row) {
        $words = [];
        preg_match_all("/'([^']*)'/", $row[2], $found);

        foreach ($found[1] as $word) {
            $words[] = $word;
        }

        $out[(string) $intOf($row[1])] = $words;
    }

    ksort($out, SORT_NUMERIC);

    return $out;
};

$commit = trim((string) @shell_exec('cd ' . escapeshellarg($repo) . ' && git rev-parse HEAD 2>/dev/null'));

$artifact = [
    '_comment' => 'GENERATED by tests/Support/ApiContract/bin/generate-flutter-order-transitions.php. '
        . 'The five server tables the shipped Flutter admin app transcribes to decide which order-status '
        . 'controls it may draw. Do not hand-edit; regenerate against a real StoreSyria_app98 checkout.',
    '_source' => 'StoreSyria_app98/lib/core/model/order_status_transitions.dart',
    '_source_commit' => $commit !== '' ? $commit : null,
    '_generated_for' => 'P04-P4-03 (order lifecycle / fulfilment states): five tables duplicated across '
        . 'two repositories, with nothing in THIS one comparing them.',
    'state_names' => $ints,
    'picker_status_ids' => $intList('pickerStatusIds'),
    'terminal' => $intList('terminal'),
    'forward_only' => $intList('forwardOnly'),
    'unwritable_targets' => $intList('unwritableTargets'),
    /* Cast to objects so the JSON carries the STATE as a key rather than a position: these two
       are keyed maps whose keys happen to run 0..8 today, and a list would silently re-key if a
       row were ever absent -- the shape of defect this artifact exists to catch. */
    'word_for_status' => (object) $wordMap('_wordForStatus'),
    'permitted' => (object) $matrix('_permitted'),
];

$out = __DIR__ . '/../manifests/flutter-order-transitions.json';

file_put_contents($out, json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

fwrite(STDOUT, "Wrote {$out}\n");
fwrite(STDOUT, sprintf(
    "  %d state names, %d permitted rows, %d word mappings, picker %s\n",
    count($ints),
    count((array) $artifact['permitted']),
    count((array) $artifact['word_for_status']),
    implode(',', $artifact['picker_status_ids'])
));
