#!/usr/bin/env php
<?php

/**
 * GAP-1400 — WHICH BARE TEST-CLASS CITATIONS NAME A CLASS THAT DOES NOT EXIST.
 * =================================================================================================
 *
 * An INSTRUMENT, not a gate: it always exits 0 and prints what it measured. It is here because the
 * `#137` register carried "the count is deliberately not stated" for this finding, and an unstated
 * count is a count nobody can check.
 *
 * WHAT IT MEASURES, AND WHAT IT DELIBERATELY DOES NOT
 * -------------------------------------------------------------------------------------------------
 * The BARE shape: a name ending in `Test` that is NOT followed by `::`. The `<Class>::<test_name>`
 * shape is `CitedTestMethodsExistTest`'s, and that gate already treats a class nothing declares as a
 * finding, so counting it here would double-count it and the two figures would drift apart.
 *
 * It does not check that the cited test is the RIGHT test for the sentence. No census can.
 *
 * THE SAFE SET IS THE RESOLVABLE ONE — the inversion CLAUDE.md §3 requires
 * -------------------------------------------------------------------------------------------------
 * A name that resolves to a declared class is safe; anything else is a phantom BY DEFAULT. The
 * alternative — a list of suspicious spellings — is always short by the one nobody thought of.
 *
 * AND THE SECOND AXIS IS RECOGNITION, WHICH IS WHERE THIS SCRIPT'S OWN FIRST DRAFT WAS WRONG
 * -------------------------------------------------------------------------------------------------
 * Citations wrap. A long class name is broken across two docblock lines, and a per-line regex sees
 * the truncation and reports a phantom. So each comment is normalised twice: continuation lines
 * joined with a SPACE, and joined with NOTHING.
 *
 * **The two normalisations are NOT interchangeable, and the asymmetry is the whole lesson.** The
 * first draft generated candidates from both — and joining with nothing welds the preceding English
 * word onto the identifier. It reported `andAdminApiWithinTenantPermissionTest`,
 * `byEnforcedModelIsolationTest`, `brokeGatewayReturnTrustBoundaryTest` and eighteen more of that
 * shape: **46 phantoms in `app/` where there are 25.** Measured, both before and after.
 *
 * So: candidates are GENERATED from the space-joined text only. The glue-joined text is consulted
 * solely to RESCUE a name that wrapped. **An aggressive normalisation may only ever exonerate** —
 * never accuse. That rule is what makes "wrong in both directions" a thing the instrument cannot do.
 *
 * Two classes of hit are NOT defects and are reported separately rather than netted off, because
 * netting them would hide them:
 *   - a camelCase identifier that merely ends in "Test" and names no class. The live example is
 *     the Ozow response field that sits between `CurrencyCode` and `StatusMessage` in that
 *     provider's documented hash order, named in `config/payments.php`. **Its literal name is
 *     deliberately not written here**: this paragraph is a comment inside the corpus this script
 *     reads, so spelling the token would make the instrument report itself -- which the first
 *     version of this docblock did. That is CLAUDE.md section 3's "a census that reads comments can
 *     be satisfied, or broken, by prose about the thing it measures", arriving in the census
 *     written to answer it. The sibling gate solves the same problem the same way, by writing a
 *     class and its method apart so the two never form a citation;
 *   - a sentence whose POINT is that the named test does not exist. Six of those exist on purpose,
 *     and "fixing" one would delete a disclosure.
 *
 *   php tests/Support/bin/census-cited-test-classes.php            # human-readable
 *   php tests/Support/bin/census-cited-test-classes.php --json     # machine-readable
 */

$root = dirname(__DIR__, 3);

/** The same roots whose comments carry citations, and the same recursive `docs/` read. */
const CODE_DIRS = ['app', 'tests', 'routes', 'database', 'config'];
const DOC_DIR = 'docs';

/** Where a class may be declared. A test class can live under `tests/`; fixtures under the others. */
const DECLARATION_DIRS = ['app', 'tests', 'database'];

$declared = [];
foreach (DECLARATION_DIRS as $dir) {
    $path = $root . '/' . $dir;
    if (! is_dir($path)) {
        continue;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path)) as $file) {
        if ($file->isFile() && substr($file->getFilename(), -4) === '.php') {
            $declared[substr($file->getFilename(), 0, -4)] = true;
        }
    }
}

$cites = [];
$filesRead = 0;
$docsRead = 0;

$harvest = static function (string $text, string $where) use (&$cites, $declared): void {
    $clean = array_map(
        static fn (string $line): string => (string) preg_replace('{^\s*(/\*+|\*+/?|//|#|>)\s?}', '', $line),
        preg_split('/\R/', $text) ?: []
    );

    $spaced = implode(' ', $clean);
    $glued = implode('', $clean);

    /* GENERATE from the conservative text only. See the asymmetry note above. */
    if (! preg_match_all('/(?<![\\\\\w$>-])(?:[A-Z][A-Za-z0-9_]*\\\\)*([A-Z][A-Za-z0-9_]*Test)(?!::)\b/', $spaced, $hits)) {
        return;
    }

    foreach ($hits[1] as $name) {
        if (isset($declared[$name])) {
            $cites[$name]['ok'][$where] = true;
            continue;
        }

        /* RESCUE only: did a real name wrap across two lines to look like this one? */
        foreach (array_keys($declared) as $real) {
            if (str_contains($real, $name) && str_contains($glued, $real)) {
                $cites[$name]['ok'][$where] = true;
                continue 2;
            }
        }

        $cites[$name]['phantom'][$where] = true;
    }
};

foreach (CODE_DIRS as $dir) {
    $path = $root . '/' . $dir;
    if (! is_dir($path)) {
        continue;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path)) as $file) {
        if (! $file->isFile() || substr($file->getFilename(), -4) !== '.php') {
            continue;
        }
        $filesRead++;
        foreach (token_get_all((string) file_get_contents($file->getPathname())) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                $harvest($token[1], str_replace($root . '/', '', $file->getPathname()));
            }
        }
    }
}

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . DOC_DIR)) as $file) {
    if (! $file->isFile() || substr($file->getFilename(), -3) !== '.md') {
        continue;
    }
    $filesRead++;
    $docsRead++;
    $harvest((string) file_get_contents($file->getPathname()), str_replace($root . '/', '', $file->getPathname()));
}

$phantoms = [];
foreach ($cites as $name => $buckets) {
    if (! isset($buckets['ok'])) {
        $phantoms[$name] = array_keys($buckets['phantom']);
    }
}
ksort($phantoms);

$codeSites = 0;
$docSites = 0;
foreach ($phantoms as $paths) {
    foreach ($paths as $path) {
        str_starts_with($path, DOC_DIR . '/') ? $docSites++ : $codeSites++;
    }
}

if (in_array('--json', $argv, true)) {
    echo json_encode([
        'files_read' => $filesRead,
        'markdown_read' => $docsRead,
        'declared_classes' => count($declared),
        'distinct_names_cited' => count($cites),
        'phantom_names' => count($phantoms),
        'phantom_sites_code' => $codeSites,
        'phantom_sites_docs' => $docSites,
        'phantoms' => $phantoms,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
    exit(0);
}

printf("corpus read            : %d files (%d markdown under %s/)\n", $filesRead, $docsRead, DOC_DIR);
printf("declared classes known : %d\n", count($declared));
printf("distinct bare names    : %d\n", count($cites));
printf("phantom names          : %d  (%d sites in code, %d in %s/)\n\n", count($phantoms), $codeSites, $docSites, DOC_DIR);

foreach ($phantoms as $name => $paths) {
    $code = array_values(array_filter($paths, static fn (string $p): bool => ! str_starts_with($p, DOC_DIR . '/')));
    if ($code === []) {
        continue;
    }
    printf("  %s\n", $name);
    foreach ($code as $path) {
        printf("      %s\n", $path);
    }
}

exit(0);
