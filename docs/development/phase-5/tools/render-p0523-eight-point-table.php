<?php

/**
 * `P05-23` — THE PER-SLICE EIGHT-POINT RECORD, DERIVED NOT TYPED, AND HONEST ABOUT ITS OWN REACH.
 *
 * WHAT `P05-23` ASKS FOR. The plan's §4 states an eight-point verification standard "per slice":
 * (1) a demonstrated failing case; (2) a positive control; (3) a negative regression;
 * (4) falsification — revert the fix, confirm the test reddens; (5) independent review for
 * anything touching money, authorization or tenancy; (6) real MySQL where SQLite's type affinity or
 * writer serialisation could hide the defect; (7) the full applicable gates on the final committed
 * tree; (8) honest documentation, including every caveat the metric carries. The row's own next
 * action asks for a per-slice table "written from what each slice's tests and mutation runs
 * actually show rather than from memory".
 *
 * WHY THIS IS A GENERATOR AND NOT A HAND-WRITTEN TABLE. Sixteen slices times eight points is 128
 * hand-written cells, which by this project's own rule is 128 figures nobody checks — the same
 * reasoning `docs/development/phase-4/tools/render-findings-dispositions.php` records for its 94
 * rows, and the same mistake this register has already made twice with duplicated counts.
 *
 * WHAT THIS SCRIPT KNOWS, stated so nobody reads more into a cell than it carries. It knows TWO
 * things, both checkable: which identifiers each slice's own plan section NAMES, and where in the
 * tree those identifiers appear. It does not know whether a slice is finished, whether a failing
 * case was demonstrated before the fix, or whether a review was adversarial. A test naming a class
 * proves somebody drove it; it does not prove the eight points were met. The value is the INVERSE,
 * as in Phase 04: a slice whose plan section names NOTHING has nothing to map, and that set is
 * visible here instead of reading as a blank.
 *
 * AND THE SHAPE OF THE TABLE IS ITSELF THE FINDING. Six of the eight points are not per-slice
 * measurable in this container at all, so a 16x8 grid would be FOUR columns of identical text
 * pretending to be per-slice measurement:
 *
 *   (5) independent review  -- a RECORD of who looked, not a property of the tree. Not executable.
 *   (6) real MySQL          -- BLOCKED BY THE ENVIRONMENT, measured: see the preamble it emits.
 *   (7) the full gates      -- BLOCKED BY THE TREE, measured: see the preamble it emits.
 *   (8) honest documentation -- a judgement about wording. Not executable.
 *
 * So points 1-4 are tabulated per slice and 5-8 are stated once, with their blocking reason. A
 * reader who wants a 16x8 grid is being told why there isn't one.
 *
 * usage: php render-p0523-eight-point-table.php [--check]
 */

$root = dirname(__DIR__, 4);
$plan = $root.'/docs/development/phase-5/PHASE-05-EXECUTION-PLAN.md';
$out = $root.'/docs/development/phase-5/PHASE-05-P05-23-EIGHT-POINT-RECORD.md';

if (! is_file($plan)) {
    fwrite(STDERR, "The execution plan is not at {$plan}\n");
    exit(2);
}

/* ---------------------------------------------------------------------------------------------
 * 1. THE SLICES, from the plan's own headings. Keyed on the heading and not on a hand-kept list,
 *    so a slice added to the plan appears here rather than being silently absent.
 * ------------------------------------------------------------------------------------------- */
$planText = file_get_contents($plan);

preg_match_all('/^### (P5-\d+) — (.*)$/m', $planText, $headings, PREG_SET_ORDER);

$slices = [];
$offsets = [];

foreach ($headings as $h) {
    $offsets[$h[1]] = strpos($planText, $h[0]);
    $slices[$h[1]] = ['title' => trim($h[2])];
}

$positions = $offsets;
asort($positions);
$ordered = array_keys($positions);

foreach ($ordered as $i => $id) {
    $from = $positions[$id];
    $to = isset($ordered[$i + 1]) ? $positions[$ordered[$i + 1]] : strlen($planText);
    $slices[$id]['body'] = substr($planText, $from, $to - $from);
}

/* ---------------------------------------------------------------------------------------------
 * 2. AN INDEX OF FIRST-PARTY CLASS BASENAMES UNDER `app/`, so that "an identifier the slice names"
 *    can be narrowed to one this repository actually declares. Without that narrowing a slice
 *    naming `Order` would map to several hundred files and the mapping would mean nothing.
 * ------------------------------------------------------------------------------------------- */
$appClasses = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/app'));

foreach ($it as $file) {
    if (! $file->isFile() || $file->getExtension() !== 'php') {
        continue;
    }

    /*
     * `app/Models/` IS EXCLUDED, AND THE FIRST FORM OF THIS SCRIPT PROVES WHY IT HAD TO BE.
     * Including it mapped 372 test files to `P5-9` and 168 to `P5-7`, because those sections name
     * `Order`, `Customer` and `Store` -- the shared nouns of the whole application. A cell reading
     * "372" looks like coverage and is noise, which is the census failure mode CLAUDE.md records
     * four times: keyed on SPELLING rather than on the thing. A model name discriminates nothing.
     */
    if (str_starts_with($file->getPathname(), $root.'/app/Models/')) {
        continue;
    }

    $appClasses[$file->getBasename('.php')] = true;
}

/* ---------------------------------------------------------------------------------------------
 * 3. THE TEST FILES AND MUTATION HARNESSES, read once.
 * ------------------------------------------------------------------------------------------- */
$testFiles = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/tests'));

foreach ($it as $file) {
    if ($file->isFile() && str_ends_with($file->getFilename(), 'Test.php')) {
        $rel = substr($file->getPathname(), strlen($root) + 1);
        $testFiles[$rel] = file_get_contents($file->getPathname());
    }
}

$harnesses = [];

foreach (glob($root.'/tests/Support/bin/mutate-*.py') as $path) {
    $harnesses[substr($path, strlen($root) + 1)] = file_get_contents($path);
}

/* ---------------------------------------------------------------------------------------------
 * 4. THE MAPPING. Two rules, both narrow on purpose:
 *      - a `*Test` class the slice NAMES, matched to the file that declares it;
 *      - a first-party `app/` class the slice NAMES, matched to the test files and the mutation
 *        harnesses whose text contains it.
 *    A slice that names neither gets no artefacts, and says so.
 * ------------------------------------------------------------------------------------------- */
$rawNamed = [];

foreach ($slices as $id => $slice) {
    preg_match_all('/\b(\w+Test)\b/', $slice['body'], $m);
    $rawNamed[$id]['tests'] = array_values(array_unique($m[1]));

    preg_match_all('/`([A-Za-z_][A-Za-z0-9_]*)(?:::|`|\()/', $slice['body'], $m2);
    $rawNamed[$id]['app'] = array_values(array_unique(array_filter(
        $m2[1],
        fn (string $name): bool => isset($appClasses[$name]) && ! str_ends_with($name, 'Test')
    )));
}

/*
 * ONLY A DISCRIMINATING IDENTIFIER MAPS, which is the second narrowing the first form needed. An
 * `app/` class named by SEVERAL slice sections tells a reader nothing about which slice an artefact
 * belongs to, so it is dropped from the mapping and reported separately. The rule is mechanical and
 * needs no judgement: named by exactly one of the sixteen sections.
 */
$timesNamed = [];

foreach ($rawNamed as $id => $named) {
    foreach ($named['app'] as $name) {
        $timesNamed[$name] = ($timesNamed[$name] ?? 0) + 1;
    }
}

foreach ($slices as $id => $slice) {
    $namedTests = $rawNamed[$id]['tests'];
    $shared = array_values(array_filter($rawNamed[$id]['app'], fn (string $n): bool => $timesNamed[$n] > 1));
    $namedApp = array_values(array_filter($rawNamed[$id]['app'], fn (string $n): bool => $timesNamed[$n] === 1));

    sort($namedTests);
    sort($namedApp);
    sort($shared);

    /*
     * PER IDENTIFIER, NOT PER FILE, AND THE EARLIER FORMS SHOW WHY. Counting mapped test FILES gave
     * `P5-7` 157 and `P5-13` 150 even after models were excluded and shared names dropped, because
     * one widely-used support class pulls in every test that touches the metric layer. A cell
     * reading 157 looks like coverage and measures popularity -- the census failure mode CLAUDE.md
     * records four times, keyed on spelling rather than on the thing. The checkable question is the
     * narrow one: for each identifier the slice's own section names, is there at least one test that
     * names it, and at least one mutation harness? Those numbers are small, bounded by what the plan
     * named, and an UNCOVERED identifier is an actionable finding rather than noise.
     */
    $subjects = array_merge($namedTests, $namedApp);

    $withTest = [];
    $withoutTest = [];
    $withHarness = [];
    $withoutHarness = [];

    foreach ($subjects as $name) {
        $pattern = '/\b'.preg_quote($name, '/').'\b/';

        $testHit = null;

        foreach ($testFiles as $rel => $source) {
            if (basename($rel, '.php') === $name || preg_match($pattern, $source) === 1) {
                $testHit = $rel;
                break;
            }
        }

        /*
         * EVERY MATCHING HARNESS, NOT THE FIRST ONE `glob()` RETURNS.
         *
         * This loop used to `break` on the first hit, so a subject with two mutation rosters was
         * reported as having one -- and WHICH one depended on alphabetical order. Measured
         * 2026-12-03: adding `mutate-audit-reader-store-scope.py` silently replaced
         * `mutate-j334-refund-record-protection.py` in `P5-16`'s list, because the new name sorts
         * first. Nothing was wrong with the table's own cell (it means "there is an artefact to
         * run", which stayed true) but the list below it reads as the artefacts and had quietly
         * lost one. That is this project's recorded census failure -- reporting one site where
         * there are several -- arriving in a generator written to avoid hand-typed figures.
         */
        $harnessHits = [];

        foreach ($harnesses as $rel => $source) {
            if (preg_match($pattern, $source) === 1) {
                $harnessHits[] = $rel;
            }
        }

        sort($harnessHits);

        $harnessHit = $harnessHits === [] ? null : $harnessHits;

        if ($testHit === null) {
            $withoutTest[] = $name;
        } else {
            $withTest[$name] = $testHit;
        }

        if ($harnessHit === null) {
            $withoutHarness[] = $name;
        } else {
            $withHarness[$name] = $harnessHit;
        }
    }

    $slices[$id]['namedTests'] = $namedTests;
    $slices[$id]['namedApp'] = $namedApp;
    $slices[$id]['shared'] = $shared;
    $slices[$id]['subjects'] = $subjects;
    $slices[$id]['withTest'] = $withTest;
    $slices[$id]['withoutTest'] = $withoutTest;
    $slices[$id]['withHarness'] = $withHarness;
    $slices[$id]['withoutHarness'] = $withoutHarness;
}

/* ---------------------------------------------------------------------------------------------
 * 5. THE DOCUMENT.
 * ------------------------------------------------------------------------------------------- */
$lines = [];
$lines[] = '# `P05-23` — the per-slice eight-point record';
$lines[] = '';
$lines[] = '**GENERATED. Do not edit.** `php docs/development/phase-5/tools/render-p0523-eight-point-table.php`';
$lines[] = 'rebuilds it, and `Tests\Unit\Governance\P0523EightPointRecordIsGeneratedTest` fails when the';
$lines[] = 'committed file is not this script\'s output. Every figure below is derived from where an';
$lines[] = 'identifier is named, never typed.';
$lines[] = '';
$lines[] = '## What a cell means, and what it does not';
$lines[] = '';
$lines[] = 'This record knows **where each slice\'s own identifiers appear**. That is checkable and it is';
$lines[] = 'not a verdict: a test naming a class proves somebody drove it, not that the eight points were';
$lines[] = 'met. Read a populated cell as *"there is an artefact to run"*, and an empty one as *"the plan\'s';
$lines[] = 'own section names nothing this script could map"* — which is a finding, not a pass.';
$lines[] = '';
$lines[] = '| cell | means |';
$lines[] = '|---|---|';
$lines[] = '| `ARTEFACT` | an executable artefact maps to this slice, and is listed below the table |';
$lines[] = '| `NONE MAPPED` | no artefact maps, by the two narrow rules in the script\'s docblock |';
$lines[] = '| `NOTHING NAMED` | the slice\'s plan section names no `*Test` and no first-party `app/` class, so there was nothing to map from |';
$lines[] = '| `BLOCKED: env` | cannot be executed in this container — reason stated once, measured |';
$lines[] = '| `BLOCKED: tree` | cannot be executed on this branch head — reason stated once, measured |';
$lines[] = '| `RECORD` | not a property of the tree; a documentary fact about who looked or how it was worded |';
$lines[] = '';
$lines[] = '## Points 5 to 8 are stated ONCE, and that is the shape of the finding';
$lines[] = '';
$lines[] = 'A 16x8 grid would carry FOUR columns of identical text and read as per-slice measurement. It';
$lines[] = 'would not be one. These four points are the same for every slice, for four different reasons:';
$lines[] = '';
$lines[] = '- **(5) independent review — `RECORD`.** Whether a reviewer with no stake looked at a slice is a';
$lines[] = '  fact about people, not about the tree, and this script cannot establish it. Reviews are';
$lines[] = '  recorded in the slices\' own `Next action` bullets in';
$lines[] = '  `docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`, and at least one of those bullets';
$lines[] = '  records a reviewer whose acceptance *"rests on a green run reported to it"* because its role';
$lines[] = '  has no shell — so even a recorded review is not an independent execution.';
$lines[] = '- **(6) real MySQL — `BLOCKED: env`.** Measured in this container, not inherited: no `mysqld`,';
$lines[] = '  `mariadbd` or `mysql` binary on `PATH`, no `/var/lib/mysql`, `service mariadb status` answers';
$lines[] = '  *unrecognized service*, and `verify-sec13-migration-on-mysql.php` answers *"Could not reach';
$lines[] = '  MySQL: SQLSTATE[HY000] [2002] Connection refused"*. So **none** of the harnesses on';
$lines[] = '  `run-mysql-verifications.sh` can run here. `CLAUDE.md` §3 still describes a real MySQL as';
$lines[] = '  available; that premise is false in this container and is the reason this point is not a';
$lines[] = '  blank.';
$lines[] = '- **(7) the full applicable gates on the final committed tree — `BLOCKED: tree`.** Not an';
$lines[] = '  environment limit. The blocking Unit suite is RED on this branch head on three inherited';
$lines[] = '  governance **counter** rows (`GapRegisterConsistencyTest`,';
$lines[] = '  `MasterPlanTraceabilityCountsTest`, `Phase04FindingDispositionsAreGeneratedTest`), and';
$lines[] = '  `CLAUDE.md` §3 records that the Feature suite is *skipped entirely if Unit is red*. So the';
$lines[] = '  full gate cannot be discharged from this lane at all, whatever any slice\'s own tests do. The';
$lines[] = '  three are fixed on another lane\'s branch; this lane must not re-point counters.';
$lines[] = '- **(8) honest documentation, including every caveat the metric carries — `RECORD`.** A';
$lines[] = '  judgement about wording. The nearest executable proxy is each slice\'s own disclosure tests,';
$lines[] = '  which are already counted under points 1-3, and counting them twice would overstate the';
$lines[] = '  record.';
$lines[] = '';
$lines[] = '## Points 1 to 4, per slice';
$lines[] = '';
$lines[] = 'Points 1, 2 and 3 — a demonstrated failing case, a positive control, a negative regression —';
$lines[] = 'all rest on the slice\'s test bodies, so they share one column: whether there is a test artefact';
$lines[] = 'to run. **That column does not say a failing case was demonstrated before the fix**, which is';
$lines[] = 'historical and lives in the commit messages. Point 4 — falsification — is the one point with';
$lines[] = 'a directly re-executable artefact, which is why it gets its own column.';
$lines[] = '';
$lines[] = '| slice | title | subjects the plan names | (1)(2)(3) a test names it | (4) a harness names it |';
$lines[] = '|---|---|---|---|---|';

foreach ($ordered as $id) {
    $s = $slices[$id];
    $n = count($s['subjects']);

    if ($n === 0) {
        $lines[] = sprintf('| `%s` | %s | **none** | `NOTHING NAMED` | `NOTHING NAMED` |', $id, $s['title']);
        continue;
    }

    $t = count($s['withTest']);
    $h = count($s['withHarness']);

    $lines[] = sprintf(
        '| `%s` | %s | %d | %s | %s |',
        $id,
        $s['title'],
        $n,
        $t === 0 ? '`NONE MAPPED` (0/'.$n.')' : sprintf('`ARTEFACT` (%d/%d)', $t, $n),
        $h === 0 ? '`NONE MAPPED` (0/'.$n.')' : sprintf('`ARTEFACT` (%d/%d)', $h, $n)
    );
}

$lines[] = '';
$lines[] = 'The two figures are **identifiers covered out of identifiers named**, never files. A file count';
$lines[] = 'measures how popular a support class is: the first form of this script gave one slice 157 and';
$lines[] = 'another 150 that way, and both were counting the whole metric layer\'s tests.';
$lines[] = '';
$lines[] = '## What point 4 has no artefact for, which is the actionable half';
$lines[] = '';
$lines[] = 'An identifier its own slice names, with no mutation harness anywhere naming it. This is a';
$lines[] = 'measured absence over a stated search — `tests/Support/bin/mutate-*.py` — and not a verdict';
$lines[] = 'that falsification was skipped: a slice may have been falsified by hand and recorded only in its';
$lines[] = 'commit message, which is exactly the evidence `P05-23` says is not re-runnable.';
$lines[] = '';

$anyGap = false;

foreach ($ordered as $id) {
    $s = $slices[$id];

    if ($s['withoutHarness'] === []) {
        continue;
    }

    $anyGap = true;
    $lines[] = sprintf('- **`%s`** — %s', $id, implode(', ', array_map(fn ($n) => '`'.$n.'`', $s['withoutHarness'])));
}

if (! $anyGap) {
    $lines[] = '- none: every named identifier has a harness.';
}

$lines[] = '';
$lines[] = '## What points 1 to 3 have no test for';
$lines[] = '';
$lines[] = 'The same measured absence over `tests/**/*Test.php`. An identifier here is one the plan names';
$lines[] = 'for a slice and that no test file mentions at all.';
$lines[] = '';

$anyGap = false;

foreach ($ordered as $id) {
    $s = $slices[$id];

    if ($s['withoutTest'] === []) {
        continue;
    }

    $anyGap = true;
    $lines[] = sprintf('- **`%s`** — %s', $id, implode(', ', array_map(fn ($n) => '`'.$n.'`', $s['withoutTest'])));
}

if (! $anyGap) {
    $lines[] = '- none: every named identifier is mentioned by at least one test.';
}

$lines[] = '';
$lines[] = '## The falsification artefacts, by slice';
$lines[] = '';
$lines[] = 'Listed with the identifier that mapped each one, so a reader can check the mapping rather than';
$lines[] = 'trust it. EVERY matching harness is listed, not one per identifier: the selection used to stop at';
$lines[] = 'the first `glob()` hit, which made the list depend on alphabetical order and silently dropped a';
$lines[] = 'roster when a second one matching the same identifier arrived. The TEST column is still one';
$lines[] = 'representative per identifier by design -- a class name can appear in hundreds of test files, and';
$lines[] = 'the cell asks whether there is something to run, not for a bibliography.';
$lines[] = '';

foreach ($ordered as $id) {
    $s = $slices[$id];

    if ($s['withHarness'] === []) {
        continue;
    }

    $lines[] = sprintf('- **`%s`** — %s', $id, $s['title']);

    foreach ($s['withHarness'] as $name => $rels) {
        foreach ((array) $rels as $rel) {
            $lines[] = sprintf('  - `%s` (mapped by `%s`)', $rel, $name);
        }
    }
}
$lines[] = '';
$lines[] = '## The slices with nothing to map, which is the point of generating this';
$lines[] = '';

$nothing = array_values(array_filter(
    $ordered,
    fn (string $id): bool => count($slices[$id]['namedTests']) + count($slices[$id]['namedApp']) === 0
));

if ($nothing === []) {
    $lines[] = 'Every slice section names at least one identifier this script could map.';
} else {
    $lines[] = 'These slice sections name no `*Test` and no first-party `app/` class, so the plan itself';
    $lines[] = 'offers nothing to map an eight-point record onto. That is the gap `P05-23` is about, and it';
    $lines[] = 'is the one thing a hand-written table would have hidden by filling the row in from memory:';
    $lines[] = '';

    foreach ($nothing as $id) {
        $lines[] = sprintf('- `%s` — %s', $id, $slices[$id]['title']);
    }
}

$lines[] = '';

$document = implode("\n", $lines);

if (in_array('--check', $argv, true)) {
    $committed = is_file($out) ? file_get_contents($out) : '';

    if ($committed === $document) {
        echo "up to date\n";
        exit(0);
    }

    fwrite(STDERR, "The committed record is not this script's output. Regenerate it.\n");
    exit(1);
}

file_put_contents($out, $document);

printf("wrote %s (%d slices, %d with nothing to map)\n", $out, count($slices), count($nothing));
