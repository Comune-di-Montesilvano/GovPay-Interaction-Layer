<?php
declare(strict_types=1);

namespace Tests\Services;

use App\Services\RateizzazioneService;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Scadenze mensili da prima scadenza: nessun mese saltato o duplicato quando la prima
 * scadenza cade il 29/30/31 e il mese successivo è più corto (overflow di modify('+N month')).
 */
final class RateizzazioneServiceTest extends TestCase
{
    /** @return array<string,array{string,int,list<string>}> */
    public static function scheduleProvider(): array
    {
        return [
            'EOM 31 gennaio' => ['2027-01-31', 4, ['2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30']],
            'EOM 31 gennaio bisestile' => ['2028-01-31', 3, ['2028-01-31', '2028-02-29', '2028-03-31']],
            'EOM 31 dicembre' => ['2026-12-31', 3, ['2026-12-31', '2027-01-31', '2027-02-28']],
            'EOM 30 aprile' => ['2027-04-30', 3, ['2027-04-30', '2027-05-31', '2027-06-30']],
            'EOM 28 febbraio' => ['2027-02-28', 2, ['2027-02-28', '2027-03-31']],
            'D30 30 gennaio' => ['2027-01-30', 3, ['2027-01-30', '2027-02-28', '2027-03-30']],
            'NORMAL 29 gennaio' => ['2027-01-29', 3, ['2027-01-29', '2027-02-28', '2027-03-29']],
            'NORMAL 29 ottobre' => ['2027-10-29', 5, ['2027-10-29', '2027-11-29', '2027-12-29', '2028-01-29', '2028-02-29']],
            'NORMAL 15 novembre a cavallo anno' => ['2026-11-15', 3, ['2026-11-15', '2026-12-15', '2027-01-15']],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('scheduleProvider')]
    public function testScadenzeMensiliSenzaMesiSaltati(string $first, int $n, array $expected): void
    {
        $parts = RateizzazioneService::buildPartsFromFirstDueDate(100.0, $n, new DateTimeImmutable($first));
        $this->assertSame($expected, array_column($parts, 'dataScadenza'));
        $this->assertSame($expected, array_column($parts, 'dataValidita'));
    }

    public function testScadenzeStrettamenteCrescentiPerOgniGiornoDellAnno(): void
    {
        $day = new DateTimeImmutable('2027-01-01');
        for ($d = 0; $d < 366; $d++, $day = $day->modify('+1 day')) {
            $dates = array_column(RateizzazioneService::buildPartsFromFirstDueDate(120.0, 12, $day), 'dataScadenza');
            for ($i = 1; $i < count($dates); $i++) {
                $this->assertGreaterThan($dates[$i - 1], $dates[$i], 'prima scadenza ' . $day->format('Y-m-d'));
                $prev = new DateTimeImmutable($dates[$i - 1]);
                $this->assertSame(
                    $prev->modify('first day of next month')->format('Y-m'),
                    substr($dates[$i], 0, 7),
                    'mese saltato, prima scadenza ' . $day->format('Y-m-d')
                );
            }
        }
    }
}
