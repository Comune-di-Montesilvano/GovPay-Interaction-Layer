<?php
declare(strict_types=1);

namespace Tests\Services\Jobs;

use App\Database\EbolloRichiesteRepository;
use App\Services\Ebollo\EbolloService;
use App\Services\Jobs\EbolloVerificaJob;
use PHPUnit\Framework\TestCase;
use Tests\Support\RecordingJobContext;

final class EbolloVerificaJobTest extends TestCase
{
    /**
     * @param list<array<string,mixed>> $due
     * @param list<string> $outcomes esiti di check() in ordine
     * @return array{0:EbolloVerificaJob,1:FakeEbolloService}
     */
    private function job(array $due, array $outcomes): array
    {
        $repo = new class ($due) extends EbolloRichiesteRepository {
            /** @param list<array<string,mixed>> $due */
            public function __construct(private array $due)
            {
            }

            public function dueForCheck(int $limit): array
            {
                return $this->due;
            }

            public function countDue(): int
            {
                return count($this->due);
            }
        };
        $svc = new FakeEbolloService($repo, $outcomes);
        return [new EbolloVerificaJob($repo, $svc, static function (int $s): void {}), $svc];
    }

    private static function row(int $id): array
    {
        return ['id' => $id, 'id_dominio' => '00000000001', 'nav' => sprintf('3%017d', $id)];
    }

    public function testCodaVuotaFaSoloManutenzione(): void
    {
        [$job, $svc] = $this->job([], []);
        $r = $job->runOnce(new RecordingJobContext());
        self::assertFalse($r->hadWork);
        self::assertSame(1, $svc->housekeepingCalls);
        self::assertSame(1, $svc->retentionCalls);
        self::assertSame('ebollo', $job->name());
        self::assertSame(0, $job->remaining());
    }

    public function testContatori(): void
    {
        [$job] = $this->job([self::row(1), self::row(2), self::row(3)], ['PAGATA', 'IN_ATTESA', 'ERRORE']);
        $r = $job->runOnce(new RecordingJobContext());
        self::assertTrue($r->hadWork);
        self::assertSame([3, 1, 1, 1], [$r->processed, $r->ok, $r->skipped, $r->errors]);
        self::assertSame('300000000000000003', $r->errorDetails[0]['ref']);
    }

    public function testRateLimitInterrompeIlBatch(): void
    {
        [$job, $svc] = $this->job([self::row(1), self::row(2), self::row(3)], ['IN_ATTESA', 'RATE_LIMITED', 'PAGATA']);
        $r = $job->runOnce(new RecordingJobContext());
        self::assertSame(2, $svc->checks);
        self::assertFalse($r->hadWork, 'nessun batch immediato dopo un 429');
        self::assertSame(1, $r->errors);
    }

    public function testStop(): void
    {
        [$job, $svc] = $this->job([self::row(1)], ['PAGATA']);
        $ctx = new RecordingJobContext();
        $ctx->stop = true;
        $job->runOnce($ctx);
        self::assertSame(0, $svc->checks);
    }
}

final class FakeEbolloService extends EbolloService
{
    public int $checks = 0;
    public int $housekeepingCalls = 0;
    public int $retentionCalls = 0;

    /** @param list<string> $outcomes */
    public function __construct(EbolloRichiesteRepository $repo, private array $outcomes)
    {
        parent::__construct($repo);
    }

    public function check(array $row, bool $force = true): string
    {
        return $this->outcomes[$this->checks++] ?? 'SKIP';
    }

    public function housekeeping(): array
    {
        $this->housekeepingCalls++;
        return ['scadute' => 0, 'orfane' => 0];
    }

    public function retention(): int
    {
        $this->retentionCalls++;
        return 0;
    }
}
