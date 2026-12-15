#!/usr/bin/env php
<?php

/**
 * `P2.5-B-02` — BUILD THE PER-SURFACE FLOOR FROM A **SETTLED** RUN, AND REFUSE ANYTHING ELSE.
 * =================================================================================================
 *
 * The floor in `CaptureAssertionVerdict` compares a capture's `contentInnerTextLen` against the
 * same cell's previous settled reading. This writes that file.
 *
 * THE OBVIOUS SOURCE IS CONTAMINATED, WHICH IS THE WHOLE REASON THIS IS A TOOL AND NOT A ONE-LINER.
 * Seeding the baseline from the 244 sidecars committed on 2026-12-01 would bake the defect in:
 * those were taken by a sweep that waited `load` plus a flat 400ms, and measured afterwards,
 * `/support_ticket light-en` reads **92** there against a settled **174** — so that cell's
 * expectation would be 47% too low and the gate permanently lenient on it. `/customer light-en`
 * was photographed with its grid empty in two of three identical runs.
 *
 * So the input must be a run taken AFTER the settle fix, and this script will not silently accept
 * one that was not. It cannot read a harness's mind, so it checks the two things it can:
 *
 *   - the run's own `measurements.json` must carry the `unsettled` key, which only the settled
 *     sweep writes. A directory from the older harness is REFUSED by name rather than averaged in;
 *   - `unsettled` must be EMPTY. A cell still moving at the ceiling was measured mid-flight, and
 *     its reading is exactly the thing this file exists to stop becoming an expectation.
 *
 * MERGING IS ADDITIVE AND NEVER SILENT. With `--merge <existing>` a cell already in the file keeps
 * its value unless the new reading is LARGER, and every change is printed. A larger settled reading
 * means the old one was short — which is the defect — so it wins; a smaller one is the shape this
 * gate refuses, so it is reported and NOT written.
 *
 * usage:
 *   php build-capture-baseline.php <run-dir> [<run-dir> ...] [--merge <file>] --out <file>
 */

$argvIn = array_slice($argv, 1);

$flag = function (string $name) use ($argvIn): ?string {
    foreach ($argvIn as $i => $a) {
        if ($a === '--' . $name) {
            return $argvIn[$i + 1] ?? null;
        }
        if (str_starts_with($a, '--' . $name . '=')) {
            return substr($a, strlen($name) + 3);
        }
    }

    return null;
};

$out = $flag('out');
$mergeFile = $flag('merge');
$consumed = array_filter([$out, $mergeFile]);
$dirs = array_values(array_filter(
    $argvIn,
    fn ($a) => ! str_starts_with($a, '--') && ! in_array($a, $consumed, true)
));

if (! $dirs || $out === null) {
    fwrite(STDERR, "usage: php build-capture-baseline.php <run-dir> [...] [--merge <file>] --out <file>\n");
    exit(2);
}

$baseline = [];
if ($mergeFile !== null) {
    $decoded = is_file($mergeFile) ? json_decode((string) file_get_contents($mergeFile), true) : null;
    if (! is_array($decoded)) {
        fwrite(STDERR, "PREMISE FAILED: --merge {$mergeFile} is not readable as a JSON object.\n");
        exit(2);
    }
    foreach ($decoded as $k => $v) {
        if (is_int($v)) {
            $baseline[(string) $k] = $v;
        }
    }
    echo 'merging into ' . count($baseline) . " existing cell(s) from {$mergeFile}\n";
}

$added = $raised = $refused = 0;
$kept = [];

foreach ($dirs as $dir) {
    if (! is_dir($dir)) {
        fwrite(STDERR, "PREMISE FAILED: {$dir} is not a directory.\n");
        exit(2);
    }

    $measurements = $dir . '/measurements.json';
    if (! is_file($measurements)) {
        fwrite(STDERR, "PREMISE FAILED: {$dir} has no measurements.json, so there is no way to\n");
        fwrite(STDERR, "tell whether its captures came from a settled run. Refusing it.\n");
        exit(2);
    }

    $run = json_decode((string) file_get_contents($measurements), true);
    if (! is_array($run) || ! array_key_exists('unsettled', $run)) {
        fwrite(STDERR, "PREMISE FAILED: {$dir}/measurements.json carries no `unsettled` key, so it was\n");
        fwrite(STDERR, "written by the harness from BEFORE the settle fix. Its readings may be of pages\n");
        fwrite(STDERR, "photographed before their ajax arrived -- measured: /support_ticket read 92\n");
        fwrite(STDERR, "there against a settled 174 -- and a baseline built from them would make the\n");
        fwrite(STDERR, "floor permanently lenient on exactly the cells it exists to catch.\n");
        exit(2);
    }

    if (! empty($run['unsettled'])) {
        fwrite(STDERR, "PREMISE FAILED: {$dir} reports " . count($run['unsettled']) . " unsettled cell(s):\n");
        foreach ($run['unsettled'] as $u) {
            fwrite(STDERR, '  ! ' . $u . "\n");
        }
        fwrite(STDERR, "A cell still moving at the settle ceiling was measured mid-flight. Re-run it\n");
        fwrite(STDERR, "rather than making its reading the expectation.\n");
        exit(2);
    }

    foreach (glob($dir . '/*.assert.json') ?: [] as $file) {
        $sidecar = json_decode((string) file_get_contents($file), true);
        if (! is_array($sidecar)) {
            continue;
        }

        $capture = (string) ($sidecar['capture'] ?? basename($file, '.assert.json'));
        $len = $sidecar['observed']['contentInnerTextLen'] ?? null;

        if (! is_int($len) || $len <= 0) {
            continue;
        }

        if (! array_key_exists($capture, $baseline)) {
            $baseline[$capture] = $len;
            $added++;
            continue;
        }

        if ($len > $baseline[$capture]) {
            echo sprintf("  RAISED %-44s %d -> %d (the stored reading was short)\n",
                $capture, $baseline[$capture], $len);
            $baseline[$capture] = $len;
            $raised++;
        } elseif ($len < $baseline[$capture]) {
            echo sprintf("  REFUSED %-43s %d < stored %d -- NOT written; this is the shape the\n"
                . "          floor refuses, so investigate the run rather than lowering the bar\n",
                $capture, $len, $baseline[$capture]);
            $refused++;
        } else {
            $kept[] = $capture;
        }
    }
}

ksort($baseline);
file_put_contents($out, json_encode($baseline, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

echo "\n================ RESULT ================\n";
echo 'cells in the baseline  ' . count($baseline) . "\n";
echo 'added                  ' . $added . "\n";
echo 'raised                 ' . $raised . "\n";
echo 'unchanged              ' . count($kept) . "\n";
echo 'refused (lower)        ' . $refused . "\n";
echo 'written to             ' . $out . "\n";

if (! $baseline) {
    echo "\nPREMISE FAILED -- the baseline is empty, so the floor it seeds would be inert.\n";
    exit(2);
}

echo $refused ? "WROTE, WITH REFUSALS\n" : "OK\n";
exit(0);
