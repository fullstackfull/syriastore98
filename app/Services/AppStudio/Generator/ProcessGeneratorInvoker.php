<?php

namespace App\Services\AppStudio\Generator;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Phase 07 App Builder (Amendment 04, AB-05b) — the production generator invocation (design §5.3/§5.6).
 *
 * SAFETY, the reason this class exists rather than a string command:
 *  - ARGUMENT ARRAY, NO SHELL. The command and every flag are elements of an array given to
 *    {@see Process}, so untrusted input (a path under the per-job scratch dir) can never be word-split,
 *    globbed or interpreted by a shell. There is no `Process::fromShellCommandline` here.
 *  - MINIMAL ENVIRONMENT. The child gets an explicit allow-list (PATH only by default), not the web
 *    process's environment, so no secret or token is inherited (§5.6 "no environment inheritance except
 *    an allow-list").
 *  - WALL-CLOCK TIMEOUT. A job that overruns its limit is killed and reported as a timeout
 *    (→ platform_error, retried), never left running.
 *  - ONLY A CODE DIGEST ESCAPES. stdout is ignored; stderr is reduced to a truncated, code-only digest
 *    (§5.7) — the message text is never returned or logged.
 *
 * The base command (`dart run ...`, or a compiled self-contained binary) and the working directory come
 * from config, because OQ-2 — same host or a separate worker — is an open owner decision and the binary
 * path is environment-specific. This class is NOT exercised in the test suite (no Dart toolchain); its
 * correctness is by construction and review, and the orchestration around it is tested through the fake.
 */
class ProcessGeneratorInvoker implements GeneratorInvoker
{
    public function generate(GeneratorRequest $request): GeneratorRunResult
    {
        $base = config('app_studio.generator_command');
        if (! is_array($base) || $base === []) {
            // No generator configured on this host — the orchestrator treats a null exit as platform_error.
            return new GeneratorRunResult(2, false, 'generator_not_configured');
        }

        $argv = array_merge($base, [
            '--manifest', $request->manifestPath,
            '--bundle', $request->bundleDir,
            '--out', $request->outTreeDir,
            '--zip', $request->zipPath,
            '--template-root', $request->templateRoot,
        ]);

        $cwd = config('app_studio.generator_cwd') ?: null;

        $process = new Process($argv, $cwd, $this->environment(), null, (float) $request->timeoutSeconds);

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            return new GeneratorRunResult(2, true, 'timeout');
        }

        return new GeneratorRunResult(
            (int) $process->getExitCode(),
            false,
            $this->digest($process->getErrorOutput()),
        );
    }

    /**
     * The explicit allow-list environment for the child — nothing inherited. PATH only, plus whatever
     * the operator allow-lists in config (never a secret).
     *
     * @return array<string,string>
     */
    private function environment(): array
    {
        $allow = ['PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin'];

        foreach ((array) config('app_studio.generator_env', []) as $key => $value) {
            $allow[(string) $key] = (string) $value;
        }

        return $allow;
    }

    /**
     * Reduce stderr to a short, code-only digest: the first recognisable `code:`/`severity: code`
     * tokens, truncated to 191 chars. Never the message text (§5.7).
     */
    private function digest(string $stderr): string
    {
        $codes = [];
        foreach (preg_split('/\r?\n/', $stderr) ?: [] as $line) {
            if (preg_match('/\b([a-z][a-z0-9_]{2,47})\b/', $line, $m) === 1) {
                $codes[] = $m[1];
            }
            if (count($codes) >= 8) {
                break;
            }
        }

        return mb_substr(implode(',', array_unique($codes)), 0, 191);
    }
}
