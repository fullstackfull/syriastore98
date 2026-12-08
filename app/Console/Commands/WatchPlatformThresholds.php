<?php

namespace App\Console\Commands;

use App\Services\OperationalThresholdWatch;
use App\Support\Operations\OperationalThresholdEvaluation;
use App\Support\Operations\PlatformOperationsControls;
use Illuminate\Console\Command;

/**
 * `OPS-003` — read the configured operational lines, and file an incident for a figure past one.
 *
 * THE COMMAND HOLDS NO POLICY, which is the same shape `analytics:check-metric-thresholds` already
 * has for `ANA-009`'s merchant-facing half: it asks the reader what is configured, asks the
 * evaluation what the running system measures, and hands each breach to the one writer of the
 * incident record. No figure, no line and no severity is named here, and the test asserts this file
 * contains no numeric literal and no severity string at all.
 *
 * IT IS DELIBERATELY NOT ON A SCHEDULE. How often a platform checks itself is an operations
 * decision — `routes/console.php` records the KYC expiry sweep waiting nine days for the owner to
 * authorise a cadence in writing — and here the tick rate also interacts with what gets filed: a
 * flapping figure checked every minute is a stream of records, and the thresholds question's own
 * cost-of-guessing note says a log an operator learns to ignore cannot be repaired by changing the
 * number later. So an operator runs it, or puts it in their own cron, and
 * `WatchPlatformThresholdsCommandTest::test_the_command_is_not_on_the_schedule` fails if a schedule
 * entry appears without that decision.
 *
 * IT REPORTS WHAT IT READ, INCLUDING WHAT IT COULD NOT. A run that measured nothing and a run in
 * which everything was comfortable print differently, because `D2` asks for truthful indicators and
 * "nothing to report" is two different facts.
 */
class WatchPlatformThresholds extends Command
{
    protected $signature = 'platform:watch-thresholds';

    protected $description = 'Compare each configured operational threshold with what the running system measures, and open a platform incident for a figure that has reached its line (OPS-003).';

    public function handle(OperationalThresholdWatch $watch): int
    {
        $configured = PlatformOperationsControls::configuredThresholds();

        if ($configured === []) {
            $this->info('No threshold is configured for any operational figure, so there is nothing to compare. '
                . 'Each figure\'s line, and the severity a breach of it is filed at, are recorded in '
                . PlatformOperationsControls::configurationKeyFor('thresholds') . '.');

            return self::SUCCESS;
        }

        /*
         * ONE MEASUREMENT PASS, PRINTED AND THEN ACTED ON. Measuring again inside the watch would
         * make the line printed below and the record filed afterwards statements about two
         * different moments, so a figure that crossed in between would print `within` beside an
         * incident the same run had just opened.
         */
        $readings = OperationalThresholdEvaluation::evaluate();

        foreach ($readings as $figure => $reading) {
            $this->line(sprintf(
                '  %-30s %-13s %s',
                $figure,
                $reading['verdict'],
                $reading['verdict'] === OperationalThresholdEvaluation::UNMEASURABLE
                    ? (string) $reading['reason']
                    : trim($reading['measured'] . ' ' . $reading['unit'] . ' against ' . $reading['threshold'])
            ));
        }

        $opened = 0;
        $unsevered = 0;

        foreach ($watch->run(null, null, $readings) as $outcome) {
            match ($outcome['outcome']) {
                OperationalThresholdWatch::OPENED => $opened++,
                OperationalThresholdWatch::NO_SEVERITY_CONFIGURED => $unsevered++,
                default => null,
            };

            if ($outcome['outcome'] === OperationalThresholdWatch::NO_SEVERITY_CONFIGURED) {
                $this->warn(sprintf(
                    '  %s has reached its line and no severity is configured for it, so no incident was '
                    . 'opened. A line on its own means watch and show; filing a record needs the severity too.',
                    $outcome['figure']
                ));
            }
        }

        $this->info(sprintf(
            'Compared %d configured figure(s); opened %d incident(s); %d breach(es) had no configured severity. '
            . 'Nothing was sent to anybody: no recipient or channel is approved and no delivery is built.',
            count($readings),
            $opened,
            $unsevered
        ));

        return self::SUCCESS;
    }
}
