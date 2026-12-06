<?php

namespace App\Console\Commands;

use App\Models\Store;
use App\Services\Marketing\CampaignSender;
use App\Support\Marketing\CampaignOutcome;
use App\Support\Marketing\Campaigns;
use Illuminate\Console\Command;

/**
 * `P05-09` — SEND THE CAMPAIGNS WHOSE SCHEDULE HAS COME. ONE TENANT AT A TIME, ITS OWN STORE ID.
 *
 * **THIS COMMAND DOES SEND, AND THE CONTRAST WITH `marketing:detect-recovery-candidates` IS
 * DELIBERATE RATHER THAN AN INCONSISTENCY.** That sweep sends nothing because automatic PROMOTIONAL
 * sending to a shopper who has taken no action is held by owner decision until consent enforcement
 * is approved: nobody asked for an abandoned-basket nudge. A campaign is the opposite case in both
 * halves. A merchant composed it, chose its audience and pressed a button, and every recipient has
 * an explicit `granted` consent event — {@see \App\Support\Marketing\CampaignAudience} requires one
 * in every enforcement mode and every environment, which is precisely the condition the recovery
 * sweep is waiting for and cannot yet assert. So a scheduled campaign is a deferred merchant
 * action, not an automatic one, and the schedule is only WHEN the action the merchant already took
 * takes effect.
 *
 * NO TENANT IS RESOLVED. `Campaigns::due()` is the one method in that class with no store
 * predicate — it is this command's entry point — and every row it returns carries its own
 * `store_id`, which is what the sender is given. A command that called `getCurrentStore()` would
 * read the DEFAULT `web` guard with nobody signed in (CLAUDE.md §1) and would send every store's
 * campaign under store 1's name.
 *
 * IT CANNOT DOUBLE-SEND, AND THAT IS NOT THIS COMMAND'S DOING. `CampaignSender::send()` claims the
 * row with a conditional `UPDATE` carrying the expected status, and each recipient row is written
 * through a unique index before its message is handed over. So `withoutOverlapping()` on the
 * schedule is belt and braces rather than the control, and a merchant pressing Send a second later
 * loses the race cleanly instead of sending twice.
 *
 * A STORE THAT NO LONGER EXISTS IS SKIPPED AND ITS CAMPAIGN IS LEFT ALONE. Deleting the row here
 * would be this command taking a decision about a merchant's data on the strength of a missing
 * join; the sender's own store predicate would answer nothing for it anyway.
 *
 * THE SAME CAVEAT AS EVERY SCHEDULED COMMAND IN `routes/console.php`: `php artisan schedule:run`
 * must be in the server's crontab, which this product cannot verify. The campaign screen shows each
 * campaign's status and its due time for exactly that reason — a schedule that never fires is
 * visible as a row still reading "Scheduled" past its time, rather than as silence.
 */
class SendDueMarketingCampaigns extends Command
{
    protected $signature = 'marketing:send-due-campaigns';

    protected $description = 'Send the merchant campaigns whose scheduled time has passed (P05-09).';

    public function handle(CampaignSender $sender): int
    {
        if (! Campaigns::available()) {
            $this->info('Campaigns are not installed here, so there is nothing to send.');

            return self::SUCCESS;
        }

        $due = Campaigns::due(now());

        if ($due->isEmpty()) {
            $this->info('No campaign is due.');

            return self::SUCCESS;
        }

        $sentCampaigns = 0;
        $messages = 0;

        foreach ($due as $campaign) {
            $storeId = (int) $campaign->store_id;

            if ($storeId <= 0 || ! Store::where('id', $storeId)->exists()) {
                $this->warn('Campaign '.(int) $campaign->id.' names a store that is not there; left alone.');

                continue;
            }

            $counts = $sender->send($storeId, (int) $campaign->id);

            if ($counts === null) {
                // Another run owns it, or it changed state between the query and the claim.
                continue;
            }

            $sentCampaigns++;
            $messages += $counts[CampaignOutcome::SENT];
        }

        $this->info($sentCampaigns.' campaign(s) sent, '.$messages.' message(s) accepted by the transport.');

        return self::SUCCESS;
    }
}
