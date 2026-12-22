<?php

namespace App\Services\AppStudio;

/**
 * Phase 07 App Builder (Amendment 04, AB-05a) — the immutable outcome of verifying a generated archive
 * (design §5.5). `ok` means every check passed and the export may be marked `succeeded`; otherwise
 * `failureClass` is one of {@see AppStudioExport}'s failure classes and `code`/`issues` say why — with no
 * archive content, secret or stack trace (§5.7).
 */
final class ExportVerification
{
    /**
     * @param  array<int,string>  $issues  short machine codes only (never content)
     */
    private function __construct(
        public readonly bool $ok,
        public readonly ?string $failureClass,
        public readonly ?string $code,
        public readonly ?string $sourceTreeSha256,
        public readonly array $issues = [],
    ) {
    }

    public static function pass(string $sourceTreeSha256): self
    {
        return new self(true, null, null, $sourceTreeSha256, []);
    }

    /** @param array<int,string> $issues */
    public static function fail(string $failureClass, string $code, array $issues = []): self
    {
        return new self(false, $failureClass, $code, null, $issues === [] ? [$code] : $issues);
    }
}
