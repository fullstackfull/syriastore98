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
        $path = $this->repositoryRoot() . '/' . $relative;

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

            $depth = 0;
            $start = -1;
            $end = -1;

            for ($j = $i + 1; $j < $count; $j++) {
                if ($tokens[$j] === '{') {
                    if ($start < 0) {
                        $start = $j;
                    }

                    $depth++;
                } elseif ($tokens[$j] === '}') {
                    $depth--;

                    if ($depth === 0) {
                        $end = $j;
                        break;
                    }
                } elseif ($tokens[$j] === ';' && $start < 0) {
                    break;
                }
            }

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
