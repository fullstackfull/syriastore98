<?php

namespace App\Services\AppStudio\Generator;

/**
 * Phase 07 App Builder (Amendment 04, AB-05b) — the outcome of invoking the generator (design §5.3).
 * Carries only the exit code, whether a limit killed it, and a TRUNCATED code-only digest of stderr —
 * never the generator's message text, stdout, or any content (§5.7).
 */
final class GeneratorRunResult
{
    public function __construct(
        public readonly int $exitCode,
        public readonly bool $timedOut = false,
        public readonly string $codeDigest = '',
    ) {
    }

    public function succeeded(): bool
    {
        return ! $this->timedOut && $this->exitCode === 0;
    }
}
