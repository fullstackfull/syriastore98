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
 *   php verify-capture-assertions.php <dir> [<dir> ...] [--baseline <file>]
 *                                       [--sidecars-only] [--allow-unasserted] [--quiet]
 */

$argvIn = array_slice($argv, 1);
$dirs = array_values(array_filter($argvIn, fn ($a) => ! str_starts_with($a, '--')));
$allowUnasserted = in_array('--allow-unasserted', $argvIn, true);
$quiet = in_array('--quiet', $argvIn, true);

/*
 * `--sidecars-only`: JUDGE AN EVIDENCE DIRECTORY WHOSE PNGs WERE DELIBERATELY NOT COMMITTED.
 *
 * This is not a convenience, and it is not the retrofit case `--allow-unasserted` covers. The
 * 2026-12-01 merchant sweep's **244 PNGs are 42 MB and were left out of the repository on purpose**
 * -- regenerable from one command -- while its 244 sidecars ARE committed. So the one directory
 * where the per-surface floor most needs to be run is the one this gate refused outright: no PNG,
 * premise failed, nothing judged. A gate that cannot read the evidence base it was built for is
 * not much of a gate.
 *
 * WHAT IS GIVEN UP IS NAMED RATHER THAN HIDDEN. With no PNG beside it, `capture-name-mismatch`
 * cannot be judged -- that rule compares the sidecar's own `capture` field against the file it
 * sits beside, and there is no file. Every other rule reads the sidecar alone and is unaffected.
 * The output says so, and the count of unjudgeable rules is printed rather than silently dropping
 * to zero findings.
 *
 * IT IS NOT A SUBSTITUTE FOR A RUN WITH PNGs. A sidecar is a reading taken at capture time; the
 * PNG is what a human looks at. This mode judges the reading, which is the half a machine can
 * check, and a directory that HAS its PNGs is still judged with them.
 */
$sidecarsOnly = in_array('--sidecars-only', $argvIn, true);

/*
 * `--baseline <file>`: THE PER-SURFACE FLOOR, AND WHY THE GATE NEEDED ONE.
 *
 * Without it the comparator's content rule compares `contentInnerTextLen` against ZERO, so it
 * admits any capture carrying some text. Measured 2026-12-01: `/customer` was photographed with
 * its ajax grid empty in two of three identical runs, read 288 characters against the populated
 * render's 576, and PASSED every rule this gate applies -- right route, right title, right theme,
 * right direction, landmark found. Re-capturing an evidence base under the gate as it stood would
 * not have caught that class at all.
 *
 * The file is `{"<capture>.png": <contentInnerTextLen>}` from a SETTLED run. Cells absent from it
 * are counted and printed rather than passed quietly or failed -- a first capture of a new surface
 * has nothing to compare against, and both of the other dispositions are wrong.
 */
$baseline = null;
$baselineFile = null;
foreach ($argvIn as $i => $a) {
    if ($a === '--baseline') {
        $baselineFile = $argvIn[$i + 1] ?? null;
        break;
    }
    if (str_starts_with($a, '--baseline=')) {
        $baselineFile = substr($a, 11);
        break;
    }
}
if ($baselineFile !== null) {
    $dirs = array_values(array_filter($dirs, fn ($d) => $d !== $baselineFile));
    $decoded = is_file($baselineFile) ? json_decode((string) file_get_contents($baselineFile), true) : null;
    if (! is_array($decoded) || $decoded === []) {
        fwrite(STDERR, "PREMISE FAILED: --baseline {$baselineFile} is not a non-empty JSON object.\n");
        fwrite(STDERR, "A baseline that loaded nothing would make the floor silently inert, which is\n");
        fwrite(STDERR, "the one failure this gate exists to avoid.\n");
        exit(2);
    }
    $baseline = [];
    foreach ($decoded as $capture => $len) {
        if (is_int($len) || (is_string($len) && ctype_digit($len))) {
            $baseline[(string) $capture] = (int) $len;
        }
    }
}

if (! $dirs) {
    fwrite(STDERR, "usage: php verify-capture-assertions.php <dir> [...] [--baseline <file>]\n");
    fwrite(STDERR, "       [--sidecars-only] [--allow-unasserted] [--quiet]\n");
    exit(2);
}

$root = dirname(__DIR__, 4);
require $root . '/vendor/autoload.php';
require $root . '/tests/Support/Evidence/CaptureAssertionVerdict.php';

use Tests\Support\Evidence\CaptureAssertionVerdict;

$totalPngs = 0;
$totalSidecars = 0;
$judged = 0;
$unbaselined = [];
$findings = [];
$lengthsByDir = [];
$unjudgeable = 0;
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

    if (! $pngs && $sidecarsOnly) {
        /* The committed case: sidecars without their PNGs. Judge the readings, name the rule that
           cannot be judged, and count it -- never let it quietly become "0 findings". */
        $orphans = [];
        $it2 = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it2 as $f) {
            if ($f->isFile() && str_ends_with($f->getFilename(), '.assert.json')) {
                $orphans[] = $f->getPathname();
            }
        }
        sort($orphans);

        if (! $orphans) {
            $premise[] = "$dir: holds neither a PNG nor a sidecar, so there is nothing to judge";
            continue;
        }

        $totalSidecars += count($orphans);
        $unjudgeable += count($orphans);

        foreach ($orphans as $file) {
            $sidecar = json_decode((string) file_get_contents($file), true);
            $judged++;
            if (! is_array($sidecar)) {
                $findings[] = [$file, ['incomplete-sidecar: the file is not JSON']];
                continue;
            }
            $name = (string) ($sidecar['capture'] ?? basename($file, '.assert.json'));
            if ($baseline !== null && ! array_key_exists($name, $baseline)) {
                $unbaselined[] = $file;
            }
            /* No `$fileBeside`: there is no PNG, so `capture-name-mismatch` is not judged here. */
            $verdict = CaptureAssertionVerdict::of($sidecar, null, $baseline);
            if ($verdict) {
                $findings[] = [$file, $verdict];
            }

            /*
             * THE THEME-PAIR FLOOR MUST BE FED HERE TOO, AND THE FIRST DRAFT DID NOT DO IT -- it
             * collected lengths only in the PNG-beside-sidecar loop, so `--sidecars-only` printed
             * `theme-pair findings 0` over an evidence base holding FIVE measured divergences. A
             * zero from a rule that never ran is indistinguishable from a clean result, which is
             * the defect class this whole gate exists for, reproduced in the gate's own reporting.
             * The premise check below is what turns that into a refusal instead of a zero.
             */
            $len = ($sidecar['observed'] ?? [])['contentInnerTextLen'] ?? null;
            if (is_int($len)) {
                $lengthsByDir[$dir][$name] = $len;
            }
        }

        continue;
    }

    if (! $pngs) {
        $premise[] = "$dir: holds no PNG, so there is nothing to assert about"
            . ' (pass --sidecars-only to judge the readings of an evidence base whose captures'
            . ' were deliberately not committed)';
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
        if ($baseline !== null && ! array_key_exists(basename($png), $baseline)) {
            $unbaselined[] = $png;
        }
        $verdict = CaptureAssertionVerdict::of($sidecar, basename($png), $baseline);
        if ($verdict) {
            $findings[] = [$png, $verdict];
        }

        /*
         * Collected per directory for the THEME-PAIR FLOOR below, which needs a surface's cells
         * together rather than one sidecar at a time. Per directory and not globally: two sweeps of
         * the same surface at different commits legitimately differ, so pooling them would compare
         * a `before` cell against an `after` one and invent findings.
         */
        $len = ($sidecar['observed'] ?? [])['contentInnerTextLen'] ?? null;
        if (is_int($len)) {
            $lengthsByDir[$dir][basename($png)] = $len;
        }
    }
}

/*
 * THE THEME-PAIR FLOOR -- the half of `P2.5-B-02` that `--baseline` cannot reach.
 *
 * `--baseline` covers captures taken from now on. It leaves the 2,558 historical captures and every
 * first capture of a new surface checked against zero only, which a photograph of an empty ajax
 * grid passes (measured: /customer at 288 against a settled 576). This compares a surface's LIGHT
 * and DARK cells of the same locale, which needs no earlier run at all: measured over the committed
 * 2026-12-01 sweep, 117 of 122 theme pairs are identical TO THE CHARACTER while only 4 of 122
 * locale pairs are -- so theme does not change content length and a divergence inside a theme pair
 * is under-population. It runs ALWAYS, with or without a baseline.
 */
$themePairFindings = 0;
$themePairsFormed = 0;
foreach ($lengthsByDir as $dir => $lengths) {
    /* How many pairs the rule could actually compare -- reported so a zero finding count can be
       distinguished from a rule that had nothing to look at. */
    $byPair = [];
    foreach ($lengths as $capture => $len) {
        $coord = CaptureAssertionVerdict::themePairCoordinates((string) $capture);
        if ($coord !== null) {
            $byPair[$coord['surface'] . '|' . $coord['locale']][$coord['theme']] = true;
        }
    }
    foreach ($byPair as $sides) {
        if (isset($sides['light'], $sides['dark'])) {
            $themePairsFormed++;
        }
    }

    foreach (CaptureAssertionVerdict::acrossThemePairs($lengths) as $finding) {
        $findings[] = [$dir, [$finding]];
        $themePairFindings++;
    }
}

/*
 * A GATE THAT FORMED NO PAIR DID NOT RUN THIS RULE, AND MUST NOT PRINT A ZERO AS IF IT HAD.
 * This fired on its own first run: the lengths were collected in one of the two judging loops only.
 */
if ($judged > 0 && $themePairsFormed === 0) {
    $premise[] = sprintf(
        'the theme-pair floor formed NO pair from %d judged sidecar(s), so it checked nothing. '
        . 'Either no surface was captured in both themes, or the capture names parse as neither '
        . '`<surface>__<light|dark>-<lang>.png` nor `<surface>__<lang>_<dir>_<theme>.png`. A zero '
        . 'finding count here would be a rule that never ran, not a clean evidence base.',
        $judged
    );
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
echo 'theme-pair pairs       ' . $themePairsFormed . " formed (light against dark, per surface and locale)\n";
echo 'theme-pair findings    ' . $themePairFindings . " (the floor that needs no baseline -- light\n";
echo "                        against dark for each surface and locale; it runs with or without\n";
echo "                        --baseline, so the historical captures are covered too)\n";
if ($unjudgeable > 0) {
    echo 'judged WITHOUT a capture ' . $unjudgeable . " -- `capture-name-mismatch` could not be\n";
    echo "                        applied to these, because the rule compares the sidecar against\n";
    echo "                        the PNG beside it and there is no PNG. Every other rule reads the\n";
    echo "                        sidecar alone and was applied.\n";
}
if ($baseline === null) {
    echo "per-surface floor       NOT APPLIED -- no --baseline given, so the content rule compares\n";
    echo "                        against zero and admits a capture of a page whose ajax had not\n";
    echo "                        arrived (measured: /customer at 288 against a settled 576)\n";
} else {
    echo 'per-surface floor       applied, ' . count($baseline) . ' cell(s) in ' . $baselineFile . "\n";
    echo 'cells with no baseline  ' . count($unbaselined) . " (counted, not passed and not failed)\n";
    foreach (array_slice($unbaselined, 0, 12) as $u) {
        echo '   ? ' . basename($u) . "\n";
    }
    if (count($unbaselined) > 12) {
        echo '   ? ... and ' . (count($unbaselined) - 12) . " more\n";
    }
}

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
