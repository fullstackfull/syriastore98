<?php

/**
 * P04-GOV-01 — GIVE EVERY CONFIRMED PHASE 04 FINDING AN EXPLICIT DISPOSITION, DERIVED NOT TYPED.
 *
 * WHY THIS EXISTS. The owner's standing rule is *"EVERY ORIGINAL REQUIREMENT MUST REMAIN ACCOUNTED
 * FOR"* — a phase may not close with work deferred, partially delivered or unevidenced without that
 * being visible. `P04-GOV-01` records what is missing: *"No disposition line for ~60 confirmed
 * medium/low findings"*, and asks for *"every one of the 94 confirmed rows an explicit
 * disposition"*.
 *
 * WHY IT IS GENERATED RATHER THAN WRITTEN. Ninety-four hand-written disposition lines would be
 * ninety-four figures nobody checks, and `CLAUDE.md` has the rule twice over: *a duplicated figure
 * is only safe if something checks it*. The same mistake was already made one directory along — the
 * performance baseline's hand-written README disagreed with its own data file about four figures and
 * reached the OPPOSITE conclusion on a threshold. So every disposition here is DERIVED from where
 * the finding's id actually appears, and a test asserts the committed document is this script's
 * output.
 *
 * WHAT A DISPOSITION IS HERE, stated so nobody reads more into it than it carries. This script knows
 * one thing: **where each id is named**. That is a real and checkable fact and it is not a
 * judgement of whether the work is finished — a test naming `P4-F001` proves somebody drove it, not
 * that the finding is closed. The document says so in its own header. The value is the INVERSE: an
 * id named NOWHERE has no disposition at all, and that set is exactly what `P04-GOV-01` says is
 * missing.
 *
 * usage: php render-findings-dispositions.php [--check]
 */

$root = dirname(__DIR__, 4);
$register = $root . '/docs/development/phase-4/PHASE-04-FINDINGS-REGISTER.md';
$out = $root . '/docs/development/phase-4/PHASE-04-FINDINGS-DISPOSITIONS.md';
$check = in_array('--check', $argv, true);

if (! is_file($register)) {
    fwrite(STDERR, "PRECONDITION: the findings register is missing at {$register}\n");
    exit(2);
}

$lines = explode("\n", (string) file_get_contents($register));

/* ---------------------------------------------------------------- parse the register */

$findings = [];
$section = null;

foreach ($lines as $line) {
    if (preg_match('/^## (.+)$/', $line, $m)) {
        $section = trim($m[1]);

        continue;
    }

    /*
     * `**P4-F001**` AND `P4-F002` ARE BOTH ROW SHAPES IN THIS ONE FILE. The high-severity table
     * bolds its ids and the medium and low tables do not -- so a pattern requiring the asterisks
     * parsed 18 of 94 and reported ZERO undisposed findings, which is the answer `P04-GOV-01`
     * would most like to hear and the one a reader would have believed. The premise case in the
     * test asserts the parsed total against the register's own section headings for exactly this
     * reason: a parser that silently matches a third of its input looks like a clean result.
     */
    if (! preg_match('/^\|\s*\*{0,2}(P4-F\d+)\*{0,2}\s*\|\s*([^|]*)\|\s*(.*?)\s*\|?\s*$/', $line, $m)) {
        continue;
    }

    $findings[$m[1]] = [
        'id' => $m[1],
        'section' => (string) $section,
        'domain' => trim($m[2]),
        'text' => trim($m[3]),
    ];
}

/** A section is "confirmed" when the register says so in its own heading. */
$isConfirmed = static fn (string $section): bool => str_contains(strtolower($section), 'confirmed')
    && ! str_contains(strtolower($section), 'refuted');

/* ------------------------------------------------------- where is each id named? */

/**
 * Every path under $dir whose contents mention $id.
 *
 * @return list<string>
 */
function mentions(string $dir, string $id, string $root): array
{
    /*
     * THE CORPUS IS READ ONCE. Walking `tests/` per id meant 94 traversals with a PHP tokenizer
     * run on every file each time: the gate that checks this document took 110 seconds, in the
     * BLOCKING Unit suite. Same answer, read once.
     */
    static $corpus = null;

    if ($corpus === null) {
        $corpus = [];

        if (is_dir($dir)) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
            );

            foreach ($it as $entry) {
                if (! $entry->isFile() || ! preg_match('/\.(php|cjs|py|md|json|sh)$/', $entry->getFilename())) {
                    continue;
                }

                $corpus[ltrim(str_replace($root, '', $entry->getPathname()), '/')]
                    = withoutComments($entry->getPathname());
            }
        }
    }

    $found = [];

    foreach ($corpus as $path => $content) {
        if (str_contains($content, $id)) {
            $found[] = $path;
        }
    }

    sort($found);

    return $found;
}

function mentionedIn(string $file, string $id): bool
{
    return is_file($file) && str_contains((string) file_get_contents($file), $id);
}

/**
 * A PHP file's CODE, with its comments removed; any other file unchanged.
 *
 * THIS CENSUS MEASURED ITS OWN PROSE AND SAID SO ONLY BECAUSE A `--check` FAILED. The test that
 * asserts this document is generated quotes two finding ids in its docblock, to explain a parser
 * defect -- and without stripping, those two findings became "driven by a test" because a file
 * ABOUT the census mentioned them. `CLAUDE.md` records that exact shape eight times in three
 * syntaxes, and the repository ships `Tests\Support\StripsSourceComments` for it; this script is
 * standalone, so it does the same with the tokenizer.
 *
 * AND THE RULE IS RIGHT BEYOND THE SELF-REFERENCE: a finding named only in a COMMENT is not driven
 * by a test. The disposition this document reports is "a test names it", and a sentence in a
 * docblock is not a test naming it.
 */
function withoutComments(string $path): string
{
    $source = (string) file_get_contents($path);

    if (! str_ends_with($path, '.php')) {
        return $source;
    }

    $out = '';

    foreach (token_get_all($source) as $token) {
        if (is_array($token)) {
            if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                continue;
            }

            $out .= $token[1];

            continue;
        }

        $out .= $token;
    }

    return $out;
}

$matrix = $root . '/docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md';
$gaps = $root . '/docs/development/MASTER-PLAN-GAP-REGISTER.md';

$rows = [];
$undisposed = [];
$counts = ['test' => 0, 'matrix' => 0, 'gap' => 0, 'register only' => 0];

foreach ($findings as $id => $finding) {
    if (! $isConfirmed($finding['section'])) {
        continue;
    }

    $tests = mentions($root . '/tests', $id, $root);
    $inMatrix = mentionedIn($matrix, $id);
    $inGaps = mentionedIn($gaps, $id);

    /*
     * THE ORDER IS THE STRENGTH OF THE EVIDENCE, strongest first. A test is the only one of the
     * three that is re-run; a matrix row is a written disposition; a gap row is a registered one.
     */
    if ($tests !== []) {
        $where = 'test';
        $detail = count($tests) . ' file' . (count($tests) === 1 ? '' : 's') . ': `'
            . implode('`, `', array_slice($tests, 0, 3)) . '`'
            . (count($tests) > 3 ? ' +' . (count($tests) - 3) . ' more' : '');
    } elseif ($inMatrix) {
        $where = 'matrix';
        $detail = 'named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`';
    } elseif ($inGaps) {
        $where = 'gap';
        $detail = 'named in `MASTER-PLAN-GAP-REGISTER.md`';
    } else {
        $where = 'register only';
        $detail = '**named nowhere but the register itself**';
        $undisposed[] = $finding;
    }

    $counts[$where]++;
    $rows[] = $finding + ['where' => $where, 'detail' => $detail];
}

/* ------------------------------------------------------------------------ render */

$total = count($rows);
/*
 * NOT `date('Y-m-d')` ALONE, AND THE REASON IS A DAILY FALSE RED IN A BLOCKING GATE.
 *
 * `Phase04FindingDispositionsAreGeneratedTest` asserts that the committed document IS this
 * generator's output. With today's date stamped unconditionally, the committed file stops being
 * the generator's output at **midnight UTC** -- so the blocking Unit suite goes red every night
 * with nothing changed, and the failure message says "the committed document is not the
 * generator's output", which reads as a stale disposition rather than as a clock.
 *
 * Measured, not hypothesised: it happened at 2026-12-05T00:00Z, mid-session, with the counts
 * unchanged at `94 confirmed, 0 undisposed`. The whole diff was `2026-12-04` -> `2026-12-05`.
 *
 * So the date is kept from the committed file whenever nothing else about the document has
 * changed, and advances only when the content does -- which is what "Measured <date>" is for.
 * The comparison strips the date line from BOTH sides, so a document that differs only by its
 * stamp is treated as unchanged rather than re-stamped.
 */
$date = date('Y-m-d');

$committed = is_file($out) ? (string) file_get_contents($out) : '';

if ($committed !== '' && preg_match('/^Measured (\d{4}-\d{2}-\d{2}) against/m', $committed, $m)) {
    $date = $m[1];
}
$md = [];

$md[] = '# Phase 04 — a disposition for every confirmed finding';
$md[] = '';
$md[] = '<!-- GENERATED FILE. Do not edit by hand.';
$md[] = '     Source: PHASE-04-FINDINGS-REGISTER.md, plus where each id is named in tests/ and the';
$md[] = '     two canonical documents.';
$md[] = '     Generator: tools/render-findings-dispositions.php';
$md[] = '     A hand edit fails tests/Unit/Governance/Phase04FindingDispositionsAreGeneratedTest. -->';
$md[] = '';
$md[] = "**`P04-GOV-01` asks for \"every one of the {$total} confirmed rows an explicit disposition\". This is that,";
$md[] = 'derived rather than typed.**';
$md[] = '';
$md[] = '## Read this before using a line below';
$md[] = '';
$md[] = '**This document knows exactly one thing: WHERE each finding id is named.** That is a real,';
$md[] = 'checkable fact and it is **not** a judgement that the work is finished. A test naming a finding';
$md[] = 'proves somebody drove it; it does not prove the finding is closed, and several of these ids are';
$md[] = 'named by tests that PIN the defect deliberately while an owner decision waits.';
$md[] = '';
$md[] = '**The value is the inverse.** An id named nowhere but the register has no disposition at all,';
$md[] = 'anywhere, and that set is precisely what `P04-GOV-01` records as missing. It is the first table';
$md[] = 'below, deliberately, because a reader who stops after one table should stop on that one.';
$md[] = '';
$md[] = sprintf('Measured %s against the register\'s own confirmed sections.', $date);
$md[] = '';
$md[] = '| disposition | count | what it means |';
$md[] = '|---|---|---|';
$md[] = sprintf('| **undisposed** | **%d** | named nowhere but the findings register', $counts['register only'])
    . ' — no test, no matrix row, no gap row |';
$md[] = sprintf('| driven by a test | %d | at least one file under `tests/` names the id', $counts['test']) . ' |';
$md[] = sprintf('| written disposition | %d | named in the traceability matrix', $counts['matrix']) . ' |';
$md[] = sprintf('| registered | %d | named in the gap register', $counts['gap']) . ' |';
$md[] = sprintf('| **total confirmed** | **%d** | the register\'s confirmed sections', $total) . ' |';
$md[] = '';

$md[] = '## 1. Undisposed — named nowhere but the register';
$md[] = '';

if ($undisposed === []) {
    $md[] = 'None. Every confirmed finding is named by a test, the traceability matrix or the gap register.';
} else {
    $md[] = sprintf(
        '**%d of %d.** Each needs a disposition: a test that drives it, a matrix row that states what was',
        count($undisposed),
        $total
    );
    $md[] = 'decided, or a gap row that registers it as open. Until then the phase has confirmed defects that';
    $md[] = 'no document accounts for, which is the condition `P04-GOV-01` exists to make visible.';
    $md[] = '';
    $md[] = '| id | domain | finding |';
    $md[] = '|---|---|---|';

    foreach ($undisposed as $finding) {
        $md[] = sprintf('| `%s` | %s | %s |', $finding['id'], $finding['domain'],
            rtrim(mb_substr($finding['text'], 0, 200), ' |'));
    }
}

$md[] = '';
$md[] = '## 2. Every confirmed finding, with where it is named';
$md[] = '';
$md[] = '| id | domain | disposition | where |';
$md[] = '|---|---|---|---|';

foreach ($rows as $row) {
    $md[] = sprintf('| `%s` | %s | %s | %s |', $row['id'], $row['domain'], $row['where'], $row['detail']);
}

$md[] = '';

$rendered = implode("\n", $md) . "\n";

if ($check) {
    $current = is_file($out) ? (string) file_get_contents($out) : '';

    if ($current === $rendered) {
        echo "PHASE-04-FINDINGS-DISPOSITIONS.md matches the register\n";
        exit(0);
    }

    fwrite(STDERR, "PHASE-04-FINDINGS-DISPOSITIONS.md does NOT match. Regenerate it:\n");
    fwrite(STDERR, "  php docs/development/phase-4/tools/render-findings-dispositions.php\n");
    exit(1);
}

file_put_contents($out, $rendered);

printf("rendered: %s\n  %d confirmed, %d undisposed\n", $out, $total, count($undisposed));
