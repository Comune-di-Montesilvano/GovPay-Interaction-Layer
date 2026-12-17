<?php
declare(strict_types=1);

namespace Tests\Controllers;

use App\Config\SettingsRepository;
use App\Controllers\PendenzeController;
use PHPUnit\Framework\Attributes\Group;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use Tests\Support\DbTestCase;

#[Group('db')]
final class PromemoriaBolloTest extends DbTestCase
{
    protected static array $tables = ['settings'];

    private ?string $prevKey = null;

    protected function setUp(): void
    {
        parent::setUp();
        SettingsRepository::flush();
        SettingsRepository::set('frontoffice', 'public_base_url', 'https://fo.example.org');
        $this->prevKey = getenv('FRONTOFFICE_LINK_SIGNING_KEY') ?: null;
        putenv('FRONTOFFICE_LINK_SIGNING_KEY=' . str_repeat('ab', 32));
    }

    protected function tearDown(): void
    {
        putenv($this->prevKey === null ? 'FRONTOFFICE_LINK_SIGNING_KEY' : 'FRONTOFFICE_LINK_SIGNING_KEY=' . $this->prevKey);
        parent::tearDown();
    }

    /** @param array<string,mixed>|null $pendenza */
    private function controller(?array $pendenza): PendenzeController
    {
        $twig = Twig::create(dirname(__DIR__, 2) . '/backoffice/templates');
        return new class($twig, $pendenza) extends PendenzeController {
            /** @param array<string,mixed>|null $p */
            public function __construct(Twig $twig, private readonly ?array $p)
            {
                parent::__construct($twig);
            }

            public function fetchPendenzaById(string $idPendenza): ?array
            {
                return $this->p;
            }
        };
    }

    /** @return array<string,mixed> */
    private function bollo(string $stato = 'NON_ESEGUITA'): array
    {
        return [
            'idPendenza' => 'GIL-BOLLO-1',
            'stato' => $stato,
            'tipoPendenza' => ['idTipoPendenza' => 'BOLLOT'],
            'importo' => 16.0,
            'causale' => 'Marca da bollo <b>prova</b>',
            'numeroAvviso' => '300000000000000001',
            'iuv' => '00000000000000001',
            'soggettoPagatore' => ['identificativo' => 'RSSMRA80A01H501U'],
            'voci' => [['descrizione' => 'Istanza di prova']],
        ];
    }

    private function call(?array $pendenza): Response
    {
        $req = (new ServerRequestFactory())->createServerRequest('GET', '/pendenze/GIL-BOLLO-1/promemoria-bollo');
        /** @var Response $r */
        $r = $this->controller($pendenza)->promemoriaBollo($req, new Response(), ['idPendenza' => 'GIL-BOLLO-1']);
        return $r;
    }

    public function testQrPuntaAlCheckoutDelPortaleNonAlCodicePagoPa(): void
    {
        $r = $this->call($this->bollo());
        $html = (string)$r->getBody();

        self::assertSame(200, $r->getStatusCode());
        self::assertStringContainsString('https:\/\/fo.example.org\/link\/checkout?', $html);
        self::assertStringNotContainsString('PAGOPA|002', $html);
        $visibile = (string)preg_replace('#<script\b.*?</script>#s', '', $html);
        self::assertStringNotContainsString('300000000000000001', $visibile, 'nessun numero avviso stampato (solo dentro il link del QR)');
        self::assertStringContainsString('Marca da bollo &lt;b&gt;prova&lt;/b&gt;', $html);
        self::assertStringContainsString('16,00', $html);
    }

    public function testPendenzaPagataRifiutata(): void
    {
        self::assertSame(409, $this->call($this->bollo('ESEGUITA'))->getStatusCode());
    }

    public function testNonBolloONonTrovata404(): void
    {
        $altro = $this->bollo();
        $altro['tipoPendenza'] = ['idTipoPendenza' => 'TARI'];
        self::assertSame(404, $this->call($altro)->getStatusCode());
        self::assertSame(404, $this->call(null)->getStatusCode());
    }
}
