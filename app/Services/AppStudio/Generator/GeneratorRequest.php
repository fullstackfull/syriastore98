<?php

namespace App\Services\AppStudio\Generator;

/**
 * Phase 07 App Builder (Amendment 04, AB-05b) — the inputs for ONE generation (design §5.3). Every path
 * is an absolute filesystem path the orchestrator materialised in a fresh per-job scratch directory; the
 * read-only template checkout is `templateRoot`. Untrusted input reaches the generator only as these
 * path arguments, never on a shell line.
 */
final class GeneratorRequest
{
    public function __construct(
        public readonly string $templateRoot,
        public readonly string $manifestPath,
        public readonly string $bundleDir,
        public readonly string $outTreeDir,
        public readonly string $zipPath,
        public readonly int $timeoutSeconds = 180,
    ) {
    }
}
