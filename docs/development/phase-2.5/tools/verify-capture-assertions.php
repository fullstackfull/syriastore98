#!/usr/bin/env php
<?php

/**
 * P2.5-B-02 -- THE GATE OVER THE PER-CAPTURE SIDECARS.
 * =================================================================================================
 *
 * Walks an evidence directory, reads every `<capture>.assert.json` written by
 * `capture-assertion.cjs`, and judges it with `Tests\Support\Evidence\CaptureAssertionVerdict` --
 * the same comparator the unit suite drives, so the rules exist in one place and cannot drift
 * between the gate and its test.
 *
 * THE PREMISE IS CHECKED AND IS FATAL, which is the whole lesson of the three gates this joins.
 * `detect-refusal-toast-captures.py` was once a silent guard filed as a green release gate: it
 * exited 0 when Pillow was absent, i.e. when it had checked NOTHING. So:
 *
 *   exit 0  every sidecar present was judged and none has a finding
 *   exit 1  at least one capture does not show the surface it claims
 *   exit 2  PREMISE FAILED -- the directory holds PNGs and no sidecars, or no PNGs at all.
 *           "Checked nothing" is never a pass.
 *
 * `--allow-unasserted` exists for the retrofit case and says so in the output: an evidence
 * directory captured BEFORE this tool existed has no sidecars, and reporting that honestly is
 * different from passing it. It still exits 2 if a directory has sidecars for SOME captures and
 * not others, because that is a harness that stopped writing them half way.
 *
 * usage:
 *   php verify-capture-assertions.php <dir> [<dir> ...] [--allow-unasserted] [--quiet]
 */

$argvIn = array_slice($argv, 1);
$dirs = array_values(array_filter($argvIn, fn ($a) => ! str_starts_with($a, '--')));
$allowUnasserted = in_array('--allow-unasserted', $argvIn, true);
$quiet = in_array('--quiet', $argvIn, true);

if (! $dirs) {
    fwrite(STDERR, "usage: php verify-capture-assertions.php <dir> [...] [--allow-unasserted] [--quiet]\n");
    exit(2);
}

$root = dirname(__DIR__, 4);
require $root . '/vendor/autoload.php';
require $root . '/tests/Support/Evidence/CaptureAssertionVerdict.php';

use Tests\Support\Evidence\CaptureAssertionVerdict;

$totalPngs = 0;
$totalSidecars = 0;
$judged = 0;
$findings = [];
$premise = [];

foreach ($dirs as $dir) {
    if (! is_dir($dir)) {
        $premise[] = "$dir: not a directory";
        continue;
    }

    $pngs = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isFile() && strtolower($f->getExtension()) === 'png') {
            $pngs[] = $f->getPathname();
        }
    }
    sort($pngs);

    if (! $pngs) {
        $premise[] = "$dir: holds no PNG, so there is nothing to assert about";
        continue;
    }

    $withSidecar = array_values(array_filter($pngs, fn ($p) => is_file($p . '.assert.json')));
    $totalPngs += count($pngs);
    $totalSidecars += count($withSidecar);

    if (! $withSidecar) {
        $line = sprintf('%s: %d capture(s), NO sidecars -- captured before the assertion existed',
            $dir, count($pngs));
        if ($allowUnasserted) {
            if (! $quiet) {
                echo "  UNASSERTED  $line\n";
            }
        } else {
            $premise[] = $line;
        }
        continue;
    }

    if (count($withSidecar) !== count($pngs)) {
        $premise[] = sprintf(
            '%s: %d of %d captures carry a sidecar -- a harness that writes them for some '
            . 'captures and not others is not evidence either way',
            $dir, count($withSidecar), count($pngs)
        );
    }

    foreach ($withSidecar as $png) {
        $raw = file_get_contents($png . '.assert.json');
        $sidecar = json_decode((string) $raw, true);
        if (! is_array($sidecar)) {
            $findings[] = [$png, ['incomplete-sidecar: the file is not JSON']];
            $judged++;
            continue;
        }
        $judged++;
        $verdict = CaptureAssertionVerdict::of($sidecar, basename($png));
        if ($verdict) {
            $findings[] = [$png, $verdict];
        }
    }
}

if (! $quiet) {
    echo "\n";
}
foreach ($findings as [$png, $verdict]) {
    echo '  FAIL  ' . $png . "\n";
    foreach ($verdict as $f) {
        echo '          ' . $f . "\n";
    }
}

echo "\n================ RESULT ================\n";
echo 'directories            ' . count($dirs) . "\n";
echo 'captures found         ' . $totalPngs . "\n";
echo 'sidecars found         ' . $totalSidecars . "\n";
echo 'sidecars judged        ' . $judged . "\n";
echo 'captures with findings ' . count($findings) . "\n";

if ($premise) {
    echo "\nPREMISE FAILED -- this run did not check what it was asked to check:\n";
    foreach ($premise as $p) {
        echo "  ! $p\n";
    }
    echo "A gate that checked nothing is not a pass.\n";
    exit(2);
}

if ($judged === 0) {
    echo "\nPREMISE FAILED -- no sidecar was judged.\n";
    exit(2);
}

echo $findings ? "FAIL\n" : "PASS\n";
exit($findings ? 1 : 0);
