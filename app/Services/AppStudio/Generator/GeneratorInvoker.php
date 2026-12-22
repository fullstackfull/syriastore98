<?php

namespace App\Services\AppStudio\Generator;

/**
 * Phase 07 App Builder (Amendment 04, AB-05b) — the boundary between the Laravel orchestrator and the
 * generator process (design §5.2/§5.3). An implementation runs the generator with the inputs of a
 * {@see GeneratorRequest} and returns only a {@see GeneratorRunResult}.
 *
 * It exists as an interface for two reasons: OQ-2 (whether the generator runs on the web host or a
 * separate worker) is an open owner decision, so the orchestration must not bake in one invocation; and
 * a fake implementation lets the whole runner — materialise → invoke → verify → store → transition — be
 * tested without the Dart toolchain, which is the only honest way to exercise the failure mapping.
 */
interface GeneratorInvoker
{
    public function generate(GeneratorRequest $request): GeneratorRunResult;
}
