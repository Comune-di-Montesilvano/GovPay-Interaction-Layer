<?php
/**
 * SPDX-License-Identifier: EUPL-1.2
 * License: European Union Public Licence v1.2 (EUPL-1.2)
 */
declare(strict_types=1);

namespace App\Services\Jobs;

use App\Database\EbolloRichiesteRepository;
use App\Services\Ebollo\EbolloService;

/**
 * Lavoro `ebollo`: marche da bollo @e.bollo 2.0.
 * - scadenza locale (IN_ATTESA oltre la validita' -> SCADUTA), righe CREATA orfane -> ERRORE;
 * - retention (azzera email/nominativo/ricevuta dopo N mesi);
 * - verifica pagamento delle IN_ATTESA dovute (backoff per eta' in EbolloRichiesteRepository),
 *   stop del batch su 429.
 */
final class EbolloVerificaJob implements PeriodicJob, CountsRemaining
{
    public const NAME = 'ebollo';
    public const BATCH_SIZE = 50;

    /** @var callable(int):mixed */
    private $sleeper;

    /** @param (callable(int):mixed)|null $sleeper */
    public function __construct(
        private readonly EbolloRichiesteRepository $repo,
        private readonly EbolloService $service,
        ?callable $sleeper = null
    ) {
        $this->sleeper = $sleeper ?? 'sleep';
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function emptyQueueIntervalSeconds(): int
    {
        return 900;
    }

    public function remaining(): int
    {
        return $this->repo->countDue();
    }

    public function runOnce(JobContext $ctx): JobResult
    {
        \App\Config\SettingsRepository::flush();

        $hk = $this->service->housekeeping();
        $purged = $this->service->retention();
        if ($hk['scadute'] > 0 || $hk['orfane'] > 0 || $purged > 0) {
            $ctx->debug("Manutenzione: scadute {$hk['scadute']}, orfane {$hk['orfane']}, dati rimossi {$purged}.");
        }

        $batch = $this->repo->dueForCheck(self::BATCH_SIZE);
        if ($batch === []) {
            return new JobResult(0, 0, 0, 0, false);
        }

        $processed = 0;
        $ok = 0;
        $skipped = 0;
        $errors = 0;
        $details = [];
        $sleep = $this->sleeper;
        $total = count($batch);

        foreach ($batch as $i => $row) {
            if ($ctx->shouldStop()) {
                break;
            }
            $ref = (string)$row['nav'];
            $outcome = $this->service->check($row + ['stato' => 'IN_ATTESA'], true);
            $processed++;
            switch ($outcome) {
                case 'PAGATA':
                    $ok++;
                    break;
                case 'IN_ATTESA':
                case 'SKIP':
                    $skipped++;
                    break;
                case 'RATE_LIMITED':
                    $errors++;
                    $details[] = ['ref' => $ref, 'reason' => 'HTTP 429: verifica sospesa fino al prossimo giro'];
                    $ctx->debug('pagoPA 429: batch interrotto.');
                    return new JobResult($processed, $ok, $skipped, $errors, false, $details);
                default:
                    $errors++;
                    $details[] = ['ref' => $ref, 'reason' => 'Verifica ricevuta non riuscita'];
            }
            if ($i < $total - 1) {
                $sleep(1);
            }
        }

        return new JobResult($processed, $ok, $skipped, $errors, true, $details);
    }
}
