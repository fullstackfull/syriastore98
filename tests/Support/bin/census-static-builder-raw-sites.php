#!/usr/bin/env php
<?php

/**
 * A RAW-SQL CENSUS IS BLIND TO THE STATIC SPELLING, AND THAT IS 66 SITES IN `app/`.
 * =================================================================================================
 *
 * WHY THIS SCRIPT EXISTS, AND WHY IT IS NOT A TEST. Found on 2026-12-02 by the payment-binding lane
 * while proving that replacing two `PlanCoupon::whereRaw('BINARY `code` = ?')` lookups with the
 * portable `GuardsPlanActivation::findPlanCouponExact()` had NOT moved
 * `tests/Feature/Tenancy/BuilderRawQueryVisibilityTest`'s figures. It had not — and the reason is
 * the finding: that census's `BUILDER_RAW_PATTERN` is
 *
 *     /->\s*(selectRaw|whereRaw|orWhereRaw|havingRaw|orHavingRaw|orderByRaw|groupByRaw|fromRaw|joinRaw|whereIntegerInRaw)\s*\(/
 *
 * which requires the `->` of a method call on an instance. `Model::whereRaw(...)` — the STATIC
 * spelling Eloquent's facade-style forwarding makes idiomatic, and the one every one of those two
 * removed lookups used — matches nothing. A census whose stated subject is *raw SQL invisible to
 * every Eloquent global scope* is itself invisible to roughly as many sites again.
 *
 * This is CLAUDE.md's documented hazard arriving on the instrument rather than on the code: *"when a
 * census hunts for something dangerous, enumerate the safe set instead. A list of dangerous
 * spellings is always short by the one nobody thought of."* `->whereRaw` and `Model::whereRaw` are
 * the same raw predicate with the same scope-visibility consequences.
 *
 * **IT IS A SCRIPT AND NOT A TEST BECAUSE THE REMEDY IS NOT THIS LANE'S.** Widening that pattern
 * moves every bucket of a census two other tests cross-assert against
 * (`RawQueryTenancyInventoryTest`'s `[app => N, packages => 45]` premise and the four-bucket
 * classification), and those totals belong to the lane that owns them. Writing a second test with a
 * second figure would be the duplicated-figure hazard. So the measurement is recorded here, where it
 * is executable and dated, and the decision is left where it belongs.
 *
 * PRECONDITIONS: none beyond PHP 8 and a checkout. It reads files; it touches no database and no
 * network. Comments are stripped with `token_get_all()`, so prose about a raw query cannot inflate
 * the count — the mistake this repository has made eight times.
 *
 * MEASURED 2026-12-02 on `2c9cf7423`: `app/` arrow-spelled 80, STATIC-ONLY **66**. On
 * `claude/w5-pay` after `J23` it reads **64**, because this lane replaced two of them
 * (`TapPaymnetController`'s MySQL-only `BINARY` coupon lookups) — which is the measurement that
 * found the blind spot in the first place. Re-run it rather than quoting either number; a figure in
 * a comment is only safe if something checks it, and nothing checks this one.
 *
 * ONE LIMIT, STATED: given `packages` it also walks `.blade.php` files, and `token_get_all()` reads
 * a Blade template as one undifferentiated blob of inline HTML — so a `{{-- --}}` comment there is
 * NOT stripped and a Blade hit should be read before it is believed. `app/` holds no Blade, which is
 * the root this script is for.
 *
 * Usage:  php tests/Support/bin/census-static-builder-raw-sites.php [app|packages ...]
 */

$methods = 'selectRaw|whereRaw|orWhereRaw|havingRaw|orHavingRaw|orderByRaw|groupByRaw|fromRaw|joinRaw|whereIntegerInRaw';

/** The census's own pattern, copied so the comparison is against what it really matches. */
$arrow = '/->\s*(' . $methods . ')\s*\(/';

/**
 * The static spelling. `[A-Z]` first because a class name is capitalised here by convention and
 * because `$var::whereRaw()` is a different question (the class is not statically known, which is
 * the same blind spot `RawQueryTenancyInventoryTest` records for `DB::table($variable)`).
 */
$static = '/\b[A-Z][A-Za-z0-9_]*::\s*(' . $methods . ')\s*\(/';

/** PHP's own lexer, not a pattern: it is the only thing that knows where a comment ends. */
$codeOnly = static function (string $source): string {
    $code = '';

    foreach (token_get_all($source) as $token) {
        if (! is_array($token)) {
            $code .= $token;

            continue;
        }

        if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
            $code .= str_repeat("\n", substr_count($token[1], "\n"));

            continue;
        }

        $code .= $token[1];
    }

    return $code;
};

$roots = array_slice($argv, 1) ?: ['app', 'packages'];
$repository = dirname(__DIR__, 3);
$failures = 0;

foreach ($roots as $root) {
    $path = $repository . '/' . $root;

    if (! is_dir($path)) {
        fwrite(STDERR, "SKIP: {$root} is not a directory in this checkout\n");
        $failures++;

        continue;
    }

    $seenByTheCensus = 0;
    $invisible = 0;
    $sites = [];

    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)
    );

    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $lines = explode("\n", $codeOnly((string) file_get_contents($file->getPathname())));

        foreach ($lines as $index => $line) {
            /* The census counts a line once; the arrow form wins, exactly as it does there. */
            if (preg_match($arrow, $line)) {
                $seenByTheCensus++;
            } elseif (preg_match($static, $line)) {
                $invisible++;
                $sites[str_replace($repository . '/', '', $file->getPathname())][] = $index + 1;
            }
        }
    }

    printf("%s: arrow-spelled (censused) = %d, STATIC-ONLY (invisible) = %d\n", $root, $seenByTheCensus, $invisible);

    /*
     * A RUN THAT FINDS NOTHING AT ALL IS A BROKEN SCRIPT, NOT A CLEAN TREE — the reachability
     * assertion CLAUDE.md asks every census for, so a rename cannot make this pass vacuously.
     */
    if ($seenByTheCensus === 0 && $invisible === 0) {
        fwrite(STDERR, "FAIL: {$root} matched no raw builder call of either spelling. The patterns,\n"
            . "      not the codebase, are the likely cause.\n");
        $failures++;
    }

    ksort($sites);

    foreach ($sites as $relative => $lineNumbers) {
        printf("  %s : %s\n", $relative, implode(',', $lineNumbers));
    }
}

/*
 * The line numbers above are printed for a READER and are deliberately not an inventory key: this
 * script re-derives them on every run, which is the whole point of citing a symbol or re-measuring
 * rather than storing a line.
 */
exit($failures === 0 ? 0 : 1);
