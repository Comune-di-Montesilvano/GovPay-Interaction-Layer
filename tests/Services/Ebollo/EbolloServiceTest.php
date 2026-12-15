<?php
declare(strict_types=1);

namespace Tests\Services\Ebollo;

use App\Config\SettingsRepository;
use App\Database\EbolloRichiesteRepository;
use App\Services\Ebollo\EbolloService;
use App\Services\Ebollo\EbolloV2Client;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class EbolloServiceTest extends TestCase
{
    private const HASH = 'n4bQgYhMfWWaL+qgxVrQFaO/TxsrC4Is0V1sFbDwCgg=';

    private InMemoryEbolloRepo $repo;
    /** @var list<array<string,mixed>> */
    private array $history = [];
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->repo = new InMemoryEbolloRepo();
        $this->now = new \DateTimeImmutable('2026-12-15 10:00:00');
        self::seedSettings([
            'pagopa.ebollo_mode' => 'v2',
            'pagopa.ebollo_base_url' => 'https://api.uat.platform.pagopa.it/pagopa-mbd-service/v2',
            'pagopa.ebollo_subscription_key' => 'k1',
            'entity.id_dominio' => '00193460680',
            'frontoffice.public_base_url' => 'https://pagamenti.example.org/',
        ]);
    }

    protected function tearDown(): void
    {
        SettingsRepository::flush();
    }

    /** @param array<string,string> $values */
    private static function seedSettings(array $values): void
    {
        $r = new \ReflectionClass(SettingsRepository::class);
        $r->setStaticPropertyValue('cache', $values);
        $r->setStaticPropertyValue('encryptedFlags', []);
    }

    /** @param list<mixed> $responses */
    private function service(array $responses): EbolloService
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        $http = new Client(['handler' => $stack]);
        return new EbolloService(
            $this->repo,
            static fn (): EbolloV2Client => new EbolloV2Client('https://api.uat.platform.pagopa.it', ['k1'], $http),
            fn (): \DateTimeImmutable => $this->now
        );
    }

    /** @return array<string,string> */
    private function input(array $over = []): array
    {
        return array_replace([
            'subjectType' => 'F',
            'fiscalCode' => 'RSSMRA80A01H501U',
            'fullName' => 'Mario Rossi',
            'email' => 'mario.rossi@example.org',
            'titolo' => 'Istanza di accesso',
            'documentHash' => self::HASH,
            'province' => 'PE',
        ], $over);
    }

    private static function okCreate(): Response
    {
        return new Response(200, [], json_encode([
            'checkoutRedirectUrl' => 'https://uat.checkout.pagopa.it/c/abc',
            'nav' => '300000000000000001',
        ]));
    }

    public function testCreaRichiestaEInviaPayloadV2(): void
    {
        $res = $this->service([self::okCreate()])->create($this->input(), null);

        self::assertTrue($res['ok']);
        self::assertSame('https://uat.checkout.pagopa.it/c/abc', $res['checkoutRedirectUrl']);
        self::assertTrue(EbolloService::isValidToken($res['token']));

        $row = $this->repo->rows[1];
        self::assertSame('IN_ATTESA', $row['stato']);
        self::assertSame('300000000000000001', $row['nav']);
        self::assertSame(hash('sha256', $res['token']), $row['public_token_hash']);
        self::assertNull($row['cf_sessione']);

        $sent = json_decode((string)$this->history[0]['request']->getBody(), true);
        self::assertSame(1600, $sent['paymentNotices'][0]['amount']);
        self::assertSame(
            'https://pagamenti.example.org/bollo/esito?t=' . $res['token'] . '&r=waiting',
            $sent['returnUrls']['waitingUrl']
        );
    }

    public function testCfSessioneSalvato(): void
    {
        $this->service([self::okCreate()])->create($this->input(), 'rssmra80a01h501u');
        self::assertSame('RSSMRA80A01H501U', $this->repo->rows[1]['cf_sessione']);
    }

    public function testErroreApiMarcaErroreSenzaDettagli(): void
    {
        $res = $this->service([new Response(400, [], json_encode(['title' => 'Bad Request', 'detail' => 'RSSMRA80A01H501U']))])
            ->create($this->input(), null);

        self::assertFalse($res['ok']);
        self::assertSame(503, $res['status']);
        self::assertSame('ERRORE', $this->repo->rows[1]['stato']);
        self::assertSame('HTTP 400 Bad Request', $this->repo->rows[1]['errore']);
    }

    public function testRedirectNonPagopaRifiutato(): void
    {
        $res = $this->service([new Response(200, [], json_encode(['checkoutRedirectUrl' => 'https://evil.example/c', 'nav' => '300000000000000001']))])
            ->create($this->input(), null);

        self::assertFalse($res['ok']);
        self::assertSame('ERRORE', $this->repo->rows[1]['stato']);
    }

    public function testLimitePerCf(): void
    {
        $this->repo->createdToday = ['*' => 0, 'RSSMRA80A01H501U' => EbolloService::MAX_PER_CF_GIORNO];
        $res = $this->service([])->create($this->input(), null);
        self::assertSame(429, $res['status']);
        self::assertSame([], $this->repo->rows);
    }

    public function testTettoGiornaliero(): void
    {
        $this->repo->createdToday = ['*' => EbolloService::DEFAULT_MAX_GIORNALIERE];
        $res = $this->service([])->create($this->input(), null);
        self::assertSame(429, $res['status']);
    }

    public function testInputNonValido422SenzaRiga(): void
    {
        $res = $this->service([])->create($this->input(['province' => 'XXX']), null);
        self::assertSame(422, $res['status']);
        self::assertSame([], $this->repo->rows);
    }

    public function testNonConfigurato503(): void
    {
        self::seedSettings(['pagopa.ebollo_base_url' => 'https://evil.example', 'pagopa.ebollo_subscription_key' => 'k', 'entity.id_dominio' => '00193460680', 'frontoffice.public_base_url' => 'https://x.example']);
        $res = $this->service([])->create($this->input(), null);
        self::assertSame(503, $res['status']);
    }

    private function seedRow(array $over = []): array
    {
        $row = array_replace([
            'id' => 7, 'id_dominio' => '00193460680', 'nav' => '300000000000000001', 'stato' => 'IN_ATTESA',
            'ultimo_controllo_at' => null, 'created_at' => '2026-12-14 10:00:00', 'public_token_hash' => hash('sha256', str_repeat('a', 64)),
        ], $over);
        $this->repo->rows[(int)$row['id']] = $row;
        return $row;
    }

    public function testCheckPagata(): void
    {
        $row = $this->seedRow();
        $out = $this->service([new Response(200, [], json_encode(['content' => [base64_encode('<?xml version="1.0"?><m/>')]]))])->check($row);
        self::assertSame('PAGATA', $out);
        self::assertSame('PAGATA', $this->repo->rows[7]['stato']);
        self::assertSame('application/xml', $this->repo->rows[7]['ricevuta_tipo']);
    }

    public function testCheckNonAncoraPagata(): void
    {
        $row = $this->seedRow();
        self::assertSame('IN_ATTESA', $this->service([new Response(404)])->check($row));
        self::assertSame(1, $this->repo->touched[7] ?? 0);
    }

    public function testCheckRateLimited(): void
    {
        $row = $this->seedRow();
        self::assertSame('RATE_LIMITED', $this->service([new Response(429)])->check($row));
    }

    public function testVerifyRecenteNonChiamaPagopa(): void
    {
        $row = $this->seedRow(['ultimo_controllo_at' => '2026-12-15 09:59:30']);
        $this->service([])->verify($row);
        self::assertSame([], $this->history);
    }

    public function testVerifyPagataNonChiamaPagopa(): void
    {
        $row = $this->seedRow(['stato' => 'PAGATA']);
        $this->service([])->verify($row, true);
        self::assertSame([], $this->history);
    }

    public function testTokenPubblico(): void
    {
        $this->seedRow();
        $svc = $this->service([]);
        self::assertNotNull($svc->findByPublicToken(str_repeat('a', 64)));
        self::assertNull($svc->findByPublicToken(str_repeat('b', 64)));
        self::assertNull($svc->findByPublicToken('7'));
        self::assertNull($svc->findByPublicToken(str_repeat('A', 64)));
    }

    public function testTokenPubblicoScaduto(): void
    {
        $this->seedRow(['created_at' => '2026-01-01 10:00:00']);
        self::assertNull($this->service([])->findByPublicToken(str_repeat('a', 64)));
    }

    public function testSniff(): void
    {
        self::assertSame('application/pdf', EbolloService::sniffType('%PDF-1.7'));
        self::assertSame('application/xml', EbolloService::sniffType("\xEF\xBB\xBF<?xml"));
        self::assertSame('application/octet-stream', EbolloService::sniffType("\x00\x01"));
        self::assertSame('bin', EbolloService::receiptExtension('text/html'));
    }
}

/** Repository in memoria: stessa semantica condizionale degli UPDATE reali. */
final class InMemoryEbolloRepo extends EbolloRichiesteRepository
{
    /** @var array<int,array<string,mixed>> */
    public array $rows = [];
    /** @var array<string,int> conteggi di countCreatedSince: '*' = totale, CF = per CF */
    public array $createdToday = [];
    /** @var array<int,int> */
    public array $touched = [];

    public function __construct()
    {
    }

    public function insert(array $r): int
    {
        $id = count($this->rows) + 1;
        $this->rows[$id] = $r + ['id' => $id, 'stato' => 'CREATA', 'nav' => null, 'errore' => null, 'created_at' => '2026-12-15 10:00:00'];
        return $id;
    }

    public function markInAttesa(int $id, string $nav): bool
    {
        if (($this->rows[$id]['stato'] ?? '') !== 'CREATA') {
            return false;
        }
        $this->rows[$id]['stato'] = 'IN_ATTESA';
        $this->rows[$id]['nav'] = $nav;
        return true;
    }

    public function markErroreCreazione(int $id, string $reason): bool
    {
        if (($this->rows[$id]['stato'] ?? '') !== 'CREATA') {
            return false;
        }
        $this->rows[$id]['stato'] = 'ERRORE';
        $this->rows[$id]['errore'] = $reason;
        return true;
    }

    public function markPagata(int $id, string $ricevuta, string $tipo): bool
    {
        $this->rows[$id]['stato'] = 'PAGATA';
        $this->rows[$id]['ricevuta'] = $ricevuta;
        $this->rows[$id]['ricevuta_tipo'] = $tipo;
        return true;
    }

    public function touchControllo(int $id, ?string $reason = null): void
    {
        $this->touched[$id] = ($this->touched[$id] ?? 0) + 1;
    }

    public function findByTokenHash(string $hash): ?array
    {
        foreach ($this->rows as $row) {
            if (($row['public_token_hash'] ?? '') === $hash) {
                return $row;
            }
        }
        return null;
    }

    public function findById(int $id): ?array
    {
        return $this->rows[$id] ?? null;
    }

    public function countCreatedSince(\DateTimeInterface $since, ?string $cfDebitore = null): int
    {
        return $this->createdToday[$cfDebitore ?? '*'] ?? 0;
    }
}
