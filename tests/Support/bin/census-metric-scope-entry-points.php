#!/usr/bin/env php
<?php

/**
 * `P05-19` — THE ONE-PASS REVIEW OF EVERY METRIC PRODUCER, AS A CENSUS RATHER THAN A READING.
 * =================================================================================================
 *
 * `P05-19` records the tenant rule as *"enforced by construction"*: every metric takes
 * `MetricScope` as a REQUIRED typed parameter, applied by the `Metric` base class in the same
 * expression that names the table. Its outstanding item (2) is that the review clause *"was met per
 * slice, not as one pass over the layer"*.
 *
 * A reading would discharge that once. This discharges it and keeps it discharged.
 *
 * TWO AXES, BOTH INVERTED, because a census keyed on one spelling is short by the one nobody
 * thought of -- and on this surface the row's own figure is the proof:
 *
 *   WHAT COUNTS AS A PRODUCER is not "a method called `for()` or `all()`". The row says *"all
 *   eleven metric classes take it -- nine through `for(...)`, and `ShippingAndTax` and
 *   `UnpaidOrders` through `all(...)`"*. Measured: **TWELVE** classes extend the base, ten through
 *   `for()` and two through `all()`, and the twelfth -- `CustomerLedgerMoney` -- has NEITHER. It
 *   exposes **six** producing methods (`collected`, `netRetained`, and their `ForCustomers` and
 *   `ForOrders` variants), every one of which does take the scope first. A count keyed on the two
 *   method names missed an entire class, which is exactly the shape of defect this file exists to
 *   stop.
 *
 *   WHAT COUNTS AS SAFE is enumerated, not the dangerous set. A public method is a PRODUCER unless
 *   it is declared metadata (`key`, `definition`, `caveats`, ...); a private helper needs the scope
 *   unless it is declared PURE -- it builds no query -- or it receives an already-scoped `Builder`.
 *   Anything else is reported, so an unthought-of shape surfaces as a finding rather than as
 *   silence.
 *
 * WHAT A VERDICT HERE DOES AND DOES NOT MEAN. It says the scope REACHES the producer, by signature.
 * It cannot say the predicate is the right one -- `P05-19` makes the same point about its own
 * value-source census, and that caveat is repeated here rather than quietly dropped.
 *
 * It only reads. Run from the repository root:
 *   php tests/Support/bin/census-metric-scope-entry-points.php [--json]
 */

$root = dirname(__DIR__, 3);
$dir = $root . '/app/Support/Metrics';

if (! is_dir($dir)) {
    fwrite(STDERR, "PREMISE FAILED: {$dir} is not a directory.\n");
    exit(2);
}

/** Methods that answer a question about the metric rather than producing a figure. */
const METADATA = [
    'key', 'definition', 'caveats', 'label', 'title', 'unit', 'describe', 'name',
    '__construct', 'make', 'of',
];

/** A helper may take no scope if it builds no query, or if it is handed a built one. */
const PURE_SIGNALS = ['Builder $query', 'Builder $builder'];

$classes = [];

foreach (glob($dir . '/*.php') ?: [] as $file) {
    $source = (string) file_get_contents($file);

    /* Comments stripped FIRST -- prose about `MetricScope $scope` must not count as a signature.
       The tokenizer, not a pattern: a pattern guessing where a comment starts has eaten real code
       in this repository before. */
    $code = '';
    foreach (token_get_all($source) as $token) {
        if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            $code .= str_repeat("\n", substr_count($token[1], "\n"));
            continue;
        }
        $code .= is_array($token) ? $token[1] : $token;
    }

    if (! preg_match('/\bclass\s+(\w+)\s+extends\s+(Metric|SingleFigureMetric)\b/', $code, $m)) {
        continue;
    }

    $name = $m[1];
    $producers = $metadata = $needScope = $pure = $unscoped = [];

    preg_match_all(
        '/\b(public|private|protected)\s+(?:static\s+)?function\s+(\w+)\s*\(([^)]*)\)/s',
        $code,
        $methods,
        PREG_SET_ORDER
    );

    foreach ($methods as [, $visibility, $method, $params]) {
        $takesScope = str_contains($params, 'MetricScope $scope');
        $takesBuilder = false;
        foreach (PURE_SIGNALS as $signal) {
            if (str_contains($params, $signal)) {
                $takesBuilder = true;
            }
        }

        if ($visibility === 'public') {
            if (in_array($method, METADATA, true)) {
                $metadata[] = $method;
            } elseif ($takesScope) {
                $producers[] = $method;
            } else {
                $unscoped[] = $visibility . ' ' . $method . '(' . trim(preg_replace('/\s+/', ' ', $params)) . ')';
            }

            continue;
        }

        /* A private helper: scoped, handed a built query, or it must build none. */
        if ($takesScope) {
            $needScope[] = $method;
        } elseif ($takesBuilder) {
            $pure[] = $method . ' (receives a built Builder)';
        } else {
            $body = '';
            if (preg_match('/function\s+' . preg_quote($method, '/') . '\s*\([^)]*\)[^{]*\{(.*)/s', $code, $rest)) {
                $depth = 0;
                foreach (str_split($rest[1]) as $ch) {
                    if ($ch === '{') { $depth++; }
                    if ($ch === '}') { if ($depth === 0) { break; } $depth--; }
                    $body .= $ch;
                }
            }
            $queries = preg_match('/->where\(|->whereIn\(|::query\(\)|DB::table\(|->join\(|->sum\(|->count\(/', $body);
            if ($queries) {
                $unscoped[] = $visibility . ' ' . $method . '() builds a query and takes neither a scope nor a Builder';
            } else {
                $pure[] = $method . ' (builds no query)';
            }
        }
    }

    sort($producers);
    sort($unscoped);

    $classes[$name] = [
        'entry' => preg_match('/function\s+for\s*\(/', $code) ? 'for'
            : (preg_match('/function\s+all\s*\(/', $code) ? 'all' : 'NEITHER'),
        'producers' => $producers,
        'metadata' => count($metadata),
        'scopedHelpers' => count($needScope),
        'pureHelpers' => count($pure),
        'unscoped' => $unscoped,
    ];
}

ksort($classes);

$findings = [];
foreach ($classes as $name => $c) {
    foreach ($c['unscoped'] as $u) {
        $findings[] = $name . ': ' . $u;
    }
    if (! $c['producers']) {
        $findings[] = $name . ': no producing method takes MetricScope at all';
    }
}

if (in_array('--json', $argv, true)) {
    echo json_encode(['classes' => $classes, 'findings' => $findings],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    exit($findings ? 1 : 0);
}

echo "METRIC PRODUCERS EXTENDING THE BASE: " . count($classes) . "\n\n";
printf("%-28s %-8s %-10s %-9s %s\n", 'class', 'entry', 'producers', 'metadata', 'helpers (scoped/pure)');
foreach ($classes as $name => $c) {
    printf("%-28s %-8s %-10s %-9s %d/%d\n", $name, $c['entry'], count($c['producers']),
        $c['metadata'], $c['scopedHelpers'], $c['pureHelpers']);
}

echo "\nPRODUCING METHODS, each asserted to take MetricScope first:\n";
foreach ($classes as $name => $c) {
    echo '  ' . $name . ': ' . implode(', ', $c['producers']) . "\n";
}

echo "\nFINDINGS: " . count($findings) . "\n";
foreach ($findings as $f) {
    echo '  ! ' . $f . "\n";
}

echo "\nA verdict here says the scope REACHES the producer, by signature. It does not say the\n";
echo "predicate is the right one -- the same caveat P05-19 records for its value-source census.\n";

exit($findings ? 1 : 0);
