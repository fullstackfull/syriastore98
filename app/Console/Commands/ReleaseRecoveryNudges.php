<?php

namespace App\Console\Commands;

use App\Services\Marketing\RecoveryNudgeReleaser;
use App\Support\Marketing\AutomationPolicy;
use Illuminate\Console\Command;

/**
 * `MKT-007` — SEND THE RECOVERY NUDGES THE MERCHANTS WHO SWITCHED THIS ON HAVE CONSENT FOR.
 *
 * THE COMPANION TO `marketing:detect-recovery-candidates`, WHICH STILL SENDS NOTHING. That command
 * looks and queues; this one decides and sends. Keeping them apart is what lets a merchant see the
 * queue filling before they ever enable sending, and it is why detection needs no consent and no
 * cadence while this needs both.
 *
 * NO TENANT IS RESOLVED, AND NO STORE IS NAMED HERE. `AutomationPolicy::enabledStoreIds()` is the
 * entry point -- the one method in that class with no store predicate -- and every id it returns is
 * read from a `settings` row that a merchant wrote for their own store. A command that called
 * `getCurrentStore()` would read the default `web` guard with nobody signed in and mail every
 * store's shoppers under store 1's name.
 *
 * ONE PASS PER STORE, AND A PASS THAT SENDS NOTHING SAYS WHY. `RecoveryNudgeReleaser::release()`
 * returns the pass outcome (`automation_off`, `quiet_hours`, `daily_cap_reached`, `ran`) and the
 * per-reason hold counts, and this command prints them. A sweep whose only output is a number of
 * sends is indistinguishable from a sweep that is silently refusing everything, which is the state
 * this feature spent a release in.
 *
 * EVERY FIVE MINUTES IS FREQUENT AND THAT IS SAFE RATHER THAN AGGRESSIVE. What bounds the sending
 * is the merchant's cadence, their quiet window and their daily cap, plus the nudge ledger's
 * identity key -- not the tick rate. A slower tick would only make a quiet window end late.
 *
 * THE USUAL CAVEAT: `php artisan schedule:run` must be in the server's crontab, which this product
 * cannot verify. The recovery screen reports what each pass did for that reason -- a schedule that
 * never fires shows as a queue whose holds never change.
 */
class ReleaseRecoveryNudges extends Command
{
    protected $signature = 'marketing:release-recovery-nudges';

    protected $description = 'Send the queued recovery nudges for stores that enabled automation (MKT-007).';

    public function handle(RecoveryNudgeReleaser $releaser): int
    {
        $storeIds = AutomationPolicy::enabledStoreIds();

        if ($storeIds === []) {
            $this->info('No store has enabled recovery automation, so nothing is sent.');

            return self::SUCCESS;
        }

        $sent = 0;

        foreach ($storeIds as $storeId) {
            $result = $releaser->release($storeId);
            $sent += (int) $result['sent'];

            $reasons = [];

            foreach ($result['reasons'] as $reason => $count) {
                $reasons[] = $reason . '=' . $count;
            }

            $this->line(sprintf(
                'store %d: %s, sent %d, held %d%s',
                $storeId,
                $result['outcome'],
                $result['sent'],
                $result['held'],
                $reasons === [] ? '' : ' (' . implode(', ', $reasons) . ')'
            ));
        }

        $this->info(sprintf('Recovery sweep finished: %d sent across %d store(s).', $sent, count($storeIds)));

        return self::SUCCESS;
    }
}
