<?php

/**
 * The "mail" worker: Sealed Fates' scheduler, replacing CHIM (Legacy)'s offscreen worker and its native-request hooks.
 *
 * Each run records new exposures as written evidence, sends the NPC letters whose transit ended, asks the game about
 * waiting companions, and then makes at most one model decision: a reply/forward/mediation, else a companion check-in,
 * else an offscreen letter. The cooldowns in Correspondent::claim() bound the model calls whatever the run rate.
 */
declare(strict_types=1);

namespace ChimSealedFates;

use Chim\Managers\PluginManager\Api\PluginContext;
use Chim\Managers\PluginManager\Api\WorkerInterface;
use Chim\Managers\PluginManager\Api\WorkerLimits;
use Chim\Managers\PluginManager\Api\WorkerReport;
use Throwable;

final class MailWorker implements WorkerInterface {
    public function __construct(
        private readonly PluginContext $context,
        private readonly Correspondent $mail,
        private readonly Companions $companions,
    ) {
    }

    public function name(): string {
        return 'mail';
    }

    public function description(): string {
        return 'Sends NPC letters when their transit ends, records written evidence and makes Sealed Fates\' NPC letter decisions.';
    }

    public function pendingUnits(): int {
        return 0;
    }

    public function run(WorkerLimits $limits): WorkerReport {
        $now = $this->mail->now();
        if ($now === null) {
            return WorkerReport::idle($this->name(), 'no_playthrough');
        }
        $report = new WorkerReport($this->name());
        foreach ([
            'evidence' => fn (): int => $this->mail->publishEvidence(),
            'deliver' => fn (): int => $this->mail->deliverDue($this->companions),
            'observe' => fn (): int => $this->companions->observe($now),
        ] as $unit => $step) {
            try {
                $report->unitsDone += $step();
            } catch (Throwable $error) {
                $report->addFailure($unit, $error->getMessage());
            }
        }
        try {
            foreach ([fn (): string => $this->mail->replyTick(), fn (): string => $this->companions->checkinTick($this->mail, $now), fn (): string => $this->mail->initiateTick()] as $decide) {
                $outcome = $decide();
                if (!in_array($outcome, ['disabled', 'no_playthrough', 'no_source', 'no_episode', 'cooldown'], true)) {
                    $report->unitsDone++;
                    break;
                }
                if ($outcome === 'cooldown') {
                    break;
                }
            }
        } catch (Throwable $error) {
            $report->addFailure('decide', $error->getMessage());
        }

        return $report->finish(0);
    }
}
