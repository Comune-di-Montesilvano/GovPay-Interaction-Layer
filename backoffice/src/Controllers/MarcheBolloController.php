<?php
/**
 * SPDX-License-Identifier: EUPL-1.2
 * License: European Union Public Licence v1.2 (EUPL-1.2)
 */
declare(strict_types=1);

namespace App\Controllers;

use App\Database\EbolloRichiesteRepository;
use App\Logger;
use App\Services\Ebollo\EbolloService;
use App\Services\ThrowableSummary;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * Pagamenti -> Marche da bollo: richieste @e.bollo 2.0 (tabella ebollo_richieste), con verifica
 * manuale del pagamento e download della ricevuta.
 */
class MarcheBolloController
{
    private const PER_PAGE = 50;

    public function __construct(private readonly Twig $twig)
    {
    }

    protected function repo(): EbolloRichiesteRepository
    {
        return new EbolloRichiesteRepository();
    }

    protected function service(): EbolloService
    {
        return new EbolloService($this->repo());
    }

    public function index(Request $request, Response $response): Response
    {
        $this->exposeCurrentUser();
        $q = $request->getQueryParams();
        $filters = [
            'stato' => strtoupper(trim((string)($q['stato'] ?? ''))),
            'cf' => strtoupper(trim((string)($q['cf'] ?? ''))),
            'nav' => trim((string)($q['nav'] ?? '')),
        ];
        $page = max(1, (int)($q['page'] ?? 1));

        $rows = [];
        $total = 0;
        $error = null;
        try {
            $res = $this->repo()->search($filters, self::PER_PAGE, ($page - 1) * self::PER_PAGE);
            $rows = $res['rows'];
            $total = $res['total'];
        } catch (\Throwable $e) {
            Logger::getInstance()->error('MarcheBollo::index errore', ['error' => ThrowableSummary::forDisplay($e)]);
            $error = 'Elenco non disponibile (tabella ebollo_richieste assente o DB non raggiungibile).';
        }

        return $this->twig->render($response, 'pagamenti/marche_bollo.html.twig', [
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'pages' => max(1, (int)ceil($total / self::PER_PAGE)),
            'filters' => $filters,
            'stati' => EbolloRichiesteRepository::STATI,
            'v2_attivo' => EbolloService::isV2Mode(),
            'config_error' => EbolloService::configError(),
            'error' => $error,
        ]);
    }

    /** POST /pagamenti/marche-bollo/{id}/verifica — verifica subito su pagoPA. */
    public function verifica(Request $request, Response $response, array $args): Response
    {
        $id = (int)($args['id'] ?? 0);
        $message = ['type' => 'error', 'text' => 'Richiesta non trovata.'];
        try {
            $row = $id > 0 ? $this->repo()->findById($id) : null;
            if ($row !== null) {
                if (EbolloService::configError() !== null) {
                    $message = ['type' => 'error', 'text' => '@e.bollo 2.0 non configurato.'];
                } else {
                    $esito = $this->service()->check($row, true);
                    $message = match ($esito) {
                        'PAGATA' => ['type' => 'success', 'text' => 'Pagamento confermato: ricevuta salvata.'],
                        'IN_ATTESA' => ['type' => 'info', 'text' => 'Pagamento non ancora risultante su pagoPA.'],
                        'SKIP' => ['type' => 'info', 'text' => 'Nessuna verifica necessaria (già pagata o senza codice avviso).'],
                        'RATE_LIMITED' => ['type' => 'error', 'text' => 'pagoPA: troppe richieste, riprovare più tardi.'],
                        default => ['type' => 'error', 'text' => 'Verifica non riuscita: vedi colonna errore.'],
                    };
                }
            }
        } catch (\Throwable $e) {
            Logger::getInstance()->error('MarcheBollo::verifica errore', ['id' => $id, 'error' => ThrowableSummary::forDisplay($e)]);
            $message = ['type' => 'error', 'text' => 'Verifica non riuscita.'];
        }
        if (session_status() !== PHP_SESSION_ACTIVE) {
            @session_start();
        }
        $_SESSION['flash'][] = $message;
        return $response->withHeader('Location', '/pagamenti/marche-bollo')->withStatus(303);
    }

    /** GET /pagamenti/marche-bollo/{id}/ricevuta — sempre come allegato. */
    public function ricevuta(Request $request, Response $response, array $args): Response
    {
        $row = null;
        try {
            $row = $this->repo()->findById((int)($args['id'] ?? 0));
        } catch (\Throwable $e) {
            Logger::getInstance()->error('MarcheBollo::ricevuta errore', ['error' => ThrowableSummary::forDisplay($e)]);
        }
        $bytes = is_array($row) ? ($row['ricevuta'] ?? null) : null;
        if (!is_array($row) || $row['stato'] !== 'PAGATA' || !is_string($bytes) || $bytes === '') {
            $response->getBody()->write('Ricevuta non disponibile.');
            return $response->withStatus(404)->withHeader('Content-Type', 'text/plain; charset=UTF-8');
        }
        $type = EbolloService::sniffType($bytes);
        $filename = 'marca-bollo-' . preg_replace('/\D/', '', (string)$row['nav']) . '.' . EbolloService::receiptExtension($type);
        $response->getBody()->write($bytes);
        return $response
            ->withHeader('Content-Type', $type)
            ->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Content-Security-Policy', "sandbox; default-src 'none'")
            ->withHeader('Cache-Control', 'no-store');
    }

    private function exposeCurrentUser(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            @session_start();
        }
        if (isset($_SESSION['user'])) {
            $this->twig->getEnvironment()->addGlobal('current_user', $_SESSION['user']);
        }
    }
}
