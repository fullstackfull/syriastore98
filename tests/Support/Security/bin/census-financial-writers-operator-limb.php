#!/usr/bin/env php
<?php

/**
 * `P2.5-E-07` / D-42.7 — THE COUNTED SET OF FINANCIAL WRITE PATHS, AND WHETHER EACH FAILS CLOSED.
 * =================================================================================================
 *
 * D-42.7, verbatim from `PHASE-2.5-DECISION-REGISTER.md`:
 *
 *     the operator's implicit store 1 — APPROVED as a narrow financial safety guard: fail closed
 *     on the identified financial write paths when no explicit merchant selection exists. Do NOT
 *     globally rewrite `getCurrentStore()`. Owner's own stop condition: if an explicit choice
 *     cannot be reliably distinguished from the fallback, stop and report the blocker.
 *
 * The row's gap: *"The known surfaces are guarded; what is missing is the PROOF that they are all
 * of them. 'At least one surface' was never a counted set."* Its next action pointed at GAP-167's
 * census over every `getCurrentStore()` caller.
 *
 * THAT NEXT ACTION OVER-REACHED, AND THE NUMBER SAYS SO: `getCurrentStore(` has **1140 call sites
 * across 203 files** in `app/`. A per-site disposition of 1140 is not a census, it is a reading,
 * and a reading of 1140 sites is the kind that CLAUDE.md records failing. GAP-167's question is
 * also a DIFFERENT one — analytics and report READS, owned by `P05-19`.
 *
 * D-42.7's own scope is narrower and IS countable: **financial WRITE paths**. So this census is
 * over the intersection of three measurable properties per method:
 *
 *     reads `getCurrentStore(`  AND  writes a financial model  AND  is a method
 *
 * where "a financial model" is the enumerated set below — the four money models in `app/Models/`
 * plus the `store_order_financials` table and the `OrderFinancial` name. Enumerating the money
 * surface rather than hunting for "dangerous-looking" writes is CLAUDE.md's rule: a list of
 * dangerous spellings is always short by the one nobody thought of.
 *
 * WHY THIS IS A SCRIPT AND NOT A TEST. It is evidence about a 1140-site population and its
 * verdict is a REPORT, not a pass/fail — the three handlers outside `StoreFinanceController` need
 * a judgement about whether they are financial writes at all, and a test that encoded today's
 * answer would freeze the judgement rather than record it. `tests/Unit/Security/
 * FinancialWritersFailClosedTest.php` is the ratchet over the part that IS a pass/fail: the
 * refusal sites that exist must keep existing.
 *
 * AND ONE MEASUREMENT TRAP, recorded because it produced a wrong reading first. Extracting a
 * method body by finding the next `"\n    }"` is WRONG: these methods are hundreds of lines and
 * contain nested blocks closing at that same indentation, so the body is truncated and a guard at
 * the top of the method can be MISSED. Measured: all five StoreFinanceController money handlers
 * read as having no operator limb, when all five have one. This counts braces.
 *
 * usage:  php tests/Support/Security/bin/census-financial-writers-operator-limb.php
 */

/* FOUR directories up from tests/Support/Security/bin/ is the repository root. Three was
   wrong and the script died on `tests/app` -- the same off-by-one that a hard-coded path avoids
   and that a wrong relative path makes loud rather than silent. */
$root = dirname(__DIR__, 4);

const FINANCIAL = '/StoreWallet\b|StoreWalletTransaction\b|StoreWithdrawal\b|store_order_financials|OrderFinancial|DeliveryEarning/';
const WRITE = '/->save\(|->update\(|->delete\(|->increment\(|->decrement\(|::create\(|->insert\(|->forceDelete\(/';
const READS_STORE = '/getCurrentStore\(/';
const OPERATOR_LIMB = '/operatorHasChosenNoStore\(|OperatorStoreSelection::|refuseUnchosenOperatorStore\(/';

/**
 * The file with its COMMENTS AND DOCBLOCKS BLANKED, same length so every offset still maps.
 *
 * MEASURED, and it changed the answer: `ProductController::update` read as a financial write path
 * on the first run because one line of its 83,795-character body says
 * "`store_order_financials.product_cost` is a…" IN A COMMENT. That is CLAUDE.md's
 * eight-times-recorded census failure -- prose about the thing being measured satisfying the
 * measurement -- and in a census whose output is "which money paths are unguarded" a false
 * positive is as damaging as a false negative: it sends a reader to a file with nothing in it.
 *
 * `token_get_all` rather than a regex, because a `//` inside a string literal and a `*` inside a
 * regex literal both defeat the regex, and this file has both.
 */
function withoutComments(string $source): string
{
    $out = '';

    foreach (token_get_all($source) as $token) {
        if (is_array($token)) {
            $out .= in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)
                ? str_repeat(' ', strlen($token[1]))
                : $token[1];
            continue;
        }
        $out .= $token;
    }

    return $out;
}

/** Every method in a file, with its real body. Braces are counted; see the note above. */
function methods(string $source): array
{
    $out = [];

    if (! preg_match_all(
        '/(?:public|protected|private)\s+(?:static\s+)?function\s+(\w+)\s*\(/',
        $source,
        $m,
        PREG_OFFSET_CAPTURE
    )) {
        return $out;
    }

    foreach ($m[1] as $i => [$name, $_]) {
        $from = $m[0][$i][1];
        $open = strpos($source, '{', $from);
        if ($open === false) {
            continue;
        }

        $depth = 0;
        $end = $open;
        for ($j = $open, $n = strlen($source); $j < $n; $j++) {
            if ($source[$j] === '{') {
                $depth++;
            } elseif ($source[$j] === '}') {
                $depth--;
                if ($depth === 0) {
                    $end = $j;
                    break;
                }
            }
        }

        $out[$name] = substr($source, $from, $end - $from + 1);
    }

    return $out;
}

$allSites = 0;
$allFiles = 0;
$rows = [];
$outOfScope = [];

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/app', FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.php')) {
        continue;
    }

    $relative = ltrim(str_replace($root, '', $file->getPathname()), '/');
    $source = withoutComments((string) file_get_contents($file->getPathname()));

    $sites = preg_match_all(READS_STORE, $source);
    if ($sites > 0) {
        $allSites += $sites;
        $allFiles++;
    }

    if ($sites === 0 || ! preg_match(FINANCIAL, $source)) {
        continue;
    }

    foreach (methods($source) as $name => $body) {
        if (! preg_match(FINANCIAL, $body) || ! preg_match(WRITE, $body)) {
            continue;
        }

        /*
         * SET B IS REPORTED TOO, and it is the half a reader would otherwise have to ask about.
         *
         * D-42.7's subject is "the operator's implicit store 1", which arrives through exactly one
         * mechanism: `getCurrentStore()` returning the literal 1 for an operator who has chosen no
         * merchant. A financial writer that never reads it is not exposed to THAT fallback, so it
         * is outside this decision -- but it is still a money path, and listing it is the
         * difference between "4 of 4 guarded" and "4 of 4 guarded, and here is the rest of the
         * money surface this decision does not reach". `OrderController::order_assign` is the
         * example: it deletes and re-creates `DeliveryEarning` rows and takes its tenant from the
         * order, not from the fallback.
         */
        $row = [
            'file' => $relative,
            'method' => $name,
            'operatorLimb' => (bool) preg_match(OPERATOR_LIMB, $body),
        ];

        if (preg_match(READS_STORE, $body)) {
            $rows[] = $row;
        } else {
            $outOfScope[] = $row;
        }
    }
}

usort($rows, fn (array $a, array $b): int => [$a['file'], $a['method']] <=> [$b['file'], $b['method']]);

echo "P2.5-E-07 / D-42.7 — financial write paths that read getCurrentStore()\n";
echo str_repeat('=', 97) . "\n\n";
printf("getCurrentStore( call sites in app/   %d across %d files\n", $allSites, $allFiles);
printf("of which FINANCIAL WRITE methods      %d   <-- D-42.7's \"identified financial write paths\"\n\n", count($rows));

printf("%-52s %-34s %s\n", 'file', 'method', 'operator limb');
echo str_repeat('-', 97) . "\n";
foreach ($rows as $row) {
    printf("%-52s %-34s %s\n", $row['file'], $row['method'], $row['operatorLimb'] ? 'YES' : 'NO');
}

$without = array_values(array_filter($rows, fn (array $r): bool => ! $r['operatorLimb']));

echo "\n" . str_repeat('=', 97) . "\n";
printf("with an operator limb    %d\n", count($rows) - count($without));
printf("without                  %d\n", count($without));

foreach ($without as $row) {
    printf("   ! %s::%s\n", $row['file'], $row['method']);
}

usort($outOfScope, fn (array $a, array $b): int => [$a['file'], $a['method']] <=> [$b['file'], $b['method']]);

echo "\n" . str_repeat('=', 97) . "\n";
printf("SET B -- financial writers that NEVER read getCurrentStore(), so D-42.7 does not reach them: %d\n", count($outOfScope));
echo "        (still money paths; their tenant comes from somewhere else, named per handler in the report)\n\n";
foreach ($outOfScope as $row) {
    printf("   %-52s %-30s operator limb %s\n", $row['file'], $row['method'], $row['operatorLimb'] ? 'YES' : 'no');
}

echo "\nREAD THE REPORT BESIDE THIS: docs/development/phase-2.5/PHASE-2.5-E-07-FINANCIAL-WRITER-CENSUS.md\n";
echo "A 'NO' here is a QUESTION, not a verdict: whether the method is a financial write at all is a\n";
echo "judgement, and this script does not take it.\n";

exit(0);
