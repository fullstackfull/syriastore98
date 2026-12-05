<?php

namespace Tests\Support;

/**
 * Cut PHP method bodies with PHP's own tokeniser, for censuses that ask a question per method.
 * =================================================================================================
 *
 * WHY A TRAIT RATHER THAN A COPY IN EACH CENSUS. Two copies of a *scanner* that must agree is the
 * same drift hazard as two copies of a vocabulary: whichever is subtly wrong keeps passing, and a
 * census is the one kind of test that can find nothing and report success. `DowngradeActorCensusTest`
 * and `DisablePathActorCensusTest` ask the same structural question of different signals, so the
 * scanner lives once and the signals live in each file.
 *
 * -------------------------------------------------------------------------------------------------
 *  COMMENTS ARE DROPPED BY TOKEN TYPE, AND THAT IS NOT TIDINESS
 * -------------------------------------------------------------------------------------------------
 *
 * `T_COMMENT` and `T_DOC_COMMENT` are skipped when the body is reassembled. CLAUDE.md §3 records a
 * census being satisfied -- or broken -- by prose about the thing it measures **eight times**, in
 * three syntaxes. It is a live hazard for exactly these censuses, because the files they scan
 * discuss removals and plan limits at length in their own docblocks, and so do the censuses
 * themselves. A regex `strip comments` pass is not equivalent: it cannot tell a `//` inside a
 * string literal from a comment, and the token stream can.
 *
 * -------------------------------------------------------------------------------------------------
 *  AND THE REGEX VERSION OF THIS WAS WRONG IN A WAY THAT LOOKED EXACTLY AS CONVINCING
 * -------------------------------------------------------------------------------------------------
 *
 * `DowngradeActorCensusTest`'s first instrument split methods on `\n    public function `. It
 * reported **four** limit-reading removers where there are **two**: `Api\DashboardController` has
 * methods that pattern does not match, so two windows over-spanned and swallowed unrelated
 * `->delete()` calls, attributing them to methods (`CreateProduct`) whose real counterparts
 * (`AddProduct`) are clean. Over-reporting is the harmless direction and it was reported as such --
 * but the same mis-windowing would equally have MISSED a real site by cutting a method in half, so a
 * scanner whose windows are wrong is wrong in both directions at once. Brace matching from the
 * tokeniser has no such failure mode.
 */
trait ScansPhpMethods
{
    /** The repository root, computed rather than resolved through the container. */
    protected function repositoryRoot(): string
    {
        /*
         * COMPUTED, NOT `base_path()`. These censuses are plain `PHPUnit\Framework\TestCase`s --
         * they read source and boot nothing -- and in an unbooted test `app()` returns a bare
         * container whose `base_path()` is not this repository. `tests/Support/` is two levels down.
         */
        return dirname(__DIR__, 2);
    }

    /**
     * A census names its subject by repository-relative path; a TEST OF THIS SCANNER needs an
     * absolute one, because its fixtures are written outside the repository on purpose (a fixture
     * committed under `app/` would be scanned by every census that walks `app/`). An already
     * absolute path is therefore taken as given.
     */
    private function resolvePath(string $relative): string
    {
        return str_starts_with($relative, '/')
            ? $relative
            : $this->repositoryRoot() . '/' . $relative;
    }

    /**
     * IS THIS TOKEN A CURLY OPENER? A plain `{` is not the only one, and that cost a real defect.
     *
     * `"a{$x}b"` tokenises as `T_CURLY_OPEN` -- an ARRAY token whose text is `{` -- and `${x}` as
     * `T_DOLLAR_OPEN_CURLY_BRACES`. BOTH close with a PLAIN `}` string token. So a walk that counts
     * `$token === '{'` sees the closer and not the opener: depth reaches zero inside the string
     * literal, the method is reported as ending there, and because the outer loop resumes at the
     * reported end, every method after it in the file is windowed from the wrong place.
     *
     * Found 2026-12-01 while converting `SecurityLogInventoryTest` to symbol keys: seven of 358
     * log calls resolved to "file scope" in files that are all classes, including the manual-order
     * total mismatch inside `OrderController::store()`. A log line cannot be at file scope in a
     * controller.
     * `MethodSpanScannerTest` pins both shapes.
     */
    private function isCurlyOpener(array|string $token): bool
    {
        if ($token === '{') {
            return true;
        }

        return is_array($token)
            && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true);
    }

    /**
     * The token index of the `}` closing the body of the method declared at `$from`, or -1 for an
     * abstract or interface method, which has a `;` where its brace would be.
     *
     * @param  array<int, array|string>  $tokens
     * @return array{0: int, 1: int}  [body-open index, body-close index], both -1 when there is none
     */
    private function methodBodyBounds(array $tokens, int $from): array
    {
        $count = count($tokens);
        $depth = 0;
        $start = -1;

        for ($j = $from + 1; $j < $count; $j++) {
            if ($this->isCurlyOpener($tokens[$j])) {
                if ($start < 0) {
                    $start = $j;
                }

                $depth++;
            } elseif ($tokens[$j] === '}') {
                $depth--;

                if ($depth === 0) {
                    return [$start, $j];
                }
            } elseif ($tokens[$j] === ';' && $start < 0) {
                return [-1, -1];
            }
        }

        return [-1, -1];
    }

    /**
     * Every method in a file, as a list of `{name, body}`, cut by brace matching.
     *
     * An abstract or interface method (no body brace) is skipped. A closure is skipped: it has no
     * `T_STRING` name before its `(`, and attributing one to the enclosing method would be wrong --
     * a closure that removed something is found inside the enclosing body anyway, because the body
     * text runs to the enclosing method's own closing brace.
     *
     * @return list<array{name: string, body: string}>
     */
    protected function methodsIn(string $relative): array
    {
        $path = $this->resolvePath($relative);

        $this->assertFileExists($path, 'the census names a file that is not there: ' . $relative);

        $tokens = token_get_all((string) file_get_contents($path));
        $count = count($tokens);
        $methods = [];

        for ($i = 0; $i < $count; $i++) {
            if (! is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
                continue;
            }

            $name = null;

            for ($j = $i + 1; $j < $count; $j++) {
                if (is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
                    $name = $tokens[$j][1];
                    break;
                }

                if ($tokens[$j] === '(') {
                    break;
                }
            }

            if ($name === null) {
                continue;
            }

            [$start, $end] = $this->methodBodyBounds($tokens, $i);

            if ($start < 0 || $end < 0) {
                continue;
            }

            $body = '';

            for ($k = $start; $k <= $end; $k++) {
                $token = $tokens[$k];

                if (is_array($token)) {
                    if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                        continue;
                    }

                    $body .= $token[1];
                } else {
                    $body .= $token;
                }
            }

            $methods[] = ['name' => $name, 'body' => $body];
            $i = $end;
        }

        return $methods;
    }

    /** @var array<string, list<array{name: string, from: int, to: int}>> */
    private array $methodSpanCache = [];

    /**
     * Every method in a file as `{name, from, to}` LINE SPANS, so a hit found by line can be
     * renamed after the symbol that contains it.
     *
     * -------------------------------------------------------------------------------------------
     *  WHY THIS EXISTS: A LINE-KEYED INVENTORY'S KEY ROTS WHILE ITS CLAIM STAYS TRUE
     * -------------------------------------------------------------------------------------------
     *
     * Measured 2026-12-01 across `tests/` and `docs/`: SIX inventories key an assertion on
     * `path:line`, and every one of them carries a ledger of re-pointing notes rather than of
     * findings -- `EloquentScopeBypassInventoryTest` has SIX ("+56, +58, +2, +22, +24, +56"), each
     * one a human verifying that a construct had MOVED and not CHANGED. The decisive case was a
     * `\Log::warning` that went from `AccountProfileController.php:2014` to `:2096`: same file,
     * same message, same call, and the ratchet reported it as an UNDOCUMENTED site. The entry did
     * not rot; the KEY rotted. CLAUDE.md's rule -- cite the METHOD, not the line -- is what this
     * returns, and these six inventories are where it had never been applied.
     *
     * The span is the DECLARATION line to the line of the closing brace, both inclusive, counted
     * from the raw token text so that a comment or an attribute inside the method is inside the
     * span. A line in a method's signature belongs to that method; a line between two methods
     * (a property, a constant, a class docblock) belongs to none and resolves to `null`.
     *
     * @return list<array{name: string, from: int, to: int}>
     */
    protected function methodSpansIn(string $relative): array
    {
        $path = $this->resolvePath($relative);

        $this->assertFileExists($path, 'the census names a file that is not there: ' . $relative);

        $tokens = token_get_all((string) file_get_contents($path));
        $count = count($tokens);
        $spans = [];

        for ($i = 0; $i < $count; $i++) {
            if (! is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
                continue;
            }

            $name = null;

            for ($j = $i + 1; $j < $count; $j++) {
                if (is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
                    $name = $tokens[$j][1];
                    break;
                }

                if ($tokens[$j] === '(') {
                    break;
                }
            }

            if ($name === null) {
                continue;
            }

            [$start, $end] = $this->methodBodyBounds($tokens, $i);

            if ($start < 0 || $end < 0) {
                continue;
            }

            /*
             * The end line is COUNTED from the raw text between the two tokens rather than read
             * off the closing brace, because a bare `}` is a string token and carries no line.
             * Every token's text is contiguous, so the newline count is exact.
             */
            $raw = '';

            for ($k = $i; $k <= $end; $k++) {
                $raw .= is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
            }

            $from = (int) $tokens[$i][2];

            $spans[] = [
                'name' => $name,
                'from' => $from,
                'to' => $from + substr_count($raw, "\n"),
            ];

            $i = $end;
        }

        return $spans;
    }

    /**
     * The method containing `$line` in `$relative`, or null when the line sits between methods.
     *
     * The spans of a file are cached PER TEST INSTANCE -- not in a `static`, which a trait copies
     * into each using class and which would then outlive a fixture of the same name.
     */
    protected function enclosingMethodAt(string $relative, int $line): ?string
    {
        if (! array_key_exists($relative, $this->methodSpanCache)) {
            $this->methodSpanCache[$relative] = $this->methodSpansIn($relative);
        }

        foreach ($this->methodSpanCache[$relative] as $span) {
            if ($line >= $span['from'] && $line <= $span['to']) {
                return $span['name'];
            }
        }

        return null;
    }

    /**
     * How a census NAMES a site once it has stopped naming it by coordinate:
     * `relative/path.php::method() -> the statement`, whitespace-collapsed.
     *
     * Both halves are load-bearing and neither alone is enough. The METHOD survives any insertion
     * above it, which is what the line could not do. The STATEMENT keeps the precision a line gave
     * for free: two raw queries in one method are two distinct keys, so converting the key does
     * not quietly loosen the claim to "this method contains at least one of these". A site outside
     * any method is named `::(file scope)`, which is a real place in `app/Helper/helper.php`.
     */
    protected function siteName(string $relative, int $line, string $statement): string
    {
        $method = $this->enclosingMethodAt($relative, $line);

        return $relative
            . '::' . ($method === null ? '(file scope)' : $method . '()')
            . ' -> ' . trim((string) preg_replace('/\s+/', ' ', $statement));
    }

    /** @return list<string> every `.php` under `app/`, relative to the repository root */
    protected function applicationFiles(): array
    {
        $files = [];
        $root = $this->repositoryRoot() . '/app';

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $entry) {
            if ($entry->isFile() && $entry->getExtension() === 'php') {
                $files[] = 'app' . substr($entry->getPathname(), strlen($root));
            }
        }

        sort($files);

        return $files;
    }

    /**
     * Every method in `app/` whose body names any of `$signals`, as `Class::method => body`.
     *
     * The signal set is what each census keys on, and it is deliberately NOT in this trait: the
     * question "which methods could know a plan changed" and "which could know a feature was
     * disabled" are different questions over the same scanner.
     *
     * @param  list<string>  $signals
     * @return array<string, string>
     */
    protected function methodsNaming(array $signals): array
    {
        $found = [];

        foreach ($this->applicationFiles() as $relative) {
            $class = basename($relative, '.php');

            foreach ($this->methodsIn($relative) as $method) {
                foreach ($signals as $signal) {
                    if (str_contains($method['body'], $signal)) {
                        $found[$class . '::' . $method['name']] = $method['body'];
                        break;
                    }
                }
            }
        }

        return $found;
    }
}
