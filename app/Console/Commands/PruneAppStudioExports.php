<?php

namespace App\Console\Commands;

use App\Services\AppStudio\AppStudioBuildService;
use App\Services\AppStudio\AppStudioExportRunner;
use Illuminate\Console\Command;

/**
 * Phase 07 App Builder (Amendment 04, AB-05b) — retention for App Studio export archives (design §6.2).
 *
 * Deletes the stored source archive of succeeded exports whose `expires_at` has passed, while ALWAYS
 * keeping the latest N successful exports per project. The export row (ids, hashes, history) is kept; only
 * the large, reproducible archive bytes are removed. Working folders that a killed run left behind go too.
 * A platform/retention operation — not merchant-facing.
 */
class PruneAppStudioExports extends Command
{
    protected $signature = 'app-studio:prune-exports {--keep=2 : successful exports to keep per project}';

    protected $description = 'Delete expired App Studio export archives, keeping the latest per project (Phase 07 AB-05).';

    public function handle(AppStudioBuildService $build, AppStudioExportRunner $runner): int
    {
        $keep = max(1, (int) $this->option('keep'));
        $pruned = $build->pruneExpiredExports($keep);
        $swept = $runner->sweepScratch();

        $this->info("App Studio export prune: removed {$pruned} archive(s), kept the latest {$keep} per project; removed {$swept} working folder(s).");

        return self::SUCCESS;
    }
}
