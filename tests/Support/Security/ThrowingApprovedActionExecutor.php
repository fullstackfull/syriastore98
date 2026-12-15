<?php

namespace Tests\Support\Security;

use App\Models\OperatorActionApproval;
use App\Support\Iam\ApprovedActionExecutor;
use App\Support\Iam\ExecutionOutcome;

/**
 * `IAM-003` — AN EXECUTOR THAT CRASHES, for the one outcome no real executor can be made to
 * produce on demand.
 *
 * `TwoPersonApproval::approve()` has three paths out of an executor call: performed, refused, and
 * **threw**. The first two are driven by the real `DisablePlanExecutor` and `DeletePlanExecutor`
 * against real fixtures. The third cannot be: a first-party executor that can be made to throw by
 * arranging its inputs would be a defect in that executor, not a case.
 *
 * So the crash is injected at the CONTRACT — this class implements `ApprovedActionExecutor` and is
 * wired into `operator_approvals.actions` by the test for the length of one case. That keeps the
 * subject under test `approve()`'s own transition handling, which is what the measurement found
 * wrong, rather than any executor's behaviour.
 *
 * IT CARRIES NO SWITCH AND NO COUNTER. A double that can also NOT throw would let a case pass with
 * the throw never happening, which is the shape of the harness defects CLAUDE.md records under
 * "the mutation never reached the file": the most dangerous result is the one that reads as
 * success.
 */
final class ThrowingApprovedActionExecutor implements ApprovedActionExecutor
{
    public const ACTION = 'probe.executor_throws';

    public const MESSAGE = 'the executor could not reach the thing it had to change';

    public static function execute(array $payload, OperatorActionApproval $approval): ExecutionOutcome
    {
        throw new \RuntimeException(self::MESSAGE);
    }
}
