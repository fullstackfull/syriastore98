#!/usr/bin/env php
<?php

/**
 * `P2.5-G-03` — DOES EACH EVIDENCE DIRECTORY'S RECORD COVER EVERY SURFACE IT VOUCHES FOR?
 * =================================================================================================
 *
 * The requirement: *"Each evidence directory's measurements.json records every surface it vouches
 * for"* — i.e. **"0 findings" must be evidenced, not attested.** The row that tracks it discusses
 * ONE directory, `web-closure-frag-2026-11-10`, where filtered re-runs (`--only finance`,
 * `--only variant-panels`) overwrote the earlier surfaces' findings so the file on disk records a
 * single surface against 29 it vouches for.
 *
 * NOBODY HAD ASKED THE SAME QUESTION OF THE OTHER NINETY-THREE. This does, and the answer is that
 * the known directory is one of **four**, the other three having never been identified — and that
 * the much larger population is directories with **no machine-readable record at all**.
 *
 * TWO MEASUREMENT TRAPS, BOTH OF WHICH GAVE A WRONG ANSWER BEFORE THEY WERE FIXED:
 *
 *   THE RECORD'S SHAPE IS NOT ONE SHAPE. A first pass keyed on `surfaces`/`cells`/`perCell` called
 *   four directories under-recording that are complete: `pkg-b`, `pkg-j-confirm-dialog` and
 *   `pkg-l-customer-timeline` write a bare top-level LIST, and `web-settings-tabs-2026-11-09`
 *   writes `perTab`. That is CLAUDE.md's rule about censuses applied to record formats — a list of
 *   known spellings is short by the one nobody thought of — so the reader below accepts a top-level
 *   list OR any of the known keys, and a shape it cannot read is reported as `unreadable` rather
 *   than counted as zero.
 *
 *   THE CAPTURE NAMING IS NOT ONE SCHEME EITHER. `<surface>__<combo>.png` is the current one;
 *   `ds-gallery` and the older waves use `<surface>_<lang>_<dir>_<theme>.png`. Splitting on the
 *   wrong separator makes every capture its own surface and inflates the denominator, so a complete
 *   directory reads as under-recording. Both schemes are handled and a name matching neither counts
 *   as one surface rather than being dropped.
 *
 * It only reads. Run from the repository root:
 *   php tests/Support/bin/census-evidence-record-completeness.php [--json] [--root <dir>]
 *
 * `--root` EXISTS BECAUSE THE DENOMINATOR WAS A SCOPE DECISION NOBODY HAD STATED.
 *
 * This file was written for `phase-2.5/evidence` and hard-coded it, so the figure it produces --
 * "N directories hold captures, 9 satisfy the requirement" -- is about ONE phase's evidence tree.
 * `P2.5-G-03` is a requirement about evidence directories, not about Phase 2.5's, and the rest of
 * the repository was never asked the question. Measured 2026-12-01, outside `phase-2.5/evidence`:
 *
 *     phase-2   9 directories hold captures, 8 of them hold no JSON at all
 *     phase-3  10                            1
 *     phase-4   1                            1
 *     phase-5   3                            2
 *     phase-6   5                            5
 *     -------  28 directories hold captures, 18 of them hold no JSON at all
 *
 * So the real population is 28 larger than the published one. The default is UNCHANGED, because
 * `EvidenceDirectoriesRecordWhatTheyVouchForTest` declares Phase 2.5's historical directories by
 * name and asserts the set in both directions; widening the default would redefine that test's
 * subject silently, which is the opposite of what a ratchet is for. Point it at another tree
 * deliberately instead.
 */

$root = dirname(__DIR__, 3) . '/docs/development/phase-2.5/evidence';

$rootArg = array_search('--root', $argv, true);

if ($rootArg !== false) {
    if (! isset($argv[$rootArg + 1])) {
        fwrite(STDERR, "--root needs a directory.\n");
        exit(2);
    }

    $given = $argv[$rootArg + 1];
    $root = str_starts_with($given, '/') ? $given : dirname(__DIR__, 3) . '/' . $given;
}

if (! is_dir($root)) {
    fwrite(STDERR, "PREMISE FAILED: {$root} is not a directory.\n");
    exit(2);
}

/** Every PNG's surface prefix, under either naming scheme. */
$surfacesOf = function (string $dir): array {
    $prefixes = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (! $f->isFile() || strtolower($f->getExtension()) !== 'png') {
            continue;
        }
        $base = $f->getBasename('.png');
        foreach (['__', '_en_', '_ar_'] as $sep) {
            if (str_contains($base, $sep)) {
                $prefixes[explode($sep, $base)[0]] = true;
                continue 2;
            }
        }
        $prefixes[$base] = true;
    }

    return array_keys($prefixes);
};

/** How many entries the directory's record holds, under any shape this repository writes. */
$recordedIn = function (string $dir) {
    /*
     * A DIRECTORY'S RECORD IS CHOSEN DETERMINISTICALLY — shallowest path first, ties broken
     * lexicographically — NOT by whichever `measurements.json` an unordered recursion reaches first.
     *
     * `frag-unfiltered-2026-12-01` holds its own top-level record (27 surfaces, complete) AND a
     * nested `before/measurements.json` snapshot (26). `RecursiveDirectoryIterator` yields entries
     * in filesystem order, so a `break` on the first match read 27 on one machine and 26 on
     * another, classifying the SAME committed directory as complete locally and under-recording in
     * CI (`P2.5-G-03`, 2026-12-07). Four more dirs carry `before/`+`after/` records with no
     * top-level one, so the hazard was latent across five directories, not one. The shallowest
     * record is the directory's OWN; a nested before/after snapshot is not its record.
     */
    $candidates = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isFile() && $f->getFilename() === 'measurements.json') {
            $candidates[] = $f->getPathname();
        }
    }
    if (! $candidates) {
        return null;
    }
    usort($candidates, function (string $a, string $b) use ($dir): int {
        $depthA = substr_count(substr($a, strlen($dir)), '/');
        $depthB = substr_count(substr($b, strlen($dir)), '/');

        return $depthA <=> $depthB ?: strcmp($a, $b);
    });
    $found = $candidates[0];

    $decoded = json_decode((string) file_get_contents($found), true);
    if (is_array($decoded) && array_is_list($decoded)) {
        return count($decoded);
    }
    if (is_array($decoded)) {
        foreach (['surfaces', 'cells', 'perCell', 'perTab', 'perSurface', 'results'] as $key) {
            if (isset($decoded[$key]) && is_array($decoded[$key])) {
                return count($decoded[$key]);
            }
        }
    }

    return 'unreadable';
};

$complete = $under = $noRecord = $unreadable = [];

foreach (glob($root . '/*') ?: [] as $dir) {
    if (! is_dir($dir)) {
        continue;
    }
    $surfaces = $surfacesOf($dir);
    if (! $surfaces) {
        continue;   /* a directory of notes, not captures */
    }

    $name = basename($dir);
    $recorded = $recordedIn($dir);

    if ($recorded === null) {
        $noRecord[$name] = count($surfaces);
    } elseif ($recorded === 'unreadable') {
        $unreadable[$name] = count($surfaces);
    } elseif ($recorded < count($surfaces)) {
        $under[$name] = [count($surfaces), $recorded];
    } else {
        $complete[$name] = [count($surfaces), $recorded];
    }
}

$total = count($complete) + count($under) + count($noRecord) + count($unreadable);

if (in_array('--json', $argv, true)) {
    echo json_encode([
        'total' => $total,
        'complete' => $complete,
        'under' => $under,
        'noRecord' => $noRecord,
        'unreadable' => $unreadable,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
}

echo "EVIDENCE DIRECTORIES HOLDING CAPTURES: {$total}\n\n";
echo '  record covers every surface .......... ' . count($complete) . "\n";
echo '  record UNDER-RECORDS ................. ' . count($under) . "\n";
echo '  NO machine-readable record at all .... ' . count($noRecord) . "\n";
echo '  record present but unreadable ........ ' . count($unreadable) . "\n\n";

echo "UNDER-RECORDING -- vouches for more surfaces than its own record holds:\n";
foreach ($under as $name => [$surfaces, $recorded]) {
    printf("  %-40s vouches for %3d, records %3d\n", $name, $surfaces, $recorded);
}

echo "\nCOMPLETE:\n";
foreach ($complete as $name => [$surfaces, $recorded]) {
    printf("  %-40s %3d surfaces, %3d recorded\n", $name, $surfaces, $recorded);
}

echo "\nNO RECORD (" . count($noRecord) . "), surface count each:\n";
foreach ($noRecord as $name => $surfaces) {
    printf("  %-40s %3d\n", $name, $surfaces);
}

if ($unreadable) {
    echo "\nUNREADABLE RECORD -- a shape this census cannot read, which is a finding about the\n";
    echo "census and not about the directory; add the shape rather than counting it as zero:\n";
    foreach ($unreadable as $name => $surfaces) {
        printf("  %-40s %3d surfaces\n", $name, $surfaces);
    }
}

exit(0);
