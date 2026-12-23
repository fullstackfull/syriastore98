<?php

namespace App\Console\Commands;

use App\Services\AppStudio\AppStudioBuildService;
use App\Services\AppStudio\AppStudioExportRunner;
use Illuminate\Console\Command;

/**
 * Phase 07 App Builder (Amendment 04, AB-05b) — drain the App Studio export queue (design §5.1).
 *
 * Each run first returns any export whose worker lease has expired to the queue (or fails it once the
 * attempt ceiling is reached), then claims and runs up to a bounded batch, oldest-first and at most one
 * running export per project (fairness). The claim is the shared routine
 * ({@see AppStudioBuildService::claimNext()}); a future queue worker would call the same routine.
 *
 * Scheduled every minute with `withoutOverlapping()` (routes/console.php), mirroring the existing
 * `zid:process-events` precedent. The command is idempotent: nothing to claim means nothing happens.
 */
class RunAppStudioExports extends Command
{
    protected $signature = 'app-studio:run-exports {--max=5 : maximum exports to process this run} {--lease=600 : claim lease seconds}';

    protected $description = 'Claim and run queued App Studio source-generation exports (Phase 07 AB-05).';

    public function handle(AppStudioBuildService $build, AppStudioExportRunner $runner): int
    {
        $requeued = $build->requeueExpiredLeases();
        if ($requeued > 0) {
            $this->info("Requeued/failed {$requeued} export(s) with an expired lease.");
        }

        $workerId = (int) (getmypid() ?: 0);
        $max = max(1, (int) $this->option('max'));
        $lease = max(30, (int) $this->option('lease'));

        $processed = 0;
        for ($i = 0; $i < $max; $i++) {
            $claimed = $build->claimNext($workerId, $lease);
            if ($claimed === null) {
                break;
            }

            // The runner always drives the claimed export to a terminal state and never throws
            // (it maps every failure to a failure class); a defensive guard keeps the drain going.
            try {
                $export = $runner->run((int) $claimed->id);
                $build->pruneProject((int) $export->project_id);
                $this->line("Export {$claimed->id}: {$export->state}" . ($export->failure_class ? " ({$export->failure_class})" : ''));
            } catch (\Throwable $e) {
                $this->error("Export {$claimed->id}: runner aborted");
            }
            $processed++;
        }

        $this->info("App Studio export drain: processed {$processed}.");

        return self::SUCCESS;
    }
}
