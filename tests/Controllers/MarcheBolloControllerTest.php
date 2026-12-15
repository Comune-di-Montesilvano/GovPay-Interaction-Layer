<?php
declare(strict_types=1);

namespace Tests\Controllers;

use App\Config\SettingsRepository;
use App\Controllers\MarcheBolloController;
use App\Database\EbolloRichiesteRepository;
use PHPUnit\Framework\Attributes\Group;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use Tests\Support\DbTestCase;

#[Group('db')]
final class MarcheBolloControllerTest extends DbTestCase
{
    protected static array $tables = ['settings', 'ebollo_richieste'];

    protected function setUp(): void
    {
        parent::setUp();
        SettingsRepository::flush();
        if (session_status() !== PHP_SESSION_ACTIVE) {
            @session_start();
        }
        $_SESSION['user'] = ['id' => 1, 'role' => 'admin'];
        $_SESSION['flash'] = [];
    }

    private function controller(): MarcheBolloController
    {
        $twig = Twig::create(dirname(__DIR__, 2) . '/backoffice/templates');
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction('asset', static fn (string $s): string => $s));
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction('job_csrf_token', static fn (): string => 't'));
        return new MarcheBolloController($twig);
    }

    private function seed(string $stato, ?string $ricevuta = null): int
    {
        $repo = new EbolloRichiesteRepository();
        $id = $repo->insert([
            'public_token_hash' => hash('sha256', (string)random_int(1, PHP_INT_MAX)),
            'id_dominio' => '00000000001', 'tipo_soggetto' => 'F', 'cf_debitore' => 'RSSMRA80A01H501U',
            'cf_sessione' => null, 'nominativo' => 'Mario Rossi', 'email' => 'm@example.org',
            'documento_titolo' => '<script>x</script>', 'document_hash' => 'h', 'provincia' => 'PE', 'importo_cent' => 1600,
        ]);
        $repo->markInAttesa($id, sprintf('3%017d', $id));
        if ($stato === 'PAGATA') {
            $repo->markPagata($id, (string)$ricevuta, 'application/xml');
        }
        return $id;
    }

    public function testRicevutaSempreAllegato(): void
    {
        $id = $this->seed('PAGATA', '<?xml version="1.0"?><html xmlns="http://www.w3.org/1999/xhtml"><script>alert(1)</script></html>');
        $req = (new ServerRequestFactory())->createServerRequest('GET', '/');
        $r = $this->controller()->ricevuta($req, new Response(), ['id' => (string)$id]);

        self::assertSame(200, $r->getStatusCode());
        self::assertSame('application/xml', $r->getHeaderLine('Content-Type'));
        self::assertSame('attachment; filename="marca-bollo-' . sprintf('3%017d', $id) . '.xml"', $r->getHeaderLine('Content-Disposition'));
        self::assertSame('nosniff', $r->getHeaderLine('X-Content-Type-Options'));
        self::assertStringContainsString('sandbox', $r->getHeaderLine('Content-Security-Policy'));
    }

    public function testRicevutaNonPagata404(): void
    {
        $id = $this->seed('IN_ATTESA');
        $req = (new ServerRequestFactory())->createServerRequest('GET', '/');
        self::assertSame(404, $this->controller()->ricevuta($req, new Response(), ['id' => (string)$id])->getStatusCode());
    }

    public function testElencoEscapaEFiltra(): void
    {
        $this->seed('PAGATA', 'r');
        $this->seed('IN_ATTESA');
        $req = (new ServerRequestFactory())->createServerRequest('GET', '/pagamenti/marche-bollo')->withQueryParams(['stato' => 'PAGATA']);
        $html = (string)$this->controller()->index($req, new Response())->getBody();

        self::assertStringContainsString('1 risultati', $html);
        self::assertStringContainsString('&lt;script&gt;x&lt;/script&gt;', $html);
        self::assertStringNotContainsString('<script>x</script>', $html);
        self::assertStringContainsString('/ricevuta', $html);
    }

    public function testVerificaSenzaConfigurazione(): void
    {
        $id = $this->seed('IN_ATTESA');
        $req = (new ServerRequestFactory())->createServerRequest('POST', '/');
        $r = $this->controller()->verifica($req, new Response(), ['id' => (string)$id]);
        self::assertSame(303, $r->getStatusCode());
        self::assertSame('@e.bollo 2.0 non configurato.', end($_SESSION['flash'])['text']);
    }
}
