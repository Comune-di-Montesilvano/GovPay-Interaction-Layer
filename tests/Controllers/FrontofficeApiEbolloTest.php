<?php
declare(strict_types=1);

namespace Tests\Controllers;

use App\Config\SettingsRepository;
use App\Controllers\FrontofficeApiController;
use App\Database\EbolloRichiesteRepository;
use App\Services\Ebollo\EbolloService;
use App\Services\Ebollo\EbolloV2Client;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use Tests\Support\DbTestCase;

#[Group('db')]
final class FrontofficeApiEbolloTest extends DbTestCase
{
    protected static array $tables = ['settings', 'ebollo_richieste', 'rate_limit_buckets'];

    private MockHandler $mock;

    protected function setUp(): void
    {
        parent::setUp();
        SettingsRepository::flush();
        SettingsRepository::set('pagopa', 'ebollo_mode', 'v2');
        SettingsRepository::set('pagopa', 'ebollo_base_url', 'https://api.uat.platform.pagopa.it/pagopa-mbd-service/v2');
        SettingsRepository::set('pagopa', 'ebollo_subscription_key', 'k1');
        SettingsRepository::set('entity', 'id_dominio', '00000000001');
        SettingsRepository::set('frontoffice', 'public_base_url', 'https://pagamenti.example.org');
        SettingsRepository::flush();
        $this->mock = new MockHandler();
    }

    protected function tearDown(): void
    {
        SettingsRepository::flush();
        parent::tearDown();
    }

    private function api(): FrontofficeApiController
    {
        $http = new Client(['handler' => HandlerStack::create($this->mock)]);
        return new class (Twig::create(dirname(__DIR__, 2) . '/backoffice/templates'), $http) extends FrontofficeApiController {
            public function __construct(Twig $twig, private readonly Client $http)
            {
                parent::__construct($twig);
            }

            protected function ebolloService(): EbolloService
            {
                $http = $this->http;
                return new EbolloService(
                    new EbolloRichiesteRepository(),
                    static fn (): EbolloV2Client => new EbolloV2Client('https://api.uat.platform.pagopa.it', ['k1'], $http)
                );
            }
        };
    }

    /** @return array<string,mixed> */
    private static function json(ResponseInterface $r): array
    {
        return json_decode((string)$r->getBody(), true);
    }

    private function call(string $method, array $body, string $ip = '203.0.113.7'): array
    {
        $req = (new ServerRequestFactory())->createServerRequest('POST', '/api/frontoffice/ebollo/x')
            ->withHeader('X-Real-IP', $ip);
        $req->getBody()->write(json_encode($body));
        return self::json($this->api()->{$method}($req, new Response()));
    }

    private static function input(array $over = []): array
    {
        return array_replace([
            'subjectType' => 'F',
            'fiscalCode' => 'RSSMRA80A01H501U',
            'fullName' => 'Mario Rossi',
            'email' => 'mario.rossi@example.org',
            'titolo' => 'Istanza',
            'documentHash' => 'n4bQgYhMfWWaL+qgxVrQFaO/TxsrC4Is0V1sFbDwCgg=',
            'province' => 'PE',
        ], $over);
    }

    private function createOk(string $nav = '300000000000000001', string $ip = '203.0.113.7'): array
    {
        $this->mock->append(new GuzzleResponse(200, [], json_encode(['checkoutRedirectUrl' => 'https://uat.checkout.pagopa.it/c/1', 'nav' => $nav])));
        return $this->call('ebolloCreaRichiesta', self::input(), $ip);
    }

    public function testCreaStatoRicevutaElenco(): void
    {
        $out = $this->createOk();
        self::assertTrue($out['success']);
        self::assertSame('https://uat.checkout.pagopa.it/c/1', $out['location']);
        $token = $out['token'];

        // stato: non ancora pagata
        $this->mock->append(new GuzzleResponse(404));
        $stato = $this->call('ebolloStato', ['token' => $token]);
        self::assertSame('IN_ATTESA', $stato['richiesta']['stato']);
        self::assertArrayNotHasKey('email', $stato['richiesta']);
        self::assertArrayNotHasKey('id', $stato['richiesta']);

        // ricevuta: controllo recente (< 60 s) -> nessuna chiamata, non disponibile
        $r = $this->call('ebolloRicevuta', ['token' => $token]);
        self::assertSame(404, $r['error_status']);

        // pagamento arrivato
        self::pdo()->exec('UPDATE ebollo_richieste SET ultimo_controllo_at = NOW() - INTERVAL 1 HOUR');
        $this->mock->append(new GuzzleResponse(200, [], json_encode(['content' => [base64_encode('<?xml version="1.0"?><marca/>')]])));
        $r = $this->call('ebolloRicevuta', ['token' => $token]);
        self::assertTrue($r['success']);
        self::assertSame('application/xml', $r['type']);
        self::assertSame('marca-bollo-300000000000000001.xml', $r['filename']);
        self::assertSame('<?xml version="1.0"?><marca/>', base64_decode($r['content']));
        self::assertCount(0, $this->mock, 'tutte le risposte consumate');

        // area personale
        $el = $this->call('ebolloElenco', ['cf' => 'RSSMRA80A01H501U']);
        self::assertCount(1, $el['richieste']);
        $row = $el['richieste'][0];
        self::assertSame('PAGATA', $row['stato']);
        self::assertTrue($row['has_ricevuta']);
        self::assertTrue($row['creata_da_altri'], 'creata senza login');
        self::assertArrayNotHasKey('email', $row);
        self::assertArrayNotHasKey('nominativo', $row);

        $own = $this->call('ebolloRicevuta', ['id' => $row['id'], 'cf' => 'RSSMRA80A01H501U']);
        self::assertTrue($own['success']);
        $other = $this->call('ebolloRicevuta', ['id' => $row['id'], 'cf' => 'VRDLGU80A01H501X']);
        self::assertSame(404, $other['error_status']);
    }

    public function testTokenSconosciuto(): void
    {
        self::assertSame(404, $this->call('ebolloStato', ['token' => str_repeat('a', 64)])['error_status']);
        self::assertSame(404, $this->call('ebolloStato', ['token' => '1'])['error_status']);
    }

    public function testLimitePerIp(): void
    {
        for ($i = 1; $i <= 3; $i++) {
            self::assertTrue($this->createOk(sprintf('3%017d', $i))['success']);
        }
        $r = $this->call('ebolloCreaRichiesta', self::input(['fiscalCode' => 'VRDLGU80A01H501X']));
        self::assertSame(429, $r['error_status']);
        self::assertTrue($this->createOk('300000000000000009', '203.0.113.8')['success'], 'altro IP');
    }

    public function testModalitaLegacyRifiutaCreazione(): void
    {
        SettingsRepository::set('pagopa', 'ebollo_mode', 'legacy');
        SettingsRepository::flush();
        self::assertSame(404, $this->call('ebolloCreaRichiesta', self::input())['error_status']);
    }

    public function testErroreApiMessaggioGenerico(): void
    {
        $this->mock->append(new GuzzleResponse(400, [], json_encode(['title' => 'Bad Request', 'detail' => 'RSSMRA80A01H501U'])));
        $r = $this->call('ebolloCreaRichiesta', self::input());
        self::assertSame(503, $r['error_status']);
        self::assertStringNotContainsString('RSSMRA', $r['message']);
    }
}
