<?php

namespace Tests\Support\AppStudio;

use App\Services\AppStudio\Generator\GeneratorInvoker;
use App\Services\AppStudio\Generator\GeneratorRequest;
use App\Services\AppStudio\Generator\GeneratorRunResult;

/**
 * A test double for the generator process (AB-05b). It never runs Dart; instead a closure given at
 * construction may write an archive to the request's zip path, and the configured exit code / timeout
 * is returned — so the runner's materialise → invoke → verify → store → transition flow and its outcome
 * mapping can be exercised deterministically for success and for every failure class.
 */
final class FakeGeneratorInvoker implements GeneratorInvoker
{
    /** @var null|callable(GeneratorRequest):void */
    private $onGenerate;

    public ?GeneratorRequest $lastRequest = null;

    public function __construct(
        private readonly int $exitCode = 0,
        private readonly bool $timedOut = false,
        private readonly string $codeDigest = '',
        ?callable $onGenerate = null,
    ) {
        $this->onGenerate = $onGenerate;
    }

    public function generate(GeneratorRequest $request): GeneratorRunResult
    {
        $this->lastRequest = $request;

        if ($this->onGenerate !== null) {
            ($this->onGenerate)($request);
        }

        return new GeneratorRunResult($this->exitCode, $this->timedOut, $this->codeDigest);
    }
}
